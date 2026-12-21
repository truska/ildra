# Server Workflow Standard

This file is the master setup standard for new sites and workspaces on this server.

The goal is simple:

- every site should open the same way
- every workspace should have the same structure
- Codex and terminal tools should work without repeated sandbox workarounds
- dev and live paths should be easy to understand

## 1. Preferred Directory Layout

For each site, keep the same shape:

- `.../web` for the site code
- `.../private` for private config and secrets
- `.../log` for logs

If a VS Code workspace file is used, it should include:

- `web`
- `../private`
- `../log`

Example:

```json
{
  "folders": [
    { "name": "web", "path": "." },
    { "name": "private", "path": "../private" },
    { "name": "log", "path": "../log" }
  ]
}
```

## 2. Git Standard

Every dev site must have a normal readable `.git` directory inside the site root.

Required:

- `.git` must exist in `web/.git`
- it should be a normal Git directory or a valid worktree pointer
- the Codex workspace path must be the real dev checkout, not an awkward indirection

Avoid:

- hidden symlink chains
- mixed live/dev worktrees with unusual ownership
- setups where `.git` is readable only outside the normal dev path

## 3. Permissions Standard

The most important consistency rule:

- the site root must be readable enough for dev tools to inspect `.git`

Recommended:

- site root directory: `750`
- `.git` directory: `755`
- normal files: `644`
- executable scripts only where needed: `755`

In practice:

- owner should be the site user
- group should be the shared site group
- Codex/sandbox-safe tooling must be able to traverse and read the repo metadata

Avoid using a site root permission like `710` when the workspace is expected to be used by tooling. That is what causes the repeated `.git` sandbox failures.

## 4. Ownership Standard

Use one clear ownership model per site.

Preferred:

- site files owned by the site user and site group
- avoid mixing `root`, `webX`, and other owners inside the working tree unless there is a specific reason

If ownership is mixed, tools behave unpredictably and setup drifts over time.

## 5. Config Standard

Each installation defines its database once in `../private/config.php`, outside
Git and the web root. Every website, webhook, cron, migration and database-backed
test entry point uses `loadAppConfig()` from `app_config.php`. Missing, unreadable
or invalid private configuration fails closed; there is no public-root fallback
and connection failures never select another database.

Do not select database credentials using HTTP hostnames, request headers or
`PHP_SAPI`. CLI and web requests must use the same database settings on a given
installation. Development and live each keep their own private credentials.
`config.example.php` contains one credential-free database template. An untracked
root `config.php` may remain as a compatibility shim to the private file, with no
credentials of its own. Do not copy private configurations between environments.

## 6. Workspace Standard

Each site should include one workspace file named after the dev domain, for example:

- `dev-example.witecanvas.com.code-workspace`

It should:

- open `web`, `private`, and `log`
- set a clear window title
- optionally set colour customisations for environment clarity

## 7. New Site Checklist

When setting up a new site:

1. Create the standard folder structure:
   `web`, `private`, `log`
2. Create or clone a proper Git working copy into `web`
3. Set ownership consistently
4. Set directory permissions so the workspace root is readable by dev tooling
5. Add the `.code-workspace` file
6. Add `config.example.php`
7. Confirm these commands work without escalation:
   `pwd`
   `ls`
   `rg --files`
   `git status`
   `php -l somefile.php`
8. Only after that, start coding work

## 8. Existing Site Repair Checklist

If a site behaves differently from the others, check these first:

- is `web/.git` present and readable?
- is `web` permission too restrictive?
- is ownership mixed across the repo?
- is the Codex workspace pointing at the real dev copy?
- does `pwd` fail inside sandbox before code is even touched?

If yes, fix the environment first.

## 9. Rule Going Forward

No new site should be considered "ready" until the basic read-only tool checks pass inside the normal sandboxed workspace.

That is the acceptance test for a correct setup.

## 10. Admin tab ordering

Append new admin tabs to the end of the existing tab list unless the user explicitly requests another position. Preserve the order of established tabs.


### Shared Admin tab appearance

Use `class="nav nav-tabs admin-tabs"` on Admin tab lists, including tabs within
an existing section. The shared rules in `admin/_bootstrap.php` provide solid
green/white active tabs, muted green-grey inactive tabs, dark hover styling and
visible keyboard focus. Reuse these rules instead of Bootstrap's default blue
link text or page-specific tab colours. Mark the active link with
`aria-current="page"` and give each tab navigation a descriptive `aria-label`.
Keep record-count badges where counts are meaningful, including zero; the shared
active-tab style gives the badge a contrasting white background. Existing tab
order should be preserved unless the user requests a change.

## 11. Shared back navigation above content panels

Use `render_back_navigation($url, $label, $ariaLabel)` from `helpers.php`
above the content panel, inside the page container. For example:

```php
<?php echo render_back_navigation($navItemEventsUrl, 'Back to Events', 'Event navigation'); ?>
```

For pages needing only Back navigation, load `views/back_navigation_styles.php`.
The public `views/header_styles.php` also includes this same file. Its
`page-back-navigation` and `page-back-link` classes own the right alignment,
spacing, grey button, back chevrons and hover/focus appearance. Reuse this
helper when applying the same navigation to other pages; change the destination
and labels rather than copying markup or adding page-specific styling.

Campaign/email pages share `admin/campaign_navigation.php` for their tab bar
and contextual Back destinations. Top-level tabs do not add a sibling Back
button; editors/details return to their parent or accepted source view. See
`EMAIL_DELIVERY.md` for scope and offline navigation/browser checks.

## 12. Admin date displays

Use `admin_display_date()` for admin list dates (`DD/MM/YYYY`) and
`admin_display_datetime()` for timestamps (`DD/MM/YYYY HH:mm:ss GMT/BST`).
These shared helpers live in `helpers.php`. Datetimes without an explicit
timezone follow the application's Europe/London database convention; Unix
timestamps and values with UTC/offset information are converted to UK time,
including daylight-saving changes. Date-only values retain their calendar date.

Keep ISO values in database storage, native date/datetime inputs, date filter
values and chronological sort keys. Format dropdown labels and visible table
cells rather than changing the underlying values.

## 13. Event archiving and hiding

The Archive action in Events requires the exact confirmation text `DELETE`.
The existing `events.delete` permission controls archiving and restoring.
`events.archive_state` is separate from the publication status:

- `active`: normal event lists.
- `archived`: no booking items, rider notes or linked news/report records;
  retained under Admin → Archives → Events for later deletion work.
- `hidden`: related records exist, including withdrawn entries and draft
  notes/reports; retained under Events → Hidden with Restore As Draft only.

Archiving never deletes related records. Both archive states set the event
publication status to draft. Restore clears the archive state and keeps the
event as a draft, with its related records intact. Public event lists and
linked event/notes/report pages exclude archived or hidden parents.
Permanent event purge is not enabled by this change.

The additive column is set up automatically by the shared event helpers;
`migrations/2026-11-13-event-archives.sql` provides the equivalent SQL.
Schema setup must finish before the archive transaction begins.

Verification: `php scripts/tests/event_archives.php` checks isolated archive
routing and restoration; `node scripts/tests/archives_confirmation.cjs --events`
checks the typed modal confirmation using a browser fixture.

## 14. Venue archiving and hiding

Venues has Current and Hidden tabs. Archive requires typing exactly
`DELETE`. Any event referencing `venues.id` through `events.venue_id`
(including past, draft, hidden and archived events) routes the venue to
Hidden; an unlinked venue routes to Admin → Archives → Venues. Images and
existing event links are retained.

Hidden venues offer Restore As Draft only. Restoring either lifecycle state
sets `archive_state=active` and `is_draft=1`; Current shows a Draft badge.
Reviewing and saving the venue clears the draft flag. New event selectors
exclude hidden, archived and draft venues, while the event editor retains
its existing venue selection to preserve established links. Existing events
continue to display their venue details.

The additive fields are set up by the venue helpers; equivalent SQL is in
`migrations/2026-11-13-venue-archives.sql`. Permanent venue purge remains
future work. Verification: `php scripts/tests/venue_archives.php` and
`node scripts/tests/archives_confirmation.cjs --venues`.

Client sign-off is pending for the page, announcement, event and venue
archive/delete flows. Pause further lifecycle changes until that review.
Venue Current/Hidden tab badges show totals before table filters.

## 15. Entry Hub availability

Admin → Settings → Global → Entry Hub controls the shared-link entry view.
The entry_hub_enabled setting defaults to 0. Both entry_hub.php (code links)
and booking_entry.php (legacy numeric redirects) return a generic 404 before
entry lookup while disabled, for all visitors including administrators.
Bookings hides View Details and does not generate hub GUIDs while disabled.

Enabling the setting restores the existing link-based access, including
contact information; it does not add owner authentication to the hub.
Disabled responses carry no-store/private cache and noindex headers.
Verification: python3 scripts/tests/entry_hub_access.py exercises both
endpoint guards with synthetic settings and no database or customer data.

## 16. Announcement Close behaviour

Close dismisses normal, Super and automatic event announcements for the
current browser tab session using sessionStorage. It survives navigation and
reloads, including Force Show notices, and is separate from Allow Hide.
Super announcement Escape uses the same Close behaviour. Normal notices
retain Collapse as a separate action and now also provide Close; automatic
event notices also provide Close.

Session dismissal is keyed to the individual announcement token, so a new
or revised notice can appear. Hide for N days continues to use localStorage,
the configured duration and existing cross-tab synchronisation. No days-based
preference is created by Close. A fresh tab session can show the notice again.

Verification: node scripts/tests/announcement_hiding.cjs and
php scripts/test_announcements.php.

## 17. Menu editor and admin placeholders

Menu uses separate full-width list and create/edit views. Back, Cancel and
successful saves preserve list filters. Storage Folders remains a technical
utility with its existing side-by-side layout by agreement.

Live Email Settings starts under Tech when first created, but subsequent
Parent section changes in Menu persist; setup no longer moves it back.
Its endpoint's existing Superadmin/Developer access restriction remains.

Admin placeholders match public forms: lighter text, invisible while focused,
and visible again when the empty field loses focus. Saved values are retained.

The account migration plan in docs/plans records the agreed three-column
Event-Pal export and wider proposed guided setup. The six-row development
import trial completed on 17 November 2026, followed by the single-account
email/setup pilot documented in ACCOUNT_MIGRATION_PILOT.md. No migration
invitation has been sent during implementation. Membership numbers will
be newly allocated when people join for 2027.

## 18. Admin menu dividers

Menu → Add Menu Item supports Link, Section heading and Divider. Dividers
use the existing Parent section, Order, role visibility and Visible in menu
controls. The optional label is for the editor only; destination and icon do
not apply. Dividers cannot have children or be selected as a parent.
The sidebar removes leading, trailing and consecutive dividers within each
level after applying visibility and parent role restrictions.

The additive `admin_menu_items.item_type` column is created automatically by
`ensureAdminMenuTable()`. Existing links and sections retain their behaviour.
The public website menu continues to use its existing divider-below setting.
Verification: `php scripts/tests/admin_menu_dividers.php`.

## 19. Form validation feedback

For new or updated forms, show each missing/incorrect-field warning immediately
above its field and give the affected control a red border. Preserve entered
values after a failed save. Associate warnings using aria-invalid and
aria-describedby. General failures without a specific field can remain in the
page alerts. This convention is implemented first on Admin → Email → Email
Settings, including its test recipient; other existing pages are unchanged.


## 20. User password tools and recovery confirmation

Admin → Users has a separate Reset password button on eligible user rows. It
opens a modal with the account email, a new password field, Show/Hide and Reset
password. The old password is not required.
Admin can reset active ordinary User accounts; Superadmin/Developer retain access
to other unprotected active accounts. Manager has no password-reset access.
Protected accounts use their own password-change or recovery flow. Server checks
mirror visibility; password changes use the shared session/token revocation helper
and existing audit event without recording the password. Passwords must be 8–72
characters; errors reopen the editor with a warning above the field and a red
border. Password values are never echoed back and are cleared/remasked on close.

Successful Forgot Password requests redirect to a dedicated Check your email
screen (`account?auth=reset-sent`) with the shared generic Bootstrap success
alert. It explains that the one-hour, single-use emailed link sets a new password
without the old one; it does not redirect to Email Sign In. Failed requests remain
on the request form. Reset links render the recovery form even when an ordinary
account session already exists, rather than showing My Account's change-password
form. New password and confirmation have Show/Hide controls, 8–72 character
validation and accessible field errors. Reset POST carries its token explicitly
to `/account`; validation failures retain the recovery form. Recovery screens use
no-store and no-referrer headers. No expiry or delivery setting changed.

Preparation exceptions and failed submissions now write a private PHP diagnostic
without passwords, bearer tokens, email bodies or exception messages. Public
responses remain the same for registered and unregistered addresses. The user
authorized one real recovery request on 20 November: its email was accepted by
SES and recorded in the email log; opening its link confirmed the dedicated form
without changing the account password. The earlier missing request could not be
reproduced; no recent password-reset throttle/token evidence was present before
that controlled request.

Verification: PHP syntax checks, authentication-email-origin fixtures,
password/session-revocation temporary-table tests and a reveal-control script
check passed. No real account passwords were changed; only the explicitly authorized recovery
email was sent during the follow-up live check.

Password recovery transaction correction — 20 November 2026: token consumption
must not run `CREATE TABLE IF NOT EXISTS` inside the reset transaction. Normal
MySQL DDL implicitly commits even when the table already exists, unlike the
temporary-table DDL used in the original tests. The reset handler prepares tables
before starting its transaction; token consumption now only prepares its table
when called outside a transaction. This fixes the generic reset failure after a
potentially already-applied password change/token revocation. The revocation test
now rejects transactional schema operations so its temporary fixtures cannot
mask this production behaviour. Reset exceptions also emit a private class/code
diagnostic without credentials or tokens.

## 21. Event editor time selectors

All seven Admin → Events → Edit time fields use separate Hour and Minute
dropdowns, with minutes 00/15/30/45. Tablet layouts use two date/time columns
per row (one date/time pair), expanding to four only at the XXL/1400px
breakpoint so iPad landscape retains one pair per row. Controls use 16px text and
44px minimum touch height. The shared `admin/five_minute_times.js` recognises
`step=900` for this presentation; Settings retains its existing five-minute
controls. Named hidden inputs preserve posted values and the date/default/late
reopening scripts. Existing off-quarter values remain selected as “existing”
until changed, avoiding silent changes to saved schedules. Blank optional times
remain blank. Labels target the visible dropdowns.

Verification: `node scripts/tests/event_quarter_hour_times.cjs` checks the seven
fields, quarter-hour choices, narrow tablet columns, generated reopening/manual
overrides and form submission values. The existing five-minute control test also
passes. No event records were changed by these synthetic browser tests.

## 22. Committee organiser and Rider Notes emergency warning

Event Edit offers Committee alongside eligible individual organisers. This is a
reserved organiser choice, stored as `organiser=Committee` with no user ID. It
does not create a shared login, grant organiser access, or receive user emails.
Existing event duplication retains the label. Selecting an individual replaces
Committee and vice versa; an explicit empty selection clears the organiser.
No new schema or account records are needed.

Ride Emergency Number is optional when saving an event, including when the
selected organiser has no number. Non-empty values still undergo phone format
validation. Manual numbers and Use organiser’s number retain their existing
selection behaviour.

Opening the admin Rider Notes editor or an authorised preview checks the same
effective number used on Rider Notes. If absent/unusable, a dismissible advisory
modal says “No Emergency Number added yet” with Continue. It does not block
saving, publishing, previewing or sending, and ordinary riders do not receive
this administrative prompt. The editor warning appears on GET, not save POSTs.

Verification: `php scripts/tests/committee_organiser.php` uses temporary copies
of every database table for Committee/individual switching, optional/manual/user
numbers and invalid-number rejection. `node scripts/tests/committee_organiser.cjs`
checks the actual emergency-control script and advisory modal in Chromium. No
real event, user or phone record is changed by these tests.

## 23. Permanent deletion in shared image galleries

Event Edit, Rider Notes, Venue Images, News/Ride Report galleries and sections,
content-section images and banners offer a red, white-bin Delete control
alongside Archive.
Third-party events also offer Delete permanently for their current image. Page
Images already has permanent deletion. Asset Library retains its separate
record-only deletion policy because stored files may be linked elsewhere.

The shared admin controls live in `admin/media_image_actions.php`. Each image's
button submits an independent CSRF-protected form after the existing Bootstrap
confirmation. It does not save unrelated parent/gallery edits or trigger their
required-field validation. The confirmation explains that all generated sizes
are deleted and that unsaved changes are not saved. Success returns to the same
editor and record. The server resolves the batch from the authorised editor's
record and checks that the image belongs to that batch. Existing
`mediaBatchDeleteImage()` removes the image record and its stored size files;
Archive continues to retain files. No real uploads were deleted during testing.

Verification: `php scripts/tests/gallery_image_delete.php` uses temporary database
tables and the actual deletion functions with a synthetic `/tmp` storage root.
It checks ownership, active/archived records, generated sizes, unrelated files,
repeat deletion and CSRF. Render fixtures with
`php scripts/tests/gallery_image_delete_forms.php <private-/tmp-directory>`, then
run `node scripts/tests/gallery_image_delete.cjs <directory>` for seven editors'
actual row controls, confirmation/cancel, context and unsaved-form isolation.

## 24. Images attached directly to content records

Awards and Advertising editors now offer the same red, white-bin control for
the image without deleting the award/advert. Uploaded Awards (sm) and Advertising
(original/md/sm) files are removed once no other record in that section uses
them. Removing an award image clears both its direct upload and Library selection
so a previously selected image does not unexpectedly reappear.

Manual/Super Announcements use shared Library assets: their bin clears the
announcement's image selection and refreshes its revision, retaining its text,
publication/schedule and the Library source. Library images selected by Awards
are likewise detached rather than deleted. The Library's own record-delete
control also uses the red bin; its established stored-file retention remains.

Dev Task screenshots have the same control for Manager/Admin/Superadmin/Developer.
Removing a screenshot preserves the message and task; the message ID must belong
to the selected task. Original/lg/sm screenshot files are removed when unused.

`record_image_removal.php` handles these fixed owner types under a transaction;
admin controls use separate CSRF-protected, confirmed forms and return to the
same editor without submitting unsaved parent fields. They do not affect inline
images embedded in rich-text bodies or remove shared Library source files.
No new upload sections, schema changes or dependencies are introduced.

Verification: `php scripts/tests/record_image_removal.php <private-/tmp-directory>`
checks all owner types with temporary tables and synthetic files only, including
shared-file/Library retention, announcement tab and screenshot task scope, CSRF
and preservation of parent records. `node scripts/tests/record_image_removal.cjs
<directory>` checks icon-only controls, confirmation/cancel and isolated forms.

## 25. Independent admin menu scrolling

The desktop admin sidebar sticks to the viewport top, has viewport height
(`100dvh` with `100vh` fallback) and scrolls vertically independently of the
editor. Scroll containment prevents reaching the menu's end from scrolling the
page behind it. Existing collapsed-menu widths and the fixed mobile/iPad drawer
remain intact. Main page scrolling remains the browser's normal page scroll.

Verification: `node scripts/tests/admin_sidebar_scroll.cjs` exercises the actual
shared CSS/menu script at 1440, 1024, 768 and 390px: pinned position, independent
menu scrolling and boundaries, desktop collapse, drawer opening and Escape.

## 26. Membership display order

Admin → Memberships → Edit has a Display order field. Lower numbers appear
first; ties use name then ID. The catalogue defaults to this order and shows an
Order column. Shared membership fetches apply the saved order to
`/pages/membership`, `/memberships` and membership dropdowns, including onboarding.

The additive `membership_types.display_order` field initializes existing types
once to Adult Membership (10), Adult 66+ Membership (20), Youth (30),
Child Member (40), Supporter (50), and other types (100). Later admin edits
persist. Existing names, prices and eligibility rules are retained; the current
Youth product is named Youth 18 - 22. New types default to 100.

Verified create/update persistence, invalid order rejection and public ordering
against a connection-local temporary copy of membership_types.

No manual SQL migration is needed on live: after deploying the code, opening
Admin → Memberships creates and initializes the column automatically using the
application database account. Later changes to display order are managed there.

## 27. Reapply event schedule defaults

Event Edit → Date & Time offers **Apply date defaults**. It keeps the entered
start date and replaces start/end times, end date, member/non-member opening,
normal closing, late reopening and late closing with current Settings rules.
This explicitly replaces manual schedule overrides; review and Save to persist.
Ordinary saved-event date changes still preserve existing schedule values.
Late reopening uses elapsed hours in Europe/London, including DST transitions.
Copy Event already uses the shared server date defaults for its new date;
this button is only needed for later rescheduling or explicitly resetting a schedule.

Verification: `node scripts/tests/event_quarter_hour_times.cjs` now also exercises
the actual editor reset script with saved overrides, all posted schedule values,
selector synchronisation and a UK daylight-saving reopening. Existing PHP
late-entry reopening checks pass. No real event records were changed.

## 28. Minimum rider age on person saves

A supplied person date of birth must make the rider at least five today in
Europe/London. Younger dates block saving with “All Riders need to be 5 years
old or over.” Blank DOB remains allowed except where existing Junior rules
require it. This applies to account person create/edit, administrator person
edits and new people added through membership purchase. Horse DOB rules and
season-based Junior/Senior classification are unchanged.

Account and admin person forms show DOB warnings immediately above the field,
with an accessible red border; failed account saves retain entered values.
Verification: `php scripts/tests/rider_minimum_age.php` checks birthday/leap-day
boundaries and actual create/edit rejection using temporary database tables only.


## 29. Settings audit history

Tech → Audit Log shows existing admin audit actions plus new Settings changes.
It is read-only and restricted to Superadmin/Developer, with sortable columns,
header-row search/select/date filters and pagination. All Settings tabs,
purchasing controls, footer links and Live Email Settings saves capture the
actual changed fields with old/new values and actor identity. Unchanged saves
add no entry; credentials are redacted. Earlier settings history is unavailable.
See [the audit plan](plans/AUDIT_LOGGING_PLAN.md) for current coverage and limits.
Verification: `php scripts/tests/admin_settings_audit.php` uses synthetic data
in temporary tables only; no real settings, emails or accounts are changed.


## 30. People and Horses archives

Admin → Archives appends People and Horses after Venues. Existing
`is_archived` flags supply the lists. Archived People are excluded from the main
People listing and managed through Archives → People. Archived Horses are excluded
from the main Horses listing and managed through Archives → Horses. The main
Horses columns are Horse, Logbook number, Logbook status, Logbook year, Owner
(user), Year of birth, Breed, Colour and Actions; no record Status column is shown. No data/schema migration is required.
Admin, Superadmin and Developer can restore or permanently delete archived
records. Manager retains existing operational editors but has no archive-purge
access. Restore requires an active managing login. Purge requires typing exactly
`DELETE`, rechecks the archived state and dependencies inside its transaction,
and removes only the selected Person/Horse. It never removes a login account.
System horse 1 and the protected account holder's matching Person are protected.

Purge is blocked by relational references (including migration enrolments,
retained backups, memberships/logbooks, results, sharing and email recipients),
sharing requests, media containers, and nested ID references in persisted
baskets, booking metadata, finance/coupon metadata and campaign merge data.
Withdrawn bookings and revoked shares still count. Malformed JSON in those
sources blocks deletion until it can be checked. Blocking reasons appear beside
the disabled delete button and are rechecked server-side. Linked history is not
silently cascaded or detached. Historical notes and audit snapshots are retained;
successful actions write the shared audit log after the record transaction.

People records and login users are separate. An incorrectly registered login
email must be handled through Admin → Users; deleting a Person does not free up
that login email. No real people, horses or logins were deleted during development.

Verification: `php scripts/tests/subject_archives.php <private-/tmp-directory>`
uses all-table temporary copies and synthetic records. Run
`node scripts/tests/subject_archives.cjs <directory>` for actual archive form
controls, Cancel, exact typed confirmation, CSRF/record targets and restore.


## 31. Combined public account dashboard

`/account` now defaults to three base sections: People, Horses and Recent
Purchases. Show Memberships below People and Show Logbooks below Horses reveal
the corresponding histories; both start collapsed and independently toggle
between Show and Hide. Empty histories keep their existing guidance. Existing add/edit/archive, shared-record controls, membership/logbook
purchase and renewal actions are reused. People and Horses no longer have
separate navigation buttons. The Shares navigation button is hidden; its route,
request handlers and stored shares are retained. Admin remains visible only to
roles that already had admin access. Login/security settings remain under the
header's My Account link, and external-recognition links remain available.

Old `view=people` and `view=horses` URLs render the combined dashboard. Horse
links without an editor selection scroll to Your horses. Person/horse edit
parameters still open their respective existing modal; both add forms remain
available on the same page. People and Horse Information buttons keep separate
introductory content. Empty Horses does not replace or trigger the People intro.
No accounts, memberships, logbooks, purchases or share permissions are changed by
this layout update.

Verification: `php scripts/tests/account_dashboard.php <private-/tmp-directory>`
renders the actual account body using all-table temporary copies, with paid and
unpaid synthetic accounts, legacy links, editors, role checks and empty histories.
`node scripts/tests/account_dashboard.cjs <directory>` checks the resulting pages
at 1440px and 390px and exercises both add/edit modals and independent history
collapse/expand controls with real Bootstrap.
The browser check expects the site's pinned Bootstrap 5.3.2 files at
`/tmp/ildra-bootstrap-5.3.2.bundle.min.js` and
`/tmp/ildra-bootstrap-5.3.2.min.css`, downloaded from the same jsDelivr URLs used
by the site; other browser network requests are blocked.


After onboarding Continue, `/account` opens a one-time account welcome modal using
Admin → Onboarding → Account welcome wording (the existing
`onboarding_copy_thanks` key). A server-side marker binds it to the completed
account and is consumed once; normal visits, refreshes and query parameters do
not trigger it. Other automatic account prompts are deferred for that arrival.
The single Password & user settings form has only Continue, which saves the
password, identity and completion atomically. There are no progress pills or
second Finish page. Purchase actions happen from the dashboard.


## 32. Email-first riders added from event entry

The ride-entry Rider dropdown ends with Another Person, including for accounts
with no saved People. It opens an email-first modal in place of the old Manage
People link. Existing active People are reused. An existing login is matched to
its canonical owned rider by email or unique account-holder name, or gets a
minimal Person owned by that login if none exists. Existing riders managed by
another account are automatically linked with the existing select-only sharing
permission, without approval, verification or an email. Ownership is retained.
This automatic entry-linking rule was explicitly requested on 26 November 2026.
Shared DOB, phone, address, postcode and emergency-contact fields remain masked
by the established shared-person fetch helpers. The broader People presentation
and horse-selection changes are separate follow-up work.

Unmatched emails open the complete new-rider form. First/surname, email, phone,
address, postcode, Junior/Senior and emergency name/phone are required; juniors
also require DOB. The shared minimum age of five and classification rules apply.
New riders belong to the signed-in account and are not opted into marketing.
Both submission steps recheck matches under an email-scoped database lock;
repeated or stale submissions reuse the canonical rider rather than duplicating
it. Multiple matches, archived/unavailable records and previously revoked access
require review instead of guessing or silently overriding a revocation.

`entry_person.php` requires an authenticated active account, shared CSRF checks,
POST and a session rate limit. It returns status/field errors and the Person ID,
not another account's private details. Successful selection is audited. No schema
migration or outgoing email is introduced. `entry_people.php` prepares schema
before the transaction and performs no transactional DDL.

After save/link, the browser refreshes only the event's rider choices and current
membership/recognition eligibility data. The rider is selected in place, horse
and other form fields remain intact, and compatible class choices are retained.
Server entry eligibility and price checks remain authoritative. The compact
rider modal uses a viewport-bounded flex layout with an independently scrolling
body and fixed header/footer, keeping action buttons visible on phone and
landscape screens even when field warnings expand the form. Field warnings
appear above the controls with accessible red borders; Cancel preserves the
previous rider and does not submit anything.

Verification: `php scripts/tests/entry_people.php <private-/tmp-directory>` uses
synthetic records in all-table temporary copies and renders actual event pages.
`node scripts/tests/entry_people.cjs <directory>` checks the modal and actual
entry scripts at 1440px/390px with mocked network responses. It uses the same
private pinned Bootstrap files described for the account dashboard browser test.
No real riders were created/linked, bookings made or emails sent during testing.


## 33. Shared postcode character formatting

Postcode inputs use uppercase ASCII letters, digits and spaces only. Lowercase
is converted and punctuation/special characters are removed on typing, paste,
blur and submit; leading zeros and internal spaces are retained. This is a
character rule rather than country-specific postcode validation. Existing stored
records are not bulk-edited; an edited record is normalized when saved.

`postcodes.php` supplies the shared normalization and recursive postcode-field
handling. Bootstrap applies it to POST data after CSRF validation, covering
public/admin forms and nested/prefixed postcode fields. Person, venue, Settings,
legacy migration detail and email-first rider helpers also normalize programmatic
saves, and Stripe Customer address mapping uses the same postcode format.

The shared HTML-response callback preserves existing CSRF form protection and
loads `assets/postcodes.js` once for full HTML pages, including administrative
pages. It leaves non-HTML/API responses alone. The formatter recognizes postcode,
postal_code and prefixed/nested names, handles newly inserted controls, and also
recognizes person postcode prefills. Other fields are unchanged.

Verification: `php scripts/tests/postcodes.php` checks shared PHP formatting,
nested fields, unrelated values, asset/CSRF injection and subdirectory/non-HTML
handling without database writes. `node scripts/tests/postcodes.cjs` checks
actual typing/pasting, dynamic inputs, spaces/zeros and submit formatting in
Chromium. The email-first rider temporary-table suite also checks canonical
postcode storage. No real address records were changed by these tests.

## 34. Event horse selection and automatic links

Event entry uses canonical horses with a logbook covering the event year (the
existing annual-product rules), or approved external horse recognition valid on
the event date. Archived horses and horses belonging to archived accounts are
excluded. Ordinary non-members automatically use the system Not Registered
horse (ID 1), with no horse-name input. Members with ride-entry benefits and
verified externally recognised riders choose an eligible horse; existing
class, pricing and competitive eligibility checks still apply.

The selector lists horses owned by the selected Person's managing account,
then its linked horses and horses already remembered by the signed-in account,
then a horizontal divider and all other eligible horses. Members now have an
on-by-default switch beside Horse: on excludes Not Registered; off forces the
system Not Registered horse and disables the dropdown. Verified externally
recognised non-members retain the separate Not Registered option between
dividers. CTR/ER still require a recognised horse. Only IDs, names and
eligibility reach the public catalogue; passport and owner contact information
are not exposed. There is no free-text registration or horse duplication here.

`entry_horses.php` provides the catalogue, qualification and linking helpers.
`assets/entry_horses.js` posts a selected other horse to the authenticated,
CSRF-protected `entry_horse.php` endpoint. It creates an approved select-only
link to the signed-in account, without owner approval or ownership transfer,
then moves that horse above the divider. Existing own/linked horses need no new
link. A real event POST also revalidates and creates a missing link before adding
the entry, so ignoring JavaScript cannot bypass eligibility or canonical names.
Revoked links are not silently reinstated. New links are audited.

Verification: `php scripts/tests/entry_horses.php <private-/tmp-directory>`
uses the existing all-table temporary-copy harness to test grouping, event-year
logbooks, member/nonmember/external eligibility, idempotent linking, ownership,
minimal exported fields and archived/expired/revoked guards. It also exercises
the actual event POST controller with forged names, an ordinary nonmember and
an expired logbook. No actual customer records or emails are changed.
`node scripts/tests/entry_horses.cjs <directory>` uses the resulting event-page
fixture at desktop/mobile widths to check ordering, divider, CSRF link request,
remembered selection and rider switching. The Another Person browser suite
also passes with the new horse selector enabled.

## 35. Missing rider contact information at event entry

On Enter Event, the existing confirmation modal now covers rider phone,
emergency contact name and emergency contact phone. It appears only when a
canonical Person record is missing one of those fields and the entrant has
supplied a nonblank value for it. The modal lists precisely those missing fields;
a complete linked Person does not trigger a prompt just because shared prefills
mask their contact details.

`entryPeopleWithContactGaps()` adds boolean missing-field flags to accessible
riders, without revealing linked contact values. With explicit
`save_rider_contact=1` consent, `entryUpdateRiderContact()` fills only currently
blank fields on that same canonical Person record, owned or approved-linked.
Existing values are never overwritten, even if they changed since page load;
blank input does not erase data. No leaves the profile untouched and uses the
entry details only. Changing rider/contact inputs resets the previous consent.
The SQL update rechecks active Person and ownership/approved nonrevoked link;
successful updates are audited as `entries.rider_contact_updated`. Email and
ownership are unchanged.

Verification: `php scripts/tests/entry_contact.php <private-/tmp-directory>`
checks canonical flags, masked linked data, consent, gap-only updates and
revoked/unrelated/archived guards against temporary table copies. The matching
`node scripts/tests/entry_contact.cjs <directory>` checks exact missing-field
wording, Yes/No single submission and complete-linked-record skip at desktop
and mobile widths, with network writes blocked. No real contact records changed.

## 36. Shared cancellation policy in Settings

Cancellation Policy is edited at Settings → Events → Cancellation Policy,
using `cancellation_policy_html`. Rider Notes includes this setting below its
general footer, and the two-line Cancellation Policy button to the left of
Total Entry Fee opens `views/cancellation_policy_modal.php` with the same text.
The button does not submit the entry form; the popup scrolls for long content.
The general Rider Notes footer remains separately editable in the Rider Notes
tab. Preview shortcuts link to the relevant editor for each section.

The existing saved policy wording was moved unchanged out of
`ride_notes_footer_html` on development, preserving its other text. Before-state
backup: `private/import-workspace-backups/cancellation-policy-20261126-155556-da997d82.json`
(mode 600). `getSiteSettings()` also separates an older combined footer on read
if the dedicated key has not yet been saved, preserving custom wording and any
later heading sections without writing to the database. Subsequent Settings saves
persist the central values. Explicitly blank policy text remains blank.

Verification: `php scripts/tests/cancellation_policy.php <private-/tmp-directory>`
uses temporary tables to check legacy/custom splitting, text preservation,
idempotence, explicit blanks, audited Settings saves, actual event/Rider Notes
rendering and an edit reflected in both locations exactly once. Desktop/mobile
fixture checks verified the popup button placement and open/close behaviour.


## 37. Developer/Superadmin onboarding restart controls

Development migration controls accept active Developer and Superadmin operators,
with database-backed role verification and impersonation denial. Migration rows
include the recipient role so both roles receive the extra restart button. Own
restart opens `/migrate.php`; another privileged account's restart is scheduled
for its next verified login. Cross-account immediate restart remains rejected.
Existing data, confirmation, unique Person matching, auditing and environment
checks are retained. Destructive import-workspace authorization is unchanged.

`php scripts/tests/per_user_onboarding_reset.php <private-/tmp-directory>` now
also checks unprotected Developers, Superadmins, self/other scheduling, rendered
button behaviour, forged/ordinary roles, impersonation and the separate protected
import-workspace restriction, using temporary tables only. The offline migration
rollout suite also passes. No actual account onboarding was reset.


## 38. Member horse-selection switch

Members with active ride-entry benefits have an accessible, on-by-default switch
beside Horse. On lists own/linked horses, a divider when needed, and other eligible
horses, without Not Registered. Off disables the dropdown and forces canonical
Not Registered (ID 1), clearing the horse-required warning. Turning on again
restores the prior eligible horse if available. A newly selected rider resets
the switch to on. Ordinary non-members retain automatic Not Registered;
externally recognised non-members retain their previous dropdown behaviour.

The hidden `horse_selection_mode` carries the member switch choice. Event POST
forces ID 1 for a member's off selection and rejects ID 1 in registered mode;
posted free-text names are still ignored. CTR/ER continue to require a recognised
horse. Existing horse-link creation does not run for Not Registered.

The temporary-table horse suite checks canonical off-mode handling, registered
mode rejection and competitive eligibility. Desktop/mobile browser checks cover
switch visibility/default, no Not Registered in the member list, divider/order,
disabled off state, no stale warning, restored selection and rider switching.


## 39. Duplicate event entries warn rather than block

Historical behaviour, superseded for riders by section 41 below. Horse reuse
remains advisory.

Repeat entries no longer consume a rider's member-rate eligibility for that
event. Active membership/class eligibility, competitive horse rules and capacity
checks still apply. `entry_warnings.php` collects canonical rider/horse IDs from
non-withdrawn saved entries and this session's basket for the same event.
Event-page data exports only matching accessible rider and catalogue horse IDs.

The existing notification area now shows amber advisory warnings for an already
entered rider and/or horse, without disabling member pricing or Enter Event.
The warnings update with rider/horse selection and after Another Person refresh.
The shared Not Registered horse (ID 1), withdrawn entries and other events do
not produce horse duplicate warnings. No new schema or booking writes occur
merely from viewing/checking the form.

`php scripts/tests/entry_duplicates.php <private-/tmp-directory>` checks saved
and basket matches, exclusions and successful repeat member-price event POSTs
using temporary tables. The matching `.cjs` browser test checks both warnings,
selectable member pricing, enabled submission, placeholder exclusion and stale
warning clearing at desktop/mobile widths. No actual entries or emails created.


## 40. Entry and account changes wrap-up — 26 November 2026

The user reviewed the entry changes with a second tester and approved this batch
for commit. It includes email-first rider creation/linking, canonical eligible
horse selection and remembering, the member horse switch, missing-contact-only
consent updates, nonblocking duplicate warnings, postcode formatting, the event
summary bar and shared cancellation policy, Developer/Superadmin migration
restart controls, account toggle labels and shared header navigation shortcuts.
The temporary italic horse-switch wording remains intentionally provisional.

Final regression checks cover PHP/JavaScript syntax, temporary-table suites for
riders, horses, contact consent, duplicates, policy, onboarding resets and the
account dashboard, plus desktop/mobile browser suites for entry and account
behaviour. Policy and test-logbook database adjustments are documented separately
in this file and IMPORT_WORKSPACE.md; private backups are outside Git. This
wrap-up does not deploy or send invitations.


## 41. Restore one rider entry per event — 26 November 2026

At the user's revised instruction, an existing non-withdrawn saved entry or an
entry in the current basket prevents the same canonical Person entering that
event again, irrespective of class/member rate or operator role. Their Rider
option is disabled and ends with `(already entered)`. Submitted duplicates are
rejected server-side; the exact message is **This rider is already entered for
this event.** The rider notice sits below Rider selection. Client submission
also checks the duplicate flag, and Another Person refresh cannot select an
already-entered rider. Withdrawn entries and other events do not block re-entry.

Horse duplication remains an advisory notice below Horse selection; different
riders can select the same eligible horse. The system Not Registered horse does
not produce a horse warning. Membership/rate eligibility and capacity checks
remain separate from the rider duplicate rule.

Updated temporary-table/browser duplicate suites verify saved and basket blocks,
unchanged basket on rejection, exact text, disabled/labelled options, stale-form
submission rejection, email-first reuse, withdrawn rider re-entry and another
rider using the same horse at desktop/mobile widths. No actual entries changed.

## 42. UK source-copy review — 26 November 2026

Reviewed hard-coded application copy across 228 PHP, JavaScript and HTML files,
including public/admin labels, help text, placeholders, buttons, validation and
email messages, inline scripts and HTTP error pages. A local Aspell en_GB scan
supplied spelling candidates, followed by contextual grammar review. Third-party
editor/node dependencies, generated statistics, documentation and test fixtures
were excluded from the copy scan; technical identifiers, API/status values and
proper names were not respelled.

Corrected 30 source-text occurrences across 18 application/error-page files,
with three corresponding test-expectation updates. Examples include Catalogue,
Unauthorised, fulfil, log in/check out as verbs, missing articles and pronouns,
subject/verb agreement, clearer event/venue help text and the minimum-age
validation message. Business rules, field names, routes and saved wording are
unchanged. The exact duplicate-rider notice and intentionally provisional
horse-toggle wording were retained.

Validation: all 290 project PHP/JavaScript files passed syntax checks; offline
five-year age boundaries and the existing desktop/mobile Another Person modal
checks passed with the revised message. The dictionary scan was repeated after
corrections. No database content was read or changed during this copy review,
and no deployment or email send was performed.

## 43. Ride class editor and start-time banners — 30 November 2026

Master Ride Classes & Prices now shows Add/Edit as a dedicated editor view,
without the list underneath. Save reloads the list; Cancel and Back return
without saving. The shared admin table controls retain filters, sorting and
pagination in the current browser tab.

Ride entry and Rider Notes banners combine the start and last ride-out times
under **Start Times Between**, formatted as `9:00 AM - 1:30 PM`. The ride banners
use four equal desktop columns and stack on mobile. Missing times show TBC;
non-ride event pages retain separate Start Time and End Time fields.

Verification: changed PHP files pass syntax checks; isolated template rendering
checks cover separate list/add/edit/calendar views and both ride banners.
Shared PHP table-state tests pass. Browser checks passed navigation contexts,
filter/sort/pagination retention, editor opt-out and mobile checks; the wider
suite subsequently timed out on an unrelated Payment Requests action selector.
No database changes, Stripe operations or staging deployment were performed.

## 44. Ride report and news presentation — 1 December 2026

The Reports & Results list shows ride date, name, venue/postcode and classes,
without report excerpts or pending-report wording. Its report/results button
requires published report text, results, gallery images or a Facebook gallery URL.
The dedicated ride-report page retains its summary and class pills, removes the
introductory excerpt/event image, and renders the report inside the top white
panel. Empty report/results sections are omitted; gallery and Facebook sections
remain conditional on their content. Empty editor markup is ignored and
image-only report content is retained.

News overview cards use the linked event date for ride reports and the
publication date (creation date fallback) for ordinary news. The combined list
sorts newest first by that same date, with descending IDs breaking ties. A
missing ride date shows Date TBC rather than substituting the publication date.
Existing administrative news sorting and publication visibility checks remain.

The three-column news article view shows ride date and venue above ride-report
text, with a dividing rule. Ride-report previews use up to 1,000 decoded visible
text characters, stopping at a word boundary and adding an ellipsis when
shortened; a right-aligned Read Full Report button opens the dedicated report.
Ordinary news bodies retain their full rich-text rendering.

Verification: all five changed PHP files pass syntax checks and Git whitespace
checks. Isolated fixtures cover all 16 report/results/gallery/Facebook content
combinations, report placement, mixed-date SQL ordering, future-publication
exclusion, unchanged existing query callers, card date placement, article summary,
and preview Unicode/HTML/entity/boundary handling. No database content changed.
News article gallery images remain static; Magic Toolbox integration is deferred
pending the user's package/licence check. This wrap-up does not deploy to staging.

## 45. News article gallery viewer — 1 December 2026

Both ordinary news and ride-report news articles use clickable main images and
thumbnails, including additional content-section galleries. Each image opens a
viewport-filling native dialog with the original image and its matching caption
(caption/title/article-title fallback). Captions are no longer displayed below
the thumbnail grid. Previous/next controls, arrow keys and swipe navigate within
the selected gallery; single-image galleries hide navigation. Escape, Close and
background clicks dismiss the viewer and restore focus and page scrolling.
No Magic Toolbox dependency is used. Empty galleries retain existing behaviour.

Validation: PHP syntax and Git whitespace checks; isolated desktop/mobile browser
fixtures cover main/thumbnail opening, matching escaped captions, keyboard and
button navigation, close/Escape, focus/scroll restoration and independent single
and multi-image galleries. No database records or gallery files were changed.

Ride-report preview formatting correction: the 1,000-character preview now
preserves sanitised HTML, including paragraphs, emphasis and links. Only decoded
text counts towards the limit; tags and URL attributes do not. DOM-based
truncation removes trailing content and serialises balanced closing tags,
including when the cutoff occurs inside a nested link. Short reports retain
their sanitised markup unchanged. Isolated checks passed paragraph/format
preservation, nested link closure, intact href attributes, entities, Unicode
length boundaries and sanitisation, plus PHP syntax and whitespace checks.

Ride-report preview paragraph boundaries: when a report exceeds 1,000 decoded
text characters, the preview ends at the last complete nonempty paragraph within
that limit and adds an ellipsis. If no paragraph fits, the existing word-boundary
fallback is used. Following siblings are removed through enclosing containers,
keeping nested HTML and links balanced. Short reports remain unchanged. Isolated
checks cover complete and nested paragraphs, long-first-paragraph fallback, links,
entities and exact boundaries; PHP syntax and Git whitespace checks pass.

## 46. Separate News and Ride Reports admin tabs — 1 December 2026

Admin → News opens the News tab, listing only ordinary news and offering Add
News. The second tab, Ride Reports, lists existing reports with Edit/View/Delete
and no creation action; reports continue to originate from past-event Add Report.
Both tabs retain headline search, creator/publication filters, sorting and
pagination, with counts before filtering. The redundant Type column is removed;
reports use Report headline and both tabs label the date Publication date.
Filter/Clear and delete redirects preserve the active tab. Reports opened from
this list carry their tab context through Save and Back; reports opened from
Events retain the existing Events return route. Public news/report pages and
shared database records are unchanged.

Validation: PHP syntax and Git whitespace checks passed. Isolated mixed-record
rendering checks verify type separation, Add News visibility, headline filtering,
active-view form state and report editor context without database writes.

## 47. Recent purchase Summary and View actions — 1 December 2026

Account Recent Purchases now offers Summary (the existing detail popup) and View.
View links to the matching purchase in /bookings with its items already expanded
and Hide items displayed. The requested booking is resolved only within the
signed-in account's filtered purchases; pagination selects its containing page.
The fragment scrolls to its items without toggling an already-open panel closed.
Both actions remain visible on mobile. Existing cancellation eligibility,
confirmation and POST handling are unchanged; viewing does not cancel an entry.

Validation: changed PHP syntax and Git whitespace checks passed. Isolated
rendering checks cover both account actions, later-page booking resolution,
unknown booking IDs and initial expanded/collapsed controls. No real bookings,
cancellations, payments or emails were created.

Recent purchase View now anchors to the start of the purchase card, keeping its
title visible above the expanded items. A separate purchase anchor leaves existing
item-level return links working; scroll spacing allows for the page header.
PHP, link/pagination/expanded-state fixtures and whitespace checks pass.

Customer entry cancellation no longer displays or accepts a reason field; the
existing cancellation helper receives an empty reason. Credit/refund selection,
confirmation and eligibility remain unchanged. The explanatory text above the
choices and the change-entry guidance below them are hard-coded in bookings.php;
only the refund fee amount is drawn from Settings. PHP syntax, purchase-link
fixtures and whitespace checks pass; no real cancellation was performed.

## 48. Rider Notes map and venue image captions — 1 December 2026

Rider Notes continues to show only the first non-archived map/image in gallery
order. Its saved caption now appears beneath that image. A single venue image
also shows its caption underneath; multiple venue images show captions only in
the enlarged viewer. Main images and venue thumbnails open their matching
original image and caption, with blank captions hidden. Venue viewer navigation
supports Previous/Next, arrow keys and swipe, without mixing venue images with
the Rider Notes map. Close/Escape restores focus and scrolling. Image printing
remains available, with navigation controls hidden from print output.

Validation: actual template fragments were rendered with zero, one and three
venue images. Caption-placement checks and isolated desktop/mobile browser
checks passed image loading, every thumbnail, matching/blank captions, navigation,
Close/Escape and focus/scroll restoration. PHP syntax and whitespace checks pass.
No stored images, captions or customer records changed.

Rider Notes image printing now prints only the selected enlarged image, excluding
captions and all controls/page content. The image uses contain sizing within one
printed page. A temporary @page rule suggests landscape for wider originals and
portrait otherwise, retaining the printer's paper selection with 10mm margins.
After printing/cancelling, the temporary rule and print-only body class are
removed. Browser/printer settings can still affect the final physical output.
Isolated browser checks verified hidden captions/controls and restored preview;
generated portrait and landscape PDFs each contain exactly one page with the
expected orientation. PHP syntax and whitespace checks passed.

The Rider Notes enlarged-image viewer now fills the viewport with a dark backdrop,
matching news/report galleries. Left/right arrow buttons replace Previous/Next
text; on mobile these sit below the image. Captions remain beneath the image,
with Print Image and Close at the top right. Single-image views hide arrows.
Print Image remains specific to Rider Notes. Desktop/mobile browser checks verify
full viewport bounds, thumbnails, captions, navigation and closing. Image-only
portrait/landscape PDFs remain one page each; preview restoration checks pass.

## 49. Account, cancellation and Rider Notes wrap-up — 1 December 2026

This batch also makes ordinary news article dates bold with ordinal day suffixes
(e.g. 1st December 2026), removes the repeated event name from the cancellation
popup body, and clarifies Rider Notes upload wording as Maps and Images / Upload
Maps and/or Images. Editor guidance says the first non-archived item should
normally be the map. These labels do not change image storage or file types.

Final checks passed syntax for all five changed PHP files, purchase-link and
pagination/expanded-state fixtures, desktop/mobile Rider Notes image viewer
checks, single-page portrait/landscape PDF checks, and Git whitespace checks.
No database changes, cancellations, refunds, email sends or staging deployment
were performed as part of this wrap-up.

## 50. Person form field grouping — 1 December 2026

Another Person at event entry and the account person editor/contact-completion
forms now group phone and postcode in the left column beside a taller address
field spanning both rows. Email comes first, followed by first/surname, contact
fields, paired emergency name/phone, and paired Junior/Senior/DOB. The account
editor retains its existing qualification selector on a separate full-width row.
Fields stack on mobile. Field names, required flags, prefilled values, eligibility
and save/link behaviour remain unchanged.

Validation: PHP syntax and whitespace checks passed. Isolated browser fixtures
rendered all three actual form templates at desktop/mobile widths, verifying
field presence, address alignment across phone/postcode, emergency and age pairs,
and mobile stacking. No person records were created or changed.

## 51. Purchase item identification — 1 December 2026

Account Recent Purchases and the full Purchases description now show one line per
purchased item, retaining separate entries for the same ride. Event entries use
Ride | Rider | Horse from saved item metadata (top-level name fallback); missing
names are omitted. Membership descriptions retain the member name. Logbooks show
Logbook: Horse using their saved horse name, or Logbook when unavailable. Mobile
labels wrap. Description changes also flow into the account Summary popup.

Validation: mixed ride/membership/logbook and legacy/missing-name helper checks,
changed PHP syntax and whitespace checks passed. No purchase data changed.

## 52. Login and sign-up navigation — 1 December 2026

The login/sign-up buttons above the email form are removed. Continue remains
the login action; a Don't have an account? Sign up link underneath opens
/account?auth=register. Registration offers Already have an account? Log in.
These are normal links, so navigation does not depend on JavaScript. The initial
form selection honours register GET only without a submitted form; registration
errors retain the registration form and login submissions retain login behaviour.
Password recovery and later sign-in steps are unchanged.

Validation: PHP syntax and whitespace checks plus isolated template rendering
for default login, registration GET, registration error redisplay, login POST
precedence, reciprocal links and absence of the old tabs. No account operations
or outgoing emails were performed.

## 53. Person forms, purchase descriptions and login wrap-up — 1 December 2026

The user approved this batch for commit and push: grouped person/contact forms,
per-item ride/rider/horse and logbook/horse purchase descriptions, renaming the
Recent Purchases View action to Manage, and simplified login/sign-up navigation.
Manage retains the expanded purchase destination and title anchor. Final checks
passed all five changed PHP files, desktop/mobile browser layout fixtures for
all three person forms, mixed purchase and missing-name descriptions, login and
registration rendering/navigation, and Git whitespace checks. No database writes,
real sign-ups, emails or staging deployment were performed during verification.

## 54. Simplified cancellation confirmation — 1 December 2026

The initial Credit/Refund choice retains explanatory text and amounts. Selecting
either hides that text, entry-close details, re-entry guidance and Close controls,
leaving Cancel entry, the event title, a green Confirm Credit/Confirm Refund
button and Cancel. Cancel dismisses without submitting; reopening resets the
initial choices. Confirmation retains the existing item ID, CSRF and server-side
credit/refund checks. The post-cancellation completion message is unchanged.

Validation: isolated desktop/mobile browser tests intercept all submissions and
verify exactly two visible final buttons, retained title, green confirmation,
no POST on Cancel, reset on reopen and correct confirmation POST fields.
PHP syntax and whitespace checks pass. No real cancellations or refunds occurred.

## 55. Manage entries from calendar and event pages — 1 December 2026

Signed-in accounts with active saved event entries see a grey Manage button above
the green calendar CTA and immediately before Contact Us in the event summary.
Availability follows Purchases ownership (booking user ID or account email),
not Person sharing; withdrawn entries and membership/logbook-only items do not
trigger it. Calendar cards use separate valid links with the Manage action above
the card's stretched event link. Guests and accounts without entries see no button.

Manage opens /bookings?event_id=<id>#managed-entries. After the existing account
ownership filter, Purchases shows only bookings containing active entries for
that event, with every matching purchase's items expanded. All matching purchases
are shown together, including mixed baskets, rather than losing matches across
pagination. Existing single-purchase links and ordinary pagination remain.
Cancellation eligibility and confirmation are unchanged.

Validation: PHP syntax/whitespace, isolated SQL ownership/email/withdrawn/type
checks, mixed/multiple purchase filtering and conditional template checks pass.
Desktop/mobile browser fixtures verify button placement and independently clickable
Manage/event actions. No bookings, cancellations or refunds were performed.

## 56. Manage shortcuts and cosmetic wrap-up — 1 December 2026

Approved for commit/push: calendar/event Manage shortcuts, matching expanded
purchases, simplified credit/refund confirmation, and the login helper wording
Save your rider and horse details, keep track of purchases and revisit your
basket anytime (with duplicate explanatory copy removed). Password recovery
wording remains intact. Final PHP/whitespace, ownership/mixed-purchase, login
rendering and desktop/mobile Manage/confirmation checks pass. Browser submission
tests intercept POSTs; no real cancellations, refunds or emails were made.
No staging deployment or data migration is included.

## 57. Menu-section banner inheritance — 1 December 2026

Inside CMS pages select the first active banner from their own page, then from
the first published page in their menu section, then the global default inside
banner. Empty/archived-only batches fall through. The first published page follows
the existing Pages/menu display order and doubles as the section overview source;
changing that order changes the section banner source. Home and Not on Menu do
not inherit section banners. Home carousel behaviour and the legacy shared-banner
fallback remain unchanged. Non-CMS pages without a section keep their defaults.

Admin → Pages → Menu overview pages now offers Manage Section Banner beside
each populated section, linking to that source page's existing Banner Images
editor. Page-specific Banner Images remains available in Edit Page. No new upload
folder, schema or stored image changes are needed.

Validation: changed PHP syntax and whitespace checks plus isolated source-selection
fixtures cover own/section/global precedence, empty batches, draft and unrelated
sections, unchanged home selection and legacy fallback.

## Cancellation shortcut wording — 3 December 2026

Calendar and event-page Manage shortcuts now read Cancel an Entry and use solid
red buttons. Ownership filtering and their matching Purchases destination stay
the same. Shortcuts hide after the final event date (end_date, falling back to
event_date), using UK calendar time. Ride end_time describes the starting window,
so it is not treated as the finish time. Bookings item cancellation buttons now
read Cancel this Entry and are also solid red. Confirmation and financial actions
retain their existing handlers and checks.

Validation: changed PHP syntax and whitespace checks; isolated current/past/future,
multi-day and UK daylight-saving visibility checks; actual shortcut and booking
button rendering. No cancellations, refunds, emails or database writes performed.

## Awards archives — 5 December 2026

The main Awards CMS list and its drag-sort save exclude archived awards. Hidden
(unpublished) awards remain in the main list. Admin → Archives has an Awards tab
appended after Horses, using the existing Archives access and CSRF checks.
Restore as Draft clears the archive flag and publication flag while retaining
images, display order and all winner history. Permanently Delete requires typing exactly `DELETE`, checked in the confirmation
modal and on the server. It removes the archived award and its winner history
in one transaction; Library images and uploaded image files are retained. Public awards continue to exclude archived and unpublished records.

Verification: `php scripts/tests/award_archives.php` uses an isolated in-memory
database to check list separation, restoration, invalid/repeated actions and
retained image/order/winners. No application records are changed by the test.

## General Content archive consistency — 5 December 2026

Reviewed News/Ride Reports, Announcements, Document & Image Library,
Advertising, Awards, Pages and FAQs. Pages, Announcements and Awards already
exclude archived records and have Archives tabs. Advertising and Library main
lists now exclude archived records (including Advertising reorder validation).
News/Ride Reports and FAQs now have additive `is_archived` flags; their previous
main-list Delete actions archive instead. Main-list archive actions require
exact typed `DELETE`, validated on the server, and retain content and images.

Admin → Archives appends News & Ride Reports, Document & Image Library,
Advertising and FAQs after existing tabs. These tabs offer Restore; News,
Advertising, Library and FAQs restore unpublished/unavailable. FAQs now have
a Published checkbox and list status/filter; new FAQs start as drafts. Existing
FAQs retain their published status when the additive column is first created.
Public FAQ queries exclude both archived and unpublished records. These new
tabs do not offer permanent deletion. Existing archive types retain their
established controls. Library files remain on disk and existing embedded/shared
image links continue working; archiving removes Library records from the main
list and selectors rather than deleting assets used by content.

News public lists, direct article pages and public ride-report lookups exclude
archived reports. The ride-report page also excludes archived reports for admin
preview. Library row action forms are separate from the GET filter form.

Schema setup adds News/FAQ flags automatically before use; equivalent SQL (including the FAQ publication flag) is in
`migrations/2026-12-05-content-archives.sql` (run only for absent columns).
`php scripts/tests/content_archives.php` verifies actual list queries, exact
confirmation, restore state, archive templates, escaping and public exclusion
using an in-memory database. No application content is changed during testing.

## Permanent horse logbook numbers — 8 December 2026

Horses have a unique nullable `logbook_number`, allocated from 1001 by
`saveHorseLogbookPurchase()` when the first purchase/renewal after this change
is saved. Existing entitlements and CSV imports do not allocate numbers.
Annual expiry, non-renewal, archive, sharing and ownership changes retain the
number. Account Horses (active and archived) shows Logbook# after Name;
Colour and Sex remain editable but are removed from these tables.

The `next_horse_logbook_number` site setting is a locked allocation counter;
keep it across ordinary resets/deletions to prevent number reuse. A unique
horse column and transactional purchase/counter updates protect simultaneous
allocations and rollback. Bootstrap adds the column and seeds the counter;
`migrations/2026-12-08-horse-logbook-numbers.sql` is the equivalent manual SQL.
Schema setup must precede an enclosing purchase transaction.

Validation: PHP syntax, Git whitespace and temporary-table
`php scripts/tests/logbook_product.php` checks pass, including first number,
sequential allocation, renewal after a gap, duplicate protection and rollback.
No real horse numbers, purchases, imports or emails were created by testing.

## Membership renewal with unknown or retired categories — 8 December 2026

Account membership-history Renew remains available when the prior category is
unknown or no longer publicly purchasable. It opens `/memberships?member_id=...`
with that owned person preselected and asks the user to choose a current type.
Only an existing published, online-purchasable category ID can be preselected;
no replacement is inferred by matching name or broad senior/junior category.
Previously renewed history and administrator-allocated membership restrictions
retain their existing guards. People-table renewal already opens the choices.
The purchase endpoint rejects types absent from the current public choices.

For the approved CSV, 65 `Membership Year=2026` rows represent imported 2026
entitlements with unknown type and no membership number until actual renewal.
The importer must not invent categories, payments or allocate numbers; blank
years confer no membership. First fresh membership numbering starts at 1001 (final correction by the user on 8 December); existing test allocations are left unchanged.
The membership-category choice is reusable for future years and is independent
of the renewal year, which still follows the configured rollover date.

Validation: `php scripts/tests/membership_renewal_choice.php` checks actual
Account renewal-link logic for unknown/deleted/existing categories, current and
previous history, unavailable choices and 2027–2030 rollover renewals. PHP
syntax and Git whitespace checks pass. No imports, entitlements, numbers,
payments or emails were created by this change.

## Members by year and separate expiry view — 8 December 2026

Admin `members.php` shows dynamic newest-first year tabs from non-expired
membership records and a final Expired tab. Tabs have counts before filtering;
expired rows never appear on year tabs. Pending future-year memberships create
their own year tab automatically. There are no empty historical year tabs;
when no non-expired memberships exist, Expired is the available default.
Expiry follows the existing shared annual membership status rules, independently
of the rollover date that opens next year's renewals. No stored status changes
are made by viewing these tabs.

Filters, sorting, pagination, print selection and edit/save/cancel routes preserve
the active tab; changing tabs starts a fresh view. Print still selects the latest
matching membership per person within that tab and labels the selected view.
`php scripts/tests/member_year_tabs.php` renders the controller with isolated
fixtures for automatic years, expired separation, counts, route preservation,
unavailable-year fallback and empty state. Syntax/whitespace checks pass.
No membership or other database records were changed by this display update.

## Complete imported horse details during logbook renewal — 8 December 2026

A historical logbook no longer locks incomplete horse registration details on
`logbooks.php?horse_id=...`. The form checks the owned saved horse against the
existing required-details validator. If incomplete, all registration fields are
editable/required and validated/saved with the normal owned-horse helper before
adding the next-year logbook to the existing basket. Submitted values remain on
validation failure. Complete horse renewals retain qualification-only editing,
ignoring posted changes to locked details. Shared horses remain excluded.
No permanent number or paid entitlement is created merely by saving to basket.

Emma's onboarding was verified complete; horse 35 belonged to her and had empty
imported details. No real password, login, horse or basket data was changed by
the fix/test. `php scripts/tests/logbook_renewal_details.php` uses temporary tables
and actual page validation/save fragments to verify editable imported fields,
required validation, full-detail persistence, locked complete records and no
premature number allocation. Syntax and whitespace checks pass.

## Horse logbook field validation feedback — 8 December 2026

The logbook registration/renewal detail form now submits with `novalidate` and
uses server field errors instead of native-browser required-field popups. Missing
or invalid values show their warning directly above the relevant control, with
Bootstrap `is-invalid`, `aria-invalid` and `aria-describedby`. Submitted values
are retained. After a failed Save the page focuses the first invalid control and
scrolls its field into view. Complete-record renewals validate qualification only;
incomplete imported horses validate all required fields. Unrelated basket or
product failures remain page alerts. The shared field partial only adds warnings
when its caller supplies field errors, leaving other forms' flows intact.

`php scripts/tests/logbook_renewal_details.php /tmp/horse-errors.html` tests actual
validation/save/template code against temporary tables and generates an optional
offline fixture. `node scripts/tests/logbook_renewal_details.cjs /tmp/horse-errors.html`
checks desktop/mobile focus, error associations and preserved values. These
checks passed, as did syntax and whitespace checks. No real account, horse,
basket or payment records changed during verification.

## Account totals count covered subjects once — 8 December 2026

The Account summary's active membership and horse-logbook figures count unique
covered Person/horse IDs rather than annual purchase rows. Current-year and
next-year coverage during the configured rollover overlap therefore count once.
Memberships must provide current coverage; dormant future purchases do not add
active subjects. Horse counts use the existing calculated active logbook status.
Annual purchase/history rows and renewal eligibility remain unchanged. At year
end, subjects with no renewed coverage drop out through the existing expiry rule.

`php scripts/tests/account_active_counts.php` checks duplicate annual coverage,
multiple people/horses, future pending purchases, January expiry and empty states.
A read-only check of Emma's records confirms one active membership and two
covered horses. No database records were changed by this display correction.


## 31. User archives and combined account cleanup

Admin → Archives → Users lists archived logins, which are excluded from the
main Users listing. It uses the existing archive permissions, filters, pagination,
restore confirmation and typed `DELETE` confirmation. No schema migration is
required. Restoring reactivates only the login, leaving People archived and old
onboarding invitations revoked.

Permanent deletion can remove an archived standard login alone, or together with
its sole archived Person when their nonblank email addresses match (case-insensitive,
trimmed). Additional People, mismatched email or any owned horse (including archived
horses) block deletion: clear those records first. Protected/admin logins and the
operator's own login cannot be purged. People history/dependency checks remain in
force; the matching user's own migration enrolment is the only Person-reference
exception, removed as part of the same transaction. Other enrolments still block.

User reference checks inspect installed column conventions and foreign keys,
plus persisted basket/booking/finance/coupon/campaign JSON. Financial, event,
membership, sharing, legacy-backup and other operational references block deletion
and show reasons. Only authentication tokens and the selected user's invitations/
enrolment are automatically removed. Historical record notes and audit snapshots
are retained. The checks repeat under transaction locks before deletion; failure
rolls everything back. A successful purge releases `users.email` for registration.
The People archive links to Users for combined cleanup.

Verification: `php scripts/tests/user_archives.php` shadows all installed tables;
it checks matching/mismatched ownership, other People/horses, active/protected/role/
confirmation guards, late history references, atomic combined cleanup, notes,
restore and re-registration with the deleted email. No real accounts or email
were changed. This is manual cleanup, not a scheduled 90-day purge.


## Dev task archives — 9 December 2026

Dev Tasks adds Archived to the status selector for Developer/Superadmin/Admin.
Selecting it and Update Task opens a button-only confirmation; archiving
preserves the previous status, assignment, priority, notes, closure details and
conversation/screenshots. All main views, including All, exclude archived tasks.
Archived Tasks links to the appended Admin → Archives → Dev Tasks tab. Restore
returns to the previous status. Archived task edits/replies and screenshot removal
are rejected, including stale forms. Existing task access is otherwise unchanged.

Permanently Delete requires exact typed `DELETE` and removes the archived task,
its conversation and every linked uploaded screenshot rendition (original/lg/sm).
These are the current task attachment types. No unrelated Library files are
removed. A filename shared with another task blocks deletion for review. Files
are moved into a private temporary staging directory before database deletion;
database failure restores them. After commit staged files are removed. A cleanup
failure is reported with the private staging path rather than silently abandoned.
A process/server crash can require manual recovery from its private `paths.json`;
check database commit state before restoring numbered files to their mapped paths.

Schema adds the archived enum value and nullable archived_from_status through
ensureDevTaskTables(), before transactional actions. Equivalent manual SQL is
migrations/2026-12-09-dev-task-archives.sql. Tests:
`php scripts/tests/dev_task_archives.php --mysql` uses in-memory fixtures, temporary
database tables and synthetic files only; `node scripts/tests/dev_task_archives.cjs`
checks desktop/mobile archive confirmation and typed purge confirmation with submissions intercepted. Screenshot
removal regressions also check archived-task protection. No real tasks are changed
by these tests.


## Durable basket checkout — 9 December 2026

See DURABLE_CHECKOUT.md. New Stripe baskets persist immutable snapshots before
provider session creation. Signed callbacks and browser returns share sessionless
payment verification and one transaction for booking, annual entitlements and
numbering, coupon, credit and finance. Credit-only baskets share the writer;
unconfigured card payments fail closed. Receipts/late alerts use durable claims
after commit. Schema helpers run before the transaction. Webhooks use a minimal
session-free bootstrap and the same private config/Stripe overrides as the site.
The additive migration is 2026-12-09-durable-basket-checkouts.sql. No real payments,
emails or live operations were performed. Public purchasing stays paused pending
live review and David's expressly authorised purchase.


## Production redirects and live Stripe collections — 9 December 2026

See LAUNCH_REDIRECTS_AND_COLLECTIONS.md. Only production HTTP/www requests redirect
to the canonical HTTPS/non-www origin, retaining path/query and POST method/body.
Development and staging hostnames/ports stay local. Native TLS or a trusted
server-configured HTTPS environment avoids loops; arbitrary forwarded headers do
not bypass the rule. Signed callback URLs on canonical HTTPS do not redirect.

Stripe Fulfilment now supports live/test sk_/rk_ keys with matching publishable
keys across all groups. Page/action permissions, balance/fee/group limits,
reservations, Stripe idempotency and uncertain recovery remain. Reservations and
responses are mode-pinned; live transfers use explicit real-money confirmation.
No credentials, purchasing setting or opening-debit checkout calculation changes.
Deployment remains a backed-up live pull and read-only verification, with no real
payout or payment used as a smoke test. See the linked release for isolated tests.


## Legacy Credit Import menu and transaction grouping — 9 December 2026

Finance → Transactions excludes imported opening transactions. Classification uses
metadata.opening_balance (true/1), with a case-insensitive legacy-opening reference
match for older records. It does not depend on transaction type or date, so ordinary
manual credits/debits remain visible and future allocations stay grouped correctly.
The predicate applies before the main list's recent-row limit. No ledger rows,
account balances or import/allocation states are changed by this display grouping.

Legacy Credit Import is a standalone menu/page (legacy_balances.php), using the
existing import/register permissions and handlers. It retains the full pending/
allocated register and source preview, and adds a sortable/filterable paginated
list of all matching opening ledger transactions. No extra Finance tab is added.
The existing Finance shortcut points to this page with the updated name.

On first normal admin menu setup, the old default Legacy Opening Balances item is
renamed Legacy Credit Import and moved immediately after Bookings under the same
parent. A colliding following order is shifted while relative order is preserved.
Other Finance items/dividers, permissions and later edits to the renamed item stay
intact. New menu items receive that placement when created. Deleted menu items are
not revived. No environment-specific menu IDs or date cutoffs are hard-coded.

`php scripts/tests/legacy_finance_view.php` uses temporary MariaDB financial tables
and in-memory menu fixtures: grouping, malformed/null JSON, large imports/limit
ordering, unchanged ledger/balances, standalone view and idempotent menu placement.
`php scripts/tests/admin_menu_dividers.php` verifies existing role/divider behaviour.
No real imports, allocations or emails are performed by the tests.


## Temporary dashboard registration totals — 12 December 2026

Below the 2027 member/logbook cards, four cards show Users Registered,
Onboarded, New Joins and Still to Onboard. All exclude archived users.
Registered is completed onboarding plus users without a migration enrolment;
Onboarded requires completed_at; New Joins means no migration enrolment;
Still to Onboard means an unfinished, non-declined enrolment. Cancelled or
expired invitations remain unfinished. This temporary distinction relies on
the confirmed live rollout state: all imported accounts have been invited.
Uninvited imports in another environment would be counted as new joins.

## Confirm related account email changes — 15 December 2026

Changing a login email or a nonblank Person contact email on `/account` opens
one confirmation modal before saving any submitted details. The server retains
proposed fields, old/new addresses and candidate IDs for 15 minutes, bound to
the acting account and a random offer token. Passwords are never retained.
Cancel saves nothing. Save original change only, selected updates and Update all
commit the original form and chosen email updates in one transaction.
Login-to-People matches only active People owned by the account, using trimmed,
case-insensitive old emails; shared/other-owned/archived People are excluded.
The reverse direction offers only the same account's matching active, unprotected
login, requiring its current password and enforcing login email uniqueness.
Additional records retain their notification preferences. The original form's
other submitted details/preferences save normally on confirmation.
Stale original/matching records or validation failures roll back all changes.
The existing save helpers accept a schema-prepared flag so their DDL preparation
runs before this transaction, never inside it. No database migration is needed.

`php scripts/tests/account_email_changes.php` uses empty temporary users/people
tables and verifies preview without writes, ownership, selected/all updates,
expiry/tokens, transaction rollback, stale matches, reverse password/duplicate
and protected-login checks. No real records or emails are changed by this test.

`php scripts/tests/account_email_changes.php /tmp/ildra-email-change-modal.html`
then `node scripts/tests/account_email_changes.cjs /tmp/ildra-email-change-modal.html`
checks the actual modal at desktop/mobile widths, selected/all/cancel submissions
and horizontal overflow with network requests blocked and local pinned Bootstrap.

## Account authenticator section respects site switch — 15 December 2026

My Account shows the Authenticator app section only while the existing
`auth_app_login_enabled` setting is enabled. With the switch off, account setup,
confirmation and disable submissions are rejected and pending setup is cleared.
The previous disabled-site warning/setup controls are no longer shown. The
existing Admin Settings authenticator login switch controls visibility as well
as login availability. Existing authenticator registrations are retained.
Verification: actual section rendered with switch off/on, PHP syntax and diff
checks passed; no user authentication details were changed.

## Issue partial account credits from ride entries — 15 December 2026

The active entry list has a Credit action for users with Finance access and the
existing `finance.adjust_balance` permission. A popup shows ride, booking
reference, booking account, rider and original price; amount and reason are
required. The booking account receives the credit, even when the rider/contact
email belongs to someone else. No email-based account guessing is used.
Entries without an available active booking account have no Credit action.

`entry_credits.php` rechecks permission, entry/ride/account and a session-bound
single-use submission token. It calls the existing finance writer with a positive
manual_credit, leaving the entry and original price unchanged. The ledger stores
the booking reference, reason, ride/booking/entry/account IDs, rider and actor
identity. Existing manual-event adjustment reporting reduces the ride revenue
once. A lightweight `finance.entry_credit` audit entry provides the same context.
Successful submits redirect to the same ride's entry list; rejected amounts or
missing reasons retain the popup fields for correction. The finance writer automatically prepares the additive InnoDB
`finance_submission_claims` table before starting its transaction (manual equivalent:
`migrations/2026-12-19-finance-submission-claims.sql`). A unique submission claim
commits with the balance and ledger, preventing replay even if session cleanup is
lost after a server interruption. Failed writes roll back their claims for retry.

Entry-linked Payment Requests now derive the return ride from the validated
entry when saving, even if the incoming return query parameter was lost. The
form also retains the return ID explicitly. Existing standalone Finance requests
stay in Finance. A specifically linked ride outside the recent/upcoming shortlist
is included in the selector. Requests retain ride/entry/creator IDs; the entry
links back to the booking and reference, and paid Finance records retain those
ride/entry links. No request/payment is created just by opening a popup.

Checks: `php scripts/tests/entry_credits.php /tmp/ildra-entry-credit.html` uses
empty temporary tables and fake Stripe/email transports to verify a £5 credit
against a £20 entry, payer/rider distinction, permissions, ledger/audit references,
repeated submissions, invalid inputs and archived/withdrawn records. It executes
the actual Payment Request creation branch to check linked and standalone
redirects. `node scripts/tests/entry_credits.cjs /tmp/ildra-entry-credit.html`
checks popup details, partial amount, cancel/submission and desktop/mobile layout
with network blocked and local pinned Bootstrap. No real credit, payment request,
Stripe session or email is created by these checks.


## Record new and renewal logbook purchases — 19 December 2026

Newly completed logbook purchases persist `purchase_kind` (`new` or `renewal`)
on `horse_logbook_purchases`. An earlier valid year for the same horse, including
imported or expired history and gaps in renewal, makes the purchase a renewal.
No earlier year makes it new; a horse number alone is not used as proof of history.
Classification is computed server-side under the horse lock and saved in the same
transaction as the annual entitlement, for card, credit-only and shared helper
purchases. Later history changes do not change this recorded value.

Admin → Horses adds a sortable/filterable New / Renewal column immediately after
Logbook year, showing the classification of that same latest annual record.
Existing/imported rows remain NULL and show Not recorded; horses without a
logbook show a dash. No historical classifications are guessed or backfilled.
Missing historical data can therefore still cause a future purchase to be New;
the recorded value reflects the history available at purchase time.

`ensureHorseLogbookTables()` prepares the nullable column outside transactions;
`migrations/2026-12-19-logbook-purchase-kind.sql` is the manual equivalent.
Checks: `php scripts/tests/logbook_product.php`,
`php scripts/tests/durable_checkout.php`,
`php scripts/tests/durable_checkout_concurrency.php` and
`php scripts/tests/horse_purchase_kind.php`. Database checks use isolated fixtures,
mocked Stripe/mail and no real purchases. The actual Horses controller fixture
checks column order, latest-year alignment, unknown/absent records and filters.


## Manual logbook request reports — 19 December 2026

See LOGBOOK_REQUESTS.md. Horses adds a right-aligned Request Logbooks button.
Display Report shows selected unrequested purchases in a full-width report matching
the previous screenshot fields. Screenshot/Print does not mark anything. The
operator confirms only after capturing/printing/sending the report; Not yet or
print failure leaves purchases unrequested. Confirmed batches are immutable and
can be reopened/reprinted, with unique purchase claims preventing duplicates.
No automatic emails or real requests were sent during development.

The Horses year filter now uses available years newest first. Owner column and
lookup show registered user names, with ID-based filtering and name sorting.
Logbook request schema, eligibility, first-run historical review and isolated
functional/browser/concurrency checks are documented in LOGBOOK_REQUESTS.md.


## Continue campaign delivery after recipient problems — 19 December 2026

See CAMPAIGN_COMPLETION.md. Manual, automated/weekly and all reviewed onboarding
runs continue valid pending recipients after individual rejection, stale data or
uncertain transport results. Campaign-wide configuration, approval and environment
failures still stop delivery. Terminal reports show Completed with errors when
needed, with totals/reasons/history links and explicit evidence-based retry controls.
Retries use separate reviewed batches; successful and uncertain messages are never
automatically resent. Onboarding retries use fresh current-email-bound invitations.

A unique durable completion outbox independently claims one manager notification
per campaign/run. Notification failure/uncertainty is reviewed separately and cannot
restart recipient delivery. The existing cron dispatches summaries; report views
and the pinned CLI-only schema preparer send nothing. See the linked document for
schema files, manager destination fallback, isolated tests and backed-up ff-only
live deployment. No live campaign or manager email was sent during development.


## Onboard through password recovery and login — 19 December 2026

See ONBOARDING_RECOVERY_COMPLETION.md. A successful Forgot password reset and
verified sign-in now complete an existing unfinished onboarding enrolment, without
requiring the old invitation flow. Reset requests, failed resets and ordinary
logins without recovery proof do not complete it. Pending reminders stop, unused
setup links are revoked, and the default onboarding picker hides completed users.
Account/Person/horse details are retained without inventing confirmations.

The CLI-only reconcile_recovered_onboarding.php defaults to a read-only preview.
Its pinned/hash-reviewed apply locks/rechecks candidates, writes a private
mode-600 before-image and transactionally completes only supported recovered-login
histories. Ambiguous records remain for review. Live must pull the development
commit and run its own preview/apply after backup; no real live data or emails
are touched by the development tests. See the linked document for commands.

## Front-end notification preference synchronisation — 21 December 2026

My Account and My Profile → Edit Person now save the existing combined notification
choice to both the active User and active owned People sharing its nonblank email
(case-insensitive, trimmed). A Person with a different/blank email, an archived
Person or a shared/other-owned record cannot change the User preference. Other
owned People sharing the same email receive the same choice. Admin writers remain
separate. No historical preferences are reconciled automatically.

The existing confirmed email-change flow remains in place. After its selected
email updates, preference synchronisation uses the resulting matching addresses.
Normal front-end saves and synchronisation commit together, with schema setup
before the transaction. Tests: `php scripts/tests/account_notification_preferences.php`
uses SQLite in-memory fixtures for matching, exclusions, opt-in/out and rollback;
no real data or email is touched.
