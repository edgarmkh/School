# School tracker

One shared list of school to-dos for two parents, fed by the school email agent. Tabs: Open, Completed, Dismissed. No login: the page lives on an unlisted Hostinger address.

## Hosting
Plain PHP 8, no database, no build step. Hostinger deploys this repository's root into `public_html` (hPanel → Websites → Manage → Advanced → Git).

Private files live one folder above the site, in `school-tracker-private/`, so Git deploys never touch them:
- `agent-key.txt`: the secret the agent sends in the `X-Agent-Key` header. Created with a random value on first use; open it in hPanel File Manager to copy it.
- `items.json`: the shared list.

## API (data contract v1)
- `GET /api/items[?since=ISO&status=open]` lists items.
- `POST /api/items` (header `X-Agent-Key`) takes an array of items, or `{"items":[...]}`, and upserts them by `id`. It keeps a status set on the page and a child label a person corrected. Response: `{"ok":true,"created":[...],"updated":[...],"errors":[...]}`.
- `PATCH /api/items/<id>` with `{"status":"open|completed|dismissed","child":"year5|year2|both|unclear","due_date":"YYYY-MM-DD","by":"name"}` is what the page uses. A date set on the page (`date_set_by`) is kept when the agent re-sends the item.
- Without URL rewrites, `api.php` and `api.php?id=<id>` are the same endpoints.

Item fields: `id`, `title`, `child`, `child_reason`, `type`, `event_date`, `event_time`, `due_date`, `remind_on`, `prepare`, `confidence`, `needs_check`, `source{gmail_message_id, subject, from, received_at, attachments[{name, summary, readable}]}`. The app adds `status`, `status_by`, `status_changed_at`, `child_set_by`, `created_at`, `updated_at`. If `needs_check` is left out, it is true for `unclear` or `low` confidence items.

## Kids' names
Edit `CHILD_NAMES` at the top of the script in `index.html`.

## Housekeeping
- Open items stay open until someone marks them done or dismissed, even after their date (shown under "Date passed").
- Completed and dismissed items are deleted 30 days after the later of their last date and their status change.
- `POST /api/items` skips new items whose dates have all passed. They are listed under `skipped` in the response. Items with no date are always added.

## Link to the email
Send `source.gmail_url` (must start with `https://mail.google.com/`), e.g. `https://mail.google.com/mail/u/?authuser=<school mailbox>#all/<gmail_message_id>`, so the link opens the right Gmail account. Without it the page links to `https://mail.google.com/mail/u/0/#all/<gmail_message_id>`.

## Needs your check
Items with `needs_check: true` show the reason (`check_reason` if the agent sends one, otherwise one worked out from child, confidence, attachments and missing date) and a "Looks right" button. That sends `{"needs_check": false}` and records `checked_by`; the agent's later re-sends don't flag it again. Adding a date or setting the child also clears the flag.

## Confidence
`confidence_reason` (optional, `unsure_about` also accepted): for `medium` or `low` confidence, one short line on the single thing the agent is least sure of. It's shown at the top of the ⓘ pop-up. The ⓘ is green/orange/red for high/medium/low.

## Email text and attachments
Stored per email in `school-tracker-private/files/<gmail_message_id>/`, outside the website folder.
- Upload (agent, `X-Agent-Key`): `POST /api/files?msg=<gmail_message_id>` or `?item_id=<item id>`, as multipart with field `file` (`curl -F file=@path`), or raw bytes as the body plus `&name=<file name>`. Max 25 MB per file. Re-uploading the same name replaces it.
  Hostinger's firewall rejects (403) a multipart upload whose filename contains an apostrophe, so always pass the real name URL-encoded in `&name=` (the multipart filename is then ignored).
- Email text: send `source.body_text` with the item, or upload it as a file named `_email.txt`.
- Files whose name matches `source.attachments[].name` get a `url` in `GET /api/items`; other uploaded files are added to the list.
- `GET /api/files?msg=<id>&name=<file>` opens a file (PDFs, images and text inline, other types download). `GET /api/files?msg=<id>` lists them.
- When the 30-day clean-up deletes the last item from an email, its files are deleted too.
- The page shows "Read email" (text plus attachment links) when it has the email text, and falls back to the Gmail link only when it doesn't.

## Feedback to the agent
Each item can carry `feedback`: `[{id, text, at, status: "waiting"|"applied"|"not_applied", reply, done_at}]`, written from the ⓘ pop-up.
- Page: `POST /api/items/<id>` with `{"feedback": "text"}` (max 2000 chars, 20 notes per item).
- Agent: `GET /api/items?feedback=waiting` lists items with waiting notes. After acting, `POST /api/items/<id>` with header `X-Agent-Key` and `{"feedback_id": "fb-…", "feedback_status": "applied"|"not_applied", "reply": "one line"}`.
- Agent re-sends of an item keep its feedback. Feedback is deleted with its item under the 30-day clean-up.

## Attachment viewer
Attachments open full screen inside the app with a close (✕), zoom and download bar. PDFs are drawn with pdf.js (legacy build, self-hosted in `vendor/pdfjs/`, Apache-2.0) so they look the same on iPhone and Android; links inside PDFs stay tappable.
