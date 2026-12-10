<?php
/**
 * Test helper that stores a validated API key on the Settings singleton.
 *
 * @package PostNLWooCommerce\Tests\Support
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Support;

use PostNLWooCommerce\Shipping_Method\Settings;

/**
 * Store an API key as validated in both environments, and clear it again.
 *
 * The key fields live in the in-memory settings, which each suite restores on
 * teardown; the validated hashes are options, which clear_validated_api_key() removes.
 */
trait Validated_Api_Key {

	/**
	 * Store the key in both key fields and mark it validated for both environments.
	 *
	 * @param string $key API key.
	 */
	protected function set_validated_api_key( string $key ): void {
		$settings = Settings::get_instance();

		$settings->settings['api_keys_new']         = $key;
		$settings->settings['api_keys_sandbox_new'] = $key;

		$settings->set_api_key_new_validated( true, $key, false );
		$settings->set_api_key_new_validated( true, $key, true );
	}

	/**
	 * Clear the validated state for both environments.
	 */
	protected function clear_validated_api_key(): void {
		$settings = Settings::get_instance();

		$settings->set_api_key_new_validated( false, null, false );
		$settings->set_api_key_new_validated( false, null, true );
	}
}
