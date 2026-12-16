/**
 * Pingrid Moderation Page Scripts
 */
(function($) {
	'use strict';

	const Moderation = {
		init: function() {
			this.bindEvents();
			this.initCheckboxes();
		},

		bindEvents: function() {
			// Single approve/reject
			$(document).on('click', '.approve-pin', this.handleApprove);
			$(document).on('click', '.reject-pin', this.handleReject);

			// Bulk actions for pins
			$('#do-bulk-action').on('click', this.handleBulkModerate);

			// Report actions
			$(document).on('click', '.review-report', this.handleReviewReport);
			$(document).on('click', '.dismiss-report', this.handleDismissReport);
			$(document).on('click', '.action-report', this.handleActionReport);

			// Bulk actions for reports
			$('#do-bulk-report-action').on('click', this.handleBulkReports);

			// Filters
			$('#filter-submit').on('click', this.handleFilter);
			$('#filter-reports-submit').on('click', this.handleReportsFilter);

			// Select all checkboxes
			$('#cb-select-all').on('change', this.toggleAllPins);
			$('#cb-select-all-reports').on('change', this.toggleAllReports);
		},

		initCheckboxes: function() {
			// Update select all state based on individual checkboxes
			$(document).on('change', 'input[name="pin_ids[]"]', function() {
				const $all = $('input[name="pin_ids[]"]');
				const $checked = $all.filter(':checked');
				$('#cb-select-all').prop('checked', $all.length === $checked.length);
			});

			$(document).on('change', 'input[name="report_ids[]"]', function() {
				const $all = $('input[name="report_ids[]"]');
				const $checked = $all.filter(':checked');
				$('#cb-select-all-reports').prop('checked', $all.length === $checked.length);
			});
		},

		toggleAllPins: function() {
			const checked = $(this).prop('checked');
			$('input[name="pin_ids[]"]').prop('checked', checked);
		},

		toggleAllReports: function() {
			const checked = $(this).prop('checked');
			$('input[name="report_ids[]"]').prop('checked', checked);
		},

		handleApprove: function(e) {
			e.preventDefault();
			const $btn = $(this);
			const $row = $btn.closest('tr');
			const pinId = $btn.data('pin-id');

			if (!confirm(pinpressMod.strings.confirmApprove)) {
				return;
			}

			Moderation.setRowProcessing($row, true);

			$.ajax({
				url: pinpressMod.ajaxurl,
				type: 'POST',
				data: {
					action: 'pinpress_approve_pin',
					nonce: pinpressMod.nonce,
					pin_id: pinId
				},
				success: function(response) {
					if (response.success) {
						$row.fadeOut(400, function() {
							$(this).remove();
							Moderation.updateCounts();
						});
					} else {
						alert(response.data.message || pinpressMod.strings.error);
						Moderation.setRowProcessing($row, false);
					}
				},
				error: function() {
					alert(pinpressMod.strings.error);
					Moderation.setRowProcessing($row, false);
				}
			});
		},

		handleReject: function(e) {
			e.preventDefault();
			const $btn = $(this);
			const $row = $btn.closest('tr');
			const pinId = $btn.data('pin-id');

			if (!confirm(pinpressMod.strings.confirmReject)) {
				return;
			}

			Moderation.setRowProcessing($row, true);

			$.ajax({
				url: pinpressMod.ajaxurl,
				type: 'POST',
				data: {
					action: 'pinpress_reject_pin',
					nonce: pinpressMod.nonce,
					pin_id: pinId
				},
				success: function(response) {
					if (response.success) {
						$row.fadeOut(400, function() {
							$(this).remove();
							Moderation.updateCounts();
						});
					} else {
						alert(response.data.message || pinpressMod.strings.error);
						Moderation.setRowProcessing($row, false);
					}
				},
				error: function() {
					alert(pinpressMod.strings.error);
					Moderation.setRowProcessing($row, false);
				}
			});
		},

		handleBulkModerate: function(e) {
			e.preventDefault();

			const action = $('#bulk-action-selector').val();
			const $checked = $('input[name="pin_ids[]"]:checked');

			if (!action) {
				return;
			}

			if ($checked.length === 0) {
				alert(pinpressMod.strings.selectItems);
				return;
			}

			if (!confirm(pinpressMod.strings.confirmBulk)) {
				return;
			}

			const pinIds = $checked.map(function() {
				return $(this).val();
			}).get();

			const $rows = $checked.closest('tr');
			Moderation.setRowProcessing($rows, true);

			$.ajax({
				url: pinpressMod.ajaxurl,
				type: 'POST',
				data: {
					action: 'pinpress_bulk_moderate',
					nonce: pinpressMod.nonce,
					bulk_action: action,
					pin_ids: pinIds
				},
				success: function(response) {
					if (response.success) {
						$rows.fadeOut(400, function() {
							$(this).remove();
							Moderation.updateCounts();
						});
					} else {
						alert(response.data.message || pinpressMod.strings.error);
						Moderation.setRowProcessing($rows, false);
					}
				},
				error: function() {
					alert(pinpressMod.strings.error);
					Moderation.setRowProcessing($rows, false);
				}
			});
		},

		handleReviewReport: function(e) {
			e.preventDefault();
			const $btn = $(this);
			const $row = $btn.closest('tr');
			const reportId = $btn.data('report-id');

			Moderation.setRowProcessing($row, true);

			$.ajax({
				url: pinpressMod.ajaxurl,
				type: 'POST',
				data: {
					action: 'pinpress_review_report',
					nonce: pinpressMod.nonce,
					report_id: reportId
				},
				success: function(response) {
					if (response.success) {
						$row.fadeOut(400, function() {
							$(this).remove();
							Moderation.updateCounts();
						});
					} else {
						alert(response.data.message || pinpressMod.strings.error);
						Moderation.setRowProcessing($row, false);
					}
				},
				error: function() {
					alert(pinpressMod.strings.error);
					Moderation.setRowProcessing($row, false);
				}
			});
		},

		handleDismissReport: function(e) {
			e.preventDefault();
			const $btn = $(this);
			const $row = $btn.closest('tr');
			const reportId = $btn.data('report-id');

			Moderation.setRowProcessing($row, true);

			$.ajax({
				url: pinpressMod.ajaxurl,
				type: 'POST',
				data: {
					action: 'pinpress_dismiss_report',
					nonce: pinpressMod.nonce,
					report_id: reportId
				},
				success: function(response) {
					if (response.success) {
						$row.fadeOut(400, function() {
							$(this).remove();
							Moderation.updateCounts();
						});
					} else {
						alert(response.data.message || pinpressMod.strings.error);
						Moderation.setRowProcessing($row, false);
					}
				},
				error: function() {
					alert(pinpressMod.strings.error);
					Moderation.setRowProcessing($row, false);
				}
			});
		},

		handleActionReport: function(e) {
			e.preventDefault();
			const $btn = $(this);
			const $row = $btn.closest('tr');
			const reportId = $btn.data('report-id');
			const pinId = $btn.data('pin-id');

			if (!confirm(pinpressMod.strings.confirmDelete)) {
				return;
			}

			Moderation.setRowProcessing($row, true);

			$.ajax({
				url: pinpressMod.ajaxurl,
				type: 'POST',
				data: {
					action: 'pinpress_action_report',
					nonce: pinpressMod.nonce,
					report_id: reportId,
					pin_id: pinId
				},
				success: function(response) {
					if (response.success) {
						$row.fadeOut(400, function() {
							$(this).remove();
							Moderation.updateCounts();
						});
					} else {
						alert(response.data.message || pinpressMod.strings.error);
						Moderation.setRowProcessing($row, false);
					}
				},
				error: function() {
					alert(pinpressMod.strings.error);
					Moderation.setRowProcessing($row, false);
				}
			});
		},

		handleBulkReports: function(e) {
			e.preventDefault();

			const action = $('#bulk-report-action-selector').val();
			const $checked = $('input[name="report_ids[]"]:checked');

			if (!action) {
				return;
			}

			if ($checked.length === 0) {
				alert(pinpressMod.strings.selectItems);
				return;
			}

			if (!confirm(pinpressMod.strings.confirmBulk)) {
				return;
			}

			const reportIds = $checked.map(function() {
				return $(this).val();
			}).get();

			const $rows = $checked.closest('tr');
			Moderation.setRowProcessing($rows, true);

			$.ajax({
				url: pinpressMod.ajaxurl,
				type: 'POST',
				data: {
					action: 'pinpress_bulk_reports',
					nonce: pinpressMod.nonce,
					bulk_action: action,
					report_ids: reportIds
				},
				success: function(response) {
					if (response.success) {
						$rows.fadeOut(400, function() {
							$(this).remove();
							Moderation.updateCounts();
						});
					} else {
						alert(response.data.message || pinpressMod.strings.error);
						Moderation.setRowProcessing($rows, false);
					}
				},
				error: function() {
					alert(pinpressMod.strings.error);
					Moderation.setRowProcessing($rows, false);
				}
			});
		},

		handleFilter: function(e) {
			e.preventDefault();
			const author = $('#filter-author').val();
			const date = $('#filter-date').val();
			const url = new URL(window.location.href);

			if (author) {
				url.searchParams.set('author', author);
			} else {
				url.searchParams.delete('author');
			}

			if (date) {
				url.searchParams.set('date', date);
			} else {
				url.searchParams.delete('date');
			}

			url.searchParams.delete('paged');
			window.location.href = url.toString();
		},

		handleReportsFilter: function(e) {
			e.preventDefault();
			const type = $('#filter-report-type').val();
			const status = $('#filter-report-status').val();
			const url = new URL(window.location.href);

			if (type) {
				url.searchParams.set('report_type', type);
			} else {
				url.searchParams.delete('report_type');
			}

			if (status) {
				url.searchParams.set('report_status', status);
			} else {
				url.searchParams.delete('report_status');
			}

			url.searchParams.delete('paged');
			window.location.href = url.toString();
		},

		setRowProcessing: function($rows, processing) {
			if (processing) {
				$rows.addClass('processing');
				$rows.find('button, a.button').prop('disabled', true);
			} else {
				$rows.removeClass('processing');
				$rows.find('button, a.button').prop('disabled', false);
			}
		},

		updateCounts: function() {
			// Reload page to update counts if no items left
			const $pinsTable = $('.wp-list-table.pins tbody tr:visible');
			const $reportsTable = $('.wp-list-table.reports tbody tr:visible');

			if ($pinsTable.length === 0 && $('.wp-list-table.pins').length > 0) {
				location.reload();
			}

			if ($reportsTable.length === 0 && $('.wp-list-table.reports').length > 0) {
				location.reload();
			}
		}
	};

	$(document).ready(function() {
		Moderation.init();
	});

})(jQuery);
