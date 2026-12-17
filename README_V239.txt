SaaSVersion V239 build 2026-12-16  (RETAIL only - restaurant not touched)
=====================================================================
V239 is CUMULATIVE: V231 ... V238 + V239. Install only V239.

INSTALL ORDER
-------------
1. Take a database backup (Railway dashboard -> MySQL -> Backups, as usual).
2. Copy DELETE_OLD_FILES_V239.bat into your project folder on your local PC
   (the one you push to GitHub/Railway) and double-click it.
   If a shop PC runs the offline version: do the same in its SaaSVersion folder.
3. Extract SaaSVersion_V239.zip into the same folder.
4. On your local PC CMD, inside the project folder:
      git add -A
      git commit -m "V239 retail audit fixes"
      git push
   Wait until Railway dashboard -> Deployments shows the new deploy as Active.
5. Shop PC (offline version): close the black server window and start it again
   (START_RETAIL.bat), then Ctrl+F5 on the POS page.
6. Printers & Devices: open each receipt printer, set Counter (C1 / Counter 1),
   Network IP or USB share name, Paper 80/58, and save once.

WHAT IS FIXED IN V239 (issues found in the audit)
-------------------------------------------------
1. Purchase Return without a bill
   Before: any qty of any item could be returned, so stock and the supplier
   balance went below zero (audit test: stock -2, balance -300).
   Now, when no bill is chosen, the return qty may not be more than:
     a) what was bought from THIS supplier, less what was already returned to him;
     b) the stock in hand.
   The screen shows the reason, e.g. "SURF EXCEL 1KG: only 0 can be returned
   to HAMZA TRADERS (bought from this supplier, less returns)".
   Return against a bill works as before.
2. Printers & Devices
   Before: the form sent fields the server does not keep (Model, Connection,
   Assigned to) and every save failed ("Enter the printer IP address"), and the
   POS never used the printers.
   Now: fields = Printer name, Type (Receipt / Label), Counter, Network IP,
   USB printer (Windows share name), Paper 80 / 58, Default, Status.
   POS: the bill goes to the Receipt printer of its counter (Counter = counter
   name or code), else the Default receipt printer.
     - Shop PC (offline version): printed STRAIGHT on the printer, no print box.
       If the printer does not answer, the bill is still saved and the print
       box opens, with the reason.
     - Cloud (Railway): a cloud server cannot reach a printer in the shop, so
       the browser print box is used, in the printer's paper size (58 / 80 mm).
   Restaurant printing (KOT / bill) is not changed; the shared printer code is
   only used, not edited.
3. POS empty screen hint: "the list opens by itself" (V238 behaviour).

ALSO INCLUDED - V238 - Retail POS Counter
----------------------------------------
1. Last scanned item is on TOP of the bill (highlighted). Scanning the same item
   again adds the qty and moves that line to the top. S# keeps the scan order.
   F3 starts on the top line; Down arrow goes to the line under it.
2. Search list opens by itself after 3 letters (no Enter): a table with
   Item name, Code, Retail price, In hand (0 or less in red); typed letters
   are marked; Up/Down choose, Enter adds, Esc closes.
   A full barcode / code typed + Enter always adds that exact item.
3. Qty change: no Yes / No box any more. A qty above the stock in hand is
   taken; the line shows "MORE THAN IN HAND (n)" and a short note appears.
4. F5 (or Save & Print / Enter in Payment): a payment box opens first.
   - The method already chosen (Cash by default) is selected.
   - Cash: "Cash received" is filled with the bill amount (or what was typed),
     change is shown. Split: type the cash part, the rest is card.
     Credit: needs the customer (F4).
   - Left/Right arrows (or 1-4 when not typing an amount) change the method;
     Enter = save & print; Esc = back to the bill (nothing saved).
   Refund bills (returns more than sales) and Ctrl+F11 void bills work as before.
5. New 80 mm bill print: business name / logo on top, SALE INVOICE
   (SALES TAX INVOICE with FBR), big BILL #, date / counter / cashier /
   account / customer / paid-by, each item name in bold with code, qty, rate,
   amount under it, Items / Qty, Gross, Discount, Tax, big NET TOTAL,
   Cash received / Change / You saved, FBR QR + number. Closing and khata slips
   are unchanged.
6. Fix (old problem found while testing): pressing Delete in the scan box to
   rub out typed text voided the selected bill line. Now Delete voids a line
   only when the scan box is empty.

ALSO INCLUDED - V237 - "Illegal mix of collations" on Railway
---------------------------------------------------------------
Your error: counters_v2: 1267 Illegal mix of collations
            (utf8mb4_0900_ai_ci,IMPLICIT) and (utf8mb4_unicode_ci,IMPLICIT)
Reason: Railway runs MySQL 8. The new sale-counter columns (V231) were added
without naming a collation, so MySQL 8 gave them its own default
utf8mb4_0900_ai_ci, while the old columns are utf8mb4_unicode_ci (the project
standard). Comparing the two (counter <-> account) is refused by MySQL.
(The test server is MariaDB, where both are the same; that is why it did not
show in tests before. The test now forces the mix and checks the repair.)
Fixes:
  1. Every new text column is created on utf8mb4_unicode_ci.
  2. Columns made before V237 on another collation are put back on
     utf8mb4_unicode_ci by themselves (cashier_shifts, rtl_sales,
     rtl_sale_items, rtl_counters, rtl_products, ... new columns only).
  3. POS password log table (rtl_pin_log): same.
  4. Supplier payment tables (Payment Slips / Supplier Payment:
     rtl_pay_slips, rtl_pay_slip_bills, rtl_supplier_payments,
     rtl_supplier_pay_alloc, rtl_doc_prints) had the same weakness: created on
     utf8mb4_unicode_ci now, and put back if made earlier.
  5. New purchase columns: same collation.

ALSO INCLUDED - V236 (the "cashier cannot open an account" problem)
--------------------------------------------------------------------
Reason found and proven by a test:
  When a screen of the sale counter loads, the server prepares several things
  together (is this user a cashier, counters, POS passwords, FBR, logo).
  They were inside ONE block: if any one of them failed on the server (for
  example a new column that the server could not add on Railway), ALL of them
  were dropped, "is this user a cashier" went missing, and a real cashier saw
  "Accounts are opened by cashiers". Test: V235 with one missing column ->
  is_cashier missing; V236 on the same database -> cashier, account opens.
Fixes:
  1. Each thing is prepared on its own. One failure no longer hides the others;
     a cashier is always recognised.
  2. The new columns are checked every time (cheaply). A column that could not
     be added once is added again by itself. Before, a "ready" mark was written
     even after a failure, so it was never retried.
  3. If one column cannot be added, the others are still added (one by one).
  4. A real server problem is shown in red on Opening & Closing Shift (and the
     POS) with its reason, instead of a wrong message.

WHICH SCREENS DOES A NEW USER GET?
----------------------------------
The ROLE decides the screens; there is nothing else to tick. In
Users & Access -> + New user, choose the role:
  Cashier          -> Opening & Closing Shift, Retail POS Counter, Sales / Invoices,
                      Customer Credit / Khata, Shift Closing (own account only)
  Store Manager    -> sale counter (all accounts), catalog, pricing, stock,
                      purchasing, customers, khata, reports, settings
  Floor Staff      -> products, prices, labels, stock count, scale items
  Storekeeper      -> stock, goods received, batches, transfers, count, write-off
  Purchase Officer -> purchase orders, purchasing, returns, suppliers, goods received
Your "cashier" user (role Cashier) already has the right screens.

ALSO INCLUDED - V235
---------------------
1. The problem: only a user whose ROLE NAME contains the word "Cashier" was
   treated as a cashier. A user with another role that may use the Retail POS
   (old role, custom role, renamed role, e.g. "Counter Staff" / "Sales Man")
   got "POS is for cashiers" and could never open an account.
   Now: a user who may use the Retail POS and is not the owner / a manager
   is a cashier - he opens his own account and sells.
   Owner / managers are the same as before (no own account; Super Admin
   "Login as" still makes any user a cashier for checking).
2. The "Back" button on the POS notice now goes to a page the user may open:
   cashier -> Opening & Closing Shift; owner / manager -> Dashboard.
3. Purchase Officer, Floor Staff, Storekeeper (no POS): still not cashiers.

ALSO INCLUDED - V234
-------------------
A. Users & Access (System -> Users & Access)
   1. "+ New user": full name, phone, username, email (optional), role,
      password (at least 6, typed twice). The user can sign in at once.
   2. Each user: Edit (name, phone, email, role), Password (set a new one),
      Disable / Enable. Users are not deleted: a disabled user cannot sign in,
      his bills, accounts and khata stay in the reports.
   3. Safe: the owner row cannot be disabled, nobody can disable himself,
      "Owner / Admin" is not offered for a new user, same username refused.
   4. Who can use it: the owner, and Super Admin through "Login as".
      Cashiers and other roles do not see the list and cannot create users.
   5. Uses the same user service that already existed on the server
      (no server file changed for this), so nothing else is affected.
B. No restaurant words on any retail screen
   1. Users & Access: the "restaurant's KDS/Tables" line removed.
   2. Printers & Devices: printer type is Receipt / Label only (no "Kitchen").
   3. Offline / Sync: step 2 says START_RETAIL.bat.
   4. Settings: business type always shows "Supermarket / Retail".
   5. New file START_RETAIL.bat (project folder): same start engine as before,
      window title "Retail Software". The old START_RESTAURANT.bat is not touched.
   Checked by a test that opens all 50 retail screens and searches the text.

ALSO INCLUDED - V233 - Super Admin can use the whole retail software
--------------------------------------------------------------------
How to use (on the cloud / Railway site):
  Super Admin panel -> open the business -> Login as -> choose the Owner
  -> Sale Counter -> Opening & Closing Shift -> open account -> Retail POS Counter.
  When done: close the account, then press Exit on the red Super Admin bar.

1. In "Login as" the session is Owner + Cashier together: every retail screen,
   plus open own account, sell, F3, +barcode, F11 void, F12 return, discount,
   khata cash, close own account. Manager screens too (counters, settings,
   POS passwords, close any forgotten account).
2. POS passwords (discount / void / return) are not asked from Super Admin.
   Each one is still logged: Void / Return log shows approver
   "Super Admin (your email)".
3. The account is marked "Opened by Super Admin" (cashier_shifts.sa_by) and
   the cashier name on the account and on every bill gets "(SA)".
   Example: "Demo Supermarket Owner (SA)".
4. POS top bar shows an orange "SUPER ADMIN" badge. My Account page shows an
   orange note: bills made here are REAL (stock and sale change).
5. My Account page lists only the accounts of the user you logged in as
   (Shift Closing History still shows everybody).
6. Not changed: real cashiers (password still asked), normal owner / manager
   login (still cannot open an account), cleared bill can never be edited
   (also not by Super Admin), restaurant.
7. Works on the cloud only (Login as is cloud only).

ALSO INCLUDED - V232 FIXES (audit of the whole retail module)
--------------------------------------------------
1. Same bill saved twice is now impossible: if the network drops after F5 and
   the cashier presses F5 again, the server returns the first bill (same number),
   no duplicate sale, no double stock minus.
2. Accounts opened online get "W" in the number (C1W-261213-1). Accounts opened
   on a shop PC (offline node) have no W. So two places can never make the
   same account number and sync never clashes.
3. An old shift that was open before V231 (no account number) is shown on
   My Account as "OLD SHIFT" with a Close button. Until it is closed the POS asks
   to close it first. Nothing is lost.
4. PIN safety: 3 wrong PINs = 1 minute lock (V231). New: 10 wrong PINs within
   24 hours = PIN locked until the manager sets a new PIN in Settings.
5. Report "Fast / slow moving" was counting all-time sales and took 30+ seconds;
   now it counts only the chosen dates and opens in under 1 second.
6. All reports use the date index (faster on big data).
7. Sales summary + Dashboard "Returns" now include returns done at the POS (F12).
8. Dashboard "Counters & accounts": each account shows its own last bill and its
   closing figures; open accounts first.
9. Manager/owner can close any forgotten open account from Shift Closing History.
10. Khata payment and Close Account screens: checkbox size fixed.

TESTS RUN (V239)
----------------
- New 21/21: return with no bill: never bought -> refused; bought 10 -> 11
  refused; other supplier refused; 4 ok; then 7 refused (6 left); 5 refused
  when 3 in stock; 3 ok, stock 0 never below; balance 450 never below 0.
  Printers form saves; list shows IP / paper / default. Shop PC POS: bill sent
  to a test network printer (ESC/POS, BILL # 0001, NET TOTAL, cut), no print box;
  printer off -> bill saved + print box + reason. Cloud: print box in 58 mm.
- Purchase chain audit 20/20 (PO -> purchase -> stock -> balance -> slip ->
  payment -> ledger -> register; customers; printers)
- V238 POS 22/22, POS screen 64/64, network 11/11, collation 11/11 + 3/3,
  V236 9/9, V235 11/11, Users 23/23, Super Admin 19/19, sale point 74 + 37,
  FBR 19, reports 35, PIN 3, older screens 27 + 32 + 23,
  6 counters together: 180 bills, 0 errors
- Restaurant smoke test: 8/8 screens open with no error (not changed)

FILES IN THIS ZIP (delete the old copy first - DELETE_OLD_FILES_V239.bat does it)
  VERSION          -> contains: V239 build 2026-12-16
  RELEASES.json    -> contains: "V239 build 2026-12-16"
  approved_ui/retail/closing.html            -> search: build: V232 build 2026-12-13
  approved_ui/retail/counters.html           -> search: build: V232 build 2026-12-13
  approved_ui/retail/khata.html              -> search: build: V232 build 2026-12-13
  approved_ui/retail/module_config.js        -> search: build: V239 build 2026-12-16
  approved_ui/retail/offline_sync.html       -> search: build: V234 build 2026-12-13
  approved_ui/retail/pos.html                -> search: build: V239 build 2026-12-16
  approved_ui/retail/pos_print.js            -> search: build: V239 build 2026-12-16
  approved_ui/retail/products.html           -> search: build: V232 build 2026-12-13
  approved_ui/retail/returns.html            -> search: build: V232 build 2026-12-13
  approved_ui/retail/sales.html              -> search: build: V232 build 2026-12-13
  approved_ui/retail/settings.html           -> search: build: V234 build 2026-12-13
  approved_ui/retail/shell.js                -> search: build: V232 build 2026-12-13
  approved_ui/retail/shift.html              -> search: build: V236 build 2026-12-13
  approved_ui/retail/tax.html                -> search: build: V232 build 2026-12-13
  approved_ui/retail/users.html              -> search: build: V234 build 2026-12-13
  public/api.php                             -> search: build: V239 build 2026-12-16
  public/router.php                          -> search: build: V232 build 2026-12-13
  src/Services/RetailCatalog.php             -> search: build: V232 build 2026-12-13
  src/Services/RetailCounter.php             -> search: build: V239 build 2026-12-16
  src/Services/RetailDashboard.php           -> search: build: V232 build 2026-12-13
  src/Services/RetailDocs.php                -> search: build: V232 build 2026-12-13
  src/Services/RetailFiscal.php              -> search: build: V232 build 2026-12-13
  src/Services/RetailItems.php               -> search: build: V232 build 2026-12-13
  src/Services/RetailOrders.php              -> search: build: V232 build 2026-12-13
  src/Services/RetailPayables.php            -> search: build: V237 build 2026-12-13
  src/Services/RetailPos.php                 -> search: build: V233 build 2026-12-13
  src/Services/RetailPurchase.php            -> search: build: V237 build 2026-12-13
  src/Services/RetailPurchaseReturn.php      -> search: build: V239 build 2026-12-16
  src/Services/RetailReportService.php       -> search: build: V232 build 2026-12-13
  src/Services/RetailShift.php               -> search: build: V233 build 2026-12-13
  src/Services/SettingsService.php           -> search: build: V232 build 2026-12-13
  src/Services/Sync.php                      -> search: build: V232 build 2026-12-13
  START_RETAIL.bat                           -> search: build: V234 build 2026-12-13

(Files with an older V23x mark did not change since that version; they are in the
zip so V239 is complete.)
NEW FILES (no old copy): START_RETAIL.bat; and if V231 was never installed:
src/Services/RetailCounter.php, src/Services/RetailFiscal.php, approved_ui/retail/pos_print.js

STILL OPEN (from the audit, not changed here)
---------------------------------------------
- 18 screens are still hidden from the menu (not finished / not used):
  stock count, day closing, write-off, old purchasing + GRN, brands, units,
  price management, scale items, batch & expiry, promotions, loyalty, staff,
  multi-branch, expenses, WhatsApp, accounting / cash, user activity log.
- Activate / Renew and Backup & Restore are shared platform screens: they open
  without errors; not tested deeper in this audit.
- Restaurant shift close "There is no active transaction": old bug from V226,
  restaurant code, not touched (as instructed).
- stock_transfer.html shows an old script error; it is not in the menu.
- FBR: tested with a test FBR service. Check on the real FBR service:
  return credit note (invoice type 3) and the Rs 1 POS fee.
