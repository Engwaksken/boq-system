# Operations: deployment, backup and restore, monitoring, notifications, troubleshooting

See also `DEPLOYMENT.md` (first install) and `GO_LIVE_CHECKLIST.md`.

## Release checklist

1. Staging sign-off: run `php artisan test` (all green) and walk through `docs/USER_GUIDE.md` on staging.
2. Back up: `./scripts/deploy-production.sh` backs up the database automatically (keeps the last 10).
3. Rehearse a restore on staging with `./scripts/restore-production.sh` (below) at least once per quarter.
4. Deploy: `./scripts/deploy-production.sh` (runs migrations, caches, assets).
5. Check: `./scripts/post-deploy-check.sh`, then `/health`, login, a project, a BOQ, the dashboard.
6. Pilot first: enable new features for a pilot organisation, watch errors and support requests for a week.
7. Rollback criteria: login or BOQ pages failing, wrong totals, or data errors → restore the
   pre-deploy backup and the previous release (see below).

### Migrations added in the roadmap work (all additive, each with a `down()`)

| Migration | Adds |
|---|---|
| 2026_12_08_000001 | `today_queue_snoozes` |
| 2026_12_08_000003 | `follow_ups` |
| 2026_12_09_000001 | price fields `material_code`, `valid_until`, `tax_inclusive`, `delivery_terms`, `review_status` (existing prices = verified), `reviewed_by/at`; `users.price_changes_seen_at`; `recent_price_views`; `saved_comparisons` |
| 2026_12_09_000002 | `comments` |

## Backup and restore

- Backups: `storage/app/backups/db-YYYYMMDD-HHMMSS.sql.gz`, written by every deploy. Copy them off the
  server regularly (they are not a disaster-recovery copy while they live on the same disk).
- Uploaded files live in `storage/app` and `storage/app/public`: back these up with the database.
- Restore:
  ```bash
  ./scripts/restore-production.sh                      # list backups
  ./scripts/restore-production.sh db-20261208-1030.sql.gz
  ```
  It asks you to type the database name, saves a fresh backup of the current database first
  (`db-before-restore-*.sql.gz`), restores with the site in maintenance mode, then clears caches.
- Never run `migrate:fresh`, `db:wipe` or truncate tables on production.

## Monitoring

- `/health` reports database, cache, storage and queue status (use it for uptime checks).
- **Error alerts**: set `ERROR_ALERT_EMAIL` to receive an email for unexpected production errors
  (at most one per error type every 15 minutes; no request data is included). Details are in `storage/logs`.
- Performance: `php artisan boqs:benchmark <user-email>` prints median and p95 times for the Today list
  and the largest BOQ (read-only). Target: p95 within 2 seconds.
- Optional virus scanning: `CLAMAV_ENABLED=true` with a ClamAV daemon at `CLAMAV_HOST:CLAMAV_PORT`.
  `CLAMAV_FAIL_CLOSED=true` refuses uploads when the scanner is unreachable.

## Settings (.env)

| Variable | Default | Purpose |
|---|---|---|
| `BOQ_DEADLINE_WARNING_DAYS` | 7 | "Due soon" window for projects |
| `BOQ_PRICE_STALE_DAYS` | 90 | Prices without a validity date are "stale" after this |
| `ERROR_ALERT_EMAIL` | — | Error alert recipient |
| `CLAMAV_*` | off | Upload virus scanning |
| `QUEUE_SCHEDULED_WORKER` | true | Scheduler starts a queue worker every minute; set false with a permanent worker |
| `MORNING_BRIEF_TIME` / `_DAYS` | 07:00 / 1–6 | When the morning brief goes out (local time, 1 = Monday) |
| `SMS_*`, `AFRICASTALKING_*`, `WHATSAPP_*` | log | Text messages for the morning brief |

## Background worker

AI pricing, imports and emails run on the queue. On shared hosting the scheduler starts a worker every
minute (`QUEUE_SCHEDULED_WORKER=true`), so a job can wait up to a minute before it starts. On a VPS run a
permanent worker instead so jobs start within seconds:

- Supervisor: `deploy/supervisor/boq-worker.conf`; or systemd: `deploy/systemd/boq-worker@.service`.
- Set `QUEUE_SCHEDULED_WORKER=false`, then `php artisan config:cache`.
- After every deploy: `php artisan queue:restart`.
- `/health` shows `queue.worker`, `queue.pending` and `queue.oldest_wait_seconds`.

## Notifications

Each person chooses in **Profile › Preferences › Notifications**: in-app and/or email per category
(project updates, BOQ changes, approvals, price alerts, expenses, deadlines) and email frequency
(immediate, hourly, daily or weekly digest). Every event has a de-duplication key so nobody receives
the same notification twice.

| Event | Category | Who |
|---|---|---|
| Follow-up assigned or handed over | deadlines | The new owner |
| Rate clarification requested | approvals | The BOQ owner |
| @mention in a comment | project updates | The person mentioned |
| Project deadline reminder (`projects:remind`, scheduled) | deadlines | Project members |
| Price change on a bookmarked price | price alerts | The person who bookmarked it |

| Client opened the signing link / shared PDF, or signed | BOQ changes | The BOQ owner (once per link, or once a day for the PDF) |
| Morning brief (`notifications:morning`, hourly) | own switch | Everyone with something in Today, at 07:00 their time |

**Morning brief.** Runs every hour and sends to users for whom it is now `MORNING_BRIEF_TIME` in their
own timezone (users without one use the system timezone), on `MORNING_BRIEF_DAYS`. Nothing is sent on a
day with nothing to do, and at most one brief per person per day. Email is on by default; SMS and
WhatsApp are opt-in and need a phone number on the profile.
Check who would get one: `php artisan notifications:morning --now --dry-run`.

**SMS / WhatsApp.** Both default to the `log` driver (messages only written to the log).
SMS: `SMS_DRIVER=africastalking` with `AFRICASTALKING_USERNAME` / `AFRICASTALKING_API_KEY`
(and optionally a sender ID in `AFRICASTALKING_FROM`). WhatsApp: `WHATSAPP_DRIVER=whatsapp` with a
Cloud API token and phone number id, and an approved template (`WHATSAPP_MORNING_BRIEF_TEMPLATE`)
whose body takes {{1}} first name and {{2}} summary with link. Local numbers such as 0772… get
`SMS_DEFAULT_COUNTRY_CODE` (256).

Push notifications to the mobile app are not set up (they need a Firebase project).

## Troubleshooting

| Symptom | Check |
|---|---|
| Today list empty but work exists | The person's permissions (projects.view, boq.view) and project assignments; hidden entries under the list |
| BOQ pricing finds nothing | Prices must be active **and reviewed**; AI-collected prices wait under Get Prices › Needs review |
| "Approved items cannot be…" | Expected: create a BOQ revision to change approved rates |
| Import shows many "unmatched" rows | Use the BOQ's estimates template (has item IDs); check spelling of descriptions |
| Totals differ between PDF and mobile | See the "Known difference" in `docs/CALCULATIONS.md` |
| Emails not arriving | `MAIL_*` settings, queue worker running, the person's notification preferences |
| Mobile shows "offline" banner | The device has no internet; saved screens stay readable, changes need a connection |
| Uploads refused as "could not be checked for viruses" | ClamAV daemon unreachable while `CLAMAV_FAIL_CLOSED=true` |
| Slow pages | `php artisan boqs:benchmark <email>`; check the queue and database indexes |
