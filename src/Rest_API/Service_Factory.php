<?php
/**
 * Class Rest_API\Service_Factory file.
 *
 * @package PostNLWooCommerce\Rest_API
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Rest_API;

use PostNLWooCommerce\Logger;
use PostNLWooCommerce\Rest_API\Contracts\Barcode_Service_Interface;
use PostNLWooCommerce\Rest_API\Contracts\Label_Service_Interface;
use PostNLWooCommerce\Rest_API\Contracts\Pickup_Location_Service_Interface;
use PostNLWooCommerce\Rest_API\Contracts\Postcode_Check_Service_Interface;
use PostNLWooCommerce\Rest_API\Contracts\Return_Label_Service_Interface;
use PostNLWooCommerce\Rest_API\Contracts\Smart_Returns_Service_Interface;
use PostNLWooCommerce\Rest_API\Contracts\Timeframe_Service_Interface;
use PostNLWooCommerce\Rest_API\Legacy\Barcode_Service as Legacy_Barcode_Service;
use PostNLWooCommerce\Rest_API\Legacy\Checkout_Service as Legacy_Checkout_Service;
use PostNLWooCommerce\Rest_API\Legacy\Label_Service as Legacy_Label_Service;
use PostNLWooCommerce\Rest_API\Legacy\Letterbox_Service as Legacy_Letterbox_Service;
use PostNLWooCommerce\Rest_API\Legacy\Postcode_Check_Service as Legacy_Postcode_Check_Service;
use PostNLWooCommerce\Rest_API\Legacy\Return_Label_Service as Legacy_Return_Label_Service;
use PostNLWooCommerce\Rest_API\Legacy\Smart_Returns_Service as Legacy_Smart_Returns_Service;
use PostNLWooCommerce\Rest_API\SDK\Client_Factory;
use PostNLWooCommerce\Rest_API\SDK\Logger_Adapter;
use PostNLWooCommerce\Rest_API\V4\Label\Service as V4_Label_Service;
use PostNLWooCommerce\Rest_API\V4\Pickup_Location\Service as V4_Pickup_Location_Service;
use PostNLWooCommerce\Rest_API\V4\Returns\Service as V4_Returns_Service;
use PostNLWooCommerce\Rest_API\V4\Returns\Smart_Returns_Service as V4_Smart_Returns_Service;
use PostNLWooCommerce\Rest_API\V4\Timeframe\Service as V4_Timeframe_Service;
use PostNLWooCommerce\Shipping_Method\Settings;
use Psr\Log\LoggerInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Service_Factory
 *
 * Single factory that resolves the correct service implementation per flow.
 * Every method returns the Legacy service unless both of these hold:
 *   (a) a validated "New API Key" is present on the settings object, and
 *   (b) Router::sdk_enabled_for() returns true for the flow.
 *
 * With those met, a flow resolves to a V4 service registered via
 * inject_v4_service(), or to one the factory builds itself where it can:
 * label, return_label, smart_returns, timeframe and pickup_location. The
 * remaining flows (barcode, letterbox) still require injection.
 *
 * postcode_check_service() is permanently wired to Legacy because postcode_check
 * is intentionally absent from Router::SUPPORTED_FLOWS.
 *
 * The 'shipment_and_return' SUPPORTED_FLOW has no factory method yet: no service
 * wrapper or interface exists for it on this branch. The S&R method lands with
 * its interface when that flow is migrated.
 *
 * The 'checkout' SUPPORTED_FLOW is never queried directly; the checkout endpoint
 * is split here into the 'timeframe' and 'pickup_location' flows. On the legacy
 * path both are backed by the shared Legacy\Checkout_Service, whose single
 * response carries delivery days and pickup points together; on V4 they are two
 * endpoints and so two services, which Frontend\Container recombines.
 *
 * Legacy services are created lazily on first access and memoised so repeated
 * calls within a request are cheap.
 *
 * @since   5.9.9
 * @package PostNLWooCommerce\Rest_API
 */
class Service_Factory {

	/**
	 * Plugin settings instance used to detect a V4 API key.
	 * Null when no settings object is available yet (e.g. early bootstrap).
	 *
	 * @var object|null
	 */
	private $settings;

	/**
	 * V4 service instances keyed by flow name.
	 * Populated via inject_v4_service(); future SDK implementations are registered here.
	 * Also used in unit tests to inject test doubles.
	 *
	 * @var array<string, object>
	 */
	private $v4_services = array();

	/**
	 * Memoised service instances keyed by flow name (or 'checkout' for the shared
	 * Legacy\Checkout_Service used by both timeframe and pickup_location).
	 * May be pre-seeded via set_legacy_service() in unit tests to avoid
	 * instantiating Order\Base-derived classes that require WooCommerce.
	 *
	 * @var array<string, object>
	 */
	private $legacy_memos = array();

	/**
	 * Memoised self-built V4 label service.
	 *
	 * Deliberately kept out of $v4_services so that array keeps its single meaning:
	 * "a V4 service was explicitly injected for this flow".
	 *
	 * @var V4_Label_Service|null
	 */
	private $label_v4_memo = null;

	/**
	 * Memoised self-built V4 returns service.
	 *
	 * Kept out of $v4_services for the same reason as $label_v4_memo: that array
	 * means "a V4 service was explicitly injected for this flow", and giving it a
	 * second meaning is how a later predicate reading it gets a wrong answer.
	 *
	 * @var V4_Returns_Service|null
	 */
	private $return_label_v4_memo = null;

	/**
	 * Memoised self-built V4 smart-returns service.
	 *
	 * Kept out of $v4_services for the same reason as $label_v4_memo: that array
	 * means "a V4 service was explicitly injected for this flow", and giving it a
	 * second meaning is how a later predicate reading it gets a wrong answer.
	 *
	 * @var V4_Smart_Returns_Service|null
	 */
	private $smart_returns_v4_memo = null;

	/**
	 * Memoised self-built V4 timeframe service.
	 *
	 * Kept out of $v4_services for the same reason as $label_v4_memo. Memoising also
	 * keeps one SDK client — and so one response cache — across both checkout halves
	 * within a request.
	 *
	 * @var V4_Timeframe_Service|null
	 */
	private $timeframe_v4_memo = null;

	/**
	 * Memoised self-built V4 pickup-location service.
	 *
	 * Kept out of $v4_services for the same reason as $label_v4_memo.
	 *
	 * @var V4_Pickup_Location_Service|null
	 */
	private $pickup_location_v4_memo = null;

	/**
	 * Service_Factory constructor.
	 *
	 * @param object|null $settings Plugin settings instance, or null when unavailable.
	 */
	public function __construct( $settings = null ) {
		$this->settings = $settings;
	}

	/**
	 * Register a V4 service for a specific flow.
	 *
	 * Called during V4 wiring once SDK service classes exist.
	 * Also used in unit tests to inject lightweight test doubles.
	 *
	 * @param string $flow    Flow identifier (should be in Router::SUPPORTED_FLOWS).
	 * @param object $service V4 service instance implementing the flow's interface.
	 * @return void
	 */
	public function inject_v4_service( string $flow, object $service ): void {
		$this->v4_services[ $flow ] = $service;
	}

	/**
	 * Pre-seed the memoisation store with a ready-built service instance.
	 *
	 * Used exclusively in unit tests to avoid instantiating Legacy\Label_Service,
	 * Legacy\Letterbox_Service, and Legacy\Return_Label_Service, which extend
	 * Order\Base and require WooCommerce constants and Settings::get_instance()
	 * in their constructors.  Not intended for production use.
	 *
	 * @param string $flow    Flow identifier.
	 * @param object $service Service instance implementing the flow's interface.
	 * @return void
	 */
	public function set_legacy_service( string $flow, object $service ): void {
		$this->legacy_memos[ $flow ] = $service;
	}

	/**
	 * Return the barcode service for the current configuration.
	 *
	 * @return Barcode_Service_Interface
	 */
	public function barcode_service(): Barcode_Service_Interface {
		if ( $this->should_use_v4( 'barcode' ) && isset( $this->v4_services['barcode'] ) ) {
			return $this->v4_services['barcode'];
		}
		if ( ! isset( $this->legacy_memos['barcode'] ) ) {
			$this->legacy_memos['barcode'] = new Legacy_Barcode_Service();
		}
		return $this->legacy_memos['barcode'];
	}

	/**
	 * Whether the barcode is issued by the label response instead of a standalone
	 * barcode request.
	 *
	 * True whenever label_service() returns a V4 service. That service prefetches the
	 * barcodes itself for an order it hands back to the legacy pipeline.
	 *
	 * @return bool
	 *
	 * @since 6.0.0
	 */
	public function barcode_from_label(): bool {
		return $this->should_use_v4( 'label' );
	}

	/**
	 * Whether the "Label in the box" return label may be requested.
	 *
	 * PostNL dropped label in the box on V4 for NL and BE stores, keeping it on the
	 * legacy API only. So it is unavailable whenever labels run on V4, which also
	 * stops the automatic return a BE store gets on every BE>BE and BE>NL label.
	 *
	 * @return bool
	 *
	 * @since 6.0.0
	 */
	public function label_in_the_box_available(): bool {
		return ! $this->should_use_v4( 'label' );
	}

	/**
	 * Return the timeframe (delivery options) service for the current configuration.
	 *
	 * @return Timeframe_Service_Interface
	 */
	public function timeframe_service(): Timeframe_Service_Interface {
		if ( $this->should_use_v4( 'timeframe' ) ) {
			if ( isset( $this->v4_services['timeframe'] ) ) {
				return $this->v4_services['timeframe'];
			}
			$v4 = $this->build_v4_timeframe_service();
			if ( null !== $v4 ) {
				return $v4;
			}
		}
		return $this->legacy_checkout_service();
	}

	/**
	 * Return the pickup-location service for the current configuration.
	 *
	 * @return Pickup_Location_Service_Interface
	 */
	public function pickup_location_service(): Pickup_Location_Service_Interface {
		if ( $this->should_use_v4( 'pickup_location' ) ) {
			if ( isset( $this->v4_services['pickup_location'] ) ) {
				return $this->v4_services['pickup_location'];
			}
			$v4 = $this->build_v4_pickup_location_service();
			if ( null !== $v4 ) {
				return $v4;
			}
		}
		return $this->legacy_checkout_service();
	}

	/**
	 * Return the outbound shipping label service for the current configuration.
	 *
	 * @return Label_Service_Interface
	 */
	public function label_service(): Label_Service_Interface {
		if ( $this->should_use_v4( 'label' ) ) {
			// A service injected via inject_v4_service() wins; otherwise build the real V4 service.
			// The per-combination V4_Mapper gate lives inside the service, which falls back to the
			// legacy pipeline for anything outside the happy-path domestic parcel.
			if ( isset( $this->v4_services['label'] ) ) {
				return $this->v4_services['label'];
			}
			// Memoised apart from $v4_services on purpose: that array means "deliberately
			// injected".
			if ( null === $this->label_v4_memo ) {
				$logger              = $this->v4_logger();
				$this->label_v4_memo = new V4_Label_Service(
					new Client_Factory( $this->settings, $logger ),
					(string) $this->settings->get_api_key_new(),
					$logger
				);
			}
			return $this->label_v4_memo;
		}
		if ( ! isset( $this->legacy_memos['label'] ) ) {
			$this->legacy_memos['label'] = new Legacy_Label_Service();
		}
		return $this->legacy_memos['label'];
	}

	/**
	 * Return the letterbox label service for the current configuration.
	 *
	 * @return Label_Service_Interface
	 */
	public function letterbox_service(): Label_Service_Interface {
		if ( $this->should_use_v4( 'letterbox' ) && isset( $this->v4_services['letterbox'] ) ) {
			return $this->v4_services['letterbox'];
		}
		if ( ! isset( $this->legacy_memos['letterbox'] ) ) {
			$this->legacy_memos['letterbox'] = new Legacy_Letterbox_Service();
		}
		return $this->legacy_memos['letterbox'];
	}

	/**
	 * Return the return-label service for the current configuration.
	 *
	 * @return Return_Label_Service_Interface
	 */
	public function return_label_service(): Return_Label_Service_Interface {
		if ( $this->should_use_v4( 'return_label' ) ) {
			// A service injected via inject_v4_service() wins; otherwise build the real V4
			// service, which handles the NL retailPrint return and falls back to the legacy
			// pipeline for the rest.
			if ( isset( $this->v4_services['return_label'] ) ) {
				return $this->v4_services['return_label'];
			}
			// Memoised apart from $v4_services for the same reason as label_service():
			// that array means "deliberately injected".
			// Caching a self-built instance there would give the array two meanings, and
			// the next predicate written against it would silently get the wrong answer.
			if ( null === $this->return_label_v4_memo ) {
				$logger                     = $this->v4_logger();
				$this->return_label_v4_memo = new V4_Returns_Service(
					new Client_Factory( $this->settings, $logger ),
					(string) $this->settings->get_api_key_new(),
					$logger
				);
			}
			return $this->return_label_v4_memo;
		}
		if ( ! isset( $this->legacy_memos['return_label'] ) ) {
			$this->legacy_memos['return_label'] = new Legacy_Return_Label_Service();
		}
		return $this->legacy_memos['return_label'];
	}

	/**
	 * Return the postcode-check service.
	 *
	 * Always returns Legacy — postcode_check is not in Router::SUPPORTED_FLOWS
	 * and is not planned for V4 routing.
	 *
	 * @return Postcode_Check_Service_Interface
	 */
	public function postcode_check_service(): Postcode_Check_Service_Interface {
		if ( ! isset( $this->legacy_memos['postcode_check'] ) ) {
			$this->legacy_memos['postcode_check'] = new Legacy_Postcode_Check_Service();
		}
		return $this->legacy_memos['postcode_check'];
	}

	/**
	 * Return the smart-returns service for the current configuration.
	 *
	 * @return Smart_Returns_Service_Interface
	 */
	public function smart_returns_service(): Smart_Returns_Service_Interface {
		if ( $this->should_use_v4( 'smart_returns' ) ) {
			// A service injected via inject_v4_service() wins; otherwise build the real V4
			// service, which handles the NL and BE retailPrint Smart Return and falls back to the
			// legacy pipeline for the rest.
			if ( isset( $this->v4_services['smart_returns'] ) ) {
				return $this->v4_services['smart_returns'];
			}
			// Memoised apart from $v4_services for the same reason as label_service():
			// that array means "deliberately injected".
			// Caching a self-built instance there would give the array two meanings, and
			// the next predicate written against it would silently get the wrong answer.
			if ( null === $this->smart_returns_v4_memo ) {
				$logger                      = $this->v4_logger();
				$this->smart_returns_v4_memo = new V4_Smart_Returns_Service(
					new Client_Factory( $this->settings, $logger ),
					(string) $this->settings->get_api_key_new(),
					$logger
				);
			}
			return $this->smart_returns_v4_memo;
		}
		if ( ! isset( $this->legacy_memos['smart_returns'] ) ) {
			$this->legacy_memos['smart_returns'] = new Legacy_Smart_Returns_Service();
		}
		return $this->legacy_memos['smart_returns'];
	}

	/**
	 * Build the V4 timeframe service, or null when this factory cannot.
	 *
	 * Unlike the label and returns services, the V4 checkout services type-hint the
	 * concrete Settings because they read a dozen shipping settings to build their
	 * requests. A factory handed anything else therefore falls back to Legacy rather
	 * than fatalling on the type. In production both call sites (Frontend\Container
	 * and Order\Base) pass Settings::get_instance(), so the guard never trips there.
	 *
	 * @return V4_Timeframe_Service|null
	 *
	 * @since 6.0.0
	 */
	private function build_v4_timeframe_service(): ?V4_Timeframe_Service {
		if ( ! $this->settings instanceof Settings ) {
			return null;
		}

		if ( null === $this->timeframe_v4_memo ) {
			$logger                  = $this->v4_logger();
			$this->timeframe_v4_memo = new V4_Timeframe_Service(
				new Client_Factory( $this->settings, $logger ),
				$this->settings,
				(string) $this->settings->get_api_key_new(),
				(int) $this->settings->get_number_delivery_days(),
				$logger
			);
		}

		return $this->timeframe_v4_memo;
	}

	/**
	 * Build the V4 pickup-location service, or null when this factory cannot.
	 *
	 * Same Settings type constraint as build_v4_timeframe_service().
	 *
	 * @return V4_Pickup_Location_Service|null
	 *
	 * @since 6.0.0
	 */
	private function build_v4_pickup_location_service(): ?V4_Pickup_Location_Service {
		if ( ! $this->settings instanceof Settings ) {
			return null;
		}

		if ( null === $this->pickup_location_v4_memo ) {
			$logger                        = $this->v4_logger();
			$this->pickup_location_v4_memo = new V4_Pickup_Location_Service(
				new Client_Factory( $this->settings, $logger ),
				$this->settings,
				(string) $this->settings->get_api_key_new(),
				(int) $this->settings->get_number_pickup_points(),
				$logger
			);
		}

		return $this->pickup_location_v4_memo;
	}

	/**
	 * Return the shared Legacy\Checkout_Service instance.
	 *
	 * Both timeframe_service() and pickup_location_service() delegate here because
	 * the PostNL checkout endpoint returns delivery options and pickup locations in
	 * a single response — one service instance covers both flows.
	 *
	 * @return Legacy_Checkout_Service
	 */
	private function legacy_checkout_service(): Legacy_Checkout_Service {
		if ( ! isset( $this->legacy_memos['checkout'] ) ) {
			$this->legacy_memos['checkout'] = new Legacy_Checkout_Service();
		}
		return $this->legacy_memos['checkout'];
	}

	/**
	 * Build the PSR-3 logger the V4 services and the SDK transport report through.
	 *
	 * Equivalent to Main::get_logger() wrapped in a Logger_Adapter — the wiring the
	 * V4 services document — but built from the settings object this factory was
	 * handed rather than reaching back for the Settings singleton, so the factory
	 * has a single source of settings.
	 *
	 * Only called from a branch has_v4_key() already guarded, so $this->settings is
	 * never null here.
	 *
	 * @return LoggerInterface
	 */
	private function v4_logger(): LoggerInterface {
		return new Logger_Adapter( new Logger( (bool) $this->settings->is_logging_enabled() ) );
	}

	/**
	 * Return whether V4 routing should be used for the given flow.
	 *
	 * Short-circuits on the key check so Router (and its filter) is never consulted
	 * when no V4 key is configured.
	 *
	 * Deferred by design: product-coded flows (barcode, label, letterbox,
	 * return_label, smart_returns) must additionally gate on
	 * V4_Mapper::has_v4_equivalent(...). That gate needs a resolved product
	 * combination, which only exists once each flow builds its request, so it is
	 * wired in alongside the V4 services that need it.
	 *
	 * @param string $flow Flow identifier.
	 * @return bool
	 */
	private function should_use_v4( string $flow ): bool {
		return $this->has_v4_key() && static::sdk_available() && Router::sdk_enabled_for( $flow );
	}

	/**
	 * Whether a flow runs on V4 for the current configuration.
	 *
	 * Lets callers outside the factory, such as the order screen and the settings
	 * form, offer what only V4 supports without reaching into the routing rules.
	 *
	 * @param string $flow Flow identifier, e.g. 'smart_returns'.
	 * @return bool
	 *
	 * @since 6.0.0
	 */
	public function uses_v4_for( string $flow ): bool {
		return $this->should_use_v4( $flow );
	}

	/**
	 * Whether the PostNL PHP SDK is actually installed and loadable.
	 *
	 * The SDK is a `require` dependency, but a build can still ship a `vendor/`
	 * without it (an older release zip, a manual copy, a stale autoloader). Without
	 * this guard, a site that has an API key and a flow flag on but no bundled SDK
	 * would pass has_v4_key(), route to a V4 service, and then fatal with
	 * "Class ...\\MultipleServicesTimeframeRequest not found" the moment a flow builds
	 * its SDK request. Checking a core SDK class here keeps such a site on the Legacy
	 * path instead, so a missing SDK degrades to legacy rather than crashing checkout.
	 *
	 * ClientBuilder is the entry point every V4 service reaches through Client_Factory,
	 * so its absence means no V4 flow can work. `::class` only resolves the name at
	 * compile time (it never loads the class), so this is safe when the SDK is absent.
	 *
	 * @return bool
	 */
	protected static function sdk_available(): bool {
		return class_exists( \Postnl\Sdk\Client\ClientBuilder::class );
	}

	/**
	 * Return whether a validated V4-capable API key is available on the settings object.
	 *
	 * The V4-capable key is the separate "New API Key" field, not the original key.
	 * It only becomes usable once a save-time validation call has confirmed it, so an
	 * entered-but-unvalidated key must never route traffic to V4.
	 *
	 * get_effective_api_key() is deliberately not used here: it answers "which key do
	 * we send" and falls back to the original key, so it is never empty and would
	 * report a V4 key on every site.
	 *
	 * Returns false when: no settings object was injected; the settings object does not
	 * yet expose the new-key accessors (that field ships in its own in-progress PR); the
	 * key is empty or whitespace-only; or the entered key has not passed validation.
	 *
	 * @return bool
	 */
	private function has_v4_key(): bool {
		if ( null === $this->settings ) {
			return false;
		}
		if ( ! method_exists( $this->settings, 'get_api_key_new' )
			|| ! method_exists( $this->settings, 'is_api_key_new_validated' ) ) {
			return false;
		}

		$key = $this->settings->get_api_key_new();

		if ( ! is_string( $key ) || '' === trim( $key ) ) {
			return false;
		}

		return true === $this->settings->is_api_key_new_validated();
	}
}
