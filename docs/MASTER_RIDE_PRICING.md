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

## Event snapshots and locks

Applying a scheme creates independent event pricing rows. Master or scheme edits never automatically update existing events, including drafts. The event editor permits enabling/removing existing classes before opening, but ride names, prices and eligibility are read-only; use **Apply Template**, then **Save**, to obtain current master rates. Server-side validation resolves applied templates against current master records, and preserves historical snapshot fields on ordinary edits rather than trusting posted prices. A members-only class selection is valid; an event does not need a non-member price row. Price replacement checks the event lock inside its database transaction, and a mismatched editor/posted event ID is rejected.

Pricing is protected while entries are currently open on a published event (for either members or non-members, including a valid late-entry window), or whenever any booking item has been received. Withdrawn/cancelled entries count too. The usual one-month-before-event opening and one-week-before-event closing fallbacks apply when dates are absent. Capacity limits and purchasing maintenance do not unlock an otherwise open event.

An event with no recorded entries becomes editable when it is no longer open: save both opening dates in the future, close all normal/late entry windows, or return it to Draft, then reload before reapplying the scheme. Date/status changes never update prices automatically. Events with recorded entries remain protected regardless of later dates/status. Protected event pricing rows, class availability and event type cannot be changed; ordinary edits preserve price row IDs and legacy class snapshots. The rule applies to non-ride events too. Attendee events have a dedicated insert-only **Add a new ticket** action: it can append a genuinely new ticket after bookings exist, without modifying any existing pricing row or booking snapshot. Existing row prices/IDs/availability and template replacement remain locked; rides receive no such exception. See [ticket menu configuration](TICKET_MENU_COMPONENTS.md). The late-entry fee remains editable independently of this lock, including while entries are open or recorded entries exist.

The former permanent `event_pricing_locks` records are ignored. No new lock records are written, and existing installations need no data cleanup or migration to adopt this revised rule. The table remains for compatibility with the earlier schema.

Save rate changes before publishing an event whose opening time has already passed. The editor rejects combining changed rates with immediate opening on an existing event; save as a draft (or with a future opening time), then publish. This avoids publishing one set of rates and attempting to replace it after entries have opened.

Copying a ride into a new draft resolves its classes to current master rates and eligibility. If a historic class cannot be matched uniquely, copying stops with an explanation instead of silently carrying forward an obsolete rate; create the new event from a current scheme. Copying does not alter the source event. Non-ride copying retains its existing behaviour.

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

Database tests use synthetic data in connection-local temporary tables that shadow application tables. No persistent application data, emails or Stripe operations are involved. The browser test uses the generated synthetic scheme form and actual draft/locked event-pricing view fragments. Also verify the signed-in master editor and event editor in the destination environment, especially a pre-opening reapply and an open event's read-only rates. Also check rescheduling an unused test event, late-entry windows, and protection after a withdrawn entry.
