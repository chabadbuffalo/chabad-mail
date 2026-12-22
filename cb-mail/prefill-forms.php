<?php
/**
 * Prefill: Gravity Forms on this site fill in name, email, phone and address when someone arrives from a Chabad Mail link.
 * A Chabad Mail link to our site carries ?cbm=<token> (prefill.php adds it in the /m/c/ redirect). This small script
 * asks /m/p/<token> what we know (CiviCRM) and fills the EMPTY fields of every Gravity Form on the page:
 * name, email, phone, address, city, and "How did you find us?" = Email. The token is removed from the address bar and
 * kept for this browser tab only (sessionStorage), so a form one click further also fills in. Same script for everyone
 * (safe for the page cache); nothing happens without a token.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'wp_footer', function () {
	if ( is_admin() ) return;
	?>
<script id="cbm-prefill">
(function () {
	var K = 'cbm_pf', t = null, q = new URLSearchParams(location.search);
	if (/^[A-Za-z0-9]{20}$/.test(q.get('cbm') || '')) {
		t = q.get('cbm'); q.delete('cbm');
		try { sessionStorage.setItem(K, t); } catch (e) {}
		try { history.replaceState(null, '', location.pathname + (q.toString() ? '?' + q : '') + location.hash); } catch (e) {}
	} else { try { t = sessionStorage.getItem(K); } catch (e) {} }
	if (!t || !document.querySelector('.gform_wrapper, form[id^="gform_"]')) return;
	var P = null, noted = {};
	function set(el, v) {
		if (!el || !v || el.disabled || el.readOnly || el.type === 'hidden' || (el.value && el.tagName !== 'SELECT')) return false;
		if (el.closest('.gfield--type-honeypot, .gform_validation_container')) return false;
		if (el.tagName === 'SELECT') {
			if (el.selectedIndex > 0 && el.value) return false;
			var o = [].find.call(el.options, function (o) { return v.some ? v.some(function (x) { return x && (o.value.toLowerCase() === x.toLowerCase() || o.text.toLowerCase() === x.toLowerCase()); }) : false; });
			if (!o) return false; el.value = o.value;
		} else el.value = v;
		el.dispatchEvent(new Event('input', { bubbles: true })); el.dispatchEvent(new Event('change', { bubbles: true }));
		return true;
	}
	function phone(p) { var d = (p || '').replace(/\D/g, ''); if (d.length === 11 && d[0] === '1') d = d.slice(1); return d.length === 10 ? '(' + d.slice(0, 3) + ') ' + d.slice(3, 6) + '-' + d.slice(6) : p; }
	function lab(f) { var l = f.querySelector('.gfield_label, legend'); return l ? l.textContent.replace(/\(.*?\)|\*/g, '').trim().toLowerCase() : ''; }
	function fill() {
		if (!P) return;
		var full = [P.first, P.last].filter(Boolean).join(' ');
		document.querySelectorAll('form[id^="gform_"]').forEach(function (form) {
			var n = 0, fid = form.id.replace('gform_', '');
			form.querySelectorAll('.gfield').forEach(function (f) {
				var ins = f.querySelectorAll('input, select'), L = lab(f), by = function (s) { return f.querySelector('[id$="_' + s + '"]'); };
				if (f.classList.contains('gfield--type-name')) {
					if (ins.length === 1) n += set(ins[0], full); else { n += set(by('3'), P.first); n += set(by('6'), P.last); }
				} else if (f.classList.contains('gfield--type-email')) ins.forEach(function (i) { n += set(i, P.email); });
				else if (f.classList.contains('gfield--type-phone')) n += set(ins[0], phone(P.phone));
				else if (f.classList.contains('gfield--type-address')) {
					n += set(by('1'), P.address); n += set(by('3'), P.city); n += set(by('5'), P.zip);
					var st = by('4'); if (st) n += set(st, st.tagName === 'SELECT' ? [P.state_name, P.state] : (P.state_name || P.state));
				} else if (f.classList.contains('gfield--type-text') && ins.length === 1) {
					if (/^first name/.test(L)) n += set(ins[0], P.first);
					else if (/^last name/.test(L)) n += set(ins[0], P.last);
					else if (/^(your |full )?name$/.test(L)) n += set(ins[0], full);
					else if (/city/.test(L)) n += set(ins[0], P.city);
				} else if (f.classList.contains('gfield--type-radio') && /how did you (find|hear)/.test(L)) {
					var r = [].find.call(f.querySelectorAll('input[type=radio]'), function (r) { return /^e-?mail$/i.test(r.value); });
					if (r && !f.querySelector('input[type=radio]:checked')) { r.checked = true; r.dispatchEvent(new Event('change', { bubbles: true })); n++; }
				}
			});
			if (n && P.first && !noted[fid]) {
				noted[fid] = 1;
				var d = document.createElement('p'); d.className = 'cbm-filled';
				d.textContent = 'Hi ' + P.first + '! We filled in what we have. Please check it before you send.';
				d.style.cssText = 'margin:0 0 14px;padding:10px 14px;border-radius:10px;background:#fbf3df;border:1px solid #efdcae;color:#5a4410;font-size:15px;line-height:1.45';
				form.parentNode.insertBefore(d, form);
			}
		});
	}
	fetch('/m/p/' + t, { credentials: 'omit', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
		if (!d || !d.ok) { try { sessionStorage.removeItem(K); } catch (e) {} return; }
		P = d; fill();
		document.addEventListener('gform/post_render', fill);
		if (window.jQuery) jQuery(document).on('gform_post_render', function () { setTimeout(fill, 30); });
	}).catch(function () {});
})();
</script>
	<?php
}, 99 );
