<?php
declare( strict_types=1 );

namespace Stonewright\WpMcp\Admin;

use Stonewright\WpMcp\Admin\Diagnostics\AbilitiesState;
use Stonewright\WpMcp\Admin\Diagnostics\ApplicationPasswordsState;
use Stonewright\WpMcp\Admin\Diagnostics\DiagnosticCheck;
use Stonewright\WpMcp\Admin\Diagnostics\DiagnosticGraph;
use Stonewright\WpMcp\Authorization\WordPress\AuthorizationLifecycle;
use Stonewright\WpMcp\Authorization\WordPress\ClientDocumentRefusals;
use Stonewright\WpMcp\Authorization\WordPress\HttpSurface;
use Stonewright\WpMcp\Companion\CompanionContract;
use Stonewright\WpMcp\Core\AbilityRegistry;
use Stonewright\WpMcp\Core\LiveAbilities;
use Stonewright\WpMcp\Core\McpAbilitiesCompatibilityPreflight;
use Stonewright\WpMcp\Core\McpRegistrationState;
use Stonewright\WpMcp\Core\McpRuntimeStatus;
use Stonewright\WpMcp\Core\ServerRegistration;
use Stonewright\WpMcp\Security\AuditLog;
use Stonewright\WpMcp\Security\DomainLock;
use Stonewright\WpMcp\Support\TokenSurfaceBudgets;

/**
 * Produces a compact, side-effect-free setup report for the configuration UI.
 */
final class SetupDiagnostics {

	public const METHODS = [ 'oauth-http', 'application-password-stdio', 'stdio', 'not-sure' ];

	/**
	 * @param array{probe?:bool,loopback?:callable,mode?:string,method?:string,http?:callable,rest_routes?:array<string,mixed>,endpoint?:string} $args
	 * @return array{
	 *   ready: bool,
	 *   method: string,
	 *   counts: array{problem: int, warning: int, info: int, ok: int, skipped: int},
	 *   checks: list<array<string, mixed>>,
	 *   versions: array<string, string|int>,
	 *   mode: string
	 * }
	 */
	public static function report( array $args = [] ): array {
		$method = self::resolve_method( $args );
		$ability_state = AbilitiesState::current();
		$https         = is_ssl() || str_starts_with( (string) get_site_url(), 'https://' );
		$app_state     = ApplicationPasswordsState::inspect();
		$app_passwords = $app_state['available'];
		$endpoint      = is_string( $args['endpoint'] ?? null ) && '' !== (string) $args['endpoint']
			? (string) $args['endpoint']
			: ConnectClientConfig::mcp_endpoint_url();
		$tool_count    = LiveAbilities::exposed_count();
		$surface       = AbilityRegistry::mcp_surface();
		$oauth_site    = HttpSurface::site();
		$oauth_allowed = $oauth_site->transport_allowed();
		$oauth_endpoint = $oauth_site->resource();
		$oauth_discovery = $oauth_site->protected_resource_metadata_url();
		$stdio         = in_array( $method, [ 'application-password-stdio', 'stdio' ], true );
		$probe         = (bool) ( $args['probe'] ?? false );
		$oauth_probe   = $probe && 'oauth-http' === $method;
		$loopback_cb   = $args['loopback'] ?? null;
		$scope         = $method;

		$transport_summary = $https
			? __( 'HTTPS active.', 'stonewright' )
			: __( 'Running over HTTP. Fine for local and LAN sites; HTTPS is recommended when connecting from outside your network.', 'stonewright' );

		$surface_ok    = in_array( $surface, [ 'bootstrap', 'essential', 'full' ], true );
		$surface_view  = AbilityRegistry::surface_session_view();
		$surface_summary = $surface_view['widened']
			? sprintf(
				/* translators: 1: configured MCP surface, 2: configured tool count, 3: live session profile, 4: session tool count */
				__( 'Configured: %1$s (%2$d) · Active session: %3$s (%4$d)', 'stonewright' ),
				$surface_view['configured'],
				$surface_view['configured_count'],
				(string) $surface_view['session_profile'],
				(int) $surface_view['session_count']
			)
			: sprintf(
				/* translators: 1: MCP surface, 2: tool count */
				__( 'Profile %1$s with %2$d tools exposed.', 'stonewright' ),
				$surface,
				$tool_count
			);

		// The registration outcome is read once, after the REST server has been started in this request.
		$registration        = null;
		$registration_report = static function () use ( &$registration, $args ): array {
			if ( null === $registration ) {
				self::boot_rest_server( $args );
				$registration = isset( $args['registration'] ) && is_array( $args['registration'] ) ? $args['registration'] : McpRegistrationState::report();
			}

			return $registration;
		};

		$graph = new DiagnosticGraph();
		$graph->add(
			'domain_lock',
			[],
			static fn() => self::domain_lock_check( $scope ),
			__( 'Domain lock', 'stonewright' )
		);
		$graph->add(
			'plugin',
			[ 'domain_lock' ],
			static fn() => self::pass_or_problem(
				'plugin',
				$ability_state['effective'],
				__( 'Stonewright abilities', 'stonewright' ),
				$ability_state['summary'],
				$scope,
				$ability_state['remedy']
			),
			__( 'Stonewright abilities', 'stonewright' )
		);
		$graph->add(
			'endpoint',
			[],
			static fn() => DiagnosticCheck::info(
				'endpoint',
				__( 'MCP endpoint configured', 'stonewright' ),
				'' !== $endpoint ? $endpoint : __( 'No MCP endpoint URL is configured.', 'stonewright' ),
				[],
				$scope
			),
			__( 'MCP endpoint configured', 'stonewright' )
		);
		$graph->add(
			'mcp_runtime',
			[ 'plugin' ],
			static fn() => self::mcp_runtime_check( $scope ),
			__( 'MCP runtime', 'stonewright' )
		);
		$graph->add(
			'mcp_server_registration',
			[ 'mcp_runtime' ],
			static fn() => self::mcp_registration_check( ServerRegistration::SERVER_ID, $scope, $registration_report() ),
			__( 'MCP server registration', 'stonewright' )
		);
		$graph->add(
			'mcp_oauth_registration',
			[ 'mcp_runtime' ],
			static fn() => self::mcp_registration_check( ServerRegistration::OAUTH_SERVER_ID, $scope, $registration_report() ),
			__( 'OAuth MCP server registration', 'stonewright' )
		);
		$graph->add(
			'mcp_route',
			[ 'endpoint', 'mcp_server_registration' ],
			static fn() => self::mcp_route_check( '/mcp/stonewright', $endpoint, $scope, $args ),
			__( 'Canonical MCP route', 'stonewright' )
		);
		$graph->add(
			'mcp_route_oauth',
			[ 'endpoint', 'mcp_oauth_registration' ],
			static fn() => self::mcp_route_check( '/mcp/stonewright-oauth', $endpoint, $scope, $args ),
			__( 'OAuth MCP route', 'stonewright' )
		);
		$graph->add(
			'connection',
			[ 'plugin', 'mcp_runtime' ],
			static fn() => DiagnosticCheck::info(
				'connection',
				__( 'Connection', 'stonewright' ),
				__( 'Configuration was verified; the connection has not been tested.', 'stonewright' ),
				[],
				$scope
			),
			__( 'Connection', 'stonewright' )
		);
		$graph->add(
			'transport',
			[],
			static fn() => $https
				? DiagnosticCheck::ok( 'transport', __( 'Connection transport', 'stonewright' ), $transport_summary, [], $scope )
				: DiagnosticCheck::info( 'transport', __( 'Connection transport', 'stonewright' ), $transport_summary, [], $scope ),
			__( 'Connection transport', 'stonewright' )
		);
		$graph->add(
			'application_passwords',
			[],
			static fn() => self::pass_or_problem(
				'application_passwords',
				$app_passwords,
				__( 'Application Passwords', 'stonewright' ),
				$app_state['summary'],
				$scope,
				$app_state['remedy']
			),
			__( 'Application Passwords', 'stonewright' )
		);
		$graph->add(
			'tool_surface',
			[ 'plugin' ],
			static fn() => self::pass_or_problem(
				'tool_surface',
				$surface_ok,
				__( 'Tool surface', 'stonewright' ),
				$surface_summary,
				$scope,
				__( 'Choose Essential or Full as the MCP tool surface in Setup, under Settings.', 'stonewright' )
			),
			__( 'Tool surface', 'stonewright' )
		);
		$graph->add(
			'tool_budget',
			[ 'plugin' ],
			static fn() => self::compact_tool_surface_check( $surface, $tool_count, $scope ),
			__( 'Compact tool surface', 'stonewright' )
		);
		$graph->add(
			'oauth_transport',
			[],
			static fn() => self::pass_or_problem(
				'oauth_transport',
				$oauth_allowed,
				__( 'OAuth transport', 'stonewright' ),
				$oauth_allowed
					? __( 'HTTPS or an explicit local WordPress environment is active.', 'stonewright' )
					: __( 'OAuth is disabled on public plain HTTP sites.', 'stonewright' ),
				$scope,
				__( 'Serve the site over HTTPS, or mark a local site with WP_ENVIRONMENT_TYPE set to local.', 'stonewright' )
			),
			__( 'OAuth transport', 'stonewright' )
		);
		$graph->add(
			'oauth_endpoint',
			[ 'oauth_transport' ],
			static fn() => self::pass_or_problem(
				'oauth_endpoint',
				'' !== $oauth_endpoint,
				__( 'OAuth MCP endpoint', 'stonewright' ),
				'' !== $oauth_endpoint ? $oauth_endpoint : __( 'The OAuth MCP endpoint could not be resolved.', 'stonewright' ),
				$scope,
				__( 'Check that WordPress REST is reachable and the site URL is set.', 'stonewright' )
			),
			__( 'OAuth MCP endpoint', 'stonewright' )
		);
		$graph->add(
			'oauth_discovery',
			[ 'oauth_endpoint' ],
			static fn() => self::pass_or_problem(
				'oauth_discovery',
				'' !== $oauth_discovery,
				__( 'OAuth discovery', 'stonewright' ),
				'' !== $oauth_discovery ? $oauth_discovery : __( 'The OAuth discovery address could not be resolved.', 'stonewright' ),
				$scope,
				__( 'Check that WordPress REST is reachable and the site URL is set.', 'stonewright' )
			),
			__( 'OAuth discovery', 'stonewright' )
		);
		$graph->add(
			'oauth_client_documents',
			[ 'oauth_endpoint' ],
			static fn() => self::oauth_client_documents_check( $scope ),
			__( 'OAuth client metadata documents', 'stonewright' )
		);

		$probe_holder = [ 'result' => null ];
		if ( $oauth_probe ) {
			$graph->add(
				'connection_probe',
				[ 'endpoint' ],
				static function () use ( &$probe_holder, $loopback_cb, $scope ) {
					$probe_result = is_callable( $loopback_cb ) ? $loopback_cb() : McpLoopbackSelfTest::run();
					$probe_result = is_array( $probe_result ) ? $probe_result : [];
					$probe_holder['result'] = $probe_result;
					$probe_ok = true === ( $probe_result['ok'] ?? false );
					$checked_at = gmdate( 'c' );
					$summary  = $probe_ok
						? __( 'Live MCP loopback passed (initialize, tools/list, task-start).', 'stonewright' )
						: self::probe_failure_detail( $probe_result );
					if ( $probe_ok ) {
						return DiagnosticCheck::ok(
							'connection_probe',
							__( 'MCP connection probe', 'stonewright' ),
							$summary,
							[
								'checked_at' => $checked_at,
								'handshake'  => 'passed',
							],
							$scope
						);
					}
					return DiagnosticCheck::problem(
						'connection_probe',
						__( 'MCP connection probe', 'stonewright' ),
						$summary,
						self::probe_remedy( $probe_result ),
						$scope,
						[ 'checked_at' => $checked_at, 'handshake' => 'failed' ]
					);
				},
				__( 'MCP connection probe', 'stonewright' )
			);
			$graph->add(
				'waf',
				[ 'endpoint' ],
				static function () use ( &$probe_holder, $scope ) {
					$probe_result = is_array( $probe_holder['result'] ?? null ) ? $probe_holder['result'] : [];
					$waf_hit      = self::waf_blocked( $probe_result );
					$summary      = $waf_hit
						? __( 'The MCP endpoint returned HTTP 403 or 406, which often means a firewall or WAF blocked the loopback.', 'stonewright' )
						: __( 'No 403/406 block observed on the MCP loopback.', 'stonewright' );
					return self::pass_or_problem( 'waf', ! $waf_hit, __( 'WAF-ish blocks', 'stonewright' ), $summary, $scope, __( 'Ask the host to allow requests to the /wp-json/mcp/ path, then run diagnostics again.', 'stonewright' ) );
				},
				__( 'WAF-ish blocks', 'stonewright' )
			);
			$graph->add(
				'bot_filter',
				[ 'endpoint' ],
				static fn() => self::bot_filter_check( $args, $endpoint, $scope ),
				__( 'Bot / WAF user-agent filter', 'stonewright' )
			);
			$graph->add(
				'oauth_challenge',
				[ 'oauth_endpoint', 'plugin' ],
				static fn() => self::oauth_challenge_check( $args, $oauth_endpoint, $scope ),
				__( 'OAuth challenge', 'stonewright' )
			);
			$graph->add(
				'oauth_registration',
				[ 'oauth_discovery', 'plugin' ],
				static fn() => self::oauth_registration_check( $args, $scope ),
				__( 'OAuth dynamic registration', 'stonewright' )
			);
		} elseif ( $probe && $stdio ) {
			$reason = __( 'Skipped: remote HTTP probes are not used for this connection method.', 'stonewright' );
			$graph->add( 'connection_probe', [], static fn() => DiagnosticCheck::skipped( 'connection_probe', __( 'MCP connection probe', 'stonewright' ), $reason, [], $scope ) );
			$graph->add( 'waf', [], static fn() => DiagnosticCheck::skipped( 'waf', __( 'WAF-ish blocks', 'stonewright' ), $reason, [], $scope ) );
			$graph->add( 'bot_filter', [], static fn() => DiagnosticCheck::skipped( 'bot_filter', __( 'Bot / WAF user-agent filter', 'stonewright' ), $reason, [], $scope ) );
			$graph->add( 'oauth_registration', [], static fn() => DiagnosticCheck::skipped( 'oauth_registration', __( 'OAuth dynamic registration', 'stonewright' ), $reason, [], $scope ) );
			$companion_url = trim( (string) get_option( 'stonewright_companion_url', '' ) );
			$graph->add(
				'companion_url',
				[],
				static function () use ( $companion_url, $scope ) {
					if ( '' !== $companion_url ) {
						return DiagnosticCheck::ok( 'companion_url', __( 'Local companion URL', 'stonewright' ), $companion_url, [], $scope );
					}
					return DiagnosticCheck::warning(
						'companion_url',
						__( 'Local companion URL', 'stonewright' ),
						__( 'No companion URL is configured.', 'stonewright' ),
						__( 'Set the local companion URL, then run diagnostics again.', 'stonewright' ),
						[],
						$scope
					);
				}
			);
			if ( 'application-password-stdio' === $method ) {
				$graph->add(
					'credential_store',
					[],
					static function () use ( $app_passwords, $scope ) {
						if ( $app_passwords ) {
							return DiagnosticCheck::ok(
								'credential_store',
								__( 'Credential store', 'stonewright' ),
								__( 'Application Passwords can be stored in Stonewright\'s private credential store.', 'stonewright' ),
								[],
								$scope
							);
						}
						return DiagnosticCheck::warning(
							'credential_store',
							__( 'Credential store', 'stonewright' ),
							__( 'Application Passwords are unavailable, so the companion cannot store a site credential.', 'stonewright' ),
							__( 'Enable Application Passwords for this user, then run diagnostics again.', 'stonewright' ),
							[],
							$scope
						);
					}
				);
			}
		} elseif ( $probe && 'not-sure' === $method ) {
			$reason = __( 'Skipped: choose OAuth or Application Password before running active probes.', 'stonewright' );
			$graph->add( 'connection_probe', [], static fn() => DiagnosticCheck::skipped( 'connection_probe', __( 'MCP connection probe', 'stonewright' ), $reason, [], $scope ) );
			$graph->add( 'waf', [], static fn() => DiagnosticCheck::skipped( 'waf', __( 'WAF-ish blocks', 'stonewright' ), $reason, [], $scope ) );
			$graph->add( 'bot_filter', [], static fn() => DiagnosticCheck::skipped( 'bot_filter', __( 'Bot / WAF user-agent filter', 'stonewright' ), $reason, [], $scope ) );
			$graph->add( 'oauth_registration', [], static fn() => DiagnosticCheck::skipped( 'oauth_registration', __( 'OAuth dynamic registration', 'stonewright' ), $reason, [], $scope ) );
			$graph->add(
				'recommendation',
				[],
				static function () use ( $oauth_allowed, $app_passwords, $scope ) {
					if ( $oauth_allowed ) {
						$summary = __( 'This site can use OAuth over HTTP. Select OAuth and run diagnostics again.', 'stonewright' );
					} elseif ( $app_passwords ) {
						$summary = __( 'Use Application Password with the local companion so the credential stays in Stonewright\'s private store.', 'stonewright' );
					} else {
						$summary = __( 'Use the local companion (stdio) on this machine.', 'stonewright' );
					}
					return DiagnosticCheck::info( 'recommendation', __( 'Recommended connection method', 'stonewright' ), $summary, [], $scope );
				}
			);
		} else {
			$pending = __( 'Not run yet — click Run diagnostics', 'stonewright' );
			$not_run = [ 'state' => 'not_run' ];
			$graph->add( 'connection_probe', [], static fn() => DiagnosticCheck::info( 'connection_probe', __( 'MCP connection probe', 'stonewright' ), $pending, $not_run, $scope ) );
			$graph->add( 'waf', [], static fn() => DiagnosticCheck::info( 'waf', __( 'WAF-ish blocks', 'stonewright' ), $pending, $not_run, $scope ) );
			$graph->add( 'bot_filter', [], static fn() => DiagnosticCheck::info( 'bot_filter', __( 'Bot / WAF user-agent filter', 'stonewright' ), $pending, $not_run, $scope ) );
			$graph->add( 'oauth_challenge', [], static fn() => DiagnosticCheck::info( 'oauth_challenge', __( 'OAuth challenge', 'stonewright' ), $pending, $not_run, $scope ) );
			$graph->add( 'oauth_registration', [], static fn() => DiagnosticCheck::info( 'oauth_registration', __( 'OAuth dynamic registration', 'stonewright' ), $pending, $not_run, $scope ) );
		}

		$result = $graph->run();

		return self::with_compat(
			[
				'ready'    => 0 === (int) $result['counts']['problem'],
				'method'   => $method,
				'counts'   => $result['counts'],
				'checks'   => $result['checks'],
				'versions' => [
					'plugin'             => defined( 'STONEWRIGHT_VERSION' ) ? (string) constant( 'STONEWRIGHT_VERSION' ) : 'unknown',
					'companion_contract' => CompanionContract::EXPECTED_CONTRACT_VERSION,
					'wordpress'          => isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : 'unknown',
					'php'                => PHP_VERSION,
					'tool_count'         => $tool_count,
				],
				'correlation_id' => AuditLog::request_id(),
			]
		);
	}

	/**
	 * Map legacy mode/method arguments onto the canonical method id.
	 *
	 * @param array{mode?:string,method?:string} $args
	 */
	public static function resolve_method( array $args ): string {
		$method = isset( $args['method'] ) ? sanitize_key( (string) $args['method'] ) : '';
		if ( in_array( $method, self::METHODS, true ) ) {
			return $method;
		}
		$mode = isset( $args['mode'] ) ? sanitize_key( (string) $args['mode'] ) : 'both';
		return match ( $mode ) {
			'http', 'oauth-http' => 'oauth-http',
			'stdio' => 'stdio',
			'application-password-stdio' => 'application-password-stdio',
			default => 'not-sure',
		};
	}

	/**
	 * Compatibility adapter for existing AJAX consumers until Task 9 updates the UI.
	 *
	 * @param array{ready: bool, method: string, counts: array<string, int>, checks: list<array<string, mixed>>, versions: array<string, string|int>} $envelope
	 * @return array{ready: bool, method: string, counts: array<string, int>, checks: list<array<string, mixed>>, versions: array<string, string|int>, mode: string}
	 */
	private static function with_compat( array $envelope ): array {
		$checks = [];
		foreach ( $envelope['checks'] as $check ) {
			if ( ! is_array( $check ) ) {
				continue;
			}
			if ( ! isset( $check['detail'] ) ) {
				$check['detail'] = (string) ( $check['summary'] ?? '' );
			}
			$copy = (string) ( $check['copy'] ?? '' );
			if ( '' !== $copy && ! isset( $check['ticket'] ) ) {
				$check['ticket'] = $copy;
			}
			$checks[] = $check;
		}
		$envelope['checks'] = $checks;
		$envelope['mode']   = self::legacy_mode( $envelope['method'] );
		return $envelope;
	}

	public static function legacy_mode( string $method ): string {
		return match ( $method ) {
			'oauth-http' => 'http',
			'application-password-stdio', 'stdio' => 'stdio',
			default => 'both',
		};
	}

	/**
	 * @param array<string, mixed> $probe
	 */
	private static function probe_failure_detail( array $probe ): string {
		$endpoint = (string) ( $probe['endpoint'] ?? ConnectClientConfig::mcp_endpoint_url() );
		$steps    = is_array( $probe['steps'] ?? null ) ? $probe['steps'] : [];
		foreach ( $steps as $step ) {
			if ( ! is_array( $step ) ) {
				continue;
			}
			if ( 'failed' === ( $step['status'] ?? '' ) && '' !== (string) ( $step['detail'] ?? '' ) ) {
				return trim( (string) $step['detail'] . ' ' . $endpoint );
			}
		}

		return __( 'MCP loopback failed.', 'stonewright' ) . ' ' . $endpoint;
	}

	/**
	 * @param array<string, mixed> $probe
	 */
	private static function waf_blocked( array $probe ): bool {
		$steps = is_array( $probe['steps'] ?? null ) ? $probe['steps'] : [];
		foreach ( $steps as $step ) {
			if ( ! is_array( $step ) ) {
				continue;
			}
			$detail = (string) ( $step['detail'] ?? '' );
			if ( str_contains( $detail, 'HTTP 403' ) || str_contains( $detail, 'HTTP 406' ) ) {
				return true;
			}
		}

		return false;
	}

	private static function compact_tool_surface_check( string $surface, int $tool_count, string $scope ): DiagnosticCheck {
		$label   = __( 'Compact tool surface', 'stonewright' );
		$compact = in_array( $surface, [ 'bootstrap', 'essential' ], true );
		$over    = $tool_count > TokenSurfaceBudgets::ESSENTIAL_MAX_TOOLS;

		if ( 'full' === $surface ) {
			return DiagnosticCheck::info(
				'tool_budget',
				$label,
				sprintf(
					/* translators: %d: number of exposed MCP tools */
					__( 'Full surface selected — %d tools. Compact profiles reduce agent token cost.', 'stonewright' ),
					$tool_count
				),
				[],
				$scope
			);
		}

		if ( $compact && $over ) {
			return DiagnosticCheck::warning(
				'tool_budget',
				$label,
				sprintf(
					/* translators: 1: stored MCP surface, 2: tool count, 3: compact budget */
					__( 'Stored preference is %1$s but %2$d tools are exposed. Compact profiles stay at or under %3$d tools.', 'stonewright' ),
					$surface,
					$tool_count,
					TokenSurfaceBudgets::ESSENTIAL_MAX_TOOLS
				),
				__( 'Switch to a compact MCP surface or remove extra tools.', 'stonewright' ),
				[],
				$scope
			);
		}

		return self::pass_or_problem(
			'tool_budget',
			! $over,
			$label,
			sprintf(
				/* translators: %d: number of exposed MCP tools */
				__( '%d tools exposed in the current profile.', 'stonewright' ),
				$tool_count
			),
			$scope,
			__( 'Switch to a compact MCP surface (Essential) or disable abilities you do not need.', 'stonewright' )
		);
	}

	/**
	 * @param array{http?:callable} $args
	 */
	private static function bot_filter_check( array $args, string $endpoint, string $scope ): DiagnosticCheck {
		$label            = __( 'Bot / WAF user-agent filter', 'stonewright' );
		$uas              = [ 'python-httpx', 'node', 'Go-http-client' ];
		$hits             = [];
		$transport_errors = [];
		$server_errors    = [];
		$reached          = false;

		foreach ( $uas as $ua ) {
			$response = self::http(
				$args,
				'GET',
				$endpoint,
				[
					'timeout'     => 5,
					'redirection' => 0,
					'user-agent'  => $ua,
					'headers'     => [ 'User-Agent' => $ua ],
				]
			);
			if ( is_wp_error( $response ) ) {
				$transport_errors[] = sprintf( '%s: %s', $ua, $response->get_error_message() );
				continue;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 403 === $code || 406 === $code ) {
				$hits[] = sprintf( '%s (HTTP %d)', $ua, $code );
				continue;
			}
			if ( $code >= 500 ) {
				$body            = trim( (string) wp_remote_retrieve_body( $response ) );
				$server_errors[] = sprintf(
					'%s (HTTP %d)%s',
					$ua,
					$code,
					'' !== $body ? ': ' . $body : ''
				);
				continue;
			}
			if ( $code > 0 ) {
				$reached = true;
			}
		}

		if ( [] !== $hits ) {
			$site = (string) get_site_url();
			$summary = sprintf(
				/* translators: %s: User-Agent and HTTP status list */
				__( 'Hosting bot filter blocked MCP User-Agents: %s.', 'stonewright' ),
				implode( ', ', $hits )
			);
			return DiagnosticCheck::warning(
				'bot_filter',
				$label,
				$summary,
				__( 'Ask hosting to allow python-httpx, node, and Go-http-client, or the MCP path.', 'stonewright' ),
				[],
				$scope
			)->with_copy( self::hosting_ticket( $site, $endpoint, $hits ) );
		}

		if ( [] !== $transport_errors ) {
			return DiagnosticCheck::warning(
				'bot_filter',
				$label,
				sprintf(
					/* translators: %s: User-Agent and transport error list */
					__( 'Bot-filter probe failed to reach the MCP endpoint: %s.', 'stonewright' ),
					implode( '; ', $transport_errors )
				),
				__( 'Check DNS, TLS, and whether a login wall is blocking loopback.', 'stonewright' ),
				[],
				$scope
			);
		}

		if ( [] !== $server_errors && ! $reached ) {
			return DiagnosticCheck::warning(
				'bot_filter',
				$label,
				sprintf(
					/* translators: %s: User-Agent and HTTP error list */
					__( 'Bot-filter probe received an error from the MCP endpoint: %s.', 'stonewright' ),
					implode( '; ', $server_errors )
				),
				__( 'Inspect the MCP endpoint HTTP status, then run diagnostics again.', 'stonewright' ),
				[],
				$scope
			);
		}

		return DiagnosticCheck::ok(
			'bot_filter',
			$label,
			__( 'python-httpx, node, and Go-http-client reached the MCP endpoint without a 403/406 block.', 'stonewright' ),
			[],
			$scope
		);
	}

	/**
	 * @param array{http?:callable,ephemeral_remaining?:int,ephemeral_count?:callable} $args
	 */
	private static function oauth_registration_check( array $args, string $scope ): DiagnosticCheck {
		$label = __( 'OAuth dynamic registration', 'stonewright' );
		$url   = rest_url( 'stonewright/v1/oauth/register' );
		$token = bin2hex( random_bytes( 16 ) );
		$hash  = hash( 'sha256', $token );
		set_transient( 'stonewright_oauth_selftest_' . $hash, $hash, 30 );
		$body  = wp_json_encode(
			[
				'client_name'                => 'Stonewright diagnostics',
				'redirect_uris'              => [ 'http://127.0.0.1/stonewright-oauth/callback' ],
				'grant_types'                => [ 'authorization_code', 'refresh_token' ],
				'token_endpoint_auth_method' => 'none',
			]
		);

		$started  = hrtime( true );
		$response = self::http(
			$args,
			'POST',
			$url,
			[
				'timeout' => 5,
				'headers' => [
					'Content-Type'            => 'application/json',
					'Accept'                  => 'application/json',
					'x-stonewright-self-test' => $token,
				],
				'body'    => is_string( $body ) ? $body : '{}',
			]
		);
		$duration = max( 0, (int) round( ( hrtime( true ) - $started ) / 1e6 ) );

		if ( is_wp_error( $response ) ) {
			return DiagnosticCheck::problem(
				'oauth_registration',
				$label,
				$response->get_error_message(),
				__( 'Confirm the site URL and TLS, then run diagnostics again.', 'stonewright' ),
				$scope,
				[ 'duration_ms' => $duration, 'error_code' => $response->get_error_code() ]
			);
		}

		$code     = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = trim( (string) wp_remote_retrieve_body( $response ) );
		$evidence = [
			'http_status' => $code,
			'duration_ms' => $duration,
		];

		if ( 429 === $code || 503 === $code ) {
			$summary = sprintf(
				/* translators: 1: HTTP status, 2: response body suffix */
				__( 'OAuth registration endpoint responded with HTTP %1$d%2$s', 'stonewright' ),
				$code,
				'' !== $raw_body ? ': ' . $raw_body : '.'
			);
			return DiagnosticCheck::warning(
				'oauth_registration',
				$label,
				$summary,
				__( 'Wait for the rate limit to expire, then run diagnostics again.', 'stonewright' ),
				$evidence,
				$scope
			);
		}

		if ( 201 !== $code ) {
			$summary = sprintf(
				/* translators: %d: HTTP status */
				__( 'OAuth registration requires HTTP 201, received HTTP %d.', 'stonewright' ),
				$code
			);
			return DiagnosticCheck::problem(
				'oauth_registration',
				$label,
				$summary,
				__( 'Restore the OAuth register route so diagnostics can complete a valid RFC 7591 registration.', 'stonewright' ),
				$scope,
				$evidence
			);
		}

		$payload = json_decode( $raw_body, true );
		if ( ! is_array( $payload ) ) {
			return DiagnosticCheck::problem(
				'oauth_registration',
				$label,
				__( 'OAuth registration returned HTTP 201 with invalid json.', 'stonewright' ),
				__( 'Fix the register endpoint so it returns RFC 7591 JSON, then run diagnostics again.', 'stonewright' ),
				$scope,
				$evidence
			);
		}

		$client_id = (string) ( $payload['client_id'] ?? '' );
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $client_id ) ) {
			return DiagnosticCheck::problem(
				'oauth_registration',
				$label,
				__( 'OAuth registration JSON is missing a valid client_id.', 'stonewright' ),
				__( 'Return a 32-character hex client_id and delete the ephemeral client before responding.', 'stonewright' ),
				$scope,
				$evidence
			);
		}

		$remaining = self::ephemeral_remaining( $args );
		if ( $remaining > 0 ) {
			return DiagnosticCheck::problem(
				'oauth_registration',
				$label,
				sprintf(
					/* translators: %d: leftover ephemeral client count */
					__( 'OAuth registration left %d ephemeral client(s).', 'stonewright' ),
					$remaining
				),
				__( 'Delete diagnostic clients in a finally block and keep the garbage-collection event scheduled.', 'stonewright' ),
				$scope,
				$evidence
			);
		}

		return DiagnosticCheck::ok(
			'oauth_registration',
			$label,
			__( 'OAuth registration returned HTTP 201 and cleaned up the ephemeral client.', 'stonewright' ),
			$evidence,
			$scope
		);
	}

	/**
	 * @param array{http?:callable} $args
	 */
	/**
	 * The latest reason a client metadata document (the way Claude identifies itself) was refused.
	 * The browser only shows a generic page, so this is where the specific reason is read.
	 */
	private static function oauth_client_documents_check( string $scope ): DiagnosticCheck {
		$label    = __( 'OAuth client metadata documents', 'stonewright' );
		$refusals = array_reverse( ClientDocumentRefusals::all(), true );
		if ( [] === $refusals ) {
			return DiagnosticCheck::info(
				'oauth_client_documents',
				$label,
				__( 'No client metadata document has been refused.', 'stonewright' ),
				[],
				$scope
			);
		}

		$lines    = [];
		$remedy   = '';
		$evidence = [];
		foreach ( $refusals as $host => $refusal ) {
			$lines[] = sprintf(
				/* translators: 1: host name that serves the client metadata document, 2: why it was refused */
				__( '%1$s: %2$s', 'stonewright' ),
				(string) $host,
				self::document_refusal_text( $refusal['reason'], $refusal['detail'] )
			);
			if ( '' === $remedy ) {
				$remedy                 = self::document_refusal_remedy( $refusal['reason'], $refusal['detail'] );
				$evidence['host']       = (string) $host;
				$evidence['reason']     = $refusal['reason'];
				$evidence['detail']     = $refusal['detail'];
				$evidence['checked_at'] = gmdate( 'c', $refusal['at'] );
			}
		}

		return DiagnosticCheck::warning(
			'oauth_client_documents',
			$label,
			sprintf(
				/* translators: %s: list of host names with the reason each client metadata document was refused */
				__( 'A client metadata document was refused. %s', 'stonewright' ),
				implode( '; ', $lines )
			),
			$remedy,
			$evidence,
			$scope
		);
	}

	private static function document_refusal_text( string $reason, string $detail ): string {
		switch ( $reason ) {
			case 'dns_empty':
				return __( 'the host name did not resolve from this server', 'stonewright' );
			case 'non_public_address':
				return __( 'the host name resolves to an address that is not public', 'stonewright' );
			case 'fetch_failed':
				return '' !== $detail
					/* translators: %s: WordPress HTTP error code */
					? sprintf( __( 'this server could not fetch the document (%s)', 'stonewright' ), $detail )
					: __( 'this server could not fetch the document', 'stonewright' );
			case 'http_status':
				/* translators: %s: HTTP status code */
				return sprintf( __( 'the document request returned HTTP %s', 'stonewright' ), $detail );
			case 'too_large':
				return __( 'the document is too large', 'stonewright' );
			case 'invalid_document':
				return __( 'the response is not a JSON object', 'stonewright' );
			case 'client_id_mismatch':
				return __( 'the client_id in the document does not match its address', 'stonewright' );
			case 'has_secret':
				return __( 'the document contains a shared secret', 'stonewright' );
			case 'metadata_refused':
				return '' !== $detail
					/* translators: %s: name of the metadata field */
					? sprintf( __( 'the metadata is not acceptable (%s)', 'stonewright' ), $detail )
					: __( 'the metadata is not acceptable', 'stonewright' );
		}

		/* translators: %s: reason code */
		return sprintf( __( 'refused (%s)', 'stonewright' ), $reason );
	}

	private static function document_refusal_remedy( string $reason, string $detail ): string {
		switch ( $reason ) {
			case 'dns_empty':
			case 'non_public_address':
			case 'fetch_failed':
				return __( 'This server must be able to reach the client\'s host over HTTPS. Allow outbound HTTPS requests from the site to it (hosting firewall, proxy or DNS settings), then connect again.', 'stonewright' );
			case 'http_status':
				return in_array( $detail, [ '401', '403', '406', '429' ], true )
					? __( 'The host answered but refused this server. A firewall or WAF may block requests from the site, or the document address may be wrong. Allow this server to request the document, then connect again.', 'stonewright' )
					: __( 'The host did not serve the document. Try again later; if it keeps failing, report it to the client\'s vendor.', 'stonewright' );
		}

		return __( 'The client\'s metadata document was not acceptable. Check the plugin log for the reason, update Stonewright, or report it to the client\'s vendor.', 'stonewright' );
	}

	private static function oauth_challenge_check( array $args, string $url, string $scope ): DiagnosticCheck {
		$label = __( 'OAuth challenge', 'stonewright' );
		if ( '' === $url ) {
			return DiagnosticCheck::problem(
				'oauth_challenge',
				$label,
				__( 'OAuth MCP endpoint is not configured.', 'stonewright' ),
				__( 'Restore the OAuth MCP endpoint, then run diagnostics again.', 'stonewright' ),
				$scope
			);
		}

		$response = self::http(
			$args,
			'GET',
			$url,
			[
				'timeout'     => 5,
				'redirection' => 0,
				'headers'     => [ 'Accept' => 'application/json' ],
			]
		);
		if ( is_wp_error( $response ) ) {
			return DiagnosticCheck::problem(
				'oauth_challenge',
				$label,
				$response->get_error_message(),
				__( 'Confirm the OAuth MCP endpoint is reachable, then run diagnostics again.', 'stonewright' ),
				$scope,
				[ 'error_code' => $response->get_error_code() ]
			);
		}

		$code   = (int) wp_remote_retrieve_response_code( $response );
		$header = (string) wp_remote_retrieve_header( $response, 'www-authenticate' );
		if ( 401 === $code && str_contains( strtolower( $header ), 'bearer' ) ) {
			return DiagnosticCheck::ok(
				'oauth_challenge',
				$label,
				__( 'OAuth MCP endpoint returned HTTP 401 with a Bearer challenge.', 'stonewright' ),
				[ 'http_status' => 401 ],
				$scope
			);
		}

		return DiagnosticCheck::problem(
			'oauth_challenge',
			$label,
			sprintf(
				/* translators: %d: HTTP status */
				__( 'OAuth MCP endpoint did not return a Bearer challenge (HTTP %d).', 'stonewright' ),
				$code
			),
			__( 'Return HTTP 401 with WWW-Authenticate: Bearer for unauthenticated OAuth MCP requests.', 'stonewright' ),
			$scope,
			[ 'http_status' => $code ]
		);
	}

	/**
	 * @param array{ephemeral_remaining?:int,ephemeral_count?:callable} $args
	 */
	private static function ephemeral_remaining( array $args ): int {
		if ( isset( $args['ephemeral_remaining'] ) ) {
			return max( 0, (int) $args['ephemeral_remaining'] );
		}
		if ( isset( $args['ephemeral_count'] ) && is_callable( $args['ephemeral_count'] ) ) {
			return max( 0, (int) $args['ephemeral_count']() );
		}

		return AuthorizationLifecycle::storage()->clients()->self_test_clients();
	}

	/**
	 * @param list<string> $hits
	 */
	private static function hosting_ticket( string $site, string $endpoint, array $hits ): string {
		$lines = [
			'Please allow AI HTTP clients to reach the WordPress MCP endpoint on this site.',
			'',
			'Site: ' . $site,
			'MCP endpoint: ' . $endpoint,
			'',
			'Requests that send these User-Agent values currently receive HTTP 403 or 406 (hosting bot filter or WAF):',
		];
		foreach ( $hits as $hit ) {
			$lines[] = '- ' . $hit;
		}
		$lines[] = '';
		$lines[] = 'Please allow User-Agent values python-httpx, node, and Go-http-client (or allow the /wp-json/mcp/ path) so MCP clients can connect.';

		return implode( "\n", $lines );
	}

	private static function mcp_runtime_check( string $scope ): DiagnosticCheck {
		$report = McpAbilitiesCompatibilityPreflight::fresh();
		$compatible = true === ( $report['compatible'] ?? false );
		$adapter = is_array( $report['adapter'] ?? null ) ? $report['adapter'] : [];
		$owner = sanitize_text_field( is_scalar( $adapter['selected_owner'] ?? null ) ? (string) $adapter['selected_owner'] : '' );
		$version = sanitize_text_field( is_scalar( $adapter['selected_version'] ?? null ) ? (string) $adapter['selected_version'] : '' );
		$state = sanitize_key( is_scalar( $adapter['selection_state'] ?? null ) ? (string) $adapter['selection_state'] : '' );
		$reasons = array_values( array_filter( array_map( 'sanitize_key', (array) ( $report['blocking_reasons'] ?? [] ) ) ) );
		$evidence = [
			'compatible'       => $compatible ? 'yes' : 'no',
			'selected_owner'   => $owner,
			'selected_version' => $version,
			'selection_state'  => $state,
			'blocking_reasons' => [] === $reasons ? '' : implode( ',', $reasons ),
		];
		$runtime = McpRuntimeStatus::from_report( $report );
		if ( '' !== $runtime['adapter_plugin'] ) {
			$evidence['adapter_plugin'] = $runtime['adapter_plugin'];
		}
		$left_out = [];
		foreach ( \Stonewright\WpMcp\Core\McpServerComponents::records() as $record ) {
			$left_out[] = sanitize_text_field( sprintf( '%s %s %d: %s', is_scalar( $record['server'] ?? null ) ? (string) $record['server'] : '', is_scalar( $record['kind'] ?? null ) ? (string) $record['kind'] : '', (int) ( $record['count'] ?? 0 ), implode( ', ', array_map( 'strval', array_filter( (array) ( $record['names'] ?? [] ), 'is_scalar' ) ) ) ) );
		}
		if ( [] !== $left_out ) {
			// Information only: Stonewright's own route works, so the check stays ok.
			$evidence['left_out_components'] = implode( '; ', $left_out );
		}
		if ( McpRuntimeStatus::FOREIGN === $runtime['state'] ) {
			return DiagnosticCheck::ok( 'mcp_runtime', __( 'MCP runtime', 'stonewright' ), $runtime['summary'], $evidence, $scope );
		}
		if ( $compatible ) {
			$summary = '' !== $owner
				? sprintf(
					/* translators: 1: package owner, 2: version */
					__( 'Selected MCP adapter %1$s %2$s is compatible.', 'stonewright' ),
					$owner,
					$version
				)
				: __( 'The selected MCP adapter runtime is compatible.', 'stonewright' );
			return DiagnosticCheck::ok( 'mcp_runtime', __( 'MCP runtime', 'stonewright' ), $summary, $evidence, $scope );
		}
		$summary = $runtime['summary'];
		$remedy = $runtime['remedy'];
		if ( '' === $remedy ) {
			$remedy = sanitize_text_field( (string) ( $report['remediation'] ?? '' ) );
		}
		if ( '' === $remedy ) {
			$remedy = __( 'Install a tested compatible MCP adapter build. Do not disable unrelated business plugins.', 'stonewright' );
		}
		return DiagnosticCheck::problem( 'mcp_runtime', __( 'MCP runtime', 'stonewright' ), $summary, $remedy, $scope, $evidence );
	}

	/**
	 * @param array<string,mixed> $report The registration outcomes, read after the REST server was started.
	 */
	private static function mcp_registration_check( string $server_id, string $scope, array $report ): DiagnosticCheck {
		$servers = is_array( $report['servers'] ?? null ) ? $report['servers'] : [];
		$row = [];
		foreach ( $servers as $server ) {
			if ( is_array( $server ) && $server_id === (string) ( $server['server_id'] ?? '' ) ) {
				$row = $server;
				break;
			}
		}
		$label = ServerRegistration::OAUTH_SERVER_ID === $server_id
			? __( 'OAuth MCP server registration', 'stonewright' )
			: __( 'MCP server registration', 'stonewright' );
		$check_id = ServerRegistration::OAUTH_SERVER_ID === $server_id
			? 'mcp_oauth_registration'
			: 'mcp_server_registration';
		$state = sanitize_key( (string) ( $row['state'] ?? 'not_checked' ) );
		$evidence = [
			'server_id'  => $server_id,
			'state'      => $state,
			'error_code' => sanitize_key( (string) ( $row['error_code'] ?? '' ) ),
		];
		if ( 'registered' === $state ) {
			return DiagnosticCheck::ok(
				$check_id,
				$label,
				sprintf(
					/* translators: %s: MCP server id */
					__( 'MCP server %s is registered.', 'stonewright' ),
					$server_id
				),
				$evidence,
				$scope
			);
		}
		if ( 'not_checked' === $state ) {
			$evidence['state'] = 'not_checkable';
			$route_label       = ServerRegistration::OAUTH_SERVER_ID === $server_id
				? __( 'OAuth MCP route', 'stonewright' )
				: __( 'Canonical MCP route', 'stonewright' );

			return DiagnosticCheck::info(
				$check_id,
				$label,
				sprintf(
					/* translators: %s: name of the route check that covers this registration */
					__( 'This registration could not be checked from this request, because the REST routes could not be started here. The %s check and the MCP connection probe cover it.', 'stonewright' ),
					$route_label
				),
				$evidence,
				$scope
			);
		}
		$message = sanitize_text_field( (string) ( $row['message'] ?? '' ) );
		if ( '' === $message ) {
			$message = sprintf(
				/* translators: %s: MCP server id */
				__( 'MCP server %s registration failed.', 'stonewright' ),
				$server_id
			);
		}
		return DiagnosticCheck::problem(
			$check_id,
			$label,
			$message,
			__( 'Reload WordPress after installing a compatible MCP adapter. Keep other plugins enabled unless their adapter copy is actually incompatible.', 'stonewright' ),
			$scope,
			$evidence
		);
	}

	/**
	 * @param array{rest_routes?:array<string,mixed>} $args
	 */
	private static function mcp_route_check( string $route, string $endpoint, string $scope, array $args ): DiagnosticCheck {
		$canonical = '/mcp/stonewright' === $route;
		$check_id = $canonical ? 'mcp_route' : 'mcp_route_oauth';
		$label = $canonical
			? __( 'Canonical MCP route', 'stonewright' )
			: __( 'OAuth MCP route', 'stonewright' );
		$routes = self::rest_route_catalog( $args );
		$selected = self::selected_mcp_route( $endpoint );
		$names_selected = $selected === $route;
		if ( null === $routes ) {
			return DiagnosticCheck::info(
				$check_id,
				$label,
				__( 'REST routes have not been initialized in this request.', 'stonewright' ),
				[
					'route'    => $route,
					'endpoint' => $endpoint,
					'selected' => $names_selected ? 'yes' : 'no',
				],
				$scope
			);
		}
		$present = isset( $routes[ $route ] );
		$evidence = [
			'route'    => $route,
			'endpoint' => $endpoint,
			'selected' => $names_selected ? 'yes' : 'no',
			'present'  => $present ? 'yes' : 'no',
		];
		if ( $present ) {
			$summary = $names_selected
				? sprintf(
					/* translators: %s: REST route */
					__( 'Selected target %s is present in the REST catalog.', 'stonewright' ),
					$route
				)
				: sprintf(
					/* translators: %s: REST route */
					__( 'REST catalog includes %s.', 'stonewright' ),
					$route
				);
			return DiagnosticCheck::ok( $check_id, $label, $summary, $evidence, $scope );
		}
		$summary = $names_selected
			? sprintf(
				/* translators: %s: REST route */
				__( 'Selected target %s is missing from the REST catalog.', 'stonewright' ),
				$route
			)
			: sprintf(
				/* translators: %s: REST route */
				__( 'REST catalog does not include %s.', 'stonewright' ),
				$route
			);
		return DiagnosticCheck::problem(
			$check_id,
			$label,
			$summary,
			__( 'Confirm Stonewright registered its MCP server, then reload permalinks and retry.', 'stonewright' ),
			$scope,
			$evidence
		);
	}

	/**
	 * @param array{rest_routes?:array<string,mixed>} $args
	 * @return array<string,mixed>|null
	 */
	private static function rest_route_catalog( array $args ): ?array {
		if ( array_key_exists( 'rest_routes', $args ) ) {
			return is_array( $args['rest_routes'] ) ? $args['rest_routes'] : [];
		}
		if ( function_exists( 'rest_get_server' ) ) {
			$server = rest_get_server();
			if ( is_object( $server ) && method_exists( $server, 'get_routes' ) ) {
				$routes = $server->get_routes();
				return is_array( $routes ) ? $routes : [];
			}
		}
		return null;
	}

	private static function selected_mcp_route( string $endpoint ): string {
		$path = (string) ( wp_parse_url( $endpoint, PHP_URL_PATH ) ?? $endpoint );
		if ( str_contains( $path, '/mcp/stonewright-oauth' ) ) {
			return '/mcp/stonewright-oauth';
		}
		return '/mcp/stonewright';
	}

	/**
	 * @param array{http?:callable} $args
	 * @param array<string, mixed>  $request
	 */
	private static function http( array $args, string $method, string $url, array $request ): array|\WP_Error {
		if ( isset( $args['http'] ) && is_callable( $args['http'] ) ) {
			return $args['http']( $method, $url, $request );
		}

		$method = strtoupper( $method );
		if ( 'GET' === $method ) {
			return wp_remote_get( $url, $request );
		}
		if ( function_exists( 'wp_remote_post' ) ) {
			return wp_remote_post( $url, $request );
		}
		if ( function_exists( 'wp_remote_request' ) ) {
			$request['method'] = $method;
			return wp_remote_request( $url, $request );
		}

		return new \WP_Error( 'http_unavailable', __( 'HTTP POST is unavailable in this environment.', 'stonewright' ) );
	}

	/**
	 * A pass, or a problem whose cause (the summary) and remedy are two different sentences. A problem without a
	 * remedy of its own shows the cause alone, never the same sentence twice.
	 */
	private static function pass_or_problem( string $id, bool $passes, string $label, string $summary, string $scope, string $remedy = '' ): DiagnosticCheck {
		if ( $passes ) {
			return DiagnosticCheck::ok( $id, $label, $summary, [], $scope );
		}

		return DiagnosticCheck::problem( $id, $label, $summary, $remedy === $summary ? '' : $remedy, $scope );
	}

	/**
	 * What to do about a failed loopback: the advice of the step that failed, or a general one.
	 *
	 * @param array<string, mixed> $probe
	 */
	private static function probe_remedy( array $probe ): string {
		$steps = is_array( $probe['steps'] ?? null ) ? $probe['steps'] : [];
		foreach ( $steps as $step ) {
			if ( is_array( $step ) && 'failed' === ( $step['status'] ?? '' ) && '' !== trim( (string) ( $step['fix'] ?? '' ) ) ) {
				return trim( (string) $step['fix'] );
			}
		}

		return __( 'Check the MCP endpoint and the connection method, then run the diagnostics again.', 'stonewright' );
	}

	/**
	 * The domain lock: which address the site is locked to, which it has now, and what to do about a mismatch.
	 */
	private static function domain_lock_check( string $scope ): DiagnosticCheck {
		$label  = __( 'Domain lock', 'stonewright' );
		$status = DomainLock::status();
		$locked = (string) $status['locked'];

		if ( ! $status['matches'] ) {
			return DiagnosticCheck::problem(
				'domain_lock',
				$label,
				AbilitiesState::lock_summary(),
				AbilitiesState::lock_remedy(),
				$scope,
				[
					'locked'  => $locked,
					'current' => (string) $status['current'],
				]
			)->with_action(
				[
					'type'   => 'link',
					'label'  => __( 'Open domain lock', 'stonewright' ),
					'target' => AbilitiesState::lock_url(),
				]
			);
		}

		if ( '' === $locked ) {
			return DiagnosticCheck::info(
				'domain_lock',
				$label,
				__( 'No domain lock is set yet. Stonewright records the address of this site when AI abilities are turned on.', 'stonewright' ),
				[],
				$scope
			);
		}

		return DiagnosticCheck::ok(
			'domain_lock',
			$label,
			sprintf(
				/* translators: %s: the address the site is locked to */
				__( 'Locked to %s, which is the current address of this site.', 'stonewright' ),
				$locked
			),
			[ 'locked' => $locked ],
			$scope
		);
	}

	/**
	 * Starts the REST server in this request, so the MCP servers register and record their outcome. Registration
	 * runs on rest_api_init, which an admin request does not reach on its own. Starting the server is what the
	 * route catalog check does anyway.
	 *
	 * @param array{rest_boot?:callable} $args
	 */
	private static function boot_rest_server( array $args ): void {
		try {
			if ( isset( $args['rest_boot'] ) && is_callable( $args['rest_boot'] ) ) {
				$args['rest_boot']();
			} elseif ( function_exists( 'rest_get_server' ) ) {
				rest_get_server();
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // The registration rows then report that they could not be checked.
		}
	}
}
