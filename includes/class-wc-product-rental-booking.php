<?php
/**
 * Rental Booking for WooCommerce.
 *
 * Licensed under the GNU General Public License v2 or later.
 * See LICENSE for the full license text.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared helpers for Slice C (rental product type, cart/checkout, frontend).
 *
 * These are defined here (before the product class) so every Slice C file can
 * use them at hook runtime regardless of include order. Every call into
 * Slice B is guarded with function_exists() so a missing Slice B file never
 * fatals; local fallbacks keep the store working (server validation is the
 * authority, JS/AJAX is only a convenience).
 */

if ( ! function_exists( 'rbfw_get_rental_meta' ) ) {
	/**
	 * Read the rental settings stored on a product.
	 *
	 * @param WC_Product|int $product Product object or ID.
	 * @return array {
	 *     @type float      $price_per_day Price per day.
	 *     @type float|null $weekend_rate  Weekend per-day price, null when not set.
	 *     @type string     $deposit_type  none|percent|flat.
	 *     @type float      $deposit_value Deposit percent or flat amount.
	 *     @type int        $min_days      Minimum rental days (>= 1).
	 *     @type int        $max_days      Maximum rental days (0 = no max).
	 *     @type int        $buffer_days   Buffer days between bookings (>= 0).
	 * }
	 */
	function rbfw_get_rental_meta( $product ) {
		$defaults = array(
			'price_per_day' => 0.0,
			'weekend_rate'  => null,
			'deposit_type'  => 'none',
			'deposit_value' => 0.0,
			'min_days'      => 1,
			'max_days'      => 0,
			'buffer_days'   => 0,
		);

		if ( is_numeric( $product ) ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $product ) : false;
		}

		if ( ! $product || ! is_object( $product ) || ! method_exists( $product, 'get_meta' ) ) {
			return $defaults;
		}

		$weekend_raw  = $product->get_meta( '_rbfw_weekend_rate', true );
		$deposit_type = $product->get_meta( '_rbfw_deposit_type', true );
		if ( ! in_array( $deposit_type, array( 'none', 'percent', 'flat' ), true ) ) {
			$deposit_type = 'none';
		}

		return array(
			'price_per_day' => (float) $product->get_meta( '_rbfw_price_per_day', true ),
			'weekend_rate'  => ( '' === $weekend_raw || null === $weekend_raw ) ? null : (float) $weekend_raw,
			'deposit_type'  => $deposit_type,
			'deposit_value' => (float) $product->get_meta( '_rbfw_deposit_value', true ),
			'min_days'      => max( 1, (int) $product->get_meta( '_rbfw_min_days', true ) ),
			'max_days'      => max( 0, (int) $product->get_meta( '_rbfw_max_days', true ) ),
			'buffer_days'   => max( 0, (int) $product->get_meta( '_rbfw_buffer_days', true ) ),
		);
	}
}

if ( ! function_exists( 'rbfw_c_parse_date' ) ) {
	/**
	 * Strictly parse a Y-m-d date string. Returns the normalized date or false.
	 *
	 * @param string $date Raw date input.
	 * @return string|false
	 */
	function rbfw_c_parse_date( $date ) {
		$date = trim( (string) $date );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return false;
		}
		$dt = DateTime::createFromFormat( '!Y-m-d', $date );
		if ( ! $dt || $dt->format( 'Y-m-d' ) !== $date ) {
			return false;
		}
		return $date;
	}
}

if ( ! function_exists( 'rbfw_c_validate_rental_dates' ) ) {
	/**
	 * Validate a rental date range against the product's min/max days.
	 * Delegates to Slice B (rbfw_validate_dates) when available.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $start      Start date (Y-m-d).
	 * @param string $end        End date (Y-m-d).
	 * @return array { valid => bool, message => string, days => int }
	 */
	function rbfw_c_validate_rental_dates( $product_id, $start, $end ) {
		$meta = rbfw_get_rental_meta( $product_id );

		if ( function_exists( 'rbfw_validate_dates' ) ) {
			$result = rbfw_validate_dates( $start, $end, $meta['min_days'], $meta['max_days'] );
			return array(
				'valid'   => ! empty( $result['valid'] ),
				'message' => isset( $result['message'] ) ? (string) $result['message'] : '',
				'days'    => isset( $result['days'] ) ? (int) $result['days'] : 0,
			);
		}

		// Fallback when Slice B is not loaded: same rules, local implementation.
		$start_dt = DateTime::createFromFormat( '!Y-m-d', $start );
		$end_dt   = DateTime::createFromFormat( '!Y-m-d', $end );
		if ( ! $start_dt || ! $end_dt ) {
			return array(
				'valid'   => false,
				'message' => __( 'Please choose a valid start and end date.', 'rental-booking-for-woocommerce' ),
				'days'    => 0,
			);
		}
		if ( $end_dt <= $start_dt ) {
			return array(
				'valid'   => false,
				'message' => __( 'The end date must be after the start date.', 'rental-booking-for-woocommerce' ),
				'days'    => 0,
			);
		}
		$days = (int) $start_dt->diff( $end_dt )->days;
		if ( $days < $meta['min_days'] ) {
			return array(
				'valid'   => false,
				/* translators: %d: minimum number of rental days. */
				'message' => sprintf( __( 'The minimum rental period is %d day(s).', 'rental-booking-for-woocommerce' ), $meta['min_days'] ),
				'days'    => $days,
			);
		}
		if ( $meta['max_days'] > 0 && $days > $meta['max_days'] ) {
			return array(
				'valid'   => false,
				/* translators: %d: maximum number of rental days. */
				'message' => sprintf( __( 'The maximum rental period is %d day(s).', 'rental-booking-for-woocommerce' ), $meta['max_days'] ),
				'days'    => $days,
			);
		}
		return array(
			'valid'   => true,
			'message' => '',
			'days'    => $days,
		);
	}
}

if ( ! function_exists( 'rbfw_c_get_rental_price' ) ) {
	/**
	 * Price a rental period. Delegates to Slice B (rbfw_calculate_price /
	 * rbfw_calculate_deposit) when available.
	 *
	 * @param int    $product_id Product ID.
	 * @param int    $days       Number of rental days.
	 * @param string $start      Start date (Y-m-d), used for weekend splitting.
	 * @return array { per_day => float, days => int, subtotal => float, deposit => float }
	 */
	function rbfw_c_get_rental_price( $product_id, $days, $start ) {
		$meta    = rbfw_get_rental_meta( $product_id );
		$per_day = $meta['price_per_day'];
		$days    = max( 0, (int) $days );

		if ( function_exists( 'rbfw_calculate_price' ) ) {
			$result   = rbfw_calculate_price( $per_day, $days, $meta['weekend_rate'], $start );
			$subtotal = isset( $result['subtotal'] ) ? (float) $result['subtotal'] : $per_day * $days;
		} else {
			$subtotal = $per_day * $days;
		}

		if ( function_exists( 'rbfw_calculate_deposit' ) ) {
			$deposit = (float) rbfw_calculate_deposit( $subtotal, $meta['deposit_type'], $meta['deposit_value'] );
		} elseif ( 'percent' === $meta['deposit_type'] ) {
			$deposit = $subtotal * $meta['deposit_value'] / 100;
		} elseif ( 'flat' === $meta['deposit_type'] ) {
			$deposit = $meta['deposit_value'];
		} else {
			$deposit = 0.0;
		}

		// A deposit never exceeds the rental subtotal.
		$deposit = max( 0.0, min( $deposit, $subtotal ) );

		return array(
			'per_day'  => $per_day,
			'days'     => $days,
			'subtotal' => $subtotal,
			'deposit'  => $deposit,
		);
	}
}

if ( ! function_exists( 'rbfw_c_is_available' ) ) {
	/**
	 * Check availability for a date range. Delegates to Slice B
	 * (rbfw_is_available) when available; otherwise fails CLOSED (not
	 * available) so a missing availability layer can never sell a date
	 * that was never checked.
	 *
	 * @param int    $product_id  Product ID.
	 * @param string $start       Start date (Y-m-d).
	 * @param string $end         End date (Y-m-d).
	 * @return bool
	 */
	function rbfw_c_is_available( $product_id, $start, $end ) {
		if ( function_exists( 'rbfw_is_available' ) ) {
			$meta = rbfw_get_rental_meta( $product_id );
			return (bool) rbfw_is_available( $product_id, $start, $end, $meta['buffer_days'] );
		}
		return false;
	}
}

if ( ! function_exists( 'rbfw_booking_fields_html' ) ) {
	/**
	 * Shared booking-fields markup used on the single product page and by the
	 * [rental_booking_form] shortcode. Includes the add-to-cart nonce.
	 *
	 * @param WC_Product $product Rental product.
	 * @return string HTML.
	 */
	function rbfw_booking_fields_html( $product ) {
		$today = function_exists( 'current_time' ) ? current_time( 'Y-m-d' ) : gmdate( 'Y-m-d' );
		$id    = $product->get_id();

		ob_start();
		?>
		<div class="rbfw-booking-fields" data-product-id="<?php echo esc_attr( $id ); ?>">
			<?php wp_nonce_field( 'rbfw_add_to_cart', 'rbfw_add_to_cart_nonce' ); ?>
			<div class="rbfw-field">
				<label for="rbfw-start-<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Start date', 'rental-booking-for-woocommerce' ); ?></label>
				<input type="date" id="rbfw-start-<?php echo esc_attr( $id ); ?>" name="rb_start_date" class="rbfw-start-date" min="<?php echo esc_attr( $today ); ?>" required />
			</div>
			<div class="rbfw-field">
				<label for="rbfw-end-<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'End date', 'rental-booking-for-woocommerce' ); ?></label>
				<input type="date" id="rbfw-end-<?php echo esc_attr( $id ); ?>" name="rb_end_date" class="rbfw-end-date" min="<?php echo esc_attr( $today ); ?>" required />
			</div>
			<div class="rbfw-price-summary" hidden>
				<p class="rbfw-days"></p>
				<p class="rbfw-subtotal"></p>
				<p class="rbfw-deposit"></p>
			</div>
			<p class="rbfw-availability" role="status" aria-live="polite"></p>
		</div>
		<?php
		return ob_get_clean();
	}
}

if ( class_exists( 'WC_Product_Simple', false ) ) :

	/**
	 * Rental Booking product type.
	 *
	 * Virtual (no shipping). The stored price is the PER-DAY price; the cart
	 * turns it into a per-rental total in rbfw-cart-checkout.php.
	 */
	class WC_Product_Rental_Booking extends WC_Product_Simple {

		/**
		 * Constructor. Forces the product to be virtual.
		 *
		 * @param int|WC_Product|object $product Product ID, post object, or product object.
		 */
		public function __construct( $product = 0 ) {
			parent::__construct( $product );
			$this->set_virtual( true );
		}

		/**
		 * Product type slug.
		 *
		 * @return string
		 */
		public function get_type() {
			return 'rental_booking';
		}

		/**
		 * Rental products are always virtual (no shipping).
		 *
		 * @param string $context View or edit context.
		 * @return bool
		 */
		public function is_virtual( $context = 'view' ) {
			return true;
		}

		/**
		 * The product price is the per-day rental price.
		 *
		 * @param string $context View or edit context.
		 * @return string
		 */
		public function get_price( $context = 'view' ) {
			$per_day = $this->get_meta( '_rbfw_price_per_day', true, $context );
			if ( '' !== $per_day && null !== $per_day ) {
				return (string) $per_day;
			}
			return parent::get_price( $context );
		}

		/**
		 * Show the per-day price with a "/ day" suffix on the shop.
		 *
		 * @param string $context View or edit context.
		 * @return string
		 */
		public function get_price_html( $context = 'view' ) {
			$price_html = parent::get_price_html( $context );
			if ( '' === $price_html ) {
				return '';
			}
			return $price_html . ' <span class="rbfw-per-day">' . esc_html__( '/ day', 'rental-booking-for-woocommerce' ) . '</span>';
		}
	}

endif;

/**
 * Add "Rental Booking" to the product type selector.
 *
 * @param array $types Existing product types (slug => label).
 * @return array
 */
function rbfw_product_type_selector( $types ) {
	$types['rental_booking'] = __( 'Rental Booking', 'rental-booking-for-woocommerce' );
	return $types;
}
add_filter( 'product_type_selector', 'rbfw_product_type_selector' );

/**
 * Map the rental_booking type to our product class.
 *
 * @param string $classname    Class name WooCommerce would use.
 * @param string $product_type Product type slug.
 * @param int    $product_id   Product ID.
 * @return string
 */
function rbfw_product_class( $classname, $product_type, $product_id = 0 ) {
	if ( 'rental_booking' === $product_type ) {
		$classname = 'WC_Product_Rental_Booking';
	}
	return $classname;
}
add_filter( 'woocommerce_product_class', 'rbfw_product_class', 10, 3 );
