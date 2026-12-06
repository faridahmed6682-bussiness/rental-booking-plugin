<?php
/**
 * Uninstall handler for Rental Booking for WooCommerce.
 *
 * Licensed under the GNU General Public License v2 or later.
 * See LICENSE for the full license text.
 *
 * Nothing is deleted unless the "Delete data on uninstall" setting is
 * enabled. With that setting on, the bookings table, the plugin's 7
 * options, its transients, and its own _rbfw_* meta are removed.
 * WooCommerce order data (orders, totals, line items) is never deleted:
 * only this plugin's own _rbfw_* keys on order ITEMS are removed, and
 * those live in woocommerce_order_itemmeta (not postmeta).
 *
 * @package Rental_Booking_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

// Exit if this file was not called by WordPress during uninstall.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$delete_data = ( 'yes' === get_option( 'rbfw_delete_data_on_uninstall', 'no' ) );

if ( ! $delete_data ) {
	// Setting off: keep everything (bookings table, options, meta) so a
	// later re-install finds the shop's data intact.
	return;
}

// Options created by this plugin (7).
$options = array(
	'rbfw_buffer_days',
	'rbfw_min_rental_days',
	'rbfw_max_rental_days',
	'rbfw_delete_data_on_uninstall',
	'rbfw_enable_admin_email',
	'rbfw_enable_customer_email',
	'rbfw_admin_email',
);

foreach ( $options as $option ) {
	delete_option( $option );
}

// Transients created by this plugin.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_rbfw_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_rbfw_' ) . '%'
	)
);

// Drop the bookings table.
$bookings_table = $wpdb->prefix . 'rbfw_bookings';
// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the trusted $wpdb prefix.
$wpdb->query( "DROP TABLE IF EXISTS {$bookings_table}" );

// Delete this plugin's own _rbfw_* meta on products (postmeta).
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
		$wpdb->esc_like( '_rbfw_' ) . '%'
	)
);

// Delete this plugin's own _rbfw_* meta on order line items. Order-item
// meta lives in woocommerce_order_itemmeta, not postmeta — and the table
// only exists when WooCommerce is (or was) installed, so check first.
// Order rows themselves are never touched.
$order_itemmeta_table = $wpdb->prefix . 'woocommerce_order_itemmeta';
$table_exists         = $wpdb->get_var(
	$wpdb->prepare( 'SHOW TABLES LIKE %s', $order_itemmeta_table )
);
if ( $table_exists === $order_itemmeta_table ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the trusted $wpdb prefix.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$order_itemmeta_table} WHERE meta_key LIKE %s",
			$wpdb->esc_like( '_rbfw_' ) . '%'
		)
	);
}
