<?php
/**
 * Rental Booking for WooCommerce.
 *
 * Licensed under the GNU General Public License v2 or later.
 * See LICENSE for the full license text.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Slice B — Pure pricing helpers for Rental Booking for WooCommerce.
 *
 * These functions are pure PHP: they make no WordPress calls at all, so they
 * can be unit-tested without WordPress loaded. User-facing strings are
 * wrapped with the plugin text domain (the test bootstrap stubs __()).
 *
 * @package Rental_Booking_For_WooCommerce
 */

/**
 * Strictly parse a 'Y-m-d' date string.
 *
 * @param mixed $date Date string to parse.
 * @return DateTime|false DateTime object on success, false on invalid input.
 */
function rbfw_parse_ymd( $date ) {
	if ( ! is_string( $date ) ) {
		return false;
	}
	$dt = DateTime::createFromFormat( 'Y-m-d', $date );
	if ( false === $dt ) {
		return false;
	}
	// Reject overflow dates such as 2026-02-30 or 2026-13-01, which
	// createFromFormat() would otherwise silently roll over.
	if ( $dt->format( 'Y-m-d' ) !== $date ) {
		return false;
	}
	return $dt;
}

/**
 * Count rental days between a pickup date and a return date.
 *
 * The return date is exclusive: 2026-01-01 to 2026-01-03 is 2 rental days.
 *
 * @param string $start_date Pickup date, 'Y-m-d'.
 * @param string $end_date   Return date, 'Y-m-d'.
 * @return int|false Number of days, 0 when end <= start, false on invalid input.
 */
function rbfw_count_rental_days( $start_date, $end_date ) {
	$start = rbfw_parse_ymd( $start_date );
	$end   = rbfw_parse_ymd( $end_date );

	if ( false === $start || false === $end ) {
		return false;
	}

	$diff = $start->diff( $end );
	if ( $diff->invert ) {
		// End date is before the start date.
		return 0;
	}

	return (int) $diff->days;
}

/**
 * Calculate the rental price for a number of days.
 *
 * Total is days x per-day price. When a weekend rate AND a start date are
 * both given, Saturday/Sunday days inside the range are priced at the
 * weekend rate instead of the regular per-day price.
 *
 * @param float      $price_per_day Per-day price.
 * @param int        $days          Number of rental days.
 * @param float|null $weekend_rate  Optional weekend per-day price.
 * @param string|null $start_date   Optional start date ('Y-m-d') for weekend counting.
 * @return array {
 *     @type int   $days         Number of rental days.
 *     @type int   $weekday_days Number of Mon–Fri days.
 *     @type int   $weekend_days Number of Sat/Sun days.
 *     @type float $subtotal     Total price, rounded to 2 decimals.
 * }
 */
function rbfw_calculate_price( $price_per_day, $days, $weekend_rate = null, $start_date = null ) {
	$price_per_day = max( 0.0, (float) $price_per_day );
	$days          = max( 0, (int) $days );

	$weekend_days = 0;
	$weekday_days = $days;

	if ( null !== $weekend_rate && null !== $start_date ) {
		$start = rbfw_parse_ymd( $start_date );
		if ( false !== $start ) {
			$weekend_rate = max( 0.0, (float) $weekend_rate );
			$cursor       = clone $start;
			for ( $i = 0; $i < $days; $i++ ) {
				// ISO-8601 numeric day of week: 6 = Saturday, 7 = Sunday.
				$dow = (int) $cursor->format( 'N' );
				if ( 6 === $dow || 7 === $dow ) {
					$weekend_days++;
				}
				$cursor->modify( '+1 day' );
			}
			$weekday_days = $days - $weekend_days;
			$subtotal     = $weekday_days * $price_per_day + $weekend_days * $weekend_rate;

			return array(
				'days'         => $days,
				'weekday_days' => $weekday_days,
				'weekend_days' => $weekend_days,
				'subtotal'     => round( $subtotal, 2 ),
			);
		}
		// Invalid start date: fall through to plain per-day pricing.
	}

	return array(
		'days'         => $days,
		'weekday_days' => $weekday_days,
		'weekend_days' => $weekend_days,
		'subtotal'     => round( $days * $price_per_day, 2 ),
	);
}

/**
 * Calculate the deposit amount for a given subtotal.
 *
 * @param float  $subtotal      Order subtotal.
 * @param string $deposit_type  'percent' (0–100) or 'flat'.
 * @param float  $deposit_value Percent value or flat amount.
 * @return float Deposit amount, rounded to 2 decimals, clamped to [0, subtotal].
 */
function rbfw_calculate_deposit( $subtotal, $deposit_type, $deposit_value ) {
	$subtotal      = max( 0.0, (float) $subtotal );
	$deposit_value = (float) $deposit_value;

	if ( 'percent' === $deposit_type ) {
		$deposit_value = max( 0.0, min( 100.0, $deposit_value ) );
		$deposit       = $subtotal * $deposit_value / 100.0;
	} elseif ( 'flat' === $deposit_type ) {
		$deposit = $deposit_value;
	} else {
		// Unknown deposit type: no deposit.
		$deposit = 0.0;
	}

	$deposit = max( 0.0, min( $subtotal, $deposit ) );

	return round( $deposit, 2 );
}

/**
 * Validate a pickup/return date pair against min/max rental length.
 *
 * @param string $start_date Pickup date, 'Y-m-d'.
 * @param string $end_date   Return date, 'Y-m-d'.
 * @param int    $min_days   Minimum rental days (default 1).
 * @param int    $max_days   Maximum rental days; 0 means no limit (default 0).
 * @return array {
 *     @type bool   $valid   Whether the dates are valid.
 *     @type string $message Human-readable error message ('' when valid).
 *     @type int    $days    Rental days counted (0 when invalid).
 * }
 */
function rbfw_validate_dates( $start_date, $end_date, $min_days = 1, $max_days = 0 ) {
	$start = rbfw_parse_ymd( $start_date );
	$end   = rbfw_parse_ymd( $end_date );

	if ( false === $start || false === $end ) {
		return array(
			'valid'   => false,
			'message' => __( 'Please enter valid pickup and return dates.', 'rental-booking-for-woocommerce' ),
			'days'    => 0,
		);
	}

	$days = rbfw_count_rental_days( $start_date, $end_date );

	if ( false === $days || $days <= 0 ) {
		return array(
			'valid'   => false,
			'message' => __( 'Return date must be after the pickup date.', 'rental-booking-for-woocommerce' ),
			'days'    => 0,
		);
	}

	$min_days = (int) $min_days;
	$max_days = (int) $max_days;

	if ( $days < $min_days ) {
		return array(
			'valid'   => false,
			'message' => sprintf(
				/* translators: %d: minimum number of rental days. */
				__( 'Minimum rental period is %d day(s).', 'rental-booking-for-woocommerce' ),
				$min_days
			),
			'days'    => $days,
		);
	}

	if ( $max_days > 0 && $days > $max_days ) {
		return array(
			'valid'   => false,
			'message' => sprintf(
				/* translators: %d: maximum number of rental days. */
				__( 'Maximum rental period is %d day(s).', 'rental-booking-for-woocommerce' ),
				$max_days
			),
			'days'    => $days,
		);
	}

	return array(
		'valid'   => true,
		'message' => '',
		'days'    => $days,
	);
}
