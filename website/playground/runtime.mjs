const base = new URL('./runtime/', import.meta.url);
const root = '/www';
const types = {
  css: 'text/css; charset=utf-8', js: 'text/javascript; charset=utf-8',
  json: 'application/json', svg: 'image/svg+xml', ico: 'image/x-icon',
  png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg', gif: 'image/gif',
  webp: 'image/webp', woff: 'font/woff', woff2: 'font/woff2', ttf: 'font/ttf',
  html: 'text/html; charset=utf-8', txt: 'text/plain; charset=utf-8', xml: 'application/xml',
};
let php;
let prefix;
let binary;
const forwarded = ['accept', 'accept-language', 'origin', 'referer', 'user-agent', 'x-requested-with', 'x-xsrf-token', 'x-wsc-authorization'];

async function get(path, relativeTo = import.meta.url) {
  const response = await fetch(new URL(path, relativeTo));
  if (!response.ok) throw new Error(`HTTP ${response.status}: ${path}`);
  return response;
}

async function restore(instancePrefix) {
  prefix = instancePrefix;
  const snapshot = Promise.all([
    get('./site.zip').then(response => response.arrayBuffer()),
    get('./database.json.gz').then(response => new Response(response.body.pipeThrough(new DecompressionStream('gzip'))).arrayBuffer()),
    get('./bootstrap.php.txt').then(response => response.text()),
  ]);
  const config = await get('runtime.json', base).then(response => response.json());
  const assetUrl = path => new URL(path, base).href;
  const [{ PhpCgiWorker }, { createMariaDB }, { createPhpWasmAdapter }] = await Promise.all([
    import(assetUrl(config.moduleUrl)), import(assetUrl(config.databaseModuleUrl)), import(assetUrl(config.adapterUrl)),
  ]);
  const database = createMariaDB({ database: 'site' });
  const adapter = createPhpWasmAdapter({ 'mariadb.v1': async payload => (await database).hostCalls['mariadb.v1'](payload) });
  // The PHP filesystem, database and cookie jar all belong to this worker.
  Object.defineProperty(globalThis, 'caches', { value: undefined });
  php = new PhpCgiWorker({
    ...adapter,
    version: config.version,
    prefix,
    docroot: root,
    types,
    persist: [],
    staticFS: true,
    autoTransaction: false,
    requestLockName: `plenum-${prefix}`,
    phpArgs: { getRandomValue: () => crypto.getRandomValues(new Uint32Array(1))[0] },
    sharedLibs: config.sharedLibs.map(lib => ({ ...lib, url: assetUrl(lib.url) })),
    files: [...config.files.map(file => ({ ...file, url: assetUrl(file.url) })), ...adapter.files],
    ini: `${adapter.ini}memory_limit=384M\nmax_execution_time=0\ndate.timezone=UTC\nallow_url_fopen=0\nlog_errors=1\nerror_log=/dev/stderr\n`,
  });
  const [wasm, [files, sql, bootstrap]] = await Promise.all([php.binary, snapshot, database]);
  binary = wasm;
  const { FS } = binary;
  for (const dir of [root, '/config']) FS.mkdirTree(dir);
  FS.writeFile('/tmp/plenum-site.zip', new Uint8Array(files));
  FS.writeFile('/tmp/plenum-database.json', new Uint8Array(sql));
  FS.writeFile(`${root}/__start.php`, bootstrap);
  php.env.SERVER_PORT = self.location.port || (self.location.protocol === 'https:' ? '443' : '80');
  php.env.SERVER_NAME = self.location.hostname;
  php.env.SERVER_PROTOCOL = 'HTTP/1.1';
  php.env.HTTP_USER_AGENT = navigator.userAgent;
  php.initialized = true;
  php.staticCacheTime = 0;
  php.dynamicCacheTime = 0;
  const endpoint = new URL(`${prefix}__start.php`, self.location.origin);
  await runStartup(new Request(endpoint, { method: 'POST', body: JSON.stringify({ prefix }), headers: { 'Content-Type': 'application/json' } }), 'installed');
  await runStartup(new Request(endpoint), 'ready');
  FS.unlink(`${root}/__start.php`);
  FS.writeFile(`${root}/acp/__start.php`, bootstrap);
  const adminEndpoint = new URL(`${prefix}acp/__start.php`, self.location.origin);
  await runStartup(new Request(adminEndpoint), 'ready');
  FS.unlink(`${root}/acp/__start.php`);
  FS.unlink('/tmp/plenum-site.zip');
  FS.unlink('/tmp/plenum-database.json');
}

async function runStartup(request, expected) {
  const response = await php.request(request);
  const result = await response.text();
  if (!response.ok || result !== expected) {
    const detail = new TextDecoder().decode(Uint8Array.from(php.error));
    const logs = binary.FS.analyzePath(`${root}/log`).exists ? binary.FS.readdir(`${root}/log`) : [];
    const latest = logs.filter(name => /^\d{4}-\d{2}-\d{2}\.txt$/.test(name)).sort().pop();
    const serverLog = latest ? binary.FS.readFile(`${root}/log/${latest}`, { encoding: 'utf8' }) : '';
    console.error('Plenum playground startup', detail || serverLog || result);
    throw new Error(`PHP ${response.status}: ${detail.split('\n').find(Boolean) || 'Das Beispielforum konnte nicht geöffnet werden.'}`);
  }
}

async function respond({ url, method, headers, body, referrer }) {
  const target = new URL(url);
  if (target.origin !== self.location.origin || !target.pathname.startsWith(prefix)) {
    throw new Error('Invalid playground route');
  }
  const request = new Request(url, { method, headers, body, redirect: 'manual' });
  for (const name of forwarded) {
    php.env[`HTTP_${name.toUpperCase().replaceAll('-', '_')}`] = request.headers.get(name) || (name === 'user-agent' ? navigator.userAgent : '');
  }
  if (referrer && referrer !== 'about:client') php.env.HTTP_REFERER = referrer;
  const response = await php.request(request);
  if (php.binary !== undefined && await php.binary !== binary) {
    throw new Error('Die PHP-Laufzeit wurde beendet. Bitte setzen Sie die Demo zurück.');
  }
  const outgoing = new Headers(response.headers);
  // PHP’s virtual cookie jar handles session cookies. The WoltLab editor also
  // reads its XSRF token from document.cookie for its own same-origin requests.
  outgoing.delete('Set-Cookie');
  outgoing.delete('X-Frame-Options');
  outgoing.set('Cache-Control', 'no-store');
  const payload = ['HEAD'].includes(method) || [204, 205, 304].includes(response.status) ? null : await response.arrayBuffer();
  return {
    body: payload,
    status: response.status,
    headers: [...outgoing],
    xsrf: php.cookieJar.cookies.get('XSRF-TOKEN')?.value,
  };
}

// Serialize CGI calls. Header forwarding and the virtual cookies are shared
// by the PHP application within this instance.
let queue = Promise.resolve();
self.addEventListener('message', ({ data }) => {
  const { id, action, value } = data;
  const job = queue.then(() => action === 'start' ? restore(value) : respond(value));
  queue = job.then(
    result => self.postMessage({ id, result }, result?.body ? [result.body] : []),
    error => self.postMessage({ id, error: error.message }),
  );
});
