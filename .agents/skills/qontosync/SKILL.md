---
name: qontosync
description: >-
  Use this skill when developing QontoSync, integrating Qonto API endpoints
  (auth, transactions, statements, webhooks, e-invoicing, OpenAPI schemas),
  checking Dolibarr core APIs/conventions, inspecting the EInvoicing module
  reference, bootstrapping and refreshing local dev references in dev/, or
  running local code checks (php -l, PHPStan, Biome for JS/CSS).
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

## Local Code Checks (PHP CLI, PHPStan, Biome)

No system PHP or Node is required: the dev tooling installs its own, under gitignored folders excluded from release zips.

```bash
dev/setup/fetch-php.sh    # static PHP CLI into dev/php/ (latest; --version 8.2.30 to test the 8.2 minimum)
dev/setup/fetch-tools.sh  # PHPStan and Biome into dev/tools/ (pinned versions, SHA256 checked before use)
dev/php/php -l <file>     # PHP syntax check
dev/checks/phpstan.sh     # PHP static analysis (needs dev/dolibarr/ and dev/einvoicing/ from sync-refs.py)
dev/checks/biome.sh       # JavaScript (js/) and CSS (css/) lint
```

- `dev/checks/phpstan.neon` analyses the module at level 5 for PHP 8.2; Dolibarr and EInvoicing sources are scanned only to resolve symbols.
- Known errors live in `dev/checks/phpstan-baseline.neon`, so `dev/checks/phpstan.sh` reports only new ones: run it after changing PHP code and fix what it reports. Never add new entries to the baseline to silence an error; after fixing baselined errors, shrink it with `dev/checks/phpstan.sh --generate-baseline`.
- `dev/checks/biome.jsonc` uses Biome's recommended rules plus `noUndeclaredVariables` (only `$`/`jQuery` are declared globals), with a few style-only rules turned off; formatting is disabled. Run `dev/checks/biome.sh` after changing JS or CSS: the code has no findings, so it fails on any warning or error: fix what it reports. Do not reformat files or disable rules to silence a finding.

## How to Use Each Reference

1. **Qonto API Documentation (`dev/docs-qonto/`)**:
   - Consult `dev/docs-qonto/` first before searching the web.
   - Start by searching or reading `dev/docs-qonto/INDEX.md` (local relative links) or `dev/docs-qonto/llms.txt`.
   - Open the individual `.md` files (`dev/docs-qonto/api-reference/business-api/...`, `dev/docs-qonto/guides/...`, `dev/docs-qonto/ai-instructions.md`) for full OpenAPI 3.1.1 schemas and examples.
2. **Dolibarr Core Reference (`dev/dolibarr/`)**:
   - Inspect `dev/dolibarr/htdocs/` for core classes, bank/invoice/payment APIs, hooks, and Dolibarr module patterns matching the latest stable release.
3. **EInvoicing Reference (`dev/einvoicing/`)**:
   - Inspect `dev/einvoicing/` and `dev/einvoicing/doc/` (such as `ADD-A-PDP-PROVIDER.md`, `LIFECYCLE-STATUSES.md`, and `COVERAGE-AND-LIMITS.md`) for PDP/PA e-invoicing workflows and Factur-X integration patterns.
