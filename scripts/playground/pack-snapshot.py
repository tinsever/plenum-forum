#!/usr/bin/env python3
"""Package the disposable installation and convert MariaDB's dump to statements."""
import gzip
import json
from pathlib import Path
import sys
import tempfile
import zipfile

site, dump, output = map(Path, sys.argv[1:])

# mariadb-dump escapes literal newlines in values. A multi-line CREATE TABLE
# statement ends on its own semicolon-terminated line, just like each INSERT.
statements = []
pending = []
for line in dump.read_text(encoding='utf-8').split('\n'):
    if not pending and (not line.strip() or line.startswith(("/*", "--"))):
        continue
    pending.append(line)
    if line.rstrip().endswith(";"):
        statements.append("\n".join(pending).rstrip()[:-1])
        pending.clear()
if pending or not any("CREATE TABLE `forum1_thread`" in query for query in statements):
    raise SystemExit("The database dump did not include a complete Plenum installation.")

omitted = {'install.php', 'test.php', 'WCFSetup.tar.gz', 'wsc-dev-config-55.json', 'config.inc.php', 'options.inc.php'}
volatile = {
    ('cache',), ('log',), ('tmp',), ('templates', 'compiled'), ('acp', 'templates', 'compiled'),
    ('forum', 'cache'), ('forum', 'log'), ('forum', 'templates', 'compiled'),
    ('forum', 'acp', 'templates', 'compiled'),
}
with tempfile.TemporaryDirectory(dir=output) as directory:
    stage = Path(directory)
    with gzip.open(stage / 'database.json.gz', 'wt', encoding='utf-8') as file:
        json.dump(statements, file, ensure_ascii=False)
    with zipfile.ZipFile(stage / 'site.zip', 'w', zipfile.ZIP_DEFLATED, compresslevel=6) as archive:
        for path in sorted(site.rglob('*')):
            name = path.relative_to(site)
            if path.is_file() and (name.name in omitted or any(name.parts[:len(prefix)] == prefix for prefix in volatile)):
                if name.name not in {'.htaccess', 'index.html'}:
                    continue
            archive.write(path, name)
    for artifact in stage.iterdir():
        artifact.replace(output / artifact.name)
print(f"Generated the sample site and {len(statements)} SQL statements in {output}.")
