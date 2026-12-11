# Reconciliation

[Documentation](index.md) · [Français](fr/reconciliation.md)

Menu **Bank > QontoSync > Reconciliation**. Requires the permission *Bank reconciliation: view*; the actions require the other *Bank reconciliation* permissions (see [Permissions](permissions.md)).

## Loading the transactions

1. Choose the **Month / Year** and the **Bank account**. Only the open Dolibarr bank accounts linked to a Qonto account are listed (see [Configuration](configuration.md#linking-a-dolibarr-bank-account-to-qonto)); when none is linked, a message asks to link them in the setup.
2. Click **Search**.

The Qonto transactions settled during the month are read live from Qonto and listed with their date, label, Qonto reference and amount. Nothing is copied from Qonto until you link a transaction.

After an action (linking, unlinking, creating a various payment or an internal transfer), the list is updated with the transactions already loaded, without reading Qonto again. Click **Search** to see the latest Qonto transactions. Two hours after the last reading, the next action reads Qonto again. If this update fails, the list stays displayed but cannot be used until you click **Search** again.

The eye switch next to the search button hides the transactions that are already linked. It is remembered for each user.

## Reading the list

The **Correspondence** column shows the state of each transaction:

- **Linked (# id)**: the transaction is already linked to a Dolibarr bank entry. The badge opens the bank entry.
- **A drop-down list**: the transaction is not linked, and QontoSync found Dolibarr items with the same amount. They are grouped by type:
  - **Bank Transactions**: Dolibarr bank entries not yet linked to Qonto, dated within the [date tolerance](configuration.md#document-matching) of the transaction;
  - unpaid **customer invoices** and **supplier invoices**, **VAT**, **social contributions**, **salaries** and **expense reports**, within the [maximum history](configuration.md#document-matching). For a foreign-currency invoice, the amount in the invoice currency is also compared with the amount of the transaction in that currency.
- **No correspondence found**: nothing has exactly the same amount. Use the [advanced search](#advanced-search) or [create a various payment](#creating-a-various-payment).
- **Error: Too many matching transactions found in database**: several Dolibarr bank entries are linked to this transaction. Fix the links before continuing (see [FAQ](faq.md#a-transaction-is-linked-to-several-bank-entries)).

## Linking transactions

1. In the **Correspondence** column, select the matching item of each transaction you want to link. An item already selected for one transaction is disabled in the other lists.
2. Click **Validate** (top right) to link all the selected transactions at once.

According to the selected item:

- **Existing bank entry**: the entry is linked to the Qonto transaction, its dates are updated with the Qonto dates, and it is reconciled with the [statement reference](configuration.md#bank-statement-format).
- **Document** (invoice, VAT, social contribution, salary, expense report): the payment of the document is created with its bank entry, using the [payment mode](configuration.md#payment-types-mapping) of the transaction type. The bank entry is labelled like a payment made from Dolibarr, with the payment category alone (for example `(CustomerInvoicePayment)`, shown as *Customer invoice payment*), and its links lead to the payment and the third party; it is linked and reconciled, and the document is marked as paid when nothing is left to pay.

A message gives the number of transactions linked and of failures. An element that no longer matches its transaction, because it was paid or its amount changed in Dolibarr since the page was displayed, is not linked and counts as a failure: the page is refreshed with the matches found now.

## Advanced search

For partial payments, a payment covering several invoices, or a document whose amount does not match, open the action menu (☰) of the transaction, then **Advanced Search**. The window shows:

- the **details of the Qonto transaction**: label, date, amount, type and reference;
- if the transaction is already linked, the documents paid by its bank entry;
- otherwise, the **pending documents**, with a search field (reference, third party...).

Click the reference of a document to open its Dolibarr card in a new tab.

Tick the documents to pay. The **Amount to impute** of each ticked document is filled in automatically with the remaining amount of the document (negative for a credit note), and emptied when you untick it. Typing an amount in the field of a document ticks it, emptying the field unticks it. You can change the amounts, then click **Validate**. Type them with a comma or a dot for the cents, with or without a thousands separator: `1234,56`, `1 234,56`, `1.234,56` and `1,234.56` are all read as 1,234.56. A single separator followed by three digits separates thousands: `1.234` is 1,234.

The bottom of the window stays visible while scrolling: it shows live the **transaction amount**, the **total imputed** on the ticked documents and the **remaining to impute**, next to the **Validate** button. These three amounts have the sign of the transaction, as at the top of the window: for a debit of 100, a supplier invoice of 100.00 counts -100.00 in the total imputed. The remaining amount is orange while some is left to spread, green at 0.00, and turns into a red **excess** when the total imputed is above the transaction. **Validate** stays greyed out until the remaining amount is 0.00. For a **refund** (customer credit notes refunded by a debit, supplier credit notes or a VAT credit refunded by a credit), the amounts to impute typed on the credit notes are negative: a debit of 100 is spread as -100.00 over the customer credit notes. The sign of each amount is free, as on invoices: a positive amount on a credit note settles an over-refund (a supplier refunded too much, and you send back the difference), as a negative amount on an invoice corrects an overpayment.

Rules:

- Several **invoices** can be paid by one transaction only if they are of the same type and for the **same third party**. Credit notes of that third party can be included.
- **VAT, social contributions, salaries and expense reports** are paid one at a time.
- The total imputed must equal the amount of the transaction (remaining to impute at 0.00). A document, however, can be paid only in part: it stays unpaid for the rest of its amount.

**Foreign-currency invoices** (Multicurrency module): when the Qonto transaction was made in the currency of the invoices, the payment is still recorded in euros, the amount of the bank line, and each invoice gets its share of the amount in that currency: its amount imputed in euros / the amount of the transaction in euros × the amount of the transaction in that currency. An invoice paid in full in its currency is closed automatically: marked as paid when nothing is left in euros either, otherwise closed with an exchange rate difference (close code `ExchangeRate`, shown as "Paid (partially)"). An invoice not paid in full in its currency stays unpaid. Invoices in the currency of the transaction and invoices in another currency cannot be paid by the same transaction.

## Creating a various payment

For a transaction with no document in Dolibarr (bank fees, a refund...), open the action menu (☰) of the transaction, then **Miscellaneous payment**. Check the date, label and amount, choose the **Accounting account**, and attach a file if needed (the receipt, for example). On confirmation, the various payment is created with its bank entry, linked to the transaction and reconciled. The file is stored in the documents of the various payment. If the file can no longer be read when you confirm (moved, deleted, or on a drive that is no longer connected), a message says so and the window stays open: choose the file again.

This action requires the permission *Bank reconciliation: create various payments*.

## Creating an internal transfer

For a transaction that moves money between two of your bank accounts (to a savings account, to the cash box, from another bank...), open the action menu (☰) of the transaction, then **Internal transfer**. Check the date, label and amount, then choose:

- the other bank account: **To** for a debit (the money leaves the account of the transaction), **From** for a credit (the money arrives on it). Closed accounts are not listed;
- the **Type** of payment (credit transfer by default; a transfer with a cash account is always recorded as cash, like in Dolibarr);
- the **Label** of the two bank entries, prefilled with the label of the transaction;
- the **Amount on the other account**, asked only when the other account has another currency.

On confirmation, the transfer is created like Dolibarr's own internal transfer (**Bank > Internal transfer**): one bank entry in each account, linked to each other. The entry of the account of the transaction is linked to the transaction and reconciled. **The entry of the other account is not reconciled**: reconcile it from its own account (from the reconciliation page if it is a Qonto account).

This action requires the permission *Bank reconciliation: create internal transfers*.

## Unlinking a transaction

Open the action menu (☰) of a linked transaction, then **Unlink transaction**. The Qonto link and the reconciliation (statement reference) of the bank entry are removed. **The payment and the bank entry are kept**: delete them in Dolibarr if they were wrong.
