============================================================
 V214 — RESTAURANT: DEPARTMENT-WISE KOT + DIRECT PRINTING
 Wabwar Software House                     build 2026-11-29
============================================================

REQUIRES: V213 installed. VERSION must say "V213 build 2026-11-25"
before you start, and "V214 build 2026-11-29" after.

RESTAURANT only. The retail screens are not changed. Three shared
files carry only restaurant changes:
  - public\api.php: new restaurant print actions; the KOT action
    gets one extra step that only runs when the POS asks for it.
  - src\Services\ModuleBridge.php: when saving a printer, a printer
    with only a USB name (no IP) is saved as a Windows printer.
  - src\Services\PosService.php: a category with no printer goes to
    the Default kitchen printer.
No database change. The settings are stored in the existing branch
settings, which shop PCs already sync.

WHAT IS NEW

 1. KOT button (POS)
    - One bill with items from 3 departments gives 3 SEPARATE slips,
      each on its own department printer, straight away. No browser
      preview opens.
    - Each slip shows the department name, order type and table,
      NEW ORDER / RUNNING ORDER, bill no., KOT no., waiter and time,
      and big qty x item lines with notes.
    - Items added later go only to their own department, marked
      RUNNING ORDER.
    - The message at the bottom shows which printers printed, e.g.
      "KOT: BBQ ✓ · Kitchen ✓".
    - A printer that is off gets a ✗. The other printers still print.
      The red "Kitchen print failed" button prints that slip again
      once the printer is back.

 2. Printers / Devices (Settings)
    - Add a printer by its IP address (network) OR by the Windows
      share name of a USB printer, and choose the paper width
      (80 / 58 mm).
    - "Kitchen printing by department": the printer for each menu
      category (one department = all its categories on one printer).
    - "Bill printing" (new):
        Bill (close bill) printer
        Pre-bill printer (or the same as the bill printer)
        Default kitchen printer (for categories with no printer)
        Bill copies (1–3)
      Each one has a "Test" button.

 3. Bill and pre-bill (POS)
    - Complete Payment prints the bill straight on the bill printer.
    - "Print Bill" in the payment box (the old "Preview / Print")
      prints the unpaid pre-bill straight on the pre-bill printer.
    - The bill has the same content as before: business name,
      address, PH / NTN, invoice no., items, totals, PAYABLE, paid
      by, FBR no. + QR code, footer.
    - The WhatsApp button stays.
    - If no bill printer is set, or the printer does not answer, the
      bill is printed by the browser as before. A bill is never lost.

 WHERE DIRECT PRINTING WORKS
   Printing without a preview works when the POS runs on the SHOP PC
   server (offline / local server). Only that PC can reach the
   printers on the shop network.
   On the cloud (internet) the browser print window opens as before.
   To skip it there, open Chrome with --kiosk-printing: it prints on
   the Windows default printer.
   Network printers: ESC/POS on port 9100 (normal thermal printers).
   USB printers: share the printer in Windows (Printer properties ->
   Sharing -> Share this printer, e.g. "Kitchen1") and type that share
   name in the printer form.
   NOTE: USB / Windows printing was tested only for the command it
   builds. Please do one "Test" print on the shop PC before service.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V214.bat into the project folder, double-click,
  press Y. It deletes ONLY these 9 files:

  VERSION
  RELEASES.json
  src\Services\PrinterService.php
  src\Services\PosService.php
  src\Services\ModuleBridge.php
  public\api.php
  public\module_config.js
  approved_ui\printer_devices.html
  approved_ui\restaurant_pos.html


############################################################
 STEP 2 — EXTRACT SaaSVersion_V214.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                                 Search for
  -----------------------------------  ------------------------------------
  VERSION                              V214 build 2026-11-29
  RELEASES.json                        "V214 build 2026-11-29", "for": ["RESTAURANT"]
  src\Services\PrinterService.php      public static function kotPrint
  src\Services\PosService.php          Default kitchen printer
  src\Services\ModuleBridge.php        'WINDOWS'
  public\api.php                       case 'print-direct'
  public\module_config.js              USB printer — Windows share name
  approved_ui\printer_devices.html     Bill printing
  approved_ui\restaurant_pos.html      function printBill

  Every file also carries: V214 build 2026-11-29


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V214 restaurant department KOT + direct printing"
    git push
OFFLINE (restaurant shop PC) — shop PC: GET_UPDATE.bat, then
INSTALL_UPDATE.bat. Direct printing needs this step.
After deploy press Ctrl+F5 once. The POS shows "POS V214 build
2026-11-29" at the top right.

SET IT UP (shop PC, Settings -> Printers / Devices):
  1. Add each printer (IP address, or USB share name).
  2. Kitchen printing by department: choose the printer for each menu
     category.
  3. Bill printing: choose the bill printer (and the pre-bill /
     default kitchen printer if needed). Press "Test" on each.


############################################################
 TESTS
############################################################
 Fake ESC/POS printers were used on the test PC.
 New — API 33/33:
  - printers saved by IP or USB name; a printer with neither is
    refused; department routes and print settings saved;
  - unknown printer refused; cashier cannot change settings; Test
    button prints;
  - KOT with 4 items from 3 departments: 3 slips, each only its own
    items, with header (department, table, NEW ORDER, bill no., KOT
    no.); ESC/POS cut sent; jobs marked printed, so nothing prints
    twice;
  - an added item goes only to its department as RUNNING ORDER;
  - a category with no printer goes to the Default kitchen printer;
  - a printer off: the others still print, the failed one is
    reported, then prints on retry;
  - the old KOT flow still works;
  - bill: 2 copies, QR command, logged; pre-bill uses the bill
    printer, then its own printer once set;
  - no bill printer -> browser print; USB printer on a non-Windows
    server -> clear message and browser print;
  - GET and no-CSRF refused; 58 mm lines wrap at 32 characters;
  - on the cloud, direct printing is off.
 New — screens 12/12:
  - Printers page panels, saving and Test;
  - POS KOT button: Kitchen and BBQ slips separately, no preview,
    toast lists the printers;
  - "Print Bill" pre-bill and close bill printed directly, no
    preview;
  - with no bill printer: browser print as before; no page errors.
 Regression (all pass):
  - Restaurant: sync 55/55, accounts & closing 26/26, isolation 9/9,
    login 15/15, removed item 17/17, V199–V205 all pass, permissions
    3/3, POS screen 13/13, tablet 6/6, owner app 22/22.
  - The only fail is the V205 screens test at 4/5: that line expects
    build V208 on screen and now reads V214.
  - Retail: aud 113/113, screens 149/149.
