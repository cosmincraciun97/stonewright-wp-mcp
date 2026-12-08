<?php
/**
 * Plugin Name: MCP adapter matrix probe (test fixture)
 * Description: Arranges one scenario of scripts/mcp-adapter-matrix.php and writes what the request built as one JSON file.
 * Version: 1.0.0
 *
 * The scenario comes from wp-content/sw-matrix-config.json (written by the driver for each case):
 *   registry_first   list the abilities on `init` priority 19, before the adapter initialises.
 *   nested           build the REST server from inside the abilities hook at this priority (0: not at all).
 *   default_off      a site turns the default server off.
 *   default_forced   site code forces the default server on, after every other answer.
 *   reset_options    delete the stored compatibility report, record of left-out components and logged conflict first.
 *   foreign_publishes, foreign   read by the adapter-provider fixture.
 *
 * A request writes a report only when it names a token: the `sw_probe` query argument, or the SW_MATRIX_TOKEN
 * environment variable under WP-CLI. The report is read after the response, so the probe changes nothing that
 * Stonewright does in the request, except for the scenario it is asked to arrange.
 *
 * @package Stonewright\WpMcp
 */

defined( 'ABSPATH' ) || exit;

$GLOBALS['sw_matrix'] = [
	'token'  => 'cli' === PHP_SAPI ? (string) getenv( 'SW_MATRIX_TOKEN' ) : ( isset( $_GET['sw_probe'] ) ? (string) preg_replace( '/[^a-z0-9_-]/i', '', (string) $_GET['sw_probe'] ) : '' ),
	'config' => is_file( WP_CONTENT_DIR . '/sw-matrix-config.json' ) ? (array) json_decode( (string) file_get_contents( WP_CONTENT_DIR . '/sw-matrix-config.json' ), true ) : [],
];

if ( '' === $GLOBALS['sw_matrix']['token'] ) {
	return;
}

$sw_matrix_config = $GLOBALS['sw_matrix']['config'];

// A case starts without a stored compatibility report, record or logged conflict (unless it repeats the last request).
if ( ! empty( $sw_matrix_config['reset_options'] ) ) {
	foreach ( [ 'stonewright_mcp_preflight', 'stonewright_mcp_dropped_components', 'stonewright_mcp_conflict_logged' ] as $sw_matrix_option ) {
		delete_option( $sw_matrix_option );
	}
}

// The site turned the default server off, before any plugin code asks.
if ( ! empty( $sw_matrix_config['default_off'] ) ) {
	add_filter( 'mcp_adapter_create_default_server', '__return_false', 5 );
}

// Site code forces the default server on, after every other answer.
if ( ! empty( $sw_matrix_config['default_forced'] ) ) {
	add_filter( 'mcp_adapter_create_default_server', '__return_true', PHP_INT_MAX );
}

// Something lists abilities before the REST server exists (an admin screen, a command).
if ( ! empty( $sw_matrix_config['registry_first'] ) ) {
	add_action(
		'init',
		static function (): void {
			if ( function_exists( 'wp_get_abilities' ) ) {
				wp_get_abilities();
			}
		},
		19
	);
}

// Another plugin builds the REST server from inside the abilities hook, before (5) or after (15) the adapter's own turn.
if ( ! empty( $sw_matrix_config['nested'] ) ) {
	foreach ( [ 'wp_abilities_api_init', 'abilities_api_init' ] as $sw_matrix_hook ) {
		add_action(
			$sw_matrix_hook,
			static function (): void {
				rest_get_server();
			},
			(int) $sw_matrix_config['nested']
		);
	}
}

/** The number of tools a server holds: count_tools() exists from adapter 0.7. */
function sw_matrix_tool_count( object $server ): int {
	if ( method_exists( $server, 'count_tools' ) ) {
		return (int) $server->count_tools();
	}

	return count( $server->get_tools() );
}

function sw_matrix_collect(): array {
	$adapter_class = 'WP\MCP\Core\McpAdapter';
	$data          = [
		'sapi' => PHP_SAPI,
		'did'  => [
			'rest_api_init'         => did_action( 'rest_api_init' ),
			'mcp_adapter_init'      => did_action( 'mcp_adapter_init' ),
			'wp_abilities_api_init' => did_action( 'wp_abilities_api_init' ),
			'abilities_api_init'    => did_action( 'abilities_api_init' ),
		],
	];

	// Whether anything in the request read the headers of the installed plugins: get_plugins() leaves its result in a
	// cache group that does not outlive the request. Read before anything below can fill it.
	$cache                  = wp_cache_get( 'plugins', 'plugins' );
	$data['get_plugins_ran'] = is_array( $cache ) && [] !== $cache;

	$data['adapter'] = [ 'loaded' => class_exists( $adapter_class, false ) ];
	if ( $data['adapter']['loaded'] ) {
		$data['adapter']['version'] = defined( $adapter_class . '::VERSION' ) ? (string) constant( $adapter_class . '::VERSION' ) : '';
		$data['adapter']['file']    = str_replace( chr( 92 ), '/', (string) ( new ReflectionClass( $adapter_class ) )->getFileName() );
		$servers                    = [];
		if ( did_action( 'mcp_adapter_init' ) > 0 && method_exists( $adapter_class, 'get_servers' ) ) {
			foreach ( $adapter_class::instance()->get_servers() as $server ) {
				$servers[ $server->get_server_id() ] = sw_matrix_tool_count( $server );
			}
		}
		$data['servers'] = $servers;
	}

	// How many of the tools Stonewright's servers list are registered abilities.
	$data['stonewright_listed']     = null;
	$data['stonewright_registered'] = null;
	if ( did_action( 'mcp_adapter_init' ) > 0 && class_exists( 'Stonewright\WpMcp\Core\AbilityRegistry' ) && function_exists( 'wp_get_abilities' ) ) {
		$listed     = \Stonewright\WpMcp\Core\AbilityRegistry::mcp_server_ability_names();
		$registered = [];
		foreach ( (array) wp_get_abilities() as $ability ) {
			$registered[ $ability->get_name() ] = true;
		}
		$data['stonewright_listed']     = count( $listed );
		$data['stonewright_registered'] = count( array_filter( $listed, static fn ( string $name ): bool => isset( $registered[ $name ] ) ) );
	}

	// Last: building the status can fill the plugin cache itself.
	$data['runtime_state'] = null;
	if ( class_exists( 'Stonewright\WpMcp\Core\McpRuntimeStatus' ) ) {
		$status                = \Stonewright\WpMcp\Core\McpRuntimeStatus::current();
		$data['runtime_state'] = (string) ( $status['state'] ?? '' );
	}

	return $data;
}

add_action(
	'shutdown',
	static function (): void {
		try {
			$data = sw_matrix_collect();
		} catch ( Throwable $error ) {
			$data = [ 'probe_error' => get_class( $error ) . ': ' . $error->getMessage() ];
		}
		$dir = WP_CONTENT_DIR . '/sw-matrix-probe';
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}
		file_put_contents( $dir . '/' . $GLOBALS['sw_matrix']['token'] . '.json', (string) json_encode( $data, JSON_UNESCAPED_SLASHES ) );
	},
	PHP_INT_MAX
);
