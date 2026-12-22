<?php
/**
 * Integration tests for a Belgian store's bulk label on an 18+ order to the Netherlands.
 *
 * The bulk action and the orders list "Create label" button label an order on its
 * pre-selected options, so a BE store's 18+ order to NL with nothing saved must
 * reach PostNL with the age check.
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
 * @covers \PostNLWooCommerce\Order\Bulk::generate_label_and_notes
 * @covers \PostNLWooCommerce\Utils::is_adults_only_order
 */
class BeStoreAdultsOnlyBulkLabelTest extends IntegrationTestCase {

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
	 * Backup of the settings singleton's loaded option array.
	 *
	 * @var array
	 */
	private $orig_settings = array();

	/**
	 * Configure a BE store with returns off.
	 */
	protected function setUp(): void {
		parent::setUp();

		$store = array(
			'woocommerce_default_country' => 'BE',
			'woocommerce_store_address'   => 'Wetstraat 16',
			'woocommerce_store_city'      => 'Brussel',
			'woocommerce_store_postcode'  => '1000',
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
	 * @testdox A BE store's bulk label for an 18+ order to NL with no saved options is sent with the age check alone.
	 */
	public function test_bulk_label_sends_the_age_check(): void {
		$payload = $this->bulk_label_payload( $this->make_order( true ) );

		$this->assertSame( array( 'minimalAgeCheck' => '18+' ), $payload['services'] );
	}

	/**
	 * @testdox A BE store's bulk label for an order to NL without an 18+ product is sent without the age check.
	 */
	public function test_bulk_label_without_an_adult_product_sends_no_age_check(): void {
		$payload = $this->bulk_label_payload( $this->make_order( false ) );

		$this->assertArrayNotHasKey( 'minimalAgeCheck', $payload['services'] ?? array() );
	}

	/**
	 * @testdox A BE store's bulk label for an 18+ order to NL keeps the options the merchant saved.
	 */
	public function test_bulk_label_keeps_the_saved_options(): void {
		$order_id = $this->make_order( true );
		$order    = wc_get_order( $order_id );
		$order->update_meta_data( '_postnl_order_metadata', array( 'backend' => array( 'only_home_address' => 'yes' ) ) );
		$order->save();

		$payload = $this->bulk_label_payload( $order_id );

		$this->assertSame( array( 'statedAddressOnly' => true ), $payload['services'] );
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

		$this->assertSame( 'error', $result['message']['type'] );
		$this->assertStringContainsString( 'trace-abc', $result['message']['message'], 'The label must fail on the canned 401, not earlier.' );
		$this->assertNotNull( $http->last_request, 'The V4 request must reach the transport.' );

		return json_decode( (string) $http->last_request->getBody(), true );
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
	 * Create an NL delivery order with one physical product, optionally marked 18+.
	 *
	 * @param bool $adult Whether the product is adults-only.
	 * @return int Order ID.
	 */
	private function make_order( bool $adult ): int {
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
		$order->set_shipping_city( 'Amsterdam' );
		$order->set_shipping_postcode( '1234AB' );
		$order->set_shipping_country( 'NL' );
		$order->update_meta_data( '_shipping_house_number', '9' );
		$order->add_product( $product, 1 );
		$order->save();
		$this->post_ids[] = $order->get_id();

		return $order->get_id();
	}
}
