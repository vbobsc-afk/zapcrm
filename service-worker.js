const CACHE_NAME = 'zapcrm-v1';
const STATIC_CACHE = [
  '/',
  '/index.html',
  '/transmissoes.html',
  '/leads.html',
  '/manifest.json'
];

// Instala e faz cache dos arquivos estáticos
self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_NAME).then(cache => {
      return cache.addAll(STATIC_CACHE);
    })
  );
  self.skipWaiting();
});

// Ativa e limpa caches antigos
self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys().then(keys =>
      Promise.all(keys
        .filter(k => k !== CACHE_NAME)
        .map(k => caches.delete(k))
      )
    )
  );
  self.clients.claim();
});

// Estratégia: Network first, cache fallback
self.addEventListener('fetch', event => {
  // Ignora requisições de API (sempre online)
  if (event.request.url.includes('/api/') ||
      event.request.url.includes('zap_backend') ||
      event.request.url.includes('lead_search') ||
      event.request.method !== 'GET') {
    return;
  }
  event.respondWith(
    fetch(event.request)
      .then(response => {
        // Atualiza cache com resposta fresca
        const clone = response.clone();
        caches.open(CACHE_NAME).then(cache => {
          cache.put(event.request, clone);
        });
        return response;
      })
      .catch(() => {
        // Offline: usa cache
        return caches.match(event.request).then(cached => {
          return cached || new Response(
            '<html><body style="font-family:sans-serif;text-align:center;padding:40px">' +
            '<h2>Sem conexão</h2>' +
            '<p>Verifique sua internet e tente novamente.</p>' +
            '<button onclick="location.reload()">Tentar novamente</button>' +
            '</body></html>',
            {headers: {'Content-Type': 'text/html'}}
          );
        });
      })
  );
});

// Recebe mensagem para limpar cache
self.addEventListener('message', event => {
  if (event.data === 'skipWaiting') self.skipWaiting();
});
