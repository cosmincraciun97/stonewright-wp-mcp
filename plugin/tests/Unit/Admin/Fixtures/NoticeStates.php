<?php
/**
 * Puts a test site in the state where one of Stonewright's admin warnings has something to say.
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package Stonewright
 */

declare( strict_types=1 );

namespace Stonewright\WpMcp\Tests\Unit\Admin\Fixtures;

use Stonewright\WpMcp\Authorization\WordPress\AuthorizationLifecycle;
use Stonewright\WpMcp\Authorization\WordPress\AuthorizationStorage;
use Stonewright\WpMcp\Authorization\WordPress\CredentialKeys;
use Stonewright\WpMcp\Authorization\WordPress\Database;
use Stonewright\WpMcp\Core\McpAbilitiesCompatibilityPreflight;
use Stonewright\WpMcp\Core\RescueInstaller;
use Stonewright\WpMcp\Core\VendorGuard;
use Stonewright\WpMcp\Sandbox\SandboxFiles;
use Stonewright\WpMcp\Tests\Unit\Authorization\Fixtures\ScriptedClock;
use Stonewright\WpMcp\Tests\Unit\Authorization\WordPress\Fixtures\FakeTables;
use Stonewright\WpMcp\Tests\Unit\Authorization\WordPress\Fixtures\FakeWpdb;
use Stonewright\WpMcp\Tests\Unit\Authorization\WordPress\Fixtures\SequentialIdentifiers;
use Stonewright\WpMcp\Tests\Unit\Authorization\WordPress\Fixtures\StorageRig;

/**
 * The warnings that depend on the state of the site, by a short name: production_mode, sandbox_crash, oauth_keys,
 * mcp_route, domain_mismatch, rescue_helper and vendor_missing. The second active copy and the unmet requirements
 * need constants and are tested in their own process. Call arrange() from a test and cleanup() from tearDown().
 */
final class NoticeStates {

	/** @var list<string> */
	private static array $created_files = [];

	public static function arrange( string $notice ): void {
		switch ( $notice ) {
			case 'production_mode':
				$GLOBALS['stonewright_test_environment_type']            = 'production';
				$GLOBALS['stonewright_test_options']['stonewright_mode'] = 'development';
				break;
			case 'sandbox_crash':
				$directory = SandboxFiles::mu_dir();
				if ( ! is_dir( $directory ) ) {
					mkdir( $directory, 0777, true );
				}
				$file = $directory . '/' . SandboxFiles::active_prefix() . 'screens-rule.php.crashed';
				file_put_contents( $file, "<?php\n" );
				self::$created_files[] = $file;
				break;
			case 'oauth_keys':
				AuthorizationLifecycle::use_storage( self::storage_without_keys() );
				break;
			case 'mcp_route':
				$GLOBALS['stonewright_test_extra_plugins'] = [ 'foreign-seo/foreign-seo.php' => [ 'Name' => 'Foreign SEO Suite', 'Version' => '2.0.0' ] ];
				( new \ReflectionProperty( McpAbilitiesCompatibilityPreflight::class, 'current' ) )->setValue(
					null,
					[
						'compatible'       => false,
						'adapter'          => [
							'selected_owner'   => 'plugin:foreign-seo',
							'selected_version' => '0.4.0',
							'selection_state'  => 'selected',
							'foreign_runtime'  => false,
							'owner_details'    => [ [ 'owner' => 'plugin:foreign-seo', 'version' => '0.4.0', 'state' => 'autoloadable' ] ],
							'abi'              => [ 'status' => 'incompatible', 'issues' => [] ],
						],
						'blocking_reasons' => [ 'adapter_abi_incompatible' ],
					]
				);
				break;
			case 'domain_mismatch':
				$GLOBALS['stonewright_test_options']['stonewright_locked_domain'] = 'https://old.example/';
				$GLOBALS['stonewright_test_options']['stonewright_enabled']       = true;
				$GLOBALS['stonewright_test_home_url']                             = 'https://new.example/';
				break;
			case 'rescue_helper':
				RescueInstaller::override_source( sys_get_temp_dir() . '/sw-no-such-rescue-helper.php' );
				break;
			case 'vendor_missing':
				VendorGuard::set_error_for_tests( VendorGuard::missing_vendor_error() );
				break;
		}
	}

	/** Keys that are there, as after a successful retry. Call after arrange( 'oauth_keys' ). */
	public static function keys_present(): void {
		StorageRig::seed_keys();
	}

	public static function cleanup(): void {
		foreach ( self::$created_files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		self::$created_files = [];
		AuthorizationLifecycle::use_storage( null );
		RescueInstaller::override_source( null );
		VendorGuard::reset_for_tests();
		McpAbilitiesCompatibilityPreflight::reset_for_tests();
		unset( $GLOBALS['stonewright_test_home_url'], $GLOBALS['stonewright_test_extra_plugins'] );
		$GLOBALS['stonewright_test_environment_type'] = 'local';
		$GLOBALS['stonewright_test_options']          = [];
	}

	private static function storage_without_keys(): AuthorizationStorage {
		unset( $GLOBALS['stonewright_test_options'][ CredentialKeys::PRIVATE_KEY_OPTION ], $GLOBALS['stonewright_test_options'][ CredentialKeys::ENCRYPTION_KEY_OPTION ] );
		$db   = new Database( new FakeWpdb( new FakeTables() ) );
		$keys = new CredentialKeys(
			$db,
			static fn ( ?string $configuration ): array => [ null, 'no configuration' ],
			static fn ( int $length ): string => str_repeat( "\x03", $length ),
			[ null ]
		);

		return new AuthorizationStorage(
			$db,
			new ScriptedClock( [ StorageRig::T ] ),
			new SequentialIdentifiers(),
			StorageRig::ISSUER,
			[ StorageRig::RESOURCE ],
			60,
			static fn ( $sql ): array => [],
			static fn (): string => 'synthetic-binding-secret',
			$keys
		);
	}
}
