# Mobo Core 10.34.79

Focused fix release on top of 10.34.78.

## Leftover variations of a Simple product

Found on a customer copy: a Simple product kept a dozen live variation posts left
over from an old Variable-to-Simple conversion made by an older plugin. They still
carried the Simple product's variant GUID, and a Product Map row named one of them.
The 10.34.78 migration bound one leftover as a `wp_mobo_variants` row owning the
Simple product's GUID and quarantined the others as copies of it. The re-probe then
handed the GUID to the next leftover on every cycle, so the quarantine churned, and
the bound leftover stayed on sale at its frozen price.

### One shared rule (`Mobo_Core_Simple_Identity_Rule`)

While a product is Simple (its WooCommerce `product_type` is not `variable`), its own
identity (the simple variant GUID and the (portal product, portal variant) pair)
outranks every child variation post. Portal ids are compared only as that pair.

- Identity proof and re-probe: `guid_owned_by_other_object('variation')` reports the
  Simple parent as the owner, so leftovers are marked against the parent, never bound.
- Backfill skips such a Product Map row; the operational proof marks it against the
  parent; canonicalization never repoints it.
- The variant repository refuses the bind (`upsert_identity`, `mirror_legacy_state`,
  `terminal_bind_variant`, `terminal_set_portal_variant_id`).
- The parent's type is never cached, so a Simple -> Variable conversion in the same
  process takes effect at once.
- Storefront and checkout (the parent read from its owning Connection): a leftover
  variation of a Simple Mobo product is not
  purchasable, and its order line resolves no Source variant (the order is held for
  review, nothing is bought).

The Source may switch a product Variable <-> Simple any number of times. The normal
sync path is unchanged: Variable -> Simple quarantines the owned children first;
Simple -> Variable switches the WooCommerce type first and clears the simple identity,
after which variations bind by GUID and portal ids exactly as before.

### One-time repair (`Mobo_Core_Simple_Identity_Repair`)

Armed for every upgrade from a build older than 10.34.79 (10.34.78 and 10.33.x). It
runs after the database version is stamped, as a deferred release repair of the
locked budgeted migration slice, in bounded, resumable batches:

- finds, in every enabled Connection (a cursor per Connection), children of Simple
  products whose variants row, Product Map row or retained legacy identity names the
  Simple product's own identity;
- works on each child under the shared per-product lock and reads the parent's type
  again under it: a parent that became Variable meanwhile is left untouched, and a
  busy lock only defers the child to the next batch;
- moves them into the same state the normal Variable-to-Simple conversion produces
  (`authoritative-variable-to-simple`: Trash, identity snapshot kept, nothing deleted);
- removes only the wrong binding (that child's variants row and map row), its retained
  legacy identity rows, and its migration-quarantine mark, then requests a re-probe;
- never writes the Simple product (identity, price and stock unchanged);
- a child that cannot be repaired is retried for up to three passes, then held
  (unsellable) and reported in `mobo_core_103479_simple_identity_repair_result`.

No manual step is needed.

## Dropped variations are off sale while their removal waits

When an authoritative, complete variant delivery drops more than 30 % of a
product's live variations, retirement waits for a separate confirming delivery
at least one hour later (A2-11 / G4). A smaller drop is retired at once. Until
now the dropped variations stayed purchasable during that hour; a staging order
bought a variant the Source no longer sold.

- While the removal waits (the 1-hour confirmation, the daily or per-run cap, or a
  failed retirement), the dropped variations are not purchasable at once
  (`Mobo_Core_Variant_Absence_Hold`). They are not trashed and their price and stock
  are not changed. An order line that still reaches one goes to manual review.
- A delivery that lists the variant again (full snapshot or delta, unless the delta
  marks it inactive) puts it back on sale immediately.
- The health report and the diagnostics bundle show `variantAbsenceHold`: the number
  of held (not trashed) variations and the oldest hold. A hold older than 6 hours is
  a warning, so a stale flag never stays silent.
- After confirmation they are retired exactly as before.
- Only an authoritative complete snapshot can hold anything; partial, paged or
  delta deliveries never do. The delivered variations, and so the product, stay on
  sale. The Variable -> Simple conversion is unchanged.

## Shorter Variable -> Simple window (owner decision)

When the Source switches a product from Variable to Simple, the switch (an empty
attribute set on a Variable product with live variations) is now applied after a
separate, later delivery at least 15 minutes after the first one
(`Mobo_Core_Revision_Recovery::CONVERSION_CONFIRM_AFTER = 900`), instead of 1 hour.
The delivery id is the envelope `syncId` (product items carry none). The same delivery replayed never confirms itself, a delivery without a `syncId` can start the wait but never confirms it, and a wait started without one restarts with the first identified delivery. Every other absence check keeps
1 hour (`ABSENCE_CONFIRM_AFTER`), including the removal of more than 30 % of the
variations, whose variations wait off sale on the absence sale hold.

## Checkout validation in the health report

The health report now carries `checkoutValidation` (read-only): the checkout master
switch, Source cart validation (raw and effective) and the related switches, so the
owner can see per site whether the order-time Source cart check is on. Nothing is
changed.

## Atomic Variable -> Simple conversion (staging finding)

Staging: after the 15-minute window a distinct UpdateVariant arrived with
`attributes: []` and two variants (the kept one plus one the Backend still delivered
until it was counted missing). It passed the gate, cleared the parent's
`_product_attributes` and then failed every retry with
`mobo_core_variation_write_failure` ("Could not durably converge exact variation
attribute values": a variation without selection attributes can never be written
under a Variable product). The product was left variable, without attributes and
unsellable, and the retried event blocked every later event of the product.

- **Validated before any mutation.** A set without selection attributes converts
  only when it holds exactly one variant without selection attributes (the rule of
  the Simple path). Anything else changes nothing (attributes, type and variations
  stay; the product stays on sale on its current variations), records
  `_mobo_simple_conversion_waiting`, asks for a fresh snapshot and consumes the
  event. A later delivery with a consistent set converts.
- **Waiting never drops live data.** While a set waits, price/stock of every
  delivered variant that is the current simple mapping or an existing live
  variation (by GUID or by the (portal product, portal variant) pair) is still
  applied. A simple product whose mapped variant is missing from the set is put on
  a temporary sale hold until a consistent delivery arrives.
- **The zero-variant snapshot is not "waiting".** An authoritative empty set still
  takes the authoritative empty Simple path (out of stock, old purchase identity
  removed).
- **No partial state.** A consistent conversion is armed for rollback: an exception
  or a failed result restores the parent's attributes, product type, simple mapping
  (meta and Custom Storage), price/stock meta, structure hold and markers, then the
  variations this event moved to Trash (never ones already in Trash) with their
  Product Map rows. The reason is logged. After any rollback the product is always
  on a temporary sale hold and a full snapshot is requested; only the next
  successful full processing lifts the hold.
- **Same count for both gates.** Attributes with names but no values count as empty
  for the 15-minute confirmation as well, so a single glitchy read never converts.
- **No head-of-line block.** A variation without selection attributes is refused
  before any write as `Mobo_Core_Deterministic_Sync_Failure`; the queue ends such an
  event at once (non-retryable, the terminal path asks for a full snapshot) so later
  events of the product run. Lock, database and network failures keep their retry
  budget. The queue now logs the plugin's own sync failure messages in full.
