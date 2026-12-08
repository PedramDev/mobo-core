# Mobo Core 10.34.100

Owner report 2026-12-09 (ZEMZ.IR): the Backend held the site as «بحرانی» after its
upgrade partly for «WP_DEBUG_DISPLAY فعال است» (−15), but wp-config.php does not set it.

## Cause

WordPress defines `WP_DEBUG_DISPLAY = true` itself (`wp_initial_constants`) when
wp-config.php does not set it, and `wp_debug_mode()` applies it only while `WP_DEBUG`
is on. The health report sent the raw constant, so every site with `WP_DEBUG` off
looked like it shows PHP errors to visitors.

## Change

- `Mobo_Core_Health_Reporter::debug_display_effective()` = `WP_DEBUG && WP_DEBUG_DISPLAY`;
  the report field `wpDebugDisplay` and the status box «نمایش خطا روی سایت» use it.
- A php.ini `display_errors` setting is not a WordPress debug constant and is not reported.
- The Backend scores the flag only when `wpDebug` is also true (Portal 62fed0a), so older
  plugin versions are scored correctly too.

## Tests

`tests-dev/debug-display-effective-test.php` (8 checks). All suites pass on PHP 7.4 and 8.3.

## Upgrade

No schema change, no data change. From 10.34.96–10.34.99: only this report fix plus the
changes of 10.34.97–10.34.99.
