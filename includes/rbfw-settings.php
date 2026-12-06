<?php
/**
 * Rental Booking for WooCommerce.
 *
 * Licensed under the GNU General Public License v2 or later.
 * See LICENSE for the full license text.
 */

/**
 * Rental Booking settings page.
 *
 * Settings live under WooCommerce > Rental Booking and cover the General
 * and Email sections. Other slices read these values through
 * rbfw_get_option().
 *
 * @package Rental_Booking_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Get a Rental Booking option value.
 *
 * Wraps get_option() with the plugin's defaults so callers never have to
 * repeat them.
 *
 * @param string $key     Option key without the rbfw_ prefix.
 * @param mixed  $default Fallback when the option is not set.
 * @return mixed
 */
function rbfw_get_option( $key, $default = '' ) {
	$defaults = array(
		'buffer_days'              => 0,
		'min_rental_days'          => 1,
		'max_rental_days'          => 30,
		'delete_data_on_uninstall' => 'no',
		'enable_admin_email'       => 'yes',
		'enable_customer_email'    => 'yes',
		'admin_email'              => get_option( 'admin_email' ),
	);

	if ( ! array_key_exists( $key, $defaults ) && '' === $default ) {
		return get_option( 'rbfw_' . $key, '' );
	}

	$fallback = array_key_exists( $key, $defaults ) ? $defaults[ $key ] : $default;

	return get_option( 'rbfw_' . $key, $fallback );
}

/**
 * Register settings, sections and fields.
 */
add_action(
	'admin_init',
	function () {
		register_setting(
			'rbfw_settings',
			'rbfw_buffer_days',
			array(
				'type'              => 'integer',
				'sanitize_callback' => 'rbfw_sanitize_non_negative_int',
				'default'           => 0,
			)
		);

		register_setting(
			'rbfw_settings',
			'rbfw_min_rental_days',
			array(
				'type'              => 'integer',
				'sanitize_callback' => 'rbfw_sanitize_positive_int',
				'default'           => 1,
			)
		);

		register_setting(
			'rbfw_settings',
			'rbfw_max_rental_days',
			array(
				'type'              => 'integer',
				'sanitize_callback' => 'rbfw_sanitize_positive_int',
				'default'           => 30,
			)
		);

		register_setting(
			'rbfw_settings',
			'rbfw_delete_data_on_uninstall',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'rbfw_sanitize_yes_no',
				'default'           => 'no',
			)
		);

		register_setting(
			'rbfw_settings',
			'rbfw_enable_admin_email',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'rbfw_sanitize_yes_no',
				'default'           => 'yes',
			)
		);

		register_setting(
			'rbfw_settings',
			'rbfw_enable_customer_email',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'rbfw_sanitize_yes_no',
				'default'           => 'yes',
			)
		);

		register_setting(
			'rbfw_settings',
			'rbfw_admin_email',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_email',
				'default'           => get_option( 'admin_email' ),
			)
		);

		add_settings_section(
			'rbfw_general',
			esc_html__( 'General', 'rental-booking-for-woocommerce' ),
			'rbfw_general_section_callback',
			'rbfw_settings'
		);

		add_settings_section(
			'rbfw_email',
			esc_html__( 'Email', 'rental-booking-for-woocommerce' ),
			'rbfw_email_section_callback',
			'rbfw_settings'
		);

		add_settings_field(
			'rbfw_buffer_days',
			esc_html__( 'Buffer days between rentals', 'rental-booking-for-woocommerce' ),
			'rbfw_buffer_days_field_callback',
			'rbfw_settings',
			'rbfw_general'
		);

		add_settings_field(
			'rbfw_min_rental_days',
			esc_html__( 'Minimum rental days', 'rental-booking-for-woocommerce' ),
			'rbfw_min_rental_days_field_callback',
			'rbfw_settings',
			'rbfw_general'
		);

		add_settings_field(
			'rbfw_max_rental_days',
			esc_html__( 'Maximum rental days', 'rental-booking-for-woocommerce' ),
			'rbfw_max_rental_days_field_callback',
			'rbfw_settings',
			'rbfw_general'
		);

		add_settings_field(
			'rbfw_delete_data_on_uninstall',
			esc_html__( 'Delete data on uninstall', 'rental-booking-for-woocommerce' ),
			'rbfw_delete_data_field_callback',
			'rbfw_settings',
			'rbfw_general'
		);

		add_settings_field(
			'rbfw_enable_admin_email',
			esc_html__( 'Enable admin notification', 'rental-booking-for-woocommerce' ),
			'rbfw_enable_admin_email_field_callback',
			'rbfw_settings',
			'rbfw_email'
		);

		add_settings_field(
			'rbfw_enable_customer_email',
			esc_html__( 'Enable customer notification', 'rental-booking-for-woocommerce' ),
			'rbfw_enable_customer_email_field_callback',
			'rbfw_settings',
			'rbfw_email'
		);

		add_settings_field(
			'rbfw_admin_email',
			esc_html__( 'Admin email address', 'rental-booking-for-woocommerce' ),
			'rbfw_admin_email_field_callback',
			'rbfw_settings',
			'rbfw_email'
		);
	}
);

/**
 * Sanitization callbacks.
 */

/**
 * Sanitize to a non-negative integer (0 or more).
 *
 * @param mixed $value Raw input.
 * @return int
 */
function rbfw_sanitize_non_negative_int( $value ) {
	return max( 0, absint( $value ) );
}

/**
 * Sanitize to a positive integer (1 or more).
 *
 * @param mixed $value Raw input.
 * @return int
 */
function rbfw_sanitize_positive_int( $value ) {
	return max( 1, absint( $value ) );
}

/**
 * Sanitize a yes/no checkbox value.
 *
 * @param mixed $value Raw input.
 * @return string 'yes' or 'no'.
 */
function rbfw_sanitize_yes_no( $value ) {
	return 'yes' === $value ? 'yes' : 'no';
}

/**
 * Section descriptions.
 */
function rbfw_general_section_callback() {
	echo '<p>' . esc_html__( 'Default rental rules applied to new rental products.', 'rental-booking-for-woocommerce' ) . '</p>';
}

function rbfw_email_section_callback() {
	echo '<p>' . esc_html__( 'Choose who gets notified when a booking is placed.', 'rental-booking-for-woocommerce' ) . '</p>';
}

/**
 * Field render callbacks.
 */
function rbfw_buffer_days_field_callback() {
	$value = (int) rbfw_get_option( 'buffer_days', 0 );
	?>
	<input type="number" min="0" step="1" name="rbfw_buffer_days" id="rbfw_buffer_days" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
	<p class="description"><?php esc_html_e( 'Empty days kept between two rentals of the same product (for cleaning or handover).', 'rental-booking-for-woocommerce' ); ?></p>
	<?php
}

function rbfw_min_rental_days_field_callback() {
	$value = (int) rbfw_get_option( 'min_rental_days', 1 );
	?>
	<input type="number" min="1" step="1" name="rbfw_min_rental_days" id="rbfw_min_rental_days" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
	<p class="description"><?php esc_html_e( 'Shortest rental period a customer can book.', 'rental-booking-for-woocommerce' ); ?></p>
	<?php
}

function rbfw_max_rental_days_field_callback() {
	$value = (int) rbfw_get_option( 'max_rental_days', 30 );
	?>
	<input type="number" min="1" step="1" name="rbfw_max_rental_days" id="rbfw_max_rental_days" value="<?php echo esc_attr( $value ); ?>" class="small-text" />
	<p class="description"><?php esc_html_e( 'Longest rental period a customer can book.', 'rental-booking-for-woocommerce' ); ?></p>
	<?php
}

function rbfw_delete_data_field_callback() {
	$value = rbfw_get_option( 'delete_data_on_uninstall', 'no' );
	?>
	<label>
		<input type="hidden" name="rbfw_delete_data_on_uninstall" value="no" />
		<input type="checkbox" name="rbfw_delete_data_on_uninstall" id="rbfw_delete_data_on_uninstall" value="yes" <?php checked( $value, 'yes' ); ?> />
		<?php esc_html_e( 'Delete all plugin data when the plugin is uninstalled', 'rental-booking-for-woocommerce' ); ?>
	</label>
	<p class="description"><?php esc_html_e( 'When enabled, uninstalling removes the bookings table and all plugin settings. WooCommerce order data is never deleted.', 'rental-booking-for-woocommerce' ); ?></p>
	<?php
}

function rbfw_enable_admin_email_field_callback() {
	$value = rbfw_get_option( 'enable_admin_email', 'yes' );
	?>
	<label>
		<input type="hidden" name="rbfw_enable_admin_email" value="no" />
		<input type="checkbox" name="rbfw_enable_admin_email" id="rbfw_enable_admin_email" value="yes" <?php checked( $value, 'yes' ); ?> />
		<?php esc_html_e( 'Send an email to the admin when a new booking is placed', 'rental-booking-for-woocommerce' ); ?>
	</label>
	<?php
}

function rbfw_enable_customer_email_field_callback() {
	$value = rbfw_get_option( 'enable_customer_email', 'yes' );
	?>
	<label>
		<input type="hidden" name="rbfw_enable_customer_email" value="no" />
		<input type="checkbox" name="rbfw_enable_customer_email" id="rbfw_enable_customer_email" value="yes" <?php checked( $value, 'yes' ); ?> />
		<?php esc_html_e( 'Send a confirmation email to the customer when a new booking is placed', 'rental-booking-for-woocommerce' ); ?>
	</label>
	<?php
}

function rbfw_admin_email_field_callback() {
	$value = rbfw_get_option( 'admin_email', get_option( 'admin_email' ) );
	?>
	<input type="email" name="rbfw_admin_email" id="rbfw_admin_email" value="<?php echo esc_attr( $value ); ?>" class="regular-text" />
	<p class="description"><?php esc_html_e( 'Booking notifications for the shop admin are sent to this address.', 'rental-booking-for-woocommerce' ); ?></p>
	<?php
}

/**
 * Add the settings page under WooCommerce > Rental Booking.
 */
add_action(
	'admin_menu',
	function () {
		add_submenu_page(
			'woocommerce',
			esc_html__( 'Rental Booking', 'rental-booking-for-woocommerce' ),
			esc_html__( 'Rental Booking', 'rental-booking-for-woocommerce' ),
			'manage_woocommerce',
			'rental-booking-for-woocommerce',
			'rbfw_render_settings_page'
		);
	}
);

/**
 * Render the settings page. Capability is enforced both by the menu
 * registration (manage_woocommerce) and here; the form itself is handled
 * by options.php, which verifies the settings nonce.
 */
function rbfw_render_settings_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'rental-booking-for-woocommerce' ) );
	}
	?>
	<div class="wrap">
		<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
		<form method="post" action="options.php">
			<?php
			settings_fields( 'rbfw_settings' );
			do_settings_sections( 'rbfw_settings' );
			submit_button();
			?>
		</form>
	</div>
	<?php
}
