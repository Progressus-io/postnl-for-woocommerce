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
 * @covers \PostNLWooCommerce\Order\Single::is_return_function_available
 * @covers \PostNLWooCommerce\Order\Single::return_function_settings_allow
 * @covers \PostNLWooCommerce\Order\Single::activate_return_function_html
 * @covers \PostNLWooCommerce\Order\Single::postnl_activate_return_function
 */
class ActivateReturnFunctionTest extends UnitTestCase {

	/**
	 * Set up the WordPress function stubs the button and the handler reach.
	 */
	protected function setUp(): void {
		parent::setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\stubs(
			array(
				'sanitize_text_field',
				'wp_unslash',
				'wp_nonce_field' => null,
				'disabled'       => '',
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
	 * @param string      $outbound_version api_version of the outbound record, '' for none.
	 * @param string|null $return_version   api_version of the return record, '' for none, null to omit the record.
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
	 * The settings and route check is stubbed unless $settings_allow is null, in which
	 * case the real method runs against $settings.
	 *
	 * @param bool|null            $settings_allow Stubbed result of return_function_settings_allow(), null for the real method.
	 * @param Service_Factory|null $factory        Factory double, or null to leave it unset.
	 * @param Settings|null        $settings       Settings double, or null to leave it unset.
	 * @return Single|\Mockery\MockInterface
	 */
	private function single( ?bool $settings_allow = true, ?Service_Factory $factory = null, ?Settings $settings = null ) {
		$single = Mockery::mock( Single::class )->makePartial()->shouldAllowMockingProtectedMethods();

		if ( null !== $settings_allow ) {
			$single->allows( 'return_function_settings_allow' )->andReturn( $settings_allow );
		}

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

	/**
	 * Build a factory double that must never reach the return service.
	 *
	 * @return Service_Factory|\Mockery\MockInterface
	 */
	private function unused_factory() {
		$factory = Mockery::mock( Service_Factory::class );
		$factory->shouldNotReceive( 'return_label_service' );

		return $factory;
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

	/** @testdox is_v4_label_record() is false for missing or malformed label data without raising a warning */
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

	/** @testdox is_return_function_available() is false before a label exists, whatever the settings say */
	public function test_not_available_without_label(): void {
		$single = $this->single( null );
		$single->shouldNotReceive( 'return_function_settings_allow' );

		$this->assertFalse( $single->is_return_function_available( $this->order( array() ) ) );
	}

	/** @testdox is_return_function_available() is false for a V4 label, whatever the settings say */
	public function test_not_available_for_v4_label(): void {
		$single = $this->single( null );
		$single->shouldNotReceive( 'return_function_settings_allow' );

		$this->assertFalse( $single->is_return_function_available( $this->order( $this->labels( 'v4' ) ) ) );
	}

	/** @testdox is_return_function_available() follows the settings and route check for a pre-upgrade label */
	public function test_available_for_legacy_label_follows_settings(): void {
		$order = $this->order( $this->labels( '' ) );

		$this->assertTrue( $this->single( true )->is_return_function_available( $order ) );
		$this->assertFalse( $this->single( false )->is_return_function_available( $order ) );
	}

	/** @testdox return_function_settings_allow() is false while the Shipment & Return option reads as none */
	public function test_settings_refuse_when_return_option_is_none(): void {
		$settings = Mockery::mock( Settings::class );
		$settings->expects( 'get_return_shipment_and_labels' )->andReturn( 'none' );

		$this->assertFalse( $this->single( null, null, $settings )->is_return_function_available( $this->order( $this->labels( '' ) ) ) );
	}

	/** @testdox activate_return_function_html() renders the button for an eligible pre-upgrade label */
	public function test_button_rendered_for_legacy_label(): void {
		ob_start();
		$this->single( true )->activate_return_function_html( $this->order( $this->labels( '' ) ) );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'class="button button-activate-return"', $html );
		$this->assertStringContainsString( 'class="postnl-activate-return"', $html );
	}

	/** @testdox activate_return_function_html() renders nothing for a V4 label */
	public function test_button_hidden_for_v4_label(): void {
		ob_start();
		$this->single( true )->activate_return_function_html( $this->order( $this->labels( 'v4' ) ) );

		$this->assertSame( '', ob_get_clean() );
	}

	/** @testdox activate_return_function_html() renders nothing before a label exists */
	public function test_button_hidden_without_label(): void {
		ob_start();
		$this->single( true )->activate_return_function_html( $this->order( array() ) );

		$this->assertSame( '', ob_get_clean() );
	}

	/** @testdox postnl_activate_return_function() refuses a V4 label without calling the return service */
	public function test_handler_refuses_v4_label(): void {
		$this->prepare_request( $this->order( $this->labels( 'v4' ) ) );

		Functions\expect( 'wp_send_json_error' )
			->once()
			->with( array( 'message' => 'The return function cannot be activated for labels created with the new PostNL API.' ) );
		Functions\expect( 'wp_send_json_success' )->never();

		$this->single( true, $this->unused_factory() )->postnl_activate_return_function();
	}

	/** @testdox postnl_activate_return_function() gives the V4 refusal for a V4 label even when the activated flag is set */
	public function test_handler_v4_refusal_wins_over_already_activated(): void {
		$this->prepare_request( $this->order( $this->labels( 'v4' ), 'yes' ) );

		Functions\expect( 'wp_send_json_error' )
			->once()
			->with( array( 'message' => 'The return function cannot be activated for labels created with the new PostNL API.' ) );

		$this->single( true, $this->unused_factory() )->postnl_activate_return_function();
	}

	/** @testdox postnl_activate_return_function() refuses a pre-upgrade label the button would not be shown for */
	public function test_handler_refuses_unavailable_legacy_label(): void {
		$this->prepare_request( $this->order( $this->labels( '' ) ) );

		Functions\expect( 'wp_send_json_error' )
			->once()
			->with( array( 'message' => 'The return function is not available for this order.' ) );
		Functions\expect( 'wp_send_json_success' )->never();

		$this->single( false, $this->unused_factory() )->postnl_activate_return_function();
	}

	/** @testdox postnl_activate_return_function() still activates an eligible pre-upgrade label */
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

		$this->single( true, $factory )->postnl_activate_return_function();
	}
}
