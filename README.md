# QontoSync for Dolibarr

[Français](LISEZMOI.md)

Manual bank reconciliation module between Qonto and Dolibarr, operating in real time without storing banking data on third-party servers.

## Features

- **Real-time transactions**: Qonto transactions of a month are read live through the Qonto API, with a sandbox mode to try it safely.
- **Reconciliation**: suggestions of matching bank entries, customer/supplier invoices, VAT, social contributions, salaries and expense reports; partial and multiple-invoice payments; batch validation; various payments; unlinking in one click.
- **Bank statements**: monthly balances compared between Dolibarr and Qonto, Qonto PDF statements imported into Dolibarr.
- **Multicurrency**: foreign-currency invoices, with the exchange rate difference closed automatically.
- **Supplier e-invoices**: Qonto as an access point (PDP) of the [EInvoicing](https://github.com/Dolibarr/einvoicing) module.

## Quick start

Requires Dolibarr 24–25, PHP 8.2+ and the **Bank & Cash** module.

1. Copy the `qontosync` folder into your Dolibarr `custom` directory.
2. Enable the module in **Home > Setup > Modules/Applications**.
3. Enter your Qonto login and API key in the module setup.
4. Go to **Bank > QontoSync** to start reconciling your transactions.

> **Before granting the QontoSync permissions**, read [Permissions](docs/permissions.md): they grant extended rights on invoices, taxes, salaries and expense reports.

## Documentation

The full documentation is in [`docs/`](docs/index.md):

- [Installation](docs/installation.md) · [Configuration](docs/configuration.md) · [Permissions](docs/permissions.md)
- [Reconciliation](docs/reconciliation.md) · [Bank statements](docs/statements.md) · [Supplier e-invoices](docs/einvoicing.md) · [FAQ](docs/faq.md)
- [Development environment](docs/development.md) · [Changelog](ChangeLog.md)

---
Developed for Dolibarr.
