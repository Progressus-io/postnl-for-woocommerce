<?php
/**
 * Unit tests for the legacy activatereturn client.
 *
 * @package PostNLWooCommerce\Tests\Rest_API\Legacy\Shipment_and_Return
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Rest_API\Legacy\Shipment_and_Return;

use PostNLWooCommerce\Rest_API\Legacy\Shipment_and_Return\Client;
use PostNLWooCommerce\Tests\UnitTestCase;
use ReflectionClass;

/**
 * @covers \PostNLWooCommerce\Rest_API\Legacy\Shipment_and_Return\Client
 */
class ClientTest extends UnitTestCase {

	/**
	 * Define the API base URLs Main.php normally defines.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		if ( ! defined( 'POSTNL_WC_SANDBOX_API_URL' ) ) {
			define( 'POSTNL_WC_SANDBOX_API_URL', 'https://api-sandbox.postnl.nl' );
		}

		if ( ! defined( 'POSTNL_WC_PROD_API_URL' ) ) {
			define( 'POSTNL_WC_PROD_API_URL', 'https://api.postnl.nl' );
		}
	}

	/**
	 * Build the client without its WordPress-bound constructor and compose its URL.
	 *
	 * @param bool $is_sandbox Whether the sandbox environment is active.
	 * @return Client
	 */
	private function client( bool $is_sandbox ): Client {
		$client             = ( new ReflectionClass( Client::class ) )->newInstanceWithoutConstructor();
		$client->is_sandbox = $is_sandbox;
		$client->set_api_url();

		return $client;
	}

	/** @testdox The activatereturn request is posted to /v1/shipment/activatereturn on the sandbox */
	public function test_sandbox_request_goes_to_v1_shipment_activatereturn(): void {
		$client = $this->client( true );

		$this->assertSame( 'POST', $client->method );
		$this->assertSame( 'https://api-sandbox.postnl.nl/v1/shipment/activatereturn', $client->get_api_url() );
	}

	/** @testdox The activatereturn request is posted to /v1/shipment/activatereturn on production */
	public function test_production_request_goes_to_v1_shipment_activatereturn(): void {
		$this->assertSame( 'https://api.postnl.nl/v1/shipment/activatereturn', $this->client( false )->get_api_url() );
	}

	/** @testdox The request body still carries the customer number, customer code and barcode */
	public function test_request_body_is_unchanged(): void {
		$client            = $this->client( true );
		$client->item_info = (object) array(
			'body' => array(
				'CustomerNumber' => '31337',
				'CustomerCode'   => 'FSCH',
				'Barcode'        => '3SFSCH000000001',
				'ReturnBarcode'  => '3SFSCH000000001',
			),
		);

		$this->assertSame(
			array(
				'CustomerNumber' => '31337',
				'CustomerCode'   => 'FSCH',
				'Barcode'        => '3SFSCH000000001',
			),
			$client->compose_body_request()
		);
	}
}
