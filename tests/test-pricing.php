<?php
// Rental Booking for WooCommerce — licensed under the GNU General Public License v2 or later.
// See LICENSE for the full license text.

defined( 'ABSPATH' ) || exit;

// ---------------------------------------------------------------------------
// Day counting — rbfw_count_rental_days()
// ---------------------------------------------------------------------------

rbfw_it( 'days: 2026-01-01 to 2026-01-03 is 2 days (end exclusive)', function () {
	rbfw_assert_same( rbfw_count_rental_days( '2026-01-01', '2026-01-03' ), 2, '2 days' );
} );

rbfw_it( 'days: same-day rental is 0', function () {
	rbfw_assert_same( rbfw_count_rental_days( '2026-01-01', '2026-01-01' ), 0, 'same day = 0' );
} );

rbfw_it( 'days: end before start is 0', function () {
	rbfw_assert_same( rbfw_count_rental_days( '2026-01-05', '2026-01-01' ), 0, 'end < start = 0' );
} );

rbfw_it( 'days: month boundary 2026-01-30 to 2026-02-02 is 3 days', function () {
	rbfw_assert_same( rbfw_count_rental_days( '2026-01-30', '2026-02-02' ), 3, 'month boundary = 3' );
} );

rbfw_it( 'days: leap year 2024-02-28 to 2024-03-01 is 2 days', function () {
	rbfw_assert_same( rbfw_count_rental_days( '2024-02-28', '2024-03-01' ), 2, 'leap year = 2' );
} );

rbfw_it( 'days: full year 2026-01-01 to 2027-01-01 is 365 days', function () {
	rbfw_assert_same( rbfw_count_rental_days( '2026-01-01', '2027-01-01' ), 365, 'full year = 365' );
} );

rbfw_it( 'days: invalid inputs return false', function () {
	rbfw_assert_same( rbfw_count_rental_days( '2026-13-01', '2026-01-03' ), false, 'month 13 is false' );
	rbfw_assert_same( rbfw_count_rental_days( '2026-02-30', '2026-03-02' ), false, 'Feb 30 is false' );
	rbfw_assert_same( rbfw_count_rental_days( 'not-a-date', '2026-01-03' ), false, 'garbage start is false' );
	rbfw_assert_same( rbfw_count_rental_days( '2026-01-01', '' ), false, 'empty end is false' );
} );

// ---------------------------------------------------------------------------
// Pricing — rbfw_calculate_price()
// ---------------------------------------------------------------------------

rbfw_it( 'price: plain 5 days at 100 = 500, no weekend days', function () {
	// 2026-01-05 is a Monday; 5 days = Mon–Fri.
	$result = rbfw_calculate_price( 100, 5, 150, '2026-01-05' );
	rbfw_assert_same( $result['days'], 5, 'days = 5' );
	rbfw_assert_same( $result['weekday_days'], 5, 'weekday_days = 5' );
	rbfw_assert_same( $result['weekend_days'], 0, 'weekend_days = 0' );
	rbfw_assert_same( $result['subtotal'], 500.0, 'subtotal = 500' );
} );

rbfw_it( 'price: 1 weekend day — Thu 2026-01-01 + 3 days, 100/150 = 350', function () {
	// Thu, Fri, Sat: 2 weekdays at 100 + 1 weekend day at 150.
	$result = rbfw_calculate_price( 100, 3, 150, '2026-01-01' );
	rbfw_assert_same( $result['days'], 3, 'days = 3' );
	rbfw_assert_same( $result['weekday_days'], 2, 'weekday_days = 2' );
	rbfw_assert_same( $result['weekend_days'], 1, 'weekend_days = 1' );
	rbfw_assert_same( $result['subtotal'], 350.0, 'subtotal = 350' );
} );

rbfw_it( 'price: 2 weekend days — Sat 2026-01-03 + 2 days, 100/150 = 300', function () {
	$result = rbfw_calculate_price( 100, 2, 150, '2026-01-03' );
	rbfw_assert_same( $result['days'], 2, 'days = 2' );
	rbfw_assert_same( $result['weekday_days'], 0, 'weekday_days = 0' );
	rbfw_assert_same( $result['weekend_days'], 2, 'weekend_days = 2' );
	rbfw_assert_same( $result['subtotal'], 300.0, 'subtotal = 300' );
} );

rbfw_it( 'price: weekend rate given but no start date = plain pricing', function () {
	$result = rbfw_calculate_price( 100, 3, 150, null );
	rbfw_assert_same( $result['weekend_days'], 0, 'no start date → 0 weekend days' );
	rbfw_assert_same( $result['subtotal'], 300.0, 'subtotal = 300' );
} );

rbfw_it( 'price: no weekend rate = plain pricing even with a start date', function () {
	$result = rbfw_calculate_price( 100, 3, null, '2026-01-02' );
	rbfw_assert_same( $result['weekend_days'], 0, 'no weekend rate → 0 weekend days' );
	rbfw_assert_same( $result['subtotal'], 300.0, 'subtotal = 300' );
} );

rbfw_it( 'price: 0 days = 0 subtotal', function () {
	$result = rbfw_calculate_price( 100, 0, 150, '2026-01-02' );
	rbfw_assert_same( $result['subtotal'], 0.0, 'subtotal = 0' );
} );

rbfw_it( 'price: rounding to 2 decimals', function () {
	$result = rbfw_calculate_price( 33.335, 3 );
	rbfw_assert_same( $result['subtotal'], 100.01, '33.335 x 3 rounds to 100.01' );
} );

// ---------------------------------------------------------------------------
// Deposit — rbfw_calculate_deposit()
// ---------------------------------------------------------------------------

rbfw_it( 'deposit: 20% of 200 = 40', function () {
	rbfw_assert_same( rbfw_calculate_deposit( 200, 'percent', 20 ), 40.0, '20% of 200' );
} );

rbfw_it( 'deposit: flat 50 of 200 = 50', function () {
	rbfw_assert_same( rbfw_calculate_deposit( 200, 'flat', 50 ), 50.0, 'flat 50' );
} );

rbfw_it( 'deposit: percent over 100 clamps to full subtotal', function () {
	rbfw_assert_same( rbfw_calculate_deposit( 200, 'percent', 150 ), 200.0, '150% clamps to 200' );
} );

rbfw_it( 'deposit: flat over subtotal clamps to subtotal', function () {
	rbfw_assert_same( rbfw_calculate_deposit( 200, 'flat', 500 ), 200.0, 'flat 500 clamps to 200' );
} );

rbfw_it( 'deposit: negative values clamp to 0', function () {
	rbfw_assert_same( rbfw_calculate_deposit( 200, 'percent', -10 ), 0.0, 'negative percent = 0' );
	rbfw_assert_same( rbfw_calculate_deposit( 200, 'flat', -25 ), 0.0, 'negative flat = 0' );
} );

rbfw_it( 'deposit: 0% and unknown type give 0', function () {
	rbfw_assert_same( rbfw_calculate_deposit( 200, 'percent', 0 ), 0.0, '0% = 0' );
	rbfw_assert_same( rbfw_calculate_deposit( 200, 'bogus', 50 ), 0.0, 'unknown type = 0' );
} );

rbfw_it( 'deposit: percent rounding to 2 decimals', function () {
	rbfw_assert_same( rbfw_calculate_deposit( 99.99, 'percent', 33 ), 33.0, '33% of 99.99 rounds to 33.00' );
} );

// ---------------------------------------------------------------------------
// Date validation — rbfw_validate_dates()
// ---------------------------------------------------------------------------

rbfw_it( 'validate: valid 2-day range passes with days = 2', function () {
	$result = rbfw_validate_dates( '2026-01-01', '2026-01-03' );
	rbfw_assert_same( $result['valid'], true, 'valid = true' );
	rbfw_assert_same( $result['days'], 2, 'days = 2' );
	rbfw_assert_same( $result['message'], '', 'no message when valid' );
} );

rbfw_it( 'validate: bad format is invalid', function () {
	$result = rbfw_validate_dates( '2026-02-30', '2026-03-02' );
	rbfw_assert_same( $result['valid'], false, 'Feb 30 invalid' );
	rbfw_assert( '' !== $result['message'], 'error message present' );
	rbfw_assert_same( $result['days'], 0, 'days = 0' );
} );

rbfw_it( 'validate: end <= start is invalid', function () {
	$result = rbfw_validate_dates( '2026-01-03', '2026-01-03' );
	rbfw_assert_same( $result['valid'], false, 'same day invalid' );
	$result = rbfw_validate_dates( '2026-01-05', '2026-01-01' );
	rbfw_assert_same( $result['valid'], false, 'end before start invalid' );
} );

rbfw_it( 'validate: below minimum days is invalid', function () {
	$result = rbfw_validate_dates( '2026-01-01', '2026-01-02', 3 );
	rbfw_assert_same( $result['valid'], false, '1 day < min 3 invalid' );
	rbfw_assert_same( $result['days'], 1, 'days still reported as 1' );
} );

rbfw_it( 'validate: above maximum days is invalid', function () {
	$result = rbfw_validate_dates( '2026-01-01', '2026-01-11', 1, 5 );
	rbfw_assert_same( $result['valid'], false, '10 days > max 5 invalid' );
	rbfw_assert_same( $result['days'], 10, 'days still reported as 10' );
} );

rbfw_it( 'validate: max_days = 0 means no upper limit', function () {
	$result = rbfw_validate_dates( '2026-01-01', '2026-01-31', 1, 0 );
	rbfw_assert_same( $result['valid'], true, '30 days valid with no max' );
	rbfw_assert_same( $result['days'], 30, 'days = 30' );
} );

rbfw_it( 'validate: exactly at min and max boundaries passes', function () {
	rbfw_assert_same( rbfw_validate_dates( '2026-01-01', '2026-01-04', 3, 3 )['valid'], true, 'exactly min and max passes' );
} );
