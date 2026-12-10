<?php
/**
 * Main plugin orchestrator.
 *
 * Loaded directly by integration-workos.php before the Composer autoloader
 * is available, so this file must NOT rely on autoloading.
 *
 * @package WorkOS
 */

namespace WorkOS;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class — bootstraps the DI container and boots all subsystems.
 */
class Plugin {

	/**
	 * Plugin instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Plugin file path.
	 *
	 * @var string
	 */
	private string $file;

	/**
	 * Plugin directory path.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Plugin URL.
	 *
	 * @var string
	 */
	private string $url;

	/**
	 * Plugin basename.
	 *
	 * @var string
	 */
	private string $basename;

	/**
	 * Plugin version.
	 *
	 * @var string
	 */
	private string $version = '1.1.0-rc1';

	/**
	 * Container instance.
	 *
	 * @var Contracts\Container|null
	 */
	private ?Contracts\Container $container = null;

	/**
	 * Constructor.
	 */
	protected function __construct() {
	}

	/**
	 * Bootstrap the plugin.
	 *
	 * Called at file load time to store the plugin file path,
	 * register lifecycle hooks, and return the callable for `plugins_loaded`.
	 *
	 * @param string $file Absolute path to the main plugin file.
	 *
	 * @return callable
	 */
	public static function bootstrap( string $file ): callable {
		$plugin       = new self();
		$plugin->file = $file;

		register_activation_hook( $file, [ static::class, 'activate' ] );
		register_deactivation_hook( $file, [ static::class, 'deactivate' ] );

		return [ $plugin, 'init' ];
	}

	/**
	 * Get the plugin instance.
	 *
	 * @return self|null
	 */
	public static function instance(): ?self {
		return self::$instance;
	}

	/**
	 * Initialize the plugin.
	 *
	 * Fired on `plugins_loaded`.
	 *
	 * @return void
	 */
	public function init(): void {
		// Prevent multiple initializations.
		if ( null !== self::$instance ) {
			return;
		}

		self::$instance = $this;

		// PHP version gate.
		if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
			add_action(
				'admin_notices',
				static function () {
					printf(
						'<div class="notice notice-error"><p>%s</p></div>',
						esc_html__( 'Integration with WorkOS requires PHP 7.4 or later.', 'integration-workos' )
					);
				}
			);
			return;
		}

		// Set plugin paths.
		$this->dir      = plugin_dir_path( $this->file );
		$this->url      = plugin_dir_url( $this->file );
		$this->basename = plugin_basename( $this->file );

		// Plugin constants.
		define( 'WORKOS_VERSION', $this->version );
		define( 'WORKOS_FILE', $this->file );
		define( 'WORKOS_DIR', $this->dir );
		define( 'WORKOS_URL', $this->url );
		define( 'WORKOS_BASENAME', $this->basename );

		// Load Composer autoloader.
		if ( ! $this->loadAutoloader() ) {
			return;
		}

		// Load vendor-prefixed dependencies.
		$this->loadPrefixedAutoloader();

		// Global helper functions.
		require_once $this->dir . 'src/includes/functions-helpers.php';

		// Initialize container.
		$this->initializeContainer();

		// Bootstrap application.
		$this->bootstrapApp();
	}

	/**
	 * Defaults that only new installs get, so an upgrade never changes how an
	 * existing site behaves. Re-link Protection starts on: a new site has no
	 * accounts that rely on email auto-linking moving an existing link.
	 *
	 * Writes only keys the environment rows don't already have.
	 *
	 * @return void
	 */
	public static function seed_new_install_defaults(): void {
		foreach ( [ 'production', 'staging' ] as $env ) {
			$options = get_option( "workos_{$env}", [] );
			$options = is_array( $options ) ? $options : [];

			if ( ! array_key_exists( 'relink_protection', $options ) ) {
				$options['relink_protection'] = true;
				update_option( "workos_{$env}", $options );
			}
		}
	}

	/**
	 * Plugin activation callback.
	 *
	 * @return void
	 */
	public static function activate(): void {
		$dir        = plugin_dir_path( __DIR__ . '/../../integration-workos.php' );
		$autoloader = $dir . 'vendor/autoload.php';

		if ( file_exists( $autoloader ) ) {
			require_once $autoloader;
		}

		// No schema version yet means the plugin has never been set up on this site.
		$fresh_install = false === get_option( 'workos_db_version', false );

		Database\Schema::activate();

		if ( $fresh_install ) {
			self::seed_new_install_defaults();
		}

		/*
		 * Register rewrite rules before flushing so they all get persisted:
		 *  - /workos/callback  (OAuth callback for both AuthKit-redirect and custom modes).
		 *  - /workos/login/{profile}  (dedicated frontend login page).
		 */
		Auth\Login::register_rewrite();
		Auth\AuthKit\FrontendRoute::register_rewrite();
		// Clear the cached custom-paths signature so the post-activation
		// `init` re-derives the rules and flushes once more if needed.
		delete_option( Auth\AuthKit\FrontendRoute::SIGNATURE_OPTION );
		flush_rewrite_rules();

		// Seed the reserved default Login Profile so wp-login.php takeover
		// has a profile to render against on first run. Registering the CPT
		// here is safe because the post type is non-public and purely a
		// storage vehicle — WordPress does not need to know about it to
		// persist posts.
		$profile_repository = new Auth\AuthKit\ProfileRepository();
		$profile_repository->register_post_type();
		$profile_repository->ensure_default();
	}

	/**
	 * Plugin deactivation callback.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		flush_rewrite_rules();
	}

	/**
	 * Get the API client from the container.
	 *
	 * @return Api\Client
	 */
	public function api(): Api\Client {
		return $this->container->get( Api\Client::class );
	}

	/**
	 * Check if the plugin is configured and enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return ! empty( Config::get_api_key() )
			&& ! empty( Config::get_client_id() )
			&& ! empty( Config::get_environment_id() );
	}

	/**
	 * Get a plugin option with a default.
	 *
	 * @param string $key           Option key (without workos_ prefix).
	 * @param mixed  $default_value Default value.
	 *
	 * @return mixed
	 */
	public function option( string $key, $default_value = '' ) {
		$env   = Config::get_active_environment();
		$class = 'staging' === $env ? Options\Staging::class : Options\Production::class;

		return $this->container->get( $class )->get( $key, $default_value );
	}

	/**
	 * Get the plugin file path.
	 *
	 * @return string
	 */
	public function getFile(): string {
		return $this->file;
	}

	/**
	 * Get the plugin directory path.
	 *
	 * @return string
	 */
	public function getDir(): string {
		return $this->dir;
	}

	/**
	 * Get the plugin URL.
	 *
	 * @return string
	 */
	public function getUrl(): string {
		return $this->url;
	}

	/**
	 * Get the plugin basename.
	 *
	 * @return string
	 */
	public function getBasename(): string {
		return $this->basename;
	}

	/**
	 * Get the plugin version.
	 *
	 * @return string
	 */
	public function getVersion(): string {
		return $this->version;
	}

	/**
	 * Get the container instance.
	 *
	 * @return Contracts\Container|null
	 */
	public function getContainer(): ?Contracts\Container {
		return $this->container;
	}

	/**
	 * Load the Composer autoloader.
	 *
	 * @return bool True if autoloader was loaded successfully.
	 */
	private function loadAutoloader(): bool {
		$autoloader = $this->dir . 'vendor/autoload.php';

		if ( ! file_exists( $autoloader ) ) {
			add_action(
				'admin_notices',
				static function () {
					printf(
						'<div class="notice notice-error"><p>%s</p></div>',
						esc_html__( 'Integration with WorkOS: Composer autoloader not found. Please run `composer install`.', 'integration-workos' )
					);
				}
			);
			return false;
		}

		require_once $autoloader;

		return true;
	}

	/**
	 * Load the vendor-prefixed autoloader.
	 *
	 * @return void
	 */
	private function loadPrefixedAutoloader(): void {
		$prefixed = $this->dir . 'vendor/prefixed/autoload.php';

		if ( file_exists( $prefixed ) ) {
			require_once $prefixed;
		}
	}

	/**
	 * Initialize the DI container.
	 *
	 * @return void
	 */
	private function initializeContainer(): void {
		$this->container = new Contracts\Container();

		// Bind the plugin instance.
		$this->container->singleton( self::class, $this );

		// Register Api\Client as a lazy singleton.
		$this->container->singleton(
			Api\Client::class,
			static function () {
				return new Api\Client(
					Config::get_api_key(),
					Config::get_client_id()
				);
			}
		);

		// Register Options singletons.
		$this->container->singleton( Options\Production::class );
		$this->container->singleton( Options\Staging::class );
		$this->container->singleton( Options\Global_Options::class );

		// Set the container globally via the App facade.
		App::setContainer( $this->container );
	}

	/**
	 * Bootstrap the application.
	 *
	 * @return void
	 */
	private function bootstrapApp(): void {
		// Ensure schema is current.
		Database\Schema::maybe_upgrade();

		// Seed DB from any wp-config.php constants so the admin UI reflects them.
		Config::sync_constants_to_db();

		// Register the main controller.
		$this->container->register( Controller::class );
	}
}
