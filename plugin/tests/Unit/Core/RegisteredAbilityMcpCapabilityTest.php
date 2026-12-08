<?php
declare( strict_types=1 );

namespace Stonewright\WpMcp\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Stonewright\WpMcp\Abilities\Site\Ping;
use Stonewright\WpMcp\Core\AbilityRegistry;
use Stonewright\WpMcp\Core\RegisteredAbility;
use Stonewright\WpMcp\Tests\Unit\Core\Fixtures\RegisteredAbilityRig;

/**
 * An ability that something runs by name needs the Stonewright MCP capability
 * (`stonewright_mcp_required_capability`, `edit_posts` by default) on top of its own permission
 * callback. The check sits in RegisteredAbility, which only the runtimes that run an ability by
 * name reach; the plugin's own routes call the ability object directly and keep their own checks.
 *
 * Every test runs in its own process because it loads a synthetic core ability class.
 *
 * @covers \Stonewright\WpMcp\Core\RegisteredAbility
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class RegisteredAbilityMcpCapabilityTest extends TestCase {

	use RegisteredAbilityRig;

	private const REFUSAL = 'stonewright_mcp_capability_required';

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/fixtures/Compatibility/core-lifecycle-ability.php';
		$this->install_rig();
		$GLOBALS['stonewright_test_user_logged_in']  = true;
		$GLOBALS['stonewright_test_current_user_id'] = 7;
		$GLOBALS['stonewright_test_user_caps']       = [ 'read' => true ];
		$GLOBALS['stonewright_test_options']         = [
			'stonewright_enabled'              => true,
			'stonewright_disabled_abilities'   => [],
			'stonewright_mode'                 => 'development',
			'stonewright_essential_tools_mode' => true,
			'stonewright_mcp_surface'          => 'essential',
		];
	}

	protected function tearDown(): void {
		$this->remove_rig();
		$GLOBALS['stonewright_test_user_logged_in']  = false;
		$GLOBALS['stonewright_test_current_user_id'] = 0;
		$GLOBALS['stonewright_test_user_caps']       = [];
		$GLOBALS['stonewright_test_options']         = [];
	}

	/**
	 * @param list<string> $caps Capabilities the signed-in account holds, besides `read`.
	 */
	private function sign_in_with( array $caps ): void {
		$GLOBALS['stonewright_test_user_caps'] = array_fill_keys( array_merge( [ 'read' ], $caps ), true );
	}

	private function require_capability( string $capability ): void {
		$this->filter( 'stonewright_mcp_required_capability', static fn (): string => $capability );
	}

	private static function assert_capability_refusal( mixed $result ): void {
		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( self::REFUSAL, $result->get_error_code() );
		self::assertSame( 403, $result->get_error_data()['status'] );
	}

	/**
	 * @return array<string, array{0: string, 1: list<string>}>
	 */
	public static function accounts_below_the_capability(): array {
		return [
			'default capability, read only'                  => [ 'edit_posts', [] ],
			'raised capability, an account that edits posts' => [ 'manage_options', [ 'edit_posts' ] ],
		];
	}

	/**
	 * @dataProvider accounts_below_the_capability
	 * @param list<string> $held
	 */
	public function test_both_permission_checks_refuse_an_account_below_the_capability( string $required, array $held ): void {
		$this->require_capability( $required );
		$this->sign_in_with( $held );
		$ability = $this->ability();

		self::assert_capability_refusal( $ability->has_permission( [ 'value' => 'x' ] ) );
		self::assert_capability_refusal( $ability->check_permissions( [ 'value' => 'x' ] ) );
		self::assertSame( 0, $this->calls['permission'], 'The ability own permission callback is not consulted.' );
		self::assertSame( 0, $this->calls['execute'] );
	}

	public function test_the_default_capability_is_edit_posts(): void {
		$this->sign_in_with( [ 'edit_posts' ] );
		$ability = $this->ability();

		self::assertTrue( $ability->has_permission( [ 'value' => 'x' ] ) );
		self::assertTrue( $ability->check_permissions( [ 'value' => 'x' ] ) );
		self::assertSame( 2, $this->calls['permission'] );
	}

	public function test_a_lowered_capability_admits_an_account_that_only_reads(): void {
		$this->require_capability( 'read' );

		self::assertTrue( $this->ability()->has_permission( [ 'value' => 'x' ] ) );
	}

	public function test_an_account_with_the_raised_capability_gets_the_permission_callbacks_own_answer(): void {
		$this->require_capability( 'manage_options' );
		$this->sign_in_with( [ 'manage_options' ] );

		self::assertTrue( $this->ability()->has_permission( [ 'value' => 'x' ] ) );
		self::assertTrue( $this->ability()->check_permissions( [ 'value' => 'x' ] ) );
	}

	public function test_a_refusal_by_the_permission_callback_stays_a_refusal_for_an_account_with_the_capability(): void {
		$this->sign_in_with( [ 'edit_posts' ] );
		$ability = $this->ability(
			[
				'permission_callback' => function (): \WP_Error {
					++$this->calls['permission'];
					return new \WP_Error( 'own_refusal', 'Refused by the ability.' );
				},
			]
		);

		$result = $ability->has_permission( [ 'value' => 'x' ] );

		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 'own_refusal', $result->get_error_code() );
		self::assertSame( 1, $this->calls['permission'] );

		$denied = $this->ability( [ 'permission_callback' => static fn (): bool => false ] );
		self::assertFalse( $denied->check_permissions( [ 'value' => 'x' ] ) );
	}

	public function test_the_capability_refusal_comes_before_input_validation(): void {
		$this->count_filter( 'wp_ability_validate_input' );
		$this->count_filter( 'wp_ability_normalize_input' );
		$ability = $this->ability();

		// Invalid input: the schema requires `value`, forbids other properties and wants a string.
		$result = $ability->has_permission( [ 'unexpected_property' => 1 ] );

		self::assert_capability_refusal( $result );
		self::assertSame( 0, $this->calls['wp_ability_validate_input'], 'The input is not validated for an account below the capability.' );
		self::assertSame( 0, $this->calls['wp_ability_normalize_input'] );
		$message = $result->get_error_message();
		self::assertStringNotContainsString( 'unexpected_property', $message );
		self::assertStringNotContainsString( 'value', $message );
		self::assertStringNotContainsString( 'additional', strtolower( $message ) );
		self::assertSame( [ 'status' => 403 ], $result->get_error_data() );
	}

	public function test_an_account_with_the_capability_still_gets_the_schema_refusal_for_invalid_input(): void {
		$this->sign_in_with( [ 'edit_posts' ] );

		$result = $this->ability()->has_permission( [ 'unexpected_property' => 1 ] );

		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 'ability_invalid_input', $result->get_error_code() );
		self::assertSame( 0, $this->calls['permission'] );
	}

	public function test_a_signed_out_caller_is_refused_with_the_unauthenticated_status(): void {
		$GLOBALS['stonewright_test_user_logged_in']  = false;
		$GLOBALS['stonewright_test_current_user_id'] = 0;
		$GLOBALS['stonewright_test_user_caps']       = [];

		$result = $this->ability()->has_permission( [ 'value' => 'x' ] );

		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( self::REFUSAL, $result->get_error_code() );
		self::assertSame( 401, $result->get_error_data()['status'] );
	}

	public function test_the_permission_result_filter_cannot_lift_the_capability_refusal(): void {
		$this->filter( 'wp_ability_permission_result', static fn (): bool => true );

		self::assert_capability_refusal( $this->ability()->check_permissions( [ 'value' => 'x' ] ) );
		self::assertSame( 0, $this->calls['wp_ability_permission_result'], 'The refusal is issued before the permission filter runs.' );
	}

	/**
	 * @dataProvider accounts_below_the_capability
	 * @param list<string> $held
	 */
	public function test_execute_runs_nothing_for_an_account_below_the_capability( string $required, array $held ): void {
		$this->require_capability( $required );
		$this->sign_in_with( $held );

		$result = $this->ability()->execute( [ 'value' => 'x' ] );

		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 0, $this->calls['execute'], 'The execute callback never runs.' );
		self::assertSame( 0, $this->calls['permission'] );
	}

	public function test_execute_runs_the_ability_for_an_account_with_the_capability(): void {
		$this->require_capability( 'manage_options' );
		$this->sign_in_with( [ 'manage_options' ] );

		self::assertSame( [ 'ok' => true ], $this->ability()->execute( [ 'value' => 'x' ] ) );
		self::assertSame( 1, $this->calls['permission'], 'The repeated permission check inside execute() reuses the validated input.' );
		self::assertSame( 1, $this->calls['execute'] );
	}

	public function test_execute_applies_each_lifecycle_filter_once_with_the_capability(): void {
		$this->sign_in_with( [ 'edit_posts' ] );
		$this->count_filter( 'wp_ability_validate_input' );
		$this->count_filter( 'wp_ability_permission_result' );

		self::assertSame( [ 'ok' => true ], $this->ability()->execute( [ 'value' => 'x' ] ) );

		self::assertSame( 1, $this->calls['wp_ability_validate_input'] );
		self::assertSame( 1, $this->calls['wp_ability_permission_result'] );
	}

	public function test_the_registry_registration_args_run_an_ability_only_with_the_capability(): void {
		$args = AbilityRegistry::registration_args( new Ping() );
		self::assertSame( RegisteredAbility::class, $args['ability_class'] );
		$ability = new RegisteredAbility( 'stonewright/ping', $args );

		self::assert_capability_refusal( $ability->check_permissions( [] ) );
		self::assertInstanceOf( \WP_Error::class, $ability->execute( [] ) );

		$this->sign_in_with( [ 'edit_posts' ] );

		self::assertTrue( $ability->check_permissions( [] ) );
		self::assertTrue( $ability->execute( [] )['ok'] );
	}

	/**
	 * The plugin's own routes (the REST runner, Direct, Design Studio, the block queue) call the ability
	 * object, never RegisteredAbility, and answer to their own permission checks.
	 */
	public function test_the_ability_object_still_runs_for_an_account_below_the_mcp_capability(): void {
		$this->require_capability( 'manage_options' );
		$this->sign_in_with( [] );
		$ping = new Ping();

		self::assertTrue( $ping->permission_callback( [] ) );
		$result = AbilityRegistry::execute_with_context_guard( $ping, [] );

		self::assertIsArray( $result );
		self::assertTrue( $result['ok'] );
	}
}
