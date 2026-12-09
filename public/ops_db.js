/* ============================================================
   ops_db.js — Shift / Running Orders / Void ab ASLI tables par.

   MASLA JO YEH THEEK KARTA HAI
   Teenon pages `module.js` ke generic UI par the aur `ui_records` mein
   likhte the. Yani:
     • Shift mein cash count karein  -> `cashier_shifts` khali rehti
     • Running Orders mein order banayein -> POS ko pata hi nahi chalta
     • Void mein entry karein        -> bill waqai void hota hi nahi

   Teenon rozana ke kaam hain, aur teenon jhoot bol rahe the.

   TAREEQA
   Page ka design nahi badla. `module.js` ki render ho jane ke baad us ka
   content asli data se badal diya jata hai, aur actions asli endpoints
   par jate hain (`shift-open`, `shift-close`, `running-orders`,
   `void-log`, `order-void`).
   ============================================================ */
(function () {
  'use strict';

  var page = (location.pathname.split('/').pop() || '').toLowerCase();

  function req(a, p) {
    try { return window.DBApi ? DBApi.req(a, p) : { ok: false, message: 'No server connection' }; }
    catch (e) { return { ok: false, message: e.message || 'Request failed' }; }
  }
  function esc(t) {
    return String(t == null ? '' : t).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }
  function money(n) { return Number(n || 0).toLocaleString(undefined, { maximumFractionDigits: 0 }); }
  function toast(m, err) {
    var t = document.getElementById('toast');
    if (!t) { t = document.createElement('div'); t.id = 'toast'; document.body.appendChild(t); }
    t.textContent = m; t.className = 'toast show' + (err ? ' err' : '');
    clearTimeout(window.__ot); window.__ot = setTimeout(function () { t.className = 'toast'; }, 2600);
  }

  /* module.js ka table jahan render hota hai — usi jagah apna content. */
  function host() {
    return document.querySelector('.content') || document.querySelector('.main') || document.body;
  }
  function panel(title, sub, body, tools) {
    return '<section class="panel"><div class="panel-head"><div><h2>' + esc(title) + '</h2>'
      + '<p>' + esc(sub) + '</p></div>' + (tools ? ('<div class="tools">' + tools + '</div>') : '')
      + '</div><div class="panel-body flush">' + body + '</div></section>';
  }
  function table(cols, rows) {
    if (!rows.length) return '<div style="padding:18px" class="hint">Nothing to show yet.</div>';
    var h = '<div class="table-wrap"><table class="table"><thead><tr>';
    cols.forEach(function (c) { h += '<th' + (c.n ? ' class="num"' : '') + '>' + esc(c.l) + '</th>'; });
    h += '</tr></thead><tbody>';
    rows.forEach(function (r) {
      h += '<tr>';
      cols.forEach(function (c, i) {
        var v = c.f ? c.f(r) : r[c.k];
        h += '<td' + (c.n ? ' class="num"' : (i === 0 ? ' class="t-main"' : '')) + '>' + v + '</td>';
      });
      h += '</tr>';
    });
    return h + '</tbody></table></div>';
  }
  function replace(html) {
    var el = host();
    if (el) el.innerHTML = html;
  }

  /* ==================== SHIFT ==================== */
  function shiftPage() {
    var r = req('shiftmgr-list');
    if (!r || !r.ok) { replace(panel('Shifts', '', '<div style="padding:18px" class="hint">'
      + esc((r && r.message) || 'Could not load shifts') + '</div>')); return; }

    var open = r.open;
    var tools = open
      ? '<button class="btn primary" id="shClose">Close shift</button>'
      : '<button class="btn primary" id="shOpen">Open shift</button>';

    var top = open
      ? '<div class="note" style="margin:12px">Your shift <b>' + esc(open.shift) + '</b> is open since '
        + esc(open.opened) + ' &middot; opening float <b>' + money(open.opening) + '</b></div>'
      : '<div class="note" style="margin:12px">You have no open shift. Open one before taking payments.</div>';

    /* ============================================================
       V167 — DOOSRE COUNTER ALAG SE.

       Pehle yeh page KISI BHI khuli shift ko "aap ki shift" maan
       leta tha. Malik admin hai, usay sab ki shifts nazar aati hain,
       is liye apna account band karne ke baad bhi screen kehti rehti
       thi "shift khuli hai" — aur Close ka button us doosre banday
       ki shift band kar deta tha, malik ki ginti hui cash ke sath.

       Ab un ki sirf KHABAR di jati hai, aur Close ka button SIRF apni
       shift par lagta hai.
       ============================================================

       V183 — ADMIN KISI BHI WAQT KOI BHI ACCOUNT BAND KAR SAKE.

       V167 ne ghalti se band hone se to bacha liya, magar us ke saath
       "jaan boojh kar band karna" wala raasta banaya hi nahi gaya. Us
       ki qeemat asal customer par nazar aayi: ek till 1 November se
       chaar din khula para raha, aur ek aur till par ek bhi bill nahi
       bana magar wo khula hi raha — malik ke paas unhein band karne ka
       koi tareeqa tha hi nahi.

       Ab har khule account par apna Close ka button hai, magar:
         • sirf Admin/Manager ko (`r.can_close`, server se aata hai)
         • pehle expected cash dikhta hai, phir counted maanga jata hai
         • jis till par pichle 10 minute mein bill bana ho us par
           saaf warning — us waqt band karna cashier ko phansa deta hai
         • `close_note` mein khud likha jata hai ke kis ne band kiya,
           taake baad mein pata rahe ke cashier ne khud band nahi kiya

       Asal rok server par hai; yeh screen sirf dikhati hai.
       ============================================================ */
    var oth = r.others_open || [];
    if (oth.length) {
      var canClose = !!r.can_close;
      top += '<div class="note" style="margin:0 12px 12px;background:#fff6e5;border-color:#f0d9a8;color:#8a5a00">'
           + '<b>' + oth.length + ' aur till khula para hai' + (oth.length === 1 ? '' : ' (' + oth.length + ')') + ':</b>'
           + oth.map(function (x) {
               /* Apna purana till band karne ke liye admin hona zaroori nahi. */
               var canThis = canClose || !!x.mine;
               return '<div style="margin-top:6px;display:flex;align-items:center;gap:8px;flex-wrap:wrap">'
                    + '<span>' + esc(x.cashier) + ' (' + esc(x.shift) + ', since ' + esc(x.opened) + ')'
                    + (x.mine ? ' <b>&mdash; aap ka apna purana till</b>' : '')
                    + (x.busy ? ' <b style="color:#a3222d">&mdash; abhi kaam ho raha hai</b>' : '')
                    + '</span>'
                    + (canThis
                        ? '<button class="btn sm" data-shclose="' + esc(x.id) + '"'
                          + ' data-shname="' + esc(x.shift) + '"'
                          + ' data-shwho="' + esc(x.cashier) + '"'
                          + ' data-shbusy="' + (x.busy ? '1' : '') + '">Close this till</button>'
                        : '')
                    + '</div>';
             }).join('')
           + '<div style="margin-top:6px;font-size:11px">'
           + (canClose
               ? 'Admin ke tor par aap inhein kisi bhi waqt band kar sakte hain. Jo till aap ka apna na ho, us ki parchi par likha jayega ke aap ne band kiya.'
               : 'Apna purana till aap khud band kar sakte hain. Doosron ke till admin band karega.')
           + '</div>'
           + '</div>';
    }

    /* `panel()` khud esc() karta hai — yahan pehle se likha `&amp;` dobara
       escape ho kar screen par "&amp;" ban jata tha. Saada "&" hi theek hai. */
    replace(panel('Opening & Closing Shift', 'Cashier tills, opening float and closing cash',
      top + table([
        { l: 'Shift', k: 'shift' }, { l: 'Date', k: 'date' }, { l: 'Cashier', k: 'cashier' },
        { l: 'Opened', k: 'opened' }, { l: 'Closed', f: function (x) { return esc(x.closed || '-'); } },
        { l: 'Opening', n: 1, f: function (x) { return money(x.opening); } },
        { l: 'Expected', n: 1, f: function (x) { return x.status === 'Open' ? '-' : money(x.expected); } },
        { l: 'Counted', n: 1, f: function (x) { return x.status === 'Open' ? '-' : money(x.counted); } },
        { l: 'Variance', n: 1, f: function (x) {
            if (x.status === 'Open') return '-';
            var v = Number(x.variance || 0);
            var col = v === 0 ? '' : (v < 0 ? 'color:#a3222d' : 'color:#b3541e');
            return '<span style="' + col + '">' + (v > 0 ? '+' : '') + money(v) + '</span>';
          } },
        { l: 'Status', f: function (x) {
            return '<span class="tag ' + (x.status === 'Open' ? 'green' : '') + '">' + esc(x.status) + '</span>';
          } },
        { l: '', f: function (x) {
            /* Closing report hamesha 80mm par — wahi kaghaz jo counter
               par laga hota hai. */
            return '<button class="btn sm" data-shrep="' + esc(x.id) + '">Print report</button>';
          } }
      ], r.shifts || []), tools));

    host().addEventListener('click', function (e) {
      var b = e.target.closest('[data-shrep]');
      if (b) {
        /* V187 — yeh dobara chhapi ja rahi hai, is liye `dup=1`: parchi
           par DUPLICATE ka band lagega. Asli parchi wo hai jo shift band
           hote hi khud nikalti hai (neeche wale do raaste). */
        window.open('/api.php?action=shiftmgr-report-pdf&dup=1&id=' + encodeURIComponent(b.getAttribute('data-shrep')), '_blank');
        return;
      }

      /* ---- V183 — doosre ka khula account admin band kare ---- */
      var c = e.target.closest('[data-shclose]');
      if (!c) return;
      var id   = c.getAttribute('data-shclose');
      var name = c.getAttribute('data-shname') || '';
      var who  = c.getAttribute('data-shwho') || '';
      var busy = c.getAttribute('data-shbusy') === '1';

      if (busy && !confirm(
            'Is till par pichle 10 minute mein bill bana hai — ' + who + ' abhi kaam kar raha hai.\n\n'
          + 'Abhi band karne se us ka chalta hua bill phans sakta hai.\n\nPhir bhi band karein?')) return;

      if (!confirm('Account ' + name + ' (' + who + ') band karna hai?\n\n'
                 + 'Closing parchi par likha jayega ke aap ne band kiya.')) return;

      /* Expected PEHLE dikhao, phir counted maango — wahi usool jo apni
         shift par hai. Ulta karein to ginti karne wala expected dekh kar
         wahi likh deta hai aur farq kabhi pakra nahi jata. */
      var exp = req('shiftmgr-expected&id=' + encodeURIComponent(id));
      var expected = (exp && exp.ok) ? Number(exp.expected || 0) : null;
      var msg = 'Till mein maujood cash gin kar total likhein (PKR).';
      if (expected !== null) msg = 'Expected in till: ' + money(expected) + '\n\n' + msg;
      var v = prompt(msg, '');
      if (v === null) return;

      var res = req('shiftmgr-close', {
        id: id,
        counted: Number(v || 0),
        note: 'Closed by admin'
      });
      if (!res.ok && res.code === 'OPEN_BILLS') { alert(res.message); return; }   /* V200 */
      if (!res.ok) { toast(res.message || 'Could not close this till', true); return; }

      var d = Number(res.variance || 0);
      alert('Account ' + name + ' (' + who + ')'
          + '\n--------------------------------'
          + '\nOpening float      ' + money(res.opening)
          + '\nCash sales       + ' + money(res.cash_sales)
          + '\nCash expenses    - ' + money(res.cash_expenses)
          + '\n--------------------------------'
          + '\nExpected in till   ' + money(res.expected)
          + '\nYou counted        ' + money(res.counted)
          + '\n--------------------------------'
          + '\n' + (Math.abs(d) < 1 ? 'BALANCED' : (d > 0 ? 'CASH OVER' : 'CASH SHORT'))
          + '           ' + (d > 0 ? '+' : '') + money(d));
      window.open('/api.php?action=shiftmgr-report-pdf&id=' + encodeURIComponent(id), '_blank');
      toast(res.message || 'Till closed');
      shiftPage();
    });

    var ob = document.getElementById('shOpen');
    if (ob) ob.onclick = function () {
      var v = prompt('Opening cash in the till (PKR):', '0');
      if (v === null) return;
      var res = req('shiftmgr-open', { opening_cash: Number(v || 0) });
      if (!res.ok) { toast(res.message || 'Could not open shift', true); return; }
      toast(res.message); shiftPage();
    };

    var cb = document.getElementById('shClose');
    if (cb) cb.onclick = function () {
      var exp = req('shiftmgr-expected&id=' + encodeURIComponent(open.id));
      var expected = (exp && exp.ok) ? Number(exp.expected || 0) : null;
      /* Expected pehle DIKHATE hain, phir counted maangte hain — yehi
         tareeqa cash chori pakarta hai. Ulta karein to cashier expected
         dekh kar wahi likh deta hai. */
      var msg = 'Count the cash in the till and enter the total (PKR).';
      var v = prompt(msg, '');
      if (v === null) return;
      var res = req('shiftmgr-close', { id: open.id, counted: Number(v || 0) });
      if (!res.ok && res.code === 'OPEN_BILLS') { alert(res.message); return; }   /* V200 */
      if (!res.ok) { toast(res.message || 'Could not close shift', true); return; }
      /* V173 — poora hisaab dikhao, sirf natija nahi. "CASH SHORT 600"
         apne aap mein ek bemani ilzaam hai; yeh nazar aana chahiye ke
         number bana kaise hai. */
      var v = Number(res.variance || 0);
      alert('Opening float      ' + money(res.opening)
          + '\nCash sales       + ' + money(res.cash_sales)
          + '\nCash expenses    - ' + money(res.cash_expenses)
          + '\n--------------------------------'
          + '\nExpected in till   ' + money(res.expected)
          + '\nYou counted        ' + money(res.counted)
          + '\n--------------------------------'
          + '\n' + (Math.abs(v) < 1 ? 'BALANCED' : (v > 0 ? 'CASH OVER' : 'CASH SHORT'))
          + '           ' + (v > 0 ? '+' : '') + money(v));
      toast(res.message);
      /* Shift close hote hi closing report khud khul jati hai — cashier
         ko yaad rakhna na pare, aur raat ko counter par hamesha ek
         kaghaz nikle. */
      window.open('/api.php?action=shiftmgr-report-pdf&id=' + encodeURIComponent(open.id), '_blank');
      shiftPage();
    };
  }

  /* ==================== RUNNING ORDERS ==================== */
  function ordersPage() {
    var r = req('running-orders');
    if (!r || !r.ok) { replace(panel('Running orders', '', '<div style="padding:18px" class="hint">'
      + esc((r && r.message) || 'Could not load orders') + '</div>')); return; }

    var rows = r.orders || [];
    var total = rows.reduce(function (a, x) { return a + Number(x.amount || 0); }, 0);
    var head = '<div class="note" style="margin:12px">' + rows.length + ' open bill(s) &middot; '
             + 'value <b>' + money(total) + '</b></div>';

    replace(panel('Running Orders', 'Bills that are still open on the POS',
      head + table([
        { l: 'Bill', k: 'bill' },
        { l: 'Mode', k: 'mode' },
        { l: 'Table', f: function (x) { return esc(x.table || '-'); } },
        { l: 'Waiter', f: function (x) { return esc(x.waiter || '-'); } },
        { l: 'Items', n: 1, k: 'items' },
        { l: 'Open for', f: function (x) {
            var m = Number(x.open_min || 0);
            var s = m >= 60 ? (Math.floor(m / 60) + 'h ' + (m % 60) + 'm') : (m + 'm');
            return m >= 45 ? '<span style="color:#a3222d">' + s + '</span>' : s;
          } },
        { l: 'Amount', n: 1, f: function (x) { return money(x.amount); } }
      ], rows),
      '<button class="btn" id="ordRefresh">Refresh</button>'));

    var b = document.getElementById('ordRefresh');
    if (b) b.onclick = ordersPage;
  }

  /* ==================== VOID / REFUND ====================
     V226 — every bill can be opened ("View & refund"): its items, totals,
     payment and earlier refunds. Pick how many of each item come back,
     the reason, cash or card / online, stock back or not, the manager
     password -> refund + 80 mm refund slip. "Void whole bill" stays. */
  var VR_FIND = '';
  function vrCss() {
    if (document.getElementById('vrCss')) return;
    var st = document.createElement('style'); st.id = 'vrCss';
    st.textContent = '.vr-find{display:flex;align-items:center;gap:8px;height:38px;width:280px;max-width:100%;border:1px solid var(--line,#d8d2ca);border-radius:9px;padding:0 12px;background:#fff;box-sizing:border-box}'
      + '.vr-find input{border:0;outline:0;flex:1;min-width:0;font:inherit;font-size:13px;background:none}'
      + '.vr-tag{display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border-radius:999px;font-weight:600;font-size:12.5px}'
      + '.vr-tag i{width:6px;height:6px;border-radius:9px;background:currentColor}'
      + '.vr-Closed{background:#e7f6ec;color:#166534}.vr-Voided{background:#fde8e6;color:#a81c0c}.vr-Part{background:#fff4e0;color:#9a5b00}.vr-Refunded{background:#ececec;color:#413c38}'
      + '.vr-btns{display:flex;gap:8px;justify-content:flex-end}'
      + '.vr-ov{position:fixed;inset:0;z-index:80;background:rgba(24,20,17,.45);display:flex;align-items:flex-start;justify-content:center;padding:28px 16px;overflow:auto}'
      + '.vr-box{background:#fff;border-radius:16px;box-shadow:0 24px 60px rgba(0,0,0,.28);width:min(900px,100%);overflow:hidden}'
      + '.vr-hd{display:flex;gap:14px;align-items:flex-start;padding:18px 22px 14px;border-bottom:1px solid #efebe6}'
      + '.vr-hd h3{margin:2px 0 0;font-size:21px}.vr-k{font-size:11.5px;font-weight:700;color:#6b645e;text-transform:uppercase;letter-spacing:.06em}'
      + '.vr-meta{display:flex;flex-wrap:wrap;gap:6px 18px;margin-top:8px;font-size:13px;color:#413c38}'
      + '.vr-x{width:36px;height:36px;border:1px solid #e7e3dd;background:#fff;border-radius:9px;font-size:18px;color:#6b645e;cursor:pointer}'
      + '.vr-bd{padding:16px 22px;display:flex;flex-direction:column;gap:16px}'
      + '.vr-it{width:100%;border-collapse:separate;border-spacing:0;font-size:13.5px}'
      + '.vr-it th{text-align:left;padding:9px 12px;background:#faf9f7;color:#6b645e;font-size:11px;letter-spacing:.06em;text-transform:uppercase;border-bottom:1px solid #e7e3dd}'
      + '.vr-it td{padding:9px 12px;border-bottom:1px solid #efebe6;vertical-align:middle}.vr-it tr.on td{background:#fdf6f4}'
      + '.vr-it tfoot td{border-bottom:0;padding:5px 12px}.vr-it .r{text-align:right}.vr-it .c{text-align:center}'
      + '.vr-wrap{border:1px solid #e7e3dd;border-radius:12px;overflow:auto}'
      + '.vr-q{display:inline-flex;align-items:center;gap:6px}.vr-q button{width:32px;height:32px;border:1px solid #d8d2ca;background:#fff;border-radius:8px;font-size:16px;font-weight:700;cursor:pointer}'
      + '.vr-q .all{width:auto;padding:0 10px;font-size:12px;font-weight:600}.vr-q b{min-width:32px;text-align:center;font-size:15px}'
      + '.vr-two{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}'
      + '.vr-lbl{font-size:12.5px;font-weight:700;margin-bottom:8px}'
      + '.vr-chips{display:flex;flex-wrap:wrap;gap:8px}.vr-chip{height:34px;padding:0 12px;border-radius:999px;font-size:12.5px;font-weight:600;border:1px solid #d8d2ca;background:#fff;color:#1b1917;cursor:pointer}'
      + '.vr-chip.on{background:#1b1917;border-color:#1b1917;color:#fff}'
      + '.vr-in{display:block;width:100%;box-sizing:border-box;margin-top:5px;height:38px;border:1px solid #d8d2ca;border-radius:9px;padding:0 12px;font:inherit;font-size:13px}'
      + '.vr-f{display:block;margin-top:10px;font-size:12.5px;font-weight:600;color:#413c38}'
      + '.vr-ck{display:flex;gap:10px;align-items:flex-start;margin-top:12px;font-size:13px;cursor:pointer}.vr-ck input{width:18px;height:18px;margin:1px 0 0}'
      + '.vr-ck small{display:block;color:#6b645e;font-size:12.5px}'
      + '.vr-prev{border:1px solid #efebe6;border-radius:12px;padding:10px 14px;font-size:13px;color:#6b645e}.vr-prev div{padding:3px 0}'
      + '.vr-ft{display:flex;gap:10px;align-items:center;padding:14px 22px;border-top:1px solid #efebe6;background:#faf9f7;position:sticky;bottom:0}'
      + '.vr-ft .amt{flex:1;min-width:0}.vr-ft .amt b{display:block;font-size:21px}.vr-ft .amt small{color:#6b645e;font-size:12px}'
      + '.vr-ft .btn{height:42px}.vr-red{color:#a81c0c!important;border-color:#f4c9c1!important}'
      + '@media(max-width:700px){.vr-two{grid-template-columns:1fr}.vr-ft{flex-wrap:wrap}}';
    document.head.appendChild(st);
  }
  function vrTag(s) {
    var c = s === 'Part refunded' ? 'Part' : s;
    return '<span class="vr-tag vr-' + esc(c) + '"><i></i>' + esc(s) + '</span>';
  }
  function voidPage() {
    vrCss();
    var r = req('void-log' + (VR_FIND ? ('&q=' + encodeURIComponent(VR_FIND)) : ''));
    if (!r || !r.ok) { replace(panel('Void / Refund', '', '<div style="padding:18px" class="hint">'
      + esc((r && r.message) || 'Could not load bills') + '</div>')); return; }

    var rows = r.rows || [];
    replace(panel('Void / Refund', VR_FIND ? ('Bills matching "' + VR_FIND + '" (any date)') : 'Last 7 days of closed and voided bills',
      table([
        { l: 'Date', k: 'date' },
        { l: 'Bill', k: 'bill' },
        { l: 'Cashier', f: function (x) { return esc(x.cashier); } },
        { l: 'Amount', n: 1, f: function (x) { return money(x.amount); } },
        { l: 'Status', f: function (x) { return vrTag(x.status); } },
        { l: 'Reason', f: function (x) {
            return esc(x.reason || (x.refunded > 0 ? ('Refunded ' + money(x.refunded)) : '-'));
          } },
        { l: '', f: function (x) {
            var v = '<button class="btn sm" data-vrview="' + esc(x.id) + '">' + (x.status === 'Voided' ? 'View' : 'View &amp; refund') + '</button>';
            if (x.status === 'Closed') v += '<button class="btn sm danger" data-void="' + esc(x.id) + '" data-bill="' + esc(x.bill) + '">Void</button>';
            return '<span class="vr-btns">' + v + '</span>';
          } }
      ], rows),
      '<span style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><label class="vr-find"><span aria-hidden="true">&#128269;</span><input id="vrFind" placeholder="Find bill no. (any date)" value="' + esc(VR_FIND) + '"></label>'
      + (VR_FIND ? '<button class="btn" id="vrClear">Last 7 days</button>' : '') + '</span>'));

    var f = document.getElementById('vrFind');
    if (f) f.onkeydown = function (e) { if (e.key === 'Enter') { VR_FIND = f.value.trim(); voidPage(); } };
    var c = document.getElementById('vrClear');
    if (c) c.onclick = function () { VR_FIND = ''; voidPage(); };

    if (host().__vrBound) return;
    host().__vrBound = true;
    host().addEventListener('click', function (e) {
      var v = e.target.closest('[data-vrview]');
      if (v) { vrOpen(v.getAttribute('data-vrview')); return; }
      var b = e.target.closest('[data-void]');
      if (!b) return;
      vrVoid(b.getAttribute('data-void'), b.getAttribute('data-bill'));
    });
  }
  /* Bill DELETE nahi hota — VOID hota hai, wajah aur manager password
     ke saath. Bill number history mein rehta hai aur stock wapas aata
     hai (DeleteService::voidOrder). */
  function vrVoid(id, bill, after) {
    var reason = prompt('Why is bill ' + bill + ' being voided?');
    if (reason === null || !reason.trim()) { toast('A reason is required', true); return; }
    var pw = prompt('Manager password:');
    if (pw === null || !pw) { toast('Manager password is required', true); return; }
    var res = req('order-void', { id: id, reason: reason, manager_password: pw });
    if (!res.ok) { toast(res.message || 'Could not void the bill', true); return; }
    toast(res.message || 'Bill voided'); if (after) after(); voidPage();
  }
  function vrOpen(id) {
    var r = req('refund-bill&id=' + encodeURIComponent(id));
    if (!r || !r.ok) { toast((r && r.message) || 'Could not open the bill', true); return; }
    var B = r.bill, S = { rq: {}, reason: '', method: 'CASH' };
    var canRefund = (B.status === 'CLOSED' || B.status === 'PAID') && B.left_total > 0.5;
    var ov = document.createElement('div'); ov.className = 'vr-ov';
    function close() { ov.remove(); document.removeEventListener('keydown', onKey); }
    function onKey(e) { if (e.key === 'Escape') close(); }
    document.addEventListener('keydown', onKey);
    var stTxt = B.status === 'VOID' ? 'Voided' : (B.refunded_total <= 0 ? 'Closed' : (B.left_total <= 0.5 ? 'Refunded' : 'Part refunded'));
    var rows = B.items.map(function (it, i) {
      return '<tr data-i="' + i + '"><td><b style="font-weight:600">' + esc(it.name) + '</b>'
        + (it.note ? '<small style="display:block;color:#6b645e">' + esc(it.note) + '</small>' : '')
        + (it.refunded > 0 ? '<small style="display:block;color:#a81c0c">' + it.refunded + ' refunded before</small>' : '') + '</td>'
        + '<td class="c">' + it.qty + '</td><td class="r">' + money(it.price) + '</td><td class="r">' + money(it.amount) + '</td>'
        + '<td class="c">' + (canRefund && it.left > 0
            ? '<span class="vr-q"><button type="button" data-d="-1" aria-label="Less">&minus;</button><b data-n>0</b>'
              + '<button type="button" data-d="1" aria-label="More">+</button><button type="button" class="all" data-all>All</button></span>'
            : '<span style="color:#a8a29c">' + (it.left > 0 ? '—' : 'all refunded') + '</span>') + '</td></tr>';
    }).join('');
    function tf(l, v, bold) { return '<tr><td' + (bold ? ' style="font-weight:800"' : ' style="color:#6b645e"') + '>' + l + '</td><td><br></td><td><br></td><td class="r"' + (bold ? ' style="font-weight:800"' : '') + '>' + v + '</td><td><br></td></tr>'; }
    var foot = tf('Subtotal', money(B.subtotal))
      + (B.discount ? tf('Discount', '&minus;' + money(B.discount)) : '')
      + (B.service ? tf('Service', money(B.service)) : '')
      + (B.delivery ? tf('Delivery', money(B.delivery)) : '')
      + (B.tax ? tf('Sales tax', money(B.tax)) : '')
      + tf('Total paid', money(B.total), true)
      + (B.refunded_total > 0 ? tf('Refunded', '&minus;' + money(B.refunded_total)) + tf('Bill now', money(B.left_total), true) : '');
    var prev = B.refunds.length ? B.refunds.map(function (x) {
        return '<div><b style="color:#1b1917">' + esc(x.no) + '</b> · ' + esc(x.at) + ' · Rs ' + money(x.total)
          + ' (' + (x.method === 'CASH' ? 'cash' : 'card / online') + ') · ' + esc(x.items) + ' · ' + esc(x.reason)
          + (x.by ? ' · approved by ' + esc(x.by) : '') + '</div>';
      }).join('') : ' — none';
    ov.innerHTML = '<div class="vr-box" role="dialog" aria-label="Bill ' + esc(B.bill_no) + '">'
      + '<div class="vr-hd"><div style="flex:1;min-width:0"><div class="vr-k">Bill</div>'
        + '<h3>' + esc(B.bill_raw || B.bill_no) + ' ' + vrTag(stTxt) + '</h3>'
        + '<div class="vr-meta"><span>' + esc(B.at) + '</span><span>Cashier <b>' + esc(B.cashier) + '</b></span>'
        + (B.mode ? '<span>' + esc(B.mode.replace(/_/g, ' ').toLowerCase().replace(/^./, function (m) { return m.toUpperCase(); })) + (B.table ? ' · ' + esc(B.table) : '') + '</span>' : '')
        + (B.paid_by ? '<span>Paid <b>' + esc(B.paid_by) + '</b></span>' : '')
        + (B.account ? '<span>Account <b>' + esc(B.account) + '</b> (' + (B.account_open ? 'open' : 'closed') + ')</span>' : '') + '</div></div>'
        + '<button class="btn" id="vrPrint">Print copy</button><button class="vr-x" id="vrX" aria-label="Close">&times;</button></div>'
      + '<div class="vr-bd">'
        + '<div class="vr-wrap"><table class="vr-it"><thead><tr><th style="width:38%">Item</th><th class="c" style="width:9%">Qty</th>'
        + '<th class="r" style="width:12%">Price</th><th class="r" style="width:13%">Amount</th><th class="c" style="width:28%">Refund qty</th></tr></thead>'
        + '<tbody>' + rows + '</tbody><tfoot>' + foot + '</tfoot></table></div>'
        + (canRefund ? ('<div class="vr-two"><div><div class="vr-lbl">Reason</div><div class="vr-chips" id="vrReason">'
            + ['Wrong item', 'Quality', 'Customer cancelled', 'Other'].map(function (x) { return '<button type="button" class="vr-chip" data-reason="' + x + '">' + x + '</button>'; }).join('')
            + '</div><label class="vr-f">Note (optional)<input class="vr-in" id="vrNote" maxlength="300" placeholder="e.g. Karahi was cold"></label></div>'
          + '<div><div class="vr-lbl">Money back as</div><div class="vr-chips" id="vrMethod">'
            + '<button type="button" class="vr-chip on" data-m="CASH">Cash back</button><button type="button" class="vr-chip" data-m="CARD">Card / online back</button></div>'
            + '<label class="vr-ck"><input type="checkbox" id="vrStock"><span><b>Put items back in stock</b><small>Leave off for cooked food that is thrown away</small></span></label>'
            + '<label class="vr-f">Manager password<input class="vr-in" id="vrPw" type="password" autocomplete="off"></label></div></div>') : '')
        + '<div class="vr-prev"><b style="color:#1b1917">Earlier refunds on this bill</b>' + prev + '</div>'
      + '</div>'
      + '<div class="vr-ft"><div class="amt"><span class="vr-k">Refund</span><b id="vrAmt">' + (canRefund ? 'Pick items above' : '—') + '</b>'
        + '<small id="vrSub">' + (canRefund ? 'Use + to choose what comes back' : (B.status === 'VOID' ? 'This bill is voided' : 'Nothing left to refund')) + '</small></div>'
        + (B.status !== 'VOID' && B.refunded_total <= 0 ? '<button class="btn vr-red" id="vrVoid">Void whole bill</button>' : '')
        + (canRefund ? '<button class="btn primary" id="vrGo" disabled>Refund</button>' : '<button class="btn" id="vrClose">Close</button>')
      + '</div></div>';
    document.body.appendChild(ov);
    ov.addEventListener('click', function (e) { if (e.target === ov) close(); });
    function $o(q) { return ov.querySelector(q); }
    $o('#vrX').onclick = close;
    if ($o('#vrClose')) $o('#vrClose').onclick = close;
    $o('#vrPrint').onclick = function () { vrPrintCopy(B); };
    if ($o('#vrVoid')) $o('#vrVoid').onclick = function () { vrVoid(B.id, B.bill_no, close); };
    if (!canRefund) return;

    /* Refund preview: the same share of the bill as the server works out. */
    function calc() {
      var base = 0, n = 0, leftAfter = 0;
      B.items.forEach(function (it, i) {
        var q = S.rq[i] || 0; n += q;
        base += (it.qty > 0 ? it.amount / it.qty : it.price) * q;
        leftAfter += Math.max(0, it.left - q);
      });
      if (!n) return { n: 0, total: 0 };
      if (leftAfter <= 1e-6) return { n: n, total: Math.round((B.left_total) * 100) / 100 };
      var ratio = B.subtotal > 0 ? Math.min(1, base / B.subtotal) : 0;
      return { n: n, total: Math.round((B.total - (B.delivery || 0)) * ratio * 100) / 100 };
    }
    function draw() {
      B.items.forEach(function (it, i) {
        var tr = $o('tr[data-i="' + i + '"]'); if (!tr) return;
        var q = S.rq[i] || 0; tr.classList.toggle('on', q > 0);
        var nb = tr.querySelector('[data-n]'); if (nb) { nb.textContent = q; nb.style.color = q > 0 ? '#a81c0c' : '#a8a29c'; }
      });
      [].forEach.call(ov.querySelectorAll('[data-reason]'), function (b) { b.classList.toggle('on', b.getAttribute('data-reason') === S.reason); });
      [].forEach.call(ov.querySelectorAll('[data-m]'), function (b) { b.classList.toggle('on', b.getAttribute('data-m') === S.method); });
      var c = calc();
      $o('#vrAmt').textContent = c.n ? ('Rs ' + money(c.total)) : 'Pick items above';
      $o('#vrSub').textContent = c.n ? (c.n + (c.n === 1 ? ' item' : ' items') + ' · tax and discount shared out the same as the bill') : 'Use + to choose what comes back';
      var go = $o('#vrGo'); go.disabled = !c.n;
      go.textContent = c.n ? ('Refund Rs ' + money(c.total) + ' · print slip') : 'Refund';
    }
    ov.addEventListener('click', function (e) {
      var tr = e.target.closest('tr[data-i]');
      if (tr && e.target.closest('.vr-q')) {
        var i = +tr.getAttribute('data-i'), it = B.items[i], q = S.rq[i] || 0;
        if (e.target.closest('[data-all]')) q = it.left;
        else { var d = e.target.closest('[data-d]'); if (!d) return; q += +d.getAttribute('data-d'); }
        S.rq[i] = Math.max(0, Math.min(it.left, q)); draw(); return;
      }
      var rs = e.target.closest('[data-reason]'); if (rs) { S.reason = rs.getAttribute('data-reason'); draw(); return; }
      var m = e.target.closest('[data-m]'); if (m) { S.method = m.getAttribute('data-m'); draw(); }
    });
    draw();
    $o('#vrGo').onclick = function () {
      var lines = []; B.items.forEach(function (it, i) { if (S.rq[i] > 0) lines.push({ id: it.id, qty: S.rq[i] }); });
      if (!lines.length) return;
      if (!S.reason) { toast('Choose a reason', true); return; }
      var pw = $o('#vrPw').value; if (!pw) { toast('Manager password is required', true); $o('#vrPw').focus(); return; }
      this.disabled = true;
      var res = req('refund-create', { id: B.id, lines: lines, reason: S.reason, note: $o('#vrNote').value.trim(),
        method: S.method, restock: $o('#vrStock').checked ? 1 : 0, manager_password: pw, print: 1 });
      this.disabled = false;
      if (!res || !res.ok) { toast((res && res.message) || 'Could not refund', true); return; }
      toast(res.message || 'Refunded');
      if (!(res.print && res.print.printed)) vrPrintLines(res.slip || [], res.refund_no);
      close(); voidPage();
    };
  }
  /* Printing here (no bill printer reachable): same lines, 80 mm page. */
  function vrPrintLines(L, title) {
    var h = L.map(function (l) {
      if (l.sep) return '<div style="border-top:1px dashed #000;margin:6px 0"></div>';
      var st = (l.b ? 'font-weight:700;' : '') + (l.h ? 'font-size:15px;' : '');
      if (l.lr) return '<div style="display:flex;justify-content:space-between;gap:8px;' + st + '"><span>' + esc(l.lr[0]) + '</span><span>' + esc(l.lr[1]) + '</span></div>';
      return '<div style="' + st + (l.a === 'C' ? 'text-align:center' : '') + '">' + esc(l.t) + '</div>';
    }).join('');
    var f = document.createElement('iframe'); f.style.cssText = 'position:fixed;width:0;height:0;border:0;right:0;bottom:0';
    document.body.appendChild(f);
    var d = f.contentWindow.document;
    d.open(); d.write('<!doctype html><html><head><title>' + esc(title || 'Refund') + '</title><style>@page{size:80mm auto;margin:3mm}body{font:12px/1.45 monospace;margin:0;width:72mm}</style></head><body>' + h + '</body></html>'); d.close();
    setTimeout(function () { try { f.contentWindow.focus(); f.contentWindow.print(); } catch (e) {} setTimeout(function () { f.remove(); }, 60000); }, 200);
  }
  function vrPrintCopy(B) {
    var L = [{ t: 'BILL COPY', a: 'C', b: 1, h: 1 }, { t: B.bill_no, a: 'C' }, { sep: 1 },
      { lr: ['Date', B.at] }, { lr: ['Cashier', B.cashier] }, { sep: 1 }];
    B.items.forEach(function (it) { L.push({ lr: [it.qty + ' x ' + it.name, money(it.amount)] }); });
    L.push({ sep: 1 }, { lr: ['Subtotal', money(B.subtotal)] });
    if (B.discount) L.push({ lr: ['Discount', '-' + money(B.discount)] });
    if (B.service) L.push({ lr: ['Service', money(B.service)] });
    if (B.delivery) L.push({ lr: ['Delivery', money(B.delivery)] });
    if (B.tax) L.push({ lr: ['Sales tax', money(B.tax)] });
    L.push({ lr: ['TOTAL', money(B.total)], b: 1 });
    if (B.refunded_total > 0) L.push({ lr: ['Refunded', '-' + money(B.refunded_total)] }, { lr: ['Bill now', money(B.left_total)], b: 1 });
    vrPrintLines(L, 'Bill ' + B.bill_no);
  }

  /* ==================== STOCK TRANSFER ==================== */
  function transferPage() {
    var r = req('transfer-list');
    if (!r || !r.ok) { replace(panel('Stock Transfer', '', '<div style="padding:18px" class="hint">'
      + esc((r && r.message) || 'Could not load transfers') + '</div>')); return; }
    replace(panel('Stock Transfer', 'Stock moved between branches',
      table([
        { l: 'Reference', k: 'ref' }, { l: 'Date', k: 'date' },
        { l: 'From', f: function (x) { return esc(x.from); } },
        { l: 'To', f: function (x) { return esc(x.to); } },
        { l: 'Items', n: 1, k: 'lines' },
        { l: 'By', f: function (x) { return esc(x.by); } },
        { l: 'Status', f: function (x) { return '<span class="tag green">' + esc(x.status) + '</span>'; } }
      ], r.rows || []),
      '<button class="btn primary" id="trNew">New transfer</button>'));

    var b = document.getElementById('trNew');
    if (b) b.onclick = function () {
      alert('To move stock between branches, open the branch that HAS the stock, '
          + 'then choose the item and quantity.\n\n'
          + 'This screen shows every transfer and the stock moves on both sides.');
    };
  }

  /* ==================== PHYSICAL STOCK COUNT ==================== */
  function countPage() {
    var r = req('count-list');
    if (!r || !r.ok) { replace(panel('Physical Stock Count', '', '<div style="padding:18px" class="hint">'
      + esc((r && r.message) || 'Could not load counts') + '</div>')); return; }
    replace(panel('Physical Stock Count', 'Shelf counts and the adjustments they made',
      table([
        { l: 'Reference', k: 'ref' }, { l: 'Location', f: function (x) { return esc(x.location); } },
        { l: 'Started', k: 'started' }, { l: 'Completed', f: function (x) { return esc(x.done || '-'); } },
        { l: 'Items', n: 1, k: 'lines' }, { l: 'By', f: function (x) { return esc(x.by); } },
        { l: 'Status', f: function (x) { return '<span class="tag green">' + esc(x.status) + '</span>'; } }
      ], r.rows || [])));
  }

  /* ==================== ACCOUNTING / CASH ==================== */
  function cashPage() {
    var r = req('cash-book');
    if (!r || !r.ok) { replace(panel('Accounting / Cash', '', '<div style="padding:18px" class="hint">'
      + esc((r && r.message) || 'Could not load the cash book') + '</div>')); return; }
    var rows = r.rows || [];
    var t = rows.reduce(function (a, x) {
      a.ci += +x.cash_in || 0; a.ka += +x.card_in || 0; a.co += +x.cash_out || 0; a.n += +x.net || 0; return a;
    }, { ci: 0, ka: 0, co: 0, n: 0 });

    replace(panel('Accounting / Cash', 'Money in and out, ' + esc(r.from) + ' to ' + esc(r.to),
      '<div class="note" style="margin:12px">Cash in <b>' + money(t.ci) + '</b> &middot; '
      + 'Card / online <b>' + money(t.ka) + '</b> &middot; Expenses <b>' + money(t.co) + '</b> &middot; '
      + 'Net <b>' + money(t.n) + '</b></div>'
      + table([
        { l: 'Date', k: 'date' },
        { l: 'Cash in', n: 1, f: function (x) { return money(x.cash_in); } },
        { l: 'Card / online', n: 1, f: function (x) { return money(x.card_in); } },
        { l: 'Expenses', n: 1, f: function (x) { return money(x.cash_out); } },
        { l: 'Net', n: 1, f: function (x) {
            var v = +x.net || 0;
            return '<span style="' + (v < 0 ? 'color:#a3222d' : '') + '">' + money(v) + '</span>';
          } }
      ], rows)));
  }

  /* ==================== ONLINE ORDERS ==================== */
  function onlinePage() {
    var r = req('online-orders');
    if (!r || !r.ok) { replace(panel('Online Orders', '', '<div style="padding:18px" class="hint">'
      + esc((r && r.message) || 'Could not load orders') + '</div>')); return; }
    replace(panel('Online Orders', 'Delivery and QR orders from the last 3 days',
      table([
        { l: 'Bill', k: 'bill' }, { l: 'Source', k: 'source' }, { l: 'Mode', k: 'mode' },
        { l: 'Customer', f: function (x) { return esc(x.customer) + (x.phone ? ' <span class="hint">' + esc(x.phone) + '</span>' : ''); } },
        { l: 'Rider', f: function (x) { return esc(x.rider || '-'); } },
        { l: 'When', k: 'at' },
        { l: 'Amount', n: 1, f: function (x) { return money(x.amount); } },
        { l: 'Status', f: function (x) {
            var d = x.delivery || x.status;
            return '<span class="tag ' + (String(d).toUpperCase() === 'DELIVERED' ? 'green' : 'info') + '">' + esc(d) + '</span>';
          } }
      ], r.rows || []),
      '<button class="btn" id="onRefresh">Refresh</button>'));
    var b = document.getElementById('onRefresh'); if (b) b.onclick = onlinePage;
  }

  /* ==================== NOTIFICATIONS ==================== */
  function notifyPage() {
    var r = req('notification-log');
    if (!r || !r.ok) { replace(panel('WhatsApp / Notifications', '', '<div style="padding:18px" class="hint">'
      + esc((r && r.message) || 'Could not load messages') + '</div>')); return; }
    var rows = r.rows || [];
    var failed = rows.filter(function (x) { return String(x.status).toUpperCase() === 'FAILED'; }).length;
    replace(panel('WhatsApp / Notifications', 'Messages the system tried to send',
      (failed ? '<div class="note" style="margin:12px;background:var(--danger-soft);color:var(--danger)">'
        + failed + ' message(s) failed to send.</div>' : '')
      + table([
        { l: 'When', k: 'when' }, { l: 'Channel', k: 'channel' },
        { l: 'To', f: function (x) { return esc(x.to); } },
        { l: 'Template', f: function (x) { return esc(x.template); } },
        { l: 'Tries', n: 1, k: 'attempts' },
        { l: 'Status', f: function (x) {
            var st = String(x.status).toUpperCase();
            return '<span class="tag ' + (st === 'SENT' ? 'green' : (st === 'FAILED' ? 'red' : 'info')) + '">'
              + esc(x.status) + '</span>';
          } },
        { l: 'Error', f: function (x) { return esc(x.error || ''); } }
      ], rows)));
  }

  /* ==================== CLOSING HISTORY ====================
     Agar automatic print band ho gaya, printer khali tha, ya kaghaz
     khatam — purani closing report dobara chhapni chahiye. Cashier
     sirf APNI dekhta hai; yeh filter server par lagta hai. */
  function closingPage() {
    var f = document.getElementById('chFrom'), t = document.getElementById('chTo');
    var qs = (f && f.value ? '&from=' + encodeURIComponent(f.value) : '')
           + (t && t.value ? '&to=' + encodeURIComponent(t.value) : '');
    var r = req('closing-history' + qs);
    if (!r || !r.ok) { replace(panel('Closing history', '', '<div style="padding:18px" class="hint">'
      + esc((r && r.message) || 'Could not load closing history') + '</div>')); return; }

    var rows = r.rows || [];
    var tools = '<label class="field" style="margin:0"><span>From</span>'
      + '<input type="date" id="chFrom" value="' + esc(r.from) + '"></label>'
      + '<label class="field" style="margin:0"><span>To</span>'
      + '<input type="date" id="chTo" value="' + esc(r.to) + '"></label>'
      + '<button class="btn" id="chGo">Show</button>';

    replace(panel('Shift Closing History',
      r.can_see_all ? 'All cashiers' : 'Your own closings only',
      table([
        { l: 'Reference', k: 'ref' },
        { l: 'Date', k: 'date' },
        { l: 'Cashier', f: function (x) { return esc(x.cashier); } },
        { l: 'Counter', f: function (x) { return esc(x.counter || '-'); } },
        { l: 'Closed', k: 'closed' },
        { l: 'Invoices', n: 1, k: 'invoices' },
        { l: 'Sales', n: 1, f: function (x) { return money(x.sales); } },
        { l: 'Variance', n: 1, f: function (x) {
            var v = Number(x.variance || 0);
            return '<span style="' + (v === 0 ? '' : (v < 0 ? 'color:#a3222d' : 'color:#b3541e')) + '">'
              + (v > 0 ? '+' : '') + money(v) + '</span>';
          } },
        /* V204 — band hone ke baad void hue bill */
        { l: 'Void after close', n: 1, f: function (x) {
            var v = Number(x.void_after || 0);
            return v ? '<span style="color:#a3222d" title="Bills voided after this account was closed">- ' + money(v) + '</span>' : '-';
          } },
        { l: '', f: function (x) {
            return '<button class="btn sm" data-chprint="' + esc(x.id) + '">Print</button>'
              + (x.saved ? '' : ' <span class="hint" title="This shift was closed on an older build, so the report is rebuilt from live data">rebuilt</span>');
          } }
      ], rows), tools));

    var g = document.getElementById('chGo');
    if (g) g.onclick = closingPage;
    host().addEventListener('click', function (e) {
      var b = e.target.closest('[data-chprint]');
      if (!b) return;
      /* V187 — purani shift ka reprint: hamesha DUPLICATE. */
      window.open('/api.php?action=shiftmgr-report-pdf&dup=1&id='
        + encodeURIComponent(b.getAttribute('data-chprint')), '_blank');
    });
  }

  /* ==================== ACTIVITY LOG ====================
     Sirf Owner/Manager. Yeh record MUSTAQIL hai — koi UI se ise badal
     ya mita nahi sakta. */
  function auditPage() {
    var q = document.getElementById('alQ'), a = document.getElementById('alAct');
    var qs = (q && q.value ? '&q=' + encodeURIComponent(q.value) : '')
           + (a && a.value ? '&action=' + encodeURIComponent(a.value) : '');
    var r = req('activity-log' + qs);
    if (!r || !r.ok) { replace(panel('User Activity Log', '',
      '<div style="padding:18px" class="hint">' + esc((r && r.message) || 'Not permitted') + '</div>')); return; }

    var acts = r.actions || [];
    var tools = '<input id="alQ" placeholder="Search user or record" style="height:36px;padding:0 10px;'
      + 'border:1px solid var(--line);border-radius:8px" value="' + esc(q ? q.value : '') + '">'
      + '<select id="alAct"><option value="">All actions</option>'
      + acts.map(function (x) { return '<option value="' + esc(x) + '">' + esc(x) + '</option>'; }).join('')
      + '</select><button class="btn" id="alGo">Search</button>';

    replace(panel('User Activity Log', esc(r.from) + ' to ' + esc(r.to) + ' \u00b7 read-only',
      table([
        { l: 'When', f: function (x) { return esc(String(x.created_at).slice(0, 19)); } },
        { l: 'User', f: function (x) { return esc(x.username) + ' <span class="hint">' + esc(x.role_name || '') + '</span>'; } },
        { l: 'Action', f: function (x) { return '<span class="tag">' + esc(x.action) + '</span>'; } },
        { l: 'Module', f: function (x) { return esc(x.module || '-'); } },
        { l: 'Record', f: function (x) { return esc(x.record_label || '-'); } },
        { l: 'Details', f: function (x) {
            var d = x.description || '';
            if (x.old_value || x.new_value) d += (d ? ' \u00b7 ' : '') + esc(x.old_value || '') + ' \u2192 ' + esc(x.new_value || '');
            return d || '-';
          } }
      ], r.rows || []), tools));

    var g = document.getElementById('alGo');
    if (g) g.onclick = auditPage;
    var qq = document.getElementById('alQ');
    if (qq) qq.onkeydown = function (e) { if (e.key === 'Enter') auditPage(); };
    if (a) document.getElementById('alAct').value = a.value;
  }

  /* ==================== PURCHASE ORDERS ====================
     Ab tak sirf GRN tha ("maal aa gaya"). Supplier ko order bhejne ka
     rasta nahi tha, aur na yeh pata chalta tha ke kya mangwaya hua hai
     magar aaya nahi. */
  function poPage() {
    var r = req('po-list');
    if (!r || !r.ok) { replace(panel('Purchase Orders', '', '<div style="padding:18px" class="hint">'
      + esc((r && r.message) || 'Could not load purchase orders') + '</div>')); return; }
    var rows = r.rows || [];
    var open = rows.filter(function (x) { return x.status !== 'Received' && x.status !== 'Cancelled'; });

    replace(panel('Purchase Orders', open.length + ' order(s) still awaiting delivery',
      table([
        { l: 'PO', k: 'po_no' },
        { l: 'Supplier', f: function (x) { return esc(x.supplier); } },
        { l: 'Ordered', k: 'date' },
        { l: 'Expected', f: function (x) { return esc(x.expected || '-'); } },
        { l: 'Items', n: 1, k: 'items' },
        { l: 'Received', f: function (x) {
            var pc = x.ordered > 0 ? Math.round(x.received / x.ordered * 100) : 0;
            return pc + '%';
          } },
        { l: 'Amount', n: 1, f: function (x) { return money(x.amount); } },
        { l: 'Status', f: function (x) {
            var t = x.status === 'Received' ? 'green' : (x.status === 'Cancelled' ? 'red' : 'info');
            return '<span class="tag ' + t + '">' + esc(x.status) + '</span>';
          } },
        { l: '', f: function (x) {
            return (x.status === 'Received' || x.status === 'Cancelled') ? ''
              : '<button class="btn sm danger" data-pocancel="' + esc(x.id) + '" data-no="' + esc(x.po_no) + '">Cancel</button>';
          } }
      ], rows),
      '<button class="btn primary" id="poNew">New purchase order</button>'));

    var nb = document.getElementById('poNew');
    if (nb) nb.onclick = poNew;

    host().addEventListener('click', function (e) {
      var b = e.target.closest('[data-pocancel]');
      if (!b) return;
      var why = prompt('Why is ' + b.getAttribute('data-no') + ' being cancelled?');
      if (why === null || !why.trim()) { toast('A reason is required', true); return; }
      var res = req('po-cancel', { id: b.getAttribute('data-pocancel'), reason: why });
      if (!res.ok) { toast(res.message || 'Could not cancel', true); return; }
      toast(res.message); poPage();
    });
  }

  function poNew() {
    var st = req('store-state');
    var s = (st && st.ok && st.state) ? st.state : {};
    var sup = s.suppliers || [], items = s.inventoryItems || [];
    if (!sup.length) { toast('Add a supplier first', true); return; }
    if (!items.length) { toast('Add inventory items first', true); return; }

    var ov = document.createElement('div'); ov.className = 'modal show';
    ov.innerHTML = '<div class="dialog" style="width:min(680px,96vw)">'
      + '<div class="dialog-head"><div><h3>New purchase order</h3>'
      + '<p>What to order, and from whom</p></div><button class="close" data-x>&times;</button></div>'
      + '<div class="dialog-body"><div class="form-grid">'
      + '<label class="field"><span>Supplier</span><select id="poSup">'
      + sup.map(function (x) { return '<option value="' + esc(x.id) + '">' + esc(x.name) + '</option>'; }).join('')
      + '</select></label>'
      + '<label class="field"><span>Expected date</span><input id="poExp" type="date"></label>'
      + '</div><div id="poLines" style="margin-top:12px"></div>'
      + '<button class="btn sm" id="poAdd" style="margin-top:8px">+ Add item</button>'
      + '</div><div class="dialog-foot"><button class="btn" data-x>Cancel</button>'
      + '<button class="btn primary" id="poSave">Create order</button></div></div>';
    document.body.appendChild(ov);
    ov.addEventListener('click', function (e) { if (e.target === ov || e.target.closest('[data-x]')) ov.remove(); });

    function addLine() {
      var d = document.createElement('div');
      d.className = 'po-line';
      d.style.cssText = 'display:flex;gap:8px;margin-bottom:8px;align-items:center';
      d.innerHTML = '<select class="poItem" style="flex:2">'
        + items.map(function (x) { return '<option value="' + esc(x.id) + '">' + esc(x.name) + '</option>'; }).join('')
        + '</select>'
        + '<input class="poQty" type="number" step="0.01" placeholder="Qty" style="flex:1">'
        + '<input class="poCost" type="number" step="0.01" placeholder="Unit cost" style="flex:1">'
        + '<button class="btn sm" data-rm>&times;</button>';
      d.querySelector('[data-rm]').onclick = function () { d.remove(); };
      document.getElementById('poLines').appendChild(d);
    }
    ov.querySelector('#poAdd').onclick = addLine;
    addLine();

    ov.querySelector('#poSave').onclick = function () {
      var lines = [].slice.call(ov.querySelectorAll('.po-line')).map(function (d) {
        return { item_id: d.querySelector('.poItem').value,
                 qty: Number(d.querySelector('.poQty').value || 0),
                 cost: Number(d.querySelector('.poCost').value || 0) };
      }).filter(function (l) { return l.qty > 0; });
      if (!lines.length) { toast('Add at least one item with a quantity', true); return; }
      var res = req('po-create', { supplier_id: ov.querySelector('#poSup').value,
                                   expected_date: ov.querySelector('#poExp').value, items: lines });
      if (!res.ok) { toast(res.message || 'Could not create the order', true); return; }
      toast(res.message); ov.remove(); poPage();
    };
  }

  /* ==================== BACKUP & RESTORE ====================
     Shift close par backup khud banta hai. Restore mojooda data par
     LIKH DETA HAI, is liye us par do rukawatein hain: business ka naam
     hu-ba-hu, aur pehle khud-ba-khud safety backup. */
  function backupPage() {
    var r = req('backup-list');
    if (!r || !r.ok) { replace(panel('Backup & Restore', '', '<div style="padding:18px" class="hint">'
      + esc((r && r.message) || 'Could not load backups') + '</div>')); return; }

    var rows = r.rows || [];
    var head = '<div class="note" style="margin:12px">'
      + 'Backups are saved to <b>' + esc(r.dir) + '</b>'
      + (r.writable ? '' : ' &mdash; <span style="color:var(--danger)">this folder is not writable, '
        + 'so backups are failing</span>')
      + '.<br>Automatic backup on shift close is <b>' + (r.auto ? 'ON' : 'OFF') + '</b>. '
      + 'Backups older than 60 days are removed by themselves.</div>';

    replace(panel('Backup & Restore', rows.length + ' backup(s) kept',
      head + table([
        { l: 'When', k: 'when' },
        { l: 'File', f: function (x) { return esc(x.file); } },
        { l: 'Reason', f: function (x) {
            var m = { SHIFT_CLOSE: 'Shift close', MANUAL: 'Manual', BEFORE_RESTORE: 'Before a restore' };
            return m[x.reason] || esc(x.reason);
          } },
        { l: 'Records', n: 1, k: 'records' },
        { l: 'Size', n: 1, f: function (x) { return Math.round((x.size || 0) / 1024) + ' KB'; } },
        { l: '', f: function (x) {
            if (!x.exists) return '<span class="hint">file missing</span>';
            return '<button class="btn sm" data-bdl="' + esc(x.file) + '">Download</button> '
                 + '<button class="btn sm danger" data-brs="' + esc(x.file) + '">Restore</button>';
          } }
      ], rows),
      '<button class="btn primary" id="bkNow">Back up now</button>'
      + '<button class="btn" id="bkSet">Settings</button>'
      + '<button class="btn" id="bkUp">Restore from a file</button>'));

    var n = document.getElementById('bkNow');
    if (n) n.onclick = function () {
      this.disabled = true; this.textContent = 'Saving...';
      var res = req('backup-now', {});
      this.disabled = false; this.textContent = 'Back up now';
      toast(res && res.ok ? (res.message || 'Backup saved') : ((res && res.message) || 'Backup failed'), !(res && res.ok));
      if (res && res.ok) backupPage();
    };

    var st = document.getElementById('bkSet');
    if (st) st.onclick = function () {
      var path = prompt('Where should backups be saved?\n\nLeave blank to use D:\\Backup '
        + '(or the software folder if D: does not exist).', r.dir);
      if (path === null) return;
      var auto = confirm('Create a backup automatically every time a shift is closed?\n\nOK = yes, Cancel = no');
      var res = req('backup-settings', { backup_path: path.trim(), auto_on_close: auto ? 'Yes' : 'No' });
      toast(res && res.ok ? 'Saved' : ((res && res.message) || 'Could not save'), !(res && res.ok));
      if (res && res.ok) backupPage();
    };

    /* Apne computer se file utha kar restore — dusre PC ka backup bhi. */
    var up = document.getElementById('bkUp');
    if (up) up.onclick = function () {
      var inp = document.createElement('input');
      inp.type = 'file'; inp.accept = '.json,application/json';
      inp.onchange = function () {
        var f = inp.files && inp.files[0]; if (!f) return;
        var fr = new FileReader();
        fr.onload = function () { doRestore(null, String(fr.result || '')); };
        fr.readAsText(f);
      };
      inp.click();
    };

    host().addEventListener('click', function (e) {
      var d = e.target.closest('[data-bdl]');
      if (d) { window.location = '/api.php?action=backup-download&file='
        + encodeURIComponent(d.getAttribute('data-bdl')); return; }
      var rs = e.target.closest('[data-brs]');
      if (rs) { doRestore(rs.getAttribute('data-brs'), null); }
    });
  }

  function doRestore(file, json) {
    var biz = '';
    try { var s = req('settings-get'); if (s && s.ok) biz = (s.settings || {}).business_name || ''; } catch (e) {}

    if (!confirm('RESTORE WILL REPLACE YOUR CURRENT DATA.\n\n'
      + 'Everything now in the system \u2014 bills, menu, stock, shifts \u2014 will be replaced '
      + 'by what is in this backup.\n\n'
      + 'Your current data will be saved as a safety backup first, so this can be undone.\n\n'
      + 'Continue?')) return;

    var typed = prompt('To confirm, type the business name exactly:\n\n' + biz);
    if (typed === null) return;

    var res = req('backup-restore', file ? { file: file, confirm: typed }
                                         : { json: json, confirm: typed });
    if (!res || !res.ok) { toast((res && res.message) || 'Restore failed', true); return; }
    alert(res.message + '\n\nThe page will reload.');
    location.reload();
  }

  function boot() {
    if (!window.DBApi) return;
    if (page === 'shift_management.html') shiftPage();
    else if (page === 'orders_management.html') ordersPage();
    else if (page === 'void_refund.html') voidPage();
    else if (page === 'stock_transfer.html') transferPage();
    else if (page === 'stock_count.html') countPage();
    else if (page === 'accounting.html') cashPage();
    else if (page === 'online_orders.html') onlinePage();
    else if (page === 'whatsapp_notifications.html') notifyPage();
    else if (page === 'closing_history.html') closingPage();
    else if (page === 'activity_log.html') auditPage();
    else if (page === 'purchase_orders.html') poPage();
    else if (page === 'backup_restore.html') backupPage();
  }

  /* module.js ke render ke BAAD chalna hai, warna wo hamara content
     dobara likh deta hai. */
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { setTimeout(boot, 30); });
  } else {
    setTimeout(boot, 30);
  }
})();


// build: V226 build 2026-12-09
