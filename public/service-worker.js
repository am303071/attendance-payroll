const CACHE_NAME = "attendance-payroll-no-cache-v1";

self.addEventListener("install", (event) => {
    self.skipWaiting();
});

self.addEventListener("activate", (event) => {
    event.waitUntil(self.clients.claim());
});

self.addEventListener("fetch", (event) => {
    const request = event.request;

    if (request.method !== "GET") {
        return;
    }

    if (new URL(request.url).origin !== self.location.origin) {
        return;
    }

    // Always use the network. Never cache private attendance or payroll pages.
    event.respondWith(fetch(request));
});
