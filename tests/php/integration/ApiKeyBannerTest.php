<?php
/**
 * Integration tests for the new API key banner: which banner shows for each
 * NewKey state, the screens it shows on, "Remind me later", the old dismissed
 * meta, the AJAX handler and the Dutch copy for nl_NL and nl_BE.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Admin\Api_Key_Banner;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;
use RuntimeException;

/**
 * Renders the banner on real admin screens for real users.
 */
class ApiKeyBannerTest extends IntegrationTestCase {

	const OLD_KEY = 'OLD-KEY-123';
	const NEW_KEY = 'NEW-KEY-456';

	/**
	 * Users created by the test, deleted on teardown.
	 *
	 * @var int[]
	 */
	private $user_ids = array();

	/**
	 * Global state restored on teardown.
	 *
	 * @var array<string, mixed>
	 */
	private $backup = array();

	/**
	 * Set up test fixtures.
	 */
	protected function setUp(): void {
		parent::setUp();

		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$this->backup = array(
			'country'        => get_option( 'woocommerce_default_country' ),
			'validated_hash' => get_option( Settings::NEW_API_KEY_VALIDATED_HASH_OPTION ),
			'settings'       => Settings::get_instance()->settings,
			'user'           => get_current_user_id(),
			'get'            => $_GET,
			'request'        => $_REQUEST,
			'globals'        => array(
				'current_screen' => $GLOBALS['current_screen'] ?? null,
				'typenow'        => $GLOBALS['typenow'] ?? null,
				'taxnow'         => $GLOBALS['taxnow'] ?? null,
			),
		);

		update_option( 'woocommerce_default_country', 'NL' );
		wp_set_current_user( $this->create_user( 'administrator' ) );
	}

	/**
	 * Tear down test fixtures.
	 */
	protected function tearDown(): void {
		remove_filter( 'postnl_api_key_banner_final_reminder_enabled', '__return_true' );
		wp_dequeue_script( 'postnl-new-api-key-banner' );
		wp_deregister_script( 'postnl-new-api-key-banner' );

		$_GET     = $this->backup['get'];
		$_REQUEST = $this->backup['request'];

		foreach ( $this->backup['globals'] as $name => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $name ] );
			} else {
				$GLOBALS[ $name ] = $value;
			}
		}

		wp_set_current_user( $this->backup['user'] );

		foreach ( $this->user_ids as $user_id ) {
			wp_delete_user( $user_id );
		}

		Settings::get_instance()->settings = $this->backup['settings'];
		update_option( 'woocommerce_default_country', $this->backup['country'] );

		if ( false === $this->backup['validated_hash'] ) {
			delete_option( Settings::NEW_API_KEY_VALIDATED_HASH_OPTION );
		} else {
			update_option( Settings::NEW_API_KEY_VALIDATED_HASH_OPTION, $this->backup['validated_hash'] );
		}

		parent::tearDown();
	}

	/**
	 * Create a user that can manage WooCommerce unless the role is given without it.
	 *
	 * @param string $role       User role.
	 * @param bool   $can_manage Whether to grant manage_woocommerce.
	 *
	 * @return int
	 */
	private function create_user( string $role, bool $can_manage = true ): int {
		$user_id = wp_insert_user(
			array(
				'user_login' => 'postnl_banner_' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);

		$this->assertIsInt( $user_id );
		$this->user_ids[] = $user_id;

		if ( $can_manage ) {
			( new \WP_User( $user_id ) )->add_cap( 'manage_woocommerce' );
		}

		return $user_id;
	}

	/**
	 * Put the plugin in the given NewKey state for production.
	 *
	 * @param string $state NewKey header value: No, Same, Entered or Yes.
	 */
	private function set_new_key_state( string $state ): void {
		$new_keys = array(
			'No'      => '',
			'Same'    => self::OLD_KEY,
			'Entered' => self::NEW_KEY,
			'Yes'     => self::NEW_KEY,
		);

		$settings           = Settings::get_instance();
		$settings->settings = array_merge(
			is_array( $settings->settings ) ? $settings->settings : array(),
			array(
				'environment_mode' => 'production',
				'api_keys'         => self::OLD_KEY,
				'api_keys_new'     => $new_keys[ $state ],
			)
		);
		$settings->set_api_key_new_validated( 'Yes' === $state, self::NEW_KEY, false );

		$this->assertSame( $state, $settings->get_new_key_header_value(), 'Precondition: the NewKey state is set.' );
	}

	/**
	 * Switch to an admin screen.
	 *
	 * @param string $screen_id Screen ID.
	 * @param array  $query     Query arguments for the request.
	 */
	private function go_to_screen( string $screen_id, array $query = array() ): void {
		$_GET = array_merge( $this->backup['get'], $query );

		set_current_screen( $screen_id );
	}

	/**
	 * Run a callback with a fresh banner hooked onto otherwise empty banner hooks.
	 *
	 * Firing the real hooks proves the banner registers its callbacks, while
	 * emptying them first keeps WooCommerce's admin callbacks out of the test.
	 *
	 * @param callable $callback Receives the banner.
	 *
	 * @return mixed What the callback returns.
	 */
	private function with_banner( callable $callback ) {
		global $wp_filter;

		$hooks = array( 'admin_notices', 'admin_enqueue_scripts', 'wp_ajax_' . Api_Key_Banner::AJAX_ACTION );
		$saved = array();

		foreach ( $hooks as $hook ) {
			$saved[ $hook ] = $wp_filter[ $hook ] ?? null;
			unset( $wp_filter[ $hook ] );
		}

		try {
			return $callback( new Api_Key_Banner() );
		} finally {
			foreach ( $saved as $hook => $original ) {
				if ( null === $original ) {
					unset( $wp_filter[ $hook ] );
				} else {
					$wp_filter[ $hook ] = $original;
				}
			}
		}
	}

	/**
	 * A banner whose hooks are already removed again.
	 *
	 * @return Api_Key_Banner
	 */
	private function banner(): Api_Key_Banner {
		return $this->with_banner(
			static function ( Api_Key_Banner $banner ) {
				return $banner;
			}
		);
	}

	/**
	 * Render the banner through the admin_notices action.
	 *
	 * @return string
	 */
	private function render(): string {
		return $this->with_banner(
			static function () {
				ob_start();
				do_action( 'admin_notices' );

				return (string) ob_get_clean();
			}
		);
	}

	/**
	 * Run the admin_enqueue_scripts action for a screen.
	 *
	 * @param string $hook_suffix Admin page hook.
	 */
	private function enqueue( string $hook_suffix ): void {
		$this->with_banner(
			static function () use ( $hook_suffix ) {
				do_action( 'admin_enqueue_scripts', $hook_suffix );
			}
		);
	}

	/**
	 * Run a callback with the plugin translations loaded for a locale.
	 *
	 * The plugin only boots its hooks for NL and BE stores, so the textdomain path
	 * is registered here when the test site booted without it.
	 *
	 * @param string   $locale   Admin locale.
	 * @param callable $callback Runs in that locale.
	 *
	 * @return mixed What the callback returns.
	 */
	private function in_locale( string $locale, callable $callback ) {
		$use_locale = static function () use ( $locale ) {
			return $locale;
		};

		load_plugin_textdomain( 'postnl-for-woocommerce', false, dirname( POSTNL_WC_PLUGIN_BASENAME ) . '/languages' );
		add_filter( 'pre_determine_locale', $use_locale );
		unload_textdomain( 'postnl-for-woocommerce', true );

		try {
			return $callback();
		} finally {
			remove_filter( 'pre_determine_locale', $use_locale );
			unload_textdomain( 'postnl-for-woocommerce', true );
			\WP_Translation_Controller::get_instance()->set_locale( determine_locale() );
		}
	}

	/**
	 * Render the banner with the plugin translations loaded for a locale.
	 *
	 * @param string $locale Admin locale.
	 *
	 * @return string
	 */
	private function render_in_locale( string $locale ): string {
		return $this->in_locale(
			$locale,
			function () {
				return $this->render();
			}
		);
	}

	/**
	 * The data-banner value of the rendered banner, or an empty string when none renders.
	 *
	 * @return string
	 */
	private function rendered_banner(): string {
		return preg_match( '/data-banner="([^"]+)"/', $this->render(), $matches ) ? $matches[1] : '';
	}

	/**
	 * Call the AJAX action, turning wp_die() into an exception.
	 *
	 * @param string $nonce Nonce to send.
	 *
	 * @return array{output: string, die: mixed} The JSON printed and the message passed to wp_die().
	 */
	private function call_remind_later_ajax( string $nonce ): array {
		$die_message = null;
		$die_handler = static function () use ( &$die_message ) {
			return static function ( $message ) use ( &$die_message ) {
				$die_message = $message;
				throw new RuntimeException( 'wp_die' );
			};
		};

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die_handler );
		$_REQUEST['nonce'] = $nonce;

		ob_start();
		try {
			$this->with_banner(
				static function () {
					do_action( 'wp_ajax_' . Api_Key_Banner::AJAX_ACTION );
				}
			);
		} catch ( RuntimeException $e ) {
			if ( 'wp_die' !== $e->getMessage() ) {
				throw $e;
			}
		} finally {
			$output = (string) ob_get_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $die_handler );
		}

		return array(
			'output' => $output,
			'die'    => $die_message,
		);
	}

	/**
	 * @testdox NewKey $state shows the matching banner on the orders list.
	 * @dataProvider state_provider
	 *
	 * @param string $state    NewKey header value.
	 * @param string $expected Expected banner.
	 * @param string $copy     Text the banner must contain.
	 */
	public function test_banner_follows_the_new_key_state( string $state, string $expected, string $copy ): void {
		$this->set_new_key_state( $state );
		$this->go_to_screen( 'woocommerce_page_wc-orders' );

		$html = $this->render();

		if ( '' === $expected ) {
			$this->assertSame( '', $html, 'No banner once a new key passed the key check.' );
			return;
		}

		$this->assertStringContainsString( 'class="notice notice-warning postnl-new-api-key-banner"', $html );
		$this->assertStringContainsString( 'data-banner="' . $expected . '"', $html );
		$this->assertStringContainsString( $copy, $html );
		$this->assertStringContainsString( 'href="' . Settings::SELF_SERVICE_URL . '"', $html );
		$this->assertStringContainsString( 'Request API key', $html );
		$this->assertStringContainsString( 'class="button button-secondary postnl-new-api-key-remind"', $html );
		$this->assertStringContainsString( 'Remind me later', $html );
		$this->assertStringNotContainsString( 'Dismiss', $html, 'The banner has no dismiss button.' );

		$this->assertSame( 1, preg_match( '/data-nonce="([^"]+)"/', $html, $nonce ) );
		$this->assertNotFalse( wp_verify_nonce( $nonce[1], Api_Key_Banner::NONCE_ACTION ), 'The button sends a valid nonce.' );
	}

	/**
	 * NewKey states, the banner each gets and a phrase from its copy.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function state_provider(): array {
		return array(
			'No'      => array( 'No', Api_Key_Banner::BANNER_REQUEST_KEY, 'you have not yet requested a new API key' ),
			'Entered' => array( 'Entered', Api_Key_Banner::BANNER_REQUEST_KEY, 'you have not yet requested a new API key' ),
			'Same'    => array( 'Same', Api_Key_Banner::BANNER_SAME_KEY, 'filled in the old API key in the new API key field' ),
			'Yes'     => array( 'Yes', '', '' ),
		);
	}

	/**
	 * @testdox The final reminder replaces banners A and B for NewKey $state.
	 * @dataProvider final_reminder_provider
	 *
	 * @param string $state    NewKey header value.
	 * @param string $expected Expected banner.
	 */
	public function test_final_reminder_replaces_banners_a_and_b( string $state, string $expected ): void {
		$this->set_new_key_state( $state );
		$this->go_to_screen( 'edit-shop_order' );

		$this->assertSame( $expected, $this->rendered_banner(), 'Before the switch.' );

		add_filter( 'postnl_api_key_banner_final_reminder_enabled', '__return_true' );

		$this->assertSame( '' === $expected ? '' : Api_Key_Banner::BANNER_FINAL_REMINDER, $this->rendered_banner(), 'After the switch.' );
	}

	/**
	 * NewKey states and the banner each gets before the final reminder is switched on.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function final_reminder_provider(): array {
		return array(
			'No'      => array( 'No', Api_Key_Banner::BANNER_REQUEST_KEY ),
			'Entered' => array( 'Entered', Api_Key_Banner::BANNER_REQUEST_KEY ),
			'Same'    => array( 'Same', Api_Key_Banner::BANNER_SAME_KEY ),
			'Yes'     => array( 'Yes', '' ),
		);
	}

	/**
	 * @testdox The banner shows on $_dataName.
	 * @dataProvider shown_screen_provider
	 *
	 * @param string $screen_id Screen ID.
	 * @param array  $query     Query arguments.
	 */
	public function test_banner_shows_on_the_settings_page_and_orders_list( string $screen_id, array $query ): void {
		$this->set_new_key_state( 'No' );
		$this->go_to_screen( $screen_id, $query );

		$this->assertSame( Api_Key_Banner::BANNER_REQUEST_KEY, $this->rendered_banner() );
	}

	/**
	 * Screens the banner shows on.
	 *
	 * @return array<string, array{string, array}>
	 */
	public static function shown_screen_provider(): array {
		return array(
			'the PostNL settings page'     => array( 'woocommerce_page_wc-settings', array( 'section' => 'postnl' ) ),
			'the legacy orders list'       => array( 'edit-shop_order', array() ),
			'the HPOS orders list'         => array( 'woocommerce_page_wc-orders', array() ),
			'the filtered HPOS order list' => array( 'woocommerce_page_wc-orders', array( 'status' => 'wc-processing' ) ),
		);
	}

	/**
	 * @testdox The banner does not show on $_dataName.
	 * @dataProvider hidden_screen_provider
	 *
	 * @param string $screen_id Screen ID.
	 * @param array  $query     Query arguments.
	 */
	public function test_banner_does_not_show_on_other_admin_pages( string $screen_id, array $query ): void {
		$this->set_new_key_state( 'No' );
		$this->go_to_screen( $screen_id, $query );

		$this->assertSame( '', $this->render() );
	}

	/**
	 * Screens the banner does not show on.
	 *
	 * @return array<string, array{string, array}>
	 */
	public static function hidden_screen_provider(): array {
		return array(
			'the dashboard'                    => array( 'dashboard', array() ),
			'the plugins page'                 => array( 'plugins', array() ),
			'the posts list'                   => array( 'edit-post', array() ),
			'the products list'                => array( 'edit-product', array() ),
			'the general WooCommerce settings' => array( 'woocommerce_page_wc-settings', array() ),
			'another shipping section'         => array( 'woocommerce_page_wc-settings', array( 'section' => 'flat_rate' ) ),
			'a legacy order edit page'         => array( 'shop_order', array() ),
			'an HPOS order edit page'          => array( 'woocommerce_page_wc-orders', array( 'action' => 'edit' ) ),
			'the HPOS new order page'          => array( 'woocommerce_page_wc-orders', array( 'action' => 'new' ) ),
		);
	}

	/**
	 * @testdox The banner is hidden for users who cannot manage WooCommerce.
	 */
	public function test_banner_is_hidden_without_manage_woocommerce(): void {
		$this->set_new_key_state( 'No' );
		$this->go_to_screen( 'edit-shop_order' );
		wp_set_current_user( $this->create_user( 'editor', false ) );

		$this->assertSame( '', $this->render() );
	}

	/**
	 * @testdox Remind me later hides the banner for 24 hours, then it comes back.
	 */
	public function test_remind_later_hides_the_banner_for_24_hours(): void {
		$this->set_new_key_state( 'No' );
		$this->go_to_screen( 'woocommerce_page_wc-orders' );
		$user_id = get_current_user_id();

		$this->banner()->remind_later( $user_id );
		$this->assertSame( '', $this->rendered_banner(), 'Hidden right after the click.' );

		$this->assertNotFalse( update_user_option( $user_id, Api_Key_Banner::USER_OPTION_REMIND_LATER, time() - DAY_IN_SECONDS + MINUTE_IN_SECONDS ) );
		$this->assertSame( '', $this->rendered_banner(), 'Still hidden a minute before 24 hours.' );

		$this->assertNotFalse( update_user_option( $user_id, Api_Key_Banner::USER_OPTION_REMIND_LATER, time() - DAY_IN_SECONDS - 1 ) );
		$this->assertSame( Api_Key_Banner::BANNER_REQUEST_KEY, $this->rendered_banner(), 'Back after 24 hours.' );
	}

	/**
	 * @testdox Remind me later only hides the banner for the user who clicked it.
	 */
	public function test_remind_later_is_per_user(): void {
		$this->set_new_key_state( 'Same' );
		$this->go_to_screen( 'edit-shop_order' );

		$this->banner()->remind_later( get_current_user_id() );
		$this->assertSame( '', $this->rendered_banner() );

		wp_set_current_user( $this->create_user( 'shop_manager' ) );
		$this->assertSame( Api_Key_Banner::BANNER_SAME_KEY, $this->rendered_banner(), 'Another user still sees the banner.' );
	}

	/**
	 * @testdox Logging in again does not bring the banner back within 24 hours.
	 */
	public function test_login_does_not_reset_remind_later(): void {
		$this->set_new_key_state( 'No' );
		$this->go_to_screen( 'edit-shop_order' );
		$user = wp_get_current_user();

		$this->banner()->remind_later( $user->ID );
		do_action( 'wp_login', $user->user_login, $user );

		$this->assertNotEmpty( get_user_option( Api_Key_Banner::USER_OPTION_REMIND_LATER, $user->ID ) );
		$this->assertSame( '', $this->rendered_banner() );
	}

	/**
	 * @testdox The dismissed and remind-later meta from the previous banner do not hide this one.
	 */
	public function test_old_banner_meta_does_not_hide_the_banner(): void {
		$this->set_new_key_state( 'No' );
		$this->go_to_screen( 'woocommerce_page_wc-settings', array( 'section' => 'postnl' ) );
		$user_id = get_current_user_id();

		$this->assertNotFalse( update_user_meta( $user_id, 'postnl_new_api_key_banner_dismissed', 1 ) );
		$this->assertNotFalse( update_user_meta( $user_id, 'postnl_new_api_key_banner_remind_later', time() ) );

		$this->assertSame( Api_Key_Banner::BANNER_REQUEST_KEY, $this->rendered_banner() );
	}

	/**
	 * @testdox The Remind me later script loads only where a banner shows.
	 */
	public function test_script_loads_only_with_a_banner(): void {
		$this->set_new_key_state( 'No' );

		$this->go_to_screen( 'dashboard' );
		$this->enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( 'postnl-new-api-key-banner' ), 'Not on the dashboard.' );

		$this->set_new_key_state( 'Yes' );
		$this->go_to_screen( 'edit-shop_order' );
		$this->enqueue( 'edit.php' );
		$this->assertFalse( wp_script_is( 'postnl-new-api-key-banner' ), 'Not once the new key is in place.' );

		$this->set_new_key_state( 'Entered' );
		$this->enqueue( 'edit.php' );
		$this->assertTrue( wp_script_is( 'postnl-new-api-key-banner' ), 'On the orders list with a banner.' );
	}

	/**
	 * @testdox The Remind me later AJAX call stores the click time for the current user.
	 */
	public function test_remind_later_ajax_stores_the_click_time(): void {
		$user_id = get_current_user_id();
		$before  = time();

		$response = $this->call_remind_later_ajax( wp_create_nonce( Api_Key_Banner::NONCE_ACTION ) );

		$this->assertSame( array( 'success' => true ), json_decode( $response['output'], true ) );

		$stored = (int) get_user_option( Api_Key_Banner::USER_OPTION_REMIND_LATER, $user_id );
		$this->assertGreaterThanOrEqual( $before, $stored );
		$this->assertLessThanOrEqual( time(), $stored );
	}

	/**
	 * @testdox The Remind me later AJAX call is refused without a valid nonce.
	 */
	public function test_remind_later_ajax_needs_a_valid_nonce(): void {
		$response = $this->call_remind_later_ajax( 'invalid' );

		$this->assertSame( -1, $response['die'], 'check_ajax_referer() stops the request.' );
		$this->assertSame( '', $response['output'] );
		$this->assertFalse( get_user_option( Api_Key_Banner::USER_OPTION_REMIND_LATER, get_current_user_id() ) );
	}

	/**
	 * @testdox The Remind me later AJAX call is refused for users who cannot manage WooCommerce, even with a valid nonce.
	 */
	public function test_remind_later_ajax_needs_manage_woocommerce(): void {
		$user_id = $this->create_user( 'editor', false );
		wp_set_current_user( $user_id );

		$response = $this->call_remind_later_ajax( wp_create_nonce( Api_Key_Banner::NONCE_ACTION ) );

		$this->assertSame(
			array(
				'success' => false,
				'data'    => array( 'message' => 'forbidden' ),
			),
			json_decode( $response['output'], true )
		);
		$this->assertFalse( get_user_option( Api_Key_Banner::USER_OPTION_REMIND_LATER, $user_id ) );
	}

	/**
	 * @testdox The $_dataName banner is in Dutch for nl_NL and nl_BE admins.
	 * @dataProvider dutch_provider
	 *
	 * @param string $locale         Admin locale.
	 * @param string $state          NewKey header value.
	 * @param bool   $final_reminder Whether the final reminder is switched on.
	 * @param string $copy           Dutch phrase the banner must contain.
	 */
	public function test_banner_is_in_dutch( string $locale, string $state, bool $final_reminder, string $copy ): void {
		$this->set_new_key_state( $state );
		$this->go_to_screen( 'edit-shop_order' );

		if ( $final_reminder ) {
			add_filter( 'postnl_api_key_banner_final_reminder_enabled', '__return_true' );
		}

		$html = $this->render_in_locale( $locale );

		$this->assertStringContainsString( $copy, $html );
		$this->assertStringContainsString( 'API-key aanvragen', $html );
		$this->assertStringContainsString( 'Herinner me later', $html );
		$this->assertStringNotContainsString( 'Request API key', $html );
		$this->assertStringNotContainsStringIgnoringCase( 'september', $html );
	}

	/**
	 * @testdox On Dutch (Belgium) only the banner is in Dutch; the rest of the plugin keeps its 5.9.14 text.
	 */
	public function test_nl_be_keeps_other_plugin_text_unchanged(): void {
		$this->set_new_key_state( 'No' );
		$this->go_to_screen( 'edit-shop_order' );

		$read = static function () {
			return array(
				__( 'Delivery', 'postnl-for-woocommerce' ),
				__( 'Pickup', 'postnl-for-woocommerce' ),
				__( 'Remind me later', 'postnl-for-woocommerce' ),
			);
		};

		$result = $this->in_locale(
			'nl_BE',
			function () use ( $read ) {
				return array(
					'before' => $read(),
					'html'   => $this->render(),
					'after'  => $read(),
				);
			}
		);

		$unchanged = array( 'Delivery', 'Pickup', 'Remind me later' );

		$this->assertSame( $unchanged, $result['before'], 'Checkout and other plugin text is not translated on nl_BE, as in 5.9.14.' );
		$this->assertStringContainsString( 'Herinner me later', $result['html'], 'The banner is in Dutch.' );
		$this->assertSame( $unchanged, $result['after'], 'Rendering the banner leaves the rest of the request untouched.' );
		$this->assertFalse( has_filter( 'gettext_postnl-for-woocommerce' ), 'The banner translation filter is removed after rendering.' );
	}

	/**
	 * @testdox In sandbox mode the banner follows the sandbox keys, not the production ones.
	 */
	public function test_banner_follows_the_sandbox_keys_in_sandbox_mode(): void {
		$sandbox_hash = get_option( Settings::NEW_API_KEY_VALIDATED_HASH_OPTION . '_sandbox' );
		$this->set_new_key_state( 'Yes' );
		$this->go_to_screen( 'edit-shop_order' );

		$settings           = Settings::get_instance();
		$settings->settings = array_merge(
			$settings->settings,
			array(
				'environment_mode'     => 'sandbox',
				'api_keys_sandbox'     => 'OLD-SANDBOX-123',
				'api_keys_sandbox_new' => 'NEW-SANDBOX-456',
			)
		);

		try {
			$settings->set_api_key_new_validated( false, null, true );
			$this->assertSame( Api_Key_Banner::BANNER_REQUEST_KEY, $this->rendered_banner(), 'A validated production key does not count in sandbox mode.' );

			$settings->set_api_key_new_validated( true, 'NEW-SANDBOX-456', true );
			$this->assertSame( '', $this->rendered_banner(), 'A validated sandbox key hides it in sandbox mode.' );

			$settings->settings['api_keys_sandbox_new'] = 'OLD-SANDBOX-123';
			$this->assertSame( Api_Key_Banner::BANNER_SAME_KEY, $this->rendered_banner(), 'The old sandbox key in the new sandbox field shows banner B.' );
		} finally {
			if ( false === $sandbox_hash ) {
				delete_option( Settings::NEW_API_KEY_VALIDATED_HASH_OPTION . '_sandbox' );
			} else {
				update_option( Settings::NEW_API_KEY_VALIDATED_HASH_OPTION . '_sandbox', $sandbox_hash );
			}
		}
	}

	/**
	 * @testdox A fresh install without an old key gets banner A until its new key passes the key check.
	 */
	public function test_fresh_install_without_an_old_key_gets_banner_a_until_the_new_key_passes(): void {
		$this->set_new_key_state( 'No' );
		$this->go_to_screen( 'edit-shop_order' );

		$settings                       = Settings::get_instance();
		$settings->settings['api_keys'] = '';

		$this->assertSame( Api_Key_Banner::BANNER_REQUEST_KEY, $this->rendered_banner(), 'No keys at all.' );

		$settings->settings['api_keys_new'] = self::NEW_KEY;
		$this->assertSame( Api_Key_Banner::BANNER_REQUEST_KEY, $this->rendered_banner(), 'A new key that has not passed the key check.' );

		$settings->set_api_key_new_validated( true, self::NEW_KEY, false );
		$this->assertSame( '', $this->rendered_banner(), 'Gone once the new key passes.' );
	}

	/**
	 * @testdox The banner stays on the HPOS orders list after the Filter button adds action=-1 to the URL.
	 */
	public function test_banner_shows_on_the_filtered_hpos_list_with_an_empty_bulk_action(): void {
		$this->set_new_key_state( 'No' );
		$this->go_to_screen( 'woocommerce_page_wc-orders', array( 'action' => '-1', 'status' => 'all' ) );

		$this->assertSame( Api_Key_Banner::BANNER_REQUEST_KEY, $this->rendered_banner() );
	}

	/**
	 * @testdox Remind me later on the orders list also hides the banner on the PostNL settings page.
	 */
	public function test_remind_later_hides_the_banner_on_both_screens(): void {
		$this->set_new_key_state( 'No' );
		$this->go_to_screen( 'woocommerce_page_wc-settings', array( 'section' => 'postnl' ) );
		$this->assertSame( Api_Key_Banner::BANNER_REQUEST_KEY, $this->rendered_banner(), 'Shown on the settings page before the click.' );

		$this->go_to_screen( 'woocommerce_page_wc-orders' );
		$this->banner()->remind_later( get_current_user_id() );

		$this->go_to_screen( 'woocommerce_page_wc-settings', array( 'section' => 'postnl' ) );
		$this->assertSame( '', $this->rendered_banner(), 'Hidden on the settings page after the click.' );
	}

	/**
	 * @testdox The Remind me later script is not loaded while the banner is hidden for 24 hours.
	 */
	public function test_script_does_not_load_while_reminding_later(): void {
		$this->set_new_key_state( 'No' );
		$this->go_to_screen( 'edit-shop_order' );
		$this->banner()->remind_later( get_current_user_id() );

		$this->enqueue( 'edit.php' );

		$this->assertFalse( wp_script_is( 'postnl-new-api-key-banner' ) );
	}

	/**
	 * @testdox The Remind me later script gets the admin-ajax URL and the banner's AJAX action.
	 */
	public function test_script_gets_the_ajax_url_and_action(): void {
		$this->set_new_key_state( 'No' );
		$this->go_to_screen( 'edit-shop_order' );

		$this->enqueue( 'edit.php' );

		$data = (string) wp_scripts()->get_data( 'postnl-new-api-key-banner', 'data' );
		$this->assertSame( 1, preg_match( '/var postnlNewApiKeyBanner = (\{.*\});/', $data, $matches ), 'The settings object is printed.' );

		$config = json_decode( $matches[1], true );
		$this->assertSame( admin_url( 'admin-ajax.php' ), $config['ajaxUrl'] );
		$this->assertSame( Api_Key_Banner::AJAX_ACTION, $config['action'] );
	}

	/**
	 * @testdox Only logged-in users reach Remind me later, and the 5.9.14 dismiss action is gone.
	 */
	public function test_only_the_logged_in_remind_later_action_is_registered(): void {
		$registered = $this->with_banner(
			static function () {
				return array(
					'remind'         => has_action( 'wp_ajax_' . Api_Key_Banner::AJAX_ACTION ),
					'remind_nopriv'  => has_action( 'wp_ajax_nopriv_' . Api_Key_Banner::AJAX_ACTION ),
					'dismiss'        => has_action( 'wp_ajax_postnl_dismiss_new_api_key_banner' ),
					'dismiss_nopriv' => has_action( 'wp_ajax_nopriv_postnl_dismiss_new_api_key_banner' ),
				);
			}
		);

		$this->assertTrue( $registered['remind'] );
		$this->assertFalse( $registered['remind_nopriv'] );
		$this->assertFalse( $registered['dismiss'] );
		$this->assertFalse( $registered['dismiss_nopriv'] );
	}

	/**
	 * @testdox The $_dataName banner uses PostNL's Dutch copy word for word and always writes API-key with a dash.
	 * @dataProvider dutch_copy_provider
	 *
	 * @param string $locale         Admin locale.
	 * @param string $state          NewKey header value.
	 * @param bool   $final_reminder Whether the final reminder is switched on.
	 * @param string $copy           PostNL's Dutch banner text.
	 */
	public function test_dutch_copy_matches_postnl_and_spells_api_key_with_a_dash( string $locale, string $state, bool $final_reminder, string $copy ): void {
		$this->set_new_key_state( $state );
		$this->go_to_screen( 'edit-shop_order' );

		if ( $final_reminder ) {
			add_filter( 'postnl_api_key_banner_final_reminder_enabled', '__return_true' );
		}

		$html = $this->render_in_locale( $locale );

		$this->assertStringContainsString( $copy, $html );
		$this->assertMatchesRegularExpression( '/>\s*API-key aanvragen\s*<\/a>/', $html );
		$this->assertMatchesRegularExpression( '/>\s*Herinner me later\s*<\/button>/', $html );
		$this->assertStringNotContainsString( 'API key', $html, 'Dutch writes API-key.' );
	}

	/**
	 * @testdox The $_dataName banner keeps its untranslated PostNL: label.
	 * @dataProvider dutch_locale_provider
	 *
	 * @param string $locale Admin locale.
	 */
	public function test_dutch_banner_keeps_the_postnl_label( string $locale ): void {
		$this->set_new_key_state( 'No' );
		$this->go_to_screen( 'edit-shop_order' );

		$this->assertStringContainsString( '<strong>PostNL:</strong>', $this->render_in_locale( $locale ) );
	}

	/**
	 * Dutch admin locales.
	 *
	 * @return array<string, array{string}>
	 */
	public static function dutch_locale_provider(): array {
		return array(
			'nl_NL' => array( 'nl_NL' ),
			'nl_BE' => array( 'nl_BE' ),
		);
	}

	/**
	 * @testdox The Remind me later AJAX call answers 403 for users who cannot manage WooCommerce.
	 */
	public function test_remind_later_ajax_answers_403_without_manage_woocommerce(): void {
		$status  = null;
		$capture = static function ( $status_header, $code ) use ( &$status ) {
			$status = $code;

			return $status_header;
		};

		wp_set_current_user( $this->create_user( 'editor', false ) );
		add_filter( 'status_header', $capture, 10, 2 );

		try {
			$this->call_remind_later_ajax( wp_create_nonce( Api_Key_Banner::NONCE_ACTION ) );
		} finally {
			remove_filter( 'status_header', $capture, 10 );
		}

		$this->assertSame( 403, $status );
	}

	/**
	 * Locales and banners with PostNL's full Dutch text.
	 *
	 * @return array<string, array{string, string, bool, string}>
	 */
	public static function dutch_copy_provider(): array {
		$banners = array(
			'A' => array( 'No', false, 'Uit onze gegevens blijkt dat je nog geen nieuwe API-key hebt aangevraagd en ingevuld in je instellingen. Zonder nieuwe API-key kun je binnenkort geen gebruik meer maken van de PostNL plug-in in WooCommerce. Een nieuwe API-key vraag je simpel en snel aan via Mijn PostNL Zakelijk.' ),
			'B' => array( 'Same', false, 'Uit onze gegevens blijkt dat je nog geen nieuwe API-key hebt ingevuld in je instellingen. Mogelijk heb je een bestaande API-key in het nieuwe API-key veld in je configuratie ingevuld. Zonder nieuwe API-key kun je binnenkort geen gebruik meer maken van de PostNL plug-in in WooCommerce. Een nieuwe API-key vraag je simpel en snel aan via Mijn PostNL Zakelijk.' ),
			'C' => array( 'Entered', true, 'Let op: volgende week krijgt de PostNL plug-in een update waarvoor je een nieuwe API-key nodig hebt. Met je oude API-key kun je na deze update geen gebruik meer maken van de PostNL plug-in. Geen zorgen, want na het aanvragen van een nieuwe API-key verzend je ook na de update met PostNL zoals je gewend bent. Vraag daarom nu simpel en snel een nieuwe API-key aan via Mijn PostNL Zakelijk.' ),
		);

		$cases = array();
		foreach ( array( 'nl_NL', 'nl_BE' ) as $locale ) {
			foreach ( $banners as $name => $banner ) {
				$cases[ "{$name} ({$locale})" ] = array_merge( array( $locale ), $banner );
			}
		}

		return $cases;
	}

	/**
	 * @testdox The English $_dataName banner never writes API-key with a dash.
	 * @dataProvider english_provider
	 *
	 * @param string $state          NewKey header value.
	 * @param bool   $final_reminder Whether the final reminder is switched on.
	 */
	public function test_english_copy_spells_api_key_without_a_dash( string $state, bool $final_reminder ): void {
		$this->set_new_key_state( $state );
		$this->go_to_screen( 'edit-shop_order' );

		if ( $final_reminder ) {
			add_filter( 'postnl_api_key_banner_final_reminder_enabled', '__return_true' );
		}

		$html = $this->render_in_locale( 'en_US' );

		$this->assertStringContainsString( 'Request API key', $html );
		$this->assertStringNotContainsString( 'API-key', $html );
	}

	/**
	 * English banners.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function english_provider(): array {
		return array(
			'A' => array( 'No', false ),
			'B' => array( 'Same', false ),
			'C' => array( 'Same', true ),
		);
	}

	/**
	 * Locales and banners with a phrase from the Dutch copy.
	 *
	 * @return array<string, array{string, string, bool, string}>
	 */
	public static function dutch_provider(): array {
		$banners = array(
			'A' => array( 'No', false, 'je nog geen nieuwe API-key hebt aangevraagd en ingevuld' ),
			'B' => array( 'Same', false, 'Mogelijk heb je een bestaande API-key in het nieuwe API-key veld' ),
			'C' => array( 'No', true, 'Let op: volgende week krijgt de PostNL plug-in een update' ),
		);

		$cases = array();
		foreach ( array( 'nl_NL', 'nl_BE' ) as $locale ) {
			foreach ( $banners as $name => $banner ) {
				$cases[ "{$name} ({$locale})" ] = array_merge( array( $locale ), $banner );
			}
		}

		return $cases;
	}
}
