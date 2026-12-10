<?php
/**
 * PSR-18 client that fakes the V4 checkout lookups.
 *
 * @package PostNLWooCommerce\Tests\Support
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Answers the V4 timeframe and pickup location lookups without the network.
 *
 * By default both lookups return no options. Set $failure to answer every
 * request with an error response instead, $connect_error or $error to make every
 * request throw, or $timeframe_body to return delivery dates. Every request path
 * is recorded, so a test can count the lookups sent.
 */
class Lookup_Http_Client implements ClientInterface {

	/**
	 * Paths of the requests sent, in order.
	 *
	 * @var string[]
	 */
	public array $paths = array();

	/**
	 * Response returned for every request, or null to answer normally.
	 *
	 * @var ResponseInterface|null
	 */
	public ?ResponseInterface $failure = null;

	/**
	 * Connection error to fail every request with, or null.
	 *
	 * @var string|null
	 */
	public ?string $connect_error = null;

	/**
	 * Throwable to raise from every request, or null.
	 *
	 * @var \Throwable|null
	 */
	public ?\Throwable $error = null;

	/**
	 * JSON body returned for the timeframe lookup.
	 *
	 * @var string
	 */
	public string $timeframe_body = '{"deliveryDates":[]}';

	/**
	 * JSON body returned for the pickup location lookup.
	 *
	 * @var string
	 */
	public string $locations_body = '{"locations":[]}';

	/**
	 * An error response with a problem+json body, as PostNL sends it.
	 *
	 * @param int    $status HTTP status code.
	 * @param string $detail Problem detail text.
	 * @return ResponseInterface
	 */
	public static function problem( int $status, string $detail ): ResponseInterface {
		return new Response(
			$status,
			array( 'Content-Type' => 'application/problem+json' ),
			(string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- PSR-7 test double.
				array(
					'title'  => 'Error',
					'status' => $status,
					'detail' => $detail,
				)
			)
		);
	}

	/**
	 * Record the request and answer it.
	 *
	 * @param RequestInterface $request Outgoing request.
	 * @return ResponseInterface
	 *
	 * @throws ConnectException When $connect_error is set.
	 * @throws \Throwable When $error is set.
	 */
	public function sendRequest( RequestInterface $request ): ResponseInterface {
		$path          = $request->getUri()->getPath();
		$this->paths[] = $path;

		if ( null !== $this->error ) {
			throw $this->error;
		}

		if ( null !== $this->connect_error ) {
			throw new ConnectException( $this->connect_error, $request );
		}

		if ( null !== $this->failure ) {
			return $this->failure;
		}

		$body = false !== strpos( $path, '/timeframe/' ) ? $this->timeframe_body : $this->locations_body;

		return new Response( 200, array( 'Content-Type' => 'application/json' ), $body );
	}
}
