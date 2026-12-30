<?php
namespace Aio;

use PDO;

final class Auth {
    public static function user(): ?array {
        /* V222 — Super Admin "Login as": ends after 2 hours, or as soon
           as the Super Admin signs out of the Super Admin panel. */
        if (!empty($_SESSION['imp']) && !empty($_SESSION['user'])) {
            if (time() > (int)($_SESSION['imp']['exp'] ?? 0) || empty($_SESSION['platform_user'])) {
                self::logout();
                return null;
            }
        }
        return $_SESSION['user'] ?? null;
    }

    /** V222 — Super Admin "Login as": the business user's session, no password. */
    public static function loginAs(array $u, array $imp): void
    {
        unset($_SESSION['user'], $_SESSION['site_id'], $_SESSION['login_tenant_id'], $_SESSION['imp']);
        $_SESSION['login_tenant_id'] = (string)$u['tenant_id'];
        try {
            $q = DB::pdo()->prepare("SELECT slug FROM tenants WHERE id=? LIMIT 1");
            $q->execute([(string)$u['tenant_id']]);
            $slug = (string)($q->fetchColumn() ?: '');
            if ($slug !== '') $_SESSION['login_tenant_slug'] = $slug;
        } catch (\Throwable $e) {}
        unset($u['password_hash']);
        self::startSessionForUser($u);
        $_SESSION['imp'] = $imp;
    }

    /** V222 — who is really working, when a Super Admin uses "Login as". */
    public static function impersonator(): ?array
    {
        return !empty($_SESSION['imp']) && !empty($_SESSION['user']) ? $_SESSION['imp'] : null;
    }

    /**
     * Cloud par agar client link (?b=slug) ke baghair login aaye to tenant
     * email/username se resolve hota hai: exactly EK active tenant match ho
     * to wahi use hota hai; ek se zyada hon to slug lazmi hai (ambiguity).
     */
    private static function resolveCloudTenant(PDO $pdo, string $login): void {
        if (cfg('app.role') !== 'cloud') return;
        if (!empty($_SESSION['login_tenant_id']) || !empty($_SESSION['user']['tenant_id'])) return;
        $q = $pdo->prepare(
            "SELECT DISTINCT u.tenant_id
               FROM users u
               JOIN tenants t ON t.id=u.tenant_id
              WHERE u.status='ACTIVE' AND u.deleted_at IS NULL
                AND (LOWER(u.email)=LOWER(?) OR LOWER(u.username)=LOWER(?))
              LIMIT 2"
        );
        $q->execute([$login, $login]);
        $ids = array_column($q->fetchAll(), 'tenant_id');
        if (count($ids) === 1) $_SESSION['login_tenant_id'] = $ids[0];
    }

    /**
     * Subscription enforcement.
     *
     * V151 — EXPIRY PAR AB LOGIN NAHI RUKTA.
     *
     * Customer ne theek kaha: "yeh na ho k expire ho jay to login he na
     * ho". Pehle expiry par darwaza hi band tha — yani wo renew bhi
     * nahi kar sakta tha, apna hisaab bhi nahi dekh sakta tha, aur
     * sirf phone kar sakta tha.
     *
     * Ab taqseem saaf hai:
     *   LOGIN      -> khula (sirf SUSPENDED par band, jo humara apna
     *                 faisla hota hai, expiry ka hadsa nahi)
     *   SOFTWARE   -> band: har screen `activate.html` par (router.php)
     *                 aur har API band (api.php ka licence gate)
     *
     * Yani andar aa kar bande ko sirf ek hi cheez milti hai — renew
     * karne ka raasta.
     *
     * Return: null = OK, warna block message.
     */
    public static function subscriptionBlock(string $tenantId): ?string {
        if (cfg('app.role') !== 'cloud') {
            /* ============================================================
               Offline node par yeh check pehle chalta hi nahi tha
               (`return null`). Nateeja: licence expire hone ke bawajood
               cashier andar aa jata tha aur software aadha kaam karta
               rehta tha — customer ko pata hi nahi chalta ke renewal due
               hai, jab tak koi cheez tootne na lage.

               Ab node apne aakhri synced licence par khud faisla karta
               hai. Block hote hi router usay activation screen par bhej
               deta hai, jahan key daal kar kaam wahin se chalu ho jata
               hai.
               ============================================================ */
            /* V151 — yahan bhi login nahi rokte. Node par router har
               screen ko `activate.html` par bhej deta hai, jahan key
               daal kar kaam wahin se chalu ho jata hai. Login rok dene
               se wo screen bhi haath se nikal jati thi. */
            return null;
        }
        $pdo = DB::pdo();
        try {
            $t = $pdo->prepare("SELECT status FROM tenants WHERE id=? LIMIT 1");
            $t->execute([$tenantId]);
            $ts = (string)$t->fetchColumn();
            if ($ts === 'SUSPENDED') return 'This business is suspended. Please contact your provider.';
            $q = $pdo->prepare("SELECT status,expiry_date FROM tenant_subscriptions WHERE tenant_id=? ORDER BY created_at DESC LIMIT 1");
            $q->execute([$tenantId]);
            $s = $q->fetch();
            if ($s) {
                if ($s['status'] === 'SUSPENDED') return 'This business is suspended. Please contact your provider.';
                /* Expiry par login NAHI rokte — dekho upar wali tafseel.
                   Software band karna router aur API ka kaam hai. */
            }
        } catch (\Throwable $e) { /* enforcement best-effort; login kabhi crash na ho */ }
        return null;
    }

    /**
     * Device pairing ke liye: password ke baghair session banata hai.
     * Sirf server-side se call hota hai jab pairing token verify ho chuka ho.
     */
    public static function startSessionForUser(array $u): void
    {
        $pdo = DB::pdo();
        self::forgetTenantContext();
        $u['modules'] = [];
        if (session_status() === PHP_SESSION_ACTIVE) @session_regenerate_id(true);
        $_SESSION['user'] = $u;
        /* V141 — device pairing wala raasta bhi wahi ek gate se.
           Pehle yahan admin ke liye `platform_modules` ki poori fehrist
           thi — na industry ka farq, na features_json ka pehra. */
        self::forgetModuleCache();
        try { $u['modules'] = self::moduleKeys($u['id']); } catch (\Throwable $e) {}
        $_SESSION['user'] = $u;
        if (!empty($u['tenant_id'])) $_SESSION['login_tenant_id'] = $u['tenant_id'];
    }

    public static function login(string $login, string $password): bool {
        $pdo = DB::pdo();
        $login = trim($login);
        /* Naya login = naya business ho sakta hai. Purani tenant cache
           yahin girana zaroori hai, warna pichle business ka industry
           chipka reh jata hai. */
        self::forgetTenantContext();

        if (cfg('app.role') === 'cloud') {
            /* ============================================================
               V195 — JO USER LOGIN KARE, USI KA BUSINESS.

               Pehle user ko SIRF us business mein dhoonda jata tha jo
               session mein pehle se para tha (pichla login, ya kisi
               purane `login.html?b=` link ka business). Ek hi browser mein
               Mart Import login tha, phir Fish Test ka SAHI password diya:
               "Invalid login" — business ke link ke saath bhi, aur logout
               ke baad bhi (test se pakka).

               Ab: pichla business, us ki branch aur cache sab saaf; user
               SAARE businesses mein dhoonda jata hai aur jis ka password
               mile us ka business khulta hai. Ek hi username + password
               do businesses mein ho (bohat kam) to `?b=` link wala
               business faisla karta hai; link na ho to login nahi hota —
               ghalat business kabhi nahi khulta.
               ============================================================ */
            unset($_SESSION['user'], $_SESSION['site_id'], $_SESSION['login_tenant_id']);
            $q = $pdo->prepare(
                "SELECT u.*
                   FROM users u
                   JOIN tenants t ON t.id=u.tenant_id
                  WHERE u.status='ACTIVE' AND u.deleted_at IS NULL
                    AND (LOWER(u.email)=LOWER(?) OR LOWER(u.username)=LOWER(?))
                  LIMIT 10"
            );
            $q->execute([$login, $login]);
            $hits = [];
            foreach ($q->fetchAll() as $row) {
                if (is_string($row['password_hash'] ?? null) && password_verify($password, $row['password_hash'])) {
                    $hits[] = $row;
                }
            }
            if (!$hits) return false;
            $u = $hits[0];
            if (count($hits) > 1) {
                $hint = '';
                $slug = (string)($_SESSION['login_tenant_slug'] ?? '');
                if ($slug !== '') { try { $hint = (string)\Aio\Services\Platform::tenantIdBySlug($slug); } catch (\Throwable $e) {} }
                $u = null;
                foreach ($hits as $h) if ($hint !== '' && (string)$h['tenant_id'] === $hint) $u = $h;
                if (!$u) return false;
            }
            $_SESSION['login_tenant_id'] = (string)$u['tenant_id'];
        } else {
            $q = $pdo->prepare(
                "SELECT *
                   FROM users
                  WHERE tenant_id=?
                    AND status='ACTIVE'
                    AND deleted_at IS NULL
                    AND (LOWER(email)=LOWER(?) OR LOWER(username)=LOWER(?))
                  LIMIT 1"
            );
            $q->execute([tenant_id(), $login, $login]);
            $u = $q->fetch();

            if (!$u || !is_string($u['password_hash'] ?? null)) {
                return false;
            }

            if (!password_verify($password, $u['password_hash'])) {
                return false;
            }
        }

        // Create the authenticated session before doing any optional
        // permission/module query. This prevents unrelated permission
        // metadata problems from breaking a valid login.
        $u['modules'] = [];

        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }
        $_SESSION['user'] = $u;

        /* V141 — admin ke liye bhi wahi ek raasta (`moduleKeys`) jis par
           features_json ka pehra hai. Pehle yahan apni alag inline query
           thi jo features ko dekhti hi nahi thi; isi liye owner/admin ko
           hamesha SAB modules dikhte the. */
        self::forgetModuleCache();
        try {
            $u['modules'] = self::moduleKeys($u['id']);
        } catch (\Throwable $e) {
            $u['modules'] = [];
        }

        $_SESSION['user'] = $u;

        // Login history is best-effort only.
        try {
            $pdo->prepare("UPDATE users SET last_login_at=NOW(6) WHERE id=?")
                ->execute([$u['id']]);
        } catch (\Throwable $e) {
        }

        return true;
    }

    /**
     * Logout — magar business ka slug MEHFOOZ rakho.
     *
     * Pehle yahan poori session uda di jati thi, jis mein
     * `login_tenant_slug` bhi chala jata tha. Nateeja: login ke waqt URL
     * `login.html?b=akorwal-fish-point` hota tha, magar logout ke baad
     * sirf `login.html` reh jata tha — customer apne business ke login
     * par wapas hi nahi pohanchta tha, aur uska branding/menu bhi nahi
     * aata tha. Yeh sirf khaali "kaunsa business" ka nishan hai, koi
     * hifazati cheez nahi, is liye ise rakhna bilkul mehfooz hai.
     */
    public static function logout(): void {
        $slug = (string)($_SESSION['login_tenant_slug'] ?? '');
        /* V222 — leaving a "Login as" session keeps the Super Admin signed in.
           V241 — a normal restaurant / shop Sign out in another tab of the same
           browser also keeps the Super Admin signed in. Before, that Sign out
           emptied the whole session and the Super Admin page started failing
           with "Super admin login required". The Super Admin signs out only
           from the Super Admin page (sa-logout). */
        $keepSuper = $_SESSION['platform_user'] ?? null;
        $keepCsrf  = $keepSuper ? ($_SESSION['_csrf'] ?? null) : null;   // Super Admin tab keeps working
        $_SESSION = [];
        if ($keepSuper) $_SESSION['platform_user'] = $keepSuper;
        if ($keepCsrf)  $_SESSION['_csrf'] = $keepCsrf;
        self::forgetTenantContext();
        self::forgetModuleCache();
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);   // session id nayi, cookie zinda
        }
        if ($slug !== '') $_SESSION['login_tenant_slug'] = $slug;
    }

    public static function requireLogin(): void {
        if (!self::user()) redirect('/login.html');
    }

    public static function isAdmin(): bool {
        return (bool)(self::user()['is_tenant_admin'] ?? false);
    }

    /**
     * Tenant ka industry (RESTAURANT / RETAIL / ...).
     *
     * MASLA: `platform_modules.industry_code` pehle din se maujood tha
     * magar kisi query mein use hi nahi hota tha. Nateeja yeh hota ke
     * supermarket wale tenant ko bhi KDS, Tables aur Recipe mil jate.
     * Ab har module query is filter se guzarti hai:
     *     industry_code IN (tenant ka industry, 'COMMON')
     *
     * Session mein cache hai — har page par ek query bachti hai.
     */
    /** Abhi kaunsa tenant zer-e-ghaur hai. */
    private static function currentTenantId(): ?string
    {
        $tid = self::user()['tenant_id'] ?? ($_SESSION['login_tenant_id'] ?? null);
        if (!$tid) { try { $tid = tenant_id(); } catch (\Throwable $e) { $tid = null; } }
        return $tid ? (string)$tid : null;
    }

    /**
     * Cache HAMESHA tenant id ke saath rakhi jati hai.
     *
     * BUG JO ASAL TEST MEIN PAKRA GAYA:
     * pehle cache sirf `$_SESSION['tenant_industry']` thi. Ek hi browser
     * mein pehle restaurant ka login page kholein (cache = RESTAURANT),
     * phir usi session mein SUPERMARKET ke user se login karein — to
     * cache purani hi rehti thi. Nateeja: supermarket wale user ko
     * restaurant ke 39 modules milte the aur `canModule('kds')` TRUE
     * aata tha, yani doosre business ki screen khul jati.
     *
     * Ab cache ke saath tenant id bhi mehfooz hai; tenant badla to cache
     * apne aap bekaar ho jati hai. Login/logout par bhi saaf hoti hai.
     */
    public static function tenantIndustry(): string
    {
        $tid = self::currentTenantId();
        $c = $_SESSION['tenant_ctx'] ?? null;
        if (\is_array($c) && ($c['tid'] ?? null) === $tid && !empty($c['industry'])) {
            return (string)$c['industry'];
        }
        $ind = 'RESTAURANT'; $reg = 'PK';
        if ($tid) {
            /* V193 — industry aur region ALAG ALAG. Purane database mein
               `region_profile` column na ho to pehle poori query fail hoti aur
               business chup-chaap RESTAURANT ban jata: supermarket ka data,
               restaurant ka design. Ab industry hamesha apne column se aati
               hai, aur nakami error log mein likhi jati hai. */
            try {
                $q = DB::pdo()->prepare("SELECT industry_code FROM tenants WHERE id=? LIMIT 1");
                $q->execute([$tid]);
                $v = $q->fetchColumn();
                if ($v !== false) $ind = \strtoupper((string)($v ?: 'RESTAURANT'));
            } catch (\Throwable $e) { \error_log('tenantIndustry: ' . $e->getMessage()); }
            try {
                $q = DB::pdo()->prepare("SELECT region_profile FROM tenants WHERE id=? LIMIT 1");
                $q->execute([$tid]);
                $v = $q->fetchColumn();
                if ($v !== false) $reg = \strtoupper((string)($v ?: 'PK'));
            } catch (\Throwable $e) { \error_log('tenantRegion: ' . $e->getMessage()); }
        }
        $_SESSION['tenant_ctx'] = ['tid' => $tid, 'industry' => $ind, 'region' => $reg];
        return $ind;
    }

    /** Tenant badalne par (login/logout) cache girana LAZMI hai. */
    public static function forgetTenantContext(): void
    {
        unset($_SESSION['tenant_ctx'], $_SESSION['tenant_industry'], $_SESSION['region_profile']);
        self::$moduleIndustryMap = null;
        /* Tenant badla to us ke features bhi doosre business ke hain —
           purani cache saath le jana doosre business ka gate lagana hai. */
        self::$featCache = false;
        self::$modCache = null; self::$modCacheUser = null;
    }

    /** Tenant ka region profile (PK / UK / US) — currency aur tax isi se. */
    public static function tenantRegion(): string
    {
        self::tenantIndustry();                 // wahi tenant-keyed cache bhar deta hai
        return (string)($_SESSION['tenant_ctx']['region'] ?? 'PK');
    }

    /* ============================================================
       V141 — FEATURE GATE JAHAN SE LEFT MENU BANTA HAI.

       MASLA JO ASAL CUSTOMER NE PAKRA:
       Super Admin se ek property ke features un-tick kiye, Save bhi
       hua (`tenants.features_json` mein list chali gayi), magar us
       business ke left menu mein wahi modules jyun ke tyun nazar aate
       rahe.

       WAJAH: do raaste the aur sirf EK par pehra tha.
         (1) `canModule()`  -> yeh features_json dekhta tha. Theek.
         (2) `moduleKeys()` -> yeh NAHI dekhta tha. Aur sidebar
             (`shell.js`) isi (2) ki list par chalta hai, kyunke
             `current-user` wahi `modules` lauta ta hai.
       Tenant admin ke liye haalat is se bhi khuli thi: upar wali
       branch seedha `platform_modules` ki poori fehrist de deti thi,
       is liye owner/admin ko hamesha SAB kuch dikhta tha.

       Ab gate ek hi jagah hai: jo bhi list yahan se nikalti hai, woh
       pehle business ke features se chhan kar jati hai. Is se sidebar,
       `pos-boot` ka `can.modules`, aur Users & Access — teeno ek hi
       sach dekhte hain.
       ============================================================ */

    /** User ki modules list, business ke features se chhani hui. */
    private static function gateByFeatures(array $keys): array
    {
        $feat = self::tenantFeatures();
        if ($feat === null) return $keys;            // null = sab allowed
        /* V149 — ALWAYS_ON kabhi gate se nahi girte.
           Features ki list us din mehfooz hui thi jab `activate` module
           wujood mein hi nahi tha. Us purani list par gate chalta to
           RENEW ki screen gayab — aur licence khatam hone par customer
           ke paas kuch karne ka raasta hi na bachta. Dashboard ke saath
           bhi yehi khatra tha. */
        $allow = \array_flip(\array_merge($feat, \Aio\Services\ModuleGroups::ALWAYS_ON));
        $out = [];
        foreach ($keys as $k) if (isset($allow[$k])) $out[] = $k;
        return $out;
    }

    public static function moduleKeys(string $userId): array {
        $current = self::user();

        if ($current && !empty($current['is_tenant_admin']) && ($current['id'] ?? '') === $userId) {
            $aq = DB::pdo()->prepare(
                "SELECT module_key
                   FROM platform_modules
                  WHERE is_active=1
                    AND industry_code IN (?, 'COMMON')
                  ORDER BY sort_order, name"
            );
            $aq->execute([self::tenantIndustry()]);
            return self::gateByFeatures(array_column($aq->fetchAll(), 'module_key'));
        }

        $pdo = DB::pdo();
        $sql = "
            SELECT DISTINCT pm.module_key
              FROM platform_modules pm
              LEFT JOIN user_module_access uma
                ON uma.module_id=pm.id
               AND uma.user_id=?
               AND (uma.site_id=? OR uma.site_id IS NULL)
              LEFT JOIN user_roles ur
                ON ur.user_id=?
               AND (ur.site_id=? OR ur.site_id IS NULL)
              LEFT JOIN role_modules rm
                ON rm.role_id=ur.role_id
               AND rm.module_id=pm.id
               AND rm.is_allowed=1
             WHERE pm.is_active=1
               AND pm.industry_code IN (?, 'COMMON')
               AND (uma.access_mode='ALLOW' OR rm.id IS NOT NULL)
               AND COALESCE(uma.access_mode,'ALLOW')<>'DENY'
             ORDER BY pm.sort_order, pm.name
        ";

        $q = $pdo->prepare($sql);
        $q->execute([$userId, site_id(), $userId, site_id(), self::tenantIndustry()]);
        return self::gateByFeatures(array_column($q->fetchAll(), 'module_key'));
    }

    /* ------------------------------------------------------------
       V141 — modules list ab LIVE hai, session mein jami hui nahi.

       Pehle yeh list sirf LOGIN ke waqt `$_SESSION['user']['modules']`
       mein likhi jati thi. Us ka seedha nateeja yeh tha ke Super Admin
       se features badalne ke baad bhi customer ko purani hi fehrist
       dikhti rehti thi — jab tak woh logout/login na kare. Customer ne
       theek yahi report kiya.

       Ab har request mein ek dafa (memoized) dobara banti hai aur
       session ki copy bhi taza kar di jati hai, taake wo purani jagahen
       bhi jo `Auth::user()['modules']` parhti hain (pos-boot, my-modules,
       current-user) khud ba khud sahi list dekhen.
       ------------------------------------------------------------ */
    private static ?array $modCache = null;
    private static ?string $modCacheUser = null;

    public static function forgetModuleCache(): void
    {
        self::$modCache = null; self::$modCacheUser = null;
        self::$featCache = false;            // features bhi dobara parho
    }

    /** Jo list browser ko bheji jati hai (sidebar isi par chalta hai). */
    public static function effectiveModules(): array
    {
        $u = self::user();
        if (!$u) return [];
        $uid = (string)($u['id'] ?? '');
        if (self::$modCache !== null && self::$modCacheUser === $uid) return self::$modCache;

        try {
            $keys = self::moduleKeys($uid);
        } catch (\Throwable $e) {
            // Permission metadata ka masla login ya page ko na maare.
            $keys = \is_array($u['modules'] ?? null) ? \array_values($u['modules']) : [];
        }

        self::$modCache = $keys; self::$modCacheUser = $uid;
        if (isset($_SESSION['user'])) $_SESSION['user']['modules'] = $keys;
        return $keys;
    }

    /* V141 — yeh cache pehle method ke andar `static` thi, is liye bahar
       se saaf hi nahi ho sakti thi. Jab ek hi process mein features badlen
       (Super Admin ka save, ya login ke foran baad) to purani halat chipki
       reh jati thi. Ab class par hai aur `forgetModuleCache()` se girti hai. */
    private static $featCache = false;      // false = abhi parhi nahi

    /** Business ko super-admin se assign kiye gaye features (null = sab allowed). */
    public static function tenantFeatures(): ?array {
        if (self::$featCache !== false) return self::$featCache;
        self::$featCache = null;
        try {
            $q = DB::pdo()->prepare("SELECT features_json FROM tenants WHERE id=? LIMIT 1");
            $q->execute([tenant_id()]);
            $j = $q->fetchColumn();
            if ($j) { $a = json_decode((string)$j, true); if (is_array($a) && $a) self::$featCache = $a; }
        } catch (\Throwable $e) {}
        return self::$featCache;
    }

    /**
     * V160 — OWNER KA MOBILE PORTAL is business ke liye khula hai ya nahi.
     *
     * Yeh `canModule()` se JAAN BOOJH KAR alag hai. `canModule()` ka
     * qanoon yeh hai: `features_json` khali (NULL) ho to SAB allowed.
     * Zyadatar businesses par wo NULL hi hota hai, yani owner portal
     * khud-ba-khud har jagah khul jata — jabke yeh wo cheez hai jo
     * super admin SOCH SAMAJH kar, ek ek property ko deta hai.
     *
     * Is liye yahan shart ulat hai: khula SIRF tab hai jab `owner_mobile`
     * fehrist mein SAAF LIKHA ho. Kuch likha hi na ho to band.
     *
     * Isi wajah se `owner_mobile` ko `platform_modules` mein bhi darj
     * nahi kiya gaya — warna "sab modules" wali fehrist banate waqt wo
     * khud shamil ho jata aur yehi pehra bekar ho jata.
     */
    public static function ownerMobile(): bool
    {
        $feat = self::tenantFeatures();
        return is_array($feat) && in_array('owner_mobile', $feat, true);
    }

    /** module_key -> industry_code (ek dafa load, phir cache). */
    private static ?array $moduleIndustryMap = null;

    private static function moduleIndustry(string $key): ?string
    {
        if (self::$moduleIndustryMap === null) {
            $map = [];
            try {
                foreach (DB::pdo()->query("SELECT module_key, industry_code FROM platform_modules")->fetchAll() as $r) {
                    $map[(string)$r['module_key']] = \strtoupper((string)$r['industry_code']);
                }
            } catch (\Throwable $e) { $map = []; }
            self::$moduleIndustryMap = $map;
        }
        return self::$moduleIndustryMap[$key] ?? null;
    }

    public static function canModule(string $key): bool {
        if (!self::user()) return false;

        /* 0) INDUSTRY GATE — sab se pehle.
           Yeh admin par bhi lagta hai. Warna supermarket ka owner URL
           mein /kds.html likh kar restaurant ki screen khol leta, kyunke
           neeche `isAdmin()` har cheez ko haan keh deta hai. */
        $mi = self::moduleIndustry($key);
        if ($mi !== null && $mi !== 'COMMON' && $mi !== self::tenantIndustry()) return false;

        // 1) Business-level feature flag (super admin ka faisla) — admin par bhi lagta hai
        $feat = self::tenantFeatures();
        if ($feat !== null && !in_array($key, $feat, true)) return false;
        // 2) User-level permission
        if (self::isAdmin()) return true;
        // V141 — session ki jami hui copy nahi, taza list.
        return in_array($key, self::effectiveModules(), true);
    }

    /** Cashier = tenant admin nahi. Price change jaise kaam sirf admin/manager. */
    public static function isManager(): bool {
        if (!self::user()) return false;
        if (self::isAdmin()) return true;
        try {
            $q = DB::pdo()->prepare("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND (r.name LIKE '%Manager%' OR r.name LIKE '%Owner%' OR r.name LIKE '%Admin%')");
            $q->execute([self::user()['id']]);
            return (bool)$q->fetchColumn();
        } catch (\Throwable $e) { return false; }
    }

    public static function requireModule(string $key): void {
        self::requireLogin();
        if (!self::canModule($key)) {
            http_response_code(403);
            exit('Access denied.');
        }
    }

    public static function can(string $module, string $form, string $action='view'): bool {
        if (self::isAdmin()) return true;

        $u = self::user();
        if (!$u) return false;

        $col = [
            'view'=>'can_view',
            'add'=>'can_add',
            'edit'=>'can_edit',
            'delete'=>'can_delete',
            'approve'=>'can_approve',
            'export'=>'can_export',
            'print'=>'can_print'
        ][$action] ?? 'can_view';

        $q = DB::pdo()->prepare(
            "SELECT $col v
               FROM user_form_permissions
              WHERE user_id=?
                AND (site_id=? OR site_id IS NULL)
                AND module_key=?
                AND form_key=?
              ORDER BY site_id IS NULL ASC
              LIMIT 1"
        );
        $q->execute([$u['id'], site_id(), $module, $form]);
        $r = $q->fetch();

        return $r ? (bool)$r['v'] : self::canModule($module);
    }
}

// build: V241 build 2026-12-30
