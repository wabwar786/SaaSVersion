/* ============================================================
   shell.js — Retail OS sidebar.
   Har page ise load karta hai aur data-active="<moduleKey>" deta hai.

   NOTE: yahan sirf RETAIL + COMMON modules hain. Restaurant ke
   kds / tables / recipe / riders yahan MAUJOOD HI NAHI — Batch 0
   ke baad yeh list server se filtered aayegi
   (industry_code IN (tenant_industry,'COMMON')).
   ============================================================ */
(function () {
  var GROUPS = [
    {
      title: 'Sale Counter', items: [
        ['shift', 'Opening & Closing Shift', 'shift.html', '◔'],
        ['rpos', 'Retail POS Counter', 'pos.html', '▤'],
        ['counters', 'Counter Management', 'counters.html', '⊞'],
        ['sales', 'Sales / Invoices', 'sales.html', '≣'],
        ['void', 'Return / Refund / Void', 'returns.html', '⊗'],
        ['khata', 'Customer Credit / Khata', 'khata.html', '₨']
      ]
    },
    {
      title: 'Catalog & Pricing', items: [
        ['products', 'Item Creation', 'products.html', '▣'],
        ['departments', 'Departments & Categories', 'departments.html', '☰'],
        ['brands', 'Brands', 'brands.html', '◈'],
        ['uom', 'Units & Pack Sizes', 'uom.html', '⇹'],
        ['pricing', 'Price Management', 'pricing.html', '%'],
        ['scale', 'Weighing Scale Items', 'scale.html', '⚖'],
        ['labels', 'Barcode & Shelf Labels', 'labels.html', '⌗']
      ]
    },
    {
      title: 'Stock & Purchasing', items: [
        ['inventory', 'Stock on Hand', 'stock.html', '▦'],
        ['batches', 'Batch & Expiry', 'batches.html', '◷'],
        ['purchasing', 'Purchasing', 'purchasing.html', '⇩'],
        /* V208 — 5th item = permission module (GRN ka) */
        ['purchase_entry', 'Purchase Entry', 'purchase_entry.html', '⇩', 'grn'],
        /* V212 — purchase register (search any bill + duplicate copy) */
        ['purchase_register', 'Purchase Register', 'purchase_register.html', '≡', 'grn'],
        ['po', 'Purchase Orders', 'purchase_orders.html', '▥'],
        ['grn', 'Goods Receipt (GRN)', 'grn.html', '⊕'],
        ['preturn', 'Purchase Return', 'purchase_return.html', '⇧'],
        ['suppliers', 'Suppliers', 'suppliers.html', '⌂'],
        ['supplier_balances', 'Supplier Balances', 'supplier_balances.html', '⚖', 'suppliers'],
        ['supplier_ledger', 'Supplier Ledger', 'supplier_ledger.html', '☰', 'suppliers'],
        ['count', 'Physical Stock Count', 'stock_count.html', '☑'],
        ['dayclose', 'Day Closing (Stock)', 'stock_day_close.html', '◑'],
        ['wastage', 'Damage / Expiry Write-off', 'wastage.html', '⊘']
      ]
    },
    {
      title: 'Customers & Marketing', items: [
        ['customers', 'Customers', 'customers.html', '☺'],
        ['loyalty', 'Loyalty / Membership', 'loyalty.html', '★'],
        ['promotions', 'Discounts / Promotions', 'promotions.html', '◎'],
        ['whatsapp', 'WhatsApp / Notifications', 'whatsapp.html', '✆']
      ]
    },
    {
      title: 'Finance & Reports', items: [
        ['expenses', 'Expenses', 'expenses.html', '▼'],
        ['accounting', 'Accounting / Cash', 'accounting.html', '§'],
        /* V212 — Accounts: payment slips + supplier payment (CPV / BPV) */
        ['payment_slips', 'Payment Slips', 'payment_slips.html', '⎙', 'accounting'],
        ['supplier_payment', 'Supplier Payment', 'supplier_payment.html', '₨', 'accounting'],
        ['closing', 'Shift Closing History', 'closing.html', '◑'],
        ['reports', 'Reports', 'reports.html', '▨'],
        ['fbr', 'Tax / Digital Invoice', 'tax.html', '✓']
      ]
    },
    {
      title: 'System', items: [
        ['staff', 'Staff / Roles', 'staff.html', '⚇'],
        ['users', 'Users & Access', 'users.html', '⚿'],
        ['printers', 'Printers & Devices', 'printers.html', '⎙'],
        ['branches', 'Multi-Branch', 'branches.html', '⌗'],
        ['offline', 'Offline / Sync', 'offline_sync.html', '⟳'],
        ['activity', 'User Activity Log', 'activity.html', '☰'],
        ['settings', 'Settings', 'settings.html', '⚙'],
        /* V149 — apni apni key, warna Settings hide karte hi renewal
           aur backup ka raasta bhi band ho jata tha. */
        ['activate', 'Activate / Renew', 'activate.html', '\u2691'],
        ['backup', 'Backup & Restore', 'backup_restore.html', '\u2913']
      ]
    }
  ];

  var script = document.currentScript;
  var active = (script && script.getAttribute('data-active')) || '';
  var badges = {};
  try { badges = JSON.parse((script && script.getAttribute('data-badges')) || '{}'); } catch (e) { }

  /* ============================================================
     V141 — RETAIL SIDEBAR PAR PEHRA (pehle bilkul NAHI tha).

     Yahan ek hard-coded demo user para tha — `user.modules` kabhi
     set hi nahi hota tha, is liye `allowed` hamesha `null` rehta
     aur SAB modules dikhte. Super Admin se features hide karne ka
     supermarket ke left menu par zero asar tha.

     Ab wohi list jo server ne bheji (`window.APP_MODULES`, router
     inject karta hai) — user ki permissions AUR business ke features
     dono chhan kar. Naam/role bhi asli user ka, demo ka nahi.
     ============================================================ */
  var user = { name: 'Ali Raza', role: 'Store Manager', email: 'ali@retailos.local' };
  if (window.APP_USER && window.APP_USER.name) user = window.APP_USER;

  var allowed = null;                   // null = demo mein all dikhao
  if (Object.prototype.toString.call(window.APP_MODULES) === '[object Array]') allowed = window.APP_MODULES;
  else if (user.modules && user.modules.length) allowed = user.modules;

  function initials(n) { return (n || 'U').split(/\s+/).map(function (w) { return w[0]; }).slice(0, 2).join('').toUpperCase(); }
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

  /* Branch ka naam — router se aaya hua `APP_SITE`. Na mile to khali
     chhor dena behtar hai bajaye kisi aur shehar ka naam dikhane ke. */
  function siteName(){
    var s = window.APP_SITE || {};
    return s.branch || 'Main Branch';
  }
  /* V213 — menu items not in use yet are HIDDEN from the menu only.
     Pages, data and permissions stay as they are. When a screen is
     finished, take its key out of this list to show it again. */
  var HIDDEN = ['purchasing', 'grn', 'brands', 'uom', 'pricing', 'promotions', 'whatsapp', 'accounting',
                'scale', 'batches', 'loyalty', 'expenses', 'staff', 'branches', 'activity',   /* V231: 'fbr' shown again */
                /* V229 — not used in retail for now (pages and data stay) */
                'count', 'dayclose', 'wastage'];
  /* V231 — Opening & Closing Shift is only for cashiers (owners / managers
     see every account in Shift Closing History). */
  try { var __b = window.RetailStore && window.RetailStore.boot; if (__b && __b.is_cashier === false) HIDDEN.push('shift'); } catch (e) { }
  function groupOpen(g) { return g.items.some(function (it) { return it[0] === active; }); }

  var region = window.Region ? Region.current() : { flag: '🇵🇰', label: 'Pakistan' };

  var html = '';
  html += '<div class="brand"><div class="brand-mark">R</div><div><div class="brand-name">Retail OS</div>' +
    '<span class="brand-sub">Supermarket Operating System</span></div></div>';
  /* V149 — branch ka naam ab DB se (router `APP_SITE` bhejta hai).
     Pehle yahan "Islamabad — F10 Store" likha hua tha — demo ka naam. */
  html += '<div class="branch-chip"><span class="dot"></span><div><span>Current branch</span>' +
    '<b>' + esc(siteName()) + '</b></div><span style="margin-left:auto;font-size:15px" title="' +
    esc(region.label) + '">' + region.flag + '</span></div>';

  html += '<nav class="nav">';
  html += '<a href="index.html" class="nav-home' + (active === 'dashboard' ? ' active' : '') + '"><span class="ic">▦</span>Dashboard</a>';
  GROUPS.forEach(function (g) {
    var items = g.items.filter(function (it) { return HIDDEN.indexOf(it[0]) < 0 && (!allowed || allowed.indexOf(it[4] || it[0]) > -1); });
    if (!items.length) return;
    html += '<details class="nav-group"' + (groupOpen(g) ? ' open' : '') + '><summary>' + esc(g.title) +
      '<span class="chev">›</span></summary><div class="nav-sub">';
    items.forEach(function (it) {
      var b = badges[it[0]] ? '<span class="pill">' + esc(badges[it[0]]) + '</span>' : '';
      html += '<a href="' + it[2] + '" class="nav-link' + (it[0] === active ? ' active' : '') +
        '"><span class="ic">' + it[3] + '</span>' + esc(it[1]) + b + '</a>';
    });
    html += '</div></details>';
  });
  html += '</nav>';

  html += '<div class="side-foot"><div class="side-avatar">' + initials(user.name) + '</div>' +
    '<div class="who"><b>' + esc(user.name) + '</b><span>' + esc(user.role) + '</span></div>' +
    '<button class="logout" id="shellLogout" title="Sign out">⏻</button></div>';

  var side = document.getElementById('side') || document.querySelector('.sidebar');
  if (side) { side.className = 'sidebar'; side.innerHTML = html; }

  var scrim = document.getElementById('scrim');
  if (!scrim) { scrim = document.createElement('div'); scrim.className = 'scrim'; scrim.id = 'scrim'; document.body.appendChild(scrim); }
  var mb = document.getElementById('menuBtn');
  function close() { document.body.classList.remove('nav-open'); }
  if (mb) mb.onclick = function () { document.body.classList.toggle('nav-open'); };
  scrim.onclick = close;
  var lo = document.getElementById('shellLogout');
  if (lo) lo.onclick = function () { location.href = 'login.html'; };

  /* ---------- Licence banner — V150 ----------
     Restaurant ke sidebar par yeh V65 se tha, retail par THA HI NAHI.
     Yani supermarket wale customer ko expiry se pehle koi khabar nahi
     milti thi — ek din aata aur darwaza band. Ab dono taraf wahi:
     3 din pehle peela, expire hone par laal, aur Renew ka seedha link. */
  (function () {
    if (!window.DBApi) return;
    var r; try { r = DBApi.req('licence-status'); } catch (e) { return; }
    if (!r || !r.ok || !r.licence) return;
    var L = r.licence;
    if (!L.expired && !L.warn) return;
    var v = L.vendor || {}, tel = (v.phone || '').replace(/\s/g, '');
    var bar = document.createElement('div');
    bar.id = 'licBar';
    bar.style.cssText = 'position:sticky;top:0;z-index:60;padding:10px 14px;font-size:12.5px;' +
      'display:flex;gap:10px;align-items:center;flex-wrap:wrap;' +
      (L.expired ? 'background:#fdecee;color:#a3222d;border-bottom:1px solid #f3c3c7'
                 : 'background:#fff6e5;color:#8a5a00;border-bottom:1px solid #f0d9a8');
    bar.innerHTML = '<b>' + esc(L.message || '') + '</b>' +
      (L.expired ? ('<span>Contact ' + esc(v.company || '') + '</span>' +
        '<a class="btn sm" href="tel:' + esc(tel) + '">Call ' + esc(v.phone || '') + '</a>') : '') +
      '<a class="btn sm primary" href="/activate.html" style="margin-left:auto">' +
      (L.expired ? 'Activate now' : 'Renew') + '</a>';
    var main = document.querySelector('.main') || document.body;
    main.insertBefore(bar, main.firstChild);
  })();
  window.addEventListener('resize', function () { if (innerWidth > 1000) close(); });

  /* ---------- V209 — left menu close / open (desktop) ----------
     Button sidebar ke kinare par; band karne par screen poori page ko.
     Har computer apni pasand yaad rakhta hai (localStorage). */
  (function () {
    var KEY = 'rtl_nav_collapsed';
    var st = document.createElement('style');
    st.textContent =
      '.nav-tog{position:fixed;top:12px;left:calc(var(--side-w) - 14px);z-index:55;width:24px;height:24px;border-radius:50%;' +
      'border:1px solid var(--line-strong,#c9cdd1);background:var(--surface,#fff);color:var(--muted,#5f666d);font-size:13px;line-height:1;' +
      'cursor:pointer;display:grid;place-items:center;box-shadow:0 1px 3px rgba(0,0,0,.12);padding:0}' +
      '.nav-tog:hover{color:var(--ink,#1f2529);border-color:var(--ink,#1f2529)}' +
      '@media (min-width:1001px){body.nav-collapsed .app{grid-template-columns:0 minmax(0,1fr)}' +
      'body.nav-collapsed .sidebar{visibility:hidden;border:0}' +
      'body.nav-collapsed .nav-tog{left:6px}}' +
      '@media (max-width:1000px){.nav-tog{display:none}}';
    document.head.appendChild(st);
    var b = document.createElement('button');
    b.className = 'nav-tog'; b.id = 'navToggle'; b.type = 'button';
    function paint() {
      var c = document.body.classList.contains('nav-collapsed');
      b.textContent = c ? '\u203a' : '\u2039';
      b.title = c ? 'Open menu' : 'Close menu';
    }
    var on = false; try { on = localStorage.getItem(KEY) === '1'; } catch (e) { }
    if (on) document.body.classList.add('nav-collapsed');
    b.onclick = function () {
      var c = document.body.classList.toggle('nav-collapsed');
      try { localStorage.setItem(KEY, c ? '1' : '0'); } catch (e) { }
      paint();
      try { window.dispatchEvent(new Event('resize')); } catch (e) { }
    };
    paint();
    document.body.appendChild(b);
  })();
})();

/* build: V232 build 2026-12-13 */

// build: V232 build 2026-12-13
