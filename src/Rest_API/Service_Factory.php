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
use PostNLWooCommerce\Rest_API\Legacy\Postcode_Check_Service as Legacy_Postcode_Check_Service;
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
 * Resolves the service for each flow. Labels, returns, Smart Returns and the
 * checkout lookups run on V4 only, and only with a validated API key: without
 * one, asking for any of them throws the add-key error, and callers that should
 * stay quiet (the checkouts, the Smart Returns button) check has_validated_key()
 * first.
 *
 * Two flows still have a non-V4 service. The postcode check is the one PostNL
 * API without a V4 version, so it stays on the Checkout PostalcodeCheck API. The
 * barcode service is kept for the return barcode helpers in Order\Base, which no
 * label flow calls anymore: V4 issues the barcode on the label call.
 *
 * The checkout endpoint is split into the 'timeframe' and 'pickup_location'
 * services, which Frontend\Container recombines.
 *
 * Services are created lazily on first access and memoised so repeated calls
 * within a request are cheap.
 *
 * @since   5.9.9
 * @package PostNLWooCommerce\Rest_API
 */
class Service_Factory {

	/**
	 * Plugin settings instance used to read the API key.
	 * Null when no settings object is available yet (e.g. early bootstrap).
	 *
	 * @var object|null
	 */
	private $settings;

	/**
	 * V4 service instances keyed by flow name, registered via inject_v4_service().
	 * Used in tests to inject test doubles.
	 *
	 * @var array<string, object>
	 */
	private $v4_services = array();

	/**
	 * Memoised non-V4 service instances keyed by flow name ('barcode' and
	 * 'postcode_check'). May be pre-seeded via set_legacy_service() in unit tests.
	 *
	 * @var array<string, object>
	 */
	private $legacy_memos = array();

	/**
	 * Memoised self-built V4 services keyed by flow name.
	 *
	 * Kept apart from $v4_services so that array keeps its single meaning:
	 * "a V4 service was explicitly injected for this flow".
	 *
	 * @var array<string, object>
	 */
	private $v4_memos = array();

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
	 * Used in tests to inject lightweight test doubles.
	 *
	 * @param string $flow    Flow identifier, e.g. 'label'.
	 * @param object $service V4 service instance implementing the flow's interface.
	 * @return void
	 */
	public function inject_v4_service( string $flow, object $service ): void {
		$this->v4_services[ $flow ] = $service;
	}

	/**
	 * Pre-seed the memoisation store for the barcode or postcode-check service.
	 *
	 * Used in unit tests to avoid instantiating services that need WooCommerce.
	 * Not intended for production use.
	 *
	 * @param string $flow    'barcode' or 'postcode_check'.
	 * @param object $service Service instance implementing the flow's interface.
	 * @return void
	 */
	public function set_legacy_service( string $flow, object $service ): void {
		$this->legacy_memos[ $flow ] = $service;
	}

	/**
	 * Add-key error shown when a label, return or Smart Return is asked for
	 * without a validated API key.
	 *
	 * @return string
	 *
	 * @since 6.0.0
	 */
	public static function missing_key_message(): string {
		return __( 'To create labels, add your PostNL API key in WooCommerce > Settings > Shipping > PostNL.', 'postnl-for-woocommerce' );
	}

	/**
	 * Whether a validated API key is available, which every V4 flow needs.
	 *
	 * The key is the "API Key" field for the current environment. It only counts
	 * once a save-time validation call has confirmed it, so an entered but
	 * unvalidated key never reaches PostNL.
	 *
	 * Returns false when: no settings object was injected; it does not expose the
	 * key accessors; the key is empty or whitespace-only; or the key has not passed
	 * validation.
	 *
	 * @return bool
	 *
	 * @since 6.0.0
	 */
	public function has_validated_key(): bool {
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

	/**
	 * Return the barcode service.
	 *
	 * Used only by the standalone barcode helpers in Order\Base; a V4 label
	 * carries its own barcode.
	 *
	 * @return Barcode_Service_Interface
	 */
	public function barcode_service(): Barcode_Service_Interface {
		if ( isset( $this->v4_services['barcode'] ) ) {
			return $this->v4_services['barcode'];
		}

		if ( ! isset( $this->legacy_memos['barcode'] ) ) {
			$this->legacy_memos['barcode'] = new Legacy_Barcode_Service();
		}

		return $this->legacy_memos['barcode'];
	}

	/**
	 * Return the timeframe (delivery options) service.
	 *
	 * @return Timeframe_Service_Interface
	 *
	 * @throws \Exception Without a validated API key.
	 */
	public function timeframe_service(): Timeframe_Service_Interface {
		$this->require_v4();

		if ( isset( $this->v4_services['timeframe'] ) ) {
			return $this->v4_services['timeframe'];
		}

		if ( ! isset( $this->v4_memos['timeframe'] ) ) {
			$logger                      = $this->v4_logger();
			$this->v4_memos['timeframe'] = new V4_Timeframe_Service(
				new Client_Factory( $this->settings, $logger ),
				$this->checkout_settings(),
				(string) $this->settings->get_api_key_new(),
				(int) $this->settings->get_number_delivery_days(),
				$logger
			);
		}

		return $this->v4_memos['timeframe'];
	}

	/**
	 * Return the pickup-location service.
	 *
	 * @return Pickup_Location_Service_Interface
	 *
	 * @throws \Exception Without a validated API key.
	 */
	public function pickup_location_service(): Pickup_Location_Service_Interface {
		$this->require_v4();

		if ( isset( $this->v4_services['pickup_location'] ) ) {
			return $this->v4_services['pickup_location'];
		}

		if ( ! isset( $this->v4_memos['pickup_location'] ) ) {
			$logger                            = $this->v4_logger();
			$this->v4_memos['pickup_location'] = new V4_Pickup_Location_Service(
				new Client_Factory( $this->settings, $logger ),
				$this->checkout_settings(),
				(string) $this->settings->get_api_key_new(),
				(int) $this->settings->get_number_pickup_points(),
				$logger
			);
		}

		return $this->v4_memos['pickup_location'];
	}

	/**
	 * Return the outbound shipping label service.
	 *
	 * @return Label_Service_Interface
	 *
	 * @throws \Exception Without a validated API key.
	 */
	public function label_service(): Label_Service_Interface {
		$this->require_v4();

		if ( isset( $this->v4_services['label'] ) ) {
			return $this->v4_services['label'];
		}

		if ( ! isset( $this->v4_memos['label'] ) ) {
			$logger                  = $this->v4_logger();
			$this->v4_memos['label'] = new V4_Label_Service(
				new Client_Factory( $this->settings, $logger ),
				(string) $this->settings->get_api_key_new(),
				$logger
			);
		}

		return $this->v4_memos['label'];
	}

	/**
	 * Return the return-label service.
	 *
	 * @return Return_Label_Service_Interface
	 *
	 * @throws \Exception Without a validated API key.
	 */
	public function return_label_service(): Return_Label_Service_Interface {
		$this->require_v4();

		if ( isset( $this->v4_services['return_label'] ) ) {
			return $this->v4_services['return_label'];
		}

		if ( ! isset( $this->v4_memos['return_label'] ) ) {
			$logger                         = $this->v4_logger();
			$this->v4_memos['return_label'] = new V4_Returns_Service(
				new Client_Factory( $this->settings, $logger ),
				(string) $this->settings->get_api_key_new(),
				$logger
			);
		}

		return $this->v4_memos['return_label'];
	}

	/**
	 * Return the postcode-check service.
	 *
	 * The Checkout PostalcodeCheck API has no V4 version yet, so this is the one
	 * flow that stays on the current API. It sends the validated API key only.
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
	 * Return the smart-returns service.
	 *
	 * @return Smart_Returns_Service_Interface
	 *
	 * @throws \Exception Without a validated API key.
	 */
	public function smart_returns_service(): Smart_Returns_Service_Interface {
		$this->require_v4();

		if ( isset( $this->v4_services['smart_returns'] ) ) {
			return $this->v4_services['smart_returns'];
		}

		if ( ! isset( $this->v4_memos['smart_returns'] ) ) {
			$logger                          = $this->v4_logger();
			$this->v4_memos['smart_returns'] = new V4_Smart_Returns_Service(
				new Client_Factory( $this->settings, $logger ),
				(string) $this->settings->get_api_key_new(),
				$logger
			);
		}

		return $this->v4_memos['smart_returns'];
	}

	/**
	 * Throw unless a V4 flow can run: a validated API key and a loadable SDK.
	 *
	 * @return void
	 *
	 * @throws \Exception The add-key error without a validated API key, or a build
	 *                    error when the SDK is missing from the installed plugin.
	 */
	private function require_v4(): void {
		if ( ! $this->has_validated_key() ) {
			throw new \Exception( esc_html( self::missing_key_message() ) );
		}

		if ( ! static::sdk_available() ) {
			throw new \Exception( esc_html__( 'The PostNL plugin is missing files it needs to connect to PostNL. Reinstall the plugin.', 'postnl-for-woocommerce' ) );
		}
	}

	/**
	 * The settings object the V4 checkout services need.
	 *
	 * Unlike the label and returns services, they type-hint the concrete Settings
	 * because they read a dozen shipping settings to build their requests. In
	 * production every caller passes Settings::get_instance().
	 *
	 * @return Settings
	 *
	 * @throws \LogicException When the factory was built with another settings object.
	 */
	private function checkout_settings(): Settings {
		if ( ! $this->settings instanceof Settings ) {
			throw new \LogicException( 'The V4 checkout services need the plugin Settings object.' );
		}

		return $this->settings;
	}

	/**
	 * Build the PSR-3 logger the V4 services and the SDK transport report through.
	 *
	 * Equivalent to Main::get_logger() wrapped in a Logger_Adapter, but built from
	 * the settings object this factory was handed rather than reaching back for the
	 * Settings singleton, so the factory has a single source of settings.
	 *
	 * Only called after require_v4(), so $this->settings is never null here.
	 *
	 * @return LoggerInterface
	 */
	private function v4_logger(): LoggerInterface {
		return new Logger_Adapter( new Logger( (bool) $this->settings->is_logging_enabled() ) );
	}

	/**
	 * Whether the PostNL PHP SDK is actually installed and loadable.
	 *
	 * The SDK is a `require` dependency, but a build can still ship a `vendor/`
	 * without it (an older release zip, a manual copy, a stale autoloader). Without
	 * this guard such a site would fatal with "Class ... not found" the moment a
	 * flow builds its SDK request. `::class` only resolves the name at compile time
	 * (it never loads the class), so this is safe when the SDK is absent.
	 *
	 * @return bool
	 */
	protected static function sdk_available(): bool {
		return class_exists( \Postnl\Sdk\Client\ClientBuilder::class );
	}
}
