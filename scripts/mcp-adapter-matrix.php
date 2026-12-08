<?php
/**
 * MCP adapter matrix: boots the plugin on a real WordPress (SQLite) beside another plugin's copy of the WordPress
 * MCP Adapter, one request per case, and checks the MCP servers and the PHP error log per request type.
 *
 * It exists because the unit-test bootstrap cannot express the order in which WordPress and the adapter ask the
 * "create the default server?" question (see tests/Unit/Core/McpDefaultServerGuardTest.php). Here the real boot
 * sequence runs, against the adapter releases listed in scripts/mcp-adapter-matrix/tags.json (pinned by commit).
 *
 * What it does:
 *   1. Installs WordPress on SQLite in a scratch directory (as scripts/smoke-plugin-zip-activation.php does).
 *   2. Installs the plugin from --zip (the built release ZIP) or --plugin-dir (a prepared plugin directory) and
 *      activates it.
 *   3. Adds a fixture plugin that stands in for "another plugin that bundles the adapter" (adapter-provider/) and a
 *      must-use probe that arranges each scenario and writes a JSON report (probe/).
 *   4. Makes one request per case: HTTP through PHP's built-in server (REST, signed-in admin page, front end), or
 *      the real wp-cli.phar (command line), and reads the report and the error log.
 *   5. Prints one row per case and exits non-zero when a case does not match what is expected of it.
 *
 * Checked for every case (see expect_default() and check()):
 *   - the default server is absent or complete, as expected for the adapter, the request type and the WordPress version;
 *   - the Stonewright servers hold every tool they list, and every tool they list is a registered ability;
 *   - the error log has no line from the adapter about an ability that does not exist, and none from Stonewright;
 *   - with another plugin's working adapter, a request that is not on a Stonewright page does not read the headers
 *     of the installed plugins;
 *   - an adapter that cannot be used is logged at most once, not on every request.
 *
 * Limits: the fixture wins through a class loader prepended to the autoloader chain, not through the Jetpack
 * Autoloader election that real plugins use, and no real third-party plugin is installed.
 *
 * Usage:
 *   php scripts/mcp-adapter-matrix.php --zip=stonewright-ci.zip [--wp=7.1.2] [--workdir=<new dir>]
 *   php scripts/mcp-adapter-matrix.php --plugin-dir=<prepared plugin dir> --wp=6.8.3
 *
 * Options:
 *   --cache=<dir>       Where downloads are kept between runs (default: a folder in the system temp directory).
 *   --offline           Never download: every archive must already be in the cache or be passed as below.
 *   --wp-zip=, --sqlite-zip=, --wp-cli=   Local copies of the WordPress ZIP, the SQLite drop-in ZIP and wp-cli.phar.
 *   --php-d=<setting>   Passed to every PHP process the run starts as `-d <setting>`; repeat it. For example
 *                       --php-d=extension=pdo_sqlite when the CLI php.ini does not load it.
 *   --adapters=a,b      Only these adapters: own, v0.6.1, v0.7.1, v0.7.2, old (default: all).
 *   --scenarios=a,b     Only these scenarios (default: all).
 *   --port=<port>       Port of the built-in server (default 8931).
 *   --keep              Keep the working directory (its path is printed). A supplied --workdir must not exist.
 *
 * @package Stonewright\WpMcp
 */

declare( strict_types=1 );

const MATRIX_DIR = __DIR__ . '/mcp-adapter-matrix';

$options = getopt(
	'',
	[ 'zip::', 'plugin-dir::', 'wp::', 'workdir::', 'cache::', 'offline', 'wp-zip::', 'sqlite-zip::', 'wp-cli::', 'php-d::', 'adapters::', 'scenarios::', 'port::', 'keep' ]
);
$wp_version = isset( $options['wp'] ) ? (string) $options['wp'] : '7.1.2';
$zip        = isset( $options['zip'] ) ? (string) $options['zip'] : '';
$plugin_dir = isset( $options['plugin-dir'] ) ? (string) $options['plugin-dir'] : '';
$offline    = isset( $options['offline'] );
$port       = (int) ( $options['port'] ?? 8931 );
$php_d      = array_values( array_filter( array_map( 'strval', (array) ( $options['php-d'] ?? [] ) ) ) );
$cache      = isset( $options['cache'] ) ? (string) $options['cache'] : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'stonewright-mcp-matrix-cache';
$workdir    = isset( $options['workdir'] ) ? (string) $options['workdir'] : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'stonewright-mcp-matrix-' . getmypid();

if ( ( '' === $zip ) === ( '' === $plugin_dir ) ) {
	fail( 'Pass exactly one of --zip=<plugin zip> and --plugin-dir=<plugin directory>.' );
}
if ( '' !== $zip && ! is_file( $zip ) ) {
	fail( "Missing {$zip}." );
}
if ( '' !== $plugin_dir && ! is_file( $plugin_dir . '/stonewright.php' ) ) {
	fail( "{$plugin_dir} is not a Stonewright plugin directory." );
}
foreach ( [ 'zip', 'openssl' ] as $extension ) {
	if ( ! extension_loaded( $extension ) ) {
		fail( "PHP extension {$extension} is required." );
	}
}

$tags = json_decode( (string) file_get_contents( MATRIX_DIR . '/tags.json' ), true );
if ( ! is_array( $tags ) ) {
	fail( 'Cannot read scripts/mcp-adapter-matrix/tags.json.' );
}

if ( ! is_dir( $cache ) && ! mkdir( $cache, 0700, true ) ) {
	fail( 'Cannot create the cache directory.' );
}
if ( file_exists( $workdir ) || is_link( $workdir ) ) {
	fail( 'Working directory already exists; supply a new path.' );
}
if ( ! mkdir( $workdir, 0700, true ) ) {
	fail( 'Cannot create the working directory.' );
}
$workdir = (string) realpath( $workdir );
$site    = $workdir . '/site';
$started = microtime( true );

register_shutdown_function(
	static function () use ( $workdir, $options ): void {
		global $server_process;
		if ( is_resource( $server_process ) ) {
			proc_terminate( $server_process );
		}
		if ( isset( $options['keep'] ) ) {
			fwrite( STDOUT, "Working directory kept: {$workdir}\n" );
		} else {
			remove_tree( $workdir );
		}
	}
);

step( "Downloading WordPress {$wp_version}" );
extract_zip( cached( $options['wp-zip'] ?? null, "wordpress-{$wp_version}.zip", "https://wordpress.org/wordpress-{$wp_version}.zip" ), $workdir );
if ( ! rename( $workdir . '/wordpress', $site ) ) {
	fail( 'Cannot move the WordPress files into place.' );
}

step( 'Installing the SQLite database drop-in' );
$plugins = $site . '/wp-content/plugins';
extract_zip( cached( $options['sqlite-zip'] ?? null, 'sqlite-database-integration.zip', 'https://downloads.wordpress.org/plugin/sqlite-database-integration.latest-stable.zip' ), $plugins );
$sqlite = $plugins . '/sqlite-database-integration';
file_put_contents(
	$site . '/wp-content/db.php',
	str_replace( '{SQLITE_IMPLEMENTATION_FOLDER_PATH}', str_replace( '\\', '/', $sqlite ), (string) file_get_contents( $sqlite . '/db.copy' ) )
);
$cli = cached( $options['wp-cli'] ?? null, 'wp-cli.phar', 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar' );

write_wp_config( $site, $port );

step( 'Installing WordPress' );
wp( $cli, $site, [ 'core', 'install', '--url=http://127.0.0.1:' . $port, '--title=Matrix', '--admin_user=admin', '--admin_password=password', '--admin_email=admin@example.test', '--skip-email' ] );

step( 'Installing and activating the plugin' );
if ( '' !== $zip ) {
	wp( $cli, $site, [ 'plugin', 'install', (string) realpath( $zip ) ] );
} else {
	copy_tree( $plugin_dir, $plugins . '/stonewright' );
}
wp( $cli, $site, [ 'plugin', 'activate', 'stonewright' ] );
// A fresh activation leaves the master switch to the operator and the origin unlocked; the matrix needs both set. It
// also arms a redirect to the Overview, which the next command that fires admin_init would take and exit on.
wp( $cli, $site, [ 'eval', 'delete_transient( "stonewright_activation_redirect" ); update_option( "stonewright_enabled", true ); if ( class_exists( "Stonewright\\\\WpMcp\\\\Security\\\\DomainLock" ) ) { Stonewright\\WpMcp\\Security\\DomainLock::lock(); }' ] );

step( 'Installing the fixtures and the upstream adapter copies' );
// Installed under a name that sorts after "stonewright": plugins load in that order, and the copy that registers its
// class loader last answers first, as the copy of a newer bundled release does.
copy_tree( MATRIX_DIR . '/adapter-provider', $plugins . '/zzz-adapter-provider' );
if ( ! is_dir( $site . '/wp-content/mu-plugins' ) ) {
	mkdir( $site . '/wp-content/mu-plugins', 0777, true );
}
copy( MATRIX_DIR . '/probe/matrix-probe.php', $site . '/wp-content/mu-plugins/matrix-probe.php' );
foreach ( (array) $tags['adapters'] as $tag => $entry ) {
	unpack_adapter( (string) $tag, (array) $entry, $tags, $plugins . '/zzz-adapter-provider/copies/' . $tag );
}
wp( $cli, $site, [ 'plugin', 'activate', 'zzz-adapter-provider/adapter-provider.php' ] );
wp( $cli, $site, [ 'plugin', 'is-active', 'zzz-adapter-provider/adapter-provider.php' ] );

step( 'Starting the built-in server' );
$server_process = start_server( $site, $port, $workdir );

$cookie = trim( wp( $cli, $site, [ 'eval', '$e = time() + 7200; $t = WP_Session_Tokens::get_instance( 1 )->create( $e ); echo AUTH_COOKIE . "=" . rawurlencode( wp_generate_auth_cookie( 1, $e, "auth", $t ) ) . "; " . LOGGED_IN_COOKIE . "=" . rawurlencode( wp_generate_auth_cookie( 1, $e, "logged_in", $t ) );' ] )['stdout'] );
if ( '' === $cookie ) {
	fail( 'Cannot create the sign-in cookie of the administrator.' );
}

$only_adapters  = isset( $options['adapters'] ) ? explode( ',', (string) $options['adapters'] ) : null;
$only_scenarios = isset( $options['scenarios'] ) ? explode( ',', (string) $options['scenarios'] ) : null;
$cases          = array_values(
	array_filter(
		cases(),
		static fn ( array $case ): bool => ( null === $only_adapters || in_array( $case['adapter'], $only_adapters, true ) )
			&& ( null === $only_scenarios || in_array( $case['scenario'], $only_scenarios, true ) )
	)
);

step( sprintf( 'Running %d cases on WordPress %s', count( $cases ), $wp_version ) );
$family  = version_compare( $wp_version, '6.9', '<' ) ? 'legacy' : 'core';
$failed  = 0;
$log     = $site . '/wp-content/debug.log';
printf( "%-7s %-17s %-10s %-9s %-14s %-4s %-4s %-5s %-5s %-4s %s\n", 'adapter', 'scenario', 'flags', 'loaded', 'default', 'sw', 'auth', 'ability_lines', 'sw_lines', 'hdr', 'result' );
foreach ( $cases as $number => $case ) {
	$token  = 'c' . ( $number + 1 );
	$config = [
		'foreign'           => match ( $case['adapter'] ) { 'own' => '', default => $case['adapter'] },
		'foreign_publishes' => in_array( 'publisher', $case['flags'], true ),
		// A nested build is a request in which the abilities hook fires before the REST server exists.
		'registry_first'    => in_array( $case['scenario'], [ 'rest_listed', 'cli_listed', 'rest_nested', 'rest_nested_late' ], true ),
		'nested'            => match ( $case['scenario'] ) { 'rest_nested' => 5, 'rest_nested_late' => 15, default => 0 },
		'default_off'       => in_array( 'off', $case['flags'], true ),
		'default_forced'    => in_array( 'forced', $case['flags'], true ),
		// Each case starts without a stored compatibility report, record or logged conflict, unless it repeats the last request.
		'reset_options'     => ! in_array( 'again', $case['flags'], true ),
	];
	file_put_contents( $site . '/wp-content/sw-matrix-config.json', (string) json_encode( $config ) );
	file_put_contents( $log, '' );
	@unlink( $site . '/wp-content/sw-matrix-probe/' . $token . '.json' );

	request( $case['scenario'], $token, $port, $cookie, $cli, $site );

	$probe_file = $site . '/wp-content/sw-matrix-probe/' . $token . '.json';
	$probe      = is_file( $probe_file ) ? json_decode( (string) file_get_contents( $probe_file ), true ) : null;
	$lines      = array_values( array_filter( explode( "\n", (string) file_get_contents( $log ) ), static fn ( string $line ): bool => '' !== trim( $line ) ) );
	$result     = check( $case, is_array( $probe ) ? $probe : null, $lines, $family );

	$servers = is_array( $probe ) ? (array) ( $probe['servers'] ?? [] ) : [];
	$default = is_array( $probe ) ? ( array_key_exists( 'mcp-adapter-default-server', $servers ) ? 'present:' . $servers['mcp-adapter-default-server'] : ( ( $probe['did']['mcp_adapter_init'] ?? 0 ) > 0 ? 'absent' : 'no_init' ) ) : 'NO REPORT';
	printf(
		"%-7s %-17s %-10s %-9s %-14s %-4s %-4s %-5s %-5s %-4s %s\n",
		$case['adapter'],
		$case['scenario'],
		implode( ',', $case['flags'] ),
		is_array( $probe ) ? (string) ( $probe['adapter']['version'] ?? '-' ) : '-',
		$default,
		(string) ( $servers['stonewright'] ?? '-' ),
		(string) ( $servers['stonewright-oauth'] ?? '-' ),
		(string) count( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, "WordPress ability '" ) ) ),
		(string) count( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, '"event":"stonewright.' ) ) ),
		is_array( $probe ) ? ( ! empty( $probe['get_plugins_ran'] ) ? 'read' : '-' ) : '-',
		[] === $result ? 'ok' : 'FAIL: ' . implode( '; ', $result )
	);
	if ( [] !== $result ) {
		++$failed;
		foreach ( array_slice( array_filter( $lines, static fn ( string $line ): bool => ! str_contains( $line, 'Deprecated' ) ), 0, 3 ) as $line ) {
			fwrite( STDOUT, '        log: ' . substr( $line, 0, 220 ) . "\n" );
		}
	}
}

fwrite( STDOUT, sprintf( "\n%d of %d cases failed on WordPress %s (%.0f seconds).\n", $failed, count( $cases ), $wp_version, microtime( true ) - $started ) );
exit( $failed > 0 ? 1 : 0 );

/**
 * The cases of one run. Adapter "own" is the copy Stonewright bundles; the others are the fixture plugin's copy of an
 * upstream release, which loads first as another plugin's copy does; "old" is a copy too old to be used.
 *
 * @return list<array{adapter:string,scenario:string,flags:list<string>}>
 */
function cases(): array {
	$cases = [];
	foreach ( [ 'own', 'v0.6.1', 'v0.7.1', 'v0.7.2' ] as $adapter ) {
		foreach ( [ 'rest', 'rest_listed', 'admin', 'front', 'cli', 'cli_listed' ] as $scenario ) {
			$cases[] = [ 'adapter' => $adapter, 'scenario' => $scenario, 'flags' => [] ];
		}
	}
	// Another plugin builds the REST server from inside the abilities hook.
	foreach ( [ 'own', 'v0.7.1' ] as $adapter ) {
		foreach ( [ 'rest_nested', 'rest_nested_late' ] as $scenario ) {
			$cases[] = [ 'adapter' => $adapter, 'scenario' => $scenario, 'flags' => [] ];
		}
	}
	// The site turns the default server off.
	foreach ( [ 'own', 'v0.7.1' ] as $adapter ) {
		foreach ( [ 'rest', 'cli_listed' ] as $scenario ) {
			$cases[] = [ 'adapter' => $adapter, 'scenario' => $scenario, 'flags' => [ 'off' ] ];
		}
	}
	// Site code forces the default server on.
	foreach ( [ 'own', 'v0.7.1' ] as $adapter ) {
		$cases[] = [ 'adapter' => $adapter, 'scenario' => 'rest_listed', 'flags' => [ 'forced' ] ];
	}
	// Another plugin publishes a tool of its own on the default server.
	foreach ( [ 'rest', 'rest_listed', 'cli' ] as $scenario ) {
		$cases[] = [ 'adapter' => 'v0.7.1', 'scenario' => $scenario, 'flags' => [ 'publisher' ] ];
	}
	foreach ( [ 'rest', 'rest_listed' ] as $scenario ) {
		$cases[] = [ 'adapter' => 'v0.6.1', 'scenario' => $scenario, 'flags' => [ 'publisher' ] ];
	}
	// A page that is not Stonewright's.
	foreach ( [ 'own', 'v0.6.1', 'v0.7.1' ] as $adapter ) {
		$cases[] = [ 'adapter' => $adapter, 'scenario' => 'admin_plain', 'flags' => [] ];
	}
	// An adapter that cannot be used, requested twice: the second request must not log.
	$cases[] = [ 'adapter' => 'old', 'scenario' => 'rest', 'flags' => [] ];
	$cases[] = [ 'adapter' => 'old', 'scenario' => 'rest', 'flags' => [ 'again' ] ];

	return $cases;
}

/**
 * What a case must show about the default server: "no_init" (the adapter does not initialise in this request),
 * "absent", an int (the default server is present with that many tools) or "any" (not asserted).
 *
 * @param array{adapter:string,scenario:string,flags:list<string>} $case
 */
function expect_default( array $case, string $family ): string|int {
	$scenario = $case['scenario'];
	$adapter  = $case['adapter'];
	$flags    = $case['flags'];
	if ( 'front' === $scenario || 'old' === $adapter ) {
		return 'no_init';
	}
	if ( 'admin_plain' === $scenario ) {
		return 'any'; // A page that does not build the REST server may not start the adapter at all.
	}
	if ( in_array( 'off', $flags, true ) ) {
		return 'absent';
	}
	if ( 'legacy' === $family ) {
		// The Abilities API package that WordPress 6.7 and 6.8 use never fires the hook the default server's tools are
		// registered on, so the server is left out. What a forced or nested server holds there is not asserted.
		return in_array( 'forced', $flags, true ) || str_starts_with( $scenario, 'rest_nested' ) ? 'any' : 'absent';
	}
	$seven = str_starts_with( $adapter, 'v0.7' );
	if ( 'rest_nested' === $scenario ) {
		return 0; // Built before the adapter's own turn on the hook: present, quiet, without its own tools.
	}
	if ( 'rest_nested_late' === $scenario || in_array( 'forced', $flags, true ) ) {
		return $seven ? 3 : 0;
	}
	if ( in_array( $scenario, [ 'rest_listed', 'cli_listed', 'admin' ], true ) && ! $seven ) {
		return 'absent'; // Adapter 0.6 cannot register the tools once something listed the abilities first.
	}

	return 3 + ( in_array( 'publisher', $flags, true ) ? 1 : 0 );
}

/**
 * @param array{adapter:string,scenario:string,flags:list<string>} $case
 * @param array<string,mixed>|null                                 $probe
 * @param list<string>                                             $lines The error log lines of the request.
 * @return list<string> What is wrong; empty when the case passes.
 */
function check( array $case, ?array $probe, array $lines, string $family ): array {
	if ( null === $probe || isset( $probe['probe_error'] ) ) {
		return [ 'no report' . ( isset( $probe['probe_error'] ) ? ' (' . $probe['probe_error'] . ')' : '' ) ];
	}
	$problems = [];
	$servers  = (array) ( $probe['servers'] ?? [] );
	$init     = ( $probe['did']['mcp_adapter_init'] ?? 0 ) > 0;
	$expected = expect_default( $case, $family );

	// 1. The default server is absent or complete, as expected here.
	if ( 'any' === $expected ) {
		// Not asserted.
	} elseif ( 'no_init' === $expected ) {
		if ( $init ) {
			$problems[] = 'the adapter initialised';
		}
	} elseif ( ! $init ) {
		$problems[] = 'the adapter did not initialise';
	} elseif ( 'absent' === $expected && array_key_exists( 'mcp-adapter-default-server', $servers ) ) {
		$problems[] = 'default server present with ' . $servers['mcp-adapter-default-server'] . ' tools, expected absent';
	} elseif ( is_int( $expected ) && ( $servers['mcp-adapter-default-server'] ?? null ) !== $expected ) {
		$problems[] = 'default server ' . ( array_key_exists( 'mcp-adapter-default-server', $servers ) ? 'has ' . $servers['mcp-adapter-default-server'] . ' tools' : 'is absent' ) . ", expected {$expected}";
	}

	// 2 and 3. Whenever the adapter initialised, Stonewright's servers hold every tool they list, and each is registered.
	if ( $init && 'old' !== $case['adapter'] ) {
		$listed     = (int) ( $probe['stonewright_listed'] ?? 0 );
		$registered = (int) ( $probe['stonewright_registered'] ?? 0 );
		foreach ( [ 'stonewright', 'stonewright-oauth' ] as $id ) {
			if ( ! array_key_exists( $id, $servers ) ) {
				$problems[] = "server {$id} is missing";
			} elseif ( $registered < 1 || $servers[ $id ] !== $registered ) {
				$problems[] = "server {$id} has {$servers[ $id ]} tools, {$registered} of its {$listed} listed names are registered";
			}
		}
		if ( $registered !== $listed ) {
			$problems[] = "{$listed} tools are listed for Stonewright, {$registered} are registered";
		}
	}

	// 4. The adapter's line about a tool that does not exist.
	$ability_lines = count( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, "WordPress ability '" ) ) );
	if ( $ability_lines > 0 ) {
		$problems[] = "{$ability_lines} error log lines about an ability that does not exist";
	}

	// 5. Stonewright logs nothing per request; an adapter it cannot use is logged once, in the first request.
	$own_lines = count( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, '"event":"stonewright.' ) ) );
	$allowed   = 'old' === $case['adapter'] && ! in_array( 'again', $case['flags'], true ) ? 1 : 0;
	if ( $own_lines > $allowed ) {
		$problems[] = "{$own_lines} log lines from Stonewright, at most {$allowed} expected";
	}

	// 8. With another plugin's working adapter, a request outside Stonewright's own pages reads no plugin headers.
	$foreign_working = ! in_array( $case['adapter'], [ 'own', 'old' ], true );
	if ( $foreign_working && in_array( $case['scenario'], [ 'rest', 'admin_plain' ], true ) && ! empty( $probe['get_plugins_ran'] ) ) {
		$problems[] = 'the headers of the installed plugins were read';
	}

	return $problems;
}

/** Makes the request of a scenario; the probe writes its report during the request. */
function request( string $scenario, string $token, int $port, string $cookie, string $cli, string $site ): void {
	if ( str_starts_with( $scenario, 'cli' ) ) {
		wp( $cli, $site, [ 'eval', 'echo "done";' ], [ 'SW_MATRIX_TOKEN' => $token ] );

		return;
	}
	$path = match ( $scenario ) {
		'front'       => '/?sw_probe=' . $token,
		'admin'       => '/wp-admin/admin.php?page=stonewright-troubleshoot&sw_probe=' . $token,
		'admin_plain' => '/wp-admin/options-general.php?sw_probe=' . $token,
		default       => '/?rest_route=/&sw_probe=' . $token,
	};
	$context = stream_context_create( [ 'http' => [ 'timeout' => 90, 'ignore_errors' => true, 'follow_location' => 0, 'header' => 'Cookie: ' . $cookie . "\r\n" ] ] );
	if ( false === @file_get_contents( 'http://127.0.0.1:' . $port . $path, false, $context ) ) {
		fail( "The request for {$scenario} failed." );
	}
}

/** @return list<string> */
function php_args(): array {
	global $php_d;
	$args = [];
	foreach ( (array) $php_d as $setting ) {
		$args[] = '-d';
		$args[] = $setting;
	}

	return $args;
}

/** @return resource */
function start_server( string $site, int $port, string $workdir ) {
	$command = array_merge( [ PHP_BINARY ], php_args(), [ '-d', 'display_errors=0', '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0', '-S', '127.0.0.1:' . $port, '-t', $site ] );
	$process = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $workdir . '/server.out', 'a' ], 2 => [ 'file', $workdir . '/server.err', 'a' ] ], $pipes, $site );
	if ( ! is_resource( $process ) ) {
		fail( 'Cannot start the built-in server.' );
	}
	for ( $i = 0; $i < 60; $i++ ) {
		usleep( 100000 );
		$socket = @fsockopen( '127.0.0.1', $port, $errno, $errstr, 0.2 );
		if ( is_resource( $socket ) ) {
			fclose( $socket );

			return $process;
		}
	}
	fail( 'The built-in server did not start; is port ' . $port . ' free?' );
}

function write_wp_config( string $site, int $port ): void {
	$keys = '';
	foreach ( [ 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ] as $name ) {
		$keys .= "define( '{$name}', 'matrix-{$name}-0123456789abcdef0123456789abcdef' );\n";
	}
	$home = 'http://127.0.0.1:' . $port;
	file_put_contents(
		$site . '/wp-config.php',
		<<<PHP
<?php
// Throwaway site of scripts/mcp-adapter-matrix.php. Not a real site.
define( 'DB_NAME', 'wp' );
define( 'DB_USER', 'wp' );
define( 'DB_PASSWORD', 'wp' );
define( 'DB_HOST', 'localhost' );
define( 'DB_CHARSET', 'utf8' );
define( 'DB_COLLATE', '' );
{$keys}\$table_prefix = 'wp_';
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', __DIR__ . '/wp-content/debug.log' );
define( 'STONEWRIGHT_DEBUG', false );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_HOME', '{$home}' );
define( 'WP_SITEURL', '{$home}' );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'DISABLE_WP_CRON', true );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';

PHP
	);
}

/** Unpacks the `includes/` folder of an adapter release and the `src/` folder of its schema package. */
function unpack_adapter( string $tag, array $entry, array $tags, string $target ): void {
	global $workdir;
	$schema = (array) ( $tags['schemas'][ $entry['schema'] ] ?? [] );
	$sources = [
		[ (string) $tags['adapter_repository'], (string) $entry['commit'], 'includes', $target . '/adapter' ],
		[ (string) $tags['schema_repository'], (string) ( $schema['commit'] ?? '' ), 'src', $target . '/schema' ],
	];
	foreach ( $sources as [ $repository, $commit, $folder, $destination ] ) {
		$name    = str_replace( '/', '-', $repository ) . '-' . $commit . '.zip';
		$archive = cached( null, $name, "https://codeload.github.com/{$repository}/zip/{$commit}" );
		$scratch = $workdir . '/unpack-' . substr( $commit, 0, 8 );
		extract_zip( $archive, $scratch );
		$root = $scratch . '/' . basename( $repository ) . '-' . $commit;
		if ( ! is_dir( $root . '/' . $folder ) ) {
			fail( "{$repository} at {$commit} has no {$folder}/ folder." );
		}
		copy_tree( $root . '/' . $folder, $destination );
		remove_tree( $scratch );
	}
	$source = (string) file_get_contents( $target . '/adapter/Core/McpAdapter.php' );
	if ( 1 !== preg_match( "/const VERSION = '([^']+)'/", $source, $found ) || $found[1] !== $entry['version'] ) {
		fail( "The adapter copy for {$tag} reports version " . ( $found[1] ?? 'none' ) . ", expected {$entry['version']}." );
	}
}

/**
 * @param list<string>          $args
 * @param array<string, string> $env
 * @return array{stdout:string,stderr:string}
 */
function wp( string $cli, string $site, array $args, array $env = [], bool $allow_failure = false ): array {
	global $workdir;
	$command = array_merge( [ PHP_BINARY ], php_args(), [ '-d', 'display_errors=0', $cli, '--path=' . $site, '--allow-root' ], $args );
	$env     = array_merge( getenv(), [ 'WP_CLI_CACHE_DIR' => $workdir . '/wp-cli-cache', 'WP_CLI_CONFIG_PATH' => $workdir . '/wp-cli.yml' ], $env );
	$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $site, $env );
	if ( ! is_resource( $process ) ) {
		fail( 'Cannot start WP-CLI.' );
	}
	$stdout = (string) stream_get_contents( $pipes[1] );
	$stderr = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$code = proc_close( $process );
	if ( 0 !== $code && ! $allow_failure ) {
		fail( 'wp ' . implode( ' ', array_slice( $args, 0, 3 ) ) . " exited {$code}\n" . $stdout . $stderr );
	}

	return [ 'stdout' => $stdout, 'stderr' => $stderr ];
}

/** A downloaded archive, kept in the cache; a local copy passed on the command line is used as it is. */
function cached( mixed $local, string $name, string $url ): string {
	global $cache, $offline;
	if ( is_string( $local ) && '' !== $local ) {
		if ( ! is_file( $local ) ) {
			fail( "Missing local archive {$local}." );
		}

		return $local;
	}
	$target = $cache . DIRECTORY_SEPARATOR . $name;
	if ( is_file( $target ) && filesize( $target ) > 0 ) {
		return $target;
	}
	if ( $offline ) {
		fail( "--offline is set and {$name} is not in the cache ({$cache})." );
	}

	return download( $url, $target );
}

function download( string $url, string $target ): string {
	$body = false;
	if ( function_exists( 'curl_init' ) ) {
		$handle = curl_init( $url );
		curl_setopt_array( $handle, [ CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_FAILONERROR => true, CURLOPT_TIMEOUT => 300, CURLOPT_USERAGENT => 'mcp-adapter-matrix' ] );
		$body = curl_exec( $handle );
		$why  = curl_error( $handle );
	} else {
		$body = @file_get_contents( $url );
	}
	if ( ! is_string( $body ) || '' === $body ) {
		fail( "Download failed: {$url}" . ( isset( $why ) && '' !== $why ? " ({$why})" : '' ) );
	}
	file_put_contents( $target . '.part', $body );
	rename( $target . '.part', $target );

	return $target;
}

function extract_zip( string $zip, string $destination ): void {
	$archive = new ZipArchive();
	if ( true !== $archive->open( $zip ) || ! $archive->extractTo( $destination ) ) {
		fail( "Cannot extract {$zip}." );
	}
	$archive->close();
}

function copy_tree( string $from, string $to ): void {
	if ( ! is_dir( $to ) && ! mkdir( $to, 0777, true ) ) {
		fail( "Cannot create {$to}." );
	}
	$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $from, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
	foreach ( $items as $item ) {
		$relative = substr( str_replace( '\\', '/', $item->getPathname() ), strlen( rtrim( str_replace( '\\', '/', $from ), '/' ) ) + 1 );
		if ( $item->isDir() ) {
			if ( ! is_dir( $to . '/' . $relative ) ) {
				mkdir( $to . '/' . $relative, 0777, true );
			}
		} else {
			copy( $item->getPathname(), $to . '/' . $relative );
		}
	}
}

function remove_tree( string $path ): void {
	if ( ! file_exists( $path ) ) {
		return;
	}
	$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $items as $item ) {
		$item->isDir() && ! $item->isLink() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
	}
	@rmdir( $path );
}

function step( string $message ): void {
	fwrite( STDOUT, "==> {$message}\n" );
}

function fail( string $message ): never {
	fwrite( STDERR, "MCP adapter matrix failed: {$message}\n" );
	exit( 1 );
}
