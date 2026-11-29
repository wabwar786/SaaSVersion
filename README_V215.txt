============================================================
 V215 — RESTAURANT: KOT SPLIT WITHOUT PRINTERS + NO PRINT WINDOW
 Wabwar Software House                     build 2026-11-29
============================================================

REQUIRES: V214 installed. VERSION must say "V214 build 2026-11-29"
before you start, and "V215 build 2026-11-29" after.

RESTAURANT only. Retail is not touched. No database change.

WHAT IS NEW

 1. KOT split by department even with NO printer set
    - The KOT button makes one slip per department (menu category).
    - Each slip has the department name on top, plus order type and
      table, NEW / RUNNING, bill no. and time, and only that
      department's items.
    - Each slip is on its own page, so the thermal printer cuts
      after every slip. Give each slip to its department.
    - A bill with one department gives one slip, with the department
      name on it.
    - A printer saved without an IP address or USB name now prints
      its slip through the counter instead of failing.

 2. No Ctrl+P print window — OPEN_POS_DIRECT_PRINT.bat (new)
    - A web page cannot skip the browser's print window by itself.
      This launcher opens the POS in Edge (or Chrome) with
      "--kiosk-printing", in its own window and profile. Every print
      (KOT and bill) goes straight to the WINDOWS DEFAULT PRINTER,
      with no print window.
    - Use it on the restaurant shop PC:
        a) START_OFFLINE.bat, as usual.
        b) Double-click OPEN_POS_DIRECT_PRINT.bat (you can make a
           desktop shortcut of it).
        c) First time only: log in once in that window.
    - The default printer is set in Windows: Settings > Bluetooth &
      devices > Printers & scanners, then "Set as default".
    - If kitchen and bill printers are set in Printers / Devices
      (V214), those go straight to their own printers as before; the
      launcher only matters for prints the browser makes.
    - NOTE: the launcher was not run on a real Windows PC here (the
      test PC is Linux). Please check it once on the shop PC.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V215.bat into the project folder, double-click,
  press Y. It deletes ONLY these 4 files:

  VERSION
  RELEASES.json
  src\Services\PrinterService.php
  approved_ui\restaurant_pos.html

  New files (nothing to delete):
  OPEN_POS_DIRECT_PRINT.bat
  tools\open_pos_direct_print.ps1


############################################################
 STEP 2 — EXTRACT SaaSVersion_V215.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                               Search for
  ---------------------------------  -------------------------------------
  VERSION                            V215 build 2026-11-29
  RELEASES.json                      "V215 build 2026-11-29", "for": ["RESTAURANT"]
  src\Services\PrinterService.php    'jobs' =>
  approved_ui\restaurant_pos.html    function printKotByDept
  OPEN_POS_DIRECT_PRINT.bat          open_pos_direct_print.ps1
  tools\open_pos_direct_print.ps1    --kiosk-printing

  Every file also carries: V215 build 2026-11-29


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V215 restaurant KOT split + direct print launcher"
    git push
OFFLINE (restaurant shop PC) — shop PC: GET_UPDATE.bat, then
INSTALL_UPDATE.bat. Then use OPEN_POS_DIRECT_PRINT.bat (shop PC
project folder) to open the POS.
After deploy press Ctrl+F5 once. The POS shows "POS V215 build
2026-11-29" at the top right.


############################################################
 TESTS
############################################################
 New — screens 7/7:
  - with no printer: 3 items from 2 departments give 2 slips (page
    break between), each with its department name and only its
    items; the message shows "2 slips";
  - one department gives one slip with its name;
  - a printer without an address: its slip is printed by the counter;
  - the launcher files are there; no page errors.
 V214 tests again: API 33/33, screens 12/12. If the kitchen-poll has
  already printed the slips, the counter does not print them a second
  time.
 Restaurant regression: removed item 17/17, V205 25/25, POS screen
  13/13, tablet 6/6, business isolation 9/9.
