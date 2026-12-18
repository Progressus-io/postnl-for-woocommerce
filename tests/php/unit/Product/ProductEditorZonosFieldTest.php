<?php
/**
 * Unit tests for the Zonos catalog item ID field in the product block editor.
 *
 * WooCommerce isn't loaded here, so a small block double stands in for BlockInterface.
 *
 * @package PostNLWooCommerce\Tests\Product
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Product;

use Brain\Monkey\Functions;
use PostNLWooCommerce\Product\Product_Editor;
use PostNLWooCommerce\Tests\UnitTestCase;

/**
 * @covers \PostNLWooCommerce\Product\Product_Editor::add_shipping_blocks
 */
class ProductEditorZonosFieldTest extends UnitTestCase {

	/**
	 * @testdox The block editor's shipping section gets a Zonos field bound to the meta key the labels read.
	 */
	public function test_zonos_field_is_bound_to_the_catalog_item_id_meta(): void {
		Functions\stubTranslationFunctions();
		Functions\when( 'WC' )->justReturn(
			(object) array(
				'countries' => new class() {

					/**
					 * Get one country.
					 *
					 * @return array<string, string>
					 */
					public function get_countries(): array {
						return array( 'NL' => 'Netherlands' );
					}
				},
			)
		);

		$section = $this->block_double();
		( new Product_Editor() )->add_shipping_blocks( $section );

		$fields = array_column( $section->blocks, null, 'id' );

		$this->assertArrayHasKey( 'postnl-external-product-reference', $fields );
		$field = $fields['postnl-external-product-reference'];
		$this->assertSame( 'woocommerce/product-text-field', $field['blockName'] );
		$this->assertSame( 'meta_data._postnl_external_product_reference', $field['attributes']['property'] );
		$this->assertSame( 'Zonos Catalog Item ID', $field['attributes']['label'] );
		$this->assertStringContainsString( 'United States and Puerto Rico', $field['attributes']['tooltip'] );
	}

	/**
	 * Build a block that is its own parent and records the blocks added to it.
	 *
	 * @return object
	 */
	private function block_double() {
		$interface = 'Automattic\WooCommerce\Admin\BlockTemplates\BlockInterface';

		if ( ! class_exists( $interface ) && ! interface_exists( $interface ) ) {
			class_alias( Recording_Block::class, $interface );
		}

		return new Recording_Block();
	}
}

/**
 * Block double recording what add_block() receives.
 */
class Recording_Block { // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound

	/**
	 * Blocks added so far.
	 *
	 * @var array[]
	 */
	public $blocks = array();

	/**
	 * Get the section the blocks are added to.
	 *
	 * @return self
	 */
	public function get_parent(): self {
		return $this;
	}

	/**
	 * Record a block.
	 *
	 * @param array $block Block configuration.
	 */
	public function add_block( array $block ): void {
		$this->blocks[] = $block;
	}
}
