<?php
/**
 * Integration tests for the Zonos references in the /v1/shipment request a label creation sends.
 *
 * Runs the label flow from the order screen's save handler down to the HTTP request.
 * pre_http_request answers every call, so nothing leaves the container.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Order\Single as Order_Single;
use PostNLWooCommerce\Product\Single;
use PostNLWooCommerce\Shipping_Method\PostNL;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;

/**
 * @covers \PostNLWooCommerce\Rest_API\Legacy\Shipping\Client
 * @covers \PostNLWooCommerce\Rest_API\Legacy\Shipping\Item_Info
 * @covers \PostNLWooCommerce\Shipping_Method\Settings::get_zonos_account_reference
 */
class ZonosLabelRequestTest extends IntegrationTestCase {

	/**
	 * Backups of the WC options changed by a test, restored on teardown.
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
	 * IDs of products created during a test, removed on teardown.
	 *
	 * @var int[]
	 */
	private $product_ids = array();

	/**
	 * Orders created during a test, removed on teardown.
	 *
	 * @var \WC_Order[]
	 */
	private $orders = array();

	/**
	 * Decoded bodies of the intercepted /v1/shipment requests.
	 *
	 * @var array[]
	 */
	private $shipment_requests = array();

	/**
	 * Configure an NL store that ships worldwide, and intercept its HTTP calls.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orig_settings = Settings::get_instance()->settings;
		$this->orig_post     = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$this->set_option( 'woocommerce_postnl_settings', get_option( 'woocommerce_postnl_settings' ) );
		$this->set_option( 'woocommerce_default_country', 'NL' );
		$this->set_option( 'woocommerce_store_address', 'Siriusdreef' );
		$this->set_option( 'woocommerce_store_address_2', '42' );
		$this->set_option( 'woocommerce_store_city', 'Hoofddorp' );
		$this->set_option( 'woocommerce_store_postcode', '2132WT' );
		$this->set_option( 'woocommerce_weight_unit', 'kg' );

		Settings::get_instance()->settings = array_merge(
			$this->orig_settings,
			array(
				'api_keys'                   => 'test-key',
				'environment_mode'           => 'production',
				'customer_code'              => 'DEVC',
				'customer_num'               => '11223344',
				'return_company'             => 'Test Store',
				'globalpack_customer_code'   => '1234',
				'globalpack_barcode_type'    => 'CD',
				'hs_tariff_code'             => '6109100010',
				'country_origin'             => 'NL',
				'return_shipment_and_labels' => 'none',
				'zonos_account_reference'    => 'organization_0rpnhtfz8kkfc',
			)
		);

		add_filter( 'pre_http_request', array( $this, 'intercept' ), 1, 3 );
	}

	/**
	 * Restore the options, settings and $_POST, and remove the fixtures.
	 */
	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'intercept' ), 1 );

		foreach ( $this->orders as $order ) {
			$order->delete( true );
		}

		foreach ( array_reverse( $this->product_ids ) as $product_id ) {
			wp_delete_post( $product_id, true );
		}

		foreach ( $this->orig_options as $option => $value ) {
			if ( false === $value ) {
				delete_option( $option );
			} else {
				update_option( $option, $value );
			}
		}

		Settings::get_instance()->settings = $this->orig_settings;
		$_POST                             = $this->orig_post;

		parent::tearDown();
	}

	/**
	 * Answer the barcode call with a barcode and every other call with an error, and record /v1/shipment.
	 *
	 * @param mixed  $preempt Short-circuit value.
	 * @param array  $args    Request arguments.
	 * @param string $url     Request URL.
	 * @return array
	 */
	public function intercept( $preempt, $args, $url ) {
		$is_barcode = false !== strpos( $url, '/barcode' );

		if ( false !== strpos( $url, '/v1/shipment' ) ) {
			$this->shipment_requests[] = json_decode( (string) $args['body'], true );
		}

		return array(
			'headers'  => array(),
			'body'     => $is_barcode
				? (string) wp_json_encode( array( 'Barcode' => sprintf( 'CD%09dNL', wp_rand( 1, 999999999 ) ) ) )
				: (string) wp_json_encode( array( 'Errors' => array( array( 'Description' => 'Answered by the test.' ) ) ) ),
			'response' => array(
				'code'    => $is_barcode ? 200 : 400,
				'message' => $is_barcode ? 'OK' : 'Bad Request',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * @testdox Every shipment of a US order sent as three labels carries both references.
	 */
	public function test_every_shipment_of_a_multi_label_order_has_the_references(): void {
		$shipments = $this->shipments_for( $this->simple_product( 'catalog_item_2apygnq7bze2h' ), array( 'postnl_num_labels' => '3' ) );

		$this->assertCount( 3, $shipments );
		foreach ( $shipments as $shipment ) {
			$this->assertSame( 'organization_0rpnhtfz8kkfc', $shipment['Customs']['ExternalAccountReference'] );
			$this->assertSame( 'catalog_item_2apygnq7bze2h', $shipment['Customs']['Content'][0]['ExternalProductReference'] );
		}
	}

	/**
	 * @testdox A Belgian store's US label carries both references.
	 */
	public function test_belgian_store_sends_both_references(): void {
		update_option( 'woocommerce_default_country', 'BE' );

		$customs = $this->shipments_for( $this->simple_product( 'catalog_item_2apygnq7bze2h' ) )[0]['Customs'];

		$this->assertSame( 'organization_0rpnhtfz8kkfc', $customs['ExternalAccountReference'] );
		$this->assertSame( 'catalog_item_2apygnq7bze2h', $customs['Content'][0]['ExternalProductReference'] );
	}

	/**
	 * @testdox The organization ID saved on the settings screen is the one a US label sends, for $country stores.
	 * @dataProvider store_country_provider
	 *
	 * @param string $country Store country.
	 */
	public function test_organization_id_saved_in_the_settings_is_sent( string $country ): void {
		update_option( 'woocommerce_default_country', $country );
		update_option( 'woocommerce_postnl_settings', Settings::get_instance()->settings );

		$_POST = array( 'woocommerce_postnl_zonos_account_reference' => ' organization_from_form ' );
		foreach ( Settings::get_instance()->settings as $key => $value ) {
			if ( 'zonos_account_reference' !== $key && is_string( $value ) ) {
				$_POST[ 'woocommerce_postnl_' . $key ] = $value;
			}
		}
		( new PostNL() )->process_admin_options();

		$customs = $this->shipments_for( $this->simple_product( '' ) )[0]['Customs'];

		$this->assertSame( 'organization_from_form', $customs['ExternalAccountReference'] );
	}

	/**
	 * @testdox The settings screen shows the Zonos Organization ID with its label and tip, for $country stores.
	 * @dataProvider store_country_provider
	 *
	 * @param string $country Store country.
	 */
	public function test_setting_is_shown_with_its_label_and_tip( string $country ): void {
		update_option( 'woocommerce_default_country', $country );

		$method = new PostNL();
		$html   = $method->generate_settings_html( array_intersect_key( $method->get_form_fields(), array( 'zonos_account_reference' => true ) ), false );

		$this->assertStringContainsString( 'name="woocommerce_postnl_zonos_account_reference"', $html );
		$this->assertMatchesRegularExpression( '/<label[^>]*>\s*Zonos Organization ID <span class="woocommerce-help-tip"[^>]*Your organization ID from your Zonos account/', $html );
	}

	/**
	 * Countries the plugin supports stores in.
	 *
	 * @return array<string, array{string}>
	 */
	public static function store_country_provider(): array {
		return array(
			'Dutch'   => array( 'NL' ),
			'Belgian' => array( 'BE' ),
		);
	}

	/**
	 * Create a US label for one product and return the shipments sent to PostNL.
	 *
	 * @param \WC_Product          $product   Ordered product.
	 * @param array<string, mixed> $form_data Posted label form.
	 * @return array[]
	 */
	private function shipments_for( \WC_Product $product, array $form_data = array() ): array {
		$order = new \WC_Order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_shipping_first_name( 'John' );
		$order->set_shipping_last_name( 'Smith' );
		$order->set_shipping_address_1( '350 Fifth Avenue' );
		$order->set_shipping_city( 'New York' );
		$order->set_shipping_state( 'NY' );
		$order->set_shipping_postcode( '10118' );
		$order->set_shipping_country( 'US' );
		$order->add_product( $product, 1 );
		$order->save();
		$this->orders[] = $order;

		$handler = new class() extends Order_Single {

			/**
			 * Register no hooks.
			 */
			public function init_hooks() {}
		};

		try {
			$handler->save_meta_value( $order->get_id(), $form_data );
		} catch ( \Exception $exception ) {
			// The intercepted /v1/shipment call always answers with this error.
			$this->assertStringContainsString( 'Answered by the test.', $exception->getMessage() );
		}

		$this->assertCount( 1, $this->shipment_requests, 'The label must send one /v1/shipment request.' );

		return $this->shipment_requests[0]['Shipments'];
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
		$this->product_ids[] = $product->get_id();

		return $product;
	}

	/**
	 * Set a WC option and remember its value for teardown.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  New value.
	 */
	private function set_option( string $option, $value ): void {
		$this->orig_options[ $option ] = get_option( $option );
		update_option( $option, $value );
	}
}
