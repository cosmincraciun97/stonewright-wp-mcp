<?php
declare( strict_types=1 );

namespace Stonewright\WpMcp\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Stonewright\WpMcp\Admin\AdminScreens;
use Stonewright\WpMcp\Tests\Unit\Admin\Fixtures\StonewrightMenu;

/**
 * The one rule that says whether an admin screen is Stonewright's: the top-level page and the pages under its menu,
 * matched by their real screen ids.
 *
 * @covers \Stonewright\WpMcp\Admin\AdminScreens
 */
final class AdminScreensTest extends TestCase {

	protected function setUp(): void {
		StonewrightMenu::register();
	}

	protected function tearDown(): void {
		StonewrightMenu::reset();
	}

	public function test_the_top_level_page_and_every_page_under_the_menu_are_stonewright_screens(): void {
		foreach ( StonewrightMenu::SLUGS as $slug ) {
			self::assertTrue( AdminScreens::is_stonewright_screen( StonewrightMenu::id( $slug ) ), $slug );
		}
		self::assertSame( 'toplevel_page_stonewright', StonewrightMenu::id( 'stonewright' ) );
	}

	public function test_the_hidden_rescue_page_is_a_stonewright_screen(): void {
		// Its item stays in the sub-menu, hidden, so WordPress can open the menu on it.
		self::assertTrue( AdminScreens::is_stonewright_screen( 'stonewright_page_stonewright-rescue' ) );
	}

	/** @return array<string, array{0: string}> */
	public static function other_screens(): array {
		return [
			'plugins'                   => [ 'plugins' ],
			'plugins in the network'    => [ 'plugins-network' ],
			'dashboard'                 => [ 'dashboard' ],
			'pages list'                => [ 'edit-page' ],
			'general settings'          => [ 'options-general' ],
			'a page outside the menu'   => [ 'admin_page_stonewright-sandbox-library' ],
			'a second page outside it'  => [ 'admin_page_stonewright-block-finalizer' ],
			'the word and nothing else' => [ 'tools_page_my-stonewright-tool' ],
			'a page of another plugin'  => [ 'toplevel_page_stonewright-extra' ],
			'a page not registered'     => [ 'stonewright_page_stonewright-unknown' ],
			'the network copy'          => [ 'toplevel_page_stonewright-network' ],
			'empty'                     => [ '' ],
		];
	}

	/** @dataProvider other_screens */
	public function test_no_other_screen_is_a_stonewright_screen( string $screen_id ): void {
		self::assertFalse( AdminScreens::is_stonewright_screen( $screen_id ), $screen_id );
	}

	public function test_without_an_argument_it_reads_the_current_screen(): void {
		StonewrightMenu::on_screen( 'stonewright_page_stonewright-status' );
		self::assertTrue( AdminScreens::is_stonewright_screen() );
		self::assertSame( 'stonewright_page_stonewright-status', AdminScreens::current_id() );

		StonewrightMenu::on_screen( 'plugins' );
		self::assertFalse( AdminScreens::is_stonewright_screen() );

		StonewrightMenu::on_screen( null );
		self::assertFalse( AdminScreens::is_stonewright_screen(), 'No screen is not a Stonewright screen.' );
		self::assertSame( '', AdminScreens::current_id() );
	}

	public function test_the_ids_follow_the_translated_menu_title(): void {
		$prefix = '%d0%b4%d0%b5%d0%bc%d0%be';
		StonewrightMenu::register( $prefix );

		self::assertTrue( AdminScreens::is_stonewright_screen( 'toplevel_page_stonewright' ) );
		self::assertTrue( AdminScreens::is_stonewright_screen( $prefix . '_page_stonewright-status' ) );
		self::assertTrue( AdminScreens::is_stonewright_screen( $prefix . '_page_stonewright-rescue' ) );
		self::assertFalse( AdminScreens::is_stonewright_screen( 'stonewright_page_stonewright-status' ), 'The English prefix is not what WordPress used.' );
	}

	public function test_a_page_an_add_on_puts_under_the_menu_is_a_stonewright_screen(): void {
		$GLOBALS['submenu']['stonewright'][] = [ 'Add-on', 'manage_options', 'stonewright-addon', 'Add-on' ];
		AdminScreens::reset_for_tests();

		self::assertTrue( AdminScreens::is_stonewright_screen( 'stonewright_page_stonewright-addon' ) );
	}

	public function test_id_for_gives_the_screen_id_of_a_registered_page_only(): void {
		self::assertSame( 'stonewright_page_stonewright-troubleshoot', AdminScreens::id_for( 'stonewright-troubleshoot' ) );
		self::assertSame( 'toplevel_page_stonewright', AdminScreens::id_for( 'stonewright' ) );
		self::assertSame( '', AdminScreens::id_for( 'stonewright-unknown' ) );

		StonewrightMenu::register( 'demo' );
		self::assertSame( 'demo_page_stonewright-troubleshoot', AdminScreens::id_for( 'stonewright-troubleshoot' ) );
	}

	public function test_the_list_is_not_kept_while_admin_menu_is_still_running(): void {
		// WordPress counts an action before it runs its callbacks, so the menu may still be growing.
		$GLOBALS['stonewright_test_did_actions']['admin_menu']  = 1;
		$GLOBALS['stonewright_test_doing_action']['admin_menu'] = true;
		AdminScreens::reset_for_tests();
		self::assertFalse( AdminScreens::is_stonewright_screen( 'stonewright_page_stonewright-late' ) );

		$GLOBALS['submenu']['stonewright'][] = [ 'Late', 'manage_options', 'stonewright-late', 'Late' ];
		self::assertTrue( AdminScreens::is_stonewright_screen( 'stonewright_page_stonewright-late' ), 'The page that arrived later is seen.' );
	}

	public function test_the_list_is_not_kept_before_admin_menu_ran(): void {
		$GLOBALS['stonewright_test_did_actions']['admin_menu'] = 0;
		AdminScreens::reset_for_tests();
		self::assertFalse( AdminScreens::is_stonewright_screen( 'stonewright_page_stonewright-late' ) );

		$GLOBALS['submenu']['stonewright'][] = [ 'Late', 'manage_options', 'stonewright-late', 'Late' ];
		self::assertTrue( AdminScreens::is_stonewright_screen( 'stonewright_page_stonewright-late' ) );
	}

	public function test_the_list_is_kept_once_admin_menu_is_done(): void {
		self::assertTrue( AdminScreens::is_stonewright_screen( 'stonewright_page_stonewright-status' ) );

		unset( $GLOBALS['submenu'] );
		self::assertTrue( AdminScreens::is_stonewright_screen( 'stonewright_page_stonewright-status' ), 'Read once per request.' );

		AdminScreens::reset_for_tests();
		self::assertFalse( AdminScreens::is_stonewright_screen( 'stonewright_page_stonewright-status' ) );
		self::assertTrue( AdminScreens::is_stonewright_screen( 'toplevel_page_stonewright' ), 'The top-level page needs no sub-menu.' );
	}
}
