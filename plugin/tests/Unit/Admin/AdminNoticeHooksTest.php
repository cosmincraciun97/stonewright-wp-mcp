<?php
declare( strict_types=1 );

namespace Stonewright\WpMcp\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;

/**
 * A new admin notice cannot skip the screen rule. The files under plugin/ that hook `admin_notices` or
 * `network_admin_notices` are pinned here, each with the rule its notice follows, and the files that print a notice
 * must apply that rule. Adding a notice means adding it to this list on purpose.
 *
 * @coversNothing
 */
final class AdminNoticeHooksTest extends TestCase {

	/** Stonewright's own screens: AdminScreens::is_stonewright_screen(). */
	private const OWN_SCREENS = 'own screens';

	/** The Plugins screen: printed while Stonewright cannot run, so no Stonewright screen exists. */
	private const PLUGINS_SCREEN = 'plugins screen';

	/** Every admin screen: the rescue helper's safe mode banner, which must work without the plugin. */
	private const EVERY_SCREEN = 'every screen';

	/** @var array<string, string> The files that hook a notice, and the rule of the notice each one hooks. */
	private const HOOKS = [
		'includes/Admin/AdminBootstrap.php'                             => self::OWN_SCREENS,
		'includes/Admin/DuplicateCopies.php'                            => self::OWN_SCREENS,
		'includes/Authorization/WordPress/AuthorizationLifecycle.php'   => self::OWN_SCREENS,
		'includes/Authorization/WordPress/KeyRecoveryNotice.php'        => self::OWN_SCREENS,
		'includes/Core/McpRuntimeNotice.php'                            => self::OWN_SCREENS,
		'includes/Core/PluginRegistration.php'                          => self::OWN_SCREENS,
		'includes/Core/RescueBootstrap.php'                             => self::OWN_SCREENS,
		'includes/Core/VendorGuard.php'                                 => self::OWN_SCREENS,
		'stonewright.php'                                               => self::PLUGINS_SCREEN,
		'mu/stonewright-rescue.php'                                     => self::EVERY_SCREEN,
	];

	/** @var list<string> The files that print a notice of the first kind. They apply the shared rule. */
	private const PRINTERS = [
		'includes/Admin/AdminBootstrap.php',
		'includes/Admin/DuplicateCopies.php',
		'includes/Authorization/WordPress/KeyRecoveryNotice.php',
		'includes/Core/McpRuntimeNotice.php',
		'includes/Core/PluginRegistration.php',
		'includes/Core/RescueInstaller.php',
		'includes/Core/VendorGuard.php',
		'includes/Sandbox/CrashRecovery.php',
	];

	/** @var list<string> The files that print a notice on the Plugins screen. They name it. */
	private const PLUGINS_SCREEN_PRINTERS = [
		'stonewright.php',
		'includes/Support/Requirements.php',
	];

	private static function root(): string {
		return dirname( __DIR__, 3 );
	}

	/** @return list<string> The paths under plugin/, relative to it, that add an action on one of the notice hooks. */
	private static function hooking_files(): array {
		$root  = self::root();
		$found = [];
		$files = new \RecursiveIteratorIterator(
			new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
				static function ( \SplFileInfo $file ): bool {
					return ! in_array( $file->getFilename(), [ 'vendor', 'tests', 'node_modules', '.git' ], true );
				}
			)
		);
		foreach ( $files as $file ) {
			if ( ! $file instanceof \SplFileInfo || 'php' !== $file->getExtension() ) {
				continue;
			}
			$source = (string) file_get_contents( $file->getPathname() );
			if ( 1 === preg_match( '/add_action\(\s*[\'"](?:network_)?admin_notices[\'"]/', $source ) ) {
				$found[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
			}
		}
		sort( $found );

		return $found;
	}

	private static function source( string $relative ): string {
		return (string) file_get_contents( self::root() . '/' . $relative );
	}

	public function test_the_files_that_hook_a_notice_are_the_pinned_ones(): void {
		$expected = array_keys( self::HOOKS );
		sort( $expected );

		self::assertSame(
			$expected,
			self::hooking_files(),
			'A file that hooks admin_notices or network_admin_notices must be listed here with the screen rule of its notice, and the notice must follow it (Admin\AdminScreens).'
		);
	}

	public function test_every_notice_that_belongs_on_stonewright_screens_applies_the_shared_rule(): void {
		foreach ( self::PRINTERS as $file ) {
			self::assertTrue( str_contains( self::source( $file ), 'AdminScreens::is_stonewright_screen' ), $file . ' applies the shared screen rule.' );
		}
	}

	public function test_no_notice_matches_a_screen_by_a_loose_word(): void {
		foreach ( array_merge( self::PRINTERS, [ 'includes/Admin/AdminScreens.php' ] ) as $file ) {
			self::assertDoesNotMatchRegularExpression( '/str_contains\(\s*\$[a-z_]*(screen|id)[a-z_]*\s*,\s*\'stonewright\'/i', self::source( $file ), $file );
		}
	}

	public function test_the_two_notices_printed_while_stonewright_cannot_run_name_the_plugins_screen(): void {
		foreach ( self::PLUGINS_SCREEN_PRINTERS as $file ) {
			$source = self::source( $file );
			self::assertTrue( str_contains( $source, "'plugins'" ), $file . ' names the Plugins screen.' );
			self::assertTrue( str_contains( $source, "'plugins-network'" ), $file . ' names the Plugins screen of the network admin.' );
			self::assertFalse( str_contains( $source, "'dashboard'" ), $file . ' no longer shows on the Dashboard.' );
		}
	}

	public function test_the_safe_mode_banner_of_the_rescue_helper_stays_on_every_screen(): void {
		$source = self::source( 'mu/stonewright-rescue.php' );

		self::assertSame( self::EVERY_SCREEN, self::HOOKS['mu/stonewright-rescue.php'] );
		self::assertTrue( str_contains( $source, "add_action( 'admin_notices', [ __CLASS__, 'render_notice' ] );" ) );
		self::assertTrue( str_contains( $source, "add_action( 'network_admin_notices', [ __CLASS__, 'render_notice' ] );" ) );
		self::assertFalse( str_contains( $source, 'get_current_screen' ), 'The banner has no screen rule: it is the way out of safe mode.' );
	}

	public function test_the_rescue_notice_is_no_longer_hooked_in_the_network_admin(): void {
		// No Stonewright menu exists in the network admin, so a notice that follows the rule could never print there.
		self::assertFalse( str_contains( self::source( 'includes/Core/RescueBootstrap.php' ), "'network_admin_notices'" ) );
	}
}
