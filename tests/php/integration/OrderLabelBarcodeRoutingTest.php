<?php
/**
 * Integration tests for the barcode request in Order\Base::save_meta_value().
 *
 * A label routed to V4 gets its barcode from the label call, so save_meta_value()
 * must not request one first, and it stores one barcode per collo from the V4
 * service rather than the single barcode left on a merged multi-collo label.
 * Without a validated API key the label stops before any request.
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use Postnl\Sdk\Client\ResponseMeta;
use Postnl\Sdk\Enums\Payload\LabelOutputType;
use Postnl\Sdk\RequestData\V4\ShipmentDelivery\ShipmentDeliveryRequest;
use Postnl\Sdk\ResponseData\V4\Label;
use Postnl\Sdk\ResponseData\V4\LabelsCollection;
use Postnl\Sdk\ResponseData\V4\WarningsCollection;
use Postnl\Sdk\Service\ShipmentDelivery\Response\ShipmentDeliveryResponseInterface;
use Postnl\Sdk\Service\ShipmentDelivery\Response\ShipmentDeliveryResponseItem;
use Postnl\Sdk\Service\ShipmentDelivery\Response\ShipmentDeliveryResponseItemsCollection;
use PostNLWooCommerce\Order\Base as Order_Base;
use PostNLWooCommerce\Order\Bulk;
use PostNLWooCommerce\Rest_API\Contracts\Barcode_Service_Interface;
use PostNLWooCommerce\Rest_API\SDK\Client_Factory;
use PostNLWooCommerce\Rest_API\Service_Factory;
use PostNLWooCommerce\Rest_API\V4\Label\Service as V4_Label_Service;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;
use Psr\Log\NullLogger;

/**
 * Covers the barcode handling of the label save, with and without a validated API key.
 */
class OrderLabelBarcodeRoutingTest extends IntegrationTestCase {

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
	 * Configure a complete NL store address and turn returns off.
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

		$settings                  = Settings::get_instance();
		$this->orig_return_setting = $settings->settings['return_shipment_and_labels'] ?? null;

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

		if ( null === $this->orig_return_setting ) {
			unset( Settings::get_instance()->settings['return_shipment_and_labels'] );
		} else {
			Settings::get_instance()->settings['return_shipment_and_labels'] = $this->orig_return_setting;
		}

		parent::tearDown();
	}

	/**
	 * @testdox A V4 label requests no barcode and stores every collo barcode the V4 service reports.
	 */
	public function test_v4_label_skips_the_barcode_request(): void {

		$barcodes = new Counting_Barcode_Service();
		$label    = new Recording_V4_Label_Service( array( '3SV4COLLO1', '3SV4COLLO2' ) );
		$handler  = $this->make_handler( $barcodes, $label );

		$result = $handler->save_meta_value( $this->make_order(), array( 'postnl_num_labels' => '2' ) );

		$this->assertSame( 0, $barcodes->calls, 'A V4 label must not request a barcode first.' );
		$this->assertSame( '', $label->post_data['main_barcode'] ?? '', 'The V4 service must get no prefetched barcode.' );
		$this->assertSame(
			array( '3SV4COLLO1', '3SV4COLLO2' ),
			array_column( $result['saved_data']['barcodes'], 'value' ),
			'Every collo barcode is stored, not just the one on the merged label.'
		);
	}

	/**
	 * @testdox A V4 label harvests the barcode from the label when the service reports none.
	 */
	public function test_v4_label_falls_back_to_the_label_barcode(): void {

		$barcodes = new Counting_Barcode_Service();
		$handler  = $this->make_handler( $barcodes, new Recording_V4_Label_Service( array() ) );

		$result = $handler->save_meta_value( $this->make_order(), array() );

		$this->assertSame( 0, $barcodes->calls );
		$this->assertSame( array( '3SLABEL0001' ), array_column( $result['saved_data']['barcodes'], 'value' ) );
	}

	/**
	 * @testdox A V4 label service reused for the next order stores only that order's barcodes.
	 */
	public function test_reused_v4_label_service_stores_only_each_orders_barcodes(): void {

		$label   = new Stubbed_Response_V4_Label_Service(
			array(
				array( '3SORDERONE1', '3SORDERONE2' ),
				array( '3SORDERTWO1' ),
			)
		);
		$handler = $this->make_handler( new Counting_Barcode_Service(), $label );

		try {
			$first  = $handler->save_meta_value( $this->make_order(), array( 'postnl_num_labels' => '2' ) );
			$second = $handler->save_meta_value( $this->make_order(), array( 'postnl_num_labels' => '1' ) );
		} finally {
			foreach ( $label->label_files as $label_file ) {
				wp_delete_file( $label_file );
			}
		}

		$this->assertSame( array( '3SORDERONE1', '3SORDERONE2' ), array_column( $first['saved_data']['barcodes'], 'value' ) );
		$this->assertSame( array( '3SORDERTWO1' ), array_column( $second['saved_data']['barcodes'], 'value' ) );
	}

	/**
	 * @testdox Without a validated API key a label stops with the add-key error before any request.
	 */
	public function test_label_without_a_validated_key_requests_nothing(): void {
		$barcodes = new Counting_Barcode_Service();
		$label    = new Recording_V4_Label_Service( array() );
		$handler  = $this->make_handler( $barcodes, $label, false );

		try {
			$handler->save_meta_value( $this->make_order(), array() );
			$this->fail( 'A label without a validated API key must not be created.' );
		} catch ( \Exception $e ) {
			$this->assertSame( esc_html( Service_Factory::missing_key_message() ), $e->getMessage() );
		}

		$this->assertSame( 0, $barcodes->calls, 'No barcode may be requested.' );
	}

	/**
	 * @testdox Without a validated API key a bulk label reports the add-key error for the order and requests nothing.
	 */
	public function test_bulk_label_without_a_validated_key_reports_the_add_key_error(): void {
		$barcodes = new Counting_Barcode_Service();
		$factory  = new Service_Factory( null );
		$factory->set_legacy_service( 'barcode', $barcodes );

		$bulk = new class( $factory ) extends Bulk {
			/**
			 * Factory without a validated API key.
			 *
			 * @var Service_Factory
			 */
			private $test_factory;

			/**
			 * Skip the parent constructor, which registers the admin hooks.
			 *
			 * @param Service_Factory $factory Factory without a validated API key.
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

		$order_id = $this->make_order();
		$result   = $bulk->generate_label_and_notes( $order_id, array() );

		$this->assertSame( 'error', $result['message']['type'] );
		$this->assertSame( '#' . $order_id . ' : ' . esc_html( Service_Factory::missing_key_message() ), $result['message']['message'] );
		$this->assertArrayNotHasKey( 'labels_data', $result );
		$this->assertSame( 0, $barcodes->calls );
	}

	/**
	 * An Order\Base whose service factory serves the given test doubles.
	 *
	 * @param Counting_Barcode_Service $barcodes  Legacy barcode service.
	 * @param V4_Label_Service|null    $v4_label  V4 label service, injected when given.
	 * @param bool                     $validated Whether the factory sees a validated API key.
	 * @return Order_Base
	 */
	private function make_handler( Counting_Barcode_Service $barcodes, ?V4_Label_Service $v4_label, bool $validated = true ): Order_Base {
		$key_settings = new class( $validated ) {
			/**
			 * Store whether the key is validated.
			 *
			 * @param bool $validated Whether the key passed validation.
			 */
			public function __construct( private bool $validated ) {}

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
				return $this->validated;
			}
		};

		$factory = new Service_Factory( $key_settings );
		$factory->set_legacy_service( 'barcode', $barcodes );

		if ( null !== $v4_label ) {
			$factory->inject_v4_service( 'label', $v4_label );
		}

		return new class( $factory ) extends Order_Base {
			/**
			 * Factory serving the test doubles.
			 *
			 * @var Service_Factory
			 */
			private $test_factory;

			/**
			 * Skip the parent constructor, which registers the admin hooks.
			 *
			 * @param Service_Factory $factory Factory serving the test doubles.
			 */
			public function __construct( Service_Factory $factory ) {
				$this->settings     = Settings::get_instance();
				$this->meta_name    = '_' . $this->prefix . 'order_metadata';
				$this->test_factory = $factory;
			}

			/**
			 * No hooks for this test double.
			 */
			public function init_hooks() {}

			/**
			 * @return Service_Factory
			 */
			protected function service_factory(): Service_Factory {
				return $this->test_factory;
			}
		};
	}

	/**
	 * An NL order with one physical product.
	 *
	 * @return int Order ID.
	 */
	private function make_order(): int {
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
		$order->set_shipping_country( 'NL' );
		$order->update_meta_data( '_shipping_house_number', '9' );
		$order->add_product( $product, 1 );
		$order->save();
		$this->post_ids[] = $order->get_id();

		return $order->get_id();
	}
}

/**
 * Legacy barcode service that counts its calls and answers with numbered barcodes.
 */
class Counting_Barcode_Service implements Barcode_Service_Interface {

	/**
	 * Number of barcodes requested.
	 *
	 * @var int
	 */
	public int $calls = 0;

	/**
	 * Answer with the next numbered barcode.
	 *
	 * @param array $post_data Barcode request data.
	 * @return array
	 */
	public function generate( array $post_data ): array {
		++$this->calls;

		return array( 'Barcode' => '3SPREFETCH' . $this->calls );
	}
}

/**
 * V4 label service that records the post data and answers with one merged label.
 */
class Recording_V4_Label_Service extends V4_Label_Service {

	/**
	 * Post data create() received.
	 *
	 * @var array
	 */
	public array $post_data = array();

	/**
	 * Barcodes to report as issued.
	 *
	 * @var string[]
	 */
	private array $reported;

	/**
	 * @param string[] $reported Barcodes to report as issued.
	 */
	public function __construct( array $reported ) {
		parent::__construct( new Client_Factory( Settings::get_instance(), new NullLogger() ), 'integration-key', new NullLogger() );
		$this->reported = $reported;
	}

	/**
	 * Record the post data instead of calling PostNL.
	 *
	 * @param array $post_data Label post data.
	 * @return array
	 */
	public function create( array $post_data ): array {
		$this->post_data = $post_data;

		return array(
			'label' => array(
				'type'    => 'label',
				'barcode' => $this->reported[0] ?? '3SLABEL0001',
			),
		);
	}

	/**
	 * @return string[]
	 */
	public function issued_barcodes(): array {
		return $this->reported;
	}
}

/**
 * V4 label service that runs the real create() on queued responses instead of calling PostNL.
 */
class Stubbed_Response_V4_Label_Service extends V4_Label_Service {

	/**
	 * Label files written to disk, for the test to remove.
	 *
	 * @var string[]
	 */
	public array $label_files = array();

	/**
	 * Collo barcodes per queued response.
	 *
	 * @var array<int, string[]>
	 */
	private array $responses;

	/**
	 * @param array<int, string[]> $responses Collo barcodes per queued response.
	 */
	public function __construct( array $responses ) {
		parent::__construct( new Client_Factory( Settings::get_instance(), new NullLogger() ), 'integration-key', new NullLogger() );
		$this->responses = $responses;
	}

	/**
	 * Answer with the next queued response.
	 *
	 * @param ShipmentDeliveryRequest $request Label request.
	 * @param array                   $fields  Request fields.
	 * @return ShipmentDeliveryResponseInterface
	 */
	protected function confirm_label( ShipmentDeliveryRequest $request, array $fields ): ShipmentDeliveryResponseInterface {
		$items = array_map(
			static function ( string $barcode ): ShipmentDeliveryResponseItem {
				$label = new Label(
					label: base64_encode( 'PDF-BYTES-' . $barcode ),
					outputType: LabelOutputType::PDF,
					labelType: 'Label'
				);

				return new ShipmentDeliveryResponseItem(
					barcode: $barcode,
					labels: new LabelsCollection( array( $label ) ),
					partnerId: null,
					partnerBarcode: null
				);
			},
			array_shift( $this->responses )
		);

		return new class( new ShipmentDeliveryResponseItemsCollection( $items ) ) implements ShipmentDeliveryResponseInterface {
			/**
			 * @param ShipmentDeliveryResponseItemsCollection $items Collo items.
			 */
			public function __construct( private ShipmentDeliveryResponseItemsCollection $items ) {}

			/**
			 * @return ShipmentDeliveryResponseItemsCollection
			 */
			public function items(): ShipmentDeliveryResponseItemsCollection {
				return $this->items;
			}

			/**
			 * @return ResponseMeta
			 */
			public function meta(): ResponseMeta {
				throw new \LogicException( 'meta() is not exercised by this test.' );
			}

			/**
			 * @return WarningsCollection
			 */
			public function warnings(): WarningsCollection {
				throw new \LogicException( 'warnings() is not exercised by this test.' );
			}
		};
	}

	/**
	 * Skip the PDF merge, which can't read the stub label bytes, and record the files.
	 *
	 * @param array  $labels     Label records built from the response.
	 * @param mixed  $order      Order object.
	 * @param string $barcode    Barcode the merged record is keyed on.
	 * @param string $label_type Parent label type.
	 * @return array
	 */
	public function maybe_merge_labels( $labels, $order, $barcode, $label_type ) {
		$this->label_files = array_merge( $this->label_files, array_column( $labels, 'filepath' ) );

		return array(
			$label_type => array(
				'type'    => $label_type,
				'barcode' => $barcode,
			),
		);
	}
}
