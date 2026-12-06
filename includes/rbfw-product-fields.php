<?php
/**
 * Rental Booking for WooCommerce.
 *
 * Licensed under the GNU General Public License v2 or later.
 * See LICENSE for the full license text.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin product data for the Rental Booking product type.
 *
 * Adds a "Rental" tab + panel (visible only for rental_booking products) and
 * saves the fields as product meta via woocommerce_admin_process_product_object.
 *
 * Meta keys (all via $product->update_meta_data()):
 *   _rbfw_price_per_day, _rbfw_weekend_rate, _rbfw_deposit_type,
 *   _rbfw_deposit_value, _rbfw_min_days, _rbfw_max_days, _rbfw_buffer_days
 */

/**
 * Add the "Rental" tab to the product data meta box.
 *
 * @param array $tabs Existing tabs.
 * @return array
 */
function rbfw_product_data_tabs( $tabs ) {
	$tabs['rental_booking'] = array(
		'label'    => __( 'Rental', 'rental-booking-for-woocommerce' ),
		'target'   => 'rental_booking_options',
		'class'    => array( 'show_if_rental_booking' ),
		'priority' => 65,
	);
	return $tabs;
}
add_filter( 'woocommerce_product_data_tabs', 'rbfw_product_data_tabs' );

/**
 * Render the "Rental" panel with the rental settings fields.
 */
function rbfw_product_data_panels() {
	global $product_object;

	$product = $product_object;
	if ( ! $product && isset( $GLOBALS['post'] ) ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $GLOBALS['post']->ID ) : false;
	}

	$meta = function_exists( 'rbfw_get_rental_meta' ) && $product ? rbfw_get_rental_meta( $product ) : array(
		'price_per_day' => '',
		'weekend_rate'  => '',
		'deposit_type'  => 'none',
		'deposit_value' => '',
		'min_days'      => 1,
		'max_days'      => 0,
		'buffer_days'   => 0,
	);
	?>
	<div id="rental_booking_options" class="panel woocommerce_options_panel show_if_rental_booking">
		<div class="options_group">
			<?php
			woocommerce_wp_text_input(
				array(
					'id'                => '_rbfw_price_per_day',
					'value'             => $meta['price_per_day'],
					'label'             => __( 'Price per day', 'rental-booking-for-woocommerce' ),
					'description'       => __( 'The rental price charged for each day. This is the price shown on the shop (with a "/ day" suffix).', 'rental-booking-for-woocommerce' ),
					'desc_tip'          => true,
					'type'              => 'number',
					'custom_attributes' => array(
						'step' => '0.01',
						'min'  => '0',
					),
				)
			);

			woocommerce_wp_text_input(
				array(
					'id'                => '_rbfw_weekend_rate',
					'value'             => null === $meta['weekend_rate'] ? '' : $meta['weekend_rate'],
					'label'             => __( 'Weekend rate', 'rental-booking-for-woocommerce' ),
					'description'       => __( 'Optional per-day price for Saturday and Sunday. Leave empty to use the normal price per day every day.', 'rental-booking-for-woocommerce' ),
					'desc_tip'          => true,
					'type'              => 'number',
					'custom_attributes' => array(
						'step' => '0.01',
						'min'  => '0',
					),
				)
			);
			?>
		</div>
		<div class="options_group">
			<?php
			woocommerce_wp_select(
				array(
					'id'      => '_rbfw_deposit_type',
					'value'   => $meta['deposit_type'],
					'label'   => __( 'Deposit type', 'rental-booking-for-woocommerce' ),
					'options' => array(
						'none'    => __( 'No deposit', 'rental-booking-for-woocommerce' ),
						'percent' => __( 'Percentage of rental total', 'rental-booking-for-woocommerce' ),
						'flat'    => __( 'Fixed amount', 'rental-booking-for-woocommerce' ),
					),
				)
			);

			woocommerce_wp_text_input(
				array(
					'id'                => '_rbfw_deposit_value',
					'value'             => $meta['deposit_value'],
					'label'             => __( 'Deposit value', 'rental-booking-for-woocommerce' ),
					'description'       => __( 'Percentage (e.g. 20 for 20%) or fixed amount, depending on the deposit type. The deposit is charged once at checkout in addition to the full rental price, per unit rented, and is refunded by the store after the item is returned.', 'rental-booking-for-woocommerce' ),
					'desc_tip'          => true,
					'type'              => 'number',
					'custom_attributes' => array(
						'step' => '0.01',
						'min'  => '0',
					),
				)
			);
			?>
		</div>
		<div class="options_group">
			<?php
			woocommerce_wp_text_input(
				array(
					'id'                => '_rbfw_min_days',
					'value'             => $meta['min_days'],
					'label'             => __( 'Minimum rental days', 'rental-booking-for-woocommerce' ),
					'type'              => 'number',
					'custom_attributes' => array(
						'step' => '1',
						'min'  => '1',
					),
				)
			);

			woocommerce_wp_text_input(
				array(
					'id'                => '_rbfw_max_days',
					'value'             => $meta['max_days'],
					'label'             => __( 'Maximum rental days', 'rental-booking-for-woocommerce' ),
					'description'       => __( 'Use 0 for no maximum.', 'rental-booking-for-woocommerce' ),
					'desc_tip'          => true,
					'type'              => 'number',
					'custom_attributes' => array(
						'step' => '1',
						'min'  => '0',
					),
				)
			);

			woocommerce_wp_text_input(
				array(
					'id'                => '_rbfw_buffer_days',
					'value'             => $meta['buffer_days'],
					'label'             => __( 'Buffer days', 'rental-booking-for-woocommerce' ),
					'description'       => __( 'Days kept free between bookings (for cleaning or turnaround).', 'rental-booking-for-woocommerce' ),
					'desc_tip'          => true,
					'type'              => 'number',
					'custom_attributes' => array(
						'step' => '1',
						'min'  => '0',
					),
				)
			);
			?>
		</div>
	</div>
	<?php
}
add_action( 'woocommerce_product_data_panels', 'rbfw_product_data_panels' );

/**
 * Save the rental fields when a product is saved in admin.
 *
 * The meta-box nonce is REQUIRED: an absent or invalid nonce means the
 * fields are not saved (fail closed). WooCommerce verifies its own
 * product-save nonce before this hook runs; we additionally require the
 * meta-box nonce and the edit_products capability.
 *
 * @param WC_Product $product Product object being saved.
 */
function rbfw_save_product_fields( $product ) {
	if ( ! current_user_can( 'edit_products' ) ) {
		return;
	}

	if ( ! isset( $_POST['woocommerce_meta_nonce'] ) ) {
		return;
	}
	$nonce = sanitize_key( wp_unslash( $_POST['woocommerce_meta_nonce'] ) );
	if ( ! wp_verify_nonce( $nonce, 'woocommerce_save_data' ) ) {
		return;
	}

	if ( 'rental_booking' !== $product->get_type() ) {
		return;
	}

	$price_per_day = isset( $_POST['_rbfw_price_per_day'] ) ? wc_format_decimal( wc_clean( wp_unslash( $_POST['_rbfw_price_per_day'] ) ) ) : '';
	$weekend_rate  = isset( $_POST['_rbfw_weekend_rate'] ) ? wc_format_decimal( wc_clean( wp_unslash( $_POST['_rbfw_weekend_rate'] ) ) ) : '';
	$deposit_value = isset( $_POST['_rbfw_deposit_value'] ) ? wc_format_decimal( wc_clean( wp_unslash( $_POST['_rbfw_deposit_value'] ) ) ) : '';
	$min_days      = isset( $_POST['_rbfw_min_days'] ) ? absint( wp_unslash( $_POST['_rbfw_min_days'] ) ) : 1;
	$max_days      = isset( $_POST['_rbfw_max_days'] ) ? absint( wp_unslash( $_POST['_rbfw_max_days'] ) ) : 0;
	$buffer_days   = isset( $_POST['_rbfw_buffer_days'] ) ? absint( wp_unslash( $_POST['_rbfw_buffer_days'] ) ) : 0;

	$deposit_type = isset( $_POST['_rbfw_deposit_type'] ) ? sanitize_key( wp_unslash( $_POST['_rbfw_deposit_type'] ) ) : 'none';
	if ( ! in_array( $deposit_type, array( 'none', 'percent', 'flat' ), true ) ) {
		$deposit_type = 'none';
	}

	$product->update_meta_data( '_rbfw_price_per_day', $price_per_day );
	$product->update_meta_data( '_rbfw_weekend_rate', $weekend_rate );
	$product->update_meta_data( '_rbfw_deposit_type', $deposit_type );
	$product->update_meta_data( '_rbfw_deposit_value', $deposit_value );
	$product->update_meta_data( '_rbfw_min_days', max( 1, $min_days ) );
	$product->update_meta_data( '_rbfw_max_days', $max_days );
	$product->update_meta_data( '_rbfw_buffer_days', $buffer_days );

	// Keep WooCommerce's own price fields in sync with the per-day price so
	// price sorting / filtering keeps working. get_price() still reads
	// _rbfw_price_per_day directly (see WC_Product_Rental_Booking).
	if ( '' !== $price_per_day ) {
		$product->set_regular_price( $price_per_day );
		$product->set_price( $price_per_day );
	} else {
		$product->set_regular_price( '' );
		$product->set_price( '' );
	}
}
add_action( 'woocommerce_admin_process_product_object', 'rbfw_save_product_fields' );
