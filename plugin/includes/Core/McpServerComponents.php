<?php
/**
 * Keeps MCP servers from listing abilities that are not registered, and remembers what was left out.
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package Stonewright
 */

declare( strict_types=1 );

namespace Stonewright\WpMcp\Core;

use Throwable;

/**
 * The adapter writes an error to the log for every tool, resource or prompt a server lists that is not a
 * registered ability, on every request that builds the server. Two places can produce such a name: another
 * plugin that adds a tool to the default server's configuration and then fails to register it, and a state of
 * the request in which the abilities the server lists cannot be registered any more.
 *
 * - The filter on `mcp_adapter_default_server_config` runs after every other plugin's callback and drops the
 *   names that are not registered. A list that loses every entry stays in the configuration as an empty list,
 *   and an absent `tools` key is filled with the adapter's three default names first: the adapter merges the
 *   filtered array with its defaults, so a key that is left out would come back whole.
 * - `only_registered()` does the same for the names of Stonewright's own servers.
 *
 * What was left out is kept once per fingerprint (adapter owner and version, server, kind, names) in an
 * autoloaded option, written when the request ends, so the Troubleshoot page can show it. Nothing is logged:
 * a log line per request is the failure this class exists to prevent.
 */
final class McpServerComponents {

	public const CONFIG_FILTER = 'mcp_adapter_default_server_config';

	/** The autoloaded option that remembers what a server had to leave out. */
	public const OPTION = 'stonewright_mcp_dropped_components';

	/** The most fingerprints kept. */
	public const MAX_RECORDS = 5;

	/** The most names kept per fingerprint; the full count is kept too. */
	public const MAX_NAMES = 10;

	/** A record not seen for this long is dropped. */
	public const KEEP_SECONDS = 7 * DAY_IN_SECONDS;

	private const DEFAULT_SERVER_ID = 'mcp-adapter-default-server';

	private static ?\Closure $lookup = null;

	/** @var array<string,array<string,list<string>>> Server id => kind => names left out in this request. */
	private static array $pending = [];

	/** The config filter after every other plugin's callback, and the write once every server was created. */
	public static function register(): void {
		add_filter( self::CONFIG_FILTER, [ self::class, 'filter_default_server_config' ], PHP_INT_MAX );
		add_action( 'mcp_adapter_init', [ self::class, 'flush' ], PHP_INT_MAX );
	}

	/**
	 * @param mixed $config The default server's configuration, as filtered so far.
	 * @return mixed The configuration without the tools, resources and prompts that are not registered.
	 */
	public static function filter_default_server_config( mixed $config ): mixed {
		if ( ! is_array( $config ) ) {
			return $config;
		}
		$has_ability = self::lookup();
		if ( null === $has_ability ) {
			return $config;
		}
		$server = is_string( $config['server_id'] ?? null ) && '' !== $config['server_id'] ? $config['server_id'] : self::DEFAULT_SERVER_ID;
		foreach ( [ 'tools', 'resources', 'prompts' ] as $kind ) {
			$list = array_key_exists( $kind, $config ) ? $config[ $kind ] : ( 'tools' === $kind ? McpDefaultServerGuard::TOOLS : null );
			if ( ! is_array( $list ) ) {
				continue;
			}
			$kept    = [];
			$dropped = [];
			foreach ( $list as $entry ) {
				if ( is_string( $entry ) && ! $has_ability( $entry ) && ! ( 'prompts' === $kind && class_exists( $entry ) ) ) {
					$dropped[] = $entry;
					continue;
				}
				$kept[] = $entry;
			}
			if ( [] !== $dropped ) {
				$config[ $kind ] = $kept;
				self::note( $server, $kind, $dropped );
			}
		}

		return $config;
	}

	/**
	 * @param list<string> $names     Ability names a server is about to list.
	 * @param string       $server_id The server that lists them.
	 * @return list<string> The names that are registered; all of them when the registry cannot be asked.
	 */
	public static function only_registered( array $names, string $server_id ): array {
		if ( null !== self::$lookup ) {
			$has_ability = self::$lookup;
			$kept        = array_values( array_filter( $names, static fn ( string $name ): bool => (bool) $has_ability( $name ) ) );
		} else {
			$registered = LiveAbilities::registered_names();
			if ( null === $registered ) {
				return $names;
			}
			$kept = array_values( array_filter( $names, static fn ( string $name ): bool => isset( $registered[ $name ] ) ) );
		}
		if ( count( $kept ) !== count( $names ) ) {
			self::note( $server_id, 'tools', array_values( array_diff( $names, $kept ) ) );
		}

		return $kept;
	}

	/**
	 * Writes what this request left out. A request that left nothing out reads and writes nothing. Otherwise the
	 * stored records lose those not seen for 7 days, a new fingerprint is added while fewer than 5 are stored,
	 * and a known one gets a new `last_seen` when the stored one is a day old. It writes only when something
	 * changed, which bounds the writes to one per new fingerprint and one per day per stored fingerprint.
	 */
	public static function flush(): void {
		if ( [] === self::$pending ) {
			return;
		}
		$pending       = self::$pending;
		self::$pending = [];
		try {
			$now     = time();
			$records = self::read();
			$changed = false;
			foreach ( $records as $fingerprint => $record ) {
				if ( (int) ( $record['last_seen'] ?? 0 ) < $now - self::KEEP_SECONDS ) {
					unset( $records[ $fingerprint ] );
					$changed = true;
				}
			}
			$report  = McpAbilitiesCompatibilityPreflight::current();
			$adapter = is_array( $report ) && is_array( $report['adapter'] ?? null ) ? $report['adapter'] : [];
			$owner   = is_scalar( $adapter['selected_owner'] ?? null ) ? sanitize_text_field( (string) $adapter['selected_owner'] ) : '';
			$version = is_scalar( $adapter['selected_version'] ?? null ) ? sanitize_text_field( (string) $adapter['selected_version'] ) : '';
			foreach ( $pending as $server => $kinds ) {
				foreach ( $kinds as $kind => $names ) {
					$names = array_values( array_unique( $names ) );
					sort( $names );
					$fingerprint = sha1( implode( '|', [ $owner, $version, (string) $server, $kind, implode( ',', $names ) ] ) );
					if ( isset( $records[ $fingerprint ] ) ) {
						if ( (int) ( $records[ $fingerprint ]['last_seen'] ?? 0 ) <= $now - DAY_IN_SECONDS ) {
							$records[ $fingerprint ]['last_seen'] = $now;
							$changed                              = true;
						}
						continue;
					}
					if ( count( $records ) >= self::MAX_RECORDS ) {
						continue;
					}
					$records[ $fingerprint ] = [
						'server'          => (string) $server,
						'kind'            => $kind,
						'names'           => array_slice( $names, 0, self::MAX_NAMES ),
						'count'           => count( $names ),
						'adapter_owner'   => $owner,
						'adapter_version' => $version,
						'first_seen'      => $now,
						'last_seen'       => $now,
					];
					$changed                 = true;
				}
			}
			if ( $changed ) {
				update_option( self::OPTION, $records, true );
			}
		} catch ( Throwable $error ) {
			unset( $error ); // Housekeeping for a diagnostics page must never take a request down.
		}
	}

	/**
	 * The records for Troubleshoot; records not seen for 7 days are not returned.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function records(): array {
		$out = [];
		try {
			$limit = time() - self::KEEP_SECONDS;
			foreach ( self::read() as $record ) {
				if ( (int) ( $record['last_seen'] ?? 0 ) >= $limit ) {
					$out[] = $record;
				}
			}
		} catch ( Throwable $error ) {
			unset( $error );
		}

		return $out;
	}

	/** A plugin or theme change can change what is left out, so the record starts again. */
	public static function forget(): void {
		$stored = get_option( self::OPTION, [] );
		if ( [] === $stored || false === $stored ) {
			return;
		}
		update_option( self::OPTION, [], true );
	}

	/** @internal Replaces the registry lookup in tests; null restores the real one. */
	public static function set_lookup( ?\Closure $lookup ): void {
		self::$lookup = $lookup;
	}

	/** @internal */
	public static function reset_for_tests(): void {
		self::$lookup  = null;
		self::$pending = [];
	}

	/** @param list<string> $names */
	private static function note( string $server, string $kind, array $names ): void {
		self::$pending[ $server ][ $kind ] = array_merge( self::$pending[ $server ][ $kind ] ?? [], $names );
	}

	/**
	 * Says whether an ability is registered, or null when the registry cannot be asked without building it:
	 * wp_has_ability() once `wp_abilities_api_init` fired, the package registry of WordPress 6.7 and 6.8 once
	 * `abilities_api_init` fired, and nothing otherwise.
	 *
	 * @return (\Closure(string): bool)|null
	 */
	private static function lookup(): ?\Closure {
		if ( null !== self::$lookup ) {
			return self::$lookup;
		}
		if ( function_exists( 'wp_has_ability' ) ) {
			return did_action( McpDefaultServerGuard::ABILITIES_HOOK ) > 0 ? static fn ( string $name ): bool => (bool) wp_has_ability( $name ) : null;
		}
		if ( did_action( 'abilities_api_init' ) > 0 && class_exists( 'WP_Abilities_Registry' ) && method_exists( 'WP_Abilities_Registry', 'is_registered' ) ) {
			$registry = \WP_Abilities_Registry::get_instance();
			if ( is_object( $registry ) ) {
				return static fn ( string $name ): bool => (bool) $registry->is_registered( $name );
			}
		}

		return null;
	}

	/** @return array<string,array<string,mixed>> */
	private static function read(): array {
		$stored = get_option( self::OPTION, [] );
		$out    = [];
		foreach ( is_array( $stored ) ? $stored : [] as $fingerprint => $record ) {
			if ( is_string( $fingerprint ) && is_array( $record ) ) {
				$out[ $fingerprint ] = $record;
			}
		}

		return $out;
	}
}
