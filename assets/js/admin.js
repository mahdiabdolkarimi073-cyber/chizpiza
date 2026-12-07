(function () {
	'use strict';

	document.addEventListener('DOMContentLoaded', function () {
		var textarea = document.getElementById('perexp_sms_default_text');
		var preview = document.getElementById('perexp-sms-preview');

		if (textarea && preview) {
			var sampleValues = {
				'{user_name}': 'کاربر نمونه',
				'{phone}': '09123456789',
				'{ad_title}': 'آگهی نمونه',
				'{plan_name}': 'پلن ۳ ماهه',
				'{start_date}': '۱۴۰۵/۰۸/۱۶',
				'{expiry_date}': '۱۴۰۵/۱۱/۱۶',
				'{site_name}': (window.perexpAdmin && window.perexpAdmin.siteName) || 'سایت من'
			};

			function renderPreview() {
				var text = textarea.value;
				Object.keys(sampleValues).forEach(function (key) {
					text = text.split(key).join(sampleValues[key]);
				});
				preview.textContent = text;
			}

			textarea.addEventListener('input', renderPreview);
			renderPreview();
		}

		document.querySelectorAll('.perexp-var').forEach(function (btn) {
			btn.addEventListener('click', function () {
				if (!textarea) { return; }
				var insert = btn.getAttribute('data-var');
				var start = textarea.selectionStart || textarea.value.length;
				var end = textarea.selectionEnd || textarea.value.length;
				textarea.value = textarea.value.slice(0, start) + ' ' + insert + textarea.value.slice(end);
				textarea.dispatchEvent(new Event('input'));
				textarea.focus();
			});
		});

		// بستن پنجره‌های شناور (details) با کلیک بیرون از آن‌ها.
		document.addEventListener('click', function (e) {
			document.querySelectorAll('details.perexp-details[open]').forEach(function (d) {
				if (!d.contains(e.target)) { d.removeAttribute('open'); }
			});
		});
	});
})();
