<?php
/**
 * Integration test for the removed non-EU barcode settings.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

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
}
