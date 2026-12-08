# Mobo Core 10.34.97

Owner decision 2026-12-08: the store must not see which supplier is behind a
connection. 10.34.95 hid the provider; the source's technical ID (its slug, e.g.
the supplier's name) and the source website were still shown.

## Changes (text only)

- Connection selector («انتخاب اتصال»): the option label is
  "<display name> — <state> — پیش‌فرض (#id)"; the technical source key is gone.
- Connection info card: the rows «منبع» (source key with copy button) and
  «سایت منبع» (source website with copy button) are removed.
- Purchase page status «منبع»: shows the connection display name; without one,
  «تعیین شده». An incomplete setup says «آماده‌سازی ناقص» without the key.

## Not changed here

- The display name itself (e.g. "MoboMobo") comes from the Backend at
  provisioning (`Conf:Provisioning:SourceDisplayName`, default "MoboMobo" for the
  mobomobo source). It changes in the Backend configuration, not in the plugin.
- Stored source key, source URL and all functional uses (API, images, wallet,
  checkout) are unchanged.

## Tests

- New `tests-dev/source-key-hidden-test.php`.
