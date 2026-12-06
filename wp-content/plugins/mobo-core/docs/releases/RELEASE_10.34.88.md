# Mobo Core 10.34.88

Owner request: order SMS and the wallet low-balance SMS must work without the
Persian WooCommerce SMS plugin. There is no schema change. With no provider
selected, everything behaves exactly as in 10.34.87.

## Owner decisions

- **Providers:** کاوه‌نگار, sms.ir, IPPanel (Edge only), ملی پیامک and
  فراز اس‌ام‌اس. FarazSMS is its own integration, separate from IPPanel.
- **Priority:** when a provider is selected in MoboCore, it is always used, even
  when Persian WooCommerce SMS is installed. There is no silent fallback in
  either direction.
- **Send type:** pattern (template) sends only.

## Changes

- **New class `Mobo_Core_SMS_Gateway`.**
  - Settings are site-wide, not per Connection:
    - `mobo_core_sms_gateway_provider`
    - `mobo_core_sms_gateway_secret` (the API key)
    - `mobo_core_sms_gateway_username` (Melipayamak only)
    - `mobo_core_sms_gateway_sender` (sending line, IPPanel Edge and FarazSMS)
  - The key is a secret:
    - never printed back into the page;
    - kept out of order notes, messages and logs (redacted if a provider echoes it);
    - left out of the Portal settings snapshot, because its name contains "secret".
- **Template format.** The format the guide already documented:
  - the first line is `pattern:CODE`;
  - each following line is `name:value`.
  - Values use MoboCore placeholders:
    - `{order_id}`, `{order_number}`, `{price}`, `{status}`, `{order_date}`;
    - `{first_name}`, `{last_name}`, `{customer_name}`, `{phone}`;
    - `{shipping_method}`, `{all_items}`, `{site_name}`, `{site_url}`;
    - the four `{mobo_…}` order tags;
    - the wallet tags, including the new `{connection_name}`.
  - An unknown placeholder refuses the send. An empty value is sent as «-».
  - Substitution is a single, case-insensitive pass, so a `{…}` inside customer
    data (for example a name) is never expanded a second time.
- **Provider rules checked before anything is sent.**
  - Kavenegar:
    - only the variables token, token2 and token3 (no spaces), token10 (up to 5 spaces) and token20 (up to 8 spaces);
    - token is required;
    - each value is at most 100 characters.
  - sms.ir: the templateId is numeric, and each value is at most 25 characters.
  - Melipayamak:
    - the bodyId is numeric;
    - values cannot contain «;»;
    - variables are sent in the order of the template lines.
  - FarazSMS:
    - variable names use English letters, digits and _ only;
    - `attributes` is sent as a JSON object;
    - `number_format` is english;
    - a sending line is required.
  - IPPanel Edge: the sending line is converted to E.164, and the recipient is sent as +98….
- **Success detection.**
  - Kavenegar: `return.status == 200`.
  - sms.ir: `status == 1`.
  - IPPanel Edge: `meta.status === true`.
  - Melipayamak: `Value` is a recId longer than 15 digits.
  - FarazSMS: HTTP 2xx and `status == "success"`. Its optional `warnings`, such as a service pattern sent from a non-service line, go into the order note and the test result.
- **Order SMS.**
  - The one-shot contract is the same as before:
    - every check runs before the replay fence;
    - one request per recipient, and every recipient is attempted;
    - anything other than full acceptance keeps the fence, so the SMS is never auto-replayed.
  - The order note says which numbers were accepted, which failed and why.
- **Wallet alert.**
  - Sent through the built-in gateway when one is selected.
  - Validation errors are pre-dispatch, so the wallet fence is cleared and the alert retried. Gateway responses keep the existing uncertain/retry path.
  - **New placeholder `{connection_name}`** (owner request). It is the display
    name of the Connection whose wallet is low, so a store with several
    Connections can tell which one needs a top-up. If the Connection has no
    name, it falls back to «اتصال #id». It works with both the built-in service
    and Persian WooCommerce SMS.
  - Known behavior, unchanged policy: if a provider accepts the alert for some
    recipients and fails for others, the result is uncertain and the retry sends
    to all recipients again. Some recipients can get the alert twice. This is
    the existing wallet retry policy, not new in this release.
- **Admin, SMS tab (reviewed and rewritten, owner request).**
  - The summary card shows four status boxes: sending service, order SMS,
    the wallet alert of the current Connection, and the wallet threshold with
    its unit. The settings open by themselves when something is missing.
  - A «سرویس ارسال پیامک» card. Only the fields the selected provider needs
    are shown (username for Melipayamak, sending line for IPPanel Edge and
    FarazSMS), with a short note per provider.
  - The API key field is always empty on the page. Leaving it empty keeps the
    saved key. A newly typed key wins over «حذف کلید ذخیره‌شده». A key that is
    rejected on save (too long or invalid) is not saved, and a warning says so.
  - A «راهنمای Template و شورت‌کدها» section with the rules and examples of the
    selected provider, and the full placeholder tables for order SMS and for
    the wallet alert.
  - Each order type has a one-line description.
  - Saving checks each enabled template's pattern format, without sending anything.
  - A «ارسال آزمایشی پیامک سفارش» button sends one SMS with sample values (order 1001, «تست آزمایشی») to the number entered, without touching real orders.
  - The wallet test button uses the active service.
  - **Wrong text fixed.** The wallet card said a rising balance does not re-arm
    the alert. The code does re-arm it once the balance goes back above the
    threshold, and the card now says so.
  - Technical words (Provider, runtime, one-shot, fence, transport) were replaced
    with plain Persian, and a typo was fixed.
  - FarazSMS: the sending line must be digits exactly as in the panel. A
    leading «+» is refused. FarazSMS warnings, even nested ones, are shown in
    the order note and the test result.
- **Docs.** The privacy doc describes the direct site-to-SMS-service sending.

## Provider facts used

- **Official docs:** Kavenegar, sms.ir, IPPanel Edge and Melipayamak REST.
- **FarazSMS:** the owner's OpenAPI file and FarazSMS's own WordPress plugin
  v3.22.307. The plugin settles two contradictions in the OpenAPI file:
  `attributes` is an object, and `number_format` is `english`.

## Not verified

- No live send yet. The owner will test on evelo with his FarazSMS account.
- The other four providers are built from their docs, without a live account.

## Tests

- New test: `sms-gateway-test.php`, 86 assertions. It covers:
  - parsing and rendering;
  - readiness;
  - the request shape of every provider;
  - success and failure responses;
  - key redaction;
  - order one-shot, partial and refused cases;
  - no PWSMS fallback, and the unchanged PWSMS path;
  - the wallet path, `{connection_name}` and its fallback;
  - the admin test send;
  - source checks: the key is never printed, the wrong re-arm text is gone,
    `{connection_name}` is documented, and the gateway settings are site-wide.
- `brand-c-test.php`: the count of order-context label calls is now 6.
- Full suite: 125/125 test files on PHP 7.4.33 and 8.3.14.
