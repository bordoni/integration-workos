<?php
/**
 * Tests for the password fallback locked by a wp-config.php constant.
 *
 * Constants can't be undefined once set, so this class runs only in the isolated
 * `constants` group (see ConfigSyncConstantsTest, which defines the same constant
 * as false):
 *
 * Default run: `slic run wpunit --skip-group constants`
 * Isolated:    `slic run wpunit --group constants`
 *
 * @group constants
 *
 * @package WorkOS\Tests\Wpunit
 */

namespace WorkOS\Tests\Wpunit;

use lucatume\WPBrowser\TestCase\WPTestCase;
use PHPUnit\Framework\Attributes\Group;
use WorkOS\Admin\DiagnosticsPage;
use WorkOS\Admin\Settings;
use WorkOS\App;
use WorkOS\Config;
use WorkOS\Options\Production;

/**
 * WORKOS_ALLOW_PASSWORD_FALLBACK beats a stored `true`.
 *
 * @group constants
 */
#[Group( 'constants' )]
class ConfigPasswordFallbackConstantTest extends WPTestCase {

	public function setUp(): void {
		parent::setUp();

		if ( ! defined( 'WORKOS_ALLOW_PASSWORD_FALLBACK' ) ) {
			define( 'WORKOS_ALLOW_PASSWORD_FALLBACK', false );
		}

		Config::set_active_environment( 'production' );
		update_option(
			'workos_production',
			[
				'api_key'                 => 'sk_test_fake',
				'client_id'               => 'client_fake',
				'environment_id'          => 'environment_test',
				'allow_password_fallback' => true,
			]
		);
		App::container()->get( Production::class )->reset();
	}

	public function tearDown(): void {
		delete_option( 'workos_production' );
		Config::set_active_environment( 'staging' );
		App::container()->get( Production::class )->reset();
		wp_set_current_user( 0 );
		unset( $_GET['env'] );

		parent::tearDown();
	}

	public function test_constant_wins_over_a_stored_true(): void {
		$this->assertTrue( (bool) workos()->option( 'allow_password_fallback' ) );
		$this->assertFalse( Config::is_password_fallback_allowed() );

		$method = new \ReflectionMethod( DiagnosticsPage::class, 'check_password_fallback' );
		$method->setAccessible( true );
		$row = $method->invoke( new DiagnosticsPage() );
		$this->assertTrue( $row['pass'] );
		$this->assertStringContainsString( 'locked by', $row['detail'] );
	}

	public function test_no_notice_and_a_locked_checkbox(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$settings = new Settings();

		ob_start();
		$settings->maybe_show_password_fallback_notice();
		$this->assertSame( '', (string) ob_get_clean() );

		$_GET['env'] = 'production';
		ob_start();
		$settings->render_constant_checkbox(
			[
				'setting' => 'allow_password_fallback',
				'label'   => 'Password Fallback',
			]
		);
		$field = (string) ob_get_clean();

		$this->assertStringContainsString( 'disabled', $field );
		$this->assertStringNotContainsString( 'checked', $field );
		$this->assertStringContainsString( 'WORKOS_ALLOW_PASSWORD_FALLBACK', $field );
	}
}
