# Mobo Core 10.34.95

Owner decision 2026-12-07: the provider must not be shown to the store
anywhere. The brand stays «منبع‌یار» (English: Manbayar) from 10.34.94.

## Changes (text only)

- Provider hidden:
  - purchase and activation page: the «ارائه‌دهنده» status item is removed;
  - connection info card: the «ارائه‌دهنده» row (provider key with copy
    button) is removed;
  - help texts on both pages no longer mention the provider;
  - messages that said "Provider" (wallet SMS alert, checkout readiness
    issues, address resolution, resolve method) now say «منبع».
- Remaining merchant-visible MoboCore / Mobo Core:
  - Persian notices (database charset, unmapped-address orders) → «منبع‌یار»;
  - English texts → "Manbayar": 64-bit PHP dependency message, WooCommerce
    dependency message, database charset messages, PHP diagnostics key,
    shipping sync fallback message, image quarantine message, cache purger
    label, cron schedule name.

- SMS settings: the field CSS (`.mobo-field input`: width 100%, min-height
  42px) turned the «حذف کلید ذخیره‌شده» checkbox under the API key into an
  empty full-width box. Checkboxes inside a field are now excluded (16px,
  no padding).

## Unchanged on purpose

- Plugin folder and file, text domain, option keys, class names, REST routes
  `mobo-core/v1`, update path, provider keys stored on connections.
- The support user login `MoboCore` and the message that names it.
- User-Agent strings, JavaScript globals, code comments, log messages, REST
  response messages to the Backend, the stored schema error text (the
  migration matches its prefix).
- The SMS provider picker (that is the store's own SMS service).
- «موبو» where it means the Source.
