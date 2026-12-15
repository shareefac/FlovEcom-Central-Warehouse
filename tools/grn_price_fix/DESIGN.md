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

## Invoice mode (CW-1267, 14 Dec 2026; docs/decisions.md RCF8; migration 0103)

The owner (CW chat, 14 Dec ~23:3x UK): "Fix them", then "Yes, build it". The case: supplier invoice SINV-000616 (final 18 Nov 11:55 UTC, before
the goods) and its receipt GRN-000008 (made from it, 18 Nov 13:41) lines 32 (CW-013005) and 38 (CW-013138): BOTH keyed 10 packs x 5 at £2.90 a
pack (50 units at 58p) for 2 boxes of 5 (10 pods at £2.90: the paper). The money is right (£29 a line), the unit price 1/5, the count 5x; a count
(CNT-000300, 2 Dec) took the phantom pods out. The cost engine takes such a receipt line's price from its invoice ("invoice price wins":
receiptBasis), so a `fix` row (above) is overridden, and the tool refuses an invoiced receipt anyway (money owed).

### The row: receipt_cost_fix kind `fix_invoice` (0103)
- The newest row of a line is in force, as before. A `fix_invoice` gives its unit_cost (1) as the receipt line's own price (receiptUnitCost, as a
  `fix`) and (2) over the price of the invoice line it names (sinv_document_id, sinv_line_no) for that receipt line's units: receiptBasis (an
  invoice final before the goods, the "receipt of the rest" path included) and documentEvents (an invoice of the goods after them: its event
  is written at the fixed price, so it moves nothing back). Another invoice line, or another invoice billing the same delivery later, still wins
  on top, as for a `fix`. A credit note of the line comes off as today, on top of the fixed price (its money). `undo` undoes it like a `fix`.
- The invoice, its lines, totals, VAT and what is owed are never changed; nor the posted receipt or its stock rows.
- The release before (84f2dc2d) takes the newest row only when it is a `fix`: it IGNORES a `fix_invoice` row (the invoice's price). So the way
  back is: undo the rows first (undo_grn_prices.php, re-cost, check), THEN the rollback build (cw1267-rollback = 84f2dc2d + 0103 byte for byte).
  The undo tool needs only CW's CostEngine::rebuild, so it also works after a code rollback (the release before gives the posted price anyway).

### The tool: fix_grn_prices.php --with-invoice [--allow-other] (grnfix_invoice.php)
- The list: `GRN number<TAB>receipt line<TAB>CW code<TAB>posted unit cost<TAB>new unit cost<TAB>SINV number<TAB>invoice line` (an 8th column
  `other` only for a new price that is not the slip's, refused unless --allow-other; --allow-other with no such line: refused). Strict: the whole
  file is refused on any line not understood (row and column named, never the cell); a receipt line or an invoice line twice: refused.
- The other options, the lock, the one transaction, the dry run by default, --apply with --forecast --to --source --expect-sha, the budget,
  the log before the commit, the exit codes: exactly the old mode's (above). The old mode's code is unchanged (the mode is its own file, loaded
  only with --with-invoice).
- Refused whole, nothing written (exit 2), unless EVERY line: the receipt exists and is POSTED (not taken back); the invoice exists, is a
  POSTED supplier invoice (not reversed, not a copy of an ERPNext invoice) of goods lines only (carriage, duty, service or other lines are
  spread into its landed price); goods_receipt_invoice of the receipt names EXACTLY that invoice ("no invoice link" otherwise: an invoice made
  from a receipt after the goods is refused); the receipt line is the list's line, of the list's item (not merged), the item on no other line of
  the receipt, its unit cost EXACTLY the list's posted one (stale guard), its stock rows goods in at it, some into our stock; the invoice line
  is the list's line, a goods line of the same item naming no delivery, with an arrival row, the item on no other line of the invoice; no
  credit note that is not cancelled (a draft too) credits that invoice line, no receipt-of-the-rest row names the invoice line or the receipt,
  no other invoice that is not cancelled bills the receipt line; the invoice line's unit cost, units a pack, pack price and units are the
  receipt line's (keyed wrong the same way) and its landed price (CostEngine::landed) is that unit cost; the new price is the slip's (the
  receipt line's pack price, a pack of N > 1, posted x N within 0.0001) unless `other`; no correction is in force on the line (none, or an
  undo); the cost job read every stock row of the line, each a receipt priced from exactly that invoice line at the posted price. After the
  rows (kind fix_invoice) and their audit rows (receipt_cost.invoice_fixed) and CostEngine::rebuild() of each item: the rebuilt history holds
  exactly the old sources, the corrected line's receipt events at the new price.
- Then as the old mode: recost_grn_prices.php --run=<run> (the run's item ids), check_grn_prices.php --run (a fix_invoice row is checked like a
  fix: its stock rows' events at its price), and the way back undo_grn_prices.php --of-run (fix and fix_invoice rows alike).

### Left at the posted price (what the owner still sees at 58p)
The receipt page (GRN-000008 lines 32 and 38: 10 packs x 5 at £2.90, 58p a unit) and the invoice page (SINV-000616: the same, £29.00 a line);
the stock rows; CW's stock average (report_item / CostHints: the item page's "average cost", the stock value reports by CW's average, the
starting prices of write-offs, hand-overs, take-backs, trade sales and supplier returns); the 50 units booked in (the count took the phantom
ones out on 2 Dec). What reads the cost engine (item_cost: the buying price, the sales' cost after the re-cost, profit, the day summaries)
gives £2.90 for those 50 units; while the phantom ones were on hand the engine's average counted them at £2.90 too (they left at the average).
