(function () {
	'use strict';

	var cfg = window.SOOCH;
	if (!cfg || !window.fetch || !cfg.ajax) {
		return;
	}

	var doc = document;
	var originalTitle = doc.title;
	var s = {
		prev: null,          // last state seen for the product on this page
		variation: 0,        // selected variation id
		bar: null,
		barEnd: null,
		endedTimer: null,
		notice: null,
		noticeKind: null,
		heldEnd: null,
		single: false,
		other: null,
		left: 0,
		timer: null,
		expiredPoll: false,
		mode: 'full',        // 'light' for a shopper who waits: a cheap check, no WooCommerce load
		code: 0,             // 0 open, 1 low, 2 held, as last seen
		nextLight: 0,
		fullAt: 0,
		lightFails: 0,
		skew: 0,             // light and full answers disagreed this many times in a row
		noLightUntil: 0
	};

	function hasCart() {
		return /(?:^|;\s*)woocommerce_items_in_cart=/.test(doc.cookie);
	}

	function codeOf(state) {
		return state === 'held' ? 2 : (state === 'low' ? 1 : 0);
	}

	function pad(n) {
		return (n < 10 ? '0' : '') + n;
	}

	function fmt(sec) {
		sec = Math.max(0, Math.floor(sec));
		return pad(Math.floor(sec / 60)) + ':' + pad(sec % 60);
	}

	function make(cls) {
		var n = doc.createElement('div');
		n.className = cls;
		n.setAttribute('role', 'status');
		n.setAttribute('aria-live', 'polite');
		return n;
	}

	function time(sec) {
		return '<b>' + fmt(sec) + '</b>';
	}

	// ---------------------------------------------------------------- page elements

	function anchor() {
		for (var i = 0; i < cfg.anchors.length; i++) {
			var n = doc.querySelector(cfg.anchors[i]);
			if (n) {
				return n;
			}
		}
		return null;
	}

	function placeNotice(n) {
		var a = anchor();
		if (a && a.tagName !== 'MAIN' && a.parentNode) {
			a.parentNode.insertBefore(n, a);
		} else if (a) {
			a.insertBefore(n, a.firstChild);
		} else {
			n.classList.add('sooch-floating');
			doc.body.appendChild(n);
		}
	}

	function removeNotice() {
		if (s.notice && s.notice.parentNode) {
			s.notice.parentNode.removeChild(s.notice);
		}
		s.notice = null;
		s.noticeKind = null;
		doc.title = originalTitle;
	}

	// The add button of the product on this page. Not the buttons of related or other products in lists.
	function addButtons() {
		var list = doc.querySelectorAll('.single_add_to_cart_button, .wp-block-woocommerce-add-to-cart-form button[type="submit"], .wc-block-components-product-button__button');
		var out = [];
		for (var i = 0; i < list.length; i++) {
			if (!list[i].closest('.related, .upsells, .up-sells, .cross-sells, .products, .wp-block-woocommerce-related-products, .wp-block-woocommerce-product-collection, .wp-block-query, .wc-block-product, .wc-block-grid, .wp-block-woocommerce-product-template')) {
				out.push(list[i]);
			}
		}
		return out;
	}

	// While the item is held, the add button is off and the "in stock" line is hidden.
	function lockButtons(on) {
		doc.body.classList.toggle('sooch-is-held', on);
		var list = addButtons();
		for (var i = 0; i < list.length; i++) {
			var b = list[i];
			if (on) {
				if (b.getAttribute('data-sooch-was') === null) {
					b.setAttribute('data-sooch-was', b.disabled ? '1' : '0');
				}
				b.disabled = true;
				b.setAttribute('aria-disabled', 'true');
				b.classList.add('sooch-disabled');
			} else if (b.getAttribute('data-sooch-was') !== null) {
				if (b.getAttribute('data-sooch-was') === '0') {
					b.disabled = false;
					b.removeAttribute('aria-disabled');
				}
				b.removeAttribute('data-sooch-was');
				b.classList.remove('sooch-disabled');
			}
		}
	}

	function currentVariation() {
		var i = doc.querySelector('form.variations_form input[name="variation_id"], input.variation_id');
		return i ? parseInt(i.value, 10) || 0 : 0;
	}

	// ---------------------------------------------------------------- the bar (the holder)

	function paintBar() {
		if (!s.bar || !s.barEnd || s.bar.classList.contains('sooch-bar-ended')) {
			return;
		}
		s.bar.innerHTML = cfg.i18n.reserved.replace('%s', time((s.barEnd - Date.now()) / 1000));
	}

	function setBar(info) {
		if (!info) {
			if (s.bar && !s.bar.classList.contains('sooch-bar-ended') && s.bar.parentNode) {
				s.bar.parentNode.removeChild(s.bar);
				s.bar = null;
			}
			s.barEnd = null;
			return;
		}
		if (s.bar && s.bar.classList.contains('sooch-bar-ended')) {
			s.bar.classList.remove('sooch-bar-ended');
			clearTimeout(s.endedTimer);
		}
		s.barEnd = Date.now() + info.expires_in * 1000;
		if (!s.bar) {
			s.bar = make('sooch-bar');
			doc.body.insertBefore(s.bar, doc.body.firstChild);
		}
		paintBar();
	}

	function barEnded() {
		s.barEnd = null;
		if (!s.bar) {
			return;
		}
		s.bar.classList.add('sooch-bar-ended');
		s.bar.textContent = cfg.i18n.ended;
		clearTimeout(s.endedTimer);
		s.endedTimer = setTimeout(function () {
			if (s.bar && s.bar.parentNode) {
				s.bar.parentNode.removeChild(s.bar);
			}
			s.bar = null;
		}, 12000);
	}

	// ---------------------------------------------------------------- notices on the product page

	function paintNotice() {
		if (!s.notice) {
			return;
		}
		var html = '';
		if (s.noticeKind === 'held') {
			if (s.heldEnd) {
				html = (s.single ? cfg.i18n.held : cfg.i18n.heldMany).replace('%s', time((s.heldEnd - Date.now()) / 1000));
			} else {
				html = s.single ? cfg.i18n.heldNoTime : cfg.i18n.heldManyNoTime;
			}
			s.notice.innerHTML = '<span class="sooch-ico">&#9203;</span><span>' + html + '</span>';
		} else if (s.noticeKind === 'low') {
			html = cfg.i18n.low.replace('%d', '<b>' + s.left + '</b>');
			if (s.heldEnd) {
				html += ' ' + time((s.heldEnd - Date.now()) / 1000);
			}
			s.notice.innerHTML = '<span class="sooch-ico">&#8505;</span><span>' + html + '</span>';
		}
	}

	function showKind(kind) {
		if (s.noticeKind !== kind) {
			removeNotice();
			s.notice = make('sooch-notice sooch-' + kind);
			s.noticeKind = kind;
			placeNotice(s.notice);
		}
		paintNotice();
	}

	function clickThemeButton() {
		var list = addButtons();
		if (list.length) {
			lockButtons(false);
			list[0].click();
		}
	}

	// Second Chance: the item was held, and now it is free.
	function showFree() {
		removeNotice();
		var n = make('sooch-notice sooch-free');
		var ico = doc.createElement('span');
		ico.className = 'sooch-ico';
		ico.innerHTML = '&#10003;';
		var txt = doc.createElement('span');
		txt.innerHTML = '<b>' + cfg.i18n.freeTitle + '</b> ' + cfg.i18n.freeText;
		n.appendChild(ico);
		n.appendChild(txt);

		var btn = doc.createElement('a');
		btn.className = 'sooch-btn';
		btn.textContent = cfg.i18n.addNow;
		if (cfg.addUrl && !cfg.isVariable) {
			btn.href = cfg.addUrl;
		} else {
			btn.href = '#';
			btn.addEventListener('click', function (e) {
				e.preventDefault();
				clickThemeButton();
			});
		}
		n.appendChild(btn);

		s.notice = n;
		s.noticeKind = 'free';
		placeNotice(n);
		doc.title = '✓ ' + originalTitle;
	}

	// ---------------------------------------------------------------- apply an answer

	function apply(d) {
		if (!d || !d.enabled) {
			return;
		}
		setBar(d.bar);

		if (!cfg.productId) {
			s.prev = d.state;
			return;
		}

		s.single = !!d.single;
		s.other = d.other;
		s.heldEnd = d.other && d.other.free_in !== null && d.other.free_in !== undefined ? Date.now() + d.other.free_in * 1000 : null;
		s.expiredPoll = false;

		if (d.state === 'held') {
			showKind('held');
			lockButtons(true);
		} else {
			lockButtons(false);
			if (d.state === 'mine') {
				removeNotice();
			} else if (d.state === 'low') {
				s.left = d.left;
				showKind('low');
			} else if (s.prev === 'held' || d.was_waiting) {
				showFree();
			} else if (s.noticeKind === 'held' || s.noticeKind === 'low') {
				removeNotice();
			}
		}
		s.prev = d.state;
	}

	// ---------------------------------------------------------------- polling
	// Full check: WooCommerce session, holds, our own bar. Light check: one small file, no cookies,
	// only "is this item held?". A waiting shopper uses light checks and a full check once a minute.

	function schedule() {
		// A page with no product and no hold needs no more checks.
		if (!cfg.productId && !s.barEnd) {
			return;
		}
		var wait;
		if (s.mode === 'light') {
			wait = s.nextLight || cfg.pollHeld;
		} else if (s.prev === 'held') {
			wait = cfg.slowHeld;   // held for an unpaid order: only the full check can see it end
		} else {
			wait = cfg.pollIdle;
		}
		wait = wait * (0.85 + Math.random() * 0.3); // spread the load of many waiting shoppers
		if (doc.hidden) {
			wait = wait * 3;
		}
		clearTimeout(s.timer);
		s.timer = setTimeout(poll, wait);
	}

	function chooseMode(d) {
		s.code = codeOf(d.state);
		var heldByUs = d.state === 'held' && d.other && d.other.free_in !== null && d.other.free_in !== undefined;
		s.mode = cfg.pollUrl && cfg.productId && s.lightFails < 3 && Date.now() >= s.noLightUntil && (d.state === 'open' || d.state === 'low' || heldByUs) ? 'light' : 'full';
	}

	function fullPoll() {
		clearTimeout(s.timer);
		var sep = cfg.ajax.indexOf('?') > -1 ? '&' : '?';
		var url = cfg.ajax + sep + 'product_id=' + cfg.productId + '&variation_id=' + s.variation + '&_=' + Date.now();
		s.fullAt = Date.now();
		fetch(url, { credentials: 'same-origin', cache: 'no-store' })
			.then(function (r) {
				return r.json();
			})
			.then(function (d) {
				apply(d);
				chooseMode(d);
			})
			.catch(function () {})
			.then(schedule);
	}

	function lightUrl() {
		var sep = cfg.pollUrl.indexOf('?') > -1 ? '&' : '?';
		if (cfg.pollKind === 'cloud') {
			// SOO Cloud keys the item by its stock owner (the parent when variations share stock).
			var owner = (cfg.ownerMap && cfg.ownerMap[s.variation]) || cfg.productId;
			return cfg.pollUrl + sep + 'product=' + owner + '&_=' + Date.now();
		}
		return cfg.pollUrl + sep + 'product_id=' + cfg.productId + '&variation_id=' + s.variation + '&_=' + Date.now();
	}

	function lightPoll() {
		clearTimeout(s.timer);
		fetch(lightUrl(), { cache: 'no-store' })
			.then(function (r) {
				if (!r.ok) {
					throw new Error('light');
				}
				return r.json();
			})
			.then(function (j) {
				s.lightFails = 0;
				s.nextLight = j.n || cfg.pollHeld;
				if (j.s !== s.code) {
					// Something changed: ask the full endpoint what it means. If the two keep disagreeing (SOO Cloud
					// is a little behind), stop using the light answer for a minute instead of asking every time.
					s.skew++;
					if (s.skew >= 3) {
						s.skew = 0;
						s.noLightUntil = Date.now() + 60000;
					}
					fullPoll();
					return;
				}
				s.skew = 0;
				if (j.free_in !== null && j.free_in !== undefined && (s.noticeKind === 'held' || s.noticeKind === 'low')) {
					s.heldEnd = Date.now() + j.free_in * 1000;
				}
				schedule();
			})
			.catch(function () {
				s.lightFails++;
				s.mode = 'full';
				fullPoll();
			});
	}

	function poll() {
		if (s.mode === 'light' && cfg.pollUrl && Date.now() - s.fullAt < 60000) {
			lightPoll();
		} else {
			fullPoll();
		}
	}

	setInterval(function () {
		paintBar();
		paintNotice();

		if (cfg.productId && cfg.isVariable) {
			var v = currentVariation();
			if (v !== s.variation) {
				s.variation = v;
				s.prev = null;
				removeNotice();
				lockButtons(false);
				fullPoll();
			}
		}
		if (s.heldEnd && Date.now() >= s.heldEnd && !s.expiredPoll) {
			s.expiredPoll = true;
			setTimeout(fullPoll, 800);
		}
		if (s.barEnd && Date.now() >= s.barEnd) {
			barEnded();
			setTimeout(fullPoll, 800);
		}
	}, 1000);

	// Cart changes made by scripts: look again soon.
	function soon() {
		setTimeout(fullPoll, 1200);
	}
	doc.body.addEventListener('wc-blocks_added_to_cart', soon);
	doc.addEventListener('click', function (e) {
		var t = e.target;
		if (t && t.closest && t.closest('.wc-block-cart, .wc-block-checkout, .woocommerce-cart-form, .add_to_cart_button, .single_add_to_cart_button, .wp-block-woocommerce-add-to-cart-form')) {
			soon();
		}
	});
	if (window.jQuery) {
		window.jQuery(doc.body).on('added_to_cart removed_from_cart updated_cart_totals', soon);
	}
	doc.addEventListener('visibilitychange', function () {
		if (!doc.hidden && (cfg.productId || s.barEnd)) {
			fullPoll();
		}
	});

	s.variation = currentVariation();
	// Do not load anything for a visitor who has no cart and is not on a product page.
	if (cfg.productId || hasCart()) {
		fullPoll();
	}
})();
