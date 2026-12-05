<?php
/**
 * Plugin Name: PostNL wp-env: WP-CLI 3 plugin activation
 * Description: Keeps the WooCommerce setup wizard redirect from cutting off wp-env's plugin activation on WP-CLI 3.
 *
 * WP-CLI 3 runs `wp plugin` commands as a wp-admin request. Right after WooCommerce is activated, its
 * setup wizard redirect on `admin_init` ends the next `wp plugin activate` with exit code 0, so PostNL
 * silently stays inactive. This turns the redirect off for WP-CLI requests only. .wp-env.json lists this
 * plugin before WooCommerce, so it is active by the time WooCommerce sets up the redirect.
 *
 * @package PostNLWooCommerce
 */

declare( strict_types = 1 );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	add_filter( 'woocommerce_enable_setup_wizard', '__return_false' );
}
