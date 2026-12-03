============================================================
 V220 — RESTAURANT: ITEM SETTING "KITCHEN PRINT (KOT): YES / NO"
 Wabwar Software House                     build 2026-12-03
============================================================

REQUIRES: V219 installed. VERSION must say "V219 build 2026-12-02"
before you start, and "V220 build 2026-12-03" after.

RESTAURANT only. Retail is not touched (router.php only refreshes the
item form file in browsers). The new column menu_items.kot_print is
made by the software itself on first use — no manual database step.

WHAT IS NEW
 - Item form (POS -> New item / Edit item, and Menu Management):
   new field "Kitchen print (KOT)":
     Yes — print on the kitchen slip   (default for every item)
     No  — do not send to kitchen      (raita, salad, cold drink, water)
 - KOT with a "No" item:
     - the item is on the bill as normal (price, totals, stock);
     - no kitchen slip for it and it is not on the kitchen screen; the
       other items print department-wise as before;
     - the item is marked sent (never "pending").
 - KOT with ONLY "No" items: no paper; the POS shows
   "Sent — no kitchen print needed".
 - Each hotel / branch has its own setting; it syncs to the shop PC;
   Copy menu (V217) copies it too.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V220.bat into the project folder, double-click,
  press Y. It deletes ONLY these 8 files:

  VERSION
  RELEASES.json
  src\Services\MenuItemService.php
  src\Services\PosService.php
  src\Services\PageData.php
  public\item_dialog.js
  public\router.php
  approved_ui\restaurant_pos.html


############################################################
 STEP 2 — EXTRACT SaaSVersion_V220.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                                Search for
  ----------------------------------  -------------------------------------
  VERSION                             V220 build 2026-12-03
  RELEASES.json                       "V220 build 2026-12-03", "for": ["RESTAURANT"]
  src\Services\MenuItemService.php    function ensureKotColumn
  src\Services\PosService.php         $noKot
  src\Services\PageData.php           'kot'=>
  public\item_dialog.js               Kitchen print (KOT)
  public\router.php                   item_dialog.js?b=v220
  approved_ui\restaurant_pos.html     no kitchen print needed

  Every file except VERSION, RELEASES.json and router.php also
  carries: V220 build 2026-12-03


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V220 item kitchen print yes/no"
    git push
OFFLINE (restaurant shop PC) — shop PC: GET_UPDATE.bat, then
INSTALL_UPDATE.bat.
Then on the POS press Ctrl+Shift+R. The POS must show
"V220 build 2026-12-03".

HOW TO USE
 POS -> New item (or click an item -> Edit) -> Kitchen print (KOT):
 No -> Save changes.


############################################################
 TESTS
############################################################
 New — 23/23 (API + Chromium AND Firefox):
  - old database without the column: item opens with Yes, POS boot
    makes the column, every item Yes;
  - save No, reads back No, a save without the field keeps No;
  - network kitchen printer: gets Karahi, not the "No" item; kitchen
    ticket only Karahi; "No" item marked sent and on the bill;
  - printer without address (browser slips): slip without the item;
  - only "No" items: "Sent — no kitchen print needed", no slip, no
    kitchen ticket;
  - item form shows the saved value; saving Yes switches it back on;
    no page errors.
 Regression (restaurant): printing 33/33, 12/12, 7/7, 12/12, 25/25,
 duplicate bill 22/22, Copy menu 21/21, sync 55/55.
