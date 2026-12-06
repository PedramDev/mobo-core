# Mobo Core 10.34.93

The owner asked to clean this up now. There is no schema change, and stock is
not touched.

## Why

- After 10.34.92 on griffin, 1205 variable parents still carry the stock
  source tag `api-stock` (`_mobo_stock_update_source`).
- A variable parent has no stock of its own. Since 10.34.91,
  `apply_api_stock()` makes it unmanaged and removes the tag, and since
  10.34.92 the product no-op path does too. But deltas usually reach only the
  variations, so parents tagged by older builds kept the tag.
- Nothing reads the tag on a variable parent, so it was wrong diagnostics
  only. It affected neither the storefront nor the stock repair report.

## Changes

- New `Mobo_Core_Parent_Stock_Tag_Cleanup`, one time per site:
  - It is armed on upgrade from a version below 10.34.93; a fresh install and
    a finished pass are never armed.
  - It runs from the real cron runner after the version stamp and the release
    repairs: 200 products per tick, at most one tick a minute, with a durable
    cursor.
  - It finds products that carry the tag and own variations, in
    `wp_mobo_entity_meta` and in legacy postmeta. It deletes the tag through
    `delete_post_meta()`, so the storage layer clears both places.
  - A product WooCommerce does not load as variable is left alone and counted
    as skipped.
  - It deletes only this one key, never stock, status or other meta.
  - Result: option `mobo_core_103493_parent_stock_tag_cleanup_result`
    (`removed`, `skipped`, `completedAt`), also shown in the diagnostics as
    `parentStockTags`.

## Tests

- New `parent-stock-tag-cleanup-test.php` (26 checks): scheduling, gates,
  an end-to-end run over 450 parents in both storage places, simple products
  and variations untouched, the read-error path, postmeta only when the new
  schema is not ready, wiring, and a check that no stock or other meta is
  written.

## Not verified

- Not run in a real WordPress or MySQL yet.
- To check on griffin after install, a few minutes later: the result option
  shows `removed` close to 1205, and the tag count by type shows no
  `product` row with `has_variations = 1`.
