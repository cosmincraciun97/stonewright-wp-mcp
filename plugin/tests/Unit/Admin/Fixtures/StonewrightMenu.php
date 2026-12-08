<?php
/**
 * The Stonewright menu as WordPress holds it once `admin_menu` has run, for the tests of the screen rule.
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package Stonewright
 */

declare( strict_types=1 );

namespace Stonewright\WpMcp\Tests\Unit\Admin\Fixtures;

use Stonewright\WpMcp\Admin\AdminScreens;

/**
 * WordPress derives the screen id of a page under a top-level menu from the menu title it was given, so the ids
 * depend on the language. This sets the three globals the rule reads: the sub-menu, the page hooks and the fact
 * that `admin_menu` has finished. Call register() from setUp() and reset() from tearDown().
 */
final class StonewrightMenu {

	/** The pages under the menu, as the pages register them. The first one has the slug of the menu itself. */
	public const SLUGS = [
		'stonewright',
		'stonewright-status',
		'stonewright-abilities',
		'stonewright-troubleshoot',
		'stonewright-changes',
		'stonewright-rescue',
	];

	/**
	 * @param string $prefix What WordPress made of the menu title: "stonewright" in English, an encoded string in
	 *                       a language that does not use Latin letters.
	 */
	public static function register( string $prefix = 'stonewright' ): void {
		$items = [];
		foreach ( self::SLUGS as $slug ) {
			$items[] = [ $slug, 'manage_options', $slug, $slug ];
		}
		$GLOBALS['submenu']                                = [ 'stonewright' => $items ];
		$GLOBALS['admin_page_hooks']                       = [ 'stonewright' => $prefix ];
		$GLOBALS['stonewright_test_did_actions']['admin_menu'] = 1;
		$GLOBALS['stonewright_test_doing_action']['admin_menu'] = false;
		AdminScreens::reset_for_tests();
	}

	/** Makes $screen_id the screen of the request; null is a request with no screen. */
	public static function on_screen( ?string $screen_id ): void {
		if ( null === $screen_id ) {
			unset( $GLOBALS['stonewright_test_screen_id'] );
			return;
		}
		$GLOBALS['stonewright_test_screen_id'] = $screen_id;
	}

	/** The id of a page under the menu, with the prefix WordPress would use. */
	public static function id( string $slug, string $prefix = 'stonewright' ): string {
		return 'stonewright' === $slug ? 'toplevel_page_stonewright' : $prefix . '_page_' . $slug;
	}

	public static function reset(): void {
		unset(
			$GLOBALS['submenu'],
			$GLOBALS['admin_page_hooks'],
			$GLOBALS['stonewright_test_screen_id'],
			$GLOBALS['stonewright_test_did_actions']['admin_menu'],
			$GLOBALS['stonewright_test_doing_action']['admin_menu']
		);
		AdminScreens::reset_for_tests();
	}
}
