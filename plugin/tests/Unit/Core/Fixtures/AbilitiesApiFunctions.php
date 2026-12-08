<?php
/**
 * A minimal Abilities API for a test that runs in its own PHP process: registered abilities are kept in
 * $GLOBALS['stonewright_test_registered_abilities'], and nothing is registered unless the code under test does it.
 * Load it only in a separate process: it defines global functions that other tests rely on being absent.
 */

namespace {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		function wp_register_ability( string $name, array $args = [] ): ?object {
			unset( $args );
			$GLOBALS['stonewright_test_registered_abilities'][ $name ] = true;

			return new class( $name ) {
				public function __construct( private string $name ) {}
				public function get_name(): string {
					return $this->name;
				}
			};
		}
	}

	if ( ! function_exists( 'wp_get_abilities' ) ) {
		/** @return list<object> */
		function wp_get_abilities(): array {
			$abilities = [];
			foreach ( array_keys( (array) ( $GLOBALS['stonewright_test_registered_abilities'] ?? [] ) ) as $name ) {
				$abilities[] = new class( (string) $name ) {
					public function __construct( private string $name ) {}
					public function get_name(): string {
						return $this->name;
					}
				};
			}

			return $abilities;
		}
	}
}
