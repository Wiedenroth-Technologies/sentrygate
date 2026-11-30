/**
 * SentryGate login challenge – symbol choice, no third-party SDK.
 *
 * Auto-refresh uses relative expiresIn (server-reported remaining seconds) mapped
 * onto the client clock at receipt, a coarse interval (avoids long setTimeout
 * suspension), and visibility/pageshow/focus checks. Automatic refreshes are
 * rate-limited and stop after consecutive failures.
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

	var refreshing = false;
	var autoRefreshStopped = false;
	var consecutiveFailures = 0;
	var lastAutoRefreshAt = 0;
	var deadlinePerf = 0;
	var checkTimer = null;

	var CHECK_INTERVAL_MS = 45 * 1000;
	var REFRESH_WHEN_REMAINING_MS = 2 * 60 * 1000;
	var MIN_AUTO_REFRESH_GAP_MS = 60 * 1000;
	var MAX_CONSECUTIVE_FAILURES = 3;
	var VISIBILITY_REFRESH_MS = 8 * 60 * 1000;
	var lastHiddenAt = 0;

	if (!root || cfg.mode !== 'full' || !wrap) {
		return;
	}

	function nowPerf() {
		return typeof performance !== 'undefined' && typeof performance.now === 'function'
			? performance.now()
			: Date.now();
	}

	function setDeadlineFromExpiresIn(expiresIn) {
		var seconds = parseInt(expiresIn, 10);
		if (!(seconds > 0)) {
			deadlinePerf = 0;
			return;
		}
		deadlinePerf = nowPerf() + seconds * 1000;
		root.setAttribute('data-expires-in', String(seconds));
		cfg.expiresIn = seconds;
	}

	function remainingMs() {
		if (!deadlinePerf) {
			return 0;
		}
		return deadlinePerf - nowPerf();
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
		if (typeof data.expiresIn !== 'undefined') {
			setDeadlineFromExpiresIn(data.expiresIn);
		}
		if (loadedAtInput) {
			loadedAtInput.value = String(Math.floor(Date.now() / 1000));
		}
		if (data.html) {
			wrap.innerHTML = data.html;
			bindRefresh();
			markSelected();
		}
	}

	function canAutoRefresh() {
		if (autoRefreshStopped || refreshing || !cfg.ajaxUrl) {
			return false;
		}
		if (lastAutoRefreshAt && nowPerf() - lastAutoRefreshAt < MIN_AUTO_REFRESH_GAP_MS) {
			return false;
		}
		return true;
	}

	function refreshChallenge(options) {
		var opts = options || {};
		var isAuto = !!opts.auto;

		if (isAuto && !canAutoRefresh()) {
			return Promise.resolve(false);
		}
		if (refreshing || !cfg.ajaxUrl) {
			return Promise.resolve(false);
		}

		refreshing = true;
		if (isAuto) {
			lastAutoRefreshAt = nowPerf();
		}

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
					if (isAuto) {
						consecutiveFailures += 1;
						if (consecutiveFailures >= MAX_CONSECUTIVE_FAILURES) {
							autoRefreshStopped = true;
						}
					}
					return false;
				}
				consecutiveFailures = 0;
				autoRefreshStopped = false;
				applyChallenge(json.data);
				return true;
			})
			.catch(function () {
				refreshing = false;
				if (refreshBtn) {
					refreshBtn.disabled = false;
				}
				if (isAuto) {
					consecutiveFailures += 1;
					if (consecutiveFailures >= MAX_CONSECUTIVE_FAILURES) {
						autoRefreshStopped = true;
					}
				}
				return false;
			});
	}

	function maybeAutoRefreshNearExpiry() {
		if (autoRefreshStopped) {
			return;
		}
		var remaining = remainingMs();
		if (remaining > 0 && remaining <= REFRESH_WHEN_REMAINING_MS) {
			refreshChallenge({ auto: true });
		}
	}

	function bindRefresh() {
		var refreshBtn = document.getElementById('sentrygate-refresh');
		if (!refreshBtn || refreshBtn.getAttribute('data-sg-bound') === '1') {
			return;
		}
		refreshBtn.setAttribute('data-sg-bound', '1');
		refreshBtn.addEventListener('click', function () {
			refreshChallenge({ auto: false });
		});
	}

	function startCoarseChecks() {
		if (checkTimer) {
			clearInterval(checkTimer);
		}
		checkTimer = setInterval(maybeAutoRefreshNearExpiry, CHECK_INTERVAL_MS);
	}

	// Initial deadline from localized config or data attribute.
	setDeadlineFromExpiresIn(
		typeof cfg.expiresIn !== 'undefined'
			? cfg.expiresIn
			: root.getAttribute('data-expires-in')
	);

	wrap.addEventListener('change', markSelected);
	markSelected();
	bindRefresh();
	startCoarseChecks();
	maybeAutoRefreshNearExpiry();

	window.addEventListener('pageshow', function (event) {
		if (event.persisted) {
			refreshChallenge({ auto: true });
			return;
		}
		maybeAutoRefreshNearExpiry();
	});

	window.addEventListener('focus', function () {
		maybeAutoRefreshNearExpiry();
	});

	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'hidden') {
			lastHiddenAt = Date.now();
			return;
		}
		if (document.visibilityState === 'visible') {
			if (lastHiddenAt > 0 && Date.now() - lastHiddenAt >= VISIBILITY_REFRESH_MS) {
				refreshChallenge({ auto: true });
			} else {
				maybeAutoRefreshNearExpiry();
			}
			lastHiddenAt = 0;
		}
	});
})();
