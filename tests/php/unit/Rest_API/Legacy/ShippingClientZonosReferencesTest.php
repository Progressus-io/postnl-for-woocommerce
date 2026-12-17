<?php
/**
 * Unit tests for the Zonos customs references on the /v1/shipment request.
 *
 * @package PostNLWooCommerce\Tests\Rest_API\Legacy
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Rest_API\Legacy;

use Brain\Monkey\Functions;
use Mockery;
use PostNLWooCommerce\Rest_API\Legacy\Shipping\Client;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\UnitTestCase;
use PostNLWooCommerce\Utils;

/**
 * @covers \PostNLWooCommerce\Rest_API\Legacy\Shipping\Client
 * @covers \PostNLWooCommerce\Utils::is_zonos_customs_destination
 * @covers \PostNLWooCommerce\Utils::get_external_product_reference
 * @covers \PostNLWooCommerce\Shipping_Method\Settings::get_zonos_account_reference
 */
class ShippingClientZonosReferencesTest extends UnitTestCase {

	/**
	 * @testdox US and Puerto Rico shipments send ExternalAccountReference and a per-line ExternalProductReference.
	 * @dataProvider zonos_destination_provider
	 *
	 * @param string $country Destination country.
	 */
	public function test_us_and_pr_send_both_references( string $country ): void {
		$customs = $this->client( $country, 'organization_0rpnhtfz8kkfc', array( 'catalog_item_2apygnq7bze2h', 'catalog_item_0rpygnq7bze2h' ) )->get_customs();

		$this->assertSame( 'organization_0rpnhtfz8kkfc', $customs['ExternalAccountReference'] );
		$this->assertSame( 'catalog_item_2apygnq7bze2h', $customs['Content'][0]['ExternalProductReference'] );
		$this->assertSame( 'catalog_item_0rpygnq7bze2h', $customs['Content'][1]['ExternalProductReference'] );
	}

	/**
	 * Destinations that take the Zonos references.
	 *
	 * @return array<string, array{string}>
	 */
	public static function zonos_destination_provider(): array {
		return array(
			'United States' => array( 'US' ),
			'Puerto Rico'   => array( 'PR' ),
		);
	}

	/**
	 * @testdox Other destinations never send the Zonos references, even when they are filled.
	 * @dataProvider other_destination_provider
	 *
	 * @param string $country Destination country.
	 */
	public function test_other_destinations_leave_both_references_out( string $country ): void {
		$customs = $this->client( $country, 'organization_0rpnhtfz8kkfc', array( 'catalog_item_2apygnq7bze2h' ) )->get_customs();

		$this->assertArrayNotHasKey( 'ExternalAccountReference', $customs );
		$this->assertArrayNotHasKey( 'ExternalProductReference', $customs['Content'][0] );
	}

	/**
	 * Destinations outside the United States and Puerto Rico.
	 *
	 * @return array<string, array{string}>
	 */
	public static function other_destination_provider(): array {
		return array(
			'Canada'         => array( 'CA' ),
			'United Kingdom' => array( 'GB' ),
			'Germany'        => array( 'DE' ),
			'Netherlands'    => array( 'NL' ),
		);
	}

	/**
	 * @testdox A US shipment without an organization ID or catalog item ID leaves those fields out.
	 */
	public function test_empty_references_are_left_out(): void {
		$customs = $this->client( 'US', '', array( '', 'catalog_item_0rpygnq7bze2h' ) )->get_customs();

		$this->assertArrayNotHasKey( 'ExternalAccountReference', $customs );
		$this->assertArrayNotHasKey( 'ExternalProductReference', $customs['Content'][0] );
		$this->assertSame( 'catalog_item_0rpygnq7bze2h', $customs['Content'][1]['ExternalProductReference'] );
	}

	/**
	 * @testdox The existing customs content fields are unchanged.
	 */
	public function test_existing_content_fields_are_unchanged(): void {
		$content = $this->client( 'US', 'organization_0rpnhtfz8kkfc', array( 'catalog_item_2apygnq7bze2h' ) )->get_custom_contents()[0];

		$this->assertSame(
			array( 'Description', 'Quantity', 'Weight', 'Value', 'HSTariffNr', 'CountryOfOrigin', 'ExternalProductReference' ),
			array_keys( $content )
		);
	}

	/**
	 * @testdox A product's own catalog item ID is used.
	 */
	public function test_product_reference_is_read_from_the_product(): void {
		$product = $this->product( ' catalog_item_own ', 0 );

		$this->assertSame( 'catalog_item_own', Utils::get_external_product_reference( $product ) );
	}

	/**
	 * @testdox A variation without its own catalog item ID falls back to its parent's.
	 */
	public function test_variation_falls_back_to_parent_reference(): void {
		$parent = $this->product( 'catalog_item_parent', 0 );
		Functions\expect( 'wc_get_product' )->once()->with( 42 )->andReturn( $parent );

		$this->assertSame( 'catalog_item_parent', Utils::get_external_product_reference( $this->product( '', 42 ) ) );
	}

	/**
	 * @testdox A variation with its own catalog item ID keeps it over the parent's.
	 */
	public function test_variation_reference_wins_over_parent(): void {
		Functions\expect( 'wc_get_product' )->never();

		$this->assertSame( 'catalog_item_variation', Utils::get_external_product_reference( $this->product( 'catalog_item_variation', 42 ) ) );
	}

	/**
	 * @testdox A product without a catalog item ID and no parent returns an empty string.
	 */
	public function test_missing_reference_is_empty(): void {
		Functions\expect( 'wc_get_product' )->never();

		$this->assertSame( '', Utils::get_external_product_reference( $this->product( '', 0 ) ) );
	}

	/**
	 * @testdox A variation whose parent product is gone returns an empty string.
	 */
	public function test_missing_parent_gives_an_empty_reference(): void {
		Functions\expect( 'wc_get_product' )->once()->with( 42 )->andReturn( false );

		$this->assertSame( '', Utils::get_external_product_reference( $this->product( '', 42 ) ) );
	}

	/**
	 * @testdox A parent's catalog item ID is read trimmed, and a variation's blank one counts as empty.
	 */
	public function test_parent_reference_is_trimmed(): void {
		Functions\expect( 'wc_get_product' )->once()->with( 42 )->andReturn( $this->product( ' catalog_item_parent ', 0 ) );

		$this->assertSame( 'catalog_item_parent', Utils::get_external_product_reference( $this->product( '  ', 42 ) ) );
	}

	/**
	 * @testdox A shipment without a receiver country leaves both references out.
	 */
	public function test_missing_receiver_country_leaves_both_references_out(): void {
		$client                      = $this->client( 'US', 'organization_0rpnhtfz8kkfc', array( 'catalog_item_2apygnq7bze2h' ) );
		$client->item_info->receiver = array();

		$customs = $client->get_customs();

		$this->assertArrayNotHasKey( 'ExternalAccountReference', $customs );
		$this->assertArrayNotHasKey( 'ExternalProductReference', $customs['Content'][0] );
	}

	/**
	 * @testdox The organization ID setting is read trimmed.
	 */
	public function test_account_reference_setting_is_trimmed(): void {
		$settings = Mockery::mock( Settings::class )->makePartial();
		$settings->shouldReceive( 'get_country_option' )->with( 'zonos_account_reference', '' )->andReturn( ' organization_0rpnhtfz8kkfc ' );

		$this->assertSame( 'organization_0rpnhtfz8kkfc', $settings->get_zonos_account_reference() );
	}

	/**
	 * Build a Client whose item info ships to the given country.
	 *
	 * @param string   $country          Destination country.
	 * @param string   $account_id       Zonos organization ID.
	 * @param string[] $product_item_ids Zonos catalog item ID per content line.
	 * @return Client
	 */
	private function client( string $country, string $account_id, array $product_item_ids ): Client {
		$contents = array();
		foreach ( $product_item_ids as $index => $item_id ) {
			$contents[] = array(
				'description'   => 'T-shirt ' . $index,
				'qty'           => 2,
				'weight'        => 300,
				'value'         => 30.0,
				'hs_code'       => '6109100010',
				'origin'        => 'NL',
				'zonos_item_id' => $item_id,
			);
		}

		$client            = Mockery::mock( Client::class )->makePartial()->shouldAllowMockingProtectedMethods();
		$client->item_info = (object) array(
			'shipment' => array(
				'currency'         => 'EUR',
				'order_id'         => 123,
				'merchant_code'    => '',
				'zonos_account_id' => $account_id,
			),
			'receiver' => array( 'country' => $country ),
			'contents' => $contents,
		);

		return $client;
	}

	/**
	 * Build a product double with a catalog item ID and a parent ID.
	 *
	 * @param string $reference Stored catalog item ID.
	 * @param int    $parent_id Parent product ID, 0 for none.
	 * @return \Mockery\MockInterface
	 */
	private function product( string $reference, int $parent_id ) {
		$product = Mockery::mock();
		$product->shouldReceive( 'get_meta' )->with( '_postnl_external_product_reference' )->andReturn( $reference );
		$product->shouldReceive( 'get_parent_id' )->andReturn( $parent_id );

		return $product;
	}
}
