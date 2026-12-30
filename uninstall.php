<?php
/**
 * Runs when the plugin is deleted from the Plugins screen: removes its
 * settings and data, unless "Keep data when the plugin is deleted" is ticked
 * in its settings. On multisite every site is cleaned up.
 *
 * This removes the Shopify domain and access token stored by the plugin, and its debug logs.
 *
 * @package Gravity_Forms_Shopify_Integration
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove the plugin's data from the current site.
 */
function gf_shopify_uninstall_site() {
	global $wpdb;

	if ( 'yes' === get_option( 'gf_shopify_keep_data' ) ) {
		return;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'gf_shopify_' ) . '%' ) );

	delete_option( 'gf_shopify_keep_data' );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $gf_shopify_site_id ) {
		switch_to_blog( $gf_shopify_site_id );
		gf_shopify_uninstall_site();
		restore_current_blog();
	}
} else {
	gf_shopify_uninstall_site();
}
