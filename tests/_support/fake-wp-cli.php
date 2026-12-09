<?php
/**
 * Minimal WP-CLI doubles so wpunit tests can call CLI command methods.
 *
 * WP-CLI isn't installed in the test environment. `WP_CLI::error()` throws
 * instead of exiting, like the real one under `exit = false`. Output is kept
 * twice for assertions: as text lines in `WP_CLI::$log` and as
 * `[ type, text ]` pairs in `WP_CLI::$messages`; `WP_CLI\Formatter` records
 * display_items() calls. The `WP_CLI` constant is never defined, so the
 * plugin's CLI controller stays inactive. Each class is declared only when
 * the real one is absent.
 *
 * @package WorkOS\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile, Generic.Classes.DuplicateClassName, Squiz.Commenting

namespace WP_CLI {

	if ( ! class_exists( ExitException::class, false ) ) {
		class ExitException extends \RuntimeException {}
	}

	if ( ! class_exists( Formatter::class, false ) ) {
		class Formatter {
			/** @var array<int, array{format:string, fields:array, items:array}> */
			public static array $displayed = [];

			private string $format;

			/** @var array<int, string> */
			private array $fields;

			public function __construct( &$assoc_args, $fields = null, $prefix = false ) {
				$this->format = (string) ( $assoc_args['format'] ?? 'table' );
				$this->fields = is_array( $fields ) ? $fields : [];
			}

			public function display_items( $items ): void {
				self::$displayed[] = [
					'format' => $this->format,
					'fields' => $this->fields,
					'items'  => $items,
				];
			}
		}
	}
}

namespace {

	if ( ! class_exists( 'WP_CLI_Command', false ) ) {
		class WP_CLI_Command {}
	}

	if ( ! class_exists( 'WP_CLI', false ) ) {
		class WP_CLI_Error_Exception extends \WP_CLI\ExitException {}

		class WP_CLI {
			/** @var string[] */
			public static array $log = [];

			/** @var array<int, array{0:string,1:string}> */
			public static array $messages = [];

			public static function reset(): void {
				self::$log                    = [];
				self::$messages               = [];
				\WP_CLI\Formatter::$displayed = [];
			}

			public static function log( $message ): void {
				self::$log[]      = (string) $message;
				self::$messages[] = [ 'log', (string) $message ];
			}

			public static function warning( $message ): void {
				self::$log[]      = 'Warning: ' . $message;
				self::$messages[] = [ 'warning', (string) $message ];
			}

			public static function success( $message ): void {
				self::$log[]      = 'Success: ' . $message;
				self::$messages[] = [ 'success', (string) $message ];
			}

			public static function error( $message ): void {
				$text             = $message instanceof \WP_Error ? $message->get_error_message() : (string) $message;
				self::$log[]      = 'Error: ' . $text;
				self::$messages[] = [ 'error', $text ];
				throw new WP_CLI_Error_Exception( $text );
			}

			public static function confirm( $question, $assoc_args = [] ): void {}

			public static function add_command( ...$args ): void {}
		}
	}
}
