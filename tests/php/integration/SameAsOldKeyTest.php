<?php
/**
 * Integration tests for a new API key equal to the old one: the banner stays,
 * the on-blur check answers without calling PostNL, and a sandbox save clears
 * the validated state.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use Http\Discovery\Psr18ClientDiscovery;
use PostNLWooCommerce\Admin\Api_Key_Banner;
use PostNLWooCommerce\Admin\Api_Key_Check;
use PostNLWooCommerce\Rest_API\Service_Factory;
use PostNLWooCommerce\Shipping_Method\PostNL;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;
use PostNLWooCommerce\Tests\Support\Recording_Http_Client;
use PostNLWooCommerce\Tests\Support\Recording_Http_Client_Strategy;

/**
 * A key equal to the old key never counts as validated.
 */
class SameAsOldKeyTest extends IntegrationTestCase {

	/**
	 * Old production key.
	 */
	const OLD_KEY = 'OLDKEY-SAME-123';

	/**
	 * Old sandbox key.
	 */
	const OLD_SANDBOX_KEY = 'OLDSANDBOX-SAME-123';

	/**
	 * Stored plugin option before the test.
	 *
	 * @var mixed
	 */
	private $orig_option;

	/**
	 * Settings singleton's loaded option array before the test.
	 *
	 * @var array
	 */
	private $orig_settings = array();

	/**
	 * Current user before the test.
	 *
	 * @var int
	 */
	private $orig_user = 0;

	/**
	 * Shop manager created for the test.
	 *
	 * @var int
	 */
	private $user_id = 0;

	/**
	 * HTTP discovery strategies in place before the test.
	 *
	 * @var array
	 */
	private $orig_strategies = array();

	/**
	 * Recording HTTP double, so any call to PostNL is seen and never sent.
	 *
	 * @var Recording_Http_Client
	 */
	private $http;

	/**
	 * HTTPS_PROXY before the test, or false when unset.
	 *
	 * @var string|false
	 */
	private $orig_proxy = false;

	/**
	 * Store the old keys, log in a shop manager and fake the PostNL API.
	 */
	protected function setUp(): void {
		parent::setUp();

		// A Guzzle client built without discovery would skip the double; this proxy refuses it instead of reaching PostNL.
		$this->orig_proxy = getenv( 'HTTPS_PROXY' );
		putenv( 'HTTPS_PROXY=http://127.0.0.1:9' );

		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$this->orig_option   = get_option( 'woocommerce_postnl_settings' );
		$this->orig_settings = Settings::get_instance()->settings;
		$this->orig_user     = get_current_user_id();

		update_option(
			'woocommerce_postnl_settings',
			array(
				'environment_mode' => 'production',
				'api_keys'         => self::OLD_KEY,
				'api_keys_sandbox' => self::OLD_SANDBOX_KEY,
				'customer_code'    => 'DEVC',
				'customer_num'     => '11223344',
			)
		);
		Settings::get_instance()->init_settings();

		$this->user_id = (int) wp_insert_user(
			array(
				'user_login' => 'postnl_same_key_' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => 'shop_manager',
			)
		);
		wp_set_current_user( $this->user_id );

		$this->http                             = new Recording_Http_Client( '{"barcodes":["3SDEVC1234567"]}' );
		Recording_Http_Client_Strategy::$client = $this->http;
		$this->orig_strategies                  = (array) Psr18ClientDiscovery::getStrategies();
		Psr18ClientDiscovery::prependStrategy( Recording_Http_Client_Strategy::class );
	}

	/**
	 * Restore global state.
	 */
	protected function tearDown(): void {
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', array( $this, 'ajax_die_handler' ) );
		remove_filter( 'postnl_sdk_enable_smart_returns', '__return_true' );

		Psr18ClientDiscovery::setStrategies( $this->orig_strategies );
		Recording_Http_Client_Strategy::$client = null;

		$settings = Settings::get_instance();
		$settings->set_api_key_new_validated( false, null, false );
		$settings->set_api_key_new_validated( false, null, true );
		delete_transient( 'postnl_key_check_' . $this->user_id );

		wp_set_current_user( $this->orig_user );
		wp_delete_user( $this->user_id );

		unset( $GLOBALS['current_screen'] );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		if ( false === $this->orig_option ) {
			delete_option( 'woocommerce_postnl_settings' );
		} else {
			update_option( 'woocommerce_postnl_settings', $this->orig_option );
		}
		$settings->settings = $this->orig_settings;

		putenv( false === $this->orig_proxy ? 'HTTPS_PROXY' : 'HTTPS_PROXY=' . $this->orig_proxy );

		parent::tearDown();
	}

	/**
	 * Replace the AJAX wp_die() so the test keeps running.
	 *
	 * @return callable
	 */
	public function ajax_die_handler() {
		return static function () {
			throw new \Error( 'wp_die' );
		};
	}

	/**
	 * Screens the banner appears on.
	 *
	 * @return array<string, array{string, array<string, string>}>
	 */
	public static function banner_screens(): array {
		return array(
			'PostNL settings'      => array( 'woocommerce_page_wc-settings', array( 'section' => 'postnl' ) ),
			'orders list (legacy)' => array( 'edit-shop_order', array() ),
			'orders list (HPOS)'   => array( 'woocommerce_page_wc-orders', array() ),
		);
	}

	/**
	 * A key saved before the same-as-old rule can still have a validated hash. The
	 * banner must ignore it.
	 *
	 * @testdox The banner stays up when the new key equals the old key, on the $screen_id screen.
	 * @dataProvider banner_screens
	 *
	 * @param string                $screen_id Screen ID.
	 * @param array<string, string> $query     Query arguments for the screen.
	 */
	public function test_banner_stays_for_a_same_as_old_key( string $screen_id, array $query ): void {
		$this->store_new_key( self::OLD_KEY );
		update_option( Settings::NEW_API_KEY_VALIDATED_HASH_OPTION, hash( 'sha256', self::OLD_KEY ) );

		$this->assertStringContainsString( 'postnl-new-api-key-banner', $this->render_banner( $screen_id, $query ) );
	}

	/**
	 * Control for the test above: the same setup with a different, validated key hides the banner.
	 *
	 * @testdox The banner hides once a different new key is validated, on the $screen_id screen.
	 * @dataProvider banner_screens
	 *
	 * @param string                $screen_id Screen ID.
	 * @param array<string, string> $query     Query arguments for the screen.
	 */
	public function test_banner_hides_for_a_validated_new_key( string $screen_id, array $query ): void {
		$this->store_new_key( 'NEWKEY-SAME-456' );
		update_option( Settings::NEW_API_KEY_VALIDATED_HASH_OPTION, hash( 'sha256', 'NEWKEY-SAME-456' ) );

		$this->assertSame( '', trim( $this->render_banner( $screen_id, $query ) ) );
	}

	/**
	 * A hash stored for the old key before the same-as-old rule must not route any flow to V4.
	 *
	 * @testdox V4 routing stays off when the new key equals the old key and turns on for a different validated key.
	 */
	public function test_v4_routing_follows_the_same_as_old_rule(): void {
		if ( ! class_exists( \Postnl\Sdk\Client\ClientBuilder::class ) ) {
			$this->markTestSkipped( 'The PostNL SDK is not installed, so no flow can run on V4.' );
		}
		add_filter( 'postnl_sdk_enable_smart_returns', '__return_true' );

		$this->store_new_key( self::OLD_KEY );
		update_option( Settings::NEW_API_KEY_VALIDATED_HASH_OPTION, hash( 'sha256', self::OLD_KEY ) );
		$this->assertFalse( ( new Service_Factory( Settings::get_instance() ) )->uses_v4_for( 'smart_returns' ) );

		$this->store_new_key( 'NEWKEY-SAME-456' );
		update_option( Settings::NEW_API_KEY_VALIDATED_HASH_OPTION, hash( 'sha256', 'NEWKEY-SAME-456' ) );
		$this->assertTrue( ( new Service_Factory( Settings::get_instance() ) )->uses_v4_for( 'smart_returns' ) );
	}

	/**
	 * Environments the on-blur check runs in, with the old key for each.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function environments(): array {
		return array(
			'production' => array( 'production', self::OLD_KEY ),
			'sandbox'    => array( 'sandbox', self::OLD_SANDBOX_KEY ),
		);
	}

	/**
	 * @testdox The on-blur check answers Same as old key in $environment without calling PostNL or counting against the limit.
	 * @dataProvider environments
	 *
	 * @param string $environment Environment posted by the settings screen.
	 * @param string $old_key     Old key for that environment.
	 */
	public function test_on_blur_check_answers_same_without_calling_postnl( string $environment, string $old_key ): void {
		$response = $this->run_key_check( $environment, $old_key );

		$this->assertTrue( $response['success'] ?? false );
		$this->assertSame( 'Same', $response['data']['header'] ?? null );
		$this->assertSame( 'Same as old key', $response['data']['label'] ?? null );
		$this->assertNull( $this->http->last_request, 'A same-as-old key must not reach PostNL.' );
		$this->assertFalse( get_transient( 'postnl_key_check_' . $this->user_id ), 'A same-as-old key must not count against the rate limit.' );
	}

	/**
	 * Control for the test above: a different key does reach PostNL.
	 *
	 * @testdox The on-blur check calls PostNL for a key that differs from the old one.
	 */
	public function test_on_blur_check_calls_postnl_for_a_different_key(): void {
		$response = $this->run_key_check( 'sandbox', 'NEWKEY-SAME-456' );

		$this->assertSame( 'Yes', $response['data']['header'] ?? null );
		$this->assertNotNull( $this->http->last_request );
	}

	/**
	 * @testdox Saving the old sandbox key as the sandbox key clears its validated state and shows Same as old key.
	 */
	public function test_saving_the_old_sandbox_key_clears_its_validated_state(): void {
		update_option( Settings::NEW_API_KEY_VALIDATED_HASH_OPTION . '_sandbox', hash( 'sha256', self::OLD_SANDBOX_KEY ) );

		// Complete customer details, so only the same-as-old rule can stop the live check.
		$_POST['woocommerce_postnl_environment_mode']     = 'sandbox';
		$_POST['woocommerce_postnl_api_keys_sandbox_new'] = self::OLD_SANDBOX_KEY;
		$_POST['woocommerce_postnl_customer_code']        = 'DEVC';
		$_POST['woocommerce_postnl_customer_num']         = '11223344';

		( new PostNL() )->process_admin_options();

		$settings = Settings::get_instance();

		$this->assertSame( '', (string) get_option( Settings::NEW_API_KEY_VALIDATED_HASH_OPTION . '_sandbox', '' ) );
		$this->assertFalse( $settings->is_api_key_new_validated_value( self::OLD_SANDBOX_KEY, true ) );
		$this->assertSame( 'Same', $settings->get_new_key_status( true )['header'] );
		$this->assertNull( $this->http->last_request, 'Saving the old key must not reach PostNL.' );
	}

	/**
	 * Store a new production key next to the old keys and reload the singleton.
	 *
	 * @param string $key New key.
	 */
	private function store_new_key( string $key ): void {
		$stored                 = (array) get_option( 'woocommerce_postnl_settings' );
		$stored['api_keys_new'] = $key;
		update_option( 'woocommerce_postnl_settings', $stored );
		Settings::get_instance()->init_settings();
	}

	/**
	 * Render the banner on a screen and return its markup.
	 *
	 * @param string                $screen_id Screen ID.
	 * @param array<string, string> $query     Query arguments for the screen.
	 *
	 * @return string
	 */
	private function render_banner( string $screen_id, array $query ): string {
		$_GET = $query;
		\WP_Screen::get( $screen_id )->set_current_screen();

		$banner = ( new \ReflectionClass( Api_Key_Banner::class ) )->newInstanceWithoutConstructor();

		ob_start();
		$banner->maybe_render();

		return (string) ob_get_clean();
	}

	/**
	 * Call the on-blur key check endpoint and return its decoded JSON response.
	 *
	 * @param string $environment Environment posted by the settings screen.
	 * @param string $key         Key typed into the field.
	 *
	 * @return array
	 */
	private function run_key_check( string $environment, string $key ): array {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'ajax_die_handler' ) );

		$_POST = array(
			'nonce'         => wp_create_nonce( Api_Key_Check::NONCE_ACTION ),
			'environment'   => $environment,
			'api_key'       => $key,
			'customer_code' => 'DEVC',
			'customer_num'  => '11223344',
		);
		$_REQUEST = $_POST;

		$check = ( new \ReflectionClass( Api_Key_Check::class ) )->newInstanceWithoutConstructor();

		ob_start();
		try {
			$check->handle();
		} catch ( \Error $e ) {
			$this->assertSame( 'wp_die', $e->getMessage() );
		} finally {
			$output = (string) ob_get_clean();
		}

		return (array) json_decode( $output, true );
	}
}
