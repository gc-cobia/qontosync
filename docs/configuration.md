# Configuration

[Documentation](index.md) · [Français](fr/configuration.md)

Open the module setup from **Home > Setup > Modules/Applications**, with the setup icon of QontoSync. It has two tabs.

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

There is no account mapping to set up: QontoSync finds the Qonto account of a Dolibarr bank account **by its IBAN**. Check that the IBAN of each Dolibarr bank account used with QontoSync (**Bank > the account > Edit**) is exactly the IBAN of the Qonto account. Spaces are ignored.

## Reconciliation settings

Second tab, **Reconciliation**.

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
