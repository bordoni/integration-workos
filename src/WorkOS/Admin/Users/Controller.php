<?php
/**
 * Users admin controller.
 *
 * @package WorkOS\Admin\Users
 */

namespace WorkOS\Admin\Users;

use WorkOS\Contracts\Controller as BaseController;

/**
 * Wires the WorkOS Users admin page (React list of WorkOS users) and its
 * supporting REST endpoint. Always active — the REST routes need to be
 * registered during `rest_api_init` regardless of admin context, and the
 * AdminPage is gated internally via the `admin_menu` / `admin_enqueue_scripts`
 * hooks plus a `workos_view_users` capability check (maps to
 * `manage_options`; see {@see \WorkOS\Capabilities}).
 */
class Controller extends BaseController {

	/**
	 * Register the components.
	 *
	 * @return void
	 */
	protected function doRegister(): void {
		$this->container->singleton( RestApi::class );
		$this->container->get( RestApi::class );

		// "Sign-in lockouts" lookup on the same screen.
		$this->container->singleton( LockoutsRestApi::class );
		$this->container->get( LockoutsRestApi::class );

		$this->container->singleton( AdminPage::class );
		$this->container->get( AdminPage::class )->register();
	}

	/**
	 * Unregister.
	 *
	 * @return void
	 */
	protected function doUnregister(): void {
	}
}
