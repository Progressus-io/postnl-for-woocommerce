<?php
/**
 * Class Rest_API\V4\Label\Eligibility file.
 *
 * @package PostNLWooCommerce\Rest_API\V4\Label
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Rest_API\V4\Label;

use PostNLWooCommerce\Helper\Product_Mapper\V4_Mapper;
use PostNLWooCommerce\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure decision logic for whether an order is a shipment the V4 label service
 * handles — a domestic NL parcel (home or pickup point), a domestic NL letterbox
 * (mailbox parcel), an NL to BE parcel, or an EU/ROW international parcel from
 * NL/BE. Kept free of WooCommerce and
 * Order\Base so the gate — the highest-risk part of the flow — can be asserted
 * in isolation.
 *
 * @since   6.0.0
 * @package PostNLWooCommerce\Rest_API\V4\Label
 */
class Eligibility {

	/**
	 * Legacy product code of the 48h letterbox (mailbox parcel).
	 */
	const LETTERBOX_48_CODE = '2948';

	/**
	 * Reasons check() gives for an order the V4 service does not label.
	 */
	const REASON_NO_COLLO                   = 'no_collo';
	const REASON_PICKUP_WITHOUT_LOCATION    = 'pickup_without_location';
	const REASON_RETURN                     = 'return';
	const REASON_MORNING_WITHOUT_CONTACT    = 'morning_without_contact';
	const REASON_BE_DELIVERY_WINDOW         = 'be_delivery_window';
	const REASON_PICKUP_ABROAD              = 'pickup_abroad';
	const REASON_ID_CHECK_BE_TO_NL          = 'id_check_be_to_nl';
	const REASON_NO_PRODUCT                 = 'no_product';
	const REASON_AGE_CHECK_WITH_WINDOW      = 'age_check_with_window';
	const REASON_DELIVERY_CODE_WITH_MORNING = 'delivery_code_with_morning';

	/**
	 * Resolve the V4 mapper result for an order's product combination.
	 *
	 * The selected options are passed through so a service-bearing combination
	 * that keeps product 3085 (e.g. insured) resolves to a services row (or an
	 * unknown combination) and is rejected by is_eligible(), rather than
	 * silently masquerading as the base parcel.
	 *
	 * The order meta box collapses both letterbox variants onto the 'letterbox'
	 * option, so the 48h variant is only recognisable by its product code and is
	 * translated back to the matrix's 'letterbox_48' key here.
	 *
	 * @param string $origin       Origin country (store base).
	 * @param string $destination  Shipping zone (NL|BE|EU|ROW).
	 * @param bool   $is_pickup    Whether a pickup point was selected.
	 * @param array  $backend_raw  Raw backend feature flags ('yes' strings).
	 * @param string $product_code Legacy resolved product code.
	 * @return array V4_Mapper::map() result.
	 */
	public static function resolve_mapped( string $origin, string $destination, bool $is_pickup, array $backend_raw, string $product_code ): array {
		$options = array_keys( Utils::get_selected_label_features( $backend_raw ) );

		if ( self::LETTERBOX_48_CODE === $product_code ) {
			$options = array_map(
				static function ( $option ) {
					return 'letterbox' === $option ? 'letterbox_48' : $option;
				},
				$options
			);
		}

		return V4_Mapper::map(
			array(
				'origin'              => $origin,
				'destination'         => $destination,
				'flow'                => $is_pickup ? 'pickup_points' : 'delivery_day',
				'options'             => $options,
				'legacy_product_code' => $product_code,
			)
		);
	}

	/**
	 * Decide whether the collected signals describe a shipment the V4 service
	 * handles.
	 *
	 * @param array $signals Signal set assembled by Service::gather_signals(); see check().
	 * @return bool
	 */
	public static function is_eligible( array $signals ): bool {
		return '' === self::check( $signals );
	}

	/**
	 * Whether an order refused for this reason still goes to the legacy pipeline.
	 *
	 * These hand-offs wait on a decision about their V4 route. Every other reason
	 * stops the label with an error on the order.
	 *
	 * @param string $reason One of the REASON_* constants.
	 * @return bool
	 */
	public static function stays_on_legacy( string $reason ): bool {
		return in_array(
			$reason,
			array(
				self::REASON_RETURN,
				self::REASON_PICKUP_ABROAD,
				self::REASON_ID_CHECK_BE_TO_NL,
				self::REASON_BE_DELIVERY_WINDOW,
			),
			true
		);
	}

	/**
	 * Check the collected signals against what the V4 service handles: a domestic
	 * NL, NL to BE, BE to BE or NL, or EU/ROW international parcel (single- or
	 * multi-collo), a domestic NL letterbox (mailbox parcel 2928/2948), or an
	 * international packet.
	 *
	 * @param array $signals {
	 *     Signal set assembled by Service::gather_signals().
	 *
	 *     @type int    $num_labels          Collo count (>= 1).
	 *     @type bool   $is_delivery_day     A delivery-day option was selected.
	 *     @type bool   $is_pickup           A pickup point was selected.
	 *     @type string $pickup_id           PostNL location code of the selected pickup
	 *                                        point; empty when none could be resolved.
	 *     @type bool   $has_return          A return label/barcode is involved.
	 *     @type string $delivery_window     Normalised delivery-day window: 'evening',
	 *                                        'morning' or 'standard'.
	 *     @type bool   $has_contact         The receiver has an email or phone number.
	 *     @type string $origin              Origin country.
	 *     @type string $destination         Shipping zone.
	 *     @type array  $mapped              V4_Mapper::map() result.
	 * }
	 * @return string '' when V4 handles the order, otherwise one of the REASON_* constants.
	 */
	public static function check( array $signals ): string {
		// Multi-collo (num_labels > 1) is supported via multiple request items;
		// only a missing/invalid collo count is rejected here.
		if ( (int) ( $signals['num_labels'] ?? 1 ) < 1 ) {
			return self::REASON_NO_COLLO;
		}

		$is_pickup = ! empty( $signals['is_pickup'] );

		// A pickup point ships as a DeliveryLocation, which needs the location code.
		// Without one the label would silently go to the customer's home address.
		if ( $is_pickup && '' === (string) ( $signals['pickup_id'] ?? '' ) ) {
			return self::REASON_PICKUP_WITHOUT_LOCATION;
		}

		if ( ! empty( $signals['has_return'] ) ) {
			return self::REASON_RETURN;
		}

		// Evening and morning are deliveryWindow services on the same product code, so they
		// map like any parcel. Morning (characteristic 118, option 007) is PostNL's
		// "Guaranteed before 10", which labelconfirm refuses without a receiver email
		// or phone number.
		$window = (string) ( $signals['delivery_window'] ?? '' );

		if ( 'morning' === $window && empty( $signals['has_contact'] ) ) {
			return self::REASON_MORNING_WITHOUT_CONTACT;
		}

		$origin      = (string) ( $signals['origin'] ?? '' );
		$destination = (string) ( $signals['destination'] ?? '' );

		// Domestic NL, NL to BE, BE to BE or NL, or an EU/ROW international parcel from NL/BE.
		$is_domestic      = ( 'NL' === $origin && 'NL' === $destination );
		$is_cross_border  = ( 'NL' === $origin && 'BE' === $destination );
		$is_from_be       = ( 'BE' === $origin && in_array( $destination, array( 'BE', 'NL' ), true ) );
		$is_international = in_array( $origin, array( 'NL', 'BE' ), true )
			&& in_array( $destination, array( 'EU', 'ROW' ), true );

		if ( ! $is_domestic && ! $is_cross_border && ! $is_from_be && ! $is_international ) {
			return self::REASON_NO_PRODUCT;
		}

		// An evening or morning slot from a BE store has not been verified against the sandbox.
		if ( $is_from_be && in_array( $window, array( 'evening', 'morning' ), true ) ) {
			return self::REASON_BE_DELIVERY_WINDOW;
		}

		// The mapper is authoritative: for a combination it marks as having a V4
		// equivalent, its services array is the full V4 representation of every
		// selected option, so no separate product-option gate is needed. Its
		// deliveryLocation hint must agree with the order, so a pickup row never
		// ships to a home address and a home row never ships to a pickup point.
		$mapped        = $signals['mapped'] ?? array();
		$shipment_type = (string) ( $mapped['shipmentType'] ?? '' );

		// The mapper's "needs confirmation" rows are the EU and ROW pickup point and the
		// BE to NL ID check, which wait on PostNL confirming their V4 product.
		if ( empty( $mapped['has_v4_equivalent'] ) && V4_Mapper::REASON_NEEDS_CONFIRMATION === ( $mapped['legacy_only_reason'] ?? '' ) ) {
			return $is_pickup ? self::REASON_PICKUP_ABROAD : self::REASON_ID_CHECK_BE_TO_NL;
		}

		if ( empty( $mapped['has_v4_equivalent'] ) || ! empty( $mapped['deliveryLocation'] ) !== $is_pickup ) {
			return self::REASON_NO_PRODUCT;
		}

		// labelconfirm rejects the age check combined with an evening or morning window,
		// and the delivery-code product combined with a morning one.
		$services = (array) ( $mapped['services'] ?? array() );

		if ( in_array( $window, array( 'evening', 'morning' ), true ) && array_key_exists( 'minimalAgeCheck', $services ) ) {
			return self::REASON_AGE_CHECK_WITH_WINDOW;
		}

		if ( 'morning' === $window && 'deliverycode' === ( $services['deliveryConfirmation'] ?? '' ) ) {
			return self::REASON_DELIVERY_CODE_WITH_MORNING;
		}

		// Letterbox is the domestic mailbox parcel (2928/2948) or, carrying an international
		// bundle, the boxable packet (6440/6972). A packet (6405/6350/6906) only ships abroad.
		// A parcel may be domestic, NL to BE or EU/ROW international.
		$has_bundle              = ! empty( $mapped['internationalShipmentData'] );
		$is_international_packet = ! $is_domestic && $has_bundle;

		if ( 'letterbox' === $shipment_type ) {
			$fits = $is_domestic ? ! $has_bundle : $is_international_packet;
		} elseif ( 'packet' === $shipment_type ) {
			$fits = $is_international_packet;
		} else {
			$fits = 'parcel' === $shipment_type;
		}

		return $fits ? '' : self::REASON_NO_PRODUCT;
	}

	/**
	 * Resolve the mapper's service placeholders into concrete request values.
	 *
	 * The matrix stores insuredValue as the '<order_total>' placeholder — a misnomer
	 * kept for now to match V4_Mapper; the value substituted is the item subtotal, not
	 * the order total. It is replaced here with the order's insured amount. All other
	 * flags (deliveryConfirmation, statedAddressOnly, returnWhenNotHome, minimalAgeCheck,
	 * deliveryWindowDuration) pass through unchanged; the id_check rows emit minimalAgeCheck.
	 *
	 * The insured amount must remain the order item subtotal (WC_Order::get_subtotal),
	 * matching the value the legacy Shipping\Client puts in the Amounts block. Do not
	 * switch it to the order total — that would add tax/shipping and diverge from V1.
	 *
	 * @param array $mapped_services Services array from V4_Mapper::map().
	 * @param float $insured_value   Amount to insure (order item subtotal).
	 * @return array Concrete service flags for Request_Builder.
	 */
	public static function resolve_services( array $mapped_services, float $insured_value ): array {
		if ( array_key_exists( 'insuredValue', $mapped_services ) ) {
			$mapped_services['insuredValue'] = $insured_value;
		}

		return $mapped_services;
	}
}
