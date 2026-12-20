# Calculation and rounding rules

How BOQs Platform works out rates, amounts and totals. All money is rounded to
2 decimal places with PHP `round()` (half away from zero) at each step named below.

## Rates on a BOQ item

| Field | Meaning | Set by |
|---|---|---|
| `original_rate` | The estimate in the uploaded file, or from an estimates import | Upload / estimates import |
| `ai_suggested_rate` | Price found by the AI or matched from the price catalogue | Pricing |
| `reviewed_rate` | Rate accepted by a reviewer (may differ from the suggestion, with a reason) | Review |
| `approved_rate` | Final rate; never changed afterwards | Approval |

- A **suggested** rate of 0 means "no price found" and the item counts as *without a suggested price*.
- A rate of 0 **entered by a person** is a valid nil rate, and needs a reason.
- An approved rate is never overwritten: not by catalogue updates, estimates imports, re-imports, pricing jobs or the API. To change it, create a **BOQ revision**.

## Amounts

- **Item amount** = quantity × approved rate, once approved (`BoqItem::recalculateAmount`).
- Before approval the amount is quantity × estimate (`original_rate`) when an estimate exists.
- **Priced total** (BOQ page, project summary, Today, exports) = Σ quantity × *priced rate*, where priced rate = approved rate, else reviewed rate, else suggested rate (`BoqTotals::PRICED_RATE`).
- **Estimated amount** = Σ quantity × estimate.
- **Difference** = priced total − estimated amount.

## BOQ PDF

- Line rate = approved, else reviewed, else estimate, else suggested rate.
- Line amount = the stored amount when there is one (a nil amount of 0 is kept), otherwise quantity × line rate.
- Subtotal = Σ line amounts; tax = subtotal × tax rate (BOQ's own `tax_rate`, else **Site Settings › tax rate**, default 0); total = subtotal + tax.

## Section summaries (bills and facilities)

Built after an import (`BoqSpreadsheetImporter::buildSummaries`): subtotal = Σ item amounts;
VAT = subtotal × **18%**; contingency = (subtotal + VAT) × **5%**; grand total = subtotal + VAT + contingency.

> **Known difference — decision needed.** Section summaries (shown in the mobile app) use a fixed
> 18% VAT and 5% contingency, while the PDF uses the tax rate from Site Settings and no contingency.
> The same BOQ can therefore show different totals. Decide one rule (tax rate source, whether
> contingency applies) and apply it in both places.

## Percentage change of a price

change = new − previous; change % = change ÷ previous × 100, **only when the previous price is
above 0**. With no previous price (or a previous price of 0) both are empty ("No previous price"),
never 0%.

## Comparing prices

Prices are compared per base unit (kg, m, m², m³, each) after converting units listed in
`config/units.php`; a bag or tin uses the size in its specification (e.g. "50kg"), and the
assumption is shown. Only offers with the same unit type, currency and tax basis are ranked.
No currency is converted (the platform holds no exchange rates).

## Bulk rate adjustment

new reviewed rate = round(base × (1 + percentage ÷ 100), 2), where base = reviewed rate, else
suggested rate, else estimate. Allowed range −90% to +500%. Approved items are skipped.
