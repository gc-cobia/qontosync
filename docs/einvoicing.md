# Supplier e-invoices (EInvoicing provider)

[Documentation](index.md) · [Français](fr/einvoicing.md)

QontoSync registers **Qonto** as an access point (PDP) of the community module [EInvoicing](https://github.com/Dolibarr/einvoicing), version 1.4.0 or above.

## What it does

- **Reception only**: the supplier e-invoices received by the Qonto accredited platform are imported as Dolibarr supplier invoices (Factur-X PDF, CII or UBL XML). Sending customer invoices through Qonto is not supported by this provider.
- **Statuses sent back to Qonto**: a refusal (with an AFNOR reason code) rejects the invoice on Qonto, and "payment sent" / "paid" mark it as paid. "Approved" has no equivalent in the Qonto API: it is only recorded in Dolibarr (with a note), so approving or validating a received invoice works as usual. The other lifecycle statuses are not supported.
- **Invoices refused on Qonto**: an invoice already refused in the Qonto app when it is imported is recorded as refused and abandoned in Dolibarr (as when it is refused from Dolibarr), so it never reaches the accounting. The note of the refusal is kept; Qonto gives no AFNOR reason code.

## Setup

1. Enter the Qonto credentials in the [QontoSync setup](configuration.md#api-connection), with the **sandbox mode disabled**.
2. Enable the reception of e-invoices on your Qonto organization, in the Qonto app.
3. Enable EInvoicing, go to its setup page (**Setup > Modules > E-invoicing**) and select **Qonto** as the platform partner.

There is no credential to enter in EInvoicing: the Qonto slug, API key and sandbox mode stay in the QontoSync setup. The import options (automatic creation of suppliers and products, free lines, catch-all product...) are the `EINVOICING_*` settings of EInvoicing.

## Synchronization

Use the synchronize button of the EInvoicing document list, or its scheduled job (cron). An invoice whose document cannot be read or downloaded is not imported, and the synchronization stops on it: the report names the invoice and the action to do, and the invoices that follow it are not imported. Each synchronization stops on it again for as long as its document cannot be read. The other platform partners of EInvoicing behave the same way.

EInvoicing has a hidden option, `EINVOICING_ENABLE_POSTPONE_FLOWS`, that skips such an invoice and imports the following ones. It is off by default because the skipped invoice can be lost: once an invoice updated more than `EINVOICING_SYNC_MARGIN_TIME_HOURS` (12 hours by default) after it has been imported, it is no longer tried again, unless you run a synchronization by hand from an earlier date.

## Sandbox

Qonto has no e-invoicing in its sandbox. With the sandbox mode enabled, nothing can be received. Qonto has a single environment (chosen by the QontoSync sandbox mode): the "real mode" switch of EInvoicing has no effect on this provider.
