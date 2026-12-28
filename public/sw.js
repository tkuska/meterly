// Only the public, self-contained offline page belongs in Cache Storage.
const offlineCache = 'meterly-offline-v1';
const offlinePage = '/offline.html';

self.addEventListener('install', event => {
    event.waitUntil(caches.open(offlineCache).then(cache => cache.add(
        new Request(offlinePage, { cache: 'reload', credentials: 'omit', redirect: 'error' })
    )));
});

self.addEventListener('activate', event => {
    event.waitUntil((async () => {
        const keys = await caches.keys();
        await Promise.all(keys
            .filter(key => key.startsWith('meterly-offline-') && key !== offlineCache)
            .map(key => caches.delete(key)));
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', event => {
    const request = event.request;
    if (request.method !== 'GET' || request.mode !== 'navigate'
        || new URL(request.url).origin !== self.location.origin) {
        return;
    }

    // Keep redirects, HTTP errors and access checks under Symfony's control.
    event.respondWith(fetch(request).catch(() => caches.match(offlinePage, { cacheName: offlineCache })));
});
