// Otomatik üretildi (vite.config.ts). Elle düzenleme.
const SURUM = 'minik-oyunlar-eda51981ae39';
const DOSYALAR = [
  "./",
  "assets/index-CJX6EtiG.js",
  "icons/apple-touch-icon.png",
  "icons/icon-192.png",
  "icons/icon-512.png",
  "icons/icon-maskable-512.png",
  "index.html",
  "manifest.webmanifest",
  "sesler/ari.mp3",
  "sesler/baykus.mp3",
  "sesler/fil.mp3",
  "sesler/horoz.mp3",
  "sesler/inek.mp3",
  "sesler/kedi.mp3",
  "sesler/kopek.mp3",
  "sesler/koyun.mp3",
  "sesler/kurbaga.mp3",
  "sesler/kus.mp3",
  "sesler/ordek.mp3"
];

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(SURUM).then((c) => c.addAll(DOSYALAR)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys()
      .then((adlar) => Promise.all(adlar.filter((a) => a.startsWith('minik-oyunlar-') && a !== SURUM).map((a) => caches.delete(a))))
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
