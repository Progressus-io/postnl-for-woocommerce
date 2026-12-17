<?php
/**
 * Integration tests for the automatic age check on a Belgian store's 18+ orders.
 *
 * A BE store's order to the Netherlands that contains an 18+ product gets the
 * ID check pre-selected, like an NL store's, and its label goes out as 4895 with
 * minimalAgeCheck 18+. Orders within Belgium have no age check product, so they
 * keep their normal defaults.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Order\Single;
use PostNLWooCommerce\Product\Single as Product_Single;
use PostNLWooCommerce\Rest_API\Shipping\Item_Info;
use PostNLWooCommerce\Rest_API\V4\Label\Service as V4_Label_Service;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;
use PostNLWooCommerce\Tests\Support\Client_Factory_Settings;
use PostNLWooCommerce\Tests\Support\Failing_Http_Client;
use PostNLWooCommerce\Tests\Support\Spy_Label_Client_Factory;
use PostNLWooCommerce\Utils;
use Psr\Log\NullLogger;

/**
 * @covers \PostNLWooCommerce\Utils::is_adults_only_order
 */
class BeStoreAdultsOnlyOrderTest extends IntegrationTestCase {

	/**
	 * Backups of the WC options changed by a test, restored on teardown.
	 *
	 * @var array<string, mixed>
	 */
	private $orig_options = array();

	/**
	 * IDs of orders and products created during a test, removed on teardown.
	 *
	 * @var int[]
	 */
	private $post_ids = array();

	/**
	 * Backup of the settings singleton's loaded option array.
	 *
	 * @var array
	 */
	private $orig_settings = array();

	/**
	 * Pin returns off so the label tests do not depend on the stored return setting.
	 */
	protected function setUp(): void {
		parent::setUp();

		$settings            = Settings::get_instance();
		$this->orig_settings = $settings->settings;

		$settings->settings['return_shipment_and_labels'] = 'none';
	}

	/**
	 * Restore the store options and settings, and remove the fixtures.
	 */
	protected function tearDown(): void {
		foreach ( $this->orig_options as $option => $value ) {
			update_option( $option, $value );
		}

		foreach ( $this->post_ids as $post_id ) {
			wp_delete_post( $post_id, true );
		}

		Settings::get_instance()->settings = $this->orig_settings;

		parent::tearDown();
	}

	/**
	 * @testdox A BE store's 18+ order to NL is an adults-only order with the ID check pre-selected.
	 */
	public function test_be_store_adult_order_to_nl_preselects_id_check(): void {
		$this->use_store( 'BE' );
		$order = $this->make_order( 'NL', true );

		$this->assertTrue( Utils::is_adults_only_order( $order ) );
		$this->assertSame( array( 'id_check' => 'yes' ), $this->default_options( $order ) );
	}

	/**
	 * @testdox A BE store's 18+ order to an NL pickup point gets no ID check pre-selected, since that route has no age-check product.
	 */
	public function test_be_store_adult_order_to_nl_pickup_point_does_not_preselect_id_check(): void {
		$this->use_store( 'BE' );
		$order = $this->make_order( 'NL', true, array( 'dropoff_points' => 'PNPNL-01-176227' ) );

		$this->assertTrue( Utils::is_adults_only_order( $order ) );
		$this->assertArrayNotHasKey( 'id_check', $this->default_options( $order ) );
	}

	/**
	 * @testdox An NL store's 18+ order to an NL pickup point keeps the ID check pre-selected.
	 */
	public function test_nl_store_adult_order_to_nl_pickup_point_preselects_id_check(): void {
		$this->use_store( 'NL' );
		$order = $this->make_order( 'NL', true, array( 'dropoff_points' => 'PNPNL-01-176227' ) );

		$this->assertSame( array( 'id_check' => 'yes' ), $this->default_options( $order ) );
	}

	/**
	 * @testdox A BE store's 18+ order to NL resolves to product 4895 and is sent on V4 with minimalAgeCheck 18+.
	 */
	public function test_be_store_adult_order_to_nl_maps_to_4895_with_age_check(): void {
		$this->use_store( 'BE' );
		$post_data = $this->post_data( $this->make_order( 'NL', true ), array( 'id_check' => 'yes' ) );

		$this->assertSame( '4895', ( new Item_Info( $post_data ) )->get_product_code() );

		$payload = $this->request_payload( $post_data );

		$this->assertSame( 'NL', $payload['receiver']['address']['countryIso'] );
		$this->assertSame( array( 'minimalAgeCheck' => '18+' ), $payload['services'] );
	}

	/**
	 * @testdox A BE store's 18+ order within Belgium gets no age check and keeps the BE defaults.
	 */
	public function test_be_store_adult_order_to_be_is_unchanged(): void {
		$this->use_store( 'BE' );
		$order = $this->make_order( 'BE', true );

		$this->assertFalse( Utils::is_adults_only_order( $order ) );
		$this->assertArrayNotHasKey( 'id_check', $this->default_options( $order ) );
	}

	/**
	 * @testdox A BE store's order to NL without an 18+ product is not an adults-only order.
	 */
	public function test_be_store_order_without_adult_product_is_not_adults_only(): void {
		$this->use_store( 'BE' );

		$this->assertFalse( Utils::is_adults_only_order( $this->make_order( 'NL', false ) ) );
	}

	/**
	 * @testdox An NL store's 18+ order to NL still gets the ID check and is sent with minimalAgeCheck 18+.
	 */
	public function test_nl_store_adult_order_to_nl_is_unchanged(): void {
		$this->use_store( 'NL' );
		$order = $this->make_order( 'NL', true );

		$this->assertTrue( Utils::is_adults_only_order( $order ) );
		$this->assertSame( array( 'id_check' => 'yes' ), $this->default_options( $order ) );

		$payload = $this->request_payload( $this->post_data( $order, array( 'id_check' => 'yes' ) ) );

		$this->assertSame( array( 'minimalAgeCheck' => '18+' ), $payload['services'] );
	}

	/**
	 * @testdox An NL store's 18+ order to BE is not an adults-only order.
	 */
	public function test_nl_store_adult_order_to_be_is_unchanged(): void {
		$this->use_store( 'NL' );

		$this->assertFalse( Utils::is_adults_only_order( $this->make_order( 'BE', true ) ) );
	}

	/**
	 * Configure a complete store address in the given country.
	 *
	 * @param string $country NL or BE.
	 */
	private function use_store( string $country ): void {
		$store = array(
			'NL' => array(
				'woocommerce_default_country' => 'NL',
				'woocommerce_store_address'   => 'Siriusdreef',
				'woocommerce_store_city'      => 'Hoofddorp',
				'woocommerce_store_postcode'  => '2132WT',
			),
			'BE' => array(
				'woocommerce_default_country' => 'BE',
				'woocommerce_store_address'   => 'Wetstraat 16',
				'woocommerce_store_city'      => 'Brussel',
				'woocommerce_store_postcode'  => '1000',
			),
		);

		$options                            = $store[ $country ];
		$options['woocommerce_weight_unit'] = 'kg';

		foreach ( $options as $option => $value ) {
			if ( ! array_key_exists( $option, $this->orig_options ) ) {
				$this->orig_options[ $option ] = get_option( $option );
			}
			update_option( $option, $value );
		}
	}

	/**
	 * Create an order with one physical product, optionally marked 18+.
	 *
	 * @param string $country  Shipping country.
	 * @param bool   $adult    Whether the product is adults-only.
	 * @param array  $frontend Checkout selection stored on the order, such as a pickup point.
	 * @return \WC_Order
	 */
	private function make_order( string $country, bool $adult, array $frontend = array() ): \WC_Order {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->set_regular_price( '10' );
		$product->set_weight( '0.5' );
		if ( $adult ) {
			$product->update_meta_data( Product_Single::ADULTS_ONLY_FIELD, 'yes' );
		}
		$product->save();
		$this->post_ids[] = $product->get_id();

		$order = new \WC_Order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_billing_phone( '0612345678' );
		$order->set_shipping_first_name( 'Jan' );
		$order->set_shipping_last_name( 'Jansen' );
		$order->set_shipping_address_1( 'Main Street' );
		$order->set_shipping_city( 'NL' === $country ? 'Amsterdam' : 'Antwerpen' );
		$order->set_shipping_postcode( 'NL' === $country ? '1234AB' : '2000' );
		$order->set_shipping_country( $country );
		$order->update_meta_data( '_shipping_house_number', '9' );
		if ( ! empty( $frontend ) ) {
			$order->update_meta_data( '_postnl_order_metadata', array( 'frontend' => $frontend ) );
		}
		$order->add_product( $product, 1 );
		$order->save();
		$this->post_ids[] = $order->get_id();

		return $order;
	}

	/**
	 * Build the post-data shape Order\Base::save_meta_value() hands to the label service.
	 *
	 * @param \WC_Order $order   Order.
	 * @param array     $backend Backend option flags ('yes' strings).
	 * @return array
	 */
	private function post_data( \WC_Order $order, array $backend ): array {
		return array(
			'order'                   => $order,
			'saved_data'              => array(
				'backend'  => array( 'delivery_type' => 'Standard' ) + $backend,
				'frontend' => array(),
			),
			'main_barcode'            => '3SDEVC0000001',
			'barcodes'                => array( '3SDEVC0000001' ),
			'return_barcode'          => '',
			'shipping_return_barcode' => '',
			'is_return_activated'     => false,
		);
	}

	/**
	 * Run V4 create() against a fake transport and return the decoded request body.
	 *
	 * @param array $post_data Post data from post_data().
	 * @return array
	 */
	private function request_payload( array $post_data ): array {
		$http    = new Failing_Http_Client();
		$service = new V4_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), $http ),
			'v4-integration-key',
			new NullLogger()
		);

		try {
			$service->create( $post_data );
		} catch ( \Exception $exception ) {
			$this->assertStringContainsString( 'trace-abc', $exception->getMessage(), 'create() must fail with the canned 401, not earlier: ' . $exception->getMessage() );
		}

		$this->assertNotNull( $http->last_request, 'The V4 request must reach the transport.' );

		return json_decode( (string) $http->last_request->getBody(), true );
	}

	/**
	 * Resolve the options the meta box pre-selects for an order without saved options.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	private function default_options( \WC_Order $order ): array {
		$handler = new class() extends Single {

			/**
			 * Load the settings and meta key without registering hooks.
			 */
			public function __construct() {
				$this->settings  = Settings::get_instance();
				$this->meta_name = '_' . $this->prefix . 'order_metadata';
			}

			/**
			 * Register no hooks.
			 */
			public function init_hooks() {}

			/**
			 * Expose the protected default resolver.
			 *
			 * @param \WC_Order $order Order.
			 * @return array
			 */
			public function defaults( $order ) {
				return $this->resolve_default_shipping_options( $order );
			}
		};

		return $handler->defaults( $order );
	}
}
