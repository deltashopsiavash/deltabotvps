<?php
/** Reseller-wide invoice-scoped renewal accounting, separate from personal GB.
 * Reserved/uncertain operations remain counted, never silently refunded.
 * Existing historical invoices are not back-charged automatically. */
function deltaResellerRenewSchema($db): void {
    deltaQuotaQ($db,"CREATE TABLE IF NOT EXISTS delta_reseller_renewal_charges (
        invoice_key CHAR(64) CHARACTER SET ascii NOT NULL PRIMARY KEY,
        invoice_id INT NOT NULL UNIQUE,
        order_id INT NOT NULL,
        kind VARCHAR(20) NOT NULL,
        charge_gb DECIMAL(20,6) NOT NULL,
        accounted_gb DECIMAL(20,6) NOT NULL,
        state ENUM('reserved','applied','review') NOT NULL,
        created_at BIGINT NOT NULL,
        updated_at BIGINT NOT NULL,
        INDEX(order_id,state)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
// Read the same aggregate used by the reseller balance screen. For an
// already-claimed legacy volume invoice, exclude its old invoice contribution
// until the new ledger reservation exists. Never count the same invoice twice.
function deltaResellerRenewBuiltTotal($db,int $excludeInvoice=0): int {
    deltaResellerRenewSchema($db);
    deltaQuotaQ($db,"CREATE TABLE IF NOT EXISTS admin_service_quota_charges (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        op_key VARCHAR(100) NOT NULL UNIQUE,order_id INT NOT NULL,
        action_type VARCHAR(20) NOT NULL,gigabytes INT NOT NULL,
        created_at INT NOT NULL,INDEX(order_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $a=deltaQuotaOne($db,"SELECT COALESCE(SUM(CASE WHEN sp.id IS NULL THEN 0 WHEN COALESCE(sp.volume,0)<=0 THEN 30 WHEN COALESCE(sp.quota_charge_volume,0)>0 THEN sp.quota_charge_volume ELSE sp.volume END),0) AS spent FROM orders_list o LEFT JOIN server_plans sp ON sp.id=o.fileid WHERE o.status=1");
    $b=deltaQuotaOne($db,"SELECT COALESCE(SUM(GREATEST(COALESCE(p.volume,0),0)),0) AS spent FROM pays p LEFT JOIN delta_reseller_renewal_charges r ON r.invoice_id=p.id WHERE r.invoice_id IS NULL AND p.id<>? AND p.state IN ('approved','paid_with_wallet','paid') AND p.type LIKE 'INCREASE_VOLUME%'",'i',$excludeInvoice);
    $c=deltaQuotaOne($db,"SELECT COALESCE(SUM(gigabytes),0) AS spent FROM admin_service_quota_charges");
    $d=deltaQuotaOne($db,"SELECT COALESCE(SUM(accounted_gb),0) AS spent FROM delta_reseller_renewal_charges");
    return (int)round((float)$a['spent']+(float)$b['spent']+(float)$c['spent']+(float)$d['spent']);
}
function deltaResellerRenewLimit($db,int $rid,string $mother,int $charge,int $excludeInvoice=0): void {
    $rb=deltaMoveTable($mother,'reseller_bots');
    $row=deltaQuotaOne($db,"SELECT db_name,status,is_deleted,volume_quota_limit,volume_quota_base FROM $rb WHERE id=?",'i',$rid);
    $actual=deltaQuotaOne($db,"SELECT DATABASE() AS db");
    if(!$row||$row['db_name']!==($actual['db']??null)||(int)$row['status']!==1||!empty($row['is_deleted']))throw new RuntimeException('نمایندگی معتبر نیست.');
    $total=deltaResellerRenewBuiltTotal($db,$excludeInvoice);
    if($row['volume_quota_limit']!==null&&$charge>max(0,(int)$row['volume_quota_limit']-max(0,$total-(int)$row['volume_quota_base'])))throw new RuntimeException('سهمیه گیگ ربات نمایندگی کافی نیست؛ تمدید انجام نشد.');
}
function deltaResellerRenewPlanRaw(array $plan): float {
    $v=(float)($plan['volume']??0);$q=(float)($plan['quota_charge_volume']??0);
    return $v<=0?30.0:($q>0?$q:$v);
}
function deltaResellerRenewDayCost(int $days): int {
    if($days<=0)return 0;
    // Same pricing policy as manual service date extensions.
    return $days<=40?2:($days<=50?4:5);
}
function deltaResellerRenewAmounts(string $kind,array $old,array $new,float $volume,int $days): array {
    $oldRaw=deltaResellerRenewPlanRaw($old);
    if($kind==='FULL'){
        $newRaw=deltaResellerRenewPlanRaw($new);
        $charge=(int)ceil($newRaw);
        // Current orders already count their current plan. Retain the old
        // plan's contribution so replacing it never gives GB back.
        return [$charge,$charge+$oldRaw-$newRaw];
    }
    $charge=$kind==='DAY'?deltaResellerRenewDayCost($days):(int)ceil(max(0,$volume));
    return [$charge,(float)$charge];
}
function deltaResellerRenewFail(string $message,bool $review=false): object {
    return (object)['success'=>false,'msg'=>$message,'quota_review'=>$review];
}
function deltaResellerRenewReview($db,string $key,int $invoiceId): void {
    try{
        deltaQuotaExec($db,"UPDATE delta_reseller_renewal_charges SET state='review',updated_at=? WHERE invoice_key=? AND state='reserved'",'is',time(),$key);
        deltaQuotaExec($db,"UPDATE pays SET state='quota_review' WHERE id=? AND state NOT IN ('cancelled_by_user','rejected')",'i',$invoiceId);
    }catch(Throwable $e){error_log('Reseller renewal requires accounting review');}
}
/** Guard the actual remote operation, not merely invoice creation. */
function deltaResellerPgRenew($orderId,$days,$volume,$fullReset,$fullPlanId,string $hash,int $buyer): object {
    global $connection,$isChildBot,$currentBotInstanceId,$mainDbName;
    if(empty($isChildBot))return pgRenewApplyRemote($orderId,$days,$volume,$fullReset,$fullPlanId);
    $rid=(int)$currentBotInstanceId;$orderId=(int)$orderId;
    if($rid<=0||$hash===''||$buyer<=0)return deltaResellerRenewFail('فاکتور تمدید برای حسابداری نمایندگی معتبر نیست.');
    $key=hash('sha256',$hash);$lock='delta_svc_quota_'.$rid;
    $reserved=false;$started=false;$invoiceId=0;$locked=false;
    try{
        $got=deltaQuotaOne($connection,'SELECT GET_LOCK(?,10) AS ok','s',$lock);
        if((int)($got['ok']??0)!==1)return deltaResellerRenewFail('ربات در حال پردازش سهمیه است؛ دوباره تلاش کنید.');
        $locked=true;
        deltaResellerRenewSchema($connection);
        $pay=deltaQuotaOne($connection,"SELECT * FROM pays WHERE hash_id=? LIMIT 1",'s',$hash);
        if(!$pay||(int)$pay['user_id']!==$buyer||!preg_match('/^PG_RENEW_(FULL|VOLUME|DAY)_(\d+)_(\d+)$/D',(string)$pay['type'],$m)||(int)$m[2]!==$orderId)return deltaResellerRenewFail('فاکتور تمدید معتبر نیست.');
        $invoiceId=(int)$pay['id'];$kind=$m[1];$pid=(int)$m[3];
        $prior=deltaQuotaOne($connection,"SELECT state,invoice_id FROM delta_reseller_renewal_charges WHERE invoice_key=?",'s',$key);
        if($prior){
            // The invoice must never issue a second panel mutation.
            return deltaResellerRenewFail('این تمدید قبلاً ثبت شده یا نیازمند بررسی است؛ دوباره اجرا نکنید.',true);
        }
        if(!in_array((string)$pay['state'],['pending','processing','processing_receipt','processing_quota','paid','have_sent','need_admin'],true))return deltaResellerRenewFail('وضعیت فاکتور قابل تمدید نیست.');
        $order=deltaQuotaOne($connection,"SELECT * FROM orders_list WHERE id=? AND userid=? AND status=1 LIMIT 1",'ii',$orderId,(int)$pay['user_id']);
        if(!$order)return deltaResellerRenewFail('اشتراک متعلق به صاحب فاکتور نیست یا غیرفعال است.');
        $hold=deltaQuotaOne($connection,"SELECT invoice_id FROM delta_reseller_renewal_charges WHERE order_id=? AND state IN ('reserved','review') LIMIT 1",'i',$orderId);
        if($hold)return deltaResellerRenewFail('تمدید قبلی این سرویس نیازمند بررسی است.');
        $old=deltaQuotaOne($connection,"SELECT * FROM server_plans WHERE id=?",'i',(int)$order['fileid']);
        if(!$old)return deltaResellerRenewFail('پلن قبلی برای حسابداری موجود نیست.');
        $new=$old;
        if($kind==='FULL'){
            $new=deltaQuotaOne($connection,"SELECT * FROM server_plans WHERE id=? AND server_id=? AND type='pasarguard' AND active=1 AND COALESCE(show_full_renew,1)=1",'ii',$pid,(int)$order['server_id']);
            if(!$new||!$fullReset||(int)$fullPlanId!==$pid||(int)$new['days']!==(int)$days||abs((float)$new['volume']-(float)$volume)>0.000001)return deltaResellerRenewFail('پلن تمدید تغییر کرده یا معتبر نیست.');
        }else{
            $p=deltaQuotaOne($connection,"SELECT amount FROM pg_renew_plans WHERE id=? AND active=1 AND kind=?",'is',$pid,strtolower($kind));
            if(!$p||$fullReset||($kind==='DAY'?((int)$p['amount']!==(int)$days||(float)$volume!==0.0):(abs((float)$p['amount']-(float)$volume)>0.000001||(int)$days!==0)))return deltaResellerRenewFail('پلن افزایش زمان یا حجم معتبر نیست.');
        }
        [$charge,$counted]=deltaResellerRenewAmounts($kind,$old,$new,(float)$volume,(int)$days);
        if($charge<=0||$counted<0)return deltaResellerRenewFail('حجم حسابداری تمدید نامعتبر است.');
        // Use the live child DB and fresh mother limit, without a second
        // connection or a cached webhook reseller row.
        try{deltaResellerRenewLimit($connection,$rid,$mainDbName,$charge);}
        catch(RuntimeException $e){return deltaResellerRenewFail($e->getMessage());}
        // Commit reservation before any remote mutation. A process crash
        // leaves a counted, visible hold; never reissue the same invoice.
        $now=time();
        if(deltaQuotaExec($connection,"INSERT INTO delta_reseller_renewal_charges (invoice_key,invoice_id,order_id,kind,charge_gb,accounted_gb,state,created_at,updated_at) VALUES (?,?,?,?,?,?,'reserved',?,?)",'siisddii',$key,$invoiceId,$orderId,$kind,$charge,$charge,$now,$now)!==1)throw new RuntimeException('Reservation failed');
        $reserved=true;
        if(!$connection->begin_transaction())throw new RuntimeException('Renewal transaction failed');
        $started=true;
        $res=pgRenewApplyRemote($orderId,$days,$volume,$fullReset,$fullPlanId);
        if(!is_object($res)||empty($res->success)){
            $connection->rollback();$started=false;
            deltaResellerRenewReview($connection,$key,$invoiceId);
            return deltaResellerRenewFail('تمدید نیازمند بررسی مدیر است؛ برای جلوگیری از تمدید تکراری، سهمیه رزرو شده است.',true);
        }
        if(deltaQuotaExec($connection,"UPDATE delta_reseller_renewal_charges SET accounted_gb=?,state='applied',updated_at=? WHERE invoice_key=? AND state='reserved'",'dis',$counted,time(),$key)!==1)throw new RuntimeException('Renewal ledger completion failed');
        if(!$connection->commit())throw new RuntimeException('Renewal commit failed');
        $started=false;
        $res->reseller_quota_charge=$charge;
        return $res;
    }catch(Throwable $e){
        if($started){try{$connection->rollback();}catch(Throwable $ignored){}}
        if($reserved)deltaResellerRenewReview($connection,$key,$invoiceId);
        error_log('Reseller PG renewal accounting error: '.get_class($e).' line '.$e->getLine());
        return deltaResellerRenewFail($reserved?'تمدید نیازمند بررسی مدیر است؛ سهمیه رزرو شده است.':'حسابداری سهمیه در دسترس نیست؛ تمدید انجام نشد.',$reserved);
    }finally{
        if($locked){try{deltaQuotaOne($connection,'SELECT RELEASE_LOCK(?) AS ok','s',$lock);}catch(Throwable $ignored){}}
    }
}
