<?php
/**
 * Integration tests for placing an order with a parcel locker and an 18+ cart.
 *
 * The pickup lookup leaves lockers out for an 18+ cart, but a locker chosen
 * earlier can still arrive with the order: the blocks checkout restores it from
 * sessionStorage, and a classic checkout page opened before the 18+ product was
 * added still posts it. Both checkouts must refuse that locker with the pickup
 * notice, and accept a retail point or a locker for a cart that ships no 18+ product.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use Automattic\WooCommerce\StoreApi\Schemas\ExtendSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema;
use Automattic\WooCommerce\StoreApi\StoreApi;
use PostNLWooCommerce\Checkout_Blocks\Extend_Block_Core;
use PostNLWooCommerce\Checkout_Blocks\Extend_Store_Endpoint;
use PostNLWooCommerce\Frontend\Dropoff_Points;
use PostNLWooCommerce\Product\Single;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;

use function PostNLWooCommerce\postnl;

/**
 * Covers the order-time side of the 18+ cart rule, for the blocks and the classic checkout.
 */
class AdultsOnlyLockerOrderTest extends IntegrationTestCase {

	/**
	 * Backup of the settings singleton's loaded option array.
	 *
	 * @var array
	 */
	private $orig_settings = array();

	/**
	 * Backup of the shipping settings object the blocks checkout handler reads.
	 *
	 * @var array
	 */
	private $orig_main_settings = array();

	/**
	 * Backups of the options changed by setUp().
	 *
	 * @var array<string, mixed>
	 */
	private $orig_options = array();

	/**
	 * Backup of the $_POST superglobal.
	 *
	 * @var array
	 */
	private $orig_post = array();

	/**
	 * Backup of the $_REQUEST superglobal.
	 *
	 * @var array
	 */
	private $orig_request = array();

	/**
	 * IDs of the products and orders created during a test.
	 *
	 * @var int[]
	 */
	private $post_ids = array();

	/**
	 * Shipping zone created for the test.
	 *
	 * @var \WC_Shipping_Zone|null
	 */
	private $zone;

	/**
	 * Checkout handlers this test hooks in, removed again in tearDown().
	 *
	 * @var object[]
	 */
	private $hooked_handlers = array();

	/**
	 * Output printed before the classic checkout's first wp_die(), or null before that call.
	 *
	 * @var string|null
	 */
	private $sent_response = null;

	/**
	 * Set up an NL store with pickup points, a flat rate and bank transfer.
	 */
	protected function setUp(): void {
		parent::setUp();

		$options = array(
			'woocommerce_default_country'       => 'NL',
			'woocommerce_bacs_settings'         => array(
				'enabled' => 'yes',
				'title'   => 'Bank transfer',
			),
			'woocommerce_enable_guest_checkout' => 'yes',
		);

		foreach ( $options as $option => $value ) {
			$this->orig_options[ $option ] = get_option( $option, null );
			update_option( $option, $value );
		}

		$this->zone = new \WC_Shipping_Zone();
		$this->zone->set_zone_name( 'Adults only locker order NL' );
		$this->zone->add_location( 'NL', 'country' );
		$this->zone->save();
		$this->zone->add_shipping_method( 'flat_rate' );

		WC()->payment_gateways()->init();
		WC()->shipping()->load_shipping_methods();

		if ( null === WC()->cart ) {
			wc_load_cart();
		}
		WC()->cart->empty_cart();

		$settings            = Settings::get_instance();
		$this->orig_settings = $settings->settings;

		$settings->settings['environment_mode']           = 'sandbox';
		$settings->settings['enable_pickup_points']       = 'yes';
		$settings->settings['validate_nl_address']        = 'no';
		$settings->settings['reorder_nl_address']         = 'no';
		$settings->settings['supported_shipping_methods'] = array( 'flat_rate' );

		// The blocks handler only saves the pickup point for a PostNL-linked method, read from this object.
		$main_settings            = postnl()->get_shipping_settings();
		$this->orig_main_settings = $main_settings->settings;

		$main_settings->settings['supported_shipping_methods'] = array( 'flat_rate' );

		$this->orig_post    = $_POST;
		$this->orig_request = $_REQUEST;

		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_die_handler' ) );
		// The order emails have nowhere to go in the test container.
		add_filter( 'pre_wp_mail', '__return_false' );

		$this->hook_checkout_handlers();
	}

	/**
	 * Hook in the classic and blocks checkout handlers.
	 *
	 * The plugin only loads them for an NL or BE base country, which the test
	 * site may not have at boot, so the result must not depend on another test
	 * having loaded them first.
	 */
	private function hook_checkout_handlers(): void {
		$this->hooked_handlers[] = new Dropoff_Points();
		$this->hooked_handlers[] = new Extend_Block_Core();

		try {
			StoreApi::container()->get( ExtendSchema::class )->register_endpoint_data(
				array(
					'endpoint'        => CheckoutSchema::IDENTIFIER,
					'namespace'       => Extend_Store_Endpoint::IDENTIFIER,
					'schema_callback' => array( Extend_Store_Endpoint::class, 'extend_checkout_schema' ),
					'schema_type'     => ARRAY_A,
				)
			);
		} catch ( \Exception $e ) {
			// Already registered by the plugin or an earlier test.
			unset( $e );
		}
	}

	/**
	 * Remove every hook the handlers from hook_checkout_handlers() added.
	 */
	private function unhook_checkout_handlers(): void {
		global $wp_filter;

		foreach ( $wp_filter as $hook_name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && in_array( $function[0], $this->hooked_handlers, true ) ) {
						remove_filter( $hook_name, $function, $priority );
					}
				}
			}
		}

		$this->hooked_handlers = array();
	}

	/**
	 * Restore the global state changed in setUp() and by the checkouts.
	 */
	protected function tearDown(): void {
		remove_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', array( $this, 'get_die_handler' ) );
		remove_filter( 'pre_wp_mail', '__return_false' );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		$this->unhook_checkout_handlers();

		$_POST    = $this->orig_post;
		$_REQUEST = $this->orig_request;

		WC()->cart->empty_cart();
		foreach ( $this->post_ids as $post_id ) {
			$order = wc_get_order( $post_id );
			if ( $order ) {
				$order->delete( true );
				continue;
			}
			wp_delete_post( $post_id, true );
		}
		$this->post_ids = array();

		if ( $this->zone ) {
			$this->zone->delete();
		}

		Settings::get_instance()->settings          = $this->orig_settings;
		postnl()->get_shipping_settings()->settings = $this->orig_main_settings;

		foreach ( $this->orig_options as $option => $value ) {
			if ( null === $value ) {
				delete_option( $option );
			} else {
				update_option( $option, $value );
			}
		}
		$this->orig_options = array();

		wc_clear_notices();

		parent::tearDown();
	}

	/**
	 * Replace wp_die() so the classic checkout's JSON response doesn't end the run.
	 *
	 * A real request ends at the first wp_die(), so only the output printed until then is kept as the response.
	 *
	 * @return callable
	 */
	public function get_die_handler(): callable {
		return function () {
			if ( null === $this->sent_response ) {
				$this->sent_response = (string) ob_get_contents();
			}
			throw new \Error( 'wp_die' );
		};
	}

	/**
	 * The parcel locker chosen before the 18+ product was added, as the dropoff block sends it.
	 *
	 * @return array<string, string>
	 */
	private function locker_extension_data(): array {
		return array(
			'deliveryDay'                 => '',
			'deliveryDayDate'             => '',
			'deliveryDayFrom'             => '',
			'deliveryDayTo'               => '',
			'deliveryDayPrice'            => '',
			'deliveryDayType'             => '',
			'dropoffPoints'               => '-409465',
			'dropoffPointsAddressCompany' => 'Pakketautomaat',
			'dropoffPointsAddress1'       => 'Weena',
			'dropoffPointsAddress2'       => '691',
			'dropoffPointsCity'           => 'ROTTERDAM',
			'dropoffPointsPostcode'       => '3013AM',
			'dropoffPointsCountry'        => 'NL',
			'dropoffPointsPartnerID'      => '',
			'dropoffPointsDate'           => '27-11-2026',
			'dropoffPointsTime'           => '',
			'dropoffPointsType'           => 'ParcelMachine',
		);
	}

	/**
	 * The customer's address.
	 *
	 * @return array<string, string>
	 */
	private function address(): array {
		return array(
			'first_name' => 'Jan',
			'last_name'  => 'Jansen',
			'address_1'  => 'Siriusdreef 3',
			'city'       => 'Hoofddorp',
			'postcode'   => '2132WT',
			'country'    => 'NL',
			'email'      => 'jan@example.com',
			'phone'      => '0612345678',
		);
	}

	/**
	 * The pickup type saved on an order, or null when the order has no pickup point.
	 *
	 * @param int $order_id Order ID.
	 *
	 * @return string|null
	 */
	private function saved_pickup_type( int $order_id ): ?string {
		$order = wc_get_order( $order_id );
		$this->assertInstanceOf( \WC_Order::class, $order );

		$meta = $order->get_meta( '_postnl_order_metadata' );

		return is_array( $meta ) ? ( $meta['frontend']['dropoff_points_type'] ?? null ) : null;
	}

	/**
	 * Put a simple product in the cart.
	 *
	 * @param bool $adults_only Whether the product is marked as 18+.
	 * @param bool $is_virtual  Whether the product is virtual, so it never ships.
	 */
	private function add_simple_product_to_cart( bool $adults_only, bool $is_virtual = false ): void {
		$product = new \WC_Product_Simple();
		$product->set_name( $adults_only ? 'Whisky' : 'Mug' );
		$product->set_regular_price( '10' );
		$product->set_status( 'publish' );
		$product->set_virtual( $is_virtual );
		if ( $adults_only ) {
			$product->update_meta_data( Single::ADULTS_ONLY_FIELD, 'yes' );
		}
		$this->post_ids[] = $product->save();

		$this->assertNotFalse( WC()->cart->add_to_cart( $product->get_id() ), 'The product must be in the cart.' );
	}

	/**
	 * Put one variation of a variable product in the cart.
	 *
	 * @param bool $parent_adults_only    Whether the parent product is marked as 18+.
	 * @param bool $variation_adults_only Whether the variation itself is marked as 18+.
	 */
	private function add_variation_to_cart( bool $parent_adults_only, bool $variation_adults_only ): void {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( array( 'Large' ) );
		$attribute->set_variation( true );

		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Wine' );
		$parent->set_status( 'publish' );
		$parent->set_attributes( array( $attribute ) );
		if ( $parent_adults_only ) {
			$parent->update_meta_data( Single::ADULTS_ONLY_FIELD, 'yes' );
		}
		$this->post_ids[] = $parent->save();

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_attributes( array( 'size' => 'Large' ) );
		$variation->set_regular_price( '12' );
		$variation->set_status( 'publish' );
		if ( $variation_adults_only ) {
			$variation->update_meta_data( Single::ADULTS_ONLY_FIELD, 'yes' );
		}
		$this->post_ids[] = $variation->save();
		\WC_Product_Variable::sync( $parent->get_id() );

		$this->assertNotFalse(
			WC()->cart->add_to_cart( $parent->get_id(), 1, $variation->get_id(), array( 'attribute_size' => 'Large' ) ),
			'The variation must be in the cart.'
		);
	}

	/**
	 * Fill the cart for a named case.
	 *
	 * @param string $cart Cart case name.
	 */
	private function fill_cart( string $cart ): void {
		switch ( $cart ) {
			case 'adults_only':
				$this->add_simple_product_to_cart( true );
				return;
			case 'normal':
				$this->add_simple_product_to_cart( false );
				return;
			case 'virtual_adults_only_with_normal':
				$this->add_simple_product_to_cart( true, true );
				$this->add_simple_product_to_cart( false );
				return;
			case 'virtual_normal_then_adults_only':
				$this->add_simple_product_to_cart( false, true );
				$this->add_simple_product_to_cart( true );
				return;
			case 'variation_marked_itself':
				$this->add_variation_to_cart( false, true );
				return;
			case 'variation_of_adults_only_parent':
				$this->add_variation_to_cart( true, false );
				return;
		}

		$this->fail( 'Unknown cart case: ' . $cart );
	}

	/**
	 * The pickup point a customer picked, as the blocks dropoff block sends it.
	 *
	 * @param string $type Pickup point type: Pickup for a retail point, ParcelMachine for a locker.
	 *
	 * @return array<string, string>
	 */
	private function pickup_extension_data( string $type ): array {
		$data = $this->locker_extension_data();

		if ( 'Pickup' === $type ) {
			$data['dropoffPoints']               = '176227';
			$data['dropoffPointsAddressCompany'] = 'Primera';
			$data['dropoffPointsType']           = 'Pickup';
		}

		return $data;
	}

	/**
	 * Place a blocks checkout order with a pickup point.
	 *
	 * Any refusal other than the locker rule fails the test.
	 *
	 * @param string $type Pickup point type.
	 *
	 * @return array{refused: bool, order_id: int, detail: string}
	 */
	private function place_blocks_order( string $type ): array {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'billing_address'  => $this->address(),
					'shipping_address' => $this->address(),
					'payment_method'   => 'bacs',
					'extensions'       => array( 'postnl' => $this->pickup_extension_data( $type ) ),
				)
			)
		);

		$response = rest_do_request( $request );
		$data     = (array) $response->get_data();
		$detail   = $response->get_status() . ' ' . wp_json_encode( $data );

		foreach ( wc_get_orders( array( 'status' => 'checkout-draft', 'return' => 'ids', 'limit' => -1 ) ) as $draft_id ) {
			$this->post_ids[] = (int) $draft_id;
		}

		if ( 200 === $response->get_status() && ! empty( $data['order_id'] ) ) {
			$this->post_ids[] = (int) $data['order_id'];

			return array(
				'refused'  => false,
				'order_id' => (int) $data['order_id'],
				'detail'   => $detail,
			);
		}

		$this->assertSame( 400, $response->get_status(), 'Only the locker rule may stop this order: ' . $detail );
		$this->assertSame( 'postnl_adults_only_parcel_locker', $data['code'] ?? '', 'Only the locker rule may stop this order: ' . $detail );
		$this->assertStringContainsString( '18+ products. Please choose another pickup point.', (string) ( $data['message'] ?? '' ) );

		return array(
			'refused'  => true,
			'order_id' => 0,
			'detail'   => $detail,
		);
	}

	/**
	 * Place a classic checkout order with a pickup point.
	 *
	 * Any refusal other than the locker rule fails the test.
	 *
	 * @param string $type Pickup point type.
	 *
	 * @return array{refused: bool, order_id: int, detail: string}
	 */
	private function place_classic_order( string $type ): array {
		$address = $this->address();
		$_POST   = array(
			'billing_first_name'                      => $address['first_name'],
			'billing_last_name'                       => $address['last_name'],
			'billing_address_1'                       => $address['address_1'],
			'billing_city'                            => $address['city'],
			'billing_postcode'                        => $address['postcode'],
			'billing_country'                         => $address['country'],
			'billing_email'                           => $address['email'],
			'billing_phone'                           => $address['phone'],
			'shipping_method'                         => array( 'flat_rate:' . $this->flat_rate_instance_id() ),
			'payment_method'                          => 'bacs',
			'woocommerce-process-checkout-nonce'      => wp_create_nonce( 'woocommerce-process_checkout' ),
			'postnl_option'                           => 'dropoff_points',
			'postnl_dropoff_points'                   => 'Pickup' === $type ? '176227' : '-409465',
			'postnl_dropoff_points_type'              => $type,
			'postnl_dropoff_points_address_company'   => 'Pickup' === $type ? 'Primera' : 'Pakketautomaat',
			'postnl_dropoff_points_address_address_1' => 'Weena',
			'postnl_dropoff_points_address_address_2' => '691',
			'postnl_dropoff_points_address_city'      => 'ROTTERDAM',
			'postnl_dropoff_points_address_postcode'  => '3013AM',
			'postnl_dropoff_points_address_country'   => 'NL',
			'postnl_dropoff_points_date'              => '27-11-2026',
		);
		$_REQUEST = $_POST;

		add_filter( 'wp_doing_ajax', '__return_true' );

		$this->sent_response = null;
		ob_start();
		try {
			WC()->checkout()->process_checkout();
		} catch ( \Error $e ) {
			$this->assertSame( 'wp_die', $e->getMessage() );
		} finally {
			$output = (string) ob_get_clean();
		}

		$this->assertNotNull( $this->sent_response, 'The classic checkout must end with wp_die(): ' . $output );
		$response = $this->sent_response;

		$result = json_decode( $response, true );
		$this->assertIsArray( $result, 'The classic checkout must answer with JSON: ' . $output );

		if ( 'success' === ( $result['result'] ?? '' ) ) {
			preg_match( '/order-received\/(\d+)/', (string) $result['redirect'], $matches );
			$this->assertNotEmpty( $matches, 'The order must be created: ' . $response );
			$this->post_ids[] = (int) $matches[1];

			return array(
				'refused'  => false,
				'order_id' => (int) $matches[1],
				'detail'   => $response,
			);
		}

		$this->assertSame( 'failure', $result['result'] ?? '', $response );
		$this->assertStringContainsString( '18+ products. Please choose another pickup point.', (string) ( $result['messages'] ?? '' ), 'Only the locker rule may stop this order: ' . $response );

		return array(
			'refused'  => true,
			'order_id' => 0,
			'detail'   => $response,
		);
	}

	/**
	 * Checkout, cart, pickup type and whether the order must be refused.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: bool}>
	 */
	public static function pickup_order_provider(): array {
		$cases = array(
			'18+ cart, retail point'                    => array( 'adults_only', 'Pickup', false ),
			'normal cart, locker'                       => array( 'normal', 'ParcelMachine', false ),
			'virtual 18+ with normal product, locker'   => array( 'virtual_adults_only_with_normal', 'ParcelMachine', false ),
			'18+ cart, locker'                          => array( 'adults_only', 'ParcelMachine', true ),
			'virtual product before an 18+ one, locker' => array( 'virtual_normal_then_adults_only', 'ParcelMachine', true ),
			'variation marked 18+ itself, locker'       => array( 'variation_marked_itself', 'ParcelMachine', true ),
			'variation of an 18+ product, locker'       => array( 'variation_of_adults_only_parent', 'ParcelMachine', true ),
			'variation marked 18+ itself, retail point' => array( 'variation_marked_itself', 'Pickup', false ),
		);

		$provider = array();
		foreach ( array( 'blocks', 'classic' ) as $checkout ) {
			foreach ( $cases as $name => $case ) {
				$provider[ $checkout . ': ' . $name ] = array_merge( array( $checkout ), $case );
			}
		}

		return $provider;
	}

	/**
	 * @dataProvider pickup_order_provider
	 * @testdox An order is refused only for a parcel locker with a cart that ships an 18+ product.
	 *
	 * @param string $checkout       Checkout: blocks or classic.
	 * @param string $cart           Cart case name.
	 * @param string $type           Pickup point type posted with the order.
	 * @param bool   $expect_refused Whether the order must be refused.
	 */
	public function test_order_refuses_only_a_parcel_locker_for_an_adults_only_cart( string $checkout, string $cart, string $type, bool $expect_refused ): void {
		$this->fill_cart( $cart );

		$result = 'blocks' === $checkout ? $this->place_blocks_order( $type ) : $this->place_classic_order( $type );

		$this->assertSame( $expect_refused, $result['refused'], $result['detail'] );

		if ( $expect_refused ) {
			foreach ( $this->post_ids as $post_id ) {
				if ( wc_get_order( $post_id ) ) {
					$this->assertNotSame( 'ParcelMachine', $this->saved_pickup_type( $post_id ), 'A refused order must not keep the locker.' );
				}
			}
			return;
		}

		$this->assertSame( $type, $this->saved_pickup_type( $result['order_id'] ), 'An allowed pickup point must be saved with the order.' );
	}

	/**
	 * The flat rate's instance ID in the test zone.
	 *
	 * @return int
	 */
	private function flat_rate_instance_id(): int {
		foreach ( $this->zone->get_shipping_methods() as $method ) {
			return (int) $method->get_instance_id();
		}

		$this->fail( 'The test zone has no flat rate.' );
	}
}
