<?php
/**
 * Integration tests for saving the Zonos catalog item ID from the variable product edit form.
 *
 * The field names are read from the rendered form and parsed the way PHP parses a
 * posted form, so a name clash between the parent and variation fields shows up here.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Product\Single;
use PostNLWooCommerce\Tests\IntegrationTestCase;

/**
 * @covers \PostNLWooCommerce\Product\Single::additional_product_shipping_options
 * @covers \PostNLWooCommerce\Product\Single::additional_product_variation_shipping_options
 * @covers \PostNLWooCommerce\Product\Single::save_additional_product_shipping_options
 */
class ZonosVariableProductFormTest extends IntegrationTestCase {

	/**
	 * Backup of the $_POST superglobal.
	 *
	 * @var array
	 */
	private $orig_post = array();

	/**
	 * Backup of the global post.
	 *
	 * @var mixed
	 */
	private $orig_global_post = null;

	/**
	 * Variable product under test.
	 *
	 * @var \WC_Product_Variable
	 */
	private $parent;

	/**
	 * Its only variation.
	 *
	 * @var \WC_Product_Variation
	 */
	private $variation;

	/**
	 * Create a variable product with one variation and open its edit form.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orig_post        = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$this->orig_global_post = $GLOBALS['post'] ?? null;

		if ( ! function_exists( 'woocommerce_wp_text_input' ) ) {
			require_once WC()->plugin_path() . '/includes/admin/wc-meta-box-functions.php';
		}

		$this->parent = new \WC_Product_Variable();
		$this->parent->set_name( 'Sweater' );
		$this->parent->update_meta_data( Single::EXTERNAL_PRODUCT_REFERENCE_FIELD, 'catalog_item_old' );
		$this->parent->save();

		$this->variation = new \WC_Product_Variation();
		$this->variation->set_parent_id( $this->parent->get_id() );
		$this->variation->save();

		$GLOBALS['post'] = get_post( $this->parent->get_id() );
	}

	/**
	 * Restore the globals and remove the products.
	 */
	protected function tearDown(): void {
		$_POST           = $this->orig_post;
		$GLOBALS['post'] = $this->orig_global_post;

		wp_delete_post( $this->variation->get_id(), true );
		wp_delete_post( $this->parent->get_id(), true );

		parent::tearDown();
	}

	/**
	 * @testdox The Shipping tab shows the Zonos field with its label and the note on the parent fallback.
	 */
	public function test_field_is_shown_with_its_label_and_tip(): void {
		ob_start();
		$this->handler()->additional_product_shipping_options();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Zonos Catalog Item ID (PostNL)', $html );
		$this->assertStringContainsString( 'A variation without its own ID uses the ID of its parent product.', $html );
	}

	/**
	 * @testdox The parent's catalog item ID is saved when the Variations tab was not opened.
	 */
	public function test_parent_id_is_saved_without_the_variation_fields(): void {
		$this->post_form( array( $this->parent_field_name() => 'catalog_item_parent' ) );

		$this->handler()->save_additional_product_parent_options( $this->parent->get_id() );

		$this->assertSame( 'catalog_item_parent', $this->saved_id( $this->parent->get_id() ) );
	}

	/**
	 * @testdox The parent's and the variation's catalog item IDs are both saved when the Variations tab was opened.
	 */
	public function test_parent_and_variation_ids_are_saved_together(): void {
		$this->post_form(
			array(
				$this->parent_field_name()    => 'catalog_item_parent',
				$this->variation_field_name() => 'catalog_item_variation',
			)
		);

		$this->handler()->save_additional_product_parent_options( $this->parent->get_id() );
		$this->handler()->save_additional_product_variation_options( $this->variation->get_id(), 0 );

		$this->assertSame( 'catalog_item_variation', $this->saved_id( $this->variation->get_id() ) );
		$this->assertSame( 'catalog_item_parent', $this->saved_id( $this->parent->get_id() ) );
	}

	/**
	 * Get the name of the catalog item ID input on the product's Shipping tab.
	 *
	 * @return string
	 */
	private function parent_field_name(): string {
		ob_start();
		$this->handler()->additional_product_shipping_options();

		return $this->field_name( (string) ob_get_clean() );
	}

	/**
	 * Get the name of the catalog item ID input on the first variation.
	 *
	 * @return string
	 */
	private function variation_field_name(): string {
		ob_start();
		$this->handler()->additional_product_variation_shipping_options( 0, array(), get_post( $this->variation->get_id() ) );

		return $this->field_name( (string) ob_get_clean() );
	}

	/**
	 * Find the catalog item ID input name in rendered fields.
	 *
	 * @param string $html Rendered fields.
	 * @return string
	 */
	private function field_name( string $html ): string {
		$this->assertSame( 1, preg_match( '/name="([^"]*external_product_reference[^"]*)"/', $html, $matches ), 'The form must render one catalog item ID input.' );

		return html_entity_decode( $matches[1] );
	}

	/**
	 * Fill $_POST from input names and values the way PHP parses a submitted form.
	 *
	 * @param array<string, string> $inputs Values keyed by input name, in form order.
	 */
	private function post_form( array $inputs ): void {
		$pairs = array();
		foreach ( $inputs as $name => $value ) {
			$pairs[] = rawurlencode( $name ) . '=' . rawurlencode( $value );
		}

		parse_str( implode( '&', $pairs ), $_POST );
	}

	/**
	 * Read a product's stored catalog item ID.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return string
	 */
	private function saved_id( int $product_id ): string {
		return (string) wc_get_product( $product_id )->get_meta( Single::EXTERNAL_PRODUCT_REFERENCE_FIELD );
	}

	/**
	 * Build a product field handler that does not register the admin hooks.
	 *
	 * @return Single
	 */
	private function handler(): Single {
		return new class() extends Single {

			/**
			 * Register no hooks.
			 */
			public function __construct() {}
		};
	}
}
