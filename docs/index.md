# QontoSync documentation

[Français](fr/index.md)

QontoSync is a Dolibarr module for manual bank reconciliation between Qonto and Dolibarr. It reads your Qonto transactions in real time through the Qonto API, without storing banking data on third-party servers.

## Getting started

1. [Installation](installation.md): prerequisites, installation, upgrade, Qonto API credentials.
2. [Configuration](configuration.md): API connection, payment modes, statement reference format, display.
3. [Permissions](permissions.md): what each QontoSync permission allows. Read it before granting them.

## Using the module

- [Reconciliation](reconciliation.md): link Qonto transactions to Dolibarr bank entries, invoices, taxes, salaries and expense reports, or create various payments.
- [Bank statements](statements.md): compare the monthly balances of Dolibarr and Qonto, import the Qonto PDF statements.
- [Supplier e-invoices](einvoicing.md): receive the supplier e-invoices of Qonto through the EInvoicing module.
- [FAQ](faq.md): common questions and error messages.

## Contributing

- [Development environment](development.md): setup, code checks, test lab and fake Qonto API.
- [Changelog](../ChangeLog.md)
