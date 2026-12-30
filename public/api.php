<?php
declare(strict_types=1);
/* API ka jawab HAMESHA saaf JSON hona is required.
   Aap ke server par MySQL 8 ke "Undefined array key" warnings seedhe
   response mein chhap gaye aur poora JSON kharab kar diya — browser ko
   sirf "Request failed" dikha. Warnings log mein jayen, response mein nahi. */
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
error_reporting(E_ALL);
require_once dirname(__DIR__).'/src/bootstrap.php';
use Aio\Auth;use Aio\DB;use Aio\Csrf;use Aio\Services\PageData;use Aio\Services\UserService;use Aio\Services\InventoryService;use Aio\Services\PurchaseService;use Aio\Services\RecipeService;use Aio\Services\PosService;use Aio\Services\Sync;use Aio\Services\Platform;use Aio\Services\ModuleBridge;use Aio\Services\DeleteService;use Aio\Services\SettingsService;use Aio\Services\FiscalService;use Aio\Services\BillTemplate;use Aio\Services\Licence;use Aio\Services\PrinterService;use Aio\Services\ReportService;use Aio\Services\OpsService;use Aio\Services\Guide;use Aio\Services\Audit;use Aio\Services\Scope;use Aio\Services\CatalogService;use Aio\Services\SelfService;use Aio\Services\RetailCatalog;use Aio\Services\RetailPos;use Aio\Services\RetailStock;use Aio\Services\RetailDocs;use Aio\Services\RetailReportService;use Aio\Services\RegionProfile;
header('Content-Type: application/json; charset=utf-8');
/* ============================================================
   API ka jawab kabhi cache na ho.

   GET requests (pos-boot, pos-holds, shift-current...) par na server
   koi Cache-Control bhejta tha, na client cache-buster lagata tha. Is
   liye browser purana jawab apne paas se de deta tha.

   Sab se saaf misaal: item delete karne ke baad POS menu dobara
   maangta hai, magar browser wahi PURANI list lauta deta hai jismein
   item maujood hai. Server par item ja chuka hota, screen par baitha
   rehta — aur Ctrl+Shift+R karne par gayab ho jata. Ghalti kahin aur
   dhoondi jati rahi.
   ============================================================ */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
/* V197 — bill band / badla hua: POS ko saaf code ke saath batao (dekho PosConflict). */
/* ============================================================
   V200 — KHULE BILL KE SAATH ACCOUNT BAND NAHI.
   Hold / KOT wala bill chhor kar account band hota to naye account ki
   Hold Bills mein woh nazar hi nahi aata tha — database mein khula,
   cashier ke liye gum. Ab account band karne se pehle yeh bill charge,
   cancel ya "Hand over" karne hote hain.
   ============================================================ */
function pos_open_bills_msg(string $shiftId):?string{
  $q=DB::pdo()->prepare("SELECT o.bill_no, COALESCE(dt.display_name,'') t, o.service_mode m, o.grand_total g
                           FROM orders o LEFT JOIN dining_tables dt ON dt.id=o.table_id
                          WHERE o.site_id=? AND o.shift_id=? AND o.order_status='OPEN'
                            AND o.table_id IS NULL   /* V201 — table bill kisi bhi counter se khulta hai: rokta nahi */
                          ORDER BY o.bill_no LIMIT 20");
  $q->execute([site_id(),$shiftId]); $rows=$q->fetchAll();
  if(!$rows) return null;
  $list=implode(', ',array_map(fn($r)=>'#'.$r['bill_no'].' ('.($r['t']!==''?$r['t']:ucwords(strtolower(str_replace('_',' ',$r['m'])))).', '.number_format((float)$r['g']).')',$rows));
  return count($rows).' bill(s) still open: '.$list.'. Charge or cancel them, or give them to the next cashier with "Hand over" — then close the account.';
}
/* V203 — discount ka manager password transaction se BAHAR parkho:
   ghalat koshish Audit log mein rahe (5 ghalat = 5 minute taala), aur
   PosService ko sirf "kis manager ne manzoor kiya" milta hai. Client
   khud `__` wale khane nahi bhej sakta. */
/* V204 — Owner / Admin (business ka malik). */
/* V205 — asli client IP. Cloud (Railway) par proxy apna IP REMOTE_ADDR
   mein rakhta hai aur asli IP X-Forwarded-For ke AAKHRI hisse mein jodta
   hai (pehle hisse client khud likh sakta hai). */
function client_ip():string{ return \Aio\Services\LoginGuard::ip(); }
function login_locked(string $key):?string{ return \Aio\Services\LoginGuard::locked($key); }
function login_failed(string $key):void{ \Aio\Services\LoginGuard::failed($key); }
/* V205 — public (bina login) order ki had: device (IP) aur branch. */
function public_order_guard(string $siteId,bool $byIp):void{
  $p=DB::pdo();
  $q=$p->prepare("SELECT COUNT(*) FROM qr_orders WHERE site_id=? AND status='PENDING'");$q->execute([$siteId]);
  if((int)$q->fetchColumn()>=30) fail('The restaurant is very busy right now — please call to order.',429);
  if($byIp){
    $q=$p->prepare("SELECT COUNT(*) FROM audit_log WHERE action='PUBLIC_ORDER' AND ip_address=? AND created_at>NOW(6)-INTERVAL 10 MINUTE");$q->execute([client_ip()]);
    if((int)$q->fetchColumn()>=10) fail('Too many orders from this device — please try again in a little while.',429);
  }
}
function public_order_log(string $tid,string $sid,string $oid,string $label):void{
  try{ DB::pdo()->prepare("INSERT INTO audit_log(id,tenant_id,site_id,action,module,record_id,record_label,ip_address,created_at) VALUES(?,?,?,'PUBLIC_ORDER','online',?,?,?,NOW(6))")
        ->execute([uuid(),$tid,$sid,$oid,substr($label,0,200),client_ip()]); }catch(Throwable $e){}
}
function pos_items_only(array &$d):void{
  foreach(['discount_amount','discount_pct','service_charge','tax_rate','tax_amount','delivery_charge','disc_pw','void_pw','customer_id','shift_id','payment_code','received_amount'] as $k) unset($d[$k]);
}
/* V204 — naya bill bina item ke na bane (khali khule bill shift close rokte the). */
function pos_need_items(array $d):void{
  if(trim((string)($d['order_id']??''))!=='') return;
  foreach((array)($d['items']??[]) as $i){ if(is_array($i)&&(float)($i['qty']??0)>0) return; }
  fail('The bill has no items.',422);
}
function is_owner():bool{ if(Auth::isAdmin())return true; $u=current_user()??[]; return stripos((string)($u['role']??''),'owner')!==false; }
/* V204 — manager password, har jagah ek hi pehra (5 ghalat = 5 minute taala). */
function mgr_pw_ok(string $pw,string $why,int $code=401):array{
  $r=PosService::managerByPassword($pw,$why);
  if(empty($r['ok']))fail($r['message'],!empty($r['locked'])?429:$code);
  return $r;
}
function pos_disc_pw(array &$d):void{
  foreach(array_keys($d) as $k){ if(strpos((string)$k,'__')===0) unset($d[$k]); }
  /* V204 — kitchen ja chuki qty kam / line hatane ki manzoori. */
  PosService::$voidMgr=null;
  PosService::$voidInfo=['reason'=>substr(trim((string)($d['void_reason']??'')),0,80),'note'=>substr(trim((string)($d['void_note']??'')),0,160)];
  $vp=(string)($d['void_pw']??''); unset($d['void_pw']);
  if($vp!==''){
    $vr=PosService::managerByPassword($vp,'void');
    if(!empty($vr['ok'])) PosService::$voidMgr=(string)$vr['manager'];
    else { http_response_code(409); header('Content-Type: application/json'); echo json_encode(['ok'=>false,'code'=>'VOID_APPROVAL','message'=>$vr['message']]); exit; }
  }
  $pw=(string)($d['disc_pw']??''); unset($d['disc_pw']);
  if($pw==='') return;
  $r=\Aio\Services\PosService::managerByPassword($pw,'discount');
  if(!empty($r['ok'])) $d['__disc_mgr']=(string)$r['manager'];
  elseif(!empty($r['locked'])){ http_response_code(409); header('Content-Type: application/json'); echo json_encode(['ok'=>false,'code'=>'DISC_LIMIT','message'=>$r['message']]); exit; }
}
function pos_conflict(\Aio\Services\PosConflict $e):never{
  http_response_code(409);
  echo json_encode(['ok'=>false,'code'=>$e->kind,'message'=>$e->getMessage(),
                    'bill_no'=>$e->billNo,'order_id'=>$e->orderId],JSON_UNESCAPED_UNICODE);
  exit;
}
function body():array{$x=json_decode(file_get_contents('php://input'),true);return is_array($x)?$x:[];}function ok($x=[]):never{echo json_encode(['ok'=>true]+$x,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}function fail($m,$s=400):never{
  /* 5xx ka matlab hai server ki apni kharabi — yeh Error Log mein jana
     chahiye. 4xx (ghalat password, khali khaana) rozana ki baat hai aur
     us se log bhar jata to koi asal kharabi nazar hi na aati. */
  if($s>=500){ try{ \Aio\Services\ErrorLog::op('api/'.(string)($_GET['action']??'?'),(string)$m,'ERROR'); }catch(Throwable $e){} }
  http_response_code($s);echo json_encode(['ok'=>false,'message'=>$m],JSON_UNESCAPED_UNICODE);exit;}function csrf_json(){if($_SERVER['REQUEST_METHOD']==='POST'){try{Csrf::verifyOrFail($_SERVER['HTTP_X_CSRF_TOKEN']??'');}catch(Throwable $e){
  /* 403 use kar rahe hain, 419 nahi: Apache non-standard status ko reason
     phrase ke baghair aage nahi bhejta aur client tak 500 pohanchta tha.
     `csrf` flag se client naya token le kar khud ek dafa retry kar leta hai. */
  http_response_code(403);
  echo json_encode(['ok'=>false,'csrf'=>true,'message'=>'Your security token expired. Retrying automatically - if this keeps happening, refresh the page.'],JSON_UNESCAPED_UNICODE);
  exit;
}}}
function shift_report(array $sh, ?string $until): array {
  /* ============================================================
     Shift ka hisaab AB US SHIFT KA hai, site ka nahi.

     Pehle yeh sirf WAQT dekhta tha: shift khulne se ab tak, poore site
     ke saare bills. Ek counter par to chalta tha, magar do cashier ek
     sath baithte hi dono ki closing report ek jaisi aa jati thi — har
     ek doosre ki sale apne naam par gin raha hota. Cash handover ka
     koi matlab hi nahi rehta tha, kyunke raqam kisi ek ke zimme thi hi
     nahi.

     Ab bills `shift_id` se jurte hain. Isi wajah se handover kaam karta
     hai: bill ka shift badalte hi uska paisa bhi agle cashier ke hisse
     mein chala jata hai.

     Waqt ki shart phir bhi lagi hai un purane bills ke liye jinke paas
     `shift_id` hai hi nahi (us build se pehle ke).
     ============================================================ */
  $p=DB::pdo();$from=$sh['opened_at'];$to=$until?:date('Y-m-d H:i:s.u');
  $sid=(string)($sh['id']??'');
  $scope = $sid!=='' ? "(o.shift_id=? OR (o.shift_id IS NULL AND o.closed_at>=? AND o.closed_at<=?))"
                     : "(o.closed_at>=? AND o.closed_at<=?)";
  $scopeArgs = $sid!=='' ? [$sid,$from,$to] : [$from,$to];

  $mq=$p->prepare("SELECT pm.method_type t, COALESCE(SUM(py.amount),0) a, COUNT(*) n
                     FROM payments py
                     JOIN payment_methods pm ON pm.id=py.payment_method_id
                     JOIN orders o ON o.id=py.order_id
                    WHERE py.site_id=? AND py.status='COMPLETED' AND $scope
                    GROUP BY pm.method_type");
  $mq->execute(array_merge([site_id()],$scopeArgs));
  $methods=[];$sales=0.0;foreach($mq->fetchAll() as $m){$methods[$m['t']]=['amount'=>(float)$m['a'],'count'=>(int)$m['n']];$sales+=(float)$m['a'];}
  $oq=$p->prepare("SELECT COUNT(*) c, COALESCE(SUM(o.grand_total),0) g, MIN(o.bill_no) f, MAX(o.bill_no) l
                     FROM orders o WHERE o.site_id=? AND o.order_status='CLOSED' AND $scope");
  $oq->execute(array_merge([site_id()],$scopeArgs));$o=$oq->fetch();
  $eq=$p->prepare("SELECT COALESCE(SUM(amount),0) allx FROM expenses WHERE site_id=? AND status='APPROVED' AND created_at>=? AND created_at<=?");
  $eq->execute([site_id(),$from,$to]);$e=$eq->fetch();
  /* ============================================================
     V173 — DARAZ KA HISAAB AB SIRF EK JAGAH HAI.

     Yahan apna alag hisaab lagta tha, aur `OpsService::shiftExpected()`
     ka apna. Dono alag natije dete thay:

       POS ka "Close account"      -> opening + cash - kharcha   (theek)
       Shift Management ka "Close" -> opening + cash             (galat)

     Yani ek hi shift do darwazon se band karein to expected do alag
     aate, aur jo parchi chhapti wo usi number ko dikhati jis raaste se
     band hui thi. Cashier ko wahi "difference" nazar aata tha.

     Ab dono `OpsService::tillPieces()` se lete hain — ek hi hisaab,
     ek hi natija, chahe kisi bhi darwaze se band karein.
     ============================================================ */
  $till=\Aio\Services\OpsService::tillPieces((string)($sh['id']??''));
  $cash=$till['cash']; $cashx=$till['expenses'];
  $expected=round($till['opening']+$cash-$cashx,2);
  /* V226 — refunds paid out of this account: shown as their own line,
     taken off the sale; cash refunds are already out of $cash. */
  $refBy=\Aio\Services\RefundService::byMethodForShift((string)($sh['id']??''));
  $refAll=0.0;$refN=0;foreach($refBy as $rb){$refAll+=$rb['amount'];$refN+=$rb['count'];}
  if($refAll>0){$methods['REFUNDS']=['amount'=>-$refAll,'count'=>$refN];$sales-=$refAll;}
  return ['shift_no'=>$sh['shift_no'],'opened_at'=>substr((string)$sh['opened_at'],0,16),'opening_cash'=>(float)$sh['opening_cash'],
          'orders'=>(int)$o['c'],'gross_sales'=>(float)$o['g'],'first_bill'=>$o['f'],'last_bill'=>$o['l'],
          'sales_total'=>$sales,'by_method'=>$methods,'cash_sales'=>$cash,'refunds'=>$refAll,'cash_refunds'=>(float)($till['refunds']??0),
          'cash_expenses'=>$cashx,'all_expenses'=>(float)$e['allx'],'expected_cash'=>$expected];
}
/* Bill number ab node ke prefix ke saath (offline: "L1-0007", cloud: "0007").
   Warna do nodes ke bill takra kar cloud par ek doosre ko mita dete the. */
function pos_bill_no(int $n):string{
  $pre=\Aio\Services\PageData::billPrefix();
  return $pre.str_pad((string)$n,4,'0',STR_PAD_LEFT);
}
function pos_bill_guard(array $d):string{
  $bill=ltrim((string)($d['bill_no']??''),'#');
  $pre=\Aio\Services\PageData::billPrefix();
  if($bill!==''&&$pre!==''&&strpos($bill,$pre)!==0)$bill=$pre.ltrim($bill,'-');
  $p=DB::pdo();
  if($bill!==''){
    $q=$p->prepare("SELECT order_status FROM orders WHERE site_id=? AND business_date=? AND bill_no=? LIMIT 1");
    $q->execute([site_id(),today(),$bill]);
    $st=$q->fetchColumn();
    if($st===false||$st==='OPEN')return $bill;
  }
  return pos_bill_no((int)\Aio\Services\PageData::nextBill());
}
/* V224 — licence renewal dates. The new period starts the day after the
   current licence ends (or today, if it already ended). */
function licRenewFrom(PDO $p,string $tid):string{
  $q=$p->prepare("SELECT expiry_date FROM tenant_subscriptions WHERE tenant_id=? ORDER BY created_at DESC LIMIT 1");$q->execute([$tid]);
  $cur=substr((string)($q->fetchColumn()?:''),0,10);$today=date('Y-m-d');
  return ($cur!==''&&$cur>=$today)?date('Y-m-d',strtotime($cur.' +1 day')):$today;
}
function licEnd(string $from,int $months):string{
  $d=new DateTime($from);$day=(int)$d->format('j');$d->modify('+'.$months.' month');
  if((int)$d->format('j')<$day)$d->modify('last day of previous month');
  $d->modify('-1 day');return $d->format('Y-m-d');
}
function needLogin(){if(!Auth::user())fail('Login required',401);}function needSuper(){if(!Platform::superUser())fail('Super admin login required',401);}
/* Retail endpoints sirf RETAIL business ke liye. Restaurant tenant se
   aane wali request yahin ruk jati hai, chahe URL haath se likha ho. */
function needRetail(){if(Auth::tenantIndustry()!=='RETAIL')fail('This business is not a retail store',403);}
/* V191 — retail ke actions par wohi module jo us ki screen kholne ke liye
   chahiye. requireModule() plain-text 'Access denied.' deta hai jo POS
   ki JSON parhne wali screen par "Request failed" ban jata; is liye apna. */
function needRetailModule(string $key){if(!Auth::canModule($key))fail('You do not have permission for this ('.$key.'). Ask the owner or a manager.',403);}
/* V191 — retail catalog / customers likhne par permission. Pehle sirf
   POS wala cashier bhi records-save se product ki keemat badal sakta tha.
   SIRF retail business par lagta hai; restaurant par yeh function kuch
   nahi karta. */
function retailSaveGuard(string $mod){
  if(Auth::tenantIndustry()!=='RETAIL')return;
  $map=['products'=>['products','pricing','inventory','scale','labels','grn'],
        'departments'=>['departments'],'categories'=>['departments'],'brands'=>['brands'],
        'uom'=>['uom'],'batches'=>['batches'],'counters'=>['counters'],
        'customers'=>['customers','khata','loyalty']];
  if(!isset($map[$mod]))return;
  foreach($map[$mod] as $k)if(Auth::canModule($k))return;
  fail('You do not have permission to change '.$mod.'. Ask the owner or a manager.',403);
}
function retailDocModule(string $t){return ['GRN'=>'grn','PRET'=>'preturn','RET'=>'void','CNT'=>'count','PO'=>'po','WST'=>'wastage'][strtoupper($t)]??'inventory';}
/* Cashier ko kachi SQL error kabhi na dikhe — asal wajah error log mein jati hai. */
function retailMsg(Throwable $e){if($e instanceof PDOException){error_log('retail: '.$e->getMessage());return 'The bill could not be saved because of a database problem. Please try again.';}return $e->getMessage();}
/* ============================================================
   SYNC AUTH — ab PER-TENANT.
   Pehle sirf ek GLOBAL token check hota tha: leaked token se koi bhi
   kisi bhi tenant ki rows push/pull kar sakta tha (platform_users
   samet). Ab token tenants.sync_token se match hota hai aur us tenant
   ka scope request par lock ho jata hai.
   ============================================================ */
function syncTenant(){
  static $t=null; if($t!==null)return $t;
  $tok=(string)($_SERVER['HTTP_X_SYNC_TOKEN']??'');
  if($tok===''||strlen($tok)<16)fail('Invalid sync token',401);
  try{
    $q=DB::pdo()->prepare("SELECT id,slug,status FROM tenants WHERE sync_token IS NOT NULL AND sync_token=? LIMIT 1");
    $q->execute([$tok]);
    $row=$q->fetch();
  }catch(Throwable $e){ $row=null; }
  if($row){
    if(($row['status']??'')==='SUSPENDED')fail('Business suspended — sync is off',403);
    $_SESSION['sync_tenant_id']=$row['id'];
    return $t=$row['id'];
  }
  /* Local (single-tenant) node ke liye config token — sirf tab jab
     app cloud mode mein NA ho. */
  $want=(string)(cfg('sync.token')?:'');
  if(cfg('app.role')!=='cloud' && $want!=='' && hash_equals($want,$tok)) return $t=tenant_id();
  fail('Invalid sync token',401);
}
function syncToken(){ syncTenant(); }

/* Sirf yahi tables sync ho sakti hain. users/platform_users/roles jaisi
   tables kabhi nahi (warna token leak = account takeover). */

/* Cloud par record: kis branch se kaun si table, kitni rows aayin/gayin. */
/* Har sync request par node ka heartbeat.
   PEHLE: activity sirf tab likhi jati thi jab rows>0. Jo node connect to
   hota tha magar uske paas bhejne ko kuch naya nahi hota, wo cloud par
   NAZAR HI NAHI AATA THA - dashboard "no branch computer yet" dikhata
   rehta tha. Ab connection khud record hoti hai. */
function syncNodeSeen(string $tid,string $action=''):void{
  static $done=false; if($done)return; $done=true;
  try{
    $p=DB::pdo();
    $ip=substr((string)($_SERVER['HTTP_X_FORWARDED_FOR']??$_SERVER['REMOTE_ADDR']??'unknown'),0,64);
    $ip=trim(explode(',',$ip)[0]);
    $site=(string)($GLOBALS['sync_site_id']??'');
    $ver=substr((string)($_SERVER['HTTP_X_NODE_BUILD']??''),0,40);
    $code=substr((string)($_SERVER['HTTP_X_NODE_CODE']??''),0,40);
    $q=$p->prepare("SELECT id FROM sync_nodes WHERE tenant_id=? AND machine_fingerprint=? LIMIT 1");
    $q->execute([$tid,$ip]);
    if($id=$q->fetchColumn()){
      $p->prepare("UPDATE sync_nodes SET last_seen_at=NOW(6),status='ACTIVE',
                     app_version=COALESCE(NULLIF(?,''),app_version),
                     node_code=COALESCE(NULLIF(?,''),node_code),
                     site_id=COALESCE(NULLIF(?,''),site_id) WHERE id=?")
        ->execute([$ver,$code,$site,$id]);
    }else{
      $p->prepare("INSERT INTO sync_nodes(id,tenant_id,site_id,node_type,node_code,machine_fingerprint,
                     last_seen_at,app_version,status,created_at)
                   VALUES(?,?,?,'OFFLINE_NODE',?,?,NOW(6),?,'ACTIVE',NOW(6))")
        ->execute([uuid(),$tid,$site?:null,$code?:null,$ip,$ver?:null]);
    }
  }catch(Throwable $e){}
}

function syncLogEnsure():void{
  static $done=false; if($done)return; $done=true;
  try{
    DB::pdo()->exec("CREATE TABLE IF NOT EXISTS sync_activity (
      id CHAR(36) NOT NULL PRIMARY KEY, tenant_id CHAR(36) NULL, site_id CHAR(36) NULL,
      run_id CHAR(36) NULL, direction ENUM('PUSH','PULL') NOT NULL, table_name VARCHAR(80) NOT NULL,
      rows_count INT NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'OK',
      note VARCHAR(300) NULL, node_ip VARCHAR(64) NULL, created_at DATETIME(6) NOT NULL,
      KEY ix_sa_time (created_at), KEY ix_sa_tenant (tenant_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  }catch(Throwable $e){}
}
function syncActivityLog(string $tid,string $dir,string $table,int $rows,string $note=''):void{
  syncLogEnsure();
  try{
    DB::pdo()->prepare("INSERT INTO sync_activity (id,tenant_id,site_id,direction,table_name,rows_count,status,note,node_ip,created_at)
      VALUES (?,?,?,?,?,?,'OK',?,?,NOW(6))")
      ->execute([uuid(),$tid,(string)($GLOBALS['sync_site_id']??''),$dir,$table,$rows,
                 $note!==''?substr($note,0,300):null,
                 substr((string)($_SERVER['HTTP_X_FORWARDED_FOR']??$_SERVER['REMOTE_ADDR']??''),0,64)]);
    if(random_int(1,50)===1)DB::pdo()->exec("DELETE FROM sync_activity WHERE created_at < DATE_SUB(NOW(), INTERVAL 60 DAY)");
  }catch(Throwable $e){}
}

function syncTableAllowed(string $table): bool {
  static $allow=[
    /* Poora software sync hota hai. platform_users/tenants yahan NahI —
       wo platform-level hain aur tenant lock ke bawajood block rehte hain. */
    /* `app_errors` — V134 mein isay node ki push list mein daala gaya tha
       taake branch ki kharabiyan aap tak pohanchen, magar cloud ki is
       allow-list mein daalna reh gaya. Nateeja: node har dafa bhejta
       aur cloud har dafa "not allowed" keh kar chhor deta — aur yeh
       nakami khud kisi ko nazar nahi aati thi. */
    'app_errors',
    'users','user_roles','roles','role_modules','user_form_permissions','employee_profiles',
    /* V62.2: `user_module_access` yahan THI HI NAHI. Users page modules
       isi table mein likhta hai, is liye node par assign kiye hue modules
       kabhi cloud tak pohanchte hi nahi the -> online "0 Modules". */
    'user_module_access','user_site_access','platform_modules',
    'orders','order_items','payments','order_payments','order_item_voids',
    'order_refunds','order_refund_items',   /* V226 — item refunds */
    'kitchen_tickets','kitchen_ticket_items','qr_orders','qr_sessions',
    'cashier_shifts','shift_cash_movements','shift_handovers','fiscal_invoices',
    'menu_categories','menu_items','menu_item_variants','menu_category_printer_routes',
    'recipes','recipe_ingredients',
    'inventory_categories','inventory_items','stock_transactions','stock_transaction_lines',
    'stock_balances','stock_adjustments','stock_movements','stock_locations','units',
    'goods_receipts','goods_receipt_items','purchase_orders','purchase_order_items',
    'customers','customer_addresses','suppliers','supplier_items',
    'expenses','expense_categories','reservations','riders','delivery_orders',
    'promotions','printers','floors','dining_tables','payment_methods',
    'paired_devices','notification_queue','devices','ui_records',
    /* V148: `site_settings` is fehrist mein THI HI NAHI, aur node ki
       push/pull list mein bhi nahi thi. Nateeja: portal par set kiya
       hua tax rate, price mode (inclusive/exclusive), currency,
       rounding aur receipt ki header/footer branch computer tak kabhi
       pohanchte hi nahi the — till purana hisaab chalata rehta tha.
       `is_secret` rows (FBR key) Sync::changedRows() khud rok deta hai. */
    'site_settings',
    /* V62: DELETE CHANNEL — is table ke baghair cloud par delete kiya hua
       data node par hamesha zinda rehta tha. */
    'sync_tombstones',
  ];
  /* V218 — retail (supermarket) tables. They were never on this list, so a
     retail shop PC's sales, stock, purchases and supplier payments were all
     refused as "not allowed". Rows stay scoped to the token's business. */
  if(preg_match('/^rtl_[a-z0-9_]+$/',$table))return true;
  return in_array($table,$allow,true);
}/* V64 — BILL CLOSE HOTE HI PUSH.
   Pehle bill cloud par tab pohanchta tha jab background loop ka agla
   waqfa aata (5 minute), ya jab kisi khuli screen ka JS timer chalta
   (aur wo har navigation par sifar se shuru hota tha). Ab bill band
   hote hi ek foran nudge. Yeh kabhi bill ka rasta nahi rokta: har
   cheez try/catch mein hai aur time-box ke saath. */
function sync_nudge():void{
  if((string)cfg('app.role')==='cloud')return;
  /* ============================================================
     V155 — SALE POINT SE SYNC BILKUL NIKAL DI GAYI.

     PEHLE YAHAN `Sync::run('bill')` CHALTI THI, aur yehi counter ki
     sab se bari sustee thi.

     Offline node `php -S` par chalta hai jo EK WAQT MEIN EK request
     leta hai (yeh naap kar dekha gaya: jis lamhe ek request 5 second
     ka kaam kar rahi thi, 0 second wali doosri request bhi 5.04 second
     mein aayi). Yeh shutdown function jawab bhejne ke BAAD chalta hai
     — magar server tab tak AGLI request nahi uthata.

     Aur `Sync::run()` ek chhoti si cheez nahi: pullFeatures + push +
     pull + tombstones + licence = paanch HTTP calls cloud ko, har ek
     ka timeout 45 second. Net sust ho to yeh poora ek minute. Us poore
     minute cashier ki agli click — parchi samet — qatar mein khari
     rehti thi.

     Pehle is par 20 second ka throttle lagaya gaya tha. Us se sirf yeh
     hua ke latakna HAR bill par nahi, kabhi kabhi hota tha — aur
     "kabhi kabhi" counter par sab se buri shakal hai, kyunke wajah
     kabhi samajh nahi aati.

     AB: yahan se network ko haath hi nahi lagta. Sirf ek nishani file
     likhti hai — microsecond ka kaam. Background `sync_loop.php` har
     second yeh nishani dekhta hai aur milte hi sync chala deta hai.

     Natija: bill phir bhi ~1 second mein cloud par, magar POS ka koi
     request kabhi cloud ka intezar nahi karta. Net band ho to counter
     ko pata bhi nahi chalta.
     ============================================================ */
  $flag=dirname(__DIR__).'/storage/tmp/sync_now.flag';
  if(!is_dir(dirname($flag)))@mkdir(dirname($flag),0775,true);
  @file_put_contents($flag,(string)time());
}
/* V144 — ek hi jagah ginta hai (Sync::moduleFingerprint).
   Pehle yahan SQL ka MD5(GROUP_CONCAT(...)) ki apni copy thi. Us ki do
   kharabiyan — MySQL 8 par group_concat ka 1024-byte cut, aur kuch
   servers par MD5 ka na milna — cloud aur node ko alag fingerprint deti
   thin. Ab dono taraf wahi ek PHP wala hisaab chalta hai. */
function moduleFingerprint():string{ return \Aio\Services\Sync::moduleFingerprint(); }
function moduleId($key){$q=DB::pdo()->prepare("SELECT id FROM platform_modules WHERE module_key=? LIMIT 1");$q->execute([$key]);return$q->fetchColumn();}function roleIdByName($name){$q=DB::pdo()->prepare("SELECT id FROM roles WHERE tenant_id=? AND name=? LIMIT 1");$q->execute([tenant_id(),$name]);return$q->fetchColumn();}
function accessState():array{$p=DB::pdo();$rolesQ=$p->prepare("SELECT id,name FROM roles WHERE tenant_id=? AND is_active=1 ORDER BY name");$rolesQ->execute([tenant_id()]);$roles=[];foreach($rolesQ->fetchAll() as $r){$m=$p->prepare("SELECT pm.module_key FROM role_modules rm JOIN platform_modules pm ON pm.id=rm.module_id WHERE rm.role_id=? AND rm.is_allowed=1 ORDER BY pm.sort_order");$m->execute([$r['id']]);$roles[]=['id'=>$r['id'],'name'=>$r['name'],'modules'=>array_column($m->fetchAll(),'module_key')];}$users=[];$req=[];if(Auth::user()){$uq=$p->prepare("SELECT u.*,COALESCE(r.name,IF(u.is_tenant_admin=1,'Owner / Admin','User')) role_name,COALESCE(s.name,'All Branches') branch_name FROM users u LEFT JOIN user_roles ur ON ur.user_id=u.id LEFT JOIN roles r ON r.id=ur.role_id LEFT JOIN sites s ON s.id=ur.site_id WHERE u.tenant_id=? AND u.deleted_at IS NULL GROUP BY u.id ORDER BY u.created_at DESC");$uq->execute([tenant_id()]);foreach($uq->fetchAll() as $u){$mods=Auth::moduleKeys($u['id']);$users[]=['id'=>$u['id'],'name'=>$u['full_name'],'email'=>$u['email'],'username'=>$u['username']??'','phone'=>$u['phone']?:'','role'=>$u['role_name'],'status'=>ucfirst(strtolower($u['status'])),'branch'=>$u['branch_name'],'modules'=>$mods,'permissions'=>['view'=>true,'add'=>false,'edit'=>false,'delete'=>false,'approve'=>(bool)$u['is_tenant_admin']], 'password'=>''];}$rq=$p->query("SELECT * FROM signup_requests WHERE status='PENDING' ORDER BY requested_at DESC");foreach($rq->fetchAll() as $r)$req[]=['id'=>$r['id'],'name'=>$r['full_name'],'email'=>$r['email'],'phone'=>$r['phone']?:'','business'=>$r['requested_org_name']?:'Restaurant','requestedAt'=>$r['requested_at'],'status'=>'Pending'];}else{$email=$_SESSION['pending_signup_email']??null;if($email){$q=$p->prepare("SELECT * FROM signup_requests WHERE email=? AND status='PENDING' ORDER BY requested_at DESC LIMIT 1");$q->execute([$email]);if($r=$q->fetch())$req[]=['id'=>$r['id'],'name'=>$r['full_name'],'email'=>$r['email'],'phone'=>$r['phone']?:'','business'=>$r['requested_org_name']?:'Restaurant','requestedAt'=>$r['requested_at'],'status'=>'Pending'];}}return['users'=>$users,'requests'=>$req,'roles'=>$roles];}
function applyUser(string $id,array $d,bool $create=false,?string $requestId=null):string{$p=DB::pdo();$role=roleIdByName($d['role']??'Cashier');$mods=[];foreach($d['modules']??[] as $k)if($m=moduleId($k))$mods[]=$m;$perm=$d['permissions']??[];if($create){return UserService::create(['full_name'=>$d['name'],'email'=>$d['email'],'username'=>$d['username']??'','phone'=>$d['phone']??'','password'=>$d['password']?:'1234','role_id'=>$role,'modules'=>$mods,'is_admin'=>($d['role']??'')==='Owner / Admin','form_permissions'=>[]],$requestId);}return DB::tx(function($p)use($id,$d,$role,$mods){$p->prepare("UPDATE users SET full_name=?,email=?,phone=?,updated_at=NOW(6) WHERE id=? AND tenant_id=?")->execute([$d['name'],$d['email'],$d['phone']??'',$id,tenant_id()]);if(!empty($d['password'])){[$h,$a]=UserService::passwordHash($d['password']);/* ============================================================
          `updated_at` aur `row_version` yahan LAZMI hain.

          Sync ko sirf isi se pata chalta hai ke row badli. Yeh query
          unhein chhoti hi nahi thi — nateeja: cloud par password badal
          jata, magar branch computer par kabhi na pohanchta, chahe
          internet mahino chalta rahe. Staff naye password se online
          login kar leta aur offline POS purana hi maangta rehta, aur
          koi nahi bata sakta tha ke kyun.

          Upar wali query (naam/email/phone) `updated_at` barhati hai —
          is liye jab naam ke SAATH password badla jata to chala jata,
          aur akela password badla jata to nahi. Isi liye yeh masla
          kabhi kabhi theek lagta tha.
          ============================================================ */$p->prepare("UPDATE users SET password_hash=?,password_algo=?,row_version=row_version+1,updated_at=NOW(6) WHERE id=?")->execute([$h,$a,$id]);}$p->prepare("DELETE FROM user_roles WHERE user_id=?")->execute([$id]);$p->prepare("DELETE FROM user_module_access WHERE user_id=?")->execute([$id]);if($role)$p->prepare("INSERT INTO user_roles(id,user_id,role_id,site_id,assigned_by) VALUES(?,?,?,?,?)")->execute([uuid(),$id,$role,site_id(),current_user()['id']??null]);foreach($mods as $m)$p->prepare("INSERT INTO user_module_access(id,user_id,site_id,module_id,access_mode) VALUES(?,?,?,?, 'ALLOW')")->execute([uuid(),$id,site_id(),$m]);return$id;});}
try{$a=$_GET['action']??'';/* `app-order` yahan is liye hai ke customer ka koi session hota hi nahi.
   CSRF us hamle se bachata hai jismein kisi ke LOGIN ki sawari li jati
   hai — yahan login hai hi nahi, is liye bachane ko kuch nahi. Is ki
   apni hifazat alag hai: qeematein server se aati hain (jo app bheje
   usay nahi maana jata), aur ek phone se ek minute mein 3 order. */
/* V241 — 'sync-resend' added (same sync-key protection as all sync-* calls).
   V240 — 'sync-licence' added: the shop PC asks the cloud for its licence after every
   sync (protected by the sync token, like the other sync-* calls). It was missing here,
   the cloud answered 403 (CSRF), the shop PC never got its expiry date and the local
   software never expired. */
if($_SERVER['REQUEST_METHOD']==='POST' && !in_array($a,['login','signup','setup','sync-push','sync-pull','sync-push-bulk','sync-pull-bulk','sync-schema','sync-ping','sync-licence','sync-resend','sa-login','app-order'],true))csrf_json();

/* ============================================================
   V151 — EXPIRY KA GATE, API PAR.

   Pehle expiry par LOGIN hi rok diya jata tha. Customer ka jawab theek
   tha: "yeh na ho k expire ho jay to login he na ho" — kyunke us
   soorat mein wo renew bhi nahi kar sakta tha, apna hisaab bhi nahi
   dekh sakta tha, aur sirf hamein phone kar sakta tha.

   Ab login khula hai. Software band hai:
     - har screen `activate.html` par chali jati hai (router.php)
     - aur yahan har API band hai, siwaye un ke jin se renew hota hai
       ya jo screen chalne ke liye lazmi hain.

   Yeh doosra taala is liye lazmi hai: router sirf .html rokta hai.
   Agar API khuli rehti to POS ka khula hua tab expiry ke baad bhi
   bill kaatta rehta — aur wo bill cloud par bhi chala jata.
   ============================================================ */
$licenceOpen=['csrf-token','login','logout','current-user','about','licence-status',
              'payment-info','activation-request','my-activation','my-invoices',
              'licence-key-apply','invoice-public','invoice-pdf','app-order','qr','brand',
              'sync-push','sync-pull','sync-push-bulk','sync-pull-bulk','sync-schema','sync-ping'];
if(!in_array($a,$licenceOpen,true) && strpos($a,'sa-')!==0 && Auth::user()){
  try{
    $lg=\Aio\Services\Licence::current();
    if(!empty($lg['expired'])){
      http_response_code(402);
      echo json_encode(['ok'=>false,'licence_expired'=>true,
        'message'=>($lg['message']?:'Your subscription has expired.').' Open the Activate screen to renew.'],
        JSON_UNESCAPED_UNICODE);
      exit;
    }
  }catch(Throwable $e){ /* shak ho to kaam na roko */ }
}
/* V204 — paise / bill badalne wale kaam sirf POST se (CSRF ke saath).
   Pehle GET se bhi chalte the: koi link khulte hi khali bill ban jata. */
if(in_array($a,['kitchen-poll','kitchen-done','kitchen-retry','pos-finalize','pos-hold','pos-kot','pos-hold-cancel','pos-prebill-printed','records-save','records-delete','order-void','shift-clear-cash','entity-delete','entity-delete-bulk','entity-restore','module-demo-create','pos-settings-save','settings-save','whatsapp-save','qr-accept','qr-handle','print-direct','print-settings-save','print-test-role'],true)
   && ($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){ http_response_code(405); header('Content-Type: application/json'); echo json_encode(['ok'=>false,'message'=>'Use POST for this action.']); exit; }
switch($a){
case 'csrf-token':
 /* Client isay tab bulata hai jab token expire ho jaye (misal container
    restart ke baad purana tab khula reh gaya ho). GET hai, is liye khud
    CSRF check se guzarta nahi. */
 ok(['token'=>Csrf::token()]);
case 'current-user':
    $u=Auth::user();
    if(!$u) fail('Not logged in',401);

    $role='Owner / Admin';
    if(empty($u['is_tenant_admin'])){
        try{
            $p=DB::pdo();
            $q=$p->prepare("SELECT r.name
                              FROM user_roles ur
                              JOIN roles r ON r.id=ur.role_id
                             WHERE ur.user_id=?
                             ORDER BY ur.assigned_at DESC
                             LIMIT 1");
            $q->execute([$u['id']]);
            $role=$q->fetchColumn()?:'User';
        }catch(Throwable $e){
            $role='User';
        }
    }

    ok(['user'=>[
        'id'=>$u['id'],
        'name'=>$u['full_name'],
        'email'=>$u['email'],
        'role'=>$role,
        'modules'=>Auth::effectiveModules(),   // V141 — live list (features gate)
        'isAdmin'=>(bool)($u['is_tenant_admin']??false)
    ]]);

case 'login':
    $d=body();
    $email=trim((string)($d['email']??''));
    $password=(string)($d['password']??'');

    if($email==='' || $password===''){
        fail('Email/login and password are required.',422);
    }

    /* V195 — cloud par business ab username se tay hota hai (Auth::login).
       `b` (business link) sirf tab kaam aata hai jab ek hi username +
       password do businesses mein ho. Pehle yeh yahan business ZABARDASTI
       laga deta tha — doosre business ka sahi password bhi "Invalid". */
    if(cfg('app.role')==='cloud'){
        $slug=preg_replace('/[^a-z0-9-]/','',strtolower(trim((string)($d['b']??''))));
        if($slug!=='') $_SESSION['login_tenant_slug']=$slug;
    }

    $__lk=strtolower($email);
    if(($__m=login_locked($__lk))!==null) fail($__m,429);   /* V205 */
    if(!Auth::login($email,$password)){
        login_failed($__lk);
        fail('Invalid login or account not approved.',401);
    }

    $tid=(string)($_SESSION['user']['tenant_id']??'');
    if($tid!=='' && ($blockMsg=Auth::subscriptionBlock($tid))!==null){
        Auth::logout();
        fail($blockMsg,403);
    }

    $u=Auth::user();
    if(!$u){
        fail('Login succeeded but the local session could not be created.',500);
    }

    ok(['user'=>[
        'id'=>$u['id'],
        'name'=>$u['full_name'],
        'email'=>$u['email'],
        'modules'=>Auth::effectiveModules(),   // V141 — live list (features gate)
        'isAdmin'=>(bool)($u['is_tenant_admin']??false)
    ]]);

case 'logout':
 Audit::log('LOGOUT','auth');$__slug=(string)($_SESSION['login_tenant_slug']??'');Auth::logout();
 /* Client ko wapas wahi business-wala login link do. */
 ok(['redirect'=>'/login.html'.($__slug!==''?('?b='.rawurlencode($__slug)):'')]);
case 'setup':$d=body();$p=DB::pdo();$q=$p->prepare("SELECT COUNT(*) FROM users WHERE tenant_id=? AND is_tenant_admin=1 AND status='ACTIVE'");$q->execute([tenant_id()]);if((int)$q->fetchColumn())fail('Administrator already exists.');if(empty($d['name'])||empty($d['email'])||empty($d['password']))fail('Name, email and password are required.');$mods=array_column($p->query("SELECT id FROM platform_modules WHERE is_active=1")->fetchAll(),'id');UserService::create(['full_name'=>$d['name'],'email'=>$d['email'],'username'=>$d['username']??'admin','phone'=>'','password'=>$d['password'],'role_id'=>roleIdByName('Owner / Admin'),'modules'=>$mods,'is_admin'=>1]);ok();
case 'self-register':
 /* V86 — customer KHUD register karta hai. Public endpoint: koi login
    nahi. Is liye rok SelfService ke andar hai (ek email = ek business,
    ek IP se rozana chand). */
 if((string)cfg('app.role')!=='cloud')fail('Registration happens on the online portal.',400);
 $d=body();
 try{$r=SelfService::register($d);}catch(Throwable $e){fail($e->getMessage());}
 ok($r+['message'=>'Your '.$r['trial_days'].'-day trial is ready. Sign in and start using it.']);

case 'payment-info':needLogin();
 ok(['payment'=>SelfService::paymentInfo(),
     'licence'=>\Aio\Services\Licence::current(),
     'request'=>SelfService::myActivation()]);

case 'activation-request':needLogin();$d=body();
 /* Yeh sirf DARKHWAST hai. Licence yahan se nahi barhta — koi bhi
    transaction id likh kar software nahi chala sakta. */
 try{Scope::requireManagement('sending activation details');}catch(Throwable $e){fail($e->getMessage(),403);}
 try{ok(SelfService::requestActivation($d));}catch(Throwable $e){fail($e->getMessage());}

case 'sa-billing-get':needSuper();
 /* V151 — `billing` ka poora group bhi, kyunke invoice wale khane
    (tax_pct, invoice_note, logo_url) `paymentInfo()` mein nahi aate. */
 $wa=\Aio\Services\PlatformSetting::all('wa');
 ok(['payment'=>SelfService::paymentInfo(),
     'billing'=>\Aio\Services\PlatformSetting::all('billing')
                + ['wa_api_url'=>(string)($wa['api_url']??''),
                   'wa_api_key'=>(string)($wa['api_key']??'')]]);

case 'sa-billing-save':needSuper();$d=body();
 /* Bank / easypaisa ki tafseel — customer ki activation screen par yehi
    dikhti hai. Yeh khali chhor dein to customer ko sirf phone number
    milega aur wo call karega.
    V151: `tax_pct` aur `invoice_note` bhi — invoice par yehi chhapte
    hain. Aur likhai ab PlatformSetting se (ek hi darwaza).

    V153: `logo_url` aur `vendor_address` nayi — invoice ke header par.
    `ntn` nikal diya: invoice par ab NTN nahi chhapta. */
 $n=0;
 foreach(['bank_name','account_title','account_number','iban','easypaisa','jazzcash','easypaisa_title','jazzcash_title',
          'monthly_price','yearly_price','tax_pct','invoice_note',
          'logo_url','vendor_address','wa_api_url','wa_api_key'] as $k){
   if(!array_key_exists($k,$d))continue;
   if($k==='wa_api_url'||$k==='wa_api_key'){
     \Aio\Services\PlatformSetting::put('wa',substr($k,3),trim((string)$d[$k]));
   }else{
     \Aio\Services\PlatformSetting::put('billing',$k,trim((string)$d[$k]));
   }
   $n++;
 }
 ok(['saved'=>$n,'payment'=>SelfService::paymentInfo(),
     'billing'=>\Aio\Services\PlatformSetting::all('billing'),
     'wa'=>['api_url'=>\Aio\Services\PlatformSetting::one('wa','api_url'),
            'api_key'=>\Aio\Services\PlatformSetting::one('wa','api_key')?'(set)':'']]);

/* ============================================================
   V151 — BILLING RATE + INVOICES.

   Pehle har business ki mahana raqam kahin likhi hi nahi jati thi
   (dekho scripts/migrate_billing.php), aur invoice ka koi wujood nahi
   tha. Ab rate `tenants` par hai aur har mahine ka apna parcha.
   ============================================================ */
case 'sa-billing-rate-get':needSuper();
 $tid=(string)($_GET['tenant_id']??'');if($tid==='')fail('tenant_id is required');
 $q=DB::pdo()->prepare("SELECT billing_amount,billing_cycle,billing_note,contact_phone,name
                          FROM tenants WHERE id=? LIMIT 1");
 $q->execute([$tid]);$r=$q->fetch(PDO::FETCH_ASSOC);if(!$r)fail('Business not found',404);
 ok(['rate'=>['amount'=>(float)$r['billing_amount'],'cycle'=>(string)$r['billing_cycle'],
              'note'=>(string)($r['billing_note']??''),'phone'=>(string)($r['contact_phone']??''),
              'business'=>(string)$r['name']],
     'tax_pct'=>\Aio\Services\InvoiceService::taxPct()]);

case 'sa-billing-rate-save':needSuper();$d=body();
 $tid=(string)($d['tenant_id']??'');if($tid==='')fail('tenant_id is required');
 $amt=max(0.0,(float)($d['amount']??0));
 $cyc=strtoupper(trim((string)($d['cycle']??'MONTHLY')));
 if(!in_array($cyc,['MONTHLY','YEARLY'],true))$cyc='MONTHLY';
 $p=DB::pdo();
 $q=$p->prepare("SELECT billing_amount,billing_cycle,name FROM tenants WHERE id=? LIMIT 1");
 $q->execute([$tid]);$old=$q->fetch(PDO::FETCH_ASSOC);if(!$old)fail('Business not found',404);
 $p->prepare("UPDATE tenants SET billing_amount=?,billing_cycle=?,billing_note=?,updated_at=NOW(6) WHERE id=?")
   ->execute([$amt,$cyc,trim((string)($d['note']??''))?:null,$tid]);
 if(array_key_exists('phone',$d)){
   try{$p->prepare("UPDATE tenants SET contact_phone=? WHERE id=?")
         ->execute([preg_replace('/[^0-9+]/','',(string)$d['phone']),$tid]);}catch(Throwable $e){}
 }
 /* Paisay ka maamla hai — kis ne, kab, kitne se kitna kiya, yaad rahe. */
 try{
   $p->prepare("INSERT INTO billing_rate_log(id,tenant_id,old_amount,new_amount,old_cycle,new_cycle,reason,changed_by)
                VALUES(?,?,?,?,?,?,?,?)")
     ->execute([uuid(),$tid,(float)$old['billing_amount'],$amt,(string)$old['billing_cycle'],$cyc,
                trim((string)($d['note']??''))?:null,Platform::superUser()['id']]);
 }catch(Throwable $e){}
 \Aio\Services\AdminData::audit('console',$tid,'BILLING_RATE',
   $old['billing_amount'].' -> '.$amt.' / '.$cyc);
 ok(['message'=>$old['name'].': rate PKR '.number_format($amt,0).' / '.strtolower($cyc)]);

case 'sa-invoices':needSuper();
 ok(['rows'=>\Aio\Services\InvoiceService::listAll((string)($_GET['status']??'UNPAID'),
                                                    (string)($_GET['tenant_id']??'')),
     'totals'=>\Aio\Services\InvoiceService::totals()]);

case 'sa-invoice-create':needSuper();$d=body();
 try{$inv=\Aio\Services\InvoiceService::create($d,Platform::superUser()['id']);}
 catch(Throwable $e){fail($e->getMessage());}
 ok(['invoice'=>$inv,'link'=>\Aio\Services\InvoiceService::link($inv),
     'wa'=>\Aio\Services\InvoiceService::waLink($inv,\Aio\Services\InvoiceService::contactPhone($inv['tenant_id']))]);

case 'sa-invoice-paid':needSuper();$d=body();
 try{$inv=\Aio\Services\InvoiceService::markPaid((string)($d['id']??''),$d,Platform::superUser()['id']);}
 catch(Throwable $e){fail($e->getMessage());}
 /* Paid hote hi licence bhi barha do — yehi to maqsad hai. */
 $ext=null;
 if(!empty($d['extend'])){
   try{
     $p=DB::pdo();
     $q=$p->prepare("SELECT id,expiry_date FROM tenant_subscriptions WHERE tenant_id=? ORDER BY created_at DESC LIMIT 1");
     $q->execute([$inv['tenant_id']]);$sub=$q->fetch(PDO::FETCH_ASSOC);
     $base=($sub&&$sub['expiry_date']>=date('Y-m-d'))?substr((string)$sub['expiry_date'],0,10):date('Y-m-d');
     $ext=date('Y-m-d',strtotime($base.' +'.max(1,(int)$inv['months']).' month'));
     if($sub){$p->prepare("UPDATE tenant_subscriptions SET expiry_date=?,status='ACTIVE',updated_at=NOW(6) WHERE id=?")
                ->execute([$ext,$sub['id']]);}
     else{$p->prepare("INSERT INTO tenant_subscriptions(id,tenant_id,status,amount,start_date,expiry_date,created_by)
                       VALUES(?,?,'ACTIVE',?,CURDATE(),?,?)")
            ->execute([uuid(),$inv['tenant_id'],$inv['total'],$ext,Platform::superUser()['id']]);}
     $p->prepare("UPDATE tenants SET status='ACTIVE',updated_at=NOW(6) WHERE id=?")->execute([$inv['tenant_id']]);
   }catch(Throwable $e){$ext=null;}
 }
 $ph=\Aio\Services\InvoiceService::contactPhone($inv['tenant_id']);
 ok(['invoice'=>$inv,'expiry'=>$ext,
     'wa'=>\Aio\Services\InvoiceService::waLink($inv,$ph,true),
     'message'=>$inv['invoice_no'].' PAID'.($ext?(' — licence '.$ext.' tak'):'')]);

case 'sa-invoice-cancel':needSuper();$d=body();
 try{$inv=\Aio\Services\InvoiceService::cancel((string)($d['id']??''),(string)($d['why']??''));}
 catch(Throwable $e){fail($e->getMessage());}
 ok(['invoice'=>$inv]);

case 'sa-invoice-reprice':needSuper();$d=body();
 try{$inv=\Aio\Services\InvoiceService::reprice((string)($d['id']??''),(float)($d['amount']??0),
                                                 (string)($d['note']??''));}
 catch(Throwable $e){fail($e->getMessage());}
 ok(['invoice'=>$inv]);

case 'sa-invoice-send':needSuper();$d=body();
 $inv=\Aio\Services\InvoiceService::get((string)($d['id']??''));
 if(!$inv)fail('Invoice not found',404);
 $paid=($inv['status']==='PAID');
 $ph=trim((string)($d['phone']??''))?:\Aio\Services\InvoiceService::contactPhone($inv['tenant_id']);
 if($ph==='')fail('This business has no WhatsApp number — add it in Licence control');
 /* Pehle apni API se koshish; na lagi ho to wa.me ka link wapas. */
 $auto=\Aio\Services\InvoiceService::sendWhatsApp($inv,$ph,$paid);
 if(!$auto)\Aio\Services\InvoiceService::markSent($inv['id'],'WHATSAPP_MANUAL');
 ok(['sent'=>$auto,'phone'=>$ph,
     'wa'=>\Aio\Services\InvoiceService::waLink($inv,$ph,$paid),
     'link'=>\Aio\Services\InvoiceService::link($inv),
     'message'=>$auto?'Sent on WhatsApp':'Open WhatsApp and send it']);

case 'sa-invoice-auto':needSuper();
 ok(\Aio\Services\InvoiceService::runAutoInvoicing());

/* ---------- invoice ka public safha ----------
   LOGIN NAHI maangta — jaan boojh kar. Invoice WhatsApp par jata hai,
   aur aksar tab jab customer ka software expire ho chuka ho; wahan
   login karwana poore maqsad ko khatam kar deta hai. Hifazat token se
   hai: 32 harf, har invoice ka apna. */
case 'invoice-public':
 $inv=\Aio\Services\InvoiceService::byToken((string)($_GET['t']??''));
 if(!$inv)fail('This invoice link is not valid.',404);
 $b=\Aio\Services\PlatformSetting::all('billing');
 /* V224 — who it is billed to, and who paid (receipt). */
 try{$cq=DB::pdo()->prepare("SELECT owner_email,contact_phone FROM tenants WHERE id=?");$cq->execute([$inv['tenant_id']]);
   $c=$cq->fetch(PDO::FETCH_ASSOC)?:[];$inv['to_email']=(string)($c['owner_email']??'');$inv['to_phone']=(string)($c['contact_phone']??'');}catch(Throwable $e){}
 if(!empty($inv['payment_id'])){try{$pq=DB::pdo()->prepare("SELECT payer_name FROM subscription_payments WHERE id=?");$pq->execute([$inv['payment_id']]);
   $inv['payer_name']=(string)($pq->fetchColumn()?:'');}catch(Throwable $e){}}
 unset($inv['created_by'],$inv['payment_id']);
 ok(['invoice'=>$inv,'vendor'=>\Aio\Services\Licence::VENDOR,'billing'=>$b]);

/* V240 — a real PDF file of the invoice (same token rule as invoice-public; no login,
   because the customer often opens it after the software has expired). Before,
   "Download PDF" only opened the print box and nothing was downloaded. */
case 'invoice-pdf':
 $inv=\Aio\Services\InvoiceService::byToken((string)($_GET['t']??''));
 if(!$inv){ http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'This invoice link is not valid.'; exit; }
 try{$cq=DB::pdo()->prepare("SELECT owner_email,contact_phone FROM tenants WHERE id=?");$cq->execute([$inv['tenant_id']]);
   $c=$cq->fetch(PDO::FETCH_ASSOC)?:[];$inv['to_email']=(string)($c['owner_email']??'');$inv['to_phone']=(string)($c['contact_phone']??'');}catch(Throwable $e){}
 $__pdf=\Aio\Services\InvoicePdf::render($inv,\Aio\Services\Licence::VENDOR,\Aio\Services\PlatformSetting::all('billing'));
 $__fn=preg_replace('/[^A-Za-z0-9_-]/','_',(string)$inv['invoice_no']).'.pdf';
 header('Content-Type: application/pdf');
 header('Content-Disposition: '.(!empty($_GET['inline'])?'inline':'attachment').'; filename="'.$__fn.'"');
 header('Content-Length: '.strlen($__pdf)); header('Cache-Control: private, no-store');
 echo $__pdf; exit;

/* Customer apne invoices khud dekh sake — Activate screen par. */
case 'my-invoices':needLogin();
 /* V153 — `download`: wahi link magar `&print=1` ke saath. Us se safha
    khulte hi browser ka print dialog khud khul jata hai, aur wahan se
    "Save as PDF". Server par PDF banane ke liye poori library chahiye
    hoti aur font missing ka masla har machine par alag hota hai —
    browser ka apna print engine har jagah mojood hai, phone par bhi. */
 $rows=\Aio\Services\InvoiceService::forTenant(tenant_id(),24);
 $out=[];
 foreach($rows as $r){
   $lnk=\Aio\Services\InvoiceService::link($r);
   $out[]=['invoice_no'=>$r['invoice_no'],'period_from'=>$r['period_from'],
     'period_to'=>$r['period_to'],'total'=>$r['total'],'currency'=>$r['currency'],
     'status'=>$r['status'],'overdue'=>$r['overdue'],
     'issued_on'=>$r['issued_on'],'due_on'=>$r['due_on'],
     'link'=>$lnk,'download'=>\Aio\Services\InvoiceService::pdfLink($r)];   /* V240 — a real PDF file */
 }
 ok(['rows'=>$out]);

case 'sa-activations':needSuper();
 ok(['rows'=>SelfService::pendingActivations((string)($_GET['status']??'PENDING'))]);

case 'sa-activation-approve':needSuper();$d=body();
 try{$r=SelfService::approve((string)($d['id']??''),(int)($d['months']??0),
        (string)(Platform::superUser()['email']??'super'),(string)($d['note']??''));}
 catch(Throwable $e){fail($e->getMessage());}
 ok($r+['rows'=>SelfService::pendingActivations()]);

case 'sa-activation-reject':needSuper();$d=body();
 try{$r=SelfService::reject((string)($d['id']??''),
        (string)(Platform::superUser()['email']??'super'),(string)($d['note']??''));}
 catch(Throwable $e){fail($e->getMessage());}
 ok($r+['rows'=>SelfService::pendingActivations()]);

case 'signup':$d=body();if(empty($d['name'])||empty($d['email'])||empty($d['password']))fail('Name, email and password are required.');$p=DB::pdo();$q=$p->prepare("SELECT COUNT(*) FROM users WHERE tenant_id=? AND email=?");$q->execute([tenant_id(),$d['email']]);$exists=(int)$q->fetchColumn();$q=$p->prepare("SELECT COUNT(*) FROM signup_requests WHERE email=? AND status='PENDING'");$q->execute([$d['email']]);$exists+=(int)$q->fetchColumn();if($exists)fail('Email already registered or pending.');UserService::signup(['full_name'=>$d['name'],'email'=>$d['email'],'phone'=>$d['phone']??'','business'=>$d['business']??'Restaurant','password'=>$d['password']]);$_SESSION['pending_signup_email']=$d['email'];ok();
case 'access-state':
 /* V205 — users ki maloomat (email, phone, permissions) aur signup requests
    sirf "Users" wale ko. Baaqi ko sirf roles; bina login kuch nahi. */
 if(!Auth::user()) ok(['state'=>['users'=>[],'requests'=>[],'roles'=>[]]]);
 $__st=accessState();
 if(!Auth::canModule('users')){ $__st['users']=[]; $__st['requests']=[]; }
 ok(['state'=>$__st]);
case 'user-create':needLogin();Auth::requireModule('users');$d=body();$id=applyUser('', $d,true);ok(['id'=>$id,'state'=>accessState()]);
case 'user-update':needLogin();Auth::requireModule('users');$d=body();applyUser($d['id'],$d,false);ok(['state'=>accessState()]);
case 'signup-approve':needLogin();Auth::requireModule('users');$d=body();$p=DB::pdo();$q=$p->prepare("SELECT * FROM signup_requests WHERE id=? AND status='PENDING'");$q->execute([$d['id']]);$r=$q->fetch();if(!$r)fail('Request not found.');$role=roleIdByName($d['role']??'Cashier');$mods=[];foreach($d['modules']??[] as $k)if($m=moduleId($k))$mods[]=$m;UserService::create(['full_name'=>$r['full_name'],'email'=>$r['email'],'username'=>'','phone'=>$r['phone']??'','password'=>'','password_hash_override'=>$r['password_hash'],'password_algo'=>'ARGON2ID','role_id'=>$role,'modules'=>$mods,'is_admin'=>0],$r['id']);ok(['state'=>accessState()]);
case 'signup-reject':needLogin();Auth::requireModule('users');$d=body();DB::pdo()->prepare("UPDATE signup_requests SET status='REJECTED',reviewed_by_user_id=?,reviewed_at=NOW(6) WHERE id=? AND status='PENDING'")->execute([current_user()['id'],$d['id']]);ok(['state'=>accessState()]);
case 'dashboard-state':needLogin();
 /* V200 — sale ke figures sirf usay jis ke paas dashboard / reports ka haq
    ho. Yeh data har page par aata hai (db_boot.js) — cashier ke browser
    tak poore business ki sale pohanch jati thi. Cashier ko sirf kaam ki
    ginti (running, kitchen, tables). */
 {$st=PageData::dashboard();
  if(!(Auth::isManager()||Auth::canModule('dashboard')||Auth::canModule('reports'))){
    $keep=['runningOrders','preparing','ready','delayed','onlineNew','ridersRoad','occupiedTables','totalTables','shift','updatedAt'];
    $st=array_intersect_key($st,array_flip($keep));
  }
  ok(['state'=>$st]);}
case 'store-state':needLogin();ok(['state'=>PageData::storeState()]);
case 'inventory-category-create':needLogin();Auth::requireModule('inventory');$d=body();InventoryService::createCategory(trim($d['name']??''));ok(['state'=>PageData::storeState()]);
case 'inventory-item-create':needLogin();
 Audit::log('INVENTORY_ITEM','inventory',['label'=>(string)(body()['name']??'')]);Auth::requireModule('inventory');$d=body();$p=DB::pdo();$cat=$p->prepare("SELECT id FROM inventory_categories WHERE site_id=? AND name=? LIMIT 1");$cat->execute([site_id(),$d['category']]);$cid=$cat->fetchColumn();$unitCode=strtoupper($d['stockUnit']==='piece'?'PCS':$d['stockUnit']);$u=$p->prepare("SELECT id FROM units WHERE code=? LIMIT 1");$u->execute([$unitCode]);$uid=$u->fetchColumn();$l=$p->prepare("SELECT id FROM stock_locations WHERE site_id=? AND name=? LIMIT 1");$l->execute([site_id(),$d['storage']]);$lid=$l->fetchColumn()?:$p->query("SELECT id FROM stock_locations WHERE site_id=".$p->quote(site_id())." LIMIT 1")->fetchColumn();$usage=['Recipe Ingredient'=>'RECIPE_INGREDIENT','Direct Sale'=>'DIRECT_SALE','Both'=>'BOTH'][$d['usage']]??'RECIPE_INGREDIENT';InventoryService::createItem(['name'=>$d['name'],'category_id'=>$cid,'sku'=>$d['sku']??'','barcode'=>$d['barcode']??'','usage_mode'=>$usage,'stock_unit_id'=>$uid,'purchase_unit_name'=>$d['purchaseUnit'],'purchase_factor'=>(float)$d['purchaseFactor'],'avg_cost'=>(float)$d['avgStockCost'],'reorder_level'=>(float)$d['reorderQty'],'opening_qty'=>(float)$d['stockQty'],'location_id'=>$lid,'track_batch'=>!empty($d['batch']),'track_expiry'=>!empty($d['expiry'])]);ok(['state'=>PageData::storeState()]);
case 'purchase-receive':needLogin();
 Audit::log('PURCHASE_RECEIVE','purchasing');Auth::requireModule('purchasing');$d=body();$p=DB::pdo();$supplierName=$d['meta']['supplier']??'Supplier';$q=$p->prepare("SELECT id FROM suppliers WHERE tenant_id=? AND name=? LIMIT 1");$q->execute([tenant_id(),$supplierName]);$sid=$q->fetchColumn();if(!$sid){$sid=uuid();$p->prepare("INSERT INTO suppliers(id,tenant_id,site_id,name,status) VALUES(?,?,?,?,'ACTIVE')")->execute([$sid,tenant_id(),site_id(),$supplierName]);}$lines=[];foreach($d['lines'] as $x){$itemId=(string)($x['itemId']??'');$iq=$p->prepare("SELECT id,purchase_factor,default_storage_location_id FROM inventory_items WHERE id=? AND site_id=?");$iq->execute([$itemId,site_id()]);$it=$iq->fetch();if(!$it&&!empty($x['itemName'])){$iq=$p->prepare("SELECT id,purchase_factor,default_storage_location_id FROM inventory_items WHERE site_id=? AND name=? LIMIT 1");$iq->execute([site_id(),$x['itemName']]);$it=$iq->fetch();}if(!$it)continue;$lines[]=['item_id'=>$it['id'],'purchase_qty'=>(float)$x['purchaseQty'],'purchase_factor'=>(float)$it['purchase_factor'],'unit_cost'=>(float)$x['unitCost'],'location_id'=>$it['default_storage_location_id']?:$p->query("SELECT id FROM stock_locations WHERE site_id=".$p->quote(site_id())." LIMIT 1")->fetchColumn(),'batch_no'=>'','expiry_date'=>''];}$grn=$d['meta']['reference']??('GRN-'.date('Ymd-His'));PurchaseService::receive(['grn_no'=>$grn,'supplier_id'=>$sid,'supplier_invoice_no'=>''],$lines);$amount=array_sum(array_map(fn($x)=>(float)$x['purchaseQty']*(float)$x['unitCost'],$d['lines']));ok(['amount'=>$amount,'movements'=>$lines,'state'=>PageData::storeState()]);
case 'store-save-state':needLogin();$d=body();$p=DB::pdo();foreach($d['menuCategories']??[] as $c){$q=$p->prepare("SELECT id FROM menu_categories WHERE site_id=? AND name=? LIMIT 1");$q->execute([site_id(),$c['name']]);$cid=$q->fetchColumn();if(!$cid){$cid=uuid();$p->prepare("INSERT INTO menu_categories(id,tenant_id,site_id,name,is_active) VALUES(?,?,?,?,1)")->execute([$cid,tenant_id(),site_id(),$c['name']]);}$station=strtoupper($c['printer']??'MAIN');$pr=$p->prepare("SELECT id FROM printers WHERE site_id=? AND UPPER(station_code)=? AND is_active=1 LIMIT 1");$pr->execute([site_id(),$station]);$pid=$pr->fetchColumn();if($pid){$p->prepare("DELETE FROM menu_category_printer_routes WHERE category_id=?")->execute([$cid]);$p->prepare("INSERT INTO menu_category_printer_routes(id,tenant_id,site_id,category_id,printer_id,is_primary,print_rule,is_active) VALUES(?,?,?,?,?,1,'PENDING_QTY_ONLY',1)")->execute([uuid(),tenant_id(),site_id(),$cid,$pid]);}}ok(['state'=>PageData::storeState()]);
case 'recipe-save':needLogin();Auth::requireModule('recipe');$d=body();$p=DB::pdo();$cq=$p->prepare("SELECT id FROM menu_categories WHERE site_id=? AND name=? LIMIT 1");$cq->execute([site_id(),$d['category']]);$cid=$cq->fetchColumn();if(!$cid)fail('Menu category not found.');$menuId=$d['id']??'';if($menuId&&!preg_match('/^[0-9a-f-]{36}$/i',$menuId))$menuId='';$ingredients=[];foreach($d['ingredients']??[] as $x){$iid=(string)($x['itemId']??'');if(!preg_match('/^[0-9a-f-]{36}$/i',$iid)&&!empty($x['itemName'])){$iq=$p->prepare("SELECT id FROM inventory_items WHERE site_id=? AND name=? LIMIT 1");$iq->execute([site_id(),$x['itemName']]);$iid=$iq->fetchColumn()?:'';}if($iid)$ingredients[]=['item_id'=>$iid,'qty'=>(float)$x['qty'],'waste_pct'=>(float)($x['wastePct']??0)];}$id=RecipeService::save(['menu_item_id'=>$menuId,'category_id'=>$cid,'code'=>'','name'=>$d['menuName'],'description'=>'','consumption_type'=>$d['mode']==='direct'?'DIRECT_INVENTORY':'RECIPE','direct_inventory_item_id'=>(function()use($p,$d){$iid=$d['inventoryItemId']??null;if($iid&&preg_match('/^[0-9a-f-]{36}$/i',(string)$iid))return$iid;if(!empty($d['inventoryItemName'])){$q=$p->prepare("SELECT id FROM inventory_items WHERE site_id=? AND name=? LIMIT 1");$q->execute([site_id(),$d['inventoryItemName']]);return$q->fetchColumn()?:null;}return null;})(),'direct_inventory_qty'=>$d['directQty']??null,'base_price'=>0,'yield_qty'=>$d['yieldQty']??1],$ingredients);$state=PageData::storeState();$recipe=null;foreach($state['recipes'] as $r)if($r['id']===$id)$recipe=$r;ok(['recipe'=>$recipe?:['id'=>$id]+$d,'state'=>$state]);
case 'pos-next-bill':needLogin();ok(['next'=>pos_bill_no((int)PageData::nextBill())]);

case 'pos-table-bill':needLogin();Auth::requireModule('pos');
 /* V195 — table chuna -> us table ka KHULA bill (kisi bhi counter,
    tablet ya waiter ka, kisi bhi shift ka). POS isay khol deta hai agar
    yeh cashier ka apna hai ya user manager hai (wohi pehra jo
    pos-hold-open par hai); warna batata hai ke bill kis ke paas hai,
    taake usi table par doosra bill na ban jaye. */
 $tn=trim((string)($_GET['table']??''));
 if($tn==='')ok(['bill'=>null]);
 $tq=DB::pdo()->prepare("SELECT o.id,o.bill_no,o.created_by_user_id,COALESCE(u.full_name,'') by_name
                           FROM orders o JOIN dining_tables dt ON dt.id=o.table_id
                           LEFT JOIN users u ON u.id=o.created_by_user_id
                          WHERE o.site_id=? AND o.order_status='OPEN'
                            AND (dt.display_name=? OR dt.table_code=?)
                          ORDER BY COALESCE(o.opened_at,o.created_at) DESC LIMIT 1");
 $tq->execute([site_id(),$tn,$tn]);
 $tb=$tq->fetch(PDO::FETCH_ASSOC);
 if(!$tb)ok(['bill'=>null]);
 /* V201 — malik ka faisla: table ka bill KOI BHI counter khol sakta hai
    (jis table par items pehle se hain, click karte hi wohi items). Paisa
    us counter ke account mein jata hai jo bill band kare. */
 ok(['bill'=>['id'=>$tb['id'],'bill_no'=>$tb['bill_no'],'can_open'=>true,'by'=>'']]);

case 'pos-shift-bills':needLogin();Auth::requireModule('pos');
 /* V195 — Duplicate Bill ki fehrist HAR CLICK par taaza: is cashier ki
    khuli shift ke SAARE band bill (pehle sirf page load par, aur sirf
    aakhri 50). Wahi function jo POS boot chalata hai. */
 $shq=DB::pdo()->prepare("SELECT id,shift_no,shift_seq,opened_at FROM cashier_shifts
                           WHERE site_id=? AND cashier_user_id=? AND status='OPEN'
                           ORDER BY opened_at DESC LIMIT 1");
 $shq->execute([site_id(), current_user()['id'] ?? '']);
 ok(['bills'=>PageData::shiftBills($shq->fetch(PDO::FETCH_ASSOC)?:null, today())]);

case 'pos-bills-on':needLogin();Auth::requireModule('pos');
 /* ============================================================
    V189 — DUPLICATE BILL MEIN TAREEKH KA OPTION.

    Duplicate ki fehrist sirf CHALTE account ke bill dikhati thi, aur
    wo bhi POS ke safhe ke load hote waqt ek dafa. Kal ka bill dobara
    chhapna ho to koi raasta hi nahi tha — cashier ko Reports kholni
    parti thi.

    Ab tareekh chun kar us din ke band bill mangwaye ja sakte hain.
    Bil-default aaj ki tareekh.

    PEHRA WAISA KA WAISA: `Scope::orderWhere()` wahi hai jo baqi har
    jagah — cashier sirf apne bill dekhta hai, manager sab. Aur site
    ki shart lagi hui hai, to kisi doosre business ka bill kisi soorat
    nahi aa sakta.
    ============================================================ */
 $d0=preg_replace('/[^0-9\-]/','',(string)($_GET['date']??''));
 if($d0===''||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$d0)) $d0=date('Y-m-d');
 ok(['date'=>$d0,'bills'=>PageData::billsOn($d0)]);
/* ============================================================
   V219 — DUPLICATE BILL, ASAL BILL KI TARAH CHHAPTA HAI.
   Pehle Duplicate server ki PDF (bill-pdf) naye tab mein kholta tha.
   Browser ka PDF viewer printer driver ka page size leta hai (thermal
   driver ~279mm), is liye har duplicate par poora lamba kaghaz nikalta
   tha, aur Ctrl+P bhi karna parta tha. Ab yeh action band bill ke asli
   items aur raqam deta hai; POS unhen wahi printBill() se chhapta hai jo
   Close bill par chalta hai: seedha bill printer (kaghaz bill par khatam,
   phir cut), warna browser print jis ki lambai auto hai.
   Pehra: wahi Scope::orderWhere — cashier sirf apne bill, manager sab;
   site ki shart. Har reprint Audit log mein (BILL_REPRINT).
   ============================================================ */
case 'pos-bill-copy':needLogin();Auth::requireModule('pos');
 $bill=preg_replace('/[^0-9A-Za-z-]/','',(string)($_GET['bill']??''));
 $oid=preg_replace('/[^0-9A-Za-z-]/','',(string)($_GET['id']??''));
 if($bill===''&&$oid==='')fail('A bill number is required');
 $p=DB::pdo();
 [$sw,$sa]=\Aio\Services\Scope::orderWhere('o');
 $oq=$p->prepare("SELECT o.id,o.bill_no,o.service_mode,o.order_status,o.subtotal,o.discount_amount,o.service_charge,COALESCE(o.delivery_charge,0) delivery_charge,
                         o.tax_amount,o.grand_total,o.paid_amount,o.closed_at,o.created_at,o.fiscal_invoice_no,
                         COALESCE(dt.display_name,dt.table_code) tbl,u.full_name cashier
                    FROM orders o LEFT JOIN dining_tables dt ON dt.id=o.table_id LEFT JOIN users u ON u.id=o.created_by_user_id
                   WHERE o.site_id=? AND ".($oid!==''?"o.id=?":"o.bill_no=?")." AND $sw ORDER BY o.created_at DESC LIMIT 1");
 $oq->execute(array_merge([site_id(),$oid!==''?$oid:$bill],$sa));$o=$oq->fetch();
 if(!$o)fail('Bill not found',404);
 if((string)$o['order_status']!=='CLOSED')fail('This bill is not closed yet — print it from the bill screen');
 $iq=$p->prepare("SELECT oi.qty,oi.unit_price,oi.line_total,COALESCE(oi.item_name_snapshot,mi.name) nm,oi.variant_name_snapshot vn,oi.kitchen_note
                    FROM order_items oi LEFT JOIN menu_items mi ON mi.id=oi.menu_item_id WHERE oi.order_id=? AND oi.status='ACTIVE' ORDER BY oi.created_at");
 $iq->execute([$o['id']]);
 $lines=[];
 foreach($iq->fetchAll() as $it){
   $nm=(string)$it['nm'].((string)($it['vn']??'')!==''?' ('.$it['vn'].')':'');
   $lines[]=['name'=>$nm,'qty'=>(float)$it['qty'],'price'=>(float)$it['unit_price'],'note'=>(string)($it['kitchen_note']??'')];
 }
 $pq=$p->prepare("SELECT GROUP_CONCAT(DISTINCT pm.name ORDER BY pm.name SEPARATOR ' + ') m, COALESCE(SUM(COALESCE(py.received_amount,py.amount)),0) rcv
                    FROM payments py LEFT JOIN payment_methods pm ON pm.id=py.payment_method_id WHERE py.order_id=? AND py.status<>'VOID'");
 $pay=['m'=>'','rcv'=>0];try{$pq->execute([$o['id']]);$pay=$pq->fetch()?:$pay;}catch(Throwable $e){}
 $sub=(float)$o['subtotal'];$disc=(float)$o['discount_amount'];$svc=(float)$o['service_charge'];$tax=(float)$o['tax_amount'];
 $base=$sub-$disc+$svc;
 $rcv=(float)$pay['rcv']; if($rcv<(float)$o['grand_total']) $rcv=max($rcv,(float)$o['paid_amount'],(float)$o['grand_total']);
 /* tax andar shamil (inclusive) ho to grand = base; rate tax ko baqi raqam par */
 $incl=$tax>0 && abs($base+(float)$o['delivery_charge']-(float)$o['grand_total'])<0.5;
 $net=$incl?$base-$tax:$base; $taxPct=$net>0?round($tax/$net*100,1):0;
 if(abs($taxPct-round($taxPct))<0.06)$taxPct=(int)round($taxPct);
 try{ \Aio\Services\Audit::log('BILL_REPRINT','pos',['id'=>$o['id'],'label'=>'Bill '.$o['bill_no']]); }catch(Throwable $e){}
 ok(['bill'=>['id'=>$o['id'],'billNo'=>(string)$o['bill_no'],'mode'=>(string)$o['service_mode'],'table'=>(string)($o['tbl']??''),
   'cashier'=>(string)($o['cashier']??''),'at'=>(string)($o['closed_at']?:$o['created_at']),'fbrNo'=>(string)($o['fiscal_invoice_no']??''),
   'pay'=>(string)($pay['m']??''),'rcv'=>round($rcv,2),'taxPct'=>$taxPct,
   't'=>['sub'=>$sub,'disc'=>$disc,'svc'=>$svc,'tax'=>$tax,'dlv'=>(float)$o['delivery_charge'],'grand'=>(float)$o['grand_total'],'inclusive'=>$incl],
   'lines'=>$lines]]);

case 'pos-diagnostics':needLogin();$p=DB::pdo();$out=['tenant_id'=>tenant_id(),'site_id'=>site_id(),'role'=>cfg('app.role')];
$sq=$p->prepare("SELECT name FROM sites WHERE id=?");$sq->execute([site_id()]);$out['site_name']=$sq->fetchColumn()?:'(site row missing!)';
$c=function($sql,$a)use($p){$q=$p->prepare($sql);$q->execute($a);return (int)$q->fetchColumn();};
$out['menu_items_this_site']=$c("SELECT COUNT(*) FROM menu_items WHERE site_id=? AND deleted_at IS NULL",[site_id()]);
$out['menu_items_pos_visible']=$c("SELECT COUNT(*) FROM menu_items WHERE site_id=? AND deleted_at IS NULL AND is_active=1 AND is_pos=1",[site_id()]);
$out['menu_items_other_sites']=$c("SELECT COUNT(*) FROM menu_items WHERE tenant_id=? AND site_id<>? AND deleted_at IS NULL",[tenant_id(),site_id()]);
$out['menu_items_no_category']=$c("SELECT COUNT(*) FROM menu_items mi LEFT JOIN menu_categories mc ON mc.id=mi.category_id WHERE mi.site_id=? AND mi.deleted_at IS NULL AND mc.id IS NULL",[site_id()]);
$out['stranded_ui_records_menu']=$c("SELECT COUNT(*) FROM ui_records WHERE tenant_id=? AND module_key='menu' AND deleted=0",[tenant_id()]);
$out['categories']=$c("SELECT COUNT(*) FROM menu_categories WHERE site_id=? AND deleted_at IS NULL",[site_id()]);
$out['payment_methods']=$c("SELECT COUNT(*) FROM payment_methods WHERE site_id=?",[site_id()]);
$out['stock_locations']=$c("SELECT COUNT(*) FROM stock_locations WHERE site_id=?",[site_id()]);
$out['tables']=$c("SELECT COUNT(*) FROM dining_tables WHERE site_id=?",[site_id()]);
$out['units_global']=$c("SELECT COUNT(*) FROM units",[]);
$out['sites_in_tenant']=$c("SELECT COUNT(*) FROM sites WHERE tenant_id=? AND deleted_at IS NULL",[tenant_id()]);
$mm=$p->prepare("SELECT mi.name,mi.base_price,mi.is_active,mi.is_pos,COALESCE(mc.name,'(no category)') cat,mi.site_id FROM menu_items mi LEFT JOIN menu_categories mc ON mc.id=mi.category_id WHERE mi.tenant_id=? AND mi.deleted_at IS NULL ORDER BY mi.created_at DESC LIMIT 20");$mm->execute([tenant_id()]);$out['recent_items']=$mm->fetchAll();
$bt=null;try{$bt=count(PageData::posBoot()['products']);}catch(Throwable $e){$out['posBoot_error']=$e->getMessage();}
$out['posBoot_products']=$bt;
ok(['diag'=>$out]);
case 'qr':
 /* V64.2 — QR ab ISI computer par banta hai.
    Pehle POS `api.qrserver.com` (internet) se image mangwata tha aur
    nakami is missing the `onerror="this.remove()"` se QR khamoshi se gayab ho jata
    tha. Offline POS aur FBR bill ke liye yeh na-qabil-e-qabool hai. */
 $data=(string)($_GET['data']??'');
 if($data===''||strlen($data)>300)fail('data is required (max 300 characters)');
 $m=\Aio\Services\Qr::matrix($data);
 if(!$m)fail('QR could not be generated (data is too long)');
 $n=count($m);$px=max(1,min(8,(int)($_GET['scale']??4)));$q=2;
 $side=($n+2*$q)*$px;
 $r='';
 for($y=0;$y<$n;$y++)for($x=0;$x<$n;$x++)if($m[$y][$x])
   $r.='<rect x="'.(($x+$q)*$px).'" y="'.(($y+$q)*$px).'" width="'.$px.'" height="'.$px.'"/>';
 $svg='<svg xmlns="http://www.w3.org/2000/svg" width="'.$side.'" height="'.$side.'" viewBox="0 0 '.$side.' '.$side.'">'
     .'<rect width="'.$side.'" height="'.$side.'" fill="#fff"/><g fill="#000">'.$r.'</g></svg>';
 while(ob_get_level())ob_end_clean();
 header('Content-Type: image/svg+xml');header('Cache-Control: public, max-age=86400');
 header('Content-Length: '.strlen($svg));echo $svg;exit;

/* ============================================================
   V70 — wo char modules jo ab tak sirf screens the.
   KDS naqli `const orders=[...]` dikhata tha, Shift/Running Orders/Void
   `ui_records` mein likhte the. Ab chaaron asli tables par.
   ============================================================ */
case 'kds-tickets':needLogin();
 if(!Auth::canModule('kds')&&!Auth::canModule('pos'))fail('Permission denied',403);
 ok(['tickets'=>OpsService::kdsTickets((int)($_GET['minutes']??240))]);

case 'kds-status':needLogin();
 if(!Auth::canModule('kds')&&!Auth::canModule('pos'))fail('Permission denied',403);
 $d=body();
 try{$r=OpsService::kdsSetStatus((string)($d['id']??''),(string)($d['status']??''));}
 catch(Throwable $e){fail($e->getMessage());}
 ok($r);

/* V75 — YEH NAAM BADLE GAYE.
   V70 mein maine `shift-open` / `shift-close` naam se naye endpoints
   daal diye the — magar POS ke paas PEHLE SE isi naam ke endpoints the
   (neeche, `shift-preview` ke saath). PHP switch pehla match chalata
   hai, is liye POS ka "Close Shift" mere naye endpoint par ja raha tha
   jo bilkul alag payload maangta hai. Nateeja: shift close hoti hi
   nahi thi.
   Shift Management page ab `shiftmgr-*` use karta hai; POS ke purane
   endpoints jaise the waise hain. */
case 'backup-list':needLogin();
 try{Scope::requireManagement('viewing backups');}catch(Throwable $e){fail($e->getMessage(),403);}
 ok(\Aio\Services\BackupService::listBackups());

case 'backup-now':needLogin();
 try{Scope::requireManagement('creating a backup');}catch(Throwable $e){fail($e->getMessage(),403);}
 $r=\Aio\Services\BackupService::create('MANUAL');
 if(empty($r['ok']))fail((string)$r['message']);
 ok($r+\Aio\Services\BackupService::listBackups());

case 'backup-settings':needLogin();$d=body();
 if(!\Aio\Services\Scope::isManagement())fail('Access denied.',403);   /* V204 — backup ki fehrist sirf management */
 try{
   if(array_key_exists('backup_path',$d))\Aio\Services\BackupService::saveSetting('backup_path',(string)$d['backup_path']);
   if(array_key_exists('auto_on_close',$d))\Aio\Services\BackupService::saveSetting('auto_on_close',(string)$d['auto_on_close']);
 }catch(Throwable $e){fail($e->getMessage(),403);}
 ok(\Aio\Services\BackupService::listBackups());

case 'backup-download':needLogin();
 try{Scope::requireManagement('downloading backups');}catch(Throwable $e){fail($e->getMessage(),403);}
 try{$body=\Aio\Services\BackupService::read((string)($_GET['file']??''));}
 catch(Throwable $e){fail($e->getMessage(),404);}
 while(ob_get_level())ob_end_clean();
 header('Content-Type: application/json');
 header('Content-Disposition: attachment; filename="'.basename((string)($_GET['file']??'backup.json')).'"');
 header('Content-Length: '.strlen($body));echo $body;exit;

case 'backup-restore':needLogin();$d=body();
 /* Restore MOJOODA DATA PAR LIKH DETA HAI. Is liye: business ka naam
    hu-ba-hu, aur pehle khud-ba-khud safety backup. */
 $json=(string)($d['json']??'');
 if($json===''&&!empty($d['file'])){
   try{$json=\Aio\Services\BackupService::read((string)$d['file']);}
   catch(Throwable $e){fail($e->getMessage(),404);}
 }
 if($json==='')fail('Choose a backup file first.');
 try{ok(\Aio\Services\BackupService::restore($json,(string)($d['confirm']??'')));}
 catch(Throwable $e){fail($e->getMessage());}

case 'shiftmgr-list':needLogin();Auth::requireModule('shift');
 /* V167 — `open` ab SIRF is user ki apni khuli shift hai.
    Pehle yahan list ki pehli OPEN row utha li jati thi — chahe wo kisi
    aur cashier ki ho. Malik admin hai, usay sab ki shifts nazar aati
    hain, is liye apna account band karne ke baad bhi screen "khuli
    shift" dikhati rehti thi — aur us ka Close button DOOSRE banday ki
    shift band karta tha. Tafseel OpsService::shiftOpenState() mein. */
 ok(['shifts'=>OpsService::shiftList()]+OpsService::shiftOpenState());

case 'shiftmgr-open':needLogin();Auth::requireModule('shift');$d=body();
 try{$r=OpsService::shiftOpen((float)($d['opening_cash']??0));}
 catch(Throwable $e){fail($e->getMessage());}
 ok($r+['shifts'=>OpsService::shiftList()]);

case 'shiftmgr-expected':needLogin();Auth::requireModule('shift');
 ok(['expected'=>OpsService::shiftExpected((string)($_GET['id']??''))]);

case 'closing-history':needLogin();
 /* Cashier sirf apni, manager sab — filter Scope se, UI se nahi. */
 try{ok(OpsService::closingHistory(['from'=>(string)($_GET['from']??''),'to'=>(string)($_GET['to']??''),
     'user'=>(string)($_GET['user']??'')]));}
 catch(Throwable $e){fail($e->getMessage());}

case 'activity-log':needLogin();
 try{ok(Audit::search(['from'=>(string)($_GET['from']??''),'to'=>(string)($_GET['to']??''),
     'user'=>(string)($_GET['user']??''),'action'=>(string)($_GET['action']??''),
     'module'=>(string)($_GET['module']??''),'q'=>(string)($_GET['q']??'')])
     +['actions'=>Audit::actions()]);}
 catch(Throwable $e){fail($e->getMessage(),403);}

case 'whatsapp-settings':needLogin();
 ok(['settings'=>\Aio\Services\WhatsApp::publicSettings(),'queue'=>\Aio\Services\WhatsApp::queue(50)]);

case 'whatsapp-save':needLogin();$d=body();
 try{\Aio\Services\WhatsApp::saveSettings($d);}catch(Throwable $e){fail($e->getMessage(),403);}
 ok(['settings'=>\Aio\Services\WhatsApp::publicSettings()]);

case 'whatsapp-retry':needLogin();$d=body();
 try{$r=\Aio\Services\WhatsApp::retry((string)($d['id']??''));}catch(Throwable $e){fail($e->getMessage(),403);}
 ok($r+['queue'=>\Aio\Services\WhatsApp::queue(50)]);

case 'shiftmgr-report':needLogin();Auth::requireModule('shift');
 try{$r=OpsService::shiftReport((string)($_GET['id']??''));}catch(Throwable $e){fail($e->getMessage());}
 ok(['report'=>$r]);

case 'shiftmgr-report-pdf':needLogin();
 /* POS ka cashier bhi apni shift ki report chhap sake — usay 'shift'
    module ki ijazat na ho tab bhi. Magar SIRF APNI: dosre ki shift ka
    id daal kar report nikalna band hai. */
 if(!Auth::canModule('shift')&&!Auth::canModule('pos'))fail('Permission denied',403);
 if(!Scope::ownsShift((string)($_GET['id']??'')))fail('You can only print your own shift reports.',403);
 Audit::log('CLOSING_REPRINT','shift',['id'=>(string)($_GET['id']??'')]);
 /* V73 — closing report HAMESHA 80mm par, wahi kaghaz jo counter par
    laga hota hai. Bill ke hi Pdf/BillTemplate se banta hai taake shakl
    aur alignment ek jaisi rahe. */
 try{$r=OpsService::shiftReport((string)($_GET['id']??''));}catch(Throwable $e){fail($e->getMessage());}
 $st=SettingsService::get();
 $ctx=['site'=>$st['branch_name']??'','business'=>$st['business_name']??'','address'=>$st['address']??'',
       'phone'=>$st['phone']??'','ntn'=>$st['ntn']??'','header'=>'','footer'=>'',
       'currency'=>$st['currency']??'PKR','fbr_no'=>'','fbr_pending'=>false];
 /* V181 — ab do alag parchiyan: `part=sale` aur `part=cash`.
    `part` na bheja jaye to BILKUL purani poori parchi — Shift
    Management aur Closing History ka reprint jaisa tha waisa hi. */
 $part=strtolower(trim((string)($_GET['part']??'all')));
 if(!in_array($part,['sale','cash'],true))$part='all';
 /* V186 — closing ki parchi: font 11, hashiya 4pt, line ka faasla 15pt.
    Customer ke bill par koi farq nahi — wo `Pdf::receipt()` ke purane
    default (9 / 12 / 13) par hi chhapta hai. */
 /* V187 — `dup=1` aaye to parchi par DUPLICATE ka band. Shift band karne
    wala raasta yeh nahi bhejta (wo asli parchi hai); Shift Management aur
    Closing History ke "Print report" bhejte hain. */
 $dup=($_GET['dup']??'')==='1';
 /* V188 — 780pt (~275mm) se lambi parchi kai safhon mein tooth jati hai.
    Un ke thermal driver ki hadd 279mm hai; is se neeche rakha taake
    driver ke apne kinaron ki jagah bhi bach jaye. */
 /* V189 — font 11 se 10 (malik: "font size ziada large ho gya tha, thora
    chota krna hai"). Line ka faasla bhi usi nisbat se 15 -> 14.
    Ek line mein ab 36 harf (11 par 33 thay), to item ke naam kam katenge. */
 $pdf=\Aio\Services\Pdf::receipt(BillTemplate::shiftReport($r,$ctx,$part,10,4.0,$dup),226.0,4.0,14.0,780.0);
 $tag=$part==='sale'?'-sale':($part==='cash'?'-closing':'');
 while(ob_get_level())ob_end_clean();
 header('Content-Type: application/pdf');
 header('Content-Disposition: inline; filename="shift-'.$r['shift'].$tag.'.pdf"');
 header('Content-Length: '.strlen($pdf));echo $pdf;exit;

case 'shiftmgr-close':needLogin();Auth::requireModule('shift');$d=body();
 if(($ob=pos_open_bills_msg((string)($d['id']??'')))!==null){http_response_code(409);echo json_encode(['ok'=>false,'code'=>'OPEN_BILLS','message'=>$ob],JSON_UNESCAPED_UNICODE);exit;}/* V200 */
 try{$r=OpsService::shiftClose((string)($d['id']??''),(float)($d['counted']??0),(string)($d['note']??''));}
 catch(Throwable $e){fail($e->getMessage());}
 ok($r+['shifts'=>OpsService::shiftList()]);

case 'guide':needLogin();
 /* V72 — har module ki apni guide, software ke andar. Pehle koi madad
    thi hi nahi: naya customer andaza lagata tha, ghalat tareeqe se kaam
    karta tha, aur phir support ko phone karta tha. */
 $k=preg_replace('/[^a-z_]/','',strtolower((string)($_GET['module']??'')));
 $g=Guide::get($k);
 if(!$g)ok(['guide'=>null]);
 ok(['guide'=>$g+['module'=>$k]]);

case 'pos-hold-open':needLogin();Auth::requireModule('pos');
 /* Held bill kholne ke liye us ke items chahiyen. Pehle POS `ui_records`
    mein rakha hua cart JSON parhta tha; asli order mein wo hai hi nahi. */
 $oid=(string)($_GET['id']??'');
 if($oid==='')fail('Which bill?');
 if(!Scope::isManagement()){
   /* V201 — table ka bill har counter khol sakta hai; baqi bill sirf apne. */
   $chk=DB::pdo()->prepare("SELECT COUNT(*) FROM orders WHERE id=? AND site_id=? AND (created_by_user_id=? OR table_id IS NOT NULL)");
   $chk->execute([$oid,site_id(),Scope::userId()]);
   if((int)$chk->fetchColumn()===0)fail('That bill belongs to another user.',403);
 }
 ok(OpsService::holdBillItems($oid));

case 'pos-start':needLogin();Auth::requireModule('pos');
 /* ============================================================
    POS ka poora aghaz — EK request mein.

    Pehle POS shuru hote waqt chhe alag calls karta tha: settings-get,
    shift-current, pos-boot, pos-holds, qr-pending, sync-status. Aur
    yeh sab SYNCHRONOUS hain — har ek browser ko rok deti hai.

    Cloud par yeh mahsoos nahi hota. Branch computer par hota hai:
    wahan `php -S` ek waqt mein EK hi request leta hai, is liye chhe
    calls qatar mein lagti hain. Har ek 25-60 ms — yani POS chalne se
    pehle hi ek chauthai second se zyada jam jata hai. Aur `boot()` har
    delete aur refresh par dobara chalta hai, to yeh dair baar baar
    aati hai.

    Ab ek request. Andar wahi khaane, wahi naam — POS ka baqi code
    waisa hi chalta hai.
    ============================================================ */
 /* ============================================================
    `pos-boot` apne jawab mein posBoot() ke ILAWA bhi kai cheezein daalta
    hai: `can` (permissions), `cashier`, `site`, branding. `pos-start`
    banate waqt maine sirf posBoot() liya aur wo sab chhor diya.

    Nateeja seedha nazar aaya: owner/admin ko F8 par "Only an Admin or
    Manager can download" milta tha — kyunke `CAN.manage` hi khali reh
    jata tha. Isi tarah cashier ka naam aur branch ka naam bhi ghayab
    hote.

    Is liye ab bilkul wahi payload banaya jata hai jo `pos-boot` banata
    hai: neeche wala hissa usi se liya gaya hai, taake dono kabhi alag
    na hon.
    ============================================================ */
 $bu=Auth::user(); $out = ['boot'=>PageData::posBoot()];
 try{
   $sq=DB::pdo()->prepare("SELECT name FROM sites WHERE id=? LIMIT 1");
   $sq->execute([site_id()]);
   $out['boot']['site']=['name'=>(string)($sq->fetchColumn()?:'Main Branch')];
 }catch(Throwable $e){}
 $out['boot']['can']=['manage'=>Auth::isManager(),
                      'reports'=>Auth::canModule('reports'),
                      'offline_download'=>(cfg('app.role')==='cloud'),
                      'modules'=>Auth::effectiveModules()];
 $out['boot']['cashier']=['name'=>$bu['full_name']??'Cashier',
                          'role'=>Auth::isManager()?(!empty($bu['is_tenant_admin'])?'Admin':'Manager'):'Cashier'];
 try{
   $bq=DB::pdo()->prepare("SELECT name,display_name,logo_url,brand_color,brand_accent FROM tenants WHERE id=? LIMIT 1");
   $bq->execute([tenant_id()]);
   if($br=$bq->fetch()) $out['boot']['brand']=$br;
 }catch(Throwable $e){}
 /* Har hissa alag try mein: koi ek toote to POS bina us hisse ke chal
    jaye, poora aghaz na ruke. */
 try{ $st=SettingsService::get(); $st['tax_mode']=\Aio\Services\TaxMode::current();
      $out['settings']=$st; }catch(Throwable $e){ $out['settings']=null; }
 try{ $out['fiscal']=['enabled'=>FiscalService::availableHere(),
                      'tenant_on'=>FiscalService::enabledForTenant(),
                      'provider'=>(string)(FiscalService::settings()['provider']??'NONE')];
 }catch(Throwable $e){ $out['fiscal']=null; }
 try{ $out['holds']=OpsService::holdBills(); }catch(Throwable $e){ $out['holds']=[]; }
 try{ $q=DB::pdo()->prepare("SELECT o.id,o.table_name,o.items_json,o.total,o.note,o.created_at,
                                    s.guest_name,s.guest_phone,s.table_id
                               FROM qr_orders o JOIN qr_sessions s ON s.id=o.session_id
                              WHERE o.site_id=? AND o.status='PENDING' ORDER BY o.created_at");
      $q->execute([site_id()]);
      $rows=[];
      foreach($q->fetchAll() as $r){
        $rows[]=['id'=>$r['id'],'table'=>$r['table_name'],
                 'items'=>json_decode((string)$r['items_json'],true)?:[],
                 'total'=>(float)$r['total'],'note'=>$r['note'],
                 'name'=>$r['guest_name'],'phone'=>$r['guest_phone'],
                 'source'=>$r['table_id']?'TABLE':'APP',
                 'at'=>substr((string)$r['created_at'],11,5)];
      }
      $out['qr_orders']=$rows;
 }catch(Throwable $e){ $out['qr_orders']=[]; }
 try{ $out['licence']=Licence::current(); }catch(Throwable $e){ $out['licence']=null; }
 ok($out);

case 'pos-holds':needLogin();Auth::requireModule('pos');
 /* V94 — POS ka Hold Bills ab ASLI khule orders se. Pehle yeh
    `ui_records` se aata tha, jahan sirf counter ke apne hold jate hain.
    Tablet asli `orders` mein likhta hai, is liye us ka bheja hua order
    counter par kahin nazar nahi aata tha. */
 ok(['rows'=>OpsService::holdBills()]);

case 'pos-hold-cancel':needLogin();Auth::requireModule('pos');$d=body();
 /* ============================================================
    Ek rukay hue bill ko KHATAM karna.

    Yeh pehle tha hi nahi. Cashier hold bill kholta, items cart se hata
    deta, aur samajhta ke bill khatam ho gaya — magar server par order
    waise ka waisa khula rehta. Hold ki list mein wo bill hamesha ke
    liye baith jata, aur dobara resume karne par saare items wapas aa
    jate. Do bill is tarah kabhi delete nahi hote the.

    Kitchen ko ja chuke items par manager ki ijazat lazmi hai — us ka
    khana ban chuka hota hai, aur bina hisaab ke gayab nahi ho sakta.
    ============================================================ */
 $id=(string)($d['id']??''); if($id==='')fail('Bill id is required');
 $p=DB::pdo();
 $q=$p->prepare("SELECT id,bill_no,order_status,
                        (SELECT COUNT(*) FROM order_items oi
                          WHERE oi.order_id=o.id AND COALESCE(oi.sent_qty,0)>0) sent
                   FROM orders o WHERE o.id=? AND o.site_id=? LIMIT 1");
 $q->execute([$id,site_id()]);
 $ord=$q->fetch();
 if(!$ord)fail('This bill was not found',404);
 if(($ord['order_status']??'')==='CLOSED')fail('This bill is already closed');
 /* V207 — doosri jagah (shop PC / cloud) ka bill yahan se cancel nahi hota. */
 $bnq=$p->prepare("SELECT bill_no FROM orders WHERE id=?");$bnq->execute([$id]);
 if(($osm=PosService::otherSideMsg((string)$bnq->fetchColumn()))!=='')fail($osm,409);

 /* V204 — jis bill ki parchi (payment se pehle) print ho chuki, us ka cancel
    bhi manager se: parchi par paise liye ja sakte hain. */
 $pq=$p->prepare("SELECT COUNT(*) FROM audit_log WHERE action='PREBILL_PRINTED' AND record_id=?");$pq->execute([$id]);
 $printed=(int)$pq->fetchColumn()>0;
 if(((int)$ord['sent']>0 || $printed) && !Auth::isManager()){
   $pw=(string)($d['password']??'');
   if($pw==='')fail(((int)$ord['sent']>0?'Items have gone to the kitchen':'This bill has already been printed').' — manager approval is required',403);
   /* V203 — wahi pehra (5 ghalat = 5 minute taala). */
   $mr=PosService::managerByPassword($pw,'cancel bill');
   if(empty($mr['ok']))fail($mr['message'],403);
 }
 $reason=trim((string)($d['reason']??''));
 $p->prepare("UPDATE orders SET order_status='VOID',
                 notes=CONCAT(COALESCE(notes,''),?), closed_at=NOW(6), updated_at=NOW(6)
               WHERE id=? AND site_id=?")
   ->execute([' [cancelled'.($reason!==''?(': '.$reason):'').' · by '.substr((string)(current_user()['full_name']??'-'),0,80).']',$id,site_id()]);   /* V198 — kis ne cancel kiya, void report ke liye */
 /* V204 — pehle yahan ghalat khane (record_id) the: log mein bill ka
    pata hi nahi chalta tha. Ab bill, raqam, items aur wajah. */
 $iq=$p->prepare("SELECT GROUP_CONCAT(CONCAT(ROUND(qty,2),' x ',item_name_snapshot) SEPARATOR ', ') FROM order_items WHERE order_id=? AND status='ACTIVE'");$iq->execute([$id]);
 $gq=$p->prepare("SELECT grand_total FROM orders WHERE id=?");$gq->execute([$id]);
 Audit::log('BILL_CANCELLED','pos',['id'=>$id,'label'=>substr('Bill '.$ord['bill_no'].' Rs '.round((float)$gq->fetchColumn()).($printed?' (already printed)':'').': '.(string)$iq->fetchColumn().($reason!==''?' — '.$reason:''),0,200)]);
 \Aio\Services\PosService::cancelSlipForOrder($id);   /* V201 — kitchen ko cancel parchi */
 ok(['cancelled'=>$ord['bill_no']]);

case 'kitchen-poll':needLogin();if(!Auth::canModule('pos'))fail('Access denied.',403);
 /* V205 — kitchen parchiyan: shop PC par seedha printer, warna yeh counter chhape. */
 try{ ok(\Aio\Services\PrinterService::kitchenPoll((string)cfg('app.role')!=='cloud')); }catch(Throwable $e){ fail($e->getMessage()); }
case 'kitchen-done':needLogin();if(!Auth::canModule('pos'))fail('Access denied.',403);$d=body();
 ok(['done'=>\Aio\Services\PrinterService::kitchenDone((array)($d['ids']??[]))]);
case 'kitchen-retry':needLogin();if(!Auth::canModule('pos'))fail('Access denied.',403);
 ok(['retry'=>\Aio\Services\PrinterService::kitchenRetry()]);
case 'pos-prebill-printed':needLogin();if(!Auth::canModule('pos'))fail('Access denied.',403);$d=body();
 /* V204 — payment se pehle wali parchi print hui: record, taake baad mein
    is bill ka cancel manager se ho. */
 $id=(string)($d['id']??'');if($id==='')fail('Bill id is required');
 $q=DB::pdo()->prepare("SELECT bill_no FROM orders WHERE id=? AND site_id=? AND order_status='OPEN'");$q->execute([$id,site_id()]);
 if(($bn=$q->fetchColumn())===false)fail('Bill not found',404);
 Audit::log('PREBILL_PRINTED','pos',['id'=>$id,'label'=>'Bill '.$bn]);
 ok();
case 'pos-hold':needLogin();
 /* V204 — sirf tablet wala waiter bhi order SAVE kar sake (pehle 403 —
    is liye shops waiter ko poora POS de deti thin, aur waiter bill charge
    aur discount bhi kar sakta tha). Tablet se sirf items: discount,
    charges, tax, manzooriyan nahi. */
 if(!Auth::canModule('pos')&&!Auth::canModule('tablet'))fail('Access denied.',403);
 $d=body();
 if(!Auth::canModule('pos')) pos_items_only($d);
 /* ============================================================
    V168 — HOLD PAR BHI WAHI PEHRA JO KOT AUR BILL PAR HAI.

    `pos_bill_guard()` dekhta hai ke jis number par kaam ho raha hai
    wo bill khula bhi hai ya nahi — band ho to naya number de deta
    hai. Yeh pehra `pos-kot` aur `pos-finalize` par laga tha, magar
    `pos-hold` par rehta hi gaya.

    Us surakh se yeh hota tha: band ho chuke bill ke number par hold
    aa jaye to usi BAND bill par nayi items aur naya total likh diya
    jata. Customer 640 de kar ja chuka hota aur kitab mein 2,740
    likha ja chuka hota — payment wahi 640, aur din ka hisaab kabhi
    na milta.

    `order_id` ho (ruka hua bill dobara khola gaya ho) to guard ki
    zaroorat hi nahi — us soorat mein order apni id se pakra jata
    hai, number se nahi.
    ============================================================ */
 if(trim((string)($d['order_id']??''))==='') $d['bill_no']=pos_bill_guard($d);
 /* Bill khula rakho — kitchen ko kuch nahi jata. */
 pos_need_items($d);   /* V204 */
 pos_disc_pw($d);   /* V203 */
 try{$r=PosService::hold($d,(array)($d['items']??[]));}catch(\Aio\Services\PosConflict $e){pos_conflict($e);}catch(Throwable $e){fail($e->getMessage());}
 if(is_array($r)) $r['repriced']=PosService::$repriced;   /* V203 */
 ok($r);

case 'tablet-tables':needLogin();
 /* Tablet ka HOLD BILLS view — har dine-in table aur us par ab tak ka total. */
 ok(['tables'=>OpsService::tabletTables(),'tax'=>SettingsService::taxes()]);

case 'tablet-order':needLogin();
 ok(OpsService::tabletOrder((string)($_GET['table']??'')));

case 'transfer-list':needLogin();Auth::requireModule('transfer');
 ok(['rows'=>OpsService::transferList()]);

case 'transfer-create':needLogin();Auth::requireModule('transfer');$d=body();
 try{$r=OpsService::transferCreate((string)($d['to_site']??''),(array)($d['lines']??[]),(string)($d['notes']??''));}
 catch(Throwable $e){fail($e->getMessage());}
 ok($r+['rows'=>OpsService::transferList()]);

case 'count-list':needLogin();Auth::requireModule('count');
 ok(['rows'=>OpsService::countList()]);

case 'count-post':needLogin();Auth::requireModule('count');$d=body();
 try{$r=OpsService::countPost((string)($d['location']??''),(array)($d['lines']??[]),(string)($d['note']??''));}
 catch(Throwable $e){fail($e->getMessage());}
 ok($r+['rows'=>OpsService::countList()]);

case 'cash-book':needLogin();Auth::requireModule('accounting');
 ok(OpsService::cashBook((string)($_GET['from']??''),(string)($_GET['to']??'')));

case 'online-orders':needLogin();Auth::requireModule('online');
 ok(['rows'=>OpsService::onlineOrders()]);

case 'notification-log':needLogin();Auth::requireModule('whatsapp');
 ok(['rows'=>OpsService::notifications()]);

case 'running-orders':needLogin();Auth::requireModule('orders');
 ok(['orders'=>OpsService::runningOrders()]);

case 'void-log':needLogin();Auth::requireModule('void');
 ok(['rows'=>OpsService::voidLog((string)($_GET['from']??''),(string)($_GET['to']??''),(string)($_GET['q']??''))]);

case 'inventory-item-get':needLogin();
 try{ok(['item'=>CatalogService::inventoryItem((string)($_GET['id']??''))]);}
 catch(Throwable $e){fail($e->getMessage(),404);}

case 'inventory-item-save':needLogin();$d=body();
 /* V83 — item ab EDIT ho sakta hai. Pehle sirf create tha: naam ghalat
    ho ya reorder level, item delete kar ke dobara banana parta tha — aur
    us ke saath stock history ka rishta toot jata. */
 try{ok(CatalogService::saveInventoryItem((string)($d['id']??''),$d));}
 catch(Throwable $e){fail($e->getMessage());}

case 'food-cost-refresh':needLogin();
 try{Scope::requireManagement('recalculating food cost');}catch(Throwable $e){fail($e->getMessage(),403);}
 ok(CatalogService::refreshFoodCosts());

case 'recipe-coverage':needLogin();
 ok(['coverage'=>CatalogService::recipeCoverage()]);

case 'po-list':needLogin();Auth::requireModule('purchasing');
 ok(['rows'=>CatalogService::poList((string)($_GET['status']??''))]);

case 'po-create':needLogin();Auth::requireModule('purchasing');$d=body();
 try{ok(CatalogService::poCreate($d));}catch(Throwable $e){fail($e->getMessage());}

case 'po-pending':needLogin();Auth::requireModule('purchasing');
 ok(['rows'=>CatalogService::poPending((string)($_GET['id']??''))]);

case 'po-cancel':needLogin();Auth::requireModule('purchasing');$d=body();
 try{ok(CatalogService::poCancel((string)($d['id']??''),(string)($d['reason']??'')));}
 catch(Throwable $e){fail($e->getMessage());}

case 'reservation-tables':needLogin();
 /* Kaunse tables us waqt khali hain — booking banate waqt. */
 $when=str_replace('T',' ',(string)($_GET['when']??''));
 if(strlen($when)===16)$when.=':00';
 $mins=(int)($_GET['mins']??90)?:90;
 $p=DB::pdo();$q=$p->prepare("SELECT dt.id,dt.display_name,dt.seats,COALESCE(f.name,'') fl
   FROM dining_tables dt LEFT JOIN floors f ON f.id=dt.floor_id
   WHERE dt.site_id=? AND dt.is_active=1 AND dt.deleted_at IS NULL ORDER BY f.sort_order,dt.display_name");
 $q->execute([site_id()]);$rows=[];
 foreach($q->fetchAll() as $t){
   $free=$when===''?true:CatalogService::tableFree((string)$t['id'],$when,$mins,(string)($_GET['ignore']??''));
   $rows[]=['id'=>$t['id'],'name'=>$t['display_name'],'seats'=>(int)$t['seats'],
            'floor'=>$t['fl'],'free'=>$free];
 }
 ok(['tables'=>$rows,'when'=>$when]);

case 'reservations-upcoming':needLogin();
 ok(['by_table'=>CatalogService::upcomingByTable((int)($_GET['hours']??6))]);

case 'item-tracking':needLogin();$d=body();
 /* V78 — kis item par nazar rakhni hai. Malik har item ka hisab nahi
    chahta, sirf qeemti ya chori ke andesha wali cheezon ka. */
 try{Scope::requireManagement('changing inventory tracking');}catch(Throwable $e){fail($e->getMessage(),403);}
 $iid=(string)($d['id']??'');$on=!empty($d['tracked'])?1:0;
 if($iid==='')fail('An item is required');
 $st=DB::pdo()->prepare("UPDATE inventory_items SET is_tracked=?,updated_at=NOW(6)
                          WHERE id=? AND site_id=? AND deleted_at IS NULL");
 $st->execute([$on,$iid,site_id()]);
 if($st->rowCount()<1)fail('Item not found.');
 Audit::log('ITEM_TRACKING','inventory',['id'=>$iid,'new'=>$on?'tracked':'not tracked']);
 ok(['tracked'=>(bool)$on,'message'=>$on?'Tracking turned on for this item.':'Tracking turned off.']);

case 'tracked-inventory':needLogin();Auth::requireModule('reports');
 ok(OpsService::trackedInventory((string)($_GET['from']??''),(string)($_GET['to']??'')));

case 'report-list':
 /* RETAIL tenant ki apni reports — uska data model alag hai. */
 if(Auth::tenantIndustry()==='RETAIL'){needLogin();ok(['reports'=>RetailReportService::catalog()]);}needLogin();Auth::requireModule('reports');
 ok(['reports'=>ReportService::catalog()]);

case 'report-run':
 if(Auth::tenantIndustry()==='RETAIL'){needLogin();
   $id=preg_replace('/[^a-z_]/','',strtolower($_GET['id']??''));
   try{$r=RetailReportService::run($id,(string)($_GET['from']??''),(string)($_GET['to']??''));}
   catch(Throwable $e){fail($e->getMessage());}
   ok(['report'=>$r]);}needLogin();Auth::requireModule('reports');
 $id=preg_replace('/[^a-z_]/','',strtolower((string)($_GET['id']??'')));
 try{$r=ReportService::run($id,(string)($_GET['from']??''),(string)($_GET['to']??''));}
 catch(Throwable $e){fail($e->getMessage());}
 ok(['report'=>$r]);

case 'report-pdf':needLogin();Auth::requireModule('reports');
 /* ============================================================
    V159 — KOI BHI REPORT 80mm (3 inch) KAGHAZ PAR.

    Reports ka safha sirf A4 par chhapta tha, magar counter par A4
    ka printer hota hi nahi — wahan 80mm thermal laga hota hai. Sale
    ya closing ki report kaghaz par nikalni ho to koi rasta nahi tha.

    Wahi engine jo bill aur shift-closing chhapta hai (BillTemplate +
    Pdf::receipt) — do alag copies nahi. Retail aur restaurant dono
    ek hi `shape()` wala dhancha dete hain, is liye renderer ek hi
    kaafi hai.
    ============================================================ */
 $id=preg_replace('/[^a-z_]/','',strtolower((string)($_GET['id']??'')));
 $rf=(string)($_GET['from']??''); $rt=(string)($_GET['to']??'');
 try{
   $r = Auth::tenantIndustry()==='RETAIL'
          ? RetailReportService::run($id,$rf,$rt)
          : ReportService::run($id,$rf,$rt);
 }catch(Throwable $e){fail($e->getMessage());}
 Audit::log('REPORT_PRINT','reports',['label'=>$id]);
 $st=SettingsService::get();
 $ctx=['site'=>$st['branch_name']??'','business'=>$st['business_name']??'','address'=>$st['address']??'',
       'phone'=>$st['phone']??'','ntn'=>$st['ntn']??'','header'=>'','footer'=>'',
       'currency'=>$st['currency']??'PKR','fbr_no'=>'','fbr_pending'=>false];
 $fmt=function(string $d){ $t=strtotime($d); return $t?date('d M Y',$t):''; };
 $range=trim($fmt($rf).($rt!==''&&$rt!==$rf?(' - '.$fmt($rt)):''));
 $pdf=\Aio\Services\Pdf::receipt(BillTemplate::report($r,$ctx,$range));
 while(ob_get_level())ob_end_clean();
 header('Content-Type: application/pdf');
 header('Content-Disposition: inline; filename="'.$id.'-80mm.pdf"');
 echo $pdf; exit;

case 'report-sources':needLogin();Auth::requireModule('reports');
 ok(['sources'=>ReportService::sources()]);

case 'report-custom':needLogin();Auth::requireModule('reports');$d=body();
 try{$r=ReportService::custom((array)($d['spec']??[]),(string)($d['from']??''),(string)($d['to']??''));}
 catch(Throwable $e){fail($e->getMessage());}
 ok(['report'=>$r]);

case 'report-csv':
 if(Auth::tenantIndustry()==='RETAIL'){needLogin();
   $id=preg_replace('/[^a-z_]/','',strtolower($_GET['id']??''));
   try{$r=RetailReportService::run($id,(string)($_GET['from']??''),(string)($_GET['to']??''));}
   catch(Throwable $e){fail($e->getMessage());}
   header('Content-Type: text/csv; charset=utf-8');
   header('Content-Disposition: attachment; filename="'.$id.'_'.$r['from'].'_'.$r['to'].'.csv"');
   echo RetailReportService::csv($r); exit;}needLogin();Auth::requireModule('reports');
 $id=preg_replace('/[^a-z_]/','',strtolower((string)($_GET['id']??'')));
 try{$r=ReportService::run($id,(string)($_GET['from']??''),(string)($_GET['to']??''));}
 catch(Throwable $e){fail($e->getMessage());}
 $csv=ReportService::csv($r);
 while(ob_get_level())ob_end_clean();
 header('Content-Type: text/csv; charset=utf-8');
 header('Content-Disposition: attachment; filename="'.$id.'-'.$r['from'].'-to-'.$r['to'].'.csv"');
 header('Content-Length: '.strlen($csv));echo $csv;exit;

case 'printer-check':needLogin();$d=body();
 /* V66 — asli check. Pehle Printers page par Online/Offline ka dropdown
    tha jise user KHUD set karta tha; printer band pare hone par bhi
    "Online" likha rehta tha. */
 $p=DB::pdo();$q=$p->prepare("SELECT name,ip_address,port_no,connection_type,windows_name FROM printers WHERE id=? AND tenant_id=? AND site_id=? LIMIT 1");
 $q->execute([(string)($d['id']??''),tenant_id(),site_id()]);$pr=$q->fetch();
 if(!$pr)fail('Printer not found',404);
 if(strtoupper((string)$pr['connection_type'])==='WINDOWS'&&!$pr['ip_address'])
   ok(['ok'=>true,'status'=>'WINDOWS','message'=>'This printer uses a Windows printer name ('.($pr['windows_name']?:'not set').'). It can only be tested from the POS screen on that computer.']);
 $r=PrinterService::check((string)$pr['ip_address'],(int)$pr['port_no']);
 ok($r);

case 'printer-test':needLogin();
 if(!Auth::isManager())fail('Only an Admin or Manager can send a test print',403);
 $d=body();$r=PrinterService::testPrint((string)($d['id']??''));
 if(empty($r['ok']))fail((string)($r['message']??'Test print failed'));
 ok($r);

case 'printer-routes':needLogin();
 $p=DB::pdo();$q=$p->prepare("SELECT id,name FROM menu_categories WHERE site_id=? AND deleted_at IS NULL ORDER BY sort_order,name");
 $q->execute([site_id()]);
 $pq=$p->prepare("SELECT id,name FROM printers WHERE site_id=? AND deleted_at IS NULL AND is_active=1 ORDER BY name");
 $pq->execute([site_id()]);
 ok(['categories'=>$q->fetchAll(),'printers'=>$pq->fetchAll(),'routes'=>PrinterService::routes()]);

case 'printer-route-set':needLogin();
 if(!Auth::isManager())fail('Only an Admin or Manager can change printer routing',403);
 $d=body();$cat=(string)($d['category_id']??'');
 if($cat==='')fail('A category is required');
 ok(PrinterService::setRoute($cat,(string)($d['printer_id']??'')));

/* V214 — printer kis kaam ka (bill / pre-bill / default kitchen) + seedha print */
case 'print-settings':needLogin();
 if(!Auth::canModule('pos')&&!Auth::canModule('printers'))fail('Access denied.',403);
 $pq=DB::pdo()->prepare("SELECT id,name,connection_type,ip_address,windows_name FROM printers WHERE site_id=? AND deleted_at IS NULL AND is_active=1 ORDER BY name");
 $pq->execute([site_id()]);
 ok(['settings'=>PrinterService::printSettings(),'printers'=>$pq->fetchAll(),'direct'=>PrinterService::canDirect()]);
case 'print-settings-save':needLogin();
 if(!Auth::isManager())fail('Only an Admin or Manager can change printer settings',403);
 try{ ok(['settings'=>PrinterService::savePrintSettings(body())]); }catch(Throwable $e){ fail($e->getMessage()); }
case 'print-test-role':needLogin();
 if(!Auth::isManager())fail('Only an Admin or Manager can print a test',403);
 $role=strtoupper((string)(body()['role']??'BILL'));
 if($role==='KITCHEN'){ $pr=PrinterService::printerFor('KITCHEN'); if(!$pr)fail('No default kitchen printer set');
   if(!PrinterService::canDirect())fail('Direct printing works on the shop PC (offline server)');
   [$okp,$msg]=PrinterService::deliver($pr,PrinterService::escpos([['t'=>'TEST - DEFAULT KITCHEN','a'=>'C','b'=>1,'h'=>1],['t'=>date('d-m-Y h:i A'),'a'=>'C']],(int)($pr['paper_width_mm']??80)?:80));
   ok(['printed'=>$okp,'message'=>$msg]); }
 $r=PrinterService::printLines($role==='PREBILL'?'PREBILL':'BILL',[['t'=>'TEST - '.($role==='PREBILL'?'PRE-BILL':'BILL').' PRINTER','a'=>'C','b'=>1,'h'=>1],['t'=>date('d-m-Y h:i A'),'a'=>'C'],['sep'=>1],['lr'=>['1 x Test item','100']],['sep'=>1]],1,'TEST');
 if(empty($r['direct']))fail($r['message']); ok($r);
case 'shiftmgr-report-print':needLogin();
 /* V240 — closing sheet / sale report seedha counter ke BILL printer par
    (ESC/POS, aakhir mein kagaz kat jata hai). Dekhen BillTemplate::
    shiftReportLines(). Printer na mile (cloud / set nahi / band) to jawab
    `printed:false` — POS phir pehle wali PDF kholta hai. */
 if(!Auth::canModule('shift')&&!Auth::canModule('pos'))fail('Permission denied',403);
 $d=body(); $sid=(string)($d['id']??'');
 if(!Scope::ownsShift($sid))fail('You can only print your own shift reports.',403);
 $part=strtolower(trim((string)($d['part']??'all'))); if(!in_array($part,['sale','cash'],true))$part='all';
 $pr=PrinterService::printerFor('BILL');
 if(!$pr||!PrinterService::canDirect()){ ok(['direct'=>false,'printed'=>false,'reason'=>$pr?'CLOUD':'NO_PRINTER']); }
 try{$r=OpsService::shiftReport($sid);}catch(Throwable $e){fail($e->getMessage());}
 $st=SettingsService::get();
 $ctx=['site'=>$st['branch_name']??'','business'=>$st['business_name']??'','address'=>$st['address']??'',
       'phone'=>$st['phone']??'','ntn'=>$st['ntn']??'','header'=>'','footer'=>'',
       'currency'=>$st['currency']??'PKR','fbr_no'=>'','fbr_pending'=>false];
 $lines=BillTemplate::shiftReportLines($r,$ctx,$part,(int)($pr['paper_width_mm']??80)?:80,($d['dup']??'')==='1');
 Audit::log('CLOSING_PRINT','shift',['id'=>$sid,'part'=>$part]);
 ok(PrinterService::printLines('BILL',$lines,1,'SHIFT-'.$r['shift'].'-'.$part));

case 'print-direct':needLogin();if(!Auth::canModule('pos'))fail('Access denied.',403);
 $d=body(); $role=strtoupper((string)($d['role']??'BILL')); if(!in_array($role,['BILL','PREBILL'],true))$role='BILL';
 $lines=array_slice(array_values(array_filter((array)($d['lines']??[]),'is_array')),0,400);
 foreach($lines as &$__l){ foreach(['t','qr'] as $__k) if(isset($__l[$__k])) $__l[$__k]=mb_substr((string)$__l[$__k],0,300);
   if(isset($__l['lr'])) $__l['lr']=[mb_substr((string)($__l['lr'][0]??''),0,200),mb_substr((string)($__l['lr'][1]??''),0,40)]; } unset($__l);
 $cp=$role==='BILL'?(int)(PrinterService::printSettings()['bill_copies']??1):1;
 ok(PrinterService::printLines($role,$lines,$cp,(string)($d['ref']??'')));

case 'licence-status':
 /* Activate page ko expiry dikhani hoti hai, aur wo page tab khulta hai
    jab login mumkin hi nahi. Is liye yahan login ki shart nahi. */
 /* V65 — expiry ab software ke andar nazar aati hai. Pehle yeh sirf
    cloud ke super-admin console mein thi; restaurant ka apna software
    (aur khaas kar offline node) ko kuch pata hi nahi hota tha, aur
    customer ek din aa kar dekhta tha ke software band hai. */
 ok(['licence'=>Licence::current()]);

case 'sync-resend':$stid=syncTenant();
 /* V241 — shop PC har sync se pehle poochta hai: kya kuch dobara bhejna hai?
    (Super Admin -> Repair wrong import ke baad haan.) Dekhen ImportRepair. */
 ok(['resend'=>\Aio\Services\ImportRepair::resendFor($stid)]);

case 'sync-licence':$stid=syncTenant();
 /* Node yeh har sync par mangta hai aur locally cache karta hai, taake
    net band ho tab bhi expiry ka pata rahe. */
 ok(['licence'=>Licence::fromDb($stid)]);

case 'about':
 ok(['vendor'=>Licence::VENDOR,'build'=>trim((string)@file_get_contents(dirname(__DIR__).'/VERSION')),
     'php'=>PHP_VERSION,'role'=>(string)cfg('app.role')]);

case 'bill-templates':needLogin();ok(['templates'=>BillTemplate::options()]);

case 'fiscal-test':needLogin();
 /* User khud test kar raha hai — breaker khol do taake agla bill
    foran asli koshish kare, 60 second ka intezar na ho. */
 FiscalService::breakerReset();
 if(!Auth::isManager())fail('Admins and Managers only',403);
 $r=FiscalService::test();ok(['result'=>$r]);

case 'tax-mode-get':needLogin();
 ok(['tax'=>\Aio\Services\TaxMode::describe()]);

case 'tax-mode-save':needLogin();$d=body();
 /* Yeh setting har bill ke aankron ko badalti hai — aur FBR par wahi
    aankray jate hain. Is liye sirf Admin/Manager. */
 if(!Auth::isManager())fail('Admins and Managers only',403);
 try{ $m=\Aio\Services\TaxMode::set((string)($d['mode']??'')); }
 catch(Throwable $e){ fail($e->getMessage()); }
 ok(['tax'=>\Aio\Services\TaxMode::describe($m),
     'message'=>'Saved. New bills use this from now on; bills already closed are not changed.']);

case 'fiscal-pending':needLogin();
 ok(['pending'=>FiscalService::pending(),'available_here'=>FiscalService::availableHere()]);

case 'fiscal-retry':needLogin();
 if(!Auth::isManager())fail('Admins and Managers only',403);
 if(!FiscalService::availableHere())fail('FBR works only in the offline version',403);
 ok(FiscalService::retryPending());

case 'settings-get':needLogin();
 /* V63 — Settings page ab ASLI data dikhata hai (pehle 100% localStorage
    tha: "Urban Spoon", hardcoded NTN, aur Save par kuch hota hi nahi tha). */
 /* Tax mode bhi yahin se jata hai — POS isi call se apne rates leta hai,
    to ek hi jagah se poori tax ki tasveer mil jati hai. */
 $st=SettingsService::get();
 $st['tax_mode']=\Aio\Services\TaxMode::current();
 ok(['settings'=>$st]);

case 'settings-save':needLogin();$d=body();
 Audit::log('SETTINGS_CHANGE','settings');
 try{$r=SettingsService::save($d);}catch(Throwable $e){fail($e->getMessage());}
 ok($r+['settings'=>SettingsService::get()]);

/* V148 — tax ki SQL yahan se hata di gayi.
   Pehle teen jagah apni apni query thi (yeh do endpoints aur
   SettingsService). Padhne wali `ORDER BY created_at DESC` lagati thi,
   likhne wali nahi — aur `pos_settings` ki do row ban sakti thin. Save
   purani row par lagta, screen nayi dikhati, value kabhi na badalti.
   Ab sirf SettingsService — aur wo site_settings par likhta hai jahan
   UNIQUE (site,group,key) ki wajah se doosri row ban hi nahi sakti. */
case 'pos-settings':needLogin();
 ok(['settings'=>SettingsService::taxes()+['tax_mode'=>\Aio\Services\TaxMode::current()]]);
case 'pos-settings-save':needLogin();if(!Auth::isManager())fail('Only an Admin or Manager can change settings',403);$d=body();
 try{$val=SettingsService::saveTaxes($d);}catch(Throwable $e){fail($e->getMessage());}
 ok(['settings'=>$val+['tax_mode'=>\Aio\Services\TaxMode::current()]]);
/* ============================================================
   V221 — MENU ITEM KI TASWEER (POS, tablet, QR menu, app menu).
   JSON ab sirf link deta hai (MenuItemService::imgOut); tasweer yahan se.
   Login nahi maangta: QR menu ka customer bhi yahi link kholta hai, aur
   item id (UUID) ke bagair kuch nahi milta — tasweer koi raaz nahi.
   Link mein version hai, is liye browser saal bhar yaad rakhta hai.
   Purani bari tasweer (1MB) bhi yahan chhoti kar ke bheji jati hai.
   ============================================================ */
case 'menu-image':
 $mid=(string)($_GET['id']??'');
 if(!preg_match('/^[0-9a-f-]{36}$/i',$mid)){http_response_code(404);exit;}
 $iq=DB::pdo()->prepare("SELECT image_url FROM menu_items WHERE id=? AND deleted_at IS NULL");$iq->execute([$mid]);
 $u=(string)($iq->fetchColumn()?:'');
 if($u===''){http_response_code(404);exit;}
 if(preg_match('#^https?://#i',$u)){header('Location: '.$u,true,302);exit;}
 if(!preg_match('#^data:(image/[a-z0-9.+-]+);base64,#i',$u,$mm)){http_response_code(404);exit;}
 $u=\Aio\Services\MenuItemService::shrinkDataUri($u);
 preg_match('#^data:(image/[a-z0-9.+-]+);base64,(.*)$#is',$u,$mm);
 $bin=base64_decode($mm[2]??'',true);
 /* sirf asli tasweer — SVG / HTML is origin par script chala sakte hain */
 if($bin===false||!in_array(strtolower($mm[1]??''),['image/jpeg','image/jpg','image/png','image/webp','image/gif'],true)){http_response_code(404);exit;}
 $etag='"'.md5($bin).'"';
 header_remove('Pragma');
 header('Cache-Control: public, max-age=31536000, immutable');
 header('ETag: '.$etag);
 if(trim((string)($_SERVER['HTTP_IF_NONE_MATCH']??''))===$etag){http_response_code(304);exit;}
 header('Content-Type: '.strtolower($mm[1]));
 header('Content-Length: '.strlen($bin));
 header('X-Content-Type-Options: nosniff');
 echo $bin;exit;

case 'menu-item-image':needLogin();if(!Auth::isManager())fail('Only an Admin or Manager can change pictures',403);$d=body();$mid=(string)($d['menu_item_id']??'');$url=trim((string)($d['image_url']??''));if($mid===''||!preg_match('/^[0-9a-f-]{36}$/i',$mid))fail('Item required');if($url!==''&&strlen($url)>1500000)fail('Image too large (max ~1MB)');if($url!==''&&!preg_match('#^(https?://|data:image/(jpeg|jpg|png|webp|gif);base64,)#i',$url))fail('A valid image URL or uploaded image (JPG, PNG, WEBP, GIF) is required');if(stripos($url,'data:image/')===0)$url=\Aio\Services\MenuItemService::shrinkDataUri($url);/* V221 — bari tasweer 600px JPEG */$p=DB::pdo();$q=$p->prepare("SELECT id FROM menu_items WHERE id=? AND site_id=? AND deleted_at IS NULL");$q->execute([$mid,site_id()]);if(!$q->fetchColumn())fail('Item not found');$p->prepare("UPDATE menu_items SET image_url=?,updated_at=NOW(6) WHERE id=?")->execute([$url!==''?$url:null,$mid]);ok(['id'=>$mid,'image_url'=>$url]);
case 'pos-verify-manager':needLogin();$d=body();
 /* V203 — 5 ghalat = 5 minute taala (PosService::managerByPassword). */
 $r=PosService::managerByPassword((string)($d['password']??''),(string)($d['why']??'approval'));
 if(empty($r['ok']))fail($r['message'],!empty($r['locked'])?429:401);
 ok(['manager'=>$r['manager'],'manager_id'=>$r['id']]);
case 'bill-pdf':needLogin();
 /* V64 — layout ab BillTemplate se aata hai (Settings mein jo chuna gaya).
    Pehle yahan ek hi hardcoded shakl thi, aur Settings ki header/footer
    lines bill par aati hi nahi thin. Preview aur asli bill dono isi
    function se bante hain - do alag copies nahi. */
 $bill=preg_replace('/[^0-9A-Za-z-]/','',(string)($_GET['bill']??''));if($bill==='')fail('A bill number is required');
 $p=DB::pdo();
 $oq=$p->prepare("SELECT o.id,o.bill_no,o.service_mode,o.grand_total,o.subtotal,o.discount_amount,o.service_charge,COALESCE(o.delivery_charge,0) delivery_charge,o.tax_amount,o.closed_at,o.created_at,o.fiscal_invoice_no,o.fiscal_status,dt.display_name tbl,c.full_name cust,c.phone cphone,u.full_name cashier FROM orders o LEFT JOIN dining_tables dt ON dt.id=o.table_id LEFT JOIN customers c ON c.id=o.customer_id LEFT JOIN users u ON u.id=o.created_by_user_id WHERE o.site_id=? AND o.bill_no=? ORDER BY o.created_at DESC LIMIT 1");
 $oq->execute([site_id(),$bill]);$o=$oq->fetch();if(!$o)fail('Bill not found',404);
 $iq=$p->prepare("SELECT oi.qty,oi.unit_price,oi.line_total,COALESCE(oi.item_name_snapshot,mi.name) nm FROM order_items oi LEFT JOIN menu_items mi ON mi.id=oi.menu_item_id WHERE oi.order_id=? AND oi.status='ACTIVE'");
 $iq->execute([$o['id']]);$items=$iq->fetchAll();
 $st=SettingsService::get();
 $ctx=['site'=>$st['branch_name']??'','business'=>$st['business_name']??'','address'=>$st['address']??'',
       'phone'=>$st['phone']??'','ntn'=>$st['ntn']??'','header'=>$st['receipt_header']??'',
       'footer'=>$st['receipt_footer']??'','currency'=>$st['currency']??'PKR',
       'tax_rate'=>(float)($st['tax_cash']??0),
       'fbr_no'=>(string)($o['fiscal_invoice_no']??''),
       'fbr_pending'=>in_array((string)($o['fiscal_status']??''),['PENDING','FAILED'],true),
       /* V163 — business ka logo aur FBR ka POS id. Sirf "khaata" template
          inhen use karta hai; baqi teen template inhen dekhte hi nahi, is
          liye un par koi asar nahi. */
       'logo'=>\Aio\Services\ReceiptLogo::tenantLogo(),
       'pos_id'=>(string)(\Aio\Services\FiscalService::settings()['pos_id']??'')];
 /* V202 — Duplicate se reprint: upar "DUPLICATE COPY", aur kis ne kab
    nikala woh Audit log mein. Items aur raqam wahi. */
 /* V203 — asli bill charge ke waqt POS se chhapta hai; server ka PDF
    band bill ke liye hamesha COPY hai. Pehle seedha link (bina dup=1)
    se nikalne par na nishan tha na record. */
 $isClosed=false;
 try{$cq=$p->prepare("SELECT order_status FROM orders WHERE id=?");$cq->execute([$o['id']]);$isClosed=($cq->fetchColumn()==='CLOSED');}catch(Throwable $e){}
 if(!empty($_GET['dup']) || $isClosed){
   $ctx['header']="*** DUPLICATE COPY ***\n".(string)$ctx['header'];
   try{ \Aio\Services\Audit::log('BILL_REPRINT','pos',['id'=>$o['id'],'label'=>'Bill '.$bill]); }catch(Throwable $e){}
 }
 $tpl=(string)($_GET['template']??'')?:(string)($st['receipt_template']??'classic');
 $pdf=\Aio\Services\Pdf::receipt(BillTemplate::render($tpl,$o,$items,$ctx));
 while(ob_get_level())ob_end_clean();
 header('Content-Type: application/pdf');header('Content-Disposition: inline; filename="bill-'.$o['bill_no'].'.pdf"');header('Content-Length: '.strlen($pdf));echo $pdf;exit;

case 'bill-preview':needLogin();
 /* Settings ka Preview — asli bill wale hi function se, sirf namoona data. */
 $tpl=(string)($_GET['template']??'classic');
 $st=SettingsService::get();
 $o=['bill_no'=>'L1-0042','service_mode'=>'DINE_IN','tbl'=>'Table 5','cust'=>'Walk-in','cphone'=>'',
     'cashier'=>'Counter 1','subtotal'=>1450.0,'discount_amount'=>50.0,'service_charge'=>0.0,
     'tax_amount'=>224.0,'grand_total'=>1624.0,'closed_at'=>date('Y-m-d H:i:s'),'created_at'=>date('Y-m-d H:i:s'),
     'pay_mode'=>'Cash'];
 $rate=(float)($st['tax_cash']??16);
 $items=[['nm'=>'Chicken Karahi (Full)','qty'=>1,'unit_price'=>950,'line_total'=>950,'tax_rate'=>$rate,'tax_amount'=>round(950*$rate/100,2)],
         ['nm'=>'Garlic Naan','qty'=>4,'unit_price'=>60,'line_total'=>240,'tax_rate'=>$rate,'tax_amount'=>round(240*$rate/100,2)],
         ['nm'=>'Fresh Lime','qty'=>2,'unit_price'=>130,'line_total'=>260,'tax_rate'=>$rate,'tax_amount'=>round(260*$rate/100,2)]];
 $ctx=['site'=>$st['branch_name']??'','business'=>$st['business_name']??'','address'=>$st['address']??'',
       'phone'=>$st['phone']??'','ntn'=>$st['ntn']??'','header'=>$st['receipt_header']??'',
       'footer'=>$st['receipt_footer']??'','currency'=>$st['currency']??'PKR','tax_rate'=>$rate,
       /* Preview mein FBR ka namoona QR sirf tab jab is dukan par FBR
          waqai chalu ho — warna sahib ko lagta ke FBR on hai jabke nahi. */
       'fbr_no'=>(!empty(\Aio\Services\FiscalService::settings()['enabled'])?'1627132610211226458':''),
       'fbr_pending'=>false,
       'logo'=>\Aio\Services\ReceiptLogo::tenantLogo(),
       'pos_id'=>(string)(\Aio\Services\FiscalService::settings()['pos_id']??'')];
 $pdf=\Aio\Services\Pdf::receipt(BillTemplate::render($tpl,$o,$items,$ctx));
 while(ob_get_level())ob_end_clean();
 header('Content-Type: application/pdf');header('Content-Disposition: inline; filename="preview.pdf"');header('Content-Length: '.strlen($pdf));echo $pdf;exit;

case 'menu-image-search':needLogin();$q=trim((string)($_GET['q']??''));if($q==='')fail('A search term is required');$out=[];$src='suggested';$page=max(1,(int)($_GET['page']??1));
$gk=getenv('GOOGLE_CSE_KEY')?:'';$gx=getenv('GOOGLE_CSE_CX')?:'';
if($gk&&$gx){try{$ctx=stream_context_create(['http'=>['timeout'=>7]]);
 $raw=@file_get_contents('https://www.googleapis.com/customsearch/v1?searchType=image&num=10&start='.((($page-1)*10)+1).'&key='.rawurlencode($gk).'&cx='.rawurlencode($gx).'&q='.rawurlencode($q.' food'),false,$ctx);
 if($raw){$j=json_decode($raw,true);foreach(($j['items']??[]) as $r){if(!empty($r['link']))$out[]=['thumb'=>$r['image']['thumbnailLink']??$r['link'],'url'=>$r['link'],'title'=>$r['title']??''];}if($out)$src='google';}
}catch(Throwable $e){}}
if(!$out){try{$ctx2=stream_context_create(['http'=>['timeout'=>6,'header'=>"User-Agent: SaaSVersion-POS\r\n"]]);$raw2=@file_get_contents('https://api.openverse.org/v1/images/?q='.rawurlencode($q.' food').'&page='.$page.'&page_size=12',false,$ctx2);if($raw2){$j2=json_decode($raw2,true);foreach(($j2['results']??[]) as $r){if(!empty($r['thumbnail'])||!empty($r['url']))$out[]=['thumb'=>$r['thumbnail']??$r['url'],'url'=>$r['url']??$r['thumbnail'],'title'=>$r['title']??''];}}}catch(Throwable $e){}}
if(!$out){$kw=strtolower(preg_replace('/[^a-z0-9 ]/i','',$q));$kw=implode(',',array_slice(preg_split('/\s+/',trim($kw))?:['food'],0,3));for($i=0;$i<8;$i++){$u='https://loremflickr.com/400/300/'.rawurlencode($kw?:'food').',food?lock='.(1000+$i);$out[]=['thumb'=>$u,'url'=>$u,'title'=>$q];}}
ok(['images'=>array_slice($out,0,12),'source'=>$src]);
case 'update-check':
 /* V75 — AUTO-UPDATE.
    Pehle har chhoti tabdeeli par customer ko poora offline package
    dobara download kar ke install karna parta tha. Ab node khud pooch
    leta hai ke cloud par naya build hai ya nahi. Yeh sirf naam batata
    hai — file tab aati hai jab user "Update now" dabaye. */
 $v=trim((string)@file_get_contents(dirname(__DIR__).'/VERSION'));
 /* ============================================================
    V192 — UPDATE SIRF USI KO JIS KE LIYE HAI.
    Pehle har naya build har dukan ko "naya update" dikhata tha, chahe
    tabdeeli sirf retail mein ho. Ab node apni industry aur apna build
    bhejta hai; `RELEASES.json` dekh kar batate hain ke us ke build ke
    baad koi aisa build aaya hai ya nahi jo us ki industry ke liye ho.
    `build` waisa hi hai (purane nodes sirf wohi parhte hain);
    `for_you` naya hai. Download hamesha poora taza package hota hai,
    is liye beech ke builds khud shamil ho jate hain.
    Fehrist mein na ho to build SAB ke liye — ghalti ho to update
    dikhe, chhupe nahi.
    ============================================================ */
 $ind=strtoupper(preg_replace('/[^A-Za-z]/','',(string)($_GET['industry']??'')));
 $inst=trim((string)($_GET['installed']??''));
 $forYou=true;$why='';
 if($ind!==''&&$inst!==''){
   $vn=function($b){return preg_match('/V(\d+)/i',(string)$b,$m)?(int)$m[1]:0;};
   $rel=json_decode((string)@file_get_contents(dirname(__DIR__).'/RELEASES.json'),true);
   $list=is_array($rel['releases']??null)?$rel['releases']:[];
   $known=[];foreach($list as $r){$known[trim((string)($r['build']??''))]=array_map('strtoupper',(array)($r['for']??[]));}
   $mine=$vn($inst);$cloud=$vn($v);
   if($mine>0&&$cloud>$mine){
     $forYou=false;
     if(!isset($known[$v]))$forYou=true;            /* cloud ka build fehrist mein nahi -> sab ke liye */
     foreach($known as $b=>$for){$n=$vn($b);if($n>$mine&&$n<=$cloud&&in_array($ind,$for,true)){$forYou=true;break;}}
     if(!$forYou)$why='No update for '.strtolower($ind).' since '.$inst;
   }
 }
 ok(['build'=>$v,'build_id'=>trim((string)@file_get_contents(dirname(__DIR__).'/public/build-id.txt')),
     'for_you'=>$forYou,'why'=>$why]);

case 'update-status':
 /* ============================================================
    V165 — NAYE BUILD KI KHABAR POS KI SCREEN PAR.

    MASLA: node pehle bhi poochta tha ke naya build hai ya nahi, magar
    jawab SIRF launcher ki kaali window mein chhapta tha — aur woh bhi
    sirf start ke waqt. V164 ke baad woh window tray mein chhup jati
    hai, to paigham dekhne ka imkan aur kam ho gaya. Aur jo dukan
    hafton computer band hi nahi karti, us par check kabhi chalta hi
    nahi tha.

    Ab: `update_notice.js` har safhe par yeh poochta hai, aur naya
    build para ho to kone mein ek chhoti patti dikha deta hai.

    YEH SIRF PARHTA HAI — na internet, na download, na install. Nishani
    files pehle se maujood thin (`updates/available.txt` waghera); yahan
    sirf unhein parh kar bataya ja raha hai. Is liye page load par koi
    intezar nahi hota.

    `needLogin()` is liye ke yeh batata hai ke computer par kaun sa
    build chal raha hai — rahgeer ko batane ki koi wajah nahi. */
 needLogin();
 ok(\Aio\Services\UpdateCheck::status());

case 'offline-package':
/* ============================================================
   Do tarah se aaya ja sakta hai:

   1. BROWSER se — Admin/Manager "Download offline version" dabata hai.
   2. OFFLINE NODE se — `scripts/self_update.php --download` khud
      package maangta hai aur apna `node_token` (wahi sync token)
      bhejta hai.

   Doosra raasta pehle kaam hi nahi karta tha: endpoint sirf
   `needLogin()` maangta tha, aur script ke paas browser session hota
   hi nahi. Node ko JSON error milta tha, ZIP nahi — aur launcher
   kehta tha "the portal did not return a package". Yani AUTO-UPDATE
   ka download kabhi chala hi nahi.

   Token wahi hai jo har roz sync ke liye use hota hai, is liye koi
   naya raaz nahi banaya ja raha. */
$nodeTok=trim((string)($_GET['node_token']??''));
$p=DB::pdo();
if($nodeTok!==''){
  if(cfg('app.role')!=='cloud')fail('The offline version can only be downloaded from the online portal',403);
  $tq=$p->prepare("SELECT id,name,slug,industry_code,sync_token,COALESCE(display_name,name) dn
                     FROM tenants WHERE sync_token=? AND status<>'DELETED' LIMIT 1");
  $tq->execute([$nodeTok]);
  $t=$tq->fetch();
  if(!$t)fail('This node is not linked to any business (token not recognised)',403);
  /* Token se aaye to tenant/site isi record se tay hote hain — session ka
     koi dakhal nahi. */
  $GLOBALS['config']['app']['tenant_id']=$t['id'];
  $sSite=$p->prepare("SELECT id FROM sites WHERE tenant_id=? ORDER BY created_at LIMIT 1");
  $sSite->execute([$t['id']]);
  $GLOBALS['config']['app']['site_id']=(string)$sSite->fetchColumn();
}else{
  needLogin();
  if(cfg('app.role')!=='cloud')fail('The offline version can only be downloaded from the online portal',403);
  if(!Auth::isManager())fail('Only an Admin or Manager can download the offline version',403);
  $tq=$p->prepare("SELECT id,name,slug,industry_code,sync_token,COALESCE(display_name,name) dn FROM tenants WHERE id=? LIMIT 1");
  $tq->execute([tenant_id()]);$t=$tq->fetch();if(!$t)fail('Business not found',404);
}
if(empty($t['sync_token'])){$tok=bin2hex(random_bytes(24));$p->prepare("UPDATE tenants SET sync_token=? WHERE id=?")->execute([$tok,$t['id']]);$t['sync_token']=$tok;}
$sq=$p->prepare("SELECT name FROM sites WHERE id=?");$sq->execute([site_id()]);$siteName=$sq->fetchColumn()?:'Main Branch';
$root=dirname(__DIR__);
require_once $root.'/tools/build_offline_bundle.php';
/* Kitne offline packages pehle ban chuke: har naye ko agla node code milta hai */
$nodeSeq=0;
try{$nq=$p->prepare("SELECT COUNT(DISTINCT node_ip) FROM sync_activity WHERE tenant_id=?");$nq->execute([tenant_id()]);$nodeSeq=(int)$nq->fetchColumn();}catch(Throwable $e){}
$base=rtrim((string)cfg('app.base_url'),'/');
/* Config seal ke andar jata hai - sync token plaintext disk par NahI */
/* Owner ka login package ke andar — taake node PEHLE BOOT se wahi
   password qubool kare jo portal par chalta hai. Plaintext nahi jata,
   sirf bcrypt hash — wahi jo DB mein pehle se hai. */
$ownerRow=null;
try{
  $oq=$p->prepare("SELECT id,username,email,full_name,password_hash FROM users
                     WHERE tenant_id=? AND deleted_at IS NULL AND status='ACTIVE'
                     ORDER BY is_tenant_admin DESC, created_at ASC LIMIT 1");
  $oq->execute([tenant_id()]);
  $ownerRow=$oq->fetch(PDO::FETCH_ASSOC)?:null;
}catch(Throwable $e){}

$cfgArr=['app'=>['role'=>'local','name'=>(string)$t['dn'],'debug'=>false,'base_url'=>'http://localhost:8080',
                 'industry'=>(string)($t['industry_code']?:'RESTAURANT'),
                 /* helpers.php local mode mein yahi keys parhta hai */
                 'tenant_id'=>(string)$t['id'],'site_id'=>site_id(),'timezone'=>'Asia/Karachi',
                 /* Har offline installation ka apna bill prefix - takrao khatam */
                 'node_code'=>'L'.(string)(1+(int)$nodeSeq)],
 'db'=>['host'=>'127.0.0.1','port'=>3307,'database'=>'aio_local','username'=>'root','password'=>'','charset'=>'utf8mb4'],
 'tenant'=>['id'=>(string)$t['id'],'slug'=>(string)$t['slug'],'site_id'=>site_id(),'site_name'=>(string)$siteName],
 /* Node ka pehla login — sync se pehle bhi kaam kare. */
 'owner'=>$ownerRow?[
   'id'=>(string)$ownerRow['id'],
   'username'=>(string)$ownerRow['username'],
   'email'=>(string)$ownerRow['email'],
   'full_name'=>(string)$ownerRow['full_name'],
   'password_hash'=>(string)$ownerRow['password_hash'],
 ]:null,
 'sync'=>[
   'enabled'=>true,
   'token'=>(string)$t['sync_token'],
   /* Sync engine yehi key parhta hai - pehle sirf 'endpoint' likha jata tha
      is liye offline node hamesha "Local-only mode" mein rehta tha. */
   'cloud_api_url'=>$base.'/api.php',
   'endpoint'=>$base.'/api.php',
   'batch'=>300,
   'interval'=>30,'interval_minutes'=>2,
          'push_tables'=>[
            /* SAB kuch upar jata hai. Har table par updated_at maujood hai
               (migrate_sync_columns.php), warna sync khamoshi se skip kar
               deti thi - isi wajah se local aur live figures alag the. */
            'users','user_roles','roles','role_modules','user_form_permissions','employee_profiles',
            'orders','order_items','payments','order_payments','order_item_voids',
            'kitchen_tickets','kitchen_ticket_items','qr_orders','qr_sessions',
            'cashier_shifts','shift_cash_movements','shift_handovers','fiscal_invoices',
            'menu_categories','menu_items','menu_item_variants','menu_category_printer_routes',
            'recipes','recipe_ingredients',
            'inventory_categories','inventory_items','stock_transactions','stock_transaction_lines',
            'stock_balances','stock_adjustments','stock_movements','stock_locations','units',
            'goods_receipts','goods_receipt_items','purchase_orders','purchase_order_items',
            'customers','customer_addresses','suppliers','supplier_items',
            'expenses','expense_categories','reservations','riders','delivery_orders',
            'promotions','printers','floors','dining_tables','payment_methods',
            'paired_devices','notification_queue','devices','ui_records',
          ],
          'pull_tables'=>[
            /* TWO-WAY: jo kuch cloud par bane (ya doosre device se aaye) wo
               bhi is branch par utar aata hai. Local nayi copy ko overwrite
               nahi kiya jata (last-write-wins). Server side par yeh sirf
               isi tenant + isi branch tak mehdood hai. */
            'roles','role_modules','users','user_roles','user_form_permissions','employee_profiles',
            'menu_categories','menu_items','menu_item_variants','menu_category_printer_routes',
            'recipes','recipe_ingredients',
            'inventory_categories','inventory_items','stock_locations','units',
            'stock_transactions','stock_transaction_lines','stock_balances','stock_adjustments',
            'goods_receipts','goods_receipt_items','purchase_orders','purchase_order_items',
            'customers','customer_addresses','suppliers','supplier_items',
            'expenses','expense_categories','promotions','printers','floors','dining_tables',
            'payment_methods','reservations','riders','delivery_orders',
            'orders','order_items','payments','order_payments','order_item_voids',
            'kitchen_tickets','kitchen_ticket_items','qr_orders','qr_sessions',
            'cashier_shifts','shift_cash_movements','shift_handovers','fiscal_invoices',
            'paired_devices','devices','stock_movements','notification_queue','ui_records',
          ]]];
/* ---- FIRST-RUN SNAPSHOT ----
   Offline package ke saath is business ka apna data bhi jata hai (sealed):
   users/roles (taake wahi credentials offline chalein), menu, inventory,
   tables, customers, suppliers, recipes waghera. Warna offline version
   khali kholti thi aur sirf default admin se login hota tha. */
$snapTables=[
  ['units',null],
  ['roles','tenant'],['role_modules',null],
  ['users','tenant'],['user_roles',null],
  ['payment_methods','site'],['stock_locations','site'],
  ['printers','site'],['menu_categories','site'],['menu_category_printer_routes','site'],
  ['menu_items','site'],['menu_item_variants','site'],
  ['inventory_categories','site'],['inventory_items','site'],['stock_balances','site'],
  ['floors','site'],['dining_tables','site'],
  ['customers','tenant'],['customer_addresses',null],
  ['suppliers','tenant'],['supplier_items',null],
  ['recipes','site'],['recipe_ingredients',null],
  ['expense_categories','tenant'],
];
$snap=[];$colCache=[];
$hasCol=function(string $tb,string $c)use($p,&$colCache):bool{
  if(!isset($colCache[$tb])){$q=$p->prepare("SELECT column_name AS column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=?");$q->execute([$tb]);$colCache[$tb]=array_column($q->fetchAll(),'column_name');}
  return in_array($c,$colCache[$tb],true);
};
$tblExists=function(string $tb)use($p):bool{$q=$p->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?");$q->execute([$tb]);return (bool)$q->fetchColumn();};
foreach($snapTables as $st){
  [$tb,$scope]=$st;
  if(!$tblExists($tb))continue;
  try{
    if($scope==='site'&&$hasCol($tb,'site_id')){$q=$p->prepare("SELECT * FROM `$tb` WHERE site_id=?");$q->execute([site_id()]);}
    elseif($scope==='tenant'&&$hasCol($tb,'tenant_id')){$q=$p->prepare("SELECT * FROM `$tb` WHERE tenant_id=?");$q->execute([tenant_id()]);}
    else{$q=$p->prepare("SELECT * FROM `$tb` LIMIT 5000");$q->execute();}
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    /* child tables ko parent ids se filter karo */
    if($tb==='role_modules'&&!empty($snap['roles'])){$ids=array_column($snap['roles'],'id');$rows=array_values(array_filter($rows,fn($r)=>in_array($r['role_id']??'',$ids,true)));}
    if($tb==='user_roles'&&!empty($snap['users'])){$ids=array_column($snap['users'],'id');$rows=array_values(array_filter($rows,fn($r)=>in_array($r['user_id']??'',$ids,true)));}
    if($tb==='customer_addresses'&&!empty($snap['customers'])){$ids=array_column($snap['customers'],'id');$rows=array_values(array_filter($rows,fn($r)=>in_array($r['customer_id']??'',$ids,true)));}
    if($tb==='supplier_items'&&!empty($snap['suppliers'])){$ids=array_column($snap['suppliers'],'id');$rows=array_values(array_filter($rows,fn($r)=>in_array($r['supplier_id']??'',$ids,true)));}
    if($tb==='recipe_ingredients'&&!empty($snap['recipes'])){$ids=array_column($snap['recipes'],'id');$rows=array_values(array_filter($rows,fn($r)=>in_array($r['recipe_id']??'',$ids,true)));}
    if($tb==='menu_category_printer_routes'&&!empty($snap['menu_categories'])){$ids=array_column($snap['menu_categories'],'id');$rows=array_values(array_filter($rows,fn($r)=>in_array($r['category_id']??'',$ids,true)));}
    if($rows)$snap[$tb]=$rows;
  }catch(Throwable $e){}
}
$cfgArr['snapshot']=$snap;
$built=OfflineBundler::build($root,$cfgArr);
$tmp=tempnam(sys_get_temp_dir(),'aio');@unlink($tmp);$tmp.='.zip';
$zip=new ZipArchive();
if($zip->open($tmp,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)fail('Could not build the ZIP');
/* --- SEALED core --- */
$zip->addFromString('runtime/app.sealed',$built['blob']);
$zip->addFromString('runtime/app.key',$built['k1']);
$loaderSrc=OfflineBundler::loader('','');
/* defines ko declare(strict_types) ke BAAD daalo, warna PHP fatal */
$loaderSrc=str_replace("declare(strict_types=1);",
  "declare(strict_types=1);\ndefine('SEALED_K2','".bin2hex($built['k2'])."');\ndefine('SEALED_INTEGRITY','".bin2hex($built['integrity'])."');",
  $loaderSrc);
$loader=$loaderSrc;
$zip->addFromString('runtime/boot.php',$loader);
/* CA bundle: Windows PHP ke saath koi CA bundle nahi aata, is liye HTTPS
   (Railway) par sync fail ho jati thi. Server ka bundle sath bhej dete hain. */
foreach(['/etc/ssl/certs/ca-certificates.crt','/etc/pki/tls/certs/ca-bundle.crt'] as $caf){
  if(is_file($caf)){$zip->addFile($caf,'runtime/cacert.pem');break;}
}
/* Licence ki expiry — is business ki sab se nayi subscription se.
   Counter par yeh nazar aani chahiye, warna expiry ka pata usi din
   chalta hai jis din software band ho jata hai. */
$expiry='';
try{
  $eq=$p->prepare("SELECT expiry_date FROM tenant_subscriptions
                    WHERE tenant_id=? ORDER BY created_at DESC LIMIT 1");
  $eq->execute([tenant_id()]);
  $expiry=(string)($eq->fetchColumn()?:'');
}catch(Throwable $e){}

$zip->addFromString('runtime/app.info',json_encode([
  'name'=>(string)$t['dn'],'branch'=>$siteName,
  'industry'=>(string)($t['industry_code']?:'RESTAURANT'),
  'product'=>getenv('APP_PRODUCT')?:'SmartPOS',
  'company'=>getenv('APP_COMPANY')?:'Wabwar Software House',
  /* Pehle yahan hard-coded '1.0.0' likha tha — launcher hamesha wahi
     dikhata tha, chahe koi bhi build laga ho. Ab asli VERSION file. */
  'version'=>getenv('APP_VERSION')?:(trim((string)@file_get_contents($root.'/VERSION'))?:'1.0.0'),
  'phone'=>getenv('APP_PHONE')?:'+92 342 5095104',
  'website'=>getenv('APP_WEBSITE')?:'www.wabwar.pk',
  'email'=>getenv('APP_EMAIL')?:'info@wabwar.pk',
  'expiry'=>$expiry,
]));
/* --- entry stubs (sirf yeh readable hain) --- */
$stub=function($rel){return "<?php\nrequire_once __DIR__.'/../runtime/boot.php';\nSealedApp::boot(dirname(__DIR__));\nreturn SealedApp::run('".$rel."');\n";};
foreach(['api.php','router.php','index.php','login-submit.php','logout.php'] as $e){
  if(is_file($root.'/public/'.$e))$zip->addFromString('public/'.$e,$stub('public/'.$e));
}
/* ============================================================
   SCRIPT STUBS — yeh bug asal customer par pakra gaya.

   Launcher .bat files seedha `php scripts\self_update.php` chalati
   hain, magar sealed package mein `scripts/` folder DISK PAR HOTA HI
   NAHI (sab kuch seal ke andar hai). Nateeja:

       Could not open input file: scripts\self_update.php

   ...aur GET_UPDATE.bat us ke baad ghalti se keh deta tha "aap ke paas
   pehle se latest build hai". Yani offline node kabhi update le hi
   nahi sakta tha.

   Ab har script ka ek chhota stub disk par jata hai jo asal code seal
   ke andar se chalata hai — bilkul waise jaise public/api.php.
   `..` wala rasta yahan ek darja ooper hai (scripts/ -> root). */
$sstub=function($rel){return "<?php\nrequire_once __DIR__.'/../runtime/boot.php';\nSealedApp::boot(dirname(__DIR__));\nreturn SealedApp::run('".$rel."');\n";};
foreach(glob($root.'/scripts/*.php') as $sp){
  $zip->addFromString('scripts/'.basename($sp),$sstub('scripts/'.basename($sp)));
}
/* --- sirf browser-facing static assets disk par (UI HTML ab seal mein hai) --- */
foreach([['public/assets','public/assets']] as $pair){
  $srcDir=$root.'/'.$pair[0]; if(!is_dir($srcDir))continue;
  $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir,FilesystemIterator::SKIP_DOTS));
  foreach($it as $f){if(!$f->isFile())continue;$zip->addFile($f->getPathname(),$pair[1].'/'.ltrim(str_replace('\\','/',substr($f->getPathname(),strlen($srcDir))),'/'));}
}
foreach(glob($root.'/public/*.js') as $j)$zip->addFile($j,'public/'.basename($j));
foreach(glob($root.'/public/*.css') as $c)$zip->addFile($c,'public/'.basename($c));
if(is_file($root.'/public/assets/app.ico'))$zip->addFile($root.'/public/assets/app.ico','public/assets/app.ico');
/* VERSION disk par bhi — node ka apna build. self_update.php isay parh
   kar cloud ke build se compare karta hai; seal ke andar hone ki wajah
   se yeh khali aata tha aur launcher "installed:" khali dikhata tha. */
if(is_file($root.'/VERSION'))$zip->addFile($root.'/VERSION','VERSION');
$zip->addEmptyDir('updates');
/* --- launchers --- */
foreach(['START_OFFLINE.bat','INSTALL_OFFLINE.bat','DIAGNOSE.bat','UPDATE.bat','INSTALL_UPDATE.bat','RESET_NODE.bat','RESET_PASSWORD.bat','GET_UPDATE.bat','GET_UPDATE_FORCE.bat'] as $b){
  if(is_file($root.'/'.$b))$zip->addFile($root.'/'.$b,$b);
}
/* ============================================================
   V143 — tools\*.ps1 ab POORA folder jata hai, hard-coded list nahi.

   MASLA JO CUSTOMER NE PAKRA:
   Yahan saat file ke naam hath se likhe hue the. V142 mein ek NAYI file
   bani — `tools\native_helper.ps1` — aur usay is list mein daalna reh
   gaya. Nateeja: package mein nayi `start_offline.ps1` to chali gayi
   (jo us helper ko dot-source karti hai) magar helper khud nahi gaya.
   Customer ke PC par software khulna hi band ho gaya:

       The term 'D:\MOB\tools\native_helper.ps1' is not recognized...
       At D:\MOB\tools\start_offline.ps1:21 char:3

   Yani ek nayi file add karne ka matlab tha ke yahan bhi yaad se naam
   likhna parta — aur bhool jana sirf waqt ki baat thi. Ab glob se poora
   folder jata hai, to aage koi bhi nayi .ps1 khud ba khud shamil hogi.
   (Scripts chhoti hain; sab mila kar chand KB.)
   ============================================================ */
$psCount=0;
foreach(glob($root.'/tools/*.ps1') as $ps){
  $zip->addFile($ps,'tools/'.basename($ps)); $psCount++;
}
/* Agar koi bhi .ps1 na mile to package be-kaar hai — setup chal hi nahi
   sakta. Khamoshi se aisa zip dena customer ko ek toota hua folder dena
   hai, is liye yahin rok do. */
if($psCount===0){ $zip->close(); @unlink($tmp); fail('Offline package could not be built: tools scripts are missing on the server.',500); }
$zip->addEmptyDir('data');$zip->addEmptyDir('runtime/mariadb');$zip->addEmptyDir('storage/logs');
/* Agar server par vendor/php.zip ya vendor/mariadb.zip mojood hain to unhe
   package mein bhej do - phir customer ke PC par kuch download NahI hoga. */
$anyVendor=false;
foreach(['php.zip','mariadb.zip'] as $vf){
  if(is_file($root.'/vendor/'.$vf)){$zip->addFile($root.'/vendor/'.$vf,'vendor/'.$vf);$anyVendor=true;}
}
/* V64.1 — Visual C++ runtime DLLs.
   Kuch PCs par System32 ki VCRUNTIME140.dll purani (14.0) hoti hai aur
   PHP 8.2 (14.29+ se linked) chalta hi nahi. Yeh DLLs php.exe ke saath
   rakh dene se System32 ki purani copy be-asar ho jati hai - customer ke
   PC par kuch install nahi karna parta.
   Server par vendor/vcruntime/ mein rakh dein to har package mein khud
   chali jayengi. */
foreach(['vcruntime140.dll','vcruntime140_1.dll','msvcp140.dll'] as $vd){
  if(is_file($root.'/vendor/vcruntime/'.$vd)){$zip->addFile($root.'/vendor/vcruntime/'.$vd,'vendor/vcruntime/'.$vd);$anyVendor=true;}
}
if(is_file($root.'/vendor/vcruntime/README.txt'))$zip->addFile($root.'/vendor/vcruntime/README.txt','vendor/vcruntime/README.txt');
if(!$anyVendor)$zip->addEmptyDir('vendor');
$zip->addFromString('OFFLINE_README.txt',
 "SMARTPOS - OFFLINE VERSION\n".str_repeat('=',52)."\n\n"
 ."Business : ".$t['dn']."\nBranch   : ".$siteName."\n"
 ."Company  : Wabwar Software House\nCloud    : ".$base."\n\n"
 ."SETUP (one time)\n"
 ."  1) Extract this ZIP into any folder, for example:\n"
 ."     C:\\SmartPOS\n"
 ."  2) Double click INSTALL_OFFLINE.bat\n"
 ."     - PHP and the database are prepared inside this folder\n"
 ."     - Nothing is installed on Windows\n"
 ."  3) Start the software from the Desktop shortcut.\n\n"
 ."DAILY USE\n"
 ."  Open the Desktop shortcut. The software runs even without\n"
 ."  internet; data syncs to the cloud automatically once you are\n"
 ."  back online.\n\n"
 ."DATABASE\n"
 ."  Portable database on 127.0.0.1:3307 (this PC only).\n\n"
 ."UNINSTALL\n"
 ."  Simply delete this folder. No Windows services or registry\n"
 ."  entries are created.\n\n"
 ."TROUBLESHOOTING\n"
 ."  If the software does not open, run DIAGNOSE.bat and send the\n"
 ."  output to support.\n\n"
 ."SUPPORT\n"
 ."  Website : https://wabwar.com\n  Email   : support@wabwar.com\n");
$zip->close();
$data=file_get_contents($tmp);@unlink($tmp);
while(ob_get_level())ob_end_clean();
header('Content-Type: application/zip');
/* Unique naam: har download alag file. Windows "(1)" nahi lagata,
   is liye folder ke naam mein space/brackets kabhi nahi aate. */
$pkgName='SmartPOS_'.preg_replace('/[^A-Za-z0-9]/','',(string)$t['slug']).'_'.date('Ymd_Hi');
header('Content-Disposition: attachment; filename="'.$pkgName.'.zip"');
header('Content-Length: '.strlen($data));
echo $data;exit;
/* ============ QR TABLE ORDERING (session-based) ============ */
case 'qr-tables':needLogin();if(!Auth::isManager())fail('Admins and Managers only',403);$p=DB::pdo();$q=$p->prepare("SELECT id,display_name,table_code FROM dining_tables WHERE site_id=? AND is_active=1 ORDER BY display_name");$q->execute([site_id()]);$base=rtrim((string)cfg('app.base_url'),'/');$rows=[];foreach($q->fetchAll() as $t){$rows[]=['id'=>$t['id'],'name'=>$t['display_name'],'url'=>$base.'/qr.html?t='.rawurlencode((string)$t['id']).'&s='.rawurlencode(site_id())];}ok(['tables'=>$rows,'base'=>$base]);
case 'qr-start':$p=DB::pdo();$tid=(string)($_GET['t']??'');$sid=(string)($_GET['s']??'');if($tid===''||$sid==='')fail('Invalid QR');
 $tq=$p->prepare("SELECT dt.id,dt.display_name,dt.tenant_id,dt.site_id FROM dining_tables dt WHERE dt.id=? AND dt.site_id=? AND dt.is_active=1");$tq->execute([$tid,$sid]);$t=$tq->fetch();if(!$t)fail('Invalid QR code',404);
 $mins=(int)(getenv('QR_SESSION_MINUTES')?:90);
 $tok=bin2hex(random_bytes(20));$qid=uuid();
 $p->prepare("INSERT INTO qr_sessions(id,tenant_id,site_id,table_id,table_name,token,status,started_at,expires_at) VALUES(?,?,?,?,?,?,'ACTIVE',NOW(6),DATE_ADD(NOW(6),INTERVAL ? MINUTE))")
   ->execute([$qid,$t['tenant_id'],$t['site_id'],$t['id'],$t['display_name'],$tok,$mins]);
 $mq=$p->prepare("SELECT mi.id,mi.name,mi.base_price,".\Aio\Services\MenuItemService::imgSql('mi').",COALESCE(mc.name,'General') cat FROM menu_items mi LEFT JOIN menu_categories mc ON mc.id=mi.category_id WHERE mi.site_id=? AND mi.is_active=1 AND mi.is_online=1 AND mi.deleted_at IS NULL ORDER BY COALESCE(mc.sort_order,999),mi.name");$mq->execute([$sid]);
 $items=array_map(fn($x)=>['id'=>$x['id'],'name'=>$x['name'],'price'=>(float)$x['base_price'],'cat'=>$x['cat'],'img'=>\Aio\Services\MenuItemService::imgOut((string)$x['id'],$x['image_url'])],$mq->fetchAll());   /* V221 link, not the picture */
 $bq=$p->prepare("SELECT COALESCE(display_name,name) n,logo_url,brand_color FROM tenants WHERE id=?");$bq->execute([$t['tenant_id']]);$br=$bq->fetch()?:[];
 ok(['token'=>$tok,'table'=>$t['display_name'],'expires_min'=>$mins,'menu'=>$items,
     'brand'=>['name'=>$br['n']??'Restaurant','logo'=>$br['logo_url']??'','color'=>$br['brand_color']??'']]);
case 'qr-order':$p=DB::pdo();$d=body();$tok=(string)($d['token']??'');if($tok==='')fail('Session token required',401);
 $sq=$p->prepare("SELECT *, (expires_at > NOW(6)) AS alive FROM qr_sessions WHERE token=? LIMIT 1");$sq->execute([$tok]);$ses=$sq->fetch();
 if(!$ses)fail('Invalid session - please scan the QR code again',401);
 if($ses['status']!=='ACTIVE')fail('This session has ended - please scan the QR code again',401);
 if(!(int)$ses['alive']){$p->prepare("UPDATE qr_sessions SET status='EXPIRED' WHERE id=?")->execute([$ses['id']]);fail('Session expired - please scan the QR code on your table again',401);}
 $items=is_array($d['items']??null)?$d['items']:[];if(!$items)fail('Your cart is empty');
 $clean=[];$tot=0.0;
 foreach($items as $it){$mid=(string)($it['id']??'');$qty=(float)($it['qty']??0);if($mid===''||$qty<=0)continue;
   $mq=$p->prepare("SELECT name,base_price,item_type FROM menu_items WHERE id=? AND site_id=? AND is_active=1 AND deleted_at IS NULL");$mq->execute([$mid,$ses['site_id']]);$m=$mq->fetch();if(!$m)continue;
   /* V203 — QR: poori plate (1, 2, 3...), zyada se zyada 99; sirf weight wale item mein point. */
   if(($m['item_type']??'')!=='WEIGHTED')$qty=floor($qty); $qty=min($qty,99.0); if($qty<=0)continue;
   $clean[]=['id'=>$mid,'name'=>$m['name'],'qty'=>$qty,'price'=>(float)$m['base_price'],'note'=>(string)($it['note']??'')];
   $tot+=$qty*(float)$m['base_price'];}
 if(!$clean)fail('No valid items');
 /* V205 — ek table par 3 se zyada pending order nahi, branch par 30.
    IP ki had QR par nahi: restaurant ke WiFi par sab mehmanon ka ek hi IP. */
 public_order_guard((string)$ses['site_id'],false);
 $tq=$p->prepare("SELECT COUNT(*) FROM qr_orders WHERE site_id=? AND table_name=? AND status='PENDING'");$tq->execute([$ses['site_id'],$ses['table_name']]);
 if((int)$tq->fetchColumn()>=3) fail('This table already has 3 orders waiting — please wait for the cashier to confirm them.',429);
 $oid=uuid();
 $p->prepare("INSERT INTO qr_orders(id,tenant_id,site_id,session_id,table_name,items_json,total,status,note,created_at) VALUES(?,?,?,?,?,?,?,'PENDING',?,NOW(6))")
   ->execute([$oid,$ses['tenant_id'],$ses['site_id'],$ses['id'],$ses['table_name'],json_encode($clean,JSON_UNESCAPED_UNICODE),$tot,(string)($d['note']??'')]);
 public_order_log((string)$ses['tenant_id'],(string)$ses['site_id'],$oid,'QR '.$ses['table_name']);   /* V205 */
 ok(['order_id'=>$oid,'total'=>$tot,'status'=>'PENDING','message'=>'Your order has been sent to the cashier — please wait for confirmation']);
/* ================= CUSTOMER MOBILE APP (PWA) =================
   Yeh wahi qr_sessions / qr_orders istemal karta hai jo table-QR
   istemal karta hai — naya system nahi. Farq sirf itna: session kisi
   table se nahi juri, customer ka naam aur phone us mein rakhe jate
   hain, aur order POS ke usi "Online Orders" panel mein aata hai jahan
   se cashier confirm karta hai.
   ============================================================ */
case 'app-menu':$p=DB::pdo();
 $slug=preg_replace('/[^a-z0-9-]/','',strtolower((string)($_GET['b']??'')));
 if($slug==='')fail('Business not specified',404);
 $tq=$p->prepare("SELECT id,COALESCE(NULLIF(display_name,''),name) n,logo_url,brand_color,status
                    FROM tenants WHERE slug=? LIMIT 1");
 $tq->execute([$slug]); $t=$tq->fetch();
 if(!$t)fail('Business not found',404);
 if(($t['status']??'')==='SUSPENDED')fail('This business is not accepting orders right now',403);
 $sq=$p->prepare("SELECT id,name FROM sites WHERE tenant_id=? ORDER BY created_at LIMIT 1");
 $sq->execute([$t['id']]); $site=$sq->fetch();
 if(!$site)fail('Business not set up yet',404);
 $mq=$p->prepare("SELECT mi.id,mi.name,mi.description,mi.base_price,".\Aio\Services\MenuItemService::imgSql('mi').",
                         COALESCE(mc.name,'General') cat
                    FROM menu_items mi LEFT JOIN menu_categories mc ON mc.id=mi.category_id
                   WHERE mi.site_id=? AND mi.is_active=1 AND mi.is_online=1 AND mi.deleted_at IS NULL
                   ORDER BY COALESCE(mc.sort_order,999),mi.name");
 $mq->execute([$site['id']]);
 $items=array_map(fn($x)=>['id'=>$x['id'],'name'=>$x['name'],'desc'=>(string)($x['description']??''),
                           'price'=>(float)$x['base_price'],'cat'=>$x['cat'],'img'=>\Aio\Services\MenuItemService::imgOut((string)$x['id'],$x['image_url'])],   /* V221 */
                  $mq->fetchAll());
 ok(['business'=>['slug'=>$slug,'name'=>$t['n'],'logo'=>$t['logo_url']?:'','color'=>$t['brand_color']?:'',
                  'branch'=>$site['name']],
     'menu'=>$items,'open'=>count($items)>0]);

case 'app-order':$p=DB::pdo();$d=body();
 $slug=preg_replace('/[^a-z0-9-]/','',strtolower((string)($d['b']??'')));
 $name=trim((string)($d['name']??''));
 $phone=trim((string)($d['phone']??''));
 $mode=strtoupper(trim((string)($d['mode']??'TAKEAWAY')));
 if(!in_array($mode,['TAKEAWAY','DELIVERY'],true))$mode='TAKEAWAY';
 $addr=trim((string)($d['address']??''));
 if($slug==='')fail('Business not specified',404);
 if($name==='')fail('Please enter your name');
 if(strlen(preg_replace('/\D/','',$phone))<10)fail('Please enter a valid phone number');
 if($mode==='DELIVERY'&&$addr==='')fail('Please enter the delivery address');

 $tq=$p->prepare("SELECT id FROM tenants WHERE slug=? AND status<>'SUSPENDED' LIMIT 1");
 $tq->execute([$slug]); $tid=$tq->fetchColumn();
 if(!$tid)fail('Business not found',404);
 $sq=$p->prepare("SELECT id FROM sites WHERE tenant_id=? ORDER BY created_at LIMIT 1");
 $sq->execute([$tid]); $sid=$sq->fetchColumn();

 $items=is_array($d['items']??null)?$d['items']:[];
 if(!$items)fail('Your cart is empty');
 /* Qeematein HAMESHA server se — jo app ne bheja usay nahi maana jata,
    warna koi bhi rate badal kar order kar sakta hai. */
 $clean=[];$tot=0.0;
 foreach($items as $it){
   $mid=(string)($it['id']??''); $qty=(float)($it['qty']??0);
   if($mid===''||$qty<=0)continue;
   $mq=$p->prepare("SELECT name,base_price,item_type FROM menu_items
                      WHERE id=? AND site_id=? AND is_active=1 AND is_online=1 AND deleted_at IS NULL");
   $mq->execute([$mid,$sid]); $m=$mq->fetch(); if(!$m)continue;
   /* V205 — app: poori plate 1-99 (pehle 5000 Biryani / 0.3 plate bhi). */
   if(($m['item_type']??'')!=='WEIGHTED')$qty=floor($qty); $qty=min($qty,99.0); if($qty<=0)continue;
   $clean[]=['id'=>$mid,'name'=>$m['name'],'qty'=>$qty,'price'=>(float)$m['base_price'],
             'note'=>substr((string)($it['note']??''),0,80)];
   $tot+=$qty*(float)$m['base_price'];
 }
 if(!$clean)fail('None of those items are available right now');

 /* Ek chhota sa band: ek phone se ek minute mein 3 se zyada order nahi. */
 $rl=$p->prepare("SELECT COUNT(*) FROM qr_orders o JOIN qr_sessions s ON s.id=o.session_id
                   WHERE o.site_id=? AND s.guest_phone=? AND o.created_at>DATE_SUB(NOW(6),INTERVAL 1 MINUTE)");
 $rl->execute([$sid,$phone]);
 if((int)$rl->fetchColumn()>=3)fail('Too many orders in a minute. Please wait a moment.',429);
 public_order_guard($sid,true);   /* V205 — device (IP) aur branch ki had */

 $tok=bin2hex(random_bytes(20)); $qid=uuid();
 $p->prepare("INSERT INTO qr_sessions(id,tenant_id,site_id,table_id,table_name,token,status,started_at,expires_at,guest_name,guest_phone)
              VALUES(?,?,?,NULL,?,?,'ACTIVE',NOW(6),DATE_ADD(NOW(6),INTERVAL 2 HOUR),?,?)")
   ->execute([$qid,$tid,$sid,'App · '.$mode,$tok,$name,$phone]);

 $oid=uuid();
 $label=($mode==='DELIVERY'?'Delivery':'Takeaway').' · '.$name;
 $note=trim(($mode==='DELIVERY'?('Address: '.$addr.'. '):'').(string)($d['note']??''));
 $p->prepare("INSERT INTO qr_orders(id,tenant_id,site_id,session_id,table_name,items_json,total,status,note,created_at)
              VALUES(?,?,?,?,?,?,?,'PENDING',?,NOW(6))")
   ->execute([$oid,$tid,$sid,$qid,$label,json_encode($clean,JSON_UNESCAPED_UNICODE),$tot,substr($note,0,255)]);

 public_order_log($tid,$sid,$oid,'App '.$name);   /* V205 */
 ok(['order_id'=>$oid,'token'=>$tok,'total'=>$tot,'status'=>'PENDING',
     'message'=>'Order sent. The counter will confirm it shortly.']);

case 'app-order-status':$p=DB::pdo();
 $id=(string)($_GET['id']??''); $tok=(string)($_GET['token']??'');
 if($id===''||$tok==='')fail('Order not specified',404);
 $q=$p->prepare("SELECT o.status,o.total,o.created_at,o.handled_at,o.order_id,
                        s.guest_name, ord.order_status kitchen
                   FROM qr_orders o
                   JOIN qr_sessions s ON s.id=o.session_id
                   LEFT JOIN orders ord ON ord.id=o.order_id
                  WHERE o.id=? AND s.token=? LIMIT 1");
 $q->execute([$id,$tok]); $r=$q->fetch();
 if(!$r)fail('Order not found',404);
 /* Customer ke liye saada zubaan — andar ke status codes nahi. */
 $stage='PLACED'; $text='Sent to the counter';
 if($r['status']==='REJECTED'){ $stage='REJECTED'; $text='Sorry, the counter could not take this order'; }
 elseif($r['status']==='ACCEPTED'){
   $stage='ACCEPTED'; $text='Confirmed — being prepared';
   if(($r['kitchen']??'')==='CLOSED'){ $stage='READY'; $text='Ready — please collect at the counter'; }
 }
 ok(['stage'=>$stage,'text'=>$text,'total'=>(float)$r['total'],
     'name'=>$r['guest_name'],'at'=>substr((string)$r['created_at'],11,5)]);

case 'qr-pending':needLogin();$p=DB::pdo();
 /* Ab guest ka naam/phone bhi — app se aaye orders ke liye cashier ko
    yeh jaanna zaroori hai ke kis ko dena hai aur kahan bhejna hai. */
 $q=$p->prepare("SELECT o.id,o.table_name,o.items_json,o.total,o.note,o.created_at,
                        s.guest_name,s.guest_phone,s.table_id
                   FROM qr_orders o JOIN qr_sessions s ON s.id=o.session_id
                  WHERE o.site_id=? AND o.status='PENDING' ORDER BY o.created_at");
 $q->execute([site_id()]);$rows=[];
 foreach($q->fetchAll() as $r){
   $rows[]=['id'=>$r['id'],'table'=>$r['table_name'],
            'items'=>json_decode((string)$r['items_json'],true)?:[],
            'total'=>(float)$r['total'],'note'=>$r['note'],
            'name'=>$r['guest_name'],'phone'=>$r['guest_phone'],
            'source'=>$r['table_id']?'TABLE':'APP',
            'at'=>substr((string)$r['created_at'],11,5)];
 }
 ok(['orders'=>$rows]);
case 'qr-handle':needLogin();$d=body();$id=(string)($d['id']??'');$act=strtoupper((string)($d['action']??''));if(!in_array($act,['ACCEPTED','REJECTED'],true))fail('action required');
 $p=DB::pdo();$p->prepare("UPDATE qr_orders SET status=?,handled_at=NOW(6),handled_by=? WHERE id=? AND site_id=? AND status='PENDING'")->execute([$act,current_user()['id']??null,$id,site_id()]);ok(['status'=>$act]);
/* V200 — QR / app order seedha apne bill mein (dekho PosService::qrAccept). */
case 'qr-accept':needLogin();Auth::requireModule('pos');$d=body();
 try{Scope::requireOpenShift();}catch(Throwable $e){fail($e->getMessage(),409);}
 try{$r=PosService::qrAccept((string)($d['id']??''));}catch(Throwable $e){fail($e->getMessage());}
 ok($r);
case 'qr-session-close':needLogin();$d=body();$p=DB::pdo();$p->prepare("UPDATE qr_sessions SET status='CLOSED',closed_at=NOW(6) WHERE site_id=? AND table_name=? AND status='ACTIVE'")->execute([site_id(),(string)($d['table']??'')]);ok();
/* ============ OFFLINE LOGIN: user dropdown ============ */
/* ============================================================
   V62 — UNIVERSAL DELETE
   Pehle har page ka apna (ya koi bhi nahi) delete tha, aur client
   server ka jawab check hi nahi karta tha: user ko "removed" dikhta
   tha aur row database mein zinda rehti thi. Ab sab kuch DeleteService
   se guzarta hai aur jawab hamesha teen mein se ek hota hai:
   DELETED / BLOCKED (asli wajah ke saath) / FORCED.
   ============================================================ */
case 'entity-delete':needLogin();$d=body();
 $ent=preg_replace('/[^a-z_]/','',strtolower((string)($d['entity']??'')));
 $id=(string)($d['id']??'');
 $mode=strtolower((string)($d['mode']??'auto'));
 if(!in_array($mode,['auto','force','deactivate'],true))$mode='auto';
 if($ent===''||!DeleteService::has($ent))fail('Unknown record type: '.$ent);
 /* Force delete par manager password lazmi — ek click se permanent
    delete kabhi nahi. */
 if($mode==='force'){
   $pw=(string)($d['manager_password']??'');
   if($pw==='')fail('A manager password is required for force delete',422);
   $p=DB::pdo();$mq=$p->prepare("SELECT DISTINCT u.id,u.password_hash FROM users u LEFT JOIN user_roles ur ON ur.user_id=u.id LEFT JOIN roles r ON r.id=ur.role_id WHERE u.tenant_id=? AND u.status='ACTIVE' AND u.deleted_at IS NULL AND (u.is_tenant_admin=1 OR r.name LIKE '%Manager%' OR r.name LIKE '%Owner%' OR r.name LIKE '%Admin%')");
   $mq->execute([tenant_id()]);$okpw=false;
   $okpw=!empty(mgr_pw_ok($pw,'force delete')['ok']);   /* V204 — lock wala pehra */
   if(!$okpw)fail('Incorrect manager password',401);
 }
 /* ============================================================
    Admin / Manager ke ilawa kisi ko delete karna ho to manager ka
    password lazmi — screen par bhi maanga jata hai, magar screen ki
    shart kaafi nahi: koi seedha API par bhi call kar sakta hai.
    (Admin ke liye kuch nahi maanga jata — wo malik hai.)
    ============================================================ */
 if(!Auth::isManager() && !Auth::isAdmin()){
   $pw=(string)($d['manager_password']??'');
   if($pw==='')fail('A manager password is required to delete this',403);
   $p=DB::pdo();
   $mq=$p->prepare("SELECT DISTINCT u.password_hash FROM users u
                      LEFT JOIN user_roles ur ON ur.user_id=u.id
                      LEFT JOIN roles r ON r.id=ur.role_id
                     WHERE u.tenant_id=? AND u.status='ACTIVE' AND u.deleted_at IS NULL
                       AND (u.is_tenant_admin=1 OR r.name LIKE '%Manager%'
                            OR r.name LIKE '%Owner%' OR r.name LIKE '%Admin%')");
   $mq->execute([tenant_id()]);
   $okPw=false;
   $okPw=!empty(mgr_pw_ok($pw,'delete',403)['ok']);   /* V204 */
   if(!$okPw)fail('Incorrect manager password',403);
   /* Password sahi nikla — is ek request ke liye manager ki haisiyat. */
   DeleteService::$managerVerified = true;
 }
 try{$r=DeleteService::delete($ent,$id,$mode,(string)($d['reason']??''));}
 catch(Throwable $e){
   /* ============================================================
      Database ka foreign-key error kabhi jyun ka tyun na dikhaya jaye.

      Counter par cashier ko yeh nazar aata tha:
        "SQLSTATE[23000] ... CONSTRAINT `fk_oi_menu` FOREIGN KEY ..."
      Yeh na usay samajh aata hai, na batata hai ke ab kya kare.

      Matlab hamesha ek hi hota hai: yeh record kisi aur record se juda
      hua hai. Menu item ke liye wo purane bills hote hain — aur unhein
      todna galat hai. Sahi raasta yehi hai ke item chhupa diya jaye.
      ============================================================ */
   $msg=$e->getMessage();
   if(stripos($msg,'foreign key')!==false || stripos($msg,'23000')!==false){
     $msg='This item is attached to older records (usually bills that were '
        . 'already printed). Those cannot be broken. Use "Delete" normally — '
        . 'it hides the item from the POS and leaves old bills exactly as they are.';
   }
   fail($msg);
 }
 ok($r);

case 'entity-delete-bulk':needLogin();$d=body();
 /* ============================================================
    V166 — EK SATH KAI RECORD, ADMIN KE PASSWORD KE SATH.

    MASLA: menu saaf karne ke liye har item par alag Delete dabana
    parta tha. Akorwal ke 49 items + 17 categories = 66 dafa confirm.
    Log aise mein seedha database par jate hain — aur wahan se purane
    bill tootte hain.

    YAHAN TEEN PEHRE HAIN. Teenon jaan boojh kar:

    1. SIRF MENU. Entity ki choti si fehrist — menu item aur menu
       category. Bulk delete ek taqatwar cheez hai; usay har entity
       par khol dena (users, bills, stock) bewaqoofi hoti. Jab kisi
       aur screen par zaroorat ho, us waqt soch samajh kar barhayenge.

    2. PASSWORD HAR DAFA — ADMIN KO BHI. Akele record par admin se
       password nahi maanga jata (wo malik hai), magar yahan ek click
       se pachas record ja sakte hain. Khula POS chhorne par koi aur
       aa kar poora menu uRa de — yeh ek password us darmiyan khara
       hai.

    3. GINTI KI HADD. 500 se zyada ek request mein nahi. PHP ka waqt
       khatam ho jaye to aadha kaam hua aur user ko pata bhi nahi —
       yeh sab se buri soorat hai.

    Delete khud wahi purana `auto` (soft) delete hai — koi naya
    raasta nahi banaya gaya. Is liye purane bill bilkul salamat
    rehte hain, aur jo category items rakhti ho wo pehle ki tarah
    BLOCKED hi hoti hai.
    ============================================================ */
 $ent=preg_replace('/[^a-z_]/','',strtolower((string)($d['entity']??'')));
 if(!in_array($ent,['menu_item','menu_category'],true))
   fail('Bulk delete is not available for: '.($ent!==''?$ent:'(nothing)'));
 if(!DeleteService::has($ent))fail('Unknown record type: '.$ent);

 $ids=$d['ids']??[];
 if(!is_array($ids))fail('No records were selected');
 /* Duplicate ids ginti ko jhoota bana dete hain. */
 $ids=array_values(array_unique(array_filter(array_map(
        fn($x)=>trim((string)$x), $ids), fn($x)=>$x!=='')));
 if(!$ids)fail('No records were selected');
 if(count($ids)>500)fail('Too many at once — select 500 or fewer (you selected '.count($ids).')',422);

 /* --- password: har dafa, admin ko bhi --- */
 $pw=(string)($d['manager_password']??'');
 if($pw==='')fail('An admin or manager password is required',422);
 $p=DB::pdo();
 $mq=$p->prepare("SELECT DISTINCT u.password_hash FROM users u
                    LEFT JOIN user_roles ur ON ur.user_id=u.id
                    LEFT JOIN roles r ON r.id=ur.role_id
                   WHERE u.tenant_id=? AND u.status='ACTIVE' AND u.deleted_at IS NULL
                     AND (u.is_tenant_admin=1 OR r.name LIKE '%Manager%'
                          OR r.name LIKE '%Owner%' OR r.name LIKE '%Admin%')");
 $mq->execute([tenant_id()]);
 $okPw=false;
 $okPw=!empty(mgr_pw_ok($pw,'bulk delete',422)['ok']);   /* V204 */
 /* ============================================================
    422 — 401 NAHI. YEH FARQ MAINE TEST MEIN PAKRA.

    `db_api.js` mein likha hai: jo bhi jawab 401 ho, usay "session
    khatam" samajh kar seedha login.html par bhej do. Yani password
    mein ek harf ki ghalti par user ka POS band ho jata aur usay
    dobara login karna parta — aur jo kaam chal raha tha wo gaya.

    Password ghalat hona "aap login nahi hain" nahi hai. 422 bhejne
    se wahi paigham screen par nazar aata hai aur user apni jagah
    khara rehta hai.
    ============================================================ */
 if(!$okPw)fail('Incorrect admin or manager password',422);
 /* Password sahi — is ek request ke liye manager ki haisiyat, taake
    cashier bhi malik ke samne yeh kaam kar sake. */
 DeleteService::$managerVerified=true;

 $reason=(string)($d['reason']??'');
 $done=0;$fail=0;$rows=[];
 foreach($ids as $one){
   try{
     $r=DeleteService::delete($ent,$one,'auto',$reason);
     $okOne=(($r['result']??'')!=='BLOCKED');
     if($okOne)$done++;else $fail++;
     /* ============================================================
        WAJAH `blockers` mein hoti hai, `message` mein nahi.

        `message` sirf sarnama hai — 'Menu category "Rice" cannot be
        deleted:' — aur asal wajah ('this category has 3 item(s) -
        move or remove them first') alag array mein aati hai. Pehle
        yahan sirf `message` bheja ja raha tha, is liye user ko adhoora
        jumla milta tha jo kuch batata hi nahi. Wahi purani bimari jis
        ke liye delete_kit banaya gaya tha.
        ============================================================ */
     $why='';
     if(!$okOne){
       $bl=$r['blockers']??[];
       $why=is_array($bl)&&$bl ? implode('; ',array_map('strval',$bl))
                               : (string)($r['message']??'Could not delete');
     }
     $rows[]=['id'=>$one,'ok'=>$okOne,'name'=>(string)($r['label']??''),
              'result'=>(string)($r['result']??''),'message'=>$why];
   }catch(Throwable $e){
     /* Ek record ka girna baqi sab ko nahi girata — warna 49 mein se
        pehla hi masla poore kaam ko rok deta. */
     $fail++;
     $msg=$e->getMessage();
     if(stripos($msg,'foreign key')!==false||stripos($msg,'23000')!==false)
       $msg='Attached to older bills — those cannot be broken.';
     $rows[]=['id'=>$one,'ok'=>false,'name'=>'','result'=>'ERROR','message'=>$msg];
   }
 }
 ok(['deleted'=>$done,'failed'=>$fail,'rows'=>$rows,
     'message'=>$fail===0 ? ($done.' deleted')
                          : ($done.' deleted, '.$fail.' could not be deleted')]);

case 'entity-restore':needLogin();$d=body();
 $ent=preg_replace('/[^a-z_]/','',strtolower((string)($d['entity']??'')));
 if($ent===''||!DeleteService::has($ent))fail('Unknown record type: '.$ent);
 try{$r=DeleteService::restore($ent,(string)($d['id']??''));}
 catch(Throwable $e){fail($e->getMessage());}
 ok($r);

case 'recycle-bin':needLogin();if(!Auth::isManager())fail('Admins and Managers only',403);
 ok(['rows'=>DeleteService::recycleBin((int)($_GET['days']??30))]);

case 'delete-entities':needLogin();ok(['entities'=>DeleteService::entities()]);

/* ============================================================
   V226 — VIEW A CLOSED BILL, REFUND SOME OF ITS ITEMS.
   Same people as "Void": Admin / Manager + manager password; a bill of a
   closed account only the Owner / Admin. Cash leaves an open account.
   ============================================================ */
case 'refund-bill':needLogin();Auth::requireModule('void');
 try{ok(['bill'=>\Aio\Services\RefundService::bill((string)($_GET['id']??''))]);}catch(Throwable $e){fail($e->getMessage(),404);}

case 'refund-create':needLogin();Auth::requireModule('void');$d=body();
 if(!Auth::isManager())fail('Only an Admin or Manager can refund',403);
 $pw=(string)($d['manager_password']??'');if($pw==='')fail('Manager password is required',422);
 $mg=mgr_pw_ok($pw,'refund');
 $p=DB::pdo();
 $sq=$p->prepare("SELECT cs.status,cs.shift_no FROM orders o JOIN cashier_shifts cs ON cs.id=o.shift_id WHERE o.id=? AND o.site_id=? LIMIT 1");
 $sq->execute([(string)($d['id']??''),site_id()]);$so=$sq->fetch();
 if($so && strtoupper((string)$so['status'])==='CLOSED' && !is_owner())
   fail('This bill belongs to closed account '.$so['shift_no'].' — only the Owner / Admin can refund it.',403);
 try{
   $r=\Aio\Services\RefundService::create((string)($d['id']??''),(array)($d['lines']??[]),
       ['reason'=>$d['reason']??'','note'=>$d['note']??'','method'=>$d['method']??'CASH','restock'=>!empty($d['restock'])],$mg);
 }catch(Throwable $e){fail($e->getMessage());}
 $pr=['direct'=>false,'printed'=>false];
 if(!empty($d['print'])){try{$pr=PrinterService::printLines('BILL',$r['slip'],1,$r['refund_no']);}catch(Throwable $e){}}
 $r['print']=$pr;
 ok($r);

case 'order-void':needLogin();$d=body();
 if(!Auth::isManager())fail('Only an Admin or Manager can void a bill',403);
 $pw=(string)($d['manager_password']??'');
 if($pw==='')fail('Manager password is required',422);
 $p=DB::pdo();$mq=$p->prepare("SELECT DISTINCT u.id,u.password_hash FROM users u LEFT JOIN user_roles ur ON ur.user_id=u.id LEFT JOIN roles r ON r.id=ur.role_id WHERE u.tenant_id=? AND u.status='ACTIVE' AND u.deleted_at IS NULL AND (u.is_tenant_admin=1 OR r.name LIKE '%Manager%' OR r.name LIKE '%Owner%' OR r.name LIKE '%Admin%')");
 $mq->execute([tenant_id()]);$mid=null;
 $mid=(string)(mgr_pw_ok($pw,'void bill')['id']??'');   /* V204 */
 if(!$mid)fail('Incorrect manager password',401);
 /* V204 — jis account (shift) ka bill hai woh band ho chuka ho to void sirf
    Owner / Admin. Band account ki slip wahi rehti hai; Closing history mein
    "Void after close" alag dikhta hai. */
 $sq=$p->prepare("SELECT cs.status,cs.shift_no,o.bill_no,o.grand_total FROM orders o JOIN payments pp ON pp.order_id=o.id JOIN cashier_shifts cs ON cs.id=pp.shift_id WHERE o.id=? AND o.site_id=? LIMIT 1");
 $sq->execute([(string)($d['id']??''),site_id()]);$so=$sq->fetch();
 if($so && $so['status']==='CLOSED'){
   if(!is_owner())fail('This bill belongs to closed account '.$so['shift_no'].' — only the Owner / Admin can void it.',403);
   Audit::log('VOID_AFTER_CLOSE','pos',['id'=>(string)$d['id'],'label'=>'Bill '.$so['bill_no'].' Rs '.round((float)$so['grand_total']).' (account '.$so['shift_no'].')']);
 }
 try{$r=DeleteService::voidOrder((string)($d['id']??''),(string)($d['reason']??''),$mid);}
 catch(Throwable $e){fail($e->getMessage());}
 ok($r);

/* ---------- USER: password / status / delete ----------
   Password change ka option pehle "maujood" tha magar chhupa hua:
   edit modal ka field khali aata tha aur label "Temporary Password"
   likha tha — kisi ko andaza hi nahi tha ke yahan likhne se password
   badal jayega. Ab alag, saaf endpoint. */
case 'user-password':needLogin();Auth::requireModule('users');$d=body();
 Audit::log('USER_PASSWORD','users',['id'=>(string)($d['id']??'')]);
 $uid=(string)($d['id']??'');$np=(string)($d['password']??'');
 if($uid==='')fail('A user is required');
 if(strlen($np)<4)fail('Password must be at least 4 characters');
 $p=DB::pdo();$q=$p->prepare("SELECT id,full_name FROM users WHERE id=? AND tenant_id=? AND deleted_at IS NULL");
 $q->execute([$uid,tenant_id()]);$u=$q->fetch();
 if(!$u)fail('User not found');
 [$h,$alg]=UserService::passwordHash($np);
 /* V89 — `row_version` BHI barhao.
    Sync yehi ginti dekh kar faisla karti hai ke row nayi hai ya nahi.
    Sirf `updated_at` badalne se cloud par badla hua password branch
    computer tak pohanchta hi nahi tha — malik online password reset
    karta aur local par purana hi chalta rehta. */
 $p->prepare("UPDATE users SET password_hash=?,password_algo=?,must_change_password=?,row_version=row_version+1,updated_at=NOW(6) WHERE id=?")
   ->execute([$h,$alg,!empty($d['must_change'])?1:0,$uid]);
 ok(['message'=>'Password changed for '.$u['full_name'].'.','state'=>accessState()]);

case 'user-status':needLogin();Auth::requireModule('users');$d=body();
 Audit::log('USER_STATUS','users',['id'=>(string)($d['id']??''),'new'=>(string)($d['status']??'')]);
 $uid=(string)($d['id']??'');$st=strtoupper((string)($d['status']??''));
 if(!in_array($st,['ACTIVE','SUSPENDED'],true))fail('status must be ACTIVE or SUSPENDED');
 if($uid==='')fail('A user is required');
 if($uid===(current_user()['id']??''))fail('You cannot suspend your own account.');
 $p=DB::pdo();
 if($st==='SUSPENDED'){
   /* Aakhri zinda admin kabhi band na ho, warna business se sab bahar. */
   $c=$p->prepare("SELECT COUNT(*) FROM users WHERE tenant_id=? AND is_tenant_admin=1 AND status='ACTIVE' AND deleted_at IS NULL AND id<>?");
   $c->execute([tenant_id(),$uid]);
   $isAdm=$p->prepare("SELECT is_tenant_admin FROM users WHERE id=? AND tenant_id=?");$isAdm->execute([$uid,tenant_id()]);
   if((int)$isAdm->fetchColumn()===1&&(int)$c->fetchColumn()===0)fail('This is the last active admin and cannot be suspended.');
 }
 $st2=$p->prepare("UPDATE users SET status=?,row_version=row_version+1,updated_at=NOW(6) WHERE id=? AND tenant_id=? AND deleted_at IS NULL");
 $st2->execute([$st,$uid,tenant_id()]);
 if($st2->rowCount()<1)fail('User not found, or already in that state.');
 ok(['message'=>'User '.($st==='ACTIVE'?'activate':'suspend').' done.','state'=>accessState()]);

case 'user-delete':needLogin();Auth::requireModule('users');$d=body();
 Audit::log('USER_DELETE','users',['id'=>(string)($d['id']??'')]);
 $uid=(string)($d['id']??'');
 if($uid==='')fail('A user is required');
 if($uid===(current_user()['id']??''))fail('You cannot delete your own account.');
 $p=DB::pdo();
 $isAdm=$p->prepare("SELECT is_tenant_admin,full_name FROM users WHERE id=? AND tenant_id=? AND deleted_at IS NULL");
 $isAdm->execute([$uid,tenant_id()]);$row=$isAdm->fetch();
 if(!$row)fail('User not found');
 if((int)$row['is_tenant_admin']===1){
   $c=$p->prepare("SELECT COUNT(*) FROM users WHERE tenant_id=? AND is_tenant_admin=1 AND status='ACTIVE' AND deleted_at IS NULL AND id<>?");
   $c->execute([tenant_id(),$uid]);
   if((int)$c->fetchColumn()===0)fail('This is the last admin and cannot be deleted. Create another admin first.');
 }
 try{$r=DeleteService::delete('user',$uid,strtolower((string)($d['mode']??'auto'))==='force'?'force':'auto',(string)($d['reason']??''));}
 catch(Throwable $e){fail($e->getMessage());}
 ok($r+['state'=>accessState()]);

case 'users-list':
 /* Sirf LOCAL (offline) node par bina login ke - wahan ek hi business hota
    hai aur cashier ko naam type karne ke bajaye list se chunna hota hai.
    Cloud par yeh kabhi expose nahi hoti (business isolation). */
 /* CLOUD: sirf tab jab client-link (?b=slug) se tenant resolve ho chuka ho —
    yani sirf USI restaurant ke users. Bina slug ke koi list nahi milti. */
 if(cfg('app.role')==='cloud'){
   $lt=(string)($_SESSION['login_tenant_id']??'');
   if($lt==='')fail('The user list is not available without a business link',403);
 }
 $p=DB::pdo();$q=$p->prepare("SELECT u.id,u.username,u.email,u.full_name,u.is_tenant_admin,
     COALESCE((SELECT r.name FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id LIMIT 1),'') role_name
   FROM users u WHERE u.tenant_id=? AND u.status='ACTIVE' AND u.deleted_at IS NULL ORDER BY u.is_tenant_admin DESC,u.full_name");
 $q->execute([tenant_id()]);
 $rows=array_map(fn($x)=>['login'=>($x['username']?:$x['email']),'name'=>$x['full_name'],
   'role'=>($x['role_name']?:((int)$x['is_tenant_admin']?'Admin':'User'))],$q->fetchAll());
 ok(['users'=>$rows,'mode'=>'local']);

/* ============ DEVICE PAIRING (tablet / mobile over LAN) ============ */
case 'tablet-connect':needLogin();
 /* V68 — "Connect a tablet".
    Ek hi jawab mein: is PC ka LAN address, pairing token, aur QR ka
    matn. Waiter QR scan karta hai aur seedha order screen par pohanch
    jata hai - na IP likhni parti hai, na password. */
 if(!Auth::isManager())fail('Only an Admin or Manager can connect a tablet',403);
 if((string)cfg('app.role')==='cloud')
   fail('Tablets connect to the POS computer on your local network, not to the online portal. Open this on the branch computer.',400);

 /* LAN address: launcher ne likha hua, warna khud maloom karo */
 $url='';
 $f=dirname(__DIR__).'/storage/logs/lan_url.txt';
 if(is_file($f))$url=trim((string)@file_get_contents($f));
 if($url===''){
   $ip='';
   $host=gethostname();
   if($host){$ips=@gethostbynamel($host)?:[];
     foreach($ips as $x){if(!preg_match('/^(127\.|169\.254\.)/',$x)){$ip=$x;break;}}}
   if($ip==='')$ip=(string)($_SERVER['SERVER_ADDR']??'');
   $port=(int)($_SERVER['SERVER_PORT']??8080)?:8080;
   $url=$ip?('http://'.$ip.':'.$port):'';
 }
 if($url==='')fail('Could not work out this computer\'s network address. Check that WiFi or LAN is connected.');

 $d=body();$role=strtoupper((string)($d['role']??'WAITER'));
 if(!in_array($role,['WAITER','CASHIER','KDS'],true))$role='WAITER';

 $p=DB::pdo();$tok=bin2hex(random_bytes(16));$did=uuid();
 $mins=(int)(getenv('PAIR_TOKEN_MINUTES')?:15);
 $p->prepare("INSERT INTO paired_devices(id,tenant_id,site_id,device_name,device_role,pair_token,user_id,status,created_at,expires_at)
   VALUES(?,?,?,?,?,?,?,'PENDING',NOW(6),DATE_ADD(NOW(6),INTERVAL ? MINUTE))")
  ->execute([$did,tenant_id(),site_id(),(string)($d['name']??('Tablet '.date('H:i'))),$role,$tok,(current_user()['id']??null),$mins]);

 ok(['url'=>$url,'pair_url'=>$url.'/pair.html?t='.$tok,'token'=>$tok,
     'role'=>$role,'expires_minutes'=>$mins,'device_id'=>$did]);

case 'device-pair-start':needLogin();if(!Auth::isManager())fail('Admins and Managers only',403);
 $d=body();$role=strtoupper((string)($d['role']??'WAITER'));
 if(!in_array($role,['WAITER','CASHIER','KDS','MANAGER'],true))$role='WAITER';
 $p=DB::pdo();$tok=bin2hex(random_bytes(16));$did=uuid();
 $mins=(int)(getenv('PAIR_TOKEN_MINUTES')?:15);
 $p->prepare("INSERT INTO paired_devices(id,tenant_id,site_id,device_name,device_role,pair_token,user_id,status,created_at,expires_at)
   VALUES(?,?,?,?,?,?,?,'PENDING',NOW(6),DATE_ADD(NOW(6),INTERVAL ? MINUTE))")
   ->execute([$did,tenant_id(),site_id(),(string)($d['name']??'Tablet'),$role,$tok,current_user()['id']??null,$mins]);
 /* LAN addresses - tablet usi WiFi par in mein se kisi ek se connect karega */
 $port=(int)($_SERVER['SERVER_PORT']??8080);
 $ips=[];
 if(function_exists('net_get_interfaces')){
   foreach((net_get_interfaces()?:[]) as $if){
     foreach(($if['unicast']??[]) as $u){
       $a=$u['address']??'';
       if($a&&filter_var($a,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)&&$a!=='127.0.0.1'&&strpos($a,'169.254.')!==0)$ips[]=$a;
     }
   }
 }
 if(!$ips){$h=@gethostbyname(@gethostname());if($h&&filter_var($h,FILTER_VALIDATE_IP)&&$h!=='127.0.0.1')$ips[]=$h;}
 $ips=array_values(array_unique($ips));
 $urls=[];foreach($ips as $ip)$urls[]='http://'.$ip.':'.$port.'/pair.html?t='.$tok;
 if(!$urls)$urls[]=rtrim((string)cfg('app.base_url'),'/').'/pair.html?t='.$tok;
 ok(['token'=>$tok,'role'=>$role,'expires_min'=>$mins,'urls'=>$urls,'ips'=>$ips,'port'=>$port]);

case 'device-pair-claim':
 $p=DB::pdo();$tok=(string)($_GET['t']??($_POST['t']??''));
 if($tok==='')fail('Pairing code required',400);
 $q=$p->prepare("SELECT *, (expires_at > NOW(6)) alive FROM paired_devices WHERE pair_token=? LIMIT 1");
 $q->execute([$tok]);$dev=$q->fetch();
 if(!$dev)fail('Invalid pairing code - generate a new QR from the POS',401);
 if($dev['status']==='REVOKED')fail('This device has been revoked',403);
 if($dev['status']==='PENDING'&&!(int)$dev['alive'])fail('The pairing code has expired — create a new QR code on the POS',401);
 /* device ko us user ki session mil jati hai jisne QR banaya (role-limited) */
 $uq=$p->prepare("SELECT * FROM users WHERE id=? AND status='ACTIVE' AND deleted_at IS NULL");
 $uq->execute([$dev['user_id']]);$u=$uq->fetch();
 if(!$u)fail('Pairing user not found',401);
 Audit::log('LOGIN','auth',['desc'=>'Signed in']);
 $_SESSION['device_id']=$dev['id'];$_SESSION['device_role']=$dev['device_role'];
 $p->prepare("UPDATE paired_devices SET status='ACTIVE',paired_at=COALESCE(paired_at,NOW(6)),last_seen_at=NOW(6),user_agent=? WHERE id=?")
   ->execute([substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,255),$dev['id']]);
 $land=['WAITER'=>'/restaurant_order_taker_tablet.html','CASHIER'=>'/restaurant_pos.html',
        'KDS'=>'/kds.html','MANAGER'=>'/index.html'][$dev['device_role']]??'/index.html';
 ok(['device'=>$dev['device_name'],'role'=>$dev['device_role'],'redirect'=>$land]);

case 'device-list':needLogin();if(!Auth::isManager())fail('Admins and Managers only',403);
 $q=DB::pdo()->prepare("SELECT id,device_name,device_role,status,paired_at,last_seen_at FROM paired_devices WHERE site_id=? AND status<>'REVOKED' ORDER BY created_at DESC LIMIT 50");
 $q->execute([site_id()]);ok(['devices'=>$q->fetchAll()]);
case 'device-revoke':needLogin();if(!Auth::isManager())fail('Admins and Managers only',403);
 $d=body();DB::pdo()->prepare("UPDATE paired_devices SET status='REVOKED' WHERE id=? AND site_id=?")->execute([(string)($d['id']??''),site_id()]);ok();

case 'my-modules':needLogin();$u=Auth::user();ok(['modules'=>Auth::effectiveModules(),'admin'=>!empty($u['is_tenant_admin']),'manager'=>Auth::isManager(),'name'=>$u['full_name']??'']);
case 'pos-boot':needLogin();if(!Auth::canModule('pos')&&!Auth::canModule('tablet'))fail('Permission denied',403);$bu=Auth::user();$bb=PageData::posBoot();$sq=DB::pdo()->prepare("SELECT name FROM sites WHERE id=? LIMIT 1");$sq->execute([site_id()]);$bb['site']=['name'=>(string)($sq->fetchColumn()?:'Main Branch')];/* POS ka SET isi payload se banta hai — `settings-get` se nahi.
    Yehi wajah thi ke Settings mein EXCLUSIVE chunne ka POS par koi
    asar nahi hota tha: mode wahan pohanchta hi nahi tha.
    V148: rates ki SQL bhi hata di — SettingsService::taxes() hi
    ek jagah hai, warna padhne/likhne ki tarteeb alag ho jati thi. */
 $bb['settings']=SettingsService::taxes()+['tax_mode'=>\Aio\Services\TaxMode::current()];
/* POS ko FBR ki halat bhi chahiye — warna QR khamoshi se gayab rehta hai
   aur cashier ko wajah ka pata hi nahi chalta. */
$bb['fiscal']=['enabled'=>FiscalService::availableHere(),'tenant_on'=>FiscalService::enabledForTenant(),'provider'=>(string)(FiscalService::settings()['provider']??'NONE'),/* V163 — POS id bill ke footer par likhi jati hai (khaata template). */'pos_id'=>(string)(FiscalService::settings()['pos_id']??'')];$bq=DB::pdo()->prepare("SELECT name,display_name,logo_url,brand_color,brand_accent FROM tenants WHERE id=? LIMIT 1");$bq->execute([tenant_id()]);$br=$bq->fetch()?:[];
$bb['brand']=['name'=>($br['display_name']?:($br['name']??'Restaurant')),'logo'=>$br['logo_url']??'','color'=>$br['brand_color']??'','accent'=>$br['brand_accent']??''];
$bb['can']=['manage'=>Auth::isManager(),'reports'=>Auth::canModule('reports'),'offline_download'=>(cfg('app.role')==='cloud'),'modules'=>Auth::effectiveModules()];
$bb['cashier']=['name'=>$bu['full_name']??'Cashier','role'=>Auth::isManager()?(!empty($bu['is_tenant_admin'])?'Admin':'Manager'):'Cashier'];ok(['boot'=>$bb]);
case 'shift-current':needLogin();
 /* Har cashier ki apni shift: sirf isi user ki open shift return hoti hai. */
 $q=DB::pdo()->prepare("SELECT id,shift_no,business_date,opening_cash,opened_at,counter_name FROM cashier_shifts WHERE site_id=? AND cashier_user_id=? AND status='OPEN' ORDER BY opened_at DESC LIMIT 1");
 $q->execute([site_id(),current_user()['id']??'']);
 $mine=$q->fetch()?:null;
 $oq=DB::pdo()->prepare("SELECT cs.id,cs.shift_no,cs.counter_name,u.full_name cashier FROM cashier_shifts cs LEFT JOIN users u ON u.id=cs.cashier_user_id WHERE cs.site_id=? AND cs.status='OPEN'");
 $oq->execute([site_id()]);
 ok(['shift'=>$mine,'open_shifts'=>$oq->fetchAll()]);
case 'shift-open':needLogin();Auth::requireModule('pos');$d=body();$p=DB::pdo();$uid=current_user()['id']??'';
 /* 1) Isi user ki koi shift pehle se open? */
 $q=$p->prepare("SELECT shift_no FROM cashier_shifts WHERE site_id=? AND cashier_user_id=? AND status='OPEN' LIMIT 1");
 $q->execute([site_id(),$uid]);
 if($sn=$q->fetchColumn())fail('Aap ki shift '.$sn.' is already open. Close it first.');
 /* 2) Isi counter par kisi aur ki shift open? (do cashier ek counter par nahi) */
 /* Counter ab cashier se nahi poochha jata — shift user ki hai, counter
    ki nahi. Agar naam bheja gaya ho to wahi, warna pehla khali counter
    chun liya jata hai. Pehle har cashier "Counter 1" likh deta tha aur
    doosre ko "Counter 1 par kisi aur ki shift khuli hai" ka samna hota. */
 $counter=trim((string)($d['counter']??''));
 if($counter===''){
   $used=$p->prepare("SELECT counter_name FROM cashier_shifts WHERE site_id=? AND status='OPEN'");
   $used->execute([site_id()]);
   $taken=array_column($used->fetchAll(),'counter_name');
   $n=1; while(in_array('Counter '.$n,$taken,true) && $n<50) $n++;
   $counter='Counter '.$n;
 }else{
   $c=$p->prepare("SELECT cs.shift_no,u.full_name FROM cashier_shifts cs LEFT JOIN users u ON u.id=cs.cashier_user_id WHERE cs.site_id=? AND cs.status='OPEN' AND cs.counter_name=? LIMIT 1");
   $c->execute([site_id(),$counter]);
   if($row=$c->fetch())fail($counter.' par '.($row['full_name']?:'kisi user').' ki shift ('.$row['shift_no'].') is open. Close or transfer it first.');
 }
 /* 3) Pichli shift ka cash clear hua? */
 $lc=$p->prepare("SELECT id,shift_no,cash_cleared,actual_cash FROM cashier_shifts WHERE site_id=? AND cashier_user_id=? AND status='CLOSED' ORDER BY closed_at DESC LIMIT 1");
 $lc->execute([site_id(),$uid]);
 if($last=$lc->fetch()){
   if(!(int)$last['cash_cleared']){
     /* ============================================================
        Jawab mein `needs_clear` bhi — sirf matn par bharosa nahi.

        Client pehle is paighaam ke ALFAZ dhoondta tha ("cash clear
        nahi"). Jab poora software English mein hua to matn badal gaya
        aur us se juda "Clear Cash Now" ka button hamesha ke liye
        gayab ho gaya — cashier ko sirf inkar milta tha aur aage koi
        raasta nahi. Matn tarjuma hota hai; flag nahi hota.
        ============================================================ */
     http_response_code(400);
     echo json_encode(['ok'=>false,
       'needs_clear'=>true,
       'shift_id'=>$last['id'] ?? '',
       'shift_no'=>$last['shift_no'],
       'amount'=>(float)($last['actual_cash'] ?? 0),
       'message'=>'Your previous shift '.$last['shift_no'].' has not been cash-cleared yet. '
                . 'Hand the cash to the manager and clear it, then open a new shift.'],
       JSON_UNESCAPED_UNICODE);
     exit;
   }
 }
 $sid=uuid();$no='S-'.date('ymd').'-'.strtoupper(substr(str_replace('-','',$sid),0,4));
 /* V181 — screen par dikhne wala seedha number (1,2,3...). `shift_no`
    jaisa hai waisa hi rehta hai: us par UNIQUE (site_id,shift_no) lagi
    hai aur wohi sync par safar karta hai. */
 $seq=next_acct_seq($p,site_id());
 $p->prepare("INSERT INTO cashier_shifts(id,tenant_id,site_id,shift_no,shift_seq,business_date,cashier_user_id,counter_name,device_id,opened_at,opening_cash,status)
   VALUES(?,?,?,?,?,CURDATE(),?,?,?,NOW(6),?,'OPEN')")
   ->execute([$sid,tenant_id(),site_id(),$no,$seq,$uid,$counter,($_SESSION['device_id']??null),(float)($d['opening_cash']??0)]);
 ok(['id'=>$sid,'shift_no'=>$no,'shift_seq'=>$seq,'account'=>acct_show($seq,$no),'counter'=>$counter]);

case 'shift-users':needLogin();
 /* Transfer ke liye: isi branch ke wo users jinke paas POS access hai */
 $q=DB::pdo()->prepare("SELECT DISTINCT u.id,u.full_name FROM users u WHERE u.tenant_id=? AND u.status='ACTIVE' AND u.deleted_at IS NULL AND u.id<>? ORDER BY u.full_name");
 $q->execute([tenant_id(),current_user()['id']??'']);ok(['users'=>$q->fetchAll()]);

case 'shift-clear-cash':needLogin();$d=body();$p=DB::pdo();$sid=(string)($d['shift_id']??'');
 $q=$p->prepare("SELECT * FROM cashier_shifts WHERE id=? AND site_id=? AND status='CLOSED' LIMIT 1");$q->execute([$sid,site_id()]);
 $sh=$q->fetch(); if(!$sh)fail('Closed shift not found');
 if((int)$sh['cash_cleared'])ok(['already'=>true]);
 /* V204 — galle ka cash "clear" (manager ne utha liya) pehle koi bhi kar
    sakta tha, koi bhi raqam likh kar, bina password. Ab manager khud, ya
    manager password (lock wala); Audit log mein raqam. */
 $by=(string)((current_user()['name']??current_user()['full_name']??''));
 if(!Auth::isManager()){ $mr=mgr_pw_ok((string)($d['manager_password']??$d['password']??''),'clear cash',403); $by=(string)$mr['manager']; }
 Audit::log('CASH_CLEARED','shift',['id'=>$sid,'label'=>'Account '.$sh['shift_no'].' Rs '.round((float)($d['amount']??$sh['actual_cash'])).' by '.$by]);
 $amt=(float)($d['amount']??$sh['actual_cash']);
 $p->prepare("UPDATE cashier_shifts SET cash_cleared=1,cleared_amount=?,updated_at=NOW(6) WHERE id=?")->execute([$amt,$sid]);
 ok(['cleared'=>$amt,'shift_no'=>$sh['shift_no']]);

case 'shift-transfer':needLogin();Auth::requireModule('pos');$d=body();$p=DB::pdo();$uid=current_user()['id']??'';
 $toUser=(string)($d['to_user_id']??'');if($toUser==='')fail('Naya cashier select please');
 $q=$p->prepare("SELECT * FROM cashier_shifts WHERE site_id=? AND cashier_user_id=? AND status='OPEN' ORDER BY opened_at DESC LIMIT 1");
 $q->execute([site_id(),$uid]);$sh=$q->fetch(); if(!$sh)fail('You have no open shift');
 $uq=$p->prepare("SELECT id,full_name FROM users WHERE id=? AND tenant_id=? AND status='ACTIVE' AND deleted_at IS NULL");
 $uq->execute([$toUser,tenant_id()]);$nu=$uq->fetch(); if(!$nu)fail('The new cashier is not valid');
 $oc=$p->prepare("SELECT shift_no FROM cashier_shifts WHERE site_id=? AND cashier_user_id=? AND status='OPEN' LIMIT 1");
 $oc->execute([site_id(),$toUser]);
 if($x=$oc->fetchColumn())fail($nu['full_name'].' ki shift '.$x.' is already open.');
 $p->beginTransaction(); $p->prepare("SELECT id FROM sites WHERE id=? FOR UPDATE")->execute([site_id()]);   /* V205 */
 $rep=shift_report($sh,null);
 $counted=(float)($d['counted_cash']??$rep['expected_cash']);
 $handed=(float)($d['handed_cash']??$counted);
 /* purani shift close + cash cleared (handover se) */
 $p->prepare("UPDATE cashier_shifts SET closed_at=NOW(6),expected_cash=?,actual_cash=?,variance_amount=?,status='CLOSED',
    close_note=?,cash_cleared=1,cleared_amount=?,handover_to=?,updated_at=NOW(6) WHERE id=?")
   ->execute([$rep['expected_cash'],$counted,$counted-$rep['expected_cash'],
              'Handover to '.$nu['full_name'].((string)($d['note']??'')!==''?(' - '.$d['note']):''),
              $handed,$toUser,$sh['id']]);
 /* nayi shift: handed cash hi opening banti hai */
 $nid=uuid();$nno='S-'.date('ymd').'-'.strtoupper(substr(str_replace('-','',$nid),0,4));
 $nseq=next_acct_seq($p,site_id());   /* V181 — naye account ko bhi seedha number */
 $p->prepare("INSERT INTO cashier_shifts(id,tenant_id,site_id,shift_no,shift_seq,business_date,cashier_user_id,counter_name,opened_at,opening_cash,status)
   VALUES(?,?,?,?,?,CURDATE(),?,?,NOW(6),?,'OPEN')")
   ->execute([$nid,tenant_id(),site_id(),$nno,$nseq,$toUser,$sh['counter_name']?:'Counter 1',$handed]);
 /* handover record */
 $p->prepare("INSERT INTO shift_handovers(id,tenant_id,site_id,from_shift_id,to_shift_id,from_user_id,to_user_id,counter_name,
     expected_cash,counted_cash,variance_amount,handed_cash,note,created_at)
   VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(6))")
   ->execute([uuid(),tenant_id(),site_id(),$sh['id'],$nid,$uid,$toUser,$sh['counter_name']?:'Counter 1',
              $rep['expected_cash'],$counted,$counted-$rep['expected_cash'],$handed,(string)($d['note']??'')]);
 $rep['actual_cash']=$counted;$rep['variance']=$counted-$rep['expected_cash'];
 if($p->inTransaction())$p->commit();   /* V205 */
 $rep['closed_at']=date('Y-m-d H:i');$rep['handed_to']=$nu['full_name'];$rep['handed_cash']=$handed;$rep['new_shift']=acct_show($nseq,$nno);
 ok(['report'=>$rep,'new_shift_no'=>acct_show($nseq,$nno),'to'=>$nu['full_name']]);

case 'shift-handovers':needLogin();
 $q=DB::pdo()->prepare("SELECT h.*,fu.full_name from_name,tu.full_name to_name FROM shift_handovers h
   LEFT JOIN users fu ON fu.id=h.from_user_id LEFT JOIN users tu ON tu.id=h.to_user_id
   WHERE h.site_id=? ORDER BY h.created_at DESC LIMIT 50");
 $q->execute([site_id()]);ok(['handovers'=>$q->fetchAll()]);

case 'shift-preview':needLogin();Auth::requireModule('pos');$p=DB::pdo();$q=$p->prepare("SELECT id,shift_no,opening_cash,opened_at,counter_name FROM cashier_shifts WHERE site_id=? AND cashier_user_id=? AND status='OPEN' ORDER BY opened_at DESC LIMIT 1");$q->execute([site_id(),current_user()['id']??'']);$sh=$q->fetch();if(!$sh)fail('No open shift.');ok(['report'=>shift_report($sh,null)]);
case 'shift-peers':needLogin();Auth::requireModule('pos');
 /* Jin users ko shift handover ki ja sakti hai — POS chalane wale,
    apne aap ke ilawa. */
 $p=DB::pdo();$me=current_user()['id']??'';
 $q=$p->prepare("SELECT DISTINCT u.id,u.full_name,
                        (SELECT cs.shift_no FROM cashier_shifts cs
                          WHERE cs.cashier_user_id=u.id AND cs.site_id=? AND cs.status='OPEN'
                          ORDER BY cs.opened_at DESC LIMIT 1) open_shift
                   FROM users u
                   LEFT JOIN user_roles ur ON ur.user_id=u.id
                   LEFT JOIN roles r ON r.id=ur.role_id
                  WHERE u.tenant_id=? AND u.status='ACTIVE' AND u.deleted_at IS NULL
                    AND u.id<>? ORDER BY u.full_name");
 $q->execute([site_id(),tenant_id(),$me]);
 ok(['rows'=>$q->fetchAll()]);

case 'shift-handover':needLogin();Auth::requireModule('pos');$d=body();
 /* ============================================================
    SHIFT HANDOVER — ek cashier se doosre ko.

    Do bilkul alag soortein, aur farq paise ka hai:

      mode = 'pending'
        Sirf wo bills jinka paisa abhi aana hai (khule/held bills).
        Bik chuke aur paid bills apni jagah rehte hain, aur unka cash
        isi cashier ke zimme rehta hai. Phir yeh apni shift band kar ke
        apna cash manager ko handover karta hai.

      mode = 'all'
        Saare bills — paise samet — agle user ke khaate mein chale jate
        hain. Yeh cashier apni closing NAHI karta; uski shift bina kisi
        raqam ke band hoti hai, aur closing wahi naya user karega jiske
        hisse mein ab yeh sab aaya hai.

    Dono soorton mein har bill par likha jata hai ke kis ne kis ko diya
    — warna kal koi nahi bata sakta ke paisa kis ke zimme tha.
    ============================================================ */
 $p=DB::pdo();$me=current_user()['id']??'';
 $to=(string)($d['to_user']??'');
 $mode=strtolower((string)($d['mode']??'pending'));
 if(!in_array($mode,['pending','all'],true))fail('Unknown handover mode');
 if($to==='')fail('Choose the user to hand over to');
 if($to===$me)fail('You cannot hand over to yourself');

 $uq=$p->prepare("SELECT id,full_name FROM users WHERE id=? AND tenant_id=? AND status='ACTIVE' AND deleted_at IS NULL");
 $uq->execute([$to,tenant_id()]);
 $tu=$uq->fetch(); if(!$tu)fail('That user was not found',404);

 $sq=$p->prepare("SELECT id,shift_no FROM cashier_shifts WHERE site_id=? AND cashier_user_id=? AND status='OPEN' ORDER BY opened_at DESC LIMIT 1");
 $sq->execute([site_id(),$me]); $mine=$sq->fetch();
 if(!$mine)fail('You have no open shift.');

 /* Target ki khuli shift — na ho to bills bina shift ke us ke naam par
    chale jate hain aur uski agli shift unhein utha legi. */
 $tq=$p->prepare("SELECT id,shift_no FROM cashier_shifts WHERE site_id=? AND cashier_user_id=? AND status='OPEN' ORDER BY opened_at DESC LIMIT 1");
 $tq->execute([site_id(),$to]); $theirs=$tq->fetch();

 $where = $mode==='pending'
   ? "o.shift_id=? AND o.order_status NOT IN ('CLOSED','VOID')"
   : "o.shift_id=?";
 $cq=$p->prepare("SELECT COUNT(*) n, COALESCE(SUM(o.grand_total),0) amt FROM orders o WHERE $where");
 $cq->execute([$mine['id']]);
 $tot=$cq->fetch();
 if((int)$tot['n']===0)fail($mode==='pending'?'There are no pending bills to hand over.':'This shift has no bills.');

 $note=' [handed to '.($tu['full_name']?:'user').' by '.((current_user()['full_name']??'')?:'cashier').' '.date('Y-m-d H:i').']';
 /* V199 — `row_version` bhi: jis screen par yeh bill pehle se khula ho,
    us ka save "Bill badal gaya" par ruk jaye (PosConflict CHANGED) —
    warna purana cashier doosre ke naam ka bill charge kar leta. */
 $upd=$p->prepare("UPDATE orders o SET o.created_by_user_id=?, o.shift_id=?,
                          o.notes=CONCAT(COALESCE(o.notes,''),?), o.row_version=o.row_version+1, o.updated_at=NOW(6)
                    WHERE $where");
 $upd->execute([$to, $theirs['id']??null, $note, $mine['id']]);

 Audit::log('SHIFT_HANDOVER','pos',['record_id'=>$mine['id'],
   'label'=>$mine['shift_no'],'mode'=>$mode,'to'=>$tu['full_name'],
   'bills'=>(int)$tot['n'],'amount'=>(float)$tot['amt']]);

 $msg = $mode==='pending'
   ? ((int)$tot['n'].' pending bill(s) moved to '.$tu['full_name'].'. Your own cash stays with you — close your shift as usual.')
   : ((int)$tot['n'].' bill(s) and '.number_format((float)$tot['amt'],2).' moved to '.$tu['full_name']
      .'. They will close with these amounts; your shift closes at zero.');

 ok(['moved'=>(int)$tot['n'],'amount'=>(float)$tot['amt'],
     'to'=>$tu['full_name'],'to_shift'=>$theirs['shift_no']??null,
     'mode'=>$mode,'message'=>$msg]);

case 'shift-close':needLogin();Auth::requireModule('pos');$d=body();$p=DB::pdo();$q=$p->prepare("SELECT id,shift_no,opening_cash,opened_at FROM cashier_shifts WHERE site_id=? AND cashier_user_id=? AND status='OPEN' ORDER BY opened_at DESC LIMIT 1");$q->execute([site_id(),current_user()['id']??'']);$sh=$q->fetch();if($sh && ($ob=pos_open_bills_msg((string)$sh['id']))!==null){http_response_code(409);echo json_encode(['ok'=>false,'code'=>'OPEN_BILLS','message'=>$ob],JSON_UNESCAPED_UNICODE);exit;}/* V200 */if(!$sh)fail('You have no open shift.');
 /* V205 — account band karna aur bill charge karna EK QATAR mein (branch
    lock — wahi jo har bill leta hai). Pehle band hote waqt chalte bill
    kisi DOOSRE cashier ke khule account mein chale jate the. */
 $p->beginTransaction(); $p->prepare("SELECT id FROM sites WHERE id=? FOR UPDATE")->execute([site_id()]);
 $__c=$p->prepare("SELECT status FROM cashier_shifts WHERE id=? FOR UPDATE");$__c->execute([$sh['id']]);
 if($__c->fetchColumn()!=='OPEN'){ $p->rollBack(); fail('This shift is already closed.'); }
 $rep=shift_report($sh,null);$actual=(float)($d['actual_cash']??$rep['expected_cash']);$clear=!empty($d['clear_cash'])?1:0;
 $p->prepare("UPDATE cashier_shifts SET closed_at=NOW(6),expected_cash=?,actual_cash=?,variance_amount=?,status='CLOSED',close_note=?,cash_cleared=?,cleared_amount=?,updated_at=NOW(6) WHERE id=?")
   ->execute([$rep['expected_cash'],$actual,$actual-$rep['expected_cash'],(string)($d['note']??''),$clear,$clear?$actual:null,$sh['id']]);
 $p->commit();   /* V205 */$rep['actual_cash']=$actual;$rep['variance']=$actual-$rep['expected_cash'];$rep['closed_at']=date('Y-m-d H:i');$rep['note']=(string)($d['note']??'');
 /* V76 — shift ka id bhi wapas, taake POS wahi 80mm closing report
    khol sake jo Shift Management page kholta hai. Pehle POS apna alag
    saada slip banata tha: na category-wise sale, na payments. */
 /* V77 — CLOSING SNAPSHOT.
    Shift band hote hi uske totals JAMA kar ke rakh diye jate hain.
    Warna purani closing report aaj chhapne par alag figure deti — kyunke
    wo har dafa dobara ginti hai aur beech mein void/refund ho chuke ho
    sakte hain. Accounts ke liye yeh na-qabil-e-qabool hai. */
 try{
   $snap=\Aio\Services\OpsService::shiftReport($sh['id']);
   $ref='CL-'.date('ymd-His');
   $p->prepare("UPDATE cashier_shifts SET snapshot_json=?, closing_ref=?,
                    gross_sales=?, net_sales=?, discount_total=?, invoice_count=?,
                    cash_sales=?, card_sales=?, expense_total=?
                  WHERE id=?")
     ->execute([json_encode($snap,JSON_UNESCAPED_UNICODE),$ref,
                (float)($snap['total']??0),(float)(($snap['total']??0)-($snap['tax']??0)),
                (float)($snap['discount']??0),(int)($snap['bills']??0),
                (float)(array_sum(array_map(fn($x)=>stripos((string)$x['method'],'cash')!==false?(float)$x['amount']:0,$snap['payments']??[]))),
                (float)(array_sum(array_map(fn($x)=>stripos((string)$x['method'],'cash')===false?(float)$x['amount']:0,$snap['payments']??[]))),
                (float)($snap['expenses']??0),$sh['id']]);
   $rep['closing_ref']=$ref;
   /* WhatsApp owner ko — closing MEHFOOZ hone ke BAAD. Nakami par
      closing phir bhi kamyab rehti hai. */
   try{\Aio\Services\WhatsApp::queueShiftClosing($sh['id'],$snap);}catch(Throwable $e){}
 }catch(Throwable $e){ /* snapshot na bane to bhi shift close rahe */ }
 Audit::log('SHIFT_CLOSE','shift',['id'=>$sh['id'],'label'=>(string)$sh['shift_no'],'new'=>'counted '.$actual]);
 /* V88 — POS ka apna shift-close raasta hai (OpsService se alag), is
    liye backup ka hook YAHAN bhi lazmi hai. Warna counter se band ki
    gayi shift ka backup banta hi nahi — aur rozana yehi raasta chalta
    hai. */
 \Aio\Services\BackupService::afterShiftClose((string)$sh['shift_no']);
 $rep['shift_id']=$sh['id'];
 ok(['report'=>$rep]);
case 'shift-last-report':needLogin();Auth::requireModule('pos');$p=DB::pdo();$q=$p->prepare("SELECT id,shift_no,opening_cash,opened_at,closed_at,expected_cash,actual_cash,variance_amount,close_note,cash_cleared,counter_name FROM cashier_shifts WHERE site_id=? AND cashier_user_id=? AND status='CLOSED' ORDER BY closed_at DESC LIMIT 1");$q->execute([site_id(),current_user()['id']??'']);$sh=$q->fetch();if(!$sh)fail('No closed shift yet.');$rep=shift_report($sh,$sh['closed_at']);$rep['actual_cash']=(float)$sh['actual_cash'];$rep['variance']=(float)$sh['variance_amount'];$rep['closed_at']=substr((string)$sh['closed_at'],0,16);$rep['note']=(string)($sh['close_note']??'');
 $rep['cash_cleared']=(int)($sh['cash_cleared']??0);$rep['shift_id']=$sh['id'];ok(['report'=>$rep]);
case 'item-debug':needLogin();if(!is_owner())fail('Access denied.',403);   /* V204 */
 /* ============================================================
    Ek item ka ASAL database haal — bina kisi tabdeeli ke.

    Delete "ok" kehta hai magar item screen par rehta hai, aur yeh
    sirf ek installation par hota hai. Andaza lagane ke bajaye yeh
    endpoint wahi dikhata hai jo DB mein waqai likha hai: deleted_at,
    is_active, is_pos, site, aur kya POS ki apni query usay uthati hai.

    Browser mein kholein:
      /api.php?action=item-debug&name=Spicy
    ============================================================ */
 $nm=trim((string)($_GET['name']??''));
 $id=trim((string)($_GET['id']??''));
 if($nm===''&&$id==='')fail('Pass name= or id=');
 $p=DB::pdo();
 if($id!==''){ $q=$p->prepare("SELECT * FROM menu_items WHERE id=?"); $q->execute([$id]); }
 else { $q=$p->prepare("SELECT * FROM menu_items WHERE name LIKE ? ORDER BY name"); $q->execute(['%'.$nm.'%']); }
 $rows=$q->fetchAll(PDO::FETCH_ASSOC);
 $out=[];
 foreach($rows as $r){
   $out[]=[
     'id'=>$r['id'],'name'=>$r['name'],
     'site_id'=>$r['site_id'],'tenant_id'=>$r['tenant_id'],
     'is_active'=>(int)($r['is_active']??0),'is_pos'=>(int)($r['is_pos']??0),
     'deleted_at'=>$r['deleted_at'],
     'updated_at'=>$r['updated_at']??null,
     'same_site'=>((string)$r['site_id']===(string)site_id()),
     /* Bilkul wahi shartein jo POS ki query lagati hai */
     'pos_would_show'=>((string)$r['site_id']===(string)site_id()
                        && (int)($r['is_active']??0)===1
                        && (int)($r['is_pos']??0)===1
                        && $r['deleted_at']===null),
   ];
 }
 /* POS ki asal query se ginti — taake dono ka farq foran nazar aaye */
 $pc=$p->prepare("SELECT COUNT(*) FROM menu_items WHERE site_id=? AND is_active=1 AND is_pos=1 AND deleted_at IS NULL");
 $pc->execute([site_id()]);
 ok(['session_site'=>site_id(),'session_tenant'=>tenant_id(),
     'role'=>(string)cfg('app.role'),'db'=>(string)cfg('db.database'),
     'pos_item_count'=>(int)$pc->fetchColumn(),
     'matches'=>$out]);

/* ============================================================
   V146 — MENU ITEMS: ek hi raasta, do screens.

   Pehle POS ka popup `pos-quick-item` se ASLI `menu_items` mein likhta
   tha, aur left menu ka "Menu & Categories" `module.js` ke generic CRUD
   se `ui_records` mein — yani menu_items ko chhoota hi nahi tha. Do
   alag menu, ek he restaurant ke. Ab dono `MenuItemService` par hain.
   ============================================================ */
/* ============================================================
   V146 — STOCK IN aur DAY CLOSING.

   Stock sirf do tarah barh sakta tha: item banate waqt opening stock,
   ya poora purchase order + GRN. "Aaj 20 Coke aa gaye" ke liye dono
   bohot lambe thay, is liye log stock daalte hi nahi thay aur
   inventory ka number kabhi sahi na hota.

   Aur din ka closing sirf CASH ka tha. Stock ka din-ka-hisaab — subah
   kitna, kitna aaya, kitna bika, kitna zaya, raat ko kitna bachna
   chahiye aur ginti mein kitna nikla — kahin tha hi nahi.
   ============================================================ */
case 'stock-in':needLogin();
 if(!Auth::canModule('inventory')&&!Auth::canModule('purchasing'))fail('Permission denied',403);
 if(!Auth::isManager())fail('Only an Admin or Manager can add stock',403);
 $d=body();
 try{ $r=\Aio\Services\StockDayService::stockIn($d); }
 catch(Throwable $e){ fail($e->getMessage(),422); }
 Audit::log('STOCK_IN','inventory',['label'=>$r['name'],'qty'=>$r['qty']]);
 ok($r);

/* V162 — STOCK ADJUST / SAB SIFAR.
   Yeh Stock In se zyada ikhtiyar wala kaam hai: ek hi baar mein poori
   inventory ka number badal sakta hai. Is liye sirf is property ka
   ADMIN — manager bhi nahi. Har adjustment asal stock transaction
   banata hai, is liye reports theek rehti hain aur offline par kiya
   gaya kaam agle sync par khud cloud tak chala jata hai. */
case 'stock-adjust':needLogin();
 if(!Auth::canModule('inventory'))fail('Permission denied',403);
 if(!Auth::isAdmin())fail('Only the admin of this property can adjust stock',403);
 $d=body();
 $items=[];
 foreach((array)($d['items']??[]) as $x){
   $id=(string)($x['id']??''); if($id==='')continue;
   $items[]=['id'=>$id,'qty'=>(float)($x['qty']??0)];
 }
 if(!$items)fail('No items to adjust',422);
 if(count($items)>2000)fail('Too many items in one adjustment',422);
 try{ $r=\Aio\Services\InventoryService::adjustTo($items,(string)($d['reason']??''),current_user()['id']??null); }
 catch(Throwable $e){ fail($e->getMessage(),422); }
 Audit::log('STOCK_ADJUST','inventory',
   ['items'=>$r['items'],'lines'=>$r['lines'],'reason'=>substr((string)($d['reason']??''),0,80)]);
 ok($r);

case 'stock-day':needLogin();Auth::requireModule('dayclose');
 ok(\Aio\Services\StockDayService::day((string)($_GET['date']??date('Y-m-d'))));

case 'stock-day-close':needLogin();Auth::requireModule('dayclose');
 if(!Auth::isManager())fail('Only an Admin or Manager can close the day',403);
 $d=body();
 try{ $r=\Aio\Services\StockDayService::close((string)($d['date']??''),
          is_array($d['counts']??null)?$d['counts']:[], (string)($d['note']??'')); }
 catch(Throwable $e){ fail($e->getMessage(),422); }
 ok($r);

case 'menu-items':needLogin();Auth::requireModule('menu');
 ok(['items'=>\Aio\Services\MenuItemService::listItems()]);

case 'menu-item-get':needLogin();Auth::requireModule('menu');
 $it=\Aio\Services\MenuItemService::getItem((string)($_GET['id']??''));
 if(!$it)fail('Item not found',404);
 ok(['item'=>$it]);

case 'menu-item-save':needLogin();
 /* Rate aur item banana/badalna hamesha management ka kaam hai — wahi
    shart jo POS ke popup par lagti hai, yahan bhi. */
 if(!Auth::canModule('menu')&&!Auth::canModule('pos'))fail('Permission denied',403);
 try{Scope::requireManagement('changing the menu');}catch(Throwable $e){fail($e->getMessage(),403);}
 if(!Auth::isManager())fail('Only an Admin or Manager can change the menu',403);
 $d=body();
 Audit::log(($d['id']??'')?'ITEM_EDIT':'ITEM_CREATE','menu',['label'=>(string)($d['name']??'')]);
 try{ $r=\Aio\Services\MenuItemService::save($d); }
 catch(Throwable $e){ fail($e->getMessage(),422); }
 ok($r);

/* Dialog ko ek hi call mein sab kuch chahiye: categories, inventory
   items, aur units. Teen alag requests POS ko sust karti thin. */
case 'menu-item-form':needLogin();
 if(!Auth::canModule('menu')&&!Auth::canModule('pos'))fail('Permission denied',403);
 $p=DB::pdo();
 $cq=$p->prepare("SELECT id,name FROM menu_categories WHERE site_id=? AND deleted_at IS NULL ORDER BY sort_order,name");
 $cq->execute([site_id()]);
 /* V149 — band (inactive) items bhi aate hain, `inactive` ke nishan ke
    saath. Pehle sirf `is_active=1` thi: jis business ne apne items band
    kar rakhe thay us ka picker BILKUL KHALI dikhta tha aur bande ko
    samajh hi nahi aata tha ke item hai kahan. */
 $iq=$p->prepare("SELECT id,name,avg_cost_per_stock_unit cost,is_active FROM inventory_items
                   WHERE site_id=? AND deleted_at IS NULL ORDER BY is_active DESC, name");
 $iq->execute([site_id()]);
 $uq=$p->query("SELECT code,name FROM units ORDER BY code");
 ok(['categories'=>$cq->fetchAll(PDO::FETCH_ASSOC),
     'inventory'=>$iq->fetchAll(PDO::FETCH_ASSOC),
     'units'=>$uq->fetchAll(PDO::FETCH_ASSOC),
     'stock_pending'=>\Aio\Services\MenuItemService::stockPending()]);

case 'menu-stock-setup':needLogin();
 /* V149 — "aik hi kaam do do baar" wali shikayat ka jawab.
    Menu ke items ka inventory ek click mein ban jata hai aur link bhi
    ho jata hai. Dobara chalana mehfooz hai; recipe wale items ko haath
    nahi lagta. */
 if(!Auth::canModule('menu'))fail('Permission denied',403);
 if(!Auth::isManager())fail('Only an Admin or Manager can set up stock',403);
 $d=body();$ids=isset($d['ids'])&&is_array($d['ids'])?$d['ids']:null;
 try{$r=\Aio\Services\MenuItemService::stockSetup($ids);}catch(Throwable $e){fail($e->getMessage());}
 Audit::log('MENU_STOCK_SETUP','menu',['desc'=>'created '.$r['created'].', linked '.$r['linked']]);
 ok($r+['pending'=>\Aio\Services\MenuItemService::stockPending()]);

case 'menu-categories':needLogin();
 /* Menu page aur POS dono ek hi fehrist par chalen — yehi wo jagah hai
    jahan se dono lete hain.
    V158 — `sort_order` bhi: Menu screen par "Category order" ka dialog
    isi se maujooda numbers parhta hai. */
 $q=DB::pdo()->prepare("SELECT id,name,sort_order FROM menu_categories
                          WHERE site_id=? AND deleted_at IS NULL
                          ORDER BY sort_order,name");
 $q->execute([site_id()]);
 ok(['rows'=>$q->fetchAll()]);

case 'menu-category-order':needLogin();
 /* V158 — category ki tarteeb. Column pehle se thi, usay badalne ka
    rasta nahi tha. Wahi ijazat jo category banane par lagti hai. */
 try{Scope::requireManagement('changing the menu order');}catch(Throwable $e){fail($e->getMessage(),403);}
 if(!Auth::isManager())fail('Only an Admin or Manager can change the menu order',403);
 $d=body();$rows=isset($d['rows'])&&is_array($d['rows'])?$d['rows']:[];
 if(!$rows)fail('Nothing to save');
 try{$r=\Aio\Services\MenuItemService::saveCategoryOrder($rows);}catch(Throwable $e){fail($e->getMessage(),422);}
 Audit::log('MENU_CATEGORY_ORDER','menu',['desc'=>'reordered '.$r['saved'].' categories']);
 ok($r);

case 'menu-category-create':needLogin();
 try{Scope::requireManagement('creating categories');}catch(Throwable $e){fail($e->getMessage(),403);}if(!Auth::isManager())fail('Only an Admin or Manager can create categories',403);$d=body();$name=trim((string)($d['name']??''));if($name==='')fail('Category name required');$p=DB::pdo();$q=$p->prepare("SELECT id FROM menu_categories WHERE site_id=? AND name=? AND deleted_at IS NULL LIMIT 1");$q->execute([site_id(),$name]);if($q->fetchColumn())fail('Category already exists');$cid=uuid();$p->prepare("INSERT INTO menu_categories(id,tenant_id,site_id,name,icon_text,sort_order,is_active) VALUES(?,?,?,?,?,99,1)")->execute([$cid,tenant_id(),site_id(),$name,(string)($d['icon']??'•')]);$st=strtolower(trim((string)($d['printer']??'')));if($st!==''){$pr=$p->prepare("SELECT id FROM printers WHERE site_id=? AND LOWER(station_code)=? AND is_active=1 LIMIT 1");$pr->execute([site_id(),$st]);if($pid=$pr->fetchColumn())$p->prepare("INSERT INTO menu_category_printer_routes(id,tenant_id,site_id,category_id,printer_id,is_primary,route_priority,print_rule,is_active) VALUES(?,?,?,?,?,1,1,'PENDING_QTY_ONLY',1)")->execute([uuid(),tenant_id(),site_id(),$cid,$pid]);}ok(['id'=>$cid,'name'=>$name]);
case 'menu-category-delete':needLogin();
 /* ============================================================
    Category delete — yeh option maujood hi nahi tha.

    Ehtiyat: jis category mein items hon usay chupchaap nahi mitaya
    jata, warna wo items POS se gayab ho jate aur koi nahi samajhta
    ke gaye kahan. Do raaste diye gaye hain:

      move=1  -> items "General" mein chale jate hain, category jati hai
      (default) -> agar items maujood hon to saaf mana kar diya jata hai,
                   ginti ke saath

    Category khud soft-delete hoti hai (deleted_at), taake purane bills
    ki reporting tooti na rahe.
    ============================================================ */
 try{Scope::requireManagement('deleting categories');}catch(Throwable $e){fail($e->getMessage(),403);}
 if(!Auth::isManager())fail('Only an Admin or Manager can delete categories',403);
 $d=body(); $id=(string)($d['id']??''); $move=(bool)($d['move']??false);
 if($id==='')fail('Category id is required');
 $p=DB::pdo();
 $q=$p->prepare("SELECT id,name FROM menu_categories WHERE id=? AND site_id=? AND deleted_at IS NULL LIMIT 1");
 $q->execute([$id,site_id()]); $cat=$q->fetch();
 if(!$cat)fail('Category not found',404);

 $c=$p->prepare("SELECT COUNT(*) FROM menu_items WHERE category_id=? AND deleted_at IS NULL");
 $c->execute([$id]); $n=(int)$c->fetchColumn();

 if($n>0 && !$move){
   fail($n.' item'.($n===1?'':'s').' are still in "'.$cat['name'].'". Move them to General first, or choose that option.',409);
 }
 if($n>0){
   $g=$p->prepare("SELECT id FROM menu_categories WHERE site_id=? AND name='General' AND deleted_at IS NULL LIMIT 1");
   $g->execute([site_id()]); $gid=$g->fetchColumn();
   if(!$gid){ $gid=uuid();
     $p->prepare("INSERT INTO menu_categories(id,tenant_id,site_id,name,icon_text,sort_order,is_active) VALUES(?,?,?,'General','•',99,1)")
       ->execute([$gid,tenant_id(),site_id()]); }
   $p->prepare("UPDATE menu_items SET category_id=?,updated_at=NOW(6) WHERE category_id=?")->execute([$gid,$id]);
 }
 $p->prepare("UPDATE menu_categories SET deleted_at=NOW(6),is_active=0,updated_at=NOW(6) WHERE id=? AND site_id=?")
   ->execute([$id,site_id()]);
 Audit::log('DELETE','menu',['record_id'=>$id,'label'=>$cat['name'],'moved'=>$n]);
 ok(['deleted'=>$cat['name'],'moved'=>$n]);

case 'menu-item-rate':needLogin();
 Audit::log('PRICE_CHANGE','menu',['id'=>(string)(body()['id']??''),'new'=>(string)(body()['price']??'')]);
 try{Scope::requireManagement('changing prices');}catch(Throwable $e){fail($e->getMessage(),403);}if(!Auth::isManager())fail('Only an Admin or Manager can change rates',403);$d=body();$rate=(float)($d['price']??0);if($rate<=0)fail('Valid rate required');$p=DB::pdo();$mid=(string)($d['menu_item_id']??'');$row=null;if($mid!==''&&preg_match('/^[0-9a-f-]{36}$/i',$mid)){$q=$p->prepare("SELECT id FROM menu_items WHERE id=? AND site_id=? AND deleted_at IS NULL");$q->execute([$mid,site_id()]);$row=$q->fetchColumn();}if(!$row&&!empty($d['name'])){$q=$p->prepare("SELECT id FROM menu_items WHERE site_id=? AND name=? AND deleted_at IS NULL LIMIT 1");$q->execute([site_id(),(string)$d['name']]);$row=$q->fetchColumn();}if(!$row)fail('Menu item not found in database');$p->prepare("UPDATE menu_items SET base_price=?,updated_at=NOW(6) WHERE id=?")->execute([$rate,$row]);ok(['id'=>$row,'price'=>$rate]);
case 'pos-table-create':needLogin();if(!Auth::canModule('pos')&&!Auth::canModule('tables'))fail('Permission denied',403);$d=body();$nm=trim((string)($d['name']??''));if($nm==='')fail('Table name required');$p=DB::pdo();$q=$p->prepare("SELECT id FROM dining_tables WHERE site_id=? AND display_name=? LIMIT 1");$q->execute([site_id(),$nm]);if($q->fetchColumn())fail('Table already exists');$f=$p->prepare("SELECT id FROM floors WHERE site_id=? AND is_active=1 ORDER BY sort_order LIMIT 1");$f->execute([site_id()]);$fid=$f->fetchColumn();if(!$fid){$fid=uuid();$p->prepare("INSERT INTO floors(id,tenant_id,site_id,name,sort_order,is_active) VALUES(?,?,?,'Main Floor',1,1)")->execute([$fid,tenant_id(),site_id()]);}$tid=uuid();$code=strtoupper(substr(preg_replace('/[^A-Za-z0-9]/','',$nm),0,10))?:('T'.substr(str_replace('-','',$tid),0,4));$p->prepare("INSERT INTO dining_tables(id,tenant_id,site_id,floor_id,table_code,display_name,seats,shape,status,is_active) VALUES(?,?,?,?,?,?,?,'SQUARE','AVAILABLE',1)")->execute([$tid,tenant_id(),site_id(),$fid,$code,$nm,(int)($d['seats']??4)]);ok(['id'=>$tid,'name'=>$nm]);
case 'pos-quick-item':needLogin();
 /* ============================================================
    V146 — ab yeh sirf ek patla khol hai.

    Is ke andar menu item banane ki poori logic apni alag likhi hui thi
    (category, inventory link, variants). Wahi kaam Menu screen ko bhi
    karna tha, aur do jagah do copies rakhne ka anjaam hum pehle hi dekh
    chuke hain. Ab dono `MenuItemService::save()` par hain — ek jagah
    theek karo, dono jagah theek.

    Purana jawab ka shakal waisi hi rakhi gayi hai (`id`, `category_id`,
    `inventory_item_id`, `variants`) taake POS ka purana build bhi chalta
    rahe. */
 Audit::log('ITEM_CREATE','menu',['label'=>(string)(body()['name']??'')]);
 try{Scope::requireManagement('creating items');}catch(Throwable $e){fail($e->getMessage(),403);}
 if(!Auth::isManager())fail('Only an Admin or Manager can create items',403);
 $d=body(); unset($d['id']);                 // yeh raasta sirf banata hai
 try{ $r=\Aio\Services\MenuItemService::save($d); }
 catch(Throwable $e){ fail($e->getMessage(),422); }
 $vq=DB::pdo()->prepare("SELECT COUNT(*) FROM menu_item_variants WHERE menu_item_id=? AND is_active=1");
 $vq->execute([$r['id']]);
 $cq=DB::pdo()->prepare("SELECT category_id FROM menu_items WHERE id=?");
 $cq->execute([$r['id']]);
 ok(['id'=>$r['id'],'category_id'=>$cq->fetchColumn(),
     'inventory_item_id'=>$r['inventory_item_id'],'variants'=>(int)$vq->fetchColumn()]);

case 'pos-finalize':needLogin();Auth::requireModule('pos');$d=body();
 /* V77 — SHIFT KA GATE SERVER PAR.
    Pehle yeh sirf screen par tha; koi seedha API par bill bana sakta
    tha aur wo bill kisi shift se juda hi na hota. */
 try{Scope::requireOpenShift();}catch(Throwable $e){fail($e->getMessage(),409);}
 /* V168 — ruka hua bill apni id se band hota hai (dekhen `pos-hold`).
    Us soorat mein number badalne ka koi sawal hi nahi. */
 if(trim((string)($d['order_id']??''))==='') $d['bill_no']=pos_bill_guard($d);
 /* V204 — khali bill charge nahi hota (pehle 0 ka band bill ban jata). */
 $__has=false; foreach((array)($d['items']??[]) as $__i){ if(is_array($__i)&&(float)($__i['qty']??0)>0){$__has=true;break;} }
 if(!$__has)fail('The bill has no items.',422);
 pos_disc_pw($d);   /* V203 */
 try{$id=PosService::finalize($d,$d['items']??[]);}catch(\Aio\Services\PosConflict $e){pos_conflict($e);}
 /* Parchi par WAHI number jo order par waqai likha hai — guard ya id
    ki wajah se badla ho to bhi. Pehle yahan request ka number chhapta
    tha, jo order ke number se alag ho sakta tha. */
 try{$bq=DB::pdo()->prepare("SELECT bill_no FROM orders WHERE id=? LIMIT 1");$bq->execute([$id]);
     if($bn=$bq->fetchColumn())$d['bill_no']=(string)$bn;}catch(Throwable $e){}
 /* V64 — FBR: bill band hone ke BAAD, print se PEHLE.
    submit() kabhi exception nahi phenkta. FBR band ho to bill phir bhi
    chhapega, us par "FBR: PENDING" likha aayega aur entry queue mein
    jayegi. Customer counter par khara hai - bill rokna hal nahi hai. */
 $fiscal=['status'=>'NONE','invoice_no'=>'','message'=>''];
 try{$fiscal=FiscalService::submit($id);}catch(Throwable $e){$fiscal=['status'=>'PENDING','invoice_no'=>'','message'=>substr($e->getMessage(),0,200)];}
 /* V96 — bill band karte waqt POORA dashboard ginna zaroori nahi.
   Har bill par 10+ queries chalti thin sirf header ke aankron ke liye,
   halanke cashier us waqt bill chhapne ka intezar kar raha hota hai.
   Ab sirf wo do aankre jo header par nazar aate hain. */
$resp=['order_id'=>$id,'bill_no'=>$d['bill_no'],'next'=>pos_bill_no((int)PageData::nextBill()),
       'dashboard'=>PageData::posCounters(),'fiscal'=>$fiscal,'fbr_no'=>$fiscal['invoice_no'],'repriced'=>PosService::$repriced];
 /* Bill cloud par foran - 60 second wale loop ka intezar nahi. */
 Audit::log('SALE_CREATE','pos',['id'=>$id,'label'=>(string)$d['bill_no'],'new'=>(string)($resp['dashboard']['today_sales']??'')]);
 register_shutdown_function('sync_nudge');
 ok($resp);
case 'pos-kot':needLogin();if(!Auth::canModule('pos')&&!Auth::canModule('tablet'))fail('Permission denied',403);$d=body();
 if(!Auth::canModule('pos')) pos_items_only($d);   /* V204 */
 /* V168 — ruka hua bill apni id se chalta hai; warna wahi purana pehra. */
 if(trim((string)($d['order_id']??''))==='') $d['bill_no']=pos_bill_guard($d);
 pos_need_items($d);   /* V204 */
 pos_disc_pw($d);   /* V203 */
 $__t0=(string)DB::pdo()->query("SELECT NOW(6)")->fetchColumn();   /* V205 */
 try{$r=PosService::sendKot($d,$d['items']??[]);}catch(\Aio\Services\PosConflict $e){pos_conflict($e);}
 try{$bq=DB::pdo()->prepare("SELECT bill_no FROM orders WHERE id=? LIMIT 1");$bq->execute([$r['order_id']??'']);
     if($bn=$bq->fetchColumn())$d['bill_no']=(string)$bn;}catch(Throwable $e){}
 /* V205 — counter ne KOT khud chhap di: wahi parchi kitchen-poll dobara na chhape. */
 if(!empty($d['kot_printed']) && Auth::canModule('pos') && !empty($r['order_id'])){ try{ \Aio\Services\PrinterService::markCounterPrinted((string)$r['order_id'],$__t0); }catch(Throwable $e){} }
 /* V214 — KOT button: har department ki parchi apne printer par, abhi (shop PC se seedha). */
 if(!empty($d['direct_print']) && !empty($r['order_id'])){ try{ $r['kot_print']=\Aio\Services\PrinterService::kotPrint((string)$r['order_id'],$__t0); }catch(Throwable $e){ $r['kot_print']=['error'=>$e->getMessage()]; } }
 $r['bill_no']=$d['bill_no'];$r['repriced']=PosService::$repriced;ok($r);
case 'customer-order':
$d=body();needLogin();$p=DB::pdo();$bill='ON-'.date('His').'-'.random_int(10,99);$oid=uuid();
$p->prepare("INSERT INTO orders(id,tenant_id,site_id,bill_no,business_date,order_source,service_mode,order_status,payment_status,opened_at,created_by_user_id,subtotal,grand_total) VALUES(?,?,?,?,?,'CUSTOMER_APP','DELIVERY','OPEN','UNPAID',NOW(6),?,0,0)")->execute([$oid,tenant_id(),site_id(),$bill,today(),current_user()['id']??null]);
$total=0;foreach($d['cart']??[] as $x){$q=$p->prepare("SELECT id,base_price FROM menu_items WHERE site_id=? AND name=? AND deleted_at IS NULL LIMIT 1");$q->execute([site_id(),$x['name']??'']);$mi=$q->fetch();if(!$mi)continue;$qty=(float)($x['qty']??1);$line=$qty*(float)$mi['base_price'];$total+=$line;$p->prepare("INSERT INTO order_items(id,tenant_id,site_id,order_id,menu_item_id,item_name_snapshot,qty,sent_qty,unit_price,line_total,status) VALUES(?,?,?,?,?,?,?,0,?,?,'ACTIVE')")->execute([uuid(),tenant_id(),site_id(),$oid,$mi['id'],$x['name'],$qty,$mi['base_price'],$line]);}
$p->prepare("UPDATE orders SET subtotal=?,grand_total=? WHERE id=?")->execute([$total,$total,$oid]);
$p->prepare("INSERT INTO online_order_details(id,tenant_id,site_id,order_id,channel_code,external_order_no,acceptance_status,requested_at) VALUES(?,?,?,?, 'APP',?,'PENDING',NOW(6))")->execute([uuid(),tenant_id(),site_id(),$oid,$bill]);
ok(['order_id'=>$oid,'movements'=>[],'shortages'=>[],'state'=>PageData::storeState()]);

case 'module-demo-create':
$d=body();needLogin();$page=(string)($d['page']??'');$f=is_array($d['fields']??null)?$d['fields']:[];$p=DB::pdo();$row=[];
/* V204 — yeh bhi likhne ka raasta hai: wahi ijazat jo us module ke save par. */
$__pm=['customers.html'=>'customers','suppliers.html'=>'suppliers','expenses.html'=>'expenses','reservations.html'=>'reservations','rider_management.html'=>'riders','tables_floors.html'=>'tables','printer_devices.html'=>'printers','discounts_promotions.html'=>'promotions','staff_roles.html'=>'staff','wastage_adjustment.html'=>'wastage'];
if(isset($__pm[$page])){ if(!ModuleBridge::maySave($__pm[$page],true))fail('You do not have permission to add here.',403); }
elseif(!Auth::isManager())fail('You do not have permission to add here.',403);
if(isset($f['discount']) && !Auth::isManager()) $f['discount']=0;
$now=date('h:i A');
if($page==='customers.html'){
  $id=uuid();$name=trim($f['name']??'New Customer');$phone=trim($f['phone']??'');$type=strtoupper(str_replace(' ','_',trim($f['type']??'REGULAR')));
  $p->prepare("INSERT INTO customers(id,tenant_id,site_id,full_name,phone,customer_type,status) VALUES(?,?,?,?,?,?,'ACTIVE')")->execute([$id,tenant_id(),site_id(),$name,$phone?:null,$type]);
  $row=[$name,$phone?:'—',0,'PKR 0',0,'—',ucfirst(strtolower($type))];
}elseif($page==='suppliers.html'){
  $id=uuid();$name=trim($f['name']??'New Supplier');$phone=trim($f['phone']??'');$email=trim($f['email']??'');
  $p->prepare("INSERT INTO suppliers(id,tenant_id,site_id,name,phone,email,status) VALUES(?,?,?,?,?,?,'ACTIVE')")->execute([$id,tenant_id(),site_id(),$name,$phone?:null,$email?:null]);
  $row=[$name,$phone?:'—',0,'PKR 0','PKR 0','Today'];
}elseif($page==='reservations.html'){
  $id=uuid();$name=trim($f['name']??'Guest');$phone=trim($f['phone']??'');$dt=!empty($f['datetime'])?date('Y-m-d H:i:s',strtotime($f['datetime'])):date('Y-m-d H:i:s',strtotime('+1 hour'));$g=max(1,(int)($f['guests']??1));$no='RSV-'.date('His').random_int(10,99);
  $p->prepare("INSERT INTO reservations(id,tenant_id,site_id,reservation_no,guest_name,guest_phone,reservation_at,guest_count,status) VALUES(?,?,?,?,?,?,?,?, 'CONFIRMED')")->execute([$id,tenant_id(),site_id(),$no,$name,$phone?:null,$dt,$g]);
  $row=[date('h:i A',strtotime($dt)),$name,$g,'—','PKR 0','Confirmed'];
}elseif($page==='rider_management.html'){
  $id=uuid();$name=trim($f['name']??'New Rider');$phone=trim($f['phone']??'');$vehicle=trim($f['vehicle']??'');
  $p->prepare("INSERT INTO riders(id,tenant_id,site_id,name,phone,vehicle_no,status,cash_held) VALUES(?,?,?,?,?,?, 'AVAILABLE',0)")->execute([$id,tenant_id(),site_id(),$name,$phone?:null,$vehicle?:null]);
  $row=[$name,$phone?:'—','—','PKR 0','AVAILABLE'];
}elseif($page==='tables_floors.html'){
  $floorName=trim($f['area']??'Ground Floor');$q=$p->prepare("SELECT id FROM floors WHERE site_id=? AND name=? LIMIT 1");$q->execute([site_id(),$floorName]);$floor=$q->fetchColumn();if(!$floor){$floor=uuid();$p->prepare("INSERT INTO floors(id,tenant_id,site_id,name,sort_order,is_active) VALUES(?,?,?,?,99,1)")->execute([$floor,tenant_id(),site_id(),$floorName]);}
  $name=trim($f['name']??('Table '.random_int(31,99)));$code='T'.preg_replace('/\D/','',$name).random_int(10,99);$seats=max(1,(int)($f['seats']??2));
  $p->prepare("INSERT INTO dining_tables(id,tenant_id,site_id,floor_id,table_code,display_name,seats,status,is_active) VALUES(?,?,?,?,?,?,?,'AVAILABLE',1)")->execute([uuid(),tenant_id(),site_id(),$floor,$code,$name,$seats]);
  $row=[$name,$floorName,$seats,'AVAILABLE','—','—'];
}elseif($page==='expenses.html'){
  $cat=trim($f['category']??'General');$q=$p->prepare("SELECT id FROM expense_categories WHERE tenant_id=? AND name=? LIMIT 1");$q->execute([tenant_id(),$cat]);$cid=$q->fetchColumn();if(!$cid){$cid=uuid();$p->prepare("INSERT INTO expense_categories(id,tenant_id,name,is_active) VALUES(?,?,?,1)")->execute([$cid,tenant_id(),$cat]);}
  $ref=trim($f['reference']??('EXP-'.date('His')));$amount=(float)($f['amount']??0);
  $p->prepare("INSERT INTO expenses(id,tenant_id,site_id,expense_no,expense_date,category_id,amount,payment_method,description,status,created_by_user_id,created_at) VALUES(?,?,?,?,CURDATE(),?,?, 'CASH',?,'APPROVED',?,NOW(6))")->execute([uuid(),tenant_id(),site_id(),$ref,$cid,$amount,$f['description']??null,current_user()['id']]);
  $row=[$ref,$cat,'PKR '.number_format($amount,0),current_user()['full_name']??'Current User','APPROVED'];
}elseif($page==='discounts_promotions.html'){
  $name=trim($f['name']??'Promotion');$type=strtoupper(str_replace(' ','_',trim($f['type']??'PERCENT')));$code=trim($f['code']??'');
  $p->prepare("INSERT INTO promotions(id,tenant_id,site_id,name,promotion_type,code,rules_json,is_active,created_at) VALUES(?,?,?,?,?,?,?,1,NOW(6))")->execute([uuid(),tenant_id(),site_id(),$name,$type,$code?:null,json_encode(['source'=>'approved-ui'])]);
  $row=[$name,$f['type']??'Percent','All','Current','0','Active'];
}elseif($page==='printer_devices.html'){
  $name=trim($f['name']??'Printer');$type=strtoupper(trim($f['type']??'KITCHEN'));$address=trim($f['address']??'');
  if(in_array($type,['POS','KDS'],true)){$p->prepare("INSERT INTO devices(id,tenant_id,site_id,device_code,device_name,device_type,status,created_at) VALUES(?,?,?,?,?,?, 'ACTIVE',NOW(6))")->execute([uuid(),tenant_id(),site_id(),'DEV-'.date('His').random_int(10,99),$name,$type]);}
  else{$p->prepare("INSERT INTO printers(id,tenant_id,site_id,name,printer_type,connection_type,ip_address,is_active,created_at) VALUES(?,?,?,?,?,'NETWORK',?,1,NOW(6))")->execute([uuid(),tenant_id(),site_id(),$name,$type?:'KITCHEN',$address?:null]);}
  $row=[$name,$type.' / —',$address?:'—','Current Branch','Online'];
}elseif($page==='staff_roles.html'){
  $name=trim($f['name']??'Staff Member');$role=trim($f['role']??'Staff');$p->prepare("INSERT INTO employee_profiles(id,tenant_id,site_id,full_name,job_title,employment_status,created_at) VALUES(?,?,?,?,?,'ACTIVE',NOW(6))")->execute([uuid(),tenant_id(),site_id(),$name,$role]);$row=[$name,$role,$f['shift']??'—','Active','Standard'];
}elseif($page==='shift_management.html'){
  $ref=trim($f['reference']??('S-'.date('His')));$amount=(float)($f['amount']??0);$q=$p->prepare("SELECT COUNT(*) FROM cashier_shifts WHERE site_id=? AND status='OPEN'");$q->execute([site_id()]);if(!(int)$q->fetchColumn())$p->prepare("INSERT INTO cashier_shifts(id,tenant_id,site_id,shift_no,business_date,cashier_user_id,opened_at,opening_cash,status,created_at) VALUES(?,?,?,?,CURDATE(),?,NOW(6),?,'OPEN',NOW(6))")->execute([uuid(),tenant_id(),site_id(),$ref,current_user()['id'],$amount]);$row=['Cash','PKR 0','PKR '.number_format($amount,0),'PKR 0'];
}elseif($page==='stock_count.html'){
  $ref=trim($f['reference']??('COUNT-'.date('His')));$p->prepare("INSERT INTO stock_count_sessions(id,tenant_id,site_id,count_no,started_at,status,started_by_user_id) VALUES(?,?,?,?,NOW(6),'OPEN',?)")->execute([uuid(),tenant_id(),site_id(),$ref,current_user()['id']]);$row=[$f['location']??'Stock Location',0,0,0,'PKR 0','New Count'];
}elseif($page==='wastage_adjustment.html'){
  $ref='ADJ-'.date('His').random_int(10,99);$aid=uuid();$p->prepare("INSERT INTO stock_adjustments(id,tenant_id,site_id,adjustment_no,reason_code,status,requested_by_user_id,requested_at,note) VALUES(?,?,?,?,?,'PENDING',?,NOW(6),?)")->execute([$aid,tenant_id(),site_id(),$ref,'WASTAGE',current_user()['id'],$f['reason']??null]);$row=[$f['item']??'Inventory Item',$f['qty']??0,$f['reason']??'Wastage',current_user()['full_name']??'Current User','Pending'];
}elseif($page==='whatsapp_notifications.html'){
  $event=trim($f['event']??'Notification');$channel=strtoupper(trim($f['channel']??'WHATSAPP'));$recipient=trim($f['audience']??'Customer');$p->prepare("INSERT INTO notification_queue(id,tenant_id,site_id,channel,recipient,template_key,status,attempts,available_at) VALUES(?,?,?,?,?,?, 'PENDING',0,NOW(6))")->execute([uuid(),tenant_id(),site_id(),$channel,$recipient,$event]);$row=[$event,$channel==='WHATSAPP'?'Enabled':'—',$channel==='PUSH'?'Enabled':'—',$channel==='SMS'?'Enabled':'—',$recipient];
}elseif($page==='multi_branch.html'){
  $name=trim($f['name']??'New Branch');$code=strtoupper(preg_replace('/[^A-Z0-9]+/','-',trim($f['code']??$name)));$q=$p->prepare("SELECT organization_id,timezone,currency FROM sites WHERE id=?");$q->execute([site_id()]);$s=$q->fetch();$p->prepare("INSERT INTO sites(id,tenant_id,organization_id,code,name,site_type,timezone,currency,status,created_at) VALUES(?,?,?,?,?,'BRANCH',?,?, 'ACTIVE',NOW(6))")->execute([uuid(),tenant_id(),$s['organization_id'],$code.'-'.random_int(10,99),$name,$s['timezone'],$s['currency']]);$row=[$name,'PKR 0',0,'PKR 0','Closed','Active'];
}elseif($page==='accounting.html'){
  $ref=trim($f['reference']??('JV-'.date('His')));$p->prepare("INSERT INTO journal_entries(id,tenant_id,site_id,journal_no,journal_date,narration,status,created_by_user_id,created_at) VALUES(?,?,?,?,CURDATE(),?,'POSTED',?,NOW(6))")->execute([uuid(),tenant_id(),site_id(),$ref,$f['notes']??null,current_user()['id']]);$row=[$now,'Manual',$ref,'PKR '.number_format((float)($f['debit']??0),0),'PKR '.number_format((float)($f['credit']??0),0),'—'];
}else{
  $p->prepare("INSERT INTO audit_logs(id,tenant_id,site_id,user_id,action_code,entity_type,new_values_json,created_at) VALUES(?,?,?,?, 'UI_DEMO_CREATE',?,?,NOW(6))")->execute([uuid(),tenant_id(),site_id(),current_user()['id'],$page,json_encode($f)]);
  $row=array_values($f);
}
ok(['row'=>$row]);
case 'sync-ping':
 /* Token ho to node heartbeat; na ho (misal super admin console) to sirf
    build info wapas — warna 401 aata tha aur console ka build pill khali
    reh jata tha. */
 if(!empty($_SERVER['HTTP_X_SYNC_TOKEN'])){ try{ $pt=syncTenant(); syncNodeSeen($pt); }catch(Throwable $e){} }
 /* Build version bhi bhejo: offline node compare kar ke bata sakay ke
    cloud par purana build chal raha hai (warna ghanton confusion hoti hai). */
 $bv='unknown';
 try{$vf=dirname(__DIR__).'/VERSION'; if(is_file($vf))$bv=trim((string)file_get_contents($vf));}catch(Throwable $e){}
 ok(['role'=>cfg('app.role'),'time'=>date('c'),'build'=>$bv,
     'features'=>['bulk_sync'=>true,'conflict_reject'=>true,'sync_log'=>true]]);
/* ============================================================
   BULK SYNC — pehle har table ke liye alag HTTP request jati thi
   (56 pull + push = 60-110 requests har sync par). Internet par yeh
   60-90 second le leta tha aur browser timeout kar deta tha.
   Ab poora sync 2-3 requests mein.
   ============================================================ */
/* Cloud ka schema — node apne schema se compare kar ke bata sake ke
   kaun sa column ghayab/chhota hai. Row rejection ki sab se aam wajah
   yehi hoti hai aur ab wo khud pakri ja sakti hai. */
case 'sync-schema':$stid=syncTenant();syncNodeSeen($stid);
 if(session_status()===PHP_SESSION_ACTIVE)@session_write_close();
 $d=body();$want=is_array($d['tables']??null)?$d['tables']:[];
 $p=DB::pdo();$out=[];
 foreach($want as $tb){
   $tb=(string)$tb; if(!syncTableAllowed($tb))continue;
   try{
     $q=$p->prepare("SELECT column_name c,column_type t,is_nullable n,column_default d
                       FROM information_schema.columns
                      WHERE table_schema=DATABASE() AND table_name=? ORDER BY ordinal_position");
     $q->execute([$tb]);
     $cols=[];
     foreach($q->fetchAll() as $r)$cols[$r['c']]=['type'=>$r['t'],'null'=>$r['n'],'default'=>$r['d']];
     if($cols)$out[$tb]=$cols;
   }catch(Throwable $e){}
 }
 /* V62.2 — MODULE FINGERPRINT.
    `platform_modules.id` pehle har installation par random thi, is liye
    node ki permission rows cloud par kisi module se match hi nahi karti
    thin -> har user "0 Modules", bilkul khamoshi se. Ab handshake mein
    fingerprint bhi jata hai taake mismatch NAZAR AAYE. */
 /* ============================================================
    V103 — FEATURES bhi handshake mein.

    Super Admin har business ke liye tay karta hai ke kaunse modules
    milenge (`tenants.features_json`). Magar `tenants` table sync ki
    pull list mein nahi hai, is liye offline node ko in faislon ki
    khabar hi nahi hoti thi — FBR band karne ke bawajood node par chalta
    rehta.

    Ab handshake ke sath features neeche jate hain aur node unhein apni
    `tenants` row mein likh leta hai. Agli sync par hi asar ho jata hai
    — package dobara download karne ki zaroorat nahi.
    ============================================================ */
 $feat=null; $fbrOn=false;
 try{
   $fq=DB::pdo()->prepare("SELECT features_json FROM tenants WHERE id=? LIMIT 1");
   $fq->execute([$stid]);
   $fj=$fq->fetchColumn();
   if($fj){ $a=json_decode((string)$fj,true); if(is_array($a)) $feat=$a; }
 }catch(Throwable $e){}
 $fbrOn = ($feat===null) ? true : in_array('fbr',$feat,true);

 /* ============================================================
    Super Admin ka hukm node tak.

    Cloud node ko khud kuch nahi bhej sakta — node router ke peeche hai.
    Is liye hukm yahan rakha jata hai aur node apni agli sync ke
    handshake par khud utha leta hai.
    ============================================================ */
 $directive=null;
 try{
   $dq=DB::pdo()->prepare("SELECT kind,tables_csv,issued_at,note FROM sync_directives
                            WHERE tenant_id=? ORDER BY issued_at DESC LIMIT 1");
   $dq->execute([$stid]);
   if($d=$dq->fetch()){
     $directive=['kind'=>$d['kind'],'issued_at'=>(string)$d['issued_at'],
                 'tables'=>array_values(array_filter(explode(',',(string)($d['tables_csv']??'')))),
                 'note'=>$d['note']];
   }
 }catch(Throwable $e){}

 ok(['schema'=>$out,'module_fingerprint'=>moduleFingerprint(),
     'features'=>$feat,'fbr_enabled'=>$fbrOn,'directive'=>$directive]);

case 'sync-pull-bulk':$stid=syncTenant();syncNodeSeen($stid);$d=body();
 if(session_status()===PHP_SESSION_ACTIVE)@session_write_close();
 $GLOBALS['sync_tenant_id']=$stid;$GLOBALS['sync_site_id']=(string)($d['site_id']??'');
 $want=is_array($d['tables']??null)?$d['tables']:[];
 $limit=max(50,min(2000,(int)($d['limit']??300)));
 $cap=max(500,min(20000,(int)($d['total_cap']??8000)));
 $out=[];$got=0;$more=false;
 foreach($want as $tbl=>$since){
   $tbl=(string)$tbl;
   if(!syncTableAllowed($tbl)){$out[$tbl]=['error'=>'not allowed'];continue;}
   if($got>=$cap){$more=true;break;}
   try{
     $rows=Sync::changedRows($tbl,(string)$since,$limit);
     $ts=Sync::tsCol($tbl);
     $out[$tbl]=['rows'=>$rows,'watermark'=>($rows&&$ts)?end($rows)[$ts]:(string)$since,'count'=>count($rows)];
     $got+=count($rows);
     if($rows)syncActivityLog($stid,'PULL',$tbl,count($rows));
   }catch(Throwable $e){$out[$tbl]=['error'=>substr($e->getMessage(),0,160)];}
 }
 ok(['tables'=>$out,'more'=>$more,'total'=>$got]);

case 'sync-push-bulk':$stid=syncTenant();syncNodeSeen($stid);$d=body();
 if(session_status()===PHP_SESSION_ACTIVE)@session_write_close();
 $GLOBALS['sync_site_id']=(string)($d['site_id']??'');
 $sets=is_array($d['tables']??null)?$d['tables']:[];
 $out=[];
 foreach($sets as $tbl=>$rows){
   $tbl=(string)$tbl;
   if(!syncTableAllowed($tbl)){$out[$tbl]=['error'=>'not allowed','applied'=>0,'sent'=>is_array($rows)?count($rows):0];continue;}
   $rows=is_array($rows)?$rows:[];
   try{
     Sync::$lastConflicts=[];Sync::$lastAudit=[];unset(Sync::$lastRowErrors[$tbl]);
     $n=Sync::applyRows($tbl,$rows,$stid);
     $n+=Sync::$lastKept;   /* V207 — jaan boojh kar rakhi gayi rows bhi "ho gayin" */
     $conf=Sync::$lastConflicts;
     $bad=array_values(array_filter(Sync::$lastAudit,fn($a)=>!in_array($a['status'],['INSERTED','UPDATED','KEPT'],true)));
     /* Asli wajah bhi wapas bhejo. Pehle sirf gina jata tha ke kitni rows
        na chalin - kyun nahi chalin, wo cloud ke andar hi reh jata tha aur
        node par "X row(s) not accepted" jaisa be-maani message aata tha. */
     $out[$tbl]=['applied'=>$n,'sent'=>count($rows),'conflicts'=>count($conf),
                 'conflict_detail'=>array_slice($conf,0,3),
                 'row_error'=>Sync::$lastRowErrors[$tbl]??null,
                 'rejected'=>array_slice($bad,0,5)];
     if($n>0)syncActivityLog($stid,'PUSH',$tbl,$n);
     if($conf)syncActivityLog($stid,'PUSH',$tbl,0,count($conf).' row(s) rejected (duplicate key)');
   }catch(Throwable $e){
     $out[$tbl]=['error'=>substr($e->getMessage(),0,160),'applied'=>0,'sent'=>count($rows)];
   }
 }
 ok(['tables'=>$out]);

case 'sync-push':$stid=syncTenant();syncNodeSeen($stid);$d=body();$tbl=(string)($d['table']??'');
 if(!syncTableAllowed($tbl))fail('This table is not allowed for sync: '.$tbl,403);
 Sync::$lastConflicts=[];
 $sent=count($d['rows']??[]);
 $n=Sync::applyRows($tbl,$d['rows']??[],$stid)+Sync::$lastKept;   /* V207 */
 $conf=Sync::$lastConflicts;
 if($n>0)syncActivityLog($stid,'PUSH',$tbl,$n);
 if($conf)syncActivityLog($stid,'PUSH',$tbl,0,count($conf).' row(s) rejected (duplicate key)');
 ok(['applied'=>$n,'sent'=>$sent,'conflicts'=>count($conf),
     'conflict_detail'=>array_slice($conf,0,5),
     'row_error'=>Sync::$lastRowErrors[$tbl]??null]);
case 'sync-pull':$stid=syncTenant();syncNodeSeen($stid);$d=body();$t=(string)($d['table']??'');
 if(!syncTableAllowed($t))fail('This table is not allowed for sync: '.$t,403);
 $GLOBALS['sync_tenant_id']=$stid;
 $GLOBALS['sync_site_id']=(string)($d['site_id']??'');$since=(string)($d['since']??'1970-01-01 00:00:00.000000');$lim=(int)($d['limit']??300);$rows=Sync::changedRows($t,$since,$lim);$ts=Sync::tsCol($t);$wm=($rows&&$ts)?end($rows)[$ts]:$since;
 if($rows)syncActivityLog($stid,'PULL',$t,count($rows));
 ok(['rows'=>$rows,'watermark'=>$wm,'count'=>count($rows)]);
case 'sync-log':needLogin();syncLogEnsure();
 $p=DB::pdo();$lim=max(1,min(50,(int)($_GET['limit']??20)));
 if(cfg('app.role')==='cloud'){
   /* Cloud: is business ke branch computers se kya aaya */
   $q=$p->prepare("SELECT direction,table_name,rows_count,status,note,node_ip,created_at
                     FROM sync_activity WHERE tenant_id=? ORDER BY created_at DESC LIMIT $lim");
   $q->execute([tenant_id()]);
   $rows=$q->fetchAll();
   $sq=$p->prepare("SELECT COUNT(*) transfers,COALESCE(SUM(rows_count),0) rows_total,MAX(created_at) last_at
                      FROM sync_activity WHERE tenant_id=? AND created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY)");
   $sq->execute([tenant_id()]);
   $nq=$p->prepare("SELECT node_code,machine_fingerprint ip,app_version,last_seen_at,status
                      FROM sync_nodes WHERE tenant_id=? ORDER BY last_seen_at DESC LIMIT 10");
   $nq->execute([tenant_id()]);
   ok(['role'=>'cloud','activity'=>$rows,'today'=>$sq->fetch(),'nodes'=>$nq->fetchAll()]);
 }
 ok(['role'=>'local','runs'=>Sync::runLog($lim)]);
case 'sync-diagnose':needLogin();
 if(session_status()===PHP_SESSION_ACTIVE)@session_write_close();
 if(cfg('app.role')==='cloud')ok(['checks'=>[['step'=>'Mode','ok'=>true,'detail'=>'This is the cloud server - offline nodes push data here.']]]);
 ok(['checks'=>Sync::diagnose()]);
case 'sync-state':needLogin();
 /* POS ke live indicator ke liye halka endpoint */
 $role=cfg('app.role');
 $out=['role'=>$role,'enabled'=>false,'reason'=>'','pending'=>0,'last_run'=>null,
       'last_status'=>null,'last_error'=>null,'cloud_online'=>false];
 if($role==='cloud'){
   /* Cloud par yeh card sirf tab dikhana hai jab is business ka koi offline
      node waqai mojood ho — warna khali card sirf shor hai. */
   $out['reason']='cloud';
   $has=false;$last=null;$nodes=0;
   try{
     $p=DB::pdo();
     /* Node ka connect hona hi kaafi hai - rows bhejna zaroori nahi */
     $nq=$p->prepare("SELECT COUNT(*) c, MAX(last_seen_at) last FROM sync_nodes WHERE tenant_id=? AND status<>'REVOKED'");
     $nq->execute([tenant_id()]);
     if($nr=$nq->fetch()){ $nodes=(int)$nr['c']; $has=$nodes>0; $last=$nr['last']; }
     $q=$p->prepare("SELECT COUNT(*) c, MAX(created_at) last FROM sync_activity WHERE tenant_id=?");
     $q->execute([tenant_id()]);
     if($r=$q->fetch()){ if((int)$r['c']>0){ $has=true; if(!$last||$r['last']>$last)$last=$r['last']; } }
     $dq=$p->prepare("SELECT COUNT(*) t, COALESCE(SUM(rows_count),0) r FROM sync_activity
                        WHERE tenant_id=? AND created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY)");
     $dq->execute([tenant_id()]);
     if($d24=$dq->fetch()){ $out['transfers_24h']=(int)$d24['t']; $out['rows_24h']=(int)$d24['r']; }
   }catch(Throwable $e){}
   $out['local_build']=Sync::localBuild();
   $out['has_offline_node']=$has;
   $out['nodes']=$nodes;
   $out['last_run']=$last;
   ok(['sync'=>$out]);
 }
 $out['enabled']=Sync::enabled();
 $out['reason']=Sync::statusReason();
 /* V96 — cloud ka PATA client tak bhejna hi nahi.
    Pehle yeh har sync-status jawab mein jata tha, aur wahan se dashboard
    par nazar aa jata. Server ka address hamara apna maamla hai — jo cheez
    client ko bheji jaye wo screenshot mein bhi chali jati hai. Client ko
    sirf itna chahiye ke rabta hai ya nahi. */
 $out['cloud_online']=(($GLOBALS['config']['sync']['cloud_api_url']??'')!=='')&&!empty($out['cloud_online']);
 try{
   $p=DB::pdo();
   $q=$p->query("SELECT MAX(last_run_at) lr, SUM(last_status='ERROR') errs FROM sync_state");
   if($r=$q->fetch()){ $out['last_run']=$r['lr']; }
   $e=$p->query("SELECT last_error FROM sync_state WHERE last_status='ERROR' AND last_error IS NOT NULL ORDER BY last_run_at DESC LIMIT 1");
   if($x=$e->fetchColumn()) $out['last_error']=substr((string)$x,0,160);
   /* kitni rows abhi bheji jani baqi hain */
   $pending=0;
   foreach((array)($GLOBALS['config']['sync']['push_tables']??[]) as $tb){
     try{
       $wq=$p->prepare("SELECT watermark FROM sync_state WHERE scope=? LIMIT 1");
       $wq->execute(['push:'.$tb]); $wm=$wq->fetchColumn()?:'1970-01-01 00:00:00.000000';
       $col=Sync::tsCol($tb); if(!$col)continue;
       $cq=$p->prepare("SELECT COUNT(*) FROM `$tb` WHERE `$col` > ?");
       $cq->execute([$wm]); $pending+=(int)$cq->fetchColumn();
     }catch(Throwable $e2){}
   }
   $out['pending']=$pending;
 }catch(Throwable $e){}
 if($out['enabled']){
   /* Session lock chhoR do: warna yeh request baqi POS calls ko block karti hai */
   if(session_status()===PHP_SESSION_ACTIVE)@session_write_close();
   $probe=Sync::cloudOnlineCached((int)($_GET['ttl']??60));
   $out['local_build']=Sync::localBuild();
   $cb=Sync::cloudBuild();$out['cloud_build']=$cb['build'];
   $out['build_mismatch']=($cb['build']!==''&&$out['local_build']!=='unknown'
       &&strtok($cb['build'],' ')!==strtok($out['local_build'],' '));
   $out['cloud_online']=$probe['online'];
   $out['probe_cached']=$probe['cached'];
   if(!$probe['online']&&$probe['error']!=='')$out['last_error']=substr($probe['error'],0,180);
 }
 ok(['sync'=>$out]);

case 'sync-run':needLogin();
 if(session_status()===PHP_SESSION_ACTIVE)@session_write_close();
 if(cfg('app.role')==='cloud')fail('This is the cloud server - sync runs from the offline node. Only status can be viewed here.',400);
 $why=Sync::statusReason();
 if($why!=='')fail($why,400);
 /* ============================================================
    V207 — "SYNC NOW" COUNTERS KO NAHI ROKTA.
    Audit: shop PC par yeh button sync isi web request ke andar chalata
    tha; 300 pending bills par har counter 1.7 second ruka. Background
    sync_loop (alag process) chal raha ho to ab sirf usay jagaya jata
    hai (wohi nishani file jo bill banne par likhi jati hai) aur jawab
    foran wapis. Screen status se progress dikhati hai. Loop band ho
    (15 minute se dhadkan nahi) to purana tareeqa — sync yahin chalti hai.
    ============================================================ */
 $beat=dirname(__DIR__).'/storage/logs/sync_loop.beat';
 $bt=is_file($beat)?(int)@file_get_contents($beat):0;
 if($bt>0 && (time()-$bt)<900 && empty($_GET['inline'])){
   $flag=dirname(__DIR__).'/storage/tmp/sync_now.flag';
   if(!is_dir(dirname($flag)))@mkdir(dirname($flag),0775,true);
   @file_put_contents($flag,(string)time());
   ok(['queued'=>true,'message'=>'Sync started in the background']);
 }
 ok(Sync::run('manual'));
case 'sync-conflicts':needLogin();
 /* V207 — do computers par ek hi bill ka kaam (sync conflict): owner / manager ki list */
 if(!Auth::isManager()&&!Auth::isAdmin())fail('Only the owner or a manager can see sync conflicts.',403);
 $p=DB::pdo();\Aio\Services\Sync::conflictsEnsure($p);
 $q=$p->prepare("SELECT created_at,bill_no,kind,amount,note FROM sync_bill_conflicts WHERE site_id=? AND kind<>'OPEN_COPY' ORDER BY created_at DESC LIMIT 200");
 $q->execute([site_id()]);
 ok(['rows'=>$q->fetchAll()]);
case 'sync-status':needLogin();
 $st=Sync::status();
 $st['role']=cfg('app.role');
 $st['reason']=(cfg('app.role')==='cloud')?'This is the cloud server. Offline nodes push data here.':Sync::statusReason();
 /* V96 — pata nahi, sirf haalat. Offline/Sync page ko itna hi chahiye
    ke cloud set hai ya nahi; asal address wahan dikhane ki koi wajah
    nahi. */
 $st['cloud_configured']=(($GLOBALS['config']['sync']['cloud_api_url']??'')?:($GLOBALS['config']['sync']['endpoint']??''))!=='';
 ok(['status'=>$st]);
case 'records-list':needLogin();$mod=preg_replace('/[^a-z_]/','',strtolower($_GET['module']??''));if(Auth::tenantIndustry()==='RETAIL'&&RetailCatalog::handles($mod)){ok(['rows'=>RetailCatalog::listOf($mod),'bridged'=>'retail']);}if(ModuleBridge::handles($mod)){ok(['rows'=>ModuleBridge::list($mod),'bridged'=>true]);}$q=DB::pdo()->prepare("SELECT id,data_json FROM ui_records WHERE tenant_id=? AND (site_id=? OR site_id IS NULL) AND module_key=? AND deleted=0 ORDER BY created_at DESC");$q->execute([tenant_id(),site_id(),$mod]);$rows=[];foreach($q->fetchAll() as $r){$data=json_decode($r['data_json'],true)?:[];$data['id']=$r['id'];$rows[]=$data;}ok(['rows'=>$rows]);
case 'records-save':needLogin();$d=body();$mod=preg_replace('/[^a-z_]/','',strtolower($d['module']??''));
 /* V204 — void log ab sirf server likhta hai (PosService::voidApprove). */
 if(in_array($mod,['void_logs'],true))fail('This record is written by the system only.',403);$data=is_array($d['data']??null)?$d['data']:[];if($mod==='')fail('module required');$id=(string)($data['id']??'');unset($data['id']);retailSaveGuard($mod);if(Auth::tenantIndustry()==='RETAIL'&&RetailCatalog::handles($mod)){try{$id=RetailCatalog::saveList($mod,$id,$data);}catch(Throwable $e){fail($e->getMessage());}ok(['id'=>$id,'bridged'=>'retail']);}if(ModuleBridge::handles($mod)){try{$id=ModuleBridge::save($mod,$id,$data);}catch(Throwable $e){fail($e->getMessage());}ok(['id'=>$id,'bridged'=>true]);}$p=DB::pdo();if($id!==''){$p->prepare("UPDATE ui_records SET data_json=?,row_version=row_version+1,updated_at=NOW(6) WHERE id=? AND tenant_id=? AND module_key=?")->execute([json_encode($data,JSON_UNESCAPED_UNICODE),$id,tenant_id(),$mod]);}else{$id=uuid();$p->prepare("INSERT INTO ui_records(id,tenant_id,site_id,module_key,data_json,origin_node) VALUES(?,?,?,?,?,?)")->execute([$id,tenant_id(),site_id(),$mod,json_encode($data,JSON_UNESCAPED_UNICODE),(string)cfg('app.role')]);}ok(['id'=>$id]);
case 'records-delete':needLogin();$d=body();$id=(string)($d['id']??'');$mod=preg_replace('/[^a-z_]/','',strtolower($d['module']??''));
 if(in_array($mod,['void_logs'],true))fail('This record is written by the system only.',403);   /* V204 */retailSaveGuard($mod);
 /* V62 — YAHAN KHAMOSH FAILURE THI.
    Pehle yeh endpoint ok() kar deta tha chahe ek bhi row na badli ho,
    aur client jawab check hi nahi karta tha: user ko "Record removed"
    dikhta tha aur reload par row wapas aa jati thi. Ab har rasta ya to
    asli natija deta hai ya asli wajah. */
 if($id==='')fail('Record id is required');
 $mode=strtolower((string)($d['mode']??'auto'));if(!in_array($mode,['auto','force','deactivate'],true))$mode='auto';
 if(ModuleBridge::handles($mod)){
   if($mode==='force'){
     $pw=(string)($d['manager_password']??'');if($pw==='')fail('A manager password is required for force delete',422);
     $p=DB::pdo();$mq=$p->prepare("SELECT DISTINCT u.password_hash FROM users u LEFT JOIN user_roles ur ON ur.user_id=u.id LEFT JOIN roles r ON r.id=ur.role_id WHERE u.tenant_id=? AND u.status='ACTIVE' AND u.deleted_at IS NULL AND (u.is_tenant_admin=1 OR r.name LIKE '%Manager%' OR r.name LIKE '%Owner%' OR r.name LIKE '%Admin%')");
     $mq->execute([tenant_id()]);$okpw=false;
     $okpw=!empty(mgr_pw_ok($pw,'force delete')['ok']);   /* V204 — lock wala pehra */
     if(!$okpw)fail('Incorrect manager password',401);
   }
   try{$r=ModuleBridge::delete($mod,$id,$mode,(string)($d['reason']??''));}catch(Throwable $e){fail($e->getMessage());}
   ok($r+['bridged'=>true]);
 }
 $st=DB::pdo()->prepare("UPDATE ui_records SET deleted=1,row_version=row_version+1,updated_at=NOW(6) WHERE id=? AND tenant_id=? AND module_key=? AND deleted=0");
 $st->execute([$id,tenant_id(),$mod]);
 if($st->rowCount()<1)fail('Record not found, or it was already deleted. Please refresh the screen.');
 ok(['result'=>'DELETED','message'=>'Record deleted.']);
case 'sa-login':$d=body();$__lk='sa:'.strtolower((string)($d['email']??''));if(($__m=login_locked($__lk))!==null)fail($__m,429);/* V205 */
 if(!Platform::superLogin((string)($d['email']??''),(string)($d['password']??''))){login_failed($__lk);
 /* V62.3 — "Invalid platform credentials" bilkul be-maani tha: user ko
    pata hi nahi chalta tha ke aage kya karna hai. Hifazat ke liye hum
    ab bhi nahi batate ke email galat thi ya password, magar rasta zaroor
    batate hain. */
 $n=0;try{$n=(int)DB::pdo()->query("SELECT COUNT(*) FROM platform_users WHERE role='SUPER' AND status='ACTIVE'")->fetchColumn();}catch(Throwable $e){}
 fail('Email or password is incorrect.'.($n?(' Is server par '.$n.' platform account(s) exist. If you forgot the password, run on the server:  php scripts/reset_super_admin.php'):' There is no active platform account on this server — run:  php scripts/reset_super_admin.php --email="<email>" --password="<pass>" --create'),401);
}$u=Platform::superUser();ok(['user'=>['id'=>$u['id'],'name'=>$u['full_name'],'email'=>$u['email'],'role'=>$u['role']]]);
case 'sa-logout':Platform::superLogout();ok();
case 'sa-me':$u=Platform::superUser();ok(['user'=>$u?['id'=>$u['id'],'name'=>$u['full_name'],'email'=>$u['email'],'role'=>$u['role']]:null]);
case 'sa-plans':needSuper();ok(['plans'=>DB::pdo()->query("SELECT id,name,price,billing_cycle FROM subscription_plans WHERE is_active=1 ORDER BY price")->fetchAll()]);
case 'sa-business-list':needSuper();ok(['businesses'=>Platform::listBusinesses()]);
/* V223 — "Last sale" in the All Businesses side panel (one business at a
   time, so the list itself stays fast however many bills there are). */
case 'sa-business-last-sale':needSuper();$tid=(string)($_GET['tenant_id']??'');if($tid==='')fail('tenant_id is required');
 $p=DB::pdo();$t=$p->prepare("SELECT industry_code FROM tenants WHERE id=?");$t->execute([$tid]);$ind=strtoupper((string)($t->fetchColumn()?:''));
 $last=null;
 try{
  if($ind==='RETAIL'){$q=$p->prepare("SELECT MAX(sold_at) FROM rtl_sales WHERE tenant_id=? AND deleted_at IS NULL");}
  else{$q=$p->prepare("SELECT MAX(COALESCE(closed_at,created_at)) FROM orders WHERE tenant_id=? AND order_status='CLOSED'");}
  $q->execute([$tid]);$last=$q->fetchColumn()?:null;
 }catch(Throwable $e){$last=null;}
 ok(['last_sale'=>$last?substr((string)$last,0,19):null]);
case 'sa-business-create':needSuper();$d=body();$r=Platform::provisionBusiness($d);ok(['business'=>$r]);
case 'sa-branding-save':needSuper();$d=body();$tid=(string)($d['tenant_id']??'');if($tid==='')fail('tenant_id is required');$logo=(string)($d['logo_url']??'');if($logo!==''&&strlen($logo)>1500000)fail('Logo too large (max ~1MB)');DB::pdo()->prepare("UPDATE tenants SET display_name=?,logo_url=?,brand_color=?,brand_accent=?,updated_at=NOW(6) WHERE id=?")->execute([trim((string)($d['display_name']??''))?:null,$logo!==''?$logo:null,trim((string)($d['brand_color']??''))?:null,trim((string)($d['brand_accent']??''))?:null,$tid]);ok(['message'=>'Branding saved']);
case 'sa-fbr-toggle':needSuper();$d=body();
 /* ============================================================
    FBR ko ek business ke liye chalu / band karna.

    Yeh `features_json` par hi chalta hai (wahi list jo baaki modules
    ke liye hai) — alag switch banane se do jagah sach rakhna parta,
    aur woh hamesha aage peeche ho jata hai.

    Band karte hi us business ke bill par FBR ka kuch nahi aata: na
    invoice number, na QR — aur offline node bhi koi fiscal call nahi
    karta. Node ko yeh khabar agli sync par mil jati hai (handshake
    features neeche le jata hai), package dobara banwane ki zaroorat
    nahi.
    ============================================================ */
 $tid=(string)($d['tenant_id']??''); if($tid==='')fail('tenant_id is required');
 $on=(bool)($d['enabled']??false);
 $p=DB::pdo();
 $q=$p->prepare("SELECT features_json,industry_code FROM tenants WHERE id=? LIMIT 1");
 $q->execute([$tid]); $row=$q->fetch(); if(!$row)fail('Business not found',404);
 $cur=$row['features_json']?(json_decode((string)$row['features_json'],true)?:null):null;
 if($cur===null){
   /* Ab tak koi hadd set nahi thi (= sab allowed). FBR band karna hai to
      poori list banani paregi, warna baaki modules bhi band ho jayenge. */
   $mq=$p->prepare("SELECT module_key FROM platform_modules
                     WHERE is_active=1 AND industry_code IN (?, 'COMMON')");
   $mq->execute([strtoupper((string)($row['industry_code']?:'RESTAURANT'))]);
   $cur=array_column($mq->fetchAll(),'module_key');
 }
 $cur=array_values(array_unique(array_filter($cur,fn($k)=>$k!=='fbr')));
 if($on)$cur[]='fbr';
 $p->prepare("UPDATE tenants SET features_json=?,updated_at=NOW(6) WHERE id=?")
   ->execute([json_encode(array_values($cur)),$tid]);
 \Aio\Services\AdminData::audit('console',$tid,$on?'FBR_ENABLED':'FBR_DISABLED','FBR '.($on?'enabled':'band').' done');
 ok(['enabled'=>$on,'modules'=>count($cur),
     'message'=>'FBR '.($on?'enabled':'band').' done. It takes effect on the offline node at the next sync.']);

case 'sa-errors':needSuper();
 ok(['rows'=>\Aio\Services\ErrorLog::recent([
       'tenant_id'=>(string)($_GET['tenant_id']??''),
       'level'=>(string)($_GET['level']??''),
       'q'=>(string)($_GET['q']??''),
       'show_resolved'=>!empty($_GET['resolved']),
       'limit'=>(int)($_GET['limit']??200),
     ]),'counts'=>\Aio\Services\ErrorLog::counts()]);

case 'sa-error-resolve':needSuper();$d=body();
 $id=(string)($d['id']??''); if($id==='')fail('id is required');
 ok(['done'=>\Aio\Services\ErrorLog::resolve($id,(bool)($d['resolve']??true))]);

case 'client-error':needLogin();$d=body();
 /* Browser mein girne wala JS. Yahi wo qism hai jo sab se zyada chhupti
    hai: screen khali ho jati hai, cashier samajhta hai "software kharab
    hai", aur wajah sirf us ke browser console mein hoti hai jahan koi
    nahi dekhta. */
 \Aio\Services\ErrorLog::fromClient($d);
 ok([]);

case 'sa-usage':needSuper();
 ok(['usage'=>\Aio\Services\Usage::report((int)($_GET['days']??30)),
     'days'=>(int)($_GET['days']??30)]);

case 'sa-usage-daily':needSuper();
 $tid=(string)($_GET['tenant_id']??''); if($tid==='')fail('tenant_id is required');
 ok(['daily'=>\Aio\Services\Usage::daily($tid,(int)($_GET['days']??30))]);

case 'sa-console-help':needSuper();
 /* Commands ki fehrist wahin se aati hai jahan se console khud parhta
    hai — do jagah list rakhne se wo hamesha aage peeche ho jati hai. */
 ok(['help'=>\Aio\Services\AdminConsole::run('help',(string)(Platform::superUser()['email']??'super'))]);

case 'sa-fbr-status':needSuper();
 $tid=(string)($_GET['tenant_id']??''); if($tid==='')fail('tenant_id is required');
 $q=DB::pdo()->prepare("SELECT features_json FROM tenants WHERE id=? LIMIT 1");
 $q->execute([$tid]); $fj=$q->fetchColumn();
 $f=$fj?(json_decode((string)$fj,true)?:null):null;
 ok(['enabled'=>($f===null)?true:in_array('fbr',$f,true),'unrestricted'=>($f===null)]);

/* ============================================================
   V160 — OWNER KE PORTAL KA DATA.

   Teen pehre, isi tarteeb se (wahi jo router par bhi lagte hain —
   API ko bhi khud apni hifazat karni hoti hai, kyunke koi bhi seedha
   `/api.php?action=…` chala sakta hai):
     1. login
     2. super admin ne is property ko diya hai
     3. malik ya manager
   ============================================================ */
case 'owner-mobile-boot':needLogin();
 if(!Auth::ownerMobile())fail('Owner app is not switched on for this business.',403);
 if(!Auth::isManager())fail('Only the owner or a manager can open this.',403);
 ok(['boot'=>\Aio\Services\OwnerMobile::boot()]);

case 'owner-mobile-sale':needLogin();
 /* Arsa badalne par sirf yehi hissa dobara aata hai — poora portal
    nahi. Phone ke internet par chhoti request ka matlab kam intezar. */
 if(!Auth::ownerMobile())fail('Owner app is not switched on for this business.',403);
 if(!Auth::isManager())fail('Only the owner or a manager can open this.',403);
 ok(['sale'=>\Aio\Services\OwnerMobile::sale((int)($_GET['days']??30))]);

case 'owner-mobile-day':needLogin();
 /* V194 — kal ka poora din (owner app ka "Yesterday" switch). Sirf
    parhna; wahi pabandiyan jo owner-mobile-boot par hain. Abhi sirf
    "yesterday" — koi aur din maanga jaye to inkaar. */
 if(!Auth::ownerMobile())fail('Owner app is not switched on for this business.',403);
 if(!Auth::isManager())fail('Only the owner or a manager can open this.',403);
 if(($_GET['day']??'')!=='yesterday')fail('Unknown day.',400);
 ok(['day'=>\Aio\Services\OwnerMobile::yesterday()]);

case 'owner-mobile-watch':needLogin();
 /* Poore portal mein yehi ek cheez likhti hai: kis item par nazar
    rakhni hai. Stock ki qty ya koi raqam yahan se nahi badalti. */
 if(!Auth::ownerMobile())fail('Owner app is not switched on for this business.',403);
 if(!Auth::isManager())fail('Only the owner or a manager can do this.',403);
 $d=body();
 try{ $r=\Aio\Services\OwnerMobile::watch((string)($d['id']??''),(bool)($d['on']??false)); }
 catch(Throwable $e){ fail($e->getMessage(),422); }
 Audit::log($r['watch']?'STOCK_WATCH_ON':'STOCK_WATCH_OFF','inventory',['label'=>$r['name']]);
 ok($r);

case 'sa-owner-mobile-status':needSuper();
 /* ============================================================
    V160 — OWNER KA MOBILE PORTAL: kis property ko mila hai.

    FBR ke bar-aks yahan "khali features = sab allowed" wala qanoon
    NAHI chalta. Yeh cheez super admin ek ek property ko soch samajh
    kar deta hai, is liye khula sirf tab hai jab `owner_mobile` saaf
    likha ho. (Wahi shart Auth::ownerMobile() mein bhi hai — ek hi
    jagah sach, do jagah nahi.)
    ============================================================ */
 $tid=(string)($_GET['tenant_id']??''); if($tid==='')fail('tenant_id is required');
 $q=DB::pdo()->prepare("SELECT features_json,slug,name FROM tenants WHERE id=? LIMIT 1");
 $q->execute([$tid]); $row=$q->fetch(); if(!$row)fail('Business not found',404);
 $f=$row['features_json']?(json_decode((string)$row['features_json'],true)?:null):null;
 $base=rtrim((string)(cfg('app.base_url')?:''),'/');
 ok(['enabled'=>is_array($f)&&in_array('owner_mobile',$f,true),
     'slug'=>(string)$row['slug'],'name'=>(string)$row['name'],
     'link'=>$base.'/m'.($row['slug']?('?b='.rawurlencode((string)$row['slug'])):'')]);

case 'sa-owner-mobile-toggle':needSuper();
 $d=body();
 $tid=(string)($d['tenant_id']??''); if($tid==='')fail('tenant_id is required');
 $on=(bool)($d['enabled']??false);
 $p=DB::pdo();
 $q=$p->prepare("SELECT features_json,industry_code,slug FROM tenants WHERE id=? LIMIT 1");
 $q->execute([$tid]); $row=$q->fetch(); if(!$row)fail('Business not found',404);
 $cur=$row['features_json']?(json_decode((string)$row['features_json'],true)?:null):null;
 if($cur===null){
   /* Ab tak koi hadd set nahi thi (= sab modules allowed). Agar hum
      seedha sirf ["owner_mobile"] likh dein to is business ke BAQI
      SAARE modules band ho jayenge. Is liye pehle poori mojooda list
      banate hain, phir us mein yeh ek cheez jorte hain. */
   $mq=$p->prepare("SELECT module_key FROM platform_modules
                     WHERE is_active=1 AND industry_code IN (?, 'COMMON')");
   $mq->execute([strtoupper((string)($row['industry_code']?:'RESTAURANT'))]);
   $cur=array_column($mq->fetchAll(),'module_key');
 }
 $cur=array_values(array_unique(array_filter($cur,fn($k)=>$k!=='owner_mobile')));
 if($on)$cur[]='owner_mobile';
 $p->prepare("UPDATE tenants SET features_json=?,updated_at=NOW(6) WHERE id=?")
   ->execute([json_encode(array_values($cur)),$tid]);
 Audit::log($on?'OWNER_APP_ON':'OWNER_APP_OFF','platform',['label'=>$tid]);
 $base=rtrim((string)(cfg('app.base_url')?:''),'/');
 ok(['enabled'=>$on,
     'link'=>$base.'/m'.($row['slug']?('?b='.rawurlencode((string)$row['slug'])):''),
     'message'=>$on?'Owner app switched on':'Owner app switched off']);

/* V227 — Super Admin: Excel export of Stock on Hand, per RETAIL business. Off unless switched on here. */
case 'sa-stock-export-status':needSuper();
 $tid=(string)($_GET['tenant_id']??''); if($tid==='')fail('tenant_id is required');
 $q=DB::pdo()->prepare("SELECT features_json,industry_code,COALESCE(display_name,name) nm FROM tenants WHERE id=? LIMIT 1");
 $q->execute([$tid]); $row=$q->fetch(); if(!$row)fail('Business not found',404);
 if(strtoupper((string)$row['industry_code'])!=='RETAIL')fail('Only for retail businesses');
 $f=$row['features_json']?(json_decode((string)$row['features_json'],true)?:null):null;
 ok(['enabled'=>is_array($f)&&in_array('stock_export',$f,true),'name'=>(string)$row['nm']]);
case 'sa-stock-export-toggle':needSuper();
 $d=body(); $tid=(string)($d['tenant_id']??''); if($tid==='')fail('tenant_id is required');
 $on=(bool)($d['enabled']??false); $p=DB::pdo();
 $q=$p->prepare("SELECT features_json,industry_code FROM tenants WHERE id=? LIMIT 1");
 $q->execute([$tid]); $row=$q->fetch(); if(!$row)fail('Business not found',404);
 if(strtoupper((string)$row['industry_code'])!=='RETAIL')fail('Only for retail businesses');
 $cur=$row['features_json']?(json_decode((string)$row['features_json'],true)?:null):null;
 if($cur===null){
   /* No limit set yet (= all modules). Writing only ["stock_export"] would switch every other module off,
      so the full current list is written first (same as the owner app switch). */
   $mq=$p->prepare("SELECT module_key FROM platform_modules WHERE is_active=1 AND industry_code IN ('RETAIL','COMMON')");
   $mq->execute(); $cur=array_column($mq->fetchAll(),'module_key');
 }
 $cur=array_values(array_unique(array_filter($cur,fn($k)=>$k!=='stock_export')));
 if($on)$cur[]='stock_export';
 $p->prepare("UPDATE tenants SET features_json=?,updated_at=NOW(6) WHERE id=?")->execute([json_encode(array_values($cur)),$tid]);
 Audit::log($on?'STOCK_EXPORT_ON':'STOCK_EXPORT_OFF','platform',['label'=>$tid]);
 ok(['enabled'=>$on,'message'=>$on?'Excel export switched on':'Excel export switched off']);
case 'sa-features-get':
 /* ============================================================
    V141 — features ab GROUPS ki shakal mein jate hain.

    Pehle yahan se `platform_modules` ki poori 39-row fehrist jati thi,
    bila industry ka farq. Do kharabiyan is se nikalti thin:
      - Supermarket ke features safhe par KDS / Tables / Recipe jaise
        restaurant ke modules nazar aate the (jo us business mein chal
        hi nahi sakte).
      - Fehrist bey-tarteeb thi: customer ke left menu ki headings
        (OPERATIONS, INVENTORY & MENU...) se koi rishta nahi tha, is
        liye "kis heading ke neeche se kya hide hua" dekhna mushkil.

    Ab tenant ka industry dekh kar `ModuleGroups` wahi tarteeb aur wahi
    headings lauta ta hai jo us business ke sidebar mein hain.
    ============================================================ */
 needSuper();$tid=(string)($_GET['tenant_id']??'');if($tid==='')fail('tenant_id is required');
 $p=DB::pdo();$q=$p->prepare("SELECT features_json,industry_code,COALESCE(display_name,name) nm FROM tenants WHERE id=? LIMIT 1");$q->execute([$tid]);
 $row=$q->fetch();if(!$row)fail('Business not found');
 $sel=$row['features_json']?(json_decode((string)$row['features_json'],true)?:[]):null;
 $ind=strtoupper((string)($row['industry_code']?:'RESTAURANT'));
 $groups=\Aio\Services\ModuleGroups::forIndustry($ind);
 /* Purani saved list mein doosri industry ki keys reh sakti hain (jab
    yeh safha sab modules dikhata tha). Woh nuqsan nahi karti — gate
    pehle industry par lagta hai — magar count sahi dikhane ke liye
    sirf wahi keys ginte hain jo is industry mein waqai maujood hain. */
 $valid=\Aio\Services\ModuleGroups::keysFor($ind);
 ok(['groups'=>$groups,'selected'=>$sel,'industry'=>$ind,'business'=>(string)$row['nm'],
     'always_on'=>\Aio\Services\ModuleGroups::ALWAYS_ON,
     'working'=>\Aio\Services\ModuleGroups::workingKeys($ind),
     'valid'=>$valid,
     /* Purana client (cached super_admin.html) `modules` parhta hai —
        us ko bhi flat list mil jaye, warna wo khali safha dikhayega. */
     'modules'=>array_map(function($k)use($ind){return ['module_key'=>$k,'title'=>$k];},$valid)]);

case 'sa-features-save':
 needSuper();$d=body();$tid=(string)($d['tenant_id']??'');if($tid==='')fail('tenant_id is required');
 $q=DB::pdo()->prepare("SELECT industry_code FROM tenants WHERE id=? LIMIT 1");$q->execute([$tid]);
 $ind=strtoupper((string)($q->fetchColumn()?:'RESTAURANT'));
 $f=is_array($d['features']??null)?array_values(array_unique(array_map('strval',$d['features']))):[];
 /* Sirf is industry ki asli keys mehfooz hon — client se aayi koi
    ajnabi key chup chaap store na ho jaye. */
 $valid=\Aio\Services\ModuleGroups::keysFor($ind);
 $f=array_values(array_intersect($f,$valid));
 /* V227 — the retail "Excel export" switch is not a menu module: keep it as it was. */
 $keepExp=false;
 if($ind==='RETAIL'){ $kq=DB::pdo()->prepare("SELECT features_json FROM tenants WHERE id=? LIMIT 1"); $kq->execute([$tid]);
   $kf=json_decode((string)$kq->fetchColumn(),true); $keepExp=is_array($kf)&&in_array('stock_export',$kf,true); }
 if($keepExp&&!$f)$f=$valid;
 if($keepExp)$f[]='stock_export';
 /* Dashboard hamesha shamil — warna customer login ke baad kisi safhe
    par nahi utarta aur sidebar ka ghar ka link toot jata hai. */
 if($f)foreach(\Aio\Services\ModuleGroups::ALWAYS_ON as $k)if(!in_array($k,$f,true))$f[]=$k;
 DB::pdo()->prepare("UPDATE tenants SET features_json=?,updated_at=NOW(6) WHERE id=?")->execute([$f?json_encode($f):null,$tid]);
 /* Offline node ko kuch bhejna nahi parta: har sync run ke handshake
    (`sync-schema`) mein `features` aati hain aur `Sync::pullFeatures()`
    wahan `tenants.features_json` likh deta hai. Yani agli sync par node
    ka left menu bhi khud ba khud theek ho jata hai. */
 ok(['count'=>count($f),'all'=>!$f]);

case 'sa-wa-get':needSuper();$tid=(string)($_GET['tenant_id']??'');if($tid==='')fail('tenant_id is required');$q=DB::pdo()->prepare("SELECT wa_api_url,wa_api_key,wa_events_json FROM tenants WHERE id=?");$q->execute([$tid]);$r=$q->fetch()?:[];ok(['wa'=>['url'=>$r['wa_api_url']??'','key'=>$r['wa_api_key']??'','events'=>$r['wa_events_json']?(json_decode((string)$r['wa_events_json'],true)?:[]):[]]]);
case 'sa-wa-save':needSuper();$d=body();$tid=(string)($d['tenant_id']??'');if($tid==='')fail('tenant_id is required');$ev=is_array($d['events']??null)?array_values(array_map('strval',$d['events'])):[];DB::pdo()->prepare("UPDATE tenants SET wa_api_url=?,wa_api_key=?,wa_events_json=?,updated_at=NOW(6) WHERE id=?")->execute([trim((string)($d['url']??''))?:null,trim((string)($d['key']??''))?:null,json_encode($ev),$tid]);ok(['events'=>count($ev)]);
case 'sa-wa-test':needSuper();$d=body();$url=rtrim(trim((string)($d['url']??'')),'/');$key=trim((string)($d['key']??''));if($url===''||$key==='')fail('URL and API key required');$ctx=stream_context_create(['http'=>['method'=>'GET','timeout'=>8,'header'=>"x-api-key: $key\r\nContent-Type: application/json\r\n",'ignore_errors'=>true]]);$raw=@file_get_contents($url.'/api/status',false,$ctx);if($raw===false)fail('Could not connect - please check the URL');ok(['status'=>json_decode($raw,true)?:$raw]);
case 'sa-dashboard':needSuper();$p=DB::pdo();
 /* V151 — jin ki expiry 3 din mein hai un ka parcha yahin ban jata hai.
    Alag cron ki zaroorat nahi: console khulte hi ho jata hai, aur
    `scripts/run_invoicing.php` se bhi chalaya ja sakta hai. */
 try{\Aio\Services\InvoiceService::runAutoInvoicing();}catch(Throwable $e){}$n=function($sql,$a=[])use($p){$q=$p->prepare($sql);$q->execute($a);return (int)$q->fetchColumn();};
$out=['businesses'=>$n("SELECT COUNT(*) FROM tenants WHERE slug IS NOT NULL AND deleted_at IS NULL"),
 'active'=>$n("SELECT COUNT(*) FROM tenants WHERE slug IS NOT NULL AND status='ACTIVE' AND deleted_at IS NULL"),
 'suspended'=>$n("SELECT COUNT(*) FROM tenants WHERE status='SUSPENDED' AND deleted_at IS NULL"),
 'branches'=>$n("SELECT COUNT(*) FROM sites WHERE deleted_at IS NULL"),
 'users'=>$n("SELECT COUNT(*) FROM users WHERE deleted_at IS NULL")];
$rq=$p->prepare("SELECT COALESCE(SUM(amount),0) FROM subscription_payments WHERE paid_at>=DATE_FORMAT(CURDATE(),'%Y-%m-01')");$rq->execute();$out['revenue_mtd']=(float)$rq->fetchColumn();
$rq2=$p->prepare("SELECT COALESCE(SUM(amount),0) FROM subscription_payments");$rq2->execute();$out['revenue_total']=(float)$rq2->fetchColumn();
$ren=$p->query("SELECT t.id,t.name,t.slug,t.status,s.expiry_date,s.amount,DATEDIFF(s.expiry_date,CURDATE()) days FROM tenants t JOIN tenant_subscriptions s ON s.id=(SELECT s2.id FROM tenant_subscriptions s2 WHERE s2.tenant_id=t.id COLLATE utf8mb4_unicode_ci ORDER BY s2.created_at DESC LIMIT 1) WHERE t.deleted_at IS NULL AND s.expiry_date IS NOT NULL AND DATEDIFF(s.expiry_date,CURDATE())<=30 ORDER BY s.expiry_date")->fetchAll();
$out['renewals']=$ren;
$pay=$p->query("SELECT sp.amount,sp.method,sp.paid_at,t.name FROM subscription_payments sp JOIN tenants t ON t.id=sp.tenant_id COLLATE utf8mb4_unicode_ci ORDER BY sp.paid_at DESC LIMIT 8")->fetchAll();
$out['recent_payments']=$pay;
ok(['dash'=>$out]);
/* ============ SUPER ADMIN: BACKUP / RESET / IMPORT ============ */
case 'sa-backup':needSuper();
 $tid=(string)($_GET['tenant_id']??'');if($tid==='')fail('tenant_id is required');
 $scope=strtoupper((string)($_GET['scope']??'FULL'));if(!in_array($scope,['MASTER','FULL'],true))$scope='FULL';
 $p=DB::pdo();$q=$p->prepare("SELECT slug,name FROM tenants WHERE id=?");$q->execute([$tid]);$t=$q->fetch();
 if(!$t)fail('Business not found',404);
 $b=\Aio\Services\AdminData::backup($tid,$scope);
 $file='backup_'.preg_replace('/[^A-Za-z0-9]/','',(string)$t['slug']).'_'.$scope.'_'.date('Ymd_Hi').'.json';
 $p->prepare("INSERT INTO admin_backups(id,tenant_id,scope,file_name,tables_count,rows_count,size_bytes,checksum,created_by,created_at)
              VALUES(?,?,?,?,?,?,?,?,?,NOW(6))")
   ->execute([uuid(),$tid,$scope,$file,$b['meta']['tables'],$b['meta']['rows'],$b['meta']['bytes'],$b['meta']['checksum'],
              (string)(Platform::superUser()['email']??'super'),]);
 \Aio\Services\AdminData::audit((string)(Platform::superUser()['email']??'super'),$tid,'BACKUP',
   $scope.' - '.$b['meta']['tables'].' tables, '.$b['meta']['rows'].' rows');
 while(ob_get_level())ob_end_clean();
 header('Content-Type: application/json');
 header('Content-Disposition: attachment; filename="'.$file.'"');
 header('Content-Length: '.strlen($b['json']));
 echo $b['json'];exit;

case 'sa-backup-list':needSuper();
 $tid=(string)($_GET['tenant_id']??'');
 $q=DB::pdo()->prepare("SELECT scope,file_name,tables_count,rows_count,size_bytes,created_by,created_at
                          FROM admin_backups WHERE tenant_id=? ORDER BY created_at DESC LIMIT 20");
 $q->execute([$tid]);ok(['backups'=>$q->fetchAll()]);

case 'sa-factory-reset':needSuper();$d=body();
 $tid=(string)($d['tenant_id']??'');if($tid==='')fail('tenant_id is required');
 $mode=strtoupper((string)($d['mode']??'TXN'));if(!in_array($mode,['TXN','FULL'],true))$mode='TXN';
 $p=DB::pdo();$q=$p->prepare("SELECT name,slug FROM tenants WHERE id=?");$q->execute([$tid]);$t=$q->fetch();
 if(!$t)fail('Business not found',404);
 /* Hifazat 1: business ka naam type karna zaroori */
 if(trim((string)($d['confirm_name']??''))!==trim((string)$t['name']))
   fail('Type the exact business name to confirm: '.$t['name'],422);
 /* Hifazat 2: pichle 1 ghante mein backup liya gaya ho */
 $bq=$p->prepare("SELECT COUNT(*) FROM admin_backups WHERE tenant_id=? AND created_at>=DATE_SUB(NOW(),INTERVAL 1 HOUR)");
 $bq->execute([$tid]);
 if(!(int)$bq->fetchColumn())fail('Download a backup first - reset is only allowed within 1 hour of a backup.',422);
 $res=\Aio\Services\AdminData::factoryReset($tid,$mode);
 \Aio\Services\AdminData::audit((string)(Platform::superUser()['email']??'super'),$tid,'FACTORY_RESET',
   $mode.' - '.$res['total'].' rows deleted from '.count($res['deleted']).' tables');
 ok(['mode'=>$mode,'deleted'=>$res['deleted'],'total'=>$res['total'],
     'tables'=>count($res['deleted']),'kept_admin'=>$res['kept_admin']]);

case 'sa-console':needSuper();$d=body();
 $cmd=(string)($d['cmd']??'');
 /* Console ka jawab HAMESHA JSON hona is required. Pehle koi PHP fatal ya
    timeout aata to browser ko HTML/khali response milta aur wo sirf
    "Request failed" dikhata — asli wajah kahin nazar hi nahi aati thi. */
 @set_time_limit(180);
 register_shutdown_function(function(){
   $e=error_get_last();
   if($e&&in_array($e['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR],true)){
     if(!headers_sent())header('Content-Type: application/json');
     echo json_encode(['ok'=>true,'lines'=>[
       ['t'=>'e','v'=>'Server error: '.substr((string)$e['message'],0,300)],
       ['t'=>'d','v'=>basename((string)$e['file']).':'.$e['line']],
     ]]);
   }
 });
 try{
   ok(\Aio\Services\AdminConsole::run($cmd,(string)(Platform::superUser()['email']??'super')));
 }catch(Throwable $e){
   ok(['lines'=>[
     ['t'=>'e','v'=>'Error: '.substr($e->getMessage(),0,300)],
     ['t'=>'d','v'=>basename($e->getFile()).':'.$e->getLine()],
   ]]);
 }

case 'sa-business-delete':needSuper();$d=body();
 $tid=(string)($d['tenant_id']??'');if($tid==='')fail('tenant_id is required');
 $p=DB::pdo();$q=$p->prepare("SELECT name,slug FROM tenants WHERE id=?");$q->execute([$tid]);$t=$q->fetch();
 if(!$t)fail('Business not found',404);
 if(trim((string)($d['confirm_name']??''))!==trim((string)$t['name']))
   fail('Type the exact business name to confirm: '.$t['name'],422);
 $r=\Aio\Services\AdminData::deleteBusiness($tid);
 \Aio\Services\AdminData::audit((string)(Platform::superUser()['email']??'super'),null,'DELETE_BUSINESS',
   $t['name'].' ('.$t['slug'].') - '.$r['total'].' rows from '.count($r['deleted']).' tables');
 ok(['deleted'=>$r['deleted'],'total'=>$r['total'],'tables'=>count($r['deleted'])]);

case 'sa-import-inspect':needSuper();
 $raw=file_get_contents('php://input');
 $d=json_decode($raw,true);
 $file=is_array($d)?(string)($d['file']??''):'';
 if($file==='')fail('No file content received');
 ok(\Aio\Services\AdminData::inspect($file));

case 'sa-import-run':needSuper();
 $raw=file_get_contents('php://input');$d=json_decode($raw,true);
 if(!is_array($d))fail('Bad request');
 $tid=(string)($d['tenant_id']??'');if($tid==='')fail('tenant_id is required');
 $file=(string)($d['file']??'');if($file==='')fail('No file content received');
 /* ============================================================
    V241 — DOOSRE BUSINESS KI FILE = HAMESHA COPY (NAYI IDs).

    28 Dec: GT Road ki file Demo Restaurant mein "Update" se import hui.
    Purana import row ko us ki id se dhoondta tha — row GT Road ki thi,
    phir bhi tenant_id Demo kar diya. GT Road ke 199 rows Demo ke ho gaye,
    GT Road ke users/menu 0, aur us ke shop PC ki push reject hoti rahi.
    Ab file kisi aur business ki ho to DataCopy chalta hai: nayi ids,
    rishte jore hue, asal business ko koi haath nahi. "preview":true =
    sirf ginti (transaction rollback).
    ============================================================ */
 $bk=json_decode($file,true);
 if(!is_array($bk)||($bk['format']??'')!=='smartpos-backup')fail('This is not a SmartPOS backup file.');
 $fromBiz=(string)($bk['business']['id']??'');
 if($fromBiz!==''&&$fromBiz!==$tid){
   try{$r=\Aio\Services\DataCopy::fromBackup($bk,$tid,!empty($d['preview']));}catch(Throwable $e){fail($e->getMessage());}
   if(empty($d['preview'])){
     $p=DB::pdo();$sq=$p->prepare("SELECT id FROM sites WHERE tenant_id=? ORDER BY created_at LIMIT 1");$sq->execute([$tid]);$sid=$sq->fetchColumn()?:null;
     $p->prepare("INSERT INTO admin_imports(id,tenant_id,site_id,source,file_name,tables_json,rows_inserted,rows_updated,rows_skipped,status,error_text,created_by,created_at)
                  VALUES(?,?,?,'COPY',?,?,?,?,?,?,?,?,NOW(6))")
       ->execute([uuid(),$tid,$sid,(string)($d['file_name']??'backup.json'),json_encode($r['per_table']),$r['inserted'],$r['updated'],$r['skipped']+$r['linked'],
                  $r['errors']?'PARTIAL':'OK',$r['errors']?substr(implode(' | ',$r['errors']),0,480):null,(string)(Platform::superUser()['email']??'super')]);
     \Aio\Services\AdminData::audit((string)(Platform::superUser()['email']??'super'),$tid,'COPY',
       'from file of '.(string)($bk['business']['name']??'?').': inserted '.$r['inserted'].', updated '.$r['updated'].', linked '.$r['linked']);
   }
   $r['copy']=true;$r['from']=(string)($bk['business']['name']??'');
   ok($r);
 }
 $mode=strtoupper((string)($d['mode']??'SKIP'));if(!in_array($mode,['SKIP','UPDATE'],true))$mode='SKIP';
 $only=is_array($d['only']??null)?array_map('strval',$d['only']):[];
 $p=DB::pdo();$sq=$p->prepare("SELECT id FROM sites WHERE tenant_id=? ORDER BY created_at LIMIT 1");
 $sq->execute([$tid]);$sid=$sq->fetchColumn()?:null;
 $r=\Aio\Services\AdminData::importBackup($file,$tid,$sid?:null,$mode,$only);
 if(empty($r['ok']))fail((string)($r['message']??'Import failed'));
 $p->prepare("INSERT INTO admin_imports(id,tenant_id,site_id,source,file_name,tables_json,rows_inserted,rows_updated,rows_skipped,status,error_text,created_by,created_at)
              VALUES(?,?,?,'BACKUP',?,?,?,?,?,?,?,?,NOW(6))")
   ->execute([uuid(),$tid,$sid?:null,(string)($d['file_name']??'backup.json'),
              json_encode($r['per_table']),$r['inserted'],$r['updated'],$r['skipped'],
              $r['errors']?'PARTIAL':'OK',
              $r['errors']?substr(implode(' | ',$r['errors']),0,480):null,
              (string)(Platform::superUser()['email']??'super')]);
 \Aio\Services\AdminData::audit((string)(Platform::superUser()['email']??'super'),$tid,'IMPORT',
   'inserted '.$r['inserted'].', updated '.$r['updated'].', skipped '.$r['skipped']);
 ok($r);

case 'sa-copy-data':needSuper();$d=body();
 /* V241 — Business A ka master data business B mein COPY (file ke baghair).
    Menu, categories, inventory items, recipes, suppliers, customers, tables,
    printers, payment methods. Users / roles / bills / stock nahi. */
 $from=(string)($d['from_tenant_id']??'');$to=(string)($d['to_tenant_id']??'');$pv=!empty($d['preview']);
 try{$r=\Aio\Services\DataCopy::fromBusiness($from,$to,$pv);}catch(Throwable $e){fail($e->getMessage());}
 if(!$pv){
   $nq=DB::pdo()->prepare("SELECT name FROM tenants WHERE id=?");$nq->execute([$from]);$fn=(string)($nq->fetchColumn()?:'?');
   \Aio\Services\AdminData::audit((string)(Platform::superUser()['email']??'super'),$to,'COPY',
     'from '.$fn.': inserted '.$r['inserted'].', updated '.$r['updated'].', linked '.$r['linked']);
 }
 ok($r);

case 'sa-import-repair':needSuper();
 /* V241 — galat Import (V240 tak) ki rows wapas asal business mein. Dekhen ImportRepair. */
 $raw=file_get_contents('php://input');$d=json_decode($raw,true);
 if(!is_array($d))fail('Bad request');
 $bk=json_decode((string)($d['file']??''),true);if(!is_array($bk))fail('No file content received');
 $into=(string)($d['into_tenant_id']??'');if($into==='')fail('Choose the business the file was imported into');
 $by=(string)(Platform::superUser()['email']??'super');
 try{$r=\Aio\Services\ImportRepair::run($bk,$into,!empty($d['preview']),$by);}catch(Throwable $e){fail($e->getMessage());}
 if(empty($d['preview']))\Aio\Services\AdminData::audit($by,(string)($bk['business']['id']??''),'IMPORT_REPAIR',
   $r['moved'].' row(s) back from '.$r['from'].'; shop PC asked to resend since '.$r['resend_since']);
 ok($r);

case 'sa-import-list':needSuper();
 $tid=(string)($_GET['tenant_id']??'');
 $q=DB::pdo()->prepare("SELECT source,file_name,rows_inserted,rows_updated,rows_skipped,status,error_text,created_by,created_at
                          FROM admin_imports WHERE tenant_id=? ORDER BY created_at DESC LIMIT 20");
 $q->execute([$tid]);ok(['imports'=>$q->fetchAll()]);

case 'sa-audit':needSuper();
 $tid=(string)($_GET['tenant_id']??'');
 $p=DB::pdo();
 if($tid!==''){$q=$p->prepare("SELECT actor,action,detail,ip,created_at FROM admin_audit WHERE tenant_id=? ORDER BY created_at DESC LIMIT 50");$q->execute([$tid]);}
 else{$q=$p->prepare("SELECT a.actor,a.action,a.detail,a.ip,a.created_at,t.name business
                        FROM admin_audit a LEFT JOIN tenants t ON t.id=a.tenant_id
                       ORDER BY a.created_at DESC LIMIT 50");$q->execute();}
 ok(['audit'=>$q->fetchAll()]);

case 'sa-sync-monitor':needSuper();
 $p=DB::pdo();
 $n=$p->query("SELECT n.node_code,n.machine_fingerprint ip,n.app_version,n.last_seen_at,n.status,t.name business
                 FROM sync_nodes n LEFT JOIN tenants t ON t.id=n.tenant_id
                ORDER BY n.last_seen_at DESC LIMIT 30")->fetchAll();
 $a=$p->query("SELECT COUNT(*) transfers,COALESCE(SUM(rows_count),0) rows_total
                 FROM sync_activity WHERE created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY)")->fetch();
 $f=$p->query("SELECT t.name business,s.table_name,s.rows_count,s.note,s.created_at
                 FROM sync_activity s LEFT JOIN tenants t ON t.id=s.tenant_id
                WHERE s.status IN ('FAILED','REJECTED') ORDER BY s.created_at DESC LIMIT 20")->fetchAll();
 ok(['nodes'=>$n,'today'=>$a,'failures'=>$f]);

case 'sa-password-change':needSuper();$d=body();$cur=(string)($d['current']??'');$new=(string)($d['new']??'');if(strlen($new)<8)fail('New password must be at least 8 characters.');$p=DB::pdo();$q=$p->prepare("SELECT password_hash FROM platform_users WHERE id=? LIMIT 1");$q->execute([Platform::superUser()['id']]);$h=$q->fetchColumn();if(!$h||!password_verify($cur,$h))fail('Current password is incorrect.',401);$p->prepare("UPDATE platform_users SET password_hash=?,updated_at=NOW(6) WHERE id=?")->execute([password_hash($new,PASSWORD_DEFAULT),Platform::superUser()['id']]);ok(['message'=>'Password changed.']);
case 'sa-business-suspend':needSuper();$d=body();$tid=(string)($d['tenant_id']??'');if($tid==='')fail('tenant_id is required');$p=DB::pdo();$p->prepare("UPDATE tenants SET status='SUSPENDED',updated_at=NOW(6) WHERE id=?")->execute([$tid]);$p->prepare("UPDATE tenant_subscriptions SET status='SUSPENDED',updated_at=NOW(6) WHERE tenant_id=? AND status='ACTIVE'")->execute([$tid]);ok(['message'=>'Business suspended.']);
case 'sa-business-activate':needSuper();$d=body();$tid=(string)($d['tenant_id']??'');if($tid==='')fail('tenant_id is required');$p=DB::pdo();
 /* V149 — status ACTIVE kar dena kaafi nahi tha.
    Agar `expiry_date` guzar chuki ho to customer phir bhi block rehta
    hai (Licence::shape expiry dekhti hai, status nahi). Super Admin ko
    lagta "activate kar diya", aur customer udhar phansa rehta — aur
    dono taraf koi paighaam nahi. Ab saaf mana: nayi tareekh do. */
 $qx=$p->prepare("SELECT expiry_date FROM tenant_subscriptions WHERE tenant_id=? ORDER BY created_at DESC LIMIT 1");
 $qx->execute([$tid]);$curExp=(string)($qx->fetchColumn()?:'');
 $newExp=trim((string)($d['expiry_date']??''));
 $effExp=$newExp!==''?$newExp:$curExp;
 if($effExp!=='' && substr($effExp,0,10) < date('Y-m-d'))
   fail('This subscription expired on '.substr($effExp,0,10).'. Give a new expiry date (or use Renew) — otherwise the customer stays blocked.');$p->prepare("UPDATE tenants SET status='ACTIVE',updated_at=NOW(6) WHERE id=?")->execute([$tid]);$p->prepare("UPDATE tenant_subscriptions SET status='ACTIVE',updated_at=NOW(6) WHERE tenant_id=? AND status='SUSPENDED'")->execute([$tid]);$exp=trim((string)($d['expiry_date']??''));if($exp!==''){$p->prepare("UPDATE tenant_subscriptions SET expiry_date=?,updated_at=NOW(6) WHERE tenant_id=? ORDER BY created_at DESC LIMIT 1")->execute([$exp,$tid]);}ok(['message'=>'Business activated.']);
/* V217 — aik hotel ka menu doosre hotel mein copy (sirf restaurant).
   Source sirf parha jata hai; MenuCopy dekhein. */
case 'sa-menu-copy-sources':needSuper();
 ok(['sites'=>\Aio\Services\MenuCopy::sources()]);

case 'sa-menu-copy-preview':needSuper();$d=body();
 try{ ok(['preview'=>\Aio\Services\MenuCopy::preview((string)($d['from_site']??''),(string)($d['to_site']??''))]); }
 catch(Throwable $e){ fail($e->getMessage()); }

case 'sa-menu-copy-run':needSuper();$d=body();
 try{
   $r=\Aio\Services\MenuCopy::copy((string)($d['from_site']??''),(string)($d['to_site']??''),!empty($d['pictures']));
   $q=DB::pdo()->prepare("SELECT tenant_id FROM sites WHERE id=?");$q->execute([(string)$d['to_site']]);
   \Aio\Services\AdminData::audit((string)(Platform::superUser()['email']??'super'),(string)$q->fetchColumn(),'MENU_COPY',
     'from '.$r['from'].': '.$r['categories_new'].' categories, '.$r['items_new'].' items, '.$r['items_skipped'].' skipped');
   ok(['result'=>$r]);
 }catch(Throwable $e){ fail($e->getMessage()); }

case 'sa-demo-list':needSuper();
 /* Kaunse business types ka demo pehle se maujood hai. UI isi se
    batata hai ke kis par "Create" aur kis par "Open" dikhana hai. */
 $types=[
   ['code'=>'RESTAURANT','name'=>'Restaurant','desc'=>'Menu, tables, KDS, riders and customers'],
   ['code'=>'RETAIL','name'=>'Supermarket / Retail','desc'=>'Barcode products, scale items, batch expiry and credit accounts'],
 ];
 $p=DB::pdo();
 $base=rtrim((string)cfg('app.base_url'),'/');
 foreach($types as &$t){
   $q=$p->prepare("SELECT id,name,slug,owner_email,created_at FROM tenants
                    WHERE is_demo=1 AND industry_code=? AND status<>'DELETED' LIMIT 1");
   $q->execute([$t['code']]);
   $d=$q->fetch();
   $t['demo']=$d?['tenant_id'=>$d['id'],'name'=>$d['name'],'slug'=>$d['slug'],
                  'owner_email'=>$d['owner_email'],'created_at'=>$d['created_at'],
                  'client_link'=>$base.'/login.html?b='.$d['slug']]:null;
 }
 unset($t);
 ok(['types'=>$types]);

case 'sa-demo-create':needSuper();$d=body();
 /* V79 — DEMO BUSINESS. Customer ko dikhane ke liye poora bhara hua
    software. Har 5 din baad jo kuch CUSTOMER ne daala wo mit jata hai
    aur sample data bacha rehta hai — demo hamesha dikhane laiq.

    NAYA: har business type ka apna demo, aur HAR TYPE KA SIRF EK.
    Do restaurant demos ka koi faida nahi, aur teesra banate rehna
    console ko kachra bana deta hai. */
 $industry=strtoupper(trim((string)($d['industry']??$d['industry_code']??'RESTAURANT')));
 if(!in_array($industry,['RESTAURANT','RETAIL'],true))fail('Unknown business type');
 $region=strtoupper(trim((string)($d['region']??'PK')));
 if(!in_array($region,['PK','UK','US'],true))$region='PK';

 $p=DB::pdo();
 $ex=$p->prepare("SELECT name,slug FROM tenants WHERE is_demo=1 AND industry_code=? AND status<>'DELETED' LIMIT 1");
 $ex->execute([$industry]);
 if($row=$ex->fetch()){
   fail('A demo for this business type already exists: "'.$row['name'].'". '
       .'Only one demo is allowed per type — delete the old one or reuse it.',409);
 }

 $defName=['RESTAURANT'=>'Demo Restaurant','RETAIL'=>'Demo Supermarket'][$industry];
 $nm=trim((string)($d['business_name']??''))?:$defName;
 $mail=trim((string)($d['owner_email']??''))?:('demo.'.strtolower($industry).'@demo.local');
 try{
   $r=Platform::provisionBusiness(['business_name'=>$nm,'owner_email'=>$mail,
       'owner_name'=>(string)($d['owner_name']??'Demo Owner'),
       'industry'=>$industry,'region'=>$region]);
   $tid2=(string)($r['tenant_id']??'');
   DB::pdo()->prepare("UPDATE tenants SET is_demo=1, demo_last_reset=NOW(6) WHERE id=?")->execute([$tid2]);
   $sq2=DB::pdo()->prepare("SELECT id FROM sites WHERE tenant_id=? LIMIT 1");$sq2->execute([$tid2]);
   $sid2=(string)$sq2->fetchColumn();
   $seeded = $industry==='RETAIL'
     ? \Aio\Services\DemoBusiness::seedRetail($tid2,$sid2)
     : \Aio\Services\DemoBusiness::seed($tid2,$sid2);
   \Aio\Services\AdminData::audit('console',$tid2,'DEMO_CREATE',$industry.' demo with sample data');
   ok($r+['demo'=>true,'industry'=>$industry,'seeded'=>$seeded,
     'message'=>$nm.' ('.$industry.') demo created. Data entered by the customer is cleared every '
       .\Aio\Services\DemoBusiness::RESET_DAYS.' days; sample data is kept.']);
 }catch(Throwable $e){fail($e->getMessage());}

case 'sa-demo-reset':needSuper();$d=body();
 $tid2=(string)($d['tenant_id']??'');if($tid2==='')fail('tenant_id is required');
 $n=\Aio\Services\DemoBusiness::resetCustomerData($tid2);
 \Aio\Services\AdminData::audit('console',$tid2,'DEMO_RESET','Cleared '.array_sum($n).' customer rows');
 ok(['cleared'=>array_sum($n),'tables'=>$n,
     'message'=>'Customer data cleared. Sample data is untouched.']);

case 'sa-licence-key':needSuper();$d=body();
 /* V90 — OFFLINE RENEWAL.
    Branch par internet na ho to sync se licence nahi barh sakta. Yahan
    ek key banti hai; aap wo customer ko phone/WhatsApp par de dete hain
    aur wo software mein daal deta hai. */
 $tid2=(string)($d['tenant_id']??'');if($tid2==='')fail('tenant_id is required');
 $days=(int)($d['days']??30);
 try{ok(\Aio\Services\LicenceKey::generate($tid2,$days,
      (string)(Platform::superUser()['email']??'super')));}
 catch(Throwable $e){fail($e->getMessage());}

case 'sa-licence-keys':needSuper();
 $tid2=(string)($_GET['tenant_id']??'');if($tid2==='')fail('tenant_id is required');
 ok(['rows'=>\Aio\Services\LicenceKey::history($tid2)]);

case 'licence-key-apply':
case 'licence-activate':$d=body();
 /* ============================================================
    ACTIVATION — deliberately works WITHOUT a sign-in.

    This endpoint used to require needLogin(). That made renewal
    impossible in exactly the situation it exists for: once the licence
    expires, sign-in is blocked, so the customer could never reach a
    screen to type the key into. They were locked out of their own
    software with the key in their hand.

    Safe to leave open because the key itself is the credential: it is
    HMAC-signed for this one business, single-use, and expires on its
    own. It only ever extends a licence — it can never read or change
    business data.

    Cloud is excluded: online renewal goes through Super Admin.
    ============================================================ */
 if((string)cfg('app.role')==='cloud')fail('Activation keys are for the offline version',403);
 $k=strtoupper(preg_replace('/[^A-Z0-9]/i','',(string)($d['key']??'')));
 if($k==='')fail('Enter the activation key');
 /* Brute force ke khilaf: ek minute mein 5 koshishen. */
 $lockFile=dirname(__DIR__).'/storage/tmp/activate_tries.txt';
 @mkdir(dirname($lockFile),0775,true);
 $tries=@json_decode((string)@file_get_contents($lockFile),true)?:[];
 $tries=array_values(array_filter($tries,fn($t)=>$t>time()-60));
 if(count($tries)>=5)fail('Too many attempts. Wait a minute and try again.',429);
 $tries[]=time(); @file_put_contents($lockFile,json_encode($tries));
 try{ $r=\Aio\Services\LicenceKey::apply($k, true); @unlink($lockFile); ok($r); }
 catch(Throwable $e){fail($e->getMessage());}

case 'sa-licence-set':needSuper();$d=body();
 /* V66 — har customer ka licence control ek jagah se.
    Pehle sirf `sa-business-renew` tha aur UI mein browser ka prompt()
    chalta tha: na validation, na grace, na suspend/activate. */
 $tid=(string)($d['tenant_id']??'');if($tid==='')fail('tenant_id is required');
 $p=DB::pdo();
 $tq=$p->prepare("SELECT id,name FROM tenants WHERE id=? AND deleted_at IS NULL LIMIT 1");
 $tq->execute([$tid]);$ten=$tq->fetch();if(!$ten)fail('Business not found',404);

 $exp=trim((string)($d['expiry_date']??''));
 $add=(int)($d['add_months']??0);
 if($add>0){
   /* Mojooda expiry se aage barhao; guzar chuki ho to aaj se. */
   $cq=$p->prepare("SELECT expiry_date FROM tenant_subscriptions WHERE tenant_id=? ORDER BY created_at DESC LIMIT 1");
   $cq->execute([$tid]);$cur=(string)($cq->fetchColumn()?:'');
   $base=($cur!==''&&$cur>=date('Y-m-d'))?$cur:date('Y-m-d');
   $exp=date('Y-m-d',strtotime($base.' +'.$add.' month'));
 }
 if($exp===''||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$exp))fail('Enter an expiry date as YYYY-MM-DD, or choose how many months to add');
 if($exp<date('Y-m-d'))fail('That expiry date is already in the past');

 $status=strtoupper(trim((string)($d['status']??'ACTIVE')));
 if(!in_array($status,['ACTIVE','SUSPENDED'],true))$status='ACTIVE';
 $amount=(float)($d['amount']??0);

 $q=$p->prepare("SELECT id FROM tenant_subscriptions WHERE tenant_id=? ORDER BY created_at DESC LIMIT 1");
 $q->execute([$tid]);$sub=$q->fetchColumn();
 if($sub){
   $p->prepare("UPDATE tenant_subscriptions SET expiry_date=?,status='ACTIVE',updated_at=NOW(6) WHERE id=?")->execute([$exp,$sub]);
 }else{
   $sub=uuid();
   $p->prepare("INSERT INTO tenant_subscriptions(id,tenant_id,status,amount,start_date,expiry_date,created_by) VALUES(?,?,'ACTIVE',?,CURDATE(),?,?)")
     ->execute([$sub,$tid,$amount,$exp,Platform::superUser()['id']]);
 }
 if($amount>0){
   $p->prepare("INSERT INTO subscription_payments(id,tenant_id,subscription_id,amount,method,reference,payer_name,note,created_by) VALUES(?,?,?,?,?,?,?,?,?)")
     ->execute([uuid(),$tid,$sub,$amount,strtoupper((string)($d['payment_method']??'CASH')),($d['payment_reference']??null),($d['payer_name']??null),'Licence update',Platform::superUser()['id']]);
 }
 $p->prepare("UPDATE tenants SET status=?,updated_at=NOW(6) WHERE id=?")->execute([$status,$tid]);
 \Aio\Services\AdminData::audit('console',$tid,'LICENCE',$status.' till '.$exp.($amount>0?(' / PKR '.$amount):''));
 ok(['message'=>$ten['name'].': '.($status==='SUSPENDED'?'suspended':'active').' till '.$exp,
     'licence'=>Licence::fromDb($tid)]);

/* ============================================================
   V224 — LICENCE & BILLING popup (one screen, one amount).
   sa-licence-popup: everything the popup shows, in one call.
   sa-licence-renew: renew + ONE invoice (+ payment) in one step.
   ============================================================ */
case 'sa-licence-popup':needSuper();
 $tid=(string)($_GET['tenant_id']??'');if($tid==='')fail('tenant_id is required');
 $p=DB::pdo();
 $q=$p->prepare("SELECT name,status,billing_amount,billing_cycle,billing_note,contact_phone FROM tenants WHERE id=? AND deleted_at IS NULL LIMIT 1");
 $q->execute([$tid]);$t=$q->fetch(PDO::FETCH_ASSOC);if(!$t)fail('Business not found',404);
 $rate=(float)$t['billing_amount'];$cyc=strtoupper((string)$t['billing_cycle'])==='YEARLY'?'YEARLY':'MONTHLY';
 $perMonth=$cyc==='YEARLY'?$rate/12:$rate;
 $from=licRenewFrom($p,$tid);
 $opts=[];foreach([1,3,6,12] as $m){$opts[]=['months'=>$m,'end'=>licEnd($from,$m),'amount'=>round($perMonth*$m,2)];}
 $oq=$p->prepare("SELECT id FROM invoices WHERE tenant_id=? AND status='UNPAID' ORDER BY created_at DESC LIMIT 1");
 $oq->execute([$tid]);$open=null;
 if($oid=$oq->fetchColumn()){
   $open=\Aio\Services\InvoiceService::get((string)$oid);
   $open['link']=\Aio\Services\InvoiceService::link($open);
   $open['expected']=round($perMonth*max(1,(int)$open['months']),2);
   $open['old_rate']=$open['expected']>0&&abs($open['expected']-(float)$open['amount'])>=0.5;
 }
 ok(['licence'=>Licence::fromDb($tid),'business'=>(string)$t['name'],'status'=>(string)$t['status'],
     'rate'=>['amount'=>$rate,'cycle'=>$cyc,'note'=>(string)($t['billing_note']??''),'phone'=>(string)($t['contact_phone']??'')],
     'renew_from'=>$from,'options'=>$opts,'open_invoice'=>$open,'tax_pct'=>\Aio\Services\InvoiceService::taxPct()]);

case 'sa-licence-renew':needSuper();$d=body();
 $tid=(string)($d['tenant_id']??'');if($tid==='')fail('tenant_id is required');
 $p=DB::pdo();
 $q=$p->prepare("SELECT name,billing_amount,billing_cycle FROM tenants WHERE id=? AND deleted_at IS NULL LIMIT 1");
 $q->execute([$tid]);$t=$q->fetch(PDO::FETCH_ASSOC);if(!$t)fail('Business not found',404);
 $rate=(float)$t['billing_amount'];$perMonth=strtoupper((string)$t['billing_cycle'])==='YEARLY'?$rate/12:$rate;
 $from=licRenewFrom($p,$tid);
 $months=(int)($d['months']??0);$exact=trim((string)($d['end_date']??''));
 if($months>0){$end=licEnd($from,$months);}
 else{
   if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$exact))fail('Choose a period, or enter the new end date.',422);
   if($exact<$from)fail('The new end date must be after '.$from.'.',422);
   $end=$exact;$months=max(1,(int)round((strtotime($end)-strtotime($from))/86400/30.44));
 }
 /* The amount comes from the rate. Only when there is no rate, or an exact
    date is used, is it typed in the popup. */
 $amount=($months>0&&$exact===''&&$perMonth>0)?round($perMonth*$months,2):(float)($d['amount']??0);
 if($amount<=0)fail('Enter the amount for this period (or set the rate in Billing settings).',422);
 $paid=!empty($d['paid']);
 $su=Platform::superUser();
 try{
   $p->beginTransaction();
   $inv=\Aio\Services\InvoiceService::forRenewal($tid,$months,$amount,$end,$su['id']??null);
   /* V225 — the licence is extended ONLY when the payment is in.
      "Not paid yet" makes / updates the invoice and nothing else. */
   if($paid){
   $sq=$p->prepare("SELECT id FROM tenant_subscriptions WHERE tenant_id=? ORDER BY created_at DESC LIMIT 1");
   $sq->execute([$tid]);$sub=$sq->fetchColumn();
   if($sub){$p->prepare("UPDATE tenant_subscriptions SET expiry_date=?,status='ACTIVE',updated_at=NOW(6) WHERE id=?")->execute([$end,$sub]);}
   else{$p->prepare("INSERT INTO tenant_subscriptions(id,tenant_id,status,amount,start_date,expiry_date,created_by) VALUES(?,?,'ACTIVE',?,CURDATE(),?,?)")
          ->execute([uuid(),$tid,$inv['total'],$end,$su['id']??null]);}
   $p->prepare("UPDATE tenants SET status='ACTIVE',updated_at=NOW(6) WHERE id=?")->execute([$tid]);
     $inv=\Aio\Services\InvoiceService::markPaid((string)$inv['id'],['method'=>(string)($d['method']??'CASH'),
       'reference'=>(string)($d['reference']??''),'payer_name'=>(string)($d['payer_name']??'')],$su['id']??null);
   }
   $p->commit();
 }catch(Throwable $e){if($p->inTransaction())$p->rollBack();fail($e->getMessage());}
 \Aio\Services\AdminData::audit((string)($su['email']??'super'),$tid,$paid?'LICENCE_RENEW':'INVOICE_SENT',
   $t['name'].($paid?' till ':' invoice for period ending ').$end.' / '.$inv['invoice_no'].' PKR '.$inv['total'].($paid?' PAID '.strtoupper((string)($d['method']??'CASH')):' UNPAID'));
 $ph=\Aio\Services\InvoiceService::contactPhone($tid);$sent=false;
 if($ph!==''){$sent=\Aio\Services\InvoiceService::sendWhatsApp($inv,$ph,$paid);}
 ok(['invoice'=>$inv,'end'=>$end,'paid'=>$paid,'link'=>\Aio\Services\InvoiceService::link($inv),
     'phone'=>$ph,'sent'=>$sent,'wa'=>$ph!==''?\Aio\Services\InvoiceService::waLink($inv,$ph,$paid):'',
     'message'=>$paid?($t['name'].': licence till '.$end.' · '.$inv['invoice_no'].' paid')
                     :($inv['invoice_no'].' for '.$t['name'].' — PKR '.number_format((float)$inv['total'],0).'. The licence is extended when this invoice is paid.')]);

case 'sa-licence-get':needSuper();
 $tid=(string)($_GET['tenant_id']??'');if($tid==='')fail('tenant_id is required');
 ok(['licence'=>Licence::fromDb($tid)]);

case 'sa-business-renew':needSuper();$d=body();$tid=(string)($d['tenant_id']??'');$exp=trim((string)($d['expiry_date']??''));if($tid===''||$exp==='')fail('tenant_id and expiry_date required');
 /* V149 — guzri hui tareekh par "Renewed till ..." kehna jhoot tha:
    customer block hi rehta. */
 if(substr($exp,0,10) < date('Y-m-d'))fail('That date has already passed — the customer would stay blocked. Choose a future date.');$amount=(float)($d['amount']??0);$p=DB::pdo();$q=$p->prepare("SELECT id FROM tenant_subscriptions WHERE tenant_id=? ORDER BY created_at DESC LIMIT 1");$q->execute([$tid]);$sub=$q->fetchColumn();if($sub){$p->prepare("UPDATE tenant_subscriptions SET expiry_date=?,status='ACTIVE',updated_at=NOW(6) WHERE id=?")->execute([$exp,$sub]);}else{$sub=uuid();$p->prepare("INSERT INTO tenant_subscriptions(id,tenant_id,status,amount,start_date,expiry_date,created_by) VALUES(?,?,'ACTIVE',?,CURDATE(),?,?)")->execute([$sub,$tid,$amount,$exp,Platform::superUser()['id']]);}if($amount>0){$p->prepare("INSERT INTO subscription_payments(id,tenant_id,subscription_id,amount,method,reference,payer_name,note,created_by) VALUES(?,?,?,?,?,?,?,?,?)")->execute([uuid(),$tid,$sub,$amount,strtoupper((string)($d['payment_method']??'CASH')),($d['payment_reference']??null),($d['payer_name']??null),'Renewal',Platform::superUser()['id']]);}$p->prepare("UPDATE tenants SET status='ACTIVE',updated_at=NOW(6) WHERE id=?")->execute([$tid]);ok(['message'=>'Renewed till '.$exp]);
/* ============================================================
   V222 — SUPER ADMIN "LOGIN AS".
   Opens a business as one of its users in a new tab, no password.
   - Super Admin only; reason required; cloud only.
   - One-time link, 60 seconds, bound to this browser's session.
   - The session ends after 2 hours (Auth::user) or on Exit.
   - Every Login as / Exit goes to admin_audit; everything done in the
     session is tagged "(via Super Admin ...)" in the activity log.
   ============================================================ */
case 'sa-login-as-users':needSuper();
 $tid=(string)($_GET['tenant_id']??'');if($tid==='')fail('tenant_id is required');
 $q=DB::pdo()->prepare("SELECT u.id,u.full_name,u.email,u.username,COALESCE(u.is_tenant_admin,0) is_admin,
     (SELECT r.name FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id LIMIT 1) role_name
     FROM users u WHERE u.tenant_id=? AND u.status='ACTIVE' AND u.deleted_at IS NULL
     ORDER BY COALESCE(u.is_tenant_admin,0) DESC,u.created_at");
 $q->execute([$tid]);
 ok(['users'=>array_map(fn($r)=>['id'=>$r['id'],'name'=>(string)$r['full_name'],
     'login'=>(string)($r['email']?:$r['username']),'is_admin'=>(bool)$r['is_admin'],
     'role'=>(string)($r['role_name']?:((int)$r['is_admin']?'Owner / Admin':''))],$q->fetchAll())]);
case 'sa-login-as':needSuper();$d=body();
 if(cfg('app.role')!=='cloud')fail('Login as works on the cloud only.',403);
 $tid=(string)($d['tenant_id']??'');$uid=(string)($d['user_id']??'');$why=trim((string)($d['reason']??''));
 if($tid===''||$uid==='')fail('Choose a user.',422);
 if(mb_strlen($why)<3)fail('Write the reason (for example: Support - printer setting).',422);
 $q=DB::pdo()->prepare("SELECT u.id FROM users u WHERE u.id=? AND u.tenant_id=? AND u.status='ACTIVE' AND u.deleted_at IS NULL");
 $q->execute([$uid,$tid]);if(!$q->fetchColumn())fail('This user is not active in this business.',404);
 $tok=bin2hex(random_bytes(24));
 $_SESSION['sa_login_as']=['t'=>$tok,'uid'=>$uid,'tid'=>$tid,'why'=>mb_substr($why,0,200),'exp'=>time()+60];
 ok(['url'=>'/api.php?action=sa-login-as-open&t='.$tok]);
case 'sa-login-as-open':
 $__page=function(string $m,int $c){http_response_code($c);header('Content-Type: text/html; charset=utf-8');
   echo '<!doctype html><meta charset="utf-8"><title>Login as</title><body style="font:15px Arial;padding:40px;color:#1d2b26"><h3 style="color:#b91c1c">Login as did not open</h3><p>'
     .htmlspecialchars($m).'</p><p><a href="/super_admin.html">Back to Super Admin</a></p>';exit;};
 $su=Platform::superUser();if(!$su)$__page('Sign in to the Super Admin panel first.',401);
 $L=$_SESSION['sa_login_as']??null;unset($_SESSION['sa_login_as']);
 $t=(string)($_GET['t']??'');
 if(!$L||$t===''||!hash_equals((string)$L['t'],$t))$__page('This link is not valid. Use the Login as button again.',403);
 if(time()>(int)$L['exp'])$__page('This link has expired (60 seconds). Use the Login as button again.',403);
 $q=DB::pdo()->prepare("SELECT u.* FROM users u WHERE u.id=? AND u.tenant_id=? AND u.status='ACTIVE' AND u.deleted_at IS NULL");
 $q->execute([$L['uid'],$L['tid']]);$u=$q->fetch();if(!$u)$__page('This user is no longer active.',404);
 $tn=DB::pdo()->prepare("SELECT name FROM tenants WHERE id=?");$tn->execute([$L['tid']]);$tname=(string)($tn->fetchColumn()?:'');
 $by=(string)($su['email']??'super');
 Auth::loginAs($u,['by'=>$by,'why'=>$L['why'],'at'=>time(),'exp'=>time()+7200,
   'user'=>(string)$u['full_name'],'tenant'=>$tname]);
 \Aio\Services\AdminData::audit($by,$L['tid'],'LOGIN_AS',$tname.' as '.$u['full_name'].' ('.($u['email']?:$u['username']).') - reason: '.$L['why']);
 Audit::log('LOGIN','auth',['label'=>'Login as by Super Admin '.$by.' - '.$L['why']]);
 header('Cache-Control: no-store');header('Location: /index.html');exit;
case 'sa-login-as-exit':
 $im=Auth::impersonator();if(!$im)ok(['redirect'=>'/super_admin.html']);
 \Aio\Services\AdminData::audit((string)$im['by'],tenant_id(),'LOGIN_AS_EXIT',$im['tenant'].' as '.$im['user'].' - '.round((time()-(int)$im['at'])/60).' min');
 Audit::log('LOGOUT','auth',['label'=>'Exit Login as']);
 Auth::logout();
 ok(['redirect'=>'/super_admin.html']);
case 'sa-business-reset-admin':needSuper();$d=body();$tid=(string)($d['tenant_id']??'');if($tid==='')fail('tenant_id is required');$p=DB::pdo();$q=$p->prepare("SELECT id,email FROM users WHERE tenant_id=? AND is_tenant_admin=1 AND deleted_at IS NULL ORDER BY created_at LIMIT 1");$q->execute([$tid]);$u=$q->fetch();if(!$u)fail('No admin user found for this business.');$np=substr(str_shuffle('ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789@#%'),0,10);$p->prepare("UPDATE users SET password_hash=?,password_algo='BCRYPT',status='ACTIVE',row_version=row_version+1,updated_at=NOW(6) WHERE id=?")->execute([password_hash($np,PASSWORD_DEFAULT),$u['id']]);ok(['admin_email'=>$u['email'],'admin_password'=>$np]);
case 'sa-business-detail':needSuper();$tid=(string)($_GET['tenant_id']??'');if($tid==='')fail('tenant_id is required');$p=DB::pdo();$t=$p->prepare("SELECT id,name,slug,industry_code,status,owner_email,sync_token,created_at FROM tenants WHERE id=?");$t->execute([$tid]);$ten=$t->fetch();if(!$ten)fail('Business not found',404);$subs=$p->prepare("SELECT s.status,s.amount,s.start_date,s.expiry_date,s.created_at,COALESCE(pl.name,'—') plan FROM tenant_subscriptions s LEFT JOIN subscription_plans pl ON pl.id=s.plan_id WHERE s.tenant_id=? ORDER BY s.created_at DESC");$subs->execute([$tid]);$pays=$p->prepare("SELECT amount,method,reference,payer_name,note,paid_at FROM subscription_payments WHERE tenant_id=? ORDER BY paid_at DESC LIMIT 50");$pays->execute([$tid]);$uq=$p->prepare("SELECT COUNT(*) FROM users WHERE tenant_id=? AND deleted_at IS NULL");$uq->execute([$tid]);$sq=$p->prepare("SELECT COUNT(*) FROM sites WHERE tenant_id=? AND deleted_at IS NULL");$sq->execute([$tid]);$base=rtrim((string)cfg('app.base_url'),'/');$ten['client_link']=$base.'/login.html?b='.$ten['slug'];ok(['business'=>$ten,'subscriptions'=>$subs->fetchAll(),'payments'=>$pays->fetchAll(),'users'=>(int)$uq->fetchColumn(),'branches'=>(int)$sq->fetchColumn()]);
case 'sa-diagnostics':needSuper();$p=DB::pdo();$need=['tenants','organizations','sites','users','platform_users','platform_modules','subscription_plans','tenant_subscriptions','subscription_payments','orders','order_items','payments','payment_methods','customers','suppliers','menu_items','menu_categories','inventory_items','stock_balances','kitchen_tickets','cashier_shifts','expenses','ui_records','sync_state'];$missing=[];foreach($need as $t){$q=$p->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?");$q->execute([$t]);if(!(int)$q->fetchColumn())$missing[]=$t;}$cols=[];foreach([['tenants','slug'],['tenants','industry_code'],['tenants','sync_token'],['tenants','owner_email'],['suppliers','city'],['suppliers','category']] as $c){$q=$p->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?");$q->execute($c);if(!(int)$q->fetchColumn())$cols[]=implode('.',$c);}ok(['db'=>cfg('db.database'),'php'=>PHP_VERSION,'role'=>cfg('app.role'),'missing_tables'=>$missing,'missing_columns'=>$cols,'healthy'=>!$missing&&!$cols]);

/* ============================================================
   RETAIL (supermarket) vertical ke endpoints.
   Sab par industry gate hai — restaurant tenant yahan tak
   pohanch hi nahi sakta, chahe URL haath se likhe.
   ============================================================ */
/* ============================================================
   BUILD INFO — bina login ke.

   Jab koi kahe "login nahi ho raha", to pehla sawal yeh hota hai ke
   naya code waqai live hua bhi ya nahi. Browser mein
   /api.php?action=build-info kholein — jawab foran mil jata hai.

   Yahan koi email, password ya business ka naam nahi jata — sirf
   ginti aur haan/na, taake locked-out halat mein bhi mehfooz rahe.
   ============================================================ */
case 'build-info':
  $ver = @file_get_contents(dirname(__DIR__).'/VERSION');
  $p=DB::pdo();
  $has=function(string $t) use($p):bool{
    $q=$p->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?");
    $q->execute([$t]); return (bool)$q->fetchColumn(); };
  $col=function(string $t,string $c) use($p):bool{
    $q=$p->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?");
    $q->execute([$t,$c]); return (bool)$q->fetchColumn(); };
  $mod=function(string $ind) use($p):int{
    $q=$p->prepare("SELECT COUNT(*) FROM platform_modules WHERE is_active=1 AND industry_code IN (?, 'COMMON')");
    $q->execute([$ind]); return (int)$q->fetchColumn(); };
  $retailUi = is_dir(dirname(__DIR__).'/approved_ui/retail')
            ? count(glob(dirname(__DIR__).'/approved_ui/retail/*.html')) : 0;
  ok([
    'version'          => trim((string)$ver),
    'php'              => PHP_VERSION,
    'role'             => (string)cfg('app.role'),
    'retail_code'      => $retailUi > 0,          // naya code deploy hua?
    'retail_screens'   => $retailUi,
    'retail_tables'    => $has('rtl_products'),   // migration chali?
    'region_column'    => $col('tenants','region_profile'),
    'router_fix'       => str_contains((string)@file_get_contents(__DIR__.'/router.php'), 'sharedPages'),
    'modules'          => ['restaurant'=>$mod('RESTAURANT'), 'retail'=>$mod('RETAIL')],
    /* V205 — ginti sirf super admin ko */
    'super_accounts'   => Platform::superUser() ? (int)$p->query("SELECT COUNT(*) FROM platform_users WHERE role='SUPER' AND status='ACTIVE'")->fetchColumn() : null,
    'businesses'       => Platform::superUser() ? (int)$p->query("SELECT COUNT(*) FROM tenants WHERE status<>'DELETED'")->fetchColumn() : null,
  ]);

case 'retail-boot':
  needLogin(); needRetail();
  $p=DB::pdo();$tq=$p->prepare("SELECT id,name,slug,industry_code,region_profile,COALESCE(display_name,name) dn FROM tenants WHERE id=? LIMIT 1");
  $tq->execute([tenant_id()]);$t=$tq->fetch();if(!$t)fail('Business not found',404);
  $sq=$p->prepare("SELECT name FROM sites WHERE id=? LIMIT 1");$sq->execute([site_id()]);
  $branch=(string)($sq->fetchColumn()?:'Main Branch');
  /* V191 — parchi ka header asal business se. Pehle har parchi par
     "METRO SUPERSTORE / Islamabad F10 / NTN 1234567-8" chhapta tha. */
  $st=[];try{$st=SettingsService::get();}catch(Throwable $e){}
  $cur=null;try{$cs=\Aio\Services\RetailShift::current();if($cs)$cur=\Aio\Services\RetailShift::shape($cs,\Aio\Services\RetailShift::summary($cs));}catch(Throwable $e){}
  /* V231 — sale counter: cashier, own account, POS passwords (flags only), logo, FBR.
     V236 — every piece on its own: before, ONE failing piece (e.g. a column the
     server could not add) dropped ALL of them, "is_cashier" went missing and a
     real cashier saw "Accounts are opened by cashiers". The reason is now sent
     as setup_error so the screen can show it. */
  $v231=[];$__se=[];
  $__try=function(string $k,callable $f)use(&$v231,&$__se){try{$v231[$k]=$f();}catch(Throwable $e){$__se[]=$k.': '.$e->getMessage();error_log('v231 boot '.$k.': '.$e->getMessage());}};
  $__try('sa_by',fn()=>\Aio\Services\RetailCounter::superBy());
  $__try('is_cashier',fn()=>\Aio\Services\RetailCounter::isCashier());
  $__try('is_boss',fn()=>\Aio\Services\RetailCounter::isBoss());
  $__try('security',fn()=>\Aio\Services\RetailCounter::security());
  $__try('counters_v2',fn()=>\Aio\Services\RetailCounter::list());
  $__try('fbr',function(){$fc=FiscalService::settings();return ['on'=>!empty($fc['enabled']),'pos_id'=>(string)($fc['pos_id']??''),'pos_fee'=>(!empty($fc['enabled'])&&strcasecmp((string)($fc['pos_fee']??'Off'),'On')===0)];});
  $__try('price_mode',fn()=>\Aio\Services\TaxMode::current());
  $__try('printer',function()use($cur){ $c=null; if($cur&&!empty($cur['counter_id'])){ $c=\Aio\Services\RetailCounter::get((string)$cur['counter_id']); } return \Aio\Services\RetailCounter::printerInfo($c); });   /* V239 */
  $v231['denoms']=\Aio\Services\RetailShift::DENOMS;
  $v231['acct_tag']=(string)cfg('app.role')==='cloud'?'W':'';
  $__try('logo',function(){$lq=DB::pdo()->prepare("SELECT logo_url FROM tenants WHERE id=?");$lq->execute([tenant_id()]);return (string)($lq->fetchColumn()?:'');});
  if($cur&&!empty($cur['counter_id']))$__try('acct_device',function()use($cur){$dq=DB::pdo()->prepare("SELECT device_key FROM rtl_counters WHERE id=? AND tenant_id=?");$dq->execute([$cur['counter_id'],tenant_id()]);return (string)($dq->fetchColumn()?:'');});
  foreach(\Aio\Services\RetailCounter::schemaErrors() as $__e)$__se[]=$__e;
  if($__se)$v231['setup_error']=implode(' | ',array_slice($__se,0,4));
  ok([
    'business'=>['id'=>$t['id'],'name'=>$t['dn'],'slug'=>$t['slug'],
                 'industry'=>$t['industry_code'],'region'=>$t['region_profile']],
    'branch'=>$branch,
    'region'=>RegionProfile::forClient((string)$t['region_profile']),
    'user'=>['id'=>Auth::user()['id']??'','name'=>Auth::user()['full_name']??'',
             'is_admin'=>(bool)(Auth::user()['is_tenant_admin']??false),
             'is_manager'=>Auth::isManager(),
             'modules'=>Auth::effectiveModules()],
    'counters'=>RetailCatalog::listOf('counters'),
    'receipt'=>['name'=>(string)(($st['business_name']??'')?:$t['dn']),'branch'=>(string)(($st['branch_name']??'')?:$branch),
                'address'=>(string)($st['address']??''),'phone'=>(string)($st['phone']??''),
                'ntn'=>(string)($st['ntn']??''),'header'=>(string)($st['receipt_header']??''),
                'footer'=>(string)($st['receipt_footer']??'')],
    'next_bill_no'=>\Aio\Services\RetailPos::peekBillNo(),
    'shift'=>$cur,
    'build'=>trim((string)@file_get_contents(dirname(__DIR__).'/VERSION')),
  ]+$v231+['receipt_ntn_label'=>'NTN','receipt_strn'=>(string)($st['strn']??'')]);

case 'retail-lookup':
  needLogin(); needRetail();
  $code=(string)($_GET['code']??'');if($code==='')fail('code required');
  $hit=RetailCatalog::findByCode($code);
  if(!$hit)fail('Not found: '.$code,404);
  /* V231 — the tax the bill will use (item, else department default) */
  try{ \Aio\Services\RetailCounter::ensureSchema(); $hit['product']['tax_eff']=RetailPos::taxType($hit['product']); }catch(Throwable $e){}
  ok(['hit'=>$hit]);

case 'retail-search':
  needLogin(); needRetail();
  $__rows=RetailCatalog::search((string)($_GET['q']??''),(int)($_GET['limit']??12));
  foreach($__rows as &$__r){ try{ $__r['tax_eff']=RetailPos::taxType($__r); }catch(Throwable $e){} } unset($__r);
  ok(['rows'=>$__rows]);

case 'retail-customers':
  needLogin(); needRetail();
  $q=DB::pdo()->prepare("SELECT id,full_name name,phone,area,customer_type,credit_limit,balance,loyalty_points
                           FROM customers WHERE tenant_id=? AND deleted_at IS NULL AND COALESCE(status,'ACTIVE')<>'INACTIVE' ORDER BY full_name");
  $q->execute([tenant_id()]);ok(['rows'=>$q->fetchAll()]);

/* ============================================================
   V192 — EXCEL IMPORT. File browser mein parhi jati hai; yahan sirf
   saaf rows 200-200 ke batch mein aati hain. Sirf owner/manager, aur
   jis ke paas Products ka module ho. RetailImport dekhein.
   ============================================================ */
case 'rimport-maps':
  needLogin(); needRetail(); needRetailModule('products');
  ok(['maps'=>\Aio\Services\RetailImport::maps()]);

case 'rimport-map-save':
  needLogin(); needRetail(); needRetailModule('products'); csrf_json();
  if(!Auth::isManager())fail('Only the owner or a manager can import items',403);
  $d=body();
  try{ ok(['maps'=>\Aio\Services\RetailImport::saveMap((string)($d['name']??''),(array)($d['map']??[]))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rimport-map-delete':
  needLogin(); needRetail(); needRetailModule('products'); csrf_json();
  if(!Auth::isManager())fail('Only the owner or a manager can import items',403);
  ok(['maps'=>\Aio\Services\RetailImport::deleteMap((string)(body()['name']??''))]);

case 'rimport-exists':
  needLogin(); needRetail(); needRetailModule('products'); csrf_json();
  $codes=(array)(body()['codes']??[]);
  if(count($codes)>5000)fail('Too many barcodes in one check');
  ok(['existing'=>\Aio\Services\RetailImport::existing($codes)]);

case 'rimport-commit':
  needLogin(); needRetail(); needRetailModule('products'); csrf_json();
  if(!Auth::isManager())fail('Only the owner or a manager can import items',403);
  try{ $__r=\Aio\Services\RetailImport::commit((array)(body()['rows']??[])); register_shutdown_function('sync_nudge'); ok(['result'=>$__r]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

/* V192 — bare catalog: safha, KPI aur ginti server par. */
case 'rproducts':
  needLogin(); needRetail();
  ok(RetailCatalog::productsPage($_GET));

case 'rproducts-agg':
  needLogin(); needRetail();
  ok(['agg'=>RetailCatalog::productAgg(!empty($_GET['scale']))]);

case 'rproducts-groups':
  needLogin(); needRetail();
  ok(['groups'=>RetailCatalog::productGroups()]);

case 'rproducts-lite':
  needLogin(); needRetail();
  ok(['rows'=>RetailCatalog::productsLite()]);

/* V230 — new retail Dashboard (read-only). */
case 'rdash':
  needLogin(); needRetail(); needRetailModule('dashboard');
  try{
    $r=\Aio\Services\RetailDashboard::data($_GET);
    if(!empty($_GET['meta'])){
      $bz=''; try{ $tq=DB::pdo()->prepare("SELECT COALESCE(display_name,name) FROM tenants WHERE id=?"); $tq->execute([tenant_id()]); $bz=(string)$tq->fetchColumn(); }catch(Throwable $e){}
      $r['biz']=$bz; $r['build']=trim((string)@file_get_contents(dirname(__DIR__).'/VERSION'));
      $r['can']=['pos'=>Auth::canModule('rpos'),'grn'=>Auth::canModule('grn'),'po'=>Auth::canModule('po'),'products'=>Auth::canModule('products'),
                 'inventory'=>Auth::canModule('inventory'),'accounting'=>Auth::canModule('accounting'),'reports'=>Auth::canModule('reports')];
    }
    ok($r);
  }catch(Throwable $e){ fail(retailMsg($e)); }
case 'rdash-find':
  needLogin(); needRetail(); needRetailModule('dashboard');
  $fr=\Aio\Services\RetailOrders::find((string)($_GET['q']??''));
  ok(['rows'=>array_map(fn($x)=>['id'=>$x['product_id'],'name'=>$x['name'],'code'=>$x['code']],array_slice($fr['rows']??[],0,12))]);
case 'rdash-item':
  needLogin(); needRetail(); needRetailModule('dashboard');
  try{ ok(['item'=>\Aio\Services\RetailDashboard::item((string)($_GET['id']??''),(int)($_GET['year']??0),(int)($_GET['month']??0))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }
case 'retail-dash':
  needLogin(); needRetail(); needRetailModule('dashboard');
  ok(['dash'=>\Aio\Services\RetailPos::dashboard()]);

/* ============================================================
   V191 — SERVER PAR PERMISSION.
   Pehle retail ke har action par sirf needRetail() tha. Audit mein
   sirf `rpos` wala cashier server par 100% discount wala bill bana
   sakta tha, Stock Count post kar ke stock 0 kar sakta tha, aur khate
   ki wasooli likh sakta tha. Ab har action par wohi module chahiye jo
   us ki screen kholne ke liye chahiye (router.php ka $retailModule).
   ============================================================ */
case 'rpos-sale':
  needLogin(); needRetail(); needRetailModule('rpos'); csrf_json();
  /* V155 — retail bill par bhi wahi nishani jo restaurant bill par lagti
     hai, taake background sync loop usay ~1 second mein cloud par bhej
     de. Nishani file likhne mein microsecond lagte hain; counter par
     koi network call nahi hoti. */
  try{ $__s=RetailPos::saveSale(body()); register_shutdown_function('sync_nudge'); ok(['sale'=>$__s]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rpos-quote':
  needLogin(); needRetail(); needRetailModule('rpos'); csrf_json();
  try{ ok(['quote'=>RetailPos::quote(body())]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rpos-sales':
  needLogin(); needRetail();
  if(!Auth::canModule('rpos')&&!Auth::canModule('sales')&&!Auth::canModule('void'))fail('You do not have access to bills',403);
  ok(['rows'=>RetailPos::sales((int)($_GET['limit']??100),(string)($_GET['q']??''),(string)($_GET['date']??''),
      ['account'=>(string)($_GET['account']??''),'counter'=>(string)($_GET['counter']??''),'pay'=>(string)($_GET['pay']??'')])]);

case 'rpos-sale-get':
  needLogin(); needRetail();
  if(!Auth::canModule('rpos')&&!Auth::canModule('sales')&&!Auth::canModule('void'))fail('You do not have access to bills',403);
  $s=RetailPos::sale((string)($_GET['id']??''));if(!$s)fail('Bill not found',404);ok(['sale'=>$s]);

case 'rpos-returnable':
  needLogin(); needRetail(); needRetailModule('void');
  $s=RetailPos::sale((string)($_GET['id']??''));if(!$s)fail('Bill not found',404);
  ok(['bill_no'=>$s['bill_no'],'customer'=>$s['customer_name'],'method'=>$s['payment_method'],
      'rows'=>array_values(RetailPos::returnable((string)$s['id']))]);

/* Duplicate bill. Har copy ginti mein aati hai — reprint_count receipt
   par chhapta hai aur audit_log mein bhi jata hai. */
case 'rpos-reprint':
  needLogin(); needRetail(); needRetailModule('rpos'); csrf_json();
  $d=body();
  try{ ok(['sale'=>RetailPos::reprint((string)($d['id']??''),(string)($d['reason']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rpos-held':
  needLogin(); needRetail(); needRetailModule('rpos');
  ok(['rows'=>RetailPos::heldBills((string)($_GET['counter']??''))]);

case 'rpos-hold':
  needLogin(); needRetail(); needRetailModule('rpos'); csrf_json();
  try{ ok(['id'=>RetailPos::hold(body())]); }catch(Throwable $e){ fail(retailMsg($e)); }

/* V193 — recall: held bill ek hi counter ko milta hai (atomic). */
case 'rpos-hold-claim':
  needLogin(); needRetail(); needRetailModule('rpos'); csrf_json();
  try{ ok(['held'=>RetailPos::claimHold((string)(body()['id']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rpos-hold-release':
  needLogin(); needRetail(); needRetailModule('rpos'); csrf_json();
  RetailPos::releaseHold((string)(body()['id']??''));ok();

case 'rpos-ledger':
  needLogin(); needRetail();
  ok(['rows'=>RetailPos::ledger((string)($_GET['customer_id']??''))]);

case 'rpos-receive':
  needLogin(); needRetail(); needRetailModule('khata'); csrf_json();
  $d=body();
  try{ ok(RetailPos::receivePayment((string)($d['customer_id']??''),(float)($d['amount']??0),
                                    (string)($d['method']??'CASH'),(string)($d['note']??''))); }
  catch(Throwable $e){ fail(retailMsg($e)); }

/* ============================================================
   V191 — RETAIL SHIFT (till). Pehle Shift screen ke button sirf toast
   the. Ab asal shift `cashier_shifts` mein — RetailShift dekhein.
   ============================================================ */
case 'rshift-current':
  needLogin(); needRetail();
  $cs=\Aio\Services\RetailShift::current();
  ok(['shift'=>$cs?\Aio\Services\RetailShift::shape($cs,\Aio\Services\RetailShift::summary($cs)):null]);

case 'rshift-open':
  needLogin(); needRetail(); needRetailModule('shift'); csrf_json();
  $d=body();
  try{ $cs=\Aio\Services\RetailShift::open((string)($d['counter_id']??''),(float)($d['opening_cash']??0),
                                            (string)($d['device_key']??''),(string)($d['device_label']??''));
       ok(['shift'=>\Aio\Services\RetailShift::shape($cs,\Aio\Services\RetailShift::summary($cs))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rshift-close':
  needLogin(); needRetail(); needRetailModule('shift'); csrf_json();
  $d=body();
  try{ ok(['shift'=>\Aio\Services\RetailShift::close((string)($d['id']??''),(float)($d['counted']??0),(string)($d['note']??''),
                                                    is_array($d['denoms']??null)?$d['denoms']:[])]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rshift-list':
  needLogin(); needRetail();
  if(!Auth::canModule('shift')&&!Auth::canModule('closing'))fail('You do not have access to shifts',403);
  ok(['shifts'=>\Aio\Services\RetailShift::listOf((int)($_GET['limit']??200),['status'=>(string)($_GET['status']??''),'date'=>(string)($_GET['date']??''),'mine'=>!empty($_GET['mine'])])]);

/* ============================================================
   V231 — SALE COUNTER: counters (fixed to a PC), POS passwords,
   void / return log, retail FBR, logo. Retail only.
   ============================================================ */
case 'rshift-get':
  needLogin(); needRetail();
  if(!Auth::canModule('shift')&&!Auth::canModule('closing'))fail('You do not have access to shifts',403);
  $cs=\Aio\Services\RetailShift::byId((string)($_GET['id']??''));
  if(!$cs)fail('Account not found',404);
  if((string)$cs['cashier_user_id']!==(string)(Auth::user()['id']??'')&&!\Aio\Services\RetailCounter::isBoss())fail('Not your account',403);
  ok(['shift'=>\Aio\Services\RetailShift::shape($cs,\Aio\Services\RetailShift::summary($cs))]);

case 'rcounter-list':
  needLogin(); needRetail();
  ok(['rows'=>\Aio\Services\RetailCounter::list(),'is_boss'=>\Aio\Services\RetailCounter::isBoss()]);

case 'rcounter-save':
  needLogin(); needRetail(); needRetailModule('counters'); csrf_json();
  try{ ok(\Aio\Services\RetailCounter::save(body())+['rows'=>\Aio\Services\RetailCounter::list()]); }catch(Throwable $e){ fail(retailMsg($e)); }

case 'rcounter-unbind':
  needLogin(); needRetail(); needRetailModule('counters'); csrf_json();
  try{ \Aio\Services\RetailCounter::unbind((string)(body()['id']??'')); ok(['rows'=>\Aio\Services\RetailCounter::list()]); }catch(Throwable $e){ fail(retailMsg($e)); }

case 'rsec-get':
  needLogin(); needRetail();
  ok(['security'=>\Aio\Services\RetailCounter::security(),'can_edit'=>\Aio\Services\RetailCounter::isBoss()]);

case 'rsec-save':
  needLogin(); needRetail(); csrf_json();
  try{ ok(['security'=>\Aio\Services\RetailCounter::saveSecurity(body())]); }catch(Throwable $e){ fail(retailMsg($e)); }

/* V239 — print the bill on the counter's receipt printer (shop PC). The cloud
   answers printed:false and the POS uses the browser print box. */
case 'rprint-bill':
  needLogin(); needRetail(); needRetailModule('rpos'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  $d=body();
  $lines=array_slice(array_values(array_filter((array)($d['lines']??[]),'is_array')),0,400);
  foreach($lines as &$__l){ foreach(['t','qr'] as $__k) if(isset($__l[$__k])) $__l[$__k]=mb_substr((string)$__l[$__k],0,300);
    if(isset($__l['lr'])) $__l['lr']=[mb_substr((string)($__l['lr'][0]??''),0,200),mb_substr((string)($__l['lr'][1]??''),0,40)]; } unset($__l);
  $__cur=\Aio\Services\RetailShift::current(); $__c=($__cur&&!empty($__cur['counter_id']))?\Aio\Services\RetailCounter::get((string)$__cur['counter_id']):null;
  try{ ok(\Aio\Services\RetailCounter::printBill($__c,$lines,(int)($d['copies']??1),(string)($d['ref']??''))); }catch(Throwable $e){ fail(retailMsg($e)); }

case 'rpos-pin':
  needLogin(); needRetail(); needRetailModule('rpos'); csrf_json();
  $d=body();
  try{ ok(\Aio\Services\RetailCounter::checkPin((string)($d['action']??''),(string)($d['pin']??''),
        ['item'=>(string)($d['item']??''),'amount'=>$d['amount']??null])); }catch(Throwable $e){ fail(retailMsg($e)); }

case 'rpos-voids':
  needLogin(); needRetail();
  if(!Auth::canModule('void')&&!Auth::canModule('rpos')&&!Auth::canModule('sales'))fail('You do not have access',403);
  \Aio\Services\RetailCounter::ensureSchema();
  $w="i.tenant_id=? AND s.site_id=? AND i.line_kind IN ('VOID','RETURN') AND s.deleted_at IS NULL";$a2=[tenant_id(),site_id()];
  if(!\Aio\Services\RetailCounter::isBoss()){$w.=" AND s.cashier_user_id=?";$a2[]=(string)(Auth::user()['id']??'');}
  $k=strtoupper((string)($_GET['kind']??''));if(in_array($k,['VOID','RETURN'],true)){$w.=" AND i.line_kind=?";$a2[]=$k;}
  $df=(string)($_GET['from']??'');$dt=(string)($_GET['to']??'');
  if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$df)){$w.=" AND s.sold_at>=?";$a2[]=$df.' 00:00:00';}
  if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$dt)){$w.=" AND s.sold_at<?+INTERVAL 1 DAY";$a2[]=$dt.' 00:00:00';}
  if(($ac=(string)($_GET['account']??''))!==''){$w.=" AND s.account_no=?";$a2[]=$ac;}
  $q=DB::pdo()->prepare("SELECT i.line_kind kind,i.product_name,i.item_code,i.qty,i.unit_price,i.line_total,i.ref_bill_no,i.approved_by,
                                s.bill_no,s.bill_seq,s.account_no,s.counter_name,s.cashier_name,s.sold_at,s.id sale_id,s.status
                           FROM rtl_sale_items i JOIN rtl_sales s ON s.id=i.sale_id AND s.tenant_id=i.tenant_id
                          WHERE $w ORDER BY s.sold_at DESC LIMIT 1000");
  $q->execute($a2);ok(['rows'=>$q->fetchAll()]);

case 'rfiscal-pending':
  needLogin(); needRetail();
  ok(['pending'=>\Aio\Services\RetailFiscal::pending(),'enabled'=>\Aio\Services\RetailFiscal::enabled(),'available_here'=>FiscalService::availableHere()]);

case 'rfiscal-retry':
  needLogin(); needRetail(); csrf_json();
  if(!\Aio\Services\RetailCounter::isBoss())fail('Owner or manager only',403);
  FiscalService::breakerReset();
  ok(\Aio\Services\RetailFiscal::retryPending(50));

case 'rsettings-logo':
  needLogin(); needRetail(); csrf_json();
  if(!\Aio\Services\RetailCounter::isBoss())fail('Owner or manager only',403);
  $logo=(string)(body()['logo']??'');
  if($logo!==''&&!preg_match('#^data:image/(png|jpe?g|gif|webp);base64,#i',$logo))fail('Choose a PNG or JPG picture');
  if(strlen($logo)>700000)fail('The logo is too large — use a picture under 500 KB');
  DB::pdo()->prepare("UPDATE tenants SET logo_url=?,updated_at=NOW(6) WHERE id=?")->execute([$logo!==''?$logo:null,tenant_id()]);
  Audit::log('SETTINGS_CHANGE','logo');ok(['logo'=>$logo]);

/* ============================================================
   V154 — RETAIL KE DOCUMENTS: GRN, PRET, RET, CNT, PO, WST.
   Ek engine (RetailDocs), ek jagah. V191: har type par us ki screen
   ka module lazmi (retailDocModule).
   ============================================================ */
case 'rdoc-list':
  needLogin(); needRetail();
  $t=strtoupper((string)($_GET['type']??''));
  if(!\Aio\Services\RetailDocs::isType($t))fail('Unknown document type');
  needRetailModule(retailDocModule($t));
  ok(['rows'=>\Aio\Services\RetailDocs::listOf($t,(string)($_GET['status']??''))]);

case 'rdoc-get':
  needLogin(); needRetail();
  $doc=\Aio\Services\RetailDocs::get((string)($_GET['id']??''));
  if(!$doc)fail('Document not found',404);
  needRetailModule(retailDocModule((string)$doc['doc_type']));
  ok(['doc'=>$doc]);

case 'rdoc-save':
  needLogin(); needRetail(); csrf_json();
  $d=body();
  $t=strtoupper((string)($d['doc_type']??''));
  if(!empty($d['id'])){$old=\Aio\Services\RetailDocs::get((string)$d['id']);if($old)$t=(string)$old['doc_type'];}
  needRetailModule(retailDocModule($t));
  try{ ok(['doc'=>\Aio\Services\RetailDocs::save($d,(string)($d['id']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rdoc-post':
  needLogin(); needRetail(); csrf_json();
  $d=body();
  $old=\Aio\Services\RetailDocs::get((string)($d['id']??''));if(!$old)fail('Document not found',404);
  needRetailModule(retailDocModule((string)$old['doc_type']));
  try{ ok(['doc'=>\Aio\Services\RetailDocs::post((string)($d['id']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rdoc-cancel':
  needLogin(); needRetail(); csrf_json();
  $d=body();
  $old=\Aio\Services\RetailDocs::get((string)($d['id']??''));if(!$old)fail('Document not found',404);
  needRetailModule(retailDocModule((string)$old['doc_type']));
  try{ ok(['doc'=>\Aio\Services\RetailDocs::cancel((string)($d['id']??''),(string)($d['reason']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

/* ============================================================
   V212 — RETAIL SUPPLIER PAYABLES (back office). Sirf retail.
   Slip: Inventory ('grn'). Payment CPV/BPV: Accounts ('accounting').
   Ledger, balances, suppliers: 'suppliers'. Register + copy: 'grn'.
   Cancel: manager / owner (service check).
   ============================================================ */
/* V227 — Stock on Hand (retail). Server-side search + paging; export only when Super Admin switched it on. */
/* V229 — Purchase Orders (retail): only an order list, never stock / cost / supplier account. */
case 'rpo-boot':
  needLogin(); needRetail(); needRetailModule('po');
  ok(\Aio\Services\RetailOrders::boot()+['build'=>trim((string)@file_get_contents(dirname(__DIR__).'/VERSION'))]);
case 'rpo-list':
  needLogin(); needRetail(); needRetailModule('po');
  ok(['rows'=>\Aio\Services\RetailOrders::list($_GET)]);
case 'rpo-get':
  needLogin(); needRetail(); needRetailModule('po');
  try{ ok(['po'=>\Aio\Services\RetailOrders::get((string)($_GET['id']??''))]); }catch(Throwable $e){ fail(retailMsg($e)); }
case 'rpo-find':
  needLogin(); needRetail(); needRetailModule('po');
  ok(\Aio\Services\RetailOrders::find((string)($_GET['q']??'')) ?: ['rows'=>[],'exact'=>false]);
case 'rpo-suggest':
  needLogin(); needRetail(); needRetailModule('po');
  ok(['rows'=>\Aio\Services\RetailOrders::suggest((string)($_GET['by']??''),(string)($_GET['department_id']??''))]);
case 'rpo-save': case 'rpo-print': case 'rpo-approve': case 'rpo-cancel':
  needLogin(); needRetail(); needRetailModule('po'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  try{
    $b=body(); $id=(string)($b['id']??'');
    if($a==='rpo-save') ok(['po'=>\Aio\Services\RetailOrders::save($b)]);
    if($a==='rpo-print') ok(['po'=>\Aio\Services\RetailOrders::printed($id)]);
    if($a==='rpo-approve') ok(['po'=>\Aio\Services\RetailOrders::approve($id)]);
    ok(['po'=>\Aio\Services\RetailOrders::cancel($id)]);
  }catch(Throwable $e){ fail(retailMsg($e)); }
case 'rstock-list':
  needLogin(); needRetail(); needRetailModule('inventory');
  try{
    $r=\Aio\Services\RetailStockView::page($_GET);
    if(!empty($_GET['meta'])){
      $bz=''; try{ $tq=DB::pdo()->prepare("SELECT COALESCE(display_name,name) FROM tenants WHERE id=?"); $tq->execute([tenant_id()]); $bz=(string)$tq->fetchColumn(); }catch(Throwable $e){}
      $r['departments']=\Aio\Services\RetailStockView::departments();
      $r['biz']=$bz; $r['now']=date('Y-m-d H:i');
      $r['can']=['export'=>\Aio\Services\RetailStockView::canExport(),'new_item'=>Auth::canModule('products')];
      $r['build']=trim((string)@file_get_contents(dirname(__DIR__).'/VERSION'));
    }
    if(empty($_GET['nosum']))$r['summary']=\Aio\Services\RetailStockView::summary();
    ok($r);
  }catch(Throwable $e){ fail(retailMsg($e)); }
case 'rstock-export':
  needLogin(); needRetail(); needRetailModule('inventory');
  if(!\Aio\Services\RetailStockView::canExport())fail('Export is not switched on for this business. Ask Wabwar support.',403);
  try{
    $rows=\Aio\Services\RetailStockView::all($_GET);
    try{ Audit::log('EXPORT','retail_stock',['label'=>count($rows).' rows']); }catch(Throwable $e){}
    $L=['St','Barcode','Item name','Department','Unit','On hand','Reorder at','Max','To order','Cost','Stock value','Sale price','Last received','Status'];
    $lab=['neg'=>'Negative','out'=>'Out of stock','low'=>'Low','nocost'=>'No cost','ok'=>'In stock'];
    $csv=function($a){return implode(',',array_map(function($c){$c=(string)$c;if($c!==''&&strpbrk($c[0],'=+-@')!==false&&!is_numeric($c))$c="'".$c;return '"'.str_replace('"','""',$c).'"';},$a))."\r\n";};
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="stock_on_hand_'.date('Y-m-d').'.csv"');
    $out="\xEF\xBB\xBF".$csv(array_slice($L,1)); 
    foreach($rows as $r)$out.=$csv(["\t".$r['code'],$r['name'],$r['dept'],$r['unit'],$r['qty'],$r['min'],$r['max'],$r['to_order'],$r['cost'],$r['value'],$r['sale'],$r['last'],$lab[$r['st']]??'']);
    echo $out; exit;
  }catch(Throwable $e){ fail(retailMsg($e)); }
case 'rpay-suppliers':
  needLogin(); needRetail();
  if(!Auth::canModule('suppliers')&&!Auth::canModule('accounting')&&!Auth::canModule('grn'))needRetailModule('suppliers');
  $bz=''; try{ $tq=DB::pdo()->prepare("SELECT name FROM tenants WHERE id=?"); $tq->execute([tenant_id()]); $bz=(string)$tq->fetchColumn(); }catch(Throwable $e){}
  $me=Auth::user()??[];
  ok(['rows'=>\Aio\Services\RetailPayables::suppliers(),'today'=>date('Y-m-d'),'is_manager'=>Auth::isManager()||Auth::isAdmin(),
      'biz'=>$bz,'me'=>(string)($me['full_name']??''),
      'can'=>['grn'=>Auth::canModule('grn'),'accounting'=>Auth::canModule('accounting'),'suppliers'=>Auth::canModule('suppliers')],
      'build'=>trim((string)@file_get_contents(dirname(__DIR__).'/VERSION'))]);
case 'rpay-supplier-save':
  needLogin(); needRetail(); needRetailModule('suppliers'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  try{ ok(['supplier'=>\Aio\Services\RetailPayables::saveSupplier(body())]); }
  catch(Throwable $e){ fail(retailMsg($e)); }
case 'rpay-balances':
  needLogin(); needRetail();
  if(!Auth::canModule('suppliers')&&!Auth::canModule('accounting'))needRetailModule('suppliers');
  ok(\Aio\Services\RetailPayables::balances($_GET));
case 'rpay-ledger':
  needLogin(); needRetail();
  if(!Auth::canModule('suppliers')&&!Auth::canModule('accounting'))needRetailModule('suppliers');
  try{ ok(\Aio\Services\RetailPayables::ledgerView((string)($_GET['supplier_id']??''),(string)($_GET['from']??''),(string)($_GET['to']??''),(string)($_GET['type']??''))); }
  catch(Throwable $e){ fail(retailMsg($e)); }
case 'rpay-open':
  needLogin(); needRetail();
  if(!Auth::canModule('grn')&&!Auth::canModule('accounting'))needRetailModule('accounting');
  try{ ok(\Aio\Services\RetailPayables::supplierInfo((string)($_GET['supplier_id']??''))); }
  catch(Throwable $e){ fail(retailMsg($e)); }
case 'rpay-slip-create':
  needLogin(); needRetail(); needRetailModule('grn'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  try{ ok(['slip'=>\Aio\Services\RetailPayables::createSlip(body())]); }
  catch(Throwable $e){ fail(retailMsg($e)); }
case 'rpay-slip':
  needLogin(); needRetail();
  if(!Auth::canModule('grn')&&!Auth::canModule('accounting'))needRetailModule('accounting');
  $sl=\Aio\Services\RetailPayables::slip((string)($_GET['no']??$_GET['id']??''));
  if(!$sl)fail('Slip not found',404); ok(['slip'=>$sl]);
case 'rpay-slips':
  needLogin(); needRetail();
  if(!Auth::canModule('grn')&&!Auth::canModule('accounting'))needRetailModule('accounting');
  ok(\Aio\Services\RetailPayables::slips($_GET)+['is_manager'=>Auth::isManager()||Auth::isAdmin()]);
case 'rpay-slip-cancel':
  needLogin(); needRetail(); if(!Auth::canModule('grn')&&!Auth::canModule('accounting'))needRetailModule('accounting');
  if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  try{ $b=body(); ok(['slip'=>\Aio\Services\RetailPayables::cancelSlip((string)($b['id']??''),(string)($b['reason']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }
case 'rpay-pay':
  needLogin(); needRetail(); needRetailModule('accounting'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  try{ ok(\Aio\Services\RetailPayables::pay(body())); }
  catch(Throwable $e){ fail(retailMsg($e)); }
case 'rpay-payment':
  needLogin(); needRetail();
  if(!Auth::canModule('accounting')&&!Auth::canModule('suppliers'))needRetailModule('accounting');
  $pm=\Aio\Services\RetailPayables::payment((string)($_GET['id']??''));
  if(!$pm)fail('Payment not found',404); ok(['payment'=>$pm]);
case 'rpay-payments':
  needLogin(); needRetail(); needRetailModule('accounting');
  ok(['rows'=>\Aio\Services\RetailPayables::payments($_GET),'is_manager'=>Auth::isManager()||Auth::isAdmin()]);
case 'rpay-cancel':
  needLogin(); needRetail(); needRetailModule('accounting'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  try{ $b=body(); ok(['payment'=>\Aio\Services\RetailPayables::cancelPayment((string)($b['id']??''),(string)($b['reason']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }
case 'rpay-register':
  needLogin(); needRetail(); needRetailModule('grn');
  ok(\Aio\Services\RetailPayables::register($_GET));
case 'rpay-print-doc':
  needLogin(); needRetail(); needRetailModule('grn'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  try{ ok(['doc'=>\Aio\Services\RetailPayables::printDoc((string)(body()['id']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

/* ============================================================
   V209 — RETAIL ITEM CREATION + DEPARTMENT DISCOUNT (dekhein
   RetailItems). Sirf retail ('products' module). Discount rules
   site_settings retail/dept_discounts mein — restaurant ko koi rasta nahi.
   ============================================================ */
case 'ritems-boot':
  needLogin(); needRetail(); needRetailModule('products');
  ok(\Aio\Services\RetailItems::boot()+['build'=>trim((string)@file_get_contents(dirname(__DIR__).'/VERSION'))]);
case 'ritems-list':
  needLogin(); needRetail(); needRetailModule('products');
  ok(\Aio\Services\RetailItems::page($_GET));
case 'ritems-get':
  needLogin(); needRetail(); needRetailModule('products');
  $it=!empty($_GET['code'])?\Aio\Services\RetailItems::byCode((string)$_GET['code']):\Aio\Services\RetailItems::one((string)($_GET['id']??''));
  if(!$it)fail('Item not found',404); ok(['item'=>$it]);
case 'ritems-check':
  needLogin(); needRetail(); needRetailModule('products');
  ok(\Aio\Services\RetailItems::check((string)($_GET['code']??''),(string)($_GET['except']??'')));
case 'ritems-next':
  needLogin(); needRetail(); needRetailModule('products');
  ok(['next_code'=>\Aio\Services\RetailItems::nextCode()]);
case 'ritems-save':
  needLogin(); needRetail(); needRetailModule('products'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  try{ ok(\Aio\Services\RetailItems::save(body())); }
  catch(Throwable $e){ fail(retailMsg($e)); }
case 'ritems-group-add':
  needLogin(); needRetail(); needRetailModule('products'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  try{ $b=body(); ok(['row'=>\Aio\Services\RetailItems::addGroup((string)($b['kind']??''),(string)($b['name']??''),(string)($b['department_id']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }
case 'ritems-unit-add':   /* V228 — "+" next to Unit on Item Creation (retail) */
  needLogin(); needRetail(); needRetailModule('products'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  try{ $b=body(); ok(['unit'=>\Aio\Services\RetailItems::addUnit((string)($b['code']??''),(string)($b['name']??''),(string)($b['type']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }
case 'ritems-discount-save':
  needLogin(); needRetail(); needRetailModule('products'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  try{ ok(['discounts'=>\Aio\Services\RetailItems::saveDiscount(body())]); }
  catch(Throwable $e){ fail(retailMsg($e)); }
case 'ritems-discount-stop':
  needLogin(); needRetail(); needRetailModule('products'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  try{ ok(['discounts'=>\Aio\Services\RetailItems::stopDiscount((string)(body()['id']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }
case 'ritems-running':
  needLogin(); needRetail(); needRetailModule('rpos');
  ok(['rules'=>array_map(fn($r)=>['department_id'=>$r['department_id'],'category_id'=>$r['category_id']??'','pct'=>(float)$r['pct'],'name'=>$r['name']],\Aio\Services\RetailItems::runningRules())]);

/* ============================================================
   V208 — RETAIL PURCHASE ENTRY (dekhein RetailPurchase). Sirf retail;
   GRN ka module. Restaurant ka koi raasta yahan se nahi guzarta.
   ============================================================ */
case 'rpurchase-boot':
  needLogin(); needRetail(); needRetailModule('grn');
  try{ \Aio\Services\RetailPurchase::ensureSchema(); }catch(Throwable $e){ fail(retailMsg($e)); }
  $bq=DB::pdo()->prepare("SELECT name FROM sites WHERE id=? LIMIT 1");$bq->execute([site_id()]);
  ok(['suppliers'=>\Aio\Services\RetailPurchase::suppliers(),
      'branch'=>(string)($bq->fetchColumn()?:'Main Branch'),
      'user'=>['id'=>Auth::user()['id']??'','name'=>Auth::user()['full_name']??'','is_manager'=>Auth::isManager()||Auth::isAdmin()],
      'build'=>trim((string)@file_get_contents(dirname(__DIR__).'/VERSION'))]);

case 'rpurchase-supplier-save':
  needLogin(); needRetail(); needRetailModule('grn'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  if(!Auth::canModule('suppliers')&&!Auth::isManager()&&!Auth::isAdmin())fail('You do not have permission to add suppliers',403);
  try{ ok(['supplier'=>\Aio\Services\RetailPurchase::createSupplier(body())]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rpurchase-product':
  needLogin(); needRetail(); needRetailModule('grn');
  ok(['rows'=>\Aio\Services\RetailPurchase::findProducts(trim((string)($_GET['code']??'')),(string)($_GET['q']??''))]);

case 'rpurchase-pos':
  needLogin(); needRetail(); needRetailModule('grn');
  ok(['rows'=>\Aio\Services\RetailPurchase::openPos((string)($_GET['supplier_id']??''))]);

case 'rpurchase-po-lines':
  needLogin(); needRetail(); needRetailModule('grn');
  try{ ok(\Aio\Services\RetailPurchase::poLines((string)($_GET['id']??''))); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rpurchase-list':
  needLogin(); needRetail(); needRetailModule('grn');
  ok(['rows'=>\Aio\Services\RetailPurchase::recent()]);

case 'rpurchase-get':
  needLogin(); needRetail(); needRetailModule('grn');
  $doc=\Aio\Services\RetailPurchase::get((string)($_GET['id']??''));
  if(!$doc)fail('Purchase entry not found',404);
  ok(['doc'=>$doc]);

case 'rpurchase-save':
  needLogin(); needRetail(); needRetailModule('grn'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  $d=body();
  try{ ok(['doc'=>\Aio\Services\RetailPurchase::saveDraft($d,(string)($d['id']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rpurchase-post':
  needLogin(); needRetail(); needRetailModule('grn'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  $d=body();
  try{ ok(['doc'=>\Aio\Services\RetailPurchase::post($d,(string)($d['id']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rpurchase-verify':
  needLogin(); needRetail(); needRetailModule('grn'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  $d=body();
  try{ ok(['doc'=>\Aio\Services\RetailPurchase::verify((string)($d['id']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rpurchase-approve':
  needLogin(); needRetail(); needRetailModule('grn'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  $d=body();
  try{ ok(['doc'=>\Aio\Services\RetailPurchase::approve((string)($d['id']??''))]); }
  catch(Throwable $e){ fail(retailMsg($e)); }

/* ============================================================
   V218 — RETAIL PURCHASE RETURN (dekhein RetailPurchaseReturn). Purchase
   Entry jaisi screen; bill optional. Sirf retail, module 'preturn'.
   ============================================================ */
case 'rpret-boot':
  needLogin(); needRetail(); needRetailModule('preturn');
  try{ \Aio\Services\RetailPurchase::ensureSchema(); }catch(Throwable $e){ fail(retailMsg($e)); }
  $bq=DB::pdo()->prepare("SELECT name FROM sites WHERE id=? LIMIT 1");$bq->execute([site_id()]);
  ok(['suppliers'=>\Aio\Services\RetailPurchase::suppliers(),
      'branch'=>(string)($bq->fetchColumn()?:'Main Branch'),
      'user'=>['id'=>Auth::user()['id']??'','name'=>Auth::user()['full_name']??'','is_manager'=>Auth::isManager()||Auth::isAdmin()],
      'build'=>trim((string)@file_get_contents(dirname(__DIR__).'/VERSION'))]);

case 'rpret-product':
  needLogin(); needRetail(); needRetailModule('preturn');
  ok(['rows'=>\Aio\Services\RetailPurchase::findProducts(trim((string)($_GET['code']??'')),(string)($_GET['q']??''))]);

case 'rpret-bills':
  needLogin(); needRetail(); needRetailModule('preturn');
  ok(['rows'=>\Aio\Services\RetailPurchaseReturn::bills((string)($_GET['supplier_id']??''))]);

case 'rpret-bill-lines':
  needLogin(); needRetail(); needRetailModule('preturn');
  try{ ok(\Aio\Services\RetailPurchaseReturn::billLines((string)($_GET['id']??''),(string)($_GET['except']??''))); }
  catch(Throwable $e){ fail(retailMsg($e)); }

case 'rpret-list':
  needLogin(); needRetail(); needRetailModule('preturn');
  ok(['rows'=>\Aio\Services\RetailPurchaseReturn::recent()]);

case 'rpret-get':
  needLogin(); needRetail(); needRetailModule('preturn');
  $doc=\Aio\Services\RetailPurchaseReturn::get((string)($_GET['id']??''));
  if(!$doc)fail('Purchase return not found',404);
  ok(['doc'=>$doc]);

case 'rpret-save':
case 'rpret-post':
case 'rpret-approve':
case 'rpret-verify':
  needLogin(); needRetail(); needRetailModule('preturn'); if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')fail('Use POST for this action.',405); csrf_json();
  $d=body();
  try{
    if($a==='rpret-save') $doc=\Aio\Services\RetailPurchaseReturn::saveDraft($d,(string)($d['id']??''));
    elseif($a==='rpret-post') { $doc=\Aio\Services\RetailPurchaseReturn::post($d,(string)($d['id']??'')); register_shutdown_function('sync_nudge'); }
    else $doc=\Aio\Services\RetailPurchaseReturn::stamp((string)($d['id']??''),$a==='rpret-approve'?'approve':'verify');
    ok(['doc'=>$doc]);
  }catch(Throwable $e){ fail(retailMsg($e)); }

/* Supplier ka khata — balance ledger se GINA jata hai, kahin likha
   nahi hota. `suppliers` table restaurant ke saath mushtarak hai aur
   use V154 mein chhua nahi gaya. */
case 'rsupplier-ledger':
  needLogin(); needRetail(); needRetailModule('suppliers');
  $sid=(string)($_GET['supplier_id']??'');
  ok(['balance'=>\Aio\Services\RetailDocs::supplierBalance($sid),
      'rows'=>\Aio\Services\RetailDocs::supplierLedger($sid)]);

case 'rsupplier-pay':
  needLogin(); needRetail(); needRetailModule('suppliers'); csrf_json();
  $d=body();
  try{ ok(\Aio\Services\RetailDocs::paySupplier((string)($d['supplier_id']??''),
            (float)($d['amount']??0),(string)($d['note']??''),(string)($d['ref_no']??''))); }
  catch(Throwable $e){ fail(retailMsg($e)); }

/* Stock card aur stock movement — V153 tak yeh sawaal poocha hi nahi
   ja sakta tha ke "stock 40 se 37 kyun hua". */
case 'rstock-card':
  needLogin(); needRetail();
  ok(['rows'=>\Aio\Services\RetailStock::card((string)($_GET['product_id']??''))]);

case 'rstock-moves':
  needLogin(); needRetail();
  ok(['rows'=>\Aio\Services\RetailStock::moves(
        (string)($_GET['from']??date('Y-m-01')),(string)($_GET['to']??date('Y-m-d')),
        (string)($_GET['reason']??''))]);

/* WASTAGE ka apna endpoint JAAN BOOJH KAR NAHI hai.
   Pehle yahan `rwastage-post` likha gaya tha jo seedha RetailStock se
   stock nikal deta. Chalta theek tha, magar us ka matlab yeh hota ke
   posting ka hisaab DO jagah likha hai: ek `RetailDocs::post()` mein
   aur ek yahan. Yeh bilkul wahi shakal hai jis se V153 ke teeno bug
   paida hue the. Ab wastage bhi ek document hai (`doc_type = WST`) aur
   usi `rdoc-save` / `rdoc-post` se guzarta hai. Ek engine, ek jagah.

   `ModuleBridge` ka wastage restaurant ke `inventory_items` par hai
   aur use V154 mein chhua tak nahi gaya — restaurant ka wastage jaisa
   tha waisa hi chal raha hai. */

default:fail('Unknown API action',404);}
}catch(Throwable $e){
  try{@file_put_contents(dirname(__DIR__).'/storage/logs/api-error.log','['.date('c').'] action='.($_GET['action']??'').' :: '.$e->getMessage().PHP_EOL,FILE_APPEND);}catch(Throwable $x){}
  /* V78 — TECHNICAL ERROR KABHI NORMAL USER KO NAHI.
     Pehle shart `|| Auth::user()` thi, yani har logged-in user ko —
     cashier samet — asli SQL/PHP error nazar aa jata tha. Woh na usay
     samajh aata hai, na us ke kaam ka hai, aur database ki andaruni
     tafseel bahar chali jati hai.
     Ab: sirf super admin, manager, ya debug mode. Baqi sab ko saaf
     paighaam aur ek reference id — support us id se log mein asli
     wajah dhoond leta hai. */
  $ref=strtoupper(substr(md5(uniqid('',true)),0,8));
  try{@file_put_contents(dirname(__DIR__).'/storage/logs/api-error.log',
      '['.date('c').'] ref='.$ref.' :: '.$e->getTraceAsString().PHP_EOL,FILE_APPEND);}catch(Throwable $x){}
  $showReal=cfg('app.debug')||\Aio\Services\Platform::superUser()||Auth::isManager()||Auth::isAdmin();
  fail($showReal ? $e->getMessage()
                 : 'Something went wrong and the action was not completed. '
                  .'Nothing was half-saved. Please try again, or tell support reference '.$ref.'.',500);
}

// build: V241 build 2026-12-30
