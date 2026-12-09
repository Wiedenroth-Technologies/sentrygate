/**
 * Wiedenroth Admin Kit: Copy-Helfer, Notice-Inbox und Speichern-Leiste.
 * Platzhalter: SentryGateAdminUi, wiedenroth-technologies-sentrygate (werden beim Sync ersetzt).
 * Liest die plugin-spezifische Localize-Variable window.SentryGateAdminUi.
 */
(function () {
	'use strict';

	var cfg = window.SentryGateAdminUi || { slug: 'wiedenroth-technologies-sentrygate', i18n: {} };
	var ownNotice = cfg.slug + '-wt-notice';
	var screenClass = cfg.slug + '-wt-screen';
	var i18n = cfg.i18n || {};

	function isOwnScreen() {
		return !!(document.body && document.body.classList && document.body.classList.contains(screenClass));
	}

	document.addEventListener('click', function (event) {
		if (!isOwnScreen()) {
			return;
		}
		var target = event.target && event.target.closest ? event.target.closest('[data-wt-copy]') : null;
		if (!target) {
			return;
		}

		var copyAttr = target.getAttribute('data-wt-copy');
		var text = (copyAttr && copyAttr !== '') ? copyAttr.trim() : (target.textContent || '').trim();
		if (!text || !navigator.clipboard) {
			return;
		}

		navigator.clipboard.writeText(text).then(function () {
			target.setAttribute('data-copied', '1');
			window.setTimeout(function () {
				target.removeAttribute('data-copied');
			}, 1200);
		});
	});

	function bootInbox() {
		if (!isOwnScreen()) {
			return;
		}

		var inbox = document.querySelector('[data-wt-inbox]');
		var toggle = document.querySelector('[data-wt-inbox-toggle]');
		var panel = document.querySelector('[data-wt-inbox-panel]');
		var backdrop = document.querySelector('[data-wt-inbox-backdrop]');
		var openClass = cfg.slug + '-wt-inbox-open';
		if (!inbox || !toggle || !panel || !backdrop) {
			return;
		}

		function isCoreSettingsSaved(node) {
			if (!node || node.nodeType !== 1) {
				return false;
			}
			if (node.id === 'setting-error-settings_updated') {
				return true;
			}
			return !!(node.classList && node.classList.contains('settings-error') && node.id && node.id.indexOf('settings_updated') !== -1);
		}

		/**
		 * Core update nags and error notices must stay visible (WP.org guideline 11).
		 */
		function isProtectedCoreNotice(node) {
			if (!node || node.nodeType !== 1 || !node.classList) {
				return false;
			}
			if (node.classList.contains('update-nag') || node.id === 'update-nag') {
				return true;
			}
			if (node.classList.contains('notice-error') || node.classList.contains('error')) {
				return true;
			}
			if (node.classList.contains('update-message') || node.classList.contains('plugin-update-tr')) {
				return true;
			}
			return false;
		}

		function isForeignNotice(node) {
			if (!node || node.nodeType !== 1) {
				return false;
			}
			if (panel.contains(node) || node.closest('[data-wt-inbox]')) {
				return false;
			}
			if (node.classList.contains(ownNotice)) {
				return false;
			}
			if (isCoreSettingsSaved(node) || isProtectedCoreNotice(node)) {
				return false;
			}
			// Only non-error informational notices from other plugins/themes.
			return node.matches('div.notice:not(.notice-error):not(.update-nag), div.updated');
		}

		function collect() {
			if (!isOwnScreen()) {
				return;
			}
			var nodes = document.querySelectorAll('#wpbody-content div.notice, #wpbody-content div.updated');
			nodes.forEach(function (node) {
				if (isProtectedCoreNotice(node)) {
					return;
				}
				if (isCoreSettingsSaved(node)) {
					if (node.parentNode) {
						node.parentNode.removeChild(node);
					}
					return;
				}
				if (isForeignNotice(node)) {
					panel.appendChild(node);
				}
			});
			update();
		}

		function update() {
			var count = panel.querySelectorAll('div.notice, div.updated, div.error').length;
			var label = toggle.querySelector('[data-wt-inbox-label]');
			if (count < 1) {
				toggle.hidden = true;
				panel.hidden = true;
				backdrop.hidden = true;
				toggle.setAttribute('aria-expanded', 'false');
				document.body.classList.remove(openClass);
				return;
			}

			toggle.hidden = false;
			if (label) {
				label.textContent = count === 1
					? (i18n.noticeOne || '1 message')
					: (i18n.noticeMany || '%d messages').replace('%d', String(count));
			}
		}

		function close() {
			panel.hidden = true;
			backdrop.hidden = true;
			toggle.setAttribute('aria-expanded', 'false');
			document.body.classList.remove(openClass);
		}

		function open() {
			panel.hidden = false;
			backdrop.hidden = false;
			toggle.setAttribute('aria-expanded', 'true');
			document.body.classList.add(openClass);
		}

		toggle.addEventListener('click', function (event) {
			event.preventDefault();
			if (panel.hidden) {
				open();
			} else {
				close();
			}
		});

		backdrop.addEventListener('click', close);

		document.addEventListener('click', function (event) {
			if (!panel.hidden && !inbox.contains(event.target)) {
				close();
			}
		});

		document.addEventListener('keydown', function (event) {
			if (event.key === 'Escape' && !panel.hidden) {
				close();
			}
		});

		collect();
		window.setTimeout(collect, 0);
		window.setTimeout(collect, 80);
		if (window.jQuery) {
			window.jQuery(collect);
		}
	}

	/**
	 * Speichern-Leiste.
	 *
	 * Entscheidung bei mehreren Formularen:
	 * Eine Leiste speichert alle Formulare mit data-wt-save im aktuellen App-Root
	 * nacheinander (gleiche Reihenfolge wie im DOM). So bleibt genau ein Button
	 * pro Tab. Formulare ohne data-wt-save bleiben unberührt (z. B. Suche/Filter).
	 *
	 * data-wt-reload-on-save="1" am Formular: nach Erfolg gezielt neu laden
	 * (z. B. Modul-Schalter, die Navigation ändern).
	 */
	function bootSaveBar() {
		if (!isOwnScreen()) {
			return;
		}

		var bar = document.querySelector('[data-wt-savebar]');
		if (!bar || !window.fetch || !window.FormData) {
			return;
		}

		var btn = bar.querySelector('[data-wt-savebar-submit]');
		var statusEl = bar.querySelector('[data-wt-savebar-status]');
		var labelEl = btn ? btn.querySelector('[data-wt-savebar-label]') : null;
		if (!btn || !labelEl) {
			return;
		}

		var app = bar.closest('[class*="-wt-app"]') || document;
		var defaultLabel = labelEl.textContent;
		var dirty = false;
		var saving = false;
		var baselines = new Map();

		document.body.classList.add(cfg.slug + '-wt-has-savebar');

		function forms() {
			return Array.prototype.slice.call(app.querySelectorAll('form[data-wt-save]'));
		}

		function serializeForm(form) {
			var data = new FormData(form);
			var pairs = [];
			data.forEach(function (value, key) {
				pairs.push(key + '=' + String(value));
			});
			pairs.sort();
			return pairs.join('&');
		}

		function captureBaselines() {
			baselines.clear();
			forms().forEach(function (form) {
				baselines.set(form, serializeForm(form));
			});
		}

		function anyDirty() {
			var list = forms();
			if (!list.length) {
				return false;
			}
			return list.some(function (form) {
				return baselines.get(form) !== serializeForm(form);
			});
		}

		function setStatus(text, tone) {
			if (!statusEl) {
				return;
			}
			statusEl.textContent = text || '';
			if (tone) {
				statusEl.setAttribute('data-tone', tone);
			} else {
				statusEl.removeAttribute('data-tone');
			}
		}

		function setBusy(isBusy) {
			saving = isBusy;
			btn.classList.toggle('is-loading', isBusy);
			btn.setAttribute('aria-busy', isBusy ? 'true' : 'false');
			syncEnabled();
		}

		function syncEnabled() {
			var enable = dirty && !saving;
			btn.disabled = !enable;
		}

		function markDirty() {
			dirty = anyDirty();
			syncEnabled();
			if (dirty) {
				setStatus('', '');
				labelEl.textContent = defaultLabel;
			}
		}

		function onBeforeUnload(event) {
			if (!dirty || saving) {
				return;
			}
			event.preventDefault();
			event.returnValue = '';
		}

		function responseHasError(html) {
			if (!html) {
				return false;
			}
			return /class=["'][^"']*\b(notice-error|error)\b/i.test(html) &&
				!/settings[_-]updated/i.test(html);
		}

		function shouldReload(formList) {
			return formList.some(function (form) {
				return form.getAttribute('data-wt-reload-on-save') === '1';
			});
		}

		function submitOne(form) {
			var action = form.getAttribute('action') || window.location.href;
			var method = (form.getAttribute('method') || 'post').toUpperCase();
			var body = new FormData(form);

			return fetch(action, {
				method: method,
				body: body,
				credentials: 'same-origin',
				redirect: 'follow',
				headers: {
					'X-Requested-With': 'XMLHttpRequest',
					'Accept': 'text/html,application/json'
				}
			}).then(function (res) {
				return res.text().then(function (text) {
					return { ok: res.ok, status: res.status, text: text };
				});
			});
		}

		function onSave(event) {
			event.preventDefault();
			if (saving || !dirty) {
				return;
			}

			var list = forms();
			if (!list.length) {
				setStatus(i18n.saveNoForm || 'No form found.', 'error');
				return;
			}

			setBusy(true);
			setStatus(i18n.saving || 'Saving…', '');

			var chain = Promise.resolve();
			var failed = null;

			list.forEach(function (form) {
				chain = chain.then(function () {
					if (failed) {
						return;
					}
					return submitOne(form).then(function (result) {
						if (!result.ok || responseHasError(result.text)) {
							failed = result;
						}
					});
				});
			});

			chain.then(function () {
				setBusy(false);
				if (failed) {
					setStatus(i18n.saveError || 'Could not save.', 'error');
					return;
				}

				dirty = false;
				captureBaselines();
				syncEnabled();
				labelEl.textContent = i18n.saved || 'Saved';
				setStatus(i18n.saved || 'Saved', 'ok');

				window.setTimeout(function () {
					if (!dirty) {
						labelEl.textContent = defaultLabel;
						setStatus('', '');
					}
				}, 1800);

				if (shouldReload(list)) {
					window.setTimeout(function () {
						window.location.reload();
					}, 400);
				}
			}).catch(function () {
				setBusy(false);
				setStatus(i18n.saveError || 'Could not save.', 'error');
				// Fallback: klassischer Submit des ersten Formulars.
				if (list[0] && typeof list[0].submit === 'function') {
					list[0].submit();
				}
			});
		}

		captureBaselines();
		dirty = false;
		syncEnabled();

		app.addEventListener('input', markDirty, true);
		app.addEventListener('change', markDirty, true);
		btn.addEventListener('click', onSave);
		window.addEventListener('beforeunload', onBeforeUnload);
	}

	function boot() {
		if (!isOwnScreen()) {
			return;
		}
		bootInbox();
		bootSaveBar();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
