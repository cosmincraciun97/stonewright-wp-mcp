<?php
declare( strict_types=1 );

namespace Stonewright\WpMcp\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Stonewright\WpMcp\Core\McpAbilitiesCompatibilityPreflight;
use Stonewright\WpMcp\Core\McpRuntimeStatus;

/**
 * What an administrator or an agent is told about the MCP adapter that is loaded: nothing when
 * Stonewright's own copy runs, a note when another plugin's older copy is used, and a named owner,
 * version and remedy when no usable adapter is loaded.
 *
 * @covers \Stonewright\WpMcp\Core\McpRuntimeStatus
 */
final class McpRuntimeStatusTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['stonewright_test_extra_plugins'] = [
			'foreign-seo/foreign-seo.php' => [ 'Name' => 'Foreign SEO Suite', 'Version' => '2.0.0' ],
		];
	}

	protected function tearDown(): void {
		unset( $GLOBALS['stonewright_test_extra_plugins'] );
		McpAbilitiesCompatibilityPreflight::reset_for_tests();
	}

	/** @return array<string,mixed> */
	private static function report( bool $compatible, string $owner, string $version, array $blocking = [], array $issues = [], bool $foreign = false ): array {
		return [
			'compatible'       => $compatible,
			'adapter'          => [
				'class'            => 'WP\\MCP\\Core\\McpAdapter',
				'status'           => 'loaded',
				'selected_owner'   => $owner,
				'selected_version' => $version,
				'selection_state'  => 'selected',
				'foreign_runtime'  => $foreign,
				'owner_details'    => [ [ 'owner' => $owner, 'version' => $version, 'state' => 'autoloadable' ] ],
				'abi'              => [ 'status' => $compatible ? 'compatible' : 'incompatible', 'issues' => $issues, 'version' => $version ],
			],
			'abilities'        => [ 'registry' => [ 'status' => 'loaded', 'abi' => [ 'status' => 'compatible', 'issues' => [] ] ], 'ability' => [ 'status' => 'loaded', 'abi' => [ 'status' => 'compatible', 'issues' => [] ] ] ],
			'blocking_reasons' => $blocking,
			'warnings'         => [],
		];
	}

	public function test_stonewrights_own_adapter_reports_ok_and_says_nothing(): void {
		$status = McpRuntimeStatus::from_report( self::report( true, 'plugin:stonewright', '0.6.1' ) );

		self::assertSame( 'ok', $status['state'] );
		self::assertSame( [], McpRuntimeStatus::agent_notice( $status ) );
	}

	public function test_another_plugins_older_adapter_that_works_is_reported_as_in_use_not_as_a_problem(): void {
		$status = McpRuntimeStatus::from_report( self::report( true, 'plugin:foreign-seo', '0.5.0', [], [], true ) );

		self::assertSame( 'foreign_adapter', $status['state'] );
		self::assertSame( 'Foreign SEO Suite', $status['adapter_plugin'] );
		self::assertSame( '0.5.0', $status['adapter_version'] );
		self::assertStringContainsString( 'Foreign SEO Suite', $status['summary'] );
		self::assertStringContainsString( '0.5.0', $status['summary'] );
		self::assertSame( [], McpRuntimeStatus::agent_notice( $status ), 'A working route needs no warning to the agent.' );
	}

	public function test_a_blocked_adapter_names_the_plugin_the_version_the_reason_and_what_to_do(): void {
		$status = McpRuntimeStatus::from_report(
			self::report( false, 'plugin:foreign-seo', '0.4.0', [ 'adapter_abi_incompatible' ], [ 'incompatible_create_server_signature', 'unsupported_package_version' ] )
		);

		self::assertSame( 'blocked', $status['state'] );
		self::assertSame( 'plugin:foreign-seo', $status['adapter_owner'] );
		self::assertSame( 'Foreign SEO Suite', $status['adapter_plugin'] );
		self::assertSame( '0.4.0', $status['adapter_version'] );
		self::assertSame( [ 'adapter_abi_incompatible' ], $status['blocking_reasons'] );
		self::assertStringContainsString( 'Foreign SEO Suite', $status['summary'] );
		self::assertStringContainsString( '0.4.0', $status['summary'] );
		self::assertStringContainsString( 'MCP clients cannot connect', $status['summary'] );
		self::assertStringContainsString( 'Foreign SEO Suite', $status['remedy'] );
		self::assertStringContainsString( '0.5.0 or newer', $status['remedy'] );
		self::assertStringContainsString( 'deactivate', $status['remedy'] );
	}

	public function test_agents_get_a_short_notice_only_while_the_route_is_blocked(): void {
		$status = McpRuntimeStatus::from_report( self::report( false, 'plugin:foreign-seo', '0.4.0', [ 'adapter_abi_incompatible' ] ) );
		$notice = McpRuntimeStatus::agent_notice( $status );

		self::assertSame( 'blocked', $notice['state'] );
		self::assertSame( 'Foreign SEO Suite', $notice['adapter_plugin'] );
		self::assertSame( '0.4.0', $notice['adapter_version'] );
		self::assertArrayHasKey( 'summary', $notice );
		self::assertArrayHasKey( 'remedy', $notice );
		self::assertLessThan( 900, strlen( (string) wp_json_encode( $notice ) ) );
	}

	public function test_an_owner_that_is_not_a_plugin_directory_is_described_without_inventing_a_name(): void {
		$status = McpRuntimeStatus::from_report( self::report( false, 'package:wordpress/mcp-adapter', '', [ 'adapter_abi_incompatible' ] ) );

		self::assertSame( 'blocked', $status['state'] );
		self::assertSame( '', $status['adapter_plugin'] );
		self::assertStringContainsString( 'another plugin, theme or must-use plugin', $status['summary'] );
		self::assertStringContainsString( 'unknown', $status['summary'] );
	}

	public function test_an_unlisted_plugin_directory_falls_back_to_its_folder_name(): void {
		$status = McpRuntimeStatus::from_report( self::report( false, 'plugin:not-installed-seo', '0.3.0', [ 'adapter_abi_incompatible' ] ) );

		self::assertSame( 'not-installed-seo', $status['adapter_plugin'] );
		self::assertStringContainsString( 'not-installed-seo', $status['summary'] );
	}

	public function test_an_abilities_api_conflict_is_reported_with_its_owners_not_as_an_adapter_problem(): void {
		$report                                           = self::report( false, 'plugin:stonewright', '0.6.1', [ 'abilities_registry_multiple_owners' ] );
		$report['abilities']['registry']                  = [
			'class'         => 'WP_Abilities_Registry',
			'status'        => 'conflict',
			'owner_details' => [
				[ 'owner' => 'plugin:foreign-seo', 'version' => '0.1.0', 'state' => 'autoloadable' ],
				[ 'owner' => 'plugin:stonewright', 'version' => '0.1.1', 'state' => 'autoloadable' ],
			],
			'abi'           => [ 'status' => 'not_checked', 'issues' => [ 'multiple_owners' ] ],
		];
		$report['adapter']['abi']['status']               = 'compatible';

		$status = McpRuntimeStatus::from_report( $report );

		self::assertSame( 'blocked', $status['state'] );
		self::assertStringContainsString( 'Foreign SEO Suite', $status['summary'] );
		self::assertStringContainsString( 'Abilities API', $status['summary'] );
		self::assertStringNotContainsString( 'copy of the WordPress MCP Adapter', $status['summary'] );
	}

	public function test_the_text_carries_no_filesystem_path_and_no_markup(): void {
		$GLOBALS['stonewright_test_extra_plugins']['foreign-seo/foreign-seo.php']['Name'] = '<b>Foreign</b> SEO';
		$status  = McpRuntimeStatus::from_report( self::report( false, 'plugin:foreign-seo', '0.4.0', [ 'adapter_abi_incompatible' ] ) );
		$encoded = (string) wp_json_encode( $status );

		self::assertStringNotContainsString( '<b>', $encoded );
		self::assertStringNotContainsString( '/wp-content/', $encoded );
	}

	public function test_current_reads_the_cached_preflight(): void {
		$property = new \ReflectionProperty( McpAbilitiesCompatibilityPreflight::class, 'current' );
		$property->setValue( null, self::report( false, 'plugin:foreign-seo', '0.4.0', [ 'adapter_abi_incompatible' ] ) );

		self::assertSame( 'blocked', McpRuntimeStatus::current()['state'] );
	}

	/** @return array<string,array{0:array<string,mixed>}> */
	public static function reports(): array {
		return [
			'own adapter'                 => [ self::report( true, 'plugin:stonewright', '0.6.1' ) ],
			'another plugin, working'     => [ self::report( true, 'plugin:foreign-seo', '0.7.1', [], [], true ) ],
			'an adapter that is blocked'  => [ self::report( false, 'plugin:foreign-seo', '0.4.0', [ 'adapter_abi_incompatible' ], [ 'unsupported_package_version' ] ) ],
			'several owners'              => [ self::report( false, '', '', [ 'adapter_multiple_owners' ] ) ],
			'an Abilities API block'      => [ self::report( false, 'plugin:foreign-seo', '0.7.1', [ 'abilities_registry_abi_incompatible', 'ability_multiple_owners' ] ) ],
		];
	}

	/**
	 * @dataProvider reports
	 * @param array<string,mixed> $report
	 */
	public function test_state_equals_the_state_of_the_full_status_and_reads_no_plugin_header( array $report ): void {
		$GLOBALS['stonewright_test_get_plugins_calls'] = 0;

		$state = McpRuntimeStatus::state( $report );

		self::assertSame( 0, $GLOBALS['stonewright_test_get_plugins_calls'] );
		self::assertSame( McpRuntimeStatus::from_report( $report )['state'], $state );
	}

	/** The token of McpRuntimeNotice::cause_key() in the release, written out; dismissals users stored depend on it. */
	private static function release_token( string $owner, string $version, array $reasons ): string {
		sort( $reasons );

		return substr( hash( 'sha256', implode( '|', [ $owner, $version, implode( ',', $reasons ) ] ) ), 0, 16 );
	}

	/**
	 * @dataProvider reports
	 * @param array<string,mixed> $report
	 */
	public function test_report_cause_is_the_token_the_notice_used_for_its_dismissals_and_reads_no_plugin_header( array $report ): void {
		$GLOBALS['stonewright_test_get_plugins_calls'] = 0;

		$cause = McpRuntimeStatus::report_cause( $report );

		self::assertSame( 0, $GLOBALS['stonewright_test_get_plugins_calls'] );
		$status = McpRuntimeStatus::from_report( $report );
		self::assertSame( self::release_token( $status['adapter_owner'], $status['adapter_version'], $status['blocking_reasons'] ), $cause );
	}

	public function test_the_cause_of_an_abilities_api_block_has_no_owner_and_no_version(): void {
		$report = self::report( false, 'plugin:foreign-seo', '0.7.1', [ 'abilities_registry_abi_incompatible' ] );

		self::assertSame( self::release_token( '', '', [ 'abilities_registry_abi_incompatible' ] ), McpRuntimeStatus::report_cause( $report ) );
		self::assertNotSame( self::release_token( 'plugin:foreign-seo', '0.7.1', [ 'abilities_registry_abi_incompatible' ] ), McpRuntimeStatus::report_cause( $report ) );
	}

	public function test_another_owner_version_or_reason_is_another_cause(): void {
		$base = McpRuntimeStatus::report_cause( self::report( false, 'plugin:foreign-seo', '0.4.0', [ 'adapter_abi_incompatible' ] ) );

		self::assertNotSame( $base, McpRuntimeStatus::report_cause( self::report( false, 'plugin:other', '0.4.0', [ 'adapter_abi_incompatible' ] ) ) );
		self::assertNotSame( $base, McpRuntimeStatus::report_cause( self::report( false, 'plugin:foreign-seo', '0.3.0', [ 'adapter_abi_incompatible' ] ) ) );
		self::assertNotSame( $base, McpRuntimeStatus::report_cause( self::report( false, 'plugin:foreign-seo', '0.4.0', [ 'adapter_unavailable' ] ) ) );
	}

	public function test_state_without_a_report_reads_the_preflight_of_the_request(): void {
		self::assertSame( 'ok', McpRuntimeStatus::state() );
		( new \ReflectionProperty( McpAbilitiesCompatibilityPreflight::class, 'current' ) )->setValue( null, self::report( false, 'plugin:foreign-seo', '0.4.0', [ 'adapter_abi_incompatible' ] ) );

		self::assertSame( 'blocked', McpRuntimeStatus::state() );
	}

	public function test_stonewrights_own_adapter_is_named_with_its_version(): void {
		$status = McpRuntimeStatus::from_report( self::report( true, 'plugin:stonewright', '0.6.1' ) );

		self::assertSame( 'The MCP adapter bundled with Stonewright (version 0.6.1) serves the MCP route.', $status['summary'] );
	}

	public function test_another_plugins_adapter_outside_the_tested_range_says_so_and_names_the_range(): void {
		$below = McpRuntimeStatus::from_report( self::report( true, 'plugin:foreign-seo', '0.5.0', [], [], true ) );
		$above = McpRuntimeStatus::from_report( self::report( true, 'plugin:foreign-seo', '0.8.1', [], [], true ) );

		foreach ( [ $below, $above ] as $status ) {
			self::assertSame( 'foreign_adapter', $status['state'], 'it is used, not blocked' );
			self::assertStringContainsString( 'outside the range Stonewright is tested with', $status['summary'] );
			self::assertStringContainsString( '0.6.1', $status['summary'] );
			self::assertStringContainsString( '0.8.0', $status['summary'] );
		}
	}

	public function test_another_plugins_adapter_inside_the_tested_range_gets_no_range_sentence(): void {
		$status = McpRuntimeStatus::from_report( self::report( true, 'plugin:foreign-seo', '0.7.2', [], [], true ) );

		self::assertStringNotContainsString( 'outside the range', $status['summary'] );
	}}
