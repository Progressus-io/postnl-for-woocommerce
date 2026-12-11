<?php
/**
 * Integration tests for the request the V4 label service sends for a real order.
 *
 * Each test drives V4\Label\Service::create() with a WooCommerce order against a
 * fake transport and asserts on the JSON body, so it proves the order's data
 * survives Item_Info parsing, eligibility, the mapper and the request builder.
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Rest_API\V4\Label\Service as V4_Label_Service;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;
use PostNLWooCommerce\Tests\Support\Client_Factory_Settings;
use PostNLWooCommerce\Tests\Support\Failing_Http_Client;
use PostNLWooCommerce\Tests\Support\Spy_Label_Client_Factory;
use Psr\Log\NullLogger;

/**
 * @covers \PostNLWooCommerce\Rest_API\V4\Label\Service
 */
class V4LabelRequestTest extends IntegrationTestCase {

	/**
	 * Backups of the WC options changed by setUp(), restored on teardown.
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
	 * Return-label setting before setUp() changed it; null when it was unset.
	 *
	 * @var string|null
	 */
	private $orig_return_setting = null;

	/**
	 * Configure a complete NL store address; Item_Info rejects an unconfigured store.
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

		// Pin returns off so these tests do not depend on the stored return setting.
		$settings                  = Settings::get_instance();
		$this->orig_return_setting = $settings->settings['return_shipment_and_labels'] ?? null;

		$settings->settings['return_shipment_and_labels'] = 'none';
	}

	/**
	 * Restore the store options and remove the fixtures created by the test.
	 */
	protected function tearDown(): void {
		foreach ( $this->orig_options as $option => $value ) {
			update_option( $option, $value );
		}

		foreach ( $this->post_ids as $post_id ) {
			wp_delete_post( $post_id, true );
		}

		if ( null === $this->orig_return_setting ) {
			unset( Settings::get_instance()->settings['return_shipment_and_labels'] );
		} else {
			Settings::get_instance()->settings['return_shipment_and_labels'] = $this->orig_return_setting;
		}

		parent::tearDown();
	}

	/**
	 * @testdox A pickup order placed through V4 checkout, which stores no pickup time, sends its location code as the deliveryLocation.
	 */
	public function test_pickup_order_sends_the_delivery_location(): void {
		$payload = $this->request_payload(
			'NL',
			array(),
			array(
				'dropoff_points'                   => '176227',
				'dropoff_points_address_company'   => 'Primera',
				'dropoff_points_address_address_1' => 'Kerkstraat',
				'dropoff_points_address_address_2' => '1',
				'dropoff_points_address_city'      => 'Amsterdam',
				'dropoff_points_address_postcode'  => '1017GA',
				'dropoff_points_address_country'   => 'NL',
				'dropoff_points_date'              => '06-10-2026',
				'dropoff_points_time'              => '',
			)
		);

		$this->assertSame( array( 'pickupLocationId' => '176227' ), $payload['deliveryLocation'] );
		$this->assertSame( '1234AB', $payload['receiver']['address']['postalCode'], 'The receiver must stay the customer.' );
		$this->assertSame( current_datetime()->format( 'Y-m-d' ), $payload['handoverDate'], 'A past pickup date hands over today.' );
	}

	/**
	 * @testdox A parcel locker order sends the locker's location code as the deliveryLocation, like a retail pickup.
	 */
	public function test_parcel_locker_order_sends_the_locker_as_delivery_location(): void {
		$payload = $this->request_payload(
			'NL',
			array(),
			array(
				'dropoff_points'                   => '409465',
				'dropoff_points_type'              => 'ParcelMachine',
				'dropoff_points_address_company'   => 'Pakketautomaat',
				'dropoff_points_address_address_1' => 'Weena',
				'dropoff_points_address_address_2' => '691',
				'dropoff_points_address_city'      => 'ROTTERDAM',
				'dropoff_points_address_postcode'  => '3013AM',
				'dropoff_points_address_country'   => 'NL',
				'dropoff_points_date'              => '18-11-2026',
				'dropoff_points_time'              => '',
			)
		);

		$this->assertSame( array( 'pickupLocationId' => '409465' ), $payload['deliveryLocation'] );
		$this->assertSame( '1234AB', $payload['receiver']['address']['postalCode'], 'The receiver must stay the customer, not the locker.' );
	}

	/**
	 * @testdox Options set through the bulk "Change shipping options" action reach V4 with their services.
	 */
	public function test_bulk_options_reach_v4(): void {
		$payload = $this->request_payload(
			'BE',
			array(
				'standard_belgium'  => 'yes',
				'only_home_address' => 'yes',
			)
		);

		$this->assertTrue( $payload['services']['statedAddressOnly'] );
	}

	/**
	 * @testdox A letterbox order sends the letterbox shipment type with the duration of its variant.
	 * @dataProvider letterbox_provider
	 *
	 * @param string $variant  Stored _postnl_letterbox_type.
	 * @param string $duration Expected deliveryWindow duration.
	 */
	public function test_letterbox_order_sends_its_duration( string $variant, string $duration ): void {
		$payload = $this->request_payload( 'NL', array( 'letterbox' => 'yes' ), array(), array( '_postnl_letterbox_type' => $variant ) );

		$this->assertSame( 'letterbox', $payload['shipmentType'] );
		$this->assertSame( array( 'duration' => $duration ), $payload['services']['deliveryWindow'] );
	}

	/**
	 * Letterbox variants and the duration each must send.
	 *
	 * @return array
	 */
	public static function letterbox_provider(): array {
		return array(
			'24h (2928)' => array( 'letterbox', '24hours' ),
			'48h (2948)' => array( 'letterbox_48', 'non24hours' ),
		);
	}

	/**
	 * @testdox An insured NL to BE parcel is sent on V4 to the Belgian address, signature implicit.
	 */
	public function test_nl_to_be_parcel_is_sent_on_v4(): void {
		$payload = $this->request_payload(
			'BE',
			array(
				'insured_shipping'      => 'yes',
				'signature_on_delivery' => 'yes',
			)
		);

		$this->assertSame( 'BE', $payload['receiver']['address']['countryIso'] );
		// Signature is implicit on the insured BE parcel, so it is never sent separately.
		$this->assertArrayNotHasKey( 'deliveryConfirmation', $payload['services'] );
		$this->assertSame( 10.0, (float) $payload['services']['insuredValue'], 'The insured amount is the order item subtotal.' );
	}

	/**
	 * @testdox An option combination with no V4 product stops with an error on the order and sends nothing.
	 */
	public function test_option_combination_without_a_v4_product_is_refused(): void {
		$http    = new Failing_Http_Client();
		$service = new V4_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), $http ),
			'v4-integration-key',
			new NullLogger()
		);
		$caught  = null;

		try {
			$service->create( $this->make_post_data( 'NL', array( 'insured_shipping' => 'yes' ), array(), array() ) );
		} catch ( \Exception $exception ) {
			$caught = $exception;
		}

		$this->assertNotNull( $caught, 'create() must refuse the label.' );
		$this->assertStringContainsString( 'PostNL has no product for a shipment from NL to NL with these options: insured shipping.', $caught->getMessage() );
		$this->assertNull( $http->last_request, 'Nothing may be sent to PostNL.' );
	}

	/**
	 * @testdox An order with "Shipment and return label" sends the outbound label on V4 without a return part.
	 */
	public function test_shipment_and_return_order_is_sent_on_v4_without_a_return(): void {
		$payload = $this->request_payload( 'NL', array( 'create_shipment_return_label' => 'yes' ) );

		$this->assertSame( 'NL', $payload['receiver']['address']['countryIso'] );
		$this->assertEmpty( $payload['services'] ?? array(), 'The base parcel carries no services, so no return part.' );
	}

	/**
	 * @testdox A pickup point on an EU order stops with an error naming the pickup point and sends nothing.
	 */
	public function test_pickup_point_on_eu_order_is_refused(): void {
		$http    = new Failing_Http_Client();
		$service = new V4_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), $http ),
			'v4-integration-key',
			new NullLogger()
		);
		$caught  = null;

		try {
			$service->create(
				$this->make_post_data(
					'DE',
					array( 'eu_parcel' => 'yes' ),
					array(
						'dropoff_points'                   => '176227',
						'dropoff_points_address_company'   => 'Primera',
						'dropoff_points_address_address_1' => 'Kerkstraat',
						'dropoff_points_address_address_2' => '1',
						'dropoff_points_address_city'      => 'Amsterdam',
						'dropoff_points_address_postcode'  => '1017GA',
						'dropoff_points_address_country'   => 'NL',
						'dropoff_points_date'              => '06-10-2026',
						'dropoff_points_time'              => '',
					),
					array()
				)
			);
		} catch ( \Exception $exception ) {
			$caught = $exception;
		}

		$this->assertNotNull( $caught, 'create() must refuse the label.' );
		$this->assertStringContainsString( 'pickup point', $caught->getMessage() );
		$this->assertStringContainsString( 'ships to DE', $caught->getMessage() );
		$this->assertStringNotContainsString( 'Change the shipping options', $caught->getMessage() );
		$this->assertNull( $http->last_request, 'Nothing may be sent to PostNL.' );
	}

	/**
	 * Run create() for a new order and return the decoded request body.
	 *
	 * The fake transport answers 401, so create() throws after sending. A null
	 * request means the order fell back to the legacy pipeline instead.
	 *
	 * @param string $country  Shipping country.
	 * @param array  $backend  Backend option flags ('yes' strings).
	 * @param array  $frontend Frontend (checkout) selection.
	 * @param array  $meta     Extra order meta.
	 * @return array
	 */
	private function request_payload( string $country, array $backend, array $frontend = array(), array $meta = array() ): array {
		$http    = new Failing_Http_Client();
		$service = new V4_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), $http ),
			'v4-integration-key',
			new NullLogger()
		);

		try {
			$service->create( $this->make_post_data( $country, $backend, $frontend, $meta ) );
		} catch ( \Exception $exception ) {
			$this->assertStringContainsString( 'trace-abc', $exception->getMessage(), 'create() must fail with the canned 401, not earlier: ' . $exception->getMessage() );
		}

		$this->assertNotNull( $http->last_request, 'The V4 request must reach the transport; null means the order fell back to legacy.' );

		return json_decode( (string) $http->last_request->getBody(), true );
	}

	/**
	 * Build an order with one physical product and the post-data shape
	 * Order\Base::save_meta_value() hands to the label service.
	 *
	 * @param string $country  Shipping country.
	 * @param array  $backend  Backend option flags.
	 * @param array  $frontend Frontend selection.
	 * @param array  $meta     Extra order meta.
	 * @return array
	 */
	private function make_post_data( string $country, array $backend, array $frontend, array $meta ): array {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->set_regular_price( '10' );
		$product->set_weight( '0.5' );
		$product->save();
		$this->post_ids[] = $product->get_id();

		$order = new \WC_Order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_shipping_first_name( 'Jan' );
		$order->set_shipping_last_name( 'Jansen' );
		$order->set_shipping_address_1( 'Main Street' );
		$order->set_shipping_city( 'Amsterdam' );
		$order->set_shipping_postcode( '1234AB' );
		$order->set_shipping_country( $country );
		$order->update_meta_data( '_shipping_house_number', '9' );

		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}

		$order->add_product( $product, 1 );
		$order->save();
		$this->post_ids[] = $order->get_id();

		return array(
			'order'                   => $order,
			'saved_data'              => array(
				'backend'  => array( 'delivery_type' => 'Standard' ) + $backend,
				'frontend' => $frontend,
			),
			'main_barcode'            => '3SDEVC0000001',
			'barcodes'                => array( '3SDEVC0000001' ),
			'return_barcode'          => '',
			'shipping_return_barcode' => '',
			'is_return_activated'     => false,
		);
	}
}
