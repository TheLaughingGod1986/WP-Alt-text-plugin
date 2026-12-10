<?php
/**
 * WordPress stubs for the usage analytics opt-in prompt tests. Builds on the
 * first-run stubs (screen, caps, nonces, redirects via $GLOBALS['fr']) and adds
 * the few extras this prompt touches.
 */
declare(strict_types=1);

require_once __DIR__ . '/stubs-first-run.php';

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! function_exists( 'add_option' ) ) {
	function add_option( $key, $value = '', $dep = '', $autoload = 'yes' ) {
		if ( array_key_exists( $key, $GLOBALS['bbai_test_options'] ) ) {
			return false;
		}
		$GLOBALS['bbai_test_options'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'wp_kses' ) ) {
	function wp_kses( $string, $allowed = array(), $protocols = array() ) {
		return $string;
	}
}
