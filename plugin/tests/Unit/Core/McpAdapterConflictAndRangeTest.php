<?php
declare( strict_types=1 );

namespace Stonewright\WpMcp\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Stonewright\WpMcp\Core\McpAbilitiesCompatibilityPreflight;
use Stonewright\WpMcp\Core\PluginRegistration;

/**
 * An adapter Stonewright cannot use is written to the log once per cause, not on every request, and the range of
 * adapter versions Stonewright is tested with is stated once, in the code and in the matrix that proves it.
 *
 * @covers \Stonewright\WpMcp\Core\McpAbilitiesCompatibilityPreflight
 * @covers \Stonewright\WpMcp\Core\PluginRegistration::maybe_boot_mcp_adapter
 */
final class McpAdapterConflictAndRangeTest extends TestCase {

	private const OPTION = 'stonewright_mcp_conflict_logged';

	private string $log = '';

	protected function setUp(): void {
		McpAbilitiesCompatibilityPreflight::reset_for_tests();
		$GLOBALS['stonewright_test_options']         = [ 'active_plugins' => [ 'stonewright/stonewright.php' ] ];
		$GLOBALS['stonewright_test_option_autoload'] = [];
		$GLOBALS['stonewright_test_actions']         = [];
		$GLOBALS['stonewright_test_get_plugins_calls'] = 0;
		$this->log                                   = (string) tempnam( sys_get_temp_dir(), 'sw-log' );
		$this->previous_log                          = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $this->log );
	}

	private string $previous_log = '';

	protected function tearDown(): void {
		ini_set( 'error_log', $this->previous_log );
		@unlink( $this->log );
		McpAbilitiesCompatibilityPreflight::reset_for_tests();
		$GLOBALS['stonewright_test_options']         = [];
		$GLOBALS['stonewright_test_option_autoload'] = [];
		$GLOBALS['stonewright_test_actions']         = [];
	}

	/** @return array<string,mixed> */
	private static function blocked( string $owner, string $version, string $reason = 'adapter_abi_incompatible' ): array {
		return [
			'compatible'       => false,
			'adapter'          => [ 'selected_owner' => $owner, 'selected_version' => $version ],
			'blocking_reasons' => [ $reason ],
		];
	}

	private function logged_lines(): int {
		return count( array_filter( explode( "\n", (string) file_get_contents( $this->log ) ), static fn ( string $line ): bool => str_contains( $line, 'mcp_adapter_ownership_conflict' ) ) );
	}

	public function test_a_conflict_is_logged_once_for_a_cause(): void {
		$report = self::blocked( 'plugin:foreign-seo', '0.4.0' );

		McpAbilitiesCompatibilityPreflight::log_conflict_once( $report );
		McpAbilitiesCompatibilityPreflight::log_conflict_once( $report );
		McpAbilitiesCompatibilityPreflight::log_conflict_once( $report );

		self::assertSame( 1, $this->logged_lines() );
		self::assertTrue( $GLOBALS['stonewright_test_option_autoload'][ self::OPTION ] ?? false, 'autoloaded: read in the blocked state only' );
	}

	public function test_another_cause_is_logged_again(): void {
		McpAbilitiesCompatibilityPreflight::log_conflict_once( self::blocked( 'plugin:foreign-seo', '0.4.0' ) );
		McpAbilitiesCompatibilityPreflight::log_conflict_once( self::blocked( 'plugin:foreign-seo', '0.4.1' ) );
		McpAbilitiesCompatibilityPreflight::log_conflict_once( self::blocked( 'plugin:other', '0.4.1' ) );

		self::assertSame( 3, $this->logged_lines() );
	}

	public function test_the_same_cause_is_logged_again_after_a_plugin_or_theme_change(): void {
		McpAbilitiesCompatibilityPreflight::register();
		$report = self::blocked( 'plugin:foreign-seo', '0.4.0' );
		McpAbilitiesCompatibilityPreflight::log_conflict_once( $report );

		foreach ( [ 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'switch_theme' ] as $hook ) {
			do_action( $hook, 'some/plugin.php', false );
			self::assertSame( '', $GLOBALS['stonewright_test_options'][ self::OPTION ], $hook . ' forgets the logged cause' );
			McpAbilitiesCompatibilityPreflight::log_conflict_once( $report );
		}

		self::assertSame( 5, $this->logged_lines() );
	}

	public function test_the_cause_is_computed_without_reading_the_plugin_headers(): void {
		McpAbilitiesCompatibilityPreflight::log_conflict_once( self::blocked( 'plugin:foreign-seo', '0.4.0' ) );

		self::assertSame( 0, $GLOBALS['stonewright_test_get_plugins_calls'] );
	}

	public function test_booting_with_an_unusable_adapter_logs_it_once_not_on_every_request(): void {
		McpAbilitiesCompatibilityPreflight::set_inspector( static fn (): array => self::blocked( 'plugin:foreign-seo', '0.4.0' ) );

		PluginRegistration::maybe_boot_mcp_adapter();
		McpAbilitiesCompatibilityPreflight::reset_for_tests();
		McpAbilitiesCompatibilityPreflight::set_inspector( static fn (): array => self::blocked( 'plugin:foreign-seo', '0.4.0' ) );
		PluginRegistration::maybe_boot_mcp_adapter();

		self::assertSame( 1, $this->logged_lines() );
	}

	// -- the range ---------------------------------------------------------------------------------------------------

	/** @return array<string,array{0:string,1:bool}> */
	public static function versions(): array {
		return [
			'the oldest tested'        => [ '0.6.1', true ],
			'a tested patch release'   => [ '0.7.2', true ],
			'an untested patch release' => [ '0.7.9', true ],
			'below the first tested'   => [ '0.6.0', false ],
			'the lowest accepted'      => [ '0.5.0', false ],
			'the next minor line'      => [ '0.8.0', false ],
			'a pre-release of the next minor line'     => [ '0.8.0-beta.1', false ],
			'a release candidate of the next minor line' => [ '0.8.0-RC1', false ],
			'build metadata on the next minor line'    => [ '0.8.0+build.5', false ],
			'a pre-release of the oldest tested'       => [ '0.6.1-beta', false ],
			'a pre-release inside the range'           => [ '0.7.3-beta.1', true ],
			'build metadata inside the range'          => [ '0.7.2+build.1', true ],
			'a later line'             => [ '1.2.0', false ],
			'not a version'            => [ 'dev-main', false ],
			'empty'                    => [ '', false ],
		];
	}

	/** @dataProvider versions */
	public function test_the_tested_range_runs_from_the_first_tested_version_up_to_the_next_minor_line( string $version, bool $tested ): void {
		self::assertSame( $tested, McpAbilitiesCompatibilityPreflight::adapter_version_is_tested( $version ) );
	}

	public function test_the_tested_versions_are_the_ones_the_matrix_runs_and_the_bundled_one(): void {
		$tags = json_decode( (string) file_get_contents( dirname( __DIR__, 4 ) . '/scripts/mcp-adapter-matrix/tags.json' ), true );
		self::assertIsArray( $tags );
		$matrix = array_values( array_map( static fn ( array $entry ): string => (string) $entry['version'], (array) $tags['adapters'] ) );
		self::assertSame( $matrix, McpAbilitiesCompatibilityPreflight::TESTED_ADAPTER_VERSIONS );

		$lock = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/composer.lock' ), true );
		self::assertIsArray( $lock );
		$bundled = '';
		foreach ( (array) $lock['packages'] as $package ) {
			if ( 'wordpress/mcp-adapter' === ( $package['name'] ?? '' ) ) {
				$bundled = ltrim( (string) $package['version'], 'v' );
			}
		}
		self::assertContains( $bundled, McpAbilitiesCompatibilityPreflight::TESTED_ADAPTER_VERSIONS, 'the adapter Stonewright bundles is one the matrix runs' );
		self::assertSame( '0.8.0', McpAbilitiesCompatibilityPreflight::TESTED_ADAPTER_BELOW );
	}

	/** @param array<string,mixed> $adapter @return list<string> */
	private static function warning_codes( array $adapter ): array {
		$method = new \ReflectionMethod( McpAbilitiesCompatibilityPreflight::class, 'adapter_warnings' );

		return array_column( (array) $method->invoke( null, $adapter ), 'code' );
	}

	public function test_another_plugins_adapter_outside_the_range_is_warned_about_and_not_blocked(): void {
		self::assertContains( 'untested_mcp_adapter_version', self::warning_codes( [ 'foreign_runtime' => true, 'selected_owner' => 'plugin:foreign-seo', 'selected_version' => '0.5.0' ] ) );
		self::assertContains( 'untested_mcp_adapter_version', self::warning_codes( [ 'foreign_runtime' => true, 'selected_owner' => 'plugin:foreign-seo', 'selected_version' => '0.8.1' ] ) );
	}

	public function test_an_adapter_inside_the_range_and_stonewrights_own_get_no_untested_warning(): void {
		self::assertNotContains( 'untested_mcp_adapter_version', self::warning_codes( [ 'foreign_runtime' => true, 'selected_owner' => 'plugin:foreign-seo', 'selected_version' => '0.7.2' ] ) );
		self::assertSame( [], self::warning_codes( [ 'foreign_runtime' => false, 'selected_owner' => 'plugin:stonewright', 'selected_version' => '0.5.0' ] ) );
	}
}
