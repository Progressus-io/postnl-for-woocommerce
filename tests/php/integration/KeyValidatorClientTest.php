<?php
/**
 * Integration tests for the SDK client the new API key check builds.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Rest_API\Barcode\Key_Validator;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;
use PostNLWooCommerce\Tests\Support\Refusing_Proxy;

/**
 * The key check calls PostNL once on the environment under test and logs the
 * call without the key. A local proxy answers, so no request reaches PostNL.
 */
class KeyValidatorClientTest extends IntegrationTestCase {

	use Refusing_Proxy;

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
	 * Messages the plugin logger wrote.
	 *
	 * @var string[]
	 */
	private $written = array();

	/**
	 * Turn logging on and run the local proxy.
	 */
	protected function setUp(): void {
		parent::setUp();

		$settings            = Settings::get_instance();
		$this->orig_settings = $settings->settings;

		$settings->settings['enable_logging'] = 'yes';

		add_filter( 'postnl_logger_write_message', array( $this, 'capture_write' ) );
		add_filter( 'woocommerce_logger_log_message', '__return_null' );

		$this->start_refusing_proxy();
	}

	/**
	 * Restore global state.
	 */
	protected function tearDown(): void {
		$this->stop_refusing_proxy();

		remove_filter( 'postnl_logger_write_message', array( $this, 'capture_write' ) );
		remove_filter( 'woocommerce_logger_log_message', '__return_null' );

		Settings::get_instance()->settings = $this->orig_settings;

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
	 * PostNL host for each environment.
	 *
	 * @return array<string, array{bool, string}>
	 */
	public static function environments(): array {
		return array(
			'sandbox'    => array( true, 'api-sandbox.postnl.nl' ),
			'production' => array( false, 'api.postnl.nl' ),
		);
	}

	/**
	 * The merchant waits for this call while saving settings, so an outage must end it at once.
	 *
	 * @testdox During an outage the key check tries $host once and reports it could not check.
	 * @dataProvider environments
	 *
	 * @param bool   $is_sandbox Environment under test.
	 * @param string $host       PostNL host for it.
	 */
	public function test_outage_ends_the_check_after_one_attempt( bool $is_sandbox, string $host ): void {
		$result = Key_Validator::validate( self::API_KEY, 'DEVC', '11223344', $is_sandbox );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( Key_Validator::REASON_UNREACHABLE, $result->get_error_code() );
		$this->assertSame( array( $host ), $this->proxied_hosts() );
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
