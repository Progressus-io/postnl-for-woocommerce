<?php
/**
 * Unit tests for Rest_API\V4\Label\Service.
 *
 * @package PostNLWooCommerce\Tests\Rest_API\V4\Label
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Rest_API\V4\Label;

use Brain\Monkey\Functions;
use GuzzleHttp\Psr7\Response;
use Postnl\Sdk\Client\ClientBuilder;
use Postnl\Sdk\Client\ResponseMeta;
use Postnl\Sdk\Enums\Payload\LabelOutputType;
use Postnl\Sdk\RequestData\V4\ShipmentDelivery\ShipmentDeliveryRequest;
use Postnl\Sdk\ResponseData\V4\Label;
use Postnl\Sdk\ResponseData\V4\LabelsCollection;
use Postnl\Sdk\ResponseData\V4\WarningsCollection;
use Postnl\Sdk\Service\ShipmentDelivery\Response\ShipmentDeliveryResponseInterface;
use Postnl\Sdk\Service\ShipmentDelivery\Response\ShipmentDeliveryResponseItem;
use Postnl\Sdk\Service\ShipmentDelivery\Response\ShipmentDeliveryResponseItemsCollection;
use PostNLWooCommerce\Rest_API\Legacy\Shipping;
use PostNLWooCommerce\Rest_API\SDK\Client_Factory;
use PostNLWooCommerce\Rest_API\V4\Label\Request_Builder;
use PostNLWooCommerce\Rest_API\V4\Label\Service;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\Support\Client_Factory_Settings;
use PostNLWooCommerce\Tests\Support\Failing_Http_Client;
use PostNLWooCommerce\Tests\Support\Spy_Label_Client_Factory;
use PostNLWooCommerce\Tests\UnitTestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;

/**
 * @covers \PostNLWooCommerce\Rest_API\V4\Label\Service
 */
class ServiceTest extends UnitTestCase {

	/**
	 * API key the Service is constructed with in these tests.
	 */
	private const V4_KEY = 'v4-label-secret';

	protected function setUp(): void {
		parent::setUp();
		$this->seed_settings_singleton();

		// Exception_Converter and the missed-evening order note translate and escape
		// their messages; surface them verbatim in failures.
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
	}

	protected function tearDown(): void {
		$this->clear_uploads_dir();
		$this->reset_settings_singleton();
		parent::tearDown();
	}

	/**
	 * Remove every label file a test wrote, so a filename reused by the next test
	 * is written afresh rather than short-circuited by write_label_file()'s
	 * "already on disk" guard.
	 *
	 * @return void
	 */
	private function clear_uploads_dir(): void {
		foreach ( glob( POSTNL_UPLOADS_DIR . '*' ) ?: array() as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
	}

	/**
	 * Replace the Settings singleton Order\Base hands the service with a double
	 * overriding exactly the getters it reads.
	 *
	 * The service extends Order\Base, which resolves its settings through
	 * Settings::get_instance() rather than a constructor parameter, so the double
	 * has to go in through the singleton. Every unstubbed parent method is left
	 * alone on purpose: reaching one fatals rather than quietly returning stub data.
	 *
	 * @return void
	 */
	private function seed_settings_singleton(): void {
		$double = new class() extends Settings {
			// phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- Skips the real constructor, which needs WooCommerce.
			public function __construct() {}

			/**
			 * Return label setting the return-barcode checks read.
			 *
			 * @var string
			 */
			public $return_type = 'none';

			public function is_sandbox() {
				return true;
			}

			/**
			 * Return label setting the return-barcode checks read.
			 *
			 * @return string
			 */
			public function get_return_shipment_and_labels() {
				return $this->return_type;
			}
		};

		$property = new \ReflectionProperty( Settings::class, 'instance' );
		$property->setAccessible( true );
		$property->setValue( null, $double );
	}

	/**
	 * Clear the seeded singleton so it cannot leak into another test file.
	 *
	 * @return void
	 */
	private function reset_settings_singleton(): void {
		$property = new \ReflectionProperty( Settings::class, 'instance' );
		$property->setAccessible( true );
		$property->setValue( null, null );
	}

	/**
	 * A representative happy-path domestic parcel field set, matching the shape
	 * Service::extract_fields() produces and Request_Builder consumes.
	 *
	 * @return array
	 */
	private function domestic_fields(): array {
		return array(
			'sender'        => array(
				'company'          => 'My Shop',
				'street'           => 'Siriusdreef',
				'house_number'     => '42',
				'house_number_ext' => '',
				'postcode'         => '2132WT',
				'city'             => 'Hoofddorp',
				'country'          => 'NL',
			),
			'receiver'      => array(
				'company'          => '',
				'first_name'       => 'Jan',
				'last_name'        => 'Jansen',
				'street'           => 'Kalverstraat',
				'house_number'     => '9',
				'house_number_ext' => 'A',
				'postcode'         => '1234 AB',
				'city'             => 'Amsterdam',
				'country'          => 'NL',
				'email'            => 'buyer@example.com',
				'phone'            => '0612345678',
			),
			'shipment_type' => 'parcel',
			'weight_gr'     => 2000,
			'reference'     => 'ORDER-1001',
			'barcode'       => '3SDEVC1234567',
			'label'         => array(
				'output_type' => 'pdf',
				'resolution'  => 200,
			),
		);
	}

	// ── Client construction ──────────────────────────────────────────────────

	/**
	 * @testdox The SDK client authenticates with the injected key, not one re-read from settings
	 *
	 * The key is resolved and validated by Service_Factory before it decides V4 may
	 * run at all. Re-deriving it inside the service duplicated that decision behind
	 * a fallback that sent an empty key, so this pins the key travelling in through
	 * the constructor and reaching the wire.
	 */
	public function test_client_authenticates_with_the_injected_key(): void {
		$http    = new Failing_Http_Client();
		$factory = new Spy_Label_Client_Factory( new Client_Factory_Settings(), $http );
		$service = new Testable_Label_Service( $factory, self::V4_KEY, new NullLogger() );

		try {
			$service->expose_confirm_label( Request_Builder::build( $this->domestic_fields() ), $this->domestic_fields() );
		} catch ( \Exception $error ) {
			unset( $error );
		}

		$this->assertNotNull( $http->last_request, 'The request must reach the transport.' );
		$this->assertSame( self::V4_KEY, $http->last_request->getHeaderLine( 'apiKey' ) );
	}

	// ── Error handling ───────────────────────────────────────────────────────

	/**
	 * @testdox An SDK failure surfaces as the converted, merchant-facing error
	 */
	public function test_sdk_failure_surfaces_as_the_converted_error(): void {
		$factory = new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() );
		$service = new Testable_Label_Service( $factory, self::V4_KEY, new NullLogger() );

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Invalid PostNL API credentials. (traceId: trace-abc)' );
		$this->expectExceptionCode( 401 );

		$service->expose_confirm_label( Request_Builder::build( $this->domestic_fields() ), $this->domestic_fields() );
	}

	// ── Logging ──────────────────────────────────────────────────────────────

	/**
	 * @testdox A failed label call is logged at error level with the original SDK cause
	 *
	 * Exception_Converter deliberately replaces the SDK message with a merchant-safe
	 * one and keeps the original only as the previous exception, which nothing else
	 * reads. Legacy label generation logs every request and response through
	 * Rest_API\Base::send_request(); without this line the V4 path would be the only
	 * label flow whose first production failure leaves no trail at all.
	 */
	public function test_failed_label_call_is_logged_with_the_original_cause(): void {
		$logger  = new Spy_Logger();
		$factory = new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() );
		$service = new Testable_Label_Service( $factory, self::V4_KEY, $logger );

		$cause = null;

		try {
			$service->expose_confirm_label( Request_Builder::build( $this->domestic_fields() ), $this->domestic_fields() );
			$this->fail( 'The converted SDK error must propagate.' );
		} catch ( \Exception $error ) {
			$cause = $error->getPrevious();
		}

		$this->assertNotNull( $cause, 'Exception_Converter must preserve the SDK exception as the cause.' );
		$this->assertNotSame( '', $cause->getMessage(), 'A blank cause message would make the assertion below vacuous.' );

		$errors = $this->error_records( $logger );

		$this->assertCount( 1, $errors, 'The failure must be logged exactly once, at error level.' );
		$this->assertStringContainsString(
			$cause->getMessage(),
			$errors[0]['message'],
			'The safe message alone is not actionable; the original SDK message has to reach the log.'
		);
		$this->assertStringContainsString( get_class( $cause ), $errors[0]['message'], 'The cause class identifies where the failure came from.' );
	}

	/**
	 * @testdox The failure log names the order and the destination area, and no more
	 *
	 * The order reference is what makes the line traceable back to a shipment; the
	 * country plus postcode area is what lets support reproduce the lookup. Legacy
	 * send_request() dumps the whole body — name, street, city, email, phone — into
	 * the same WooCommerce log, and this line is written whether or not anyone is
	 * debugging, so none of that may travel with it.
	 */
	public function test_failure_log_is_trimmed_to_order_and_destination_area(): void {
		$logger  = new Spy_Logger();
		$factory = new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() );
		$service = new Testable_Label_Service( $factory, self::V4_KEY, $logger );

		try {
			$service->expose_confirm_label( Request_Builder::build( $this->domestic_fields() ), $this->domestic_fields() );
		} catch ( \Exception $error ) {
			unset( $error );
		}

		$errors = $this->error_records( $logger );
		$this->assertCount( 1, $errors );
		$message = $errors[0]['message'];

		$this->assertStringContainsString( 'ORDER-1001', $message, 'The order reference is what makes the entry traceable.' );
		$this->assertStringContainsString( 'NL 1234', $message, 'Country and postcode area let support reproduce the call.' );

		foreach ( array( 'Jan', 'Jansen', 'Kalverstraat', 'Amsterdam', 'buyer@example.com', '0612345678' ) as $personal ) {
			$this->assertStringNotContainsString( $personal, $message, "Recipient detail '{$personal}' must not reach the log." );
		}

		$this->assertStringNotContainsString( '1234AB', $message, 'Only the postcode area may be logged, not the full postcode.' );
		$this->assertStringNotContainsString( self::V4_KEY, $message, 'The API key must never reach the log.' );
	}

	/**
	 * Error-level records from a spy logger, re-indexed.
	 *
	 * @param Spy_Logger $logger Spy logger to read.
	 * @return array<int, array<string, mixed>>
	 */
	// ── Insured amount ───────────────────────────────────────────────────────

	/**
	 * @testdox The insured amount sent to PostNL is the order item subtotal
	 *
	 * This is the only number in the flow that becomes the declared value of the
	 * shipment, and the wiring from shipment['subtotal'] through resolve_services()
	 * was previously asserted nowhere -- replacing it with 0, or with any other key
	 * on the shipment array, kept the whole suite green. The legacy Amounts block
	 * uses WC_Order::get_subtotal() (Legacy/Shipping/Client.php), so anything that
	 * adds tax or shipping here is a silent divergence from V1 that only shows up
	 * when a merchant claims on a lost parcel.
	 *
	 * The fixture keeps subtotal, weight and zero as three distinct numbers so
	 * reading the wrong key cannot coincidentally pass.
	 */
	public function test_insured_amount_is_the_order_item_subtotal(): void {
		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$item_info = new Fake_Shipping_Item_Info(
			array(
				'subtotal'     => 42.00,
				'total_weight' => 1500,
				'order_number' => 'ORDER-1001',
				'printer_type' => 'GraphicFile|PDF',
				'currency'     => 'EUR',
			)
		);

		$fields = $this->extract_fields(
			$service,
			$item_info,
			array(
				'shipmentType' => 'parcel',
				'services'     => array(
					'deliveryConfirmation' => 'signature',
					'insuredValue'         => '<order_total>',
				),
			),
			array( 'main_barcode' => '3SDEVC1234567' )
		);

		$this->assertSame(
			42.00,
			$fields['services']['insuredValue'],
			'The insured amount must be the item subtotal, resolved from the mapper placeholder.'
		);
		$this->assertSame(
			'signature',
			$fields['services']['deliveryConfirmation'],
			'Other service flags must pass through the placeholder substitution unchanged.'
		);
	}

	/**
	 * @testdox A parcel with no mapped services sends no service flags at all
	 */
	public function test_parcel_without_mapped_services_sends_none(): void {
		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$fields = $this->extract_fields(
			$service,
			new Fake_Shipping_Item_Info( array( 'subtotal' => 42.00 ) ),
			array( 'shipmentType' => 'parcel', 'services' => array() ),
			array()
		);

		$this->assertSame( array(), $fields['services'] );
	}

	/**
	 * @testdox extract_fields() attaches an evening or morning delivery window and omits it for every other selection.
	 * @dataProvider delivery_window_provider
	 *
	 * Covers resolve_delivery_window()'s branches (frontend 'Evening' and '08:00-12:00'
	 * morning) and the extract_fields() line that injects the window for both.
	 *
	 * @param string      $frontend_type Frontend delivery_day type.
	 * @param string      $backend_type  Backend delivery_type.
	 * @param string|null $expected      Expected services['deliveryWindow'], or null when omitted.
	 */
	public function test_extract_fields_attaches_the_delivery_window( string $frontend_type, string $backend_type, ?string $expected ): void {
		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$item_info = new Fake_Shipping_Item_Info(
			array( 'subtotal' => 42.00 ),
			array(),
			'' === $backend_type ? array() : array( 'delivery_type' => $backend_type )
		);
		$item_info->delivery_day = array( 'type' => $frontend_type );

		$fields = $this->extract_fields(
			$service,
			$item_info,
			array( 'shipmentType' => 'parcel', 'services' => array() ),
			array()
		);

		if ( null === $expected ) {
			$this->assertArrayNotHasKey( 'deliveryWindow', $fields['services'], 'A standard selection must attach no delivery window.' );
		} else {
			$this->assertSame( $expected, $fields['services']['deliveryWindow'], 'An evening or morning selection must attach its delivery window.' );
		}
	}

	/**
	 * Delivery-day selections mapped to the expected injected window.
	 *
	 * @return array
	 */
	public static function delivery_window_provider(): array {
		return array(
			'evening from the frontend type'  => array( 'Evening', '', 'evening' ),
			'morning from the frontend type'  => array( '08:00-12:00', 'Standard', 'morning' ),
			'standard daytime gets no window' => array( 'Daytime', 'Standard', null ),
			'no delivery-day selection'       => array( '', '', null ),
		);
	}

	/**
	 * @testdox extract_fields() resolves the morning guarantee from the slot's end: $window_end gives $expected.
	 * @dataProvider morning_window_end_provider
	 *
	 * The item-info parser appends ":00" to the stored end, so a V4 checkout slot ending
	 * "10:00:00" arrives as "10:00:00:00" and a released-checkout slot "12:00" as "12:00:00".
	 *
	 * @param string $window_end Parsed delivery_day 'to' value.
	 * @param string $expected   Expected services['guaranteedBefore'].
	 */
	public function test_extract_fields_resolves_the_morning_guarantee_from_the_window_end( string $window_end, string $expected ): void {
		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$item_info               = new Fake_Shipping_Item_Info( array( 'subtotal' => 42.00 ), array(), array( 'delivery_type' => 'Standard' ) );
		$item_info->delivery_day = array(
			'type' => '08:00-12:00',
			'to'   => $window_end,
		);

		$fields = $this->extract_fields(
			$service,
			$item_info,
			array( 'shipmentType' => 'parcel', 'services' => array() ),
			array()
		);

		$this->assertSame( 'morning', $fields['services']['deliveryWindow'] );
		$this->assertSame( $expected, $fields['services']['guaranteedBefore'] );
	}

	/**
	 * Parsed morning slot ends and the guarantee each resolves to.
	 *
	 * @return array
	 */
	public static function morning_window_end_provider(): array {
		return array(
			'V4 checkout slot ending 10:00'       => array( '10:00:00:00', '10:00' ),
			'released checkout slot ending 12:00' => array( '12:00:00', '12:00' ),
			'a slot ending before 10:00'          => array( '09:00:00', '10:00' ),
			'no end recorded'                     => array( '', '10:00' ),
			'an unreadable end'                   => array( 'noon', '10:00' ),
		);
	}

	/**
	 * @testdox extract_fields() adds no morning guarantee to an evening window.
	 */
	public function test_extract_fields_adds_no_guarantee_to_an_evening_window(): void {
		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$item_info               = new Fake_Shipping_Item_Info( array( 'subtotal' => 42.00 ), array(), array() );
		$item_info->delivery_day = array(
			'type' => 'Evening',
			'to'   => '22:00:00',
		);

		$fields = $this->extract_fields(
			$service,
			$item_info,
			array( 'shipmentType' => 'parcel', 'services' => array() ),
			array()
		);

		$this->assertArrayNotHasKey( 'guaranteedBefore', $fields['services'] );
	}

	// ── Handover date ────────────────────────────────────────────────────────

	/**
	 * @testdox extract_fields() sends the handover date as the day before the chosen delivery date.
	 *
	 * V4 labelconfirm carries no delivery-date field, so a delivery-day label anchors
	 * on handoverDate; PostNL delivers the day after handover, so a delivery date of
	 * 14-07 hands over on 13-07. Without this the endpoint defaults to today and
	 * misdates the parcel.
	 */
	public function test_extract_fields_sends_the_handover_date(): void {
		Functions\when( 'current_datetime' )->justReturn(
			new \DateTimeImmutable( '2026-07-10 09:00:00', new \DateTimeZone( 'Europe/Amsterdam' ) )
		);

		$fields = $this->extract_fields_for_delivery_date( '14-07-2026', 'Evening' );

		$this->assertInstanceOf( \DateTimeImmutable::class, $fields['handover_date'] );
		$this->assertSame( '2026-07-13', $fields['handover_date']->format( 'Y-m-d' ), 'Handover is the day before the chosen delivery date.' );
	}

	/**
	 * @testdox extract_fields() clamps a handover date that would fall in the past to today.
	 *
	 * A standard delivery-day label generated after the chosen date must not send a
	 * past handover date, which labelconfirm rejects; it clamps to the day the label
	 * is generated instead.
	 */
	public function test_extract_fields_clamps_a_past_handover_to_today(): void {
		Functions\when( 'current_datetime' )->justReturn(
			new \DateTimeImmutable( '2026-07-20 09:00:00', new \DateTimeZone( 'Europe/Amsterdam' ) )
		);

		$fields = $this->extract_fields_for_delivery_date( '14-07-2026', 'Daytime' );

		$this->assertSame( '2026-07-20', $fields['handover_date']->format( 'Y-m-d' ), 'A past handover date clamps to today.' );
	}

	/**
	 * @testdox extract_fields() ships a missed evening as a standard label instead of blocking it.
	 * @dataProvider missed_evening_provider
	 *
	 * The delivery date is read-only in the admin, so an exception here left the
	 * merchant with an order that could never get a label. PostNL delivers the evening
	 * after handover, so a label made on the delivery day is already too late.
	 *
	 * @param string $today Date the label is generated on.
	 */
	public function test_extract_fields_ships_a_missed_evening_as_standard( string $today ): void {
		Functions\when( 'current_datetime' )->justReturn(
			new \DateTimeImmutable( $today . ' 09:00:00', new \DateTimeZone( 'Europe/Amsterdam' ) )
		);

		$fields = $this->extract_fields_for_delivery_date( '14-07-2026', 'Evening' );

		$this->assertArrayNotHasKey( 'deliveryWindow', $fields['services'], 'A missed evening must not be booked for a later evening.' );
		$this->assertSame( $today, $fields['handover_date']->format( 'Y-m-d' ), 'A missed evening hands over today, like any late delivery-day label.' );
	}

	/**
	 * Label dates on or after the chosen evening of 14-07-2026.
	 *
	 * @return array
	 */
	public static function missed_evening_provider(): array {
		return array(
			'on the delivery day'    => array( '2026-07-14' ),
			'after the delivery day' => array( '2026-07-20' ),
		);
	}

	/**
	 * @testdox extract_fields() keeps the evening window for a label made the day before delivery.
	 */
	public function test_extract_fields_keeps_the_evening_window_the_day_before(): void {
		Functions\when( 'current_datetime' )->justReturn(
			new \DateTimeImmutable( '2026-07-13 23:30:00', new \DateTimeZone( 'Europe/Amsterdam' ) )
		);

		$fields = $this->extract_fields_for_delivery_date( '14-07-2026', 'Evening' );

		$this->assertSame( 'evening', $fields['services']['deliveryWindow'] );
		$this->assertSame( '2026-07-13', $fields['handover_date']->format( 'Y-m-d' ) );
	}

	/**
	 * @testdox extract_fields() sends no handover date for an order without a delivery day.
	 *
	 * The item-info parser turns an empty delivery date into 01-01-1970; read as a real
	 * selection it clamps to today and every label would carry a handover date.
	 */
	public function test_extract_fields_sends_no_handover_date_without_a_delivery_day(): void {
		Functions\when( 'current_datetime' )->justReturn(
			new \DateTimeImmutable( '2026-07-10 09:00:00', new \DateTimeZone( 'Europe/Amsterdam' ) )
		);

		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$item_info               = new Fake_Shipping_Item_Info( array( 'subtotal' => 42.00 ) );
		$item_info->delivery_day = array( 'date' => '01-01-1970' );

		$fields = $this->extract_fields(
			$service,
			$item_info,
			array( 'shipmentType' => 'parcel', 'services' => array() ),
			array()
		);

		$this->assertNull( $fields['handover_date'] );
	}

	/**
	 * @testdox A missed evening or morning is recorded on the order with the slot and the date the customer chose.
	 * @dataProvider missed_window_note_provider
	 *
	 * @param string $frontend_type Frontend delivery-day type.
	 * @param string $slot          Slot name the note must carry.
	 */
	public function test_a_missed_window_is_noted_on_the_order( string $frontend_type, string $slot ): void {
		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$item_info               = new Delivery_Window_Item_Info( array( 'subtotal' => 42.00 ) );
		$item_info->delivery_day = array(
			'date' => '14-07-2026',
			'type' => $frontend_type,
		);

		$order = new class() {
			public array $notes = array();

			public function add_order_note( $note ) {
				$this->notes[] = $note;
			}
		};

		$method = new \ReflectionMethod( Service::class, 'note_window_passed' );
		$method->setAccessible( true );
		$method->invoke( $service, $order, $item_info );

		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( $slot . ' delivery chosen for 14-07-2026', $order->notes[0] );
		$this->assertStringContainsString( 'standard PostNL label', $order->notes[0] );
	}

	/**
	 * Frontend delivery-day types and the slot name their missed-slot note carries.
	 *
	 * @return array
	 */
	public static function missed_window_note_provider(): array {
		return array(
			'evening' => array( 'Evening', 'evening' ),
			'morning' => array( '08:00-12:00', 'morning' ),
		);
	}

	// ── Pickup point ─────────────────────────────────────────────────────────

	/**
	 * @testdox gather_signals() extracts the location code from every form the pickup selection is stored in.
	 * @dataProvider pickup_selection_provider
	 *
	 * @param string $selection Stored dropoff_points value.
	 * @param string $expected  Expected location code.
	 */
	public function test_gather_signals_resolves_the_pickup_location_code( string $selection, string $expected ): void {
		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$signals = $this->gather_signals(
			$service,
			new Pickup_Item_Info( array( 'subtotal' => 42.00 ) ),
			array( 'saved_data' => array( 'frontend' => array( 'dropoff_points' => $selection ) ) )
		);

		$this->assertSame( $expected, $signals['pickup_id'] );
		$this->assertSame(
			'' !== $expected,
			\PostNLWooCommerce\Rest_API\V4\Label\Eligibility::is_eligible( $signals ),
			'A pickup order is V4-eligible only when a location code was resolved.'
		);
	}

	/**
	 * Stored pickup selections mapped to the location code they carry.
	 *
	 * @return array
	 */
	public static function pickup_selection_provider(): array {
		return array(
			'legacy checkout, blocks'  => array( 'PNPNL-01-176227', '176227' ),
			'legacy checkout, classic' => array( 'pnpnl-01-176227', '176227' ),
			'V4 checkout, blocks'      => array( '-176227', '176227' ),
			'V4 checkout, classic'     => array( '176227', '176227' ),
			'no trailing code'         => array( 'pnpnl-01-', '' ),
		);
	}

	/**
	 * @testdox extract_fields() carries the pickup location code to the request builder.
	 */
	public function test_extract_fields_carries_the_pickup_location_code(): void {
		Functions\when( 'current_datetime' )->justReturn(
			new \DateTimeImmutable( '2026-07-10 09:00:00', new \DateTimeZone( 'Europe/Amsterdam' ) )
		);

		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$fields = $this->extract_fields(
			$service,
			new Pickup_Item_Info( array( 'subtotal' => 42.00 ) ),
			array( 'shipmentType' => 'parcel', 'services' => array() ),
			array( 'saved_data' => array( 'frontend' => array( 'dropoff_points' => 'PNPNL-01-176227' ) ) )
		);

		$this->assertSame( '176227', $fields['pickup_id'] );
		$this->assertNull( $fields['handover_date'], 'A pickup order without a pickup date has no handover date.' );
	}

	/**
	 * @testdox extract_fields() sends the day before the pickup date as the handover date, clamped to today.
	 * @dataProvider pickup_handover_provider
	 *
	 * @param string $today    Date the label is generated on.
	 * @param string $expected Expected handover date.
	 */
	public function test_extract_fields_sends_the_pickup_handover_date( string $today, string $expected ): void {
		Functions\when( 'current_datetime' )->justReturn(
			new \DateTimeImmutable( $today . ' 09:00:00', new \DateTimeZone( 'Europe/Amsterdam' ) )
		);

		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$item_info                = new Pickup_Item_Info( array( 'subtotal' => 42.00 ) );
		$item_info->pickup_points = array( 'date' => '14-07-2026' );

		$fields = $this->extract_fields(
			$service,
			$item_info,
			array( 'shipmentType' => 'parcel', 'services' => array() ),
			array( 'saved_data' => array( 'frontend' => array( 'dropoff_points' => 'PNPNL-01-176227' ) ) )
		);

		$this->assertSame( $expected, $fields['handover_date']->format( 'Y-m-d' ) );
	}

	/**
	 * Label dates against a pickup date of 14-07-2026 and the handover date they send.
	 *
	 * @return array
	 */
	public static function pickup_handover_provider(): array {
		return array(
			'before the pickup date' => array( '2026-07-10', '2026-07-13' ),
			'after the pickup date'  => array( '2026-07-20', '2026-07-20' ),
		);
	}

	/**
	 * @testdox A morning delivery-day order is V4-eligible through the signal path only when the receiver can be contacted.
	 * @dataProvider morning_contact_provider
	 *
	 * Morning is PostNL's "Guaranteed before 10", which labelconfirm refuses with
	 * "Email or phone number of Receiver is required" when both are missing.
	 *
	 * @param array $shipment Parsed shipment data.
	 * @param bool  $eligible Whether the order may route to V4.
	 */
	public function test_a_morning_order_needs_a_receiver_contact( array $shipment, bool $eligible ): void {
		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$item_info               = new Delivery_Window_Item_Info( $shipment );
		$item_info->delivery_day = array( 'type' => '08:00-12:00' );

		$signals = $this->gather_signals( $service, $item_info, array() );

		$this->assertSame( 'morning', $signals['delivery_window'], 'A morning selection must surface as the morning window signal.' );
		$this->assertSame( $eligible, \PostNLWooCommerce\Rest_API\V4\Label\Eligibility::is_eligible( $signals ) );
	}

	/**
	 * Receiver contact details and whether a morning order may route to V4.
	 *
	 * @return array
	 */
	public static function morning_contact_provider(): array {
		return array(
			'email only'       => array( array( 'email' => 'buyer@example.com' ), true ),
			'phone only'       => array( array( 'phone' => '0612345678' ), true ),
			'neither'          => array( array( 'subtotal' => 42.00 ), false ),
			'blank email only' => array( array( 'email' => ' ' ), false ),
		);
	}

	/**
	 * @testdox extract_fields() ships a morning slot missed on the delivery day as a standard label.
	 */
	public function test_extract_fields_ships_a_missed_morning_as_standard(): void {
		Functions\when( 'current_datetime' )->justReturn(
			new \DateTimeImmutable( '2026-07-14 09:00:00', new \DateTimeZone( 'Europe/Amsterdam' ) )
		);

		$fields = $this->extract_fields_for_delivery_date( '14-07-2026', '08:00-12:00' );

		$this->assertArrayNotHasKey( 'deliveryWindow', $fields['services'] );
		$this->assertSame( '2026-07-14', $fields['handover_date']->format( 'Y-m-d' ) );
	}

	/**
	 * Run extract_fields() for a delivery-day order with the given date and frontend type.
	 *
	 * @param string $date          Delivery date in the d-m-Y form the parser stores.
	 * @param string $frontend_type Frontend delivery-day type, e.g. 'Evening' or 'Daytime'.
	 * @return array
	 */
	private function extract_fields_for_delivery_date( string $date, string $frontend_type ): array {
		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$item_info               = new Delivery_Window_Item_Info( array( 'subtotal' => 42.00 ) );
		$item_info->delivery_day = array(
			'date' => $date,
			'type' => $frontend_type,
		);

		return $this->extract_fields(
			$service,
			$item_info,
			array( 'shipmentType' => 'parcel', 'services' => array() ),
			array()
		);
	}

	/**
	 * Call Service::gather_signals(), which is private, via reflection.
	 *
	 * @param Service            $service   Service under test.
	 * @param Shipping\Item_Info $item_info Parsed legacy item info.
	 * @param array              $post_data Label post data.
	 * @return array
	 */
	private function gather_signals( Service $service, Shipping\Item_Info $item_info, array $post_data ): array {
		$method = new \ReflectionMethod( Service::class, 'gather_signals' );
		$method->setAccessible( true );

		return $method->invoke( $service, $item_info, $post_data );
	}

	/**
	 * @testdox The collo count reaches the builder even when no barcodes are supplied
	 *
	 * The harvest path calls create() with neither barcodes[] nor main_barcode, so
	 * num_labels is the only thing left that tells Request_Builder how many items to
	 * emit. The fixture uses a count other than the schema default of 1 so the
	 * assertion cannot pass on the fallback.
	 */
	public function test_extract_fields_carries_the_collo_count(): void {
		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$fields = $this->extract_fields(
			$service,
			new Fake_Shipping_Item_Info( array(), array(), array( 'num_labels' => 3 ) ),
			array( 'shipmentType' => 'parcel', 'services' => array() ),
			array()
		);

		$this->assertSame( 3, $fields['num_labels'] );
		$this->assertSame( array(), $fields['barcodes'], 'The harvest path supplies no pre-issued barcodes.' );
		$this->assertSame( '', $fields['barcode'] );
	}

	/**
	 * @testdox Pre-issued barcodes beyond the parsed collo count are dropped
	 *
	 * The num_labels sanitizer clamps the merchant's entry to at most 10, and the V1
	 * request loop iterates that clamped value, but Order\Base::maybe_create_multi_barcodes()
	 * pre-issues barcodes straight off the raw backend value -- the meta-box number
	 * field has a min and no max. Without the slice a merchant who types 15 would ship
	 * 10 colli on V1 and 15 on V4, off an eligibility signal that only ever saw 10.
	 * The fixture supplies more barcodes than the ceiling so the count cannot match
	 * by accident.
	 */
	public function test_extract_fields_clamps_pre_issued_barcodes_to_the_collo_count(): void {
		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$prefetched = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			$prefetched[] = sprintf( '3SDEVC%02d', $i );
		}

		$fields = $this->extract_fields(
			$service,
			new Fake_Shipping_Item_Info( array(), array(), array( 'num_labels' => 10 ) ),
			array( 'shipmentType' => 'parcel', 'services' => array() ),
			array( 'barcodes' => $prefetched )
		);

		$this->assertCount( 10, $fields['barcodes'], 'The wire collo count must stop at the sanitizer ceiling legacy applies.' );
		$this->assertSame( array_slice( $prefetched, 0, 10 ), $fields['barcodes'], 'The surviving barcodes are the first ten, in order.' );

		$below_ceiling = $this->extract_fields(
			$service,
			new Fake_Shipping_Item_Info( array(), array(), array( 'num_labels' => 3 ) ),
			array( 'shipmentType' => 'parcel', 'services' => array() ),
			array( 'barcodes' => $prefetched )
		);

		$this->assertSame(
			array_slice( $prefetched, 0, 3 ),
			$below_ceiling['barcodes'],
			'The cut follows the parsed collo count, not the sanitizer ceiling.'
		);
	}

	// ── Storing the labelconfirm response ────────────────────────────────────

	/**
	 * @testdox The merged label is keyed on the response barcode when none was pre-issued
	 *
	 * On the harvest path save_meta_value() calls create() with neither barcodes[]
	 * nor main_barcode, so the fallback list is a single empty string. Keying the
	 * merge on it stamps an empty barcode onto the record maybe_merge_labels()
	 * rebuilds -- which is every path except exactly one label in A6 -- and
	 * harvest_barcodes_or_fail() then deletes the labels just written and aborts
	 * the whole save. The merge key has to come from the barcode the response
	 * issued instead.
	 */
	public function test_merge_is_keyed_on_the_response_barcode_when_none_was_preissued(): void {
		$service = $this->merge_spy_service();

		$this->store_labels(
			$service,
			$this->label_response( $this->shipment_item( '3SRESP1' ), $this->shipment_item( '3SRESP2' ) ),
			array( '' )
		);

		$this->assertSame(
			'3SRESP1',
			$service->merge_barcode,
			'The merge must be keyed on the first response barcode; an empty key fails the barcode harvest.'
		);
	}

	/**
	 * @testdox A pre-issued parent barcode still wins as the merge key
	 *
	 * Legacy prefetches the barcodes and passes them in; that value is what the
	 * persisted barcodes[] and the tracking URL are built from, so the response
	 * barcode must not displace it.
	 */
	public function test_preissued_parent_barcode_remains_the_merge_key(): void {
		$service = $this->merge_spy_service();

		$this->store_labels(
			$service,
			$this->label_response( $this->shipment_item( '3SRESP1' ), $this->shipment_item( '3SRESP2' ) ),
			array( '3SMAIN', '3SB2' )
		);

		$this->assertSame( '3SMAIN', $service->merge_barcode, 'The pre-issued parent barcode must survive untouched.' );
	}

	/**
	 * @testdox Every collo in the response reaches the merge
	 *
	 * A multi-collo labelconfirm answers with one shipment item per collo, each
	 * carrying its own label. Storing only the first would silently ship a single
	 * sheet for a three-parcel order.
	 */
	public function test_every_response_collo_reaches_the_merge(): void {
		$service = $this->merge_spy_service();

		$this->store_labels(
			$service,
			$this->label_response(
				$this->shipment_item( '3SRESP1' ),
				$this->shipment_item( '3SRESP2' ),
				$this->shipment_item( '3SRESP3' )
			),
			array( '' )
		);

		$this->assertCount( 3, $service->merge_records, 'Every collo contributes a label record to the merge.' );
		$this->assertSame(
			array( '3SRESP1', '3SRESP2', '3SRESP3' ),
			array_column( $service->merge_records, 'barcode' ),
			'Each record keeps its own collo barcode.'
		);
		$this->assertSame(
			array( '3SRESP1', '3SRESP2', '3SRESP3' ),
			$service->issued_barcodes(),
			'Every collo barcode is reported, since the merged record keeps only the first.'
		);
	}

	/**
	 * @testdox Each collo falls back to its own pre-issued barcode, not the parent's
	 *
	 * When the response omits the barcodes, the pre-issued list is the only thing
	 * that tells the collos apart. Collapsing them onto the parent barcode would
	 * persist one barcode three times and lose two of the three tracking numbers.
	 */
	public function test_each_collo_falls_back_to_its_own_preissued_barcode(): void {
		$service = $this->merge_spy_service();

		$this->store_labels(
			$service,
			$this->label_response(
				$this->shipment_item( null ),
				$this->shipment_item( null ),
				$this->shipment_item( null )
			),
			array( '3SMAIN', '3SB2', '3SB3' )
		);

		$this->assertSame(
			array( '3SMAIN', '3SB2', '3SB3' ),
			array_column( $service->merge_records, 'barcode' ),
			'Each collo record must carry the barcode pre-issued for its own index.'
		);
	}

	// ── Collo count mismatch between the request and the response ────────────

	/**
	 * @testdox Fewer response items than pre-issued barcodes is logged as a warning
	 *
	 * Order\Base::save_meta_value() persists every prefetched barcode to order meta
	 * regardless of what the label call answered, so a short response leaves the
	 * merchant with three tracking numbers and a two-label sheet, and the third
	 * barcode never confirmed. Storing what came back is still the right move --
	 * partial labels beat none -- but it must not happen in silence.
	 */
	public function test_fewer_response_items_than_preissued_barcodes_is_logged(): void {
		$logger  = new Spy_Logger();
		$service = $this->merge_spy_service( $logger );

		$this->store_labels(
			$service,
			$this->label_response( $this->shipment_item( '3SRESP1' ), $this->shipment_item( '3SRESP2' ) ),
			array( '3SMAIN', '3SB2', '3SB3' )
		);

		$warnings = $this->warning_records( $logger );

		$this->assertCount( 1, $warnings, 'A collo count mismatch is worth exactly one warning.' );
		$this->assertStringContainsString( '3', $warnings[0]['message'], 'The warning has to carry the count that was expected.' );
		$this->assertStringContainsString( '2', $warnings[0]['message'], 'The warning has to carry the count that came back.' );
		$this->assertStringContainsString( 'ORDER-5150', $warnings[0]['message'], 'The order reference is what makes the entry traceable.' );
	}

	/**
	 * @testdox More response items than pre-issued barcodes is logged as a warning
	 *
	 * The surplus direction is just as wrong and just as silent: the extra collo's
	 * label is written and merged, but no barcode for it is ever persisted, so the
	 * sheet carries a parcel the order meta does not know about.
	 */
	public function test_more_response_items_than_preissued_barcodes_is_logged(): void {
		$logger  = new Spy_Logger();
		$service = $this->merge_spy_service( $logger );

		$this->store_labels(
			$service,
			$this->label_response(
				$this->shipment_item( '3SRESP1' ),
				$this->shipment_item( '3SRESP2' ),
				$this->shipment_item( '3SRESP3' )
			),
			array( '3SMAIN', '3SB2' )
		);

		$this->assertCount( 1, $this->warning_records( $logger ), 'A surplus of response items is a mismatch too.' );
	}

	/**
	 * @testdox Matching collo counts log nothing
	 */
	public function test_matching_collo_counts_log_nothing(): void {
		$logger  = new Spy_Logger();
		$service = $this->merge_spy_service( $logger );

		$this->store_labels(
			$service,
			$this->label_response(
				$this->shipment_item( '3SRESP1' ),
				$this->shipment_item( '3SRESP2' ),
				$this->shipment_item( '3SRESP3' )
			),
			array( '3SMAIN', '3SB2', '3SB3' )
		);

		$this->assertSame( array(), $this->warning_records( $logger ), 'One response item per pre-issued barcode is the healthy case.' );
	}

	/**
	 * @testdox The harvest path, which pre-issues no barcodes, is never a mismatch
	 *
	 * create() hands store_labels() a single empty string when nothing was
	 * pre-issued, and the label call then issues one barcode per collo. A
	 * three-item response against that one-element list is correct, so comparing
	 * the raw list length would warn on every multi-collo harvest and train
	 * merchants to ignore the log.
	 */
	public function test_the_harvest_path_is_never_a_collo_count_mismatch(): void {
		$logger  = new Spy_Logger();
		$service = $this->merge_spy_service( $logger );

		$this->store_labels(
			$service,
			$this->label_response(
				$this->shipment_item( '3SRESP1' ),
				$this->shipment_item( '3SRESP2' ),
				$this->shipment_item( '3SRESP3' )
			),
			array( '' )
		);

		$this->assertSame( array(), $this->warning_records( $logger ), 'No barcode was pre-issued, so there is no count to disagree with.' );
	}

	/**
	 * @testdox The merged record carries the parent collo's partner references
	 *
	 * item_label_records() captures each collo's own partner barcode and id, but
	 * maybe_merge_labels() rebuilds one record from the whole set and keeps only
	 * type/barcode/created_at/filepath/merged_files -- so exactly one collo's refs
	 * can survive, and it has to be the parent's, the one the merged sheet is keyed
	 * on. The fixture gives every collo distinct refs, so wiring a later collo's
	 * values by mistake cannot coincidentally pass.
	 */
	public function test_the_merged_record_carries_the_parent_collos_partner_references(): void {
		$service = $this->merge_spy_service();

		$labels = $this->store_labels(
			$service,
			$this->label_response(
				$this->shipment_item( '3SRESP1', 'CE111111111NL', 'PARTNER-1' ),
				$this->shipment_item( '3SRESP2', 'CE222222222NL', 'PARTNER-2' )
			),
			array( '3SMAIN', '3SB2' )
		);

		$this->assertSame( 'CE111111111NL', $labels['label']['partner_barcode'], 'The merged sheet must carry the parent collo partner barcode.' );
		$this->assertSame( 'PARTNER-1', $labels['label']['partner_id'], 'The merged sheet must carry the parent collo partner id.' );
	}

	/**
	 * @testdox Every collo's partner references are kept on the merged record
	 *
	 * The flat partner_barcode/partner_id keys can hold one collo's refs, so the
	 * merged record additionally lists every collo's own refs under
	 * partner_references. Distinct fixtures per collo, so dropping a collo or
	 * wiring the wrong one cannot coincidentally pass.
	 */
	public function test_every_collos_partner_references_are_kept_on_the_merged_record(): void {
		$service = $this->merge_spy_service();

		$labels = $this->store_labels(
			$service,
			$this->label_response(
				$this->shipment_item( '3SRESP1', 'CE111111111NL', 'PARTNER-1' ),
				$this->shipment_item( '3SRESP2', 'CE222222222NL', 'PARTNER-2' )
			),
			array( '3SMAIN', '3SB2' )
		);

		$this->assertSame(
			array(
				array(
					'barcode'         => '3SRESP1',
					'partner_barcode' => 'CE111111111NL',
					'partner_id'      => 'PARTNER-1',
				),
				array(
					'barcode'         => '3SRESP2',
					'partner_barcode' => 'CE222222222NL',
					'partner_id'      => 'PARTNER-2',
				),
			),
			$labels['label']['partner_references'],
			'The merged record must list every collo with its own partner references.'
		);
	}

	/**
	 * @testdox A shipment with no partner data gains no partner_references key
	 *
	 * Matches the flat keys' rule: a domestic record carries no partner keys at
	 * all, so it must not sprout an empty partner_references list either.
	 */
	public function test_a_shipment_with_no_partner_data_gains_no_partner_references_key(): void {
		$service = $this->merge_spy_service();

		$labels = $this->store_labels(
			$service,
			$this->label_response(
				$this->shipment_item( '3SRESP1' ),
				$this->shipment_item( '3SRESP2' )
			),
			array( '3SMAIN', '3SB2' )
		);

		$this->assertArrayNotHasKey( 'partner_references', $labels['label'] );
	}

	/**
	 * A Service whose merge step is spied on, with the transport stubbed out and
	 * the WordPress helpers store_labels() reaches replaced.
	 *
	 * @param LoggerInterface|null $logger Logger to inject; defaults to a silent one.
	 * @return Merge_Spy_Label_Service
	 */
	private function merge_spy_service( ?LoggerInterface $logger = null ): Merge_Spy_Label_Service {
		$this->seed_label_write_stubs();

		return new Merge_Spy_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			$logger ?? new NullLogger()
		);
	}

	/**
	 * Stub the WordPress helpers the label write path calls.
	 *
	 * The directory creation and the file write stay real: store_labels() drops any
	 * record whose file is missing afterwards, so a no-op writer would silently
	 * turn every assertion below into a check on an empty array.
	 *
	 * @return void
	 */
	private function seed_label_write_stubs(): void {
		Functions\when( 'trailingslashit' )->alias( static fn( $path ) => rtrim( (string) $path, '/\\' ) . '/' );
		Functions\when( 'wp_mkdir_p' )->alias( static fn( $dir ) => is_dir( $dir ) || mkdir( $dir, 0777, true ) );
		Functions\when( 'sanitize_title' )->alias( static fn( $title ) => strtolower( str_replace( ' ', '-', (string) $title ) ) );
		Functions\when( 'current_time' )->justReturn( 1700000000 );
	}

	/**
	 * One collo of a labelconfirm response, carrying a single PDF label.
	 *
	 * @param string|null $barcode         Barcode the response issued for this collo, or null when it omits one.
	 * @param string|null $partner_barcode International partner barcode for this collo, or null for a domestic one.
	 * @param string|null $partner_id      International partner id for this collo, or null for a domestic one.
	 * @return ShipmentDeliveryResponseItem
	 */
	private function shipment_item( ?string $barcode, ?string $partner_barcode = null, ?string $partner_id = null ): ShipmentDeliveryResponseItem {
		$label = new Label(
			label: base64_encode( 'PDF-BYTES-' . (string) $barcode ),
			outputType: LabelOutputType::PDF,
			labelType: 'Label'
		);

		return new ShipmentDeliveryResponseItem(
			barcode: $barcode,
			labels: new LabelsCollection( array( $label ) ),
			partnerId: $partner_id,
			partnerBarcode: $partner_barcode
		);
	}

	/**
	 * Wrap shipment items in a stub labelconfirm response exposing items().
	 *
	 * @param ShipmentDeliveryResponseItem ...$items Collo items to expose.
	 * @return ShipmentDeliveryResponseInterface
	 */
	private function label_response( ShipmentDeliveryResponseItem ...$items ): ShipmentDeliveryResponseInterface {
		$collection = new ShipmentDeliveryResponseItemsCollection( $items );

		return new class( $collection ) implements ShipmentDeliveryResponseInterface {
			public function __construct( private ShipmentDeliveryResponseItemsCollection $items ) {}

			public function items(): ShipmentDeliveryResponseItemsCollection {
				return $this->items;
			}

			public function meta(): ResponseMeta {
				throw new \LogicException( 'meta() is not exercised by these tests.' );
			}

			public function warnings(): WarningsCollection {
				throw new \LogicException( 'warnings() is not exercised by these tests.' );
			}
		};
	}

	/**
	 * Call Service::store_labels(), which is private, for the same reason as
	 * extract_fields() below: nothing outside the class calls it.
	 *
	 * @param Service                       $service   Service under test.
	 * @param ShipmentDeliveryResponseInterface $response  Stub labelconfirm response.
	 * @param array                         $fallbacks Pre-issued barcodes per collo.
	 * @return array
	 */
	private function store_labels( Service $service, ShipmentDeliveryResponseInterface $response, array $fallbacks ): array {
		$method = new \ReflectionMethod( Service::class, 'store_labels' );
		$method->setAccessible( true );

		return $method->invoke( $service, $response, new Fake_Order( 5150 ), $fallbacks );
	}

	// ── Partner references after the merge ───────────────────────────────────

	/**
	 * @testdox Partner references survive the label merge that rebuilds the record
	 *
	 * Order\Base::maybe_merge_labels() returns the mapper's record untouched only
	 * when there is exactly one label and the format is A6. Every other path -- and
	 * a ROW response always takes one, since it returns four documents -- discards
	 * the record and builds a fresh one holding type/barcode/created_at/filepath/
	 * merged_files. The fixture below is exactly that rebuilt shape, so the partner
	 * barcode and id captured off the labelconfirm response reach order meta only
	 * if they are re-attached afterwards.
	 *
	 * The values are deliberately distinct from the barcode so reading the wrong
	 * key cannot coincidentally pass.
	 */
	public function test_partner_references_survive_the_label_merge(): void {
		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$labels = $this->finalize_label_records( $service, $this->merged_label_records(), 'CE123456789NL', 'PARTNER-77' );

		$this->assertArrayHasKey( 'label', $labels );
		$this->assertSame( 'v4', $labels['label']['api_version'], 'The rebuilt record must still be tagged as V4.' );
		$this->assertTrue( \PostNLWooCommerce\Order\Base::is_v4_label_record( $labels ), 'The Activate return function gate must read the merged record as V4.' );
		$this->assertSame( 'CE123456789NL', $labels['label']['partner_barcode'], 'The partner barcode must survive the merge.' );
		$this->assertSame( 'PARTNER-77', $labels['label']['partner_id'], 'The partner id must survive the merge.' );
	}

	/**
	 * @testdox A record with no partner references gains no empty partner keys
	 *
	 * Response_Mapper::to_label_record() omits both keys when the response carries
	 * no partner data, so a domestic label record must not sprout them here either.
	 */
	public function test_absent_partner_references_add_no_partner_keys(): void {
		$service = new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);

		$labels = $this->finalize_label_records( $service, $this->merged_label_records(), '', '' );

		$this->assertSame( 'v4', $labels['label']['api_version'], 'The V4 tag is unconditional.' );
		$this->assertTrue( \PostNLWooCommerce\Order\Base::is_v4_label_record( $labels ), 'The Activate return function gate must read the merged record as V4.' );
		$this->assertArrayNotHasKey( 'partner_barcode', $labels['label'] );
		$this->assertArrayNotHasKey( 'partner_id', $labels['label'] );
	}

	// ── Customs scope ────────────────────────────────────────────────────────

	/**
	 * @testdox Customs is declared for a ROW shipment
	 */
	public function test_row_shipment_carries_customs(): void {
		$fields = $this->extract_fields(
			$this->service_with_logger( new Spy_Logger() ),
			$this->international_item_info( 'EUR', 'NL' ),
			$this->international_mapped(),
			array(),
			'ROW'
		);

		$this->assertSame( 'insured', $fields['international']['bundle'] );
		$this->assertSame( '610910', $fields['international']['customs']['content'][0]['hs_code'] );
	}

	/**
	 * @testdox EU and BE shipments keep the bundle but send no customs
	 *
	 * V4 rejects an EU parcel whose store HS code it cannot validate, and PostNL
	 * only asks for customs outside the EU.
	 *
	 * @testWith ["EU"]
	 *           ["BE"]
	 */
	public function test_eu_and_be_shipments_send_no_customs( string $destination ): void {
		$fields = $this->extract_fields(
			$this->service_with_logger( new Spy_Logger() ),
			$this->international_item_info( 'EUR', 'NL' ),
			$this->international_mapped(),
			array(),
			$destination
		);

		$this->assertSame( 'insured', $fields['international']['bundle'] );
		$this->assertArrayNotHasKey( 'customs', $fields['international'] );
	}

	// ── Legacy fallback barcodes ─────────────────────────────────────────────

	/**
	 * @testdox An order handed to legacy without a barcode prefetches one per collo and reports them
	 */
	public function test_legacy_fallback_prefetches_the_barcodes(): void {
		$service = $this->fallback_service();

		$this->create_legacy_label( $service, array( 'main_barcode' => '' ) );

		$this->assertSame( 1, $service->prefetch_calls );
		$this->assertSame( '3SDEVC0000001', $service->pipeline_post_data['main_barcode'] );
		$this->assertSame( array( '3SDEVC0000001', '3SDEVC0000002' ), $service->issued_barcodes() );
	}

	/**
	 * @testdox An order handed to legacy with a barcode already set prefetches nothing
	 */
	public function test_legacy_fallback_keeps_a_passed_barcode(): void {
		$service = $this->fallback_service();

		$this->create_legacy_label( $service, array( 'main_barcode' => '3SDEVC1234567' ) );

		$this->assertSame( 0, $service->prefetch_calls );
		$this->assertSame( '3SDEVC1234567', $service->pipeline_post_data['main_barcode'] );
		$this->assertSame( array(), $service->issued_barcodes() );
	}

	/**
	 * The V4 label service asks for no label-in-the-box return for an NL or BE store.
	 *
	 * @testdox The V4 label service asks for no label-in-the-box return for an NL or BE store
	 *
	 * PostNL dropped label in the box on V4 (ClickUp 868jpv52c). A Belgian store has
	 * no return setting, which legacy reads as '' and answers with a return barcode on
	 * every BE>BE and BE>NL label. An NL store can pick "Label in the box". Neither may
	 * count as a return on V4, or Eligibility sends the order back to legacy.
	 *
	 * @testWith ["BE", "BE", ""]
	 *           ["BE", "NL", ""]
	 *           ["NL", "NL", "in_box"]
	 *           ["NL", "BE", "in_box"]
	 *           ["NL", "NL", ""]
	 */
	public function test_v4_label_service_requests_no_label_in_the_box_return( string $origin, string $destination, string $return_type ): void {
		Settings::get_instance()->return_type = $return_type;

		$service = $this->service_with_logger( new Spy_Logger() );

		$item_info           = new Delivery_Window_Item_Info( array( 'shipping_product' => array( 'code' => '3085' ) ) );
		$item_info->shipper  = array( 'country' => $origin );
		$item_info->receiver = array( 'country' => $destination );

		$post_data = array(
			'saved_data' => array(
				'backend' => array( 'create_return_label' => 'yes' ),
			),
		);

		$this->assertFalse( $this->gather_signals( $service, $item_info, $post_data )['has_return'] );
	}

	/**
	 * The V4 label service reports label in the box as unavailable.
	 *
	 * @testdox The V4 label service reports label in the box as unavailable
	 *
	 * Order\Base reads this to leave out the in-box return barcode. The V4 service
	 * only runs when labels are on V4, so it answers false without a factory lookup.
	 */
	public function test_v4_label_service_reports_label_in_the_box_unavailable(): void {
		$service = $this->service_with_logger( new Spy_Logger() );

		$method = new \ReflectionMethod( Service::class, 'is_label_in_the_box_available' );
		$method->setAccessible( true );

		$this->assertFalse( $method->invoke( $service ) );
	}

	/**
	 * A V4 order handed to legacy is told label in the box is unavailable.
	 *
	 * @testdox A V4 order handed to legacy is told label in the box is unavailable
	 *
	 * Shipping\Item_Info reads the flag to leave the in-box return options out of
	 * the legacy request, so the fallback must carry it too.
	 */
	public function test_legacy_fallback_carries_no_label_in_the_box(): void {
		$service = $this->fallback_service();

		$this->create_legacy_label( $service, array( 'main_barcode' => '3SDEVC1234567' ) );

		$this->assertFalse( $service->pipeline_post_data['label_in_the_box'] );
	}

	/**
	 * A V4 label service whose prefetch and legacy pipeline are recorded, not run.
	 *
	 * @return Fallback_Spy_Label_Service
	 */
	private function fallback_service(): Fallback_Spy_Label_Service {
		return new Fallback_Spy_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			new NullLogger()
		);
	}

	/**
	 * Call Service::create_legacy_label(), which is protected, via reflection.
	 *
	 * @param Service $service   Service under test.
	 * @param array   $post_data Label post data.
	 * @return array
	 */
	private function create_legacy_label( Service $service, array $post_data ): array {
		$method = new \ReflectionMethod( Service::class, 'create_legacy_label' );
		$method->setAccessible( true );

		return $method->invoke( $service, $post_data );
	}

	// ── Sender email ─────────────────────────────────────────────────────────

	/**
	 * @testdox The shipping confirmation email is sent as the sender email, and left out when empty, invalid or over 50 characters
	 *
	 * @testWith ["shop@example.com", "shop@example.com", false]
	 *           ["", "", false]
	 *           ["not-an-email", "", true]
	 *           ["a-very-long-mailbox-name-for-the-shop@example-domain.com", "", true]
	 */
	public function test_sender_email_comes_from_the_confirmation_email_setting( string $setting, string $expected, bool $warns ): void {
		Functions\when( 'is_email' )->alias(
			static fn( string $email ) => false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false
		);

		$logger    = new Spy_Logger();
		$item_info = new Fake_Shipping_Item_Info( array( 'order_number' => 'ORDER-1001' ) );

		$item_info->shipper['shipping_confirmation_email'] = $setting;

		$fields   = $this->extract_fields(
			$this->service_with_logger( $logger ),
			$item_info,
			array( 'shipmentType' => 'parcel', 'services' => array() ),
			array()
		);
		$warnings = $this->warning_records( $logger );

		$this->assertSame( $expected, $fields['sender']['email'] );
		$this->assertCount( $warns ? 1 : 0, $warnings );

		if ( $warns ) {
			$this->assertStringContainsString( 'ORDER-1001', $warnings[0]['message'] );
			$this->assertStringNotContainsString( $setting, $warnings[0]['message'], 'The email address must not reach the log.' );
		}
	}

	// ── Receiver type ────────────────────────────────────────────────────────

	/**
	 * @testdox The receiver type is consumer on Parcel EU and omitted on every other product
	 *
	 * @testWith ["4907", "consumer"]
	 *           ["4909", ""]
	 *           ["3085", ""]
	 */
	public function test_receiver_type_is_set_on_parcel_eu_only( string $product_code, string $expected ): void {
		$mapped                        = $this->international_mapped();
		$mapped['legacy_product_code'] = $product_code;

		$fields = $this->extract_fields(
			$this->service_with_logger( new Spy_Logger() ),
			$this->international_item_info( 'EUR', 'NL' ),
			$mapped,
			array()
		);

		$this->assertSame( $expected, $fields['receiver_type'] );
	}

	// ── Unmappable international enum values ─────────────────────────────────

	/**
	 * @testdox A customs currency the SDK enum does not carry is logged as a warning
	 *
	 * Request_Builder drops the currency silently when Currency::tryFrom misses, and
	 * the SDK enum carries only thirteen currencies -- a store selling in HUF would
	 * otherwise send a customs declaration with no currency at all and never find out.
	 * The value is still handed to the builder unchanged: the builder owns the
	 * omission, this class only reports it.
	 */
	public function test_unsupported_customs_currency_is_logged(): void {
		$logger  = new Spy_Logger();
		$service = $this->service_with_logger( $logger );

		$fields = $this->extract_fields(
			$service,
			$this->international_item_info( 'HUF', 'nl' ),
			$this->international_mapped(),
			array(),
			'ROW'
		);

		$warnings = $this->warning_records( $logger );

		$this->assertCount( 1, $warnings, 'Exactly one value fails to map, so exactly one warning is due.' );
		$this->assertStringContainsString( 'currency', $warnings[0]['message'], 'The warning has to name the field that will be dropped.' );
		$this->assertStringContainsString( 'HUF', $warnings[0]['message'], 'The raw value is what the merchant has to change.' );
		$this->assertStringContainsString( 'ORDER-1001', $warnings[0]['message'], 'The order reference is what makes the entry traceable.' );

		$this->assertSame(
			'HUF',
			$fields['international']['customs']['currency'],
			'Service only reports the miss; dropping the field stays the builder decision.'
		);
	}

	/**
	 * @testdox A customs country of origin the SDK enum does not carry is logged as a warning
	 *
	 * Country::tryFrom takes the two-letter ISO code; a full country name saved on a
	 * product ships a customs line with no origin, which is exactly the field customs
	 * authorities hold a parcel over.
	 */
	public function test_unknown_customs_country_of_origin_is_logged(): void {
		$logger  = new Spy_Logger();
		$service = $this->service_with_logger( $logger );

		$this->extract_fields(
			$service,
			$this->international_item_info( 'eur', 'Netherlands' ),
			$this->international_mapped(),
			array(),
			'ROW'
		);

		$warnings = $this->warning_records( $logger );

		$this->assertCount( 1, $warnings, 'Only the country of origin fails to map here.' );
		$this->assertStringContainsString( 'country of origin', $warnings[0]['message'], 'The warning has to name the field that will be dropped.' );
		$this->assertStringContainsString( 'Netherlands', $warnings[0]['message'], 'The raw value is what the merchant has to change.' );
		$this->assertStringContainsString( 'ORDER-1001', $warnings[0]['message'], 'The order reference is what makes the entry traceable.' );
	}

	/**
	 * @testdox Values the builder maps after upper-casing produce no warning
	 *
	 * The check has to mirror Request_Builder's own normalization, not merely compare
	 * against the enum: the builder upper-cases the currency and the country of origin
	 * before tryFrom, so a lowercase 'eur' reaches PostNL perfectly well and warning
	 * about it would train merchants to ignore the log.
	 */
	public function test_values_the_builder_normalizes_produce_no_warning(): void {
		$logger  = new Spy_Logger();
		$service = $this->service_with_logger( $logger );

		$this->extract_fields(
			$service,
			$this->international_item_info( 'eur', 'nl' ),
			$this->international_mapped(),
			array(),
			'ROW'
		);

		$this->assertSame( array(), $this->warning_records( $logger ), 'A value the builder maps fine must not be reported as unmappable.' );
	}

	/**
	 * A Service wired to the given logger, with the transport stubbed out.
	 *
	 * @param Spy_Logger $logger Logger to inject.
	 * @return Testable_Label_Service
	 */
	private function service_with_logger( Spy_Logger $logger ): Testable_Label_Service {
		return new Testable_Label_Service(
			new Spy_Label_Client_Factory( new Client_Factory_Settings(), new Failing_Http_Client() ),
			self::V4_KEY,
			$logger
		);
	}

	/**
	 * A V4_Mapper result for an EU/ROW parcel, i.e. one carrying a service bundle.
	 *
	 * @return array
	 */
	private function international_mapped(): array {
		return array(
			'shipmentType'              => 'parcel',
			'services'                  => array(),
			'internationalShipmentData' => array( 'bundle' => 'insured' ),
		);
	}

	/**
	 * An international order with one customs line, parameterised on the two values
	 * whose enum lookup can miss.
	 *
	 * @param string $currency Order currency as WooCommerce stores it.
	 * @param string $origin   Country of origin as the product meta stores it.
	 * @return Fake_Shipping_Item_Info
	 */
	private function international_item_info( string $currency, string $origin ): Fake_Shipping_Item_Info {
		return new Fake_Shipping_Item_Info(
			array(
				'subtotal'     => 42.00,
				'total_weight' => 1500,
				'order_id'     => '5150',
				'order_number' => 'ORDER-1001',
				'currency'     => $currency,
			),
			array(
				array(
					'description' => 'Blue cotton t-shirt',
					'qty'         => 2,
					'weight'      => 500,
					'value'       => 19.95,
					'origin'      => $origin,
					'hs_code'     => '610910',
				),
			)
		);
	}

	/**
	 * Warning-level records from a spy logger, re-indexed.
	 *
	 * @param Spy_Logger $logger Spy logger to read.
	 * @return array<int, array<string, mixed>>
	 */
	private function warning_records( Spy_Logger $logger ): array {
		return array_values(
			array_filter( $logger->records, static fn( array $record ) => LogLevel::WARNING === $record['level'] )
		);
	}

	/**
	 * A label set in the shape Order\Base::maybe_merge_labels() rebuilds, i.e.
	 * without the api_version and partner keys the mapper had put on the record.
	 *
	 * @return array
	 */
	private function merged_label_records(): array {
		return array(
			'label' => array(
				'type'         => 'label',
				'barcode'      => '3SDEVC1234567',
				'created_at'   => 1700000000,
				'filepath'     => '/uploads/postnl/merged.pdf',
				'merged_files' => array( '/uploads/postnl/cn23.pdf', '/uploads/postnl/label.pdf' ),
			),
		);
	}

	/**
	 * Call Service::finalize_label_records(), which is private.
	 *
	 * Reflection rather than promoting the method, for the same reason as
	 * extract_fields() below: nothing outside the class calls it.
	 *
	 * @param Service $service         Service under test.
	 * @param array   $labels          Merged label records.
	 * @param string  $partner_barcode Partner barcode from the labelconfirm response.
	 * @param string  $partner_id      Partner id from the labelconfirm response.
	 * @return array
	 */
	private function finalize_label_records( Service $service, array $labels, string $partner_barcode, string $partner_id ): array {
		$method = new \ReflectionMethod( Service::class, 'finalize_label_records' );
		$method->setAccessible( true );

		return $method->invoke( $service, $labels, $partner_barcode, $partner_id );
	}

	/**
	 * Call Service::extract_fields(), which is private.
	 *
	 * Reflection rather than promoting the method to protected: the visibility on
	 * the production class should describe what collaborators may call, not what a
	 * test wants to look at. extract_fields() is a pure translation with no
	 * collaborators, so nothing outside the class has a reason to reach it.
	 *
	 * @param Service            $service     Service under test.
	 * @param Shipping\Item_Info $item_info   Parsed legacy item info.
	 * @param array              $mapped      V4_Mapper::map() result.
	 * @param array              $post_data   Label post data.
	 * @param string             $destination Shipping zone (NL|BE|EU|ROW).
	 * @return array
	 */
	private function extract_fields( Service $service, Shipping\Item_Info $item_info, array $mapped, array $post_data, string $destination = 'NL' ): array {
		$method = new \ReflectionMethod( Service::class, 'extract_fields' );
		$method->setAccessible( true );

		return $method->invoke( $service, $item_info, $mapped, $post_data, $destination );
	}

	private function error_records( Spy_Logger $logger ): array {
		return array_values(
			array_filter( $logger->records, static fn( array $record ) => LogLevel::ERROR === $record['level'] )
		);
	}
}

/**
 * Exposes the protected send-and-convert seam so the failure path can be driven
 * without building a WooCommerce order and a full Shipping\Item_Info.
 */
class Testable_Label_Service extends Service {

	/**
	 * Public wrapper for confirm_label().
	 *
	 * @param ShipmentDeliveryRequest $request Built labelconfirm request.
	 * @param array                   $fields  Field set the request was built from.
	 * @return \Postnl\Sdk\Service\ShipmentDelivery\Response\ShipmentDeliveryResponseInterface
	 */
	public function expose_confirm_label( ShipmentDeliveryRequest $request, array $fields ) {
		return $this->confirm_label( $request, $fields );
	}

}

/**
 * Records the legacy fallback's barcode prefetch and pipeline call instead of
 * running them, since both need WooCommerce and a live barcode API.
 */
class Fallback_Spy_Label_Service extends Service {

	/**
	 * How many times the prefetch ran.
	 *
	 * @var int
	 */
	public int $prefetch_calls = 0;

	/**
	 * Post data the legacy pipeline received.
	 *
	 * @var array
	 */
	public array $pipeline_post_data = array();

	/**
	 * Answer with two collo barcodes.
	 *
	 * @param array $label_post_data Label post data.
	 * @return array
	 */
	protected function prefetch_label_barcodes( $label_post_data ) {
		++$this->prefetch_calls;

		$label_post_data['barcodes']     = array( '3SDEVC0000001', '3SDEVC0000002' );
		$label_post_data['main_barcode'] = '3SDEVC0000001';

		return $label_post_data;
	}

	/**
	 * Record the post data instead of calling the V1 label API.
	 *
	 * @param array $post_data Label post data.
	 * @return array
	 */
	protected function create_label_pipeline( $post_data ) {
		$this->pipeline_post_data = $post_data;

		return array();
	}
}

/**
 * Records what store_labels() hands the merge step, and answers with the exact
 * shape Order\Base::maybe_merge_labels() rebuilds for a multi-record set: type,
 * barcode, created_at, filepath and merged_files, and nothing else.
 *
 * The real merge is not exercised here on purpose -- it reads the label format
 * off the settings, resolves the shipping zone off a WooCommerce order and drives
 * the PDF merger. What this fix is about is the barcode the merge is keyed on,
 * which is decided before any of that.
 */
class Merge_Spy_Label_Service extends Service {

	/**
	 * Barcode the merge was keyed on.
	 *
	 * @var string|null
	 */
	public ?string $merge_barcode = null;

	/**
	 * Label records handed to the merge.
	 *
	 * @var array
	 */
	public array $merge_records = array();

	/**
	 * Record the merge inputs and return the rebuilt record shape.
	 *
	 * @param array    $labels     Label records built from the response.
	 * @param mixed    $order      Order object.
	 * @param string   $barcode    Barcode the merged record is keyed on.
	 * @param string   $label_type Parent label type.
	 * @return array
	 */
	public function maybe_merge_labels( $labels, $order, $barcode, $label_type ) {
		$this->merge_barcode = (string) $barcode;
		$this->merge_records = (array) $labels;

		return array(
			$label_type => array(
				'type'         => $label_type,
				'barcode'      => $barcode,
				'created_at'   => 1700000000,
				'filepath'     => POSTNL_UPLOADS_DIR . 'merged.pdf',
				'merged_files' => array_column( $this->merge_records, 'filepath' ),
			),
		);
	}
}

/**
 * Order stand-in for the label write path, which asks for the order id to build
 * the label filename and for the order number to make a log line traceable.
 */
class Fake_Order {

	/**
	 * Constructor.
	 *
	 * @param int $id Order id.
	 */
	public function __construct( private int $id ) {}

	/**
	 * @return int
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * @return string
	 */
	public function get_order_number() {
		return 'ORDER-' . $this->id;
	}
}

/**
 * Item_Info stand-in that skips the real constructor, which needs a WooCommerce
 * order. Only the public arrays extract_fields() reads are populated.
 */
class Fake_Shipping_Item_Info extends Shipping\Item_Info {

	/**
	 * @param array $shipment     Parsed shipment data.
	 * @param array $contents     Parsed order line items, as the customs block reads them.
	 * @param array $backend_data Parsed merchant meta-box choices, e.g. num_labels.
	 */
	// phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- Deliberately skips the WooCommerce-bound parent constructor.
	public function __construct( array $shipment, array $contents = array(), array $backend_data = array() ) {
		$this->shipment     = $shipment;
		$this->contents     = $contents;
		$this->shipper      = array( 'country' => 'NL' );
		$this->receiver     = array( 'country' => 'NL' );
		$this->backend_data = $backend_data;
	}
}

/**
 * Item_Info stand-in for the gather_signals() path, which — unlike extract_fields()
 * — reads the delivery-day and product-code accessors. Those resolve off api_args
 * the fake never builds, so they are stubbed to a plain domestic delivery-day order.
 */
class Delivery_Window_Item_Info extends Fake_Shipping_Item_Info {

	public function is_delivery_day() {
		return true;
	}

	public function is_pickup_points() {
		return false;
	}

	public function get_product_code() {
		return '3085';
	}
}

/**
 * Item_Info stand-in for a domestic pickup-point order.
 */
class Pickup_Item_Info extends Fake_Shipping_Item_Info {

	public function is_delivery_day() {
		return false;
	}

	public function is_pickup_points() {
		return true;
	}

	public function get_product_code() {
		return '3533';
	}
}

/**
 * PSR-3 logger that records every write for assertion.
 */
class Spy_Logger extends AbstractLogger {

	/**
	 * Recorded log calls, each as array{level: mixed, message: string, context: array}.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $records = array();

	/**
	 * Record the call.
	 *
	 * @param mixed              $level   PSR-3 level.
	 * @param string|\Stringable $message Log message.
	 * @param array              $context Context values.
	 * @return void
	 */
	public function log( $level, string|\Stringable $message, array $context = array() ): void {
		$this->records[] = array(
			'level'   => $level,
			'message' => (string) $message,
			'context' => $context,
		);
	}
}
