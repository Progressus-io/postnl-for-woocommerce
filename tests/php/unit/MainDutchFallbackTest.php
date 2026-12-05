<?php
/**
 * Unit tests for loading the Dutch (Netherlands) translation on Dutch (Belgium) sites.
 *
 * @package PostNLWooCommerce\Tests
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests;

use Brain\Monkey\Filters;
use PostNLWooCommerce\Main;
use ReflectionClass;

/**
 * @covers \PostNLWooCommerce\Main
 */
class MainDutchFallbackTest extends UnitTestCase {

	/**
	 * The System Under Test.
	 *
	 * @var Main
	 */
	private $sut;

	/**
	 * Temporary languages folder.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Set up test fixtures.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->sut = ( new ReflectionClass( Main::class ) )->newInstanceWithoutConstructor();
		$this->dir = sys_get_temp_dir() . '/postnl-l10n-' . uniqid();

		mkdir( $this->dir );
		touch( "{$this->dir}/postnl-for-woocommerce-nl_NL.mo" );
		touch( "{$this->dir}/postnl-for-woocommerce-nl_NL-abc123.json" );
	}

	/**
	 * Tear down test fixtures.
	 */
	protected function tearDown(): void {
		array_map( 'unlink', glob( "{$this->dir}/*" ) );
		rmdir( $this->dir );

		parent::tearDown();
	}

	/**
	 * @testdox The plugin hooks the fallback into PHP and script translation loading with every argument it needs.
	 */
	public function test_fallback_is_hooked(): void {
		if ( ! defined( 'POSTNL_WC_PLUGIN_BASENAME' ) ) {
			define( 'POSTNL_WC_PLUGIN_BASENAME', 'postnl-for-woocommerce/postnl-for-woocommerce.php' );
		}

		Filters\expectAdded( 'load_textdomain_mofile' )
			->once()
			->with( array( $this->sut, 'use_dutch_translation_for_belgium' ), 10, 2 );
		Filters\expectAdded( 'load_script_translation_file' )
			->once()
			->with( array( $this->sut, 'use_dutch_script_translation_for_belgium' ), 10, 3 );

		$this->sut->init_hooks();
	}

	/**
	 * @testdox A missing nl_BE file loads the nl_NL file instead.
	 */
	public function test_nl_be_loads_the_nl_nl_files(): void {
		$this->assertSame(
			"{$this->dir}/postnl-for-woocommerce-nl_NL.mo",
			$this->sut->use_dutch_translation_for_belgium( "{$this->dir}/postnl-for-woocommerce-nl_BE.mo", 'postnl-for-woocommerce' )
		);
		$this->assertSame(
			"{$this->dir}/postnl-for-woocommerce-nl_NL-abc123.json",
			$this->sut->use_dutch_script_translation_for_belgium( "{$this->dir}/postnl-for-woocommerce-nl_BE-abc123.json", 'postnl-delivery-day-integration', 'postnl-for-woocommerce' )
		);
	}

	/**
	 * @testdox Other text domains, other locales, non-string values and a real nl_BE file are left alone.
	 */
	public function test_other_files_are_left_alone(): void {
		touch( "{$this->dir}/woocommerce-nl_NL.mo" );

		$this->assertSame(
			"{$this->dir}/woocommerce-nl_BE.mo",
			$this->sut->use_dutch_translation_for_belgium( "{$this->dir}/woocommerce-nl_BE.mo", 'woocommerce' )
		);
		$this->assertSame(
			"{$this->dir}/postnl-for-woocommerce-fr_BE.mo",
			$this->sut->use_dutch_translation_for_belgium( "{$this->dir}/postnl-for-woocommerce-fr_BE.mo", 'postnl-for-woocommerce' )
		);
		$this->assertFalse(
			$this->sut->use_dutch_script_translation_for_belgium( false, 'postnl-delivery-day-integration', 'postnl-for-woocommerce' )
		);
		$this->assertNull(
			$this->sut->use_dutch_translation_for_belgium( null, 'postnl-for-woocommerce' )
		);

		touch( "{$this->dir}/postnl-for-woocommerce-nl_BE.mo" );

		$this->assertSame(
			"{$this->dir}/postnl-for-woocommerce-nl_BE.mo",
			$this->sut->use_dutch_translation_for_belgium( "{$this->dir}/postnl-for-woocommerce-nl_BE.mo", 'postnl-for-woocommerce' )
		);
	}
}
