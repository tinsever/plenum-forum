#!/usr/bin/env python3
"""Download the pinned browser runtime for static, same-origin serving."""
from concurrent.futures import ThreadPoolExecutor
import hashlib
import json
from pathlib import Path
import shutil
import sys
import urllib.request

lock = json.loads(Path(__file__).with_name('runtime-lock.json').read_text())
cache, output = map(Path, sys.argv[1:])


def stage(item):
    name, checksum = item
    cached = cache / name
    if not cached.exists() or hashlib.sha256(cached.read_bytes()).hexdigest() != checksum:
        cached.parent.mkdir(parents=True, exist_ok=True)
        with urllib.request.urlopen(lock['source'] + name, timeout=120) as response:
            data = response.read()
        if hashlib.sha256(data).hexdigest() != checksum:
            raise ValueError(f'Runtime checksum mismatch for {name}')
        cached.write_bytes(data)
    target = output / name
    target.parent.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(cached, target)


with ThreadPoolExecutor(max_workers=6) as pool:
    list(pool.map(stage, lock['files'].items()))
(output / 'runtime.json').write_text(json.dumps(lock['php']) + '\n')

# HTTP 204/205/304 may not carry a body. The upstream CGI wrapper passes an
# empty string even for these statuses, which makes the browser reject them.
cgi = output / Path(lock['php']['moduleUrl']).with_name('PhpCgiBase.mjs')
source = cgi.read_text()
before = "new Response(parsedResponse.body || '', {status, headers})"
after = "new Response([204, 205, 304].includes(status) ? null : (parsedResponse.body || ''), {status, headers})"
if source.count(before) != 1:
    raise SystemExit('The pinned CGI response wrapper has changed.')
cgi.write_text(source.replace(before, after))
