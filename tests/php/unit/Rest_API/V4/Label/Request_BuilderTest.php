<?php
/**
 * Unit tests for Rest_API\V4\Label\Request_Builder.
 *
 * @package PostNLWooCommerce\Tests\Rest_API\V4\Label
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Rest_API\V4\Label;

use Brain\Monkey\Functions;
use Postnl\Sdk\Enums\Payload\LabelOutputType;
use Postnl\Sdk\Enums\Payload\LabelResolution;
use Postnl\Sdk\Enums\Payload\ShipmentType;
use Postnl\Sdk\RequestData\V4\ShipmentDelivery\ShipmentDeliveryRequest;
use Postnl\Sdk\Support\PayloadMapper;
use PostNLWooCommerce\Rest_API\V4\Label\Request_Builder;
use PostNLWooCommerce\Tests\UnitTestCase;

/**
 * @covers \PostNLWooCommerce\Rest_API\V4\Label\Request_Builder
 */
class Request_BuilderTest extends UnitTestCase {

	protected function setUp(): void {
		parent::setUp();

		// apply_filtered_receiver() names the offending key in a translated,
		// escaped message; surface it verbatim in failures.
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
	}

	/**
	 * A representative happy-path domestic parcel field set.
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
				'street'           => 'Main Street',
				'house_number'     => '9',
				'house_number_ext' => 'A',
				'postcode'         => '1234AB',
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

	/**
	 * Serialize the built request to its wire array.
	 *
	 * @param array $fields Builder input.
	 * @return array
	 */
	private function payload( array $fields ): array {
		$request = Request_Builder::build( $fields );
		$this->assertInstanceOf( ShipmentDeliveryRequest::class, $request );

		return $request->toArray( PayloadMapper::create() );
	}

	/**
	 * @testdox build() produces a domestic parcel payload with sender, receiver, label and one collo.
	 */
	public function test_builds_domestic_parcel_payload(): void {
		$payload = $this->payload( $this->domestic_fields() );

		$this->assertSame( 'parcel', $payload['shipmentType'] );
		$this->assertSame( 1, $payload['itemCount'], 'A single collo must report itemCount 1.' );

		$this->assertSame( 'NL', $payload['sender']['address']['countryIso'] );
		$this->assertSame( '42', $payload['sender']['address']['houseNumber'] );
		$this->assertSame( 'My Shop', $payload['sender']['address']['companyName'] );

		$this->assertSame( 'NL', $payload['receiver']['address']['countryIso'] );
		$this->assertSame( '9', $payload['receiver']['address']['houseNumber'] );
		$this->assertSame( 'A', $payload['receiver']['address']['houseNumberAddition'] );
		$this->assertSame( 'buyer@example.com', $payload['receiver']['contact']['email'] );
		$this->assertSame( 'Jan', $payload['receiver']['contact']['firstName'], 'The given name must not land in lastName.' );
		$this->assertSame( 'Jansen', $payload['receiver']['contact']['lastName'], 'The family name must not land in firstName.' );
		$this->assertArrayNotHasKey( 'type', $payload['receiver'], 'The receiver type is for Parcel EU only.' );

		$this->assertSame( 'pdf', $payload['labelSettings']['outputType'] );
		$this->assertSame( '200', $payload['labelSettings']['resolution'] );

		$this->assertSame( '3SDEVC1234567', $payload['items'][0]['barcode'] );
		$this->assertSame( 'ORDER-1001', $payload['items'][0]['customerReferences']['shipmentReference'] );
		$this->assertSame( 2000, $payload['items'][0]['dimensions']['weight'], 'Weight must be sent in grams.' );
	}

	/**
	 * @testdox build() sends the sender email as a contact with no name fields.
	 */
	public function test_sender_email_is_sent_as_an_email_only_contact(): void {
		$fields                    = $this->domestic_fields();
		$fields['sender']['email'] = 'shop@example.com';

		$this->assertSame( array( 'email' => 'shop@example.com' ), $this->payload( $fields )['sender']['contact'] );
	}

	/**
	 * @testdox build() omits the sender contact without a sender email.
	 */
	public function test_sender_contact_is_omitted_without_an_email(): void {
		$this->assertArrayNotHasKey( 'contact', $this->payload( $this->domestic_fields() )['sender'] );
	}

	/**
	 * @testdox build() sends the receiver type when the caller supplies one.
	 */
	public function test_receiver_type_is_sent_when_given(): void {
		$fields                  = $this->domestic_fields();
		$fields['receiver_type'] = 'consumer';

		$this->assertSame( 'consumer', $this->payload( $fields )['receiver']['type'] );
	}

	/**
	 * @testdox build() folds a numberless street into addressLine and drops the split street.
	 *
	 * A filter (or a locale without a separate house-number field) can leave the
	 * house number empty and carry it inside the street ('Foo 12', ''). Legacy sends
	 * an empty HouseNr; the V4 SDK Address DTO carries the combined form in
	 * addressLine, so the street must move there and the split street field must be
	 * omitted so the two never conflict.
	 */
	public function test_build_folds_numberless_street_into_address_line(): void {
		$fields                                 = $this->domestic_fields();
		$fields['receiver']['street']           = 'Foo 12';
		$fields['receiver']['house_number']     = '';
		$fields['receiver']['house_number_ext'] = '';

		$address = $this->payload( $fields )['receiver']['address'];

		$this->assertSame( 'Foo 12', $address['addressLine'] ?? null, 'The combined street must travel as addressLine.' );
		$this->assertNull( $address['street'] ?? null, 'The split street must not be sent when addressLine carries it.' );
		$this->assertNull( $address['houseNumber'] ?? null, 'An empty house number must not be sent.' );
	}

	/**
	 * @testdox build() keeps the split street and omits addressLine when a house number is present.
	 */
	public function test_build_keeps_split_street_when_house_number_present(): void {
		$address = $this->payload( $this->domestic_fields() )['receiver']['address'];

		$this->assertSame( 'Main Street', $address['street'] ?? null );
		$this->assertSame( '9', $address['houseNumber'] ?? null );
		$this->assertNull( $address['addressLine'] ?? null, 'A normal address must not use addressLine.' );
	}

	/**
	 * @testdox build() keeps the split street when a numberless street also carries an addition.
	 *
	 * addressLine is the whole combined form (street + number + addition). With an empty
	 * house number but a present addition, sending addressLine alongside a separate
	 * houseNumberAddition would be contradictory, so the split fields are kept instead.
	 */
	public function test_build_keeps_split_fields_when_a_numberless_street_has_an_addition(): void {
		$fields                                 = $this->domestic_fields();
		$fields['receiver']['street']           = 'Foo 12';
		$fields['receiver']['house_number']     = '';
		$fields['receiver']['house_number_ext'] = 'bis';

		$address = $this->payload( $fields )['receiver']['address'];

		$this->assertNull( $address['addressLine'] ?? null, 'addressLine must not coexist with a separate addition.' );
		$this->assertSame( 'Foo 12', $address['street'] ?? null, 'The split street must be kept.' );
		$this->assertSame( 'bis', $address['houseNumberAddition'] ?? null, 'The addition must be kept.' );
	}

	/**
	 * @testdox build() omits addressLine when both the street and the house number are empty.
	 */
	public function test_build_omits_address_line_when_street_is_empty(): void {
		$fields                                 = $this->domestic_fields();
		$fields['receiver']['street']           = '';
		$fields['receiver']['house_number']     = '';
		$fields['receiver']['house_number_ext'] = '';

		$address = $this->payload( $fields )['receiver']['address'];

		$this->assertNull( $address['addressLine'] ?? null, 'An empty street must not produce an addressLine.' );
		$this->assertNull( $address['street'] ?? null );
	}

	/**
	 * @testdox build() emits one item per collo with a shared reference and weight for a multi-collo shipment.
	 */
	public function test_builds_multi_collo_items(): void {
		$fields             = $this->domestic_fields();
		$fields['barcodes'] = array( '3SDEVC1', '3SDEVC2', '3SDEVC3' );

		$payload = $this->payload( $fields );

		$this->assertSame( 3, $payload['itemCount'], 'itemCount must equal the collo count.' );
		$this->assertCount( 3, $payload['items'] );
		$this->assertSame( '3SDEVC1', $payload['items'][0]['barcode'] );
		$this->assertSame( '3SDEVC2', $payload['items'][1]['barcode'] );
		$this->assertSame( '3SDEVC3', $payload['items'][2]['barcode'] );

		foreach ( $payload['items'] as $item ) {
			$this->assertSame( 'ORDER-1001', $item['customerReferences']['shipmentReference'] );
			$this->assertSame( 2000, $item['dimensions']['weight'] );
		}
	}

	/**
	 * @testdox build() falls back to a single item built from barcode when no barcodes array is given.
	 */
	public function test_single_item_fallback_without_barcodes_array(): void {
		$payload = $this->payload( $this->domestic_fields() );

		$this->assertSame( 1, $payload['itemCount'] );
		$this->assertCount( 1, $payload['items'] );
		$this->assertSame( '3SDEVC1234567', $payload['items'][0]['barcode'] );
	}

	/**
	 * @testdox build() emits one barcode-less item per collo when no barcode is pre-issued.
	 *
	 * On the harvest path the label call issues the barcodes, so the request carries
	 * none and num_labels is the only surviving record of the collo count. Ignoring it
	 * would send a three-collo order as a single parcel with nothing reporting a fault.
	 */
	public function test_builds_one_barcode_less_item_per_collo(): void {
		$fields               = $this->domestic_fields();
		$fields['barcode']    = '';
		$fields['num_labels'] = 3;

		$payload = $this->payload( $fields );

		$this->assertSame( 3, $payload['itemCount'], 'itemCount must equal num_labels when no barcode is pre-issued.' );
		$this->assertCount( 3, $payload['items'] );

		foreach ( $payload['items'] as $item ) {
			$this->assertArrayNotHasKey( 'barcode', $item, 'A barcode-less collo must not send a blank barcode.' );
			$this->assertSame( 'ORDER-1001', $item['customerReferences']['shipmentReference'] );
			$this->assertSame( 2000, $item['dimensions']['weight'] );
		}
	}

	/**
	 * @testdox build() keeps the pre-issued barcodes as the collo count and ignores num_labels.
	 *
	 * The prefetch path issues one barcode per collo up front, so the barcodes are the
	 * authority; a stale or disagreeing num_labels must not add barcode-less items to a
	 * shipment whose barcodes are already persisted against the order.
	 */
	public function test_pre_issued_barcodes_win_over_num_labels(): void {
		$fields               = $this->domestic_fields();
		$fields['barcodes']   = array( '3SDEVC1', '3SDEVC2' );
		$fields['num_labels'] = 5;

		$payload = $this->payload( $fields );

		$this->assertSame( 2, $payload['itemCount'] );
		$this->assertCount( 2, $payload['items'] );
		$this->assertSame( '3SDEVC1', $payload['items'][0]['barcode'] );
		$this->assertSame( '3SDEVC2', $payload['items'][1]['barcode'] );
	}

	/**
	 * @testdox build() never emits the V1-only CollectionLocation, MessageID, Customer or product-code fields.
	 */
	public function test_omits_v1_only_fields(): void {
		$payload = $this->payload( $this->domestic_fields() );
		$json    = (string) json_encode( $payload );

		$this->assertStringNotContainsStringIgnoringCase( 'CollectionLocation', $json );
		$this->assertStringNotContainsStringIgnoringCase( 'MessageID', $json );
		$this->assertStringNotContainsString( 'ProductCodeDelivery', $json );
		$this->assertArrayNotHasKey( 'Customer', $payload );
	}

	/**
	 * @testdox build() omits the item barcode so labelconfirm auto-issues one when none is supplied.
	 */
	public function test_empty_barcode_is_omitted(): void {
		$fields            = $this->domestic_fields();
		$fields['barcode'] = '';

		$payload = $this->payload( $fields );

		$this->assertArrayNotHasKey( 'barcode', $payload['items'][0], 'An empty barcode must be dropped, not sent blank.' );
	}

	/**
	 * @testdox build() clamps a zero or missing weight to a minimum of one gram.
	 */
	public function test_weight_is_clamped_to_minimum(): void {
		$fields              = $this->domestic_fields();
		$fields['weight_gr'] = 0;

		$payload = $this->payload( $fields );

		$this->assertSame( 1, $payload['items'][0]['dimensions']['weight'] );
	}

	/**
	 * @testdox build() falls back to sane defaults for unknown enum values.
	 */
	public function test_unknown_enum_values_fall_back(): void {
		$fields                  = $this->domestic_fields();
		$fields['shipment_type'] = 'nonsense';
		$fields['label']         = array(
			'output_type' => 'bmp',
			'resolution'  => 999,
		);

		$request = Request_Builder::build( $fields );
		$payload = $request->toArray( PayloadMapper::create() );

		$this->assertSame( ShipmentType::Parcel->value, $payload['shipmentType'] );
		$this->assertSame( LabelOutputType::PDF->value, $payload['labelSettings']['outputType'] );
		$this->assertSame( LabelResolution::DPI_200->value, $payload['labelSettings']['resolution'] );
	}

	/**
	 * @testdox build() upper-cases the country code and carries a non-NL destination through.
	 */
	public function test_receiver_country_is_upper_cased_and_carried_through(): void {
		$fields                        = $this->domestic_fields();
		$fields['receiver']['country'] = 'be';

		$payload = $this->payload( $fields );

		$this->assertSame( 'BE', $payload['receiver']['address']['countryIso'], 'A lower-case destination country must be normalized, not dropped to the NL default.' );
		$this->assertSame( 'NL', $payload['sender']['address']['countryIso'], 'The sender country must be resolved independently of the receiver.' );
	}

	/**
	 * @testdox build() falls back to NL when the country code is not a known ISO code.
	 */
	public function test_unknown_country_falls_back_to_nl(): void {
		$fields                        = $this->domestic_fields();
		$fields['receiver']['country'] = 'XX';

		$payload = $this->payload( $fields );

		$this->assertSame( 'NL', $payload['receiver']['address']['countryIso'] );
	}

	/**
	 * @testdox build() carries a non-parcel shipment type through to the payload.
	 */
	public function test_shipment_type_is_carried_through(): void {
		$fields                  = $this->domestic_fields();
		$fields['shipment_type'] = 'letterbox';

		$payload = $this->payload( $fields );

		$this->assertSame( 'letterbox', $payload['shipmentType'], 'A non-parcel shipment type must survive the build, not collapse to the parcel default.' );
	}

	/**
	 * @testdox build() carries the requested label output type and resolution through to the payload.
	 * @dataProvider label_settings_provider
	 *
	 * @param string $output_type          Requested output type.
	 * @param int    $resolution           Requested resolution.
	 * @param string $expected_output_type Output type expected on the wire.
	 * @param int    $expected_resolution  Resolution expected on the wire.
	 */
	public function test_label_settings_are_carried_through( string $output_type, int $resolution, string $expected_output_type, int $expected_resolution ): void {
		$fields          = $this->domestic_fields();
		$fields['label'] = array(
			'output_type' => $output_type,
			'resolution'  => $resolution,
		);

		$payload = $this->payload( $fields );

		$this->assertSame( $expected_output_type, $payload['labelSettings']['outputType'] );
		$this->assertSame( (string) $expected_resolution, $payload['labelSettings']['resolution'] );
	}

	/**
	 * Data provider for non-default label settings.
	 *
	 * Every case deliberately differs from the pdf/200 fallback, so a resolver
	 * short-circuited to its default cannot pass.
	 *
	 * @return array
	 */
	public static function label_settings_provider(): array {
		return array(
			'ZPL at 600 dpi'                  => array( 'zpl', 600, 'zpl', 600 ),
			'JPG at 300 dpi'                  => array( 'jpg', 300, 'jpg', 300 ),
			'upper-case output is lowercased' => array( 'ZPL', 600, 'zpl', 600 ),
		);
	}

	/**
	 * @testdox build() maps the letterbox shipment type to ShipmentType::LetterBox.
	 */
	public function test_letterbox_shipment_type(): void {
		$fields                  = $this->domestic_fields();
		$fields['shipment_type'] = 'letterbox';

		$payload = $this->payload( $fields );

		$this->assertSame( ShipmentType::LetterBox->value, $payload['shipmentType'] );
	}

	/**
	 * @testdox build() omits the Services block for a plain parcel with no service flags.
	 */
	public function test_services_omitted_when_empty(): void {
		$payload = $this->payload( $this->domestic_fields() );

		$this->assertArrayNotHasKey( 'services', $payload, 'A plain parcel must not send an empty Services block.' );
	}

	/**
	 * @testdox build() maps a signature + insured + return-when-not-home combination to the Services DTO.
	 */
	public function test_services_combination_is_mapped(): void {
		$fields             = $this->domestic_fields();
		$fields['services'] = array(
			'deliveryConfirmation' => 'signature',
			'insuredValue'         => 49.95,
			'returnWhenNotHome'    => true,
		);

		$services = $this->payload( $fields )['services'];

		$this->assertSame( 'signature', $services['deliveryConfirmation'] );
		$this->assertSame( 49.95, $services['insuredValue'] );
		$this->assertTrue( $services['returnWhenNotHome'] );
		$this->assertArrayNotHasKey( 'statedAddressOnly', $services, 'Unset flags must be omitted, not sent false.' );
	}

	/**
	 * @testdox build() maps individual service flags to their Services fields.
	 * @dataProvider service_flag_provider
	 *
	 * @param array  $services Resolved service flags.
	 * @param string $key      Expected Services payload key.
	 * @param mixed  $expected Expected value at that key.
	 */
	public function test_individual_service_flags( array $services, string $key, $expected ): void {
		$fields             = $this->domestic_fields();
		$fields['services'] = $services;

		$this->assertSame( $expected, $this->payload( $fields )['services'][ $key ] );
	}

	/**
	 * Data provider mapping a single service flag to its expected payload value.
	 *
	 * @return array
	 */
	public static function service_flag_provider(): array {
		return array(
			'signature'          => array( array( 'deliveryConfirmation' => 'signature' ), 'deliveryConfirmation', 'signature' ),
			'delivery code'      => array( array( 'deliveryConfirmation' => 'deliverycode' ), 'deliveryConfirmation', 'deliverycode' ),
			'stated address only' => array( array( 'statedAddressOnly' => true ), 'statedAddressOnly', true ),
			'return when not home' => array( array( 'returnWhenNotHome' => true ), 'returnWhenNotHome', true ),
			'insured value'      => array( array( 'insuredValue' => 12.5 ), 'insuredValue', 12.5 ),
			'age check 18+'      => array( array( 'minimalAgeCheck' => '18+' ), 'minimalAgeCheck', '18+' ),
			'age check 16+'      => array( array( 'minimalAgeCheck' => '16+' ), 'minimalAgeCheck', '16+' ),
		);
	}

	/**
	 * @testdox build() sends a zero insured value rather than omitting it, matching the legacy Amounts block.
	 */
	public function test_zero_insured_value_is_sent(): void {
		$fields             = $this->domestic_fields();
		$fields['services'] = array( 'insuredValue' => 0.0 );

		$this->assertSame( 0.0, $this->payload( $fields )['services']['insuredValue'] );
	}

	/**
	 * @testdox build() drops unrecognised service values rather than sending the Services block.
	 */
	public function test_unrecognised_service_values_omit_block(): void {
		$fields             = $this->domestic_fields();
		$fields['services'] = array(
			'deliveryConfirmation' => 'nonsense',
			'minimalAgeCheck'      => '99+',
		);

		$this->assertArrayNotHasKey( 'services', $this->payload( $fields ), 'Unknown enum values must not force an empty Services block.' );
	}

	/**
	 * @testdox build() maps an evening deliveryWindow to a DeliveryWindow with service evening.
	 */
	public function test_delivery_window_evening_is_mapped(): void {
		$fields             = $this->domestic_fields();
		$fields['services'] = array( 'deliveryWindow' => 'evening' );

		$services = $this->payload( $fields )['services'];

		$this->assertSame( array( 'service' => 'evening' ), $services['deliveryWindow'] );
	}

	/**
	 * @testdox build() maps a morning deliveryWindow to guaranteedBefore 10:00.
	 *
	 * Morning delivery is PostNL's "Guaranteed before 10" (characteristic 118, option 007),
	 * which the v2 to v4 conversion table maps to services.deliveryWindow.guaranteedBefore = "10:00".
	 */
	public function test_delivery_window_morning_is_mapped(): void {
		$fields             = $this->domestic_fields();
		$fields['services'] = array( 'deliveryWindow' => 'morning' );

		$services = $this->payload( $fields )['services'];

		$this->assertSame( array( 'guaranteedBefore' => '10:00' ), $services['deliveryWindow'] );
	}

	/**
	 * @testdox build() sends the morning guarantee the caller resolved from the slot: $guaranteed_before gives $expected.
	 * @dataProvider morning_guarantee_provider
	 *
	 * @param string $guaranteed_before Resolved guarantee passed in the services flags.
	 * @param string $expected          Expected guaranteedBefore in the payload.
	 */
	public function test_delivery_window_morning_uses_the_resolved_guarantee( string $guaranteed_before, string $expected ): void {
		$fields             = $this->domestic_fields();
		$fields['services'] = array(
			'deliveryWindow'   => 'morning',
			'guaranteedBefore' => $guaranteed_before,
		);

		$services = $this->payload( $fields )['services'];

		$this->assertSame( array( 'guaranteedBefore' => $expected ), $services['deliveryWindow'] );
	}

	/**
	 * Resolved morning guarantees and the guaranteedBefore they send.
	 *
	 * @return array
	 */
	public static function morning_guarantee_provider(): array {
		return array(
			'before 12:00 for a released-checkout slot' => array( '12:00', '12:00' ),
			'before 10:00 for a V4 checkout slot'       => array( '10:00', '10:00' ),
			'an unknown value falls back to 10:00'      => array( '17:00', '10:00' ),
		);
	}

	/**
	 * @testdox build() sends no guarantee on an evening window, even when one is passed.
	 */
	public function test_delivery_window_evening_ignores_a_guarantee(): void {
		$fields             = $this->domestic_fields();
		$fields['services'] = array(
			'deliveryWindow'   => 'evening',
			'guaranteedBefore' => '12:00',
		);

		$services = $this->payload( $fields )['services'];

		$this->assertSame( array( 'service' => 'evening' ), $services['deliveryWindow'] );
	}

	/**
	 * @testdox build() builds the Services block for an evening window carrying no other service.
	 *
	 * A plain evening parcel carries only a deliveryWindow, so the block must not be
	 * dropped as if it were empty.
	 */
	public function test_delivery_window_alone_builds_services(): void {
		$fields             = $this->domestic_fields();
		$fields['services'] = array( 'deliveryWindow' => 'evening' );

		$services = $this->payload( $fields )['services'];

		$this->assertArrayHasKey( 'deliveryWindow', $services );
		$this->assertArrayNotHasKey( 'minimalAgeCheck', $services, 'Unset flags must be omitted.' );
	}

	/**
	 * @testdox build() sends the letterbox duration as a DeliveryWindow with no service.
	 * @dataProvider letterbox_duration_provider
	 *
	 * labelconfirm rejects a letterbox without a duration, and the duration is what
	 * separates the 24h product from the 48h one.
	 *
	 * @param string $duration deliveryWindowDuration flag value.
	 */
	public function test_letterbox_duration_is_mapped( string $duration ): void {
		$fields                  = $this->domestic_fields();
		$fields['shipment_type'] = 'letterbox';
		$fields['services']      = array( 'deliveryWindowDuration' => $duration );

		$payload = $this->payload( $fields );

		$this->assertSame( ShipmentType::LetterBox->value, $payload['shipmentType'] );
		$this->assertSame( array( 'duration' => $duration ), $payload['services']['deliveryWindow'] );
	}

	/**
	 * Letterbox durations the mapper emits.
	 *
	 * @return array
	 */
	public static function letterbox_duration_provider(): array {
		return array(
			'24h letterbox (2928)' => array( '24hours' ),
			'48h letterbox (2948)' => array( 'non24hours' ),
		);
	}

	/**
	 * @testdox build() sends an evening service and a duration in one DeliveryWindow.
	 */
	public function test_delivery_window_carries_service_and_duration_together(): void {
		$fields             = $this->domestic_fields();
		$fields['services'] = array(
			'deliveryWindow'         => 'evening',
			'deliveryWindowDuration' => '24hours',
		);

		$this->assertSame(
			array(
				'service'  => 'evening',
				'duration' => '24hours',
			),
			$this->payload( $fields )['services']['deliveryWindow']
		);
	}

	/**
	 * @testdox build() drops an unrecognised duration rather than sending the Services block.
	 */
	public function test_unrecognised_duration_omits_block(): void {
		$fields             = $this->domestic_fields();
		$fields['services'] = array( 'deliveryWindowDuration' => '72hours' );

		$this->assertArrayNotHasKey( 'services', $this->payload( $fields ) );
	}

	/**
	 * @testdox build() sends a pickup location code as the deliveryLocation and keeps the receiver's own address.
	 */
	public function test_pickup_location_is_sent_as_delivery_location(): void {
		$fields              = $this->domestic_fields();
		$fields['pickup_id'] = '176227';

		$payload = $this->payload( $fields );

		$this->assertSame( array( 'pickupLocationId' => '176227' ), $payload['deliveryLocation'] );
		$this->assertSame( '1234AB', $payload['receiver']['address']['postalCode'], 'The receiver block must stay the customer, not the pickup point.' );
	}

	/**
	 * @testdox build() omits deliveryLocation for a home delivery.
	 * @dataProvider no_pickup_provider
	 *
	 * @param array $overrides Field overrides.
	 */
	public function test_delivery_location_is_omitted_without_a_pickup_point( array $overrides ): void {
		$this->assertArrayNotHasKey( 'deliveryLocation', $this->payload( array_merge( $this->domestic_fields(), $overrides ) ) );
	}

	/**
	 * Field sets that carry no pickup point.
	 *
	 * @return array
	 */
	public static function no_pickup_provider(): array {
		return array(
			'key absent' => array( array() ),
			'empty code' => array( array( 'pickup_id' => '' ) ),
		);
	}

	/**
	 * @testdox build() sends a supplied handover date as the labelconfirm handoverDate.
	 *
	 * labelconfirm carries no delivery-date field, so a delivery-day label anchors on
	 * handoverDate; without it the endpoint defaults to today and misdates the parcel.
	 * The SDK formats a DateTimeInterface as yyyy-MM-dd from the object's own timezone.
	 */
	public function test_handover_date_is_sent(): void {
		$fields                  = $this->domestic_fields();
		$fields['handover_date'] = new \DateTimeImmutable( '2026-07-14 09:00:00' );

		$this->assertSame( '2026-07-14', $this->payload( $fields )['handoverDate'] );
	}

	/**
	 * @testdox build() omits handoverDate when none is supplied.
	 */
	public function test_handover_date_is_omitted_when_absent(): void {
		$this->assertArrayNotHasKey( 'handoverDate', $this->payload( $this->domestic_fields() ) );
	}

	/**
	 * @testdox build() emits no DeliveryWindow for a standard, unrecognised or unset window.
	 * @dataProvider non_evening_window_provider
	 *
	 * @param string $window Delivery-window flag value.
	 */
	public function test_non_evening_window_omits_delivery_window( string $window ): void {
		$fields             = $this->domestic_fields();
		$fields['services'] = '' === $window ? array() : array( 'deliveryWindow' => $window );

		$this->assertArrayNotHasKey( 'services', $this->payload( $fields ), 'Only the evening and morning keys build a DeliveryWindow.' );
	}

	/**
	 * Delivery-window flags that must not produce a DeliveryWindow block.
	 *
	 * @return array
	 */
	public static function non_evening_window_provider(): array {
		return array(
			'standard'          => array( 'standard' ),
			'raw frontend type' => array( '08:00-12:00' ),
			'unset'             => array( '' ),
		);
	}

	/**
	 * @testdox build() omits the internationalShipmentData block for a domestic parcel.
	 */
	public function test_international_block_omitted_for_domestic(): void {
		$this->assertArrayNotHasKey( 'internationalShipmentData', $this->payload( $this->domestic_fields() ) );
	}

	/**
	 * A representative EU international field set with a customs declaration.
	 *
	 * @return array
	 */
	private function international_fields(): array {
		$fields                  = $this->domestic_fields();
		$fields['international']  = array(
			'bundle'  => 'insured',
			'customs' => array(
				'currency'              => 'eur',
				'transaction_code'      => '11',
				'associated_document'   => array(
					'type'   => 'invoice',
					'number' => 'ORDER-1001',
				),
				'sender_identification' => 'VOEC-12345',
				'content'               => array(
					array(
						'description'       => 'Blue cotton t-shirt',
						'quantity'          => 2,
						'weight'            => 500,
						'value'             => 19.95,
						'country_of_origin' => 'nl',
						'hs_code'           => '610910',
					),
				),
			),
		);

		return $fields;
	}

	/**
	 * @testdox build() attaches the service bundle to internationalShipmentData, never to services.
	 */
	public function test_international_bundle_is_on_international_block(): void {
		$payload = $this->payload( $this->international_fields() );

		$this->assertSame( 'insured', $payload['internationalShipmentData']['bundle'] );
		$this->assertArrayNotHasKey( 'services', $payload, 'An international parcel with no domestic services must not send a Services block; the bundle lives on internationalShipmentData.' );
	}

	/**
	 * @testdox build() maps the customs declaration fields onto the Customs DTO.
	 */
	public function test_international_customs_is_mapped(): void {
		$customs = $this->payload( $this->international_fields() )['internationalShipmentData']['customs'];

		$this->assertSame( '11', $customs['transactionCode'] );
		$this->assertSame( 'EUR', $customs['currency'] );
		$this->assertSame( 'invoice', $customs['associatedDocument']['type'] );
		$this->assertSame( 'ORDER-1001', $customs['associatedDocument']['number'] );
		$this->assertSame( 'VOEC-12345', $customs['senderIdentification'] );
		$this->assertArrayNotHasKey( 'receiverIdentification', $customs, 'An unset receiver id must be omitted.' );

		$item = $customs['content'][0];
		$this->assertSame( 'Blue cotton t-shirt', $item['description'] );
		$this->assertSame( 2, $item['quantity'] );
		$this->assertSame( 500, $item['weight'] );
		$this->assertSame( 19.95, $item['value'] );
		$this->assertSame( 'NL', $item['countryOfOrigin'] );
		$this->assertSame( '610910', $item['hsTariffNumber'] );
	}

	/**
	 * @testdox build() truncates a customs item description to 35 characters.
	 */
	public function test_customs_description_is_truncated(): void {
		$fields = $this->international_fields();
		$fields['international']['customs']['content'][0]['description'] = str_repeat( 'a', 50 );

		$content = $this->payload( $fields )['internationalShipmentData']['customs']['content'][0];

		$this->assertSame( str_repeat( 'a', 35 ), $content['description'] );
	}

	/**
	 * @testdox build() clamps a zero customs item weight and quantity to a minimum of one.
	 */
	public function test_customs_item_weight_and_quantity_are_clamped(): void {
		$fields = $this->international_fields();
		$fields['international']['customs']['content'][0]['weight']   = 0;
		$fields['international']['customs']['content'][0]['quantity'] = 0;

		$content = $this->payload( $fields )['internationalShipmentData']['customs']['content'][0];

		$this->assertSame( 1, $content['weight'] );
		$this->assertSame( 1, $content['quantity'] );
	}

	/**
	 * @testdox build() drops an unrecognised bundle and currency rather than sending them.
	 */
	public function test_unknown_bundle_and_currency_are_omitted(): void {
		$fields                                       = $this->international_fields();
		$fields['international']['bundle']             = 'nonsense';
		$fields['international']['customs']['currency'] = 'XXX';

		$international = $this->payload( $fields )['internationalShipmentData'];

		$this->assertArrayNotHasKey( 'bundle', $international, 'An unknown bundle must not be sent.' );
		$this->assertArrayNotHasKey( 'currency', $international['customs'], 'An unknown currency must not be sent.' );
	}

	/**
	 * @testdox build() omits the Customs block when no content items are declared but keeps the bundle.
	 */
	public function test_customs_omitted_without_content(): void {
		$fields                                      = $this->international_fields();
		$fields['international']['customs']['content'] = array();

		$international = $this->payload( $fields )['internationalShipmentData'];

		$this->assertSame( 'insured', $international['bundle'] );
		$this->assertArrayNotHasKey( 'customs', $international, 'Customs with no content items must be omitted.' );
	}

	/**
	 * @testdox printer_type_to_label_settings() splits legacy combined strings into output type and resolution.
	 * @dataProvider printer_type_provider
	 *
	 * @param string $printer_type Legacy combined printer-type string.
	 * @param string $output_type  Expected output type.
	 * @param int    $resolution   Expected resolution.
	 */
	public function test_printer_type_mapping( string $printer_type, string $output_type, int $resolution ): void {
		$result = Request_Builder::printer_type_to_label_settings( $printer_type );

		$this->assertSame( $output_type, $result['output_type'] );
		$this->assertSame( $resolution, $result['resolution'] );
	}

	/**
	 * Data provider for printer-type mapping.
	 *
	 * @return array
	 */
	public static function printer_type_provider(): array {
		return array(
			'PDF (no dpi, defaults to 200)' => array( 'GraphicFile|PDF', 'pdf', 200 ),
			'ZPL 600 dpi'                   => array( 'Zebra|Generic ZPL II 600 dpi', 'zpl', 600 ),
			'JPG 300 dpi'                   => array( 'GraphicFile|JPG 300 dpi', 'jpg', 300 ),
			'GIF 200 dpi'                   => array( 'GraphicFile|GIF 200 dpi', 'gif', 200 ),
			'Empty string defaults to PDF'  => array( '', 'pdf', 200 ),
		);
	}

	/**
	 * A rewritten recipient (AddressType 01) entry in the legacy address shape.
	 *
	 * Every field deliberately differs from domestic_fields()['receiver'], so
	 * overlaying it is observable on all nine mapped fields. A fixture equal to
	 * the receiver would make the overlay indistinguishable from a no-op.
	 *
	 * @param array $overrides Fields to override on the base recipient entry.
	 * @return array
	 */
	private function recipient_address( array $overrides = array() ): array {
		return array_merge(
			array(
				'AddressType' => '01',
				'CompanyName' => 'Rewritten BV',
				'City'        => 'Rotterdam',
				'Countrycode' => 'BE',
				'FirstName'   => 'Piet',
				'HouseNr'     => '77',
				'HouseNrExt'  => 'bis',
				'Name'        => 'Pietersen',
				'Street'      => 'Rewritten Street',
				'Zipcode'     => '3000AA',
			),
			$overrides
		);
	}

	/**
	 * @testdox apply_filtered_receiver() overlays every rewritten recipient field onto the receiver.
	 */
	public function test_apply_filtered_receiver_overlays_modified_address(): void {
		$receiver = $this->domestic_fields()['receiver'];

		$result = Request_Builder::apply_filtered_receiver( $receiver, array( $this->recipient_address() ) );

		$this->assertSame( 'Rewritten BV', $result['company'] );
		$this->assertSame( 'Piet', $result['first_name'] );
		$this->assertSame( 'Pietersen', $result['last_name'] );
		$this->assertSame( 'Rewritten Street', $result['street'] );
		$this->assertSame( '77', $result['house_number'] );
		$this->assertSame( 'bis', $result['house_number_ext'] );
		$this->assertSame( '3000AA', $result['postcode'] );
		$this->assertSame( 'Rotterdam', $result['city'] );
		$this->assertSame( 'BE', $result['country'] );
	}

	/**
	 * @testdox apply_filtered_receiver() leaves the contact fields untouched — they live in Contacts, not the address.
	 */
	public function test_apply_filtered_receiver_preserves_contact_fields(): void {
		$receiver = $this->domestic_fields()['receiver'];

		$result = Request_Builder::apply_filtered_receiver( $receiver, array( $this->recipient_address() ) );

		$this->assertSame( 'buyer@example.com', $result['email'] );
		$this->assertSame( '0612345678', $result['phone'] );
	}

	/**
	 * @testdox apply_filtered_receiver() applies the first recipient (01) entry when a filter adds a second.
	 */
	public function test_apply_filtered_receiver_uses_the_first_recipient_entry(): void {
		$receiver = $this->domestic_fields()['receiver'];
		$filtered = array(
			$this->recipient_address(),
			$this->recipient_address( array( 'Street' => 'Second Street', 'City' => 'Utrecht' ) ),
		);

		$result = Request_Builder::apply_filtered_receiver( $receiver, $filtered );

		$this->assertSame( 'Rewritten Street', $result['street'] );
		$this->assertSame( 'Rotterdam', $result['city'] );
	}

	/**
	 * @testdox apply_filtered_receiver() turns a null field into an empty string and casts other scalars to string.
	 */
	public function test_apply_filtered_receiver_normalizes_null_and_scalar_values(): void {
		$receiver = $this->domestic_fields()['receiver'];
		$filtered = array(
			$this->recipient_address(
				array(
					'Street'  => null,
					'HouseNr' => 77,
				)
			),
		);

		$result = Request_Builder::apply_filtered_receiver( $receiver, $filtered );

		$this->assertSame( '', $result['street'], 'A key present with a null value must clear the field, not keep the order value.' );
		$this->assertSame( '77', $result['house_number'], 'An integer from the filter must reach build() as the string it expects.' );
		$this->assertSame( 'Rotterdam', $result['city'], 'The other fields must still be applied.' );
	}

	/**
	 * @testdox apply_filtered_receiver() leaves a field alone when the filter dropped its key.
	 */
	public function test_apply_filtered_receiver_keeps_fields_the_filter_omitted(): void {
		$receiver = $this->domestic_fields()['receiver'];
		$address  = $this->recipient_address();
		unset( $address['Street'] );

		$result = Request_Builder::apply_filtered_receiver( $receiver, array( $address ) );

		$this->assertSame( 'Main Street', $result['street'] );
		$this->assertSame( 'Rotterdam', $result['city'] );
	}

	/**
	 * @testdox apply_filtered_receiver() rejects a non-scalar field with an exception naming the key.
	 */
	public function test_apply_filtered_receiver_rejects_non_scalar_value(): void {
		$receiver = $this->domestic_fields()['receiver'];
		$filtered = array( $this->recipient_address( array( 'Street' => array( 'Nested', 'Street' ) ) ) );

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Street' );

		Request_Builder::apply_filtered_receiver( $receiver, $filtered );
	}

	/**
	 * @testdox apply_filtered_receiver() returns the receiver unchanged when no recipient (01) address is present.
	 */
	public function test_apply_filtered_receiver_without_recipient_entry(): void {
		$receiver = $this->domestic_fields()['receiver'];
		$filtered = array(
			array(
				'AddressType' => '09',
				'City'        => 'Utrecht',
				'Street'      => 'Pickup Street',
			),
		);

		$result = Request_Builder::apply_filtered_receiver( $receiver, $filtered );

		$this->assertSame( $receiver, $result, 'A non-recipient address entry must not alter the receiver.' );
	}
}
