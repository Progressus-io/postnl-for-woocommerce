<?php
/**
 * Integration tests for the blocks lookup keeping the saved shipping method.
 *
 * A lookup that loaded the session before a shipping rate save finished holds the
 * old choice. WooCommerce saves the whole session at shutdown, so the lookup puts
 * the saved choice back first.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Checkout_Blocks\Extend_Block_Core;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;

/**
 * Exercises Extend_Block_Core::keep_saved_shipping_methods() against the session table.
 */
class BlocksSessionRestoreTest extends IntegrationTestCase {

	/**
	 * The session WooCommerce had before the test.
	 *
	 * @var \WC_Session|null
	 */
	private $orig_session = null;

	/**
	 * Session handler the test swaps in.
	 *
	 * @var \WC_Session_Handler
	 */
	private $session;

	/**
	 * Customer id the test session saves under.
	 *
	 * @var string
	 */
	private $customer_id = '';

	/**
	 * User created by the test.
	 *
	 * @var int
	 */
	private $user_id = 0;

	/**
	 * Swap in a session handler that has not loaded anything yet.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orig_session = WC()->session;
		$this->session      = new \WC_Session_Handler();
		WC()->session       = $this->session;
	}

	/**
	 * Delete the session row and restore the global session and user.
	 */
	protected function tearDown(): void {
		if ( '' !== $this->customer_id ) {
			$this->session->delete_session( $this->customer_id );
		}

		WC()->session = $this->orig_session;
		wp_set_current_user( 0 );

		if ( $this->user_id ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $this->user_id );
		}

		parent::tearDown();
	}

	/**
	 * Point the test session at a guest customer with a session cookie.
	 */
	private function use_guest_session(): void {
		$this->customer_id = 't_' . substr( md5( uniqid( 'pr355', true ) ), 0, 30 );
		$this->set_session_property( '_customer_id', $this->customer_id );
		$this->set_session_property( '_has_cookie', true );
	}

	/**
	 * Point the test session at a logged-in customer, keyed by user id.
	 */
	private function use_customer_session(): void {
		$this->user_id = wp_insert_user(
			array(
				'user_login' => 'pr355_restore_' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => 'customer',
			)
		);
		wp_set_current_user( $this->user_id );

		$this->customer_id = (string) $this->user_id;
		$this->set_session_property( '_customer_id', $this->customer_id );
	}

	/**
	 * Set a protected property on the test session.
	 *
	 * @param string $name  Property name.
	 * @param mixed  $value Value.
	 */
	private function set_session_property( string $name, $value ): void {
		$property = new \ReflectionProperty( $this->session, $name );
		$property->setAccessible( true );
		$property->setValue( $this->session, $value );
	}

	/**
	 * Save the given choice to the session table, as the Store API rate save does.
	 *
	 * @param string[] $chosen Chosen rate ids.
	 */
	private function save_choice( array $chosen ): void {
		$this->session->set( 'chosen_shipping_methods', $chosen );
		$this->session->save_data();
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
	 * The choice stored in the session table for the test customer.
	 *
	 * @return mixed
	 */
	private function stored_choice() {
		wp_cache_delete( \WC_Cache_Helper::get_cache_prefix( WC_SESSION_CACHE_GROUP ) . $this->customer_id, WC_SESSION_CACHE_GROUP );
		$row = $this->session->get_session( $this->customer_id, array() );

		return isset( $row['chosen_shipping_methods'] ) ? maybe_unserialize( $row['chosen_shipping_methods'] ) : null;
	}

	/**
	 * @testdox A guest lookup that loaded the old choice saves the method the rate save stored.
	 */
	public function test_guest_lookup_keeps_the_saved_method(): void {
		$this->use_guest_session();
		$this->save_choice( array( 'free_shipping:2' ) );

		// The lookup loaded the session before the rate save, and the object cache still holds that copy.
		$this->session->set( 'chosen_shipping_methods', array( 'flat_rate:1' ) );
		$this->session->set( 'postnl_checkout_post_data', array( 'shipping_postcode' => '6591 BA' ) );
		wp_cache_set(
			\WC_Cache_Helper::get_cache_prefix( WC_SESSION_CACHE_GROUP ) . $this->customer_id,
			array( 'chosen_shipping_methods' => maybe_serialize( array( 'flat_rate:1' ) ) ),
			WC_SESSION_CACHE_GROUP
		);

		$this->handler()->keep_saved_shipping_methods();
		$this->session->save_data();

		$this->assertSame( array( 'free_shipping:2' ), $this->session->get( 'chosen_shipping_methods' ) );
		$this->assertSame( array( 'free_shipping:2' ), $this->stored_choice() );
	}

	/**
	 * @testdox A logged-in customer's lookup saves the method the rate save stored under the user id.
	 */
	public function test_customer_lookup_keeps_the_saved_method(): void {
		$this->use_customer_session();
		$this->save_choice( array( 'flat_rate:1' ) );

		$this->session->set( 'chosen_shipping_methods', array( 'free_shipping:2' ) );

		$this->handler()->keep_saved_shipping_methods();
		$this->session->save_data();

		$this->assertSame( array( 'flat_rate:1' ), $this->stored_choice() );
	}

	/**
	 * @testdox A lookup whose customer has no saved choice drops the choice it loaded.
	 */
	public function test_lookup_drops_a_choice_the_saved_session_lacks(): void {
		$this->use_guest_session();
		$this->session->set( 'postnl_checkout_post_data', array( 'shipping_postcode' => '6591 BA' ) );
		$this->session->save_data();

		$this->session->set( 'chosen_shipping_methods', array( 'flat_rate:1' ) );

		$this->handler()->keep_saved_shipping_methods();

		$this->assertNull( $this->session->get( 'chosen_shipping_methods' ) );
	}

	/**
	 * @testdox A request without a session cookie or user keeps its choice untouched.
	 */
	public function test_request_without_a_session_is_left_alone(): void {
		$this->session->set( 'chosen_shipping_methods', array( 'flat_rate:1' ) );

		$this->handler()->keep_saved_shipping_methods();

		$this->assertFalse( $this->session->has_session() );
		$this->assertSame( array( 'flat_rate:1' ), $this->session->get( 'chosen_shipping_methods' ) );
	}

	/**
	 * @testdox A session handler that doesn't extend WooCommerce's keeps its choice untouched.
	 */
	public function test_foreign_session_handler_is_left_alone(): void {
		$foreign = new class() extends \WC_Session {
			/**
			 * Report a loaded session.
			 *
			 * @return bool
			 */
			public function has_session() {
				return true;
			}

			/**
			 * Return a stored row that holds another choice.
			 *
			 * @param string $customer_id   Customer id.
			 * @param mixed  $default_value Value when no row exists.
			 *
			 * @return array
			 */
			public function get_session( $customer_id, $default_value = false ) {
				return array( 'chosen_shipping_methods' => maybe_serialize( array( 'free_shipping:2' ) ) );
			}
		};
		$foreign->set( 'chosen_shipping_methods', array( 'flat_rate:1' ) );
		WC()->session = $foreign;

		$this->handler()->keep_saved_shipping_methods();

		$this->assertSame( array( 'flat_rate:1' ), $foreign->get( 'chosen_shipping_methods' ) );
	}
}
