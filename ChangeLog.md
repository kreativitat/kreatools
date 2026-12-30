# CHANGELOG KREATOOLS FOR [DOLIBARR ERP CRM](https://www.dolibarr.org)

## [1.11.0] - 2026-12-30

### Added
- Apply an additional global percentage to editable customer orders, standard customer invoices, proposals and supplier orders on Dolibarr 24 with PHP 8.1+. Two successive 10% discounts give 19% off the original price. The action affects current positive product and service lines only. It skips special lines, credits and already free items.
- Require confirmation and check company, rights, minimum selling prices and draft revisions. Recalculate native line totals in one transaction. No discount field or new table is required.
- Existing installations should register `ordercard`, `invoicecard`, `propalcard` and `ordersuppliercard` alongside existing KreaTools hooks only where the module is active. Restore the previous hooks before rolling back the files. Previously applied native line discounts remain on the documents.

## [1.10.2] - 2026-12-15

### Fixed
- Leave automatic product cost ownership to KreaProducts when that module is enabled. The legacy scheduled bulk updater returns native cron success without overwriting allocated disassembly costs or bypassing the automatic-cost setting.
- Preserve the native cron success/failure contract and configured database prefix for installations without KreaProducts.

## [1.10.1] - 2026-11-12

### Added
- Add a company-owned supplier catalog product-link correction using the native selective update and trigger, preserving price-row identity, prices and history.
- Permit an empty stored supplier reference only with explicit `confirm_unreferenced=true`, an existing target supplier-price mapping and the same administrator, raw-row hash and transaction protections. Preserve the empty reference and all other fields.

## [1.10.0] - 2026-11-12

### Added
- Administrator-only, preview-first purchase product-link correction API for exact supplier references, with entity/permission checks, full-row concurrency hashes, atomic rollback and idempotent readback.
- Correct only product identities on supplier invoice/order lines; preserve historical amounts, quantities, units, document status, payments, accounting and stock.

## [1.9.0] - 2026-10-28

### Added
- Preview-first, bounded product accounting API with native accounting permissions, active-chart validation, entity isolation, optimistic concurrency checks and transactional readback.

### Fixed
- Accounting-only changes avoid generic product PUT's multi-price processing and product/price synchronization side effects.

## [1.5.2] - 2026-08-17

### Fixed
- Return native cron success, preserve the configured database prefix, and validate transaction start and commit for scheduled product cost updates.

## [1.5.1] - 2026-07-03

### Fixed
- Fixed the Excel export click path so prepared list tables are passed to the exporter as DOM table elements instead of jQuery wrappers.
- Added a defensive compatibility unwrap in the Excel export engine for callers that still pass jQuery table objects.
- Explicitly loaded Dolibarr's Form class before rendering the top-right export button.

## [1.5.0] - 2026-07-03

### Changed
- Replaced the old data-URI table export helper with a KreaTools-owned Blob-based Excel HTML workbook exporter.
- Updated the About page copy to describe the current active module capabilities: Excel list export, full-list export contract, punch-clock full export integration, setup switch and product-card extrafield separator.

## [1.4.0] - 2026-07-03

### Added
- Added a setup switch to enable or disable the generic top-right Excel export tool per entity.
- Added full-list export support for compatible Dolibarr list pages that provide a `data-kreatools-export-url` attribute.
- Rebuilt the About page using the KreaTax-style module profile layout with logo, capabilities, configuration, permissions, license, support and disclaimer sections.

### Changed
- Updated the Excel export tooltip to explain full-list support with a current-page fallback.
- Completed the Portugal Portuguese translation file for KreaTools user-facing labels.

## [1.3.2] - 2026-07-03

### Changed
- Clarified the Excel export tooltip to state that the generic client-side export includes only visible list rows from the current paginated page.
- Added the missing no-list export alert translation for the generic Excel export tool.

## [1.3.1] - 2026-03-16

### Changed
- Added native product-card module separator injection (`KreaTools`) before `kreatools_*` fields, using transparent background (no gray fill).
- Enabled `productcard` hook context for KreaTools.

## 1.0

Initial version
