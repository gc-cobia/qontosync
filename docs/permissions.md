# Permissions

[Documentation](index.md) · [Français](fr/permissions.md)

QontoSync is an accounting tool: its permissions are meant for the people in charge of the bank reconciliation. **They do not check the Dolibarr permissions of the documents they read or pay**: a QontoSync permission grants by itself the extended rights below, whatever the user's other permissions. Grant them only to users who should hold these extended rights.

| QontoSync permission | What it allows | Extended rights granted (Dolibarr equivalent) |
|---|---|---|
| Bank reconciliation: view | [Reconciliation page](reconciliation.md): Qonto transactions of the account, Dolibarr bank entries, and the unpaid documents of every type with their third party and remaining amount: customer and supplier invoices, VAT, social contributions, **salaries (with the employee's name and period)**, expense reports | Bank: read · Customer invoices: read · Supplier invoices: read · Taxes: read · Salaries: read all · Expense reports: read all |
| Bank reconciliation: link | Creates the payments of the documents above and their bank entries, marks the documents as paid (including the closing of an exchange rate difference), links an existing bank entry (its dates are updated) and reconciles the entries with the statement reference | Customer invoices: issue payments · Supplier invoices: create · Taxes: create · Salaries: create/modify · Expense reports: pay · Bank: modify and reconcile |
| Bank reconciliation: unlink | Removes the Qonto link and the reconciliation (statement reference) of a bank entry of the account. The payment is kept | Bank: reconcile |
| Bank reconciliation: create various payments | Creates a various payment with its bank entry and accounting code, reconciles it and stores the attached file in its documents | Bank: modify |
| Bank reconciliation: create internal transfers | Creates an internal transfer between the account of the transaction and another bank account (one bank entry in each account), reconciles the entry of the account of the transaction | Bank: transfers between accounts · Bank: reconcile |
| Bank statements: view | [Statements page](statements.md): monthly balances of Dolibarr and Qonto, list of the Qonto statements | Bank: read |
| Bank statements: import | Downloads the Qonto PDF statements into the documents of the bank account statements | Bank: modify (statement documents) |

The actions are run from the pages, so in practice the view permission of a page is needed to use its actions.

The [supplier e-invoices](einvoicing.md) are imported by the EInvoicing module: its own permissions apply, not those of QontoSync.
