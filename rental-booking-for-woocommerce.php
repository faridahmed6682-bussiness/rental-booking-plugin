<?php
/**
 * Plugin Name:       Rental Booking for WooCommerce
 * Plugin URI:        https://example.com/rental-booking-for-woocommerce
 * Description:       Let customers book rentals by date range with per-day pricing, deposits and availability checks.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Rental Booking Team
 * Author URI:        https://example.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       rental-booking-for-woocommerce
 * Domain Path:       /languages
 */

/**
 * Rental Booking for WooCommerce.
 *
 * Licensed under the GNU General Public License v2 or later.
 * See LICENSE for the full license text.
 */

defined( 'ABSPATH' ) || exit;

/*
 * Freemius (licensing / Pro upgrades) wiring.
 *
 * The user's Freemius seller account already exists ("Farid's Store",
 * FREE plan) — but NO product has been created in it yet, so there is
 * no real Plugin ID or Public Key. The values below are PLACEHOLDERS
 * on purpose. Once the product is added in the Freemius dashboard
 * (Product -> WordPress Plugin), copy the generated snippet and replace
 * the 'id' and 'public_key' values below. NEVER put a secret key in
 * this file.
 *
 * If the Freemius SDK is missing, the plugin still works fully: all v1
 * features are free and nothing is gated behind a premium plan.
 */
if ( ! function_exists( 'rbfw_fs' ) ) {
	/**
	 * Returns the Freemius instance for this plugin, or false when the
	 * Freemius SDK is not available (the plugin works fully without it).
	 *
	 * @return Freemius|false
	 */
	function rbfw_fs() {
		global $rbfw_fs;

		if ( isset( $rbfw_fs ) ) {
			return $rbfw_fs;
		}

		// plugin_dir_path() is used here because this function runs before
		// the RBFW_PLUGIN_DIR constant is defined below.
		$sdk_start = plugin_dir_path( __FILE__ ) . 'freemius/start.php';

		if ( ! file_exists( $sdk_start ) ) {
			// Freemius SDK not bundled; degrade gracefully.
			$rbfw_fs = false;
			return $rbfw_fs;
		}

		require_once $sdk_start;

		// Placeholder values — replace after creating the product in the
		// Freemius dashboard. See the comment block above this function.
		$rbfw_fs = fs_dynamic_init(
			array(
				'id'                  => '12345',
				'slug'                => 'rental-booking-for-woocommerce',
				'premium_slug'        => 'rental-booking-for-woocommerce-premium',
				'type'                => 'plugin',
				'public_key'          => 'pk_PLACEHOLDER',
				'is_premium'          => false,
				'has_premium_version' => true,
				'has_paid_plans'      => true,
				'is_org_compliant'    => true,
				'menu'                => array(
					'slug' => 'rental-booking-for-woocommerce',
				),
			)
		);

		return $rbfw_fs;
	}
}

// Kick off Freemius (no-op stub / false when the SDK is absent).
rbfw_fs();

/**
 * Plugin constants.
 */
define( 'RBFW_VERSION', '1.0.0' );
define( 'RBFW_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'RBFW_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Load translations.
 */
add_action(
	'init',
	function () {
		load_plugin_textdomain(
			'rental-booking-for-woocommerce',
			false,
			dirname( plugin_basename( __FILE__ ) ) . '/languages'
		);
	}
);

/**
 * Load the plugin's modules. Each require is guarded with file_exists()
 * so a slice that has not landed yet can never fatal the plugin.
 */
$rbfw_modules = array(
	'includes/rbfw-settings.php',
	'includes/rbfw-pricing.php',
	'includes/rbfw-availability.php',
	'includes/rbfw-bookings-table.php',
	'includes/class-wc-product-rental-booking.php',
	'includes/rbfw-product-fields.php',
	'includes/rbfw-cart-checkout.php',
	'includes/rbfw-frontend.php',
	'includes/rbfw-admin-bookings.php',
	'includes/rbfw-emails.php',
);

foreach ( $rbfw_modules as $rbfw_module ) {
	$rbfw_path = RBFW_PLUGIN_DIR . $rbfw_module;
	if ( file_exists( $rbfw_path ) ) {
		require_once $rbfw_path;
	}
}

/**
 * Is WooCommerce active?
 *
 * @return bool
 */
function rbfw_is_woocommerce_active() {
	return class_exists( 'WooCommerce' );
}

/**
 * Admin notice shown when WooCommerce is not active. The plugin bails
 * gracefully: no product-type or cart hooks are registered.
 */
add_action(
	'admin_notices',
	function () {
		if ( rbfw_is_woocommerce_active() ) {
			return;
		}
		?>
		<div class="notice notice-error">
			<p>
				<?php
				printf(
					/* translators: %s: Plugin name. */
					esc_html__( '%s requires WooCommerce to be installed and active. Please install and activate WooCommerce.', 'rental-booking-for-woocommerce' ),
					esc_html__( 'Rental Booking for WooCommerce', 'rental-booking-for-woocommerce' )
				);
				?>
			</p>
		</div>
		<?php
	}
);

/**
 * Default options set on activation.
 *
 * @return array Option name => default value.
 */
function rbfw_default_options() {
	return array(
		'rbfw_buffer_days'              => 0,
		'rbfw_min_rental_days'          => 1,
		'rbfw_max_rental_days'          => 30,
		'rbfw_delete_data_on_uninstall' => 'no',
		'rbfw_enable_admin_email'       => 'yes',
		'rbfw_enable_customer_email'    => 'yes',
		'rbfw_admin_email'              => get_option( 'admin_email' ),
	);
}

/**
 * Activation: create the bookings table, set default options, flush
 * rewrite rules.
 */
register_activation_hook(
	__FILE__,
	function () {
		// Create the bookings table via the table module when present.
		if ( function_exists( 'rbfw_create_bookings_table' ) ) {
			rbfw_create_bookings_table();
		}

		foreach ( rbfw_default_options() as $rbfw_option => $rbfw_value ) {
			if ( false === get_option( $rbfw_option ) ) {
				add_option( $rbfw_option, $rbfw_value );
			}
		}

		flush_rewrite_rules();
	}
);

/**
 * Deactivation: clear scheduled cron jobs and flush rewrite rules.
 * No data is deleted on deactivation.
 */
register_deactivation_hook(
	__FILE__,
	function () {
		$timestamp = wp_next_scheduled( 'rbfw_daily_cleanup' );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, 'rbfw_daily_cleanup' );
		}

		wp_clear_scheduled_hook( 'rbfw_daily_cleanup' );

		flush_rewrite_rules();
	}
);
