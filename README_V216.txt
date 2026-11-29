============================================================
 V216 — RESTAURANT: KOT ALWAYS ONE SLIP PER DEPARTMENT
 Wabwar Software House                     build 2026-11-29
============================================================

REQUIRES: V215 installed. VERSION must say "V215 build 2026-11-29"
before you start, and "V216 build 2026-11-29" after.

RESTAURANT only. Retail is not touched. No database change.

WHY
 In V215 the KOT was split only when NO printer was saved. When one
 kitchen printer was saved (with or without an IP) and all categories
 went to it, every item still came on ONE slip.

WHAT IS NEW
 - The KOT is now split by department (menu category) in every case,
   even when several departments share one printer.
 - Each slip shows the department name on top, then order type and
   table, NEW / RUNNING, bill no. and KOT no., waiter and time, and
   only that department's items.
 - Network / USB printer (shop PC): all slips go in one send, with a
   paper cut after each department.
 - Browser printing (Chrome, Edge, Firefox): each department is on its
   own page, with a "- - - ✂ - - -" cut line and a gap between slips,
   so the slips can be torn apart even if the printer does not cut.
 - The thermal printer cuts after each page only if its Windows driver
   is set to cut at the end of each page (Printer properties ->
   Preferences / Device settings -> "Cut: each page"). Otherwise use
   the cut line.
 - Kitchen "retry" and tablet orders print the same department slips.
 - No print window: use OPEN_POS_DIRECT_PRINT.bat from V215 (opens
   Edge / Chrome). Firefox always shows its print window; it has no
   switch for this.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V216.bat into the project folder, double-click,
  press Y. It deletes ONLY these 4 files:

  VERSION
  RELEASES.json
  src\Services\PrinterService.php
  approved_ui\restaurant_pos.html


############################################################
 STEP 2 — EXTRACT SaaSVersion_V216.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                               Search for
  ---------------------------------  -------------------------------------
  VERSION                            V216 build 2026-11-29
  RELEASES.json                      "V216 build 2026-11-29", "for": ["RESTAURANT"]
  src\Services\PrinterService.php    public static function kotSlips
  approved_ui\restaurant_pos.html    function kotPages

  Every file also carries: V216 build 2026-11-29


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V216 restaurant KOT one slip per department"
    git push
OFFLINE (restaurant shop PC) — shop PC: GET_UPDATE.bat, then
INSTALL_UPDATE.bat.
After deploy press Ctrl+F5 once (Firefox: Ctrl+Shift+R). The POS
must show "POS V216 build 2026-11-29" at the top right; if it shows
an older build, the browser is still using the old page.


############################################################
 TESTS
############################################################
 New — 12/12, in Chromium AND Firefox:
  - one shared printer without an IP, 2 departments: 2 slips, page
    break + cut line, each slip only its own items;
  - the same printer with an IP: 2 department slips with 2 paper cuts
    in one send, nothing printed by the browser; no page errors.
 Printing tests again:
  - V214 API 33/33 and screens 12/12;
  - V215 screens 7/7;
  - kitchen-print tests (V205) 25/25.
 Restaurant regression (all pass):
  - accounts & closing 26/26, isolation 9/9, removed item 17/17,
    V199–V204 all pass, login 15/15, permissions 3/3, POS screen
    13/13, tablet 6/6.
 Not fully clean:
  - V205 screens 4/5: the failing line expects build V208 on screen.
  - Sync test 54/55: the failing line (A11) is a bill-number clash in
    the test data. The cloud test bill got a number the shop-PC copy
    already had ("duplicate key"). It is not a printing fault.
