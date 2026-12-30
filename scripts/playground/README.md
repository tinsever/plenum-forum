# Plenum Playground

The playground runs a sample installation of WoltLab Suite Core and Plenum in the browser. The PHP runtime, file system and MariaDB database live in memory. Opening the demo starts a fresh instance and signs in as the sample administrator Demo. The Administration button opens the forum settings in the same instance. Resetting the demo or closing the tab discards its changes.

## Run locally

From the repository root, with Docker running:

```sh
./scripts/fetch-vendor.sh
./scripts/playground/build.sh
python3 scripts/playground/serve.py
```

Open <http://127.0.0.1:8971/playground/> in Chrome or Chromium. The build installs Core and Plenum in disposable Docker containers and exports only the seeded sample installation. It writes the generated website to `build/playground`.

## Static hosting

Serve `build/playground` over HTTPS. On the `/playground/` paths, send both `Cross-Origin-Opener-Policy: same-origin` and `Cross-Origin-Embedder-Policy: require-corp`. Serve `.mjs` files as `text/javascript` and `.wasm` and `.so` files as `application/wasm`. Leave `database.json.gz` as a file download without a `Content-Encoding` header.

The runtime assets are pinned to [JoomEngine Playground](https://github.com/joomengine/playground) and include PHP and the [MariaDB bridge](https://github.com/joomengine/mariadb-wasm-bridge). The build copies their license and notice files alongside the runtime. [`core-playground.patch`](core-playground.patch) adapts the snapshot’s Core database connection to that bridge.

## Browser smoke test

With the local static server running and Chrome installed:

```sh
npm install --prefix build/playground-deps --no-audit --no-fund playwright-core
node scripts/playground/smoke.mjs
```

The test posts through the forum editor, reloads the thread, creates a board in the administration, checks a second tab, and resets the first tab.
