// Service worker de pieces.php (à placer à côté de pieces.php).
// Il ne s'occupe QUE des adresses .../dossier-assemble/... : il y sert le dossier
// assemblé par la page, rangé par elle dans le stockage du navigateur. Le PDF a
// ainsi une vraie adresse terminée par « Candidature Prénom Nom.pdf », et le
// lecteur PDF propose ce nom à l'enregistrement (avec une adresse « blob: », Firefox
// propose « document.pdf »). Rien ne quitte le navigateur.
const STOCKAGE = 'dossiers-assembles';

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));

self.addEventListener('fetch', e => {
  if (!new URL(e.request.url).pathname.includes('/dossier-assemble/')) return;
  e.respondWith((async () => {
    const cache = await caches.open(STOCKAGE);
    const rep = await cache.match(e.request, { ignoreSearch: true });
    if (rep) return rep;
    return new Response('<!doctype html><meta charset="utf-8"><p style="font-family:system-ui">'
      + 'Ce dossier assemblé n’est plus disponible : revenez à la page du dossier et cliquez de nouveau '
      + 'sur « Tout le dossier en un seul PDF ».</p>',
      { status: 404, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
  })());
});
