<?php
declare( strict_types=1 );

namespace Stonewright\WpMcp\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Stonewright\WpMcp\Admin\AdminBootstrap;
use Stonewright\WpMcp\Admin\DuplicateCopies;
use Stonewright\WpMcp\Authorization\WordPress\AuthorizationLifecycle;
use Stonewright\WpMcp\Authorization\WordPress\KeyRecoveryNotice;
use Stonewright\WpMcp\Core\McpRuntimeNotice;
use Stonewright\WpMcp\Core\PluginRegistration;
use Stonewright\WpMcp\Core\RescueInstaller;
use Stonewright\WpMcp\Core\VendorGuard;
use Stonewright\WpMcp\Sandbox\CrashRecovery;
use Stonewright\WpMcp\Support\Requirements;
use Stonewright\WpMcp\Tests\Unit\Admin\Fixtures\NoticeStates;
use Stonewright\WpMcp\Tests\Unit\Admin\Fixtures\StonewrightMenu;

/**
 * Every warning Stonewright prints in wp-admin shows on Stonewright's own screens and on no other: the top-level
 * page and the pages under its menu. The two that are printed while Stonewright cannot run (requirements not met,
 * a second active copy) show on the Plugins screen instead, because no Stonewright screen exists then.
 *
 * @coversNothing
 */
final class AdminNoticeScreensTest extends TestCase {

	private const OWN_SCREENS = [ 'toplevel_page_stonewright', 'stonewright_page_stonewright-troubleshoot' ];

	private const OTHER_SCREENS = [ 'plugins', 'dashboard', 'edit-page', 'options-general', 'admin_page_stonewright-sandbox-library' ];

	protected function setUp(): void {
		StonewrightMenu::register();
		$GLOBALS['stonewright_test_user_caps'] = [ 'manage_options' => true ];
		$GLOBALS['stonewright_test_options']   = [];
		$GLOBALS['stonewright_test_actions']   = [];
	}

	protected function tearDown(): void {
		NoticeStates::cleanup();
		StonewrightMenu::reset();
		$GLOBALS['stonewright_test_user_caps'] = [];
	}

	/** @return array<string, array{0: string}> */
	public static function notices(): array {
		return [
			'N1 production mode with a mode that is not production-safe' => [ 'production_mode' ],
			'N2 a sandbox file crashed'                                 => [ 'sandbox_crash' ],
			'N4 the OAuth keys are missing'                             => [ 'oauth_keys' ],
			'N5 the MCP route is blocked'                               => [ 'mcp_route' ],
			'N6 the domain no longer matches'                           => [ 'domain_mismatch' ],
			'N7 the rescue helper could not be installed'               => [ 'rescue_helper' ],
			'N8 the vendor directory is missing'                        => [ 'vendor_missing' ],
		];
	}

	/** What the callback WordPress runs on admin_notices prints. */
	private static function print_notice( string $notice ): string {
		ob_start();
		switch ( $notice ) {
			case 'production_mode':
				AdminBootstrap::production_mode_mismatch_notice();
				break;
			case 'sandbox_crash':
				CrashRecovery::admin_notice();
				break;
			case 'oauth_keys':
				AuthorizationLifecycle::render_key_notice();
				break;
			case 'mcp_route':
				McpRuntimeNotice::on_admin_notices();
				break;
			case 'domain_mismatch':
				PluginRegistration::domain_mismatch_admin_notice();
				break;
			case 'rescue_helper':
				RescueInstaller::admin_notice();
				break;
			case 'vendor_missing':
				VendorGuard::render_admin_notice();
				break;
		}

		return (string) ob_get_clean();
	}

	/** @dataProvider notices */
	public function test_a_notice_prints_on_stonewright_screens( string $notice ): void {
		NoticeStates::arrange( $notice );

		foreach ( self::OWN_SCREENS as $screen ) {
			StonewrightMenu::on_screen( $screen );
			self::assertStringContainsString( 'class="notice', self::print_notice( $notice ), $screen );
		}
	}

	/** @dataProvider notices */
	public function test_a_notice_prints_nothing_on_any_other_screen( string $notice ): void {
		NoticeStates::arrange( $notice );

		foreach ( self::OTHER_SCREENS as $screen ) {
			StonewrightMenu::on_screen( $screen );
			self::assertSame( '', self::print_notice( $notice ), $screen );
		}
		StonewrightMenu::on_screen( null );
		self::assertSame( '', self::print_notice( $notice ), 'A request with no screen.' );
	}

	/** @dataProvider notices */
	public function test_a_notice_prints_nothing_without_the_capability( string $notice ): void {
		NoticeStates::arrange( $notice );
		$GLOBALS['stonewright_test_user_caps'] = [ 'edit_posts' => true ];

		foreach ( self::OWN_SCREENS as $screen ) {
			StonewrightMenu::on_screen( $screen );
			self::assertSame( '', self::print_notice( $notice ), $screen );
		}
	}

	/** @dataProvider notices */
	public function test_a_notice_follows_a_translated_menu_title( string $notice ): void {
		NoticeStates::arrange( $notice );
		StonewrightMenu::register( '%d0%b4%d0%b5%d0%bc%d0%be' );

		StonewrightMenu::on_screen( '%d0%b4%d0%b5%d0%bc%d0%be_page_stonewright-troubleshoot' );
		self::assertStringContainsString( 'class="notice', self::print_notice( $notice ) );

		StonewrightMenu::on_screen( 'stonewright_page_stonewright-troubleshoot' );
		self::assertSame( '', self::print_notice( $notice ), 'The English prefix is not what WordPress used.' );
	}

	public function test_the_key_retry_result_line_follows_the_same_rule(): void {
		NoticeStates::arrange( 'oauth_keys' );
		NoticeStates::keys_present();
		$_GET[ KeyRecoveryNotice::RESULT_ARG ] = 'ready';

		try {
			StonewrightMenu::on_screen( 'toplevel_page_stonewright' );
			self::assertStringContainsString( 'notice-success', self::print_notice( 'oauth_keys' ) );

			StonewrightMenu::on_screen( 'plugins' );
			self::assertSame( '', self::print_notice( 'oauth_keys' ) );
		} finally {
			unset( $_GET[ KeyRecoveryNotice::RESULT_ARG ] );
		}
	}

	public function test_a_blocked_route_notice_does_not_offer_troubleshoot_on_the_troubleshoot_page(): void {
		NoticeStates::arrange( 'mcp_route' );

		StonewrightMenu::on_screen( 'stonewright_page_stonewright-troubleshoot' );
		self::assertStringNotContainsString( 'Open Troubleshoot', self::print_notice( 'mcp_route' ) );

		StonewrightMenu::on_screen( 'toplevel_page_stonewright' );
		self::assertStringContainsString( 'Open Troubleshoot', self::print_notice( 'mcp_route' ) );
	}

	/**
	 * N3 reads the plugins folder, which is a constant, so this runs in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_duplicate_copies_notice_prints_on_stonewright_screens_only(): void {
		$plugins = sys_get_temp_dir() . '/sw-notice-copies-' . bin2hex( random_bytes( 5 ) );
		foreach ( [ 'stonewright', 'stonewright-old' ] as $folder ) {
			mkdir( $plugins . '/' . $folder, 0777, true );
			file_put_contents( $plugins . '/' . $folder . '/stonewright.php', "<?php\n/**\n * Plugin Name: Stonewright\n * Version: 1.2.3\n */\n" );
		}
		define( 'WP_PLUGIN_DIR', $plugins );
		define( 'STONEWRIGHT_FILE', $plugins . '/stonewright/stonewright.php' );
		// It needs activate_plugins and nothing else.
		$GLOBALS['stonewright_test_user_caps'] = [ 'activate_plugins' => true ];

		$print = static function (): string {
			ob_start();
			DuplicateCopies::notice();
			return (string) ob_get_clean();
		};

		try {
			foreach ( self::OWN_SCREENS as $screen ) {
				StonewrightMenu::on_screen( $screen );
				$html = $print();
				self::assertStringContainsString( 'Stonewright is installed twice', $html, $screen );
				self::assertMatchesRegularExpression( '/class="notice[^"]*\bstonewright-notice\b/', $html, 'The shell keeps a notice with a Stonewright class in place.' );
			}
			foreach ( [ 'plugins', 'plugins-network', 'dashboard', 'dashboard-network', 'edit-page' ] as $screen ) {
				StonewrightMenu::on_screen( $screen );
				self::assertSame( '', $print(), $screen );
			}
			StonewrightMenu::on_screen( 'toplevel_page_stonewright' );
			$GLOBALS['stonewright_test_user_caps'] = [ 'manage_options' => true ];
			self::assertSame( '', $print(), 'Without activate_plugins.' );
		} finally {
			foreach ( [ 'stonewright', 'stonewright-old' ] as $folder ) {
				unlink( $plugins . '/' . $folder . '/stonewright.php' );
				rmdir( $plugins . '/' . $folder );
			}
			rmdir( $plugins );
		}
	}

	// ---- The two warnings printed while Stonewright cannot run: the Plugins screen ----------------------------------

	/** @return array<string, array{0: string, 1: bool}> */
	public static function plugins_screen_rule(): array {
		return [
			'plugins'                           => [ 'plugins', true ],
			'plugins in the network admin'      => [ 'plugins-network', true ],
			'dashboard'                         => [ 'dashboard', false ],
			'dashboard in the network admin'    => [ 'dashboard-network', false ],
			'pages list'                        => [ 'edit-page', false ],
			'the Stonewright top-level page'    => [ 'toplevel_page_stonewright', false ],
			'a page under the Stonewright menu' => [ 'stonewright_page_stonewright-status', false ],
			'no screen'                         => [ '', false ],
		];
	}

	/** @dataProvider plugins_screen_rule */
	public function test_the_requirements_notice_prints_on_the_plugins_screen_only( string $screen, bool $prints ): void {
		$GLOBALS['stonewright_test_user_caps'] = [ 'activate_plugins' => true ];
		StonewrightMenu::on_screen( '' === $screen ? null : $screen );

		ob_start();
		Requirements::render_notice();
		$html = (string) ob_get_clean();

		if ( $prints ) {
			self::assertStringContainsString( 'Stonewright requires PHP', $html );
		} else {
			self::assertSame( '', $html );
		}
	}

	public function test_the_requirements_notice_keeps_its_capability_check(): void {
		$GLOBALS['stonewright_test_user_caps'] = [ 'manage_options' => true ];
		StonewrightMenu::on_screen( 'plugins' );

		ob_start();
		Requirements::render_notice();

		self::assertSame( '', ob_get_clean() );
	}

	/**
	 * The copy that does not run prints it from the main file, before any class is loaded.
	 *
	 * @dataProvider plugins_screen_rule
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_second_active_copy_notice_prints_on_the_plugins_screen_only( string $screen, bool $prints ): void {
		$folder = sys_get_temp_dir() . '/sw-second-copy-' . bin2hex( random_bytes( 5 ) );
		mkdir( $folder . '/stonewright-first', 0777, true );
		file_put_contents( $folder . '/stonewright-first/stonewright.php', "<?php\n" );
		// The running copy is another file than the one loaded here.
		define( 'STONEWRIGHT_FILE', $folder . '/stonewright-first/stonewright.php' );
		$GLOBALS['stonewright_test_actions'] = [];

		try {
			require dirname( __DIR__, 3 ) . '/stonewright.php';

			$callbacks = array_column( $GLOBALS['stonewright_test_actions']['admin_notices'] ?? [], 'callback' );
			self::assertCount( 1, $callbacks, 'The skipped copy prints one notice.' );

			$GLOBALS['stonewright_test_user_caps'] = [ 'activate_plugins' => true ];
			StonewrightMenu::on_screen( '' === $screen ? null : $screen );
			ob_start();
			$callbacks[0]();
			$html = (string) ob_get_clean();

			if ( $prints ) {
				self::assertStringContainsString( 'Two copies of Stonewright are active', $html );
				$GLOBALS['stonewright_test_user_caps'] = [ 'manage_options' => true ];
				ob_start();
				$callbacks[0]();
				self::assertSame( '', ob_get_clean(), 'Without activate_plugins.' );
			} else {
				self::assertSame( '', $html );
			}
		} finally {
			unlink( $folder . '/stonewright-first/stonewright.php' );
			rmdir( $folder . '/stonewright-first' );
			rmdir( $folder );
		}
	}
}
