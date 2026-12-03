<?php
/**
 * Integration tests for the A4 start position passed to the label PDF merger.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Library\CustomizedPDFMerger;
use PostNLWooCommerce\Library\PDF_Rotate;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;

/**
 * Merges A6 labels onto A4 sheets with valid and unknown start positions.
 */
class LabelStartPositionTest extends IntegrationTestCase {

	/**
	 * Files created during the test.
	 *
	 * @var string[]
	 */
	private $files = array();

	/**
	 * Backup of the settings singleton's loaded option array.
	 *
	 * @var array|null
	 */
	private $orig_settings = null;

	/**
	 * Backup of the store country.
	 *
	 * @var mixed
	 */
	private $orig_country = null;

	/**
	 * Use an NL store with label format A4.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orig_country  = get_option( 'woocommerce_default_country' );
		$this->orig_settings = Settings::get_instance()->settings;

		update_option( 'woocommerce_default_country', 'NL' );
		Settings::get_instance()->settings['label_format'] = 'A4';
	}

	/**
	 * Remove generated files and restore the settings.
	 */
	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}

		Settings::get_instance()->settings = $this->orig_settings;
		update_option( 'woocommerce_default_country', $this->orig_country );

		parent::tearDown();
	}

	/**
	 * Return a new temporary .pdf path; it and the file tempnam() creates are removed in tearDown.
	 *
	 * @param string $prefix File name prefix.
	 *
	 * @return string
	 */
	private function temp_path( string $prefix ): string {
		$base          = tempnam( sys_get_temp_dir(), $prefix );
		$this->files[] = $base;
		$this->files[] = $base . '.pdf';

		return $base . '.pdf';
	}

	/**
	 * Write a one page portrait label PDF, A6 unless another size is given.
	 *
	 * @param int[] $size Page width and height in mm.
	 *
	 * @return string Path to the PDF.
	 */
	private function make_a6_label( array $size = array( 105, 148 ) ): string {
		$pdf = new \FPDF( 'P', 'mm', $size );
		$pdf->AddPage();
		$pdf->SetFont( 'Helvetica', '', 12 );
		$pdf->Cell( 40, 10, 'PostNL label' );

		$path = $this->temp_path( 'postnl-label' );
		$pdf->Output( 'F', $path );

		return $path;
	}

	/**
	 * Merge A6 labels onto A4 from the given start position.
	 *
	 * @param string $position Start position on the first A4 page.
	 * @param int    $count    Number of labels.
	 * @param int[]  $size     Label page width and height in mm.
	 *
	 * @return string Merged PDF content.
	 */
	private function merge_from( string $position, int $count = 3, array $size = array( 105, 148 ) ): string {
		$merger = new CustomizedPDFMerger();

		for ( $i = 0; $i < $count; $i++ ) {
			$merger->addPDF( $this->make_a6_label( $size ) );
		}

		return $merger->merge( 'string', '', 'A', $position );
	}

	/**
	 * Count the pages of a PDF string.
	 *
	 * @param string $pdf PDF content.
	 *
	 * @return int
	 */
	private function page_count( string $pdf ): int {
		$path = $this->temp_path( 'postnl-merged' );
		file_put_contents( $path, $pdf ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		return ( new PDF_Rotate() )->setSourceFile( $path );
	}

	/**
	 * Return the decoded content streams of a PDF string, joined.
	 *
	 * @param string $pdf PDF content.
	 *
	 * @return string
	 */
	private function content_streams( string $pdf ): string {
		preg_match_all( '/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $matches );

		$decoded = array_map(
			static function ( $stream ) {
				$inflated = @gzuncompress( $stream ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Uncompressed streams are kept as they are.

				return false === $inflated ? $stream : $inflated;
			},
			$matches[1]
		);

		return implode( "\n", $decoded );
	}

	/**
	 * Start positions the bulk modal can send that are not one of the four options.
	 *
	 * @return array<string, array{0:string}>
	 */
	public static function unknown_positions(): array {
		return array(
			'undefined from a page rendered under A6' => array( 'undefined' ),
			'empty'                                   => array( '' ),
			'unknown value'                           => array( 'middle' ),
		);
	}

	/**
	 * @testdox An unknown start position merges like top-left instead of a fatal error.
	 *
	 * An orders page loaded while the format was A6 has no start position select,
	 * so its bulk modal sends 'undefined'. Printing from it after a switch to A4
	 * reached a modulo by zero in the merger.
	 *
	 * @dataProvider unknown_positions
	 *
	 * @param string $position Start position sent with the bulk action.
	 */
	public function test_unknown_position_falls_back_to_top_left( string $position ): void {
		$output = $this->merge_from( $position );

		$this->assertStringStartsWith( '%PDF-', $output );
		$this->assertSame( 1, $this->page_count( $output ) );
		$this->assertSame( $this->content_streams( $this->merge_from( 'top-left' ) ), $this->content_streams( $output ) );
	}

	/**
	 * @testdox A valid start position is kept: three labels from bottom-right need two pages.
	 */
	public function test_valid_position_is_kept(): void {
		$this->assertSame( 2, $this->page_count( $this->merge_from( 'bottom-right' ) ) );
	}

	/**
	 * @testdox Each of the four start positions keeps its own layout.
	 */
	public function test_each_valid_position_keeps_its_own_layout(): void {
		$pages   = array();
		$streams = array();

		foreach ( array( 'top-left', 'top-right', 'bottom-left', 'bottom-right' ) as $position ) {
			$output               = $this->merge_from( $position );
			$pages[ $position ]   = $this->page_count( $output );
			$streams[ $position ] = $this->content_streams( $output );
		}

		$this->assertSame(
			array(
				'top-left'     => 1,
				'top-right'    => 1,
				'bottom-left'  => 2,
				'bottom-right' => 2,
			),
			$pages
		);
		$this->assertCount( 4, array_unique( $streams ) );
	}

	/**
	 * @testdox An unknown start position wraps onto later pages like top-left.
	 */
	public function test_unknown_position_wraps_like_top_left(): void {
		$output = $this->merge_from( 'undefined', 9 );

		$this->assertSame( 3, $this->page_count( $output ) );
		$this->assertSame( $this->content_streams( $this->merge_from( 'top-left', 9 ) ), $this->content_streams( $output ) );
	}

	/**
	 * @testdox Label format A6 ignores the start position: one label per page.
	 */
	public function test_a6_format_ignores_the_position(): void {
		Settings::get_instance()->settings['label_format'] = 'A6';

		$output = $this->merge_from( 'undefined' );

		$this->assertSame( 3, $this->page_count( $output ) );
		$this->assertSame( $this->content_streams( $this->merge_from( 'top-left' ) ), $this->content_streams( $output ) );
	}

	/**
	 * @testdox A label that is not A6 sized keeps its own page whatever the start position.
	 */
	public function test_non_a6_label_ignores_the_position(): void {
		$output = $this->merge_from( 'undefined', 1, array( 210, 297 ) );

		$this->assertSame( 1, $this->page_count( $output ) );
		$this->assertSame( $this->content_streams( $this->merge_from( 'top-left', 1, array( 210, 297 ) ) ), $this->content_streams( $output ) );
	}
}
