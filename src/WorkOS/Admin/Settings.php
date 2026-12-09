<?php
/**
 * Admin settings page.
 *
 * @package WorkOS\Admin
 */

namespace WorkOS\Admin;

use WorkOS\App;
use WorkOS\Auth\AuthKit\Profile;
use WorkOS\Auth\AuthKit\ProfileRepository;
use WorkOS\Config;
use WorkOS\Mfa\Settings as MfaSettings;
use WorkOS\Options\Options;
use WorkOS\Options\Production;
use WorkOS\Options\Staging;
use WorkOS\Sync\RoleMapper;
use WorkOS\Sync\RoleSyncCheck;
use WorkOS\Vendor\StellarWP\SuperGlobals\SuperGlobals;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the WorkOS settings page in WP Admin.
 */
class Settings {

	/**
	 * Option group name.
	 */
	private const OPTION_GROUP = 'workos_settings';

	/**
	 * Page slug for the Organization tab.
	 */
	private const ORG_PAGE = 'workos-organization';

	/**
	 * Page slug for the Users tab.
	 */
	private const USERS_PAGE = 'workos-users';

	/**
	 * Whether the create-org modal has been queued for footer render.
	 *
	 * @var bool
	 */
	private bool $create_org_modal_queued = false;

	/**
	 * Whether the role-sync form has been queued for footer render.
	 *
	 * @var bool
	 */
	private bool $role_sync_form_queued = false;

	/**
	 * Whether the role-check form has been queued for footer render.
	 *
	 * @var bool
	 */
	private bool $role_check_form_queued = false;

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', [ $this, 'register_menu' ] );
		add_action( 'admin_init', [ $this, 'register_settings' ] );
		add_action( 'admin_init', [ $this, 'handle_activate_environment' ] );
		add_action( 'admin_post_workos_create_org', [ $this, 'handle_create_org' ] );
		add_action( 'admin_post_workos_sync_roles_to_workos', [ $this, 'handle_sync_roles_to_workos' ] );
		add_action( 'admin_post_workos_check_role_sync', [ $this, 'handle_check_role_sync' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );
		add_filter( 'plugin_action_links_' . WORKOS_BASENAME, [ $this, 'action_links' ] );
		add_filter( 'plugin_row_meta', [ $this, 'row_meta' ], 10, 2 );
		add_filter( 'admin_footer_text', [ $this, 'footer_text' ] );
		add_filter( 'update_footer', [ $this, 'footer_update' ], 15 );

		// Flush organizations cache when environment credentials change.
		foreach ( [ 'production', 'staging' ] as $env ) {
			add_action( "update_option_workos_{$env}", [ $this, 'flush_organizations_cache' ] );
		}

		// Admin notice for users upgrading who are missing environment_id.
		add_action( 'admin_notices', [ $this, 'maybe_show_environment_id_notice' ] );
		add_action( 'admin_notices', [ $this, 'maybe_show_password_fallback_notice' ] );
	}

	/**
	 * Warn administrators while the WordPress password fallback is on.
	 *
	 * Sites that turned it on before it became opt-in keep it; this says
	 * what it allows and how to lock it off.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function maybe_show_password_fallback_notice(): void {
		if ( ! current_user_can( 'manage_options' ) || ! workos()->is_enabled() || ! Config::is_password_fallback_allowed() ) {
			return;
		}

		$constant = Config::bool_constant( 'allow_password_fallback' );
		$howto    = '' !== $constant
			? sprintf(
				/* translators: %s: PHP constant name. */
				__( 'It is set by %s in wp-config.php; set that to false to turn it off.', 'integration-workos' ),
				'<code>' . esc_html( $constant ) . '</code>'
			)
			: sprintf(
				/* translators: %s: PHP constant definition. */
				__( 'Turn it off unless you need it, or lock it off with %s in wp-config.php.', 'integration-workos' ),
				'<code>' . esc_html( "define( 'WORKOS_ALLOW_PASSWORD_FALLBACK', false );" ) . '</code>'
			);

		printf(
			'<div class="notice notice-warning workos-password-fallback-notice"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
			esc_html__( 'WorkOS password fallback is on.', 'integration-workos' ),
			wp_kses(
				sprintf(
					/* translators: 1: login URL query, 2: how to turn it off. */
					__( 'Anyone can sign in at %1$s with a WordPress password alone, skipping WorkOS SSO. %2$s', 'integration-workos' ),
					'<code>wp-login.php?fallback=1</code>',
					$howto
				),
				[ 'code' => [] ]
			),
			esc_url( admin_url( 'admin.php?page=workos' ) ),
			esc_html__( 'Open the settings.', 'integration-workos' )
		);
	}

	/**
	 * Show admin notice when api_key + client_id are set but environment_id is missing.
	 */
	public function maybe_show_environment_id_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! empty( Config::get_api_key() ) && ! empty( Config::get_client_id() ) && empty( Config::get_environment_id() ) ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'WorkOS now requires an Environment ID to be fully configured.', 'integration-workos' ),
				esc_url( admin_url( 'admin.php?page=workos' ) ),
				esc_html__( 'Update your settings.', 'integration-workos' )
			);
		}
	}

	/**
	 * Get the current tab from the query string.
	 *
	 * @return string Current tab slug.
	 */
	private function get_current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Tab navigation, no data modification.
		$tab = SuperGlobals::get_get_var( 'tab' ) ?? 'settings';

		if ( ! in_array( $tab, [ 'settings', 'organization', 'users' ], true ) ) {
			return 'settings';
		}

		// Force redirect to settings if preconditions not met.
		if ( 'organization' === $tab && ! $this->is_editing_env_configured() ) {
			return 'settings';
		}

		if ( 'users' === $tab && ! $this->has_editing_env_org() ) {
			return 'settings';
		}

		return $tab;
	}

	/**
	 * Get the environment currently being edited on the settings page.
	 *
	 * This is driven by the ?env= query param and is independent of
	 * the active environment used by the rest of the plugin.
	 *
	 * @return string 'production' or 'staging'.
	 */
	private function get_editing_environment(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation param, no data modification.
		$env = SuperGlobals::get_get_var( 'env' ) ?? Config::get_active_environment();

		return in_array( $env, [ 'production', 'staging' ], true ) ? $env : 'staging';
	}

	/**
	 * Get the Options instance for the editing environment.
	 *
	 * @return Options
	 */
	private function get_editing_env_options(): Options {
		$env   = $this->get_editing_environment();
		$class = 'staging' === $env ? Staging::class : Production::class;

		return App::container()->get( $class );
	}

	/**
	 * Get the array-style option name for an environment setting.
	 *
	 * Uses the editing environment, not the active environment,
	 * so settings can be saved for either env without switching the active one.
	 *
	 * @param string $setting Setting name (e.g. 'api_key').
	 *
	 * @return string Option name (e.g. 'workos_production[api_key]').
	 */
	private function env_option( string $setting ): string {
		return sprintf( 'workos_%s[%s]', $this->get_editing_environment(), $setting );
	}

	/**
	 * Check if the editing environment has api_key + client_id + environment_id configured.
	 *
	 * @return bool
	 */
	private function is_editing_env_configured(): bool {
		$options = $this->get_editing_env_options();

		return ! empty( $options->get( 'api_key' ) )
			&& ! empty( $options->get( 'client_id' ) )
			&& ! empty( $options->get( 'environment_id' ) );
	}

	/**
	 * Check if the editing environment has an organization_id set.
	 *
	 * @return bool
	 */
	private function has_editing_env_org(): bool {
		if ( ! $this->is_editing_env_configured() ) {
			return false;
		}

		return ! empty( $this->get_editing_env_options()->get( 'organization_id' ) );
	}

	/**
	 * Get the organizations cache transient key for the editing environment.
	 *
	 * @return string
	 */
	private function get_orgs_cache_key(): string {
		return 'workos_organizations_cache_' . $this->get_editing_environment();
	}

	/**
	 * Add the top-level menu page.
	 */
	public function register_menu(): void {
		add_menu_page(
			__( 'WorkOS Settings', 'integration-workos' ),
			__( 'WorkOS', 'integration-workos' ),
			'manage_options',
			'workos',
			[ $this, 'render_page' ],
			'data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iMjAiIGhlaWdodD0iMjAiIHZpZXdCb3g9IjAgMCA1OSA1MSIgZmlsbD0ibm9uZSIgeG1sbnM9Imh0dHA6Ly93d3cudzMub3JnLzIwMDAvc3ZnIj48cGF0aCBkPSJNMCAyNS40MDAyQzAgMjYuNTEzOSAwLjI5MzA3OSAyNy42Mjc2IDAuODU5Njk5IDI4LjU4NUwxMS4xMzcgNDYuMzg0N0MxMi4xOTIxIDQ4LjIwMTggMTMuNzk0MyA0OS42ODY3IDE1Ljc4NzIgNTAuMzUxQzE5LjcxNDUgNTEuNjYwMSAyMy43Nzg1IDQ5Ljk3OTggMjUuNzEyOCA0Ni42MTkyTDI4LjE5NDIgNDIuMzIwN0wxOC40MDU0IDI1LjQwMDJMMjguNzQxMyA3LjQ4MzI5TDMxLjIyMjcgMy4xODQ4QzMxLjk2NTIgMS44OTUyNSAzMi45NjE3IDAuODQwMTYxIDM0LjEzNCAwSDMzLjA1OTRIMTguMTkwNUMxNS4zOTY0IDAgMTIuODE3MyAxLjQ4NDk0IDExLjQzMDEgMy45MDc3MkwwLjg1OTY5OSAyMi4yMTU0QzAuMjkzMDc5IDIzLjE3MjggMCAyNC4yODY1IDAgMjUuNDAwMloiIGZpbGw9IiNhN2FhYWQiLz48cGF0aCBkPSJNNTguNjE1MSAyNS40MDAxQzU4LjYxNTEgMjQuMjg2NCA1OC4zMjIgMjMuMTcyNyA1Ny43NTU0IDIyLjIxNTNMNDcuMzQxMyA0LjE4MTE4QzQ1LjQwNyAwLjg0MDA3OCA0MS4zNDMgLTAuODQwMjQzIDM3LjQxNTcgMC40NDkzMDZDMzUuNDIyOCAxLjExMzYyIDMzLjgyMDYgMi41OTg1NSAzMi43NjU1IDQuNDE1NjVMMzAuNDIwOSA4LjQ2MDE0TDQwLjIwOTcgMjUuNDAwMUwyOS44NzM4IDQzLjMxN0wyNy4zOTI0IDQ3LjYxNTVDMjYuNjQ5OSA0OC44ODU2IDI1LjY1MzUgNDkuOTYwMiAyNC40ODExIDUwLjgwMDNIMjUuNTU1OEg0MC40MjQ3QzQzLjIxODcgNTAuODAwMyA0NS43OTc4IDQ5LjMxNTQgNDcuMTg1IDQ2Ljg5MjZMNTcuNzU1NCAyOC41ODQ5QzU4LjMyMiAyNy42Mjc1IDU4LjYxNTEgMjYuNTEzOCA1OC42MTUxIDI1LjQwMDFaIiBmaWxsPSIjYTdhYWFkIi8+PC9zdmc+',
			81
		);
	}

	/**
	 * Enqueue assets for the settings page.
	 *
	 * @param string $hook_suffix The current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( 'toplevel_page_workos' !== $hook_suffix ) {
			return;
		}

		$current_tab = $this->get_current_tab();

		if ( in_array( $current_tab, [ 'settings', 'organization' ], true ) ) {
			add_thickbox();
		}

		if ( 'organization' === $current_tab ) {
			$this->enqueue_organization_refresh_assets();
		}

		if ( 'users' === $current_tab ) {
			$this->enqueue_role_mapping_assets();
			$this->enqueue_redirect_urls_assets();
			$this->enqueue_logout_redirect_urls_assets();
		}
	}

	/**
	 * Enqueue the organization-refresh script and styles on the Organization tab.
	 *
	 * Powers the manual "refresh" button next to the organization dropdown.
	 * Calls the admin REST endpoint with `?refresh=1` so an admin can pull
	 * fresh organizations from WorkOS without waiting for the 5-minute
	 * transient TTL — useful right after creating an org in the WorkOS
	 * dashboard.
	 */
	private function enqueue_organization_refresh_assets(): void {
		$asset_file = WORKOS_DIR . 'build/organization-refresh.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = include $asset_file;

		wp_enqueue_script(
			'workos-organization-refresh',
			WORKOS_URL . 'build/organization-refresh.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( 'workos-organization-refresh', 'integration-workos' );

		wp_enqueue_style(
			'workos-organization-refresh',
			WORKOS_URL . 'build/organization-refresh.css',
			[],
			$asset['version']
		);

		wp_add_inline_script(
			'workos-organization-refresh',
			'window.workosOrgRefresh = ' . wp_json_encode(
				[
					'restPath' => '/workos/v1/admin/profiles/organizations',
				]
			) . ';',
			'before'
		);
	}

	/**
	 * Enqueue shared admin styles on all WorkOS screens.
	 */
	public function enqueue_admin_assets(): void {
		if ( ! $this->is_workos_screen() ) {
			return;
		}

		$asset_file = WORKOS_DIR . 'build/admin.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = include $asset_file;

		wp_enqueue_style(
			'workos-admin',
			WORKOS_URL . 'build/admin.css',
			[],
			$asset['version']
		);
	}

	/**
	 * Enqueue role-mapping script and styles on the Users tab.
	 */
	private function enqueue_role_mapping_assets(): void {
		$asset_file = WORKOS_DIR . 'build/role-mapping.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = include $asset_file;

		wp_enqueue_script(
			'workos-role-mapping',
			WORKOS_URL . 'build/role-mapping.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( 'workos-role-mapping', 'integration-workos' );

		wp_enqueue_style(
			'workos-role-mapping',
			WORKOS_URL . 'build/role-mapping.css',
			[],
			$asset['version']
		);

		$wp_roles     = RoleMapper::get_wp_roles();
		$workos_roles = $this->get_workos_org_roles();
		wp_add_inline_script(
			'workos-role-mapping',
			'window.workosRoleMapping = ' . wp_json_encode(
				[
					'wpRoles'     => $wp_roles,
					'workosRoles' => $workos_roles,
					'env'         => $this->get_editing_environment(),
				]
			) . ';',
			'before'
		);
	}

	/**
	 * Enqueue redirect-urls script and styles on the Users tab.
	 */
	private function enqueue_redirect_urls_assets(): void {
		$asset_file = WORKOS_DIR . 'build/redirect-urls.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = include $asset_file;

		wp_enqueue_script(
			'workos-redirect-urls',
			WORKOS_URL . 'build/redirect-urls.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( 'workos-redirect-urls', 'integration-workos' );

		wp_enqueue_style(
			'workos-redirect-urls',
			WORKOS_URL . 'build/redirect-urls.css',
			[],
			$asset['version']
		);

		$wp_roles  = RoleMapper::get_wp_roles();
		$all_roles = array_merge(
			[ '__default__' => __( 'Default (all roles)', 'integration-workos' ) ],
			$wp_roles
		);
		wp_add_inline_script(
			'workos-redirect-urls',
			'window.workosRedirectUrls = ' . wp_json_encode(
				[
					'wpRoles' => $all_roles,
					'env'     => $this->get_editing_environment(),
				]
			) . ';',
			'before'
		);
	}

	/**
	 * Enqueue logout-redirect-urls script and styles on the Users tab.
	 */
	private function enqueue_logout_redirect_urls_assets(): void {
		$asset_file = WORKOS_DIR . 'build/logout-redirect-urls.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = include $asset_file;

		wp_enqueue_script(
			'workos-logout-redirect-urls',
			WORKOS_URL . 'build/logout-redirect-urls.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( 'workos-logout-redirect-urls', 'integration-workos' );

		wp_enqueue_style(
			'workos-logout-redirect-urls',
			WORKOS_URL . 'build/logout-redirect-urls.css',
			[],
			$asset['version']
		);

		$wp_roles  = RoleMapper::get_wp_roles();
		$all_roles = array_merge(
			[ '__default__' => __( 'Default (all roles)', 'integration-workos' ) ],
			$wp_roles
		);
		wp_add_inline_script(
			'workos-logout-redirect-urls',
			'window.workosLogoutRedirectUrls = ' . wp_json_encode(
				[
					'wpRoles' => $all_roles,
					'env'     => $this->get_editing_environment(),
				]
			) . ';',
			'before'
		);
	}

	/**
	 * Register all settings.
	 *
	 * Registers all options for all tabs, then delegates section/field
	 * registration to per-tab methods based on the current tab.
	 */
	public function register_settings(): void {
		$this->register_all_options();

		$current_tab = $this->get_current_tab();

		switch ( $current_tab ) {
			case 'organization':
				$this->register_organization_fields();
				break;
			case 'users':
				$this->register_users_fields();
				break;
			default:
				$this->register_settings_fields();
				break;
		}
	}

	/**
	 * Register all option names with the Settings API.
	 */
	private function register_all_options(): void {
		// Per-environment options (2 serialized array rows).
		foreach ( [ 'production', 'staging' ] as $env ) {
			register_setting(
				self::OPTION_GROUP,
				"workos_{$env}",
				[
					'type'              => 'array',
					'default'           => [],
					'sanitize_callback' => [ $this, 'sanitize_environment_options' ],
				]
			);
		}

		// Global settings (kept as safety stub — no fields write here anymore).
		register_setting(
			self::OPTION_GROUP,
			'workos_global',
			[
				'type'              => 'array',
				'default'           => [],
				'sanitize_callback' => function ( $input ) {
					if ( ! is_array( $input ) ) {
						return [];
					}

					$sanitized = [];

					if ( isset( $input['diagnostics_last_run'] ) ) {
						$sanitized['diagnostics_last_run'] = absint( $input['diagnostics_last_run'] );
					}

					if ( isset( $input['diagnostics_results'] ) && is_array( $input['diagnostics_results'] ) ) {
						$sanitized['diagnostics_results'] = map_deep( $input['diagnostics_results'], 'sanitize_text_field' );
					}

					return $sanitized;
				},
			]
		);

		// Active environment stays standalone (read before container boots).
		register_setting(
			self::OPTION_GROUP,
			'workos_active_environment',
			[
				'type'              => 'string',
				'default'           => 'staging',
				'sanitize_callback' => function ( $value ) {
					/*
					 * The settings form does not submit this option; environment
					 * activation is handled by handle_activate_environment().
					 * Preserve the existing value when options.php sanitizes the
					 * missing field during a normal credential/settings save.
					 */
					if ( ! in_array( $value, [ 'production', 'staging' ], true ) ) {
						return Config::get_active_environment();
					}

					return $value;
				},
			]
		);
	}

	/**
	 * Register sections and fields for the Settings tab.
	 */
	private function register_settings_fields(): void {
		$editing_env = $this->get_editing_environment();
		$env_label   = Config::get_environments()[ $editing_env ] ?? 'Staging';

		// --- API Credentials section (always shown) ---
		add_settings_section(
			'workos_api',
			/* translators: %s: environment name (Production or Staging) */
			sprintf( __( 'API Credentials (%s)', 'integration-workos' ), $env_label ),
			function () {
				printf(
					'<p>%s <a href="%s" target="_blank">%s</a></p>',
					esc_html__( 'Enter your API key and Client ID from the', 'integration-workos' ),
					'https://dashboard.workos.com/api-keys',
					esc_html__( 'WorkOS Dashboard &rarr; API Keys', 'integration-workos' )
				);
			},
			'workos'
		);

		$this->add_field(
			$this->env_option( 'api_key' ),
			__( 'API Key', 'integration-workos' ),
			'password',
			'workos_api',
			__( 'Found under API Keys in the WorkOS Dashboard. Starts with "sk_".', 'integration-workos' )
		);
		$this->add_field(
			$this->env_option( 'client_id' ),
			__( 'Client ID', 'integration-workos' ),
			'text',
			'workos_api',
			__( 'Found under API Keys in the WorkOS Dashboard. Starts with "client_".', 'integration-workos' )
		);
		$this->add_field(
			$this->env_option( 'environment_id' ),
			__( 'Environment ID', 'integration-workos' ),
			'text',
			'workos_api',
			__( 'Found in the WorkOS Dashboard URL after /environment_. Starts with "environment_".', 'integration-workos' )
		);

		// --- Progressive disclosure: only show remaining sections when configured ---
		if ( ! $this->is_editing_env_configured() ) {
			add_settings_section(
				'workos_configure_notice',
				'',
				function () {
					printf(
						'<div class="notice notice-info inline"><p>%s</p></div>',
						esc_html__( 'Configure your API Key, Client ID, and Environment ID above, then save to unlock additional settings.', 'integration-workos' )
					);
				},
				'workos'
			);
			return;
		}

		// --- Webhook section ---
		add_settings_section(
			'workos_webhooks',
			__( 'Webhooks', 'integration-workos' ),
			function () {
				$url = rest_url( 'workos/v1/webhook' );
				echo '<p>' . esc_html__( 'Webhooks allow WorkOS to notify your site when users, organizations, or memberships change.', 'integration-workos' ) . '</p>';
				echo '<ol>';
				printf(
					'<li>%s <a href="%s" target="_blank">%s</a></li>',
					esc_html__( 'Go to', 'integration-workos' ),
					'https://dashboard.workos.com/webhooks',
					esc_html__( 'WorkOS Dashboard &rarr; Webhooks', 'integration-workos' )
				);
				printf(
					'<li>%s <code>%s</code></li>',
					esc_html__( 'Create a new endpoint with this URL:', 'integration-workos' ),
					esc_url( $url )
				);
				printf(
					'<li>%s <a href="#TB_inline?width=480&height=500&inlineId=workos-webhook-events" class="thickbox">%s</a></li>',
					esc_html__( 'Subscribe to the required events &mdash;', 'integration-workos' ),
					esc_html__( 'View required events', 'integration-workos' )
				);
				echo '<li>' . esc_html__( 'Copy the signing secret that WorkOS generates and paste it below.', 'integration-workos' ) . '</li>';
				echo '</ol>';

				$this->render_webhook_events_modal();
			},
			'workos'
		);

		$this->add_field(
			$this->env_option( 'webhook_secret' ),
			__( 'Webhook Secret', 'integration-workos' ),
			'password',
			'workos_webhooks',
			__( 'The signing secret from your WorkOS webhook endpoint.', 'integration-workos' )
		);

		// --- Authentication section ---
		add_settings_section(
			'workos_auth',
			__( 'Authentication', 'integration-workos' ),
			static function (): void {
				$profiles_url = admin_url( 'admin.php?page=workos-login-profiles' );
				echo '<p>' . esc_html__( 'Configure how users authenticate with your site.', 'integration-workos' ) . '</p>';
				echo '<p class="description">';
				printf(
					/* translators: %s: link to Login Profiles admin page */
					esc_html__( 'Login Mode picks the default experience on wp-login.php. For per-page variants (different auth methods, pinned organizations, branding), manage %s.', 'integration-workos' ),
					'<a href="' . esc_url( $profiles_url ) . '"><strong>' . esc_html__( 'Login Profiles', 'integration-workos' ) . '</strong></a>'
				);
				echo '</p>';
			},
			'workos'
		);

		add_settings_field(
			'workos_env_login_mode',
			__( 'Login Mode', 'integration-workos' ),
			[ $this, 'render_select' ],
			'workos',
			'workos_auth',
			[
				'name'    => $this->env_option( 'login_mode' ),
				'options' => [
					'custom'   => __( 'Custom — React UI on wp-login.php (Recommended)', 'integration-workos' ),
					'redirect' => __( 'AuthKit Redirect — WorkOS-hosted login page', 'integration-workos' ),
					'headless' => __( 'Headless API — keep the native WP form', 'integration-workos' ),
				],
			]
		);

		add_settings_field(
			'workos_env_allow_password_fallback',
			__( 'Password Fallback', 'integration-workos' ),
			[ $this, 'render_constant_checkbox' ],
			'workos',
			'workos_auth',
			[
				'setting'     => 'allow_password_fallback',
				'label'       => __( 'Allow signing in with a WordPress password instead of WorkOS.', 'integration-workos' ),
				'description' => sprintf(
					/* translators: 1: login URL query, 2: PHP constant definition. */
					esc_html__( 'Off by default. When on, anyone can skip WorkOS at %1$s and sign in with a WordPress password alone, which skips WorkOS SSO. Users who must use two-step verification are still refused. To keep it off for good, add %2$s to wp-config.php. WP-CLI keeps working either way.', 'integration-workos' ),
					'<code>wp-login.php?fallback=1</code>',
					'<code>' . esc_html( "define( 'WORKOS_ALLOW_PASSWORD_FALLBACK', false );" ) . '</code>'
				),
			]
		);

		add_settings_field(
			'workos_env_wp_password_fallback_email_confirmation',
			__( 'Require Email Confirmation on Fallback', 'integration-workos' ),
			[ $this, 'render_checkbox' ],
			'workos',
			'workos_auth',
			[
				'name'  => $this->env_option( 'wp_password_fallback_email_confirmation' ),
				'label' => __( 'When a migrated user logs in with their WordPress password, send a magic code to their email to confirm identity before completing login. Password is not synced to WorkOS.', 'integration-workos' ),
			]
		);

		add_settings_field(
			'workos_env_allow_magic_code_registration',
			__( 'Email Code Registration', 'integration-workos' ),
			[ $this, 'render_checkbox' ],
			'workos',
			'workos_auth',
			[
				'name'    => $this->env_option( 'allow_magic_code_registration' ),
				'label'   => __( 'Allow creating a new account when someone signs in with an email code for an address that has no account. When off, unknown emails receive no code and no account is created.', 'integration-workos' ),
				'default' => true,
			]
		);

		add_settings_field(
			'workos_env_allow_legacy_magic_code_registration',
			__( 'Legacy Email Code Registration', 'integration-workos' ),
			[ $this, 'render_checkbox' ],
			'workos',
			'workos_auth',
			[
				'name'    => $this->env_option( 'allow_legacy_magic_code_registration' ),
				'label'   => __( 'Allow creating a new account when a legacy customer signs in with an email code for an address that has no account. When off, unknown emails receive no code and no account is created.', 'integration-workos' ),
				'default' => true,
			]
		);

		add_settings_field(
			'workos_env_mfa_mode',
			__( 'Two-Step Verification', 'integration-workos' ),
			[ $this, 'render_select' ],
			'workos',
			'workos_auth',
			[
				'name'    => $this->env_option( MfaSettings::OPTION_MODE ),
				'options' => [
					MfaSettings::MODE_PLUGIN => __( 'WordPress decides — per user, role and Login Profile (Recommended)', 'integration-workos' ),
					MfaSettings::MODE_WORKOS => __( 'WorkOS decides — MFA is set to Required in the WorkOS dashboard', 'integration-workos' ),
					MfaSettings::MODE_OFF    => __( 'Off — WordPress asks nobody for a code', 'integration-workos' ),
				],
			]
		);

		add_settings_field(
			'workos_env_mfa_required_roles',
			__( 'Require Two-Step Verification', 'integration-workos' ),
			[ $this, 'render_mfa_required_roles' ],
			'workos',
			'workos_auth'
		);

		add_settings_field(
			'workos_env_mfa_trust_sso',
			__( 'SSO and Two-Step Verification', 'integration-workos' ),
			[ $this, 'render_checkbox' ],
			'workos',
			'workos_auth',
			[
				'name'    => $this->env_option( MfaSettings::OPTION_TRUST_SSO ),
				'label'   => __( 'Don’t ask for a code after an SSO sign-in: the company’s identity provider runs its own MFA. Passkey sign-ins never ask, since a passkey counts as both steps.', 'integration-workos' ),
				'default' => true,
			]
		);

		// --- Audit Logging section ---
		add_settings_section(
			'workos_audit',
			__( 'Audit Logging', 'integration-workos' ),
			function () {
				echo '<p>' . esc_html__( 'Forward WordPress events to WorkOS Audit Logs.', 'integration-workos' ) . '</p>';
			},
			'workos'
		);

		add_settings_field(
			'workos_env_audit_logging_enabled',
			__( 'Enable Audit Logging', 'integration-workos' ),
			[ $this, 'render_checkbox' ],
			'workos',
			'workos_audit',
			[
				'name'  => $this->env_option( 'audit_logging_enabled' ),
				'label' => __( 'Send login, post, and user events to WorkOS Audit Logs.', 'integration-workos' ),
			]
		);

		// --- Tracking section ---
		add_settings_section(
			'workos_tracking',
			__( 'Tracking', 'integration-workos' ),
			function () {
				echo '<p>' . esc_html__( 'Track authentication events locally.', 'integration-workos' ) . '</p>';
			},
			'workos'
		);

		add_settings_field(
			'workos_env_enable_activity_log',
			__( 'Enable Activity Log', 'integration-workos' ),
			[ $this, 'render_checkbox' ],
			'workos',
			'workos_tracking',
			[
				'name'  => $this->env_option( 'enable_activity_log' ),
				'label' => __( 'Record login, logout, and other auth events in a local database table.', 'integration-workos' ),
			]
		);
	}

	/**
	 * Register sections and fields for the Organization tab.
	 */
	private function register_organization_fields(): void {
		// --- Organization selection ---
		add_settings_section(
			'workos_organization',
			__( 'Organization', 'integration-workos' ),
			function () {
				echo '<p>' . esc_html__( 'Select the WorkOS organization this site belongs to.', 'integration-workos' ) . '</p>';
			},
			self::ORG_PAGE
		);

		add_settings_field(
			'workos_env_organization_id',
			__( 'Organization', 'integration-workos' ),
			[ $this, 'render_organization_select' ],
			self::ORG_PAGE,
			'workos_organization'
		);

		add_settings_field(
			'workos_env_entitlement_gate_enabled',
			__( 'Entitlement Gate', 'integration-workos' ),
			[ $this, 'render_checkbox' ],
			self::ORG_PAGE,
			'workos_organization',
			[
				'name'  => $this->env_option( 'entitlement_gate_enabled' ),
				'label' => __( 'Require active organization membership to log in. Users without membership will be denied.', 'integration-workos' ),
			]
		);
	}

	/**
	 * Register sections and fields for the Users tab.
	 */
	private function register_users_fields(): void {
		// --- Identity Linking section ---
		add_settings_section(
			'workos_identity_linking',
			__( 'Identity Linking', 'integration-workos' ),
			function () {
				echo '<p>' . esc_html__( 'How WordPress accounts stay tied to their WorkOS user.', 'integration-workos' ) . '</p>';
			},
			self::USERS_PAGE
		);

		add_settings_field(
			'workos_env_relink_protection',
			__( 'Re-link Protection', 'integration-workos' ),
			[ $this, 'render_constant_checkbox' ],
			self::USERS_PAGE,
			'workos_identity_linking',
			[
				'setting'     => 'relink_protection',
				'label'       => __( 'Never move a linked account to a different WorkOS user automatically.', 'integration-workos' ),
				'description' => sprintf(
					/* translators: %s: WP-CLI command. */
					esc_html__( 'Sign-in, webhooks, directory sync and imports that match an account already linked to someone else are refused, logged to the Activity Log, and shown on the user\'s profile. To reassign an account on purpose, run %s.', 'integration-workos' ),
					'<code>' . esc_html( 'wp workos user link <id> <workos_user_id> --force' ) . '</code>'
				),
			]
		);

		// The gate trusts links, and only Re-link Protection keeps them from
		// moving, so it is only offered while the protection is on.
		if ( $this->is_editing_env_relink_protected() ) {
			add_settings_field(
				'workos_env_require_linked_identity',
				__( 'Require Linked Identity', 'integration-workos' ),
				[ $this, 'render_constant_checkbox' ],
				self::USERS_PAGE,
				'workos_identity_linking',
				[
					'setting'     => 'require_linked_identity',
					'label'       => __( 'Signed-in users without a WorkOS link can\'t use the site until they connect one.', 'integration-workos' ),
					'description' => esc_html__( 'They see only a "Connect your account" page, which signs them in through WorkOS, and the REST API answers them with 403. Administrators are exempt.', 'integration-workos' ),
				]
			);

			add_settings_field(
				'workos_env_identity_gate_profile',
				__( 'Connect With', 'integration-workos' ),
				[ $this, 'render_identity_gate_profile_select' ],
				self::USERS_PAGE,
				'workos_identity_linking'
			);
		}

		// --- User Provisioning section ---
		add_settings_section(
			'workos_provisioning',
			__( 'User Provisioning', 'integration-workos' ),
			function () {
				echo '<p>' . esc_html__( 'Configure how users are deprovisioned when removed from WorkOS.', 'integration-workos' ) . '</p>';
			},
			self::USERS_PAGE
		);

		add_settings_field(
			'workos_env_deprovision_action',
			__( 'Deprovision Action', 'integration-workos' ),
			[ $this, 'render_select' ],
			self::USERS_PAGE,
			'workos_provisioning',
			[
				'name'    => $this->env_option( 'deprovision_action' ),
				'options' => [
					'deactivate' => __( 'Deactivate (mark as inactive)', 'integration-workos' ),
					'demote'     => __( 'Demote to Subscriber role', 'integration-workos' ),
					'delete'     => __( 'Delete user (reassign content)', 'integration-workos' ),
				],
			]
		);

		add_settings_field(
			'workos_env_reassign_user',
			__( 'Reassign Content To', 'integration-workos' ),
			[ $this, 'render_user_select' ],
			self::USERS_PAGE,
			'workos_provisioning',
			[ 'name' => $this->env_option( 'reassign_user' ) ]
		);

		// --- Login Redirects section ---
		add_settings_section(
			'workos_redirects',
			__( 'Login Redirects', 'integration-workos' ),
			function () {
				echo '<p>' . esc_html__( 'Redirect users to a specific URL after login, based on their WordPress role.', 'integration-workos' ) . '</p>';
				$this->render_redirect_urls();
			},
			self::USERS_PAGE
		);

		// --- Logout Redirects section ---
		add_settings_section(
			'workos_logout_redirects',
			__( 'Logout Redirects', 'integration-workos' ),
			function () {
				echo '<p>' . esc_html__( 'Redirect users to a specific URL after logout, based on their WordPress role.', 'integration-workos' ) . '</p>';
				$this->render_logout_redirect_urls();
			},
			self::USERS_PAGE
		);

		// --- Role Mapping section ---
		add_settings_section(
			'workos_roles',
			__( 'Role Mapping', 'integration-workos' ),
			function () {
				echo '<p>' . esc_html__( 'Map WorkOS roles to WordPress roles. Users will be assigned the mapped WP role on login.', 'integration-workos' ) . '</p>';
				$this->render_role_map();
			},
			self::USERS_PAGE
		);
	}

	/**
	 * Render the settings page.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$current_tab   = $this->get_current_tab();
		$editing_env   = $this->get_editing_environment();
		$is_configured = $this->is_editing_env_configured();
		$has_org       = $this->has_editing_env_org();

		$tabs = [
			'settings'     => __( 'Settings', 'integration-workos' ),
			'organization' => __( 'Organization', 'integration-workos' ),
			'users'        => __( 'Users', 'integration-workos' ),
		];

		$tab_disabled = [
			'settings'     => false,
			'organization' => ! $is_configured,
			'users'        => ! $has_org,
		];

		$tab_tooltips = [
			'organization' => __( 'Configure API credentials first', 'integration-workos' ),
			'users'        => __( 'Select an organization first', 'integration-workos' ),
		];

		switch ( $current_tab ) {
			case 'organization':
				$page_slug = self::ORG_PAGE;
				break;
			case 'users':
				$page_slug = self::USERS_PAGE;
				break;
			default:
				$page_slug = 'workos';
				break;
		}

		?>
		<div class="wrap">
			<h1 class="workos-admin-title"><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<?php $this->render_environment_picker(); ?>

			<?php settings_errors( 'workos_messages' ); ?>

			<nav class="nav-tab-wrapper">
				<?php
				foreach ( $tabs as $slug => $label ) :
					$disabled = $tab_disabled[ $slug ];
					$tab_url  = add_query_arg(
						[
							'tab' => $slug,
							'env' => $editing_env,
						],
						admin_url( 'admin.php?page=workos' )
					);

					if ( $disabled ) :
						$tooltip = $tab_tooltips[ $slug ] ?? '';
						?>
						<span class="nav-tab nav-tab-disabled"
							style="opacity: 0.5; cursor: not-allowed;"
							title="<?php echo esc_attr( $tooltip ); ?>">
							<?php echo esc_html( $label ); ?>
						</span>
					<?php else : ?>
						<a href="<?php echo esc_url( $tab_url ); ?>"
							class="nav-tab <?php echo $slug === $current_tab ? 'nav-tab-active' : ''; ?>">
							<?php echo esc_html( $label ); ?>
						</a>
					<?php endif; ?>
				<?php endforeach; ?>
			</nav>

			<form action="options.php" method="post">
				<?php
				settings_fields( self::OPTION_GROUP );
				do_settings_sections( $page_slug );
				submit_button( __( 'Save Settings', 'integration-workos' ) );
				?>
			</form>

		</div>
		<?php
	}

	/**
	 * Render the environment picker inline with the page title.
	 *
	 * Shows env buttons, active badge, and Activate button.
	 */
	private function render_environment_picker(): void {
		$editing      = $this->get_editing_environment();
		$active       = Config::get_active_environment();
		$environments = Config::get_environments();
		$current_tab  = $this->get_current_tab();
		$is_locked    = Config::is_environment_overridden();

		?>
		<div style="display: inline-block; vertical-align: middle; margin-bottom: 10px;">
			<?php
			foreach ( $environments as $slug => $label ) :
				$url        = add_query_arg(
					[
						'tab' => $current_tab,
						'env' => $slug,
					],
					admin_url( 'admin.php?page=workos' )
				);
				$is_viewing = $slug === $editing;
				$is_active  = $slug === $active;
				?>
				<a
					href="<?php echo esc_url( $url ); ?>"
					style="
						display: inline-block;
						padding: 6px 16px;
						margin-right: 4px;
						border: 1px solid <?php echo $is_viewing ? 'transparent' : '#8c8f94'; ?>;
						border-radius: 4px;
						font-weight: 600;
						font-size: 13px;
						text-decoration: none;
						color: <?php echo $is_viewing ? '#fff' : '#50575e'; ?>;
						background: 
						<?php
						if ( $is_viewing ) {
							echo 'staging' === $slug ? '#dba617' : '#00a32a';
						} else {
							echo '#f0f0f1';
						}
						?>
						;
					"
				>
					<?php echo esc_html( $label ); ?>
					<?php if ( $is_active ) : ?>
						<span style="margin-left: 4px; font-size: 11px; opacity: 0.9;"><svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:text-bottom"><polyline points="20 6 9 17 4 12"/></svg>active</span>
					<?php endif; ?>
					<?php if ( $is_locked && $is_active ) : ?>
						<span style="margin-left: 2px; font-size: 11px;"><svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:text-bottom"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></span>
					<?php endif; ?>
				</a>
			<?php endforeach; ?>

			<?php
			if ( ! $is_locked && $editing !== $active ) :
				$activate_url = wp_nonce_url(
					add_query_arg(
						[
							'action' => 'workos_activate_env',
							'env'    => $editing,
						],
						admin_url( 'admin.php?page=workos' )
					),
					'workos_activate_env'
				);
				$confirm_msg  = 'production' === $editing
					? esc_attr__( 'Are you sure you want to activate the Production environment? This will affect all users.', 'integration-workos' )
					: '';
				?>
				<a
					href="<?php echo esc_url( $activate_url ); ?>"
					class="button button-secondary"
					style="margin-left: 8px; vertical-align: middle;"
					<?php if ( $confirm_msg ) : ?>
						onclick="return confirm('<?php echo $confirm_msg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>');"
					<?php endif; ?>
				>
					<?php
					/* translators: %s: environment name (Production or Staging) */
					printf( esc_html__( 'Activate %s', 'integration-workos' ), esc_html( $environments[ $editing ] ?? $editing ) );
					?>
					<?php if ( 'production' === $editing ) : ?>
						<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:text-bottom;display:inline-block;"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
					<?php endif; ?>
				</a>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Handle the environment activation action (admin_init).
	 */
	public function handle_activate_environment(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce is verified below.
		if ( empty( SuperGlobals::get_get_var( 'action' ) ) || 'workos_activate_env' !== SuperGlobals::get_get_var( 'action' ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'integration-workos' ) );
		}

		check_admin_referer( 'workos_activate_env' );

		$env = SuperGlobals::get_get_var( 'env' ) ?? '';

		if ( ! in_array( $env, [ 'production', 'staging' ], true ) ) {
			wp_die( esc_html__( 'Invalid environment.', 'integration-workos' ) );
		}

		if ( Config::is_environment_overridden() ) {
			wp_die( esc_html__( 'Environment is locked via constant.', 'integration-workos' ) );
		}

		Config::set_active_environment( $env );

		$env_label = Config::get_environments()[ $env ] ?? $env;
		add_settings_error(
			'workos_messages',
			'workos_env_activated',
			/* translators: %s: environment name */
			sprintf( __( '%s environment is now active.', 'integration-workos' ), $env_label ),
			'success'
		);

		wp_safe_redirect(
			add_query_arg(
				[
					'page' => 'workos',
					'env'  => $env,
				],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle organization creation (admin_post action).
	 */
	public function handle_create_org(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'integration-workos' ) );
		}

		check_admin_referer( 'workos_create_org' );

		$name = SuperGlobals::get_post_var( 'org_name' ) ?? '';
		$env  = SuperGlobals::get_post_var( 'editing_env' ) ?? '';

		if ( ! in_array( $env, [ 'production', 'staging' ], true ) ) {
			$env = Config::get_active_environment();
		}

		$redirect_url = add_query_arg(
			[
				'page' => 'workos',
				'tab'  => 'organization',
				'env'  => $env,
			],
			admin_url( 'admin.php' )
		);

		if ( empty( $name ) ) {
			add_settings_error(
				'workos_messages',
				'workos_create_org_error',
				__( 'Organization name is required.', 'integration-workos' ),
				'error'
			);
			set_transient( 'settings_errors', get_settings_errors(), 30 );
			wp_safe_redirect( add_query_arg( 'settings-updated', 'false', $redirect_url ) );
			exit;
		}

		$result = workos()->api()->create_organization( [ 'name' => $name ] );

		if ( is_wp_error( $result ) ) {
			add_settings_error(
				'workos_messages',
				'workos_create_org_error',
				/* translators: %s: error message from API */
				sprintf( __( 'Failed to create organization: %s', 'integration-workos' ), $result->get_error_message() ),
				'error'
			);
			set_transient( 'settings_errors', get_settings_errors(), 30 );
			wp_safe_redirect( add_query_arg( 'settings-updated', 'false', $redirect_url ) );
			exit;
		}

		$org_id = $result['id'] ?? '';

		if ( ! empty( $org_id ) ) {
			// Save org_id to the editing env options.
			$class       = 'staging' === $env ? Staging::class : Production::class;
			$env_options = App::container()->get( $class );
			$env_options->set( 'organization_id', $org_id );

			$this->flush_organizations_cache();
		}

		add_settings_error(
			'workos_messages',
			'workos_create_org_success',
			/* translators: %s: organization name */
			sprintf( __( 'Organization "%s" created and selected.', 'integration-workos' ), $name ),
			'success'
		);
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( add_query_arg( 'settings-updated', 'true', $redirect_url ) );
		exit;
	}

	/**
	 * Handle bulk sync of WP roles to WorkOS (admin_post action).
	 */
	public function handle_sync_roles_to_workos(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'integration-workos' ) );
		}

		check_admin_referer( 'workos_sync_roles_to_workos' );

		$env = SuperGlobals::get_post_var( 'editing_env' ) ?? Config::get_active_environment();
		if ( ! in_array( $env, [ 'production', 'staging' ], true ) ) {
			$env = Config::get_active_environment();
		}

		$redirect_url = add_query_arg(
			[
				'page' => 'workos',
				'tab'  => 'users',
				'env'  => $env,
			],
			admin_url( 'admin.php' )
		);

		$counts = RoleMapper::push_all_roles_to_workos();

		if ( $counts['synced'] > 0 || ( 0 === $counts['failed'] ) ) {
			add_settings_error(
				'workos_messages',
				'workos_sync_roles_success',
				sprintf(
					/* translators: 1: synced count, 2: skipped count, 3: failed count */
					__( 'Role sync complete — %1$d updated, %2$d skipped, %3$d failed.', 'integration-workos' ),
					$counts['synced'],
					$counts['skipped'],
					$counts['failed']
				),
				'success'
			);
		} else {
			add_settings_error(
				'workos_messages',
				'workos_sync_roles_error',
				sprintf(
					/* translators: 1: synced count, 2: skipped count, 3: failed count */
					__( 'Role sync completed with errors — %1$d updated, %2$d skipped, %3$d failed.', 'integration-workos' ),
					$counts['synced'],
					$counts['skipped'],
					$counts['failed']
				),
				'error'
			);
		}

		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( add_query_arg( 'settings-updated', 'true', $redirect_url ) );
		exit;
	}

	/**
	 * Add a simple text/password settings field.
	 *
	 * @param string $name        Option name.
	 * @param string $label       Field label.
	 * @param string $type        Input type.
	 * @param string $section     Section ID.
	 * @param string $description Optional help text shown below the field.
	 * @param string $page        Page slug for add_settings_field.
	 */
	private function add_field( string $name, string $label, string $type, string $section, string $description = '', string $page = 'workos' ): void {
		$field_id = str_replace( [ '[', ']' ], [ '_', '' ], $name );
		add_settings_field(
			$field_id,
			$label,
			[ $this, 'render_input' ],
			$page,
			$section,
			[
				'name'        => $name,
				'type'        => $type,
				'description' => $description,
			]
		);
	}

	/**
	 * Render a text/password input.
	 *
	 * @param array $args Field arguments.
	 */
	public function render_input( array $args ): void {
		$value = $this->get_field_value( $args['name'], '' );
		printf(
			'<input type="%s" name="%s" value="%s" class="regular-text" autocomplete="off" />',
			esc_attr( $args['type'] ),
			esc_attr( $args['name'] ),
			esc_attr( $value )
		);

		if ( ! empty( $args['description'] ) ) {
			echo '<p class="description">' . esc_html( $args['description'] ) . '</p>';
		}
	}

	/**
	 * Render a select dropdown.
	 *
	 * @param array $args Field arguments.
	 */
	public function render_select( array $args ): void {
		$value = $this->get_field_value( $args['name'], '' );
		echo '<select name="' . esc_attr( $args['name'] ) . '">';
		foreach ( $args['options'] as $key => $label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $key ),
				selected( $value, $key, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
	}

	/**
	 * Render the roles that must use two-step verification.
	 *
	 * A hidden empty value keeps an all-unchecked submit from leaving the
	 * old list in place.
	 *
	 * @return void
	 */
	public function render_mfa_required_roles(): void {
		$name     = $this->env_option( MfaSettings::OPTION_REQUIRED_ROLES );
		$selected = (array) $this->get_field_value( $name, [] );

		printf( '<input type="hidden" name="%s[]" value="" />', esc_attr( $name ) );
		echo '<fieldset>';
		foreach ( wp_roles()->get_names() as $role => $label ) {
			printf(
				'<label style="margin-right:1em"><input type="checkbox" name="%s[]" value="%s" %s /> %s</label> ',
				esc_attr( $name ),
				esc_attr( $role ),
				checked( in_array( $role, $selected, true ), true, false ),
				esc_html( translate_user_role( $label ) )
			);
		}
		echo '</fieldset>';
		echo '<p class="description">' . esc_html__( 'Members of these roles must use an authenticator app. Those without one set it up at their next sign-in. Applies when WordPress decides; you can also require it per user on their profile.', 'integration-workos' ) . '</p>';
	}

	/**
	 * Render a checkbox.
	 *
	 * @param array $args {
	 *     Field arguments.
	 *
	 *     @type string $name    Option name (supports `group[key]` syntax).
	 *     @type string $label   Checkbox label.
	 *     @type bool   $default Value shown when the option has never been saved. Defaults to false.
	 * }
	 */
	public function render_checkbox( array $args ): void {
		$value = $this->get_field_value( $args['name'], $args['default'] ?? false );
		printf(
			'<input type="hidden" name="%s" value="0" />',
			esc_attr( $args['name'] )
		);
		printf(
			'<label><input type="checkbox" name="%s" value="1" %s /> %s</label>',
			esc_attr( $args['name'] ),
			checked( $value, true, false ),
			esc_html( $args['label'] )
		);
	}

	/**
	 * Render a checkbox for a boolean setting that a wp-config.php constant can lock.
	 *
	 * When the constant is defined for the environment being edited, the
	 * checkbox is shown disabled with the constant's value, and nothing is
	 * submitted for it.
	 *
	 * @param array $args Field arguments: setting, label, description (escaped HTML; only <code> is kept).
	 */
	public function render_constant_checkbox( array $args ): void {
		$setting  = $args['setting'];
		$constant = Config::bool_constant( $setting, $this->get_editing_environment() );

		if ( '' === $constant ) {
			$this->render_checkbox(
				[
					'name'  => $this->env_option( $setting ),
					'label' => $args['label'],
				]
			);
		} else {
			printf(
				'<label><input type="checkbox" %s disabled /> %s</label> <em>%s</em>',
				checked( (bool) constant( $constant ), true, false ),
				esc_html( $args['label'] ),
				/* translators: %s: PHP constant name. */
				esc_html( sprintf( __( 'Set by %s in wp-config.php.', 'integration-workos' ), $constant ) )
			);
		}

		if ( ! empty( $args['description'] ) ) {
			echo '<p class="description">' . wp_kses( $args['description'], [ 'code' => [] ] ) . '</p>';
		}
	}

	/**
	 * Whether Re-link Protection is on for the environment being edited.
	 *
	 * @return bool
	 */
	private function is_editing_env_relink_protected(): bool {
		$constant = Config::bool_constant( 'relink_protection', $this->get_editing_environment() );

		return '' !== $constant
			? (bool) constant( $constant )
			: (bool) $this->get_editing_env_options()->get( 'relink_protection', false );
	}

	/**
	 * Render the login profile select for the identity gate's "Connect account" button.
	 */
	public function render_identity_gate_profile_select(): void {
		$name    = $this->env_option( 'identity_gate_profile' );
		$current = (string) $this->get_editing_env_options()->get( 'identity_gate_profile', Profile::DEFAULT_SLUG );

		echo '<select name="' . esc_attr( $name ) . '">';
		foreach ( App::container()->get( ProfileRepository::class )->all() as $profile ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $profile->get_slug() ),
				selected( $current, $profile->get_slug(), false ),
				esc_html( $profile->get_title() )
			);
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'The Login Profile behind the "Connect account" button.', 'integration-workos' ) . '</p>';
	}

	/**
	 * Render a user select for content reassignment.
	 *
	 * @param array $args Field arguments.
	 */
	public function render_user_select( array $args ): void {
		$value = (int) $this->get_field_value( $args['name'], 0 );
		wp_dropdown_users(
			[
				'name'             => $args['name'],
				'selected'         => $value,
				'show_option_none' => __( '— Select User —', 'integration-workos' ),
				'role__in'         => [ 'administrator', 'editor' ],
			]
		);
		echo '<p class="description">' . esc_html__( 'Content from deleted users will be reassigned to this user.', 'integration-workos' ) . '</p>';
	}

	/**
	 * Get the current value for a field, supporting array-style names.
	 *
	 * @param string $name    Option name (e.g. 'workos_production[api_key]' or 'workos_active_environment').
	 * @param mixed  $default Default value.
	 *
	 * @return mixed
	 */
	private function get_field_value( string $name, $default = '' ) {
		if ( preg_match( '/^([^\[]+)\[([^\]]+)\]$/', $name, $m ) ) {
			$option = get_option( $m[1], [] );
			return $option[ $m[2] ] ?? $default;
		}
		return get_option( $name, $default );
	}

	/**
	 * Render the organization select dropdown.
	 *
	 * Shows a prompt to configure API credentials if the plugin is not enabled.
	 * When enabled, fetches orgs from WorkOS with transient caching.
	 */
	public function render_organization_select(): void {
		$option_name = $this->env_option( 'organization_id' );

		if ( ! workos()->is_enabled() ) {
			echo '<p class="description">' . esc_html__( 'Configure API credentials and save to select an organization.', 'integration-workos' ) . '</p>';
			return;
		}

		$is_overridden = Config::is_overridden( 'organization_id' );
		$current_value = Config::get_organization_id();

		// Fetch organizations with transient cache.
		$cache_key     = $this->get_orgs_cache_key();
		$organizations = get_transient( $cache_key );
		if ( false === $organizations ) {
			$result = workos()->api()->list_organizations();

			if ( is_wp_error( $result ) ) {
				printf(
					'<p class="description workos-admin-description-error">%s %s</p>',
					esc_html__( 'Could not fetch organizations:', 'integration-workos' ),
					esc_html( $result->get_error_message() )
				);
				return;
			}

			$organizations = $result['data'] ?? [];
			set_transient( $cache_key, $organizations, 5 * MINUTE_IN_SECONDS );
		}

		if ( $is_overridden ) {
			// Find the org name for display.
			$org_name = $current_value;
			foreach ( $organizations as $org ) {
				if ( ( $org['id'] ?? '' ) === $current_value ) {
					$org_name = $org['name'] ?? $current_value;
					break;
				}
			}
			printf(
				'<input type="text" value="%s" class="regular-text" disabled /> <em>%s</em>',
				esc_attr( $org_name ),
				esc_html__( 'Set via WORKOS_ORGANIZATION_ID constant.', 'integration-workos' )
			);
			return;
		}

		echo '<span class="workos-org-select-wrapper" data-workos-org-select-wrapper>';
		echo '<select name="' . esc_attr( $option_name ) . '" id="workos-organization-id" data-workos-org-select>';
		printf( '<option value="">%s</option>', esc_html__( '— Select Organization —', 'integration-workos' ) );
		foreach ( $organizations as $org ) {
			$org_id   = $org['id'] ?? '';
			$org_name = $org['name'] ?? $org_id;
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $org_id ),
				selected( $current_value, $org_id, false ),
				esc_html( $org_name )
			);
		}
		echo '</select>';
		printf(
			' <button type="button" class="button button-secondary workos-org-refresh" data-workos-org-refresh aria-label="%1$s" title="%1$s"><span class="dashicons dashicons-update" aria-hidden="true"></span><span class="screen-reader-text">%1$s</span></button>',
			esc_attr__( 'Refresh organizations from WorkOS', 'integration-workos' )
		);
		echo '<span class="spinner workos-org-refresh-spinner" data-workos-org-refresh-spinner aria-hidden="true"></span>';
		echo '</span>';
		echo '<p class="workos-org-refresh-error description workos-admin-description-error" data-workos-org-refresh-error hidden></p>';
		printf(
			'<p><a href="#TB_inline?width=400&height=250&inlineId=workos-create-org-modal" class="thickbox">%s</a></p>',
			esc_html__( 'Create new organization', 'integration-workos' )
		);

		// Defer the modal markup to admin_footer so its inner <form> isn't
		// nested inside the outer settings form (which would break HTML5
		// constraint validation on the hidden required fields).
		if ( ! $this->create_org_modal_queued ) {
			add_action( 'admin_footer', [ $this, 'render_create_org_modal' ] );
			$this->create_org_modal_queued = true;
		}
	}

	/**
	 * Render the hidden Thickbox modal for creating an organization.
	 *
	 * Hooked to admin_footer so the inner <form> is at body-level and not
	 * nested inside the settings form on the Organization tab.
	 */
	public function render_create_org_modal(): void {
		$editing_env = $this->get_editing_environment();
		?>
		<div id="workos-create-org-modal" style="display:none">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'workos_create_org' ); ?>
				<input type="hidden" name="action" value="workos_create_org" />
				<input type="hidden" name="editing_env" value="<?php echo esc_attr( $editing_env ); ?>" />
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="workos_org_name"><?php esc_html_e( 'Organization Name', 'integration-workos' ); ?></label>
						</th>
						<td>
							<input type="text" id="workos_org_name" name="org_name" class="regular-text" required />
							<p class="description"><?php esc_html_e( 'Name for the new WorkOS organization.', 'integration-workos' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Create Organization', 'integration-workos' ), 'secondary' ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Render the hidden "Sync Roles to WorkOS" form.
	 *
	 * Hooked to admin_footer so its <form> sits at body level rather than nested
	 * inside the settings form on the Users tab. The visible submit button stays
	 * in the role-map actions row and is wired to this form via the HTML5 `form`
	 * attribute.
	 */
	public function render_role_sync_form(): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="workos-role-sync-form" style="display:none">
			<?php wp_nonce_field( 'workos_sync_roles_to_workos' ); ?>
			<input type="hidden" name="action" value="workos_sync_roles_to_workos" />
			<input type="hidden" name="editing_env" value="<?php echo esc_attr( $this->get_editing_environment() ); ?>" />
		</form>
		<?php
	}

	/**
	 * Flush the organizations transient cache.
	 */
	public function flush_organizations_cache(): void {
		foreach ( [ 'production', 'staging' ] as $env ) {
			delete_transient( 'workos_organizations_cache_' . $env );
		}
	}

	/**
	 * Render the hidden Thickbox modal listing required webhook events.
	 */
	private function render_webhook_events_modal(): void {
		$event_groups = [];

		$event_groups[ __( 'User Management', 'integration-workos' ) ] = [
			'user.created',
			'user.updated',
			'user.deleted',
		];

		$event_groups[ __( 'Directory Sync', 'integration-workos' ) ] = [
			'dsync.user.created',
			'dsync.user.updated',
			'dsync.user.deleted',
			'dsync.group.user_added',
			'dsync.group.user_removed',
		];

		$event_groups[ __( 'Organizations', 'integration-workos' ) ] = [
			'organization.created',
			'organization.updated',
			'organization_membership.created',
			'organization_membership.updated',
			'organization_membership.deleted',
		];

		$event_groups[ __( 'Connections', 'integration-workos' ) ] = [
			'connection.activated',
			'connection.deactivated',
		];

		$event_groups[ __( 'Authentication', 'integration-workos' ) ] = [
			'authentication.email_verification_succeeded',
		];

		echo '<div id="workos-webhook-events" style="display:none">';
		echo '<p>' . esc_html__( 'Subscribe to the following events when creating your webhook endpoint in the WorkOS Dashboard.', 'integration-workos' ) . '</p>';

		foreach ( $event_groups as $label => $events ) {
			echo '<h4 style="margin-bottom:4px">' . esc_html( $label ) . '</h4>';
			echo '<ul style="margin-top:0">';
			foreach ( $events as $event ) {
				echo '<li><code>' . esc_html( $event ) . '</code></li>';
			}
			echo '</ul>';
		}

		echo '</div>';
	}

	/**
	 * Fetch WorkOS organization roles for the editing environment.
	 *
	 * Calls the WorkOS API and caches the result in a 5-minute transient.
	 * Returns a slug => name map, or empty array on error.
	 *
	 * @return array<string, string> WorkOS role slug => role name.
	 */
	private function get_workos_org_roles(): array {
		$org_id = $this->get_editing_env_options()->get( 'organization_id', '' );

		if ( empty( $org_id ) ) {
			return [];
		}

		$cache_key = 'workos_org_roles_' . $org_id;
		$cached    = get_transient( $cache_key );

		if ( false !== $cached ) {
			return is_array( $cached ) ? $cached : [];
		}

		if ( ! workos()->is_enabled() ) {
			return [];
		}

		$result = workos()->api()->list_organization_roles( $org_id );

		if ( is_wp_error( $result ) || empty( $result['data'] ) ) {
			// Cache empty result briefly to avoid repeated failing calls.
			set_transient( $cache_key, [], MINUTE_IN_SECONDS );
			return [];
		}

		$roles = [];
		foreach ( $result['data'] as $role ) {
			$slug = $role['slug'] ?? '';
			$name = $role['name'] ?? $slug;
			if ( $slug ) {
				$roles[ $slug ] = $name;
			}
		}

		set_transient( $cache_key, $roles, 5 * MINUTE_IN_SECONDS );

		return $roles;
	}

	/**
	 * Render the role mapping table.
	 */
	public function render_role_map(): void {
		$map          = RoleMapper::get_role_map();
		$wp_roles     = RoleMapper::get_wp_roles();
		$workos_roles = $this->get_workos_org_roles();
		$env          = $this->get_editing_environment();
		$has_dropdown = ! empty( $workos_roles );

		$this->render_role_sync_status();

		echo '<table id="workos-role-map-table" class="widefat"><thead><tr>';
		echo '<th>' . esc_html__( 'WorkOS Role', 'integration-workos' ) . '</th>';
		echo '<th>' . esc_html__( 'WordPress Role', 'integration-workos' ) . '</th>';
		echo '<th class="workos-role-map-actions"></th>';
		echo '</tr></thead><tbody>';

		foreach ( $map as $workos_role => $wp_role ) {
			echo '<tr class="workos-role-map-row"><td>';
			if ( $has_dropdown ) {
				printf( '<select name="workos_%s[role_map][keys][]">', esc_attr( $env ) );
				echo '<option value="">' . esc_html__( '— No Role —', 'integration-workos' ) . '</option>';
				foreach ( $workos_roles as $slug => $name ) {
					printf(
						'<option value="%s" %s>%s</option>',
						esc_attr( $slug ),
						selected( $workos_role, $slug, false ),
						esc_html( $name )
					);
				}
				echo '</select>';
			} else {
				printf(
					'<input type="text" name="workos_%s[role_map][keys][]" value="%s" class="regular-text" />',
					esc_attr( $env ),
					esc_attr( $workos_role )
				);
			}
			echo '</td><td>';
			printf( '<select name="workos_%s[role_map][values][]">', esc_attr( $env ) );
			echo '<option value="">' . esc_html__( '— No Role —', 'integration-workos' ) . '</option>';
			foreach ( $wp_roles as $slug => $name ) {
				printf(
					'<option value="%s" %s>%s</option>',
					esc_attr( $slug ),
					selected( $wp_role, $slug, false ),
					esc_html( $name )
				);
			}
			echo '</select>';
			echo '</td></tr>';
		}

		// Empty row for no-JS fallback.
		echo '<tr class="workos-role-map-row"><td>';
		if ( $has_dropdown ) {
			printf( '<select name="workos_%s[role_map][keys][]">', esc_attr( $env ) );
			echo '<option value="">' . esc_html__( '— No Role —', 'integration-workos' ) . '</option>';
			foreach ( $workos_roles as $slug => $name ) {
				printf( '<option value="%s">%s</option>', esc_attr( $slug ), esc_html( $name ) );
			}
			echo '</select>';
		} else {
			printf(
				'<input type="text" name="workos_%s[role_map][keys][]" value="" class="regular-text" placeholder="%s" />',
				esc_attr( $env ),
				esc_attr__( 'New WorkOS role...', 'integration-workos' )
			);
		}
		echo '</td><td>';
		printf( '<select name="workos_%s[role_map][values][]">', esc_attr( $env ) );
		echo '<option value="">' . esc_html__( '— No Role —', 'integration-workos' ) . '</option>';
		foreach ( $wp_roles as $slug => $name ) {
			printf( '<option value="%s">%s</option>', esc_attr( $slug ), esc_html( $name ) );
		}
		echo '</select>';
		echo '</td></tr>';

		echo '</tbody></table>';

		echo '<div id="workos-role-map-actions">';

		// Add Mapping button — hidden until JS loads.
		echo '<button type="button" id="workos-role-map-add" class="button" style="display:none">';
		echo '<span class="dashicons dashicons-plus-alt2"></span> ';
		echo esc_html__( 'Add Mapping', 'integration-workos' );
		echo '</button>';

		// Sync Roles to WorkOS button — only when plugin is enabled and org is configured.
		// The actual <form> is deferred to admin_footer (see render_role_sync_form) so it is
		// not nested inside the outer options.php settings form. A nested <form> closes the
		// settings form early, orphaning the "Save Settings" button so nothing persists.
		if ( workos()->is_enabled() && ! empty( Config::get_organization_id() ) ) {
			echo '<button type="submit" form="workos-role-sync-form" class="button">';
			echo '<span class="dashicons dashicons-update"></span> ';
			echo esc_html__( 'Sync Roles to WorkOS', 'integration-workos' );
			echo '</button>';

			if ( ! $this->role_sync_form_queued ) {
				add_action( 'admin_footer', [ $this, 'render_role_sync_form' ] );
				$this->role_sync_form_queued = true;
			}
		}

		echo '</div>';

		echo '<p class="description" style="margin-top:8px">' . esc_html__( 'The "member" role is used as the default fallback.', 'integration-workos' ) . '</p>';
	}

	/**
	 * Last role sync check: what it found and when, a "Check now" button, and the schedule
	 * when Action Scheduler is available. Shows the stored result; nothing is computed here.
	 */
	private function render_role_sync_status(): void {
		if ( ! workos()->is_enabled() || empty( Config::get_organization_id() ) ) {
			return;
		}

		$result  = RoleSyncCheck::result();
		$running = RoleSyncCheck::is_running();

		if ( $running ) {
			$message = __( 'Role sync check is running in the background. Reload to see the result.', 'integration-workos' );
			$class   = 'notice-info';
		} elseif ( ! $result ) {
			$message = __( 'Roles haven\'t been checked against this role map yet.', 'integration-workos' );
			$class   = 'notice-info';
		} elseif ( $result['count'] > 0 ) {
			$message = sprintf(
				/* translators: 1: number of out-of-sync users, 2: number of members checked, 3: time since the check */
				_n(
					'%1$s of %2$s members has a WordPress role that doesn\'t match their WorkOS role mapping. Checked %3$s ago.',
					'%1$s of %2$s members have a WordPress role that doesn\'t match their WorkOS role mapping. Checked %3$s ago.',
					$result['count'],
					'integration-workos'
				),
				number_format_i18n( $result['count'] ),
				number_format_i18n( $result['members'] ),
				human_time_diff( $result['checked_at'] )
			);
			$class = 'notice-warning';
		} else {
			$message = sprintf(
				/* translators: 1: number of members checked, 2: time since the check */
				__( 'All %1$s members match the role mapping. Checked %2$s ago.', 'integration-workos' ),
				number_format_i18n( $result['members'] ),
				human_time_diff( $result['checked_at'] )
			);
			$class = 'notice-success';
		}

		printf( '<div class="notice %s inline" id="workos-role-sync-status"><p>%s ', esc_attr( $class ), esc_html( $message ) );
		if ( $result && $result['count'] > 0 ) {
			printf(
				'<a href="%s">%s</a> ',
				esc_url( admin_url( 'users.php?workos_sync_status=out_of_sync' ) ),
				esc_html__( 'View affected users', 'integration-workos' )
			);
		}
		if ( ! $running ) {
			printf(
				'<button type="submit" form="workos-role-check-form" class="button button-small">%s</button>',
				esc_html__( 'Check now', 'integration-workos' )
			);
			if ( ! $this->role_check_form_queued ) {
				add_action( 'admin_footer', [ $this, 'render_role_check_form' ] );
				$this->role_check_form_queued = true;
			}
		}
		echo '</p></div>';

		if ( RoleSyncCheck::has_action_scheduler() ) {
			$env      = $this->get_editing_environment();
			$schedule = (string) ( $this->get_editing_env_options()->all()['role_sync_schedule'] ?? 'off' );
			$labels   = [
				'off'    => __( 'Only when I click "Check now"', 'integration-workos' ),
				'hourly' => __( 'Every hour', 'integration-workos' ),
				'daily'  => __( 'Every day', 'integration-workos' ),
			];
			echo '<p><label>' . esc_html__( 'Check roles automatically:', 'integration-workos' ) . ' ';
			printf( '<select name="workos_%s[role_sync_schedule]">', esc_attr( $env ) );
			foreach ( $labels as $value => $label ) {
				printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( $schedule, $value, false ), esc_html( $label ) );
			}
			echo '</select></label> <span class="description">' . esc_html__( 'Runs in the background with Action Scheduler.', 'integration-workos' ) . '</span></p>';
		}
	}

	/**
	 * Hidden form behind "Check now" (deferred to admin_footer so it isn't nested
	 * inside the settings form).
	 */
	public function render_role_check_form(): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="workos-role-check-form" style="display:none">
			<?php wp_nonce_field( 'workos_check_role_sync' ); ?>
			<input type="hidden" name="action" value="workos_check_role_sync" />
			<input type="hidden" name="editing_env" value="<?php echo esc_attr( $this->get_editing_environment() ); ?>" />
		</form>
		<?php
	}

	/**
	 * "Check now" (admin_post action): run the role sync check, in the background when
	 * Action Scheduler is available.
	 */
	public function handle_check_role_sync(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'integration-workos' ) );
		}

		check_admin_referer( 'workos_check_role_sync' );

		$env = SuperGlobals::get_post_var( 'editing_env' ) ?? Config::get_active_environment();
		if ( ! in_array( $env, [ 'production', 'staging' ], true ) ) {
			$env = Config::get_active_environment();
		}

		$outcome = RoleSyncCheck::start();
		$result  = RoleSyncCheck::result();

		if ( 'queued' === $outcome ) {
			add_settings_error( 'workos_messages', 'workos_role_check', __( 'Role sync check started in the background.', 'integration-workos' ), 'info' );
		} elseif ( 'done' === $outcome && $result ) {
			add_settings_error(
				'workos_messages',
				'workos_role_check',
				sprintf(
					/* translators: 1: members checked, 2: out-of-sync users */
					__( 'Role sync check finished: %1$s members checked, %2$s out of sync.', 'integration-workos' ),
					number_format_i18n( $result['members'] ),
					number_format_i18n( $result['count'] )
				),
				$result['count'] > 0 ? 'warning' : 'success'
			);
		} else {
			add_settings_error( 'workos_messages', 'workos_role_check', __( 'No organization is configured, so there is nothing to check.', 'integration-workos' ), 'error' );
		}

		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect(
			add_query_arg(
				[
					'page'             => 'workos',
					'tab'              => 'users',
					'env'              => $env,
					'settings-updated' => 'true',
				],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Render the redirect URLs table for the Users tab.
	 */
	public function render_redirect_urls(): void {
		$env      = $this->get_editing_environment();
		$options  = $this->get_editing_env_options()->all();
		$raw_map  = is_array( $options['redirect_urls'] ?? null ) ? $options['redirect_urls'] : [];
		$wp_roles = RoleMapper::get_wp_roles();

		// Prepend the default fallback option.
		$all_roles = array_merge(
			[ '__default__' => __( 'Default (all roles)', 'integration-workos' ) ],
			$wp_roles
		);

		// Legacy global setting — used as default when normalizing old-format entries.
		$global_first_login = ! empty( $options['redirect_first_login_only'] );

		// Normalize entries: legacy string values become arrays.
		$map = [];
		foreach ( $raw_map as $role => $entry ) {
			if ( ! isset( $all_roles[ $role ] ) ) {
				continue;
			}
			if ( is_string( $entry ) ) {
				$map[ $role ] = [
					'url'              => $entry,
					'first_login_only' => $global_first_login,
				];
			} elseif ( is_array( $entry ) ) {
				$map[ $role ] = $entry;
			}
		}

		echo '<table id="workos-redirect-urls-table" class="widefat"><thead><tr>';
		echo '<th>' . esc_html__( 'WordPress Role', 'integration-workos' ) . '</th>';
		echo '<th>' . esc_html__( 'Redirect URL', 'integration-workos' ) . '</th>';
		echo '<th class="workos-redirect-url-first-login">' . esc_html__( 'First Login Only', 'integration-workos' ) . '</th>';
		echo '<th class="workos-redirect-url-actions"></th>';
		echo '</tr></thead><tbody>';

		$i = 0;
		foreach ( $map as $role => $entry ) {
			$url         = $entry['url'] ?? '';
			$first_login = ! empty( $entry['first_login_only'] );

			echo '<tr class="workos-redirect-url-row"><td>';
			printf( '<select name="workos_%s[redirect_urls][keys][%d]">', esc_attr( $env ), absint( $i ) );
			foreach ( $all_roles as $slug => $name ) {
				printf(
					'<option value="%s" %s>%s</option>',
					esc_attr( $slug ),
					selected( $role, $slug, false ),
					esc_html( $name )
				);
			}
			echo '</select>';
			echo '</td><td>';
			printf(
				'<input type="text" name="workos_%s[redirect_urls][values][%d]" value="%s" class="regular-text" placeholder="%s" />',
				esc_attr( $env ),
				absint( $i ),
				esc_attr( $url ),
				esc_attr__( '/welcome', 'integration-workos' )
			);
			echo '</td><td class="workos-redirect-url-first-login">';
			printf(
				'<input type="hidden" name="workos_%s[redirect_urls][first_login][%d]" value="0" />',
				esc_attr( $env ),
				absint( $i )
			);
			printf(
				'<input type="checkbox" name="workos_%s[redirect_urls][first_login][%d]" value="1" %s />',
				esc_attr( $env ),
				absint( $i ),
				checked( $first_login, true, false )
			);
			echo '</td></tr>';
			++$i;
		}

		// Empty row for adding new redirects (no-JS fallback).
		echo '<tr class="workos-redirect-url-row"><td>';
		printf( '<select name="workos_%s[redirect_urls][keys][%d]">', esc_attr( $env ), absint( $i ) );
		echo '<option value="">' . esc_html__( '— Select Role —', 'integration-workos' ) . '</option>';
		foreach ( $all_roles as $slug => $name ) {
			printf( '<option value="%s">%s</option>', esc_attr( $slug ), esc_html( $name ) );
		}
		echo '</select>';
		echo '</td><td>';
		printf(
			'<input type="text" name="workos_%s[redirect_urls][values][%d]" value="" class="regular-text" placeholder="%s" />',
			esc_attr( $env ),
			absint( $i ),
			esc_attr__( '/welcome', 'integration-workos' )
		);
		echo '</td><td class="workos-redirect-url-first-login">';
		printf(
			'<input type="hidden" name="workos_%s[redirect_urls][first_login][%d]" value="0" />',
			esc_attr( $env ),
			absint( $i )
		);
		printf(
			'<input type="checkbox" name="workos_%s[redirect_urls][first_login][%d]" value="1" />',
			esc_attr( $env ),
			absint( $i )
		);
		echo '</td></tr>';

		echo '</tbody></table>';

		// Add Redirect button — hidden until JS loads.
		echo '<button type="button" id="workos-redirect-urls-add" class="button" style="display:none">';
		echo '<span class="dashicons dashicons-plus-alt2"></span> ';
		echo esc_html__( 'Add Redirect', 'integration-workos' );
		echo '</button>';

		echo '<p class="description" style="margin-top:8px">' . esc_html__( 'Enter a URL or path (e.g. /welcome) to redirect users to after login, per role. Use "Default (all roles)" as a fallback for roles without a specific redirect.', 'integration-workos' ) . '</p>';
	}

	/**
	 * Render the logout redirect URLs table for the Users tab.
	 */
	public function render_logout_redirect_urls(): void {
		$env      = $this->get_editing_environment();
		$options  = $this->get_editing_env_options()->all();
		$raw_map  = is_array( $options['logout_redirect_urls'] ?? null ) ? $options['logout_redirect_urls'] : [];
		$wp_roles = RoleMapper::get_wp_roles();

		// Prepend the default fallback option.
		$all_roles = array_merge(
			[ '__default__' => __( 'Default (all roles)', 'integration-workos' ) ],
			$wp_roles
		);

		// Filter to only valid roles (including __default__).
		$map = [];
		foreach ( $raw_map as $role => $url ) {
			if ( ! isset( $all_roles[ $role ] ) ) {
				continue;
			}
			if ( is_string( $url ) ) {
				$map[ $role ] = $url;
			}
		}

		echo '<table id="workos-logout-redirect-urls-table" class="widefat"><thead><tr>';
		echo '<th>' . esc_html__( 'WordPress Role', 'integration-workos' ) . '</th>';
		echo '<th>' . esc_html__( 'Redirect URL', 'integration-workos' ) . '</th>';
		echo '<th class="workos-logout-redirect-url-actions"></th>';
		echo '</tr></thead><tbody>';

		$i = 0;
		foreach ( $map as $role => $url ) {
			echo '<tr class="workos-logout-redirect-url-row"><td>';
			printf( '<select name="workos_%s[logout_redirect_urls][keys][%d]">', esc_attr( $env ), absint( $i ) );
			foreach ( $all_roles as $slug => $name ) {
				printf(
					'<option value="%s" %s>%s</option>',
					esc_attr( $slug ),
					selected( $role, $slug, false ),
					esc_html( $name )
				);
			}
			echo '</select>';
			echo '</td><td>';
			printf(
				'<input type="text" name="workos_%s[logout_redirect_urls][values][%d]" value="%s" class="regular-text" placeholder="%s" />',
				esc_attr( $env ),
				absint( $i ),
				esc_attr( $url ),
				esc_attr__( '/goodbye', 'integration-workos' )
			);
			echo '</td></tr>';
			++$i;
		}

		// Empty row for adding new redirects (no-JS fallback).
		echo '<tr class="workos-logout-redirect-url-row"><td>';
		printf( '<select name="workos_%s[logout_redirect_urls][keys][%d]">', esc_attr( $env ), absint( $i ) );
		echo '<option value="">' . esc_html__( '— Select Role —', 'integration-workos' ) . '</option>';
		foreach ( $all_roles as $slug => $name ) {
			printf( '<option value="%s">%s</option>', esc_attr( $slug ), esc_html( $name ) );
		}
		echo '</select>';
		echo '</td><td>';
		printf(
			'<input type="text" name="workos_%s[logout_redirect_urls][values][%d]" value="" class="regular-text" placeholder="%s" />',
			esc_attr( $env ),
			absint( $i ),
			esc_attr__( '/goodbye', 'integration-workos' )
		);
		echo '</td></tr>';

		echo '</tbody></table>';

		// Add Redirect button — hidden until JS loads.
		echo '<button type="button" id="workos-logout-redirect-urls-add" class="button" style="display:none">';
		echo '<span class="dashicons dashicons-plus-alt2"></span> ';
		echo esc_html__( 'Add Redirect', 'integration-workos' );
		echo '</button>';

		echo '<p class="description" style="margin-top:8px">' . esc_html__( 'Enter a URL or path (e.g. /goodbye) to redirect users to after logout, per role. Use "Default (all roles)" as a fallback for roles without a specific redirect.', 'integration-workos' ) . '</p>';
	}

	/**
	 * Sanitize the redirect URLs map from the form submission.
	 *
	 * @param mixed $input Raw form input.
	 *
	 * @return array Sanitized redirect URL map.
	 */
	public function sanitize_redirect_urls( $input ): array {
		if ( ! is_array( $input ) || empty( $input['keys'] ) || empty( $input['values'] ) ) {
			if ( is_array( $input ) && ! isset( $input['keys'] ) ) {
				// Existing flat or structured map from DB — pass through.
				$sanitized = [];
				foreach ( $input as $key => $value ) {
					$key = sanitize_text_field( $key );
					if ( ! $key ) {
						continue;
					}
					if ( is_array( $value ) ) {
						$url = sanitize_text_field( $value['url'] ?? '' );
						if ( $url ) {
							$sanitized[ $key ] = [
								'url'              => $url,
								'first_login_only' => rest_sanitize_boolean( $value['first_login_only'] ?? false ),
							];
						}
					} else {
						$value = sanitize_text_field( $value );
						if ( $value ) {
							$sanitized[ $key ] = [
								'url'              => $value,
								'first_login_only' => false,
							];
						}
					}
				}
				return $sanitized;
			}
			return [];
		}

		$map = [];
		foreach ( $input['keys'] as $i => $key ) {
			$key   = sanitize_text_field( $key );
			$value = sanitize_text_field( $input['values'][ $i ] ?? '' );
			if ( $key && $value ) {
				$map[ $key ] = [
					'url'              => $value,
					'first_login_only' => rest_sanitize_boolean( $input['first_login'][ $i ] ?? false ),
				];
			}
		}

		return $map;
	}

	/**
	 * Sanitize the logout redirect URLs map from the form submission.
	 *
	 * @param mixed $input Raw form input.
	 *
	 * @return array Sanitized logout redirect URL map (role → URL string).
	 */
	public function sanitize_logout_redirect_urls( $input ): array {
		if ( ! is_array( $input ) || empty( $input['keys'] ) || empty( $input['values'] ) ) {
			// Existing flat map from DB — pass through.
			if ( is_array( $input ) && ! isset( $input['keys'] ) ) {
				$sanitized = [];
				foreach ( $input as $key => $value ) {
					$key   = sanitize_text_field( $key );
					$value = sanitize_text_field( $value );
					if ( $key && $value ) {
						$sanitized[ $key ] = $value;
					}
				}
				return $sanitized;
			}
			return [];
		}

		$map = [];
		foreach ( $input['keys'] as $i => $key ) {
			$key   = sanitize_text_field( $key );
			$value = sanitize_text_field( $input['values'][ $i ] ?? '' );
			if ( $key && $value ) {
				$map[ $key ] = $value;
			}
		}

		return $map;
	}

	/**
	 * Sanitize an environment options array (production or staging).
	 *
	 * Uses merge semantics: reads existing option from DB, sanitizes each
	 * submitted key by type, then merges so non-submitted keys (from other tabs)
	 * are preserved.
	 *
	 * @param mixed $input Raw form input.
	 *
	 * @return array Sanitized options.
	 */
	public function sanitize_environment_options( $input ): array {
		// Determine which option is being saved from the current filter name.
		$option_name = str_replace( 'sanitize_option_', '', current_filter() );
		$existing    = get_option( $option_name, [] );

		if ( ! is_array( $existing ) ) {
			$existing = [];
		}

		if ( ! is_array( $input ) || empty( $input ) ) {
			return $existing;
		}

		$sanitized = [];

		// Text fields.
		$text_keys = [ 'api_key', 'client_id', 'webhook_secret', 'organization_id', 'environment_id' ];
		foreach ( $text_keys as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$sanitized[ $key ] = sanitize_text_field( $input[ $key ] );
			}
		}

		// Enumerated choice fields.
		$choices = [
			'login_mode'         => [ 'custom', 'redirect', 'headless' ],
			'deprovision_action' => [ 'deactivate', 'demote', 'delete' ],
			'role_sync_schedule' => array_keys( RoleSyncCheck::SCHEDULES ),
			'mfa_mode'           => MfaSettings::modes(),
		];
		foreach ( $choices as $key => $allowed ) {
			if ( isset( $input[ $key ] ) && in_array( $input[ $key ], $allowed, true ) ) {
				$sanitized[ $key ] = $input[ $key ];
			}
		}

		// Boolean fields.
		$bool_keys = [ 'allow_password_fallback', 'audit_logging_enabled', 'wp_password_fallback_email_confirmation', 'allow_magic_code_registration', 'allow_legacy_magic_code_registration', 'relink_protection', 'require_linked_identity', MfaSettings::OPTION_TRUST_SSO ];
		foreach ( $bool_keys as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$sanitized[ $key ] = rest_sanitize_boolean( $input[ $key ] );
			}
		}

		// Login profile slug for the identity gate.
		if ( isset( $input['identity_gate_profile'] ) ) {
			$slug                               = sanitize_title( $input['identity_gate_profile'] );
			$sanitized['identity_gate_profile'] = '' !== $slug ? $slug : Profile::DEFAULT_SLUG;
		}

		// Roles that must use two-step verification.
		if ( isset( $input[ MfaSettings::OPTION_REQUIRED_ROLES ] ) ) {
			$sanitized[ MfaSettings::OPTION_REQUIRED_ROLES ] = array_values(
				array_intersect( (array) $input[ MfaSettings::OPTION_REQUIRED_ROLES ], array_keys( wp_roles()->get_names() ) )
			);
		}

		// Integer fields.
		if ( isset( $input['reassign_user'] ) ) {
			$sanitized['reassign_user'] = absint( $input['reassign_user'] );
		}

		// Role map.
		if ( isset( $input['role_map'] ) ) {
			$sanitized['role_map'] = $this->sanitize_role_map( $input['role_map'] );
		}

		// Redirect URLs.
		if ( isset( $input['redirect_urls'] ) ) {
			$sanitized['redirect_urls'] = $this->sanitize_redirect_urls( $input['redirect_urls'] );
		}

		// Logout Redirect URLs.
		if ( isset( $input['logout_redirect_urls'] ) ) {
			$sanitized['logout_redirect_urls'] = $this->sanitize_logout_redirect_urls( $input['logout_redirect_urls'] );
		}

		return array_merge( $existing, $sanitized );
	}

	/**
	 * Sanitize the role map from the form submission.
	 *
	 * @param mixed $input Raw form input.
	 *
	 * @return array Sanitized role map.
	 */
	public function sanitize_role_map( $input ): array {
		if ( ! is_array( $input ) || empty( $input['keys'] ) || empty( $input['values'] ) ) {
			// If it's already a flat map (e.g. from existing DB), pass through.
			if ( is_array( $input ) && ! isset( $input['keys'] ) ) {
				return array_map( 'sanitize_text_field', $input );
			}
			return [];
		}

		$map = [];
		foreach ( $input['keys'] as $i => $key ) {
			$key   = sanitize_text_field( $key );
			$value = sanitize_text_field( $input['values'][ $i ] ?? '' );
			if ( $key && $value ) {
				$map[ $key ] = $value;
			}
		}

		return $map;
	}

	/**
	 * Add a Settings link to the plugin row.
	 *
	 * @param array $links Existing links.
	 *
	 * @return array
	 */
	public function action_links( array $links ): array {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=workos' ) ),
			esc_html__( 'Settings', 'integration-workos' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * Add plugin row meta links.
	 *
	 * @param array  $plugin_meta Existing meta links.
	 * @param string $plugin_file Plugin file path.
	 *
	 * @return array Modified meta links.
	 */
	public function row_meta( array $plugin_meta, string $plugin_file ): array {
		if ( WORKOS_BASENAME !== $plugin_file ) {
			return $plugin_meta;
		}

		$plugin_meta[] = sprintf(
			'<a href="%1$s" target="_blank"><span class="dashicons dashicons-editor-help" aria-hidden="true" style="font-size:16px;line-height:1.3"></span>%2$s</a>',
			esc_url( 'https://github.com/bordoni/integration-workos/issues' ),
			esc_html__( 'Support', 'integration-workos' )
		);

		$plugin_meta[] = sprintf(
			'<a href="%1$s" target="_blank"><span class="dashicons dashicons-money-alt" aria-hidden="true" style="font-size:16px;line-height:1.3"></span>%2$s</a>',
			esc_url( 'https://bordoni.me/r/sponsor' ),
			esc_html__( 'Sponsor', 'integration-workos' )
		);

		return $plugin_meta;
	}

	/**
	 * Customize the left admin footer text on WorkOS pages.
	 *
	 * @param string $text Default footer text.
	 *
	 * @return string
	 */
	public function footer_text( string $text ): string {
		if ( ! $this->is_workos_screen() ) {
			return $text;
		}

		return sprintf(
			'<a href="%1$s" target="_blank">%2$s</a> | %3$s',
			esc_url( 'https://github.com/bordoni/integration-workos/issues' ),
			esc_html__( 'Contact Support', 'integration-workos' ),
			str_replace(
				[ '[stars]', '[wp.org]' ],
				[
					'<a target="_blank" href="https://wordpress.org/support/plugin/integration-workos/reviews/#new-post">&#9733;&#9733;&#9733;&#9733;&#9733;</a>',
					'<a target="_blank" href="https://wordpress.org/plugins/integration-workos/">wordpress.org</a>',
				],
				__( 'Add your [stars] on [wp.org] to spread the love.', 'integration-workos' )
			)
		);
	}

	/**
	 * Customize the right admin footer text on WorkOS pages.
	 *
	 * @param string $text Default footer text.
	 *
	 * @return string
	 */
	public function footer_update( string $text ): string {
		if ( ! $this->is_workos_screen() ) {
			return $text;
		}

		$sponsor = sprintf(
			'<a href="%2$s" title="%3$s" target="_blank"><span class="dashicons dashicons-money-alt" aria-hidden="true"></span> %1$s</a> | ',
			esc_html__( 'Sponsor', 'integration-workos' ),
			esc_url( 'https://bordoni.me/r/sponsor' ),
			esc_attr__( 'Sponsor the project', 'integration-workos' )
		);

		$version = sprintf(
			'<a href="%2$s" title="%3$s">%1$s</a>',
			esc_html__( 'Version: ', 'integration-workos' ) . esc_attr( workos()->getVersion() ),
			esc_url( admin_url( 'admin.php?page=workos-changelog&version=' . workos()->getVersion() ) ),
			esc_attr__( 'View what changed in this version', 'integration-workos' )
		);

		return $sponsor . $version;
	}

	/**
	 * Check whether the current admin screen belongs to the WorkOS plugin.
	 *
	 * @return bool
	 */
	private function is_workos_screen(): bool {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return false;
		}

		return 'toplevel_page_workos' === $screen->id
			|| str_starts_with( $screen->id, 'workos_page_' );
	}
}
