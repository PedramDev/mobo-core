# Mobo Core 10.34.98

Owner request 2026-12-08 (NICEGARD.IR category settings): with «الزام نگاشت دستی»
on, the hint «در حالت نگاشت اجباری، این دسته جای نگاشت گمشده را نمی‌گیرد» read as
if «دسته جایگزین» did nothing. The owner asked for a display that users fully
understand.

## What the code does (unchanged)

With manual mapping required (`Mobo_Core_Category_Assignment_Policy::decide_missing_category_fallback`
and `Mobo_Core_Category_Sync`):

- New product whose Source category is not mapped: WooCommerce Uncategorized
  (`default_product_cat`), never the fallback category; a `category_unmapped`
  warning is raised.
- New product the Source sends with no category at all: the fallback category
  (`assign_default_category`, both automatic-categories on and off).
- Existing product that already has categories: keeps them.

So the fallback field is still used in required mode and must stay editable.

## Changes (display only)

- «دسته جایگزین» label: a red badge «✕ برای دسته نگاشت‌نشده استفاده نمی‌شود»,
  shown only while «الزام نگاشت دستی» is on (server render and live JS toggle).
- Field help (required mode): states that an unmapped new product goes to
  «دسته‌بندی نشده» and that the fallback is used only for a new product without
  any Source category.
- Card note (required mode): no longer repeats the field help; it says unmapped
  new products go to «دسته‌بندی نشده» with a «دسته نگاشت‌نشده» warning, and
  products that already have categories keep them.
- Texts for the not-required mode are unchanged.

## Tests

- New `tests-dev/category-fallback-hint-test.php` (12 checks; 8 fail against
  10.34.97). It also pins the two policy rules the texts describe.
- All suites: 132/132 on PHP 7.4.33 and 8.3.14.
- Not checked in a browser.
