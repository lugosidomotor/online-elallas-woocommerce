<?php
/**
 * Uninstall cleanup for Online elállás WooCommerce-hez.
 *
 * Only the plugin settings, stale locks and scheduled retries are removed.
 * The recorded withdrawal declarations (post type `ap_elallas`) are DELIBERATELY KEPT: they are legal
 * audit records that the business may be obliged to retain. Delete them manually (WP Admin → Elállások)
 * once the retention period you follow has expired.
 *
 * @package OnlineElallasWooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'wcel_settings' );

global $wpdb;
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'ap_el_lock_' ) . '%' ) );

wp_unschedule_hook( 'wcel_retry_mail' );
wp_unschedule_hook( 'ap_elallas_retry_mail' );
