<?php
/** Local ownership migration only; never edits a remote VPN account. */
class DeltaMoveBlocked extends RuntimeException {}
// A shared host-wide lock for normal bot and cron requests. The transfer
// briefly upgrades to exclusive after preview, so remote panel operations
// in another config.php request cannot race with a move.
function deltaMoveGuardPath(): string {return '/var/lib/delta-reseller-transfer/operation.lock';}
function deltaMoveGuardEnter(): void {
    if(is_resource($GLOBALS['deltaMoveGuard']??null))return;
    $path=deltaMoveGuardPath();
    if(!file_exists($path)&&!is_link($path))return; // optional until operator prepares migration
    if(is_link($path)||!is_file($path))throw new RuntimeException('invalid transfer guard');
    $f=fopen($path,'r');
    if(!$f||!flock($f,LOCK_SH))throw new RuntimeException('transfer guard unavailable');
    $GLOBALS['deltaMoveGuard']=$f;
}
function deltaMoveExclusive(callable $fn){
    $f=$GLOBALS['deltaMoveGuard']??null;
    if(!is_resource($f))throw new DeltaMoveBlocked('قفل هماهنگی ربات آماده نیست. ابزار آماده‌سازی انتقال را اجرا کنید.');
    if(!flock($f,LOCK_EX|LOCK_NB)){
        flock($f,LOCK_SH);
        throw new DeltaMoveBlocked('ربات یا کار زمان‌بندی‌شده در حال پردازش است. دوباره در زمان کم‌ترافیک تلاش کنید.');
    }
    try{return $fn();}
    finally{flock($f,LOCK_SH);}
}
function deltaMoveIdent($s): string {
    if(!is_string($s)||!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$s))throw new DeltaMoveBlocked('شناسه دیتابیس معتبر نیست.');
    return chr(96).$s.chr(96);
}
function deltaMoveTable($db,$table): string {return deltaMoveIdent($db).'.'.deltaMoveIdent($table);}
function deltaMoveQuery($conn,$sql){
    $r=$conn->query($sql);
    if($r===false)throw new RuntimeException('database operation failed');
    return $r;
}
function deltaMoveRows($conn,$sql): array {return deltaMoveQuery($conn,$sql)->fetch_all(MYSQLI_ASSOC);}
function deltaMoveOne($conn,$sql): ?array {return deltaMoveQuery($conn,$sql)->fetch_assoc()?:null;}
function deltaMoveEngine($conn,$db,$table): string {
    deltaMoveIdent($db);deltaMoveIdent($table);
    $r=deltaMoveOne($conn,"SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA='".$db."' AND TABLE_NAME='".$table."'");
    return strtoupper((string)($r['ENGINE']??''));
}
function deltaMoveRequiredTables(): array {return ['orders_list','users','server_config','server_info','server_plans','pays'];}
function deltaMoveColumns($conn,$db,$table): array {
    return array_column(deltaMoveRows($conn,"SHOW COLUMNS FROM ".deltaMoveTable($db,$table)),'Field');
}
function deltaMoveHistorySchema($conn,$mother): void {
    $table=deltaMoveTable($mother,'delta_reseller_moved_orders');
    deltaMoveQuery($conn,"CREATE TABLE IF NOT EXISTS $table (
      source_order_id INT NOT NULL PRIMARY KEY, user_id BIGINT NOT NULL,
      target_reseller_id INT NOT NULL, target_order_id INT NOT NULL,
      source_plan_id INT NOT NULL, amount INT NOT NULL,
      quota_volume DECIMAL(20,6) NOT NULL, purchase_date VARCHAR(50) NOT NULL,
      moved_at BIGINT NOT NULL, actor BIGINT NOT NULL, KEY owner_history(user_id),
      UNIQUE KEY target_order(target_reseller_id,target_order_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function deltaMoveHistorySummary($uid): array {
    global $connection,$isChildBot,$mainDbName;
    $empty=['count'=>0,'amount'=>0,'volume'=>0,'last_plan'=>0];
    if(!empty($isChildBot)||!$connection||!is_string($mainDbName??null))return $empty;
    static $available=[];
    $db=$mainDbName;
    if(!array_key_exists($db,$available))$available[$db]=deltaMoveEngine($connection,$db,'delta_reseller_moved_orders')!=='';
    if(!$available[$db])return $empty;
    $uid=(int)$uid;$t=deltaMoveTable($db,'delta_reseller_moved_orders');
    $r=deltaMoveOne($connection,"SELECT COUNT(*) AS count,COALESCE(SUM(amount),0) AS amount,COALESCE(SUM(quota_volume),0) AS volume FROM $t WHERE user_id=$uid");
    $last=deltaMoveOne($connection,"SELECT source_plan_id FROM $t WHERE user_id=$uid ORDER BY source_order_id DESC LIMIT 1");
    return ['count'=>(int)$r['count'],'amount'=>(int)$r['amount'],'volume'=>(float)$r['volume'],'last_plan'=>(int)($last['source_plan_id']??0)];
}
function deltaMoveSameFields(array $a,array $b,array $ignore): bool {
    foreach($a as $k=>$v){
        if(in_array($k,$ignore,true))continue;
        if(!array_key_exists($k,$b)||($v===null)!==($b[$k]===null)||(string)$v!==(string)$b[$k])return false;
    }
    foreach($b as $k=>$v)if(!in_array($k,$ignore,true)&&!array_key_exists($k,$a))return false;
    return true;
}
function deltaMoveMatch(array $source,array $targets,array $ignore): ?array {
    $matches=[];
    foreach($targets as $target){
        if(deltaMoveSameFields($source,$target,$ignore)){
            if((int)$source['id']===(int)$target['id'])return $target;
            $matches[]=$target;
        }
    }
    return count($matches)===1?$matches[0]:null;
}
function deltaMoveCost(array $plan): float {
    $v=(float)($plan['volume']??0);$q=(float)($plan['quota_charge_volume']??0);
    return $v<=0?30.0:($q>0?$q:$v);
}
function deltaMoveUserCost(array $plan): float {
    $q=(float)($plan['quota_charge_volume']??0);return max(0,$q>0?$q:(float)($plan['volume']??0));
}
function deltaMoveIdentity(array $o, array $panels=[]): array {
    $sid=(int)$o['server_id'];$panel=$panels[$sid]??('unknown:'.$sid);$keys=[];
    foreach(['remark','uuid','token'] as $k){
        $v=trim((string)($o[$k]??''));
        if($v!==''&&$v!=='0')$keys[]=$panel.':'.$k.':'.hash('sha256',$k==='remark'?mb_strtolower($v,'UTF-8'):$v);
    }
    return $keys;
}
// An open invoice must block a transfer only if it can act on one of the
// moving services, or if its purpose/provisioning outcome is uncertain.
// No invoice is cancelled, modified, paid, or moved by this check.
function deltaMoveInvoiceBlocks(array $pay,array $orders,bool $isMother): bool {
    $type=(string)($pay['type']??'');
    $state=(string)($pay['state']??'');
    if(in_array($state,['processing','processing_receipt','processing_quota','quota_review'],true))return true;
    if(in_array($type,['BUY_SUB','INCREASE_WALLET','DELTA_APP_BUY'],true))return false;
    $oid=0;
    if($type==='RENEW_ACCOUNT'){
        $oid=(int)($pay['plan_id']??0);
    }elseif(preg_match('/^(?:INCREASE_(?:DAY|VOLUME)|PG_RENEW_(?:FULL|VOLUME|DAY))_(\d+)_\d+$/D',$type,$m)){
        $oid=(int)$m[1];
    }elseif($type==='RENEW_SCONFIG'){
        // Legacy external renewal can target a VPN identity rather than a local
        // order ID, including across databases. Fail closed on incomplete metadata.
        $raw=trim((string)($pay['description']??''));
        if($raw==='')return true;
        $meta=json_decode($raw,true);
        $uuid=is_array($meta)?trim((string)($meta['uuid']??'')):$raw;
        $remark=is_array($meta)?trim((string)($meta['remark']??'')):'';
        if($uuid===''&&$remark==='')return true;
        foreach($orders as $o){
            if($uuid!==''&&strcasecmp($uuid,(string)($o['uuid']??''))===0)return true;
            if($remark!==''&&mb_strtolower($remark,'UTF-8')===mb_strtolower((string)($o['remark']??''),'UTF-8'))return true;
            if(!is_array($meta)&&mb_strtolower($raw,'UTF-8')===mb_strtolower((string)($o['remark']??''),'UTF-8'))return true;
        }
        // External renewals with an incomplete identity cannot be proved unrelated.
        return !is_array($meta)||$uuid===''||$remark==='';
    }else return true;
    if($oid<=0)return true;
    // Local order IDs in the child database are independent of mother IDs.
    if(!$isMother)return false;
    foreach($orders as $o)if((int)$o['id']===$oid)return true;
    return false;
}
function deltaMoveBuildPlan($conn,$mother,int $rid,bool $lock=false): array {
    $s=$lock?' FOR UPDATE':'';
    if($rid<=0)throw new DeltaMoveBlocked('ربات مقصد معتبر نیست.');
    $rb=deltaMoveTable($mother,'reseller_bots');
    $bot=deltaMoveOne($conn,"SELECT id,owner_userid,db_name,status,is_deleted,expires_at,volume_quota_base,volume_quota_limit FROM $rb WHERE id=$rid".$s);
    $uid=(int)($bot['owner_userid']??0);$child=(string)($bot['db_name']??'');
    if(!$bot||$uid<=0||(int)$bot['status']!==1||!empty($bot['is_deleted'])||((int)$bot['expires_at']>0&&(int)$bot['expires_at']<=time())||$child===$mother||$child==='')throw new DeltaMoveBlocked('ربات نمایندگی فعال با دیتابیس مستقل یافت نشد.');
    deltaMoveIdent($child);
    foreach([$mother,$child] as $db)foreach(deltaMoveRequiredTables() as $t){
        if(deltaMoveEngine($conn,$db,$t)!=='INNODB')throw new DeltaMoveBlocked('دیتابیس برای انتقال امن آماده نیست. ابزار آماده‌سازی انتقال را روی سرور برای ربات #'.$rid.' اجرا کنید.');
    }
    if(deltaMoveEngine($conn,$mother,'reseller_bots')!=='INNODB'||deltaMoveEngine($conn,$mother,'delta_reseller_moved_orders')!=='INNODB')throw new DeltaMoveBlocked('دفتر انتقال آماده نیست؛ ابزار آماده‌سازی را اجرا کنید.');
    $morders=deltaMoveTable($mother,'orders_list');$corders=deltaMoveTable($child,'orders_list');
    $mc=deltaMoveColumns($conn,$mother,'orders_list');$cc=deltaMoveColumns($conn,$child,'orders_list');
    $sortedM=$mc;$sortedC=$cc;sort($sortedM);sort($sortedC);
    if($sortedM!==$sortedC||!in_array('delta_display_name',$mc,true)||!in_array('delta_transfer_source_id',$mc,true))throw new DeltaMoveBlocked('ساختار جدول سفارش‌های دو ربات یکسان نیست؛ ابتدا ابزار آماده‌سازی را اجرا کنید.');
    // Same exact filter as «سرویس‌های من»: no agent-only or hidden orders.
    $orders=deltaMoveRows($conn,"SELECT * FROM $morders WHERE userid='$uid' AND status=1 AND agent_bought=0 ORDER BY id".$s);
    if(!$orders)throw new DeltaMoveBlocked('اشتراکی در بخش سرویس‌های منِ مالک در ربات مادر باقی نمانده است.');
    $blockers=[];$unrelated=0;
    foreach([$mother,$child] as $db){
        $users=deltaMoveTable($db,'users');
        $rows=deltaMoveRows($conn,"SELECT id,userid FROM $users WHERE userid='$uid'".$s);
        if(count($rows)!==1)throw new DeltaMoveBlocked($db===$child?'مالک ابتدا باید در ربات نمایندگی خودش /start بزند.':'حساب مالک در ربات مادر یافت نشد یا تکراری است.');
        $pays=deltaMoveTable($db,'pays');
        $pending=deltaMoveRows($conn,"SELECT id,type,state,plan_id,description FROM $pays WHERE user_id=$uid AND COALESCE(state,'') IN ('pending','notyet','have_sent','need_admin','send','processing_receipt','processing_quota','quota_review','processing','waiting') ORDER BY id".$s);
        foreach($pending as $pay){
            if(!deltaMoveInvoiceBlocks($pay,$orders,$db===$mother)){$unrelated++;continue;}
            $blockers[]=['bot'=>$db===$mother?'مادر':'نمایندگی','id'=>(int)$pay['id'],'type'=>(string)($pay['type']??''),'state'=>(string)$pay['state']];
        }
    }
    if($blockers){
        $msg="انتقال به دلیل ".count($blockers)." فاکتور مرتبط با اشتراک یا دارای پردازش نامشخص متوقف شد.\n";
        foreach(array_slice($blockers,0,10) as $b)$msg.="\nربات ".$b['bot']." | #".$b['id']." | ".substr($b['type'],0,80)." | ".substr($b['state'],0,40);
        if(count($blockers)>10)$msg.="\nو ".(count($blockers)-10)." فاکتور دیگر.";
        throw new DeltaMoveBlocked($msg."\n\nفقط همین فاکتورها را بررسی کنید؛ فاکتورهای نامرتبط بدون تغییر باقی می‌مانند.");
    }
    $ms=deltaMoveTable($mother,'server_config');$cs=deltaMoveTable($child,'server_config');
    $mp=deltaMoveTable($mother,'server_plans');$cp=deltaMoveTable($child,'server_plans');
    $mi=deltaMoveTable($mother,'server_info');$ci=deltaMoveTable($child,'server_info');
    $history=deltaMoveTable($mother,'delta_reseller_moved_orders');
    $sourceServers=deltaMoveRows($conn,"SELECT * FROM $ms ORDER BY id".$s);
    $destServers=deltaMoveRows($conn,"SELECT * FROM $cs ORDER BY id".$s);
    $panelKeys=function($rows){$out=[];foreach($rows as $r)$out[(int)$r['id']]=hash('sha256',strtolower(trim((string)($r['type']??''))).'|'.strtolower(rtrim(trim((string)($r['panel_url']??'')),'/')));return $out;};
    $sourcePanels=$panelKeys($sourceServers);$destPanels=$panelKeys($destServers);
    $destPlans=deltaMoveRows($conn,"SELECT * FROM $cp ORDER BY id".$s);
    $destRows=deltaMoveRows($conn,"SELECT id,server_id,remark,uuid,token,delta_transfer_source_id,status,fileid FROM $corders".$s);
    $seen=[];$previous=[];
    foreach($destRows as $o){
        foreach(deltaMoveIdentity($o,$destPanels) as $key)$seen[$key]=true;
        if((int)$o['delta_transfer_source_id']>0)$previous[(int)$o['delta_transfer_source_id']]=true;
    }
    $moving=array_fill_keys(array_map('intval',array_column($orders,'id')),true);
    foreach(deltaMoveRows($conn,"SELECT id,server_id,remark,uuid,token FROM $morders".$s) as $other){
        if(isset($moving[(int)$other['id']]))continue;
        foreach(deltaMoveIdentity($other,$sourcePanels) as $key)$seen[$key]=true;
    }
    $serverMap=[];$serverFingerprints=[];$planMap=[];$mcounts=[];$ccounts=[];$total=0.0;$items=[];
    $planById=[];foreach($destPlans as $dp)$planById[(int)$dp['id']]=$dp;
    $before=0.0;foreach($destRows as $existing){if((int)$existing['status']===1&&isset($planById[(int)$existing['fileid']]))$before+=deltaMoveCost($planById[(int)$existing['fileid']]);}
    foreach($orders as $o){
        $id=(int)$o['id'];$sid=(int)$o['server_id'];$pid=(int)$o['fileid'];
        if(isset($previous[$id])||deltaMoveOne($conn,"SELECT source_order_id FROM $history WHERE source_order_id=$id".$s))throw new DeltaMoveBlocked('سفارش #'.$id.' قبلاً منتقل شده؛ هیچ رکوردی منتقل نشد.');
        // Preserve expired/scheduled rows that are still in My Services. A negative
        // deletion claim is ambiguous (the remote delete may already have happened).
        if((int)($o['delete_after']??0)<0)throw new DeltaMoveBlocked('وضعیت حذف سفارش #'.$id.' نامشخص است؛ ابتدا وضعیت آن را بررسی کنید.');
        if($sid<=0||$pid<=0||trim((string)$o['remark'])==='')throw new DeltaMoveBlocked('شناسه سرور/پلن سفارش #'.$id.' کامل نیست.');
        if(!isset($serverMap[$sid])){
            $src=deltaMoveOne($conn,"SELECT * FROM $ms WHERE id=$sid".$s);
            $dst=$src?deltaMoveMatch($src,$destServers,['id']):null;
            if(!$dst)throw new DeltaMoveBlocked('سرور مادر #'.$sid.' معادل یکتا و سازگار در نمایندگی ندارد.');
            $serverMap[$sid]=(int)$dst['id'];
            $serverFingerprints[$sid]=hash('sha256',serialize([$src,$dst]));
        }
        $dsid=$serverMap[$sid];$pk=$pid.':'.$dsid;
        if(!isset($planMap[$pk])){
            $p=deltaMoveOne($conn,"SELECT * FROM $mp WHERE id=$pid".$s);
            if(!$p||!in_array((int)$p['server_id'],[0,$sid],true))throw new DeltaMoveBlocked('پلن مادر #'.$pid.' با سرور سفارش سازگار نیست.');
            if(function_exists('npvPlanIsLockedPasarguard')&&npvPlanIsLockedPasarguard($p))throw new DeltaMoveBlocked('پلن قفل‌شده NPV #'.$pid.' به انتقال جداگانه کلید دستگاه نیاز دارد.');
            $expected=$p;$expected['server_id']=(int)$p['server_id']===0?0:$dsid;
            $dst=deltaMoveMatch($expected,$destPlans,['id','catid','fileid','title','price','descr','pic','active','step','date','secret_code','show_full_renew']);
            if(!$dst||(function_exists('npvPlanIsLockedPasarguard')&&npvPlanIsLockedPasarguard($dst)))throw new DeltaMoveBlocked('پلن مادر #'.$pid.' معادل سازگار در نمایندگی ندارد.');
            $planMap[$pk]=['source'=>$p,'target'=>$dst];
        }
        $p=$planMap[$pk]['source'];$dp=$planMap[$pk]['target'];
        $mapped=$o;$mapped['server_id']=$dsid;
        foreach(deltaMoveIdentity($mapped,$destPanels) as $key){
            if(isset($seen[$key]))throw new DeltaMoveBlocked('اشتراک #'.$id.' با رکورد موجود تداخل دارد؛ انتقال لغو شد.');
            $seen[$key]=true;
        }
        $mcounts[$sid]=($mcounts[$sid]??0)+1;$ccounts[$dsid]=($ccounts[$dsid]??0)+1;
        $total+=deltaMoveCost($dp);
        $items[]=['order'=>$o,'server'=>$dsid,'plan'=>(int)$dp['id'],'user_cost'=>deltaMoveUserCost($p)];
    }
    $capacities=[];
    foreach([[$mi,$mcounts,false],[$ci,$ccounts,true]] as [$table,$counts,$isTarget]){
        foreach($counts as $sid=>$n){
            $r=deltaMoveOne($conn,"SELECT id,ucount FROM $table WHERE id=".(int)$sid.$s);
            if(!$r||!preg_match('/^[0-9]{1,12}$/D',(string)$r['ucount']))throw new DeltaMoveBlocked('ظرفیت سرور #'.$sid.' معتبر نیست.');
            if($isTarget&&(int)$r['ucount']<$n)throw new DeltaMoveBlocked('ظرفیت سرور مقصد #'.$sid.' کافی نیست؛ نیاز به '.$n.' جایگاه دارد.');
            $capacities[]=[$isTarget,$sid,(int)$r['ucount'],$n];
        }
    }
    $adjust=(int)round($before+$total)-(int)round($before);
    $base=(int)$bot['volume_quota_base'];
    if($adjust<0||$base<0||$base+$adjust>2147483647)throw new DeltaMoveBlocked('مقدار سهمیه برای انتقال معتبر نیست.');
    $hash=hash('sha256',serialize([$rid,$uid,$child,$items,$serverMap,$serverFingerprints,$planMap,$capacities,$before,$base,$adjust]));
    return ['rid'=>$rid,'uid'=>$uid,'child'=>$child,'items'=>$items,'columns'=>$mc,'count'=>count($items),'source_counts'=>$mcounts,'target_counts'=>$ccounts,'adjust'=>$adjust,'unrelated_invoices'=>$unrelated,'hash'=>$hash];
}
function deltaMoveExecute($conn,$mother,int $rid,string $hash,int $actor): array {
    if(!preg_match('/^[a-f0-9]{64}$/D',$hash)||$actor<=0)throw new DeltaMoveBlocked('تأییدیه انتقال معتبر نیست.');
    $lock='delta_svc_quota_'.$rid;
    $got=deltaMoveOne($conn,"SELECT GET_LOCK('$lock',5) AS ok");
    if((int)($got['ok']??0)!==1)throw new DeltaMoveBlocked('ربات مقصد در حال پردازش درخواست دیگری است.');
    $started=false;
    try{
        if(!$conn->begin_transaction())throw new RuntimeException('transaction start failed');$started=true;
        $p=deltaMoveBuildPlan($conn,$mother,$rid,true);
        if(!hash_equals($hash,$p['hash']))throw new DeltaMoveBlocked('اطلاعات از زمان پیش‌نمایش تغییر کرده؛ دوباره پیش‌نمایش بگیرید.');
        $child=$p['child'];$uid=$p['uid'];$morders=deltaMoveTable($mother,'orders_list');$corders=deltaMoveTable($child,'orders_list');
        $hist=deltaMoveTable($mother,'delta_reseller_moved_orders');$rb=deltaMoveTable($mother,'reseller_bots');
        $cols=array_values(array_diff($p['columns'],['id']));
        $dest=implode(',',array_map('deltaMoveIdent',$cols));
        $audit=$conn->prepare("INSERT INTO $hist (source_order_id,user_id,target_reseller_id,target_order_id,source_plan_id,amount,quota_volume,purchase_date,moved_at,actor) VALUES (?,?,?,?,?,?,?,?,?,?)");
        if(!$audit)throw new RuntimeException('audit prepare failed');
        $now=time();
        foreach($p['items'] as $item){
            $o=$item['order'];$id=(int)$o['id'];$sid=(int)$item['server'];$pid=(int)$item['plan'];
            $expr=[];
            foreach($cols as $col)$expr[]=$col==='server_id'?(string)$sid:($col==='fileid'?(string)$pid:($col==='delta_transfer_source_id'?(string)$id:deltaMoveIdent($col)));
            deltaMoveQuery($conn,"INSERT INTO $corders ($dest) SELECT ".implode(',',$expr)." FROM $morders WHERE id=$id AND userid='$uid' AND status=1 AND agent_bought=0");
            if($conn->affected_rows!==1)throw new RuntimeException('order insert count mismatch');
            $newId=(int)$conn->insert_id;$oldPlan=(int)$o['fileid'];$amount=(int)$o['amount'];$volume=(float)$item['user_cost'];$date=(string)$o['date'];
            if($newId<=0)throw new RuntimeException('new order id missing');
            $copy=deltaMoveOne($conn,"SELECT * FROM $corders WHERE id=$newId");
            if(!$copy||!deltaMoveSameFields($o,$copy,['id','server_id','fileid','delta_transfer_source_id'])||(int)$copy['server_id']!==$sid||(int)$copy['fileid']!==$pid||(int)$copy['delta_transfer_source_id']!==$id)throw new RuntimeException('destination verification failed');
            $audit->bind_param('iiiiiidsii',$id,$uid,$rid,$newId,$oldPlan,$amount,$volume,$date,$now,$actor);
            if(!$audit->execute()||$audit->affected_rows!==1)throw new RuntimeException('audit insert failed');
            deltaMoveQuery($conn,"DELETE FROM $morders WHERE id=$id AND userid='$uid'");
            if($conn->affected_rows!==1)throw new RuntimeException('source delete count mismatch');
        }
        $audit->close();
        foreach($p['source_counts'] as $sid=>$n)deltaMoveQuery($conn,"UPDATE ".deltaMoveTable($mother,'server_info')." SET ucount=CAST(ucount AS UNSIGNED)+".(int)$n." WHERE id=".(int)$sid);
        foreach($p['target_counts'] as $sid=>$n)deltaMoveQuery($conn,"UPDATE ".deltaMoveTable($child,'server_info')." SET ucount=CAST(ucount AS UNSIGNED)-".(int)$n." WHERE id=".(int)$sid);
        deltaMoveQuery($conn,"UPDATE $rb SET volume_quota_base=COALESCE(volume_quota_base,0)+".(int)$p['adjust']." WHERE id=$rid");
        if(!$conn->commit())throw new RuntimeException('commit failed');
        $started=false;
        return ['count'=>$p['count'],'uid'=>$uid,'rid'=>$rid];
    }catch(Throwable $e){if($started)$conn->rollback();throw $e;}
    finally{try{deltaMoveQuery($conn,"SELECT RELEASE_LOCK('$lock')");}catch(Throwable $ignored){}}
}
function deltaMoveAdminHandle(): bool {
    global $connection,$mainDbName,$dbName,$data,$from_id,$chat_id,$admin,$userInfo,$isChildBot;
    $data=(string)($data??'');
    if(!preg_match('/^rbMove(?:Preview|Confirm|Cancel)_(\d+)(?:_([a-f0-9]{12}))?$/D',$data,$m))return false;
    if(!empty($isChildBot)||(int)$from_id<=0||(int)$from_id!==(int)$admin||(int)$chat_id!==(int)$from_id||$dbName!==$mainDbName){
        answerQuery('این عملیات فقط در گفتگوی خصوصی مدیر اصلی ربات مادر مجاز است.',true);return true;
    }
    answerQuery();$rid=(int)$m[1];$back='adminResBot_'.$rid;
    try{
        if(str_starts_with($data,'rbMoveCancel_')){
            setUser('none','step');setUser('','temp');
            sendMessage('انتقال لغو شد.',deltaSvcKb([[['text'=>'🔙 بازگشت','callback_data'=>$back]]]),'HTML');return true;
        }
        if(str_starts_with($data,'rbMovePreview_')){
            $p=deltaMoveBuildPlan($connection,$mainDbName,$rid);
            $nonce=bin2hex(random_bytes(6));
            setUser('rbMoveConfirm_'.$rid.'_'.$nonce,'step');
            setUser(json_encode(['hash'=>$p['hash'],'until'=>time()+300]),'temp');
            $msg="🔄 <b>انتقال یکجای اشتراک‌ها</b>\n\nربات مقصد: #".$rid."\nآیدی مالک در هر دو ربات: <code>".$p['uid']."</code>\nتعداد اشتراک‌های قابل انتقال: <b>".$p['count']."</b>\nفاکتورهای نامرتبط (بدون تغییر): <b>".$p['unrelated_invoices']."</b>\n\nاشتراک‌ها از سرویس‌های من در ربات مادر برداشته و به سرویس‌های من همین مالک در نمایندگی منتقل می‌شوند.\nلینک، حجم و اعتبار در پنل تغییر نمی‌کند. پرداخت‌ها در مادر می‌مانند و سهمیه قبلی نمایندگی حفظ می‌شود.\n⚠️ هنگام انتقال، خرید/تمدید/حذف یا تغییر تنظیمات این سرویس‌ها انجام نشود.\n\nانتقال قطعی انجام شود؟";
            sendMessage($msg,deltaSvcKb([[['text'=>'✅ انتقال همه اشتراک‌ها','callback_data'=>'rbMoveConfirm_'.$rid.'_'.$nonce]],[['text'=>'❌ انصراف','callback_data'=>'rbMoveCancel_'.$rid]]]),'HTML');
        }else{
            if(($userInfo['step']??'')!==$data||empty($m[2]))throw new DeltaMoveBlocked('تأییدیه منقضی شده؛ دوباره پیش‌نمایش بگیرید.');
            $draft=json_decode((string)($userInfo['temp']??''),true);
            if(!is_array($draft)||($draft['until']??0)<time())throw new DeltaMoveBlocked('مهلت تأییدیه تمام شده؛ دوباره پیش‌نمایش بگیرید.');
            $r=deltaMoveExclusive(fn()=>deltaMoveExecute($connection,$mainDbName,$rid,(string)$draft['hash'],(int)$from_id));
            setUser('none','step');setUser('','temp');
            sendMessage("✅ انتقال کامل انجام شد.\n\nتعداد: <b>".$r['count']."</b>\nربات مقصد: #".$rid."\nمالک: <code>".$r['uid']."</code>",deltaSvcKb([[['text'=>'🔙 بازگشت','callback_data'=>$back]]]),'HTML');
        }
    }catch(DeltaMoveBlocked $e){
        setUser('none','step');setUser('','temp');
        sendMessage('⚠️ '.htmlspecialchars($e->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),deltaSvcKb([[['text'=>'🔙 بازگشت','callback_data'=>$back]]]),'HTML');
    }catch(Throwable $e){
        error_log('Delta reseller bulk transfer failed');setUser('none','step');setUser('','temp');
        sendMessage('❌ انتقال تأیید نشد. وضعیت هر دو ربات را بررسی و پیش‌نمایش جدید بگیرید.',deltaSvcKb([[['text'=>'🔙 بازگشت','callback_data'=>$back]]]),'HTML');
    }
    return true;
}
function deltaSubscriptionName(array $order): string {
    $name=trim((string)($order['delta_display_name']??''));
    return $name!==''?$name:trim((string)($order['remark']??''));
}
function deltaSubscriptionValidName(string $name): bool {
    return $name!==''&&preg_match('//u',$name)===1&&mb_strlen($name,'UTF-8')<=100&&!preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u',$name);
}
