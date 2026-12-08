<?php
/**
 * The one rule that says whether an admin screen is Stonewright's.
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package Stonewright
 */

declare( strict_types=1 );

namespace Stonewright\WpMcp\Admin;

/**
 * Stonewright's warnings show on Stonewright's own screens only: the top-level page and every page under its menu.
 * A notice calls is_stonewright_screen() first.
 *
 * The ids are not guessed from a word. WordPress builds the screen id of a page under a top-level menu from the title
 * the menu was given, which is translated, so the prefix changes with the language. They are read from the sub-menu
 * as the pages registered it, through the function WordPress itself uses to name a page's hook. That follows a
 * translated title, a page an add-on puts under the menu and the Rescue page, whose item is kept in the menu but not
 * shown, with no list to keep. The two pages that are outside the menu (the sandbox library and the block queue) and
 * the OAuth pages are not Stonewright screens for this purpose.
 */
final class AdminScreens {

	/** @var list<string>|null The ids, once the menu is complete. */
	private static ?array $ids = null;

	/** The id of the current admin screen. Empty before WordPress set it, and outside wp-admin. */
	public static function current_id(): string {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return '';
		}
		$screen = get_current_screen();

		return is_object( $screen ) ? (string) $screen->id : '';
	}

	/**
	 * The screen ids of the Stonewright menu: its top-level page and every page under it.
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		if ( null !== self::$ids ) {
			return self::$ids;
		}
		$ids = [ 'toplevel_page_' . MenuRegistry::PARENT ];
		foreach ( self::slugs() as $slug ) {
			$id = self::hookname( $slug );
			if ( '' !== $id && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		// WordPress counts an action before it runs its callbacks, so the menu can still be growing while admin_menu runs.
		if ( did_action( 'admin_menu' ) > 0 && ! doing_action( 'admin_menu' ) ) {
			self::$ids = $ids;
		}

		return $ids;
	}

	/** Whether the screen is one of ids(). The current screen when $screen_id is null. */
	public static function is_stonewright_screen( ?string $screen_id = null ): bool {
		$screen_id ??= self::current_id();

		return '' !== $screen_id && in_array( $screen_id, self::ids(), true );
	}

	/** The screen id of one page under the Stonewright menu; empty when it is not registered. */
	public static function id_for( string $slug ): string {
		if ( MenuRegistry::PARENT === $slug ) {
			return 'toplevel_page_' . MenuRegistry::PARENT;
		}

		return in_array( $slug, self::slugs(), true ) ? self::hookname( $slug ) : '';
	}

	/** @internal Tests only. */
	public static function reset_for_tests(): void {
		self::$ids = null;
	}

	/** @return list<string> The slugs of the pages under the menu, apart from the menu's own page. */
	private static function slugs(): array {
		global $submenu;
		$items = is_array( $submenu ) && isset( $submenu[ MenuRegistry::PARENT ] ) && is_array( $submenu[ MenuRegistry::PARENT ] ) ? $submenu[ MenuRegistry::PARENT ] : [];
		$slugs = [];
		foreach ( $items as $item ) {
			$slug = is_array( $item ) ? (string) ( $item[2] ?? '' ) : '';
			if ( '' !== $slug && MenuRegistry::PARENT !== $slug ) {
				$slugs[] = $slug;
			}
		}

		return $slugs;
	}

	/**
	 * The hook name WordPress gives a page under the menu. The parent is always passed: with an empty one WordPress
	 * looks the parent up and writes a global while doing it.
	 */
	private static function hookname( string $slug ): string {
		return function_exists( 'get_plugin_page_hookname' ) ? (string) get_plugin_page_hookname( $slug, MenuRegistry::PARENT ) : '';
	}
}
