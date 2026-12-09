=== Integration with WorkOS ===
Contributors: bordoni
Donate link: https://github.com/sponsors/bordoni
Tags: sso, identity, workos, authentication, directory-sync
Requires at least: 6.2
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Enterprise identity management for WordPress powered by WorkOS. SSO, directory sync, MFA, and user management.

== Description ==

Integration with WorkOS connects your WordPress site with [WorkOS](https://workos.com) for enterprise-grade identity management.

= Requirements =

* WordPress 6.2 or higher
* PHP 7.4 or higher
* A [WorkOS](https://workos.com) account with API credentials

= Custom AuthKit =

* **WordPress-hosted React login** — no redirect to WorkOS for password, magic code, signup, invitation, or MFA. Mounts on wp-login.php, a shortcode (`[workos:login]`), and a dedicated `/workos/login/{profile}` route.
* **Login Profiles** — admin-defined presets (enabled sign-in methods, pinned organization, signup/invite toggles, MFA policy, branding) edited from **WorkOS → Login Profiles**. The organization picker loads live from WorkOS so admins pick an org by name instead of pasting raw IDs.
* **Per-profile custom URL paths** — assign any profile its own URL (e.g. `/members`, `/team/login`) on top of the canonical `/workos/login/{profile}` rewrite. When the default profile owns a custom path, `/wp-login.php` 302s to it (preserving every inbound query arg). Reserved core paths can't be claimed.
* **Already-signed-in handling** — visitors who hit any AuthKit surface while logged in are 302'd to their post-login destination (or, in the shortcode, see an inline "You're already signed in" notice with a Continue link).
* **`forward_query_args` per-profile toggle** — opt-in passing of marketing/analytics query args (`utm_*`, `ref`, etc.) onto the post-login destination. WP and plugin internals are always stripped.
* **Sign-in methods** — email + password, magic code, social OAuth (Google, Microsoft, GitHub, Apple), and passkey. Each profile chooses its own subset.
* **MFA** — TOTP, SMS, and WebAuthn/passkey with in-app enrollment + challenge. Profile-level `mfa.enforce` (`never`/`if_required`/`always`) and factor allowlist are applied at login time.
* **Self-serve sign-up + invitation acceptance + in-app password reset** — all handled by the React shell; no third-party pages.
* **Branding controls** — per-profile heading, subheading, primary color (with WordPress admin-color presets), and logo with a three-mode toggle (`default` falls back to the Site Icon then a bundled WP logo, `custom` uses the chosen image, `none` hides the logo).
* **Embed & URLs in the editor** — every Login Profile shows copyable input fields for its canonical URL, optional custom-path URL, and shortcode so admins can paste them into pages or share them with users.
* **WorkOS Radar** anti-fraud integration optional via `WORKOS_RADAR_SITE_KEY`.
* **Profile routing rules** — send incoming logins to a specific profile based on `redirect_to`, referrer host, or user role.

= Authentication =

* **Single Sign-On (SSO)** — legacy AuthKit redirect mode, per-profile selectable for SAML/OIDC connections.
* **Headless mode** — intercept WordPress's `authenticate` filter for custom login forms.
* **Legacy Login Button** — Gutenberg block and classic widget (AuthKit-redirect flow).
* **Password Fallback** — Opt-in native WordPress login form at `?fallback=1`. Off by default, and it can't skip two-step verification.
* **Password Reset Integration** — Redirect password reset to WorkOS or fall back to WordPress.
* **Registration Redirect** — Redirect registration to WorkOS AuthKit.
* **REST API Authentication** — Verify WorkOS access tokens for headless/API usage.

= User & Organization Management =

* **Directory Sync** — Automatic user provisioning and deprovisioning via SCIM.
* **Role Mapping** — Map WorkOS organization roles to WordPress roles.
* **Organization Management** — Multi-tenant organization support.
* **Entitlement Gate** — Require organization membership to log in.

= Redirects =

* **Role-Based Login Redirects** — Send users to different URLs after login based on their WordPress role.
* **Role-Based Logout Redirects** — Send users to different URLs after logout based on their WordPress role.

= Admin Tools =

* **Activity Logging** — Local database table with admin viewer for tracking authentication and sync events.
* **Audit Logging** — Forward WordPress events to WorkOS Audit Logs.
* **Diagnostics Page** — System health checks, configuration status, and connectivity tests.
* **Onboarding Wizard** — Guided setup for initial plugin configuration and user sync.
* **Admin Bar Badge** — Shows the active WorkOS environment in the admin bar.
* **WP-CLI Commands** — Full CLI access for scripting, bulk operations, and diagnostics.

= Privacy & Security =

This plugin transmits user data (email, name) to WorkOS for authentication and directory sync. No data is sent until you configure API credentials and users authenticate. API keys are stored in the WordPress database or can be defined as constants in wp-config.php. See the "External services" section for full details on data transmitted.

== Installation ==

1. Go to **Plugins > Add New** in your WordPress admin and search for "Integration with WorkOS".
2. Click **Install Now**, then **Activate**.
3. Go to **Settings > WorkOS** and enter your API Key and Client ID from the [WorkOS Dashboard](https://dashboard.workos.com).
4. Configure your webhook endpoint in the WorkOS Dashboard using the URL shown on the settings page.
5. (Optional) Run the Onboarding Wizard at **Settings > WorkOS > Onboarding** for guided setup.

== Frequently Asked Questions ==

= Where do I get my API credentials? =

Sign up at [workos.com](https://workos.com) and find your API Key and Client ID in the dashboard.

= Can users still log in with passwords? =

Only if "Password Fallback" is turned on in WorkOS → Settings. It is off by default since 1.1.0. When on, anyone can sign in with a WordPress password at `wp-login.php?fallback=1`, skipping WorkOS SSO; users with two-step verification are still refused. Lock it off with `define( 'WORKOS_ALLOW_PASSWORD_FALLBACK', false );` in wp-config.php.

= How do I add a login button to my site? =

Add the "WorkOS Login" Gutenberg block or use the "WorkOS Login" classic widget. Both render a styled login button that redirects to WorkOS AuthKit.

= How do I show the new WordPress-hosted login (Custom AuthKit) on a page? =

Use `[workos:login profile="your-profile-slug"]` or link to `/workos/login/{profile}`. Both mount the same React shell. The reserved `default` Login Profile automatically takes over wp-login.php.

= Can different login pages offer different sign-in methods? =

Yes. Each Login Profile (WorkOS → Login Profiles) picks its own set of enabled methods (password, magic code, any subset of social providers, passkey), pins an organization, and sets its own MFA policy and branding. Reference a profile by slug in the shortcode or URL.

= Can I host a Login Profile at a custom URL like `/members`? =

Yes. Edit any profile and tick **Use a custom URL path**, then fill in the path (e.g. `members` or `team/login`). The plugin registers an extra rewrite rule that mounts the same React shell at `https://yoursite.com/members/`. The canonical `/workos/login/{slug}` URL keeps working too. Reserved core paths (`wp-admin`, `wp-includes`, `wp-content`, `wp-json`, `workos`, `feed`, etc.) are blocked at save time. If you set a custom path on the **default** profile, `/wp-login.php?action=login` 302s to it for everyone (with all `redirect_to` / `interim-login` / language / nonce args preserved).

= What happens if WorkOS is down? =

Use WP-CLI, which never goes through the login form. If you turned Password Fallback on, `wp-login.php?fallback=1` also shows the standard WordPress login form.

= Can I require organization membership to log in? =

Yes. The Entitlement Gate feature restricts login to users who belong to the configured WorkOS organization. Users without a membership are denied access with a customizable error message.

= How do I sync existing WordPress users to WorkOS? =

Use the Onboarding Wizard (Settings > WorkOS > Onboarding) for a guided walkthrough, or use the WP-CLI command `wp workos sync push` to bulk-push users to WorkOS.

= Does this plugin support WordPress multisite? =

Yes. Organizations can be mapped to specific sites in a multisite network, and the plugin stores organization-to-site mappings in a dedicated table.

= How do I run diagnostics? =

Go to **Tools > WorkOS Diagnostics** in the WordPress admin. The diagnostics page checks API connectivity, configuration completeness, database schema status, and other health indicators.

== Support ==

* [Documentation & Source Code](https://github.com/bordoni/integration-workos)
* [Report a Bug](https://github.com/bordoni/integration-workos/issues)
* [WorkOS Documentation](https://workos.com/docs)

== Screenshots ==

1. Branded Custom AuthKit login shown to site visitors — driven by a Login Profile, with logo, heading, brand color, and the sign-in methods (SSO, magic code, passkey, password) you enable.
2. Login Profiles editor — pick sign-in methods, pin an organization, set the MFA policy, customize the URL path, and brand the card with a logo and color, all without code.
3. WorkOS settings — switch between Production and Staging, manage API credentials and the webhook secret, and choose between Custom AuthKit and AuthKit Redirect login modes.
4. Role mapping and redirects — map WorkOS organization roles to WordPress roles, route users to role-specific URLs after login and logout, and choose what happens to deprovisioned users.

== External services ==

This plugin connects to the [WorkOS API](https://workos.com) (`https://api.workos.com`) to provide enterprise identity management features for WordPress.

= Authentication (SSO) =

When a user logs in via WorkOS AuthKit or headless mode, the plugin sends an authorization code (and, in headless mode, the user's email and password) to WorkOS to exchange for user identity data and access tokens. This happens each time a user authenticates through WorkOS.

= User Management =

When the site administrator creates, updates, or syncs users between WordPress and WorkOS, the plugin sends user profile data (email, first name, last name) to the WorkOS API.

= Directory Sync =

The plugin receives incoming webhook requests from WorkOS containing directory and user data for automatic provisioning and deprovisioning. The webhook endpoint URL is registered with WorkOS by the site administrator.

= Organization Management =

When managing organizations, the plugin sends and retrieves organization data (name, membership details, role assignments) to and from the WorkOS API.

= Audit Logging =

When audit logging is enabled, the plugin sends WordPress event data (action performed, actor, target, and metadata) to the WorkOS Audit Logs API on each tracked event.

= Token Verification =

When REST API authentication is enabled, the plugin fetches JSON Web Key Sets (JWKS) from WorkOS (`https://api.workos.com/sso/jwks/{client_id}`) to verify access tokens. The JWKS response is cached locally for one hour.

= Service links =

WorkOS is provided by WorkOS, Inc.

* [Terms of Service](https://workos.com/legal/terms)
* [Privacy Policy](https://workos.com/legal/privacy)

== Changelog ==

= 1.1.0 - 2026-12-08 =

* New: Two-step verification (MFA) decided by the plugin. WorkOS → Settings → Authentication sets the mode per environment (`plugin`, the default; `workos` when WorkOS's own MFA is set to Required; or `off`) and the roles that must use MFA. Users with an authenticator app answer a code at sign-in, and users who must use MFA and have none set one up on the spot. See `docs/mfa.md`. (#86, #88)
* New: A "Two-step verification" section on the profile screen and a `[workos:mfa]` shortcode let users turn MFA on and remove an authenticator app. (#89)
* New: Admins can require MFA for a user, reset a lost authenticator, check MFA on WorkOS → Diagnostics, and use `wp workos mfa status|require|unrequire|reset`. (#90)
* New: Passkey sign-ins count as MFA and skip the code step; so do SSO sign-ins unless "SSO and Two-Step Verification" is turned off. A Login Profile with the Passkey method shows a "Sign in with a passkey" button; passkeys need Passkeys and progressive enrollment turned on in WorkOS. (#92)
* New: Plugin capabilities (`workos_view_users`, `workos_send_password_reset`, `workos_change_email`, `workos_manage_lockouts`, `workos_verify_email`) let a support role send password resets, change emails or clear lockouts without full user editing. Default roles keep the access they had. (#77, #80)
* New: Look up and clear a customer's sign-in lockouts on WorkOS → Users or with `wp workos ratelimit check|clear <email>`. (#79)
* New: Mark a customer's WorkOS email verified from WorkOS → Users or the user-edit screen when their sign-in code doesn't arrive. (#80)
* New: For developers, helpers `workos_get_valid_access_token()`, `workos_send_password_reset()` and `workos_get_logout_url()`; the `workos_user_metadata` filter and `workos_sync_user_metadata()` to keep a site's own IDs on the WorkOS user; filterable rate-limit policies and a `rate_limited` Activity Log entry. (#73, #74, #76)
* Security: Password fallback is off by default, and it can't skip MFA. Sites that turned it on keep it, with a warning for administrators and on Diagnostics; `WORKOS_ALLOW_PASSWORD_FALLBACK` locks it. In `workos` and `off` MFA modes, WordPress-password sign-ins are refused for users linked to WorkOS.
* Security: Several ways around the second factor are closed: password-only sign-ins (`?fallback=1`, `wp_signon()`, headless, the login button) refuse users with MFA, Bearer tokens from other apps no longer act for them, wrong codes are capped per account, and factors added or removed in WorkOS are followed. (#85, #88, #91)
* Fix: MFA challenges from WorkOS reach the sign-in form, and the MFA challenge, verify and factor-delete calls use endpoints WorkOS has. (#85)
* Fix: First and last name edits made in WordPress now reach WorkOS. (#75)
* Fix: A profile push WorkOS refuses is shown on the user-edit screen and logged instead of being recorded as synced. (#78)
* Fix: A new user whose email already belongs to a WorkOS user is recorded as a pending match, and `workos_user_push_failed` fires. (#71)
* Fix: Two requests at the same moment can no longer link one WorkOS user to two accounts. (#72)
* Fix: Placeholder emails (`.test`, `.invalid`, `example.com` and the like) are no longer pushed to WorkOS, and no WordPress user is created from one. (#81)
* Fix: Diagnostics checks the current database schema version and the PHP version the plugin actually requires (7.4).

= 1.0.13 - 2026-11-22 =

* Fix: The full-page sign-in (the wp-login.php takeover and `/workos/login/{profile}`) declared an invalid page language, so screen readers couldn't tell which language it was in. It now declares a valid `lang`, and attributes added through the `language_attributes` filter reach the page intact. (#96)
* New: For developers, `docs/hooks.md` lists every action and filter the plugin fires, with its arguments, the version it first appeared in and where it fires. Every hook docblock now carries `@since`. (#98)

= 1.0.12 - 2026-11-14 =

* Fix: When an account was re-owned in WordPress (the customer moved to another user, the old one given a placeholder email), WorkOS sign-ins landed in the emptied old account. If the WorkOS email belongs to a WordPress user with no WorkOS link, the sign-in is now refused and the customer is asked to contact support. The `workos_refuse_split_account` filter restores the old behavior. (#95)
* Fix: Unlinking a user, or re-linking it to a different WorkOS user, now ends its WordPress sessions and revokes its WorkOS session, so a browser signed in through the old link can no longer use the account. (#95)
* Fix: A profile from WorkOS that WordPress refuses (e.g. its email belongs to another user) is logged and no longer recorded as synced, and Re-sync from WorkOS reports the error. (#95)
* New: `wp workos user move <from> <to>` moves a WorkOS sign-in to another WordPress user and ends the old user's sessions. `--dry-run` shows the plan. (#95)

= 1.0.11 - 2026-10-28 =

* Fix: Re-sync from WorkOS and Sync Roles from WorkOS on the Users screen now fetch the user's current WorkOS membership and apply the mapped WordPress role, so a role change from a missed webhook can be repaired. Re-sync also refreshes the profile, and `wp workos user sync --direction=pull` and `wp workos sync pull` do the same. Membership problems and unmapped roles are reported as errors; no fallback role is assigned. Both need permission to edit and promote each user; without an organization configured, Re-sync stays profile-only and needs edit only. For developers, `UserSync::resync_from_workos()` is now an instance method. (#93)
* Fix: A WorkOS sign-in without role data keeps the stored membership role instead of resetting it to `member`. (#93)
* Fix: After Re-sync, administrators return to the same Users search, filters, sorting and page. (#94)
* Fix: Quotes in sync error notices no longer show backslashes. (#94)
* Fix: The refused re-link notice suggests `--reactivate` for accounts deactivated when their WorkOS user was deleted, so the command it shows runs. (#55)

= 1.0.10 - 2026-10-14 =

* Fix: Accounts deactivated by WorkOS can no longer sign in. The deactivation was recorded but never checked, so the account could still sign in through WorkOS when a new WorkOS user matched its email, or with its WordPress password. Every sign-in path now refuses it, and deprovisioning ends its existing sessions. (#48)
* Fix: Webhooks from WorkOS now verify. WorkOS signs deliveries with a millisecond timestamp, which the plugin compared with the time in seconds, so every real delivery was rejected with a 401. Sites with a webhook secret have been dropping every WorkOS event; after the update they apply again, including pending retries. (#45)
* Fix: A webhook event delivered twice runs once, and a user or membership update older than the last one applied is skipped, so a late retry can't roll a profile or role back. Membership roles sent as objects are read correctly instead of erroring or being stored as "Array". (#45)
* New: Re-link Protection. A WordPress account already linked to one WorkOS user no longer moves silently to another WorkOS user with the same email; the sign-in or event is refused and recorded on the user's profile and in the Activity Log. Set it under WorkOS → Users → Identity Linking or lock it with `WORKOS_RELINK_PROTECTION`. On for new installs, off for upgraded sites until turned on. (#46)
* New: `wp workos user link --force` reassigns an account to a different WorkOS user, with `--reactivate` for an account deactivated when its WorkOS user was deleted. (#46)
* New: `workos_user_linked` and `workos_user_link_refused` actions. (#46)
* New: Require Linked Identity. An optional gate, available while Re-link Protection is on, that shows signed-in users without a linked WorkOS user a "Connect your account" page and blocks their REST and admin-ajax requests until they sign in through WorkOS. WooCommerce order-received and order-pay pages stay reachable. Administrators are exempt. Lock it with `WORKOS_REQUIRE_LINKED_IDENTITY`. (#47)
* New: Accounts whose email WorkOS hasn't verified can finish a password sign-in with the code WorkOS emails, and ask for a new one. (#51)
* Fix: Signing in with a WordPress password at `wp-login.php?fallback=1` (or `?workos=0`) no longer drops the password and returns to the WorkOS sign-in. (#48)
* Fix: The users screens no longer check every organization member's role on every load (about 50,000 queries on a site with 25,000 members). They read the last check, which runs from Check now under WorkOS → Users → Role Mapping, or on a schedule when Action Scheduler is available. (#49)
* Fix: Looking up the WordPress user behind a WorkOS user ID uses a new indexed table instead of scanning user meta, under 1 ms instead of about 40 ms on large sites. The table is created and filled on upgrade. (#50)
* Fix: The action buttons on WorkOS → Users are spaced apart. (#52)
* Fix: Updated the bundled `lucatume/di52` container to 4.1.0, bringing `composer.lock` back in sync. (#44)

= 1.0.9 - 2026-08-05 =

* Fix: Unlimited verification emails from the sign-in endpoint. Credentials from an account that never finished email verification could be replayed to make WorkOS send a fresh code every time, bounded only at 5 per minute against the caller. Email sends are now counted against the recipient across 5 minute, 1 hour, and 8 hour windows, and a reserved slot is refunded when the response shows nothing was sent. (#39)
* Fix: The activity log no longer records forgeable IP addresses. Forwarded-for headers were trusted without a proxy in front, and the left-most entry was used, so any caller could attribute their actions to an address of their choosing. The address the webserver saw is now used by default. (#40)
* New: `WORKOS_CLIENT_IP_HEADER` constant names a trusted proxy header for sites behind a CDN. Only set it when the origin accepts nothing but proxied traffic. (#40)
* Fix: Rate limits now count the mailbox an address lands in, so plus-tags and dots on providers that ignore them no longer multiply a single inbox's allowance. The address sent to WorkOS is unchanged. Sign-in and code guessing still count the address exactly as typed, since WorkOS treats those as separate accounts. (#41)
* Fix: Rate limiting, the activity log, and the audit log now agree on the caller's IP address instead of each resolving it separately. (#40)
* Fix: Sites with a persistent object cache now get atomic rate-limit counters, closing a bypass where concurrent requests passed the same check. (#39)
* Fix: Magic-code verify rejects malformed email addresses instead of accepting any non-empty string. (#41)
* Fix: Removed the `change_email_rate_limit_*` options. The change-email flow now uses the shared tiered rate limiter. (#39)

= 1.0.8 - 2026-06-30 =

* New: Change a user's email from the WorkOS → Users admin page, alongside "Open in WorkOS" and "Send password reset". (#33)
* New: Admin-direct email changes commit immediately. A privileged user (`edit_users`) changing *another* account's email now commits without the emailed verification step that self-service still uses; the admin path skips rate limiting, sends no notification, and surfaces real conflicts. Removes the unused `change_email_admin_bypass_verification` option. (#33)
* Fix: Admin password reset no longer 500s when the `profile` field is empty — it now resolves to the default login profile. (#33)

= 1.0.7 - 2026-06-23 =

* Fix: Active environment no longer reverts on settings save. Saving WorkOS settings no longer resets `workos_active_environment` to `staging` when the active environment field is absent from the form. The sanitizer now preserves the current active environment, including legacy `workos_global['active_environment']` fallback state. (#34)

= 1.0.6 - 2026-06-11 =

* New: WorkOS-verified change-email flow. Self-service `[workos:change-email]` shortcode + admin row action on `wp-admin/users.php` + panel on the user-edit screen. The new address must be confirmed via a hashed token emailed by the plugin (because WorkOS's `email_verification` endpoints can't verify a *pending* change); the old address simultaneously receives a one-click cancel link. Configurable conflict policy (`block` default, `allow_orphan`, `merge_request`) keeps the new email from silently overwriting another local WP user. Commits to WorkOS first (`update_user`) and then mirrors into WordPress, with a 60-second in-progress transient that short-circuits the webhook fan-back. Eight new filters, five new actions, seven new activity-log events, and 40 new WPUnit tests. See `docs/change-email.md`. (#22)
* New: Per-form magic-code registration toggles. Two independent per-environment checkboxes — Email Code Registration (default sign-in form, `/login/`) and Legacy Email Code Registration (legacy `/login/legacy/` form) — gate whether an unknown email signing in with a magic code provisions a new account. When a form's toggle is off, `POST /auth/magic/send` silently skips the WorkOS call for unknown addresses and still returns `200 ok: true`, and `POST /auth/magic/verify` returns a generic `400 workos_authkit_invalid_code` instead of creating the user — closing the account-enumeration leak where the endpoint previously returned `404 workos_authkit_no_account`. Both toggles default on to preserve existing behavior. ([CONS-350](https://linear.app/nexcess/issue/CONS-350)) (#25)
* Fix: Username generation no longer exhausts memory when a popular email local part (e.g. `info@`) has a deep `info_1`, `info_2`, … collision chain — a failure that prevented those WorkOS users from ever getting a WordPress account. Collisions are now resolved with a short suffix derived from `sha256( email )` (e.g. `info_48f25`): at most 2 lookups regardless of chain depth, and the same email always derives the same username, so retries and replayed webhooks converge. Existing accounts keep their current usernames. ([CONS-513](https://linear.app/nexcess/issue/CONS-513)) (#27)

= 1.0.5 - 2026-05-18 =

* New: WorkOS → Users admin page. Paginated, searchable React list of WorkOS users for the active environment, with a per-row "Open in WorkOS" deep-link straight to the user's Dashboard page. Lets admins triage WorkOS users (including re-enabling a suppressed email under the Dashboard's Emails tab) without bouncing through the Dashboard's own user picker. Requires `manage_options`. No bulk re-enable yet — WorkOS does not expose a public REST endpoint for the "Re-enable email" action. ([CONS-273](https://linear.app/nexcess/issue/CONS-273/re-enable-workos-emails-for-affected-portal-users))
* New: Admin-triggered WorkOS password reset. A user with `edit_user` capability on a linked target (which includes self-service, since WP grants `edit_user` on one's own ID) can send a WorkOS reset email via three surfaces — a row action on `wp-admin/users.php`, a "Password Reset" panel on the user-edit screen, and the new `[workos:password-reset]` shortcode. The shortcode supports both admin-of-other (`user="…"`) and self-service (no `user` attr) modes. (#21)
* New: `redirect_url` parameter on the admin REST endpoint and on the existing public reset endpoints. The value is validated against `home_url()` host, threaded through the WorkOS-hosted email link, and used by the AuthKit React shell to send the user to the chosen page after a successful reset. Fixes the CONS-287 regression where the post-reset URL was unconfigurable.
* New: WorkOS reset emails now point at the in-site React reset page (`/workos/login/{slug}?token=…&redirect_to=…`) instead of `wp-login.php`. The old `wp-login.php?workos_action=reset-password` URL still resolves cleanly so any reset emails already in users' inboxes keep working.
* New: Password strength + confirmation on the reset-confirm step. Users must enter the new password twice; the value is scored in real time via WordPress's `wp.passwordStrength.meter` (zxcvbn) and the submit button stays disabled until the fields match and the score reaches Strong. Site name and common words are passed as the zxcvbn disallowed list.
* New: Per-profile `auto_login_after_reset` toggle (default on). When enabled, a successful password reset signs the user in (via the shared `LoginCompleter`, so MFA / organization selection / entitlement gates still apply) and lands them on the validated post-reset redirect URL. With the toggle off the user lands on the existing "Password reset — Continue to sign in" card.
* New: Password reset mirrors the new password to the linked WordPress user via `wp_set_password()` so the WP password fallback (`?fallback=1`, `wp_authenticate`, REST app passwords) stays in sync with the WorkOS password the user just typed. Unlinked users no-op cleanly.
* New: Skeleton placeholders on every AuthKit surface (wp-login.php takeover, `/workos/login/{profile}`, and the shortcode) paint a card-shaped silhouette with shimmering rows the moment the page lands, instead of a blank gap while the React bundle downloads and bootstraps. Heights match the hydrated form one-to-one so the swap is a flicker, not a layout jump. Honours `prefers-reduced-motion`.

= 1.0.4 - 2026-05-14 =

* Fix: `wp-login.php?loggedout=true` is now claimed by the AuthKit takeover instead of rendering native wp-login. The "you have been logged out" screen advertised the wp-login username/password field, which legacy customers misread as a still-working classic sign-in. The URL now 302s to `/login/?loggedout=true` (or the configured custom path) so the React form handles it. `?fallback=1`, `?workos=0`, and `action=logout|lostpassword|rp|...` bypasses are unchanged. (#18)
* Fix: WorkOS password reset emails arrived with HTML-escaped query separators (`?workos_action=…&amp;profile=…&amp;token=…`) when a `home_url`/`login_url` filter on the host ran the URL through `esc_url()`. The plugin now decodes HTML entities in `build_password_reset_url()` before posting to WorkOS so the emailed link is valid. (#17)
* Fix: prevent infinite login redirect loops by sending `Cache-Control: no-store` / `Pragma: no-cache` headers on auth redirects so cached responses do not trap the browser in a redirect cycle when returning to a previously visited URL. (#15)
* Fix: unchecking an auth method or MFA factor on a Login Profile now persists. `update_profile`'s `array_replace_recursive($existing, $params)` merge preserved trailing entries from the existing list when the incoming list was shorter, so removed methods reappeared after save. The REST update now explicitly overwrites `methods` and `mfa.factors` from the payload (using `array_key_exists()` so an empty array is honored). Other scalar/associative fields are unaffected. (#14)

= 1.0.3 - 2026-05-12 =

* Fix: AuthKit login flows now recover transparently from WorkOS `organization_selection_required`. When the Login Profile has an organization pinned (with `Config::get_organization_id()` as a fallback), the plugin re-authenticates via the `organization-selection` grant instead of surfacing "The user must choose an organization to finish their authentication." to the user.
* Fix: pre-existing WordPress users who joined before an organization was pinned are now auto-enrolled into the pinned WorkOS organization. The plugin creates the WorkOS membership and retries the authenticate call when (and only when) a matching local WP user exists and the WorkOS error body carries the authenticated `user_id`. Membership creation and the `entity_already_exists` short-circuit are logged via `workos_log()` (visible under `WP_DEBUG` / `WORKOS_DEBUG`). Strangers and ambiguous lookups still get a clean `pinned_org_mismatch` error — no email-lookup guessing.
* Fix: the legacy OAuth callback at `/workos/callback` now routes through `LoginCompleter`, so it shares the same `organization_selection_required` recovery, MFA gating, and post-login bookkeeping as the AuthKit REST endpoints. The callback no longer short-circuits on the WorkOS error and discards the OAuth code. Legacy AuthKit-redirect callbacks (no profile slug in `state`) keep their original redirect contract — the state-supplied `redirect_to` still wins over the default profile's `post_login_redirect`.

= 1.0.2 - 2026-05-11 =

* New: WordPress password fallback — if WorkOS rejects a password, the auth endpoint can retry against WordPress's own `wp_authenticate()` to cover users whose passwords were never synced to WorkOS, then link the user to WorkOS and (by default) write the password through so future logins authenticate directly. A new "Require Email Confirmation on Fallback" setting switches the post-fallback step to a magic-code email instead of syncing the plaintext password. Gated by the existing `allow_password_fallback` toggle.
* New: wp-config.php constant seeder — defining `WORKOS_*` (or env-scoped `WORKOS_{PRODUCTION|STAGING}_*`) constants now seeds those values into the database on boot, so the admin UI reflects them. Covers string credentials, the new boolean toggles, and `WORKOS_REDIRECT_URLS` arrays. Hash-skipped when nothing has changed — one autoloaded option read per request in steady state.
* Fix: Auth REST endpoints under `/wp-json/workos/v1/auth/*` now read the nonce from `X-WorkOS-Nonce` instead of `X-WP-Nonce` to avoid a header collision with WordPress core and other plugins. The bundled React shell is updated; external clients hitting these endpoints directly must rename the header.

= 1.0.1 - 2026-05-01 =

* New: Organization tab — manual Refresh button next to the organization dropdown re-fetches organizations from WorkOS on demand via the admin REST endpoint (no admin-ajax), bypassing the 5-minute cache. The dropdown is blocked with a spinner during the refresh and the selected organization is preserved when it still exists.
* New: `?refresh=1` query parameter on `GET /wp-json/workos/v1/admin/profiles/organizations` to drop the shared transient before fetching.
* Fix: Organization tab — "Save Settings" was blocked by a hidden, required `org_name` input. The Create Organization modal is now rendered at `admin_footer` so its inner `<form>` is no longer nested inside the settings form.
* Fix: Active environment is now stored in a single place. The admin Settings UI wrote to `workos_active_environment` while the runtime auth flow read from `workos_global['active_environment']`, so picking "Production" still loaded staging credentials and redirected to the staging AuthKit. The runtime now reads/writes the standalone option, with a one-time migration (db_version 2 → 3) that moves any legacy value out of `workos_global`.

= 1.0.0 - 2026-04-23 =

Custom AuthKit (WordPress-hosted login):
* React login shell on wp-login.php, `[workos:login]` shortcode, and `/workos/login/{profile}` route.
* Login Profiles — admin-defined presets for enabled methods, pinned organization, signup/invite/reset flows, MFA policy, and branding, managed at WorkOS → Login Profiles.
* Per-profile custom URL paths (e.g. `/members`, `/team/login`) on top of the canonical `/workos/login/{slug}` rewrite. The default profile can claim a custom path so `/wp-login.php` bounces to it. Reserved core paths are blocked.
* Already-signed-in visitors are 302'd to their post-login destination on every AuthKit surface (or shown an inline "You're already signed in" notice in the shortcode).
* Per-profile `forward_query_args` toggle to pass marketing/analytics args onto the post-login destination (internals always stripped).
* Pinned-organization picker in the Profile editor reads live from WorkOS (with a "Custom ID…" fallback for legacy or unlisted orgs), and the Profiles list renders organization names instead of raw IDs.
* Embed & URLs section in the editor exposes copyable input fields for the canonical URL, the optional custom-path URL, and the `[workos:login profile="…"]` shortcode.
* Sign-in methods: email + password, magic code, social OAuth (Google, Microsoft, GitHub, Apple), passkey.
* Full MFA support — TOTP, SMS, WebAuthn/passkey with in-app enrollment + challenge.
* Self-serve sign-up, invitation acceptance, and in-app password reset.
* Branding — heading, subheading, primary color (defaults to WordPress admin-color palette), and three-mode logo control (`default` falls back to Site Icon → bundled WP logo, `custom` uses the chosen attachment, `none` hides the logo).
* SlotFill extensibility — ten named slots (including `workos.authkit.belowCard`, which renders standard wp-login.php links by default) for plugins to inject React elements into the login UI.
* Profile routing rules (redirect_to glob / referrer host / user role).
* WorkOS Radar anti-fraud integration (set `WORKOS_RADAR_SITE_KEY`).
* Public REST at `/wp-json/workos/v1/auth/*` with profile-scoped nonces, per-IP/per-email rate limits, and signature-verified tokens.
* Full browser internationalization — every user-facing React/TS/JS string ships through `@wordpress/i18n` with the `integration-workos` text domain and `wp_set_script_translations()` wiring.

Base platform:
* SSO login via WorkOS AuthKit (legacy redirect mode, per-profile selectable).
* Headless authentication via WorkOS API.
* Directory Sync (SCIM) for automatic user provisioning and deprovisioning.
* Role mapping between WorkOS organization roles and WordPress roles.
* Organization management with local caching and multisite support.
* Entitlement gate — require organization membership to log in.
* Webhook processing for user, organization, directory, membership, and connection events.
* REST API Bearer token authentication using WorkOS access tokens.
* Legacy login button Gutenberg block and classic widget (AuthKit-redirect flow).
* Login bypass via `?fallback=1` for native WordPress login when WorkOS is unavailable.
* Activity logging with local database table and admin viewer.
* Audit logging — forward WordPress events to WorkOS Audit Logs.
* Role-based login redirects with per-role URL configuration.
* Role-based logout redirects with per-role URL configuration.
* Password reset integration with WorkOS.
* Registration redirect to WorkOS AuthKit.
* Admin bar badge showing active environment (production/staging).
* Diagnostics page with health checks and connectivity tests.
* Onboarding wizard for guided first-time setup.
* WP-CLI commands for status, user management, organization management, and bulk sync.

== Upgrade Notice ==

= 1.1.0 =
Adds two-step verification (MFA). By default only users with an authenticator, or in a role you require (WorkOS → Settings → Authentication), get a code step; use `workos` mode if WorkOS MFA is Required. Password-only sign-ins refuse MFA users, and password fallback is now off unless you turned it on. See the changelog.

= 1.0.13 =
Fixes the page language on the full-page sign-in for screen readers. No settings or behavior change otherwise.

= 1.0.12 =
Sign-ins whose WorkOS email belongs to another, unlinked WordPress user are refused until an administrator runs `wp workos user move`. Unlinking or re-linking a user now signs it out everywhere.

= 1.0.11 =
Re-sync from WorkOS and Sync Roles from WorkOS now repair stale roles from the user's current WorkOS membership, and sign-ins without role data no longer reset a role to member. Custom code that calls `UserSync::resync_from_workos()` statically must switch to the shared instance.

= 1.0.10 =
Accounts deactivated by WorkOS can no longer sign in. Webhooks from WorkOS verify again: sites with a webhook secret have been rejecting every event, and pending retries apply after the update. Adds Re-link Protection (off on upgraded sites until you turn it on), an optional Require Linked Identity gate, and email-code verification during password sign-in. Adds a database table for WorkOS user lookups, created and filled on upgrade.

= 1.0.9 =
Security release. Closes an unlimited-verification-email path on the sign-in endpoint and stops the activity log trusting spoofable IP headers. Rate limits now count the mailbox an address lands in, so plus-tags no longer multiply an inbox's allowance. Removes the `change_email_rate_limit_*` options in favour of the shared tiered limiter; sites behind a CDN should set `WORKOS_CLIENT_IP_HEADER`.

= 1.0.8 =
Adds a "Change email" action to the WorkOS → Users admin page and makes admin-of-other email changes commit immediately, while self-service keeps the verified token flow. Also fixes a 500 in the admin password-reset endpoint when the profile field is empty.

= 1.0.7 =
Fixes settings saves resetting the active WorkOS environment to Staging when the environment field is absent from the form. The saved active environment is now preserved, including legacy fallback state.

= 1.0.6 =
Adds a WorkOS-verified change-email flow (self-service `[workos:change-email]` shortcode, admin row action, and user-edit panel) with hashed confirm/cancel tokens, a configurable conflict policy, and an old-address cancel notice. Also adds two per-environment magic-code registration toggles (default and legacy sign-in forms) that close an account-enumeration leak by no longer creating accounts — or revealing whether an address exists — for unknown emails when registration is off. Fixes a username-generation memory exhaustion that prevented users with popular email local parts (e.g. `info@`) from being provisioned: collisions now get a hash-derived suffix instead of sequential probing.

= 1.0.5 =
Adds the WorkOS → Users admin page (read-only, paginated, searchable, with deep-links into the WorkOS Dashboard for re-enabling a user's suppressed email), admin-triggered WorkOS password resets (Users list row action, user-edit panel, and `[workos:password-reset]` shortcode), and a `redirect_url` parameter that lands users on the chosen page after they finish resetting. WorkOS reset emails now point at the in-site React reset page instead of `wp-login.php`.

= 1.0.4 =
Fixes the "you have been logged out" screen leaking the native wp-login form, password-reset emails arriving with HTML-encoded `&amp;` in the link, an infinite redirect loop caused by cached redirect responses, and a Login Profile editor bug where unchecking an auth method or MFA factor did not persist on save.

= 1.0.3 =
Fixes "The user must choose an organization to finish their authentication." for AuthKit logins and the `/workos/callback` flow. When a Login Profile has an organization pinned, the plugin completes the authenticate call via the `organization-selection` grant transparently, and auto-enrolls pre-existing WordPress users into the pinned WorkOS organization (matching emails only — strangers still get rejected).

= 1.0.2 =
Adds a WordPress-password fallback for the AuthKit password flow (with an optional email-confirmation step) so accounts that pre-date the WorkOS integration can keep logging in, and adds a `wp-config.php` constant seeder for all major settings. Also renames the auth REST nonce header from `X-WP-Nonce` to `X-WorkOS-Nonce` — external clients calling `/wp-json/workos/v1/auth/*` directly need to update the header name.

= 1.0.1 =
Adds a manual Refresh button next to the Organization dropdown, fixes a regression that prevented saving the Organization tab, and fixes the active-environment selector so picking "Production" actually loads production credentials instead of staging.

= 1.0.0 =
Initial stable release: WordPress-hosted Custom AuthKit (React login with Login Profiles, MFA, and passkeys), plus SSO, Directory Sync, role mapping, organization management, and full admin tooling.
