<?php
/**
 * Integration tests for the incomplete postcode delivery options guard.
 *
 * Covers issue #364: the checkout refreshes while the customer is still typing
 * the postcode, the partial postcode reached the PostNL API, and the API error
 * became a classic checkout error notice or an HTTP 500 on the blocks endpoint.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Checkout_Blocks\Extend_Block_Core;
use PostNLWooCommerce\Frontend\Container;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;
use PostNLWooCommerce\Tests\Support\Fake_V4_Transport;
use PostNLWooCommerce\Tests\Support\Lookup_Http_Client;
use PostNLWooCommerce\Tests\Support\Validated_Api_Key;

/**
 * Exercises the classic and blocks delivery options entry points.
 */
class IncompletePostcodeLookupTest extends IntegrationTestCase {

	use Fake_V4_Transport;
	use Validated_Api_Key;

	/**
	 * Backup of the settings singleton's loaded option array.
	 *
	 * @var array
	 */
	private $orig_settings = array();

	/**
	 * Backup of the store options this test overrides.
	 *
	 * @var array
	 */
	private $orig_options = array();

	/**
	 * Fake V4 transport answering the checkout lookups.
	 *
	 * @var Lookup_Http_Client
	 */
	private $http;

	/**
	 * Messages written to the WooCommerce log during the test.
	 *
	 * @var array<int, array{level:string, message:string, source:string}>
	 */
	private $logged = array();

	/**
	 * Prepare an NL store, a cart session and a faked PostNL API.
	 */
	protected function setUp(): void {
		parent::setUp();

		$store_options = array(
			'woocommerce_default_country' => 'NL',
			'woocommerce_store_address'   => 'Hoofdstraat 1',
			'woocommerce_store_city'      => 'Amsterdam',
			'woocommerce_store_postcode'  => '1011 AB',
		);

		foreach ( $store_options as $option => $value ) {
			$this->orig_options[ $option ] = get_option( $option );
			update_option( $option, $value );
		}

		if ( null === WC()->cart ) {
			wc_load_cart();
		}

		$settings            = Settings::get_instance();
		$this->orig_settings = $settings->settings;

		$this->set_validated_api_key( 'test-key' );
		$settings->settings['customer_code']              = 'DEVC';
		$settings->settings['customer_num']               = '11223344';
		$settings->settings['environment_mode']           = 'sandbox';
		$settings->settings['cut_off_time']               = '18:00';
		$settings->settings['enable_delivery_days']       = 'yes';
		$settings->settings['enable_pickup_points']       = 'yes';
		$settings->settings['validate_nl_address']        = 'no';
		$settings->settings['reorder_nl_address']         = 'no';
		$settings->settings['supported_shipping_methods'] = array( 'flat_rate' );
		$settings->settings['enable_logging']             = 'no';

		wc_clear_notices();
		$this->clear_lookup_failure_throttle();
		$this->http = new Lookup_Http_Client();
		$this->fake_v4_transport( $this->http );
		add_filter( 'woocommerce_logger_log_message', array( $this, 'capture_log' ), 10, 3 );
	}

	/**
	 * Restore global state.
	 */
	protected function tearDown(): void {
		$this->restore_v4_transport();
		$this->clear_validated_api_key();
		remove_filter( 'woocommerce_logger_log_message', array( $this, 'capture_log' ), 10 );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', array( $this, 'ajax_die_handler' ) );
		unset( $_REQUEST['post_data'], $_POST['nonce'], $_POST['data'] );

		Settings::get_instance()->settings = $this->orig_settings;
		foreach ( $this->orig_options as $option => $value ) {
			update_option( $option, $value );
		}
		wc_clear_notices();

		parent::tearDown();
	}

	/**
	 * Record WooCommerce log entries and stop them reaching the log handlers.
	 *
	 * WC_Logger applies this filter once per handler, so entries are keyed to count each log call once.
	 *
	 * @param string $message Log message.
	 * @param string $level   Log level.
	 * @param array  $context Log context.
	 *
	 * @return null
	 */
	public function capture_log( $message, $level, $context ) {
		$this->logged[ $level . '|' . $message ] = array(
			'level'   => $level,
			'message' => $message,
			'source'  => $context['source'] ?? '',
		);

		return null;
	}

	/**
	 * Return the logged delivery options failures.
	 *
	 * @return array<int, array{level:string, message:string, source:string}>
	 */
	private function logged_failures(): array {
		return array_values(
			array_filter(
				$this->logged,
				static function ( $entry ) {
					return false !== strpos( $entry['message'], 'PostNL delivery options lookup failed' );
				}
			)
		);
	}

	/**
	 * Assert one failure was logged as an error under the plugin source, without the API key or postcode.
	 *
	 * @param string $checkout Checkout type named in the message.
	 */
	private function assert_failure_logged( string $checkout ): void {
		$this->assertFalse( Settings::get_instance()->is_logging_enabled(), 'Plugin logging must be off for this test.' );

		$failures = $this->logged_failures();

		$this->assertCount( 1, $failures );
		$this->assertSame( 'error', $failures[0]['level'] );
		$this->assertSame( 'PostNLWooCommerce', $failures[0]['source'] );
		$this->assertStringContainsString( 'on the ' . $checkout . ' checkout', $failures[0]['message'] );
		$this->assertStringContainsString( 'Invalid ApiKey', $failures[0]['message'] );
		$this->assertStringNotContainsString( 'test-key', $failures[0]['message'] );
		$this->assertStringNotContainsString( '6591', $failures[0]['message'] );
	}

	/**
	 * Replace the AJAX wp_die() so the test keeps running.
	 *
	 * An \Error is thrown because the handler catches \Exception, and a real
	 * wp_die() ends the request instead of reaching that catch.
	 *
	 * @return callable
	 */
	public function ajax_die_handler() {
		return static function () {
			throw new \Error( 'wp_die' );
		};
	}

	/**
	 * Run the classic checkout callback for an order review refresh.
	 *
	 * @param string $country  Billing country.
	 * @param string $postcode Billing postcode.
	 */
	private function run_classic( string $country, string $postcode ): void {
		$_REQUEST['post_data'] = http_build_query(
			array(
				'billing_first_name' => 'Jan',
				'billing_last_name'  => 'Jansen',
				'billing_country'    => $country,
				'billing_postcode'   => $postcode,
				'billing_address_1'  => 'Hoofdstraat 1',
				'billing_city'       => 'Teststad',
				'shipping_method'    => array( 'flat_rate:1' ),
			)
		);

		// WC_AJAX::update_order_review() saves the posted address on the customer before the order review renders.
		WC()->customer->set_billing_country( $country );
		WC()->customer->set_billing_postcode( $postcode );
		WC()->customer->set_shipping_country( $country );
		WC()->customer->set_shipping_postcode( $postcode );

		ob_start();
		( new Container( false ) )->postnl_fields();
		ob_end_clean();
	}

	/**
	 * Call the blocks AJAX endpoint and return its decoded JSON response.
	 *
	 * @param string $country  Shipping country.
	 * @param string $postcode Shipping postcode.
	 *
	 * @return array
	 */
	private function run_blocks( string $country, string $postcode ): array {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'ajax_die_handler' ) );

		$_POST['nonce'] = wp_create_nonce( 'postnl_delivery_day_nonce' );
		$_POST['data']  = array(
			'ship_to_different_address' => '1',
			'shipping_first_name'       => 'Jan',
			'shipping_last_name'        => 'Jansen',
			'shipping_country'          => $country,
			'shipping_postcode'         => $postcode,
			'shipping_address_1'        => 'Hoofdstraat',
			'shipping_house_number'     => '1',
			'shipping_city'             => 'Teststad',
		);

		$handler  = ( new \ReflectionClass( Extend_Block_Core::class ) )->newInstanceWithoutConstructor();
		$settings = new \ReflectionProperty( Extend_Block_Core::class, 'settings' );
		$settings->setAccessible( true );
		$settings->setValue( $handler, Settings::get_instance() );

		ob_start();
		try {
			$handler->handle_set_checkout_post_data();
		} catch ( \Error $e ) {
			$this->assertSame( 'wp_die', $e->getMessage() );
		} finally {
			$output = ob_get_clean();
		}

		$response = json_decode( $output, true );
		$this->assertIsArray( $response, 'The blocks endpoint must answer with JSON.' );

		return $response;
	}

	/**
	 * Partial postcodes per country.
	 *
	 * @return array<string, array{0:string,1:string}>
	 */
	public static function incomplete_postcodes(): array {
		return array(
			'NL digits only' => array( 'NL', '6591' ),
			'NL one letter'  => array( 'NL', '6591 B' ),
			'BE 3 digits'    => array( 'BE', '206' ),
		);
	}

	/**
	 * Complete postcodes per country.
	 *
	 * @return array<string, array{0:string,1:string}>
	 */
	public static function complete_postcodes(): array {
		return array(
			'NL with space'    => array( 'NL', '6591 BA' ),
			'NL without space' => array( 'NL', '6591BA' ),
			'BE'               => array( 'BE', '2060' ),
		);
	}

	/**
	 * @testdox Classic checkout skips the lookup for a partial postcode.
	 *
	 * @dataProvider incomplete_postcodes
	 *
	 * @param string $country  Country code.
	 * @param string $postcode Postcode.
	 */
	public function test_classic_skips_lookup_for_incomplete_postcode( string $country, string $postcode ): void {
		$this->run_classic( $country, $postcode );

		$this->assertSame( array(), $this->http->paths );
		$this->assertSame( 0, wc_notice_count( 'error' ) );
	}

	/**
	 * @testdox Classic checkout runs the lookup for a complete postcode.
	 *
	 * @dataProvider complete_postcodes
	 *
	 * @param string $country  Country code.
	 * @param string $postcode Postcode.
	 */
	public function test_classic_runs_lookup_for_complete_postcode( string $country, string $postcode ): void {
		$this->run_classic( $country, $postcode );

		$this->assertNotEmpty( $this->http->paths );
	}

	/**
	 * @testdox Classic checkout does not turn a PostNL API error into an error notice.
	 */
	public function test_classic_api_error_adds_no_notice(): void {
		$this->http->failure = Lookup_Http_Client::problem( 400, 'Invalid ApiKey test-key for postcode 6591 BA' );

		$this->run_classic( 'NL', '6591 BA' );

		$this->assertNotEmpty( $this->http->paths );
		$this->assertSame( 0, wc_notice_count( 'error' ) );
	}

	/**
	 * @testdox Classic checkout logs a PostNL API error while plugin logging is off.
	 */
	public function test_classic_api_error_is_logged_with_plugin_logging_off(): void {
		$this->http->failure = Lookup_Http_Client::problem( 400, 'Invalid ApiKey test-key for postcode 6591 BA' );

		$this->run_classic( 'NL', '6591 BA' );

		$this->assert_failure_logged( 'classic' );
	}

	/**
	 * @testdox Blocks endpoint skips the lookup for a partial postcode.
	 *
	 * @dataProvider incomplete_postcodes
	 *
	 * @param string $country  Country code.
	 * @param string $postcode Postcode.
	 */
	public function test_blocks_skips_lookup_for_incomplete_postcode( string $country, string $postcode ): void {
		$response = $this->run_blocks( $country, $postcode );

		$this->assertSame( array(), $this->http->paths );
		$this->assertTrue( $response['success'] );
		$this->assertFalse( $response['data']['show_container'] );
	}

	/**
	 * @testdox Blocks endpoint runs the lookup for a complete postcode.
	 *
	 * @dataProvider complete_postcodes
	 *
	 * @param string $country  Country code.
	 * @param string $postcode Postcode.
	 */
	public function test_blocks_runs_lookup_for_complete_postcode( string $country, string $postcode ): void {
		$response = $this->run_blocks( $country, $postcode );

		$this->assertNotEmpty( $this->http->paths );
		$this->assertTrue( $response['success'] );
	}

	/**
	 * @testdox Blocks endpoint answers with a valid response instead of a 500 when the PostNL API errors.
	 */
	public function test_blocks_api_error_returns_valid_response(): void {
		$this->http->failure = Lookup_Http_Client::problem( 400, 'Invalid ApiKey test-key for postcode 6591 BA' );

		$response = $this->run_blocks( 'NL', '6591 BA' );

		$this->assertNotEmpty( $this->http->paths );
		$this->assertTrue( $response['success'] );
		$this->assertFalse( $response['data']['show_container'] );
		$this->assertSame( array(), $response['data']['delivery_options'] );
	}

	/**
	 * @testdox Blocks endpoint logs a PostNL API error while plugin logging is off.
	 */
	public function test_blocks_api_error_is_logged_with_plugin_logging_off(): void {
		$this->http->failure = Lookup_Http_Client::problem( 400, 'Invalid ApiKey test-key for postcode 6591 BA' );

		$this->run_blocks( 'NL', '6591 BA' );

		$this->assert_failure_logged( 'blocks' );
	}

	/**
	 * @testdox Neither checkout logs a failure when the lookup succeeds.
	 */
	public function test_successful_lookup_logs_nothing(): void {
		$this->run_classic( 'NL', '6591 BA' );
		$this->run_blocks( 'NL', '6591 BA' );

		$this->assertSame( array(), $this->logged_failures() );
	}

	/**
	 * @testdox Classic checkout sends no lookup and clears the PostNL session without a validated API key.
	 */
	public function test_classic_sends_no_lookup_without_a_validated_key(): void {
		$this->clear_validated_api_key();

		$this->run_classic( 'NL', '6591 BA' );

		$this->assertSame( array(), $this->http->paths );
		$this->assertSame( array(), $this->logged_failures() );
		$this->assertSame( 0, wc_notice_count( 'error' ) );
	}

	/**
	 * @testdox Without a validated API key both checkouts drop an address marker and a validated address left in the session.
	 */
	public function test_checkouts_drop_a_stale_address_check_without_a_validated_key(): void {
		$this->clear_validated_api_key();

		$this->seed_address_check();
		$this->run_classic( 'NL', '6591 BA' );
		$this->assert_address_check_cleared( 'classic' );

		$this->seed_address_check();
		$response = $this->run_blocks( 'NL', '6591 BA' );
		$this->assert_address_check_cleared( 'blocks' );

		$this->assertFalse( $response['data']['show_container'] );
		$this->assertSame( array(), $this->http->paths );
	}

	/**
	 * Leave an invalid address marker and a validated address in the session, as an
	 * earlier checkout with a validated key would have.
	 */
	private function seed_address_check(): void {
		WC()->session->set( POSTNL_SETTINGS_ID . '_invalid_address_marker', true );
		WC()->session->set( POSTNL_SETTINGS_ID . '_validated_address', array( 'city' => 'Teststad' ) );
	}

	/**
	 * Assert the address check left in the session is gone.
	 *
	 * @param string $checkout Checkout type, for the failure message.
	 */
	private function assert_address_check_cleared( string $checkout ): void {
		$this->assertNull( WC()->session->get( POSTNL_SETTINGS_ID . '_invalid_address_marker' ), "The {$checkout} checkout must drop the invalid address marker." );
		$this->assertNull( WC()->session->get( POSTNL_SETTINGS_ID . '_validated_address' ), "The {$checkout} checkout must drop the validated address." );
	}
}
