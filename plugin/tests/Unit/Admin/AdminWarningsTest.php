<?php
declare( strict_types=1 );

namespace Stonewright\WpMcp\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Stonewright\WpMcp\Admin\AdminWarnings;
use Stonewright\WpMcp\Core\McpRuntimeNotice;
use Stonewright\WpMcp\Tests\Unit\Admin\Fixtures\NoticeStates;
use Stonewright\WpMcp\Tests\Unit\Admin\Fixtures\StonewrightMenu;

/**
 * The number on the Stonewright menu entry: the warnings the current user would see on a Stonewright screen.
 *
 * @covers \Stonewright\WpMcp\Admin\AdminWarnings
 */
final class AdminWarningsTest extends TestCase {

	protected function setUp(): void {
		StonewrightMenu::register();
		AdminWarnings::reset_for_tests();
		$GLOBALS['stonewright_test_user_caps']       = [ 'manage_options' => true, 'activate_plugins' => true ];
		$GLOBALS['stonewright_test_options']         = [];
		$GLOBALS['stonewright_test_user_meta']       = [];
		$GLOBALS['stonewright_test_current_user_id'] = 7;
		// Keys that are there, so the OAuth warning is quiet unless a test asks for it.
		NoticeStates::arrange( 'oauth_keys' );
		NoticeStates::keys_present();
	}

	protected function tearDown(): void {
		AdminWarnings::reset_for_tests();
		NoticeStates::cleanup();
		StonewrightMenu::reset();
		$GLOBALS['stonewright_test_user_caps']       = [];
		$GLOBALS['stonewright_test_user_meta']       = [];
		$GLOBALS['stonewright_test_current_user_id'] = 0;
	}

	public function test_the_checks_are_the_seven_warnings_with_the_capability_of_their_notice(): void {
		$checks = [];
		foreach ( AdminWarnings::checks() as $check ) {
			self::assertIsCallable( $check['active'] );
			$checks[ $check['id'] ] = $check['capability'];
		}

		self::assertSame(
			[
				'production_mode'  => 'manage_options',
				'sandbox_crash'    => 'manage_options',
				'duplicate_copies' => 'activate_plugins',
				'oauth_keys'       => 'manage_options',
				'mcp_route'        => 'manage_options',
				'domain_mismatch'  => 'manage_options',
				'rescue_helper'    => 'manage_options',
			],
			$checks
		);
	}

	public function test_nothing_active_counts_zero(): void {
		self::assertSame( 0, AdminWarnings::count() );
	}

	/** @return array<string, array{0: string}> */
	public static function warnings(): array {
		return [
			'N1 production mode'    => [ 'production_mode' ],
			'N2 sandbox crash'      => [ 'sandbox_crash' ],
			'N5 MCP route blocked'  => [ 'mcp_route' ],
			'N6 domain mismatch'    => [ 'domain_mismatch' ],
			'N7 rescue helper'      => [ 'rescue_helper' ],
		];
	}

	/** @dataProvider warnings */
	public function test_an_active_warning_counts_one(string $warning ): void {
		NoticeStates::arrange( $warning );

		self::assertSame( 1, AdminWarnings::count() );
	}

	public function test_missing_oauth_keys_count_one(): void {
		NoticeStates::arrange( 'oauth_keys' );

		self::assertSame( 1, AdminWarnings::count() );
	}

	public function test_each_active_warning_adds_one(): void {
		NoticeStates::arrange( 'production_mode' );
		NoticeStates::arrange( 'sandbox_crash' );
		NoticeStates::arrange( 'mcp_route' );

		self::assertSame( 3, AdminWarnings::count() );
	}

	public function test_the_missing_vendor_warning_is_not_counted(): void {
		NoticeStates::arrange( 'vendor_missing' );

		self::assertSame( 0, AdminWarnings::count() );
	}

	public function test_a_user_without_the_capability_of_a_notice_does_not_count_it(): void {
		NoticeStates::arrange( 'production_mode' );
		NoticeStates::arrange( 'mcp_route' );
		$GLOBALS['stonewright_test_user_caps'] = [ 'edit_posts' => true ];

		self::assertSame( 0, AdminWarnings::count() );
	}

	public function test_each_check_is_judged_by_its_own_capability(): void {
		$on = static fn (): bool => true;
		AdminWarnings::use_checks(
			[
				[ 'id' => 'a', 'capability' => 'activate_plugins', 'active' => $on ],
				[ 'id' => 'b', 'capability' => 'manage_options', 'active' => $on ],
			]
		);

		$GLOBALS['stonewright_test_user_caps'] = [ 'activate_plugins' => true ];
		self::assertSame( 1, AdminWarnings::count(), 'Installed-twice needs activate_plugins and no more.' );

		AdminWarnings::reset_for_tests();
		AdminWarnings::use_checks( [ [ 'id' => 'a', 'capability' => 'activate_plugins', 'active' => $on ], [ 'id' => 'b', 'capability' => 'manage_options', 'active' => $on ] ] );
		$GLOBALS['stonewright_test_user_caps'] = [ 'manage_options' => true ];
		self::assertSame( 1, AdminWarnings::count() );

		AdminWarnings::reset_for_tests();
		AdminWarnings::use_checks( [ [ 'id' => 'a', 'capability' => 'activate_plugins', 'active' => $on ], [ 'id' => 'b', 'capability' => 'manage_options', 'active' => $on ] ] );
		$GLOBALS['stonewright_test_user_caps'] = [ 'activate_plugins' => true, 'manage_options' => true ];
		self::assertSame( 2, AdminWarnings::count() );
	}

	public function test_the_blocked_route_is_not_counted_for_the_user_who_dismissed_it_but_is_for_another(): void {
		NoticeStates::arrange( 'mcp_route' );
		McpRuntimeNotice::dismiss( 7 );

		self::assertSame( 0, AdminWarnings::count(), 'User 7 dismissed it.' );

		AdminWarnings::reset_for_tests();
		$GLOBALS['stonewright_test_current_user_id'] = 8;
		self::assertSame( 1, AdminWarnings::count(), 'User 8 did not.' );
	}

	public function test_a_check_that_throws_counts_as_inactive(): void {
		AdminWarnings::use_checks(
			[
				[ 'id' => 'broken', 'capability' => 'manage_options', 'active' => static function (): bool {
					throw new \RuntimeException( 'synthetic failure' );
				} ],
				[ 'id' => 'on', 'capability' => 'manage_options', 'active' => static fn (): bool => true ],
			]
		);

		self::assertSame( 1, AdminWarnings::count() );
	}

	public function test_the_count_is_worked_out_once_per_request(): void {
		$calls = 0;
		AdminWarnings::use_checks(
			[ [ 'id' => 'a', 'capability' => 'manage_options', 'active' => static function () use ( &$calls ): bool {
				++$calls;
				return true;
			} ] ]
		);

		self::assertSame( 1, AdminWarnings::count() );
		self::assertSame( 1, AdminWarnings::count() );
		self::assertSame( 1, $calls );
	}
}
