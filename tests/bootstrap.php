<?php
/**
 * Minimal WordPress stubs so the plugin's pure helpers can be unit-tested without WordPress.
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['wcel_test_options'] = array( 'admin_email' => 'admin@example.test' );
$GLOBALS['wcel_test_filters'] = array();

function add_action( ...$args ) { $GLOBALS['wcel_test_actions'][] = $args[0]; }
function add_shortcode( ...$args ) {}
function add_filter( $hook, $cb, ...$rest ) { $GLOBALS['wcel_test_filters'][ $hook ][] = $cb; }
function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['wcel_test_filters'][ $hook ] ?? array() as $cb ) {
		$value = $cb( $value, ...$args );
	}
	return $value;
}
function get_option( $key, $default = false ) { return $GLOBALS['wcel_test_options'][ $key ] ?? $default; }
function get_bloginfo( $what ) { return 'name' === $what ? 'Teszt Bolt' : ''; }
function get_privacy_policy_url() { return 'https://example.test/adatvedelem/'; }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }

require_once __DIR__ . '/../online-elallas-woocommerce.php';
