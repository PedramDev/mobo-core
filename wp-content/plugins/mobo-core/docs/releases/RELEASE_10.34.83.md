# Mobo Core 10.34.83

Small fix on top of 10.34.82. No storage, schema, checkout or price change.

## Titles with "&" failed the after-save check

Seen live: «آویز M&M’s (کدa0167)» (a simple product with a mapped variant) stayed
incomplete after 130 attempts with "Simple Mobo variant save failed its post-write
verification". Both live stores hold 20 products and 521 variations whose stored title
contains `&amp;`.

In cron and webhook requests no user has `unfiltered_html`, so WordPress runs
`wp_filter_kses` on `title_save_pre`. It stores `&` as `&amp;`, `>` as `&gt;`, turns an
entity name HTML 4.01 does not know (`&period;`) into `&amp;period;`, and drops
backslashes (`stripslashes` there, plus `wp_unslash` in `wp_insert_post`). The plugin
compared the stored title with the source title byte for byte, so:

- a simple product with a variant failed its post-write check every time (stuck
  `sync_incomplete`; checkout may hold it, the safe side);
- products and variations never took the "nothing changed" path and were saved on
  every sync.

New `Mobo_Core_Product_Sync::stored_title_matches( $stored, $expected )`: equal when
the strings are identical, or when both are equal after removing backslashes and
decoding HTML references with `ENT_QUOTES | ENT_HTML401` (the names kses accepts).
Used at all five places that compared a stored title with the source title (product
and variation pre-save, product, variation and simple-variant post-checks). A real
title change (other text, Persian ی/ي) is still a change.

Not changed here (tracked separately): WooCommerce rewrites variation titles to
"Parent - attributes", so variations whose source title differs still save on every
sync.

## Upgrade

- From 10.34.82: the database version is re-stamped to 10.34.83 by the normal
  migration slice. Stuck products recover on their next sync or Repair.

## Tests

- New `tests-dev/title-entity-compare-test.php` (24): pure cases (`&amp;`, numeric and
  hex references, backslash, `&period;`, Persian letters not folded), the stored form
  produced by WordPress's real kses for 11 titles when a WordPress tree is available
  (`MOBO_TEST_WP_ROOT`, default the local staging copy), and wiring (all five sites use
  the helper, no raw compare left).
- Full suite on PHP 7.4 and 8.3: 114/114.
