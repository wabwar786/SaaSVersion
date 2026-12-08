============================================================
 V222 — SUPER ADMIN: "LOGIN AS" (open any business, no password)
 Wabwar Software House                     build 2026-12-08
============================================================

REQUIRES: V221 installed. VERSION must say "V221 build 2026-12-03"
before you start, and "V222 build 2026-12-08" after.

Works on the CLOUD only (Super Admin panel). For restaurant and retail
businesses. Normal sign-in is not changed. No database step.

WHAT IS NEW
 Super Admin -> All Businesses -> button "Login as" on every business:
   1. Choose the user (owner is selected first; manager / cashier also
      possible) and write the reason (required).
   2. "Open in new tab" -> the business opens in a new tab as that
      user, without a password.
   3. Red frame + red bar on top: "Super Admin — logged in as ... · Exit".
      After 5 seconds the bar folds into a thin red tab at the very top
      edge (so it never covers the page's buttons); mouse over it to
      open it again.
   4. Exit -> that tab is signed out and goes back to the Super Admin
      page. The Super Admin stays signed in.

SAFETY
 - Super Admin only; the link works once, within 60 seconds, and only
   in the same browser.
 - The session ends by itself after 2 hours, or when the Super Admin
   signs out of the Super Admin panel.
 - Every Login as and Exit is saved in the Super Admin audit log
   (who, which business, which user, when, reason).
 - Everything done in that session shows "(via Super Admin <email>)"
   in the business activity log.
 - Passwords are never shown or changed.
 - One browser = one business at a time (a second Login as replaces
   the first business tab's sign-in).


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V222.bat into the project folder, double-click,
  press Y. It deletes ONLY these 7 files:

  VERSION
  RELEASES.json
  public\api.php
  public\router.php
  src\Auth.php
  src\Services\Audit.php
  approved_ui\super_admin.html


############################################################
 STEP 2 — EXTRACT SaaSVersion_V222.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                              Search for
  --------------------------------  -------------------------------------
  VERSION                           V222 build 2026-12-08
  RELEASES.json                     "V222 build 2026-12-08"
  public\api.php                    case 'sa-login-as-open'
  public\router.php                 saImpBar
  src\Auth.php                      function loginAs
  src\Services\Audit.php            via Super Admin
  approved_ui\super_admin.html      function bizLoginAs

  Every file also carries: V222 build 2026-12-08


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V222 super admin login as"
    git push
OFFLINE shop PCs: nothing to do for this feature (cloud only), but
GET_UPDATE.bat + INSTALL_UPDATE.bat keeps them on the same build.
Then open the Super Admin page and press Ctrl+Shift+R.


############################################################
 TESTS
############################################################
 New — 42/42 (API + Chromium AND Firefox, on the cloud):
  - not Super Admin: list and link refused; no CSRF refused; user of
    another business refused; reason required; no password data;
  - link logs in, lands on the dashboard, works once only;
  - red bar + Exit on dashboard and POS (restaurant and retail), tab
    title "[Super Admin] ..."; bar folds to an 8 px tab above the
    POS buttons and opens on mouse over;
  - audit LOGIN_AS with reason, LOGIN_AS_EXIT; activity log tagged
    "(via Super Admin ...)";
  - Exit: business signed out, Super Admin still signed in and its
    page keeps working;
  - Super Admin sign-out ends the business session; 2-hour limit ends
    it too;
  - normal sign-in: no bar.
 Regression: Copy menu + shop PC sync 21/21, sale point V221 24/24,
 printing 12/12, 12/12.
