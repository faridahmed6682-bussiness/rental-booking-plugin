<?php
/**
 * Rental Booking for WooCommerce.
 *
 * Licensed under the GNU General Public License v2 or later.
 * See LICENSE for the full license text.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Slice B — Bookings table + CRUD for Rental Booking for WooCommerce.
 *
 * WordPress-dependent code (dbDelta, $wpdb) lives here, clearly separated
 * from the pure-logic files. All queries with variables use $wpdb->prepare()
 * (via $wpdb->insert / $wpdb->update with formats, or explicit prepare).
 * All input is cast/validated before it reaches the database.
 *
 * @package Rental_Booking_For_WooCommerce
 */

/**
 * Booking statuses allowed in the table.
 *
 * @return string[] Allowed status slugs.
 */
function rbfw_allowed_booking_statuses() {
	return array( 'pending', 'confirmed', 'paid', 'cancelled', 'refunded', 'completed' );
}

/**
 * Strictly validate a 'Y-m-d' date string (local helper, no WP dependency).
 *
 * @param mixed $date Date string to validate.
 * @return bool True when the string is a real calendar date in Y-m-d form.
 */
function rbfw_booking_valid_date( $date ) {
	if ( ! is_string( $date ) ) {
		return false;
	}
	$dt = DateTime::createFromFormat( 'Y-m-d', $date );
	return ( false !== $dt && $dt->format( 'Y-m-d' ) === $date );
}

/**
 * Create the {$wpdb->prefix}rbfw_bookings table (via dbDelta).
 *
 * Safe to call on every activation / plugin load: dbDelta() only adds or
 * alters what is missing.
 *
 * @return void
 */
function rbfw_create_bookings_table() {
	global $wpdb;

	$table           = $wpdb->prefix . 'rbfw_bookings';
	$charset_collate = $wpdb->get_charset_collate();

	$sql = "CREATE TABLE {$table} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		product_id bigint(20) unsigned NOT NULL,
		order_id bigint(20) unsigned DEFAULT NULL,
		order_item_id bigint(20) unsigned DEFAULT NULL,
		customer_id bigint(20) unsigned DEFAULT NULL,
		start_date date NOT NULL,
		end_date date NOT NULL,
		days int(11) NOT NULL DEFAULT 0,
		total decimal(10,2) NOT NULL DEFAULT 0.00,
		deposit decimal(10,2) NOT NULL DEFAULT 0.00,
		status varchar(20) NOT NULL DEFAULT 'pending',
		created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY (id),
		KEY product_dates (product_id, start_date, end_date)
	) {$charset_collate};";

	if ( ! function_exists( 'dbDelta' ) ) {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	}

	dbDelta( $sql );
}

/**
 * Insert a booking row.
 *
 * Required keys in $data: product_id, start_date, end_date.
 * Optional keys: order_id, order_item_id, customer_id, days (computed from
 * the dates when omitted), total, deposit, status (default 'pending').
 * Invalid status values fall back to 'pending'.
 *
 * @param array $data Booking fields.
 * @return int|false Inserted booking ID, or false on invalid input / DB error.
 */
function rbfw_create_booking( $data ) {
	global $wpdb;

	if ( ! is_array( $data ) ) {
		return false;
	}

	$product_id = isset( $data['product_id'] ) ? (int) $data['product_id'] : 0;
	$start_date = isset( $data['start_date'] ) ? (string) $data['start_date'] : '';
	$end_date   = isset( $data['end_date'] ) ? (string) $data['end_date'] : '';

	if ( $product_id <= 0 ) {
		return false;
	}
	if ( ! rbfw_booking_valid_date( $start_date ) || ! rbfw_booking_valid_date( $end_date ) ) {
		return false;
	}
	if ( $start_date >= $end_date ) {
		return false;
	}

	// Days: use the supplied value when positive, otherwise count from dates
	// with a DateTime diff (DST-safe: a spring-forward day is 23 hours, so
	// strtotime()/86400 would under-count a range spanning the change).
	$days = isset( $data['days'] ) ? (int) $data['days'] : 0;
	if ( $days <= 0 ) {
		$start_dt = DateTime::createFromFormat( '!Y-m-d', $start_date );
		$end_dt   = DateTime::createFromFormat( '!Y-m-d', $end_date );
		$days     = ( $start_dt && $end_dt ) ? (int) $start_dt->diff( $end_dt )->days : 0;
	}
	if ( $days <= 0 ) {
		return false;
	}

	$allowed_statuses = rbfw_allowed_booking_statuses();
	$status           = isset( $data['status'] ) ? strtolower( trim( (string) $data['status'] ) ) : 'pending';
	if ( ! in_array( $status, $allowed_statuses, true ) ) {
		$status = 'pending';
	}

	$table = $wpdb->prefix . 'rbfw_bookings';

	$row     = array(
		'product_id' => $product_id,
		'start_date' => $start_date,
		'end_date'   => $end_date,
		'days'       => $days,
		'total'      => round( max( 0.0, (float) ( $data['total'] ?? 0 ) ), 2 ),
		'deposit'    => round( max( 0.0, (float) ( $data['deposit'] ?? 0 ) ), 2 ),
		'status'     => $status,
		'created_at' => current_time( 'mysql' ),
	);
	$formats = array( '%d', '%s', '%s', '%d', '%f', '%f', '%s', '%s' );

	// Optional nullable foreign keys: only include when a positive ID is given.
	foreach ( array( 'order_id', 'order_item_id', 'customer_id' ) as $key ) {
		$value = isset( $data[ $key ] ) ? (int) $data[ $key ] : 0;
		if ( $value > 0 ) {
			// Insert right after product_id so formats stay aligned.
			$row     = array_merge(
				array_slice( $row, 0, 1, true ),
				array( $key => $value ),
				array_slice( $row, 1, null, true )
			);
			$formats = array_merge(
				array_slice( $formats, 0, 1 ),
				array( '%d' ),
				array_slice( $formats, 1 )
			);
		}
	}

	$result = $wpdb->insert( $table, $row, $formats );
	if ( false === $result ) {
		return false;
	}

	return (int) $wpdb->insert_id;
}

/**
 * Update a booking's status.
 *
 * Only the allowlisted statuses are accepted; anything else returns false
 * without touching the database.
 *
 * @param int    $booking_id Booking row ID.
 * @param string $status     New status slug.
 * @return int|false Number of rows updated, or false on invalid input / DB error.
 */
function rbfw_update_booking_status( $booking_id, $status ) {
	global $wpdb;

	$booking_id = (int) $booking_id;
	if ( $booking_id <= 0 ) {
		return false;
	}

	$status = strtolower( trim( (string) $status ) );
	if ( ! in_array( $status, rbfw_allowed_booking_statuses(), true ) ) {
		return false;
	}

	$table = $wpdb->prefix . 'rbfw_bookings';

	return $wpdb->update(
		$table,
		array( 'status' => $status ),
		array( 'id' => $booking_id ),
		array( '%s' ),
		array( '%d' )
	);
}

/**
 * Get bookings, optionally filtered.
 *
 * Supported $args keys:
 * - id (int): only the booking with this ID.
 * - product_id (int): only bookings for this product.
 * - status (string): only bookings with this status (allowlisted).
 * - start_date (string 'Y-m-d'): only bookings ending after this date.
 * - end_date (string 'Y-m-d'): only bookings starting before this date.
 * - orderby (string): one of start_date, end_date, created_at, id, total.
 * - order (string): ASC or DESC (default ASC).
 * - limit (int): maximum rows returned.
 *
 * @param array $args Filter arguments.
 * @return object[] Array of booking row objects (empty array when none match).
 */
function rbfw_get_bookings( $args = array() ) {
	global $wpdb;

	$table = $wpdb->prefix . 'rbfw_bookings';

	$where  = array( '1=1' );
	$params = array();

	if ( ! empty( $args['id'] ) ) {
		$where[]  = 'id = %d';
		$params[] = (int) $args['id'];
	}

	if ( ! empty( $args['product_id'] ) ) {
		$where[]  = 'product_id = %d';
		$params[] = (int) $args['product_id'];
	}

	if ( ! empty( $args['status'] ) ) {
		$status = strtolower( trim( (string) $args['status'] ) );
		if ( in_array( $status, rbfw_allowed_booking_statuses(), true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}
	}

	if ( ! empty( $args['start_date'] ) && rbfw_booking_valid_date( (string) $args['start_date'] ) ) {
		$where[]  = 'end_date > %s';
		$params[] = (string) $args['start_date'];
	}

	if ( ! empty( $args['end_date'] ) && rbfw_booking_valid_date( (string) $args['end_date'] ) ) {
		$where[]  = 'start_date < %s';
		$params[] = (string) $args['end_date'];
	}

	$sql = "SELECT * FROM {$table} WHERE " . implode( ' AND ', $where );

	$allowed_orderby = array( 'start_date', 'end_date', 'created_at', 'id', 'total' );
	$orderby         = 'start_date';
	if ( ! empty( $args['orderby'] ) && in_array( (string) $args['orderby'], $allowed_orderby, true ) ) {
		$orderby = (string) $args['orderby'];
	}
	$order = 'ASC';
	if ( ! empty( $args['order'] ) && 'DESC' === strtoupper( (string) $args['order'] ) ) {
		$order = 'DESC';
	}
	// $orderby / $order are allowlisted above, so direct interpolation is safe.
	$sql .= " ORDER BY {$orderby} {$order}";

	if ( ! empty( $args['limit'] ) ) {
		$sql     .= ' LIMIT %d';
		$params[] = max( 1, (int) $args['limit'] );
	}

	if ( ! empty( $params ) ) {
		$sql = $wpdb->prepare( $sql, $params );
	}

	$results = $wpdb->get_results( $sql );

	return is_array( $results ) ? $results : array();
}
