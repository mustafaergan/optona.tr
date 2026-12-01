// Otomatik üretildi (vite.config.ts). Elle düzenleme.
const SURUM = 'minik-deniz-a3610dfd22aa';
const DOSYALAR = [
  "./",
  "assets/index-B06TSSgy.js",
  "index.html",
  "manifest.webmanifest",
  "simge.svg"
];

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(SURUM).then((c) => c.addAll(DOSYALAR)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys()
      .then((adlar) => Promise.all(adlar.filter((a) => a.startsWith('minik-deniz-') && a !== SURUM).map((a) => caches.delete(a))))
      .then(() => self.clients.claim()),
  );
});

self.addEventListener('fetch', (e) => {
  const istek = e.request;
  if (istek.method !== 'GET' || new URL(istek.url).origin !== location.origin) return;
  if (istek.mode === 'navigate') {
    // Sayfa: önce ağ (yeni sürüm gelsin), internet yoksa önbellek.
    e.respondWith(fetch(istek).catch(() => caches.match('./', { ignoreSearch: true })));
    return;
  }
  // Diğer dosyalar: önce önbellek.
  e.respondWith(caches.match(istek).then((y) => y || fetch(istek)));
});
