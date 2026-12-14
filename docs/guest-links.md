# Guest links

A read-only link to ONE project for someone without a CRM user - an outside
sub-contractor (client request, 2026-12-15). No login; the token in the URL is
the key.

## What the guest sees

`GET /guest/project/{token}` (`GuestProjectController::show`, view
`guest/project.blade.php`):

- the project name, `#code`, site address and current department;
- for every department the project has been in (Archived excluded) - its
  **department fields**, its **notes** (with the staff member's name and
  time) and its **files**;
- the project-wide file groups (Utility Bills, Fire Approval Documents).

Never shown: prices, finance, costs, invoices, transactions, the customer's
phone and email, Zones (funding) notes and files, emails, tickets, and the
fields in `ProjectGuestLinkService::NEVER_SHOWN` (`actual_permit_fee`,
`sub_contractor_id`, `sub_contractor_user_id`). The field list is
`ProjectGuestLinkService::FIELDS` (mirrors the project page's read-only fields);
a new department field is NOT shown to guests until it is added there.

The page is plain server-rendered HTML: no form, no Livewire, GET routes only,
so nothing can be changed. A note's text is shown as typed - anything staff
wrote in a note (a phone number, a price) is visible to the guest.

## Files

Files are never linked by their `/storage/projects/...` URL. Each goes through
`GET /guest/project/{token}/file/{id}`, which streams it only if the link is
usable and the file belongs to that project (deleted files excluded). PDFs and
images open in the browser, the rest download. Anything else is a 404.

(Pre-existing, separate from this feature: project files live on the `public`
disk, so anyone holding a file's `/storage/projects/...` URL can open it
without logging in.)

## The link

`project_guest_links`: `token_hash` (SHA-256, the lookup), `token_encrypted`
(app key, so staff can copy / email the same link again), `guest_name`
(optional), `expires_at` (7 / 30 / 90 days or none; default 30), `revoked_at`,
`created_by`, `last_opened_at`, `open_count`, `last_sent_to`. A link can be
opened any number of times until it expires or is revoked. A bad, revoked or
expired token, a deleted project and a foreign file all answer the same 404.

Rotating `APP_KEY` makes stored links impossible to copy again (they still open,
the hash does not change).

## Staff side

Project page header → **Guest Link** (permission `Project Guest Links`, Admin
by migration, Super Admin always) opens a window: create (name, expiry,
optional email), and per link copy / email / revoke. Routes
`projects.guest-links.store|send|revoke` (`ProjectGuestLinkController`) also
require the user to be able to open the project (`ProjectService::canAccessProject`).

Email: `ProjectGuestLinkNotification`, on-demand (`Notification::route('mail')`),
template `project_guest_link` (Operations → Email Scripts). It has no
`records`, so no record tag (customer phone, ...) can be put into it. Sent with
the default mailer (`MAIL_MAILER`), synchronously.

## Security

- `throttle:60,1` per IP on both guest routes.
- `X-Robots-Tag: noindex`, `Referrer-Policy: no-referrer`,
  `Cache-Control: private, no-store`, `nosniff`.
- Access log: every open (`guest_open`) and file download (`guest_file`) is in
  `activity_log` (log `guest_link`, with IP); create / email / revoke are on the
  project's log.

Covered by `ProjectGuestLinkTest` and a case in `CustomerProjectWorkflowTest`.
