<?php
/**
 * Unit tests for the new API key banner: which banner each NewKey state gets,
 * the final reminder switch, the 24-hour "Remind me later" window and the copy.
 *
 * @package PostNLWooCommerce\Tests\Admin
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Admin;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use PostNLWooCommerce\Admin\Api_Key_Banner;
use PostNLWooCommerce\Tests\UnitTestCase;
use ReflectionMethod;

/**
 * @covers \PostNLWooCommerce\Admin\Api_Key_Banner
 */
class Api_Key_BannerTest extends UnitTestCase {

	/**
	 * The System Under Test.
	 *
	 * @var Api_Key_Banner
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	protected function setUp(): void {
		parent::setUp();

		if ( ! defined( 'DAY_IN_SECONDS' ) ) {
			define( 'DAY_IN_SECONDS', 86400 );
		}

		if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
			define( 'HOUR_IN_SECONDS', 3600 );
		}

		Functions\stubs( array( '__' ) );

		$this->sut = new Api_Key_Banner();
	}

	/**
	 * The banner copy for a banner type.
	 *
	 * @param string $banner Banner type.
	 *
	 * @return string
	 */
	private function message( string $banner ): string {
		$method = new ReflectionMethod( Api_Key_Banner::class, 'get_message' );
		$method->setAccessible( true );

		return $method->invoke( $this->sut, $banner );
	}

	/**
	 * @testdox The banner follows the NewKey state: A for No and Entered, B for Same, none for Yes.
	 * @dataProvider state_provider
	 *
	 * @param string $state    NewKey header value.
	 * @param string $expected Expected banner.
	 */
	public function test_banner_follows_the_new_key_state( string $state, string $expected ): void {
		$this->assertSame( $expected, $this->sut->get_banner_for_state( $state, false ), "NewKey = {$state}." );
	}

	/**
	 * NewKey states and the banner each one gets while the final reminder is off.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function state_provider(): array {
		return array(
			'No'      => array( 'No', Api_Key_Banner::BANNER_REQUEST_KEY ),
			'Entered' => array( 'Entered', Api_Key_Banner::BANNER_REQUEST_KEY ),
			'Same'    => array( 'Same', Api_Key_Banner::BANNER_SAME_KEY ),
			'Yes'     => array( 'Yes', '' ),
		);
	}

	/**
	 * @testdox The final reminder replaces banners A and B for every state except Yes.
	 * @dataProvider final_reminder_provider
	 *
	 * @param string $state    NewKey header value.
	 * @param string $expected Expected banner.
	 */
	public function test_final_reminder_replaces_banners_a_and_b( string $state, string $expected ): void {
		$this->assertSame( $expected, $this->sut->get_banner_for_state( $state, true ), "NewKey = {$state}." );
	}

	/**
	 * NewKey states and the banner each one gets while the final reminder is on.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function final_reminder_provider(): array {
		return array(
			'No'      => array( 'No', Api_Key_Banner::BANNER_FINAL_REMINDER ),
			'Entered' => array( 'Entered', Api_Key_Banner::BANNER_FINAL_REMINDER ),
			'Same'    => array( 'Same', Api_Key_Banner::BANNER_FINAL_REMINDER ),
			'Yes'     => array( 'Yes', '' ),
		);
	}

	/**
	 * @testdox A NewKey value outside No, Same, Entered and Yes gets banner A, or C once the final reminder is on.
	 */
	public function test_unknown_state_gets_the_request_banner(): void {
		$this->assertSame( Api_Key_Banner::BANNER_REQUEST_KEY, $this->sut->get_banner_for_state( '', false ) );
		$this->assertSame( Api_Key_Banner::BANNER_REQUEST_KEY, $this->sut->get_banner_for_state( 'yes', false ), 'The check is case-sensitive, as the header values are.' );
		$this->assertSame( Api_Key_Banner::BANNER_FINAL_REMINDER, $this->sut->get_banner_for_state( '', true ) );
	}

	/**
	 * @testdox The final reminder is off by default.
	 */
	public function test_final_reminder_is_off_by_default(): void {
		$this->assertFalse( $this->sut->is_final_reminder_enabled() );
	}

	/**
	 * @testdox The final reminder can be switched on with the postnl_api_key_banner_final_reminder_enabled filter.
	 */
	public function test_final_reminder_can_be_switched_on_with_a_filter(): void {
		Filters\expectApplied( 'postnl_api_key_banner_final_reminder_enabled' )->once()->with( false )->andReturn( true );

		$this->assertTrue( $this->sut->is_final_reminder_enabled() );
	}

	/**
	 * @testdox Remind me later hides the banner for 24 hours after the click.
	 * @dataProvider remind_later_provider
	 *
	 * @param mixed $stored   Stored user option value.
	 * @param bool  $expected Whether the banner is hidden.
	 */
	public function test_remind_later_hides_the_banner_for_24_hours( $stored, bool $expected ): void {
		$stored = is_callable( $stored ) ? $stored() : $stored;

		Functions\expect( 'get_user_option' )
			->once()
			->with( Api_Key_Banner::USER_OPTION_REMIND_LATER, 7 )
			->andReturn( $stored );

		$this->assertSame( $expected, $this->sut->is_reminding_later( 7 ) );
	}

	/**
	 * Stored "Remind me later" values and whether the banner is still hidden.
	 *
	 * @return array<string, array{mixed, bool}>
	 */
	public static function remind_later_provider(): array {
		return array(
			'never clicked'           => array( false, false ),
			'empty value'             => array( '', false ),
			'clicked a minute ago'    => array( static fn() => time() - 60, true ),
			'clicked 23h59m ago'      => array( static fn() => time() - DAY_IN_SECONDS + 60, true ),
			'clicked exactly 24h ago' => array( static fn() => time() - DAY_IN_SECONDS, false ),
			'clicked two days ago'    => array( static fn() => time() - 2 * DAY_IN_SECONDS, false ),
			'clicked an hour ahead'   => array( static fn() => time() + HOUR_IN_SECONDS, true ),
			'numeric string, 1h ago'  => array( static fn() => (string) ( time() - HOUR_IN_SECONDS ), true ),
			'numeric string, 25h ago' => array( static fn() => (string) ( time() - DAY_IN_SECONDS - HOUR_IN_SECONDS ), false ),
		);
	}

	/**
	 * @testdox Remind me later stores the current time in a new per-user, per-site option.
	 */
	public function test_remind_later_stores_the_current_time(): void {
		$before = time();

		Functions\expect( 'update_user_option' )
			->once()
			->with(
				7,
				'postnl_api_key_banner_remind_later_at',
				Mockery::on(
					static function ( $value ) use ( $before ) {
						return is_int( $value ) && $value >= $before && $value <= time();
					}
				)
			);

		$this->sut->remind_later( 7 );
	}

	/**
	 * @testdox The banner copy has no quotes, digits or month names and writes API key without a dash.
	 * @dataProvider banner_provider
	 *
	 * @param string $banner Banner type.
	 */
	public function test_copy_has_no_quotes_dates_or_dashed_api_key( string $banner ): void {
		$message = $this->message( $banner );

		$this->assertStringContainsString( 'API key', $message );
		$this->assertStringNotContainsString( 'API-key', $message );
		$this->assertDoesNotMatchRegularExpression( '/\d|January|February|March|April|May|June|July|August|September|October|November|December/i', $message );
		$this->assertDoesNotMatchRegularExpression( '/["\x{201C}\x{201D}\x{2018}\x{2019}]|\'[A-Z]/u', $message );
	}

	/**
	 * Banner types.
	 *
	 * @return array<string, array{string}>
	 */
	public static function banner_provider(): array {
		return array(
			'A' => array( Api_Key_Banner::BANNER_REQUEST_KEY ),
			'B' => array( Api_Key_Banner::BANNER_SAME_KEY ),
			'C' => array( Api_Key_Banner::BANNER_FINAL_REMINDER ),
		);
	}

	/**
	 * @testdox Text WordPress already translated is left as it is.
	 */
	public function test_translated_text_is_left_alone(): void {
		Functions\expect( 'determine_locale' )->never();

		$this->assertSame( 'Herinner me later', $this->sut->translate_for_belgium( 'Herinner me later', 'Remind me later' ) );
	}

	/**
	 * @testdox The banner text is left as it is for $locale.
	 * @dataProvider other_locale_provider
	 *
	 * @param string $locale Admin locale.
	 */
	public function test_other_locales_keep_the_text( string $locale ): void {
		Functions\when( 'determine_locale' )->justReturn( $locale );

		$this->assertSame( 'Remind me later', $this->sut->translate_for_belgium( 'Remind me later', 'Remind me later' ) );
	}

	/**
	 * Locales other than Dutch (Belgium).
	 *
	 * @return array<string, array{string}>
	 */
	public static function other_locale_provider(): array {
		return array(
			'en_US'        => array( 'en_US' ),
			'nl_NL'        => array( 'nl_NL' ),
			'nl_NL_formal' => array( 'nl_NL_formal' ),
			'fr_BE'        => array( 'fr_BE' ),
		);
	}

	/**
	 * @testdox Each banner has its own copy.
	 */
	public function test_each_banner_has_its_own_copy(): void {
		$this->assertStringStartsWith( 'Our records show that you have not yet requested', $this->message( Api_Key_Banner::BANNER_REQUEST_KEY ) );
		$this->assertStringContainsString( 'filled in the old API key in the new API key field', $this->message( Api_Key_Banner::BANNER_SAME_KEY ) );
		$this->assertStringStartsWith( 'Please note: next week', $this->message( Api_Key_Banner::BANNER_FINAL_REMINDER ) );
	}
}
