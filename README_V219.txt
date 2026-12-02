============================================================
 V219 — RESTAURANT: DUPLICATE BILL PRINTS LIKE CLOSE BILL
 Wabwar Software House                     build 2026-12-02
============================================================

REQUIRES: V218 installed. VERSION must say "V218 build 2026-11-30"
before you start, and "V219 build 2026-12-02" after.

RESTAURANT only. Retail is not touched. No database change.

WHY THE DUPLICATE WAS ON LONG PAPER (audit)
 - Close bill prints straight to the bill printer, or through the
   browser with page length "auto" -> paper = bill length.
 - Duplicate (F6) opened a PDF in a new browser tab. The PDF itself
   was the right size (tested: 80 x 120 mm), but the browser's PDF
   viewer prints on the printer DRIVER's page size (thermal driver
   ~279 mm) -> every duplicate fed a full long page, and Ctrl+P was
   needed.

WHAT IS NEW
 - F6 Duplicate Bill -> Reprint now uses exactly the Close bill
   procedure:
     - bill printer set in Printers / Devices -> prints straight to
       it, no window, paper ends with the bill and is cut once;
     - no bill printer -> browser print with auto length (same as
       Close bill).
 - The real items, discount, service, tax, delivery, payment and FBR
   number of that bill are printed, with *** DUPLICATE COPY ***.
 - No PDF tab any more.
 - Every reprint is still written to the Audit log (BILL_REPRINT).
 - Same guard as before: a cashier reprints only his own bills, a
   manager all; only bills of this branch; only closed bills.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V219.bat into the project folder, double-click,
  press Y. It deletes ONLY these 4 files:

  VERSION
  RELEASES.json
  public\api.php
  approved_ui\restaurant_pos.html


############################################################
 STEP 2 — EXTRACT SaaSVersion_V219.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                               Search for
  ---------------------------------  -------------------------------------
  VERSION                            V219 build 2026-12-02
  RELEASES.json                      "V219 build 2026-12-02", "for": ["RESTAURANT"]
  public\api.php                     case 'pos-bill-copy'
  approved_ui\restaurant_pos.html    V219 build 2026-12-02


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V219 duplicate bill prints like close bill"
    git push
OFFLINE (restaurant shop PC) — shop PC: GET_UPDATE.bat, then
INSTALL_UPDATE.bat.
Then on the POS press Ctrl+Shift+R. The POS must show
"V219 build 2026-12-02".


############################################################
 TESTS
############################################################
 New — 22/22 (Chromium AND Firefox):
  - server gives the closed bill's real items and totals; lines add
    up to the subtotal; reprint goes to the Audit log; unknown bill
    refused;
  - no bill printer: no PDF tab, printed in the bill frame with
    *** DUPLICATE COPY *** and the items, page length auto;
  - bill printer set: sent straight to the printer (ESC/POS), cut
    once right after the bill, nothing in the browser, toast
    "Bill printed on <printer>", no page errors.
 Regression (restaurant printing): 33/33, 12/12, 7/7, 12/12, 25/25.
