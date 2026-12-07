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
 * sent to PostNL. Built without one, it sends through Guzzle for the sandbox
 * suite.
 */
class Recording_Http_Client implements ClientInterface {

	/**
	 * Decoded JSON bodies of the requests sent, in order.
	 *
	 * @var array<int, array>
	 */
	public array $bodies = array();

	/**
	 * Last request sent.
	 *
	 * @var RequestInterface|null
	 */
	public ?RequestInterface $last_request = null;

	/**
	 * Response body returned for every request, or null to send for real.
	 *
	 * @var string|null
	 */
	private ?string $response_body;

	/**
	 * Constructor.
	 *
	 * @param string|null $response_body JSON body returned for every request, or null to send through Guzzle.
	 */
	public function __construct( ?string $response_body = null ) {
		$this->response_body = $response_body;
	}

	/**
	 * Record the request and return the canned or real response.
	 *
	 * @param RequestInterface $request Outgoing request.
	 * @return ResponseInterface
	 */
	public function sendRequest( RequestInterface $request ): ResponseInterface {
		$this->last_request = $request;
		$this->bodies[]     = (array) json_decode( (string) $request->getBody(), true );

		if ( null === $this->response_body ) {
			return ( new Client( array( 'http_errors' => false ) ) )->send( $request );
		}

		return new Response( 200, array( 'Content-Type' => 'application/json' ), $this->response_body );
	}
}
