# Imports: templates, matching rules and errors

| Import | Where | Template | Preview | Matching | Saved as |
|---|---|---|---|---|---|
| BOQ file (Excel, CSV, PDF, photo) | BOQs › New BOQ | — (any layout with Description and Quantity columns) | Import summary after upload | Creates a **new** BOQ | All rows in one transaction |
| Estimated rates | BOQ page › Items › Estimates | "Download template" on the BOQ page | **Yes** — changes, unchanged, approved (kept), unmatched | Template ID, then item code, then description | All rows in one transaction |
| Hardware / factory prices | Get Prices › Import CSV (price managers) | "Download template" + "Download field guide" | **Yes** — new, updates, unchanged, errors; untick rows to leave out | Item, brand, category, type, unit, supplier and location all equal | Row by row: valid rows are saved, rows with errors are left out |
| Suppliers | Administration › Suppliers | "Download template" | **Yes** | Name, email, phone or website | All valid rows in one transaction |
| Team invitations | Team Invitations › Bulk | "Download template" | No — all rows are checked first | Email | Nothing is sent if any row is invalid |

## Rules that protect your data

- **Approved items are never changed by an import.** Estimates imports skip them (shown as "approved, kept as is"); re-importing a BOQ that has approved items is refused — create a revision instead.
- **Re-importing the same price file does not create duplicates**: matching rows are updated, unchanged rows are skipped.
- **Adding a price by hand** warns when a similar item (same unit, supplier and location, ≥ 82% similar name) already exists; save again to confirm it is new.
- **AI-collected prices** are saved as *Needs review* and are not used for automatic BOQ pricing until a price manager marks them reviewed.
- **Files**: up to 20 MB (BOQ) or 5 MB (price CSV). The real file type is detected from its contents. If ClamAV is configured (`CLAMAV_ENABLED`), every upload is virus-scanned first.
- **Spreadsheet safety**: text cells starting with `= + - @` are prefixed with `'` in every CSV/Excel file the platform produces, so they cannot run as formulas.

## Price CSV columns

See **Download field guide** for the full list with examples. Required: `item_name`, `category`, `unit`,
`price`, `currency`, `supplier`. Optional: `specification`, `brand`, `price_type` (hardware/factory), `location`,
`material_code`, `valid_until` (YYYY-MM-DD), `tax_inclusive` (yes/no/blank), `delivery_terms`,
`source_url`, `source_reference`, `fetched_at`, `is_active` (yes/no).

## Errors and corrections

| Message | Cause | Fix |
|---|---|---|
| Missing required CSV column: X | Header row lacks a required column | Use the template header row |
| The price must be a number | Text or currency symbol in `price` | Numbers only, e.g. `38000` |
| The source url field must be a valid URL | Not a full http(s) address | Include `https://` or leave blank |
| The CSV file is missing or exceeds the 5 MB limit | File too large | Split the file |
| N row(s) did not match a BOQ item (estimates) | Description/code not found in the BOQ | Use the BOQ's estimates template, which includes each item's ID |
| This BOQ has approved items, so it cannot be re-imported | Re-import would replace approved rates | Create a BOQ revision, or upload as a new BOQ |
| The file was refused because the virus scan flagged it | ClamAV found a threat | Do not upload the file; scan the computer it came from |

The price import preview offers **Download corrections file**: one line per rejected row with the
row number, item, column and reason. Fix those rows in your file and import it again — rows that
were already imported are recognised and skipped.
