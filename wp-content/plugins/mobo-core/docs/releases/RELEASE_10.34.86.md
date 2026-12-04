# Mobo Core 10.34.86

Owner-requested review of the checkout tab and of the help texts on every admin
page (report: `reports/CHECKOUT-TAB-AND-GUIDES-REVIEW-FA.md`). There is no schema
change and no change to price calculation, purchasing, hold or checkout logic;
only texts change, plus one retired background sync.

## Changes

- **Source brand name instead of a fixed «موبو» (admin only).** The Backend
  provisions each Connection with its Source's display name (`source_display_name`,
  stored as `display_name`). The new `Mobo_Core_Source_Brand::name( $connection_id )`
  returns it. It falls back to «منبع» when the row has no real name ('Default
  Connection' / 'Pending Connection' placeholders or blank).
  - Where it now appears: admin tabs, admin notices, order notes, the order meta box
    and its title, admin e-mails, problem-report titles, and hold/retry/defer reasons.
  - Which Connection's name is used:
    - texts about one order use the order's owning Connection;
    - an order owned by several Connections gets the neutral word;
    - admin pages use the selected Connection.
  - Left unchanged on purpose:
    - texts shoppers see;
    - strings that other code matches;
    - the Portal settings labels, which feed `settingsHash`.
  - Shopper safety: `shopper_safe_message()` now also neutralises any enabled
    Connection's brand and the fallback word, compared without spaces, zero-width
  joiners or Arabic ي/ك (staging finding H86-1).
  - Performance:
    - on a single-Connection site no order is inspected to build a label;
    - multi-Connection admin notices read the owner captured on the line items,
      cached per order list.
- **The plugin's own name is neutral (owner decision).**
  - Admin menu, submenu and admin bar: «همگام‌سازی منبع». Menu paths in texts follow
    the same name.
  - Page titles are the tab label.
  - The «موبو:» / «موبوکور:» prefixes on notices, order notes and admin e-mail
    subjects are removed.
  - Plugin internals say «پلاگین» or «افزونه».
  - The vendor team is «پشتیبانی پلاگین».
  - The orders-list column header is «منبع».
  - Still «موبو», with the reason for each:
    - strings that code matches: the shopper filter, «غیرموبو», the stored legacy
      zone/class names and the old mixed-cart default;
    - the two Portal settings labels;
    - the customer cart-compare messages and the SMS order-type labels, which wait
      for the owner;
    - dead legacy shipping code.
- **Checkout tab help texts corrected:**
  - Automatic ordering does not force the pre-payment Source cart check. It checks
    the Source cart only when it submits the order
    (`is_mobo_cart_validation_effective()`).
  - External validation outages, timeouts, non-2xx and invalid responses never stop
    checkout. «متوقف شود» applies only to configuration, signature and route errors.
  - The Source shipping id comes from the WooCommerce zone/method mapping
    (`resolve_shipping_id_for_order()`), not from the province or the WordPress time.
  - Removed: the hard-coded `mobomobo.ir` sentence and the Shared Media note (phase-out).
- **Legacy address snapshot sync retired:**
  - What was removed:
    - the «بروزرسانی آدرس موبو و ساخت فایل شهرهای Checkout» tool;
    - its legacy POST handler;
    - the sync run when automatic ordering is enabled;
    - the weekly `addressMapping` cron stage, which now stays `skipped`.
  - Why: no live path read that snapshot. Orders resolve addresses through the
    central Backend resolver (`resolve_*_via_backend`), and checkout city files were
    already retired.

## Staging

8085 (griffinstore copy), report section «Staging 10.34.86»: every check PASS
(install, 21 admin pages x2 with 0 PHP messages, brand and placeholder fallback,
checkout texts, runner `addressMapping` skipped, order hold note, shopper filter,
product webhooks). H86-1 (brand without ZWNJ reached the shopper filter) fixed
after the run; the fix is unit-tested, not re-staged.

## Tests

- New tests:
  - `source-brand-test.php`;
  - `brand-a-test.php`, `brand-b-test.php`, `brand-c-test.php`, which each check
    that every «موبو» left in their files is on an exclusion list, plus run-time
    brand cases.
- Existing source-string anchors were updated where the text changed.
- Suite: 123/123 on PHP 7.4.33 and 8.3.14.
