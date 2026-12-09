<?php
/**
 * Tests for the Diagnostics page's PHP and schema checks.
 *
 * @package WorkOS\Tests\Wpunit
 */

namespace WorkOS\Tests\Wpunit;

use lucatume\WPBrowser\TestCase\WPTestCase;
use WorkOS\Admin\DiagnosticsPage;
use WorkOS\Database\Schema;

/**
 * @covers \WorkOS\Admin\DiagnosticsPage
 */
class DiagnosticsChecksTest extends WPTestCase {

	/**
	 * Run one private check.
	 *
	 * @param string $method Check method name.
	 * @return array{label: string, pass: bool, detail: string}
	 */
	private function check( string $method ): array {
		$method = new \ReflectionMethod( DiagnosticsPage::class, $method );
		$method->setAccessible( true );

		return $method->invoke( new DiagnosticsPage() );
	}

	/**
	 * The schema check compares against the schema the plugin ships.
	 */
	public function test_schema_check_uses_the_current_schema_version(): void {
		update_option( 'workos_db_version', Schema::CURRENT_VERSION );
		$current = $this->check( 'check_schema_version' );

		update_option( 'workos_db_version', Schema::CURRENT_VERSION - 1 );
		$behind = $this->check( 'check_schema_version' );

		$this->assertTrue( $current['pass'] );
		$this->assertStringContainsString( 'Current: ' . Schema::CURRENT_VERSION, $current['detail'] );
		$this->assertFalse( $behind['pass'] );
	}

	/**
	 * The PHP check asks for the version in the plugin header.
	 */
	public function test_php_check_matches_the_plugin_header(): void {
		$header = get_file_data( WORKOS_FILE, [ 'requires_php' => 'Requires PHP' ] )['requires_php'];

		$result = $this->check( 'check_php_version' );

		$this->assertStringContainsString( "requires {$header}+", $result['detail'] );
		$this->assertTrue( $result['pass'] );
	}
}
