# Zones

Reference for the Zones module — the funding-side pipeline built for the
**Funding Manager** role. Read this before changing any of it.

---

## 1. What a zone is

A zone says where the *funding* side has a project. It runs **beside** the
department pipeline and never writes to it: a project can be in the Permitting
department and the M1 zone at the same time, and neither one moves the other
(with the exceptions in §3).

Five zones, seeded by migration and not managed from the UI:

| Order | Slug | Name | On the board |
|---|---|---|---|
| 1 | `pre_ntp` | Pre NTP | **box** (since 2026-12-09) |
| 2 | `ntp` | NTP | column |
| 3 | `m1` | M1 | column |
| 4 | `m2` | M2 | column |
| 5 | `archived` | Archived | **box** |

`zones.show_in_list = 0` is what keeps a zone off the board's columns: it
becomes a **box**, opened from its own button above the columns
(`ZoneService::boxedZones()`, §5). A box is still a valid move destination and
keeps its tab on the project page. Pre NTP joined Archived as a box on
2026-12-09 (client request, migration `2026_12_09_000001`): projects wait there
from Engineering until the permit is approved, so the columns hold only work
the funding side can act on. This mirrors how `sub_departments.show_in_move_list` marks a
closed lane on the department side — same idea, opposite direction (a zone lane
is hidden from the *board*, not from the *move list*).

A project with `zone_id = NULL` is simply not in the module. Most of the
historic backlog is exactly that, by decision — see §4.

---

## 2. Where the code lives

| Concern | File |
|---|---|
| The whole brain | `app/Services/ZoneService.php` |
| Board, move + zone-fields endpoints | `app/Http/Controllers/ZoneController.php` |
| Config (entry, follow-up zones, zone fields, archive, role) | `config/zones.php` |
| Lanes | `zones` table, `App\Models\Zone` |
| Current zone | `projects.zone_id`, `projects.zone_entered_at` |
| History | `project_zone_movements`, `App\Models\ProjectZoneMovement` |
| Zone notes | `project_zone_notes`, `App\Models\ProjectZoneNote` |
| Zone files | `project_zone_files`, `App\Models\ProjectZoneFile` |
| Zone approval dates | `project_zone_dates`, `App\Models\ProjectZoneDate` (zones with `has_approval_date`) |
| Zone assignment + card note | `project_zone_assignments`, `App\Models\ProjectZoneAssignment`, `App\Services\ZoneAssignmentService` (§6) |
| Board fragment | `resources/views/zones/partials/board.blade.php` (+ `project-card`, `move-modal`) |
| Board's host page + tabs + JS | `resources/views/projects/index.blade.php`, `projects/scripts.blade.php` |
| Project page section (inside Project Activity) | `resources/views/projects/partial/zones-tab.blade.php` |
| Notes/files components | `App\Livewire\Project\NotesSection`, `EnhancedFilesSection` (zone mode) |
| Tests | `tests/Feature/ZoneWorkflowTest.php` |
| Routes | `routes/web.php`, `zones.index` (redirect) / `zones.board` / `zones.move` / `zones.fields`, gated `can:View Zones` |

---

## 3. How a project gets its zone

Exactly **two** things happen on their own. Every other zone change is the
Funding Manager pressing Move.

**Entry - arriving in Engineering (since 2026-12-09).** A project that arrives
in **Engineering** (`config('zones.entry.department_id')`, 3) from any
department, with no zone yet, is enrolled at **Pre NTP**.

- A project that already has a zone is never touched: a department move can
  never pull a zone backwards, and the Funding Manager's manual decision
  outranks the pipeline.
- Hook point: `ProjectController::moveProject()` calls
  `ZoneService::handleDepartmentArrival($project, $to)` after the department
  move commits. Project creation does not call it - no project is created
  straight into Engineering. The legacy `projectMove()` has **no** hook; its
  route is commented out.

**Permit approved - Pre NTP to NTP (since 2026-12-09).** The first time a
project's **Permit Approval Date** (`permitting_approval_date`, Permitting
department fields) goes from empty to filled, a project in **Pre NTP** moves to
**NTP** (`config('zones.permit_approval')`, `ZoneService::handlePermitApproval()`,
called from `EditFields::updateProjectFields()`). That takes it out of the Pre
NTP box and onto the board as a card. It is an `is_auto` move ("Permit Approval
Date entered."), so it fires any "Moved into NTP" finance milestone. The same
moment already emails every Funding Manager "Project Ready for NTP Submittal".

- **First entry only.** The form re-sends the date on every save, so only empty
  -> filled counts; a revised date moves nothing.
- **Never again for the same project.** A project that has been in NTP before
  (any `project_zone_movements` row into NTP) is not moved, so a date cleared
  and re-entered after the Funding Manager put the project back in Pre NTP
  leaves it there (client decision).
- **Only from Pre NTP.** A project in any other zone, or none, is left where it
  is - never pulled backwards.
- No backfill: Pre NTP projects whose date was entered before 2026-12-09 stay
  in Pre NTP until moved by hand.

**History.**
- Until 2026-12-03 a project was enrolled at Pre NTP on reaching **Deal
  Review**, promoted to NTP on reaching **Site Survey**, and a project created
  straight into Site Survey entered at NTP.
- 2026-12-03 to 2026-12-09 the entry was **Engineering -> Permitting**
  (Engineering complete), and it was the only automatic move. The projects the
  old rules had put on the board early were taken off by the one-off
  `php artisan zones:remove-before-engineering [--dry-run] [--except=<id> ...]`
  (run on production on 2026-12-03 with `--except=640`). **Do not run it
  again**: under today's entry rule it would take Engineering projects back off
  the board. Its departments are now fixed inside the command, not read from
  config.
- Until 2026-12-06 the Permitting -> Installation move that parks a project for
  the NTP Approval Date also lifted it from Pre NTP to NTP
  (`enterForFollowUp()`); removed at the client's request. Parking still leaves
  the zone alone (§7, `docs/follow-ups.md`).

### Finance options kept off the board ("Show in Zones", 2026-12-11)

A Cash deal has no lender, so the funding side has nothing to do with it. Each
finance option has a **Show in Zones** Yes/No dropdown in Operations → Finance
Options (`finance_options.show_in_zones`, default Yes); migration
`2026_12_11_000002` set **Cash** to No. A project whose deal carries an option
set to No:

- is **never enrolled**: `ZoneService::enroll()` and `backfill()` return early
  (`keptOffZones()`), and the three backfill commands skip it;
- is **hidden from the board**, every lane, both boxes and their badges, even if
  it still has a zone (`Project::scopeShownInZones()` in
  `ZoneController::filteredProjects()`); the option is not offered in the
  board's finance filter.

A project with no finance option stays on. A deleted option still counts.
Cash has no zone-triggered milestones, so nothing it pays waits on a zone.

The projects already on the board are taken off by the one-off
`php artisan zones:remove-hidden-finance-options [--dry-run] [--except=<id> ...]`:
zone and `zone_entered_at` cleared, pending zone follow-ups resolved, an
activity entry written. The zone history (`project_zone_movements`) is **kept**.
A project with zone notes, files or dates is listed and left in its zone (still
hidden from the board, and its project page keeps the Zones section so that
work stays readable).

Not handled: a deal switched from Cash to a loan after it passed Engineering
is not enrolled on its own - the Funding Manager places it. Switching an
option back to Yes shows only the projects that still have a zone.

---

## 4. The backfill (why most projects have no zone)

The migration enrolled **only the projects sitting in Deal Review at the time**
(3 rows), at Pre NTP, each with an `is_auto` movement row. Everything further
down the pipeline was left alone on purpose: the Funding Manager pulls in what
they want by hand rather than inheriting a board of hundreds of projects at the
wrong stage.

Consequence to remember: **a project with no zone shows no Zones section** on its
project page, and appears on no lane.

### The catch-up (`zones:backfill`)

The client later asked for every *active* project - everything not sitting in
the operations Archive - to appear on the funding board, placed by the
department it is in. That is a **one-off catch-up, not a new rule**:

| Department | Zone |
|---|---|
| 1 Deal Review | Pre NTP |
| 2 Site Survey, 3 Engineering, 4 Permitting | NTP |
| 5 Installation, 6 Inspection | M1 |
| 7 PTO, 8 Certificate of Completion | M2 |
| 9 Archive | left alone |

`php artisan zones:backfill [--dry-run] [--limit=]` places every project that
has **no zone yet**; the mapping lives in `config('zones.backfill')` and the
command is `App\Console\Commands\BackfillProjectZones`.

What it deliberately does not do:

- **It never touches a project that already has a zone**, so a placement the
  Funding Manager made by hand outranks it, as everywhere else in this module.
- **It changes nothing about how projects are enrolled from now on.** That is
  the entry rule in §3 (Engineering → Permitting enters at Pre NTP), not this
  mapping. Run the catch-up once; new work carries on by the rule.

`zone_entered_at` is set from the first task opened in the project's current
department, not from the moment the command ran, so the board's "in this zone"
reads as the age of the real stage. Each placement writes an `is_auto` movement
row, so the history says the system did it. Running it twice places nothing the
second time. Covered by `tests/Feature/ZoneBackfillTest.php`.

### The Engineering catch-up (`zones:backfill-engineering`, 2026-12-09)

Goes with the 2026-12-09 entry rule: the projects already sitting in
Engineering made that arrival before the rule existed, so they have no zone.
The client asked for them to be put in Pre NTP too.

`php artisan zones:backfill-engineering [--dry-run] [--limit=]`
(`BackfillEngineeringProjectZones`) puts every project in
`config('zones.entry.department_id')` with no zone into Pre NTP, through
`ZoneService::backfill()`: a project with a zone is never touched, no finance
milestone fires, each placement writes an `is_auto` movement row, and
`zone_entered_at` is when its current Engineering stint began (the latest task
opened there). `--dry-run` lists the projects. Running it twice places nothing
the second time. Covered by `tests/Feature/ZoneBackfillTest.php`.

### The archive catch-up (`zones:backfill-archive`, 2026-12-07)

The catch-up above left the operations Archive (department 9) out, so a
project archived there before the module existed - or archived without ever
being enrolled - had **no zone**: the Funding Manager could not find it
anywhere, the board's Archived view and its search included (both read only
`zone_id`). On production that was 320 of the 401 projects in department 9.
The client asked for them to appear under **Archived**.

`php artisan zones:backfill-archive [--dry-run] [--limit=]`
(`BackfillArchivedProjectZones`) puts every project in
`config('zones.operations_archive_department_id')` with no zone into the
Archived zone, through the same `ZoneService::backfill()`:

- A project that already has a zone is never touched, so the ones a Funding
  Manager kept in M2 after operations archived them stay in M2.
- No "Moved into" finance milestone fires; each placement writes an `is_auto`
  movement row.
- `zone_entered_at` is when it was archived: the first task opened in the
  archive department, else the latest `completed_at` among its tasks (some
  archived projects have no archive task), else now.
- Like the other catch-up it is not a rule: a project archived in operations
  from now on, without a zone, is still not placed (it never reached the
  funding side).

Covered by `tests/Feature/ZoneBackfillTest.php`.

---

## 5. The board

**The board is not a page of its own — it is the "Zones" tab of the projects
page.** `/projects` carries an `Operational | Zones` switch at top centre
(`projects/index.blade.php`); Operational is the department board that was always
there, Zones is this one. `/zones` only redirects to `/projects?tab=zones`, which
is also where the sidebar's Zones item points.

**Kanban.** `zones.board` returns a *fragment*, not a page: one column per
`show_in_list` zone (NTP, M1, M2) side by side, that zone's project cards stacked down the
column. Columns scroll sideways when there are more than fit; cards scroll inside
their own column so the headers stay put.

Every column is the **same fixed height** (`height: 72vh` + `align-items:
stretch`), whatever it holds. Letting them size to their content made an empty
zone collapse to a bare header and the board look broken.

The department filter is a **full-width segmented tab strip**, not a dropdown —
the same look as the project page's `#departmentDetailTabs`, rebuilt inside
`board.blade.php` because those rules are scoped to that page's own wrapper.

**The card is the projects page card** — same header, avatar, days badge, info
rows, progress bar and notes strip — plus two board-only bits: "In this zone"
(from `zone_entered_at`) and a Move Zone button. It is written **null-safe**
(`zones/partials/project-card.blade.php`): a zone can hold a project with no
active task, no finance option and no sales partner, none of which the projects
page ever has to survive.

It is also **deliberately more compact** than the projects page card. At the
original size one card filled a column and the next project was hidden below the
fold with nothing to say so. Three things fixed that, and all three should be
kept: the project code sits in the header instead of costing an info row, the
notes strip is one truncated line (full text in its `title`), and the paddings /
font sizes are trimmed throughout. On top of that `.zone-column-body` styles its
scrollbar rather than leaving it as an overlay one, so a column with more cards
below actually looks scrollable.

**Boxes.** Pre NTP and Archived are not columns. Each has a button at the right
of the filter row (count badge = the projects in it that pass the board's search, department
and finance filters - with none set, every project in it; since 2026-12-09, so
a search shows "1" on the box a match sits in), and `box=<slug>` swaps
the columns for that zone's single column, with a Back to Zones button in its
place and the other box still one click away. `archived=1` is the older
spelling of `box=archived` and still works; a slug that is not a box shows the
columns. All filters apply inside a box.

The fragment carries its own search box, department strip and box buttons;
`projects/scripts.blade.php` re-fetches it on any of those, and again whenever the
move modal fires `zone:moved`. Because the whole fragment is replaced on every
fetch, the current filters are held in the page's `zoneBoard` JS object rather
than read back off the markup, and the search box is re-focused after a
search-driven re-render so typing is not interrupted. Filters are applied in
`ZoneController::projectsFor()`, so a column's count always matches its cards.
`?box=pre_ntp` / `?box=archived` swaps the open columns for that box's single
column.

**Finance option filter.** The dropdown at the left of the filter row
(`#zoneBoardFinance`, sent as `finance`) narrows every lane - and the
Archived view - to one finance option, read from the deal
(`customer.finances.finance_option_id`). `none` (`ZoneController::NO_FINANCE_OPTION`)
shows the deals with no finance option. Its choices are every live finance
option plus any removed one a zoned project still carries, so no project
becomes unreachable when an option is deleted. Like the department filter it is
applied in `projectsFor()` and held in the page's `zoneBoard` JS object.
Covered by `ZoneBoardFinanceFilterTest`.

**Every lane is ordered by the customer's sold date, oldest first** — the funding
side works its backlog from the oldest deal down, so the card that has waited
longest sits at the top of its column (it was the most recent zone entry before).
`projectsFor()` left joins `customers` for it and pins the select to `projects.*`
so the join cannot overwrite the model's own columns; a project with no sold date
lands at the end of its lane rather than the front, since NULL sorts first on a
plain ASC in both MySQL and SQLite. Covered by `ZoneWorkflowTest`.

Moving is the **only** write the board makes: `POST /zones/move` with
`project_id`, `zone_id` and an optional `note`. Any zone is a valid destination,
forwards or backwards, the archive included. A move to the zone the project is
already in is refused with 422. **Moving forward needs the fields of the zone
being left** (since 2026-12-15) — see §7.

**Dragging a card (2026-12-15).** A card can also be dragged to another column
(NTP / M1 / M2, mouse only, never inside a box) or its Assigned To row clicked.
Both open the board's card popup (`zones/partials/board-card-modal`): move
reason (the `note` above), plus the §6 zone assignment - Funding Manager, card
note, follow-up date and its own follow-up note. "Save & Move" sends
`/zones/move` with `with_assignment=1` + `employee_id` / `card_note` /
`follow_up*` only when the assignment changed; the move and the assignment are
written in one transaction, the assignment against the zone moved INTO, and a
non-Funding-Manager assignee refuses the whole request before anything moves.
The row's "Save" posts `/zones/assign`. The Move Zone button and its modal are
unchanged and still the way into Pre NTP / Archived.

---

## 6. The project page's Zones section

**Inside the "Project Activity" tab, directly under the department section** —
not a tab of its own. Rendered only when the project has been enrolled
(`$project->zone_id` is set) and the viewer has `View Zones`.

It is deliberately built from the *same pieces* as the department section above
it, so the two read as one design: the `department-detail-heading` pill, the
identical `nav nav-tabs project-department-tabs tab-body-header rounded
justify-content-center mb-4` tab bar with `01 Pre NTP`-style labels, and the same
`row clearfix sample-activity-grid` → `col-lg-8 sample-notes-column` +
`col-lg-4 sample-files-column` grid. The **Zone History** panel sits under the
notes column in a `project-section-panel` / `department-fields-frame`, exactly
where **Department Fields** sits in the department section.

Above the tab bar sits the `zone-status-bar`: one full-width bar the same width
and frame as the tab strip below it, with "Current Zone / <name> / days in zone"
on the left and the Move Zone button on the right. It is deliberately a single
bar rather than a row of loose pills - two competing gradient pills next to muted
text read as clutter.

**Every zone gets a tab** — all five, not only the ones the project has been
through. This is a deliberate difference from the department tabs (which show
only visited departments): a zone the project has not reached yet simply opens
empty. The tab the page opens on is the zone the project is in right now.

**Only the current zone's tab is editable.** Every other zone tab is read-only:
no note box, no upload button, and no edit/delete control on the notes and files
already in it. This matches the department tabs, which only let you write in the
department the project is in.

Each zone sub-tab has its own **Notes** and **Files**, scoped to project + zone:

- Notes are `NotesSection` in **zone mode** (`zoneId` set). Same component, same
  blade, same `@mention` + notification + e-mail behaviour as a department note —
  it just reads/writes `project_zone_notes`. The "Show to Customer" toggle is
  hidden in zone mode: the customer tracking page reads `department_notes`, so
  the toggle would promise something that cannot happen.
- Files are `EnhancedFilesSection` in **zone mode**, reading/writing
  `project_zone_files` on the same `projects/` disk folder.

Both are gated by `$showEditFields`, which in zone mode is
`$zoneId == $projectZoneId` — the project's current zone. That one flag drives
three things in each blade: the note box / upload button, the per-note
edit+delete icons, and the per-file delete + inline title editing. All three
carry a `!$zoneId ||` guard so **department tabs keep their existing behaviour
untouched**. Mentions raised from a zone note still fill
`notes_mentions.department_id` (with the project's department) so every existing
mention query keeps working, plus a new `zone_id`.

### Zone assignment, card note and follow-up (added 2026-12-03)

The status bar's **Assign** button opens `zones/partials/assign-modal.blade.php`:
the funding side's **own** assignment, asked for by the client so a Funding
Manager can hold a project without disturbing Operations.

- Assignee = any **Funding Manager with an employee record**
  (`ZoneAssignmentService::candidates()`), themselves included. Anyone with
  `View Zones` may assign (Funding Manager, Admin, Super Admin).
- Stored in **`project_zone_assignments`**, one row per save; the latest row
  (`Project::zoneAssignment`) is the current assignee and the **zone card note**.
  The zone board card and the status bar read it. **The department task is never
  written**, so the page header's "Assigned:" and the Operations card note stay
  as they were.
- An optional **follow-up** goes into `project_follow_ups` with `zone_id` set
  and **no department**. It reaches the assignee's Dashboard ("Follow Up
  Tasks", tagged *Zone: <name>*) like any other follow-up, and every Operations
  follow-up query filters on `department_id`, so none of them touches it. A new
  zone follow-up resolves the project's previous pending zone follow-up, and
  never an Operations one.
- Endpoint `POST /zones/assign` (`ZoneController::assign`), refused for a
  project with no zone or an assignee who is not a Funding Manager. Each save is
  an activity-log line. Covered by `tests/Feature/ZoneAssignmentTest.php`.

**Why separate tables and not a `zone_id` column on `department_notes` /
`project_files`:** those two are read by the department tabs, the customer
tracking page and the follow-up chases, several of them without an `ungrouped()`
guard. A zone row landing in them would surface in all three.

---

## 7. Zone fields

Each zone tab carries a small "**<Zone> Fields**" panel. **Since 2026-12-04 (client
request) a zone's approval is filed in the zone that comes AFTER it** - the
approval arrives once the project has moved on - and every zone records when its
own paperwork was submitted:

| Tab | Fields, in order |
|---|---|
| Pre NTP | - |
| NTP | NTP Submittal Date |
| M1 | NTP Approval Date, M1 Submittal Date |
| M2 | M1 Approval Date, M2 Submittal Date, M2 Approval Date |

`ZoneService::tabFields($zone)` is the one list both the tab and
`ZoneController::fields()` read: the `projects` columns in `zones.zone_fields`,
then an earlier zone's approval date sent here by `zones.approval_date_tab`, then
the zone's own submittal date, then its own approval date (unless sent
elsewhere). **A zone date belongs to the zone it is named after, not to the tab
that shows it**: the M1 Approval Date typed in the M2 tab is stored under M1 and
fires M1's finance milestones exactly as before. Only where it is typed moved -
and since only the current zone's tab is editable, it is now filed once the
project is in M2. No project moves automatically when one of these is filed.

Before 2026-12-04 the NTP tab held the NTP Approval Date and each of M1 / M2
held its own approval date; there were no submittal dates.

### Why it moved here

The NTP Approval Date used to be a **Deal Review department field**. It is a
funding fact, not an operations one, so it now belongs to the funding side
alone:

- it was removed from the Deal Review edit **and** view field panels
  (`livewire/project/project-fields/edit-fields.blade.php` / `view-fields.blade.php`)
  and from `EditFields`, which no longer holds or writes the property;
- migration `2026_08_28_000007_remove_ntp_approval_date_from_deal_review_fields`
  deleted its `project_department_fields` row, so a project can leave Deal
  Review without it;
- the column stays and every existing value stays.

**Filing it here is what releases a project waiting for it.** Operations used to
be refused the Permitting → Installation move without the date; that move now
goes through and parks the project in **Install Pending Document**, a lane closed
to manual moves, until this tab supplies the date — see the NTP approval chase in
`docs/follow-ups.md`. So this tab is not a convenience any more: it is the only
place the date is collected, and the project cannot leave the parked lane until
the funding side files it. The intake form and the customer-create form still
capture it on creation, which keeps such a project from ever being parked.

`ZoneController::fields()` therefore calls `DocumentFollowUpService::sync()`
after the write. Do not remove that call — without it the project stays parked
with the date already on file.

**One rule bends for a field a chase is waiting on**, and it is needed or the
project is stranded — the field is what releases it and only this side can file
it. (Parking does NOT move the zone: until 2026-12-06 it promoted the project to
NTP, removed at the client's request. This rule is what lets the date be filed
from Pre NTP.)

- **The awaited field stays writable from its own tab whatever the zone.** A
  project in Pre NTP or NTP still shows an editable NTP Approval Date (and a Save
  button) in the **M1** tab while the chase is open —
  `DocumentFollowUpService::isAwaitingColumn()` is what both the tab and
  `fields()` ask. Every other field in every other zone tab keeps the read-only
  rule exactly as before.

### The fields in the tab

`config('zones.zone_fields')` maps a zone slug to the `projects` columns its tab
collects, and `config('zones.approval_date_tab')` sends a zone's approval date to
a later tab:

```php
'zone_fields' => [
    'm1' => [
        'ntp_approval_date' => ['label' => 'NTP Approval Date', 'type' => 'date'],
    ],
],
'approval_date_tab' => ['m1' => 'm2'],
```

Each tab renders its "**<Zone> Fields**" panel above Zone History, in the notes
column — the same `project-section-panel` / `department-fields-frame` frame the
department section uses. It follows the section's existing rule: **editable only
while the project is in that zone**, read-only (`@disabled`) in every other tab,
exactly like the notes and files beside it.

Saving posts to `POST /zones/fields` (`ZoneController::fields`), which refuses
anything but the project's **current** zone (plus the awaited-field exception
above) and writes only the fields that tab declares — so the
endpoint can never be talked into writing an arbitrary project column. Each
write gets its own activity-log line.

**The form is a real form, not a JavaScript-only one.** It carries
`action="/zones/fields"`, `method="POST"`, `@csrf` and hidden `project_id` /
`zone_id`, and the endpoint answers a non-JSON post with a redirect back and a
flash message. The tab still saves with `fetch` when its script runs; the point
is that when the script does *not* run — a blocked or broken script on the
project page, an extension, a stale page — the button saves instead of appearing
to do nothing. "The Save button is there and nothing happens" was the actual
report. On success the page reloads, because saving the date can move the
project out of its parked lane and the rest of the page would otherwise still
show the old one.

### A zone's approval and submittal dates (M1, M2, …)

Separate from `zone_fields`: a zone with **`zones.has_approval_date = 1`** keeps
a "**<Zone> Approval Date**" (M1 and M2 today; NTP is off, because its date is
the older `projects.ntp_approval_date` column above), and a zone with
**`zones.has_submittal_date = 1`** a "**<Zone> Submittal Date**" (NTP, M1, M2).
Both live in **`project_zone_dates`** (one row per project + zone, columns
`approval_date` / `submittal_date`), not on `projects`, so a new zone never
needs a new column.

- They post as `zone_<slug>_approval_date` / `zone_<slug>_submittal_date` to the
  same `POST /zones/fields`, and follow the plain rule: writable only from the
  tab of the zone the project is in (no chase waits on them, so there is no
  awaited-field exception).
- **A submittal date is a record only** - nothing fires on it, by the client's
  decision. A row holding only a submittal date has `approval_date` NULL, and
  the finance milestones read `approval_date IS NOT NULL`, so it raises nothing.
- `ZoneService::approvalDate()` / `setApprovalDate()` read and write it. Filing
  a date fires the finance milestones that wait on it (below). It is re-saved
  on every submit so a milestone added later fires on the next save; the
  activity log only records an actual change.

### Zones and finance milestones

A finance option's milestone (Operations → Finance Options) can be triggered by
a zone in two ways, both offered straight from the `zones` table:

- **"<Zone> Approval Date"** (`trigger_type = zone_date`) — fires when that
  date is filed. Every zone with `has_approval_date` offers it.
- **"Moved into <Zone>"** (`trigger_type = zone_entered`) — fires from
  `ZoneService::applyMove()` when the project enters the zone, by hand or
  automatically. Every zone but the archive offers it. **`zones:backfill` does
  not fire it** (placing old work is not reaching the zone now).

A milestone fires once per project at most, so moving out and back in raises
nothing new. See the Finance milestones section of `CLAUDE.md`.

### Moving forward needs the zone's fields (since 2026-12-15)

Until 2026-12-15 no zone move was gated. Now (client request) a move **forward**
out of a zone needs that zone's own tab fields filled - the fields of the zone
being LEFT, as a department move needs its department's fields:

| Leaving | Needs |
|---|---|
| Pre NTP | nothing |
| NTP | NTP Submittal Date |
| M1 | NTP Approval Date, M1 Submittal Date |
| M2 | M1 Approval Date, M2 Submittal Date, M2 Approval Date |

- `ZoneService::fieldsNeededToMove($project, $target)` is the rule: the empty
  `tabFields()` of the current zone, or nothing when the target is not later in
  `order` (a move back) or is the archive.
- **Only `ZoneController::move` asks** - the board's drag popup, the Move Zone
  button and the project page's zone bar all post there. The automatic moves
  (enrolment, Permit Approval -> NTP, the backfills) call the service and are
  never held.
- A refusal is a 422 with `requires: zone_fields` and `missing_fields`
  (`input`, `label`, `type`). The board popup asks `GET /zones/move-fields` on
  drop and shows the empty fields as inputs; "Save & Move" sends them as
  `fields[<input>]`, and they are written through the same code as the tab's
  Save (`saveTabFields`: activity log, chase sync, date milestones) in the move's
  transaction. The Move Zone button just shows the message.
- Skipping a zone (NTP -> M2) asks only the zone being left, not the one skipped.

A move may still *raise* a finance milestone afterwards; the move is already
written by then and a milestone failure is only logged. The NTP Approval Date
still holds up a *department* move too (Install Pending Document), as before.

---
## 8. Access

One permission, **`View Zones`**, granted by migration to **Funding Manager**
and **Admin**. Super Admin passes every gate already (`Gate::before` in
`AuthServiceProvider`).

The Funding Manager role also received the project-page permissions it needs to
work a project it opened from a zone (`View Project`, `Notes Section`,
`Files Section`, `View Financial Details`, …). **`Project Move` is deliberately
not among them** — a Funding Manager moves zones, never departments.

Two role shapes, two experiences (`User::isZoneOnlyUser()` /
`User::isFundingManager()`):

- **Funding Manager only** — no Operations side at all. They land on `/projects`
  like everyone else, but the page renders **only the Zones tab** (the
  Operational tab and its pane are not output at all, and `projectList()` is not
  even called), the sidebar shows only Zones, and on a project page the
  **department move bar** is hidden. **Department Fields** are shown
  **read-only** in every department tab (since 2026-12-08, at the client's
  request - the funding side needs dates such as Solar Install / Inspection
  Approval): `project-fields.blade.php` never mounts `EditFields` for them, and
  `EditFields::updateProjectFields()` refuses them (403) as a backstop. The
  zone bar also names the department > sub-department the project is in.
  Their **Zones section comes first** in Project Activity, above the department
  section (which then gets a "Project Notes" heading); for everyone else the
  department section stays first and Zones at the bottom (`$zonesFirst` in
  `projects/show.blade.php`).
- **Funding Manager + another role** — both tabs, Operational active by default
  (`?tab=zones` opens on Zones). Their other role's rights are completely
  untouched: they still see Department Fields and can still move departments.

Everyone else sees no trace of the module.

---

## 9. Gotchas

- **Zone rows are keyed by slug, not id.** `config/zones.php` and
  `Zone::isArchive()` look zones up by slug; never renumber or rename a slug
  without updating the config.
- **`php artisan view:cache` does not lint the compiled PHP.** After a Blade
  change here, compile then `php -l storage/framework/views/*.php` (same gotcha
  as the follow-ups work).
- **The Zones section shares the department section's CSS**, and the workspace
  redesign styles the detail tab bar by **id**, not by class. Every
  `#departmentDetailTabs` rule in `show.blade.php` therefore also lists
  `#zoneDetailTabs` — five rule groups around line 1400. Add a new
  `#departmentDetailTabs` rule and you must add `#zoneDetailTabs` beside it, or
  the zone tabs silently fall back to the plain `.project-department-tabs` look.
  The heading reuses `.department-detail-heading` and the labels reuse
  `.department-detail-tab-title`, both of which are class-scoped and need nothing.
- **The notes/files blades are shared with the department tabs.** Any change to
  `livewire/project/notes-section.blade.php` or `enhanced-files-section.blade.php`
  must keep the `$zoneId ? … : …` branch in `$showEditFields` intact, or one of
  the two modes silently loses its editor.
- **`customers` has no `name` column** — it is `first_name` + `last_name`. The
  board's search builds the full name by hand. It also matches the customer's
  address: street, city, state and zipcode each on their own, and the whole
  address as typed with or without commas ("12 Oak St, Fresno, CA 93722").
- **The board's cards are ajax-injected**, so the Move button's click handler in
  `move-modal.blade.php` is **delegated** off `document`. Binding it to the
  buttons directly works once and then silently dies on the next filter change.
- **The card's CSS is duplicated, on purpose.** The projects page keeps its card
  styles inside `project-list.blade.php`, which is itself an ajax fragment; the
  board cannot rely on that fragment having been loaded. `board.blade.php`
  therefore carries its own copy, scoped under `.zone-board`. If the projects
  page card is restyled, mirror it there.
- **`.btn-outline-*` is NOT themed.** `layouts/master.blade.php` paints
  `.btn-primary` / `.btn-success` / `.btn-dark` with the brand gradient but
  leaves outline buttons on Bootstrap blue (`#0d6efd`), which reads as a foreign
  colour in this warm palette. The board paints its own outline buttons; do the
  same for any new one.
- **Column headers are deliberately a soft tint, not the gradient.** Four
  saturated `--solen-gradient` bars side by side were too loud, so the header is
  `--solen-primary-soft` with warm text and the column body carries a 3.5%
  orange wash. The card header itself is untouched — it must keep matching the
  projects page.
- **A zone field has exactly one owner.** `ntp_approval_date` is the funding
  side's now; do not put it back in the department field panels. Two panels
  writing one column is how the value silently disagrees with itself.
- **Zone moves are never gated on a field.** If a project field has to be
  present before something happens, that belongs on the department move
  (`ProjectController`), not here. `ZoneController::move()` has no field logic
  at all — keep it that way.
- **Deploy:** this touches Blade views, so after pushing run `php artisan
  view:clear && php artisan cache:clear && php artisan config:clear` on the
  server (see the deployment gotcha in `CLAUDE.md`).

---

## 10. Adding a sixth zone

1. Insert the row in `zones` (slug, name, order, `show_in_list`,
   `has_approval_date`) via a migration. With `has_approval_date = 1` its tab
   collects "<Zone> Approval Date", and the finance-milestone trigger list
   offers "<Zone> Approval Date" and "Moved into <Zone>" — no code change.
2. If it takes part in an automatic rule, extend `config/zones.php` and
   `ZoneService::handleDepartmentArrival()` / `handlePermitApproval()` —
   nothing else reads those rules. With `show_in_list = 0` it is a box (§5),
   which needs no code either.
   Fields of its own are config too: `zone_fields` (§7). A field listed there
   must not also live in the department field panels.
3. Add a case to `tests/Feature/ZoneWorkflowTest.php`.

Nothing else is hard-coded to five zones: the board, the move dropdown and the
project tabs are all driven by the table.
