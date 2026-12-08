============================================================
 V225 — LICENCE & BILLING: NO PAYMENT, NO RENEWAL
 Wabwar Software House                     build 2026-12-08
============================================================

REQUIRES: V224 installed. VERSION must say "V224 build 2026-12-08"
before you start, and "V225 build 2026-12-08" after.

Super Admin (cloud) only. No database step.

WHAT CHANGED (All Businesses -> Billing)
 - "Not paid yet" -> button "Send invoice · PKR ...": ONLY the invoice is
   made (or the open one updated) and sent. The licence date is NOT
   changed and the business status is not touched.
 - "Paid now" -> the invoice is marked paid AND the licence is extended
   to the end of that invoice's period.
 - Open invoice card has a new button "Record payment": it selects
   "Paid now" and the invoice's own period (e.g. 6 months), so saving
   pays THAT invoice (no second invoice) and then extends the licence.
 - With an open invoice, the popup starts on that invoice's period.
 - Super Admin audit: INVOICE_SENT for an invoice only, LICENCE_RENEW
   when paid.

HOW TO: 6-month invoice
 Billing -> + 6 months -> Not paid yet -> Send invoice · PKR 30,000.
 When the money comes: Billing -> Record payment -> method + reference
 -> Renew & save payment. The licence moves 6 months ahead then.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V225.bat into the project folder, double-click,
  press Y. It deletes ONLY these 4 files:

  VERSION
  RELEASES.json
  public\api.php
  approved_ui\super_admin.html


############################################################
 STEP 2 — EXTRACT SaaSVersion_V225.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                              Search for
  --------------------------------  -------------------------------------
  VERSION                           V225 build 2026-12-08
  RELEASES.json                     "V225 build 2026-12-08"
  public\api.php                    INVOICE_SENT
  approved_ui\super_admin.html      lbPayInv

  Every file also carries: V225 build 2026-12-08


############################################################
 STEP 4 — DEPLOY
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V225 no payment no renewal"
    git push
Then Super Admin page -> Ctrl+Shift+R.
Shop PCs: nothing to do.

NOTE: if you already pressed "Renew & send invoice" in V224 for a
business, that licence was moved forward. V225 does not move it back by
itself. Check the licence end in the popup; if it is wrong, tell us the
business name and the correct date.


############################################################
 TESTS
############################################################
 54/54 (API + Chromium AND Firefox):
  - not paid: invoice made, licence NOT extended, audit INVOICE_SENT,
    message "extended when this invoice is paid";
  - 6 months not paid: PKR 30,000 UNPAID, licence unchanged; then paid:
    same invoice PAID, licence +6 months, no new invoice;
  - popup: starts on the open invoice period; "Send invoice" label and
    note; Record payment selects Paid now + the invoice period;
  - everything from V224 (renew paid, reprice, exact date, payment
    accounts, invoice + receipt pages) still passes.
 Regression: All Businesses 42/42, Login as 42/42.
