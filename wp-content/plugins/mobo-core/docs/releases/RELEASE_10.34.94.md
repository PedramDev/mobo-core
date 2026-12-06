# Mobo Core 10.34.94

Owner decision 2026-12-07: the product is renamed from MoboCore to
«منبع‌یار» (English: Manbayar), on the Portal site and in the plugin.

## Changes (text only)

- Plugin header `Plugin Name` and description, readme title, privacy-policy
  helper title.
- The admin menu, submenu titles and admin-bar node: «همگام‌سازی منبع» →
  «منبع‌یار». This replaces the neutral name chosen in 10.34.86.
- Persian admin texts, notices, errors and navigation hints that said
  MoboCore / Mobo Core / «همگام‌سازی منبع» (106 lines in 13 files).
- The English aria-label for the 64-bit PHP notice: "Manbayar requires
  64-bit PHP."

## Unchanged on purpose

- Plugin folder and file `mobo-core/mobo-core.php`, text domain, option
  keys, class names, REST routes `mobo-core/v1`, update path: updates and
  data keep working.
- The support user login `MoboCore` (`Mobo_Core_Support_Access::PRIMARY_LOGIN`)
  and the message that names it. Renaming the user is a separate decision.
- «موبو» where it means the Source (for example «محصولات موبو», shipping
  class and zone names stored in WooCommerce).
- Code comments, log messages and English technical errors.

## Tests

- brand-a, brand-c and ui-audit-c updated to the new menu name and header.
- Full suite 128/128 on PHP 7.4.33 and 8.3.14.

## Not verified

- Not seen in a real WordPress admin yet.
