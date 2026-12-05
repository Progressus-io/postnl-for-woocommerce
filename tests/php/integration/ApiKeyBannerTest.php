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
