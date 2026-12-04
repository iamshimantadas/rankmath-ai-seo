(function () {
	'use strict';

	var cfg = window.RMGS || {};

	function $(sel) { return document.querySelector(sel); }
	function $all(sel) { return Array.prototype.slice.call(document.querySelectorAll(sel)); }

	function api(action, data) {
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', cfg.nonce);
		Object.keys(data || {}).forEach(function (k) {
			var v = data[k];
			if (Array.isArray(v)) {
				v.forEach(function (x) { fd.append(k + '[]', x); });
			} else {
				fd.append(k, v);
			}
		});
		return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				if (!j || !j.success) {
					throw new Error((j && j.data && j.data.message) || 'Request failed');
				}
				return j.data;
			});
	}

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (text !== undefined && text !== null) { e.textContent = text; }
		return e;
	}

	function fmt(n) {
		n = Number(n) || 0;
		return n >= 1000 ? (n / 1000).toFixed(1) + 'k' : String(n);
	}

	/* ------------------------------------------------------------------ *
	 * SETTINGS TAB
	 * ------------------------------------------------------------------ */
	function initSettings() {
		var sel = $('#rmgs-provider');
		if (!sel) { return; }

		function showProvider() {
			$all('.rmgs-prov').forEach(function (p) {
				p.classList.toggle('active', p.getAttribute('data-provider') === sel.value);
			});
		}
		sel.addEventListener('change', showProvider);
		showProvider();

		$all('.rmgs-model').forEach(function (m) {
			function toggle() {
				var inp = m.parentNode.querySelector('.rmgs-custom-model');
				if (inp) { inp.style.display = m.value === 'custom' ? '' : 'none'; }
			}
			m.addEventListener('change', toggle);
			toggle();
		});
	}

	/* ------------------------------------------------------------------ *
	 * RUN TAB
	 * ------------------------------------------------------------------ */
	function initRun() {
		var btnStart = $('#rmgs-start');
		if (!btnStart) { return; }

		var btnStop = $('#rmgs-stop');
		var btnTest = $('#rmgs-test');
		var live = $('#rmgs-live');
		var statusEl = $('#rmgs-status');
		var barFill = $('#rmgs-bar-fill');

		var running = false;
		var timer = null;
		var excludes = [];
		var okCount = 0;
		var errCount = 0;
		var skipCount = 0;
		var startRemaining = 0;
		var remaining = 0;
		var rateLimitHits = 0;
		var netFails = 0;

		function addLive(text, cls) {
			var line = el('div', 'rmgs-line ' + (cls || ''));
			line.appendChild(el('span', 'rmgs-time', new Date().toLocaleTimeString()));
			line.appendChild(document.createTextNode(' ' + text));
			live.insertBefore(line, live.firstChild);
			while (live.childNodes.length > 300) { live.removeChild(live.lastChild); }
		}

		function setStatus(t) { statusEl.textContent = t; }

		function setBar() {
			var done = okCount + errCount + skipCount;
			var pct = startRemaining > 0 ? Math.min(100, (done / startRemaining) * 100) : 0;
			barFill.style.width = pct + '%';
		}

		function loadStats() {
			return api('rmgs_stats').then(function (d) {
				$('#rmgs-st-total').textContent = d.total;
				$('#rmgs-st-remaining').textContent = d.remaining;
				$('#rmgs-st-used').textContent = d.used_today + (d.daily_limit > 0 ? ' / ' + d.daily_limit : '');
				$('#rmgs-st-tokens').textContent = fmt(d.tokens_in) + ' / ' + fmt(d.tokens_out);
				var using = 'Using ' + d.provider + ' · ' + d.model + ' · ' + d.rpm + ' requests/min · updating: ' +
					(d.fields.length ? d.fields.join(', ') : 'nothing ticked (see Settings)');
				if (!d.has_key) { using += ' · NO API KEY SAVED'; }
				$('#rmgs-using').textContent = using;
				remaining = d.remaining;
				return d;
			});
		}

		function setRunning(on) {
			running = on;
			btnStart.disabled = on;
			btnStop.disabled = !on;
			btnTest.disabled = on;
		}

		function schedule(sec) {
			clearTimeout(timer);
			timer = setTimeout(step, Math.max(0.2, sec) * 1000);
		}

		function finish(kind, msg) {
			clearTimeout(timer);
			setRunning(false);
			setStatus(msg);
			addLive(msg, kind === 'finish' ? 'ok' : 'warn');
			api('rmgs_event', {
				type: kind,
				message: '(' + okCount + ' updated, ' + errCount + ' failed, ' + skipCount + ' skipped) ' + msg
			}).catch(function () {});
			loadStats().catch(function () {});
		}

		function step() {
			if (!running) { return; }

			api('rmgs_process_next', { exclude: excludes }).then(function (d) {
				netFails = 0;
				if (!running) { return; }

				switch (d.status) {
					case 'success':
						rateLimitHits = 0;
						okCount++;
						remaining = Math.max(0, remaining - 1);
						$('#rmgs-st-remaining').textContent = remaining;
						addLive('#' + d.post_id + ' "' + d.post_title + '"', 'ok');
						(d.changes || []).forEach(function (c) {
							addLive('     ' + c.label + ': ' + c.new, 'muted');
						});
						setBar();
						setStatus('Updating… ' + okCount + ' done, ' + errCount + ' failed.');
						schedule(d.next_in);
						break;

					case 'error':
						errCount++;
						if (d.post_id) { excludes.push(d.post_id); }
						addLive('#' + d.post_id + ' failed: ' + d.message, 'err');
						setBar();
						schedule(d.next_in);
						break;

					case 'skipped':
						skipCount++;
						if (d.post_id) { excludes.push(d.post_id); }
						addLive('#' + d.post_id + ' skipped: ' + d.message, 'warn');
						setBar();
						schedule(0.5);
						break;

					case 'wait':
						setStatus(d.message || 'Waiting…');
						schedule(d.seconds || 3);
						break;

					case 'rate_limited':
						rateLimitHits++;
						addLive(d.message, 'warn');
						if (rateLimitHits >= 3) {
							finish('stop', 'Stopped: the API kept returning 429 (rate limit).');
						} else {
							setStatus(d.message);
							schedule(d.seconds || 65);
						}
						break;

					case 'daily_limit':
					case 'fatal':
						finish('stop', d.message);
						break;

					case 'done':
						setBar();
						finish('finish', 'All items are updated. Nothing left to do.');
						break;

					default:
						finish('stop', 'Unexpected response from the server.');
				}
			}).catch(function (e) {
				netFails++;
				addLive('Request error: ' + e.message, 'err');
				if (netFails >= 3) {
					finish('stop', 'Stopped after repeated request errors.');
				} else if (running) {
					schedule(10);
				}
			});
		}

		btnStart.addEventListener('click', function () {
			btnStart.disabled = true;
			loadStats().then(function (d) {
				if (!d.has_key) {
					btnStart.disabled = false;
					addLive('No API key saved for ' + d.provider + '. Add it in the Settings tab.', 'err');
					setStatus('No API key saved.');
					return;
				}
				if (!d.fields.length) {
					btnStart.disabled = false;
					addLive('No fields are ticked in Settings > "What should the AI update?".', 'err');
					setStatus('Nothing to update: no fields ticked.');
					return;
				}
				if (d.remaining === 0) {
					btnStart.disabled = false;
					addLive('Nothing to update: every item is already marked as updated.', 'warn');
					setStatus('Nothing to update.');
					return;
				}
				excludes = [];
				okCount = 0;
				errCount = 0;
				skipCount = 0;
				rateLimitHits = 0;
				netFails = 0;
				startRemaining = d.remaining;
				setBar();
				setRunning(true);
				setStatus('Starting…');
				addLive('Run started: ' + d.remaining + ' items to update with ' + d.provider + ' (' + d.model + ').', 'ok');
				api('rmgs_event', { type: 'start', message: d.remaining + ' items queued (' + d.provider + ' / ' + d.model + ').' }).catch(function () {});
				step();
			}).catch(function (e) {
				btnStart.disabled = false;
				addLive('Could not start: ' + e.message, 'err');
			});
		});

		btnStop.addEventListener('click', function () {
			finish('stop', 'Stopped by you.');
		});

		btnTest.addEventListener('click', function () {
			btnTest.disabled = true;
			setStatus('Testing connection…');
			api('rmgs_test').then(function (d) {
				addLive(d.message, d.ok ? 'ok' : 'err');
				setStatus(d.message);
				loadStats().catch(function () {});
			}).catch(function (e) {
				addLive('Test failed: ' + e.message, 'err');
			}).then(function () {
				btnTest.disabled = false;
			});
		});

		window.addEventListener('beforeunload', function (ev) {
			if (running) {
				ev.preventDefault();
				ev.returnValue = '';
			}
		});

		loadStats().catch(function (e) { addLive('Could not load stats: ' + e.message, 'err'); });
	}

	/* ------------------------------------------------------------------ *
	 * LOGS TAB
	 * ------------------------------------------------------------------ */
	function initLogs() {
		var body = $('#rmgs-logs-body');
		if (!body) { return; }

		var page = 1;
		var pages = 1;
		var filter = $('#rmgs-filter');

		function row(r) {
			var tr = el('tr');
			tr.appendChild(el('td', '', r.time));

			var st = el('td');
			st.appendChild(el('span', 'rmgs-badge rmgs-' + r.status, r.status));
			tr.appendChild(st);

			var pt = el('td');
			if (r.post_id) {
				var a = el('a', '', '#' + r.post_id + ' ' + (r.post_title || ''));
				if (r.edit_url) { a.href = r.edit_url; a.target = '_blank'; a.rel = 'noopener'; }
				pt.appendChild(a);
			} else {
				pt.textContent = '—';
			}
			tr.appendChild(pt);

			var dt = el('td');
			dt.appendChild(el('div', '', r.message || ''));
			if (r.changes && r.changes.length) {
				var det = el('details', 'rmgs-details');
				det.appendChild(el('summary', '', 'View old / new values (' + r.changes.length + ')'));
				var box = el('div', 'rmgs-diff');
				r.changes.forEach(function (c) {
					box.appendChild(el('div', 'rmgs-diff-h', c.label));
					box.appendChild(el('div', 'rmgs-old', 'Old: ' + (c.old ? c.old : '(empty)')));
					box.appendChild(el('div', 'rmgs-new', 'New: ' + c.new));
				});
				det.appendChild(box);
				dt.appendChild(det);
			}
			tr.appendChild(dt);
			return tr;
		}

		function msgRow(text) {
			var tr = el('tr');
			var c = el('td', '', text);
			c.colSpan = 4;
			tr.appendChild(c);
			return tr;
		}

		function load() {
			body.innerHTML = '';
			body.appendChild(msgRow('Loading…'));

			api('rmgs_logs', { page: page, status: filter.value }).then(function (d) {
				body.innerHTML = '';
				pages = d.pages;
				page = d.page;
				if (!d.rows.length) { body.appendChild(msgRow('No history yet.')); }
				d.rows.forEach(function (r) { body.appendChild(row(r)); });
				$('#rmgs-count').textContent = d.total + ' entries';
				$('#rmgs-page').textContent = 'Page ' + page + ' of ' + pages;
				$('#rmgs-prev').disabled = page <= 1;
				$('#rmgs-next').disabled = page >= pages;
			}).catch(function (e) {
				body.innerHTML = '';
				body.appendChild(msgRow('Could not load logs: ' + e.message));
			});
		}

		$('#rmgs-prev').addEventListener('click', function () { if (page > 1) { page--; load(); } });
		$('#rmgs-next').addEventListener('click', function () { if (page < pages) { page++; load(); } });
		$('#rmgs-refresh').addEventListener('click', load);
		filter.addEventListener('change', function () { page = 1; load(); });
		$('#rmgs-clear').addEventListener('click', function () {
			if (!window.confirm('Delete the whole history? This cannot be undone.')) { return; }
			api('rmgs_clear_logs').then(function () { page = 1; load(); });
		});

		load();
	}

	/* ------------------------------------------------------------------ *
	 * RANK MATH META KEY TAB
	 * ------------------------------------------------------------------ */
	function initMetaKey() {
		var body = $('#rmgs-mk-body');
		if (!body) { return; }

		var msg = $('#rmgs-mk-msg');
		var rows = [];

		function say(t) { msg.textContent = t || ''; }

		function checked() {
			return $all('.rmgs-mk-cb').filter(function (c) { return c.checked && !c.disabled; }).map(function (c) { return c.value; });
		}

		function render() {
			body.innerHTML = '';
			if (!rows.length) {
				var tr0 = el('tr');
				var td0 = el('td', '', 'No post types found.');
				td0.colSpan = 6;
				tr0.appendChild(td0);
				body.appendChild(tr0);
				return;
			}

			rows.forEach(function (r) {
				var tr = el('tr');

				var c0 = el('th', 'check-column');
				c0.setAttribute('scope', 'row');
				var cb = el('input', 'rmgs-mk-cb');
				cb.type = 'checkbox';
				cb.value = r.slug;
				cb.disabled = r.present;
				c0.appendChild(cb);
				tr.appendChild(c0);

				var c1 = el('td');
				c1.appendChild(el('strong', '', r.label));
				c1.appendChild(document.createTextNode(' '));
				c1.appendChild(el('code', '', r.slug));
				tr.appendChild(c1);

				tr.appendChild(el('td', '', String(r.published)));
				tr.appendChild(el('td', '', String(r.flagged)));

				var c4 = el('td');
				if (r.present) {
					var parts = [];
					if (r.by_plugin) { parts.push('meta box from this plugin'); }
					if (r.by_acf) { parts.push('ACF field'); }
					c4.appendChild(el('span', 'rmgs-badge rmgs-success', 'Present'));
					c4.appendChild(document.createTextNode(' skipped (' + parts.join(' + ') + ')'));
				} else {
					c4.appendChild(el('span', 'rmgs-badge rmgs-error', 'Not present'));
				}
				tr.appendChild(c4);

				var c5 = el('td');
				if (!r.present) {
					var g = el('button', 'button', 'Generate');
					g.type = 'button';
					g.addEventListener('click', function () { generate([r.slug]); });
					c5.appendChild(g);
				} else if (r.by_plugin) {
					var rm = el('button', 'button-link rmgs-remove', 'Remove meta box');
					rm.type = 'button';
					rm.addEventListener('click', function () {
						if (window.confirm('Remove the meta box from "' + r.label + '"? Saved values stay in the database.')) {
							remove([r.slug]);
						}
					});
					c5.appendChild(rm);
				} else {
					c5.textContent = '—';
				}
				tr.appendChild(c5);

				body.appendChild(tr);
			});
		}

		function load() {
			say('Checking…');
			return api('rmgs_mk_status').then(function (d) {
				rows = d.rows;
				render();
				say('');
			}).catch(function (e) { say('Could not load: ' + e.message); });
		}

		function generate(types) {
			if (!types.length) { say('Tick at least one post type that is "Not present".'); return; }
			say('Generating…');
			api('rmgs_mk_generate', { types: types }).then(function (d) {
				rows = d.rows;
				render();
				var t = [];
				if (d.added.length) { t.push('Meta box created for: ' + d.added.join(', ') + '.'); }
				if (d.skipped.length) { t.push('Already present, skipped: ' + d.skipped.join(', ') + '.'); }
				say(t.join(' '));
			}).catch(function (e) { say('Failed: ' + e.message); });
		}

		function remove(types) {
			api('rmgs_mk_remove', { types: types }).then(function (d) {
				rows = d.rows;
				render();
				say('Meta box removed.');
			}).catch(function (e) { say('Failed: ' + e.message); });
		}

		$('#rmgs-mk-generate').addEventListener('click', function () { generate(checked()); });
		$('#rmgs-mk-refresh').addEventListener('click', load);
		$('#rmgs-mk-pick').addEventListener('click', function () {
			$all('.rmgs-mk-cb').forEach(function (c) { if (!c.disabled) { c.checked = true; } });
		});
		$('#rmgs-mk-all').addEventListener('change', function (ev) {
			$all('.rmgs-mk-cb').forEach(function (c) { if (!c.disabled) { c.checked = ev.target.checked; } });
		});

		load();
	}

	document.addEventListener('DOMContentLoaded', function () {
		initSettings();
		initRun();
		initLogs();
		initMetaKey();
	});
})();
