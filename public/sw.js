// Caches built assets and an offline page only. Guest, booking and financial pages are never stored on the device.
const V = 'erp-v1';
self.addEventListener('install', (e) => e.waitUntil(caches.open(V).then((c) => c.add('/offline')).then(() => self.skipWaiting())));
self.addEventListener('activate', (e) => e.waitUntil(caches.keys().then((k) => Promise.all(k.filter((x) => x !== V).map((x) => caches.delete(x)))).then(() => self.clients.claim())));
self.addEventListener('fetch', (e) => {
    const u = new URL(e.request.url);
    if (e.request.method !== 'GET' || u.origin !== location.origin) return;
    if (u.pathname.startsWith('/build/')) e.respondWith(caches.match(e.request).then((r) => r || fetch(e.request).then((n) => { const c = n.clone(); caches.open(V).then((x) => x.put(e.request, c)); return n; })));
    else if (e.request.mode === 'navigate') e.respondWith(fetch(e.request).catch(() => caches.match('/offline')));
});
