<?php
declare( strict_types=1 );

/**
 * PHPUnit bootstrap — no WordPress core required.
 * Registers autoloaders, stubs WP globals, and defines constants.
 */

define( 'STONEWRIGHT_DIR', dirname( __DIR__ ) . '/' );

$stonewright_test_root = sys_get_temp_dir() . '/stonewright-test-' . getmypid();

register_shutdown_function(
	static function () use ( $stonewright_test_root ): void {
		if ( ! is_dir( $stonewright_test_root ) ) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $stonewright_test_root, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				@rmdir( $item->getPathname() );
			} else {
				@unlink( $item->getPathname() );
			}
		}
		@rmdir( $stonewright_test_root );
	}
);

if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	$test_content_dir = $stonewright_test_root . '/wp-content';
	if ( ! is_dir( $test_content_dir ) ) {
		mkdir( $test_content_dir, 0700, true );
	}
	define( 'WP_CONTENT_DIR', $test_content_dir );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', WP_CONTENT_DIR . '/' );
}

$stonewright_test_admin_include_dir = ABSPATH . 'wp-admin/includes';
if ( ! is_dir( $stonewright_test_admin_include_dir ) ) {
	mkdir( $stonewright_test_admin_include_dir, 0700, true );
}
foreach ( [ 'file.php', 'media.php', 'image.php', 'plugin.php', 'upgrade.php', 'class-wp-site-health.php' ] as $stonewright_test_include_file ) {
	$stonewright_test_include_path = $stonewright_test_admin_include_dir . '/' . $stonewright_test_include_file;
	if ( ! file_exists( $stonewright_test_include_path ) ) {
		file_put_contents( $stonewright_test_include_path, "<?php\n" );
	}
}

// WordPress upgrade.php provides dbDelta(); the test harness has no real DB.
if ( ! function_exists( 'dbDelta' ) ) {
	/**
	 * @param string|array<int, string> $queries
	 * @return array<string, string>
	 */
	function dbDelta( $queries = '', $execute = true ): array {
		$serialized = is_array( $queries ) ? implode( "\n", $queries ) : (string) $queries;
		$GLOBALS['stonewright_test_dbdelta_queries'] ??= [];
		$GLOBALS['stonewright_test_dbdelta_queries'][] = $serialized;
		return [];
	}
}

if ( ! defined( 'STONEWRIGHT_VERSION' ) ) {
	define( 'STONEWRIGHT_VERSION', '0.0.0-test' );
}

if ( ! defined( 'STONEWRIGHT_MIN_PHP' ) ) {
	define( 'STONEWRIGHT_MIN_PHP', '8.1' );
}

if ( ! defined( 'STONEWRIGHT_MIN_WP' ) ) {
	define( 'STONEWRIGHT_MIN_WP', '6.7' );
}

if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

// ---------------------------------------------------------------------------
// Autoloader — tests own their namespace because Jetpack Autoloader merges the
// root package's dev autoload into optimized production manifests.
// ---------------------------------------------------------------------------
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'Stonewright\\WpMcp\\Tests\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$relative = substr( $class, strlen( $prefix ) );
		$file     = __DIR__ . '/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
);

// Load this checkout's includes even when vendor/ is a symlink into another tree.
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'Stonewright\\WpMcp\\';
		if ( 0 !== strpos( $class, $prefix ) || 0 === strpos( $class, 'Stonewright\\WpMcp\\Tests\\' ) ) {
			return;
		}
		$relative = substr( $class, strlen( $prefix ) );
		$file     = dirname( __DIR__ ) . '/includes/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	},
	true,
	true
);

$composer_autoload = dirname( __DIR__ ) . '/vendor/autoload.php';
if ( file_exists( $composer_autoload ) ) {
	require_once $composer_autoload;
} else {
	spl_autoload_register( function ( string $class ): void {
		$map = [
			'Stonewright\\WpMcp\\' => dirname( __DIR__ ) . '/includes/',
		];
		foreach ( $map as $prefix => $base ) {
			if ( 0 !== strpos( $class, $prefix ) ) {
				continue;
			}
			$relative = substr( $class, strlen( $prefix ) );
			$file     = $base . str_replace( '\\', '/', $relative ) . '.php';
			if ( file_exists( $file ) ) {
				require_once $file;
			}
			return;
		}
	} );
}

require_once __DIR__ . '/ElementorStubs.php';

// ---------------------------------------------------------------------------
// WordPress function stubs — only what the code under test actually calls.
// ---------------------------------------------------------------------------
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false {
		if ( isset( $GLOBALS['stonewright_test_wp_json_encode_return'] ) ) {
			$result = $GLOBALS['stonewright_test_wp_json_encode_return'];
			unset( $GLOBALS['stonewright_test_wp_json_encode_return'] );
			if ( $result === false ) {
				// Poison json_last_error so callers reading json_last_error_msg()
				// observe a meaningful error message instead of the default
				// "No error" sentinel. Encoding a malformed UTF-8 sequence is
				// the cheapest reliable way to produce JSON_ERROR_UTF8.
				@json_encode( "\xB1\x31" );
			}
			return $result;
		}
		return json_encode( $value, $flags, $depth );
	}
}

// Translation timing guard. While `$GLOBALS['stonewright_test_translation_guard']` is true, every call to a
// translation function is recorded in `$GLOBALS['stonewright_test_early_translations']` with the code that made
// it. A test turns the guard on for the part of a request that runs before `init`, because WordPress reports a
// text domain that is read that early.
$GLOBALS['stonewright_test_translation_guard']  ??= false;
$GLOBALS['stonewright_test_early_translations'] ??= [];

if ( ! function_exists( 'stonewright_test_record_translation' ) ) {
	function stonewright_test_record_translation( string $function, string $text ): void {
		if ( empty( $GLOBALS['stonewright_test_translation_guard'] ) ) {
			return;
		}
		$caller = 'unknown';
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 8 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
			if ( isset( $frame['file'] ) && __FILE__ !== $frame['file'] ) {
				$caller = basename( (string) $frame['file'] ) . ':' . ( $frame['line'] ?? 0 );
				break;
			}
		}
		$GLOBALS['stonewright_test_early_translations'][] = $function . "( '" . $text . "' ) at " . $caller;
	}
}

if ( ! function_exists( '_n' ) ) {
	function _n( string $single, string $plural, int $number, string $domain = 'default' ): string {
		stonewright_test_record_translation( '_n', $single );
		return 1 === $number ? $single : $plural;
	}
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		stonewright_test_record_translation( '__', $text );
		return $text;
	}
}

if ( ! function_exists( '_x' ) ) {
	function _x( string $text, string $context, string $domain = 'default' ): string {
		stonewright_test_record_translation( '_x', $text );
		return $text;
	}
}

if ( ! function_exists( '_nx' ) ) {
	function _nx( string $single, string $plural, int $number, string $context, string $domain = 'default' ): string {
		stonewright_test_record_translation( '_nx', $single );
		return 1 === $number ? $single : $plural;
	}
}

if ( ! function_exists( '_e' ) ) {
	function _e( string $text, string $domain = 'default' ): void {
		stonewright_test_record_translation( '_e', $text );
		echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}

if ( ! function_exists( '_ex' ) ) {
	function _ex( string $text, string $context, string $domain = 'default' ): void {
		stonewright_test_record_translation( '_ex', $text );
		echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}

$GLOBALS['stonewright_test_user_caps']     ??= [];
$GLOBALS['stonewright_test_user_logged_in'] ??= false;

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in(): bool {
		return (bool) ( $GLOBALS['stonewright_test_user_logged_in'] ?? false );
	}
}

if ( ! function_exists( 'rest_authorization_required_code' ) ) {
	function rest_authorization_required_code(): int {
		return is_user_logged_in() ? 403 : 401;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( string $cap, mixed ...$args ): bool {
		// Allow tests to inject a callable that receives ($cap, ...$args) for
		// fine-grained checks (e.g. edit_post_meta with post_id + meta_key).
		if ( isset( $GLOBALS['stonewright_test_user_can_callback'] ) && is_callable( $GLOBALS['stonewright_test_user_can_callback'] ) ) {
			return (bool) ( $GLOBALS['stonewright_test_user_can_callback'] )( $cap, ...$args );
		}
		$caps = $GLOBALS['stonewright_test_user_caps'] ?? [];
		return ! empty( $caps[ $cap ] );
	}
}

$GLOBALS['stonewright_test_user_caps_by_id'] ??= [];

if ( ! function_exists( 'user_can' ) ) {
	/**
	 * Per-user capability stub keyed by user ID:
	 * $GLOBALS['stonewright_test_user_caps_by_id'][ $user_id ][ $capability ].
	 */
	function user_can( mixed $user, string $capability, mixed ...$args ): bool {
		$user_id = is_object( $user ) ? (int) ( $user->ID ?? 0 ) : (int) $user;
		return ! empty( $GLOBALS['stonewright_test_user_caps_by_id'][ $user_id ][ $capability ] );
	}
}

$GLOBALS['stonewright_test_current_user_id'] ??= 0;

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		// With the flag set, behave like WordPress: the first lookup fixes the user for the request until
		// wp_set_current_user() replaces it.
		if ( ! empty( $GLOBALS['stonewright_test_cache_current_user'] ) ) {
			$GLOBALS['stonewright_test_current_user_cache'] ??= (int) ( $GLOBALS['stonewright_test_current_user_id'] ?? 0 );
			return (int) $GLOBALS['stonewright_test_current_user_cache'];
		}
		return (int) ( $GLOBALS['stonewright_test_current_user_id'] ?? 0 );
	}
}

if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user(): object {
		return (object) [
			'ID'         => (int) ( $GLOBALS['stonewright_test_current_user_id'] ?? 0 ),
			'user_login' => (string) ( $GLOBALS['stonewright_test_current_user_login'] ?? 'admin' ),
		];
	}
}

if ( ! function_exists( 'get_user_by' ) ) {
	/**
	 * @return object|false
	 */
	function get_user_by( string $field, mixed $value ): object|false {
	$users = $GLOBALS['stonewright_test_users'] ?? [];
	foreach ( $users as $user ) {
		$row = is_object( $user ) ? $user : (object) (array) $user;
		if ( 'id' === $field && (int) ( $row->ID ?? 0 ) === (int) $value ) {
			return $row;
		}
		if ( 'login' === $field && (string) ( $row->user_login ?? '' ) === (string) $value ) {
			return $row;
		}
	}
	if ( 'id' === $field && in_array( (int) $value, (array) ( $GLOBALS['stonewright_test_missing_user_ids'] ?? [] ), true ) ) {
		return false;
	}
	if ( 'id' === $field && (int) $value > 0 ) {
		return (object) [
			'ID'           => (int) $value,
			'user_login'   => 'user-' . (int) $value,
			'user_email'   => 'user-' . (int) $value . '@example.com',
			'display_name' => 'User ' . (int) $value,
			'roles'        => [ 'subscriber' ],
		];
	}
	return false;
}
}

if ( ! function_exists( 'wp_set_current_user' ) ) {
	function wp_set_current_user( int $id, string $name = '' ): object {
		$GLOBALS['stonewright_test_set_current_user'] = $id;
		$GLOBALS['stonewright_test_current_user_id']  = $id;
		if ( ! empty( $GLOBALS['stonewright_test_cache_current_user'] ) ) {
			$GLOBALS['stonewright_test_current_user_cache'] = $id;
		}
		return (object) [ 'ID' => $id ];
	}
}

if ( ! function_exists( 'wp_set_auth_cookie' ) ) {
	function wp_set_auth_cookie( int $user_id, bool $remember = false, mixed $secure = '', string $token = '' ): void {
		$GLOBALS['stonewright_test_auth_cookie'] = [
			'user_id'  => $user_id,
			'remember' => $remember,
			'secure'   => $secure,
			'token'    => $token,
		];
	}
}


$GLOBALS['stonewright_test_user_meta'] ??= [];

if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( int $user_id, string $key = '', bool $single = false ): mixed {
		$store = $GLOBALS['stonewright_test_user_meta'][$user_id] ?? [];
		if ( '' === $key ) {
			return $store;
		}
		if ( ! array_key_exists( $key, $store ) ) {
			return $single ? '' : [];
		}
		return $single ? $store[ $key ] : [ $store[ $key ] ];
	}
}

if ( ! function_exists( 'update_user_meta' ) ) {
	function update_user_meta( int $user_id, string $meta_key, mixed $meta_value, mixed $prev_value = '' ): bool {
		$GLOBALS['stonewright_test_user_meta'][$user_id][$meta_key] = $meta_value;
		return true;
	}
}

if ( ! function_exists( 'wp_send_json_success' ) ) {
	function wp_send_json_success( mixed $data = null, ?int $status_code = null ): void {
		$GLOBALS['stonewright_test_json_response'] = [ 'success' => true, 'data' => $data, 'status' => $status_code ];
	}
}

if ( ! function_exists( 'wp_send_json_error' ) ) {
	function wp_send_json_error( mixed $data = null, ?int $status_code = null ): void {
		$GLOBALS['stonewright_test_json_response'] = [ 'success' => false, 'data' => $data, 'status' => $status_code ];
	}
}

if ( ! function_exists( 'check_ajax_referer' ) ) {
	/**
	 * @param string|int  $action
	 * @param false|string $query_arg
	 * @return false|int
	 */
	function check_ajax_referer( $action = -1, $query_arg = false, bool $stop = true ) {
		return 1;
	}
}
$GLOBALS['stonewright_test_transients'] ??= [];

$GLOBALS['stonewright_test_transient_ttls'] ??= [];

if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( string $transient, mixed $value, int $expiration = 0 ): bool {
		// A test lists the transient names (or name prefixes) that cannot be stored, to see what the code does when a write fails.
		foreach ( (array) ( $GLOBALS['stonewright_test_set_transient_fails'] ?? [] ) as $prefix ) {
			if ( is_string( $prefix ) && str_starts_with( $transient, $prefix ) ) {
				return false;
			}
		}
		$GLOBALS['stonewright_test_transients'][ $transient ]     = $value;
		$GLOBALS['stonewright_test_transient_ttls'][ $transient ] = $expiration;
		return true;
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( string $transient ): mixed {
		return $GLOBALS['stonewright_test_transients'][ $transient ] ?? false;
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( string $transient ): bool {
		unset( $GLOBALS['stonewright_test_transients'][ $transient ], $GLOBALS['stonewright_test_transient_ttls'][ $transient ] );
		return true;
	}
}

$GLOBALS['stonewright_test_options'] ??= [];

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $option, mixed $default = false ): mixed {
		$passed_default = func_num_args() > 1;
		// With the flag set, behave like WordPress's per-request option cache: the first read of an option is
		// kept until it is written here or its cache entry is deleted, whatever another request stores meanwhile.
		if ( ! empty( $GLOBALS['stonewright_test_option_cache_enabled'] ) ) {
			if ( ! array_key_exists( $option, $GLOBALS['stonewright_test_option_cache'] ?? [] ) ) {
				$GLOBALS['stonewright_test_option_cache'][ $option ] = array_key_exists( $option, $GLOBALS['stonewright_test_options'] ?? [] )
					? [ 'value' => $GLOBALS['stonewright_test_options'][ $option ] ]
					: null;
			}
			$cached = $GLOBALS['stonewright_test_option_cache'][ $option ];
			return null === $cached ? apply_filters( "default_option_{$option}", $default, $option, $passed_default ) : $cached['value'];
		}
		if ( array_key_exists( $option, $GLOBALS['stonewright_test_options'] ?? [] ) ) {
			return $GLOBALS['stonewright_test_options'][ $option ];
		}
		// Like WordPress, a missing option passes through default_option_{option}; the third argument says whether the caller gave a default.
		return apply_filters( "default_option_{$option}", $default, $option, $passed_default );
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $option, mixed $value, bool|string $autoload = true ): bool {
		$old   = $GLOBALS['stonewright_test_options'][ $option ] ?? false;
		if ( ! empty( $GLOBALS['stonewright_test_option_cache_enabled'] ) ) {
			// Like WordPress, an update that matches the cached value writes nothing.
			$old = get_option( $option, false );
			if ( $value === $old ) {
				return false;
			}
			$GLOBALS['stonewright_test_option_cache'][ $option ] = [ 'value' => $value ];
		}
		$value = apply_filters( 'pre_update_option', $value, $option, $old );
		$value = apply_filters( "pre_update_option_{$option}", $value, $old, $option );
		if ( ! empty( $GLOBALS['stonewright_test_update_option_failures'][ $option ] ) ) {
			return false;
		}
		$GLOBALS['stonewright_test_options'][ $option ]           = $value;
		$GLOBALS['stonewright_test_option_autoload'][ $option ] = $autoload;
		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( string $option ): bool {
		if ( ! array_key_exists( $option, $GLOBALS['stonewright_test_options'] ?? [] ) ) {
			return false;
		}
		if ( is_callable( $GLOBALS['stonewright_test_before_option_delete'] ?? null ) ) {
			$callback = $GLOBALS['stonewright_test_before_option_delete'];
			unset( $GLOBALS['stonewright_test_before_option_delete'] );
			$callback( $option );
		}
		unset( $GLOBALS['stonewright_test_options'][ $option ] );
		return true;
	}
}

if ( ! function_exists( 'add_option' ) ) {
	function add_option( string $option, mixed $value = '', string $deprecated = '', bool $autoload = true ): bool {
		if ( array_key_exists( $option, $GLOBALS['stonewright_test_options'] ?? [] ) ) {
			return false;
		}
		$GLOBALS['stonewright_test_options'][ $option ]         = $value;
		$GLOBALS['stonewright_test_option_autoload'][ $option ] = $autoload;
		if ( is_callable( $GLOBALS['stonewright_test_after_add_option'] ?? null ) ) {
			$callback = $GLOBALS['stonewright_test_after_add_option'];
			unset( $GLOBALS['stonewright_test_after_add_option'] );
			$callback( $option, $value );
		}
		return true;
	}
}

if ( ! function_exists( 'maybe_serialize' ) ) {
	function maybe_serialize( mixed $value ): mixed {
		return is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value;
	}
}

if ( ! function_exists( 'wp_cache_get' ) ) {
	// A test seeds $GLOBALS['stonewright_test_object_cache'][ $group ][ $key ]; anything else is a cache miss.
	function wp_cache_get( int|string $key, string $group = '', bool $force = false, ?bool &$found = null ): mixed {
		$found = isset( $GLOBALS['stonewright_test_object_cache'][ $group ] ) && array_key_exists( $key, $GLOBALS['stonewright_test_object_cache'][ $group ] );
		return $found ? $GLOBALS['stonewright_test_object_cache'][ $group ][ $key ] : false;
	}
}

if ( ! function_exists( 'wp_cache_set' ) ) {
	// Writes where wp_cache_get() reads.
	function wp_cache_set( int|string $key, mixed $data, string $group = '', int $expire = 0 ): bool {
		$GLOBALS['stonewright_test_object_cache'][ $group ][ $key ] = $data;
		return true;
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( string $key, string $group = '' ): bool {
		if ( ! empty( $GLOBALS['stonewright_test_option_cache_enabled'] ) && 'options' === $group ) {
			if ( 'alloptions' === $key ) {
				$GLOBALS['stonewright_test_option_cache'] = [];
			} else {
				unset( $GLOBALS['stonewright_test_option_cache'][ $key ] );
			}
		}
		return true;
	}
}

if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( string $scheme = 'auth' ): string {
		return 'test-salt-' . $scheme;
	}
}

if ( ! function_exists( 'wp_mkdir_p' ) ) {
	function wp_mkdir_p( string $target ): bool {
		if ( is_dir( $target ) ) {
			return true;
		}
		return mkdir( $target, 0755, true ) || is_dir( $target );
	}
}

if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4(): string {
		return sprintf(
			'%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
			random_int( 0, 0xffff ),
			random_int( 0, 0xffff ),
			random_int( 0, 0xffff ),
			random_int( 0, 0x0fff ) | 0x4000,
			random_int( 0, 0x3fff ) | 0x8000,
			random_int( 0, 0xffff ),
			random_int( 0, 0xffff ),
			random_int( 0, 0xffff )
		);
	}
}

if ( ! function_exists( 'current_time' ) ) {
	function current_time( string $type, mixed $gmt = 0 ): string {
		return gmdate( 'Y-m-d H:i:s' );
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $thing ): bool {
		return $thing instanceof \WP_Error;
	}
}

// ---------------------------------------------------------------------------
// Minimal $wpdb stub: collects inserts in $GLOBALS['stonewright_test_wpdb_inserts']
// without requiring a real database. Tests can inspect or reset that array.
// ---------------------------------------------------------------------------
$GLOBALS['stonewright_test_wpdb_inserts'] ??= [];

if ( ! class_exists( 'wpdb' ) ) {
	/**
	 * Test-harness wpdb. Declared properties and methods match the live class enough for
	 * ProtectedWpdbProxy to extend it and forward every call and property to a real handle.
	 */
	#[\AllowDynamicProperties]
	class wpdb {
		public $show_errors = false;
		public $suppress_errors = false;
		public $last_error = '';
		public $num_queries = 0;
		public $num_rows = 0;
		public $rows_affected = 0;
		public $insert_id = 0;
		public $last_query;
		public $last_result;
		public $prefix = '';
		public $ready = false;
		public $func_call;
		public $queries;
		public $posts;
		public $postmeta;
		public $options;
		public $users;
		public $usermeta;
		public $dbh;
		protected $result;

		public function suppress_errors( $suppress = true ) {
			$previous             = $this->suppress_errors;
			$this->suppress_errors = (bool) $suppress;
			return $previous;
		}

		/**
		 * Escape helpers shaped like the live class: _escape() walks arrays and
		 * hands every string to _real_escape(), which a driver can override.
		 */
		public function _real_escape( $data ) {
			return addslashes( (string) $data );
		}

		public function _escape( $data ) {
			if ( is_array( $data ) ) {
				foreach ( $data as $key => $value ) {
					$data[ $key ] = $this->_escape( $value );
				}
				return $data;
			}
			return is_string( $data ) ? $this->_real_escape( $data ) : $data;
		}

		public function escape_by_ref( &$data ) {
			if ( ! is_float( $data ) ) {
				$data = $this->_real_escape( $data );
			}
		}
	}
}

if ( ! isset( $GLOBALS['wpdb'] ) ) {
	$GLOBALS['wpdb'] = new #[\AllowDynamicProperties] class() extends wpdb {
		/** @var array<int, array<string, mixed>> */
		public array $memory_rows = [];

		/** @var array<int, array<string, mixed>> */
		public array $direction_rows = [];

		/** @var array<int, array<string, mixed>> */
		public array $direction_version_rows = [];

		/** @var array<string, array<string, mixed>> */
		public array $incident_rows = [];

		public function __construct() {
			$this->prefix   = 'wptests_';
			$this->options  = 'wptests_options';
			$this->posts    = 'wptests_posts';
			$this->postmeta = 'wptests_postmeta';
			$this->users    = 'wptests_users';
			$this->usermeta = 'wptests_usermeta';
			$this->insert_id = 1;
			$this->oauth_clients = [];
		}

		/**
		 * @param array<string, mixed> $data
		 * @param array<int, string>   $format
		 */
		public function insert( string $table, array $data, array $format = [] ): int|false {
			if ( $this->options === $table && isset( $data['option_name'] ) ) {
				// The options table has a unique key on option_name: an existing row is a duplicate-key error.
				$option = (string) $data['option_name'];
				if ( array_key_exists( $option, $GLOBALS['stonewright_test_options'] ?? [] ) ) {
					return false;
				}
				$GLOBALS['stonewright_test_options'][ $option ]         = $data['option_value'] ?? '';
				$GLOBALS['stonewright_test_option_autoload'][ $option ] = 'no' !== ( $data['autoload'] ?? 'yes' );
				if ( is_callable( $GLOBALS['stonewright_test_after_option_insert'] ?? null ) ) {
					$callback = $GLOBALS['stonewright_test_after_option_insert'];
					unset( $GLOBALS['stonewright_test_after_option_insert'] );
					$callback( $option, $data['option_value'] ?? '' );
				}
				return 1;
			}
			$this->insert_id++;
			if ( ! str_contains( $table, 'stonewright_incidents' ) ) {
				$GLOBALS['stonewright_test_wpdb_inserts'][] = [
					'table' => $table,
					'data'  => $data,
				];
			}
			if ( str_contains( $table, 'stonewright_design_direction_versions' ) ) {
				$this->direction_version_rows[ $this->insert_id ] = array_merge(
					[ 'id' => $this->insert_id ],
					$data
				);
			} elseif ( str_contains( $table, 'stonewright_design_directions' ) ) {
				$this->direction_rows[ $this->insert_id ] = array_merge(
					[ 'id' => $this->insert_id ],
					$data
				);
			}
			if ( str_contains( $table, 'stonewright_incidents' ) ) {
				$incident_id = (string) ( $data['incident_id'] ?? '' );
				if ( '' === $incident_id || isset( $this->incident_rows[ $incident_id ] ) ) {
					return false;
				}
				$data['id'] = $this->insert_id;
				$this->incident_rows[ $incident_id ] = $data;
			}
			if ( str_contains( $table, 'stonewright_memory' ) ) {
				$this->memory_rows[ $this->insert_id ] = array_merge(
					[
						'id'                  => $this->insert_id,
						'created_at'          => '2026-07-22 00:00:00',
						'updated_at'          => '2026-07-22 00:00:00',
						'version_fingerprint' => '',
						'expires_at'          => null,
						'status'              => 'active',
						'precedence'          => 0,
						'topic'               => '',
					],
					$data
				);
			}
			return 1;
		}

		public function get_charset_collate(): string {
			return '';
		}

		/** @return array<int, array<string, mixed>> */
		public function get_results( string $query, string $output = 'OBJECT' ): array {
			if ( str_contains( $query, 'stonewright_audit_log' ) ) {
				$rows = is_array( $GLOBALS['stonewright_test_audit_rows'] ?? null )
					? $GLOBALS['stonewright_test_audit_rows']
					: [];
				if ( preg_match( "/event_id\\s*=\\s*'([^']+)'/", $query, $matches ) ) {
					$event_id = (string) $matches[1];
					$rows = array_values( array_filter( $rows, static fn( array $row ): bool => $event_id === (string) ( $row['event_id'] ?? '' ) ) );
				}
				return $rows;
			}

			if ( str_contains( $query, 'stonewright_design_direction_versions' ) ) {
				$direction_id = self::matched_int( $query, '/direction_id\s*=\s*(\d+)/' );
				$rows         = array_values(
					array_filter(
						$this->direction_version_rows,
						static fn( array $row ): bool => (int) ( $row['direction_id'] ?? 0 ) === $direction_id
					)
				);
				usort(
					$rows,
					static fn( array $a, array $b ): int => (int) ( $b['revision'] ?? 0 ) <=> (int) ( $a['revision'] ?? 0 )
				);
				return $rows;
			}

			if ( str_contains( $query, 'stonewright_incidents' ) ) {
				$rows = array_values( $this->incident_rows );
				usort(
					$rows,
					static fn( array $a, array $b ): int => strcmp( (string) ( $b['last_seen'] ?? '' ), (string) ( $a['last_seen'] ?? '' ) )
				);
				return $rows;
			}

			if ( str_contains( $query, 'stonewright_design_directions' ) ) {
				$status = self::matched_string( $query, "/status\s*=\s*'([^']*)'/" );
				$rows   = array_values(
					array_filter(
						$this->direction_rows,
						static fn( array $row ): bool => null === $status || (string) ( $row['status'] ?? '' ) === $status
					)
				);
				usort(
					$rows,
					static fn( array $a, array $b ): int => (int) ( $b['id'] ?? 0 ) <=> (int) ( $a['id'] ?? 0 )
				);
				return $rows;
			}

			return [];
		}

		public function get_row( string $query, string $output = 'OBJECT' ): array|object|null {
			// Support Memory::get_by_id readback after put_typed in contract tests.
			if ( str_contains( $query, 'stonewright_memory' ) && str_contains( $query, 'WHERE id' ) ) {
				if ( [] === $this->memory_rows ) {
					return null;
				}
				$row = end( $this->memory_rows );
				return is_array( $row ) ? $row : null;
			}

			if ( str_contains( $query, 'stonewright_incidents' ) ) {
				$incident_id = self::matched_string( $query, "/incident_id\\s*=\\s*'([^']+)'/" );
				if ( null === $incident_id ) {
					return null;
				}
				return $this->incident_rows[ $incident_id ] ?? null;
			}

			if ( str_contains( $query, 'stonewright_design_direction_versions' ) ) {
				$direction_id = self::matched_int( $query, '/direction_id\s*=\s*(\d+)/' );
				$revision     = self::matched_int( $query, '/revision\s*=\s*(\d+)/' );
				foreach ( $this->direction_version_rows as $row ) {
					if ( (int) ( $row['direction_id'] ?? 0 ) === $direction_id
						&& (int) ( $row['revision'] ?? 0 ) === $revision ) {
						return $row;
					}
				}
				return null;
			}

			if ( str_contains( $query, 'stonewright_design_directions' ) ) {
				$id   = self::matched_int( $query, '/\bid\s*=\s*(\d+)/' );
				$slug = self::matched_string( $query, "/slug\s*=\s*'([^']*)'/" );
				foreach ( $this->direction_rows as $row_id => $row ) {
					if ( $id > 0 && (int) $row_id === $id ) {
						return $row;
					}
					if ( null !== $slug && (string) ( $row['slug'] ?? '' ) === $slug ) {
						return $row;
					}
				}
				return null;
			}

			return null;
		}

		private static function matched_int( string $query, string $pattern ): int {
			return preg_match( $pattern, $query, $m ) ? (int) $m[1] : 0;
		}

		private static function matched_string( string $query, string $pattern ): ?string {
			return preg_match( $pattern, $query, $m ) ? (string) $m[1] : null;
		}

		public function get_var( string $query ): mixed {
			// An option row, read straight from the table: the value as stored, null when there is no row.
			if ( str_contains( $query, 'FROM ' . $this->options . ' ' ) && preg_match( "/option_name = '((?:[^']|'')*)'/", $query, $match ) ) {
				$option = str_replace( "''", "'", $match[1] );
				return array_key_exists( $option, $GLOBALS['stonewright_test_options'] ?? [] )
					? maybe_serialize( $GLOBALS['stonewright_test_options'][ $option ] )
					: null;
			}
			// Existing-key probe for put_typed returns null (insert path).
			if ( str_contains( $query, 'SELECT id FROM' ) && str_contains( $query, 'stonewright_memory' ) ) {
				return null;
			}
			if ( str_contains( $query, 'stonewright_audit_log' ) && str_contains( $query, 'schema_version' ) ) {
				return 0;
			}
			return null;
		}

		public function query( string $query ): int|false {
			if ( str_starts_with( $query, 'DELETE FROM' ) && str_contains( $query, 'stonewright_incidents' ) ) {
				$removed             = count( $this->incident_rows );
				$this->incident_rows = [];
				return $removed;
			}
			return 0;
		}

		/**
		 * @param array<string, mixed> $data
		 * @param array<string, mixed> $where
		 */
		public function update( string $table, array $data, array $where, array $format = [], array $where_format = [] ): int|false {
			if ( $this->options === $table && isset( $where['option_name'], $where['option_value'] ) ) {
				$option = (string) $where['option_name'];
				if ( ! array_key_exists( $option, $GLOBALS['stonewright_test_options'] ?? [] )
					|| maybe_serialize( $GLOBALS['stonewright_test_options'][ $option ] ) !== $where['option_value'] ) {
					return 0;
				}
				if ( is_callable( $GLOBALS['stonewright_test_before_option_update'] ?? null ) ) {
					$callback = $GLOBALS['stonewright_test_before_option_update'];
					unset( $GLOBALS['stonewright_test_before_option_update'] );
					$callback( $option );
					if ( ! array_key_exists( $option, $GLOBALS['stonewright_test_options'] ?? [] )
						|| maybe_serialize( $GLOBALS['stonewright_test_options'][ $option ] ) !== $where['option_value'] ) {
						return 0;
					}
				}
				$cas_misses = (int) ( $GLOBALS['stonewright_test_option_cas_miss_remaining'] ?? 0 );
				if ( $cas_misses > 0 ) {
					$GLOBALS['stonewright_test_option_cas_miss_remaining'] = $cas_misses - 1;
					return 0;
				}
				if ( array_key_exists( 'option_value', $data ) ) {
					$GLOBALS['stonewright_test_options'][ $option ] = maybe_unserialize( $data['option_value'] );
				}
				return 1;
			}
			if ( str_contains( $table, 'stonewright_incidents' ) ) {
				$incident_id = (string) ( $where['incident_id'] ?? '' );
				if ( ! isset( $this->incident_rows[ $incident_id ] ) ) {
					return 0;
				}
				foreach ( $where as $key => $expected ) {
					if ( (string) ( $this->incident_rows[ $incident_id ][ $key ] ?? '' ) !== (string) $expected ) {
						return 0;
					}
				}
				$this->incident_rows[ $incident_id ] = array_merge( $this->incident_rows[ $incident_id ], $data );
				return 1;
			}
			if ( str_contains( $table, 'stonewright_design_directions' ) && isset( $where['id'] ) ) {
				$id = (int) $where['id'];
				if ( isset( $this->direction_rows[ $id ] ) ) {
					$this->direction_rows[ $id ] = array_merge( $this->direction_rows[ $id ], $data );
				}
			}
			if ( str_contains( $table, 'stonewright_memory' ) && isset( $where['id'] ) ) {
				$id = (int) $where['id'];
				if ( isset( $this->memory_rows[ $id ] ) ) {
					$this->memory_rows[ $id ] = array_merge( $this->memory_rows[ $id ], $data );
				}
			}
			return 1;
		}

		/**
		 * @param array<string, mixed> $where
		 */
		public function delete( string $table, array $where, array $where_format = [] ): int|false {
			if ( $this->options === $table && isset( $where['option_name'], $where['option_value'] ) ) {
				$option = (string) $where['option_name'];
				if ( is_callable( $GLOBALS['stonewright_test_before_option_delete'] ?? null ) ) {
					$callback = $GLOBALS['stonewright_test_before_option_delete'];
					unset( $GLOBALS['stonewright_test_before_option_delete'] );
					$callback( $option );
				}
				if ( ! array_key_exists( $option, $GLOBALS['stonewright_test_options'] ?? [] )
					|| maybe_serialize( $GLOBALS['stonewright_test_options'][ $option ] ) !== $where['option_value'] ) {
					return 0;
				}
				unset( $GLOBALS['stonewright_test_options'][ $option ] );
				return 1;
			}
			return 1;
		}

		/**
		 * Substitutes placeholders the way real wpdb does.
		 *
		 * Stub readers filter on the interpolated WHERE clause, so a prepare that
		 * dropped its arguments would make every id or slug lookup match the same
		 * row and hide real filtering bugs.
		 */
		public function prepare( string $query, mixed ...$args ): string {
			if ( [] === $args ) {
				return $query;
			}

			$out    = '';
			$index  = 0;
			$length = strlen( $query );

			for ( $position = 0; $position < $length; $position++ ) {
				$char = $query[ $position ];
				$next = $position + 1 < $length ? $query[ $position + 1 ] : '';

				if ( '%' !== $char || ! in_array( $next, [ 'd', 's', 'f' ], true ) || $index >= count( $args ) ) {
					$out .= $char;
					continue;
				}

				$arg    = $args[ $index++ ];
				$scalar = is_scalar( $arg ) ? $arg : '';
				$out   .= match ( $next ) {
					'd'     => (string) (int) $scalar,
					'f'     => (string) (float) $scalar,
					default => "'" . str_replace( "'", "''", (string) $scalar ) . "'",
				};
				$position++;
			}

			return $out;
		}
	};
}

// Tests swap $GLOBALS['wpdb'] for table doubles that know nothing of the options table: the lock rows stay on this one.
\Stonewright\WpMcp\Support\OptionLock::use_database( $GLOBALS['wpdb'] );

// The site pressure signal reads a quick database and a calm machine; a test that needs pressure sets it.
\Stonewright\WpMcp\Security\SitePressure::reset_for_tests();

if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( string $path = '' ): string {
		return 'https://example.test/wp-json/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( string $path = '' ): string {
		$base = $GLOBALS['stonewright_test_home_url'] ?? 'https://example.test/';
		return rtrim( $base, '/' ) . '/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'site_url' ) ) {
	function site_url( string $path = '' ): string {
		$base = $GLOBALS['stonewright_test_site_url'] ?? $GLOBALS['stonewright_test_home_url'] ?? 'https://example.test/';
		return rtrim( $base, '/' ) . '/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( string $path = '' ): string {
		return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( string $show = '', string $filter = 'raw' ): string {
		return match ( $show ) {
			'name' => 'Stonewright Test',
			'description' => 'Test site',
			'version' => '6.9',
			default => '',
		};
	}
}

if ( ! function_exists( 'determine_locale' ) ) {
	function determine_locale(): string {
		return 'en_US';
	}
}

if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string(): string {
		return 'UTC';
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite(): bool {
		return (bool) ( $GLOBALS['stonewright_test_is_multisite'] ?? false );
	}
}

if ( ! function_exists( 'get_site_option' ) ) {
	function get_site_option( string $option, mixed $default = false ): mixed {
		return $GLOBALS['stonewright_test_site_options'][ $option ] ?? $default;
	}
}

if ( ! function_exists( 'is_ssl' ) ) {
	function is_ssl(): bool {
		return true;
	}
}

if ( ! function_exists( 'wp_get_theme' ) ) {
	/**
	 * A theme named in $GLOBALS['stonewright_test_missing_themes'] does not exist (exists() is false).
	 */
	function wp_get_theme( ?string $requested = null ): object {
		$stylesheet = (string) ( $GLOBALS['stonewright_test_stylesheet'] ?? 'stonewright-theme' );
		$template   = (string) ( $GLOBALS['stonewright_test_template'] ?? $stylesheet );
		$version    = (string) ( $GLOBALS['stonewright_test_theme_version'] ?? '1.0.0' );
		$exists     = null === $requested || ! in_array( $requested, (array) ( $GLOBALS['stonewright_test_missing_themes'] ?? [] ), true );

		return new class( $stylesheet, $template, $version, $exists ) {
			public function __construct(
				private string $stylesheet,
				private string $template,
				private string $version,
				private bool $exists = true
			) {}

			public function get( string $field ): string {
				return 'Version' === $field ? $this->version : $this->stylesheet;
			}

			public function get_template(): string {
				return $this->template;
			}

			public function get_stylesheet(): string {
				return $this->stylesheet;
			}

			public function parent(): object|false {
				return false;
			}

			public function exists(): bool {
				return $this->exists;
			}
		};
	}
}

if ( ! function_exists( 'get_stylesheet' ) ) {
	function get_stylesheet(): string {
		return (string) ( $GLOBALS['stonewright_test_stylesheet'] ?? 'stonewright-theme' );
	}
}

if ( ! function_exists( 'get_template' ) ) {
	function get_template(): string {
		return (string) ( $GLOBALS['stonewright_test_template'] ?? get_stylesheet() );
	}
}

if ( ! function_exists( 'is_child_theme' ) ) {
	function is_child_theme(): bool {
		return get_stylesheet() !== get_template();
	}
}

if ( ! function_exists( 'get_stylesheet_directory' ) ) {
	function get_stylesheet_directory(): string {
		if ( ! empty( $GLOBALS['stonewright_test_stylesheet_directory'] ) ) {
			return (string) $GLOBALS['stonewright_test_stylesheet_directory'];
		}
		$dir = sys_get_temp_dir() . '/stonewright-test-theme';
		if ( ! is_dir( $dir ) ) {
			@mkdir( $dir, 0777, true );
		}
		if ( ! is_file( $dir . '/style.css' ) ) {
			@file_put_contents( $dir . '/style.css', "/* stonewright test theme */\n" );
		}
		if ( ! is_file( $dir . '/functions.php' ) ) {
			@file_put_contents( $dir . '/functions.php', "<?php\n// stonewright test theme\n" );
		}
		return $dir;
	}
}

if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory(): string {
		if ( ! empty( $GLOBALS['stonewright_test_template_directory'] ) ) {
			return (string) $GLOBALS['stonewright_test_template_directory'];
		}
		return get_stylesheet_directory();
	}
}

if ( ! function_exists( 'wp_normalize_path' ) ) {
	function wp_normalize_path( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		$path = preg_replace( '#/+#', '/', $path ) ?? $path;
		return $path;
	}
}

if ( ! function_exists( 'wp_get_environment_type' ) ) {
	function wp_get_environment_type(): string {
		return (string) ( $GLOBALS['stonewright_test_environment_type'] ?? 'local' );
	}
}

if ( ! function_exists( 'wp_is_application_passwords_supported' ) ) {
	function wp_is_application_passwords_supported(): bool {
		return (bool) ( $GLOBALS['stonewright_test_app_passwords_supported'] ?? ( is_ssl() || 'local' === wp_get_environment_type() ) );
	}
}

if ( ! function_exists( 'wp_is_application_passwords_available' ) ) {
	function wp_is_application_passwords_available(): bool {
		return (bool) ( $GLOBALS['stonewright_test_app_passwords_available'] ?? wp_is_application_passwords_supported() );
	}
}

if ( ! function_exists( 'wp_is_application_passwords_available_for_user' ) ) {
	function wp_is_application_passwords_available_for_user( mixed $user ): bool {
		unset( $user );
		return wp_is_application_passwords_available() && (bool) ( $GLOBALS['stonewright_test_app_passwords_available_for_user'] ?? true );
	}
}

if ( ! function_exists( 'is_admin' ) ) {
	function is_admin(): bool {
		return (bool) ( $GLOBALS['stonewright_test_is_admin'] ?? true );
	}
}

if ( ! function_exists( 'wp_is_serving_rest_request' ) ) {
	function wp_is_serving_rest_request(): bool {
		return (bool) ( $GLOBALS['stonewright_test_serving_rest'] ?? false );
	}
}

if ( ! function_exists( 'current_theme_supports' ) ) {
	function current_theme_supports( string $feature, mixed ...$args ): bool {
		return false;
	}
}

if ( ! function_exists( 'wp_is_block_theme' ) ) {
	function wp_is_block_theme(): bool {
		return $GLOBALS['stonewright_test_is_block_theme'] ?? true;
	}
}

if ( ! function_exists( 'get_plugins' ) ) {
	function get_plugins( string $plugin_folder = '' ): array {
		$GLOBALS['stonewright_test_get_plugins_calls'] = (int) ( $GLOBALS['stonewright_test_get_plugins_calls'] ?? 0 ) + 1;

		return array_merge(
			[
				'stonewright/stonewright.php' => [
					'Name'    => 'Stonewright',
					'Version' => '0.0.0-test',
					'Author'  => 'Stonewright',
				],
			],
			(array) ( $GLOBALS['stonewright_test_extra_plugins'] ?? [] )
		);
	}
}

if ( ! function_exists( 'is_plugin_active' ) ) {
	function is_plugin_active( string $plugin ): bool {
		// A test that wants is_plugin_active() to follow the activation map opts in with stonewright_test_plugin_state_visible.
		if ( ! empty( $GLOBALS['stonewright_test_plugin_state_visible'] ) && ! empty( $GLOBALS['stonewright_test_active_plugins'][ $plugin ] ) ) {
			return true;
		}
		return 'stonewright/stonewright.php' === $plugin;
	}
}

if ( ! function_exists( 'wp_max_upload_size' ) ) {
	function wp_max_upload_size(): int {
		return 10485760;
	}
}

if ( ! function_exists( 'rest_get_url_prefix' ) ) {
	function rest_get_url_prefix(): string {
		return 'wp-json';
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_textarea' ) ) {
	function esc_textarea( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( string $url, ?array $protocols = null ): string {
		if ( '' === $url ) {
			return '';
		}
		$protocols ??= [ 'http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'gopher', 'nntp', 'feed', 'telnet', 'mms', 'rtsp', 'sms', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn' ];
		if ( preg_match( '/^([a-zA-Z][a-zA-Z0-9+.-]*):/', $url, $matches ) && ! in_array( strtolower( $matches[1] ), $protocols, true ) ) {
			return '';
		}
		return filter_var( $url, FILTER_SANITIZE_URL ) ?: '';
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( string $url, array $protocols = [] ): string {
		return filter_var( $url, FILTER_SANITIZE_URL ) ?: '';
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook_name, mixed $value, mixed ...$args ): mixed {
		// Allow per-hook overrides for tests: $GLOBALS['stonewright_test_filters'][$hook_name] = callable.
		$filter_override = $GLOBALS['stonewright_test_filters'][ $hook_name ] ?? null;
		if ( null !== $filter_override && is_callable( $filter_override ) ) {
			return $filter_override( $value, ...$args );
		}
		return $value;
	}
}

if ( ! function_exists( '__return_false' ) ) {
	function __return_false(): bool {
		return false;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		$GLOBALS['stonewright_test_filters'][ $hook_name ] = $callback;
		return true;
	}
}

if ( ! function_exists( 'remove_filter' ) ) {
	function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
		unset( $GLOBALS['stonewright_test_filters'][ $hook_name ] );
		return true;
	}
}

if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( string $hook_name, mixed $callback = false ): int|false {
		unset( $callback );
		return isset( $GLOBALS['stonewright_test_filters'][ $hook_name ] ) ? 10 : false;
	}
}

if ( ! function_exists( 'has_action' ) ) {
	function has_action( string $hook_name, mixed $callback = false ): int|false {
		if ( isset( $GLOBALS['stonewright_test_actions'][ $hook_name ] ) ) {
			return 10;
		}
		return has_filter( $hook_name, $callback );
	}
}

$GLOBALS['stonewright_test_filters'] ??= [];

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( string $text ): string {
		return trim( strip_tags( $text ) );
	}
}

if ( ! function_exists( 'sanitize_html_class' ) ) {
	function sanitize_html_class( string $classname, string $fallback = '' ): string {
		$sanitized = preg_replace( '/[^A-Za-z0-9_-]/', '-', $classname ) ?? '';
		$sanitized = trim( $sanitized, '-' );
		return '' !== $sanitized ? $sanitized : $fallback;
	}
}

if ( ! function_exists( 'sanitize_file_name' ) ) {
	function sanitize_file_name( string $filename ): string {
		return preg_replace( '/[^A-Za-z0-9._-]/', '-', $filename ) ?? '';
	}
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( string $text ): string {
		// Like core, a stray "<" that does not open a tag is turned into &lt; before the tags are stripped.
		$text = preg_replace_callback(
			'%<[^>]*?((?=<)|>|$)%',
			static fn ( array $match ): string => str_contains( $match[0], '>' ) ? $match[0] : htmlspecialchars( $match[0], ENT_QUOTES ),
			$text
		) ?? $text;

		return trim( strip_tags( $text ) );
	}
}

if ( ! function_exists( 'absint' ) ) {
	function absint( mixed $maybeint ): int {
		return abs( (int) $maybeint );
	}
}

// ---------------------------------------------------------------------------
// WP_Error stub.
// ---------------------------------------------------------------------------
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		/** @var array<int, array{code: string|int, message: string, data: mixed}> */
		private array $errors = [];

		public function __construct(
			string|int $code = '',
			string $message = '',
			mixed $data = ''
		) {
			if ( '' !== $code ) {
				$this->errors[] = [ 'code' => $code, 'message' => $message, 'data' => $data ];
			}
		}

		public function get_error_code(): string|int {
			return $this->errors[0]['code'] ?? '';
		}

		public function has_errors(): bool {
			return [] !== $this->errors;
		}

		public function get_error_message( string|int $code = '' ): string {
			foreach ( $this->errors as $e ) {
				if ( '' === $code || $e['code'] === $code ) {
					return $e['message'];
				}
			}
			return '';
		}

		public function get_error_data( string|int $code = '' ): mixed {
			foreach ( $this->errors as $e ) {
				if ( '' === $code || $e['code'] === $code ) {
					return $e['data'];
				}
			}
			return null;
		}

		public function add_data( mixed $data, string|int $code = '' ): void {
			$target = '' === $code ? $this->get_error_code() : $code;
			foreach ( $this->errors as &$error ) {
				if ( $error['code'] === $target ) {
					$error['data'] = $data;
					return;
				}
			}
		}

		/** @return array<int, array{code: string|int, message: string, data: mixed}> */
		public function get_all_error_data(): array {
			return $this->errors;
		}
	}
}

// ---------------------------------------------------------------------------
// Post type object stubs — backed by $GLOBALS['stonewright_test_post_types'].
// Tests set: $GLOBALS['stonewright_test_post_types']['page'] = (object)['cap' => (object)['create_posts' => 'edit_pages', 'publish_posts' => 'publish_pages']];
// ---------------------------------------------------------------------------
if ( ! class_exists( 'WP_Application_Passwords' ) ) {
	class WP_Application_Passwords {
		/**
		 * @param array<string, mixed> $args
		 * @return array{0: string, 1: array<string, mixed>}|\WP_Error
		 */
		public static function create_new_application_password( int $user_id, array $args = [] ): array|\WP_Error {
			if ( isset( $GLOBALS['stonewright_test_app_password_error'] ) ) {
				return $GLOBALS['stonewright_test_app_password_error'];
			}

			$password = (string) ( $GLOBALS['stonewright_test_next_app_password'] ?? 'test app password 1234' );
			$item     = [
				'uuid'    => 'test-app-password-uuid',
				'name'    => (string) ( $args['name'] ?? 'Stonewright' ),
				'created' => 1710000000,
			];
			$GLOBALS['stonewright_test_app_passwords'][ $user_id ][] = $item;

			return [ $password, $item ];
		}

		/**
		 * @return array<int, array<string, mixed>>
		 */
		public static function get_user_application_passwords( int $user_id ): array {
			return array_values( $GLOBALS['stonewright_test_app_passwords'][ $user_id ] ?? [] );
		}

		public static function delete_application_password( int $user_id, string $uuid ): bool|\WP_Error {
			if ( isset( $GLOBALS['stonewright_test_app_password_delete_error'] ) ) {
				return $GLOBALS['stonewright_test_app_password_delete_error'];
			}

			$passwords = $GLOBALS['stonewright_test_app_passwords'][ $user_id ] ?? [];
			foreach ( $passwords as $index => $item ) {
				if ( (string) ( $item['uuid'] ?? '' ) === $uuid ) {
					unset( $GLOBALS['stonewright_test_app_passwords'][ $user_id ][ $index ] );
					$GLOBALS['stonewright_test_app_passwords'][ $user_id ] = array_values( $GLOBALS['stonewright_test_app_passwords'][ $user_id ] );
					return true;
				}
			}

			return false;
		}
	}
}

$GLOBALS['stonewright_test_post_types'] ??= [];

if ( ! function_exists( 'get_post_type_object' ) ) {
	function get_post_type_object( string $post_type ): ?object {
		return $GLOBALS['stonewright_test_post_types'][ $post_type ] ?? null;
	}
}

if ( ! function_exists( 'is_post_type_viewable' ) ) {
	/** Mirrors core: publicly queryable, or a public built-in type; an unregistered type is not viewable. */
	function is_post_type_viewable( string|object $post_type ): bool {
		$object = is_object( $post_type ) ? $post_type : get_post_type_object( $post_type );

		return is_object( $object ) && ( ! empty( $object->publicly_queryable ) || ( ! empty( $object->_builtin ) && ! empty( $object->public ) ) );
	}
}

// ---------------------------------------------------------------------------
// Post stubs — backed by $GLOBALS['stonewright_test_posts'].
// Tests set: $GLOBALS['stonewright_test_posts'][1] = (object)['ID' => 1, 'post_type' => 'page', ...];
// ---------------------------------------------------------------------------
$GLOBALS['stonewright_test_posts'] ??= [];

if ( ! function_exists( 'get_post' ) ) {
	function get_post( int|null $post = null, string $output = 'OBJECT', string $filter = 'raw' ): object|null {
		if ( null === $post ) {
			return null;
		}
		return $GLOBALS['stonewright_test_posts'][ (int) $post ] ?? null;
	}
}

// ---------------------------------------------------------------------------
// Post meta stubs — backed by $GLOBALS['stonewright_test_post_meta_calls'].
// Records calls; tests inspect the array to assert which keys were written.
// ---------------------------------------------------------------------------
$GLOBALS['stonewright_test_post_meta_calls'] ??= [];

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( int $post_id, string $meta_key, mixed $meta_value, mixed $prev_value = '' ): int|bool {
		$keyed_returns = $GLOBALS['stonewright_test_update_post_meta_returns'] ?? [];
		if ( is_array( $keyed_returns ) && array_key_exists( $meta_key, $keyed_returns ) ) {
			return $keyed_returns[ $meta_key ];
		}
		if ( isset( $GLOBALS['stonewright_test_update_post_meta_return'] ) ) {
			return $GLOBALS['stonewright_test_update_post_meta_return'];
		}
		$check = apply_filters( 'update_post_metadata', null, $post_id, $meta_key, $meta_value, $prev_value );
		if ( null !== $check ) {
			return (bool) $check;
		}
		$meta_value = wp_unslash( $meta_value );
		$GLOBALS['stonewright_test_post_meta_calls'][] = [
			'action'   => 'update',
			'post_id'  => $post_id,
			'meta_key' => $meta_key,
			'value'    => $meta_value,
		];
		// Also persist into the fake post's meta array so get_post_meta() can
		// read it back. This mirrors how real WordPress behaves and lets
		// round-trip read-after-write code paths (ElementorData::write
		// post-verification, GetTemplate->get_post_meta, etc.) work under tests.
		if ( isset( $GLOBALS['stonewright_test_posts'][ $post_id ] ) ) {
			$post                              = $GLOBALS['stonewright_test_posts'][ $post_id ];
			$meta                              = (array) ( $post->meta ?? [] );
			if ( array_key_exists( $meta_key, $meta ) && $meta[ $meta_key ] === $meta_value ) {
				return false;
			}
			$meta[ $meta_key ]                 = $meta_value;
			$post->meta                        = $meta;
			$GLOBALS['stonewright_test_posts'][ $post_id ] = $post;
		}
		return true;
	}
}

if ( ! function_exists( 'update_metadata' ) ) {
	function update_metadata( string $meta_type, int $object_id, string $meta_key, mixed $meta_value, mixed $prev_value = '' ): int|bool {
		$check = apply_filters( "update_{$meta_type}_metadata", null, $object_id, $meta_key, $meta_value, $prev_value );
		if ( null !== $check ) {
			return (bool) $check;
		}
		$meta_value = wp_unslash( $meta_value );
		$GLOBALS['stonewright_test_post_meta_calls'][] = [
			'action'    => 'update_metadata',
			'meta_type' => $meta_type,
			'post_id'   => $object_id,
			'meta_key'  => $meta_key,
			'value'     => $meta_value,
		];
		if ( 'post' === $meta_type && isset( $GLOBALS['stonewright_test_posts'][ $object_id ] ) ) {
			$post                              = $GLOBALS['stonewright_test_posts'][ $object_id ];
			$meta                              = (array) ( $post->meta ?? [] );
			$meta[ $meta_key ]                 = $meta_value;
			$post->meta                        = $meta;
			$GLOBALS['stonewright_test_posts'][ $object_id ] = $post;
		}
		return true;
	}
}

if ( ! function_exists( 'add_post_meta' ) ) {
	function add_post_meta( int $post_id, string $meta_key, mixed $meta_value, bool $unique = false ): int|bool {
		$check = apply_filters( 'add_post_metadata', null, $post_id, $meta_key, $meta_value, $unique );
		if ( null !== $check ) {
			return (bool) $check;
		}
		$GLOBALS['stonewright_test_post_meta_calls'][] = [
			'action'   => 'add',
			'post_id'  => $post_id,
			'meta_key' => $meta_key,
			'value'    => $meta_value,
		];
		return true;
	}
}

if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( int $post_id, string $meta_key, mixed $meta_value = '' ): bool {
		$check = apply_filters( 'delete_post_metadata', null, $post_id, $meta_key, $meta_value, false );
		if ( null !== $check ) {
			return (bool) $check;
		}
		$GLOBALS['stonewright_test_post_meta_calls'][] = [
			'action'   => 'delete',
			'post_id'  => $post_id,
			'meta_key' => $meta_key,
			'value'    => $meta_value,
		];
		if ( isset( $GLOBALS['stonewright_test_posts'][ $post_id ] ) ) {
			$post = $GLOBALS['stonewright_test_posts'][ $post_id ];
			$meta = (array) ( $post->meta ?? [] );
			unset( $meta[ $meta_key ] );
			$post->meta = $meta;
			$GLOBALS['stonewright_test_posts'][ $post_id ] = $post;
		}
		return true;
	}
}

if ( ! function_exists( 'delete_metadata' ) ) {
	function delete_metadata( string $meta_type, int $object_id, string $meta_key, mixed $meta_value = '', bool $delete_all = false ): bool {
		$GLOBALS['stonewright_test_post_meta_calls'][] = [
			'action'    => 'delete_metadata',
			'meta_type' => $meta_type,
			'post_id'   => $object_id,
			'meta_key'  => $meta_key,
			'value'     => $meta_value,
		];
		if ( 'post' === $meta_type && isset( $GLOBALS['stonewright_test_posts'][ $object_id ] ) ) {
			$post = $GLOBALS['stonewright_test_posts'][ $object_id ];
			$meta = (array) ( $post->meta ?? [] );
			unset( $meta[ $meta_key ] );
			$post->meta = $meta;
			$GLOBALS['stonewright_test_posts'][ $object_id ] = $post;
		}
		return true;
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	/**
	 * @return array<string, array<int, mixed>>|mixed
	 */
	function get_post_meta( int $post_id, string $key = '', bool $single = false ): mixed {
		$post = $GLOBALS['stonewright_test_posts'][ $post_id ] ?? null;
		if ( null === $post ) {
			return $key !== '' ? ( $single ? '' : [] ) : [];
		}
		$all_meta = (array) ( $post->meta ?? [] );
		if ( '' === $key ) {
			return array_map( fn( $v ) => [ $v ], $all_meta );
		}
		$val = $all_meta[ $key ] ?? null;
		if ( null === $val ) {
			return $single ? '' : [];
		}
		return $single ? $val : [ $val ];
	}
}

// ---------------------------------------------------------------------------
// wp_insert_post / wp_update_post stubs.
// Tests may override $GLOBALS['stonewright_test_wp_insert_post_return'] or
// $GLOBALS['stonewright_test_wp_update_post_return'] to control the return.
// Default: auto-increment from $GLOBALS['stonewright_test_next_post_id'].
// ---------------------------------------------------------------------------
$GLOBALS['stonewright_test_next_post_id']          ??= 1001;
$GLOBALS['stonewright_test_inserted_posts']        ??= [];
$GLOBALS['stonewright_test_wp_insert_post_return'] ??= null;
$GLOBALS['stonewright_test_wp_update_post_return'] ??= null;
$GLOBALS['stonewright_test_wp_insert_post_calls']  ??= [];
$GLOBALS['stonewright_test_wp_update_post_calls']  ??= [];

if ( ! function_exists( 'wp_insert_post' ) ) {
	/**
	 * @param array<string, mixed> $postarr
	 * @return int|\WP_Error
	 */
	function wp_insert_post( array $postarr, bool $wp_error = false ): int|\WP_Error {
		$GLOBALS['stonewright_test_wp_insert_post_calls'][] = $postarr;
		if ( null !== $GLOBALS['stonewright_test_wp_insert_post_return'] ) {
			$ret = $GLOBALS['stonewright_test_wp_insert_post_return'];
			$GLOBALS['stonewright_test_wp_insert_post_return'] = null;
			return $ret;
		}
		$postarr = wp_unslash( $postarr );
		$id = (int) $GLOBALS['stonewright_test_next_post_id']++;
		$GLOBALS['stonewright_test_inserted_posts'][] = array_merge( [ 'ID' => $id ], $postarr );
		// Also register in test posts so get_post() can find it.
		$GLOBALS['stonewright_test_posts'][ $id ] = (object) array_merge(
			[
				'ID'           => $id,
				'post_type'    => $postarr['post_type'] ?? 'post',
				'post_status'  => $postarr['post_status'] ?? 'draft',
				'post_title'   => $postarr['post_title'] ?? '',
				'post_content' => $postarr['post_content'] ?? '',
				'post_excerpt' => $postarr['post_excerpt'] ?? '',
				'post_parent'  => $postarr['post_parent'] ?? 0,
				'post_name'    => $postarr['post_name'] ?? '',
			],
			$postarr
		);
		// WordPress fires this once the row exists; listeners that collect created posts rely on it.
		do_action( 'wp_insert_post', $id, $GLOBALS['stonewright_test_posts'][ $id ], false );
		return $id;
	}
}

if ( ! function_exists( 'wp_update_post' ) ) {
	/**
	 * @param array<string, mixed> $postarr
	 * @return int|\WP_Error
	 */
	function wp_update_post( array $postarr, bool $wp_error = false ): int|\WP_Error {
		$GLOBALS['stonewright_test_wp_update_post_calls'][] = $postarr;
		if ( null !== $GLOBALS['stonewright_test_wp_update_post_return'] ) {
			$ret = $GLOBALS['stonewright_test_wp_update_post_return'];
			$GLOBALS['stonewright_test_wp_update_post_return'] = null;
			return $ret;
		}
		$postarr = wp_unslash( $postarr );
		$id = (int) ( $postarr['ID'] ?? 0 );
		if ( isset( $GLOBALS['stonewright_test_posts'][ $id ] ) ) {
			foreach ( $postarr as $k => $v ) {
				$GLOBALS['stonewright_test_posts'][ $id ]->{ $k } = $v;
			}
		}
		return $id;
	}
}

if ( ! function_exists( 'post_type_supports' ) ) {
	function post_type_supports( string $post_type, string $feature ): bool {
		return false;
	}
}

if ( ! function_exists( 'wp_delete_post' ) ) {
	/**
	 * @return \WP_Post|false|null
	 */
	function wp_delete_post( int $post_id, bool $force_delete = false ): mixed {
		// A nav menu item is a post of a menu: deleting it takes it out of the menu.
		foreach ( (array) ( $GLOBALS['stonewright_test_nav_menus'] ?? [] ) as $menu ) {
			if ( isset( $menu->items[ $post_id ] ) ) {
				unset( $menu->items[ $post_id ] );
				return (object) [ 'ID' => $post_id, 'post_type' => 'nav_menu_item' ];
			}
		}
		$post = $GLOBALS['stonewright_test_posts'][ $post_id ] ?? null;
		if ( null === $post ) {
			return false;
		}
		$GLOBALS['stonewright_test_deleted_posts'][] = [
			'post_id' => $post_id,
			'force'   => $force_delete,
		];
		if ( $force_delete ) {
			unset( $GLOBALS['stonewright_test_posts'][ $post_id ] );
		} else {
			$GLOBALS['stonewright_test_posts'][ $post_id ]->post_status = 'trash';
		}
		return $post;
	}
}

if ( ! function_exists( 'get_the_title' ) ) {
	function get_the_title( int|object $post = 0 ): string {
		if ( is_object( $post ) ) {
			return (string) ( $post->post_title ?? '' );
		}
		$record = $GLOBALS['stonewright_test_posts'][ (int) $post ] ?? null;
		return null === $record ? '' : (string) ( $record->post_title ?? '' );
	}
}

if ( ! function_exists( 'wp_save_post_revision' ) ) {
	function wp_save_post_revision( int $post_id ): int|\WP_Error|null {
		return 9001;
	}
}

// ---------------------------------------------------------------------------
// Minimal sanitize_key / wp_kses_post / wp_set_post_categories / etc.
// ---------------------------------------------------------------------------
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $key ): string {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) ?? '';
	}
}

if ( ! function_exists( 'wp_kses_post' ) ) {
	function wp_kses_post( string $content ): string {
		$GLOBALS['stonewright_test_wp_kses_post_calls'][] = $content;
		// A test that needs kses to strip something installs a callback; without one the content passes through.
		$callback = $GLOBALS['stonewright_test_wp_kses_post_callback'] ?? null;
		return is_callable( $callback ) ? (string) $callback( $content ) : $content;
	}
}

if ( ! function_exists( 'wp_kses' ) ) {
	/**
	 * Minimal wp_kses stand-in that honors an explicit tag/protocol allowlist.
	 *
	 * @param array<string, mixed>|string $allowed_html
	 * @param array<int, string>          $allowed_protocols
	 */
	function wp_kses( string $content, $allowed_html, array $allowed_protocols = [] ): string {
		$GLOBALS['stonewright_test_wp_kses_calls'][] = [
			'content'           => $content,
			'allowed_html'      => $allowed_html,
			'allowed_protocols' => $allowed_protocols,
		];

		if ( ! is_array( $allowed_html ) ) {
			return '';
		}

		$allowed_html = array_change_key_case( $allowed_html, CASE_LOWER );
		$content      = preg_replace( '/<!--.*?-->/s', '', $content ) ?? '';

		return preg_replace_callback(
			'/<(\/)?([a-zA-Z0-9]+)([^>]*)>/',
			static function ( array $matches ) use ( $allowed_html, $allowed_protocols ): string {
				$closing = '/' === $matches[1];
				$tag     = strtolower( $matches[2] );
				if ( ! isset( $allowed_html[ $tag ] ) ) {
					return '';
				}
				if ( $closing ) {
					return '</' . $tag . '>';
				}

				$allowed_attrs = is_array( $allowed_html[ $tag ] ) ? $allowed_html[ $tag ] : [];
				$attrs_out     = '';
				if ( preg_match_all( '/([a-zA-Z_:][a-zA-Z0-9:._-]*)\s*=\s*(["\'])(.*?)\2/s', $matches[3], $attr_matches, PREG_SET_ORDER ) ) {
					foreach ( $attr_matches as $attr ) {
						$name = strtolower( $attr[1] );
						if ( ! array_key_exists( $name, $allowed_attrs ) ) {
							continue;
						}
						$value = html_entity_decode( $attr[3], ENT_QUOTES, 'UTF-8' );
						if ( in_array( $name, [ 'href', 'src' ], true ) && [] !== $allowed_protocols ) {
							$scheme = strtolower( (string) ( parse_url( $value, PHP_URL_SCHEME ) ?: '' ) );
							if ( ! in_array( $scheme, $allowed_protocols, true ) ) {
								continue;
							}
						}
						$attrs_out .= ' ' . $name . '="' . htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ) . '"';
					}
				}

				return '<' . $tag . $attrs_out . '>';
			},
			$content
		) ?? '';
	}
}

if ( ! function_exists( 'wp_slash' ) ) {
	function wp_slash( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return array_map( 'wp_slash', $value );
		}
		return is_string( $value ) ? addslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'clean_post_cache' ) ) {
	function clean_post_cache( int|object $post ): void {
	}
}

if ( ! function_exists( 'did_action' ) ) {
	function did_action( string $hook_name ): int {
		$override = $GLOBALS['stonewright_test_did_actions'][ $hook_name ] ?? null;
		if ( is_int( $override ) || is_numeric( $override ) ) {
			return (int) $override;
		}
		if ( 'elementor/loaded' === $hook_name ) {
			return 1;
		}
		return 0;
	}
}

if ( ! function_exists( 'doing_action' ) ) {
	function doing_action( string $hook_name ): bool {
		return did_action( $hook_name ) > 0 && ! empty( $GLOBALS['stonewright_test_doing_action'][ $hook_name ] );
	}
}

if ( ! function_exists( 'wp_set_post_categories' ) ) {
	function wp_set_post_categories( int $post_id, array $post_categories = [], bool $append = false ): array|bool {
		return $post_categories;
	}
}

if ( ! function_exists( 'wp_set_post_tags' ) ) {
	function wp_set_post_tags( int $post_id, array|string $tags = [], bool $append = false ): array|bool|null {
		return [];
	}
}

if ( ! function_exists( 'wp_set_object_terms' ) ) {
	function wp_set_object_terms( int $object_id, string|int|array $terms, string $taxonomy, bool $append = false ): array|\WP_Error {
		$terms = array_values(
			array_map(
				static function ( $term ) use ( $taxonomy ): string {
					// An integer is a term id: keep the slug of the registered term that has it.
					if ( is_int( $term ) ) {
						foreach ( $GLOBALS['stonewright_test_terms'][ $taxonomy ] ?? [] as $slug => $known ) {
							if ( (int) ( $known->term_id ?? 0 ) === $term ) {
								return (string) $slug;
							}
						}
					}
					return (string) $term;
				},
				(array) $terms
			)
		);
		$store = $GLOBALS['stonewright_test_object_terms'] ?? [];
		if ( $append && isset( $store[ $object_id ][ $taxonomy ] ) && is_array( $store[ $object_id ][ $taxonomy ] ) ) {
			$terms = array_values( array_unique( array_merge( $store[ $object_id ][ $taxonomy ], $terms ) ) );
		}
		$store[ $object_id ][ $taxonomy ] = $terms;
		$GLOBALS['stonewright_test_object_terms'] = $store;
		foreach ( $terms as $term ) {
			if ( isset( $GLOBALS['stonewright_test_terms'][ $taxonomy ][ (string) $term ] ) ) {
				continue;
			}
			$GLOBALS['stonewright_test_terms'][ $taxonomy ][ (string) $term ] = (object) [
				'term_id' => crc32( $taxonomy . ':' . $term ),
				'name'    => (string) $term,
				'slug'    => (string) $term,
			];
		}
		return $terms;
	}
}

if ( ! function_exists( 'get_the_terms' ) ) {
	/**
	 * @return array<int, object>|false
	 */
	function get_the_terms( int|object $post, string $taxonomy ) {
		$id = is_object( $post ) ? (int) ( $post->ID ?? 0 ) : (int) $post;
		$slugs = $GLOBALS['stonewright_test_object_terms'][ $id ][ $taxonomy ] ?? [];
		if ( [] === $slugs ) {
			return false;
		}
		$out = [];
		foreach ( (array) $slugs as $slug ) {
			$out[] = $GLOBALS['stonewright_test_terms'][ $taxonomy ][ (string) $slug ] ?? (object) [
				'term_id' => 0,
				'name'    => (string) $slug,
				'slug'    => (string) $slug,
			];
		}
		return $out;
	}
}

if ( ! function_exists( 'get_terms' ) ) {
	/**
	 * @param array<string, mixed>|string $args
	 * @return array<int, object>
	 */
	function get_terms( array|string $args = [] ): array {
		if ( is_string( $args ) ) {
			$args = [ 'taxonomy' => $args ];
		}
		$taxonomy = (string) ( $args['taxonomy'] ?? '' );
		$rows     = $GLOBALS['stonewright_test_terms'][ $taxonomy ] ?? [];
		return array_values( $rows );
	}
}

if ( ! function_exists( 'get_block_pattern_categories' ) ) {
	/**
	 * @return array<string, array<string, mixed>>
	 */
	function get_block_pattern_categories(): array {
		$registered = $GLOBALS['stonewright_test_pattern_categories'] ?? [];
		return is_array( $registered ) ? $registered : [];
	}
}

if ( ! function_exists( 'wp_insert_term' ) ) {
	/**
	 * @param array<string, mixed> $args
	 * @return array{term_id:int,term_taxonomy_id:int}|\WP_Error
	 */
	function wp_insert_term( string $term, string $taxonomy, array $args = [] ) {
		$slug = sanitize_title( (string) ( $args['slug'] ?? $term ) );
		// A test can make the stub store a name and a slug the way core does (entities, a unique suffix).
		if ( isset( $GLOBALS['stonewright_test_insert_term_transform'] ) && is_callable( $GLOBALS['stonewright_test_insert_term_transform'] ) ) {
			[ $term, $slug ] = ( $GLOBALS['stonewright_test_insert_term_transform'] )( $term, $slug );
		}
		$id   = (int) sprintf( '%u', crc32( $taxonomy . ':' . $slug ) );
		$GLOBALS['stonewright_test_terms'][ $taxonomy ][ $slug ] = (object) [
			'term_id' => $id,
			'name'    => $term,
			'slug'    => $slug,
		];
		return [ 'term_id' => $id, 'term_taxonomy_id' => $id ];
	}
}

if ( ! function_exists( 'get_edit_post_link' ) ) {
	function get_edit_post_link( int $id = 0, string $context = 'display' ): ?string {
		return 'https://example.test/wp-admin/post.php?post=' . $id . '&action=edit';
	}
}

if ( ! function_exists( 'get_preview_post_link' ) ) {
	function get_preview_post_link( int|object|null $post = null, array $query_args = [], string $preview_link = '' ): string {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;
		return $GLOBALS['stonewright_test_preview_links'][ $id ] ?? 'https://example.test/?p=' . $id . '&preview=true';
	}
}

if ( ! function_exists( 'get_post_status' ) ) {
	function get_post_status( int|object $post ): string|false {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;
		return $GLOBALS['stonewright_test_posts'][ $id ]->post_status ?? 'draft';
	}
}

if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( int|object|null $post = null ): string|false {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;
		return $GLOBALS['stonewright_test_posts'][ $id ]->post_type ?? false;
	}
}

if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( int|object $post = 0, bool $leavename = false ): string|false {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;
		return $GLOBALS['stonewright_test_permalinks'][ $id ] ?? 'https://example.test/?p=' . $id;
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( string $text, bool $remove_breaks = false ): string {
		$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text ) ?? $text;
		$text = strip_tags( $text );
		if ( $remove_breaks ) {
			$text = preg_replace( '/[\\r\\n\\t ]+/', ' ', $text ) ?? $text;
		}
		return trim( $text );
	}
}

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( string $title, string $fallback_title = '', string $context = 'save' ): string {
		// Mirrors the part of sanitize_title_with_dashes() the plugin relies on:
		// whitespace becomes a single dash instead of disappearing.
		$slug = strtolower( trim( $title ) );
		$slug = (string) preg_replace( '/[^a-z0-9_\s-]/', '', $slug );
		$slug = (string) preg_replace( '/[\s-]+/', '-', $slug );
		$slug = trim( $slug, '-' );

		return '' === $slug ? sanitize_key( $fallback_title ) : $slug;
	}
}

if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( mixed $data ): mixed {
		if ( is_string( $data ) && str_starts_with( $data, 'a:' ) ) {
			return @unserialize( $data );
		}
		return $data;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ): mixed {
		return parse_url( $url, $component );
	}
}

if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir(): array {
		if ( isset( $GLOBALS['stonewright_test_upload_dir'] ) && is_array( $GLOBALS['stonewright_test_upload_dir'] ) ) {
			return $GLOBALS['stonewright_test_upload_dir'];
		}
		$base = WP_CONTENT_DIR . '/uploads';
		wp_mkdir_p( $base );
		return [
			'basedir' => $base,
			'baseurl' => 'https://example.test/wp-content/uploads',
		];
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( string $path ): string {
		return rtrim( $path, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'download_url' ) ) {
	function download_url( string $url, int $timeout = 300, bool $signature_verification = false ): string|\WP_Error {
		if ( isset( $GLOBALS['stonewright_test_download_url'] ) && is_callable( $GLOBALS['stonewright_test_download_url'] ) ) {
			return ( $GLOBALS['stonewright_test_download_url'] )( $url, $timeout, $signature_verification );
		}

		$path = tempnam( sys_get_temp_dir(), 'stonewright-download-' );
		if ( false === $path ) {
			return new \WP_Error( 'download_failed', 'Could not create temp file.' );
		}
		file_put_contents( $path, 'test' );
		return $path;
	}
}

if ( ! function_exists( 'media_handle_sideload' ) ) {
	function media_handle_sideload( array $file_array, int $post_id = 0, string $desc = '', array $post_data = [] ): int|\WP_Error {
		if ( isset( $GLOBALS['stonewright_test_media_handle_sideload'] ) && is_callable( $GLOBALS['stonewright_test_media_handle_sideload'] ) ) {
			return ( $GLOBALS['stonewright_test_media_handle_sideload'] )( $file_array, $post_id, $desc, $post_data );
		}

		$id = (int) $GLOBALS['stonewright_test_next_post_id']++;
		$GLOBALS['stonewright_test_posts'][ $id ] = (object) [
			'ID'             => $id,
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_title'     => $file_array['name'] ?? 'attachment',
			'post_content'   => '',
			'post_excerpt'   => '',
			'post_parent'    => $post_id,
			'post_name'      => sanitize_title( (string) ( $file_array['name'] ?? 'attachment' ) ),
			'post_mime_type' => 'text/plain',
			'meta'           => [],
		];
		return $id;
	}
}


if ( ! function_exists( 'media_sideload_image' ) ) {
	/**
	 * @return int|string|\WP_Error
	 */
	function media_sideload_image( string $file, int $post_id = 0, string $desc = '', string $return_type = 'html' ) {
		if ( isset( $GLOBALS['stonewright_test_media_sideload_image'] ) && is_callable( $GLOBALS['stonewright_test_media_sideload_image'] ) ) {
			return ( $GLOBALS['stonewright_test_media_sideload_image'] )( $file, $post_id, $desc, $return_type );
		}
		$id = media_handle_sideload(
			[
				'name'     => basename( (string) ( wp_parse_url( $file, PHP_URL_PATH ) ?: 'image.jpg' ) ),
				'tmp_name' => $file,
			],
			$post_id,
			$desc
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		if ( 'id' === $return_type ) {
			return (int) $id;
		}
		if ( 'src' === $return_type ) {
			return (string) wp_get_attachment_url( (int) $id );
		}
		return '<img src="' . esc_url( (string) wp_get_attachment_url( (int) $id ) ) . '" alt="" />';
	}
}

if ( ! function_exists( 'wp_get_attachment_url' ) ) {
	function wp_get_attachment_url( int $attachment_id ): string|false {
		return 'https://example.test/wp-content/uploads/attachment-' . $attachment_id . '.txt';
	}
}

if ( ! function_exists( 'get_post_mime_type' ) ) {
	function get_post_mime_type( int|object $post ): string|false {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;
		return $GLOBALS['stonewright_test_posts'][ $id ]->post_mime_type ?? 'text/plain';
	}
}

if ( ! function_exists( 'wp_get_attachment_metadata' ) ) {
	function wp_get_attachment_metadata( int $attachment_id, bool $unfiltered = false ): array|false {
		return $GLOBALS['stonewright_test_attachment_meta'][ $attachment_id ] ?? [];
	}
}

if ( ! function_exists( 'get_attached_file' ) ) {
	function get_attached_file( int $attachment_id, bool $unfiltered = false ): string|false {
		$path = WP_CONTENT_DIR . '/uploads/attachment-' . $attachment_id . '.txt';
		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, 'test' );
		return $path;
	}
}

if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
	function wp_generate_attachment_metadata( int $attachment_id, string $file ): array {
		if ( isset( $GLOBALS['stonewright_test_generated_attachment_meta'] ) ) {
			return $GLOBALS['stonewright_test_generated_attachment_meta'];
		}
		return [ 'file' => basename( $file ) ];
	}
}

if ( ! function_exists( 'wp_update_attachment_metadata' ) ) {
	function wp_update_attachment_metadata( int $attachment_id, array $data ): bool {
		$GLOBALS['stonewright_test_attachment_meta'][ $attachment_id ] = $data;
		return true;
	}
}

if ( ! function_exists( 'parse_blocks' ) ) {
	/**
	 * Block grammar parser with the semantics of the WordPress block parser:
	 * text between root-level blocks (including blank separators) becomes a
	 * freeform block with a null name, text inside a block stays in
	 * innerHTML / innerContent, and child blocks sit in innerBlocks.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	function parse_blocks( string $content ): array {
		$pattern = '/<!--\s+(?P<closer>\/)?wp:(?P<ns>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+)|(?:}+(?=})))*+}\s+)?(?P<void>\/)?-->/s';
		preg_match_all( $pattern, $content, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		$freeform = static fn( string $text ): array => [
			'blockName'    => null,
			'attrs'        => [],
			'innerBlocks'  => [],
			'innerHTML'    => $text,
			'innerContent' => [ $text ],
		];
		$make     = static function ( array $token ): array {
			$raw_attrs = trim( (string) ( $token['attrs'][0] ?? '' ) );
			$attrs     = '' !== $raw_attrs ? json_decode( $raw_attrs, true ) : [];
			return [
				'blockName'    => ( '' !== $token['ns'][0] ? $token['ns'][0] : 'core/' ) . $token['name'][0],
				'attrs'        => is_array( $attrs ) ? $attrs : [],
				'innerBlocks'  => [],
				'innerHTML'    => '',
				'innerContent' => [],
			];
		};
		$attach   = static function ( array &$output, array &$stack, array $block ): void {
			if ( [] === $stack ) {
				$output[] = $block;
				return;
			}
			$top                             = count( $stack ) - 1;
			$stack[ $top ]['innerBlocks'][]  = $block;
			$stack[ $top ]['innerContent'][] = null;
		};

		$output = [];
		$stack  = [];
		$offset = 0;
		foreach ( $tokens as $token ) {
			$start  = (int) $token[0][1];
			$length = strlen( $token[0][0] );
			$text   = substr( $content, $offset, $start - $offset );
			$closer = '' !== ( $token['closer'][0] ?? '' );
			$void   = '' !== ( $token['void'][0] ?? '' );

			if ( $closer ) {
				if ( [] === $stack ) {
					continue;
				}
				$frame = array_pop( $stack );
				if ( '' !== $text ) {
					$frame['innerHTML']     .= $text;
					$frame['innerContent'][] = $text;
				}
				$attach( $output, $stack, $frame );
				$offset = $start + $length;
				continue;
			}

			if ( [] === $stack ) {
				if ( '' !== $text ) {
					$output[] = $freeform( $text );
				}
			} elseif ( '' !== $text ) {
				$top                             = count( $stack ) - 1;
				$stack[ $top ]['innerHTML']     .= $text;
				$stack[ $top ]['innerContent'][] = $text;
			}

			$block  = $make( $token );
			$offset = $start + $length;
			if ( $void ) {
				$attach( $output, $stack, $block );
				continue;
			}
			$stack[] = $block;
		}

		$tail = substr( $content, $offset );
		while ( [] !== $stack ) {
			$frame = array_pop( $stack );
			if ( '' !== $tail ) {
				$frame['innerHTML']     .= $tail;
				$frame['innerContent'][] = $tail;
				$tail                    = '';
			}
			$attach( $output, $stack, $frame );
		}
		if ( '' !== $tail ) {
			$output[] = $freeform( $tail );
		}

		return $output;
	}
}

if ( ! function_exists( 'serialize_blocks' ) ) {
	function serialize_blocks( array $blocks ): string {
		return implode( '', array_map( 'serialize_block', $blocks ) );
	}
}

if ( ! function_exists( 'serialize_block' ) ) {
	/**
	 * Minimal serialize_block stub: produces WordPress block comment delimiters.
	 *
	 * @param array<string, mixed> $block
	 */
	function serialize_block( array $block ): string {
		$name        = (string) ( $block['blockName'] ?? '' );
		$attrs       = $block['attrs'] ?? [];
		$inner_blocks = $block['innerBlocks'] ?? [];
		$inner_html   = (string) ( $block['innerHTML'] ?? '' );

		if ( '' === $name ) {
			return $inner_html;
		}
		$attrs_json = ! empty( $attrs ) ? ' ' . (string) json_encode( $attrs ) : '';

		if ( empty( $inner_blocks ) ) {
			return '<!-- wp:' . $name . $attrs_json . ' -->' . $inner_html . '<!-- /wp:' . $name . ' -->';
		}

		// Build from innerContent: null entries are replaced by serialized inner blocks.
		$inner_content = $block['innerContent'] ?? [ $inner_html ];
		$block_idx     = 0;
		$out           = '';
		foreach ( $inner_content as $piece ) {
			if ( null === $piece ) {
				if ( isset( $inner_blocks[ $block_idx ] ) ) {
					$out .= serialize_block( $inner_blocks[ $block_idx ] );
					$block_idx++;
				}
			} else {
				$out .= (string) $piece;
			}
		}

		return '<!-- wp:' . $name . $attrs_json . ' -->' . $out . '<!-- /wp:' . $name . ' -->';
	}
}

if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( array $args = [] ): array {
		$posts = array_values( $GLOBALS['stonewright_test_posts'] ?? [] );

		if ( isset( $args['post_type'] ) ) {
			$post_types = (array) $args['post_type'];
			$posts      = array_values(
				array_filter(
					$posts,
					static fn( object $post ): bool => in_array( (string) ( $post->post_type ?? '' ), $post_types, true )
				)
			);
		}

		// A simple taxonomy filter: a post carries the terms it belongs to in $post->stonewright_test_terms[ taxonomy ].
		foreach ( (array) ( $args['tax_query'] ?? [] ) as $clause ) {
			if ( ! is_array( $clause ) || ! isset( $clause['taxonomy'] ) ) {
				continue;
			}
			$posts = array_values(
				array_filter(
					$posts,
					static fn( object $post ): bool => [] !== array_intersect( (array) ( $clause['terms'] ?? [] ), (array) ( $post->stonewright_test_terms[ $clause['taxonomy'] ] ?? [] ) )
				)
			);
		}

		if ( isset( $args['post_status'] ) && ! in_array( 'any', (array) $args['post_status'], true ) ) {
			$statuses = (array) $args['post_status'];
			$posts    = array_values(
				array_filter(
					$posts,
					static fn( object $post ): bool => in_array( (string) ( $post->post_status ?? '' ), $statuses, true )
				)
			);
		}

		if ( isset( $args['name'] ) && '' !== (string) $args['name'] ) {
			$names = [ (string) $args['name'] ];
			$posts = array_values(
				array_filter(
					$posts,
					static fn( object $post ): bool => in_array( (string) ( $post->post_name ?? '' ), $names, true )
				)
			);
		}

		if ( isset( $args['post_mime_type'] ) && null !== $args['post_mime_type'] && '' !== $args['post_mime_type'] ) {
			$mime_filter = (string) $args['post_mime_type'];
			$posts       = array_values(
				array_filter(
					$posts,
					static function ( object $post ) use ( $mime_filter ): bool {
						$mime = (string) ( $post->post_mime_type ?? '' );
						if ( str_ends_with( $mime_filter, '/*' ) ) {
							return str_starts_with( $mime, rtrim( $mime_filter, '*' ) );
						}
						if ( ! str_contains( $mime_filter, '/' ) ) {
							return str_starts_with( $mime, $mime_filter . '/' );
						}
						return $mime === $mime_filter;
					}
				)
			);
		}

		// WP search: title, excerpt and content, case-insensitive.
		if ( isset( $args['s'] ) && '' !== (string) $args['s'] ) {
			$needle = strtolower( (string) $args['s'] );
			$posts  = array_values(
				array_filter(
					$posts,
					static fn( object $post ): bool => str_contains( strtolower( (string) ( $post->post_title ?? '' ) . ' ' . (string) ( $post->post_excerpt ?? '' ) . ' ' . (string) ( $post->post_content ?? '' ) ), $needle )
				)
			);
		}

		// A meta query of LIKE clauses joined by OR, enough for an alt text or file name search. Other meta queries are ignored.
		$like_clauses = isset( $args['meta_query'] ) && is_array( $args['meta_query'] )
			? array_values( array_filter( $args['meta_query'], static fn( mixed $clause ): bool => is_array( $clause ) && 'LIKE' === ( $clause['compare'] ?? '' ) ) )
			: [];
		if ( [] !== $like_clauses ) {
			$clauses = $like_clauses;
			$posts   = array_values(
				array_filter(
					$posts,
					static function ( object $post ) use ( $clauses ): bool {
						foreach ( $clauses as $clause ) {
							if ( ! isset( $clause['key'] ) ) {
								continue;
							}
							$value = strtolower( (string) ( ( (array) ( $post->meta ?? [] ) )[ $clause['key'] ] ?? '' ) );
							if ( '' !== $value && str_contains( $value, strtolower( (string) ( $clause['value'] ?? '' ) ) ) ) {
								return true;
							}
						}
						return false;
					}
				)
			);
		}

		if ( isset( $args['post_parent'] ) && '' !== (string) $args['post_parent'] ) {
			$parent = (int) $args['post_parent'];
			$posts  = array_values(
				array_filter(
					$posts,
					static fn( object $post ): bool => (int) ( $post->post_parent ?? 0 ) === $parent
				)
			);
		}

		if ( isset( $args['post__in'] ) && is_array( $args['post__in'] ) ) {
			$wanted = array_map( 'intval', $args['post__in'] );
			$posts  = array_values(
				array_filter(
					$posts,
					static fn( object $post ): bool => in_array( (int) ( $post->ID ?? 0 ), $wanted, true )
				)
			);
		}

		usort(
			$posts,
			static fn( object $a, object $b ): int => ( (int) ( $b->ID ?? 0 ) <=> (int) ( $a->ID ?? 0 ) )
		);

		$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
		$limit  = isset( $args['posts_per_page'] ) ? (int) $args['posts_per_page'] : -1;
		if ( $limit >= 0 ) {
			$posts = array_slice( $posts, $offset, $limit );
		} elseif ( $offset > 0 ) {
			$posts = array_slice( $posts, $offset );
		}

		if ( 'ids' === ( $args['fields'] ?? '' ) ) {
			return array_map( static fn( object $post ): int => (int) ( $post->ID ?? 0 ), $posts );
		}

		return $posts;
	}
}

if ( ! function_exists( 'get_block_template' ) ) {
	function get_block_template( string $id, string $template_type = 'wp_template' ): object|null {
		// A test can install a lookup that resolves ids the way core does.
		if ( isset( $GLOBALS['stonewright_test_block_template_lookup'] ) && is_callable( $GLOBALS['stonewright_test_block_template_lookup'] ) ) {
			return ( $GLOBALS['stonewright_test_block_template_lookup'] )( $id, $template_type );
		}
		return (object) [
			'id'      => $id,
			'wp_id'   => 1,
			'type'    => $template_type,
			'slug'    => 'contract',
			'theme'   => 'stonewright-theme',
			'content' => '<!-- wp:paragraph --><p>Template</p><!-- /wp:paragraph -->',
		];
	}
}

if ( ! function_exists( 'get_block_templates' ) ) {
	function get_block_templates( array $query = [], string $template_type = 'wp_template' ): array {
		return [];
	}
}

if ( ! function_exists( 'wp_safe_remote_post' ) ) {
	function wp_safe_remote_post( string $url, array $args = [] ): array|\WP_Error {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		$GLOBALS['stonewright_test_companion_requests'] ??= [];
		$GLOBALS['stonewright_test_companion_requests'][] = [
			'path'    => $path,
			'url'     => $url,
			'body'    => isset( $args['body'] ) && is_string( $args['body'] )
				? ( json_decode( $args['body'], true ) ?: [] )
				: [],
			'headers' => (array) ( $args['headers'] ?? [] ),
		];

		// Per-test overrides: $GLOBALS['stonewright_test_companion_responses'][ $path ]
		// A null value falls through to defaults; a WP_Error is returned directly so
		// callers can exercise the is_wp_error($response) propagation path.
		$overrides = $GLOBALS['stonewright_test_companion_responses'] ?? [];
		if ( array_key_exists( $path, $overrides ) && $overrides[ $path ] !== null ) {
			$override = $overrides[ $path ];
			if ( $override instanceof \WP_Error ) {
				return $override;
			}
			return [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode( $override ),
			];
		}

		$body = match ( $path ) {
			'/health' => [
				'status'           => 'ok',
				'contract_version' => '1.0.0',
			],
			'/wp-cli/status' => [
				'ok'          => true,
				'available'   => true,
				'command'     => [ 'wp', 'cli', 'info', '--format=json' ],
				'cwd'         => 'D:/Sites/site',
				'stdout'      => '{"wp_cli_version":"2.12.0"}',
				'stderr'      => '',
				'exit_code'   => 0,
				'duration_ms' => 1,
			],
			'/wp-cli/discover' => [
				'ok'          => true,
				'available'   => true,
				'command'     => [ 'wp', 'cli', 'cmd-dump' ],
				'cwd'         => 'D:/Sites/site',
				'stdout'      => '{"name":"wp"}',
				'stderr'      => '',
				'exit_code'   => 0,
				'duration_ms' => 1,
				'parsed_json' => [ 'name' => 'wp' ],
			],
			'/wp-cli/run' => [
				'ok'          => true,
				'available'   => true,
				'command'     => [ 'wp', 'post', 'list' ],
				'cwd'         => 'D:/Sites/site',
				'stdout'      => '[]',
				'stderr'      => '',
				'exit_code'   => 0,
				'duration_ms' => 1,
			],
			'/wp-cli/batch' => [
				'ok'        => true,
				'count'     => 2,
				'succeeded' => 2,
				'failed'    => 0,
				'stopped'   => false,
				'results'   => [
					[
						'ok'           => true,
						'available'    => true,
						'exit_code'    => 0,
						'duration_ms'  => 1,
						'stdout_bytes' => 0,
						'stderr_bytes' => 0,
					],
				],
			],
			'/wp-cli/job-start' => [
				'ok'            => true,
				'job_id'        => 'wpcli_fixture',
				'status'        => 'running',
				'kind'          => 'batch',
				'command_count' => 2,
				'started_at'    => '2026-06-16T20:00:00.000Z',
				'completed_at'  => null,
				'duration_ms'   => 1,
				'result'        => null,
			],
			'/wp-cli/job-status' => [
				'ok'            => true,
				'job_id'        => 'wpcli_fixture',
				'status'        => 'succeeded',
				'kind'          => 'batch',
				'command_count' => 2,
				'started_at'    => '2026-06-16T20:00:00.000Z',
				'completed_at'  => '2026-06-16T20:00:01.000Z',
				'duration_ms'   => 1000,
				'result'        => [ 'ok' => true ],
			],
			default => [
				'ok'     => true,
				'issues' => [],
			],
		};
		// Use json_encode (not wp_json_encode) so the test's global stub override
		// for wp_json_encode is not consumed here when tests inject false.
		return [
			'response' => [ 'code' => 200 ],
			'body'     => (string) json_encode( $body ),
		];
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( string $url, array $args = [] ): array|\WP_Error {
		$GLOBALS['stonewright_test_wp_remote_get_calls'][] = [ 'url' => $url, 'args' => $args ];

		$override = $GLOBALS['stonewright_test_wp_remote_get'] ?? null;
		if ( is_callable( $override ) ) {
			return $override( $url, $args );
		}
		if ( is_array( $override ) || $override instanceof \WP_Error ) {
			return $override;
		}

		return [
			'response' => [ 'code' => 200 ],
			'body'     => wp_json_encode(
				[
					'nodes' => [
						'1:2' => [
							'document' => [
								'id'       => '1:2',
								'name'     => 'Contract Frame',
								'type'     => 'FRAME',
								'children' => [
									[
										'id'         => '1:3',
										'name'       => 'Heading',
										'type'       => 'TEXT',
										'characters' => 'Hello',
									],
								],
							],
						],
					],
				]
			),
		];
	}
}

if ( ! function_exists( 'plugin_basename' ) ) {
	function plugin_basename( string $file ): string {
		$file = str_replace( '\\', '/', $file );
		if ( defined( 'STONEWRIGHT_DIR' ) ) {
			$base = rtrim( str_replace( '\\', '/', (string) STONEWRIGHT_DIR ), '/' );
			if ( str_starts_with( $file, $base . '/' ) ) {
				return 'stonewright/' . ltrim( substr( $file, strlen( $base ) ), '/' );
			}
		}
		return basename( dirname( $file ) ) . '/' . basename( $file );
	}
}

if ( ! function_exists( 'wp_nonce_url' ) ) {
	function wp_nonce_url( string $actionurl, int|string $action = -1, string $name = '_wpnonce' ): string {
		$nonce = wp_create_nonce( (string) $action );
		$sep   = str_contains( $actionurl, '?' ) ? '&' : '?';
		return $actionurl . $sep . rawurlencode( $name ) . '=' . rawurlencode( $nonce );
	}
}

if ( ! function_exists( 'nocache_headers' ) ) {
	function nocache_headers(): void {
		$GLOBALS['stonewright_test_nocache_headers'] = true;
	}
}

if ( ! function_exists( 'wp_delete_file' ) ) {
	function wp_delete_file( string $file ): void {
		if ( is_file( $file ) ) {
			@unlink( $file );
		}
	}
}

if ( ! function_exists( 'is_admin_bar_showing' ) ) {
	function is_admin_bar_showing(): bool {
		return (bool) ( $GLOBALS['stonewright_test_admin_bar_showing'] ?? true );
	}
}

if ( ! function_exists( 'get_site_url' ) ) {
	function get_site_url( ?int $blog_id = null, string $path = '', ?string $scheme = null ): string {
		$base = $GLOBALS['stonewright_test_site_url'] ?? 'https://example.test';
		return rtrim( $base, '/' ) . '/' . ltrim( $path, '/' );
	}
}

if ( ! class_exists( 'WP_Admin_Bar' ) ) {
	class WP_Admin_Bar {
		/** @var array<string, array<string, mixed>> */
		public array $nodes = [];

		/**
		 * @param array<string, mixed> $node
		 */
		public function add_node( array $node ): void {
			$id = (string) ( $node['id'] ?? '' );
			if ( '' !== $id ) {
				$this->nodes[ $id ] = $node;
			}
		}
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( array|\WP_Error $response ): int {
		return is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( array|\WP_Error $response ): string {
		return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
	}
}

if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	function wp_remote_retrieve_header( array|\WP_Error $response, string $header ): string|array {
		if ( ! is_array( $response ) ) {
			return '';
		}
		$headers = $response['headers'] ?? [];
		if ( is_array( $headers ) ) {
			return $headers[ strtolower( $header ) ] ?? '';
		}
		return '';
	}
}

if ( ! function_exists( 'wp_tempnam' ) ) {
	function wp_tempnam( string $filename = '' ): string {
		$tmp = sys_get_temp_dir() . '/stonewright-test-tmp-' . md5( $filename . uniqid() );
		return $tmp;
	}
}

if ( ! function_exists( 'gethostbyname' ) ) {
	// gethostbyname is a PHP built-in; don't redeclare, but we stub it in test
	// using $GLOBALS['stonewright_test_gethostbyname'] override via test-helper closures.
}

if ( ! function_exists( 'wp_safe_remote_request' ) ) {
	function wp_safe_remote_request( string $url, array $args = [] ): array|\WP_Error {
		$asset_overrides = $GLOBALS['stonewright_test_asset_responses'] ?? [];
		if ( array_key_exists( $url, $asset_overrides ) ) {
			$response = $asset_overrides[ $url ];
			return is_callable( $response ) ? $response( $url, $args ) : $response;
		}

		return [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'text/css' ],
			'body'     => '',
		];
	}
}

// Allow tests to override wp_safe_remote_get (distinct from wp_safe_remote_post).
if ( ! function_exists( 'wp_safe_remote_get' ) ) {
	function wp_safe_remote_get( string $url, array $args = [] ): array|\WP_Error {
		$path = (string) parse_url( $url, PHP_URL_PATH );

		$overrides = $GLOBALS['stonewright_test_companion_responses'] ?? [];
		if ( array_key_exists( $path, $overrides ) && $overrides[ $path ] !== null ) {
			return $overrides[ $path ];
		}

		// Per-URL override for asset sideloading tests.
		$asset_overrides = $GLOBALS['stonewright_test_asset_responses'] ?? [];
		if ( array_key_exists( $url, $asset_overrides ) ) {
			$response = $asset_overrides[ $url ];
			return is_callable( $response ) ? $response( $url, $args ) : $response;
		}

		// Default: return a successful image response.
		return [
			'response' => [ 'code' => 200 ],
			'headers'  => [ 'content-type' => 'image/png' ],
			'body'     => str_repeat( 'x', 100 ),
		];
	}
}

if ( ! class_exists( 'WP_Site_Health' ) ) {
	class WP_Site_Health {
		public static function get_instance(): self {
			return new self();
		}

		public function get_tests(): array {
			if ( isset( $GLOBALS['stonewright_test_site_health_tests'] ) && is_array( $GLOBALS['stonewright_test_site_health_tests'] ) ) {
				return $GLOBALS['stonewright_test_site_health_tests'];
			}

			return [
				'direct' => [
					'test' => [
						'test' => static fn(): array => [
							'status' => 'good',
							'label'  => 'Test health',
						],
					],
				],
			];
		}

		/** @return array<string, mixed> */
		public function get_test_wordpress_version(): array {
			return [ 'label' => 'Your site is running the current WordPress version.', 'status' => 'good', 'badge' => [ 'label' => 'Performance', 'color' => 'blue' ], 'description' => '<p>Current.</p>' ];
		}

		/** @return array<string, mixed> */
		public function get_test_https_status(): array {
			return [ 'label' => 'Your website is using an active HTTPS connection.', 'status' => 'good', 'badge' => [ 'label' => 'Security', 'color' => 'blue' ], 'description' => '<p>The site is served over HTTPS.</p>' ];
		}

		/** @return array<string, mixed> */
		public function get_test_authorization_header(): array {
			return [ 'label' => 'The Authorization header is working as expected.', 'status' => 'good', 'badge' => [ 'label' => 'Security', 'color' => 'blue' ], 'description' => '' ];
		}

		/** @return array<string, mixed> */
		public function get_test_background_updates(): array {
			return [ 'label' => 'Background updates are working.', 'status' => 'good', 'badge' => [ 'label' => 'Security', 'color' => 'blue' ], 'description' => '' ];
		}

		/** @return array<string, mixed> */
		public function get_test_dotorg_communication(): array {
			return [ 'label' => 'Can communicate with WordPress.org.', 'status' => 'good', 'badge' => [ 'label' => 'Security', 'color' => 'blue' ], 'description' => '' ];
		}

		/** @return array<string, mixed> */
		public function get_test_loopback_requests(): array {
			return [ 'label' => 'Your site can perform loopback requests.', 'status' => 'good', 'badge' => [ 'label' => 'Performance', 'color' => 'blue' ], 'description' => '' ];
		}

		/** @return array<string, mixed> */
		public function get_test_page_cache(): array {
			return [ 'label' => 'Page cache is detected.', 'status' => 'recommended', 'badge' => [ 'label' => 'Performance', 'color' => 'orange' ], 'description' => '' ];
		}
	}
}

if ( ! class_exists( 'WP_Block_Type_Registry' ) ) {
	class WP_Block_Type_Registry {
		/**
		 * Opt-in failure injection. $GLOBALS['stonewright_test_block_registry_throwables'] is a list
		 * consumed one entry per get_instance() / get_registered() call: null answers normally, a
		 * Throwable is thrown.
		 */
		private static function inject_failure(): void {
			$queue = $GLOBALS['stonewright_test_block_registry_throwables'] ?? null;
			if ( ! is_array( $queue ) || [] === $queue ) {
				return;
			}
			$next = array_shift( $queue );
			$GLOBALS['stonewright_test_block_registry_throwables'] = $queue;
			if ( $next instanceof \Throwable ) {
				throw $next;
			}
		}

		public static function get_instance(): self {
			self::inject_failure();
			return new self();
		}

		public function get_all_registered(): array {
			if ( isset( $GLOBALS['stonewright_test_registered_blocks'] ) && is_array( $GLOBALS['stonewright_test_registered_blocks'] ) ) {
				return $GLOBALS['stonewright_test_registered_blocks'];
			}

			return [
				'core/paragraph' => (object) [
					'title'       => 'Paragraph',
					'category'    => 'text',
					'description' => '',
					'icon'        => 'editor-paragraph',
					'supports'    => [],
				],
				'core/query' => (object) [
					'title'       => 'Query Loop',
					'category'    => 'theme',
					'description' => '',
					'icon'        => 'loop',
					'supports'    => [],
				],
				'core/post-template' => (object) [
					'title'       => 'Post Template',
					'category'    => 'theme',
					'description' => '',
					'icon'        => 'layout',
					'supports'    => [],
				],
				'generateblocks/container' => (object) [
					'title'       => 'Container',
					'category'    => 'generateblocks',
					'description' => '',
					'attributes'  => [
						'uniqueId' => [
							'type'    => 'string',
							'default' => '',
						],
					],
				],
			];
		}

		public function get_registered( string $name ): ?object {
			self::inject_failure();
			return $this->get_all_registered()[ $name ] ?? null;
		}

		public function is_registered( string $name ): bool {
			return isset( $this->get_all_registered()[ $name ] );
		}
	}
}

if ( ! class_exists( 'WP_Block_Patterns_Registry' ) ) {
	class WP_Block_Patterns_Registry {
		public static function get_instance(): self {
			return new self();
		}

		public function get_all_registered(): array {
			return [];
		}
	}
}

if ( ! function_exists( 'load_plugin_textdomain' ) ) {
	function load_plugin_textdomain( string $domain, string|false $deprecated = false, string|false $plugin_rel_path = false ): bool {
		return false;
	}
}

if ( ! function_exists( 'register_activation_hook' ) ) {
	/** Plugin activation and deactivation hooks are recorded in `stonewright_test_lifecycle_hooks`. */
	function register_activation_hook( string $file, callable $callback ): void {
		$GLOBALS['stonewright_test_lifecycle_hooks']['activate'][] = [ $file, $callback ];
	}
}

if ( ! function_exists( 'register_deactivation_hook' ) ) {
	function register_deactivation_hook( string $file, callable $callback ): void {
		$GLOBALS['stonewright_test_lifecycle_hooks']['deactivate'][] = [ $file, $callback ];
	}
}

if ( ! function_exists( 'add_action' ) ) {
	/**
	 * WordPress add_action stub — records hooks so tests can inspect them.
	 * In WP core, add_action is an alias for add_filter.
	 */
	function add_action( string $hook_name, callable|array|string $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		$GLOBALS['stonewright_test_actions'][ $hook_name ][] = [
			'callback' => $callback,
			'priority' => $priority,
			'args'     => $accepted_args,
		];
		return true;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( string $hook_name, mixed ...$args ): void {
		$callbacks = $GLOBALS['stonewright_test_actions'][ $hook_name ] ?? [];
		usort( $callbacks, static fn( array $a, array $b ): int => (int) $a['priority'] <=> (int) $b['priority'] );
		foreach ( $callbacks as $registered ) {
			$accepted = max( 0, (int) ( $registered['args'] ?? 1 ) );
			call_user_func_array( $registered['callback'], array_slice( $args, 0, $accepted ) );
		}
	}
}

if ( ! function_exists( 'remove_action' ) ) {
	function remove_action( string $hook_name, callable|array|string $callback, int $priority = 10 ): bool {
		$kept = [];
		foreach ( (array) ( $GLOBALS['stonewright_test_actions'][ $hook_name ] ?? [] ) as $registered ) {
			if ( $registered['callback'] === $callback && (int) $registered['priority'] === $priority ) {
				continue;
			}
			$kept[] = $registered;
		}
		if ( [] === $kept ) {
			unset( $GLOBALS['stonewright_test_actions'][ $hook_name ] );
		} else {
			$GLOBALS['stonewright_test_actions'][ $hook_name ] = $kept;
		}
		return true;
	}
}

if ( ! function_exists( 'remove_all_actions' ) ) {
	function remove_all_actions( string $hook_name ): bool {
		unset( $GLOBALS['stonewright_test_actions'][ $hook_name ] );
		return true;
	}
}

$GLOBALS['stonewright_test_actions'] ??= [];

if ( ! function_exists( 'add_menu_page' ) ) {
	function add_menu_page(
		string $page_title,
		string $menu_title,
		string $capability,
		string $menu_slug,
		callable|string $callback = '',
		string $icon_url = '',
		?int $position = null
	): string {
		$GLOBALS['stonewright_test_menu_pages'][ $menu_slug ] = [
			'page_title' => $page_title,
			'menu_title' => $menu_title,
			'capability' => $capability,
			'callback'   => $callback,
		];
		return 'toplevel_page_' . $menu_slug;
	}
}

$GLOBALS['stonewright_test_menu_pages']    ??= [];
$GLOBALS['stonewright_test_submenu_pages'] ??= [];

if ( ! function_exists( 'add_submenu_page' ) ) {
	function add_submenu_page(
		string $parent_slug,
		string $page_title,
		string $menu_title,
		string $capability,
		string $menu_slug,
		callable|string $callback = '',
		int $position = 0
	): string|false {
		$GLOBALS['stonewright_test_submenu_pages'][ $menu_slug ] = [
			'parent'     => $parent_slug,
			'page_title' => $page_title,
			'menu_title' => $menu_title,
			'capability' => $capability,
			'callback'   => $callback,
		];
		return 'stonewright_page_' . $menu_slug;
	}
}

// The admin screen the request is on: a test sets $GLOBALS['stonewright_test_screen_id']; none means "no screen yet".
if ( ! function_exists( 'get_current_screen' ) ) {
	function get_current_screen(): ?object {
		$id = $GLOBALS['stonewright_test_screen_id'] ?? null;
		return is_string( $id ) ? (object) [ 'id' => $id ] : null;
	}
}

// As WordPress builds it for a page under a top-level menu: the prefix is $admin_page_hooks[ parent ], which WordPress
// derives from the menu title it was given. A test sets $GLOBALS['admin_page_hooks']; the parent is never empty here.
if ( ! function_exists( 'get_plugin_page_hookname' ) ) {
	function get_plugin_page_hookname( string $plugin_page, string $parent_page ): string {
		$prefix = $GLOBALS['admin_page_hooks'][ $parent_page ] ?? 'admin';
		return $prefix . '_page_' . preg_replace( '!\.php!', '', $plugin_page );
	}
}

// The header fields WordPress reads from a plugin file: the first 8 KB, one "Label: value" per line.
if ( ! function_exists( 'get_file_data' ) ) {
	function get_file_data( string $file, array $default_headers, string $context = '' ): array {
		$head = (string) file_get_contents( $file, false, null, 0, 8192 );
		$out  = [];
		foreach ( $default_headers as $field => $label ) {
			$out[ $field ] = 1 === preg_match( '/^[ \t\/*#@]*' . preg_quote( $label, '/' ) . ':(.*)$/mi', $head, $match ) ? trim( $match[1] ) : '';
		}
		return $out;
	}
}

if ( ! function_exists( 'register_rest_route' ) ) {
	function register_rest_route( string $namespace, string $route, array $args = [], bool $override = false ): bool {
		$GLOBALS['stonewright_test_rest_routes'][] = [
			'namespace' => $namespace,
			'route'     => $route,
			'args'      => $args,
		];
		return true;
	}
}

$GLOBALS['stonewright_test_rest_routes'] ??= [];

// Ability categories: slug => arguments. Registering a slug twice is refused and noted in
// stonewright_test_doing_it_wrong, as WordPress does.
$GLOBALS['stonewright_test_ability_categories'] ??= [];
$GLOBALS['stonewright_test_doing_it_wrong']     ??= [];

if ( ! function_exists( '_doing_it_wrong' ) ) {
	function _doing_it_wrong( string $function_name, string $message, string $version ): void {
		$GLOBALS['stonewright_test_doing_it_wrong'][] = $function_name . ': ' . $message . ' (' . $version . ')';
	}
}

if ( ! function_exists( 'wp_has_ability_category' ) ) {
	function wp_has_ability_category( string $slug ): bool {
		return isset( $GLOBALS['stonewright_test_ability_categories'][ $slug ] );
	}
}

if ( ! function_exists( 'wp_register_ability_category' ) ) {
	/** @param array<string, mixed> $args */
	function wp_register_ability_category( string $slug, array $args ): ?object {
		if ( wp_has_ability_category( $slug ) ) {
			$GLOBALS['stonewright_test_doing_it_wrong'][] = sprintf( 'Ability category "%s" is already registered.', $slug );
			return null;
		}
		$GLOBALS['stonewright_test_ability_categories'][ $slug ] = $args;
		return (object) $args;
	}
}

if ( ! function_exists( 'rest_ensure_response' ) ) {
	function rest_ensure_response( mixed $data ): \WP_REST_Response|\WP_Error {
		if ( $data instanceof \WP_Error ) {
			return $data;
		}
		if ( $data instanceof \WP_REST_Response ) {
			return $data;
		}
		return new \WP_REST_Response( $data );
	}
}

if ( ! function_exists( 'rest_validate_value_from_schema' ) ) {
	function rest_validate_value_from_schema( mixed $value, mixed $args, string $param = '' ): bool|\WP_Error {
		if ( $args instanceof \stdClass ) {
			throw new \Error( 'Cannot use object of type stdClass as array' );
		}

		// A test that needs real refusals installs a validator: callable( $value, $schema, $param ): bool|WP_Error.
		if ( isset( $GLOBALS['stonewright_test_rest_validator'] ) && is_callable( $GLOBALS['stonewright_test_rest_validator'] ) ) {
			return $GLOBALS['stonewright_test_rest_validator']( $value, $args, $param );
		}

		if ( ! is_array( $args ) || [] === $args ) {
			return true;
		}

		$type = $args['type'] ?? null;
		if ( 'array' === $type && is_array( $value ) && array_key_exists( 'items', $args ) ) {
			foreach ( $value as $item ) {
				$valid = rest_validate_value_from_schema( $item, $args['items'], $param . '[]' );
				if ( $valid instanceof \WP_Error ) {
					return $valid;
				}
			}
		}

		if ( 'object' === $type && ( is_array( $value ) || is_object( $value ) ) && isset( $args['properties'] ) && is_array( $args['properties'] ) ) {
			foreach ( (array) $value as $property => $item ) {
				if ( ! array_key_exists( (string) $property, $args['properties'] ) ) {
					continue;
				}
				$valid = rest_validate_value_from_schema( $item, $args['properties'][ (string) $property ], $param . '[' . (string) $property . ']' );
				if ( $valid instanceof \WP_Error ) {
					return $valid;
				}
			}
		}

		return true;
	}
}

if ( ! function_exists( 'wp_die' ) ) {
	function wp_die( string $message = '', string $title = '', array|int $args = [] ): never {
		// The HTTP status the call asks for. WordPress answers 500 when no response is given.
		$GLOBALS['stonewright_test_last_wp_die_response'] = is_int( $args ) ? $args : (int) ( $args['response'] ?? 500 );
		throw new \RuntimeException( "wp_die: {$message}" );
	}
}

if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( string $action = '', string $name = '_wpnonce', bool $referer = true, bool $echo = true ): string {
		$html = '<input type="hidden" name="' . esc_attr( $name ) . '" value="test-nonce-' . esc_attr( $action ) . '" />';
		if ( $echo ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		return $html;
	}
}

if ( ! function_exists( 'wp_verify_nonce' ) ) {
	function wp_verify_nonce( string $nonce, string|int $action = -1 ): int|false {
		$GLOBALS['stonewright_test_last_nonce_action'] = $action;
		// In tests, treat any non-empty nonce as valid for happy-path tests.
		// Tests that need to test nonce failure should override this.
		if ( isset( $GLOBALS['stonewright_test_nonce_invalid'] ) && $GLOBALS['stonewright_test_nonce_invalid'] ) {
			return false;
		}
		return '' !== $nonce ? 1 : false;
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( string $action = '' ): string {
		return 'test-nonce-' . md5( $action );
	}
}

if ( ! function_exists( 'check_admin_referer' ) ) {
	function check_admin_referer( string $action = '', string $query_arg = '' ): int|false {
		return 1;
	}
}

if ( ! function_exists( 'wp_doing_ajax' ) ) {
	function wp_doing_ajax(): bool {
		return ! empty( $GLOBALS['stonewright_test_doing_ajax'] );
	}
}

if ( ! function_exists( 'is_network_admin' ) ) {
	function is_network_admin(): bool {
		return ! empty( $GLOBALS['stonewright_test_network_admin'] );
	}
}

if ( ! function_exists( 'wp_safe_redirect' ) ) {
	function wp_safe_redirect( string $location, int $status = 302, string $x_redirect_by = 'WordPress' ): bool {
		$GLOBALS['stonewright_test_last_redirect'] = $location;
		return true;
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( mixed $value ): mixed {
		if ( is_string( $value ) ) {
			return stripslashes( $value );
		}
		if ( is_array( $value ) ) {
			return array_map( 'wp_unslash', $value );
		}
		return $value;
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( string $format, ?int $timestamp = null ): string|false {
		$ts = $timestamp ?? time();
		return gmdate( $format, $ts );
	}
}

$GLOBALS['stonewright_test_scheduled_hooks'] ??= [];

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( string $hook, array $args = [] ): int|false {
		unset( $args );
		return $GLOBALS['stonewright_test_scheduled_hooks'][ $hook ] ?? false;
	}
}

if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	/**
	 * @param array<int, mixed> $args
	 */
	function wp_schedule_single_event( int $timestamp, string $hook, array $args = [], bool $wp_error = false ): bool|\WP_Error {
		unset( $args, $wp_error );
		$GLOBALS['stonewright_test_scheduled_hooks'][ $hook ] = $timestamp;
		return true;
	}
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( int $timestamp, string $recurrence, string $hook, array $args = [], bool $wp_error = false ): bool|\WP_Error {
		unset( $recurrence, $args, $wp_error );
		$GLOBALS['stonewright_test_scheduled_hooks'][ $hook ] = $timestamp;
		return true;
	}
}

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( string $hook, array $args = [], bool $wp_error = false ): int|false|\WP_Error {
		unset( $args, $wp_error );
		$found = isset( $GLOBALS['stonewright_test_scheduled_hooks'][ $hook ] );
		unset( $GLOBALS['stonewright_test_scheduled_hooks'][ $hook ] );
		return $found ? 1 : 0;
	}
}

if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( float|int $number, int $decimals = 0 ): string {
		return number_format( $number, $decimals );
	}
}

if ( ! function_exists( 'size_format' ) ) {
	function size_format( int $bytes, int $decimals = 0 ): string {
		if ( $bytes >= 1048576 ) {
			return round( $bytes / 1048576, $decimals ) . ' MB';
		}
		if ( $bytes >= 1024 ) {
			return round( $bytes / 1024, $decimals ) . ' KB';
		}
		return $bytes . ' B';
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( mixed $key, mixed $value = '', string $url = '' ): string {
		if ( is_array( $key ) ) {
			// Real WP: add_query_arg( array $args, string $url = '' )
			// When called as add_query_arg( $arr, $url_string ), $url_string
			// ends up in $value (2nd param). Detect and handle this.
			$base = ( '' !== $url ) ? $url : ( is_string( $value ) ? $value : '' );
			return $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . http_build_query( $key );
		}
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . urlencode( (string) $key ) . '=' . urlencode( (string) $value );
	}
}

if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( int $length = 12, bool $special_chars = true, bool $extra_special_chars = false ): string {
		return bin2hex( random_bytes( (int) ceil( $length / 2 ) ) );
	}
}

if ( ! function_exists( 'settings_fields' ) ) {
	function settings_fields( string $option_group ): void {
	}
}

$GLOBALS['stonewright_test_settings_errors'] ??= [];

if ( ! function_exists( 'add_settings_error' ) ) {
	function add_settings_error( string $setting, string $code, string $message, string $type = 'error' ): void {
		$GLOBALS['stonewright_test_settings_errors'][] = [
			'setting' => $setting,
			'code'    => $code,
			'message' => $message,
			'type'    => $type,
		];
	}
}

if ( ! function_exists( 'get_settings_errors' ) ) {
	/** @return list<array{setting: string, code: string, message: string, type: string}> */
	function get_settings_errors( string $setting = '', bool $sanitize = false ): array {
		unset( $sanitize );
		$errors = $GLOBALS['stonewright_test_settings_errors'] ?? [];
		if ( '' === $setting ) {
			return array_values( $errors );
		}

		return array_values( array_filter( $errors, static fn ( array $error ): bool => $setting === $error['setting'] ) );
	}
}

if ( ! function_exists( 'do_settings_sections' ) ) {
	function do_settings_sections( string $page ): void {
	}
}

if ( ! function_exists( 'register_setting' ) ) {
	function register_setting( string $option_group, string $option_name, array $args = [] ): void {
		$GLOBALS['stonewright_test_registered_settings'][] = [
			'group'  => $option_group,
			'option' => $option_name,
			'args'   => $args,
		];
	}
}

$GLOBALS['stonewright_test_registered_settings'] ??= [];

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( string $text, string $domain = 'default' ): string {
		stonewright_test_record_translation( 'esc_html__', $text );
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr__' ) ) {
	function esc_attr__( string $text, string $domain = 'default' ): string {
		stonewright_test_record_translation( 'esc_attr__', $text );
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_html_x' ) ) {
	function esc_html_x( string $text, string $context, string $domain = 'default' ): string {
		stonewright_test_record_translation( 'esc_html_x', $text );
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr_x' ) ) {
	function esc_attr_x( string $text, string $context, string $domain = 'default' ): string {
		stonewright_test_record_translation( 'esc_attr_x', $text );
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr_e' ) ) {
	function esc_attr_e( string $text, string $domain = 'default' ): void {
		stonewright_test_record_translation( 'esc_attr_e', $text );
		echo htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}

if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( string $text, string $domain = 'default' ): void {
		stonewright_test_record_translation( 'esc_html_e', $text );
		echo htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}

if ( ! class_exists( 'WP_REST_Server' ) ) {
	class WP_REST_Server {
		public const READABLE   = 'GET';
		public const CREATABLE  = 'POST';
		public const EDITABLE   = 'POST, PUT, PATCH';
		public const DELETABLE  = 'DELETE';
		public const ALLMETHODS = 'GET, POST, PUT, PATCH, DELETE';
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	if ( ! class_exists( 'wpdb' ) ) {
		class wpdb {}
	}

	class WP_REST_Request {
		private string $method = 'GET';

		private string $route = '';

		/** @var array<string, mixed> */
		private array $params = [];

		/** @var array<string, mixed> */
		private array $json_params = [];

		/** @var array<string, mixed> */
		private array $body_params = [];

		/** @var array<string, string> */
		private array $headers = [];

		/** @param array<string, mixed> $params */
		public function __construct( string $method = 'GET', string $route = '', array $params = [] ) {
			$this->method = $method;
			$this->route  = $route;
			$this->params = $params;
		}

		public function get_method(): string {
			return $this->method;
		}

		public function get_route(): string {
			return $this->route;
		}

		public function get_param( string $key ): mixed {
			return $this->params[ $key ] ?? null;
		}

		/** @return array<string, mixed> */
		public function get_params(): array {
			return $this->params;
		}

		/** @param array<string, mixed> $params */
		public function set_params( array $params ): void {
			$this->params = $params;
		}

		public function set_param( string $key, mixed $value ): void {
			$this->params[ $key ] = $value;
		}

		/** @return array<string, mixed> */
		public function get_json_params(): array {
			return $this->json_params;
		}

		/** @param array<string, mixed> $params */
		public function set_json_params( array $params ): void {
			$this->json_params = $params;
		}

		/** @return array<string, mixed> */
		public function get_body_params(): array {
			return $this->body_params;
		}

		/** @param array<string, mixed> $params */
		public function set_body_params( array $params ): void {
			$this->body_params = $params;
			$this->params      = array_merge( $this->params, $params );
		}

		public function get_header( string $key ): ?string {
			return $this->headers[ strtolower( $key ) ] ?? null;
		}

		public function set_header( string $key, string $value ): void {
			$this->headers[ strtolower( $key ) ] = $value;
		}

		/** @return array<string, list<string>> */
		public function get_headers(): array {
			$headers = [];
			foreach ( $this->headers as $name => $value ) {
				$headers[ $name ] = [ $value ];
			}
			return $headers;
		}

		/** @return array<string, mixed> */
		public function get_query_params(): array {
			return $this->params;
		}

		public function get_body(): string {
			return '';
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		/** @var array<string, string> */
		private array $headers = [];

		/** @param mixed $data */
		public function __construct( private mixed $data = null, private int $status = 200 ) {}

		public function get_data(): mixed {
			return $this->data;
		}

		public function set_data( mixed $data ): void {
			$this->data = $data;
		}

		public function get_status(): int {
			return $this->status;
		}

		public function header( string $key, string $value, bool $replace = true ): void {
			unset( $replace );
			$this->headers[ $key ] = $value;
		}

		/** @return array<string, string> */
		public function get_headers(): array {
			return $this->headers;
		}
	}
}

if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( string $handle, string $src = '', array $deps = [], mixed $ver = false, string $media = 'all' ): void {
		$GLOBALS['stonewright_test_enqueued_styles'][]                   = $handle;
		$GLOBALS['stonewright_test_enqueue_details']['style'][ $handle ] = [ 'src' => $src, 'deps' => $deps ];
	}
}

if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( string $handle, string $src = '', array $deps = [], mixed $ver = false, bool $in_footer = false ): void {
		$GLOBALS['stonewright_test_enqueued_scripts'][]                   = $handle;
		$GLOBALS['stonewright_test_enqueue_details']['script'][ $handle ] = [ 'src' => $src, 'deps' => $deps, 'in_footer' => $in_footer ];
	}
}

$GLOBALS['stonewright_test_enqueued_styles']  ??= [];
$GLOBALS['stonewright_test_enqueued_scripts'] ??= [];

if ( ! function_exists( 'get_rest_url' ) ) {
	function get_rest_url( ?int $blog_id = null, string $path = '/' ): string {
		return 'https://example.test/wp-json/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'esc_js' ) ) {
	function esc_js( string $text ): string {
		return addslashes( $text );
	}
}

if ( ! function_exists( 'checked' ) ) {
	function checked( mixed $checked, mixed $current = true, bool $echo = true ): string {
		$result = $checked == $current ? ' checked="checked"' : ''; // phpcs:ignore WordPress.PHP.StrictComparisons.LooseComparison
		if ( $echo ) {
			echo $result; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		return $result;
	}
}

if ( ! function_exists( 'selected' ) ) {
	function selected( mixed $selected, mixed $current = true, bool $echo = true ): string {
		$result = $selected == $current ? ' selected="selected"' : ''; // phpcs:ignore WordPress.PHP.StrictComparisons.LooseComparison
		if ( $echo ) {
			echo $result; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		return $result;
	}
}

if ( ! function_exists( 'submit_button' ) ) {
	function submit_button( string $text = '', string $type = 'primary', string $name = '', bool $wrap = true, mixed $other_attributes = null ): void {
		echo '<input type="submit" value="' . esc_attr( $text ) . '" />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}

// ---------------------------------------------------------------------------
// Nav menu stubs — backed by $GLOBALS['stonewright_test_nav_menus'] (a map of
// term_id => stdClass{ term_id, name, slug, items: array }) and the theme-mod
// store $GLOBALS['stonewright_test_theme_mods'] (map of mod_key => mixed).
//
// The shape mirrors what real WordPress returns: wp_get_nav_menus yields
// term-like objects, wp_update_nav_menu_item returns the new item's post_id,
// is_nav_menu checks the term_id exists, etc. The registered-locations side
// is backed by $GLOBALS['stonewright_test_registered_nav_menus'] (slug =>
// label) which tests can override before calling the assign-location ability.
// ---------------------------------------------------------------------------
$GLOBALS['stonewright_test_nav_menus']             ??= [];
$GLOBALS['stonewright_test_theme_mods']            ??= [];
$GLOBALS['stonewright_test_registered_nav_menus']  ??= [];
$GLOBALS['stonewright_test_next_nav_menu_id']      ??= 9001;
$GLOBALS['stonewright_test_next_nav_menu_item_id'] ??= 9101;

if ( ! function_exists( 'wp_create_nav_menu' ) ) {
	function wp_create_nav_menu( string $menu_name ): int|\WP_Error {
		// Honour explicit overrides so tests can force the WP_Error path
		// without crafting a duplicate menu first.
		if ( isset( $GLOBALS['stonewright_test_wp_create_nav_menu_return'] ) ) {
			$ret = $GLOBALS['stonewright_test_wp_create_nav_menu_return'];
			$GLOBALS['stonewright_test_wp_create_nav_menu_return'] = null;
			return $ret;
		}
		$trimmed = trim( $menu_name );
		if ( '' === $trimmed ) {
			return new \WP_Error( 'menu_name_empty', 'Empty menu name.' );
		}
		// Reject duplicate names — mirrors real wp_create_nav_menu behaviour.
		foreach ( (array) $GLOBALS['stonewright_test_nav_menus'] as $existing ) {
			if ( isset( $existing->name ) && (string) $existing->name === $trimmed ) {
				return new \WP_Error( 'menu_exists', 'Menu already exists.' );
			}
		}
		$id   = (int) $GLOBALS['stonewright_test_next_nav_menu_id']++;
		$slug = preg_replace( '/[^a-z0-9_\-]/', '-', strtolower( $trimmed ) ) ?? 'menu';
		$GLOBALS['stonewright_test_nav_menus'][ $id ] = (object) [
			'term_id' => $id,
			'name'    => $trimmed,
			'slug'    => $slug,
			'items'   => [],
		];
		return $id;
	}
}

if ( ! function_exists( 'wp_update_nav_menu_item' ) ) {
	/**
	 * @param array<string, mixed> $menu_item_data
	 */
	function wp_update_nav_menu_item( int $menu_id, int $menu_item_db_id = 0, array $menu_item_data = [], bool $wp_error = false ): int|\WP_Error {
		if ( isset( $GLOBALS['stonewright_test_wp_update_nav_menu_item_return'] ) ) {
			$ret = $GLOBALS['stonewright_test_wp_update_nav_menu_item_return'];
			$GLOBALS['stonewright_test_wp_update_nav_menu_item_return'] = null;
			return $ret;
		}
		if ( ! isset( $GLOBALS['stonewright_test_nav_menus'][ $menu_id ] ) ) {
			return new \WP_Error( 'invalid_menu_id', 'Invalid menu id.' );
		}
		$item_id = 0 === $menu_item_db_id
			? (int) $GLOBALS['stonewright_test_next_nav_menu_item_id']++
			: $menu_item_db_id;

		$GLOBALS['stonewright_test_nav_menus'][ $menu_id ]->items[ $item_id ] = [
			'item_id' => $item_id,
			'data'    => $menu_item_data,
		];
		return $item_id;
	}
}

if ( ! function_exists( 'wp_get_nav_menus' ) ) {
	/**
	 * @param array<string, mixed> $args
	 * @return array<int, object>
	 */
	function wp_get_nav_menus( array $args = [] ): array {
		return array_values( (array) ( $GLOBALS['stonewright_test_nav_menus'] ?? [] ) );
	}
}

if ( ! function_exists( 'wp_delete_nav_menu' ) ) {
	function wp_delete_nav_menu( int|string $menu ): bool|\WP_Error {
		if ( isset( $GLOBALS['stonewright_test_wp_delete_nav_menu_return'] ) ) {
			$ret = $GLOBALS['stonewright_test_wp_delete_nav_menu_return'];
			$GLOBALS['stonewright_test_wp_delete_nav_menu_return'] = null;
			return $ret;
		}
		$id = (int) $menu;
		if ( ! isset( $GLOBALS['stonewright_test_nav_menus'][ $id ] ) ) {
			return false;
		}
		unset( $GLOBALS['stonewright_test_nav_menus'][ $id ] );
		// Cascade: drop the menu from any theme-location assignment so tests
		// can observe the cleanup that real WP performs.
		$mods = $GLOBALS['stonewright_test_theme_mods']['nav_menu_locations'] ?? [];
		if ( is_array( $mods ) ) {
			foreach ( $mods as $loc => $menu_id ) {
				if ( (int) $menu_id === $id ) {
					unset( $mods[ $loc ] );
				}
			}
			$GLOBALS['stonewright_test_theme_mods']['nav_menu_locations'] = $mods;
		}
		return true;
	}
}

if ( ! function_exists( 'is_nav_menu' ) ) {
	function is_nav_menu( int|string|object $menu ): bool {
		if ( is_object( $menu ) ) {
			$menu = $menu->term_id ?? 0;
		}
		return isset( $GLOBALS['stonewright_test_nav_menus'][ (int) $menu ] );
	}
}

if ( ! function_exists( 'wp_get_nav_menu_object' ) ) {
	function wp_get_nav_menu_object( int|string|object $menu ): object|false {
		if ( is_object( $menu ) ) {
			return $menu;
		}
		$id = (int) $menu;
		return $GLOBALS['stonewright_test_nav_menus'][ $id ] ?? false;
	}
}

if ( ! function_exists( 'get_nav_menu_locations' ) ) {
	/** @return array<string, int> */
	function get_nav_menu_locations(): array {
		$locations = $GLOBALS['stonewright_test_theme_mods']['nav_menu_locations'] ?? [];
		return is_array( $locations ) ? $locations : [];
	}
}

if ( ! function_exists( 'get_registered_nav_menus' ) ) {
	/** @return array<string, string> */
	function get_registered_nav_menus(): array {
		return (array) ( $GLOBALS['stonewright_test_registered_nav_menus'] ?? [] );
	}
}

if ( ! function_exists( 'set_theme_mod' ) ) {
	function set_theme_mod( string $name, mixed $value ): void {
		$GLOBALS['stonewright_test_theme_mods'][ $name ] = $value;
	}
}

if ( ! function_exists( 'get_theme_mod' ) ) {
	function get_theme_mod( string $name, mixed $default = false ): mixed {
		if ( array_key_exists( $name, (array) ( $GLOBALS['stonewright_test_theme_mods'] ?? [] ) ) ) {
			return $GLOBALS['stonewright_test_theme_mods'][ $name ];
		}
		return $default;
	}
}

if ( ! function_exists( 'get_theme_mods' ) ) {
	/** @return array<string, mixed> */
	function get_theme_mods(): array {
		return (array) ( $GLOBALS['stonewright_test_theme_mods'] ?? [] );
	}
}

if ( ! function_exists( 'remove_theme_mod' ) ) {
	function remove_theme_mod( string $name ): void {
		unset( $GLOBALS['stonewright_test_theme_mods'][ $name ] );
	}
}

if ( ! class_exists( 'WP_Theme_JSON_Resolver' ) ) {
	class WP_Theme_JSON_Resolver {
		public static function get_merged_data(): object {
			return self::theme_json_data();
		}

		public static function get_theme_data(): object {
			return self::theme_json_data();
		}

		public static function get_user_data(): object {
			return self::theme_json_data();
		}

		public static function get_user_global_styles_post_id(): int {
			$GLOBALS['stonewright_test_posts'][2] ??= (object) [
				'ID'           => 2,
				'post_type'    => 'wp_global_styles',
				'post_status'  => 'publish',
				'post_title'   => 'Global Styles',
				'post_content' => '{"version":3}',
				'post_excerpt' => '',
				'post_parent'  => 0,
				'post_name'    => 'global-styles',
				'meta'         => [],
			];
			return 2;
		}

		private static function theme_json_data(): object {
			return new class() {
				public function get_raw_data(): array {
					return [ 'version' => 3 ];
				}
			};
		}
	}
}

// ---------------------------------------------------------------------------
// REST parity wave-3 stubs (comments, users, widgets, themes, plugins, etc.)
// ---------------------------------------------------------------------------

if ( ! function_exists( 'get_comment' ) ) {
	function get_comment( $comment = null, $output = 'OBJECT', $filter = 'raw' ) {
		$id = is_object( $comment ) ? (int) ( $comment->comment_ID ?? 0 ) : (int) $comment;
		$row = $GLOBALS['stonewright_test_comments'][ $id ] ?? null;
		if ( null === $row ) {
			return null;
		}
		return (object) $row;
	}
}

if ( ! function_exists( 'get_comments' ) ) {
	function get_comments( $args = [] ) {
		$rows = array_values( $GLOBALS['stonewright_test_comments'] ?? [] );
		$out  = [];
		foreach ( $rows as $row ) {
			if ( isset( $args['post_id'] ) && (int) $args['post_id'] !== (int) ( $row['comment_post_ID'] ?? 0 ) ) {
				continue;
			}
			if ( isset( $args['status'] ) && 'all' !== $args['status'] && '' !== $args['status'] ) {
				$wanted = [ 'approve' => '1', 'hold' => '0' ][ (string) $args['status'] ] ?? (string) $args['status'];
				if ( (string) ( $row['comment_approved'] ?? '' ) !== $wanted ) {
					continue;
				}
			}
			$out[] = (object) $row;
		}
		// A count query ignores paging and returns the number of matching rows, like core.
		if ( ! empty( $args['count'] ) ) {
			return count( $out );
		}
		if ( isset( $args['number'] ) && (int) $args['number'] > 0 ) {
			$page = max( 1, (int) ( $args['paged'] ?? 1 ) );
			$out  = array_slice( $out, ( $page - 1 ) * (int) $args['number'], (int) $args['number'] );
		}
		return $out;
	}
}

if ( ! function_exists( 'wp_insert_comment' ) ) {
	function wp_insert_comment( $data ) {
		$id = (int) ( $GLOBALS['stonewright_test_next_comment_id'] ?? 5001 );
		$GLOBALS['stonewright_test_next_comment_id'] = $id + 1;
		$row = array_merge(
			[
				'comment_ID'       => $id,
				'comment_post_ID'  => 0,
				'comment_content'  => '',
				'comment_approved' => '1',
				'comment_author'   => 'tester',
				'comment_date'     => '2026-01-01 00:00:00',
			],
			(array) $data,
			[ 'comment_ID' => $id ]
		);
		$GLOBALS['stonewright_test_comments'][ $id ] = $row;
		return $id;
	}
}

if ( ! function_exists( 'wp_update_comment' ) ) {
	function wp_update_comment( $data ) {
		$id = (int) ( $data['comment_ID'] ?? 0 );
		if ( ! isset( $GLOBALS['stonewright_test_comments'][ $id ] ) ) {
			return false;
		}
		if ( ! empty( $GLOBALS['stonewright_test_comment_update_fails'] ) ) {
			return false;
		}
		$GLOBALS['stonewright_test_comments'][ $id ] = array_merge( $GLOBALS['stonewright_test_comments'][ $id ], wp_unslash( (array) $data ) );
		return 1;
	}
}

if ( ! function_exists( 'wp_set_comment_status' ) ) {
	function wp_set_comment_status( $comment_id, $comment_status ) {
		$id = (int) $comment_id;
		if ( ! isset( $GLOBALS['stonewright_test_comments'][ $id ] ) ) {
			return false;
		}
		$GLOBALS['stonewright_test_comments'][ $id ]['comment_approved'] = (string) $comment_status;
		return ! empty( $GLOBALS['stonewright_test_comment_status_fails'] ) ? false : true;
	}
}

if ( ! function_exists( 'wp_delete_comment' ) ) {
	function wp_delete_comment( $comment_id, $force_delete = false ) {
		$id = (int) $comment_id;
		if ( ! isset( $GLOBALS['stonewright_test_comments'][ $id ] ) ) {
			return false;
		}
		// Without force a live comment goes to the trash, like core with the trash enabled.
		$current = (string) ( $GLOBALS['stonewright_test_comments'][ $id ]['comment_approved'] ?? '' );
		if ( ! $force_delete && ! in_array( $current, [ 'trash', 'spam' ], true ) ) {
			$GLOBALS['stonewright_test_comments'][ $id ]['comment_approved'] = 'trash';
			return true;
		}
		unset( $GLOBALS['stonewright_test_comments'][ $id ] );
		return true;
	}
}

if ( ! class_exists( 'WP_User_Query', false ) ) {
	/**
	 * Minimal in-memory WP_User_Query over $GLOBALS['stonewright_test_users']: search, role, exclude, number,
	 * offset, fields and the unpaged total.
	 */
	class WP_User_Query {
		/** @var array<int, mixed> */
		private array $results = [];
		private int $total     = 0;

		/** @param array<string, mixed> $args */
		public function __construct( array $args = [] ) {
			$rows = [];
			foreach ( (array) ( $GLOBALS['stonewright_test_users'] ?? [] ) as $u ) {
				$row = is_array( $u ) ? $u : (array) $u;
				if ( isset( $args['role'] ) && '' !== (string) $args['role'] && ! in_array( (string) $args['role'], (array) ( $row['roles'] ?? [] ), true ) ) {
					continue;
				}
				if ( isset( $args['exclude'] ) && in_array( (int) ( $row['ID'] ?? 0 ), array_map( 'intval', (array) $args['exclude'] ), true ) ) {
					continue;
				}
				if ( isset( $args['search'] ) && '' !== (string) $args['search'] ) {
					$needle = trim( (string) $args['search'], '*' );
					if ( ! str_contains( strtolower( (string) ( $row['user_login'] ?? '' ) . ' ' . (string) ( $row['user_email'] ?? '' ) . ' ' . (string) ( $row['display_name'] ?? '' ) ), strtolower( $needle ) ) ) {
						continue;
					}
				}
				$rows[] = $row;
			}
			$this->total = count( $rows );
			$offset      = max( 0, (int) ( $args['offset'] ?? 0 ) );
			$number      = isset( $args['number'] ) ? (int) $args['number'] : -1;
			$rows        = $number > 0 ? array_slice( $rows, $offset, $number ) : array_slice( $rows, $offset );
			foreach ( $rows as $row ) {
				if ( 'ID' === ( $args['fields'] ?? '' ) ) {
					$this->results[] = (int) ( $row['ID'] ?? 0 );
					continue;
				}
				$this->results[] = (object) [
					'ID'           => (int) ( $row['ID'] ?? 0 ),
					'user_login'   => (string) ( $row['user_login'] ?? '' ),
					'user_email'   => (string) ( $row['user_email'] ?? '' ),
					'display_name' => (string) ( $row['display_name'] ?? '' ),
					'roles'        => (array) ( $row['roles'] ?? [] ),
				];
			}
		}

		/** @return array<int, mixed> */
		public function get_results(): array {
			return $this->results;
		}

		public function get_total(): int {
			return $this->total;
		}
	}
}

if ( ! function_exists( 'get_users' ) ) {
	function get_users( $args = [] ) {
		return ( new WP_User_Query( (array) $args ) )->get_results();
	}
}

if ( ! function_exists( 'is_super_admin' ) ) {
	/**
	 * Super admins are the ids in $GLOBALS['stonewright_test_super_admins']. $GLOBALS['stonewright_test_is_super_admin'] = true
	 * makes the current user a super admin.
	 */
	function is_super_admin( $user_id = false ): bool {
		if ( ( false === $user_id || null === $user_id ) && ! empty( $GLOBALS['stonewright_test_is_super_admin'] ) ) {
			return true;
		}
		$id = ( false === $user_id || null === $user_id ) ? (int) ( $GLOBALS['stonewright_test_current_user_id'] ?? 0 ) : (int) $user_id;
		return in_array( $id, array_map( 'intval', (array) ( $GLOBALS['stonewright_test_super_admins'] ?? [] ) ), true );
	}
}

if ( ! function_exists( 'stonewright_test_default_roles' ) ) {
	/**
	 * The five core roles with their relevant capabilities, as wp_roles()->roles lists them.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	function stonewright_test_default_roles(): array {
		return [
			'administrator' => [ 'name' => 'Administrator', 'capabilities' => [ 'manage_options' => true, 'promote_users' => true, 'edit_users' => true, 'create_users' => true, 'delete_users' => true, 'edit_plugins' => true, 'install_plugins' => true, 'edit_posts' => true, 'read' => true ] ],
			'editor'        => [ 'name' => 'Editor', 'capabilities' => [ 'edit_posts' => true, 'publish_posts' => true, 'read' => true ] ],
			'author'        => [ 'name' => 'Author', 'capabilities' => [ 'edit_posts' => true, 'publish_posts' => true, 'read' => true ] ],
			'contributor'   => [ 'name' => 'Contributor', 'capabilities' => [ 'edit_posts' => true, 'read' => true ] ],
			'subscriber'    => [ 'name' => 'Subscriber', 'capabilities' => [ 'read' => true ] ],
		];
	}
}

if ( ! function_exists( 'get_editable_roles' ) ) {
	/**
	 * The roles the current user may assign. Tests narrow it with $GLOBALS['stonewright_test_editable_roles']
	 * (a role => details map); the default is the five core roles.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	function get_editable_roles(): array {
		if ( isset( $GLOBALS['stonewright_test_editable_roles'] ) ) {
			return (array) $GLOBALS['stonewright_test_editable_roles'];
		}
		return stonewright_test_default_roles();
	}
}

if ( ! function_exists( 'wp_roles' ) ) {
	/**
	 * Every role of the site. Tests replace the list with $GLOBALS['stonewright_test_roles'].
	 */
	function wp_roles(): object {
		return (object) [ 'roles' => $GLOBALS['stonewright_test_roles'] ?? stonewright_test_default_roles() ];
	}
}

if ( ! function_exists( 'wp_insert_user' ) ) {
	function wp_insert_user( $userdata ) {
		$id = (int) ( $GLOBALS['stonewright_test_next_user_id'] ?? 20 );
		$GLOBALS['stonewright_test_next_user_id'] = $id + 1;
		$row = [
			'ID'           => $id,
			'user_login'   => (string) ( $userdata['user_login'] ?? '' ),
			'user_email'   => (string) ( $userdata['user_email'] ?? '' ),
			'display_name' => (string) ( $userdata['display_name'] ?? $userdata['user_login'] ?? '' ),
			'roles'        => [ (string) ( $userdata['role'] ?? 'subscriber' ) ],
		];
		foreach ( [ 'user_pass', 'user_nicename', 'user_url', 'user_registered' ] as $kept ) {
			if ( isset( $userdata[ $kept ] ) ) {
				$row[ $kept ] = (string) $userdata[ $kept ];
			}
		}
		$GLOBALS['stonewright_test_users'][ $id ] = $row;
		return $id;
	}
}

if ( ! function_exists( 'wp_update_user' ) ) {
	function wp_update_user( $userdata ) {
	$id = (int) ( $userdata['ID'] ?? 0 );
	$users = $GLOBALS['stonewright_test_users'] ?? [];
	if ( ! isset( $users[ $id ] ) ) {
		// Create minimal row so contract tests can update synthetic users.
		$users[ $id ] = [ 'ID' => $id, 'user_login' => 'user-' . $id, 'user_email' => 'u@example.com', 'display_name' => 'User', 'roles' => [ 'subscriber' ] ];
	}
		$row = is_array( $users[ $id ] ) ? $users[ $id ] : (array) $users[ $id ];
		$update = (array) $userdata;
		if ( isset( $update['role'] ) ) {
			// Like WordPress, a role in the data replaces the roles of the user.
			$update['roles'] = '' === $update['role'] ? [] : [ (string) $update['role'] ];
		}
		$GLOBALS['stonewright_test_users'][ $id ] = array_merge( $row, $update, [ 'ID' => $id ] );
		return $id;
	}
}

if ( ! function_exists( 'wp_delete_user' ) ) {
	function wp_delete_user( $id, $reassign = null ) {
		$id = (int) $id;
		if ( ! isset( $GLOBALS['stonewright_test_users'][ $id ] ) ) {
			return false;
		}
		unset( $GLOBALS['stonewright_test_users'][ $id ] );
		$GLOBALS['stonewright_test_missing_user_ids'][] = $id;
		return true;
	}
}

if ( ! function_exists( 'wp_get_sidebars_widgets' ) ) {
	function wp_get_sidebars_widgets() {
		return $GLOBALS['stonewright_test_sidebars'] ?? [ 'sidebar-1' => [ 'text-1' ] ];
	}
}

if ( ! function_exists( 'wp_set_sidebars_widgets' ) ) {
	function wp_set_sidebars_widgets( $sidebars_widgets ) {
		$GLOBALS['stonewright_test_sidebars'] = $sidebars_widgets;
	}
}

if ( ! function_exists( 'switch_theme' ) ) {
	function switch_theme( $stylesheet ) {
		if ( ! empty( $GLOBALS['stonewright_test_switch_theme_noop'] ) ) {
			return;
		}
		$GLOBALS['stonewright_test_stylesheet'] = (string) $stylesheet;
	}
}

if ( ! function_exists( 'wp_get_themes' ) ) {
	function wp_get_themes( $args = [] ) {
		$themes = $GLOBALS['stonewright_test_themes'] ?? [
			'twentytwentyfour' => (object) [ 'exists' => true ],
		];
		// Normalize to objects with get() method.
		$out = [];
		foreach ( $themes as $slug => $theme ) {
			$out[ $slug ] = new class( $slug ) {
				private string $slug;
				public function __construct( string $slug ) { $this->slug = $slug; }
				public function get( string $key ): string {
					return match ( $key ) {
						'Name' => $this->slug,
						'Version' => '1.0.0',
						default => '',
					};
				}
				public function exists(): bool { return true; }
			};
		}
		return $out;
	}
}

if ( ! function_exists( 'wp_get_theme' ) ) {
	function wp_get_theme( $stylesheet = null ) {
		$slug = (string) ( $stylesheet ?? get_stylesheet() );
		return new class( $slug ) {
			private string $slug;
			public function __construct( string $slug ) { $this->slug = $slug; }
			public function exists(): bool { return true; }
			public function get( string $key ): string { return $this->slug; }
		};
	}
}

if ( ! function_exists( 'wp_get_custom_css' ) ) {
	function wp_get_custom_css( $stylesheet = '' ) {
		return (string) ( $GLOBALS['stonewright_test_custom_css'] ?? '' );
	}
}

if ( ! function_exists( 'wp_get_custom_css_post' ) ) {
	function wp_get_custom_css_post( $stylesheet = '' ) {
		return (object) [ 'ID' => 9001, 'post_content' => wp_get_custom_css() ];
	}
}

if ( ! function_exists( 'wp_update_custom_css_post' ) ) {
	function wp_update_custom_css_post( $css, $args = [] ) {
		$GLOBALS['stonewright_test_custom_css'] = (string) $css;
		return (object) [ 'ID' => 9001, 'post_content' => $css ];
	}
}

if ( ! function_exists( 'activate_plugin' ) ) {
	function activate_plugin( $plugin, $redirect = '', $network_wide = false, $silent = false ) {
		$GLOBALS['stonewright_test_active_plugins'][ (string) $plugin ] = true;
		return null;
	}
}

if ( ! function_exists( 'deactivate_plugins' ) ) {
	function deactivate_plugins( $plugins, $silent = false, $network_wide = null ) {
		foreach ( (array) $plugins as $plugin ) {
			unset( $GLOBALS['stonewright_test_active_plugins'][ (string) $plugin ] );
		}
	}
}

if ( ! function_exists( 'delete_plugins' ) ) {
	function delete_plugins( $plugins ) {
		$GLOBALS['stonewright_test_deleted_plugins'][] = $plugins;
		return array_key_exists( 'stonewright_test_delete_plugins_result', $GLOBALS ) ? $GLOBALS['stonewright_test_delete_plugins_result'] : true;
	}
}

if ( ! function_exists( 'wp_get_post_revisions' ) ) {
	function wp_get_post_revisions( $post_id, $args = null ) {
		$rows = $GLOBALS['stonewright_test_revisions'][ (int) $post_id ] ?? [];
		$out  = [];
		foreach ( $rows as $row ) {
			$out[ (int) $row['ID'] ] = (object) $row;
		}
		return $out;
	}
}

if ( ! function_exists( 'wp_restore_post_revision' ) ) {
	function wp_restore_post_revision( $revision_id, $fields = null ) {
		return (int) $revision_id;
	}
}

if ( ! function_exists( 'wp_oembed_get' ) ) {
	function wp_oembed_get( $url, $args = '' ) {
		return '<iframe src="' . esc_url( (string) $url ) . '"></iframe>';
	}
}

if ( ! class_exists( 'WP_Query', false ) ) {
	class WP_Query {
		/** @var array<int, int|\WP_Post> */
		public array $posts = [];
		public int $found_posts = 0;
		public function __construct( $args = [] ) {
			$GLOBALS['stonewright_test_last_wp_query_args'] = $args;
			$this->posts       = array_values( $GLOBALS['stonewright_test_search_posts'] ?? [] );
			$this->found_posts = (int) ( $GLOBALS['stonewright_test_search_found_posts'] ?? count( $this->posts ) );
		}
	}
}

// --- Wave 4: ACF / CPT registration stubs ---
if ( ! function_exists( 'acf_get_field_groups' ) ) {
	function acf_get_field_groups( $filter = false ) {
		if ( empty( $GLOBALS['stonewright_test_acf_active'] ) ) {
			// When inactive tests call abilities that check function_exists first;
			// keep functions defined but return empty unless flag is set.
		}
		return $GLOBALS['stonewright_test_acf_groups'] ?? [];
	}
}
if ( ! function_exists( 'acf_get_field_group' ) ) {
	function acf_get_field_group( $key ) {
		foreach ( (array) ( $GLOBALS['stonewright_test_acf_groups'] ?? [] ) as $g ) {
			if ( is_array( $g ) && (string) ( $g['key'] ?? '' ) === (string) $key ) {
				return $g;
			}
		}
		return false;
	}
}
if ( ! function_exists( 'acf_get_local_field_group' ) ) {
	// A group registered in code ('local' => 'php') or loaded from a JSON file ('local' => 'json').
	function acf_get_local_field_group( $key = '' ) {
		return $GLOBALS['stonewright_test_acf_local_groups'][ (string) $key ] ?? null;
	}
}
if ( ! function_exists( 'acf_get_fields' ) ) {
	function acf_get_fields( $parent ) {
		return $GLOBALS['stonewright_test_acf_field_defs'][ (string) $parent ] ?? [];
	}
}
if ( ! function_exists( 'get_fields' ) ) {
	function get_fields( $post_id = false, $format_value = true ) {
		if ( empty( $GLOBALS['stonewright_test_acf_active'] ) ) {
			// Ability checks function_exists — always defined in tests; abilities
			// should still work when flag true.
		}
		if ( empty( $GLOBALS['stonewright_test_acf_active'] ) ) {
			return false;
		}
		return $GLOBALS['stonewright_test_acf_fields'] ?? [];
	}
}
if ( ! function_exists( 'stonewright_test_acf_lookup_value' ) ) {
	function stonewright_test_acf_lookup_value( string $selector ) {
		$fields = $GLOBALS['stonewright_test_acf_fields'] ?? [];
		if ( array_key_exists( $selector, $fields ) ) {
			return $fields[ $selector ];
		}
		if ( function_exists( 'acf_get_field' ) ) {
			$field = acf_get_field( $selector );
			if ( is_array( $field ) ) {
				$name = (string) ( $field['name'] ?? '' );
				$key  = (string) ( $field['key'] ?? '' );
				if ( '' !== $name && array_key_exists( $name, $fields ) ) {
					return $fields[ $name ];
				}
				if ( '' !== $key && array_key_exists( $key, $fields ) ) {
					return $fields[ $key ];
				}
			}
		}
		return null;
	}
}
if ( ! function_exists( 'acf_get_field' ) ) {
	function acf_get_field( $selector = false, $db_only = false ) {
		$selector = (string) $selector;
		$map      = $GLOBALS['stonewright_test_acf_field_map'] ?? null;
		if ( is_callable( $map ) ) {
			return $map( $selector );
		}
		if ( is_array( $map ) && array_key_exists( $selector, $map ) ) {
			return $map[ $selector ];
		}
		foreach ( (array) ( $GLOBALS['stonewright_test_acf_field_defs'] ?? [] ) as $fields ) {
			foreach ( (array) $fields as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}
				if ( (string) ( $field['key'] ?? '' ) === $selector || (string) ( $field['name'] ?? '' ) === $selector ) {
					return $field;
				}
			}
		}
		$stored = $GLOBALS['stonewright_test_acf_fields'] ?? [];
		$types  = $GLOBALS['stonewright_test_acf_field_types'] ?? [];
		if ( array_key_exists( $selector, $stored ) ) {
			$name = str_starts_with( $selector, 'field_' ) ? substr( $selector, 6 ) : $selector;
			$key  = str_starts_with( $selector, 'field_' ) ? $selector : 'field_' . $selector;
			return [
				'key'  => $key,
				'name' => $name,
				'type' => (string) ( $types[ $selector ] ?? $types[ $name ] ?? 'text' ),
			];
		}
		if ( str_starts_with( $selector, 'field_' ) ) {
			$name = substr( $selector, 6 );
			if ( array_key_exists( $name, $stored ) ) {
				return [
					'key'  => $selector,
					'name' => $name,
					'type' => (string) ( $types[ $selector ] ?? $types[ $name ] ?? 'text' ),
				];
			}
		}
		return false;
	}
}
if ( ! function_exists( 'get_field' ) ) {
	function get_field( $selector, $post_id = false, $format_value = true ) {
		if ( isset( $GLOBALS['stonewright_test_acf_get_field_callback'] ) && is_callable( $GLOBALS['stonewright_test_acf_get_field_callback'] ) ) {
			return ( $GLOBALS['stonewright_test_acf_get_field_callback'] )( $selector, $post_id, $format_value );
		}
		$selector = (string) $selector;
		$raw      = stonewright_test_acf_lookup_value( $selector );
		if ( $format_value ) {
			$formatted = $GLOBALS['stonewright_test_acf_formatted_fields'] ?? [];
			if ( array_key_exists( $selector, $formatted ) ) {
				return $formatted[ $selector ];
			}
			if ( function_exists( 'acf_get_field' ) ) {
				$field = acf_get_field( $selector );
				if ( is_array( $field ) ) {
					$name = (string) ( $field['name'] ?? '' );
					$key  = (string) ( $field['key'] ?? '' );
					if ( '' !== $name && array_key_exists( $name, $formatted ) ) {
						return $formatted[ $name ];
					}
					if ( '' !== $key && array_key_exists( $key, $formatted ) ) {
						return $formatted[ $key ];
					}
				}
			}
		}
		return $raw;
	}
}
if ( ! function_exists( 'update_field' ) ) {
	function update_field( $selector, $value, $post_id = false ) {
		$GLOBALS['stonewright_test_acf_update_field_calls'] = (int) ( $GLOBALS['stonewright_test_acf_update_field_calls'] ?? 0 ) + 1;
		$GLOBALS['stonewright_test_acf_update_field_args']  = $GLOBALS['stonewright_test_acf_update_field_args'] ?? [];
		$GLOBALS['stonewright_test_acf_update_field_args'][] = [
			'selector' => $selector,
			'value'    => $value,
			'post_id'  => $post_id,
		];
		if ( empty( $GLOBALS['stonewright_test_acf_active'] ) ) {
			return false;
		}
		if ( empty( $GLOBALS['stonewright_test_acf_update_field_skip_write'] ) ) {
			$selector = (string) $selector;
			$GLOBALS['stonewright_test_acf_fields'][ $selector ] = $value;
			if ( function_exists( 'acf_get_field' ) ) {
				$field = acf_get_field( $selector );
				if ( is_array( $field ) ) {
					$name = (string) ( $field['name'] ?? '' );
					$key  = (string) ( $field['key'] ?? '' );
					if ( '' !== $name ) {
						$GLOBALS['stonewright_test_acf_fields'][ $name ] = $value;
					}
					if ( '' !== $key ) {
						$GLOBALS['stonewright_test_acf_fields'][ $key ] = $value;
					}
					$post_id = (int) $post_id;
					if ( $post_id > 0 ) {
						$GLOBALS['stonewright_test_acf_references'][ $post_id ] = $GLOBALS['stonewright_test_acf_references'][ $post_id ] ?? [];
						if ( '' !== $name && '' !== $key ) {
							$GLOBALS['stonewright_test_acf_references'][ $post_id ][ $name ] = $key;
						}
						if ( '' !== $key ) {
							$GLOBALS['stonewright_test_acf_references'][ $post_id ][ $key ] = $key;
						}
					}
				}
			}
		}
		if ( array_key_exists( 'stonewright_test_acf_update_field_return', $GLOBALS ) ) {
			return $GLOBALS['stonewright_test_acf_update_field_return'];
		}
		return true;
	}
}
if ( ! function_exists( 'acf_get_reference' ) ) {
	function acf_get_reference( $selector, $post_id = 0 ) {
		$selector = (string) $selector;
		$post_id  = (int) $post_id;
		$row      = $GLOBALS['stonewright_test_acf_references'][ $post_id ] ?? [];
		if ( is_array( $row ) && array_key_exists( $selector, $row ) ) {
			return $row[ $selector ];
		}
		if ( function_exists( 'acf_get_field' ) ) {
			$field = acf_get_field( $selector );
			if ( is_array( $field ) ) {
				$key = (string) ( $field['key'] ?? '' );
				if ( str_starts_with( $key, 'field_' ) ) {
					return $key;
				}
			}
		}
		return false;
	}
}
if ( ! function_exists( 'acf_flush_value_cache' ) ) {
	function acf_flush_value_cache( $post_id = 0, $field_name = '' ) {
		$GLOBALS['stonewright_test_acf_flush_calls']   = $GLOBALS['stonewright_test_acf_flush_calls'] ?? [];
		$GLOBALS['stonewright_test_acf_flush_calls'][] = [
			'post_id'    => $post_id,
			'field_name' => $field_name,
		];
	}
}
if ( ! function_exists( 'acf_import_field_group' ) ) {
	function acf_import_field_group( $group ) {
		if ( isset( $GLOBALS['stonewright_test_acf_import_callback'] ) && is_callable( $GLOBALS['stonewright_test_acf_import_callback'] ) ) {
			return ( $GLOBALS['stonewright_test_acf_import_callback'] )( $group );
		}
		$GLOBALS['stonewright_test_acf_groups'][] = $group;
		return $group;
	}
}
if ( ! function_exists( 'acf_update_field_group' ) ) {
	function acf_update_field_group( $group ) {
		return acf_import_field_group( $group );
	}
}
if ( ! function_exists( 'register_post_type' ) ) {
	function register_post_type( $post_type, $args = [] ) {
		if ( isset( $GLOBALS['stonewright_test_register_post_type_return'] ) ) {
			return $GLOBALS['stonewright_test_register_post_type_return'];
		}
		$GLOBALS['stonewright_test_registered_post_types'][ (string) $post_type ] = $args;
		return (object) [ 'name' => (string) $post_type ];
	}
}
if ( ! function_exists( 'get_post_types' ) ) {
	function get_post_types( $args = [], $output = 'names', $operator = 'and' ) {
		$types = $GLOBALS['stonewright_test_post_types'] ?? [
			'post' => (object) [ 'name' => 'post', 'label' => 'Posts', 'public' => true ],
			'page' => (object) [ 'name' => 'page', 'label' => 'Pages', 'public' => true ],
		];
		if ( 'names' === $output ) {
			return array_keys( $types );
		}
		return $types;
	}
}
if ( ! function_exists( 'register_taxonomy' ) ) {
	function register_taxonomy( $taxonomy, $object_type, $args = [] ) {
		if ( isset( $GLOBALS['stonewright_test_register_taxonomy_return'] ) ) {
			return $GLOBALS['stonewright_test_register_taxonomy_return'];
		}
		$GLOBALS['stonewright_test_registered_taxonomies'][ (string) $taxonomy ] = [
			'object_type' => $object_type,
			'args'        => $args,
		];
		return true;
	}
}

// --- Content, media and comment fix stubs ---
if ( ! function_exists( 'wp_new_comment' ) ) {
	/**
	 * Core's comment pipeline: the pre_comment_content filter (kses for a user without unfiltered_html), then the insert.
	 * A test installs its own pre_comment_content filter to stand in for kses.
	 *
	 * @param array<string, mixed> $commentdata Slashed data, as core expects.
	 * @return int|\WP_Error|false
	 */
	function wp_new_comment( array $commentdata, bool $wp_error = false ) {
		$GLOBALS['stonewright_test_wp_new_comment_calls'][] = $commentdata;
		if ( isset( $GLOBALS['stonewright_test_wp_new_comment_return'] ) ) {
			return $GLOBALS['stonewright_test_wp_new_comment_return'];
		}
		$commentdata['comment_content'] = apply_filters( 'pre_comment_content', $commentdata['comment_content'] ?? '' );
		$commentdata['comment_approved'] = ! empty( $GLOBALS['stonewright_test_user_caps']['moderate_comments'] ) ? '1' : '0';
		return wp_insert_comment( wp_unslash( $commentdata ) );
	}
}

if ( ! function_exists( 'comments_open' ) ) {
	function comments_open( $post = null ): bool {
		$id   = is_object( $post ) ? (int) $post->ID : (int) $post;
		$post = $GLOBALS['stonewright_test_posts'][ $id ] ?? null;
		return null !== $post && 'closed' !== (string) ( $post->comment_status ?? 'open' );
	}
}

if ( ! function_exists( 'wp_timezone' ) ) {
	function wp_timezone(): \DateTimeZone {
		return new \DateTimeZone( $GLOBALS['stonewright_test_timezone'] ?? 'UTC' );
	}
}

if ( ! function_exists( 'taxonomy_exists' ) ) {
	function taxonomy_exists( string $taxonomy ): bool {
		return isset( $GLOBALS['stonewright_test_taxonomies'][ $taxonomy ] );
	}
}

if ( ! function_exists( 'get_page_by_path' ) ) {
	/**
	 * Like core: the lookup for a post type also matches an attachment with the same slug.
	 */
	function get_page_by_path( string $page_path, string $output = 'OBJECT', string|array $post_type = 'page' ): ?object {
		$types = array_merge( (array) $post_type, [ 'attachment' ] );
		foreach ( (array) ( $GLOBALS['stonewright_test_posts'] ?? [] ) as $post ) {
			if ( is_object( $post ) && $page_path === (string) ( $post->post_name ?? '' ) && in_array( (string) ( $post->post_type ?? '' ), $types, true ) ) {
				return $post;
			}
		}
		return null;
	}
}

if ( ! function_exists( 'get_term_by' ) ) {
	/**
	 * Looks a term up by slug or id among the terms a test stored in $GLOBALS['stonewright_test_terms'].
	 *
	 * @return object|false
	 */
	function get_term_by( string $field, string|int $value, string $taxonomy = '', string $output = 'OBJECT', string $filter = 'raw' ) {
		foreach ( (array) ( $GLOBALS['stonewright_test_terms'][ $taxonomy ] ?? [] ) as $slug => $term ) {
			if ( 'slug' === $field && (string) $slug === (string) $value ) {
				return $term;
			}
			if ( 'id' === $field && is_object( $term ) && (int) ( $term->term_id ?? 0 ) === (int) $value ) {
				return $term;
			}
		}
		return false;
	}
}

if ( ! function_exists( 'is_object_in_taxonomy' ) ) {
	/**
	 * A taxonomy that exists applies to every post type unless a test lists the post types it applies to
	 * in $GLOBALS['stonewright_test_taxonomy_objects'][ $taxonomy ].
	 */
	function is_object_in_taxonomy( string $object_type, string $taxonomy ): bool {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return false;
		}
		$objects = $GLOBALS['stonewright_test_taxonomy_objects'][ $taxonomy ] ?? null;
		return null === $objects || in_array( $object_type, (array) $objects, true );
	}
}

if ( ! class_exists( 'WP_Term' ) ) {
	class WP_Term {
		public $term_id = 0;
		public $name = '';
		public $slug = '';
		public $taxonomy = '';
		public $description = '';
		public $parent = 0;
		public $count = 0;
		public $term_taxonomy_id = 0;
	}
}