<?php
/**
 * Tests for the WordPress password fallback: off by default, and never a way around MFA.
 *
 * @package WorkOS\Tests\Wpunit
 */

namespace WorkOS\Tests\Wpunit;

use lucatume\WPBrowser\TestCase\WPTestCase;
use WorkOS\Admin\DiagnosticsPage;
use WorkOS\Admin\Settings;
use WorkOS\App;
use WorkOS\Auth\AuthKit\LoginTakeover;
use WorkOS\Auth\Login;
use WorkOS\Auth\PasswordReset;
use WorkOS\Config;
use WorkOS\Mfa\PasswordGuard;
use WorkOS\Options\Production;
use WorkOS\Sync\UserSync;
use WorkOS\UI\Renderer;

/**
 * Every fallback path reads the same default, and `workos`/`off` MFA modes refuse linked users' WordPress passwords.
 */
class PasswordFallbackTest extends WPTestCase {

	/**
	 * Linked WP user.
	 *
	 * @var int
	 */
	private int $linked;

	public function setUp(): void {
		parent::setUp();

		Config::set_active_environment( 'production' );
		$this->store( [] );

		$this->linked = static::factory()->user->create(
			[
				'user_login' => 'fallback_linked',
				'user_pass'  => 'wp_password_123',
				'user_email' => 'linked@example.com',
			]
		);
		UserSync::link_user( $this->linked, [ 'id' => 'user_fallback', 'email' => 'linked@example.com' ], 'test' );
	}

	public function tearDown(): void {
		unset( $_GET['fallback'] );
		remove_all_filters( 'workos_mfa_mode' );
		remove_all_filters( 'workos_mfa_allow_password_fallback' );
		// maybe_disable_password_fallback() may have detached core's handlers.
		add_filter( 'authenticate', 'wp_authenticate_username_password', 20, 3 );
		add_filter( 'authenticate', 'wp_authenticate_email_password', 20, 3 );
		wp_set_current_user( 0 );
		delete_option( 'workos_production' );
		Config::set_active_environment( 'staging' );
		App::container()->get( Production::class )->reset();

		parent::tearDown();
	}

	/**
	 * Store the production settings, with credentials so the plugin is enabled.
	 *
	 * @param array $settings Extra settings.
	 */
	private function store( array $settings ): void {
		update_option(
			'workos_production',
			array_merge(
				[
					'api_key'        => 'sk_test_fake',
					'client_id'      => 'client_fake',
					'environment_id' => 'environment_test',
				],
				$settings
			)
		);
		App::container()->get( Production::class )->reset();
	}

	/**
	 * Call a private method.
	 *
	 * @param object|string $target Instance, or class name for a static method.
	 * @param string        $method Method name.
	 * @param array         $args   Arguments.
	 *
	 * @return mixed
	 */
	private function call( $target, string $method, array $args = [] ) {
		$ref = new \ReflectionMethod( $target, $method );
		$ref->setAccessible( true );

		return $ref->invokeArgs( is_object( $target ) ? $target : null, $args );
	}

	/**
	 * Admin notices output.
	 *
	 * @return string
	 */
	private function notice(): string {
		ob_start();
		( new Settings() )->maybe_show_password_fallback_notice();

		return (string) ob_get_clean();
	}

	// ------------------------------ Default off ------------------------------

	public function test_off_when_never_set(): void {
		$this->assertFalse( Config::is_password_fallback_allowed() );

		$this->store( [ 'allow_password_fallback' => true ] );
		$this->assertTrue( Config::is_password_fallback_allowed() );
	}

	public function test_fallback_query_is_refused_by_default(): void {
		$_GET['fallback'] = '1';

		// Custom mode: wp-login.php?fallback=1 still gets the WorkOS sign-in.
		$this->assertTrue( $this->call( App::container()->get( LoginTakeover::class ), 'should_takeover' ) );

		// The classic form doesn't carry it onto its POST.
		$url = ( new Login() )->keep_classic_login_on_post( 'https://example.test/wp-login.php', 'wp-login.php', 'login_post' );
		$this->assertStringNotContainsString( 'fallback', $url );

		// The login button doesn't link to it.
		$links = $this->call( Renderer::class, 'build_links', [ [ 'show_registration' => false, 'show_password_fallback' => true, 'password_fallback_text' => '' ] ] );
		$this->assertStringNotContainsString( 'fallback=1', $links );

		// Lost password goes to WorkOS.
		$this->assertNotSame( 'https://example.test/lost', ( new PasswordReset() )->filter_lostpassword_url( 'https://example.test/lost', '' ) );
	}

	public function test_fallback_query_works_when_turned_on(): void {
		$this->store( [ 'allow_password_fallback' => true ] );
		$_GET['fallback'] = '1';

		$this->assertFalse( $this->call( App::container()->get( LoginTakeover::class ), 'should_takeover' ) );
		$this->assertStringContainsString( 'fallback=1', ( new Login() )->keep_classic_login_on_post( 'https://example.test/wp-login.php', 'wp-login.php', 'login_post' ) );
	}

	public function test_wordpress_password_handlers_are_removed_by_default(): void {
		( new Login() )->maybe_disable_password_fallback();

		$this->assertFalse( has_filter( 'authenticate', 'wp_authenticate_username_password' ) );
		$this->assertFalse( has_filter( 'authenticate', 'wp_authenticate_email_password' ) );
		$this->assertSame( 20, has_filter( 'authenticate', 'wp_authenticate_application_password' ) );
	}

	// ------------------------------ workos MFA mode ------------------------------

	public function test_workos_mode_refuses_a_linked_users_password(): void {
		$this->store( [ 'allow_password_fallback' => true ] );
		add_filter( 'workos_mfa_mode', static fn() => 'workos' );

		$result = wp_authenticate( 'fallback_linked', 'wp_password_123' );

		$this->assertWPError( $result );
		$this->assertSame( 'workos_mfa_step_unsupported', $result->get_error_code() );
		$this->assertStringContainsString( 'regular login page', $result->get_error_message() );
	}

	public function test_unlinked_users_pass_and_off_mode_refuses_linked_users(): void {
		$this->store( [ 'allow_password_fallback' => true ] );
		$unlinked = self::factory()->user->create( [ 'user_login' => 'local_admin', 'user_pass' => 'local_pw_123' ] );

		add_filter( 'workos_mfa_mode', static fn() => 'workos' );
		$this->assertSame( $unlinked, wp_authenticate( 'local_admin', 'local_pw_123' )->ID );
		$this->assertWPError( wp_authenticate( 'fallback_linked', 'wp_password_123' ) );

		// `off` only drops the plugin's step; WorkOS may still ask for a code.
		remove_all_filters( 'workos_mfa_mode' );
		add_filter( 'workos_mfa_mode', static fn() => 'off' );
		$this->assertWPError( wp_authenticate( 'fallback_linked', 'wp_password_123' ) );
		$this->assertSame( $unlinked, wp_authenticate( 'local_admin', 'local_pw_123' )->ID );
		$this->assertFalse( App::container()->get( PasswordGuard::class )->must_use_mfa( $this->linked ) );
	}

	public function test_workos_mode_keeps_the_application_password_exemption(): void {
		add_filter( 'workos_mfa_mode', static fn() => 'workos' );
		$user = get_userdata( $this->linked );

		$fire = static function ( $result ) use ( $user ) {
			do_action( 'application_password_did_authenticate', $user, [] );
			return $result;
		};
		add_filter( 'authenticate', $fire, 50 );
		$this->assertSame( $this->linked, apply_filters( 'authenticate', $user, 'fallback_linked', 'xxxx' )->ID );
		remove_filter( 'authenticate', $fire, 50 );

		// Without the application password, the same run is refused.
		$this->assertWPError( apply_filters( 'authenticate', $user, 'fallback_linked', 'xxxx' ) );
	}

	public function test_workos_mode_lets_sign_ins_workos_accepted_through(): void {
		add_filter( 'workos_mfa_mode', static fn() => 'workos' );
		$guard = App::container()->get( PasswordGuard::class );
		$user  = get_userdata( $this->linked );

		// Headless and the login button ask after WorkOS accepted the password.
		$this->assertFalse( $guard->must_use_mfa( $this->linked ) );

		// Headless marks the run; the guard then lets that user through.
		$mark = static function ( $result ) use ( $guard, $user ) {
			$guard->note_workos_auth( $user->ID );
			return $result;
		};
		add_filter( 'authenticate', $mark, 10 );
		$this->assertSame( $this->linked, apply_filters( 'authenticate', $user, 'fallback_linked', 'x' )->ID );
		remove_filter( 'authenticate', $mark, 10 );

		// The mark lasted only for its own run.
		$this->assertWPError( apply_filters( 'authenticate', $user, 'fallback_linked', 'x' ) );

		// The documented filter can still let a WordPress password through.
		add_filter( 'workos_mfa_allow_password_fallback', '__return_true' );
		$this->assertSame( $this->linked, apply_filters( 'authenticate', $user, 'fallback_linked', 'x' )->ID );
	}

	public function test_workos_mode_keeps_a_signed_in_user_and_an_unconfigured_site_working(): void {
		add_filter( 'workos_mfa_mode', static fn() => 'off' );
		$user = get_userdata( $this->linked );

		// wp-login.php runs wp_signon( [] ): core's cookie check, no password.
		$this->assertSame( $this->linked, apply_filters( 'authenticate', $user, '', '' )->ID );

		// Without WorkOS credentials there is no WorkOS sign-in to send them to.
		update_option( 'workos_production', [ 'allow_password_fallback' => true ] );
		App::container()->get( Production::class )->reset();
		$this->assertSame( $this->linked, wp_authenticate( 'fallback_linked', 'wp_password_123' )->ID );
	}

	// ------------------------------ Admin warnings ------------------------------

	public function test_notice_shows_to_admins_only_while_on(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame( '', $this->notice() );

		$this->store( [ 'allow_password_fallback' => true ] );
		$notice = $this->notice();
		$this->assertStringContainsString( 'password fallback is on', $notice );
		$this->assertStringContainsString( 'WORKOS_ALLOW_PASSWORD_FALLBACK', $notice );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( '', $this->notice() );
	}

	public function test_diagnostics_row_warns_while_on(): void {
		$off = $this->call( new DiagnosticsPage(), 'check_password_fallback' );
		$this->assertTrue( $off['pass'] );

		$this->store( [ 'allow_password_fallback' => true ] );
		$on = $this->call( new DiagnosticsPage(), 'check_password_fallback' );
		$this->assertFalse( $on['pass'] );
		$this->assertStringContainsString( 'WORKOS_ALLOW_PASSWORD_FALLBACK', $on['detail'] );
	}
}
