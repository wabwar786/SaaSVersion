<?php
namespace Aio\Services;
use Aio\DB;use PDO;
final class PageData {
 public static function storeState(): array { $p=DB::pdo();
  $cats=$p->prepare("SELECT id,name FROM inventory_categories WHERE site_id=? AND deleted_at IS NULL ORDER BY name");$cats->execute([site_id()]);$catRows=$cats->fetchAll();
  $it=$p->prepare("SELECT i.*,c.name category_name,u.code unit_code,l.name location_name,COALESCE(SUM(b.qty_on_hand),0) stock_qty FROM inventory_items i LEFT JOIN inventory_categories c ON c.id=i.category_id JOIN units u ON u.id=i.stock_unit_id LEFT JOIN stock_locations l ON l.id=i.default_storage_location_id LEFT JOIN stock_balances b ON b.inventory_item_id=i.id WHERE i.site_id=? AND i.deleted_at IS NULL GROUP BY i.id ORDER BY i.name");$it->execute([site_id()]);
  $items=array_map(function($x){$usage=['RECIPE_INGREDIENT'=>'Recipe Ingredient','DIRECT_SALE'=>'Direct Sale','BOTH'=>'Both'][$x['usage_mode']]??$x['usage_mode'];$u=strtoupper((string)$x['unit_code']);$stockUnit=$u==='G'?'g':($u==='ML'?'ml':($u==='PCS'?'piece':$u));return ['id'=>$x['id'],'name'=>$x['name'],'category'=>$x['category_name']??'','tracked'=>(int)($x['is_tracked']??0)===1,'stockUnit'=>$stockUnit,'purchaseUnit'=>$x['purchase_unit_name']??'','purchaseFactor'=>(float)$x['purchase_factor'],'stockQty'=>(float)$x['stock_qty'],'avgStockCost'=>(float)$x['avg_cost_per_stock_unit'],'reorderQty'=>(float)$x['reorder_level'],'storage'=>$x['location_name']??'','usage'=>$usage,'batch'=>(bool)$x['track_batch'],'expiry'=>(bool)$x['track_expiry']];},$it->fetchAll());
  $mcr=$p->prepare("SELECT id,name FROM menu_categories WHERE site_id=? AND deleted_at IS NULL ORDER BY sort_order,name");$mcr->execute([site_id()]);$menuCatRows=$mcr->fetchAll();
  $mc=$p->prepare("SELECT mc.id,mc.name,COALESCE(LOWER(NULLIF(p.station_code,'')),'main') printer FROM menu_categories mc LEFT JOIN menu_category_printer_routes r ON r.category_id=mc.id AND r.is_active=1 AND r.is_primary=1 LEFT JOIN printers p ON p.id=r.printer_id WHERE mc.site_id=? AND mc.deleted_at IS NULL ORDER BY mc.sort_order,mc.name");$mc->execute([site_id()]);$menuCats=$mc->fetchAll();
  $rq=$p->prepare("SELECT mi.id menu_id,mi.name menu_name,mc.name category,mi.consumption_type,mi.direct_inventory_item_id,mi.direct_inventory_qty,r.id recipe_id,r.yield_qty FROM menu_items mi JOIN menu_categories mc ON mc.id=mi.category_id LEFT JOIN recipes r ON r.menu_item_id=mi.id AND r.is_current=1 WHERE mi.site_id=? AND mi.deleted_at IS NULL ORDER BY mi.name");$rq->execute([site_id()]);$recipes=[];
  foreach($rq->fetchAll() as $m){ if($m['consumption_type']==='DIRECT_INVENTORY'){$recipes[]=['id'=>$m['menu_id'],'menuName'=>$m['menu_name'],'category'=>$m['category'],'mode'=>'direct','inventoryItemId'=>$m['direct_inventory_item_id'],'directQty'=>(float)$m['direct_inventory_qty']];} elseif($m['recipe_id']){$iq=$p->prepare("SELECT inventory_item_id itemId,qty_per_yield qty,waste_pct wastePct FROM recipe_ingredients WHERE recipe_id=?");$iq->execute([$m['recipe_id']]);$ing=array_map(fn($x)=>['itemId'=>$x['itemId'],'qty'=>(float)$x['qty'],'wastePct'=>(float)$x['wastePct']],$iq->fetchAll());$recipes[]=['id'=>$m['menu_id'],'menuName'=>$m['menu_name'],'category'=>$m['category'],'mode'=>'recipe','yieldQty'=>(float)$m['yield_qty'],'ingredients'=>$ing];}}
  $po=$p->prepare("SELECT gr.id,gr.grn_no,s.name supplier,DATE_FORMAT(gr.received_at,'%d %b %Y') date,gr.total_amount amount,gr.status,(SELECT COUNT(*) FROM goods_receipt_items gi WHERE gi.goods_receipt_id=gr.id) `lines` FROM goods_receipts gr JOIN suppliers s ON s.id=gr.supplier_id WHERE gr.site_id=? ORDER BY gr.received_at DESC LIMIT 100");$po->execute([site_id()]);
  /* V62: sirf naam kaafi nahi tha - delete/edit ke liye ids bhi is required. */
  return ['inventoryCategories'=>array_column($catRows,'name'),'inventoryCategoryRows'=>$catRows,'inventoryItems'=>$items,'menuCategories'=>$menuCats,'menuCategoryRows'=>$menuCatRows,'recipes'=>$recipes,'purchaseOrders'=>$po->fetchAll()]; }
 /**
  * V96 — SIRF wo aankre jo POS ke header par nazar aate hain.
  *
  * `dashboard()` 10+ queries chalata hai (payment mix, kitchen, tables,
  * profit...). Bill band karte waqt un mein se kuch bhi nazar nahi aata,
  * magar cashier ka intezar us se lamba ho jata tha. Yeh do queries
  * kaafi hain.
  */
 /**
  * V159 — KHULE ACCOUNT KA HISAAB TAREEKH SE NAHI, SHIFT SE.
  *
  * Pehle yahan sirf `business_date = aaj` tha. Jo restaurant raat 12
  * ke baad tak chalta hai (ya jis ka account do din band hi nahi
  * hota) us ka natija yeh tha:
  *
  *     raat 11:59  ->  Aaj ki sale 48,000
  *     raat 12:00  ->  Aaj ki sale 0        (account abhi bhi KHULA hai)
  *
  * Cash daraz mein maujood hai, closing report us ko theek ginti hai
  * (wo `shift_id` se chalti hai), magar screen par sifar. Cashier ko
  * yeh andaza hi nahi hota ke uske zimme kitni raqam hai.
  *
  * Ab: shift khuli ho to USI shift ka hisaab — wohi number jo closing
  * ke waqt report par aayega. Koi shift khuli na ho to pehle jaisa
  * (aaj ki tareekh), kyunke tab ginne ke liye koi account hi nahi.
  *
  * `shift_id IS NULL` wali shart un purane bills ke liye hai jo is
  * nizam se pehle bane — unhein waqt se joda jata hai.
  */
 private static function openShift(\PDO $p): ?array {
    $q=$p->prepare("SELECT id,opened_at FROM cashier_shifts
                     WHERE site_id=? AND cashier_user_id=? AND status='OPEN'
                     ORDER BY opened_at DESC LIMIT 1");
    $q->execute([site_id(), current_user()['id'] ?? '']);
    return $q->fetch(\PDO::FETCH_ASSOC) ?: null;
 }

 public static function posCounters(): array {
    $p=DB::pdo();
    $sh=self::openShift($p);
    if($sh){
      $q=$p->prepare("SELECT COALESCE(SUM(grand_total),0) s, COUNT(*) c
                        FROM orders
                       WHERE site_id=? AND order_status='CLOSED'
                         AND (shift_id=? OR (shift_id IS NULL AND closed_at>=?))");
      $q->execute([site_id(), $sh['id'], $sh['opened_at']]);
    } else {
      $q=$p->prepare("SELECT COALESCE(SUM(grand_total),0) s, COUNT(*) c
                        FROM orders
                       WHERE site_id=? AND business_date=? AND order_status='CLOSED'");
      $q->execute([site_id(), today()]);
    }
    $r=$q->fetch(\PDO::FETCH_ASSOC) ?: ['s'=>0,'c'=>0];

    $o=$p->prepare("SELECT COUNT(*) FROM orders WHERE site_id=? AND order_status='OPEN'");
    $o->execute([site_id()]);

    return [
        'today_sales'  => (float)$r['s'],
        'today_bills'  => (int)$r['c'],
        'running'      => (int)$o->fetchColumn(),
    ];
 }

 /* ============================================================
    V179 — DASHBOARD AUR REPORTS KA EK HI USOOL.

    MASLA JO ASAL CUSTOMER PAR AAYA
    Ek hi waqt, ek hi screen, do total:

        dashboard  "net sales today"   4 bill   7,347.00
        Sales summary (aaj ka row)     6 bill   8,032.30
        Account wise sale (aaj)        6 bill   8,032.30

    Wajah: dashboard `business_date` par chalta tha, yani bill kis
    din KHULA. Reports `DATE(COALESCE(closed_at,created_at))` par
    chalti hain, yani bill kis din BAND hua. Jo bill raat 8 baje
    khula aur raat 12:40 par band hua, us ka business_date pichla
    din hai — dashboard usay aaj ginta hi nahi tha, aur reports
    usay aaj ginti thin.

    AUR DASHBOARD KHUD APNE AAP SE ULAT THA
    Usi screen par cash/card/raast ka hissa `payments.paid_at` par
    chalta hai, yani band hone ke waqt par. To upar 7,347 likha
    aata tha aur neeche adayegi 8,032.30. Malik ek screen par do
    sach dekh raha tha.

    FAISLA: wohi usool jo reports aur adayegi par pehle se laga hua
    hai — SALE US DIN KI JIS DIN BILL BAND HUA. `business_date`
    bill KHULNE ke waqt `date('Y-m-d')` se bhara jata hai
    (PosService), is liye wo "business day" nahi, bas khulne ki
    calendar tareekh hai — isi liye wo usool chhoda gaya.

    DASHBOARD PEHLE JAISA LIVE HI HAI. Har baar `today()` par
    hisaab hota hai, koi cache nahi, OPEN bill ab bhi sale mein
    nahi ginte (shart `order_status='CLOSED'` waisi hi hai).

    `stock_transactions.business_date` ko haath NAHI lagaya — wo
    `postMovement` mein us waqt `today()` se bharti hai jab bill
    band hota hai, yani wo pehle se band hone ke din par hai.
    ============================================================ */
 public static function dashboard(): array { $p=DB::pdo();$date=today();
  /* V206 — "aaj" ab index wali range (closed_at / paid_at): pehle
     DATE(...)=? har dafa poori history parhta tha — 2 saal ke data par
     dashboard 2.1 second, aur shop PC par us dauran saare counters ruke. */
  $d0=$date.' 00:00:00'; $d1=date('Y-m-d',strtotime($date.' +1 day')).' 00:00:00';
  $q=$p->prepare("SELECT COALESCE(SUM(grand_total),0) s,COUNT(*) c,COALESCE(SUM(subtotal),0) gross,
                          COALESCE(SUM(tax_amount),0) tx,COALESCE(SUM(service_charge),0) svc,COALESCE(SUM(delivery_charge),0) dlv
                     FROM orders WHERE site_id=? AND closed_at>=? AND closed_at<? AND order_status='CLOSED'");$q->execute([site_id(),$d0,$d1]);$a=$q->fetch();
  /* V242 — NET SALE = Total - Tax - Service charge - Delivery charge - Refunds (reports jaisa). */
  $rfV=0.0;$rfT=0.0;
  try{ \Aio\Services\RefundService::ensureSchema();
       $rq=$p->prepare("SELECT COALESCE(SUM(total),0) v,COALESCE(SUM(tax_amount),0) t FROM order_refunds WHERE site_id=? AND status='DONE' AND deleted_at IS NULL AND refunded_at>=? AND refunded_at<?");
       $rq->execute([site_id(),$d0,$d1]);$rr=$rq->fetch();$rfV=(float)$rr['v'];$rfT=(float)$rr['t']; }catch(\Throwable $e){}
  $a['s']=round((float)$a['s']-$rfV-((float)$a['tx']-$rfT)-(float)$a['svc']-(float)$a['dlv'],2);
  $cnt=function($sql,$args=[])use($p){$q=$p->prepare($sql);$q->execute($args);return (int)$q->fetchColumn();};
  $running=$cnt("SELECT COUNT(*) FROM orders WHERE site_id=? AND order_status='OPEN'",[site_id()]);/* V198 — sirf khule bill; void/cancel nahi */$preparing=$cnt("SELECT COUNT(*) FROM kitchen_tickets WHERE site_id=? AND ticket_status IN ('NEW','PREPARING')",[site_id()]);$ready=$cnt("SELECT COUNT(*) FROM kitchen_tickets WHERE site_id=? AND ticket_status='READY'",[site_id()]);$delayed=$cnt("SELECT COUNT(*) FROM kitchen_tickets WHERE site_id=? AND ticket_status IN ('NEW','PREPARING') AND TIMESTAMPDIFF(MINUTE,sent_at,NOW())>=18",[site_id()]);$online=$cnt("SELECT COUNT(*) FROM online_order_details WHERE site_id=? AND acceptance_status='PENDING'",[site_id()]);$riders=$cnt("SELECT COUNT(*) FROM riders WHERE site_id=? AND status IN ('ON_DELIVERY','ON ROAD','ON_DELIVERY')",[site_id()]);$tables=$cnt("SELECT COUNT(*) FROM dining_tables WHERE site_id=? AND is_active=1",[site_id()]);$occ=$cnt("SELECT COUNT(DISTINCT o.table_id) FROM orders o JOIN dining_tables dt ON dt.id=o.table_id WHERE o.site_id=? AND o.order_status='OPEN' AND dt.is_active=1",[site_id()])/* V198 — khule bill se, purane status khane se nahi */;
  $pay=['cash'=>0,'card'=>0,'raast'=>0,'walletBank'=>0];$pq=$p->prepare("SELECT pm.code,pm.method_type,SUM(py.amount) amount FROM payments py JOIN payment_methods pm ON pm.id=py.payment_method_id WHERE py.site_id=? AND py.paid_at>=? AND py.paid_at<? AND py.status='COMPLETED' GROUP BY pm.code,pm.method_type");$pq->execute([site_id(),$d0,$d1]);foreach($pq->fetchAll() as $x){$code=strtoupper($x['code']);$amt=(float)$x['amount'];if($code==='CASH')$pay['cash']+=$amt;elseif($code==='CARD')$pay['card']+=$amt;elseif($code==='RAAST')$pay['raast']+=$amt;else$pay['walletBank']+=$amt;}
  $mix=['dineIn'=>0,'takeaway'=>0,'delivery'=>0,'online'=>0];$mq=$p->prepare("SELECT service_mode,SUM(grand_total) amount FROM orders WHERE site_id=? AND closed_at>=? AND closed_at<? AND order_status='CLOSED' GROUP BY service_mode");$mq->execute([site_id(),$d0,$d1]);foreach($mq->fetchAll() as $x){$m=$x['service_mode'];if($m==='DINE_IN')$mix['dineIn']=(float)$x['amount'];elseif($m==='TAKEAWAY')$mix['takeaway']=(float)$x['amount'];else$mix['delivery']+=(float)$x['amount'];}/* V179 — online wale tile par `order_status` ki shart hi nahi thi, is liye
     OPEN aur VOID bill bhi "online sale" mein gin jate thay. Baqi teen
     mode (Dine In / Takeaway / Delivery) hamesha sirf CLOSED ginte hain,
     to chaaron ka jama net sale ke barabar hi nahi hota tha. */
  $oq=$p->prepare("SELECT COALESCE(SUM(o.grand_total),0) FROM online_order_details d JOIN orders o ON o.id=d.order_id WHERE d.site_id=? AND o.closed_at>=? AND o.closed_at<? AND o.order_status='CLOSED'");$oq->execute([site_id(),$d0,$d1]);$mix['online']=(float)$oq->fetchColumn();
  /* V179 — kharche ki shart bhi barabar.
     Pehle dashboard sirf `status='APPROVED'` ginta tha aur `deleted_at`
     dekhta hi nahi tha. Shift ki closing parchi (OpsService::cashExpenses)
     aur Account wise report dono `status<>'REJECTED' AND deleted_at IS NULL`
     par chalti hain. Yani jo kharcha abhi PENDING tha wo closing parchi
     par daraz se ghat jata tha magar dashboard ke "Gross profit" mein
     nahi ghatta tha — aur MITAYA HUA kharcha dashboard phir bhi ginta
     tha. Ab teenon ek hi shart par hain. */
  $eq=$p->prepare("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE site_id=? AND expense_date=? AND status<>'REJECTED' AND deleted_at IS NULL");$eq->execute([site_id(),$date]);$expenses=(float)$eq->fetchColumn();$cq=$p->prepare("SELECT COALESCE(SUM(ABS(stl.value_change)),0) FROM stock_transaction_lines stl JOIN stock_transactions st ON st.id=stl.stock_transaction_id WHERE st.site_id=? AND st.business_date=? AND st.transaction_type='SALE'");$cq->execute([site_id(),$date]);$food=(float)$cq->fetchColumn();
  /* V181 — dashboard par bhi account ka seedha number. */
  $sq=$p->prepare("SELECT shift_no,shift_seq,opening_cash FROM cashier_shifts WHERE site_id=? AND status='OPEN' ORDER BY opened_at DESC LIMIT 1");$sq->execute([site_id()]);$shift=$sq->fetch()?:['shift_no'=>'—','shift_seq'=>null,'opening_cash'=>0];$shift['shift_no']=acct_show($shift['shift_seq']??null,(string)$shift['shift_no']);
  /* V179 — GHANTON KA CHART POORE DIN KA.
     Pehle yahan `foreach(range(10,18))` tha — sirf subah 10 se shaam 6.
     Restaurant raat 2 baje band hota hai, to shaam 6 ke baad ki saari
     sale chart par nazar hi nahi aati thi, aur chart ka jama upar wale
     net sale se kabhi nahi milta tha. Ab chaubees ghante, aur labels
     bhi server se jate hain taake screen par koi andaza na lagana pare. */
  $hq=$p->prepare("SELECT HOUR(COALESCE(closed_at,created_at)) h,SUM(grand_total) a FROM orders WHERE site_id=? AND closed_at>=? AND closed_at<? AND order_status='CLOSED' GROUP BY h");$hq->execute([site_id(),$d0,$d1]);$map=[];foreach($hq->fetchAll() as $x)$map[(int)$x['h']]=(float)$x['a'];$hourly=[];$hourLabels=[];foreach(range(0,23) as $h){$hourly[]=$map[$h]??0;$hourLabels[]=sprintf('%02d',$h);}
  $bq=$p->prepare("SELECT oi.item_name_snapshot name,SUM(oi.qty) qty,SUM(oi.line_total) sales FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE o.site_id=? AND o.closed_at>=? AND o.closed_at<? AND o.order_status='CLOSED' GROUP BY oi.item_name_snapshot ORDER BY qty DESC LIMIT 8");$bq->execute([site_id(),$d0,$d1]);$best=array_map(fn($x)=>['name'=>$x['name'],'qty'=>(float)$x['qty'],'sales'=>(float)$x['sales'],'cost'=>0],$bq->fetchAll());
  /* V179 — "GROSS PROFIT" JHOOT NA BOLE.
     Screen par hisaab `netSales - foodCost - expenses` hai. Jis business
     mein kisi menu item par recipe ya direct-inventory link laga hi na ho,
     wahan `foodCost` hamesha 0 rehta hai, to "Gross profit" POORI SALE
     ke barabar aa jata hai — aur malik usay munafa samajh leta hai.
     (Asal customer par bilkul yehi hua: net sale 7,347 aur "gross profit"
     bhi 7,347.)
     Ab server batata hai ke lagat ka data mojood hai ya nahi; na ho to
     screen number ki jagah "—" dikhati hai. Owner mobile app mein yehi
     usool pehle se hai: "ghalat number se koi number behtar nahi". */
  $costReady = ($food > 0) || ((int)$a['c'] === 0);
  return array_merge(['netSales'=>(float)$a['s'],'grossSales'=>(float)$a['gross'],'orders'=>(int)$a['c'],'runningOrders'=>$running,'preparing'=>$preparing,'ready'=>$ready,'delayed'=>$delayed,'onlineNew'=>$online,'ridersRoad'=>$riders,'occupiedTables'=>$occ,'totalTables'=>$tables,'expenses'=>$expenses,'foodCost'=>$food,'shift'=>$shift['shift_no'],'openingCash'=>(float)$shift['opening_cash'],'best'=>$best,'hourly'=>$hourly,'hourLabels'=>$hourLabels,'costReady'=>$costReady,'updatedAt'=>date(DATE_ATOM)],$pay,$mix); }
 public static function posBoot(): array { $p=DB::pdo();$date=today();
  /* ============================================================
     V158 — DO BADLAV IS QUERY MEIN.

     1) TARTEEB AB RESTAURANT KI MARZI SE.
        Pehle: ORDER BY category ki tarteeb, phir ITEM KA NAAM.
        Yani POS par items alphabet par lagte thay. Jo cheez sab se
        zyada bikti hai usay pehle laane ka koi rasta nahi tha.
        Ab `mi.sort_order` (Menu screen par "Order" ka khana) beech
        mein aa gaya hai; barabar number waale phir naam par.

        `mi.sort_order` nayi column hai (migrate_menu_sort). Migration
        background stage mein chalti hai, is liye ek aadh deploy par
        column se pehle yeh query chal sakti hai — tab POS KHULNA hi
        band ho jata. Is liye ek dafa pooch lete hain, aur jawab
        static mein rakh lete hain (per-request ek hi dafa).

     2) BIN-ISTEMAAL AGGREGATE NIKAL DIYA.
        Yahan ek GROUP BY query thi jo har item ka aaj / kal / 7 din
        ka bika hua qty nikalti thi (today/yesterday/days7). POS par
        us ka ek hi khareedar tha: "Best Selling" ka dropdown — jo
        kabhi WIRE hi nahi hua (us select par koi handler nahi tha).
        Yani har bill ki screen par ek poori order_items JOIN orders
        query be-wajah chalti thi. Dono cheezein khatam.
     ============================================================ */
  static $hasItemSort=null;
  if($hasItemSort===null){
    try{
      $cq=$p->prepare("SELECT COUNT(*) FROM information_schema.columns
                        WHERE table_schema=DATABASE() AND table_name='menu_items'
                          AND column_name='sort_order'");
      $cq->execute();$hasItemSort=(bool)$cq->fetchColumn();
    }catch(\Throwable $e){$hasItemSort=false;}
  }
  $itemOrder=$hasItemSort?'mi.sort_order,':'';
  $kotCol=MenuItemService::ensureKotColumn($p);   /* V220 */
  $q=$p->prepare("SELECT mi.id,mi.name,mi.description,mi.item_type,mi.base_price,".MenuItemService::imgSql('mi').",".($kotCol?'mi.kot_print':'1 kot_print').",mc.name category,(SELECT COUNT(*) FROM menu_item_variants v WHERE v.menu_item_id=mi.id AND v.is_active=1) variants FROM menu_items mi LEFT JOIN menu_categories mc ON mc.id=mi.category_id WHERE mi.site_id=? AND mi.is_active=1 AND mi.is_pos=1 AND mi.deleted_at IS NULL ORDER BY COALESCE(mc.sort_order,999),mc.name,$itemOrder mi.name");$q->execute([site_id()]);
  $rows=$q->fetchAll();
  $products=[];$i=0;foreach($rows as $x){$products[]=['id'=>$x['id'],'name'=>$x['name'],'cat'=>$x['category']?:'General','price'=>(float)$x['base_price'],'weighted'=>$x['item_type']==='WEIGHTED','unit'=>$x['item_type']==='WEIGHTED'?'KG':'','pizza'=>($x['category']??'')==='Pizza'||(int)$x['variants']>0,'desc'=>$x['description']??'','img'=>(MenuItemService::imgOut((string)$x['id'],$x['image_url'])?:('assets/menu_'.str_pad((string)(($i%12)+1),2,'0',STR_PAD_LEFT).'.jpg')),'variants'=>[],'kot'=>(int)$x['kot_print']!==0];$i++;}
  if($products){$vq=$p->prepare("SELECT menu_item_id,name,price FROM menu_item_variants WHERE site_id=? AND is_active=1 ORDER BY sort_order");$vq->execute([site_id()]);$vmap=[];foreach($vq->fetchAll() as $v){$vmap[$v['menu_item_id']][]=['name'=>$v['name'],'price'=>(float)$v['price']];}foreach($products as &$pp){if(!empty($vmap[$pp['id']])){$pp['variants']=$vmap[$pp['id']];$pp['pizza']=true;}}unset($pp);}
  $pr=$p->prepare("SELECT p.id,p.name,p.station_code FROM printers p WHERE p.site_id=? AND p.is_active=1 AND p.printer_type='KITCHEN'");$pr->execute([site_id()]);$printers=[];foreach($pr->fetchAll() as $x){$key=strtolower($x['station_code']?:'main');$printers[$key]=['id'=>$x['id'],'name'=>$x['name'],'station'=>$x['station_code']?:'Kitchen'];}
  $mc=$p->prepare("SELECT mc.id,mc.name,COALESCE(LOWER(NULLIF(p.station_code,'')),'main') printer FROM menu_categories mc LEFT JOIN menu_category_printer_routes r ON r.category_id=mc.id AND r.is_active=1 AND r.is_primary=1 LEFT JOIN printers p ON p.id=r.printer_id WHERE mc.site_id=? AND mc.deleted_at IS NULL ORDER BY mc.sort_order");$mc->execute([site_id()]);/* `id` bhi — delete ke liye naam se dhoondna parta tha. */
  $cats=array_map(fn($x)=>['id'=>$x['id'],'name'=>$x['name'],'icon'=>'•','printer'=>$x['printer']],$mc->fetchAll());
  /* V157 — `discount` bhi: POS customer chunte hi us ka tay-shuda
     discount bill par laga deta hai. Walk-in ka hamesha 0. */
  $cu=$p->prepare("SELECT c.id,c.full_name name,c.phone,c.customer_type type,COALESCE(c.discount_pct,0) discount,ca.address_text address,ca.area FROM customers c LEFT JOIN customer_addresses ca ON ca.customer_id=c.id AND ca.is_default=1 WHERE c.tenant_id=? AND c.status='ACTIVE' ORDER BY c.full_name LIMIT 300");$cu->execute([tenant_id()]);$customers=array_merge([['id'=>'walkin','name'=>'Walk-in Customer','phone'=>'','address'=>'','area'=>'','type'=>'Walk-in','discount'=>0]],array_map(function($x){$x['discount']=(float)($x['discount']??0);return $x;},$cu->fetchAll()));
  /* V198 — TABLE "OCCUPIED" KHULE BILL SE.
     `dining_tables.status` ko POS kabhi badalta hi nahi — is liye chalte
     bill wala table bhi "Available" dikhta tha. Ab: table par koi khula
     bill ho to OCCUPIED; warna wahi jo table par likha hai (RESERVED
     waghera), aur purana OCCUPIED bina bill ke -> AVAILABLE. */
  $tb=$p->prepare("SELECT dt.id,dt.display_name,
                          CASE WHEN EXISTS(SELECT 1 FROM orders o WHERE o.table_id=dt.id AND o.site_id=dt.site_id AND o.order_status='OPEN') THEN 'OCCUPIED'
                               WHEN dt.status='OCCUPIED' THEN 'AVAILABLE'
                               ELSE dt.status END AS status,
                          dt.seats
                     FROM dining_tables dt WHERE dt.site_id=? AND dt.is_active=1 ORDER BY dt.display_name");$tb->execute([site_id()]);$tables=$tb->fetchAll();
  /* ============================================================
     POS ko SIRF apni shift dikhani chahiye.

     Yeh query poore branch ki koi bhi khuli shift utha leti thi. Agar
     kisi doosre cashier ki shift khuli reh gayi ho (ya kal ki band na
     hui ho), to naya cashier login karta aur POS use "Shift S-xxxx"
     dikha deta — jabke uski apni koi shift hai hi nahi.

     Nateeja: strip par shift khuli nazar aati, button "Close account"
     kehta, magar close dabate hi server sach bolta:
     "No open shift" — kyunke `shift-close`/`shift-preview` dono
     `cashier_user_id = mera` par chalte hain. Cashier phans jata tha:
     na account khul sakta tha, na band ho sakta tha.

     Ab wahi shart yahan bhi: sirf MERI khuli shift.
     ============================================================ */
  /* V181 — POS ki patti par bhi account ka seedha number. */
  /* ============================================================
     V182 — `opened_at` BHI UTHAO.

     Yeh khana yahan se parha hi nahi jata tha, magar neeche
     `$pick` mein `$shift['opened_at']` istemal hota hai. Nateeja do
     cheezein thin:
       1. Har POS load par PHP warning: Undefined array key "opened_at"
       2. Shart `closed_at >= NULL` kabhi sach nahi hoti, is liye wo
          bill jin par account likha hi nahi gaya (tablet/QR ka order)
          Duplicate Bill ki fehrist mein KABHI nazar nahi aate thay.
     ============================================================ */
  $sh=$p->prepare("SELECT id,shift_no,shift_seq,opened_at FROM cashier_shifts
                    WHERE site_id=? AND cashier_user_id=? AND status='OPEN'
                    ORDER BY opened_at DESC LIMIT 1");
  $sh->execute([site_id(), current_user()['id'] ?? '']);$shift=$sh->fetch()?:null;
  if($shift)$shift['shift_no']=acct_show($shift['shift_seq']??null,(string)$shift['shift_no']);
  /* PEHLE 50 bills chunein, PHIR unki tafseel.
     Ek hi query paanch tables join kar ke phir sort karti thi — 6,000
     orders par MySQL ko 2,895 rows join karni partin, sirf 50 dikhane ke
     liye. 27 ms har POS load par, aur data barhne ke sath barhta jata.
     Ab andar wali query index se seedha 50 ids nikalti hai aur join
     unhi 50 par lagta hai. */
  /* V159 — yeh fehrist bhi KHULE ACCOUNT ki hai, aaj ki tareekh ki
     nahi. Warna raat 12 bajte hi "Duplicate Bill" ki list khali ho
     jati thi aur cashier apni hi shift ka bill dobara nahi nikaal
     sakta tha — halanke account abhi khula tha. (Tafseel ke liye
     posCounters ka note dekhein.) */
  /* V195 — fehrist ab alag function mein: page load aur har Duplicate
     click (pos-shift-bills) wahi chalate hain. */
  $shiftBills=self::shiftBills($shift,$date);
  /* V158 — `build`: POS ke footer aur "About" par asal build nazar aaye.
     Pehle wahan `var VERSION='POS v48'` likha hua tha — haath ka likha
     hua number jo V49 se V157 tak kabhi badla hi nahi. Support call par
     "kya version chal raha hai?" ka jawab GHALAT milta tha. Ab `VERSION`
     file se seedha aata hai. */
  $build=trim((string)@file_get_contents(\dirname(__DIR__,2).'/VERSION'));
  /* V242 — KOT ek parchi ya department-wise (Printers & Devices). */
  try{ $kotStyle=(string)(\Aio\Services\PrinterService::printSettings()['kot_style']??''); }catch(\Throwable $e){ $kotStyle=''; }
  return ['products'=>$products,'printers'=>$printers,'categories'=>$cats,'customers'=>$customers,'tables'=>$tables,'shift'=>$shift,'shiftBills'=>$shiftBills,'build'=>$build,'kotStyle'=>$kotStyle,'nextBill'=>self::billPrefix().str_pad((string)self::nextBill(),4,'0',STR_PAD_LEFT)]; }
 /**
  * V189 — kisi bhi ek din ke BAND bill, duplicate ki fehrist ke liye.
  *
  * `posBoot()` wali fehrist chalte account ki hoti hai aur safha load
  * hote waqt ek dafa banti hai. Yeh us se alag hai: cashier tareekh chun
  * kar us din ke bill mangwa sakta hai, taake kal ka bill dobara chhapne
  * ke liye Reports kholni na pare.
  *
  * Pehra wahi: `Scope::orderWhere()` (cashier apne, manager sab) aur
  * site ki shart — kisi doosre business ka bill kisi soorat nahi aata.
  *
  * @return array<int,array<string,mixed>>
  */
 /* ============================================================
    V195 — DUPLICATE KI FEHRIST: POORI SHIFT, HAR CLICK PAR TAAZA.

    Pehle (1) sirf aakhri 50 bill — 63 bills wali shift mein pehle 13
    ghayab, fehrist 0006 se shuru; (2) fehrist sirf POS khulte waqt
    banti thi, baad ke bill reload ke baghair nazar nahi aate the.
    Customer ko lagta "bill gum ho gaya".

    Ab yeh function POS boot aur `pos-shift-bills` (har Duplicate
    click) dono chalate hain. Had 1000 — ek shift mein is se zyada
    bill nahi bante; yeh sirf hifazat ki had hai.
    ============================================================ */
 public static function shiftBills(?array $shift, string $date): array
 {
  $p = DB::pdo();
  $pick = $shift
    ? ["WHERE site_id=? AND order_status='CLOSED'
             AND (shift_id=? OR (shift_id IS NULL AND closed_at>=?))",
       [site_id(), $shift['id'], $shift['opened_at']]]
    : ["WHERE site_id=? AND business_date=? AND order_status='CLOSED'",
       [site_id(), $date]];
  $sb=$p->prepare("SELECT o.bill_no,o.business_date,o.closed_at,o.service_mode,o.grand_total,
                          dt.display_name table_name,c.full_name customer_name,
                          pm.name payment_name,fi.provider_invoice_no fbr_no
                     FROM (SELECT id FROM orders
                            {$pick[0]}
                            ORDER BY closed_at DESC LIMIT 1000) pick
                     JOIN orders o ON o.id=pick.id
                     LEFT JOIN dining_tables dt ON dt.id=o.table_id
                     LEFT JOIN customers c ON c.id=o.customer_id
                     LEFT JOIN payments py ON py.order_id=o.id
                     LEFT JOIN payment_methods pm ON pm.id=py.payment_method_id
                     LEFT JOIN fiscal_invoices fi ON fi.order_id=o.id
                    ORDER BY o.closed_at DESC");$sb->execute($pick[1]);$shiftBills=[];
  /* ============================================================
     V177 — BILL NUMBER ASAL SHAKL MEIN, AUR TARTEEB NUMBER SE.

     Pehle yahan bill number ginti mein badal diya jata tha
     (`(int)preg_replace('/\D/','',...)`), yani `L41-0001` screen par
     `410001` ban kar aata tha. Jis customer ke node par prefix lagta
     hai, us ka cashier duplicate ki fehrist mein apna bill number
     pehchan hi nahi pata tha.

     Ab `billNo` wohi hai jo bill par chhapa hai. Ginti wali shakl
     `seq` mein alag rakhi hai — sirf TARTEEB ke liye, kyunke
     "0009" aur "0011" ko harf ke hisaab se nahi, number ke hisaab
     se lagna chahiye.

     `id` pehle bhi asal bill number tha aur reprint usi se chalta
     hai (`bill-pdf&bill=`), is liye reprint par koi asar nahi.
     ============================================================ */
  /* V182 — tarteeb ka number SIRF aakhri '-' ke baad se. V177 mein yahan
     poore bill number ke hindsay ginay jate thay, to `L206-0009` ka number
     2060009 ban jata aur wo bill fehrist mein bilkul ghalat jagah par
     chala jata tha. Jin customers ke bill par prefix nahi, un par koi
     farq nahi parta. */
  $billSeq=function($b){$p2=explode('-',(string)$b);return (int)preg_replace('/\D/','',(string)end($p2));};
  foreach($sb->fetchAll() as $x){$n=$billSeq($x['bill_no']);$shiftBills[]=['id'=>$x['bill_no'],'billNo'=>(string)$x['bill_no'],'seq'=>$n,'day'=>(string)$x['business_date'],'time'=>$x['closed_at']?date('h:i A',strtotime($x['closed_at'])):'','mode'=>self::modeLabel($x['service_mode']),'table'=>$x['table_name']?:'','customer'=>$x['customer_name']?:'Walk-in','amount'=>(float)$x['grand_total'],'payment'=>$x['payment_name']?:'','fbrNo'=>$x['fbr_no']?:''];}
  /* Tarteeb: bill number ke hisaab se barhte hue. */
  /* ============================================================
     V182 — TARTEEB: PEHLE DIN, PHIR NUMBER.

     Bill number HAR RAAT 1 se dobara shuru hota hai (`nextBill()`
     sirf `business_date = aaj` dekhta hai). Ek till subah 11 baje
     khul kar agli raat 2 baje band hota hai, to usi EK account mein
     pehle din ke 1..50 aur agle din ke 1,2,3 dono hote hain.

     Sirf number par tarteeb lagao to agle din ka "1" pehle din ke
     "1" ke sath ja chipakta hai aur fehrist be-tarteeb lagti hai.
     Ab pehle TAREEKH, phir number — yani bill usi tarteeb mein jis
     mein bane thay.
     ============================================================ */
  usort($shiftBills, fn($a,$b) => (strcmp((string)$a['day'],(string)$b['day']))
      ?: ($a['seq'] <=> $b['seq']) ?: strcmp((string)$a['billNo'],(string)$b['billNo']));
  return $shiftBills;
 }

 public static function billsOn(string $day): array
 {
    [$w, $a] = \Aio\Services\Scope::orderWhere('o');
    $q = DB::pdo()->prepare(
        "SELECT o.bill_no,o.business_date,o.closed_at,o.service_mode,o.grand_total,
                dt.display_name table_name, c.full_name customer_name,
                pm.name payment_name, fi.provider_invoice_no fbr_no
           FROM orders o
           LEFT JOIN dining_tables dt ON dt.id=o.table_id
           LEFT JOIN customers c ON c.id=o.customer_id
           LEFT JOIN payments py ON py.order_id=o.id
           LEFT JOIN payment_methods pm ON pm.id=py.payment_method_id
           LEFT JOIN fiscal_invoices fi ON fi.order_id=o.id
          WHERE o.site_id=? AND o.order_status='CLOSED'
            AND DATE(COALESCE(o.closed_at,o.created_at)) = ?
            AND $w
          ORDER BY CAST(NULLIF(REGEXP_REPLACE(
                        SUBSTRING_INDEX(o.bill_no,'-',-1),'[^0-9]',''),'') AS UNSIGNED),
                   o.bill_no
          LIMIT 300");
    $q->execute(array_merge([site_id(), $day], $a));
    $out = [];
    foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $x) {
        $out[] = ['id'=>$x['bill_no'],'billNo'=>(string)$x['bill_no'],
                  'day'=>(string)$x['business_date'],
                  'time'=>$x['closed_at'] ? date('h:i A', strtotime($x['closed_at'])) : '',
                  'mode'=>self::modeLabel($x['service_mode']),
                  'table'=>$x['table_name'] ?: '', 'customer'=>$x['customer_name'] ?: 'Walk-in',
                  'amount'=>(float)$x['grand_total'], 'payment'=>$x['payment_name'] ?: '',
                  'fbrNo'=>$x['fbr_no'] ?: ''];
    }
    return $out;
 }

 /** Har node ka apna bill prefix (offline package config se; cloud par khali).
  *  Is ke baghair offline aur online dono aaj ke din 0001 banate the aur
  *  cloud par unique (site,date,bill_no) takra kar ek doosre ko mita dete the. */
 public static function billPrefix(): string {
   $c = (string)(cfg('app.node_code') ?: '');
   $c = strtoupper(preg_replace('/[^A-Za-z0-9]/','',$c) ?? '');
   return $c !== '' ? substr($c,0,4).'-' : '';
 }
 public static function nextBill(): int {$p=DB::pdo();$pre=self::billPrefix();
   /* V204 — AAJ KE SAARE BILL, sirf aakhri 300 nahi. Din mein 300+ bill
      hon aur kal ka hold bill aaj charge ho (aaj ka bara number, magar
      kal ki banawat) to woh number "aakhri 300" mein nahi aata tha ->
      agla bill wahi number leta -> "Duplicate entry" -> har naya bill
      ruk jata. Index (site, date, bill_no) se sirf number parhe jate hain. */
   $q=$p->prepare("SELECT bill_no FROM orders WHERE site_id=? AND business_date=?");
   $q->execute([site_id(),today()]);$max=0;
   foreach($q->fetchAll() as $x){
     $b=(string)$x['bill_no'];
     // Sirf apne hi node ke numbers ginon - doosre node ka L1-0007 hamara
     // counter aage na barhaye.
     if($pre!==''){ if(strpos($b,$pre)!==0) continue; $b=substr($b,strlen($pre)); }
     elseif(preg_match('/^[A-Z0-9]{1,4}-/',$b)) continue;
     $n=(int)preg_replace('/\D/','',$b);$max=max($max,$n);
   }
   return $max+1;}
 public static function moduleData(string $page): ?array { $p=DB::pdo();$money=fn($n)=>'PKR '.number_format((float)$n,0);$tbl=null;$stats=[];
  if($page==='customers.html'){$q=$p->prepare("SELECT full_name,phone,(SELECT COUNT(*) FROM orders o WHERE o.customer_id=c.id) orders,(SELECT COALESCE(SUM(grand_total),0) FROM orders o WHERE o.customer_id=c.id AND o.order_status='CLOSED') spend,customer_type FROM customers c WHERE tenant_id=? AND status='ACTIVE' ORDER BY created_at DESC LIMIT 100");$q->execute([tenant_id()]);$rows=[];foreach($q->fetchAll() as $x)$rows[]=[$x['full_name'],$x['phone']?:'—',$x['orders'],$money($x['spend']),$x['customer_type'],'<span class="tag green">Active</span>'];$cnt=(int)$p->query("SELECT COUNT(*) FROM customers WHERE status='ACTIVE'")->fetchColumn();$stats=[$cnt,$cnt,0,'PKR 0'];$tbl=['headers'=>['Customer','Phone','Orders','Total Spend','Type','Status'],'rows'=>$rows];}
  elseif($page==='orders_management.html'){$q=$p->prepare("SELECT o.bill_no,o.service_mode,COALESCE(dt.display_name,c.full_name,'Walk-in') target,u.full_name waiter,(SELECT COUNT(*) FROM order_items i WHERE i.order_id=o.id) items,o.grand_total,o.order_status,o.opened_at FROM orders o LEFT JOIN dining_tables dt ON dt.id=o.table_id LEFT JOIN customers c ON c.id=o.customer_id LEFT JOIN users u ON u.id=o.waiter_user_id WHERE o.site_id=? AND o.order_status<>'CLOSED' ORDER BY o.opened_at DESC LIMIT 100");$q->execute([site_id()]);$rows=[];foreach($q->fetchAll() as $x)$rows[]=[$x['bill_no'],self::modeLabel($x['service_mode']),$x['target'],$x['waiter']?:'—',$x['items'],$money($x['grand_total']),$x['order_status'],floor((time()-strtotime($x['opened_at']))/60).'m'];$running=count($rows);$held=self::count($p,"SELECT COUNT(*) FROM orders WHERE site_id=? AND hold_status=1 AND order_status<>'CLOSED'",[site_id()]);$stats=[$running,$held,self::count($p,"SELECT COUNT(*) FROM kitchen_tickets WHERE site_id=? AND ticket_status IN ('NEW','PREPARING')",[site_id()]),self::count($p,"SELECT COUNT(*) FROM kitchen_tickets WHERE site_id=? AND ticket_status='READY'",[site_id()])];$tbl=['headers'=>['Bill','Mode','Table / Customer','Waiter','Items','Amount','Status','Age'],'rows'=>$rows];}
  elseif($page==='suppliers.html'){$q=$p->prepare("SELECT s.name,s.phone,(SELECT COUNT(*) FROM supplier_items si WHERE si.supplier_id=s.id) items,(SELECT COALESCE(SUM(gr.total_amount),0) FROM goods_receipts gr WHERE gr.supplier_id=s.id AND MONTH(gr.received_at)=MONTH(CURDATE()) AND YEAR(gr.received_at)=YEAR(CURDATE())) mtd,s.status FROM suppliers s WHERE s.tenant_id=? ORDER BY s.name");$q->execute([tenant_id()]);$rows=[];foreach($q->fetchAll() as $x)$rows[]=[$x['name'],$x['phone']?:'—',$x['items'],$money($x['mtd']),'PKR 0',$x['status']];$stats=[count($rows),'PKR 0',$money(array_sum(array_map(fn($r)=>(float)str_replace([',','PKR '],'',$r[3]),$rows))),'PKR 0'];$tbl=['headers'=>['Supplier','Contact','Items','MTD Purchases','Outstanding','Status'],'rows'=>$rows];}
  elseif($page==='reservations.html'){$q=$p->prepare("SELECT DATE_FORMAT(reservation_at,'%h:%i %p') tm,guest_name,guest_phone,guest_count,deposit_amount,status FROM reservations WHERE site_id=? AND DATE(reservation_at)>=CURDATE() ORDER BY reservation_at LIMIT 100");$q->execute([site_id()]);$rows=[];foreach($q->fetchAll() as $x)$rows[]=[$x['tm'],$x['guest_name'],$x['guest_phone']?:'—',$x['guest_count'],'—',$money($x['deposit_amount']),$x['status']];$stats=[self::count($p,"SELECT COUNT(*) FROM reservations WHERE site_id=? AND DATE(reservation_at)=CURDATE()",[site_id()]),self::count($p,"SELECT COUNT(*) FROM reservations WHERE site_id=? AND reservation_at BETWEEN NOW() AND DATE_ADD(NOW(),INTERVAL 2 HOUR)",[site_id()]),self::count($p,"SELECT COUNT(*) FROM reservations WHERE site_id=? AND status='WAITLIST'",[site_id()]),self::count($p,"SELECT COUNT(*) FROM reservations WHERE site_id=? AND DATE(reservation_at)=CURDATE() AND status='NO_SHOW'",[site_id()])];$tbl=['headers'=>['Time','Customer','Phone','Guests','Table','Deposit','Status'],'rows'=>$rows];}
  elseif($page==='delivery.html'){$q=$p->prepare("SELECT o.bill_no,c.full_name,d.delivery_area,o.grand_total,d.delivery_status,r.name rider FROM delivery_orders d JOIN orders o ON o.id=d.order_id LEFT JOIN customers c ON c.id=o.customer_id LEFT JOIN riders r ON r.id=d.rider_id WHERE d.site_id=? ORDER BY o.opened_at DESC LIMIT 100");$q->execute([site_id()]);$rows=[];foreach($q->fetchAll() as $x)$rows[]=[$x['bill_no'],$x['full_name']?:'Walk-in',$x['delivery_area']?:'—',$money($x['grand_total']),'—',$x['delivery_status'],$x['rider']?:'Not Assigned'];$stats=[self::count($p,"SELECT COUNT(*) FROM delivery_orders WHERE site_id=? AND delivery_status IN ('WAITING','READY')",[site_id()]),self::count($p,"SELECT COUNT(*) FROM delivery_orders WHERE site_id=? AND delivery_status IN ('PICKED_UP','ON_THE_WAY')",[site_id()]),self::count($p,"SELECT COUNT(*) FROM delivery_orders WHERE site_id=? AND DATE(delivered_at)=CURDATE()",[site_id()]),'—'];$tbl=['headers'=>['Order','Customer','Area','Amount','Payment','Status','Rider'],'rows'=>$rows];}
  elseif($page==='rider_management.html'){$q=$p->prepare("SELECT name,phone,status,cash_held FROM riders WHERE site_id=? ORDER BY name");$q->execute([site_id()]);$rows=[];foreach($q->fetchAll() as $x)$rows[]=[$x['name'],$x['phone']?:'—','—',$money($x['cash_held']),$x['status']];$stats=[count($rows),$money(array_sum(array_map(fn($x)=>(float)$x['cash_held'],$q->fetchAll()?:[]))),self::count($p,"SELECT COUNT(*) FROM delivery_orders WHERE site_id=? AND DATE(delivered_at)=CURDATE()",[site_id()]),'—'];$tbl=['headers'=>['Rider','Phone','Current Order','COD Held','Status'],'rows'=>$rows];}
  elseif($page==='expenses.html'){$q=$p->prepare("SELECT e.expense_no,ec.name category,e.amount,u.full_name,e.status FROM expenses e JOIN expense_categories ec ON ec.id=e.category_id LEFT JOIN users u ON u.id=e.created_by_user_id WHERE e.site_id=? ORDER BY e.expense_date DESC,e.created_at DESC LIMIT 100");$q->execute([site_id()]);$rows=[];foreach($q->fetchAll() as $x)$rows[]=[$x['expense_no'],$x['category'],$money($x['amount']),$x['full_name']?:'—',$x['status']];$today=self::sum($p,"SELECT COALESCE(SUM(amount),0) FROM expenses WHERE site_id=? AND expense_date=CURDATE()",[site_id()]);$month=self::sum($p,"SELECT COALESCE(SUM(amount),0) FROM expenses WHERE site_id=? AND MONTH(expense_date)=MONTH(CURDATE()) AND YEAR(expense_date)=YEAR(CURDATE())",[site_id()]);$stats=[$money($today),$money($month),self::count($p,"SELECT COUNT(*) FROM expenses WHERE site_id=? AND status='PENDING'",[site_id()]),'—'];$tbl=['headers'=>['Expense','Category','Amount','User','Status'],'rows'=>$rows];}
  elseif($page==='fbr.html'){$q=$p->prepare("SELECT o.bill_no,f.provider_invoice_no,f.status,f.retry_count FROM fiscal_invoices f JOIN orders o ON o.id=f.order_id WHERE f.site_id=? ORDER BY f.submitted_at DESC LIMIT 100");$q->execute([site_id()]);$rows=[];foreach($q->fetchAll() as $x)$rows[]=[$x['bill_no'],$x['provider_invoice_no']?:'Pending',$x['status'],$x['retry_count']];$stats=['Configured',self::count($p,"SELECT COUNT(*) FROM fiscal_invoices WHERE site_id=? AND DATE(COALESCE(submitted_at,NOW()))=CURDATE()",[site_id()]),'—',self::count($p,"SELECT COUNT(*) FROM fiscal_invoices WHERE site_id=? AND status IN ('FAILED','PENDING')",[site_id()])];$tbl=['headers'=>['Bill','FBR Invoice','Status','Retries'],'rows'=>$rows];}
  elseif($page==='printer_devices.html'){$q=$p->prepare("SELECT name,station_code,CONCAT(COALESCE(ip_address,''),IF(port_no IS NULL,'',CONCAT(':',port_no))) addr,printer_type,IF(is_active=1,'Online','Disabled') status FROM printers WHERE site_id=? ORDER BY name");$q->execute([site_id()]);$rows=array_map(fn($x)=>[$x['name'],$x['station_code']?:'—',$x['addr'],$x['printer_type'],$x['status']],$q->fetchAll());$stats=[self::count($p,"SELECT COUNT(*) FROM printers WHERE site_id=? AND printer_type='RECEIPT' AND is_active=1",[site_id()]),self::count($p,"SELECT COUNT(*) FROM printers WHERE site_id=? AND printer_type='KITCHEN' AND is_active=1",[site_id()]),self::count($p,"SELECT COUNT(*) FROM devices WHERE site_id=? AND device_type='KDS' AND status='ACTIVE'",[site_id()]),self::count($p,"SELECT COUNT(*) FROM devices WHERE site_id=? AND status='ACTIVE'",[site_id()])];$tbl=['headers'=>['Printer','Station','IP / Port','Type','Status'],'rows'=>$rows];}
  elseif($page==='multi_branch.html'){$q=$p->prepare("SELECT s.name,(SELECT COALESCE(SUM(o.grand_total),0) FROM orders o WHERE o.site_id=s.id AND o.business_date=CURDATE() AND o.order_status='CLOSED') sales,(SELECT COUNT(*) FROM orders o WHERE o.site_id=s.id AND o.business_date=CURDATE()) orders,s.status FROM sites s WHERE s.tenant_id=? ORDER BY s.name");$q->execute([tenant_id()]);$rows=[];foreach($q->fetchAll() as $x)$rows[]=[$x['name'],$money($x['sales']),$x['orders'],'—','—',$x['status']];$stats=[count($rows),$money(array_sum(array_map(fn($x)=>(float)$x[1],[]))),0,0];$tbl=['headers'=>['Branch','Sales Today','Orders','Stock Value','Open Shift','Status'],'rows'=>$rows];}
  elseif($page==='stock_transfer.html'){$q=$p->prepare("SELECT transfer_no,(SELECT name FROM sites WHERE id=t.from_site_id) fr,(SELECT name FROM sites WHERE id=t.to_site_id) too,transfer_date,status FROM stock_transfers t WHERE tenant_id=? ORDER BY created_at DESC LIMIT 100");$q->execute([tenant_id()]);$rows=array_map(fn($x)=>[$x['transfer_no'],$x['fr'],$x['too'],'—','—',$x['status']],$q->fetchAll());$stats=[self::count($p,"SELECT COUNT(*) FROM stock_transfers WHERE tenant_id=? AND status LIKE 'PENDING%'",[tenant_id()]),self::count($p,"SELECT COUNT(*) FROM stock_transfers WHERE tenant_id=? AND status='IN_TRANSIT'",[tenant_id()]),self::count($p,"SELECT COUNT(*) FROM stock_transfers WHERE tenant_id=? AND DATE(received_at)=CURDATE()",[tenant_id()]),0];$tbl=['headers'=>['Transfer','From','To','Items','Value','Status'],'rows'=>$rows];}
  elseif($page==='void_refund.html'){$q=$p->prepare("SELECT DATE_FORMAT(created_at,'%h:%i %p') tm,(SELECT bill_no FROM orders WHERE id=v.order_id) bill,'Item Void' type,void_qty,reason_code,approval_status FROM order_item_voids v WHERE site_id=? ORDER BY created_at DESC LIMIT 100");$q->execute([site_id()]);$rows=[];foreach($q->fetchAll() as $x)$rows[]=[$x['tm'],$x['bill'],$x['type'],$x['void_qty'],$x['reason_code'],$x['approval_status']];$stats=[count($rows),self::count($p,"SELECT COUNT(*) FROM order_item_voids WHERE site_id=? AND approval_status='APPROVED'",[site_id()]),self::count($p,"SELECT COUNT(*) FROM refunds WHERE site_id=? AND DATE(created_at)=CURDATE()",[site_id()]),self::count($p,"SELECT COUNT(*) FROM refunds WHERE site_id=? AND status='PENDING'",[site_id()])];$tbl=['headers'=>['Time','Bill','Type','Qty / Amount','Reason','Status'],'rows'=>$rows];}
  return ($tbl||$stats)?['stats'=>$stats,'table'=>$tbl]:null; }
 private static function count(PDO $p,string $sql,array $a):int{$q=$p->prepare($sql);$q->execute($a);return(int)$q->fetchColumn();}
 private static function sum(PDO $p,string $sql,array $a):float{$q=$p->prepare($sql);$q->execute($a);return(float)$q->fetchColumn();}
 private static function modeLabel(string $m):string{return ['DINE_IN'=>'Dine In','TAKEAWAY'=>'Takeaway','DELIVERY'=>'Home Delivery'][$m]??$m;}
}

// build: V242 build 2026-12-30
