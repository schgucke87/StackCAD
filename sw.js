/*
 * StackCAD – Service Worker (installierbare Web-App, Offline-Start)
 *
 * Strategie:
 *  - App-Dateien (index.html, Manifest, Icons, Generatoren): erst Netz, bei Ausfall aus dem Cache
 *    → Updates auf dem Server kommen sofort an, offline startet die zuletzt geladene Version.
 *  - Bibliotheken liegen lokal in vendor/ und css/ und werden wie die App-Dateien behandelt.
 *  - (Falls später doch Dateien von CDNs kommen: aus dem Cache, im Hintergrund aktualisieren.)
 *  - api.php, projects/ und Favoriten/: nie cachen (immer aktuelle Daten vom Server).
 *
 * Bei Änderungen an dieser Datei VERSION erhöhen, damit alte Caches entfernt werden.
 */
const VERSION = 'stackcad-v62';
const APP_CACHE = VERSION + '-app';
const CDN_CACHE = VERSION + '-cdn';
const PRECACHE = [
  './',
  './index.html',
  './manifest.webmanifest',
  './appicons/icon.svg',
  './appicons/icon-192.png',
  './appicons/icon-512.png',
  './appicons/icon-maskable-512.png',
  './appicons/apple-touch-icon.png',
  './appicons/shapes/cube.png',
  './appicons/shapes/sphere.png',
  './appicons/shapes/cylinder.png',
  './appicons/shapes/roof.png',
  './appicons/shapes/cone.png',
  './appicons/shapes/torus.png',
  './appicons/shapes/pyramid.png',
  './appicons/shapes/polygon.png',
  './appicons/shapes/roundroof.png',
  './appicons/shapes/hemisphere.png',
  './appicons/shapes/wedge.png',
  './css/stackcad.css',
  './vendor/three/build/three.module.js',
  './vendor/three-mesh-bvh/build/index.module.js',
  './vendor/three-bvh-csg/build/index.module.js',
  './vendor/manifold/manifold.js',
  './vendor/manifold/manifold.wasm',
  './vendor/three/examples/jsm/controls/OrbitControls.js',
  './vendor/three/examples/jsm/controls/TransformControls.js',
  './vendor/three/examples/jsm/environments/RoomEnvironment.js',
  './vendor/three/examples/jsm/exporters/STLExporter.js',
  './vendor/three/examples/jsm/loaders/STLLoader.js',
  './vendor/three/examples/jsm/loaders/SVGLoader.js',
  './vendor/three/examples/jsm/loaders/FontLoader.js',
  './vendor/three/examples/jsm/geometries/ConvexGeometry.js',
  './vendor/three/examples/jsm/geometries/TextGeometry.js',
  './vendor/three/examples/jsm/math/ConvexHull.js',
  './vendor/three/examples/jsm/utils/BufferGeometryUtils.js'
];
const CDN_HOSTS = ['unpkg.com', 'cdn.tailwindcss.com', 'cdn.jsdelivr.net'];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(APP_CACHE)
      .then((cache) => Promise.all(PRECACHE.map((url) => cache.add(url).catch(() => null))))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => !k.startsWith(VERSION)).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

function isLiveData(url) {
  return /\/api\.php$/.test(url.pathname) || /\/(projects|Favoriten)\//.test(url.pathname);
}

async function networkFirst(request) {
  const cache = await caches.open(APP_CACHE);
  try {
    const response = await fetch(request);
    if (response && response.ok) cache.put(request, response.clone());
    return response;
  } catch (err) {
    // ohne Versionsangabe (?v=…) suchen: so passt auch die vorab gespeicherte css/stackcad.css
    const cached = await cache.match(request, { ignoreSearch: true });
    if (cached) return cached;
    if (request.mode === 'navigate') {
      const shell = await cache.match('./index.html');
      if (shell) return shell;
    }
    throw err;
  }
}

async function cacheFirstRefresh(event) {
  const cache = await caches.open(CDN_CACHE);
  const cached = await cache.match(event.request);
  const refresh = fetch(event.request)
    .then((response) => {
      // auch undurchsichtige Antworten (Skripte ohne CORS) dürfen in den Cache
      if (response && (response.ok || response.type === 'opaque')) cache.put(event.request, response.clone());
      return response;
    })
    .catch(() => null);
  if (cached) { event.waitUntil(refresh); return cached; }
  const response = await refresh;
  return response || Response.error();
}

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.origin === self.location.origin) {
    if (isLiveData(url)) return;                 // Server-Daten nie aus dem Cache
    event.respondWith(networkFirst(request));
  } else if (CDN_HOSTS.includes(url.hostname)) {
    event.respondWith(cacheFirstRefresh(event));
  }
});
