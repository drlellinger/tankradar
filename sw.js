// Tankradar Service Worker: zeigt Preisalarme als Push-Benachrichtigung an.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch {
        data = { body: event.data ? event.data.text() : '' };
    }
    event.waitUntil(self.registration.showNotification(data.title || 'Tankradar', {
        body: data.body || '',
        tag: data.tag || 'tankradar',
        renotify: true,
        icon: 'assets/icon-192.png',
        badge: 'assets/icon-192.png',
        data: { url: data.url || 'app.php' },
    }));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const target = new URL(event.notification.data?.url || 'app.php', self.registration.scope).href;
    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        const existing = windows.find((client) => client.url.startsWith(self.registration.scope));
        if (existing) {
            await existing.focus();
            return existing.navigate(target).catch(() => existing);
        }
        return self.clients.openWindow(target);
    })());
});
