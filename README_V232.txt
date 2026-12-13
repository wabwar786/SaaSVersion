SaaSVersion V232 build 2026-12-13  (RETAIL only - restaurant not touched)
=====================================================================
V232 is CUMULATIVE: it already contains all of V231 (Sale Counter).
If V231 is not installed yet, install only V232.

INSTALL ORDER
-------------
1. Close the browser on all counters (shop PCs).
2. Take a database backup (as usual).
3. Copy DELETE_OLD_FILES_V232.bat into your SaaSVersion folder and double-click it
   - on the shop/server PC (local install), AND
   - in your project folder on your local PC (the one you push to GitHub/Railway).
4. Extract SaaSVersion_V232.zip into the same SaaSVersion folder.
5. Railway: on your local PC CMD, inside the project folder:
      git add -A
      git commit -m "V232 retail audit"
      git push
   Railway deploys by itself (Railway dashboard -> Deployments shows it).
6. First start: the server adds new columns/indexes by itself (one time,
   can take 10-60 seconds on a big database). No manual SQL needed.
7. Open any retail screen: the footer/version shows "V232 build 2026-12-13".

WHAT V232 FIXES (audit of the whole retail module)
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

TESTS RUN (all on a copy of the real database structure, 60,000+ items)
----------------------------------------------------------------------
- POS bills: cash, card, credit/khata, split, discount (with/without PIN),
  +barcode qty, F3 qty change, box/pack units, F11 void, F12 return (rate paid),
  return of an old bill, tax types T/R(MRP)/E/X, FBR on/off/down/bad answer,
  held bills, reprint, network drop + F5 again ........ 74 + 37 + 19 checks passed
- 6 counters selling at the same time: 180 bills, 0 errors, avg 75 ms
- Screens (browser test): POS, My Account, Sales, Returns, Khata, Closing,
  Settings, Tax, Products, Dashboard ................. 62 + 11 + 23 passed
- Reports: 35 passed. Sync shop PC <-> cloud: 17 passed. PIN lock: 3 passed.
- Restaurant smoke test: 8/8 screens open with no error (not changed).

FILES IN THIS ZIP (delete the old copy first - DELETE_OLD_FILES_V232.bat does it)
Search string in every file:  build: V232 build 2026-12-13
  VERSION          -> contains: V232 build 2026-12-13
  RELEASES.json    -> contains: "V232"
  approved_ui/retail/closing.html            -> search: build: V232 build 2026-12-13
  approved_ui/retail/counters.html           -> search: build: V232 build 2026-12-13
  approved_ui/retail/khata.html              -> search: build: V232 build 2026-12-13
  approved_ui/retail/module_config.js        -> search: build: V232 build 2026-12-13
  approved_ui/retail/pos.html                -> search: build: V232 build 2026-12-13
  approved_ui/retail/pos_print.js            -> search: build: V232 build 2026-12-13
  approved_ui/retail/products.html           -> search: build: V232 build 2026-12-13
  approved_ui/retail/returns.html            -> search: build: V232 build 2026-12-13
  approved_ui/retail/sales.html              -> search: build: V232 build 2026-12-13
  approved_ui/retail/settings.html           -> search: build: V232 build 2026-12-13
  approved_ui/retail/shell.js                -> search: build: V232 build 2026-12-13
  approved_ui/retail/shift.html              -> search: build: V232 build 2026-12-13
  approved_ui/retail/tax.html                -> search: build: V232 build 2026-12-13
  public/api.php                             -> search: build: V232 build 2026-12-13
  public/router.php                          -> search: build: V232 build 2026-12-13
  src/Services/RetailCatalog.php             -> search: build: V232 build 2026-12-13
  src/Services/RetailCounter.php             -> search: build: V232 build 2026-12-13
  src/Services/RetailDashboard.php           -> search: build: V232 build 2026-12-13
  src/Services/RetailDocs.php                -> search: build: V232 build 2026-12-13
  src/Services/RetailFiscal.php              -> search: build: V232 build 2026-12-13
  src/Services/RetailItems.php               -> search: build: V232 build 2026-12-13
  src/Services/RetailOrders.php              -> search: build: V232 build 2026-12-13
  src/Services/RetailPos.php                 -> search: build: V232 build 2026-12-13
  src/Services/RetailReportService.php       -> search: build: V232 build 2026-12-13
  src/Services/RetailShift.php               -> search: build: V232 build 2026-12-13
  src/Services/SettingsService.php           -> search: build: V232 build 2026-12-13
  src/Services/Sync.php                      -> search: build: V232 build 2026-12-13

NEW FILES (no old copy): src/Services/RetailCounter.php, src/Services/RetailFiscal.php,
approved_ui/retail/pos_print.js  (only new if V231 was not installed)

KNOWN / NOT CHANGED
-------------------
- Restaurant shift close "There is no active transaction": old bug from V226,
  restaurant code, not touched here (as instructed).
- stock_transfer.html shows an old script error; it is not in the menu.
- FBR: tested with a test FBR service. Check on the real FBR service:
  return credit note (invoice type 3) and the Rs 1 POS fee.
