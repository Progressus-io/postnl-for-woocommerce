<?php
/**
 * Integration tests for the label routes that used to go to the legacy API.
 *
 * Each test drives V4\Label\Service::create() with a WooCommerce order from an NL
 * or BE store against a fake transport, so it proves the route either reaches
 * labelconfirm with the expected services or stops with its own error before any
 * request.
 *
 * @package PostNLWooCommerce\Tests\Integration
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
 * @covers \PostNLWooCommerce\Rest_API\V4\Label\Eligibility
 */
class V4LabelRoutesTest extends IntegrationTestCase {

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
	 * Return-label setting before setUp() changed it; null when it was unset.
	 *
	 * @var string|null
	 */
	private $orig_return_setting = null;

	/**
	 * Pin returns off so the routes don't depend on the stored return setting.
	 */
	protected function setUp(): void {
		parent::setUp();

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
	 * @testdox A BE store's evening order to NL is sent on V4 with the evening window.
	 */
	public function test_be_to_nl_evening_is_sent_with_the_evening_window(): void {
		$this->use_store( 'BE' );

		$payload = $this->request_payload( 'NL', array(), $this->delivery_day( 'Evening', '17:30', '22:00' ) );

		$this->assertSame( 'evening', $payload['services']['deliveryWindow']['service'] ?? null, 'Payload: ' . wp_json_encode( $payload['services'] ?? null ) );
		$this->assertArrayNotHasKey( 'guaranteedBefore', $payload['services']['deliveryWindow'] );
	}

	/**
	 * @testdox A BE store's morning order to NL is sent on V4 with the guarantee its slot ends on.
	 * @dataProvider be_to_nl_morning_provider
	 *
	 * @param string $slot_end  Stored end of the morning slot.
	 * @param string $guarantee Expected guaranteedBefore.
	 */
	public function test_be_to_nl_morning_is_sent_with_its_guarantee( string $slot_end, string $guarantee ): void {
		$this->use_store( 'BE' );

		$payload = $this->request_payload( 'NL', array(), $this->delivery_day( '08:00-12:00', '08:00', $slot_end ) );

		$this->assertSame( $guarantee, $payload['services']['deliveryWindow']['guaranteedBefore'] ?? null, 'Payload: ' . wp_json_encode( $payload['services'] ?? null ) );
	}

	/**
	 * Morning slot ends and the guarantee each must send.
	 *
	 * @return array
	 */
	public static function be_to_nl_morning_provider(): array {
		return array(
			'before 10:00' => array( '10:00:00', '10:00' ),
			'before 12:00' => array( '12:00', '12:00' ),
		);
	}

	/**
	 * @testdox A BE store's ID check order to NL (row 72) sends only the 18+ age check.
	 */
	public function test_be_to_nl_id_check_sends_only_the_age_check(): void {
		$this->use_store( 'BE' );

		$payload = $this->request_payload(
			'NL',
			array(
				'id_check'              => 'yes',
				'only_home_address'     => 'yes',
				'signature_on_delivery' => 'yes',
			)
		);

		$this->assertSame( array( 'minimalAgeCheck' => '18+' ), $payload['services'] ?? null );
	}

	/**
	 * @testdox A BE store's evening or morning order within Belgium stops with the within-Belgium error and sends nothing.
	 * @dataProvider be_window_provider
	 *
	 * @param string $type  Stored delivery day type.
	 * @param string $from  Slot start.
	 * @param string $to    Slot end.
	 * @param string $label Slot name the error must use.
	 */
	public function test_be_to_be_window_is_refused( string $type, string $from, string $to, string $label ): void {
		$this->use_store( 'BE' );

		$message = $this->refusal( 'BE', array(), $this->delivery_day( $type, $from, $to ) );

		$this->assertSame( "The customer chose {$label} delivery, which PostNL doesn't offer within Belgium, so no label was created.", $message );
	}

	/**
	 * BE delivery windows and the slot name the error uses.
	 *
	 * @return array
	 */
	public static function be_window_provider(): array {
		return array(
			'evening' => array( 'Evening', '17:30', '22:00', 'evening' ),
			'morning' => array( '08:00-12:00', '08:00', '10:00:00', 'morning' ),
		);
	}

	/**
	 * @testdox An NL store's pickup point on a non-EU order stops with the pickup point error and sends nothing.
	 */
	public function test_pickup_point_on_a_non_eu_order_is_refused(): void {
		$this->use_store( 'NL' );

		$message = $this->refusal( 'US', array( 'parcel_non_eu' => 'yes' ), $this->pickup_point(), 'CA' );

		$this->assertStringContainsString( 'The customer chose a PostNL pickup point, but this order ships to US.', $message );
		$this->assertStringNotContainsString( 'Change the shipping options', $message );
	}

	/**
	 * @testdox An NL order V4 can't label stops with the error for its reason and sends nothing.
	 * @dataProvider refused_order_provider
	 *
	 * @param array  $backend   Backend option flags.
	 * @param string $selection Checkout selection: 'evening', 'morning' or 'pickup without code'.
	 * @param string $expected  Error the order must show.
	 */
	public function test_order_v4_cannot_label_stops_with_its_error( array $backend, string $selection, string $expected ): void {
		$this->use_store( 'NL' );

		$frontends = array(
			'evening'             => $this->delivery_day( 'Evening', '17:30', '22:00' ),
			'morning'             => $this->delivery_day( '08:00-12:00', '08:00', '10:00:00' ),
			'pickup without code' => array( 'dropoff_points' => 'PNPNL' ) + $this->pickup_point(),
		);

		$this->assertSame( $expected, $this->refusal( 'NL', $backend, $frontends[ $selection ] ) );
	}

	/**
	 * Orders V4 refuses before any request, with the error each must show.
	 *
	 * @return array
	 */
	public static function refused_order_provider(): array {
		return array(
			'pickup point without code'  => array( array(), 'pickup without code', "The pickup point on this order has no PostNL location code, so the parcel can't be sent there. Check the pickup point on the order and create the label again." ),
			'age check with evening'     => array( array( 'id_check' => 'yes' ), 'evening', "PostNL doesn't combine the age check with evening delivery. Remove one of them and create the label again." ),
			'age check with morning'     => array( array( 'id_check' => 'yes' ), 'morning', "PostNL doesn't combine the age check with morning delivery. Remove one of them and create the label again." ),
			'delivery code with morning' => array(
				array(
					'delivery_code_at_door' => 'yes',
					'insured_shipping'      => 'yes',
				),
				'morning',
				"PostNL doesn't combine a delivery code with morning delivery. Remove one of them and create the label again.",
			),
		);
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * Configure the store country and address.
	 *
	 * @param string $country Store country, NL or BE.
	 * @return void
	 */
	private function use_store( string $country ): void {
		$store = 'BE' === $country
			? array(
				'woocommerce_default_country' => 'BE',
				'woocommerce_store_address'   => 'Wetstraat 16',
				'woocommerce_store_city'      => 'Brussel',
				'woocommerce_store_postcode'  => '1000',
			)
			: array(
				'woocommerce_default_country' => 'NL',
				'woocommerce_store_address'   => 'Siriusdreef',
				'woocommerce_store_city'      => 'Hoofddorp',
				'woocommerce_store_postcode'  => '2132WT',
			);

		$store['woocommerce_weight_unit'] = 'kg';

		foreach ( $store as $option => $value ) {
			if ( ! array_key_exists( $option, $this->orig_options ) ) {
				$this->orig_options[ $option ] = get_option( $option );
			}
			update_option( $option, $value );
		}
	}

	/**
	 * Frontend data for a delivery day five days from now.
	 *
	 * @param string $type Stored delivery day type ('Evening', '08:00-12:00').
	 * @param string $from Slot start.
	 * @param string $to   Slot end.
	 * @return array
	 */
	private function delivery_day( string $type, string $from, string $to ): array {
		return array(
			'delivery_day'      => 'yes',
			'delivery_day_date' => current_datetime()->modify( '+5 days' )->format( 'd-m-Y' ),
			'delivery_day_from' => $from,
			'delivery_day_to'   => $to,
			'delivery_day_type' => $type,
		);
	}

	/**
	 * Frontend data for an NL pickup point.
	 *
	 * @return array
	 */
	private function pickup_point(): array {
		return array(
			'dropoff_points'                   => '176227',
			'dropoff_points_address_company'   => 'Primera',
			'dropoff_points_address_address_1' => 'Kerkstraat',
			'dropoff_points_address_address_2' => '1',
			'dropoff_points_address_city'      => 'Amsterdam',
			'dropoff_points_address_postcode'  => '1017GA',
			'dropoff_points_address_country'   => 'NL',
			'dropoff_points_date'              => '06-10-2026',
			'dropoff_points_time'              => '',
		);
	}

	/**
	 * A V4 label service sending through the given fake transport.
	 *
	 * @param Failing_Http_Client $http Fake transport.
	 * @return V4_Label_Service
	 */
	private function make_service( Failing_Http_Client $http ): V4_Label_Service {
		return new V4_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), $http ),
			'v4-integration-key',
			new NullLogger()
		);
	}

	/**
	 * Run create() for a new order and return the decoded request body.
	 *
	 * The fake transport answers 401, so create() throws after sending.
	 *
	 * @param string $country  Shipping country.
	 * @param array  $backend  Backend option flags ('yes' strings).
	 * @param array  $frontend Frontend (checkout) selection.
	 * @return array
	 */
	private function request_payload( string $country, array $backend, array $frontend = array() ): array {
		$http = new Failing_Http_Client();

		try {
			$this->make_service( $http )->create( $this->make_post_data( $country, $backend, $frontend ) );
		} catch ( \Exception $exception ) {
			$this->assertStringContainsString( 'trace-abc', $exception->getMessage(), 'create() must fail with the canned 401, not earlier: ' . $exception->getMessage() );
		}

		$this->assertNotNull( $http->last_request, 'The V4 request must reach the transport.' );

		return json_decode( (string) $http->last_request->getBody(), true );
	}

	/**
	 * Run create() for an order V4 must refuse and return the error message.
	 *
	 * @param string $country  Shipping country.
	 * @param array  $backend  Backend option flags ('yes' strings).
	 * @param array  $frontend Frontend (checkout) selection.
	 * @param string $state    Shipping state.
	 * @return string
	 */
	private function refusal( string $country, array $backend, array $frontend, string $state = '' ): string {
		$http   = new Failing_Http_Client();
		$caught = null;

		try {
			$this->make_service( $http )->create( $this->make_post_data( $country, $backend, $frontend, $state ) );
		} catch ( \Exception $exception ) {
			$caught = $exception;
		}

		$this->assertNotNull( $caught, 'create() must refuse the label.' );
		$this->assertNull( $http->last_request, 'Nothing may be sent to PostNL: ' . $caught->getMessage() );

		return html_entity_decode( $caught->getMessage(), ENT_QUOTES );
	}

	/**
	 * Build an order with one physical product and the post-data shape
	 * Order\Base::save_meta_value() hands to the label service.
	 *
	 * @param string $country  Shipping country.
	 * @param array  $backend  Backend option flags.
	 * @param array  $frontend Frontend selection.
	 * @param string $state    Shipping state.
	 * @return array
	 */
	private function make_post_data( string $country, array $backend, array $frontend, string $state = '' ): array {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->set_regular_price( '10' );
		$product->set_weight( '0.5' );
		$product->save();
		$this->post_ids[] = $product->get_id();

		$order = new \WC_Order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_billing_phone( '0612345678' );
		$order->set_shipping_first_name( 'Jan' );
		$order->set_shipping_last_name( 'Jansen' );
		$order->set_shipping_address_1( 'Main Street' );
		$order->set_shipping_city( 'Amsterdam' );
		$order->set_shipping_postcode( '1234AB' );
		$order->set_shipping_country( $country );
		$order->set_shipping_state( $state );
		$order->update_meta_data( '_shipping_house_number', '9' );
		$order->add_product( $product, 1 );
		$order->save();
		$this->post_ids[] = $order->get_id();

		return array(
			'order'               => $order,
			'saved_data'          => array(
				'backend'  => array( 'delivery_type' => 'Standard' ) + $backend,
				'frontend' => $frontend,
			),
			'is_return_activated' => false,
		);
	}
}
