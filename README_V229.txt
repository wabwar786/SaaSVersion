============================================================
 V229 — RETAIL: PURCHASE ORDERS (NEW) + 3 MENU ITEMS HIDDEN
 Wabwar Software House                     build 2026-12-13
============================================================

REQUIRES: V228 installed. VERSION must say "V228 build 2026-12-13"
before you start, and "V229 build 2026-12-13" after.
(Install order: V227 -> V228 -> V229.)

RETAIL only. Restaurant screens and behaviour do not change.
 - public\router.php (shared): only the retail cache number r12 -> r13,
   so every retail PC loads the new menu. Restaurant lines untouched.
 - public\api.php: new retail actions rpo-* (refused for restaurant).
No database change: orders are kept as purchase orders (rtl_docs type
PO), the table that already syncs between shop PC and cloud.

WHAT IS NEW
 1. Menu: Physical Stock Count, Day Closing (Stock) and Damage / Expiry
    Write-off are hidden for now. Pages and data are not deleted.
    (The damage / expiry report will be made later.)

 2. Stock & Purchasing -> Purchase Orders (rebuilt)
    Only an order list. It never changes stock, cost or the supplier's
    account.
    - Header: PO no. (automatic), order date, supplier (optional, default
      OPEN MARKET), needed by, note, prepared by.
    - Add items: scan a barcode (item or box) or type the name + Enter
      (a pick list shows when more than one item matches).
      "+ Add low-stock items": every item at or below its reorder level
      (or "last 30 days sale"), optional department.
    - Each line: barcode, item, unit, current stock, reorder at,
      suggested, demand qty (pcs, "= 6 box" shown), expected cost (last
      purchase cost, editable), expected total, last bought.
    - Total pcs and expected total.
    - Save draft / Save & print for approval (A4: lines, total in words,
      empty "Bought qty / Actual rate" columns for the market, signatures
      Prepared by / Approved by / Purchased by). The next print says
      DUPLICATE.
    - Status: Draft -> Printed -> Approved (manager / owner presses
      Approve) -> Received (when a Purchase Entry is posted from it);
      Cancel. Only a Draft can be changed (the server checks it too).
    - "All orders": search by PO no. or item name, filter by status.
    - Purchase Entry can still load an order's lines, as before.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V229.bat into the project folder, double-click,
  press Y. It deletes ONLY these 6 files:

  VERSION
  RELEASES.json
  public\api.php
  public\router.php
  approved_ui\retail\shell.js
  approved_ui\retail\purchase_orders.html

  (src\Services\RetailOrders.php is a new file; nothing to delete.)


############################################################
 STEP 2 — EXTRACT SaaSVersion_V229.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                                     Search for
  ---------------------------------------  ------------------------------
  VERSION                                  V229 build 2026-12-13
  RELEASES.json                            "V229 build 2026-12-13", "for": ["RETAIL"]
  public\api.php                           case 'rpo-boot':
  public\router.php                        ?b=r13
  src\Services\RetailOrders.php            final class RetailOrders
  approved_ui\retail\shell.js              'count', 'dayclose', 'wastage'
  approved_ui\retail\purchase_orders.html  rpo-save

  Every file also carries: V229 build 2026-12-13


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V229 retail purchase orders"
    git push
OFFLINE (retail shops) — shop PC: GET_UPDATE.bat, then INSTALL_UPDATE.bat.
Restaurant shop PCs do not need this update.
After deploy press Ctrl+Shift+R once.


############################################################
 TESTS
############################################################
 New — Purchase Orders + menu 32/32:
  - menu: the 3 items hidden, Purchase Orders still there;
  - "+ Add low-stock items" (4 items below reorder), stock 0 / reorder 12
    / suggested 48, expected cost 468.20, total 22,473.60, last bought;
  - name search pick list, box barcode scan, "= 6 box", no double line;
  - save draft -> PO number; total = sum of lines; stock and cost NOT
    changed; draft edit 48 -> 50 keeps the number;
  - A4 print; status Printed and locked; server refuses changes; second
    print DUPLICATE;
  - purchase officer cannot approve (server + no button); owner approves;
  - Purchase Entry still lists the order and loads its lines once
    (50, not the old 48);
  - All orders: status filter, item search; next number; cancel; empty
    order refused; restaurant business refused (403).
 Regression: Item Creation (V228) 26/27 (only its own V228 version line
  differs now), Stock on Hand (V227) 37/37; all 50 retail screens opened,
  49 with no error (Stock Transfer: same old error, not in the menu);
  restaurant Dashboard, POS, Reports, Menu, Void / Refund, Inventory,
  Settings, Orders — no error.
