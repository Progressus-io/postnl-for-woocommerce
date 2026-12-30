<?php
/**
 * Unit tests for the "Activate return function" V4 gate.
 *
 * @package PostNLWooCommerce\Tests\Order
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Order;

use Brain\Monkey\Functions;
use Mockery;
use PostNLWooCommerce\Order\Base;
use PostNLWooCommerce\Order\Single;
use PostNLWooCommerce\Rest_API\Contracts\Return_Label_Service_Interface;
use PostNLWooCommerce\Rest_API\Service_Factory;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\UnitTestCase;
use ReflectionProperty;

/**
 * @covers \PostNLWooCommerce\Order\Base::is_v4_label
 * @covers \PostNLWooCommerce\Order\Base::is_v4_label_record
 * @covers \PostNLWooCommerce\Order\Single::activate_return_function_html
 * @covers \PostNLWooCommerce\Order\Single::postnl_activate_return_function
 */
class ActivateReturnFunctionTest extends UnitTestCase {

	/**
	 * Set up the WordPress function stubs the handler reaches.
	 */
	protected function setUp(): void {
		parent::setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\stubs(
			array(
				'sanitize_text_field',
				'wp_unslash',
			)
		);
	}

	/**
	 * Clear the request globals the handler reads.
	 */
	protected function tearDown(): void {
		unset( $_POST['security'], $_REQUEST['order_id'] );
		parent::tearDown();
	}

	/**
	 * Build a label set as stored in _postnl_order_metadata['labels'].
	 *
	 * @param string $outbound_version api_version of the outbound record, '' for none.
	 * @param string $return_version   api_version of the return record, '' for none, null to omit the record.
	 * @return array
	 */
	private function labels( string $outbound_version, ?string $return_version = null ): array {
		$labels = array(
			'label' => array(
				'type'     => 'label',
				'barcode'  => '3SDEVC123456789',
				'filepath' => '/tmp/label.pdf',
			),
		);

		if ( '' !== $outbound_version ) {
			$labels['label']['api_version'] = $outbound_version;
		}

		if ( null !== $return_version ) {
			$labels['return-label'] = array(
				'type'    => 'return-label',
				'barcode' => '3SDEVC987654321',
			);

			if ( '' !== $return_version ) {
				$labels['return-label']['api_version'] = $return_version;
			}
		}

		return $labels;
	}

	/**
	 * Build an order double whose PostNL meta holds the given labels.
	 *
	 * @param array  $labels    Stored label records.
	 * @param string $activated Value of the return-activated meta.
	 * @return \Mockery\MockInterface
	 */
	private function order( array $labels, string $activated = '' ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_meta' )->with( '_postnl_order_metadata' )->andReturn( array( 'labels' => $labels ) );
		$order->allows( 'get_meta' )->with( '_postnl_return_activated' )->andReturn( $activated );

		return $order;
	}

	/**
	 * Build an Order\Single without running its WooCommerce-bound constructor.
	 *
	 * @param Service_Factory|null $factory  Factory double, or null to leave it unset.
	 * @param Settings|null        $settings Settings double, or null to leave it unset.
	 * @return Single
	 */
	private function single( ?Service_Factory $factory = null, ?Settings $settings = null ): Single {
		$single = ( new \ReflectionClass( Single::class ) )->newInstanceWithoutConstructor();

		$values = array(
			'meta_name'                => '_postnl_order_metadata',
			'is_return_activated_meta' => '_postnl_return_activated',
			'service_factory_instance' => $factory,
			'settings'                 => $settings,
		);

		foreach ( $values as $name => $value ) {
			$property = new ReflectionProperty( Base::class, $name );
			$property->setAccessible( true );
			$property->setValue( $single, $value );
		}

		return $single;
	}

	/**
	 * Point the handler at an order and pass the nonce check.
	 *
	 * @param \Mockery\MockInterface $order Order double returned by wc_get_order().
	 */
	private function prepare_request( $order ): void {
		$_POST['security']    = 'nonce';
		$_REQUEST['order_id'] = '123';

		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'wc_get_order' )->justReturn( $order );
	}

	/** @testdox is_v4_label_record() is true when the outbound label carries the V4 tag */
	public function test_v4_outbound_label_is_v4(): void {
		$this->assertTrue( Base::is_v4_label_record( $this->labels( 'v4' ) ) );
	}

	/** @testdox is_v4_label_record() is false for a label created before the V4 upgrade */
	public function test_legacy_outbound_label_is_not_v4(): void {
		$this->assertFalse( Base::is_v4_label_record( $this->labels( '' ) ) );
		$this->assertFalse( Base::is_v4_label_record( $this->labels( '', '' ) ) );
	}

	/** @testdox is_v4_label_record() ignores a V4 return label next to a pre-upgrade outbound label */
	public function test_v4_return_label_does_not_make_legacy_shipment_v4(): void {
		$this->assertFalse( Base::is_v4_label_record( $this->labels( '', 'v4' ) ) );
	}

	/** @testdox is_v4_label_record() is false for missing or malformed label data */
	public function test_malformed_labels_are_not_v4(): void {
		$this->assertFalse( Base::is_v4_label_record( null ) );
		$this->assertFalse( Base::is_v4_label_record( '' ) );
		$this->assertFalse( Base::is_v4_label_record( array() ) );
		$this->assertFalse( Base::is_v4_label_record( array( 'label' => 'v4' ) ) );
		$this->assertFalse( Base::is_v4_label_record( array( 'return-label' => array( 'api_version' => 'v4' ) ) ) );
	}

	/** @testdox is_v4_label() reads the label records from the order's PostNL meta */
	public function test_is_v4_label_reads_order_meta(): void {
		$single = $this->single();

		$this->assertTrue( $single->is_v4_label( $this->order( $this->labels( 'v4' ) ) ) );
		$this->assertFalse( $single->is_v4_label( $this->order( $this->labels( '' ) ) ) );
	}

	/** @testdox is_v4_label() is false for an order without PostNL meta */
	public function test_is_v4_label_without_meta(): void {
		$order = Mockery::mock( 'WC_Order' );
		$order->allows( 'get_meta' )->andReturn( '' );

		$this->assertFalse( $this->single()->is_v4_label( $order ) );
	}

	/** @testdox activate_return_function_html() renders nothing for a V4 label and skips the settings checks */
	public function test_button_hidden_for_v4_label(): void {
		$settings = Mockery::mock( Settings::class );
		$settings->shouldNotReceive( 'get_return_shipment_and_labels' );

		ob_start();
		$this->single( null, $settings )->activate_return_function_html( $this->order( $this->labels( 'v4' ) ) );

		$this->assertSame( '', ob_get_clean() );
	}

	/** @testdox activate_return_function_html() keeps the existing checks for a pre-upgrade label */
	public function test_button_checks_still_run_for_legacy_label(): void {
		$settings = Mockery::mock( Settings::class );
		$settings->expects( 'get_return_shipment_and_labels' )->andReturn( 'none' );

		ob_start();
		$this->single( null, $settings )->activate_return_function_html( $this->order( $this->labels( '' ) ) );

		$this->assertSame( '', ob_get_clean() );
	}

	/** @testdox postnl_activate_return_function() refuses a V4 label without calling the return service */
	public function test_handler_refuses_v4_label(): void {
		$factory = Mockery::mock( Service_Factory::class );
		$factory->shouldNotReceive( 'return_label_service' );

		$this->prepare_request( $this->order( $this->labels( 'v4' ) ) );

		Functions\expect( 'wp_send_json_error' )
			->once()
			->with( array( 'message' => 'The return function cannot be activated for labels created with the new PostNL API.' ) );
		Functions\expect( 'wp_send_json_success' )->never();

		$this->single( $factory )->postnl_activate_return_function();
	}

	/** @testdox postnl_activate_return_function() still activates a pre-upgrade label */
	public function test_handler_activates_legacy_label(): void {
		$service = Mockery::mock( Return_Label_Service_Interface::class );
		$service->expects( 'activate' )->with( 123 )->andReturn( array( 'successFulBarcodes' => array( '3SDEVC123456789' ) ) );

		$factory = Mockery::mock( Service_Factory::class );
		$factory->allows( 'return_label_service' )->andReturn( $service );

		$order = $this->order( $this->labels( '' ) );
		$order->expects( 'update_meta_data' )->with( '_postnl_return_activated', 'yes' );
		$order->expects( 'save_meta_data' );

		$this->prepare_request( $order );

		Functions\expect( 'wp_send_json_success' )->once();
		Functions\expect( 'wp_send_json_error' )->never();

		$this->single( $factory )->postnl_activate_return_function();
	}
}
