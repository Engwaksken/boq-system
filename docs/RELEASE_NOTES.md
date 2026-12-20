# Release notes

## December 2026 — Daily use

Deploy note: no new migrations. Add the new `.env` settings (see `.env.example`) only if you want SMS,
WhatsApp or a permanent worker; everything else works with defaults.

- **Morning brief**: the Today list by email at about 07:00 local time (SMS / WhatsApp optional), only
  on days with something to do. Settings in Profile › Notifications.
- **Today by role**: new entries for BOQ items on an old supplier price, items waiting for your approval
  and projects over budget; entries ordered for your role and marked **Your role**.
- **Update to current prices** on a BOQ: see which items still use an old supplier price and the total
  change, then move them to the current price for review in one step.
- **Edit BOQ items in the table**: code, description, unit, quantity and reviewed rate, with spreadsheet
  keys (Enter, Tab, Esc). Rate overrides still need a reason; approved items stay locked; every edit is
  in the activity history.
- **Search everywhere** (Ctrl+K or /) with recently opened projects and BOQs.
- **Quick add** (+) for BOQs, projects, expenses, follow-ups and prices.
- **Prices from a quote photo**: AI reads a supplier quotation; you check every line before import.
- **Preferences › Menu**: hide menu items you do not use; sensible defaults per role.
- **Client activity**: the owner is told when a client opens the signing link or shared PDF, and the
  "signed" notice now also goes by email (per notification preferences).
- **Operations**: optional permanent queue worker (Supervisor/systemd configs), `QUEUE_SCHEDULED_WORKER`,
  queue wait time in `/health`; the dashboard's budget check is cached for 10 minutes.

## December 2026 — Product improvement roadmap

Run `php artisan migrate` when deploying (additive migrations only; see OPERATIONS.md).

**Daily workflow**
- Dashboard **Today** list of what needs attention, with links to exact filtered lists, "Update dates",
  remind-me-later and dismiss-with-reason. Redesigned dashboard with collapsible sections.
- **Getting started** checklist and an optional sample project for new workspaces.

**Pricing you can trust**
- Prices record validity date, tax basis, delivery terms and a material code; expired and stale
  prices are flagged and missing details listed.
- AI-collected prices wait for review before they are used to price BOQs.
- Like-for-like **comparison** per base unit; offers with different units, currency or tax basis are
  never ranked as cheapest.
- Possible duplicates are flagged when adding a price.
- Price Changes separates changed, new and no-longer-available prices and shows changes since your last visit.
- Saved comparisons, recently viewed prices and a "Bookmarked only" filter.
- "No previous price" instead of 0% when there is no earlier price (web, API and mobile 1.0.1).

**BOQ review and integrity**
- Review dialog shows the price source, AI confidence and impact on line and BOQ totals; reasons are
  required for overrides; **Request clarification** creates a follow-up for the BOQ owner.
- Approved rates are protected on every path; **BOQ revisions** copy a BOQ into a new version.
- Bulk **Adjust rates** with a before/after preview; estimates and price CSV imports preview every change.
- Two people editing the same item at once: the second save is refused with an explanation.

**Collaboration**
- Follow-ups with owners, due dates, handover and notifications; comments with @mentions;
  activity history on projects and BOQs.

**Reports and exports**
- New **Project summary**, **Actions & deadlines** and **Adoption** reports; price-change export.
- Excel export everywhere CSV/PDF was offered; exports state time, company, currency and filters.

**Mobile**
- Same status colours as the web; saved screens readable offline; sign-out always clears local data.

**Operations**
- Error email alerts, optional ClamAV upload scanning, `boqs:benchmark`, a database restore script,
  and the documentation in `docs/`.
