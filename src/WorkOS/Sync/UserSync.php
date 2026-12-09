<?php
/**
 * Bidirectional user synchronization.
 *
 * @package WorkOS\Sync
 */

namespace WorkOS\Sync;

use WorkOS\ActivityLog\EventLogger;
use WorkOS\Api\Client;
use WorkOS\Auth\ChangeEmail\RestApi as ChangeEmailRestApi;
use WorkOS\Config;
use WorkOS\Organization\Manager as OrganizationManager;
use WorkOS\Webhook\EventGuard;
use WP_Session_Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * Handles user data sync between WorkOS and WordPress.
 */
class UserSync {

	/**
	 * User meta: `updated_at` of the last WorkOS user payload applied to this account.
	 */
	public const META_UPDATED_AT = '_workos_updated_at';

	/**
	 * User meta holding the most recent refused re-link attempt, shown on the
	 * user's profile. Cleared when the account is linked to a new identity.
	 */
	public const META_LINK_REFUSED = '_workos_link_refused';

	/**
	 * User meta holding the last failed profile push to WorkOS (error code,
	 * message, fields, time), shown on the user's profile. Cleared by the
	 * next successful push.
	 */
	public const META_SYNC_ERROR = '_workos_sync_error';

	/**
	 * User meta: hash of the WorkOS ID and site metadata last sent, so an
	 * unchanged set costs no API call. Only stored once a site adds its own keys.
	 */
	public const META_METADATA_HASH = '_workos_metadata_hash';

	/**
	 * WorkOS metadata limits, per https://workos.com/docs/authkit/metadata:
	 * up to 10 key-value pairs per user, keys up to 40 characters and values
	 * up to 600 characters, ASCII only.
	 */
	public const METADATA_MAX_KEYS      = 10;
	public const METADATA_MAX_KEY_LEN   = 40;
	public const METADATA_MAX_VALUE_LEN = 600;

	/**
	 * User meta set when pushing a WP user to WorkOS failed because its email
	 * already belongs to a WorkOS user: that user's ID, the source and the time.
	 * Not a link; the person still has to sign in to prove the address is
	 * theirs. Cleared when the account is linked.
	 */
	public const META_PENDING_MATCH = '_workos_pending_match';

	/**
	 * Flag to prevent infinite sync loops.
	 *
	 * @var bool
	 */
	private static bool $syncing = false;

	/**
	 * User meta keys mirrored to the WorkOS user's name fields.
	 */
	private const NAME_META_KEYS = [ 'first_name', 'last_name' ];

	/**
	 * Name fields changed on linked users and not yet pushed to WorkOS,
	 * keyed by WP user ID, then by meta key.
	 *
	 * @var array<int, array<string, true>>
	 */
	private static array $pending_names = [];

	/**
	 * Refreshes the current organization membership and mapped role.
	 *
	 * @var MembershipSync
	 */
	private MembershipSync $membership_sync;

	/**
	 * Fetches the profile for inbound refreshes.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Register user sync hooks with the shared inbound services.
	 *
	 * @param MembershipSync $membership_sync Membership refresh service.
	 * @param Client         $client          WorkOS API client.
	 */
	public function __construct( MembershipSync $membership_sync, Client $client ) {
		$this->membership_sync = $membership_sync;
		$this->client          = $client;

		// WP -> WorkOS: push profile updates and new user creation.
		add_action( 'profile_update', [ $this, 'push_profile_to_workos' ], 10, 3 );
		add_action( 'user_register', [ $this, 'push_user_to_workos' ], 10, 2 );

		// Names live in user meta, which wp_insert_user() writes before
		// `profile_update` fires, so `$old_data` already holds the new value.
		// Record the change as the meta is written instead; `profile_update`
		// sends it, and `shutdown` sends changes made with update_user_meta().
		add_action( 'added_user_meta', [ $this, 'queue_name_change' ], 10, 3 );
		add_action( 'updated_user_meta', [ $this, 'queue_name_change' ], 10, 3 );
		add_action( 'shutdown', [ $this, 'flush_name_changes' ] );

		// WorkOS -> WP: webhook handlers (dot notation matches WorkOS webhook event names).
		add_action( 'workos_webhook_user.updated', [ $this, 'handle_user_updated' ] );
		add_action( 'workos_webhook_user.created', [ $this, 'handle_user_created' ] );
		add_action( 'workos_webhook_user.deleted', [ $this, 'handle_user_deleted' ] );

		// Sync platform metadata on login.
		add_action( 'workos_user_authenticated', [ $this, 'sync_metadata_on_login' ], 10, 2 );

		// Push the site's own metadata keys when a profile is saved.
		add_action( 'profile_update', [ $this, 'sync_metadata_on_profile_update' ], 20 );
	}

	/**
	 * Check if a sync operation is currently in progress.
	 *
	 * @return bool
	 */
	public static function is_syncing(): bool {
		return self::$syncing;
	}

	/**
	 * Find an existing WP user by WorkOS ID or email, or create a new one.
	 *
	 * With Re-link Protection on, an email match on a WP user that is already
	 * linked to a different WorkOS user returns a `workos_link_conflict`
	 * error instead of that WP user.
	 *
	 * @param array  $workos_user WorkOS user data.
	 * @param string $source      What is asking, for logs (e.g. 'login', 'webhook').
	 *
	 * @return \WP_User|\WP_Error
	 */
	public static function find_or_create_wp_user( array $workos_user, string $source = '' ) {
		$workos_id = $workos_user['id'] ?? '';
		$email     = $workos_user['email'] ?? '';

		if ( empty( $workos_id ) || empty( $email ) ) {
			return new \WP_Error(
				'workos_invalid_user',
				__( 'WorkOS user data is missing required fields.', 'integration-workos' )
			);
		}

		// 1. Check if already linked by WorkOS ID.
		$linked_user_id = self::get_wp_user_id_by_workos_id( $workos_id );
		if ( $linked_user_id ) {
			$user = get_user_by( 'id', $linked_user_id );
			if ( $user ) {
				$split = self::check_split_account( $user, $workos_user, $source );
				if ( is_wp_error( $split ) ) {
					return $split;
				}

				self::update_wp_user_from_workos( $user->ID, $workos_user );
				return $user;
			}
		}

		// 2. Try email match (auto-link).
		$existing = get_user_by( 'email', $email );
		if ( $existing ) {
			if ( ! self::link_user( $existing->ID, $workos_user, $source ) ) {
				return new \WP_Error(
					'workos_link_conflict',
					__( 'This account is already connected to a different sign-in. Contact support to connect it.', 'integration-workos' ),
					[ 'status' => 409 ]
				);
			}

			return $existing;
		}

		// 3. Create new WP user, unless the WorkOS user sits on a placeholder
		// address: an account parked there during a cleanup must not come
		// back as a fresh WP user.
		if ( ! workos_is_deliverable_email( (string) $email ) ) {
			workos_log( sprintf( 'Refused to create a WP user for WorkOS user %s: undeliverable email %s (source: %s).', $workos_id, $email, $source ? $source : 'unknown' ), 'warning' );

			return new \WP_Error(
				'workos_undeliverable_email',
				__( 'This sign-in uses an email address that can\'t receive mail, so no account was created. Contact support.', 'integration-workos' ),
				[ 'status' => 403 ]
			);
		}

		$username = self::generate_username( $workos_user );
		$user_id  = wp_insert_user(
			[
				'user_login'   => $username,
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 64, true, true ),
				'first_name'   => $workos_user['first_name'] ?? '',
				'last_name'    => $workos_user['last_name'] ?? '',
				'display_name' => self::build_display_name( $workos_user ),
				'role'         => get_option( 'default_role', 'subscriber' ),
			]
		);

		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		self::link_user( $user_id, $workos_user, $source );

		update_user_meta( $user_id, '_workos_first_login', '1' );

		/**
		 * Fires when a brand-new WP user is created via WorkOS authentication.
		 *
		 * Does NOT fire for email-match auto-links.
		 *
		 * @since 1.0.0
		 *
		 * @param int   $user_id     WP user ID.
		 * @param array $workos_user WorkOS user data.
		 */
		do_action( 'workos_user_created', $user_id, $workos_user );

		return get_user_by( 'id', $user_id );
	}

	/**
	 * Refuse a sign-in whose WorkOS email now belongs to a different, unlinked WP user.
	 *
	 * This happens when an account is re-owned on the WordPress side: the
	 * customer's email moves to another WP user, but the WorkOS link stays on
	 * the old one. Signing in would land the customer in the old account,
	 * and the email update would fail because the address is taken. The
	 * sign-in is refused until an administrator moves the link
	 * (`wp workos user move <from> <to>`).
	 *
	 * @param \WP_User $linked      WP user linked to the WorkOS user.
	 * @param array    $workos_user WorkOS user data.
	 * @param string   $source      What is signing in or syncing, for logs.
	 *
	 * @return true|\WP_Error True when the sign-in can go on.
	 */
	private static function check_split_account( \WP_User $linked, array $workos_user, string $source ) {
		$email = (string) ( $workos_user['email'] ?? '' );
		if ( '' === $email || 0 === strcasecmp( (string) $linked->user_email, $email ) ) {
			return true;
		}

		$holder = get_user_by( 'email', $email );
		if ( ! $holder || (int) $holder->ID === (int) $linked->ID ) {
			return true;
		}

		// A holder linked to another WorkOS user is someone else's account with a
		// stale email, not a re-owned one: the linked account stays the right one.
		$workos_id = (string) ( $workos_user['id'] ?? '' );
		if ( '' !== (string) get_user_meta( $holder->ID, '_workos_user_id', true ) ) {
			return true;
		}
		$source = $source ? $source : 'unknown';

		/**
		 * Filters whether a split account refuses the sign-in.
		 *
		 * A split account is a WorkOS user linked to one WP user while its
		 * email belongs to another WP user with no WorkOS link. Return false to sign in to the linked WP
		 * user anyway (the behavior before 1.0.12).
		 *
		 * @since 1.0.12
		 *
		 * @param bool   $refuse      Default true.
		 * @param int    $linked_id   WP user linked to the WorkOS user.
		 * @param int    $holder_id   WP user that has the WorkOS user's email.
		 * @param array  $workos_user WorkOS user data.
		 * @param string $source      What is signing in or syncing.
		 */
		$refuse = (bool) apply_filters( 'workos_refuse_split_account', true, (int) $linked->ID, (int) $holder->ID, $workos_user, $source );

		workos_log(
			sprintf(
				'%s WorkOS user %s: linked to WP user #%d, but its email belongs to WP user #%d (source: %s). Run `wp workos user move %d %d` if #%d is the right account.',
				$refuse ? 'Refused sign-in for' : 'Split account for',
				$workos_id,
				$linked->ID,
				$holder->ID,
				$source,
				$linked->ID,
				$holder->ID,
				$holder->ID
			),
			'warning'
		);

		EventLogger::log(
			'account_split',
			[
				'user_id'        => (int) $linked->ID,
				'workos_user_id' => $workos_id,
				'metadata'       => [
					'email_holder_user_id' => (int) $holder->ID,
					'source'               => $source,
					'refused'              => $refuse,
				],
			]
		);

		/**
		 * Fires when a WorkOS user is linked to one WP user while its email belongs to another.
		 *
		 * @since 1.0.12
		 *
		 * @param int    $linked_id   WP user linked to the WorkOS user.
		 * @param int    $holder_id   WP user that has the WorkOS user's email.
		 * @param array  $workos_user WorkOS user data.
		 * @param string $source      What is signing in or syncing.
		 * @param bool   $refused     Whether the sign-in was refused.
		 */
		do_action( 'workos_account_split_detected', (int) $linked->ID, (int) $holder->ID, $workos_user, $source, $refuse );

		if ( ! $refuse ) {
			return true;
		}

		return new \WP_Error(
			'workos_account_split',
			__( 'This sign-in is connected to a different account on this site. Contact support to connect it.', 'integration-workos' ),
			[ 'status' => 409 ]
		);
	}

	/**
	 * End every session a WP user has: its WordPress login sessions and the
	 * WorkOS session behind them, plus the stored WorkOS tokens.
	 *
	 * Used when the account's WorkOS link changes, so a browser that signed
	 * in under the old link can't keep using the account.
	 *
	 * @param int    $wp_user_id WP user ID.
	 * @param string $reason     Why, for logs (e.g. 'unlink', 'relink').
	 */
	public static function end_sessions( int $wp_user_id, string $reason = '' ): void {
		$session_ids = array_filter(
			array_unique(
				[
					(string) get_user_meta( $wp_user_id, '_workos_session_id', true ),
					\WorkOS\Auth\Login::extract_session_id( (string) get_user_meta( $wp_user_id, '_workos_access_token', true ) ),
				]
			)
		);

		if ( $session_ids && workos()->is_enabled() ) {
			foreach ( $session_ids as $session_id ) {
				$result = workos()->api()->revoke_session( $session_id );
				if ( is_wp_error( $result ) ) {
					workos_log( sprintf( 'Could not revoke WorkOS session %s of WP user #%d: %s', $session_id, $wp_user_id, $result->get_error_message() ), 'warning' );
				}
			}
		}

		delete_user_meta( $wp_user_id, '_workos_access_token' );
		delete_user_meta( $wp_user_id, '_workos_refresh_token' );
		delete_user_meta( $wp_user_id, '_workos_session_id' );

		WP_Session_Tokens::get_instance( $wp_user_id )->destroy_all();

		workos_log( sprintf( 'Ended the sessions of WP user #%d (reason: %s).', $wp_user_id, $reason ? $reason : 'unknown' ), 'info' );
	}

	/**
	 * Link a WP user to a WorkOS user.
	 *
	 * Every path that links goes through here. When the WP user is already
	 * linked to a different WorkOS user and Re-link Protection is on, the link
	 * is refused: nothing changes, the attempt is logged and recorded on the
	 * user, and `workos_user_link_refused` fires. `$force` is for explicit
	 * reassignment by an administrator (`wp workos user link --force`).
	 *
	 * One WorkOS user maps to one WP user: with `$force` or Re-link Protection on,
	 * a WorkOS ID that is already linked to a different WP user is never linked
	 * again, and this returns false. With both off, that check is the caller's
	 * (the sign-in paths look the ID up first, in `find_or_create_wp_user()`).
	 *
	 * Those checks and the write run under a short lock on the WorkOS ID
	 * ({@see LinkLock}), so two requests linking the same WorkOS user at once (a
	 * sign-in and the `user.created` webhook) can't both pass them: the second
	 * sees the first's link. If the lock can't be taken in time, nothing is
	 * written and this returns false.
	 *
	 * @param int    $wp_user_id  WP user ID.
	 * @param array  $workos_user WorkOS user data.
	 * @param string $source      What is linking, for logs (e.g. 'login', 'webhook', 'cli_link').
	 * @param bool   $force       Replace an existing link to a different WorkOS user.
	 *
	 * @return bool True when the user is linked to `$workos_user`, false when refused.
	 */
	public static function link_user( int $wp_user_id, array $workos_user, string $source = '', bool $force = false ): bool {
		$new_id = (string) ( $workos_user['id'] ?? '' );
		if ( '' === $new_id ) {
			return false;
		}

		/**
		 * Filters whether Re-link Protection applies to a WP user.
		 *
		 * The MFA module turns it on for users who have or need MFA, so a
		 * different WorkOS identity with the same email can't take over the
		 * account and skip its second factor.
		 *
		 * @since 1.1.0
		 *
		 * @param bool $protected  Default: the Re-link Protection setting.
		 * @param int  $wp_user_id WP user ID.
		 */
		$protected = (bool) apply_filters( 'workos_relink_protected', Config::is_relink_protection_enabled(), $wp_user_id );

		// Only the checks below need the lock. With both off there are none
		// (the caller owns them), and nothing changes.
		$locked = $force || $protected;

		if ( $locked ) {
			$lock = LinkLock::acquire( $new_id );
			if ( is_wp_error( $lock ) ) {
				workos_log( sprintf( 'Did not link WP user #%d to WorkOS user %s: %s (source: %s).', $wp_user_id, $new_id, $lock->get_error_message(), $source ? $source : 'unknown' ), 'error' );
				return false;
			}

			// Another request may have linked this user while this one waited.
			wp_cache_delete( $wp_user_id, 'user_meta' );
		}

		$previous_id = '';
		$is_relink   = false;
		$refused     = false;
		$holder      = null;

		try {
			$previous_id = (string) get_user_meta( $wp_user_id, '_workos_user_id', true );
			$is_relink   = '' !== $previous_id && $previous_id !== $new_id;

			$refused = $is_relink && ! $force && $protected;

			if ( ! $refused && $locked ) {
				$holder = self::get_wp_user_id_by_workos_id( $new_id );
				if ( $holder === $wp_user_id ) {
					$holder = null;
				}
			}

			if ( ! $refused && ! $holder ) {
				update_user_meta( $wp_user_id, '_workos_user_id', $new_id );
				update_user_meta( $wp_user_id, '_workos_last_synced_at', current_time( 'mysql', true ) );
				update_user_meta( $wp_user_id, '_workos_profile_hash', self::hash_profile( $workos_user ) );

				if ( ! empty( $workos_user['organization_id'] ) ) {
					update_user_meta( $wp_user_id, '_workos_org_id', $workos_user['organization_id'] );
				}
			}
		} finally {
			if ( $locked ) {
				LinkLock::release( $new_id );
			}
		}

		if ( $refused ) {
			self::refuse_link( $wp_user_id, $previous_id, $workos_user, $source );
			return false;
		}

		if ( $holder ) {
			workos_log( sprintf( 'Refused to link WP user #%d to WorkOS user %s: already linked to WP user #%d (source: %s).', $wp_user_id, $new_id, $holder, $source ? $source : 'unknown' ), 'warning' );
			return false;
		}

		if ( $previous_id !== $new_id ) {
			delete_user_meta( $wp_user_id, self::META_LINK_REFUSED );
			delete_user_meta( $wp_user_id, self::META_PENDING_MATCH );

			if ( $is_relink ) {
				workos_log( sprintf( 'Re-linked WP user #%d from WorkOS user %s to %s (source: %s).', $wp_user_id, $previous_id, $new_id, $source ? $source : 'unknown' ), 'warning' );

				// Sessions opened through the previous WorkOS user must not outlive its link.
				self::end_sessions( $wp_user_id, 'relink' );
			}

			/**
			 * Fires when a WP user is linked to a WorkOS user it wasn't linked to before.
			 *
			 * Covers first links and re-links; doesn't fire when the same link is
			 * written again. Use it to resume work that waited for an identity.
			 *
			 * @since 1.0.10
			 *
			 * @param int    $wp_user_id  WP user ID.
			 * @param string $workos_id   WorkOS user ID now linked.
			 * @param string $previous_id WorkOS user ID linked before, or '' for a first link.
			 * @param string $source      What linked (e.g. 'login', 'webhook', 'cli_link').
			 */
			do_action( 'workos_user_linked', $wp_user_id, $new_id, $previous_id, $source );
		}

		return true;
	}

	/**
	 * Record a refused re-link.
	 *
	 * @param int    $wp_user_id  WP user ID.
	 * @param string $current_id  WorkOS user ID the WP user keeps.
	 * @param array  $workos_user WorkOS user data that tried to claim it.
	 * @param string $source      What tried to link.
	 */
	private static function refuse_link( int $wp_user_id, string $current_id, array $workos_user, string $source ): void {
		$attempted_id    = (string) ( $workos_user['id'] ?? '' );
		$attempted_email = (string) ( $workos_user['email'] ?? '' );
		$source          = $source ? $source : 'unknown';

		update_user_meta(
			$wp_user_id,
			self::META_LINK_REFUSED,
			[
				'workos_user_id' => $attempted_id,
				'email'          => $attempted_email,
				'source'         => $source,
				'time'           => time(),
			]
		);

		workos_log( sprintf( 'Refused to re-link WP user #%d from WorkOS user %s to %s (source: %s).', $wp_user_id, $current_id, $attempted_id, $source ), 'warning' );

		EventLogger::log(
			'link_refused',
			[
				'user_id'        => $wp_user_id,
				'workos_user_id' => $current_id,
				'metadata'       => [
					'attempted_workos_user_id' => $attempted_id,
					'attempted_email'          => $attempted_email,
					'source'                   => $source,
				],
			]
		);

		/**
		 * Fires when Re-link Protection refuses to move a WP user to a different WorkOS user.
		 *
		 * @since 1.0.10
		 *
		 * @param int    $wp_user_id  WP user ID.
		 * @param string $current_id  WorkOS user ID the WP user stays linked to.
		 * @param array  $workos_user WorkOS user data that tried to claim it.
		 * @param string $source      What tried to link (e.g. 'login', 'webhook').
		 */
		do_action( 'workos_user_link_refused', $wp_user_id, $current_id, $workos_user, $source );
	}

	/**
	 * Unlink a WP user from WorkOS.
	 *
	 * @param int $wp_user_id WP user ID.
	 */
	public static function unlink_user( int $wp_user_id ): void {
		// A browser signed in through the WorkOS user must not keep the account.
		self::end_sessions( $wp_user_id, 'unlink' );

		delete_user_meta( $wp_user_id, '_workos_user_id' );
		delete_user_meta( $wp_user_id, '_workos_org_id' );
		delete_user_meta( $wp_user_id, '_workos_last_synced_at' );
		delete_user_meta( $wp_user_id, '_workos_profile_hash' );
		delete_user_meta( $wp_user_id, '_workos_access_token' );
		delete_user_meta( $wp_user_id, '_workos_refresh_token' );
		delete_user_meta( $wp_user_id, '_workos_deactivated' );
		delete_user_meta( $wp_user_id, self::META_LINK_REFUSED );
		delete_user_meta( $wp_user_id, self::META_SYNC_ERROR );
		delete_user_meta( $wp_user_id, self::META_METADATA_HASH );
	}

	/**
	 * Push a WP profile update to WorkOS.
	 *
	 * Sends the email when it changed, plus any name change recorded while
	 * wp_insert_user() wrote the user meta, in one `update_user` call.
	 *
	 * @param int      $user_id  WP user ID.
	 * @param \WP_User $old_data Old user data.
	 * @param array    $userdata New user data.
	 */
	public function push_profile_to_workos( int $user_id, \WP_User $old_data, array $userdata ): void {
		// Always take the queued names, so a skipped push doesn't leave them for later.
		$update = self::take_name_changes( $user_id );

		if ( isset( $userdata['user_email'] ) && $userdata['user_email'] !== $old_data->user_email ) {
			$update['email'] = $userdata['user_email'];
		}

		self::send_profile_update( $user_id, $update );
	}

	/**
	 * Record a first or last name change on a linked user.
	 *
	 * Hooked to `added_user_meta` and `updated_user_meta`, which only fire
	 * when the value actually changed.
	 *
	 * @param int    $meta_id  Meta row ID.
	 * @param int    $user_id  WP user ID.
	 * @param string $meta_key Meta key.
	 */
	public function queue_name_change( $meta_id, $user_id, $meta_key ): void {
		if ( self::$syncing || ! in_array( $meta_key, self::NAME_META_KEYS, true ) ) {
			return;
		}

		$user_id = (int) $user_id;
		if ( ! get_user_meta( $user_id, '_workos_user_id', true ) ) {
			return;
		}

		self::$pending_names[ $user_id ][ $meta_key ] = true;
	}

	/**
	 * Push name changes that no `profile_update` picked up, i.e. names
	 * written straight to user meta with update_user_meta().
	 *
	 * Hooked to `shutdown`, so several meta writes in one request go out
	 * as one `update_user` call.
	 */
	public function flush_name_changes(): void {
		foreach ( array_keys( self::$pending_names ) as $user_id ) {
			self::send_profile_update( $user_id, self::take_name_changes( $user_id ) );
		}
	}

	/**
	 * Take the queued name changes for a user, with their current values.
	 *
	 * @param int $user_id WP user ID.
	 *
	 * @return array<string, string> WorkOS field => value.
	 */
	private static function take_name_changes( int $user_id ): array {
		$keys = self::$pending_names[ $user_id ] ?? [];
		unset( self::$pending_names[ $user_id ] );

		$update = [];
		foreach ( array_keys( $keys ) as $key ) {
			$update[ $key ] = (string) get_user_meta( $user_id, $key, true );
		}

		return $update;
	}

	/**
	 * Send changed profile fields for a linked user to WorkOS.
	 *
	 * @param int   $user_id WP user ID.
	 * @param array $update  WorkOS fields to update (`first_name`, `last_name`, `email`).
	 */
	private static function send_profile_update( int $user_id, array $update ): void {
		if ( empty( $update ) || self::$syncing ) {
			return;
		}

		$workos_id = (string) get_user_meta( $user_id, '_workos_user_id', true );
		if ( ! $workos_id ) {
			return;
		}

		// Race guard for the WP-side email-change flow. The confirm handler
		// pushes to WorkOS itself and then mirrors with wp_update_user(),
		// which fires `profile_update` and lands us here. Without this guard
		// we'd issue a second, redundant update_user() to WorkOS on the
		// latency-sensitive confirm path. Same transient the webhook handler
		// checks; see ChangeEmail\RestApi::confirm().
		if ( get_transient( ChangeEmailRestApi::TRANSIENT_PREFIX . $user_id ) ) {
			return;
		}

		// Never move the WorkOS login email to a placeholder address; the
		// other fields still go.
		if ( isset( $update['email'] ) && ! workos_is_deliverable_email( (string) $update['email'] ) ) {
			workos_log( sprintf( 'Not pushing undeliverable email %s for WP user #%d to WorkOS user %s.', $update['email'], $user_id, $workos_id ), 'warning' );
			unset( $update['email'] );

			if ( empty( $update ) ) {
				return;
			}
		}

		/**
		 * Filters the fields about to be pushed to WorkOS for a profile change.
		 *
		 * Return false or an empty array to skip the push.
		 *
		 * @since 1.1.0
		 *
		 * @param array  $update    WorkOS fields to update (`first_name`, `last_name`, `email`).
		 * @param int    $user_id   WP user ID.
		 * @param string $workos_id WorkOS user ID.
		 */
		$update = apply_filters( 'workos_pre_push_profile', $update, $user_id, $workos_id );

		if ( empty( $update ) || ! is_array( $update ) ) {
			return;
		}

		$result = workos()->api()->update_user( $workos_id, $update );

		if ( is_wp_error( $result ) ) {
			self::record_push_error( $user_id, $workos_id, $update, $result );
			return;
		}

		delete_user_meta( $user_id, self::META_SYNC_ERROR );
		update_user_meta( $user_id, '_workos_last_synced_at', current_time( 'mysql', true ) );
	}

	/**
	 * Record a failed profile push.
	 *
	 * Leaves `_workos_last_synced_at` alone, so the user stays marked as out
	 * of sync until a push succeeds.
	 *
	 * @param int       $user_id   WP user ID.
	 * @param string    $workos_id WorkOS user ID.
	 * @param array     $update    Fields that were sent.
	 * @param \WP_Error $error     Error from the API client.
	 */
	private static function record_push_error( int $user_id, string $workos_id, array $update, \WP_Error $error ): void {
		// WorkOS puts its own code (e.g. `email_not_available`) in the body;
		// transport errors only have the WP_Error code.
		$data = $error->get_error_data();
		$code = is_array( $data ) && ! empty( $data['body']['code'] ) ? (string) $data['body']['code'] : (string) $error->get_error_code();

		update_user_meta(
			$user_id,
			self::META_SYNC_ERROR,
			[
				'code'    => $code,
				'message' => $error->get_error_message(),
				'fields'  => array_keys( $update ),
				'time'    => time(),
			]
		);

		workos_log( sprintf( 'Failed to push profile of WP user #%d to WorkOS user %s (%s): %s', $user_id, $workos_id, $code, $error->get_error_message() ), 'error' );

		EventLogger::log(
			'profile_push_failed',
			[
				'user_id'        => $user_id,
				'workos_user_id' => $workos_id,
				'metadata'       => [
					'code'    => $code,
					'message' => $error->get_error_message(),
					'fields'  => array_keys( $update ),
				],
			]
		);

		/**
		 * Fires when a profile push to WorkOS fails.
		 *
		 * WordPress keeps its change; WorkOS keeps the old value. The error is
		 * stored in `_workos_sync_error` until the next successful push.
		 *
		 * @since 1.1.0
		 *
		 * @param int       $user_id   WP user ID.
		 * @param string    $workos_id WorkOS user ID.
		 * @param array     $update    Fields that were sent (`first_name`, `last_name`, `email`).
		 * @param \WP_Error $error     Error from the API client.
		 */
		do_action( 'workos_profile_push_failed', $user_id, $workos_id, $update, $error );
	}

	/**
	 * Push a newly created WP user to WorkOS.
	 *
	 * @param int   $user_id  WP user ID.
	 * @param array $userdata Data passed to wp_insert_user().
	 */
	public function push_user_to_workos( int $user_id, array $userdata ): void {
		if ( self::$syncing ) {
			return;
		}

		if ( ! workos()->is_enabled() ) {
			return;
		}

		$email = $userdata['user_email'] ?? '';
		if ( empty( $email ) ) {
			return;
		}

		$payload = [
			'email'          => $email,
			'email_verified' => self::push_email_verified( $user_id, $userdata ),
		];

		if ( ! empty( $userdata['first_name'] ) ) {
			$payload['first_name'] = $userdata['first_name'];
		}
		if ( ! empty( $userdata['last_name'] ) ) {
			$payload['last_name'] = $userdata['last_name'];
		}

		$result = workos()->api()->create_user( $payload );

		if ( is_wp_error( $result ) ) {
			workos_log( 'Failed to create user in WorkOS: ' . $result->get_error_message(), 'error' );
			self::handle_push_failure( $user_id, $email, $result, 'user_register' );
			return;
		}

		if ( ! empty( $result['id'] ) ) {
			self::link_user( $user_id, $result, 'user_register' );
			self::ensure_workos_org_membership( $result['id'] );
			self::update_platform_metadata( $result['id'], $user_id );
		}
	}

	/**
	 * Sync an existing WordPress user to WorkOS.
	 *
	 * Creates the user in WorkOS and links the accounts.
	 * Intended for manual sync of users that were created before the plugin was active.
	 *
	 * @param int $user_id WordPress user ID.
	 *
	 * @return array|\WP_Error WorkOS user data on success, WP_Error on failure.
	 */
	public static function sync_existing_user( int $user_id ) {
		if ( self::$syncing ) {
			return new \WP_Error( 'workos_sync_in_progress', __( 'A sync operation is already in progress.', 'integration-workos' ) );
		}

		if ( ! workos()->is_enabled() ) {
			return new \WP_Error( 'workos_not_configured', __( 'WorkOS is not configured.', 'integration-workos' ) );
		}

		$workos_id = get_user_meta( $user_id, '_workos_user_id', true );
		if ( $workos_id ) {
			return new \WP_Error( 'workos_already_linked', __( 'User is already linked to WorkOS.', 'integration-workos' ) );
		}

		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return new \WP_Error( 'workos_user_not_found', __( 'WordPress user not found.', 'integration-workos' ) );
		}

		$userdata = [
			'user_email' => $user->user_email,
			'first_name' => $user->first_name,
			'last_name'  => $user->last_name,
		];

		$payload = [
			'email'          => $user->user_email,
			'email_verified' => self::push_email_verified( $user_id, $userdata ),
		];

		if ( ! empty( $user->first_name ) ) {
			$payload['first_name'] = $user->first_name;
		}
		if ( ! empty( $user->last_name ) ) {
			$payload['last_name'] = $user->last_name;
		}

		self::$syncing = true;
		$result        = workos()->api()->create_user( $payload );
		self::$syncing = false;

		if ( is_wp_error( $result ) ) {
			workos_log( 'Failed to sync existing user #' . $user_id . ' to WorkOS: ' . $result->get_error_message(), 'error' );
			self::handle_push_failure( $user_id, $user->user_email, $result, 'manual_sync' );
			return $result;
		}

		if ( ! empty( $result['id'] ) ) {
			self::link_user( $user_id, $result, 'manual_sync' );
			self::ensure_workos_org_membership( $result['id'] );
			self::update_platform_metadata( $result['id'], $user_id );
		}

		return $result;
	}

	/**
	 * Whether to send a pushed WP user's email to WorkOS as verified.
	 *
	 * @param int   $user_id  WP user ID.
	 * @param array $userdata User data (`user_email`, `first_name`, `last_name`, …).
	 *
	 * @return bool
	 */
	private static function push_email_verified( int $user_id, array $userdata ): bool {
		/**
		 * Filters `email_verified` on a WP user created in WorkOS.
		 *
		 * WordPress doesn't verify addresses, so sites that create users from
		 * unverified input (guest checkout, imports) can return false and let
		 * WorkOS verify the address on first sign-in.
		 *
		 * @since 1.1.0
		 *
		 * @param bool  $verified Defaults to true.
		 * @param int   $user_id  WP user ID.
		 * @param array $userdata Data passed to wp_insert_user() for new users; email
		 *                        and names for `sync_existing_user()`.
		 */
		return (bool) apply_filters( 'workos_push_user_email_verified', true, $user_id, $userdata );
	}

	/**
	 * Handle a failed create in WorkOS for a WP user.
	 *
	 * When the email already belongs to a WorkOS user, records that user as a
	 * pending match on the WP user. It is not linked: the person still has to
	 * sign in to prove the address is theirs, and that sign-in links them.
	 *
	 * @param int       $user_id WP user ID.
	 * @param string    $email   Email sent to WorkOS.
	 * @param \WP_Error $error   Error from WorkOS.
	 * @param string    $source  What pushed (`user_register` or `manual_sync`).
	 */
	private static function handle_push_failure( int $user_id, string $email, \WP_Error $error, string $source ): void {
		$existing_id = null;

		if ( self::is_email_not_available( $error ) ) {
			$existing = workos()->api()->list_users( [ 'email' => $email ] );
			if ( ! is_wp_error( $existing ) && ! empty( $existing['data'][0]['id'] ) ) {
				$existing_id = (string) $existing['data'][0]['id'];
			}
		}

		if ( null !== $existing_id ) {
			$holder = self::get_wp_user_id_by_workos_id( $existing_id );

			if ( $holder && $holder !== $user_id ) {
				workos_log( sprintf( 'Email of WP user #%d belongs to WorkOS user %s, which is linked to WP user #%d; no pending match stored (source: %s).', $user_id, $existing_id, $holder, $source ), 'warning' );
			} else {
				update_user_meta(
					$user_id,
					self::META_PENDING_MATCH,
					[
						'workos_user_id' => $existing_id,
						'source'         => $source,
						'time'           => time(),
					]
				);

				workos_log( sprintf( 'Email of WP user #%d belongs to WorkOS user %s; stored as a pending match until they sign in (source: %s).', $user_id, $existing_id, $source ), 'warning' );
			}
		}

		/**
		 * Fires when a WP user couldn't be created in WorkOS.
		 *
		 * `$existing_id` is set when the email already belongs to a WorkOS user:
		 * the site can ask the person to sign in with that account, which links
		 * it (`workos_user_linked` fires then).
		 *
		 * @since 1.1.0
		 *
		 * @param int         $user_id     WP user ID.
		 * @param \WP_Error   $error       Error from WorkOS.
		 * @param string|null $existing_id WorkOS user ID that has the email, or null.
		 */
		do_action( 'workos_user_push_failed', $user_id, $error, $existing_id );
	}

	/**
	 * Whether a WorkOS error says the email belongs to another user.
	 *
	 * WorkOS sends it as a `user_creation_error` with `email_not_available` in
	 * `errors`; the top-level code is checked too.
	 *
	 * @param \WP_Error $error Error from the WorkOS API client.
	 *
	 * @return bool
	 */
	private static function is_email_not_available( \WP_Error $error ): bool {
		$data = $error->get_error_data();
		$body = is_array( $data ) && isset( $data['body'] ) && is_array( $data['body'] ) ? $data['body'] : [];

		if ( 'email_not_available' === ( $body['code'] ?? '' ) ) {
			return true;
		}

		foreach ( (array) ( $body['errors'] ?? [] ) as $detail ) {
			if ( is_array( $detail ) && 'email_not_available' === ( $detail['code'] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Re-sync a linked WordPress user from WorkOS.
	 *
	 * Fetches the current membership and mapped role when an organization is
	 * configured, then refreshes the linked user's profile from WorkOS.
	 * Intended for manual re-sync when profile data drifts or webhooks are missed.
	 *
	 * @param int $user_id WordPress user ID.
	 *
	 * @return array|\WP_Error WorkOS user data on success, WP_Error on failure.
	 */
	public function resync_from_workos( int $user_id ) {
		if ( self::$syncing ) {
			return new \WP_Error( 'workos_sync_in_progress', __( 'A sync operation is already in progress.', 'integration-workos' ) );
		}

		if ( ! workos()->is_enabled() ) {
			return new \WP_Error( 'workos_not_configured', __( 'WorkOS is not configured.', 'integration-workos' ) );
		}

		$workos_id = get_user_meta( $user_id, '_workos_user_id', true );
		if ( ! $workos_id ) {
			return new \WP_Error( 'workos_not_linked', __( 'User is not linked to WorkOS.', 'integration-workos' ) );
		}

		$result = $this->client->get_user( $workos_id );

		if ( is_wp_error( $result ) ) {
			workos_log( 'Failed to re-sync user #' . $user_id . ' from WorkOS: ' . $result->get_error_message(), 'error' );
			return $result;
		}

		if ( ! $this->has_current_identity( $user_id, $workos_id ) ) {
			return new \WP_Error( 'workos_identity_changed', __( 'The linked WorkOS identity changed during the request. Retry the refresh.', 'integration-workos' ) );
		}

		if ( '' !== Config::get_organization_id() ) {
			$membership = $this->membership_sync->refresh( $user_id );

			if ( is_wp_error( $membership ) ) {
				return $membership;
			}
		}

		if ( ! $this->has_current_identity( $user_id, $workos_id ) ) {
			return new \WP_Error( 'workos_identity_changed', __( 'The linked WorkOS identity changed during the request. Retry the refresh.', 'integration-workos' ) );
		}

		if ( ! self::update_wp_user_from_workos( $user_id, $result ) ) {
			return new \WP_Error( 'workos_profile_update_failed', __( 'WordPress refused the profile from WorkOS. Its email may belong to another user; check the activity log.', 'integration-workos' ) );
		}
		delete_transient( 'workos_profile_user_' . md5( $workos_id ) );

		return $result;
	}

	/**
	 * Recheck the link after remote requests without trusting pre-request metadata.
	 *
	 * @phpstan-impure
	 *
	 * @param int    $user_id   WordPress user ID.
	 * @param string $workos_id Identity whose profile was fetched.
	 *
	 * @return bool
	 */
	private function has_current_identity( int $user_id, string $workos_id ): bool {
		wp_cache_delete( $user_id, 'user_meta' );

		return get_user_meta( $user_id, '_workos_user_id', true ) === $workos_id;
	}

	/**
	 * Handle user.updated webhook: sync WorkOS -> WP.
	 *
	 * @param array $event Webhook event.
	 */
	public function handle_user_updated( array $event ): void {
		$workos_user = $event['data'] ?? [];
		$workos_id   = $workos_user['id'] ?? '';

		if ( empty( $workos_id ) ) {
			return;
		}

		$wp_user_id = self::get_wp_user_id_by_workos_id( $workos_id );
		if ( ! $wp_user_id ) {
			return;
		}

		// Race guard for the WP-side email-change flow: while our confirm
		// handler is mid-commit it writes to WorkOS first and then mirrors
		// the change into WP. The webhook fan-back from that WorkOS write
		// would otherwise race the local wp_update_user() and could
		// re-trigger the very mutation that already happened. The transient
		// is set in ChangeEmail\RestApi::confirm() and cleared once the
		// local write succeeds (or on rollback).
		if ( get_transient( ChangeEmailRestApi::TRANSIENT_PREFIX . $wp_user_id ) ) {
			return;
		}

		// A retried or late event older than what's already applied would roll the
		// profile back.
		$last_applied = get_user_meta( $wp_user_id, self::META_UPDATED_AT, true );
		if ( EventGuard::is_stale( $workos_user['updated_at'] ?? '', $last_applied ) ) {
			return;
		}

		// Check if profile actually changed.
		$current_hash = get_user_meta( $wp_user_id, '_workos_profile_hash', true );
		$new_hash     = self::hash_profile( $workos_user );

		if ( $current_hash === $new_hash ) {
			self::record_updated_at( $wp_user_id, $workos_user );
			return;
		}

		self::update_wp_user_from_workos( $wp_user_id, $workos_user );
	}

	/**
	 * Remember the newest WorkOS `updated_at` applied to this account.
	 *
	 * @param int   $wp_user_id  WP user ID.
	 * @param array $workos_user WorkOS user payload.
	 */
	private static function record_updated_at( int $wp_user_id, array $workos_user ): void {
		$current = (string) get_user_meta( $wp_user_id, self::META_UPDATED_AT, true );
		$latest  = EventGuard::latest( $workos_user['updated_at'] ?? '', $current );
		if ( '' !== $latest && $latest !== $current ) {
			update_user_meta( $wp_user_id, self::META_UPDATED_AT, $latest );
		}
	}

	/**
	 * Handle user.created webhook: provision WP user.
	 *
	 * @param array $event Webhook event.
	 */
	public function handle_user_created( array $event ): void {
		self::$syncing = true;

		$workos_user = $event['data'] ?? [];
		$wp_user     = self::find_or_create_wp_user( $workos_user, 'webhook' );

		if ( ! is_wp_error( $wp_user ) && $wp_user instanceof \WP_User ) {
			OrganizationManager::ensure_user_org_membership( $wp_user->ID, [] );
			self::update_platform_metadata( $workos_user['id'] ?? '', $wp_user->ID );
		}

		self::$syncing = false;
	}

	/**
	 * Handle user.deleted webhook: deprovision WP user.
	 *
	 * @param array $event Webhook event.
	 */
	public function handle_user_deleted( array $event ): void {
		$workos_user = $event['data'] ?? [];
		$workos_id   = $workos_user['id'] ?? '';

		if ( empty( $workos_id ) ) {
			return;
		}

		$wp_user_id = self::get_wp_user_id_by_workos_id( $workos_id );
		if ( ! $wp_user_id ) {
			return;
		}

		self::deprovision_user( $wp_user_id );
	}

	// -------------------------------------------------------------------------
	// WorkOS org membership + platform metadata
	// -------------------------------------------------------------------------

	/**
	 * Ensure a WorkOS user has an organization membership for the configured org.
	 *
	 * Creates the membership via API if none exists. Logs errors silently.
	 *
	 * @param string $workos_user_id WorkOS user ID.
	 */
	public static function ensure_workos_org_membership( string $workos_user_id ): void {
		if ( empty( $workos_user_id ) ) {
			return;
		}

		$org_id = Config::get_organization_id();
		if ( empty( $org_id ) ) {
			return;
		}

		$wp_user_id = self::get_wp_user_id_by_workos_id( $workos_user_id );

		// Check if the user already has a membership in this org.
		$memberships = workos()->api()->list_organization_memberships(
			[
				'user_id'         => $workos_user_id,
				'organization_id' => $org_id,
			]
		);

		if ( ! is_wp_error( $memberships ) && ! empty( $memberships['data'] ) ) {
			// Store the existing membership ID locally.
			$membership_id = $memberships['data'][0]['id'] ?? '';
			if ( $wp_user_id && ! empty( $membership_id ) ) {
				OrganizationManager::store_membership_id( $wp_user_id, $org_id, $membership_id );
			}
			return;
		}

		$result = workos()->api()->create_organization_membership( $workos_user_id, $org_id );

		if ( is_wp_error( $result ) ) {
			workos_log( 'Failed to create org membership for WorkOS user ' . $workos_user_id . ': ' . $result->get_error_message(), 'error' );
			return;
		}

		// Store the newly created membership ID locally.
		$membership_id = $result['id'] ?? '';
		if ( $wp_user_id && ! empty( $membership_id ) ) {
			OrganizationManager::store_membership_id( $wp_user_id, $org_id, $membership_id );
		}
	}

	/**
	 * Write the WP user ID, and any keys the site adds, to WorkOS user metadata.
	 *
	 * Key format: puid:{site_key} — allows multiple WP sites to share one WorkOS tenant.
	 * Fetches existing metadata first to preserve other sites' keys. Keys from the
	 * `workos_user_metadata` filter are merged in; once a site adds keys, an
	 * unchanged set is skipped without an API call (see META_METADATA_HASH).
	 *
	 * @param string $workos_user_id WorkOS user ID.
	 * @param int    $wp_user_id     WordPress user ID.
	 */
	public static function update_platform_metadata( string $workos_user_id, int $wp_user_id ): void {
		if ( empty( $workos_user_id ) || empty( $wp_user_id ) ) {
			return;
		}

		self::write_metadata( $workos_user_id, $wp_user_id, self::build_metadata( $wp_user_id, $workos_user_id ), false );
	}

	/**
	 * Write a linked user's metadata to WorkOS now, without waiting for a
	 * sign-in or profile save. Backs `workos_sync_user_metadata()`.
	 *
	 * Always reads the WorkOS user (the stored hash is ignored), so it also
	 * restores keys that were removed outside WordPress.
	 *
	 * @param int $wp_user_id WordPress user ID.
	 *
	 * @return bool|\WP_Error True when metadata was written, false when WorkOS already had it.
	 */
	public static function sync_user_metadata( int $wp_user_id ) {
		if ( ! workos()->is_enabled() ) {
			return new \WP_Error( 'workos_not_configured', __( 'WorkOS is not configured.', 'integration-workos' ) );
		}

		$workos_id = (string) get_user_meta( $wp_user_id, '_workos_user_id', true );
		if ( '' === $workos_id ) {
			return new \WP_Error( 'workos_not_linked', __( 'User is not linked to WorkOS.', 'integration-workos' ) );
		}

		return self::write_metadata( $workos_id, $wp_user_id, self::build_metadata( $wp_user_id, $workos_id ), true );
	}

	/**
	 * Write the site's own metadata keys when a profile is saved.
	 *
	 * Hooked to `profile_update`. Name and email go out in
	 * `push_profile_to_workos()`; this covers only keys from the
	 * `workos_user_metadata` filter, so a site without any makes no call here.
	 *
	 * @param int $user_id WP user ID.
	 */
	public function sync_metadata_on_profile_update( int $user_id ): void {
		if ( self::$syncing || ! workos()->is_enabled() ) {
			return;
		}

		$workos_id = (string) get_user_meta( $user_id, '_workos_user_id', true );
		if ( '' === $workos_id ) {
			return;
		}

		$metadata = self::build_metadata( $user_id, $workos_id );
		if ( count( $metadata ) < 2 ) {
			return;
		}

		self::write_metadata( $workos_id, $user_id, $metadata, false );
	}

	/**
	 * The plugin's own metadata key for this site.
	 *
	 * @return string
	 */
	private static function platform_metadata_key(): string {
		return 'puid:' . Config::get_site_key();
	}

	/**
	 * Build the metadata this site writes for a user: the `puid:` key plus
	 * whatever `workos_user_metadata` adds, minus entries WorkOS would reject.
	 *
	 * @param int    $wp_user_id     WordPress user ID.
	 * @param string $workos_user_id WorkOS user ID.
	 *
	 * @return array<string, string> The `puid:` key first, then the site's keys.
	 */
	private static function build_metadata( int $wp_user_id, string $workos_user_id ): array {
		$puid_key = self::platform_metadata_key();
		$metadata = [ $puid_key => (string) $wp_user_id ];

		/**
		 * Filters the metadata this site writes to the user's WorkOS record.
		 *
		 * Add your own IDs (a billing customer number, a legacy account ID) so
		 * other apps that sign in through the same WorkOS environment can read
		 * them. Returned keys are merged with the metadata already on the user;
		 * keys you stop returning are left in place, not deleted.
		 *
		 * The plugin's `puid:{site}` key can't be changed or removed, and other
		 * `puid:` keys are reserved. Entries over WorkOS's limits (10 keys per
		 * user, keys up to 40 characters, values up to 600, ASCII only) are
		 * skipped and logged; the rest are still written. Values must be
		 * strings or integers.
		 *
		 * @since 1.1.0
		 *
		 * @param array  $metadata   Keys this site writes, starting with the plugin's `puid:{site}` key.
		 * @param int    $wp_user_id WP user ID.
		 * @param string $workos_id  WorkOS user ID.
		 */
		$filtered = apply_filters( 'workos_user_metadata', $metadata, $wp_user_id, $workos_user_id );

		if ( ! is_array( $filtered ) ) {
			workos_log( sprintf( 'workos_user_metadata returned %s for WP user #%d, not an array; writing only the plugin key.', gettype( $filtered ), $wp_user_id ), 'error' );
			return $metadata;
		}

		foreach ( $filtered as $key => $value ) {
			if ( $key === $puid_key ) {
				continue;
			}

			$error = self::metadata_entry_error( $key, $value );
			if ( null !== $error ) {
				workos_log( sprintf( 'Skipped WorkOS metadata key "%s" for WP user #%d: %s.', $key, $wp_user_id, $error ), 'error' );
				continue;
			}

			$metadata[ $key ] = (string) $value;
		}

		return $metadata;
	}

	/**
	 * Why WorkOS would reject one metadata entry, or null when it's fine.
	 *
	 * @param int|string $key   Metadata key.
	 * @param mixed      $value Metadata value.
	 *
	 * @return string|null
	 */
	private static function metadata_entry_error( $key, $value ): ?string {
		if ( ! is_string( $key ) || '' === $key ) {
			return 'keys must be non-empty, non-numeric strings';
		}
		if ( 0 === strpos( $key, 'puid:' ) ) {
			return 'the puid: prefix is reserved for the plugin';
		}
		if ( strlen( $key ) > self::METADATA_MAX_KEY_LEN ) {
			return sprintf( 'key is longer than %d characters', self::METADATA_MAX_KEY_LEN );
		}
		if ( preg_match( '/[^\x00-\x7F]/', $key ) ) {
			return 'key is not ASCII';
		}
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return sprintf( 'value is %s; it must be a string or integer', gettype( $value ) );
		}

		$value = (string) $value;
		if ( strlen( $value ) > self::METADATA_MAX_VALUE_LEN ) {
			return sprintf( 'value is longer than %d characters', self::METADATA_MAX_VALUE_LEN );
		}
		if ( preg_match( '/[^\x00-\x7F]/', $value ) ) {
			return 'value is not ASCII';
		}

		return null;
	}

	/**
	 * Merge the site's metadata into the WorkOS user's and write it when it changed.
	 *
	 * @param string                $workos_user_id WorkOS user ID.
	 * @param int                   $wp_user_id     WordPress user ID.
	 * @param array<string, string> $metadata       Keys from build_metadata().
	 * @param bool                  $force          Read WorkOS even when the stored hash matches.
	 *
	 * @return bool|\WP_Error True when a write was sent, false when nothing needed writing.
	 */
	private static function write_metadata( string $workos_user_id, int $wp_user_id, array $metadata, bool $force ) {
		// The hash only applies once the site adds keys of its own, so a site
		// without the filter reads the user on every sync exactly as before.
		$use_hash = count( $metadata ) > 1;
		$hash     = hash( 'sha256', $workos_user_id . '|' . (string) wp_json_encode( $metadata ) );

		if ( $use_hash && ! $force && get_user_meta( $wp_user_id, self::META_METADATA_HASH, true ) === $hash ) {
			return false;
		}

		// Fetch existing user to get current metadata.
		$workos_user = workos()->api()->get_user( $workos_user_id );
		if ( is_wp_error( $workos_user ) ) {
			workos_log( 'Failed to fetch WorkOS user ' . $workos_user_id . ' for metadata update: ' . $workos_user->get_error_message(), 'error' );
			return $workos_user;
		}

		$existing = is_array( $workos_user['metadata'] ?? null ) ? $workos_user['metadata'] : [];
		$merged   = $existing;
		$puid_key = self::platform_metadata_key();
		$changed  = false;

		foreach ( $metadata as $key => $value ) {
			if ( array_key_exists( $key, $merged ) ) {
				if ( ! is_scalar( $merged[ $key ] ) || (string) $merged[ $key ] !== $value ) {
					$merged[ $key ] = $value;
					$changed        = true;
				}
				continue;
			}

			// WorkOS's key limit counts every key on the user, including other
			// sites' and apps'. The plugin's own key is never held back.
			if ( $key !== $puid_key && count( $merged ) >= self::METADATA_MAX_KEYS ) {
				workos_log( sprintf( 'Skipped WorkOS metadata key "%s" for WP user #%d: WorkOS user %s already has %d keys.', $key, $wp_user_id, $workos_user_id, self::METADATA_MAX_KEYS ), 'error' );
				continue;
			}

			$merged[ $key ] = $value;
			$changed        = true;
		}

		if ( $changed ) {
			$result = workos()->api()->update_user( $workos_user_id, [ 'metadata' => $merged ] );

			if ( is_wp_error( $result ) ) {
				workos_log( 'Failed to update metadata for WorkOS user ' . $workos_user_id . ': ' . $result->get_error_message(), 'error' );
				return $result;
			}
		}

		if ( $use_hash ) {
			update_user_meta( $wp_user_id, self::META_METADATA_HASH, $hash );
		}

		return $changed;
	}

	/**
	 * Sync organization membership and platform metadata on login.
	 *
	 * Hooked to `workos_user_authenticated`.
	 *
	 * @param int   $wp_user_id  WordPress user ID.
	 * @param array $auth_result Full WorkOS auth response.
	 */
	public function sync_metadata_on_login( int $wp_user_id, array $auth_result ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$workos_user_id = get_user_meta( $wp_user_id, '_workos_user_id', true );
		if ( empty( $workos_user_id ) ) {
			return;
		}

		self::ensure_workos_org_membership( $workos_user_id );
		self::update_platform_metadata( $workos_user_id, $wp_user_id );
	}

	/**
	 * Recompute and store the profile-change hash for a user from their
	 * current WordPress profile data.
	 *
	 * Used by flows that mutate the user outside the webhook path (e.g. the
	 * email-change confirm handler) so the stored `_workos_profile_hash`
	 * doesn't go stale and trigger a spurious reconciliation on the next
	 * `user.updated` webhook.
	 *
	 * @param int $wp_user_id WP user ID.
	 *
	 * @return void
	 */
	public static function refresh_profile_hash( int $wp_user_id ): void {
		$user = get_user_by( 'id', $wp_user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}

		$profile = [
			'email'      => $user->user_email,
			'first_name' => $user->first_name,
			'last_name'  => $user->last_name,
		];

		update_user_meta( $wp_user_id, '_workos_profile_hash', self::hash_profile( $profile ) );
		update_user_meta( $wp_user_id, '_workos_last_synced_at', current_time( 'mysql', true ) );
	}

	/**
	 * Update a WP user from WorkOS data.
	 *
	 * @param int   $wp_user_id  WP user ID.
	 * @param array $workos_user WorkOS user data.
	 *
	 * @return bool False when WordPress refused the update (e.g. the email belongs to another user).
	 */
	private static function update_wp_user_from_workos( int $wp_user_id, array $workos_user ): bool {
		self::$syncing = true;

		$update = [ 'ID' => $wp_user_id ];

		if ( ! empty( $workos_user['email'] ) ) {
			$update['user_email'] = $workos_user['email'];
		}
		if ( ! empty( $workos_user['first_name'] ) ) {
			$update['first_name'] = $workos_user['first_name'];
		}
		if ( ! empty( $workos_user['last_name'] ) ) {
			$update['last_name'] = $workos_user['last_name'];
		}

		$display = self::build_display_name( $workos_user );
		if ( $display ) {
			$update['display_name'] = $display;
		}

		$result = wp_update_user( $update );

		if ( is_wp_error( $result ) ) {
			// Nothing was saved, so don't mark the profile as synced.
			workos_log( sprintf( 'Could not update WP user #%d from WorkOS user %s: %s', $wp_user_id, (string) ( $workos_user['id'] ?? '' ), $result->get_error_message() ), 'warning' );

			EventLogger::log(
				'profile_sync_failed',
				[
					'user_id'        => $wp_user_id,
					'workos_user_id' => (string) ( $workos_user['id'] ?? '' ),
					'metadata'       => [
						'error_code' => $result->get_error_code(),
						'error'      => $result->get_error_message(),
					],
				]
			);

			self::$syncing = false;
			return false;
		}

		update_user_meta( $wp_user_id, '_workos_last_synced_at', current_time( 'mysql', true ) );
		update_user_meta( $wp_user_id, '_workos_profile_hash', self::hash_profile( $workos_user ) );
		self::record_updated_at( $wp_user_id, $workos_user );

		self::$syncing = false;

		return true;
	}

	/**
	 * Deprovision a user based on the configured action.
	 *
	 * @param int $wp_user_id WP user ID.
	 */
	public static function deprovision_user( int $wp_user_id ): void {
		$action = workos()->option( 'deprovision_action', 'deactivate' );

		switch ( $action ) {
			case 'delete':
				$reassign = (int) workos()->option( 'reassign_user', 0 );
				wp_delete_user( $wp_user_id, $reassign ? $reassign : null );
				break;

			case 'demote':
				$user = get_user_by( 'id', $wp_user_id );
				if ( $user ) {
					$user->set_role( 'subscriber' );
				}
				update_user_meta( $wp_user_id, '_workos_deactivated', true );
				// Sign-in is refused from now on (Auth\Deactivation); end the sessions it already has.
				WP_Session_Tokens::get_instance( $wp_user_id )->destroy_all();
				break;

			case 'deactivate':
			default:
				update_user_meta( $wp_user_id, '_workos_deactivated', true );
				WP_Session_Tokens::get_instance( $wp_user_id )->destroy_all();
				break;
		}
	}

	/**
	 * Look up a WP user ID by their linked WorkOS user ID (indexed; see UserLinks).
	 *
	 * @param string $workos_id WorkOS user ID.
	 *
	 * @return int|null WP user ID or null.
	 */
	public static function get_wp_user_id_by_workos_id( string $workos_id ): ?int {
		return UserLinks::find( $workos_id );
	}

	/**
	 * Generate a unique username from WorkOS user data.
	 *
	 * Uses the email local part as the base and resolves collisions with a
	 * short hash of the full email instead of probing sequential suffixes —
	 * popular shared-mailbox local parts (info, sales, …) build chains deep
	 * enough that a sequential probe walks thousands of users and exhausts
	 * memory. Hashing keeps the lookup count constant regardless of chain
	 * depth, and the same email always derives the same username.
	 *
	 * @param array $workos_user WorkOS user data.
	 *
	 * @return string
	 */
	private static function generate_username( array $workos_user ): string {
		$email = strtolower( trim( (string) ( $workos_user['email'] ?? '' ) ) );
		$base  = sanitize_user( explode( '@', $email, 2 )[0], true );

		if ( ! $base ) {
			$base = 'workos_user';
		}

		// Cap so the widest suffix ('_' + 12 hex) fits user_login's varchar(60).
		$base = substr( $base, 0, 47 );

		if ( ! username_exists( $base ) ) {
			return $base;
		}

		$hash     = hash( 'sha256', $email );
		$username = $base . '_' . substr( $hash, 0, 5 );

		if ( ! username_exists( $username ) ) {
			return $username;
		}

		$username = $base . '_' . substr( $hash, 0, 12 );

		// ~2^-48 territory. The generator is deterministic, so recovery must
		// change the input — salt with an attempt counter, never re-roll.
		for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
			if ( ! username_exists( $username ) ) {
				return $username;
			}

			$username = $base . '_' . substr( hash( 'sha256', $email . '|' . $attempt ), 0, 12 );
		}

		return $username;
	}

	/**
	 * Build a display name from WorkOS user data.
	 *
	 * @param array $workos_user WorkOS user data.
	 *
	 * @return string
	 */
	private static function build_display_name( array $workos_user ): string {
		$parts = array_filter(
			[
				$workos_user['first_name'] ?? '',
				$workos_user['last_name'] ?? '',
			]
		);

		$full_name = implode( ' ', $parts );
		return $full_name ? $full_name : ( $workos_user['email'] ?? '' );
	}

	/**
	 * Hash a WorkOS user profile for change detection.
	 *
	 * @param array $workos_user WorkOS user data.
	 *
	 * @return string SHA-256 hash.
	 */
	private static function hash_profile( array $workos_user ): string {
		$fields = [
			$workos_user['email'] ?? '',
			$workos_user['first_name'] ?? '',
			$workos_user['last_name'] ?? '',
		];

		return hash( 'sha256', implode( '|', $fields ) );
	}
}
