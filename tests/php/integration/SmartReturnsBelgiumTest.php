<?php
/**
 * Integration tests for Smart Returns from and to Belgium on V4.
 *
 * Smart Returns run on V4, so the button is offered for NL and BE shipping
 * addresses with a validated API key, and a Belgian store's settings hide the reply
 * number choice and point to Smart Return.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Order\Single;
use PostNLWooCommerce\Rest_API\Legacy\Smart_Returns\Item_Info;
use PostNLWooCommerce\Rest_API\Service_Factory;
use PostNLWooCommerce\Shipping_Method\PostNL;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;

/**
 * Exercises the order screen button, the factory predicate and the BE settings form.
 */
class SmartReturnsBelgiumTest extends IntegrationTestCase {

	/**
	 * V4 key the tests validate.
	 */
	private const V4_KEY = 'test-v4-key';

	/**
	 * Option holding the hash of the validated sandbox V4 key.
	 */
	private const SANDBOX_HASH_OPTION = Settings::NEW_API_KEY_VALIDATED_HASH_OPTION . '_sandbox';

	/**
	 * Backup of the settings singleton's loaded option array.
	 *
	 * @var array
	 */
	private $orig_settings = array();

	/**
	 * Backup of the store options this test overrides.
	 *
	 * @var array
	 */
	private $orig_options = array();

	/**
	 * Orders created during the test.
	 *
	 * @var int[]
	 */
	private $order_ids = array();

	/**
	 * Enable Smart Return with a validated sandbox API key.
	 */
	protected function setUp(): void {
		parent::setUp();

		foreach ( array( 'woocommerce_default_country', 'woocommerce_store_address', 'woocommerce_store_city', 'woocommerce_store_postcode', self::SANDBOX_HASH_OPTION ) as $option ) {
			$this->orig_options[ $option ] = get_option( $option );
		}

		$settings            = Settings::get_instance();
		$this->orig_settings = $settings->settings;

		$settings->settings['environment_mode']      = 'sandbox';
		$settings->settings['api_keys_sandbox_new']  = self::V4_KEY;
		$settings->settings['activate_smart_return'] = 'yes';
		$settings->set_api_key_new_validated( true, self::V4_KEY );
	}

	/**
	 * Restore settings, store options and orders.
	 */
	protected function tearDown(): void {

		foreach ( $this->order_ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order ) {
				$order->delete( true );
			}
		}

		Settings::get_instance()->settings = $this->orig_settings;

		foreach ( $this->orig_options as $option => $value ) {
			if ( false === $value ) {
				delete_option( $option );
			} else {
				update_option( $option, $value );
			}
		}

		parent::tearDown();
	}

	/**
	 * Create an order shipped to the given country.
	 *
	 * @param string $country Shipping country.
	 *
	 * @return \WC_Order
	 */
	private function make_order( string $country ): \WC_Order {
		$order = new \WC_Order();
		$order->set_shipping_country( $country );
		$order->save();
		$this->order_ids[] = $order->get_id();

		return $order;
	}

	/**
	 * Render the Smart Return button area for an order shipped to the given country.
	 *
	 * @param string $country Shipping country.
	 *
	 * @return string
	 */
	private function button_html( string $country ): string {
		$single = new class() extends Single {
			/**
			 * Skip hook registration.
			 */
			public function init_hooks() {}
		};

		ob_start();
		$single->send_smart_return_email_html( $this->make_order( $country ) );

		return (string) ob_get_clean();
	}

	/**
	 * Build the PostNL settings form for a store in the given country.
	 *
	 * The shipping method registers admin hooks when it is built; they are
	 * removed again so no instance outlives the test.
	 *
	 * @param string $country Store country.
	 *
	 * @return array
	 */
	private function form_fields( string $country ): array {
		update_option( 'woocommerce_default_country', $country );

		$method = new PostNL();
		$method->init_form_fields();
		$fields = $method->form_fields;

		remove_filter( 'woocommerce_shipping_instance_form_fields_' . $method->id, array( $method, 'instance_form_fields' ), 10 );
		remove_action( 'woocommerce_update_options_shipping_' . $method->id, array( $method, 'process_admin_options' ) );
		remove_action( 'admin_enqueue_scripts', array( $method, 'enqueue_shipping_method_assets' ) );

		return $fields;
	}

	/**
	 * @testdox With a validated API key the Smart Return button shows for NL and BE addresses, and never for other countries.
	 */
	public function test_button_for_nl_and_be_addresses(): void {
		$this->assertStringContainsString( 'button-send-smart-return', $this->button_html( 'NL' ) );
		$this->assertStringContainsString( 'button-send-smart-return', $this->button_html( 'BE' ) );
		$this->assertStringNotContainsString( 'button-send-smart-return', $this->button_html( 'DE' ) );
	}

	/**
	 * @testdox Without a validated API key there is no Smart Return button.
	 */
	public function test_no_button_without_a_validated_key(): void {
		Settings::get_instance()->set_api_key_new_validated( false, null, true );

		$this->assertStringNotContainsString( 'button-send-smart-return', $this->button_html( 'NL' ) );
		$this->assertStringNotContainsString( 'button-send-smart-return', $this->button_html( 'BE' ) );
	}

	/**
	 * @testdox With Smart Return off, the button stays hidden.
	 */
	public function test_button_needs_smart_return_enabled(): void {
		Settings::get_instance()->settings['activate_smart_return'] = 'no';

		$this->assertStringNotContainsString( 'button-send-smart-return', $this->button_html( 'NL' ) );
		$this->assertStringNotContainsString( 'button-send-smart-return', $this->button_html( 'BE' ) );
	}

	/**
	 * @testdox Saving a BE store's settings keeps the hidden reply number values.
	 */
	public function test_saving_be_settings_keeps_hidden_values(): void {
		update_option( 'woocommerce_default_country', 'BE' );

		$option = 'woocommerce_' . POSTNL_SETTINGS_ID . '_settings';
		$stored = get_option( $option );
		update_option(
			$option,
			array_merge(
				is_array( $stored ) ? $stored : array(),
				array(
					'return_address_or_reply_no' => 'no',
					'freepost_zip'               => '9999ZZ',
					'freepost_city'              => 'Freepost City',
				)
			)
		);

		$method = new class() extends PostNL {
			/**
			 * Run only the WooCommerce settings save, without the key validation call.
			 */
			public function save_form(): void {
				\WC_Shipping_Method::process_admin_options();
			}
		};
		remove_filter( 'woocommerce_shipping_instance_form_fields_' . $method->id, array( $method, 'instance_form_fields' ), 10 );
		remove_action( 'woocommerce_update_options_shipping_' . $method->id, array( $method, 'process_admin_options' ) );
		remove_action( 'admin_enqueue_scripts', array( $method, 'enqueue_shipping_method_assets' ) );

		$this->assertArrayNotHasKey( 'freepost_zip', $method->get_form_fields() );

		$_POST = array( $method->get_field_key( 'return_address_street' ) => 'Meir' );
		$method->save_form();
		$_POST = array();

		$saved = get_option( $option );

		if ( false === $stored ) {
			delete_option( $option );
		} else {
			update_option( $option, $stored );
		}

		$this->assertSame( 'Meir', $saved['return_address_street'] );
		$this->assertSame( 'no', $saved['return_address_or_reply_no'] );
		$this->assertSame( '9999ZZ', $saved['freepost_zip'] );
		$this->assertSame( 'Freepost City', $saved['freepost_city'] );
	}

	/**
	 * @testdox has_validated_key() follows the validated API key of the current environment.
	 */
	public function test_has_validated_key_follows_the_settings(): void {
		$settings = Settings::get_instance();

		$this->assertTrue( ( new Service_Factory( $settings ) )->has_validated_key() );

		$settings->settings['api_keys_sandbox_new'] = 'another-key';
		$this->assertFalse( ( new Service_Factory( $settings ) )->has_validated_key(), 'A key that was not validated does not count.' );

		$settings->settings['environment_mode'] = 'production';
		$this->assertFalse( ( new Service_Factory( $settings ) )->has_validated_key(), 'A sandbox validation does not count in production.' );
	}

	/**
	 * @testdox A BE store's settings hide the reply number choice; an NL store keeps it.
	 */
	public function test_be_store_hides_reply_number_choice(): void {
		$be = $this->form_fields( 'BE' );

		$this->assertArrayNotHasKey( 'return_address_or_reply_no', $be );
		$this->assertArrayNotHasKey( 'freepost_zip', $be );
		$this->assertArrayNotHasKey( 'freepost_city', $be );
		$this->assertArrayHasKey( 'return_address_street', $be );
		$this->assertArrayHasKey( 'return_address_zip', $be );
		$this->assertArrayHasKey( 'return_address_city', $be );

		$nl = $this->form_fields( 'NL' );

		$this->assertArrayHasKey( 'return_address_or_reply_no', $nl );
		$this->assertArrayHasKey( 'freepost_zip', $nl );
		$this->assertArrayHasKey( 'return_replynumber', $nl );
	}

	/**
	 * @testdox A BE store's settings note says label in the box is gone and points to Smart Return.
	 */
	public function test_be_store_note(): void {
		$this->assertSame(
			'Label in the box is not available with the new PostNL APIs. You can offer returns with Smart Return. Returns are sent to your return address below.',
			$this->form_fields( 'BE' )['return_settings_title']['description']
		);
	}

	/**
	 * @testdox The Smart Returns item info names a Belgian store as BE, which routes it to the home return address.
	 */
	public function test_item_info_reports_a_belgian_store(): void {
		update_option( 'woocommerce_default_country', 'BE' );
		update_option( 'woocommerce_store_address', 'Meir 1' );
		update_option( 'woocommerce_store_city', 'Antwerpen' );
		update_option( 'woocommerce_store_postcode', '2000' );

		$order = $this->make_order( 'NL' );
		$order->set_shipping_address_1( 'Hoofdstraat 1' );
		$order->set_shipping_postcode( '6591BA' );
		$order->set_shipping_city( 'Gennep' );
		$order->save();

		$this->assertSame( 'BE', ( new Item_Info( $order ) )->store['country'] );
	}
}
