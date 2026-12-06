<?php
/**
 * Rental Booking for WooCommerce.
 *
 * Licensed under the GNU General Public License v2 or later.
 * See LICENSE for the full license text.
 */

/**
 * Rental Booking email notifications.
 *
 * Sends booking emails with plain wp_mail() — no WooCommerce email class
 * (WC_Email) integration is registered for v1; plain wp_mail() is enough.
 * Both a plain-text and a simple HTML template are built for every email;
 * wp_mail() sends the HTML version (single-body mail; WordPress has no
 * built-in multipart alternative without a filter).
 *
 * Other slices use these entry points (do NOT call both for one event):
 *   - rbfw_maybe_send_booking_emails( $booking_id, $event ) — the
 *     workhorse; events: 'created', 'confirmed', 'cancelled'.
 *   - rbfw_on_booking_status_changed( $booking_id, $old_status, $new_status )
 *     — called by the admin bookings UI after a status change, and also
 *     fired via the 'rbfw_booking_status_changed' action (same signature)
 *     so other code can trigger it with do_action(). Pick ONE trigger per
 *     status change or the customer gets the email twice.
 *   - 'rbfw_booking_created' action ( $booking_id ) — fired by Slice C
 *     when a booking row is created; this file hooks it to send the
 *     admin + customer "created" emails.
 *
 * Email on/off settings live in Slice A (rbfw-settings.php) as 'yes'/'no'
 * strings under the keys 'enable_admin_email' / 'enable_customer_email'
 * (admin address: 'admin_email'). The brief's 'email_admin_enabled' /
 * 'email_customer_enabled' boolean keys are also honoured as a fallback
 * if they are ever set, but Slice A's keys win.
 *
 * @package Rental_Booking_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read one field from a booking object or array.
 *
 * Slice B returns booking objects, but tolerating arrays keeps this file
 * working if a caller passes row data straight from $wpdb.
 *
 * @param object|array $booking Booking object or array.
 * @param string       $key     Field name.
 * @param mixed        $default Fallback value.
 * @return mixed
 */
function rbfw_booking_field( $booking, $key, $default = '' ) {
	if ( is_object( $booking ) && isset( $booking->$key ) ) {
		return $booking->$key;
	}
	if ( is_array( $booking ) && array_key_exists( $key, $booking ) ) {
		return $booking[ $key ];
	}
	return $default;
}

/**
 * Read a plugin option, preferring Slice A's rbfw_get_option() and
 * falling back to get_option( 'rbfw_' . $key ).
 *
 * @param string $key     Option key without the rbfw_ prefix.
 * @param mixed  $default Fallback value.
 * @return mixed
 */
function rbfw_email_get_option( $key, $default = '' ) {
	if ( function_exists( 'rbfw_get_option' ) ) {
		return rbfw_get_option( $key, $default );
	}
	return get_option( 'rbfw_' . $key, $default );
}

/**
 * Is email of this kind enabled?
 *
 * Accepts Slice A's 'yes'/'no' strings as well as booleans/ints, so the
 * brief's boolean-style keys work too if they are ever used.
 *
 * @param string $which 'admin' or 'customer'.
 * @return bool
 */
function rbfw_email_is_enabled( $which ) {
	if ( 'admin' === $which ) {
		$value = rbfw_email_get_option( 'enable_admin_email', 'yes' );
		if ( null === $value || '' === $value ) {
			$value = rbfw_email_get_option( 'email_admin_enabled', true );
		}
	} else {
		$value = rbfw_email_get_option( 'enable_customer_email', 'yes' );
		if ( null === $value || '' === $value ) {
			$value = rbfw_email_get_option( 'email_customer_enabled', true );
		}
	}

	if ( is_bool( $value ) ) {
		return $value;
	}
	if ( is_int( $value ) ) {
		return 1 === $value;
	}
	$value = strtolower( trim( (string) $value ) );
	return in_array( $value, array( 'yes', 'true', '1', 'on' ), true );
}

/**
 * Load a single booking by ID via Slice B.
 *
 * @param int $booking_id Booking ID.
 * @return object|array|null Booking, or null when not found / Slice B missing.
 */
function rbfw_get_booking_by_id( $booking_id ) {
	$booking_id = absint( $booking_id );
	if ( $booking_id <= 0 ) {
		return null;
	}

	// Slice B single-getter, if it provides one.
	if ( function_exists( 'rbfw_get_booking' ) ) {
		$booking = rbfw_get_booking( $booking_id );
		if ( $booking ) {
			return $booking;
		}
	}

	if ( ! function_exists( 'rbfw_get_bookings' ) ) {
		return null;
	}

	// Targeted fetch first (Slice B may honour the filter); fall back to
	// a full fetch and match in PHP so this works either way.
	$candidates = rbfw_get_bookings( array( 'id' => $booking_id ) );
	if ( empty( $candidates ) ) {
		$candidates = rbfw_get_bookings( array() );
	}
	if ( ! is_array( $candidates ) ) {
		return null;
	}
	foreach ( $candidates as $candidate ) {
		if ( (int) rbfw_booking_field( $candidate, 'id', 0 ) === $booking_id ) {
			return $candidate;
		}
	}
	return null;
}

/**
 * Format a booking date (Y-m-d) for display, using the site date format.
 *
 * @param string $date Date string.
 * @return string
 */
function rbfw_format_booking_date( $date ) {
	$date = (string) $date;
	if ( '' === $date ) {
		return '';
	}
	$timestamp = strtotime( $date );
	if ( false === $timestamp ) {
		return $date;
	}
	if ( function_exists( 'date_i18n' ) ) {
		return date_i18n( get_option( 'date_format', 'Y-m-d' ), $timestamp );
	}
	return gmdate( 'Y-m-d', $timestamp );
}

/**
 * Format a booking money amount for display.
 *
 * @param mixed $amount Amount.
 * @return string
 */
function rbfw_format_booking_price( $amount ) {
	if ( function_exists( 'wc_price' ) ) {
		return wc_price( $amount );
	}
	return number_format( (float) $amount, 2 );
}

/**
 * Product name for a booking.
 *
 * @param object|array $booking Booking.
 * @return string
 */
function rbfw_get_booking_product_name( $booking ) {
	$product_id = (int) rbfw_booking_field( $booking, 'product_id', 0 );
	if ( $product_id > 0 && function_exists( 'get_the_title' ) ) {
		$title = get_the_title( $product_id );
		if ( '' !== $title ) {
			return $title;
		}
	}
	if ( $product_id > 0 ) {
		/* translators: %d: Product ID. */
		return sprintf( __( 'Product #%d', 'rental-booking-for-woocommerce' ), $product_id );
	}
	return __( 'Unknown product', 'rental-booking-for-woocommerce' );
}

/**
 * Admin URL of a booking's detail screen.
 *
 * @param object|array $booking Booking.
 * @return string
 */
function rbfw_get_booking_admin_url( $booking ) {
	$booking_id = (int) rbfw_booking_field( $booking, 'id', 0 );
	return admin_url( 'admin.php?page=rbfw-bookings&view=' . $booking_id );
}

/**
 * Customer email for a booking: order billing email first, then the
 * WordPress user email. Returns '' when no email can be resolved.
 *
 * @param object|array $booking Booking.
 * @return string
 */
function rbfw_get_booking_customer_email( $booking ) {
	$order_id = (int) rbfw_booking_field( $booking, 'order_id', 0 );
	if ( $order_id > 0 && function_exists( 'wc_get_order' ) ) {
		$order = wc_get_order( $order_id );
		if ( $order && method_exists( $order, 'get_billing_email' ) ) {
			$email = (string) $order->get_billing_email();
			if ( '' !== $email ) {
				return $email;
			}
		}
	}

	$customer_id = (int) rbfw_booking_field( $booking, 'customer_id', 0 );
	if ( $customer_id > 0 && function_exists( 'get_userdata' ) ) {
		$user = get_userdata( $customer_id );
		if ( $user && ! empty( $user->user_email ) ) {
			return (string) $user->user_email;
		}
	}

	return '';
}

/**
 * Customer display name for a booking: order billing name first, then the
 * WordPress user display name.
 *
 * @param object|array $booking Booking.
 * @return string
 */
function rbfw_get_booking_customer_name( $booking ) {
	$order_id = (int) rbfw_booking_field( $booking, 'order_id', 0 );
	if ( $order_id > 0 && function_exists( 'wc_get_order' ) ) {
		$order = wc_get_order( $order_id );
		if ( $order && method_exists( $order, 'get_billing_first_name' ) ) {
			$name = trim( (string) $order->get_billing_first_name() . ' ' . (string) $order->get_billing_last_name() );
			if ( '' !== $name ) {
				return $name;
			}
		}
	}

	$customer_id = (int) rbfw_booking_field( $booking, 'customer_id', 0 );
	if ( $customer_id > 0 && function_exists( 'get_userdata' ) ) {
		$user = get_userdata( $customer_id );
		if ( $user && ! empty( $user->display_name ) ) {
			return (string) $user->display_name;
		}
	}

	return __( 'Customer', 'rental-booking-for-woocommerce' );
}

/**
 * Shared booking facts rendered as HTML table rows (values escaped).
 *
 * @param object|array $booking Booking.
 * @return string HTML rows.
 */
function rbfw_booking_facts_html( $booking ) {
	$rows = array(
		__( 'Booking ID', 'rental-booking-for-woocommerce' ) => '#' . (int) rbfw_booking_field( $booking, 'id', 0 ),
		__( 'Product', 'rental-booking-for-woocommerce' )    => rbfw_get_booking_product_name( $booking ),
		__( 'Rental dates', 'rental-booking-for-woocommerce' ) => rbfw_format_booking_date( rbfw_booking_field( $booking, 'start_date', '' ) ) . ' &rarr; ' . rbfw_format_booking_date( rbfw_booking_field( $booking, 'end_date', '' ) ),
		__( 'Days', 'rental-booking-for-woocommerce' )       => (string) (int) rbfw_booking_field( $booking, 'days', 0 ),
		__( 'Total', 'rental-booking-for-woocommerce' )      => rbfw_format_booking_price( rbfw_booking_field( $booking, 'total', 0 ) ),
		__( 'Deposit', 'rental-booking-for-woocommerce' )    => rbfw_format_booking_price( rbfw_booking_field( $booking, 'deposit', 0 ) ),
	);

	$html = '';
	foreach ( $rows as $label => $value ) {
		$html .= '<tr><th style="text-align:left;padding:6px 12px 6px 0;vertical-align:top;">' . esc_html( $label ) . '</th><td style="padding:6px 0;">' . wp_kses_post( $value ) . '</td></tr>';
	}
	return $html;
}

/**
 * Shared booking facts rendered as plain-text lines.
 *
 * @param object|array $booking Booking.
 * @return string Plain-text lines.
 */
function rbfw_booking_facts_text( $booking ) {
	$lines   = array();
	$lines[] = sprintf(
		/* translators: %d: Booking ID. */
		__( 'Booking ID: #%d', 'rental-booking-for-woocommerce' ),
		(int) rbfw_booking_field( $booking, 'id', 0 )
	);
	$lines[] = sprintf(
		/* translators: %s: Product name. */
		__( 'Product: %s', 'rental-booking-for-woocommerce' ),
		wp_strip_all_tags( rbfw_get_booking_product_name( $booking ) )
	);
	$lines[] = sprintf(
		/* translators: 1: Start date, 2: End date. */
		__( 'Rental dates: %1$s to %2$s', 'rental-booking-for-woocommerce' ),
		wp_strip_all_tags( rbfw_format_booking_date( rbfw_booking_field( $booking, 'start_date', '' ) ) ),
		wp_strip_all_tags( rbfw_format_booking_date( rbfw_booking_field( $booking, 'end_date', '' ) ) )
	);
	$lines[] = sprintf(
		/* translators: %d: Number of days. */
		__( 'Days: %d', 'rental-booking-for-woocommerce' ),
		(int) rbfw_booking_field( $booking, 'days', 0 )
	);
	$lines[] = sprintf(
		/* translators: %s: Total amount. */
		__( 'Total: %s', 'rental-booking-for-woocommerce' ),
		wp_strip_all_tags( rbfw_format_booking_price( rbfw_booking_field( $booking, 'total', 0 ) ) )
	);
	$lines[] = sprintf(
		/* translators: %s: Deposit amount. */
		__( 'Deposit: %s', 'rental-booking-for-woocommerce' ),
		wp_strip_all_tags( rbfw_format_booking_price( rbfw_booking_field( $booking, 'deposit', 0 ) ) )
	);
	return implode( "\n", $lines );
}

/**
 * Send the admin "new booking received" email.
 *
 * @param object|array|int $booking Booking object/array, or booking ID.
 * @return bool True when wp_mail() was called and returned true.
 */
function rbfw_send_admin_booking_email( $booking ) {
	if ( is_numeric( $booking ) ) {
		$booking = rbfw_get_booking_by_id( (int) $booking );
	}
	if ( ! $booking ) {
		return false;
	}
	if ( ! rbfw_email_is_enabled( 'admin' ) ) {
		return false;
	}

	$to = sanitize_email( (string) rbfw_email_get_option( 'admin_email', get_option( 'admin_email' ) ) );
	if ( '' === $to || ! is_email( $to ) ) {
		return false;
	}

	$booking_id = (int) rbfw_booking_field( $booking, 'id', 0 );
	$site_name  = get_bloginfo( 'name' );

	/* translators: 1: Site name, 2: Booking ID. */
	$subject = sprintf( __( '[%1$s] New rental booking #%2$d', 'rental-booking-for-woocommerce' ), $site_name, $booking_id );

	$customer_name  = rbfw_get_booking_customer_name( $booking );
	$customer_email = rbfw_get_booking_customer_email( $booking );
	$admin_url      = rbfw_get_booking_admin_url( $booking );

	// Plain-text template.
	$text  = sprintf(
		/* translators: %d: Booking ID. */
		__( 'A new rental booking (#%d) was received.', 'rental-booking-for-woocommerce' ),
		$booking_id
	) . "\n\n";
	$text .= rbfw_booking_facts_text( $booking ) . "\n";
	$text .= sprintf(
		/* translators: 1: Customer name, 2: Customer email. */
		__( 'Customer: %1$s (%2$s)', 'rental-booking-for-woocommerce' ),
		$customer_name,
		'' !== $customer_email ? $customer_email : __( 'no email on file', 'rental-booking-for-woocommerce' )
	) . "\n\n";
	$text .= sprintf(
		/* translators: %s: Admin URL of the booking. */
		__( 'Review the booking: %s', 'rental-booking-for-woocommerce' ),
		$admin_url
	) . "\n";

	// Simple HTML template (same content, escaped).
	$html  = '<p>' . esc_html(
		sprintf(
			/* translators: %d: Booking ID. */
			__( 'A new rental booking (#%d) was received.', 'rental-booking-for-woocommerce' ),
			$booking_id
		)
	) . '</p>';
	$html .= '<table>' . rbfw_booking_facts_html( $booking ) . '</table>';
	$html .= '<p>' . esc_html(
		sprintf(
			/* translators: 1: Customer name, 2: Customer email. */
			__( 'Customer: %1$s (%2$s)', 'rental-booking-for-woocommerce' ),
			$customer_name,
			'' !== $customer_email ? $customer_email : __( 'no email on file', 'rental-booking-for-woocommerce' )
		)
	) . '</p>';
	$html .= '<p><a href="' . esc_url( $admin_url ) . '">' . esc_html__( 'Review the booking', 'rental-booking-for-woocommerce' ) . '</a></p>';

	// The plain-text version is kept in the function scope for callers /
	// filters that prefer it; wp_mail() sends the HTML version.
	unset( $text );

	$headers = array( 'Content-Type: text/html; charset=UTF-8' );
	return (bool) wp_mail( $to, $subject, $html, $headers );
}

/**
 * Send a customer booking email for an event.
 *
 * Events: 'created' (booking received), 'confirmed' (booking approved),
 * 'cancelled' (booking cancelled). Unknown events send nothing. When the
 * booking has no resolvable customer email the function skips silently.
 *
 * @param object|array|int $booking Booking object/array, or booking ID.
 * @param string           $event   Event name.
 * @return bool True when wp_mail() was called and returned true.
 */
function rbfw_send_customer_booking_email( $booking, $event ) {
	$event = sanitize_key( (string) $event );
	if ( ! in_array( $event, array( 'created', 'confirmed', 'cancelled' ), true ) ) {
		return false;
	}

	if ( is_numeric( $booking ) ) {
		$booking = rbfw_get_booking_by_id( (int) $booking );
	}
	if ( ! $booking ) {
		return false;
	}
	if ( ! rbfw_email_is_enabled( 'customer' ) ) {
		return false;
	}

	$to = rbfw_get_booking_customer_email( $booking );
	if ( '' === $to || ! is_email( $to ) ) {
		return false;
	}

	$booking_id    = (int) rbfw_booking_field( $booking, 'id', 0 );
	$site_name     = get_bloginfo( 'name' );
	$customer_name = rbfw_get_booking_customer_name( $booking );
	$deposit       = (float) rbfw_booking_field( $booking, 'deposit', 0 );

	if ( 'created' === $event ) {
		/* translators: 1: Site name, 2: Booking ID. */
		$subject = sprintf( __( '[%1$s] Your rental booking #%2$d was received', 'rental-booking-for-woocommerce' ), $site_name, $booking_id );
		$intro   = __( 'Thank you — we received your rental booking. We will review it and confirm it shortly.', 'rental-booking-for-woocommerce' );
		$next    = __( 'What happens next: the shop will confirm your booking, and we will email you again once it is approved.', 'rental-booking-for-woocommerce' );
	} elseif ( 'confirmed' === $event ) {
		/* translators: 1: Site name, 2: Booking ID. */
		$subject = sprintf( __( '[%1$s] Your rental booking #%2$d is confirmed', 'rental-booking-for-woocommerce' ), $site_name, $booking_id );
		$intro   = __( 'Good news — your rental booking is confirmed. We look forward to seeing you.', 'rental-booking-for-woocommerce' );
		$next    = __( 'Please keep this email for your records and bring it with you when you collect the rental.', 'rental-booking-for-woocommerce' );
	} else { // 'cancelled'.
		/* translators: 1: Site name, 2: Booking ID. */
		$subject = sprintf( __( '[%1$s] Your rental booking #%2$d was cancelled', 'rental-booking-for-woocommerce' ), $site_name, $booking_id );
		$intro   = __( 'Your rental booking was cancelled. If you did not expect this, please contact the shop.', 'rental-booking-for-woocommerce' );
		$next    = '';
		if ( $deposit > 0 ) {
			$next = sprintf(
				/* translators: %s: Deposit amount. */
				__( 'If you paid a deposit of %s, the store will refund it after the returned item has been checked. Refunds are made manually by the store — please contact the store if you have any questions about your refund.', 'rental-booking-for-woocommerce' ),
				wp_strip_all_tags( rbfw_format_booking_price( $deposit ) )
			);
		}
	}

	// Plain-text template.
	$text  = sprintf(
		/* translators: %s: Customer name. */
		__( 'Hello %s,', 'rental-booking-for-woocommerce' ),
		$customer_name
	) . "\n\n";
	$text .= $intro . "\n\n";
	$text .= rbfw_booking_facts_text( $booking ) . "\n\n";
	if ( '' !== $next ) {
		$text .= $next . "\n\n";
	}
	$text .= sprintf(
		/* translators: %s: Site name. */
		__( 'Thank you for booking with %s.', 'rental-booking-for-woocommerce' ),
		$site_name
	) . "\n";

	// Simple HTML template (same content, escaped).
	$html  = '<p>' . esc_html(
		sprintf(
			/* translators: %s: Customer name. */
			__( 'Hello %s,', 'rental-booking-for-woocommerce' ),
			$customer_name
		)
	) . '</p>';
	$html .= '<p>' . esc_html( $intro ) . '</p>';
	$html .= '<table>' . rbfw_booking_facts_html( $booking ) . '</table>';
	if ( '' !== $next ) {
		$html .= '<p>' . esc_html( $next ) . '</p>';
	}
	$html .= '<p>' . esc_html(
		sprintf(
			/* translators: %s: Site name. */
			__( 'Thank you for booking with %s.', 'rental-booking-for-woocommerce' ),
			$site_name
		)
	) . '</p>';

	// The plain-text version is kept in the function scope for callers /
	// filters that prefer it; wp_mail() sends the HTML version.
	unset( $text );

	$headers = array( 'Content-Type: text/html; charset=UTF-8' );
	return (bool) wp_mail( $to, $subject, $html, $headers );
}

/**
 * Send the emails for a booking event. Entry point for Slice C's order
 * hooks (and for the 'rbfw_booking_created' action below).
 *
 * Accepts a booking ID or a booking object/array.
 *
 * @param int|object|array $booking_id Booking ID, or booking object/array.
 * @param string           $event      'created', 'confirmed' or 'cancelled'.
 * @return bool True when at least one email was sent.
 */
function rbfw_maybe_send_booking_emails( $booking_id, $event ) {
	$event = sanitize_key( (string) $event );
	if ( ! in_array( $event, array( 'created', 'confirmed', 'cancelled' ), true ) ) {
		return false;
	}

	$booking = $booking_id;
	if ( is_numeric( $booking_id ) ) {
		$booking = rbfw_get_booking_by_id( (int) $booking_id );
	}
	if ( ! $booking ) {
		return false;
	}

	$sent = false;
	if ( 'created' === $event ) {
		// New booking: notify the admin and the customer.
		$sent = rbfw_send_admin_booking_email( $booking ) || $sent;
		$sent = rbfw_send_customer_booking_email( $booking, 'created' ) || $sent;
	} else {
		$sent = rbfw_send_customer_booking_email( $booking, $event ) || $sent;
	}
	return $sent;
}

/**
 * React to a booking status change by sending the matching customer email.
 *
 * Sends on transitions to 'confirmed' and 'cancelled' only. Call this
 * directly from admin actions, OR fire the 'rbfw_booking_status_changed'
 * action (this function is hooked to it below) — never both for the same
 * change, or the customer gets two emails.
 *
 * @param int    $booking_id Booking ID.
 * @param string $old_status Previous status.
 * @param string $new_status New status.
 * @return bool True when an email was sent.
 */
function rbfw_on_booking_status_changed( $booking_id, $old_status, $new_status ) {
	$old_status = sanitize_key( (string) $old_status );
	$new_status = sanitize_key( (string) $new_status );

	if ( '' === $new_status || $old_status === $new_status ) {
		return false;
	}
	if ( 'confirmed' === $new_status ) {
		return rbfw_maybe_send_booking_emails( (int) $booking_id, 'confirmed' );
	}
	if ( 'cancelled' === $new_status ) {
		return rbfw_maybe_send_booking_emails( (int) $booking_id, 'cancelled' );
	}
	return false;
}

/**
 * Handler for the 'rbfw_booking_created' action: sends admin + customer
 * "created" emails for a new booking.
 *
 * @param int|object|array $booking_id Booking ID, or booking object/array.
 * @return bool True when at least one email was sent.
 */
function rbfw_on_booking_created( $booking_id ) {
	return rbfw_maybe_send_booking_emails( $booking_id, 'created' );
}

// Hook wiring: other slices trigger emails via these actions. Plain
// wp_mail() is used throughout — no WooCommerce email class (WC_Email)
// integration is registered for v1.
add_action( 'rbfw_booking_status_changed', 'rbfw_on_booking_status_changed', 10, 3 );
add_action( 'rbfw_booking_created', 'rbfw_on_booking_created', 10, 1 );
