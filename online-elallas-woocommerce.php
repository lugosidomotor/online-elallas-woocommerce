<?php
/**
 * Plugin Name: Online elállás WooCommerce-hez
 * Plugin URI: https://github.com/lugosidomotor/online-elallas-woocommerce
 * Description: Kétlépcsős online elállási funkció („elállási gomb”) WooCommerce webáruházakhoz a 2023/2673/EU irányelv és a 45/2014. (II. 26.) Korm. rendelet szerint: megerősítő lépés, megváltoztathatatlan audit-napló, WooCommerce rendelés-egyeztetés, tartós adathordozós e-mail visszaigazolás.
 * Version: 2.2.0
 * Author: Dömötör Lugosi
 * Author URI: https://lugosidomotor.hu
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * WC requires at least: 7.0
 * WC tested up to: 11.3
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: online-elallas-woocommerce
 *
 * Normál pluginként (Bővítmények → Feltöltés) és mu-pluginként (wp-content/mu-plugins/) is működik.
 * Shortcode az elállási oldalra: [elallas_urlap]  (a korábbi [ap_elallas_urlap] is működik)
 *
 * Saját webáruházra fejlesztve – egyedi implementációhoz: https://lugosidomotor.hu
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( defined( 'WCEL_LOADED' ) ) {
	return;
}

// A korábbi, beégetett adatokkal futó ap-elallas.php mu-plugin még aktív: ne fusson két példány egyszerre.
if ( defined( 'AP_ELALLAS_LOADED' ) ) {
	add_action(
		'admin_notices',
		static function () {
			if ( current_user_can( 'manage_woocommerce' ) ) {
				echo '<div class="notice notice-warning"><p><strong>Online elállás WooCommerce-hez:</strong> a régi <code>ap-elallas.php</code> mu-plugin még aktív, ezért ez a bővítmény nem indult el. Töröld a régi fájlt a <code>wp-content/mu-plugins/</code> mappából – a rögzített nyilatkozatok és a shortcode megmaradnak.</p></div>';
			}
		}
	);
	return;
}

define( 'WCEL_LOADED', true );
define( 'WCEL_VERSION', '2.2.0' );
define( 'WCEL_SETTINGS_OPT', 'wcel_settings' );

// Tárolási kulcsok: a korábbi ap-elallas.php mu-pluginnal való adatkompatibilitás miatt változatlanok
// (a már rögzített nyilatkozatok, munkamenetek és ütemezett újrapróbálások így tovább működnek).
define( 'WCEL_CPT', 'ap_elallas' );
define( 'WCEL_COOKIE', 'ap_elallas_sid' );
define( 'WCEL_META', '_ap_' );
define( 'WCEL_TRANSIENT', 'ap_el_' );

// Minden deklaráció ebben a feltételes blokkban van: így egy második példány (pl. mu-plugin + normál bővítmény
// egyszerre) a fenti korai `return`-nél kilép, és nem okoz „Cannot redeclare function” fatális hibát
// (a feltétel nélküli, fájlszintű függvényeket a PHP a `return` előtt is deklarálná).
if ( ! function_exists( 'wcel_settings' ) ) :

/* ---------------------------------------------------------------------------
 * 0. Beállítások
 * ------------------------------------------------------------------------- */

/**
 * Alapértelmezett beállítások. A cég adatait a WP Admin → Elállások → Beállítások oldalon kell megadni.
 */
function wcel_default_settings(): array {
	$site_name = function_exists( 'get_bloginfo' ) ? wp_strip_all_tags( (string) get_bloginfo( 'name' ) ) : '';
	return array(
		'brand_name'         => '' !== $site_name ? $site_name : 'Webáruház',
		'company_name'       => '',
		'company_address'    => '',
		'return_address'     => '',
		'phone'              => '',
		'email'              => function_exists( 'get_option' ) ? (string) get_option( 'admin_email' ) : '',
		'terms_url'          => '',
		'privacy_url'        => function_exists( 'get_privacy_policy_url' ) ? (string) get_privacy_policy_url() : '',
		'page_slug'          => 'elallas',
		'seller_pays_return' => false,
	);
}

/**
 * Aktuális beállítások (mentett értékek + alapértékek). Kódból felülírható a `wcel_settings` filterrel.
 */
function wcel_settings(): array {
	$saved = get_option( WCEL_SETTINGS_OPT, array() );
	$saved = is_array( $saved ) ? $saved : array();
	$out   = array_merge( wcel_default_settings(), array_filter( $saved, static function ( $v ) {
		return '' !== $v && null !== $v;
	} ) );
	if ( isset( $saved['seller_pays_return'] ) ) {
		$out['seller_pays_return'] = (bool) $saved['seller_pays_return'];
	}
	return (array) apply_filters( 'wcel_settings', $out );
}

/**
 * „Márka (Cégnév)” megjelenítés, pl. „Minta Bútor (Minta Kft.)”.
 */
function wcel_business_label( array $s ): string {
	$brand   = trim( (string) ( $s['brand_name'] ?? '' ) );
	$company = trim( (string) ( $s['company_name'] ?? '' ) );
	if ( '' === $brand ) {
		return $company;
	}
	if ( '' === $company || $company === $brand ) {
		return $brand;
	}
	return $brand . ' (' . $company . ')';
}

/**
 * A nyilatkozat címzettje székhellyel együtt, pl. „Minta Bútor (Minta Kft., 1234 Budapest, Minta utca 1.)”.
 */
function wcel_business_with_address( array $s ): string {
	$brand   = trim( (string) ( $s['brand_name'] ?? '' ) );
	$company = trim( (string) ( $s['company_name'] ?? '' ) );
	$address = trim( (string) ( $s['company_address'] ?? '' ) );
	$inner   = array_values( array_filter( array( $company !== $brand ? $company : '', $address ), 'strlen' ) );
	if ( '' === $brand ) {
		return implode( ', ', array_filter( array( $company, $address ), 'strlen' ) );
	}
	return empty( $inner ) ? $brand : $brand . ' (' . implode( ', ', $inner ) . ')';
}

/**
 * Az adatkezelő / jogi személy megnevezése (cégnév, ennek hiányában a márkanév).
 */
function wcel_legal_name( array $s ): string {
	$company = trim( (string) ( $s['company_name'] ?? '' ) );
	return '' !== $company ? $company : trim( (string) ( $s['brand_name'] ?? '' ) );
}

/**
 * Visszaküldési tájékoztató sorai (e-mail és visszaigazoló képernyő).
 */
function wcel_return_info_lines( array $s ): array {
	$lines  = array();
	$return = trim( (string) ( $s['return_address'] ?? '' ) );
	$phone  = trim( (string) ( $s['phone'] ?? '' ) );
	if ( '' !== $return ) {
		$lines[] = 'Visszaküldési cím: ' . $return . ( '' !== $phone ? ' (személyes átadáshoz előzetes időpont-egyeztetés: ' . $phone . ')' : '' ) . '.';
	}
	$lines[] = ! empty( $s['seller_pays_return'] )
		? 'A termék visszaküldésének közvetlen költségét a vállalkozás viseli.'
		: 'A termék visszaküldésének közvetlen költsége a 45/2014. (II. 26.) Korm. rendelet alapján – amennyiben erről a szerződéskötés előtt tájékoztatást kapott és azt a vállalkozás nem vállalta át – a fogyasztót terheli.';
	return $lines;
}

/**
 * E-mail aláírás sorai.
 */
function wcel_signature_lines( array $s, bool $with_address = true ): array {
	$lines   = array( wcel_business_label( $s ) );
	$contact = array();
	if ( $with_address && '' !== trim( (string) ( $s['company_address'] ?? '' ) ) ) {
		$contact[] = 'Székhely: ' . trim( (string) $s['company_address'] );
	}
	if ( '' !== trim( (string) ( $s['phone'] ?? '' ) ) ) {
		$contact[] = 'Tel.: ' . trim( (string) $s['phone'] );
	}
	if ( '' !== trim( (string) ( $s['email'] ?? '' ) ) ) {
		$contact[] = 'E-mail: ' . trim( (string) $s['email'] );
	}
	if ( ! empty( $contact ) ) {
		$lines[] = implode( ' | ', $contact );
	}
	if ( $with_address && '' !== trim( (string) ( $s['terms_url'] ?? '' ) ) ) {
		$lines[] = 'ÁSZF: ' . trim( (string) $s['terms_url'] );
	}
	return $lines;
}

/**
 * „… a(z) <email> címre” típusú alternatív csatorna-szöveg (üres, ha nincs e-mail cím megadva).
 */
function wcel_email_fallback_hint( array $s ): string {
	$email = trim( (string) ( $s['email'] ?? '' ) );
	return '' !== $email ? ' (elállási nyilatkozatát e-mailben is elküldheti: ' . $email . ')' : '';
}

/* ---------------------------------------------------------------------------
 * 1. Privát admin Custom Post Type a nyilatkozatok tartós tárolásához.
 *    Kizárólag `manage_woocommerce` jogosultsággal (Administrator + Shop Manager) érhető el.
 * ------------------------------------------------------------------------- */

add_action(
	'init',
	static function () {
		register_post_type(
			WCEL_CPT,
			array(
				'labels'              => array(
					'name'               => 'Elállási nyilatkozatok',
					'singular_name'      => 'Elállási nyilatkozat',
					'menu_name'          => 'Elállások',
					'not_found'          => 'Nincs még elállási nyilatkozat.',
					'not_found_in_trash' => 'A lomtár üres.',
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_rest'        => false,
				'menu_icon'           => 'dashicons-media-document',
				'capability_type'     => array( 'ap_elallas', 'ap_elallases' ),
				'capabilities'        => array(
					'edit_post'              => 'manage_woocommerce',
					'read_post'              => 'manage_woocommerce',
					'delete_post'            => 'manage_woocommerce',
					'edit_posts'             => 'manage_woocommerce',
					'edit_others_posts'      => 'manage_woocommerce',
					'publish_posts'          => 'manage_woocommerce',
					'read_private_posts'     => 'manage_woocommerce',
					'delete_posts'           => 'manage_woocommerce',
					'delete_private_posts'   => 'manage_woocommerce',
					'delete_published_posts' => 'manage_woocommerce',
					'delete_others_posts'    => 'manage_woocommerce',
					'edit_private_posts'     => 'manage_woocommerce',
					'edit_published_posts'   => 'manage_woocommerce',
					'create_posts'           => 'do_not_allow',
				),
				'map_meta_cap'        => false,
				'supports'            => array( 'title' ),
			)
		);
	}
);

/**
 * Csak olvasható részletnézet a WP Admin → Elállások bejegyzésben (a nyilatkozat szövege nem írható át).
 */
add_action(
	'add_meta_boxes_' . WCEL_CPT,
	static function () {
		add_meta_box(
			'wcel_details',
			'Rögzített elállási nyilatkozat (csak olvasható audit-rekord)',
			static function ( $post ) {
				if ( ! current_user_can( 'manage_woocommerce' ) ) {
					return;
				}
				$fields = array(
					'Hivatkozási szám'       => 'ref_id',
					'Beérkezés időpontja'    => 'timestamp',
					'Fogyasztó neve'         => 'name',
					'E-mail cím'             => 'email',
					'Rendelés / azonosító'   => 'order_id',
					'Rendelés/átvétel dátum' => 'order_date',
					'WooCommerce ellenőrzés' => 'wc_note',
					'E-mail mód'             => 'cust_mail_mode',
					'Belső admin e-mail'     => 'admin_mail_ok',
					'Ügyfél e-mail'          => 'cust_mail_ok',
				);
				echo '<table class="widefat striped" style="margin-bottom:14px;"><tbody>';
				foreach ( $fields as $label => $key ) {
					echo '<tr><th style="width:220px;">' . esc_html( $label ) . '</th><td>' . esc_html( (string) wcel_meta( $post->ID, $key ) ) . '</td></tr>';
				}
				echo '</tbody></table>';
				echo '<p><strong>Rögzített nyilatkozat pontos szövege:</strong></p>';
				echo '<pre style="background:#f6f7f7;border:1px solid #dcdcde;padding:12px;white-space:pre-wrap;font-family:inherit;">' . esc_html( (string) wcel_meta( $post->ID, 'declaration' ) ) . '</pre>';
			},
			WCEL_CPT,
			'normal',
			'high'
		);
	}
);

add_filter(
	'manage_' . WCEL_CPT . '_posts_columns',
	static function ( $cols ) {
		return array(
			'cb'            => $cols['cb'] ?? '',
			'title'         => 'Hivatkozási szám',
			'wcel_customer' => 'Fogyasztó',
			'wcel_order'    => 'Rendelés / Azonosító',
			'wcel_verified' => 'WC egyezés',
			'wcel_mail'     => 'E-mail küldés',
			'date'          => 'Beérkezés',
		);
	}
);

add_action(
	'manage_' . WCEL_CPT . '_posts_custom_column',
	static function ( $col, $post_id ) {
		if ( 'wcel_customer' === $col ) {
			echo esc_html( (string) wcel_meta( $post_id, 'name' ) ) . '<br /><small>' . esc_html( (string) wcel_meta( $post_id, 'email' ) ) . '</small>';
		} elseif ( 'wcel_order' === $col ) {
			echo esc_html( (string) wcel_meta( $post_id, 'order_id' ) );
		} elseif ( 'wcel_verified' === $col ) {
			echo 'yes' === (string) wcel_meta( $post_id, 'wc_verified' ) ? '<strong style="color:#1e6f3d;">Ellenőrzött egyezés</strong>' : '<span style="color:#9a5b00;">Kézi ellenőrzés</span>';
		} elseif ( 'wcel_mail' === $col ) {
			$adm  = 'yes' === wcel_meta( $post_id, 'admin_mail_ok' ) ? 'OK' : 'HIBA';
			$cust = (string) wcel_meta( $post_id, 'cust_mail_mode' );
			$cok  = 'yes' === wcel_meta( $post_id, 'cust_mail_ok' ) ? 'OK' : 'KÉZI/HIBA';
			echo esc_html( "Belső: {$adm} | Ügyfél ({$cust}): {$cok}" );
		}
	},
	10,
	2
);

/* ---------------------------------------------------------------------------
 * 2. Segédfüggvények (oldalfelismerés, munkamenet-süti, Cloudflare-tudatos IP, pontos WC egyezés).
 * ------------------------------------------------------------------------- */

function wcel_meta( int $post_id, string $key ) {
	return get_post_meta( $post_id, WCEL_META . $key, true );
}

function wcel_set_meta( int $post_id, string $key, $value ): void {
	update_post_meta( $post_id, WCEL_META . $key, wp_slash( $value ) );
}

function wcel_is_active_page(): bool {
	if ( is_admin() ) {
		return false;
	}
	$slug = (string) wcel_settings()['page_slug'];
	if ( '' !== $slug && is_page( $slug ) ) {
		return true;
	}
	$queried = get_queried_object();
	return ( $queried instanceof WP_Post )
		&& ( has_shortcode( (string) $queried->post_content, 'elallas_urlap' ) || has_shortcode( (string) $queried->post_content, 'ap_elallas_urlap' ) );
}

/**
 * Csak kisbetűs hexadecimális karakterek (tokenek, munkamenet-azonosítók).
 */
function wcel_hex( $raw ): string {
	return is_string( $raw ) ? (string) preg_replace( '/[^a-f0-9]/', '', strtolower( $raw ) ) : '';
}

function wcel_random_token(): string {
	try {
		return bin2hex( random_bytes( 16 ) );
	} catch ( Exception $e ) {
		return md5( wp_generate_password( 32, true, true ) . microtime( true ) );
	}
}

function wcel_read_sid(): string {
	$sid = isset( $_COOKIE[ WCEL_COOKIE ] ) ? wcel_hex( $_COOKIE[ WCEL_COOKIE ] ) : '';
	return 32 === strlen( $sid ) ? $sid : '';
}

function wcel_get_or_create_sid(): string {
	$sid = wcel_read_sid();
	if ( '' !== $sid ) {
		return $sid;
	}
	$sid = wcel_random_token();
	if ( ! headers_sent() ) {
		setcookie(
			WCEL_COOKIE,
			$sid,
			array(
				'expires'  => time() + 2 * HOUR_IN_SECONDS,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}
	$_COOKIE[ WCEL_COOKIE ] = $sid;
	return $sid;
}

/**
 * CIDR ellenőrzés IPv4/IPv6-ra, hogy a CF-Connecting-IP fejlécben CSAK valódi Cloudflare proxy mögött bízzunk.
 */
function wcel_ip_in_cidr( string $ip, string $cidr ): bool {
	if ( false === strpos( $cidr, '/' ) ) {
		return false;
	}
	list( $subnet, $mask ) = explode( '/', $cidr, 2 );
	$ip_bin     = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	$subnet_bin = @inet_pton( $subnet ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( false === $ip_bin || false === $subnet_bin || strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
		return false;
	}
	$mask       = (int) $mask;
	$full_bytes = intdiv( $mask, 8 );
	$rem_bits   = $mask % 8;
	if ( $full_bytes > 0 && substr( $ip_bin, 0, $full_bytes ) !== substr( $subnet_bin, 0, $full_bytes ) ) {
		return false;
	}
	if ( $rem_bits > 0 ) {
		$bitmask = ( 0xFF << ( 8 - $rem_bits ) ) & 0xFF;
		if ( ( ord( $ip_bin[ $full_bytes ] ) & $bitmask ) !== ( ord( $subnet_bin[ $full_bytes ] ) & $bitmask ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Cloudflare proxy IP-tartományok (https://www.cloudflare.com/ips/). Bővíthető a `wcel_cloudflare_cidrs` filterrel.
 */
function wcel_cloudflare_cidrs(): array {
	return (array) apply_filters(
		'wcel_cloudflare_cidrs',
		array(
			'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
			'141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
			'197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
			'104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
			'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
			'2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
		)
	);
}

function wcel_is_cloudflare_ip( string $ip ): bool {
	foreach ( wcel_cloudflare_cidrs() as $cidr ) {
		if ( wcel_ip_in_cidr( $ip, (string) $cidr ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Kliens IP a kvótákhoz. Cloudflare mögött a CF-Connecting-IP-t csak akkor fogadja el, ha a kérés valóban
 * Cloudflare edge-ről jött; kliens-fejléc nélküli edge esetén üres (inkább nincs IP-kvóta, mint közös büntetés).
 */
function wcel_client_ip(): string {
	$remote = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? trim( $_SERVER['REMOTE_ADDR'] ) : '';
	if ( ! filter_var( $remote, FILTER_VALIDATE_IP ) ) {
		return '';
	}
	if ( wcel_is_cloudflare_ip( $remote ) ) {
		$cf_ip = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && is_string( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? trim( $_SERVER['HTTP_CF_CONNECTING_IP'] ) : '';
		if ( '' !== $cf_ip && filter_var( $cf_ip, FILTER_VALIDATE_IP ) && ! wcel_is_cloudflare_ip( $cf_ip ) ) {
			return $cf_ip;
		}
		return '';
	}
	return $remote;
}

function wcel_scalar_post( string $key ): string {
	if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonces are verified per action.
		return '';
	}
	return (string) wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
}

function wcel_clean_line( string $raw ): string {
	return trim( (string) preg_replace( '/[\r\n]+/', ' ', sanitize_text_field( $raw ) ) );
}

/**
 * Rendelésszám normalizálása: „#89123” → „89123”; bármi más (pl. „#TESZT-001”) → '' (nem csinál belőle #1-et).
 */
function wcel_normalize_order_number( string $input ): string {
	$clean = ltrim( trim( $input ), "# \t" );
	return ( '' !== $clean && ctype_digit( $clean ) && (int) $clean > 0 ) ? $clean : '';
}

/**
 * Pontos WooCommerce rendelés-egyeztetés (azonosító + get_order_number() egyezés, HPOS-kompatibilis).
 */
function wcel_find_wc_order( string $order_input ) {
	if ( ! function_exists( 'wc_get_order' ) ) {
		return null;
	}
	$clean = wcel_normalize_order_number( $order_input );
	if ( '' === $clean ) {
		return null;
	}
	$order = wc_get_order( (int) $clean );
	if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
		return null;
	}
	if ( ltrim( trim( (string) $order->get_order_number() ), '#' ) !== $clean ) {
		return null;
	}
	return $order;
}

/**
 * Egységes elállási nyilatkozat szöveg (ellenőrző képernyő + audit-rekord + visszaigazoló e-mail).
 */
function wcel_build_declaration_text( array $data, array $s ): string {
	$items_txt = '' !== ( $data['items'] ?? '' ) ? $data['items'] : 'A teljes megrendelés';
	$date_txt  = '' !== ( $data['order_date'] ?? '' ) ? $data['order_date'] : 'Nem megadva';

	return "Alulírott {$data['name']} kijelentem, hogy a 45/2014. (II. 26.) Korm. rendelet alapján gyakorlom elállási jogomat a(z) " . wcel_business_with_address( $s ) . " webáruházban kötött alábbi szerződés / termék(ek) tekintetében:\n"
		. "- Fogyasztó neve: {$data['name']}\n"
		. "- E-mail cím (visszaigazoláshoz): {$data['email']}\n"
		. "- Rendelésszám / szerződés azonosítója: {$data['order_id']}\n"
		. "- Rendelés vagy átvétel dátuma: {$date_txt}\n"
		. "- Elállással érintett termék(ek): {$items_txt}";
}

/* ---------------------------------------------------------------------------
 * 3. E-mailek + egyszeri WP-Cron újrapróbálás
 * ------------------------------------------------------------------------- */

function wcel_send_emails( int $post_id, bool $is_retry = false ): array {
	$s           = wcel_settings();
	$ref_id      = (string) wcel_meta( $post_id, 'ref_id' );
	$timestamp   = (string) wcel_meta( $post_id, 'timestamp' );
	$name        = (string) wcel_meta( $post_id, 'name' );
	$email       = (string) wcel_meta( $post_id, 'email' );
	$order_id    = (string) wcel_meta( $post_id, 'order_id' );
	$declaration = (string) wcel_meta( $post_id, 'declaration' );
	$wc_note     = (string) wcel_meta( $post_id, 'wc_note' );
	$verified    = 'yes' === wcel_meta( $post_id, 'wc_verified' );
	$cust_mode   = (string) wcel_meta( $post_id, 'cust_mail_mode' );
	$admin_ok    = 'yes' === wcel_meta( $post_id, 'admin_mail_ok' );
	$cust_ok     = 'yes' === wcel_meta( $post_id, 'cust_mail_ok' );
	$shop_email  = trim( (string) $s['email'] );
	$brand       = wcel_business_label( $s );

	// 1) Belső értesítő (SOHA nincs benne felhasználói Reply-To fejléc).
	if ( ! $admin_ok && '' !== $shop_email ) {
		$flag = ( $verified && 'full' === $cust_mode )
			? '[Automatikus teljes visszaigazolás kiküldve]'
			: '[FIGYELEM: KÉZI VISSZAIGAZOLÁS SZÜKSÉGES]';

		$admin_subject = sprintf( '%s Elállási nyilatkozat %s – %s', $flag, $ref_id, $order_id );
		$admin_body    = "Új online elállási nyilatkozat érkezett és mentésre került a WordPress Elállások menüpontban (#{$post_id}).\n\n"
			. "Hivatkozási szám: {$ref_id}\n"
			. "Beérkezés pontos időpontja: {$timestamp}\n"
			. "Ügyfél e-mail mód: {$cust_mode}\n"
			. "--------------------------------------------------\n"
			. $declaration . "\n"
			. "--------------------------------------------------\n"
			. "WooCommerce belső ellenőrzés: {$wc_note}\n\n"
			. "FONTOS: Ügyfélnek külön, új e-mailben válaszolj (ne idézd vissza a belső WooCommerce adatokat ellenőrizetlen beküldőnek).\n"
			. 'Admin link: ' . admin_url( 'post.php?post=' . $post_id . '&action=edit' ) . "\n";

		$admin_ok = (bool) wp_mail( $shop_email, $admin_subject, $admin_body, array( 'Content-Type: text/plain; charset=UTF-8' ) );
		wcel_set_meta( $post_id, 'admin_mail_ok', $admin_ok ? 'yes' : 'no' );
	}

	// 2) Fogyasztói visszaigazolás tartós adathordozón.
	if ( ! $cust_ok && 'manual_deferred' !== $cust_mode ) {
		$cust_headers = array( 'Content-Type: text/plain; charset=UTF-8', 'Auto-Submitted: auto-generated' );
		if ( '' !== $shop_email ) {
			$cust_headers[] = 'Reply-To: ' . str_replace( array( '"', '<', '>', "\r", "\n" ), '', $brand ) . ' <' . $shop_email . '>';
		}

		if ( 'full' === $cust_mode ) {
			$cust_subject = sprintf( 'Visszaigazolás elállási nyilatkozat beérkezéséről (%s) – %s', $ref_id, (string) $s['brand_name'] );
			$cust_body    = "Tisztelt {$name}!\n\n"
				. 'Ezúton visszaigazoljuk, hogy online elállási nyilatkozata sikeresen beérkezett a(z) ' . $brand . " részére.\n\n"
				. "Hivatkozási szám: {$ref_id}\n"
				. "Beérkezés pontos időpontja: {$timestamp}\n\n"
				. "A beküldött elállási nyilatkozat tartalma:\n"
				. "--------------------------------------------------\n"
				. $declaration . "\n"
				. "--------------------------------------------------\n\n"
				. "Fontos tájékoztatás a továbbiakról:\n"
				. "- Jelen levél az elállási nyilatkozat beérkezésének jogszabály szerinti (45/2014. (II. 26.) Korm. rendelet 22. §) átvételi visszaigazolása, amely önmagában nem jelenti a 29. § szerinti jogszabályi kivételek (pl. egyedi gyártású / személyre szabott termék) elbírálását.\n"
				. "- A terméket az elállás közlésétől számított 14 napon belül kérjük visszaküldeni vagy személyesen visszaszolgáltatni.\n";
			foreach ( wcel_return_info_lines( $s ) as $line ) {
				$cust_body .= '- ' . $line . "\n";
			}
			$cust_body .= "- Jogszerű elállás esetén a visszatérítést a nyilatkozat beérkezésétől számított legfeljebb 14 napon belül teljesítjük (a termék visszaérkezéséig vagy a visszaküldés igazolásáig visszatartási joggal).\n\n"
				. "Üdvözlettel:\n"
				. implode( "\n", wcel_signature_lines( $s, true ) ) . "\n";
		} else {
			// Minimális, felhasználói szöveg nélküli átvételi nyugta (nem visszaélhető phishing-re).
			$cust_subject = sprintf( 'Elállási nyilatkozat átvételi nyugta (%s) – %s', $ref_id, (string) $s['brand_name'] );
			$cust_body    = "Tisztelt Ügyfelünk!\n\n"
				. 'Rendszerünk rögzített egy erre az e-mail címre hivatkozó online elállási nyilatkozatot a(z) ' . $brand . " felületén.\n\n"
				. "Hivatkozási szám: {$ref_id}\n"
				. "Beérkezés pontos időpontja: {$timestamp}\n\n"
				. "Mivel a megadott e-mail cím és rendelési azonosító automatikusan nem párosítható, kollégánk soron kívül ellenőrzi az adatokat és indokolatlan késedelem nélkül megküldi a részletes visszaigazolást.\n"
				. "Ha nem Ön nyújtotta be ezt a nyilatkozatot, kérjük, hagyja figyelmen kívül ezt az üzenetet.\n\n"
				. "Üdvözlettel:\n"
				. implode( "\n", wcel_signature_lines( $s, false ) ) . "\n";
		}

		$cust_ok = (bool) wp_mail( $email, $cust_subject, $cust_body, $cust_headers );
		wcel_set_meta( $post_id, 'cust_mail_ok', $cust_ok ? 'yes' : 'no' );
	}

	// Minimalizált diagnosztikai napló (személyes adat nélkül).
	if ( function_exists( 'wc_get_logger' ) ) {
		wc_get_logger()->info(
			sprintf(
				'Ref=%s | PostID=%d | Retry=%s | Verified=%s | Mode=%s | AdminMail=%s | CustMail=%s',
				$ref_id,
				$post_id,
				$is_retry ? 'yes' : 'no',
				$verified ? 'yes' : 'no',
				$cust_mode,
				$admin_ok ? 'OK' : 'FAIL',
				$cust_ok ? 'OK' : 'NO/DEFERRED'
			),
			array( 'source' => 'online-elallas' )
		);
	}

	if ( ! $is_retry && ( ! $admin_ok || ( 'manual_deferred' !== $cust_mode && ! $cust_ok ) ) ) {
		wp_schedule_single_event( time() + 300, 'wcel_retry_mail', array( $post_id ) );
	}

	return array(
		'admin_ok'  => $admin_ok,
		'cust_ok'   => $cust_ok,
		'cust_mode' => $cust_mode,
	);
}

$wcel_retry = static function ( $post_id ) {
	$post_id = (int) $post_id;
	if ( $post_id > 0 && get_post_type( $post_id ) === WCEL_CPT ) {
		wcel_send_emails( $post_id, true );
	}
};
add_action( 'wcel_retry_mail', $wcel_retry );
add_action( 'ap_elallas_retry_mail', $wcel_retry ); // Korábbi verzió által ütemezett újrapróbálások.

/* ---------------------------------------------------------------------------
 * 4. Cache tiltása + POST feldolgozás és PRG (303) a `template_redirect` alatt.
 * ------------------------------------------------------------------------- */

add_action( 'template_redirect', 'wcel_handle_request', 1 );

function wcel_handle_request(): void {
	if ( ! wcel_is_active_page() ) {
		return;
	}

	// WP Rocket / LiteSpeed / Cloudflare / böngésző cache tiltása az elállási oldalon.
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
	nocache_headers();
	if ( ! headers_sent() ) {
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true );
		header( 'X-LiteSpeed-Cache-Control: no-cache', true );
	}

	$sid      = wcel_get_or_create_sid();
	$page_url = (string) get_permalink();
	$method   = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';

	if ( 'POST' !== $method || ! isset( $_POST['ap_elallas_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return;
	}

	$s      = wcel_settings();
	$action = sanitize_key( wcel_scalar_post( 'ap_elallas_action' ) );
	$hint   = wcel_email_fallback_hint( $s );

	// 1. lépés: adatbekérés → validálás → piszkozat → 303 redirect.
	if ( 'review' === $action ) {
		$nonce     = wcel_scalar_post( 'ap_elallas_nonce_review' );
		$raw_email = trim( wcel_scalar_post( 'ap_email' ) );
		$raw_date  = wcel_clean_line( wcel_scalar_post( 'ap_order_date' ) );
		if ( '' !== $raw_date ) {
			// Megengedő opcionális dátumkezelés (pl. 2026.06.01 kézi formátum is).
			$raw_date = mb_substr( (string) preg_replace( '/[^\d.\-\/]/', '', $raw_date ), 0, 20, 'UTF-8' );
		}

		$data = array(
			'name'       => wcel_clean_line( wcel_scalar_post( 'ap_name' ) ),
			'email'      => $raw_email,
			'order_id'   => wcel_clean_line( wcel_scalar_post( 'ap_order_id' ) ),
			'order_date' => $raw_date,
			'items'      => trim( sanitize_textarea_field( wcel_scalar_post( 'ap_items' ) ) ),
		);

		$errors = array();
		if ( ! wp_verify_nonce( $nonce, 'ap_elallas_review' ) ) {
			$errors[] = 'A munkamenet lejárt. Kérjük, kattintson újra a tovább gombra' . $hint . '.';
		}
		if ( '' !== trim( wcel_scalar_post( 'ap_hp_ref' ) ) ) {
			$errors[] = 'Kérjük, ellenőrizze az űrlapot, és próbálja újra (automatikus mezőkitöltés észlelve).';
		}
		$name_len = mb_strlen( $data['name'], 'UTF-8' );
		if ( $name_len < 1 || $name_len > 120 ) {
			$errors[] = 'Kérjük, adja meg a nevét (1–120 karakter).';
		}
		if ( '' === $raw_email || ! is_email( $raw_email ) || sanitize_email( $raw_email ) !== $raw_email ) {
			$errors[] = 'Kérjük, adjon meg egy érvényes, elírásmentes e-mail címet a kötelező visszaigazoláshoz.';
		}
		$order_len = mb_strlen( $data['order_id'], 'UTF-8' );
		if ( $order_len < 1 || $order_len > 80 ) {
			$errors[] = 'Kérjük, adja meg a rendelésszámot vagy a szerződés azonosítására alkalmas adatot (1–80 karakter).';
		}
		if ( mb_strlen( $data['items'], 'UTF-8' ) > 1000 ) {
			$errors[] = 'Az érintett termékek felsorolása legfeljebb 1000 karakter lehet.';
		}

		$token = wcel_random_token();
		set_transient(
			WCEL_TRANSIENT . 'draft_' . $token,
			array(
				'sid'    => $sid,
				'data'   => $data,
				'errors' => $errors,
			),
			30 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( add_query_arg( array( 'step' => empty( $errors ) ? 'confirm' : 'form', 'token' => $token ), $page_url ), 303 );
		exit;
	}

	// Visszalépés szerkesztésre.
	if ( 'edit' === $action ) {
		$token = wcel_hex( wcel_scalar_post( 'ap_token' ) );
		if ( wp_verify_nonce( wcel_scalar_post( 'ap_elallas_nonce_edit' ), 'ap_elallas_edit' ) && '' !== $token ) {
			wp_safe_redirect( add_query_arg( array( 'step' => 'form', 'token' => $token ), $page_url ), 303 );
			exit;
		}
		wp_safe_redirect( $page_url, 303 );
		exit;
	}

	// 2. lépés: „Elállás megerősítése” → atomi zár → audit-rekord → e-mailek → 303 nyugta.
	if ( 'confirm' === $action ) {
		$token  = wcel_hex( wcel_scalar_post( 'ap_token' ) );
		$draft  = '' !== $token ? get_transient( WCEL_TRANSIENT . 'draft_' . $token ) : false;
		$sid_ok = is_array( $draft ) && isset( $draft['sid'] ) && hash_equals( (string) $draft['sid'], $sid );

		if ( ! wp_verify_nonce( wcel_scalar_post( 'ap_elallas_nonce_confirm' ), 'ap_elallas_confirm' ) || ! $sid_ok ) {
			$err_token = wcel_random_token();
			// Adatvédelem: kizárólag saját munkamenet esetén őrizzük meg a piszkozatot.
			$safe_data = ( $sid_ok && isset( $draft['data'] ) && is_array( $draft['data'] ) )
				? $draft['data']
				: array( 'name' => '', 'email' => '', 'order_id' => '', 'order_date' => '', 'items' => '' );
			set_transient(
				WCEL_TRANSIENT . 'draft_' . $err_token,
				array(
					'sid'    => $sid,
					'data'   => $safe_data,
					'errors' => array( 'A megerősítő munkamenet lejárt vagy a böngésző nem fogadta el a munkamenet-sütit. Kérjük, próbálja újra' . $hint . '.' ),
				),
				30 * MINUTE_IN_SECONDS
			);
			wp_safe_redirect( add_query_arg( array( 'step' => 'form', 'token' => $err_token ), $page_url ), 303 );
			exit;
		}

		// Ha ez a piszkozat már véglegesítve lett, a meglévő nyugtát adjuk vissza.
		if ( ! empty( $draft['finalized_receipt'] ) ) {
			wp_safe_redirect( add_query_arg( array( 'step' => 'done', 'receipt' => $draft['finalized_receipt'] ), $page_url ), 303 );
			exit;
		}

		// Adatbázis-szintű atomi zár (add_option = INSERT) dupla kattintás / párhuzamos kérés ellen.
		$lock_opt = WCEL_TRANSIENT . 'lock_' . $token;
		if ( ! add_option( $lock_opt, time(), '', 'no' ) ) {
			$lock_time = (int) get_option( $lock_opt, 0 );
			if ( $lock_time > 0 && ( time() - $lock_time ) < 120 ) {
				wp_safe_redirect( add_query_arg( array( 'step' => 'confirm', 'token' => $token, 'busy' => '1' ), $page_url ), 303 );
				exit;
			}
			update_option( $lock_opt, time(), false );
		}

		$data        = $draft['data'];
		$timestamp   = wp_date( 'Y. m. d. H:i:s (T)' );
		$declaration = wcel_build_declaration_text( $data, $s );

		// Pontos WooCommerce ellenőrzés (CSAK belső felhasználásra, kifelé nem árul el semmit).
		$order    = wcel_find_wc_order( (string) $data['order_id'] );
		$verified = false;
		$wc_note  = function_exists( 'wc_get_order' ) ? 'Nem található pontos egyezés – kézi ellenőrzés szükséges' : 'WooCommerce nem aktív – kézi ellenőrzés szükséges';
		$wc_oid   = 0;
		if ( $order instanceof WC_Order ) {
			$wc_oid   = (int) $order->get_id();
			$billing  = strtolower( trim( (string) $order->get_billing_email() ) );
			$verified = ( '' !== $billing && strtolower( trim( (string) $data['email'] ) ) === $billing );
			$wc_note  = sprintf(
				'Megtalálva: #%s | E-mail egyezés: %s | Státusz: %s | Dátum: %s | Összeg: %s %s',
				$order->get_order_number(),
				$verified ? 'IGEN' : 'NEM (más e-mail!)',
				wc_get_order_status_name( $order->get_status() ),
				$order->get_date_created() ? $order->get_date_created()->date_i18n( 'Y. m. d.' ) : '-',
				$order->get_total(),
				$order->get_currency()
			);
		}

		// Lépcsőzetes, független e-mail kvóták:
		// - ellenőrzött (rendelés + számlázási e-mail egyezés): 5 teljes visszaigazolás / óra / cím;
		// - nem ellenőrzött: 1 minimális nyugta / 30 perc / cím, 3 / 30 perc / IP, 30 / óra globálisan
		//   (a számláló csak tényleges küldéskor nő; felette kézi visszaigazolás).
		if ( $verified ) {
			$v_key = WCEL_TRANSIENT . 'ver_' . md5( strtolower( (string) $data['email'] ) );
			$v_cnt = (int) get_transient( $v_key );
			if ( $v_cnt < 5 ) {
				$cust_mode = 'full';
				set_transient( $v_key, $v_cnt + 1, HOUR_IN_SECONDS );
			} else {
				$cust_mode = 'manual_deferred';
			}
		} else {
			$client_ip = wcel_client_ip();
			$ip_key    = '' !== $client_ip ? WCEL_TRANSIENT . 'uip_' . md5( $client_ip ) : '';
			$mail_key  = WCEL_TRANSIENT . 'uem_' . md5( strtolower( (string) $data['email'] ) );
			$glob_key  = WCEL_TRANSIENT . 'uglob_hour';
			$ip_cnt    = '' !== $ip_key ? (int) get_transient( $ip_key ) : 0;
			$mail_cnt  = (int) get_transient( $mail_key );
			$glob_cnt  = (int) get_transient( $glob_key );

			if ( $mail_cnt < 1 && $ip_cnt < 3 && $glob_cnt < 30 ) {
				$cust_mode = 'minimal';
				set_transient( $mail_key, $mail_cnt + 1, 30 * MINUTE_IN_SECONDS );
				if ( '' !== $ip_key ) {
					set_transient( $ip_key, $ip_cnt + 1, 30 * MINUTE_IN_SECONDS );
				}
				set_transient( $glob_key, $glob_cnt + 1, HOUR_IN_SECONDS );
			} else {
				$cust_mode = 'manual_deferred';
			}
		}

		// ELŐSZÖR tartós mentés a privát audit-bejegyzésbe (post_author = 0), csak utána e-mail.
		$post_id = ! empty( $draft['pending_post_id'] ) ? (int) $draft['pending_post_id'] : 0;
		if ( $post_id <= 0 || get_post_type( $post_id ) !== WCEL_CPT ) {
			$post_id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => WCEL_CPT,
						'post_status'  => 'private',
						'post_author'  => 0,
						'post_title'   => 'EL-' . wp_date( 'Ymd' ) . '-PENDING',
						'post_content' => $declaration,
					)
				),
				true
			);
		}

		if ( is_wp_error( $post_id ) || ! $post_id ) {
			delete_option( $lock_opt );
			$draft['errors'] = array( 'Technikai hiba történt a nyilatkozat mentésekor. Kérjük, próbálja újra pár másodperc múlva' . $hint . '.' );
			set_transient( WCEL_TRANSIENT . 'draft_' . $token, $draft, 30 * MINUTE_IN_SECONDS );
			wp_safe_redirect( add_query_arg( array( 'step' => 'form', 'token' => $token ), $page_url ), 303 );
			exit;
		}
		$post_id = (int) $post_id;

		$draft['pending_post_id'] = $post_id;
		set_transient( WCEL_TRANSIENT . 'draft_' . $token, $draft, 30 * MINUTE_IN_SECONDS );

		$ref_id = sprintf( 'EL-%s-%d', wp_date( 'Ymd' ), $post_id );
		wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_title' => $ref_id ) ) );

		$meta = array(
			'ref_id'         => $ref_id,
			'timestamp'      => $timestamp,
			'name'           => $data['name'],
			'email'          => $data['email'],
			'order_id'       => $data['order_id'],
			'order_date'     => $data['order_date'],
			'items'          => $data['items'],
			'declaration'    => $declaration,
			'wc_order_id'    => $wc_oid,
			'wc_verified'    => $verified ? 'yes' : 'no',
			'wc_note'        => $wc_note,
			'cust_mail_mode' => $cust_mode,
			'admin_mail_ok'  => 'no',
			'cust_mail_ok'   => 'no',
		);
		foreach ( $meta as $mk => $mv ) {
			wcel_set_meta( $post_id, $mk, $mv );
		}

		// Belső rendelés-megjegyzés CSAK ellenőrzött egyezésnél (spam ne szennyezzen valós rendeléseket).
		if ( $verified && ( $order instanceof WC_Order ) ) {
			$order->add_order_note(
				sprintf( 'Online elállási nyilatkozat érkezett (%s, időpont: %s, e-mail egyezés ellenőrizve). Részletek: WP Admin → Elállások #%d.', $ref_id, $timestamp, $post_id ),
				false
			);
		}

		wcel_send_emails( $post_id, false );

		$receipt_token = wcel_random_token();
		set_transient(
			WCEL_TRANSIENT . 'rcpt_' . $receipt_token,
			array(
				'sid'         => $sid,
				'ref_id'      => $ref_id,
				'timestamp'   => $timestamp,
				'order_id'    => $data['order_id'],
				'email'       => $data['email'],
				'declaration' => $declaration,
			),
			HOUR_IN_SECONDS
		);

		$draft['finalized_receipt'] = $receipt_token;
		set_transient( WCEL_TRANSIENT . 'draft_' . $token, $draft, 30 * MINUTE_IN_SECONDS );
		delete_option( $lock_opt );

		wp_safe_redirect( add_query_arg( array( 'step' => 'done', 'receipt' => $receipt_token ), $page_url ), 303 );
		exit;
	}
}

/* ---------------------------------------------------------------------------
 * 5. Csak megjelenítő shortcode: [elallas_urlap] (és a korábbi [ap_elallas_urlap])
 * ------------------------------------------------------------------------- */

add_shortcode( 'elallas_urlap', 'wcel_render_form' );
add_shortcode( 'ap_elallas_urlap', 'wcel_render_form' );

function wcel_render_form(): string {
	$s      = wcel_settings();
	$sid    = wcel_read_sid();
	$step   = isset( $_GET['step'] ) && is_string( $_GET['step'] ) ? sanitize_key( $_GET['step'] ) : 'form'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$step   = in_array( $step, array( 'form', 'confirm', 'done' ), true ) ? $step : 'form';
	$token  = isset( $_GET['token'] ) ? wcel_hex( $_GET['token'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$rcpt_t = isset( $_GET['receipt'] ) ? wcel_hex( $_GET['receipt'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$busy   = isset( $_GET['busy'] ) && '1' === $_GET['busy']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

	$errors  = array();
	$data    = array( 'name' => '', 'email' => '', 'order_id' => '', 'order_date' => '', 'items' => '' );
	$receipt = null;

	if ( 'done' === $step ) {
		$saved = '' !== $rcpt_t ? get_transient( WCEL_TRANSIENT . 'rcpt_' . $rcpt_t ) : false;
		if ( is_array( $saved ) && '' !== $sid && isset( $saved['sid'] ) && hash_equals( (string) $saved['sid'], $sid ) ) {
			$receipt = $saved;
		} else {
			$step     = 'form';
			$errors[] = 'A visszaigazolás megtekintéséhez tartozó munkamenet lejárt. A beküldött nyilatkozatot e-mailben is megküldjük.';
		}
	} elseif ( '' !== $token ) {
		$draft = get_transient( WCEL_TRANSIENT . 'draft_' . $token );
		if ( is_array( $draft ) && '' !== $sid && isset( $draft['sid'] ) && hash_equals( (string) $draft['sid'], $sid ) ) {
			if ( ! empty( $draft['finalized_receipt'] ) ) {
				$saved = get_transient( WCEL_TRANSIENT . 'rcpt_' . $draft['finalized_receipt'] );
				if ( is_array( $saved ) && isset( $saved['sid'] ) && hash_equals( (string) $saved['sid'], $sid ) ) {
					$step    = 'done';
					$receipt = $saved;
				}
			}
			if ( 'done' !== $step ) {
				$data   = isset( $draft['data'] ) && is_array( $draft['data'] ) ? array_merge( $data, $draft['data'] ) : $data;
				$errors = isset( $draft['errors'] ) && is_array( $draft['errors'] ) ? $draft['errors'] : array();
				if ( $busy ) {
					$errors[] = 'A nyilatkozat feldolgozása folyamatban van. Kérjük, várjon pár másodpercet, majd kattintson újra, ha nem jelenik meg a visszaigazolás.';
				}
				if ( 'confirm' === $step && ! empty( $errors ) && ! $busy ) {
					$step = 'form';
				}
			}
		} else {
			$step = 'form';
		}
	} else {
		$step = 'form';
	}

	$action_url   = esc_url( (string) get_permalink() );
	$shop_email   = trim( (string) $s['email'] );
	$legal_name   = wcel_legal_name( $s );
	$recipient    = implode( ' · ', array_filter( array( wcel_business_label( $s ), trim( (string) $s['company_address'] ), $shop_email ), 'strlen' ) );
	$privacy_url  = trim( (string) $s['privacy_url'] );
	$return_lines = wcel_return_info_lines( $s );

	ob_start();
	?>
	<style>
	  .ap-wd-wrap { max-width: 740px; margin: 8px 0 24px; color: #222; }
	  .ap-wd-card { background: #faf9f7; border: 1px solid #e6e4df; padding: 26px 28px; }
	  .ap-wd-steps { display: flex; gap: 10px; margin-bottom: 20px; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: #888; flex-wrap: wrap; }
	  .ap-wd-steps span.active { color: #111; border-bottom: 2px solid #111; padding-bottom: 4px; }
	  .ap-wd-err { background: #fff4f4; border: 1px solid #e3b2b2; border-left: 3px solid #b42318; color: #7a1c1c; padding: 12px 16px; margin-bottom: 16px; font-size: 13.5px; }
	  .ap-wd-err ul { margin: 0; padding-left: 18px; }
	  .ap-wd-field { margin-bottom: 15px; }
	  .ap-wd-field label { display: block; font-size: 13.5px; font-weight: 600; color: #111; margin-bottom: 5px; }
	  .ap-wd-field input, .ap-wd-field textarea { width: 100%; background: #fff; border: 1px solid #d8d5ce; padding: 10px 12px; font-size: 14px; color: #111; box-sizing: border-box; margin: 0; }
	  .ap-wd-field input:focus, .ap-wd-field textarea:focus { border-color: #111; outline: none; }
	  .ap-wd-hint { font-size: 12px; color: #555; margin-top: 5px; line-height: 1.5; }
	  .ap-wd-hp { position: absolute; left: -9999px; width: 1px; height: 1px; overflow: hidden; }
	  .ap-wd-btn { display: inline-block; background: #111; color: #fff; border: 1px solid #111; padding: 12px 22px; font-size: 13px; font-weight: 600; text-transform: uppercase; letter-spacing: .06em; cursor: pointer; margin: 8px 10px 0 0; }
	  .ap-wd-btn:hover { background: #2c2c2c; }
	  .ap-wd-btn-sec { display: inline-block; background: #fff; color: #111; border: 1px solid #111; padding: 12px 18px; font-size: 13px; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; cursor: pointer; margin: 8px 0 0; }
	  .ap-wd-summary { width: 100%; border-collapse: collapse; margin: 12px 0 18px; background: #fff; border: 1px solid #e6e4df; font-size: 13.5px; }
	  .ap-wd-summary th, .ap-wd-summary td { padding: 10px 14px; border-bottom: 1px solid #efeeeb; text-align: left; vertical-align: top; }
	  .ap-wd-summary th { width: 38%; background: #f4f2ee; color: #111; font-weight: 600; }
	  .ap-wd-ok { background: #f4faf5; border: 1px solid #b9dec0; border-left: 3px solid #1e6f3d; padding: 20px 22px; }
	  .ap-wd-decl { background: #fff; border: 1px solid #e6e4df; padding: 12px 14px; font-size: 13px; white-space: pre-wrap; margin: 12px 0; color: #222; }
	  .ap-wd-gdpr { font-size: 12px; color: #555; margin-top: 12px; line-height: 1.5; }
	  @media (max-width: 640px) { .ap-wd-card { padding: 18px 16px; } .ap-wd-summary th { width: 42%; } }
	</style>

	<div class="ap-wd-wrap">
	  <div class="ap-wd-steps">
		<span class="<?php echo 'form' === $step ? 'active' : ''; ?>">1. Elállási adatok</span>
		<span>→</span>
		<span class="<?php echo 'confirm' === $step ? 'active' : ''; ?>">2. Elállás megerősítése</span>
		<span>→</span>
		<span class="<?php echo 'done' === $step ? 'active' : ''; ?>">3. Visszaigazolás</span>
	  </div>

	  <?php if ( ! empty( $errors ) ) : ?>
		<div class="ap-wd-err" role="alert">
		  <ul>
			<?php foreach ( $errors as $err ) : ?>
			  <li><?php echo esc_html( $err ); ?></li>
			<?php endforeach; ?>
		  </ul>
		</div>
	  <?php endif; ?>

	  <?php if ( 'form' === $step ) : ?>
		<form method="post" action="<?php echo $action_url; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>" class="ap-wd-card" novalidate>
		  <?php wp_nonce_field( 'ap_elallas_review', 'ap_elallas_nonce_review', false ); ?>
		  <input type="hidden" name="ap_elallas_action" value="review" />
		  <div class="ap-wd-hp" aria-hidden="true">
			<label for="ap_hp_ref">Hagyja üresen</label>
			<input type="text" id="ap_hp_ref" name="ap_hp_ref" value="" tabindex="-1" autocomplete="new-password" />
		  </div>

		  <div class="ap-wd-field">
			<label for="ap_name">Fogyasztó neve *</label>
			<input type="text" id="ap_name" name="ap_name" required maxlength="120" value="<?php echo esc_attr( $data['name'] ); ?>" placeholder="pl. Kovács Anna" />
		  </div>

		  <div class="ap-wd-field">
			<label for="ap_email">E-mail cím (visszaigazoláshoz) *</label>
			<input type="email" id="ap_email" name="ap_email" required maxlength="140" value="<?php echo esc_attr( $data['email'] ); ?>" placeholder="A rendeléskor megadott e-mail cím" />
		  </div>

		  <div class="ap-wd-field">
			<label for="ap_order_id">Rendelésszám vagy a szerződés azonosítására alkalmas adat *</label>
			<input type="text" id="ap_order_id" name="ap_order_id" required maxlength="80" value="<?php echo esc_attr( $data['order_id'] ); ?>" placeholder="pl. #89123" />
		  </div>

		  <div class="ap-wd-field">
			<label for="ap_order_date">Rendelés vagy átvétel dátuma (opcionális)</label>
			<input type="date" id="ap_order_date" name="ap_order_date" value="<?php echo esc_attr( $data['order_date'] ); ?>" />
		  </div>

		  <div class="ap-wd-field">
			<label for="ap_items">Érintett termék(ek) megnevezése – részleges elállás esetén (opcionális)</label>
			<textarea id="ap_items" name="ap_items" rows="3" maxlength="1000" placeholder="Hagyja üresen, ha a teljes rendeléstől eláll, vagy sorolja fel a visszaküldeni kívánt termékeket."><?php echo esc_textarea( $data['items'] ); ?></textarea>
			<div class="ap-wd-hint">Az adatok megadása után egy összegző képernyőn tudja véglegesíteni az elállási nyilatkozatot az <strong>„Elállás megerősítése”</strong> gombbal.</div>
		  </div>

		  <button type="submit" class="ap-wd-btn">Elállás a szerződéstől – tovább</button>

		  <p class="ap-wd-gdpr">
			<strong>Adatkezelés és alternatív csatorna:</strong> A megadott adatokat a(z) <?php echo esc_html( $legal_name ); ?> kizárólag az elállási nyilatkozat feldolgozásához és jogszabályi megőrzéséhez kezeli (GDPR 6. cikk (1) c) és f)), az űrlap működéséhez egy technikailag elengedhetetlen munkamenet-süti szükséges.
			<?php if ( '' !== $privacy_url ) : ?>
			  Részletek: <a href="<?php echo esc_url( $privacy_url ); ?>">Adatkezelési tájékoztató</a>.
			<?php endif; ?>
			<?php if ( '' !== $shop_email ) : ?>
			  Elállási nyilatkozatát e-mailben is elküldheti a(z) <a href="mailto:<?php echo esc_attr( $shop_email ); ?>"><?php echo esc_html( $shop_email ); ?></a> címre.
			<?php endif; ?>
		  </p>
		</form>

	  <?php elseif ( 'confirm' === $step ) : ?>
		<div class="ap-wd-card">
		  <h2 style="font-size:19px;margin:0 0 8px;color:#111;">Elállási nyilatkozat ellenőrzése és megerősítése</h2>
		  <p style="font-size:14px;color:#444;margin:0 0 12px;">Kérjük, ellenőrizze az alábbi adatokat. Az <strong>„Elállás megerősítése”</strong> gombra kattintva véglegesíti és beküldi elállási nyilatkozatát:</p>

		  <table class="ap-wd-summary">
			<tbody>
			  <tr><th>Fogyasztó neve</th><td><?php echo esc_html( $data['name'] ); ?></td></tr>
			  <tr><th>E-mail cím</th><td><?php echo esc_html( $data['email'] ); ?></td></tr>
			  <tr><th>Rendelés / szerződés azonosítója</th><td><?php echo esc_html( $data['order_id'] ); ?></td></tr>
			  <tr><th>Rendelés / átvétel dátuma</th><td><?php echo esc_html( '' !== $data['order_date'] ? $data['order_date'] : 'Nem megadva' ); ?></td></tr>
			  <tr><th>Érintett termék(ek)</th><td><?php echo esc_html( '' !== $data['items'] ? $data['items'] : 'A teljes megrendelés' ); ?></td></tr>
			  <tr><th>Címzett vállalkozás</th><td><?php echo esc_html( $recipient ); ?></td></tr>
			</tbody>
		  </table>

		  <div class="ap-wd-decl"><?php echo esc_html( wcel_build_declaration_text( $data, $s ) ); ?></div>

		  <form method="post" action="<?php echo $action_url; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>" style="display:inline;">
			<?php wp_nonce_field( 'ap_elallas_confirm', 'ap_elallas_nonce_confirm', false ); ?>
			<input type="hidden" name="ap_elallas_action" value="confirm" />
			<input type="hidden" name="ap_token" value="<?php echo esc_attr( $token ); ?>" />
			<button type="submit" class="ap-wd-btn">Elállás megerősítése</button>
		  </form>

		  <form method="post" action="<?php echo $action_url; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>" style="display:inline;">
			<?php wp_nonce_field( 'ap_elallas_edit', 'ap_elallas_nonce_edit', false ); ?>
			<input type="hidden" name="ap_elallas_action" value="edit" />
			<input type="hidden" name="ap_token" value="<?php echo esc_attr( $token ); ?>" />
			<button type="submit" class="ap-wd-btn-sec">Adatok módosítása</button>
		  </form>
		</div>

	  <?php elseif ( 'done' === $step && is_array( $receipt ) ) : ?>
		<div class="ap-wd-ok">
		  <h2 style="font-size:19px;margin:0 0 8px;color:#111;">Elállási nyilatkozata rögzítésre került</h2>
		  <p style="font-size:14px;color:#222;margin:0 0 12px;">
			<strong>Hivatkozási szám:</strong> <?php echo esc_html( $receipt['ref_id'] ); ?><br />
			<strong>Beérkezés pontos időpontja:</strong> <?php echo esc_html( $receipt['timestamp'] ); ?><br />
			<strong>Rendelés / szerződés azonosítója:</strong> <?php echo esc_html( $receipt['order_id'] ); ?>
		  </p>

		  <div class="ap-wd-decl"><?php echo esc_html( $receipt['declaration'] ); ?></div>

		  <p style="font-size:14px;color:#222;margin:0 0 12px;">
			Elállási nyilatkozatát rendszerünk tartósan rögzítette, és a visszaigazolást indokolatlan késedelem nélkül megküldjük e-mailben a(z) <strong><?php echo esc_html( $receipt['email'] ); ?></strong> címre. Kérjük, őrizze meg a fenti hivatkozási számot<?php echo '' !== $shop_email ? ' (szükség esetén keressen minket a(z) <strong>' . esc_html( $shop_email ) . '</strong> címen)' : ''; ?>.
		  </p>

		  <p style="font-size:13.5px;color:#444;margin:0;line-height:1.55;">
			A terméket a nyilatkozat közlésétől számított <strong>14 napon belül</strong> szükséges visszaküldeni.
			<?php foreach ( $return_lines as $line ) : ?>
			  <br /><?php echo esc_html( $line ); ?>
			<?php endforeach; ?>
		  </p>
		</div>
	  <?php endif; ?>
	</div>
	<?php
	return (string) ob_get_clean();
}

/* ---------------------------------------------------------------------------
 * 6. Beállítások oldal (WP Admin → Elállások → Beállítások)
 * ------------------------------------------------------------------------- */

add_action(
	'admin_menu',
	static function () {
		add_submenu_page(
			'edit.php?post_type=' . WCEL_CPT,
			'Online elállás – beállítások',
			'Beállítások',
			'manage_woocommerce',
			'wcel-settings',
			'wcel_render_settings_page'
		);
	}
);

add_action( 'admin_post_wcel_save_settings', 'wcel_handle_save_settings' );

function wcel_handle_save_settings(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'Unauthorized.', 'online-elallas-woocommerce' ) );
	}
	check_admin_referer( 'wcel_save_settings' );

	$text = static function ( string $key, int $max = 200 ): string {
		$val = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) : '';
		return mb_substr( $val, 0, $max, 'UTF-8' );
	};
	$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( (string) $_POST['email'] ) ) : '';

	update_option(
		WCEL_SETTINGS_OPT,
		array(
			'brand_name'         => $text( 'brand_name', 120 ),
			'company_name'       => $text( 'company_name', 120 ),
			'company_address'    => $text( 'company_address', 200 ),
			'return_address'     => $text( 'return_address', 200 ),
			'phone'              => $text( 'phone', 40 ),
			'email'              => is_email( $email ) ? $email : '',
			'terms_url'          => isset( $_POST['terms_url'] ) ? esc_url_raw( wp_unslash( (string) $_POST['terms_url'] ) ) : '',
			'privacy_url'        => isset( $_POST['privacy_url'] ) ? esc_url_raw( wp_unslash( (string) $_POST['privacy_url'] ) ) : '',
			'page_slug'          => isset( $_POST['page_slug'] ) ? sanitize_title( wp_unslash( (string) $_POST['page_slug'] ) ) : 'elallas',
			'seller_pays_return' => ! empty( $_POST['seller_pays_return'] ),
		),
		false
	);

	wp_safe_redirect( admin_url( 'edit.php?post_type=' . WCEL_CPT . '&page=wcel-settings&saved=1' ) );
	exit;
}

function wcel_render_settings_page(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$s     = wcel_settings();
	$raw   = get_option( WCEL_SETTINGS_OPT, array() );
	$raw   = is_array( $raw ) ? $raw : array();
	$page  = '' !== (string) $s['page_slug'] ? get_page_by_path( (string) $s['page_slug'] ) : null;
	$has_sc = $page instanceof WP_Post && ( has_shortcode( (string) $page->post_content, 'elallas_urlap' ) || has_shortcode( (string) $page->post_content, 'ap_elallas_urlap' ) );

	$checks = array(
		array( $page instanceof WP_Post && 'publish' === $page->post_status, 'Közzétett elállási oldal: <code>/' . esc_html( (string) $s['page_slug'] ) . '/</code>' ),
		array( $has_sc, 'Az oldal tartalmazza a <code>[elallas_urlap]</code> shortcode-ot' ),
		array( '' !== trim( (string) $s['company_name'] ), 'Cégnév megadva' ),
		array( '' !== trim( (string) $s['company_address'] ), 'Székhely megadva' ),
		array( '' !== trim( (string) $s['email'] ), 'Értesítési e-mail cím megadva' ),
		array( '' !== trim( (string) $s['return_address'] ), 'Visszaküldési cím megadva' ),
		array( function_exists( 'wc_get_order' ), 'WooCommerce aktív (automatikus rendelés-egyeztetés)' ),
	);

	$fields = array(
		'brand_name'      => array( 'Márka / webáruház neve', 'Pl. „Minta Bútor”. Alapértelmezés: a webhely neve.' ),
		'company_name'    => array( 'Cégnév', 'Pl. „Minta Kft.” – a nyilatkozat címzettje és az adatkezelő.' ),
		'company_address' => array( 'Székhely', 'Pl. „1234 Budapest, Minta utca 1.”' ),
		'return_address'  => array( 'Visszaküldési cím', 'Ide kell visszaküldeni a terméket (megjelenik a visszaigazolásban).' ),
		'phone'           => array( 'Telefonszám', 'Személyes átadás egyeztetéséhez, és az e-mail aláírásban.' ),
		'email'           => array( 'Értesítési és válaszcím (e-mail)', 'Ide érkezik a belső értesítő; az ügyfél ide válaszolhat. Alapértelmezés: az admin e-mail cím.' ),
		'terms_url'       => array( 'ÁSZF URL', 'Megjelenik a teljes visszaigazoló e-mailben.' ),
		'privacy_url'     => array( 'Adatkezelési tájékoztató URL', 'Alapértelmezés: a WordPress adatvédelmi oldala.' ),
		'page_slug'       => array( 'Elállási oldal slugja', 'Az oldal, ahol a <code>[elallas_urlap]</code> shortcode szerepel (alapértelmezés: <code>elallas</code>). A cache-tiltás ezen az oldalon él.' ),
	);
	?>
	<div class="wrap">
		<h1>Online elállás – beállítások <small style="font-weight:400;color:#666;">v<?php echo esc_html( WCEL_VERSION ); ?></small></h1>
		<?php if ( ! empty( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
			<div class="notice notice-success is-dismissible"><p>Beállítások elmentve.</p></div>
		<?php endif; ?>

		<div class="card" style="max-width:880px;padding:12px 20px;">
			<h2 style="margin-top:6px;">Ellenőrzőlista</h2>
			<ul style="margin:0;">
				<?php foreach ( $checks as $c ) : ?>
					<li><?php echo $c[0] ? '<span style="color:#1e6f3d;">✔</span> ' : '<span style="color:#b42318;">✘</span> '; ?><?php echo wp_kses( $c[1], array( 'code' => array() ) ); ?></li>
				<?php endforeach; ?>
			</ul>
			<p class="description">A szövegek a 45/2014. (II. 26.) Korm. rendeleten alapulnak, de nem minősülnek jogi tanácsadásnak – élesítés előtt egyeztesd a saját ÁSZF-eddel / jogászoddal.</p>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'wcel_save_settings' ); ?>
			<input type="hidden" name="action" value="wcel_save_settings" />
			<table class="form-table" role="presentation">
				<?php foreach ( $fields as $key => $meta ) : ?>
					<tr>
						<th scope="row"><label for="wcel_<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $meta[0] ); ?></label></th>
						<td>
							<input type="<?php echo 'email' === $key ? 'email' : ( false !== strpos( $key, 'url' ) ? 'url' : 'text' ); ?>" class="regular-text" id="wcel_<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( (string) ( $raw[ $key ] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( (string) ( wcel_default_settings()[ $key ] ?? '' ) ); ?>" />
							<p class="description"><?php echo wp_kses( $meta[1], array( 'code' => array() ) ); ?></p>
						</td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<th scope="row">Visszaküldés költsége</th>
					<td><label><input type="checkbox" name="seller_pays_return" value="1" <?php checked( ! empty( $s['seller_pays_return'] ) ); ?> /> A visszaküldés közvetlen költségét a vállalkozás viseli</label>
						<p class="description">Kikapcsolva a jogszabály szerinti alapszöveg jelenik meg (a fogyasztót terheli, ha erről előzetesen tájékoztatást kapott).</p></td>
				</tr>
			</table>
			<?php submit_button( 'Beállítások mentése' ); ?>
		</form>
	</div>
	<?php
}

/**
 * WooCommerce HPOS-kompatibilitás deklarálása (csak normál pluginként; mu-pluginként nem szükséges).
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( defined( 'WPMU_PLUGIN_DIR' ) && 0 === strpos( wp_normalize_path( __FILE__ ), wp_normalize_path( WPMU_PLUGIN_DIR ) ) ) {
			return;
		}
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

endif;
