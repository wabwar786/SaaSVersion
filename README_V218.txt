============================================================
 V218 — RETAIL: ITEM IMPORT, PURCHASE RETURN, PAY BUTTON, SYNC
 Wabwar Software House                     build 2026-11-30
============================================================

REQUIRES: V217 installed. VERSION must say "V217 build 2026-11-29"
before you start, and "V218 build 2026-11-30" after.

RETAIL only. Restaurant screens are not changed; restaurant sync
was re-tested (55/55). No manual database step (new tables are made
by the software on first use).

WHAT IS NEW
1. Import Items from Excel / CSV (Item Creation -> Import from Excel)
   - Category and Department: tick the column they come from
     (e.g. B: Head), or "No category" / "No department".
   - "Brand" is now called Company.
   - Same barcode twice in the file: the first row is imported, the
     next ones are dropped (shown as "Dropped — same barcode as row N").
   - Short codes (0073, 1111) are accepted as they are. A CSV is now
     read as text, so 0073 stays 0073 (it was becoming 73).
   - No proper barcode (empty, or spaces / special letters such as
     "DOVE BODY LOTION 400ML"): the item gets an automatic unique
     code (100001, 100002 ...). The same wrong text twice = one item.
   - Quantity = current stock (opening stock).
   - Sale price 0 = imported as Inactive (hidden from the POS until a
     price is set).
   - Your all_items.csv: 35,160 rows -> 35,138 items, 22 dropped,
     5 automatic codes, 17 Inactive (price 0), 0 errors.
2. Purchase Return = the Purchase Entry screen in RED.
   - Same grid, same calculation (disc, GST, disc after, adv tax),
     same keys.
   - "Against purchase bill" is optional. With a bill: "Load items"
     puts the bill's items on the screen, and a line can never return
     more than the bill bought (less earlier returns) — shown under
     the qty as "bill: 12" and in red if more.
   - Without a bill: allowed. The supplier balance goes down and
     Supplier Payment uses it against the oldest unpaid bill.
   - Debit note no., Return date, Mode (Credit = reduce payable /
     Cash refund), Save draft, Approve, Verify, Post return
     (manager / owner, tick Confirm).
   - Posting: stock goes down, supplier ledger PURCH_RET, the bill's
     balance in Supplier Payment goes down.
3. Old "Pay" button (Purchasing page, supplier list) opens Supplier
   Payment with the supplier and its unpaid bills filled in. The old
   small pay window is gone — one way to pay a supplier.
4. Sync (shop PC <-> cloud, when internet is on)
   - Found: the cloud refused every retail table, so a retail shop
     PC never sent sales, stock, purchases or payments up. Fixed.
   - Retail shop PC now sends up: all retail tables (sales, stock,
     items, purchases, returns, supplier ledger, payment slips,
     CPV / BPV ...).
   - And takes down: items, departments, categories, companies,
     suppliers, supplier ledger, purchase bills, payment slips,
     CPV / BPV — so a payment made by Accounts on the cloud reaches
     the shop, and a slip printed at the shop can be scanned online.
   - Numbers can never clash: what the CLOUD makes carries "C"
     (BPV-C-000001, GRN-C-2026-0001). The shop PC keeps its normal
     numbers (CPV-000001, GRN-2026-0001). With several branches, each
     shop PC adds its branch code.
   - Only a RETAIL business's shop PC changes. Restaurant shop PCs
     sync exactly as before.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V218.bat into the project folder, double-click,
  press Y. It deletes ONLY these 11 files:

  VERSION
  RELEASES.json
  public\api.php
  src\Services\RetailImport.php
  src\Services\RetailPayables.php
  src\Services\RetailPurchase.php
  src\Services\RetailDocs.php
  src\Services\Sync.php
  approved_ui\retail\import_products.html
  approved_ui\retail\purchase_return.html
  approved_ui\retail\purchasing.html

  src\Services\RetailPurchaseReturn.php is new; nothing to delete.


############################################################
 STEP 2 — EXTRACT SaaSVersion_V218.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                                      Search for
  ----------------------------------------  ------------------------------
  VERSION                                   V218 build 2026-11-30
  RELEASES.json                             "V218 build 2026-11-30", "for": ["RETAIL"]
  public\api.php                            case 'rpret-boot'
  src\Services\RetailImport.php             automatic unique code
  src\Services\RetailPurchaseReturn.php     final class RetailPurchaseReturn
  src\Services\RetailPayables.php           public static function sideTag
  src\Services\RetailPurchase.php           GRN-C-2026-0001 on the cloud
  src\Services\RetailDocs.php               GRN-C-2026-0001 on the cloud
  src\Services\Sync.php                     function isRetailNode
  approved_ui\retail\import_products.html   data-pick
  approved_ui\retail\purchase_return.html   PURCHASE RETURN = Purchase Entry in RED
  approved_ui\retail\purchasing.html        supplier_payment.html?supplier_id=

  Every file except api.php, VERSION and RELEASES.json also carries:
  V218 build 2026-11-30


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V218 retail import, purchase return, pay button, sync"
    git push
OFFLINE (retail shop PC) — shop PC: GET_UPDATE.bat, then
INSTALL_UPDATE.bat. Then on the shop PC: Sync now once.
After deploy press Ctrl+F5 (Firefox: Ctrl+Shift+R). Purchase Return
must show "Purchase Return · V218 build 2026-11-30" at the bottom right.


############################################################
 TESTS
############################################################
 New:
  - Purchase return / import / payables, API: 26/26
    (bill limit, item not on bill, Confirm, draft, same calc as the
    purchase, stock, ledger, bill balance, return without bill used on
    the oldest bill, bills add up to the balance, import auto codes,
    short codes, price 0 Inactive, qty = stock).
  - Screens 18/18 in Chromium AND Firefox (tick boxes, your full
    all_items.csv check: 22 / 5 / 17 / 0 errors, a 1,200-row piece
    really imported, return page red + same grid, Load items, "bill:"
    limit, post, no-bill return, Pay button opens Supplier Payment).
  - Sync shop PC <-> cloud: 22/22 (purchase, return, slip, CPV up;
    Accounts BPV on the cloud down; slip closed on both sides; same
    balance and stock both sides; cloud GRN-C / shop GRN never clash;
    cloud bill shows in the shop's Supplier Payment).
 Regression:
  - Retail: audit 113/113, screens 149/149, Item Creation 96/96 and
    43/44, payables 71/71 and 34/35, menu 7/7, Purchase Entry 50/51
    and 22/23 (each failing line only looks for an older build number
    on screen).
  - Restaurant: printing 33/33, kitchen print 25/25, sync 55/55,
    Copy menu (V217) 21/21.
