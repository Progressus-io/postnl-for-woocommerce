<?php
/**
 * Integration tests for the SDK client the new API key check builds.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use Http\Discovery\Psr18ClientDiscovery;
use PostNLWooCommerce\Rest_API\Barcode\Key_Validator;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;
use PostNLWooCommerce\Tests\Support\Recording_Http_Client;
use PostNLWooCommerce\Tests\Support\Recording_Http_Client_Strategy;

/**
 * The key check sends the details under test through the plugin's SDK client
 * and logs the call without the key. No request leaves the test.
 */
class KeyValidatorClientTest extends IntegrationTestCase {

	/**
	 * API key under test.
	 */
	const API_KEY = 'keycheckclienttest0123456789abcdef';

	/**
	 * Backup of the settings singleton's loaded option array.
	 *
	 * @var array
	 */
	private $orig_settings = array();

	/**
	 * HTTP discovery strategies in place before the test.
	 *
	 * @var array
	 */
	private $orig_strategies = array();

	/**
	 * Recording HTTP double the SDK sends through.
	 *
	 * @var Recording_Http_Client
	 */
	private $http;

	/**
	 * Messages the plugin logger wrote.
	 *
	 * @var string[]
	 */
	private $written = array();

	/**
	 * HTTPS_PROXY before the test, or false when unset.
	 *
	 * @var string|false
	 */
	private $orig_proxy = false;

	/**
	 * Store other customer details than the ones under test and fake the PostNL API.
	 */
	protected function setUp(): void {
		parent::setUp();

		// A Guzzle client built without discovery would skip the double; this proxy refuses it instead of reaching PostNL.
		$this->orig_proxy = getenv( 'HTTPS_PROXY' );
		putenv( 'HTTPS_PROXY=http://127.0.0.1:9' );

		$settings            = Settings::get_instance();
		$this->orig_settings = $settings->settings;

		$settings->settings['customer_code']  = 'STOR';
		$settings->settings['customer_num']   = '99999999';
		$settings->settings['enable_logging'] = 'yes';

		$this->http                             = new Recording_Http_Client( '{"barcodes":["3SDEVC1234567"]}' );
		Recording_Http_Client_Strategy::$client = $this->http;
		$this->orig_strategies                  = (array) Psr18ClientDiscovery::getStrategies();
		Psr18ClientDiscovery::prependStrategy( Recording_Http_Client_Strategy::class );

		add_filter( 'postnl_logger_write_message', array( $this, 'capture_write' ) );
		add_filter( 'woocommerce_logger_log_message', '__return_null' );
	}

	/**
	 * Restore global state.
	 */
	protected function tearDown(): void {
		remove_filter( 'postnl_logger_write_message', array( $this, 'capture_write' ) );
		remove_filter( 'woocommerce_logger_log_message', '__return_null' );

		Psr18ClientDiscovery::setStrategies( $this->orig_strategies );
		Recording_Http_Client_Strategy::$client = null;

		Settings::get_instance()->settings = $this->orig_settings;

		putenv( false === $this->orig_proxy ? 'HTTPS_PROXY' : 'HTTPS_PROXY=' . $this->orig_proxy );

		parent::tearDown();
	}

	/**
	 * Record what the plugin logger writes.
	 *
	 * @param mixed $message Message to write.
	 *
	 * @return mixed
	 */
	public function capture_write( $message ) {
		$this->written[] = is_scalar( $message ) ? (string) $message : print_r( $message, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r

		return $message;
	}

	/**
	 * @testdox The sandbox check posts the key and customer details under test to the V4 barcode endpoint.
	 */
	public function test_sandbox_check_sends_the_details_under_test(): void {
		$this->assertTrue( Key_Validator::validate( self::API_KEY, 'DEVC', '11223344', true ) );

		$request = $this->http->last_request;
		$this->assertNotNull( $request, 'The check never reached the HTTP client.' );
		$this->assertSame( 'POST', $request->getMethod() );
		$this->assertSame( 'api-sandbox.postnl.nl', $request->getUri()->getHost() );
		$this->assertSame( '/shipment/delivery/v4/barcode', $request->getUri()->getPath() );
		$this->assertSame( self::API_KEY, $request->getHeaderLine( 'apikey' ) );
		$this->assertSame( 'DEVC', $this->http->bodies[0]['customerCode'] ?? null, 'The body must carry the customer code under test, not the stored one.' );
		$this->assertSame( '11223344', $this->http->bodies[0]['customerNumber'] ?? null, 'The body must carry the customer number under test, not the stored one.' );
	}

	/**
	 * @testdox The production check targets the production host.
	 */
	public function test_production_check_targets_the_production_host(): void {
		$this->assertTrue( Key_Validator::validate( self::API_KEY, 'DEVC', '11223344', false ) );

		$this->assertSame( 'api.postnl.nl', $this->http->last_request->getUri()->getHost() );
	}

	/**
	 * The SDK logs requests at debug level in sandbox only, so the sandbox call is the one to check.
	 *
	 * @testdox The sandbox check is written to the PostNL log without the key in clear.
	 */
	public function test_check_is_logged_without_the_key(): void {
		Key_Validator::validate( self::API_KEY, 'DEVC', '11223344', true );

		$log = implode( "\n", $this->written );

		$this->assertStringContainsString( '[postnl-v4]', $log );
		$this->assertStringContainsString( 'shipment/delivery/v4/barcode', $log );
		$this->assertStringNotContainsString( self::API_KEY, $log );
	}
}
