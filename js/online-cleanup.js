/**
 * One-shot purge of legacy offline Service Workers + Cache API.
 * Keeps the live ERP on the network after offline architecture removal.
 */
(function () {
	'use strict';

	var RELOAD_KEY = 'darzi_online_cleanup_reloaded_v1';
	var DONE_KEY = 'darzi_online_cleanup_done_v1';

	function alreadyDone() {
		try {
			return localStorage.getItem(DONE_KEY) === '1';
		} catch (err) {
			return false;
		}
	}

	function markDone() {
		try {
			localStorage.setItem(DONE_KEY, '1');
		} catch (err) {
			/* ignore */
		}
	}

	function wipeCaches() {
		if (!window.caches || !caches.keys) {
			return Promise.resolve();
		}
		return caches
			.keys()
			.then(function (keys) {
				return Promise.all(
					(keys || []).map(function (k) {
						return caches.delete(k);
					})
				);
			})
			.catch(function () {
				return null;
			});
	}

	function deleteOfflineIndexedDb() {
		if (!window.indexedDB || typeof indexedDB.deleteDatabase !== 'function') {
			return Promise.resolve();
		}
		return new Promise(function (resolve) {
			try {
				var req = indexedDB.deleteDatabase('darzi_erp_offline');
				req.onsuccess = function () {
					resolve();
				};
				req.onerror = function () {
					resolve();
				};
				req.onblocked = function () {
					resolve();
				};
			} catch (err) {
				resolve();
			}
		});
	}

	function unregisterWorkers() {
		if (!('serviceWorker' in navigator) || !navigator.serviceWorker.getRegistrations) {
			return Promise.resolve(false);
		}
		var hadController = !!navigator.serviceWorker.controller;
		return navigator.serviceWorker
			.getRegistrations()
			.then(function (regs) {
				var hadRegs = regs && regs.length > 0;
				return Promise.all(
					(regs || []).map(function (reg) {
						return reg.unregister();
					})
				).then(function () {
					return hadController || hadRegs;
				});
			})
			.catch(function () {
				return false;
			});
	}

	if (alreadyDone()) {
		return;
	}

	unregisterWorkers()
		.then(function (hadSw) {
			return wipeCaches()
				.then(deleteOfflineIndexedDb)
				.then(function () {
					return hadSw;
				});
		})
		.then(function (hadSw) {
			markDone();
			if (!hadSw) {
				return;
			}
			try {
				if (sessionStorage.getItem(RELOAD_KEY) === '1') {
					return;
				}
				sessionStorage.setItem(RELOAD_KEY, '1');
			} catch (err) {
				/* ignore */
			}
			window.location.reload();
		});
})();
