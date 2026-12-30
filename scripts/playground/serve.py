#!/usr/bin/env python3
"""Serve the generated website and its WebAssembly files on localhost."""
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
import sys


class Handler(SimpleHTTPRequestHandler):
    extensions_map = {
        **SimpleHTTPRequestHandler.extensions_map,
        '.mjs': 'text/javascript',
        '.so': 'application/wasm',
        '.wasm': 'application/wasm',
    }

    def __init__(self, *args, **kwargs):
        super().__init__(*args, directory=str(website), **kwargs)

    def end_headers(self):
        if self.path.startswith('/playground/'):
            self.send_header('Cross-Origin-Opener-Policy', 'same-origin')
            self.send_header('Cross-Origin-Embedder-Policy', 'require-corp')
        super().end_headers()


website = Path(__file__).resolve().parents[2] / 'build/playground'
if not (website / 'playground/runtime/runtime.json').is_file():
    raise SystemExit('Build the playground first with ./scripts/playground/build.sh')
port = int(sys.argv[1]) if len(sys.argv) > 1 else 8971
with ThreadingHTTPServer(('127.0.0.1', port), Handler) as server:
    print(f'Plenum Playground: http://127.0.0.1:{port}/playground/', flush=True)
    server.serve_forever()
