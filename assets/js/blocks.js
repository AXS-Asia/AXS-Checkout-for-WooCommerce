/**
 * AXS Checkout — WooCommerce Blocks (block checkout) payment method.
 *
 * Registers the AXS gateway with the block-based Checkout so it appears
 * alongside other payment methods. AXS is a redirect (hosted page) gateway,
 * so there are no on-site card fields — the content is just a short
 * description; the actual redirect happens server-side in process_payment().
 *
 * Plain JS using the global `wc` and `wp` objects (no build step required).
 *
 * @since 1.2.0
 */
(function (wc, wp) {
	'use strict';

	if (! wc || ! wc.wcBlocksRegistry || ! wp || ! wp.element) {
		return;
	}

	var registerPaymentMethod = wc.wcBlocksRegistry.registerPaymentMethod;
	var createElement = wp.element.createElement;
	var decodeEntities = ( wp.htmlEntities && wp.htmlEntities.decodeEntities ) || function ( s ) { return s; };
	var getSetting = ( wc.wcSettings && wc.wcSettings.getSetting ) || function () { return {}; };

	var settings = getSetting('axs_checkout_data', {});
	var title = decodeEntities(settings.title || 'AXS Checkout');
	var description = decodeEntities(settings.description || 'Secure and seamless online payments');
	var testmode = !! settings.testmode;

	/**
	 * Label shown in the payment method list (text + icon).
	 */
	var Label = function () {
		var children = [ createElement('span', { key: 'axs-label' }, title) ];
		if (settings.icon) {
			children.push(
				createElement('img', {
					key: 'axs-icon',
					src: settings.icon,
					alt: title,
					style: { marginLeft: '8px', maxHeight: '24px', float: 'right' }
				})
			);
		}
		return createElement(wp.element.Fragment, {}, children);
	};

	/**
	 * Content shown when the method is selected. AXS redirects off-site,
	 * so we only show a short description (+ a test-mode note).
	 */
	var Content = function () {
		var lines = [ createElement('p', { key: 'axs-desc' }, description) ];
		if (testmode) {
			lines.push(
				createElement(
					'p',
					{ key: 'axs-testmode', style: { fontStyle: 'italic' } },
					'AXS Checkout is currently in test mode. You can use test credentials to make test payments.'
				)
			);
		}
		return createElement(wp.element.Fragment, {}, lines);
	};

	registerPaymentMethod({
		name: 'axs_checkout',
		label: createElement(Label, null),
		content: createElement(Content, null),
		edit: createElement(Content, null),
		canMakePayment: function () { return true; },
		ariaLabel: title,
		supports: {
			features: ( settings.supports && settings.supports.length ) ? settings.supports : [ 'products' ]
		}
	});
})(window.wc, window.wp);
