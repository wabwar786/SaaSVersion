============================================================
 V226 — RESTAURANT: VOID / REFUND — VIEW BILL, REFUND SINGLE ITEMS
 Wabwar Software House                     build 2026-12-09
============================================================

REQUIRES: V225 installed. VERSION must say "V225 build 2026-12-08"
before you start, and "V226 build 2026-12-09" after.

RESTAURANT only (retail not touched). The 2 new tables (order_refunds,
order_refund_items) are made by the software itself on first use — on
the cloud and on the shop PC. No database step.

WHAT IS NEW (back office -> Void / Refund)
 1. List
    - "Find bill no. (any date)" box: type 7 or L1-0007, press Enter.
      "Last 7 days" brings the normal list back.
    - Every bill: "View & refund" (voided bill: "View").
    - Status: Closed / Part refunded / Refunded / Voided; the Reason
      column shows "Refunded <amount>".
 2. Bill view
    - Bill number, date, cashier, takeaway / table, paid by, account.
    - Items with Qty, Price, Amount and Refund qty (- / + / All);
      subtotal, discount, service, delivery, tax, total paid, refunded,
      bill now. "Print copy" prints the bill.
    - Reason (Wrong item / Quality / Customer cancelled / Other) + note,
      Money back as (Cash back / Card / online back), "Put items back
      in stock" (off by default: cooked food is thrown away), Manager
      password, earlier refunds on this bill.
    - "Refund Rs ... · print slip": the refund + an 80 mm REFUND slip
      (bill printer on the shop PC; otherwise it prints here).
    - "Void whole bill" works as before.
 3. Money rules
    - Refund = the items' share of the bill, with its own tax, discount
      and service share. When the last items come back, the refund is
      exactly what is left of the bill (no paisa left over).
    - Cannot refund more than is on the bill.
    - Admin / Manager + manager password; a bill of a CLOSED account:
      Owner / Admin only (same as Void).
    - Cash back comes out of an OPEN account (drawer); with no open
      account a cash refund is refused. Card / online back does not
      touch the drawer.
    - Refund numbers: cloud R-0001, shop PC R-L1-0001 (never clash).
 4. Where refunds show
    - Close account (POS): "Less cash refunds" line; Expected cash
      lower by the cash refunds; REFUNDS line in the payment list.
    - Reports (by the refund's own date): Sales summary (Refunds + Net),
      Payment methods (minus lines), Sales by item, Tax summary, Profit
      and loss, Returns and refunds (each refund with its items).
    - Activity log: REFUND with approver.
    - Owner mobile app and dashboard figures are not changed (bill
      totals, before refunds).
 5. Sync: refunds made on the shop PC go to the cloud and back.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V226.bat into the project folder, double-click,
  press Y. It deletes ONLY these 9 files:

  VERSION
  RELEASES.json
  public\api.php
  public\router.php
  public\ops_db.js
  src\Services\OpsService.php
  src\Services\ReportService.php
  src\Services\Sync.php
  approved_ui\restaurant_pos.html

  (src\Services\RefundService.php is NEW — nothing to delete.)


############################################################
 STEP 2 — EXTRACT SaaSVersion_V226.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                                Search for
  ----------------------------------  -------------------------------------
  VERSION                             V226 build 2026-12-09
  RELEASES.json                       "V226 build 2026-12-09", "for": ["RESTAURANT"]
  public\api.php                      case 'refund-create'
  public\router.php                   ops_db.js?b=v226
  public\ops_db.js                    function vrOpen
  src\Services\RefundService.php      final class RefundService
  src\Services\OpsService.php         RefundService::cashForShift
  src\Services\ReportService.php      function refundRows
  src\Services\Sync.php               RefundService::TABLES
  approved_ui\restaurant_pos.html     Less cash refunds

  Every file also carries: V226 build 2026-12-09


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V226 item refund"
    git push
SHOP PC (offline restaurant) — on the shop PC: GET_UPDATE.bat, then
INSTALL_UPDATE.bat. (Needed: refunds are made and synced there.)
Then Ctrl+Shift+R on the back office and the POS.


############################################################
 TESTS
############################################################
 New — 46/46 (API on shop PC + cloud, Chromium AND Firefox):
  - bill view: items, totals, paid by, account;
  - refused: no reason, wrong password, cashier, more than on the
    bill, anything after all is refunded;
  - 1 naan: amount = its share incl. tax, R- number, slip lines;
    bill shows 1 refunded / 1 left; search by short bill number,
    status Part refunded; drawer expected cash down by the cash refund,
    REFUNDS line; card refund does not touch the drawer; last items =
    exactly the bill; status Refunded, bill stays CLOSED; audit REFUND;
  - reports: Sales summary Refunds + Net, Payment methods minus lines,
    Returns and refunds with items, Sales by item total, Profit and
    loss, Tax summary = net;
  - stock back on / off; Void whole bill still works;
  - sync: refunds + items reach the cloud; cloud numbers R-0001 style,
    shop PC continues R-L9-...;
  - UI: Find box, View & refund, search, bill view, Refund disabled
    until an item is picked, no reason = nothing saved, refund saved,
    screen amount = saved amount, no page errors, English text.
 Regression: sale point V221 24/24, printing 33/33, sync conflicts
 55/55, All Businesses 42/42, retail sync 22/22, retail 25/26 (only the
 old build-number check).
