/**
 * SentryGate login challenge – symbol choice, no third-party SDK.
 *
 * Auto-refreshes on bfcache restore, after long tab hide, and before token expiry.
 */
(function () {
	'use strict';

	if (typeof SentryGateChallenge === 'undefined') {
		return;
	}

	var cfg = SentryGateChallenge;
	var root = document.getElementById('sentrygate-challenge');
	var tokenInput = document.getElementById('sentrygate_challenge_token');
	var loadedAtInput = document.getElementById('sentrygate_loaded_at');
	var wrap = document.getElementById('sentrygate-choice-wrap');
	var refreshTimer = null;
	var lastHiddenAt = 0;
	var refreshing = false;
	var VISIBILITY_REFRESH_MS = 8 * 60 * 1000;
	var EXPIRY_BUFFER_MS = 60 * 1000;

	if (!root || cfg.mode !== 'full' || !wrap) {
		return;
	}

	function currentExpiresAt() {
		var fromCfg = parseInt(cfg.expiresAt, 10);
		if (fromCfg > 0) {
			return fromCfg;
		}
		var attr = parseInt(root.getAttribute('data-expires-at') || '0', 10);
		return attr > 0 ? attr : 0;
	}

	function markSelected() {
		var items = wrap.querySelectorAll('.sentrygate-choice__item');
		items.forEach(function (item) {
			var input = item.querySelector('input');
			item.classList.toggle('is-selected', !!(input && input.checked));
		});
	}

	function applyChallenge(data) {
		if (!data) {
			return;
		}
		if (tokenInput && data.token) {
			tokenInput.value = data.token;
			cfg.token = data.token;
		}
		if (data.expiresAt) {
			cfg.expiresAt = data.expiresAt;
			root.setAttribute('data-expires-at', String(data.expiresAt));
		}
		if (loadedAtInput) {
			loadedAtInput.value = String(Math.floor(Date.now() / 1000));
		}
		if (data.html) {
			wrap.innerHTML = data.html;
			bindRefresh();
			markSelected();
		}
		scheduleExpiryRefresh();
	}

	function refreshChallenge() {
		if (refreshing || !cfg.ajaxUrl) {
			return Promise.resolve(false);
		}

		refreshing = true;
		var refreshBtn = document.getElementById('sentrygate-refresh');
		if (refreshBtn) {
			refreshBtn.disabled = true;
		}

		var body = new FormData();
		body.append('action', 'sentrygate_new_challenge');

		return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body, cache: 'no-store' })
			.then(function (r) {
				return r.json();
			})
			.then(function (json) {
				refreshing = false;
				if (!json || !json.success || !json.data) {
					if (refreshBtn) {
						refreshBtn.disabled = false;
					}
					return false;
				}
				applyChallenge(json.data);
				return true;
			})
			.catch(function () {
				refreshing = false;
				if (refreshBtn) {
					refreshBtn.disabled = false;
				}
				return false;
			});
	}

	function bindRefresh() {
		var refreshBtn = document.getElementById('sentrygate-refresh');
		if (!refreshBtn || refreshBtn.getAttribute('data-sg-bound') === '1') {
			return;
		}
		refreshBtn.setAttribute('data-sg-bound', '1');
		refreshBtn.addEventListener('click', function () {
			refreshChallenge();
		});
	}

	function scheduleExpiryRefresh() {
		if (refreshTimer) {
			clearTimeout(refreshTimer);
			refreshTimer = null;
		}

		var exp = currentExpiresAt();
		if (!exp) {
			return;
		}

		var msUntil = exp * 1000 - Date.now() - EXPIRY_BUFFER_MS;
		if (msUntil < 0) {
			msUntil = 0;
		}

		refreshTimer = setTimeout(function () {
			refreshChallenge();
		}, msUntil);
	}

	wrap.addEventListener('change', markSelected);
	markSelected();
	bindRefresh();
	scheduleExpiryRefresh();

	window.addEventListener('pageshow', function (event) {
		if (event.persisted) {
			refreshChallenge();
		}
	});

	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'hidden') {
			lastHiddenAt = Date.now();
			return;
		}
		if (document.visibilityState === 'visible' && lastHiddenAt > 0) {
			if (Date.now() - lastHiddenAt >= VISIBILITY_REFRESH_MS) {
				refreshChallenge();
			}
			lastHiddenAt = 0;
		}
	});
})();
