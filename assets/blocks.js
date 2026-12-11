(function () {
	'use strict';
	var registry = window.wc && window.wc.wcBlocksRegistry;
	var settings = window.wc && window.wc.wcSettings;
	if (!registry || !settings) return;
	(window.bdpgBlockIds || ['bdpg_bkash', 'bdpg_nagad', 'bdpg_rocket']).forEach(function (name) {
		var data = settings.getSetting(name + '_data', {});
		var Content = function () {
			return wp.element.createElement('div', null,
				wp.element.createElement('p', null, (data.description || '') + ' নম্বর: ' + (data.number || '')),
				wp.element.createElement('p', null, 'পেমেন্টের পর অর্ডার নোটে TrxID লিখুন, অথবা অর্ডারের পর দোকানে জানান।')
			);
		};
		registry.registerPaymentMethod({
			name: name,
			label: data.title || name,
			content: wp.element.createElement(Content),
			edit: wp.element.createElement(Content),
			canMakePayment: function () { return true; },
			ariaLabel: data.title || name,
			supports: { features: data.supports || ['products'] }
		});
	});
})();
