# Dynamic Event Entry Forms

## Pricing policy update — 7 December 2026

Event prices, distances, eligibility and availability can now change after opening
or bookings. Existing row IDs are retained; withdrawn rows remain for history.
Saved basket/booking metadata and prices are unchanged. This supersedes earlier
pricing-lock statements below. See [current pricing policy](../MASTER_RIDE_PRICING.md).


## Rider selection update — 26 November 2026

The ride form now supports Another Person at the bottom of Rider selection.
It starts with email, reuses/automatically links existing riders (without owner
approval) or collects all required details for a new owned Person. The entry
form stays loaded and selects the resulting rider. Existing minimal shared-data
visibility and server price/eligibility checks are retained. See
[the implementation and checks](../WORKFLOW.md#32-email-first-riders-added-from-event-entry).
Horse selection now lists eligible own horses, linked horses, a divider,
Not Registered, another divider, and other eligible horses. Selecting another horse automatically remembers its
canonical record on the signed-in account. Ordinary non-members use the system
Not Registered horse; members and verified externally recognised riders select
a horse with a valid logbook or equivalent approved recognition. See
[horse selection and linking](../WORKFLOW.md#34-event-horse-selection-and-automatic-links).

A rider can enter an event only once: existing saved/current-basket entries
make that rider disabled and labelled `(already entered)`. Server submissions
also enforce this rule, with the message “This rider is already entered for this
event.” Horse reuse remains advisory. See [the revised duplicate rule](../WORKFLOW.md#41-restore-one-rider-entry-per-event--26-november-2026).

## Purpose

Extend the current ride-oriented event entry form into a reusable, data-driven
form system for rides, dinners, training courses, First Aid events, and future
event types, without making routine event setup difficult for administrators.

## Current behaviour and constraints

- `event_types` currently provides broad categories such as Ride, Awards and
  Training. There is no Event Type management screen yet.
- Ride pricing schemes now select shared master classes and rates. Non-ride schemes
  retain independent pricing rows. See [Master ride pricing](../MASTER_RIDE_PRICING.md).
  Each scheme applies to Event Types, with one default scheme per type.
- Events store price snapshots. Existing events never update automatically when
  master rates change; a pre-opening event needs an explicit template reapply.
  Pricing is protected while entries are currently open (including late entries),
  or after any recorded entry. Closed events without entries can reapply current
  rates after correcting their schedule/status; former permanent locks are ignored.
- Entry Components are reusable form items that can be enabled for an event.
  They can be limited to particular Event Types.
- The public entry page is still fundamentally ride-shaped: rider, horse and
  class selection are currently built into the page outside the configurable
  component list. Removing a Horse-related component does **not** remove the
  horse selection for members and externally recognised riders; ordinary
  non-members now use Not Registered automatically.
- There is an existing event-copy flow. This should remain the fastest way to
  create repeat events once an event has been configured correctly.

## Choice groups implemented in this development work

Entry Components now support two input kinds:

- `choice_single`: choose one option (radio buttons)
- `choice_multiple`: choose one or more options (checkboxes)

Each reusable option has:

- label
- optional note, such as allergens or other menu detail
- optional price adjustment
- display order

A zero price adjustment is deliberately not displayed to entrants. Non-zero
adjustments are included in the visible form total and are stored with the
booking as a snapshot of the selected option label, note and price.

The schema is created by `ensureEntryComponentsTables()` and is also recorded
in `migrations/2026-09-10-entry-component-options.sql`.

Example dinner setup:

- Component: Starter (`choice_single`, required)
- Component: Main course (`choice_single`, required)
- Component: Dessert (`choice_single`, required)

These components may be reused on events where the same menu applies. A new
component is currently the way to use a materially different menu.

## Agreed design direction

Do not build a separate hard-coded form for every Event Type. Instead, use a
shared entry-form engine with an Event-Type **form profile** and reusable
blocks.

### Scope of form blocks

| Scope | Examples |
| --- | --- |
| Booking-level | booking contact, parking, table request |
| Per-attendee | ticket type, lunch, starter, main, dessert |
| Ride-specific | rider, horse, ride class |

The crucial new reusable block is an **Attendee list**. It lets a single
booking/basket item contain two or more attendees, each with separate choices.
This is required for a dinner booking for a partner or a course booking for
multiple people. A quantity input alone is insufficient because it cannot
capture separate menu selections.

Pricing should be composed as:

`base attendee/event price + required add-ons + selected option adjustments`

Ride pricing rows remain appropriate for a ride's mutually exclusive class.
They should not be used to model independent menu choices. Choice groups are
the appropriate mechanism for that.

## Proposed layers

1. **Event Type**: broad behaviour and default entry-form profile.
   Examples: Ride, Dinner, Training, First Aid.
2. **Event Template**: reusable setup within an Event Type.
   Examples: Annual Dinner, First Aid with Lunch, Standard Ride, Winter Ride.
3. **Event**: the dated occurrence. It inherits a copied setup from its
   selected template, then allows event-specific changes.

The normal New Event workflow should remain short:

1. Choose Event Type.
2. Choose a compatible Event Template, or start from the type default.
3. Enter title, date and venue.
4. Save.

Advanced configuration (pricing rows, form layout, components and attendee
rules) should be collapsed behind an explicit “Customise event setup” action.

## Suggested profiles

### Ride

- rider selection/details
- horse selection/details
- ride class/pricing row
- booking contact
- ride-specific components

### Dinner

- booking contact
- repeatable attendee list
- per-attendee ticket type/base price
- per-attendee Starter, Main and Dessert choice groups
- optional booking-level extras

### Training / First Aid

- booking contact
- one or more named attendees
- per-attendee attendance fee/ticket type
- optional flat-fee lunch or per-attendee lunch choice group

## Implementation sequence when work resumes

1. Add an Event Type admin screen and persist an entry-form profile/default.
2. Move existing hard-coded ride fields into reusable profile blocks, while
   preserving Ride behaviour exactly.
3. Add the attendee-list block and booking metadata structure for attendee
   records and per-attendee price snapshots.
4. Build the Dinner profile and validate the whole booking/basket/confirmation
   path.
5. Add Event Templates that copy profile, form layout, components and pricing
   setup into a new event.
6. Keep and improve event copying as the quick path for recurring events.

## Important validation and data rules

- Validate required fields and selection limits server-side; browser controls
  are only a convenience.
- Store labels, notes and prices selected at booking time so historical
  bookings remain accurate after a menu/template changes.
- Keep template changes from modifying already-created events or bookings.
- Distinguish booking-level and attendee-level components explicitly.
- Do not expose horse/rider/class blocks for a non-ride profile.


## Required entry text fields — 3 December 2026

The ride entry form now requires contact phone and postcode alongside email and
emergency contact details. Postcode uses the shared uppercase formatter and is
normalised again on the server, then retained as `contact_postcode` in entry
metadata. Available owned-rider postcode values prefill through the existing
contact mechanism; shared rider privacy remains unchanged. Postcode is used for
the entry and does not silently update the rider's profile.

Text and textarea component responses are mandatory in browser and server
validation. Component validation failures prevent basket creation. Accompanying
adult remains conditional on junior entry; optional paid selections retain their
existing opt-in behaviour. No schema migration is required.

Verification uses the existing contact PHP/Chromium fixtures with temporary
shadow tables, required-contact omissions, blank text/textarea responses,
complete-entry acceptance and uppercase postcode storage/input. The horse fixture
now derives its logbook year from the event date so December tests also work
when the event falls in January. No real entries or emails are created.

## Riders without their own email — 3 December 2026

Another Person starts with an empty, optional email. Leaving it blank or entering
the signed-in account's email opens the new rider details rather than selecting
the account holder. The new Person belongs to that account and retains either
an empty email or the supplied shared contact email. Required identity/contact
fields, junior date-of-birth validation and default-off email preferences remain.
Retries reuse an active owned Person with the same names and DOB; a different
child is not merged just because they share a contact email. Other emails retain
the existing-record lookup and sharing guards. Blank emails never look up or
link records from another account. Main entry contact email is still mandatory.

Verification: temporary-table tests cover both email options, separate siblings,
retry reuse, required details and existing lookup/privacy guards. Browser fixtures
cover the initially empty optional field, progressing without an email, validation
and rider selection without losing entry details across desktop/mobile sizes.

## Hide automatic horse selection — 3 December 2026

When the selected rider has no horse choice and automatically uses Not
Registered, the horse selection column is hidden. The underlying select still
sets the canonical horse ID/name through its existing change handler, and the
server retains its existing Not Registered enforcement. Selecting a rider who
can choose a horse restores the section. Member switch controls remain available
so turning registered-horse selection off can still be reversed.

Verification: temporary-table entry tests and desktop/mobile browser fixtures
cover hidden selection, retained placeholder ID/name and restored horse choice.

## Restore member horse dropdown — 3 December 2026

This supersedes the member switch described above. The toggle and its hidden
mode field are removed. Members choose directly from Not Registered, a divider,
their eligible owned/linked horses together in alphabetical order, another
divider, and other horses alphabetically. For members, other horses must have a
current logbook covering the ride year; recognition-only other horses are not
listed. Existing eligibility for the My horses group remains pending any further
instruction. Selecting another horse retains automatic linking and moves it into
the alphabetical My horses group. Nonmember automatic Not Registered hiding
remains. Server handling accepts the canonical placeholder directly and still
enforces the existing competitive-class horse qualification rules.

Temporary-table POST tests and desktop/mobile browser checks cover direct
placeholder selection, group order, alphabetical sorting, omitted recognition-only
other horses, automatic linking, removed toggle and nonmember visibility.

## Fully hide automatic horse fields — 3 December 2026

Automatic Not Registered now hides the horse input, enclosing label/help/error
content and Horse summary row with both `hidden` and Bootstrap `d-none`. These
start hidden in HTML and appear only when the selected rider can choose a horse.
The automatic select stays enabled but hidden, with its required flag cleared;
canonical hidden horse ID/name and server enforcement still retain Not Registered.
Switching to an eligible rider restores the selector and summary. Desktop/mobile
fixtures verify each hidden element, retained values and restoration; isolated
POST tests retain the existing entry and qualification checks.

## Resolve rider and horse selections on submission — 3 December 2026

A reproduced entry rejection occurred when the rider select had a value but its
JavaScript-maintained hidden ID was empty. The controller now resolves IDs from
the submitted rider/horse selects, with hidden IDs as a compatibility fallback
when the selects are absent. Canonical rider access and horse eligibility checks
still apply. Riders without a horse choice always receive the existing active
Not Registered horse (ID 1) on the server, regardless of missing submitted horse
values. The horse script URL includes its file modification version to avoid
cached toggle-era code running against the new form markup.

A temporary-table regression reproduces the original failure and now accepts
that same selected-rider/automatic-horse submission with the canonical IDs.
Desktop/mobile fixtures verify hidden fields, script loading and entry submission
without real bookings, emails or cancellations.

## Insurance consent submission correction — 3 December 2026

Required no-cost checkbox components post acceptance in `component[id]`. The
server previously checked `component_select[id]` for product-type components,
rejecting checked insurance configured as a free product. Required consent now
reads the same acceptance field for both products and questions. Unchecked
consent remains mandatory; paid add-on selection and pricing are unchanged.
Accepted consent is retained in entry component metadata without adding a fee.

A temporary-table regression reproduced the checked-checkbox rejection before
this correction. Server checks now cover unchecked rejection, checked acceptance,
metadata retention and no extra charge. Desktop/mobile fixtures also check
unchecked blocking and checked submission. No real entry or email is created.

## Simplified Another Person popup — 7 December 2026

Another Person now collects optional email, first name, surname, Junior/Senior
and date of birth (required for juniors). Phone, address, postcode and emergency
contact fields are removed from this popup. The entry creation endpoint accepts
omitted contact fields as blank; age validation, email matching and account
ownership remain unchanged. The main ride entry still requires contact email,
phone, postcode and emergency contact details. Address remains blank unless
completed elsewhere. The existing save-to-profile prompt covers missing phone
and emergency contacts; it does not save entry postcode to People.

Verification: temporary-table fixtures cover minimal rider creation with omitted
contact details, blank email storage and junior DOB validation. Intercepted
browser fixtures cover desktop/mobile popup fields, errors, selection refresh
and retained entry values. No real people or entries are created by these checks.

## Address lookup and entry address — 7 December 2026

Ride entry now requires and retains an address with postcode. Ideal Postcodes
autocomplete supplies free suggestions while typing; deliberate selection resolves
the chosen address. Complete saved addresses are reused
without an API call. The existing profile-save consent prompt now fills missing
Person address/postcode as well as phone/emergency contacts. This supersedes the
earlier entry-postcode-only behaviour. My Account Add/Edit Person uses the same
lookup UI. See [IDEAL_POSTCODES.md](../IDEAL_POSTCODES.md) for configuration,
credit safeguards and verification.

Address/profile prompt correction — 7 December 2026: address and postcode are
listed and saved together when either is missing or an owned rider’s address
pair changes. Other existing contact fields are retained. Complete private
addresses on linked riders remain protected. Temporary-table and desktop/mobile
regressions cover postcode-only gaps, existing address changes and consent.

## Ticket-specific attendee menus — 7 December 2026

Attendee menu components can now apply to all tickets or selected ticket types in
Admin → Events → Entry Form. Event JSON stores stable ticket keys; no schema
migration is needed. Front-end and server filtering discard hidden choices,
validate applicable menu selections and retain each attendee's ticket/price/menu
snapshot. Mixed bookings display saved attendee details through basket,
confirmation/email and the organiser report. Existing bookings and ride entry
remain unchanged. See [Ticket menu configuration and deployment](../TICKET_MENU_COMPONENTS.md).
The AGM/Awards Dinner 2027 data remains on staging; child price/menu/age details
are not inferred from development test fixtures.

## Optional dietary notes per attendee — 8 December 2026

Attendee forms now append a Dietary requirements textarea to each attendee's
menu grid, using the third desktop column beside two courses and wrapping after
three. Notes (maximum 1,000 characters) remain attached to that attendee across
ticket changes and add/remove operations. They persist in existing booking
metadata, are validated without affecting totals, and display in saved summaries,
confirmation/email and organiser reports. See TICKET_MENU_COMPONENTS.md for
implementation, verification and deployment scope. No schema change or staging
data operation was performed.

## Choice totals and named attendee reports — 8 December 2026

Attendee-profile event Entries now links to Attendee Reports with separate named
choices and option-quantity tabs, individual print views and a combined print
view starting each report on a new page. Quantities count individual saved
options, including multiple selections, rather than option combinations. Dietary
requirements remain a separate named list. Existing event/organiser permissions,
withdrawal exclusions and saved-history behaviour remain. No schema change is
required; see TICKET_MENU_COMPONENTS.md for the interface and fixture checks.
