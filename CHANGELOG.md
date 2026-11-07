# Changelog

## Unreleased

- Reject malformed request identifiers, manual barcodes, bearer tokens and overflowing numeric IDs before use.
- Reject invalid settings-version and courier-loader field types without PHP warnings.
- Raise the minimum supported WordPress version to 6.2; retain PHP 7.4+ and WooCommerce 7.3.0+.
- Bind SQL table identifiers with WordPress 6.2 `%i` placeholders while retaining strict identifier validation.

## 1.0.0 — 2026-09-23

- Document delivery options, shipment management, warehouses, courier pickups and initial setup.
- Rename the Russian pickup-point type label from «Терминал» to «Постамат».

## 0.1.0 — 2026-08-11

- Add Yandex Delivery courier and pickup-point shipping to Classic and Blocks checkout.
- Add merchant shipment creation, confirmation, status, cancellation and document actions.
- Add administrator connection, warehouse, catalog and shipping-method setup flows.
- Add HPOS-compatible shipment persistence, recovery, diagnostics and safe uninstall policy.
- Add complete ru_RU localization with en_US fallback, native responsive WordPress/WooCommerce UI polish, and verified locale/visual evidence.
- Support PHP 7.4+, WordPress 6.1.1+ and WooCommerce 7.3.0+ on the fixed Classic/Blocks and HPOS off/on matrix.
