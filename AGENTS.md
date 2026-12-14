# Integration with WorkOS - Agent Instructions

## Project Overview

Enterprise identity management for WordPress powered by WorkOS. SSO, directory sync, MFA, and user management.

- **Version:** 1.1.0
- **Namespace:** `WorkOS\`
- **PHP Requirement:** 7.4+
- **WordPress Requirement:** 6.2+ (plugin header `Requires at least`, `readme.txt` and phpcs `minimum_wp_version`)
- **Text Domain:** `integration-workos`
- **Author:** Gustavo Bordoni

## Architecture

### Bootstrap Process

The plugin uses a deferred loading pattern:
1. `integration-workos.php` manually requires `src/WorkOS/Plugin.php` (no autoloader yet)
2. `Plugin::bootstrap(__FILE__)` stores the plugin file path, registers activation/deactivation hooks, and returns `[$plugin, 'init']` as the callback for `plugins_loaded`
3. On `plugins_loaded`, `Plugin::init()` defines constants, loads the Composer autoloader, requires global helpers, loads the text domain, initializes the DI container, and bootstraps the application

```php
// integration-workos.php
require_once __DIR__ . '/src/WorkOS/Plugin.php';
add_action( 'plugins_loaded', WorkOS\Plugin::bootstrap( __FILE__ ) );
```

### Plugin Singleton

`Plugin::instance()` is a getter that returns the current instance (or `null` if not yet initialized). `Plugin::init()` does the actual work:
- Sets plugin paths and defines constants
- Loads Composer autoloader and prefixed autoloader
- Requires global helper functions
- Calls `initializeContainer()` — sets up the DI container with singletons for `Api\Client`, Options classes, and the `App` facade
- Calls `bootstrapApp()` — runs schema upgrades and registers the main `Controller`

### Constants

Defined in `Plugin::init()`:
- `WORKOS_VERSION` — Plugin version string
- `WORKOS_FILE` — Absolute path to main plugin file
- `WORKOS_DIR` — Plugin directory path (trailing slash)
- `WORKOS_URL` — Plugin directory URL (trailing slash)
- `WORKOS_BASENAME` — Plugin basename (`integration-workos/integration-workos.php`)

### Configuration

`Config.php` centralizes settings with `wp-config.php` constant overrides:
- `WORKOS_API_KEY` — API key (overrides DB option)
- `WORKOS_CLIENT_ID` — Client ID (overrides DB option)
- `WORKOS_WEBHOOK_SECRET` — Webhook secret (overrides DB option)
- `WORKOS_ORGANIZATION_ID` — Organization ID (overrides DB option)
- `WORKOS_ENVIRONMENT_ID` — Environment ID (overrides DB option)
- `WORKOS_ENVIRONMENT` — Lock active environment (`production` or `staging`)
- `WORKOS_RELINK_PROTECTION` — Re-link Protection on/off (see [`docs/identity-linking.md`](docs/identity-linking.md)); read on every call, so the settings page can't override it
- `WORKOS_ALLOW_PASSWORD_FALLBACK` — Password Fallback on/off (off by default since 1.1.0); read on every call through `Config::is_password_fallback_allowed()`, which every fallback path uses, so the settings page can't override it
- `WORKOS_REQUIRE_LINKED_IDENTITY` — Require Linked Identity gate (only while Re-link Protection is on; see [`docs/identity-linking.md`](docs/identity-linking.md))

Per-environment constants (take priority over generic):
- `WORKOS_PRODUCTION_API_KEY`, `WORKOS_PRODUCTION_CLIENT_ID`, etc.
- `WORKOS_STAGING_API_KEY`, `WORKOS_STAGING_CLIENT_ID`, etc.

### Capabilities

WorkOS user-management checks use plugin capabilities (`workos_view_users`, `workos_send_password_reset`, `workos_change_email`, `workos_manage_lockouts`, `workos_verify_email`) mapped through `map_meta_cap` in `src/WorkOS/Capabilities.php`. Each maps to the core capability the check used before, so default roles behave the same; sites grant them to custom roles for narrower access. Settings pages stay on `manage_options`. New user-management checks should use a plugin capability, not a core one. See [`docs/capabilities.md`](docs/capabilities.md).

## Key Files

| File | Purpose |
|------|---------|
| `integration-workos.php` | Main plugin entry point (minimal — require + hook) |
| `src/WorkOS/Plugin.php` | Bootstrap, constants, container init, app boot |
| `src/WorkOS/App.php` | Static facade for the DI container |
| `src/WorkOS/Config.php` | Centralized config with constant overrides |
| `src/WorkOS/User.php` | Public helper for WorkOS metadata on WP users (`is_sso`, `has_active_session`, `get_workos_id`, `get_access_token`, `snapshot`), plus two session helpers: `get_valid_access_token` (refreshes through `Api\Client::refresh_session()` + `Login::store_tokens()` when the token expires within `ACCESS_TOKEN_REFRESH_LEEWAY`) and `get_logout_url` (WorkOS `sessions/logout` URL for the stored session, else `wp_logout_url()`). See [`docs/php-helpers.md`](docs/php-helpers.md) |
| `src/WorkOS/Capabilities.php` | Plugin capabilities (`workos_view_users`, `workos_send_password_reset`, `workos_change_email`, `workos_manage_lockouts`, `workos_verify_email`) resolved through `map_meta_cap`. Each maps to the core capability its check used before (`manage_options`, `edit_user`, `edit_user`, `edit_users`, `edit_users`) unless the user holds the capability directly, in which case that grant decides (`false` denies). Registered first in the main `Controller`. See [`docs/capabilities.md`](docs/capabilities.md). |
| `src/WorkOS/Controller.php` | Main controller, registers all feature controllers |
| `src/WorkOS/Contracts/Container.php` | DI container (di52-based) |
| `src/WorkOS/Contracts/Controller.php` | Abstract base controller with `isActive()` |
| `src/WorkOS/Contracts/ServiceProvider.php` | Service provider contract |
| **Admin** | |
| `src/WorkOS/Admin/Controller.php` | Admin controller, registers settings/user list/onboarding/diagnostics |
| `src/WorkOS/Admin/Settings.php` | Admin settings page (tabs: Settings, Organization, Users) |
| `src/WorkOS/Admin/UserList.php` | Admin user list integration (WorkOS column). Exposes `workos_user_list_column_actions` filter so subsystems can add per-row WorkOS actions (slug-keyed; joined with pipe separators) — see PasswordResetAdmin `RowActions`. |
| `src/WorkOS/Admin/UserProfile.php` | User profile page WorkOS metadata, plus notices for a refused re-link and a failed profile push (`_workos_sync_error`). The Email row shows a "Mark email verified" button (`.workos-verify-email-trigger`, handled by `src/js/admin-password-reset/index.ts`) when WorkOS has the email unverified and the viewer has `workos_verify_email`. |
| `src/WorkOS/Admin/AdminBar.php` | Admin bar environment badge |
| `src/WorkOS/Admin/DiagnosticsPage.php` | System diagnostics page |
| `src/WorkOS/Admin/OnboardingPage.php` | Onboarding wizard UI |
| `src/WorkOS/Admin/OnboardingAjax.php` | Onboarding wizard AJAX handlers |
| **Admin — Users** | |
| `src/WorkOS/Admin/Users/Controller.php` | Wires the WorkOS Users admin submenu + REST endpoint |
| `src/WorkOS/Admin/Users/AdminPage.php` | Admin submenu (WorkOS → Users, `workos_view_users`) that mounts the React user list and enqueues the shared `workos-admin-password-reset` JS/CSS so the per-row trigger button works. Also localizes `changeEmailUrl` + `changeEmailEnabled` for the React-native "Change email" action (handled in-bundle, so it does *not* enqueue the shared change-email handler). |
| `src/WorkOS/Admin/Users/RestApi.php` | `GET /wp-json/workos/v1/admin/users` — proxies `Api\Client::list_users()` with sanitized pagination + filters, a server-computed `dashboard_url` per row, and a `wp_user_id` resolved via `_workos_user_id` meta plus per-row `can_send_password_reset` / `can_change_email` flags (the caller's plugin capability on that WP user; false for unlinked rows) so the React side only shows actions the caller can use. Gated by `workos_view_users`. Also `POST /wp-json/workos/v1/admin/users/{id}/verify-email` ({id} is the WP user ID; `workos_verify_email`, maps to `edit_users`): fetches the WorkOS user, no-ops when already verified, else `update_user( [ email_verified => true ] )`, clears the user-edit panel cache, logs `email.admin_verified` with `initiator_id`; WorkOS failures return `502 workos_api_error`. Rows also carry `can_verify_email`. |
| `src/js/admin-users/index.tsx` | React user list (search + cursor pagination + Open in WorkOS deep-link + per-row Send-password-reset button when `can_send_password_reset` + native "Change email" button (when `can_change_email`) with its own modal, immediate POST, and in-place row refresh + "Mark email verified" button when the row is unverified and `can_verify_email`, with a confirm modal and in-place row update) |
| `src/WorkOS/Admin/Users/RestApi.php` | `GET /wp-json/workos/v1/admin/users` — proxies `Api\Client::list_users()` with sanitized pagination + filters, a server-computed `dashboard_url` per row, and a `wp_user_id` resolved via `_workos_user_id` meta plus per-row `can_send_password_reset` / `can_change_email` flags (the caller's plugin capability on that WP user; false for unlinked rows) so the React side only shows actions the caller can use. Gated by `workos_view_users`. |
| `src/js/admin-users/index.tsx` | React user list (search + cursor pagination + Open in WorkOS deep-link + per-row Send-password-reset button when `can_send_password_reset` + native "Change email" button (when `can_change_email`) with its own modal, immediate POST, and in-place row refresh) |
| `src/WorkOS/Admin/Users/AdminPage.php` | Admin submenu (WorkOS → Users) that mounts the React user list and enqueues the shared `workos-admin-password-reset` JS/CSS so the per-row trigger button works. Also localizes `changeEmailUrl` + `changeEmailEnabled` for the React-native "Change email" action (handled in-bundle, so it does *not* enqueue the shared change-email handler). |
| `src/WorkOS/Admin/Users/RestApi.php` | `GET /wp-json/workos/v1/admin/users` — proxies `Api\Client::list_users()` with sanitized pagination + filters, a server-computed `dashboard_url` per row, and a `wp_user_id` resolved via `_workos_user_id` meta so the React side can show the "Send password reset" trigger only for linked rows. |
| `src/WorkOS/Admin/Users/LockoutsRestApi.php` | `POST /wp-json/workos/v1/admin/lockouts/{check,clear}` (`workos_manage_lockouts`) over `RateLimit\Lockouts`. POST so the address stays out of URLs. `AdminPage` localizes `lockoutsUrl` + `canManageLockouts`. |
| `src/js/admin-users/index.tsx` | React user list (search + cursor pagination + Open in WorkOS deep-link + per-row Send-password-reset button when `wp_user_id > 0` + native "Change email" button with its own modal, immediate POST, and in-place row refresh) |
| `src/js/admin-users/lockouts.tsx` | "Sign-in lockouts" section below the user list (only with `canManageLockouts`): email in, one row per bucket with used/limit per window and lock time, Clear per bucket and Clear all |
| **Admin — Login Profiles (Custom AuthKit)** | |
| `src/WorkOS/Admin/LoginProfiles/Controller.php` | Wires Login Profile admin page + CRUD REST |
| `src/WorkOS/Admin/LoginProfiles/AdminPage.php` | Admin submenu that mounts the React editor |
| `src/WorkOS/Admin/LoginProfiles/RestApi.php` | `/wp-json/workos/v1/admin/profiles` CRUD (manage_options) |
| **Auth** | |
| `src/WorkOS/Auth/Controller.php` | Auth controller (login, registration, password reset, redirects) |
| `src/WorkOS/Auth/Login.php` | SSO login flow (redirect + headless modes) |
| `src/WorkOS/Auth/LoginBypass.php` | Login bypass (`?fallback=1`) when WorkOS is unavailable |
| `src/WorkOS/Auth/Deactivation.php` | Deactivated accounts (`_workos_deactivated`, set by `user.deleted` deprovisioning) can't sign in: a late `authenticate` filter (WP passwords, headless WorkOS), plus checks in `LoginCompleter::complete()` and `UI\Ajax`. Filter `workos_user_is_deactivated`. Deprovisioning also ends the account's sessions. |
| `src/WorkOS/Auth/Registration.php` | User registration redirect |
| `src/WorkOS/Auth/PasswordReset.php` | Legacy guard — blocks WP's native password-reset flow for WorkOS-linked users so they're funneled to the WorkOS-backed reset (`PasswordResetAdmin/*`) instead. |
| **Auth — Password Reset Admin** ([`docs/password-reset.md`](docs/password-reset.md)) | |
| `src/WorkOS/Auth/PasswordResetAdmin/Controller.php` | DI controller — wires the REST endpoint, JS/CSS assets, WP user-row trigger, user-edit panel, and the `[workos:password-reset]` shortcode. |
| `src/WorkOS/Auth/PasswordResetAdmin/RestApi.php` | `POST /wp-json/workos/v1/admin/users/{id}/password-reset`. Gated by `current_user_can('workos_send_password_reset', $id)`, which maps to `edit_user` — the same route covers admin-of-other and self-service (WP grants `edit_user($self)` to any logged-in user). Per-IP (10/min) and per-target (5/min) rate limits via `RateLimit\TieredRateLimiter`. Writes `password_reset.admin_sent` to the activity log. Builds the email URL via `FrontendRoute::url_for_profile()` so reset emails land on the React shell. The work after the capability check lives in `send_for_user( $user_id, $redirect_url, $profile_slug )`, which `workos_send_password_reset()` also calls. |
| `src/WorkOS/Auth/PasswordResetAdmin/RedirectValidator.php` | Same-host validator for `redirect_url`. Rejects cross-origin, protocol-relative (`//host`), and non-`http(s)` schemes. Falls back to `Profile::get_post_login_redirect()` then `home_url('/')`. |
| `src/WorkOS/Auth/PasswordResetAdmin/RowActions.php` | "Send password reset" row action under the **WorkOS column** on `wp-admin/users.php` (hooks `workos_user_list_column_actions` filter exposed by `Admin\UserList`). |
| `src/WorkOS/Auth/PasswordResetAdmin/UserProfilePanel.php` | "Password Reset" panel + trigger button on the WP user-edit screen (`edit_user_profile` / `show_user_profile` at priority 20 so it renders after the existing read-only WorkOS panel). |
| `src/WorkOS/Auth/PasswordResetAdmin/Shortcode.php` | `[workos:password-reset]` — toggles between admin-of-other (`user="id-or-email"`) and self-service (no `user`) modes based on its attributes. |
| `src/WorkOS/Auth/PasswordResetAdmin/Assets.php` | Registers `workos-admin-password-reset` JS/CSS handles + localizes `workosPasswordReset` (REST URL, `wp_rest` nonce, masked-email-aware UI strings). Auto-enqueues on `users.php` / `user-edit.php` / `profile.php`. |
| `src/js/admin-password-reset/index.ts` | Delegated `.workos-pwreset-trigger` click handler — POSTs to the admin endpoint and surfaces a transient admin notice. Same handler powers every trigger surface (WP Users row, user-edit panel, shortcode, WorkOS Users admin page row). Also handles `.workos-verify-email-trigger` (the user-edit panel's "Mark email verified" button: confirm, POST `…/verify-email`, swap in a check mark). |
| **Auth — Change Email** ([`docs/change-email.md`](docs/change-email.md)) | |
| `src/WorkOS/Auth/ChangeEmail/Controller.php` | DI controller — wires REST endpoints, JS/CSS, row action, profile panel, shortcode, and the frontend confirm route. Honors the `change_email_enabled` setting + `workos_change_email_enabled` filter. |
| `src/WorkOS/Auth/ChangeEmail/RestApi.php` | Three endpoints: `POST /workos/v1/users/{id}/email-change` (initiate, `workos_change_email` cap, maps to `edit_user`), `…/email-change/confirm` (token-gated, race re-check), `…/email-change/cancel` (cancel-token *or* `workos_change_email` cap). Initiate branches on `is_admin_action()` (`edit_users` + initiator ≠ target): self-service is rate-limited, enumeration-safe, and verified via emailed token; admin-of-other commits immediately (no rate limit, no notification, WP core email-change notice suppressed), gets a real `409` conflict, and logs `email_change.admin_changed`. Shared `commit_change()` (WorkOS `update_user` → `wp_update_user` → rollback → transient → sync-hash refresh) backs both the confirm and admin-direct paths. Logs `email_change.*` events. |
| `src/WorkOS/Auth/ChangeEmail/PendingChange.php` | Stores the pending record as `_workos_pending_email_change` user_meta — only hashes (HMAC-SHA256 + `wp_salt('auth')`), never plaintext tokens. Single-use: cleared on confirm/cancel/expiry. |
| `src/WorkOS/Auth/ChangeEmail/TokenFactory.php` | `wp_generate_password()`-backed token generator + `hash_hmac()` storage + `hash_equals()` verify. |
| `src/WorkOS/Auth/ChangeEmail/ConflictResolver.php` | Enforces `change_email_conflict_policy`: `block` (default), `allow_orphan` (gated by `_workos_user_id`, posts, comments, last-login window — defaults to 90 days, filterable via `workos_change_email_orphan_max_inactive_days`), `merge_request` (rejects + fires `workos_change_email_merge_requested` for Issue 2). Fires `workos_change_email_conflict_detected` on any collision. |
| `src/WorkOS/Auth/ChangeEmail/Notifier.php` | Three transactional emails via `wp_mail()`: verification to the new address, "change requested" cancel-link to the old address (suppressed by `change_email_notify_old_address=false`), post-commit confirmation to the old address. |
| `src/WorkOS/Auth/ChangeEmail/RowActions.php` | "Change email" row action under the WorkOS column on `wp-admin/users.php` (priority 11, sits next to "Send password reset"). |
| `src/WorkOS/Auth/ChangeEmail/UserProfilePanel.php` | "Change Email" panel + trigger button on the user-edit / profile screen (priority 21, after the password-reset panel). |
| `src/WorkOS/Auth/ChangeEmail/Shortcode.php` | `[workos:change-email]` — self-service form when no `user` attribute; admin-of-other form when `user="id-or-email"`. |
| `src/WorkOS/Auth/ChangeEmail/FrontendConfirmRoute.php` | Rewrite rule for the configurable confirm path (default `/workos/change-email/`, settable via `change_email_confirm_path`). `template_redirect` renders `templates/change-email/confirm-page.php`, which enqueues the JS bundle that POSTs to the confirm/cancel endpoint. |
| `src/WorkOS/Auth/ChangeEmail/Assets.php` | Registers `workos-admin-change-email` (admin row/panel/shortcode trigger) + `workos-change-email-confirm` (frontend confirm page) JS/CSS handles. |
| `src/js/admin-change-email/index.ts` | Delegated `.workos-change-email-trigger` click handler — prompts for the new email (standalone button) or reads from `.workos-change-email-input` (shortcode form), POSTs to the initiate endpoint. Success messaging is response-driven: an immediate admin commit (`committed: true`) shows "Email changed", a self-service initiate shows "verification sent". |
| `src/js/change-email-confirm/index.ts` | Frontend confirm-page logic: reads token + user_id from URL, picks confirm vs cancel based on `?action=cancel`, POSTs, renders success / error. |
| `src/WorkOS/Email/Mailer.php` | Small `wp_mail()` wrapper shared by the change-email Notifier — locates templates (with theme override at `wp-content/themes/{theme}/integration-workos/{template}.php`), sets HTML headers + a filterable from-address, and exposes `workos_email_body`, `workos_email_subject`, `workos_email_headers` filters. |
| `templates/change-email/*.php` | Email + confirm-page templates (verification, old-address notice, confirmation notice, confirm page). |
| `src/WorkOS/Auth/Redirect.php` | Role-based login redirects |
| `src/WorkOS/Auth/LogoutRedirect.php` | Role-based logout redirects |
| **Auth — Custom AuthKit (React shell)** | |
| `src/WorkOS/Auth/AuthKit/Controller.php` | Wires Login Profile CPT + takeover + shortcode + route |
| `src/WorkOS/Auth/AuthKit/Profile.php` | Immutable Login Profile value object. Carries the `password_reset_flow` and `auto_login_after_reset` toggles consumed by the password-reset endpoints. |
| `src/WorkOS/Auth/AuthKit/ProfileRepository.php` | CPT-backed CRUD + default seeding |
| `src/WorkOS/Auth/AuthKit/ProfileRouter.php` | Rule-based profile resolution |
| `src/WorkOS/Auth/AuthKit/LoginCompleter.php` | Post-auth finalizer (EntitlementGate + MFA policy) |
| `src/WorkOS/Auth/AuthKit/LoginTakeover.php` | wp-login.php `action=login` takeover, default-profile custom-path bounce, already-signed-in 302 |
| `src/WorkOS/Auth/AuthKit/LoginRedirector.php` | `for_visitor( Profile )` precedence (post_login_redirect → validated redirect_to → admin_url) + `forward_query_args` filter; mirrors `src/js/authkit/redirect.ts` allowlist |
| `src/WorkOS/Auth/AuthKit/FrontendRoute.php` | `/workos/login/{profile}` canonical rewrite + per-profile `custom_path` rewrites (signature-gated flush) + already-signed-in guard. Exposes `FrontendRoute::url_for_profile( Profile, $args )` so password-reset emails (and any future caller) build the same URL the rewrite resolves. |
| `src/WorkOS/Auth/AuthKit/Shortcode.php` | `[workos:login]` shortcode |
| `src/WorkOS/Auth/AuthKit/Renderer.php` | HTML shell + React bundle enqueue. Stapled to `password-strength-meter` (zxcvbn) so `wp.passwordStrength.meter` is available for the reset-confirm form. Emits a pre-hydration skeleton inside the mount `<div>` mirroring the React `FlowSkeleton` shape (1- or 2-input variant chosen from `initial_step` / `reset_token` / `invitation_token`) so the page never paints blank. Fires `workos_authkit_enqueue_assets` action and applies `workos_authkit_branding` / `workos_authkit_profile_data` / `workos_authkit_body_classes` filters — see `docs/extending-the-login-ui.md`. |
| `src/WorkOS/Auth/AuthKit/Nonce.php` | Profile-scoped CSRF nonces |
| `src/WorkOS/Auth/AuthKit/Radar.php` | WorkOS Radar site-key + request-header extraction |
| `src/WorkOS/Auth/AuthKit/ModeSyncer.php` | Keeps the global `login_mode` option aligned with the default Login Profile's `mode` whenever a profile is saved |
| **Rate limiting** ([`docs/rate-limiting.md`](docs/rate-limiting.md)) | |
| `src/WorkOS/RateLimit/RateLimiter.php` | Single-window rate limiter contract |
| `src/WorkOS/RateLimit/BaseRateLimiter.php` | Shared window logic |
| `src/WorkOS/RateLimit/DatabaseRateLimiter.php` / `ObjectCacheRateLimiter.php` | Transient-backed and object-cache-backed limiters |
| `src/WorkOS/RateLimit/TieredRateLimiter.php` | Layered windows (used by the auth endpoints, password reset and change email) |
| `src/WorkOS/RateLimit/Controller.php` | Picks the object-cache limiter when a persistent object cache is on (transients otherwise) and binds `TieredRateLimiter` |
| **Organization** | |
| `src/WorkOS/Organization/Controller.php` | Organization controller |
| `src/WorkOS/Organization/Manager.php` | Organization CRUD and caching |
| `src/WorkOS/Organization/EntitlementGate.php` | Require org membership for login |
| **Activity Log** | |
| `src/WorkOS/ActivityLog/Controller.php` | Activity log controller |
| `src/WorkOS/ActivityLog/EventLogger.php` | Logs WordPress events to local DB table |
| `src/WorkOS/ActivityLog/AdminPage.php` | Activity log viewer in admin |
| **Rate Limiting** ([`docs/rate-limiting.md`](docs/rate-limiting.md)) | |
| `src/WorkOS/RateLimit/TieredRateLimiter.php` | Stacks windows into a policy and owns the policy constants. `policy()` applies the `workos_rate_limit_policy( $policy, $bucket )` filter on attempt, refund and reset. A refused attempt fires `workos_rate_limited( $bucket, $subject_hash, $retry_after )`; `hash_subject()` is a salted HMAC so hooks and logs never see the raw email or IP. `ActivityLog\Controller` records it as `rate_limited`. |
| `src/WorkOS/RateLimit/RateLimiter.php`, `BaseRateLimiter.php`, `DatabaseRateLimiter.php`, `ObjectCacheRateLimiter.php`, `Controller.php` | Single-window contract, transient and object-cache storage, container binding |
| `src/WorkOS/RateLimit/CountsAttempts.php` | Optional read-only `count()` on a limiter; both shipped implementations provide it, and `TieredRateLimiter::status()` uses it. |
| `src/WorkOS/RateLimit/Lockouts.php` | Support lookup for one address: the email-keyed buckets (`password_email`, `magic_verify_email`, `magic_send_email`, `pw_reset_email`, `signup_email`, `otp_send_recipient`, `password_otp_recipient`), each keyed exact or by mailbox like its endpoint. `check()` returns per-tier counts and the lock time; `clear()` resets one or all and logs `rate_limit_cleared` (actor, source, bucket → subject hash). |
| **UI (Login Button)** | |
| `src/WorkOS/UI/Controller.php` | UI controller, registers block/widget |
| `src/WorkOS/UI/Block.php` | Gutenberg block registration |
| `src/WorkOS/UI/Widget.php` | Classic widget |
| `src/WorkOS/UI/Renderer.php` | Shared login button renderer |
| `src/WorkOS/UI/Ajax.php` | AJAX handlers for login button |
| **Options** | |
| `src/WorkOS/Options/Options.php` | Abstract options base class |
| `src/WorkOS/Options/Production.php` | Production environment options |
| `src/WorkOS/Options/Staging.php` | Staging environment options |
| `src/WorkOS/Options/Global_Options.php` | Environment-independent options |
| **API** | |
| `src/WorkOS/Api/Client.php` | WorkOS API client wrapper |
| **Sync** | |
| `src/WorkOS/Sync/Controller.php` | Sync controller |
| `src/WorkOS/Sync/UserSync.php` | User sync (inbound/outbound). Profile edits on linked users push to WorkOS: email on `profile_update`, names recorded on `added_user_meta`/`updated_user_meta` and sent on `profile_update` or `shutdown`. A rejected push is stored in `_workos_sync_error`, logged as `profile_push_failed` and fires `workos_profile_push_failed`. Placeholder emails (`workos_is_deliverable_email()`) are never pushed and never become new WP users; `workos_pre_push_profile` can veto a push (see [`docs/profile-sync.md`](docs/profile-sync.md)). Writes WorkOS user metadata: the `puid:{site}` key plus keys from the `workos_user_metadata` filter, merged with existing keys, checked against WorkOS's limits (`METADATA_MAX_*`), skipped when unchanged via `_workos_metadata_hash` (only once the filter adds keys). See [`docs/user-metadata.md`](docs/user-metadata.md). When a pushed WP user's email already belongs to a WorkOS user (`email_not_available`), stores `_workos_pending_match` (not a link; cleared on link) and fires `workos_user_push_failed`; `workos_push_user_email_verified` filters `email_verified` on push. See [`docs/identity-linking.md`](docs/identity-linking.md). |
| `src/WorkOS/Sync/UserLinks.php` | WorkOS user ID → WP user lookups through `{base_prefix}workos_user_links` (indexed), mirrored from the `_workos_user_id` meta by the user meta hooks and filled by the v4 schema upgrade. `find()` / `find_many()` check every hit against the meta and use the meta until the table is filled (`workos_user_links_ready`). Writes to the meta that skip the meta API (raw SQL) aren't seen; `UserLinks::rebuild()` refills. |
| `src/WorkOS/Sync/LinkLock.php` | Short per-WorkOS-ID lock that `UserSync::link_user()` holds from its checks to the write (when Re-link Protection is on or `--force`), so two requests can't link one WorkOS user to two WP users. MySQL `GET_LOCK()`, falling back to an `INSERT IGNORE` options row when it returns NULL. Timeout `workos_link_lock_timeout` (5 s) → `WP_Error`, logged; the link fails. |
| `src/WorkOS/Sync/RoleMapper.php` | WorkOS role → WP role mapping |
| `src/WorkOS/Sync/RoleSyncCheck.php` | Which members' WP role doesn't match the role map. Batched (one JOIN query per 1,000 members), run by "Check now" on WorkOS → Users or on an Action Scheduler schedule (`role_sync_schedule`: off/hourly/daily, only offered when AS is loaded). Stores the result in `workos_role_sync_check` (not autoloaded, stale when env/org/role map change) and rechecks single users on role and `workos_org_membership_changed`. Admin screens read `result()`; nothing is computed on page load. |
| `src/WorkOS/Sync/DirectorySync.php` | Directory sync (SCIM) |
| `src/WorkOS/Sync/AuditLog.php` | Forward WP events to WorkOS Audit Logs |
| `src/WorkOS/Sync/AuditLogController.php` | Audit log controller |
| **REST** | |
| `src/WorkOS/REST/Controller.php` | REST controller (registers TokenAuth + Auth) |
| `src/WorkOS/REST/TokenAuth.php` | REST API Bearer token authentication (no lazy refresh) |
| **REST — Public Auth (Custom AuthKit)** | |
| `src/WorkOS/REST/Auth/Controller.php` | Wires all public `/wp-json/workos/v1/auth/*` endpoints |
| `src/WorkOS/REST/Auth/BaseEndpoint.php` | Shared profile + nonce + rate-limit + Radar helpers |
| `src/WorkOS/REST/Auth/Password.php` | `password/authenticate`, `password/reset/{start,confirm}`. `reset_confirm` mirrors the new password into the linked WP user (`wp_set_password`) and, when `Profile::is_auto_login_after_reset_enabled()` is on, re-authenticates via WorkOS and runs the result through `LoginCompleter` so MFA / org-selection / entitlement gates still apply. `build_password_reset_url()` builds the email URL via `FrontendRoute::url_for_profile()` and `html_entity_decode()`s the final URL (the legacy regression `home_url` filters that escape `&` to `&amp;`). |
| `src/WorkOS/REST/Auth/MagicCode.php` | `magic/{send,verify}` |
| `src/WorkOS/REST/Auth/Session.php` | `nonce`, `session/{refresh,logout}` |
| `src/WorkOS/REST/Auth/Signup.php` | `signup/{create,verify}` |
| `src/WorkOS/REST/Auth/Invitation.php` | `invitation/{token}`, `invitation/accept` |
| `src/WorkOS/REST/Auth/OAuth.php` | `oauth/authorize-url` |
| `src/WorkOS/REST/Auth/Mfa.php` | `mfa/{challenge,verify,factors,totp/enroll,sms/enroll,factor/delete}` |
| **Webhook** | |
| `src/WorkOS/Webhook/Controller.php` | Webhook controller |
| `src/WorkOS/Webhook/Receiver.php` | Webhook event processing and signature verification |
| `src/WorkOS/Webhook/EventGuard.php` | Retried and late deliveries: handled event IDs are remembered (transient, 3 days, `workos_webhook_seen_ttl`) so a repeat runs no handlers; `user.updated` and `organization_membership.updated` skip payloads whose `updated_at` isn't newer than the last applied (`_workos_updated_at`, `_workos_membership_updated_at`). |
| **CLI** | |
| `src/WorkOS/CLI/Controller.php` | CLI controller, registers WP-CLI commands |
| `src/WorkOS/CLI/StatusCommand.php` | `wp workos status` command |
| `src/WorkOS/CLI/UserCommand.php` | `wp workos user` commands |
| `src/WorkOS/CLI/OrgCommand.php` | `wp workos org` commands |
| `src/WorkOS/CLI/SyncCommand.php` | `wp workos sync` commands |
| `src/WorkOS/CLI/RateLimitCommand.php` | `wp workos ratelimit check <email>` (one row per window: count, limit, time left, locked) and `clear <email> [--bucket=<bucket>]`, both through `RateLimit\Lockouts` |
| **Database** | |
| `src/WorkOS/Database/Schema.php` | DB schema creation and upgrades |
| **Helpers** | |
| `src/includes/functions-helpers.php` | Global helpers: `workos()`, `workos_log()`, `workos_is_deliverable_email()` (false for reserved/placeholder domains; filterable), `workos_is_sso_user()`, `workos_has_active_session()`, `workos_get_user_id()`, `workos_get_access_token()` (as stored), `workos_get_valid_access_token()`, `workos_get_logout_url()` — these proxy to `WorkOS\User` — `workos_send_password_reset()`, which calls `PasswordResetAdmin\RestApi::send_for_user()`, and `workos_sync_user_metadata()`, which writes a user's WorkOS metadata now (proxies to `UserSync::sync_user_metadata()`). Documented with examples in [`docs/php-helpers.md`](docs/php-helpers.md). |
| **Browser — Custom AuthKit (TypeScript + TSX)** | |
| `src/js/authkit/index.tsx` | Entry + data-* hydration |
| `src/js/authkit/App.tsx` | Top-level step machine. Renders `FlowSkeleton` while `client.bootstrap()` is in-flight (replaces the prior `return null;` blank window). The `reset_confirm` step receives the `onSignedIn` + `onMfa` callbacks so the auto-login-after-reset path can navigate to the validated redirect or hand off to the MFA challenge step. |
| `src/js/authkit/api.ts` | Fetch client w/ nonce + 401 refresh + Radar header |
| `src/js/authkit/flows.tsx` | 11 flow components (password, magic, signup, reset, mfa, invitation, complete). `ResetConfirm` renders two password fields (new + confirm), scores via `window.wp.passwordStrength.meter` (zxcvbn ≥ 3 required), and disables submit until both match. On success it dispatches based on the response shape: `signed_in` → navigate to `redirect_to`; `mfa_required` → bubble to App's MFA step; otherwise → success card with manual continue. |
| `src/js/authkit/ui.tsx` | 11 primitives + `FlowSkeleton` placeholder card with shimmering rows (heights match the hydrated card one-to-one — heading 24px / label 16px / input 44px / button 40px). Used by App during the boot window and mirrored shape-for-shape in `Renderer::build_skeleton_markup()` for the pre-hydration window. |
| `src/js/authkit/radar.ts` | WorkOS Radar SDK loader (+ `window.WorkOSRadar` augmentation) |
| `src/js/authkit/redirect.ts` | `forwardQueryArgs( destination, originalQuery )` — strips internals (`redirect_to`, `_wpnonce`, `loggedout`, `wp_lang`, `workos_*`, …) and appends safe args; mirrors PHP `LoginRedirector::INTERNAL_QUERY_ARGS` |
| `src/js/authkit/slots.tsx` | SlotFill slot name constants (10 slots, including `workos.authkit.belowCard`) |
| `src/js/authkit/types.ts` | Shared interfaces (Profile, AuthResult, MfaRequired, Step, …) |
| `src/js/authkit/styles.css` | Scoped shell styles (CSS vars) |
| `src/js/admin-profiles/index.tsx` | Admin Login Profile editor (CRUD) |
| `src/js/admin-profiles/styles.css` | Scoped admin styles |
| **Build** | |
| `composer.json` | PHP dependencies |
| `package.json` | JS dependencies (bun; uses `@wordpress/scripts` v30 + TypeScript strict) |
| `bun.lock` | Locked dependency graph (committed) |
| `tsconfig.json` | TypeScript config (strict, `jsx: react-jsx`, `noEmit: true`) |
| `webpack.config.js` | Extends `@wordpress/scripts` default config with `authkit`, `admin-profiles`, `admin-users`, and `admin-password-reset` entries |
| `phpstan.neon.dist` | PHPStan config (level 5, scans `src/` + `integration-workos.php` + `uninstall.php`, `phpVersion: 70400`, Strauss vendor resolved via `vendor/autoload.php` in `scanFiles`) |
| `phpstan/stubs.php` | Symbol stubs for `WORKOS_*` runtime-defined constants so PHPStan can resolve them statically — never executed |
| `tools/hooks-reference.ts` | Generates `docs/hooks.md` from the `do_action` / `apply_filters` call sites and their docblocks (`bun run docs:hooks`; `--check` in CI). Dynamic hook names get the reviewed notes in its `DYNAMIC` map |
| `tools/wp-tested.ts` | Compares `Tested up to` in `readme.txt` with the current WordPress from api.wordpress.org (`bun run check:wp-tested`, `--fix` to update). `svn-deploy.yml` runs it on the built ZIP |
| `tests/compat/smoke.ts` | Installs the built ZIP on a fresh WordPress and loads pages (*Compatibility* workflow: PHP 7.4 + WP 6.2, and PHP 8.3 + the readme's `Tested up to`) |
| `docs/hooks.md` | Generated hook reference — never edit by hand |

## Build System

### Requirements

- Node.js >= 24 (see `.nvmrc` and `engines` in `package.json`)
- bun

### Commands

```bash
bun install           # Install dependencies
bun run build         # Production build (wp-scripts; transpiles .ts/.tsx via babel)
bun run start         # Development with watch
bun run lint:ts       # Type-check TypeScript (tsc --noEmit)
bun run lint:php      # Lint PHP via PHPCS
bun run lint:php:fix  # Auto-fix PHP lint issues
composer phpstan      # Static analysis (PHPStan level 5, --memory-limit=2G)
composer check        # PHPCS + PHPStan + wpunit (both passes); run inside slic or the test runner
bun run check:wp-tested  # Fails when readme.txt "Tested up to" is behind the current WordPress (--fix updates it)
bun test tools        # Tests for the scripts in tools/
bun run docs:hooks    # Regenerate docs/hooks.md from the hook call sites in src/
bun run docs:hooks:check  # CI check: fails when docs/hooks.md is stale or a hook call has no docblock
```

`@wordpress/scripts` v30 transpiles `.ts` / `.tsx` natively via its default
babel preset (no ts-loader, no custom webpack rules). `tsc` runs in
`noEmit` mode purely for strict type-checking and editor IntelliSense.

## Releasing / Version Bumps

When bumping the plugin version, update **every** location below in the same commit. Missing any of them causes WordPress, the runtime, and the `.org` listing to disagree about which version is installed.

| Location | What to change |
|----------|----------------|
| `integration-workos.php` | `Version:` header (line ~6) |
| `src/WorkOS/Plugin.php` | `private string $version = 'X.Y.Z';` (the `$version` property used by `WORKOS_VERSION`) |
| `readme.txt` | `Stable tag:` line |
| `AGENTS.md` | `**Version:**` line in Project Overview |
| `package.json` | `version` |

### Release checklist

1. Bump the version in the five files above.
2. Add or date the changelog entry in `CHANGELOG.md` and `readme.txt` (and `README.md` if its changelog is kept in sync).
3. Run `bun run check:wp-tested --fix`. When `Tested up to:` in `readme.txt` is behind, it sets it to the current WordPress major.minor.
4. Confirm the plugin runs on that WordPress: the *Compatibility* workflow installs the built ZIP on the readme's `Tested up to` version, and a local site on it should sign in fine.
5. Merge, then publish the GitHub Release. A full release whose ZIP is behind the current WordPress stops before anything is written to WordPress.org.

### Release Automation (CI/CD)

After the version is bumped and a **GitHub Release** is published, deployment to WordPress.org is fully automated. Three workflows under `.github/workflows/` form the pipeline:

| Workflow | Trigger | Role |
|----------|---------|------|
| `zip.yml` | `workflow_dispatch`, `workflow_call` | Builds the production plugin ZIP (composer `--no-dev`, `bun run build`, prunes dev files via rsync). Reusable — emits the artifact name as `zip_name`. |
| `release-attach-zip.yml` | `release: published`, `workflow_dispatch` | Builds the ZIP (calls `zip.yml`), attaches it to the GitHub Release, then chains the SVN deploy. |
| `svn-deploy.yml` | `workflow_call`, `workflow_dispatch` | Ports the [tut](https://github.com/the-events-calendar/tut) `svn:tag` + `svn:release` commands to deploy the built ZIP to WordPress.org SVN. With `readme_only`, updates just `readme.txt` there. |

**End-to-end flow on a published release:**

1. `release-attach-zip.yml` fires on `release: published`.
2. It calls `zip.yml` to build the production ZIP once, then attaches it to the GitHub Release.
3. It chains `svn-deploy.yml`, passing the **same-run artifact** (`artifact_name`) — the exact bytes attached to the release, never a re-download.
4. `svn-deploy.yml` checks the ZIP's `Tested up to` against the current WordPress (`tools/wp-tested.ts`) before any SVN write. Behind, or WordPress.org unreachable: a full release fails, a prerelease only warns. Dry runs do the same check. If a published release is stopped because it's behind, fix the readme on `main` and publish the release again from the new commit.
5. It runs the `svn:tag` port: `svn co --depth=immediates`, server-side `svn copy` of the newest existing tag into `tags/{version}` (so only the diff transfers), rsyncs the ZIP over it, schedules `svn add`/`svn rm` from `svn status`, runs a **checksum gate** (file paths + sizes must match the ZIP), then commits. If the server-side copy lands but the commit fails, an `if: failure()` step removes the orphaned remote tag.
6. For **full releases**, it then runs the `svn:release` port: verifies `tags/{version}/readme.txt` declares `Stable tag: {version}`, copies it into `trunk/`, and commits — this is what ships the update to users. **Prereleases skip the stable flip** (tag only); flip later via manual dispatch.

**`svn-deploy.yml` inputs (manual dispatch):**

| Input | Default | Notes |
|-------|---------|-------|
| `tag_name` | — (required) | GitHub release tag, e.g. `v1.0.7` or `1.0.7`. |
| `flip_stable` | `false` | Run the `svn:release` step (copy tag readme into trunk). |
| `dry_run` | `true` | Build + checkout + report the would-be add/delete/change set **without writing to SVN**. |
| `readme_only` | `false` | Only update `readme.txt` on WordPress.org (see below). `tag_name` is the current stable version; `flip_stable` is ignored. |
| `readme_ref` | `main` | `readme_only`: the git ref to take `readme.txt` from. |

On standalone dispatch there's no caller artifact, so `svn-deploy.yml` builds the ZIP itself (calls `zip.yml` with `ref: tag_name`) — every deploy consumes a freshly built, reproducible artifact.

**Readme-only update:** fixes the WordPress.org listing between releases, e.g. when a new WordPress comes out and the plugin runs on it. Merge the `readme.txt` change, then dispatch `svn-deploy.yml` as a dry run, read the diff, and run it again with `dry_run=false`. Pass the same commit SHA as `readme_ref` both times, so a merge in between can't change what ships:

```bash
gh workflow run svn-deploy.yml -f tag_name=1.1.0 -f readme_only=true -f readme_ref=<sha> -f dry_run=true
```

It copies the ref's `readme.txt` into `tags/{version}/` and `trunk/` in one commit, and refuses unless the ref, the tag and trunk all say `Stable tag: {version}`. The whole file goes out, so if `main` already describes unreleased work, point `readme_ref` at a branch that doesn't.

**Required configuration (one-time):**

- Repo secrets `SVN_USERNAME` / `SVN_PASSWORD` — WordPress.org SVN credentials.
- `RELEASE_TOKEN` secret — used by `release-attach-zip.yml` to attach the asset.
- The `integration-workos` slug must exist/be approved on WordPress.org (SVN checkout 404s otherwise).

**To verify safely:** Actions → *Deploy to WordPress.org SVN* → Run workflow against an existing tag. It defaults to `dry_run: true`, printing the exact diff it would commit without touching live SVN.

## Testing

### Prerequisites

- **slic** installed and on PATH — clone [stellarwp/slic](https://github.com/stellarwp/slic) (located at `~/stellar/slic/`)
- **Docker** running (slic uses Docker containers for the WordPress + database environment)

### Setup & Running Tests

Use the global `/slic` skill for first-time setup, running tests, and all slic CLI commands.

### Test Structure

Tests use Codeception 5 with wp-browser 4.x (`lucatume\WPBrowser`):

```
tests/
├── _bootstrap.php                  # Global test bootstrap
├── _data/                          # Test data fixtures
├── _output/                        # Codeception output (gitignored)
├── _support/
│   ├── _generated/                 # Auto-generated support
│   ├── Helper/
│   │   └── Wpunit.php             # Custom wpunit helper
│   └── WpunitTester.php           # Codeception actor
├── wpunit.suite.dist.yml          # Suite configuration (WPLoader module)
└── wpunit/
    ├── _bootstrap.php                              # Suite-level bootstrap
    ├── ApiClientAuthKitTest.php                    # Api\Client Custom-AuthKit methods (magic, totp, reset, mfa, invitation grant, refresh)
    ├── AuthKitLoginCompleterMfaTest.php            # Profile MFA policy enforcement (enforce=always, factor allowlist)
    ├── AuthKitLoginProfilesRestApiTest.php         # /wp-json/workos/v1/admin/profiles CRUD
    ├── AuthKitNonceTest.php                        # Profile-scoped nonce mint/verify
    ├── AuthKitProfileRepositoryTest.php            # Profile CRUD, default seeding, slug uniqueness
    ├── AuthKitProfileRouterTest.php                # Rule matching (redirect_to / referrer_host / user_role)
    ├── AuthKitProfileTest.php                      # Profile value object + enum validation
    ├── AuthKitRadarTest.php                        # Radar site-key resolution + header extraction
    ├── AuthKitRendererTest.php                     # Renderer markup + shortcode + takeover hook wiring
    ├── AuthKitRestMagicSessionTest.php             # magic/{send,verify}, session/{refresh,logout}, /nonce
    ├── AuthKitRestMfaTest.php                      # mfa/{challenge,verify,factors,*/enroll,factor/delete}
    ├── AuthKitRestPasswordTest.php                 # password/{authenticate,reset/start,reset/confirm}
    ├── AuthKitRestSignupInvitationOAuthTest.php    # signup/{create,verify}, invitation/{token,accept}, oauth/authorize-url
    ├── CapabilitiesTest.php                        # Plugin capabilities: role × self/other matrix matches the old core checks, direct grants, `false` denies, surfaces follow their capability
    ├── AdminUsersVerifyEmailTest.php               # `POST /admin/users/{id}/verify-email` — capability (incl. no self-service), 404/409, already-verified no-op, success + activity log, WorkOS errors; panel button visibility
    ├── ConfigTest.php                              # Config class tests
    ├── DeliverableEmailTest.php                    # workos_is_deliverable_email(), placeholder email skipped on push, workos_pre_push_profile veto, refused user creation
    ├── DiagnosticsChecksTest.php                   # Diagnostics PHP check matches the plugin header; schema check uses Schema::CURRENT_VERSION
    ├── DirectorySyncTest.php                       # Directory sync tests
    ├── EntitlementGateTest.php                     # Entitlement gate tests
    ├── EventLoggerTest.php                         # Activity log event logger tests
    ├── ConfigPasswordFallbackConstantTest.php      # (group `constants`) WORKOS_ALLOW_PASSWORD_FALLBACK beats a stored true, no notice, locked checkbox
    ├── IdentityGateTest.php                        # Require Linked Identity: setting, who is blocked, REST 403, page, connect URLs
    ├── LoginBypassTest.php                         # Login bypass tests
    ├── LoginLogoutTest.php                         # Login logout session revocation tests
    ├── LoginSessionTest.php                        # Login session tests
    ├── LockoutsRestApiTest.php                     # `POST /admin/lockouts/{check,clear}`: workos_manage_lockouts gate, check, clear + log, bad input
    ├── LockoutsTest.php                            # Lockout lookup keyed like the endpoints, filtered limits, clear one/all/every tier, `rate_limit_cleared` entry
    ├── LoginTokensTest.php                         # Login tokens tests
    ├── LogoutRedirectTest.php                      # Logout redirect tests
    ├── OnboardingSyncTest.php                      # Onboarding sync tests
    ├── OptionsTest.php                             # Options classes tests
    ├── OrganizationManagerTest.php                 # Organization manager tests
    ├── PasswordFallbackTest.php                    # Password fallback off by default on every path, `workos`/`off`-mode refusal of linked users' WP passwords (WorkOS-accepted sign-ins and app passwords pass), admin notice, Diagnostics row
    ├── PasswordResetTest.php                       # Legacy WP-side password reset guard tests
    ├── PasswordResetAdminRedirectValidatorTest.php  # Same-host redirect validator: accept absolute/relative same-host; reject cross-origin/protocol-relative/non-http; profile-default fallback chain
    ├── PasswordResetAdminRestApiTest.php            # `POST /admin/users/{id}/password-reset` — capability matrix, missing user, unlinked user, masked-email response, redirect_url validation, rate limit, activity-log row content
    ├── PasswordResetAdminRowActionsTest.php         # `workos_user_list_column_actions` filter + RowActions injection (capability check, self-service, defensive empty-workos_id)
    ├── PluginTest.php                              # Plugin singleton + constants tests
    ├── PublicHelpersTest.php                       # workos_get_valid_access_token (fresh, unlinked, signed out, expired/expiring → refresh, refresh failure, concurrent rotation), workos_send_password_reset (shared path, rate limit, redirect validation), workos_get_logout_url
    ├── RateLimitActivityLogTest.php                # One `rate_limited` activity-log row per refused attempt, hashed subject, no raw email or IP
    ├── RateLimitCommandTest.php                    # `wp workos ratelimit check/clear` against WP-CLI doubles (`tests/_support/fake-wp-cli.php`)
    ├── PublicContractDataTest.php                  # Public contract (group `public-contract`): meta keys, sync_existing_user errors, workos/v1 routes + response keys, query vars, handles
    ├── PublicContractHooksTest.php                 # Public contract: hook priorities the Software Portal relies on, workos_user_linked / workos_authkit_enqueue_assets / wp_login firing
    ├── PublicContractSignaturesTest.php            # Public contract: Reflection on Portal-facing + README-documented PHP symbols (compatible, not identical), load order
    ├── RedirectTest.php                            # Login redirect tests
    ├── RendererKsesTest.php                        # Shared renderer KSES allowlist tests
    ├── RoleMapperTest.php                          # Role mapper tests
    ├── RoleSyncCheckTest.php                       # Batched role sync check: parity with the per-user check, stored result, rechecks, list-screen reads
    ├── SchemaTest.php                              # Database schema tests
    ├── TieredRateLimiterTest.php                   # Tier ordering/charging, shipped policies, `workos_rate_limit_policy` filter, `workos_rate_limited` action, subject hash
    ├── TokenAuthRefreshTest.php                    # TokenAuth regression: rejects unsigned/expired Bearer JWTs
    ├── UserHelperTest.php                          # WorkOS\User + `workos_is_sso_user`/`workos_has_active_session` helpers
    ├── UserProfileLinkRefusedNoticeTest.php        # Refused re-link notice: suggested `wp workos user link` command (--force, --reactivate when deactivated)
    ├── UserSyncDeprovisionTest.php                 # User deprovisioning tests
    ├── UserSyncFindOrCreateTest.php                # User find-or-create tests
    ├── UserLinksTest.php                           # Link table: follows meta writes, backfill, parity with the get_users() meta lookup, batched lookups
    ├── UserSyncLinkTest.php                        # User linking tests
    ├── UserSyncMetadataTest.php                    # WorkOS user metadata: workos_user_metadata merge, protected puid key, change hash, limits, workos_sync_user_metadata()
    ├── UserSyncLinkLockTest.php                    # Link lock: second caller refused, release on success/exception, timeout, options-row fallback
    ├── UserSyncRelinkProtectionTest.php            # Re-link Protection: refuse/force/actions, sign-in, webhook, directory sync
    ├── UserSyncPushTest.php                        # Outbound user sync tests
    ├── UserSyncProfilePushTest.php                 # Profile edits pushed to WorkOS (wp-admin, wp_update_user, update_user_meta, no echo) and push errors (stored, logged, action, cleared, profile notice)
    ├── UserSyncProfilePushTest.php                 # Profile edits pushed to WorkOS (wp-admin, wp_update_user, update_user_meta, no echo)
    ├── UserSyncPushEmailTakenTest.php              # Push/manual sync on `email_not_available`: pending match, `workos_user_push_failed`, clearing on link, `workos_push_user_email_verified`
    ├── UserSyncResyncTest.php                      # User re-sync tests
    ├── WebhookReceiverTest.php                     # Webhook receiver tests
    └── WebhookSignatureTest.php                    # Webhook signature verification tests
```

### Writing Tests

Use the global `/slic` skill for comprehensive guidance on test structure, environment setup tiers, HTTP mocking patterns, assertions, factories, and advanced patterns. Always invoke `/slic` before writing or modifying tests.

- **Base class:** Extend `lucatume\WPBrowser\TestCase\WPTestCase`
- **Namespace:** `WorkOS\Tests\Wpunit`
- **Pattern:** AAA (Arrange, Act, Assert)
- **HTTP mocking:** Use the `pre_http_request` filter to intercept outbound HTTP calls
- **WordPress factories:** Use `static::factory()` to create test posts, users, etc.
- **Placeholder emails:** `tests/wpunit/_bootstrap.php` makes `workos_is_deliverable_email` return true so fixtures can keep using `example.com` and `.test` addresses. Tests that check the real rules remove that filter first (see `DeliverableEmailTest`).

### Public contract tests

`tests/wpunit/PublicContract*Test.php` (group `public-contract`) pin what the Software Portal and other integrators call: signatures, hook priorities, meta keys, routes and handles. `tests/build/portal-tokens.ts` (`bun run check:build-tokens`, run in the JS Build CI job) does the same for ids, classes and CSS variables in `build/`. When one fails, the change breaks a downstream caller: keep the old shape (add a new method, keep the old name beside the new one) rather than editing the test. Signatures are pinned for compatibility, so a new trailing optional parameter passes.

### Existing Config Files

| File | Purpose |
|------|---------|
| `codeception.dist.yml` | Main Codeception config (paths, extensions) |
| `tests/wpunit.suite.dist.yml` | WPLoader module config (DB, plugins) |
| `.env.testing.slic` | Environment variables for slic containers |
| `slic.json` | slic config (`phpVersion: 8.2`) |

## Coding Standards

- PHP follows WordPress Coding Standards via PHPCS/WPCS
- Run `composer lint` / `composer lint:fix` for PHP linting

### Hook conventions

These apply to **new** hooks and new code. Existing hook names stay as they are (renaming one breaks every listener), and there are no aliases for old names.

- **Names:** snake_case `workos_<area>_<event>`, area first: `workos_change_email_confirmed`, `workos_identity_gate_message`. Actions name what happened, in the past tense (`…_linked`, `…_cancelled`); filters name the value being filtered (`…_redirect_url`, `…_enabled` for on/off switches).
- **Webhooks are the exception:** `workos_webhook_{$event_type}` keeps the WorkOS event name with its dots (`workos_webhook_user.updated`), so it matches the WorkOS docs. Don't add other dotted or `workos/…` slash names.
- **Literals at the call site:** pass the hook name as a string literal so it stays greppable, not a constant or a concatenation.
- **Docblock every call site:** a one-line summary, a `@since` with the release it ships in, and an `@param` per argument. A second site for the same hook uses `/** This action is documented in <File>.php */`. Keep the arguments identical across sites.
- **Regenerate the reference:** [`docs/hooks.md`](docs/hooks.md) is generated from those docblocks by `bun run docs:hooks` (`tools/hooks-reference.ts`). CI (`Docs` workflow) fails when it is stale or a call site has no docblock, so run it whenever you add, move or change a hook, or shift the lines above one.

### Extension points

- **Register hooks in `register()`**, called by the feature's Controller, rather than in a constructor. About 30 classes still hook in their constructors; leave them unless you're already changing that class.
- **Inject services** through the constructor (the di52 container builds it) instead of reaching for `workos()->api()` or `App::get()` inside methods, in new code.
- **No new `final`** on classes that integrators extend or mock (`Plugin`, `Api\Client`, the Sync and Auth services). Don't remove the existing ones either; that's a separate decision.
- **Public contract:** don't rename, reorder or retype the parameters of anything in [`docs/hooks.md`](docs/hooks.md), the README's "Helpers for Third-Party Integrations", or the symbols the Software Portal calls. Add a trailing optional parameter or a new method instead.

## Static Analysis (PHPStan)

PHPStan analyses the plugin source at **level 5** and is gated in CI as
a required check on PRs to `main`. Config: `phpstan.neon.dist`.

### Stack

- `phpstan/phpstan` ^2 — analyzer, in `composer require-dev`
- `szepeviktor/phpstan-wordpress` — WordPress core stubs + WP-aware
  inference for `apply_filters`, `wp_remote_request`, hook signatures
- `php-stubs/wp-cli-stubs` — `WP_CLI`, `WP_CLI_Command`,
  `WP_CLI\Formatter` for `src/WorkOS/CLI/*`
- `phpstan/extension-installer` — auto-registers neon files from
  installed extensions (no manual `includes:` wiring)

### Scope

- Scanned: `src/`, `integration-workos.php`, `uninstall.php`
- `phpVersion: 70400` so PHP 7.4 syntax mistakes can't slip past on
  PHP 8.x runners
- `treatPhpDocTypesAsCertain: false` — narrowing is required when a
  hook caller may pass something other than the documented type
- Strauss-prefixed `WorkOS\Vendor\…` resolved via `vendor/autoload.php`
  in `scanFiles`. The PHPStan CI job therefore must run
  `composer install` WITH scripts (so Strauss runs and prefixed
  classes exist on disk) — that's the key difference from the PHPCS
  CI job, which uses `--no-scripts` + a stub `vendor/prefixed/autoload.php`.
- WP-CLI stubs (`vendor/php-stubs/wp-cli-stubs/wp-cli-*.php`) and
  `phpstan/stubs.php` (project-local `WORKOS_*` constants) are loaded
  via `scanFiles`. Not bootstrap files — just symbol discovery.

### Policy

- **No baseline.** Findings get fixed in the PR that introduces them.
  `composer phpstan:baseline` exists as a safety hatch for
  exceptional cases but the resulting `phpstan-baseline.neon` should
  not be committed without discussion.
- **Tests are not analyzed yet.** Codeception's wp-browser stubs are
  partial; revisit once `phpstan/phpstan-phpunit` integration is
  worth the noise.
- **Strict-rules extension is intentionally not enabled.** Level 5 is
  the floor we're committing to first; reconsider strict-rules as a
  follow-up when this is stable.
