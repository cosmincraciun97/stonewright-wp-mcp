<?php
/**
 * Creation guard for the default server of the MCP adapter.
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package Stonewright
 */

declare( strict_types=1 );

namespace Stonewright\WpMcp\Core;

/**
 * The adapter creates a default server whose three tools are abilities it registers on the
 * `wp_abilities_api_init` action, and it asks the `mcp_adapter_create_default_server` filter whether to
 * create the server. When it asks, and how often, depends on the adapter release and on which plugin's
 * copy is loaded:
 *
 * - Adapter 0.6 reads the filter once, when it initialises, and attaches the registration of the tools
 *   only if the answer is yes.
 * - Adapter 0.7 attaches the registration when its instance is created and reads the filter in three places:
 *   when it decides whether to create the server, and again, from inside the callbacks of the abilities
 *   actions, before it registers its category and before it registers its tools.
 *
 * WordPress counts an action before it runs its callbacks, so a question that is asked from inside the
 * `wp_abilities_api_init` callbacks already sees `did_action()` at 1. Answering "no" there, as a guard that
 * only asks whether the action has fired does, makes adapter 0.7 skip the registration of its own tools
 * after it agreed to create the server, which is then built with three tools that do not exist and writes an
 * error to the log for each of them on every request.
 *
 * The guard therefore answers the question that matters, whether the server can get its tools:
 *
 * - A site or another plugin that turned the default server off keeps it off.
 * - An Abilities API without `wp_has_ability()` (the package WordPress 6.7 and 6.8 use) never fires
 *   `wp_abilities_api_init`, so the tools can never be registered: no default server.
 * - Before the action fired, and while it fires, the tools are registered when the registry is built, or are
 *   being registered now: the server is created. The registry is not asked, because asking can build it.
 * - After the action fired, the server is created if any of its tools is registered; a site that removed one
 *   of them keeps the others, and the server's configuration drops the missing name
 *   (see {@see McpServerComponents}). If none is registered the registry was built without them, as an
 *   admin screen that lists abilities before the REST routes are built does under adapter 0.6, and the
 *   server is left out.
 *
 * The Stonewright servers are created on `mcp_adapter_init` and do not depend on this guard.
 */
final class McpDefaultServerGuard {

	public const FILTER = 'mcp_adapter_create_default_server';

	/** The action on which the adapter registers the default server's tools. WordPress 6.9 and newer fire it. */
	public const ABILITIES_HOOK = 'wp_abilities_api_init';

	/** The default server's own tools, as every adapter release names them. */
	public const TOOLS = [
		'mcp-adapter/discover-abilities',
		'mcp-adapter/get-ability-info',
		'mcp-adapter/execute-ability',
	];

	public static function register(): void {
		add_filter( self::FILTER, [ self::class, 'permit' ] );
	}

	/**
	 * @param mixed $create Whether the default server is to be created, as decided so far.
	 */
	public static function permit( mixed $create ): bool {
		return self::decide(
			(bool) $create,
			function_exists( 'wp_has_ability' ) ? static fn ( string $name ): bool => (bool) wp_has_ability( $name ) : null
		);
	}

	/**
	 * @param bool                          $create      Whether the default server is to be created, as decided so far.
	 * @param (callable(string): bool)|null $has_ability Says whether an ability is registered. Null when the Abilities
	 *                                                   API in use has no wp_has_ability().
	 */
	public static function decide( bool $create, ?callable $has_ability ): bool {
		if ( ! $create ) {
			return false; // The site or another plugin turned the default server off.
		}
		if ( null === $has_ability ) {
			return false; // This Abilities API never fires the action the tools are registered on.
		}
		if ( doing_action( self::ABILITIES_HOOK ) || 0 === did_action( self::ABILITIES_HOOK ) ) {
			return true; // The tools are being registered now, or will be when the registry is built.
		}
		foreach ( self::TOOLS as $tool ) {
			if ( $has_ability( $tool ) ) {
				return true; // The registry is built and holds the server's tools.
			}
		}

		return false; // The registry was built without them, and they can no longer be registered.
	}
}
