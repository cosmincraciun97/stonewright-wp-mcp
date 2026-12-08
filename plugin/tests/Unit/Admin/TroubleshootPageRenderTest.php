<?php
declare( strict_types=1 );

namespace Stonewright\WpMcp\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Stonewright\WpMcp\Admin\Pages\TroubleshootPage;
use Stonewright\WpMcp\Authorization\WordPress\AuthorizationLifecycle;
use Stonewright\WpMcp\Authorization\WordPress\HttpSurface;
use Stonewright\WpMcp\Core\McpAbilitiesCompatibilityPreflight;
use Stonewright\WpMcp\Tests\Unit\Authorization\WordPress\Fixtures\HttpRig;
use Stonewright\WpMcp\Tests\Unit\Authorization\WordPress\Fixtures\StorageRig;

/**
 * The Troubleshoot screen: connection checks with their OAuth transport result, the
 * MCP runtime compatibility card and the Elementor provider summary.
 *
 * @covers \Stonewright\WpMcp\Admin\Pages\TroubleshootPage
 */
final class TroubleshootPageRenderTest extends TestCase {

	private HttpRig $http;

	protected function setUp(): void {
		StorageRig::reset_globals();
		$this->http = new HttpRig();
		HttpSurface::use_site( HttpRig::site( true, 'production', 'pretty', 'https://example.com' ) );
		AuthorizationLifecycle::use_storage( $this->http->storage );
		$GLOBALS['stonewright_test_user_caps']                      = [ 'manage_options' => true ];
		$GLOBALS['stonewright_test_current_user_id']                = 1;
		$GLOBALS['stonewright_test_options']['stonewright_enabled'] = '1';
		$GLOBALS['stonewright_test_transients']                     = [];
		$_GET = [];
	}

	protected function tearDown(): void {
		HttpSurface::use_site( null );
		AuthorizationLifecycle::use_storage( null );
		StorageRig::reset_globals();
		$GLOBALS['stonewright_test_current_user_id'] = 0;
		$GLOBALS['stonewright_test_transients']      = [];
		unset( $_SERVER['REMOTE_ADDR'], $GLOBALS['stonewright_test_extra_plugins'] );
		McpAbilitiesCompatibilityPreflight::reset_for_tests();
		$_GET = [];
	}

	private static function render(): string {
		ob_start();
		try {
			TroubleshootPage::render();
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	public function test_the_page_renders_the_checks_and_runtime_sections_inside_the_shell(): void {
		$html = self::render();

		self::assertStringContainsString( 'data-sw-shell', $html );
		self::assertStringContainsString( '<h1 class="sw-ui-page-title">Troubleshoot</h1>', $html );
		self::assertSame( 1, substr_count( $html, '<h1' ) );
		self::assertStringContainsString( 'Connection checks', $html );
		self::assertStringContainsString( 'id="stonewright-diagnostics-form"', $html );
		self::assertStringContainsString( 'name="action" value="stonewright_run_diagnostics"', $html );
		self::assertStringContainsString( 'name="stonewright_diagnostics_return" value="stonewright-troubleshoot"', $html );
		self::assertStringContainsString( 'OAuth transport', $html );
		self::assertStringContainsString( 'MCP runtime compatibility', $html );
		self::assertStringContainsString( 'Elementor provider discovery', $html );
		self::assertSame( substr_count( $html, '<section' ), substr_count( $html, '</section>' ) );
		self::assertStringNotContainsString( 'sw-diag-card', $html );
		self::assertStringNotContainsString( 'sw-setup-diagnostics', $html );
		self::assertStringContainsString( 'class="sw-ui sw-ui-page sw-troubleshoot-page"', $html );
	}

	public function test_a_public_plain_http_site_shows_the_oauth_transport_problem(): void {
		HttpSurface::use_site( HttpRig::site( true, 'production', 'pretty', 'http://example.com' ) );

		$html = self::render();

		self::assertMatchesRegularExpression( '/OAuth transport.*?OAuth is disabled on public plain HTTP sites\..*?sw-ui-badge--danger/s', $html );
	}

	public function test_the_last_saved_report_is_shown_escaped_after_a_run(): void {
		$_GET['stonewright_diagnostics'] = '1';
		update_option(
			'stonewright_diagnostics_last',
			[
				'method'   => 'oauth-http',
				'checks'   => [
					[
						'id'      => 'synthetic',
						'label'   => 'Synthetic <b>check</b>',
						'status'  => 'problem',
						'summary' => 'Synthetic summary',
					],
				],
				'versions' => [
					'plugin'             => '0.0.0-test',
					'companion_contract' => '1.0.0',
				],
			]
		);

		$html = self::render();

		self::assertStringContainsString( 'Synthetic &lt;b&gt;check&lt;/b&gt;', $html );
		self::assertStringNotContainsString( 'Synthetic <b>check</b>', $html );
		self::assertStringContainsString( 'Synthetic summary', $html );
	}

	/** @param list<string> $blocking */
	private static function runtime( bool $compatible, array $blocking, bool $foreign ): void {
		$GLOBALS['stonewright_test_extra_plugins'] = [ 'foreign-seo/foreign-seo.php' => [ 'Name' => 'Foreign SEO Suite', 'Version' => '2.0.0' ] ];
		$property                                  = new \ReflectionProperty( McpAbilitiesCompatibilityPreflight::class, 'current' );
		$property->setValue(
			null,
			[
				'compatible'       => $compatible,
				'adapter'          => [
					'class'            => 'WP\\MCP\\Core\\McpAdapter',
					'status'           => 'loaded',
					'selected_owner'   => 'plugin:foreign-seo',
					'selected_version' => $foreign ? '0.5.0' : '0.4.0',
					'selection_state'  => 'selected',
					'foreign_runtime'  => $foreign,
					'owner_details'    => [ [ 'owner' => 'plugin:foreign-seo', 'version' => $foreign ? '0.5.0' : '0.4.0', 'state' => 'autoloadable' ] ],
					'abi'              => [ 'status' => $compatible ? 'compatible' : 'incompatible', 'issues' => $compatible ? [] : [ 'unsupported_package_version' ] ],
					'reason'           => $compatible ? null : 'runtime_abi_incompatible',
				],
				'abilities'        => [],
				'blocking_reasons' => $blocking,
			]
		);
	}

	public function test_a_blocked_adapter_is_explained_with_its_plugin_version_and_what_to_do(): void {
		self::runtime( false, [ 'adapter_abi_incompatible' ], false );

		$html = self::render();

		self::assertStringContainsString( 'MCP route unavailable', $html );
		self::assertStringContainsString( 'Foreign SEO Suite', $html );
		self::assertStringContainsString( '0.4.0', $html );
		self::assertStringContainsString( 'MCP clients cannot connect', $html );
		self::assertStringContainsString( '0.5.0 or newer', $html );
		self::assertMatchesRegularExpression( '/MCP route unavailable.*?sw-ui-callout--danger|sw-ui-callout--danger.*?MCP route unavailable/s', $html );
	}

	public function test_another_plugins_adapter_that_works_is_named_as_information(): void {
		self::runtime( true, [], true );

		$html = self::render();

		self::assertStringContainsString( 'Runtime contract compatible', $html );
		self::assertStringContainsString( 'Foreign SEO Suite', $html );
		self::assertStringContainsString( '0.5.0', $html );
		self::assertStringContainsString( 'MCP adapter in use', $html );
		self::assertStringNotContainsString( 'MCP route unavailable', $html );
	}

	public function test_stonewrights_own_adapter_is_named_with_its_version_as_information(): void {
		( new \ReflectionProperty( McpAbilitiesCompatibilityPreflight::class, 'current' ) )->setValue(
			null,
			[ 'compatible' => true, 'adapter' => [ 'selected_owner' => 'plugin:stonewright', 'selected_version' => '0.6.1', 'foreign_runtime' => false ], 'abilities' => [], 'blocking_reasons' => [] ]
		);

		$html = self::render();

		self::assertStringContainsString( 'MCP adapter in use', $html );
		self::assertStringContainsString( 'The MCP adapter bundled with Stonewright (version 0.6.1) serves the MCP route.', $html );
		self::assertDoesNotMatchRegularExpression( '/sw-ui-callout--warn[^<]*>.*?MCP adapter in use/s', $html );
	}

	public function test_an_adapter_outside_the_tested_range_is_a_warning_that_names_the_range(): void {
		self::runtime( true, [], true );

		$html = self::render();

		self::assertMatchesRegularExpression( '/sw-ui-callout--warn[^<]*>.*?MCP adapter in use/s', $html );
		self::assertStringContainsString( 'outside the range Stonewright is tested with', $html );
	}
	/** @return array<string,array<string,mixed>> */
	private static function left_out( string $server, string $kind, array $names, int $count ): array {
		return [
			'fingerprint-' . $server . $kind => [
				'server'          => $server,
				'kind'            => $kind,
				'names'           => $names,
				'count'           => $count,
				'adapter_owner'   => 'plugin:foreign-seo',
				'adapter_version' => '0.5.0',
				'first_seen'      => time() - 3600,
				'last_seen'       => time() - 60,
			],
		];
	}

	public function test_tools_a_server_had_to_leave_out_are_listed_as_a_warning(): void {
		self::runtime( true, [], true );
		$GLOBALS['stonewright_test_options']['stonewright_mcp_dropped_components'] = self::left_out( 'mcp-adapter-default-server', 'tools', [ 'acme/missing', 'acme/gone' ], 12 );

		$html = self::render();

		self::assertStringContainsString( 'Left out of an MCP server', $html );
		self::assertStringContainsString( 'mcp-adapter-default-server', $html );
		self::assertStringContainsString( 'acme/missing, acme/gone', $html );
		self::assertStringContainsString( '12', $html );
		self::assertStringContainsString( '0.5.0', $html );
		self::assertMatchesRegularExpression( '/sw-ui-callout--warn[^<]*>.*?Left out of an MCP server/s', $html );
		self::assertStringContainsString( 'Runtime contract compatible', $html, 'the route itself still works' );
		self::assertStringContainsString( 'no ability is registered under these names', $html );
		self::assertStringNotContainsString( 'Another plugin listed them', $html, 'the names may be the adapter\'s own or Stonewright\'s' );
	}

	public function test_a_record_names_are_escaped(): void {
		self::runtime( true, [], true );
		$GLOBALS['stonewright_test_options']['stonewright_mcp_dropped_components'] = self::left_out( 'mcp-adapter-default-server', 'tools', [ 'acme/a&b' ], 1 );

		$html = self::render();

		self::assertStringContainsString( 'acme/a&amp;b', $html );
		self::assertStringNotContainsString( 'acme/a&b', $html );
	}

	public function test_nothing_is_said_about_left_out_tools_when_none_were(): void {
		self::runtime( true, [], true );

		self::assertStringNotContainsString( 'Left out of an MCP server', self::render() );
	}

	public function test_the_page_refuses_without_manage_options(): void {
		$GLOBALS['stonewright_test_user_caps'] = [];

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessageMatches( '/wp_die/' );
		self::render();
	}
}
