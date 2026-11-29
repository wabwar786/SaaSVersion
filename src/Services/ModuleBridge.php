<?php
namespace Aio\Services;

use Aio\DB;
use PDO;

/**
 * ModuleBridge — approved UI ke generic module engine (records-list/save/delete)
 * ko REAL relational tables par map karta hai, UI contract change kiye baghair.
 *
 * UI shape wahi rehti hai jo MODULE_CONFIGS mein hai; yahan dono taraf translate
 * hota hai. Jo module yahan listed nahi, wo pehle ki tarah ui_records mein jata hai.
 *
 * Side effects real hain: wastage stock ghatata hai, expenses dashboard mein
 * aati hain, customers/suppliers POS aur purchasing ke saath share hote hain.
 */
final class ModuleBridge
{
    public const MODULES = ['customers', 'suppliers', 'expenses', 'wastage', 'menu', 'tables', 'printers',
                            /* V71 — yeh sab pehle `ui_records` mein likhte the: screen bharti
                               thi magar data POS/stock/reports kisi se juda nahi tha. */
                            'promotions', 'reservations', 'riders', 'staff', 'branches', 'loyalty'];

    /**
     * UI module -> DeleteService entity.
     * Pehle delete yahan hard-coded UPDATE se hota tha aur natija kabhi
     * user tak nahi pohanchta tha. Ab sab kuch DeleteService se guzarta
     * hai: wahi dependency checks, wahi tombstones, wahi audit.
     */
    private const DELETE_ENTITY = [
        'customers' => 'customer',
        'suppliers' => 'supplier',
        'expenses'  => 'expense',
        'menu'      => 'menu_item',
        'wastage'   => 'wastage',
        'tables'    => 'table',
        'printers'  => 'printer',
        'promotions'=> 'promotion',
        'reservations'=>'reservation',
        'riders'    => 'rider',
        'staff'     => 'staff',
    ];

    public static function handles(string $module): bool
    {
        return in_array($module, self::MODULES, true);
    }

    /* ============================ LIST ============================ */

    public static function list(string $module): array
    {
        return match ($module) {
            'customers' => self::listCustomers(),
            'suppliers' => self::listSuppliers(),
            'expenses'  => self::listExpenses(),
            'wastage'   => self::listWastage(),
            'menu'      => self::listMenu(),
            'tables'    => self::listTables(),
            'printers'  => self::listPrinters(),
            'promotions'=> self::listPromotions(),
            'reservations'=>self::listReservations(),
            'riders'    => self::listRiders(),
            'staff'     => self::listStaff(),
            'branches'  => self::listBranches(),
            'loyalty'   => self::listLoyalty(),
            default     => [],
        };
    }

    /* ============================ SAVE ============================ */

    /** Returns the record id (new or existing). */
    /* ============================================================
       V204 — SAVE PAR BHI IJAZAT.
       Pehle sirf delete par permission dekhi jati thi; save par koi nahi.
       Cashier seedhi API se menu ki price 1 kar deta, promotion / staff /
       table / printer bana leta. Ab wahi module + form ijazat jo delete
       par lagti hai (naya = add, purana = edit). Cashier ke do kaam
       chalte rehte hain: POS se customer (discount nahi — V203), aur
       shift se expense (galle se kharcha).
       ============================================================ */
    public static function maySave(string $module, bool $isNew): bool
    {
        if (\Aio\Auth::isAdmin()) return true;
        if ($module === 'customers' && (\Aio\Auth::canModule('customers') || \Aio\Auth::canModule('pos'))) return true;
        if ($module === 'expenses'  && (\Aio\Auth::canModule('expenses')  || \Aio\Auth::canModule('shift'))) return true;
        $ent = self::DELETE_ENTITY[$module] ?? null;
        $pm  = $ent ? DeleteService::permOf($ent) : null;
        if (!$pm || $pm['module'] === '') return \Aio\Auth::isManager();
        return \Aio\Auth::can($pm['module'], $pm['form'], $isNew ? 'add' : 'edit');
    }

    public static function save(string $module, string $id, array $d): string
    {
        if (!self::maySave($module, $id === '')) {
            throw new \RuntimeException('You do not have permission to save '.$module.'. Please contact your administrator.');
        }
        return match ($module) {
            'customers' => self::saveCustomer($id, $d),
            'suppliers' => self::saveSupplier($id, $d),
            'expenses'  => self::saveExpense($id, $d),
            'wastage'   => self::saveWastage($id, $d),
            'menu'      => self::saveMenu($id, $d),
            'tables'    => self::saveTable($id, $d),
            'printers'  => self::savePrinter($id, $d),
            'promotions'=> self::savePromotion($id, $d),
            'reservations'=>self::saveReservation($id, $d),
            'riders'    => self::saveRider($id, $d),
            'staff'     => self::saveStaff($id, $d),
            default     => throw new \RuntimeException('Unsupported module: '.$module),
        };
    }

    /* ============================ DELETE ============================ */

    /**
     * @param string $mode 'auto' | 'force' | 'deactivate'
     * @return array DeleteService ka poora natija — BLOCKED ki soorat mein
     *               asli wajah bhi saath jati hai (pehle sirf khamoshi thi).
     */
    public static function delete(string $module, string $id, string $mode = 'auto', string $reason = ''): array
    {
        $entity = self::DELETE_ENTITY[$module] ?? null;
        if ($entity === null) throw new \RuntimeException('Unsupported module: '.$module);
        return DeleteService::delete($entity, $id, $mode, $reason);
    }


    /* ------------------------- tables & floors -------------------------

       Yeh page pehle `ui_records` mein likhta tha jabke POS asli
       `dining_tables` se padhta hai — do alag jagah. Is liye yahan
       banayi hui table POS par kabhi nazar nahi aati thi aur yahan
       delete karne ka POS par koi asar hi nahi hota tha. Ab dono ek
       hi table par hain. */

    private static function listTables(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT dt.id, dt.display_name name, dt.seats, dt.status,
                    COALESCE(f.name,'Main Floor') floor,
                    COALESCE((SELECT o.grand_total FROM orders o
                               WHERE o.table_id = dt.id AND o.order_status='OPEN'
                               ORDER BY o.created_at DESC LIMIT 1),0) bill
               FROM dining_tables dt
               LEFT JOIN floors f ON f.id = dt.floor_id
              WHERE dt.tenant_id=? AND dt.site_id=? AND dt.deleted_at IS NULL
              ORDER BY f.sort_order, dt.display_name"
        );
        $q->execute([tenant_id(), site_id()]);
        $map = ['AVAILABLE' => 'Free', 'OCCUPIED' => 'Occupied', 'RESERVED' => 'Reserved'];
        return array_map(fn($x) => [
            'id' => $x['id'], 'name' => $x['name'], 'floor' => $x['floor'],
            'seats' => (int)$x['seats'], 'bill' => (float)$x['bill'],
            'status' => $map[strtoupper((string)$x['status'])] ?? 'Free',
        ], $q->fetchAll());
    }

    private static function saveTable(string $id, array $d): string
    {
        $p = DB::pdo();
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '') throw new \RuntimeException('Table name required');
        $seats = max(1, (int)($d['seats'] ?? 4));
        $status = ['Free' => 'AVAILABLE', 'Occupied' => 'OCCUPIED', 'Reserved' => 'RESERVED'][$d['status'] ?? 'Free'] ?? 'AVAILABLE';

        $floorName = trim((string)($d['floor'] ?? '')) ?: 'Main Floor';
        $fq = $p->prepare("SELECT id FROM floors WHERE site_id=? AND name=? AND deleted_at IS NULL LIMIT 1");
        $fq->execute([site_id(), $floorName]);
        $fid = $fq->fetchColumn();
        if (!$fid) {
            $fid = uuid();
            $p->prepare("INSERT INTO floors(id,tenant_id,site_id,name,sort_order,is_active) VALUES(?,?,?,?,9,1)")
              ->execute([$fid, tenant_id(), site_id(), $floorName]);
        }

        if ($id !== '') {
            $st = $p->prepare("UPDATE dining_tables SET display_name=?, floor_id=?, seats=?, status=?, updated_at=NOW(6)
                                WHERE id=? AND tenant_id=? AND site_id=?");
            $st->execute([$name, $fid, $seats, $status, $id, tenant_id(), site_id()]);
            return $id;
        }
        $dupe = $p->prepare("SELECT id FROM dining_tables WHERE site_id=? AND display_name=? AND deleted_at IS NULL LIMIT 1");
        $dupe->execute([site_id(), $name]);
        if ($dupe->fetchColumn()) throw new \RuntimeException('A table with this name already exists');

        $id = uuid();
        $code = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 10))
              ?: ('T'.substr(str_replace('-', '', $id), 0, 4));
        $p->prepare("INSERT INTO dining_tables(id,tenant_id,site_id,floor_id,table_code,display_name,seats,shape,status,is_active)
                     VALUES(?,?,?,?,?,?,?,'SQUARE',?,1)")
          ->execute([$id, tenant_id(), site_id(), $fid, $code, $name, $seats, $status]);
        return $id;
    }

    /* =====================================================================
       V71 — pehle yeh sab `ui_records` mein likhte the.
       Screen bharti thi aur data bhi bacha rehta tha, MAGAR kisi asli
       cheez se juda nahi tha: promotion banayein to POS ko pata nahi
       chalta tha, rider assign karein to delivery ko pata nahi chalta
       tha, staff banayein to login nahi banta tha. Ab asli tables par.
       ===================================================================== */

    /* ------------------------- promotions ------------------------- */

    private static function listPromotions(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT id, name, promotion_type, code, starts_at, ends_at, rules_json, is_active
               FROM promotions
              WHERE tenant_id=? AND site_id=? AND deleted_at IS NULL
              ORDER BY is_active DESC, starts_at DESC");
        $q->execute([tenant_id(), site_id()]);
        $types = ['PERCENT'=>'Percent off','AMOUNT'=>'Amount off','BOGO'=>'Buy one get one','COMBO'=>'Combo deal'];
        return array_map(function ($x) use ($types) {
            $r = json_decode((string)($x['rules_json'] ?? ''), true) ?: [];
            $now = date('Y-m-d H:i:s');
            $live = ((int)$x['is_active'] === 1)
                 && (!$x['starts_at'] || $x['starts_at'] <= $now)
                 && (!$x['ends_at']   || $x['ends_at']   >= $now);
            return [
                'id'    => $x['id'],
                'name'  => (string)$x['name'],
                'type'  => $types[strtoupper((string)$x['promotion_type'])] ?? (string)$x['promotion_type'],
                'code'  => (string)($x['code'] ?? ''),
                'value' => (float)($r['value'] ?? 0),
                'min'   => (float)($r['min_bill'] ?? 0),
                'from'  => substr((string)($x['starts_at'] ?? ''), 0, 10),
                'to'    => substr((string)($x['ends_at'] ?? ''), 0, 10),
                'status'=> $live ? 'Live' : ((int)$x['is_active'] === 1 ? 'Scheduled' : 'Inactive'),
            ];
        }, $q->fetchAll());
    }

    private static function savePromotion(string $id, array $d): string
    {
        $p = DB::pdo();
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '') throw new \RuntimeException('Promotion name is required');

        $types = ['Percent off'=>'PERCENT','Amount off'=>'AMOUNT','Buy one get one'=>'BOGO','Combo deal'=>'COMBO'];
        $type  = $types[(string)($d['type'] ?? '')] ?? 'PERCENT';
        $val   = (float)($d['value'] ?? 0);
        if ($type === 'PERCENT' && ($val <= 0 || $val > 100)) {
            throw new \RuntimeException('Percent discount must be between 0 and 100.');
        }
        $rules = json_encode(['value' => $val, 'min_bill' => (float)($d['min'] ?? 0)]);
        $from  = trim((string)($d['from'] ?? '')) ?: null;
        $to    = trim((string)($d['to'] ?? '')) ?: null;
        if ($from && $to && $from > $to) throw new \RuntimeException('The end date is before the start date.');
        $act   = (string)($d['status'] ?? 'Live') === 'Inactive' ? 0 : 1;
        $code  = strtoupper(trim((string)($d['code'] ?? ''))) ?: null;

        if ($id !== '') {
            $p->prepare("UPDATE promotions SET name=?,promotion_type=?,code=?,starts_at=?,ends_at=?,
                                rules_json=?,is_active=?,updated_at=NOW(6)
                          WHERE id=? AND tenant_id=? AND site_id=?")
              ->execute([$name,$type,$code,$from,$to,$rules,$act,$id,tenant_id(),site_id()]);
            return $id;
        }
        $id = uuid();
        $p->prepare("INSERT INTO promotions(id,tenant_id,site_id,name,promotion_type,code,starts_at,ends_at,rules_json,is_active)
                     VALUES(?,?,?,?,?,?,?,?,?,?)")
          ->execute([$id,tenant_id(),site_id(),$name,$type,$code,$from,$to,$rules,$act]);
        return $id;
    }

    /* ------------------------- reservations ------------------------- */

    private static function listReservations(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT r.id, r.reservation_no, r.guest_name, r.guest_phone, r.reservation_at,
                    r.guest_count, r.deposit_amount, r.status, r.notes,
                    r.table_id, COALESCE(dt.display_name,'') AS table_name
               FROM reservations r
               LEFT JOIN dining_tables dt ON dt.id = r.table_id
              WHERE r.tenant_id=? AND r.site_id=? AND r.deleted_at IS NULL
                AND r.reservation_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
              ORDER BY r.reservation_at");
        $q->execute([tenant_id(), site_id()]);
        return array_map(fn($x) => [
            'id'      => $x['id'],
            'ref'     => (string)$x['reservation_no'],
            'name'    => (string)$x['guest_name'],
            'phone'   => (string)($x['guest_phone'] ?? ''),
            'when'    => substr((string)$x['reservation_at'], 0, 16),
            'guests'  => (int)$x['guest_count'],
            'deposit' => (float)$x['deposit_amount'],
            'status'  => ucfirst(strtolower((string)$x['status'])),
            'notes'   => (string)($x['notes'] ?? ''),
            'table'   => (string)($x['table_id'] ?? ''),
            'table_name' => (string)($x['table_name'] ?? ''),
        ], $q->fetchAll());
    }

    private static function saveReservation(string $id, array $d): string
    {
        $p = DB::pdo();
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '') throw new \RuntimeException('Guest name is required');
        $when = trim((string)($d['when'] ?? ''));
        if ($when === '') throw new \RuntimeException('Reservation date and time are required');
        $when = str_replace('T', ' ', $when);
        if (strlen($when) === 16) $when .= ':00';

        $status = strtoupper((string)($d['status'] ?? 'Booked'));
        if (!in_array($status, ['BOOKED','SEATED','CANCELLED','NO_SHOW'], true)) $status = 'BOOKED';

        /* V83 — ek hi table par do bookings na lag jayen. */
        $table = trim((string)($d['table'] ?? '')) ?: null;
        if ($table && !CatalogService::tableFree($table, $when, 90, $id)) {
            throw new \RuntimeException('That table is already booked around this time. Pick another table or time.');
        }

        if ($id !== '') {
            $p->prepare("UPDATE reservations SET guest_name=?,guest_phone=?,reservation_at=?,guest_count=?,
                                deposit_amount=?,status=?,notes=?,table_id=?,updated_at=NOW(6)
                          WHERE id=? AND tenant_id=? AND site_id=?")
              ->execute([$name,(string)($d['phone']??''),$when,max(1,(int)($d['guests']??2)),
                         (float)($d['deposit']??0),$status,(string)($d['notes']??''),$table,
                         $id,tenant_id(),site_id()]);
            return $id;
        }
        $id = uuid();
        $p->prepare("INSERT INTO reservations(id,tenant_id,site_id,reservation_no,guest_name,guest_phone,
                        reservation_at,guest_count,deposit_amount,status,notes,table_id)
                     VALUES(?,?,?,?,?,?,?,?,?,?,?,?)")
          ->execute([$id,tenant_id(),site_id(),'RS-'.date('ymd-His'),$name,(string)($d['phone']??''),
                     $when,max(1,(int)($d['guests']??2)),(float)($d['deposit']??0),$status,
                     (string)($d['notes']??''),$table]);
        return $id;
    }

    /* ------------------------- riders ------------------------- */

    private static function listRiders(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT r.id, r.name, r.phone, r.vehicle_no, r.status, r.cash_held,
                    (SELECT COUNT(*) FROM delivery_orders d
                      WHERE d.rider_id = r.id AND d.delivery_status IN ('ASSIGNED','PICKED_UP')) AS active_jobs,
                    (SELECT COUNT(*) FROM delivery_orders d
                      WHERE d.rider_id = r.id AND DATE(d.delivered_at) = CURDATE()) AS today_done
               FROM riders r
              WHERE r.tenant_id=? AND r.site_id=? AND r.deleted_at IS NULL
              ORDER BY r.name");
        $q->execute([tenant_id(), site_id()]);
        return array_map(fn($x) => [
            'id'       => $x['id'],
            'name'     => (string)$x['name'],
            'phone'    => (string)($x['phone'] ?? ''),
            'vehicle'  => (string)($x['vehicle_no'] ?? ''),
            'active'   => (int)$x['active_jobs'],
            'today'    => (int)$x['today_done'],
            'cash'     => (float)$x['cash_held'],
            'status'   => ucfirst(strtolower((string)$x['status'])),
        ], $q->fetchAll());
    }

    private static function saveRider(string $id, array $d): string
    {
        $p = DB::pdo();
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '') throw new \RuntimeException('Rider name is required');
        $status = strtoupper((string)($d['status'] ?? 'Available'));
        if (!in_array($status, ['AVAILABLE','BUSY','OFF'], true)) $status = 'AVAILABLE';

        if ($id !== '') {
            $p->prepare("UPDATE riders SET name=?,phone=?,vehicle_no=?,status=?,updated_at=NOW(6)
                          WHERE id=? AND tenant_id=? AND site_id=?")
              ->execute([$name,(string)($d['phone']??''),(string)($d['vehicle']??''),$status,$id,tenant_id(),site_id()]);
            return $id;
        }
        $id = uuid();
        $p->prepare("INSERT INTO riders(id,tenant_id,site_id,name,phone,vehicle_no,status,cash_held)
                     VALUES(?,?,?,?,?,?,?,0)")
          ->execute([$id,tenant_id(),site_id(),$name,(string)($d['phone']??''),(string)($d['vehicle']??''),$status]);
        return $id;
    }

    /* ------------------------- staff ------------------------- */

    private static function listStaff(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT ep.id, ep.employee_no, ep.full_name, ep.job_title, ep.employment_status, ep.hire_date,
                    COALESCE(r.name,'-') AS role_name,
                    CASE WHEN u.id IS NULL THEN 'No' ELSE 'Yes' END AS has_login
               FROM employee_profiles ep
               LEFT JOIN users u      ON u.id = ep.user_id AND u.deleted_at IS NULL
               LEFT JOIN user_roles ur ON ur.user_id = u.id
               LEFT JOIN roles r      ON r.id = ur.role_id
              WHERE ep.tenant_id=? AND ep.site_id=?
              GROUP BY ep.id
              ORDER BY ep.full_name");
        $q->execute([tenant_id(), site_id()]);
        return array_map(fn($x) => [
            'id'     => $x['id'],
            'code'   => (string)($x['employee_no'] ?? ''),
            'name'   => (string)$x['full_name'],
            'role'   => (string)$x['job_title'] ?: (string)$x['role_name'],
            'login'  => (string)$x['has_login'],
            'joined' => substr((string)($x['hire_date'] ?? ''), 0, 10),
            'status' => ucfirst(strtolower((string)$x['employment_status'])),
        ], $q->fetchAll());
    }

    private static function saveStaff(string $id, array $d): string
    {
        $p = DB::pdo();
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '') throw new \RuntimeException('Staff name is required');
        $status = strtoupper((string)($d['status'] ?? 'Active'));
        if (!in_array($status, ['ACTIVE','INACTIVE','LEFT'], true)) $status = 'ACTIVE';
        $join = trim((string)($d['joined'] ?? '')) ?: null;

        if ($id !== '') {
            $p->prepare("UPDATE employee_profiles SET employee_no=?,full_name=?,job_title=?,
                                employment_status=?,hire_date=?,updated_at=NOW(6)
                          WHERE id=? AND tenant_id=? AND site_id=?")
              ->execute([(string)($d['code']??''),$name,(string)($d['role']??''),$status,$join,$id,tenant_id(),site_id()]);
            return $id;
        }
        $id = uuid();
        $p->prepare("INSERT INTO employee_profiles(id,tenant_id,site_id,employee_no,full_name,job_title,
                        employment_status,hire_date)
                     VALUES(?,?,?,?,?,?,?,?)")
          ->execute([$id,tenant_id(),site_id(),(string)($d['code']??''),$name,(string)($d['role']??''),$status,$join]);
        return $id;
    }

    /* ------------------------- branches (read-only) ------------------------- */

    private static function listBranches(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT s.id, s.code, s.name, s.site_type, s.phone, s.address_text, s.status,
                    (SELECT COUNT(*) FROM users u WHERE u.tenant_id=s.tenant_id AND u.deleted_at IS NULL) AS staff,
                    (SELECT COALESCE(SUM(o.grand_total),0) FROM orders o
                      WHERE o.site_id=s.id AND o.order_status<>'VOID'
                        AND DATE(COALESCE(o.closed_at,o.created_at))=CURDATE()) AS today_sales
               FROM sites s
              WHERE s.tenant_id=? AND s.deleted_at IS NULL
              ORDER BY s.name");
        $q->execute([tenant_id()]);
        return array_map(fn($x) => [
            'id'     => $x['id'],
            'code'   => (string)($x['code'] ?? ''),
            'name'   => (string)$x['name'],
            'type'   => (string)($x['site_type'] ?? ''),
            'phone'  => (string)($x['phone'] ?? ''),
            'today'  => (float)$x['today_sales'],
            'status' => ucfirst(strtolower((string)$x['status'])),
        ], $q->fetchAll());
    }

    /* ------------------------- loyalty (read-only) ------------------------- */

    private static function listLoyalty(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT c.id, c.full_name, c.phone,
                    COUNT(o.id) AS visits,
                    COALESCE(SUM(o.grand_total),0) AS spend,
                    MAX(DATE(COALESCE(o.closed_at,o.created_at))) AS last_visit
               FROM customers c
               LEFT JOIN orders o ON o.customer_id = c.id AND o.order_status <> 'VOID'
              WHERE c.tenant_id=? AND c.deleted_at IS NULL
              GROUP BY c.id
             HAVING visits > 0
              ORDER BY spend DESC LIMIT 200");
        $q->execute([tenant_id()]);
        return array_map(function ($x) {
            $spend = (float)$x['spend'];
            /* Tier khud kharch se banta hai — koi alag table nahi, is liye
               yeh hamesha asli hota hai aur purana nahi parta. */
            $tier = $spend >= 100000 ? 'Gold' : ($spend >= 30000 ? 'Silver' : 'Bronze');
            return [
                'id'     => $x['id'],
                'name'   => (string)$x['full_name'],
                'phone'  => (string)($x['phone'] ?? ''),
                'visits' => (int)$x['visits'],
                'spend'  => $spend,
                'points' => (int)floor($spend / 100),
                'last'   => (string)($x['last_visit'] ?? ''),
                'tier'   => $tier,
            ];
        }, $q->fetchAll());
    }

    /* ------------------------- printers -------------------------

       Yeh page bhi `ui_records` mein likhta tha jabke POS asli
       `printers` table se KOT bhejta hai. Yani yahan banaya hua printer
       kabhi print karta hi nahi tha. Aur "Status" ka dropdown user khud
       set karta tha — woh raye thi, haqeeqat nahi. Ab dono ek hi table
       par hain aur status asli test se aata hai. */

    private static function listPrinters(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT id, name, printer_type, station_code, connection_type,
                    ip_address, port_no, windows_name, paper_width_mm, is_default, is_active
               FROM printers
              WHERE tenant_id=? AND site_id=? AND deleted_at IS NULL
              ORDER BY is_default DESC, name");
        $q->execute([tenant_id(), site_id()]);
        $types = ['RECEIPT' => 'Receipt Printer', 'KITCHEN' => 'KOT Printer',
                  'BAR' => 'Bar Printer', 'LABEL' => 'Label Printer'];
        return array_map(fn($x) => [
            'id'       => $x['id'],
            'name'     => $x['name'],
            'type'     => $types[strtoupper((string)$x['printer_type'])] ?? (string)$x['printer_type'],
            'location' => (string)($x['station_code'] ?? ''),
            'ip'       => (string)($x['ip_address'] ?? ''),
            'port'     => (int)($x['port_no'] ?? 0) ?: 9100,
            'conn'     => (string)$x['connection_type'],
            'winname'  => (string)($x['windows_name'] ?? ''),
            'paper'    => (int)($x['paper_width_mm'] ?? 80),
            'default'  => ((int)$x['is_default'] === 1) ? 'Yes' : 'No',
            'status'   => ((int)$x['is_active'] === 1) ? 'Active' : 'Inactive',
        ], $q->fetchAll());
    }

    private static function savePrinter(string $id, array $d): string
    {
        $p = DB::pdo();
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '') throw new \RuntimeException('Printer name is required');

        $types = ['Receipt Printer' => 'RECEIPT', 'KOT Printer' => 'KITCHEN',
                  'Bar Printer' => 'BAR', 'Label Printer' => 'LABEL'];
        $type = $types[(string)($d['type'] ?? '')] ?? 'RECEIPT';
        /* V69 — form ab sirf 5 fields bhejta hai. Baqi ki mehfooz
           defaults yahan lagti hain; purani rows ke liye jo value pehle
           se maujood hai wo mehfooz rehti hai (neeche UPDATE mein
           COALESCE). */
        $ip   = trim((string)($d['ip'] ?? ''));
        $conn = $ip !== '' ? 'NETWORK' : (trim((string)($d['winname'] ?? '')) !== '' ? 'WINDOWS' : strtoupper(trim((string)($d['conn'] ?? 'NETWORK'))));   /* V214 */
        $port = (int)($d['port'] ?? 0) ?: 9100;
        $win  = trim((string)($d['winname'] ?? ''));
        $paper= (int)($d['paper'] ?? 80) ?: 80;
        $isDef= (string)($d['default'] ?? 'No') === 'Yes' ? 1 : 0;
        $act  = array_key_exists('status', $d) ? ((string)$d['status'] === 'Active' ? 1 : 0) : 1;

        if ($ip === '' && $win === '') {
            throw new \RuntimeException('Enter the printer IP address (for example 192.168.1.20), or the Windows share name of a USB printer.');
        }

        if ($id !== '') {
            $st = $p->prepare("UPDATE printers SET name=?, printer_type=?, station_code=?, connection_type=?,
                                      ip_address=?, port_no=?, windows_name=?, paper_width_mm=?,
                                      is_default=?, is_active=?, updated_at=NOW(6)
                                WHERE id=? AND tenant_id=? AND site_id=?");
            $st->execute([$name, $type, (string)($d['location'] ?? ''), $conn, $ip ?: null, $port,
                          $win ?: null, $paper, $isDef, $act, $id, tenant_id(), site_id()]);
        } else {
            $id = uuid();
            $p->prepare("INSERT INTO printers(id,tenant_id,site_id,name,printer_type,station_code,connection_type,
                                              ip_address,port_no,windows_name,paper_width_mm,is_default,is_active)
                         VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)")
              ->execute([$id, tenant_id(), site_id(), $name, $type, (string)($d['location'] ?? ''), $conn,
                         $ip ?: null, $port, $win ?: null, $paper, $isDef, $act]);
        }

        /* Ek hi default reh sakta hai. */
        if ($isDef) {
            $p->prepare("UPDATE printers SET is_default=0 WHERE site_id=? AND id<>?")
              ->execute([site_id(), $id]);
        }
        return $id;
    }

    /* ------------------------- menu ------------------------- */

    private static function listMenu(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT mi.id, mi.name, mi.base_price price, mi.is_active,
                    COALESCE(mc.name,'General') category,
                    COALESCE(r.food_cost_amount,
                             mi.direct_inventory_qty * ii.avg_cost_per_stock_unit, 0) cost
               FROM menu_items mi
               LEFT JOIN menu_categories mc ON mc.id = mi.category_id
               LEFT JOIN recipes r ON r.menu_item_id = mi.id AND r.is_current = 1 AND r.variant_id IS NULL
               LEFT JOIN inventory_items ii ON ii.id = mi.direct_inventory_item_id
              WHERE mi.tenant_id=? AND mi.site_id=? AND mi.deleted_at IS NULL
              ORDER BY mi.created_at DESC"
        );
        $q->execute([tenant_id(), site_id()]);
        return array_map(fn($x) => [
            'id' => $x['id'], 'name' => $x['name'], 'category' => $x['category'],
            'price' => (float)$x['price'], 'cost' => round((float)$x['cost'], 2),
            'status' => ((int)$x['is_active']) ? 'Active' : 'Inactive',
        ], $q->fetchAll());
    }

    /** Menu & Categories page ka save — POS grid mein foran reflect hota hai. */
    private static function saveMenu(string $id, array $d): string
    {
        $p = DB::pdo();
        $name  = trim((string)($d['name'] ?? ''));
        $price = (float)($d['price'] ?? 0);
        if ($name === '' || $price <= 0) throw new \RuntimeException('Item name and valid price required');
        $active = (strtolower((string)($d['status'] ?? 'Active')) !== 'inactive') ? 1 : 0;

        $catName = trim((string)($d['category'] ?? 'General')) ?: 'General';
        $cq = $p->prepare("SELECT id FROM menu_categories WHERE site_id=? AND name=? AND deleted_at IS NULL LIMIT 1");
        $cq->execute([site_id(), $catName]);
        $cid = $cq->fetchColumn();
        if (!$cid) {
            $cid = uuid();
            $p->prepare("INSERT INTO menu_categories(id,tenant_id,site_id,name,icon_text,sort_order,is_active) VALUES(?,?,?,?,'•',99,1)")
              ->execute([$cid, tenant_id(), site_id(), $catName]);
        }

        if ($id !== '') {
            $p->prepare("UPDATE menu_items SET name=?, category_id=?, base_price=?, is_active=?, updated_at=NOW(6) WHERE id=? AND tenant_id=? AND site_id=?")
              ->execute([$name, $cid, $price, $active, $id, tenant_id(), site_id()]);
            return $id;
        }
        $dupe = $p->prepare("SELECT id FROM menu_items WHERE site_id=? AND name=? AND deleted_at IS NULL LIMIT 1");
        $dupe->execute([site_id(), $name]);
        if ($dupe->fetchColumn()) throw new \RuntimeException('A menu item with this name already exists');
        $id = uuid();
        $p->prepare("INSERT INTO menu_items(id,tenant_id,site_id,category_id,name,item_type,consumption_type,base_price,is_active,is_online,is_pos) VALUES(?,?,?,?,?,'STANDARD','NONE',?,?,1,1)")
          ->execute([$id, tenant_id(), site_id(), $cid, $name, $price, $active]);
        return $id;
    }

    /* ------------------------- customers ------------------------- */

    private static function listCustomers(): array
    {
        if (self::isRetail()) return self::listRetailCustomers();
        $q = DB::pdo()->prepare(
            "SELECT c.id, c.full_name name, c.phone, c.customer_type type, c.status,
                    COALESCE(c.discount_pct,0) discount,
                    ca.address_text address, ca.area,
                    (SELECT COUNT(*) FROM orders o WHERE o.customer_id=c.id) orders,
                    (SELECT COALESCE(SUM(o.grand_total),0) FROM orders o WHERE o.customer_id=c.id AND o.order_status='CLOSED') spend
               FROM customers c
               LEFT JOIN customer_addresses ca ON ca.customer_id=c.id AND ca.is_default=1
              WHERE c.tenant_id=? AND c.deleted_at IS NULL AND c.status<>'INACTIVE'
              ORDER BY c.created_at DESC"
        );
        $q->execute([tenant_id()]);
        return array_map(fn($x) => [
            'id' => $x['id'], 'name' => $x['name'], 'phone' => $x['phone'] ?: '',
            'type' => ucfirst(strtolower((string)$x['type'] ?: 'Regular')),
            /* V157 — customer ka tay-shuda discount. POS usay chunte hi
               bill par lag jata hai (cashier phir bhi badal sakta hai). */
            'discount' => (float)($x['discount'] ?? 0),
            'address' => $x['address'] ?: '', 'area' => $x['area'] ?: '',
            'orders' => (int)$x['orders'], 'spend' => (float)$x['spend'],
            'status' => 'Active',
        ], $q->fetchAll());
    }

    /* ============================================================
       V191 — RETAIL CUSTOMER.

       Retail ka Customers form credit limit, opening balance, Retail /
       Wholesale type, area, loyalty points aur status bhejta hai. Yeh
       function restaurant ke liye bana tha aur in mein se KOI field save
       nahi karta tha. Audit mein: limit 10,000 likhi, DB mein 0. Khata,
       POS ki credit limit aur Wholesale ki khud-ba-khud keemat — sab is
       wajah se khokhle the.

       Sirf RETAIL business par yeh alag raasta chalta hai. Restaurant ka
       raasta (neeche) bilkul waisa hi hai.

       Opening balance sirf NAYE customer par, aur ledger mein 'OPENING'
       entry ke sath — taake khate ka hisaab ledger se mile. Baad mein
       balance sirf bill, wasooli aur return se badalta hai.
       ============================================================ */
    private static function isRetail(): bool
    {
        try { return \Aio\Auth::tenantIndustry() === 'RETAIL'; } catch (\Throwable $e) { return false; }
    }

    private static function listRetailCustomers(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT id, full_name, phone, area, customer_type, credit_limit, balance, loyalty_points, status
               FROM customers
              WHERE tenant_id=? AND deleted_at IS NULL
              ORDER BY full_name");
        $q->execute([tenant_id()]);
        return array_map(fn($x) => [
            'id' => $x['id'], 'name' => $x['full_name'], 'phone' => $x['phone'] ?: '',
            'area' => $x['area'] ?: '',
            'customer_type' => strcasecmp((string)$x['customer_type'], 'Wholesale') === 0 ? 'Wholesale' : 'Retail',
            'credit_limit' => (float)$x['credit_limit'], 'balance' => (float)$x['balance'],
            'loyalty_points' => (int)$x['loyalty_points'],
            'status' => strtoupper((string)$x['status']) === 'INACTIVE' ? 'Inactive' : 'Active',
        ], $q->fetchAll());
    }

    private static function saveRetailCustomer(string $id, array $d): string
    {
        $p = DB::pdo();
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '') throw new \RuntimeException('Customer name required');
        $type   = strcasecmp(trim((string)($d['customer_type'] ?? '')), 'Wholesale') === 0 ? 'Wholesale' : 'Retail';
        $limit  = max(0.0, (float)($d['credit_limit'] ?? 0));
        $points = max(0, (int)($d['loyalty_points'] ?? 0));
        $status = strcasecmp(trim((string)($d['status'] ?? '')), 'Inactive') === 0 ? 'INACTIVE' : 'ACTIVE';
        $area   = substr(trim((string)($d['area'] ?? '')), 0, 120);
        $phone  = (string)($d['phone'] ?? '');

        return DB::tx(function (\PDO $p) use ($id, $d, $name, $type, $limit, $points, $status, $area, $phone) {
            $exists = false;
            if ($id !== '') {
                $c = $p->prepare("SELECT COUNT(*) FROM customers WHERE id=? AND tenant_id=?");
                $c->execute([$id, tenant_id()]);
                $exists = (bool)$c->fetchColumn();
            }
            if ($exists) {
                $p->prepare("UPDATE customers SET full_name=?, phone=?, area=?, customer_type=?, credit_limit=?,
                                 loyalty_points=?, status=?, updated_at=NOW(6)
                             WHERE id=? AND tenant_id=?")
                  ->execute([$name, $phone, $area, $type, $limit, $points, $status, $id, tenant_id()]);
                return $id;
            }
            $id = uuid();
            $p->prepare("INSERT INTO customers(id,tenant_id,full_name,phone,area,customer_type,credit_limit,
                             balance,loyalty_points,status,created_at)
                         VALUES(?,?,?,?,?,?,?,0,?,?,NOW(6))")
              ->execute([$id, tenant_id(), $name, $phone, $area, $type, $limit, $points, $status]);
            $open = round((float)($d['balance'] ?? 0), 4);
            if (abs($open) > 0.0001) {
                $p->prepare("UPDATE customers SET balance=? WHERE id=? AND tenant_id=?")
                  ->execute([$open, $id, tenant_id()]);
                try {
                    $p->prepare("INSERT INTO rtl_customer_ledger(id,tenant_id,site_id,customer_id,entry_type,
                                     ref_table,ref_id,ref_no,debit,credit,balance_after,note,entry_at)
                                 VALUES(?,?,?,?, 'OPENING',NULL,NULL,NULL,?,?,?,?,NOW(6))")
                      ->execute([uuid(), tenant_id(), site_id(), $id, max(0, $open), max(0, -$open), $open,
                                 'Opening balance']);
                } catch (\Throwable $e) { /* ledger table na ho to balance phir bhi rahe */ }
            }
            return $id;
        });
    }

    private static function saveCustomer(string $id, array $d): string
    {
        if (self::isRetail()) return self::saveRetailCustomer($id, $d);
        $p = DB::pdo();
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '') throw new \RuntimeException('Customer name required');
        $type = strtoupper(trim((string)($d['type'] ?? 'REGULAR'))) ?: 'REGULAR';
        /* V157 — customer ka tay-shuda discount %.
           0 se 100 ke beech hi rehta hai: 0 se kam ka matlab bill barha
           dena hoga, aur 100 se zyada ka matlab manfi bill. Dono soorat
           mein hisaab ka koi matlab nahi banta, is liye yahin rok dete
           hain — screen par bharosa nahi kiya ja sakta. */
        $dp = (float)($d['discount'] ?? 0);
        if ($dp < 0)   $dp = 0;
        if ($dp > 100) $dp = 100;
        /* V203 — customer ka discount sirf Owner / Manager / Admin.
           Pehle cashier POS se 90% wala customer bana kar discount ki had
           (V202) se bach sakta tha. Cashier naya customer banaye to discount
           0 nahi to inkaar; purane customer ko edit kare to us ka discount
           wahi rehta hai jo manager ne rakha. */
        if (!\Aio\Auth::isManager()) {
            if ($id === '' && $dp > 0) throw new \RuntimeException('Customer discount sirf manager / owner set kar sakta hai.');
            if ($id !== '') {
                $cq = $p->prepare("SELECT COALESCE(discount_pct,0) FROM customers WHERE id=? AND tenant_id=?");
                $cq->execute([$id, tenant_id()]); $dp = (float)$cq->fetchColumn();
            }
        }
        if ($id !== '') {
            $p->prepare("UPDATE customers SET full_name=?, phone=?, customer_type=?, discount_pct=?, updated_at=NOW(6) WHERE id=? AND tenant_id=?")
              ->execute([$name, $d['phone'] ?? '', $type, $dp, $id, tenant_id()]);
        } else {
            $id = uuid();
            $p->prepare("INSERT INTO customers(id,tenant_id,full_name,phone,customer_type,discount_pct,status,created_at) VALUES(?,?,?,?,?,?,'ACTIVE',NOW(6))")
              ->execute([$id, tenant_id(), $name, $d['phone'] ?? '', $type, $dp]);
        }
        $addr = trim((string)($d['address'] ?? ''));
        if ($addr !== '') {
            $q = $p->prepare("SELECT id FROM customer_addresses WHERE customer_id=? AND is_default=1 LIMIT 1");
            $q->execute([$id]);
            if ($aid = $q->fetchColumn()) {
                $p->prepare("UPDATE customer_addresses SET address_text=?, area=? WHERE id=?")
                  ->execute([$addr, $d['area'] ?? '', $aid]);
            } else {
                $p->prepare("INSERT INTO customer_addresses(id,customer_id,label,address_text,area,is_default) VALUES(?,?,?,?,?,1)")
                  ->execute([uuid(), $id, 'Default', $addr, $d['area'] ?? '']);
            }
        }
        return $id;
    }

    /* ------------------------- suppliers ------------------------- */

    private static function listSuppliers(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT s.id, s.name, s.contact_person person, s.phone, s.city, s.category cat, s.status,
                    (SELECT COUNT(DISTINCT si.inventory_item_id) FROM supplier_items si WHERE si.supplier_id=s.id) items,
                    (SELECT COALESCE(SUM(gr.total_amount),0) FROM goods_receipts gr
                      WHERE gr.supplier_id=s.id AND gr.received_at>=DATE_FORMAT(CURDATE(),'%Y-%m-01')) mtd,
                    (SELECT COALESCE(SUM(gr.total_amount),0) FROM goods_receipts gr WHERE gr.supplier_id=s.id)
                    - (SELECT COALESCE(SUM(sp.amount),0) FROM supplier_payments sp WHERE sp.supplier_id=s.id) bal
               FROM suppliers s
              WHERE s.tenant_id=? AND s.deleted_at IS NULL AND s.status<>'INACTIVE'
              ORDER BY s.name"
        );
        $q->execute([tenant_id()]);
        return array_map(fn($x) => [
            'id' => $x['id'], 'name' => $x['name'], 'person' => $x['person'] ?: '',
            'phone' => $x['phone'] ?: '', 'city' => $x['city'] ?: '', 'cat' => $x['cat'] ?: 'General',
            'items' => (int)$x['items'], 'mtd' => (float)$x['mtd'], 'bal' => max(0, (float)$x['bal']),
            'status' => ucfirst(strtolower((string)$x['status'])),
        ], $q->fetchAll());
    }

    private static function saveSupplier(string $id, array $d): string
    {
        $p = DB::pdo();
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '') throw new \RuntimeException('Supplier name required');
        if ($id !== '') {
            $p->prepare("UPDATE suppliers SET name=?, contact_person=?, phone=?, city=?, category=?, status=?, updated_at=NOW(6) WHERE id=? AND tenant_id=?")
              ->execute([$name, $d['person'] ?? '', $d['phone'] ?? '', $d['city'] ?? '', $d['cat'] ?? 'General',
                         strtoupper((string)($d['status'] ?? 'ACTIVE')) === 'INACTIVE' ? 'INACTIVE' : 'ACTIVE',
                         $id, tenant_id()]);
        } else {
            $id = uuid();
            $p->prepare("INSERT INTO suppliers(id,tenant_id,site_id,name,contact_person,phone,city,category,status,created_at) VALUES(?,?,?,?,?,?,?,?,'ACTIVE',NOW(6))")
              ->execute([$id, tenant_id(), site_id(), $name, $d['person'] ?? '', $d['phone'] ?? '', $d['city'] ?? '', $d['cat'] ?? 'General']);
        }
        return $id;
    }

    /* ------------------------- expenses ------------------------- */

    private static function listExpenses(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT e.id, e.expense_no ref, DATE_FORMAT(e.expense_date,'%d %b %Y') date, e.amount,
                    e.payment_method method, e.description note, e.status, COALESCE(ec.name,'General') cat
               FROM expenses e
               LEFT JOIN expense_categories ec ON ec.id=e.category_id
              WHERE e.tenant_id=? AND e.site_id=? AND e.status<>'REJECTED' AND e.deleted_at IS NULL
              ORDER BY e.expense_date DESC, e.created_at DESC LIMIT 500"
        );
        $q->execute([tenant_id(), site_id()]);
        return array_map(fn($x) => [
            'id' => $x['id'], 'ref' => $x['ref'], 'date' => $x['date'], 'cat' => $x['cat'],
            'amount' => (float)$x['amount'], 'method' => ucfirst(strtolower((string)$x['method'])),
            'note' => $x['note'] ?: '', 'status' => ucfirst(strtolower((string)$x['status'])),
        ], $q->fetchAll());
    }

    private static function saveExpense(string $id, array $d): string
    {
        $p = DB::pdo();
        $amount = (float)($d['amount'] ?? 0);
        if ($amount <= 0) throw new \RuntimeException('Expense amount must be greater than zero');
        $catName = trim((string)($d['cat'] ?? 'General')) ?: 'General';
        $q = $p->prepare("SELECT id FROM expense_categories WHERE tenant_id=? AND name=? LIMIT 1");
        $q->execute([tenant_id(), $catName]);
        $cid = $q->fetchColumn();
        if (!$cid) {
            $cid = uuid();
            $p->prepare("INSERT INTO expense_categories(id,tenant_id,name,is_active) VALUES(?,?,?,1)")
              ->execute([$cid, tenant_id(), $catName]);
        }
        $method = strtoupper((string)($d['method'] ?? 'CASH')) ?: 'CASH';
        $note = (string)($d['note'] ?? '');
        if ($id !== '') {
            $p->prepare("UPDATE expenses SET category_id=?, amount=?, payment_method=?, description=?, updated_at=NOW(6) WHERE id=? AND tenant_id=? AND site_id=?")
              ->execute([$cid, $amount, $method, $note, $id, tenant_id(), site_id()]);
            return $id;
        }
        $id = uuid();
        $ref = trim((string)($d['ref'] ?? '')) ?: ('EXP-'.date('ymd').'-'.strtoupper(substr(str_replace('-', '', $id), 0, 4)));
        /* V198 — kharcha usi account (shift) se jure jo is user ka abhi khula
           hai. Pehle Expenses page ka kharcha kisi account se nahi jurta tha:
           POS parchi waqt dekh kar gin leti, magar "Shift / day closing" aur
           "Account wise" report 0 dikhati. Khula account na ho to khali. */
        $shiftId = null;
        try {
            $sq = $p->prepare("SELECT id FROM cashier_shifts WHERE site_id=? AND cashier_user_id=? AND status='OPEN'
                                ORDER BY opened_at DESC LIMIT 1");
            $sq->execute([site_id(), current_user()['id'] ?? '']);
            $shiftId = $sq->fetchColumn() ?: null;
        } catch (\Throwable $e) { $shiftId = null; }
        $p->prepare("INSERT INTO expenses(id,tenant_id,site_id,expense_no,expense_date,category_id,amount,payment_method,description,status,created_by_user_id,shift_id,created_at)
                     VALUES(?,?,?,?,CURDATE(),?,?,?,?,'APPROVED',?,?,NOW(6))")
          ->execute([$id, tenant_id(), site_id(), $ref, $cid, $amount, $method, $note, current_user()['id'] ?? null, $shiftId]);
        return $id;
    }

    /* ------------------------- wastage ------------------------- */

    private static function listWastage(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT sa.id, sa.adjustment_no ref, DATE_FORMAT(sa.requested_at,'%d %b %Y') date,
                    sa.reason_code reason, sa.note, ii.name item, u.code unit,
                    ABS(stl.qty_change) qty, ABS(stl.value_change) value
               FROM stock_adjustments sa
               JOIN stock_transactions st ON st.reference_type='STOCK_ADJUSTMENT' AND st.reference_id=sa.id
               JOIN stock_transaction_lines stl ON stl.stock_transaction_id=st.id
               JOIN inventory_items ii ON ii.id=stl.inventory_item_id
               JOIN units u ON u.id=ii.stock_unit_id
              WHERE sa.tenant_id=? AND sa.site_id=?
              ORDER BY sa.requested_at DESC LIMIT 500"
        );
        $q->execute([tenant_id(), site_id()]);
        return array_map(fn($x) => [
            'id' => $x['id'], 'ref' => $x['ref'], 'date' => $x['date'],
            'item' => $x['item'], 'qty' => (float)$x['qty'], 'unit' => $x['unit'],
            'reason' => $x['reason'] ?: 'WASTAGE', 'value' => (float)$x['value'],
            'note' => $x['note'] ?: '', 'status' => 'Posted',
        ], $q->fetchAll());
    }

    /**
     * Wastage save = REAL stock decrement:
     * stock_adjustments + stock_transactions/lines + stock_balances (via InventoryService).
     * UI field shape: { item | itemId, qty, reason, note }
     */
    private static function saveWastage(string $id, array $d): string
    {
        if ($id !== '') throw new \RuntimeException('Posted wastage cannot be edited. Post a correcting entry.');
        $qty = (float)($d['qty'] ?? 0);
        if ($qty <= 0) throw new \RuntimeException('Wastage quantity must be greater than zero');

        return DB::tx(function (PDO $p) use ($d, $qty) {
            // resolve inventory item by id or name
            $item = null;
            $raw = (string)($d['itemId'] ?? '');
            if ($raw !== '' && preg_match('/^[0-9a-f-]{36}$/i', $raw)) {
                $q = $p->prepare("SELECT id,name,avg_cost_per_stock_unit,default_storage_location_id FROM inventory_items WHERE id=? AND site_id=? AND deleted_at IS NULL");
                $q->execute([$raw, site_id()]);
                $item = $q->fetch();
            }
            if (!$item && !empty($d['item'])) {
                $q = $p->prepare("SELECT id,name,avg_cost_per_stock_unit,default_storage_location_id FROM inventory_items WHERE site_id=? AND name=? AND deleted_at IS NULL LIMIT 1");
                $q->execute([site_id(), (string)$d['item']]);
                $item = $q->fetch();
            }
            if (!$item) throw new \RuntimeException('Inventory item not found: '.(string)($d['item'] ?? $d['itemId'] ?? ''));

            $loc = $item['default_storage_location_id'];
            if (!$loc) {
                /* V146 — ek hi qanoon (InventoryService::defaultLocationId). */
                $q = $p->prepare("SELECT id FROM stock_locations WHERE site_id=? AND is_active=1
                                   ORDER BY FIELD(location_type,'KITCHEN','STORE','COLD_ROOM','BAR'), name LIMIT 1");
                $q->execute([site_id()]);
                $loc = $q->fetchColumn();
            }
            if (!$loc) throw new \RuntimeException('No stock location configured');

            $uid = current_user()['id'] ?? null;
            if (!$uid) throw new \RuntimeException('Login required');
            $said = uuid();
            $ref  = 'WST-'.date('ymd').'-'.strtoupper(substr(str_replace('-', '', $said), 0, 4));
            $reason = strtoupper(trim((string)($d['reason'] ?? 'WASTAGE'))) ?: 'WASTAGE';
            $p->prepare("INSERT INTO stock_adjustments(id,tenant_id,site_id,adjustment_no,reason_code,note,status,requested_by_user_id,approved_by_user_id,requested_at,approved_at)
                         VALUES(?,?,?,?,?,?,'APPROVED',?,?,NOW(6),NOW(6))")
              ->execute([$said, tenant_id(), site_id(), $ref, $reason, (string)($d['note'] ?? ''), $uid, $uid]);
              $uid = current_user()['id'] ?? null;
            if(!$uid) throw new \RuntimeException('Login required');

            InventoryService::postMovement($p, 'WASTAGE', 'STOCK_ADJUSTMENT', $said, $ref, [
                (object)[
                    'item_id' => $item['id'], 'location_id' => $loc,
                    'qty' => -$qty, 'unit_cost' => (float)$item['avg_cost_per_stock_unit'],
                    'source_order_item_id' => null,
                ],
            ], current_user()['id'] ?? null);

            return $said;
        });
    }
}

// build: V214 build 2026-11-29
