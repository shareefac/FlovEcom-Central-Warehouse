# Under-priced Goods In lines: their order price (builder G1, 8 Dec 2026; docs/decisions.md RCF1-RCF6)

The owner (CW chat, 8 Dec ~19:25 UK): "The order prices". 115 lines of 26 posted receipts (23 Nov - 7 Dec) were keyed with ONE item's
price as the price of a pack of N (N > 1): CW's buying prices (CostEngine: item_cost, item_cost_event) took the receipt's price, so the
items look too cheap and their sales since show too much profit.

## Where the cost engine takes a receipt line's price
Only from the posted receipt itself: `stock_ledger.unit_cost` of the line's goods_in rows (`ledgerEvent()`; also `receiptBasis()`'s
fallback), and `document_line.unit_cost` when an invoice bills a line the engine has no receipt event of (`documentEvents()`). Every item's
history is written again from those rows whenever an event comes late (`rebuild()`), so whatever corrects the price must be in what the
engine READS, not in its output.

## The choice: a correction row the cost engine reads (new table `receipt_cost_fix`, migration 0098)
- One row per corrected receipt line: the receipt, its line, its item, the price it was posted with, the corrected price, the run, the
  reason, who. Append-only (the app login: SELECT, INSERT); the NEWEST row of a line is in force: a `fix` gives its price, an `undo` puts
  the posted price back. CostEngine reads it in the three places above (`receiptUnitCost()`), nothing else does.
- The tool (`fix_grn_prices.php`) checks every line strictly, writes the rows and one audit row per line, then `CostEngine::rebuild()` of each
  item: its whole history written again from its start, every later event kept, the corrected receipts at the order price: exactly what the
  engine gives a twin receipt keyed right (the test proves it). Then `recost_grn_prices.php --run=<the run>` re-costs the sales of the run's
  own item ids (bin/recost_sales.php's RecostSales; a merged item too), over the range the tool printed (its forecast says what it will
  write), and `check_grn_prices.php --run=<the run>` says COMPLETE (every stock row's event at the run's price, nothing left to re-cost).
  Way back: `undo_grn_prices.php` adds an `undo` row per line and rebuilds again (the posted price, every later event kept), then the same
  re-cost and check of the undo run. Round 2 (the final review of 6739287c): docs/decisions.md RCF7.

## Why not the other ways
- Correct the receipt's own rows (stock_ledger, document_line, grn_line): CW's design forbids it. `stock_ledger` is append-only (the app
  login has SELECT/INSERT only, D23); a posted receipt's grn_line content is pinned by its write-once `grn_posting` anchor (G3) and its stock
  rows must carry the line's unit cost (G4); so it would mean rewriting three records CW guarantees never change, as the admin login.
- A correction / revaluation path: CW has none (`stock_value_ledger` kind `cost_adjust` belongs to IM8's Valuation.php, never built: the
  table is empty and nothing reads it).
- A supplier invoice ("invoice price wins"): refused by the brief, it is money owed.
- Hand-written item_cost_event rows only: the next late event rebuilds the item from the receipt's posted price and the fix is lost.

## What it means
- A CW release: migration 0098 (one new, empty table) + the CostEngine change + its grants; the tool runs after it, from a folder outside
  the release (`GRNFIX_ROOT`, default /opt/cw-prod).
- No supplier invoice, no payable, no posted document or ledger row changed.
- Left at the keyed price (not the cost engine's; the lead / owner decide): the receipt pages (the line still says £13.75), the stock value
  reports and CW's stock average (report_item, ReportViews' value, CostHints), and a supplier invoice made "from the receipt" (its lines start
  from the receipt's prices). When the real invoice is posted, "invoice price wins" works on top of the corrected price.
