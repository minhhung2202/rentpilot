<?php
/**
 * PHPUnit bootstrap for unit tests that run without WordPress.
 *
 * @package RentPilot
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'RENTPILOT_PATH', dirname( __DIR__ ) . '/' );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// Minimal stand-ins for the WordPress functions used by pure-PHP classes under test.
if ( ! function_exists( '__' ) ) {
	/**
	 * Translation stub: returns the text unchanged.
	 *
	 * @param string $text   Text.
	 * @param string $domain Text domain.
	 * @return string
	 */
	function __( $text, $domain = 'default' ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test stub of a WordPress function.
		unset( $domain );
		return $text;
	}
}

if ( ! function_exists( '_x' ) ) {
	/**
	 * Translation-with-context stub: returns the text unchanged.
	 *
	 * @param string $text    Text.
	 * @param string $context Context.
	 * @param string $domain  Text domain.
	 * @return string
	 */
	function _x( $text, $context, $domain = 'default' ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test stub of a WordPress function.
		unset( $context, $domain );
		return $text;
	}
}

$GLOBALS['rentpilot_test_filters'] = array();

if ( ! function_exists( 'add_filter' ) ) {
	/**
	 * Filter stub: registers a callback, run by the apply_filters() stub.
	 *
	 * @param string   $hook_name     Hook name.
	 * @param callable $callback      Callback.
	 * @param int      $priority      Priority.
	 * @param int      $accepted_args Accepted arguments.
	 * @return true
	 */
	function add_filter( $hook_name, $callback, $priority = 10, $accepted_args = 1 ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test stub of a WordPress function.
		$GLOBALS['rentpilot_test_filters'][ $hook_name ][ $priority ][] = array( $callback, (int) $accepted_args );
		ksort( $GLOBALS['rentpilot_test_filters'][ $hook_name ] );
		return true;
	}
}

if ( ! function_exists( 'remove_all_filters' ) ) {
	/**
	 * Filter stub: removes the callbacks of a hook.
	 *
	 * @param string $hook_name Hook name.
	 * @return true
	 */
	function remove_all_filters( $hook_name ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test stub of a WordPress function.
		unset( $GLOBALS['rentpilot_test_filters'][ $hook_name ] );
		return true;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * Filter stub: runs the callbacks added with the add_filter() stub.
	 *
	 * @param string $hook_name Hook name.
	 * @param mixed  $value     Value.
	 * @param mixed  ...$args   Other arguments.
	 * @return mixed
	 */
	function apply_filters( $hook_name, $value, ...$args ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test stub of a WordPress function.
		foreach ( $GLOBALS['rentpilot_test_filters'][ $hook_name ] ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$value = call_user_func_array( $callback[0], array_slice( array_merge( array( $value ), $args ), 0, $callback[1] ) );
			}
		}
		return $value;
	}
}

if ( ! function_exists( '_n' ) ) {
	/**
	 * Plural translation stub.
	 *
	 * @param string $single Singular text.
	 * @param string $plural Plural text.
	 * @param int    $number Number.
	 * @param string $domain Text domain.
	 * @return string
	 */
	function _n( $single, $plural, $number, $domain = 'default' ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test stub of a WordPress function.
		unset( $domain );
		return 1 === (int) $number ? $single : $plural;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * Option stub: the value in $GLOBALS['rentpilot_test_options'], else the default.
	 *
	 * @param string $option        Option name.
	 * @param mixed  $default_value Default value.
	 * @return mixed
	 */
	function get_option( $option, $default_value = false ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test stub of a WordPress function.
		return $GLOBALS['rentpilot_test_options'][ $option ] ?? $default_value;
	}
}

if ( ! function_exists( 'absint' ) ) {
	/**
	 * Absolute integer stub.
	 *
	 * @param mixed $maybeint Value.
	 * @return int
	 */
	function absint( $maybeint ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test stub of a WordPress function.
		return abs( (int) $maybeint );
	}
}

if ( ! function_exists( 'wp_sprintf' ) ) {
	/**
	 * Sprintf stub that also knows `%l` (a list: "a, b and c").
	 *
	 * @param string $pattern Pattern.
	 * @param mixed  ...$args Arguments.
	 * @return string
	 */
	function wp_sprintf( $pattern, ...$args ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test stub of a WordPress function.
		if ( '%l' === $pattern ) {
			$items = array_values( (array) ( $args[0] ?? array() ) );
			$last  = array_pop( $items );
			return array() === $items ? (string) $last : implode( ', ', $items ) . ' and ' . $last;
		}
		return vsprintf( $pattern, $args );
	}
}
