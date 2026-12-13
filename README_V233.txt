SaaSVersion V233 build 2026-12-13  (RETAIL only - restaurant not touched)
=====================================================================
V233 is CUMULATIVE: it contains V231 (Sale Counter) + V232 (audit fixes) + V233.
Install only V233, whatever version you have now.

INSTALL ORDER
-------------
1. Close the browser on all counters (shop PCs).
2. Take a database backup (as usual).
3. Copy DELETE_OLD_FILES_V233.bat into your SaaSVersion folder and double-click it
   - on the shop/server PC (local install), AND
   - in your project folder on your local PC (the one you push to GitHub/Railway).
4. Extract SaaSVersion_V233.zip into the same SaaSVersion folder.
5. Railway: on your local PC CMD, inside the project folder:
      git add -A
      git commit -m "V233 retail - super admin can use sale point"
      git push
   Railway deploys by itself (Railway dashboard -> Deployments shows it).
6. First start: the server adds the new column (cashier_shifts.sa_by) and any
   V231/V232 columns by itself. No manual SQL.
7. Open any retail screen: version shows "V233 build 2026-12-13".

WHAT IS NEW IN V233 - Super Admin can use the whole retail software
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

TESTS RUN (V233)
----------------
- Super Admin mode: 19/19 (Login as, open account, real POS screen bill with void,
  return, discount, stock checked, "(SA)" on bill and account, void log approver,
  edit refused, 10 screens no error, close account, real cashier unchanged,
  Exit ends the mode, My Account shows only own accounts)
- Sale point all bill types: 74 + 37 passed; FBR: 19; screens: 62 + 11 + 23 + 27 + 32
- 6 counters together: 180 bills, 0 errors. Reports: 35. PIN lock: 3.
- Restaurant smoke test: 8/8 screens open with no error (not changed).

FILES IN THIS ZIP (delete the old copy first - DELETE_OLD_FILES_V233.bat does it)
  VERSION          -> contains: V233 build 2026-12-13
  RELEASES.json    -> contains: "V233 build 2026-12-13"
  approved_ui/retail/closing.html            -> search: build: V232 build 2026-12-13
  approved_ui/retail/counters.html           -> search: build: V232 build 2026-12-13
  approved_ui/retail/khata.html              -> search: build: V232 build 2026-12-13
  approved_ui/retail/module_config.js        -> search: build: V232 build 2026-12-13
  approved_ui/retail/pos.html                -> search: build: V233 build 2026-12-13
  approved_ui/retail/pos_print.js            -> search: build: V232 build 2026-12-13
  approved_ui/retail/products.html           -> search: build: V232 build 2026-12-13
  approved_ui/retail/returns.html            -> search: build: V232 build 2026-12-13
  approved_ui/retail/sales.html              -> search: build: V232 build 2026-12-13
  approved_ui/retail/settings.html           -> search: build: V232 build 2026-12-13
  approved_ui/retail/shell.js                -> search: build: V232 build 2026-12-13
  approved_ui/retail/shift.html              -> search: build: V233 build 2026-12-13
  approved_ui/retail/tax.html                -> search: build: V232 build 2026-12-13
  public/api.php                             -> search: build: V233 build 2026-12-13
  public/router.php                          -> search: build: V232 build 2026-12-13
  src/Services/RetailCatalog.php             -> search: build: V232 build 2026-12-13
  src/Services/RetailCounter.php             -> search: build: V233 build 2026-12-13
  src/Services/RetailDashboard.php           -> search: build: V232 build 2026-12-13
  src/Services/RetailDocs.php                -> search: build: V232 build 2026-12-13
  src/Services/RetailFiscal.php              -> search: build: V232 build 2026-12-13
  src/Services/RetailItems.php               -> search: build: V232 build 2026-12-13
  src/Services/RetailOrders.php              -> search: build: V232 build 2026-12-13
  src/Services/RetailPos.php                 -> search: build: V233 build 2026-12-13
  src/Services/RetailReportService.php       -> search: build: V232 build 2026-12-13
  src/Services/RetailShift.php               -> search: build: V233 build 2026-12-13
  src/Services/SettingsService.php           -> search: build: V232 build 2026-12-13
  src/Services/Sync.php                      -> search: build: V232 build 2026-12-13

(Files marked V232 did not change in V233; they are in the zip so V233 is complete.)
NEW FILES if V231 was never installed: src/Services/RetailCounter.php,
src/Services/RetailFiscal.php, approved_ui/retail/pos_print.js

KNOWN / NOT CHANGED
-------------------
- Restaurant shift close "There is no active transaction": old bug from V226,
  restaurant code, not touched (as instructed).
- stock_transfer.html shows an old script error; it is not in the menu.
- FBR: tested with a test FBR service. Check on the real FBR service:
  return credit note (invoice type 3) and the Rs 1 POS fee.
