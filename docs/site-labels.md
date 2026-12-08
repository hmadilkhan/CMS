# Same-name projects and the Site Label

Customers come back for a second house, a unit, an ADU, or a new deal after a
cancelled one, and two different people can share a name. Every project has a
unique number (`projects.code`), but most screens and emails showed only the
name (`First-Last`), so same-name projects could not be told apart. In
December 2026 production had 10 such name groups (23 projects), and staff had
worked around it by typing the address into the customer's **last name**
("Guan - 61st Ave", "Johnson (5475)") on 21 more.

## The rule

- `projects.site_label` (nullable, ≤ 60 chars) holds a few words that set the
  project apart: "Oak Street", "Unit A", "ADU", "2nd Deal".
- The project name is built from it: `First-Last - <Site Label>`
  (`ProjectSiteLabelService::projectName`). Every screen, email, report and the
  assistant that reads `project_name` / `display_name` shows it without change.
- **New project** whose first + last name another live project already has
  (letters only, case ignored: "Shu Hui-Yang" = "shu Hui Yang") **always gets a
  label**: the one typed, or else the street without its house number ("33 Pine
  Avenue" -> "Pine Avenue"). The form fills it in and the server does the same
  if it arrives blank (`labelForNewProject`), so the user never has to stop.
- Two projects of one name may **not share** a label (typed or from the
  street) - that is the only error.
- **Existing projects never change by themselves** (decided 2026-12-08, until
  the client confirms otherwise): creating a same-name project leaves the older
  ones as they are, and editing an older one does **not** require or add a
  label - the field is optional there and the name changes only when somebody
  types a label. Until then its `#code` sets it apart.
- The customer's own first / last name stays clean.

Brain: `app/Services/ProjectSiteLabelService.php` (`sameName`, `labelError` /
`validateLabel`, `matches`; `plannedLabels` only for the command below).

## Where it shows

| Place | What |
|---|---|
| Customer create / edit, intake create / edit | **Site Label** field after Preferred Language + live duplicate check (`customer/partials/site-label*.blade.php`) |
| Projects board card | Name, then `Site Label · #code` on a second line (the name box is only 150px wide) |
| Project page header | `Site Label` and `#code` chips beside the name; "Same name:" links to the other projects of that name the user may open |
| Transaction Portal "+ New" and Import preview pickers | `#code · name · city` (`TransactionImportService::pickableProjectLabels`); used to append the internal id `(#7)` to duplicates |
| Board search | `#1590` finds project 1590 |
| Assistant | `projects.site_label` is allowlisted and searchable |

## The live duplicate check

`GET customers/same-name-check` (`SameNameCheckController`) takes first / last
name, email, phone, street, the label box and, on edit forms, `customer_id`
(its own project is not a duplicate of itself). It returns the matches with why
they match (Same name / email / phone), whether a label is required (new
projects only - `editing` is true on an edit form and then it never is), the
suggested label, the error the label would get on save, and the name it will
be saved as.

- Allowed for `Create Customer`, `Edit Customer`, or the intake roles
  (Sales Person / Sales Manager).
- A match the user may not open (`Customer::accessibleBy`) is **counted, not
  described** (`hidden`), so another sales partner's customer never shows.
- Email / phone matches only warn; only the name makes the label required.

On a create form the label is filled from the street while the user has not
typed one (clearing the box hands it back to the autofill). On an edit form
nothing is filled in: a label already on file is kept, and an empty one stays
empty unless typed.

## Saving

`CustomerController::store/update` and `IntakeFormController::store/update`
validate the label (`validateLabel`, error on `site_label`; `required: false`
on update) and save `project_name` + `site_label` - for that project only.
Store first passes the label through `labelForNewProject`. An update request that
does not carry `site_label` at all keeps the label on file.

## Existing data: `php artisan projects:site-labels [--dry-run]`

**Not run, by decision (2026-12-08): the team adds labels by editing the
customers themselves**, including moving the ones typed into last names
("Guan - 61st Ave") into the field. The command stays for if that changes.
Not run by `deploy.sh`. If it is ever run: `--dry-run` first and have the list
approved - pass 1 changes customer names.

1. Labels typed into a name move out of it: last name `Guan - 61st Ave` →
   `Guan` + label `61st Ave`; `Johnson (5475)` → `Johnson` + `5475`; first name
   `Nathan - SB9` → `Nathan` + `SB9`. Only ` - ` with spaces counts, so a
   hyphenated surname stays.
2. Same-name groups: each project without a label gets its street. Pairs at the
   same street get one label (the older project) and the rest are listed under
   "no label could be chosen" - give those a label by hand on the customer form.

Live projects only; a project that already has a label is never changed; safe to
run again.

Covered by `tests/Feature/ProjectSiteLabelTest.php`.
