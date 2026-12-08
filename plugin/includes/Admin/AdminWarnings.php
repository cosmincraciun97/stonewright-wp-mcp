<?php
/**
 * How many of Stonewright's admin warnings the current user would see on a Stonewright screen.
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package Stonewright
 */

declare( strict_types=1 );

namespace Stonewright\WpMcp\Admin;

use Stonewright\WpMcp\Authorization\WordPress\AuthorizationLifecycle;
use Stonewright\WpMcp\Core\McpRuntimeNotice;
use Stonewright\WpMcp\Core\PluginRegistration;
use Stonewright\WpMcp\Core\RescueInstaller;
use Stonewright\WpMcp\Sandbox\CrashRecovery;

/**
 * The warnings show on Stonewright's own screens only, so an administrator on another screen needs a sign that one is
 * waiting: the number on the Stonewright menu entry. This counts the warnings that user would see on a Stonewright
 * screen, each judged by the capability of its notice and by the same predicate the notice prints from, so the number
 * and the notices cannot disagree. A warning one user dismissed is not counted for that user.
 *
 * Not counted: the notices printed while Stonewright cannot run (requirements not met, a second active copy), which
 * have no Stonewright menu to carry a count; the safe mode banner, which is shown on every screen already; the
 * missing vendor directory, which is not detected at present; the line that confirms a retry of the OAuth keys, which
 * is not a warning.
 *
 * The count is worked out once per request. A check that throws counts as inactive: a menu must never take a page down.
 *
 * @phpstan-type Check array{id: string, capability: string, active: callable(): bool}
 */
final class AdminWarnings {

	/** @var list<Check>|null */
	private static ?array $override = null;

	private static ?int $count = null;

	/**
	 * Every warning that counts: its id, the capability that lets a user see its notice, and whether it is active.
	 *
	 * @return list<Check>
	 */
	public static function checks(): array {
		if ( null !== self::$override ) {
			return self::$override;
		}

		return [
			[ 'id' => 'production_mode', 'capability' => 'manage_options', 'active' => [ AdminBootstrap::class, 'production_mode_mismatch' ] ],
			[ 'id' => 'sandbox_crash', 'capability' => 'manage_options', 'active' => static fn (): bool => [] !== CrashRecovery::crashed_files() ],
			[ 'id' => 'duplicate_copies', 'capability' => 'activate_plugins', 'active' => [ DuplicateCopies::class, 'has_duplicates' ] ],
			[ 'id' => 'oauth_keys', 'capability' => 'manage_options', 'active' => [ AuthorizationLifecycle::class, 'keys_missing' ] ],
			[ 'id' => 'mcp_route', 'capability' => 'manage_options', 'active' => static fn (): bool => McpRuntimeNotice::is_active_for_current_user() ],
			[ 'id' => 'domain_mismatch', 'capability' => 'manage_options', 'active' => [ PluginRegistration::class, 'domain_mismatch_active' ] ],
			[ 'id' => 'rescue_helper', 'capability' => 'manage_options', 'active' => [ RescueInstaller::class, 'has_notice' ] ],
		];
	}

	/** The number of warnings the current user would see on a Stonewright screen. */
	public static function count(): int {
		if ( null !== self::$count ) {
			return self::$count;
		}
		$count = 0;
		foreach ( self::checks() as $check ) {
			if ( ! current_user_can( $check['capability'] ) ) {
				continue;
			}
			try {
				if ( true === (bool) ( $check['active'] )() ) {
					++$count;
				}
			} catch ( \Throwable $failure ) {
				unset( $failure ); // Counts as inactive.
			}
		}
		self::$count = $count;

		return $count;
	}

	/**
	 * Use these checks instead of the real ones.
	 *
	 * @internal Tests only.
	 *
	 * @param list<Check>|null $checks Null restores the real ones.
	 */
	public static function use_checks( ?array $checks ): void {
		self::$override = $checks;
		self::$count    = null;
	}

	/** @internal Tests only. */
	public static function reset_for_tests(): void {
		self::$override = null;
		self::$count    = null;
	}
}
