# Ticket-specific attendee menus

Development implementation: 7 December 2026.

## Configuration

For an event with the **Attendees** form profile, edit the existing **Entry Form**
section in Admin → Events → Edit. Add/enable the required attendee-scope menu
components using the existing form builder. Each attendee component now offers:

- **Show this menu for all ticket types** (default, preserving existing events).
- With that unchecked, check one or more ticket types that should see the menu.
- No checked tickets deliberately hides that component for every ticket.

Ticket choices are drawn from the event's enabled pricing rows. Use distinct,
stable ticket codes, such as `ADULT` and `CHILD`. If a code is blank, the ticket
name is its key; names must then be distinct and remain stable. Links use these
keys rather than database row IDs, so pricing-row replacement and event copying
preserve the association. Renaming a key requires reselecting it in the menus.
Missing/ambiguous restricted ticket references are rejected on admin Save.
Booking-scope components remain shared across the booking.

Existing enabled attendee menus that were implicitly included by the attendee
list are brought into the editor, keeping their default all-ticket behaviour.
Ticket restrictions are stored in the event's existing `entry_form` JSON as
`ticket_keys` on component blocks: absent/null means all, an empty array means
none, and a non-empty array limits applicability. No database migration, new
column, price update or external dependency is required.

## Entry and saved data

Each attendee selects a ticket and sees only the applicable menus. Switching
that ticket clears and disables the previous hidden choices. Shared menus stay
available. Hidden values are also ignored on the server, including forged POST
values, and cannot add charges. Applicable required choices, unknown option IDs,
foreign-component options and multiple values for a single-choice menu are
validated server-side. Ticket/option labels and prices come from server data.

One basket item can contain mixed tickets, each with its own ticket, base price,
selected option label/note/adjustment snapshots, applicable component snapshots,
and attendee total. Money is summed in integer pennies. Booking-level extras are
added once. Adding/removing attendees renumbers all input names to prevent
later additions from overwriting an earlier attendee.

The basket, checkout, on-screen confirmation and confirmation email display the
saved per-attendee ticket, price, menu and total. The attendee organiser report
and its print view show saved ticket prices, attendee totals and menu choices.
Existing bookings are never recomputed from current configuration; older saved
attendees without price/total fields retain their original names/tickets/menus,
without invented zero prices. Ride forms ignore ticket rules and retain their
existing entry controller.

## AGM and Awards Dinner 2027 on staging

The event data is on staging, not development. No staging data has been copied,
changed or guessed during implementation. After deployment, configure that event
through its existing admin editor:

1. Check the attendee form profile and current ticket pricing. Retain **Adult
   Awards Dinner (£25)**. Give adult and child rows unique stable codes where
   configuring future ticket prices.
2. Enable the adult Starter/Main/Dessert components as appropriate, set their
   existing required flags and option lists, and restrict each to the adult
   ticket. Shared choices can retain the all-ticket default.
3. **The Child’s Dinner price is confirmed as £11.90.** If the event already has
   a booking, its future catalogue remains editable. You can also use **Add a new ticket**
   below the main event editor: code `CHILD`, name `Child's Dinner`, price `11.90`.
   Click **Add ticket**, then assign the child menu in Entry Form and save normally.
   Configure while attendee entries are not being accepted, so the new ticket
   is not offered before its menu is ready. Existing bookings retain their saved ticket prices and menus.
   Child menu details and any age rule remain to be supplied; this feature does
   not invent them or implement an age limit.
4. Save and reopen the editor to check the persisted ticket restrictions. Then
   preview ticket switching and a mixed-attendee booking with agreed test data.

Existing event pricing locks still apply to all existing rows. The separate
Add ticket action is insert-only for attendee events, with no price edits,
row deletion, availability changes or template replacement of old tickets. Do not bypass them or edit source on
staging. If a reusable correction is needed, make/test/commit it on development
and pull the correction into staging.

## Deployment

1. Commit on development, then push the reviewed commit to the shared repository
   before attempting a staging pull. This task requests a commit and deployment
   instructions; it does not itself deploy or configure staging.
2. Back up the staging database and source checkout using the normal
   [deployment workflow](DEPLOYMENT.md). In particular retain the event's
   `entry_form` configuration and existing booking snapshots.
3. On staging, use `git pull --ff-only`. No SQL/data migration or upload directory
   is needed. Deploy all changed PHP/templates and both new browser assets,
   together with `attendee_booking.php` and `views/admin_add_attendee_ticket.php`. New served files must be readable by
   PHP/Apache (normally mode 664). Browser asset URLs include file versions.
4. Configure the dinner through Admin as above. Do not overwrite staging data
   with development fixtures. The child details remain pending until supplied.
5. Verify an adult-only booking, child-only booking when its real data is ready,
   and a mixed booking: only the correct menus show; totals match; switching
   tickets drops hidden selections; required applicable choices block submission;
   basket, confirmation and organiser report preserve the right details. Check
   an older saved booking and a normal ride entry too. Use the established test
   payment process if checking confirmation; do not send real orders merely to
   test this feature.

Rollback: close attendee entries before reverting to source that does not enforce
these restrictions. Preserve database backups/booking snapshots and the event's
JSON configuration. No schema rollback is needed. Do not continue selling mixed
menus with an old version that ignores ticket applicability.

## Verification

```
php scripts/tests/attendee_ticket_menus.php /tmp/<private-fixture-directory>
node scripts/tests/attendee_ticket_menus.cjs /tmp/<same-directory>
```

The PHP checks use synthetic ticket/menu data, an in-memory SQLite report fixture,
the real attendee POST controller with a session-only basket and rendered (not
sent) confirmation email. They cover mixed prices, required/invalid choices,
forged hidden choices, snapshots, legacy compatibility, normalized/copied form
JSON, stable keys, admin validation and the actual organiser report.

The browser checks cover desktop/mobile menus, required choices, ticket switching,
correct totals, unique add/remove indices and admin ticket configuration. The
£10 child ticket used by these fixtures is strictly test data, not the AGM price.
No real entries, purchases, emails or staging updates are made.

The existing ride/contact temporary-table regression also passed. The first
attempt encountered the older reset fixture's fail-closed guard for the unrelated,
uncommitted `award_applications.user_id` table on development. It was rerun from
an isolated `/tmp` copy with only that connection-local shadow table isolated;
no persistent table or reset policy was changed. The Awards application work is
excluded from this feature's commit.


## Insert-only tickets on locked attendee events

The dedicated `add_attendee_ticket` POST action uses the existing admin/CSRF and
editor event-ID guards. `addEventAttendeeTicket()` sets up schema before its
transaction, locks the event, checks its persisted attendee profile, then checks
all current ticket names/codes for duplicates. It appends a new auto-ID row and
updates only the event’s legacy fallback list, preserving its existing entries.
It never updates/deletes existing pricing rows or booking records. The append and
legacy update commit together; a failure rolls both back. The main pricing editor now also supports future price changes and withdrawals
after bookings; see MASTER_RIDE_PRICING.md. Saved bookings remain unchanged.

The add form is separate from Save event and from the main pricing fieldset.
A new ticket is saved first, then becomes available in menu applicability controls
on reload. Duplicate submissions are rejected by name/code after taking the same
event lock. A legacy-only event with fallback prices but no canonical pricing
rows is rejected rather than hiding those historic tickets.

Additional regression checks:

```
php scripts/tests/attendee_ticket_additions.php /tmp/<private-fixture-directory>
node scripts/tests/attendee_ticket_additions.cjs /tmp/<same-directory>
php scripts/test_master_ride_pricing.php
```

Tests use connection-local temporary tables: a booked event, an open event, the
£11.90 ticket, unchanged original IDs/full rows and booking snapshots, duplicate
and forged-edit rejection, rollback, legacy fallback preservation and flexible ride pricing.
No staging data or real prices are changed by the tests.

## Per-attendee dietary requirements — 8 December 2026

Every attendee in an Attendees-profile event now has an optional Dietary
requirements textarea, prompting “Please note any special dietary requirements.”
It shares the Bootstrap row used by menu components: after two courses it fills
the third desktop column; after three it wraps below; mobile stacks all fields.
The note stays available and retains its value when the attendee's ticket changes.
Add/remove operations renumber both names and associated label/error IDs.

The server accepts plain text up to 1,000 characters per attendee, rejects arrays
and oversized notes with an associated field warning/red border, and retains
submitted text on a failed booking. Notes are saved in each attendee's metadata
as `dietary_requirements`; they do not change prices or menu validation. Existing
saved attendees without that key retain their previous display.

Shared saved-attendee summaries include nonempty notes, escaped as text, through
the basket, checkout, purchase details, confirmation and email. The organiser
report and print view use those same saved details, so their dynamic columns
include Dietary requirements alongside the menu choices. No database migration,
new configuration, upload storage or email send is required.

Development verification:

```bash
mkdir -p /tmp/ildra-dietary-fixtures
php scripts/tests/attendee_ticket_menus.php /tmp/ildra-dietary-fixtures
node scripts/tests/attendee_dietary.cjs /tmp/ildra-dietary-fixtures
```

The PHP fixtures check exact per-person values, optional/invalid/1,000-character
notes, unchanged totals, escaped summaries, actual POST-to-basket metadata,
failed-submit redisplay, confirmation email and saved organiser-report output.
The browser checks desktop two/three-course layouts, mobile stacking, ticket
changes, add/remove numbering, labels and unchanged totals. Existing attendee
ticket regression checks and syntax/whitespace checks pass. Tests created no real
bookings and sent no emails. Staging was not deployed or modified by this change;
follow DEPLOYMENT.md and the development-first source workflow before rollout.

## Attendee choice and quantity reports — 8 December 2026

Admin → Events → Entries shows **Attendee Reports** for attendee-profile events
only. Ride events keep their existing organiser/rider reports. The attendee
report endpoint retains its existing admin and event-organiser access checks.

Two tabs are available:

- **Attendee choices:** an alphabetical named list with ticket, booking reference,
  one column per saved choice group and dietary notes. The admin screen also
  retains booking contact and saved ticket/attendee amounts. Printed attendee
  lists omit these internal contact/price columns, making them suitable for
  handing out at an event or to a venue.
- **Choice totals:** total attendees by ticket and a table of choice group,
  selected option and quantity. Multi-select components count each selected
  option separately, rather than counting a comma-separated combination as one
  option. Dietary prose is a separate named requirements list, not an option
  quantity. This wording also suits non-food choices such as workshop sessions.

**Print this report** opens the selected report. **Print both reports** produces
choice totals followed by the named list, with a page break between reports.
Print / Save PDF uses the browser printer dialog. Long reports can span multiple
pages, with repeated table headers. Print views use landscape A4 styling.

Reports use saved booking metadata and exclude withdrawn booking items and
other events; they never recalculate previous choices from the current menu.
Old attendee snapshots without prices, choices or dietary notes remain readable.
There is no database migration or new event configuration.

Validation:

```bash
mkdir -p /tmp/ildra-report-fixtures
php scripts/tests/attendee_reports.php /tmp/ildra-report-fixtures
node scripts/tests/attendee_reports.cjs /tmp/ildra-report-fixtures
```

SQLite fixtures and actual controller/partials verify mixed tickets, individual
option counts, legacy attendees, named/quantity/combined print modes, escaped
notes, excluded withdrawals/other events, empty lists and omitted internal print
columns. Browser checks pass report navigation, desktop/mobile containment and
print rendering. The combined short fixture PDF contains two page objects.
Existing attendee menu/controller/email/report tests, syntax and whitespace
checks pass. No real bookings or staging records were changed. Deploy tested
source from development before this appears on the staging AGM/dinner event.
