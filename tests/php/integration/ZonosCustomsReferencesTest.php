<?php
/**
 * Integration tests for the Zonos customs references on US and Puerto Rico labels.
 *
 * Covers the product field being saved on simple products and variations, and the
 * /v1/shipment customs block built from a real order: ExternalAccountReference and
 * ExternalProductReference go out for US and Puerto Rico when filled, and are left
 * out for other destinations and when empty.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Product\Single;
use PostNLWooCommerce\Rest_API\Legacy\Shipping\Client;
use PostNLWooCommerce\Rest_API\Shipping\Item_Info;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;

/**
 * @covers \PostNLWooCommerce\Rest_API\Legacy\Shipping\Client::get_customs
 * @covers \PostNLWooCommerce\Product\Single::save_additional_product_shipping_options
 */
class ZonosCustomsReferencesTest extends IntegrationTestCase {

	/**
	 * Backups of the WC options changed by setUp(), restored on teardown.
	 *
	 * @var array<string, mixed>
	 */
	private $orig_options = array();

	/**
	 * Backup of the settings singleton's loaded option array.
	 *
	 * @var array
	 */
	private $orig_settings = array();

	/**
	 * Backup of the $_POST superglobal.
	 *
	 * @var array
	 */
	private $orig_post = array();

	/**
	 * IDs of orders and products created during a test, removed on teardown.
	 *
	 * @var int[]
	 */
	private $post_ids = array();

	/**
	 * Configure an NL store with a Zonos organization ID.
	 */
	protected function setUp(): void {
		parent::setUp();

		$store = array(
			'woocommerce_default_country' => 'NL',
			'woocommerce_store_address'   => 'Siriusdreef',
			'woocommerce_store_city'      => 'Hoofddorp',
			'woocommerce_store_postcode'  => '2132WT',
			'woocommerce_weight_unit'     => 'kg',
		);

		foreach ( $store as $option => $value ) {
			$this->orig_options[ $option ] = get_option( $option );
			update_option( $option, $value );
		}

		$settings            = Settings::get_instance();
		$this->orig_settings = $settings->settings;
		$this->orig_post     = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$settings->settings['zonos_account_reference']    = 'organization_0rpnhtfz8kkfc';
		$settings->settings['return_shipment_and_labels'] = 'none';
	}

	/**
	 * Restore the options, settings and $_POST, and remove the fixtures.
	 */
	protected function tearDown(): void {
		foreach ( $this->orig_options as $option => $value ) {
			update_option( $option, $value );
		}

		Settings::get_instance()->settings = $this->orig_settings;
		$_POST                             = $this->orig_post;

		foreach ( array_reverse( $this->post_ids ) as $post_id ) {
			wp_delete_post( $post_id, true );
		}

		parent::tearDown();
	}

	/**
	 * @testdox The catalog item ID is saved on a simple product from the product edit form.
	 */
	public function test_catalog_item_id_is_saved_on_a_simple_product(): void {
		$product = $this->simple_product( '' );

		$_POST = array( Single::EXTERNAL_PRODUCT_REFERENCE_FIELD => ' catalog_item_2apygnq7bze2h ' );
		$this->product_handler()->save_additional_product_shipping_options( $product->get_id() );

		$this->assertSame( 'catalog_item_2apygnq7bze2h', wc_get_product( $product->get_id() )->get_meta( Single::EXTERNAL_PRODUCT_REFERENCE_FIELD ) );
	}

	/**
	 * @testdox The catalog item ID is saved on a variation from the variation form.
	 */
	public function test_catalog_item_id_is_saved_on_a_variation(): void {
		$variation = $this->variation( '', '' );

		$_POST = array( Single::VARIATION_FIELD_PREFIX . Single::EXTERNAL_PRODUCT_REFERENCE_FIELD => array( 3 => 'catalog_item_variation' ) );
		$this->product_handler()->save_additional_product_shipping_options( $variation->get_id(), 3 );

		$this->assertSame( 'catalog_item_variation', wc_get_product( $variation->get_id() )->get_meta( Single::EXTERNAL_PRODUCT_REFERENCE_FIELD ) );
	}

	/**
	 * @testdox US and Puerto Rico labels send the organization ID and each line's catalog item ID.
	 * @dataProvider zonos_destination_provider
	 *
	 * @param string $country Destination country.
	 */
	public function test_us_and_pr_labels_send_both_references( string $country ): void {
		$customs = $this->customs_for( $country, array( $this->simple_product( 'catalog_item_2apygnq7bze2h' ), $this->simple_product( 'catalog_item_0rpygnq7bze2h' ) ) );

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
	 * @testdox Labels to other non-EU and EU countries leave both references out.
	 * @dataProvider other_destination_provider
	 *
	 * @param string $country Destination country.
	 */
	public function test_other_destinations_leave_both_references_out( string $country ): void {
		$customs = $this->customs_for( $country, array( $this->simple_product( 'catalog_item_2apygnq7bze2h' ) ) );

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
			'Canada'  => array( 'CA' ),
			'Germany' => array( 'DE' ),
		);
	}

	/**
	 * @testdox A US label leaves out the organization ID and catalog item ID when they are empty.
	 */
	public function test_us_label_leaves_out_empty_references(): void {
		Settings::get_instance()->settings['zonos_account_reference'] = '';

		$customs = $this->customs_for( 'US', array( $this->simple_product( '' ), $this->simple_product( 'catalog_item_0rpygnq7bze2h' ) ) );

		$this->assertArrayNotHasKey( 'ExternalAccountReference', $customs );
		$this->assertArrayNotHasKey( 'ExternalProductReference', $customs['Content'][0] );
		$this->assertSame( 'catalog_item_0rpygnq7bze2h', $customs['Content'][1]['ExternalProductReference'] );
	}

	/**
	 * @testdox A variation without its own catalog item ID sends its parent's on a US label.
	 */
	public function test_variation_falls_back_to_parent_catalog_item_id(): void {
		$customs = $this->customs_for( 'US', array( $this->variation( 'catalog_item_parent', '' ) ) );

		$this->assertSame( 'catalog_item_parent', $customs['Content'][0]['ExternalProductReference'] );
	}

	/**
	 * @testdox A variation with its own catalog item ID sends that one on a US label.
	 */
	public function test_variation_catalog_item_id_wins_over_parent(): void {
		$customs = $this->customs_for( 'US', array( $this->variation( 'catalog_item_parent', 'catalog_item_variation' ) ) );

		$this->assertSame( 'catalog_item_variation', $customs['Content'][0]['ExternalProductReference'] );
	}

	/**
	 * @testdox The catalog item IDs are read for US and Puerto Rico orders only.
	 */
	public function test_catalog_item_ids_are_read_only_for_us_and_pr(): void {
		$product = $this->simple_product( 'catalog_item_2apygnq7bze2h' );

		$this->assertSame( 'catalog_item_2apygnq7bze2h', $this->item_info_for( 'US', array( $product ) )->contents[0]['zonos_item_id'] );
		$this->assertSame( 'catalog_item_2apygnq7bze2h', $this->item_info_for( 'PR', array( $product ) )->contents[0]['zonos_item_id'] );
		$this->assertSame( '', $this->item_info_for( 'CA', array( $product ) )->contents[0]['zonos_item_id'] );
		$this->assertSame( '', $this->item_info_for( 'DE', array( $product ) )->contents[0]['zonos_item_id'] );
	}

	/**
	 * Build the /v1/shipment customs block for a new order with the given products.
	 *
	 * @param string        $country  Shipping country.
	 * @param \WC_Product[] $products Products, one line each.
	 * @return array
	 */
	private function customs_for( string $country, array $products ): array {
		return ( new Client( $this->item_info_for( $country, $products ) ) )->get_customs();
	}

	/**
	 * Build the label item info for a new order with the given products.
	 *
	 * @param string        $country  Shipping country.
	 * @param \WC_Product[] $products Products, one line each.
	 * @return Item_Info
	 */
	private function item_info_for( string $country, array $products ): Item_Info {
		$order = new \WC_Order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_shipping_first_name( 'John' );
		$order->set_shipping_last_name( 'Smith' );
		$order->set_shipping_address_1( 'Main Street' );
		$order->set_shipping_city( 'New York' );
		$order->set_shipping_postcode( '10001' );
		$order->set_shipping_country( $country );
		$order->update_meta_data( '_shipping_house_number', '9' );

		foreach ( $products as $product ) {
			$order->add_product( $product, 1 );
		}

		$order->save();
		$this->post_ids[] = $order->get_id();

		$backend = 'DE' === $country ? array() : array( 'track_and_trace' => 'yes' );

		return new Item_Info(
			array(
				'order'                   => $order,
				'saved_data'              => array(
					'backend'  => array( 'delivery_type' => 'Standard' ) + $backend,
					'frontend' => array(),
				),
				'main_barcode'            => 'CD000000000NL',
				'barcodes'                => array( 'CD000000000NL' ),
				'return_barcode'          => '',
				'shipping_return_barcode' => '',
				'is_return_activated'     => false,
			)
		);
	}

	/**
	 * Create a simple physical product with a catalog item ID.
	 *
	 * @param string $reference Catalog item ID, empty for none.
	 * @return \WC_Product_Simple
	 */
	private function simple_product( string $reference ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'T-shirt' );
		$product->set_regular_price( '15' );
		$product->set_weight( '0.3' );
		$product->update_meta_data( Single::EXTERNAL_PRODUCT_REFERENCE_FIELD, $reference );
		$product->save();
		$this->post_ids[] = $product->get_id();

		return $product;
	}

	/**
	 * Create a variation of a variable product, each with its own catalog item ID.
	 *
	 * @param string $parent_reference    Parent catalog item ID.
	 * @param string $variation_reference Variation catalog item ID.
	 * @return \WC_Product_Variation
	 */
	private function variation( string $parent_reference, string $variation_reference ): \WC_Product_Variation {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Sweater' );
		$parent->update_meta_data( Single::EXTERNAL_PRODUCT_REFERENCE_FIELD, $parent_reference );
		$parent->save();
		$this->post_ids[] = $parent->get_id();

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '20' );
		$variation->set_weight( '0.5' );
		$variation->update_meta_data( Single::EXTERNAL_PRODUCT_REFERENCE_FIELD, $variation_reference );
		$variation->save();
		$this->post_ids[] = $variation->get_id();

		return $variation;
	}

	/**
	 * Build a product field handler that does not register the admin hooks.
	 *
	 * @return Single
	 */
	private function product_handler(): Single {
		return new class() extends Single {

			/**
			 * Register no hooks.
			 */
			public function __construct() {}
		};
	}
}
