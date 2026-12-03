/*
 * The scan station's service worker (P3). It exists so the station page and its scripts open with no signal. It only ever answers: the station page
 * (network first, the last good copy when offline) and the built files, fonts and images (cache first). It never touches the manifest, the sync, photographs or
 * any other request, so nothing it keeps can go stale in a way that matters. Scope is /verification/.
 */
const VERSION = 'station-v1';
const PAGES = VERSION + '-pages';
const FILES = VERSION + '-files';

self.addEventListener('install', () => self.skipWaiting());

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        for (const name of await caches.keys()) if (!name.startsWith(VERSION)) await caches.delete(name);
        await self.clients.claim();
    })());
});

const stationPage = (url) => /^\/verification\/\d+\/station\/?$/.test(url.pathname);
const staticFile = (url) => /^\/(build|dot-ui|images|fonts)\//.test(url.pathname);

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    if (request.mode === 'navigate' && stationPage(url)) {
        event.respondWith((async () => {
            const cache = await caches.open(PAGES);
            try {
                const fresh = await fetch(request);
                if (fresh.ok) cache.put(request, fresh.clone());
                return fresh;
            } catch {
                const kept = await cache.match(request);
                return kept ?? new Response('The scan station has not been opened on this device while online yet. Open it once with a signal, then it works without one.', { status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' } });
            }
        })());
        return;
    }

    if (staticFile(url)) {
        event.respondWith((async () => {
            const cache = await caches.open(FILES);
            const kept = await cache.match(request);
            if (kept) return kept;
            const fresh = await fetch(request);
            if (fresh.ok) cache.put(request, fresh.clone());
            return fresh;
        })());
    }
});
