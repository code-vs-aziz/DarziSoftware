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

	function isOfflineNow() {
		return (
			window.DarziOffline &&
			window.DarziOffline.connectivity &&
			!window.DarziOffline.connectivity.isOnline()
		);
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
		// Digits: start lookup after 2 chars (order/naap/phone partial).
		if (digits.length >= 2 && digits.length === raw.replace(/\s+/g, '').length) {
			return { field: 'dt_q', value: digits };
		}
		if (raw.length >= 2) {
			return { field: 'dt_q', value: raw };
		}
		return null;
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
	 *   - local matches === 0 (and expandFromCache also found nothing), OR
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
		var offlineLookup = opts.offlineLookup;
		var expandFromCache = opts.expandFromCache;
		if (!dt || !$filter || !$filter.length) {
			return;
		}

		styleSearchInput($filter);

		var suppressInput = false;
		var lookupTimer = null;
		var lookupSeq = 0;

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

		function goLookup(lookup, optsGo) {
			optsGo = optsGo || {};
			if (!lookup) {
				return;
			}
			if (isOfflineNow()) {
				if (typeof offlineLookup === 'function') {
					offlineLookup(lookup);
				}
				return;
			}

			var url = typeof buildLookupUrl === 'function' ? buildLookupUrl(lookup) : null;
			if (!url) {
				return;
			}

			// Prefer IndexedDB expansion before a soft server round-trip.
			if (!optsGo.skipCache && typeof expandFromCache === 'function') {
				var mySeq = ++lookupSeq;
				markTableRefreshing($table, true);
				Promise.resolve(expandFromCache(lookup))
					.then(function (found) {
						if (mySeq !== lookupSeq) {
							return;
						}
						if (found) {
							// Cache painted matches — still soft-refresh in background for freshness.
							markTableRefreshing($table, true);
							softNavigate(url);
							return;
						}
						softNavigate(url);
					})
					.catch(function () {
						if (mySeq !== lookupSeq) {
							return;
						}
						softNavigate(url);
					});
				return;
			}

			markTableRefreshing($table, true);
			softNavigate(url);
		}

		function goClear() {
			if (isOfflineNow()) {
				applyClientSearch('');
				return;
			}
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
			// Enter always expands beyond the local page (cache → soft server).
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
			// Local-first: only hit server/cache expand when visible rows have no match.
			if (localCount > 0) {
				return;
			}
			var delay = isOfflineNow() ? 60 : 100;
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
			}, delay);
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
			expandFromCache: function (lookup) {
				if (
					!window.DarziOffline ||
					!window.DarziOffline.lists ||
					typeof window.DarziOffline.lists.expandReadyFromCache !== 'function'
				) {
					return Promise.resolve(false);
				}
				return window.DarziOffline.lists.expandReadyFromCache(lookup.value);
			},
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

	function osCacheRowsToDtData(rows) {
		return (rows || []).map(function (r) {
			var status = String((r && r.status_label) || (r && r.stage) || '');
			return [
				String((r && r.order_display) || (r && r.order_no) || ''),
				String((r && r.emp_name) || ''),
				String((r && r.entry_date) || ''),
				String((r && r.return_date) || ''),
				String((r && r.phone) || ''),
				String((r && r.customer) || ''),
				String((r && r.naap_no) || ''),
				String((r && r.remarks) || ''),
				status,
				''
			];
		});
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
		var offline = isOfflineNow();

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
				offlineLookup: function (lookup) {
					if (
						window.DarziOffline &&
						window.DarziOffline.lists &&
						typeof window.DarziOffline.lists.applyOrderStatusFilters === 'function'
					) {
						window.DarziOffline.lists.applyOrderStatusFilters(
							orderStatusScope(),
							{
								customer_name: '',
								order_no: '',
								naap_no: '',
								mobile_no: '',
								stage: '',
								dt_q: lookup.value
							},
							{ keepSearch: String(lookup.value || '') }
						);
					}
				},
				expandFromCache: function (lookup) {
					if (
						!window.DarziOffline ||
						!window.DarziOffline.lists ||
						typeof window.DarziOffline.lists.expandOrderStatusFromCache !== 'function'
					) {
						return Promise.resolve(false);
					}
					return window.DarziOffline.lists.expandOrderStatusFromCache(
						orderStatusScope(),
						lookup.value
					);
				},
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
			// Clear any stuck indicator left on parents before re-init.
			markTableRefreshing($table, false);
			safeDestroyOrderListTable($table);
			if (mySeq !== orderListInitSeq) {
				return null;
			}
			var keepSearchFocus = !!preserveFocus;
			var searchBlurTimer = null;
			var savedCaret = {
				start: preserveStart,
				end: preserveEnd
			};

			function osFilterEl() {
				return $table.closest('.dataTables_wrapper').find('.dataTables_filter input').get(0);
			}

			function pinOsSearchFocus() {
				if (!keepSearchFocus) {
					return;
				}
				var el = osFilterEl();
				if (!el) {
					return;
				}
				var start =
					typeof el.selectionStart === 'number' && document.activeElement === el
						? el.selectionStart
						: savedCaret.start;
				var end =
					typeof el.selectionEnd === 'number' && document.activeElement === el
						? el.selectionEnd
						: savedCaret.end;
				if (start === null || typeof start !== 'number') {
					start = String(el.value || '').length;
				}
				if (end === null || typeof end !== 'number') {
					end = start;
				}
				restoreFilterCaret(el, start, end);
			}

			var dt = $table.DataTable({
				pagingType: 'full_numbers',
				pageLength: 25,
				lengthMenu: [
					[10, 25, 50, 100],
					[10, 25, 50, 100]
				],
				searching: true,
				searchDelay: 50,
				// No "Processing..." overlay / blue line on live search — feels sticky and noisy.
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
						d._ts = Date.now();
					},
					dataSrc: function (json) {
						markTableRefreshing($table, false);
						return (json && json.data) || [];
					},
					error: function () {
						markTableRefreshing($table, false);
						if (mySeq !== orderListInitSeq) {
							return;
						}
						if (
							window.DarziOffline &&
							window.DarziOffline.lists &&
							typeof window.DarziOffline.lists.orderStatusRows === 'function'
						) {
							window.DarziOffline.lists.orderStatusRows(orderStatusScope()).then(function (rows) {
								if (mySeq !== orderListInitSeq) {
									return;
								}
								finishClient({
									serverSide: false,
									processing: false,
									data: osCacheRowsToDtData(rows)
								});
							});
						}
					}
				},
				drawCallback: function () {
					markTableRefreshing($table, false);
					// Keep typing focus after every SSP redraw / "loading" paint.
					window.requestAnimationFrame(function () {
						pinOsSearchFocus();
					});
				}
			});
			// Keep indicators cleared — do not flash blue line on every search XHR.
			$table.off('preXhr.dt.osRefresh xhr.dt.osRefresh preXhr.dt.osKeepFocus xhr.dt.osKeepFocus');
			markTableRefreshing($table, false);
			var $filter = $table.closest('.dataTables_wrapper').find('.dataTables_filter input');
			styleSearchInput($filter);
			$filter.attr('id', 'os-ssp-live-search');
			$filter.attr('name', 'os_ssp_live_search');
			// Own live search — avoid DataTables default debounce stacking a second request.
			$filter.off('keyup.DT search.DT input.DT paste.DT cut.DT keypress.DT');
			$filter
				.off('focus.osKeepFocus blur.osKeepFocus')
				.on('focus.osKeepFocus', function () {
					clearTimeout(searchBlurTimer);
					keepSearchFocus = true;
					var el = this;
					if (typeof el.selectionStart === 'number') {
						savedCaret.start = el.selectionStart;
						savedCaret.end = el.selectionEnd;
					}
				})
				.on('blur.osKeepFocus', function () {
					clearTimeout(searchBlurTimer);
					// Delay: SSP draw can blur briefly — only drop pin if user truly left.
					searchBlurTimer = window.setTimeout(function () {
						var el = osFilterEl();
						if (el && document.activeElement === el) {
							keepSearchFocus = true;
							return;
						}
						keepSearchFocus = false;
					}, 120);
				});
			$table.on('preXhr.dt.osKeepFocus', function () {
				var el = osFilterEl();
				if (el && document.activeElement === el) {
					keepSearchFocus = true;
					if (typeof el.selectionStart === 'number') {
						savedCaret.start = el.selectionStart;
						savedCaret.end = el.selectionEnd;
					}
				}
			});
			$table.on('xhr.dt.osKeepFocus', function () {
				window.requestAnimationFrame(function () {
					pinOsSearchFocus();
				});
			});
			if (initialSearch) {
				$filter.val(initialSearch);
				keepSearchFocus = true;
				dt.search(initialSearch).draw();
			}
			// Keep hidden dt_q in sync for form submits (scope / dates / stage).
			$('#os-status-filter-form')
				.off('submit.osSspSearch')
				.on('submit.osSspSearch', function () {
					var $hidden = $(this).find('input[name="dt_q"]');
					if ($hidden.length) {
						$hidden.val(String($filter.val() || '').replace(/^\s+|\s+$/g, ''));
					}
				});
			// Live filter while typing — ONE handler only (double namespace = double XHR).
			var sspSearchTimer = null;
			var sspSearchSeq = 0;
			var sspLastSent = null;
			$filter.off('input.osSspDtq input.osSspLive keyup.osSspLive').on('input.osSspLive', function () {
				keepSearchFocus = true;
				clearTimeout(searchBlurTimer);
				var el = this;
				if (typeof el.selectionStart === 'number') {
					savedCaret.start = el.selectionStart;
					savedCaret.end = el.selectionEnd;
				}
				var raw = String($(this).val() || '').replace(/^\s+|\s+$/g, '');
				var $hidden = $('#os-dt-q-input');
				if ($hidden.length) {
					$hidden.val(raw);
				}
				clearTimeout(sspSearchTimer);
				var mySeq = ++sspSearchSeq;
				var digits = raw.replace(/\D/g, '');
				var digitLen = digits.length;
				var looksPhone = digitLen >= 3 && (digits.charAt(0) === '0' || digitLen >= 7);
				// Wait for typing pause — phone numbers especially (avoids 10+ queued SSP hits).
				var delay = looksPhone ? 280 : digitLen >= 3 || raw.length >= 3 ? 160 : 220;
				sspSearchTimer = window.setTimeout(function () {
					if (mySeq !== sspSearchSeq) {
						return;
					}
					if (!$.fn.DataTable.isDataTable($table[0])) {
						return;
					}
					if (sspLastSent === raw) {
						return;
					}
					sspLastSent = raw;
					keepSearchFocus = true;
					var live = osFilterEl();
					if (live && typeof live.selectionStart === 'number') {
						savedCaret.start = live.selectionStart;
						savedCaret.end = live.selectionEnd;
					}
					dt.search(raw).draw(false);
					pinOsSearchFocus();
				}, delay);
			});
			if (preserveFocus || initialSearch) {
				keepSearchFocus = true;
				restoreFilterCaret($filter.get(0), preserveStart, preserveEnd);
			}
			return dt;
		}

		if (useSsp && offline) {
			if (
				window.DarziOffline &&
				window.DarziOffline.lists &&
				typeof window.DarziOffline.lists.orderStatusRows === 'function'
			) {
				window.DarziOffline.lists.orderStatusRows(orderStatusScope()).then(function (rows) {
					if (mySeq !== orderListInitSeq) {
						return;
					}
					var q = String(seed || '').toLowerCase();
					var filtered = rows || [];
					if (q) {
						filtered = filtered.filter(function (r) {
							var blob = [
								r.order_no,
								r.order_display,
								r.phone,
								r.customer,
								r.naap_no,
								r.emp_name,
								r.status_label
							]
								.join(' ')
								.toLowerCase();
							return blob.indexOf(q) !== -1;
						});
					}
					finishClient({
						serverSide: false,
						processing: false,
						data: osCacheRowsToDtData(filtered)
					});
				});
				return;
			}
			finishClient({ data: [] });
			return;
		}

		if (useSsp && !offline) {
			// Online: start SSP once. Do not paint IndexedDB then destroy/rebuild —
			// that race (plus ajax double-init) duplicated Order # cells/rows until hard refresh.
			startSsp(seed || '');
			return;
		}

		// Legacy non-SSP fallback (should not hit for Order Status shell).
		finishClient({});
	};
})(window, window.jQuery);
