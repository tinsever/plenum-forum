const reset = document.querySelector('#reset');
const welcome = document.querySelector('#welcome');
const status = document.querySelector('#status');
const forum = document.querySelector('#forum');
const viewButtons = document.querySelectorAll('button[data-view]');
const views = {
  forum: { path: 'forum/', title: 'Plenum-Beispielforum' },
  admin: { path: 'forum/acp/index.php?board-list/', title: 'Plenum-Administration' },
};
let instance;

function createInstance() {
  const id = crypto.randomUUID();
  const url = new URL(`./session/${id}/`, import.meta.url);
  const worker = new Worker(new URL('./runtime.mjs', import.meta.url), { type: 'module' });
  const pending = new Map();
  let requestId = 0;
  let failed;
  function fail(error) {
    failed = error;
    for (const { reject } of pending.values()) reject(error);
    pending.clear();
  }
  worker.addEventListener('error', event => fail(new Error(event.message || 'Die PHP-Laufzeit konnte nicht starten.')));
  worker.addEventListener('message', ({ data }) => {
    const request = pending.get(data.id);
    if (!request) return;
    pending.delete(data.id);
    if (data.error) request.reject(new Error(data.error));
    else request.resolve(data.result);
  });
  return {
    id,
    url,
    call(action, value) {
      if (failed) return Promise.reject(failed);
      const messageId = ++requestId;
      return new Promise((resolve, reject) => {
        pending.set(messageId, { resolve, reject });
        worker.postMessage({ id: messageId, action, value }, value?.body ? [value.body] : []);
      });
    },
    stop() {
      worker.terminate();
      fail(new Error('Die Demo wurde zurückgesetzt.'));
      writeXsrfCookie('', url.pathname, true);
    },
  };
}

function writeXsrfCookie(value, path, remove = false) {
  document.cookie = `XSRF-TOKEN=${value}; Path=${path}; SameSite=Strict${location.protocol === 'https:' ? '; Secure' : ''}${remove ? '; Max-Age=0' : ''}`;
}

async function installRouter() {
  await navigator.serviceWorker.register('./router.mjs');
  if (navigator.serviceWorker.controller) return;
  await new Promise((resolve, reject) => {
    const timer = setTimeout(() => {
      navigator.serviceWorker.removeEventListener('controllerchange', onChange);
      reject(new Error('Die Browser-Demo konnte ihre Seiten nicht registrieren.'));
    }, 15_000);
    function onChange() {
      if (!navigator.serviceWorker.controller) return;
      clearTimeout(timer);
      navigator.serviceWorker.removeEventListener('controllerchange', onChange);
      resolve();
    }
    navigator.serviceWorker.addEventListener('controllerchange', onChange);
    onChange();
  });
}

function showView(name) {
  const view = views[name];
  forum.src = new URL(view.path, instance.url).href;
  forum.title = view.title;
  for (const button of viewButtons) {
    button.setAttribute('aria-pressed', String(button.dataset.view === name));
  }
}

for (const button of viewButtons) {
  button.addEventListener('click', () => showView(button.dataset.view));
}

async function start() {
  reset.disabled = true;
  for (const button of viewButtons) button.disabled = true;
  forum.hidden = true;
  forum.removeAttribute('src');
  welcome.hidden = false;
  status.textContent = 'Das Beispielforum wird geladen (etwa 45 MB) …';
  instance?.stop();
  instance = undefined;
  try {
    if (!self.crossOriginIsolated || !navigator.serviceWorker) {
      throw new Error('Das Beispielforum braucht einen aktuellen Browser und eine Website mit aktivierter Cross-Origin-Isolation.');
    }
    await installRouter();
    instance = createInstance();
    await instance.call('start', instance.url.pathname);
    // The first page compiles its templates, so keep the notice until it is there.
    const loaded = new Promise(resolve => forum.addEventListener('load', resolve, { once: true }));
    showView('forum');
    await loaded;
    for (const button of viewButtons) button.disabled = false;
    forum.hidden = false;
    welcome.hidden = true;
  } catch (error) {
    instance?.stop();
    instance = undefined;
    status.textContent = error.message;
  } finally {
    reset.disabled = false;
  }
}

if (navigator.serviceWorker) {
  navigator.serviceWorker.addEventListener('message', async ({ data, ports }) => {
    const port = ports[0];
    if (data?.type !== 'plenum-request' || !port) return;
    if (data.instance !== instance?.id) {
      port.postMessage(null);
      return;
    }
    const owner = instance;
    try {
      const response = await owner.call('request', data.request);
      if (response.xsrf && owner === instance) writeXsrfCookie(response.xsrf, owner.url.pathname);
      port.postMessage(response, response.body ? [response.body] : []);
    } catch (error) {
      port.postMessage({ error: error.message });
    }
  });
}
reset.addEventListener('click', start);
window.addEventListener('pagehide', () => {
  instance?.stop();
  instance = undefined;
});
window.addEventListener('pageshow', event => {
  if (event.persisted) start();
});
start();
