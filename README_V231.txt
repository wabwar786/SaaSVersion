SaaSVersion V231 build 2026-12-13  (RETAIL only - restaurant not touched)
=====================================================================

WHAT IS NEW - Sale Counter
--------------------------
1. Opening & Closing Shift = "My Account", for CASHIERS only (role Cashier).
   Owner / manager: menu item hidden; they see every account in Shift Closing History.
2. Each cashier opens his OWN account on a counter, sells only on it, closes only it.
   Nothing from another account is merged (bills, returns, voids, khata cash).
   One open account per cashier, one per counter. No account opens by itself.
3. Bill numbers start at 0001 in every account. Full number (never repeated):
   C1-261213-1/0001  = Counter C1, 13-Dec-26, 1st account of the day, bill 1.
4. Counters have a code (C1, C2...) and are fixed to their PC on first use.
   Counter Management -> "Free PC" when the PC is changed.
5. POS: old sale-point fields (QTY / RS / IH / TAX % / T.RS / DISC %, item code,
   tax rate, tax Rs, status), F1 New/Hold, F2 Duplicate, F3 qty edit (arrows, Enter
   back to scan), F4 Customer, F5 Close bill, F6 Pay type, F7 Discount (Shift+F7 bill),
   F8 Temp print, F9 Held bills, F10 Price check, F11 VOID item (scan), F12 RETURN item
   (scan), Ctrl+F11 void whole bill, Ctrl+W retail/wholesale, +code = qty first, 15*code.
6. A closed bill can never be edited (Duplicate = reprint only).
7. Settings -> POS Security: Discount / Void / Return passwords (owner / manager).
   Settings -> Logo + receipt (STRN added). Logo prints on top of every bill.
8. Tax per item (Item Creation -> Tax (FBR)): T standard, R 3rd Schedule (18% of MRP,
   even after discount), E exempt, X other. Department default (Departments page).
9. FBR for retail (shop PC only, same service as the restaurant): sale invoice +
   credit note for returns, QR, POS fee option, PENDING + Retry. Tax / Digital
   Invoice page in the menu again.
10. Customer returns from the back office are closed - returns only at the POS (F12).

BEFORE YOU START - give your cashiers the "Cashier" role (Users & Access).
Owner / manager users cannot sell any more (by your rule).

INSTALL ORDER: V227 -> V228 -> V229 -> V230 -> V231

STEPS
-----
1. On YOUR PC (local CMD), in the SaaSVersion project folder: run DELETE_OLD_FILES_V231.bat
2. Extract SaaSVersion_V231.zip into the same folder (choose Replace).
3. Railway (online): push / deploy the project as you always do (GitHub -> Railway).
4. Shop / Server PC (offline): run DELETE_OLD_FILES_V231.bat in the shop's SaaSVersion
   folder, extract the zip, then run START_OFFLINE.bat again.
   First start after the update adds the new columns/indexes by itself. On a very big
   database (lakhs of bill lines) the first minute can be slow once; nothing to run by hand.
5. Each cashier opens Opening & Closing Shift once on HIS counter PC (fixes the counter to that PC).

OLD FILES TO DELETE FIRST (DELETE_OLD_FILES_V231.bat does it)
--------------------------------------------------------------
  RELEASES.json
  VERSION
  approved_ui/retail/closing.html
  approved_ui/retail/counters.html
  approved_ui/retail/khata.html
  approved_ui/retail/module_config.js
  approved_ui/retail/pos.html
  approved_ui/retail/products.html
  approved_ui/retail/returns.html
  approved_ui/retail/sales.html
  approved_ui/retail/settings.html
  approved_ui/retail/shell.js
  approved_ui/retail/shift.html
  approved_ui/retail/tax.html
  public/api.php
  public/router.php
  src/Services/RetailCatalog.php
  src/Services/RetailDashboard.php
  src/Services/RetailDocs.php
  src/Services/RetailItems.php
  src/Services/RetailOrders.php
  src/Services/RetailPos.php
  src/Services/RetailReportService.php
  src/Services/RetailShift.php
  src/Services/SettingsService.php
  src/Services/Sync.php

NEW FILES (nothing to delete)
-----------------------------
  approved_ui/retail/pos_print.js
  src/Services/RetailCounter.php
  src/Services/RetailFiscal.php

CHECK AFTER EXTRACT - open the file, search this text (Ctrl+F):
---------------------------------------------------------------
  RELEASES.json                                   "build": "V231 build 2026-12-13"
  VERSION                                         V231 build 2026-12-13
  approved_ui/retail/closing.html                 build: V231 build 2026-12-13
  approved_ui/retail/counters.html                build: V231 build 2026-12-13
  approved_ui/retail/khata.html                   build: V231 build 2026-12-13
  approved_ui/retail/module_config.js             build: V231 build 2026-12-13
  approved_ui/retail/pos.html                     build: V231 build 2026-12-13
  approved_ui/retail/pos_print.js                 build: V231 build 2026-12-13
  approved_ui/retail/products.html                build: V231 build 2026-12-13
  approved_ui/retail/returns.html                 build: V231 build 2026-12-13
  approved_ui/retail/sales.html                   build: V231 build 2026-12-13
  approved_ui/retail/settings.html                build: V231 build 2026-12-13
  approved_ui/retail/shell.js                     build: V231 build 2026-12-13
  approved_ui/retail/shift.html                   build: V231 build 2026-12-13
  approved_ui/retail/tax.html                     build: V231 build 2026-12-13
  public/api.php                                  build: V231 build 2026-12-13
  public/router.php                               build: V231 build 2026-12-13
  src/Services/RetailCatalog.php                  build: V231 build 2026-12-13
  src/Services/RetailCounter.php                  build: V231 build 2026-12-13
  src/Services/RetailDashboard.php                build: V231 build 2026-12-13
  src/Services/RetailDocs.php                     build: V231 build 2026-12-13
  src/Services/RetailFiscal.php                   build: V231 build 2026-12-13
  src/Services/RetailItems.php                    build: V231 build 2026-12-13
  src/Services/RetailOrders.php                   build: V231 build 2026-12-13
  src/Services/RetailPos.php                      build: V231 build 2026-12-13
  src/Services/RetailReportService.php            build: V231 build 2026-12-13
  src/Services/RetailShift.php                    build: V231 build 2026-12-13
  src/Services/SettingsService.php                build: V231 build 2026-12-13
  src/Services/Sync.php                           build: V231 build 2026-12-13

TESTS (all run, all passed)
---------------------------
  V231 accounts / bills / no-merge / PIN / tax / void / return / khata / closing : 74/74
  V231 FBR (shop PC, mock FBR service)                                         : 19/19
  V231 screens in the browser (keyboard flows)                                 : 62/62
  6 cashiers on 6 counters at once, 180 bills: every account 0001-0030, no error,
    average 60 ms, slowest 116 ms
  Older tests V228 27/27, V229 32/32, V230 23/23; restaurant screens 8/8
