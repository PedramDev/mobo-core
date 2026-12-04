# Mobo Core 10.34.84

Follow-up to 10.34.83 (the "&" title fix). Same family of bugs: the sync writes a
value, WordPress or WooCommerce stores it differently, and the after-save check or
the "nothing changed" path never matches. The product then stays `sync_incomplete`
(checkout may hold it, the safe side) or is saved on every sync. Issue list:
`reports/ISSUES-SAVE-COMPARE-FA.md` (ISSUE-1..9). No schema change. No change to
price calculation, order or checkout logic.

## Changes

1. **Out-of-stock threshold.** `WC_Product::validate_props()` saves a stock-managed
   object as `outofstock` when its quantity is at or below
   `woocommerce_notify_no_stock_amount`. New `Mobo_Core_Stock_Policy::woo_status()`
   (and `out_of_stock_threshold()`, same `absint` rule as WooCommerce):
   `props_match()` and `Source_Visibility::set_stock_props()` expect and write that
   status. Saleability is exactly WooCommerce's own rule. With the default
   threshold 0 nothing changes.
2. **Persisted values in compares.** `price_pair_matches_object()` reads
   `get_regular_price('edit')`/`get_sale_price('edit')`, matching the write. Title
   compares, the variation status check and the simple→empty stock check read
   'edit' too. Display filters (currency, multilingual, digit plugins) no longer
   cause false mismatches.
3. **Variation titles.** WooCommerce replaces a variation's name with
   "Parent - Value, Value" (or the parent title) on every save. The variation
   no-op check now compares with that title, through the new
   `Mobo_Core_Variation_Title_Probe` (WooCommerce's own generator, filters
   included). When it cannot be computed, the title compare is skipped.
4. **Descriptions.** A description is not rewritten when the stored `post_content`
   is exactly what the last landed write of the same Source text produced
   (`_mobo_description_applied` = md5(source)|md5(stored)). Covers backslashes
   dropped by `wp_unslash`, `&#128;`-`&#159;` conversion and kses. A Source change or
   a manual edit still rewrites. A write that did not land is not recorded.
5. **Long slugs.** `product_slug_matches_expected()` accepts a slug that WordPress
   shortened before adding `-N` (`_truncate_post_slug`), when
   `wp_unique_post_slug()` returns exactly the current slug.
6. **Category URLs.** Category slug and URL handling uses
   `Mobo_Core_Product_Exclusions::sanitize_source_url()` instead of
   `sanitize_text_field()`, which removed `%XX` octets (a Persian category URL
   gave the slug of its parent path segment). Only new or half-created terms get a
   slug; existing category slugs and URLs on the site do not change. Stored
   `mobo_category_url` and map rows are corrected once.
7. **Future publish date.** A `publishedAt` 60 s or more ahead (WordPress schedules
   from 60 s) is neither applied nor recorded, so a published product is never
   turned into a scheduled one. A later sync applies it once it has passed.
8. **Meta compare.** `update_post_meta_if_changed()` and
   `update_product_meta_if_changed()` use `meta_values_equal()`: scalars compare as
   strings (12 = "12", but "0012" ≠ "12" and "1e3" ≠ "1000"). Arrays as before.
9. **JSON meta.** Every `update_post_meta( …, wp_json_encode( … ) )` is wrapped in
   `wp_slash()` (otherwise `\uXXXX` and `\"` were unslashed into broken JSON). The
   attribute-hold fallback compare-and-swap (only used without `$wpdb`) now slashes
   the new value, keeps the previous value raw, and slashes the value for
   compare-and-delete, as WordPress expects.

## Upgrade

- From 10.34.83: the database version is re-stamped by the normal migration slice.
  Expect a one-time re-save of affected objects: stock under a threshold, metadata
  whose format differed, category map URLs. After that, fewer saves per sync.

## Review and tests

- Independent review: no High. Two Mediums (a failed description write recorded as
  applied; a 60-300 s window where a product could still be scheduled) and the
  fallback CAS slashing were fixed.
- New `tests-dev/save-compare-traps-test.php` (43): threshold cases, the 'edit'
  wiring, the variation title probe without WooCommerce, the description
  fingerprint, truncated slugs, category slugs from percent-encoded and plain
  Persian URLs using WordPress's real `sanitize_title`, the future-date guard,
  `meta_values_equal()`, and no unslashed JSON meta left.
- Test stubs for post meta now unslash like WordPress (attribute-guard2/3/4,
  attribute-hold-redesign2/3).
- Full suite on PHP 7.4 and 8.3: 115/115.
