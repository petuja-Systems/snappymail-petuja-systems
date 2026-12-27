'use strict';

// The browser stops this script when it is idle and starts it again, so nothing can be remembered in a variable
self.addEventListener('notificationclick', event => {
	const { data } = event.notification;
	event.notification.close();
	event.waitUntil(
		self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(async list => {
			// The admin panel is another application
			list = list.filter(client => !new URL(client.url).search);
			const client = list.find(client => client.focused) || list[0];
			if (client) {
				await client.focus();
				client.postMessage(JSON.stringify({ data, action: event.type }));
			} else {
				await self.clients.openWindow(new URL(data?.Url || '', self.registration.scope).href);
			}
		})
	);
});
