# Master ride classes and pricing

Ride classes and prices are managed under **Pricing Schemes → Master Ride Classes & Prices** (`admin/ride_classes.php`). Each record holds a name, code, category, optional distance, price, optional recognised non-ILDRA-member price, membership restriction, rider eligibility, accompanying-adult requirement, display order, active flag and public-pricing visibility flag. The existing legacy junior flag is retained as the accompanying-adult requirement; it is not the rider-age restriction. Age is controlled by Rider Eligibility. The supplied live junior rows retain their original flag values.

Ride pricing schemes select master classes and their order. Names, prices and eligibility cannot be edited independently in a scheme. Creating a special price means adding a separate master class, optionally hiding it from the public price list, then selecting it in a scheme. An inactive master class is unavailable for new event templates and public pricing. Existing events keep their snapshots. Inactive scheme selections are retained for later reactivation, even when a scheme is renamed or edited. Non-ride schemes retain their independent editable rows.

The public **Ride prices (live data)** content element reads the active, publicly visible master list once. It does not render every scheme, so classes are not repeated or assigned conflicting prices. The table displays Class name and Price only; entry type and rider eligibility remain in the underlying pricing data.

Add and Edit open a dedicated editor view without the class list. Save reloads the
list; Cancel and Back return without saving. Shared admin table controls retain
the list filters, sorting and pagination in the current browser tab.

## Calendar ride descriptions

Pricing Schemes → Master Ride Classes & Prices → Calendar descriptions edits the
four category labels used on current/past calendar cards, homepage event lists,
event details and ride reports. Defaults are
Pleasure Ride (PR), Vetted Pleasure Ride (VPR), Competitive Trail Ride (CTR) and
Endurance Ride (ER). Only enabled event classes are listed, once per category;
other event classes keep their existing names. The legacy classes-offered
fallback also expands exact category codes.

Descriptions use the existing `site_settings` table (`calendar_ride_label_PR`,
`calendar_ride_label_VPR`, `calendar_ride_label_CTR`, `calendar_ride_label_ER`).
Saving requires the existing ride-class admin access and CSRF protection;
non-empty plain-text labels up to 120 characters are required. Validation errors
appear above the fields and retain entered wording. Saving writes only those
four settings. No schema migration, price changes, template reapplication or
changes to event snapshots are needed. Stored class codes and admin class summaries retain their codes.
Verification: `php scripts/tests/calendar_ride_labels.php` and a read-only check
of the development calendar.

## Flexible event pricing — 7 December 2026

Master classes and schemes supply starting values. Event names/distances, prices,
eligibility and availability are editable independently, including after opening,
late opening, closing or receiving bookings. Master edits never automatically
change an event; Apply Template explicitly updates its future catalogue.

Existing event rows are updated in place and retain their IDs. Withdraw disables
a row for new entries; omitted template rows are also disabled rather than deleted.
All rows may be withdrawn. A matching template class reuses its existing ID;
ambiguous matches fail safely. New classes receive new IDs. Copying an event keeps
its local catalogue values and availability, with fresh IDs for the new event.

Basket quotes and bookings keep their saved price and metadata. Changing the
catalogue does not reprice or relabel those entries. Saved-entry editors restore
the original class label, amount and recorded eligibility from metadata even if
the current distance has changed or been withdrawn. Existing entries are not
transferred automatically to a replacement distance. Historical financial edits
remain outside this catalogue editor. Changes are recorded as events.pricing_updated
in the admin audit log.

The existing event-type identity guard remains after opening/bookings; its helper
retains the historical eventPricingLocked name for compatibility. This no longer
locks pricing. Venue behaviour is unchanged. Legacy permanent lock records remain
unused. No schema migration is needed. Catalogue changes and the legacy fallback
list commit atomically; failure rolls both back.

## Database structure and migration

The additive schema is in `migrations/2026-11-10-master-ride-classes.sql`:

- `ride_classes`: master definitions, with unique codes and initial-source keys.
- `ride_scheme_classes`: scheme selections and per-scheme order.
- `event_pricing_locks`: legacy compatibility table; records are no longer read or written.
- `ride_pricing_state`: completed migration fingerprint and stable Ride type IDs.

The PHP migration previews the current destination database and maps every ride scheme. It uses the chosen all-classes scheme as the master, exact class codes for matching, and the unique PR membership/age combination for older PR-only rows with no codes. It rejects duplicate codes, ambiguous mappings, empty ride schemes and mixed ride/non-ride schemes. It reports price conflicts. The live PR-only Junior Member row changes from £13 to the authoritative master £15; historical event prices are unaffected.

Approved normalisations are CRT → CTR for the 64km names/codes, and the missing closing bracket in the Platinum display name. Other truncated legacy codes remain as supplied. The authoritative 17-row dataset has real prices for Platinum, Diamond and all ER rows; VPR eligibility is All. No pending-price status is introduced.

The migration retains the original `pricing_scheme_rows` as an audit/reference snapshot. Ride scheme reads use the master mappings after activation; independent non-ride reads still use their original rows. Repeated migration calls preserve subsequent administrator changes to the master and schemes. See [DEPLOYMENT.md](DEPLOYMENT.md) for the required backup, preview and apply procedure.

Development's four CSV exports are stored privately under `../private/source-data/2026-11-10-live-pricing/`. Development pricing configuration was refreshed from those exports after a full private database backup. Extra development-only event types were retained to preserve existing event references. No production events, users, entries or payments were imported. Checksums of events, event pricing rows, bookings, booking items and finance transactions matched before and after refresh/migration.

## Verification

```bash
php scripts/test_master_ride_pricing.php --render-fixture
node scripts/tests/master_ride_pricing.cjs
```

Database tests use synthetic data in connection-local temporary tables that shadow application tables. No persistent application data, emails or Stripe operations are involved. The browser test uses the generated synthetic scheme form and actual draft/locked event-pricing view fragments. Also verify the signed-in master editor and event editor in the destination environment, especially booked-event price edits, new distances, withdrawal/re-enabling and unchanged historical booking totals. The attendee additions suite also tests flexible ride/ticket pricing and transaction rollback.
