# Changelog

## [1.1.0] - 2026-12-10

### Added

- **MFA core** (#86) — a site-level MFA mode (`mfa_mode` per environment: `plugin`, the default, decides who is challenged per user, role and Login Profile; `workos` defers to WorkOS's environment-wide MFA; `off`), an admin require flag per user, and required roles (`mfa_required_roles`). `WorkOS\Mfa\Policy` turns the profile's `mfa.enforce`, the user's factor and the requirement into `none`, `challenge`, `enroll` or `block`. `WorkOS\Mfa\FactorService` is the one path for listing, enrolling (confirmed with a first code before it counts), removing and resetting factors, and keeps the mirrored `_workos_mfa_enabled` flag in step with WorkOS. See [`docs/mfa.md`](docs/mfa.md).
- **MFA at sign-in, decided by the plugin** (#88) — in `plugin` mode every AuthKit sign-in (password, magic code, OAuth, the hosted-AuthKit callback) asks the MFA policy before it sets a session: a user with a factor answers a code, a user who must use MFA and has none enrolls an authenticator app on the spot (QR code and setup key), and a profile that can't satisfy the user's MFA refuses with `403 workos_mfa_blocked`. The WorkOS response waits server-side (`WorkOS\Mfa\PendingLogin`: bound to the profile, single use, 5 wrong codes, 10 minutes) and the browser only holds an `mfa_token`. New `POST /wp-json/workos/v1/auth/mfa/enroll`; `/challenge` and `/verify` accept `mfa_token`. WorkOS's own `mfa_enrollment` now enrolls in the same step instead of being refused. A profile with `enforce: always` asks a user without a factor to enroll instead of refusing them. Hosted-AuthKit sign-ins finish the step on `/workos/login/{profile}/?workos_mfa=…`.
- **Two-step verification account panel** (#89) — a "Two-step verification" section on the profile screen and a `[workos:mfa]` shortcode let users turn MFA on (QR code and setup key, confirmed with the first code) and remove an authenticator app (with a current code from it). New routes `GET /wp-json/workos/v1/users/{id}/mfa`, `POST …/mfa/enroll`, `POST …/mfa/confirm` and `DELETE …/mfa/factors/{factor_id}`, cookie-authenticated with the `wp_rest` nonce. Filters `workos_mfa_can_manage` and `workos_mfa_can_manage_user`.
- **MFA admin tools** (#90) — **WorkOS → Settings → Authentication** sets the mode and the roles that must use MFA, per environment. The user-edit screen shows another user's MFA status with a **Require** checkbox and a **Lost authenticator** reset. New routes `PUT /wp-json/workos/v1/users/{id}/mfa/required` and `POST …/mfa/reset`, WP-CLI `wp workos mfa status|require|unrequire|reset`, and a "Two-Step Verification" check on **WorkOS → Diagnostics**.
- **Passkey and SSO sign-ins count as MFA** (#92) — a passkey sign-in (WorkOS requires user verification) skips the plugin's code step, as WorkOS's own MFA does, and so does an SSO sign-in unless **WorkOS → Settings → Authentication → SSO and Two-Step Verification** is turned off (option `mfa_trust_sso`, on by default). Filters `workos_mfa_trust_sso` and `workos_mfa_satisfied_by_sign_in`, action `workos_mfa_step_skipped`, Activity Log event `mfa.step_skipped`.
- **Passkey sign-in button** (#92) — a Login Profile with the Passkey method now shows **Sign in with a passkey**, which opens WorkOS's hosted sign-in page (WorkOS runs passkeys only there). The option did nothing before. The unsupported "WebAuthn / passkey" MFA factor is gone from the profile editor.
- **MFA helpers** (#86) — `workos_mfa_get_status()`, `workos_mfa_is_enabled()`, `workos_mfa_is_required()`, `workos_mfa_set_required()`, `workos_mfa_list_factors()`, `workos_mfa_reset()` and `workos_mfa_decision()`.
- **MFA hooks and events** (#86, #88, #89, #90) — filters `workos_mfa_mode`, `workos_mfa_required_for_user`, `workos_mfa_decision`, `workos_mfa_totp_issuer`, `workos_mfa_block_message`, `workos_mfa_pending_ttl` and `workos_mfa_allow_password_fallback`; actions `workos_mfa_enrolled`, `workos_mfa_factor_removed`, `workos_mfa_reset`, `workos_mfa_required_changed`, `workos_mfa_challenge_succeeded`, `workos_mfa_challenge_failed` and `workos_mfa_blocked`; Activity Log events `mfa.enrolled`, `mfa.removed`, `mfa.reset`, `mfa.required_set`, `mfa.required_cleared`, `mfa.challenge_succeeded`, `mfa.challenge_failed` and `mfa.blocked`.
- **Plugin capabilities for WorkOS user management** (#77) — `workos_view_users`, `workos_send_password_reset`, `workos_change_email` and `workos_manage_lockouts`, added through `map_meta_cap`. Each resolves to the core capability its check used before, so default roles keep exactly the access they had. Grant one to a role or a user to give, for example, a support role password resets without full user editing; a `false` grant takes it away. The password-reset and change-email actions, the WorkOS → Users screen, `GET /admin/users` and the sign-in lockout tools (#79) check them, and WorkOS → Users shows only the buttons the caller can use. See [`docs/capabilities.md`](docs/capabilities.md).
- **Sign-in lockouts: look up and clear** (#79) — `wp workos ratelimit check <email>` lists the email-keyed rate-limit buckets for an address (count, limit, time left, locked), and `wp workos ratelimit clear <email> [--bucket=<bucket>]` clears one or all of them. WorkOS → Users gets a **Sign-in lockouts** section that does the same for users with `workos_manage_lockouts` (maps to `edit_users`), through `POST /wp-json/workos/v1/admin/lockouts/check` and `/clear` (POST, so the address stays out of URLs and access logs). Each clear writes a `rate_limit_cleared` Activity Log entry with the bucket and subject hash, never the address.
- **Mark email verified** (#80) — when a sign-in code doesn't arrive, an admin can mark the WorkOS email verified from the WorkOS → Users row or the user-edit WorkOS panel, after confirming who the person is another way. New `POST /wp-json/workos/v1/admin/users/{id}/verify-email`, capability `workos_verify_email` (maps to `edit_users`, so nobody can verify their own email by default) and Activity Log event `email.admin_verified`.
- **Public helpers for account pages** (#73) — `workos_get_valid_access_token()` returns the stored access token, refreshed when it has less than 60 seconds left; `workos_send_password_reset()` sends a WorkOS password reset with the same checks, rate limits and log entry as the admin route; `workos_get_logout_url()` builds the WorkOS logout URL for the stored session. `workos_get_access_token()` is unchanged. See [`docs/php-helpers.md`](docs/php-helpers.md).
- **Site IDs on the WorkOS user** (#74) — the `workos_user_metadata` filter adds a site's own keys (a customer number, a legacy ID) to the WorkOS user's metadata on link, sign-in and profile save, merged with what other sites and apps wrote. `workos_sync_user_metadata()` writes them on demand. WorkOS's limits are checked before the write, and an unchanged set costs no API call. See [`docs/user-metadata.md`](docs/user-metadata.md).
- **Rate limits: filterable policies and a record of refusals** (#76) — the `workos_rate_limit_policy` filter changes the tiers of one bucket (an empty array turns it off), and `workos_rate_limited` fires once per refused request with the bucket, a salted hash of the subject and `retry_after`. With the Activity Log on, each refusal writes a `rate_limited` entry with no email or IP in it. See [`docs/rate-limiting.md`](docs/rate-limiting.md).

### Changed

- **Profile-scoped MFA settings routes use the factor service** (#89) — `POST /auth/mfa/totp/enroll` leaves the factor unconfirmed until `POST /users/{id}/mfa/confirm`, `POST /auth/mfa/factor/delete` now needs a current `code` from the factor, and an unlinked account gets `409 workos_mfa_user_not_linked` instead of `400 workos_authkit_no_workos_user`. Nothing in the plugin called these routes, and against WorkOS they couldn't have worked before (see Fixed).

### Security

- **Password fallback is off by default, and it can't skip MFA** (#103) — the "Password Fallback" setting (`allow_password_fallback`) now defaults to off in both environments and on every code path that reads it, so a new install never lets `wp-login.php?fallback=1`, `wp_signon()`, XML-RPC or headless mode sign in with a WordPress password alone. Sites that turned it on and saved the setting keep it on (a site that never saved the settings form had no stored value and gets the new default); administrators see a warning on every admin screen and on **WorkOS → Diagnostics** while it is on, and the settings field explains the risk. `WORKOS_ALLOW_PASSWORD_FALLBACK` (or `WORKOS_{ENV}_ALLOW_PASSWORD_FALLBACK`) is now read on every request, locks the settings checkbox, and wins over the stored value. In `workos` and `off` MFA modes, a WordPress-password sign-in is refused (`403 workos_mfa_step_unsupported`) for every user linked to WorkOS, since WorkOS may ask them for a code; sign-ins WorkOS itself accepted (headless, the login button) and application passwords still work. An enabled `?workos=0` login bypass keeps WordPress's password check, under the same guard. The refusal now points to the regular login page. WP-CLI keeps working as the way back in. New helper `WorkOS\Config::is_password_fallback_allowed()`.
- **Password-only sign-ins can't skip MFA** (#88) — in `plugin` mode, `wp-login.php` with `?fallback=1`, `wp_signon()`, headless mode and the login button refuse (`403 workos_mfa_step_unsupported`) a user who has a factor or must use MFA, since they can't ask for a code. Application passwords are exempt. Filter `workos_mfa_allow_password_fallback`.
- **MFA hardening** (#91) — from a security review of the MFA work before release. In `plugin` mode:
  - **Bearer tokens** from other apps on the same WorkOS environment no longer act for users who have or need MFA. REST accepts only tokens whose session signed in on this site (filters `workos_mfa_accept_bearer_token`, `workos_bearer_token_user`).
  - **Your own account**: the admin routes (`PUT /users/{id}/mfa/required`, `POST …/mfa/reset`) and the user-edit tools no longer work on yourself. WordPress grants every user `edit_user` on themselves, so a hijacked session could reset its factors and clear the require flag without a code.
  - **Adding a second authenticator** to an account that has one needs a current code from an existing one (`factor_id`, `code`; `403 workos_mfa_code_required`). This covers the account panel and the legacy `/auth/mfa/totp/enroll` and `/auth/mfa/sms/enroll` routes, which also follow `workos_mfa_can_manage` now.
  - **Wrong codes are capped per account**, 5 per 15 minutes and 30 a day, across sign-ins and the account panel (`429 workos_mfa_too_many_codes`), under a per-account lock so parallel requests can't overspend it.
  - **Sign-in codes**: `/auth/mfa/challenge` and `/auth/mfa/verify` need an `mfa_token`. WorkOS's own `mfa_challenge` is parked like the plugin's, so the browser never holds WorkOS's pending token and can't pair it with a challenge from another account. A code must come from the factor its challenge was made for.
  - **Factors added outside WordPress** (the WorkOS dashboard, another app, before this version) are challenged: the policy reads the user's factors from WorkOS at every sign-in. Factors removed in WorkOS turn the user's MFA off in WordPress to match (activity-log event `mfa.removed_in_workos`, action `workos_mfa_removed_in_workos`, an email to the user); users who must use MFA enroll again.
  - **Re-linking**: a user with MFA is never re-linked to a different WorkOS user by email, whatever the Re-link Protection setting (filter `workos_relink_protected`).
  - **Application passwords** exempt only their own user from the password-only guard, so an XML-RPC `system.multicall` can't borrow one to sign in another user. The guard also follows a default Login Profile set to `always`, for users linked to WorkOS.
  - **A parked sign-in** expires 10 minutes after the first factor however often it's touched, and its stored WorkOS response is encrypted with a key derived from the token. The hosted-AuthKit return URL carries a one-time resume code instead of the token.
  - **Account changes**: adding or removing an authenticator emails the account and signs out its other sessions. An admin reset signs the user out everywhere and revokes their WorkOS session (filter `workos_mfa_notify_user`).
  - **Headless mode** refuses an MFA user before storing their tokens or firing `workos_user_authenticated`.
  - **The admin panel** applies its changes only after the profile saves, and shows a reset WorkOS refused.
  - **Errors** from MFA routes no longer include WorkOS's response body.
- **WordPress password could skip WorkOS MFA** (#85) — on the headless `wp-login.php` path, a WorkOS `mfa_challenge` or `mfa_enrollment` answer was treated like a wrong password, and WordPress's own password check then signed the user in without a second factor. That path now refuses with `403 workos_mfa_step_unsupported`, past WordPress's password handlers too. The login button's form gives the same message instead of WorkOS's raw error, and the AuthKit password route no longer re-syncs the password to WorkOS when only the second factor is missing.

### Fixed

- **MFA challenges from WorkOS never reached the sign-in form** (#85) — WorkOS reports a required second factor as an `mfa_challenge` error, and the sign-in flows only looked for it in a successful response, so users saw WorkOS's error message instead of the code prompt. The challenge is now read from the error, and the profile's factor allowlist applies to it. (`mfa_enrollment` is covered under Added.)
- **MFA challenge, verify and factor delete called endpoints WorkOS doesn't have** (#85) — they went to `/user_management/auth_factors/…` and `/user_management/auth_challenges/…`. Factors enrolled through User Management are MFA API factors, so the calls now go to `/auth/factors/{id}/challenge`, `/auth/challenges/{id}/verify` and `/auth/factors/{id}`. `POST /auth/mfa/totp/enroll` also read the factor from the wrong level of WorkOS's response, so the QR code and secret came back empty. It now reads `authentication_factor` and also returns the `challenge_id` WorkOS creates with it. And a request with an empty body (a challenge with no SMS template) went out as `[]`, which WorkOS rejects with 422 "Validation failed"; empty bodies now go out as `{}`.
- **`enforce = always` refused every MFA sign-in** (#85) — a login profile set to always require MFA rejected the response from a correct code, because that response carries no pending token. `POST /auth/mfa/verify` now marks its result as having passed MFA.
- **Name edits never reached WorkOS** (#75) — first and last name changes made in WordPress were never pushed, and the next sign-in pulled the old name back. Name changes on linked users now go to WorkOS with the email change in one call, including names written straight with `update_user_meta()`. See [`docs/profile-sync.md`](docs/profile-sync.md).
- **Failed profile pushes were recorded as synced** (#78) — when WorkOS refused a profile push (most often an email another WorkOS user holds), the plugin stamped the sync time anyway. It now keeps the error on the user (`_workos_sync_error`), shows it on the user-edit WorkOS panel, logs `profile_push_failed` and fires `workos_profile_push_failed`. The next successful push clears it.
- **New users whose email was already in WorkOS stayed unlinked with no trace** (#71) — WorkOS refuses the create with `email_not_available`, and the plugin only logged it. It now stores the existing WorkOS user as a pending match (`_workos_pending_match`, not a link; Re-link Protection still applies) and fires `workos_user_push_failed` with that WorkOS ID, so a site can tell the customer to sign in with their existing account. The new `workos_push_user_email_verified` filter sets the `email_verified` flag sent on create (default `true`, unchanged).
- **Two requests could link one WorkOS user to two accounts** (#72) — a sign-in and a webhook (or two retries) at the same moment could both pass the "already linked?" check. `link_user()` now checks and writes under a lock on the WorkOS ID (MySQL `GET_LOCK()`, or an options-table row where it isn't available; filter `workos_link_lock_timeout`), so the second request sees the first one's link.
- **Placeholder emails reached WorkOS** (#81) — a linked user moved to a placeholder address (`.fake`, `.invalid`, `.test`, `.example`, `.localhost`, `example.com`/`.net`/`.org`) had it pushed to WorkOS, and a WorkOS user on one got a new WordPress account at sign-in, webhook or directory sync. The push now drops an undeliverable email (other fields still go), and creating a WordPress user from one is refused with `403 workos_undeliverable_email`. Helper and filter `workos_is_deliverable_email()`, and filter `workos_pre_push_profile` to change or skip any profile push.
- **Diagnostics compared against the wrong versions** — the Schema Version check compared the installed schema with a hardcoded 2 instead of the current 4, so it showed "Current: 2" and passed a site stuck at schema 2 or 3. It now uses `Schema::CURRENT_VERSION`. The PHP Version check asked for PHP 8.0, though the plugin supports 7.4; it now asks for 7.4.

## [1.0.13] - 2026-11-22

### Fixed

- **Invalid page language on the full-page sign-in** (#96) — the wp-login.php takeover and `/workos/login/{profile}` escaped the `<html>` language attributes a second time, so the page declared `lang=&quot;en-US&quot;`. Screen readers couldn't tell the page's language (WCAG 3.1.1, axe `html-lang-valid`). It now declares `lang="en-US"`, and attributes added through the `language_attributes` filter reach the `<html>` element intact.

### Added

- **Hook reference** (#98) — [`docs/hooks.md`](docs/hooks.md) lists every action and filter the plugin fires (64 of its own, plus the 2 core hooks it fires), with each hook's arguments, the version it first appeared in and its call sites. It's generated from the source with `bun run docs:hooks`, and CI fails when it falls out of date. Every hook docblock now carries `@since`, and the four call sites that had no docblock got one. The README's Hooks Reference links to it.
- **`composer check`** (#98) — runs PHPCS, PHPStan and the wpunit suite (with the `constants` group in its own pass, as CI does) in one command.

### Changed

- **Node 24** (#54) — `.nvmrc`, `engines` and the README now ask for Node 24 (was 20). The release ZIP's front-end assets are built on the Node version in `.nvmrc`; they used to be built on the runner's default Node.
- **Developer docs** (#98) — `AGENTS.md` gains hook conventions and extension-point guidance, and now gives WordPress 6.2 as the minimum (as the plugin header does) and the current rate-limiter files.

### Removed

- **Unused `brianhenryie/strauss` dev dependency** (#98) — the build runs the pinned Strauss 0.27.3 phar, so the Composer package was never used. Removing it drops 35 dev-only packages from `composer.lock`. Nothing that ships changes.

### Tests

- **Public contract tests** (#97) — `tests/wpunit/PublicContract*Test.php` (group `public-contract`) pin what the Software Portal and other integrators rely on: the signatures of the PHP symbols they call, hook priorities and arguments, meta keys, `sync_existing_user()` error codes, the `workos/v1` routes, query vars and script handles. Signatures are checked for compatibility, so a new trailing optional parameter passes. `bun run check:build-tokens` checks that `build/` still has the ids, classes and CSS variables the Portal uses.
- **PHP 7.4 in CI** (#99) — every PHP file is syntax-checked on PHP 7.4, and the built ZIP is installed and activated on PHP 7.4 with WordPress 6.2 and a few pages are loaded. The wpunit suite still runs on PHP 8.0–8.3, since wp-browser needs PHP 8.
- **TypeScript check on pull requests** (#99) — `tsc --noEmit` now runs in CI.

## [1.0.12] - 2026-11-14

### Fixed

- **Re-owned accounts signed customers in to the emptied account** (#95) — when Support moved a customer to another WordPress user (email and data to the new user, a placeholder email on the old one), the WorkOS link stayed on the old user. The next WorkOS sign-in landed there, and the email update that followed failed silently because the address was taken. When the WorkOS user's email belongs to a WordPress user with no WorkOS link, the sign-in is now refused and the customer is asked to contact support; the `account_split` activity-log event and the `workos_account_split_detected` action record it. The `workos_refuse_split_account` filter (return `false`) restores the old behavior. Accounts whose email holder is linked to another WorkOS user sign in as before.
- **Unlinking left the account signed in** (#95) — `wp workos user unlink`, and re-linking a user to a different WorkOS user, kept its WordPress login sessions, stored tokens and WorkOS session, so a browser signed in through the old link kept the account. Both now end every session the user has and revoke the WorkOS session.
- **Failed profile updates from WorkOS were recorded as synced** (#95) — when WordPress refused a profile from WorkOS (e.g. the email belongs to another user), the plugin still stored the sync time and profile hash, so the change wasn't retried. It now logs a `profile_sync_failed` activity-log event and leaves the profile unsynced, and **Re-sync from WorkOS** reports the error instead of success.

### Added

- **`wp workos user move <from> <to>`** (#95) — moves a WorkOS sign-in from one WordPress user to another: unlinks the old user, ends its sessions and links the new one. `--dry-run` shows the plan. When the WorkOS email differs from the new user's, it asks for `--use-wp-email` or `--keep-workos-email`. See [`docs/identity-linking.md`](docs/identity-linking.md).

## [1.0.11] - 2026-10-28

### Fixed

- **Re-sync left stale WorkOS roles in place** (#93) — **Re-sync from WorkOS** on the Users screen refreshed profile fields only, and **Sync Roles from WorkOS** reapplied the role already stored in WordPress, so a missed role-change webhook couldn't be repaired from WordPress. With an organization configured, both now fetch the user's current membership from WorkOS, store it and apply the mapped WordPress role; Re-sync then refreshes the profile. `wp workos user sync <id> --direction=pull` and `wp workos sync pull` run the same full refresh. A failed request, a missing, inactive or duplicate membership, or an unmapped role is reported as an error: no fallback role is assigned and the user isn't deprovisioned, so review the membership or role mapping before retrying. A successful refresh records the membership's timestamp, so an older webhook delivered afterwards can't roll the role back. Without an organization, Re-sync stays profile-only.
- **Sign-ins without role data reset the role to `member`** (#93) — when a WorkOS sign-in carried no membership role, the plugin stored `member` over the role a refresh or webhook had set. It now keeps the stored role, and falls back to `member` only when there is none.
- **Re-sync lost the Users list's place** (#94) — after **Re-sync from WorkOS**, administrators landed on the unfiltered Users list. They now return to the same search, filters (other plugins' filters included), sorting and page, whether the refresh succeeded or failed. A return address that isn't this site's Users screen falls back to the plain list.
- **Backslashes in sync error notices** (#94) — quotes in a sync error message showed as `\"`.
- **Refused re-link notice for deactivated accounts** (#55) — the notice on the user's profile suggested `wp workos user link <id> <workos_id> --force`, which the CLI refuses for an account deactivated when its WorkOS user was deleted. It now adds `--reactivate` for those accounts, so the command it shows runs.

### Changed

- **Re-sync checks the right to change roles** (#93) — the row and bulk **Re-sync from WorkOS** actions need permission to edit each selected user and, with an organization configured, to promote them, since the role can change. **Sync Roles from WorkOS** always needs both, and an organization.
- **`UserSync::resync_from_workos()` is an instance method** (#93) — it was static. Code that called `UserSync::resync_from_workos( $user_id )` must call it on the shared instance: `workos()->getContainer()->get( \WorkOS\Sync\UserSync::class )->resync_from_workos( $user_id )`. `UserSync::sync_existing_user()` stays static.

## [1.0.10] - 2026-10-14

### Security

- **Deactivated accounts could still sign in** (#48) — an account deprovisioned by WorkOS (`user.deleted`, or the Deprovision Action set to deactivate or demote) carries `_workos_deactivated`, but nothing read it. The account could sign in through WorkOS when a new WorkOS user matched it by email, or with its WordPress password. Every sign-in path now refuses it with `403 workos_user_deactivated`: WordPress passwords (`wp-login.php`, `wp_signon()`), the headless password path, AuthKit and the OAuth callback, and the login button's form. Deprovisioning also ends the account's existing sessions. Filter `workos_user_is_deactivated`.

### Added

- **Re-link Protection** (#46) — when a sign-in, webhook or directory-sync event carried a WorkOS user that wasn't linked yet, the plugin matched the WordPress account by email and linked it, even when that account was already linked to a different WorkOS user. The account silently moved to the new identity, anything keyed on the old one (a license, a subscription, an audit trail) followed it, and nothing recorded that it happened. With protection on, a re-link is refused: the account keeps its link, the sign-in fails with `workos_link_conflict` (409), and the attempt is recorded on the user's profile, in the Activity Log (`link_refused`) and in the debug log. The setting is under **WorkOS → Users → Identity Linking**, per environment, and `WORKOS_RELINK_PROTECTION` / `WORKOS_{ENV}_RELINK_PROTECTION` lock it from `wp-config.php`. New installs start with it on; sites upgrading keep it off until they turn it on, so an update doesn't change who can sign in.
- **Require Linked Identity** (#47) — an optional gate for signed-in users with no linked WorkOS user (the identity push failed at registration, or the account predates the plugin). Such an account browsed and called every endpoint while anything keyed on the WorkOS identity quietly skipped it. With the gate on, pages and wp-admin show a standalone "Connect your account" page (403); REST returns `403 workos_identity_required` before the route runs, except the sign-in routes (`workos/v1/auth`); admin-ajax returns the same error, except `heartbeat`. WooCommerce's order-received and order-pay pages stay reachable, so a customer whose account couldn't be linked at checkout still sees their order. The page and the error name the account's email, since signing in with a different address creates a second account. **Connect account** signs the session out and sends the user through WorkOS sign-in back to the page they asked for. Users who can `manage_options` are exempt. It's offered only while Re-link Protection is on, and `WORKOS_REQUIRE_LINKED_IDENTITY` / `WORKOS_{ENV}_REQUIRE_LINKED_IDENTITY` lock it.
- **Email verification during password sign-in** (#51) — an account whose email WorkOS hasn't verified can now finish a password sign-in with the code WorkOS emails, and ask for a new one. The sign-in form used to show `email_verification_required` as an error with nowhere to enter the code. New endpoints `POST /wp-json/workos/v1/auth/email-verification/verify` and `/resend`. Guessing is capped per pending token, and resends share the sign-in code's send limits.
- **Role check on request or on a schedule** (#49) — **WorkOS → Users → Role Mapping** shows the result of the last role check, when it ran, a **View affected users** link and a **Check now** button. With Action Scheduler available, the check runs in the background, 1,000 members per action, and a **Check roles automatically** setting (off, hourly, daily) appears.
- **`wp workos user link --force`** (#46) — the explicit way to move an account to a different WorkOS user. It asks for confirmation, refuses when the WorkOS user is already linked to another account, and clears the refusal notice. An account deactivated because its WorkOS user was deleted also needs `--reactivate`, which clears the deactivation.
- **Hooks** (#45, #46, #47, #48, #49) — actions `workos_user_linked`, `workos_user_link_refused` and `workos_org_membership_changed`; filters `workos_user_is_deactivated`, `workos_webhook_seen_ttl`, `workos_relink_protection_enabled`, `workos_require_linked_identity`, `workos_identity_gate_exempt`, `workos_identity_gate_allow_request`, `workos_identity_gate_allow_rest_route`, `workos_identity_gate_ajax_actions`, `workos_identity_gate_heading`, `workos_identity_gate_message` and `workos_role_sync_check_batch_size`. See [`docs/identity-linking.md`](docs/identity-linking.md).

### Changed

- **Users screens read a stored role check** (#49) — the WP-Admin users screen, its **Out of sync** view and the WorkOS → Users tab each checked every organization member's role on every load, two queries per member. On a site with 25,000 members that was about 50,000 queries and 17 seconds with an empty object cache, 2.8 seconds with a warm one. They now read the stored result of the last check: under 450 ms empty, under 200 ms warm. The check itself is batched (one query per 1,000 members, about 270 ms for 25,000) and is kept current as roles and memberships change. The **Out of sync** view appears once a check has run.
- **WorkOS user lookups use an indexed table** (#50) — finding the WordPress user behind a WorkOS user ID scanned the unindexed `_workos_user_id` meta: about 40 ms per lookup on a site with 25,000 linked users, on every sign-in, webhook and WorkOS → Users row. A new `{base_prefix}workos_user_links` table (database schema v4, filled from the existing meta on upgrade) brings that under 1 ms. The meta stays the source of truth, and uninstall drops the table.
- **Every link goes through `UserSync::link_user()`** (#46) — onboarding no longer writes `_workos_user_id` directly, and each caller passes a source (`login`, `webhook`, `directory_sync`, `cli_link` and so on) for logs and hooks. `link_user()` now returns `bool`; callers that ignored the return value are unaffected.
- **`lucatume/di52` 4.1.0** (#44) — the bundled dependency-injection container moves from 4.0.1 to 4.1.0, which only adds `Container::mergeArrayVar()`, and `composer.lock` is back in sync with it.

### Fixed

- **Webhooks from WorkOS never verified** (#45) — WorkOS signs each delivery with a millisecond timestamp, and the plugin compared it with the current time in seconds, so every real delivery fell outside the 5-minute tolerance and got `401 workos_invalid_signature`. Sites with a webhook secret configured have been dropping every WorkOS event. Millisecond timestamps are now accepted, and seconds still are. After the update, WorkOS events apply again, including any retries still pending.
- **Retried and late webhook events** (#45) — with deliveries verifying again, WorkOS retries can repeat an event or deliver an older one after a newer one. A repeated event ID is acknowledged and runs no handlers (IDs are remembered for 3 days, filter `workos_webhook_seen_ttl`). `user.updated`, `dsync.user.updated` and `organization_membership.updated` skip a payload that isn't newer than the last one applied, so a late event can't roll a profile or role back.
- **Membership roles sent as objects** (#45) — WorkOS sends membership roles as `{"slug": "admin"}`. The membership handlers passed the object where a slug was expected: a `TypeError` in role mapping, and `Array` stored as the role by `organization_membership.created`.
- **Password fallback dropped the password** (#48) — `wp-login.php?fallback=1` showed the classic form, but the form posted to a bare `wp-login.php`, which sent the visitor back to the WorkOS sign-in without checking the password. The `?workos=0` bypass had the same gap. The form now keeps the opt-in on its POST.
- **WorkOS → Users action buttons** (#52) — **Open in WorkOS**, **Send password reset** and **Change email** sat flush against each other. They now have a gap and wrap cleanly on narrow screens.

## [1.0.9] - 2026-08-05

### Security

- **Unlimited verification emails from the sign-in endpoint** (#39) — an account that signed up and abandoned email verification left a working credential behind, and replaying it against `POST /wp-json/workos/v1/auth/password/authenticate` made WorkOS mail a fresh verification code every time. The only bound was 5 per minute against the requester, which is sustainable indefinitely, and the transient counter behind it was non-atomic so a concurrent burst passed straight through. Email sends are now charged against the recipient across layered windows: 3 per 5 minutes, 5 per hour, and 10 per 8 hours. The sign-in path reserves a slot before calling WorkOS and refunds it when the response shows nothing was sent, so a failed password or a completed login costs the recipient nothing. Magic-code send and password-reset start share one recipient bucket, so rotating between endpoints buys no extra mail.
- **Activity log recorded forgeable IP addresses** (#40) — the log read forwarded-for headers without checking that the request had actually passed through a proxy, and took the left-most entry, which is the portion a client writes. Any caller could attribute their own actions to an address of their choosing, which made the log unusable as evidence for the thing it exists to record. The address the webserver saw is now the default, and it cannot be forged.

### Added

- **`WORKOS_CLIENT_IP_HEADER` constant** (#40) — names the proxy header to trust on sites behind a CDN. Setting it is a deliberate assertion that the origin accepts nothing but proxied traffic, because an origin reachable directly makes the header attacker-controlled again.

### Changed

- **Rate limits count the mailbox, not the string as typed** (#41) — `alice@gmail.com`, `alice+1@gmail.com`, and `a.l.i.c.e@gmail.com` each earned a separate allowance against a single inbox, which was enough to type past the cap. Anything whose effect is mail now counts the mailbox an address lands in. Rewrites apply per provider rather than universally: merging two real mailboxes would let either starve the other, and `business+brian@corp.com` is routinely its own mailbox with its own owner. The address sent to WorkOS is untouched; the reduced form is only ever a counter key, never a destination.
- **Guessing limits still count the address exactly as typed** (#41) — WorkOS keys accounts on the exact string, so `alice@` and `alice+work@` can both exist with separate passwords. Merging them would let an attacker on one lock out the other, so password and code attempts keep the literal address as their subject.
- **One answer to "who is calling"** (#40) — rate limiting, the activity log, and the audit log each had their own IP resolution and could name three different callers for one request. They now share one implementation.
- **Rate limiting moved into its own domain** (#39) — a single-window interface with transient and object-cache implementations, plus a wrapper that stacks windows into a policy. Previously this lived inside the AuthKit package while being used across the plugin.

### Removed

- **`change_email_rate_limit_*` options** (#39) — the change-email flow now uses the shared tiered limiter. Sites that set these will lose them; the layered send policy replaces them.

### Fixed

- **Concurrent-burst bypass on rate limits** (#39) — sites with a persistent object cache now get atomic counters. Sites without one keep the read-modify-write path, which the longer window tiers bound.
- **Magic-code verify accepted malformed addresses** (#41) — it took any non-empty string; it now rejects addresses that are not valid.

## [1.0.8] - 2026-06-30

### Added

- **Change email from the WorkOS Users page** (#33) — adds a "Change email" action to the WorkOS → Users admin page, alongside "Open in WorkOS" and "Send password reset". When a privileged user (`edit_users`) changes *another* account's email it now commits immediately, skipping the emailed verification step that self-service still uses; the admin path also skips rate limiting, sends no notification, surfaces real conflicts, and logs `email_change.admin_changed`. Removes the now-unused `change_email_admin_bypass_verification` option.

### Fixed

- **500 in admin password-reset when `profile` is empty** (#33) — an empty `profile` (the common case) fataled the endpoint instead of resolving to the default login profile. The `profile` sanitize callback no longer hands the request object back as the sanitized value.

## [1.0.7] - 2026-06-23

### Fixed

- **Active environment no longer reverts on settings save** (#34) — saving WorkOS settings no longer resets `workos_active_environment` to `staging` when the active environment field is absent from the form. The sanitizer now preserves the current active environment, including legacy `workos_global['active_environment']` fallback state.

## [1.0.6] - 2026-06-11

### Added

- **Change email (WorkOS-verified, conflict-guarded)** (#22) — self-service and admin-triggered email-change flow.
  - Self-service `[workos:change-email]` shortcode.
  - Admin "Change email" row action under the **WorkOS column** on `wp-admin/users.php`; "Change Email" panel on the user-edit / profile screen.
  - WP-side verification: hashed (HMAC-SHA256 + `wp_salt('auth')`) confirm + cancel tokens stored as `_workos_pending_email_change` user_meta, validated with `hash_equals`, single-use, expiry-bounded. (WorkOS's `email_verification` endpoints can't verify a *pending* address.)
  - Three new REST endpoints: `POST /workos/v1/users/{id}/email-change` (initiate, capability-gated, per-IP + per-user rate-limited, enumeration-safe conflict response), `…/email-change/confirm` (race re-checked, transient-guarded WorkOS + WP commit, rollback on partial failure), `…/email-change/cancel` (cancel-token or `edit_user` cap).
  - Configurable conflict policy: `block` (default), `allow_orphan` (gated by `_workos_user_id`, posts, comments, last-login window), `merge_request` (rejects today, fires `workos_change_email_merge_requested` for the future merge feature).
  - `wp_mail()`-backed verification, old-address cancel-link notice (opt-out via `change_email_notify_old_address`), and post-commit confirmation. Templates under `templates/change-email/` and overridable from a theme.
  - Frontend confirm route under a configurable path (default `/workos/change-email/`, settable via `change_email_confirm_path`).
  - UserSync race guard: `_workos_email_change_in_progress_<user_id>` transient short-circuits `handle_user_updated()` while the confirm handler is mid-commit.
  - 8 new filters (`workos_change_email_enabled`, `…/conflict_policy`, `…/token_lifetime`, `…/can_initiate`, `…/notify_old_address`, `…/orphan_max_inactive_days`, plus `workos_email_subject|body|headers`) and 5 actions (`…/initiated`, `…/confirmed`, `…/cancelled`, `…/conflict_detected`, `…/merge_requested`).
  - 7 new activity-log event types: `email_change.initiated|confirmed|cancelled|expired|conflict_blocked|commit_failed|admin_bypass`.
  - 40 new WPUnit tests across 6 suites under `tests/wpunit/ChangeEmail*Test.php`.
  - See [`docs/change-email.md`](docs/change-email.md).
- **Per-form magic-code registration toggles** ([CONS-350](https://linear.app/nexcess/issue/CONS-350)) (#25) — two independent per-environment checkboxes on the WorkOS settings page gate whether an unknown email signing in with a magic code provisions a new account.
  - **Email Code Registration** controls the default sign-in form (`/login/`); **Legacy Email Code Registration** controls the legacy form (`/login/legacy/`). The legacy profile slug (`legacy` by default) is filterable via `workos_legacy_profile_slug` and resolved from the `$profile` that `BaseEndpoint::resolve_profile()` already produces.
  - When a form's toggle is off, `POST /auth/magic/send` skips the WorkOS call for unknown addresses and still returns `200 ok: true`, and `POST /auth/magic/verify` early-returns a generic `400 workos_authkit_invalid_code` instead of proceeding to `LoginCompleter`/`UserSync` — closing the account-enumeration leak where `send` previously returned `404 workos_authkit_no_account`.
  - New options `allow_magic_code_registration` and `allow_legacy_magic_code_registration` (both default `true`, preserving historical behavior). `render_checkbox()` now honors a `default` key so the boxes render checked before first save.

### Fixed

- **WorkOS → Users settings would not save** — the "Sync Roles to
  WorkOS" button rendered its own `<form>` inside the Settings API
  `<form action="options.php">`. Browsers don't allow nested forms:
  the inner `</form>` closed the outer settings form early, and since
  Role Mapping is the last section, the "Save Settings" submit button
  was left outside the form. Clicking Save did nothing and no changes
  (logout redirects, deprovision action, role map, etc.) persisted.
  The sync form is now deferred to `admin_footer` (body level, like
  the Create Organization modal) and its button is wired back via the
  HTML5 `form="workos-role-sync-form"` attribute, so the settings form
  stays intact and saves normally.
- **Username generation could exhaust memory and block provisioning**
  ([CONS-513](https://linear.app/nexcess/issue/CONS-513)) (#27) — when a
  popular email local part (e.g. `info@`) already had a deep `info_1`,
  `info_2`, … collision chain, `generate_username()` probed it one
  `username_exists()` call at a time, hydrating a `WP_User` into the
  object cache per probe until the request OOM'd — so those users could
  log in via WorkOS but never got a WordPress account. Collisions are
  now resolved with a suffix derived from `sha256( email )` (e.g.
  `info_48f25`), which is unique by construction: at most 2 lookups
  regardless of chain depth, and the same email always derives the same
  username, so crash retries and replayed webhooks converge instead of
  minting new names. Existing accounts keep their current usernames.

## [1.0.5] - 2026-05-18

### Added

- **WorkOS → Users admin page** ([CONS-273](https://linear.app/nexcess/issue/CONS-273/re-enable-workos-emails-for-affected-portal-users))
  — new submenu under WorkOS that mounts a paginated, searchable React
  list of WorkOS users for the active environment. Each row exposes an
  "Open in WorkOS" deep-link that takes the admin straight to the user's
  Dashboard page (`https://dashboard.workos.com/{env}/users/{id}/details`),
  where the per-user "Re-enable email" action lives. Gated by
  `manage_options`. Backed by `GET /wp-json/workos/v1/admin/users`, which
  proxies `Api\Client::list_users()` with sanitized `limit` (1..100),
  cursor (`after`/`before`), `email` substring, and `organization_id`
  pass-through, and enriches each user record with a server-computed
  `dashboard_url` so the React side doesn't reconstruct it.

  **Why list-only:** WorkOS exposes the "Re-enable email" action only
  through the Dashboard — there is no public REST endpoint or webhook
  event for email suppression / bounce state as of this release
  (verified against the WorkOS API reference, the User schema, the
  Events catalogue, and the public workos-node / -python / -ruby / -go
  SDK sources). This page builds the foundation; once WorkOS ships an
  API, a row + bulk action can be wired in without reworking the UI.
- **Admin-triggered WorkOS password reset** (#21, [CONS-287](https://linear.app/nexcess/issue/CONS-287/reset-password-redirects-users-to-kadence-central))
  — A privileged WP user can now send a WorkOS password-reset email
  on behalf of any linked user via
  `POST /wp-json/workos/v1/admin/users/{id}/password-reset`. The
  endpoint is gated by `edit_user($id)` (so the same route also
  covers self-service from the shortcode), rate-limited per-IP and
  per-target, and writes a `password_reset.admin_sent` event to the
  activity log. Triggered from three surfaces: a `Send password
  reset` row action under the WorkOS column on
  `wp-admin/users.php` (next to "View in WorkOS" and "Re-sync", so
  all WorkOS-specific per-row actions cluster together via the
  new `workos_user_list_column_actions` filter), a `Password
  Reset` panel on the user-edit screen, and a
  `[workos:password-reset]` shortcode that toggles between
  admin-of-other (`user="…"`) and self-service modes based on its
  attributes. Companion `redirect_url` parameter threads through
  every layer: the value is validated same-host against
  `home_url()`, baked into the URL handed to WorkOS for the email,
  and passed back to the React shell so the user lands on the
  chosen page after a successful reset. Fixes the long-standing
  CONS-287 ("reset password redirects users to Kadence Central")
  where the post-reset URL was unconfigurable.
- **In-site React reset page** — reset emails now point at
  `/workos/login/{profile}?token=…&redirect_to=…` instead of
  `wp-login.php`. The existing AuthKit `ResetConfirm` step picks the
  token off the URL and navigates the user to the validated redirect
  on success. The old `wp-login.php?workos_action=reset-password`
  URL still resolves cleanly via `LoginTakeover`, so any reset
  emails already in users' inboxes continue to work.
- **Password strength + confirmation on reset** — the
  `ResetConfirm` step now requires the user to enter the new
  password twice and runs it through WordPress's
  `wp.passwordStrength.meter` (zxcvbn-backed) in real time. The
  submit button stays disabled until the two fields match and the
  score reaches `Strong` (zxcvbn ≥ 3). Site name and common words
  are passed as the zxcvbn disallowed list so they lose strength
  points. The `password-strength-meter` script is wired in as a
  dependency of the AuthKit bundle by `Renderer::enqueue()`; when
  zxcvbn is still loading the meter reports "Checking strength…"
  rather than gating on a transient.
- **Skeleton placeholders on every AuthKit surface** — wp-login.php
  takeover, `/workos/login/{profile}`, and `[workos:login]` shortcode
  now paint a card-shaped skeleton with shimmering placeholder rows
  the moment the page lands, instead of a blank gap while the React
  bundle downloads and `client.bootstrap()` resolves. The skeleton
  comes from two places that mirror each other shape-for-shape: PHP
  embeds it inside the mount `<div>` so it's visible from first paint
  (Renderer emits 1-input or 2-input variants based on context —
  reset_confirm gets two, pick gets one with no footer); React's new
  `FlowSkeleton` ui component takes over from the `booted=false`
  branch in App.tsx during the bootstrap RTT. Heights match the
  hydrated form exactly (heading 24px, subheading 20px, label 16px,
  input 44px, button 40px) so the swap is a flicker, not a layout
  jump. Shimmer animates only `background-position` (no transforms,
  no opacity) and is disabled under `prefers-reduced-motion`.
- **Password mirror to the WP user on reset** — when a WorkOS reset
  succeeds and the WorkOS user is linked to a WP user (via
  `_workos_user_id` meta), the plugin now also runs
  `wp_set_password()` on the linked WP user with the new plaintext.
  Keeps the WordPress password fallback paths (`?fallback=1` on
  wp-login.php, the `wp_authenticate` filter, REST app passwords) in
  sync with what the user just typed in the React shell — without it
  the old WP password would silently keep working after the WorkOS
  rotation. Best-effort: unlinked users no-op cleanly; a write
  failure never fails the reset response.
- **Auto-login after password reset** — new per-profile toggle
  `auto_login_after_reset` (default: on). When enabled, a
  successful reset_confirm authenticates the user with the new
  password, runs it through the same `LoginCompleter` the rest of
  the auth surfaces use (so MFA, organization selection, and the
  entitlement gate all behave the same as a regular sign-in), sets
  the WP auth cookie, and sends them to the validated post-reset
  redirect. If MFA is required the React shell hands off to the
  existing `mfa` step. With the toggle off the prior behaviour is
  preserved — the user lands on the "Password reset / Continue to
  sign in" card. Surfaced in the Login Profile editor under
  "Flows".

## [1.0.4] - 2026-05-14

### Fixed

- **Logged-out screen leaks classic wp-login** (#18) — both
  `LoginTakeover::should_takeover()` and
  `Login::maybe_redirect_to_authkit()` short-circuited on
  `?loggedout=true`, so the native "you have been logged out" screen
  rendered with the wp-login username/password field. Legacy
  customers misread that as a still-working classic sign-in and kept
  trying to use it even though their credentials live in WorkOS. The
  bypasses are removed; with a `custom_path`-equipped default
  profile, `/wp/wp-login.php?loggedout=true` now 302s to
  `/login/?loggedout=true` via the existing `redirect_to_custom_path`
  forwarder. The `?fallback=1`, `?workos=0`, and
  `action=logout|lostpassword|rp|...` bypasses are unchanged.
- **Password reset URLs HTML-encoded in WorkOS emails** (#17) —
  `wp_login_url()` runs through the `login_url` / `home_url` filters;
  a host-side filter piped it through `esc_url()`, encoding `&` →
  `&amp;`. WorkOS emailed the URL verbatim, so reset links arrived
  as `?workos_action=…&amp;profile=…&amp;token=…` and broke. The
  plugin now decodes HTML entities in `build_password_reset_url()`
  before POSTing to WorkOS. A regression wpunit test fails without
  the fix.
- **Infinite login redirect loops** (#15) — auth redirects now send
  no-cache / no-store headers so a cached redirect response cannot
  trap the browser in a redirect cycle when the user navigates back
  to a previously visited URL.
- **Unchecking auth methods or MFA factors did not persist** (#14) —
  `update_profile` in `Admin/LoginProfiles/RestApi.php` ran
  `array_replace_recursive($existing, $params)` so partial PUTs only
  needed to send touched fields. For numerically-indexed lists that
  function merges by key and never removes entries that exist in the
  base but are absent from the override, so unchecking `oauth_google`
  on a profile with `['password', 'magic_code', 'oauth_google']` left
  `oauth_google` at index 2 of the merged result. After the merge,
  `methods` and `mfa.factors` are now explicitly overwritten from the
  incoming payload when the client sent them — `array_key_exists()`
  is used (not `isset()`) so an empty array (uncheck-everything save)
  is honored. Scalars and associative branches like `signup`,
  `branding`, and the `mfa` envelope itself were unaffected.

### Tests

- Adds two cases in `AuthKitLoginProfilesRestApiTest`:
  `test_update_methods_payload_replaces_existing` and
  `test_update_mfa_factors_payload_replaces_existing` — start with
  multiple values, PUT with fewer, assert dropped values are gone in
  both the response and a fresh repository read; the second also
  asserts the sibling `mfa.enforce` survives the partial merge.
- Adds a wpunit regression covering HTML-entity decoding in
  `build_password_reset_url()`.

## [1.0.3] - 2026-05-12

### Fixed

- **`organization_selection_required` recovery** — AuthKit login flows
  (magic code, password, MFA verify, invitation accept) now recover
  transparently when WorkOS responds with the
  `organization_selection_required` error. `LoginCompleter::complete()`
  accepts the WP_Error directly, looks up the Profile's pinned
  `organization_id` (falling back to `Config::get_organization_id()`),
  and re-authenticates via the
  `urn:workos:oauth:grant-type:organization-selection` grant. Users no
  longer see the WorkOS-side "The user must choose an organization to
  finish their authentication." message when their Login Profile has
  an org pinned.
- **Auto-enroll for legacy users** — when the pinned org is missing
  from WorkOS's candidate list AND a matching local WP user already
  exists, the plugin self-heals by creating the WorkOS organization
  membership (`POST /user_management/organization_memberships`) and
  retrying the org-selection grant. The flow strictly requires the
  authenticated `user_id` to be present in the WorkOS error body — if
  it's absent (or no matching WP user exists), the request is rejected
  with `workos_authkit_pinned_org_mismatch` instead of guessing via an
  email lookup that can collide on shared addresses. Successful
  enrollments and `entity_already_exists` short-circuits are logged
  via `workos_log()` so prod incidents have a breadcrumb.
- **OAuth callback shares the recovery** — `/workos/callback`
  (`Login::handle_callback`) now routes the `authenticate_with_code`
  result through `LoginCompleter::complete()`, so it gets the same
  `organization_selection_required` recovery, MFA gating, and
  post-login bookkeeping as the AuthKit REST endpoints. Legacy
  AuthKit-redirect callbacks (no profile slug in `state`) pass the
  new `$honor_profile_redirect = false` flag so the state-supplied
  `redirect_to` still wins — the default profile's
  `post_login_redirect` will not silently override it for that flow.

### Tests

- Adds `AuthKitLoginCompleterOrgSelectionTest` (9 wpunit cases)
  covering the recovery branches: silent retry when the pinned org is
  in the candidate list, self-heal via membership creation for
  pre-existing WP users, idempotent `entity_already_exists` handling,
  refusal when the error body omits `user_id`, refusal when no
  matching WP user exists, the no-pinned-org bail, the legacy
  `$honor_profile_redirect = false` contract, the default
  profile-wins contract, and pass-through of unrelated WorkOS errors.
  Plus a Client-level case asserting the new
  `authenticate_with_organization_selection` grant body.

## [1.0.2] - 2026-05-11

### Added

- **WordPress password fallback** — when WorkOS rejects a password, the
  auth endpoint can now retry against `wp_authenticate()` to cover users
  whose passwords were never synced to WorkOS (e.g. accounts that existed
  before the plugin was installed). On success the WP user is linked /
  synced to WorkOS and, by default, the password is written through to
  WorkOS so future logins authenticate directly. A new
  **Require Email Confirmation on Fallback** setting (option
  `wp_password_fallback_email_confirmation`) switches the post-fallback
  step to a magic-code email instead of syncing the plaintext password.
  Gated by the existing `allow_password_fallback` setting (default on).
- **wp-config.php constant seeder** — defining `WORKOS_*` (or
  env-scoped `WORKOS_{PRODUCTION|STAGING}_*`) constants in `wp-config.php`
  now seeds the corresponding settings into the database on boot, so the
  admin UI reflects them and runtime reads stay on the existing options
  layer. Covers string credentials (`WORKOS_CLIENT_ID`, `WORKOS_API_KEY`,
  …), the new boolean toggles (`WORKOS_ALLOW_PASSWORD_FALLBACK`,
  `WORKOS_WP_PASSWORD_FALLBACK_EMAIL_CONFIRMATION`), and array values
  (`WORKOS_REDIRECT_URLS`). Skipped via a stored hash check
  (`workos_constants_hash` option) when nothing has changed — steady-state
  cost is one autoloaded `get_option()` call per request.

### Fixed

- **REST nonce header** — auth endpoints under `/wp-json/workos/v1/auth/*`
  now read the nonce from `X-WorkOS-Nonce` instead of `X-WP-Nonce`. The
  prior name collided with the header WP core and other plugins consume,
  which could cause the wrong nonce to be validated when multiple
  scripts attached to the same request. The bundled React shell sends
  the new header automatically; external clients calling these endpoints
  directly need to update their header name.

### Tests

- Adds `ConfigSyncConstantsTest` (11 wpunit cases) covering the new
  constant seeder: string / bool / array maps, env-specific override
  precedence, empty-string skip, the hash short-circuit, and the
  trailing in-memory cache reset. The fixture defines `WORKOS_*`
  constants in `setUp()`; because PHP cannot undefine a constant and
  Codeception 5 ignores PHPUnit's process-isolation directives, the
  class is tagged `@group constants` and CI now runs it as a dedicated
  `codecept run` invocation. Default `slic run wpunit` skips the group.

## [1.0.1] - 2026-05-01

### Added

- Organization tab — manual **Refresh** button next to the organization
  dropdown that re-fetches the WorkOS organization list on demand via the
  admin REST endpoint (`GET /workos/v1/admin/profiles/organizations?refresh=1`),
  bypassing the 5-minute transient cache. The dropdown is visually blocked
  with a spinner while the request is in flight; the previously selected
  organization is preserved across the refresh when it still exists.
- `?refresh` query parameter on
  `GET /wp-json/workos/v1/admin/profiles/organizations` — drops the shared
  `workos_organizations_cache_{env}` transient before fetching from WorkOS.

### Fixed

- Organization tab — fix "Save Settings" being blocked by an invalid hidden
  form control (`org_name`). The Create Organization Thickbox modal is now
  rendered at `admin_footer` so its inner `<form>` no longer nests inside
  the outer settings form, preventing HTML5 constraint validation on the
  hidden required field from aborting the parent form's submission.
- Active environment — `workos_active_environment` is now the single source
  of truth for the active environment. The admin Settings UI wrote the
  user's selection to a standalone option while the runtime auth flow read
  from `workos_global['active_environment']`, so picking "Production"
  saved successfully but the runtime kept loading staging credentials and
  redirecting users to the staging AuthKit. `Config::get_active_environment()`
  / `set_active_environment()` now read and write the standalone option,
  with a one-time migration (db_version 2 → 3) that copies any legacy
  value out of `workos_global` and unsets it.

## [1.0.0] - 2026-04-23

### Added

#### Custom AuthKit — WordPress-hosted login experience

A React login shell mounted inside WordPress, replacing the redirect to
WorkOS's hosted AuthKit page for first-factor methods that don't
inherently require one. All WorkOS API calls stay server-side; the
browser only ever talks to `/wp-json/workos/v1/auth/*`.

- **Login Profiles** — new `workos_login_profile` CPT + React admin
  editor at WorkOS → Login Profiles. Each profile picks enabled sign-in
  methods, pins an organization server-side, toggles signup /
  invitation / password-reset flows, configures MFA policy and factor
  allowlist, and carries branding (logo, primary color, headings).
  Reserved `default` profile drives wp-login.php takeover.
- **wp-login.php takeover** — `action=login` renders the React shell.
  `logout`, `register`, `lostpassword`, `resetpass`, `confirmaction`,
  `postpass`, `?fallback=1`, `?workos=0` still pass through to WP
  defaults.
- **Entry points** — `[workos:login]` shortcode and
  `/workos/login/{profile}` rewrite both render the same shell.
- **Profile routing rules** — ordered `redirect_to` glob /
  `referrer_host` / `user_role` matchers pick which profile applies to
  a request; first match wins, falls back to the `default` profile.
- **Sign-in methods** — email + password, magic code, social OAuth
  (Google, Microsoft, GitHub, Apple), passkey. Legacy AuthKit redirect
  mode remains per-profile selectable for SSO (SAML/OIDC).
- **Self-serve sign-up** — in-app account creation + email code
  verification, gated by `signup.enabled` on the profile.
- **Invitation acceptance** — clicking a WorkOS invitation email lands
  in the React shell, which consumes the token atomically via WorkOS's
  invitation-token grant (caller cannot substitute email or force
  verified state).
- **In-app password reset** — request + confirm handled by the React
  shell; reset links route to `/wp-login.php?workos_action=reset-password`
  which the takeover hands to the confirm step.
- **MFA** — TOTP + SMS + WebAuthn/passkey. Factor enrollment,
  challenge, and verify are all in-app. Profile `mfa.enforce=always`
  rejects single-step logins; `mfa.factors[]` allowlist is applied at
  challenge time.
- **WorkOS Radar** integration — browser SDK produces an action token
  on sensitive interactions; the token rides along as
  `X-WorkOS-Radar-Action-Token` on every server-side auth call, so
  WorkOS can score risk equivalently to the hosted AuthKit.
- **Public REST surface** at `/wp-json/workos/v1/auth/*`:
  `password/{authenticate,reset/start,reset/confirm}`,
  `magic/{send,verify}`, `signup/{create,verify}`,
  `invitation/{token,accept}`, `oauth/authorize-url`,
  `mfa/{challenge,verify,factors,totp/enroll,sms/enroll,factor/delete}`,
  `session/{refresh,logout}`, `nonce`. Every mutation is guarded by a
  profile-scoped WP nonce + per-IP and per-email rate limits.
- **Admin REST** at `/wp-json/workos/v1/admin/profiles` (gated by
  `manage_options`) — full CRUD for Login Profiles consumed by the
  React admin editor. Adds a sibling
  `GET /admin/profiles/organizations` endpoint that returns the
  active environment's WorkOS organizations (reusing the same
  `workos_organizations_cache_{env}` transient as the settings page)
  so the editor can present a searchable organization picker instead
  of asking admins to paste `org_01…` IDs by hand.
- **Pinned-organization picker** in the Login Profile editor — a
  select populated from WorkOS with a "Custom ID…" escape hatch for
  orgs that aren't in the fetched list (legacy or paginated-out
  records keep working). Falls back to a plain text input if WorkOS
  is unconfigured or the API is unreachable. The Login Profiles list
  now shows organization names instead of raw IDs.
- **Per-profile custom paths** — non-default profiles can declare an
  arbitrary URL path (`/members`, `/team/login`, …) on top of the
  canonical `/workos/login/{slug}` rewrite. `FrontendRoute` registers
  one `add_rewrite_rule` per non-empty `custom_path` and triggers a
  single soft `flush_rewrite_rules( false )` only when the set
  changes (signature stored in the `workos_custom_paths_signature`
  option). Reserved segments (`wp-admin`, `wp-includes`, `workos`,
  `login`, …) and shape-unsafe input are rejected at save time.
- **Logo modes** — `branding.logo_mode` accepts `default`, `custom`,
  or `none`. The render-time fallback chain is per-profile attachment
  (`custom`) → WordPress Site Icon → bundled core
  `admin_url('images/wordpress-logo.svg')` (`default`) → no logo
  rendered (`none`). Legacy rows that stored only an attachment id
  lazy-upgrade to `custom` on first read; the editor exposes a
  three-way toggle so admins can hide the logo, opt back into the
  fallback chain, or pick a custom image.
- **WP-admin color palette presets** — the primary-color picker in
  the Login Profile editor defaults its swatches to the WordPress
  admin color scheme so new profiles match standard WP look out of
  the box without hand-picking hex values.
- **Embed & URLs section in the Login Profile editor** — copyable
  `<input>` fields for the canonical `/workos/login/{slug}` URL, the
  optional custom-path URL, and the `[workos:login profile="…"]`
  shortcode. `Profile::to_editor_array()` exposes `login_url` and
  `custom_url` server-side so subdir installs render the correct
  values without client-side stitching.
- **`workos.authkit.belowCard` SlotFill slot** — tenth slot, renders
  outside the login card (full-width, below the form). The default
  fill emits the standard wp-login.php "Lost your password?" /
  "← Go to {Site}" links so the takeover matches core out of the
  box; a registered Fill replaces the default when present. See
  `docs/extending-the-login-ui.md` for the full slot inventory.
- **`workos_login_profile_deleted` action** — fires from
  `ProfileRepository::delete()` after a profile is removed via the
  admin REST API. Mirrors `workos_login_profile_saved` and is what
  `FrontendRoute` listens to in order to invalidate its custom-path
  signature.
- **Default-profile wp-login.php redirect** — when the reserved
  `default` profile owns a non-empty `custom_path`, hitting
  `/wp-login.php?action=login` now 302s to `home_url('/' . $custom_path . '/')`
  with every inbound `$_GET` arg preserved (so `redirect_to`,
  `interim-login`, `reauth`, `instance`, `wp_lang`, etc. survive the
  bounce). Existing escape hatches (`?loggedout`, `?fallback=1`,
  `LoginBypass`, non-`login` actions) short-circuit before the
  redirect. `RESERVED_PATHS` dropped `login` and `admin` so the
  obvious clean-URL choices are usable.
- **Custom-path toggle UX** — the editor hides the Custom Path text
  field behind a "Use a custom URL path" checkbox; flipping it off
  clears the stored value. Available on every profile, default
  included.
- **Already-signed-in guard** — visitors who hit
  `/wp-login.php?action=login`, `/workos/login/{slug}`, or any custom
  path while logged in are 302'd straight to their post-login
  destination through the new `Auth\AuthKit\LoginRedirector` helper
  (precedence: profile `post_login_redirect` → validated
  `redirect_to` → `admin_url()`). The `[workos:login]` shortcode
  can't redirect mid-content, so it renders an inline
  "You're already signed in as {name}. [Continue]" notice pointing
  at the same destination.
- **`forward_query_args` per-profile toggle** (default `false`) —
  appends inbound query args (`utm_*`, `ref`, custom params) to the
  post-login destination URL. WP / plugin internals (`redirect_to`,
  `_wpnonce`, `interim-login`, `loggedout`, `reauth`, `instance`,
  `wp_lang`, `action`, `fallback`, anything starting with `workos_`)
  are always stripped. Server-side via `LoginRedirector`, client-side
  via `src/js/authkit/redirect.ts` `forwardQueryArgs()` (same
  allowlist mirrored on both ends). Surfaces in the editor as a
  checkbox under "Redirect after login".

#### Browser internationalization

- Every user-facing string in the React/TS/JS bundles (AuthKit shell,
  Login Profile editor, onboarding, role mapping, redirect URLs,
  login button block + frontend) now goes through
  `@wordpress/i18n`'s `__`/`_n`/`sprintf` with the
  `integration-workos` text domain. Every enqueued script calls
  `wp_set_script_translations()` (block editor translations come
  from `block.json` `textdomain`), and the previously unbundled
  `login-button-frontend.js` now ships through webpack so its
  `wp-i18n` dependency is declared in its `.asset.php`.

#### Login UI extensibility

- **WordPress SlotFill** — the AuthKit React shell mounts inside a
  `SlotFillProvider` + `PluginArea scope="workos-authkit"`. Nine named
  slots (`workos.authkit.beforeHeader`, `afterHeader`, `beforeForm`,
  `afterForm`, `afterPrimaryAction`, `beforeFooter`, `afterFooter`,
  `methodPicker.beforeMethods`, `methodPicker.afterMethods`) let other
  plugins inject React elements via `registerPlugin()` + `<Fill>`.
  Each slot's `fillProps` carries the active `step`, `profileSlug`,
  enabled `methods`, and the current `flow`.
- **`workos_authkit_enqueue_assets` action** — fires on every render
  with the active `Profile` so extenders can `wp_enqueue_style()` /
  `wp_enqueue_script()` per-profile CSS/JS, depending on the
  `workos-authkit` handle for ordering.
- **New PHP filters** — `workos_authkit_branding` (override the
  resolved branding before it lands in the data-profile JSON),
  `workos_authkit_profile_data` (mutate the JSON payload sent to the
  React shell), `workos_authkit_body_classes` (extend body CSS classes
  on the full-page renderer; `workos-profile-{slug}` is added by
  default).
- **`workos-authkit:mounted` DOM event** — dispatched on `document`
  after the React shell mounts, carrying `{ profileSlug }` in
  `event.detail` so non-React extenders can observe the lifecycle.
- **Logo control** — Login Profile editor now exposes a logo picker
  (uses `wp.media`). When no per-profile logo is set, the AuthKit shell
  falls back to the WordPress Site Icon (Settings → General).
- **`docs/extending-the-login-ui.md`** — developer guide covering all
  three extension surfaces with working examples.

#### Public API for third-party integrations

- **`WorkOS\User`** — read-only helper class for querying WorkOS state
  on a WP user without reaching into `get_user_meta()` directly. Methods:
  `is_sso()`, `has_active_session()`, `get_workos_id()`,
  `get_access_token()`, `get_refresh_token()`, `get_session_id()`,
  `get_organization_id()`, `snapshot()`. All accept a `$user_id` argument
  that defaults to the current user and handle unauthenticated requests
  safely. Meta keys are exposed as class constants (`META_WORKOS_ID`,
  `META_ACCESS_TOKEN`, etc.) for SQL/REST callers.
- **Global function shortcuts** — `workos_is_sso_user()`,
  `workos_has_active_session()`, `workos_get_user_id()`,
  `workos_get_access_token()` wrap the class methods for terse
  procedural code.

#### Base platform

- AuthKit redirect and headless API authentication flows.
- Directory sync (SCIM) user provisioning and deprovisioning.
- Role mapping between WorkOS organization roles and WordPress roles.
- Organization management with multi-site support.
- Audit logging bridge to WorkOS Audit Logs.
- REST API authentication via WorkOS access tokens (JWT).
- Admin settings page with full configuration UI.
- Webhook receiver with signature verification.

### Changed

- Browser code (`src/js/authkit/*`, `src/js/admin-profiles/*`) is
  TypeScript + TSX. `@wordpress/scripts` v30 transpiles `.ts`/`.tsx`
  natively; `bun run lint:ts` runs strict type checking.
- `Auth\AuthKit\FrontendRoute::register_rewrite()` is the canonical
  registration point for the `/workos/login/{profile}` rule; called
  both from activation and the `init` hook (same convention as
  `Auth\Login::register_rewrite()`).

### Security

Findings surfaced by the phase-6 `/security-review` on the custom
AuthKit branch and fixed before launch:

- **Signature-verification bypass in `REST\TokenAuth` removed.** The
  previous lazy-refresh path trusted the `sub` claim of an unverified
  JWT to pick a user and exchange their stored refresh token. Clients
  that need to rotate tokens must now use `POST /auth/session/refresh`,
  which is authenticated via the WP auth cookie.
- **Invitation acceptance no longer allows account takeover.** The
  endpoint now issues a single atomic call to WorkOS with
  `grant_type=urn:workos:oauth:grant-type:invitation_token`. Callers
  can no longer substitute an arbitrary email or force
  `email_verified=true`; the invitation token is authoritatively bound
  to its original recipient by WorkOS.
- **MFA factor delete enforces ownership.** `POST /auth/mfa/factor/delete`
  verifies the factor belongs to the caller before forwarding to
  WorkOS; mismatched factor IDs return 404.
- **Profile MFA policy is enforced at login.** `LoginCompleter` rejects
  single-step success when `mfa.enforce=always`, and denies pending
  factors whose `type` is not in the profile's `mfa.factors` allowlist.
