(function () {
	'use strict';

	var cfg = window.SOOCH;
	if (!cfg || !window.fetch || !cfg.ajax) {
		return;
	}

	var doc = document;
	var originalTitle = doc.title;
	var MAX_IDLE_MS = 15 * 60 * 1000;
	var s = {
		prev: null,          // last state seen for the product on this page
		guarded: true,       // whether the product is guarded by hold rules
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
		mode: 'full',        // 'light' for a waiting shopper: cheap check, no WooCommerce load
		code: 0,             // 0 open, 1 low, 2 held, as last seen
		nextLight: 0,
		fullAt: 0,
		lightFails: 0,
		skew: 0,             // light and full answers disagreed this many times in a row
		noLightUntil: 0,
		lastActive: Date.now(),
		queue: null,         // fair queue (Pro): short-lived signed proof from the shop
		qActive: false,      // the queue draws the notice and the add button
		qTimer: null,
		qFails: 0,
		qPos: 0,             // place in line
		qEnd: 0              // end of the turn (ours, or of the shopper before us)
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

	// Render a translated template safely using DOM nodes only (never innerHTML with translated strings).
	function appendFormatted(parent, template, replacements) {
		var str = String(template || '');
		var tokens = Object.keys(replacements || {});
		if (!tokens.length) {
			parent.appendChild(doc.createTextNode(str));
			return;
		}
		var idx = 0;
		while (idx < str.length) {
			var bestPos = -1;
			var bestTok = null;
			for (var i = 0; i < tokens.length; i++) {
				var p = str.indexOf(tokens[i], idx);
				if (p !== -1 && (bestPos === -1 || p < bestPos)) {
					bestPos = p;
					bestTok = tokens[i];
				}
			}
			if (bestPos === -1) {
				parent.appendChild(doc.createTextNode(str.slice(idx)));
				break;
			}
			if (bestPos > idx) {
				parent.appendChild(doc.createTextNode(str.slice(idx, bestPos)));
			}
			var val = replacements[bestTok];
			if (val && typeof val === 'object' && val.bold) {
				var b = doc.createElement('b');
				b.textContent = String(val.bold);
				parent.appendChild(b);
			} else {
				parent.appendChild(doc.createTextNode(String(val)));
			}
			idx = bestPos + bestTok.length;
		}
	}

	function clearNode(el) {
		while (el.firstChild) {
			el.removeChild(el.firstChild);
		}
	}

	function setNoticeContent(el, iconChar, buildText) {
		clearNode(el);
		var ico = doc.createElement('span');
		ico.className = 'sooch-ico';
		ico.textContent = iconChar;
		var txt = doc.createElement('span');
		buildText(txt);
		el.appendChild(ico);
		el.appendChild(txt);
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
		clearNode(s.bar);
		appendFormatted(s.bar, cfg.i18n.reserved, { '%s': { bold: fmt((s.barEnd - Date.now()) / 1000) } });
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
		if (s.noticeKind === 'held') {
			setNoticeContent(s.notice, '\u23F3', function (txt) {
				if (s.heldEnd) {
					var tpl = s.single ? cfg.i18n.held : cfg.i18n.heldMany;
					appendFormatted(txt, tpl, { '%s': { bold: fmt((s.heldEnd - Date.now()) / 1000) } });
				} else {
					txt.appendChild(doc.createTextNode(s.single ? cfg.i18n.heldNoTime : cfg.i18n.heldManyNoTime));
				}
				if (s.qActive && s.qPos) {
					txt.appendChild(doc.createTextNode(' '));
					appendFormatted(txt, cfg.i18n.queueHeld, { '%d': String(s.qPos) });
				}
			});
		} else if (s.noticeKind === 'queue') {
			setNoticeContent(s.notice, '\u23F3', function (txt) {
				appendFormatted(txt, cfg.i18n.queueWait, {
					'%1$s': { bold: fmt((s.qEnd - Date.now()) / 1000) },
					'%2$d': String(s.qPos)
				});
			});
		} else if (s.noticeKind === 'turn') {
			var tt = s.notice.querySelector('.sooch-turn-text');
			if (tt) {
				clearNode(tt);
				appendFormatted(tt, cfg.i18n.turnText, { '%s': { bold: fmt((s.qEnd - Date.now()) / 1000) } });
			}
		} else if (s.noticeKind === 'low') {
			setNoticeContent(s.notice, '\u2139', function (txt) {
				appendFormatted(txt, cfg.i18n.low, { '%d': { bold: String(s.left) } });
				if (s.heldEnd) {
					txt.appendChild(doc.createTextNode(' '));
					var b = doc.createElement('b');
					b.textContent = fmt((s.heldEnd - Date.now()) / 1000);
					txt.appendChild(b);
				}
			});
		} else if (s.noticeKind === 'soldout') {
			setNoticeContent(s.notice, '\u2139', function (txt) {
				txt.appendChild(doc.createTextNode(cfg.i18n.soldout || 'This item is now sold out.'));
			});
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

	// The "Add to cart now" button of the green boxes.
	function addNowButton() {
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
		return btn;
	}

	// Second Chance: the item was held, and now it is free.
	function showFree() {
		removeNotice();
		var n = make('sooch-notice sooch-free');
		var ico = doc.createElement('span');
		ico.className = 'sooch-ico';
		ico.textContent = '\u2713';
		var txt = doc.createElement('span');
		var titleB = doc.createElement('b');
		titleB.textContent = cfg.i18n.freeTitle;
		txt.appendChild(titleB);
		txt.appendChild(doc.createTextNode(' ' + cfg.i18n.freeText));
		n.appendChild(ico);
		n.appendChild(txt);
		n.appendChild(addNowButton());

		s.notice = n;
		s.noticeKind = 'free';
		placeNotice(n);
		doc.title = '\u2713 ' + originalTitle;
	}

	// Fair queue: it is the turn of this shopper.
	function showTurn() {
		removeNotice();
		var n = make('sooch-notice sooch-turn');
		var ico = doc.createElement('span');
		ico.className = 'sooch-ico';
		ico.textContent = '\u2713';
		var txt = doc.createElement('span');
		var titleB = doc.createElement('b');
		titleB.textContent = cfg.i18n.turnTitle;
		var turnSpan = doc.createElement('span');
		turnSpan.className = 'sooch-turn-text';
		txt.appendChild(titleB);
		txt.appendChild(doc.createTextNode(' '));
		txt.appendChild(turnSpan);
		n.appendChild(ico);
		n.appendChild(txt);
		n.appendChild(addNowButton());

		s.notice = n;
		s.noticeKind = 'turn';
		placeNotice(n);
		doc.title = '\u2713 ' + originalTitle;
		paintNotice();
	}

	// ---------------------------------------------------------------- fair queue (Pro plan)
	// A waiting shopper of a shop that uses the fair queue gets a short-lived signed proof from the shop.
	// The page asks SOO Cloud every few seconds for its place: "held", "queue", "turn", or "open".
	// After three errors, or any unknown/full/off answer, it falls back cleanly to standard behavior (fail open).

	function qUrl() {
		var q = s.queue;
		var u = cfg.queueUrl + '?site=' + encodeURIComponent(cfg.siteId) + '&product=' + encodeURIComponent(q.product) +
			'&holder=' + encodeURIComponent(q.holder) + '&sig=' + encodeURIComponent(q.sig);
		if (q.exp) {
			u += '&exp=' + encodeURIComponent(q.exp);
		}
		return u;
	}

	function qStop() {
		clearTimeout(s.qTimer);
		s.qTimer = null;
		s.queue = null;
		s.qActive = false;
		s.qPos = 0;
		s.qEnd = 0;
	}

	function qSchedule(ms) {
		clearTimeout(s.qTimer);
		if (!s.queue) {
			return;
		}
		if (Date.now() - s.lastActive > MAX_IDLE_MS && doc.hidden) {
			return;
		}
		var jitter = 0.85 + Math.random() * 0.3;
		s.qTimer = setTimeout(qPoll, Math.round(ms * jitter * (doc.hidden ? 3 : 1)));
	}

	function applyQueue(a) {
		var st = a && a.state;
		if (st === 'held') {
			s.qActive = true;
			s.qPos = parseInt(a.position, 10) || 0;
			s.qEnd = 0;
			if (a.free_in !== null && a.free_in !== undefined) {
				s.heldEnd = Date.now() + a.free_in * 1000;
			}
			showKind('held');
			lockButtons(true);
			qSchedule(3000);
		} else if (st === 'queue') {
			s.qActive = true;
			s.qPos = parseInt(a.position, 10) || 0;
			s.qEnd = Date.now() + (a.turn_ends_in || 0) * 1000;
			showKind('queue');
			lockButtons(true);
			qSchedule(3000);
		} else if (st === 'turn') {
			s.qActive = true;
			s.qEnd = Date.now() + (a.ends_in || 0) * 1000;
			if (s.noticeKind !== 'turn') {
				showTurn();
			}
			lockButtons(false);
			qSchedule(3000);
		} else if (st === 'open') {
			var was = s.qActive;
			qStop();
			if (was) {
				// Confirm with the shop before showing "It's free now!" so sold-out items never show a false alert.
				fullPoll();
			}
		} else {
			// "off", "full", or unknown: behave as without a queue.
			qStop();
			fullPoll();
		}
	}

	function qPoll() {
		if (!s.queue || !cfg.queueUrl) {
			return;
		}
		fetch(qUrl(), { cache: 'no-store' })
			.then(function (r) {
				if (!r.ok) {
					throw new Error('queue');
				}
				return r.json();
			})
			.then(function (a) {
				s.qFails = 0;
				applyQueue(a);
			})
			.catch(function () {
				s.qFails++;
				if (s.qFails >= 3) {
					var was = s.qActive;
					qStop();
					if (was) {
						removeNotice();
						lockButtons(false);
					}
					fullPoll();
					return;
				}
				qSchedule(3000);
			});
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

		s.guarded = d.guarded !== false;
		s.single = !!d.single;
		s.other = d.other;
		s.heldEnd = d.other && d.other.free_in !== null && d.other.free_in !== undefined ? Date.now() + d.other.free_in * 1000 : null;
		s.expiredPoll = false;

		if (d.state === 'soldout' || d.soldout) {
			qStop();
			lockButtons(false);
			if (s.prev === 'held' || s.noticeKind === 'held' || s.noticeKind === 'queue' || s.noticeKind === 'turn') {
				showKind('soldout');
			} else {
				removeNotice();
			}
			s.prev = 'soldout';
			return;
		}

		// Two-step cookie verification: the shop set a WooCommerce session cookie on this first held check; re-check once to register as a real waiting shopper.
		if (d.session_init && d.state === 'held') {
			setTimeout(fullPoll, 1200);
		}

		// Fair queue: the shop gave this waiting page a proof; from now on SOO Cloud tells it its place in line.
		if (d.queue && cfg.queueUrl && !s.queue) {
			s.queue = d.queue;
			s.qFails = 0;
			qPoll();
		}
		if (s.queue && d.state === 'mine') {
			qStop();
		}
		if (s.qActive) {
			s.prev = d.state; // the queue draws the notice and the add button
			return;
		}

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
			} else if (s.noticeKind === 'held' || s.noticeKind === 'low' || s.noticeKind === 'soldout') {
				removeNotice();
			}
		}
		s.prev = d.state;
	}

	// ---------------------------------------------------------------- polling
	// Full check: WooCommerce session, holds, our own bar. Light check: only when waiting on a held item (or local low-stock).
	// When browser polling to SOO Cloud is enabled, ONLY shoppers waiting on a held item contact SOO Cloud.

	function schedule() {
		// Stop polling if no product and no hold, if product is unguarded/soldout and no hold, or if tab was idle > 15 min.
		if (!cfg.productId && !s.barEnd) {
			return;
		}
		if (cfg.productId && !s.guarded && s.prev !== 'mine' && !s.barEnd) {
			return;
		}
		if (Date.now() - s.lastActive > MAX_IDLE_MS && s.prev !== 'held' && !s.barEnd) {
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
		var canLight = cfg.pollUrl && cfg.productId && s.lightFails < 3 && Date.now() >= s.noLightUntil;
		if (cfg.pollKind === 'cloud') {
			// Privacy & efficiency: only browsers of shoppers actually waiting on a held item call SOO Cloud.
			s.mode = canLight && heldByUs ? 'light' : 'full';
		} else {
			s.mode = canLight && s.guarded && (d.state === 'low' || heldByUs) ? 'light' : 'full';
		}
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
			// No cache-buster on SOO Cloud /v1/light so Cloudflare's 2-second edge cache absorbs bursts.
			var owner = (cfg.ownerMap && cfg.ownerMap[s.variation]) || cfg.productId;
			return cfg.pollUrl + sep + 'product=' + owner;
		}
		return cfg.pollUrl + sep + 'product_id=' + cfg.productId + '&variation_id=' + s.variation + '&_=' + Date.now();
	}

	function lightPoll() {
		clearTimeout(s.timer);
		fetch(lightUrl(), { cache: cfg.pollKind === 'cloud' ? 'default' : 'no-store' })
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
				s.guarded = true;
				qStop();
				removeNotice();
				lockButtons(false);
				fullPoll();
			}
		}
		// Fair queue: a turn ended (ours or of the shopper before us): ask again with small jitter to avoid herds.
		if (s.queue && s.qEnd && Date.now() >= s.qEnd) {
			s.qEnd = 0;
			setTimeout(qPoll, Math.round(400 + Math.random() * 600));
		}
		if (s.heldEnd && Date.now() >= s.heldEnd && !s.expiredPoll && !s.qActive) {
			s.expiredPoll = true;
			setTimeout(fullPoll, Math.round(800 + Math.random() * 500));
		}
		if (s.barEnd && Date.now() >= s.barEnd) {
			barEnded();
			setTimeout(fullPoll, 800);
		}
	}, 1000);

	// Track activity so abandoned tabs stop polling after 15 minutes and wake cleanly on return.
	function markActive() {
		var wasIdle = Date.now() - s.lastActive > MAX_IDLE_MS;
		s.lastActive = Date.now();
		if (wasIdle && (cfg.productId || s.barEnd)) {
			fullPoll();
		}
	}
	doc.addEventListener('pointerdown', markActive, { passive: true });
	doc.addEventListener('keydown', markActive, { passive: true });

	// Cart changes made by scripts: look again soon.
	function soon() {
		s.lastActive = Date.now();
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
			s.lastActive = Date.now();
			fullPoll();
		}
	});

	s.variation = currentVariation();
	// Do not load anything for a visitor who has no cart and is not on a product page.
	if (cfg.productId || hasCart()) {
		fullPoll();
	}
})();
