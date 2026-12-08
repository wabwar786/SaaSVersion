============================================================
 V224 — SUPER ADMIN: LICENCE & BILLING POPUP, PAYMENT ACCOUNTS,
        NEW INVOICE + RECEIPT
 Wabwar Software House                     build 2026-12-08
============================================================

REQUIRES: V223 installed. VERSION must say "V223 build 2026-12-08"
before you start, and "V224 build 2026-12-08" after.

Cloud (Super Admin + the customer's invoice link). Restaurant and retail
screens are not touched. No database step.

WHY THE PKR 3,000
 An invoice keeps the rate of the day it was made (it is made by itself
 3 days before the licence ends). The rate was changed to 5,000 later,
 so the open invoice stayed at 3,000. The new popup shows this:
 "Made at the old rate (PKR 3,000). The rate is now PKR 5,000." with a
 button "Update to PKR 5,000".

WHAT IS NEW
 1. Licence & billing popup (All Businesses -> Billing)
    - Top: business, status, licence end, rate.
    - Open invoice (if any): number, period, due, amount; old-rate
      warning + "Update to PKR <rate>", Send on WhatsApp, View invoice,
      Cancel invoice.
    - Renew licence: + 1 / 3 / 6 months, + 1 year or an exact date. The
      new end date and the amount (rate x months) are shown ONCE. The
      amount is typed only for an exact date or when no rate is set.
    - Payment: "Paid now" (Cash / Bank / Easypaisa / JazzCash / Other,
      reference, paid by — no amount again) or "Not paid yet" (invoice
      is sent on WhatsApp).
    - One button: "Renew & save payment · PKR 5,000" or
      "Renew & send invoice · PKR 5,000". The open invoice is reused for
      this renewal (never two invoices); with none open a new one is made.
    - Below: Billing settings (rate, per month/year, WhatsApp number,
      note), Payment accounts, Account status (Suspend / Activate),
      activation key for a branch without internet.
 2. Payment accounts (popup -> Payment accounts -> Edit, or
    Activations -> Payment accounts): Bank (bank name, account title,
    account number, IBAN), Easypaisa (number + account title), JazzCash
    (number + account title). An empty box is not shown.
 3. Invoice page (the customer's link)
    - Unpaid: UNPAID, billed to (name, email, phone), issued / due /
      service period, one line item, "Total due" once, How to pay
      (your Bank / Easypaisa / JazzCash cards) + "send the transaction ID
      on WhatsApp".
    - Paid (receipt): PAID, paid on, "Total paid", payment received
      (method, reference, paid by), "licence now runs until ...".
 4. The WhatsApp invoice / receipt message is now in English.


############################################################
 STEP 1 — DELETE THE OLD FILES (one click)
############################################################
  Where: your local PC, project folder.
  Copy DELETE_OLD_FILES_V224.bat into the project folder, double-click,
  press Y. It deletes ONLY these 7 files:

  VERSION
  RELEASES.json
  public\api.php
  src\Services\InvoiceService.php
  src\Services\SelfService.php
  approved_ui\super_admin.html
  approved_ui\invoice.html


############################################################
 STEP 2 — EXTRACT SaaSVersion_V224.zip INTO THE PROJECT ROOT
############################################################
  Where: your local PC, same project folder.


############################################################
 STEP 3 — CONFIRM EACH FILE (Ctrl+F for the string)
############################################################
  File                                Search for
  ----------------------------------  -------------------------------------
  VERSION                             V224 build 2026-12-08
  RELEASES.json                       "V224 build 2026-12-08"
  public\api.php                      case 'sa-licence-renew'
  src\Services\InvoiceService.php     function forRenewal
  src\Services\SelfService.php        easypaisa_title
  approved_ui\super_admin.html        function lbRateDialog
  approved_ui\invoice.html            Payment received

  Every file also carries: V224 build 2026-12-08


############################################################
 STEP 4 — DEPLOY + ONE-TIME SETUP
############################################################
CLOUD (Railway) — your local PC, project folder, CMD:
    git add -A
    git commit -m "V224 licence popup, payment accounts, new invoice"
    git push
Then Super Admin page -> Ctrl+Shift+R.
One time: All Businesses -> any business -> Billing -> Payment accounts
-> Edit -> fill your Bank / Easypaisa / JazzCash -> Save.
For AKORWAL FISH POINT: open Billing -> "Update to PKR 5,000".
Shop PCs: nothing to do.


############################################################
 TESTS
############################################################
 New — 48/48 (API + Chromium AND Firefox):
  - payment accounts saved with Easypaisa / JazzCash titles;
  - popup finds the open invoice made at the old rate (3,000 vs 5,000);
    renew starts the day after expiry; +1 month 5,000, +1 year 60,000;
  - Update to current rate -> 5,000;
  - renew + paid reuses the open invoice (no second invoice), PAID with
    Easypaisa / reference / payer, licence end = invoice end, business
    active, one payment record, audit entry, English WhatsApp receipt;
  - renew unpaid makes the next invoice (3 months = 15,000) from the day
    after the last end; renew again reuses the unpaid one;
  - exact date needs an amount and a date after the start; no rate needs
    an amount;
  - public invoice: payer, billed-to email, no internal ids, payment
    accounts;
  - UI: popup text English; amount once; 3 months / exact date / Not
    paid yet / Paid now; renew from the popup saves JazzCash + reference;
    Payment accounts opens with the titles; unpaid invoice shows 3 pay
    cards and "Total due" once; receipt shows method, reference, paid by;
    no page errors.
 Regression: All Businesses 42/42, Login as 42/42.
