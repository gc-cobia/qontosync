# Changelog

## [1.6]

### Security
- The Dolibarr log no longer receives the database and Dolibarr error messages, and the values from Qonto or from the browser that QontoSync writes in it (transaction identifiers, document types, bank entry IDs) are cleaned first: control characters, line breaks included, are removed and the length is capped, so they can no longer forge or flood log lines. The bank statement reference format is cleaned the same way and cut to 50 characters.
- Stricter checks before paying or linking: the bank account must be given by a positive integer ID (anything else is refused without reading the database), the entities of the documents are compared strictly, only validated invoices and unpaid documents can be paid, and the bank entry to link must belong to the checked account.

### Added
- Dolibarr can tell when a newer QontoSync release is published, with the **Check for external modules updates** button of the Modules/Applications page.
- Internal transfer from the action menu (☰) of a transaction not yet reconciled: creates the transfer between the account of the transaction and another bank account, like Dolibarr's own internal transfer (one bank entry in each account, linked to each other; amount asked on the other account when its currency differs), then links and reconciles the entry of the account of the transaction. Requires the new permission *Bank reconciliation: create internal transfers*.
- Advanced reconciliation dialog: a footer that stays visible at the bottom shows live the transaction amount, the total imputed on the ticked documents and what remains to impute, all with the sign of the transaction (green when balanced, red when exceeded), next to the **Validate** button, which stays disabled until the transaction is fully imputed. For a refund (customer credit notes refunded by a debit, supplier credit notes refunded by a credit), the automatic amounts on the credit notes are negative, as the server expects.
- Link between the Dolibarr bank accounts and the bank accounts of the Qonto organization (Qonto accounts and external accounts connected to Qonto), in the new **Bank accounts** tab of the setup. On the first visit, the accounts are linked by IBAN; a Dolibarr bank account whose Qonto account no longer exists can be unlinked. The bank account card shows a **Qonto account** badge on the linked accounts.
- **Synchronize with Qonto** button of the **Bank accounts** tab: links the accounts by IBAN again, stores the Qonto IBAN certificate (RIB) of each linked account in its linked files (`RIB-Qonto-<ref>.pdf`, replaced at each synchronization), then offers to create the Dolibarr bank accounts still missing (initial balance 0 on January 1st, reference and label to check) and to update the linked ones from Qonto: label, IBAN, BIC, currency, status, bank address, state and web site, and account owner, only the checked values. The **Update from Qonto** button of the bank account card does the same for one account (permission *Setup financial accounts*).
- Advanced reconciliation dialog: the reference of each document opens its Dolibarr card in a new tab.

### Changed
- The reconciliation and bank statements pages only offer the bank accounts linked to a Qonto account, and their server calls refuse the others; when none is linked, a message asks to link them in the setup.
- Unified loading indicator: on the reconciliation and bank statements pages, a search or an action (linking, unlinking, various payment, internal transfer, import of the statements) shows its loading message in a pop-up over the current results, or over the advanced reconciliation dialog while it is saved, instead of replacing them. When the call fails or finds no transaction, the previous results stay and the error is shown as a notification. When the list cannot be refreshed after an action, it is blocked, with a message asking to click **Search** again.
- Improved handling of foreign-currency invoices (Multicurrency module): when the Qonto transaction was made in the currency of the invoices, the payment is still recorded in euros, the amount of the bank line, and each invoice gets its share of the amount in its currency, in proportion to its amount imputed in euros. An invoice paid in full in its currency is closed automatically: marked as paid when nothing is left in euros either, otherwise closed with an exchange rate difference (close code `ExchangeRate`). An invoice not paid in full in its currency stays unpaid. Invoices in the currency of the transaction and invoices in another currency cannot be paid by the same transaction.

### Fixed
- The "hide already linked transactions" switch of the reconciliation page is now stored per user instead of globally, so concurrent users no longer overwrite each other's setting. The table only follows the switch once the setting is saved.
- The **Validate** button of the advanced reconciliation dialog stays inside the dialog: it floated at the bottom of the browser window, over the page and outside the dialog.
- The bank entry created when a Qonto transaction pays a document is labelled like the payments made from Dolibarr: the payment category, then the documents (for example `(CustomerInvoicePayment) FA2501-0005`; the label of the VAT, social contribution or salary, whose ref is only a number). Invoice payments had no category, and social contribution and expense report payments used a category Dolibarr could not translate.

### Upgrade
- After replacing the files of a previous version, disable then re-enable QontoSync in Home > Setup > Modules/Applications: it creates the field that stores the link of each bank account to Qonto. Then open the **Bank accounts** tab of the setup: the accounts are linked by IBAN on the first visit; check the links, as the reconciliation and bank statements pages only offer the linked accounts.

## [1.5]

### Security
- HMAC signature of the Qonto transaction identifiers and of the links to the supplier attachments, against IDOR.
- The API key and the sandbox token are no longer sent back to the browser: the setup fields stay empty (a placeholder shows that a value is stored) and an empty field keeps the stored value.
- Direct HTTP access to the AJAX controllers is blocked.
- Hardened download of the Qonto documents (bank statements, attachments): Dolibarr HTTP client, size limit and PDF check.
- The badge colors are validated as hexadecimal colors before being written in the page, against CSS injection.
- Concurrent requests can no longer create a duplicate payment or overwrite the bank link of an already reconciled line.
- The Qonto API key is no longer written in the Dolibarr log: the HTTP client of Dolibarr logged the request headers, which carry it.

### Added
- Qonto is now available as a platform (PDP) in the community module EInvoicing (version 1.4.0 or above). Reception only: the supplier e-invoices received on Qonto are synchronized from EInvoicing (sync button or scheduled job) and imported as supplier invoices (Factur-X PDF, CII or UBL XML). The Qonto credentials stay in the QontoSync setup: there is nothing to enter in the EInvoicing setup.
- Granular permissions: viewing, linking, unlinking and creating various payments in the reconciliation page, viewing and importing in the bank statements page. The menu entries are shown according to these permissions.
- Dolibarr 24 and 25 support.

### Changed
- Dolibarr 24 to 25 and PHP 8.2 or above are now required.
- Batch reconciliation sends its requests concurrently, which makes it faster.
- The reconciliation settings (payment modes, tolerance, statement format, badge colors) moved to their own setup page.
- The statement reference format is checked against the bank statement naming rule of Dolibarr (`BANK_STATEMENT_REGEX_RULE`), and unlinking a transaction respects it.
- A Qonto API error no longer blocks the following requests: only a missing organization slug or API key does.

### Fixed
- The matching of the supplier invoices ignores the formatting of the SIREN.
- An expense report is only marked as paid if its status allows it.
- Translations: the setup pages are fully translated in English, Spanish and German (several labels were shown as raw keys), the messages missing in Spanish and German are added, and the session, request and server errors of the AJAX calls are translated instead of a fixed French sentence. The keys of the setup pages moved to their own file, `qontoadmin.lang`.

### Upgrade
- The permissions have been redefined: after the update, grant them again to the users and groups in Users & Groups. Each QontoSync permission grants extended rights on the documents and bank entries it reads or pays, without checking the matching Dolibarr permissions: see the Permissions section of the README before granting them.
- If the Syslog module was enabled, the logs written by the previous versions (`dolibarr.log` and its rotations) can hold the Qonto API key in clear text. Delete or purge them, and generate a new API key in Qonto if the logs may have been read or sent to someone.
- After replacing the files of a previous version, disable then re-enable QontoSync in Home > Setup > Modules/Applications: Qonto only appears among the platforms of EInvoicing once the module is enabled again, which declares it to EInvoicing.

## [1.4]

### Added
- Various Payments creation: Integrated on-the-fly Various Payment (Opération Diverse) creation modal with direct attachment upload.

### Changed
- feat: add "all reconciled" message and hide table when all transactions are cleared.
- refactor: make reconciliation dialog width responsive to window size.

### Fixed
- fix: map Qonto 'cheque' operation type to the check payment mode (Ko-Greg).
- fix: truncate payment number to 50 characters (Ko-Greg).

## [1.3]

### Security
- Anti-IDOR hardening: Enforced strict bank account ownership check (`fk_account`) on bank lines in `QontoUpdater` to prevent unauthorized cross-account linking.
- Entity segregation: Added multi-entity permissions verification (`isAccountAllowed()`) across all AJAX endpoints, including the new Various Payment creation modal.
- Business integrity guards: Added automated backend checks preventing reconciliation of already paid documents (Customer/Supplier Invoices, VAT, Social Taxes, Salaries, and Expense Reports).
- Sanitization & XSS prevention: Enforced rigorous parameter cleaning and systematic escaping via `dol_escape_htmltag()` on dynamic attributes, tooltips, and customizable CSS properties.
- Session & CSRF resilience: Standardized JSON 401 error payloads (`SESSION_EXPIRED`) with shutdown interceptors and CSRF token validations on all AJAX actions.

### Added
- Various Payments creation: Integrated on-the-fly Various Payment (Opération Diverse) creation modal with accounting account selector (`FormAccounting`).
- Transaction unlinking: Added one-click action and confirmation modal to unlink previously reconciled Qonto transactions and Dolibarr bank entries.
- GUI configuration page (`admin/gui.php`): Added dedicated settings tab with customizable badge colors for light and dark themes (`QONTOSYNC_BADGE_COLOR`, `QONTOSYNC_BADGE_COLOR_DARK`).
- Batch matching anti-duplicate guard (`js/batch_matching.js`): Prevents selecting the same pending document across multiple transaction dropdowns simultaneously.
- Direct navigation: Added direct clickable links to Dolibarr bank transaction entries (`line.php`) on linked status badges.
- New drop down menu to access to the actions available on a Qonto transaction line.
- Button to create a new various payment from the reconciliation interface.
- Confirmation modal for new various payment creation.
- Option to delete the bank reconciliation with a single button.
- Confirmation modal for deletion of a bank reconciliation.
- Add configurable background color for the reference badge.

### Changed
- Architectural refactoring: Converted AJAX endpoints (`get_transactions.php`, `get_advanced.php`, `get_statements.php`, etc.) to structured JSON responses paired with dedicated client-side JavaScript renderers (`reconciliation.js`, `statements.js`).
- Modernized module checks: Replaced legacy `$conf->module->enabled` checks with the standard Dolibarr `isModEnabled()` helper across the entire codebase.
- Template reorganization: Consolidated all modal views and table templates into the root `/tpl` directory.
- Performance optimization: Implemented on-demand lazy loading for Dolibarr core accounting and payment classes.
- In multi-currency mode, the module no longer pushes the exchange rate variance entry to the general journal; the data is being prepared for transfer to the accounting module.

### Fixed
- Date handling on Various Payments: Fixed and aligned operation date (`datep`) and value date (`datev`) using Qonto's `emitted_at` and `settled_at` timestamps.
- Bank line unlinking NULL persistence: Used direct SQL updates to set `qonto_id = NULL` on bank extrafields, bypassing ORM empty string conversions that broke database UNIQUE constraints.
- Balance calculation precision: Updated monthly bank balance queries (`getMonthlyDolibarrBalances`) to use value dates (`datev`) and exact end-of-day timestamps (`23:59:59`).
- Supplier invoice matching: Fixed an issue where the supplier third-party name duplicated the last customer document data.
- Improved support for multi-currency allocations.
- Fixed ChangeLog location (filename missmatch with dolibarr).

## [1.2]

### Security
- Hardening (Anti-IDOR): Added strict Multi-Company / Entity verification on all documents fetched during reconciliation (Customer Invoices, Supplier Invoices, VAT, Social Taxes, Salaries, Expense Reports) to prevent cross-entity interactions.
- Log sanitization: Truncated raw Qonto API error responses in Dolibarr syslog to prevent potential sensitive data leaks.

### Fixed
- Browser compatibility: Fixed an AJAX serialization bug specific to Firefox preventing the validation of bank reconciliations from the dropdown lists.
- Subdirectory installations: Fixed a 404 error when opening the advanced matching modal on Dolibarr instances installed in a subfolder (forced absolute URL generation).
- Advanced matching: Fixed a bug preventing the reconciliation of negative amounts (credit notes, expenses, salaries, etc.) in the advanced modal.

## [1.1]

### Added
- Bank statements management and synchronization interface (`statements.php`).
- Automatic monthly comparison between Dolibarr and Qonto balances with delta highlighting.
- Automatic import of Qonto PDF bank statements directly into Dolibarr's EDM (GED).
- Multicurrency support for customer and supplier invoices reconciliation.
- Smart matching with Qonto transaction local amounts (`local_amount` and `local_currency`).
- Automatic handling of currency exchange rate differences (generation of dedicated loss/gain bookkeeping lines).
  (Note: The accounting entry for the exchange rate difference is not yet active)
- Live search bar in the advanced matching modal to quickly filter pending documents by reference or third-party name.

### Changed
- Navigation menu enriched and structured into a dedicated group ("Conciliation" and "Account Statements").
- Payment modes configuration now uses the native Dolibarr function (`select_types_paiements`) for better integration.
- Improved SQL hydration reliability in `qontoupdater.class.php`.

### Security
- Anti-IDOR protection (Multi-Company / Entity segregation): implemented `isAccountAllowed()` strictly on all requests (AJAX and modals) to prevent interacting with other entities' bank accounts.
- Sensitive credentials masking: "Qonto API Key" field changed to a password input (`type="password"`) in the setup page.
- Incompatible links locking: backend blocking to prevent linking multiple documents for operations requiring a strict 1-to-1 ratio (VAT, Social taxes, Salaries, Expense reports).
- XSS (Cross-Site Scripting) fixes: systematic data sanitization using native `dol_escape_htmltag()` in views and modals.
- Enhanced string sanitization for statement filename generation (`dol_sanitizeFileName()`).

## [1.0.0]
- Initial release.