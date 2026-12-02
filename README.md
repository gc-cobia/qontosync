# QontoSync for Dolibarr

Manual bank reconciliation module between Qonto and Dolibarr, operating in real time without storing banking data on third-party servers.

## Functional Overview

### Real-Time Transaction Retrieval
- Select a Dolibarr bank account and a period (month/year) to fetch Qonto transactions directly via the Qonto API.
- Test configurations safely using Qonto's Sandbox mode.

### Reconciliation & Matching
- **Automatic Suggestions**: Proposes matching Dolibarr bank entries, customer/supplier invoices, VAT declarations, social contributions, salaries, and expense reports based on exact amounts.
- **Advanced & Partial Matching**: Link a transaction to multiple documents for the same third party, handle partial payments, and filter documents with live search.
- **Batch Reconciliation**: Select and reconcile multiple documents at once in selection order (FIFO).
- **Manual Linking & Unlinking**: Link a Qonto transaction to an existing Dolibarr bank entry or unlink previously reconciled operations in one click.
- **Various Payments**: Create Various Payments (Opérations Diverses) directly from a Qonto transaction line.

### Bank Statements & Multicurrency
- **Statement Control & Archiving**: Compare monthly balances between Dolibarr and Qonto, and import official Qonto PDF bank statements directly into Dolibarr's document management (EDM).
- **Multicurrency Support**: Reconcile foreign-currency invoices with automatic handling of exchange rate gains and losses.

### Configuration & Customization
- **Payment Mode Mapping**: Map Qonto transaction types (transfer, card, direct debit, check) to your Dolibarr payment modes.
- **Custom Statement References**: Define your own bank statement reference format using date patterns (e.g. `QONTO-{Y}-{m}`).
- **Visual Preferences**: Customize badge colors for light and dark themes.

### Supplier E-Invoices (EInvoicing provider)
QontoSync registers **Qonto** as an access point (PDP) of the community module [EInvoicing](https://github.com/Dolibarr/einvoicing).
- **Reception only**: the supplier e-invoices received by the Qonto accredited platform are imported as Dolibarr supplier invoices (Factur-X PDF, CII or UBL XML). Sending customer invoices through Qonto is not supported by this provider.
- **Statuses sent back to Qonto**: a refusal (with an AFNOR reason code) rejects the invoice on Qonto, and "payment sent" / "paid" mark it as paid. "Approved" has no equivalent in the Qonto API: it is only recorded in Dolibarr (with a note), so approving or validating a received invoice works as usual. The other lifecycle statuses are not supported.
- **Invoices refused on Qonto**: an invoice already refused in the Qonto app when it is imported is recorded as refused and abandoned in Dolibarr (as when it is refused from Dolibarr), so it never reaches the accounting. The note of the refusal is kept; Qonto gives no AFNOR reason code.
- **Setup**: enable EInvoicing, go to its setup page (**Setup > Modules > E-invoicing**) and select **Qonto** as the platform partner. There is no credential to enter there: the Qonto slug, API key and sandbox mode stay in the QontoSync setup. The import options (automatic creation of suppliers and products, free lines, catch-all product...) are the `EINVOICING_*` settings of EInvoicing.
- **Synchronization**: use the synchronize button of the EInvoicing document list, or its scheduled job (cron).
- **Sandbox**: Qonto has no e-invoicing in its sandbox. With the sandbox mode enabled, nothing can be received. Qonto has a single environment (chosen by the QontoSync sandbox mode), the "real mode" switch of EInvoicing has no effect on this provider.

## Prerequisites

The following native Dolibarr module must be enabled:
- **Bank & Cash** (`modBanque`)

The following modules are optional (the module checks if they are enabled before proposing their documents):
- **EInvoicing** community module, version 1.4.0 or above (only to import supplier e-invoices from Qonto; with an older version, Qonto is not offered as a provider)
- **Invoices** (`modFacture`)
- **Supplier Invoices** (`modFournisseur`)
- **Taxes** (`modTax`)
- **Salaries** (`modSalaries`)
- **Expense Reports** (`modExpenseReport`)

## Permissions

QontoSync is an accounting tool: its permissions are meant for the people in charge of the bank reconciliation. **They do not check the Dolibarr permissions of the documents they read or pay**: a QontoSync permission grants by itself the extended rights below, whatever the user's other permissions. Grant them only to users who should hold these extended rights.

| QontoSync permission | What it allows | Extended rights granted (Dolibarr equivalent) |
|---|---|---|
| Bank reconciliation: view | Reconciliation page: Qonto transactions of the account, Dolibarr bank entries, and the unpaid documents of every type with their third party and remaining amount: customer and supplier invoices, VAT, social contributions, **salaries (with the employee's name and period)**, expense reports | Bank: read · Customer invoices: read · Supplier invoices: read · Taxes: read · Salaries: read all · Expense reports: read all |
| Bank reconciliation: link | Creates the payments of the documents above and their bank entries, marks the documents as paid (including the closing of an exchange rate difference), links an existing bank entry (its dates are updated) and reconciles the entries with the statement reference | Customer invoices: issue payments · Supplier invoices: create · Taxes: create · Salaries: create/modify · Expense reports: pay · Bank: modify and reconcile |
| Bank reconciliation: unlink | Removes the Qonto link and the reconciliation (statement reference) of a bank entry of the account. The payment is kept | Bank: reconcile |
| Bank reconciliation: create various payments | Creates a various payment with its bank entry and accounting code, reconciles it and stores the attached file in its documents | Bank: modify |
| Bank statements: view | Statements page: monthly balances of Dolibarr and Qonto, list of the Qonto statements | Bank: read |
| Bank statements: import | Downloads the Qonto PDF statements into the documents of the bank account statements | Bank: modify (statement documents) |

The actions are run from the pages, so in practice the view permission of a page is needed to use its actions.

## Useful Links & Resources

To use this module, you need Qonto API credentials. You can manage them on the official Qonto platforms:
- **Qonto Developer Portal**: [https://developers.qonto.com/](https://developers.qonto.com/) (To create your API Keys and Login/Slug).
- **API Documentation**: [https://api-doc.qonto.com/](https://api-doc.qonto.com/) (Technical details on endpoints and Sandbox mode).
- **Qonto Help Center**: For any questions regarding your business account permissions.

## Installation & Usage

1. Copy the `qontosync` folder into your Dolibarr `custom` directory.
2. Enable the module in **Home > Setup > Modules/Applications**.
3. Go to the module setup to enter your API Key and configure mappings.
4. Go to **Bank > QontoSync** to start reconciling your transactions.

> **Upgrading:** after replacing the files, you may need to disable then re-enable QontoSync in **Home > Setup > Modules/Applications** for the changes of the new version to be taken into account.

## Development Environment

The repository ships its own development tooling under `dev/`: no system PHP, database, Node or container is needed, and nothing is installed system-wide. All of it is excluded from the release zip. Requirements: Linux, `bash`, `python3` and `curl`. The test lab also needs an x86_64 machine, because MariaDB publishes no ARM64 Linux archive.

### Setup

From the repository root:

```bash
dev/setup/fetch-php.sh              # static PHP CLI into dev/php/
dev/setup/fetch-tools.sh            # PHPStan, Biome and MariaDB into dev/tools/ (SHA256 checked)
python3 dev/setup/sync-refs.py      # local references: Qonto API docs, latest Dolibarr and EInvoicing releases
```

### Code Checks

```bash
dev/checks/phpstan.sh               # PHP static analysis (level 5, PHP 8.2 to 8.5)
dev/checks/biome.sh                 # JavaScript and CSS lint
dev/checks/qonto-mock.sh            # fake Qonto API checked against the Qonto documentation
```

### Test Lab

`dev/lab/up.sh` starts a disposable Dolibarr with EInvoicing and QontoSync enabled, on `http://127.0.0.1:8091` (login `admin` / `admin`). It runs MariaDB and the PHP built-in server as the current user, listening on 127.0.0.1 only, and keeps all its state in `dev/lab/var/`.

```bash
dev/lab/up.sh                       # start (installs everything on the first run)
dev/lab/up.sh --reset               # reinstall from scratch
dev/lab/up.sh --real-qonto          # use the real Qonto API instead of the fake one
dev/lab/down.sh                     # stop
```

QontoSync is copied into the lab, not linked: run `dev/lab/up.sh` again after each code change.

### Fake Qonto API

By default, the lab talks to a fake Qonto API (`dev/qonto-mock/`), so the module can be tried without a Qonto account. It is already configured: credentials, bank accounts, suppliers and EInvoicing provider.

- **Data**: a fixed fake company with 3 bank accounts, transactions of every type, monthly PDF statements, receipts and supplier e-invoices (UBL and Factur-X).
- **Modes**: production and sandbox, with the same fake credentials. The sandbox also needs its token, and has no e-invoicing, as on Qonto.
- **Behaviour**: follows the Qonto API documentation, including pagination, filters and error responses.
- **Reaching it**: Dolibarr goes through its HTTPS proxy setting, so the module code is unchanged.
- **Error scenarios**: routes make the next calls fail, e.g. to reproduce a Qonto outage.
- **Standalone use**: `dev/qonto-mock/serve.sh start` serves it outside the lab, to try API calls with `curl`.

Details on every tool are in [`.agents/skills/qontosync/SKILL.md`](.agents/skills/qontosync/SKILL.md).

---
Developed for Dolibarr.