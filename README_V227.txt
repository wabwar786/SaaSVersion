============================================================
 V227 — RETAIL: STOCK ON HAND (NEW SCREEN) + EXCEL EXPORT SWITCH
 Wabwar Software House                     build 2026-12-13
============================================================

REQUIRES: V226 installed. VERSION must say "V226 build 2026-12-09"
before you start, and "V227 build 2026-12-13" after.

RETAIL only. Restaurant screens and behaviour do not change.
No database change (no new table, no new column).
 - approved_ui\retail\stock.html is a retail page.
 - public\api.php: new retail actions (rstock-list, rstock-export) and
   two Super Admin actions (sa-stock-export-status / -toggle) that refuse
   restaurant businesses. "Save modules" on a restaurant is unchanged.
 - approved_ui\super_admin.html: the new "Excel export" button appears
   only in the panel of a RETAIL business.

WHAT IS NEW (retail -> Stock & Purchasing -> Stock on Hand)
 1. Compact list: 30 px rows, 20 items per page (50 / 100 to choose).
    Columns: #, Barcode, Item name, Department, Unit, On hand,
    Reorder at, Max, To order, Cost, Stock value, Sale price,
    Last received, Status. The barcode is shown instead of SKU-00030.
 2. Summary strip (whole store): Items, Stock value at cost,
    Stock value at sale price, Low stock, Out of stock, Negative stock,
    No cost price. Click Low / Out / Negative / No cost to filter.
 3. Search runs on the server over ALL items (26,000+ tested):
    - a scanned or typed barcode finds that exact item (leading 0 kept);
    - item name: every word typed must be in the name, from the start of
      a word ("oyster", "800ml", "key 800");
    - a barcode that starts with the typed digits also matches.
    Plus Department, status buttons (All / In stock / Low / Out /
    Negative / No cost) and "Hide zero-stock items".
 4. Problems first: negative, out of stock, low, no cost, then the rest.
    Click Item name / On hand / Stock value / Status to sort.
 5. "+ New item" opens Item Creation (only for users who have it).
 6. Print = the rows on screen. F2 = search, F5 = refresh the list.
 7. Excel export is OFF for every business. Super Admin -> All Businesses
    -> choose the retail business -> Setup -> "Excel export" -> Turn on.
    When off there is no button and the server refuses the download even
    from a direct link. Offline shop PCs get the change at their next
    sync. Every export is written to the Audit log.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V227.bat into the project folder, double-click,
  press Y. It deletes ONLY these 5 files:

  VERSION
  RELEASES.json
  public\api.php
  approved_ui\super_admin.html
  approved_ui\retail\stock.html

  (src\Services\RetailStockView.php is a new file; nothing to delete.)


############################################################
 STEP 2 — EXTRACT SaaSVersion_V227.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                                Search for
  ----------------------------------  -----------------------------------
  VERSION                             V227 build 2026-12-13
  RELEASES.json                       "V227 build 2026-12-13", "for": ["RETAIL"]
  public\api.php                      case 'rstock-list':
  src\Services\RetailStockView.php    final class RetailStockView
  approved_ui\super_admin.html        async function bizStockExport
  approved_ui\retail\stock.html       rstock-list

  Every file also carries: V227 build 2026-12-13


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V227 retail stock on hand"
    git push
OFFLINE (retail shops) — shop PC: GET_UPDATE.bat, then INSTALL_UPDATE.bat.
Restaurant shop PCs do not need this update.
After deploy press Ctrl+Shift+R once on the Stock on Hand page.


############################################################
 TESTS
############################################################
 New — Stock on Hand 37/37 (26,212 items):
  - first page, 30 px rows, problems first, barcode not SKU;
  - search "oyster", "key 800", "0199628085794" (leading zero),
    a barcode deep in the list, no-match message;
  - Low / Out strip and buttons, department, sort, 100 rows, next page,
    hide zero stock;
  - Excel hidden and direct link refused (403) when off; Super Admin turns
    it on -> button shows, download has the filtered rows with the
    leading-zero barcode, full export has every item; off again -> 403;
  - Super Admin: button only on retail; switch refused for a restaurant;
    saving the module list (also "all modules") keeps the switch;
  - restaurant user cannot call the retail stock list (403).
 Speed: list / search 0.10–0.21 s on 26,212 items.
 Regression: all 50 retail screens opened, 49 with no error (Stock
  Transfer gives the same old error as before; it is not in the retail
  menu). Restaurant: Dashboard, POS, Reports, Menu, Void / Refund,
  Inventory, Settings, Orders — no error. Restaurant "Save modules"
  works as before.
