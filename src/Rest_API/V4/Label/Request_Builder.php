<?php
/**
 * Class Rest_API\V4\Label\Request_Builder file.
 *
 * @package PostNLWooCommerce\Rest_API\V4\Label
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Rest_API\V4\Label;

use Postnl\Sdk\Enums\Payload\AssociatedDocumentType;
use Postnl\Sdk\Enums\Payload\Bundle;
use Postnl\Sdk\Enums\Payload\Country;
use Postnl\Sdk\Enums\Payload\Currency;
use Postnl\Sdk\Enums\Payload\DeliveryConfirmation;
use Postnl\Sdk\Enums\Payload\DeliveryWindowDuration;
use Postnl\Sdk\Enums\Payload\DeliveryWindowGuaranteed;
use Postnl\Sdk\Enums\Payload\DeliveryWindowService;
use Postnl\Sdk\Enums\Payload\LabelOutputType;
use Postnl\Sdk\Enums\Payload\LabelResolution;
use Postnl\Sdk\Enums\Payload\MinimalAgeCheck;
use Postnl\Sdk\Enums\Payload\ReceiverType;
use Postnl\Sdk\Enums\Payload\ShipmentType;
use Postnl\Sdk\Enums\Payload\TransactionCode;
use Postnl\Sdk\RequestData\V4\Address;
use Postnl\Sdk\RequestData\V4\Contact;
use Postnl\Sdk\RequestData\V4\CustomerReferences;
use Postnl\Sdk\RequestData\V4\DeliveryWindow;
use Postnl\Sdk\RequestData\V4\Dimensions;
use Postnl\Sdk\RequestData\V4\InternationalShipment\AssociatedDocument;
use Postnl\Sdk\RequestData\V4\InternationalShipment\Content;
use Postnl\Sdk\RequestData\V4\InternationalShipment\Customs;
use Postnl\Sdk\RequestData\V4\InternationalShipment\InternationalShipmentData;
use Postnl\Sdk\RequestData\V4\LabelSettings;
use Postnl\Sdk\RequestData\V4\RequestShippingItem;
use Postnl\Sdk\RequestData\V4\Services;
use Postnl\Sdk\RequestData\V4\ShipmentParty;
use Postnl\Sdk\RequestData\V4\ShipmentDelivery\DeliveryLocation;
use Postnl\Sdk\RequestData\V4\ShipmentDelivery\ShipmentDeliveryRequest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Request_Builder
 *
 * Pure translator from a flat, already-parsed field array into a V4
 * ShipmentDeliveryRequest DTO for the /shipment/delivery/v4/labelconfirm
 * endpoint. It performs no WooCommerce or settings access, so the DTO shape
 * can be asserted in isolation.
 *
 * Scope: single parcel, single collo, optional delivery Services
 * (insurance, signature/delivery-code confirmation, stated-address-only,
 * return-when-not-home and their combinations) for domestic and NL to BE
 * shipments, an optional pickup-point DeliveryLocation, plus EU/ROW
 * international shipments carrying an InternationalShipmentData block
 * (service bundle + customs declaration). The customer number/code are
 * injected into the sender by the SDK client
 * (ClientBuilder::withCustomerCredentials), so they are deliberately absent
 * here. CollectionLocation and MessageID are V1-only and never emitted.
 *
 * @since   6.0.0
 * @package PostNLWooCommerce\Rest_API\V4\Label
 */
class Request_Builder {

	/**
	 * Build the ShipmentDeliveryRequest from parsed order fields.
	 *
	 * @param array $fields {
	 *     Flat, pre-parsed values sourced from the legacy Shipping\Item_Info.
	 *
	 *     @type array  $sender        Store address: company, street, house_number,
	 *                                  house_number_ext, postcode, city, country, plus an
	 *                                  optional email sent as the sender contact.
	 *     @type array  $receiver      Recipient: company, first_name, last_name, street,
	 *                                  house_number, house_number_ext, postcode, city,
	 *                                  country, email, phone.
	 *     @type string $receiver_type Optional ReceiverType value ('consumer'|'business');
	 *                                  omitted when empty. PostNL reads it on EU parcels only.
	 *     @type string $shipment_type V4 ShipmentType value, e.g. 'parcel'.
	 *     @type int    $weight_gr     Total shipment weight in grams.
	 *     @type string $reference     Merchant shipment reference (order number).
	 *     @type string $barcode       Pre-issued barcode to confirm; empty to let
	 *                                  labelconfirm auto-issue one. Ignored when
	 *                                  $barcodes is provided.
	 *     @type array  $barcodes      Pre-issued barcodes, one per collo, for a
	 *                                  multi-collo shipment. Falls back to a single
	 *                                  item built from $barcode when absent. Assumed
	 *                                  already filtered to scalars and capped to
	 *                                  $num_labels by Service::extract_fields(), which
	 *                                  is where untrusted post_data enters.
	 *     @type int    $num_labels    Collo count (1-10). Governs the item count only
	 *                                  when neither $barcodes nor $barcode carries a
	 *                                  pre-issued barcode; the barcodes win otherwise.
	 *     @type array  $label         Label output: output_type (pdf|zpl|jpg|gif|png)
	 *                                  and resolution (200|300|600).
	 *     @type mixed  $handover_date Optional DateTimeInterface, the merchant-to-PostNL
	 *                                  drop-off date. Set for delivery-day and pickup orders
	 *                                  so the parcel anchors on the right day; omitted otherwise.
	 *     @type string $pickup_id     Optional PostNL location code of the selected
	 *                                  pickup point; sent as the deliveryLocation.
	 *     @type array  $services      Optional resolved service flags: deliveryConfirmation
	 *                                  ('signature'|'deliverycode'), insuredValue (float),
	 *                                  statedAddressOnly (bool), returnWhenNotHome (bool),
	 *                                  minimalAgeCheck ('16+'|'18+'), deliveryWindow
	 *                                  ('evening'|'morning'), guaranteedBefore ('10:00'|'12:00',
	 *                                  morning only, default '10:00') and deliveryWindowDuration
	 *                                  ('24hours'|'non24hours'). deliveryWindow and guaranteedBefore
	 *                                  are set from the order's delivery-day selection by the caller;
	 *                                  the duration comes from the mapper's letterbox rows.
	 *     @type array  $international  Optional EU/ROW data: bundle ('track_trace'|'insured'|
	 *                                  'insured_plus') and customs (currency, transaction_code,
	 *                                  associated_document{type,number}, sender_identification,
	 *                                  receiver_identification, content[]{description, quantity,
	 *                                  weight, value, country_of_origin, hs_code}).
	 * }
	 * @return ShipmentDeliveryRequest
	 */
	public static function build( array $fields ): ShipmentDeliveryRequest {
		$sender_fields   = $fields['sender'] ?? array();
		$receiver_fields = $fields['receiver'] ?? array();
		$label_fields    = $fields['label'] ?? array();

		// The sender contact carries the email only.
		$sender_email = self::maybe_null( (string) ( $sender_fields['email'] ?? '' ) );
		$sender       = new ShipmentParty(
			address: self::address( $sender_fields ),
			contact: null === $sender_email ? null : new Contact( email: $sender_email )
		);

		$receiver = ShipmentParty::asReceiver(
			address: self::address( $receiver_fields ),
			contact: self::contact( $receiver_fields ),
			receiverType: ReceiverType::tryFrom( (string) ( $fields['receiver_type'] ?? '' ) )
		);

		$label_settings = new LabelSettings(
			outputType: self::output_type( (string) ( $label_fields['output_type'] ?? 'pdf' ) ),
			resolution: self::resolution( (int) ( $label_fields['resolution'] ?? 200 ) )
		);

		return new ShipmentDeliveryRequest(
			sender: $sender,
			receiver: $receiver,
			labelSettings: $label_settings,
			shipmentType: self::shipment_type( (string) ( $fields['shipment_type'] ?? 'parcel' ) ),
			handoverDate: self::handover_date( $fields['handover_date'] ?? null ),
			deliveryLocation: self::delivery_location( (string) ( $fields['pickup_id'] ?? '' ) ),
			services: self::services( $fields['services'] ?? array() ),
			internationalShipmentData: self::international( $fields['international'] ?? array() ),
			items: self::items( $fields )
		);
	}

	/**
	 * Pass through a caller-supplied handover date, or null when none is set.
	 *
	 * The labelconfirm request carries no delivery-date field — in V4 the delivery
	 * date is chosen at checkout via the timeframe API, not sent on the label — so the
	 * only date the label anchors on is handoverDate (the merchant-to-PostNL drop-off
	 * date). Without it labelconfirm defaults to today, which rejects an evening label
	 * handed over on a Friday and otherwise books the parcel for the wrong evening.
	 * Service::resolve_handover_date() computes it for delivery-day and pickup orders. The SDK
	 * formats it as yyyy-MM-dd from the object's own timezone.
	 *
	 * @param mixed $handover A DateTimeInterface, or null/other when no date applies.
	 * @return \DateTimeInterface|null
	 */
	private static function handover_date( $handover ): ?\DateTimeInterface {
		return $handover instanceof \DateTimeInterface ? $handover : null;
	}

	/**
	 * Build the DeliveryLocation for a pickup-point order, or null for home delivery.
	 *
	 * The location code alone identifies the pickup point; labelconfirm resolves its
	 * address, and the receiver block keeps the customer's own address.
	 *
	 * @param string $pickup_id PostNL location code, or '' for home delivery.
	 * @return DeliveryLocation|null
	 */
	private static function delivery_location( string $pickup_id ): ?DeliveryLocation {
		if ( '' === $pickup_id ) {
			return null;
		}

		return new DeliveryLocation( pickupLocationId: $pickup_id );
	}

	/**
	 * Build one ShippingItem per collo.
	 *
	 * A multi-collo shipment sends one item per barcode in a single request; the
	 * SDK derives itemCount from the item count. Each collo carries the same
	 * shipment reference and weight, matching the legacy per-shipment payload.
	 *
	 * When no barcode is pre-issued the count comes from num_labels instead, so an
	 * order that lets labelconfirm issue its barcodes is not collapsed into one
	 * collo. The V4 sandbox issues one barcode per barcode-less item.
	 *
	 * @param array $fields Builder input keyed as documented on build().
	 * @return RequestShippingItem[]
	 */
	private static function items( array $fields ): array {
		$barcodes = (array) ( $fields['barcodes'] ?? array() );

		if ( empty( $barcodes ) ) {
			$single      = (string) ( $fields['barcode'] ?? '' );
			$collo_count = ( '' === $single ) ? max( 1, (int) ( $fields['num_labels'] ?? 1 ) ) : 1;
			$barcodes    = array_fill( 0, $collo_count, $single );
		}

		$reference = self::maybe_null( (string) ( $fields['reference'] ?? '' ) );
		$weight_gr = max( 1, (int) ( $fields['weight_gr'] ?? 0 ) );

		$items = array();
		foreach ( $barcodes as $barcode ) {
			$items[] = new RequestShippingItem(
				barcode: self::maybe_null( (string) $barcode ),
				customerReferences: new CustomerReferences(
					shipmentReference: $reference
				),
				dimensions: new Dimensions(
					weight: $weight_gr
				)
			);
		}

		return $items;
	}

	/**
	 * Build the InternationalShipmentData block for an EU/ROW shipment.
	 *
	 * Returns null for a domestic shipment (no international data supplied), so
	 * the request omits the block entirely. The service bundle is carried here —
	 * not on Services, which has no bundle field — and the customs declaration is
	 * attached when the shipment carries content items.
	 *
	 * @param array $data International data keyed as documented on build().
	 * @return InternationalShipmentData|null
	 */
	private static function international( array $data ): ?InternationalShipmentData {
		if ( empty( $data ) ) {
			return null;
		}

		$bundle  = Bundle::tryFrom( (string) ( $data['bundle'] ?? '' ) );
		$customs = self::customs( $data['customs'] ?? array() );

		if ( null === $bundle && null === $customs ) {
			return null;
		}

		return new InternationalShipmentData(
			customs: $customs,
			bundle: $bundle
		);
	}

	/**
	 * Build the Customs declaration from the shipment's customs fields.
	 *
	 * Returns null when there are no content items to declare, so a shipment
	 * that needs no customs block omits it. Mirrors the legacy Customs block:
	 * transactionCode 11 with an invoice associatedDocument, the order currency,
	 * a trusted-shipper senderIdentification when the merchant supplied one, and
	 * one Content entry per order line.
	 *
	 * @param array $data Customs fields keyed as documented on build().
	 * @return Customs|null
	 */
	private static function customs( array $data ): ?Customs {
		$content = self::customs_content( $data['content'] ?? array() );

		if ( empty( $content ) ) {
			return null;
		}

		return new Customs(
			content: $content,
			transactionCode: TransactionCode::tryFrom( (string) ( $data['transaction_code'] ?? '' ) ),
			currency: Currency::tryFrom( strtoupper( (string) ( $data['currency'] ?? '' ) ) ),
			associatedDocument: self::associated_document( $data['associated_document'] ?? array() ),
			senderIdentification: self::maybe_null( (string) ( $data['sender_identification'] ?? '' ) ),
			receiverIdentification: self::maybe_null( (string) ( $data['receiver_identification'] ?? '' ) )
		);
	}

	/**
	 * Translate the per-line customs items into Content DTOs.
	 *
	 * @param array $items Customs content items keyed as documented on build().
	 * @return Content[]
	 */
	private static function customs_content( array $items ): array {
		$content = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$content[] = new Content(
				description: self::maybe_null( self::truncate( (string) ( $item['description'] ?? '' ), 35 ) ),
				quantity: max( 1, (int) ( $item['quantity'] ?? 1 ) ),
				weight: max( 1, (int) ( $item['weight'] ?? 0 ) ),
				value: (float) ( $item['value'] ?? 0 ),
				countryOfOrigin: Country::tryFrom( strtoupper( (string) ( $item['country_of_origin'] ?? '' ) ) ),
				hsTariffNumber: self::maybe_null( (string) ( $item['hs_code'] ?? '' ) )
			);
		}

		return $content;
	}

	/**
	 * Build the customs associatedDocument, mandatory for transactionCode 11/21/32.
	 *
	 * @param array $data Associated-document fields: type and number.
	 * @return AssociatedDocument|null
	 */
	private static function associated_document( array $data ): ?AssociatedDocument {
		if ( empty( $data ) ) {
			return null;
		}

		$type   = AssociatedDocumentType::tryFrom( (string) ( $data['type'] ?? '' ) );
		$number = self::maybe_null( (string) ( $data['number'] ?? '' ) );

		if ( null === $type && null === $number ) {
			return null;
		}

		return new AssociatedDocument(
			type: $type,
			number: $number
		);
	}

	/**
	 * Translate resolved service flags into a V4 Services DTO.
	 *
	 * Returns null when no recognised service is present, so the request omits
	 * the Services block entirely for a plain parcel.
	 *
	 * @param array $flags Resolved service flags keyed as documented on build().
	 * @return Services|null
	 */
	private static function services( array $flags ): ?Services {
		$confirmation = DeliveryConfirmation::tryFrom( (string) ( $flags['deliveryConfirmation'] ?? '' ) );
		$age_check    = MinimalAgeCheck::tryFrom( (string) ( $flags['minimalAgeCheck'] ?? '' ) );
		$window       = self::delivery_window(
			(string) ( $flags['deliveryWindow'] ?? '' ),
			(string) ( $flags['deliveryWindowDuration'] ?? '' ),
			(string) ( $flags['guaranteedBefore'] ?? '' )
		);
		// isset (not ! empty) so a legitimately zero insured value is still sent, matching
		// the legacy Amounts block, which emits Value 0 rather than omitting the block.
		$insured     = isset( $flags['insuredValue'] ) ? (float) $flags['insuredValue'] : null;
		$stated_only = ! empty( $flags['statedAddressOnly'] ) ? true : null;
		$return_home = ! empty( $flags['returnWhenNotHome'] ) ? true : null;

		if ( null === $confirmation && null === $age_check && null === $window && null === $insured
			&& null === $stated_only && null === $return_home ) {
			return null;
		}

		return new Services(
			statedAddressOnly: $stated_only,
			returnWhenNotHome: $return_home,
			minimalAgeCheck: $age_check,
			deliveryWindow: $window,
			deliveryConfirmation: $confirmation,
			insuredValue: $insured
		);
	}

	/**
	 * Translate the resolved delivery-window flags into a V4 DeliveryWindow DTO.
	 *
	 * Evening is the only service emitted. A sandbox probe confirmed that shape is what
	 * labelconfirm expects for an evening shipment: the service enum's GuaranteedBefore*
	 * cases are rejected as an unknown value, and guaranteed delivery is a separate
	 * guaranteedBefore field. Morning ships as "Guaranteed before 10" (characteristic
	 * 118, option 007, guaranteedBefore 10:00), or before 12:00 when the caller resolved
	 * it from a released-checkout 08:00-12:00 slot. A standard/daytime selection carries neither.
	 *
	 * The duration is what makes a letterbox valid: labelconfirm rejects one without
	 * it, and it selects the 24h or the 48h product.
	 *
	 * @param string $window            Resolved window key: 'evening', 'morning' or ''.
	 * @param string $duration          DeliveryWindowDuration value, or '' when none applies.
	 * @param string $guaranteed_before Morning guarantee: '12:00', or anything else for 10:00.
	 * @return DeliveryWindow|null
	 */
	private static function delivery_window( string $window, string $duration, string $guaranteed_before = '' ): ?DeliveryWindow {
		$service    = 'evening' === $window ? DeliveryWindowService::Evening : null;
		$duration   = DeliveryWindowDuration::tryFrom( $duration );
		$guaranteed = null;

		if ( 'morning' === $window ) {
			$guaranteed = '12:00' === $guaranteed_before ? DeliveryWindowGuaranteed::Before_12_00 : DeliveryWindowGuaranteed::Before_10_00;
		}

		if ( null === $service && null === $guaranteed && null === $duration ) {
			return null;
		}

		return new DeliveryWindow(
			service: $service,
			guaranteedBefore: $guaranteed,
			duration: $duration
		);
	}

	/**
	 * Translate an address field array into a V4 Address DTO.
	 *
	 * @param array $fields Address fields keyed as documented on build().
	 * @return Address
	 */
	private static function address( array $fields ): Address {
		$street           = (string) ( $fields['street'] ?? '' );
		$house_number     = (string) ( $fields['house_number'] ?? '' );
		$house_number_ext = (string) ( $fields['house_number_ext'] ?? '' );

		// A filter (or a locale with no separate house-number field) can fold the
		// number into the street: Street "Foo 12", HouseNr "". Legacy sends an empty
		// HouseNr and PostNL reads the number off the street; here maybe_null() would
		// drop the empty number and leave a street-only address the V4 endpoint may
		// reject. The SDK Address DTO carries addressLine for exactly this combined
		// form, so a numberless street is sent as addressLine and the split street is
		// omitted. addressLine is the whole combined form (street + number + addition),
		// so it is only used when there is no separate addition to send alongside it —
		// an addition present with an empty number keeps the split fields instead.
		$use_address_line = '' === $house_number && '' === $house_number_ext && '' !== $street;

		return new Address(
			countryIso: self::country( (string) ( $fields['country'] ?? '' ) ),
			houseNumber: self::maybe_null( $house_number ),
			postalCode: self::maybe_null( (string) ( $fields['postcode'] ?? '' ) ),
			companyName: self::maybe_null( (string) ( $fields['company'] ?? '' ) ),
			street: $use_address_line ? null : self::maybe_null( $street ),
			houseNumberAddition: self::maybe_null( $house_number_ext ),
			city: self::maybe_null( (string) ( $fields['city'] ?? '' ) ),
			addressLine: $use_address_line ? $street : null
		);
	}

	/**
	 * Translate recipient contact fields into a V4 Contact DTO.
	 *
	 * @param array $fields Receiver fields keyed as documented on build().
	 * @return Contact
	 */
	private static function contact( array $fields ): Contact {
		return new Contact(
			email: self::maybe_null( (string) ( $fields['email'] ?? '' ) ),
			firstName: self::maybe_null( (string) ( $fields['first_name'] ?? '' ) ),
			lastName: self::maybe_null( (string) ( $fields['last_name'] ?? '' ) ),
			mobileNumber: self::maybe_null( (string) ( $fields['phone'] ?? '' ) )
		);
	}

	/**
	 * Resolve a country code into the SDK Country enum, defaulting to NL.
	 *
	 * @param string $code Two-letter ISO country code.
	 * @return Country
	 */
	private static function country( string $code ): Country {
		return Country::tryFrom( strtoupper( $code ) ) ?? Country::NL;
	}

	/**
	 * Whether the SDK knows a country code, so country() will not reset it to NL.
	 *
	 * @param string $code ISO 3166-1 alpha-2 country code.
	 * @return bool
	 */
	public static function is_known_country( string $code ): bool {
		return null !== Country::tryFrom( strtoupper( $code ) );
	}

	/**
	 * Resolve a shipment-type string into the SDK ShipmentType enum.
	 *
	 * @param string $type ShipmentType value, e.g. 'parcel'.
	 * @return ShipmentType
	 */
	private static function shipment_type( string $type ): ShipmentType {
		return ShipmentType::tryFrom( $type ) ?? ShipmentType::Parcel;
	}

	/**
	 * Resolve a label output-type string into the SDK LabelOutputType enum.
	 *
	 * @param string $output_type One of pdf|zpl|jpg|gif|png.
	 * @return LabelOutputType
	 */
	private static function output_type( string $output_type ): LabelOutputType {
		return LabelOutputType::tryFrom( strtolower( $output_type ) ) ?? LabelOutputType::PDF;
	}

	/**
	 * Resolve a resolution integer into the SDK LabelResolution enum.
	 *
	 * @param int $resolution One of 200|300|600.
	 * @return LabelResolution
	 */
	private static function resolution( int $resolution ): LabelResolution {
		// LabelResolution is string-backed in the SDK ('200'|'300'|'600').
		return LabelResolution::tryFrom( (string) $resolution ) ?? LabelResolution::DPI_200;
	}

	/**
	 * Map a legacy combined printer-type string to discrete V4 label settings.
	 *
	 * The legacy setting stores values such as 'GraphicFile|PDF' or
	 * 'Zebra|Generic ZPL II 600 dpi'; V4 wants a separate output type and
	 * resolution. PDF carries no dpi and falls back to 200.
	 *
	 * @param string $printer_type Legacy combined printer-type string.
	 * @return array{output_type:string,resolution:int}
	 */
	public static function printer_type_to_label_settings( string $printer_type ): array {
		$output_type = 'pdf';
		foreach ( array( 'zpl', 'jpg', 'gif', 'png', 'pdf' ) as $candidate ) {
			if ( false !== stripos( $printer_type, $candidate ) ) {
				$output_type = $candidate;
				break;
			}
		}

		$resolution = 200;
		if ( preg_match( '/(\d{3})\s*dpi/i', $printer_type, $matches ) ) {
			$resolution = (int) $matches[1];
		}

		return array(
			'output_type' => $output_type,
			'resolution'  => $resolution,
		);
	}

	/**
	 * Overlay the filtered recipient address onto the receiver field set.
	 *
	 * The postnl_shipment_addresses filter operates on the legacy-shaped address
	 * array (AddressType keys, CompanyName/HouseNr/… fields). This maps the
	 * recipient entry (AddressType '01') — after any third-party modification —
	 * back onto the flat receiver fields build() consumes, so a filter that
	 * rewrites the address changes the V4 request too. Only the address fields are
	 * touched; the contact fields (email, phone) live in the Contacts block, not
	 * the address, and are left untouched.
	 *
	 * Each mapped value must be a scalar or null (null becomes ''). Casting an
	 * array with (string) yields the literal word "Array" plus a warning nobody
	 * sees, so the label would print a street called "Array"; an object without
	 * __toString throws an \Error that the AJAX handlers' catch ( \Exception )
	 * blocks never see. Legacy sends the nested value and PostNL rejects it with a
	 * readable message, so the equivalent here is to name the offending key.
	 *
	 * @param array $receiver  Receiver fields as extracted from the order.
	 * @param array $addresses Legacy-shaped address array returned by the filter.
	 * @return array Receiver fields with the filtered recipient address applied.
	 *
	 * @throws \Exception When a filtered recipient field is neither scalar nor null.
	 */
	public static function apply_filtered_receiver( array $receiver, array $addresses ): array {
		$map = array(
			'company'          => 'CompanyName',
			'first_name'       => 'FirstName',
			'last_name'        => 'Name',
			'street'           => 'Street',
			'house_number'     => 'HouseNr',
			'house_number_ext' => 'HouseNrExt',
			'postcode'         => 'Zipcode',
			'city'             => 'City',
			'country'          => 'Countrycode',
		);

		foreach ( $addresses as $address ) {
			if ( '01' !== ( $address['AddressType'] ?? '' ) ) {
				continue;
			}

			foreach ( $map as $field => $legacy_key ) {
				if ( ! array_key_exists( $legacy_key, $address ) ) {
					continue;
				}

				$value = $address[ $legacy_key ];

				if ( null !== $value && ! is_scalar( $value ) ) {
					throw new \Exception(
						sprintf(
							/* translators: %s: address field name, e.g. Street */
							esc_html__( 'A plugin hooked into postnl_shipment_addresses set the recipient %s to a non-scalar value.', 'postnl-for-woocommerce' ),
							esc_html( $legacy_key )
						)
					);
				}

				$receiver[ $field ] = null === $value ? '' : (string) $value;
			}

			break;
		}

		return $receiver;
	}

	/**
	 * Return null for an empty string so the DTO omits the field entirely.
	 *
	 * @param string $value Candidate value.
	 * @return string|null
	 */
	private static function maybe_null( string $value ): ?string {
		return '' === $value ? null : $value;
	}

	/**
	 * Truncate a string to a maximum length, respecting multibyte characters.
	 *
	 * The customs Content description is capped at 35 characters by PostNL.
	 *
	 * @param string $value  Candidate value.
	 * @param int    $length Maximum length.
	 * @return string
	 */
	private static function truncate( string $value, int $length ): string {
		return function_exists( 'mb_substr' )
			? mb_substr( $value, 0, $length )
			: substr( $value, 0, $length );
	}
}
