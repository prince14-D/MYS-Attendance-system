/**
 * Shared IndexedDB offline storage & batched sync engine for MYS Attendance.
 * Works in both window context (index.php) and Service Worker context (sw.js).
 */
(function (globalScope) {
    'use strict';

    const DB_NAME = 'mys_attendance_offline_v1';
    const DB_VERSION = 1;
    const QUEUE_STORE = 'queue';
    const META_STORE = 'meta';
    const LEGACY_LOCALSTORAGE_KEY = 'mys_attendance_offline_queue';
    const DEFAULT_BATCH_SIZE = 5;
    const SYNC_TIMEOUT_MS = 20000;

    let dbPromise = null;

    function openDb() {
        if (dbPromise) {
            return dbPromise;
        }

        dbPromise = new Promise((resolve, reject) => {
            if (!globalScope.indexedDB) {
                reject(new Error('IndexedDB is not supported in this browser.'));
                return;
            }

            const request = globalScope.indexedDB.open(DB_NAME, DB_VERSION);

            request.onupgradeneeded = (event) => {
                const db = event.target.result;
                if (!db.objectStoreNames.contains(QUEUE_STORE)) {
                    const store = db.createObjectStore(QUEUE_STORE, { keyPath: 'id' });
                    store.createIndex('recorded_at', 'recorded_at', { unique: false });
                }
                if (!db.objectStoreNames.contains(META_STORE)) {
                    db.createObjectStore(META_STORE, { keyPath: 'key' });
                }
            };

            request.onsuccess = () => resolve(request.result);
            request.onerror = () => {
                dbPromise = null;
                reject(request.error || new Error('Failed to open offline database.'));
            };
        });

        return dbPromise;
    }

    function sortQueueItems(items) {
        return items.slice().sort((a, b) => {
            const aTime = Date.parse(a?.recorded_at || '') || 0;
            const bTime = Date.parse(b?.recorded_at || '') || 0;
            if (aTime !== bTime) {
                return aTime - bTime;
            }
            if (a?.action !== b?.action) {
                if (a?.action === 'clock_in') return -1;
                if (b?.action === 'clock_in') return 1;
            }
            return String(a?.id || '').localeCompare(String(b?.id || ''));
        });
    }

    async function migrateFromLocalStorage() {
        if (typeof globalScope.localStorage === 'undefined') {
            return 0;
        }

        let legacyRaw = null;
        try {
            legacyRaw = globalScope.localStorage.getItem(LEGACY_LOCALSTORAGE_KEY);
        } catch (_) {
            return 0;
        }

        if (!legacyRaw) {
            return 0;
        }

        let parsed = [];
        try {
            const candidate = JSON.parse(legacyRaw);
            if (Array.isArray(candidate)) {
                parsed = candidate;
            }
        } catch (_) {
            return 0;
        }

        if (parsed.length === 0) {
            try {
                globalScope.localStorage.removeItem(LEGACY_LOCALSTORAGE_KEY);
            } catch (_) {}
            return 0;
        }

        const db = await openDb();
        await new Promise((resolve, reject) => {
            const tx = db.transaction(QUEUE_STORE, 'readwrite');
            const store = tx.objectStore(QUEUE_STORE);
            parsed.forEach((item) => {
                if (item && item.id) {
                    store.put(item);
                }
            });
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error);
        });

        try {
            globalScope.localStorage.removeItem(LEGACY_LOCALSTORAGE_KEY);
        } catch (_) {}

        return parsed.length;
    }

    async function getQueue() {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(QUEUE_STORE, 'readonly');
            const req = tx.objectStore(QUEUE_STORE).getAll();
            req.onsuccess = () => resolve(sortQueueItems(req.result || []));
            req.onerror = () => reject(req.error);
        });
    }

    async function addRecord(record) {
        const db = await openDb();
        const item = Object.assign({
            attempts: 0,
            last_error: '',
            created_at: new Date().toISOString()
        }, record);

        return new Promise((resolve, reject) => {
            const tx = db.transaction(QUEUE_STORE, 'readwrite');
            tx.objectStore(QUEUE_STORE).put(item);
            tx.oncomplete = () => resolve(item);
            tx.onerror = () => reject(tx.error);
        });
    }

    async function removeRecords(ids) {
        if (!Array.isArray(ids) || ids.length === 0) {
            return;
        }
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(QUEUE_STORE, 'readwrite');
            const store = tx.objectStore(QUEUE_STORE);
            ids.forEach((id) => store.delete(id));
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error);
        });
    }

    async function updateRecordError(id, errorMessage) {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(QUEUE_STORE, 'readwrite');
            const store = tx.objectStore(QUEUE_STORE);
            const getReq = store.get(id);
            getReq.onsuccess = () => {
                const record = getReq.result;
                if (record) {
                    record.attempts = Number(record.attempts || 0) + 1;
                    record.last_error = String(errorMessage || '');
                    record.last_attempt_at = new Date().toISOString();
                    store.put(record);
                }
            };
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error);
        });
    }

    async function saveMeta(key, value) {
        try {
            const db = await openDb();
            await new Promise((resolve, reject) => {
                const tx = db.transaction(META_STORE, 'readwrite');
                tx.objectStore(META_STORE).put({ key, value, updated_at: new Date().toISOString() });
                tx.oncomplete = () => resolve();
                tx.onerror = () => reject(tx.error);
            });
        } catch (_) {
            // Non-fatal cache write error.
        }
    }

    async function loadMeta(key) {
        try {
            const db = await openDb();
            return await new Promise((resolve, reject) => {
                const tx = db.transaction(META_STORE, 'readonly');
                const req = tx.objectStore(META_STORE).get(key);
                req.onsuccess = () => resolve(req.result ? req.result.value : null);
                req.onerror = () => reject(req.error);
            });
        } catch (_) {
            return null;
        }
    }

    function isAlreadyRecordedMessage(message) {
        const normalized = String(message || '').toLowerCase();
        return normalized.includes('already clocked in') || normalized.includes('already clocked out');
    }

    async function fetchWithTimeout(url, options, timeoutMs) {
        const controller = new AbortController();
        const timerId = setTimeout(() => controller.abort(), timeoutMs);
        try {
            return await fetch(url, Object.assign({}, options, { signal: controller.signal }));
        } finally {
            clearTimeout(timerId);
        }
    }

    async function syncBatches(options) {
        const syncUrl = (options && options.syncUrl) || 'sync.php';
        const batchSize = Math.max(1, Number((options && options.batchSize) || DEFAULT_BATCH_SIZE));
        const onBatchProgress = options && typeof options.onBatchProgress === 'function' ? options.onBatchProgress : null;

        const queue = await getQueue();
        if (queue.length === 0) {
            return {
                syncedRecords: [],
                alreadyRecorded: [],
                failedResults: [],
                remainingCount: 0,
                networkError: null
            };
        }

        const syncedRecords = [];
        const alreadyRecorded = [];
        const failedResults = [];
        let networkError = null;

        for (let offset = 0; offset < queue.length; offset += batchSize) {
            const batch = queue.slice(offset, offset + batchSize);
            const batchById = new Map(batch.map((record) => [record.id, record]));

            let response;
            try {
                response = await fetchWithTimeout(syncUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ records: batch }),
                    cache: 'no-store'
                }, SYNC_TIMEOUT_MS);
            } catch (error) {
                networkError = error && error.name === 'AbortError'
                    ? 'Connection timed out while syncing.'
                    : 'No internet connection or server unreachable.';
                break;
            }

            const responseText = await response.text();
            let payload = null;
            try {
                payload = JSON.parse(responseText);
            } catch (_) {
                payload = null;
            }

            if (!response.ok || !Array.isArray(payload?.results)) {
                networkError = payload?.message || `Server returned HTTP ${response.status}.`;
                break;
            }

            const completedIds = [];
            for (const result of payload.results) {
                const record = batchById.get(result.id);
                if (result.ok) {
                    completedIds.push(result.id);
                    if (record) {
                        syncedRecords.push(record);
                    }
                } else if (isAlreadyRecordedMessage(result.message || '')) {
                    completedIds.push(result.id);
                    if (record) {
                        alreadyRecorded.push(record);
                    }
                } else {
                    failedResults.push(result);
                    if (result.id) {
                        await updateRecordError(result.id, result.message || 'Rejected by server.');
                    }
                }
            }

            if (completedIds.length > 0) {
                await removeRecords(completedIds);
            }

            if (onBatchProgress) {
                const remainingNow = (await getQueue()).length;
                onBatchProgress({
                    syncedCount: syncedRecords.length,
                    remainingCount: remainingNow
                });
            }
        }

        const remainingQueue = await getQueue();

        return {
            syncedRecords,
            alreadyRecorded,
            failedResults,
            remainingCount: remainingQueue.length,
            networkError
        };
    }

    globalScope.MYSOfflineSync = {
        openDb,
        migrateFromLocalStorage,
        getQueue,
        addRecord,
        removeRecords,
        updateRecordError,
        saveMeta,
        loadMeta,
        isAlreadyRecordedMessage,
        syncBatches
    };
})(typeof self !== 'undefined' ? self : window);
