// Avisos da equipe. Cuida só de /equipe.html: o sw.js do app continua cuidando do resto do site.
const C = 'pne-equipe-1';
// guarda a página já na instalação: a primeira visita acontece antes de este arquivo existir no celular
self.addEventListener('install', (e) => {
  self.skipWaiting();
  e.waitUntil(
    caches
      .open(C)
      .then((c) => c.add(new Request('/equipe.html', { cache: 'reload' })))
      .catch(() => {})
  );
});
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));
// sem sinal na estrada, a página abre com a última cópia
self.addEventListener('fetch', (e) => {
  if (e.request.mode !== 'navigate') return;
  e.respondWith(
    fetch(e.request)
      .then((r) => {
        if (r.ok) {
          const copia = r.clone();
          e.waitUntil(caches.open(C).then((c) => c.put('/equipe.html', copia)));
        }
        return r;
      })
      .catch(() => caches.match('/equipe.html').then((r) => r || Response.error()))
  );
});
self.addEventListener('push', (e) => {
  let d = {};
  try { d = e.data.json(); } catch (x) {}
  e.waitUntil(
    self.registration.showNotification(d.titulo || 'Pé na Estrada', {
      body: d.texto || 'Abra o cronograma para ver os horários.',
      icon: '/icon-192.png',
      tag: d.tag || 'aviso',
      requireInteraction: true,
      vibrate: [300, 150, 300],
      data: { t: d.t || '' },
    })
  );
});
self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const url = '/equipe.html?t=' + encodeURIComponent((e.notification.data && e.notification.data.t) || '');
  e.waitUntil(
    self.clients.matchAll({ type: 'window' }).then((l) => {
      const aberta = l.find((c) => c.url.endsWith(url));
      return aberta ? aberta.focus() : self.clients.openWindow(url);
    })
  );
});
