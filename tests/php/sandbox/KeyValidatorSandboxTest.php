<?php
/**
 * Sandbox tests for Rest_API\Barcode\Key_Validator.
 *
 * @package PostNLWooCommerce\Tests\Sandbox
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Sandbox;

use Postnl\Sdk\Client\PostnlClientInterface;
use PostNLWooCommerce\Rest_API\Barcode\Key_Validator;
use PostNLWooCommerce\Rest_API\SDK\Client_Factory;
use PostNLWooCommerce\Tests\Support\Sandbox_Test_Case;

/**
 * @coversNothing
 */
class KeyValidatorSandboxTest extends Sandbox_Test_Case {

	/**
	 * @testdox The V4 barcode endpoint accepts the sandbox key
	 */
	public function test_sandbox_key_is_valid(): void {
		$this->throttle();

		$this->assertTrue( Sandbox_Key_Validator::validate( $this->api_key, $this->customer_code, $this->customer_number, true ) );
	}

	/**
	 * @testdox The V4 barcode endpoint rejects a made-up key as invalid
	 */
	public function test_made_up_key_is_invalid(): void {
		$this->throttle();

		$this->assertSame(
			Key_Validator::REASON_INVALID,
			Sandbox_Key_Validator::validate( 'not-a-real-postnl-key', $this->customer_code, $this->customer_number, true )
		);
	}

	/**
	 * @testdox The V4 barcode endpoint rejects the sandbox key with a customer code that is not its own
	 */
	public function test_wrong_customer_code_is_rejected(): void {
		$this->throttle();

		$this->assertSame(
			Key_Validator::REASON_REJECTED,
			Sandbox_Key_Validator::validate( $this->api_key, 'ZZZZ', $this->customer_number, true )
		);
	}
}

/**
 * Key_Validator on the real sandbox, without the WordPress logger, returning the
 * reason slug instead of a WP_Error.
 */
class Sandbox_Key_Validator extends Key_Validator {

	/**
	 * Build the client without a logger, which needs WordPress.
	 *
	 * @param string $api_key       The API key to test.
	 * @param string $customer_code Customer code to send.
	 * @param string $customer_num  Customer number to send.
	 * @param bool   $is_sandbox    Whether to target the sandbox environment.
	 *
	 * @return PostnlClientInterface
	 */
	protected static function client( string $api_key, string $customer_code, string $customer_num, bool $is_sandbox ): PostnlClientInterface {
		$credentials = new class( $customer_code, $customer_num ) {

			/**
			 * Store the customer details.
			 *
			 * @param string $customer_code Customer code.
			 * @param string $customer_num  Customer number.
			 */
			public function __construct( private string $customer_code, private string $customer_num ) {}

			/**
			 * Customer code.
			 *
			 * @return string
			 */
			public function get_customer_code() {
				return $this->customer_code;
			}

			/**
			 * Customer number.
			 *
			 * @return string
			 */
			public function get_customer_num() {
				return $this->customer_num;
			}
		};

		return ( new Client_Factory( $credentials ) )->build( $api_key, $is_sandbox );
	}

	/**
	 * Return the reason itself instead of a WP_Error.
	 *
	 * @param string $reason One of the REASON_* slugs.
	 *
	 * @return string
	 */
	protected static function error( $reason ) {
		return $reason;
	}
}
