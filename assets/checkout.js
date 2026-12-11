(function () {
	'use strict';
	function init() {
		document.querySelectorAll('.bdpg-copy').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var n = btn.getAttribute('data-number') || '';
				if (navigator.clipboard) navigator.clipboard.writeText(n);
				btn.textContent = 'কপি হয়েছে!';
			});
		});
		document.querySelectorAll('.bdpg-qr').forEach(function (el) {
			var n = el.getAttribute('data-number') || '';
			if (n && typeof QRCode !== 'undefined' && !el.hasChildNodes()) {
				new QRCode(el, { text: n, width: 120, height: 120 });
			}
		});
	}
	document.addEventListener('DOMContentLoaded', init);
	if (document.body) document.body.addEventListener('updated_checkout', init);
})();
