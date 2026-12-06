<?php
// Rental Booking for WooCommerce — licensed under the GNU General Public License v2 or later.
// See LICENSE for the full license text.

defined( 'ABSPATH' ) || exit;

// ---------------------------------------------------------------------------
// rbfw_get_bookings() — 'id' filter (M1)
// ---------------------------------------------------------------------------

rbfw_it( 'get_bookings: id filter returns only that booking', function () {
	rbfw_set_fake_bookings( array(
		array( '2026-01-01', '2026-01-03', 'pending', 11 ),
		array( '2026-01-05', '2026-01-07', 'confirmed', 12 ),
	) );
	$rows = rbfw_get_bookings( array( 'id' => 12 ) );
	rbfw_assert_same( count( $rows ), 1, 'one row for id 12' );
	rbfw_assert_same( (int) $rows[0]->id, 12, 'the right row' );

	$none = rbfw_get_bookings( array( 'id' => 999 ) );
	rbfw_assert_same( $none, array(), 'unknown id → empty array' );
} );

rbfw_it( 'get_bookings: no filter returns all rows regardless of status', function () {
	rbfw_set_fake_bookings( array(
		array( '2026-01-01', '2026-01-03', 'pending', 11 ),
		array( '2026-01-05', '2026-01-07', 'confirmed', 12 ),
	) );
	$rows = rbfw_get_bookings( array() );
	rbfw_assert_same( count( $rows ), 2, 'both rows (pending is not hidden)' );
} );

rbfw_it( 'get_bookings: id + product_id filters combine', function () {
	rbfw_set_fake_bookings( array(
		array( '2026-01-01', '2026-01-03', 'confirmed', 11 ),
		array( '2026-01-05', '2026-01-07', 'confirmed', 12 ),
	) );
	$rows = rbfw_get_bookings( array( 'id' => 12, 'product_id' => 7 ) );
	rbfw_assert_same( count( $rows ), 1, 'matching product + id' );
	$rows = rbfw_get_bookings( array( 'id' => 12, 'product_id' => 99 ) );
	rbfw_assert_same( $rows, array(), 'wrong product → empty' );
} );

// ---------------------------------------------------------------------------
// rbfw_create_booking() — DST-safe day count (L1)
// ---------------------------------------------------------------------------

rbfw_it( 'create booking: days counted with DateTime diff across DST', function () {
	// US spring-forward 2026 is 2026-03-08: Mar 7 → Mar 9 is 47 hours.
	// The old strtotime()/86400 math gave (int) 1; the DateTime diff gives 2.
	$previous_tz = date_default_timezone_get();
	date_default_timezone_set( 'America/New_York' );
	try {
		RBFW_Fake_Wpdb::$last_insert = null;
		$id = rbfw_create_booking(
			array(
				'product_id' => 7,
				'start_date' => '2026-03-07',
				'end_date'   => '2026-03-09',
				'total'      => 100,
				'deposit'    => 10,
				'status'     => 'pending',
			)
		);
		rbfw_assert_same( $id, 42, 'fake insert id' );
		rbfw_assert_same( (int) RBFW_Fake_Wpdb::$last_insert['days'], 2, 'Mar 7 → Mar 9 is 2 days across spring-forward' );
	} finally {
		date_default_timezone_set( $previous_tz );
	}
} );

rbfw_it( 'create booking: supplied days win; invalid input rejected', function () {
	RBFW_Fake_Wpdb::$last_insert = null;
	$id = rbfw_create_booking(
		array(
			'product_id' => 7,
			'start_date' => '2026-01-01',
			'end_date'   => '2026-01-04',
			'days'       => 3,
			'total'      => 90,
		)
	);
	rbfw_assert_same( $id, 42, 'valid booking inserts' );
	rbfw_assert_same( (int) RBFW_Fake_Wpdb::$last_insert['days'], 3, 'supplied days kept' );

	rbfw_assert_same( rbfw_create_booking( array( 'product_id' => 0, 'start_date' => '2026-01-01', 'end_date' => '2026-01-04' ) ), false, 'product 0 rejected' );
	rbfw_assert_same( rbfw_create_booking( array( 'product_id' => 7, 'start_date' => '2026-02-30', 'end_date' => '2026-03-02' ) ), false, 'invalid date rejected' );
	rbfw_assert_same( rbfw_create_booking( array( 'product_id' => 7, 'start_date' => '2026-01-04', 'end_date' => '2026-01-01' ) ), false, 'end before start rejected' );
	rbfw_assert_same( rbfw_create_booking( array( 'product_id' => 7, 'start_date' => '2026-01-01', 'end_date' => '2026-01-01' ) ), false, 'same-day range rejected' );
} );
