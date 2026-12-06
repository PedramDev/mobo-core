# Mobo Core 10.34.89

Owner request: make the SMS page simpler. The owner approved the layout and
the separate-field pattern editor. There is no schema change, and the sending
code is unchanged.

## Changes

- **Layout.** One status bar, then four cards in one settings form:
  1. **سرویس پیامک.** The service, API key, username or sending line, with
     only the fields the selected service needs. The status message is no
     longer repeated here.
  2. **پیامک سفارش.** The main switch, then one table with a row per order
     type (on, recipients, pattern). The recipient help is shown once. The
     test send («ارسال آزمایشی») sits under the table.
  3. **هشدار کیف پول.** Switch, threshold, recipients and pattern. Below them
     are the status message, the re-arm button and the test button with the
     last test result. The two separate wallet cards are gone.
  4. **راهنمای الگو و شورت‌کدها.** Closed by default, with the rules of the
     selected service and the placeholder tables.
- **Settings are always visible.** They are no longer in a collapsed block.
- **Test and re-arm buttons.** Each posts its own small form, linked with the
  HTML `form` attribute. They never submit the settings, and the settings
  form never carries a test action.
- **Pattern editor.** It replaces typing `pattern:CODE` and `name:value` lines.
  - It has a «کد الگو» field and variable rows. Each row has a name, plus a
    value picked from the placeholder list, or «متن دلخواه» for fixed text or
    combined placeholders.
  - Rows can be added and removed. Their order is kept, which matters for
    Melipayamak.
  - On save, the same `pattern:CODE / name:value` text is built and stored.
    Saved templates open in the editor as they are.
  - Rows without a name are skipped.
  - «:» is removed from names.
  - A value that is not an allowed placeholder is emptied, and so sent as «-».
  - With the service «خاموش», the plain text box is used for Persian
    WooCommerce SMS, as before.
  - If a template saved earlier is not a pattern (text written for Persian
    WooCommerce SMS), the editor warns. The old text is kept until a pattern
    code is entered.
- **Recipients.** Recipients are one-line fields. Older values saved one per
  line are shown separated by commas, which the sender already accepts.
- **Plain Persian.** Save warnings and gateway error messages no longer use
  technical words (Provider, runtime, master, Template, the `pattern:` line).
- `Mobo_Core_SMS_Notifications::internal_wallet_tag_help()` is the one list
  of wallet placeholders, used by the editor, the guide and the save check.

## Tests

- New test: `sms-editor-test.php`, 44 assertions. It covers:
  - the editor rendering a saved pattern;
  - free text and old text;
  - the text built on save, and the round trip through the parser;
  - keeping old text;
  - malformed posted fields;
  - the page rendering in 3 states without notices;
  - the API key never printed;
  - four cards and no nested forms;
  - the test buttons outside the settings form.
- `sms-gateway-test.php`: two text checks updated for the new page.
- Full suite: 126/126 test files on PHP 7.4.33 and 8.3.14.
- Browser check of a rendered page with the plugin CSS:
  - adding and removing rows;
  - «متن دلخواه» showing its text field;
  - switching the service changes the fields and the editor;
  - the settings form posts the pattern fields and no test fields.

## Not verified

- Not checked inside a real WordPress admin.
- No live SMS sent. The FarazSMS live test on evelo is still pending from
  10.34.88.
