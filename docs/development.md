# Development

The scripts set up a local WoltLab Suite install in developer mode, served by
PHP's built-in web server. You need PHP 8.2 (or another version Core 6.2
supports), MariaDB or MySQL, git, rsync and Python 3.

## Regression tests

Run the menu, subscription and mark-as-read tests with Node.js 20 or newer.
They use the built-in test runner and need no npm dependencies.

```sh
node --test scripts/tests/*.test.cjs
```

Run the unread-thread, update, label and full import checks on macOS or Linux
with Docker, Bash, git, curl, patch, tar and Python 3. No dev install is
required.

```sh
./scripts/check-integration.sh
```

The script builds the packages from the current working tree in a temporary
directory. It downloads the WoltLab sources, the Core 5.2.21 import schema and
the published releases to update from. These variables select the environment:

| Variable | Default |
| --- | --- |
| `WCF_TAG` | the version in `scripts/fetch-vendor.sh`; another Core 6.2 release, e.g. `6.2.9` |
| `PHP_VERSION` | `8.4` |
| `DB_IMAGE` | `mariadb:11.4`; CI also uses `mysql:8.4` |
| `UPDATES` | `<forum tag>:<account switcher tag>`, separated by spaces |

Each WSC install uses its own database. The tests compare the unread list and
menu for different users, permissions, languages, ignored content and
overlapping requests. The import checks cover IDs, permissions, labels and
attachments before and after a file rebuild. The containers share an internal
network and publish no ports. The script removes the containers, databases,
network and temporary files on exit. Your local `dev/`, `build/` and
`vendor-ref/` directories stay untouched.

At the end the script uninstalls both packages and checks that the site still
opens.

### Updates

For each release in `UPDATES`, the script installs the published archives, adds
boards, threads, posts, linked accounts and settings, and uploads the new
packages in the ACP. It updates to the packages as they are, then to the same
sources as the stable release and as the patch release after it. If the version
in `package.xml` equals the published one, the first step is skipped.

After each step, `scripts/check-update.php` checks that the data is unchanged and
that the pages open. Tables, options, phrases, templates and files must match a
fresh install. If it reports something as `unexpected`, an entry is missing in
`fileDelete.xml`, `templateDelete.xml` or a `<delete>` block. If something is
`missing` or differs, check the version in `package.xml` and the update
instructions.

Only the tables `forum1_account_group` and `forum1_account_group_member` may
remain from Beta 1 and 2. The account switcher reads them when it is installed.

`fromversion="1.0.*"` in `package.xml` covers all 1.0 versions, including betas.
`1.0.0 *` would exclude the stable `1.0.0`, because of the space.

## Setup

1. Fetch the WoltLab sources into `vendor-ref/`:

   ```sh
   ./scripts/fetch-vendor.sh
   ```

   The script keeps existing checkouts and reports if one has another version.

2. Create a database user that may create the database `wsc`. The defaults are
   user `wsc`, password `wsc` on 127.0.0.1. Override them with `DB_HOST`,
   `DB_USER` and `DB_PASSWORD`.

3. Install everything from scratch. This **drops** the `wsc` database.

   ```sh
   ./scripts/dev-reinstall.sh
   ```

The server listens on port 80, because the WSC frontend does not accept another
port. Set `PHP_BIN` if php is not at `/opt/homebrew/opt/php@8.2/bin/php`. The
router only accepts requests from localhost.

- Frontend: http://localhost/wsc/forum/
- ACP: http://localhost/wsc/acp/
- Logins: `dev` / `root` (admin), `alice` / `alice`, `bob` / `bob`

## Scripts

| Script | Purpose |
| --- | --- |
| `scripts/dev-server.sh start\|stop` | Start or stop the web server |
| `scripts/dev-sync.sh` | Copy PHP, JS, CSS and templates into the dev install |
| `scripts/dev_sync_pips.py [url] [pip ...]` | Re-apply XML and language PIPs without losing data |
| `scripts/dev_worker.py CLASS ...` | Run rebuild-data workers |
| `scripts/install_package.py TAR` | Install or update a package archive via the ACP |
| `scripts/uninstall_package.py ID` | Uninstall a package |
| `scripts/check-integration.sh` | Build and test fresh installs, updates and imports in Docker |
| `scripts/check-update.php CORE_DIR ...` | Test data and checks for package updates in a disposable `updatecheck*` install |
| `scripts/check-unread.php CORE_DIR` | Unread-state tests in a fresh, disposable `unreadcheck*` install |
| `scripts/check-import.php CORE_DIR CORE_52_INSTALL_SQL` | Full import with synthetic data into a disposable `importcheck*` install |
| `scripts/check-importer-labels.php [CORE_DIR]` | Label-import regression test (writes are rolled back) |
| `scripts/check-phrases.sh` | List phrases that are used but missing |
| `scripts/lint.sh` | PHP syntax and XML well-formedness |

## Generated files

Language files and the permission XML are generated. Edit the tables in
`scripts/gen/` and run:

```sh
python3 scripts/gen/language.py
python3 scripts/gen/permissions.py
```

CI fails if the committed files differ from the generated ones.

## Building

```sh
./scripts/build-package.sh
```

This writes `build/packages/com.tinsever.forum.tar` and
`build/packages/com.tinsever.wcf.accountSwitcher.tar`.

## Repository layout

```
forum/             forum package (package.xml, PIP XML files)
  files/           application files (PHP, JS, SCSS)
  files_wcf/       files installed into the WCF directory
  templates/       frontend templates
  acptemplates/    ACP templates
  language/        en.xml, de.xml (generated)
account-switcher/  account switcher plugin
patches/           patches for the WoltLab importer
branding/          logo, app icon and favicons
release-notes/     notes for each release tag
scripts/           build and development helpers
docs/              documentation
vendor-ref/        WoltLab sources (not tracked, see fetch-vendor.sh)
build/, dev/       build output and local install (not tracked)
```
