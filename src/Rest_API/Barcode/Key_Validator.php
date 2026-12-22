<?php
/**
 * Class Rest_API\Barcode\Key_Validator file.
 *
 * Requests one barcode from the V4 Barcode API (POST /shipment/delivery/v4/barcode)
 * with a candidate API key to verify that PostNL accepts it. Used when a merchant
 * enters an API key in the settings, before the plugin starts using it.
 *
 * @package PostNLWooCommerce\Rest_API\Barcode
 */

namespace PostNLWooCommerce\Rest_API\Barcode;

use Postnl\Sdk\Client\PostnlClientInterface;
use Postnl\Sdk\Exception\Auth\AuthExceptionInterface;
use Postnl\Sdk\Exception\Client\ClientErrorExceptionInterface;
use Postnl\Sdk\Exception\Retry\RetryableExceptionInterface;
use Postnl\Sdk\Service\Barcode\Response\BarcodesResponseInterface;
use Postnl\Sdk\Service\Barcode\V4\Request\BarcodeRequest;
use PostNLWooCommerce\Main;
use PostNLWooCommerce\Rest_API\SDK\Logger_Adapter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Key_Validator
 */
class Key_Validator {

	/**
	 * Validation reasons. A single value describes the outcome so the save path
	 * and the AJAX endpoint classify a response identically and can never tell a
	 * merchant two different things about the same call.
	 */
	const REASON_VALID       = 'valid';
	const REASON_MISSING     = 'missing';
	const REASON_INVALID     = 'invalid';
	const REASON_UNREACHABLE = 'unreachable';
	const REASON_REJECTED    = 'rejected';

	/**
	 * Validate an API key by requesting one barcode from the V4 Barcode API.
	 *
	 * The environment and the customer details are taken from the caller rather
	 * than the stored settings, so a key entered together with new customer details,
	 * or while switching environments, is checked against what it will be used with.
	 *
	 * @param string $api_key       The API key to test.
	 * @param string $customer_code Customer code from settings.
	 * @param string $customer_num  Customer number from settings.
	 * @param bool   $is_sandbox    Whether to test against the sandbox environment.
	 *
	 * @return true|\WP_Error True when the key is valid, otherwise a WP_Error whose
	 *                        code is one of the REASON_* slugs.
	 */
	public static function validate( $api_key, $customer_code, $customer_num, $is_sandbox = false ) {
		// Strip control characters (incl. CR/LF) before the value is used as an
		// HTTP header, so a crafted on-blur request cannot attempt header
		// manipulation. Real keys never contain them, so this only cleans junk.
		$api_key       = (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', trim( (string) $api_key ) );
		$customer_code = trim( (string) $customer_code );
		$customer_num  = trim( (string) $customer_num );

		if ( '' === $customer_code || '' === $customer_num ) {
			return static::error( self::REASON_MISSING );
		}

		if ( '' === $api_key ) {
			return static::error( self::REASON_INVALID );
		}

		try {
			$response = static::client( $api_key, $customer_code, $customer_num, (bool) $is_sandbox )
				->barcodes()
				->generateBarcodes(
					new BarcodeRequest(
						customerNumber: $customer_num,
						customerCode: $customer_code,
						serieStart: '000000000',
						serieEnd: '999999999',
						numberOfBarcodes: 1
					)
				);

			$reason = self::classify_response( $response );
		} catch ( \Throwable $e ) {
			$reason = self::classify_exception( $e );
		}

		return self::REASON_VALID === $reason ? true : static::error( $reason );
	}

	/**
	 * Build the SDK client the check runs on.
	 *
	 * Client_Factory reads the customer details from the object it is given, so the
	 * check is handed the values under test instead of the stored settings. The
	 * request and response go to the PostNL log through the SDK logger.
	 *
	 * @since 6.0.0
	 *
	 * @param string $api_key       The API key to test.
	 * @param string $customer_code Customer code to send.
	 * @param string $customer_num  Customer number to send.
	 * @param bool   $is_sandbox    Whether to target the sandbox environment.
	 *
	 * @return PostnlClientInterface
	 */
	protected static function client(
		#[\SensitiveParameter]
		string $api_key,
		string $customer_code,
		string $customer_num,
		bool $is_sandbox
	): PostnlClientInterface {
		$credentials = new class( $customer_code, $customer_num ) {

			/**
			 * Customer code under test.
			 *
			 * @var string
			 */
			private $customer_code;

			/**
			 * Customer number under test.
			 *
			 * @var string
			 */
			private $customer_num;

			/**
			 * Store the customer details.
			 *
			 * @param string $customer_code Customer code.
			 * @param string $customer_num  Customer number.
			 */
			public function __construct( string $customer_code, string $customer_num ) {
				$this->customer_code = $customer_code;
				$this->customer_num  = $customer_num;
			}

			/**
			 * Customer code under test.
			 *
			 * @return string
			 */
			public function get_customer_code() {
				return $this->customer_code;
			}

			/**
			 * Customer number under test.
			 *
			 * @return string
			 */
			public function get_customer_num() {
				return $this->customer_num;
			}
		};

		$factory = new Key_Check_Client_Factory( $credentials, new Logger_Adapter( Main::get_logger() ) );

		return $factory->build( $api_key, $is_sandbox );
	}

	/**
	 * Classify a successful Barcode API response.
	 *
	 * A response without a barcode means PostNL never minted one, so there is no
	 * proof the key works: that reads as "could not check", not as a bad key.
	 *
	 * @since 6.0.0
	 *
	 * @param BarcodesResponseInterface $response SDK barcode response.
	 *
	 * @return string One of the REASON_* slugs.
	 */
	protected static function classify_response( BarcodesResponseInterface $response ) {
		foreach ( $response->barcodes()->all() as $barcode ) {
			if ( '' !== trim( $barcode->get() ) ) {
				return self::REASON_VALID;
			}
		}

		return self::REASON_UNREACHABLE;
	}

	/**
	 * Classify a failed Barcode API call.
	 *
	 * The order matters, because the SDK marks a 401 and a 429 as client errors too:
	 * an authentication failure is a bad key, anything retryable (rate limit, timeout,
	 * server error, transport failure) is an outage, and any other 4xx means PostNL
	 * understood the request and refused it, most often because the customer details
	 * do not go with this key. Anything else, such as a response the SDK could not
	 * read, gave no verdict on the key.
	 *
	 * @since 6.0.0
	 *
	 * @param \Throwable $e Exception thrown by the SDK call.
	 *
	 * @return string One of the REASON_* slugs.
	 */
	protected static function classify_exception( \Throwable $e ) {
		if ( $e instanceof AuthExceptionInterface ) {
			return self::REASON_INVALID;
		}

		if ( $e instanceof RetryableExceptionInterface ) {
			return self::REASON_UNREACHABLE;
		}

		if ( $e instanceof ClientErrorExceptionInterface ) {
			return self::REASON_REJECTED;
		}

		return self::REASON_UNREACHABLE;
	}

	/**
	 * Build the WP_Error for a non-valid reason, carrying the reason as its code
	 * and the merchant-facing sentence as its message.
	 *
	 * @param string $reason One of the REASON_* slugs.
	 *
	 * @return \WP_Error
	 */
	protected static function error( $reason ) {
		return new \WP_Error( $reason, self::reason_message( $reason ) );
	}

	/**
	 * Merchant-facing sentence for a validation reason. Kept as the single source
	 * so the save-time notice and the on-blur endpoint word the same outcome the
	 * same way.
	 *
	 * @param string $reason One of the REASON_* slugs.
	 *
	 * @return string
	 */
	public static function reason_message( $reason ) {
		switch ( $reason ) {
			case self::REASON_MISSING:
				return __( 'Fill in your Customer Code and Customer Number first, then check the key again.', 'postnl-for-woocommerce' );

			case self::REASON_REJECTED:
				return __( 'PostNL could not process the check. This usually means the Customer Code or Customer Number does not match this key.', 'postnl-for-woocommerce' );

			case self::REASON_UNREACHABLE:
				return __( 'We could not reach PostNL to check the key. Please try again in a few minutes.', 'postnl-for-woocommerce' );

			case self::REASON_INVALID:
			default:
				return __( 'The newly entered API key is invalid. Please check the key and enter it again.', 'postnl-for-woocommerce' );
		}
	}
}
