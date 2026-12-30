const scope = new URL(self.registration.scope);
const sessions = new URL('session/', scope).pathname;
const launcherPaths = [scope.pathname, new URL('index.html', scope).pathname];
const contentPolicy = "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' blob:; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; form-action 'self'; frame-src 'self' blob:; frame-ancestors 'self'; base-uri 'self'; object-src 'none'";

self.addEventListener('install', event => event.waitUntil(self.skipWaiting()));
self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));
self.addEventListener('fetch', event => {
  const url = new URL(event.request.url);
  if (url.origin !== scope.origin || !url.pathname.startsWith(sessions)) return;
  const instance = url.pathname.slice(sessions.length).split('/')[0];
  event.respondWith(route(event.request, instance));
});

function dispatch(client, instance, request) {
  return new Promise((resolve, reject) => {
    const channel = new MessageChannel();
    const timeout = setTimeout(() => finish(null), 30_000);
    function finish(response) {
      clearTimeout(timeout);
      channel.port1.close();
      if (response) resolve(response);
      else reject();
    }
    channel.port1.onmessage = ({ data }) => finish(data);
    client.postMessage({ type: 'plenum-request', instance, request }, [channel.port2]);
  });
}

async function route(request, instance) {
  const headers = {
    'Cache-Control': 'no-store',
    'Cross-Origin-Embedder-Policy': 'require-corp',
    'Content-Security-Policy': contentPolicy,
  };
  const launchers = (await self.clients.matchAll({ type: 'window', includeUncontrolled: true }))
    .filter(client => launcherPaths.includes(new URL(client.url).pathname));
  const body = ['GET', 'HEAD'].includes(request.method) ? null : await request.arrayBuffer();
  const data = { url: request.url, method: request.method, headers: [...request.headers], body, referrer: request.referrer };
  let result;
  try {
    result = await Promise.any(launchers.map(client => dispatch(client, instance, data)));
  } catch {
    return new Response('Diese Demo ist geschlossen. Starten Sie eine neue Demo auf der Plenum-Website.', { status: 410, headers });
  }
  if (result.error) return new Response(result.error, { status: 503, headers });
  const outgoing = new Headers(result.headers);
  for (const [name, value] of Object.entries(headers)) outgoing.set(name, value);
  return new Response(result.body, { status: result.status, headers: outgoing });
}
