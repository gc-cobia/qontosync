---
trigger: always_on
---

# QontoSync Project Rules

These rules apply to the entire QontoSync repository and override conflicting instructions from generic Dolibarr skills (`skill-doli-*`).

## Platform & PHP
- Target **Dolibarr 24–25** (required dependency: `modBanque`) and **PHP 8.2+**.
- PHP 8.x syntax is allowed. Only add `declare(strict_types=1);` on new, self-contained classes where all external inputs/returns are strictly typed (Dolibarr core APIs and DB rows often return strings or `null`).
- Never commit or push unless the user explicitly asks.

## Architecture
- Preserve QontoSync's decoupled architecture:
  - Entry pages (`reconciliation.php`, `statements.php`, `admin/*.php`) handle auth/permissions and render `tpl/*.tpl.php` with versioned `js/*.js` assets (`qontosyncVersionedAssets()`).
  - Interactive actions go through the JSON router `ajax/router.php` -> `ajax/*.ctrl.php` controllers -> domain classes in `class/`.
  - Do not refactor existing AJAX/JS/template flows into monolithic `/* Actions */` + `/* Views */` PHP pages.

## Namespace & Class Names
- The classes and traits of `class/` and the controllers of `ajax/*.ctrl.php` live in the `QontoSync` namespace (flat, no sub-namespace), with a short name and a file name without the `qonto` prefix: `QontoSync\Updater` in `class/reconciliation/updater.class.php`, `QontoSync\AdminController` in `ajax/admin.ctrl.php` (`ajax/router.php` adds the namespace to the controller name it builds). The namespace is what prevents collisions with Dolibarr and other modules, so never declare a new one in the global namespace.
- `class/` has one folder per section (`bank/`, `reconciliation/`, `einvoicing/`); a class that serves several sections stays at its root (`api.class.php`, `ged.class.php`, `token.class.php`). A file is named after its class, in lower case (`Updater` in `updater.class.php`). When the folder already says what the class is about, the file keeps only the role of the class: `QontoSync\AccountLinker` is in `class/bank/linker.class.php`.
- Each section has the SQL queries that read in its own `repository.class.php`, in a class named after what the section handles, with the `Repo` suffix: `QontoSync\AccountRepo` in `class/bank/repository.class.php`, `QontoSync\ReconciliationRepo` in `class/reconciliation/repository.class.php`. There is no repository shared by the sections.
- A repository is read-only. A query that writes stays in the class that does the action: `AccountLinker::unlink()`, `Updater::unlinkTransaction()`.
- These stay global, because something outside the module builds their name: `modQontosync` and `ActionsQontosync` (Dolibarr), the classes of `class/einvoicing/` (EInvoicing finds the file of a provider from its class name). The functions of `lib/qontosync.lib.php` stay global too, with their `qontosync` prefix.
- Inside the namespace, write Dolibarr classes fully qualified in place, in code and in docblock types: `\Account`, `new \AccountLine($db)`, `@param \DoliDB $db`. Do not import them with `use`. Functions and constants need nothing (`dol_syslog()`, `LOG_ERR`). A class name in a string is already fully qualified (`'Facture'`).
- A Dolibarr class left unqualified there does not fail: a `catch` or an `instanceof` on it silently never matches. `dev/checks/phpstan.sh` reports it as an unknown class: run it after any change in a namespaced file.
- In a global file (page, template, lib, `class/einvoicing/`, test), import the module classes at the top: `use QontoSync\Api;`.
- Loading stays explicit, with no autoloader: `if (!class_exists(Api::class)) dol_include_once('/qontosync/class/api.class.php', Api::class);` (`trait_exists()` for a trait).
- In a test, the stand-in of a module class is declared in the `QontoSync` namespace, those of Dolibarr classes in the global one.

## Security & Dolibarr APIs
- Always enforce multi-entity / bank-account ownership checks via `QontoSync\AccountTrait::isAccountAllowed()` before reading or mutating account data.
- Enforce Dolibarr permissions (`$user->hasRight('qontosync', ...)`), `socid === 0` checks, and CSRF validation (`currentToken()`).
- Prevent SQL injection strictly: cast integers with `(int)`, floats with `(float)`, escape strings with `$this->db->escape()`, and always use `$this->db->prefix()`.
- Escape dynamic HTML output and attributes with `dol_escape_htmltag()`.
- Prefer Dolibarr wrappers and helpers: `getURLContent()` (never raw cURL), `isModEnabled()`, `getDolGlobalString()`, `getDolGlobalInt()`, `getDolGlobalBool()`, `GETPOST()`, `GETPOSTINT()`.

## Translations (Overrides Dolibarr Core Transifex Rule)
- QontoSync does **not** use Transifex.
- Use PascalCase translation keys and keep all four locale files synchronized when adding or updating keys:
  - `langs/en_US/qontosync.lang`
  - `langs/fr_FR/qontosync.lang`
  - `langs/es_ES/qontosync.lang`
  - `langs/de_DE/qontosync.lang`
- Keys used only by the setup pages (`admin/*.php`, their template and controller `ajax/admin.ctrl.php`, and `qontosyncAdminPrepareHead()`) live in `langs/<locale>/qontoadmin.lang` (loaded as `qontoadmin@qontosync` by the setup pages and their controller only), kept in sync across the same four locales. A key also used outside the setup pages stays in `qontosync.lang`.
- E-invoicing keys (`QontoPDP*`, used by `class/einvoicing/` and the `einvoicingproviders` hook) live in a separate domain, `langs/<locale>/qontoeinvoicing.lang` (loaded as `qontoeinvoicing@qontosync`), kept in sync across the same four locales. Do not name it `einvoicing.lang`: Dolibarr tracks loaded domains without the module suffix, so it would collide with the EInvoicing module's own `einvoicing@einvoicing`.

## Documentation
- User and developer documentation lives in `docs/` (English) and `docs/fr/` (French, same file names). When a change affects what users see or do (setting, page, permission, message, dev tool), update the matching page in both languages in the same change. `README.md` and `LISEZMOI.md` stay short and link to `docs/`.
- `docs/` is excluded from the release zip by `dev/packager.sh`.

## Local References & Packaging
- Consult local references (`dev/docs-qonto/`, `dev/dolibarr/`, `dev/einvoicing/`) per `.agents/skills/qontosync/SKILL.md` before searching the web.
- Keep all dev-only tooling inside `.agents/` or `dev/` so `dev/packager.sh` cleanly excludes them from release zips.
- The root `VERSION` file is the latest **published** release, read on `main` by installed instances (`url_last_version`). Never raise it along with `$this->version`: only after the release is tagged and published (see `docs/development.md`).
