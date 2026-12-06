<?php
/**
 * Rental Booking for WooCommerce.
 *
 * Licensed under the GNU General Public License v2 or later.
 * See LICENSE for the full license text.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Frontend display + [rental_booking_form] shortcode + availability AJAX.
 *
 * Assets (assets/js/rbfw-picker.js, assets/css/rbfw-frontend.css) are
 * registered on wp_enqueue_scripts and only enqueued on rental product pages
 * or when the shortcode is present. Booked date ranges are localised to the
 * picker as JSON via wp_localize_script (rbfw_get_booked_dates, Slice B).
 */

if ( ! function_exists( 'rbfw_plugin_url' ) ) {
	/**
	 * Plugin root URL, with a fallback if Slice A has not defined
	 * RBFW_PLUGIN_URL yet.
	 *
	 * @return string
	 */
	function rbfw_plugin_url() {
		if ( defined( 'RBFW_PLUGIN_URL' ) ) {
			return RBFW_PLUGIN_URL;
		}
		return trailingslashit( dirname( plugin_dir_url( __FILE__ ) ) );
	}
}

/**
 * Register the picker script + stylesheet (enqueue happens on demand).
 */
function rbfw_register_assets() {
	$version = defined( 'RBFW_VERSION' ) ? RBFW_VERSION : '1.0.0';
	wp_register_script( 'rbfw-picker', rbfw_plugin_url() . 'assets/js/rbfw-picker.js', array(), $version, true );
	wp_register_style( 'rbfw-frontend', rbfw_plugin_url() . 'assets/css/rbfw-frontend.css', array(), $version );
}
add_action( 'wp_enqueue_scripts', 'rbfw_register_assets' );

/**
 * Enqueue the picker on rental product pages, with booked dates localised.
 *
 * @param WC_Product $product Rental product.
 */
function rbfw_enqueue_picker( $product ) {
	static $localised = false;

	wp_enqueue_script( 'rbfw-picker' );
	wp_enqueue_style( 'rbfw-frontend' );

	// Localise once per request; the picker reads the product id from each
	// form's data-product-id attribute, so one object serves the page.
	if ( ! $localised ) {
		$booked = function_exists( 'rbfw_get_booked_dates' ) ? rbfw_get_booked_dates( $product->get_id() ) : array();
		wp_localize_script(
			'rbfw-picker',
			'rbfwPicker',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'rbfw_availability' ),
				'productId' => $product->get_id(),
				'booked'    => array_values( (array) $booked ),
				'i18n'      => array(
					'checking'    => __( 'Checking availability…', 'rental-booking-for-woocommerce' ),
					'selectDates' => __( 'Please choose a start and end date.', 'rental-booking-for-woocommerce' ),
					'endAfterStart' => __( 'The end date must be after the start date.', 'rental-booking-for-woocommerce' ),
					'booked'      => __( 'Those dates overlap an existing booking. Please choose different dates.', 'rental-booking-for-woocommerce' ),
					'available'   => __( 'Available for the selected dates.', 'rental-booking-for-woocommerce' ),
					'unavailable' => __( 'Not available for those dates.', 'rental-booking-for-woocommerce' ),
					'days'        => __( 'Days', 'rental-booking-for-woocommerce' ),
					'subtotal'    => __( 'Rental total', 'rental-booking-for-woocommerce' ),
					'deposit'     => __( 'Refundable deposit', 'rental-booking-for-woocommerce' ),
					'error'       => __( 'Could not check availability. Please try again.', 'rental-booking-for-woocommerce' ),
				),
			)
		);
		$localised = true;
	}
}

/**
 * Enqueue assets on single rental product pages.
 */
function rbfw_enqueue_product_assets() {
	if ( ! function_exists( 'is_product' ) || ! is_product() ) {
		return;
	}
	global $product;
	if ( ! $product ) {
		$product = wc_get_product( get_the_ID() );
	}
	if ( $product && 'rental_booking' === $product->get_type() ) {
		rbfw_enqueue_picker( $product );
	}
}
add_action( 'wp_enqueue_scripts', 'rbfw_enqueue_product_assets', 20 );

/**
 * Shortcode: [rental_booking_form product_id="123"]
 *
 * Renders a working booking form (date inputs + live price display) for a
 * rental product. The form posts to the current page with add-to-cart, so
 * the normal WooCommerce add-to-cart validation in rbfw-cart-checkout.php
 * applies.
 *
 * @param array $atts Shortcode attributes.
 * @return string HTML.
 */
function rbfw_booking_form_shortcode( $atts ) {
	$atts       = shortcode_atts( array( 'product_id' => 0 ), $atts, 'rental_booking_form' );
	$product_id = absint( $atts['product_id'] );
	if ( ! $product_id ) {
		$product_id = get_the_ID();
	}

	$product = $product_id ? wc_get_product( $product_id ) : false;
	if ( ! $product || 'rental_booking' !== $product->get_type() ) {
		return '<p class="rbfw-notice">' . esc_html__( 'This booking form is only available for rental products.', 'rental-booking-for-woocommerce' ) . '</p>';
	}

	rbfw_enqueue_picker( $product );

	ob_start();
	?>
	<form class="rbfw-booking-form cart" method="post" enctype="multipart/form-data">
		<?php echo rbfw_booking_fields_html( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup is escaped inside the helper. ?>
		<input type="hidden" name="add-to-cart" value="<?php echo esc_attr( $product->get_id() ); ?>" />
		<button type="submit" class="single_add_to_cart_button button alt"><?php esc_html_e( 'Book now', 'rental-booking-for-woocommerce' ); ?></button>
	</form>
	<?php
	return ob_get_clean();
}
add_shortcode( 'rental_booking_form', 'rbfw_booking_form_shortcode' );

/**
 * AJAX: check availability + live price for a date range.
 * Public endpoint (logged-in and logged-out); the response contains no
 * customer or order data — only availability, days and prices.
 */
function rbfw_ajax_check_availability() {
	check_ajax_referer( 'rbfw_availability', 'nonce' );

	$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
	$start      = isset( $_POST['start'] ) ? rbfw_c_parse_date( sanitize_text_field( wp_unslash( $_POST['start'] ) ) ) : false;
	$end        = isset( $_POST['end'] ) ? rbfw_c_parse_date( sanitize_text_field( wp_unslash( $_POST['end'] ) ) ) : false;

	$product = $product_id ? wc_get_product( $product_id ) : false;
	if ( ! $product || 'rental_booking' !== $product->get_type() ) {
		wp_send_json_success(
			array(
				'available' => false,
				'days'      => 0,
				'subtotal'  => 0,
				'deposit'   => 0,
				'message'   => __( 'This product is not a rental product.', 'rental-booking-for-woocommerce' ),
			)
		);
	}

	if ( ! $start || ! $end ) {
		wp_send_json_success(
			array(
				'available' => false,
				'days'      => 0,
				'subtotal'  => 0,
				'deposit'   => 0,
				'message'   => __( 'Please choose a valid start and end date.', 'rental-booking-for-woocommerce' ),
			)
		);
	}

	$check = rbfw_c_validate_rental_dates( $product_id, $start, $end );
	if ( ! $check['valid'] ) {
		wp_send_json_success(
			array(
				'available' => false,
				'days'      => 0,
				'subtotal'  => 0,
				'deposit'   => 0,
				'message'   => $check['message'],
			)
		);
	}

	$available = rbfw_c_is_available( $product_id, $start, $end );
	$calc      = rbfw_c_get_rental_price( $product_id, $check['days'], $start );

	wp_send_json_success(
		array(
			'available'     => $available,
			'days'          => $check['days'],
			'subtotal'      => $calc['subtotal'],
			'subtotal_html' => function_exists( 'wc_price' ) ? wc_price( $calc['subtotal'] ) : (string) $calc['subtotal'],
			'deposit'       => $calc['deposit'],
			'deposit_html'  => function_exists( 'wc_price' ) ? wc_price( $calc['deposit'] ) : (string) $calc['deposit'],
			'message'       => $available
				? __( 'Available for the selected dates.', 'rental-booking-for-woocommerce' )
				: __( 'Those dates are already booked. Please choose different dates.', 'rental-booking-for-woocommerce' ),
		)
	);
}
add_action( 'wp_ajax_rbfw_check_availability', 'rbfw_ajax_check_availability' );
add_action( 'wp_ajax_nopriv_rbfw_check_availability', 'rbfw_ajax_check_availability' );
