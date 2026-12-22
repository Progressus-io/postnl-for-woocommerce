<?php
/**
 * Integration tests for a Belgian store's 18+ order to a pickup point in the Netherlands.
 *
 * PostNL has no age check product for a pickup from Belgium to the Netherlands, and
 * the order screen doesn't offer ID check there, so the bulk action and the orders
 * list button must label these orders the same way: as a plain pickup.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Order\Bulk;
use PostNLWooCommerce\Product\Single as Product_Single;
use PostNLWooCommerce\Rest_API\Service_Factory;
use PostNLWooCommerce\Rest_API\V4\Label\Service as V4_Label_Service;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;
use PostNLWooCommerce\Tests\Support\Client_Factory_Settings;
use PostNLWooCommerce\Tests\Support\Failing_Http_Client;
use PostNLWooCommerce\Tests\Support\Spy_Label_Client_Factory;
use Psr\Log\NullLogger;

/**
 * @covers \PostNLWooCommerce\Order\Base::get_shipping_options
 * @covers \PostNLWooCommerce\Order\Bulk::generate_label_and_notes
 */
class BeStoreAdultsOnlyPickupTest extends IntegrationTestCase {

	/**
	 * Backups of the WC options changed by a test.
	 *
	 * @var array<string, mixed>
	 */
	private $orig_options = array();

	/**
	 * IDs of orders and products created during a test.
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
	 * Turn returns off.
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
	 * @testdox A BE store's bulk label for an 18+ order to an NL pickup point goes out as a plain pickup, as from the order screen.
	 */
	public function test_be_store_pickup_is_labelled_without_id_check(): void {
		$this->use_store( 'BE' );

		$payload = $this->bulk_label_payload( $this->make_pickup_order() );

		$this->assertArrayNotHasKey( 'minimalAgeCheck', $payload['services'] ?? array() );
	}

	/**
	 * @testdox An NL store's bulk label for an 18+ order to an NL pickup point still carries the age check.
	 */
	public function test_nl_store_pickup_keeps_the_age_check(): void {
		$this->use_store( 'NL' );

		$payload = $this->bulk_label_payload( $this->make_pickup_order() );

		$this->assertSame( array( 'minimalAgeCheck' => '18+' ), $payload['services'] );
	}

	/**
	 * Run the bulk label for an order against a fake transport and return the request body.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	private function bulk_label_payload( int $order_id ): array {
		$http    = new Failing_Http_Client();
		$factory = new Service_Factory( $this->validated_key_settings() );
		$factory->inject_v4_service(
			'label',
			new V4_Label_Service(
				new Spy_Label_Client_Factory( new Client_Factory_Settings(), $http ),
				'v4-integration-key',
				new NullLogger()
			)
		);

		$bulk = new class( $factory ) extends Bulk {
			/**
			 * Factory serving the test label service.
			 *
			 * @var Service_Factory
			 */
			private $test_factory;

			/**
			 * Skip the parent constructor, which registers the admin hooks.
			 *
			 * @param Service_Factory $factory Factory serving the test label service.
			 */
			public function __construct( Service_Factory $factory ) {
				$this->settings     = Settings::get_instance();
				$this->meta_name    = '_' . $this->prefix . 'order_metadata';
				$this->test_factory = $factory;
			}

			/**
			 * Serve the test factory.
			 *
			 * @return Service_Factory
			 */
			protected function service_factory(): Service_Factory {
				return $this->test_factory;
			}
		};

		$result = $bulk->generate_label_and_notes( $order_id, array() );

		$this->assertStringContainsString( 'trace-abc', $result['message']['message'], 'The label must reach PostNL: ' . $result['message']['message'] );
		$this->assertNotNull( $http->last_request, 'The V4 request must reach the transport.' );

		return json_decode( (string) $http->last_request->getBody(), true );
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
	 * Key settings that report a validated new API key.
	 *
	 * @return object
	 */
	private function validated_key_settings(): object {
		return new class() {
			/**
			 * @return bool
			 */
			public function is_sandbox() {
				return true;
			}

			/**
			 * @return string
			 */
			public function get_api_key() {
				return 'integration-key';
			}

			/**
			 * @return string
			 */
			public function get_api_key_sandbox() {
				return 'integration-key';
			}

			/**
			 * @return string
			 */
			public function get_api_key_new() {
				return 'integration-key';
			}

			/**
			 * @return bool
			 */
			public function is_api_key_new_validated() {
				return true;
			}
		};
	}

	/**
	 * Create an NL order for an 18+ product with a retail pickup point chosen at checkout.
	 *
	 * @return int Order ID.
	 */
	private function make_pickup_order(): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->set_regular_price( '10' );
		$product->set_weight( '0.5' );
		$product->update_meta_data( Product_Single::ADULTS_ONLY_FIELD, 'yes' );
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
		$order->set_shipping_country( 'NL' );
		$order->update_meta_data( '_shipping_house_number', '9' );
		$order->update_meta_data(
			'_postnl_order_metadata',
			array(
				'frontend' => array(
					'dropoff_points'                   => '176227',
					'dropoff_points_type'              => 'PostNL Retail',
					'dropoff_points_address_company'   => 'Primera',
					'dropoff_points_address_address_1' => 'Kerkstraat',
					'dropoff_points_address_address_2' => '1',
					'dropoff_points_address_city'      => 'Amsterdam',
					'dropoff_points_address_postcode'  => '1017GA',
					'dropoff_points_address_country'   => 'NL',
					'dropoff_points_date'              => '06-10-2026',
					'dropoff_points_time'              => '',
				),
			)
		);
		$order->add_product( $product, 1 );
		$order->save();
		$this->post_ids[] = $order->get_id();

		return $order->get_id();
	}
}
