# Release notes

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
