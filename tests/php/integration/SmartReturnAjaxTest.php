<?php
/**
 * Integration tests for the "Send email with Smart Return" request on the order screen.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Emails\WC_Email_Smart_Return;
use PostNLWooCommerce\Order\Single;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;
use PostNLWooCommerce\Tests\Support\Fake_V4_Transport;
use PostNLWooCommerce\Tests\Support\Recording_Http_Client;
use PostNLWooCommerce\Tests\Support\Validated_Api_Key;

/**
 * Runs the AJAX handler with a fake PostNL and a mailer that keeps the message.
 *
 * @covers \PostNLWooCommerce\Order\Single::postnl_send_smart_return_email
 */
class SmartReturnAjaxTest extends IntegrationTestCase {

	use Fake_V4_Transport;
	use Validated_Api_Key;

	/**
	 * Backup of the settings singleton's loaded option array.
	 *
	 * @var array
	 */
	private $orig_settings = array();

	/**
	 * Backups of the store options changed by setUp().
	 *
	 * @var array<string, mixed>
	 */
	private $orig_options = array();

	/**
	 * Mailer in place before the test.
	 *
	 * @var mixed
	 */
	private $orig_mailer;

	/**
	 * WooCommerce emails registered before the test.
	 *
	 * @var array
	 */
	private $orig_emails = array();

	/**
	 * Orders created during the test.
	 *
	 * @var int[]
	 */
	private $order_ids = array();

	/**
	 * Set up an NL store with Smart Return on, a validated key and a mailer that sends nothing.
	 */
	protected function setUp(): void {
		parent::setUp();

		$store = array(
			'woocommerce_default_country' => 'NL',
			'woocommerce_store_address'   => 'Siriusdreef',
			'woocommerce_store_city'      => 'Hoofddorp',
			'woocommerce_store_postcode'  => '2132WT',
		);

		foreach ( $store as $option => $value ) {
			$this->orig_options[ $option ] = get_option( $option );
			update_option( $option, $value );
		}

		$settings            = Settings::get_instance();
		$this->orig_settings = $settings->settings;

		$settings->settings['environment_mode']      = 'sandbox';
		$settings->settings['activate_smart_return'] = 'yes';
		$this->set_validated_api_key( 'smart-return-test-key' );

		require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
		require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';

		$this->orig_mailer    = $GLOBALS['phpmailer'] ?? null;
		$GLOBALS['phpmailer'] = new class( true ) extends \PHPMailer\PHPMailer\PHPMailer {
			/**
			 * Built messages, in order.
			 *
			 * @var string[]
			 */
			public $messages = array();

			/**
			 * Keep the built message instead of sending it.
			 *
			 * @return bool
			 */
			public function postSend() {
				$this->messages[] = $this->getSentMIMEMessage();

				return true;
			}
		};

		// The plugin registers its email only when the site starts with an NL or BE store address.
		$this->orig_emails     = WC()->mailer()->emails;
		WC()->mailer()->emails = array( 'WC_Smart_Return_Email' => new WC_Email_Smart_Return() );

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'ajax_die_handler' ) );
	}

	/**
	 * Restore global state and remove the orders.
	 */
	protected function tearDown(): void {
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', array( $this, 'ajax_die_handler' ) );

		WC()->mailer()->emails = $this->orig_emails;
		$GLOBALS['phpmailer']  = $this->orig_mailer;
		$_POST                 = array();
		$_REQUEST              = array();

		foreach ( $this->order_ids as $id ) {
			wc_get_order( $id )->delete( true );
		}

		$this->restore_v4_transport();
		$this->clear_validated_api_key();
		Settings::get_instance()->settings = $this->orig_settings;

		foreach ( $this->orig_options as $option => $value ) {
			update_option( $option, $value );
		}

		parent::tearDown();
	}

	/**
	 * Replace the AJAX wp_die() so the test keeps running.
	 *
	 * @return callable
	 */
	public function ajax_die_handler() {
		// An \Error, because the handler wraps its success response in catch ( \Exception ).
		return static function () {
			throw new \Error( 'wp_die' );
		};
	}

	/**
	 * @testdox A Smart Return for a customer in $country is mailed with the printcode in the body and no PDF.
	 *
	 * @testWith ["NL"]
	 *           ["BE"]
	 *
	 * @param string $country Shipping country.
	 */
	public function test_the_printcode_is_mailed_in_the_body( string $country ): void {
		$http = $this->fake_return( 'PRINTCODE-BYTES' );

		$response = $this->send_smart_return( $country );

		$this->assertTrue( $response['success'] ?? false, 'The email must be sent: ' . wp_json_encode( $response ) );
		$this->assertCount( 1, $http->bodies, 'One return may be generated.' );
		$this->assertCount( 1, $GLOBALS['phpmailer']->messages );

		$message = $GLOBALS['phpmailer']->messages[0];
		$this->assertStringContainsString( '3SDEVCRET77', $message );
		$this->assertStringContainsString( base64_encode( 'PRINTCODE-BYTES' ), $message ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Matches the encoded email part.
		$this->assertStringContainsString( 'Content-Disposition: inline', $message );
		$this->assertStringNotContainsString( 'Content-Disposition: attachment', $message );
	}

	/**
	 * The button is hidden for this order, so only a direct request gets here.
	 *
	 * @testdox A Smart Return for a customer outside NL and BE answers with an error, without a request or an email.
	 */
	public function test_an_order_outside_nl_and_be_is_refused(): void {
		$http = $this->fake_return( 'PRINTCODE-BYTES' );

		$response = $this->send_smart_return( 'DE' );

		$this->assertFalse( $response['success'] ?? true );
		$this->assertStringContainsString( 'Smart Returns are only available for orders to the Netherlands and Belgium.', $response['data']['message'] ?? '' );
		$this->assertSame( array(), $http->bodies );
		$this->assertSame( array(), $GLOBALS['phpmailer']->messages );
	}

	/**
	 * @testdox An empty printcode from PostNL answers with an error and mails nothing.
	 */
	public function test_an_empty_printcode_is_not_mailed(): void {
		$this->fake_return( '' );

		$response = $this->send_smart_return( 'NL' );

		$this->assertFalse( $response['success'] ?? true );
		$this->assertStringContainsString( 'Printcode content is missing', $response['data']['message'] ?? '' );
		$this->assertSame( array(), $GLOBALS['phpmailer']->messages );
	}

	/**
	 * Answer the return request with one printcode.
	 *
	 * @param string $content Printcode image bytes.
	 * @return Recording_Http_Client
	 */
	private function fake_return( string $content ): Recording_Http_Client {
		$http = new Recording_Http_Client(
			(string) wp_json_encode(
				array(
					'items' => array(
						array(
							'barcode' => '3SDEVCRET77',
							'labels'  => array(
								array(
									'label'      => base64_encode( $content ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PostNL returns labels base64-encoded.
									'outputType' => 'png',
									'labelType'  => 'PrintcodeLabel',
								),
							),
						),
					),
				)
			)
		);
		$this->fake_v4_transport( $http );

		return $http;
	}

	/**
	 * Post the Smart Return request for a new order and return the decoded answer.
	 *
	 * @param string $country Shipping country.
	 * @return array
	 */
	private function send_smart_return( string $country ): array {
		$order = new \WC_Order();
		$order->set_billing_first_name( 'Jan' );
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_shipping_first_name( 'Jan' );
		$order->set_shipping_last_name( 'Jansen' );
		$order->set_shipping_address_1( 'Main Street' );
		$order->set_shipping_city( 'Amsterdam' );
		$order->set_shipping_postcode( 'BE' === $country ? '1000' : '1234AB' );
		$order->set_shipping_country( $country );
		$order->update_meta_data( '_shipping_house_number', '9' );
		$order->save();
		$this->order_ids[] = $order->get_id();

		$_POST    = array(
			'security' => wp_create_nonce( 'postnl_send_smart_return_email' ),
			'order_id' => (string) $order->get_id(),
		);
		$_REQUEST = $_POST;

		$single = new class() extends Single {
			/**
			 * Register no hooks.
			 */
			public function init_hooks() {}
		};

		ob_start();
		try {
			$single->postnl_send_smart_return_email();
		} catch ( \Error $e ) {
			$this->assertSame( 'wp_die', $e->getMessage() );
		} finally {
			$output = (string) ob_get_clean();
		}

		return (array) json_decode( $output, true );
	}
}
