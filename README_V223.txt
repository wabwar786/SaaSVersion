============================================================
 V223 — SUPER ADMIN: NEW "ALL BUSINESSES" SCREEN (option B)
 Wabwar Software House                     build 2026-12-08
============================================================

REQUIRES: V222 installed. VERSION must say "V222 build 2026-12-08"
before you start, and "V223 build 2026-12-08" after.

Super Admin panel only (cloud). Restaurant and retail screens are not
touched. No database step.

WHAT IS NEW (Super Admin -> All Businesses)
 - Top bar: search (name, owner email, slug, phone), status filter
   (All / Needs attention / Active / Expiring / Expired / Suspended),
   type filter (Restaurant / Retail), count, Refresh, + Create business.
 - Left: one line per business — logo letters, type, branches, plan,
   unpaid amount, licence date + days left, status.
   Businesses that need attention come first (expired, suspended,
   expiring in 7 days, unpaid, rate not set), then A-Z.
 - Right: the chosen business — type, branches, plan, unpaid, licence,
   last sale; "Login as" + "Billing"; then
     Access:      Reset owner password, Copy client link
     Setup:       Detail, Branding, Features, FBR, Owner app, WhatsApp,
                  Copy menu (restaurant only)
     Danger zone: Suspend business / Activate business
 - Every button opens the same dialog as before.
 - The 12-button rows and the repeated heading are gone; all text on
   this screen is English ("Rate not set", "5 days left").
 - On small screens the panel moves under the list.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V223.bat into the project folder, double-click,
  press Y. It deletes ONLY these 4 files:

  VERSION
  RELEASES.json
  public\api.php
  approved_ui\super_admin.html


############################################################
 STEP 2 — EXTRACT SaaSVersion_V223.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                              Search for
  --------------------------------  -------------------------------------
  VERSION                           V223 build 2026-12-08
  RELEASES.json                     "V223 build 2026-12-08"
  public\api.php                    case 'sa-business-last-sale'
  approved_ui\super_admin.html      function renderBizPanel

  Every file also carries: V223 build 2026-12-08


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V223 new All Businesses screen"
    git push
Then open the Super Admin page and press Ctrl+Shift+R.
Shop PCs: nothing to do (Super Admin is cloud only).


############################################################
 TESTS
############################################################
 New — 42/42 (Chromium AND Firefox, 1440 and 1024 px):
  - every business listed, one line each (row <= 64 px), toolbar on one
    line; first business chosen; needs-attention first;
  - search by name and owner email; no-match message; type and status
    filters;
  - panel: plan, unpaid, licence, last sale (matches the database);
    every action present, in Access / Setup / Danger zone; Billing,
    Features and Login as open their dialogs; suspended business shows
    "Activate business"; + Create business opens Create Business;
  - no Roman Urdu on the screen; nothing off screen at 1024 px; no page
    errors.
 Regression: Login as (V222) 42/42.
