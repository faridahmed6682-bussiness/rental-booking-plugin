/**
 * Rental booking date picker (vanilla JS, no dependencies).
 *
 * For every .rbfw-booking-fields block on the page:
 * - keeps the end date after the start date (min = start + 1 day),
 * - checks the chosen range against the localised booked ranges
 *   (half-open intervals: a booking occupies [start, end)),
 * - calls the rbfw_check_availability AJAX endpoint for a live
 *   days / subtotal / deposit quote,
 * - disables the form's submit button while the dates are unavailable.
 *
 * Server-side validation in rbfw-cart-checkout.php is always the authority;
 * this script is only a convenience. If the localised rbfwPicker object is
 * missing, the script still does basic date checks and leaves the button
 * enabled so checkout can validate.
 */
(function () {
	'use strict';

	function ready(fn) {
		if (document.readyState !== 'loading') {
			fn();
		} else {
			document.addEventListener('DOMContentLoaded', fn);
		}
	}

	ready(function () {
		var blocks = document.querySelectorAll('.rbfw-booking-fields');
		if (!blocks.length) {
			return;
		}
		blocks.forEach(function (block) {
			initBlock(block);
		});
	});

	function initBlock(block) {
		var startInput = block.querySelector('.rbfw-start-date');
		var endInput = block.querySelector('.rbfw-end-date');
		var summary = block.querySelector('.rbfw-price-summary');
		var daysEl = block.querySelector('.rbfw-days');
		var subtotalEl = block.querySelector('.rbfw-subtotal');
		var depositEl = block.querySelector('.rbfw-deposit');
		var msgEl = block.querySelector('.rbfw-availability');
		var productId = block.getAttribute('data-product-id');
		var form = block.closest('form');
		var submitBtn = form ? form.querySelector('button[type="submit"], input[type="submit"]') : null;

		var cfg = window.rbfwPicker || {};
		var ajaxUrl = cfg.ajaxUrl || '';
		var nonce = cfg.nonce || '';
		var booked = Array.isArray(cfg.booked) ? cfg.booked : [];
		var i18n = cfg.i18n || {};

		var t = function (key, fallback) {
			return i18n[key] || fallback;
		};

		function setMessage(text, ok) {
			if (!msgEl) {
				return;
			}
			msgEl.textContent = text || '';
			msgEl.classList.toggle('ok', !!ok && !!text);
			msgEl.classList.toggle('not-ok', !ok && !!text);
		}

		function setSubmitEnabled(enabled) {
			if (submitBtn) {
				submitBtn.disabled = !enabled;
			}
		}

		function showSummary(data) {
			if (!summary) {
				return;
			}
			if (daysEl) {
				daysEl.textContent = t('days', 'Days') + ': ' + data.days;
			}
			if (subtotalEl) {
				// subtotal_html / deposit_html are server-rendered price HTML
				// (wc_price() output from our own AJAX endpoint), so they
				// are inserted as HTML — textContent would show literal tags.
				subtotalEl.innerHTML = t('subtotal', 'Rental total') + ': ' + (data.subtotal_html || data.subtotal);
			}
			if (depositEl) {
				depositEl.innerHTML = data.deposit > 0
					? t('deposit', 'Refundable deposit') + ': ' + (data.deposit_html || data.deposit)
					: '';
			}
			summary.hidden = false;
		}

		function hideSummary() {
			if (summary) {
				summary.hidden = true;
			}
		}

		// Half-open overlap: booking [start, end) occupies nights start..end-1,
		// so a new rental starting on another booking's end day is fine.
		function overlapsBooked(start, end) {
			return booked.some(function (range) {
				if (!range || !range.start || !range.end) {
					return false;
				}
				return start < range.end && range.start < end;
			});
		}

		function addDays(dateStr, n) {
			var d = new Date(dateStr + 'T00:00:00');
			d.setDate(d.getDate() + n);
			return d.toISOString().slice(0, 10);
		}

		function onChange() {
			var start = startInput.value;
			var end = endInput.value;

			if (start) {
				// End must be at least the day after start.
				endInput.min = addDays(start, 1);
				if (end && end <= start) {
					endInput.value = '';
					end = '';
				}
			}

			if (!start || !end) {
				hideSummary();
				setMessage('', true);
				setSubmitEnabled(true);
				return;
			}

			if (end <= start) {
				hideSummary();
				setMessage(t('endAfterStart', 'The end date must be after the start date.'), false);
				setSubmitEnabled(false);
				return;
			}

			if (overlapsBooked(start, end)) {
				hideSummary();
				setMessage(t('booked', 'Those dates overlap an existing booking. Please choose different dates.'), false);
				setSubmitEnabled(false);
				return;
			}

			if (!ajaxUrl || !nonce) {
				// No AJAX available: leave the button enabled; the server
				// validates on add-to-cart.
				hideSummary();
				setMessage('', true);
				setSubmitEnabled(true);
				return;
			}

			setMessage(t('checking', 'Checking availability…'), true);

			var body = new URLSearchParams({
				action: 'rbfw_check_availability',
				nonce: nonce,
				product_id: productId,
				start: start,
				end: end
			});

			fetch(ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body
			})
				.then(function (resp) { return resp.json(); })
				.then(function (json) {
					// Ignore stale responses if the user changed dates mid-flight.
					if (startInput.value !== start || endInput.value !== end) {
						return;
					}
					if (!json || !json.success || !json.data) {
						hideSummary();
						setMessage(t('error', 'Could not check availability. Please try again.'), false);
						setSubmitEnabled(true);
						return;
					}
					var data = json.data;
					if (data.available) {
						showSummary(data);
						setMessage(data.message || t('available', 'Available for the selected dates.'), true);
						setSubmitEnabled(true);
					} else {
						hideSummary();
						setMessage(data.message || t('unavailable', 'Not available for those dates.'), false);
						setSubmitEnabled(false);
					}
				})
				.catch(function () {
					hideSummary();
					setMessage(t('error', 'Could not check availability. Please try again.'), false);
					// Never trap the user: server validation is the backstop.
					setSubmitEnabled(true);
				});
		}

		startInput.addEventListener('change', onChange);
		endInput.addEventListener('change', onChange);
	}
})();
