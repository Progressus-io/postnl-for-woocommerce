<?php
/**
 * Class Admin\Api_Key_Banner file.
 *
 * Renders the admin banner that asks merchants to request and enter a new
 * PostNL API key. The banner stays until the NewKey state is "Yes" and has no
 * dismiss button; "Remind me later" hides it for 24 hours for that user.
 *
 * @package PostNLWooCommerce\Admin
 */

namespace PostNLWooCommerce\Admin;

use PostNLWooCommerce\Shipping_Method\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Api_Key_Banner
 */
class Api_Key_Banner {

	const USER_OPTION_REMIND_LATER = 'postnl_api_key_banner_remind_later_at';
	const NONCE_ACTION             = 'postnl_api_key_banner';
	const AJAX_ACTION              = 'postnl_api_key_banner_remind_later';

	const BANNER_REQUEST_KEY    = 'request_key';
	const BANNER_SAME_KEY       = 'same_key';
	const BANNER_FINAL_REMINDER = 'final_reminder';

	/**
	 * Memoized result of get_visible_banner() for the current request.
	 *
	 * @var string|null
	 */
	protected $visible_banner = null;

	/**
	 * The plugin's Dutch (Netherlands) translation file, read when a Dutch (Belgium) admin sees the banner.
	 *
	 * @var \WP_Translation_File|false|null
	 */
	protected $dutch_translations = null;

	/**
	 * Register hooks.
	 */
	public function __construct() {
		add_action( 'admin_notices', array( $this, 'maybe_render' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'handle_ajax_remind_later' ) );
	}

	/**
	 * Whether the current screen is the PostNL settings page or the orders list (legacy or HPOS).
	 *
	 * @return bool
	 */
	protected function is_target_screen() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();
		if ( empty( $screen ) ) {
			return false;
		}

		if ( 'woocommerce_page_wc-settings' === $screen->id
			&& isset( $_GET['section'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			&& POSTNL_SETTINGS_ID === sanitize_text_field( wp_unslash( $_GET['section'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		) {
			return true;
		}

		if ( 'edit-shop_order' === $screen->id ) {
			return true;
		}

		if ( 'woocommerce_page_wc-orders' === $screen->id ) {
			$action = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			return ! in_array( $action, array( 'edit', 'new' ), true );
		}

		return false;
	}

	/**
	 * Pick the banner for a NewKey state.
	 *
	 * Banner A (request a key) covers "No" and "Entered", banner B (old key in the
	 * new field) covers "Same", and banner C (final reminder) replaces both when it
	 * is switched on. "Yes" means a new key is in place, so no banner shows.
	 *
	 * @param string $new_key_state  NewKey header value: No, Same, Entered or Yes.
	 * @param bool   $final_reminder Whether the final reminder is switched on.
	 *
	 * @since 5.9.15
	 *
	 * @return string One of the BANNER_* constants, or an empty string for no banner.
	 */
	public function get_banner_for_state( $new_key_state, $final_reminder ) {
		if ( 'Yes' === $new_key_state ) {
			return '';
		}

		if ( $final_reminder ) {
			return self::BANNER_FINAL_REMINDER;
		}

		if ( 'Same' === $new_key_state ) {
			return self::BANNER_SAME_KEY;
		}

		return self::BANNER_REQUEST_KEY;
	}

	/**
	 * Whether the final reminder (banner C) replaces banners A and B.
	 *
	 * Off by default until the API v4 release date is known.
	 *
	 * @since 5.9.15
	 *
	 * @return bool
	 */
	public function is_final_reminder_enabled() {
		/**
		 * Filters whether the final reminder banner before the API v4 update is shown.
		 *
		 * @since 5.9.15
		 *
		 * @param bool $enabled Whether the final reminder replaces the other banners. Default false.
		 */
		return (bool) apply_filters( 'postnl_api_key_banner_final_reminder_enabled', false );
	}

	/**
	 * Whether the user clicked "Remind me later" on this site less than 24 hours ago.
	 *
	 * A click time in the future, from a server clock that was corrected, counts as now.
	 *
	 * @since 5.9.15
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool
	 */
	public function is_reminding_later( $user_id ) {
		$reminded_at = min( (int) get_user_option( self::USER_OPTION_REMIND_LATER, $user_id ), time() );

		return time() < $reminded_at + DAY_IN_SECONDS;
	}

	/**
	 * Hide the banner for the user on this site for the next 24 hours.
	 *
	 * @since 5.9.15
	 *
	 * @param int $user_id User ID.
	 */
	public function remind_later( $user_id ) {
		update_user_option( $user_id, self::USER_OPTION_REMIND_LATER, time() );
	}

	/**
	 * The banner to show the current user on the current screen.
	 *
	 * @since 5.9.15
	 *
	 * @return string One of the BANNER_* constants, or an empty string for no banner.
	 */
	protected function get_visible_banner() {
		if ( null === $this->visible_banner ) {
			$this->visible_banner = $this->resolve_visible_banner();
		}

		return $this->visible_banner;
	}

	/**
	 * Work out the banner for the current user, screen and NewKey state.
	 *
	 * @since 5.9.15
	 *
	 * @return string One of the BANNER_* constants, or an empty string for no banner.
	 */
	protected function resolve_visible_banner() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->is_target_screen() ) {
			return '';
		}

		$banner = $this->get_banner_for_state(
			Settings::get_instance()->get_new_key_header_value(),
			$this->is_final_reminder_enabled()
		);

		if ( '' === $banner || $this->is_reminding_later( get_current_user_id() ) ) {
			return '';
		}

		return $banner;
	}

	/**
	 * Render the banner markup.
	 */
	public function maybe_render() {
		$banner = $this->get_visible_banner();

		if ( '' === $banner ) {
			return;
		}

		add_filter( 'gettext_postnl-for-woocommerce', array( $this, 'translate_for_belgium' ), 10, 2 );
		?>
		<div class="notice notice-warning postnl-new-api-key-banner" data-banner="<?php echo esc_attr( $banner ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>">
			<p><strong><?php esc_html_e( 'PostNL:', 'postnl-for-woocommerce' ); ?></strong> <?php echo esc_html( $this->get_message( $banner ) ); ?></p>
			<p>
				<a href="<?php echo esc_url( Settings::SELF_SERVICE_URL ); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary">
					<?php esc_html_e( 'Request API key', 'postnl-for-woocommerce' ); ?>
				</a>
				<button type="button" class="button button-secondary postnl-new-api-key-remind">
					<?php esc_html_e( 'Remind me later', 'postnl-for-woocommerce' ); ?>
				</button>
			</p>
		</div>
		<?php
		remove_filter( 'gettext_postnl-for-woocommerce', array( $this, 'translate_for_belgium' ), 10 );
	}

	/**
	 * Give Dutch (Belgium) admins the Dutch (Netherlands) banner copy, since the plugin ships no nl_BE translation.
	 *
	 * Hooked only while the banner renders, so the rest of the plugin keeps its 5.9.14 language.
	 *
	 * @since 5.9.15
	 *
	 * @param string $translation Translated text.
	 * @param string $text        Source text.
	 *
	 * @return string
	 */
	public function translate_for_belgium( $translation, $text ) {
		if ( $translation !== $text || 'nl_BE' !== determine_locale() ) {
			return $translation;
		}

		$file  = $this->get_dutch_translations();
		$dutch = $file ? $file->translate( $text ) : false;

		return is_string( $dutch ) && '' !== $dutch ? $dutch : $translation;
	}

	/**
	 * The plugin's Dutch (Netherlands) translation file, read once per request.
	 *
	 * @since 5.9.15
	 *
	 * @return \WP_Translation_File|false
	 */
	protected function get_dutch_translations() {
		if ( null === $this->dutch_translations ) {
			$this->dutch_translations = \WP_Translation_File::create( POSTNL_WC_PLUGIN_DIR_PATH . '/languages/postnl-for-woocommerce-nl_NL.mo' );
		}

		return $this->dutch_translations;
	}

	/**
	 * Banner text supplied by PostNL.
	 *
	 * @param string $banner One of the BANNER_* constants.
	 *
	 * @return string
	 */
	protected function get_message( $banner ) {
		if ( self::BANNER_FINAL_REMINDER === $banner ) {
			return __( 'Please note: next week, the PostNL plug-in will receive an update that requires a new API key. You will no longer be able to use the PostNL plug-in with your old API key following this update. Don\'t worry, because after requesting a new API key, you will be able to ship with PostNL as you normally do after the update. Therefore, request a new API key quickly and easily via Mijn PostNL Zakelijk (My PostNL Business).', 'postnl-for-woocommerce' );
		}

		if ( self::BANNER_SAME_KEY === $banner ) {
			return __( 'Our records show that you have not yet entered a new API key into your settings. It is possible that you have filled in the old API key in the new API key field. Without a new API key, you will soon no longer be able to use the PostNL plug-in in WooCommerce. You can quickly and easily request a new API key via My PostNL Business (Mijn PostNL Zakelijk).', 'postnl-for-woocommerce' );
		}

		return __( 'Our records show that you have not yet requested a new API key or entered it into your settings. Without a new API key, you will soon no longer be able to use the PostNL plug-in in WooCommerce. You can quickly and easily request a new API key via My PostNL Business (Mijn PostNL Zakelijk).', 'postnl-for-woocommerce' );
	}

	/**
	 * Enqueue the "Remind me later" script when a banner is shown.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue_assets( $hook_suffix ) {
		unset( $hook_suffix );

		if ( '' === $this->get_visible_banner() ) {
			return;
		}

		wp_enqueue_script(
			'postnl-new-api-key-banner',
			POSTNL_WC_PLUGIN_DIR_URL . '/assets/js/new-api-key-banner.js',
			array( 'jquery' ),
			POSTNL_WC_VERSION,
			true
		);

		wp_localize_script(
			'postnl-new-api-key-banner',
			'postnlNewApiKeyBanner',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::AJAX_ACTION,
			)
		);
	}

	/**
	 * AJAX handler for "Remind me later".
	 *
	 * @since 5.9.15
	 */
	public function handle_ajax_remind_later() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}

		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$this->remind_later( get_current_user_id() );

		wp_send_json_success();
	}
}
