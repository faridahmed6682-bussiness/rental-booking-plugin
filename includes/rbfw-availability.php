<?php
/**
 * Rental Booking for WooCommerce.
 *
 * Licensed under the GNU General Public License v2 or later.
 * See LICENSE for the full license text.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Slice B — Availability logic for Rental Booking for WooCommerce.
 *
 * rbfw_dates_overlap() is pure PHP (no WordPress calls). The DB functions
 * use $wpdb->prepare() for every query with variables. This file depends on
 * rbfw_parse_ymd() from includes/rbfw-pricing.php for strict date parsing;
 * the plugin loader includes the pricing file first.
 *
 * Bookings with status 'confirmed', 'paid' or 'processing' block a product.
 * 'cancelled' and 'refunded' bookings do NOT block.
 *
 * @package Rental_Booking_For_WooCommerce
 */

/**
 * Booking statuses that block availability.
 *
 * @return string[] Statuses counted as blocking.
 */
function rbfw_blocking_statuses() {
	return array( 'confirmed', 'paid', 'processing' );
}

/**
 * Check whether two end-exclusive date ranges overlap.
 *
 * Ranges are [start, end): the end date itself is free. Two ranges overlap
 * when start1 < end2 AND end1 > start2, so adjacent ranges (one ends on the
 * day the other starts) do NOT overlap.
 *
 * @param string $start1 Range 1 start, 'Y-m-d'.
 * @param string $end1   Range 1 end, 'Y-m-d'.
 * @param string $start2 Range 2 start, 'Y-m-d'.
 * @param string $end2   Range 2 end, 'Y-m-d'.
 * @return bool True when the ranges overlap.
 */
function rbfw_dates_overlap( $start1, $end1, $start2, $end2 ) {
	return ( $start1 < $end2 && $end1 > $start2 );
}

/**
 * Check whether a product is available for a date range.
 *
 * Queries the bookings table for blocking bookings of this product and
 * returns false when any of them overlaps the requested range. Each
 * existing booking is expanded by $buffer_days on both sides before the
 * overlap check, so a buffer of 1 means a booking ending 2026-01-05 blocks
 * a new rental starting 2026-01-06.
 *
 * @param int    $product_id        WooCommerce product ID.
 * @param string $start_date        Requested pickup date, 'Y-m-d'.
 * @param string $end_date          Requested return date, 'Y-m-d'.
 * @param int    $buffer_days       Extra blocked days around each existing booking.
 * @param int    $exclude_booking_id Booking ID to ignore (its own row must
 *                                  never block itself, e.g. when an admin
 *                                  re-checks availability before approving
 *                                  that booking). 0 = exclude nothing.
 * @return bool True when the product is free for the whole range.
 */
function rbfw_is_available( $product_id, $start_date, $end_date, $buffer_days = 0, $exclude_booking_id = 0 ) {
	global $wpdb;

	$product_id = (int) $product_id;
	if ( $product_id <= 0 ) {
		return false;
	}

	// Strict date check: an invalid or empty range is never available.
	if ( false === rbfw_parse_ymd( $start_date ) || false === rbfw_parse_ymd( $end_date ) ) {
		return false;
	}
	if ( $start_date >= $end_date ) {
		return false;
	}

	$buffer_days        = max( 0, (int) $buffer_days );
	$exclude_booking_id = (int) $exclude_booking_id;
	$table              = $wpdb->prefix . 'rbfw_bookings';

	$sql = "SELECT start_date, end_date FROM {$table} WHERE product_id = %d AND status IN ('confirmed', 'paid', 'processing')";
	$params = array( $product_id );
	if ( $exclude_booking_id > 0 ) {
		$sql     .= ' AND id != %d';
		$params[] = $exclude_booking_id;
	}
	$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );

	// Fail closed: a database error (get_results() returning non-array)
	// must never be read as "available".
	if ( ! is_array( $rows ) ) {
		return false;
	}

	foreach ( $rows as $row ) {
		$booked_start = $row->start_date;
		$booked_end   = $row->end_date;

		if ( $buffer_days > 0 ) {
			$booked_start = date( 'Y-m-d', strtotime( $booked_start . ' -' . $buffer_days . ' days' ) );
			$booked_end   = date( 'Y-m-d', strtotime( $booked_end . ' +' . $buffer_days . ' days' ) );
		}

		if ( rbfw_dates_overlap( $start_date, $end_date, $booked_start, $booked_end ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Get the booked (blocking) date ranges for a product.
 *
 * Used by the frontend calendar to disable unavailable dates. Only
 * 'confirmed', 'paid' and 'processing' bookings are returned; cancelled
 * and refunded bookings are not blocking.
 *
 * @param int $product_id WooCommerce product ID.
 * @return array[] List of array( 'start' => 'Y-m-d', 'end' => 'Y-m-d' ).
 */
function rbfw_get_booked_dates( $product_id ) {
	global $wpdb;

	$product_id = (int) $product_id;
	if ( $product_id <= 0 ) {
		return array();
	}

	$table = $wpdb->prefix . 'rbfw_bookings';

	$sql = $wpdb->prepare(
		"SELECT start_date, end_date FROM {$table} WHERE product_id = %d AND status IN ('confirmed', 'paid', 'processing') ORDER BY start_date ASC",
		$product_id
	);
	$rows = $wpdb->get_results( $sql );

	$dates = array();
	if ( is_array( $rows ) ) {
		foreach ( $rows as $row ) {
			$dates[] = array(
				'start' => $row->start_date,
				'end'   => $row->end_date,
			);
		}
	}

	return $dates;
}
