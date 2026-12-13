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
  function head(fbr, title) {
    var rc = B.receipt || {}, h = '', nm = esc(rc.name || (B.business || {}).name || '');
    if (B.logo) h += '<div class="c"><img class="logo" alt="" src="' + B.logo + '"></div>';
    else h += '<div class="c"><div class="mark">' + nm + '</div></div>';
    if (B.logo) h += '<div class="c nm">' + nm + '</div>';
    var sub = [];
    if (rc.address) sub.push(esc(rc.address));
    var l2 = [];
    if (rc.phone) l2.push('Ph ' + esc(rc.phone));
    if (rc.ntn) l2.push('NTN ' + esc(rc.ntn)); else if (fbr) l2.push('NTN —');
    if (fbr && B.receipt_strn) l2.push('STRN ' + esc(B.receipt_strn));
    if (l2.length) sub.push(l2.join(' · '));
    if (rc.header) sub.push(esc(rc.header));
    if (sub.length) h += '<div class="c sm">' + sub.join('<br>') + '</div>';
    if (title) h += '<div class="ttl">' + title + '</div>';
    return h;
  }
  /* V238 — cleaner 80 mm layout (sans-serif, item name on its own line, big NET TOTAL) */
  var CSS = '@page{size:80mm auto;margin:2mm}body{margin:0;font-family:Arial,Helvetica,sans-serif;font-size:11.5px;line-height:1.35;color:#000;width:76mm}' +
    '.c{text-align:center}.r{text-align:right}.b{font-weight:700}.sm{font-size:10.5px;line-height:1.35}' +
    '.mark{display:inline-block;font-weight:900;font-size:18px;letter-spacing:1px;border:2px solid #000;padding:3px 10px;margin-bottom:4px;max-width:70mm}' +
    '.nm{font-weight:700;font-size:14px}.logo{max-width:60mm;max-height:24mm;filter:grayscale(1) contrast(1.4);margin-bottom:3px}' +
    '.ttl{text-align:center;font-weight:800;font-size:12px;letter-spacing:2px;border-top:1px solid #000;border-bottom:1px solid #000;padding:2px 0;margin:6px 0 4px}' +
    '.billno{text-align:center;font-weight:800;font-size:17px;margin:3px 0}' +
    '.kv{display:grid;grid-template-columns:1fr 1fr;font-size:10.5px;row-gap:1px}.kv span:nth-child(even){text-align:right}' +
    '.stamp{border:2px solid #000;padding:1px 6px;display:inline-block;font-weight:700;letter-spacing:1px;margin:3px 0;font-size:11px}' +
    'table.it{width:100%;border-collapse:collapse;margin-top:5px}table.it th{font-size:9.5px;text-align:left;border-top:1px dashed #000;border-bottom:1px dashed #000;padding:2px 0}' +
    'table.it th.n,table.it td.n{text-align:right}table.it td{padding:0;vertical-align:top}table.it tr.a td{font-weight:700;padding-top:3px}table.it tr.d td{font-size:10.5px;padding-bottom:2px}' +
    'table.it tr.rt td{font-style:italic}.sec{font-weight:700;font-size:10.5px;padding-top:4px!important;letter-spacing:1px}' +
    '.sep{border-top:1px dashed #000;margin:4px 0}.lr{display:flex;justify-content:space-between;gap:6px}.lr span:last-child{font-weight:700}' +
    '.grand{display:flex;justify-content:space-between;font-weight:800;font-size:18px;border-top:2px solid #000;border-bottom:2px solid #000;padding:3px 0;margin:5px 0}' +
    '.fbr{display:flex;gap:8px;align-items:center;margin-top:5px}.qr{width:24mm;height:24mm;image-rendering:pixelated}.tg{font-size:9.5px}' +
    '.ft{text-align:center;font-size:10.5px;margin-top:6px}' +
    /* closing / khata slips (unchanged layout) */
    '.big{font-size:15px}.huge{font-size:19px;font-weight:700}.sep2{border-top:2px solid #000;margin:5px 0}.tot{font-size:16px;font-weight:700}' +
    'div.it{display:grid;grid-template-columns:1fr 34px 54px 66px;gap:2px}div.it span:not(:first-child){text-align:right}';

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
    var title = o.temp ? 'ESTIMATE' : (retOnly ? 'RETURN / REFUND' : (fbrOn ? 'SALES TAX INVOICE' : 'SALE INVOICE'));
    var h = head(fbrOn, title);
    if (o.temp) h += '<div class="c"><span class="stamp">NOT A BILL</span></div>';
    if (o.dup) h += '<div class="c"><span class="stamp">DUPLICATE · COPY ' + esc(s.reprint_count || 1) + '</span></div>';
    if (rets.length && sale.length) h += '<div class="c"><span class="stamp">SALE + RETURN</span></div>';
    if (!o.temp) h += '<div class="billno">BILL # ' + esc(s.bill_label) + '</div>';
    var pay = neg ? (s.payment_method === 'CREDIT' ? 'TO KHATA' : 'CASH') : (s.payment_method === 'MIXED' ? 'CASH + CARD' : (s.payment_method || 'CASH'));
    var kv = [esc(s.sold_at || ''), esc(s.counter_name || ''), 'Cashier: ' + esc(s.cashier_name || ''), 'Acc ' + esc(s.account_no || '')];
    if (fbrOn && B.fbr && B.fbr.pos_id) kv.push('', 'POS ID ' + esc(B.fbr.pos_id));
    kv.push('Customer: ' + esc(String(s.customer_name || 'Walk-in').replace(' Customer', '')), 'Paid: ' + esc(pay));
    if (retOnly) {
      var refs = rets.map(function (l) { return l.ref_bill_no; }).filter(Boolean);
      if (refs.length) kv.push('Against bill', esc(refs[0]));
      var ap = rets.map(function (l) { return l.approved_by; }).filter(Boolean);
      if (ap.length) kv.push('Approved by', esc(ap[0]) + ' (PIN)');
    }
    h += '<div class="kv">' + kv.map(function (x) { return '<span>' + x + '</span>'; }).join('') + '</div>';
    var detail = function (l) {
      var bits = [];
      if (l.code) bits.push(esc(l.code));
      if (fbrOn) bits.push(l.tax_type === 'E' ? 'E exempt' : ((l.tax_type || 'T') + ' ' + l.tax_rate + '%' + (l.tax_type === 'R' ? ' on MRP' : '')));
      var g = l.qty * l.unit_price;
      if (l.kind === 'SALE' && Number(l.discount) > 0.004 && g > 0) bits.push('disc ' + n0(l.discount / g * 100) + '%');
      if (l.kind === 'RETURN' && l.ref_bill_no && !retOnly) bits.push('from ' + esc(l.ref_bill_no));
      return bits.join(' · ');
    };
    h += '<table class="it"><thead><tr><th>Item</th><th class="n">Qty</th><th class="n">Rate</th><th class="n">Amount</th></tr></thead><tbody>';
    sale.forEach(function (l) {
      h += '<tr class="a"><td colspan="4">' + esc(l.name) + '</td></tr><tr class="d"><td>' + detail(l) + '</td><td class="n">' + q(l.qty) + '</td><td class="n">' + n0(l.unit_price) + '</td><td class="n">' + n2(l.paid) + '</td></tr>';
    });
    if (rets.length) {
      if (sale.length) h += '<tr><td colspan="4" class="sec">RETURNED</td></tr>';
      rets.forEach(function (l) {
        h += '<tr class="a rt"><td colspan="4">' + esc(l.name) + '</td></tr><tr class="d rt"><td>' + detail(l) + '</td><td class="n">-' + q(l.qty) + '</td><td class="n">' + n0(l.unit_price) + '</td><td class="n">-' + n2(l.paid) + '</td></tr>';
      });
    }
    h += '</tbody></table><div class="sep"></div>';
    var units = sale.reduce(function (a, l) { return a + Number(l.qty); }, 0);
    var stax = sale.reduce(function (a, l) { return a + Number(l.tax); }, 0);
    var fbr = s.fbr || {};
    if (!retOnly) {
      h += lr('Items / Qty', sale.length + ' / ' + q(units));
      h += lr('Gross amount', n2(s.subtotal));
      if (Number(s.discount) > 0) h += lr('Discount', '-' + n2(s.discount));
      h += lr((fbrOn ? 'Sales tax ' : 'Tax ') + ((B.price_mode === 'EXCLUSIVE') ? '(added)' : '(incl.)'), n2(Math.max(0, stax)));
      if (rets.length) h += lr('Return', '-' + n2(s.return_total));
      if (Number(s.pos_fee) > 0) h += lr('POS fee', n2(s.pos_fee));
      if (fbrOn) {
        /* tax by type (FBR) */
        var g = {};
        sale.forEach(function (l) { var k = l.tax_type === 'E' ? 'E 0%' : (l.tax_type + ' ' + l.tax_rate + '%' + (l.tax_type === 'R' ? ' MRP' : ''));
          g[k] = g[k] || { v: 0, t: 0 }; g[k].v += l.paid - l.tax; g[k].t += l.tax; });
        h += '<div class="tg" style="margin-top:2px">' + Object.keys(g).map(function (k) { return esc(k) + ': value ' + n2(g[k].v) + ', tax ' + n2(g[k].t); }).join('<br>') + '</div>';
      }
    } else {
      h += lr('Sales tax reversed', '-' + n2(rets.reduce(function (a, l) { return a + Number(l.tax); }, 0)));
    }
    h += '<div class="grand"><span>' + (neg ? 'REFUND' : 'NET TOTAL') + '</span><span>' + n0(Math.abs(s.total)) + '</span></div>';
    if (!o.temp) {
      if (neg) h += lr(s.payment_method === 'CREDIT' ? 'Back to khata' : 'Paid in cash', n2(Math.abs(s.total)));
      else if (s.payment_method === 'CREDIT') h += lr('On khata', n2(s.total));
      else {
        if (Number(s.paid_cash)) h += lr('Cash received', n2(s.paid_cash));
        if (Number(s.paid_card)) h += lr('Card', n2(s.paid_card));
        h += lr('Change', n2(s.change));
      }
      if (Number(s.discount) > 0 && !neg) h += lr('You saved', n2(s.discount));
    }
    if (fbrOn && !o.temp) {
      var qr = retOnly ? fbr.credit_qr : fbr.qr;
      var txt = '';
      if (fbr.invoice_no) txt += '<b>FBR Invoice No.</b><br>' + esc(fbr.invoice_no);
      if (fbr.credit_no) txt += (txt ? '<br>' : '') + '<b>FBR Credit Note No.</b><br>' + esc(fbr.credit_no);
      if (!fbr.invoice_no && !fbr.credit_no) h += '<div class="sep"></div><div class="c b">*** FBR: PENDING ***</div><div class="c tg">The FBR service did not reply. The bill is saved and will be sent automatically. A copy with the FBR No. + QR can be printed with F2 (Duplicate).</div>';
      else h += '<div class="fbr">' + (qr ? qrImg(qr) : '') + '<div class="sm">' + txt + '<br>Verify with the Tax Asaan app</div></div>';
    }
    h += '<div class="ft">';
    if (neg) h += 'Customer sign: ____________<br>';
    else if (!o.temp) h += esc((B.receipt || {}).footer || 'Thank you · Visit again') + '<br>';
    if (fbrOn) h += '<span class="tg">T taxable · R on printed retail price · E exempt</span><br>';
    h += '<span class="tg">' + esc(s.bill_no || '') + ' · ' + esc(String(B.build || '').split(' ')[0]) + '</span></div>';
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

// build: V238 build 2026-12-13
