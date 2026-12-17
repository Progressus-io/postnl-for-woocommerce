<?php
/**
 * Integration tests for the API key the postcode check sends.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Frontend\Container;
use PostNLWooCommerce\Rest_API\Legacy\Postcode_Check_Service;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;
use PostNLWooCommerce\Tests\Support\Validated_Api_Key;

/**
 * The postcode check sends the validated API key only, and is skipped without one.
 */
class PostcodeCheckApiKeyTest extends IntegrationTestCase {

	use Validated_Api_Key;

	/**
	 * Settings restored on teardown.
	 *
	 * @var array
	 */
	private $orig_settings = array();

	/**
	 * Headers of the requests sent to the PostNL API.
	 *
	 * @var array<int, array>
	 */
	private $sent_headers = array();

	/**
	 * Store an old key and fake the PostNL API.
	 */
	protected function setUp(): void {
		parent::setUp();

		$settings            = Settings::get_instance();
		$this->orig_settings = $settings->settings;

		$settings->settings['environment_mode'] = 'sandbox';
		$settings->settings['api_keys']         = 'OLD-KEY';
		$settings->settings['api_keys_sandbox'] = 'OLD-KEY';

		if ( null === WC()->session ) {
			WC()->initialize_session();
		}

		add_filter( 'pre_http_request', array( $this, 'fake_postnl_api' ), 10, 3 );
	}

	/**
	 * Restore global state.
	 */
	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake_postnl_api' ), 10 );

		WC()->session->__unset( POSTNL_SETTINGS_ID . '_invalid_address_marker' );
		WC()->session->__unset( POSTNL_SETTINGS_ID . '_validated_address' );

		$this->clear_validated_api_key();
		Settings::get_instance()->settings = $this->orig_settings;

		parent::tearDown();
	}

	/**
	 * Record the request headers and answer with an empty postcode check result.
	 *
	 * @param false|array $preempt Short-circuit value.
	 * @param array       $args    Request arguments.
	 * @param string      $url     Request URL.
	 *
	 * @return false|array
	 */
	public function fake_postnl_api( $preempt, $args, $url ) {
		if ( false === strpos( $url, 'postnl.nl' ) ) {
			return $preempt;
		}

		$this->sent_headers[] = $args['headers'];

		return array(
			'headers'  => array(),
			'body'     => '[]',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Checkout post data for an NL address.
	 *
	 * @return array
	 */
	private function post_data(): array {
		return array(
			'shipping_country'      => 'NL',
			'shipping_postcode'     => '6591 BA',
			'shipping_house_number' => '1',
			'shipping_address_2'    => '',
		);
	}

	/**
	 * @testdox The postcode check sends the validated API key, not the old one.
	 */
	public function test_sends_the_validated_api_key(): void {
		$this->set_validated_api_key( 'NEW-KEY' );

		( new Postcode_Check_Service() )->check( $this->post_data() );

		$this->assertCount( 1, $this->sent_headers );
		$this->assertSame( 'NEW-KEY', $this->sent_headers[0]['apikey'] );
	}

	/**
	 * @testdox The postcode check never falls back to the old key when the entered key is not validated.
	 */
	public function test_never_sends_the_old_key(): void {
		Settings::get_instance()->settings['api_keys_sandbox_new'] = 'UNCHECKED-KEY';

		( new Postcode_Check_Service() )->check( $this->post_data() );

		$this->assertCount( 1, $this->sent_headers );
		$this->assertSame( '', $this->sent_headers[0]['apikey'] );
	}

	/**
	 * @testdox Without a validated API key the checkout skips the postcode check and leaves the address unmarked.
	 */
	public function test_checkout_skips_postcode_check_without_validated_key(): void {
		Settings::get_instance()->settings['api_keys_sandbox_new'] = 'UNCHECKED-KEY';

		( new Container( false ) )->validated_address( $this->post_data() );

		$this->assertCount( 0, $this->sent_headers );
		$this->assertNull( WC()->session->get( POSTNL_SETTINGS_ID . '_invalid_address_marker' ) );
	}

	/**
	 * @testdox Without a validated API key an earlier check result in the session is cleared, so it can't overwrite a new address.
	 */
	public function test_skipped_postcode_check_clears_an_earlier_result(): void {
		Settings::get_instance()->settings['api_keys_sandbox_new'] = 'UNCHECKED-KEY';
		WC()->session->set(
			POSTNL_SETTINGS_ID . '_validated_address',
			array(
				'city'                      => 'Utrecht',
				'street'                    => 'Oudegracht',
				'house_number'              => '1',
				'ship_to_different_address' => false,
			)
		);
		WC()->session->set( POSTNL_SETTINGS_ID . '_invalid_address_marker', true );

		( new Container( false ) )->validated_address( $this->post_data() );

		$this->assertCount( 0, $this->sent_headers );
		$this->assertNull( WC()->session->get( POSTNL_SETTINGS_ID . '_validated_address' ) );
		$this->assertNull( WC()->session->get( POSTNL_SETTINGS_ID . '_invalid_address_marker' ) );
	}

	/**
	 * @testdox With a validated API key the checkout runs the postcode check.
	 */
	public function test_checkout_runs_postcode_check_with_validated_key(): void {
		$this->set_validated_api_key( 'NEW-KEY' );

		( new Container( false ) )->validated_address( $this->post_data() );

		$this->assertCount( 1, $this->sent_headers );
		$this->assertSame( 'NEW-KEY', $this->sent_headers[0]['apikey'] );
	}
}
