<?php
/**
 * Unit tests for Service_Factory.
 *
 * @package PostNLWooCommerce\Tests\Rest_API
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Rest_API;

use Brain\Monkey\Functions;
use PostNLWooCommerce\Rest_API\Contracts\Barcode_Service_Interface;
use PostNLWooCommerce\Rest_API\Contracts\Pickup_Location_Service_Interface;
use PostNLWooCommerce\Rest_API\Contracts\Postcode_Check_Service_Interface;
use PostNLWooCommerce\Rest_API\Contracts\Timeframe_Service_Interface;
use PostNLWooCommerce\Rest_API\Legacy\Barcode_Service as Legacy_Barcode_Service;
use PostNLWooCommerce\Rest_API\Legacy\Postcode_Check_Service as Legacy_Postcode_Check_Service;
use PostNLWooCommerce\Rest_API\Service_Factory;
use PostNLWooCommerce\Rest_API\V4\Label\Service as V4_Label_Service;
use PostNLWooCommerce\Rest_API\V4\Pickup_Location\Service as V4_Pickup_Location_Service;
use PostNLWooCommerce\Rest_API\V4\Returns\Service as V4_Returns_Service;
use PostNLWooCommerce\Rest_API\V4\Returns\Smart_Returns_Service as V4_Smart_Returns_Service;
use PostNLWooCommerce\Rest_API\V4\Timeframe\Service as V4_Timeframe_Service;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\UnitTestCase;

/**
 * @covers \PostNLWooCommerce\Rest_API\Service_Factory
 */
class Service_FactoryTest extends UnitTestCase {

	/**
	 * Stub the translation and escaping helpers the add-key error goes through.
	 */
	protected function setUp(): void {
		parent::setUp();
		Functions\stubs( array( '__', 'esc_html', 'esc_html__' ) );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Return an anonymous settings object exposing the new-key accessors that the
	 * "New API Key" field adds, mirroring their real signatures so has_validated_key()
	 * is exercised against the same contract it meets in production.
	 *
	 * @param string $key       New API key value (default non-empty).
	 * @param bool   $validated Whether the key passed save-time validation.
	 * @return object
	 */
	private function settings_with_key( string $key = 'test-v4-key', bool $validated = true ): object {
		return new class( $key, $validated ) {
			/** @var string */
			private $api_key_new;
			/** @var bool */
			private $validated;
			/**
			 * @param string $k New API key value.
			 * @param bool   $v Whether the key passed validation.
			 */
			public function __construct( string $k, bool $v ) {
				$this->api_key_new = $k;
				$this->validated   = $v;
			}
			/** @return string */
			public function get_api_key_new() {
				return trim( (string) $this->api_key_new );
			}
			/** @return bool */
			public function is_api_key_new_validated() {
				return $this->validated;
			}
			/**
			 * Read when the factory builds the logger it hands the self-built V4 label
			 * service and its SDK client factory.
			 *
			 * @return bool
			 */
			public function is_logging_enabled() {
				return false;
			}
			/** @return string */
			public function get_api_key() {
				return 'original-legacy-key';
			}
			/** @return string */
			public function get_api_key_sandbox() {
				return 'original-legacy-sandbox-key';
			}
			/** @return bool */
			public function is_sandbox() {
				return true;
			}
			/** @return string */
			public function get_effective_api_key() {
				return '' !== $this->get_api_key_new() && $this->validated
					? $this->get_api_key_new()
					: $this->get_api_key();
			}
		};
	}

	/**
	 * Return an anonymous settings object without the new-key accessors.
	 * Simulates the Settings class before the "New API Key" field PR is merged.
	 *
	 * @return object
	 */
	private function settings_without_v4_getter(): object {
		return new class {
			/** @return string */
			public function get_api_key() {
				return 'original-legacy-key';
			}
		};
	}

	/**
	 * Return an anonymous settings object exposing only get_api_key_new(), without
	 * is_api_key_new_validated(). Guards against a half-present new-key API.
	 *
	 * @return object
	 */
	private function settings_with_partial_new_key_api(): object {
		return new class {
			/** @return string */
			public function get_api_key_new() {
				return 'test-v4-key';
			}
		};
	}

	/**
	 * Return a settings double that extends the real Settings class.
	 *
	 * The V4 timeframe and pickup-location services type-hint the concrete
	 * Settings, so the factory only self-builds them when it was handed one.
	 * Only the getters the factory reads while building are overridden; the
	 * parent constructor is skipped so no WooCommerce option lookup runs.
	 *
	 * @param string $key       New API key value.
	 * @param bool   $validated Whether the key passed save-time validation.
	 * @return Settings
	 */
	private function real_settings_with_key( string $key = 'test-v4-key', bool $validated = true ): Settings {
		return new class( $key, $validated ) extends Settings {
			/** @var string */
			private $api_key_new;
			/** @var bool */
			private $validated;

			/**
			 * @param string $k New API key value.
			 * @param bool   $v Whether the key passed validation.
			 */
			public function __construct( string $k, bool $v ) {
				$this->api_key_new = $k;
				$this->validated   = $v;
			}

			/** @return string */
			public function get_api_key_new() {
				return trim( (string) $this->api_key_new );
			}

			/** @return bool */
			public function is_api_key_new_validated() {
				return $this->validated;
			}

			/** @return bool */
			public function is_logging_enabled() {
				return false;
			}

			/** @return string */
			public function get_api_key() {
				return 'original-legacy-key';
			}

			/** @return string */
			public function get_api_key_sandbox() {
				return 'original-legacy-sandbox-key';
			}

			/** @return bool */
			public function is_sandbox() {
				return true;
			}

			/** @return string */
			public function get_number_delivery_days() {
				return '5';
			}

			/** @return string */
			public function get_number_pickup_points() {
				return '3';
			}
		};
	}

	/**
	 * Return a minimal Barcode_Service_Interface stub for V4 injection.
	 *
	 * @return Barcode_Service_Interface
	 */
	private function v4_barcode_stub(): Barcode_Service_Interface {
		return new class implements Barcode_Service_Interface {
			/**
			 * @param array $post_data Post data.
			 * @return array
			 */
			public function generate( array $post_data ): array {
				return array();
			}
		};
	}

	/**
	 * Return a minimal Timeframe_Service_Interface stub for V4 injection.
	 *
	 * @return Timeframe_Service_Interface
	 */
	private function v4_timeframe_stub(): Timeframe_Service_Interface {
		return new class implements Timeframe_Service_Interface {
			/**
			 * @param array $post_data Post data.
			 * @return array
			 */
			public function get_delivery_options( array $post_data ): array {
				return array();
			}
		};
	}

	/**
	 * Return a minimal Pickup_Location_Service_Interface stub for V4 injection.
	 *
	 * @return Pickup_Location_Service_Interface
	 */
	private function v4_pickup_location_stub(): Pickup_Location_Service_Interface {
		return new class implements Pickup_Location_Service_Interface {
			/**
			 * @param array $post_data Post data.
			 * @return array
			 */
			public function get_pickup_locations( array $post_data ): array {
				return array();
			}
		};
	}


	/**
	 * Every V4 service the factory builds, with the getter and the settings double it needs.
	 *
	 * @return array<string, array{0: string, 1: string, 2: bool}>
	 */
	public static function v4_services_provider(): array {
		return array(
			'label'           => array( 'label_service', V4_Label_Service::class, false ),
			'return_label'    => array( 'return_label_service', V4_Returns_Service::class, false ),
			'smart_returns'   => array( 'smart_returns_service', V4_Smart_Returns_Service::class, false ),
			'timeframe'       => array( 'timeframe_service', V4_Timeframe_Service::class, true ),
			'pickup_location' => array( 'pickup_location_service', V4_Pickup_Location_Service::class, true ),
		);
	}

	/**
	 * Settings double for a V4 service getter.
	 *
	 * @param bool   $real_settings Whether the service needs the concrete Settings double.
	 * @param string $key           New API key value.
	 * @param bool   $validated     Whether the key passed validation.
	 * @return object
	 */
	private function settings_for( bool $real_settings, string $key = 'test-v4-key', bool $validated = true ): object {
		return $real_settings ? $this->real_settings_with_key( $key, $validated ) : $this->settings_with_key( $key, $validated );
	}

	// -------------------------------------------------------------------------
	// The validated key decides
	// -------------------------------------------------------------------------

	/**
	 * @testdox has_validated_key() is true only for a non-empty, validated key on a settings object that exposes it
	 */
	public function test_has_validated_key(): void {
		$this->assertTrue( ( new Service_Factory( $this->settings_with_key() ) )->has_validated_key() );
		$this->assertFalse( ( new Service_Factory( null ) )->has_validated_key(), 'No settings object.' );
		$this->assertFalse( ( new Service_Factory( $this->settings_without_v4_getter() ) )->has_validated_key(), 'No key accessors.' );
		$this->assertFalse( ( new Service_Factory( $this->settings_with_partial_new_key_api() ) )->has_validated_key(), 'Only half the key accessors.' );
		$this->assertFalse( ( new Service_Factory( $this->settings_with_key( '' ) ) )->has_validated_key(), 'Empty key.' );
		$this->assertFalse( ( new Service_Factory( $this->settings_with_key( '   ' ) ) )->has_validated_key(), 'Whitespace key.' );
		$this->assertFalse( ( new Service_Factory( $this->settings_with_key( 'test-v4-key', false ) ) )->has_validated_key(), 'Unvalidated key.' );
	}

	/**
	 * @testdox $method throws the add-key error without a validated key, whatever is stored
	 * @dataProvider v4_services_provider
	 *
	 * @param string $method        Factory getter.
	 * @param string $class         V4 service class (unused here).
	 * @param bool   $real_settings Whether the service needs the concrete Settings double.
	 */
	public function test_v4_flows_need_a_validated_key( string $method, string $class, bool $real_settings ): void {
		unset( $class );

		foreach ( array( null, $this->settings_with_key( '' ), $this->settings_for( $real_settings, 'test-v4-key', false ) ) as $settings ) {
			try {
				( new Service_Factory( $settings ) )->$method();
				$this->fail( "{$method}() must not return a service without a validated key." );
			} catch ( \Exception $e ) {
				$this->assertSame( Service_Factory::missing_key_message(), $e->getMessage() );
			}
		}
	}

	/**
	 * @testdox $method builds its V4 service with the validated key
	 * @dataProvider v4_services_provider
	 *
	 * @param string $method        Factory getter.
	 * @param string $class         Expected V4 service class.
	 * @param bool   $real_settings Whether the service needs the concrete Settings double.
	 */
	public function test_v4_flows_build_with_the_validated_key( string $method, string $class, bool $real_settings ): void {
		$service = ( new Service_Factory( $this->settings_for( $real_settings, 'validated-api-key-field' ) ) )->$method();

		$this->assertInstanceOf( $class, $service );
		$this->assertSame( 'validated-api-key-field', $this->read_v4_key( $service ) );
	}

	/**
	 * @testdox $method memoizes the V4 service it builds
	 * @dataProvider v4_services_provider
	 *
	 * @param string $method        Factory getter.
	 * @param string $class         V4 service class (unused here).
	 * @param bool   $real_settings Whether the service needs the concrete Settings double.
	 */
	public function test_v4_flows_are_memoized( string $method, string $class, bool $real_settings ): void {
		unset( $class );

		$factory = new Service_Factory( $this->settings_for( $real_settings ) );

		$this->assertSame( $factory->$method(), $factory->$method() );
	}

	/**
	 * @testdox An injected V4 service wins over the one the factory built
	 */
	public function test_injected_v4_service_wins(): void {
		$factory    = new Service_Factory( $this->real_settings_with_key() );
		$self_built = $factory->timeframe_service();
		$timeframe  = $this->v4_timeframe_stub();
		$pickup     = $this->v4_pickup_location_stub();

		$factory->inject_v4_service( 'timeframe', $timeframe );
		$factory->inject_v4_service( 'pickup_location', $pickup );

		$this->assertNotSame( $self_built, $factory->timeframe_service() );
		$this->assertSame( $timeframe, $factory->timeframe_service() );
		$this->assertSame( $pickup, $factory->pickup_location_service() );
	}

	/**
	 * @testdox An injected V4 service still needs a validated key
	 */
	public function test_injected_v4_service_needs_a_validated_key(): void {
		$factory = new Service_Factory( $this->settings_with_key( 'test-v4-key', false ) );
		$factory->inject_v4_service( 'timeframe', $this->v4_timeframe_stub() );

		$this->expectException( \Exception::class );
		$factory->timeframe_service();
	}

	/**
	 * @testdox The checkout services refuse a settings object that is not the plugin Settings
	 *
	 * The V4 checkout services type-hint the concrete Settings, so a factory handed
	 * anything else fails loudly instead of fatalling on the type.
	 */
	public function test_checkout_services_need_the_plugin_settings(): void {
		$this->expectException( \LogicException::class );

		( new Service_Factory( $this->settings_with_key() ) )->timeframe_service();
	}

	/**
	 * @testdox Without the SDK installed, a V4 flow throws a reinstall error instead of fatalling
	 */
	public function test_missing_sdk_throws(): void {
		$factory = new class( $this->settings_with_key() ) extends Service_Factory {
			/**
			 * Simulate a build without the SDK.
			 *
			 * @return bool
			 */
			protected static function sdk_available(): bool {
				return false;
			}
		};

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Reinstall the plugin.' );
		$factory->label_service();
	}

	// -------------------------------------------------------------------------
	// The two flows that are not V4
	// -------------------------------------------------------------------------

	/**
	 * @testdox postcode_check_service() stays on the current API with or without a key
	 */
	public function test_postcode_check_stays_on_the_current_api(): void {
		$this->assertInstanceOf( Legacy_Postcode_Check_Service::class, ( new Service_Factory( null ) )->postcode_check_service() );
		$this->assertInstanceOf( Legacy_Postcode_Check_Service::class, ( new Service_Factory( $this->settings_with_key() ) )->postcode_check_service() );

		$factory = new Service_Factory( $this->settings_with_key() );
		$this->assertSame( $factory->postcode_check_service(), $factory->postcode_check_service() );
	}

	/**
	 * @testdox barcode_service() serves the legacy barcode service the remaining hand-offs prefetch with
	 */
	public function test_barcode_service_is_the_legacy_one(): void {
		$factory = new Service_Factory( $this->settings_with_key() );

		$this->assertInstanceOf( Legacy_Barcode_Service::class, $factory->barcode_service() );
		$this->assertSame( $factory->barcode_service(), $factory->barcode_service() );
	}

	/**
	 * @testdox set_legacy_service() and inject_v4_service() seed the barcode and postcode services
	 */
	public function test_barcode_and_postcode_services_can_be_seeded(): void {
		$factory  = new Service_Factory( null );
		$barcode  = $this->v4_barcode_stub();
		$postcode = new class() implements Postcode_Check_Service_Interface {
			/**
			 * @param array $post_data Post data.
			 * @return array
			 */
			public function check( array $post_data ): array {
				return array();
			}
		};

		$factory->set_legacy_service( 'postcode_check', $postcode );
		$factory->inject_v4_service( 'barcode', $barcode );

		$this->assertSame( $postcode, $factory->postcode_check_service() );
		$this->assertSame( $barcode, $factory->barcode_service() );
	}

	/**
	 * Read the private API key a V4 service was constructed with.
	 *
	 * @param object $service V4 service instance.
	 * @return string
	 */
	private function read_v4_key( object $service ): string {
		$property = new \ReflectionProperty( $service, 'v4_key' );
		$property->setAccessible( true );

		return (string) $property->getValue( $service );
	}
}
