# Mobo Core 10.34.96

Owner decision 2026-12-07: the plugin serves several Sources, so texts must not
name one Source (no mobomobo.ir, no «موبو» for the Source).

## Changes (text only)

- Plugin header Description: "...برای فروشگاه‌های ایران متصل به منبع‌یار."
  (was "...متصل به منبع‌یار و منبع mobomobo.ir.").
- readme: tags, description, external services and FAQ no longer name
  mobomobo.ir; they describe "the connected source" set by the central service.
  The service name there is Manbayar.
- Checkout validator: the eight cart compare errors ("سبد موبو ...",
  "... در موبو ...") and the mixed-order error say «منبع». The mixed-order
  matcher (`non_mobo_items_in_order`) now matches «محصول خود فروشگاه است و
  اجازه ارسال جزئی», which is part of the new message (new test).
  `shopper_safe_message()` already hides any message naming «منبع», so shoppers
  still see only the neutral text.
- Retired shipping method title: «روش ارسال قدیمی منبع».

## Unchanged on purpose (not shown to the store, or stored data)

- Shipping class «محصولات موبو» and zone «ایران - ارسال موبو»: stored in
  WooCommerce and compared by name; renaming would create duplicates.
- Texts of the unreachable legacy shipping installer and the retired shipping
  wizard (never shown).
- Portal settings labels «ثبت خودکار سفارش موبو» / «نگاشت آدرس موبو»: shown
  only in the Portal admin settings view, not in the store.
- The shopper neutraliser regex that still matches «موبو».
- Technical constants for the legacy connection (`mobomobo`, https://mobomobo.ir/),
  code comments and logs.

## Tests

- New `tests-dev/source-neutral-text-test.php` (6 checks).
- brand-b and brand-c updated: the reviewed «موبو» exclusions shrank to the
  neutraliser regex and its doc comment, and the retired method title list is
  empty.
