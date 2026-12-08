<?php
declare( strict_types=1 );

namespace Stonewright\WpMcp\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Stonewright\WpMcp\Admin\AdminWarnings;
use Stonewright\WpMcp\Admin\MenuOrder;
use Stonewright\WpMcp\Admin\MenuRegistry;

/**
 * @covers \Stonewright\WpMcp\Admin\MenuOrder
 */
final class MenuOrderTest extends TestCase {

	protected function setUp(): void {
		MenuRegistry::reset_for_tests();
		// The page registers itself, as RescuePage::register() does at boot.
		MenuRegistry::add( 'stonewright-rescue', 'Rescue', 'activity', [ 'order' => 30 ] );
		unset( $GLOBALS['submenu'] );
		AdminWarnings::reset_for_tests();
		$GLOBALS['stonewright_test_actions'] = [];
		$GLOBALS['stonewright_test_filters'] = [];
	}

	protected function tearDown(): void {
		$GLOBALS['stonewright_test_user_caps'] = [];
		MenuRegistry::reset_for_tests();
		unset( $GLOBALS['submenu'], $GLOBALS['menu'], $GLOBALS['admin_page_hooks'] );
		AdminWarnings::reset_for_tests();
		$GLOBALS['stonewright_test_actions'] = [];
		$GLOBALS['stonewright_test_filters'] = [];
	}

	/** @return array<int, array<int, string>> The entries as the pages register them today, in registration order. */
	private function registered(): array {
		return [
			[ 'Setup', 'manage_options', 'stonewright', 'Setup' ],
			[ 'Code approval', 'manage_options', 'stonewright-custom-code-approval', 'Custom Code Approval' ],
			[ 'AI Abilities', 'manage_options', 'stonewright-abilities', 'AI Abilities' ],
			[ 'Workflows', 'manage_options', 'stonewright-sandbox', 'Sandbox' ],
			[ 'Skills', 'manage_options', 'stonewright-skills', 'Skills' ],
			[ 'Memory', 'manage_options', 'stonewright-memory', 'Memory & Instructions' ],
			[ 'Audit Log', 'manage_options', 'stonewright-audit-log', 'Audit Log' ],
			[ 'Dashboard', 'manage_options', 'stonewright-status', 'Dashboard' ],
			[ '<span class="sw-menu-label">Design</span> <span class="sw-menu-exp">EXP</span>', 'manage_options', 'stonewright-design', 'Design' ],
			[ '<span class="sw-menu-label">Context</span> <span class="sw-menu-exp">EXP</span>', 'manage_options', 'stonewright-context', 'Context' ],
			[ '<span class="sw-menu-label">Troubleshoot</span> <span class="sw-menu-exp">EXP</span>', 'manage_options', 'stonewright-troubleshoot', 'Troubleshoot' ],
			[ 'Prompts', 'manage_options', 'stonewright-prompts', 'Prompt Library' ],
			[ 'Rescue', 'manage_options', 'stonewright-rescue', 'Rescue' ],
		];
	}

	public function test_the_pass_is_registered_after_every_page_has_added_its_entry(): void {
		MenuOrder::register();

		$priorities = array_column( $GLOBALS['stonewright_test_actions']['admin_menu'] ?? [], 'priority' );
		self::assertSame( [ 999 ], $priorities );
	}

	public function test_it_puts_the_overview_first_so_the_top_level_link_opens_it(): void {
		$GLOBALS['submenu'] = [ 'stonewright' => $this->registered() ];

		MenuOrder::apply();

		self::assertSame( 'stonewright-status', $GLOBALS['submenu']['stonewright'][0][2] );
	}

	public function test_it_orders_the_sidebar_by_hub(): void {
		$GLOBALS['submenu'] = [ 'stonewright' => $this->registered() ];

		MenuOrder::apply();

		self::assertSame(
			[
				'stonewright-status',
				'stonewright',
				'stonewright-troubleshoot',
				'stonewright-abilities',
				'stonewright-skills',
				'stonewright-memory',
				'stonewright-context',
				'stonewright-design',
				'stonewright-prompts',
				'stonewright-sandbox',
				'stonewright-custom-code-approval',
				'stonewright-audit-log',
				'stonewright-rescue',
			],
			array_column( $GLOBALS['submenu']['stonewright'], 2 )
		);
		self::assertSame( range( 0, 12 ), array_keys( $GLOBALS['submenu']['stonewright'] ), 'Keys are sequential so the first entry is the top-level link.' );
	}

	public function test_it_names_each_entry_after_the_registry(): void {
		$GLOBALS['submenu'] = [ 'stonewright' => $this->registered() ];

		MenuOrder::apply();

		$labels = [];
		foreach ( $GLOBALS['submenu']['stonewright'] as $item ) {
			$labels[ $item[2] ] = $item[0];
		}
		self::assertSame( 'Overview', $labels['stonewright-status'] );
		self::assertSame( 'Setup', $labels['stonewright'] );
		self::assertSame( 'Knowledge', $labels['stonewright-skills'] );
		self::assertSame( 'Custom code', $labels['stonewright-sandbox'] );
		self::assertSame( 'Activity', $labels['stonewright-audit-log'] );
		self::assertSame( 'Prompt library', $labels['stonewright-prompts'] );
		self::assertSame( 'Rescue', $labels['stonewright-rescue'] );
	}

	public function test_an_experimental_page_carries_the_exp_marker_with_words_for_assistive_technology(): void {
		$GLOBALS['submenu'] = [ 'stonewright' => $this->registered() ];

		MenuOrder::apply();

		$labels = [];
		foreach ( $GLOBALS['submenu']['stonewright'] as $item ) {
			$labels[ $item[2] ] = $item[0];
		}
		foreach ( [ 'stonewright-troubleshoot', 'stonewright-context', 'stonewright-design' ] as $slug ) {
			self::assertStringContainsString( 'class="sw-menu-exp"', $labels[ $slug ], $slug );
			self::assertStringContainsString( '>EXP<', $labels[ $slug ], $slug );
			self::assertStringContainsString( 'data-sw-tip="This feature is experimental."', $labels[ $slug ], $slug );
			self::assertStringContainsString( '<span class="screen-reader-text"> This feature is experimental.</span>', $labels[ $slug ], $slug );
			self::assertStringNotContainsString( 'Beta', $labels[ $slug ], $slug );
		}
		self::assertStringNotContainsString( 'EXP', $labels['stonewright-abilities'] );
		self::assertSame( 'Overview', $labels['stonewright-status'], 'The names and the order of the sidebar are the registry\'s.' );
	}

	public function test_it_keeps_slugs_capabilities_and_page_titles_and_leaves_unknown_pages_last(): void {
		$items   = $this->registered();
		$items[] = [ 'Other tool', 'edit_posts', 'stonewright-other', 'Other tool page' ];
		$GLOBALS['submenu'] = [ 'stonewright' => $items ];

		MenuOrder::apply();

		$by_slug = [];
		foreach ( $GLOBALS['submenu']['stonewright'] as $item ) {
			$by_slug[ $item[2] ] = $item;
		}
		self::assertCount( 14, $by_slug );
		self::assertSame( 'edit_posts', $by_slug['stonewright-other'][1] );
		self::assertSame( 'Other tool', $by_slug['stonewright-other'][0] );
		self::assertSame( 'manage_options', $by_slug['stonewright-status'][1] );
		self::assertSame( 'Memory & Instructions', $by_slug['stonewright-memory'][3] );
		self::assertSame( 'stonewright-other', end( $GLOBALS['submenu']['stonewright'] )[2] );
	}

	public function test_a_page_the_user_cannot_see_stays_out(): void {
		$GLOBALS['submenu'] = [ 'stonewright' => array_slice( $this->registered(), 0, 3 ) ];

		MenuOrder::apply();

		self::assertSame( [ 'stonewright', 'stonewright-abilities', 'stonewright-custom-code-approval' ], array_column( $GLOBALS['submenu']['stonewright'], 2 ), 'Only the entries that exist are ordered; none is invented.' );
	}

	public function test_it_is_idempotent_and_survives_a_missing_menu(): void {
		MenuOrder::apply();
		self::assertEmpty( $GLOBALS['submenu'] ?? null );

		$GLOBALS['submenu'] = [ 'stonewright' => $this->registered() ];
		MenuOrder::apply();
		$once = $GLOBALS['submenu']['stonewright'];
		MenuOrder::apply();

		self::assertSame( $once, $GLOBALS['submenu']['stonewright'] );
	}

	// ---- One Changes entry ---------------------------------------------------------------------------------

	/** Changes with its two tabs and Rescue at its own address, as the pages register them. */
	private function changes_entries( int $attention ): void {
		MenuRegistry::reset_for_tests();
		$GLOBALS['stonewright_test_user_caps'] = [ 'manage_options' => true ];
		MenuRegistry::add( 'stonewright-changes', 'History', 'activity', [ 'tab' => 'history', 'default' => true, 'order' => 30, 'title' => 'Changes', 'menu_label' => 'Changes', 'beta' => true ] );
		MenuRegistry::add( 'stonewright-changes', 'Rescue', 'activity', [ 'tab' => 'rescue', 'order' => 31, 'title' => 'Rescue', 'menu_label' => 'Changes', 'beta' => true, 'menu_count' => true, 'count' => static fn (): int => $attention, 'count_label' => 'needing attention' ] );
		MenuRegistry::add( 'stonewright-rescue', 'Rescue', 'activity', [ 'order' => 32, 'beta' => true, 'in_menu' => false, 'parent' => 'stonewright-changes', 'parent_tab' => 'rescue' ] );
		$GLOBALS['submenu'] = [
			'stonewright' => [
				[ 'Overview', 'manage_options', 'stonewright-status', 'Overview' ],
				[ 'Rescue', 'manage_options', 'stonewright-rescue', 'Rescue' ],
				[ 'Changes', 'manage_options', 'stonewright-changes', 'Changes' ],
			],
		];
	}

	public function test_the_sidebar_has_one_changes_entry_and_rescue_keeps_its_item_hidden_at_the_end(): void {
		$this->changes_entries( 0 );

		MenuOrder::apply();

		self::assertSame( [ 'stonewright-status', 'stonewright-changes', 'stonewright-rescue' ], array_column( $GLOBALS['submenu']['stonewright'], 2 ), 'The item stays: WordPress opens the Stonewright menu on the page by finding it.' );
		self::assertSame( 'sw-menu-hidden', $GLOBALS['submenu']['stonewright'][2][4], 'And it is not shown.' );
		self::assertArrayNotHasKey( 4, $GLOBALS['submenu']['stonewright'][1], 'No other item is hidden.' );
		self::assertSame(
			'<span class="sw-menu-label">Changes</span> <span class="sw-menu-exp" aria-hidden="true" data-sw-tip="This feature is experimental.">EXP</span><span class="screen-reader-text"> This feature is experimental.</span>',
			$GLOBALS['submenu']['stonewright'][1][0],
			'The EXP marker stays and there is no count while nothing needs attention.'
		);
	}

	public function test_the_sidebar_entry_carries_the_attention_count_with_words_for_assistive_technology(): void {
		$this->changes_entries( 2 );

		MenuOrder::apply();

		$title = (string) $GLOBALS['submenu']['stonewright'][1][0];
		self::assertStringContainsString( 'EXP</span>', $title );
		self::assertStringEndsWith( ' <span class="awaiting-mod sw-menu-count"><span class="sw-menu-count__n" aria-hidden="true">2</span><span class="screen-reader-text"> 2 needing attention</span></span>', $title );
	}

	public function test_no_other_sidebar_entry_gets_a_count(): void {
		$this->changes_entries( 2 );
		MenuRegistry::add( 'stonewright-audit-log', 'Audit log', 'activity', [ 'order' => 10, 'count' => static fn (): int => 5, 'count_label' => 'open incidents' ] );
		$GLOBALS['submenu']['stonewright'][] = [ 'Audit Log', 'manage_options', 'stonewright-audit-log', 'Audit Log' ];

		MenuOrder::apply();

		$by_slug = [];
		foreach ( $GLOBALS['submenu']['stonewright'] as $item ) {
			$by_slug[ $item[2] ] = (string) $item[0];
		}
		self::assertStringNotContainsString( 'awaiting-mod', $by_slug['stonewright-audit-log'], 'Only a page that asks for it shows its count in the sidebar.' );
		self::assertStringNotContainsString( 'awaiting-mod', $by_slug['stonewright-status'] );
	}

	/** @return array<int, array<int, string>> The top-level menu with the Stonewright item and a WordPress one. */
	private function top_level(): array {
		return [
			5  => [ 'Posts', 'edit_posts', 'edit.php', '', 'menu-top menu-icon-post' ],
			76 => [ 'Stonewright', 'manage_options', 'stonewright', 'Stonewright', 'menu-top toplevel_page_stonewright' ],
		];
	}

	public function test_the_sidebar_shows_stonewright_by_default(): void {
		$GLOBALS['menu']    = $this->top_level();
		$GLOBALS['submenu'] = [ 'stonewright' => $this->registered() ];

		MenuOrder::apply();

		self::assertTrue( MenuOrder::is_shown() );
		self::assertStringNotContainsString( MenuOrder::HIDDEN_CLASS, $GLOBALS['menu'][76][4] );
		unset( $GLOBALS['menu'] );
	}

	public function test_with_the_setting_off_the_top_level_item_is_hidden_and_keeps_its_registration(): void {
		$GLOBALS['stonewright_test_options'][ MenuOrder::SHOW_OPTION ] = false;
		$GLOBALS['menu']    = $this->top_level();
		$GLOBALS['submenu'] = [ 'stonewright' => $this->registered() ];

		MenuOrder::apply();

		self::assertSame( 'menu-top toplevel_page_stonewright ' . MenuOrder::HIDDEN_CLASS, $GLOBALS['menu'][76][4] );
		self::assertSame( 'stonewright', $GLOBALS['menu'][76][2], 'the slug and the page stay registered' );
		self::assertSame( 'menu-top menu-icon-post', $GLOBALS['menu'][5][4], 'other menus are left alone' );
		self::assertCount( count( $this->registered() ), $GLOBALS['submenu']['stonewright'] );
		unset( $GLOBALS['menu'], $GLOBALS['stonewright_test_options'][ MenuOrder::SHOW_OPTION ] );
	}

	// ---- The count on the top-level entry ------------------------------------------------------------------

	/** @param int $warnings How many warnings the current user would see. */
	private function with_warnings( int $warnings ): void {
		$checks = [];
		for ( $i = 0; $i < $warnings; $i++ ) {
			$checks[] = [ 'id' => 'warning-' . $i, 'capability' => 'manage_options', 'active' => static fn (): bool => true ];
		}
		AdminWarnings::use_checks( $checks );
		$GLOBALS['stonewright_test_user_caps'] = [ 'manage_options' => true ];
	}

	public function test_the_top_level_entry_has_no_bubble_while_nothing_is_active(): void {
		$this->with_warnings( 0 );
		$GLOBALS['menu']    = $this->top_level();
		$GLOBALS['submenu'] = [ 'stonewright' => $this->registered() ];

		MenuOrder::apply();

		self::assertSame( 'Stonewright', $GLOBALS['menu'][76][0] );
	}

	public function test_the_top_level_entry_carries_the_count_with_words_for_assistive_technology(): void {
		$this->with_warnings( 2 );
		$GLOBALS['menu']    = $this->top_level();
		$GLOBALS['submenu'] = [ 'stonewright' => $this->registered() ];

		MenuOrder::apply();

		self::assertSame(
			'Stonewright <span class="update-plugins count-2 sw-menu-count"><span class="sw-menu-count__n" aria-hidden="true">2</span><span class="screen-reader-text"> 2 warnings</span></span>',
			$GLOBALS['menu'][76][0]
		);
	}

	public function test_one_warning_is_said_in_the_singular(): void {
		$this->with_warnings( 1 );
		$GLOBALS['menu']    = $this->top_level();
		$GLOBALS['submenu'] = [ 'stonewright' => $this->registered() ];

		MenuOrder::apply();

		self::assertStringEndsWith( '<span class="screen-reader-text"> 1 warning</span></span>', $GLOBALS['menu'][76][0] );
	}

	public function test_the_bubble_sits_on_the_top_level_entry_only_and_registers_nothing_new(): void {
		$this->with_warnings( 3 );
		$GLOBALS['menu']             = $this->top_level();
		$GLOBALS['submenu']          = [ 'stonewright' => $this->registered() ];
		$GLOBALS['admin_page_hooks'] = [ 'stonewright' => 'stonewright' ];

		MenuOrder::apply();

		self::assertSame( 'Posts', $GLOBALS['menu'][5][0], 'Another menu is left alone.' );
		foreach ( $GLOBALS['submenu']['stonewright'] as $item ) {
			self::assertStringNotContainsString( 'warnings', (string) $item[0], (string) $item[2] );
		}
		self::assertSame( [ 'stonewright' => 'stonewright' ], $GLOBALS['admin_page_hooks'], 'The prefix of the screen ids is what the title gave WordPress, and it is not touched.' );
		self::assertSame( 'stonewright', $GLOBALS['menu'][76][2] );
		self::assertSame( 'Stonewright', $GLOBALS['menu'][76][3] );
	}

	public function test_the_bubble_is_not_added_twice(): void {
		$this->with_warnings( 1 );
		$GLOBALS['menu']    = $this->top_level();
		$GLOBALS['submenu'] = [ 'stonewright' => $this->registered() ];

		MenuOrder::apply();
		$once = $GLOBALS['menu'][76][0];
		MenuOrder::apply();

		self::assertSame( $once, $GLOBALS['menu'][76][0] );
	}

	public function test_with_the_entry_hidden_nothing_is_counted_and_it_stays_hidden(): void {
		$counted = 0;
		AdminWarnings::use_checks(
			[ [ 'id' => 'a', 'capability' => 'manage_options', 'active' => static function () use ( &$counted ): bool {
				++$counted;
				return true;
			} ] ]
		);
		$GLOBALS['stonewright_test_user_caps']                         = [ 'manage_options' => true ];
		$GLOBALS['stonewright_test_options'][ MenuOrder::SHOW_OPTION ] = false;
		$GLOBALS['menu']    = $this->top_level();
		$GLOBALS['submenu'] = [ 'stonewright' => $this->registered() ];

		MenuOrder::apply();

		self::assertSame( 0, $counted, 'Nothing would show it.' );
		self::assertSame( 'Stonewright', $GLOBALS['menu'][76][0] );
		self::assertSame( 'menu-top toplevel_page_stonewright ' . MenuOrder::HIDDEN_CLASS, $GLOBALS['menu'][76][4] );
		unset( $GLOBALS['stonewright_test_options'][ MenuOrder::SHOW_OPTION ] );
	}

	public function test_a_menu_without_the_stonewright_entry_is_left_alone(): void {
		$this->with_warnings( 2 );
		$GLOBALS['menu']    = [ 5 => [ 'Posts', 'edit_posts', 'edit.php', '', 'menu-top menu-icon-post' ] ];
		$GLOBALS['submenu'] = [ 'stonewright' => $this->registered() ];

		MenuOrder::apply();

		self::assertSame( [ 5 => [ 'Posts', 'edit_posts', 'edit.php', '', 'menu-top menu-icon-post' ] ], $GLOBALS['menu'] );
	}
}
