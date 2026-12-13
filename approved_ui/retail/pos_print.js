/* ============================================================
   pos_print.js — V231. 80 mm thermal prints for the retail counter.
   Logo at the top of every print. One builder for:
     - normal bill, FBR bill (tax summary + QR + FBR no.), return /
       refund (credit note), FBR pending, DUPLICATE, ESTIMATE (F8),
     - account closing slip, khata receipt.
   Prints in a hidden iframe (Chrome --kiosk-printing = no dialog).
   ============================================================ */
(function () {
  'use strict';
  var B = {}, last = '';
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function n2(x) { return (Math.round((Number(x) || 0) * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function n0(x) { return (Math.round((Number(x) || 0) * 100) / 100).toLocaleString('en-US', { maximumFractionDigits: 2 }); }
  function q(x) { var v = Math.round((Number(x) || 0) * 1000) / 1000; return String(v); }
  function lr(a, b, cls) { return '<div class="lr' + (cls ? ' ' + cls : '') + '"><span>' + a + '</span><span>' + b + '</span></div>'; }
  function qrImg(m, px) {
    if (!m || !m.length) return '';
    var n = m.length, s = Math.max(2, Math.floor((px || 84) / (n + 2))), c = document.createElement('canvas');
    c.width = c.height = (n + 2) * s; var x = c.getContext('2d');
    x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.fillStyle = '#000';
    for (var r = 0; r < n; r++) for (var k = 0; k < n; k++) if (m[r][k]) x.fillRect((k + 1) * s, (r + 1) * s, s, s);
    return '<img class="qr" alt="QR" src="' + c.toDataURL('image/png') + '">';
  }
  function head(fbr) {
    var rc = B.receipt || {}, h = '';
    if (B.logo) h += '<div class="c"><img class="logo" alt="" src="' + B.logo + '"></div>';
    h += '<div class="c b big">' + esc(rc.name || (B.business || {}).name || '') + '</div>';
    if (rc.address) h += '<div class="c">' + esc(rc.address) + '</div>';
    if (rc.phone) h += '<div class="c">' + esc(rc.phone) + '</div>';
    if (fbr) h += '<div class="c">NTN ' + esc(rc.ntn || '—') + (B.receipt_strn ? ' · STRN ' + esc(B.receipt_strn) : '') + '</div>';
    else if (rc.ntn) h += '<div class="c">NTN ' + esc(rc.ntn) + '</div>';
    if (rc.header) h += '<div class="c">' + esc(rc.header) + '</div>';
    return h;
  }
  var CSS = '@page{size:80mm auto;margin:2mm}body{margin:0;font-family:Consolas,"Courier New",monospace;font-size:11.5px;line-height:1.38;color:#000;width:76mm}' +
    '.c{text-align:center}.r{text-align:right}.b{font-weight:700}.big{font-size:15px}.huge{font-size:19px;font-weight:700}' +
    '.sep{border-top:1px dashed #000;margin:5px 0}.sep2{border-top:2px solid #000;margin:5px 0}.lr{display:flex;justify-content:space-between;gap:6px}' +
    '.it{display:grid;grid-template-columns:1fr 34px 54px 66px;gap:2px}.it span:not(:first-child){text-align:right}' +
    '.logo{max-width:60mm;max-height:24mm;filter:grayscale(1) contrast(1.4);margin-bottom:3px}.qr{width:24mm;height:24mm;image-rendering:pixelated}' +
    '.stamp{border:2px solid #000;padding:2px 6px;display:inline-block;font-weight:700;letter-spacing:1px;margin:3px 0}.tg{font-size:10px}' +
    '.tot{font-size:16px;font-weight:700}';

  /* on-screen copy: every rule scoped under .rcx so page styles are not touched */
  function preview(h) {
    var sc = CSS.replace('@page{size:80mm auto;margin:2mm}', '').replace('body{', '.rcx{').split('}').filter(function (r) { return r.indexOf('{') > 0; })
      .map(function (r) { var p = r.split('{'); var sel = p[0].split(',').map(function (x) { x = x.trim(); return x === '.rcx' ? x : '.rcx ' + x; }).join(','); return sel + '{' + p[1] + '}'; }).join('');
    return '<style>' + sc + '</style><div class="rcx" style="background:#fff;padding:8px;width:76mm">' + h + '</div>';
  }

  /* rtl_sales row (+items) from the server -> print shape */
  function fromDb(s) {
    var items = (s.items || []).map(function (l) {
      return { kind: l.line_kind || 'SALE', name: l.product_name, code: l.item_code || '', qty: Number(l.qty), unit_price: Number(l.unit_price),
        discount: Number(l.discount), tax_type: l.tax_type || (Number(l.tax_rate) > 0 ? 'T' : 'E'), tax_rate: Number(l.tax_rate),
        tax: Number(l.tax_amount || 0), paid: Number(l.line_total), ref_bill_no: l.ref_bill_no || '', approved_by: l.approved_by || '' };
    });
    var seq = Number(s.bill_seq || 0);
    return { id: s.id, bill_label: seq ? String(seq).padStart(4, '0') : s.bill_no, bill_no: s.bill_no, account_no: s.account_no || '',
      counter_name: s.counter_name, cashier_name: s.cashier_name, customer_name: s.customer_name, payment_method: s.payment_method, status: s.status,
      sold_at: String(s.sold_at || '').slice(0, 16).replace('T', ' '), subtotal: Number(s.subtotal), discount: Number(s.discount),
      tax: Number(s.tax_amount), sale_total: Number(s.sale_total || (Number(s.return_total) ? 0 : s.total)), return_total: Number(s.return_total || 0),
      pos_fee: Number(s.pos_fee || 0), total: Number(s.total), paid_cash: Number(s.paid_cash), paid_card: Number(s.paid_card), change: Number(s.change_amount || 0),
      reprint_count: Number(s.reprint_count || 0), items: items,
      fbr: s.fbr_status ? { status: s.fbr_status, invoice_no: s.fbr_invoice_no || '', credit_no: s.fbr_credit_no || '', qr: s.fbr_qr || null, credit_qr: s.fbr_credit_qr || null } : null };
  }

  function bill(s, o) {
    o = o || {};
    var fbrOn = !!(B.fbr && B.fbr.on) || !!(s.fbr && s.fbr.status && s.fbr.status !== 'NONE');
    var sale = (s.items || []).filter(function (l) { return l.kind === 'SALE'; });
    var rets = (s.items || []).filter(function (l) { return l.kind === 'RETURN'; });
    var retOnly = rets.length && !sale.length, neg = Number(s.total) < 0;
    var h = head(fbrOn);
    if (fbrOn && sale.length && !o.temp) h += '<div class="c b">SALES TAX INVOICE</div>';
    if (o.temp) h += '<div class="c"><span class="stamp">ESTIMATE · NOT A BILL</span></div>';
    if (o.dup) h += '<div class="c"><span class="stamp">DUPLICATE · COPY ' + esc(s.reprint_count || 1) + '</span></div>';
    if (rets.length) h += '<div class="c"><span class="stamp">' + (retOnly ? 'RETURN / REFUND' : 'SALE + RETURN') + '</span></div>';
    h += '<div class="sep"></div>';
    if (!o.temp) h += '<div class="c huge">BILL # ' + esc(s.bill_label) + '</div>';
    h += lr(esc(s.sold_at || ''), esc(s.counter_name || ''));
    h += lr('Cashier: ' + esc(s.cashier_name || ''), 'Acc ' + esc(s.account_no || ''));
    if (fbrOn && B.fbr && B.fbr.pos_id) h += lr('POS ID ' + esc(B.fbr.pos_id), '');
    h += lr('Customer: ' + esc(String(s.customer_name || 'Walk-in').replace(' Customer', '')), esc(neg ? (s.payment_method === 'CREDIT' ? 'TO KHATA' : 'CASH') : (s.payment_method || 'CASH')));
    if (retOnly) {
      var refs = rets.map(function (l) { return l.ref_bill_no; }).filter(Boolean);
      if (refs.length) h += lr('Against bill', esc(refs[0]));
      var ap = rets.map(function (l) { return l.approved_by; }).filter(Boolean);
      if (ap.length) h += lr('Approved by', esc(ap[0]) + ' (PIN)');
    }
    h += '<div class="sep"></div><div class="it b"><span>Item</span><span>Qty</span><span>Rate</span><span>Amount</span></div><div class="sep"></div>';
    var mark = function (l) { return fbrOn ? ' <b>' + (l.tax_type || 'T') + '</b>' : ''; };
    var detail = function (l) {
      var bits = [];
      if (fbrOn) bits.push(l.tax_type === 'E' ? 'exempt' : (l.tax_rate + '%' + (l.tax_type === 'R' ? ' on MRP' : '')));
      var g = l.qty * l.unit_price;
      if (l.kind === 'SALE' && Number(l.discount) > 0.004 && g > 0) bits.push('disc ' + n0(l.discount / g * 100) + '%');
      return ' ' + bits.join(' ');
    };
    sale.forEach(function (l) {
      h += '<div>' + esc(l.name) + mark(l) + '</div><div class="it"><span>' + esc(detail(l)) + '</span><span>' + q(l.qty) + '</span><span>' + n0(l.unit_price) + '</span><span>' + n2(l.paid) + '</span></div>';
    });
    if (rets.length) {
      if (sale.length) h += '<div class="sep"></div><div class="b">RETURNED</div>';
      rets.forEach(function (l) {
        h += '<div>' + esc(l.name) + mark(l) + '</div><div class="it"><span>' + esc(detail(l)) + '</span><span>-' + q(l.qty) + '</span><span>' + n0(l.unit_price) + '</span><span>-' + n2(l.paid) + '</span></div>';
        if (!retOnly && l.ref_bill_no) h += '<div class="tg">  from bill ' + esc(l.ref_bill_no) + '</div>';
      });
    }
    h += '<div class="sep"></div>';
    var units = sale.reduce(function (a, l) { return a + Number(l.qty); }, 0);
    var fbr = s.fbr || {};
    if (fbrOn && !retOnly) {
      /* tax summary by type */
      var g = {};
      sale.forEach(function (l) { var k = l.tax_type === 'E' ? 'E 0%' : (l.tax_type + ' ' + l.tax_rate + '%' + (l.tax_type === 'R' ? ' MRP' : ''));
        g[k] = g[k] || { v: 0, t: 0 }; g[k].v += l.paid - l.tax; g[k].t += l.tax; });
      h += '<div class="it b"><span>Tax summary</span><span></span><span>Value</span><span>Tax</span></div>';
      Object.keys(g).forEach(function (k) { h += '<div class="it"><span>' + esc(k) + '</span><span></span><span>' + n2(g[k].v) + '</span><span>' + n2(g[k].t) + '</span></div>'; });
      h += '<div class="sep"></div>';
      var stax = sale.reduce(function (a, l) { return a + Number(l.tax); }, 0), sval = sale.reduce(function (a, l) { return a + Number(l.paid) - Number(l.tax); }, 0);
      h += '<div style="display:flex;gap:8px">' + (fbr.qr ? '<div>' + qrImg(fbr.qr) + '</div>' : '') + '<div style="flex:1">' +
        lr('Value excl.', n2(sval)) + lr('Sales tax', n2(stax)) + (Number(s.discount) > 0 ? lr('Discount', '-' + n2(s.discount)) : '') +
        (rets.length ? lr('Return', '-' + n2(s.return_total)) : '') + (Number(s.pos_fee) > 0 ? lr('POS fee', n2(s.pos_fee)) : '') +
        '<div class="sep"></div>' + lr(neg ? 'REFUND' : 'TOTAL', n2(Math.abs(s.total)), 'tot') + '</div></div>';
    } else {
      if (!retOnly) {
        h += lr('Items / Qty', sale.length + ' / ' + q(units)) + lr('Sub total', n2(s.subtotal));
        if (Number(s.discount) > 0) h += lr('Discount', '-' + n2(s.discount));
        h += lr('Tax ' + ((B.price_mode === 'EXCLUSIVE') ? 'added' : 'included'), n2(Math.max(0, sale.reduce(function (a, l) { return a + Number(l.tax); }, 0))));
        if (rets.length) h += lr('Return', '-' + n2(s.return_total));
        if (Number(s.pos_fee) > 0) h += lr('POS fee', n2(s.pos_fee));
      } else {
        h += lr('Sales tax reversed', '-' + n2(rets.reduce(function (a, l) { return a + Number(l.tax); }, 0)));
      }
      h += '<div class="sep2"></div>' + lr(neg ? 'REFUND' : 'PAYABLE', n2(Math.abs(s.total)), 'tot') + '<div class="sep2"></div>';
    }
    if (!o.temp) {
      if (neg) h += lr(s.payment_method === 'CREDIT' ? 'Back to khata' : 'Paid in cash', n2(Math.abs(s.total)));
      else if (s.payment_method === 'CREDIT') h += lr('On khata', n2(s.total));
      else {
        if (Number(s.paid_cash)) h += lr('Cash', n2(s.paid_cash));
        if (Number(s.paid_card)) h += lr('Card', n2(s.paid_card));
        h += lr('Change', n2(s.change));
      }
      if (Number(s.discount) > 0 && !neg) h += lr('You saved', n2(s.discount));
    }
    if (fbrOn && !o.temp) {
      h += '<div class="sep"></div>';
      if (fbr.invoice_no) h += '<div class="c">FBR Invoice No.</div><div class="c b" style="font-size:12.5px">' + esc(fbr.invoice_no) + '</div>';
      if (fbr.credit_no) h += '<div class="c">FBR Credit Note No.</div><div class="c b">' + esc(fbr.credit_no) + '</div>' + (retOnly && fbr.credit_qr ? '<div class="c">' + qrImg(fbr.credit_qr) + '</div>' : '');
      if (!fbr.invoice_no && !fbr.credit_no) h += '<div class="c b">*** FBR: PENDING ***</div><div class="c tg">The FBR service did not reply. The bill is saved and will be sent automatically. A copy with the FBR No. + QR can be printed with F2 (Duplicate).</div>';
      else h += '<div class="c tg">Verify: scan the QR or use the Tax Asaan app</div>';
    }
    h += '<div class="sep"></div>';
    if (neg) h += '<div class="c">Customer sign: ____________</div>';
    else if (!o.temp) h += '<div class="c">' + esc((B.receipt || {}).footer || 'Thank you · Visit again') + '</div>';
    if (fbrOn) h += '<div class="c tg">T = taxable · R = 3rd schedule (tax on printed retail price) · E = exempt</div>';
    h += '<div class="c tg" style="margin-top:3px">' + esc(s.bill_no || '') + ' · ' + esc(String(B.build || '').split(' ')[0]) + '</div>';
    return h;
  }

  function closing(a) {
    var s = a.summary || {}, h = head(false);
    h += '<div class="c"><span class="stamp">ACCOUNT CLOSING</span></div><div class="sep"></div>';
    h += lr('Account', '<b>' + esc(a.account_no) + '</b>') + lr('Counter', esc(a.counter)) + lr('Cashier', esc(a.cashier));
    h += lr('Opened', esc(a.date + ' ' + a.opened)) + lr('Closed', esc(String(a.closed_at || '').slice(0, 16)));
    if (a.by_manager) h += lr('Closed by', esc(a.closed_by) + ' (manager)');
    h += '<div class="sep"></div>' + lr('Bills', (s.bills || 0) + (s.first_bill ? ' (' + String(s.first_bill).padStart(4, '0') + '–' + String(s.last_bill).padStart(4, '0') + ')' : ''));
    h += lr('Sale (gross)', n2(s.gross)) + lr('Discount', '-' + n2(s.discount)) + lr('Returns', '-' + n2(s.returns)) + lr('Net', n2(s.total));
    h += lr('Cash sale', n2(s.cash_sales)) + lr('Card', n2(s.card_sales)) + lr('Credit (khata)', n2(s.credit_sales));
    h += lr('Khata received (cash)', n2(s.khata_cash)) + lr('Cash refunds', '-' + n2(s.cash_refunds));
    h += lr('Voids', (s.voids || 0) + ' items · ' + n2(s.void_total));
    h += '<div class="sep"></div>' + lr('Opening cash', n2(a.opening)) + lr('Expected cash', '<b>' + n2(a.expected) + '</b>') + lr('Counted', '<b>' + n2(a.counted) + '</b>');
    var v = Number(a.variance || 0);
    h += '<div class="sep2"></div>' + lr(v < 0 ? 'SHORT' : (v > 0 ? 'OVER' : 'DIFFERENCE'), n2(v), 'tot') + '<div class="sep2"></div>';
    var d = a.denoms || {};
    var keys = Object.keys(d);
    if (keys.length) { h += '<div class="b">Cash count</div>'; keys.sort(function (x, y) { return (Number(y) || 0) - (Number(x) || 0); }).forEach(function (k) { h += k === 'coins' ? lr('Coins', n2(d[k])) : lr(k + ' x ' + d[k], n2(Number(k) * d[k])); }); }
    if (a.note) h += '<div class="sep"></div><div>Note: ' + esc(a.note) + '</div>';
    h += '<div class="sep"></div><br>' + lr('Cashier: ________', 'Manager: ________') + '<div class="c tg" style="margin-top:4px">' + esc(String(B.build || '').split(' ')[0]) + '</div>';
    return h;
  }

  function khata(r) {
    var h = head(false);
    h += '<div class="c"><span class="stamp">KHATA RECEIPT</span></div><div class="sep"></div>';
    h += lr('Date', esc(r.at)) + lr('Customer', esc(r.customer)) + (r.phone ? lr('Phone', esc(r.phone)) : '');
    h += lr('Received by', esc(r.cashier)) + (r.account_no ? lr('Account', esc(r.account_no)) : '') + lr('Method', esc(r.method));
    h += '<div class="sep"></div>' + lr('Balance before', n2(r.before)) + '<div class="sep2"></div>' + lr('RECEIVED', n2(r.received), 'tot') + '<div class="sep2"></div>' + lr('Balance now', '<b>' + n2(r.balance) + '</b>');
    if (r.note) h += '<div>Note: ' + esc(r.note) + '</div>';
    h += '<div class="sep"></div><div class="c">Thank you</div>';
    return h;
  }

  window.RetailPrint = {
    init: function (boot) { B = boot || {}; },
    fromDb: fromDb,
    html: function (kind, obj, o) { return kind === 'closing' ? closing(obj) : kind === 'khata' ? khata(obj) : bill(obj, o); },
    show: function (sale, o) { last = bill(sale, o); var el = document.getElementById('rcpt'); if (el) el.innerHTML = preview(last); return last; },
    preview: preview,
    showHtml: function (h) { last = h; },
    print: function (h) {
      h = h || last; if (!h) return;
      var f = document.getElementById('rcptFrame');
      if (!f) { f = document.createElement('iframe'); f.id = 'rcptFrame'; f.setAttribute('style', 'position:fixed;right:0;bottom:0;width:0;height:0;border:0'); document.body.appendChild(f); }
      var d = f.contentWindow.document; d.open();
      d.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>Receipt</title><style>' + CSS + '</style></head><body>' + h + '</body></html>'); d.close();
      window.__lastPrint = h;
      setTimeout(function () {
        try { f.contentWindow.focus(); f.contentWindow.print(); } catch (e) { if (window.__posFlash) window.__posFlash('Print failed: ' + e.message, true); }
        try { window.focus(); var sc = document.getElementById('scan'); if (sc) sc.focus(); } catch (e) { }
      }, 60);
    }
  };
})();

// build: V232 build 2026-12-13
