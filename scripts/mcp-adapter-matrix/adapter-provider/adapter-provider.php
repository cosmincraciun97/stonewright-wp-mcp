<?php
/**
 * Plugin Name: MCP Adapter Provider (test fixture)
 * Description: Stands in for another plugin that bundles its own copy of the WordPress MCP Adapter and whose copy is the one that loads. Used only by scripts/mcp-adapter-matrix.php.
 * Version: 1.0.0
 *
 * The scenario comes from wp-content/sw-matrix-config.json:
 *   foreign            "" (this plugin does nothing), an upstream tag the driver unpacked under copies/, or "old"
 *                      for the stand-in that reports an adapter version below the oldest one Stonewright accepts.
 *   foreign_publishes  true: the plugin registers an ability and adds it to the default server's tools through
 *                      the `mcp_adapter_default_server_config` filter, the way a forms plugin publishes its tools.
 *
 * Limit: the copy wins through a class loader that is prepended to the autoloader chain, not through the Jetpack
 * Autoloader election real plugins use. Real third-party plugins are not installed.
 *
 * @package Stonewright\WpMcp
 */

defined( 'ABSPATH' ) || exit;

$sw_matrix_config = is_file( WP_CONTENT_DIR . '/sw-matrix-config.json' ) ? (array) json_decode( (string) file_get_contents( WP_CONTENT_DIR . '/sw-matrix-config.json' ), true ) : [];
$sw_matrix_tag    = (string) ( $sw_matrix_config['foreign'] ?? '' );
if ( '' === $sw_matrix_tag ) {
	return;
}

$sw_matrix_roots = 'old' === $sw_matrix_tag
	? [ 'WP/MCP/' => __DIR__ . '/stand-in/' ]
	: [
		'WP/MCP/'       => __DIR__ . '/copies/' . $sw_matrix_tag . '/adapter/',
		'WP/McpSchema/' => __DIR__ . '/copies/' . $sw_matrix_tag . '/schema/',
	];

// Prepended: this copy answers before every other loader, as a newer bundled copy does.
spl_autoload_register(
	static function ( string $class_name ) use ( $sw_matrix_roots ): void {
		$path = str_replace( chr( 92 ), '/', $class_name );
		foreach ( $sw_matrix_roots as $prefix => $dir ) {
			if ( 0 === strpos( $path, $prefix ) ) {
				$file = $dir . substr( $path, strlen( $prefix ) ) . '.php';
				if ( is_file( $file ) ) {
					require_once $file;
				}
				return;
			}
		}
	},
	true,
	true
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( class_exists( \WP\MCP\Core\McpAdapter::class ) ) {
			\WP\MCP\Core\McpAdapter::instance();
		}
	},
	1
);

if ( ! empty( $sw_matrix_config['foreign_publishes'] ) ) {
	add_action(
		'wp_abilities_api_categories_init',
		static function (): void {
			if ( function_exists( 'wp_register_ability_category' ) && ! wp_has_ability_category( 'matrix-provider' ) ) {
				wp_register_ability_category( 'matrix-provider', [ 'label' => 'Provider', 'description' => 'Fixture category.' ] );
			}
		}
	);
	add_action(
		'wp_abilities_api_init',
		static function (): void {
			wp_register_ability(
				'matrix-provider/echo',
				[
					'label'               => 'Echo',
					'description'         => 'Returns its input.',
					'category'            => 'matrix-provider',
					'input_schema'        => [ 'type' => 'object', 'properties' => [ 'text' => [ 'type' => 'string' ] ] ],
					'output_schema'       => [ 'type' => 'object' ],
					'execute_callback'    => static fn ( $input ) => [ 'text' => $input['text'] ?? '' ],
					'permission_callback' => '__return_true',
					'meta'                => [ 'mcp' => [ 'public' => true ] ],
				]
			);
		}
	);
	add_filter(
		'mcp_adapter_default_server_config',
		static function ( $config ) {
			if ( is_array( $config ) ) {
				$config['tools'][] = 'matrix-provider/echo';
			}

			return $config;
		}
	);
}
