# Mobo Core 10.34.102

Owner decisions 2026-12-12: security review of 10.34.101 (finding 1, cash on delivery) and
the rule "never block sales; hold and report" for carts with two Sources.

## Change

- Cash on delivery (5e7f22b, 13c0d79):
  - A cash-on-delivery order reaches "processing" before the customer pays. 10.34.101 bought
    it from the Source wallet straight away, so fake COD orders could drain the wallet.
  - Such an order is now held: `_mobo_order_submit_status = held_unpaid_review`
    («پرداخت در محل؛ منتظر تأیید»), with a Persian order note, an info-level problem and
    the existing held-order flow («ارسال به …» / «رد (ارسال نشود)» in the admin notice and
    on the order screen).
  - It is held at every purchase entry:
    - the processing hook (auto order on);
    - the queue path (recovery / catch-up);
    - the queue processor (only when no attempt is in flight);
    - a last check before Wallet.
  - The administrator's Send or Retry records the approval (`_mobo_order_unpaid_approved`)
    after the existing capability and nonce checks. A return to processing, a completion
    or the old-order sweep never revives or relabels the hold.
  - Store-wide setting in the checkout tab, under automatic ordering:
    «سفارش‌های «پرداخت در محل» منتظر تأیید من بمانند»
    (`mobo_core_pay_later_requires_approval`, default on). Off = bought automatically like
    an online-paid order. Orders already held stay held until Send.
  - Payment method `cod`; other pay-later gateways through the filter
    `mobo_core_pay_later_payment_methods`. Online gateways, `bacs` and `cheque` (on-hold
    until the shop marks them processing) are unchanged.
- Carts with two Sources (cfdd11f): such a cart is no longer refused before payment. The
  paid order is held (`blocked_multi_connection`, review flag), nothing of it is bought
  automatically, and it is reported (`order_blocked_scope`). The mixed-cart "block" setting
  does not apply to it.

## Tests

- `tests-dev/audit3-money-test.php` [R21]: 15 checks for cash on delivery (hold, no revival,
  queue path, completion, Send approval, setting default/off/on, last check before Wallet).
- `tests-dev/checkout-sales-continuity-test.php` [8b]: two-Connection order held, reported,
  nothing queued.
- All 137 test files pass on PHP 8.3.

## Upgrade

No schema change. Cash-on-delivery orders already waiting in the purchase queue at upgrade
time are held by the queue processor (setting on by default). Not tested on a live
WooCommerce site before release: test on evelo first (a COD order with the setting on is
held; with the setting off it is bought).
