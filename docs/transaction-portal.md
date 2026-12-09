# Transaction Portal

Finance → Transaction Portal (`/transaction-portal`). Money coming in and going
out, one week (Sun–Sat) or one month at a time. The design is the approved
prototype; keep the screen as it is.

## Sections

| Key | Section | Rows | Placed in the week by |
|-----|---------|------|-----------------------|
| `ear` | Expected Accounts Receivable | `account_transactions`, `status = Open`, `amount > 0`, `awaiting_email_trigger = 0` | `due_date` (falls back to `transaction_date`) |
| `aar` | Actual Accounts Receivable | one item per payment received on them (`transaction_payments`), part payments too; a row closed before payments were recorded one by one shows its one settlement | `paid_on` (`settled_date` for the old rows) |
| `com` | Commission Payable | `payee = sales_partner`, `amount < 0` | `due_date` (falls back to `transaction_date`) |
| `lab` | Labor Payable | `payee = sub_contractor`, `amount < 0` | `due_date` (falls back to `transaction_date`, the Inspection Approval Date) |
| `mat` | Material Invoices Payable | `project_invoice_details`, `invoice_type = material` | invoice date + `material_due_days` (30) |
| `oth` | Other Payables | `amount < 0` with any other payee (Supplier, Others, Customer, a user-added payee) or none | `due_date` (falls back to `transaction_date`) |

**Other Payables** (added 2026-11-10) behaves exactly like Commission / Labor:
same permission (`Transaction Portal Other Sections`), Mark as paid, Reopen,
batch, "Earlier, still open", past-week rule, and it counts in the Payables
due tile and the Net position. Payees with their own section are
`TransactionPortalService::OWN_SECTION_PAYEES`; the money-out sections are
`PAYABLE_SECTIONS` (the controller's pay-run / reopen checks and the page's
`PAYABLES` list read it - keep them in step). Before this, those rows were saved
but never shown in the portal. The CSV export has a `Payee` column, last, so the
existing columns keep their place.

**Layout.** Lanes are `minmax(236px, 1fr)`, so six fit a ~1,510px window
(1920 at 125% scaling is 1,536). Below that only the board scrolls sideways,
inside `.board-scroll`: `.tp` is a grid with `grid-template-columns:
minmax(0, 1fr)` and `.tp > * { min-width: 0 }`. Without those, its implicit
`auto` column grew to the board's minimum width and the WHOLE page scrolled,
cutting off the title and header (reported 2026-11-10 at ~1,550px). A card's
`.main` is `minmax(0, 1fr)` too, so a long project name ends in "…" instead of
pushing the card out of its lane. Checked in headless Edge at 1366 / 1550 /
1920.

Each section shows the rows that fall in the period **plus every earlier row
that is still Open** ("Earlier, still open", in red), so nothing overdue drops
out of sight. Expected AR shows every open money-in row dated up to the end of
the period. A payment leaves Expected AR the moment it is closed and appears in
Actual AR under the week it was received.

**A past week or month is closed.** Once a period's last day is before today,
its Commission, Labor, Material and Other sections show only the rows **paid** in it.
An unpaid payable is no longer listed under the old week where it fell due, or
under every week since; it shows in the current week under "Earlier, still
open" (and in future weeks). Expected AR and Actual AR are unchanged by this.
The rule lives in `TransactionPortalService::rows()` (`isClosedPeriod()`), so
the board, the table and the CSV export all follow it.

## Batch (was "Pay run")

Finance ticks the open payables to pay on a day (Commission, Labor, Material,
Other, system-raised or hand-entered alike) and clicks **Add to batch**; the day
defaults to the next Friday. It is stored as `pay_run_date` on
`account_transactions` / `project_invoice_details` (route
`transaction-portal.pay-run`, same per-row permission check as closing). The
column and route keep the old name; only the screen says Batch.

- **A batch hides and moves nothing** (since 2026-11-11). Every lane shows what
  it always shows; the picked rows only gain a "Batch 11/13" chip. Before, a
  week with a pay run showed only the picked payables and pushed every other
  open payable - in every lane, not just the one picked from - to next week;
  that rule (`PAY_RUN` mode, `hasPayRun()`) is gone.
- The **Batch** filter (Filter bar) narrows the payable lanes (Commission,
  Labor, Material, Other) to the rows batched for a day of the period shown.
  Expected AR and Actual AR are not filtered by it (the client asked for that).
- An open payable batched for a day of the period is loaded with the period
  even if it falls due later, so the filter finds it.
- A batch that is not paid by the end of its week carries on as open; its old
  date no longer counts in later weeks (re-pick it).
- Expected AR has no batch (422). The day cannot be in the past (422).
- Also: a **Batch** tile (to pay / paid), a Batch box in the drawer, and a
  `Batch` column in the CSV (same place as the old `Pay Run`).

### Part of a payable in a batch (2026-12-08)

The client pays big payables over several batches ("$4,000 of this $10,000
labor this Friday, the rest next week") and wants every batch traceable later.

- **Batch amount.** The drawer's Batch box takes an amount as well as the day
  (default: the whole balance). Stored as `pay_run_amount` beside
  `pay_run_date`; null = the whole balance (every batch before this). More than
  the balance is refused (422); the whole balance typed in is stored as null;
  taking the row out of the batch clears it. The bulk bar's **Add to batch**
  always puts each row's whole balance in - a part is one payable at a time
  (an `amount` with several items is a 422).
- **Paying the batch.** The bulk bar's Mark as paid pays a batched payable's
  part (`TransactionPortalService::payNowAmount()`), not its balance, and only
  closes what that pays in full. The drawer's payment box offers the batch part
  as its amount.
- **Every payment made while the row is in a batch is that batch's payment**:
  `transaction_payments.pay_run_date` keeps the day
  (`TransactionPaymentService::record()`, also the Account Transactions form's
  close via `setTotal()`). Then (client's choice, "Option A"):
  - left **open** (part paid) → the row **leaves the batch** (`pay_run_date` and
    `pay_run_amount` cleared); the rest goes in a later batch when Finance puts
    it there. It is never carried into the next batch automatically.
  - **closed** → it keeps its `pay_run_date`, as before.
- **Undo.** Removing a batch payment puts the row back in that batch for that
  amount (unless it is closed, or has since gone into a different batch).
  Reopen removes every payment; the row keeps its day, for the whole balance.
- **History.** Each payment in the drawer says its batch ("Batch 12/11"). The
  board loads, for any period, every payable with a payment made in a batch of
  that period - a week that is over and a row still part paid included. A row
  the lane would not otherwise show comes with `batchOnly` and appears under the
  **Batch** filter only. Under that filter each payable shows its **batch
  figure** (part still planned + what the period's batches paid), the lane and
  table totals add those, and a payable whose batch part is paid reads as done
  (no tick box). Cards carry "Batch 12/11 · $4,000 of $10,000" and "Paid $4,000
  in batch 12/11" chips.
- CSV: two new last columns, `Batch Amount` (the part still planned) and
  `Paid in Batches` (`11/06/2026: 4000.00; 11/13/2026: 6000.00`). Rows marked
  `batchOnly` are left out, so the CSV keeps listing what the lanes list.
- Payments made before 2026-12-08 have no batch; a closed row batched before
  then counts its whole amount as paid in that batch. Nothing is backfilled.
- Covered by `TransactionPortalTest` (`test_part_of_a_payable_goes_in_a_batch…`,
  `test_a_batch_amount_is_for_one_payable…`,
  `test_removing_a_batch_payment_puts_the_payable_back…`).

## Duplicates (Same amount) - every lane

Since 2026-12-06 every row carries `twin` / `twins` (`withDuplicateHints()`,
applied to the board, the search and so the CSV): **another live entry on the
same project, going the same way (both money in, or both money out), for the
same amount** - whatever its payee, milestone or date. The payee is ignored on
purpose (the client's choice): the 2026-11-09 import doubled hand-entered rows
under other names ("Permit" vs "Permit Approval Date"), and a system Deal Review
($1000, customer) was doubled by an imported "Deposit".

- **Two entries the system raised itself are never twins** - a finance
  milestone (linked from `project_finance_milestone_events`) or an invoice's
  Labor Payable (`project_invoice_detail_id`). The system raises each once, so
  equal amounts there are the plan (Wheelhouse's Solar Install and Inspection
  rows are both 25%). A pair where at least one was keyed in or imported is a
  twin.
- Compared whole: the record's own amount, not a part payment; across ALL
  dates (a twin outside the week shown still counts - the drawer names it);
  finance milestones still held for their Email Trigger included (shown as
  "Not expected yet"), since a hand entry for money the system already raises
  is the duplicate to catch. Material invoices count as money out; the Supplier
  rows logged for their payments do not (they are the invoice's own money).
- Only what the user's sections cover is compared: a Funding Manager (Expected
  AR alone) is compared only with open, released money in.
- **The Duplicates filter is not tied to the week or month.** Its button
  (Filter bar) loads `transaction-portal.duplicates`
  (`TransactionPortalService::duplicates()`): every twinned row of ANY date, in
  the lanes the user may see, newest first (up to `DUPLICATE_LIMIT`, 500). The
  page then shows "All time" like the search; All / another filter, a week or
  month, Previous / Next or "Go to today" go back to the period.
- **Under Duplicates the board is replaced by sets** (`#dup-view`, from the
  response's `groups`): one box per project + way + amount, listing EVERY
  entry that shares it - where it is (lane, or "…, once its Email Trigger
  happens" for a held milestone), the entry and who made it ("Finance
  milestone (system)", "Labor invoice (system)", "Imported", "Entered by
  hand", "Invoice upload"), its date and status, and an Open button (rows
  carry `entryKey` to find them; a held milestone has no row, so "—"). Added
  2026-12-06 because the lanes split a pair across columns and the user could
  not tell which entry matched which. Sets with something still open come
  first. The search box narrows the sets by project name instead of searching.
- On the board, a twinned card says what it matches on a line of its own
  ("Same as Permit · Actual AR · 11/27/2026", "+ N more"), beside the **Same
  amount** chip (table and drawer too); the drawer's **Possible duplicate** box
  lists each twin with its lane, date, status and who made it. CSV: a
  `Same Amount` column (Yes), last.

## Search (every date)

The search box at the top **always searches every date** (since 2026-11-10;
before that it filtered only the period on screen unless an "All time" box was
ticked - the box is gone). From 2 characters the search goes to the server
(`transaction-portal.search`, `TransactionPortalService::search()`, debounced
350 ms): every row of any date and status, in the sections the user may see,
scoped the same way as the board (`filterByRole`, live projects only), and each
result is shown in its own lane. One character still filters the period on
screen; clearing the box goes back to it. The per-lane search boxes (and the
table's) stay local filters on what is loaded.

- Matches the project name and code, the customer's first / last name, sales
  partner, sub-contractor, finance option, milestone, transaction details,
  payee (by its label, so user-added payees are found), the labor/material
  invoice file name, and - when the search is a number (`$4,560` works) - the
  amount or the amount received / paid.
- **Commission Payable is also found by the sales rep** (2026-12-08): the
  project's Sales Partner User (`projects.sales_partner_user_id` →
  `salesPartnerUser`), in both the top search (commission rows only - a rep's
  name never brings up that project's AR, Labor or Material rows) and the
  Commission lane's own box. Commission rows carry `rep`, shown on the card
  ("Rep …") and as a Sales Rep column in the table. Other sections were
  deliberately left out until the client asks for them.
- At least 2 characters (422 otherwise). Newest first, at most
  `SEARCH_LIMIT` (200) rows; the tile says when there were more.
- Results show per section with no week split, and open / pay / reopen / pay
  run work on them as usual. Export is off while it is on. Choosing a week,
  month, Previous / Next or "Go to today" clears the search and goes back to
  that period.
- Positive transactions closed before settlement existed (no received date) are
  not found, as they are never in Actual AR.

The Expected AR amount is the remitted amount (`amount - deduction_amount`),
less whatever part payments have already come in (see Part payments).

## Permissions

- `View Transaction Portal`: the page.
- `Transaction Portal Expected AR`: the Expected AR section (Funding Manager).
- `Transaction Portal Other Sections`: Actual AR, Commission, Labor, Material.

A section's permission also lets the user close its rows. The controller checks
it **per row** (`TransactionPortalController::resolve`), so a Funding Manager
cannot close a payable by posting its id. The migration
`2026_11_04_000004` gives the Funding Manager the first two and Admin all three.

## Closing a row

Closing always records **what** was received / paid and **when**:
`settled_amount` + `settled_date` on `account_transactions` and on
`project_invoice_details`. The portal's drawer asks for both. The bulk bar
closes each ticked payable at its own amount on one date. Expected AR rows take
a tick box too (added 2026-11-10): ticking payments turns
the bar into "Received on [date] · Mark as received", which records each at its
full expected amount (amount − deduction) on that date - so each moves to Actual
AR and raises the commission exactly as one recorded from the drawer would. A
partial amount still goes through the drawer. Payments and payables can be
ticked together (the bar counts them apart, says "received / paid"); the pay
run controls appear only for payables and send only payable ids.

**Deleting Other Payables** (added 2026-12-10, client request). Other
Payables rows - open, part paid or paid - can be deleted by a user with the
Other Payables section AND `Account Transactions Edit` (page config
`canDeleteOther`): a Delete button in the drawer, and a tick box on every row
(paid ones too) whose bulk bar offers "Delete N payables". Same endpoint as
below (`delete-received`, `TransactionPortalService::DELETABLE_SECTIONS`); each
row is soft-deleted with its payments by `deletePayable()` and logged ("deleted
the payable from the Transaction Portal"), so it can be restored. Commission /
Labor / Material rows are still not deletable here (422, whole batch refused).
A finance-milestone row deleted here is not raised again (its event stays).

**Deleting received payments (duplicates).** Actual AR rows take a tick box
(and the drawer a Delete button) only for a user with the Actual AR section
AND `Account Transactions Edit` (`PERMISSION_DELETE`; page config `canDelete`).
`POST transaction-portal/delete-received` checks every row before deleting any
(each must resolve to `aar` - a closed positive row - under the user's own
section permission), then soft-deletes it with an activity-log line, so it can be
restored. To help spot duplicates, each Actual AR row carries hints
(`withReceivedHints()`): **Imported** (details start "Imported from") and
`commissionAfter` (a sales-partner commission dated on/after the payment was
received); the **Same amount** hint is on every lane now (next paragraph). The confirm dialog lists the rows and, for the last case, warns that
deleting the payment does **not** take the commission back. The project
page's Account Transactions form asks for the same two fields when a row is switched
to Closed. A paid payable can be reopened, which clears both fields.

**Editing a closed row on the project page** saves its Received / Paid amount
and date as they are in the form (`AccountTransactions::editedSettlement()`).
Until 2026-11-10 an edit to a row that was already Closed kept the old ones, so
the portal - which shows the settled amount and places the row by the settled
date - kept the old figure however often the row was re-saved; the only way
round was Open, save, Closed, save. A row closed at its full amount follows a
new amount when the received box is left as it was; a part payment keeps its
received amount. Blank boxes (rows closed before settlement existed) are kept
blank.

## Adding from the portal ("+ New", added 2026-11-11)

A **+ New** button in the header and on each lane opens a form in the drawer
(the same panel as Record payment) with a Section picker and only the fields
that section needs. `POST transaction-portal/store`
(`TransactionPortalController::store` → `TransactionPortalService::create`);
the project dropdown (a plain select, A-Z, loaded once) is `GET transaction-portal/projects` (the import's
`pickableProjects()`, so the same project scoping), and the server checks
`ProjectService::canAccessProject` again.

| Section | Creates | Asks for |
|---|---|---|
| Expected AR | positive transaction, Open | project, payee, milestone, amount, deduction (optional), expected date, details |
| Actual AR | the same, then received through the payments ledger (so a smaller amount is a part payment and the commission is worked out) | + amount received, date received |
| Commission | `payee = sales_partner`, negative, Open | project, milestone (Commission), amount, payment received date, due date (optional: the Friday of the week after), details |
| Labor | `payee = sub_contractor`, negative, Open | project, milestone (Full Payment), amount, inspection approval date, details |
| Other | negative, Open, any payee but those two | project, payee, milestone, amount, date, due date (optional), details |
| Material | `project_invoice_details` material invoice, with its file; updates the project's `actual_material_cost` (`ProjectInvoiceDetail::syncProjectCost`, shared with the Invoices tab) | project, invoice amount, invoice date, file, notes (optional) |

**Who:** the section's own permission AND what adding takes on the project
page: `Account Transactions Edit` for a transaction, `Invoice Details` for a
material invoice (`creatableSections()`; page config `creatable`).
**Expected AR is the exception:** its own permission (`Transaction Portal
Expected AR`) is enough, so the Funding Manager - who works that lane and does
not hold `Account Transactions Edit` - can add a payment expected. Granting
them Edit instead was rejected because it also opens Import, deleting received
payments and the project page's transaction form. The form
checks every required field before sending and lists what is missing; the
server's 422 messages show in the same box. Each add is in the activity log
("created the account transaction from the Transaction Portal").

## Material invoice paid → Supplier transaction (added 2026-11-11)

Paying a material invoice in the portal (drawer, bulk bar, in full or in part)
also logs the money in **Account Transactions** as a payment to the
**Supplier** - the client wanted the project's transactions to show what went
to the supplier. `TransactionPaymentService::logSupplierPayment()`:

- **One row per payment** (a part payment gets its own): payee `supplier`,
  milestone `Material Invoice`, amount **−(payment)**, date = the day paid,
  status Closed with `settled_amount` / `settled_date`, details "Material
  invoice paid - <file>", `project_invoice_detail_id` = the invoice and
  `transaction_payment_id` = the payment (the link that marks it).
- **Removing that payment** (Remove in the drawer) or **reopening the invoice**
  soft-deletes its row(s), logged (`unlogSupplierPayments()`).
- **Not on the portal board.** `transactions()` leaves out rows with a
  `transaction_payment_id`: a Supplier row would otherwise land in Other
  Payables while the invoice is already in the Material lane - the same money
  counted twice. `resolve()` refuses them too (404), so they cannot be paid,
  batched or reopened on their own.
- **Read-only on the project page.** The Account Transactions form shows "From
  material invoice" instead of Edit / Delete and `editable()` refuses them
  (403): they change with the invoice. They count in that table's totals and in
  the Transaction Report, which is the point.
- No effect on the commission (it already takes the invoice amounts off; this
  row is negative and not a sales-partner row).
- **Backfill** (`2026_11_11_000003`, which also adds the column): every invoice
  payment already recorded got its row. The 33 invoices closed by
  `2026_11_04_000003` without a recorded payment were left out on purpose - no
  paid date or amount is known (client's call).

## Miscellaneous payments - no project (added 2026-11-11)

Money that belongs to no project (a lender's bonus, a program rebate, a
deposit, office costs) is an account transaction - or, in Material, an invoice -
with `project_id` NULL (migrations `2026_11_11_000001` for
`account_transactions`, `2026_11_11_000002` for `project_invoice_details`; the
foreign keys stay).

- **Every section** takes one (the first version allowed money in only; the
  client asked for all sections the same day). The "+ New" project dropdown offers
  **No project (Miscellaneous payment)** (`project_id=misc`) everywhere.
- On the board its project is **Miscellaneous payment** (`MISC_LABEL`, row flag
  `misc`), and its meta line shows the milestone (e.g. "GoodLeap Bonus") where
  a project row shows the finance option, sales partner or sub-contractor. No
  "Open project" link.
- It is received / paid / part paid like any row, but raises **no commission**
  (no project, so no sales partner), and gets no "Same amount" / commission
  hints. A Commission or Labor one has no sales partner / sub-contractor on it.
- A **material invoice** with no project updates no project's
  `actual_material_cost`, and its "added" line goes to the invoice's own
  activity log (`ProjectInvoiceDetail`, event `created`) instead of a
  project's. Everything else that reads invoices does so through a project
  (Invoices tab, invoice move gates, commission, Labor Payable), so it never
  sees these. The Material lane is not narrowed by role (it never was: every
  invoice shows to whoever holds the section), so a Sales Person given that
  section would see a miscellaneous invoice too.
- Visibility: `transactions()` takes "a live project, or none"
  (`onLiveProjectOrNone`). Sales Person / Sub-Contractor Manager reach rows
  through the project, so they never see these.
- Search finds them by milestone / details / payee / amount, or by typing
  "misc".
- **Import:** the preview's project select has the same option, for money in
  or out.
- The Transaction Report and its export show "Miscellaneous payment" for them
  (the report table used to read the project's name straight off and would
  have failed on such a row).

## Part payments (added 2026-11-10)

Every section takes a part payment: Expected AR and all four payables. Each
payment is a row in `transaction_payments` (`account_transaction_id` or
`project_invoice_detail_id`, `amount`, `paid_on`, `created_by`, soft deletes),
written only through `TransactionPaymentService`, which keeps the parent in step:

- `settled_amount` = the total received / paid **so far** (also on an Open row),
  `settled_date` = the day of the last payment.
- **Open** while the total is below the amount (positive rows: amount −
  deduction; payables: |amount|), **Closed** once it reaches it - or when the
  payment was ticked "This is the last payment" (`final`), which closes it short.
- An open row's board amount is its **balance**; its chip says "Part paid $X of
  $Y". The drawer shows the steps: each payment (date, who, running total) and
  the balance still to come, each with **Remove**
  (`transaction-portal.remove-payment`, the permission of the section the row is
  in; the row reopens with its balance). **Reopen** removes every payment.
- **Actual AR lists payments, not transactions**: item id `p<payment id>`
  (`transactionId` names its row), placed by `paid_on`, so a week's Received
  total is the money that came in that week. A part payment carries `partOpen`
  and a "Part · $X to come" chip. Rows closed before this existed have no
  payment rows and still show from `settled_amount` / `settled_date` (id
  `t<id>`); nothing was backfilled. Deleting a received payment that is one of
  several on its row removes only that payment; a row's only payment deletes the
  row, as before.
- The bulk bar receives / pays each ticked row's **balance**.
- Payables keep one item per row: a part payment made in a week that is now past
  is not listed under that week (the row sits in the current week, part paid).
- The project page's form: the Closed box is the **total** received / paid.
  Closing an open, part-paid row records only what the earlier payments did not
  cover; editing a closed row's total moves its last payment (refused below the
  earlier payments); setting a Closed row back to Open removes its payments, as
  Reopen does; editing an Open row keeps its part payments.
- CSV: `Full Amount` and `Paid So Far` columns, last.

Rows closed before these columns existed have no settlement, so they never
appear in Actual AR. Every material invoice on file at the migration was set
to Closed, the way the account transactions status migration closed every
existing row. Only invoices uploaded from then on show as payable.

## Commission (`CommissionPayableService`)

Raised when a customer payment is received - in full or in part - from the
portal or the Account Transactions form, worked out over the whole project:

```
commission now = all money received (settled_amount of positive rows, part payments included)
               - Labor invoices - Material invoices
               - commission already raised (every negative sales_partner row)
```

- Nothing is raised until **both** a Labor and a Material invoice are on file,
  or while the result is not above 0. The next payment received works it out
  again. Uploading an invoice later does not trigger it by itself.
- Payee Sales Partner, amount negative, `transaction_date` = date received,
  `due_date` = **Friday of the week after** that date (`dueDate()`, now
  `AccountTransaction::payRunDueDate()`, weeks start on
  `transaction_portal.week_starts_on`).
- Hand-entered commission rows count as already raised, so it is never paid twice.

## Labor

The Labor Payable is still raised by `SubContractorPayableService` on the
Inspection Approval Date. Since 2026-12-06 it is due on the **pay run**, like
the commission - see "Pay-run due date" below - so it sits in the week of that
Friday and turns overdue after it.

## Pay-run due date (commission + labor, 2026-12-06)

An **open** payable to the Sales Partner or the Sub-Contractor
(`AccountTransaction::PAY_RUN_PAYEES`, amount negative) saved with no
`due_date` gets `due_date` = **Friday of the week after** its
`transaction_date` (`AccountTransaction::payRunDueDate()`, weeks start on
`transaction_portal.week_starts_on`). It is set in `AccountTransaction::booted()`
(`saving`), so every path gets it: a finance milestone (Commission 1 / 2 are
"No email", which never released and so never had one), the Labor Payable,
portal "+ New" (Commission and Labor both take an optional Due date), the
Account Transactions form and the import. A date already given is kept; a row
saved Closed (paid history) gets none. A commission milestone whose Email
Trigger releases it later is due on the pay run after the trigger's date, not
the trigger's date itself (`releaseMilestone`).

Before this, the commission card showed "Due -" for every milestone-raised
commission, and Labor never had a due date at all ("client to confirm"; the
client chose the pay run on 2026-12-06). Migration
`2026_12_06_000001_backfill_pay_run_due_dates` gave the open ones already there
their date.

Covered by `tests/Feature/TransactionPortalTest.php`.

## Import (account transactions from a spreadsheet)

The **Import** button (shown with `Account Transactions Edit`, which the routes
also require) opens `/transaction-portal/import`. Files:
`TransactionPortalImportController`, `TransactionImportService`,
`resources/views/transaction-portal/import.blade.php`.

1. **Upload** an .xlsx / .xls / .csv (≤ 1000 rows) with a date and a status for
   rows that have none. Without a header row the columns are read as
   Project Name, Payee, Milestone, Amount, Date, Status, Details (the client's
   sheet has the first four only). With a header row they are found by name, in
   any order, and `Project Code` may replace the name. Formulas are read as
   their result; `$ 9,072.00` and `(1,000)` are understood.
2. **Preview** - nothing is saved. Every row is an editable line: project,
   payee (free text with the payee list), milestone, amount, date, status,
   details, plus an Import tick. The parsed rows wait in the cache (2 h) under
   a token tied to the user.
   - **Project match**: names are compared on letters and digits only, against
     the project name, then the customer's first+last name, then as the start of
     a project name (sibling projects -> "more than one matches"). A name ending
     `- Solar` / `- Storage` / `- Battery` is matched without that word, and the
     word is put at the **start** of the milestone: `Jun Du - Storage` +
     `Milestone 1` -> `Storage Milestone 1` (the client's wording, 2026-11-10).
   - **No match**: a project select with the **closest names first**
     (`similar()`: spelling similarity + whole words of the name, so reversed or
     misspelt names - "Spencer Fabian" -> Fabian-Spencer - come up top), then
     every project. The 3 non-project rows of the client's first sheet (Charge
     Ready Home Program, Taamiat Deposit, GoodLeap) have no close name.
   - **Duplicates** (same project + payee + milestone + amount, already in the
     system or earlier in the file) open **unticked**; "Import them anyway"
     ticks them. The date is not part of the key - the client's sheet has none.
     The milestone is compared by its words in any order (`milestoneKey()`), so
     `Storage Milestone 2` matches an older row keyed in as `Milestone 2 - Storage`.
   - **Milestone** is a dropdown of the project's finance option milestones
     (active rows, editor order; `TransactionImportService::milestoneChoices()`).
     The file's milestone is selected when it matches one by its words in any
     order; when it matches none it stays on offer under "As in the file", so
     nothing in the sheet is lost. Picking a project on the page rebuilds the
     list for that project's option. No project, no finance option, or an
     option without milestones -> a text box as before. The server still takes
     any milestone text (the dropdown is a guide, not a rule).
   - A payee that does not exist is created at import (`findOrCreateByLabel`)
     and listed as "New payee" first.
   - The page checks ticked rows before posting (project and values filled,
     amount a non-zero number) and marks what is missing.
3. **Import** writes the ticked rows with the values as left. Each is re-checked
   on the server (incl. `ProjectService::canAccessProject`, so a posted project
   id the user cannot see is refused); anything still incomplete is skipped and
   listed with its reason. A Closed row gets `settled_amount` = |amount −
   deduction| and `settled_date` = its date. **Only what the sheet holds is
   written**: no commission, finance milestone or Labor Payable is raised (the
   client asked for this), and each row is logged in the activity log with the
   file name and row number.

Covered by `tests/Feature/TransactionPortalImportTest.php`.

## Finance milestones wait for their Email Trigger (2026-12-05)

A finance milestone transaction is raised by its row's Trigger (often Project
Create) but is not expected until the row's **Email Trigger** happens (e.g. the
Permit Approval Date is entered): until then `awaiting_email_trigger = 1` keeps
it out of Expected AR and out of search. When the trigger happens
(`FinanceMilestoneService::releaseMilestone`) the row is released, its
`due_date` becomes the trigger's own date (a back-dated permit date makes it
overdue at once; a commission payable is due on the pay run after it), and it keeps `email_trigger_label`, `email_trigger_date` and
`email_sent_at` - shown in the drawer (Email Trigger / Email Sent) and in the
project page's Account Transactions table. "With the transaction" is due on the
transaction date; "No email" is never held and has no email record. A row paid
before its trigger is released without an email.

## Automatic Commission Payable switched off (2026-12-05)

Receiving a customer payment no longer raises the sales partner's commission:
the commission is now a Payable finance milestone (Commission 1 / 2 on the
finance option, a negative row in Commission Payable). `CommissionPayableService`
is kept; its two calls are commented out in
`TransactionPortalService::settleTransaction()` and
`AccountTransactions::raiseCommission()`. To bring it back, restore those lines
and remove the `markTestSkipped` from the two commission tests in
`TransactionPortalTest` (and the "switched off" assertions beside them).
Finance milestone rows waiting for their Email Trigger are held out of the
payable lanes too.

