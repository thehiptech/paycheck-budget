/* The service worker. It keeps one "no connection" screen and nothing else:
   budget pages hold private figures and are never stored on the device. */
const CACHE = 'budget-offline-v1';
const OFFLINE = new URL('offline.html', self.location).pathname;
const SHELL = [OFFLINE, ...['assets/budget.css?v=1', 'assets/icon-192.png']
    .map((p) => { const u = new URL(p, self.location); return u.pathname + u.search; })];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(caches.keys()
        .then((names) => Promise.all(names.filter((n) => n.startsWith('budget-') && n !== CACHE).map((n) => caches.delete(n))))
        .then(() => self.clients.claim()));
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);
    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE)));
    } else if (SHELL.includes(url.pathname + url.search)) {
        event.respondWith(fetch(request).catch(() => caches.match(request)));
    }
});
