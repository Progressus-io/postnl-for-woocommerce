<?php
/**
 * PSR-18 client that records each request it is given.
 *
 * @package PostNLWooCommerce\Tests\Support
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * PSR-18 client that records each request.
 *
 * Built with a response body, it answers every request with that body and no
 * request reaches the network, so a test can assert on what the SDK would have
 * sent to PostNL. Bodies keyed by a path fragment answer the requests whose path
 * contains it, so one client can serve several endpoints. Built without any, it
 * sends through Guzzle for the sandbox suite.
 */
class Recording_Http_Client implements ClientInterface {

	/**
	 * Decoded JSON bodies of the requests sent, in order.
	 *
	 * @var array<int, array>
	 */
	public array $bodies = array();

	/**
	 * Paths of the requests sent, in order.
	 *
	 * @var string[]
	 */
	public array $paths = array();

	/**
	 * Last request sent.
	 *
	 * @var RequestInterface|null
	 */
	public ?RequestInterface $last_request = null;

	/**
	 * Response body returned for every other request, or null to send for real.
	 *
	 * @var string|null
	 */
	private ?string $response_body;

	/**
	 * Response bodies keyed by a fragment of the request path.
	 *
	 * @var array<string, string>
	 */
	private array $bodies_by_path;

	/**
	 * Constructor.
	 *
	 * @param string|null           $response_body  JSON body returned for every request, or null to send through Guzzle.
	 * @param array<string, string> $bodies_by_path JSON bodies for requests whose path contains the key.
	 */
	public function __construct( ?string $response_body = null, array $bodies_by_path = array() ) {
		$this->response_body  = $response_body;
		$this->bodies_by_path = $bodies_by_path;
	}

	/**
	 * Record the request and return the canned or real response.
	 *
	 * @param RequestInterface $request Outgoing request.
	 * @return ResponseInterface
	 */
	public function sendRequest( RequestInterface $request ): ResponseInterface {
		$path = $request->getUri()->getPath();

		$this->last_request = $request;
		$this->paths[]      = $path;
		$this->bodies[]     = (array) json_decode( (string) $request->getBody(), true );

		foreach ( $this->bodies_by_path as $fragment => $body ) {
			if ( false !== strpos( $path, $fragment ) ) {
				return new Response( 200, array( 'Content-Type' => 'application/json' ), $body );
			}
		}

		if ( null === $this->response_body ) {
			return ( new Client( array( 'http_errors' => false ) ) )->send( $request );
		}

		return new Response( 200, array( 'Content-Type' => 'application/json' ), $this->response_body );
	}

	/**
	 * Decoded bodies of the requests whose path contains a fragment.
	 *
	 * @param string $fragment Path fragment, e.g. '/locations/'.
	 * @return array<int, array>
	 */
	public function bodies_for( string $fragment ): array {
		$bodies = array();

		foreach ( $this->paths as $index => $path ) {
			if ( false !== strpos( $path, $fragment ) ) {
				$bodies[] = $this->bodies[ $index ];
			}
		}

		return $bodies;
	}
}
