<?php
/**
 * Global helper functions.
 *
 * Loaded explicitly from bootstrap.php after WordPress is available.
 *
 * @package WorkOS
 */

use WorkOS\App;
use WorkOS\Auth\PasswordResetAdmin\RestApi;
use WorkOS\User;

defined( 'ABSPATH' ) || exit;

/**
 * Get the WorkOS plugin singleton instance.
 *
 * @return \WorkOS\Plugin
 */
function workos(): \WorkOS\Plugin {
	return \WorkOS\Plugin::instance();
}

/**
 * Log a debug message when WORKOS_DEBUG or WP_DEBUG is active.
 *
 * @param string $message Log message.
 * @param string $level   Log level: 'debug', 'info', 'warning', 'error'.
 */
function workos_log( string $message, string $level = 'debug' ): void {
	$is_debug = ( defined( 'WORKOS_DEBUG' ) && WORKOS_DEBUG )
		|| ( defined( 'WP_DEBUG' ) && WP_DEBUG );

	if ( ! $is_debug ) {
		return;
	}

	$prefix = sprintf( '[WorkOS][%s]', strtoupper( $level ) );

	if ( function_exists( 'error_log' ) ) {
		error_log( "{$prefix} {$message}" ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}

/**
 * Whether mail sent to an address can be delivered.
 *
 * False for addresses on reserved domains, which sites use to park accounts
 * during cleanups and merges (`someone@sanitized.fake`): the `.fake`,
 * `.invalid`, `.test`, `.example` and `.localhost` TLDs and `example.com`,
 * `example.net` and `example.org` (with their subdomains), and for anything
 * without a domain. The plugin won't push such an address to WorkOS or
 * create a WordPress user from it.
 *
 * @param string $email Email address.
 *
 * @return bool
 */
function workos_is_deliverable_email( string $email ): bool {
	$at     = strrpos( $email, '@' );
	$domain = false === $at ? '' : strtolower( rtrim( trim( substr( $email, $at + 1 ) ), '.' ) );

	$deliverable = '' !== $domain;

	if ( $deliverable ) {
		$labels = explode( '.', $domain );
		$tld    = end( $labels );
		$sld    = count( $labels ) >= 2 ? $labels[ count( $labels ) - 2 ] . '.' . $tld : '';

		$deliverable = ! in_array( $tld, [ 'fake', 'invalid', 'test', 'example', 'localhost' ], true )
			&& ! in_array( $sld, [ 'example.com', 'example.net', 'example.org' ], true );
	}

	/**
	 * Filters whether an email address is deliverable.
	 *
	 * @since 1.1.0
	 *
	 * @param bool   $deliverable Whether mail to the address can be delivered.
	 * @param string $email       Email address.
	 */
	return (bool) apply_filters( 'workos_is_deliverable_email', $deliverable, $email );
}

/**
 * Whether a user is linked to a WorkOS identity.
 *
 * Thin shortcut for {@see \WorkOS\User::is_sso()}. Remains true after
 * logout — checks the persistent link, not active session state. Pass
 * 0 (or omit) to target the currently-authenticated user.
 *
 * ```php
 * if ( workos_is_sso_user() ) {
 *     // Customize response for a user with a WorkOS identity.
 * }
 * ```
 *
 * @param int $user_id WP user ID; 0 or omitted targets the current user.
 *
 * @return bool
 */
function workos_is_sso_user( int $user_id = 0 ): bool {
	return User::is_sso( $user_id );
}

/**
 * Whether the user is currently signed in via WorkOS (access token stored).
 *
 * This matches the original `! empty( $workos_token )` check — the right
 * signal for "is this request running under a live WorkOS session?".
 * Use {@see workos_is_sso_user()} if you want to know whether the
 * account is linked regardless of login state.
 *
 * @param int $user_id WP user ID; 0 or omitted targets the current user.
 *
 * @return bool
 */
function workos_has_active_session( int $user_id = 0 ): bool {
	return User::has_active_session( $user_id );
}

/**
 * WorkOS user identifier for a WP user, or empty string when absent.
 *
 * @param int $user_id WP user ID; 0 or omitted targets the current user.
 *
 * @return string
 */
function workos_get_user_id( int $user_id = 0 ): string {
	return User::get_workos_id( $user_id );
}

/**
 * Stored WorkOS access token (JWT) for a user, or empty string when absent.
 *
 * Treat as opaque — the token may be expired. Validate with
 * `Api\Client::verify_access_token()` if authoritative status is needed,
 * or use {@see workos_get_valid_access_token()} to get one that is
 * refreshed when it has expired.
 *
 * @param int $user_id WP user ID; 0 or omitted targets the current user.
 *
 * @return string
 */
function workos_get_access_token( int $user_id = 0 ): string {
	return User::get_access_token( $user_id );
}

/**
 * Resolve an MFA helper's user argument: 0 or omitted means the current user.
 *
 * @internal Used by the `workos_mfa_*` helpers below.
 *
 * @param int $user_id WP user ID.
 *
 * @return int
 */
function workos_mfa_resolve_user_id( int $user_id ): int {
	return $user_id > 0 ? $user_id : get_current_user_id();
}

/**
 * A user's MFA status, reconciled with WorkOS.
 *
 * Calls WorkOS. Doesn't check capabilities: callers do.
 *
 * ```php
 * $status = workos_mfa_get_status();
 * if ( ! is_wp_error( $status ) && ! $status['enabled'] ) {
 *     // Nudge the user to turn on MFA.
 * }
 * ```
 *
 * Errors: `workos_mfa_user_not_linked` (409), `workos_api_error`.
 *
 * @param int $user_id WP user ID; 0 or omitted targets the current user.
 *
 * @return array|\WP_Error `{ enabled: bool, required: bool, factors: array }`.
 */
function workos_mfa_get_status( int $user_id = 0 ) {
	return \WorkOS\App::container()->get( \WorkOS\Mfa\FactorService::class )->status( workos_mfa_resolve_user_id( $user_id ) );
}

/**
 * Whether a user has a confirmed MFA factor.
 *
 * Reads the mirrored flag; no WorkOS call. {@see workos_mfa_get_status()}
 * reconciles it with WorkOS.
 *
 * @param int $user_id WP user ID; 0 or omitted targets the current user.
 *
 * @return bool
 */
function workos_mfa_is_enabled( int $user_id = 0 ): bool {
	return \WorkOS\App::container()->get( \WorkOS\Mfa\FactorService::class )->is_enabled( workos_mfa_resolve_user_id( $user_id ) );
}

/**
 * Whether a user must use MFA.
 *
 * True when an admin set the require flag, the user has a role listed in
 * the MFA settings, or the `workos_mfa_required_for_user` filter says so.
 *
 * @param int $user_id WP user ID; 0 or omitted targets the current user.
 *
 * @return bool
 */
function workos_mfa_is_required( int $user_id = 0 ): bool {
	$user_id = workos_mfa_resolve_user_id( $user_id );

	return $user_id > 0 && \WorkOS\App::container()->get( \WorkOS\Mfa\Policy::class )->is_required( $user_id );
}

/**
 * Set or clear the admin flag that requires MFA for a user.
 *
 * Logs `mfa.required_set` / `mfa.required_cleared` and fires
 * `workos_mfa_required_changed` when the value changes. Doesn't check
 * capabilities: callers do.
 *
 * ```php
 * // Require MFA for everyone who can publish.
 * add_action( 'set_user_role', function ( $user_id, $role ) {
 *     workos_mfa_set_required( $user_id, in_array( $role, [ 'editor', 'administrator' ], true ) );
 * }, 10, 2 );
 * ```
 *
 * Errors: `workos_mfa_invalid_user` (404).
 *
 * @param int  $user_id  WP user ID.
 * @param bool $required Whether the user must use MFA.
 *
 * @return bool|\WP_Error Whether the flag changed.
 */
function workos_mfa_set_required( int $user_id, bool $required ) {
	if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
		return new \WP_Error(
			'workos_mfa_invalid_user',
			__( 'User not found.', 'integration-workos' ),
			[ 'status' => 404 ]
		);
	}

	return \WorkOS\App::container()->get( \WorkOS\Mfa\FactorService::class )->set_required( $user_id, $required );
}

/**
 * A user's confirmed MFA factors, read from WorkOS.
 *
 * Errors: `workos_mfa_user_not_linked` (409), `workos_api_error`.
 *
 * @param int $user_id WP user ID; 0 or omitted targets the current user.
 *
 * @return array|\WP_Error List of `{ id, type, created }`.
 */
function workos_mfa_list_factors( int $user_id = 0 ) {
	return \WorkOS\App::container()->get( \WorkOS\Mfa\FactorService::class )->list_factors( workos_mfa_resolve_user_id( $user_id ) );
}

/**
 * Remove every MFA factor a user has.
 *
 * For a user who lost their authenticator. Logs `mfa.reset` and fires
 * `workos_mfa_reset`. Doesn't check capabilities: callers do.
 *
 * Errors: `workos_mfa_user_not_linked` (409), `workos_api_error`.
 *
 * @param int $user_id WP user ID.
 *
 * @return int|\WP_Error Number of factors removed.
 */
function workos_mfa_reset( int $user_id ) {
	return \WorkOS\App::container()->get( \WorkOS\Mfa\FactorService::class )->reset( $user_id );
}

/**
 * What a sign-in by this user would need after the first factor.
 *
 * `none`, `challenge`, `enroll` or `block`. Useful to warn a user before
 * they sign in through a profile that would block them. Only `plugin`
 * mode decides anything; other modes always return `none`.
 *
 * @param int                                 $user_id WP user ID; 0 or omitted targets the current user.
 * @param \WorkOS\Auth\AuthKit\Profile|string $profile Login Profile or its slug; default profile when omitted.
 *
 * @return string
 */
function workos_mfa_decision( int $user_id = 0, $profile = '' ): string {
	$user_id = workos_mfa_resolve_user_id( $user_id );

	if ( ! $profile instanceof \WorkOS\Auth\AuthKit\Profile ) {
		$repository = \WorkOS\App::container()->get( \WorkOS\Auth\AuthKit\ProfileRepository::class );
		$profile    = $repository->find_by_slug( '' !== $profile ? (string) $profile : \WorkOS\Auth\AuthKit\Profile::DEFAULT_SLUG );
	}

	if ( $user_id <= 0 || ! $profile ) {
		return \WorkOS\Mfa\Policy::NONE;
	}

	return \WorkOS\App::container()->get( \WorkOS\Mfa\Policy::class )->decide( $user_id, $profile );
}

/**
 * WorkOS access token (JWT) for a user, refreshed first when it has
 * expired or expires within a minute.
 *
 * Thin shortcut for {@see \WorkOS\User::get_valid_access_token()}. A
 * refresh rotates the stored access and refresh tokens, the same way the
 * `POST /wp-json/workos/v1/auth/session/refresh` endpoint does. Only pass
 * a user ID your own code trusts.
 *
 * ```php
 * $token = workos_get_valid_access_token();
 * if ( is_wp_error( $token ) ) {
 *     return $token; // Not linked, signed out, or the refresh failed.
 * }
 * $response = wp_remote_get( $url, [ 'headers' => [ 'Authorization' => 'Bearer ' . $token ] ] );
 * ```
 *
 * @param int $user_id WP user ID; 0 or omitted targets the current user.
 *
 * @return string|\WP_Error Access token, or `workos_user_not_linked`,
 *                          `workos_no_session`, `workos_refresh_failed`
 *                          or the WorkOS API error.
 */
function workos_get_valid_access_token( int $user_id = 0 ) {
	return User::get_valid_access_token( $user_id );
}

/**
 * Send a WorkOS password-reset email to a user.
 *
 * Runs the same code as the admin "Send password reset" action
 * (`POST /wp-json/workos/v1/admin/users/{id}/password-reset`): the user
 * must be linked and have an email, the Login Profile must allow resets,
 * the per-IP and per-user rate limits apply, `redirect_url` is checked by
 * `RedirectValidator`, and a `password_reset.admin_sent` row is written to
 * the activity log.
 *
 * It does not check capabilities. The REST route requires
 * `current_user_can( 'workos_send_password_reset', $user_id )` (which maps
 * to `edit_user`; see docs/capabilities.md); do the same check before
 * calling this from a request handler.
 *
 * ```php
 * if ( current_user_can( 'workos_send_password_reset', $user_id ) ) {
 *     $sent = workos_send_password_reset( $user_id, [ 'redirect_url' => home_url( '/account/' ) ] );
 * }
 * ```
 *
 * @param int   $user_id WP user ID.
 * @param array $args {
 *     Optional.
 *
 *     @type string $redirect_url Where to send the user after the reset. Must be on this site;
 *                                anything else falls back to the profile's post-login redirect.
 *     @type string $profile      Login Profile slug. Defaults to the default profile.
 * }
 *
 * @return true|\WP_Error True when WorkOS accepted the request; otherwise the same error
 *                        the REST route returns (`workos_user_not_found`, `workos_user_not_linked`,
 *                        `workos_user_missing_email`, `workos_profile_not_found`,
 *                        `workos_reset_disabled`, `workos_rate_limited`, or the WorkOS API error).
 */
function workos_send_password_reset( int $user_id, array $args = [] ) {
	$result = App::container()->get( RestApi::class )->send_for_user(
		$user_id,
		sanitize_text_field( (string) ( $args['redirect_url'] ?? '' ) ),
		sanitize_title( (string) ( $args['profile'] ?? '' ) )
	);

	return is_wp_error( $result ) ? $result : true;
}

/**
 * URL that ends the user's current WorkOS session.
 *
 * Thin shortcut for {@see \WorkOS\User::get_logout_url()}. Returns WorkOS's
 * session logout URL for the stored session (WorkOS redirects to
 * `$return_to` only when it is on the environment's sign-out redirect
 * list), or `wp_logout_url( $return_to )` when the user has no WorkOS
 * session. The WorkOS URL does not clear the WordPress auth cookie;
 * `wp_logout_url()` ends both.
 *
 * @param int    $user_id   WP user ID; 0 or omitted targets the current user.
 * @param string $return_to Optional URL to land on after sign-out.
 *
 * @return string
 */
function workos_get_logout_url( int $user_id = 0, string $return_to = '' ): string {
	return User::get_logout_url( $user_id, $return_to );
}

/**
 * Write a user's WorkOS metadata now.
 *
 * Call it after changing a value your `workos_user_metadata` filter reads (a
 * customer number, a legacy ID). Otherwise the plugin writes metadata only on
 * link, sign-in and profile save. It always reads the user from WorkOS, so it
 * also restores keys removed outside WordPress.
 *
 * ```php
 * update_user_meta( $user_id, 'billing_customer_id', $customer_id );
 * workos_sync_user_metadata( $user_id );
 * ```
 *
 * @param int $wp_user_id WP user ID.
 *
 * @return bool|\WP_Error True when metadata was written, false when WorkOS
 *                        already had it, WP_Error when the user isn't linked,
 *                        WorkOS isn't configured, or the API call failed.
 */
function workos_sync_user_metadata( int $wp_user_id ) {
	return \WorkOS\Sync\UserSync::sync_user_metadata( $wp_user_id );
}
