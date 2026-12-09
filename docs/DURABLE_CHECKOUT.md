# Durable basket checkout and Stripe fulfilment

Implemented on development on 9 December 2026. David confirmed that purchasing is
paused and there are no outstanding hosted checkouts on the destination. No
historical snapshot backfill or pending-payment migration is needed for this rollout.
No production database, Stripe payment or real email was used during implementation.

## Behaviour

`checkout.php` saves an immutable JSON purchase snapshot in `basket_checkouts`
before creating a hosted Checkout Session or redirecting to Stripe. It captures
the purchasing account, contact, exact item details/prices, annual product IDs and
years, membership rights, coupon terms, credit selection, expected card amount,
currency and live/test mode. A SHA-256 digest, random checkout ID and booking
reference link it to Stripe metadata and `client_reference_id`. Stripe session
creation uses an idempotency key derived from that checkout ID. An ambiguous
Stripe creation failure retains the snapshot for review rather than assuming no
payment session exists; a definitive HTTP rejection cancels its reservation.

`basketCheckoutFulfil()` is shared by the signed webhook and browser return.
Both retrieve the Checkout Session server-side. Neither session contents nor
login authorise fulfilment. It requires payment mode, a paid AND complete session,
matching amount in pence, currency, live/test mode, session/PaymentIntent identity,
client reference, saved purchaser/reference and snapshot digest. An unpaid
`status=complete` is rejected. The webhook has a separate minimal bootstrap:
no PHP session/login, basket restore or purchasing gate precedes verification.
Website and webhook share the same private database and Stripe override loaders.

The transaction locks the checkout and purchasing account/credit, honours saved
coupon reservations, and writes the booking/items, entitlement rows, permanent
numbers/counters, coupon redemption/audit, credit and ledger effects, fulfilment
marker and mail queue together. Failure rolls back all of these. The session and
PaymentIntent have unique constraints; retries/concurrent callbacks reuse the
committed result instead of deleting/replacing booking items. Matching saved
baskets are cleared; baskets edited since payment started are retained. Product
terms/years are frozen at checkout; later catalogue or calendar changes do not
change what was bought. Changed ownership or already-existing annual entitlements
cause a retry/review error rather than a partial or duplicate purchase.

The existing transaction-owning `record_finance_transaction()`, `coupon_redeem()`,
`saveMembershipPurchase()` and `assignMemberNumberIfNeeded()` cannot be composed
safely inside a checkout transaction. This path uses explicit transaction-bound
writes instead. `append_booking_record()` skips schema setup when an outer
transaction exists. All schema preparation and engine checks finish before the
checkout transaction; every participating table must be InnoDB. Membership
numbers start at at least 1001 and retain the existing 3000 ceiling; horse numbers
retain their monotonic counter/max rules. Allocated numbers roll back on failure.

Credit-only and fully discounted purchases use the same atomic writer. The old
card simulator has been removed: unavailable Stripe keys never authorise a paid
purchase. Existing purchasing-pause checks still gate checkout creation. Paid
callbacks remain accepted during a pause. Existing Payment Request routing,
amount/currency checks and fee reconciliation remain; this change does not
replace those requests with basket snapshots. Unknown Stripe fees remain NULL
for existing reconciliation, rather than being invented as zero.

## Receipts and failure review

`basket_checkout_mail` is a durable queue with one receipt and a separate key for
each late-entry notification. A compare-and-set claim is persisted before SMTP,
after the purchase transaction commits. Duplicate callbacks/workers cannot claim
the same delivery. Sending or ambiguous/failed deliveries are never automatically
resent: SMTP cannot provide an atomic commit with the database. Review the email
log/provider evidence before any deliberate resend. A process crash after claim
can therefore require operator review. No failed email reverses a paid purchase.

Callbacks normally dispatch pending messages immediately. A check-only command:

```bash
php scripts/process_basket_checkout_mail.php --check
```

It prints the physical root, database and queue-state counts without sending.
To drain only pending messages after reviewing those pins and email settings:

```bash
php scripts/process_basket_checkout_mail.php --send-pending \
  --expect-root='<physical root from check>' \
  --expect-db='<database from check>' \
  --confirm='SEND PENDING CHECKOUT MAIL' --limit=25
```

No scheduled mail job is installed by this change. Live may schedule that exact
pinned command after approval if background recovery is wanted. `sending` and
`failed` rows require review; do not reset them blindly. Late-entry alerts retain
the existing helper's delivery logging and recipient behaviour.

Pending checkout snapshots reserve the chosen credit, coupon capacity and annual
product for that purchaser. This prevents overlapping payments taking the same
benefit twice. These are payment reservations, not new event-capacity holds.
An unpaid, verified expired session can be released through the signed
`checkout.session.expired` route. An API timeout or closing a browser is not proof
that a session expired. No cron job releases ambiguous payments by age alone.

## Deployment on live

1. Keep public purchasing paused. Take the normal database/private-config/files
   backups and read DEPLOYMENT.md. Pull the approved development commit with
   `git pull --ff-only`; never patch reusable source on live.
2. Apply `migrations/2026-12-09-durable-basket-checkouts.sql` to the destination
   website database. It adds only the snapshot and mail tables, with no historical
   data, credential changes or external calls. Existing booking/product/finance
   tables must already have their current additive schema and use InnoDB; the
   checkout preparer verifies and prepares these before any transaction.
3. Confirm new/changed served files are readable (664), including
   `checkout_fulfilment.php`. Verify private config and private Stripe overrides
   are destination-specific, with matching live keys and the prepared endpoint's
   signing secret. Do not print/copy secrets or development data.
4. Keep the prepared endpoint:
   `https://enduranceridingireland.com/stripe_misc_webhook.php`, with snapshot
   event `checkout.session.completed`. The existing event is sufficient for paid
   card fulfilment. Add `checkout.session.expired` to the same endpoint to release
   future abandoned reservations automatically; otherwise review those explicitly.
   The configured payment method remains card; delayed methods are not enabled.
5. Check GET returns 405 and an unsigned POST returns 400 without exposing errors.
   These checks must not create orders or send emails. Review the queue with the
   check-only command above. No genuine completion is expected before David's test.
6. Live Codex reviews the source/deployment and verifies before David authorises
   his controlled live purchase. Do not enable purchasing or make that payment
   merely to test this deployment. During that approved test, verify one booking,
   items/entitlements/numbers, exact receipt/debit/credit, known-or-unknown fee,
   Stripe delivery result and email outcome; redelivery must create no duplicates.

David confirmed there are no older checkouts. For completeness, pre-deployment
Stripe sessions lack a durable snapshot and are intentionally refused for basket
fulfilment; session-only data is never silently imported. If that assumption is
wrong, stop and reconcile those payments manually before reopening. A code
rollback while new sessions exist also requires purchasing paused and deliberate
reconciliation; older code cannot safely complete new snapshot-backed payments.

## Validation

```bash
php scripts/tests/durable_checkout.php
php scripts/tests/durable_checkout_concurrency.php
php scripts/tests/misc_payment_receipts.php
php scripts/test_stripe_fulfilment.php --mysql
php scripts/test_purchasing_pause.php
```

The first uses connection-local temporary tables, mocked Stripe and intercepted
mail. It covers absent browser session, paid/identity/mode/currency/amount and
snapshot tampering, mixed annual products, numbering, coupon/partial-credit,
account credit/credit-only, frozen rights, failed saves/rollback/retry, duplicate
callbacks, signature verification, fee availability, mail failure claims and
verified expiry. The concurrency test starts independent processes against
uniquely named disposable fixture tables, dropped in finally, with mocked Stripe
and file-recorded simulated emails. It checks one booking/item set, one set of
annual entitlements, numbers, coupon/credit/ledger effects and mail deliveries.
No fixture reads real customer rows or contacts Stripe/SMTP.

Reviewed Stripe's fulfilment guidance:
https://docs.stripe.com/checkout/fulfillment.md?ui=full-page

## Restricted Stripe keys correction — 9 December 2026

`basketCheckoutMode()` accepts `sk_live_`, `sk_test_`, `rk_live_` and `rk_test_`
keys, each with a matching `pk_live_` or `pk_test_` publishable key. Missing,
malformed and mixed-mode keys fail closed. This is a source-only correction;
no database migration or production credential changes are required.
`php scripts/tests/durable_checkout_modes.php` covers all four prefixes, mode
mismatches and invalid/missing values without database/provider calls. The full
durable checkout fixture now uses `rk_test_`; the independent concurrency
fixture retains `sk_test_` coverage.


## Stripe PaymentIntent purchase description — 9 December 2026

New basket Checkout Session requests populate payment_intent_data[description]
from the already-saved immutable purchase snapshot. The booking reference comes
first, followed by Membership/year, Logbook/year or Event: ride name (rider /
horse). Membership/logbook names and types are omitted. Every ride retains its
saved rider and horse names, including mixed baskets. Identical summary labels
appear once; different rider/horse combinations remain separate.
Missing names use available saved metadata or a product-only label; descriptions
never depend on current browser basket contents or later catalogue/record edits.
Whitespace/control characters are cleaned and descriptions are bounded to 500
UTF-8 characters, retaining the booking reference. Other PaymentIntent parameters
are preserved. Amounts, fulfilment, fees, credits, receipts and purchasing settings
are unchanged. No migration or update to existing Stripe payments is performed.

`php scripts/tests/checkout_description.php` checks formatting/fallbacks/Unicode
without a database or provider. The durable checkout regression additionally
captures mocked Checkout creation for memberships, logbooks, events and mixed
baskets, checking saved snapshot provenance and the actual bracketed request
encoding. Fulfilment/concurrency checks remain isolated; no payments/emails sent.
Deploy the source normally after backup with git pull --ff-only and verify served
PHP readability (664). This affects newly created basket checkouts only.
