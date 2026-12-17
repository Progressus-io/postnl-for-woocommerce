<?php
/**
 * Integration tests for the blocks checkout gate on shipping methods PostNL is not linked to.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Checkout_Blocks\Blocks_Integration;
use PostNLWooCommerce\Checkout_Blocks\Extend_Block_Core;
use PostNLWooCommerce\Frontend\Base;
use PostNLWooCommerce\Frontend\Container;
use PostNLWooCommerce\Shipping_Method\Fill_In_With_PostNL_Settings;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;
use PostNLWooCommerce\Tests\Support\Fake_V4_Transport;
use PostNLWooCommerce\Tests\Support\Lookup_Http_Client;
use PostNLWooCommerce\Tests\Support\Validated_Api_Key;
use function PostNLWooCommerce\postnl;

/**
 * Covers the order save, the delivery options endpoint and the script data.
 */
class BlocksShippingMethodGateTest extends IntegrationTestCase {

	use Fake_V4_Transport;
	use Validated_Api_Key;

	/**
	 * Message the endpoint sends when the chosen method is not linked.
	 */
	const GATE_MESSAGE = 'Chosen shipping method is not linked to PostNL.';

	/**
	 * Hooks every Delivery_Day and Dropoff_Points object registers on construction.
	 */
	const TAB_HOOKS = array(
		'woocommerce_checkout_posted_data',
		'woocommerce_checkout_update_order_meta',
		'postnl_frontend_checkout_tab',
		'postnl_checkout_content',
		'woocommerce_email_order_meta_fields',
	);

	/**
	 * Tab objects hooked before the test, keyed by object id.
	 *
	 * @var Base[]
	 */
	private $tab_objects_before = array();

	/**
	 * Backup of the settings singleton's loaded option array.
	 *
	 * @var array
	 */
	private $orig_settings = array();

	/**
	 * Backup of the plugin's shipping settings instance option array.
	 *
	 * @var array
	 */
	private $orig_main_settings = array();

	/**
	 * Backup of the store options this test overrides.
	 *
	 * @var array
	 */
	private $orig_options = array();

	/**
	 * Orders created by the test.
	 *
	 * @var int[]
	 */
	private $order_ids = array();

	/**
	 * Product created by the test.
	 *
	 * @var int
	 */
	private $product_id = 0;

	/**
	 * Shipping zone created by the test.
	 *
	 * @var \WC_Shipping_Zone|null
	 */
	private $zone = null;

	/**
	 * Instance ids of the zone's flat rate and free shipping methods.
	 *
	 * @var array{flat_rate:int, free_shipping:int}
	 */
	private $instances = array(
		'flat_rate'     => 0,
		'free_shipping' => 0,
	);

	/**
	 * Fake V4 transport answering the checkout lookups with no options.
	 *
	 * @var Lookup_Http_Client
	 */
	private $http;

	/**
	 * Prepare an NL store, a cart session and a faked PostNL API.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->tab_objects_before = $this->hooked_tab_objects();

		$store_options = array(
			'woocommerce_default_country' => 'NL',
			'woocommerce_store_address'   => 'Hoofdstraat 1',
			'woocommerce_store_city'      => 'Amsterdam',
			'woocommerce_store_postcode'  => '1011 AB',
		);

		foreach ( $store_options as $option => $value ) {
			$this->orig_options[ $option ] = get_option( $option );
			update_option( $option, $value );
		}

		if ( null === WC()->cart ) {
			wc_load_cart();
		}

		$settings            = Settings::get_instance();
		$this->orig_settings = $settings->settings;

		// A validated API key sends the lookups to V4, whose transport the tests fake.
		$this->set_validated_api_key( 'test-v4-key' );
		$settings->settings['environment_mode']           = 'sandbox';
		$settings->settings['customer_code']              = 'DEVC';
		$settings->settings['customer_num']               = '11223344';
		$settings->settings['transit_time']               = '1';
		$settings->settings['cut_off_time']               = '18:00';
		$settings->settings['enable_delivery_days']       = 'yes';
		$settings->settings['enable_pickup_points']       = 'yes';
		$settings->settings['validate_nl_address']        = 'no';
		$settings->settings['reorder_nl_address']         = 'no';
		$settings->settings['supported_shipping_methods'] = array( 'flat_rate' );
		$settings->settings['enable_logging']             = 'no';

		// The V4 timeframe lookup sends nothing when no drop-off day is enabled.
		foreach ( array( 'mon', 'tue', 'wed', 'thu', 'fri' ) as $day ) {
			$settings->settings[ 'dropoff_day_' . $day ] = 'yes';
		}

		$main_settings            = postnl()->get_shipping_settings();
		$this->orig_main_settings = $main_settings->settings;

		$main_settings->settings['supported_shipping_methods'] = array( 'flat_rate' );

		$this->clear_lookup_failure_throttle();
		$this->http = new Lookup_Http_Client();
		$this->fake_v4_transport( $this->http );
	}

	/**
	 * Restore global state and delete the fixtures.
	 */
	protected function tearDown(): void {
		$this->restore_v4_transport();
		$this->clear_validated_api_key();
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', array( $this, 'ajax_die_handler' ) );
		unset( $_REQUEST['post_data'], $_POST['nonce'], $_POST['data'] );

		foreach ( $this->order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$order->delete( true );
			}
		}

		if ( null !== WC()->cart ) {
			WC()->cart->empty_cart();
		}

		if ( $this->product_id ) {
			wp_delete_post( $this->product_id, true );
		}

		if ( null !== $this->zone ) {
			$this->zone->delete();
			\WC_Cache_Helper::get_transient_version( 'shipping', true );
		}

		if ( WC()->session ) {
			WC()->session->set( 'chosen_shipping_methods', null );
			WC()->session->set( 'postnl_delivery_type', null );
			WC()->session->set( 'postnl_delivery_fee', null );
		}

		Settings::get_instance()->settings        = $this->orig_settings;
		postnl()->get_shipping_settings()->settings = $this->orig_main_settings;

		foreach ( $this->orig_options as $option => $value ) {
			update_option( $option, $value );
		}

		$this->unhook_new_tab_objects();

		parent::tearDown();
	}

	/**
	 * Delivery_Day and Dropoff_Points objects currently hooked, keyed by object id.
	 *
	 * @return Base[]
	 */
	private function hooked_tab_objects(): array {
		global $wp_filter;

		$objects = array();
		foreach ( self::TAB_HOOKS as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}

			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Base ) {
						$objects[ spl_object_id( $callback['function'][0] ) ] = $callback['function'][0];
					}
				}
			}
		}

		return $objects;
	}

	/**
	 * Unhook the tab objects the blocks lookup created during the test.
	 *
	 * Each lookup builds new ones that stay hooked for the rest of the process, so a later
	 * classic render would include the pickup points template twice and fatal.
	 */
	private function unhook_new_tab_objects(): void {
		global $wp_filter;

		foreach ( self::TAB_HOOKS as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}

			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && $function[0] instanceof Base && ! isset( $this->tab_objects_before[ spl_object_id( $function[0] ) ] ) ) {
						remove_filter( $hook, $function, $priority );
					}
				}
			}
		}
	}

	/**
	 * Replace the AJAX wp_die() so the test keeps running.
	 *
	 * @return callable
	 */
	public function ajax_die_handler() {
		return static function () {
			throw new \Error( 'wp_die' );
		};
	}

	/**
	 * Build the blocks handler without registering its hooks.
	 *
	 * @return Extend_Block_Core
	 */
	private function handler(): Extend_Block_Core {
		$handler  = ( new \ReflectionClass( Extend_Block_Core::class ) )->newInstanceWithoutConstructor();
		$settings = new \ReflectionProperty( Extend_Block_Core::class, 'settings' );
		$settings->setAccessible( true );
		$settings->setValue( $handler, Settings::get_instance() );

		return $handler;
	}

	/**
	 * Create a saved order with one shipping line per method id.
	 *
	 * @param string[] $method_ids Shipping method ids.
	 *
	 * @return \WC_Order
	 */
	private function make_order( array $method_ids ): \WC_Order {
		$order = new \WC_Order();

		foreach ( $method_ids as $method_id ) {
			$item = new \WC_Order_Item_Shipping();
			$item->set_method_title( $method_id );
			$item->set_method_id( $method_id );
			$item->set_instance_id( '1' );
			$order->add_item( $item );
		}

		$order->save();
		$this->order_ids[] = $order->get_id();

		return $order;
	}

	/**
	 * Save the given PostNL extension data on the order like the Store API checkout does.
	 *
	 * @param \WC_Order $order     Order.
	 * @param array     $extension PostNL extension data.
	 *
	 * @return mixed The stored _postnl_order_metadata, read back from the database.
	 */
	private function save_checkout_fields( \WC_Order $order, array $extension ) {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_param( 'extensions', array( 'postnl' => $extension ) );

		$this->handler()->save_postnl_checkout_fields( $order, $request );

		return wc_get_order( $order->get_id() )->get_meta( '_postnl_order_metadata' );
	}

	/**
	 * Delivery day extension data as block.js sends it.
	 *
	 * @return array
	 */
	private function delivery_day_extension(): array {
		return array(
			'deliveryDay'     => '2026-12-03_09:45-12:15_0',
			'deliveryDayDate' => '2026-12-03',
			'deliveryDayFrom' => '09:45',
			'deliveryDayTo'   => '12:15',
			'deliveryDayType' => 'Daytime',
		);
	}

	/**
	 * Pickup point extension data as block.js sends it.
	 *
	 * @return array
	 */
	private function pickup_extension(): array {
		return array(
			'dropoffPoints'          => 'PARTNER0-LOC0',
			'dropoffPointsCity'      => 'Amsterdam',
			'dropoffPointsPartnerID' => 'PNPNL-01',
		);
	}

	/**
	 * Put a product in the cart, an NL zone with flat rate and free shipping, and choose one of them.
	 *
	 * @param string $chosen      Method id to choose, 'flat_rate' or 'free_shipping', or '' for none.
	 * @param bool   $add_methods Whether the zone gets its two methods, so the address has rates.
	 */
	private function prepare_cart( string $chosen, bool $add_methods = true ): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'PostNL method gate test product' );
		$product->set_regular_price( '10' );
		$product->set_status( 'publish' );
		$product->save();
		$this->product_id = $product->get_id();

		$this->zone = new \WC_Shipping_Zone();
		$this->zone->set_zone_name( 'PostNL method gate test zone' );
		$this->zone->set_zone_order( -100 );
		$this->zone->add_location( 'NL', 'country' );
		$this->zone->save();
		if ( $add_methods ) {
			$this->instances['flat_rate']     = $this->zone->add_shipping_method( 'flat_rate' );
			$this->instances['free_shipping'] = $this->zone->add_shipping_method( 'free_shipping' );
		}
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		// The version above has one-second resolution, so a method count cached earlier in this second would still read 0.
		delete_transient( 'wc_shipping_method_count' );

		WC()->customer->set_shipping_country( 'NL' );
		WC()->customer->set_shipping_postcode( '6591 BA' );
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $this->product_id, 1 );

		$chosen_rate = '' === $chosen ? '' : $chosen . ':' . $this->instances[ $chosen ];
		WC()->session->set( 'chosen_shipping_methods', array( $chosen_rate ) );
	}

	/**
	 * Call the blocks AJAX endpoint and return its decoded JSON response.
	 *
	 * @return array
	 */
	private function run_blocks_lookup(): array {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'ajax_die_handler' ) );

		$_POST['nonce'] = wp_create_nonce( 'postnl_delivery_day_nonce' );
		$_POST['data']  = array(
			'ship_to_different_address' => '1',
			'shipping_country'          => 'NL',
			'shipping_postcode'         => '6591 BA',
			'shipping_address_1'        => 'Hoofdstraat',
			'shipping_house_number'     => '1',
			'shipping_city'             => 'Teststad',
		);

		ob_start();
		try {
			$this->handler()->handle_set_checkout_post_data();
		} catch ( \Error $e ) {
			$this->assertSame( 'wp_die', $e->getMessage() );
		} finally {
			$output = ob_get_clean();
		}

		$response = json_decode( $output, true );
		$this->assertIsArray( $response, 'The blocks endpoint must answer with JSON.' );

		return $response;
	}

	/**
	 * @testdox A blocks order shipped with a linked method keeps the chosen delivery day.
	 */
	public function test_linked_method_order_saves_delivery_day(): void {
		$meta = $this->save_checkout_fields( $this->make_order( array( 'flat_rate' ) ), $this->delivery_day_extension() );

		$this->assertSame( '2026-12-03_09:45-12:15_0', $meta['frontend']['delivery_day'] ?? null );
	}

	/**
	 * @testdox A blocks order shipped with PostNL's own method keeps the delivery day when no other method is linked.
	 */
	public function test_postnl_method_order_saves_delivery_day_with_empty_setting(): void {
		Settings::get_instance()->settings['supported_shipping_methods'] = '';

		$meta = $this->save_checkout_fields( $this->make_order( array( 'postnl' ) ), $this->delivery_day_extension() );

		$this->assertSame( '2026-12-03_09:45-12:15_0', $meta['frontend']['delivery_day'] ?? null );
	}

	/**
	 * @testdox A blocks order shipped with an unlinked method gets no PostNL delivery day.
	 */
	public function test_unlinked_method_order_skips_delivery_day(): void {
		$meta = $this->save_checkout_fields( $this->make_order( array( 'free_shipping' ) ), $this->delivery_day_extension() );

		$this->assertSame( '', $meta );
	}

	/**
	 * @testdox A blocks order shipped with a linked method keeps the chosen pickup point.
	 */
	public function test_linked_method_order_saves_pickup_point(): void {
		$meta = $this->save_checkout_fields( $this->make_order( array( 'flat_rate' ) ), $this->pickup_extension() );

		$this->assertSame( 'PARTNER0-LOC0', $meta['frontend']['dropoff_points'] ?? null );
	}

	/**
	 * @testdox A blocks order shipped with an unlinked method gets no PostNL pickup point.
	 */
	public function test_unlinked_method_order_skips_pickup_point(): void {
		$meta = $this->save_checkout_fields( $this->make_order( array( 'free_shipping' ) ), $this->pickup_extension() );

		$this->assertSame( '', $meta );
	}

	/**
	 * @testdox A blocks order with no shipping line gets no PostNL metadata.
	 */
	public function test_order_without_shipping_line_skips_metadata(): void {
		$meta = $this->save_checkout_fields( $this->make_order( array() ), $this->delivery_day_extension() );

		$this->assertSame( '', $meta );
	}

	/**
	 * @testdox A blocks order with a linked and an unlinked shipping line keeps the delivery day.
	 */
	public function test_mixed_methods_order_saves_delivery_day(): void {
		$meta = $this->save_checkout_fields( $this->make_order( array( 'free_shipping', 'flat_rate' ) ), $this->delivery_day_extension() );

		$this->assertSame( '2026-12-03_09:45-12:15_0', $meta['frontend']['delivery_day'] ?? null );
	}

	/**
	 * @testdox The blocks lookup hides the options and clears the PostNL fee when an unlinked method is chosen.
	 */
	public function test_lookup_hides_options_for_unlinked_chosen_method(): void {
		$this->prepare_cart( 'free_shipping' );
		WC()->session->set( 'postnl_delivery_type', 'Evening' );
		WC()->session->set( 'postnl_delivery_fee', 2.5 );

		$response = $this->run_blocks_lookup();

		$this->assertSame( self::GATE_MESSAGE, $response['data']['message'] );
		$this->assertFalse( $response['data']['show_container'] );
		$this->assertNull( WC()->session->get( 'postnl_delivery_type' ) );
		$this->assertNull( WC()->session->get( 'postnl_delivery_fee' ) );
	}

	/**
	 * @testdox The blocks lookup answers normally when a linked method is chosen.
	 */
	public function test_lookup_proceeds_for_linked_chosen_method(): void {
		$this->prepare_cart( 'flat_rate' );

		$response = $this->run_blocks_lookup();

		$this->assertSame( 'No delivery or dropoff options available.', $response['data']['message'] );
		$this->assertNotEmpty( $this->http->paths, 'The lookup must reach PostNL.' );
	}

	/**
	 * @testdox The blocks lookup answers normally when the address has no shipping rate to choose.
	 */
	public function test_lookup_proceeds_without_shipping_rates(): void {
		$this->prepare_cart( '', false );

		$response = $this->run_blocks_lookup();

		$this->assertSame( array( '' ), WC()->session->get( 'chosen_shipping_methods' ) );
		$this->assertNotSame( self::GATE_MESSAGE, $response['data']['message'] );
	}

	/**
	 * @testdox The blocks lookup answers normally before any method is chosen, when WooCommerce defaults to a linked rate.
	 */
	public function test_lookup_proceeds_without_chosen_method(): void {
		$this->prepare_cart( '' );

		$response = $this->run_blocks_lookup();

		// The lookup recalculates shipping, so WooCommerce picks the first rate before the gate reads the choice.
		$this->assertSame( array( 'flat_rate:' . $this->instances['flat_rate'] ), WC()->session->get( 'chosen_shipping_methods' ) );
		$this->assertNotSame( self::GATE_MESSAGE, $response['data']['message'] );
	}

	/**
	 * @testdox The blocks lookup hides the options before any method is chosen, when WooCommerce defaults to an unlinked rate.
	 */
	public function test_lookup_hides_options_when_the_default_rate_is_unlinked(): void {
		$this->prepare_cart( '' );
		$this->zone->delete_shipping_method( $this->instances['flat_rate'] );
		// The shipping version has one-second resolution, so drop the rates and count cached with Flat rate.
		WC()->session->__unset( 'shipping_for_package_0' );
		delete_transient( 'wc_shipping_method_count' );

		$response = $this->run_blocks_lookup();

		$this->assertSame( array( 'free_shipping:' . $this->instances['free_shipping'] ), WC()->session->get( 'chosen_shipping_methods' ) );
		$this->assertSame( self::GATE_MESSAGE, $response['data']['message'] );
	}

	/**
	 * @testdox The blocks script data lists the linked methods plus PostNL's own method.
	 */
	public function test_script_data_lists_linked_methods(): void {
		$integration = new Blocks_Integration();
		$property    = new \ReflectionProperty( Blocks_Integration::class, 'fill_in_with_settings' );
		$property->setAccessible( true );
		$property->setValue( $integration, new Fill_In_With_PostNL_Settings() );

		$data = $integration->get_script_data();

		$this->assertSame( array( 'flat_rate', 'postnl' ), $data['supported_shipping_methods'] ?? null );
	}

	/**
	 * @testdox The blocks lookup hides the options for Flat rate when no method is linked, as the classic checkout does.
	 */
	public function test_lookup_hides_options_for_flat_rate_with_empty_setting(): void {
		Settings::get_instance()->settings['supported_shipping_methods']      = '';
		postnl()->get_shipping_settings()->settings['supported_shipping_methods'] = '';
		$this->prepare_cart( 'flat_rate' );

		$response = $this->run_blocks_lookup();

		$this->assertSame( self::GATE_MESSAGE, $response['data']['message'] );
		$this->assertFalse( $response['data']['show_container'] );
	}

	/**
	 * @testdox With no method linked, the blocks script data still lists PostNL's own method, so the list is never empty.
	 */
	public function test_script_data_with_empty_setting_lists_postnl(): void {
		Settings::get_instance()->settings['supported_shipping_methods']      = '';
		postnl()->get_shipping_settings()->settings['supported_shipping_methods'] = '';
		$integration = new Blocks_Integration();
		$property    = new \ReflectionProperty( Blocks_Integration::class, 'fill_in_with_settings' );
		$property->setAccessible( true );
		$property->setValue( $integration, new Fill_In_With_PostNL_Settings() );

		$data = $integration->get_script_data();

		$this->assertSame( array( '', 'postnl' ), $data['supported_shipping_methods'] ?? null );
	}

	/**
	 * @testdox The classic checkout still skips the lookup for an unlinked method.
	 */
	public function test_classic_skips_lookup_for_unlinked_method(): void {
		$_REQUEST['post_data'] = http_build_query(
			array(
				'billing_country'  => 'NL',
				'billing_postcode' => '6591 BA',
				'shipping_method'  => array( 'free_shipping:9' ),
			)
		);

		ob_start();
		( new Container( false ) )->postnl_fields();
		$output = ob_get_clean();

		$this->assertSame( array(), $this->http->paths );
		$this->assertSame( '', trim( $output ) );
	}

	/**
	 * Remove the session restore callbacks earlier lookups left on shutdown.
	 *
	 * @return int Number removed.
	 */
	private function unhook_session_restores(): int {
		global $wp_filter;

		$found = array();
		if ( isset( $wp_filter['shutdown'] ) ) {
			foreach ( $wp_filter['shutdown']->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && $function[0] instanceof Extend_Block_Core && 'keep_saved_shipping_methods' === $function[1] ) {
						$found[] = array( $function, $priority );
					}
				}
			}
		}

		foreach ( $found as list( $function, $priority ) ) {
			remove_action( 'shutdown', $function, $priority );
		}

		return count( $found );
	}

	/**
	 * Split the cart into two identical packages.
	 *
	 * @param array $packages Shipping packages.
	 *
	 * @return array
	 */
	public function split_into_two_packages( $packages ) {
		return array( $packages[0], $packages[0] );
	}

	/**
	 * Choose a rate per package and record both packages' rates, so WooCommerce keeps the choice.
	 *
	 * @param string[] $chosen Chosen rate id per package.
	 */
	private function choose_for_two_packages( array $chosen ): void {
		$rate_ids = array( 'flat_rate:' . $this->instances['flat_rate'], 'free_shipping:' . $this->instances['free_shipping'] );

		WC()->session->set( 'chosen_shipping_methods', $chosen );
		WC()->session->set( 'previous_shipping_methods', array( $rate_ids, $rate_ids ) );
		WC()->session->set( 'shipping_method_counts', array( 2, 2 ) );
	}

	/**
	 * @testdox The blocks lookup puts the saved shipping method back on shutdown, before WooCommerce saves the session.
	 */
	public function test_lookup_hooks_the_session_restore_before_the_session_save(): void {
		$this->prepare_cart( 'flat_rate' );
		$this->unhook_session_restores();

		$this->run_blocks_lookup();

		$restore_priority = null;
		foreach ( $GLOBALS['wp_filter']['shutdown']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Extend_Block_Core && 'keep_saved_shipping_methods' === $callback['function'][1] ) {
					$restore_priority = $priority;
				}
			}
		}

		$save_priority = has_action( 'shutdown', array( WC()->session, 'save_data' ) );

		$this->assertSame( 1, $this->unhook_session_restores(), 'The lookup must hook the restore once.' );
		$this->assertIsInt( $save_priority, 'WooCommerce must save the session on shutdown.' );
		$this->assertLessThan( $save_priority, $restore_priority );
	}

	/**
	 * @testdox The blocks lookup answers normally when a second package ships with a linked method.
	 */
	public function test_lookup_proceeds_when_a_second_package_is_linked(): void {
		$this->prepare_cart( 'free_shipping' );
		$chosen = array(
			'free_shipping:' . $this->instances['free_shipping'],
			'flat_rate:' . $this->instances['flat_rate'],
		);
		$this->choose_for_two_packages( $chosen );
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'split_into_two_packages' ) );

		try {
			$response = $this->run_blocks_lookup();
		} finally {
			remove_filter( 'woocommerce_cart_shipping_packages', array( $this, 'split_into_two_packages' ) );
			$this->unhook_session_restores();
		}

		$this->assertSame( $chosen, WC()->session->get( 'chosen_shipping_methods' ), 'Each package must keep its chosen rate.' );
		$this->assertNotSame( self::GATE_MESSAGE, $response['data']['message'] );
		$this->assertNotEmpty( $this->http->paths, 'The lookup must reach PostNL.' );
	}

	/**
	 * @testdox The blocks lookup hides the options when every package ships with an unlinked method.
	 */
	public function test_lookup_hides_options_when_every_package_is_unlinked(): void {
		$this->prepare_cart( 'free_shipping' );
		$chosen = array_fill( 0, 2, 'free_shipping:' . $this->instances['free_shipping'] );
		$this->choose_for_two_packages( $chosen );
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'split_into_two_packages' ) );

		try {
			$response = $this->run_blocks_lookup();
		} finally {
			remove_filter( 'woocommerce_cart_shipping_packages', array( $this, 'split_into_two_packages' ) );
			$this->unhook_session_restores();
		}

		$this->assertSame( $chosen, WC()->session->get( 'chosen_shipping_methods' ) );
		$this->assertSame( self::GATE_MESSAGE, $response['data']['message'] );
	}

	/**
	 * Split the cart into two packages and mark the first one to get no rates.
	 *
	 * @param array $packages Shipping packages.
	 *
	 * @return array
	 */
	public function split_with_a_first_package_without_rates( $packages ) {
		$first                        = $packages[0];
		$first['pr355_test_no_rates'] = true;

		return array( $first, $packages[0] );
	}

	/**
	 * Drop the rates of the package marked by split_with_a_first_package_without_rates().
	 *
	 * @param array $rates   Package rates.
	 * @param array $package Package.
	 *
	 * @return array
	 */
	public function drop_rates_of_marked_package( $rates, $package ) {
		return empty( $package['pr355_test_no_rates'] ) ? $rates : array();
	}

	/**
	 * @testdox The blocks lookup hides the options when a package without rates comes before an unlinked one.
	 */
	public function test_lookup_hides_options_when_a_later_package_is_unlinked(): void {
		$this->prepare_cart( 'free_shipping' );
		$this->choose_for_two_packages( array( '', 'free_shipping:' . $this->instances['free_shipping'] ) );
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'split_with_a_first_package_without_rates' ) );
		add_filter( 'woocommerce_package_rates', array( $this, 'drop_rates_of_marked_package' ), 99, 2 );

		try {
			$response = $this->run_blocks_lookup();
		} finally {
			remove_filter( 'woocommerce_cart_shipping_packages', array( $this, 'split_with_a_first_package_without_rates' ) );
			remove_filter( 'woocommerce_package_rates', array( $this, 'drop_rates_of_marked_package' ), 99 );
			$this->unhook_session_restores();
		}

		$this->assertSame( 'free_shipping:' . $this->instances['free_shipping'], WC()->session->get( 'chosen_shipping_methods' )[1] ?? null );
		$this->assertSame( self::GATE_MESSAGE, $response['data']['message'] );
	}
}
