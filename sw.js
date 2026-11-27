const SW_VERSION = 'v9';
const STATIC_CACHE = `mys-attendance-static-${SW_VERSION}`;
const RUNTIME_CACHE = `mys-attendance-runtime-${SW_VERSION}`;
const STATIC_ASSETS = [
    './',
    './index.php',
    './admin.php',
    './assets/styles.css?v=20261126-1',
    './assets/offline-sync.js?v=20261126-1',
    './assets/app-icon.svg',
    './manifest.webmanifest'
];

try {
    importScripts('./assets/offline-sync.js');
} catch (_) {
    // Fallback if script cannot be imported; window clients will still handle SYNC_QUEUE.
}

function isCacheableResponse(response) {
    return response && response.ok && response.status < 400;
}

function isClockHomePath(pathname) {
    return pathname === '/'
        || pathname.endsWith('/index.php')
        || pathname.endsWith('/attendance/')
        || pathname.endsWith('/attendance');
}

async function broadcastMessage(message) {
    const clients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });

    for (const client of clients) {
        client.postMessage(message);
    }
}

async function runBackgroundSync() {
    if (self.MYSOfflineSync && typeof self.MYSOfflineSync.syncBatches === 'function') {
        try {
            const summary = await self.MYSOfflineSync.syncBatches({
                syncUrl: './sync.php',
                batchSize: 5
            });

            await broadcastMessage({
                type: 'SYNC_COMPLETED',
                synced: summary.syncedRecords.length,
                remaining: summary.remainingCount,
                failed: summary.failedResults.length
            });

            if (summary.networkError && summary.remainingCount > 0) {
                throw new Error(summary.networkError);
            }
            return;
        } catch (error) {
            await broadcastMessage({ type: 'SYNC_QUEUE' });
            throw error;
        }
    }

    await broadcastMessage({ type: 'SYNC_QUEUE' });
}

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const cache = await caches.open(STATIC_CACHE);
        await cache.addAll(STATIC_ASSETS);
        await self.skipWaiting();
    })());
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const keys = await caches.keys();
        const allowList = new Set([STATIC_CACHE, RUNTIME_CACHE]);

        await Promise.all(keys
            .filter((key) => !allowList.has(key))
            .map((key) => caches.delete(key)));

        await self.clients.claim();
    })());
});

self.addEventListener('message', (event) => {
    if (!event.data || typeof event.data !== 'object') {
        return;
    }

    if (event.data.type === 'SKIP_WAITING') {
        self.skipWaiting();
    }

    if (event.data.type === 'SYNC_QUEUE') {
        event.waitUntil(runBackgroundSync().catch(() => {}));
    }
});

self.addEventListener('sync', (event) => {
    if (event.tag !== 'attendance-sync') {
        return;
    }

    event.waitUntil(runBackgroundSync());
});

self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);

    if (request.method !== 'GET' || url.origin !== self.location.origin) {
        return;
    }

    // HTML navigation: network first with cached clock shell fallback.
    // Only cache the clock screen itself (never overwrite index.php with admin pages).
    if (request.mode === 'navigate') {
        event.respondWith((async () => {
            try {
                const response = await fetch(request, { cache: 'no-store' });

                if (isCacheableResponse(response) && isClockHomePath(url.pathname)) {
                    const cache = await caches.open(RUNTIME_CACHE);
                    cache.put('./index.php', response.clone());
                }

                return response;
            } catch (error) {
                if (isClockHomePath(url.pathname)) {
                    const runtimeMatch = await caches.match('./index.php');
                    if (runtimeMatch) {
                        return runtimeMatch;
                    }
                }
                const fallback = await caches.match(request) || await caches.match('./index.php');
                return fallback || Response.error();
            }
        })());
        return;
    }

    const isStaticAsset = /\.(?:css|js|svg|png|jpg|jpeg|webp|gif|woff2?)$/i.test(url.pathname)
        || url.pathname.endsWith('/manifest.webmanifest');

    // Static assets: stale-while-revalidate for fast startup and offline reliability.
    if (isStaticAsset) {
        event.respondWith((async () => {
            const cache = await caches.open(STATIC_CACHE);
            const cached = await cache.match(request);
            const networkPromise = fetch(request)
                .then((response) => {
                    if (isCacheableResponse(response)) {
                        cache.put(request, response.clone());
                    }
                    return response;
                })
                .catch(() => null);

            if (cached) {
                event.waitUntil(networkPromise);
                return cached;
            }

            const network = await networkPromise;
            return network || Response.error();
        })());
        return;
    }

    // Dynamic same-origin requests must not fall back to cached PHP/API data.
});
