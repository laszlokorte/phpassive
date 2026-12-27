self.addEventListener('install', (event) => {
    event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', (event) => {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('push', (event) => {
    let data = {};
    if (event.data) {
        try {
            data = event.data.json();
        } catch {
            data = { body: event.data.text() };
        }
    }

    const scope = self.registration.scope;
    const resolve = (value) => {
        if (!value) {
            return undefined;
        }
        try {
            return new URL(value, scope).href;
        } catch {
            return undefined;
        }
    };

    const options = {
        body: data.body || '',
        icon: resolve(data.icon),
        badge: resolve(data.badge),
        tag: data.tag || undefined,
        data: { url: resolve(data.url) || scope },
    };

    event.waitUntil(
        self.registration.showNotification(data.title || 'Benachrichtigung', options)
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = (event.notification.data && event.notification.data.url)
        || self.registration.scope;

    event.waitUntil((async () => {
        const clientList = await self.clients.matchAll({
            type: 'window',
            includeUncontrolled: true,
        });

        for (const client of clientList) {
            if ('focus' in client) {
                try {
                    await client.focus();
                    if ('navigate' in client) {
                        try {
                            await client.navigate(url);
                        } catch {
                            // The target may be cross-origin; opening handles that.
                        }
                    }
                    return;
                } catch {
                    // Try the next client.
                }
            }
        }

        if (self.clients.openWindow) {
            await self.clients.openWindow(url);
        }
    })());
});
