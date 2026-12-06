<?php
// Rental Booking for WooCommerce — licensed under the GNU General Public License v2 or later.
// See LICENSE for the full license text.

defined( 'ABSPATH' ) || exit;

// ---------------------------------------------------------------------------
// Overlap logic — rbfw_dates_overlap()
// Ranges are end-exclusive: [start, end).
// ---------------------------------------------------------------------------

rbfw_it( 'overlap: start1 inside range2 overlaps', function () {
	rbfw_assert_same( rbfw_dates_overlap( '2026-01-03', '2026-01-08', '2026-01-01', '2026-01-05' ), true, 'start inside' );
} );

rbfw_it( 'overlap: end1 inside range2 overlaps', function () {
	rbfw_assert_same( rbfw_dates_overlap( '2026-01-01', '2026-01-04', '2026-01-03', '2026-01-08' ), true, 'end inside' );
} );

rbfw_it( 'overlap: range1 fully inside range2 overlaps', function () {
	rbfw_assert_same( rbfw_dates_overlap( '2026-01-02', '2026-01-04', '2026-01-01', '2026-01-08' ), true, 'contained' );
} );

rbfw_it( 'overlap: range1 fully contains range2 overlaps', function () {
	rbfw_assert_same( rbfw_dates_overlap( '2026-01-01', '2026-01-08', '2026-01-02', '2026-01-04' ), true, 'containing' );
} );

rbfw_it( 'overlap: identical ranges overlap', function () {
	rbfw_assert_same( rbfw_dates_overlap( '2026-01-01', '2026-01-05', '2026-01-01', '2026-01-05' ), true, 'identical' );
} );

rbfw_it( 'overlap: one-day overlap at the boundary overlaps', function () {
	rbfw_assert_same( rbfw_dates_overlap( '2026-01-04', '2026-01-06', '2026-01-01', '2026-01-05' ), true, 'shares 2026-01-04' );
} );

rbfw_it( 'overlap: adjacent ranges do NOT overlap (end1 == start2)', function () {
	rbfw_assert_same( rbfw_dates_overlap( '2026-01-01', '2026-01-05', '2026-01-05', '2026-01-08' ), false, 'adjacent forward' );
} );

rbfw_it( 'overlap: adjacent ranges do NOT overlap (start1 == end2)', function () {
	rbfw_assert_same( rbfw_dates_overlap( '2026-01-05', '2026-01-08', '2026-01-01', '2026-01-05' ), false, 'adjacent backward' );
} );

rbfw_it( 'overlap: disjoint ranges do NOT overlap', function () {
	rbfw_assert_same( rbfw_dates_overlap( '2026-01-01', '2026-01-03', '2026-01-10', '2026-01-12' ), false, 'disjoint' );
} );

// ---------------------------------------------------------------------------
// Availability — rbfw_is_available() with stubbed $wpdb
// ---------------------------------------------------------------------------

/**
 * Helper: set the fake $wpdb canned rows for product 7.
 *
 * @param array $rows Each row: array( start, end, status [, id] ).
 *                     Ids default to 1, 2, 3, ... in order.
 */
function rbfw_set_fake_bookings( $rows ) {
	RBFW_Fake_Wpdb::$rows = array();
	foreach ( $rows as $i => $row ) {
		RBFW_Fake_Wpdb::$rows[] = (object) array(
			'id'         => isset( $row[3] ) ? (int) $row[3] : $i + 1,
			'product_id' => 7,
			'start_date' => $row[0],
			'end_date'   => $row[1],
			'status'     => $row[2],
		);
	}
}

rbfw_it( 'available: no bookings at all → available', function () {
	rbfw_set_fake_bookings( array() );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05' ), true, 'free product' );
} );

rbfw_it( 'available: overlapping confirmed booking → not available', function () {
	rbfw_set_fake_bookings( array( array( '2026-01-03', '2026-01-06', 'confirmed' ) ) );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05' ), false, 'confirmed overlap blocks' );
} );

rbfw_it( 'available: overlapping paid booking → not available', function () {
	rbfw_set_fake_bookings( array( array( '2026-01-03', '2026-01-06', 'paid' ) ) );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05' ), false, 'paid overlap blocks' );
} );

rbfw_it( 'available: overlapping processing booking → not available', function () {
	rbfw_set_fake_bookings( array( array( '2026-01-03', '2026-01-06', 'processing' ) ) );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05' ), false, 'processing overlap blocks' );
} );

rbfw_it( 'available: adjacent booking does NOT block', function () {
	rbfw_set_fake_bookings( array( array( '2026-01-05', '2026-01-08', 'confirmed' ) ) );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05' ), true, 'adjacent is free' );
} );

rbfw_it( 'available: overlapping CANCELLED booking does NOT block', function () {
	rbfw_set_fake_bookings( array( array( '2026-01-03', '2026-01-06', 'cancelled' ) ) );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05' ), true, 'cancelled does not block' );
} );

rbfw_it( 'available: overlapping REFUNDED booking does NOT block', function () {
	rbfw_set_fake_bookings( array( array( '2026-01-03', '2026-01-06', 'refunded' ) ) );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05' ), true, 'refunded does not block' );
} );

rbfw_it( 'available: cancelled booking + confirmed booking → confirmed still blocks', function () {
	rbfw_set_fake_bookings( array(
		array( '2026-01-03', '2026-01-06', 'cancelled' ),
		array( '2026-01-10', '2026-01-12', 'confirmed' ),
	) );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05' ), true, 'only cancelled overlaps → free' );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-09', '2026-01-11' ), false, 'confirmed overlap → blocked' );
} );

rbfw_it( 'available: buffer days expand the blocked range', function () {
	// Existing booking 2026-01-02 → 2026-01-05 (nights Jan 2–4).
	// Without buffer, a rental starting 2026-01-05 is adjacent and free.
	rbfw_set_fake_bookings( array( array( '2026-01-02', '2026-01-05', 'confirmed' ) ) );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-05', '2026-01-07', 0 ), true, 'no buffer → free' );
	// With 1 buffer day the booking blocks through 2026-01-05, so a rental
	// starting that day is blocked, but one starting 2026-01-06 is free.
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-05', '2026-01-07', 1 ), false, 'buffer 1 → blocked' );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-06', '2026-01-08', 1 ), true, 'buffer 1, one day later → free' );
	// Buffer also expands backwards: booking starts 2026-01-02, buffer 1 blocks 2026-01-01.
	rbfw_assert_same( rbfw_is_available( 7, '2025-12-30', '2026-01-02', 1 ), false, 'buffer 1 backwards → blocked' );
	rbfw_assert_same( rbfw_is_available( 7, '2025-12-30', '2026-01-02', 0 ), true, 'no buffer backwards → free' );
} );

rbfw_it( 'available: invalid product id / dates → not available', function () {
	rbfw_set_fake_bookings( array() );
	rbfw_assert_same( rbfw_is_available( 0, '2026-01-01', '2026-01-05' ), false, 'product 0' );
	rbfw_assert_same( rbfw_is_available( 7, '2026-02-30', '2026-03-02' ), false, 'invalid start date' );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-05', '2026-01-01' ), false, 'end before start' );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-01' ), false, 'same-day range' );
} );

rbfw_it( 'available: bookings for OTHER products do not block', function () {
	RBFW_Fake_Wpdb::$rows = array(
		(object) array( 'id' => 1, 'product_id' => 99, 'start_date' => '2026-01-01', 'end_date' => '2026-01-10', 'status' => 'confirmed' ),
	);
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05' ), true, 'other product ignored' );
} );

rbfw_it( 'available: exclude_booking_id — own booking does not block itself', function () {
	// Booking #5 (confirmed) overlaps the requested range.
	rbfw_set_fake_bookings( array( array( '2026-01-03', '2026-01-06', 'confirmed', 5 ) ) );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05' ), false, 'without exclusion → blocked' );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05', 0, 5 ), true, 'own booking excluded → free' );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05', 0, 99 ), false, 'excluding a different id → still blocked' );
} );

rbfw_it( 'available: exclude_booking_id — another booking still blocks', function () {
	rbfw_set_fake_bookings( array(
		array( '2026-01-03', '2026-01-06', 'confirmed', 5 ),
		array( '2026-01-04', '2026-01-07', 'confirmed', 6 ),
	) );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05', 0, 5 ), false, 'other overlapping booking still blocks' );
	rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05', 0, 6 ), false, 'excluding the other one still blocks' );
} );

rbfw_it( 'available: database error fails CLOSED (not available)', function () {
	$GLOBALS['wpdb'] = new RBFW_Failing_Wpdb();
	try {
		rbfw_assert_same( rbfw_is_available( 7, '2026-01-01', '2026-01-05' ), false, 'get_results() false → not available' );
	} finally {
		$GLOBALS['wpdb'] = new RBFW_Fake_Wpdb();
	}
} );

// ---------------------------------------------------------------------------
// Booked dates — rbfw_get_booked_dates()
// ---------------------------------------------------------------------------

rbfw_it( 'booked dates: returns blocking ranges only, ordered by start', function () {
	rbfw_set_fake_bookings( array(
		array( '2026-01-10', '2026-01-12', 'confirmed' ),
		array( '2026-01-03', '2026-01-06', 'cancelled' ),
		array( '2026-01-01', '2026-01-02', 'paid' ),
	) );
	$dates = rbfw_get_booked_dates( 7 );
	rbfw_assert_same( count( $dates ), 2, '2 blocking bookings (cancelled excluded)' );
	rbfw_assert_same( $dates[0], array( 'start' => '2026-01-01', 'end' => '2026-01-02' ), 'first range' );
	rbfw_assert_same( $dates[1], array( 'start' => '2026-01-10', 'end' => '2026-01-12' ), 'second range' );
} );

rbfw_it( 'booked dates: no bookings → empty array', function () {
	rbfw_set_fake_bookings( array() );
	rbfw_assert_same( rbfw_get_booked_dates( 7 ), array(), 'empty array' );
	rbfw_assert_same( rbfw_get_booked_dates( 0 ), array(), 'invalid product → empty array' );
} );
