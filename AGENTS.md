# QontoSync – Agent Instructions

Dolibarr module (Dolibarr 24–25, PHP 8.2+) synchronizing bank data with Qonto.

- **Read first and follow:** [`.agents/rules/qontosync.md`](.agents/rules/qontosync.md) (architecture, security, translations, packaging). It overrides generic Dolibarr skills (`skill-doli-*`).
- **Local references** (Qonto API docs, Dolibarr core, EInvoicing): see [`.agents/skills/qontosync/SKILL.md`](.agents/skills/qontosync/SKILL.md). If `dev/docs-qonto/INDEX.md`, `dev/dolibarr/` or `dev/einvoicing/` are missing, run `python3 dev/setup/sync-refs.py --if-older-than 7d` and consult them before searching the web.
- **Never commit or push** unless the user explicitly asks.
- Keep dev-only tooling inside `.agents/` or `dev/` (plus this file and `.claude/`, which `dev/packager.sh` strips from release zips).
