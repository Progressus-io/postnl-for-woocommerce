<?php
/**
 * Class Main file.
 *
 * @package PostNLWooCommerce
 */

namespace PostNLWooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use PostNLWooCommerce\Product\Product_Editor;
use PostNLWooCommerce\Checkout_Blocks\Extend_Block_Core;
use PostNLWooCommerce\Checkout_Blocks\Blocks_Integration;
use PostNLWooCommerce\Checkout_Blocks\Extend_Store_Endpoint;
use PostNLWooCommerce\Shipping_Method\Fill_In_With_PostNL_Settings;

/**
 * Class Main
 *
 * @package PostNLWooCommerce
 */
class Main {
	/**
	 * Version of this plugin.
	 *
	 * @var _version
	 */
	private $version = '5.9.14';

	/**
	 * The ID of this plugin settings.
	 *
	 * @var settings_id
	 */
	public $settings_id = 'postnl';

	/**
	 * The name of this plugin service.
	 *
	 * @var service_name
	 */
	public $service_name = 'PostNL';

	/**
	 * Shipping Product.
	 *
	 * @var PostNLWooCommerce\Product\PostNL
	 */
	public $shipping_product = null;

	/**
	 * Shipping Order.
	 *
	 * @var PostNLWooCommerce\Order\Single
	 */
	public $shipping_order = null;

	/**
	 * Shipping Order Bulk.
	 *
	 * @var PostNLWooCommerce\Order\Bulk
	 */
	public $shipping_order_bulk = null;

	/**
	 * Orders List
	 *
	 * @var PostNLWooCommerce\Order\OrdersList
	 */
	public $orders_list = null;

	/**
	 * Shipping Settings.
	 *
	 * @var PostNLWooCommerce\Shipping_Method\Settings
	 */
	public $shipping_settings = null;


	/**
	 * Instance to call certain functions globally within the plugin
	 *
	 * @var _instance
	 */
	protected static $instance = null;

	/**
	 * Product Editor.
	 *
	 * @var PostNLWooCommerce\Product\Product_Editor
	 */
	public $product_editor = null;

	/**
	 * Construct the plugin.
	 */
	public function __construct() {
		$this->define_constants();
		// Throw an admin error informing the user this plugin needs WooCommerce to function.
		add_action( 'admin_notices', array( $this, 'notice_wc_required' ) );

		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		// Declare WooCommerce features compatibility.
		add_action( 'before_woocommerce_init', array( $this, 'declare_wc_hpos_compatibility' ) );
		add_action( 'before_woocommerce_init', array( $this, 'declare_product_editor_compatibility' ) );

		// Throw an admin error informing the user this plugin needs country settings to be NL and BE.
		add_action( 'admin_notices', array( $this, 'notice_nl_be_required' ) );

		if ( ! Utils::use_available_country() ) {
			return;
		}

		add_action( 'init', array( $this, 'load_plugin' ), 1 );
		add_filter( 'woocommerce_shipping_methods', array( $this, 'add_shipping_method' ) );
	}

	/**
	 * Declare WooCommerce HPOS feature compatibility.
	 */
	public function declare_wc_hpos_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', POSTNL_WC_PLUGIN_BASENAME, true );
		}
	}

	/**
	 * Declare Product Editor compatibility.
	 */
	public function declare_product_editor_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'product_block_editor', POSTNL_WC_PLUGIN_BASENAME, true );
		}
	}

	/**
	 * Main PostNL for WooCommerce.
	 *
	 * Ensures only one instance is loaded or can be loaded.
	 *
	 * @static
	 * @return self Main instance.
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Define WC Constants.
	 */
	private function define_constants() {
		$upload_dir = wp_upload_dir();

		// Path related defines.
		$this->define( 'POSTNL_WC_PLUGIN_FILE', POSTNL_WC_PLUGIN_FILE );
		$this->define( 'POSTNL_WC_PLUGIN_DIR_PATH', untrailingslashit( plugin_dir_path( POSTNL_WC_PLUGIN_FILE ) ) );
		$this->define( 'POSTNL_WC_PLUGIN_DIR_URL', untrailingslashit( plugins_url( '/', POSTNL_WC_PLUGIN_FILE ) ) );

		$this->define( 'POSTNL_WC_SANDBOX_API_URL', esc_url( 'https://api-sandbox.postnl.nl' ) );
		$this->define( 'POSTNL_WC_PROD_API_URL', esc_url( 'https://api.postnl.nl' ) );

		$this->define( 'POSTNL_WC_VERSION', $this->version );
		$this->define( 'POSTNL_SETTINGS_ID', $this->settings_id );
		$this->define( 'POSTNL_SERVICE_NAME', $this->service_name );
		$this->define( 'POSTNL_WC_LOG_DIR', $upload_dir['basedir'] . '/wc-logs/' );
		$this->define( 'POSTNL_UPLOADS_DIR', $upload_dir['basedir'] . '/postnl/' );
	}

	/**
	 * Determine which plugin to load.
	 */
	public function load_plugin() {
		$this->init_hooks();
		$this->checkout_blocks();
		$this->maybe_revert_discontinued_return_option();
	}

	/**
	 * Switch the discontinued "Shipment & Return" return option back to "None".
	 *
	 * PostNL discontinues the Shipment & Return Label product on 1 July 2026.
	 * Stores that still have it selected are reverted to "None" so outbound
	 * label generation does not fail against the API. Runs once per install.
	 *
	 * @since 5.9.7
	 */
	public function maybe_revert_discontinued_return_option() {
		if ( 'done' === get_option( 'postnl_shipping_return_reverted' ) ) {
			return;
		}

		$settings = get_option( 'woocommerce_postnl_settings', array() );
		$reverted = true;

		if ( is_array( $settings ) && 'shipping_return' === ( $settings['return_shipment_and_labels'] ?? null ) ) {
			$settings['return_shipment_and_labels'] = 'none';
			$reverted                               = update_option( 'woocommerce_postnl_settings', $settings );
		}

		// Only mark the migration complete when nothing needed reverting or the
		// revert write succeeded, so a failed write retries on the next request.
		if ( $reverted ) {
			update_option( 'postnl_shipping_return_reverted', 'done' );
		}
	}

	/**
	 * Initialize the plugin.
	 */
	public function init() {
		$this->get_shipping_order();
		$this->get_shipping_order_bulk();
		$this->get_orders_list();
		$this->get_shipping_product();
		$this->load_fill_in_with_postnl_settings();
		$this->get_frontend();
		$this->get_product_editor();

		if ( is_admin() ) {
			new Admin\Api_Key_Banner();
			new Admin\Api_Key_Check();
		}
	}

	/**
	 * Collection of hooks.
	 */
	public function init_hooks() {
		add_action( 'init', array( $this, 'init' ), 5 );
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_filter( 'load_textdomain_mofile', array( $this, 'use_dutch_translation_for_belgium' ), 10, 2 );
		add_filter( 'load_script_translation_file', array( $this, 'use_dutch_script_translation_for_belgium' ), 10, 3 );

		// Locate woocommerce template.
		add_filter( 'woocommerce_locate_template', array( $this, 'woocommerce_locate_template' ), 20, 3 );

		add_filter( 'woocommerce_email_classes', array( $this, 'add_wc_smart_return_email' ) );

		// Register the block category.
		add_action( 'block_categories_all', array( $this, 'register_postnl_block_category' ), 10, 2 );

		add_filter( 'plugin_row_meta', array( $this, 'add_row_meta' ), 10, 2 );
		add_filter( 'plugin_action_links_' . POSTNL_WC_PLUGIN_BASENAME, array( $this, 'add_action_links' ), 10, 1 );
	}

	/**
	 * Add the smart return email class.
	 *
	 * @param array $email_classes Array of existing WC emails.
	 *
	 * @return array $email_classes
	 */
	public function add_wc_smart_return_email( $email_classes ) {
		// Add the smart return email to the list of email classes.
		$email_classes['WC_Smart_Return_Email'] = new Emails\WC_Email_Smart_Return();

		return $email_classes;
	}

	/**
	 * Localisation.
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'postnl-for-woocommerce', false, untrailingslashit( dirname( POSTNL_WC_PLUGIN_BASENAME ) ) . '/languages' );
	}

	/**
	 * Load the Dutch (Netherlands) translation on Dutch (Belgium) sites, since the plugin ships no nl_BE file.
	 *
	 * @since 5.9.15
	 *
	 * @param string $mofile Path to the translation file.
	 * @param string $domain Text domain.
	 *
	 * @return string
	 */
	public function use_dutch_translation_for_belgium( $mofile, $domain ) {
		if ( 'postnl-for-woocommerce' !== $domain || ! is_string( $mofile ) ) {
			return $mofile;
		}

		return $this->get_dutch_fallback_file( $mofile, '-nl_BE.mo', '-nl_NL.mo' );
	}

	/**
	 * Load the Dutch (Netherlands) script translations on Dutch (Belgium) sites.
	 *
	 * @since 5.9.15
	 *
	 * @param string|false $file   Path to the translation file.
	 * @param string       $handle Script handle.
	 * @param string       $domain Text domain.
	 *
	 * @return string|false
	 */
	public function use_dutch_script_translation_for_belgium( $file, $handle, $domain ) {
		unset( $handle );

		if ( 'postnl-for-woocommerce' !== $domain || ! is_string( $file ) ) {
			return $file;
		}

		return $this->get_dutch_fallback_file( $file, '-nl_BE-', '-nl_NL-' );
	}

	/**
	 * Swap a missing nl_BE translation file for its nl_NL counterpart when that one exists.
	 *
	 * @since 5.9.15
	 *
	 * @param string $file    Path to the translation file.
	 * @param string $search  Locale part of the nl_BE file name.
	 * @param string $replace Locale part of the nl_NL file name.
	 *
	 * @return string
	 */
	protected function get_dutch_fallback_file( $file, $search, $replace ) {
		$name = basename( $file );

		if ( false === strpos( $name, $search ) || file_exists( $file ) ) {
			return $file;
		}

		$fallback = dirname( $file ) . '/' . str_replace( $search, $replace, $name );

		return file_exists( $fallback ) ? $fallback : $file;
	}

	/**
	 * Add PostNL Shipping Method to WooCommerce.
	 *
	 * @param array<WC_Shipping_Method> $shipping_methods Array of existing WC shipping methods.
	 *
	 * @return array<WC_Shipping_Method>
	 */
	public function add_shipping_method( $shipping_methods ) {
		$shipping_methods[ $this->settings_id ] = 'PostNLWooCommerce\Shipping_Method\PostNL';
		return $shipping_methods;
	}

	/**
	 * Get order single class.
	 *
	 * @return Order\Single
	 */
	public function get_shipping_order() {
		if ( empty( $this->shipping_order ) ) {
			$this->shipping_order = new Order\Single();
		}

		return $this->shipping_order;
	}

	/**
	 * Get product editor class.
	 *
	 * @return Product\Product_Editor
	 */
	public function get_product_editor() {
		if ( empty( $this->product_editor ) ) {
			$this->product_editor = new Product\Product_Editor();
		}

		return $this->product_editor;
	}

	/**
	 * Get order bulk class.
	 *
	 * @return Order\Bulk
	 */
	public function get_shipping_order_bulk() {
		if ( empty( $this->shipping_order_bulk ) ) {
			$this->shipping_order_bulk = new Order\Bulk();
		}

		return $this->shipping_order_bulk;
	}

	/**
	 * Get order bulk class.
	 *
	 * @return Order\OrdersList
	 */
	public function get_orders_list() {
		if ( empty( $this->orders_list ) ) {
			$this->shipping_order_bulk = new Order\OrdersList();
		}

		return $this->orders_list;
	}

	/**
	 * Get product class.
	 *
	 * @return Product\Single
	 */
	public function get_shipping_product() {
		if ( empty( $this->shipping_product ) ) {
			$this->shipping_product = new Product\Single();
		}

		return $this->shipping_product;
	}

	/**
	 * Get frontend class.
	 */
	public function get_frontend() {
		new Frontend\Container();
		new Frontend\Delivery_Day();
		new Frontend\Dropoff_Points();
		new Frontend\Checkout_Fields();
		new Frontend\Fill_In_With_Postnl();
		new Frontend\Fill_In_With_Postnl_Handler();
	}

	/**
	 * Get settings class.
	 *
	 * @return Shipping_Method\Settings
	 */
	public function get_shipping_settings() {
		if ( empty( $this->shipping_settings ) ) {
			$this->shipping_settings = new Shipping_Method\Settings();
		}

		return $this->shipping_settings;
	}

	public function load_fill_in_with_postnl_settings() {
		if ( class_exists( 'PostNLWooCommerce\Shipping_Method\Fill_In_With_PostNL_Settings' ) ) {
			new Fill_In_With_PostNL_Settings();
		}
	}

	/**
	 * Define constant if not already set.
	 *
	 * @param  string      $name Name of constant variable.
	 * @param  string|bool $value Value of constant variable.
	 */
	public function define( $name, $value ) {
		if ( ! defined( $name ) ) {
			define( $name, $value );
		}
	}

	/**
	 * Admin error notifying user that WC is required.
	 */
	public function notice_wc_required() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			?>
			<div class="error">
				<p><?php esc_html_e( 'PostNL plugin requires WooCommerce to be installed and activated!', 'postnl-for-woocommerce' ); ?></p>
			</div>
			<?php
		}
	}

	/**
	 * Admin error notifying user that Country must be using Netherlands or Belgium.
	 */
	public function notice_nl_be_required() {
		if ( ! Utils::use_available_country() ) {
			?>
			<div class="error">
				<p><?php esc_html_e( 'PostNL plugin requires store country to be Netherlands (NL) or Belgium (BE)!', 'postnl-for-woocommerce' ); ?></p>
			</div>
			<?php
		}
	}

	/**
	 * Manipulate the WooCommerce template file location.
	 *
	 * @param string $template      Template filename before manipulated.
	 * @param string $template_name Template filename to be manipulated.
	 * @param string $template_path Template new path.
	 *
	 * @return String
	 */
	public function woocommerce_locate_template( $template, $template_name, $template_path ) {

		global $woocommerce;

		$_template = $template;

		if ( ! $template_path ) {
			$template_path = $woocommerce->template_url;
		}

		$plugin_path = untrailingslashit( POSTNL_WC_PLUGIN_DIR_PATH ) . '/templates/';

		// Look within passed path within the theme - this is priority.
		$template = locate_template(
			array(
				$template_path . $template_name,
				$template_name,
			)
		);

		// Modification: Get the template from this plugin, if it exists.
		if ( ! $template && file_exists( $plugin_path . $template_name ) ) {
			$template = $plugin_path . $template_name;
		}

		// Use default template.

		if ( ! $template ) {
			$template = $_template;
		}

		// Return what we found.
		return $template;
	}

	public function checkout_blocks() {
		if ( ! Utils::is_blocks_checkout() ) {
			return;
		}

		// Initialize classes that depend on WooCommerce
		new Extend_Block_Core();
		Extend_Store_Endpoint::init();
		// Register the blocks integration
		add_action(
			'woocommerce_blocks_checkout_block_registration',
			function ( $integration_registry ) {
				$integration_registry->register( new Blocks_Integration() );
			}
		);
	}
	/**
	 * Registers the slug as a block category with WordPress.
	 *
	 * @param array $categories Existing categories.
	 * @return array Modified categories.
	 */
	public function register_postnl_block_category( $categories ) {
		return array_merge(
			$categories,
			array(
				array(
					'slug'  => 'postnl',
					'title' => __( 'Postnl Checkout Blocks', 'postnl-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Add row meta links.
	 *
	 * @param string[] $links Existing links.
	 * @param string   $file Plugin file name.
	 *
	 * @return string[]
	 */
	public function add_row_meta( array $links, string $file ): array {
		if ( $file === POSTNL_WC_PLUGIN_BASENAME ) {
			$links[] = sprintf(
				'<a href="%s" target="_blank" rel="noopener">%s</a>',
				esc_url( 'https://wordpress.org/support/plugin/woo-postnl/reviews/#new-post' ),
				esc_html__( 'Leave a review', 'postnl-for-woocommerce' )
			);
		}

		return $links;
	}

	/**
	 * Add action links.
	 *
	 * @param string[] $links Existing links.
	 *
	 * @return string[]
	 */
	public function add_action_links( array $links ): array {
		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping&section=postnl' ) ),
				esc_html__( 'Settings', 'postnl-for-woocommerce' )
			)
		);

		return $links;
	}

	/**
	 * Get logger object.
	 */
	public static function get_logger() {
		$settings = Shipping_Method\Settings::get_instance();
		return new Logger( $settings->is_logging_enabled() );
	}
}
