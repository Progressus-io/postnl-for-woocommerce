<?php
/**
 * Integration tests for the new API key settings behaviour that a unit test
 * cannot reach:
 *
 *  - Item 1: after a save, the settings the screen reads must reflect what was
 *    just written. A unit test on the status mapping passes while the screen is
 *    still wrong, because the bug is the Settings singleton keeping its pre-save
 *    cache; only a real save through process_admin_options() exercises it.
 *  - The old API key fields are gone from the form, but a stored old key survives.
 *
 * @package PostNLWooCommerce\Tests\Integration
 */

declare( strict_types = 1 );

namespace PostNLWooCommerce\Tests\Integration;

use PostNLWooCommerce\Shipping_Method\PostNL;
use PostNLWooCommerce\Shipping_Method\Settings;
use PostNLWooCommerce\Tests\IntegrationTestCase;

/**
 * Guards the post-save singleton refresh and the removed old key fields.
 */
class NewApiKeySettingsTest extends IntegrationTestCase {

	/**
	 * Backups restored on teardown.
	 *
	 * @var mixed
	 */
	private $orig_country;

	/**
	 * @var mixed
	 */
	private $orig_option;

	/**
	 * @var array<string, mixed>|null
	 */
	private $orig_settings = null;

	protected function setUp(): void {
		parent::setUp();

		$this->orig_country  = get_option( 'woocommerce_default_country' );
		$this->orig_option   = get_option( 'woocommerce_postnl_settings' );
		$this->orig_settings = Settings::get_instance()->settings;

		update_option( 'woocommerce_default_country', 'NL' );
	}

	protected function tearDown(): void {
		unset(
			$_POST['woocommerce_postnl_environment_mode'],
			$_POST['woocommerce_postnl_api_keys_new']
		);

		if ( false === $this->orig_option ) {
			delete_option( 'woocommerce_postnl_settings' );
		} else {
			update_option( 'woocommerce_postnl_settings', $this->orig_option );
		}

		update_option( 'woocommerce_default_country', $this->orig_country );

		if ( null !== $this->orig_settings ) {
			Settings::get_instance()->settings = $this->orig_settings;
		}

		parent::tearDown();
	}

	/**
	 * Item 1: the value read back after a save is the saved one, not the value the
	 * singleton cached before the save.
	 *
	 * @testdox process_admin_options refreshes the Settings singleton so the post-save screen is current.
	 */
	public function test_process_admin_options_refreshes_the_settings_singleton(): void {
		// Start from a clean stored state and prime the singleton so it holds the
		// pre-save (empty) new-key value in memory.
		update_option( 'woocommerce_postnl_settings', array() );
		$singleton = Settings::get_instance();
		$singleton->init_settings();

		$this->assertSame(
			'',
			$singleton->get_country_option( 'api_keys_new', '' ),
			'Precondition: the primed singleton holds no new key yet.'
		);

		// Simulate the admin saving the form. No customer details are posted, so the
		// save-time validation stops at "missing" before any live PostNL call.
		$_POST['woocommerce_postnl_environment_mode'] = 'production';
		$_POST['woocommerce_postnl_api_keys_new']     = 'PRIMEKEY-123';

		( new PostNL() )->process_admin_options();

		$this->assertSame(
			'PRIMEKEY-123',
			Settings::get_instance()->get_country_option( 'api_keys_new', '' ),
			'After the save the singleton must read the value just written, not the stale primed one.'
		);
	}

	/**
	 * The old key fields are gone from the form even when a key is stored.
	 *
	 * @testdox The old API key fields are never in the settings form.
	 */
	public function test_old_api_key_fields_are_not_in_the_form(): void {
		$settings = Settings::get_instance();

		$settings->settings                     = is_array( $settings->settings ) ? $settings->settings : array();
		$settings->settings['api_keys']         = 'OLDKEY-123';
		$settings->settings['api_keys_sandbox'] = 'OLDSANDBOX-123';
		$fields                                 = $settings->get_setting_fields();

		$this->assertArrayNotHasKey( 'api_keys', $fields );
		$this->assertArrayNotHasKey( 'api_keys_sandbox', $fields );
		$this->assertArrayHasKey( 'api_keys_new', $fields );
		$this->assertArrayHasKey( 'api_keys_sandbox_new', $fields );
	}

	/**
	 * A stored old key outlives a settings save and stays readable, so the banner
	 * and the log masking still know about it.
	 *
	 * @testdox A stored old API key survives a save and is still read.
	 */
	public function test_stored_old_api_key_survives_a_save(): void {
		update_option(
			'woocommerce_postnl_settings',
			array(
				'api_keys'         => 'OLDKEY-123',
				'api_keys_sandbox' => 'OLDSANDBOX-123',
			)
		);
		Settings::get_instance()->init_settings();

		$_POST['woocommerce_postnl_environment_mode'] = 'production';
		$_POST['woocommerce_postnl_api_keys_new']     = 'NEWKEY-123';

		( new PostNL() )->process_admin_options();

		$stored = get_option( 'woocommerce_postnl_settings' );
		$this->assertSame( 'OLDKEY-123', $stored['api_keys'] ?? null );
		$this->assertSame( 'OLDSANDBOX-123', $stored['api_keys_sandbox'] ?? null );
		$this->assertSame( 'OLDKEY-123', Settings::get_instance()->get_api_key() );
		$this->assertSame( 'OLDSANDBOX-123', Settings::get_instance()->get_api_key_sandbox() );
	}

	/**
	 * A key equal to the old key is not a new key: saving it clears any validated
	 * state, even one stored before this rule, and the status reads "Same as old key".
	 *
	 * @testdox Saving the old key as the API key leaves it unvalidated with the Same as old key status.
	 */
	public function test_saving_the_old_key_shows_same_as_old_key(): void {
		update_option(
			'woocommerce_postnl_settings',
			array(
				'environment_mode' => 'production',
				'api_keys'         => 'OLDKEY-123',
			)
		);
		update_option( Settings::NEW_API_KEY_VALIDATED_HASH_OPTION, hash( 'sha256', 'OLDKEY-123' ) );
		Settings::get_instance()->init_settings();

		$this->assertFalse(
			Settings::get_instance()->is_api_key_new_validated_value( 'OLDKEY-123', false ),
			'A stored hash for the old key must not count as validated.'
		);

		$_POST['woocommerce_postnl_environment_mode'] = 'production';
		$_POST['woocommerce_postnl_api_keys_new']     = 'OLDKEY-123';

		( new PostNL() )->process_admin_options();

		$settings = Settings::get_instance();
		$status   = $settings->get_new_key_status( false );

		$this->assertSame( '', (string) get_option( Settings::NEW_API_KEY_VALIDATED_HASH_OPTION, '' ), 'The save clears the validated hash.' );
		$this->assertFalse( $settings->is_api_key_new_validated() );
		$this->assertSame( 'Same', $status['header'] );
		$this->assertSame( 'Same as old key', $status['label'] );
		$this->assertNotSame( '#008a20', $status['color'], 'A same-as-old key must not show green.' );
	}
}
