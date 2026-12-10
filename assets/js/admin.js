/**
 * WP Quiet Admin JavaScript
 */
(function ($) {
	'use strict';

	$(document).ready(function () {
		// Only run hub page logic if on the Quiet Admin hub screen
		if (typeof wpQuietAdminData !== 'undefined' && !wpQuietAdminData.isHubPage && $('.wp-quiet-admin-wrap').length === 0) {
			return;
		}

		// Prevent WordPress common.js from moving notices inside our cards
		$('.qa-raw-notice-wrapper').find('div.updated, div.error, div.notice').addClass('inline');

		initDismissNotice();
		initDismissTab();
		initQuickFilters();
		initSettingsCheckboxes();
		initPluginTableFilter();
		initAllSubfilters();
		initSnooze();
		initUnsnooze();
		initUndoToast();
		initRestoreNotice();
		initPurgeHistory();
		initBulkActions();
		initWakeAll();
		syncAdminBarCountOnLoad();
	});

	/**
	 * Keep the Admin Bar & sidebar badge in sync with the rendered Hub count on load
	 * (notices captured during admin_notices on the Hub page fire after admin_bar_menu).
	 */
	function syncAdminBarCountOnLoad() {
		var $tabBadge = $('.qa-tab-all .qa-tab-badge');
		if (!$tabBadge.length) {
			return;
		}
		var totalCount = parseInt($tabBadge.text(), 10);
		if (isNaN(totalCount) || totalCount < 0) {
			return;
		}
		var $nativePill = $('#wp-admin-bar-wp-quiet-admin .qa-pill-native');
		if ($nativePill.length) {
			$nativePill.text(totalCount)
				.toggleClass('has-notices', totalCount > 0)
				.toggleClass('is-zero', totalCount === 0);

			if (totalCount > 0) {
				var $subBar = $('.qa-all-subsubsub');
				if ($subBar.length) {
					var highCount = parseInt(($subBar.find('[data-filter="high"] .count').text() || '').replace(/\D+/g, ''), 10) || 0;
					var medCount  = parseInt(($subBar.find('[data-filter="medium"] .count').text() || '').replace(/\D+/g, ''), 10) || 0;
					var coreCount = parseInt(($subBar.find('[data-filter="wordpress"] .count').text() || '').replace(/\D+/g, ''), 10) || 0;
					$nativePill.removeClass('qa-pill-high qa-pill-medium qa-pill-core qa-pill-low');
					if (highCount > 0) {
						$nativePill.addClass('qa-pill-high');
					} else if (medCount > 0) {
						$nativePill.addClass('qa-pill-medium');
					} else if (coreCount > 0) {
						$nativePill.addClass('qa-pill-core');
					} else {
						$nativePill.addClass('qa-pill-low');
					}
				}
			} else {
				$nativePill.removeClass('qa-pill-high qa-pill-medium qa-pill-core qa-pill-low');
			}
		}
		$('#wp-admin-bar-wp-quiet-admin-all .qa-sub-count').text(totalCount);
		var $nativeSideBubble = $('#adminmenu a[href*="wp-quiet-admin"] .update-plugins');
		if ($nativeSideBubble.length) {
			$nativeSideBubble.find('.plugin-count').text(totalCount);
			$nativeSideBubble.toggle(totalCount > 0);
		}
	}

	var lastDismissedItem = null;
	var undoToastTimer    = null;

	/**
	 * Handle single notice dismissal via AJAX.
	 */
	function initDismissNotice() {
		// Delegate clicks on native notice-dismiss 'X' buttons to the card's dismiss handler
		$(document).on('click', '.qa-raw-notice-wrapper .notice-dismiss', function (e) {
			e.preventDefault();
			var $card = $(this).closest('.qa-notice-card');
			$card.find('.qa-btn-dismiss').trigger('click');
		});

		$(document).on('click', '.qa-bar-dismiss-x', function (e) {
			e.preventDefault();
			e.stopPropagation();

			var $x = $(this);
			var noticeId = $x.data('notice-id');
			if (!noticeId) {
				return;
			}

			var $li = $x.closest('li');
			$li.css('opacity', 0.4);

			$.post(
				wpQuietAdminData.ajaxUrl,
				{
					action: 'wp_quiet_admin_dismiss',
					notice_id: noticeId,
					nonce: wpQuietAdminData.nonce,
				},
				function (response) {
					if (response && response.success) {
						$li.remove();
						$('.qa-notice-card[data-notice-id="' + noticeId + '"]').slideUp(200, function () {
							$(this).remove();
							checkEmptyState();
						});
						updateBadgeCounters(response.data.counts);
					} else {
						$li.css('opacity', '');
					}
				}
			);
		});

		$(document).on('click', '.qa-btn-dismiss', function (e) {
			e.preventDefault();

			var $btn = $(this);
			var $card = $btn.closest('.qa-notice-card');
			var noticeId = $card.data('notice-id');

			if (!noticeId) {
				return;
			}

			$card.addClass('is-dismissing');

			$.post(
				wpQuietAdminData.ajaxUrl,
				{
					action: 'wp_quiet_admin_dismiss',
					notice_id: noticeId,
					nonce: wpQuietAdminData.nonce,
				},
				function (response) {
					if (response && response.success) {
						var $cardClone = $card.clone(true);
						var $parentGrid = $card.parent();
						var $group = $card.closest('.qa-plugin-group');
						var $groupClone = ($group.length && $group.find('.qa-notice-card').length === 1) ? $group.clone(true) : null;

						$card.slideUp(250, function () {
							$(this).remove();
							updateBadgeCounters(response.data.counts);
							checkEmptyState();
							showUndoToast(noticeId, $cardClone, $parentGrid, null, null, $groupClone);
						});
					} else {
						$card.removeClass('is-dismissing');
						alert((response.data && response.data.message) || 'Error dismissing notice.');
					}
				}
			).fail(function () {
				$card.removeClass('is-dismissing');
			});
		});
	}

	/**
	 * Handle Dismiss All for a specific tab.
	 */
	function initDismissTab() {
		$(document).on('click', '.qa-btn-dismiss-tab', function (e) {
			e.preventDefault();
			var $btn = $(this);
			var tab = $btn.data('tab');

			if (!tab) return;

			var tabNames = {
				non_critical: 'non-critical notices (Critical alerts will remain untouched)',
				wordpress: 'WordPress Core notices',
				high: 'Critical notices',
				medium: 'Warnings & Updates',
				muted: 'Reviews & Promos'
			};
			var label = tabNames[tab] || 'notices in this tab';

			$btn.prop('disabled', true);
			var $cards = (tab === 'non_critical')
				? $('.qa-notices-grid .qa-notice-card').not('.qa-card-high, [data-all-group="high"]')
				: $('.qa-notices-grid .qa-notice-card');
			var $cardsClone = $cards.clone(true);
			var $parentGrid = $('.qa-notices-grid');

			$.post(
				wpQuietAdminData.ajaxUrl,
				{
					action: 'wp_quiet_admin_dismiss_tab',
					tab: tab,
					nonce: wpQuietAdminData.nonce,
				},
				function (response) {
					if (response && response.success) {
						$cards.slideUp(250, function () {
							$(this).remove();
							checkEmptyState();
						});
						updateBadgeCounters(response.data.counts);
						showUndoToast(null, $cardsClone, $parentGrid, 'All ' + label + ' dismissed.', response.data.dismissed_ids);
					} else {
						$btn.prop('disabled', false);
						alert((response.data && response.data.message) || 'Error dismissing notices.');
					}
				}
			).fail(function () {
				$btn.prop('disabled', false);
			});
		});

		// Per-plugin Dismiss All (inside expanded plugin box footer only)
		$(document).on('click', '.qa-btn-dismiss-plugin', function (e) {
			e.preventDefault();
			var $btn = $(this);
			var $group = $btn.closest('.qa-plugin-group');
			var $cards = $group.find('.qa-notice-card:visible');
			var ids = [];
			$cards.each(function () {
				var nid = $(this).data('notice-id');
				if (nid) ids.push(nid);
			});
			if (!ids.length) return;

			var pluginName = $group.find('.qa-plugin-group-title strong').first().text().trim() || 'this plugin';
			$btn.prop('disabled', true).text('Dismissing...');

			var $groupClone = $group.clone(true);
			var $parentGrid = $('.qa-notices-grid');

			$.post(
				wpQuietAdminData.ajaxUrl,
				{
					action: 'wp_quiet_admin_bulk_dismiss',
					notice_ids: ids,
					nonce: wpQuietAdminData.nonce,
				},
				function (response) {
					if (response && response.success) {
						$cards.slideUp(200, function () {
							$(this).remove();
							checkEmptyState();
						});
						updateBadgeCounters(response.data.counts);
						showUndoToast(
							null,
							$groupClone,
							$parentGrid,
							'Dismissed ' + ids.length + ' notices from ' + pluginName + '.',
							response.data.dismissed_ids || ids
						);
					} else {
						$btn.prop('disabled', false).text('Dismiss All (' + ids.length + ')');
						alert((response.data && response.data.message) || 'Error dismissing notices.');
					}
				}
			).fail(function () {
				$btn.prop('disabled', false).text('Dismiss All (' + ids.length + ')');
			});
		});
	}

	/**
	 * Handle quick Whitelist / Blacklist actions on notice cards.
	 */
	function initQuickFilters() {
		// Show in Admin / Pass-Through Toggle
		$(document).on('click', '.qa-btn-whitelist', function (e) {
			e.preventDefault();
			e.stopPropagation();
			var $btn = $(this);
			var $container = $btn.closest('.qa-plugin-group, .qa-notice-card');
			var slug = $container.data('plugin-slug');

			if (!slug) return;

			var isCurrentlyActive = $btn.hasClass('is-active');
			var action = isCurrentlyActive ? 'normal' : 'whitelist';

			$btn.prop('disabled', true).text('Updating...');

			$.post(
				wpQuietAdminData.ajaxUrl,
				{
					action: 'wp_quiet_admin_toggle_plugin',
					plugin_slug: slug,
					plugin_action: action,
					nonce: wpQuietAdminData.nonce,
				},
				function (response) {
					$btn.prop('disabled', false);
					if (response && response.success) {
						if (isCurrentlyActive) {
							$btn.removeClass('is-active').text('Show in Admin');
						} else {
							$btn.addClass('is-active').text('Showing in Admin');
						}
					} else {
						$btn.text(isCurrentlyActive ? 'Showing in Admin' : 'Show in Admin');
						alert((response.data && response.data.message) || 'Error updating rule.');
					}
				}
			);
		});

		// Mute Non-Critical Plugin Notices
		$(document).on('click', '.qa-btn-blacklist', function (e) {
			e.preventDefault();
			e.stopPropagation();
			var $btn = $(this);
			var $container = $btn.closest('.qa-plugin-group, .qa-notice-card');
			var slug = $container.data('plugin-slug');

			if (!slug) return;

			$btn.prop('disabled', true).text('Muting...');

			$.post(
				wpQuietAdminData.ajaxUrl,
				{
					action: 'wp_quiet_admin_toggle_plugin',
					plugin_slug: slug,
					plugin_action: 'blacklist',
					nonce: wpQuietAdminData.nonce,
				},
				function (response) {
					if (response && response.success) {
						// Fade out and remove all non-critical cards for this plugin (Critical alerts remain visible)
						var $targets = $('.qa-notice-card[data-plugin-slug="' + slug + '"]').not('.qa-card-high, [data-all-group="high"]');
						if ($targets.length) {
							$targets.slideUp(200, function () {
								$(this).remove();
								syncPluginGroups();
								checkEmptyState();
							});
						} else {
							$btn.prop('disabled', false).text('Muted (Critical Only)');
						}
						if (response.data && response.data.counts) {
							updateBadgeCounters(response.data.counts);
						}
					} else {
						$btn.prop('disabled', false).text('Mute Non-Critical');
					}
				}
			);
		});
	}

	/**
	 * Interactive 3-State Segmented Control for plugin notice rules.
	 */
	function initSettingsCheckboxes() {
		$(document).on('click', '.qa-segment', function () {
			var $label = $(this);
			var $control = $label.closest('.qa-segmented-control');
			$control.find('.qa-segment').removeClass('is-active');
			$label.addClass('is-active');
			$label.find('input[type="radio"]').prop('checked', true).trigger('change');
		});

		$(document).on('change', '.qa-segment input[type="radio"]', function () {
			var $label = $(this).closest('.qa-segment');
			var $control = $label.closest('.qa-segmented-control');
			$control.find('.qa-segment').removeClass('is-active');
			$label.addClass('is-active');
		});
	}

	/**
	 * Client-side instant filter for the Per-Plugin Notice Rules table.
	 */
	function initPluginTableFilter() {
		$(document).on('input search', '#qa-plugin-filter', function () {
			var query = ($(this).val() || '').toLowerCase().trim();
			$('.qa-plugins-table tbody tr').each(function () {
				var $row = $(this);
				if ($row.find('td[colspan]').length) {
					return;
				}
				var text = $row.text().toLowerCase();
				$row.toggle(!query || text.indexOf(query) !== -1);
			});
		});
	}

	/**
	 * Interactive native .subsubsub filter links inside the default 1-tab Notices view.
	 */
	function initAllSubfilters() {
		$(document).on('click', '.qa-all-filter-link', function (e) {
			e.preventDefault();
			var $link = $(this);
			var filter = $link.data('filter');

			$('.qa-all-filter-link').removeClass('current');
			$link.addClass('current');

			if (filter === 'all') {
				$('.qa-plugin-group').show();
				$('.qa-notices-grid .qa-notice-card').show();
			} else {
				$('.qa-notices-grid .qa-notice-card').hide();
				$('.qa-notices-grid .qa-notice-card[data-all-group="' + filter + '"]').show();
				$('.qa-plugin-group').each(function () {
					var $group = $(this);
					var hasVisible = $group.find('.qa-notice-card[data-all-group="' + filter + '"]').length > 0;
					$group.toggle(hasVisible);
				});
			}
		});
	}

	/**
	 * Handle Snooze notice actions.
	 */
	function initSnooze() {
		// Toggle dropdown menu
		$(document).on('click', '.qa-btn-snooze-toggle', function (e) {
			e.preventDefault();
			e.stopPropagation();
			var $wrap = $(this).closest('.qa-snooze-wrap');
			$('.qa-snooze-wrap').not($wrap).removeClass('is-open');
			$wrap.toggleClass('is-open');
		});

		// Close dropdown when clicking outside
		$(document).on('click', function (e) {
			if (!$(e.target).closest('.qa-snooze-wrap').length) {
				$('.qa-snooze-wrap').removeClass('is-open');
			}
		});

		// Preset options click (Tomorrow, 1 Week, 1 Month)
		$(document).on('click', '.qa-snooze-item', function (e) {
			e.preventDefault();
			var $item = $(this);
			var duration = $item.data('duration');
			var $card = $item.closest('.qa-notice-card');
			var noticeId = $card.data('notice-id');

			executeSnooze($card, noticeId, duration, '');
		});

		// Custom date pick
		$(document).on('click', '.qa-btn-snooze-custom', function (e) {
			e.preventDefault();
			var $btn = $(this);
			var $panel = $btn.closest('.qa-snooze-custom-panel');
			var $picker = $panel.find('.qa-snooze-date-picker');
			var customDate = $picker.val();
			var $card = $btn.closest('.qa-notice-card');
			var noticeId = $card.data('notice-id');

			if (!customDate) {
				$picker.css('border-color', '#d63638').focus().one('input change', function () {
					$(this).css('border-color', '');
				});
				return;
			}

			executeSnooze($card, noticeId, 'custom', customDate);
		});
	}

	function executeSnooze($card, noticeId, duration, customDate) {
		if (!noticeId) return;

		$card.addClass('is-dismissing');
		$('.qa-snooze-wrap').removeClass('is-open');

		$.post(
			wpQuietAdminData.ajaxUrl,
			{
				action: 'wp_quiet_admin_snooze',
				notice_id: noticeId,
				duration: duration,
				custom_date: customDate,
				nonce: wpQuietAdminData.nonce,
			},
			function (response) {
				if (response && response.success) {
					var $cardClone = $card.clone(true);
					var $parentGrid = $card.parent();
					var $group = $card.closest('.qa-plugin-group');
					var $groupClone = ($group.length && $group.find('.qa-notice-card').length === 1) ? $group.clone(true) : null;

					$card.slideUp(250, function () {
						$(this).remove();
						updateBadgeCounters(response.data.counts);
						checkEmptyState();
						showUndoToast(noticeId, $cardClone, $parentGrid, response.data.message || 'Notice snoozed.', null, $groupClone);
					});
				} else {
					$card.removeClass('is-dismissing');
					alert((response.data && response.data.message) || 'Error snoozing notice.');
				}
			}
		).fail(function () {
			$card.removeClass('is-dismissing');
		});
	}

	/**
	 * Handle Unsnooze / Wake Up from inline Snoozed view.
	 */
	function initUnsnooze() {
		$(document).on('click', '.qa-btn-unsnooze', function (e) {
			e.preventDefault();
			var $btn = $(this);
			var $card = $btn.closest('.qa-notice-card');
			var noticeId = $card.data('notice-id');

			if (!noticeId) return;

			$btn.prop('disabled', true).text('Waking up...');

			$.post(
				wpQuietAdminData.ajaxUrl,
				{
					action: 'wp_quiet_admin_unsnooze',
					notice_id: noticeId,
					nonce: wpQuietAdminData.nonce,
				},
				function (response) {
					if (response && response.success) {
						$card.slideUp(200, function () {
							$(this).remove();
							updateBadgeCounters(response.data.counts);
							if ($('.qa-snoozed-list-box .qa-snoozed-row').length === 0) {
								$('.qa-snoozed-list-box').replaceWith(
									'<div class="qa-empty-state">' +
									'  <div class="qa-empty-icon"><span class="dashicons dashicons-clock"></span></div>' +
									'  <h3>No Snoozed Notices</h3>' +
									'  <p>You have no notices currently sleeping. Snooze any notice from Collected Notices to set a reminder.</p>' +
									'</div>'
								);
								$('.qa-btn-wake-all').prop('disabled', true);
							}
						});
					} else {
						$btn.prop('disabled', false).text('Wake Up');
						alert((response.data && response.data.message) || 'Error waking notice.');
					}
				}
			);
		});
	}

	/**
	 * Show Undo Toast Notification upon notice dismissal or snooze.
	 */
	function showUndoToast(noticeId, $cardClone, $parentGrid, customMsg, batchIds, $groupClone) {
		lastDismissedItem = {
			id: noticeId || null,
			ids: batchIds || null,
			$card: $cardClone,
			$parent: $parentGrid,
			$groupClone: $groupClone || null
		};

		$('.qa-undo-toast').remove();
		if (undoToastTimer) {
			clearTimeout(undoToastTimer);
		}

		var labelText = customMsg || wpQuietAdminData.strings.dismissed || 'Notice dismissed.';

		var toastHtml =
			'<div class="qa-undo-toast">' +
			'  <span>' + labelText + '</span>' +
			'  <button type="button" class="qa-undo-toast-btn">Undo</button>' +
			'  <span class="qa-undo-toast-hint">Ctrl+Z</span>' +
			'  <button type="button" class="qa-undo-toast-close" title="Close">×</button>' +
			'</div>';

		$('body').append(toastHtml);

		undoToastTimer = setTimeout(function () {
			$('.qa-undo-toast').fadeOut(300, function () {
				$(this).remove();
			});
			lastDismissedItem = null;
		}, 9000);
	}

	/**
	 * Perform Undo action (restore the last dismissed notice or batch).
	 */
	function triggerUndo() {
		if (!lastDismissedItem) return;

		var item = lastDismissedItem;
		lastDismissedItem = null;
		$('.qa-undo-toast').remove();
		if (undoToastTimer) {
			clearTimeout(undoToastTimer);
		}

		if (item.ids && item.ids.length) {
			$.post(
				wpQuietAdminData.ajaxUrl,
				{
					action: 'wp_quiet_admin_undo_dismiss',
					notice_ids: item.ids,
					nonce: wpQuietAdminData.nonce,
				},
				function (response) {
					if (response && response.success) {
						if (item.$card && item.$card.length === 1 && item.$card.hasClass('qa-plugin-group')) {
							$('.qa-empty-state').remove();
							if ($('.qa-notices-grid').length === 0) {
								$('.qa-tab-content-area').append('<div class="qa-notices-grid"></div>');
							}
							var $restoredGroup = item.$card.removeClass('is-dismissing').hide();
							$restoredGroup.find('.qa-notice-card').removeClass('is-dismissing');
							$('.qa-notices-grid').append($restoredGroup);
							$restoredGroup.slideDown(250);
							syncPluginGroups();
							updateBadgeCounters(response.data.counts);
							$('.qa-btn-dismiss-tab').prop('disabled', false);
						} else {
							window.location.reload();
						}
					}
				}
			);
		} else if (item.id) {
			$.post(
				wpQuietAdminData.ajaxUrl,
				{
					action: 'wp_quiet_admin_undo_dismiss',
					notice_id: item.id,
					nonce: wpQuietAdminData.nonce,
				},
				function (response) {
					if (response && response.success) {
						$('.qa-empty-state').remove();
						if (item.$parent && item.$parent.length && $.contains(document, item.$parent[0])) {
							var $restored = item.$card.removeClass('is-dismissing').hide();
							item.$parent.prepend($restored);
							$restored.slideDown(250);
							syncPluginGroups();
						} else if (item.$groupClone) {
							if ($('.qa-notices-grid').length === 0) {
								$('.qa-tab-content-area').append('<div class="qa-notices-grid"></div>');
							}
							var $restoredGroup = item.$groupClone.removeClass('is-dismissing').hide();
							$restoredGroup.find('.qa-notice-card').removeClass('is-dismissing');
							$('.qa-notices-grid').append($restoredGroup);
							$restoredGroup.slideDown(250);
							syncPluginGroups();
						} else {
							window.location.reload();
							return;
						}
						updateBadgeCounters(response.data.counts);
						$('.qa-btn-dismiss-tab').prop('disabled', false);
					}
				}
			);
		}
	}

	/**
	 * Initialize Undo Toast click and keyboard listeners (Ctrl+Z / Cmd+Z).
	 */
	function initUndoToast() {
		// Global Undo Dismiss Keyboard Listener (Ctrl+Z / Cmd+Z)
		$(document).on('keydown', function (e) {
			if ((e.ctrlKey || e.metaKey) && (e.key === 'z' || e.key === 'Z') && !$(e.target).is('input, textarea, select')) {
				if (lastDismissedItem) {
					e.preventDefault();
					triggerUndo();
				}
			}
		});

		// Undo Toast click
		$(document).on('click', '.qa-undo-toast-btn', function (e) {
			e.preventDefault();
			triggerUndo();
		});

		$(document).on('click', '.qa-undo-toast-close', function (e) {
			e.preventDefault();
			$('.qa-undo-toast').fadeOut(200, function () {
				$(this).remove();
			});
			lastDismissedItem = null;
		});
	}

	/**
	 * Handle Restore Notice from inline Dismissed view.
	 */
	function initRestoreNotice() {
		$(document).on('click', '.qa-btn-restore', function (e) {
			e.preventDefault();
			var $btn = $(this);
			var $card = $btn.closest('.qa-notice-card');
			var noticeId = $card.data('notice-id');

			if (!noticeId) return;

			$btn.prop('disabled', true).text('Restoring...');

			$.post(
				wpQuietAdminData.ajaxUrl,
				{
					action: 'wp_quiet_admin_restore_notice',
					notice_id: noticeId,
					nonce: wpQuietAdminData.nonce,
				},
				function (response) {
					if (response && response.success) {
						$card.slideUp(200, function () {
							$(this).remove();
							updateBadgeCounters(response.data.counts);
							if ($('.qa-dismissed-list-box .qa-history-row').length === 0) {
								$('.qa-dismissed-list-box').replaceWith(
									'<div class="qa-empty-state">' +
									'  <div class="qa-empty-icon"><span class="dashicons dashicons-backup"></span></div>' +
									'  <h3>No Dismissed Notices</h3>' +
									'  <p>Notices you dismiss appear here temporarily in case you want to restore them.</p>' +
									'</div>'
								);
								$('.qa-btn-purge-history').prop('disabled', true);
							}
						});
					} else {
						$btn.prop('disabled', false).text('Restore');
					}
				}
			);
		});
	}

	/**
	 * Handle Clear Dismissed from inline Dismissed view using a 2-click inline confirm.
	 */
	function initPurgeHistory() {
		$(document).on('click', '.qa-btn-purge-history', function (e) {
			e.preventDefault();
			var $btn = $(this);

			if (!$btn.data('qa-armed')) {
				$btn.data('qa-armed', true);
				$btn.data('qa-orig-html', $btn.html());
				$btn.text('Confirm Clear?').css({ color: '#b32d2e', borderColor: '#d63638' });
				var timer = setTimeout(function () {
					$btn.data('qa-armed', false);
					$btn.html($btn.data('qa-orig-html')).css({ color: '', borderColor: '' });
				}, 4000);
				$btn.data('qa-arm-timer', timer);
				return;
			}

			clearTimeout($btn.data('qa-arm-timer'));
			$btn.data('qa-armed', false);
			$btn.prop('disabled', true);

			$.post(
				wpQuietAdminData.ajaxUrl,
				{
					action: 'wp_quiet_admin_purge_history',
					nonce: wpQuietAdminData.nonce,
				},
				function (response) {
					if (response && response.success) {
						$('.qa-dismissed-list-box').replaceWith(
							'<div class="qa-empty-state">' +
							'  <div class="qa-empty-icon"><span class="dashicons dashicons-backup"></span></div>' +
							'  <h3>No Dismissed Notices</h3>' +
							'  <p>Notices you dismiss appear here temporarily in case you want to restore them.</p>' +
							'</div>'
						);
						updateBadgeCounters(response.data.counts);
					} else {
						$btn.prop('disabled', false);
						alert((response.data && response.data.message) || 'Error clearing dismissed notices.');
					}
				}
			).fail(function (xhr) {
				$btn.prop('disabled', false);
				alert((xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || 'Error clearing dismissed notices.');
			});
		});
	}

	/**
	 * Handle Multi-Select Checkboxes & Floating Bulk Actions Bar.
	 */
	function initBulkActions() {
		// Card Checkbox Change
		$(document).on('change', '.qa-card-select-checkbox', function () {
			var $card = $(this).closest('.qa-notice-card');
			$card.toggleClass('is-selected', $(this).is(':checked'));
			syncBulkSelectionState();
		});

		// Master Select-All Checkbox
		$(document).on('change', '.qa-bulk-select-all-checkbox', function () {
			var isChecked = $(this).is(':checked');
			$('.qa-card-select-checkbox:visible').prop('checked', isChecked);
			$('.qa-notice-card:visible').toggleClass('is-selected', isChecked);
			syncBulkSelectionState();
		});

		// Deselect All link
		$(document).on('click', '.qa-bulk-deselect-btn', function (e) {
			e.preventDefault();
			$('.qa-card-select-checkbox').prop('checked', false);
			$('.qa-notice-card').removeClass('is-selected');
			syncBulkSelectionState();
		});

		// Toggle Bulk Snooze Dropdown
		$(document).on('click', '.qa-btn-bulk-snooze-toggle', function (e) {
			e.preventDefault();
			e.stopPropagation();
			var $wrap = $(this).closest('.qa-bulk-snooze-wrap');
			$wrap.toggleClass('is-open');
		});

		$(document).on('click', function (e) {
			if (!$(e.target).closest('.qa-bulk-snooze-wrap').length) {
				$('.qa-bulk-snooze-wrap').removeClass('is-open');
			}
		});

		// Preset Bulk Snooze Options Click
		$(document).on('click', '.qa-bulk-snooze-item', function (e) {
			e.preventDefault();
			var duration = $(this).data('duration');
			executeBulkSnooze(duration, '');
		});

		// Custom Bulk Snooze Click
		$(document).on('click', '.qa-btn-bulk-snooze-custom', function (e) {
			e.preventDefault();
			var $picker = $('.qa-bulk-snooze-date-picker');
			var customDate = $picker.val();
			if (!customDate) {
				$picker.css('border-color', '#d63638').focus().one('input change', function () {
					$(this).css('border-color', '');
				});
				return;
			}
			executeBulkSnooze('custom', customDate);
		});

		// Bulk Dismiss Button
		$(document).on('click', '.qa-btn-bulk-dismiss', function (e) {
			e.preventDefault();
			var selectedIds = getSelectedNoticeIds();
			if (selectedIds.length === 0) return;

			var $btn = $(this);
			$btn.prop('disabled', true);

			var $selectedCards = getSelectedCards();
			var $cardsClone = $selectedCards.clone(true);
			var $parentGrid = $('.qa-notices-grid');

			$.post(
				wpQuietAdminData.ajaxUrl,
				{
					action: 'wp_quiet_admin_bulk_dismiss',
					notice_ids: selectedIds,
					nonce: wpQuietAdminData.nonce,
				},
				function (response) {
					$btn.prop('disabled', false);
					if (response && response.success) {
						$selectedCards.slideUp(250, function () {
							$(this).remove();
							checkEmptyState();
						});
						updateBadgeCounters(response.data.counts);
						resetBulkBar();
						showUndoToast(null, $cardsClone, $parentGrid, response.data.message || 'Selected notices dismissed.', response.data.dismissed_ids);
					} else {
						alert((response.data && response.data.message) || 'Error dismissing selected notices.');
					}
				}
			).fail(function () {
				$btn.prop('disabled', false);
			});
		});
	}

	function syncBulkSelectionState() {
		var $visibleCheckboxes = $('.qa-card-select-checkbox:visible');
		var totalVisible = $visibleCheckboxes.length;
		var checkedCount = $visibleCheckboxes.filter(':checked').length;

		if (checkedCount > 0) {
			$('.qa-bulk-count').text(checkedCount);
			$('.qa-bulk-actions-bar').slideDown(150);
			if (checkedCount === totalVisible && totalVisible > 0) {
				$('.qa-bulk-select-all-checkbox').prop('checked', true).prop('indeterminate', false);
			} else {
				$('.qa-bulk-select-all-checkbox').prop('checked', false).prop('indeterminate', true);
			}
		} else {
			resetBulkBar();
		}
	}

	function resetBulkBar() {
		$('.qa-bulk-actions-bar').slideUp(150);
		$('.qa-bulk-select-all-checkbox').prop('checked', false).prop('indeterminate', false);
		$('.qa-bulk-snooze-wrap').removeClass('is-open');
	}

	function getSelectedNoticeIds() {
		var ids = [];
		$('.qa-card-select-checkbox:checked').each(function () {
			var val = $(this).val();
			if (val) ids.push(val);
		});
		return ids;
	}

	function getSelectedCards() {
		return $('.qa-card-select-checkbox:checked').closest('.qa-notice-card');
	}

	function executeBulkSnooze(duration, customDate) {
		var selectedIds = getSelectedNoticeIds();
		if (selectedIds.length === 0) return;

		$('.qa-bulk-snooze-wrap').removeClass('is-open');
		var $selectedCards = getSelectedCards();
		var $cardsClone = $selectedCards.clone(true);
		var $parentGrid = $('.qa-notices-grid');

		$.post(
			wpQuietAdminData.ajaxUrl,
			{
				action: 'wp_quiet_admin_bulk_snooze',
				notice_ids: selectedIds,
				duration: duration,
				custom_date: customDate,
				nonce: wpQuietAdminData.nonce,
			},
			function (response) {
				if (response && response.success) {
					$selectedCards.slideUp(250, function () {
						$(this).remove();
						checkEmptyState();
					});
					updateBadgeCounters(response.data.counts);
					resetBulkBar();
					showUndoToast(null, $cardsClone, $parentGrid, response.data.message || 'Notices snoozed.', response.data.snoozed_ids);
				} else {
					alert((response.data && response.data.message) || 'Error snoozing selected notices.');
				}
			}
		);
	}

	/**
	 * Handle Wake Up All in Snoozed Tab.
	 */
	function initWakeAll() {
		$(document).on('click', '.qa-btn-wake-all', function (e) {
			e.preventDefault();

			var $btn = $(this);
			$btn.prop('disabled', true);

			$.post(
				wpQuietAdminData.ajaxUrl,
				{
					action: 'wp_quiet_admin_wake_all',
					nonce: wpQuietAdminData.nonce,
				},
				function (response) {
					if (response && response.success) {
						$('.qa-snoozed-list-box').replaceWith(
							'<div class="qa-empty-state">' +
							'  <div class="qa-empty-icon"><span class="dashicons dashicons-clock"></span></div>' +
							'  <h3>No Snoozed Notices</h3>' +
							'  <p>You have no notices currently sleeping. Snooze any notice from Collected Notices to set a reminder.</p>' +
							'</div>'
						);
						updateBadgeCounters(response.data.counts);
					} else {
						$btn.prop('disabled', false);
						alert((response.data && response.data.message) || 'Error waking up snoozed notices.');
					}
				}
			).fail(function () {
				$btn.prop('disabled', false);
			});
		});
	}

	/**
	 * Update badges across UI, Tabs, inline .subsubsub filters, and Toolbar.
	 */
	function updateBadgeCounters(counts) {
		if (!counts) return;

		var totalCount = counts.total || 0;

		// Update native single count badge in Admin Bar (highest active severity color)
		var $nativePill = $('#wp-admin-bar-wp-quiet-admin .qa-pill-native');
		if ($nativePill.length) {
			$nativePill.text(totalCount)
				.removeClass('qa-pill-high qa-pill-medium qa-pill-core qa-pill-low')
				.toggleClass('has-notices', totalCount > 0)
				.toggleClass('is-zero', totalCount === 0);

			if (totalCount > 0) {
				if ((counts.high || 0) > 0) {
					$nativePill.addClass('qa-pill-high');
				} else if ((counts.medium || 0) > 0) {
					$nativePill.addClass('qa-pill-medium');
				} else if ((counts.wordpress || 0) > 0) {
					$nativePill.addClass('qa-pill-core');
				} else {
					$nativePill.addClass('qa-pill-low');
				}
			}
		}

		// Update native WordPress sidebar bubble
		var $nativeSideBubble = $('#adminmenu a[href*="wp-quiet-admin"] .update-plugins');
		if ($nativeSideBubble.length) {
			$nativeSideBubble.find('.plugin-count').text(totalCount);
			if (totalCount === 0) {
				$nativeSideBubble.hide();
			} else {
				$nativeSideBubble.show();
			}
		}

		// Update Admin Bar dropdown counts
		$('#wp-admin-bar-wp-quiet-admin-all .qa-sub-count').text(totalCount);
		$('#wp-admin-bar-wp-quiet-admin-snoozed .qa-sub-count').text(counts.snoozed || 0);
		$('#wp-admin-bar-wp-quiet-admin-history .qa-sub-count').text(counts.dismissed || 0);

		// Update Tab badges & quiet Snoozed / Dismissed (.subsubsub) counters
		$('.qa-tab-all .qa-tab-badge').text(totalCount).toggleClass('has-count', totalCount > 0);
		var snoozedCount = counts.snoozed || 0;
		var $snoozedLi = $('.qa-subsubsub-snoozed');
		if ($snoozedLi.length) {
			$snoozedLi.find('.count').text('(' + snoozedCount + ')');
			if (snoozedCount > 0 || $snoozedLi.find('.qa-snoozed-view-link').hasClass('current')) {
				$snoozedLi.show();
			} else {
				$snoozedLi.hide();
			}
		}
		var dismissedCount = counts.dismissed || 0;
		var $dismissedLi = $('.qa-subsubsub-dismissed');
		if ($dismissedLi.length) {
			$dismissedLi.find('.count').text('(' + dismissedCount + ')');
			if (dismissedCount > 0 || $dismissedLi.find('.qa-dismissed-view-link').hasClass('current')) {
				$dismissedLi.show();
			} else {
				$dismissedLi.hide();
			}
		}

		// Update inline .subsubsub filter counts inside Notices tab
		var $subBar = $('.qa-all-subsubsub');
		if ($subBar.length) {
			var wpTotal = counts.wordpress || 0;
			var highNonCore = Math.max(0, (counts.high || 0) - (counts.wp_high || 0));
			var medNonCore = Math.max(0, (counts.medium || 0) - (counts.wp_medium || 0));
			var mutedNonCore = Math.max(0, totalCount - wpTotal - highNonCore - medNonCore);

			$subBar.find('.qa-all-filter-link[data-filter="all"] .count').text('(' + totalCount + ')');
			$subBar.find('.qa-all-filter-link[data-filter="high"] .count').text('(' + highNonCore + ')');
			$subBar.find('.qa-all-filter-link[data-filter="medium"] .count').text('(' + medNonCore + ')');
			$subBar.find('.qa-all-filter-link[data-filter="wordpress"] .count').text('(' + wpTotal + ')');
			$subBar.find('.qa-all-filter-link[data-filter="muted"] .count').text('(' + mutedNonCore + ')');

			var nonCriticalRemaining = Math.max(0, totalCount - (counts.high || 0));
			$('.qa-btn-dismiss-tab[data-tab="non_critical"]').prop('disabled', nonCriticalRemaining === 0);
		}
	}

	/**
	 * Keep plugin group counters accurate and remove empty plugin boxes after dismissals.
	 */
	function syncPluginGroups() {
		$('.qa-plugin-group').each(function () {
			var $group = $(this);
			var remaining = $group.find('.qa-notice-card').length;
			if (remaining === 0) {
				$group.remove();
			} else {
				$group.find('.qa-group-count').text('(' + remaining + ')');
				if (remaining < 2) {
					$group.find('.qa-btn-dismiss-plugin').remove();
					if ($group.find('.qa-plugin-group-footer-left button').length === 0) {
						$group.find('.qa-plugin-group-footer').remove();
					}
				} else {
					$group.find('.qa-btn-dismiss-plugin').text('Dismiss All (' + remaining + ')');
				}
			}
		});
	}

	/**
	 * Check if current tab is empty and display empty state.
	 */
	function checkEmptyState() {
		syncPluginGroups();
		if ($('.qa-notices-grid .qa-notice-card').length === 0 && $('.qa-empty-state').length === 0) {
			var emptyHtml =
				'<div class="qa-empty-state">' +
				'  <div class="qa-empty-icon"><span class="dashicons dashicons-yes-alt"></span></div>' +
				'  <h3>All Quiet Here</h3>' +
				'  <p>No active notices right now. Enjoy your distraction-free dashboard.</p>' +
				'</div>';

			$('.qa-tab-content-area').append(emptyHtml);
			$('.qa-btn-dismiss-tab').prop('disabled', true);
		}
	}
})(jQuery);
