<?php
/**
 * Integration tests for what the order screen and the orders list show for a
 * Belgian store's 18+ order to the Netherlands.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Order\Single;
use PostNLWooCommerce\Product\Single as Product_Single;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;
use PostNLWooCommerce\Utils;

/**
 * @covers \PostNLWooCommerce\Order\Single::meta_box_html
 * @covers \PostNLWooCommerce\Utils::generate_shipping_options_html
 */
class BeStoreAdultsOnlyMetaBoxTest extends IntegrationTestCase {

	/**
	 * Backups of the WC options changed by setUp(), restored on teardown.
	 *
	 * @var array<string, mixed>
	 */
	private $orig_options = array();

	/**
	 * IDs of orders and products created during a test, removed on teardown.
	 *
	 * @var int[]
	 */
	private $post_ids = array();

	/**
	 * Configure a BE store.
	 */
	protected function setUp(): void {
		parent::setUp();

		$store = array(
			'woocommerce_default_country' => 'BE',
			'woocommerce_store_address'   => 'Wetstraat 16',
			'woocommerce_store_city'      => 'Brussel',
			'woocommerce_store_postcode'  => '1000',
			'woocommerce_weight_unit'     => 'kg',
		);

		foreach ( $store as $option => $value ) {
			$this->orig_options[ $option ] = get_option( $option );
			update_option( $option, $value );
		}

		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
	}

	/**
	 * Restore the store options and remove the fixtures.
	 */
	protected function tearDown(): void {
		foreach ( $this->orig_options as $option => $value ) {
			update_option( $option, $value );
		}

		foreach ( $this->post_ids as $post_id ) {
			wp_delete_post( $post_id, true );
		}

		parent::tearDown();
	}

	/**
	 * @testdox A BE store's 18+ order to NL shows ID Check ticked on the order screen and in the orders list.
	 */
	public function test_order_screen_and_orders_list_show_id_check(): void {
		$handler = new class() extends Single {

			/**
			 * Load the settings and meta key without registering hooks.
			 */
			public function __construct() {
				$this->settings  = Settings::get_instance();
				$this->meta_name = '_' . $this->prefix . 'order_metadata';
			}

			/**
			 * Register no hooks.
			 */
			public function init_hooks() {}
		};

		$order = wc_get_order( $this->make_order() );

		ob_start();
		$handler->meta_box_html( $order );
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/<input[^>]*id="postnl_id_check"[^>]*checked/', $html, 'The ID Check box must be shown and ticked.' );
		$this->assertSame( 'ID Check (18+)', Utils::generate_shipping_options_html( $handler->get_shipping_options( $order ), $order->get_id() ) );
	}

	/**
	 * Create an NL delivery order for one 18+ product.
	 *
	 * @return int Order ID.
	 */
	private function make_order(): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Widget' );
		$product->set_regular_price( '10' );
		$product->set_weight( '0.5' );
		$product->update_meta_data( Product_Single::ADULTS_ONLY_FIELD, 'yes' );
		$product->save();
		$this->post_ids[] = $product->get_id();

		$order = new \WC_Order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_shipping_first_name( 'Jan' );
		$order->set_shipping_last_name( 'Jansen' );
		$order->set_shipping_address_1( 'Main Street' );
		$order->set_shipping_city( 'Amsterdam' );
		$order->set_shipping_postcode( '1234AB' );
		$order->set_shipping_country( 'NL' );
		$order->update_meta_data( '_shipping_house_number', '9' );
		$order->add_product( $product, 1 );
		$order->save();
		$this->post_ids[] = $order->get_id();

		return $order->get_id();
	}
}
