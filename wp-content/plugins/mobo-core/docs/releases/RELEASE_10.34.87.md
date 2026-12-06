# Mobo Core 10.34.87

Owner-requested: a mixed order (Source items plus the shop's own products) can
have its Source part bought automatically. There is no schema change. All-Source
orders behave exactly as in 10.34.86.

## Owner decisions

- The shipping mapping has two choices per WooCommerce method:
  - «سفارش تک‌منبع»: unchanged.
  - «سفارش ترکیبی»: new.
- «سفارش ترکیبی» choices:
  - Empty (the default): «خرید نشود؛ برای بررسی دستی نگه داشته شود», which is
    the 10.34.86 behaviour.
  - A Source shipping method: only the Source items of a mixed order are bought.
- Delivery goes to the customer's address.
- The WooCommerce order stays «در حال انجام» after the purchase; auto-complete
  stays all-Source only.
- Not bought automatically:
  - orders with items from more than one Connection;
  - any mixed order when the Connection's mixed-cart policy is «متوقف شود».
- Orders already held as mixed stay held after the mapping is set. Only the
  administrator's send button lifts that hold.
- Unchanged:
  - any partial refund still holds the purchase;
  - the revenue ledger still does not record mixed orders.

## Changes

- **Mapping key.** New key family, stored per Connection:
  `mobo_core_wc_shipping_method_map_mixedsrc_zone_{zone}_{method}_{instance}`.
  The retired 10.32 `_mixed_zone_` keys are not reused, because legacy adoption
  merges and deletes them.
- **Submit gate.** `order_scope_is_submittable()` now accepts a mixed order of one
  Connection when its WooCommerce method has a mixed mapping. All callers (status
  hooks, queue worker, recovery, final purchase gates, admin retry) follow it.
- **Source lines only.** `build_order_items_payload()` skips the shop's lines of an
  approved mixed order. Every user of it limits itself to Source lines:
  - the Source cart;
  - reconcile line checks;
  - the pre-Wallet check;
  - post-payment divergence.
  The Source price guard never prices the shop's products.
- **Shipping.**
  - `resolve_shipping_id_for_order()` and the pre-submit shipping status read the
    mixed map for mixed orders.
  - An unmapped mixed order keeps the old refusal, with a clearer message.
- **Approval is fixed at purchase start.**
  - At the 'running' checkpoint the mixed shipping id is saved on the order as
    `_mobo_order_mixed_shipping_id`.
  - From then on, scope, payload, reconcile and shipping resolve use that saved
    id. A later mapping or policy change cannot strand a remote order (review
    87-1).
- **Held orders.**
  - An order held as mixed before its mapping existed shows «ترکیبی؛ منتظر تصمیم
    شما» with the send button.
  - The button asks for confirmation that the order was not already bought by hand
    (review 87-2).
- **Safety.** A line recorded at checkout as the shop's product but now owned by a
  Source is never silently left out; the order is held (review 87-4).
- **Notes and labels.**
  - A successful mixed purchase adds a note telling the shop to ship its own items.
  - The hold message and the order-box label explain the mixed mapping.
- **Admin.**
  - The checkout tab guides and status box, `docs/MOBO_SHIPPING_MAPPING_FA.md` and
    the privacy doc describe the mixed-order mapping (they used to say mixed orders
    are never bought).
  - The checkout tab's mixed-cart option text points to the mapping.
  - The admin save allow-list and the repair cleanup cover the new key.

## Staging

8085 (griffinstore copy), report section «Staging 10.34.87»:
- install, admin pages, mapping save, hold, held-order button, approved
  payload/shipping, block policy and all-Source regression: PASS;
- purchases were probed on real order objects, not end-to-end, because the clone
  guard and staging guard stop every Source call;
- multi-Connection: not verified on staging (unit-tested);
- H87-1 (Medium): the saved approval did not fix the shipping id. Fixed after the
  run: shipping resolve and the pre-submit status take the saved id first;
- H87-2 (Low): the hold message now fits each case.

## Known limits (review Low, accepted)

- **Classifier mismatch.** The shipping class decides "mixed" with its own
  classifier, while the validator uses ownership rows. They can disagree only for
  lines without a checkout identity snapshot. The effect would be the wrong Source
  shipping method, never the wrong items or price.
- **Orders placed while automatic ordering was off.** A mixed order placed then was
  never marked held. If it later returns to «در حال انجام» after a mapping is set,
  it is bought, within the order-age limit. All-Source orders behave the same way.
- **Readiness report.** It does not check mixed mappings. A stale mixed id puts
  the order on the shipping hold, which is safe.

## Tests

- New test: `mixed-order-purchase-test.php`, 28 assertions. It covers:
  - default hold;
  - Source-lines-only payload;
  - another Connection's mapping;
  - the block policy;
  - the old hold and the admin release;
  - multi-Connection orders;
  - all-Source orders unchanged;
  - the fixed approval;
  - the line defence.
- Suite: 124/124 on PHP 7.4.33 and 8.3.14.

## SMS

- Order SMS are sent at checkout by order type (`non_mobo`, `mobo_only`,
  `mixed`), whether or not, and whenever, the Source part is bought. That is
  unchanged.
- Owner decision: the order-type labels now name the Source brand. This covers
  `{mobo_order_type_label}`, the SMS order notes and the SMS tab:
  - «سفارش بدون محصول <brand>»;
  - «سفارش فقط محصولات <brand>»;
  - «سفارش ترکیبی <brand> و سایر محصولات».
- The brand comes from the Connection that owns the order's Source items, taken
  from the identity captured at checkout. With several Sources the neutral word
  «منبع» is used.
- Note: if a template sends `{mobo_order_type_label}` to the customer, the
  customer now sees the brand.
- Sending without Persian WooCommerce is planned for 10.34.88.
