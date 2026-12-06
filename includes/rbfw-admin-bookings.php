<?php
/**
 * Rental Booking for WooCommerce.
 *
 * Licensed under the GNU General Public License v2 or later.
 * See LICENSE for the full license text.
 */

/**
 * Rental Bookings admin UI.
 *
 * WooCommerce > Rental Bookings: list table (WP_List_Table) with status /
 * product / date-range filters, pagination, bulk approve/cancel, row
 * actions, and a booking detail screen. Every action verifies a nonce and
 * the manage_woocommerce capability before touching a booking; status
 * changes go through Slice B's rbfw_update_booking_status() and then
 * trigger the matching email via rbfw_on_booking_status_changed()
 * (Slice D, rbfw-emails.php). Approving a booking re-checks availability
 * first, so a booking whose dates were taken meanwhile is refused rather
 * than double-booked; cancelling from admin leaves a note on the linked
 * order but never changes the order or issues a refund automatically.
 *
 * @package Rental_Booking_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Menu slug of the bookings screen.
 */
define( 'RBFW_BOOKINGS_MENU_SLUG', 'rbfw-bookings' );

/**
 * Booking statuses recognised by the UI (allowlist for filters + actions).
 *
 * @return string[]
 */
function rbfw_admin_booking_statuses() {
	return array( 'pending', 'confirmed', 'paid', 'cancelled', 'refunded', 'completed' );
}

/**
 * Read one field from a booking object or array.
 *
 * @param object|array $booking Booking object or array.
 * @param string       $key     Field name.
 * @param mixed        $default Fallback value.
 * @return mixed
 */
function rbfw_admin_booking_field( $booking, $key, $default = '' ) {
	if ( is_object( $booking ) && isset( $booking->$key ) ) {
		return $booking->$key;
	}
	if ( is_array( $booking ) && array_key_exists( $key, $booking ) ) {
		return $booking[ $key ];
	}
	return $default;
}

/**
 * Format a booking date (Y-m-d) using the site date format.
 *
 * @param string $date Date string.
 * @return string
 */
function rbfw_admin_format_date( $date ) {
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
 * Format a booking money amount.
 *
 * @param mixed $amount Amount.
 * @return string
 */
function rbfw_admin_format_price( $amount ) {
	if ( function_exists( 'wc_price' ) ) {
		return wc_price( $amount );
	}
	return number_format( (float) $amount, 2 );
}

/**
 * Validate a Y-m-d date string.
 *
 * @param string $date Candidate date.
 * @return bool
 */
function rbfw_admin_valid_date( $date ) {
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ) {
		return false;
	}
	$timestamp = strtotime( $date );
	return false !== $timestamp && gmdate( 'Y-m-d', $timestamp ) === $date;
}

/**
 * Human label for a booking status.
 *
 * @param string $status Status slug.
 * @return string
 */
function rbfw_admin_status_label( $status ) {
	$labels = array(
		'pending'   => __( 'Pending', 'rental-booking-for-woocommerce' ),
		'confirmed' => __( 'Confirmed', 'rental-booking-for-woocommerce' ),
		'paid'      => __( 'Paid', 'rental-booking-for-woocommerce' ),
		'cancelled' => __( 'Cancelled', 'rental-booking-for-woocommerce' ),
		'refunded'  => __( 'Refunded', 'rental-booking-for-woocommerce' ),
		'completed' => __( 'Completed', 'rental-booking-for-woocommerce' ),
	);
	return isset( $labels[ $status ] ) ? $labels[ $status ] : ucfirst( (string) $status );
}

/**
 * URL of the booking detail screen.
 *
 * @param int $booking_id Booking ID.
 * @return string
 */
function rbfw_admin_booking_url( $booking_id ) {
	return admin_url( 'admin.php?page=' . RBFW_BOOKINGS_MENU_SLUG . '&view=' . absint( $booking_id ) );
}

/**
 * URL of the bookings list screen, optionally with a notice flag.
 *
 * @param string $notice Notice key ('' for none).
 * @return string
 */
function rbfw_admin_bookings_url( $notice = '' ) {
	$url = admin_url( 'admin.php?page=' . RBFW_BOOKINGS_MENU_SLUG );
	if ( '' !== $notice ) {
		$url = add_query_arg( 'rbfw_notice', sanitize_key( $notice ), $url );
	}
	return $url;
}

/**
 * Fetch bookings for the list, applying the current filters in PHP so the
 * result is correct even if Slice B ignores the filter arguments.
 *
 * @param array $filters Sanitized filters: status, product_id, date_from, date_to.
 * @return array Booking objects/arrays (unsorted, unpaged).
 */
function rbfw_admin_fetch_bookings( $filters ) {
	if ( ! function_exists( 'rbfw_get_bookings' ) ) {
		return array();
	}

	// Pass the filters through too, so Slice B can narrow the query when
	// it supports them; the PHP filtering below is the safety net.
	$bookings = rbfw_get_bookings(
		array(
			'status'     => $filters['status'],
			'product_id' => $filters['product_id'],
			'date_from'  => $filters['date_from'],
			'date_to'    => $filters['date_to'],
		)
	);
	if ( ! is_array( $bookings ) ) {
		return array();
	}

	$filtered = array();
	foreach ( $bookings as $booking ) {
		$status     = sanitize_key( (string) rbfw_admin_booking_field( $booking, 'status', '' ) );
		$product_id = (int) rbfw_admin_booking_field( $booking, 'product_id', 0 );
		$start_date = (string) rbfw_admin_booking_field( $booking, 'start_date', '' );

		if ( '' !== $filters['status'] && $status !== $filters['status'] ) {
			continue;
		}
		if ( $filters['product_id'] > 0 && $product_id !== $filters['product_id'] ) {
			continue;
		}
		// Date range matches on the rental start date.
		if ( '' !== $filters['date_from'] && $start_date < $filters['date_from'] ) {
			continue;
		}
		if ( '' !== $filters['date_to'] && $start_date > $filters['date_to'] ) {
			continue;
		}
		$filtered[] = $booking;
	}
	return $filtered;
}

/**
 * Read + sanitize the list filters from the request.
 *
 * @return array Filters: status, product_id, date_from, date_to.
 */
function rbfw_admin_read_filters() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters.
	$status = isset( $_GET['rbfw_status'] ) ? sanitize_key( wp_unslash( $_GET['rbfw_status'] ) ) : '';
	if ( '' !== $status && ! in_array( $status, rbfw_admin_booking_statuses(), true ) ) {
		$status = '';
	}

	$product_id = isset( $_GET['rbfw_product_id'] ) ? absint( $_GET['rbfw_product_id'] ) : 0;

	$date_from = isset( $_GET['rbfw_date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['rbfw_date_from'] ) ) : '';
	if ( '' !== $date_from && ! rbfw_admin_valid_date( $date_from ) ) {
		$date_from = '';
	}

	$date_to = isset( $_GET['rbfw_date_to'] ) ? sanitize_text_field( wp_unslash( $_GET['rbfw_date_to'] ) ) : '';
	if ( '' !== $date_to && ! rbfw_admin_valid_date( $date_to ) ) {
		$date_to = '';
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	return array(
		'status'     => $status,
		'product_id' => $product_id,
		'date_from'  => $date_from,
		'date_to'    => $date_to,
	);
}

/**
 * Change a booking's status via Slice B and trigger the matching email.
 *
 * Approving ('confirmed') re-checks availability first: if another
 * confirmed/paid/processing booking now overlaps this booking's dates,
 * the approval is REFUSED (status left unchanged) and the global
 * $rbfw_admin_status_error is set to 'unavailable' so the caller can
 * show the right admin notice. The booking's own row is excluded from
 * the check so it can never block itself.
 *
 * Cancelling adds a note to the linked WooCommerce order (if any) stating
 * the booking was cancelled; the order status and any payment are NOT
 * changed automatically, and no refund is issued.
 *
 * @param int    $booking_id Booking ID.
 * @param string $new_status New status (allowlisted).
 * @return bool True when the status was changed.
 */
function rbfw_admin_change_booking_status( $booking_id, $new_status ) {
	$booking_id = absint( $booking_id );
	$new_status = sanitize_key( (string) $new_status );
	if ( $booking_id <= 0 || ! in_array( $new_status, rbfw_admin_booking_statuses(), true ) ) {
		return false;
	}
	if ( ! function_exists( 'rbfw_update_booking_status' ) ) {
		return false;
	}

	$booking    = null;
	$old_status = '';
	if ( function_exists( 'rbfw_get_booking_by_id' ) ) {
		$booking = rbfw_get_booking_by_id( $booking_id );
		if ( $booking ) {
			$old_status = sanitize_key( (string) rbfw_admin_booking_field( $booking, 'status', '' ) );
		}
	}

	// Approving re-checks availability (excluding this booking itself).
	if ( 'confirmed' === $new_status && $booking && function_exists( 'rbfw_is_available' ) ) {
		$product_id = (int) rbfw_admin_booking_field( $booking, 'product_id', 0 );
		$start_date = (string) rbfw_admin_booking_field( $booking, 'start_date', '' );
		$end_date   = (string) rbfw_admin_booking_field( $booking, 'end_date', '' );
		if ( ! rbfw_is_available( $product_id, $start_date, $end_date, 0, $booking_id ) ) {
			$GLOBALS['rbfw_admin_status_error'] = 'unavailable';
			return false;
		}
	}

	$updated = rbfw_update_booking_status( $booking_id, $new_status );
	if ( ! $updated ) {
		return false;
	}

	// Cancelling from admin leaves a note on the linked order (no status
	// change, no automatic refund).
	if ( 'cancelled' === $new_status && $booking && function_exists( 'wc_get_order' ) ) {
		$order_id = (int) rbfw_admin_booking_field( $booking, 'order_id', 0 );
		if ( $order_id > 0 ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$order->add_order_note(
					sprintf(
						/* translators: %d: Booking ID. */
						__( 'Rental booking #%d was cancelled from WooCommerce > Rental Bookings. The order status and any payment were not changed automatically.', 'rental-booking-for-woocommerce' ),
						$booking_id
					)
				);
			}
		}
	}

	// Notify the customer (confirmed/cancelled). Call the function
	// directly — do NOT also fire the 'rbfw_booking_status_changed' action
	// here, or the customer gets the email twice.
	if ( function_exists( 'rbfw_on_booking_status_changed' ) ) {
		rbfw_on_booking_status_changed( $booking_id, $old_status, $new_status );
	}

	return true;
}

/**
 * Bookings list table.
 */
class RBFW_Bookings_List_Table extends WP_List_Table {

	/**
	 * Whether Slice B's data layer is available.
	 *
	 * @var bool
	 */
	public $has_data_layer = true;

	/**
	 * Current filters (for the filter bar, rendered by the page callback).
	 *
	 * @var array
	 */
	public $filters = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'rbfw_booking',
				'plural'   => 'rbfw_bookings',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'cb'       => '<input type="checkbox" />',
			'id'       => __( 'Booking ID', 'rental-booking-for-woocommerce' ),
			'product'  => __( 'Product', 'rental-booking-for-woocommerce' ),
			'customer' => __( 'Customer', 'rental-booking-for-woocommerce' ),
			'dates'    => __( 'Rental dates', 'rental-booking-for-woocommerce' ),
			'days'     => __( 'Days', 'rental-booking-for-woocommerce' ),
			'total'    => __( 'Total', 'rental-booking-for-woocommerce' ),
			'deposit'  => __( 'Deposit', 'rental-booking-for-woocommerce' ),
			'status'   => __( 'Status', 'rental-booking-for-woocommerce' ),
			'created'  => __( 'Created', 'rental-booking-for-woocommerce' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array
	 */
	public function get_sortable_columns() {
		return array(
			'id'      => array( 'id', false ),
			'total'   => array( 'total', false ),
			'created' => array( 'created_at', false ),
		);
	}

	/**
	 * Bulk actions.
	 *
	 * @return array
	 */
	public function get_bulk_actions() {
		return array(
			'approve' => __( 'Approve', 'rental-booking-for-woocommerce' ),
			'cancel'  => __( 'Cancel', 'rental-booking-for-woocommerce' ),
		);
	}

	/**
	 * Checkbox column.
	 *
	 * @param object|array $booking Booking.
	 * @return string
	 */
	public function column_cb( $booking ) {
		return sprintf(
			'<input type="checkbox" name="booking[]" value="%d" />',
			(int) rbfw_admin_booking_field( $booking, 'id', 0 )
		);
	}

	/**
	 * Booking ID column, with row actions.
	 *
	 * @param object|array $booking Booking.
	 * @return string
	 */
	public function column_id( $booking ) {
		$booking_id = (int) rbfw_admin_booking_field( $booking, 'id', 0 );
		$status     = sanitize_key( (string) rbfw_admin_booking_field( $booking, 'status', '' ) );

		$title = sprintf(
			'<strong><a href="%s">#%d</a></strong>',
			esc_url( rbfw_admin_booking_url( $booking_id ) ),
			$booking_id
		);

		$actions = array(
			'view' => sprintf(
				'<a href="%s">%s</a>',
				esc_url( rbfw_admin_booking_url( $booking_id ) ),
				esc_html__( 'View', 'rental-booking-for-woocommerce' )
			),
		);

		if ( 'pending' === $status ) {
			$actions['approve'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url(
					wp_nonce_url(
						add_query_arg(
							array(
								'page'       => RBFW_BOOKINGS_MENU_SLUG,
								'action'     => 'approve',
								'booking_id' => $booking_id,
							),
							admin_url( 'admin.php' )
						),
						'rbfw_booking_action'
					)
				),
				esc_html__( 'Approve', 'rental-booking-for-woocommerce' )
			);
		}

		if ( ! in_array( $status, array( 'cancelled', 'refunded', 'completed' ), true ) ) {
			$actions['cancel'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url(
					wp_nonce_url(
						add_query_arg(
							array(
								'page'       => RBFW_BOOKINGS_MENU_SLUG,
								'action'     => 'cancel',
								'booking_id' => $booking_id,
							),
							admin_url( 'admin.php' )
						),
						'rbfw_booking_action'
					)
				),
				esc_html__( 'Cancel', 'rental-booking-for-woocommerce' )
			);
		}

		return $title . $this->row_actions( $actions );
	}

	/**
	 * Product column, linked to the product edit screen.
	 *
	 * @param object|array $booking Booking.
	 * @return string
	 */
	public function column_product( $booking ) {
		$product_id = (int) rbfw_admin_booking_field( $booking, 'product_id', 0 );
		if ( $product_id <= 0 ) {
			return '&mdash;';
		}
		$title = function_exists( 'get_the_title' ) ? get_the_title( $product_id ) : '';
		if ( '' === $title ) {
			/* translators: %d: Product ID. */
			$title = sprintf( __( 'Product #%d', 'rental-booking-for-woocommerce' ), $product_id );
		}
		return sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'post.php?post=' . $product_id . '&action=edit' ) ),
			esc_html( $title )
		);
	}

	/**
	 * Customer column: name/email from the order or user, else the ID.
	 *
	 * @param object|array $booking Booking.
	 * @return string
	 */
	public function column_customer( $booking ) {
		$name  = '';
		$email = '';

		if ( function_exists( 'rbfw_get_booking_customer_name' ) ) {
			$name = rbfw_get_booking_customer_name( $booking );
		}
		if ( function_exists( 'rbfw_get_booking_customer_email' ) ) {
			$email = rbfw_get_booking_customer_email( $booking );
		}

		$customer_id = (int) rbfw_admin_booking_field( $booking, 'customer_id', 0 );
		if ( '' === $name && $customer_id > 0 ) {
			/* translators: %d: Customer ID. */
			$name = sprintf( __( 'Customer #%d', 'rental-booking-for-woocommerce' ), $customer_id );
		}
		if ( '' === $name ) {
			return esc_html__( 'Guest', 'rental-booking-for-woocommerce' );
		}

		$out = esc_html( $name );
		if ( '' !== $email ) {
			$out .= '<br /><span class="rbfw-customer-email">' . esc_html( $email ) . '</span>';
		}
		return $out;
	}

	/**
	 * Rental dates column.
	 *
	 * @param object|array $booking Booking.
	 * @return string
	 */
	public function column_dates( $booking ) {
		$start = rbfw_admin_format_date( rbfw_admin_booking_field( $booking, 'start_date', '' ) );
		$end   = rbfw_admin_format_date( rbfw_admin_booking_field( $booking, 'end_date', '' ) );
		if ( '' === $start && '' === $end ) {
			return '&mdash;';
		}
		return esc_html( $start ) . ' &rarr; ' . esc_html( $end );
	}

	/**
	 * Status column, rendered as a coloured pill.
	 *
	 * @param object|array $booking Booking.
	 * @return string
	 */
	public function column_status( $booking ) {
		$status = sanitize_key( (string) rbfw_admin_booking_field( $booking, 'status', '' ) );
		return sprintf(
			'<span class="rbfw-status rbfw-status-%s">%s</span>',
			esc_attr( $status ),
			esc_html( rbfw_admin_status_label( $status ) )
		);
	}

	/**
	 * Created column.
	 *
	 * @param object|array $booking Booking.
	 * @return string
	 */
	public function column_created( $booking ) {
		$created = (string) rbfw_admin_booking_field( $booking, 'created_at', '' );
		if ( '' === $created ) {
			return '&mdash;';
		}
		$timestamp = strtotime( $created );
		if ( false === $timestamp ) {
			return esc_html( $created );
		}
		if ( function_exists( 'date_i18n' ) ) {
			return esc_html( date_i18n( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ), $timestamp ) );
		}
		return esc_html( gmdate( 'Y-m-d H:i', $timestamp ) );
	}

	/**
	 * Default column handler (days, total, deposit).
	 *
	 * @param object|array $booking     Booking.
	 * @param string       $column_name Column key.
	 * @return string
	 */
	public function column_default( $booking, $column_name ) {
		switch ( $column_name ) {
			case 'days':
				return esc_html( (string) (int) rbfw_admin_booking_field( $booking, 'days', 0 ) );
			case 'total':
				return esc_html( wp_strip_all_tags( rbfw_admin_format_price( rbfw_admin_booking_field( $booking, 'total', 0 ) ) ) );
			case 'deposit':
				return esc_html( wp_strip_all_tags( rbfw_admin_format_price( rbfw_admin_booking_field( $booking, 'deposit', 0 ) ) ) );
			default:
				return '';
		}
	}

	/**
	 * Message shown when there are no bookings.
	 */
	public function no_items() {
		if ( ! $this->has_data_layer ) {
			esc_html_e( 'The bookings data layer is not loaded yet. Please make sure the plugin files are complete.', 'rental-booking-for-woocommerce' );
			return;
		}
		esc_html_e( 'No bookings found.', 'rental-booking-for-woocommerce' );
	}

	/**
	 * Prepare the items: fetch, filter, sort, paginate (20 per page).
	 */
	public function prepare_items() {
		$this->has_data_layer = function_exists( 'rbfw_get_bookings' );
		$this->filters        = rbfw_admin_read_filters();

		$per_page     = 20;
		$current_page = $this->get_pagenum();

		$bookings = rbfw_admin_fetch_bookings( $this->filters );

		// Sort in PHP (independent of Slice B's sort support).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list sorting.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created_at';
		$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$allowed_orderby = array( 'id', 'total', 'created_at', 'start_date' );
		if ( ! in_array( $orderby, $allowed_orderby, true ) ) {
			$orderby = 'created_at';
		}
		if ( ! in_array( $order, array( 'asc', 'desc' ), true ) ) {
			$order = 'desc';
		}

		usort(
			$bookings,
			function ( $a, $b ) use ( $orderby, $order ) {
				$val_a = rbfw_admin_booking_field( $a, $orderby, '' );
				$val_b = rbfw_admin_booking_field( $b, $orderby, '' );
				if ( is_numeric( $val_a ) && is_numeric( $val_b ) ) {
					$cmp = (float) $val_a <=> (float) $val_b;
				} else {
					$cmp = strcmp( (string) $val_a, (string) $val_b );
				}
				return 'asc' === $order ? $cmp : -$cmp;
			}
		);

		$total_items = count( $bookings );
		$total_pages = $total_items > 0 ? (int) ceil( $total_items / $per_page ) : 0;
		if ( $current_page > $total_pages && $total_pages > 0 ) {
			$current_page = $total_pages;
		}

		$this->items = array_slice( $bookings, ( $current_page - 1 ) * $per_page, $per_page );

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

		$this->set_pagination_args(
			array(
				'total_items' => $total_items,
				'per_page'    => $per_page,
				'total_pages' => $total_pages,
			)
		);
	}
}

/**
 * Handle single + bulk booking actions. Runs on the page's load hook,
 * before any output, so redirects work.
 */
function rbfw_bookings_page_load() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	// Single row action: ?action=approve|cancel&booking_id=N&_wpnonce=...
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- nonce verified below.
	if ( isset( $_GET['action'], $_GET['booking_id'] ) && in_array( sanitize_key( wp_unslash( $_GET['action'] ) ), array( 'approve', 'cancel' ), true ) ) {
		check_admin_referer( 'rbfw_booking_action' );

		$booking_id = absint( $_GET['booking_id'] );
		$action     = sanitize_key( wp_unslash( $_GET['action'] ) );
		$new_status = 'approve' === $action ? 'confirmed' : 'cancelled';

		$changed = rbfw_admin_change_booking_status( $booking_id, $new_status );

		$redirect = remove_query_arg( array( 'action', 'booking_id', '_wpnonce' ) );
		$notice   = $changed ? $new_status : 'failed';
		if ( ! $changed && 'approve' === $action && isset( $GLOBALS['rbfw_admin_status_error'] ) && 'unavailable' === $GLOBALS['rbfw_admin_status_error'] ) {
			$notice = 'unavailable';
		}
		$redirect = add_query_arg( 'rbfw_notice', $notice, $redirect );
		wp_safe_redirect( $redirect );
		exit;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	// Bulk actions come from the list table form (POST).
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified below.
	if ( isset( $_REQUEST['action'] ) || isset( $_REQUEST['action2'] ) ) {
		$bulk_action = '';
		if ( isset( $_REQUEST['action'] ) && in_array( sanitize_key( wp_unslash( $_REQUEST['action'] ) ), array( 'approve', 'cancel' ), true ) ) {
			$bulk_action = sanitize_key( wp_unslash( $_REQUEST['action'] ) );
		} elseif ( isset( $_REQUEST['action2'] ) && in_array( sanitize_key( wp_unslash( $_REQUEST['action2'] ) ), array( 'approve', 'cancel' ), true ) ) {
			$bulk_action = sanitize_key( wp_unslash( $_REQUEST['action2'] ) );
		}

		if ( '' !== $bulk_action ) {
			// WP_List_Table signs bulk forms with 'bulk-' . plural.
			check_admin_referer( 'bulk-rbfw_bookings' );

			$ids = isset( $_REQUEST['booking'] ) ? array_map( 'absint', (array) wp_unslash( $_REQUEST['booking'] ) ) : array();
			$ids = array_filter( $ids );

			$new_status = 'approve' === $bulk_action ? 'confirmed' : 'cancelled';
			$changed    = 0;
			$refused    = 0;
			foreach ( $ids as $booking_id ) {
				if ( rbfw_admin_change_booking_status( $booking_id, $new_status ) ) {
					$changed++;
				} elseif ( 'approve' === $bulk_action && isset( $GLOBALS['rbfw_admin_status_error'] ) && 'unavailable' === $GLOBALS['rbfw_admin_status_error'] ) {
					$refused++;
				}
			}

			$redirect = remove_query_arg( array( 'action', 'action2', 'booking', '_wpnonce' ) );
			$notice   = 'bulk_' . $new_status;
			$args     = array(
				'rbfw_notice' => $notice,
				'rbfw_count'  => $changed,
			);
			if ( $refused > 0 ) {
				$args['rbfw_notice']  = 'bulk_confirmed_partial';
				$args['rbfw_refused'] = $refused;
			}
			$redirect = add_query_arg( $args, $redirect );
			wp_safe_redirect( $redirect );
			exit;
		}
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing
}

/**
 * Register the bookings menu under WooCommerce.
 */
add_action(
	'admin_menu',
	function () {
		$hook = add_submenu_page(
			'woocommerce',
			esc_html__( 'Rental Bookings', 'rental-booking-for-woocommerce' ),
			esc_html__( 'Rental Bookings', 'rental-booking-for-woocommerce' ),
			'manage_woocommerce',
			RBFW_BOOKINGS_MENU_SLUG,
			'rbfw_render_bookings_page'
		);

		// Handle actions before output so redirects work.
		add_action( 'load-' . $hook, 'rbfw_bookings_page_load' );
	}
);

/**
 * Enqueue the admin CSS on the bookings screen only.
 *
 * @param string $hook_suffix Current admin page hook suffix.
 */
add_action(
	'admin_enqueue_scripts',
	function ( $hook_suffix ) {
		if ( 'woocommerce_page_' . RBFW_BOOKINGS_MENU_SLUG !== $hook_suffix ) {
			return;
		}
		wp_enqueue_style(
			'rbfw-admin',
			RBFW_PLUGIN_URL . 'assets/css/rbfw-admin.css',
			array(),
			RBFW_VERSION
		);
	}
);

/**
 * Render the bookings list + detail screens.
 */
function rbfw_render_bookings_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'rental-booking-for-woocommerce' ) );
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only display flags.
	$notice = isset( $_GET['rbfw_notice'] ) ? sanitize_key( wp_unslash( $_GET['rbfw_notice'] ) ) : '';
	$count  = isset( $_GET['rbfw_count'] ) ? absint( $_GET['rbfw_count'] ) : 0;
	$refused = isset( $_GET['rbfw_refused'] ) ? absint( $_GET['rbfw_refused'] ) : 0;
	$view   = isset( $_GET['view'] ) ? absint( $_GET['view'] ) : 0;
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	?>
	<div class="wrap rbfw-bookings-wrap">
		<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
		<?php
		if ( '' !== $notice ) {
			rbfw_render_bookings_notice( $notice, $count, $refused );
		}

		if ( $view > 0 ) {
			rbfw_render_booking_detail( $view );
		} else {
			rbfw_render_bookings_list();
		}
		?>
	</div>
	<?php
}

/**
 * Render an admin notice after an action.
 *
 * @param string $notice  Notice key.
 * @param int    $count   Number of bookings changed (bulk actions).
 * @param int    $refused Number of bulk approvals refused for availability.
 */
function rbfw_render_bookings_notice( $notice, $count, $refused = 0 ) {
	$messages = array(
		'confirmed'              => __( 'Booking approved.', 'rental-booking-for-woocommerce' ),
		'cancelled'              => __( 'Booking cancelled.', 'rental-booking-for-woocommerce' ),
		'failed'                 => __( 'Could not change the booking status.', 'rental-booking-for-woocommerce' ),
		'unavailable'            => __( 'Those dates are no longer available, so the booking was not approved.', 'rental-booking-for-woocommerce' ),
		'bulk_confirmed'         => sprintf(
			/* translators: %d: Number of bookings approved. */
			__( '%d booking(s) approved.', 'rental-booking-for-woocommerce' ),
			$count
		),
		'bulk_cancelled'         => sprintf(
			/* translators: %d: Number of bookings cancelled. */
			__( '%d booking(s) cancelled.', 'rental-booking-for-woocommerce' ),
			$count
		),
		'bulk_confirmed_partial' => sprintf(
			/* translators: 1: Number of bookings approved, 2: Number refused for availability. */
			__( '%1$d booking(s) approved; %2$d could not be approved because the dates are no longer available.', 'rental-booking-for-woocommerce' ),
			$count,
			$refused
		),
	);
	if ( ! isset( $messages[ $notice ] ) ) {
		return;
	}
	$class = in_array( $notice, array( 'failed', 'unavailable', 'bulk_confirmed_partial' ), true ) ? 'notice-error' : 'notice-success';
	printf(
		'<div class="notice %s is-dismissible"><p>%s</p></div>',
		esc_attr( $class ),
		esc_html( $messages[ $notice ] )
	);
}

/**
 * Render the filter bar above the bookings list.
 *
 * @param array $filters Current filters.
 */
function rbfw_render_bookings_filters( $filters ) {
	$products = array();
	if ( function_exists( 'get_posts' ) ) {
		$products = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
			)
		);
	}
	?>
	<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="rbfw-filters">
		<input type="hidden" name="page" value="<?php echo esc_attr( RBFW_BOOKINGS_MENU_SLUG ); ?>" />
		<label>
			<span class="screen-reader-text"><?php esc_html_e( 'Filter by status', 'rental-booking-for-woocommerce' ); ?></span>
			<select name="rbfw_status">
				<option value=""><?php esc_html_e( 'All statuses', 'rental-booking-for-woocommerce' ); ?></option>
				<?php foreach ( rbfw_admin_booking_statuses() as $status ) : ?>
					<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $filters['status'], $status ); ?>><?php echo esc_html( rbfw_admin_status_label( $status ) ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label>
			<span class="screen-reader-text"><?php esc_html_e( 'Filter by product', 'rental-booking-for-woocommerce' ); ?></span>
			<select name="rbfw_product_id">
				<option value="0"><?php esc_html_e( 'All products', 'rental-booking-for-woocommerce' ); ?></option>
				<?php foreach ( (array) $products as $product_id ) : ?>
					<option value="<?php echo esc_attr( $product_id ); ?>" <?php selected( $filters['product_id'], (int) $product_id ); ?>><?php echo esc_html( get_the_title( $product_id ) ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label>
			<?php esc_html_e( 'From', 'rental-booking-for-woocommerce' ); ?>
			<input type="date" name="rbfw_date_from" value="<?php echo esc_attr( $filters['date_from'] ); ?>" />
		</label>
		<label>
			<?php esc_html_e( 'To', 'rental-booking-for-woocommerce' ); ?>
			<input type="date" name="rbfw_date_to" value="<?php echo esc_attr( $filters['date_to'] ); ?>" />
		</label>
		<?php submit_button( __( 'Filter', 'rental-booking-for-woocommerce' ), 'secondary', 'rbfw_filter', false ); ?>
		<a class="button" href="<?php echo esc_url( rbfw_admin_bookings_url() ); ?>"><?php esc_html_e( 'Clear filters', 'rental-booking-for-woocommerce' ); ?></a>
	</form>
	<?php
}

/**
 * Render the bookings list table.
 */
function rbfw_render_bookings_list() {
	$table = new RBFW_Bookings_List_Table();
	$table->prepare_items();

	rbfw_render_bookings_filters( $table->filters );

	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . RBFW_BOOKINGS_MENU_SLUG ) ); ?>">
		<?php $table->display(); ?>
	</form>
	<?php
}

/**
 * Render the booking detail screen.
 *
 * @param int $booking_id Booking ID.
 */
function rbfw_render_booking_detail( $booking_id ) {
	$booking = null;
	if ( function_exists( 'rbfw_get_booking_by_id' ) ) {
		$booking = rbfw_get_booking_by_id( $booking_id );
	} elseif ( function_exists( 'rbfw_get_bookings' ) ) {
		$candidates = rbfw_get_bookings( array( 'id' => $booking_id ) );
		foreach ( (array) $candidates as $candidate ) {
			if ( (int) rbfw_admin_booking_field( $candidate, 'id', 0 ) === $booking_id ) {
				$booking = $candidate;
				break;
			}
		}
	}

	if ( ! $booking ) {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'Booking not found.', 'rental-booking-for-woocommerce' )
		);
		printf(
			'<p><a href="%s" class="button">%s</a></p>',
			esc_url( rbfw_admin_bookings_url() ),
			esc_html__( 'Back to bookings', 'rental-booking-for-woocommerce' )
		);
		return;
	}

	$status     = sanitize_key( (string) rbfw_admin_booking_field( $booking, 'status', '' ) );
	$product_id = (int) rbfw_admin_booking_field( $booking, 'product_id', 0 );
	$order_id   = (int) rbfw_admin_booking_field( $booking, 'order_id', 0 );
	$customer   = function_exists( 'rbfw_get_booking_customer_name' ) ? rbfw_get_booking_customer_name( $booking ) : '';
	$email      = function_exists( 'rbfw_get_booking_customer_email' ) ? rbfw_get_booking_customer_email( $booking ) : '';
	$customer_id = (int) rbfw_admin_booking_field( $booking, 'customer_id', 0 );
	if ( '' === $customer && $customer_id > 0 ) {
		/* translators: %d: Customer ID. */
		$customer = sprintf( __( 'Customer #%d', 'rental-booking-for-woocommerce' ), $customer_id );
	}

	$fields = array(
		__( 'Booking ID', 'rental-booking-for-woocommerce' ) => '#' . (int) $booking_id,
		__( 'Status', 'rental-booking-for-woocommerce' )     => sprintf(
			'<span class="rbfw-status rbfw-status-%s">%s</span>',
			esc_attr( $status ),
			esc_html( rbfw_admin_status_label( $status ) )
		),
		__( 'Rental dates', 'rental-booking-for-woocommerce' ) => esc_html( rbfw_admin_format_date( rbfw_admin_booking_field( $booking, 'start_date', '' ) ) . ' → ' . rbfw_admin_format_date( rbfw_admin_booking_field( $booking, 'end_date', '' ) ) ),
		__( 'Days', 'rental-booking-for-woocommerce' )       => (int) rbfw_admin_booking_field( $booking, 'days', 0 ),
		__( 'Total', 'rental-booking-for-woocommerce' )      => esc_html( wp_strip_all_tags( rbfw_admin_format_price( rbfw_admin_booking_field( $booking, 'total', 0 ) ) ) ),
		__( 'Deposit', 'rental-booking-for-woocommerce' )    => esc_html( wp_strip_all_tags( rbfw_admin_format_price( rbfw_admin_booking_field( $booking, 'deposit', 0 ) ) ) ),
		__( 'Created', 'rental-booking-for-woocommerce' )    => esc_html( (string) rbfw_admin_booking_field( $booking, 'created_at', '' ) ),
	);
	?>
	<p><a href="<?php echo esc_url( rbfw_admin_bookings_url() ); ?>">&larr; <?php esc_html_e( 'Back to bookings', 'rental-booking-for-woocommerce' ); ?></a></p>
	<h2>
		<?php
		printf(
			/* translators: %d: Booking ID. */
			esc_html__( 'Booking #%d', 'rental-booking-for-woocommerce' ),
			(int) $booking_id
		);
		?>
	</h2>
	<table class="widefat striped rbfw-booking-detail">
		<tbody>
			<?php foreach ( $fields as $label => $value ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $label ); ?></th>
					<td><?php echo wp_kses_post( (string) $value ); ?></td>
				</tr>
			<?php endforeach; ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Product', 'rental-booking-for-woocommerce' ); ?></th>
				<td>
					<?php if ( $product_id > 0 ) : ?>
						<a href="<?php echo esc_url( admin_url( 'post.php?post=' . $product_id . '&action=edit' ) ); ?>"><?php echo esc_html( function_exists( 'rbfw_get_booking_product_name' ) ? rbfw_get_booking_product_name( $booking ) : (string) $product_id ); ?></a>
					<?php else : ?>
						&mdash;
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Customer', 'rental-booking-for-woocommerce' ); ?></th>
				<td>
					<?php echo esc_html( $customer ); ?>
					<?php if ( '' !== $email ) : ?>
						<br /><span class="rbfw-customer-email"><?php echo esc_html( $email ); ?></span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Order', 'rental-booking-for-woocommerce' ); ?></th>
				<td>
					<?php if ( $order_id > 0 ) : ?>
						<a href="<?php echo esc_url( admin_url( 'post.php?post=' . $order_id . '&action=edit' ) ); ?>">
							<?php
							printf(
								/* translators: %d: Order ID. */
								esc_html__( 'Order #%d', 'rental-booking-for-woocommerce' ),
								$order_id
							);
							?>
						</a>
					<?php else : ?>
						&mdash;
					<?php endif; ?>
				</td>
			</tr>
		</tbody>
	</table>
	<p class="rbfw-detail-actions">
		<?php if ( 'pending' === $status ) : ?>
			<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'page' => RBFW_BOOKINGS_MENU_SLUG, 'action' => 'approve', 'booking_id' => $booking_id, 'view' => $booking_id ), admin_url( 'admin.php' ) ), 'rbfw_booking_action' ) ); ?>"><?php esc_html_e( 'Approve booking', 'rental-booking-for-woocommerce' ); ?></a>
		<?php endif; ?>
		<?php if ( ! in_array( $status, array( 'cancelled', 'refunded', 'completed' ), true ) ) : ?>
			<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'page' => RBFW_BOOKINGS_MENU_SLUG, 'action' => 'cancel', 'booking_id' => $booking_id, 'view' => $booking_id ), admin_url( 'admin.php' ) ), 'rbfw_booking_action' ) ); ?>"><?php esc_html_e( 'Cancel booking', 'rental-booking-for-woocommerce' ); ?></a>
		<?php endif; ?>
	</p>
	<?php
}
