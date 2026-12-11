# Bank statements

[Documentation](index.md) · [Français](fr/statements.md)

Menu **Bank > QontoSync > Account statements**. Requires the permission *Bank statements: view*; importing requires *Bank statements: import* (see [Permissions](permissions.md)).

## Comparing the balances

Choose the **Year** and the **Bank account**, then click **Search**. Only the open Dolibarr bank accounts linked to a Qonto account are listed (see [Configuration](configuration.md#linking-a-dolibarr-bank-account-to-qonto)); when none is linked, a message asks to link them in the setup. For each month, the table shows:

| Column | Content |
|---|---|
| **Month** | |
| **Dolibarr / Qonto – Initial balance** | The balance at the start of the month in Dolibarr and on Qonto, and the **Delta** between them |
| **Dolibarr / Qonto – End balance** | The balance at the end of the month, and the **Delta** |
| **Account statements** | Whether the Qonto PDF statement of the month exists, and whether it is already in Dolibarr |

A delta other than zero means that Dolibarr and Qonto disagree for that month: a transaction is missing, duplicated or has a wrong amount in Dolibarr. Open the month on the [reconciliation page](reconciliation.md) to find it.

## Importing the Qonto statements

Click **Import** to download the Qonto PDF statements of the selected year into Dolibarr. Each statement is stored in the documents of the bank account statement whose reference follows the [statement format](configuration.md#bank-statement-format), e.g. `2026-03/2026-03.pdf`: it is the statement of the bank entries reconciled by QontoSync for that month, and you find it from **Bank > the account > Statements**.

The statements already in Dolibarr are skipped, so the import can be run again at any time, for example each month once Qonto has issued the new statement. A message gives the number of statements downloaded and of failures.
