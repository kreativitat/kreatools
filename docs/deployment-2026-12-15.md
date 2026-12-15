# Cost ownership guard deployment — 2026-12-15

KreaTools **1.10.2**, pinned to
[`dd8c94b`](https://github.com/kreativitat/kreatools/commit/dd8c94b5c2895342cf17b377eacc73e79aa9b37a),
is installed on `erp.example.com` alongside KreaProducts 4.24.15.

The legacy `updateProductPrices()` cron directly replaced product costs with
raw supplier-invoice unit prices, bypassing disassembly allocation and automatic
settings. Its recorded run time matched the observed cost overwrite. It now
returns native success without database access whenever KreaProducts is enabled.
Installations without KreaProducts retain the legacy path with checked
transactions, configured table prefixes and the native cron return contract.

Only `class/kreatools.class.php` and `core/modules/modKreaTools.class.php` were
overlaid. Original hashes were checked, PHP lint passed, and both installed
hashes match the pinned commit. Production's older changelog and unrelated
checkout edits were preserved; GitHub contains the current source changelog.
No schema, permissions, module reactivation or cron configuration changed.

All five isolated `test/*_test.php` scripts passed. A production invocation
inside a read-only transaction returned success and the explicit message that
KreaProducts owns automatic cost synchronization. The scheduled job remains
registered and enabled. KreaProducts' native automatic supplier-price path was
verified separately through the normal form and readback.

Recovery source is retained outside the webroot at
`/path/to/backups/kreatools-1.10.2-20261215T142445Z`, with original files,
staged files, a hash manifest, archive, receipt and guarded `rollback.py`.
Source rollback must preserve subsequent business activity. Restoring the old
bulk updater while KreaProducts owns automatic costs would reintroduce the
overwrite; review both modules together before rollback.
