<?php
/**
 * Limpieza al borrar el plugin (no al solo desactivarlo).
 *
 * - Opciones y webhooks que creó YoLogistico
 * - Transients de geocodificación, avisos y deduplicación de eventos
 * - Ubicaciones guardadas del comprador (user meta del plugin)
 *
 * No toca metas de pedidos (_yologistico_*): son historial del comercio.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $wpdb;

$option_keys = array(
	'yologistico_secret',
	'yologistico_store_id',
	'yologistico_tracking_hosts',
	'yologistico_show_in_emails',
	'yologistico_map_enabled',
	'yologistico_map_required',
	'yologistico_map_default_lat',
	'yologistico_map_default_lng',
	'yologistico_map_max_locations',
	'yologistico_auto_dispatch_statuses',
	'yologistico_webhook_url',
	'yologistico_webhook_ids',
);

$webhook_ids = get_option( 'yologistico_webhook_ids', array() );
if ( is_array( $webhook_ids ) && function_exists( 'wc_get_webhook' ) ) {
	foreach ( $webhook_ids as $id ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			continue;
		}
		$webhook = wc_get_webhook( $id );
		if ( $webhook && is_object( $webhook ) && method_exists( $webhook, 'delete' ) ) {
			$webhook->delete( true );
		}
	}
} elseif ( is_array( $webhook_ids ) && class_exists( 'WC_Webhook' ) ) {
	foreach ( $webhook_ids as $id ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			continue;
		}
		try {
			$webhook = new WC_Webhook( $id );
			if ( method_exists( $webhook, 'delete' ) ) {
				$webhook->delete( true );
			}
		} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Webhook ya inexistente.
		}
	}
}

foreach ( $option_keys as $key ) {
	delete_option( $key );
}

// Transients: yl_evt_*, yl_geo_*, yl_nominatim_lock, yologistico_admin_notice_*
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	"DELETE FROM {$wpdb->options}
	 WHERE option_name LIKE '_transient_yl\\_%'
	    OR option_name LIKE '_transient_timeout_yl\\_%'
	    OR option_name LIKE '_transient_yologistico\\_%'
	    OR option_name LIKE '_transient_timeout_yologistico\\_%'"
);

if ( is_multisite() ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	$site_ids = $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" );
	if ( is_array( $site_ids ) ) {
		foreach ( $site_ids as $blog_id ) {
			switch_to_blog( (int) $blog_id );
			foreach ( $option_keys as $key ) {
				delete_option( $key );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				"DELETE FROM {$wpdb->options}
				 WHERE option_name LIKE '_transient_yl\\_%'
				    OR option_name LIKE '_transient_timeout_yl\\_%'
				    OR option_name LIKE '_transient_yologistico\\_%'
				    OR option_name LIKE '_transient_timeout_yologistico\\_%'"
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $wpdb->usermeta, array( 'meta_key' => '_yologistico_delivery_locations' ) );
			restore_current_blog();
		}
	}
} else {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->delete( $wpdb->usermeta, array( 'meta_key' => '_yologistico_delivery_locations' ) );
}
