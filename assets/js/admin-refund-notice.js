/**
 * AXS Checkout — reposition the reversal (Void/Refund) notice into the
 * WooCommerce refund panel, under the "Refund amount" / "Reason for refund"
 * fields.
 *
 * The notice text (Void vs Refund vs not-available, translations, and the
 * same-day/partial rules) is rendered server-side in
 * WC_AXS_Checkout_Gateway::render_refund_operation_notice() as a hidden
 * template on the order edit screen. This script only MOVES that markup into
 * the refund panel when the merchant opens it — the panel is injected/toggled
 * by WooCommerce's own JS, so there is no server-side hook that renders inside
 * it.
 *
 * @since 1.2.2
 */
(function ($) {
	'use strict';

	if (typeof $ === 'undefined') {
		return;
	}

	var SOURCE = '#axs-refund-op-notice-template';

	/**
	 * Move the notice into the refund panel, just under the reason field.
	 * Idempotent: if it's already inside the panel, do nothing.
	 */
	function placeNotice() {
		var $notice = $(SOURCE);
		if (! $notice.length) {
			return;
		}

		var $panel = $('.wc-order-refund-items');
		if (! $panel.length || ! $panel.is(':visible')) {
			return;
		}

		// Already placed inside the panel — leave it.
		if ($panel.find('.axs-refund-op-notice').length) {
			return;
		}

		var $moved = $notice.find('.axs-refund-op-notice')
			.clone()
			.removeAttr('style')
			.css({
				'margin-top': '10px',
				'margin-bottom': '10px',
				'padding': '8px',
				'background': '#f0f6fc',
				'border-left': '3px solid #2271b1'
			});

		// In WooCommerce's refund panel, #refund_amount and #refund_reason each
		// sit in a wrapping <div>; the Cancel/Refund buttons follow in
		// .refund-actions. Insert the notice right before those action buttons,
		// so it sits under both input fields. Fall back to the reason field's
		// wrapper, then the amount field's wrapper, then the panel itself.
		var $actions = $panel.find('.refund-actions').first();
		var $reasonWrap = $panel.find('#refund_reason').closest('div');
		var $amountWrap = $panel.find('#refund_amount').closest('div');

		if ($actions.length) {
			$actions.before($moved);
		} else if ($reasonWrap.length) {
			$reasonWrap.after($moved);
		} else if ($amountWrap.length) {
			$amountWrap.after($moved);
		} else {
			$panel.append($moved);
		}
	}

	$(function () {
		// The "Refund" button reveals the panel. WooCommerce delegates its own
		// click handler on #woocommerce-order-items and stops propagation, so a
		// handler on document.body never sees the click. Bind on the SAME
		// container so both sibling handlers fire regardless of propagation.
		$('#woocommerce-order-items').on('click', '.refund-items', function () {
			window.setTimeout(placeNotice, 0);
		});

		// Fallback / re-render safety: WooCommerce triggers this on document.body
		// after re-rendering the order items (and refund panel) via AJAX.
		$(document.body).on('wc_order_items_reloaded', function () {
			window.setTimeout(placeNotice, 0);
		});
	});
})(window.jQuery);
