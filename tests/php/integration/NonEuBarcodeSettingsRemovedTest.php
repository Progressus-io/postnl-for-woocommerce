<?php
/**
 * Integration test for the removed non-EU barcode settings.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Shipping_Method\PostNL;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;

/**
 * V4 issues the barcode on every label, so the non-EU barcode settings are gone.
 */
class NonEuBarcodeSettingsRemovedTest extends IntegrationTestCase {

	/**
	 * @testdox The non-EU barcode type and customer code settings are not in the form for NL or BE.
	 *
	 * @dataProvider country_provider
	 *
	 * @param string $country Store country.
	 */
	public function test_non_eu_barcode_settings_are_not_in_the_form( string $country ): void {
		$fields = Settings::get_instance()->filter_setting_fields( $country );

		$this->assertArrayNotHasKey( 'globalpack_barcode_type', $fields );
		$this->assertArrayNotHasKey( 'globalpack_customer_code', $fields );
		$this->assertArrayHasKey( 'hs_tariff_code', $fields, 'The rest of the non-EU section stays.' );
	}

	/**
	 * Store countries the plugin runs in.
	 *
	 * @return array<string, array{string}>
	 */
	public static function country_provider(): array {
		return array(
			'NL store' => array( 'NL' ),
			'BE store' => array( 'BE' ),
		);
	}

	/**
	 * An existing store keeps the values it saved before the fields were removed.
	 *
	 * @testdox Stored non-EU barcode values survive a settings save.
	 */
	public function test_stored_non_eu_values_survive_a_save(): void {
		$orig_country  = get_option( 'woocommerce_default_country' );
		$orig_option   = get_option( 'woocommerce_postnl_settings' );
		$orig_settings = Settings::get_instance()->settings;

		update_option( 'woocommerce_default_country', 'NL' );
		update_option(
			'woocommerce_postnl_settings',
			array(
				'globalpack_barcode_type'  => 'CD',
				'globalpack_customer_code' => '1234',
			)
		);
		Settings::get_instance()->init_settings();

		$_POST['woocommerce_postnl_environment_mode'] = 'production';

		try {
			( new PostNL() )->process_admin_options();
			$stored = get_option( 'woocommerce_postnl_settings' );
		} finally {
			unset( $_POST['woocommerce_postnl_environment_mode'] );

			if ( false === $orig_option ) {
				delete_option( 'woocommerce_postnl_settings' );
			} else {
				update_option( 'woocommerce_postnl_settings', $orig_option );
			}
			update_option( 'woocommerce_default_country', $orig_country );
			Settings::get_instance()->settings = $orig_settings;
		}

		$this->assertSame( 'CD', $stored['globalpack_barcode_type'] ?? null );
		$this->assertSame( '1234', $stored['globalpack_customer_code'] ?? null );
	}
}
