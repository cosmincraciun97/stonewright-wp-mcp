<?php
declare( strict_types=1 );

namespace Stonewright\WpMcp\Core;

/** Verifies MCP and Abilities package ownership and ABI before adapter instantiation. */
final class McpAbilitiesCompatibilityPreflight {
	/** The oldest adapter release Stonewright is run on when another plugin ships it. */
	private const FOREIGN_ADAPTER_MIN_VERSION = '0.5.0';

	/**
	 * The adapter releases the matrix in scripts/mcp-adapter-matrix runs, oldest first; a unit test keeps this list and
	 * the matrix's tags.json equal, and checks that the adapter Stonewright bundles is one of them.
	 */
	public const TESTED_ADAPTER_VERSIONS = [ '0.6.1', '0.7.1', '0.7.2' ];

	/**
	 * Where the tested range ends: the next minor line. Patch releases arrive inside other plugins' updates, and the
	 * break that mattered came with a minor release (0.6 to 0.7), so the range is not an exact list.
	 */
	public const TESTED_ADAPTER_BELOW = '0.8.0';

	/** The autoloaded option that keeps the last compatible report: `fingerprint`, `report`, `at`. */
	public const OPTION = 'stonewright_mcp_preflight';

	/** The autoloaded option that keeps the cause of the last conflict that was logged, so it is logged once. Empty for none. */
	public const CONFLICT_LOGGED_OPTION = 'stonewright_mcp_conflict_logged';

	/** How long a compatible report is trusted when the plugin set has not changed. */
	public const TTL = HOUR_IN_SECONDS;

	/** @var array<string,mixed>|null */
	private static ?array $current = null;

	/** @var bool Whether $current was read from the stored report, so this request has not inspected the runtime. */
	private static bool $from_cache = false;

	private static ?\Closure $inspector = null;

	/**
	 * The report for this request, inspecting the runtime only when no compatible report is stored for
	 * this plugin set. A report that says the runtime is incompatible is never stored: a broken site is
	 * inspected again until it is fixed.
	 *
	 * @return array<string,mixed>
	 */
	public static function cached(): array {
		if ( null !== self::$current ) {
			return self::$current;
		}
		$fingerprint = self::fingerprint();
		$stored      = get_option( self::OPTION, false );
		if ( self::reusable( $stored, $fingerprint ) ) {
			self::$current    = $stored['report'];
			self::$from_cache = true;
			return self::$current;
		}

		return self::remember( self::run_inspection(), $fingerprint );
	}

	/**
	 * The report of an inspection made in this request, for a screen that shows the runtime as it is now.
	 * A report the boot path took from the stored copy is inspected again.
	 *
	 * @return array<string,mixed>
	 */
	public static function fresh(): array {
		if ( null !== self::$current && ! self::$from_cache ) {
			return self::$current;
		}

		return self::remember( self::run_inspection(), self::fingerprint() );
	}

	/** Identifies the plugin set a stored report was made for; any change of it makes the report unusable. */
	public static function fingerprint(): string {
		$active   = get_option( 'active_plugins', [] );
		$network  = get_site_option( 'active_sitewide_plugins', [] );
		$dir      = defined( 'STONEWRIGHT_DIR' ) ? (string) constant( 'STONEWRIGHT_DIR' ) : dirname( __DIR__, 2 ) . '/';
		$manifest = $dir . 'vendor/composer/installed.json';

		return sha1(
			(string) wp_json_encode(
				[
					STONEWRIGHT_VERSION,
					is_array( $active ) ? array_values( $active ) : [],
					is_array( $network ) ? array_keys( $network ) : [],
					is_file( $manifest ) ? (int) filemtime( $manifest ) : 0,
				]
			)
		);
	}

	/** Drops the stored report; the next request inspects the runtime again. */
	public static function forget(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Logs an adapter Stonewright cannot use, once per cause: the same cause is not logged again until a plugin or theme
	 * change. The cause is computed from the raw report; building the status text would read every plugin header.
	 *
	 * @param array<string,mixed> $report A report that says the runtime is incompatible.
	 */
	public static function log_conflict_once( array $report ): void {
		$cause = McpRuntimeStatus::report_cause( $report );
		if ( get_option( self::CONFLICT_LOGGED_OPTION, '' ) === $cause ) {
			return;
		}
		\Stonewright\WpMcp\Support\Logger::warning( 'mcp_adapter_ownership_conflict', [ 'preflight' => $report ] );
		update_option( self::CONFLICT_LOGGED_OPTION, $cause, true );
	}

	/** After a plugin or theme change a conflict that is still there is logged once more. */
	public static function forget_logged_conflict(): void {
		if ( '' !== get_option( self::CONFLICT_LOGGED_OPTION, '' ) ) {
			update_option( self::CONFLICT_LOGGED_OPTION, '', true );
		}
	}

	/**
	 * Whether a release of the adapter is in the range the matrix covers: from the first tested version up to, not
	 * including, TESTED_ADAPTER_BELOW. Build metadata does not count, and a pre-release of TESTED_ADAPTER_BELOW
	 * (0.8.0-beta.1, 0.8.0-RC1) already belongs to the untested line.
	 */
	public static function adapter_version_is_tested( string $version ): bool {
		if ( ! self::is_semver( $version ) ) {
			return false;
		}
		$precedence = (string) preg_replace( '/\+.*$/', '', $version );
		$line       = (string) preg_replace( '/-.*$/', '', $precedence );

		return version_compare( $precedence, self::TESTED_ADAPTER_VERSIONS[0], '>=' )
			&& version_compare( $line, self::TESTED_ADAPTER_BELOW, '<' );
	}

	/** A plugin or theme change can change which MCP adapter is loaded. */
	public static function register(): void {
		foreach ( [ 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'switch_theme' ] as $hook ) {
			add_action( $hook, [ self::class, 'forget' ], 10, 0 );
			add_action( $hook, [ self::class, 'forget_logged_conflict' ], 10, 0 );
			add_action( $hook, [ McpServerComponents::class, 'forget' ], 10, 0 );
		}
	}

	/** @internal Replaces inspect() in the tests that count inspections. */
	public static function set_inspector( ?\Closure $inspector ): void {
		self::$inspector = $inspector;
	}

	/** @return array<string,mixed> */
	private static function run_inspection(): array {
		$report           = null !== self::$inspector ? ( self::$inspector )() : self::inspect();
		self::$current    = $report;
		self::$from_cache = false;
		return $report;
	}

	/**
	 * Stores a compatible report; drops the stored one when this inspection finds the runtime incompatible.
	 *
	 * @param array<string,mixed> $report
	 * @return array<string,mixed>
	 */
	private static function remember( array $report, string $fingerprint ): array {
		if ( true === ( $report['compatible'] ?? false ) ) {
			update_option(
				self::OPTION,
				[
					'fingerprint' => $fingerprint,
					'report'      => $report,
					'at'          => time(),
				],
				true
			);
		} elseif ( false !== get_option( self::OPTION, false ) ) {
			self::forget();
		}

		return $report;
	}

	/** @param mixed $stored */
	private static function reusable( $stored, string $fingerprint ): bool {
		if ( ! is_array( $stored ) || ! is_array( $stored['report'] ?? null ) || ! is_int( $stored['at'] ?? null ) ) {
			return false;
		}
		$age = time() - $stored['at'];

		return ( $stored['fingerprint'] ?? null ) === $fingerprint
			&& $age >= 0
			&& $age < self::TTL
			&& true === ( $stored['report']['compatible'] ?? false );
	}

	/** @param list<mixed>|null $autoloaders @param list<string>|null $package_roots @return array<string,mixed> */
	public static function inspect( ?array $autoloaders = null, string $adapter_class = 'WP\\MCP\\Core\\McpAdapter', ?array $package_roots = null ): array {
		$classes = [
			'adapter'            => $adapter_class,
			'abilities_registry' => 'WP_Abilities_Registry',
			'ability'            => 'WP_Ability',
		];
		// Preserve the diagnostic hook without allowing it to replace production ABI targets.
		apply_filters( 'stonewright_compatibility_class_names', $classes );
		$autoloaders ??= spl_autoload_functions() ?: [];
		$explicit_roots = null !== $package_roots;
		$package_roots ??= self::default_package_roots();
		$ability_class = $classes['ability'];
		$adapter  = self::inspect_symbol( 'adapter', $classes['adapter'], $ability_class, $autoloaders, $package_roots, $explicit_roots );
		$registry = self::inspect_symbol( 'abilities_registry', $classes['abilities_registry'], $ability_class, $autoloaders, $package_roots, $explicit_roots );
		$ability  = self::inspect_symbol( 'ability', $ability_class, $ability_class, $autoloaders, $package_roots, $explicit_roots );

		$blocking = [];
		foreach ( [ 'adapter' => $adapter, 'abilities_registry' => $registry, 'ability' => $ability ] as $role => $symbol ) {
			if ( 'conflict' === ( $symbol['status'] ?? '' ) ) {
				$blocking[] = $role . '_multiple_owners';
			} elseif ( 'unavailable' === ( $symbol['status'] ?? '' ) || 'unavailable' === ( $symbol['abi']['status'] ?? '' ) ) {
				$blocking[] = $role . '_unavailable';
			} elseif ( 'incompatible' === ( $symbol['abi']['status'] ?? '' ) ) {
				$blocking[] = $role . '_abi_incompatible';
			}
		}
		self::$from_cache = false;
		self::$current    = [
			'compatible'       => [] === $blocking,
			'adapter'          => $adapter,
			'abilities'        => [ 'registry' => $registry, 'ability' => $ability ],
			'blocking_reasons' => array_values( array_unique( $blocking ) ),
			'warnings'         => [] === $blocking ? self::adapter_warnings( $adapter ) : [],
			'remediation'      => [] === $blocking ? 'No action required.' : 'Review each blocked symbol below, deactivate or update only the incompatible active owner, reload WordPress, and rerun Troubleshoot.',
		];
		return self::$current;
	}

	/** @return array<string,mixed>|null */
	public static function current(): ?array {
		return self::$current;
	}

	/** @internal */
	public static function reset_for_tests(): void {
		self::$current    = null;
		self::$from_cache = false;
		self::$inspector  = null;
	}

	/** @param list<mixed> $autoloaders @param list<string> $package_roots @return array<string,mixed> */
	private static function inspect_symbol( string $role, string $class, string $ability_class, array $autoloaders, array $package_roots, bool $explicit_roots ): array {
		$canonical = [ 'adapter' => 'WP\\MCP\\Core\\McpAdapter', 'abilities_registry' => 'WP_Abilities_Registry', 'ability' => 'WP_Ability' ];
		$packages = ( $explicit_roots || ( $canonical[ $role ] ?? '' ) === $class ) ? self::manifest_candidates( $role, $package_roots ) : [];
		$loaded = class_exists( $class, false );
		if ( ! $loaded && ( $canonical[ $role ] ?? '' ) === ltrim( $class, '\\' ) ) {
			class_exists( $class, true );
			$loaded = class_exists( $class, false );
		}
		$loaded_path = self::loaded_class_path( $class, $loaded );
		$runtime_paths = [];
		$canonical_loaded = ( $canonical[ $role ] ?? '' ) === ltrim( $class, '\\' );
		if ( is_string( $loaded_path ) && '' !== $loaded_path ) {
			$is_core_file = 'wordpress-core' === self::owner( $loaded_path );
			if ( ! $explicit_roots || $is_core_file || ( $canonical_loaded && 'adapter' === $role ) ) {
				$runtime_paths[] = $loaded_path;
			}
		}
		foreach ( $autoloaders as $autoloader ) {
			$loader = is_array( $autoloader ) ? ( $autoloader[0] ?? null ) : $autoloader;
			if ( ! is_object( $loader ) || ! method_exists( $loader, 'findFile' ) ) {
				continue;
			}
			try {
				$file = $loader->findFile( $class );
				if ( is_string( $file ) && '' !== $file ) {
					$runtime_paths[] = self::normalize_path( $file );
				}
			} catch ( \Throwable $error ) {
				unset( $error );
			}
		}
		$filtered_paths = apply_filters( 'stonewright_compatibility_class_candidates', $runtime_paths, $class );
		if ( is_array( $filtered_paths ) ) {
			$runtime_paths = array_merge( $runtime_paths, array_filter( $filtered_paths, 'is_string' ) );
		}
		$runtime_paths = array_values( array_unique( array_map( [ self::class, 'normalize_path' ], $runtime_paths ) ) );
		sort( $runtime_paths );

		$inventory_paths = array_map( static fn( array $package ): string => self::normalize_path( (string) $package['_path'] ), $packages );
		$paths = array_values( array_unique( array_merge( $inventory_paths, $runtime_paths ) ) );
		sort( $paths );

		$core_owned = 'adapter' !== $role && ( self::core_abilities_available() || self::contains_core_path( $paths ) );
		$candidates = [];
		$owner_details = [];
		foreach ( $paths as $path ) {
			$package = self::package_for_path( $path, $packages );
			$owner = null === $package ? self::owner( $path ) : (string) $package['owner'];
			$guarded = $core_owned && null !== $package && true === ( $package['guarded_fallback'] ?? false );
			$state = $guarded ? 'guarded_fallback' : ( 'wordpress-core' === $owner ? 'core_loaded' : 'autoloadable' );
			$candidates[] = [ 'owner' => $owner, 'fingerprint' => hash( 'sha256', $path ), 'state' => $state ];
			if ( ! $guarded ) {
				$owner_details[] = [
					'owner'   => $owner,
					'version' => 'wordpress-core' === $owner ? self::core_version() : (string) ( $package['version'] ?? '' ),
					'state'   => $state,
				];
			}
		}
		if ( $core_owned && ! in_array( 'wordpress-core', array_column( $owner_details, 'owner' ), true ) ) {
			$owner_details[] = [ 'owner' => 'wordpress-core', 'version' => self::core_version(), 'state' => 'core_owned' ];
		}
		$owner_details = self::unique_owner_details( $owner_details );
		$owners = array_values( array_unique( array_column( $owner_details, 'owner' ) ) );
		sort( $owners );

		$selection = self::resolve_selection( $role, $class, $runtime_paths, $packages, $loaded, $loaded_path, $core_owned );
		$abi_packages = self::abi_packages( $selection, $packages );
		$foreign = 'adapter' === $role && self::is_foreign_runtime( $class, $loaded, $loaded_path );
		if ( $foreign ) {
			// The copy another plugin loaded is judged by what it exposes, not by the inventory of some other package.
			$abi_packages = array_values(
				array_filter(
					$abi_packages,
					static fn( array $package ): bool => self::normalize_path( (string) $package['_path'] ) === $loaded_path
				)
			);
		}
		$selection_state = (string) $selection['state'];
		$abi = [ 'status' => 'not_checked', 'issues' => [], 'version' => '' ];
		$reason = null;
		$remediation = null;
		$status = 'unavailable';

		if ( 'ambiguous' === $selection_state ) {
			$status = 'conflict';
			$abi = [ 'status' => 'not_checked', 'issues' => [ 'multiple_owners' ], 'version' => '' ];
			$reason = 'multiple_incompatible_class_owners';
			$remediation = 'The runtime could not choose a single owner for this symbol. Review the listed owners and install a tested compatible build.';
		} else {
			$status = $loaded ? 'loaded' : ( $core_owned || null !== ( $selection['path'] ?? null ) || [] !== $abi_packages ? 'available' : 'unavailable' );
			$abi = self::inspect_abi( $role, $class, $ability_class, $abi_packages, $core_owned, $foreign );
			if ( 'adapter' === $role ) {
				self::inspect_selected_family( $class, $abi, $foreign );
			}
			if ( 'unavailable' === $status || 'unavailable' === ( $abi['status'] ?? '' ) ) {
				$reason = 'required_symbol_unavailable';
				$remediation = 'Install or activate the package that provides this required symbol, reload WordPress, and rerun diagnostics.';
			} elseif ( 'incompatible' === ( $abi['status'] ?? '' ) ) {
				$reason = 'runtime_abi_incompatible';
				$remediation = 'Update or deactivate the incompatible active owner; do not bypass the ABI check. Reload WordPress and rerun diagnostics.';
			}
		}

		$selected_path = self::normalize_path( (string) ( $selection['package']['_path'] ?? $selection['path'] ?? '' ) );
		$result = [
			'class'         => $class,
			'status'        => $status,
			'loaded'        => class_exists( $class, false ),
			'owners'        => $owners,
			'owner_details' => $owner_details,
			'candidates'    => $candidates,
			'packages'      => array_map(
				static function ( array $package ) use ( $core_owned, $selected_path ): array {
					$package_path = self::normalize_path( (string) $package['_path'] );
					$state = 'active';
					if ( $core_owned && true === ( $package['guarded_fallback'] ?? false ) ) {
						$state = 'guarded_fallback';
					} elseif ( '' !== $selected_path && $package_path !== $selected_path ) {
						$state = 'shadowed';
					}
					return [
						'owner'            => $package['owner'],
						'name'             => $package['name'],
						'version'          => $package['version'],
						'jetpack_manifest' => $package['jetpack_manifest'],
						'state'            => $state,
					];
				},
				$packages
			),
			'abi'         => $abi,
			'reason'      => $reason,
			'remediation' => $remediation,
		];

		if ( 'adapter' === $role ) {
			$selected_package = is_array( $selection['package'] ?? null ) ? $selection['package'] : null;
			$result['selected_owner'] = is_array( $selected_package )
				? (string) $selected_package['owner']
				: ( is_string( $selection['path'] ?? null ) && '' !== (string) $selection['path'] ? self::owner( (string) $selection['path'] ) : null );
			$result['selected_version'] = is_array( $selected_package )
				? (string) $selected_package['version']
				: (string) ( $abi['version'] ?? '' );
			$result['selection_state'] = $selection_state;
			$result['foreign_runtime'] = $foreign;
			$result['shadowed_candidates'] = self::shadowed_candidates( $packages, $selected_package, is_string( $selection['path'] ?? null ) ? (string) $selection['path'] : null );
			$result['runtime_contract_verified'] = 'compatible' === ( $abi['status'] ?? '' ) && 'selected' === $selection_state;
		}

		return $result;
	}

	/** @param list<array<string,mixed>> $packages @return array{status:string,issues:list<string>,version:string} */
	private static function inspect_abi( string $role, string $class, string $ability_class, array $packages, bool $core_owned, bool $foreign = false ): array {
		if ( ! class_exists( $class ) ) {
			return [
				'status'  => [] === $packages && ! $core_owned ? 'unavailable' : 'incompatible',
				'issues'  => [ 'class_not_loaded' ],
				'version' => $core_owned ? self::core_version() : self::package_version( $packages ),
			];
		}
		$reflection = new \ReflectionClass( $class );
		$issues = [];
		$version = $core_owned && 'adapter' !== $role ? self::core_version() : self::package_version( $packages );
		if ( $reflection->getName() !== ltrim( $class, '\\' ) ) {
			$issues[] = 'unexpected_class_or_namespace';
		}
		if ( 'adapter' === $role ) {
			foreach ( $packages as $package ) {
				// A copy that another plugin already loaded is the runtime whoever elected it, so it needs no Jetpack mapping.
				if ( ! $foreign && true !== ( $package['jetpack_manifest'] ?? false ) ) {
					$issues[] = 'jetpack_manifest_missing';
				}
			}
			$constant_version = self::public_semver_constant( $reflection, 'VERSION', $issues );
			self::require_exact_method( $reflection, 'instance', true, 0, 0, [], [ ltrim( $class, '\\' ) ], $issues, 'missing_public_static_instance' );
			self::require_exact_method(
				$reflection,
				'create_server',
				false,
				8,
				13,
				[ 'string', 'string', 'string', 'string', 'string', 'string', 'array', '?string', '?string', 'array', 'array', 'array', '?callable' ],
				[ '' ],
				$issues,
				'incompatible_create_server_signature'
			);
			$constructor = $reflection->getConstructor();
			if ( $constructor instanceof \ReflectionMethod && ( $constructor->isStatic() || 0 !== $constructor->getNumberOfRequiredParameters() || 0 !== $constructor->getNumberOfParameters() ) ) {
				$issues[] = 'incompatible_constructor_signature';
			}
			if ( '' === $version ) {
				$version = $constant_version;
			}
		} elseif ( 'abilities_registry' === $role ) {
			self::require_exact_method( $reflection, 'get_instance', true, 0, 0, [], [ ( $core_owned ? '?' : '' ) . ltrim( $class, '\\' ) ], $issues, 'missing_public_static_get_instance' );
			self::require_exact_method( $reflection, 'register', false, $core_owned ? 2 : 1, 2, [ 'string', 'array' ], [ '?' . ltrim( $ability_class, '\\' ) ], $issues, 'incompatible_register_signature' );
		} else {
			$constructor = $reflection->getConstructor();
			if ( ! $constructor instanceof \ReflectionMethod || ! $constructor->isPublic() || $constructor->isStatic() || 2 !== $constructor->getNumberOfRequiredParameters() || 2 !== $constructor->getNumberOfParameters() || [ 'string', 'array' ] !== self::parameter_types( $constructor, $reflection ) ) {
				$issues[] = 'incompatible_constructor_signature';
			}
			$methods = [
				'get_name'          => 'string',
				'get_label'         => 'string',
				'get_description'   => 'string',
				'get_meta'          => 'array',
				'get_input_schema'  => 'array',
				'get_output_schema' => 'array',
			];
			if ( $core_owned ) {
				$methods['get_category'] = 'string';
			}
			foreach ( $methods as $method => $return_type ) {
				self::require_exact_method( $reflection, $method, false, 0, 0, [], [ $return_type ], $issues, 'missing_public_' . $method );
			}
		}
		if ( '' !== $version && ! self::is_semver( $version ) ) {
			$issues[] = 'invalid_package_version';
		}
		$minimum_version = [
			'adapter'            => $foreign ? self::FOREIGN_ADAPTER_MIN_VERSION : '0.6.1',
			'abilities_registry' => $core_owned ? '6.9.0' : '0.1.1',
			'ability'            => $core_owned ? '6.9.0' : '0.1.1',
		][ $role ] ?? '';
		if ( '' !== $version && self::is_semver( $version ) && '' !== $minimum_version && version_compare( $version, $minimum_version, '<' ) ) {
			$issues[] = 'unsupported_package_version';
		}
		return [ 'status' => [] === $issues ? 'compatible' : 'incompatible', 'issues' => array_values( array_unique( $issues ) ), 'version' => $version ];
	}

	/** @param list<string> $parameter_types @param list<string> $return_types @param list<string> $issues */
	private static function require_exact_method( \ReflectionClass $class, string $name, bool $static, int $required, int $total, array $parameter_types, array $return_types, array &$issues, string $issue ): void {
		if ( ! $class->hasMethod( $name ) ) {
			$issues[] = $issue;
			return;
		}
		$method = $class->getMethod( $name );
		$return_type = self::type_name( $method->getReturnType(), $class );
		if ( ! $method->isPublic() || $method->isStatic() !== $static || $required !== $method->getNumberOfRequiredParameters() || $total !== $method->getNumberOfParameters() || $parameter_types !== self::parameter_types( $method, $class ) || ! in_array( $return_type, $return_types, true ) ) {
			$issues[] = $issue;
		}
	}

	/** @return list<string> */
	private static function parameter_types( \ReflectionFunctionAbstract $function, ?\ReflectionClass $context = null ): array {
		return array_map( static fn( \ReflectionParameter $parameter ): string => self::type_name( $parameter->getType(), $context ), $function->getParameters() );
	}

	private static function type_name( ?\ReflectionType $type, ?\ReflectionClass $context = null ): string {
		if ( null === $type ) {
			return '';
		}
		if ( $type instanceof \ReflectionNamedType ) {
			$name = self::resolve_named_type( $type->getName(), $context );
			return $type->allowsNull() && ! in_array( strtolower( $name ), [ 'mixed', 'null' ], true ) ? '?' . $name : $name;
		}
		if ( $type instanceof \ReflectionUnionType ) {
			$names = array_map(
				static function ( \ReflectionType $part ) use ( $context ): string {
					return $part instanceof \ReflectionNamedType
						? self::resolve_named_type( $part->getName(), $context )
						: ltrim( (string) $part, '\\?' );
				},
				$type->getTypes()
			);
			sort( $names );
			if ( 2 === count( $names ) && in_array( 'null', $names, true ) ) {
				return '?' . (string) ( 'null' === $names[0] ? $names[1] : $names[0] );
			}
			return implode( '|', $names );
		}
		return (string) $type;
	}

	private static function resolve_named_type( string $name, ?\ReflectionClass $context ): string {
		$name  = ltrim( $name, '\\' );
		$lower = strtolower( $name );
		if ( 'self' === $lower && $context instanceof \ReflectionClass ) {
			return $context->getName();
		}
		if ( 'parent' === $lower && $context instanceof \ReflectionClass ) {
			$parent = $context->getParentClass();
			return $parent instanceof \ReflectionClass ? $parent->getName() : $name;
		}
		return $name;
	}

	/** @param list<string> $issues */
	private static function public_semver_constant( \ReflectionClass $class, string $name, array &$issues ): string {
		if ( ! $class->hasConstant( $name ) ) {
			$issues[] = 'missing_or_invalid_version_constant';
			return '';
		}
		$constant = $class->getReflectionConstant( $name );
		$value = $class->getConstant( $name );
		$version = is_string( $value ) ? ltrim( $value, 'v' ) : '';
		if ( ! $constant instanceof \ReflectionClassConstant || ! $constant->isPublic() || ! self::is_semver( $version ) ) {
			$issues[] = 'missing_or_invalid_version_constant';
		}
		return $version;
	}

	private static function loaded_class_path( string $class, bool $loaded ): ?string {
		if ( ! $loaded ) {
			return null;
		}
		try {
			$file = ( new \ReflectionClass( $class ) )->getFileName();
		} catch ( \ReflectionException $error ) {
			unset( $error );
			return null;
		}
		return is_string( $file ) && '' !== $file ? self::normalize_path( $file ) : null;
	}

	/** @param list<array<string,mixed>> $packages @return array<string,mixed>|null */
	private static function package_for_path( string $path, array $packages ): ?array {
		foreach ( $packages as $package ) {
			if ( self::normalize_path( (string) $package['_path'] ) === $path ) {
				return $package;
			}
		}
		return null;
	}

	/** @param list<array{owner:string,version:string,state:string}> $details @return list<array{owner:string,version:string,state:string}> */
	private static function unique_owner_details( array $details ): array {
		$unique = [];
		foreach ( $details as $detail ) {
			$key = $detail['owner'] . '|' . $detail['version'] . '|' . $detail['state'];
			$unique[ $key ] = $detail;
		}
		ksort( $unique );
		return array_values( $unique );
	}

	/**
	 * Choose the runtime copy. Installed inventory is not a simultaneous runtime.
	 *
	 * @param list<string>              $runtime_paths
	 * @param list<array<string,mixed>> $packages
	 * @return array{state:string,path:?string,package:?array<string,mixed>}
	 */
	private static function resolve_selection( string $role, string $class, array $runtime_paths, array $packages, bool $loaded, ?string $loaded_path, bool $core_owned ): array {
		$canonical = [ 'adapter' => 'WP\\MCP\\Core\\McpAdapter', 'abilities_registry' => 'WP_Abilities_Registry', 'ability' => 'WP_Ability' ];
		if ( $core_owned && 'adapter' !== $role ) {
			return [ 'state' => 'selected', 'path' => $loaded_path, 'package' => null ];
		}

		if ( $loaded && is_string( $loaded_path ) && '' !== $loaded_path ) {
			$package = self::package_for_path( $loaded_path, $packages );
			$canonical_hit = ( $canonical[ $role ] ?? '' ) === ltrim( $class, '\\' );
			if ( $canonical_hit || null !== $package || in_array( $loaded_path, $runtime_paths, true ) ) {
				return [
					'state'   => 'selected',
					'path'    => $loaded_path,
					'package' => $package,
				];
			}
		}

		$deduped = self::dedupe_equivalent_package_paths( $runtime_paths, $packages );
		if ( count( $deduped ) > 1 ) {
			return [ 'state' => 'ambiguous', 'path' => null, 'package' => null ];
		}
		if ( 1 === count( $deduped ) ) {
			$path = $deduped[0];
			return [
				'state'   => 'selected',
				'path'    => $path,
				'package' => self::package_for_path( $path, $packages ),
			];
		}

		if ( [] === $packages ) {
			return [ 'state' => 'unavailable', 'path' => null, 'package' => null ];
		}

		$unique_packages = [];
		foreach ( $packages as $package ) {
			$key = (string) ( $package['name'] ?? '' ) . '@' . (string) ( $package['version'] ?? '' );
			if ( '@' === $key ) {
				$key = self::normalize_path( (string) ( $package['_path'] ?? '' ) );
			}
			$unique_packages[ $key ] = $package;
		}
		if ( 1 === count( $unique_packages ) ) {
			$package = array_values( $unique_packages )[0];
			return [
				'state'   => 'selected',
				'path'    => self::normalize_path( (string) $package['_path'] ),
				'package' => $package,
			];
		}
		if ( 1 === count( $packages ) ) {
			return [
				'state'   => 'selected',
				'path'    => self::normalize_path( (string) $packages[0]['_path'] ),
				'package' => $packages[0],
			];
		}

		return [ 'state' => 'ambiguous', 'path' => null, 'package' => null ];
	}

	/**
	 * @param array{state:string,path:?string,package:?array<string,mixed>} $selection
	 * @param list<array<string,mixed>>                                     $packages
	 * @return list<array<string,mixed>>
	 */
	private static function abi_packages( array $selection, array $packages ): array {
		if ( is_array( $selection['package'] ?? null ) ) {
			return [ $selection['package'] ];
		}
		if ( 1 === count( $packages ) ) {
			return $packages;
		}
		return [];
	}

	/**
	 * @param list<array<string,mixed>>  $packages
	 * @param array<string,mixed>|null   $selected_package
	 * @return list<array{owner:string,name:string,version:string}>
	 */
	private static function shadowed_candidates( array $packages, ?array $selected_package, ?string $selected_path ): array {
		$selected_path = is_string( $selected_path ) && '' !== $selected_path ? self::normalize_path( $selected_path ) : '';
		$selected_pkg_path = is_array( $selected_package ) ? self::normalize_path( (string) ( $selected_package['_path'] ?? '' ) ) : '';
		$shadowed = [];
		$seen = [];
		foreach ( $packages as $package ) {
			$path = self::normalize_path( (string) ( $package['_path'] ?? '' ) );
			if ( ( '' !== $selected_path && $path === $selected_path ) || ( '' !== $selected_pkg_path && $path === $selected_pkg_path ) ) {
				continue;
			}
			$row = [
				'owner'   => (string) ( $package['owner'] ?? '' ),
				'name'    => (string) ( $package['name'] ?? '' ),
				'version' => (string) ( $package['version'] ?? '' ),
			];
			$key = $row['owner'] . '|' . $row['name'] . '|' . $row['version'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$shadowed[] = $row;
		}
		return $shadowed;
	}

	/**
	 * Whether the canonical adapter class that is loaded comes from a copy other than Stonewright's own.
	 * Another plugin that bundles the adapter loads it first or wins the autoloader election, and the
	 * class it loaded is the runtime this request has.
	 */
	private static function is_foreign_runtime( string $class, bool $loaded, ?string $loaded_path ): bool {
		if ( ! $loaded || 'WP\\MCP\\Core\\McpAdapter' !== ltrim( $class, '\\' ) || ! is_string( $loaded_path ) || '' === $loaded_path ) {
			return false;
		}

		return $loaded_path !== self::normalize_path( dirname( __DIR__, 2 ) . '/vendor/wordpress/mcp-adapter/includes/Core/McpAdapter.php' );
	}

	/**
	 * What the administrator should know about an adapter that works, as machine-readable codes.
	 *
	 * @param array<string,mixed> $adapter
	 * @return list<array{code:string,owner:string,version:string}>
	 */
	private static function adapter_warnings( array $adapter ): array {
		if ( true !== ( $adapter['foreign_runtime'] ?? false ) ) {
			return [];
		}
		$owner   = (string) ( $adapter['selected_owner'] ?? '' );
		$version = (string) ( $adapter['selected_version'] ?? '' );
		$codes   = [ 'foreign_mcp_adapter' ];
		if ( '' !== $version && ! self::adapter_version_is_tested( $version ) ) {
			$codes[] = 'untested_mcp_adapter_version';
		}
		foreach ( (array) ( $adapter['abi']['warnings'] ?? [] ) as $code ) {
			if ( is_string( $code ) ) {
				$codes[] = $code;
			}
		}
		$warnings = [];
		foreach ( $codes as $code ) {
			$warnings[] = [ 'code' => $code, 'owner' => $owner, 'version' => $version ];
		}

		return $warnings;
	}

	/**
	 * The classes the adapter builds a server from must exist and be built for the call Stonewright
	 * makes. A copy that only loaded the adapter class itself first is served the rest by the autoloader
	 * from another copy; that mix is reported, because it works only while the two agree.
	 *
	 * @param array{status:string,issues:list<string>,version:string,warnings?:list<string>} $abi
	 */
	private static function inspect_foreign_family( array &$abi ): void {
		$version = (string) ( $abi['version'] ?? '' );
		if ( '' === $version || ! self::is_semver( $version ) || version_compare( $version, self::FOREIGN_ADAPTER_MIN_VERSION, '<' ) ) {
			return;
		}
		$adapter_file = self::loaded_class_path( 'WP\\MCP\\Core\\McpAdapter', class_exists( 'WP\\MCP\\Core\\McpAdapter', false ) );
		if ( ! is_string( $adapter_file ) || '' === $adapter_file ) {
			return;
		}
		$mcp_root    = self::normalize_path( dirname( $adapter_file, 3 ) );
		$schema_root = self::normalize_path( dirname( $mcp_root ) . '/php-mcp-schema' );
		$required    = [
			'WP\\MCP\\Core\\McpServer'                                                            => $mcp_root,
			'WP\\MCP\\Transport\\HttpTransport'                                                    => $mcp_root,
			'WP\\MCP\\Infrastructure\\ErrorHandling\\Contracts\\McpErrorHandlerInterface'           => $mcp_root,
			'WP\\MCP\\Infrastructure\\Observability\\Contracts\\McpObservabilityHandlerInterface'   => $mcp_root,
			'WP\\McpSchema\\Common\\McpConstants'                                                  => $schema_root,
		];
		$mixed = false;
		foreach ( $required as $symbol => $root ) {
			if ( ! class_exists( $symbol ) && ! interface_exists( $symbol ) ) {
				$abi['issues'][] = 'incoherent_adapter_family';
				$abi['status']   = 'incompatible';
				$abi['issues']   = array_values( array_unique( $abi['issues'] ) );
				return;
			}
			$file = self::loaded_class_path( $symbol, true );
			if ( ! is_string( $file ) || ! str_starts_with( $file, rtrim( $root, '/' ) . '/' ) ) {
				$mixed = true;
			}
		}
		$server_issues = [];
		self::require_exact_method(
			new \ReflectionClass( 'WP\\MCP\\Core\\McpServer' ),
			'__construct',
			false,
			9,
			13,
			[ 'string', 'string', 'string', 'string', 'string', 'string', 'array', '?string', '?string', 'array', 'array', 'array', '?callable' ],
			[ '' ],
			$server_issues,
			'incompatible_server_constructor'
		);
		if ( [] !== $server_issues ) {
			$abi['issues'] = array_values( array_unique( array_merge( $abi['issues'], $server_issues ) ) );
			$abi['status'] = 'incompatible';
			return;
		}
		if ( $mixed ) {
			$abi['warnings'] = [ 'mixed_adapter_family' ];
		}
	}

	/** @param array{status:string,issues:list<string>,version:string,warnings?:list<string>} $abi */
	private static function inspect_selected_family( string $class, array &$abi, bool $foreign = false ): void {
		if ( 'WP\\MCP\\Core\\McpAdapter' !== ltrim( $class, '\\' ) ) {
			return;
		}
		if ( $foreign ) {
			self::inspect_foreign_family( $abi );
			return;
		}
		$version = (string) ( $abi['version'] ?? '' );
		if ( '' === $version || ! self::is_semver( $version ) || version_compare( $version, '0.6.1', '<' ) ) {
			return;
		}
		if ( ! class_exists( $class, false ) ) {
			$abi['issues'][] = 'incoherent_adapter_family';
			$abi['status'] = 'incompatible';
			$abi['issues'] = array_values( array_unique( $abi['issues'] ) );
			return;
		}
		$adapter_file = self::loaded_class_path( $class, true );
		if ( ! is_string( $adapter_file ) || '' === $adapter_file ) {
			$abi['issues'][] = 'incoherent_adapter_family';
			$abi['status'] = 'incompatible';
			$abi['issues'] = array_values( array_unique( $abi['issues'] ) );
			return;
		}
		$mcp_root = self::normalize_path( dirname( $adapter_file, 3 ) );
		$schema_root = self::normalize_path( dirname( $mcp_root ) . '/php-mcp-schema' );
		$required = [
			'WP\\MCP\\Core\\McpServer' => $mcp_root,
			'WP\\MCP\\Transport\\HttpTransport' => $mcp_root,
			'WP\\MCP\\Infrastructure\\ErrorHandling\\Contracts\\McpErrorHandlerInterface' => $mcp_root,
			'WP\\MCP\\Infrastructure\\Observability\\Contracts\\McpObservabilityHandlerInterface' => $mcp_root,
			'WP\\McpSchema\\Common\\McpConstants' => $schema_root,
		];
		foreach ( $required as $symbol => $root ) {
			$exists = class_exists( $symbol ) || interface_exists( $symbol );
			$file = null;
			if ( $exists ) {
				try {
					$reflected = ( new \ReflectionClass( $symbol ) )->getFileName();
					$file = is_string( $reflected ) && '' !== $reflected ? self::normalize_path( $reflected ) : null;
				} catch ( \ReflectionException $error ) {
					unset( $error );
				}
			}
			$prefix = rtrim( $root, '/' ) . '/';
			if ( ! $exists || ! is_string( $file ) || ! str_starts_with( $file, $prefix ) ) {
				$abi['issues'][] = 'incoherent_adapter_family';
				$abi['status'] = 'incompatible';
				$abi['issues'] = array_values( array_unique( $abi['issues'] ) );
				return;
			}
		}
	}

	/**
	 * Two plugin copies of the same official package version are not competing runtimes.
	 *
	 * @param list<string>              $paths
	 * @param list<array<string,mixed>> $packages
	 * @return list<string>
	 */
	private static function dedupe_equivalent_package_paths( array $paths, array $packages ): array {
		$seen   = [];
		$result = [];
		foreach ( $paths as $path ) {
			$package = self::package_for_path( $path, $packages );
			$key     = ( null !== $package && '' !== (string) ( $package['name'] ?? '' ) && '' !== (string) ( $package['version'] ?? '' ) )
				? (string) $package['name'] . '@' . (string) $package['version']
				: $path;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$result[]     = $path;
		}
		return $result;
	}

	/** @param list<array<string,mixed>> $packages */
	private static function package_version( array $packages ): string {
		$active = array_values( array_filter( $packages, static fn( array $package ): bool => true !== ( $package['guarded_fallback'] ?? false ) || ! self::core_abilities_available() ) );
		$versions = array_values( array_unique( array_filter( array_map( static fn( array $package ): string => (string) ( $package['version'] ?? '' ), $active ) ) ) );
		return 1 === count( $versions ) ? $versions[0] : '';
	}

	/** @param list<string> $paths */
	private static function contains_core_path( array $paths ): bool {
		foreach ( $paths as $path ) {
			if ( 'wordpress-core' === self::owner( $path ) ) {
				return true;
			}
		}
		return false;
	}

	private static function core_abilities_available(): bool {
		$version = self::core_version();
		return self::is_semver( $version ) && version_compare( $version, '6.9.0', '>=' );
	}

	private static function core_version(): string {
		$version = $GLOBALS['wp_version'] ?? '';
		$version = is_string( $version ) ? ltrim( $version, 'v' ) : '';
		if ( preg_match( '/^(\d+)\.(\d+)(-[0-9A-Za-z.-]+)?$/', $version, $matches ) ) {
			return $matches[1] . '.' . $matches[2] . '.0' . ( $matches[3] ?? '' );
		}
		return $version;
	}

	private static function guarded_fallback( string $root, string $role ): bool {
		if ( 'adapter' === $role ) {
			return false;
		}
		$bootstrap = $root . '/vendor/wordpress/abilities-api/includes/bootstrap.php';
		if ( ! is_file( $bootstrap ) ) {
			return false;
		}
		$source = (string) file_get_contents( $bootstrap );
		return str_contains( $source, "class_exists( 'WP_Ability'" ) && str_contains( $source, "class_exists( 'WP_Abilities_Registry'" );
	}

	/** @param list<string> $roots @return list<array<string,mixed>> */
	private static function manifest_candidates( string $role, array $roots ): array {
		$package_name = 'adapter' === $role ? 'wordpress/mcp-adapter' : 'wordpress/abilities-api';
		$relative = match ( $role ) {
			'adapter' => 'vendor/wordpress/mcp-adapter/includes/Core/McpAdapter.php',
			'abilities_registry' => 'vendor/wordpress/abilities-api/includes/abilities-api/class-wp-abilities-registry.php',
			default => 'vendor/wordpress/abilities-api/includes/abilities-api/class-wp-ability.php',
		};
		$result = [];
		foreach ( $roots as $root ) {
			$root = rtrim( self::normalize_path( $root ), '/' );
			$manifest = $root . '/vendor/composer/installed.json';
			$candidate = $root . '/' . $relative;
			if ( ! is_file( $manifest ) || ! is_file( $candidate ) ) {
				continue;
			}
			$decoded = json_decode( (string) file_get_contents( $manifest ), true );
			$rows = is_array( $decoded['packages'] ?? null ) ? $decoded['packages'] : ( is_array( $decoded ) ? $decoded : [] );
			foreach ( $rows as $package ) {
				if ( ! is_array( $package ) || $package_name !== ( $package['name'] ?? null ) ) {
					continue;
				}
				$result[] = [
					'_path'            => $candidate,
					'owner'            => 'plugin:' . sanitize_key( basename( $root ) ),
					'name'             => $package_name,
					'version'          => ltrim( (string) ( $package['version'] ?? '' ), 'v' ),
					'jetpack_manifest' => 'adapter' !== $role || self::jetpack_manifest_maps_adapter( $root ),
					'guarded_fallback' => self::guarded_fallback( $root, $role ),
				];
			}
		}
		return $result;
	}

	private static function jetpack_manifest_maps_adapter( string $root ): bool {
		$composer_dir = $root . '/vendor/composer/';
		$adapter_root = $root . '/vendor/wordpress/mcp-adapter/includes';
		if ( self::manifest_maps_exact_target( $composer_dir . 'jetpack_autoload_psr4.php', 'WP\\MCP\\', $adapter_root ) ) {
			return true;
		}
		return self::manifest_maps_exact_target(
			$composer_dir . 'jetpack_autoload_classmap.php',
			'WP\\MCP\\Core\\McpAdapter',
			$adapter_root . '/Core/McpAdapter.php'
		);
	}

	/** Parses the generated Jetpack manifest grammar without evaluating PHP. */
	private static function manifest_maps_exact_target( string $path, string $expected_key, string $expected_target ): bool {
		if ( ! is_file( $path ) ) {
			return false;
		}
		$source = file_get_contents( $path );
		if ( ! is_string( $source ) ) {
			return false;
		}
		try {
			$tokens = token_get_all( $source, TOKEN_PARSE );
		} catch ( \Throwable ) {
			return false;
		}
		$tokens = array_values(
			array_filter(
				$tokens,
				static fn( $token ): bool => ! is_array( $token ) || ! in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true )
			)
		);
		$index = 0;
		if ( ! self::manifest_token_is( $tokens, $index, T_OPEN_TAG ) ) {
			return false;
		}
		++$index;

		$path_variables = [];
		$manifest_dir   = dirname( self::normalize_path( $path ) );
		while ( self::manifest_token_is( $tokens, $index, T_VARIABLE ) ) {
			if ( ! self::consume_manifest_path_assignment( $tokens, $index, $path_variables, $manifest_dir ) ) {
				return false;
			}
		}
		if ( ! self::manifest_token_is( $tokens, $index, T_RETURN ) ) {
			return false;
		}
		++$index;

		$has_key        = false;
		$target_matches = false;
		if ( ! self::consume_static_manifest_array( $tokens, $index, $path_variables, $expected_key, true, $has_key, self::normalize_path( $expected_target ), $manifest_dir, $target_matches ) ) {
			return false;
		}
		if ( ! self::manifest_token_is( $tokens, $index, ';' ) ) {
			return false;
		}
		++$index;
		return $has_key && $target_matches && count( $tokens ) === $index;
	}

	/**
	 * @param list<array{int,string,int}|string> $tokens
	 * @param int|string                         $expected
	 */
	private static function manifest_token_is( array $tokens, int $index, int|string $expected ): bool {
		if ( ! isset( $tokens[ $index ] ) ) {
			return false;
		}
		$token = $tokens[ $index ];
		return is_int( $expected ) ? is_array( $token ) && $expected === $token[0] : $expected === $token;
	}

	/**
	 * @param list<array{int,string,int}|string> $tokens
	 * @param array<string,string>               $path_variables
	 */
	private static function consume_manifest_path_assignment( array $tokens, int &$index, array &$path_variables, string $manifest_dir ): bool {
		$variable = $tokens[ $index ] ?? null;
		if ( ! is_array( $variable ) || T_VARIABLE !== $variable[0] || isset( $path_variables[ $variable[1] ] ) ) {
			return false;
		}
		++$index;
		if ( ! self::manifest_token_is( $tokens, $index, '=' ) ) {
			return false;
		}
		++$index;
		$dirname = $tokens[ $index ] ?? null;
		if ( ! is_array( $dirname ) || T_STRING !== $dirname[0] || 'dirname' !== strtolower( $dirname[1] ) ) {
			return false;
		}
		++$index;
		if ( ! self::manifest_token_is( $tokens, $index, '(' ) ) {
			return false;
		}
		++$index;
		$argument = $tokens[ $index ] ?? null;
		if ( ! is_array( $argument ) ) {
			return false;
		}
		if ( T_DIR === $argument[0] ) {
			$argument_path = $manifest_dir;
		} elseif ( T_VARIABLE === $argument[0] && isset( $path_variables[ $argument[1] ] ) ) {
			$argument_path = $path_variables[ $argument[1] ];
		} else {
			return false;
		}
		++$index;
		if ( ! self::manifest_token_is( $tokens, $index, ')' ) ) {
			return false;
		}
		++$index;
		if ( ! self::manifest_token_is( $tokens, $index, ';' ) ) {
			return false;
		}
		++$index;
		$path_variables[ $variable[1] ] = self::normalize_path( dirname( $argument_path ) );
		return true;
	}

	/**
	 * @param list<array{int,string,int}|string> $tokens
	 * @param array<string,string>               $path_variables
	 */
	private static function consume_static_manifest_array(
		array $tokens,
		int &$index,
		array $path_variables,
		?string $expected_key,
		bool $require_keys,
		bool &$has_key,
		?string $expected_target,
		?string $manifest_dir,
		bool &$target_matches
	): bool {
		if ( self::manifest_token_is( $tokens, $index, T_ARRAY ) ) {
			++$index;
			if ( ! self::manifest_token_is( $tokens, $index, '(' ) ) {
				return false;
			}
			$closing = ')';
		} elseif ( self::manifest_token_is( $tokens, $index, '[' ) ) {
			$closing = ']';
		} else {
			return false;
		}
		++$index;

		if ( self::manifest_token_is( $tokens, $index, $closing ) ) {
			++$index;
			return true;
		}

		while ( isset( $tokens[ $index ] ) ) {
			$key = null;
			$token = $tokens[ $index ];
			// Top-level mappings require literal keys; nested path lists may be unkeyed.
			if ( is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] && self::manifest_token_is( $tokens, $index + 1, T_DOUBLE_ARROW ) ) {
				$key = $token[1];
				$index += 2;
			} elseif ( $require_keys ) {
				return false;
			}

			$key_matches = null !== $key && null !== $expected_key && self::manifest_literal_matches_key( $key, $expected_key );
			if ( $key_matches && $has_key ) {
				return false;
			}
			if ( $key_matches && null !== $expected_target && null !== $manifest_dir ) {
				if ( ! self::consume_expected_manifest_mapping( $tokens, $index, $path_variables, $expected_target, $manifest_dir, $target_matches ) ) {
					return false;
				}
				$has_key = true;
			} elseif ( ! self::consume_static_manifest_value( $tokens, $index, $path_variables, $has_key, $target_matches ) ) {
				return false;
			}
			if ( self::manifest_token_is( $tokens, $index, $closing ) ) {
				++$index;
				return true;
			}
			if ( ! self::manifest_token_is( $tokens, $index, ',' ) ) {
				return false;
			}
			++$index;
			if ( self::manifest_token_is( $tokens, $index, $closing ) ) {
				++$index;
				return true;
			}
		}
		return false;
	}

	/**
	 * @param list<array{int,string,int}|string> $tokens
	 * @param array<string,string>               $path_variables
	 */
	private static function consume_expected_manifest_mapping(
		array $tokens,
		int &$index,
		array $path_variables,
		string $expected_target,
		string $manifest_dir,
		bool &$target_matches
	): bool {
		if ( self::manifest_token_is( $tokens, $index, T_ARRAY ) ) {
			++$index;
			if ( ! self::manifest_token_is( $tokens, $index, '(' ) ) {
				return false;
			}
			$closing = ')';
		} elseif ( self::manifest_token_is( $tokens, $index, '[' ) ) {
			$closing = ']';
		} else {
			return false;
		}
		++$index;

		$path_seen = false;
		while ( isset( $tokens[ $index ] ) && ! self::manifest_token_is( $tokens, $index, $closing ) ) {
			$key = $tokens[ $index ] ?? null;
			if ( ! is_array( $key ) || T_CONSTANT_ENCAPSED_STRING !== $key[0] || ! self::manifest_token_is( $tokens, $index + 1, T_DOUBLE_ARROW ) ) {
				return false;
			}
			$key_name = self::manifest_literal_value( $key[1] );
			if ( null === $key_name ) {
				return false;
			}
			$index += 2;

			if ( 'path' === $key_name ) {
				if ( $path_seen ) {
					return false;
				}
				$paths = [];
				if ( ! self::consume_manifest_path_value( $tokens, $index, $path_variables, $manifest_dir, $paths ) ) {
					return false;
				}
				$path_seen = true;
				foreach ( $paths as $mapped_path ) {
					if ( self::resolve_manifest_path( $mapped_path, $manifest_dir ) === $expected_target ) {
						$target_matches = true;
					}
				}
			} else {
				$nested_has_key = false;
				if ( ! self::consume_static_manifest_value( $tokens, $index, $path_variables, $nested_has_key, $target_matches ) ) {
					return false;
				}
			}

			if ( self::manifest_token_is( $tokens, $index, $closing ) ) {
				break;
			}
			if ( ! self::manifest_token_is( $tokens, $index, ',' ) ) {
				return false;
			}
			++$index;
		}
		if ( ! self::manifest_token_is( $tokens, $index, $closing ) ) {
			return false;
		}
		++$index;
		return $path_seen;
	}

	/**
	 * @param list<array{int,string,int}|string> $tokens
	 * @param array<string,string>               $path_variables
	 * @param list<string>                       $paths
	 */
	private static function consume_manifest_path_value( array $tokens, int &$index, array $path_variables, string $manifest_dir, array &$paths ): bool {
		if ( self::manifest_token_is( $tokens, $index, T_ARRAY ) ) {
			++$index;
			if ( ! self::manifest_token_is( $tokens, $index, '(' ) ) {
				return false;
			}
			$closing = ')';
		} elseif ( self::manifest_token_is( $tokens, $index, '[' ) ) {
			$closing = ']';
		} else {
			$path = null;
			if ( ! self::consume_manifest_path_expression( $tokens, $index, $path_variables, $manifest_dir, $path ) ) {
				return false;
			}
			$paths[] = $path;
			return true;
		}
		++$index;

		while ( isset( $tokens[ $index ] ) && ! self::manifest_token_is( $tokens, $index, $closing ) ) {
			$path = null;
			if ( ! self::consume_manifest_path_expression( $tokens, $index, $path_variables, $manifest_dir, $path ) ) {
				return false;
			}
			$paths[] = $path;
			if ( self::manifest_token_is( $tokens, $index, $closing ) ) {
				break;
			}
			if ( ! self::manifest_token_is( $tokens, $index, ',' ) ) {
				return false;
			}
			++$index;
		}
		if ( ! self::manifest_token_is( $tokens, $index, $closing ) ) {
			return false;
		}
		++$index;
		return true;
	}

	/**
	 * @param list<array{int,string,int}|string> $tokens
	 * @param array<string,string>               $path_variables
	 */
	private static function consume_manifest_path_expression( array $tokens, int &$index, array $path_variables, string $manifest_dir, ?string &$path ): bool {
		$path = self::consume_manifest_path_scalar( $tokens, $index, $path_variables, $manifest_dir );
		if ( null === $path ) {
			return false;
		}
		while ( self::manifest_token_is( $tokens, $index, '.' ) ) {
			++$index;
			$part = self::consume_manifest_path_scalar( $tokens, $index, $path_variables, $manifest_dir );
			if ( null === $part ) {
				return false;
			}
			$path .= $part;
		}
		return true;
	}

	/**
	 * @param list<array{int,string,int}|string> $tokens
	 * @param array<string,string>               $path_variables
	 */
	private static function consume_manifest_path_scalar( array $tokens, int &$index, array $path_variables, string $manifest_dir ): ?string {
		$token = $tokens[ $index ] ?? null;
		if ( ! is_array( $token ) ) {
			return null;
		}
		if ( T_CONSTANT_ENCAPSED_STRING === $token[0] ) {
			++$index;
			return self::manifest_literal_value( $token[1] );
		}
		if ( T_VARIABLE === $token[0] && isset( $path_variables[ $token[1] ] ) ) {
			++$index;
			return $path_variables[ $token[1] ];
		}
		if ( T_DIR === $token[0] ) {
			++$index;
			return $manifest_dir;
		}
		return null;
	}

	private static function resolve_manifest_path( string $path, string $manifest_dir ): string {
		$is_absolute = str_starts_with( $path, '/' ) || 1 === preg_match( '/^[A-Za-z]:[\\\\\/]/', $path );
		return self::normalize_path( $is_absolute ? $path : $manifest_dir . '/' . $path );
	}

	/**
	 * @param list<array{int,string,int}|string> $tokens
	 * @param array<string,string>               $path_variables
	 */
	private static function consume_static_manifest_value( array $tokens, int &$index, array $path_variables, bool &$has_key, bool &$target_matches ): bool {
		if ( self::manifest_token_is( $tokens, $index, T_ARRAY ) || self::manifest_token_is( $tokens, $index, '[' ) ) {
			return self::consume_static_manifest_array( $tokens, $index, $path_variables, null, false, $has_key, null, null, $target_matches );
		}
		if ( ! self::consume_static_manifest_scalar( $tokens, $index, $path_variables ) ) {
			return false;
		}
		while ( self::manifest_token_is( $tokens, $index, '.' ) ) {
			++$index;
			if ( ! self::consume_static_manifest_scalar( $tokens, $index, $path_variables ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param list<array{int,string,int}|string> $tokens
	 * @param array<string,string>               $path_variables
	 */
	private static function consume_static_manifest_scalar( array $tokens, int &$index, array $path_variables ): bool {
		$token = $tokens[ $index ] ?? null;
		if ( ! is_array( $token ) ) {
			return false;
		}
		if ( in_array( $token[0], [ T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER ], true ) ) {
			++$index;
			return true;
		}
		if ( T_VARIABLE === $token[0] && isset( $path_variables[ $token[1] ] ) ) {
			++$index;
			return true;
		}
		if ( T_STRING === $token[0] && in_array( strtolower( $token[1] ), [ 'false', 'null', 'true' ], true ) ) {
			++$index;
			return true;
		}
		return false;
	}

	private static function manifest_literal_matches_key( string $literal, string $expected_key ): bool {
		return self::manifest_literal_value( $literal ) === $expected_key;
	}

	private static function manifest_literal_value( string $literal ): ?string {
		if ( strlen( $literal ) < 2 || $literal[0] !== $literal[ strlen( $literal ) - 1 ] ) {
			return null;
		}
		$quote = $literal[0];
		$body  = substr( $literal, 1, -1 );
		if ( "'" === $quote ) {
			return str_replace( [ '\\\\', "\\'" ], [ '\\', "'" ], $body );
		}
		return '"' === $quote ? stripcslashes( $body ) : null;
	}

	/** @return list<string> */
	private static function default_package_roots(): array {
		$roots = [ dirname( __DIR__, 2 ) ];
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			return array_values( array_unique( array_map( [ self::class, 'normalize_path' ], $roots ) ) );
		}
		$active = function_exists( 'get_option' ) ? get_option( 'active_plugins', [] ) : [];
		$active = is_array( $active ) ? $active : [];
		if ( function_exists( 'get_site_option' ) ) {
			$network = get_site_option( 'active_sitewide_plugins', [] );
			if ( is_array( $network ) ) {
				$active = array_merge( $active, array_keys( $network ) );
			}
		}
		$plugin_dir = rtrim( self::normalize_path( (string) constant( 'WP_PLUGIN_DIR' ) ), '/' );
		foreach ( array_unique( array_filter( $active, 'is_string' ) ) as $plugin_file ) {
			$main_file = self::normalize_path( $plugin_dir . '/' . ltrim( $plugin_file, '/' ) );
			if ( ! str_starts_with( $main_file . '/', $plugin_dir . '/' ) ) {
				continue;
			}
			$roots[] = dirname( $main_file );
		}
		return array_values( array_unique( array_map( [ self::class, 'normalize_path' ], $roots ) ) );
	}

	private static function is_semver( string $version ): bool {
		return 1 === preg_match( '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/', $version );
	}

	private static function normalize_path( string $path ): string {
		$real = realpath( $path );
		return wp_normalize_path( false === $real ? $path : $real );
	}

	private static function owner( string $path ): string {
		if ( preg_match( '#/wp-includes/abilities-api/#i', $path ) ) {
			return 'wordpress-core';
		}
		if ( preg_match( '#/wp-content/plugins/([^/]+)/#i', $path, $matches ) ) {
			return 'plugin:' . sanitize_key( (string) $matches[1] );
		}
		if ( preg_match( '#/wp-content/mu-plugins/([^/]+)/#i', $path, $matches ) ) {
			return 'mu-plugin:' . sanitize_key( (string) $matches[1] );
		}
		if ( preg_match( '#/wp-content/themes/([^/]+)/#i', $path, $matches ) ) {
			return 'theme:' . sanitize_key( (string) $matches[1] );
		}
		if ( preg_match( '#/vendor/([^/]+/[^/]+)/#i', $path, $matches ) ) {
			return 'package:' . strtolower( (string) $matches[1] );
		}
		return 'runtime:' . sanitize_key( pathinfo( $path, PATHINFO_FILENAME ) );
	}
}
