(function (window, $) {
	'use strict';

	if (!$) {
		return;
	}

	var SEARCH_PLACEHOLDER = 'Search order, naap, phone, name…';
	var orderListInitSeq = 0;

	function safeDestroyOrderListTable($table) {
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
		var $wrap = $table.parent();
		if ($wrap.hasClass('dataTables_wrapper')) {
			$wrap.before($table);
			$wrap.remove();
		}
		var $scroll = $table.closest('.dataTables_scroll');
		if ($scroll.length) {
			var $outer = $scroll.closest('.dataTables_wrapper');
			if ($outer.length) {
				$outer.before($table);
				$outer.remove();
			}
		}
		$table.find('tbody').empty();
		$table.removeClass('dataTable no-footer');
		$table.removeAttr('role').removeAttr('aria-describedby');
	}

	/**
	 * Universal lookup query → dt_q (order # / naap / phone / name / employee).
	 */
	function isUniversalLookupQuery(q) {
		var raw = String(q || '').replace(/^\s+|\s+$/g, '');
		if (!raw) {
			return null;
		}
		var digits = raw.replace(/\D/g, '');
		// Digits: server expand after 2 chars (order/naap/phone partial).
		// Local dt.search already filters from the first character.
		if (digits.length >= 2 && digits.length === raw.replace(/\s+/g, '').length) {
			return { field: 'dt_q', value: digits };
		}
		if (raw.length >= 2) {
			return { field: 'dt_q', value: raw };
		}
		return null;
	}

	function applyInstantDomFilter($table, raw) {
		if (!$table || !$table.length) {
			return;
		}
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

	function clearInstantDomFilter($table) {
		if (!$table || !$table.length) {
			return;
		}
		$table.find('tbody tr').each(function () {
			this.style.display = '';
		});
	}

	function restoreFilterCaret(el, start, end) {
		if (!el) {
			return;
		}
		try {
			el.focus({ preventScroll: true });
		} catch (errFocus) {
			try {
				el.focus();
			} catch (err2) {
				/* ignore */
			}
		}
		if (start !== null && typeof el.setSelectionRange === 'function') {
			try {
				el.setSelectionRange(start, end);
			} catch (errSel) {
				/* ignore */
			}
		}
	}

	function styleSearchInput($filter) {
		if (!$filter || !$filter.length) {
			return;
		}
		$filter.attr('placeholder', SEARCH_PLACEHOLDER);
		$filter.attr('autocomplete', 'off');
		$filter.css({ minWidth: '220px', maxWidth: '100%' });
		var $label = $filter.closest('label');
		if ($label.length) {
			$label.contents().filter(function () {
				return this.nodeType === 3;
			}).each(function () {
				this.nodeValue = String(this.nodeValue || '').replace(/Search\s*:?/i, 'Search:');
			});
		}
	}

	function markTableRefreshing($table, on) {
		if (!$table || !$table.length) {
			return;
		}
		var $wrap = $table.closest('.dataTables_wrapper');
		if (on) {
			// Only mark the real DataTables wrapper — never a random parent
			// (parent kept the class forever after DT re-init).
			if ($wrap.length) {
				$wrap.addClass('dz-table-refreshing');
			}
			return;
		}
		// Clear on wrapper + any leftover ancestors from older buggy paints.
		$wrap.removeClass('dz-table-refreshing');
		$table.parent().removeClass('dz-table-refreshing');
		$table.closest('section, .card-body, .demo-html').removeClass('dz-table-refreshing');
		$table
			.closest('.main-content, .card')
			.find('.dz-table-refreshing')
			.removeClass('dz-table-refreshing');
	}

	/**
	 * Soft AJAX navigation — never full-document reload for search/filter.
	 */
	function softNavigate(url) {
		if (!url) {
			return;
		}
		if (window.AppAjaxShell && typeof window.AppAjaxShell.loadSoft === 'function') {
			window.AppAjaxShell.loadSoft(url);
			return;
		}
		if (window.AppAjaxShell && typeof window.AppAjaxShell.load === 'function') {
			window.AppAjaxShell.load(url, { soft: true });
			return;
		}
		window.location.href = url;
	}

	/**
	 * Bind real-time client filter + optional server dt_q lookup.
	 * Local filter always runs first. Server lookup only when:
	 *   - local matches === 0, OR
	 *   - user presses Enter (always expands beyond local page).
	 * Navigations use AppAjaxShell soft load — not window.location.href.
	 */
	function bindUniversalSearch(opts) {
		opts = opts || {};
		var dt = opts.dt;
		var $filter = opts.$filter;
		var $table = opts.$table;
		var seed = String(opts.seed || '');
		var formSelector = opts.formSelector || '';
		var buildLookupUrl = opts.buildLookupUrl;
		var buildClearUrl = opts.buildClearUrl;
		if (!dt || !$filter || !$filter.length) {
			return;
		}

		styleSearchInput($filter);

		var suppressInput = false;
		var lookupTimer = null;

		function sameAsCurrentSeed(lookup) {
			if (!seed || !lookup) {
				return false;
			}
			return (
				String(lookup.value) === String(seed) ||
				String(lookup.value) === String(seed).split('-')[0]
			);
		}

		function applyClientSearch(term) {
			var el = $filter.get(0);
			var start = el && typeof el.selectionStart === 'number' ? el.selectionStart : null;
			var end = el && typeof el.selectionEnd === 'number' ? el.selectionEnd : null;
			var val = $filter.val();
			var hadFocus = el && document.activeElement === el;
			suppressInput = true;
			try {
				dt.search(term).draw(false);
			} finally {
				suppressInput = false;
			}
			$filter.val(val);
			if (hadFocus) {
				restoreFilterCaret(el, start, end);
			}
			return dt.rows({ search: 'applied' }).count();
		}

		function goLookup(lookup) {
			if (!lookup) {
				return;
			}
			var url = typeof buildLookupUrl === 'function' ? buildLookupUrl(lookup) : null;
			if (!url) {
				return;
			}
			markTableRefreshing($table, true);
			softNavigate(url);
		}

		function goClear() {
			// Only soft-navigate clear when leaving a server-seeded lookup.
			if (seed && typeof buildClearUrl === 'function') {
				var clearUrl = buildClearUrl();
				if (clearUrl) {
					markTableRefreshing($table, true);
					softNavigate(clearUrl);
					return;
				}
			}
			applyClientSearch('');
		}

		function runLookupFromInput(raw, forceLookup) {
			if (raw === '') {
				goClear();
				return;
			}
			var lookup = isUniversalLookupQuery(raw);
			if (!lookup) {
				applyClientSearch(raw);
				return;
			}
			if (sameAsCurrentSeed(lookup)) {
				applyClientSearch('');
				$filter.val(raw);
				return;
			}
			if (!forceLookup && dt.rows({ search: 'applied' }).count() > 0) {
				return;
			}
			goLookup(lookup);
		}

		$filter.off('keyup.DT search.DT input.DT paste.DT cut.DT keypress.DT');
		$filter.off('.osServerLookup');

		if (seed) {
			$filter.val(seed);
			applyClientSearch('');
		}

		$filter.on('keydown.osServerLookup', function (e) {
			if (e.key !== 'Enter' && e.which !== 13) {
				return;
			}
			e.preventDefault();
			clearTimeout(lookupTimer);
			// Enter always expands beyond the local page via soft server navigate.
			runLookupFromInput(String($(this).val() || '').replace(/^\s+|\s+$/g, ''), true);
		});

		$filter.on('input.osServerLookup', function () {
			if (suppressInput) {
				return;
			}
			clearTimeout(lookupTimer);
			var raw = String($(this).val() || '').replace(/^\s+|\s+$/g, '');
			if (raw === '') {
				applyClientSearch('');
				return;
			}
			var localCount = applyClientSearch(raw);
			var lookup = isUniversalLookupQuery(raw);
			if (!lookup || sameAsCurrentSeed(lookup)) {
				return;
			}
			// Local-first: only hit server when visible rows have no match.
			if (localCount > 0) {
				return;
			}
			lookupTimer = window.setTimeout(function () {
				var latest = String($filter.val() || '').replace(/^\s+|\s+$/g, '');
				var latestLookup = isUniversalLookupQuery(latest);
				if (!latestLookup || sameAsCurrentSeed(latestLookup)) {
					return;
				}
				// Re-check local matches (user may have typed more).
				if (dt.rows({ search: 'applied' }).count() > 0) {
					return;
				}
				goLookup(latestLookup);
			}, 100);
		});

		// Keep hidden dt_q in sync when present (date/status form submit).
		if (formSelector) {
			var $form = $(formSelector);
			$form.off('submit.universalSearch').on('submit.universalSearch', function () {
				var $hidden = $form.find('input[name="dt_q"]');
				if ($hidden.length) {
					$hidden.val(String($filter.val() || '').replace(/^\s+|\s+$/g, ''));
				}
			});
		}
	}

	function appendFormFilters(params, formSelector, keys) {
		var $form = formSelector ? $(formSelector) : $();
		if (!$form.length) {
			return;
		}
		(keys || []).forEach(function (name) {
			var el = $form.find('[name="' + name + '"]');
			if (!el.length) {
				return;
			}
			var v = String(el.val() || '').replace(/^\s+|\s+$/g, '');
			if (v !== '') {
				params.set(name, v);
			}
		});
	}

	window.initOrderDetailDataTable = function () {
		var $table = $('table#example.order-detail-table');
		if (!$table.length || !$.fn.DataTable) {
			return;
		}
		var $prevFilter = $table.closest('.dataTables_wrapper').find('.dataTables_filter input');
		var preserveVal = $prevFilter.length ? String($prevFilter.val() || '') : '';
		var preserveFocus = $prevFilter.length && document.activeElement === $prevFilter.get(0);
		var preserveStart =
			preserveFocus && typeof $prevFilter.get(0).selectionStart === 'number'
				? $prevFilter.get(0).selectionStart
				: null;
		var preserveEnd =
			preserveFocus && typeof $prevFilter.get(0).selectionEnd === 'number'
				? $prevFilter.get(0).selectionEnd
				: null;

		if ($.fn.DataTable.isDataTable($table[0])) {
			$table.DataTable().destroy();
		}
		var pageLen = parseInt($table.data('page-length'), 10) || 10;
		pageLen = Math.min(100, Math.max(1, pageLen));
		var seed = String($table.attr('data-od-dt-seed') || '');
		var formSelector = String($table.attr('data-search-form') || '#od-detail-filter-form');
		var dt = $table.DataTable({
			pagingType: 'full_numbers',
			pageLength: pageLen,
			lengthChange: false,
			dom: 'frtip',
			searching: true,
			searchDelay: 220
		});
		var $wrapper = $table.closest('.dataTables_wrapper');
		$wrapper.find('.order-detail-length').remove();
		var $ctrl = $(
			'<div class="dataTables_length order-detail-length"><label>Show <input type="number" min="1" max="100" step="1" class="order-detail-page-size form-control form-control-sm"> entries</label></div>'
		);
		$ctrl.find('input').val(pageLen);
		$wrapper.find('.dataTables_filter').before($ctrl);
		$ctrl.find('input').on('change', function () {
			var n = parseInt($(this).val(), 10) || pageLen;
			n = Math.min(100, Math.max(1, n));
			$(this).val(n);
			dt.page.len(n).draw();
		});
		$ctrl.find('input').on('keydown', function (e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				$(this).trigger('change');
			}
		});

		var $filter = $wrapper.find('.dataTables_filter input');
		if (preserveVal !== '' && !seed) {
			seed = preserveVal;
		}
		bindUniversalSearch({
			dt: dt,
			$filter: $filter,
			$table: $table,
			seed: seed,
			formSelector: formSelector,
			buildLookupUrl: function (lookup) {
				var params = new URLSearchParams();
				params.set('dt_q', lookup.value);
				params.set('via', 'dt');
				appendFormFilters(params, formSelector, ['order_status', 'row_limit']);
				return (
					($('#od-detail-filter-form').attr('action') || window.location.pathname) +
					'?' +
					params.toString()
				);
			},
			buildClearUrl: function () {
				var params = new URLSearchParams();
				appendFormFilters(params, formSelector, [
					'return_from',
					'return_to',
					'order_status',
					'row_limit'
				]);
				var base = $('#od-detail-filter-form').attr('action') || window.location.pathname;
				var q = params.toString();
				return q ? base + '?' + q : base;
			}
		});
		if (preserveFocus) {
			restoreFilterCaret($filter.get(0), preserveStart, preserveEnd);
		}
	};

	/**
	 * After a delivery, sessionStorage keeps order ids so Ready list can drop
	 * them even if SW/server still briefly returns the old row.
	 */
	function stripJustDeliveredReadyRows(dt, $table) {
		var key = 'darzi_just_delivered_orders';
		var list = [];
		try {
			list = JSON.parse(sessionStorage.getItem(key) || '[]');
		} catch (e) {
			list = [];
		}
		if (!Array.isArray(list) || !list.length) {
			return;
		}
		var want = {};
		list.forEach(function (id) {
			want[String(parseInt(id, 10) || 0)] = true;
		});
		delete want['0'];
		if (!Object.keys(want).length) {
			return;
		}
		var removeIdx = [];
		if (dt && dt.rows) {
			dt.rows({ search: 'none' }).every(function () {
				var node = this.node();
				if (!node || !node.cells || !node.cells.length) {
					return;
				}
				var orderText = String(node.cells[0].textContent || '').replace(/\D+/g, '');
				if (want[orderText]) {
					removeIdx.push(this.index());
				}
			});
			if (removeIdx.length) {
				dt.rows(removeIdx).remove().draw(false);
			}
		} else if ($table && $table.length) {
			$table.find('tbody tr').each(function () {
				var orderText = String($(this).find('td').first().text() || '').replace(/\D+/g, '');
				if (want[orderText]) {
					$(this).remove();
				}
			});
		}
	}

	window.initOrderReadyDataTable = function () {
		var $table = $('table#example.order-ready-table');
		if (!$table.length || !$.fn.DataTable) {
			return;
		}
		var $prevFilter = $table.closest('.dataTables_wrapper').find('.dataTables_filter input');
		var preserveVal = $prevFilter.length ? String($prevFilter.val() || '') : '';

		if ($.fn.DataTable.isDataTable($table[0])) {
			$table.DataTable().destroy();
		}
		var pageLen = parseInt($table.data('page-length'), 10) || 10;
		var seed = String($table.attr('data-od-dt-seed') || '');
		var formSelector = String($table.attr('data-search-form') || '#rd-ready-filter-form');
		var dt = $table.DataTable({
			pagingType: 'full_numbers',
			pageLength: pageLen,
			searching: true,
			searchDelay: 220
		});
		stripJustDeliveredReadyRows(dt, $table);
		var $filter = $table.closest('.dataTables_wrapper').find('.dataTables_filter input');
		if (preserveVal !== '' && !seed) {
			seed = preserveVal;
		}
		bindUniversalSearch({
			dt: dt,
			$filter: $filter,
			$table: $table,
			seed: seed,
			formSelector: formSelector,
			buildLookupUrl: function (lookup) {
				var params = new URLSearchParams();
				params.set('dt_q', lookup.value);
				params.set('via', 'dt');
				var base = $('#rd-ready-filter-form').attr('action') || window.location.pathname;
				return base + '?' + params.toString();
			},
			buildClearUrl: function () {
				var params = new URLSearchParams();
				appendFormFilters(params, formSelector, ['return_from', 'return_to']);
				var base = $('#rd-ready-filter-form').attr('action') || window.location.pathname;
				var q = params.toString();
				return q ? base + '?' + q : base;
			}
		});
	};

	function orderStatusFormAction() {
		var $form = $('#os-status-filter-form');
		return ($form.length && $form.attr('action')) || window.location.pathname;
	}

	function orderStatusScope() {
		var $scope = $('#os-scope-input');
		var v = $scope.length ? String($scope.val() || '').toLowerCase() : '';
		return v === 'delivered' ? 'delivered' : 'current';
	}

	function osCsrfFields() {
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

	function osReadFormFilters() {
		var $form = $('#os-status-filter-form');
		var out = {
			scope: orderStatusScope(),
			stage: '',
			return_from: '',
			return_to: '',
			dt_q: ''
		};
		if (!$form.length) {
			return out;
		}
		['stage', 'return_from', 'return_to', 'dt_q'].forEach(function (name) {
			var el = $form.find('[name="' + name + '"]');
			if (el.length) {
				out[name] = String(el.val() || '').replace(/^\s+|\s+$/g, '');
			}
		});
		out.scope = orderStatusScope();
		return out;
	}

	window.initOrderListDataTable = function () {
		var $table = $('table#example[data-order-list-table]');
		if (!$table.length || !$.fn.DataTable) {
			return;
		}

		var mySeq = ++orderListInitSeq;

		var $prevFilter = $table.closest('.dataTables_wrapper').find('.dataTables_filter input');
		var preserveVal = $prevFilter.length ? String($prevFilter.val() || '') : '';
		var preserveFocus = $prevFilter.length && document.activeElement === $prevFilter.get(0);
		var preserveStart =
			preserveFocus && typeof $prevFilter.get(0).selectionStart === 'number'
				? $prevFilter.get(0).selectionStart
				: null;
		var preserveEnd =
			preserveFocus && typeof $prevFilter.get(0).selectionEnd === 'number'
				? $prevFilter.get(0).selectionEnd
				: null;

		safeDestroyOrderListTable($table);
		if (mySeq !== orderListInitSeq) {
			return;
		}

		var viaDt = String($table.attr('data-os-via-dt') || '') === '1';
		var seed = String($table.attr('data-os-dt-seed') || '');
		if (!seed && preserveVal) {
			seed = preserveVal;
		}
		var sspUrl = String($table.attr('data-ssp-url') || '');
		var useSsp = String($table.attr('data-ssp')) === '1' && sspUrl !== '';

		function finishClient(dtOpts) {
			if (mySeq !== orderListInitSeq) {
				return null;
			}
			safeDestroyOrderListTable($table);
			if (mySeq !== orderListInitSeq) {
				return null;
			}
			var dt = $table.DataTable(
				$.extend(
					true,
					{
						pagingType: 'full_numbers',
						pageLength: 25,
						lengthMenu: [
							[10, 25, 50, 100],
							[10, 25, 50, 100]
						],
						searching: true,
						searchDelay: 60,
						ordering: true,
						order: [[3, 'asc']]
					},
					dtOpts || {}
				)
			);
			var $filter = $table.closest('.dataTables_wrapper').find('.dataTables_filter input');
			bindUniversalSearch({
				dt: dt,
				$filter: $filter,
				$table: $table,
				seed: viaDt ? seed : seed,
				formSelector: '#os-status-filter-form',
				buildLookupUrl: function (lookup) {
					var params = new URLSearchParams();
					params.set('scope', orderStatusScope());
					params.set('dt_q', lookup.value);
					params.set('via', 'dt');
					appendFormFilters(params, '#os-status-filter-form', ['stage']);
					return orderStatusFormAction() + '?' + params.toString();
				},
				buildClearUrl: function () {
					var params = new URLSearchParams();
					params.set('scope', orderStatusScope());
					appendFormFilters(params, '#os-status-filter-form', [
						'return_from',
						'return_to',
						'stage'
					]);
					return orderStatusFormAction() + '?' + params.toString();
				}
			});
			if (preserveFocus) {
				restoreFilterCaret($filter.get(0), preserveStart, preserveEnd);
			}
			return dt;
		}

		function startSsp(initialSearch) {
			if (mySeq !== orderListInitSeq) {
				return null;
			}
			markTableRefreshing($table, false);
			safeDestroyOrderListTable($table);
			if (mySeq !== orderListInitSeq) {
				return null;
			}

			var lastOsXhr = null;
			// Snapshot of last SSP search — progressive refine stays local when complete.
			var searchSnap = { q: '', rows: [], total: 0, complete: false };
			var sspPendingQ = '';
			var SEARCH_FETCH_LEN = 250;

			function rowMatchesQuery(row, q) {
				var needle = String(q || '')
					.replace(/^\s+|\s+$/g, '')
					.toLowerCase();
				if (!needle) {
					return true;
				}
				if (!row) {
					return false;
				}
				if (Object.prototype.toString.call(row) === '[object Array]') {
					return row
						.join(' ')
						.replace(/<[^>]+>/g, ' ')
						.replace(/\s+/g, ' ')
						.toLowerCase()
						.indexOf(needle) !== -1;
				}
				return String(row)
					.replace(/<[^>]+>/g, ' ')
					.toLowerCase()
					.indexOf(needle) !== -1;
			}

			function refineSnapRows(rows, q) {
				var list = rows || [];
				var out = [];
				for (var i = 0; i < list.length; i++) {
					if (rowMatchesQuery(list[i], q)) {
						out.push(list[i]);
					}
				}
				return out;
			}

			var dt = $table.DataTable({
				pagingType: 'full_numbers',
				pageLength: 25,
				lengthMenu: [
					[10, 25, 50, 100, 250],
					[10, 25, 50, 100, 250]
				],
				searching: true,
				searchDelay: 0,
				processing: false,
				serverSide: true,
				ordering: true,
				order: [[3, 'asc']],
				autoWidth: false,
				scrollX: true,
				columnDefs: [
					{ orderable: false, targets: 9 },
					{ className: 'dt-nowrap', targets: [0, 2, 3, 4, 6, 8] }
				],
				ajax: {
					url: sspUrl,
					type: 'POST',
					cache: false,
					data: function (d) {
						var csrf = osCsrfFields();
						Object.keys(csrf).forEach(function (k) {
							d[k] = csrf[k];
						});
						var f = osReadFormFilters();
						d.scope = f.scope;
						d.stage = f.stage;
						d.return_from = f.return_from;
						d.return_to = f.return_to;
						// While searching, pull a larger page so further keystrokes refine locally.
						var q = d.search && d.search.value != null ? String(d.search.value) : '';
						if (q.replace(/^\s+|\s+$/g, '') !== '') {
							d.length = Math.max(parseInt(d.length, 10) || 25, SEARCH_FETCH_LEN);
							d.start = 0;
						}
						sspPendingQ = q.replace(/^\s+|\s+$/g, '');
					},
					dataSrc: function (json) {
						markTableRefreshing($table, false);
						var rows = (json && json.data) || [];
						var filtered =
							json && json.recordsFiltered != null
								? parseInt(json.recordsFiltered, 10)
								: rows.length;
						if (isNaN(filtered)) {
							filtered = rows.length;
						}
						searchSnap = {
							q: sspPendingQ,
							rows: rows.slice(),
							total: filtered,
							complete: rows.length >= filtered
						};
						if (window.AppDataStore && typeof window.AppDataStore.set === 'function') {
							var f = osReadFormFilters();
							window.AppDataStore.set(
								'order_status:' + f.scope + ':' + (f.stage || ''),
								searchSnap,
								{ source: 'ssp' }
							);
						}
						return rows;
					},
					error: function (_xhr, textStatus) {
						markTableRefreshing($table, false);
						if (mySeq !== orderListInitSeq || textStatus === 'abort') {
							return;
						}
						// Keep current rows — do not destroy into empty client table.
						return;
					}
				},
				drawCallback: function () {
					markTableRefreshing($table, false);
					// Re-apply live query so last typed char stays filtered without a flash.
					var liveQ = '';
					try {
						liveQ = String(
							$table.closest('.dataTables_wrapper').find('.dataTables_filter input').val() || ''
						).replace(/^\s+|\s+$/g, '');
					} catch (errQ) {
						liveQ = '';
					}
					if (liveQ) {
						applyInstantDomFilter($table, liveQ);
					} else {
						clearInstantDomFilter($table);
					}
				}
			});
			$table.off('search.dt.DT');
			$table.off('preXhr.dt.osRefresh xhr.dt.osRefresh preXhr.dt.osAbort');
			$table.on('preXhr.dt.osAbort', function (_e, _settings, jqXhr) {
				if (lastOsXhr && lastOsXhr !== jqXhr && lastOsXhr.readyState !== 4) {
					try {
						lastOsXhr.abort();
					} catch (eAbort) {
						/* ignore */
					}
				}
				lastOsXhr = jqXhr;
			});
			markTableRefreshing($table, false);
			var $filter = $table.closest('.dataTables_wrapper').find('.dataTables_filter input');
			styleSearchInput($filter);
			$filter.attr('type', 'text');
			$filter.attr('id', 'os-ssp-live-search');
			$filter.attr('name', 'os_ssp_live_search');
			// Own live search — leave caret alone; do not pin focus on every redraw.
			$filter.off('keyup.DT search.DT input.DT paste.DT cut.DT keypress.DT');
			$filter.off('focus.osKeepFocus blur.osKeepFocus');
			if (initialSearch) {
				$filter.val(initialSearch);
				dt.search(initialSearch).draw();
			}
			$('#os-status-filter-form')
				.off('submit.osSspSearch')
				.on('submit.osSspSearch', function () {
					var $hidden = $(this).find('input[name="dt_q"]');
					if ($hidden.length) {
						$hidden.val(String($filter.val() || '').replace(/^\s+|\s+$/g, ''));
					}
				});
			var sspSearchTimer = null;
			var sspSearchSeq = 0;
			var sspLastSent = null;

			function fireSspSearch(raw) {
				if (!$.fn.DataTable.isDataTable($table[0])) {
					return;
				}
				if (sspLastSent === raw) {
					return;
				}
				sspLastSent = raw;
				// Keep current DOM filter until new rows paint (drawCallback re-applies).
				dt.search(raw).draw(false);
			}

			$filter.off('input.osSspDtq input.osSspLive keyup.osSspLive').on('input.osSspLive', function () {
				var raw = String($(this).val() || '').replace(/^\s+|\s+$/g, '');
				var $hidden = $('#os-dt-q-input');
				if ($hidden.length) {
					$hidden.val(raw);
				}
				// Instant local filter of currently loaded rows from the first character.
				applyInstantDomFilter($table, raw);
				clearTimeout(sspSearchTimer);
				var searchSeq = ++sspSearchSeq;

				// Progressive refine on a complete snapshot (e.g. 1234 → 12345): zero network wait.
				if (
					raw &&
					searchSnap.complete &&
					searchSnap.q &&
					raw.indexOf(searchSnap.q) === 0
				) {
					var refined = refineSnapRows(searchSnap.rows, raw);
					searchSnap = {
						q: raw,
						rows: refined,
						total: refined.length,
						complete: true
					};
					sspLastSent = raw;
					return;
				}

				// Cleared search or shorter/different query — sync with server.
				if (!raw) {
					searchSnap = { q: '', rows: [], total: 0, complete: false };
					sspSearchTimer = window.setTimeout(function () {
						if (searchSeq !== sspSearchSeq) {
							return;
						}
						fireSspSearch('');
					}, 0);
					return;
				}

				// New/incomplete search: fire immediately for digits (abort in-flight via preXhr).
				var digits = raw.replace(/\D/g, '');
				var isDigitQ = digits.length > 0 && digits.length === raw.replace(/\s+/g, '').length;
				var delay = isDigitQ ? 0 : raw.length <= 1 ? 60 : 30;
				sspSearchTimer = window.setTimeout(function () {
					if (searchSeq !== sspSearchSeq) {
						return;
					}
					fireSspSearch(raw);
				}, delay);
			});
			if (preserveFocus && preserveVal) {
				restoreFilterCaret($filter.get(0), preserveStart, preserveEnd);
			}
			// Stage change: reload SSP in place — no full page submit (list flicker).
			$('#os-filter-stage')
				.off('change.osSspStage')
				.on('change.osSspStage', function () {
					if ($.fn.DataTable.isDataTable($table[0])) {
						$table.DataTable().ajax.reload(null, false);
					}
				});
			return dt;
		}

		if (useSsp) {
			// Start SSP once. Do not paint cache then destroy/rebuild —
			// that race (plus ajax double-init) duplicated Order # cells/rows until hard refresh.
			startSsp(seed || '');
			return;
		}

		// Legacy non-SSP fallback (should not hit for Order Status shell).
		finishClient({});
	};
})(window, window.jQuery);
