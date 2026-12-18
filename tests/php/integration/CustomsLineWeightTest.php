<?php
/**
 * Integration tests for the customs weight of each order line on non-EU labels.
 *
 * PostNL takes the line total (2 x 300 g = 600 g), so the product weight is
 * multiplied by the quantity before it is converted to grams and rounded.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Rest_API\Legacy\Shipping\Client;
use PostNLWooCommerce\Rest_API\Shipping\Item_Info;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;

/**
 * @covers \PostNLWooCommerce\Rest_API\Legacy\Shipping\Item_Info
 * @covers \PostNLWooCommerce\Rest_API\Legacy\Shipping\Client::get_customs
 */
class CustomsLineWeightTest extends IntegrationTestCase {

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
	 * IDs of orders and products created during a test, removed on teardown.
	 *
	 * @var int[]
	 */
	private $post_ids = array();

	/**
	 * Configure an NL store that weighs products in kilograms.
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

		$settings->settings['return_shipment_and_labels'] = 'none';
	}

	/**
	 * Restore the options and settings, and remove the fixtures.
	 */
	protected function tearDown(): void {
		foreach ( $this->orig_options as $option => $value ) {
			update_option( $option, $value );
		}

		Settings::get_instance()->settings = $this->orig_settings;

		foreach ( array_reverse( $this->post_ids ) as $post_id ) {
			wp_delete_post( $post_id, true );
		}

		parent::tearDown();
	}

	/**
	 * @testdox A line with a quantity of 2 sends the line total, 2 x 300 g = 600 g.
	 */
	public function test_multi_quantity_line_sends_the_line_total(): void {
		$customs = $this->customs_for( array( array( '0.3', 2 ) ) );

		$this->assertSame( 600.0, (float) $customs['Content'][0]['Weight'] );
	}

	/**
	 * @testdox A single item sends its own weight.
	 */
	public function test_single_item_sends_its_own_weight(): void {
		$customs = $this->customs_for( array( array( '0.3', 1 ) ) );

		$this->assertSame( 300.0, (float) $customs['Content'][0]['Weight'] );
	}

	/**
	 * @testdox The line total is rounded once, 3 x 123.4 g = 370 g and not 3 x 123 g = 369 g.
	 */
	public function test_line_total_is_rounded_after_the_multiplication(): void {
		$customs = $this->customs_for( array( array( '0.1234', 3 ) ) );

		$this->assertSame( 370.0, (float) $customs['Content'][0]['Weight'] );
	}

	/**
	 * @testdox Each line of an order gets its own total.
	 */
	public function test_each_line_gets_its_own_total(): void {
		$customs = $this->customs_for( array( array( '0.3', 2 ), array( '0.5', 1 ) ) );

		$this->assertSame( 600.0, (float) $customs['Content'][0]['Weight'] );
		$this->assertSame( 500.0, (float) $customs['Content'][1]['Weight'] );
	}

	/**
	 * @testdox A line whose product has no weight still sends the 1 g minimum.
	 */
	public function test_line_without_a_weight_sends_the_minimum(): void {
		$customs = $this->customs_for( array( array( '', 2 ) ) );

		$this->assertSame( 1.0, (float) $customs['Content'][0]['Weight'] );
	}

	/**
	 * @testdox The 1 g minimum applies to the line total, 5 x 0.4 g = 2 g and not 1 g.
	 */
	public function test_minimum_applies_to_the_line_total(): void {
		$customs = $this->customs_for( array( array( '0.0004', 5 ) ) );

		$this->assertSame( 2.0, (float) $customs['Content'][0]['Weight'] );
	}

	/**
	 * @testdox A store weighing in $unit sends the line total in grams: $weight x $qty = $expected g.
	 * @dataProvider weight_unit_provider
	 *
	 * @param string $unit     Store weight unit.
	 * @param string $weight   Product weight in that unit.
	 * @param int    $qty      Line quantity.
	 * @param float  $expected Customs weight in grams.
	 */
	public function test_line_total_is_converted_from_the_store_unit( string $unit, string $weight, int $qty, float $expected ): void {
		update_option( 'woocommerce_weight_unit', $unit );

		$customs = $this->customs_for( array( array( $weight, $qty ) ) );

		$this->assertSame( $expected, (float) $customs['Content'][0]['Weight'] );
	}

	/**
	 * Store weight units with a line whose total needs converting.
	 *
	 * @return array<string, array{string, string, int, float}>
	 */
	public static function weight_unit_provider(): array {
		return array(
			'grams'  => array( 'g', '300', 2, 600.0 ),
			'pounds' => array( 'lbs', '1', 2, 907.0 ),
			'ounces' => array( 'oz', '10', 3, 850.0 ),
		);
	}

	/**
	 * @testdox A variation line sends the line total, of its own weight or of the parent's weight it inherits.
	 */
	public function test_variation_line_sends_the_line_total(): void {
		$customs = $this->customs_for_products(
			array(
				array( $this->variation( '0.4', '0.5' ), 2 ),
				array( $this->variation( '0.4', '' ), 3 ),
			)
		);

		$this->assertSame( 1000.0, (float) $customs['Content'][0]['Weight'] );
		$this->assertSame( 1200.0, (float) $customs['Content'][1]['Weight'] );
	}

	/**
	 * @testdox Virtual products and deleted products get no customs line, and the other lines keep their totals.
	 */
	public function test_virtual_and_deleted_products_get_no_customs_line(): void {
		$virtual = $this->simple_product( '0.2' );
		$virtual->set_virtual( true );
		$virtual->save();

		$deleted = $this->simple_product( '0.7' );

		$order = $this->us_order( array( array( $virtual, 2 ), array( $deleted, 2 ), array( $this->simple_product( '0.3' ), 2 ) ) );
		wp_delete_post( $deleted->get_id(), true );

		$customs = $this->customs_for_order( wc_get_order( $order->get_id() ) );

		$this->assertCount( 1, $customs['Content'] );
		$this->assertSame( 600.0, (float) $customs['Content'][0]['Weight'] );
	}

	/**
	 * Build the /v1/shipment customs block for a new US order.
	 *
	 * @param array<int, array{string, int}> $lines Product weight in kg and quantity, one line each.
	 * @return array
	 */
	private function customs_for( array $lines ): array {
		$products = array();
		foreach ( $lines as $line ) {
			$products[] = array( $this->simple_product( $line[0] ), $line[1] );
		}

		return $this->customs_for_products( $products );
	}

	/**
	 * Build the /v1/shipment customs block for a new US order with the given products.
	 *
	 * @param array<int, array{\WC_Product, int}> $lines Product and quantity, one line each.
	 * @return array
	 */
	private function customs_for_products( array $lines ): array {
		return $this->customs_for_order( $this->us_order( $lines ) );
	}

	/**
	 * Create a US order.
	 *
	 * @param array<int, array{\WC_Product, int}> $lines Product and quantity, one line each.
	 * @return \WC_Order
	 */
	private function us_order( array $lines ): \WC_Order {
		$order = new \WC_Order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_shipping_first_name( 'John' );
		$order->set_shipping_last_name( 'Smith' );
		$order->set_shipping_address_1( 'Main Street' );
		$order->set_shipping_city( 'New York' );
		$order->set_shipping_postcode( '10001' );
		$order->set_shipping_country( 'US' );
		$order->update_meta_data( '_shipping_house_number', '9' );

		foreach ( $lines as $line ) {
			$order->add_product( $line[0], $line[1] );
		}

		$order->save();
		$this->post_ids[] = $order->get_id();

		return $order;
	}

	/**
	 * Build the /v1/shipment customs block for an order.
	 *
	 * @param \WC_Order $order Order to label.
	 * @return array
	 */
	private function customs_for_order( \WC_Order $order ): array {
		$item_info = new Item_Info(
			array(
				'order'                   => $order,
				'saved_data'              => array(
					'backend'  => array(
						'delivery_type'   => 'Standard',
						'track_and_trace' => 'yes',
					),
					'frontend' => array(),
				),
				'main_barcode'            => 'CD000000000NL',
				'barcodes'                => array( 'CD000000000NL' ),
				'return_barcode'          => '',
				'shipping_return_barcode' => '',
				'is_return_activated'     => false,
			)
		);

		return ( new Client( $item_info ) )->get_customs();
	}

	/**
	 * Create a simple physical product.
	 *
	 * @param string $weight Weight in kg, empty for none.
	 * @return \WC_Product_Simple
	 */
	private function simple_product( string $weight ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'T-shirt' );
		$product->set_regular_price( '15' );
		$product->set_weight( $weight );
		$product->save();
		$this->post_ids[] = $product->get_id();

		return $product;
	}

	/**
	 * Create a variation of a new variable product.
	 *
	 * @param string $parent_weight    Parent weight in kg.
	 * @param string $variation_weight Variation weight in kg, empty to inherit the parent's.
	 * @return \WC_Product_Variation
	 */
	private function variation( string $parent_weight, string $variation_weight ): \WC_Product_Variation {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Sweater' );
		$parent->set_weight( $parent_weight );
		$parent->save();
		$this->post_ids[] = $parent->get_id();

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '20' );
		$variation->set_weight( $variation_weight );
		$variation->save();
		$this->post_ids[] = $variation->get_id();

		return wc_get_product( $variation->get_id() );
	}
}
