============================================================
 V230 — RETAIL: DASHBOARD REDESIGNED
 Wabwar Software House                     build 2026-12-13
============================================================

REQUIRES: V229 installed. VERSION must say "V229 build 2026-12-13"
before you start, and "V230 build 2026-12-13" after.
(Install order: V227 -> V228 -> V229 -> V230.)

RETAIL only. Restaurant screens and behaviour do not change.
public\api.php: new retail actions rdash, rdash-find, rdash-item
(refused for restaurant). No database change. Read-only page.

WHAT IS NEW (retail -> Dashboard)
 - Period: Today / Yesterday / This week / This month / Pick dates.
 - Sale strip: net sale (vs same day last week, or the days before),
   bills + average, gross profit (items that have a cost price), cash,
   card / online, credit (khata), returns.
 - Position strip (now): stock value at cost, receivable (khata),
   payable to suppliers (+ overdue), cash in drawers (open accounts),
   low stock, out of stock.
 - Sale vs purchase chart: 12 months or last 30 days (purchase = posted
   Purchase Entry).
 - Needs attention, each with a button to its screen: out of stock, below
   reorder, overdue suppliers, payment slips due, purchase orders waiting
   approval, negative stock, items with no cost price.
 - Hourly sale, top items (amount / qty, with profit), sale by department.
 - Counters & accounts: open now + closed today, bills, sale, cash in
   drawer, last bill.
 - Item detail (from the old software): pick an item + month + year ->
   sold, bought, in stock, margin, daily graph, last purchase.
 - Quick actions (only those the user may open). F1 = POS, F5 = refresh.
   Refreshes by itself every 2 minutes.

############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V230.bat into the project folder, double-click,
  press Y. It deletes ONLY these 4 files:

  VERSION
  RELEASES.json
  public\api.php
  approved_ui\retail\index.html

  (src\Services\RetailDashboard.php is a new file; nothing to delete.)

############################################################
 STEP 2 — EXTRACT SaaSVersion_V230.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.

############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                                Search for
  ----------------------------------  -----------------------------------
  VERSION                             V230 build 2026-12-13
  RELEASES.json                       "V230 build 2026-12-13", "for": ["RETAIL"]
  public\api.php                      case 'rdash':
  src\Services\RetailDashboard.php    final class RetailDashboard
  approved_ui\retail\index.html       rdash-item

  Every file also carries: V230 build 2026-12-13

############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V230 retail dashboard"
    git push
OFFLINE (retail shops) — shop PC: GET_UPDATE.bat, then INSTALL_UPDATE.bat.
Restaurant shop PCs do not need this update.
After deploy press Ctrl+Shift+R once on the Dashboard.

############################################################
 TESTS
############################################################
 New — Dashboard 23/23 (16 test bills, 26,216 items):
  - a card sale of Rs 2,790: net sale +2,790, bills +1, card +2,790,
    cash unchanged, gross profit +210 (2,790 - 2,580 cost);
  - counter row: drawer = opening 5,000 + cash sales; position numbers
    equal Stock on Hand; departments and hours add up to the sale;
  - 12-month and 30-day chart; Yesterday = Rs 0; This month; Pick dates;
    top items by qty; item detail (sold / stock); quick actions by
    permission; user without Dashboard permission refused; restaurant
    business refused (403); no page errors.
 Regression: Purchase Orders 31/32 (only its own V229 version line
  differs now); all 50 retail screens opened, 49 with no error (Stock
  Transfer: same old error, not in the menu); restaurant Dashboard, POS,
  Reports, Menu, Void / Refund, Inventory, Settings, Orders — no error.
