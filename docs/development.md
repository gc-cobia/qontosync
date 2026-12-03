# Development environment

[Documentation](index.md) · [Français](fr/development.md)

The repository ships its own development tooling under `dev/`: no system PHP, database, Node or container is needed, and nothing is installed system-wide. All of it is excluded from the release zip. Requirements: Linux, `bash`, `python3` and `curl`. The test lab also needs an x86_64 machine, because MariaDB publishes no ARM64 Linux archive.

## Setup

From the repository root:

```bash
dev/setup/fetch-php.sh              # static PHP CLI into dev/php/
dev/setup/fetch-tools.sh            # PHPStan, Biome and MariaDB into dev/tools/ (SHA256 checked)
python3 dev/setup/sync-refs.py      # local references: Qonto API docs, latest Dolibarr and EInvoicing releases
```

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
dev/lab/down.sh                     # stop
```

QontoSync is copied into the lab, not linked: run `dev/lab/up.sh` again after each code change.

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
