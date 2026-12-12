# Configuration

[Documentation](index.md) · [Français](fr/configuration.md)

Open the module setup from **Home > Setup > Modules/Applications**, with the setup icon of QontoSync. It has three tabs.

## API connection

First tab, **QontoSync setup**:

| Setting | Value |
|---|---|
| **Qonto Login (Slug)** | The login of your Qonto organization (see [Qonto API credentials](installation.md#qonto-api-credentials)). |
| **Qonto API Key (Secret Key)** | The secret key of the organization. It is stored encrypted by Dolibarr. |
| **Sandbox Mode** | Connects to the Qonto sandbox instead of your real accounts. |
| **Sandbox Token (Staging Token)** | Required in sandbox mode only, given by the Qonto Developer Portal. |

Click **Save**, then **Test**: the message "Successfully connected to Qonto API." confirms the credentials.

Qonto has no e-invoicing in its sandbox: with the sandbox mode enabled, no [supplier e-invoice](einvoicing.md) can be received.

## Linking a Dolibarr bank account to Qonto

Second tab, **Bank accounts**. It lists the bank accounts of the Qonto organization (Qonto accounts and external accounts connected to Qonto), and the Dolibarr bank account linked to each one. Only linked bank accounts are offered on the reconciliation and statements pages.

- The link is made by IBAN only: if a Dolibarr bank account is not linked, correct its IBAN (**Bank > the account > Edit**), then click **Synchronize with Qonto**. A Qonto account is linked only when exactly one unlinked Dolibarr bank account has its IBAN.
- On the first visit, while no bank account is linked yet, each Qonto account is linked automatically to the Dolibarr bank account that has the same IBAN (spaces and case ignored).
- **Synchronize with Qonto**: links again by IBAN the Qonto accounts not linked yet. If some Qonto accounts still have no Dolibarr bank account, a window lists them, with a reference (12 characters at most, unique) and a label (50 characters at most, unique) to check. None is checked by default: do not check an account that already exists in Dolibarr, correct its IBAN instead. The checked ones are created and linked: initial balance 0 on January 1st of the current year, currency, IBAN (unless masked during the verification of the organization), BIC and status of the Qonto account (a closed Qonto account gives a closed bank account), bank name Qonto (empty for an external account), bank address of Qonto (`Qonto SA, 6 impasse Bonne Nouvelle, 75010 Paris, France`), its state (Paris, 75, for a bank account in France) and its web site (`https://qonto.com/`), none of the three for an external account, country of the IBAN, and the organization as owner (its legal name, address and country). When the accounting code of bank accounts is required (`MAIN_BANK_ACCOUNTANCY_CODE_ALWAYS_REQUIRED`), the bank accounts cannot be created from here: create them from **Bank > New financial account**.
  The same window lists the values of the linked bank accounts that differ from Qonto: label, IBAN, BIC, currency, status (a bank account is closed or reopened to follow Qonto), bank address, state and web site, and name, address and country of the account owner. The checked ones take the value of Qonto. The Qonto API does not give the bank address, its state nor the web site: they are the ones of Qonto written in the module, the same as at creation, and they are never offered for an external account. The state is only offered for a bank account whose country is France. The owner is the organization: its legal name, its legal address and its legal country. Qonto gives the address as one text, so it goes to the address of the owner; the zip code and the town of the owner are left as they are. The label takes the name of the Qonto account, prefixed with `Qonto` (except for an external account or a name that already starts with Qonto) and cut to 50 characters, like the label proposed when a bank account is created; uncheck it to keep a label chosen in Dolibarr. A bank account is not updated when another bank account already has that label. An IBAN masked by Qonto or an empty BIC is never offered.
  At each synchronization, the Qonto IBAN certificate of each linked bank account is also stored, with no further action, as a PDF named `RIB-Qonto-<ref>.pdf` in the **Linked files** tab of the bank account (in the language of the organization), replacing the previous one. A bank account created from the window gets it too. Qonto delivers it only for an active Qonto account (not external) of an organization whose verification is complete: the other accounts are skipped.
- **Unlink**: a Dolibarr bank account linked to a Qonto account that the organization no longer returns is listed below the table; this button removes its link.

On the card of a linked bank account (**Bank > the account**), the row **QontoSync** shows a **Qonto account** badge, with the ID of the Qonto account as tooltip; the link is managed in the **Bank accounts** tab of the setup only. For the users allowed to set up bank accounts (Dolibarr permission **Setup financial accounts**), the **Update from Qonto** button of a linked bank account lists its values that differ from Qonto, as **Synchronize with Qonto** does, and replaces the checked ones. Like the synchronization, it first stores the Qonto IBAN certificate of the account in its linked files, replacing the previous one.

The transactions and statements are those of the linked Qonto account, whatever the IBAN of the Dolibarr bank account.

After an update of the module files, disable then enable QontoSync (**Home > Setup > Modules/Applications**): it creates the field that stores the link. The tab says so while the field is missing.

## Reconciliation settings

Third tab, **Reconciliation**.

### Payment types mapping

The Dolibarr payment mode given to the payments created from a Qonto transaction, according to its type:

- **Payment mode for Transfers (Incoming / Outgoing)**
- **Payment mode for Cards**
- **Payment mode for Direct Debits**
- **Payment mode for Checks**

### Bank statement format

**Custom formatting mask**: the statement reference written on the reconciled bank entries, and used as the name of the imported Qonto PDF statements. Everything inside `{}` is a PHP [`date()`](https://www.php.net/manual/en/datetime.format.php) format applied to the date of the transaction (or to the month of the statement):

| Mask | Reference for March 2026 |
|---|---|
| `{Y}-{m}` (default) | `2026-03` |
| `QONTO-{Y}-{m}` | `QONTO-2026-03` |
| `{Ym}` | `202603` |
| `STATEMENT-{Y}` | `STATEMENT-2026` |

When the mask gives the same reference to several months (no month or no year in it), their PDF statements are stored in the same bank account statement, and the missing month or year is added to their file name, e.g. `STATEMENT-2026/STATEMENT-2026-03.pdf`.

If a statement name rule is set in Dolibarr (`BANK_STATEMENT_REGEX_RULE`), a warning is displayed when the mask does not follow it.

Changing the mask does not rename the references already written, nor the statements already imported. Choose it before you start.

### Document matching

- **Date tolerance for matching** (default 7): number of days before and after the Qonto transaction in which an existing Dolibarr bank entry of the same amount is suggested.
- **Maximum invoice history (in months)** (default 24): how far back unpaid documents are searched. A high number can slow down the reconciliation page.

### Display settings

**Reference badge color**, for the light and dark themes: the color of the badge showing the Qonto reference of a transaction on the reconciliation page.
