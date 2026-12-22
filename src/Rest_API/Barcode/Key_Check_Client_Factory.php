<?php
/**
 * Class Rest_API\Barcode\Key_Check_Client_Factory file.
 *
 * @package PostNLWooCommerce\Rest_API\Barcode
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Rest_API\Barcode;

use Postnl\Sdk\Client\ClientBuilder;
use Postnl\Sdk\Transport\GuzzleClientFactory;
use Postnl\Sdk\Transport\Retry\NoRetryPolicy;
use PostNLWooCommerce\Rest_API\SDK\Client_Factory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the SDK client for the API key check.
 *
 * The check runs inside the settings save and the key field's AJAX call, so it
 * makes one attempt with short timeouts and reports "unreachable" instead of
 * holding the request through the default retries.
 *
 * @since 6.0.0
 */
class Key_Check_Client_Factory extends Client_Factory {

	/**
	 * Seconds to wait for the whole response.
	 */
	const TIMEOUT = 15.0;

	/**
	 * Seconds to wait for the connection.
	 */
	const CONNECT_TIMEOUT = 10.0;

	/**
	 * Configure the builder for a single, time-limited attempt.
	 *
	 * @since 6.0.0
	 *
	 * @param string $v4_key          PostNL V4 API key.
	 * @param bool   $is_sandbox      Route requests to the sandbox environment.
	 * @param string $customer_number PostNL customer number.
	 * @param string $customer_code   PostNL customer code.
	 * @return ClientBuilder
	 */
	protected function make_builder(
		#[\SensitiveParameter]
		string $v4_key,
		bool $is_sandbox,
		string $customer_number,
		string $customer_code
	): ClientBuilder {
		return parent::make_builder( $v4_key, $is_sandbox, $customer_number, $customer_code )
			->withRetry( new NoRetryPolicy() )
			->withGuzzleOptions( new GuzzleClientFactory( timeout: self::TIMEOUT, connectTimeout: self::CONNECT_TIMEOUT ) );
	}
}
