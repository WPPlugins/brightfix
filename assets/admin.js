(function () {
	'use strict';
	const cfg = window.Brightfix;
	if (!cfg) return;
	const AI = cfg.aiName || 'The AI';

	/* ---------------------------------------------------------------- helpers */

	class ApiError extends Error {
		constructor(message, status, code, data) {
			super(message);
			this.status = status;
			this.code = code;
			this.data = data;
		}
	}

	/*
	 * Always call this site on the SAME address as the admin page. If WordPress's
	 * "Site Address" differs (http vs https, www vs no-www, another domain), the
	 * browser blocks the call and fetch() fails with "Failed to fetch".
	 */
	const onThisOrigin = (u) => {
		try {
			const x = new URL(u, window.location.href);
			return window.location.origin + x.pathname + x.search;
		} catch (e) {
			return u;
		}
	};
	const sameOrigin = (u) => {
		try { return new URL(u, window.location.href).origin === window.location.origin; } catch (e) { return true; }
	};
	let restBase = cfg.rest;
	let usingFallback = false;
	if (!sameOrigin(cfg.rest) && cfg.restFallback) {
		restBase = onThisOrigin(cfg.restFallback);
		usingFallback = true;
	}
	const ajaxUrl = onThisOrigin(cfg.ajaxUrl || '');

	async function refreshNonce() {
		const r = await fetch(ajaxUrl + '?action=rest-nonce', { credentials: 'same-origin' });
		if (!r.ok) return false;
		const n = (await r.text()).trim();
		if (!n || n === '0' || n === '-1') return false;
		cfg.nonce = n;
		return true;
	}

	/*
	 * Every action shows it is working (2.7.4): the button that was clicked gets a spinner and
	 * can't be clicked again until its requests finish; after 5 s it shows the seconds. One place,
	 * so every button (now and future) gets it. Tabs and Send/Stop have their own indicators.
	 */
	let lastClick = null;
	let busyNow = null; // { btn, n, t0, timer, linger }
	document.addEventListener('click', (e) => {
		const t = e.target && e.target.closest ? e.target : null;
		if (!t) return;
		if (t.closest('.brightfix-modal-host')) { if (lastClick) lastClick.t = Date.now(); return; } // confirmed in a dialog
		const b = t.closest('#brightfix-app button, .brightfix-ui button, .brightfix-ui .button');
		if (b && !b.closest('.brightfix-tabs') && !b.dataset.nobusy) lastClick = { btn: b, t: Date.now() };
	}, true);
	function busyStartBtn() {
		const fresh = lastClick && Date.now() - lastClick.t < 400 && document.contains(lastClick.btn) ? lastClick.btn : null;
		if (fresh && (!busyNow || busyNow.btn !== fresh)) {
			if (busyNow) busyEndNow();
			lastClick = null;
			const sp = document.createElement('span');
			sp.className = 'brightfix-btn-spin';
			sp.setAttribute('aria-hidden', 'true');
			fresh.prepend(sp);
			fresh.classList.add('is-loading');
			fresh.setAttribute('aria-busy', 'true');
			busyNow = { btn: fresh, n: 0, t0: Date.now(), linger: null, timer: setInterval(() => {
				const s = Math.floor((Date.now() - busyNow.t0) / 1000);
				if (s < 5 || !document.contains(fresh)) return;
				let tm = fresh.querySelector('.brightfix-btn-time');
				if (!tm) { tm = document.createElement('span'); tm.className = 'brightfix-btn-time'; fresh.appendChild(tm); fresh.title = 'Still working\u2026 please keep this page open.'; }
				tm.textContent = ' ' + s + 's';
			}, 1000) };
		}
		if (!busyNow) return null;
		clearTimeout(busyNow.linger);
		busyNow.n++;
		return busyNow;
	}
	function busyEndNow() {
		if (!busyNow) return;
		const b = busyNow.btn;
		clearInterval(busyNow.timer);
		clearTimeout(busyNow.linger);
		b.classList.remove('is-loading');
		b.removeAttribute('aria-busy');
		b.querySelectorAll('.brightfix-btn-spin, .brightfix-btn-time').forEach((x) => x.remove());
		if (b.title === 'Still working\u2026 please keep this page open.') b.title = '';
		busyNow = null;
	}
	function busyStopBtn(h) {
		if (!h || h !== busyNow) return;
		h.n = Math.max(0, h.n - 1);
		// Wait a moment: a follow-up request of the same action (check → apply) keeps the spinner.
		if (!h.n) h.linger = setTimeout(() => { if (busyNow === h && !h.n) busyEndNow(); }, 350);
	}

	async function api(path, method = 'GET', body = undefined, retried = false) {
		const busyH = retried ? null : busyStartBtn();
		try {
			return await apiCall(path, method, body, retried);
		} finally {
			busyStopBtn(busyH);
		}
	}

	async function apiCall(path, method, body, retried) {
		let r;
		try {
			r = await fetch(restBase + '/' + (restBase.includes('?') ? path.replace('?', '&') : path), {
				method,
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
				body: body ? JSON.stringify(body) : undefined
			});
		} catch (e) {
			// Network-level failure: try the plain ?rest_route= address once.
			if (!usingFallback && cfg.restFallback) {
				usingFallback = true;
				restBase = onThisOrigin(cfg.restFallback);
				return api(path, method, body, retried);
			}
			throw new ApiError('Your browser could not reach this site (' + restBase + '). Usual causes: a security plugin, firewall or ad-blocker blocking it, the server dropping the request, or no internet connection. Reload the page and try again; if it keeps happening, check Settings → General: "WordPress Address" and "Site Address" should match the address in your browser (https and www).', 0, 'network');
		}
		const text = await r.text();
		let d = null;
		try { d = JSON.parse(text); } catch (e) { /* non-JSON (e.g. a PHP fatal or proxy timeout page) */ }
		if (!r.ok) {
			const code = d && d.code;
			if (!retried && r.status === 403 && code === 'rest_cookie_invalid_nonce' && await refreshNonce()) {
				return api(path, method, body, true);
			}
			let msg = (d && d.message) || ('HTTP ' + r.status);
			if (!d && (r.status === 502 || r.status === 503 || r.status === 504)) {
				msg = 'The server timed out (HTTP ' + r.status + '). Try lowering "API timeout" or "Max response tokens" in Settings.';
			}
			throw new ApiError(msg, r.status, code, d && d.data);
		}
		if (d === null) throw new ApiError('Unexpected response from the server.', r.status, 'bad_json');
		return d;
	}

	function el(tag, cls, text) {
		const n = document.createElement(tag);
		if (cls) n.className = cls;
		if (text != null) n.textContent = text;
		return n;
	}
	/*
	 * Built-in dialogs — our own styled confirm / alert (no libraries, no browser pop-ups).
	 * ask({ title, message, confirm, cancel, tone: 'danger'|'warn'|'default', typeToConfirm })
	 * resolves true/false; tell(message[, title]) resolves when closed. Accessible: role
	 * alertdialog, focus trapped inside, Esc = cancel, focus returns to the button you clicked.
	 */
	let modalSeq = 0;
	function modal(o) {
		return new Promise((resolve) => {
			const prev = document.activeElement;
			const id = 'brightfix-modal-' + (++modalSeq);
			const host = el('div', 'brightfix-ui brightfix-modal-host');
			const box = el('div', 'brightfix-modal brightfix-modal-' + (o.tone || 'default'));
			box.setAttribute('role', 'alertdialog');
			box.setAttribute('aria-modal', 'true');
			box.setAttribute('aria-labelledby', id + '-t');
			box.setAttribute('aria-describedby', id + '-d');
			const icon = el('div', 'brightfix-modal-icon', o.tone === 'danger' ? '!' : o.tone === 'warn' ? '!' : 'i');
			icon.setAttribute('aria-hidden', 'true');
			const title = el('h2', 'brightfix-modal-title', o.title || '');
			title.id = id + '-t';
			const body = el('div', 'brightfix-modal-body');
			body.id = id + '-d';
			String(o.message || '').split(/\n{2,}/).forEach((para) => {
				const lines = para.split('\n');
				if (lines.length > 1 && lines.slice(1).every((l) => /^\s*[-•]/.test(l))) {
					body.appendChild(el('p', '', lines[0]));
					const ul = el('ul');
					lines.slice(1).forEach((l) => ul.appendChild(el('li', '', l.replace(/^\s*[-•]\s*/, ''))));
					body.appendChild(ul);
				} else if (para.trim()) {
					body.appendChild(el('p', '', para));
				}
			});
			const checks = [];
			if (Array.isArray(o.checks) && o.checks.length) {
				const list = el('div', 'brightfix-modal-checks');
				o.checks.forEach((c) => {
					const lab = el('label', 'brightfix-modal-check');
					const cb = el('input');
					cb.type = 'checkbox';
					cb.checked = c.checked !== false;
					cb.value = c.key;
					const txt = el('span', '', c.label);
					if (c.note) txt.appendChild(el('small', '', c.note));
					lab.append(cb, txt);
					list.appendChild(lab);
					checks.push(cb);
				});
				body.appendChild(list);
			}
			let typed = null;
			if (o.typeToConfirm) {
				const lab = el('label', 'brightfix-modal-type');
				lab.appendChild(el('span', '', 'Type ' + o.typeToConfirm + ' to confirm'));
				typed = el('input');
				typed.type = 'text';
				typed.autocomplete = 'off';
				typed.spellcheck = false;
				lab.appendChild(typed);
				body.appendChild(lab);
			}
			const actions = el('div', 'brightfix-modal-actions');
			const cancel = el('button', 'button brightfix-modal-cancel', o.cancel || 'Cancel');
			cancel.type = 'button';
			const ok = el('button', 'button ' + (o.tone === 'danger' ? 'brightfix-danger-solid' : 'button-primary') + ' brightfix-modal-ok', o.confirm || 'OK');
			ok.type = 'button';
			if (!o.alertOnly) actions.appendChild(cancel);
			// Optional middle choice (resolves 'alt'), e.g. "Continue in this chat".
			let alt = null;
			if (o.alt) {
				alt = el('button', 'button brightfix-modal-alt', o.alt);
				alt.type = 'button';
				actions.appendChild(alt);
			}
			actions.appendChild(ok);
			if (checks.length && !o.allowNone) {
				const syncChecks = () => { ok.disabled = !checks.some((c) => c.checked); };
				checks.forEach((c) => c.addEventListener('change', syncChecks));
				syncChecks();
			}
			if (typed) {
				ok.disabled = true;
				typed.addEventListener('input', () => { ok.disabled = typed.value.trim() !== o.typeToConfirm; });
				typed.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !ok.disabled) { e.preventDefault(); close(true); } });
			}
			const head = el('div', 'brightfix-modal-head');
			head.append(icon, title);
			box.append(head, body, actions);
			host.appendChild(el('div', 'brightfix-modal-backdrop'));
			host.appendChild(box);
			let done = false;
			function close(v) {
				if (done) return;
				done = true;
				host.classList.add('closing');
				document.removeEventListener('keydown', onKey, true);
				setTimeout(() => host.remove(), 120);
				if (prev && prev.focus && document.contains(prev)) prev.focus();
				resolve(v && checks.length ? checks.filter((c) => c.checked).map((c) => c.value) : v);
			}
			function onKey(e) {
				if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(o.alertOnly ? true : false); return; }
				if (e.key === 'Tab') {
					const f = [...box.querySelectorAll('button:not([disabled]), input:not([disabled])')];
					if (!f.length) return;
					const i = f.indexOf(document.activeElement);
					if (e.shiftKey && (i <= 0)) { e.preventDefault(); f[f.length - 1].focus(); }
					else if (!e.shiftKey && i === f.length - 1) { e.preventDefault(); f[0].focus(); }
				}
			}
			cancel.addEventListener('click', () => close(false));
			if (alt) alt.addEventListener('click', () => close('alt'));
			ok.addEventListener('click', () => close(true));
			host.firstChild.addEventListener('click', () => close(o.alertOnly ? true : false));
			document.addEventListener('keydown', onKey, true);
			document.body.appendChild(host);
			// Risky actions start on Cancel, so Enter never deletes by accident.
			(typed || (o.tone === 'danger' && !o.alertOnly ? cancel : ok)).focus();
			if (o.typeToConfirm && checks.length) checks[0].focus();
		});
	}
	const ask = (o) => modal(o);
	const tell = (message, title) => modal({ title: title || 'Something went wrong', message, alertOnly: true, confirm: 'OK', tone: 'warn' });

	/* Exact date + time (your browser's format), e.g. "6 Nov 2026, 14:05". */
	function dateText(ts) {
		if (!ts) return '';
		try { return new Date(ts * 1000).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }); } catch (e) { return new Date(ts * 1000).toISOString().slice(0, 16).replace('T', ' '); }
	}
	function timeEl(ts, cls) {
		const t = el('time', cls || 'brightfix-date', dateText(ts));
		if (ts) t.setAttribute('datetime', new Date(ts * 1000).toISOString());
		return t;
	}

	/* Search: every word must match; case- and accent-insensitive (città = citta). */
	const fold = (t) => String(t == null ? '' : t).toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
	function matches(q, fields) {
		const words = fold(q).split(/\s+/).filter(Boolean);
		if (!words.length) return true;
		const hay = fold(fields.map((f) => (f && typeof f === 'object' ? JSON.stringify(f) : f)).join(' \u0001 '));
		return words.every((w) => hay.includes(w));
	}
	function searchBox(placeholder, onChange, delay = 120) {
		const w = el('div', 'brightfix-search');
		const inp = el('input', 'brightfix-search-input');
		inp.type = 'search';
		inp.placeholder = placeholder;
		inp.setAttribute('aria-label', placeholder);
		const count = el('span', 'brightfix-search-count');
		count.setAttribute('aria-live', 'polite');
		let t = null;
		inp.addEventListener('input', () => { clearTimeout(t); t = setTimeout(() => onChange(inp.value.trim()), delay); });
		inp.addEventListener('keydown', (e) => {
			if (e.key === 'Escape' && inp.value) { e.stopPropagation(); inp.value = ''; clearTimeout(t); onChange(''); }
			if (e.key === 'Enter') { e.preventDefault(); clearTimeout(t); onChange(inp.value.trim()); }
		});
		w.append(inp, count);
		return {
			wrap: w,
			input: inp,
			setCount(shown, total, q) { count.textContent = q ? shown + ' of ' + total : ''; }
		};
	}
	// "/" jumps to the search box of the tab you are on.
	document.addEventListener('keydown', (e) => {
		if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
		const a = document.activeElement;
		if (a && (a.tagName === 'INPUT' || a.tagName === 'TEXTAREA' || a.tagName === 'SELECT' || a.isContentEditable)) return;
		const box = [...document.querySelectorAll('.brightfix-search-input')].find((x) => x.offsetParent !== null || !x.closest('[hidden]'));
		if (box) { e.preventDefault(); box.focus(); }
	});

	/* "?" quick info: what a button / action will do. Hover, focus or click to show; Esc closes. */
	let hintSeq = 0;
	function closeHints(except) {
		document.querySelectorAll('.brightfix-hint.open').forEach((h) => {
			if (h === except) return;
			h.classList.remove('open');
			const b = h.querySelector('.brightfix-hint-btn');
			if (b) b.setAttribute('aria-expanded', 'false');
		});
	}
	function hint(text, label) {
		const w = el('span', 'brightfix-hint');
		const b = el('button', 'brightfix-hint-btn', '?');
		b.type = 'button';
		b.setAttribute('aria-label', label || 'What will happen?');
		b.setAttribute('aria-expanded', 'false');
		const tip = el('span', 'brightfix-hint-tip', text);
		tip.setAttribute('role', 'tooltip');
		tip.id = 'brightfix-tip-' + (++hintSeq);
		b.setAttribute('aria-describedby', tip.id);
		// Open the tip where there is room: to the right when the "?" is near the left edge,
		// below when it is near the top of the scrolling area (so it is never cut off).
		const place = () => {
			w.classList.remove('flip-x', 'flip-y');
			const r = b.getBoundingClientRect();
			const tipW = Math.min(320, window.innerWidth * 0.8);
			const scroller = w.closest('.brightfix-log');
			const left = scroller ? scroller.getBoundingClientRect().left : 0;
			const top = scroller ? scroller.getBoundingClientRect().top : 0;
			if (r.right - tipW < left + 8) w.classList.add('flip-x');
			if (r.top - top < 150) w.classList.add('flip-y');
		};
		b.addEventListener('mouseenter', place);
		b.addEventListener('focus', place);
		b.addEventListener('click', (e) => {
			e.preventDefault();
			e.stopPropagation();
			place();
			const open = !w.classList.contains('open');
			closeHints(w);
			w.classList.toggle('open', open);
			b.setAttribute('aria-expanded', String(open));
		});
		w.append(b, tip);
		return w;
	}
	document.addEventListener('click', (e) => { if (!e.target.closest || !e.target.closest('.brightfix-hint')) closeHints(); });
	document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeHints(); });

	/* ---------------------------------------------------------------- donations
	 * Header button (A) and the thank-you line (C). Plain links: nothing is loaded
	 * from Liberapay. Choices are saved per admin: "later" hides prompts for 60 days, "done"
	 * for good, and clicking Donate counts as "later". */
	const donate = cfg.donate || {};
	function donateChoice(action) {
		if (action === 'done' || action === 'later' || action === 'clicked') {
			donate.thanks = false;
			api('donate', 'POST', { action }).catch(() => {});
		}
	}
	document.addEventListener('click', (e) => {
		const t = e.target.closest && e.target.closest('[data-brightfix-donate]');
		if (!t) return;
		const action = t.getAttribute('data-brightfix-donate');
		donateChoice(action);
	});
	/* While the agreement / Terms of Use aren't accepted, nothing AI-related starts: no request,
	 * no "✓ Sent" marks, no used-up next steps. The banner at the top (server-rendered) says
	 * why and links to the Agreement; this brings it into view and flashes it. */
	function needConsent(kind) {
		// Approving only needs the Terms of Use; AI requests need the provider agreement too.
		if (kind === 'apply' ? cfg.terms !== false : cfg.consent !== false) return false;
		const b = document.getElementById('brightfix-consent-banner');
		if (b) {
			if (b.scrollIntoView) b.scrollIntoView({ behavior: 'smooth', block: 'start' });
			b.classList.remove('brightfix-flash');
			void b.offsetWidth;
			b.classList.add('brightfix-flash');
		}
		return true;
	}
	function donateThanksLine() {
		const row = el('div', 'brightfix-donate-thanks');
		row.appendChild(el('span', 'brightfix-donate-thanks-text', 'Brightfix just saved you some work. Want to say thanks?'));
		const a = el('a', 'button brightfix-donate-btn', '♥ Donate');
		a.href = donate.url;
		a.target = '_blank';
		a.rel = 'noopener noreferrer';
		a.setAttribute('data-brightfix-donate', 'clicked');
		const no = el('button', 'button-link brightfix-donate-dismiss', 'Not now');
		no.type = 'button';
		no.setAttribute('data-brightfix-donate', 'later');
		no.addEventListener('click', () => row.remove());
		row.append(a, no);
		return row;
	}

	function esc(s) {
		return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}
	function inline(t) {
		return t.replace(/`([^`]+)`/g, '<code>$1</code>')
			.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
			.replace(/(^|[\s(])_([^_]+)_(?=[\s).,:;!?]|$)/g, '$1<em>$2</em>');
	}
	// Minimal markdown. Everything is HTML-escaped first, and no links/images are produced.
	function md(src) {
		const blocks = [];
		const s = esc(src).replace(/```[\w-]*\r?\n([\s\S]*?)```/g, (_, c) => {
			blocks.push('<pre><code>' + c + '</code></pre>');
			return '\u0000' + (blocks.length - 1) + '\u0000';
		});
		const out = [];
		let list = null;
		const close = () => { if (list) { out.push('</' + list + '>'); list = null; } };
		s.split(/\r?\n/).forEach((ln) => {
			let m;
			if ((m = ln.match(/^\s*[-*•]\s+(.*)$/))) {
				if (list !== 'ul') { close(); out.push('<ul>'); list = 'ul'; }
				out.push('<li>' + inline(m[1]) + '</li>');
				return;
			}
			if ((m = ln.match(/^\s*\d+[.)]\s+(.*)$/))) {
				if (list !== 'ol') { close(); out.push('<ol>'); list = 'ol'; }
				out.push('<li>' + inline(m[1]) + '</li>');
				return;
			}
			close();
			if ((m = ln.match(/^#{1,6}\s+(.*)$/))) { out.push('<h4>' + inline(m[1]) + '</h4>'); return; }
			if (/^\u0000\d+\u0000$/.test(ln.trim())) { out.push(ln.trim()); return; }
			if (ln.trim() === '') return;
			out.push('<p>' + inline(ln) + '</p>');
		});
		close();
		return out.join('').replace(/\u0000(\d+)\u0000/g, (_, i) => blocks[+i]);
	}
	function fmt(v) {
		if (v == null || v === '') return '(empty)';
		if (typeof v === 'object') {
			return Object.keys(v).map((k) => k.replace(/_/g, ' ') + ': ' + (v[k] === '' || v[k] == null ? '(empty)' : v[k])).join('\n');
		}
		return String(v);
	}

	/* ---------------------------------------------------------- settings page */

	// Explain failures of the WordPress REST API itself (security plugins, server rules).
	function restHint(e) {
		if (e.status === 404 && (e.code === 'rest_no_route' || !e.code)) return ' The plugin\'s REST route was not found: make sure the plugin is active, then re-save Settings → Permalinks.';
		if ((e.status === 401 || e.status === 403) && e.code !== 'rest_forbidden') return ' The WordPress REST API seems to be blocked (security plugin, firewall or "disable REST API" setting). Allow /wp-json/brightfix/v1/ for logged-in admins.';
		return '';
	}

	function formValues(form) {
		const v = {};
		Array.from(form.elements).forEach((el) => {
			if (!el.name || !el.name.startsWith('brightfix_settings[')) return;
			const key = el.name.slice('brightfix_settings['.length, -1);
			if (el.type === 'radio') { if (el.checked) v[key] = el.value; return; }
			if (el.type === 'checkbox') { v[key] = el.checked ? '1' : ''; return; }
			v[key] = el.value;
		});
		return v;
	}

	function initSettings() {
		// Every settings card can be collapsed (click its title). Remembered in this browser;
		// the Danger zone starts collapsed. A field with an error opens its card again.
		const LS_SEC = 'brightfix_settings_collapsed';
		let collapsed = {};
		try { collapsed = JSON.parse(window.localStorage.getItem(LS_SEC) || '{}') || {}; } catch (e) { collapsed = {}; }
		const saveCollapsed = () => { try { window.localStorage.setItem(LS_SEC, JSON.stringify(collapsed)); } catch (e) { /* storage blocked */ } };
		const sections = [...document.querySelectorAll('.brightfix-ui .brightfix-section')];
		const setOpen = (sec, open, remember) => {
			if (sec.classList.contains('brightfix-sec-fixed')) return;
			sec.classList.toggle('is-collapsed', !open);
			const t = sec.querySelector('.brightfix-sec-toggle');
			if (t) t.setAttribute('aria-expanded', String(open));
			// The Agreement card is never remembered open: it always starts collapsed.
			if (remember && sec.id !== 'brightfix-agreement') { collapsed[sec.dataset.secKey] = !open; saveCollapsed(); }
		};
		sections.forEach((sec, i) => {
			const head = sec.querySelector('.brightfix-section-head');
			const h2 = head && head.querySelector('h2');
			if (!h2) return;
			const key = (h2.textContent || 'section-' + i).trim().toLowerCase().replace(/[^a-z0-9]+/g, '-');
			sec.dataset.secKey = key;
			if (i === 0) { sec.classList.add('brightfix-sec-fixed'); return; } // "AI provider" is always open.
			const bodyId = 'brightfix-sec-body-' + i;
			const body = el('div', 'brightfix-section-body');
			body.id = bodyId;
			[...sec.children].filter((c) => c !== head).forEach((c) => body.appendChild(c));
			sec.appendChild(body);
			const btn = el('button', 'brightfix-sec-toggle');
			btn.type = 'button';
			btn.setAttribute('aria-controls', bodyId);
			btn.appendChild(el('span', 'brightfix-sec-chev'));
			btn.appendChild(document.createTextNode(h2.textContent));
			h2.textContent = '';
			h2.appendChild(btn);
			btn.addEventListener('click', () => setOpen(sec, sec.classList.contains('is-collapsed'), true));
			const startClosed = sec.id === 'brightfix-agreement' || (key in collapsed ? !!collapsed[key] : true); // Collapsed until you open it.
			setOpen(sec, !startClosed, false);
		});
		const allBar = el('div', 'brightfix-sec-all');
		const expandAll = el('button', 'button-link', 'Expand all');
		const collapseAll = el('button', 'button-link', 'Collapse all');
		expandAll.type = collapseAll.type = 'button';
		expandAll.addEventListener('click', () => sections.forEach((sec) => setOpen(sec, true, true)));
		collapseAll.addEventListener('click', () => sections.forEach((sec) => setOpen(sec, false, true)));
		allBar.append(expandAll, document.createTextNode(' · '), collapseAll);
		const formEl = document.querySelector('form.brightfix-settings-form');
		if (formEl && sections.length) {
			formEl.parentNode.insertBefore(allBar, formEl);
			formEl.addEventListener('invalid', (e) => {
				const sec = e.target.closest && e.target.closest('.brightfix-section');
				if (sec && sec.classList.contains('is-collapsed')) setOpen(sec, true, true);
			}, true);
		}

		// Each toggle says what it does, live as you switch it.
		document.querySelectorAll('.brightfix-switch-state[data-for]').forEach((st) => {
			const cb = document.querySelector('input[type="checkbox"][name$="[' + st.dataset.for + ']"]');
			if (!cb) return;
			const sync = () => {
				st.textContent = cb.checked ? st.dataset.on : st.dataset.off;
				st.classList.toggle('is-on', cb.checked);
				st.classList.toggle('is-off', !cb.checked);
			};
			cb.addEventListener('change', sync);
			sync();
		});
		// Red buttons: always confirm first.
		const NAMES = { api_key: 'Anthropic API key', gemini_key: 'Gemini API key', proxy_token: 'proxy token' };
		document.querySelectorAll('.brightfix-remove-secret').forEach((b) => {
			b.addEventListener('click', async () => {
				const which = b.dataset.secret;
				if (!(await ask({ tone: 'danger', title: 'Remove the saved ' + NAMES[which] + '?', message: 'This takes effect right away. The assistant cannot use this connection until you enter a new one.', confirm: 'Remove' }))) return;
				b.disabled = true;
				try {
					const d = await api('settings/remove-secret', 'POST', { secret: which });
					if (!d.removed) throw new Error('Could not remove it.');
					const line = b.closest('.brightfix-saved');
					const msg = el('p', 'brightfix-unsaved', '✓ Removed. No ' + (which === 'proxy_token' ? 'token' : 'key') + ' saved.');
					if (line) line.replaceWith(msg); else b.replaceWith(msg);
					const input = document.getElementById({ api_key: 'brightfix_api_key', gemini_key: 'brightfix_gemini_key', proxy_token: 'brightfix_proxy_token' }[which]);
					if (input) input.placeholder = '';
				} catch (e) {
					b.disabled = false;
					tell(e.message);
				}
			});
		});
		const clearBtn = document.getElementById('brightfix-clear-data');
		if (clearBtn) {
			clearBtn.addEventListener('click', async () => {
				const parts = await ask({
					tone: 'danger',
					title: 'Clear assistant data?',
					message: 'Choose what to empty. Your settings and API keys stay. This cannot be undone.',
					checks: [
						{ key: 'chats', label: 'Chats', note: 'All saved chats, for every admin.' },
						{ key: 'approvals', label: 'Approvals', note: 'Waiting changes, history and the Blocked list. Applied changes stay on your site, but can no longer be undone from here.' },
						{ key: 'suggestions', label: 'Suggestions', note: 'Including steps saved with ⏱ Later.' },
						{ key: 'audit', label: 'Audit results', note: 'The saved audit and which findings you sent to the AI.' },
						{ key: 'rules', label: 'Comment rules', note: 'All saved rules: new comments are no longer checked. Comments they already caught stay where they are (they can no longer be released from the Rules tab).' }
					],
					confirm: 'Clear selected'
				});
				if (!parts || !parts.length) return;
				const out = document.getElementById('brightfix-clear-result');
				clearBtn.disabled = true;
				out.textContent = 'Clearing…';
				try {
					const d = await api('clear', 'POST', { parts });
					const names = { chats: 'chats', approvals: 'approvals', suggestions: 'suggestions', audit: 'audit results', rules: 'comment rules' };
					out.textContent = '✓ Cleared: ' + Object.keys(d.cleared || {}).map((k) => names[k] || k).join(', ') + '.';
				} catch (e) {
					out.textContent = '✗ ' + e.message;
				} finally {
					clearBtn.disabled = false;
				}
			});
		}
		const resetBtn = document.getElementById('brightfix-reset');
		if (resetBtn) {
			resetBtn.addEventListener('click', async () => {
				if (!(await ask({
					tone: 'danger',
					title: 'Reset Brightfix?',
					message: 'This permanently deletes, as if the plugin was just installed:\n- all settings, saved API keys and tokens\n- chats, approvals history, suggestions, comment rules and blocked items\n- usage counters and caches\n\nChanges already applied to your site stay. This cannot be undone.',
					confirm: 'Reset everything',
					typeToConfirm: 'RESET'
				}))) return;
				const out = document.getElementById('brightfix-reset-result');
				resetBtn.disabled = true;
				out.textContent = 'Resetting…';
				try {
					await api('reset', 'POST', { confirm: 'RESET' });
					out.textContent = '✓ Done. Reloading…';
					setTimeout(() => window.location.reload(), 600);
				} catch (e) {
					resetBtn.disabled = false;
					out.textContent = '✗ ' + e.message;
				}
			});
		}
		// Keep chat history → "Custom…" shows a number field.
		const hist = document.getElementById('brightfix_history_days');
		const histBox = document.querySelector('.brightfix-custom-days');
		if (hist && histBox) {
			const syncHist = () => {
				const custom = hist.value === 'custom';
				histBox.hidden = !custom;
				const n = document.getElementById('brightfix_history_custom');
				if (custom && n && !n.value) n.focus();
			};
			hist.addEventListener('change', syncHist);
		}
		const delChats = document.getElementById('brightfix-delete-chats');
		if (delChats) {
			delChats.addEventListener('click', async () => {
				if (!(await ask({ tone: 'danger', title: 'Delete all saved chats?', message: 'This deletes the saved chats of every admin and cannot be undone.\n\nProposals, suggestions and changes already applied are kept.', confirm: 'Delete all chats' }))) return;
				const out = document.getElementById('brightfix-delete-chats-result');
				delChats.disabled = true;
				try {
					const d = await api('threads', 'DELETE', { everyone: true });
					out.textContent = '✓ Deleted ' + d.deleted + ' saved chat' + (d.deleted === 1 ? '' : 's') + '.';
				} catch (e) {
					out.textContent = '✗ ' + e.message;
				} finally {
					delChats.disabled = false;
				}
			});
		}
		const form = document.querySelector('form[action="options.php"]');
		const provider = () => {
			const r = document.querySelector('input[name$="[provider]"]:checked');
			return r && r.value === 'gemini' ? 'gemini' : 'anthropic';
		};
		const toggle = () => {
			const gem = provider() === 'gemini';
			const sel = document.querySelector('input[name$="[auth_mode]"]:checked');
			const isProxy = !!sel && sel.value === 'proxy';
			document.querySelectorAll('.brightfix-p-gemini').forEach((r) => { r.style.display = gem ? '' : 'none'; });
			document.querySelectorAll('.brightfix-p-anthropic').forEach((r) => { r.style.display = gem ? 'none' : ''; });
			document.querySelectorAll('.brightfix-row-proxy, .brightfix-when-proxy').forEach((r) => { r.style.display = !gem && isProxy ? '' : 'none'; });
			document.querySelectorAll('.brightfix-when-key').forEach((r) => { r.style.display = isProxy ? 'none' : ''; });
		};
		document.querySelectorAll('input[name$="[auth_mode]"]').forEach((r) => r.addEventListener('change', toggle));
		toggle();

		/* ---- Agreement: Save stays disabled until every box for the selected provider is ticked.
		   (Only a convenience: the server refuses the save and every AI request without it.) ---- */
		const agreeBoxes = (p) => [...document.querySelectorAll('.brightfix-agree[data-provider="' + p + '"]')];
		// No boxes on the page (never on the real Settings screen) = nothing to check here; the server still decides.
		// The selected provider's boxes AND the plugin's Terms of Use box.
		const consentOk = () => agreeBoxes(provider()).concat(agreeBoxes('plugin')).every((x) => x.checked);
		const saveBtn = form ? form.querySelector('[type="submit"]') : null;
		const saveHint = document.getElementById('brightfix-save-hint');
		const agreeSec = document.getElementById('brightfix-agreement');
		const acceptAll = document.getElementById('brightfix-accept-all');
		const badge = document.querySelector('.brightfix-agree-badge');
		// Open the (collapsible) Agreement card and bring it into view.
		const openAgreement = (focusFirst) => {
			if (!agreeSec) return;
			setOpen(agreeSec, true, false);
			if (agreeSec.scrollIntoView) agreeSec.scrollIntoView({ behavior: 'smooth', block: 'start' });
			if (focusFirst) {
				// "Accept all" sits on top; the single boxes are in the (closed) details below.
				const first = acceptAll || agreeBoxes(provider()).concat(agreeBoxes('plugin')).find((x) => !x.checked);
				if (first) first.focus({ preventScroll: true });
			}
		};
		document.querySelectorAll('.brightfix-goto-agreement').forEach((a) => a.addEventListener('click', (e) => { e.preventDefault(); openAgreement(true); }));
		// Coming back from the Terms page: open the card only while something still needs accepting.
		if (window.location.hash === '#brightfix-agreement' && !consentOk()) openAgreement(false);
		// Deep links from the assistant (e.g. #brightfix-gemini-tier): open the card that holds
		// the field, scroll to it and flash it once so it's easy to spot.
		const target = window.location.hash && window.location.hash !== '#brightfix-agreement' ? document.getElementById(window.location.hash.slice(1)) : null;
		if (target && target.closest('.brightfix-ui')) {
			const holder = target.closest('.brightfix-section');
			if (holder) setOpen(holder, true, false);
			setTimeout(() => {
				if (target.scrollIntoView) target.scrollIntoView({ behavior: 'smooth', block: 'center' });
				target.classList.remove('brightfix-flash');
				void target.offsetWidth; // Restart the animation if the class was already there.
				target.classList.add('brightfix-flash');
				setTimeout(() => target.classList.remove('brightfix-flash'), 2200);
			}, 60);
		}
		const syncConsent = () => {
			const ok = consentOk();
			if (saveBtn) { saveBtn.disabled = !ok; saveBtn.setAttribute('aria-disabled', String(!ok)); }
			if (saveHint) saveHint.hidden = ok;
			if (badge) {
				badge.textContent = ok ? badge.dataset.ok : badge.dataset.needed;
				badge.classList.toggle('is-ok', ok);
				badge.classList.toggle('is-needed', !ok);
			}
			if (acceptAll) {
				const all = agreeBoxes(provider()).concat(agreeBoxes('plugin'));
				const n = all.filter((x) => x.checked).length;
				acceptAll.checked = all.length > 0 && n === all.length;
				acceptAll.indeterminate = n > 0 && n < all.length;
			}
			document.querySelectorAll('.brightfix-consent').forEach((c) => {
				const all = agreeBoxes(c.dataset.provider);
				c.classList.toggle('is-complete', all.length > 0 && all.every((x) => x.checked));
			});
		};
		document.querySelectorAll('.brightfix-agree').forEach((x) => x.addEventListener('change', () => {
			syncConsent();
			if ((x.dataset.provider === provider() || x.dataset.provider === 'plugin') && consentOk() && typeof window.brightfixLoadModels === 'function') window.brightfixLoadModels(false);
		}));
		document.querySelectorAll('input[name$="[provider]"]').forEach((r) => r.addEventListener('change', syncConsent));
		// "Accept all of the above": ticks (or clears) every box of the selected provider and the Terms.
		if (acceptAll) acceptAll.addEventListener('change', () => {
			agreeBoxes(provider()).concat(agreeBoxes('plugin')).forEach((x) => { x.checked = acceptAll.checked; });
			syncConsent();
			if (consentOk() && typeof window.brightfixLoadModels === 'function') window.brightfixLoadModels(false);
		});
		if (form) form.addEventListener('submit', (e) => {
			if (!consentOk()) {
				e.preventDefault();
				openAgreement(true);
				tell('Please tick every box of the agreement in the Agreement section first. Nothing was saved.', 'Agreement needed');
			}
		});
		syncConsent();
		document.querySelectorAll('.brightfix-consent-withdraw').forEach((b) => {
			b.addEventListener('click', async () => {
				const p = b.dataset.provider;
				const who = p === 'gemini' ? 'Google (Gemini)' : 'Anthropic (Claude)';
				if (!(await ask({ title: 'Stop sending to ' + who + '?', message: 'Brightfix stops contacting ' + who + ' right away: chat, fixes, Test connection and the model list pause until someone accepts again.\n\nYour settings, keys, chats and history stay. This is logged with your name and the time.', confirm: 'Stop sending' }))) return;
				b.disabled = true;
				try {
					await api('consent/withdraw', 'POST', { provider: p });
					window.location.reload();
				} catch (e) {
					b.disabled = false;
					tell(e.message);
				}
			});
		});
		// "Email me a copy": the receipt goes to the logged-in admin's own address.
		document.querySelectorAll('.brightfix-consent-email').forEach((b) => {
			b.addEventListener('click', async () => {
				const out = b.parentNode.querySelector('.brightfix-consent-email-result');
				b.disabled = true;
				if (out) out.textContent = 'Sending…';
				try {
					const d = await api('consent/email', 'POST', { provider: b.dataset.provider });
					if (out) out.textContent = '✓ Sent to ' + d.to + '. Keep it as your copy.';
				} catch (e) {
					if (out) out.textContent = '✗ ' + e.message;
				} finally {
					b.disabled = false;
				}
			});
		});
		// Gemini tier → show the matching warnings.
		const tierSync = () => {
			const t = document.querySelector('input[name$="[gemini_tier]"]:checked');
			const paid = !!t && t.value === 'paid';
			const free = document.querySelector('.brightfix-tier-free');
			const reg = document.querySelector('.brightfix-tier-region');
			if (free) free.hidden = paid;
			if (reg) reg.hidden = paid || !reg.dataset.region;
		};
		document.querySelectorAll('input[name$="[gemini_tier]"]').forEach((r) => r.addEventListener('change', tierSync));
		tierSync();

		const hdr = document.getElementById('brightfix_auth_header');
		const custom = document.getElementById('brightfix_custom_header');
		const toggleHdr = () => { if (hdr && custom) custom.style.display = hdr.value === 'custom' ? '' : 'none'; };
		if (hdr) hdr.addEventListener('change', toggleHdr);
		toggleHdr();

		document.querySelectorAll('.brightfix-reveal').forEach((b) => {
			b.addEventListener('click', () => {
				const input = document.getElementById(b.dataset.target);
				if (!input) return;
				const show = input.type === 'password';
				input.type = show ? 'text' : 'password';
				b.textContent = show ? 'Hide' : 'Show';
			});
		});

		/* ---- Live model dropdown (one per provider; the active one is used) ---- */
		const PICKERS = {
			anthropic: ['brightfix_model', 'brightfix_model_custom', 'brightfix-models-status', 'brightfix-models-refresh'],
			gemini: ['brightfix_gemini_model', 'brightfix_gemini_model_custom', 'brightfix-gmodels-status', 'brightfix-gmodels-refresh']
		};
		let sel, modelCustom, status, refreshBtn;
		const lastModelsBy = {};
		const usePicker = (p) => { [sel, modelCustom, status, refreshBtn] = PICKERS[p].map((id) => document.getElementById(id)); };
		usePicker(provider());
		const fmtDate = (s) => { const d = new Date(s); return isNaN(d) || d.getFullYear() < 2000 ? '' : d.toLocaleDateString(); };
		const currentModel = () => (sel.value === '__custom__' ? modelCustom.value.trim() : sel.value);
		const syncCustom = () => {
			if (!modelCustom) return;
			modelCustom.hidden = sel.value !== '__custom__';
			if (!modelCustom.hidden) modelCustom.focus();
		};
		function selectModel(id) {
			if (!sel) return;
			let opt = Array.from(sel.options).find((o) => o.value === id);
			if (!opt) {
				opt = new Option(id, id);
				sel.insertBefore(opt, sel.firstChild);
			}
			sel.value = id;
			syncCustom();
		}
		/* ---- Effort: grey out levels the selected model doesn't offer ---- */
		const effortSel = document.getElementById('brightfix_effort');
		const effortNote = document.getElementById('brightfix-effort-note');
		const effortNoteText = effortNote ? effortNote.textContent : '';
		const ORDER = ['low', 'medium', 'high', 'xhigh', 'max'];
		let lastModels = null;
		function updateEffort() {
			if (!effortSel || !sel) return;
			const m = lastModels ? lastModels.find((x) => x.id === currentModel()) : null;
			const levels = m && Array.isArray(m.effort) ? m.effort : null; // null = unknown → allow all
			Array.from(effortSel.options).forEach((o) => {
				o.disabled = o.value !== 'default' && levels !== null && !levels.includes(o.value);
			});
			let msg = effortNoteText;
			if (levels !== null && levels.length === 0) {
				msg = 'This model does not support effort, so the setting is ignored for it (the model uses its own default).';
			} else if (effortSel.selectedOptions[0] && effortSel.selectedOptions[0].disabled) {
				const want = ORDER.indexOf(effortSel.value);
				const lower = ORDER.slice(0, want).reverse().find((l) => levels.includes(l));
				const higher = ORDER.slice(want + 1).find((l) => levels.includes(l));
				const pick = lower || higher || 'default';
				msg = 'This model does not offer "' + effortSel.selectedOptions[0].textContent.split(' —')[0] + '"; switched to the nearest level it supports.';
				effortSel.value = pick;
			}
			if (effortNote) effortNote.textContent = msg;
		}
		if (effortSel) effortSel.addEventListener('change', () => { if (effortNote) effortNote.textContent = effortNoteText; updateEffort(); });

		function renderModels(models, keep) {
			lastModels = models;
			lastModelsBy[provider()] = models;
			sel.textContent = '';
			const ids = models.map((m) => m.id);
			if (keep && !ids.includes(keep)) {
				const o = new Option('⚠ ' + keep + ' — not available any more, choose another', keep);
				o.className = 'brightfix-model-missing';
				sel.appendChild(o);
			}
			const groups = [['active', 'Current models'], ['deprecated', 'Deprecated (will be retired)']];
			groups.forEach(([life, label]) => {
				const list = models.filter((m) => m.lifecycle === life);
				if (!list.length) return;
				const g = document.createElement('optgroup');
				g.label = label;
				list.forEach((m) => {
					let text = m.name && m.name !== m.id ? m.name + ' — ' + m.id : m.id;
					if (life === 'deprecated' && fmtDate(m.retires_at)) text += ' · retires ' + fmtDate(m.retires_at);
					g.appendChild(new Option(text, m.id));
				});
				sel.appendChild(g);
			});
			sel.appendChild(new Option('Other model ID…', '__custom__'));
			sel.value = keep && (ids.includes(keep) || sel.querySelector('.brightfix-model-missing')) ? keep : (models.find((m) => m.lifecycle === 'active') || models[0]).id;
			syncCustom();
			updateEffort();
		}
		let modelsReq = 0;
		async function loadModels(refresh) {
			if (!sel || !form) return;
			const mine = ++modelsReq;
			if (!consentOk()) {
				status.className = 'description brightfix-warn';
				status.textContent = 'Accept the Agreement section (below Test connection) to load the model list. Nothing is sent before that.';
				return;
			}
			const keep = currentModel() || sel.dataset.saved || '';
			status.className = 'description';
			status.textContent = refresh ? 'Fetching the latest models…' : 'Loading models…';
			if (refreshBtn) refreshBtn.disabled = true;
			try {
				const d = await api('models', 'POST', { form: formValues(form), refresh: !!refresh });
				if (mine !== modelsReq) return; // A newer request superseded this one.
				if (!d.ok) {
					status.className = 'description brightfix-err';
					status.textContent = 'Could not load the model list: ' + d.error;
					return;
				}
				renderModels(d.models, keep);
				const when = d.cached ? 'cached ' + new Date(d.fetched_at * 1000).toLocaleTimeString() : 'just now';
				const missing = keep && !d.models.some((m) => m.id === keep);
				const dep = d.models.find((m) => m.id === sel.value && m.lifecycle === 'deprecated');
				status.className = 'description' + (missing || dep ? ' brightfix-warn' : '');
				status.textContent = d.models.length + ' models available (updated ' + when + ').' +
					(missing ? ' Your saved model "' + keep + '" is no longer offered — pick another and Save.' : '') +
					(dep ? ' The selected model is deprecated; consider a newer one.' : '');
			} catch (e) {
				if (mine !== modelsReq) return;
				status.className = 'description brightfix-err';
				status.textContent = 'Could not load the model list: ' + e.message + restHint(e);
			} finally {
				if (refreshBtn && mine === modelsReq) refreshBtn.disabled = false;
			}
		}
		if (sel && form) {
			Object.entries(PICKERS).forEach(([p, ids]) => {
				const s2 = document.getElementById(ids[0]);
				const r2 = document.getElementById(ids[3]);
				if (s2) s2.addEventListener('change', () => { if (provider() === p) { syncCustom(); updateEffort(); } });
				if (r2) r2.addEventListener('click', () => { if (provider() === p) loadModels(true); });
			});
			let t = null;
			['auth_mode', 'api_key', 'workspace_id', 'proxy_url', 'proxy_token', 'proxy_auth_header', 'proxy_custom_header', 'proxy_allow_private', 'gemini_api_key'].forEach((k) => {
				Array.from(form.elements).filter((x) => x.name === 'brightfix_settings[' + k + ']').forEach((x) => {
					x.addEventListener('change', () => { clearTimeout(t); t = setTimeout(() => loadModels(false), 300); });
				});
			});
			// Switching provider: show its rows and load its model list.
			document.querySelectorAll('input[name$="[provider]"]').forEach((r) => r.addEventListener('change', () => {
				toggle();
				usePicker(provider());
				lastModels = lastModelsBy[provider()] || null;
				if (sel) loadModels(false);
			}));
			loadModels(false);
			window.brightfixLoadModels = loadModels;
		}

		const btn = document.getElementById('brightfix-test');
		if (!btn || !form) return;
		/* ---- Test connection: live, step-by-step log ---- */
		const RETRY_WAITS = [3, 6]; // seconds before attempt 2 and 3
		const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
		const addStep = (box, s) => {
			const row = el('div', 'brightfix-step ' + s.status);
			row.append(el('span', 'brightfix-step-icon', s.status === 'ok' ? '✓' : s.status === 'warn' ? '!' : '✗'), el('strong', '', s.label + ': '), el('span', '', s.detail));
			box.appendChild(row);
			return row;
		};
		// A "working" line with a spinner and live seconds counter; returns a stop() function.
		const liveLine = (box, text) => {
			const row = el('div', 'brightfix-step run');
			const label = el('span', '', text);
			const secs = el('span', 'brightfix-secs', '');
			row.append(el('span', 'brightfix-spin'), label, secs);
			box.appendChild(row);
			const t0 = Date.now();
			const timer = setInterval(() => { secs.textContent = ' ' + Math.floor((Date.now() - t0) / 1000) + 's'; }, 250);
			return { row, label, stop: () => { clearInterval(timer); row.remove(); } };
		};
		btn.addEventListener('click', async () => {
			const out = document.getElementById('brightfix-test-result');
			const box = document.getElementById('brightfix-test-steps');
			if (!consentOk()) {
				out.className = 'brightfix-test-result brightfix-err';
				out.textContent = '✗ Accept the Agreement section (below) first. Nothing was sent.';
				box.hidden = true;
				return;
			}
			out.className = 'brightfix-test-result';
			out.textContent = 'Testing the values in the form…';
			box.textContent = '';
			box.hidden = false;
			btn.disabled = true;
			const fv = formValues(form);
			let d = null;
			try {
				// 1. Settings checks (instant).
				let live = liveLine(box, 'Checking your settings…');
				const p = await api('test', 'POST', { form: fv, stage: 'prepare' });
				live.stop();
				(p.steps || []).forEach((s) => addStep(box, s));
				if (!p.ready) {
					d = p;
				} else {
					// 2. Test request, with visible retries when the AI service is busy.
					const total = RETRY_WAITS.length + 1;
					const who = (p.label || 'the AI').replace(/ request$/, '');
					for (let attempt = 1; attempt <= total; attempt++) {
						const of = ' (attempt ' + attempt + ' of ' + total + ')';
						live = liveLine(box, 'Sending a test message to ' + who + ' — ' + p.model + of + '…');
						try {
							d = await api('test', 'POST', { form: fv, stage: 'call' });
						} catch (e) {
							// The request to this site dropped (e.g. sandbox or host timeout): count it as a failed attempt.
							if (e.code !== 'network') throw e;
							d = { ok: false, retryable: true, steps: [{ status: 'fail', label: who + ' request', detail: 'The connection to this site dropped before an answer came back. ' + e.message }] };
						}
						live.stop();
						const last = (d.steps || [])[d.steps.length - 1];
						if (d.ok || !d.retryable || attempt === total) {
							(d.steps || []).forEach((s) => {
								const step = Object.assign({}, s);
								if (attempt > 1 && s === last) step.label = s.label + of;
								addStep(box, step);
							});
							if (!d.ok && d.retryable) {
								addStep(box, { status: 'fail', label: 'Stopped', detail: 'Gave up after ' + total + ' attempts. ' + who + ' is still busy — try again in a few minutes, or pick another model above.' });
							}
							break;
						}
						addStep(box, { status: 'warn', label: 'Attempt ' + attempt + ' of ' + total, detail: who + ' is busy right now (temporary).' });
						const wait = RETRY_WAITS[attempt - 1];
						const cd = liveLine(box, '');
						for (let left = wait; left > 0; left--) {
							cd.label.textContent = 'Retrying in ' + left + 's — attempt ' + (attempt + 1) + ' of ' + total + '…';
							await sleep(1000);
						}
						cd.stop();
					}
				}
				out.classList.add(d.ok ? 'ok' : 'err');
				out.textContent = d.ok ? '✓ Connected. You can save these settings.' : '✗ Not working yet. Details below.';
				if (d.models && d.models.length) {
					const wrap = el('div', 'brightfix-step warn');
					wrap.append(el('span', 'brightfix-step-icon', '→'), el('strong', '', 'Use one of these models: '));
					d.models.slice(0, 12).forEach((m) => {
						const b = el('button', 'button button-small brightfix-ml', m);
						b.type = 'button';
						b.addEventListener('click', () => { selectModel(m); if (sel) sel.focus(); });
						wrap.appendChild(b);
					});
					box.appendChild(wrap);
				}
				box.hidden = !box.childNodes.length;
			} catch (e) {
				box.querySelectorAll('.brightfix-step.run').forEach((r) => r.remove());
				out.classList.add('err');
				out.textContent = '✗ ' + e.message + restHint(e);
			} finally {
				btn.disabled = false;
			}
		});
	}

	const root = document.getElementById('brightfix-app');
	if (!root) { initSettings(); return; }
	root.textContent = '';

	/* ------------------------------------------------------------- app state */

	const state = { history: [], busy: false, stop: false, proposals: {}, sel: new Set(), openSec: {}, bulkMsg: {}, suggestions: [], threads: [], thread: '', usage: cfg.usage || null };
	const historyOn = cfg.historyDays === undefined ? true : Number(cfg.historyDays) > 0;
	const LS_KEY = 'brightfix_last_thread';
	const remember = (id) => { try { window.localStorage.setItem(LS_KEY, id || ''); } catch (e) { /* storage blocked */ } };
	const recall = () => { try { return window.localStorage.getItem(LS_KEY) || ''; } catch (e) { return ''; } };

	function ago(ts) {
		if (!ts) return '';
		const s = Math.max(0, Math.floor(Date.now() / 1000 - ts));
		if (s < 60) return 'just now';
		if (s < 3600) return Math.floor(s / 60) + ' min ago';
		if (s < 86400) return Math.floor(s / 3600) + ' h ago';
		const d = Math.floor(s / 86400);
		return d === 1 ? 'yesterday' : d + ' days ago';
	}
	const threadTitle = (id) => { const t = state.threads.find((x) => x.id === id); return t ? t.title : ''; };

	const QUICK = [
		['Full SEO + performance audit', 'Run a full audit of this site (SEO, performance, security). Summarize the most important issues ranked by impact, then propose the safest fixes you can make.'],
		['Missing meta descriptions', 'Find published posts and pages that have no meta description. For the 10 most important ones, read them and propose an SEO title and meta description in the language of each page.'],
		['Missing image alt text', 'List images missing alt text and propose good alt text for the first 15 (use the post context where available).'],
		['Why is my site slow?', 'Investigate why this site may be slow: fetch the homepage, check plugins, caching, autoloaded options and database bloat. Give me a prioritized plan and propose any safe cleanups.'],
		['Analyze debug log', 'Read the debug log and explain each distinct error: likely cause, which plugin or theme is responsible, and how to fix it.'],
		['Improve homepage SEO', 'Fetch the homepage and review its title, meta description, headings, Open Graph and structured data. Tell me what to improve and propose changes you can make.'],
		['Clean up spam comments', 'Clean up the pending spam comments with one rule. First read a sample of the pending comments with list_comments, then propose a comment clean-up (propose_comment_cleanup) that matches ANY of these: comments clearly not written in ' + (cfg.siteLang && cfg.siteLang !== 'English' ? cfg.siteLang + ' or English' : 'English') + '; random letters or short codes; pingbacks and trackbacks; the same email used under 3 or more different names; spam words you see in the sample (also check the author name); 2 or more links. Action: mark as spam. Pending comments only; don\u2019t touch approved ones. Tell me how many match and how many are left alone, and point out any example that looks like a real visitor. I\u2019ll decide on the card whether to save it as a rule for new comments.']
	];
	const QUICK_MORE = [
		['Find spam or junk pages', 'List published posts and pages (all public types) and find spam or junk items: gibberish titles, empty or nonsense content, obvious spam. Propose moving them to the Trash, and note where the spam comes from if you can tell.'],
		['Clean up the database', 'Check database health (autoloaded options, old revisions, expired transients, orphaned data) and propose the safe clean-ups, with counts. Warn me about anything that cannot be undone.'],
		['Fix duplicate titles', 'Find posts and pages that share the same title and propose a distinct, descriptive title for each, in the language of the page.'],
		['Write missing excerpts', 'Find the 10 most recent posts without an excerpt and propose a short excerpt for each, in the language of the post.'],
		['Find thin content', 'Find posts and pages with very little text (under 300 words) and suggest what to add to each. Save the suggestions.'],
		['Check robots.txt & sitemap', 'Check robots.txt and the XML sitemap: is anything important blocked, is the sitemap reachable and referenced? Explain and give the exact fixes.'],
		['Security check', 'Run the security part of the audit and explain each issue in plain language with how to fix it. Propose what you can.'],
		['Review site title & tagline', 'Review the site title and tagline for SEO and clarity, and propose better ones if needed.']
	];

	/* ---------------------------------------------------------------- layout */

	const tabsBar = el('div', 'brightfix-tabs');
	tabsBar.setAttribute('role', 'tablist');
	const panels = { chat: el('div'), audit: el('div'), proposals: el('div'), suggestions: el('div'), rules: el('div') };
	const tabBtns = {};
	[['chat', 'Chat'], ['audit', 'Audit'], ['proposals', 'Approvals'], ['suggestions', 'Suggestions'], ['rules', 'Rules']].forEach(([key, label]) => {
		const b = el('button', 'brightfix-tab', label);
		b.type = 'button';
		b.setAttribute('role', 'tab');
		b.addEventListener('click', () => setTab(key));
		tabsBar.appendChild(b);
		tabBtns[key] = b;
	});
	root.appendChild(tabsBar);
	Object.values(panels).forEach((p) => root.appendChild(p));
	const toast = el('div', 'brightfix-toast');
	toast.setAttribute('role', 'status');
	toast.hidden = true;
	root.appendChild(toast);
	let toastTimer = null;
	function flash(msg) {
		toast.textContent = msg;
		toast.hidden = false;
		clearTimeout(toastTimer);
		toastTimer = setTimeout(() => { toast.hidden = true; }, 4000);
	}

	function setTab(t) {
		Object.keys(panels).forEach((k) => {
			panels[k].hidden = k !== t;
			tabBtns[k].classList.toggle('active', k === t);
			tabBtns[k].setAttribute('aria-selected', String(k === t));
		});
		if (t === 'proposals' || t === 'suggestions') whileLoading(panels[t], t === 'proposals' ? 'Loading changes waiting for approval\u2026' : 'Loading suggestions\u2026', () => loadProposals());
		if (t === 'audit' && typeof loadLastAudit === 'function') whileLoading(panels.audit, 'Loading the last audit\u2026', () => loadLastAudit());
		if (t === 'rules' && typeof loadRules === 'function') whileLoading(panels.rules, 'Loading comment rules\u2026', () => loadRules());
	}
	const pendingList = () => Object.values(state.proposals).filter((p) => p.status === 'pending');
	const openSuggestions = () => state.suggestions.filter((x) => x.status === 'open');
	function updateBadge() {
		[['proposals', 'Approvals', pendingList().length], ['suggestions', 'Suggestions', openSuggestions().length], ['rules', 'Rules', state.rulesOn || 0]].forEach(([k, label, n]) => {
			tabBtns[k].textContent = label;
			if (n) tabBtns[k].appendChild(el('span', 'brightfix-badge', String(n)));
		});
	}

	/* -------------------------------------------------------- proposal cards */

	// ctx: 'chat' (inside a reply) or 'inbox' (Approvals tab).
	function renderCard(p, ctx = 'chat') {
		if (ctx === 'chat' && p.status === 'pending' && p.snoozed) {
			const s = el('div', 'brightfix-card snoozed');
			s.dataset.pid = p.id;
			s.dataset.ctx = ctx;
			s.appendChild(el('span', '', '⏱ Saved for later: ' + p.label + ' — waiting in the '));
			const a = el('button', 'button-link', 'Approvals tab');
			a.type = 'button';
			a.addEventListener('click', () => setTab('proposals'));
			s.appendChild(a);
			return s;
		}
		const c = el('div', 'brightfix-card ' + p.status + (!p.reversible && p.status === 'pending' ? ' is-irreversible' : ''));
		c.dataset.pid = p.id;
		c.dataset.ctx = ctx;
		if (ctx === 'inbox') {
			// Select for bulk actions.
			const head = el('label', 'brightfix-card-head');
			const pick = el('input', 'brightfix-pick');
			pick.type = 'checkbox';
			pick.checked = state.sel.has(p.id);
			pick.setAttribute('aria-label', 'Select: ' + p.label);
			pick.addEventListener('change', () => {
				if (pick.checked) state.sel.add(p.id); else state.sel.delete(p.id);
				refreshToolbars();
			});
			head.append(pick, el('span', 't', p.label));
			if (p.lang) head.appendChild(langTag(p));
			c.appendChild(head);
		} else {
			const t = el('div', 't', p.label);
			if (p.lang) t.appendChild(langTag(p));
			c.appendChild(t);
		}
		if (!p.reversible && p.status === 'pending') {
			const low = p.risk === 'low';
			const b = el('div', 'brightfix-irrev ' + (low ? 'is-low' : 'is-check'), low ? '⚠ Can\u2019t be undone · low risk' : '⚠ Can\u2019t be undone · check before applying');
			b.title = low ? 'Removes leftovers nothing on your site needs, but there is no Undo.' : 'Removes something you might want back later, and there is no Undo. A database backup is wise.';
			c.appendChild(b);
		}
		if (p.reason) c.appendChild(el('div', 'r', p.reason));
		if (p.explain) {
			const ex = el('div', 'brightfix-explain');
			ex.append(el('strong', '', 'What this means: '), document.createTextNode(p.explain));
			c.appendChild(ex);
		}
		if (ctx === 'inbox') {
			const ts = p.status === 'applied' && p.applied_at ? p.applied_at : p.created;
			const meta = el('div', 'brightfix-meta', (p.status === 'applied' && p.applied_at ? 'Applied ' : 'Proposed ') + ago(ts) + ' · ');
			meta.appendChild(timeEl(ts));
			const ck = p.status === 'pending' && state.checks && state.checks[p.id];
			if (ck) meta.appendChild(el('span', 'brightfix-ck ' + (ck.ok ? 'ok' : 'bad'), ck.ok ? '✓ still valid (checked ' + ago(ck.at) + ')' : '⚠ ' + (ck.why || 'Changed since it was proposed')));
			const tt = p.thread_id && threadTitle(p.thread_id);
			if (tt) {
				meta.appendChild(document.createTextNode(' · from chat “' + tt + '” '));
				const o = el('button', 'button-link', 'Open chat');
				o.type = 'button';
				o.addEventListener('click', () => { setTab('chat'); openThread(p.thread_id); });
				meta.appendChild(o);
			}
			c.appendChild(meta);
		}

		if (p.type === 'comment_cleanup' && p.cleanup) c.appendChild(cleanupBlock(p, ctx));
		if (p.type !== 'db_cleanup' && p.type !== 'comment_cleanup') { // A clean-up has no before/after value: its explanation says what happens.
			const diff = el('div', 'brightfix-diff');
			diff.appendChild(el('div', 'k', 'Before'));
			diff.appendChild(Array.isArray(p.items) && p.items.length ? commentList(p) : el('div', 'old', fmt(p.before)));
			diff.appendChild(el('div', 'k', 'After'));
			diff.appendChild(el('div', 'new', fmt(p.after)));
			c.appendChild(diff);
		}
		// The change is in a language the admin may not read: show what it means.
		if (p.meaning) {
			const mn = el('div', 'brightfix-meaning');
			mn.append(el('strong', '', 'Means: '), document.createTextNode(p.meaning));
			mn.title = 'A translation for you. The site gets the ' + (p.lang_name || p.lang || '') + ' text above.';
			c.appendChild(mn);
		}

		const act = el('div', 'brightfix-actions');
		if (p.status === 'pending') {
			const ok = el('button', 'button button-primary', 'Check & apply');
			ok.title = 'Re-checks the site as it is now, then applies the change';
			ok.addEventListener('click', () => checkAndApply(p.id, ok));
			act.appendChild(ok);
			if (ctx === 'chat') {
				const later = el('button', 'button', '⏱ Later');
				later.title = 'Decide later: it waits in the Approvals tab';
				later.addEventListener('click', () => snooze(p.id, later));
				act.appendChild(later);
			} else {
				const re = el('button', 'button', 'Ask ' + AI + ' to re-check');
				re.title = AI + ' looks at the page again and updates the proposal if needed';
				re.addEventListener('click', () => askRecheck(p, ''));
				act.appendChild(re);
			}
			const no = el('button', 'button', 'Reject');
			no.addEventListener('click', () => doAction(p.id, 'reject', no));
			act.appendChild(no);
		} else {
			act.appendChild(el('span', 'brightfix-status', p.status));
			if (p.status === 'applied' && p.reversible) {
				const un = el('button', 'button', 'Undo');
				un.addEventListener('click', () => doAction(p.id, 'undo', un));
				act.appendChild(un);
			}
			if (ctx === 'inbox' && ['rejected', 'undone', 'failed'].includes(p.status)) {
				const back = el('button', 'button', 'Restore');
				back.title = 'Back to "Waiting for approval" (it is re-checked when you apply it)';
				back.addEventListener('click', () => doAction(p.id, 'restore', back));
				const del = el('button', 'button', 'Delete');
				del.title = 'Delete permanently (the AI may propose it again later)';
				del.addEventListener('click', async () => { if (await ask({ tone: 'danger', title: 'Delete this item permanently?', message: 'It is removed from the list. ' + AI + ' may propose it again later; use "Don\u2019t suggest again" to prevent that.', confirm: 'Delete' })) doAction(p.id, 'delete', del); });
				const blk = el('button', 'button brightfix-danger', 'Don\u2019t suggest again');
				blk.title = 'Move it to the Blocked list: ' + AI + ' will not propose this change again (you can unblock it later)';
				blk.addEventListener('click', () => doAction(p.id, 'block', blk));
				act.append(back, del, blk);
			}
			if (ctx === 'inbox' && p.status === 'blocked') {
				const ub = el('button', 'button', 'Unblock');
				ub.title = AI + ' may propose this change again';
				ub.addEventListener('click', () => doAction(p.id, 'unblock', ub));
				const del = el('button', 'button', 'Delete');
				del.title = 'Remove from the list (the AI may propose it again)';
				del.addEventListener('click', async () => { if (await ask({ tone: 'danger', title: 'Delete this blocked item?', message: 'It is removed from the list and is no longer blocked, so ' + AI + ' may propose it again.', confirm: 'Delete' })) doAction(p.id, 'delete', del); });
				act.append(ub, del);
			}
			if (p.message) act.appendChild(trashAwareMessage(p));
		}
		const ht = cardHint(p, ctx);
		if (ht) act.appendChild(hint(ht));
		if (p.edit_url) {
			const a = el('a', '', 'Open in editor');
			a.href = p.edit_url;
			a.target = '_blank';
			a.rel = 'noopener';
			act.appendChild(a);
		}
		if (p.can_make_rule && p.status !== 'undone' && p.status !== 'rejected') {
			const mr = el('button', 'button', 'Make a rule from these');
			mr.type = 'button';
			mr.title = 'Brightfix looks at what these comments share (on your server, no AI) and opens a pre-filled rule for new comments. You check it before saving.';
			mr.addEventListener('click', () => makeRuleFrom(p));
			act.appendChild(mr);
		}
		if (p.comments_url) {
			const a = el('a', '', 'Open Comments');
			a.href = p.comments_url;
			a.target = '_blank';
			a.rel = 'noopener';
			a.title = 'Open WordPress\u2019s Comments screen (new tab)';
			act.appendChild(a);
		}
		c.appendChild(act);
		return c;
	}

	/* "Sort by" picker used by the Approvals and Suggestions lists. */
	function sortPicker(options, current, onChange) {
		const w = el('label', 'brightfix-sortpick');
		w.appendChild(el('span', '', 'Sort by'));
		const sel = el('select');
		options.forEach(([v, label]) => sel.appendChild(new Option(label, v)));
		sel.value = current;
		sel.addEventListener('change', () => onChange(sel.value));
		w.appendChild(sel);
		return w;
	}
	const byText = (a, b) => String(a).localeCompare(String(b));

	function cardHint(p, ctx) {
		const undo = p.reversible ? 'Undo is available afterwards.' : 'This one cannot be undone: back up first.';
		if (p.status === 'pending') {
			return 'Check & apply — first checks the page has not changed since, then makes this change. ' + undo + '\n'
				+ (ctx === 'chat' ? '⏱ Later — keeps it waiting in the Approvals tab.\n' : 'Ask ' + AI + ' to re-check — ' + AI + ' looks at the page again and updates the proposal if needed.\n')
				+ 'Reject — nothing changes; it moves to Rejected (you can restore it).';
		}
		if (p.status === 'applied') return p.reversible ? 'Undo — puts the previous value back (it asks first if someone edited it since).' : 'This change cannot be undone.';
		if (ctx === 'inbox' && ['rejected', 'undone', 'failed'].includes(p.status)) {
			return 'Restore — back to "Waiting for approval".\nDelete — removes it; ' + AI + ' may propose it again later.\nDon\u2019t suggest again — moves it to Blocked: ' + AI + ' won\u2019t propose it again until you unblock it.';
		}
		if (ctx === 'inbox' && p.status === 'blocked') return 'Unblock — back to Rejected; ' + AI + ' may propose it again.\nDelete — removes it from the list (and it is no longer blocked).';
		return '';
	}

	function track(p, ctx) {
		state.proposals[p.id] = p;
		updateBadge();
		return renderCard(p, ctx);
	}

	/* "Moved 18 item(s) to the Trash…": the word Trash links to WordPress's Trash screen. */
	function trashAwareMessage(p) {
		const span = el('span', 'brightfix-msgtext');
		const links = Array.isArray(p.trash_links) ? p.trash_links : [];
		const mk = (text, l) => {
			const a = el('a', 'brightfix-trash-link', text);
			a.href = l.url;
			a.target = '_blank';
			a.rel = 'noopener';
			a.title = 'Open the ' + l.label + ' Trash in WordPress (new tab)';
			return a;
		};
		const at = p.message.indexOf('Trash');
		if (!links.length || at < 0) { span.textContent = p.message; return span; }
		span.append(document.createTextNode(p.message.slice(0, at)));
		span.append(links.length === 1 ? mk('Trash', links[0]) : document.createTextNode('Trash'));
		span.append(document.createTextNode(p.message.slice(at + 5)));
		if (links.length > 1) {
			span.append(document.createTextNode(' Open the Trash: '));
			links.forEach((l, i) => {
				if (i) span.append(document.createTextNode(' · '));
				span.append(mk(l.label + ' (' + l.count + ')', l));
			});
		}
		return span;
	}

	function replaceCards(p) {
		state.proposals[p.id] = p;
		document.querySelectorAll('.brightfix-card[data-pid="' + p.id + '"]').forEach((old) => old.replaceWith(renderCard(p, old.dataset.ctx || 'chat')));
		document.querySelectorAll('.brightfix-pending-bar').forEach((b) => b.refresh && b.refresh());
		updateBadge();
		if (typeof syncApproveAll === 'function') syncApproveAll();
		if (!panels.proposals.hidden && typeof renderInbox === 'function') renderInbox();
	}

	/* A card whose proposal no longer exists (replaced by a newer version, or deleted): say so,
	   stop counting it as waiting, and refresh every count. */
	function markGone(id, text) {
		delete state.proposals[id];
		state.sel.delete(id);
		document.querySelectorAll('.brightfix-card[data-pid="' + id + '"]').forEach((c) => {
			const g = el('div', 'brightfix-card brightfix-card-gone', text);
			g.dataset.pid = id;
			c.replaceWith(g);
		});
		document.querySelectorAll('.brightfix-pending-bar').forEach((b) => b.refresh && b.refresh());
		updateBadge();
	}

	function forget(id) {
		delete state.proposals[id];
		state.sel.delete(id);
		document.querySelectorAll('.brightfix-card[data-pid="' + id + '"]').forEach((n) => n.remove());
		updateBadge();
		if (!panels.proposals.hidden && typeof renderInbox === 'function') renderInbox();
	}

	async function doAction(id, action, btn, force = false) {
		if (action === 'approve' && needConsent('apply')) return false;
		const cp = state.proposals[id];
		if (cp && cp.type === 'comment_cleanup' && (action === 'approve' || action === 'undo')) return runCleanup(cp, action, btn);
		btn.disabled = true;
		try {
			const r = await api('proposals/' + id + '/' + action, 'POST', { force });
			if (r && r.deleted) forget(id); else replaceCards(r);
			return true;
		} catch (e) {
			btn.disabled = false;
			if (e.status === 409 && e.code === 'brightfix_conflict') {
				const cur = e.data && e.data.current !== undefined ? '\n\nCurrent value:\n' + fmt(e.data.current) : '';
				if (await ask({ tone: 'warn', title: 'Edited since it was proposed', message: e.message + cur, confirm: action === 'undo' ? 'Undo anyway' : 'Apply anyway', cancel: 'Keep it as it is' })) return doAction(id, action, btn, true);
				return false;
			}
			if (e.status === 404) { markGone(id, '↻ This change no longer exists (it was replaced by a newer version or deleted). Nothing was applied.'); loadProposals(); return false; }
			tell(e.message);
			loadProposals();
			return false;
		}
	}

	function renderChecks(box, checks) {
		box.textContent = '';
		(checks || []).forEach((c) => box.appendChild(el('div', 'brightfix-check ' + c.state, (c.state === 'ok' ? '✓ ' : c.state === 'warn' ? '! ' : '✗ ') + c.text)));
	}

	/* Every Apply first re-checks the live site (the proposal may be days old). */
	async function checkAndApply(id, btn) {
		const p = state.proposals[id];
		const card = btn.closest('.brightfix-card');
		let box = card.querySelector('.brightfix-checks');
		if (!box) {
			box = el('div', 'brightfix-checks');
			card.insertBefore(box, card.querySelector('.brightfix-actions'));
		}
		box.textContent = '';
		box.append(el('span', 'brightfix-spin'), el('span', '', 'Checking the site as it is now…'));
		btn.disabled = true;
		let c;
		try {
			c = await api('proposals/' + id + '/check', 'POST', {});
		} catch (e) {
			box.textContent = '⚠ Could not check: ' + e.message;
			btn.disabled = false;
			return;
		}
		renderChecks(box, c.checks);
		if (c.ok) {
			if (p && !p.reversible && !(await ask({ tone: 'warn', title: '\u201c' + p.label + '\u201d can\u2019t be undone', message: (p.explain ? p.explain + '\n\n' : '') + (p.risk === 'low' ? 'Low risk: it only removes leftovers.' : 'A database backup is wise before you continue.'), confirm: 'Apply' }))) { btn.disabled = false; return; }
			if (await doAction(id, 'approve', btn)) {
				document.querySelectorAll('.brightfix-card[data-pid="' + id + '"]').forEach((cd) => cd.appendChild(el('div', 'brightfix-check ok', '✓ Re-checked against the live site before applying.')));
			}
			return;
		}
		btn.disabled = false;
		const row = el('div', 'brightfix-actions');
		if (c.can_force) {
			const f = el('button', 'button', 'Apply anyway (overwrite)');
			f.addEventListener('click', () => doAction(id, 'approve', f, true));
			row.appendChild(f);
		}
		const ask = el('button', 'button button-primary', 'Ask ' + AI + ' to redo it');
		ask.addEventListener('click', () => askRecheck(p, (c.checks || []).filter((x) => x.state !== 'ok').map((x) => x.text).join(' ')));
		row.appendChild(ask);
		box.appendChild(row);
	}

	async function snooze(id, btn) {
		btn.disabled = true;
		try {
			replaceCards(await api('proposals/' + id + '/snooze', 'POST', { snoozed: true }));
			flash('Saved for later in the Approvals tab. It is re-checked when you apply it.');
		} catch (e) {
			btn.disabled = false;
			tell(e.message);
		}
	}

	async function askRecheck(p, why) {
		if (!p || state.busy) return;
		const prompt = 'Re-check this pending change against the site as it is now: "' + p.label + '".' + (why ? ' The automatic check said: ' + why : '') + ' If it is still right, say so. If not, propose an updated version (it replaces the old one).';
		setTab('chat');
		if (p.thread_id && p.thread_id !== state.thread && state.threads.some((t) => t.id === p.thread_id)) await openThread(p.thread_id);
		submit(prompt);
	}

	/* ------------------------------------------------------------ chat panel */

	if (!cfg.configured) {
		const n = el('div', 'brightfix-notice');
		n.appendChild(document.createTextNode(AI + ' is not connected yet. '));
		const a = el('a', '', 'Connect it in Settings (Claude or Gemini)');
		a.href = cfg.settingsUrl;
		n.append(a, document.createTextNode('.'));
		panels.chat.appendChild(n);
	} else if (!cfg.consent) {
		// Checked again on the server for every request; this only explains why chat won't work.
		const n = el('div', 'brightfix-notice brightfix-notice-consent');
		n.appendChild(document.createTextNode('Before ' + AI + ' can be used, accept the agreement for ' + (cfg.provider === 'gemini' ? 'Google (Gemini)' : 'Anthropic (Claude)') + '. Nothing is sent until then. '));
		const a = el('a', '', 'Open Settings → Agreement');
		a.href = cfg.settingsUrl + '#brightfix-agreement';
		n.append(a, document.createTextNode('.'));
		panels.chat.appendChild(n);
	}
	if (cfg.provider === 'gemini' && cfg.geminiTier !== 'paid') {
		const n = el('div', 'brightfix-notice brightfix-notice-warn brightfix-tier-note');
		n.appendChild(document.createTextNode(
			(cfg.geminiTier === 'free' ? 'Gemini free tier: ' : 'Gemini tier not confirmed as paid: ') +
			'on the free tier Google may use what you send to improve its products, and human reviewers may read it. Don\'t paste personal or confidential data.' +
			(cfg.region ? ' This site looks like it is in the EU/EEA, Switzerland or the UK, where Google allows only the paid tier.' : '') + ' '));
		const a = el('a', '', 'Gemini tier settings');
		a.href = cfg.settingsUrl + '#brightfix-gemini-tier';
		n.append(a, document.createTextNode('.'));
		panels.chat.appendChild(n);
	}
	// Suggested prompts: optional shortcuts. You can ignore them and type anything.
	const prompts = el('div', 'brightfix-prompts');
	const pHead = el('div', 'brightfix-prompts-head');
	pHead.append(el('span', 'brightfix-prompts-title', 'Suggested prompts'), el('span', 'brightfix-prompts-note', 'Optional — click one, or just type your own question below.'));
	const pToggle = el('button', 'button-link brightfix-prompts-toggle', 'Hide');
	pToggle.type = 'button';
	pHead.appendChild(pToggle);
	const chips = el('div', 'brightfix-chips');
	const addChip = (box, [label, prompt]) => {
		const b = el('button', 'brightfix-chip', label);
		b.type = 'button';
		b.title = prompt;
		b.addEventListener('click', async () => { if (await chooseChat()) submit(prompt); });
		box.appendChild(b);
	};
	QUICK.forEach((q) => addChip(chips, q));
	const moreChips = el('div', 'brightfix-chips brightfix-chips-more');
	moreChips.hidden = true;
	QUICK_MORE.forEach((q) => addChip(moreChips, q));
	const moreBtn = el('button', 'brightfix-chip brightfix-chip-more', '+ ' + QUICK_MORE.length + ' more');
	moreBtn.type = 'button';
	moreBtn.setAttribute('aria-expanded', 'false');
	moreBtn.addEventListener('click', () => {
		moreChips.hidden = !moreChips.hidden;
		moreBtn.textContent = moreChips.hidden ? '+ ' + QUICK_MORE.length + ' more' : 'Fewer';
		moreBtn.setAttribute('aria-expanded', String(!moreChips.hidden));
	});
	chips.appendChild(moreBtn);
	prompts.append(pHead, chips, moreChips);
	const LS_PROMPTS = 'brightfix_prompts_hidden';
	const setPrompts = (hidden, remember) => {
		prompts.classList.toggle('is-hidden', hidden);
		pToggle.textContent = hidden ? 'Show' : 'Hide';
		pToggle.setAttribute('aria-expanded', String(!hidden));
		if (remember) { try { window.localStorage.setItem(LS_PROMPTS, hidden ? '1' : ''); } catch (e) { /* storage blocked */ } }
	};
	pToggle.addEventListener('click', () => setPrompts(!prompts.classList.contains('is-hidden'), true));
	try { setPrompts(window.localStorage.getItem(LS_PROMPTS) === '1', false); } catch (e) { setPrompts(false, false); }

	const chat = el('div', 'brightfix-chat');
	const log = el('div', 'brightfix-log');
	log.setAttribute('aria-live', 'polite');
	const inputRow = el('div', 'brightfix-input');
	const ta = el('textarea');
	ta.placeholder = 'Ask ' + AI + ' about your site’s SEO, speed or errors…  (Enter to send, Shift+Enter for a new line)';
	ta.setAttribute('aria-label', 'Message');
	const send = el('button', 'button button-primary', 'Send');
	const stopBtn = el('button', 'button', 'Stop');
	send.dataset.nobusy = stopBtn.dataset.nobusy = '1'; // The chat shows its own "working…" line.
	stopBtn.hidden = true;
	const reset = el('button', 'button', 'New chat');

	// Per-chat effort (starts at the Settings value; levels the model lacks are greyed out).
	const effortPick = el('select', 'brightfix-effort-pick');
	effortPick.setAttribute('aria-label', 'Effort for this chat');
	effortPick.title = 'Effort for this chat: higher = more thorough, slower, more tokens';
	const levels = Array.isArray(cfg.effortLevels) ? cfg.effortLevels : null;
	Object.entries(cfg.effortLabels || {}).forEach(([val, label]) => {
		const o = new Option('Effort: ' + label.split(' —')[0], val);
		o.disabled = val !== 'default' && levels !== null && !levels.includes(val);
		effortPick.appendChild(o);
	});
	effortPick.value = cfg.effort || 'medium';
	if (effortPick.selectedOptions[0] && effortPick.selectedOptions[0].disabled) effortPick.value = 'default';
	if (levels !== null && levels.length === 0) { effortPick.disabled = true; effortPick.title = 'This model does not support effort'; }
	const side = el('div', 'brightfix-side');
	side.append(effortPick, el('div', 'brightfix-btns'));
	side.lastChild.append(send, stopBtn, reset);
	inputRow.append(ta, side);
	const foot = el('div', 'brightfix-foot');
	// The provider's terms ask us to tell users that AI output must be checked.
	const disclaimer = el('p', 'brightfix-disclaimer', AI + ' can be wrong or out of date. Check facts before relying on them. Nothing changes on your site until you approve it.');
	chat.append(log, inputRow, disclaimer, foot);

	// Saved chats (left column).
	const sidebar = el('aside', 'brightfix-threads');
	sidebar.setAttribute('aria-label', 'Saved chats');
	/*
	 * Shared feedback for every "Refresh" button: it dims and spins while working (for at
	 * least a moment, so a fast reload is still visible), then a short note says what happened.
	 */
	async function refreshing(btn, work, note, okText) {
		if (btn.disabled) return false;
		const label = btn.textContent;
		const icon = btn.classList.contains('brightfix-icon-btn');
		btn.disabled = true;
		btn.classList.add('is-loading');
		btn.setAttribute('aria-busy', 'true');
		if (!icon) btn.textContent = 'Refreshing…';
		const t0 = Date.now();
		let err = null;
		try { await work(); } catch (e) { err = e; }
		const wait = 700 - (Date.now() - t0);
		if (wait > 0) await new Promise((r) => setTimeout(r, wait));
		btn.disabled = false;
		btn.classList.remove('is-loading');
		btn.removeAttribute('aria-busy');
		btn.textContent = label;
		if (note) {
			const time = new Date().toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
			note.hidden = false;
			note.className = 'brightfix-refresh-note ' + (err ? 'is-err' : 'is-ok');
			note.textContent = err ? '✗ Couldn\u2019t refresh: ' + err.message : '✓ Up to date (' + time + ')' + (okText ? ' — ' + okText() : '') + '.';
			clearTimeout(note.timer);
			note.timer = setTimeout(() => { note.hidden = true; }, err ? 15000 : 6000);
		} else if (err) {
			tell(err.message, 'Couldn\u2019t refresh');
		}
		return !err;
	}

	const sideHead = el('div', 'brightfix-threads-head');
	sideHead.appendChild(el('b', '', 'Chats'));
	const tRefresh = el('button', 'brightfix-icon-btn', '↻');
	tRefresh.type = 'button';
	tRefresh.title = 'Refresh the chat list';
	tRefresh.setAttribute('aria-label', 'Refresh the chat list');
	tRefresh.addEventListener('click', () => refreshing(tRefresh, async () => {
		state.threadHits = null;
		await loadThreads(true);
		if (state.qT) tSearch.input.dispatchEvent(new Event('input'));
	}));
	const tNew = el('button', 'button button-small brightfix-new-chat', '＋ New chat');
	tNew.type = 'button';
	tNew.title = 'Start a new, empty chat';
	tNew.addEventListener('click', () => { setTab('chat'); newChat(); });
	const tHeadBtns = el('span', 'brightfix-threads-head-btns');
	tHeadBtns.append(tNew, tRefresh);
	sideHead.appendChild(tHeadBtns);
	const threadList = el('ul', 'brightfix-thread-list');
	const tSearch = searchBox('Search chats…', async (q) => {
		state.qT = q;
		if (!q) { state.threadHits = null; renderThreads(); return; }
		try {
			const d = await api('threads?q=' + encodeURIComponent(q));
			if (state.qT !== q) return; // a newer search is running
			state.threadHits = Array.isArray(d.threads) ? d.threads : [];
		} catch (e) {
			state.threadHits = state.threads.filter((t) => matches(q, [t.title]));
		}
		renderThreads();
	}, 250);
	const sideNote = el('p', 'brightfix-threads-note');
	sidebar.append(sideHead, tSearch.wrap, threadList, sideNote);
	const chatMain = el('div', 'brightfix-chat-main');
	chatMain.append(prompts, chat);
	const chatWrap = el('div', 'brightfix-chat-wrap');
	chatWrap.append(sidebar, chatMain);
	panels.chat.appendChild(chatWrap);

	function renderFoot() {
		let t = 'Model: ' + cfg.model + '.';
		if (state.usage) {
			t += ' Tokens today: ' + Number(state.usage.used).toLocaleString();
			if (state.usage.budget > 0) t += ' / ' + Number(state.usage.budget).toLocaleString();
			t += '.';
		}
		foot.textContent = t + ' ' + AI + ' proposes changes; nothing is applied until you approve it.';
	}
	renderFoot();

	const scroll = () => { log.scrollTop = log.scrollHeight; };

	function renderThreads() {
		threadList.textContent = '';
		if (!historyOn) {
			sideNote.textContent = 'Chat history is off (Settings → Keep chat history).';
			return;
		}
		sideNote.textContent = 'Saved for ' + cfg.historyDays + ' day' + (Number(cfg.historyDays) === 1 ? '' : 's') + ' after last use. Change in Settings.';
		const list = state.threadHits || state.threads;
		tSearch.setCount(list.length, state.threads.length, state.qT);
		if (!list.length) threadList.appendChild(el('li', 'brightfix-thread-empty', state.threadHits ? 'No chats match \u201c' + state.qT + '\u201d.' : 'No saved chats yet.'));
		list.forEach((t) => {
			const li = el('li', 'brightfix-thread' + (t.id === state.thread ? ' active' : ''));
			const open = el('button', 'brightfix-thread-open');
			open.type = 'button';
			open.title = t.title;
			open.append(el('span', 'brightfix-thread-title', t.title));
			if (t.snippet) open.appendChild(el('span', 'brightfix-thread-snip', t.snippet));
			open.appendChild(el('small', '', ago(t.updated)));
			open.addEventListener('click', () => openThread(t.id));
			const del = el('button', 'brightfix-thread-del', '×');
			del.type = 'button';
			del.title = 'Delete this chat';
			del.setAttribute('aria-label', 'Delete chat: ' + t.title);
			del.addEventListener('click', () => deleteThread(t.id));
			li.append(open, del);
			threadList.appendChild(li);
		});
	}

	async function loadThreads(rethrow) {
		if (historyOn) {
			try {
				const d = await api('threads');
				state.threads = Array.isArray(d.threads) ? d.threads : [];
			} catch (e) {
				renderThreads(); // Keep the current list.
				if (rethrow) throw e;
				return;
			}
		}
		renderThreads();
	}

	/*
	 * Where should a new task go? Suggested prompts, audit "Fix" and saved suggestions start
	 * in a new chat. If a chat with messages is open (or the suggestion came from a chat), ask:
	 * New chat / Continue there / Cancel. An empty open chat is simply used. Returns true to go on.
	 */
	async function chooseChat(origin) {
		if (state.busy || needConsent()) return false;
		const canOrigin = !!origin && state.threads.some((t) => t.id === origin);
		const busyHere = state.history.length > 0;
		if (!busyHere && !canOrigin) return true;
		const inOrigin = canOrigin && origin === state.thread;
		const r = await ask({
			title: 'Start a new chat?',
			message: canOrigin && !inOrigin
				? 'This came from an earlier chat. Start it in a new chat, or continue in the chat where it was found (it keeps that context)?'
				: 'A chat is already open. Start this in a new chat (keeps topics apart and easier to find later), or continue in the open chat?',
			confirm: 'New chat',
			alt: canOrigin && !inOrigin ? 'Continue where it was found' : 'Continue in this chat',
			cancel: 'Cancel'
		});
		if (r === true) { newChat(); return true; }
		if (r === 'alt') {
			if (canOrigin && !inOrigin) await openThread(origin);
			return true;
		}
		return false;
	}

	function newChat() {
		if (state.busy) return;
		state.thread = '';
		state.history = [];
		log.textContent = '';
		remember('');
		renderThreads();
		ta.focus();
	}

	async function openThread(id) {
		if (state.busy) return;
		let t;
		const before = [...log.childNodes];
		log.replaceChildren(skeleton('chat', 3));
		panelLoading(panels.chat, true, 'Opening the chat\u2026');
		try {
			t = await api('threads/' + id);
		} catch (e) {
			panelLoading(panels.chat, false);
			log.replaceChildren(...(before.length === 1 && before[0].classList && before[0].classList.contains('brightfix-skel') ? [] : before));
			if (e.status === 404) {
				state.threads = state.threads.filter((x) => x.id !== id);
				if (state.thread === id || !state.thread) { state.thread = ''; remember(''); }
				renderThreads();
				flash('That chat no longer exists (it may have expired).');
			} else {
				tell(e.message);
			}
			return;
		}
		panelLoading(panels.chat, false);
		state.thread = t.id;
		state.history = Array.isArray(t.messages) ? t.messages : [];
		remember(t.id);
		log.textContent = '';
		renderDisplay(Array.isArray(t.display) ? t.display : [], t.proposals || {});
		renderThreads();
		scroll();
	}

	/* Rebuild a saved chat on screen; proposal cards show their CURRENT status. */
	function renderDisplay(events, props) {
		let box = null;
		let ids = [];
		const flush = () => { if (box && ids.length) box.appendChild(pendingBar(ids)); ids = []; };
		events.forEach((e) => {
			if (e.k === 'user') {
				flush();
				log.appendChild(el('div', 'brightfix-msg user', e.text));
				box = null;
				return;
			}
			if (!box) { box = el('div', 'brightfix-msg assistant'); log.appendChild(box); }
			if (e.k === 'error') { box.appendChild(el('div', 'brightfix-tool err', '⚠ ' + e.text)); return; }
			if (e.k === 'notice') { box.appendChild(el('div', 'brightfix-tool', '✓ ' + e.text)); return; }
			const ps = (e.proposals || []).map((pid) => props[pid]).filter(Boolean);
			appendTurns(box, e.turns || [], ps);
			ps.forEach((p) => ids.push(p.id));
		});
		flush();
		// Only the latest set of next-step buttons stays clickable.
		const rows = log.querySelectorAll('.brightfix-next');
		rows.forEach((r, i) => {
			if (i < rows.length - 1) {
				r.classList.add('brightfix-done');
				r.querySelectorAll('.brightfix-next-btn').forEach((b) => { b.disabled = true; });
			}
		});
	}

	async function deleteThread(id) {
		if (state.busy && id === state.thread) return;
		if (!(await ask({ tone: 'danger', title: 'Delete this chat?', message: 'The conversation is deleted. Its proposals and suggestions are kept.', confirm: 'Delete chat' }))) return;
		try {
			await api('threads/' + id, 'DELETE');
		} catch (e) {
			tell(e.message);
			return;
		}
		state.threads = state.threads.filter((x) => x.id !== id);
		if (id === state.thread) newChat(); else renderThreads();
	}

	/* While changes are being applied, warn before the page is refreshed or closed. */
	let busyCount = 0;
	const onBeforeUnload = (e) => { e.preventDefault(); e.returnValue = ''; return ''; };
	function busyStart() { if (busyCount++ === 0) window.addEventListener('beforeunload', onBeforeUnload); }
	function busyEnd() { busyCount = Math.max(0, busyCount - 1); if (!busyCount) window.removeEventListener('beforeunload', onBeforeUnload); }

	/* ------------------------------------------- loading placeholders (2.7.4) */

	/* Grey shapes where content is about to appear, so a panel is never blank while it loads.
	   kind: 'chat' (message bubbles), 'list' (chat list rows), 'cards' (cards). */
	function skeleton(kind, n = 3) {
		const s = el('div', 'brightfix-skel brightfix-skel-' + kind);
		s.setAttribute('role', 'status');
		s.setAttribute('aria-busy', 'true');
		s.appendChild(el('span', 'screen-reader-text', 'Loading\u2026'));
		for (let i = 0; i < n; i++) {
			const it = el('div', 'brightfix-skel-item' + (kind === 'chat' && i % 2 === 0 ? ' is-user' : ''));
			const bars = kind === 'list' ? [70, 35] : kind === 'chat' ? (i % 2 === 0 ? [55] : [90, 80, 45]) : [45, 95, 70];
			bars.forEach((w) => { const b = el('div', 'brightfix-skel-bar'); b.style.width = w + '%'; it.appendChild(b); });
			s.appendChild(it);
		}
		return s;
	}
	const isLoading = (box) => !!box.querySelector(':scope > .brightfix-skel');

	/* While a tab loads its data, grey out the whole tab with a loader on top, so nothing can be
	   clicked before the data is there (e.g. "Run audit" while the last audit is still loading).
	   Counted, so overlapping loads on the same tab end together. */
	const panelLoads = new Map();
	function panelLoading(panel, on, text) {
		const n = (panelLoads.get(panel) || 0) + (on ? 1 : -1);
		panelLoads.set(panel, Math.max(0, n));
		let ov = panel.querySelector(':scope > .brightfix-panel-loader');
		if (n > 0) {
			if (!ov) {
				ov = el('div', 'brightfix-panel-loader');
				ov.setAttribute('role', 'status');
				ov.setAttribute('aria-live', 'polite');
				const box = el('div', 'brightfix-panel-loader-box');
				box.append(el('span', 'brightfix-spin'), el('span', 'brightfix-panel-loader-text', ''));
				ov.appendChild(box);
				panel.appendChild(ov);
			}
			ov.querySelector('.brightfix-panel-loader-text').textContent = text || 'Loading\u2026';
			panel.classList.add('is-panel-loading');
			panel.setAttribute('aria-busy', 'true');
		} else {
			if (ov) ov.remove();
			panel.classList.remove('is-panel-loading');
			panel.removeAttribute('aria-busy');
		}
	}
	async function whileLoading(panel, text, fn) {
		panelLoading(panel, true, text);
		try { return await fn(); } finally { panelLoading(panel, false); }
	}

	/* ------------------------------------------- comment clean-ups (2.7.0) */

	const nf = (n) => Number(n || 0).toLocaleString();
	const RULE_ACT = { hold: 'Hold for moderation', spam: 'Mark as spam' };
	const runningCleanups = new Set();
	const cleanupSize = {}; // Batch size per clean-up; lowered after a server timeout.
	const isTimeout = (e) => !e.status || e.status === 408 || e.status >= 500;

	/* The card body of a clean-up: the rule in plain words, counts, examples (and what was left
	   alone), "Keep this as a rule", and progress while it runs. */
	function cleanupBlock(p) {
		const cu = p.cleanup;
		const box = el('div', 'brightfix-cleanup');
		const rule = el('div', 'brightfix-cleanup-rule');
		rule.appendChild(el('div', 'brightfix-cleanup-h', 'The rule'));
		rule.appendChild(el('div', '', 'A comment matches if ' + (cu.match === 'all' ? 'all of these are' : 'any of these is') + ' true:'));
		(cu.rule || []).forEach((r) => rule.appendChild(el('div', 'brightfix-cleanup-cond', '· ' + r)));
		rule.appendChild(el('div', 'brightfix-cleanup-note', 'Checked on your server, no AI. Short comments whose language is unclear never match.' + (cu.scope === 'approved' ? ' This re-checks APPROVED comments, as you asked.' : ' Only pending comments; approved ones are left alone.')));
		box.appendChild(rule);
		const nums = el('div', 'brightfix-cleanup-nums');
		const num = (label, n) => { const d = el('div', 'brightfix-cleanup-num'); d.append(el('div', 'l', label), el('div', 'n', nf(n))); return d; };
		nums.append(num(cu.scope === 'approved' ? 'Approved, matching' : 'Pending, matching', cu.matched), num('Left alone', cu.left));
		box.appendChild(nums);
		if ((cu.examples || []).length) {
			box.appendChild(el('div', 'brightfix-cleanup-h', cu.examples.length + ' examples to check'));
			box.appendChild(commentList({ items: cu.examples }));
		}
		if ((cu.left_examples || []).length) {
			const d = el('details', 'brightfix-citems-more');
			d.appendChild(el('summary', '', 'See ' + cu.left_examples.length + ' that were left alone'));
			d.appendChild(commentList({ items: cu.left_examples }));
			box.appendChild(d);
		}
		if (p.status === 'pending' && cu.can_keep_rule) {
			const keep = el('fieldset', 'brightfix-cleanup-keep brightfix-keep-choice');
			keep.appendChild(el('legend', 'brightfix-cleanup-h', 'After this clean-up'));
			const opt = (val, label, note) => {
				const l = el('label', 'brightfix-keep-opt');
				const r = el('input');
				r.type = 'radio';
				r.name = 'brightfix-keep-' + p.id;
				r.value = val;
				l.append(r, el('span', '', ' ' + label));
				if (note) l.appendChild(el('span', 'brightfix-cleanup-note', note));
				keep.appendChild(l);
			};
			opt('keep', 'Save it as a rule for new comments', 'New comments that match are held for moderation. Change, pause or delete it any time in the Rules tab.');
			opt('once', 'Just this once', 'New comments aren\u2019t checked.');
			keep.appendChild(el('div', 'brightfix-cleanup-note', 'Not chosen? You\u2019ll be asked when you approve.'));
			box.appendChild(keep);
		}
		if (p.status === 'applied' && cu.can_keep_rule) {
			const keep = el('div', 'brightfix-cleanup-keep');
			keep.appendChild(el('div', '', 'This ran just once. New comments that match aren\u2019t checked.'));
			const kb = el('button', 'button', 'Keep as a rule for new comments');
			kb.type = 'button';
			kb.addEventListener('click', async () => {
				const ans = await askKeepRule(true);
				if (!ans) return;
				kb.disabled = true;
				try {
					replaceCards(await api('proposals/' + p.id + '/keep-rule', 'POST', { rule_action: ans }));
					state.rulesOn = (state.rulesOn || 0) + 1;
					updateBadge();
					flash('Rule kept. Manage it in the Rules tab.');
				} catch (e) { kb.disabled = false; tell(e.message); }
			});
			keep.appendChild(kb);
			box.appendChild(keep);
		}
		if (cu.rule_id) {
			const st = cu.rule_status === 'on' ? 'on' : cu.rule_status === 'paused' ? 'paused' : 'deleted';
			const line = el('div', 'brightfix-cleanup-ruleline', 'Rule “' + (cu.rule_name || cu.name) + '”: ' + st + '. ');
			if (st !== 'deleted') {
				const go = el('button', 'button-link', 'Manage it in the Rules tab');
				go.type = 'button';
				go.addEventListener('click', () => setTab('rules'));
				line.appendChild(go);
			}
			box.appendChild(line);
		}
		if (p.status === 'applying' || p.status === 'undoing') {
			const pr = progressPanel();
			if (p.status === 'applying') pr.update(cu.done, cu.matched, 'Working on your site…', '');
			else pr.update(0, cu.left_to_undo || 0, 'Putting comments back…', nf(cu.left_to_undo || 0) + ' left to put back');
			box.appendChild(pr);
			if (!runningCleanups.has(p.id)) {
				const cont = el('button', 'button button-primary', 'Continue');
				cont.type = 'button';
				cont.title = 'It stopped (the page was closed or reloaded). Continue where it left off.';
				cont.addEventListener('click', () => runCleanup(p, 'continue', cont));
				box.appendChild(cont);
			}
		}
		return box;
	}

	/* Ask whether to keep the clean-up's rule for new comments. Returns 'hold', 'spam', 'once' (no rule)
	   or false (cancel). `after` = the clean-up already ran. */
	async function askKeepRule(after) {
		const a = await ask({
			title: after ? 'Keep this as a rule for new comments?' : 'Also keep this as a rule for new comments?',
			message: 'New comments that match would be held for moderation, so you decide on them. It runs on your server, never calls ' + AI + ' and never deletes. You can change it to \u201cmark as spam\u201d, pause or delete it any time in the Rules tab.',
			confirm: 'Keep the rule',
			alt: after ? null : 'Just this once',
			cancel: 'Cancel'
		});
		if (a === 'alt') return 'once';
		return a ? 'hold' : false;
	}

	/* Approve / Undo / Continue a clean-up: one batch per request, repeated until done. */
	async function runCleanup(p, action, btn) {
		const id = p.id;
		const body = {};
		if (action === 'approve') {
			const cu = p.cleanup || {};
			let keep = 'once';
			if (cu.can_keep_rule) {
				const picked = document.querySelector('input[name="brightfix-keep-' + id + '"]:checked');
				keep = picked ? (picked.value === 'keep' ? 'hold' : 'once') : await askKeepRule(false);
				if (!keep) { btn.disabled = false; return false; }
			}
			body.keep_rule = keep !== 'once';
			body.rule_action = keep === 'spam' ? 'spam' : 'hold';
		}
		if (action === 'undo') {
			const cu = p.cleanup || {};
			const checks = cu.rule_id && cu.rule_status === 'on' ? [{ key: 'pause', label: 'Also pause the rule “' + (cu.rule_name || cu.name) + '”', note: 'Comments the rule caught later aren’t part of this Undo. Release them in the Rules tab.' }] : [];
			const ans = await ask({ title: 'Undo this clean-up?', message: 'The ' + nf(cu.applied) + ' comments it changed go back to how they were. Any you changed by hand since are left as they are.', checks, allowNone: true, confirm: 'Undo' });
			if (!ans) return false;
			body.pause_rule = Array.isArray(ans) && ans.includes('pause');
		}
		btn.disabled = true;
		runningCleanups.add(id);
		busyStart();
		let r = null;
		try {
			try {
				r = await api('proposals/' + id + '/' + action, 'POST', body);
			} catch (e) {
				// The server may have started and been cut off: carry on with "continue" (it resumes safely).
				if (!isTimeout(e) || action === 'continue') throw e;
				r = { status: action === 'undo' ? 'undoing' : 'applying' };
				cleanupSize[id] = 100;
			}
			if (r.id) replaceCards(r);
			let guard = 0, fails = 0;
			while ((r.status === 'applying' || r.status === 'undoing') && guard++ < 5000) {
				try {
					r = await api('proposals/' + id + '/continue', 'POST', cleanupSize[id] ? { size: cleanupSize[id] } : {});
					fails = 0;
					replaceCards(r);
				} catch (e) {
					if (!isTimeout(e) || fails >= 6) throw e;
					fails++;
					cleanupSize[id] = Math.max(10, Math.round((cleanupSize[id] || 300) / 2));
					const pr = document.querySelector('.brightfix-card[data-pid="' + id + '"] .brightfix-progress-now');
					if (pr) pr.textContent = 'The server is slow; continuing with smaller batches (' + cleanupSize[id] + ' at a time)\u2026';
					await new Promise((res) => setTimeout(res, 1500));
				}
			}
			if (action === 'approve' && body.keep_rule) state.rulesOn = (state.rulesOn || 0) + 1;
			if (action === 'undo' && body.pause_rule) state.rulesOn = Math.max(0, (state.rulesOn || 0) - 1);
			updateBadge();
			return true;
		} catch (e) {
			btn.disabled = false;
			tell(isTimeout(e) ? 'The server stopped responding while working (' + (e.status ? 'HTTP ' + e.status : 'no answer') + '). Nothing is lost: what was done is kept, and nothing is done twice. Click Continue on the card to resume; it uses smaller batches.' : e.message);
			loadProposals();
			return false;
		} finally {
			runningCleanups.delete(id);
			busyEnd();
			if (state.proposals[id]) replaceCards(state.proposals[id]);
		}
	}

	/* Comment proposals: one row per comment with what it says in your language and links to
	   read it in full (WordPress's comment screen) or open its page. Long lists fold after 5. */
	function commentList(p) {
		const box = el('div', 'old brightfix-citems');
		const row = (it) => {
			const r = el('div', 'brightfix-citem');
			r.appendChild(el('div', 'brightfix-citem-text', it.line));
			if (it.why) {
				const w = el('div', 'brightfix-citem-why');
				w.append(el('strong', '', 'Matched: '), document.createTextNode(it.why));
				r.appendChild(w);
			}
			if (it.meaning) {
				const m = el('div', 'brightfix-meaning');
				m.append(el('strong', '', 'Means: '), document.createTextNode(it.meaning));
				r.appendChild(m);
			}
			const links = el('div', 'brightfix-citem-links');
			const link = (txt, url, title) => { const a = el('a', '', txt); a.href = url; a.target = '_blank'; a.rel = 'noopener'; a.title = title; links.appendChild(a); };
			if (it.edit_url) link('Read in full', it.edit_url, 'Open this comment in WordPress (new tab): full text, author and its post');
			if (it.page_url) link('Open page', it.page_url, it.status === 'approved' ? 'The page this comment is on (new tab)' : 'The page this comment belongs to (new tab). It isn\u2019t visible there until approved.');
			if (!it.edit_url) links.appendChild(el('span', '', 'Deleted since'));
			r.appendChild(links);
			return r;
		};
		p.items.slice(0, 5).forEach((it) => box.appendChild(row(it)));
		if (p.items.length > 5) {
			const more = el('details', 'brightfix-citems-more');
			more.appendChild(el('summary', '', 'Show ' + (p.items.length - 5) + ' more'));
			p.items.slice(5).forEach((it) => more.appendChild(row(it)));
			box.appendChild(more);
		}
		return box;
	}

	/* Small tag with the language of a proposed text ("IT · Italian"). */
	function langTag(p) {
		const t = el('span', 'brightfix-lang-tag', p.lang + (p.lang_name ? ' \u00b7 ' + p.lang_name : ''));
		t.title = 'This change is written in ' + (p.lang_name || p.lang) + ', the language of that page';
		return t;
	}

	/* Progress panel: a moving bar, what is happening right now, and "keep this page open". */
	function progressPanel() {
		const box = el('div', 'brightfix-progress-box');
		box.setAttribute('role', 'status');
		box.setAttribute('aria-live', 'polite');
		const head = el('div', 'brightfix-progress-head');
		const title = el('strong', 'brightfix-progress-title', '');
		const count = el('span', 'brightfix-progress-count', '');
		head.append(el('span', 'brightfix-spin'), title, count);
		const track = el('div', 'brightfix-progress');
		track.setAttribute('role', 'progressbar');
		track.setAttribute('aria-valuemin', '0');
		const fill = el('div', 'brightfix-progress-fill');
		track.appendChild(fill);
		const now = el('div', 'brightfix-progress-now', '');
		const keep = el('div', 'brightfix-progress-keep', 'Please keep this page open. Don\u2019t refresh or close it until this is done.');
		box.append(head, track, now, keep);
		box.update = (done, total, titleText, nowText) => {
			const pct = total ? Math.max(4, Math.round((done / total) * 100)) : 4;
			fill.style.width = pct + '%';
			track.setAttribute('aria-valuemax', String(total));
			track.setAttribute('aria-valuenow', String(done));
			title.textContent = titleText;
			count.textContent = done + ' of ' + total + ' done';
			now.textContent = nowText || '';
		};
		return box;
	}

	/*
	 * Before applying many changes: name the ones that can't be undone, explain each in plain
	 * words, highlight their cards, and let the owner untick any to skip (they stay waiting).
	 * Returns the ids to apply, or null if cancelled.
	 */
	async function irreversibleGate(ids) {
		const irr = ids.filter((id) => state.proposals[id] && !state.proposals[id].reversible);
		if (!irr.length) return ids;
		const cards = irr.flatMap((id) => [...document.querySelectorAll('.brightfix-card[data-pid="' + id + '"]')]);
		cards.forEach((c) => c.classList.add('is-flagged'));
		const many = irr.length > 1;
		const keep = await ask({
			tone: 'warn',
			title: (irr.length === ids.length ? (many ? 'These ' + irr.length + ' changes' : 'This change') : (many ? irr.length + ' of these changes' : '1 of these changes')) + ' can\u2019t be undone',
			message: (irr.length < ids.length ? 'Everything else can be undone later from the Approvals tab. ' : '') + (many ? 'These are marked on their cards with \u201c\u26a0 Can\u2019t be undone\u201d. ' : 'It is marked on its card with \u201c\u26a0 Can\u2019t be undone\u201d. ') + 'Untick any you want to skip for now: they stay waiting.',
			checks: irr.map((id) => {
				const p = state.proposals[id];
				return { key: id, label: p.label + (p.risk === 'low' ? ' (low risk)' : ' (check first)'), note: p.explain || 'There is no Undo for this change. A database backup is wise.' };
			}),
			allowNone: true,
			confirm: 'Continue'
		});
		cards.forEach((c) => c.classList.remove('is-flagged'));
		if (!keep) return null;
		return ids.filter((id) => state.proposals[id] && (state.proposals[id].reversible || keep.includes(id)));
	}

	/* Approve several proposals in one go; each one is re-checked first. onStep(i, n, p, phase) reports progress. */
	async function approveMany(ids, onStep) {
		ids = ids.filter((id) => state.proposals[id] && state.proposals[id].status === 'pending');
		if (!ids.length) return { ok: 0, skipped: 0, failed: 0 };
		let ok = 0, skipped = 0, failed = 0;
		const n = ids.length;
		busyStart();
		try {
			for (let i = 0; i < n; i++) {
				const id = ids[i];
				const p = state.proposals[id];
				const cards = document.querySelectorAll('.brightfix-card[data-pid="' + id + '"]');
				cards.forEach((c) => c.classList.add('is-working'));
				try {
					if (onStep) onStep(i, n, p, 'check');
					const c = await api('proposals/' + id + '/check', 'POST', {});
					if (!c.ok) { skipped++; continue; } // Changed or gone since: left for a manual decision.
					if (onStep) onStep(i, n, p, 'apply');
					// A comment clean-up asks about its rule and runs in batches: same path as its own card.
					if (p && p.type === 'comment_cleanup') {
						await runCleanup(p, 'approve', el('button'));
						const now = state.proposals[id];
						if (now && now.status === 'applied') ok++; else if (now && now.status === 'pending') skipped++; else failed++;
						continue;
					}
					const done = await api('proposals/' + id + '/approve', 'POST', { force: false });
					replaceCards(done);
					if (done && done.status === 'applied') ok++; else failed++;
				} catch (e) {
					failed++;
				} finally {
					cards.forEach((c) => c.classList.remove('is-working'));
				}
			}
		} finally {
			busyEnd();
		}
		if (onStep) onStep(n, n, null, 'done');
		return { ok, skipped, failed };
	}

	/* "N changes waiting for your approval" bar shown under a reply. */
	function pendingBar(ids) {
		const bar = el('div', 'brightfix-pending-bar');
		const label = el('span', 'brightfix-pending-text');
		const all = el('button', 'button button-primary', 'Approve all');
		const review = el('button', 'button', 'Review one by one');
		const rejAll = el('button', 'button', 'Reject all');
		const laterAll = el('button', 'button', '⏱ Later all');
		laterAll.title = 'Save them all for later: nothing changes; they wait in the Approvals tab until you decide';
		const openInbox = el('button', 'button', 'Open the Approvals tab');
		openInbox.hidden = true;
		openInbox.addEventListener('click', () => setTab('proposals'));
		const prog = progressPanel();
		prog.hidden = true;
		let lastRun = null; // { ok, skipped, failed } of the last "Approve all".
		const waiting = () => ids.filter((id) => state.proposals[id] && state.proposals[id].status === 'pending' && !state.proposals[id].snoozed);
		const plural = (n, one, many) => n + ' ' + (n === 1 ? one : many);
		const refreshBar = () => {
			if (bar.busy) return; // The progress panel owns the bar while working.
			const pend = waiting().length;
			bar.classList.remove('is-done', 'is-info', 'is-warn');
			if (!pend) {
				// Everything here has been handled: say what happened, in plain words.
				const c = { applied: 0, later: 0, rejected: 0, failed: 0, undone: 0, blocked: 0 };
				ids.forEach((id) => {
					const p = state.proposals[id];
					if (!p) return;
					if (p.status === 'pending' && p.snoozed) c.later++;
					else if (c[p.status] !== undefined) c[p.status]++;
				});
				const parts = [];
				if (c.applied) parts.push(plural(c.applied, 'change applied to your site', 'changes applied to your site'));
				if (c.later) parts.push(plural(c.later, 'saved for later', 'saved for later'));
				if (c.rejected) parts.push(plural(c.rejected, 'rejected (nothing changed)', 'rejected (nothing changed)'));
				if (c.undone) parts.push(plural(c.undone, 'undone', 'undone'));
				if (c.blocked) parts.push(plural(c.blocked, 'blocked', 'blocked'));
				if (c.failed) parts.push(plural(c.failed, 'could not be applied', 'could not be applied'));
				let msg;
				if (c.failed) {
					bar.classList.add('is-warn');
					msg = '⚠ Finished, with problems: ' + parts.join(', ') + '. The cards above say what went wrong.';
				} else if (c.applied) {
					bar.classList.add('is-done');
					msg = '✓ All done! ' + parts.join(', ') + '.';
				} else {
					bar.classList.add('is-info');
					msg = '✓ Nothing left to decide here: ' + (parts.join(', ') || 'all handled') + '.';
				}
				const tips = [];
				if (c.applied) tips.push('Changed your mind? You can undo any applied change in the Approvals tab.');
				if (c.later) tips.push('Saved-for-later changes wait in the Approvals tab until you decide.');
				if (c.rejected) tips.push('Rejected ones can be restored from the Approvals tab.');
				label.textContent = msg + (tips.length ? ' ' + tips.join(' ') : '');
				all.hidden = true;
				review.hidden = true;
				rejAll.hidden = true;
				laterAll.hidden = true;
				openInbox.hidden = !(c.applied || c.later || c.rejected || c.failed);
				if (c.applied && !c.failed && donate.thanks && donate.url && !bar.thanksShown) {
					bar.thanksShown = true;
					bar.appendChild(donateThanksLine());
				}
				showNextAgain();
				return;
			}
			label.textContent = plural(pend, 'change is', 'changes are') + ' waiting for your approval. Nothing changes on the site until you approve, and each one is re-checked first.';
			if (lastRun && (lastRun.ok || lastRun.skipped)) {
				bar.classList.add('is-warn');
				label.textContent = (lastRun.ok ? '✓ ' + plural(lastRun.ok, 'change', 'changes') + ' applied. ' : '') + (pend === 1 ? '1 was' : pend + ' were') + ' edited on the site after ' + (pend === 1 ? 'it was' : 'they were') + ' proposed, so ' + (pend === 1 ? 'it needs' : 'they need') + ' your decision: see the cards above.';
			}
			all.textContent = pend === 1 ? 'Approve' : 'Approve all ' + pend;
			all.hidden = false;
			review.hidden = false;
			rejAll.hidden = pend < 2;
			laterAll.textContent = '⏱ Later all ' + pend;
			laterAll.hidden = pend < 2;
			openInbox.hidden = true;
		};
		// Once everything here is decided, repeat this reply's "Next steps" under the result,
		// so you can carry on without scrolling back up (only while they are still unused).
		const showNextAgain = () => {
			if (bar.nextShown || !bar.parentNode) return;
			const orig = [...bar.parentNode.querySelectorAll('.brightfix-next:not(.brightfix-done)')].find((r) => Array.isArray(r.items) && r.items.length);
			if (!orig) return;
			bar.nextShown = true;
			const again = nextRow(orig.items, orig.dataset.group, 'What next?');
			again.classList.add('brightfix-next-again');
			bar.after(again);
		};
		const setBusy = (on) => {
			bar.busy = on;
			bar.classList.toggle('is-busy', on);
			prog.hidden = !on;
			label.hidden = on;
			// While working, the progress panel replaces the message AND the whole actions row
			// (incl. Later all and the "?"), so it gets the full width.
			actions.hidden = on;
			[all, laterAll, rejAll, review, openInbox].forEach((b) => { b.disabled = on; });
		};
		laterAll.addEventListener('click', async () => {
			const list = waiting();
			if (!list.length) return;
			setBusy(true);
			prog.update(0, list.length, 'Saving for later…', 'Nothing changes on your site.');
			busyStart();
			try { await runBulk('snooze', list); } finally { busyEnd(); setBusy(false); refreshBar(); }
		});
		rejAll.addEventListener('click', async () => {
			const list = waiting();
			setBusy(true);
			prog.update(0, list.length, 'Rejecting…', 'Nothing changes on your site.');
			busyStart();
			try { await runBulk('reject', list); } finally { busyEnd(); setBusy(false); refreshBar(); }
		});
		all.addEventListener('click', async () => {
			if (needConsent('apply')) return;
			const list = await irreversibleGate(waiting());
			if (!list || !list.length) return;
			setBusy(true);
			prog.update(0, list.length, 'Working on your site…', 'Getting started…');
			const r = await approveMany(list, (i, n, p, phase) => {
				if (phase === 'done') { prog.update(n, n, 'Finishing up…', ''); return; }
				prog.update(i, n, 'Working on your site…', (phase === 'check' ? 'Checking that it is still right: “' : 'Applying: “') + (p ? p.label : '') + '”');
			});
			setBusy(false);
			lastRun = r;
			refreshBar();
		});
		review.addEventListener('click', () => {
			const first = bar.parentNode && bar.parentNode.querySelector('.brightfix-card.pending');
			if (first) first.scrollIntoView({ behavior: 'smooth', block: 'center' }); else setTab('proposals');
		});
		// Banner layout (message on top, one row of actions below, most important first,
		// the least important as a text link, help at the end), so buttons never wrap one by one.
		const actions = el('div', 'brightfix-pending-actions');
		review.className = 'button-link brightfix-pending-review';
		actions.append(all, laterAll, rejAll, review, openInbox, hint('Approve all — re-checks each change, then applies it (changed ones are skipped). Later all — nothing changes; they wait in the Approvals tab until you decide. Reject all — nothing changes; they move to Rejected. Review one by one — scroll to the cards above.'));
		bar.append(label, prog, actions);
		bar.refresh = refreshBar;
		refreshBar();
		return bar;
	}

	async function saveLater(a, btn) {
		btn.disabled = true;
		try {
			const d = await api('suggestions', 'POST', { label: a.label, prompt: a.prompt, thread_id: state.thread });
			if (Array.isArray(d.suggestions)) state.suggestions = d.suggestions;
			document.querySelectorAll('.brightfix-later-btn').forEach((x) => {
				if (x === btn || x.dataset.prompt === a.prompt) { x.textContent = '✓ Saved'; x.title = 'Saved in the Suggestions tab'; x.disabled = true; }
			});
			updateBadge();
			flash('Saved “' + a.label + '” in the Suggestions tab. When you run it, ' + AI + ' re-checks the site first.');
		} catch (e) {
			btn.disabled = false;
			tell(e.message);
		}
	}

	/*
	 * "Next steps:" buttons suggested by the AI: do it now, or ⏱ save it for later.
	 * The same steps can be shown twice (again after "Approve all" finishes); both rows
	 * share a group, so picking a step in one disables the other too.
	 */
	let nextSeq = 0;
	function nextRow(items, group, label) {
		const row = el('div', 'brightfix-next');
		row.dataset.group = group || 'n' + (++nextSeq);
		row.items = items;
		row.appendChild(el('span', 'brightfix-next-label', label || 'Next steps:'));
		items.forEach((a) => {
			const grp = el('span', 'brightfix-next-item');
			const b = el('button', 'button brightfix-next-btn', a.label);
			b.type = 'button';
			b.title = 'Do it now: ' + a.prompt;
			b.addEventListener('click', () => {
				if (state.busy || needConsent()) return;
				document.querySelectorAll('.brightfix-next[data-group="' + row.dataset.group + '"]').forEach((r) => {
					r.classList.add('brightfix-done');
					r.querySelectorAll('.brightfix-next-btn').forEach((x) => { x.disabled = true; });
				});
				b.classList.add('brightfix-picked');
				submit(a.prompt);
			});
			const l = el('button', 'button brightfix-later-btn', '⏱ Later');
			l.type = 'button';
			l.title = 'Save for later (Suggestions tab)';
			l.dataset.prompt = a.prompt;
			l.setAttribute('aria-label', 'Save "' + a.label + '" for later');
			if (state.suggestions.some((x) => x.kind === 'step' && x.status === 'open' && x.prompt === a.prompt)) { l.textContent = '✓ Saved'; l.disabled = true; }
			l.addEventListener('click', () => saveLater(a, l));
			grp.append(b, l);
			row.appendChild(grp);
		});
		row.appendChild(hint('Click a step to ask ' + AI + ' to do it now (changes still wait for your approval). ⏱ Later saves it to the Suggestions tab instead.'));
		return row;
	}

	function appendTurns(box, turns, proposals) {
		turns.forEach((t) => {
			if (t.type === 'text') {
				const d = el('div');
				d.innerHTML = md(t.text);
				box.appendChild(d);
			} else if (t.type === 'tool') {
				box.appendChild(el('div', 'brightfix-tool' + (t.error ? ' err' : ''), (t.error ? '⚠ ' : '› ') + t.name.replace(/_/g, ' ') + (t.error ? ': ' + t.error : '')));
			} else if (t.type === 'notice') {
				box.appendChild(el('div', 'brightfix-tool err', '⚠ ' + t.text));
			} else if (t.type === 'suggestion') {
				// Something noticed but not changed now: kept in the Suggestions tab so it isn't forgotten.
				const line = el('div', 'brightfix-sugg-line');
				line.appendChild(document.createTextNode((t.updated ? 'Updated in Suggestions: ' : 'Saved to Suggestions: ') + t.title + ' '));
				const go = el('button', 'button-link', t.kind === 'manual' ? 'see how to fix it' : 'open');
				go.type = 'button';
				go.addEventListener('click', () => setTab('suggestions'));
				line.appendChild(go);
				box.appendChild(line);
				state.suggDirty = true;
			} else if (t.type === 'actions' && Array.isArray(t.items) && t.items.length) {
				box.appendChild(nextRow(t.items));
			}
		});
		(proposals || []).forEach((p) => box.appendChild(track(p, 'chat')));
	}

	function setBusy(b) {
		state.busy = b;
		if (!(Array.isArray(cfg.effortLevels) && cfg.effortLevels.length === 0)) effortPick.disabled = b;
		send.disabled = b;
		reset.disabled = b;
		stopBtn.hidden = !b;
		stopBtn.disabled = false;
		prompts.querySelectorAll('.brightfix-chip:not(.brightfix-chip-more)').forEach((x) => { x.disabled = b; });
		document.querySelectorAll('.brightfix-next:not(.brightfix-done) .brightfix-next-btn').forEach((x) => { x.disabled = b; });
	}

	/* The model is busy (or over its limit): suggest another one — Apply switches and retries, Decline keeps it. */
	function suggestBox(sg, resume) {
		const w = el('div', 'brightfix-suggest');
		const why = sg.reason === 'quota' ? ' has reached its usage limit for now.' : ' is busy right now.';
		w.appendChild(el('div', 'brightfix-suggest-t', 'Suggestion: ' + sg.current + why + ' Switch to another model and retry?'));
		const row = el('div', 'brightfix-actions');
		let pick = null;
		if (sg.models.length > 1) {
			pick = el('select', 'brightfix-suggest-pick');
			pick.setAttribute('aria-label', 'Model to switch to');
			sg.models.forEach((m) => pick.appendChild(new Option(m.name + ' (' + m.id + ')', m.id)));
			row.appendChild(pick);
		} else {
			row.appendChild(el('b', '', sg.models[0].name + ' (' + sg.models[0].id + ')'));
		}
		const ap = el('button', 'button button-primary', 'Apply');
		ap.title = 'Use this model from now on (saved in Settings) and retry';
		const no = el('button', 'button', 'Decline');
		ap.addEventListener('click', async () => {
			if (state.busy) return;
			const id = pick ? pick.value : sg.models[0].id;
			ap.disabled = true;
			no.disabled = true;
			let d;
			try {
				d = await api('model', 'POST', { model: id, thread_id: state.thread });
			} catch (e) {
				ap.disabled = false;
				no.disabled = false;
				w.appendChild(el('div', 'brightfix-tool err', '⚠ ' + e.message));
				return;
			}
			cfg.model = d.model;
			if ('effortLevels' in d) cfg.effortLevels = d.effortLevels;
			renderFoot();
			w.replaceWith(el('div', 'brightfix-tool', '✓ Switched to ' + d.model + ' (saved in Settings). Retrying…'));
			submit(null, resume);
		});
		no.addEventListener('click', () => {
			w.replaceWith(el('div', 'brightfix-tool', 'Kept ' + sg.current + '. Send the message again later, or change the model in Settings.'));
		});
		row.append(ap, no, hint('Apply — uses this model from now on (saved in Settings) and retries your message. Decline — keeps your model; try again later.'));
		w.appendChild(row);
		return w;
	}

	// resume = { msgs, step, box } to retry a failed request in place (after switching model).
	async function submit(text, resume) {
		if (state.busy) return;
		if (needConsent()) return false;
		if (!resume) {
			text = (text || ta.value).trim();
			if (!text) return;
			ta.value = '';
		}
		setTab('chat');
		state.stop = false;
		const chatEffort = (Array.isArray(cfg.effortLevels) && cfg.effortLevels.length === 0) ? '' : effortPick.value;
		setBusy(true);
		let box;
		if (resume) {
			box = resume.box;
		} else {
			log.appendChild(el('div', 'brightfix-msg user', text));
			box = el('div', 'brightfix-msg assistant');
			log.appendChild(box);
		}
		const wait = el('div', 'brightfix-tool brightfix-wait');
		wait.append(el('span', 'brightfix-spin'), el('span', '', AI + ' is working…'));
		log.appendChild(wait);
		scroll();

		let msgs = resume ? resume.msgs : state.history.concat([{ role: 'user', content: text }]);
		let step = resume ? resume.step : 0;
		let retry = !!resume;
		const created = [];
		const adopt = (tid) => {
			if (typeof tid === 'string' && tid !== state.thread) { state.thread = tid; remember(tid); }
		};
		// Live status: which step is running and how long it has taken so far.
		const t0 = Date.now();
		let base = AI + ' is working…';
		const tick = () => { wait.lastChild.textContent = base + ' ' + Math.floor((Date.now() - t0) / 1000) + 's'; };
		const timer = setInterval(tick, 500);
		try {
			for (;;) {
				base = step ? AI + ' is working… step ' + (step + 1) + ' (using tools)' : AI + ' is thinking…';
				tick();
				const d = await api('chat', 'POST', { messages: msgs, step, effort: chatEffort, thread_id: state.thread, retry });
				retry = false;
				adopt(d.thread_id);
				msgs = d.messages;
				state.history = msgs;
				if (d.usage_today) { state.usage = d.usage_today; renderFoot(); }
				appendTurns(box, d.turns || [], d.proposals || []);
				(d.proposals || []).forEach((p) => created.push(p.id));
				// Same change proposed again in this reply: the older card is replaced, not counted twice.
				(Array.isArray(d.superseded) ? d.superseded : []).forEach((id) => {
					markGone(id, '↻ Replaced by a newer version of this change below.');
					const at = created.indexOf(id);
					if (at >= 0) created.splice(at, 1);
				});
				scroll();
				if (d.done) break;
				if (state.stop) {
					box.appendChild(el('div', 'brightfix-tool', 'Stopped. Send a message (e.g. "continue") to resume.'));
					break;
				}
				step++;
			}
		} catch (e) {
			if (e.data) adopt(e.data.thread_id);
			const err = el('div', 'brightfix-tool err', '⚠ ' + e.message + restHint(e) + ' ');
			const isConsent = e.code === 'brightfix_consent';
			const a = el('a', '', isConsent ? 'Open Settings → Agreement' : 'Open Settings → Test connection');
			a.href = cfg.settingsUrl + (isConsent ? '#brightfix-agreement' : '');
			err.appendChild(a);
			box.appendChild(err);
			const sg = e.data && e.data.suggest;
			if (sg && Array.isArray(sg.models) && sg.models.length) box.appendChild(suggestBox(sg, { msgs, step, box }));
		} finally {
			clearInterval(timer);
			wait.remove();
			setBusy(false);
			if (created.length) box.appendChild(pendingBar(created));
			scroll();
			ta.focus();
			loadThreads();
			if (state.suggDirty) { state.suggDirty = false; loadProposals(); }
		}
	}

	send.addEventListener('click', () => submit());
	stopBtn.addEventListener('click', () => { state.stop = true; stopBtn.disabled = true; });
	ta.addEventListener('keydown', (e) => {
		if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); submit(); }
	});
	reset.addEventListener('click', () => newChat());

	/* ----------------------------------------------------------- audit panel */

	const auditBar = el('div', 'brightfix-panel');
	const runBtn = el('button', 'button button-primary', 'Run audit');
	auditBar.append(runBtn, el('p', 'description', 'The audit runs on your server: no AI, no tokens. It checks SEO basics, speed signals, database bloat and common security issues, ranked by priority. Then click "Fix" on a finding (or "Fix all"): ' + AI + ' checks it and prepares the changes, which wait for you in the Approvals tab — nothing is changed until you approve. Things that need a person are saved to Suggestions with steps.'));
	const auditOut = el('div');
	panels.audit.append(auditBar, auditOut);

	// The last audit is kept on the server, so leaving the page doesn't lose it.
	state.auditSent = {};
	let auditSeq = 0;
	async function loadLastAudit() {
		if (state.auditLoaded) return;
		state.auditLoaded = true;
		const my = ++auditSeq;
		if (!auditOut.childNodes.length) auditOut.appendChild(skeleton('cards', 2));
		const clearSkel = () => { if (isLoading(auditOut)) auditOut.textContent = ''; };
		try {
			const d = await api('audit');
			if (my !== auditSeq || !d || d.none || !d.audit) { if (my === auditSeq) clearSkel(); return; } // a newer run is showing
			renderAudit(d);
		} catch (e) { clearSkel(); /* nothing saved yet */ }
	}
	async function markSent(keys, threadId) {
		keys = keys.filter(Boolean);
		if (!keys.length) return;
		const now = Date.now() / 1000;
		keys.forEach((k) => { state.auditSent[k] = { at: now, thread_id: threadId || (state.auditSent[k] && state.auditSent[k].thread_id) || '' }; });
		try {
			const d = await api('audit/sent', 'POST', { keys, thread_id: threadId || '' });
			if (d && d.sent) state.auditSent = d.sent;
		} catch (e) { /* kept locally for this visit */ }
	}

	runBtn.addEventListener('click', async () => {
		runBtn.disabled = true;
		auditSeq++;
		state.auditLoaded = true;
		auditOut.textContent = '';
		const w = el('p');
		w.append(el('span', 'brightfix-spin'), document.createTextNode('Auditing… this can take up to a minute.'));
		auditOut.appendChild(w);
		try {
			const fresh = await api('audit', 'POST', { force: true });
			fresh.fresh = true;
			renderAudit(fresh);
		} catch (e) {
			auditOut.textContent = '';
			auditOut.appendChild(el('div', 'brightfix-notice', e.message));
		} finally {
			runBtn.disabled = false;
		}
	});

	function renderAudit(d) {
		{
			auditOut.textContent = '';
			if (d.sent && typeof d.sent === 'object') state.auditSent = d.sent;
			if (d.ran_at) {
				const days = Math.floor((Date.now() / 1000 - d.ran_at) / 86400);
				const when = el('div', 'brightfix-audit-when' + (days >= 1 ? ' stale' : ''));
				when.appendChild(el('span', '', 'Last run ' + ago(d.ran_at) + ' · ' + dateText(d.ran_at) + '.' + (days >= 1 ? ' These results may be out of date.' : '')));
				// What changed since the previous run (e.g. you fixed something by hand).
				const keys = (d.audit.findings || []).map((x) => x.key).filter(Boolean);
				if (state.auditPrevKeys && d.fresh) {
					const fixed = state.auditPrevKeys.filter((k) => !keys.includes(k)).length;
					const added = keys.filter((k) => !state.auditPrevKeys.includes(k)).length;
					if (fixed || added) when.appendChild(el('span', 'brightfix-audit-diff', (fixed ? ' ✓ ' + fixed + ' fixed since the previous run' : '') + (fixed && added ? ' ·' : '') + (added ? ' ' + added + ' new' : '') + '.'));
					else when.appendChild(el('span', 'brightfix-audit-diff', ' No change since the previous run.'));
				}
				state.auditPrevKeys = keys;
				const again = el('button', 'button button-small brightfix-audit-refresh', '↻ Refresh');
				again.type = 'button';
				again.title = 'Run the audit again (e.g. after you changed something by hand)';
				again.addEventListener('click', () => runBtn.click());
				when.appendChild(again);
				auditOut.appendChild(when);
			}
			const s = d.site;
			const facts = el('div', 'brightfix-facts');
			[
				['WordPress', s.wp_version], ['PHP', s.php_version], ['Theme', s.theme.name + ' ' + s.theme.version],
				['SEO plugin', s.seo_plugin], ['Cache plugin', s.cache_plugin_detected], ['Object cache', s.persistent_object_cache ? 'yes' : 'no'],
				['Active plugins', s.active_plugin_count], ['HTTPS', s.https ? 'yes' : 'NO'], ['Permalinks', s.permalink_structure]
			].forEach(([k, v]) => {
				const x = el('div');
				x.append(el('b', '', k), document.createTextNode(String(v)));
				facts.appendChild(x);
			});
			const p1 = el('div', 'brightfix-panel');
			p1.appendChild(facts);
			auditOut.appendChild(p1);

			const list = el('div', 'brightfix-panel brightfix-audit-list');
			const RANK = { high: 0, medium: 1, low: 2, info: 3 };
			const BY_RANK = { ai: 0, mixed: 1, manual: 2, none: 3 };
			const BY_LABEL = { ai: AI, mixed: AI + ' + you', manual: 'You (steps)', none: '—' };
			const byOf = (x) => (x.fix && x.fix.by) || (x.severity === 'info' ? 'none' : 'mixed');
			const f = d.audit.findings.slice();
			const fixable = f.filter((x) => x.severity !== 'info' && byOf(x) !== 'none').sort((a, b) => (RANK[a.severity] ?? 4) - (RANK[b.severity] ?? 4));
			const sent = new Set();
			const fixTargets = fixable.slice();
			let allBtn = null;
			const head = el('div', 'brightfix-find-head');
			head.appendChild(el('h2', '', f.length + ' finding' + (f.length === 1 ? '' : 's')));
			if (fixable.length) {
				const allWrap = el('span', 'brightfix-find-allwrap');
				const all = el('button', 'button button-primary', 'Fix all ' + fixable.length);
				allBtn = all;
				all.title = AI + ' works through them, most important first, and prepares the changes for your approval';
				all.addEventListener('click', () => {
					if (state.busy || needConsent()) return;
					const targets = fixTargets.slice();
					if (!targets.length) return;
					targets.forEach((x) => sent.add(x));
					all.disabled = true;
					all.textContent = '✓ Sent to the chat';
					newChat();
					const keys = targets.map((x) => x.key);
					markSent(keys, '');
					submit(fixAllPrompt(targets)).then(() => markSent(keys, state.thread));
					drawRows();
				});
				allWrap.append(all, hint('Opens a new chat where ' + AI + ' works through all ' + fixable.length + ' findings, most important first. Changes it can make wait in Approvals (nothing changes until you approve); manual ones are saved to Suggestions with steps.'));
				head.appendChild(allWrap);
			}
			const aSearch = searchBox('Search findings…', (q) => { aq = q; drawRows(); });
			let aq = '';
			head.insertBefore(aSearch.wrap, head.children[1] || null);
			list.appendChild(head);
			if (!f.length) list.appendChild(el('p', '', 'No issues found.'));

			// Sortable columns (click a header; click again to reverse).
			const sort = { key: 'severity', dir: 1 };
			const COLS = [['severity', 'Priority'], ['area', 'Area'], ['message', 'Finding'], ['by', 'Fixed by'], ['seen', 'First seen']];
			const cmp = {
				severity: (a, b) => (RANK[a.severity] ?? 4) - (RANK[b.severity] ?? 4),
				area: (a, b) => String(a.area).localeCompare(String(b.area)),
				message: (a, b) => String(a.message).localeCompare(String(b.message)),
				by: (a, b) => (BY_RANK[byOf(a)] ?? 9) - (BY_RANK[byOf(b)] ?? 9),
				seen: (a, b) => (b.first_seen || d.ran_at || 0) - (a.first_seen || d.ran_at || 0) // newest first
			};
			const th = el('div', 'brightfix-find brightfix-find-th');
			th.setAttribute('role', 'row');
			const rowsBox = el('div', 'brightfix-find-rows');
			const thBtns = {};
			COLS.forEach(([key, label]) => {
				const cell = el('span', 'brightfix-th');
				cell.setAttribute('role', 'columnheader');
				const b = el('button', 'brightfix-sort', label);
				b.type = 'button';
				b.title = 'Sort by ' + label.toLowerCase();
				b.addEventListener('click', () => {
					sort.dir = sort.key === key ? -sort.dir : 1;
					sort.key = key;
					drawRows();
				});
				cell.appendChild(b);
				thBtns[key] = { cell, b };
				th.appendChild(cell);
			});
			th.appendChild(el('span', 'brightfix-th', ''));
			if (f.length) list.append(th, rowsBox);

			function drawRows() {
				Object.entries(thBtns).forEach(([key, o]) => {
					const on = key === sort.key;
					o.cell.setAttribute('aria-sort', on ? (sort.dir > 0 ? 'ascending' : 'descending') : 'none');
					o.b.classList.toggle('on', on);
					o.b.dataset.dir = on ? (sort.dir > 0 ? 'asc' : 'desc') : '';
				});
				const rows = f.filter((x) => matches(aq, [x.message, x.area, x.severity, BY_LABEL[byOf(x)], x.fix && x.fix.how, x.detail])).sort((a, b) => sort.dir * cmp[sort.key](a, b) || cmp.severity(a, b) || cmp.message(a, b));
				aSearch.setCount(rows.length, f.length, aq);
				// "Fix all" follows the search: it fixes what you see.
				const targets = fixable.filter((x) => rows.includes(x));
				fixTargets.length = 0;
				targets.forEach((x) => fixTargets.push(x));
				if (allBtn && !allBtn.disabled) {
					allBtn.textContent = aq ? 'Fix ' + targets.length + ' shown' : 'Fix all ' + targets.length;
					allBtn.hidden = !targets.length;
				}
				rowsBox.textContent = '';
				if (!rows.length) rowsBox.appendChild(el('p', 'brightfix-empty brightfix-find-none', 'No findings match \u201c' + aq + '\u201d.'));
				rows.forEach((x) => {
					const by = byOf(x);
					const row = el('div', 'brightfix-find');
					const msgEl = el('span', 'brightfix-find-msg', x.message);
					const seenTs = x.first_seen || d.ran_at || 0;
					const seen = el('span', 'brightfix-seen');
					if (seenTs) {
						seen.appendChild(timeEl(seenTs));
						seen.title = 'First noticed ' + ago(seenTs) + (d.ran_at && seenTs < d.ran_at - 3600 ? ' — still there in the last run' : '');
					}
					row.append(el('span', 'brightfix-sev ' + x.severity, x.severity), el('span', 'brightfix-area', x.area), msgEl, el('span', 'brightfix-by ' + by, BY_LABEL[by] || by), seen);
					const act = el('span', 'brightfix-find-act');
					if (x.severity !== 'info' && by !== 'none') {
						const fix = el('button', 'button button-small button-primary brightfix-find-fix', by === 'manual' ? 'Get steps' : 'Fix');
						fix.title = by === 'manual' ? AI + ' writes the steps for you (saved to Suggestions)' : AI + ' checks this and prepares the change (it waits in Approvals)';
						const before = x.key && state.auditSent[x.key];
						if (sent.has(x)) { fix.disabled = true; fix.textContent = '✓ Sent'; }
						else if (before) { fix.textContent = by === 'manual' ? 'Get steps again' : 'Fix again'; fix.classList.remove('button-primary'); }
						fix.addEventListener('click', async () => {
							if (state.busy || needConsent()) return;
							if (!(await chooseChat())) return;
							sent.add(x);
							fix.disabled = true;
							fix.textContent = '✓ Sent';
							markSent([x.key], '');
							submit(fixPrompt(x)).then(() => markSent([x.key], state.thread));
						});
						const later = el('button', 'button button-small', '⏱ Later');
						later.title = 'Save it to the Suggestions tab and fix it later';
						later.addEventListener('click', () => saveLater({ label: shortText(x.message), prompt: fixPrompt(x) }, later));
						if (state.suggestions.some((sg) => sg.kind === 'step' && sg.status === 'open' && sg.prompt === fixPrompt(x))) { later.textContent = '✓ Saved'; later.disabled = true; }
						const how = (x.fix && x.fix.how) || (AI + ' checks this on your site and proposes the changes it can make (you approve each). Anything else is saved to Suggestions with steps.');
						act.append(fix, later, hint(how + ' ⏱ Later keeps it in Suggestions for another day.', 'How will this be fixed?'));
						if (before && !sent.has(x)) {
							const was = el('span', 'brightfix-find-sent', 'Sent ' + ago(before.at));
							if (before.thread_id && state.threads.some((t) => t.id === before.thread_id)) {
								was.appendChild(document.createTextNode(' · '));
								const o = el('button', 'button-link', 'Open chat');
								o.type = 'button';
								o.addEventListener('click', () => { setTab('chat'); openThread(before.thread_id); });
								was.appendChild(o);
							}
							row.classList.add('was-sent');
							msgEl.appendChild(was);
						}
					}
					row.appendChild(act);
					rowsBox.appendChild(row);
				});
			}
			drawRows();
			auditOut.appendChild(list);
		}
	}

	const shortText = (t) => (t.length > 90 ? t.slice(0, 88) + '…' : t);
	const detailText = (x) => {
		if (x.detail == null) return '';
		const t = typeof x.detail === 'string' ? x.detail : JSON.stringify(x.detail);
		return ' Details: ' + (t.length > 600 ? t.slice(0, 600) + '…' : t);
	};
	function fixPrompt(x) {
		return 'Fix this audit finding [' + x.severity + ', ' + x.area + ']: ' + x.message + '.' + detailText(x) + ' Check the site as it is now first. Propose every change you can make with your tools (they wait for my approval). If part of it needs a person (theme/plugin code, server, hosting), save it with note_suggestion with step-by-step instructions.';
	}
	function fixAllPrompt(list) {
		const lines = list.slice(0, 40).map((x, i) => (i + 1) + '. [' + x.severity + ', ' + x.area + '] ' + x.message + detailText(x).replace(' Details: ', ' — '));
		return 'Fix these audit findings, most important first:\n' + lines.join('\n') + '\n\nCheck the site as it is now first. Propose every change you can make with your tools (they wait for my approval), in batches. For anything that needs a person (theme/plugin code, server, hosting), save it with note_suggestion with step-by-step instructions. Then summarize what you proposed and what you saved.';
	}

	/* ------------------------------------------------- approvals panel (changes) */

	const propBar = el('div', 'brightfix-panel');
	const refresh = el('button', 'button', 'Refresh');
	state.sortP = 'newest';
	const pSort = sortPicker([['newest', 'Newest first'], ['oldest', 'Oldest first'], ['type', 'Type of change'], ['name', 'Name (A–Z)']], state.sortP, (v) => { state.sortP = v; renderInbox(); });
	const recheckMsg = el('p', 'brightfix-recheck-msg');
	recheckMsg.setAttribute('aria-live', 'polite');
	recheckMsg.hidden = true;
	const pSearch = searchBox('Search changes…', (q) => { state.qP = q; renderInbox(); });
	const propTop = el('div', 'brightfix-listbar');
	propTop.append(refresh, pSearch.wrap, pSort);
	propBar.append(propTop, recheckMsg, el('p', 'description', 'Changes ' + AI + ' prepared, waiting for your OK. Nothing changes on the site until you apply it, and every change is re-checked against the site as it is at that moment. Tick several to act on them at once. Applied changes can be undone; rejected ones can be restored, deleted, or blocked so ' + AI + ' never proposes them again. Ideas and issues that are not a ready change yet are in the Suggestions tab.'));
	const todoBox = el('div', 'brightfix-todo');
	const doneBox = el('div');
	panels.proposals.append(propBar, todoBox, doneBox);
	refresh.textContent = '↻ Refresh & re-check';
	refresh.title = 'Reload the list and re-check every waiting change against the site as it is now (e.g. after you edited something by hand)';
	state.checks = {};
	refresh.addEventListener('click', async () => {
		if (refresh.disabled) return;
		const label = refresh.textContent;
		refresh.disabled = true;
		refresh.classList.add('is-loading');
		refresh.textContent = 'Refreshing…';
		recheckMsg.hidden = false;
		recheckMsg.className = 'brightfix-recheck-msg';
		recheckMsg.textContent = 'Reloading the list…';
		try {
			await loadProposals(true);
		} catch (e) {
			recheckMsg.className = 'brightfix-recheck-msg is-err';
			recheckMsg.textContent = '✗ Couldn\u2019t refresh: ' + e.message;
			refresh.disabled = false;
			refresh.classList.remove('is-loading');
			refresh.textContent = label;
			return;
		}
		const ids = pendingList().map((p) => p.id);
		let okN = 0, badN = 0;
		recheckMsg.hidden = false;
		for (let i = 0; i < ids.length; i += 25) {
			recheckMsg.textContent = 'Re-checking ' + Math.min(i + 25, ids.length) + ' of ' + ids.length + ' waiting changes…';
			try {
				const d = await api('proposals/bulk', 'POST', { action: 'check', ids: ids.slice(i, i + 25) });
				(d.results || []).forEach((r) => {
					if (!r.ok || !r.check) return;
					const bad = (r.check.checks || []).filter((c) => c.state === 'bad').map((c) => c.text);
					state.checks[r.id] = { ok: r.check.ok, at: Date.now() / 1000, why: bad[0] || '' };
					if (r.check.ok) okN++; else badN++;
				});
			} catch (e) { /* keep going */ }
		}
		recheckMsg.textContent = ids.length
			? '✓ Re-checked ' + ids.length + ' waiting change' + (ids.length === 1 ? '' : 's') + ' just now: ' + okN + ' still valid' + (badN ? ', ' + badN + ' changed since proposed (marked below)' : '') + '.'
			: '✓ List refreshed. Nothing is waiting.';
		renderInbox();
		refresh.disabled = false;
		refresh.classList.remove('is-loading');
		refresh.textContent = label;
	});
	function syncApproveAll() { refreshToolbars(); }

	const VERB = {
		approve: ['Approving', 'applied'], reject: ['Rejecting', 'rejected'], snooze: ['Saving for later', 'saved for later'], undo: ['Undoing', 'undone'], restore: ['Restoring', 'restored'],
		delete: ['Deleting', 'deleted'], block: ['Blocking', 'blocked'], unblock: ['Unblocking', 'unblocked'],
		clear: ['Clearing', 'cleared from the list (still applied on your site)']
	};
	const SECTIONS = [
		{ key: 'pending', title: 'Waiting for approval', statuses: ['pending'], bulk: [['approve', 'Approve selected', 'button-primary'], ['reject', 'Reject selected', '']], all: [['approve', 'Approve all', 'button-primary'], ['reject', 'Reject all', '']] },
		{ key: 'applied', title: 'Applied — can be undone', statuses: ['applied'], bulk: [['undo', 'Undo selected', ''], ['clear', 'Clear selected', '']], all: [['clear', 'Clear all', '']] },
		{ key: 'rejected', title: 'Rejected, undone or failed', statuses: ['rejected', 'undone', 'failed'], bulk: [['restore', 'Restore selected', ''], ['delete', 'Delete selected', ''], ['block', 'Don’t suggest again', 'brightfix-danger']], all: [['delete', 'Clear all', '']] },
		{ key: 'blocked', title: 'Blocked — ' + AI + ' won’t propose these again', statuses: ['blocked'], bulk: [['unblock', 'Unblock selected', ''], ['delete', 'Delete selected', '']] }
	];
	let toolbars = [];
	function refreshToolbars() { toolbars.forEach((f) => f()); }

	/* One action on many items, in chunks of 25 (works for hundreds). */
	async function runBulk(action, ids, statusKey) {
		if (action === 'approve' && needConsent('apply')) return null;
		ids = ids.filter((id) => state.proposals[id]);
		if (!ids.length || state.bulkBusy) return null;
		let n = ids.length;
		let gated = false;
		if (action === 'approve' && ids.some((id) => !state.proposals[id].reversible)) {
			const list = await irreversibleGate(ids);
			if (!list || !list.length) return null;
			ids = list;
			n = ids.length;
			gated = true;
		}
		if (action === 'clear') {
			const cut = Date.now() / 1000 - 30 * 86400;
			const recent = ids.filter((id) => (state.proposals[id].applied_at || state.proposals[id].created || 0) > cut);
			const pick = await ask({
				title: 'Clear ' + (n === 1 ? 'this applied change' : n + ' applied changes') + ' from the list?',
				message: 'The changes stay on your site. They just leave this list, so they can no longer be undone from here.\n\nA short record (what was changed, who approved it, when) is kept as proof; it is removed when the plugin is reset or uninstalled.' + (recent.length && recent.length < n ? '\n\nBy default only the ones applied more than 30 days ago are cleared, so recent changes can still be undone.' : ''),
				checks: recent.length && recent.length < n ? [{ key: 'recent', label: 'Also clear the ' + recent.length + ' applied in the last 30 days', checked: false, note: 'They will no longer have an Undo button.' }] : [],
				allowNone: true,
				confirm: 'Clear'
			});
			if (!pick) return null;
			if (Array.isArray(pick) && recent.length < n && !pick.includes('recent')) ids = ids.filter((id) => !recent.includes(id));
			n = ids.length;
			if (!n) return null;
		}
		if (action === 'delete' && !(await ask({ tone: 'danger', title: 'Delete ' + n + ' item' + (n === 1 ? '' : 's') + ' permanently?', message: 'This cannot be undone. ' + AI + ' may propose ' + (n === 1 ? 'it' : 'them') + ' again later.', confirm: 'Delete ' + n }))) return null;
		if (action === 'block' && !(await ask({ tone: 'danger', title: 'Don\u2019t suggest ' + (n === 1 ? 'this' : 'these ' + n) + ' again?', message: AI + ' will not propose ' + (n === 1 ? 'it' : 'them') + ' again. You can unblock ' + (n === 1 ? 'it' : 'them') + ' any time in the Blocked list.', confirm: 'Block ' + n }))) return null;
		if ((action === 'reject' || (action === 'approve' && !gated)) && n > 1 && !(await ask({ title: (action === 'approve' ? 'Apply ' : 'Reject ') + n + ' changes?', message: action === 'approve' ? 'Each one is re-checked against the site first; any that changed meanwhile are skipped and stay waiting.' : 'Nothing changes on the site. They move to Rejected, where you can restore them.', confirm: (action === 'approve' ? 'Apply ' : 'Reject ') + n }))) return null;
		state.bulkBusy = true;
		busyStart();
		let ok = 0;
		const skipped = [];
		const say = (t) => { if (statusKey) { state.bulkMsg[statusKey] = t; refreshToolbars(); } };
		for (let i = 0; i < n; i += 25) {
			say(VERB[action][0] + ' ' + Math.min(i + 25, n) + ' of ' + n + '… Please keep this page open.');
			const chunk = ids.slice(i, i + 25);
			try {
				const d = await api('proposals/bulk', 'POST', { action, ids: chunk });
				(d.results || []).forEach((r) => {
					if (r.ok) {
						ok++;
						state.sel.delete(r.id);
						if (r.item && r.item.deleted) {
							delete state.proposals[r.id];
							document.querySelectorAll('.brightfix-card[data-pid="' + r.id + '"]').forEach((x) => x.remove());
						} else if (r.item) {
							state.proposals[r.id] = r.item;
							document.querySelectorAll('.brightfix-card[data-pid="' + r.id + '"]').forEach((old) => old.replaceWith(renderCard(r.item, old.dataset.ctx || 'chat')));
						}
					} else {
						skipped.push(r);
					}
				});
			} catch (e) {
				chunk.forEach((id) => skipped.push({ id, error: e.message }));
			}
		}
		state.bulkBusy = false;
		busyEnd();
		let msg = '✓ ' + ok + ' ' + VERB[action][1] + '.';
		if (skipped.length) msg += ' ' + skipped.length + ' skipped (' + (skipped[0].error || 'changed since') + (skipped.length > 1 ? ' …' : '') + ').';
		say(msg);
		flash(msg);
		document.querySelectorAll('.brightfix-pending-bar').forEach((b) => b.refresh && b.refresh());
		updateBadge();
		renderInbox();
		return { ok, skipped: skipped.length };
	}

	function section(def, items, total, q) {
		const ids = items.map((p) => p.id);
		const cnt = q ? ' (' + items.length + ' of ' + total + ')' : ' (' + items.length + ')';
		// Every section can be collapsed; "Waiting for approval" starts open, the others closed.
		const wrap = el('details', 'brightfix-group brightfix-sec-' + def.key);
		wrap.open = def.key === 'pending' ? state.openSec.pending !== false : !!state.openSec[def.key];
		wrap.addEventListener('toggle', () => { state.openSec[def.key] = wrap.open; });
		const sum = el('summary');
		if (def.key === 'pending') sum.appendChild(el('h2', 'brightfix-sec', def.title + (items.length || q ? cnt : '')));
		else sum.textContent = def.title + cnt;
		wrap.appendChild(sum);
		if (!items.length) {
			wrap.appendChild(el('p', 'brightfix-empty', q ? 'No changes match \u201c' + q + '\u201d.' : 'Nothing waiting. Ask ' + AI + ' to find something to fix, or use "Ask ' + AI + ' to fix" on a suggestion.'));
			return wrap;
		}
		const bar = el('div', 'brightfix-bulkbar');
		const allBox = el('input', 'brightfix-pick-all');
		allBox.type = 'checkbox';
		allBox.setAttribute('aria-label', 'Select all: ' + def.title);
		const allLbl = el('label', 'brightfix-pick-all-l');
		allLbl.append(allBox, document.createTextNode(' Select all'));
		const count = el('span', 'brightfix-selcount');
		const btns = def.bulk.map(([action, label, cls]) => {
			const b = el('button', 'button' + (cls ? ' ' + cls : ''), label);
			b.type = 'button';
			b.dataset.bulk = action;
			b.addEventListener('click', () => runBulk(action, ids.filter((id) => state.sel.has(id)), def.key));
			return b;
		});
		const alls = (def.all || []).map(([action, label, cls]) => {
			const b = el('button', 'button brightfix-all-btn' + (cls ? ' ' + cls : ''), q ? label.replace(' all', '') + ' ' + ids.length + ' shown' : label + ' ' + ids.length);
			b.type = 'button';
			b.dataset.all = action;
			b.addEventListener('click', () => runBulk(action, ids.slice(), def.key));
			return b;
		});
		const msg = el('span', 'brightfix-bulkmsg');
		allBox.addEventListener('change', () => {
			ids.forEach((id) => { if (allBox.checked) state.sel.add(id); else state.sel.delete(id); });
			wrap.querySelectorAll('.brightfix-pick').forEach((x) => { x.checked = allBox.checked; });
			refreshToolbars();
		});
		bar.append(allLbl, count, ...btns);
		if (alls.length) bar.append(el('span', 'brightfix-bar-sep'), ...alls);
		bar.appendChild(hint({
			pending: 'Tick items, then Approve or Reject them together; "… all" acts on the whole list. Every change is re-checked first; items edited meanwhile are skipped and stay here.',
			applied: 'Undo selected — puts the previous values back for the ticked items.\nClear — removes them from this list to keep it short. The changes stay on your site; they just can\u2019t be undone from here any more. A short record (what, who approved it, when) is kept as proof.',
			rejected: 'Restore — back to waiting. Delete / Clear all — removed from the list (' + AI + ' may propose them again; nothing on your site changes). Don\u2019t suggest again — Blocked: ' + AI + ' won\u2019t propose them until you unblock them. Items here are also cleared automatically after 90 days.',
			blocked: 'Unblock — ' + AI + ' may propose them again. Delete — removed from the list, which also lifts the block. There is no "Clear all" here on purpose: this list is what stops ' + AI + ' from suggesting these again.'
		}[def.key] || ''));
		bar.appendChild(msg);
		toolbars.push(() => {
			const n = ids.filter((id) => state.sel.has(id)).length;
			allBox.checked = n > 0 && n === ids.length;
			allBox.indeterminate = n > 0 && n < ids.length;
			count.textContent = n ? n + ' selected' : '';
			btns.forEach((b) => { b.disabled = !n || !!state.bulkBusy; });
			alls.forEach((b) => { b.disabled = !!state.bulkBusy; });
			msg.textContent = state.bulkMsg[def.key] || '';
		});
		wrap.appendChild(bar);
		items.forEach((p) => wrap.appendChild(renderCard(p, 'inbox')));
		return wrap;
	}

	function renderInbox() {
		todoBox.textContent = '';
		doneBox.textContent = '';
		toolbars = [];
		const order = {
			newest: (a, b) => (b.created || 0) - (a.created || 0),
			oldest: (a, b) => (a.created || 0) - (b.created || 0),
			type: (a, b) => byText(a.type, b.type) || (b.created || 0) - (a.created || 0),
			name: (a, b) => byText(a.label, b.label)
		}[state.sortP || 'newest'];
		const everything = Object.values(state.proposals).sort(order);
		const q = state.qP || '';
		const all = everything.filter((p) => matches(q, [p.label, p.reason, fmt(p.before), fmt(p.after), p.type, p.status, p.message]));
		pSearch.setCount(all.length, everything.length, q);
		SECTIONS.forEach((def) => {
			const items = all.filter((p) => def.statuses.includes(p.status));
			const total = everything.filter((p) => def.statuses.includes(p.status)).length;
			if (def.key === 'pending') todoBox.appendChild(section(def, items, total, q));
			else if (items.length) doneBox.appendChild(section(def, items, total, q));
		});
		refreshToolbars();
	}

	async function loadProposals(rethrow) {
		if (!state.propsLoaded) {
			todoBox.replaceChildren(skeleton('cards', 3));
			sugOpen.replaceChildren(skeleton('cards', 2));
		}
		try {
			const d = await api('proposals');
			state.propsLoaded = true;
			state.proposals = {};
			(d.proposals || []).forEach((p) => { state.proposals[p.id] = p; });
			state.suggestions = Array.isArray(d.suggestions) ? d.suggestions : [];
			if (Array.isArray(d.threads) && d.threads.length) state.threads = d.threads;
			renderInbox();
			renderSuggestions();
			updateBadge();
			syncApproveAll();
			// The chat's "waiting for approval" bars count from the same list: keep them in step.
			document.querySelectorAll('.brightfix-pending-bar').forEach((b) => b.refresh && b.refresh());
		} catch (e) {
			if (rethrow) throw e; // The Refresh button shows the error next to itself.
			todoBox.textContent = e.message;
		}
	}

	/* "Make a rule from these" (2.7.9): open the New rule form, pre-filled from a spam card. */
	async function makeRuleFrom(p) {
		let s;
		try {
			s = await api('proposals/' + p.id + '/suggest-rule', 'POST', {});
		} catch (e) { tell(e.message); return; }
		setTab('rules');
		rulesBar.querySelectorAll('.brightfix-rule-form').forEach((f) => f.remove());
		const f = ruleForm({ id: '', name: s.name || 'Spam rule', action: 'hold', criteria: s.criteria });
		const head = el('div', 'brightfix-cleanup-h', 'New rule, suggested from ' + nf(s.total) + ' comment' + (s.total === 1 ? '' : 's'));
		const note = el('div', 'brightfix-cleanup-note', 'It matches ' + nf(s.covers) + ' of those ' + nf(s.total) + '. Of your last ' + nf(s.approved_checked) + ' approved comments it would also match ' + nf(s.approved_hits) + (s.approved_hits ? ': check the words below and remove any a real visitor could write.' : '.') + ' New matches are held for moderation. Nothing is saved until you click Save.');
		f.prepend(head, note);
		rulesBar.appendChild(f);
		f.scrollIntoView && f.scrollIntoView({ behavior: 'smooth', block: 'start' });
	}

	/* ---------------------------------------------- rules panel (2.7.0) */

	state.rulesOn = Number(cfg.rulesOn) || 0;
	const rulesBar = el('div', 'brightfix-panel');
	rulesBar.appendChild(el('p', 'description', 'Comment rules you kept from a clean-up. They run on your server when a new comment arrives: matching comments are held for moderation or marked as spam. They never call ' + AI + ' and never delete anything. Approved comments are only re-checked when you ask (“Check approved comments”).'));
	const rulesList = el('div', 'brightfix-rules');
	const newRuleBtn = el('button', 'button brightfix-new-rule', '\uff0b New rule');
	newRuleBtn.type = 'button';
	newRuleBtn.title = 'Create a rule yourself (no AI): languages, words, links, random letters, email domains';
	newRuleBtn.addEventListener('click', () => {
		if (rulesBar.querySelector('.brightfix-rule-form')) return;
		const blank = { id: '', name: '', action: 'hold', criteria: { match: 'any', keep_languages: [], min_links: 0, words: [], author_url: false, in_author: true, gibberish: true, pingbacks: false, email_names: 3, email_domains: [] } };
		const f = ruleForm(blank);
		f.prepend(el('div', 'brightfix-cleanup-h', 'New rule'));
		rulesBar.appendChild(f);
		const first = f.querySelector('input');
		if (first) first.focus();
	});
	const rulesTop = el('div', 'brightfix-listbar');
	rulesTop.appendChild(newRuleBtn);
	rulesBar.prepend(rulesTop);
	panels.rules.append(rulesBar, rulesList);

	async function loadRules() {
		if (!state.rulesLoaded) rulesList.replaceChildren(skeleton('cards', 2));
		try {
			const d = await api('rules');
			state.rulesLoaded = true;
			state.rules = Array.isArray(d.rules) ? d.rules : [];
			state.rulesOn = state.rules.filter((r) => r.status === 'on').length;
			updateBadge();
			renderRules();
		} catch (e) {
			rulesList.textContent = e.message;
		}
	}

	function renderRules() {
		rulesList.textContent = '';
		if (!(state.rules || []).length) {
			rulesList.appendChild(el('div', 'brightfix-empty', 'No rules yet. Click \u201c\uff0b New rule\u201d, or ask ' + AI + ' to clean up spam comments and keep its rule.'));
			return;
		}
		state.rules.forEach((r) => rulesList.appendChild(ruleCard(r)));
	}

	function ruleCard(r) {
		const c = el('div', 'brightfix-card brightfix-rule ' + r.status);
		c.dataset.rid = r.id;
		const head = el('div', 'brightfix-rule-head');
		head.append(el('span', 't', r.name), el('span', 'brightfix-rule-state ' + r.status, r.status === 'on' ? 'On' : 'Paused'), el('span', 'brightfix-rule-act', RULE_ACT[r.action] || r.action));
		c.appendChild(head);
		c.appendChild(el('div', 'brightfix-rule-what', (r.rule || []).join(' · ') + (r.criteria && r.criteria.match === 'all' ? ' (all must be true)' : '')));
		c.appendChild(el('div', 'brightfix-meta', 'Caught ' + nf(r.caught) + ' new comment' + (r.caught === 1 ? '' : 's') + (r.by ? ' · kept by ' + r.by : '') + (r.created ? ' · ' + ago(r.created) : '')));
		const out = el('div', 'brightfix-rule-out');
		out.setAttribute('aria-live', 'polite');
		const acts = el('div', 'brightfix-actions');
		const b = (label, fn, cls) => { const x = el('button', 'button' + (cls ? ' ' + cls : ''), label); x.type = 'button'; x.addEventListener('click', () => fn(x)); acts.appendChild(x); return x; };
		b(r.status === 'on' ? 'Pause' : 'Resume', async (x) => {
			x.disabled = true;
			try { await api('rules/' + r.id, 'POST', { status: r.status === 'on' ? 'paused' : 'on' }); } catch (e) { tell(e.message); }
			loadRules();
		});
		b('Edit', () => { if (!c.querySelector('.brightfix-rule-form')) c.insertBefore(ruleForm(r), out); });
		b('Test on all comments', async (x) => {
			x.disabled = true;
			out.textContent = 'Checking every comment…';
			try {
				const t = await api('rules/' + r.id + '/test', 'POST', {});
				out.textContent = 'Would match ' + nf(t.pending.matched) + ' pending and ' + nf(t.approved.matched) + ' approved comments (' + nf(t.pending.left + t.approved.left) + ' left alone). Nothing was changed.';
			} catch (e) { out.textContent = e.message; }
			x.disabled = false;
		});
		b('Clean up pending comments', async (x) => {
			x.disabled = true;
			out.textContent = 'Checking pending comments\u2026';
			try {
				const pr = await api('rules/' + r.id + '/cleanup', 'POST', {});
				state.proposals[pr.id] = pr;
				updateBadge();
				out.textContent = '';
				out.append(document.createTextNode(pr.label + ': a card is waiting in Approvals with examples to check. Nothing changes until you approve it. '));
				const go = el('button', 'button-link', 'Open Approvals');
				go.type = 'button';
				go.addEventListener('click', () => setTab('proposals'));
				out.appendChild(go);
			} catch (e) { out.textContent = e.message; }
			x.disabled = false;
		});
		b('Check approved comments', async (x) => {
			x.disabled = true;
			out.textContent = 'Checking approved comments…';
			try {
				const pr = await api('rules/' + r.id + '/check-approved', 'POST', {});
				state.proposals[pr.id] = pr;
				updateBadge();
				out.textContent = '';
				out.append(document.createTextNode(pr.label + ': a card is waiting in Approvals. Nothing changes until you approve it. '));
				const go = el('button', 'button-link', 'Open Approvals');
				go.type = 'button';
				go.addEventListener('click', () => setTab('proposals'));
				out.appendChild(go);
			} catch (e) { out.textContent = e.message; }
			x.disabled = false;
		});
		b('See caught (' + nf(r.caught) + ')', async (x) => {
			x.disabled = true;
			try {
				const d = await api('rules/' + r.id + '/caught', 'POST', {});
				out.textContent = '';
				if (!(d.items || []).length) out.textContent = 'Nothing caught yet.';
				else out.appendChild(commentList({ items: d.items.map((it) => Object.assign({}, it, { line: it.line + ' (' + it.status + ', ' + it.date + ')' })) }));
			} catch (e) { out.textContent = e.message; }
			x.disabled = false;
		});
		const rel = b('Release caught', async (x) => {
			if (!(await ask({ title: 'Release what this rule caught?', message: 'Each of the ' + nf(r.caught) + ' comments goes where WordPress would have put it (approved or pending). Any you changed by hand since are left as they are. The rule stays as it is.', confirm: 'Release' }))) return;
			x.disabled = true;
			let back = 0, kept = 0, more = true, guard = 0;
			busyStart();
			try {
				while (more && guard++ < 500) {
					const d = await api('rules/' + r.id + '/release', 'POST', {});
					back += d.released || 0;
					kept += d.kept || 0;
					more = !!d.more;
					out.textContent = 'Released ' + nf(back) + '…';
				}
				flash('Released ' + nf(back) + ' comment' + (back === 1 ? '' : 's') + (kept ? '; ' + nf(kept) + ' you changed by hand were left as they are.' : '.'));
			} catch (e) { tell(e.message); } finally { busyEnd(); }
			loadRules();
		});
		rel.disabled = !r.caught;
		b('Delete', async () => {
			const ans = await ask({ tone: 'danger', title: 'Delete the rule “' + r.name + '”?', message: 'New comments will no longer be checked by it. Comments it already caught stay where they are unless you release them.', checks: r.caught ? [{ key: 'release', label: 'Also release the ' + nf(r.caught) + ' comments it caught', checked: false }] : [], allowNone: true, confirm: 'Delete rule' });
			if (!ans) return;
			try {
				if (Array.isArray(ans) && ans.includes('release')) {
					let more = true, guard = 0;
					while (more && guard++ < 500) more = !!(await api('rules/' + r.id + '/release', 'POST', {})).more;
				}
				await api('rules/' + r.id, 'DELETE');
				flash('Rule deleted.');
			} catch (e) { tell(e.message); }
			loadRules();
		}, 'brightfix-danger-text');
		c.append(acts, out);
		return c;
	}

	/* Simple form: no AI needed to change a rule. */
	function ruleForm(r) {
		const f = el('div', 'brightfix-rule-form');
		const row = (label, input, help) => { const d = el('label', 'brightfix-rule-row'); d.append(el('span', 'l', label), input); if (help) d.appendChild(el('span', 'h', help)); f.appendChild(d); return input; };
		const inp = (v, type = 'text') => { const i = el('input'); i.type = type; i.value = v; return i; };
		const name = row('Name', inp(r.name));
		const langs = row('Keep languages', inp((r.criteria.keep_languages || []).join(', ')), 'Codes, e.g. it, en. Comments clearly in another language match. Empty = off.');
		const links = row('Links', inp(String(r.criteria.min_links || 0), 'number'), 'Match comments with at least this many links. 0 = off.');
		links.min = '0';
		links.max = '20';
		const words = row('Words', inp((r.criteria.words || []).join(', ')), 'Comma-separated, 3+ letters, whole words. Empty = off.');
		const cb = (on) => { const i = el('input'); i.type = 'checkbox'; i.checked = !!on; return i; };
		const inAuthor = row('Author name too', cb(r.criteria.in_author), 'Also look for the words and links in the author\u2019s name (scams often hide there).');
		const gib = row('Random letters', cb(r.criteria.gibberish), 'Match comments that are just random letters or a short code, e.g. \u201cihuguhnywpuoihvjyil\u2026\u201d, \u201cr3qb8c\u201d.');
		const pings = row('Pingbacks', cb(r.criteria.pingbacks), 'Match pingbacks and trackbacks: automatic link notices from other sites (often spam).');
		const emailNames = row('Same email, many names', inp(String(r.criteria.email_names || 0), 'number'), 'Match when one email was used under this many different names or more (bots post as \u201cBluetoothjyf\u201d, \u201cAscentvzg\u201d\u2026 with one address). 3 is a good value. 0 = off. Checked on your server only.');
		emailNames.min = '0';
		emailNames.max = '50';
		const domains = row('Email domains', inp((r.criteria.email_domains || []).join(', ')), 'e.g. testform.xyz, twitch.work. Checked on your server only; never sent to the AI. Empty = off.');
		const url = cb(r.criteria.author_url);
		row('Author website', url, 'Match comments whose author gave a website.');
		const match = el('select');
		[['any', 'Any condition'], ['all', 'All conditions']].forEach(([v, t]) => { const o = el('option', '', t); o.value = v; o.selected = r.criteria.match === v; match.appendChild(o); });
		row('Matches when', match);
		const act = el('select');
		Object.entries(RULE_ACT).forEach(([v, t]) => { const o = el('option', '', t); o.value = v; o.selected = r.action === v; act.appendChild(o); });
		row('New comments that match', act);
		const err = el('div', 'brightfix-rule-err');
		const acts = el('div', 'brightfix-actions');
		const save = el('button', 'button button-primary', 'Save');
		const cancel = el('button', 'button', 'Cancel');
		save.type = 'button';
		cancel.type = 'button';
		cancel.addEventListener('click', () => f.remove());
		save.addEventListener('click', async () => {
			const list = (s) => s.split(',').map((x) => x.trim()).filter(Boolean);
			save.disabled = true;
			const criteria = { match: match.value, keep_languages: list(langs.value), min_links: Number(links.value) || 0, words: list(words.value), author_url: url.checked, in_author: inAuthor.checked, gibberish: gib.checked, pingbacks: pings.checked, email_names: Number(emailNames.value) || 0, email_domains: list(domains.value) };
			try {
				if (r.id) await api('rules/' + r.id, 'POST', { name: name.value, action: act.value, criteria });
				else {
					await api('rules', 'POST', { name: name.value || 'Comment rule', action: act.value, criteria });
					state.rulesOn = (state.rulesOn || 0) + 1;
					f.remove();
				}
				flash(r.id ? 'Rule saved.' : 'Rule created. Use \u201cClean up pending comments\u201d to apply it to comments already waiting.');
				loadRules();
			} catch (e) {
				err.textContent = e.message;
				save.disabled = false;
			}
		});
		acts.append(save, cancel);
		f.append(err, acts);
		return f;
	}

	/* ---------------------------------------------- suggestions panel (ideas) */

	const sugBar = el('div', 'brightfix-panel');
	const sugRefresh = el('button', 'button', '↻ Refresh');
	sugRefresh.title = 'Reload the list (for example after the AI saved something in another chat or tab)';
	const sugNote = el('span', 'brightfix-refresh-note');
	sugNote.setAttribute('aria-live', 'polite');
	sugNote.hidden = true;
	sugRefresh.addEventListener('click', () => refreshing(sugRefresh, () => loadProposals(true), sugNote, () => {
		const open = state.suggestions.filter((x) => x.status === 'open').length;
		return open + ' open suggestion' + (open === 1 ? '' : 's');
	}));
	state.sortS = 'priority';
	const PR = { high: 0, medium: 1, low: 2 };
	const KR = { ai: 0, manual: 1, step: 2 };
	const sSort = sortPicker([['priority', 'Priority'], ['newest', 'Newest first'], ['oldest', 'Oldest first'], ['kind', 'Type (AI can fix / manual / saved step)'], ['name', 'Name (A–Z)']], state.sortS, (v) => { state.sortS = v; renderSuggestions(); });
	const sSearch = searchBox('Search suggestions…', (q) => { state.qS = q; renderSuggestions(); });
	const sugTop = el('div', 'brightfix-listbar');
	sugTop.append(sugRefresh, sugNote, sSearch.wrap, sSort);
	sugBar.append(sugTop, el('p', 'description', 'Things ' + AI + ' noticed that are not a ready change yet, and next steps you saved with ⏱ Later — kept here so nothing is forgotten. "Ask ' + AI + ' to fix" checks the site again and prepares the changes, which then wait in the Approvals tab. Manual fixes come with step-by-step instructions.'));
	const sugOpen = el('div', 'brightfix-sugg-open');
	const sugDone = el('div');
	panels.suggestions.append(sugBar, sugOpen, sugDone);
	const KIND = { ai: AI + ' can fix', manual: 'Manual fix', step: 'Saved step' };

	function sbtn(label, cls, fn) {
		const b = el('button', 'button' + (cls ? ' ' + cls : ''), label);
		b.type = 'button';
		b.addEventListener('click', () => fn(b));
		return b;
	}

	function renderSuggestion(sg) {
		const c = el('div', 'brightfix-card sugg ' + sg.status + ' prio-' + sg.priority);
		c.dataset.sid = sg.id;
		const head = el('div', 'brightfix-sugg-head');
		if (sg.kind !== 'step') head.appendChild(el('span', 'brightfix-prio ' + sg.priority, sg.priority));
		head.append(el('span', 'brightfix-kind ' + sg.kind, KIND[sg.kind] || sg.kind), el('span', 't', sg.title));
		c.appendChild(head);
		const meta = el('div', 'brightfix-meta', (sg.kind === 'step' ? 'Saved ' : 'Noted ') + ago(sg.created) + ' · ');
		meta.appendChild(timeEl(sg.created));
		if (sg.seen > 1) meta.appendChild(document.createTextNode(' · noticed ' + sg.seen + '× (last ' + ago(sg.updated) + ')'));
		if (sg.asked) meta.appendChild(document.createTextNode(' · fix asked ' + ago(sg.asked)));
		const tt = sg.thread_id && threadTitle(sg.thread_id);
		if (tt) {
			meta.appendChild(document.createTextNode(' · from chat “' + tt + '” '));
			meta.appendChild(sbtn('Open chat', 'button-link brightfix-linkbtn', () => { setTab('chat'); openThread(sg.thread_id); }));
		}
		c.appendChild(meta);
		if (sg.detail) {
			const d = el('div', 'brightfix-sugg-detail');
			d.innerHTML = md(sg.detail);
			c.appendChild(d);
		}
		if (sg.kind === 'step' && sg.prompt) c.appendChild(el('div', 'r', sg.prompt));
		if (sg.pages && sg.pages.length) {
			const pl = el('div', 'brightfix-sugg-pages');
			pl.appendChild(el('span', 'k', 'Pages: '));
			sg.pages.forEach((pg, i) => {
				if (i) pl.appendChild(document.createTextNode(', '));
				const a = el('a', '', pg.title);
				a.href = pg.edit_url || pg.url || '#';
				a.target = '_blank';
				a.rel = 'noopener';
				pl.appendChild(a);
			});
			if (sg.more) pl.appendChild(document.createTextNode(' and ' + sg.more + ' more'));
			c.appendChild(pl);
		}
		if (sg.steps) {
			const det = el('details', 'brightfix-sugg-steps');
			det.open = sg.kind === 'manual' && sg.status === 'open';
			det.appendChild(el('summary', '', 'How to fix it'));
			const b = el('div');
			b.innerHTML = md(sg.steps);
			det.appendChild(b);
			c.appendChild(det);
		}
		const act = el('div', 'brightfix-actions');
		if (sg.status === 'open') {
			if (sg.kind === 'ai') act.appendChild(sbtn('Ask ' + AI + ' to fix', 'button-primary', (b) => askFix(sg, b)));
			if (sg.kind === 'step') act.appendChild(sbtn('Run now', 'button-primary', (b) => askFix(sg, b)));
			if (sg.kind === 'manual') {
				act.appendChild(sbtn('Mark done', 'button-primary', (b) => sAction(sg.id, 'done', b)));
				act.appendChild(sbtn('Ask ' + AI + ' for help', '', (b) => askHelp(sg, b)));
			} else {
				act.appendChild(sbtn('Mark done', '', (b) => sAction(sg.id, 'done', b)));
			}
			act.appendChild(sbtn('Don\u2019t suggest again', 'brightfix-danger', (b) => sAction(sg.id, 'dismiss', b)));
			act.appendChild(hint({
				ai: 'Ask ' + AI + ' to fix — ' + AI + ' checks the site again and prepares the changes; they wait in Approvals (nothing changes until you approve).\nMark done — you fixed it yourself.\nDon\u2019t suggest again — hidden for good (you can unblock it).',
				step: 'Run now — sends this step to ' + AI + ' in the chat; it is then marked done.\nMark done — remove it from the list.\nDon\u2019t suggest again — hidden for good (you can unblock it).',
				manual: 'Needs a person (theme, plugin, server or a decision). Follow "How to fix it", then Mark done.\nAsk ' + AI + ' for help — ' + AI + ' explains it step by step in the chat.\nDon\u2019t suggest again — hidden for good (you can unblock it).'
			}[sg.kind] || ''));
		} else {
			act.appendChild(el('span', 'brightfix-status', sg.status));
			act.appendChild(sbtn(sg.status === 'dismissed' ? 'Unblock' : 'Reopen', '', (b) => sAction(sg.id, 'reopen', b)));
			act.appendChild(hint(sg.status === 'dismissed' ? 'Unblock — back to Open; ' + AI + ' may raise it again.' : 'Reopen — back to the Open list.'));
		}
		c.appendChild(act);
		return c;
	}

	async function sAction(id, action, b) {
		if (b) b.disabled = true;
		let v;
		try {
			v = await api('suggestions/' + id + '/' + action, 'POST', {});
		} catch (e) {
			if (b) { b.disabled = false; tell(e.message); }
			return null;
		}
		state.suggestions = state.suggestions.map((x) => (x.id === id ? v : x));
		updateBadge();
		renderSuggestions();
		return v;
	}

	async function askFix(sg, b) {
		if (state.busy) return;
		if (!(await chooseChat(sg.thread_id))) return;
		b.disabled = true;
		await sAction(sg.id, 'asked');
		setTab('chat');
		submit(sg.kind === 'step' ? sg.prompt : sg.prompt + ' (Saved suggestion ' + sg.id + '. Check the site as it is now first.)');
	}

	async function askHelp(sg, b) {
		if (state.busy) return;
		if (!(await chooseChat(sg.thread_id))) return;
		b.disabled = true;
		setTab('chat');
		submit('Help me fix this step by step: "' + sg.title + '" (saved suggestion ' + sg.id + '). Check the site as it is now first.');
	}

	function renderSuggestions() {
		sugOpen.textContent = '';
		sugDone.textContent = '';
		const order = {
			priority: (a, b) => (PR[a.priority] ?? 3) - (PR[b.priority] ?? 3) || (b.updated || 0) - (a.updated || 0),
			newest: (a, b) => (b.created || 0) - (a.created || 0),
			oldest: (a, b) => (a.created || 0) - (b.created || 0),
			kind: (a, b) => (KR[a.kind] ?? 3) - (KR[b.kind] ?? 3) || (PR[a.priority] ?? 3) - (PR[b.priority] ?? 3),
			name: (a, b) => byText(a.title, b.title)
		}[state.sortS || 'priority'];
		const q = state.qS || '';
		const hit = (sg) => matches(q, [sg.title, sg.detail, sg.steps, sg.prompt, sg.priority, KIND[sg.kind], (sg.pages || []).map((pg) => pg.title).join(' ')]);
		const shown = state.suggestions.filter(hit);
		sSearch.setCount(shown.length, state.suggestions.length, q);
		const open = openSuggestions().filter(hit).sort(order);
		// Every list can be collapsed; "Open" starts open, Done / Blocked closed. Your choice is kept.
		state.openSug = state.openSug || { open: true };
		const mk = (key, title, items, cls) => {
			const d = el('details', 'brightfix-group ' + cls);
			d.open = !!state.openSug[key];
			d.addEventListener('toggle', () => { state.openSug[key] = d.open; });
			const sum = el('summary');
			if (key === 'open') sum.appendChild(el('h2', 'brightfix-sec', title)); else sum.textContent = title;
			d.appendChild(sum);
			items.forEach((sg) => d.appendChild(renderSuggestion(sg)));
			return d;
		};
		const od = mk('open', 'Open' + (q ? ' (' + open.length + ' of ' + openSuggestions().length + ')' : open.length ? ' (' + open.length + ')' : ''), open, 'brightfix-sugg-sec-open');
		if (!open.length && q) od.appendChild(el('p', 'brightfix-empty', 'No suggestions match \u201c' + q + '\u201d.'));
		else if (!open.length) od.appendChild(el('p', 'brightfix-empty', 'Nothing here yet. When ' + AI + ' notices something it cannot change right away, it is saved here so it is not forgotten. You can also keep any suggested next step with ⏱ Later.'));
		sugOpen.appendChild(od);
		[['done', 'Done'], ['dismissed', 'Blocked — won\u2019t be suggested again']].forEach(([st, label]) => {
			const items = state.suggestions.filter((x) => x.status === st).filter(hit).sort(order);
			if (!items.length) return;
			sugDone.appendChild(mk(st, label + ' (' + items.length + ')', items, 'brightfix-sugg-sec-' + st));
		});
	}

	setTab('chat');
	loadProposals();
	const lastChat = historyOn ? recall() : '';
	if (historyOn) threadList.replaceChildren(skeleton('list', 4));
	if (lastChat) log.replaceChildren(skeleton('chat', 3)); // The last chat is on its way.
	if (lastChat) panelLoading(panels.chat, true, 'Loading your last chat\u2026');
	loadThreads().then(async () => {
		if (lastChat && state.threads.some((t) => t.id === lastChat)) await openThread(lastChat);
		else if (isLoading(log)) log.textContent = '';
	}).finally(() => { if (lastChat) panelLoading(panels.chat, false); });
})();
