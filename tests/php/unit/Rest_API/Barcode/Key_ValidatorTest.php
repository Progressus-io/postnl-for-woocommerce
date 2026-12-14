<?php
/**
 * Unit tests for Rest_API\Barcode\Key_Validator: the V4 barcode request it sends,
 * how it classifies each SDK outcome, and the reason → sentence map shared by the
 * save path and the on-blur endpoint.
 *
 * @package PostNLWooCommerce\Tests\Rest_API\Barcode
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Rest_API\Barcode;

use Brain\Monkey\Functions;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use Postnl\Sdk\Client\ClientBuilder;
use Postnl\Sdk\Client\PostnlClientInterface;
use Postnl\Sdk\Transport\Retry\NoRetryPolicy;
use PostNLWooCommerce\Rest_API\Barcode\Key_Validator;
use PostNLWooCommerce\Rest_API\SDK\Client_Factory;
use PostNLWooCommerce\Tests\UnitTestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * @covers \PostNLWooCommerce\Rest_API\Barcode\Key_Validator
 */
class Key_ValidatorTest extends UnitTestCase {

	/**
	 * Reset the shared HTTP double before each test.
	 */
	protected function setUp(): void {
		parent::setUp();
		Testable_Key_Validator::$http = null;
	}

	/**
	 * @testdox validate maps each V4 barcode outcome to the right reason.
	 * @dataProvider outcome_provider
	 *
	 * @param ResponseInterface|null $response Response to return, or null for a transport failure.
	 * @param true|string            $expected Expected result: true, or a REASON_* slug.
	 */
	public function test_validate_classifies_outcome( ?ResponseInterface $response, $expected ): void {
		Testable_Key_Validator::$http = new Fixed_Http_Client( $response );

		$this->assertSame( $expected, Testable_Key_Validator::validate( 'NEWKEY-123', 'DEVC', '11223344', true ) );
	}

	/**
	 * Every outcome the check can meet. The rows that matter most: a 401 or 403 is
	 * a bad key, while a 429 is an outage even though the SDK also marks it as a
	 * client error.
	 *
	 * @return array<string, array{ResponseInterface|null, true|string}>
	 */
	public static function outcome_provider(): array {
		$json    = array( 'Content-Type' => 'application/json' );
		$problem = array( 'Content-Type' => 'application/problem+json' );
		$detail  = (string) wp_json_encode_stub( array( 'title' => 'Error' ) );

		return array(
			'200 with a barcode'          => array( new Response( 200, $json, '{"barcodes":["3SDEVC1234567"]}' ), true ),
			'200 with no barcode'         => array( new Response( 200, $json, '{"barcodes":[]}' ), Key_Validator::REASON_UNREACHABLE ),
			'200 with a blank barcode'    => array( new Response( 200, $json, '{"barcodes":["  "]}' ), Key_Validator::REASON_UNREACHABLE ),
			'200 with an unreadable body' => array( new Response( 200, $json, '<html>Gateway</html>' ), Key_Validator::REASON_UNREACHABLE ),
			'401 unauthorized'            => array( new Response( 401, $problem, $detail ), Key_Validator::REASON_INVALID ),
			'403 forbidden'               => array( new Response( 403, $problem, $detail ), Key_Validator::REASON_INVALID ),
			'400 bad request'             => array( new Response( 400, $problem, $detail ), Key_Validator::REASON_REJECTED ),
			'404 not found'               => array( new Response( 404, $problem, $detail ), Key_Validator::REASON_REJECTED ),
			'422 unprocessable'           => array( new Response( 422, $problem, $detail ), Key_Validator::REASON_REJECTED ),
			'429 quota exceeded'          => array( new Response( 429, $problem, $detail ), Key_Validator::REASON_UNREACHABLE ),
			'500 server error'            => array( new Response( 500, $problem, $detail ), Key_Validator::REASON_UNREACHABLE ),
			'503 unavailable'             => array( new Response( 503, $problem, $detail ), Key_Validator::REASON_UNREACHABLE ),
			'transport failure'           => array( null, Key_Validator::REASON_UNREACHABLE ),
		);
	}

	/**
	 * @testdox validate posts one barcode request to the V4 endpoint with the details under test.
	 */
	public function test_validate_sends_v4_barcode_request(): void {
		$http                         = new Fixed_Http_Client( new Response( 200, array(), '{"barcodes":["3SDEVC1234567"]}' ) );
		Testable_Key_Validator::$http = $http;

		Testable_Key_Validator::validate( " NEWKEY-123\r\n", 'DEVC', '11223344', true );

		$request = $http->last_request;
		$this->assertNotNull( $request, 'No request was sent.' );
		$this->assertSame( 'POST', $request->getMethod() );
		$this->assertSame( '/shipment/delivery/v4/barcode', $request->getUri()->getPath() );
		$this->assertStringContainsString( 'sandbox', $request->getUri()->getHost() );
		$this->assertSame( 'NEWKEY-123', $request->getHeaderLine( 'apikey' ), 'Control characters must be stripped from the key.' );

		$body = json_decode( (string) $request->getBody(), true );
		$this->assertSame( 'DEVC', $body['customerCode'] ?? null );
		$this->assertSame( '11223344', $body['customerNumber'] ?? null );
		$this->assertSame( 1, $body['numberOfBarcodes'] ?? null );
	}

	/**
	 * @testdox validate targets the production host when not in sandbox.
	 */
	public function test_validate_uses_production_host(): void {
		$http                         = new Fixed_Http_Client( new Response( 200, array(), '{"barcodes":["3SDEVC1234567"]}' ) );
		Testable_Key_Validator::$http = $http;

		Testable_Key_Validator::validate( 'NEWKEY-123', 'DEVC', '11223344', false );

		$this->assertStringNotContainsString( 'sandbox', $http->last_request->getUri()->getHost() );
	}

	/**
	 * @testdox validate decides missing details and an empty key without calling PostNL.
	 */
	public function test_validate_short_circuits_without_request(): void {
		$http                         = new Fixed_Http_Client( new Response( 200, array(), '{"barcodes":["3S"]}' ) );
		Testable_Key_Validator::$http = $http;

		$this->assertSame( Key_Validator::REASON_MISSING, Testable_Key_Validator::validate( 'NEWKEY-123', '', '11223344' ) );
		$this->assertSame( Key_Validator::REASON_MISSING, Testable_Key_Validator::validate( 'NEWKEY-123', 'DEVC', ' ' ) );
		$this->assertSame( Key_Validator::REASON_INVALID, Testable_Key_Validator::validate( "\r\n", 'DEVC', '11223344' ) );
		$this->assertNull( $http->last_request, 'A short-circuited check must not reach PostNL.' );
	}

	/**
	 * @testdox reason_message returns the mandated invalid string and a distinct sentence per reason.
	 */
	public function test_reason_message_is_distinct_per_reason(): void {
		Functions\when( '__' )->returnArg();

		$this->assertSame(
			'The newly entered API key is invalid. Please check the key and enter it again.',
			Key_Validator::reason_message( Key_Validator::REASON_INVALID ),
			'The invalid copy is fixed by the PostNL requirement and must not drift.'
		);

		$missing     = Key_Validator::reason_message( Key_Validator::REASON_MISSING );
		$unreachable = Key_Validator::reason_message( Key_Validator::REASON_UNREACHABLE );
		$rejected    = Key_Validator::reason_message( Key_Validator::REASON_REJECTED );

		$this->assertCount( 3, array_unique( array( $missing, $unreachable, $rejected ) ), 'Each reason must read differently so an outage is not called invalid.' );
		$this->assertStringContainsStringIgnoringCase( 'reach', $unreachable );
		$this->assertStringContainsStringIgnoringCase( 'customer', $missing );
	}
}

/**
 * JSON-encode a test body without WordPress loaded.
 *
 * @param array $data Data to encode.
 *
 * @return string
 */
function wp_json_encode_stub( array $data ): string {
	return (string) json_encode( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- test double, WP not loaded.
}

/**
 * Key_Validator wired to a fixed HTTP double with retries off, returning the
 * reason slug instead of a WP_Error so the outcome can be asserted without WordPress.
 */
class Testable_Key_Validator extends Key_Validator {

	/**
	 * HTTP double the SDK client sends through.
	 *
	 * @var ClientInterface|null
	 */
	public static $http;

	/**
	 * Build the client on the HTTP double, without retries.
	 *
	 * @param string $api_key       The API key to test.
	 * @param string $customer_code Customer code to send.
	 * @param string $customer_num  Customer number to send.
	 * @param bool   $is_sandbox    Whether to target the sandbox environment.
	 *
	 * @return PostnlClientInterface
	 */
	protected static function client( string $api_key, string $customer_code, string $customer_num, bool $is_sandbox ): PostnlClientInterface {
		$factory = new Fixed_Http_Client_Factory( new Fixed_Credentials( $customer_code, $customer_num ), self::$http );

		return $factory->build( $api_key, $is_sandbox );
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

/**
 * Customer details handed to Client_Factory.
 */
class Fixed_Credentials {

	/**
	 * Store the customer details.
	 *
	 * @param string $customer_code Customer code.
	 * @param string $customer_num  Customer number.
	 */
	public function __construct(
		private string $customer_code,
		private string $customer_num
	) {}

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
}

/**
 * Client_Factory that sends through an HTTP double and never retries.
 */
class Fixed_Http_Client_Factory extends Client_Factory {

	/**
	 * Store the settings stub and the HTTP double.
	 *
	 * @param object          $settings    Settings stub exposing the customer details.
	 * @param ClientInterface $http_client HTTP double.
	 */
	public function __construct( object $settings, private ClientInterface $http_client ) {
		parent::__construct( $settings );
	}

	/**
	 * Attach the HTTP double and turn retries off.
	 *
	 * @param string $v4_key          PostNL V4 API key.
	 * @param bool   $is_sandbox      Route requests to the sandbox environment.
	 * @param string $customer_number PostNL customer number.
	 * @param string $customer_code   PostNL customer code.
	 *
	 * @return ClientBuilder
	 */
	protected function make_builder( string $v4_key, bool $is_sandbox, string $customer_number, string $customer_code ): ClientBuilder {
		return parent::make_builder( $v4_key, $is_sandbox, $customer_number, $customer_code )
			->withHttpClient( $this->http_client )
			->withRetry( new NoRetryPolicy() );
	}
}

/**
 * HTTP double returning one fixed response, or failing to connect when given none.
 */
class Fixed_Http_Client implements ClientInterface {

	/**
	 * Last request sent, or null when none was.
	 *
	 * @var RequestInterface|null
	 */
	public ?RequestInterface $last_request = null;

	/**
	 * Store the response to return.
	 *
	 * @param ResponseInterface|null $response Response, or null to simulate a transport failure.
	 */
	public function __construct( private ?ResponseInterface $response ) {}

	/**
	 * Record the request and return the fixed response.
	 *
	 * @param RequestInterface $request Outgoing request.
	 *
	 * @return ResponseInterface
	 *
	 * @throws ConnectException When no response was configured.
	 */
	public function sendRequest( RequestInterface $request ): ResponseInterface {
		$this->last_request = $request;

		if ( null === $this->response ) {
			throw new ConnectException( 'Connection refused', $request );
		}

		return $this->response;
	}
}
