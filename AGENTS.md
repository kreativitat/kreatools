# KreaTools maintainer instructions

**GitHub privacy** — Never publish private or sensitive information in public GitHub repositories, issues, pull requests or releases. Verify the destination and visibility. Review every outgoing commit, including metadata and files deleted later, plus logs, screenshots and artifacts. Keep secrets out of Git. Use synthetic or sanitized examples. If in doubt, stop publication and report privately without quoting the data. Privacy takes priority over synchronization.

- Target the installed Dolibarr/PHP contract; current transactional APIs are validated on Dolibarr 24 and PHP 8.1. Preserve the descriptor's broader compatibility declarations unless separately reviewed.
- Use English, existing GPL-3.0-or-later headers, and Kreativität Works <mail@kreativitat.com> for new owned code.
- Keep credentials, production configuration, database snapshots and business records out of this repository. Sanitized instructions and changelog belong in Git.
- Run the PHP tests in `test/` separately. They cover transaction rollback, permissions, entity isolation and retry contracts without production business writes.
- Deployments are explicit, backed up overlays. Preserve pre-existing module features and verify deployed checksums. No schema migration is required for the accounting API.
- 2026-10-28: Product accounting changes must follow the narrow update behavior of native `accountancy/admin/productaccount.php`. Generic product PUT also processes multi-prices and can dispatch price synchronization. Do not use it for accounting-only repairs.
- Global product accounting may be changed only from the product's owning entity. When `MAIN_PRODUCT_PERENTITY_SHARED` is enabled, product visibility follows native sharing and accounting is stored in the selected entity's `product_perentity` row. Accounts must be active in that entity's current chart.

See `docs/product-accounting.md` for the API, concurrency and native trigger behavior.

- KreaTools 1.10.1 purchase product-link corrections are explicit administrative metadata repairs: only line `fk_product` changes. Do not use draft/revalidate or generic invoice PUT for historical corrections. Preserve stock and financial history; see `docs/purchase-product-links.md`.

- Product cost ownership: when KreaProducts is enabled, the legacy
  `Kreatools::updateProductPrices()` job must return native success without
  executing the raw invoice-price bulk update. KreaProducts owns automatic
  cost, disassembly allocation and recipe propagation, including when its global
  automatic setting is disabled. Run `php test/product_cost_owner_test.php`.
