# Installation

[Documentation](index.md) · [Français](fr/installation.md)

## Prerequisites

- Dolibarr 24 or 25, PHP 8.2 or above.
- The native Dolibarr module **Bank & Cash** (`modBanque`) must be enabled.

The following modules are optional. QontoSync checks whether they are enabled before offering their documents for reconciliation:

| Module | Used for |
|---|---|
| **Invoices** (`modFacture`) | Customer invoices |
| **Supplier Invoices** (`modFournisseur`) | Supplier invoices |
| **Taxes** (`modTax`) | VAT and social contributions |
| **Salaries** (`modSalaries`) | Salaries |
| **Expense Reports** (`modExpenseReport`) | Expense reports |
| **Multicurrency** | Foreign-currency invoices |
| **EInvoicing** community module, 1.4.0 or above | [Supplier e-invoices](einvoicing.md) received by Qonto. With an older version, Qonto is not offered as a provider. |

## Installing the module

1. Download the `module_qontosync-x.y.zip` archive of the latest release.
2. Either deploy it from the **Deploy/install external app/module** tab of **Home > Setup > Modules/Applications**, or unzip it into the `custom` directory of Dolibarr (you get `custom/qontosync/`).
3. Enable **QontoSync** in **Home > Setup > Modules/Applications**.
4. [Configure the module](configuration.md).
5. [Grant the permissions](permissions.md) to the people in charge of the bank reconciliation.

The module adds the **Bank > QontoSync** menu, with the **Reconciliation** and **Account statements** pages.

## Upgrading

To know whether a newer version is published, use the **Check for external modules updates** button of **Home > Setup > Modules/Applications**. Your Dolibarr server then reads the latest version number from GitHub. Dolibarr only reports the new version: download and install it yourself.

Replace the files of `custom/qontosync/` with those of the new version. You may then need to disable and re-enable QontoSync in **Home > Setup > Modules/Applications** for the changes of the new version to be taken into account. The settings are kept.

## Qonto API credentials

QontoSync connects to Qonto with the **login** (slug) and the **secret key** of your Qonto organization:

1. Log in to the [Qonto web app](https://app.qonto.com).
2. If you have several organizations, choose the one to connect.
3. Go to **Integrations and Partnerships > API key**. The login is displayed there; click **Generate** if you have no secret key yet.

The secret key gives read access to your bank data: keep it private. To try the module without touching your real accounts, sign up to the [Qonto Developer Portal](https://developers.qonto.com/) to get a sandbox organization, and use the [sandbox mode](configuration.md#api-connection).

Useful links:
- [Qonto Developer Portal](https://developers.qonto.com/): sandbox access.
- [Qonto API documentation](https://docs.qonto.com/): endpoints and sandbox details.
- Qonto Help Center: questions about the permissions of your business account.
