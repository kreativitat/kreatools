# Product accounting API

`POST /kreatoolsapi/productaccounting` requires an authenticated internal user with product read/write and `accounting.bind.write`. Entity routing comes from Dolibarr authentication; payloads cannot select an entity.

Send `updates` containing 1–100 unique integer `product_id` values. Each entry contains `accounts` with one or more of the six native `accountancy_code_sell`, `accountancy_code_buy`, `_intra` and `_export` fields, plus `expected` with all six current values (strings or null). Assignments are account-number strings; `""` explicitly clears an assignment. `preview` defaults to true and must be a boolean.

Nonempty accounts must exist and be active in the selected entity's current chart, verified with native `AccountingAccount::fetch`. The API locks products in ID order and verifies the full expected accounting state. All changes in one request commit together or roll back. Identical replays already at their desired state perform no update. Conflicting concurrent changes return 409. After an ambiguous transport result, read the state before retrying.

Without `MAIN_PRODUCT_PERENTITY_SHARED`, global product accounting can be edited only from its owning entity, because assignments affect all companies sharing that product. With that setting, visible products follow `getEntity('product')` and assignments target only the authenticated entity's `product_perentity` row. A product-parent lock serializes creation of missing per-entity rows.

The storage lifecycle matches Dolibarr 24's native `accountancy/admin/productaccount.php`: selective accounting-column updates, with no product or price triggers. Generic product PUT is deliberately avoided: it normalizes unrelated metadata and its HT multi-price minimum comparison can invoke `updatePrice` even when prices were not requested. That path may invoke external synchronization. No schema, price, stock, invoice or bookkeeping change is part of this API.

The service checks accounting readback and unchanged non-accounting row values before commit. Database-managed `tms` may advance. No scheduler, background worker, external call or runtime setting is installed.

Run each `test/*_test.php` separately using a supported PHP runtime. Product-accounting tests use isolated fixtures to exercise permission denial, active-chart lookup, owner/shared scope, duplicate retries, concurrent conflicts, batch failure and rollback. Deployment requires a scoped file backup and checksum verification; no database migration is required. Rollback restores the prior API class and descriptor and removes the new service only when no pending caller depends on it. Business assignments require their own captured before-state for reversal.

The optional native database check runs only in a selected non-production container:

```sh
KREATOOLS_RUN_TEMPORARY_TESTS=1 php test/product_accounting_integration.php /var/www/html
```

It creates connection-local InnoDB temporary tables that shadow the product/account tables, uses native `AccountingAccount`, and drops only those temporary tables. It checks real SQL rollback, unchanged price/stock/duration values, active-chart and account-entity rejection, and per-entity isolation. Do not run it against production. No permanent fixture or schema object is created.
