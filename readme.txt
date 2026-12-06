=== Rental Booking for WooCommerce ===
Contributors: your-wporg-username
Tags: rental, booking, woocommerce, availability, deposit
Requires at least: 6.5
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let customers book products by date range, with per-day pricing, deposits and live availability checks.

== Description ==

Rental Booking for WooCommerce turns WooCommerce products into bookable rentals. Customers pick a start and end date, see the price for the whole period, and check out through your normal WooCommerce checkout.

* Date-range booking with a per-day price
* Live availability checks that guard against double-booking (confirmed bookings block their dates; availability is re-checked at checkout and again when the shop approves a booking)
* Buffer days between rentals (for cleaning or handover)
* Minimum and maximum rental lengths
* Refundable security deposit (charged at checkout in addition to the full rental price; refunded manually by the store after the item is returned)
* Bookings stored in their own database table and linked to orders
* Email notifications for the shop admin and the customer
* Settings under WooCommerce > Rental Booking

Who is it for? Shops that rent out equipment, vehicles, tools, costumes, holiday homes — anything that is booked for a period and then returned.

This plugin requires WooCommerce. It will not work without it.

Freemius powers licensing and future Pro upgrades. All features in version 1.0.0 are free; no feature is locked behind a paid plan.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` or install it from the WordPress plugin screen.
2. Activate the plugin through the Plugins screen.
3. Make sure WooCommerce is installed and active.
4. Go to WooCommerce > Rental Booking and set your buffer days, rental limits and email options.
5. Edit a product, choose the Rental Booking product type, and set its daily price and deposit.

== Frequently Asked Questions ==

= Does it work without WooCommerce? =

No. WooCommerce is required: products, cart, checkout and payments are all handled by WooCommerce. If WooCommerce is not active, the plugin shows an admin notice and does nothing else.

= Where are bookings stored? =

In a dedicated database table (`wp_rbfw_bookings`) and linked to the WooCommerce order that paid for them. Booking details are also kept as product and order meta.

= How do deposits work? =

Set a deposit amount or percentage on the rental product. The customer pays the full rental price at checkout, plus the refundable security deposit on top of it. The deposit is refunded by the store after the item is returned and checked — refunds are manual, not automatic, and there is no "pay part now, rest later" flow: the whole rental price is charged at checkout.

= What happens to my data if I uninstall the plugin? =

Nothing, unless you turn on "Delete data on uninstall" under WooCommerce > Rental Booking. With that option on, the bookings table, the plugin's settings and its own `_rbfw_` meta are removed. WooCommerce order data is never deleted.

== Screenshots ==

1. Date picker on the rental product page, showing the total price for the selected period.
2. Bookings list in the WordPress admin, with order, dates and status.

== Changelog ==

= 1.0.0 =
* First release: date-range rentals, per-day pricing, deposits, availability checks, buffer days, admin and customer emails.

== Upgrade Notice ==

= 1.0.0 =
First release — no upgrade steps needed.
