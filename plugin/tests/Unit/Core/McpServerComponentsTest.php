<?php
declare( strict_types=1 );

namespace Stonewright\WpMcp\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Stonewright\WpMcp\Core\McpAbilitiesCompatibilityPreflight;
use Stonewright\WpMcp\Core\McpDefaultServerGuard;
use Stonewright\WpMcp\Core\McpServerComponents;

/**
 * A server the adapter builds must never list an ability that is not registered: the adapter writes an error
 * to the log for each such name, on every request. The filter on the default server's configuration drops
 * those names whatever the adapter version or the plugin that added them; the record keeps what was left out,
 * once per fingerprint, for the Troubleshoot page.
 *
 * @covers \Stonewright\WpMcp\Core\McpServerComponents
 */
final class McpServerComponentsTest extends TestCase {

	private const OPTION = 'stonewright_mcp_dropped_components';

	/** @var int How many times the option was read while it did not exist, and how many times it was written. */
	private int $missing_reads = 0;
	private int $writes        = 0;

	protected function setUp(): void {
		McpServerComponents::reset_for_tests();
		McpAbilitiesCompatibilityPreflight::reset_for_tests();
		$GLOBALS['stonewright_test_options']     = [];
		$GLOBALS['stonewright_test_filters']     = [];
		$GLOBALS['stonewright_test_actions']     = [];
		$this->missing_reads                     = 0;
		$this->writes                            = 0;
		// The stub bootstrap runs one callable per filter name: these spies see the option being read while it
		// does not exist, and written.
		$GLOBALS['stonewright_test_filters'][ 'default_option_' . self::OPTION ] = function ( $value ) {
			++$this->missing_reads;
			return $value;
		};
		$GLOBALS['stonewright_test_filters'][ 'pre_update_option_' . self::OPTION ] = function ( $value ) {
			++$this->writes;
			return $value;
		};
	}

	protected function tearDown(): void {
		McpServerComponents::reset_for_tests();
		McpAbilitiesCompatibilityPreflight::reset_for_tests();
		$GLOBALS['stonewright_test_options'] = [];
		$GLOBALS['stonewright_test_filters'] = [];
		$GLOBALS['stonewright_test_actions'] = [];
	}

	/** @param list<string> $registered */
	private static function registry_of( array $registered ): \Closure {
		return static fn ( string $name ): bool => in_array( $name, $registered, true );
	}

	/** @param array<string,mixed> $overrides @return array<string,mixed> */
	private static function config( array $overrides = [] ): array {
		return $overrides + [
			'server_id' => 'mcp-adapter-default-server',
			'tools'     => McpDefaultServerGuard::TOOLS,
			'resources' => [],
			'prompts'   => [],
		];
	}

	private static function adapter_report( string $owner, string $version ): void {
		( new \ReflectionProperty( McpAbilitiesCompatibilityPreflight::class, 'current' ) )->setValue(
			null,
			[ 'compatible' => true, 'adapter' => [ 'selected_owner' => $owner, 'selected_version' => $version ] ]
		);
	}

	/** @return array<string,mixed> */
	private static function stored(): array {
		$stored = $GLOBALS['stonewright_test_options'][ self::OPTION ] ?? [];

		return is_array( $stored ) ? $stored : [];
	}

	/** One drop, then the request's flush. */
	private function leave_out_one_tool( string $name = 'acme/missing' ): void {
		McpServerComponents::set_lookup( self::registry_of( [] ) );
		McpServerComponents::filter_default_server_config( self::config( [ 'tools' => [ $name ] ] ) );
		McpServerComponents::flush();
	}

	// -- the filter on the default server's configuration ----------------------------------------------------------

	public function test_a_value_that_is_not_an_array_is_returned_untouched(): void {
		McpServerComponents::set_lookup( self::registry_of( [] ) );

		self::assertSame( 'x', McpServerComponents::filter_default_server_config( 'x' ) );
		self::assertNull( McpServerComponents::filter_default_server_config( null ) );
	}

	public function test_without_a_way_to_ask_the_registry_the_config_is_returned_untouched(): void {
		McpServerComponents::set_lookup( null );
		$config = self::config( [ 'tools' => [ 'acme/missing' ] ] );

		self::assertSame( $config, McpServerComponents::filter_default_server_config( $config ) );
	}

	public function test_a_missing_tool_is_dropped_and_the_others_keep_their_order(): void {
		McpServerComponents::set_lookup( self::registry_of( [ 'a/one', 'a/three' ] ) );

		$config = McpServerComponents::filter_default_server_config( self::config( [ 'tools' => [ 'a/one', 'a/two', 'a/three' ] ] ) );

		self::assertSame( [ 'a/one', 'a/three' ], $config['tools'] );
	}

	public function test_missing_resources_and_prompts_are_dropped_too(): void {
		McpServerComponents::set_lookup( self::registry_of( [ 'a/res', 'a/prompt' ] ) );

		$config = McpServerComponents::filter_default_server_config(
			self::config(
				[
					'tools'     => [ 'a/res' ],
					'resources' => [ 'a/res', 'a/gone' ],
					'prompts'   => [ 'a/gone', 'a/prompt' ],
				]
			)
		);

		self::assertSame( [ 'a/res' ], $config['resources'] );
		self::assertSame( [ 'a/prompt' ], $config['prompts'] );
	}

	public function test_an_absent_tools_key_becomes_the_three_default_names_filtered(): void {
		// The adapter merges the filtered array with its defaults, so a key that is left out would come back whole.
		McpServerComponents::set_lookup( self::registry_of( [ 'mcp-adapter/execute-ability' ] ) );

		$config = McpServerComponents::filter_default_server_config( [ 'server_id' => 'mcp-adapter-default-server' ] );

		self::assertSame( [ 'mcp-adapter/execute-ability' ], $config['tools'] );
	}

	public function test_a_list_that_loses_every_entry_stays_in_the_config_as_an_empty_list(): void {
		McpServerComponents::set_lookup( self::registry_of( [] ) );

		$config = McpServerComponents::filter_default_server_config( self::config() );

		self::assertArrayHasKey( 'tools', $config );
		self::assertSame( [], $config['tools'] );
	}

	public function test_a_prompt_that_is_an_existing_class_and_an_entry_that_is_not_a_string_stay(): void {
		McpServerComponents::set_lookup( self::registry_of( [] ) );
		$builder = new \stdClass();

		$config = McpServerComponents::filter_default_server_config(
			self::config( [ 'tools' => [ $builder ], 'prompts' => [ \ArrayObject::class, 'Not\\A\\Class\\Anywhere', $builder ] ] )
		);

		self::assertSame( [ $builder ], $config['tools'] );
		self::assertSame( [ \ArrayObject::class, $builder ], $config['prompts'] );
	}

	public function test_a_class_name_does_not_keep_a_tool(): void {
		McpServerComponents::set_lookup( self::registry_of( [] ) );

		$config = McpServerComponents::filter_default_server_config( self::config( [ 'tools' => [ \ArrayObject::class ] ] ) );

		self::assertSame( [], $config['tools'] );
	}

	// -- the names of a server Stonewright builds ------------------------------------------------------------------

	public function test_only_registered_drops_the_names_that_are_not_registered(): void {
		McpServerComponents::set_lookup( self::registry_of( [ 'a/one', 'a/three' ] ) );

		self::assertSame( [ 'a/one', 'a/three' ], McpServerComponents::only_registered( [ 'a/one', 'a/two', 'a/three' ], 'stonewright' ) );
	}

	public function test_only_registered_returns_the_names_when_there_is_no_abilities_api_to_ask(): void {
		if ( function_exists( 'wp_get_abilities' ) ) {
			self::markTestSkipped( 'Another test of this process defined an Abilities API.' );
		}
		McpServerComponents::set_lookup( null );

		self::assertSame( [ 'a/one', 'a/two' ], McpServerComponents::only_registered( [ 'a/one', 'a/two' ], 'stonewright' ) );
	}

	// -- the record ------------------------------------------------------------------------------------------------

	public function test_nothing_is_read_or_written_when_nothing_was_left_out(): void {
		McpServerComponents::set_lookup( self::registry_of( [ 'a/one' ] ) );
		McpServerComponents::filter_default_server_config( self::config( [ 'tools' => [ 'a/one' ] ] ) );
		McpServerComponents::only_registered( [ 'a/one' ], 'stonewright' );

		McpServerComponents::flush();

		self::assertSame( 0, $this->missing_reads );
		self::assertSame( 0, $this->writes );
		self::assertArrayNotHasKey( self::OPTION, $GLOBALS['stonewright_test_options'] );
	}

	public function test_what_was_left_out_is_recorded_with_the_adapter_that_was_loaded(): void {
		self::adapter_report( 'plugin:acme-forms', '0.7.1' );
		McpServerComponents::set_lookup( self::registry_of( [] ) );
		McpServerComponents::filter_default_server_config( self::config( [ 'tools' => [ 'acme/missing', 'acme/gone' ] ] ) );

		McpServerComponents::flush();

		$records = array_values( self::stored() );
		self::assertCount( 1, $records );
		self::assertSame( 'mcp-adapter-default-server', $records[0]['server'] );
		self::assertSame( 'tools', $records[0]['kind'] );
		self::assertSame( [ 'acme/gone', 'acme/missing' ], $records[0]['names'] );
		self::assertSame( 2, $records[0]['count'] );
		self::assertSame( 'plugin:acme-forms', $records[0]['adapter_owner'] );
		self::assertSame( '0.7.1', $records[0]['adapter_version'] );
		self::assertSame( $records[0]['first_seen'], $records[0]['last_seen'] );
		self::assertTrue( $GLOBALS['stonewright_test_option_autoload'][ self::OPTION ] ?? false, 'autoloaded by its writer' );
	}

	public function test_a_record_keeps_ten_names_and_the_full_count(): void {
		$names = [];
		for ( $i = 1; $i <= 14; $i++ ) {
			$names[] = sprintf( 'acme/tool-%02d', $i );
		}
		McpServerComponents::set_lookup( self::registry_of( [] ) );
		McpServerComponents::filter_default_server_config( self::config( [ 'tools' => $names ] ) );

		McpServerComponents::flush();

		$record = array_values( self::stored() )[0];
		self::assertCount( 10, $record['names'] );
		self::assertSame( 14, $record['count'] );
	}

	public function test_the_same_fingerprint_is_written_once_within_a_day(): void {
		$this->leave_out_one_tool();
		$this->leave_out_one_tool();
		$this->leave_out_one_tool();

		self::assertSame( 1, $this->writes );
		self::assertCount( 1, self::stored() );
	}

	public function test_the_same_fingerprint_is_written_again_after_a_day(): void {
		$this->leave_out_one_tool();
		$fingerprint = array_key_first( self::stored() );
		$GLOBALS['stonewright_test_options'][ self::OPTION ][ $fingerprint ]['last_seen'] = time() - DAY_IN_SECONDS - 5;
		$old = self::stored()[ $fingerprint ]['last_seen'];

		$this->leave_out_one_tool();

		self::assertSame( 2, $this->writes );
		self::assertGreaterThan( $old, self::stored()[ $fingerprint ]['last_seen'] );
		self::assertCount( 1, self::stored() );
	}

	public function test_another_adapter_version_is_another_fingerprint(): void {
		self::adapter_report( 'plugin:acme-forms', '0.7.1' );
		$this->leave_out_one_tool();
		self::adapter_report( 'plugin:acme-forms', '0.7.2' );
		$this->leave_out_one_tool();

		self::assertCount( 2, self::stored() );
	}

	public function test_a_sixth_fingerprint_is_not_stored_and_does_not_cause_a_write(): void {
		for ( $i = 1; $i <= McpServerComponents::MAX_RECORDS; $i++ ) {
			$this->leave_out_one_tool( 'acme/missing-' . $i );
		}
		$writes = $this->writes;

		$this->leave_out_one_tool( 'acme/missing-6' );
		$this->leave_out_one_tool( 'acme/missing-7' );

		self::assertCount( McpServerComponents::MAX_RECORDS, self::stored() );
		self::assertSame( $writes, $this->writes, 'a full list takes no new record and so writes nothing' );
	}

	public function test_a_record_not_seen_for_seven_days_is_removed_on_the_next_write(): void {
		$this->leave_out_one_tool( 'acme/old' );
		$old = array_key_first( self::stored() );
		$GLOBALS['stonewright_test_options'][ self::OPTION ][ $old ]['last_seen'] = time() - McpServerComponents::KEEP_SECONDS - 60;

		$this->leave_out_one_tool( 'acme/new' );

		self::assertArrayNotHasKey( $old, self::stored() );
		self::assertCount( 1, self::stored() );
	}

	public function test_records_hides_what_expired_and_forget_empties_the_list(): void {
		$this->leave_out_one_tool( 'acme/old' );
		$this->leave_out_one_tool( 'acme/new' );
		$old = array_key_first( self::stored() );
		$GLOBALS['stonewright_test_options'][ self::OPTION ][ $old ]['last_seen'] = time() - McpServerComponents::KEEP_SECONDS - 60;

		$records = McpServerComponents::records();

		self::assertCount( 1, $records );
		self::assertSame( [ 'acme/new' ], $records[0]['names'] );

		McpServerComponents::forget();

		self::assertSame( [], self::stored() );
		self::assertSame( [], McpServerComponents::records() );
	}

	public function test_a_damaged_option_is_read_as_empty_and_does_not_stop_a_new_record(): void {
		$GLOBALS['stonewright_test_options'][ self::OPTION ] = 'not a list';

		$this->leave_out_one_tool();

		self::assertCount( 1, self::stored() );
	}

	public function test_nothing_is_logged_or_thrown_when_the_store_fails(): void {
		$GLOBALS['stonewright_test_update_option_failures'][ self::OPTION ] = true;

		$this->leave_out_one_tool();

		self::assertTrue( true, 'flush() returned' );
		unset( $GLOBALS['stonewright_test_update_option_failures'] );
	}

	// -- wiring ----------------------------------------------------------------------------------------------------

	public function test_register_attaches_the_filter_after_every_other_plugin_and_the_flush_after_every_server(): void {
		McpServerComponents::register();

		self::assertSame( [ McpServerComponents::class, 'filter_default_server_config' ], $GLOBALS['stonewright_test_filters'][ McpServerComponents::CONFIG_FILTER ] );
		$flush = array_values( array_filter( $GLOBALS['stonewright_test_actions']['mcp_adapter_init'] ?? [], static fn ( array $row ): bool => [ McpServerComponents::class, 'flush' ] === $row['callback'] ) );
		self::assertCount( 1, $flush );
		self::assertSame( PHP_INT_MAX, $flush[0]['priority'] );
	}
}
