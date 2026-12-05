/**
 * Quiet Admin for WP — Dependency-Free Global Admin Script (~2 KB, no jQuery)
 * Only enqueued on non-hub admin screens when Dismissal Sync or Aggressive Capture is enabled.
 */
(function () {
	'use strict';

	function postForm(url, params) {
		var body = new URLSearchParams(params);
		return fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (r) {
			return r.ok ? r.json() : null;
		}).catch(function () {
			return null;
		});
	}

	function onReady() {
		var cfg = window.wpQuietAdminGlobal;
		if (!cfg) {
			return;
		}

		// 0. Quick-dismiss individual notice previews directly from the Admin Bar dropdown
		document.addEventListener('click', function (e) {
			var xBtn = e.target && e.target.closest ? e.target.closest('.qa-bar-dismiss-x') : null;
			if (!xBtn) {
				return;
			}
			e.preventDefault();
			e.stopPropagation();

			var noticeId = xBtn.getAttribute('data-notice-id');
			if (!noticeId) {
				return;
			}

			var row = xBtn.closest('li');
			if (row) {
				row.style.opacity = '0.4';
			}

			postForm(cfg.ajaxUrl, {
				action: 'wp_quiet_admin_dismiss',
				nonce: cfg.nonce,
				notice_id: noticeId
			}).then(function (res) {
				if (res && res.success && res.data && res.data.counts) {
					if (row && row.parentNode) {
						row.parentNode.removeChild(row);
					}
					var counts = res.data.counts;
					var total = counts.total || 0;
					var pill = document.querySelector('#wp-admin-bar-wp-quiet-admin .qa-pill-native');
					if (pill) {
						pill.textContent = total;
						pill.classList.remove('qa-pill-high', 'qa-pill-medium', 'qa-pill-core', 'qa-pill-low', 'has-notices', 'is-zero');
						if (total > 0) {
							pill.classList.add('has-notices');
							if ((counts.high || 0) > 0) pill.classList.add('qa-pill-high');
							else if ((counts.medium || 0) > 0) pill.classList.add('qa-pill-medium');
							else if ((counts.wordpress || 0) > 0) pill.classList.add('qa-pill-core');
							else pill.classList.add('qa-pill-low');
						} else {
							pill.classList.add('is-zero');
						}
					}
					var subAll = document.querySelector('#wp-admin-bar-wp-quiet-admin-all .qa-sub-count');
					if (subAll) subAll.textContent = total;
				} else if (row) {
					row.style.opacity = '';
				}
			});
		});

		// 1. Synchronize dismissals from passed-through notices
		if (cfg.syncDismissals) {
			document.addEventListener('click', function (e) {
				var btn = e.target && e.target.closest ? e.target.closest('.notice-dismiss, [data-dismiss="notice"], button.close') : null;
				if (!btn) {
					return;
				}
				var notice = btn.closest('[data-qa-notice-id]');
				if (!notice) {
					return;
				}
				var noticeId = notice.getAttribute('data-qa-notice-id');
				if (noticeId) {
					postForm(cfg.ajaxUrl, {
						action: 'wp_quiet_admin_dismiss',
						nonce: cfg.nonce,
						notice_id: noticeId
					});
				}
			});
		}

		// 2. Optional Module: Aggressive Capture (SPA review prompts + late DOM notices)
		if (cfg.aggressiveCapture) {
			initSpaSuppression();
			initLateSweep(cfg);
		}
	}

	function initSpaSuppression() {
		var sel = '.cff-review-notice,.cff_review_notice,.cff_review_notice_step_1,.sbi-review-notice,.sbi_review_notice,.sb-review-notice,.cff-notice-alert,.wpforms-admin-notice,.wpforms-dash-widget-upgrade-overlay,.monsterinsights-notice,.monsterinsights-upsell-overlay,.aioseo-notice,.sb-fs-notice';
		function hideAll(root) {
			var els = (root || document).querySelectorAll(sel);
			for (var i = 0; i < els.length; i++) {
				els[i].style.display = 'none';
			}
		}
		hideAll(document);
		var app = document.querySelector('#cff-admin-app, #sbi-admin-app, #sb-admin-app');
		if (app && window.MutationObserver) {
			new MutationObserver(function () { hideAll(app); }).observe(app, { childList: true, subtree: true });
		}
	}

	function initLateSweep(cfg) {
		var body = document.getElementById('wpbody-content');
		if (!body || document.querySelector('.wp-quiet-admin-wrap')) {
			return;
		}
		var sel = [
			'.notice:not(.inline):not(.hidden):not(#message):not([id^="setting-error-"]):not([data-qa-notice-id]):not([data-qa-captured])',
			'.update-nag:not(.hidden):not([data-qa-notice-id]):not([data-qa-captured])',
			'.updated:not(.inline):not(.hidden):not(#message):not([id^="setting-error-"]):not([data-qa-notice-id]):not([data-qa-captured])',
			'.error:not(.inline):not(.hidden):not(#message):not([id^="setting-error-"]):not([data-qa-notice-id]):not([data-qa-captured])'
		].join(',');

		function capture(el) {
			if (!el || el.getAttribute('data-qa-captured') || el.getAttribute('data-qa-notice-id')) {
				return;
			}
			if (el.id === 'message' || (el.id && el.id.indexOf('setting-error-') === 0)) {
				return;
			}
			// Structural guard: never sweep WordPress screen/form notices (Application Passwords, Profile, Site Health, etc.)
			if (
				el.hasAttribute('data-qa-ignore') ||
				el.getAttribute('role') === 'status' ||
				(el.classList && el.classList.contains('new-application-password-notice')) ||
				el.closest('#screen-meta, #contextual-help-wrap, .wp-quiet-admin-wrap, .block-editor, .components-notice, form, table, noscript, .postbox, #application-passwords-section, .health-check-body, .site-health') ||
				el.querySelector('input, textarea, select')
			) {
				return;
			}
			if ((el.textContent || '').trim().length < 5) {
				return;
			}

			var rawHtml = el.outerHTML;
			el.setAttribute('data-qa-captured', '1');
			var prev = el.style.display;
			el.style.display = 'none';

			postForm(cfg.ajaxUrl, {
				action: 'wp_quiet_admin_capture_dom_notice',
				nonce: cfg.nonce,
				html: rawHtml,
				page_url: window.location.pathname + window.location.search
			}).then(function (res) {
				if (res && res.success && res.data) {
					if (res.data.notice_id) {
						el.setAttribute('data-qa-notice-id', res.data.notice_id);
					}
					if (!res.data.should_hide) {
						el.style.display = prev || '';
					}
				} else {
					el.style.display = prev || '';
				}
			});
		}

		function sweep() {
			var nodes = body.querySelectorAll(sel);
			for (var i = 0; i < nodes.length; i++) {
				capture(nodes[i]);
			}
		}

		sweep();
		setTimeout(sweep, 800);
		if (window.MutationObserver) {
			var timer = null;
			new MutationObserver(function () {
				clearTimeout(timer);
				timer = setTimeout(sweep, 250);
			}).observe(body, { childList: true, subtree: true });
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', onReady);
	} else {
		onReady();
	}
})();
