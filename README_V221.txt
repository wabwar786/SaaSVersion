============================================================
 V221 — RESTAURANT: SALE POINT AUDIT FIXES
 Wabwar Software House                     build 2026-12-03
============================================================

REQUIRES: V220 installed. VERSION must say "V220 build 2026-12-03"
before you start, and "V221 build 2026-12-03" after.

RESTAURANT only. No retail file is changed. No database step.

WHAT IS FIXED
 1. Keys after a print
    - Before: after a browser print (KOT / bill) the keyboard stayed in
      the hidden print frame; F-keys and Esc did nothing for ~1 minute.
    - Now: focus returns to the POS at once; F1-F12, Esc, Enter, Del,
      + / - work straight after every print.
 2. Menu photos (POS speed)
    - Before: every photo was sent inside the POS start data
      (300 KB photo = ~40 MB for 100 items).
    - Now: photos are resized to max 600 px when uploaded and sent as a
      link; the browser keeps them in its cache (loaded once). Old
      photos already saved are shrunk on the fly. Only JPG / PNG / WEBP /
      GIF are accepted. Same for the QR menu and the customer app menu.
 3. Small screens
    - Top bar and key bar now fit 1024 / 1280 / 1366 screens; no button
      goes off screen (they take a second row when needed).
 4. English text
    - All POS screen text, toasts, QR / tablet messages and server
      messages are now in English.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V221.bat into the project folder, double-click,
  press Y. It deletes ONLY these 9 files:

  VERSION
  RELEASES.json
  public\api.php
  src\Services\MenuItemService.php
  src\Services\PageData.php
  src\Services\PosService.php
  src\Services\OpsService.php
  src\Services\ModuleBridge.php
  approved_ui\restaurant_pos.html


############################################################
 STEP 2 — EXTRACT SaaSVersion_V221.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                                Search for
  ----------------------------------  -------------------------------------
  VERSION                             V221 build 2026-12-03
  RELEASES.json                       "V221 build 2026-12-03", "for": ["RESTAURANT"]
  public\api.php                      case 'menu-image'
  src\Services\MenuItemService.php    function shrinkDataUri
  src\Services\PageData.php           imgOut
  src\Services\PosService.php         tries left
  src\Services\OpsService.php         Make only
  src\Services\ModuleBridge.php       Only a manager or the owner can set a customer discount
  approved_ui\restaurant_pos.html     function backFocus

  Every file also carries: V221 build 2026-12-03


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V221 sale point audit fixes"
    git push
OFFLINE (restaurant shop PC) — shop PC: GET_UPDATE.bat, then
INSTALL_UPDATE.bat.
Then on the POS press Ctrl+Shift+R. The POS must show
"V221 build 2026-12-03".


############################################################
 TESTS
############################################################
 New — 24/24 (API + Chromium AND Firefox):
  - big photo upload is shrunk on save; SVG refused; old SVG in the
    database not served;
  - POS start has no photo data, only links; photo link: 200, image,
    max 600 px, 1-year cache, 304 on repeat; bad id 404; web link
    redirects; QR menu and app menu send links;
  - 1024 / 1366 / 1920: no top bar or key bar button off screen, search
    box does not run under the buttons;
  - after a KOT print: focus back on the POS, F4 opens, Esc closes,
    F3 opens (Chromium);
  - no Roman Urdu on the POS screen or in POS / server messages.
 Regression (restaurant): printing 33/33, 12/12, 7/7, 12/12,
 duplicate bill 20/22 + item KOT 23/23 (only old build-number checks
 differ), Copy menu 21/21.
