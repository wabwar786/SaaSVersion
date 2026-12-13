============================================================
 V228 — RETAIL: ITEM CREATION — BOX SALE PRICE, OPENING QTY IN PCS, + UNIT
 Wabwar Software House                     build 2026-12-13
============================================================

REQUIRES: V227 installed. VERSION must say "V227 build 2026-12-13"
before you start, and "V228 build 2026-12-13" after.
(V227 not installed yet? Install V227 first, then this one.)

RETAIL only. Restaurant screens and behaviour do not change.
No database change: the box price is kept in the box row the POS already
reads (rtl_product_uom.retail_price); new units go in the units table
with this business's id. Both already sync to the shop PC and back.

WHAT IS NEW (retail -> Catalog & Pricing -> Item Creation)
 1. "Box / carton sale" block, in this order (Enter moves the same way):
      Box code  ->  Box size (pcs in 1 box)  ->  Box sale price
    Example: biscuit, 6 packets in a box, single 50, box 280.
    - Under the price: "Single 6 x 50 = 300 · saves Rs 20".
    - Box margin: "11.11% · Rs 28 per box (box cost 6 x 42 = 252)".
    - Box sale price empty = single price x box size (as before).
    - Change it any time with Edit -> Update item; the POS uses the new
      price at once.
 2. POS
    - Scan the BOX barcode -> 6 pcs at Rs 280 (2 boxes = 560).
    - Scan the single barcode -> Rs 50 each (6 singles = 300).
    - Stock always goes down in pcs.
 3. Opening qty (pcs): typed in pieces; "= 10 boxes" (60 pcs) or
    "= 10 boxes + 3 pcs" (63 pcs) is shown under it. Only for a new item:
    on Edit the box is locked (shows "Stock (pcs)") and the server ignores
    it; stock then changes only through Purchase / Stock Count.
 4. "+" next to Unit: New unit — Short code (DOZEN), Name, Sold by
    (Count = whole numbers only / Weight = decimals, e.g. 1.250 KG).
    It is saved for this business only and selected on the item. A code
    that already exists (e.g. PCS) is refused.
 5. Item list: new "Box price" column.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V228.bat into the project folder, double-click,
  press Y. It deletes ONLY these 5 files:

  VERSION
  RELEASES.json
  public\api.php
  src\Services\RetailItems.php
  approved_ui\retail\products.html


############################################################
 STEP 2 — EXTRACT SaaSVersion_V228.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                                Search for
  ----------------------------------  -----------------------------------
  VERSION                             V228 build 2026-12-13
  RELEASES.json                       "V228 build 2026-12-13", "for": ["RETAIL"]
  public\api.php                      case 'ritems-unit-add':
  src\Services\RetailItems.php        public static function addUnit
  approved_ui\retail\products.html    function boxInfo()

  Every file also carries: V228 build 2026-12-13


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V228 retail box sale price"
    git push
OFFLINE (retail shops) — shop PC: GET_UPDATE.bat, then INSTALL_UPDATE.bat.
Restaurant shop PCs do not need this update.
After deploy press Ctrl+Shift+R once on Item Creation.


############################################################
 TESTS
############################################################
 New — Item Creation 27/27:
  - Enter order Unit > Box code > Box size > Box sale price > Opening qty;
  - "Auto 300" when empty; saving hint and box margin; 60 pcs = 10 boxes,
    63 pcs = 10 boxes + 3 pcs;
  - saved: stock 60 pcs, box size 6, box price 280;
  - POS (server price): box scan 280, single 50, 6 singles 300,
    2 boxes 560;
  - Edit: box price 280 loaded, changed to 270, POS 270 at once, stock
    still 60; opening qty sent on edit ignored; empty box price = single x
    size (55 x 6 = 330); negative box price refused;
  - "+" unit: DOZEN added and selected; same code / PCS / bad code
    refused; weight unit; restaurant business refused (403).
 Regression: Stock on Hand (V227) 37/37; all 50 retail screens opened,
  49 with no error (Stock Transfer: same old error, not in the menu);
  restaurant Dashboard, POS, Reports, Menu, Void / Refund, Inventory,
  Settings, Orders — no error.
