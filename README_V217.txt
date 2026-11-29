============================================================
 V217 — SUPER ADMIN: COPY MENU FROM ONE HOTEL TO ANOTHER
 Wabwar Software House                     build 2026-11-29
============================================================

REQUIRES: V216 installed. VERSION must say "V216 build 2026-11-29"
before you start, and "V217 build 2026-11-29" after.

RESTAURANT only. Retail is not touched. No database change.

WHAT IS NEW
 - Super Admin -> All Businesses: every restaurant row has a new
   "Copy menu" button. Retail rows do not have it.
 - The dialog has:
     Copy from hotel  : any restaurant, with its item count
     Into branch      : shown only if this hotel has more than one branch
     Copy item pictures (ticked by default)
     Preview          : "3 new categories, 5 items, 2 sizes will be copied"
     Copy             : asks for confirmation, then copies
 - Copied: categories (with sub-categories), items, rates, codes,
   descriptions, POS / online on-off, active on-off, sort order,
   sizes (variants) and, if ticked, pictures.
 - Not copied: recipes / stock links and department printers. Each
   hotel has its own stock and printers, so set these in the new hotel.
 - Safe:
     - The source hotel is only read, never changed.
     - A category with the same name in the new hotel is reused.
     - An item with the same name in the new hotel is skipped: it is
       not created twice and the existing item is not changed.
     - If an item code is already used in the new hotel, the copied
       item gets no code.
     - All in one go: either everything is copied or nothing.
     - Running it again copies nothing new.
     - Every copy is written to the Audit Log (action MENU_COPY).
 - The shop PC of the new hotel receives the menu by the normal sync.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V217.bat into the project folder, double-click,
  press Y. It deletes ONLY these 4 files:

  VERSION
  RELEASES.json
  public\api.php
  approved_ui\super_admin.html

  src\Services\MenuCopy.php is a new file; nothing to delete for it.


############################################################
 STEP 2 — EXTRACT SaaSVersion_V217.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                               Search for
  ---------------------------------  -------------------------------------
  VERSION                            V217 build 2026-11-29
  RELEASES.json                      "V217 build 2026-11-29", "for": ["RESTAURANT"]
  src\Services\MenuCopy.php          final class MenuCopy
  public\api.php                     case 'sa-menu-copy-run'
  approved_ui\super_admin.html       async function bizMenuCopy

  Every file except api.php also carries: V217 build 2026-11-29
  (api.php carries "V217 — aik hotel ka menu").


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V217 super admin copy menu"
    git push
OFFLINE (restaurant shop PC) — shop PC: GET_UPDATE.bat, then
INSTALL_UPDATE.bat.
After deploy open the Platform Console and press Ctrl+F5 once. The
top right must show "V217".


############################################################
 HOW TO USE
############################################################
 1. Create the new hotel as usual (Create Business).
 2. All Businesses -> new hotel's row -> "Copy menu".
 3. Choose the hotel to copy from, check the preview, press Copy.
 4. In the new hotel set rates if different, department printers
    and recipes.


############################################################
 TESTS
############################################################
 New, API — 21/21:
  - only restaurants are listed, with item counts;
  - the preview writes nothing and matches the copy;
  - rates, codes, pictures, descriptions, sizes and sub-categories
    copied; inactive stays inactive; deleted items not copied;
  - same-name category reused, same-name item skipped, used code
    left empty, the new hotel's own item not changed;
  - the source hotel is byte-for-byte unchanged;
  - no recipe / stock link on copied items;
  - a second copy adds nothing; pictures off copies no pictures;
  - same hotel, retail hotel and non-super-admin are refused;
  - audit line written;
  - shop PC: after sync the copied items and sizes are on the shop
    PC and show on its POS.
 New, screens — 6/6 in Chromium AND Firefox: button only on
  restaurants, Copy disabled until a hotel is chosen, preview, copy
  done, no page errors.
 Regression:
  - restaurant printing V214 33/33, V216 screens 12/12, V205 25/25;
  - retail audit 113/113.
