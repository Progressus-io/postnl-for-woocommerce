<?php
/**
 * Integration tests for the A4 start position on the bulk and single order label paths.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Library\PDF_Rotate;
use PostNLWooCommerce\Order\Base;
use PostNLWooCommerce\Order\Bulk;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;
use PostNLWooCommerce\Tests\Support\Fake_V4_Transport;
use PostNLWooCommerce\Tests\Support\Recording_Http_Client;
use PostNLWooCommerce\Tests\Support\Validated_Api_Key;

/**
 * Sends the request's start position through the bulk action, Bulk::merge_bulk_labels() and
 * Order\Base::maybe_merge_labels(), with label format A4.
 */
class BulkLabelStartPositionTest extends IntegrationTestCase {

	use Fake_V4_Transport;
	use Validated_Api_Key;

	/**
	 * Options changed by the tests, with their original values.
	 *
	 * @var array<string, mixed>
	 */
	private $orig_options = array();

	/**
	 * Backup of the settings singleton's loaded option array.
	 *
	 * @var array|null
	 */
	private $orig_settings = null;

	/**
	 * Backup of the request superglobals.
	 *
	 * @var array<string, array>
	 */
	private $orig_request = array();

	/**
	 * Files created during the test.
	 *
	 * @var string[]
	 */
	private $files = array();

	/**
	 * IDs of orders created during the test.
	 *
	 * @var int[]
	 */
	private $order_ids = array();

	/**
	 * Bulk handler whose hooks are removed in tearDown.
	 *
	 * @var Bulk|null
	 */
	private $hooked_bulk = null;

	/**
	 * Use an NL store with a full address and label format A4.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orig_request = array(
			'get'     => $_GET, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'post'    => $_POST, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'request' => $_REQUEST, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);

		$store = array(
			'woocommerce_default_country' => 'NL',
			'woocommerce_store_address'   => 'Prinses Beatrixlaan 23',
			'woocommerce_store_address_2' => '',
			'woocommerce_store_city'      => 'Den Haag',
			'woocommerce_store_postcode'  => '2595AK',
		);

		foreach ( $store as $name => $value ) {
			$this->orig_options[ $name ] = get_option( $name );
			update_option( $name, $value );
		}

		// The bulk action writes its notices here; tearDown puts the original back.
		$this->orig_options['_postnl_bulk_action_confirmation'] = get_option( '_postnl_bulk_action_confirmation' );

		$this->orig_settings = Settings::get_instance()->settings;

		Settings::get_instance()->settings['label_format']               = 'A4';
		Settings::get_instance()->settings['return_shipment_and_labels'] = 'none';
		Settings::get_instance()->settings['auto_complete_order']        = 'no';
		Settings::get_instance()->settings['woocommerce_email']          = 'no';
		Settings::get_instance()->settings['environment_mode']           = 'sandbox';
		Settings::get_instance()->settings['customer_code']              = 'DEVC';
		Settings::get_instance()->settings['customer_num']               = '11223344';

		// Labels only run on V4 with a validated key; the fake transport answers the label call.
		$this->set_validated_api_key( 'test-v4-key' );
		$this->fake_v4_transport( new Recording_Http_Client( $this->v4_label_response() ) );
		add_filter( 'pre_http_request', array( $this, 'block_postnl_http' ), 10, 3 );

		// Only a label write creates the folder, and the merge tests write there without one.
		wp_mkdir_p( POSTNL_UPLOADS_DIR );
	}

	/**
	 * Remove generated files and orders and restore the settings, options and request.
	 */
	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'block_postnl_http' ), 10 );
		$this->restore_v4_transport();
		$this->clear_validated_api_key();

		if ( null !== $this->hooked_bulk ) {
			$this->unhook( $this->hooked_bulk );
			$this->hooked_bulk = null;
		}

		foreach ( $this->order_ids as $order_id ) {
			foreach ( (array) glob( trailingslashit( POSTNL_UPLOADS_DIR ) . 'postnl-' . $order_id . '-*' ) as $file ) {
				$this->files[] = $file;
			}

			$order = wc_get_order( $order_id );
			if ( $order instanceof \WC_Order ) {
				$order->delete( true );
			}
		}

		$this->files[] = $this->bulk_file();

		foreach ( $this->files as $file ) {
			if ( is_string( $file ) && file_exists( $file ) ) {
				unlink( $file );
			}
		}

		delete_transient( '_postnl_bulk_download_labels_file_' . get_current_user_id() );

		foreach ( $this->orig_options as $name => $value ) {
			if ( false === $value ) {
				delete_option( $name );
				continue;
			}

			update_option( $name, $value );
		}

		Settings::get_instance()->settings = $this->orig_settings;

		$_GET     = $this->orig_request['get'];
		$_POST    = $this->orig_request['post'];
		$_REQUEST = $this->orig_request['request'];

		parent::tearDown();
	}

	/**
	 * Labelconfirm response with one shipment item carrying an A6 label PDF.
	 *
	 * @return string
	 */
	private function v4_label_response(): string {
		return (string) wp_json_encode(
			array(
				'items' => array(
					array(
						'barcode' => '3SDEVC0000001',
						'labels'  => array(
							array(
								'label'      => base64_encode( $this->a6_label_content() ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
								'outputType' => 'pdf',
								'labelType'  => 'Label',
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Refuse any PostNL request outside the fake V4 transport, so no label reaches PostNL.
	 *
	 * @param false|array $response Short-circuit response.
	 * @param array       $args     Request arguments.
	 * @param string      $url      Request URL.
	 *
	 * @return false|\WP_Error
	 */
	public function block_postnl_http( $response, $args, $url ) {
		if ( false !== strpos( $url, 'postnl.nl' ) ) {
			return new \WP_Error( 'postnl_test_blocked', 'PostNL requests are blocked in this test: ' . $url );
		}

		return $response;
	}

	/**
	 * Remove every callback the given object registered, so its admin-only filters don't reach later tests.
	 *
	 * @param object $instance Object whose methods are hooked.
	 */
	private function unhook( $instance ): void {
		global $wp_filter;

		foreach ( $wp_filter as $tag => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( is_array( $callback['function'] ) && $instance === $callback['function'][0] ) {
						remove_filter( $tag, $callback['function'], $priority );
					}
				}
			}
		}
	}

	/**
	 * Return the path of the merged bulk file for the current user.
	 *
	 * @return string
	 */
	private function bulk_file(): string {
		return trailingslashit( POSTNL_UPLOADS_DIR ) . 'postnl-bulk-' . get_current_user_id() . '.pdf';
	}

	/**
	 * Return a one page portrait A6 label PDF as a string.
	 *
	 * @return string
	 */
	private function a6_label_content(): string {
		$pdf = new \FPDF( 'P', 'mm', array( 105, 148 ) );
		$pdf->AddPage();
		$pdf->SetFont( 'Helvetica', '', 12 );
		$pdf->Cell( 40, 10, 'PostNL label' );

		return $pdf->Output( 'S' );
	}

	/**
	 * Write a one page portrait A6 label PDF.
	 *
	 * @return string Path to the PDF.
	 */
	private function make_a6_label(): string {
		$base          = tempnam( sys_get_temp_dir(), 'postnl-label' );
		$path          = $base . '.pdf';
		$this->files[] = $base;
		$this->files[] = $path;

		file_put_contents( $path, $this->a6_label_content() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		return $path;
	}

	/**
	 * Count the pages of a PDF file.
	 *
	 * @param string $path PDF path.
	 *
	 * @return int
	 */
	private function page_count( string $path ): int {
		return ( new PDF_Rotate() )->setSourceFile( $path );
	}

	/**
	 * Return the decoded content streams of a PDF file, joined.
	 *
	 * @param string $path PDF path.
	 *
	 * @return string
	 */
	private function content_streams( string $path ): string {
		preg_match_all( '/stream\r?\n(.*?)\r?\nendstream/s', (string) file_get_contents( $path ), $matches ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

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
	 * Bulk handler with no hooks, so merge_bulk_labels() can be called directly.
	 *
	 * @return Bulk
	 */
	private function bulk_probe(): Bulk {
		return new class() extends Bulk {
			/**
			 * No hooks; the probe only merges.
			 */
			public function init_hooks() {}
		};
	}

	/**
	 * Run merge_bulk_labels() on three A6 labels with the given request value.
	 *
	 * @param mixed $position Value of the request's start position, or null to leave it out.
	 *
	 * @return array Bulk message.
	 */
	private function merge_bulk_from( $position ): array {
		unset( $_GET['postnl_position_printing_labels'] );

		if ( null !== $position ) {
			$_GET['postnl_position_printing_labels'] = $position;
		}

		$gen_labels = array(
			array(
				'label' => array(
					'filepath'     => $this->make_a6_label(),
					'merged_files' => array( $this->make_a6_label(), $this->make_a6_label(), $this->make_a6_label() ),
				),
			),
		);

		return $this->bulk_probe()->merge_bulk_labels( $gen_labels );
	}

	/**
	 * Create an NL order that the label request accepts.
	 *
	 * @return \WC_Order
	 */
	private function make_order(): \WC_Order {
		$order = wc_create_order();
		$order->set_shipping_first_name( 'Jan' );
		$order->set_shipping_last_name( 'Jansen' );
		$order->set_shipping_address_1( 'Lange Voorhout 9' );
		$order->set_shipping_city( 'Den Haag' );
		$order->set_shipping_postcode( '2514EA' );
		$order->set_shipping_country( 'NL' );
		$order->set_billing_email( 'jan@example.com' );
		$order->save();

		$this->order_ids[] = $order->get_id();

		return $order;
	}

	/**
	 * Bulk action hooks for the legacy and HPOS orders screens.
	 *
	 * @return array<string, array{0:string}>
	 */
	public static function bulk_action_hooks(): array {
		return array(
			'legacy orders screen' => array( 'handle_bulk_actions-edit-shop_order' ),
			'HPOS orders screen'   => array( 'handle_bulk_actions-woocommerce_page_wc-orders' ),
		);
	}

	/**
	 * @testdox The bulk Create Label action with an unknown start position still writes the bulk file.
	 *
	 * Runs a Bulk handler with its real hooks through the orders screen hook, with only the PostNL API faked.
	 *
	 * @dataProvider bulk_action_hooks
	 *
	 * @param string $hook Bulk action hook of the orders screen.
	 */
	public function test_bulk_action_with_unknown_position_writes_the_bulk_file( string $hook ): void {
		$this->hooked_bulk = new Bulk();

		$this->assertNotFalse(
			has_filter( $hook, array( $this->hooked_bulk, 'bulk_action_create_label' ) ),
			'The plugin must handle the bulk action on this screen.'
		);

		$order = $this->make_order();

		$_GET['postnl_position_printing_labels'] = 'undefined';
		$_REQUEST                                = $_GET;

		$this->assertSame( 'redirect-url', apply_filters( $hook, 'redirect-url', 'postnl-create-label', array( $order->get_id() ) ) );

		$messages = get_option( '_postnl_bulk_action_confirmation' );
		$types    = wp_list_pluck( array_slice( $messages, 1 ), 'type' );
		$texts    = implode( "\n", wp_list_pluck( array_slice( $messages, 1 ), 'message' ) );

		$this->assertSame( array( 'success', 'success' ), $types, $texts );
		$this->assertStringContainsString( 'Bulk PostNL labels file created', $texts );
		$this->assertSame( 1, $this->page_count( $this->bulk_file() ) );
	}

	/**
	 * Request values that are not one of the four start positions.
	 *
	 * @return array<string, array{0:mixed}>
	 */
	public static function unknown_request_values(): array {
		return array(
			'undefined from a page rendered under A6' => array( 'undefined' ),
			'array, sanitized to an empty string'     => array( array( 'top-right' ) ),
			'HTML around a valid value'               => array( '<b>bottom-right</b>x' ),
		);
	}

	/**
	 * @testdox merge_bulk_labels() merges an unknown request value like top-left.
	 *
	 * @dataProvider unknown_request_values
	 *
	 * @param mixed $position Request value.
	 */
	public function test_merge_bulk_labels_falls_back_to_top_left( $position ): void {
		$message = $this->merge_bulk_from( $position );

		$this->assertSame( 'success', $message['type'] );
		$unknown = $this->content_streams( $this->bulk_file() );

		$this->merge_bulk_from( 'top-left' );

		$this->assertSame( $this->content_streams( $this->bulk_file() ), $unknown );
	}

	/**
	 * Request values the bulk modal sends, and the pages three labels need.
	 *
	 * @return array<string, array{0:?string, 1:int}>
	 */
	public static function valid_request_values(): array {
		return array(
			'no start position sent' => array( null, 1 ),
			'top-left'               => array( 'top-left', 1 ),
			'top-right'              => array( 'top-right', 1 ),
			'bottom-left'            => array( 'bottom-left', 2 ),
			'bottom-right'           => array( 'bottom-right', 2 ),
		);
	}

	/**
	 * @testdox merge_bulk_labels() keeps a start position the modal sends.
	 *
	 * @dataProvider valid_request_values
	 *
	 * @param string|null $position Request value, or null when none is sent.
	 * @param int         $pages    Expected A4 pages for three labels.
	 */
	public function test_merge_bulk_labels_keeps_valid_positions( ?string $position, int $pages ): void {
		$message = $this->merge_bulk_from( $position );

		$this->assertSame( 'success', $message['type'] );
		$this->assertSame( $pages, $this->page_count( $this->bulk_file() ) );
	}

	/**
	 * @testdox The single order merge falls back to top-left for an unknown posted start position.
	 */
	public function test_single_order_merge_falls_back_to_top_left(): void {
		$order   = $this->make_order();
		$handler = new class() extends Base {
			/**
			 * No hooks; the probe only merges.
			 */
			public function init_hooks() {}
		};

		$labels = array(
			array(
				'type'     => 'label',
				'barcode'  => '3SPRTEST0001',
				'filepath' => $this->make_a6_label(),
			),
			array(
				'type'     => 'return-label',
				'barcode'  => '3SPRTEST0002',
				'filepath' => $this->make_a6_label(),
			),
		);

		$_POST['postnl_position_printing_labels'] = 'undefined';

		$merged = $handler->maybe_merge_labels( $labels, $order, '3SPRTEST0001', 'label' );

		$this->assertFileExists( $merged['label']['filepath'] );
		$this->assertSame( 1, $this->page_count( $merged['label']['filepath'] ) );
	}
}
