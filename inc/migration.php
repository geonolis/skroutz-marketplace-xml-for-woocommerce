<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One-time migration from legacy wpslash_ prefixes to oe_ prefixes.
 */
function skroutz_smart_cart_migrate_wpslash_to_oe() {
	if ( 'yes' === get_option( 'oe_skroutz_smart_cart_migrated_v1', 'no' ) ) {
		return;
	}

	global $wpdb;

	// 1. Migrate wp_options (settings, security tokens, feed state).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$legacy_options = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'wc_settings_tab_wpslash_smart_cart_' ) . '%',
			$wpdb->esc_like( 'wpslash_skroutz_' ) . '%',
			$wpdb->esc_like( 'wpslash_smart_cart_' ) . '%'
		)
	);

	if ( is_array( $legacy_options ) ) {
		foreach ( $legacy_options as $old_name ) {
			$new_name = str_replace( 'wpslash_', 'oe_', $old_name );
			if ( $new_name !== $old_name && false === get_option( $new_name, false ) ) {
				update_option( $new_name, get_option( $old_name ) );
			}
		}
	}

	// 2. Migrate HPOS order meta table if present.
	$hpos_table = $wpdb->prefix . 'wc_orders_meta';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hpos_table ) ) === $hpos_table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$hpos_table} SET meta_key = REPLACE(meta_key, 'wpslash_', 'oe_') WHERE meta_key LIKE %s",
				$wpdb->esc_like( 'wpslash_skroutz_' ) . '%'
			)
		);
	}

	// 3. Migrate CPT postmeta (legacy orders and product custom image meta).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"UPDATE {$wpdb->postmeta} SET meta_key = REPLACE(meta_key, 'wpslash_', 'oe_') WHERE meta_key LIKE %s",
			$wpdb->esc_like( 'wpslash_skroutz_' ) . '%'
		)
	);

	// 4. Copy legacy XML feed file if the new one does not exist yet.
	$upload_dir  = wp_upload_dir();
	$legacy_feed = trailingslashit( $upload_dir['basedir'] ) . 'wpslash_skroutz_xml_feed.xml';
	$new_feed    = trailingslashit( $upload_dir['basedir'] ) . 'oe_skroutz_xml_feed.xml';
	if ( file_exists( $legacy_feed ) && ! file_exists( $new_feed ) ) {
		@copy( $legacy_feed, $new_feed );
	}

	// 5. Clear legacy cron hooks.
	wp_clear_scheduled_hook( 'wpslash_smart_cart_feed_scheduled_task' );
	wp_clear_scheduled_hook( 'wpslash_smart_cart_feed_scheduled_task_second' );

	update_option( 'oe_skroutz_smart_cart_migrated_v1', 'yes' );
}
add_action( 'plugins_loaded', 'skroutz_smart_cart_migrate_wpslash_to_oe', 5 );
