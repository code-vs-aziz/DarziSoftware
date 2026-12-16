(function (window, $) {
	'use strict';

	if (!$) {
		return;
	}

	var initSeq = 0;

	// Never show the DataTables "Cannot reinitialise" alert on transfer pages.
	if ($.fn.dataTable && $.fn.dataTable.ext) {
		$.fn.dataTable.ext.errMode = 'none';
	}

	function transferBulkTableEl() {
		return $('table#example[data-transfer-table]');
	}

	function getTransferBulkDataTable() {
		var $table = transferBulkTableEl();
		if (!$table.length || !$.fn.DataTable || !$.fn.DataTable.isDataTable($table[0])) {
			return null;
		}
		return $table.DataTable();
	}

	function readBulkFormConfig() {
		var $form = $('#bulk-transfer-form');
		if (!$form.length) {
			return null;
		}
		return {
			$form: $form,
			enabled: String($form.attr('data-bulk-enabled')) === '1',
			confirmMsg: String($form.attr('data-confirm-msg') || ''),
			noneMsg: String($form.attr('data-none-msg') || 'Select at least one order to transfer.')
		};
	}

	function csrfFields() {
		var name = $('meta[name="csrf-token-name"]').attr('content') || 'dz_csrf_token';
		var val = $('meta[name="csrf-token-value"]').attr('content') || '';
		if (!val) {
			var cookieName = $('meta[name="csrf-cookie-name"]').attr('content') || 'dz_csrf_cookie';
			var m = document.cookie.match(
				new RegExp('(?:^|; )' + cookieName.replace(/[$()*+.?[\\\]^{|}]/g, '\\$&') + '=([^;]*)')
			);
			if (m && m[1]) {
				val = decodeURIComponent(m[1]);
			}
		}
		var out = {};
		if (val) {
			out[name] = val;
		}
		return out;
	}

	function safeDestroy($table) {
		if (!$table.length || !$.fn.DataTable) {
			return;
		}
		if ($.fn.DataTable.isDataTable($table[0])) {
			try {
				$table.DataTable().clear().destroy();
			} catch (e) {
				try {
					$table.DataTable().destroy();
				} catch (e2) {
					/* ignore */
				}
			}
		}
		// Strip leftover DataTables wrapper if destroy left the DOM messy.
		var $wrap = $table.parent();
		if ($wrap.hasClass('dataTables_wrapper')) {
			$wrap.before($table);
			$wrap.remove();
		}
		$table.removeClass('dataTable no-footer');
		$table.removeAttr('role').removeAttr('aria-describedby');
	}

	window.initTransferBulkTable = function () {
		var $table = transferBulkTableEl();
		if (!$table.length || !$.fn.DataTable) {
			return;
		}

		var mySeq = ++initSeq;
		var config = readBulkFormConfig();
		var bulkEnabled = config && config.enabled;
		var sspUrl = String($table.attr('data-ssp-url') || '');
		var useSsp = String($table.attr('data-ssp')) === '1' && sspUrl !== '';

		var colCount = $table.find('thead th').length;
		var actionColStart = colCount - 3;
		var firstDataCol = bulkEnabled ? 1 : 0;
		var empCol = bulkEnabled ? 2 : 1;
		var dtOptions = {
			pagingType: 'full_numbers',
			pageLength: 25,
			lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
			lengthChange: true,
			searching: true,
			info: true,
			ordering: true,
			order: [],
			retrieve: true
		};

		var dept = String($table.attr('data-dept') || '').toUpperCase();

		function finishInit(extraOpts) {
			if (mySeq !== initSeq) {
				return null;
			}
			safeDestroy($table);
			if (mySeq !== initSeq) {
				return null;
			}
			var opts = $.extend(true, {}, dtOptions, extraOpts || {});
			opts.autoWidth = false;
			opts.scrollX = true;
			var entryCol = bulkEnabled ? 3 : 2;
			var returnCol = bulkEnabled ? 4 : 3;
			var remarksCol = bulkEnabled ? 8 : 7;
			var defs = [
				{ className: 'dt-nowrap', targets: [entryCol, returnCol] },
				{ className: 'tt-remarks-cell', targets: [remarksCol] }
			];
			if (bulkEnabled) {
				defs.push({ orderable: false, className: 'tt-col-check', targets: 0 });
			}
			opts.columnDefs = defs;
			var dt;
			try {
				dt = $table.DataTable(opts);
			} catch (err) {
				safeDestroy($table);
				try {
					dt = $table.DataTable(opts);
				} catch (err2) {
					return null;
				}
			}
			try {
				$(dt.column(empCol).header()).attr('title', 'Sort by employee');
			} catch (e) {
				/* ignore */
			}
			return dt;
		}

		function sspAjaxOpts() {
			return {
				url: sspUrl,
				type: 'POST',
				cache: false,
				data: function (d) {
					var csrf = csrfFields();
					Object.keys(csrf).forEach(function (k) {
						d[k] = csrf[k];
					});
					d.dept = dept;
				},
				error: function (_xhr, textStatus) {
					if (mySeq !== initSeq || textStatus === 'abort') {
						return;
					}
					// Keep painted rows — do not destroy into empty client table.
					return;
				}
			};
		}

		function applyTransferDomFilter(raw) {
			var q = String(raw || '')
				.replace(/^\s+|\s+$/g, '')
				.toLowerCase();
			$table.find('tbody tr').each(function () {
				if (!q) {
					this.style.display = '';
					return;
				}
				var text = String(this.textContent || '')
					.replace(/\s+/g, ' ')
					.toLowerCase();
				this.style.display = text.indexOf(q) !== -1 ? '' : 'none';
			});
		}

		function startSsp() {
			dtOptions.processing = false;
			dtOptions.serverSide = true;
			dtOptions.searchDelay = 0;
			dtOptions.ajax = sspAjaxOpts();
			var dt = finishInit();
			if (dt && $table && $table.length) {
				var $filter = $table.closest('.dataTables_wrapper').find('.dataTables_filter input');
				$filter.attr('type', 'text');
				$filter.attr('placeholder', 'Search order, phone, name…');
				$table.off('search.dt.DT');
				$table
					.off('preXhr.dt.tbRefresh xhr.dt.tbRefresh')
					.on('preXhr.dt.tbRefresh', function () {
						$table.closest('.dataTables_wrapper').addClass('dz-table-refreshing');
					})
					.on('xhr.dt.tbRefresh', function () {
						$table.closest('.dataTables_wrapper').removeClass('dz-table-refreshing');
						$table.parent().removeClass('dz-table-refreshing');
						$table.closest('section, .card-body').removeClass('dz-table-refreshing');
						$table.find('tbody tr').each(function () {
							this.style.display = '';
						});
					});
				var tbSearchTimer = null;
				var tbLastSent = null;
				$filter.off('input.tbLiveSearch').on('input.tbLiveSearch', function () {
					var raw = String($(this).val() || '').replace(/^\s+|\s+$/g, '');
					applyTransferDomFilter(raw);
					clearTimeout(tbSearchTimer);
					tbSearchTimer = window.setTimeout(function () {
						if (!$.fn.DataTable.isDataTable($table[0])) {
							return;
						}
						if (tbLastSent === raw) {
							return;
						}
						tbLastSent = raw;
						$table.find('tbody tr').each(function () {
							this.style.display = '';
						});
						dt.search(raw).draw(false);
					}, raw.length <= 1 ? 180 : 140);
				});
			}
		}

		if (useSsp) {
			dtOptions.columns = [];
			for (var i = 0; i < colCount; i++) {
				var canOrder = i >= firstDataCol && i < actionColStart;
				dtOptions.columns.push({ data: i, orderable: canOrder });
			}
			// One SSP table only — never cache-paint then destroy (list flicker).
			startSsp();
			return;
		}

		finishInit();
	};

	function bindTransferBulkHandlers() {
		$(document)
			.off('change.transferBulk', '#select-all-transfer')
			.on('change.transferBulk', '#select-all-transfer', function () {
				var dt = getTransferBulkDataTable();
				if (!dt) {
					return;
				}
				var checked = this.checked;
				dt.rows({ page: 'current' }).nodes().to$().find('.bulk-transfer-cb').prop('checked', checked);
			});

		$(document)
			.off('click.transferBulk', '#bulk-transfer-btn')
			.on('click.transferBulk', '#bulk-transfer-btn', function () {
				var config = readBulkFormConfig();
				if (!config || !config.enabled) {
					return;
				}
				var $btn = $(this);
				if ($btn.data('bulkBusy') || config.$form.data('bulkBusy')) {
					return;
				}

				var items = [];
				$('.bulk-transfer-cb:checked').each(function () {
					var $cb = $(this);
					items.push({
						trnno: $cb.attr('data-trnno'),
						order: $cb.attr('data-order'),
						sr: $cb.attr('data-sr')
					});
				});

				if (!items.length) {
					window.alert(config.noneMsg);
					return;
				}
				var confirmText = String(config.confirmMsg || '');
				if (confirmText.indexOf('%d') !== -1) {
					confirmText = confirmText.replace(/%d/g, String(items.length));
				} else if (confirmText) {
					confirmText = confirmText + ' (' + items.length + ')';
				} else {
					confirmText = 'You are about to transfer ' + items.length + ' order(s).';
				}
				if (!window.confirm(confirmText)) {
					return;
				}
				// Prevent double-submit (was causing success + "could not complete" together).
				$btn.data('bulkBusy', 1).prop('disabled', true);
				config.$form.data('bulkBusy', 1);
				$('#transfer_items_json').val(JSON.stringify(items));
				config.$form.trigger('submit');
			});
	}

	$(function () {
		bindTransferBulkHandlers();
	});
	$(document).on('app:ajax-loaded', function () {
		bindTransferBulkHandlers();
	});
})(window, window.jQuery);
