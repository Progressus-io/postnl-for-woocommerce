<?php
/**
 * Class V4_Mapper file.
 *
 * @package PostNLWooCommerce\Helper\Product_Mapper
 */

namespace PostNLWooCommerce\Helper\Product_Mapper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure mapper: V1 combination → V4 ShipmentType + Services shape, or Legacy-only marker.
 *
 * Input combination shape:
 *   array(
 *       'origin'              => 'NL|BE',
 *       'destination'         => 'NL|BE|EU|ROW',
 *       'flow'                => 'delivery_day|pickup_points',
 *       'options'             => array(),
 *       'legacy_product_code' => optional string,
 *   )
 *
 * Runtime outcomes: has_v4_equivalent = true (89 rows) or false (2 rows).
 * The needs_confirmation rows are the EU and ROW pickup point, which the label service refuses.
 *
 * Domestic NL id_check (18+) parcels 3438 and 3443 map to V4 via a bare minimalAgeCheck
 * service (plus insuredValue for 3443); every id_check combination collapses to that,
 * as V1 does, since the age-check product rejects other services layered on top. Their
 * pickup counterparts (3571/3581) carry the same services plus a DeliveryLocation; the
 * BE counterpart stays Legacy-only.
 *
 * Both letterbox variants map to ShipmentType letterbox and differ only in the
 * deliveryWindowDuration service: '24hours' for 2928, 'non24hours' for 2948.
 *
 * Not-yet-available codes are always Legacy-only; see NOT_YET_AVAILABLE_CODES.
 * EU/ROW parcels (4907/4909) map to V4 with an InternationalShipmentData bundle
 * (see SDK_SERVICES_BUNDLE_GAP). Packets from NL map to ShipmentType packet and boxable
 * (mailbox) packets to letterbox, each with its bundle, as in PostNL's V4 request examples.
 * BE to EU packets map the same way. International pickup stays Legacy-only.
 *
 * Source: PostNL Product Overview documentation.
 */
class V4_Mapper {

	const NOT_YET_AVAILABLE_CODES = array(
		'1175',
		'3574',
		'4983',
	);

	const REASON_NOT_YET_AVAILABLE     = 'not_yet_available_in_v4';
	const REASON_NEEDS_CONFIRMATION    = 'needs_confirmation';
	const REASON_UNKNOWN_COMBINATION   = 'unknown_combination';
	const REASON_PRODUCT_CODE_MISMATCH = 'product_code_mismatch';

	// The V4 Services DTO has no `bundle` property; the international service bundle
	// lives on InternationalShipmentData->bundle instead, which is where EU/ROW parcels carry it.
	const SDK_SERVICES_BUNDLE_GAP = 'sdk_v4_services_dto_missing_bundle_property';

	/**
	 * Returns true if a confirmed V4 equivalent exists for the given combination.
	 *
	 * @param array $combination See class PHPDoc.
	 * @return bool
	 */
	public static function has_v4_equivalent( array $combination ): bool {
		return static::map( $combination )['has_v4_equivalent'];
	}

	/**
	 * Maps a combination to its V4 result or a Legacy-only marker.
	 *
	 * @param array $combination See class PHPDoc.
	 * @return array
	 */
	public static function map( array $combination ): array {
		$origin      = $combination['origin'] ?? '';
		$destination = $combination['destination'] ?? '';
		$flow        = $combination['flow'] ?? '';
		$options     = $combination['options'] ?? array();
		$input_code  = $combination['legacy_product_code'] ?? null;

		$matrix = static::matrix();
		$key    = static::options_key( $options );

		$row = $matrix[ $origin ][ $destination ][ $flow ][ $key ] ?? null;

		if ( null === $row ) {
			return array(
				'has_v4_equivalent'   => false,
				'legacy_product_code' => $input_code,
				'source_row_id'       => 0,
				'legacy_only_reason'  => self::REASON_UNKNOWN_COMBINATION,
			);
		}

		if ( null !== $input_code && $row['legacy_product_code'] !== $input_code ) {
			return array(
				'has_v4_equivalent'   => false,
				'legacy_product_code' => $input_code,
				'source_row_id'       => 0,
				'legacy_only_reason'  => self::REASON_PRODUCT_CODE_MISMATCH,
			);
		}

		// Not-yet-available codes never map to V4, even if a future matrix edit says otherwise.
		if ( in_array( $row['legacy_product_code'], self::NOT_YET_AVAILABLE_CODES, true ) ) {
			return static::legacy_result( $row['source_row_id'], $row['legacy_product_code'], self::REASON_NOT_YET_AVAILABLE );
		}

		return $row;
	}

	/**
	 * Produces a canonical, order-independent lookup key from an options array.
	 *
	 * @param string[] $options Options flags.
	 * @return string
	 */
	private static function options_key( array $options ): string {
		if ( empty( $options ) ) {
			return '(base)';
		}
		sort( $options );
		return implode( '+', $options );
	}

	/**
	 * Builds a V4-mapped result entry.
	 *
	 * @param int    $row_id             CSV row_id for traceability.
	 * @param string $code               Legacy product code.
	 * @param string $shipment_type      V4 ShipmentType value ('parcel' or 'letterbox').
	 * @param array  $services           V4 Services flags.
	 * @param array  $delivery_location  V4 DeliveryLocation data (pickup flows only).
	 * @param array  $international_data V4 InternationalShipmentData hints.
	 * @return array
	 */
	private static function v4_result(
		int $row_id,
		string $code,
		string $shipment_type,
		array $services = array(),
		array $delivery_location = array(),
		array $international_data = array()
	): array {
		return array(
			'has_v4_equivalent'         => true,
			'legacy_product_code'       => $code,
			'source_row_id'             => $row_id,
			'shipmentType'              => $shipment_type,
			'services'                  => $services,
			'deliveryLocation'          => $delivery_location,
			'internationalShipmentData' => $international_data,
		);
	}

	/**
	 * Builds a Legacy-only result entry.
	 *
	 * @param int    $row_id CSV row_id for traceability.
	 * @param string $code   Legacy product code.
	 * @param string $reason One of the REASON_* constants.
	 * @return array
	 */
	private static function legacy_result( int $row_id, string $code, string $reason ): array {
		return array(
			'has_v4_equivalent'   => false,
			'legacy_product_code' => $code,
			'source_row_id'       => $row_id,
			'legacy_only_reason'  => $reason,
		);
	}

	/**
	 * 92-row combination matrix indexed for O(1) lookup.
	 *
	 * @return array
	 */
	private static function matrix(): array {
		static $cache = null;

		if ( null !== $cache ) {
			return $cache;
		}

		$nc     = self::REASON_NEEDS_CONFIRMATION;
		$nya    = self::REASON_NOT_YET_AVAILABLE;
		$pickup = array( 'pickupLocationId' => '<from_selected_location>' );

		// International service bundles carried on InternationalShipmentData->bundle (4907/4909).
		// The V4 request carries only this flat bundle enum for international insurance —
		// there is no declared value anywhere on the block, whereas V1 sent an Amounts entry
		// (AmountType 02, currency, order subtotal) with every insured EU shipment. Whether the
		// bundles are flat-coverage tiers or still expect a declared amount is an open question
		// with PostNL, tracked as Q14 in docs/postnl-v4-migration/flip-checklist.md and a
		// pre-flip gate for the label flow.
		$untracked    = array( 'bundle' => 'untracked' );
		$track_trace  = array( 'bundle' => 'track_trace' );
		$insured      = array( 'bundle' => 'insured' );
		$insured_plus = array( 'bundle' => 'insured_plus' );

		$cache = array(
			'NL' => array(
				'NL'  => array(
					'delivery_day'  => array(
						'(base)'                         => self::v4_result( 1, '3085', 'parcel' ),
						'delivery_code_at_door+insured_shipping' => self::v4_result(
							2,
							'3085',
							'parcel',
							array(
								'deliveryConfirmation' => 'deliverycode',
								'insuredValue'         => '<order_total>',
							)
						),
						'only_home_address'              => self::v4_result( 3, '3385', 'parcel', array( 'statedAddressOnly' => true ) ),
						'return_no_answer'               => self::v4_result( 4, '3090', 'parcel', array( 'returnWhenNotHome' => true ) ),
						'signature_on_delivery'          => self::v4_result( 5, '3189', 'parcel', array( 'deliveryConfirmation' => 'signature' ) ),
						'only_home_address+return_no_answer' => self::v4_result(
							6,
							'3390',
							'parcel',
							array(
								'returnWhenNotHome' => true,
								'statedAddressOnly' => true,
							)
						),
						// As on row 9, insuredValue already covers the signature, so 3094 is that
						// plus returnWhenNotHome. Adding deliveryConfirmation is rejected: 'signature'
						// with "Insurance is not allowed for this product code", 'deliverycode' with
						// "combination not allowed for this product". Sandbox-confirmed.
						'insured_shipping+return_no_answer+signature_on_delivery' => self::v4_result(
							7,
							'3094',
							'parcel',
							array(
								'insuredValue'      => '<order_total>',
								'returnWhenNotHome' => true,
							)
						),
						'only_home_address+signature_on_delivery' => self::v4_result(
							8,
							'3089',
							'parcel',
							array(
								'deliveryConfirmation' => 'signature',
								'statedAddressOnly'    => true,
							)
						),
						// insuredValue alone is the insured signature parcel. 'signature' with an
						// insured value is rejected ("Insurance is not allowed for this product
						// code"), and 'deliverycode' is row 2's delivery-code product, whose label
						// drops the signature icon. Sandbox-confirmed.
						'insured_shipping+signature_on_delivery' => self::v4_result( 9, '3087', 'parcel', array( 'insuredValue' => '<order_total>' ) ),
						'return_no_answer+signature_on_delivery' => self::v4_result(
							10,
							'3389',
							'parcel',
							array(
								'deliveryConfirmation' => 'signature',
								'returnWhenNotHome'    => true,
							)
						),
						'only_home_address+return_no_answer+signature_on_delivery' => self::v4_result(
							11,
							'3096',
							'parcel',
							array(
								'deliveryConfirmation' => 'signature',
								'returnWhenNotHome'    => true,
								'statedAddressOnly'    => true,
							)
						),
						// labelconfirm rejects a letterbox without a deliveryWindow duration; the
						// duration is also what separates the 24h from the 48h product. Sandbox-confirmed.
						'letterbox'                      => self::v4_result( 12, '2928', 'letterbox', array( 'deliveryWindowDuration' => '24hours' ) ),
						'letterbox_48'                   => self::v4_result( 89, '2948', 'letterbox', array( 'deliveryWindowDuration' => 'non24hours' ) ),
						// Every id_check combination collapses to the bare age-check product,
						// exactly as V1 does: the 3438/3443 products already include signature
						// and are handled as stated-address home delivery, so emitting those
						// services alongside minimalAgeCheck is rejected by labelconfirm as an
						// invalid combination (and silently drops the insured value on 3443).
						// The insured 3443 rows keep insuredValue; nothing else carries over.
						'id_check'                       => self::v4_result( 13, '3438', 'parcel', array( 'minimalAgeCheck' => '18+' ) ),
						'id_check+signature_on_delivery' => self::v4_result( 14, '3438', 'parcel', array( 'minimalAgeCheck' => '18+' ) ),
						'id_check+only_home_address'     => self::v4_result( 15, '3438', 'parcel', array( 'minimalAgeCheck' => '18+' ) ),
						'id_check+only_home_address+signature_on_delivery' => self::v4_result( 16, '3438', 'parcel', array( 'minimalAgeCheck' => '18+' ) ),
						'id_check+insured_shipping'      => self::v4_result(
							17,
							'3443',
							'parcel',
							array(
								'insuredValue'    => '<order_total>',
								'minimalAgeCheck' => '18+',
							)
						),
						'id_check+insured_shipping+signature_on_delivery' => self::v4_result(
							18,
							'3443',
							'parcel',
							array(
								'insuredValue'    => '<order_total>',
								'minimalAgeCheck' => '18+',
							)
						),
						'id_check+insured_shipping+only_home_address' => self::v4_result(
							19,
							'3443',
							'parcel',
							array(
								'insuredValue'    => '<order_total>',
								'minimalAgeCheck' => '18+',
							)
						),
						'id_check+insured_shipping+only_home_address+signature_on_delivery' => self::v4_result(
							20,
							'3443',
							'parcel',
							array(
								'insuredValue'    => '<order_total>',
								'minimalAgeCheck' => '18+',
							)
						),
					),
					'pickup_points' => array(
						'(base)'                    => self::v4_result( 21, '3533', 'parcel', array(), $pickup ),
						'insured_shipping'          => self::v4_result( 22, '3534', 'parcel', array( 'insuredValue' => '<order_total>' ), $pickup ),
						// PostNL's product conversion matrix lists both age-check pickup products
						// as a DeliveryLocation plus minimalAgeCheck. Sandbox-confirmed.
						'id_check'                  => self::v4_result( 23, '3571', 'parcel', array( 'minimalAgeCheck' => '18+' ), $pickup ),
						'id_check+insured_shipping' => self::v4_result(
							24,
							'3581',
							'parcel',
							array(
								'insuredValue'    => '<order_total>',
								'minimalAgeCheck' => '18+',
							),
							$pickup
						),
					),
				),
				'BE'  => array(
					'delivery_day'  => array(
						'(base)'                           => self::v4_result( 25, '4946', 'parcel' ),
						'only_home_address'                => self::v4_result( 26, '4941', 'parcel', array( 'statedAddressOnly' => true ) ),
						'signature_on_delivery'            => self::v4_result( 27, '4912', 'parcel', array( 'deliveryConfirmation' => 'signature' ) ),
						'insured_shipping'                 => self::v4_result( 28, '4914', 'parcel', array( 'insuredValue' => '<order_total>' ) ),
						// The insured BE parcel (4914) carries signature-on-delivery implicitly, so
						// signature is never sent as a separate service; a selection of it collapses
						// to the plain insured value. stated-address-only is the one extra service it
						// accepts. track_and_trace has no V4 service: every parcel is tracked.
						'insured_shipping+track_and_trace' => self::v4_result( 29, '4914', 'parcel', array( 'insuredValue' => '<order_total>' ) ),
						'insured_shipping+signature_on_delivery' => self::v4_result( 30, '4914', 'parcel', array( 'insuredValue' => '<order_total>' ) ),
						'insured_shipping+only_home_address' => self::v4_result(
							31,
							'4914',
							'parcel',
							array(
								'insuredValue'      => '<order_total>',
								'statedAddressOnly' => true,
							)
						),
						'insured_shipping+only_home_address+signature_on_delivery' => self::v4_result(
							32,
							'4914',
							'parcel',
							array(
								'insuredValue'      => '<order_total>',
								'statedAddressOnly' => true,
							)
						),
						'insured_shipping+signature_on_delivery+track_and_trace' => self::v4_result( 33, '4914', 'parcel', array( 'insuredValue' => '<order_total>' ) ),
						'insured_shipping+only_home_address+track_and_trace' => self::v4_result(
							34,
							'4914',
							'parcel',
							array(
								'insuredValue'      => '<order_total>',
								'statedAddressOnly' => true,
							)
						),
						'insured_shipping+only_home_address+signature_on_delivery+track_and_trace' => self::v4_result(
							35,
							'4914',
							'parcel',
							array(
								'insuredValue'      => '<order_total>',
								'statedAddressOnly' => true,
							)
						),
						'mailboxpacket'                    => self::v4_result( 36, '6440', 'letterbox', array(), array(), $untracked ),
						'mailboxpacket+track_and_trace'    => self::v4_result( 37, '6972', 'letterbox', array(), array(), $track_trace ),
						'packets'                          => self::v4_result( 38, '6405', 'packet', array(), array(), $untracked ),
						'packets+track_and_trace'          => self::v4_result( 39, '6350', 'packet', array(), array(), $track_trace ),
						'insured_shipping+packets+track_and_trace' => self::v4_result( 40, '6906', 'packet', array(), array(), $insured ),
					),
					'pickup_points' => array(
						// Sandbox-confirmed; insured is rejected ("Provided services can not be combined").
						'(base)' => self::v4_result( 41, '4936', 'parcel', array(), $pickup ),
					),
				),
				'EU'  => array(
					'delivery_day'  => array(
						'(base)'                           => self::v4_result( 42, '4907', 'parcel', array(), array(), $track_trace ),
						'track_and_trace'                  => self::v4_result( 43, '4907', 'parcel', array(), array(), $track_trace ),
						'insured_shipping+track_and_trace' => self::v4_result( 44, '4907', 'parcel', array(), array(), $insured ),
						'insured_plus+track_and_trace'     => self::v4_result( 45, '4907', 'parcel', array(), array(), $insured_plus ),
						'mailboxpacket'                    => self::v4_result( 46, '6440', 'letterbox', array(), array(), $untracked ),
						'mailboxpacket+track_and_trace'    => self::v4_result( 47, '6972', 'letterbox', array(), array(), $track_trace ),
						'packets'                          => self::v4_result( 48, '6405', 'packet', array(), array(), $untracked ),
						'packets+track_and_trace'          => self::v4_result( 49, '6350', 'packet', array(), array(), $track_trace ),
						'insured_shipping+packets+track_and_trace' => self::v4_result( 50, '6906', 'packet', array(), array(), $insured ),
					),
					'pickup_points' => array(
						'(base)' => self::legacy_result( 51, '4907', $nc ),
					),
				),
				'ROW' => array(
					'delivery_day'  => array(
						'(base)'                           => self::v4_result( 52, '4909', 'parcel', array(), array(), $track_trace ),
						'track_and_trace'                  => self::v4_result( 53, '4909', 'parcel', array(), array(), $track_trace ),
						'insured_plus+track_and_trace'     => self::v4_result( 54, '4909', 'parcel', array(), array(), $insured_plus ),
						// Not a V1 matrix row: V1 resolves the "Parcel non-EU Insured" setting to the base 4909, whose option 004/015 is insured.
						'insured_shipping+track_and_trace' => self::v4_result( 90, '4909', 'parcel', array(), array(), $insured ),
						'mailboxpacket'                    => self::v4_result( 55, '6440', 'letterbox', array(), array(), $untracked ),
						'mailboxpacket+track_and_trace'    => self::v4_result( 56, '6972', 'letterbox', array(), array(), $track_trace ),
						'packets'                          => self::v4_result( 57, '6405', 'packet', array(), array(), $untracked ),
						'packets+track_and_trace'          => self::v4_result( 58, '6350', 'packet', array(), array(), $track_trace ),
						'insured_shipping+packets+track_and_trace' => self::v4_result( 59, '6906', 'packet', array(), array(), $insured ),
					),
					'pickup_points' => array(
						'(base)' => self::legacy_result( 60, '4909', $nc ),
					),
				),
			),
			'BE' => array(
				'BE'  => array(
					'delivery_day'  => array(
						'(base)'                => self::v4_result( 61, '4961', 'parcel' ),
						'only_home_address'     => self::v4_result( 62, '4960', 'parcel', array( 'statedAddressOnly' => true ) ),
						'signature_on_delivery' => self::v4_result( 63, '4963', 'parcel', array( 'deliveryConfirmation' => 'signature' ) ),
						'only_home_address+signature_on_delivery' => self::v4_result(
							64,
							'4962',
							'parcel',
							array(
								'deliveryConfirmation' => 'signature',
								'statedAddressOnly'    => true,
							)
						),
						'insured_shipping+only_home_address' => self::v4_result(
							65,
							'4965',
							'parcel',
							array(
								'insuredValue'      => '<order_total>',
								'statedAddressOnly' => true,
							)
						),
					),
					'pickup_points' => array(
						'(base)'           => self::v4_result( 66, '4880', 'parcel', array(), $pickup ),
						'insured_shipping' => self::v4_result( 67, '4878', 'parcel', array( 'insuredValue' => '<order_total>' ), $pickup ),
					),
				),
				'NL'  => array(
					'delivery_day'  => array(
						'(base)'                => self::v4_result( 68, '4890', 'parcel' ),
						'signature_on_delivery' => self::v4_result( 69, '4891', 'parcel', array( 'deliveryConfirmation' => 'signature' ) ),
						'only_home_address'     => self::v4_result( 70, '4893', 'parcel', array( 'statedAddressOnly' => true ) ),
						'only_home_address+signature_on_delivery' => self::v4_result(
							71,
							'4894',
							'parcel',
							array(
								'deliveryConfirmation' => 'signature',
								'statedAddressOnly'    => true,
							)
						),
						// Production accepts the age check alone on this product and assigns 4895.
						'id_check'              => self::v4_result( 92, '4895', 'parcel', array( 'minimalAgeCheck' => '18+' ) ),
						'id_check+only_home_address+signature_on_delivery' => self::v4_result( 72, '4895', 'parcel', array( 'minimalAgeCheck' => '18+' ) ),
						'only_home_address+return_no_answer+signature_on_delivery' => self::v4_result(
							73,
							'4896',
							'parcel',
							array(
								'deliveryConfirmation' => 'signature',
								'returnWhenNotHome'    => true,
								'statedAddressOnly'    => true,
							)
						),
						'insured_shipping+only_home_address+signature_on_delivery' => self::v4_result(
							74,
							'4897',
							'parcel',
							array(
								'deliveryConfirmation' => 'signature',
								'insuredValue'         => '<order_total>',
								'statedAddressOnly'    => true,
							)
						),
					),
					'pickup_points' => array(
						'signature_on_delivery' => self::v4_result( 75, '4898', 'parcel', array( 'deliveryConfirmation' => 'signature' ), $pickup ),
						'(base)'                => self::v4_result( 76, '4898', 'parcel', array(), $pickup ),
					),
				),
				'EU'  => array(
					'delivery_day' => array(
						'(base)'                           => self::v4_result( 77, '4907', 'parcel', array(), array(), $track_trace ),
						'track_and_trace'                  => self::v4_result( 78, '4907', 'parcel', array(), array(), $track_trace ),
						'insured_shipping+track_and_trace' => self::v4_result( 79, '4907', 'parcel', array(), array(), $insured ),
						'insured_plus+track_and_trace'     => self::v4_result( 80, '4907', 'parcel', array(), array(), $insured_plus ),
						'mailboxpacket'                    => self::v4_result( 81, '6440', 'letterbox', array(), array(), $untracked ),
						'mailboxpacket+track_and_trace'    => self::v4_result( 82, '6972', 'letterbox', array(), array(), $track_trace ),
						'packets'                          => self::v4_result( 83, '6405', 'packet', array(), array(), $untracked ),
						'packets+track_and_trace'          => self::v4_result( 84, '6350', 'packet', array(), array(), $track_trace ),
						'insured_shipping+packets+track_and_trace' => self::v4_result( 85, '6906', 'packet', array(), array(), $insured ),
					),
				),
				'ROW' => array(
					'delivery_day' => array(
						'(base)'                           => self::v4_result( 86, '4909', 'parcel', array(), array(), $track_trace ),
						'track_and_trace'                  => self::v4_result( 87, '4909', 'parcel', array(), array(), $track_trace ),
						'insured_plus+track_and_trace'     => self::v4_result( 88, '4909', 'parcel', array(), array(), $insured_plus ),
						'insured_shipping+track_and_trace' => self::v4_result( 91, '4909', 'parcel', array(), array(), $insured ),
					),
				),
			),
		);

		return $cache;
	}
}
