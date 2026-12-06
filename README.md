# Rental Booking for WooCommerce

A WordPress plugin that turns WooCommerce products into rentable items — cars, cameras,
houses, equipment — with date-range booking, per-day pricing, deposits, and an availability
calendar. Built for foreign WooCommerce store owners (English UI). Sold from your own site
via Freemius, **not** CodeCanyon (CodeCanyon is closed to new authors).

- **Plugin slug / text domain:** `rental-booking-for-woocommerce`
- **Version:** 1.0.0
- **Requires:** WordPress 6.5+, PHP 7.4+, WooCommerce
- **License:** GPLv2 or later

## What v1 does

1. **Rental products** — a "Rental Booking" product type in WooCommerce with per-day price,
   optional weekend rate, refundable security deposit (percent or flat, charged at checkout
   in addition to the full rental price and refunded manually by the store after the item is
   returned), min/max rental days, buffer days.
2. **Availability calendar** — already-booked dates are blocked; double-booking is guarded
   against (confirmed/paid/processing bookings block their dates, availability is re-checked
   at checkout and again when an admin approves a booking). Pending (unpaid) bookings do not
   block dates, and two checkouts at the exact same moment can still race — see Known
   limitations.
3. **Date-range picker** — customers pick pickup/return dates on the product page and see the
   live price (days × per-day price, weekend days at the weekend rate) and deposit.
4. **Bookings in WP admin** — WooCommerce → Rental Bookings: list, filter, approve / cancel,
   booking detail view.
5. **Email notifications** — admin + customer emails on booking created / confirmed / cancelled.
6. **Shortcode** — `[rental_booking_form product_id="123"]` shows the booking form anywhere.
7. **Settings page** — WooCommerce → Rental Booking (buffer days, defaults, email toggles,
   delete-data-on-uninstall).
8. **Translation-ready** — full text domain + `.pot` file (140 strings); GPL license headers on
   every plugin PHP file.

## Why it can sell (what the research found)

- The official WooCommerce Bookings costs **$249/year** and deposits cost another **$219/year**
  as a separate extension — and it is rated only 2.7/5. Almost every incumbent sells deposits,
  seasonal pricing, calendars and contracts as separate paid add-ons.
- **This plugin includes the deposit in v1 at one price, with no add-ons needed.**
- The budget rental leader (RnB, ~12,000 sales) was reported as delisted from CodeCanyon in
  late 2026 — a gap at the low end of the market.
- Closest cheap competitor with deposits included is Smart Rentals at $49/year (small, limited
  calendar sync).

**Suggested price: $79–$99/year for one site, or $149 lifetime.** Start with a genuinely
usable free version on WordPress.org (all v1 features free) and sell Pro later (iCal/Airbnb
sync, late-return fees, PDF rental agreement) — do not lock v1 features behind payment.

## Install (on a test WordPress site)

1. You need a WordPress site with **WooCommerce installed and active**.
2. Copy this whole `rental-booking-plugin` folder to `wp-content/plugins/` and rename the
   folder to `rental-booking-for-woocommerce` (or zip it and upload via Plugins → Add New →
   Upload Plugin).
3. Activate **Rental Booking for WooCommerce** in Plugins. The bookings table is created on
   activation. If WooCommerce is not active, the plugin shows a notice and does nothing.
4. Go to **WooCommerce → Rental Booking** (settings) and check the defaults.
5. Create a product: Products → Add New → Product data → **Rental Booking**. Set the per-day
   price, deposit, min/max days. Publish.

## How to test (exact steps — live WordPress testing is still owed)

There is no WordPress runtime in the build sandbox, so these steps were **not** run yet.
Run them on a test site:

1. Create a rental product (e.g. "Camera Rental", $25/day, 20% deposit, min 1 day, max 30 days).
2. Open the product page: pick dates, check the live price math (e.g. 3 days = $75,
   deposit $15). Try an invalid range (return before pickup) — it must be refused.
3. Add to cart: the cart must show the dates, days and deposit as a separate fee line.
4. Check out with a test order: the order must carry the rental dates/deposit as order
   item meta, and the booking must appear in **WooCommerce → Rental Bookings** as pending.
5. Pay (test gateway) — or move a BACS/manual order to Processing or On-hold: the booking
   should become confirmed, and the customer should get exactly one "confirmed" email. In
   admin, approve/cancel a booking and check the customer email arrives (approve a booking
   whose dates were taken meanwhile must be refused, not double-booked).
6. Try booking the **same dates again** on the product page — it must be blocked.
7. Test the shortcode on a page: `[rental_booking_form product_id="<id>"]`.
8. Check emails land (admin + customer) and that cancelling an order cancels its booking.
9. Deactivate (data must stay) → reactivate → uninstall with the delete-data setting off
   (bookings table must stay) and on (it must be dropped, order data untouched).

## Connect your Freemius account (to sell it)

Your seller account **already exists** — do not create another one:

- Store: **"Farid's Store"**, FREE plan, type: WordPress Plugin
- **No product created yet** — this plugin will be the first.

Steps:

1. Sign in to https://dashboard.freemius.com/ with that account.
2. **Add Product → WordPress Plugin**, name "Rental Booking", slug
   `rental-booking-for-woocommerce`. This gives you the **Plugin ID** and **Public Key**.
3. Open the product → **SDK Integration**, copy the auto-generated snippet.
4. In `rental-booking-for-woocommerce.php`, replace the two placeholders with your values:
   `'id' => '12345'` → your Plugin ID, `'public_key' => 'pk_PLACEHOLDER'` → your Public Key.
   Never put the Secret Key (`sk_…`) in the code — it is for sandbox/dev only.
5. **Before you can be paid:** your billing info is already completed in the dashboard
   (verified saved). The payout method is still not set: Freemius locks payout changes
   from the 1st to the 10th of each month, so you can only set it from **11 Dec 2026**;
   no payout email entered yet. Consider turning on two-step auth.
6. Plans & Pricing: keep the Free plan; add a paid plan (e.g. "Pro", $79–$99/year) when you
   have Pro features. The v1 code has **no premium-gated features** — everything in v1 is
   free, which WordPress.org requires.

## What is tested vs what is still owed

**Tested here (this sandbox):**

- `php -l` clean on all 16 plugin PHP files; `node --check` clean on the picker JS.
- Pure-logic unit tests: **163 checks passed, 0 failed** (`php tests/run-tests.php`) —
  105 assertions across 58 test cases: day counting, weekend pricing, deposit math, date
  validation, overlap logic, availability with buffer days and cancelled-not-blocking,
  availability exclusion (a booking never blocks itself), fail-closed availability on a
  database error, the bookings-table `id` filter, and DST-safe day counting.
- No duplicate function definitions; no secrets/keys in code; every PHP file has the
  `ABSPATH` guard; all cross-slice function calls resolve to exactly one definition.

**Still owed (needs a live WordPress + WooCommerce install):**

- The 9 test steps above (product page, cart, checkout, deposit fee, emails, double-booking
  block, shortcode, uninstall behaviour).
- WordPress.org Plugin Check (PCP) + PHPCS/WPCS scan before any wordpress.org submission.
- Freemius snippet replacement with the real Plugin ID / Public Key from your dashboard.

## Known limitations (v1)

- `pending` (unpaid) bookings do **not** block dates — only confirmed/paid/processing do.
  Two customers could hold the same dates until one pays; checkout re-checks, so the second
  payer is refused, but the first unpaid hold does not block the calendar. Two checkouts at
  the exact same moment can still race past the re-check. (Fix in v1.1: count pending
  bookings as blocking with a short expiry.)
- Deposit refunds are manual: the store refunds the deposit after the item is returned and
  checked. The plugin never refunds automatically and never changes the order status when a
  booking is cancelled from admin (it only leaves an order note).
- Rental quantity is not forced to 1 — quantity multiplies the line total and the deposit fee
  (correct for multi-unit rentals, but a single-item rental should set quantity 1).
- If two `[rental_booking_form]` shortcodes for different products share one page, the
  pre-loaded booked-dates list covers only the first product (live availability via AJAX
  still works per form).
- No iCal/Airbnb sync, no late-return fees, no PDF rental agreement yet — planned Pro
  features, not in v1.
