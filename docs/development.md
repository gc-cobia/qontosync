# Development environment

[Documentation](index.md) · [Français](fr/development.md)

The repository ships its own development tooling under `dev/`: no system PHP, database, Node or container is needed, and nothing is installed system-wide. All of it is excluded from the release zip. Requirements: Linux, `bash`, `python3` and `curl`. The test lab also needs an x86_64 machine, because MariaDB publishes no ARM64 Linux archive. The headless browser also relies on libraries of the system (see [Headless browser](#headless-browser)).

## Setup

From the repository root:

```bash
dev/setup/fetch-php.sh              # static PHP CLI into dev/php/
dev/setup/fetch-tools.sh            # PHPStan, Biome, MariaDB and the headless browser into dev/tools/ (SHA256 checked)
python3 dev/setup/sync-refs.py      # local references: Qonto API docs, latest Dolibarr and EInvoicing releases
```

`fetch-tools.sh` installs pinned versions, each checked against its SHA256 before use. At most once every 7 days, it also looks for newer releases of these tools and lists them. It does not install them: each version goes with its SHA256 in the script, so upgrading is a manual change, described at the top of `dev/setup/fetch-tools.sh`. `--check-updates` looks right away, `--no-update-check` skips the lookup.

## Code checks

```bash
dev/checks/phpstan.sh               # PHP static analysis (level 5, PHP 8.2 to 8.5)
dev/checks/biome.sh                 # JavaScript and CSS lint
dev/checks/qonto-mock.sh            # fake Qonto API checked against the Qonto documentation
```

## Test lab

`dev/lab/up.sh` starts a disposable Dolibarr with EInvoicing and QontoSync enabled, on `http://127.0.0.1:8091` (login `admin` / `admin`). It runs MariaDB and the PHP built-in server as the current user, listening on 127.0.0.1 only, and keeps all its state in `dev/lab/var/`.

```bash
dev/lab/up.sh                       # start (installs everything on the first run)
dev/lab/up.sh --reset               # reinstall from scratch
dev/lab/up.sh --real-qonto          # use the real Qonto API instead of the fake one
dev/lab/down.sh                     # stop (from any environment)
dev/php/php dev/lab/seed-documents.php   # create the test documents (empty lab)
```

QontoSync is copied into the lab, not linked: run `dev/lab/up.sh` again after each code change.

A new lab has no invoice. `dev/lab/seed-documents.php` creates the documents used to try the advanced reconciliation dialog: the third parties TIERS TEST ALPHA and TIERS TEST BETA, 11 customer invoices and credit notes and 11 supplier invoices and credit notes, dated 1 October 2026 and validated. It does nothing when the lab already has an invoice.

`up.sh` also starts a small watcher (`dev/lab/lib/watch.sh`, log `dev/lab/var/log/watch.log`) that stops the lab when `dev/lab/down.sh` asks it to, or after `LAB_IDLE_TIMEOUT` seconds without a web request (default 14400, i.e. 4 hours; `0` disables it). This lets `down.sh` stop a lab from any environment, for example a normal terminal and the terminal of VS Code installed as a Flatpak, which have separate process IDs but share files and ports. `down.sh` prints "Lab arrêté" only when the ports are really closed; otherwise it exits with an error and gives the commands to run in a terminal of the host machine (`ss -ltnp | grep -E ':(8091|33306|8092|8093)'`, then `kill <pid>`). Running `up.sh` on a lab that already runs elsewhere starts nothing twice.

### Headless browser

`dev/lab/browse.sh` opens a lab page in a headless Chromium, logged in as `admin`, and takes a screenshot into `dev/lab/var/screenshots/`. It also reports JavaScript errors, failed requests and new PHP errors. Actions can be chained: click, fill a field, choose an option, wait for an element, run JavaScript. `dev/setup/fetch-tools.sh browser` installs it in `dev/tools/`: Chrome for Testing, a standalone Python and Playwright.

```bash
dev/lab/browse.sh custom/qontosync/reconciliation.php
dev/lab/browse.sh custom/qontosync/reconciliation.php --select '#month=11' --click 'input[value=Rechercher]' --full
dev/lab/browse.sh --help            # all options and actions
```

The browser installs nothing on the system: no root, no package. It brings its own things:

- **Python**: a standalone CPython from python-build-standalone, in `dev/tools/python/`. Playwright runs in a virtual environment built on it, so the browser works the same whether or not the system has Python, and a system Python upgrade does not break it.
- **Fonts**, only when the system has none: Liberation fonts in `dev/tools/fonts/`, with the same metrics as Arial, Times New Roman and Courier New. Without any font, Chromium draws no text on the screenshots.

Unlike PHP and Biome, which are static binaries, Chromium still uses what the system provides:

- **C library**: glibc 2.28 or later. musl distributions such as Alpine are not supported.
- **Shared libraries** that Chromium does not bundle: NSS/NSPR, GLib, ATK and AT-SPI, D-Bus, X11/xcb (`libX11`, `libxcb`, `libXcomposite`, `libXdamage`, `libXext`, `libXfixes`, `libXrandr`), `libxkbcommon`, `libgbm`, `libdrm`, ALSA (`libasound`), `libudev` and `expat`. No display or X server is needed, only the libraries. A desktop installation already has them. Minimal servers, containers and CI images usually lack some.
- **Commands**: `tar` and `gzip`, to extract the archives.
- **Architecture**: x86_64 or ARM64. ARM64 is untested, and the lab itself needs x86_64.
- **Disk space**: about 580 MB in `dev/tools/` (Chromium 280 MB, Python 115 MB, Playwright and its bundled Node 185 MB), for about 220 MB downloaded.

The C library and the shared libraries cannot be downloaded the same way: they are part of the distribution, and copies taken from elsewhere would have to match its glibc and bring their own dependencies. The script says which ones to install instead.

`dev/setup/fetch-tools.sh browser` checks all of this each time it runs, even when the browser is already installed:

- It lists the missing libraries, with the `dnf` command that installs them on Fedora.
- It installs the Liberation fonts when the system has no font.
- It starts Chromium once on a test page.

When everything is installed with `dev/setup/fetch-tools.sh` and no tool named, a missing prerequisite only skips the browser and the other tools are still installed. On Fedora Silverblue and other atomic variants, add missing libraries in a toolbox.

Chromium runs without its sandbox (`--no-sandbox`, the Playwright default). The sandbox needs unprivileged user namespaces, which are often unavailable, for example inside Flatpak or under AppArmor on Ubuntu 24.04 and later. This is fine for the pages of the local lab, but do not use the browser to visit untrusted sites.

## Fake Qonto API

By default, the lab talks to a fake Qonto API (`dev/qonto-mock/`), so the module can be tried without a Qonto account. It is already configured: credentials, bank accounts, suppliers and EInvoicing provider.

- **Data**: a fixed fake company with 3 bank accounts, transactions of every type, monthly PDF statements, receipts and supplier e-invoices (UBL and Factur-X).
- **Modes**: production and sandbox, with the same fake credentials. The sandbox also needs its token, and has no e-invoicing, as on Qonto.
- **Behaviour**: follows the Qonto API documentation, including pagination, filters and error responses.
- **Reaching it**: Dolibarr goes through its HTTPS proxy setting, so the module code is unchanged.
- **Error scenarios**: routes make the next calls fail, e.g. to reproduce a Qonto outage.
- **Standalone use**: `dev/qonto-mock/serve.sh start` serves it outside the lab, to try API calls with `curl`.

## Release

`dev/packager.sh` builds `dev/module_qontosync-x.y.zip` from the current commit (`git archive HEAD`); the working tree must be clean. Development files (`dev/`, `docs/`, `.agents/`, `.claude/`, `AGENTS.md`, `VERSION`) are left out of the zip.

The root `VERSION` file holds the latest **published** version: installed instances read it on the `main` branch to report updates. It is not the version being developed (`$this->version` in the module descriptor). Release in this order:

1. Build the zip with `dev/packager.sh`.
2. Tag the commit `x.y`, push the tag and publish the release with its zip.
3. Only then, put `x.y` in `VERSION` and push it to `main`.

`dev/packager.sh` refuses to build if `VERSION` names a version that has no git tag.

## Documentation

This documentation lives in `docs/`, in English, with the French translation in `docs/fr/` under the same file names. Update both languages in the same change.

Details on every tool are in [`.agents/skills/qontosync/SKILL.md`](../.agents/skills/qontosync/SKILL.md).
