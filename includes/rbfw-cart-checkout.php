<?php
/**
 * Rental Booking for WooCommerce.
 *
 * Licensed under the GNU General Public License v2 or later.
 * See LICENSE for the full license text.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cart and checkout flow for Rental Booking products.
 *
 * - Date fields before the add-to-cart button (with nonce).
 * - Server-side validation on add-to-cart (dates, min/max, availability).
 * - Dates/days attached to the cart item; different dates = separate line.
 * - Line price = per-day price x days (via Slice B rbfw_calculate_price).
 * - Deposit: the customer pays the FULL rental price at checkout PLUS a
 *   refundable security deposit, added as a cart fee ("Rental deposit
 *   (refundable)") — once per unit rented. The deposit is refunded
 *   manually by the store after the item is returned; there is no
 *   automatic refund and no balance-later flow.
 * - Order item meta + booking row creation on checkout; booking released if
 *   the order is cancelled or fails. The 'rbfw_booking_created' action
 *   fires when a booking row is created (emails), and status changes
 *   (confirmed / cancelled) are routed through
 *   rbfw_on_booking_status_changed() exactly once per transition.
 *
 * Cart item data keys: rb_start_date, rb_end_date, rb_days, rbfw_unique_key.
 * Order item meta keys: _rbfw_start_date, _rbfw_end_date, _rbfw_days,
 * _rbfw_deposit, _rbfw_booking_id (plus human-readable "Rental start" /
 * "Rental end" / "Days" / "Deposit" display meta).
 */

/**
 * Render the start/end date fields before the add-to-cart button.
 */
function rbfw_render_booking_fields() {
	global $product;
	if ( ! $product || 'rental_booking' !== $product->get_type() ) {
		return;
	}
	echo rbfw_booking_fields_html( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup is escaped inside the helper.
}
add_action( 'woocommerce_before_add_to_cart_button', 'rbfw_render_booking_fields' );

/**
 * Validate rental dates when adding to the cart. Never trust JS: every check
 * runs again here server-side.
 *
 * @param bool $passed     Whether the add-to-cart request is valid so far.
 * @param int  $product_id Product ID.
 * @param int  $quantity   Quantity requested.
 * @return bool
 */
function rbfw_add_to_cart_validation( $passed, $product_id, $quantity ) {
	$product = wc_get_product( $product_id );
	if ( ! $product || 'rental_booking' !== $product->get_type() ) {
		return $passed;
	}

	if ( ! isset( $_POST['rbfw_add_to_cart_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['rbfw_add_to_cart_nonce'] ) ), 'rbfw_add_to_cart' ) ) {
		wc_add_notice( __( 'Security check failed. Please try again.', 'rental-booking-for-woocommerce' ), 'error' );
		return false;
	}

	$start = isset( $_POST['rb_start_date'] ) ? rbfw_c_parse_date( sanitize_text_field( wp_unslash( $_POST['rb_start_date'] ) ) ) : false;
	$end   = isset( $_POST['rb_end_date'] ) ? rbfw_c_parse_date( sanitize_text_field( wp_unslash( $_POST['rb_end_date'] ) ) ) : false;

	if ( ! $start || ! $end ) {
		wc_add_notice( __( 'Please choose a start and end date for your rental.', 'rental-booking-for-woocommerce' ), 'error' );
		return false;
	}

	$check = rbfw_c_validate_rental_dates( $product_id, $start, $end );
	if ( ! $check['valid'] ) {
		wc_add_notice( $check['message'], 'error' );
		return false;
	}

	if ( ! rbfw_c_is_available( $product_id, $start, $end ) ) {
		wc_add_notice( __( 'Those dates are not available. Please choose different dates.', 'rental-booking-for-woocommerce' ), 'error' );
		return false;
	}

	return $passed;
}
add_filter( 'woocommerce_add_to_cart_validation', 'rbfw_add_to_cart_validation', 10, 3 );

/**
 * Attach the rental dates to the cart item. The unique key keeps different
 * date ranges on separate cart lines.
 *
 * @param array $cart_item_data Cart item data.
 * @param int   $product_id     Product ID.
 * @param int   $variation_id   Variation ID (unused for rentals).
 * @return array
 */
function rbfw_add_cart_item_data( $cart_item_data, $product_id, $variation_id ) {
	$product = wc_get_product( $product_id );
	if ( ! $product || 'rental_booking' !== $product->get_type() ) {
		return $cart_item_data;
	}

	// Verify the booking-form nonce here too — do not rely only on the
	// validation filter having run first.
	if ( ! isset( $_POST['rbfw_add_to_cart_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['rbfw_add_to_cart_nonce'] ) ), 'rbfw_add_to_cart' ) ) {
		return $cart_item_data;
	}

	$start = isset( $_POST['rb_start_date'] ) ? rbfw_c_parse_date( sanitize_text_field( wp_unslash( $_POST['rb_start_date'] ) ) ) : false;
	$end   = isset( $_POST['rb_end_date'] ) ? rbfw_c_parse_date( sanitize_text_field( wp_unslash( $_POST['rb_end_date'] ) ) ) : false;

	if ( ! $start || ! $end ) {
		return $cart_item_data;
	}

	$check = rbfw_c_validate_rental_dates( $product_id, $start, $end );

	$cart_item_data['rb_start_date']   = $start;
	$cart_item_data['rb_end_date']     = $end;
	$cart_item_data['rb_days']         = $check['days'];
	$cart_item_data['rbfw_unique_key'] = md5( $product_id . '|' . $start . '|' . $end );

	return $cart_item_data;
}
add_filter( 'woocommerce_add_cart_item_data', 'rbfw_add_cart_item_data', 10, 3 );

/**
 * Show the rental dates and day count on cart / checkout line items.
 *
 * @param array $item_data Existing item data.
 * @param array $cart_item Cart item.
 * @return array
 */
function rbfw_get_item_data( $item_data, $cart_item ) {
	if ( empty( $cart_item['rb_start_date'] ) || empty( $cart_item['rb_end_date'] ) ) {
		return $item_data;
	}

	$date_format = get_option( 'date_format', 'Y-m-d' );
	$item_data[] = array(
		'key'   => __( 'Rental start', 'rental-booking-for-woocommerce' ),
		'value' => date_i18n( $date_format, strtotime( $cart_item['rb_start_date'] ) ),
	);
	$item_data[] = array(
		'key'   => __( 'Rental end', 'rental-booking-for-woocommerce' ),
		'value' => date_i18n( $date_format, strtotime( $cart_item['rb_end_date'] ) ),
	);
	$item_data[] = array(
		'key'   => __( 'Days', 'rental-booking-for-woocommerce' ),
		'value' => (string) (int) $cart_item['rb_days'],
	);

	return $item_data;
}
add_filter( 'woocommerce_get_item_data', 'rbfw_get_item_data', 10, 2 );

/**
 * Set the cart line price to the full rental total (per-day price x days).
 *
 * @param WC_Cart $cart Cart object.
 */
function rbfw_before_calculate_totals( $cart ) {
	if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
		return;
	}

	foreach ( $cart->get_cart() as $cart_item ) {
		if ( empty( $cart_item['rb_start_date'] ) || empty( $cart_item['rb_end_date'] ) || empty( $cart_item['rb_days'] ) ) {
			continue;
		}
		$calc = rbfw_c_get_rental_price( $cart_item['product_id'], (int) $cart_item['rb_days'], $cart_item['rb_start_date'] );
		$cart_item['data']->set_price( $calc['subtotal'] );
	}
}
add_action( 'woocommerce_before_calculate_totals', 'rbfw_before_calculate_totals', 10, 1 );

/**
 * Add the refundable deposit as a cart fee — in addition to the full rental
 * price (the rental total itself is already the line price), once per unit
 * rented (fee = deposit x quantity).
 *
 * @param WC_Cart $cart Cart object.
 */
function rbfw_cart_calculate_fees( $cart ) {
	if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
		return;
	}

	$rental_lines = array();
	foreach ( $cart->get_cart() as $cart_item ) {
		if ( empty( $cart_item['rb_start_date'] ) || empty( $cart_item['rb_days'] ) ) {
			continue;
		}
		$calc = rbfw_c_get_rental_price( $cart_item['product_id'], (int) $cart_item['rb_days'], $cart_item['rb_start_date'] );
		if ( $calc['deposit'] > 0 ) {
			$rental_lines[] = array(
				'name'     => $cart_item['data']->get_name(),
				'deposit'  => $calc['deposit'] * max( 1, (int) $cart_item['quantity'] ),
				'quantity' => max( 1, (int) $cart_item['quantity'] ),
			);
		}
	}

	if ( empty( $rental_lines ) ) {
		return;
	}

	if ( 1 === count( $rental_lines ) ) {
		$cart->add_fee( __( 'Rental deposit (refundable)', 'rental-booking-for-woocommerce' ), $rental_lines[0]['deposit'] );
		return;
	}

	// Several rental lines: one fee per line so each stays itemised. The
	// product name is appended only to keep the fee keys distinct.
	foreach ( $rental_lines as $line ) {
		$cart->add_fee(
			sprintf(
				/* translators: %s: product name. */
				__( 'Rental deposit (refundable) — %s', 'rental-booking-for-woocommerce' ),
				$line['name']
			),
			$line['deposit']
		);
	}
}
add_action( 'woocommerce_cart_calculate_fees', 'rbfw_cart_calculate_fees', 10, 1 );

/**
 * Re-check availability at checkout (race guard: another order may have
 * taken the dates between add-to-cart and checkout).
 *
 * @param array    $data   Posted checkout data.
 * @param WP_Error $errors Checkout errors object.
 */
function rbfw_checkout_recheck_availability( $data, $errors ) {
	if ( ! WC()->cart ) {
		return;
	}
	foreach ( WC()->cart->get_cart() as $cart_item ) {
		if ( empty( $cart_item['rb_start_date'] ) || empty( $cart_item['rb_end_date'] ) ) {
			continue;
		}
		if ( ! rbfw_c_is_available( $cart_item['product_id'], $cart_item['rb_start_date'], $cart_item['rb_end_date'] ) ) {
			$errors->add(
				'rbfw_unavailable',
				sprintf(
					/* translators: %s: product name. */
					__( '"%s" is no longer available for the selected dates. Please choose different dates.', 'rental-booking-for-woocommerce' ),
					$cart_item['data']->get_name()
				)
			);
		}
	}
}
add_action( 'woocommerce_after_checkout_validation', 'rbfw_checkout_recheck_availability', 10, 2 );

/**
 * Add rental meta to the order line item and create the booking row.
 *
 * @param WC_Order_Item_Product $item          Order line item.
 * @param string                $cart_item_key Cart item key.
 * @param array                 $values        Cart item data.
 * @param WC_Order              $order         Order object.
 */
function rbfw_create_order_line_item( $item, $cart_item_key, $values, $order ) {
	if ( empty( $values['rb_start_date'] ) || empty( $values['rb_end_date'] ) ) {
		return;
	}

	$product_id = $values['product_id'];
	$days       = (int) $values['rb_days'];
	$calc       = rbfw_c_get_rental_price( $product_id, $days, $values['rb_start_date'] );
	// The rental price and deposit are per unit; the line quantity
	// multiplies both (the cart fee already charges deposit x quantity),
	// so the stored totals below are quantity-multiplied too.
	$quantity      = max( 1, (int) $item->get_quantity() );
	$rental_total  = round( $calc['subtotal'] * $quantity, 2 );
	$deposit_total = round( $calc['deposit'] * $quantity, 2 );
	$date_format = get_option( 'date_format', 'Y-m-d' );

	// Human-readable display meta.
	$item->add_meta_data( __( 'Rental start', 'rental-booking-for-woocommerce' ), date_i18n( $date_format, strtotime( $values['rb_start_date'] ) ), true );
	$item->add_meta_data( __( 'Rental end', 'rental-booking-for-woocommerce' ), date_i18n( $date_format, strtotime( $values['rb_end_date'] ) ), true );
	$item->add_meta_data( __( 'Days', 'rental-booking-for-woocommerce' ), $days, true );
	if ( $deposit_total > 0 ) {
		$item->add_meta_data( __( 'Deposit', 'rental-booking-for-woocommerce' ), wc_price( $deposit_total ), true );
	}

	// Machine-readable meta (hidden from display by the underscore prefix).
	$item->add_meta_data( '_rbfw_start_date', $values['rb_start_date'], true );
	$item->add_meta_data( '_rbfw_end_date', $values['rb_end_date'], true );
	$item->add_meta_data( '_rbfw_days', $days, true );
	$item->add_meta_data( '_rbfw_deposit', $deposit_total, true );

	// Create the booking row (Slice B). Status 'pending' until paid.
	// Note: rbfw_create_booking() takes a single $data array; the order
	// item has no ID yet at this point, so order_item_id is passed only
	// when one already exists.
	if ( function_exists( 'rbfw_create_booking' ) ) {
		$booking_data = array(
			'product_id'  => $product_id,
			'start_date'  => $values['rb_start_date'],
			'end_date'    => $values['rb_end_date'],
			'order_id'    => $order->get_id(),
			'customer_id' => $order->get_customer_id(),
			'days'        => $days,
			'total'       => $rental_total,
			'deposit'     => $deposit_total,
			'status'      => 'pending',
		);
		if ( $item->get_id() ) {
			$booking_data['order_item_id'] = $item->get_id();
		}
		$booking_id = rbfw_create_booking( $booking_data );
		if ( $booking_id ) {
			$item->add_meta_data( '_rbfw_booking_id', $booking_id, true );
			// Fire the "created" emails (admin + customer) via Slice D.
			do_action( 'rbfw_booking_created', $booking_id );
		}
	}
}
add_action( 'woocommerce_checkout_create_order_line_item', 'rbfw_create_order_line_item', 10, 4 );

/**
 * Read a booking's current status, for transition guards.
 *
 * @param int $booking_id Booking ID.
 * @return string Status slug, or '' when it cannot be read.
 */
function rbfw_checkout_booking_status( $booking_id ) {
	$booking = null;
	if ( function_exists( 'rbfw_get_booking_by_id' ) ) {
		$booking = rbfw_get_booking_by_id( $booking_id );
	} elseif ( function_exists( 'rbfw_get_bookings' ) ) {
		$candidates = rbfw_get_bookings( array( 'id' => (int) $booking_id ) );
		foreach ( (array) $candidates as $candidate ) {
			if ( is_object( $candidate ) && isset( $candidate->id ) && (int) $candidate->id === (int) $booking_id ) {
				$booking = $candidate;
				break;
			}
			if ( is_array( $candidate ) && isset( $candidate['id'] ) && (int) $candidate['id'] === (int) $booking_id ) {
				$booking = $candidate;
				break;
			}
		}
	}
	if ( ! $booking ) {
		return '';
	}
	if ( is_object( $booking ) && isset( $booking->status ) ) {
		return sanitize_key( (string) $booking->status );
	}
	if ( is_array( $booking ) && isset( $booking['status'] ) ) {
		return sanitize_key( (string) $booking['status'] );
	}
	return '';
}

/**
 * Move a booking to a new status exactly once: only from an allowed
 * previous status, and the matching email is sent (via
 * rbfw_on_booking_status_changed()) only when the transition actually
 * happened — so a customer never gets two emails for one event, even
 * when several order hooks fire for the same order (e.g. payment_complete
 * AND order_status_processing).
 *
 * @param int    $booking_id     Booking ID.
 * @param string $new_status     Target status.
 * @param array  $from_statuses  Previous statuses the transition is allowed from.
 * @return bool True when the status was changed.
 */
function rbfw_transition_booking_status_once( $booking_id, $new_status, $from_statuses ) {
	$booking_id = (int) $booking_id;
	if ( $booking_id <= 0 || ! function_exists( 'rbfw_update_booking_status' ) ) {
		return false;
	}

	$old_status = rbfw_checkout_booking_status( $booking_id );
	if ( '' !== $old_status && ! in_array( $old_status, (array) $from_statuses, true ) ) {
		return false;
	}

	$updated = rbfw_update_booking_status( $booking_id, $new_status );
	if ( ! $updated ) {
		return false;
	}

	if ( function_exists( 'rbfw_on_booking_status_changed' ) ) {
		rbfw_on_booking_status_changed( $booking_id, $old_status, $new_status );
	}
	return true;
}

/**
 * Mark an order's bookings confirmed once payment completes.
 *
 * Hooked to woocommerce_payment_complete AND to the processing / on-hold
 * order-status hooks, so BACS / manual-payment orders (which never fire
 * payment_complete) confirm their bookings instead of sitting pending
 * forever. Only pending → confirmed transitions happen, so the confirm
 * email is sent exactly once even when several of these hooks fire for
 * the same order.
 *
 * @param int $order_id Order ID.
 */
function rbfw_confirm_order_bookings( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}
	foreach ( $order->get_items() as $item ) {
		$booking_id = $item->get_meta( '_rbfw_booking_id', true );
		if ( ! $booking_id ) {
			continue;
		}
		rbfw_transition_booking_status_once( (int) $booking_id, 'confirmed', array( 'pending' ) );
	}
}
add_action( 'woocommerce_payment_complete', 'rbfw_confirm_order_bookings' );
add_action( 'woocommerce_order_status_processing', 'rbfw_confirm_order_bookings' );
add_action( 'woocommerce_order_status_on-hold', 'rbfw_confirm_order_bookings' );

/**
 * Release (cancel) bookings when the order is cancelled or fails.
 *
 * Only non-terminal bookings move to 'cancelled', and the cancellation
 * email is sent exactly once via rbfw_on_booking_status_changed().
 *
 * @param int $order_id Order ID.
 */
function rbfw_release_booking( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}
	foreach ( $order->get_items() as $item ) {
		$booking_id = $item->get_meta( '_rbfw_booking_id', true );
		if ( ! $booking_id ) {
			continue;
		}
		rbfw_transition_booking_status_once(
			(int) $booking_id,
			'cancelled',
			array( 'pending', 'confirmed', 'paid', 'processing' )
		);
	}
}
add_action( 'woocommerce_order_status_cancelled', 'rbfw_release_booking' );
add_action( 'woocommerce_order_status_failed', 'rbfw_release_booking' );

/**
 * Rental products must be booked from their own page (dates are required),
 * so shop/archive "Add to cart" buttons link to the product page instead.
 *
 * @param string     $link    Add-to-cart link HTML.
 * @param WC_Product $product Product object.
 * @return string
 */
function rbfw_loop_add_to_cart_link( $link, $product ) {
	if ( 'rental_booking' === $product->get_type() ) {
		return sprintf(
			'<a href="%s" class="button">%s</a>',
			esc_url( $product->get_permalink() ),
			esc_html__( 'Select dates', 'rental-booking-for-woocommerce' )
		);
	}
	return $link;
}
add_filter( 'woocommerce_loop_add_to_cart_link', 'rbfw_loop_add_to_cart_link', 10, 2 );
