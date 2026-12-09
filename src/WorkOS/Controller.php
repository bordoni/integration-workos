<?php
/**
 * Main Controller
 *
 * @package WorkOS
 */

namespace WorkOS;

use WorkOS\Contracts\Controller as BaseController;
use WorkOS\Admin\AdminBar;
use WorkOS\Admin\Controller as AdminController;
use WorkOS\Admin\LoginProfiles\Controller as LoginProfilesAdminController;
use WorkOS\Admin\Users\Controller as UsersAdminController;
use WorkOS\Auth\AuthKit\Controller as AuthKitController;
use WorkOS\Auth\Controller as AuthController;
use WorkOS\Auth\PasswordResetAdmin\Controller as PasswordResetAdminController;
use WorkOS\Auth\ChangeEmail\Controller as ChangeEmailController;
use WorkOS\Mfa\Controller as MfaController;
use WorkOS\REST\Controller as RESTController;
use WorkOS\Webhook\Controller as WebhookController;
use WorkOS\Sync\Controller as SyncController;
use WorkOS\Email\Controller as EmailController;
use WorkOS\Http\Controller as HttpController;
use WorkOS\Organization\Controller as OrganizationController;
use WorkOS\RateLimit\Controller as RateLimitController;
use WorkOS\CLI\Controller as CLIController;
use WorkOS\UI\Controller as UIController;
use WorkOS\ActivityLog\Controller as ActivityLogController;

/**
 * Main controller — registers all feature controllers.
 */
class Controller extends BaseController {

	/**
	 * Register all feature controllers.
	 *
	 * @return void
	 */
	protected function doRegister(): void {
		// Plugin capabilities resolve on every request (admin, REST, front
		// end shortcodes), so map them before any feature checks one.
		$this->container->singleton( Capabilities::class );
		$this->container->get( Capabilities::class )->register();

		// Bind shared sync services before admin constructors resolve them.
		$this->container->singleton( Sync\RoleMapper::class );
		$this->container->singleton( Sync\Membership\MembershipReader::class );
		$this->container->singleton( Sync\Membership\OrganizationResolver::class );
		$this->container->singleton( Sync\Membership\MembershipState::class );
		$this->container->singleton( Sync\Membership\MembershipWriter::class );
		$this->container->singleton( Sync\MembershipSync::class );
		$this->container->singleton( Sync\UserSync::class );

		// Ahead of the features that resolve these at construction.
		$this->container->register( HttpController::class );
		$this->container->register( EmailController::class );
		$this->container->register( RateLimitController::class );
		$this->container->register( MfaController::class );

		$this->container->register( AdminController::class );
		$this->container->register( AuthKitController::class );
		$this->container->register( LoginProfilesAdminController::class );
		$this->container->register( UsersAdminController::class );
		$this->container->register( AuthController::class );
		$this->container->register( PasswordResetAdminController::class );
		$this->container->register( ChangeEmailController::class );
		$this->container->register( RESTController::class );
		$this->container->register( WebhookController::class );
		$this->container->register( SyncController::class );
		$this->container->register( OrganizationController::class );
		$this->container->register( CLIController::class );
		$this->container->register( UIController::class );
		$this->container->register( ActivityLogController::class );

		// Admin bar shows on both admin and frontend, so register at the main level.
		$this->container->singleton( AdminBar::class );
		$this->container->get( AdminBar::class );
	}

	/**
	 * Unregister.
	 *
	 * @return void
	 */
	protected function doUnregister(): void {
	}
}
