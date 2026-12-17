<?php
/**
 * Unit tests for V4_Mapper.
 *
 * @package PostNLWooCommerce\Tests\Unit\Helper\Product_Mapper
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Unit\Helper\Product_Mapper;

use Postnl\Sdk\Enums\Payload\DeliveryConfirmation;
use Postnl\Sdk\Enums\Payload\DeliveryWindowDuration;
use Postnl\Sdk\Enums\Payload\MinimalAgeCheck;
use PostNLWooCommerce\Helper\Product_Mapper\V1_Mapper;
use PostNLWooCommerce\Helper\Product_Mapper\V4_Mapper;
use PostNLWooCommerce\Tests\UnitTestCase;

/**
 * Exhaustive tests for V4_Mapper, driven by the 92-row combination matrix.
 *
 * Coverage:
 *  - Total row count = 92 (from provider data and from runtime calls)
 *  - has_v4_equivalent true  count = 90 (provider + runtime)
 *  - has_v4_equivalent false count = 2 (provider + runtime)
 *  - All v4_mapped rows: expected shipmentType / services / deliveryLocation / internationalShipmentData
 *  - All legacy_only rows: reason = not_yet_available_in_v4
 *  - All needs_confirmation rows: reason = needs_confirmation
 *  - NOT_YET_AVAILABLE_CODES contains all 8 required codes (incl. absent 1175, 3574, 4983)
 *  - Unknown combinations return reason = unknown_combination
 *  - Optional legacy_product_code validation (REASON_PRODUCT_CODE_MISMATCH)
 *  - No silent gaps: every V1_Mapper::products_data() combination maps to a V4 shape or an
 *    explicit Legacy-only reason, never REASON_UNKNOWN_COMBINATION
 *  - SDK bundle gap marker and the load-bearing not-yet-available guard
 *
 * Source: PostNL Product Overview documentation; rows 1-89 mirror V1_Mapper::products_data(); rows 90-91 cover the non-EU insured setting V1 resolves to its base product; row 92 is the BE to NL age check alone.
 *
 * @covers \PostNLWooCommerce\Helper\Product_Mapper\V4_Mapper
 */
class V4_MapperTest extends UnitTestCase {

	// =========================================================================
	// Structural / count assertions (provider-based)
	// =========================================================================

	/**
	 * @testdox combination_matrix_provider() covers exactly 92 rows
	 */
	public function test_total_covered_rows(): void {
		$this->assertCount( 92, self::combination_matrix_provider() );
	}

	/**
	 * @testdox Provider expected data: has_v4_equivalent true count = 90
	 */
	public function test_provider_v4_equivalent_true_count(): void {
		$count = 0;
		foreach ( self::combination_matrix_provider() as $row ) {
			if ( true === $row[1]['has_v4_equivalent'] ) {
				$count++;
			}
		}
		$this->assertSame( 90, $count, 'Exactly 90 rows must be marked has_v4_equivalent=true.' );
	}

	/**
	 * @testdox Provider expected data: has_v4_equivalent false count = 2
	 */
	public function test_provider_v4_equivalent_false_count(): void {
		$count = 0;
		foreach ( self::combination_matrix_provider() as $row ) {
			if ( false === $row[1]['has_v4_equivalent'] ) {
				$count++;
			}
		}
		$this->assertSame( 2, $count, 'Exactly 2 rows must be marked has_v4_equivalent=false.' );
	}

	// =========================================================================
	// Runtime count assertions (calls actual V4_Mapper::has_v4_equivalent())
	// =========================================================================

	/**
	 * @testdox Runtime: V4_Mapper::has_v4_equivalent() returns true for exactly 90 provider inputs
	 */
	public function test_runtime_v4_equivalent_true_count(): void {
		$count = 0;
		foreach ( self::combination_matrix_provider() as $row ) {
			if ( V4_Mapper::has_v4_equivalent( $row[0] ) ) {
				$count++;
			}
		}
		$this->assertSame( 90, $count );
	}

	/**
	 * @testdox Runtime: V4_Mapper::has_v4_equivalent() returns false for exactly 2 provider inputs
	 */
	public function test_runtime_v4_equivalent_false_count(): void {
		$count = 0;
		foreach ( self::combination_matrix_provider() as $row ) {
			if ( ! V4_Mapper::has_v4_equivalent( $row[0] ) ) {
				$count++;
			}
		}
		$this->assertSame( 2, $count );
	}

	// =========================================================================
	// NOT_YET_AVAILABLE_CODES constant
	// =========================================================================

	/**
	 * @testdox NOT_YET_AVAILABLE_CODES contains exactly 3 entries
	 */
	public function test_not_yet_available_codes_count(): void {
		$this->assertCount( 3, V4_Mapper::NOT_YET_AVAILABLE_CODES );
	}

	/**
	 * @testdox Absent codes 1175, 3574, 4983 (no V1 matrix entry) are blocked via NOT_YET_AVAILABLE_CODES
	 */
	public function test_absent_not_yet_available_codes_1175_3574_4983(): void {
		foreach ( array( '1175', '3574', '4983' ) as $code ) {
			$this->assertContains( $code, V4_Mapper::NOT_YET_AVAILABLE_CODES );
		}
	}

	// =========================================================================
	// Unknown combination
	// =========================================================================

	/**
	 * @testdox Unknown option returns false with reason unknown_combination
	 */
	public function test_unknown_combination_returns_false_with_explicit_reason(): void {
		$result = V4_Mapper::map(
			array(
				'origin'      => 'NL',
				'destination' => 'NL',
				'flow'        => 'delivery_day',
				'options'     => array( 'completely_unknown_option' ),
			)
		);

		$this->assertFalse( $result['has_v4_equivalent'] );
		$this->assertSame( V4_Mapper::REASON_UNKNOWN_COMBINATION, $result['legacy_only_reason'] );
		$this->assertNull( $result['legacy_product_code'] );
	}

	/**
	 * @testdox Unknown origin returns false with reason unknown_combination
	 */
	public function test_unknown_origin_returns_explicit_result(): void {
		$result = V4_Mapper::map(
			array(
				'origin'      => 'DE',
				'destination' => 'NL',
				'flow'        => 'delivery_day',
				'options'     => array(),
			)
		);

		$this->assertFalse( $result['has_v4_equivalent'] );
		$this->assertSame( V4_Mapper::REASON_UNKNOWN_COMBINATION, $result['legacy_only_reason'] );
	}

	/**
	 * @testdox Empty combination array returns false with reason unknown_combination
	 */
	public function test_empty_combination_returns_explicit_result(): void {
		$result = V4_Mapper::map( array() );

		$this->assertFalse( $result['has_v4_equivalent'] );
		$this->assertSame( V4_Mapper::REASON_UNKNOWN_COMBINATION, $result['legacy_only_reason'] );
	}

	// =========================================================================
	// Optional legacy_product_code validation
	// =========================================================================

	/**
	 * @testdox Matching legacy_product_code on a v4_mapped row returns the V4 result unchanged
	 */
	public function test_matching_product_code_on_v4_row_returns_v4_result(): void {
		$result = V4_Mapper::map(
			array(
				'origin'              => 'NL',
				'destination'         => 'NL',
				'flow'                => 'delivery_day',
				'options'             => array( 'signature_on_delivery' ),
				'legacy_product_code' => '3189',
			)
		);

		$this->assertTrue( $result['has_v4_equivalent'] );
		$this->assertSame( '3189', $result['legacy_product_code'] );
		$this->assertSame( 'signature', $result['services']['deliveryConfirmation'] );
	}

	/**
	 * @testdox Non-matching legacy_product_code on a v4_mapped row returns product_code_mismatch
	 */
	public function test_mismatched_product_code_on_v4_row_returns_mismatch(): void {
		$result = V4_Mapper::map(
			array(
				'origin'              => 'NL',
				'destination'         => 'NL',
				'flow'                => 'delivery_day',
				'options'             => array( 'signature_on_delivery' ),
				'legacy_product_code' => '9999',
			)
		);

		$this->assertFalse( $result['has_v4_equivalent'] );
		$this->assertSame( V4_Mapper::REASON_PRODUCT_CODE_MISMATCH, $result['legacy_only_reason'] );
		$this->assertSame( '9999', $result['legacy_product_code'] );
		$this->assertSame( 0, $result['source_row_id'] );
	}

	/**
	 * @testdox Matching legacy_product_code on a legacy-only row returns the legacy result unchanged
	 */
	public function test_matching_product_code_on_legacy_row_returns_legacy_result(): void {
		$result = V4_Mapper::map(
			array(
				'origin'              => 'NL',
				'destination'         => 'EU',
				'flow'                => 'pickup_points',
				'options'             => array(),
				'legacy_product_code' => '4907',
			)
		);

		$this->assertFalse( $result['has_v4_equivalent'] );
		$this->assertSame( V4_Mapper::REASON_NEEDS_CONFIRMATION, $result['legacy_only_reason'] );
		$this->assertSame( '4907', $result['legacy_product_code'] );
	}

	/**
	 * @testdox BE to NL ID check (row 72) maps to V4 with only minimalAgeCheck 18+
	 */
	public function test_be_to_nl_id_check_maps_to_age_check_only(): void {
		$result = V4_Mapper::map(
			array(
				'origin'              => 'BE',
				'destination'         => 'NL',
				'flow'                => 'delivery_day',
				'options'             => array( 'id_check', 'only_home_address', 'signature_on_delivery' ),
				'legacy_product_code' => '4895',
			)
		);

		$this->assertTrue( $result['has_v4_equivalent'] );
		$this->assertSame( '4895', $result['legacy_product_code'] );
		$this->assertSame( array( 'minimalAgeCheck' => '18+' ), $result['services'] );
	}

	/**
	 * @testdox Non-matching legacy_product_code on a legacy-only row returns product_code_mismatch
	 */
	public function test_mismatched_product_code_on_legacy_row_returns_mismatch(): void {
		$result = V4_Mapper::map(
			array(
				'origin'              => 'NL',
				'destination'         => 'NL',
				'flow'                => 'pickup_points',
				'options'             => array( 'id_check' ),
				'legacy_product_code' => '9999',
			)
		);

		$this->assertFalse( $result['has_v4_equivalent'] );
		$this->assertSame( V4_Mapper::REASON_PRODUCT_CODE_MISMATCH, $result['legacy_only_reason'] );
		$this->assertSame( '9999', $result['legacy_product_code'] );
	}

	/**
	 * @testdox Unknown combination with legacy_product_code returns unknown_combination (not mismatch)
	 */
	public function test_unknown_combination_with_code_returns_unknown_combination(): void {
		$result = V4_Mapper::map(
			array(
				'origin'              => 'NL',
				'destination'         => 'NL',
				'flow'                => 'delivery_day',
				'options'             => array( 'completely_unknown_option' ),
				'legacy_product_code' => '3085',
			)
		);

		$this->assertFalse( $result['has_v4_equivalent'] );
		$this->assertSame( V4_Mapper::REASON_UNKNOWN_COMBINATION, $result['legacy_only_reason'] );
		$this->assertSame( '3085', $result['legacy_product_code'] );
	}

	/**
	 * @testdox No legacy_product_code in combination falls through to normal map result
	 */
	public function test_no_product_code_in_combination_does_not_trigger_mismatch(): void {
		$result = V4_Mapper::map(
			array(
				'origin'      => 'NL',
				'destination' => 'NL',
				'flow'        => 'delivery_day',
				'options'     => array( 'signature_on_delivery' ),
			)
		);

		$this->assertTrue( $result['has_v4_equivalent'] );
		$this->assertArrayNotHasKey( 'legacy_only_reason', $result );
	}

	// =========================================================================
	// has_v4_equivalent() delegation spot-checks
	// =========================================================================

	/**
	 * @testdox has_v4_equivalent() returns true for a known v4_mapped combination
	 */
	public function test_has_v4_equivalent_returns_true_for_v4_mapped(): void {
		$this->assertTrue(
			V4_Mapper::has_v4_equivalent(
				array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'signature_on_delivery' ) )
			)
		);
	}

	/**
	 * @testdox has_v4_equivalent() returns false for an unknown combination
	 */
	public function test_has_v4_equivalent_returns_false_for_unknown_combination(): void {
		$this->assertFalse(
			V4_Mapper::has_v4_equivalent(
				array( 'origin' => 'BE', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'letterbox' ) )
			)
		);
	}

	/**
	 * @testdox has_v4_equivalent() returns false for a needs_confirmation combination
	 */
	public function test_has_v4_equivalent_returns_false_for_needs_confirmation(): void {
		$this->assertFalse(
			V4_Mapper::has_v4_equivalent(
				array( 'origin' => 'NL', 'destination' => 'ROW', 'flow' => 'pickup_points', 'options' => array() )
			)
		);
	}

	// =========================================================================
	// No silent gaps — derived from V1_Mapper::products_data()
	// =========================================================================

	/**
	 * Flattens V1_Mapper::products_data() into V4_Mapper combination inputs.
	 *
	 * @return array<array{origin:string,destination:string,flow:string,options:array}>
	 */
	private static function v1_combinations(): array {
		$combinations = array();
		foreach ( V1_Mapper::products_data() as $origin => $destinations ) {
			foreach ( $destinations as $destination => $flows ) {
				foreach ( $flows as $flow => $entries ) {
					foreach ( $entries as $entry ) {
						$combinations[] = array(
							'origin'      => $origin,
							'destination' => $destination,
							'flow'        => $flow,
							'options'     => $entry['combination'],
						);
					}
				}
			}
		}
		return $combinations;
	}

	/**
	 * @testdox V1_Mapper::products_data() flattens to exactly 90 combinations (binds V1 source to matrix)
	 */
	public function test_v1_products_data_covers_90_combinations(): void {
		$this->assertCount( 90, self::v1_combinations() );
	}

	/**
	 * @testdox No silent gaps: every V1 combination maps to a V4 shape or an explicit Legacy-only reason
	 */
	public function test_every_v1_combination_maps_without_silent_gaps(): void {
		$allowed_legacy = array(
			V4_Mapper::REASON_NEEDS_CONFIRMATION,
			V4_Mapper::REASON_NOT_YET_AVAILABLE,
		);

		foreach ( self::v1_combinations() as $combination ) {
			$result = V4_Mapper::map( $combination );
			$label  = sprintf(
				'%s→%s/%s [%s]',
				$combination['origin'],
				$combination['destination'],
				$combination['flow'],
				implode( ',', $combination['options'] ) ?: '(base)'
			);

			if ( $result['has_v4_equivalent'] ) {
				$this->assertArrayNotHasKey( 'legacy_only_reason', $result, "Unexpected legacy reason for {$label}" );
				continue;
			}

			$this->assertNotSame(
				V4_Mapper::REASON_UNKNOWN_COMBINATION,
				$result['legacy_only_reason'],
				"V1 combination resolved to unknown_combination (silent gap): {$label}"
			);
			$this->assertContains(
				$result['legacy_only_reason'],
				$allowed_legacy,
				"Unexpected legacy reason for {$label}"
			);
		}
	}

	// =========================================================================
	// SDK bundle gap marker + load-bearing not-yet-available guard
	// =========================================================================

	/**
	 * @testdox SDK_SERVICES_BUNDLE_GAP marker is present and stable so the deferral can't be silently dropped
	 */
	public function test_sdk_services_bundle_gap_marker_is_present(): void {
		$this->assertTrue( defined( V4_Mapper::class . '::SDK_SERVICES_BUNDLE_GAP' ) );
		$this->assertSame( 'sdk_v4_services_dto_missing_bundle_property', V4_Mapper::SDK_SERVICES_BUNDLE_GAP );
	}

	/**
	 * @testdox The service bundle is carried on internationalShipmentData, never on services (the SDK gap is honoured)
	 */
	public function test_bundle_never_emitted_on_services(): void {
		foreach ( self::combination_matrix_provider() as $name => $row ) {
			$result = V4_Mapper::map( $row[0] );
			if ( ! $result['has_v4_equivalent'] ) {
				continue;
			}
			$this->assertArrayNotHasKey( 'bundle', $result['services'], "services.bundle must not be emitted ({$name})" );
		}
	}

	/**
	 * @testdox EU/ROW parcels (4907/4909) and packets map to V4 with a bundle; international pickup stays Legacy-only
	 */
	public function test_international_parcels_map_to_v4_with_bundle(): void {
		$parcel_codes = array( '4907', '4909' );
		$packet_types = array(
			'6440' => 'letterbox',
			'6972' => 'letterbox',
			'6405' => 'packet',
			'6350' => 'packet',
			'6906' => 'packet',
		);

		foreach ( self::v1_combinations() as $combination ) {
			if ( ! in_array( $combination['destination'], array( 'EU', 'ROW' ), true ) ) {
				continue;
			}

			$result = V4_Mapper::map( $combination );
			$label  = sprintf( '%s→%s [%s]', $combination['origin'], $combination['destination'], implode( ',', $combination['options'] ) ?: '(base)' );

			$is_parcel = 'delivery_day' === $combination['flow'] && in_array( $result['legacy_product_code'], $parcel_codes, true );
			$is_packet = isset( $packet_types[ $result['legacy_product_code'] ] );

			if ( $is_packet ) {
				$this->assertTrue( $result['has_v4_equivalent'], "Packet must map to V4: {$label}" );
				$this->assertSame( $packet_types[ $result['legacy_product_code'] ], $result['shipmentType'], $label );
				$this->assertContains( $result['internationalShipmentData']['bundle'] ?? '', array( 'untracked', 'track_trace', 'insured' ), $label );
			} elseif ( $is_parcel ) {
				$this->assertTrue( $result['has_v4_equivalent'], "International parcel must map to V4: {$label}" );
				$this->assertSame( 'parcel', $result['shipmentType'], $label );
				$this->assertArrayHasKey( 'bundle', $result['internationalShipmentData'], "International parcel must carry a bundle: {$label}" );
				$this->assertContains( $result['internationalShipmentData']['bundle'], array( 'track_trace', 'insured', 'insured_plus' ), $label );
			} else {
				$this->assertFalse( $result['has_v4_equivalent'], "International pickup must stay Legacy-only: {$label}" );
			}
		}
	}

	/**
	 * @testdox No combination that maps to V4 resolves to a NOT_YET_AVAILABLE code
	 */
	public function test_no_v4_row_carries_a_not_yet_available_code(): void {
		foreach ( self::v1_combinations() as $combination ) {
			$result = V4_Mapper::map( $combination );
			if ( $result['has_v4_equivalent'] ) {
				$this->assertNotContains( $result['legacy_product_code'], V4_Mapper::NOT_YET_AVAILABLE_CODES );
			}
		}
	}

	// =========================================================================
	// Per-row assertions (data provider — all 92 rows)
	// =========================================================================

	/**
	 * @dataProvider combination_matrix_provider
	 * @testdox [row $source_row_id] map() returns expected shape
	 */
	public function test_map_returns_expected_shape( array $input, array $expected ): void {
		$result = V4_Mapper::map( $input );

		$label = sprintf(
			'[row %d] %s→%s/%s [%s]',
			$expected['source_row_id'],
			$input['origin'],
			$input['destination'],
			$input['flow'],
			implode( ', ', $input['options'] ) ?: '(base)'
		);

		$this->assertSame( $expected['has_v4_equivalent'], $result['has_v4_equivalent'], "has_v4_equivalent mismatch for {$label}" );
		$this->assertSame( $expected['legacy_product_code'], $result['legacy_product_code'], "legacy_product_code mismatch for {$label}" );
		$this->assertSame( $expected['source_row_id'], $result['source_row_id'], "source_row_id mismatch for {$label}" );

		if ( $expected['has_v4_equivalent'] ) {
			$this->assertSame( $expected['shipmentType'], $result['shipmentType'], "shipmentType mismatch for {$label}" );
			$this->assertSame( $expected['services'], $result['services'], "services mismatch for {$label}" );
			$this->assertSame( $expected['deliveryLocation'], $result['deliveryLocation'], "deliveryLocation mismatch for {$label}" );
			$this->assertSame( $expected['internationalShipmentData'], $result['internationalShipmentData'], "internationalShipmentData mismatch for {$label}" );
		} else {
			$this->assertSame( $expected['legacy_only_reason'], $result['legacy_only_reason'], "legacy_only_reason mismatch for {$label}" );
		}
	}

	// =========================================================================
	// Data provider — all 92 rows
	// =========================================================================

	/**
	 * All 90 combinations mirroring V1_Mapper::products_data().
	 *
	 * Format: [ input_combination, expected_result_fields ]
	 * Options are in V1_Mapper natural order to verify options_key() normalises via sort().
	 *
	 * @return array<string, array{array, array}>
	 */
	public static function combination_matrix_provider(): array {
		$nc  = V4_Mapper::REASON_NEEDS_CONFIRMATION;
		$nya = V4_Mapper::REASON_NOT_YET_AVAILABLE;
		$pickup = array( 'pickupLocationId' => '<from_selected_location>' );

		$track_trace  = array( 'bundle' => 'track_trace' );
		$insured      = array( 'bundle' => 'insured' );
		$untracked    = array( 'bundle' => 'untracked' );
		$insured_plus = array( 'bundle' => 'insured_plus' );

		$v4 = static function (
			int $row_id,
			string $code,
			string $shipment_type,
			array $services = array(),
			array $delivery_location = array(),
			array $international_data = array()
		): array {
			return array(
				'has_v4_equivalent'        => true,
				'legacy_product_code'      => $code,
				'source_row_id'            => $row_id,
				'shipmentType'             => $shipment_type,
				'services'                 => $services,
				'deliveryLocation'         => $delivery_location,
				'internationalShipmentData' => $international_data,
			);
		};

		$leg = static function ( int $row_id, string $code, string $reason ): array {
			return array(
				'has_v4_equivalent'   => false,
				'legacy_product_code' => $code,
				'source_row_id'       => $row_id,
				'legacy_only_reason'  => $reason,
			);
		};

		return array(

			// -----------------------------------------------------------------
			// NL → NL / delivery_day  (20 rows)
			// -----------------------------------------------------------------

			'NL→NL/dd row 1: (base)'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array() ),
					$v4( 1, '3085', 'parcel' ),
				),
			'NL→NL/dd row 2: [delivery_code_at_door,insured_shipping]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'delivery_code_at_door', 'insured_shipping' ) ),
					$v4( 2, '3085', 'parcel', array( 'deliveryConfirmation' => 'deliverycode', 'insuredValue' => '<order_total>' ) ),
				),
			'NL→NL/dd row 3: [only_home_address]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'only_home_address' ) ),
					$v4( 3, '3385', 'parcel', array( 'statedAddressOnly' => true ) ),
				),
			'NL→NL/dd row 4: [return_no_answer]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'return_no_answer' ) ),
					$v4( 4, '3090', 'parcel', array( 'returnWhenNotHome' => true ) ),
				),
			'NL→NL/dd row 5: [signature_on_delivery]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'signature_on_delivery' ) ),
					$v4( 5, '3189', 'parcel', array( 'deliveryConfirmation' => 'signature' ) ),
				),
			'NL→NL/dd row 6: [return_no_answer,only_home_address]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'return_no_answer', 'only_home_address' ) ),
					$v4( 6, '3390', 'parcel', array( 'returnWhenNotHome' => true, 'statedAddressOnly' => true ) ),
				),
			'NL→NL/dd row 7: [signature_on_delivery,insured_shipping,return_no_answer]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'signature_on_delivery', 'insured_shipping', 'return_no_answer' ) ),
					$v4( 7, '3094', 'parcel', array( 'insuredValue' => '<order_total>', 'returnWhenNotHome' => true ) ),
				),
			'NL→NL/dd row 8: [signature_on_delivery,only_home_address]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'signature_on_delivery', 'only_home_address' ) ),
					$v4( 8, '3089', 'parcel', array( 'deliveryConfirmation' => 'signature', 'statedAddressOnly' => true ) ),
				),
			'NL→NL/dd row 9: [insured_shipping,signature_on_delivery]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'insured_shipping', 'signature_on_delivery' ) ),
					$v4( 9, '3087', 'parcel', array( 'insuredValue' => '<order_total>' ) ),
				),
			'NL→NL/dd row 10: [signature_on_delivery,return_no_answer]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'signature_on_delivery', 'return_no_answer' ) ),
					$v4( 10, '3389', 'parcel', array( 'deliveryConfirmation' => 'signature', 'returnWhenNotHome' => true ) ),
				),
			'NL→NL/dd row 11: [signature_on_delivery,only_home_address,return_no_answer]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'signature_on_delivery', 'only_home_address', 'return_no_answer' ) ),
					$v4( 11, '3096', 'parcel', array( 'deliveryConfirmation' => 'signature', 'returnWhenNotHome' => true, 'statedAddressOnly' => true ) ),
				),
			'NL→NL/dd row 12: [letterbox]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'letterbox' ) ),
					$v4( 12, '2928', 'letterbox', array( 'deliveryWindowDuration' => '24hours' ) ),
				),
			'NL→NL/dd row 89: [letterbox_48]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'letterbox_48' ) ),
					$v4( 89, '2948', 'letterbox', array( 'deliveryWindowDuration' => 'non24hours' ) ),
				),
			'NL→NL/dd row 13: [id_check] 18+'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'id_check' ) ),
					$v4( 13, '3438', 'parcel', array( 'minimalAgeCheck' => '18+' ) ),
				),
			'NL→NL/dd row 14: [id_check,signature_on_delivery] 18+'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'id_check', 'signature_on_delivery' ) ),
					$v4( 14, '3438', 'parcel', array( 'minimalAgeCheck' => '18+' ) ),
				),
			'NL→NL/dd row 15: [id_check,only_home_address] 18+'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'id_check', 'only_home_address' ) ),
					$v4( 15, '3438', 'parcel', array( 'minimalAgeCheck' => '18+' ) ),
				),
			'NL→NL/dd row 16: [id_check,only_home_address,signature_on_delivery] 18+'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'id_check', 'only_home_address', 'signature_on_delivery' ) ),
					$v4( 16, '3438', 'parcel', array( 'minimalAgeCheck' => '18+' ) ),
				),
			'NL→NL/dd row 17: [id_check,insured_shipping] 18+'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'id_check', 'insured_shipping' ) ),
					$v4( 17, '3443', 'parcel', array( 'insuredValue' => '<order_total>', 'minimalAgeCheck' => '18+' ) ),
				),
			'NL→NL/dd row 18: [id_check,insured_shipping,signature_on_delivery] 18+'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'id_check', 'insured_shipping', 'signature_on_delivery' ) ),
					$v4( 18, '3443', 'parcel', array( 'insuredValue' => '<order_total>', 'minimalAgeCheck' => '18+' ) ),
				),
			'NL→NL/dd row 19: [id_check,insured_shipping,only_home_address] 18+'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'id_check', 'insured_shipping', 'only_home_address' ) ),
					$v4( 19, '3443', 'parcel', array( 'insuredValue' => '<order_total>', 'minimalAgeCheck' => '18+' ) ),
				),
			'NL→NL/dd row 20: [id_check,insured_shipping,only_home_address,signature_on_delivery] 18+'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'id_check', 'insured_shipping', 'only_home_address', 'signature_on_delivery' ) ),
					$v4( 20, '3443', 'parcel', array( 'insuredValue' => '<order_total>', 'minimalAgeCheck' => '18+' ) ),
				),

			// -----------------------------------------------------------------
			// NL → NL / pickup_points  (4 rows)
			// -----------------------------------------------------------------

			'NL→NL/pp row 21: (base)'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'pickup_points', 'options' => array() ),
					$v4( 21, '3533', 'parcel', array(), $pickup ),
				),
			'NL→NL/pp row 22: [insured_shipping]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'pickup_points', 'options' => array( 'insured_shipping' ) ),
					$v4( 22, '3534', 'parcel', array( 'insuredValue' => '<order_total>' ), $pickup ),
				),
			'NL→NL/pp row 23: [id_check] 18+'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'pickup_points', 'options' => array( 'id_check' ) ),
					$v4( 23, '3571', 'parcel', array( 'minimalAgeCheck' => '18+' ), $pickup ),
				),
			'NL→NL/pp row 24: [id_check,insured_shipping] 18+'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'NL', 'flow' => 'pickup_points', 'options' => array( 'id_check', 'insured_shipping' ) ),
					$v4( 24, '3581', 'parcel', array( 'insuredValue' => '<order_total>', 'minimalAgeCheck' => '18+' ), $pickup ),
				),

			// -----------------------------------------------------------------
			// NL → BE / delivery_day  (16 rows)
			// -----------------------------------------------------------------

			'NL→BE/dd row 25: (base)'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array() ),
					$v4( 25, '4946', 'parcel' ),
				),
			'NL→BE/dd row 26: [only_home_address]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'only_home_address' ) ),
					$v4( 26, '4941', 'parcel', array( 'statedAddressOnly' => true ) ),
				),
			'NL→BE/dd row 27: [signature_on_delivery]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'signature_on_delivery' ) ),
					$v4( 27, '4912', 'parcel', array( 'deliveryConfirmation' => 'signature' ) ),
				),
			'NL→BE/dd row 28: [insured_shipping]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'insured_shipping' ) ),
					$v4( 28, '4914', 'parcel', array( 'insuredValue' => '<order_total>' ) ),
				),
			'NL→BE/dd row 29: [insured_shipping,track_and_trace]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'insured_shipping', 'track_and_trace' ) ),
					$v4( 29, '4914', 'parcel', array( 'insuredValue' => '<order_total>' ) ),
				),
			'NL→BE/dd row 30: [insured_shipping,signature_on_delivery]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'insured_shipping', 'signature_on_delivery' ) ),
					$v4( 30, '4914', 'parcel', array( 'insuredValue' => '<order_total>' ) ),
				),
			'NL→BE/dd row 31: [insured_shipping,only_home_address]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'insured_shipping', 'only_home_address' ) ),
					$v4( 31, '4914', 'parcel', array( 'insuredValue' => '<order_total>', 'statedAddressOnly' => true ) ),
				),
			'NL→BE/dd row 32: [insured_shipping,signature_on_delivery,only_home_address]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'insured_shipping', 'signature_on_delivery', 'only_home_address' ) ),
					$v4( 32, '4914', 'parcel', array( 'insuredValue' => '<order_total>', 'statedAddressOnly' => true ) ),
				),
			'NL→BE/dd row 33: [insured_shipping,track_and_trace,signature_on_delivery]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'insured_shipping', 'track_and_trace', 'signature_on_delivery' ) ),
					$v4( 33, '4914', 'parcel', array( 'insuredValue' => '<order_total>' ) ),
				),
			'NL→BE/dd row 34: [insured_shipping,track_and_trace,only_home_address]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'insured_shipping', 'track_and_trace', 'only_home_address' ) ),
					$v4( 34, '4914', 'parcel', array( 'insuredValue' => '<order_total>', 'statedAddressOnly' => true ) ),
				),
			'NL→BE/dd row 35: [insured_shipping,track_and_trace,signature_on_delivery,only_home_address]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'insured_shipping', 'track_and_trace', 'signature_on_delivery', 'only_home_address' ) ),
					$v4( 35, '4914', 'parcel', array( 'insuredValue' => '<order_total>', 'statedAddressOnly' => true ) ),
				),
			'NL→BE/dd row 36: [mailboxpacket] needs_confirmation'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'mailboxpacket' ) ),
					$v4( 36, '6440', 'letterbox', array(), array(), $untracked ),
				),
			'NL→BE/dd row 37: [mailboxpacket,track_and_trace] needs_confirmation'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'mailboxpacket', 'track_and_trace' ) ),
					$v4( 37, '6972', 'letterbox', array(), array(), $track_trace ),
				),
			'NL→BE/dd row 38: [packets] needs_confirmation'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'packets' ) ),
					$v4( 38, '6405', 'packet', array(), array(), $untracked ),
				),
			'NL→BE/dd row 39: [packets,track_and_trace] needs_confirmation'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'packets', 'track_and_trace' ) ),
					$v4( 39, '6350', 'packet', array(), array(), $track_trace ),
				),
			'NL→BE/dd row 40: [packets,track_and_trace,insured_shipping] needs_confirmation'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'packets', 'track_and_trace', 'insured_shipping' ) ),
					$v4( 40, '6906', 'packet', array(), array(), $insured ),
				),

			// -----------------------------------------------------------------
			// NL → BE / pickup_points  (1 row)
			// -----------------------------------------------------------------

			'NL→BE/pp row 41: (base)'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'BE', 'flow' => 'pickup_points', 'options' => array() ),
					$v4( 41, '4936', 'parcel', array(), $pickup ),
				),

			// -----------------------------------------------------------------
			// NL → EU / delivery_day  (9 rows — 4 parcel v4, 5 packet/mailbox legacy)
			// -----------------------------------------------------------------

			'NL→EU/dd row 42: (base)'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array() ),
					$v4( 42, '4907', 'parcel', array(), array(), $track_trace ),
				),
			'NL→EU/dd row 43: [track_and_trace]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace' ) ),
					$v4( 43, '4907', 'parcel', array(), array(), $track_trace ),
				),
			'NL→EU/dd row 44: [track_and_trace,insured_shipping]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'insured_shipping' ) ),
					$v4( 44, '4907', 'parcel', array(), array(), $insured ),
				),
			'NL→EU/dd row 45: [track_and_trace,insured_plus]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'insured_plus' ) ),
					$v4( 45, '4907', 'parcel', array(), array(), $insured_plus ),
				),
			'NL→EU/dd row 46: [mailboxpacket]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'mailboxpacket' ) ),
					$v4( 46, '6440', 'letterbox', array(), array(), $untracked ),
				),
			'NL→EU/dd row 47: [track_and_trace,mailboxpacket]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'mailboxpacket' ) ),
					$v4( 47, '6972', 'letterbox', array(), array(), $track_trace ),
				),
			'NL→EU/dd row 48: [packets]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'packets' ) ),
					$v4( 48, '6405', 'packet', array(), array(), $untracked ),
				),
			'NL→EU/dd row 49: [track_and_trace,packets]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'packets' ) ),
					$v4( 49, '6350', 'packet', array(), array(), $track_trace ),
				),
			'NL→EU/dd row 50: [track_and_trace,packets,insured_shipping]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'packets', 'insured_shipping' ) ),
					$v4( 50, '6906', 'packet', array(), array(), $insured ),
				),

			// -----------------------------------------------------------------
			// NL → EU / pickup_points  (1 row)
			// -----------------------------------------------------------------

			'NL→EU/pp row 51: (base)'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'EU', 'flow' => 'pickup_points', 'options' => array() ),
					$leg( 51, '4907', $nc ),
				),

			// -----------------------------------------------------------------
			// NL → ROW / delivery_day  (8 rows — 3 parcel v4, 5 packet/mailbox legacy)
			// -----------------------------------------------------------------

			'NL→ROW/dd row 52: (base)'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'ROW', 'flow' => 'delivery_day', 'options' => array() ),
					$v4( 52, '4909', 'parcel', array(), array(), $track_trace ),
				),
			'NL→ROW/dd row 53: [track_and_trace]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'ROW', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace' ) ),
					$v4( 53, '4909', 'parcel', array(), array(), $track_trace ),
				),
			'NL→ROW/dd row 54: [track_and_trace,insured_plus]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'ROW', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'insured_plus' ) ),
					$v4( 54, '4909', 'parcel', array(), array(), $insured_plus ),
				),
			'NL→ROW/dd row 90: [track_and_trace,insured_shipping]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'ROW', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'insured_shipping' ) ),
					$v4( 90, '4909', 'parcel', array(), array(), $insured ),
				),
			'NL→ROW/dd row 55: [mailboxpacket]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'ROW', 'flow' => 'delivery_day', 'options' => array( 'mailboxpacket' ) ),
					$v4( 55, '6440', 'letterbox', array(), array(), $untracked ),
				),
			'NL→ROW/dd row 56: [track_and_trace,mailboxpacket]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'ROW', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'mailboxpacket' ) ),
					$v4( 56, '6972', 'letterbox', array(), array(), $track_trace ),
				),
			'NL→ROW/dd row 57: [packets]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'ROW', 'flow' => 'delivery_day', 'options' => array( 'packets' ) ),
					$v4( 57, '6405', 'packet', array(), array(), $untracked ),
				),
			'NL→ROW/dd row 58: [track_and_trace,packets]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'ROW', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'packets' ) ),
					$v4( 58, '6350', 'packet', array(), array(), $track_trace ),
				),
			'NL→ROW/dd row 59: [track_and_trace,packets,insured_shipping]'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'ROW', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'packets', 'insured_shipping' ) ),
					$v4( 59, '6906', 'packet', array(), array(), $insured ),
				),

			// -----------------------------------------------------------------
			// NL → ROW / pickup_points  (1 row)
			// -----------------------------------------------------------------

			'NL→ROW/pp row 60: (base)'
				=> array(
					array( 'origin' => 'NL', 'destination' => 'ROW', 'flow' => 'pickup_points', 'options' => array() ),
					$leg( 60, '4909', $nc ),
				),

			// -----------------------------------------------------------------
			// BE → BE / delivery_day  (5 rows — all not_yet_available)
			// -----------------------------------------------------------------

			'BE→BE/dd row 61: (base)'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array() ),
					$v4( 61, '4961', 'parcel' ),
				),
			'BE→BE/dd row 62: [only_home_address]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'only_home_address' ) ),
					$v4( 62, '4960', 'parcel', array( 'statedAddressOnly' => true ) ),
				),
			'BE→BE/dd row 63: [signature_on_delivery]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'signature_on_delivery' ) ),
					$v4( 63, '4963', 'parcel', array( 'deliveryConfirmation' => 'signature' ) ),
				),
			'BE→BE/dd row 64: [signature_on_delivery,only_home_address]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'signature_on_delivery', 'only_home_address' ) ),
					$v4(
						64,
						'4962',
						'parcel',
						array(
							'deliveryConfirmation' => 'signature',
							'statedAddressOnly'    => true,
						)
					),
				),
			'BE→BE/dd row 65: [insured_shipping,only_home_address]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'BE', 'flow' => 'delivery_day', 'options' => array( 'insured_shipping', 'only_home_address' ) ),
					$v4(
						65,
						'4965',
						'parcel',
						array(
							'insuredValue'      => '<order_total>',
							'statedAddressOnly' => true,
						)
					),
				),

			// -----------------------------------------------------------------
			// BE → BE / pickup_points  (2 rows — v4_mapped)
			// -----------------------------------------------------------------

			'BE→BE/pp row 66: (base)'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'BE', 'flow' => 'pickup_points', 'options' => array() ),
					$v4( 66, '4880', 'parcel', array(), $pickup ),
				),
			'BE→BE/pp row 67: [insured_shipping]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'BE', 'flow' => 'pickup_points', 'options' => array( 'insured_shipping' ) ),
					$v4( 67, '4878', 'parcel', array( 'insuredValue' => '<order_total>' ), $pickup ),
				),

			// -----------------------------------------------------------------
			// BE → NL / delivery_day  (8 rows)
			// -----------------------------------------------------------------

			'BE→NL/dd row 68: (base)'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array() ),
					$v4( 68, '4890', 'parcel' ),
				),
			'BE→NL/dd row 69: [signature_on_delivery]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'signature_on_delivery' ) ),
					$v4( 69, '4891', 'parcel', array( 'deliveryConfirmation' => 'signature' ) ),
				),
			'BE→NL/dd row 70: [only_home_address]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'only_home_address' ) ),
					$v4( 70, '4893', 'parcel', array( 'statedAddressOnly' => true ) ),
				),
			'BE→NL/dd row 71: [signature_on_delivery,only_home_address]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'signature_on_delivery', 'only_home_address' ) ),
					$v4( 71, '4894', 'parcel', array( 'deliveryConfirmation' => 'signature', 'statedAddressOnly' => true ) ),
				),
			'BE→NL/dd row 92: [id_check]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'id_check' ) ),
					$v4( 92, '4895', 'parcel', array( 'minimalAgeCheck' => '18+' ) ),
				),
			'BE→NL/dd row 72: [id_check,signature_on_delivery,only_home_address]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'id_check', 'signature_on_delivery', 'only_home_address' ) ),
					$v4( 72, '4895', 'parcel', array( 'minimalAgeCheck' => '18+' ) ),
				),
			'BE→NL/dd row 73: [signature_on_delivery,only_home_address,return_no_answer]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'signature_on_delivery', 'only_home_address', 'return_no_answer' ) ),
					$v4( 73, '4896', 'parcel', array( 'deliveryConfirmation' => 'signature', 'returnWhenNotHome' => true, 'statedAddressOnly' => true ) ),
				),
			'BE→NL/dd row 74: [signature_on_delivery,only_home_address,insured_shipping]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'NL', 'flow' => 'delivery_day', 'options' => array( 'signature_on_delivery', 'only_home_address', 'insured_shipping' ) ),
					$v4( 74, '4897', 'parcel', array( 'deliveryConfirmation' => 'signature', 'insuredValue' => '<order_total>', 'statedAddressOnly' => true ) ),
				),

			// -----------------------------------------------------------------
			// BE → NL / pickup_points  (2 rows — v4_mapped)
			// -----------------------------------------------------------------

			'BE→NL/pp row 75: [signature_on_delivery]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'NL', 'flow' => 'pickup_points', 'options' => array( 'signature_on_delivery' ) ),
					$v4( 75, '4898', 'parcel', array( 'deliveryConfirmation' => 'signature' ), $pickup ),
				),
			'BE→NL/pp row 76: (base)'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'NL', 'flow' => 'pickup_points', 'options' => array() ),
					$v4( 76, '4898', 'parcel', array(), $pickup ),
				),

			// -----------------------------------------------------------------
			// BE → EU / delivery_day  (9 rows — 4 parcel v4, 5 packet/mailbox legacy)
			// -----------------------------------------------------------------

			'BE→EU/dd row 77: (base)'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array() ),
					$v4( 77, '4907', 'parcel', array(), array(), $track_trace ),
				),
			'BE→EU/dd row 78: [track_and_trace]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace' ) ),
					$v4( 78, '4907', 'parcel', array(), array(), $track_trace ),
				),
			'BE→EU/dd row 79: [track_and_trace,insured_shipping]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'insured_shipping' ) ),
					$v4( 79, '4907', 'parcel', array(), array(), $insured ),
				),
			'BE→EU/dd row 80: [track_and_trace,insured_plus]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'insured_plus' ) ),
					$v4( 80, '4907', 'parcel', array(), array(), $insured_plus ),
				),
			'BE→EU/dd row 81: [mailboxpacket]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'mailboxpacket' ) ),
					$v4( 81, '6440', 'letterbox', array(), array(), $untracked ),
				),
			'BE→EU/dd row 82: [track_and_trace,mailboxpacket]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'mailboxpacket' ) ),
					$v4( 82, '6972', 'letterbox', array(), array(), $track_trace ),
				),
			'BE→EU/dd row 83: [packets]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'packets' ) ),
					$v4( 83, '6405', 'packet', array(), array(), $untracked ),
				),
			'BE→EU/dd row 84: [track_and_trace,packets]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'packets' ) ),
					$v4( 84, '6350', 'packet', array(), array(), $track_trace ),
				),
			'BE→EU/dd row 85: [track_and_trace,packets,insured_shipping]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'EU', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'packets', 'insured_shipping' ) ),
					$v4( 85, '6906', 'packet', array(), array(), $insured ),
				),

			// -----------------------------------------------------------------
			// BE → ROW / delivery_day  (3 rows — all parcel v4)
			// -----------------------------------------------------------------

			'BE→ROW/dd row 86: (base)'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'ROW', 'flow' => 'delivery_day', 'options' => array() ),
					$v4( 86, '4909', 'parcel', array(), array(), $track_trace ),
				),
			'BE→ROW/dd row 87: [track_and_trace]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'ROW', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace' ) ),
					$v4( 87, '4909', 'parcel', array(), array(), $track_trace ),
				),
			'BE→ROW/dd row 88: [track_and_trace,insured_plus]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'ROW', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'insured_plus' ) ),
					$v4( 88, '4909', 'parcel', array(), array(), $insured_plus ),
				),
			'BE→ROW/dd row 91: [track_and_trace,insured_shipping]'
				=> array(
					array( 'origin' => 'BE', 'destination' => 'ROW', 'flow' => 'delivery_day', 'options' => array( 'track_and_trace', 'insured_shipping' ) ),
					$v4( 91, '4909', 'parcel', array(), array(), $insured ),
				),

		);
		// Total: NL→NL 21+4 + NL→BE 16+1 + NL→EU 9+1 + NL→ROW 8+1
		//      + BE→BE 5+2  + BE→NL 8+2  + BE→EU 9   + BE→ROW 3 = 90
		//      (NL→NL delivery_day includes row 89 letterbox_48)
	}

	/**
	 * @testdox Every service string the matrix emits is a value the SDK enum accepts
	 *
	 * Request_Builder resolves these strings with DeliveryConfirmation::tryFrom(),
	 * MinimalAgeCheck::tryFrom() and DeliveryWindowDuration::tryFrom(), which return
	 * null for anything unrecognised. A null
	 * there does not raise anything: if it is the row's only service the whole Services
	 * block is dropped and the parcel ships without the service the customer paid for.
	 *
	 * The literals live in V4_Mapper and are hand-copied into two test files, with
	 * nothing pointing at the enum that defines them. This is the one assertion that
	 * fails loudly if the matrix and the SDK ever drift apart -- on a typo here, or on
	 * an SDK bump that renames a case.
	 */
	public function test_matrix_service_strings_are_valid_sdk_enum_values(): void {
		$checked = 0;

		foreach ( self::combination_matrix_provider() as $name => $row ) {
			$services = V4_Mapper::map( $row[0] )['services'] ?? array();

			if ( isset( $services['deliveryConfirmation'] ) ) {
				$value = $services['deliveryConfirmation'];
				$this->assertNotNull(
					DeliveryConfirmation::tryFrom( (string) $value ),
					"Row '{$name}' emits deliveryConfirmation '{$value}', which DeliveryConfirmation does not accept."
				);
				$checked++;
			}

			if ( isset( $services['minimalAgeCheck'] ) ) {
				$value = $services['minimalAgeCheck'];
				$this->assertNotNull(
					MinimalAgeCheck::tryFrom( (string) $value ),
					"Row '{$name}' emits minimalAgeCheck '{$value}', which MinimalAgeCheck does not accept."
				);
				$checked++;
			}

			if ( isset( $services['deliveryWindowDuration'] ) ) {
				$value = $services['deliveryWindowDuration'];
				$this->assertNotNull(
					DeliveryWindowDuration::tryFrom( (string) $value ),
					"Row '{$name}' emits deliveryWindowDuration '{$value}', which DeliveryWindowDuration does not accept."
				);
				$checked++;
			}
		}

		$this->assertGreaterThan(
			0,
			$checked,
			'No service strings were checked at all -- the matrix or the provider changed shape and this test stopped testing anything.'
		);
	}

	/**
	 * @testdox Exactly the ten NL→NL id_check rows and the BE→NL rows 72 and 92 map to V4 with minimalAgeCheck 18+
	 *
	 * Codes 3438 and 3443 were reclassified from needs_confirmation to V4 after a sandbox
	 * probe confirmed labelconfirm accepts minimalAgeCheck 18+ alongside signature and an
	 * insured value; the pickup codes 3571 and 3581 followed once the same check was
	 * accepted on a DeliveryLocation. BE→NL row 72 (4895) followed once production accepted it, and row 92 (the age check alone) once a BE store's 18+ orders got it automatically. Pinning the exact set means promoting or dropping
	 * an ID Check row is a deliberate, visible test edit rather than a silent behaviour change.
	 */
	public function test_id_check_rows_emit_minimal_age_check(): void {
		$emitting = array();

		foreach ( self::combination_matrix_provider() as $name => $row ) {
			$result   = V4_Mapper::map( $row[0] );
			$services = $result['services'] ?? array();

			if ( isset( $services['minimalAgeCheck'] ) ) {
				$this->assertTrue( $result['has_v4_equivalent'], "Row '{$name}' emits minimalAgeCheck but is not a V4 result." );
				$this->assertSame( '18+', $services['minimalAgeCheck'], "Row '{$name}' must emit minimalAgeCheck 18+." );
				$emitting[] = $name;
			}
		}

		$this->assertCount( 12, $emitting, 'Exactly the ten NL→NL id_check rows and BE→NL rows 72 and 92 must emit minimalAgeCheck.' );
	}
}
