<?php
declare( strict_types=1 );

namespace Stonewright\WpMcp\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Stonewright\WpMcp\Core\McpAbilitiesCompatibilityPreflight;
use Stonewright\WpMcp\Core\McpDefaultServerGuard;
use Stonewright\WpMcp\Core\McpServerComponents;
use Stonewright\WpMcp\Core\PluginRegistration;

/**
 * The adapter's default server lists three tools, abilities the adapter registers on `wp_abilities_api_init`.
 * Adapter 0.6 attaches that registration when it reads the creation filter; adapter 0.7 attaches it earlier and
 * reads the filter again from inside the hook. WordPress counts an action before it runs the callbacks, so
 * inside the hook the counter is already 1. The guard therefore has to tell "while the hook runs" from "after
 * it ran", and it has to leave the server out where the hook never fires (the Abilities API package that
 * WordPress 6.7 and 6.8 use has no `wp_has_ability()` and fires another action).
 *
 * The stub bootstrap cannot show the order in which WordPress asks the questions; the matrix script
 * (scripts/mcp-adapter-matrix.php) does, on a real WordPress. These tests pin the decision table.
 *
 * @covers \Stonewright\WpMcp\Core\McpDefaultServerGuard
 * @covers \Stonewright\WpMcp\Core\PluginRegistration::maybe_boot_mcp_adapter
 * @uses \Stonewright\WpMcp\Core\McpServerComponents
 */
final class McpDefaultServerGuardTest extends TestCase {

	private const HOOK = 'wp_abilities_api_init';

	protected function setUp(): void {
		$this->reset_state();
	}

	protected function tearDown(): void {
		$this->reset_state();
		McpAbilitiesCompatibilityPreflight::reset_for_tests();
	}

	private function reset_state(): void {
		$GLOBALS['stonewright_test_filters']     = [];
		$GLOBALS['stonewright_test_actions']     = [];
		$GLOBALS['stonewright_test_did_actions'] = [];
		$GLOBALS['stonewright_test_doing_action'] = [];
	}

	/** A registry lookup that must not be asked: asking it can build the abilities registry as a side effect. */
	private static function lookup_that_must_not_be_asked(): callable {
		return static function ( string $name ): bool {
			self::fail( 'The registry was asked about ' . $name . ' before the abilities hook fired.' );
		};
	}

	/** @return array<string,array{0:list<string>}> */
	public static function registered_tools(): array {
		return [
			'only discover-abilities' => [ [ 'mcp-adapter/discover-abilities' ] ],
			'only get-ability-info'   => [ [ 'mcp-adapter/get-ability-info' ] ],
			'only execute-ability'    => [ [ 'mcp-adapter/execute-ability' ] ],
			'all three'               => [ McpDefaultServerGuard::TOOLS ],
		];
	}

	public function test_a_site_that_turned_the_default_server_off_keeps_it_off(): void {
		foreach ( [ 0, 1 ] as $fired ) {
			$GLOBALS['stonewright_test_did_actions'][ self::HOOK ] = $fired;

			self::assertFalse( McpDefaultServerGuard::decide( false, static fn (): bool => true ) );
		}
		self::assertFalse( McpDefaultServerGuard::permit( false ) );
	}

	public function test_an_abilities_api_without_wp_has_ability_gets_no_default_server(): void {
		// WordPress 6.7 and 6.8 with the bundled package: the hook is never fired, so the tools can never be registered.
		self::assertFalse( McpDefaultServerGuard::decide( true, null ) );
		$GLOBALS['stonewright_test_did_actions'][ self::HOOK ] = 1;
		self::assertFalse( McpDefaultServerGuard::decide( true, null ) );
	}

	public function test_before_the_abilities_hook_the_server_is_permitted_and_the_registry_is_not_asked(): void {
		self::assertTrue( McpDefaultServerGuard::decide( true, self::lookup_that_must_not_be_asked() ) );
	}

	public function test_during_the_abilities_hook_the_server_is_permitted_and_the_registry_is_not_asked(): void {
		$GLOBALS['stonewright_test_did_actions'][ self::HOOK ]   = 1;
		$GLOBALS['stonewright_test_doing_action'][ self::HOOK ] = true;

		self::assertTrue( McpDefaultServerGuard::decide( true, self::lookup_that_must_not_be_asked() ) );
	}

	/**
	 * @dataProvider registered_tools
	 *
	 * @param list<string> $registered
	 */
	public function test_after_the_abilities_hook_the_server_is_permitted_when_any_of_its_tools_is_registered( array $registered ): void {
		$GLOBALS['stonewright_test_did_actions'][ self::HOOK ] = 1;

		self::assertTrue( McpDefaultServerGuard::decide( true, static fn ( string $name ): bool => in_array( $name, $registered, true ) ) );
	}

	public function test_after_the_abilities_hook_the_server_is_left_out_when_none_of_its_tools_is_registered(): void {
		$GLOBALS['stonewright_test_did_actions'][ self::HOOK ] = 1;
		$asked = [];

		self::assertFalse(
			McpDefaultServerGuard::decide(
				true,
				static function ( string $name ) use ( &$asked ): bool {
					$asked[] = $name;
					return false;
				}
			)
		);
		self::assertSame( McpDefaultServerGuard::TOOLS, $asked, 'every tool is asked about before the server is refused' );
	}

	public function test_the_tool_names_are_the_ones_every_adapter_release_gives_its_default_server(): void {
		self::assertSame(
			[ 'mcp-adapter/discover-abilities', 'mcp-adapter/get-ability-info', 'mcp-adapter/execute-ability' ],
			McpDefaultServerGuard::TOOLS
		);
	}

	public function test_booting_the_adapter_attaches_the_guard_and_the_config_filter(): void {
		$plugin_root = dirname( __DIR__, 3 );
		require_once $plugin_root . '/vendor/wordpress/abilities-api/includes/abilities-api/class-wp-ability.php';
		require_once $plugin_root . '/vendor/wordpress/abilities-api/includes/abilities-api/class-wp-abilities-registry.php';
		McpAbilitiesCompatibilityPreflight::reset_for_tests();

		PluginRegistration::maybe_boot_mcp_adapter();

		$guard = $GLOBALS['stonewright_test_filters']['mcp_adapter_create_default_server'] ?? null;
		self::assertSame( [ McpDefaultServerGuard::class, 'permit' ], $guard );
		self::assertSame(
			[ McpServerComponents::class, 'filter_default_server_config' ],
			$GLOBALS['stonewright_test_filters'][ McpServerComponents::CONFIG_FILTER ] ?? null
		);
	}
}
