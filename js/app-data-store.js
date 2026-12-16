/**
 * Session in-memory data store for the online ERP.
 * Reuses loaded datasets across screens without IndexedDB / offline persistence.
 * Cleared on logout.
 */
(function (window) {
	'use strict';

	var STORE_KEY = '__darziAppDataStore';
	var TTL_DEFAULT_MS = 5 * 60 * 1000;

	function now() {
		return Date.now();
	}

	function emptyBag() {
		return {
			entries: Object.create(null),
			userKey: null
		};
	}

	function bag() {
		if (!window[STORE_KEY]) {
			window[STORE_KEY] = emptyBag();
		}
		return window[STORE_KEY];
	}

	function normalizeKey(key) {
		return String(key || '').replace(/^\s+|\s+$/g, '');
	}

	function isFresh(entry, maxAgeMs) {
		if (!entry) {
			return false;
		}
		var age = typeof maxAgeMs === 'number' ? maxAgeMs : TTL_DEFAULT_MS;
		if (age <= 0) {
			return true;
		}
		return now() - entry.at <= age;
	}

	var Api = {
		TTL_DEFAULT_MS: TTL_DEFAULT_MS,

		setUser: function (userKey) {
			var b = bag();
			var next = userKey == null || userKey === '' ? null : String(userKey);
			if (b.userKey && next && b.userKey !== next) {
				b.entries = Object.create(null);
			}
			b.userKey = next;
		},

		getUser: function () {
			return bag().userKey;
		},

		set: function (key, value, meta) {
			var k = normalizeKey(key);
			if (!k) {
				return;
			}
			bag().entries[k] = {
				value: value,
				at: now(),
				meta: meta || null
			};
		},

		get: function (key, maxAgeMs) {
			var k = normalizeKey(key);
			if (!k) {
				return undefined;
			}
			var entry = bag().entries[k];
			if (!isFresh(entry, maxAgeMs)) {
				return undefined;
			}
			return entry.value;
		},

		has: function (key, maxAgeMs) {
			return typeof Api.get(key, maxAgeMs) !== 'undefined';
		},

		invalidate: function (keyOrPrefix) {
			var b = bag();
			var needle = normalizeKey(keyOrPrefix);
			if (!needle) {
				return;
			}
			if (Object.prototype.hasOwnProperty.call(b.entries, needle)) {
				delete b.entries[needle];
				return;
			}
			Object.keys(b.entries).forEach(function (k) {
				if (k.indexOf(needle) === 0) {
					delete b.entries[k];
				}
			});
		},

		clear: function () {
			var b = bag();
			b.entries = Object.create(null);
		},

		clearAll: function () {
			window[STORE_KEY] = emptyBag();
		},

		/**
		 * Case-insensitive substring filter for array-of-objects or array-of-arrays.
		 */
		filterRows: function (rows, query, fields) {
			var q = String(query || '')
				.replace(/^\s+|\s+$/g, '')
				.toLowerCase();
			if (!q) {
				return rows || [];
			}
			var list = rows || [];
			var fieldList = fields && fields.length ? fields : null;
			return list.filter(function (row) {
				if (row == null) {
					return false;
				}
				if (typeof row === 'string' || typeof row === 'number') {
					return String(row).toLowerCase().indexOf(q) !== -1;
				}
				if (Object.prototype.toString.call(row) === '[object Array]') {
					return row
						.join(' ')
						.toLowerCase()
						.indexOf(q) !== -1;
				}
				if (fieldList) {
					for (var i = 0; i < fieldList.length; i++) {
						var v = row[fieldList[i]];
						if (v != null && String(v).toLowerCase().indexOf(q) !== -1) {
							return true;
						}
					}
					return false;
				}
				try {
					return JSON.stringify(row).toLowerCase().indexOf(q) !== -1;
				} catch (err) {
					return false;
				}
			});
		}
	};

	window.AppDataStore = Api;

	document.addEventListener(
		'click',
		function (event) {
			var link = event.target && event.target.closest ? event.target.closest('a[data-app-logout="true"]') : null;
			if (!link) {
				return;
			}
			Api.clearAll();
		},
		true
	);
})(window);
