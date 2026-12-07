<?php
/**
 * Integration tests for the classic checkout dropoff points template.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Tests\IntegrationTestCase;

/**
 * Renders templates/checkout/postnl-dropoff-points.php the way Frontend\Base::display_content() does.
 */
class DropoffPointsTemplateTest extends IntegrationTestCase {

	/**
	 * @testdox The dropoff points template renders twice in one request with the same markup.
	 *
	 * A fresh process, so the first render here is the first in the request.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_template_renders_twice_in_one_request(): void {
		$first  = $this->render_template();
		$second = $this->render_template();

		$this->assertStringContainsString( 'id="postnl_dropoff_points_content"', $first );
		$this->assertStringContainsString( 'PostNL Punt Test', $first );
		$this->assertStringContainsString( 'data-partner_id="PNPNL-01"', $first );
		$this->assertSame( $first, $second );
	}

	/**
	 * @testdox A render without pickup points prints nothing, and a later render in the same request still shows the points.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_empty_render_then_full_render(): void {
		$empty = $this->render_template( false );
		$full  = $this->render_template();

		$this->assertSame( '', $empty );
		$this->assertStringContainsString( 'data-partner_id="PNPNL-01"', $full );
	}

	/**
	 * Render the template and return its output.
	 *
	 * @param bool $with_points Whether to pass one pickup point or none.
	 * @return string
	 */
	private function render_template( bool $with_points = true ): string {
		$data = array(
			'field_name'      => 'postnl_dropoff_points',
			'value'           => '',
			'dropoff_options' => ! $with_points ? array() : array(
				array(
					'partner_id' => 'PNPNL-01',
					'loc_code'   => '123456',
					'address'    => array(
						'company'   => 'PostNL Punt Test',
						'address_1' => 'Hoofdstraat',
						'address_2' => '1',
						'city'      => 'Teststad',
						'postcode'  => '6591BA',
						'country'   => 'NL',
					),
					'distance'   => 250,
					'time'       => '15:00',
					'date'       => '2026-12-07',
					'type'       => 'Pickup',
					'show_desc'  => false,
				),
			),
		);

		ob_start();
		wc_get_template( 'checkout/postnl-dropoff-points.php', array( 'data' => $data ), '', POSTNL_WC_PLUGIN_DIR_PATH . '/templates/' );

		return (string) ob_get_clean();
	}
}
