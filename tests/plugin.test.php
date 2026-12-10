<?php
/**
 * Standalone unit tests for online-elallas-woocommerce.php (no WordPress needed).
 * Run: php tests/plugin.test.php
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$passed = 0;
$failed = 0;

function assert_eq( $expected, $actual, string $label ): void {
	global $passed, $failed;
	if ( $expected === $actual ) {
		$passed++;
		echo "[PASS] {$label}\n";
	} else {
		$failed++;
		fwrite( STDERR, "[FAIL] {$label}\n  Expected: " . var_export( $expected, true ) . "\n  Actual:   " . var_export( $actual, true ) . "\n" );
	}
}

// 1. CIDR / Cloudflare-aware client IP -------------------------------------------------------
assert_eq( true, wcel_ip_in_cidr( '173.245.48.10', '173.245.48.0/20' ), 'IPv4 inside /20' );
assert_eq( false, wcel_ip_in_cidr( '173.245.64.1', '173.245.48.0/20' ), 'IPv4 outside /20' );
assert_eq( true, wcel_ip_in_cidr( '2606:4700::1111', '2606:4700::/32' ), 'IPv6 inside /32' );
assert_eq( false, wcel_ip_in_cidr( '2001:db8::1', '2606:4700::/32' ), 'IPv6 outside /32' );
assert_eq( false, wcel_ip_in_cidr( '10.0.0.1', '2606:4700::/32' ), 'IPv4 vs IPv6 range never matches' );
assert_eq( false, wcel_ip_in_cidr( 'not-an-ip', '10.0.0.0/8' ), 'invalid IP rejected' );
assert_eq( false, wcel_ip_in_cidr( '10.0.0.1', '10.0.0.0' ), 'range without mask rejected' );
assert_eq( true, wcel_ip_in_cidr( '10.255.1.2', '10.0.0.0/8' ), 'full-byte mask /8' );
assert_eq( true, wcel_is_cloudflare_ip( '104.16.0.1' ), 'Cloudflare edge IP recognised' );
assert_eq( false, wcel_is_cloudflare_ip( '8.8.8.8' ), 'non-Cloudflare IP' );

$_SERVER = array( 'REMOTE_ADDR' => '203.0.113.7', 'HTTP_CF_CONNECTING_IP' => '198.51.100.1' );
assert_eq( '203.0.113.7', wcel_client_ip(), 'direct request: spoofed CF-Connecting-IP is ignored' );
$_SERVER = array( 'REMOTE_ADDR' => '172.64.1.1', 'HTTP_CF_CONNECTING_IP' => '198.51.100.1' );
assert_eq( '198.51.100.1', wcel_client_ip(), 'behind Cloudflare: CF-Connecting-IP is trusted' );
$_SERVER = array( 'REMOTE_ADDR' => '172.64.1.1' );
assert_eq( '', wcel_client_ip(), 'Cloudflare edge without client header: no IP (no shared-edge penalty)' );
$_SERVER = array( 'REMOTE_ADDR' => '172.64.1.1', 'HTTP_CF_CONNECTING_IP' => '104.16.0.1' );
assert_eq( '', wcel_client_ip(), 'CF-Connecting-IP pointing to another Cloudflare IP is not trusted' );
$_SERVER = array( 'REMOTE_ADDR' => 'garbage' );
assert_eq( '', wcel_client_ip(), 'invalid REMOTE_ADDR' );
$_SERVER = array();

// 2. Tokens & order numbers --------------------------------------------------------------------
assert_eq( 'abc123', wcel_hex( 'ABC-123<xyz>' ), 'hex sanitiser keeps lowercase hex only' );
assert_eq( '', wcel_hex( array( 'x' ) ), 'hex sanitiser rejects arrays' );
assert_eq( '89123', wcel_normalize_order_number( '#89123' ), 'order number "#89123"' );
assert_eq( '89123', wcel_normalize_order_number( ' # 89123 ' ), 'order number with spaces' );
assert_eq( '', wcel_normalize_order_number( '#TESZT-001' ), '"#TESZT-001" is not turned into #1' );
assert_eq( '', wcel_normalize_order_number( '0' ), 'zero rejected' );
assert_eq( '', wcel_normalize_order_number( '12a' ), 'mixed digits/letters rejected' );

// 3. Business identity & texts -----------------------------------------------------------------
$full = array(
	'brand_name'         => 'Minta Bútor',
	'company_name'       => 'Minta Kft.',
	'company_address'    => '1234 Budapest, Minta utca 1.',
	'return_address'     => '1111 Budapest, Raktár utca 2.',
	'phone'              => '+36 1 234 5678',
	'email'              => 'hello@example.test',
	'terms_url'          => 'https://example.test/aszf/',
	'privacy_url'        => 'https://example.test/adatkezeles/',
	'page_slug'          => 'elallas',
	'seller_pays_return' => false,
);
assert_eq( 'Minta Bútor (Minta Kft.)', wcel_business_label( $full ), 'business label brand (company)' );
assert_eq( 'Minta Bútor (Minta Kft., 1234 Budapest, Minta utca 1.)', wcel_business_with_address( $full ), 'business with address' );
assert_eq( 'Minta Kft.', wcel_legal_name( $full ), 'legal name prefers company name' );
$brand_only = array( 'brand_name' => 'Teszt Bolt', 'company_name' => '', 'company_address' => '' );
assert_eq( 'Teszt Bolt', wcel_business_label( $brand_only ), 'label without company' );
assert_eq( 'Teszt Bolt', wcel_business_with_address( $brand_only ), 'with-address without company/address' );
assert_eq( 'Teszt Bolt', wcel_legal_name( $brand_only ), 'legal name falls back to brand' );
assert_eq( 'Same Kft. (1000 Bp.)', wcel_business_with_address( array( 'brand_name' => 'Same Kft.', 'company_name' => 'Same Kft.', 'company_address' => '1000 Bp.' ) ), 'identical brand/company not duplicated' );

$lines = wcel_return_info_lines( $full );
assert_eq( 'Visszaküldési cím: 1111 Budapest, Raktár utca 2. (személyes átadáshoz előzetes időpont-egyeztetés: +36 1 234 5678).', $lines[0], 'return address line with phone' );
assert_eq( true, false !== strpos( $lines[1], 'a fogyasztót terheli' ), 'default return-cost text: consumer pays' );
$lines = wcel_return_info_lines( array_merge( $full, array( 'seller_pays_return' => true, 'return_address' => '' ) ) );
assert_eq( array( 'A termék visszaküldésének közvetlen költségét a vállalkozás viseli.' ), $lines, 'seller pays return, no return address' );

assert_eq(
	array( 'Minta Bútor (Minta Kft.)', 'Székhely: 1234 Budapest, Minta utca 1. | Tel.: +36 1 234 5678 | E-mail: hello@example.test', 'ÁSZF: https://example.test/aszf/' ),
	wcel_signature_lines( $full, true ),
	'full signature'
);
assert_eq( array( 'Minta Bútor (Minta Kft.)', 'Tel.: +36 1 234 5678 | E-mail: hello@example.test' ), wcel_signature_lines( $full, false ), 'short signature (minimal receipt)' );
assert_eq( ' (elállási nyilatkozatát e-mailben is elküldheti: hello@example.test)', wcel_email_fallback_hint( $full ), 'e-mail fallback hint' );
assert_eq( '', wcel_email_fallback_hint( array( 'email' => '' ) ), 'no hint without e-mail' );

$decl = wcel_build_declaration_text(
	array( 'name' => 'Kovács Anna', 'email' => 'anna@example.test', 'order_id' => '#89123', 'order_date' => '', 'items' => '' ),
	$full
);
assert_eq( true, 0 === strpos( $decl, 'Alulírott Kovács Anna kijelentem, hogy a 45/2014. (II. 26.) Korm. rendelet alapján gyakorlom elállási jogomat a(z) Minta Bútor (Minta Kft., 1234 Budapest, Minta utca 1.) webáruházban' ), 'declaration names the business with address' );
assert_eq( true, false !== strpos( $decl, "- Rendelés vagy átvétel dátuma: Nem megadva\n- Elállással érintett termék(ek): A teljes megrendelés" ), 'declaration defaults for optional fields' );

// 4. Settings merge & filter -------------------------------------------------------------------
$GLOBALS['wcel_test_options']['wcel_settings'] = array( 'company_name' => 'Minta Kft.', 'email' => '', 'seller_pays_return' => true );
$s = wcel_settings();
assert_eq( 'Teszt Bolt', $s['brand_name'], 'settings: empty brand falls back to site name' );
assert_eq( 'admin@example.test', $s['email'], 'settings: empty e-mail falls back to admin e-mail' );
assert_eq( 'Minta Kft.', $s['company_name'], 'settings: saved company name' );
assert_eq( true, $s['seller_pays_return'], 'settings: boolean kept' );
assert_eq( 'https://example.test/adatvedelem/', $s['privacy_url'], 'settings: privacy URL defaults to WP privacy page' );
add_filter( 'wcel_settings', static function ( $v ) { $v['phone'] = '+36 30 000 0000'; return $v; } );
assert_eq( '+36 30 000 0000', wcel_settings()['phone'], 'settings: wcel_settings filter can override values' );

// 5. A second copy of the plugin (mu-plugin + regular plugin) must not fatal or double-register hooks --------
$actions_before = count( $GLOBALS['wcel_test_actions'] ?? array() );
$copy           = sys_get_temp_dir() . '/wcel-second-copy-' . getmypid() . '.php';
copy( __DIR__ . '/../online-elallas-woocommerce.php', $copy );
include $copy;
unlink( $copy );
assert_eq( $actions_before, count( $GLOBALS['wcel_test_actions'] ?? array() ), 'second copy returns early: no redeclare fatal, no duplicate hooks' );

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit( $failed > 0 ? 1 : 0 );
