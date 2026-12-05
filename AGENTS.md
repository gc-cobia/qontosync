# QontoSync – Agent Instructions

Dolibarr module (Dolibarr 24–25, PHP 8.2+) synchronizing bank data with Qonto.

- **Read first and follow:** [`.agents/rules/qontosync.md`](.agents/rules/qontosync.md) (architecture, security, translations, packaging). It overrides generic Dolibarr skills (`skill-doli-*`).
- **Local references** (Qonto API docs, Dolibarr core, EInvoicing): see [`.agents/skills/qontosync/SKILL.md`](.agents/skills/qontosync/SKILL.md). If `dev/docs-qonto/INDEX.md`, `dev/dolibarr/` or `dev/einvoicing/` are missing, run `python3 dev/setup/sync-refs.py --if-older-than 7d` and consult them before searching the web.
- **Local test lab**: `dev/lab/up.sh` starts a disposable Dolibarr + EInvoicing + QontoSync on `http://127.0.0.1:8091` (admin/admin), without containers; `dev/lab/down.sh` stops it. QontoSync is copied into it: re-run `up.sh` after each code change. The lab uses the fake Qonto API by default (`--real-qonto` for the real one). Details in the same `SKILL.md`.
- **Headless browser**: `dev/lab/browse.sh <page> [actions]` opens a lab page logged in, takes a screenshot (read it to check the rendering) and reports JS console errors, failed requests and new PHP errors; install it with `dev/setup/fetch-tools.sh browser`. Use it after changing templates, JS or CSS. Details in the same `SKILL.md`.
- **Fake Qonto API**: `dev/qonto-mock/serve.sh start` serves the endpoints the module uses on fake data (`http://127.0.0.1:8092`, credentials in `dev/qonto-mock/data/credentials.json`), to try API calls or force API errors without a Qonto account; `dev/checks/qonto-mock.sh` checks it against the docs. Details in the same `SKILL.md`.
- **Never commit or push** unless the user explicitly asks.
- Keep dev-only tooling inside `.agents/` or `dev/` (plus this file and `.claude/`, which `dev/packager.sh` strips from release zips).
