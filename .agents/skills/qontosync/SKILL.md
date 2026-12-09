---
name: qontosync
description: >-
  Use this skill when developing QontoSync, integrating Qonto API endpoints
  (auth, transactions, statements, webhooks, e-invoicing, OpenAPI schemas),
  checking Dolibarr core APIs/conventions, inspecting the EInvoicing module
  reference, bootstrapping and refreshing local dev references in dev/,
  running local code checks (php -l, PHPStan, PHPUnit unit tests, Biome for JS/CSS), running
  the module in the local test lab (dev/lab/: Dolibarr + EInvoicing +
  QontoSync, no containers), inspecting how lab pages render in a headless
  browser (dev/lab/browse.sh: screenshots, JS console and HTTP errors), or
  calling the fake Qonto API server
  (dev/qonto-mock/: emulated endpoints, fake data, error scenarios).
---

# QontoSync Development & Local References

Local development references live under `dev/` at the `qontosync` repository root (gitignored and excluded from release zips by `dev/packager.sh`):

- `dev/docs-qonto/` — Local mirror of `https://docs.qonto.com/llms.txt` (complete per-endpoint OpenAPI 3.1.1 `.md` specs).
- `dev/dolibarr/` — Latest stable non-dev Dolibarr release from GitHub (also exposes official Dolibarr skills via `.agents/skills.json`).
- `dev/einvoicing/` — Latest stable release of the `einvoicing` module from `Dolibarr/dolibarr-community-modules` (fetched via the highest `einvoicing_X.Y.Z` tag).

## Bootstrap or Refresh References

Before relying on local references in a task (or after a fresh `git clone`), run from the `qontosync/` repository root:

```bash
python3 dev/setup/sync-refs.py --if-older-than 7d
```

- When all three references exist locally and are less than 7 days old, this check reads only local metadata (`METADATA.json` / `.sync-meta.json`) and exits immediately with zero network calls.
- When any reference (`dev/docs-qonto/INDEX.md`, `dev/dolibarr/`, or `dev/einvoicing/`) is missing or older than 7 days, it automatically downloads missing references or checks for newer releases.

Manual / targeted options:
- Check and update immediately regardless of age: `python3 dev/setup/sync-refs.py`
- Sync only specific targets: `python3 dev/setup/sync-refs.py --only qonto`, `--only dolibarr,einvoicing`, etc.
- Pin a Dolibarr tag if needed: `python3 dev/setup/sync-refs.py --only dolibarr --dolibarr-version 24.0.4`.
- Pin an EInvoicing version if needed: `python3 dev/setup/sync-refs.py --only einvoicing --einvoicing-version 1.4.0`.
- Force re-download: add `--force`.

Note: After bootstrapping `dev/dolibarr/` on a fresh clone, start a new conversation if you need `.agents/skills.json` to load the newly downloaded Dolibarr skills (`skill-doli-devmodule`, `skill-doli-dev`, `skill-doli-code-review`, `skill-doli-translation`, `skill-doli-test-*`).

## Local Code Checks (PHP CLI, PHPStan, PHPUnit, Biome)

No system PHP or Node is required: the dev tooling installs its own, under gitignored folders excluded from release zips.

```bash
dev/setup/fetch-php.sh    # static PHP CLI into dev/php/ (latest; --version 8.2.30 to test the 8.2 minimum)
dev/setup/fetch-tools.sh  # PHPStan, PHPUnit, Biome, MariaDB (for the lab) and the headless browser into dev/tools/ (pinned versions,
                          # SHA256 checked before use); name tools to limit it, e.g. `fetch-tools.sh phpstan biome` skips
                          # the 435 MB MariaDB download, `fetch-tools.sh browser` installs only the browser.
                          # Every 7 days at most it lists newer releases of the pinned tools (`--check-updates` now,
                          # `--no-update-check` never); it never installs them
dev/php/php -l <file>     # PHP syntax check
dev/checks/phpstan.sh     # PHP static analysis (needs dev/dolibarr/ and dev/einvoicing/ from sync-refs.py)
dev/checks/tests.sh       # PHPUnit unit tests of dev/tests/ (no Dolibarr needed; options go to PHPUnit, e.g. --filter)
dev/checks/biome.sh       # JavaScript (js/) and CSS (css/) lint
```

- `dev/checks/phpstan.neon` analyses the module at level 5 for every supported PHP version, 8.2 to 8.5 (`phpVersion` range: it reports both what PHP 8.2 lacks and what newer versions change or remove; raise `max` when a new PHP version comes out); Dolibarr and EInvoicing sources are scanned only to resolve symbols.
- Unit tests live in `dev/tests/Unit/` and load module classes through `dev/tests/bootstrap.php`, which stubs the few Dolibarr functions they need at load time (no database). Keep them to pure logic; anything that needs Dolibarr objects or the database belongs to the lab. Run `dev/checks/tests.sh` after changing the code they cover.
- Known errors live in `dev/checks/phpstan-baseline.neon`, so `dev/checks/phpstan.sh` reports only new ones: run it after changing PHP code and fix what it reports. Never add new entries to the baseline to silence an error; after fixing baselined errors, shrink it with `dev/checks/phpstan.sh --generate-baseline`.
- `dev/checks/biome.jsonc` uses Biome's recommended rules plus `noUndeclaredVariables` (only `$`/`jQuery` are declared globals), with a few style-only rules turned off; formatting is disabled. Run `dev/checks/biome.sh` after changing JS or CSS: the code has no findings, so it fails on any warning or error: fix what it reports. Do not reformat files or disable rules to silence a finding.
- When `fetch-tools.sh` reports newer versions (🔔), tell the user; upgrade a pin only if asked, following the procedure at the top of `dev/setup/fetch-tools.sh`.

## Local Test Lab (`dev/lab/`)

A disposable Dolibarr with EInvoicing and QontoSync enabled, to check behaviour in a real instance. It uses no containers and installs nothing system-wide: MariaDB from `dev/tools/mariadb/` and the PHP built-in server (`dev/php/php -S`), both run as the current user and listen on 127.0.0.1 only. Use it to verify changes in a running Dolibarr instead of setting up podman/docker.

```bash
dev/lab/up.sh            # start; first run installs everything (~20 s)
dev/lab/up.sh --reset    # stop, delete dev/lab/var/ and reinstall from scratch
dev/lab/down.sh          # stop, from any environment (data is kept in dev/lab/var/)
dev/php/php dev/lab/seed-documents.php   # test documents of the advanced modal (empty lab only)
```

- Prerequisites: `dev/setup/fetch-php.sh`, `dev/setup/fetch-tools.sh mariadb`, `python3 dev/setup/sync-refs.py` (the lab copies `dev/dolibarr/` and `dev/einvoicing/`). `up.sh` says which one is missing.
- URL `http://127.0.0.1:8091`, login `admin` / `admin`. Overrides: `LAB_HTTP_PORT`, `LAB_DB_PORT` (33306), `LAB_LANG` (fr_FR), `LAB_ADMIN_LOGIN`, `LAB_ADMIN_PASS`, `LAB_IDLE_TIMEOUT` (14400).
- **QontoSync is a copy, not a link**: `up.sh` copies the working tree into `dev/lab/var/dolibarr/htdocs/custom/qontosync/` (same exclusions as `dev/packager.sh`). **Re-run `dev/lab/up.sh` after every code change** before testing; it only recopies the module and restarts what is stopped. Never edit files under `dev/lab/var/`: they are overwritten and are not the source.
- Dolibarr and EInvoicing are copied once, at install. To test newer mirrors after `sync-refs.py`, use `up.sh --reset`.
- `up.sh` is idempotent: each step is skipped when already done, so it is always safe to run.
- Logs in `dev/lab/var/log/`: `php-error.log` (PHP errors and warnings of web requests, empty when all is well: check it after testing a page), `php-server.log` (requests), `mariadb.log`, `dolibarr-install.log`, `configure.log`.
- Database: `dev/tools/mariadb/bin/mariadb --no-defaults -h127.0.0.1 -P33306 -udolibarr -p"$(cat dev/lab/var/db-password)" dolibarr` (tables prefixed `llx_`).
- HTTP checks with curl: fetch the login form token, post it, then reuse the cookie jar:
  ```bash
  J=$(mktemp); B=http://127.0.0.1:8091
  T=$(curl -s -c "$J" -b "$J" "$B/index.php" | grep -o 'name="token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
  curl -s -c "$J" -b "$J" -o /dev/null --data-urlencode "token=$T" -d "actionlogin=login&loginfunction=loginfunction&username=admin&password=admin" "$B/index.php"
  curl -s -b "$J" -o /dev/null -w "%{http_code}\n" "$B/custom/qontosync/reconciliation.php"
  ```
- **Qonto API in the lab: the fake server by default** (see next section). `up.sh` starts `dev/qonto-mock/`, points Dolibarr's proxy (`MAIN_PROXY_*`) at it, enters its credentials in QontoSync, creates the 3 bank accounts of the fake base (`QONTO-MAIN`, `QONTO-EPARG`, `QONTO-OLD`, matched by IBAN) and the 6 suppliers of its invoices, selects Qonto as EInvoicing PDP and imports received invoice lines as free lines. Reconciliation, statements, e-invoicing sync (UBL and Factur-X), reject and mark as paid then work with no real account. Production mode by default; tick sandbox in the QontoSync setup to use the sandbox host (same data, e-invoicing absent, like Qonto).
- `dev/lab/up.sh --real-qonto` stops the fake server and removes its proxy and credentials: the real API is then used, with the user's credentials entered on the QontoSync setup page of the lab. Ask the user for them, never write them in repository files. Plain `up.sh` switches back.
- Dolibarr checks the Qonto hostname with a DNS lookup before calling it (SSRF protection), so the lab needs DNS even with the fake server.
- Run EInvoicing or module code from the CLI against the lab with the lab CA bundle: `dev/php/php -d curl.cainfo=dev/lab/var/run/ca-bundle.pem script.php` (the script requires `dev/lab/var/dolibarr/htdocs/master.inc.php`). EInvoicing sync: `(new Document($db))->cronSyncFlows()` from `/einvoicing/class/document.class.php`.
- It runs the PHP of `dev/php/` (latest by default). To test the 8.2 minimum: `dev/setup/fetch-php.sh --version 8.2.30`, then `dev/lab/down.sh && dev/lab/up.sh` (this replaces the PHP used by the code checks too).
- **Stopping works from any environment.** VS Code runs as a Flatpak: processes started in its terminal (or by Claude Code) live in another PID namespace than those started in a normal host terminal, while the filesystem and the 127.0.0.1 ports are shared. So `up.sh` also starts a small watcher (`dev/lab/lib/watch.sh`, log `dev/lab/var/log/watch.log`) in the same namespace as the lab. `down.sh` creates `dev/lab/var/run/stop`; the watcher (checks every 2 s) then stops the web server, the fake Qonto API and MariaDB, removes the PID files and exits. `down.sh` also stops what it can see itself (PID files, MariaDB through its shared socket) and says "Lab arrêté" only once the ports are really closed.
- **Idle auto-stop**: every web request touches `dev/lab/var/run/last-request` (`lib/server-prepend.php`); the watcher stops the lab when that file is older than `LAB_IDLE_TIMEOUT` seconds (default 14400 = 4 h, `0` disables; read when `up.sh` starts the watcher: `LAB_IDLE_TIMEOUT=600 dev/lab/up.sh`). The reason of any stop is in `watch.log`. If the lab stopped by itself, just run `up.sh` again.
- **If `down.sh` fails** (exit 1, "Le lab répond encore sur le(s) port(s) ..."): the lab runs in another environment without a watcher (e.g. started by an older `up.sh`), and its PIDs are invisible from here. Do not delete PID files; ask the user to copy into a terminal of the host machine the `kill $(ss -ltnp | ...)` command printed by `down.sh` (it kills every PID listening on the lab ports, including the workers of the PHP web server, with a plain `kill`), then to run `dev/lab/down.sh` again to clean up. `ss`, `fuser` and `lsof` are not available inside the Flatpak sandbox: probe ports with bash `/dev/tcp` or curl.
- `up.sh` on a lab already running from another environment (ports answer, PIDs invisible) starts no second instance, never a second MariaDB on the same data, and says so; the module copy and the PHP CLI configuration still run.
- Stop the lab with `dev/lab/down.sh` when your task is done, unless the user wants it kept running.
- Not available on arm64 (MariaDB publishes no arm64 Linux archive).

## Headless Browser (`dev/lab/browse.sh`)

Use it to **see** what a lab page looks like and to catch front-end errors, after any change to templates (`tpl/`), JS (`js/`) or CSS (`css/`): open the page, then read the PNG it prints with the Read tool. `curl` only shows the HTML; this runs the JavaScript and the AJAX calls.

- Install: `dev/setup/fetch-tools.sh browser` (`chrome-headless-shell` from Chrome for Testing in `dev/tools/chrome-headless-shell/`, a standalone Python from python-build-standalone in `dev/tools/python/`, Playwright in the venv `dev/tools/playwright/` built on that Python, and Liberation fonts in `dev/tools/fonts/` only when the system has no font; all pinned and SHA256 checked; Playwright downloads no browser). The lab must be running (`dev/lab/up.sh`, re-run after code changes); `browse.sh` says so when it is not.
- **Not fully self-contained**, unlike PHP and Biome: it does not depend on the system Python, but Chromium needs glibc 2.28+, system shared libraries (NSS, GLib, ATK, X11/xcb, libgbm, ALSA, libudev...; no display needed) and `tar`/`gzip`. These cannot be downloaded. `fetch-tools.sh browser` checks them at every run (even when already installed): it lists missing libraries with the Fedora `dnf` command, installs the Liberation fonts when the system has none, and starts Chromium once. When the browser fails, run it and report its diagnosis to the user: never install system packages yourself. `browse.sh` refuses to start when a library is missing or when the venv is broken (re-run `fetch-tools.sh browser`).
- Chromium runs with `--no-sandbox` (Playwright default; user namespaces are often unavailable, e.g. in Flatpak): only open lab pages or trusted URLs with it.
- It logs in as `admin` (session kept in `dev/lab/var/browser/`), opens the page, waits until no request has been pending for 500 ms (AJAX included, 10 s max), runs the actions in command-line order, takes a screenshot into `dev/lab/var/screenshots/<page>.png`, and prints every problem seen: `console.error`/`console.warning`, uncaught JS exceptions, failed requests, HTTP ≥ 400 responses, new lines of `dev/lab/var/log/php-error.log`. Exit 0 when the page displayed (even with problems), 1 on a timeout or navigation error (then `screenshots/error.png` shows the state).

```bash
dev/lab/browse.sh custom/qontosync/reconciliation.php                    # screenshot + problem report
dev/lab/browse.sh custom/qontosync/reconciliation.php \
    --select '#month=11' --select '#selectbank_rowid=Qonto Compte principal' \
    --click 'input[value=Rechercher]' --full -o dev/lab/var/screenshots/reco.png
dev/lab/browse.sh custom/qontosync/statements.php --text '.fiche' --no-shot   # visible text only
dev/lab/browse.sh custom/qontosync/admin/setup.php --eval "document.querySelectorAll('select').length"
```

- Options: `--full` (whole page height), `--size 390x844` (viewport, default 1440x900), `--element SEL` (screenshot one element), `--dark`, `--no-shot`, `--no-login`, `--text [SEL]`, `--html [SEL]`, `--timeout S`. Actions, run in order and repeatable: `--click SEL`, `--fill SEL=VALUE`, `--select SEL=VALUE` (value or label; works on selects hidden by select2), `--press KEY`, `--wait SEL`, `--wait-ms N`, `--eval JS` (prints the JSON result; promises are awaited), `--goto PAGE`, `--shot NAME` (intermediate screenshot). Dialogs (`confirm`, `alert`) are accepted and printed. `dev/lab/browse.sh --help` lists them all.
- Selectors are Playwright selectors (CSS, `text=...`, `:has-text()`). Dolibarr buttons are often `<input type="submit" value="...">`, not `<button>`, and the left menu has its own « Rechercher » field: prefer ids or `input[value=...]`, and when unsure list the candidates first with `--eval "[...document.querySelectorAll('input[type=submit], button')].map(e => e.outerHTML)" --no-shot`.
- The PHP built-in server serves the nearest parent `index.php` for a missing page, instead of a 404: check the URL printed on the `🌐` line.

## Fake Qonto API Server (`dev/qonto-mock/`)

An emulation of the Qonto endpoints the module uses, built from the local docs (`dev/docs-qonto/`) and serving a committed, deterministic fake database. Use it to try API calls on the fly, to reproduce API errors, or through the lab. Pure PHP (`dev/php/php`), no dependency.

```bash
dev/qonto-mock/serve.sh start|stop|restart|status|run|reset|logs   # background server; `run` = foreground
dev/checks/qonto-mock.sh      # conformance check: committed data = generator output, every endpoint and error
                              # compared with the doc schemas and examples, HTTPS proxy (temporary server, free ports)
dev/php/php dev/qonto-mock/generate.php   # rebuild dev/qonto-mock/data/ after changing the generator (needs dev/einvoicing/)
```

- **Credentials** in `dev/qonto-mock/data/credentials.json` (fake ones, committed): header `Authorization: <slug>:<secret_key>`, plus `X-Qonto-Staging-Token: <staging_token>` for the sandbox. Same data in production and sandbox; the sandbox has no e-invoicing (`/v2/einvoicing/settings` is 404, `e_invoicing` invoices are hidden).
- **Direct port** `http://127.0.0.1:8092` (`QONTO_MOCK_HTTP_PORT`): production at `/v2/...`, sandbox at `/sandbox/v2/...`. Example: `curl -g -H "Authorization: qontosync-lab-4821:<secret_key>" "http://127.0.0.1:8092/v2/transactions?iban=FR7616958000018421000010161&per_page=5"` (`-g` keeps `[]` in parameters literal).
- **Proxy port** `127.0.0.1:8093` (`QONTO_MOCK_PROXY_PORT`, 0 disables it): HTTPS proxy serving `thirdparty.qonto.com` and `thirdparty-sandbox.staging.qonto.co` with a certificate of a lab CA (`dev/qonto-mock/var/certs/ca.pem`, created on first start, never committed); other hosts are tunnelled untouched. This is how the lab reaches it without any change to the module: `curl --proxy http://127.0.0.1:8093 --cacert dev/qonto-mock/var/certs/ca.pem https://thirdparty.qonto.com/v2/organization ...`.
- **Control routes** (direct port only): `GET /__mock/health`, `POST /__mock/reset` (undo writes, scenarios and request log; also done at every start), `GET /__mock/requests` (requests received), `POST /__mock/scenarios` with e.g. `{"method":"GET","path":"/v2/transactions*","status":503,"times":2}` (options: `mode`, `delay_ms`, `body`, `headers`) to make the next matching calls fail, `GET`/`DELETE /__mock/scenarios`.
- **Data** (`dev/qonto-mock/data/`, fixed dates up to 2026-11-30): organization with 3 accounts (main, savings, closed), 766 transactions of every documented operation type and status (including pay later, financing installments, deferred card repayment, direct debit hold) with consistent balances, VAT, cashflow categories, labels and receipts, 50 monthly PDF statements, 213 attachments, 18 supplier invoices (14 e-invoices, 7 UBL and 7 Factur-X — the only formats Qonto distributes, never bare CII — all statuses, one UBL credit note; one invoice from an integration with `meta`). Writes (reject, mark as paid) go to `dev/qonto-mock/var/state/`, never to `data/`.
- Behaviour follows the docs: pagination limits, filters, sorting, error codes and bodies, `X-Tyk-Trace-Id`, reject rules (AFNOR `declined_reason_code` required for French e-invoices, forbidden otherwise), mark-as-paid transitions, signed download URLs that expire. Fix the mock when it disagrees with the docs, then run `dev/checks/qonto-mock.sh`. `check.php` also requires every documented property in every object, replays each error example of the docs with identical JSON, and compares the 200 responses with the doc examples (keys and key order). Properties the docs return only in some cases are listed in `CONDITIONAL_PROPERTIES`, contradictions inside the docs in `KNOWN_DEVIATIONS`.
- Log: `dev/qonto-mock/var/server.log` (one line per request, with mode and status).

## How to Use Each Reference

1. **Qonto API Documentation (`dev/docs-qonto/`)**:
   - Consult `dev/docs-qonto/` first before searching the web.
   - Start by searching or reading `dev/docs-qonto/INDEX.md` (local relative links) or `dev/docs-qonto/llms.txt`.
   - Open the individual `.md` files (`dev/docs-qonto/api-reference/business-api/...`, `dev/docs-qonto/guides/...`, `dev/docs-qonto/ai-instructions.md`) for full OpenAPI 3.1.1 schemas and examples.
2. **Dolibarr Core Reference (`dev/dolibarr/`)**:
   - Inspect `dev/dolibarr/htdocs/` for core classes, bank/invoice/payment APIs, hooks, and Dolibarr module patterns matching the latest stable release.
3. **EInvoicing Reference (`dev/einvoicing/`)**:
   - Inspect `dev/einvoicing/` and `dev/einvoicing/doc/` (such as `ADD-A-PDP-PROVIDER.md`, `LIFECYCLE-STATUSES.md`, and `COVERAGE-AND-LIMITS.md`) for PDP/PA e-invoicing workflows and Factur-X integration patterns.
