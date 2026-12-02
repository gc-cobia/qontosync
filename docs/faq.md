# FAQ

[Documentation](index.md) · [Français](fr/faq.md)

## Setup

### The connection test fails

"Failed to connect to Qonto API" means Qonto refused the credentials or could not be reached. Check that:

- the **login** (slug) and the **secret key** come from the same Qonto organization (see [Qonto API credentials](installation.md#qonto-api-credentials));
- the **sandbox mode** matches the credentials: a sandbox organization needs the sandbox mode and its sandbox token, real credentials need the sandbox mode disabled;
- the Dolibarr server can reach the Internet (proxy settings of Dolibarr, firewall).

The details of the error are in the Dolibarr log (module **Debug Logs**).

### A new version does not seem to be taken into account

After replacing the files, disable then re-enable QontoSync in **Home > Setup > Modules/Applications**. The settings are kept.

## Reconciliation

### No transaction is found for a period

- Check that the IBAN of the Dolibarr bank account is exactly that of the Qonto account (see [Configuration](configuration.md#linking-a-dolibarr-bank-account-to-qonto)).
- Only the transactions **settled** during the month are listed: a pending card payment appears once Qonto settles it.
- Check that the sandbox mode is what you expect: in sandbox, the transactions are those of the sandbox organization.

### An invoice I expect is not suggested

The drop-down list only suggests items with **exactly** the same amount. The invoice is not suggested if:

- it is partially paid, or paid with other invoices in one transfer: use the [advanced search](reconciliation.md#advanced-search);
- it is older than the [maximum history](configuration.md#document-matching) (24 months by default);
- it is not validated, or already marked as paid;
- the module of its document type is disabled (see [Installation](installation.md#prerequisites)).

### An existing bank entry is not suggested

Bank entries are suggested only if they have the same amount, are not yet linked to a Qonto transaction, and are dated within the [date tolerance](configuration.md#document-matching) (7 days by default) of the transaction.

### A transaction is linked to several bank entries

The error "This Qonto transaction is linked to several bank entries" means that the Qonto link of the transaction was set on more than one Dolibarr bank entry. The **Qonto Transaction ID** field of the bank entries shows the transaction they are linked to. Find the bank entries with this ID (the advanced search of the transaction shows the error), and delete the duplicate one in Dolibarr, with its payment, so that only one is left. The field cannot be edited from the Dolibarr screens: if no entry should be deleted, ask your administrator to clear it in the database.

### I linked a transaction by mistake

[Unlink it](reconciliation.md#unlinking-a-transaction). The payment and the bank entry are kept: delete them in Dolibarr if they were wrong, then link the transaction again.

### "Your session has expired"

Your Dolibarr session ended while the page was open. Reload the page and log in again.

## Statements

### The balances differ between Dolibarr and Qonto

Open the first month with a delta on the [reconciliation page](reconciliation.md): a transaction is not entered in Dolibarr, entered twice, or entered with a different amount. Also check the initial balance of the bank account in Dolibarr, which shifts every month if it is wrong.

### A statement is not imported

Qonto issues the statement of a month after the month ends. Statements already in Dolibarr are skipped, so run the import again later.

## Supplier e-invoices

### Qonto is not offered as a platform in EInvoicing

EInvoicing 1.4.0 or above is required, and QontoSync must be enabled.

### No e-invoice is received

- The sandbox mode of QontoSync must be disabled: Qonto has no e-invoicing in its sandbox.
- The reception of e-invoices must be enabled on your Qonto organization.
- The reception of purchase e-invoices must be enabled in EInvoicing.

See [Supplier e-invoices](einvoicing.md).
