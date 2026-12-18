<?php
/** Permanent, database-scoped personal GB accounting. Never derive new balances from live orders. */
function deltaQuotaQ($db,$sql){
    $r=$db->query($sql);
    if($r===false)throw new RuntimeException('Quota database operation failed');
    return $r;
}
function deltaQuotaStmt($db,$sql,$types='',...$args){
    $s=$db->prepare($sql);
    if(!$s)throw new RuntimeException('Quota statement preparation failed');
    if($types!==''&&!$s->bind_param($types,...$args))throw new RuntimeException('Quota bind failed');
    if(!$s->execute())throw new RuntimeException('Quota statement execution failed');
    return $s;
}
function deltaQuotaOne($db,$sql,$types='',...$args){
    $s=deltaQuotaStmt($db,$sql,$types,...$args);
    $r=$s->get_result()->fetch_assoc();$s->close();return $r?:null;
}
function deltaQuotaExec($db,$sql,$types='',...$args){
    $s=deltaQuotaStmt($db,$sql,$types,...$args);
    $n=$s->affected_rows;$s->close();return $n;
}
function deltaQuotaTx($db,callable $fn){
    if(!$db->begin_transaction())throw new RuntimeException('Quota transaction unavailable');
    try{$r=$fn();if(!$db->commit())throw new RuntimeException('Quota commit failed');return $r;}
    catch(Throwable $e){$db->rollback();throw $e;}
}
function deltaQuotaKey($hash){return hash('sha256',(string)$hash);}
function deltaQuotaReady($db){
    $r=deltaQuotaOne($db,"SELECT version FROM delta_user_quota_meta WHERE id=1");
    if((int)($r['version']??0)!==1)throw new RuntimeException('Personal quota migration not complete');
}
function deltaQuotaAvailable($row){
    if(!$row||$row['limit_gb']===null)return null;
    return max(0,(int)$row['limit_gb']-(int)$row['used_gb']-(int)$row['reserved_gb']);
}
function deltaQuotaAccount($db,$uid,$lock=false){
    return deltaQuotaOne($db,"SELECT * FROM delta_user_quota_accounts WHERE user_id=?".($lock?" FOR UPDATE":""),'i',(int)$uid);
}
function deltaQuotaEvent($db,$uid,$key,$kind,$gb,$before,$after,$hash='',$order=0,$actor=0){
    deltaQuotaExec($db,"INSERT INTO delta_user_quota_ledger
        (user_id,event_key,kind,gigabytes,balance_before,balance_after,invoice_hash,order_id,actor,created_at)
        VALUES(?,?,?,?,?,?,?,?,?,?)",'issiiisiii',(int)$uid,(string)$key,(string)$kind,(int)$gb,
        $before,$after,(string)$hash,(int)$order,(int)$actor,time());
}
function deltaQuotaLockAccount($db,$uid){
    // All debit, reservation and admin operations use this same row lock.
    deltaQuotaExec($db,"INSERT IGNORE INTO delta_user_quota_accounts(user_id,limit_gb,used_gb,reserved_gb) VALUES(?,NULL,0,0)",'i',(int)$uid);
    return deltaQuotaAccount($db,$uid,true);
}
function deltaQuotaSchema($db){
    deltaQuotaQ($db,"CREATE TABLE IF NOT EXISTS delta_user_quota_meta(id TINYINT PRIMARY KEY,version INT NOT NULL) ENGINE=InnoDB");
    deltaQuotaQ($db,"CREATE TABLE IF NOT EXISTS delta_user_quota_accounts(
        user_id BIGINT NOT NULL PRIMARY KEY,limit_gb BIGINT NULL,
        used_gb BIGINT NOT NULL DEFAULT 0,reserved_gb BIGINT NOT NULL DEFAULT 0,
        KEY quota_limit(limit_gb)) ENGINE=InnoDB");
    deltaQuotaQ($db,"CREATE TABLE IF NOT EXISTS delta_user_quota_ledger(
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id BIGINT NOT NULL,
        event_key VARCHAR(100) CHARACTER SET ascii NOT NULL UNIQUE,
        kind VARCHAR(32) CHARACTER SET ascii NOT NULL,gigabytes BIGINT NOT NULL,
        balance_before BIGINT NULL,balance_after BIGINT NULL,invoice_hash TEXT NOT NULL,
        order_id BIGINT NOT NULL DEFAULT 0,actor BIGINT NOT NULL DEFAULT 0,
        created_at BIGINT NOT NULL,KEY user_history(user_id,id)) ENGINE=InnoDB");
    deltaQuotaQ($db,"CREATE TABLE IF NOT EXISTS delta_user_quota_holds(
        invoice_key CHAR(64) CHARACTER SET ascii PRIMARY KEY,invoice_hash TEXT NOT NULL,
        user_id BIGINT NOT NULL,unit_gb BIGINT NOT NULL,units INT NOT NULL,
        remaining_gb BIGINT NOT NULL,status VARCHAR(20) CHARACTER SET ascii NOT NULL,
        created_at BIGINT NOT NULL,KEY user_status(user_id,status)) ENGINE=InnoDB");
    $col=deltaQuotaOne($db,"SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='pays' AND COLUMN_NAME='delta_quota_gb'");
    if(!(int)$col['c'])deltaQuotaQ($db,"ALTER TABLE pays ADD COLUMN delta_quota_gb BIGINT NOT NULL DEFAULT 0");
}
function deltaQuotaMigrateDb($db,$name,$mother){
    // Called with all HTTP and cron workers drained, or for a new empty child DB.
    $previous=deltaQuotaOne($db,"SELECT DATABASE() AS db")['db'];
    if(!$db->select_db($name))throw new RuntimeException('Quota database selection failed');
    try{
        foreach(['orders_list','pays'] as $table){
            $r=deltaQuotaOne($db,"SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?",'s',$table);
            if(strtoupper((string)($r['ENGINE']??''))!=='INNODB')throw new RuntimeException('Quota needs transactional '.$table);
        }
        deltaQuotaSchema($db);
        if(deltaQuotaOne($db,"SELECT version FROM delta_user_quota_meta WHERE id=1")){deltaQuotaReady($db);return;}
        deltaQuotaTx($db,function()use($db,$name,$mother){
            $limits=[];$bases=[];
            $rs=deltaQuotaQ($db,"SELECT type,value FROM setting WHERE LEFT(type,22)='USER_BUY_VOLUME_LIMIT_' OR LEFT(type,21)='USER_BUY_VOLUME_BASE_' ORDER BY id");
            while($row=$rs->fetch_assoc()){
                if(!preg_match('/^USER_BUY_VOLUME_(LIMIT|BASE)_(\d+)$/D',$row['type'],$m))continue;
                $uid=(int)$m[2];$raw=trim((string)$row['value']);
                $val=$raw!==''&&is_numeric($raw)?max(0,(int)$raw):null;
                if($m[1]==='LIMIT'){
                    if(array_key_exists($uid,$limits)&&$limits[$uid]!==$val)throw new RuntimeException('Conflicting legacy quota limits for '.$uid);
                    $limits[$uid]=$val;
                }else{
                    $val=$val??0;
                    if(array_key_exists($uid,$bases)&&$bases[$uid]!==$val)throw new RuntimeException('Conflicting legacy quota bases for '.$uid);
                    $bases[$uid]=$val;
                }
            }
            $totals=[];
            $transfer=deltaQuotaOne($db,"SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='orders_list' AND COLUMN_NAME='delta_transfer_source_id'");
            $filter=(int)$transfer['c']?" AND o.delta_transfer_source_id IS NULL":"";
            $rs=deltaQuotaQ($db,"SELECT o.userid,COALESCE(SUM(GREATEST(0,CASE WHEN COALESCE(sp.quota_charge_volume,0)>0 THEN sp.quota_charge_volume ELSE COALESCE(sp.volume,0) END)),0) AS v
                FROM orders_list o LEFT JOIN server_plans sp ON sp.id=o.fileid WHERE o.status=1".$filter." GROUP BY o.userid");
            while($r=$rs->fetch_assoc())$totals[(int)$r['userid']]=(float)$r['v'];
            $rs=deltaQuotaQ($db,"SELECT user_id,COALESCE(SUM(GREATEST(0,COALESCE(volume,0))),0) AS v FROM pays
                WHERE (state IN ('approved','paid_with_wallet','paid') AND type LIKE 'INCREASE_VOLUME%')
                OR (state IN ('processing_quota','paid_with_quota') AND type LIKE 'PG_RENEW_%') GROUP BY user_id");
            while($r=$rs->fetch_assoc()){$u=(int)$r['user_id'];$totals[$u]=($totals[$u]??0)+(float)$r['v'];}
            if($name===$mother){
                $exists=deltaQuotaOne($db,"SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='delta_reseller_moved_orders'");
                if((int)$exists['c']){
                    $rs=deltaQuotaQ($db,"SELECT user_id,SUM(quota_volume) AS v FROM delta_reseller_moved_orders GROUP BY user_id");
                    while($r=$rs->fetch_assoc()){$u=(int)$r['user_id'];$totals[$u]=($totals[$u]??0)+(float)$r['v'];}
                }
            }
            foreach($limits as $uid=>$limit){
                if($limit===null)continue;
                $used=max(0,(int)round($totals[$uid]??0)-($bases[$uid]??0));
                deltaQuotaExec($db,"INSERT INTO delta_user_quota_accounts(user_id,limit_gb,used_gb,reserved_gb) VALUES(?,?,?,0)",'iii',$uid,$limit,$used);
                deltaQuotaEvent($db,$uid,'opening:'.$uid,'opening',$used,null,max(0,$limit-$used));
            }
            // Old zero-price BUY_SUB quotes have no trustworthy quota snapshot. Requote,
            // never turn an old free invoice into a paid invoice or revive a paid order.
            deltaQuotaQ($db,"UPDATE pays p JOIN delta_user_quota_accounts a ON a.user_id=p.user_id
                SET p.delta_quota_gb=-1 WHERE p.type='BUY_SUB' AND p.price=0 AND p.state='pending' AND a.limit_gb IS NOT NULL AND p.delta_quota_gb=0");
            deltaQuotaQ($db,"INSERT INTO delta_user_quota_meta(id,version) VALUES(1,1)");
        });
    }finally{if($previous!==null)$db->select_db($previous);}
}
// Only an unopened initial migration may be undone, while all workers are stopped.
function deltaQuotaRollbackOpening($db,$name){
    $previous=deltaQuotaOne($db,"SELECT DATABASE() AS db")['db'];
    if(!$db->select_db($name))throw new RuntimeException('Quota database selection failed');
    try{
        $exists=deltaQuotaOne($db,"SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='delta_user_quota_meta'");
        if(!(int)$exists['c'])return;
        if(!deltaQuotaOne($db,"SELECT version FROM delta_user_quota_meta WHERE id=1"))return;
        deltaQuotaTx($db,function()use($db){
            if(deltaQuotaOne($db,"SELECT id FROM delta_user_quota_ledger WHERE kind<>'opening' LIMIT 1")||
               deltaQuotaOne($db,"SELECT invoice_key FROM delta_user_quota_holds LIMIT 1"))
                throw new RuntimeException('Quota already used; refusing legacy runtime rollback');
            deltaQuotaQ($db,"UPDATE pays SET delta_quota_gb=0 WHERE delta_quota_gb=-1");
            deltaQuotaQ($db,"DELETE FROM delta_user_quota_ledger WHERE kind='opening'");
            deltaQuotaQ($db,"DELETE FROM delta_user_quota_accounts");
            deltaQuotaQ($db,"DELETE FROM delta_user_quota_meta WHERE id=1");
        });
    }finally{if($previous!==null)$db->select_db($previous);}
}
function deltaQuotaRead($uid){
    global $connection;
    deltaQuotaReady($connection);
    return deltaQuotaAccount($connection,(int)$uid)?:['limit_gb'=>null,'used_gb'=>0,'reserved_gb'=>0];
}
function deltaQuotaAdmin($uid,$mode,$amount=0){
    global $connection,$from_id;
    $uid=(int)$uid;$amount=(int)$amount;
    if($uid<=0||$amount<0)throw new InvalidArgumentException('Invalid quota adjustment');
    deltaQuotaReady($connection);
    return deltaQuotaTx($connection,function()use($connection,$uid,$mode,$amount,$from_id){
        $a=deltaQuotaLockAccount($connection,$uid);
        $limit=$a['limit_gb']===null?null:(int)$a['limit_gb'];$used=(int)$a['used_gb'];$held=(int)$a['reserved_gb'];
        $before=deltaQuotaAvailable($a);
        if($held>0&&in_array($mode,['zero','normal','reset'],true))throw new RuntimeException('سهمیه رزروشده در حال بررسی است؛ ابتدا سفارش را تعیین تکلیف کنید.');
        switch($mode){
            case 'inc':$limit=max($limit??0,$used)+$amount;break;
            case 'dec':$limit=max($used+$held,($limit??0)-$amount);break;
            case 'set':if($amount<$used+$held&&$held>0)throw new RuntimeException('مقدار جدید کمتر از سهمیه رزروشده است.');$limit=$amount;break;
            case 'zero':$limit=0;break;
            case 'normal':$limit=null;$used=0;break;
            case 'reset':$used=0;break;
            default:throw new InvalidArgumentException('Unknown quota adjustment');
        }
        deltaQuotaExec($connection,"UPDATE delta_user_quota_accounts SET limit_gb=?,used_gb=? WHERE user_id=?",'iii',$limit,$used,$uid);
        $after=$limit===null?null:max(0,$limit-$used-$held);
        deltaQuotaEvent($connection,$uid,'admin:'.bin2hex(random_bytes(16)),'admin_'.$mode,$amount,$before,$after,'',0,(int)($from_id??0));
        return $limit;
    });
}
function deltaQuotaMarkInvoice($hash,$uid,$total){
    global $connection;
    if($total<=0)throw new RuntimeException('Invalid quota invoice volume');
    if(deltaQuotaExec($connection,"UPDATE pays SET delta_quota_gb=? WHERE hash_id=? AND user_id=? AND state='pending' AND price=0 AND type='BUY_SUB'",'isi',(int)$total,(string)$hash,(int)$uid)!==1)
        throw new RuntimeException('Quota invoice changed; create another invoice');
}
function deltaQuotaReserve($pay,$uid,$unit,$units,$renew=false){
    global $connection;
    $uid=(int)$uid;$unit=(int)$unit;$units=(int)$units;$total=$unit*$units;$hash=(string)$pay['hash_id'];$key=deltaQuotaKey($hash);
    if($unit<=0||$units<=0||$total<=0)throw new RuntimeException('حجم سهمیه فاکتور معتبر نیست.');
    deltaQuotaReady($connection);
    return deltaQuotaTx($connection,function()use($connection,$pay,$uid,$unit,$units,$total,$hash,$key,$renew){
        $a=deltaQuotaLockAccount($connection,$uid);$before=deltaQuotaAvailable($a);
        $fresh=deltaQuotaOne($connection,"SELECT * FROM pays WHERE id=? AND user_id=? AND hash_id=? FOR UPDATE",'iis',(int)$pay['id'],$uid,$hash);
        if(!$fresh||$fresh['state']!=='pending')throw new RuntimeException('این فاکتور قبلاً پردازش شده یا متعلق به شما نیست.');
        if(!$renew&&((int)$fresh['delta_quota_gb']!==$total||(int)$fresh['price']!==0||$fresh['type']!=='BUY_SUB'))
            throw new RuntimeException('حجم یا مبلغ فاکتور تغییر کرده است؛ فاکتور جدید بسازید.');
        if($renew&&!preg_match('/^PG_RENEW_(FULL|VOLUME)_/',$fresh['type']))throw new RuntimeException('نوع تمدید نامعتبر است.');
        if($before===null||$before<$total)throw new RuntimeException('سهمیه کافی نیست؛ فاکتور جدید بسازید.');
        if(deltaQuotaOne($connection,"SELECT invoice_key FROM delta_user_quota_holds WHERE invoice_key=?",'s',$key))throw new RuntimeException('این فاکتور قبلاً رزرو شده است.');
        deltaQuotaExec($connection,"INSERT INTO delta_user_quota_holds(invoice_key,invoice_hash,user_id,unit_gb,units,remaining_gb,status,created_at) VALUES(?,?,?,?,?,?,'held',?)",'ssiiiii',$key,$hash,$uid,$unit,$units,$total,time());
        deltaQuotaExec($connection,"UPDATE delta_user_quota_accounts SET reserved_gb=reserved_gb+? WHERE user_id=?",'ii',$total,$uid);
        if(deltaQuotaExec($connection,"UPDATE pays SET state='processing_quota' WHERE id=? AND user_id=? AND state='pending'",'ii',(int)$fresh['id'],$uid)!==1)throw new RuntimeException('Invoice claim failed');
        deltaQuotaEvent($connection,$uid,'reserve:'.$key,'reserve',$total,$before,$before-$total,$hash);
        return true;
    });
}
function deltaQuotaDebitLocked($db,$a,$uid,$key,$kind,$cost,$hash='',$order=0,$reserved=false){
    if(deltaQuotaOne($db,"SELECT id FROM delta_user_quota_ledger WHERE event_key=?",'s',$key)){
        if($kind==='order')throw new RuntimeException('Order ID already recorded in permanent quota history');
        return false;
    }
    $before=deltaQuotaAvailable($a);$cost=max(0,(int)$cost);
    $hold=null;
    if($hash!=='')$hold=deltaQuotaOne($db,"SELECT * FROM delta_user_quota_holds WHERE invoice_key=? FOR UPDATE",'s',deltaQuotaKey($hash));
    if($reserved||$hold){
        if(!$hold||$hold['status']!=='held'||(int)$hold['user_id']!==$uid||
            (int)$hold['unit_gb']!==$cost||(int)$hold['remaining_gb']<$cost||(int)$a['reserved_gb']<$cost||$a['limit_gb']===null)
            throw new RuntimeException('Quota hold does not match delivered service');
        $left=(int)$hold['remaining_gb']-$cost;$status=$left===0?'complete':'held';
        deltaQuotaExec($db,"UPDATE delta_user_quota_holds SET remaining_gb=?,status=? WHERE invoice_key=?",'iss',$left,$status,deltaQuotaKey($hash));
        deltaQuotaExec($db,"UPDATE delta_user_quota_accounts SET reserved_gb=reserved_gb-?,used_gb=used_gb+? WHERE user_id=?",'iii',$cost,$cost,$uid);
        // Available already excludes the reservation: delivery must not reduce it twice.
        $after=$before;
    }else{
        // Preserve the legacy rule: delivered paid services also consume an enabled
        // allowance, but never consume another invoice's reservation or create debt.
        $cost=$before===null?0:min($before,$cost);
        if($cost>0)deltaQuotaExec($db,"UPDATE delta_user_quota_accounts SET used_gb=used_gb+? WHERE user_id=?",'ii',$cost,$uid);
        $after=$before===null?null:$before-$cost;
    }
    deltaQuotaEvent($db,$uid,$key,$kind,$cost,$before,$after,$hash,$order);
    return true;
}
function deltaQuotaOrderCost($plan,$volume,$custom=false){
    return $custom?max(0,(int)ceil((float)$volume)):max(0,(int)getPlanQuotaChargeVolume($plan,1));
}
function deltaQuotaStoreOrder($stmt,$uid,$cost,$hash=''){
    global $connection;
    $uid=(int)$uid;$cost=(int)$cost;$hash=(string)$hash;
    deltaQuotaReady($connection);
    // Order and permanent debit commit together on the same InnoDB connection.
    return deltaQuotaTx($connection,function()use($connection,$stmt,$uid,$cost,$hash){
        $a=deltaQuotaLockAccount($connection,$uid);
        // A quota-priced invoice must never pass through an ordinary payment path.
        if($hash!==''){
            $p=deltaQuotaOne($connection,"SELECT delta_quota_gb,user_id FROM pays WHERE hash_id=? LIMIT 1",'s',$hash);
            if($p&&(int)$p['delta_quota_gb']!==0){
                $h=deltaQuotaOne($connection,"SELECT status,user_id FROM delta_user_quota_holds WHERE invoice_key=? FOR UPDATE",'s',deltaQuotaKey($hash));
                if((int)$p['delta_quota_gb']<0||(int)$p['user_id']!==$uid||!$h||$h['status']!=='held'||(int)$h['user_id']!==$uid)
                    throw new RuntimeException('Quota purchase requires a valid reservation');
            }
        }
        if(!$stmt->execute())throw new RuntimeException('Order insert failed');
        $oid=(int)$stmt->insert_id;
        if($oid<=0)throw new RuntimeException('Missing inserted order ID');
        deltaQuotaDebitLocked($connection,$a,$uid,'order:'.$oid,'order',$cost,$hash,$oid);
        return $oid;
    });
}
function deltaQuotaRecordPaidVolume($uid,$hash,$cost){
    global $connection;
    $uid=(int)$uid;$hash=(string)$hash;$cost=max(0,(int)ceil((float)$cost));
    if($hash===''||$cost===0)return;
    deltaQuotaReady($connection);
    return deltaQuotaTx($connection,function()use($connection,$uid,$hash,$cost){
        $a=deltaQuotaLockAccount($connection,$uid);
        return deltaQuotaDebitLocked($connection,$a,$uid,'volume:'.deltaQuotaKey($hash),'paid_volume',$cost,$hash);
    });
}
function deltaQuotaCompleteRenewal($uid,$hash,$cost){
    global $connection;
    $uid=(int)$uid;$hash=(string)$hash;$cost=(int)$cost;
    return deltaQuotaTx($connection,function()use($connection,$uid,$hash,$cost){
        $a=deltaQuotaLockAccount($connection,$uid);
        deltaQuotaDebitLocked($connection,$a,$uid,'renew:'.deltaQuotaKey($hash),'renewal',$cost,$hash,0,true);
        if(deltaQuotaExec($connection,"UPDATE pays SET state='paid_with_quota' WHERE hash_id=? AND user_id=? AND state='processing_quota'",'si',$hash,$uid)!==1)
            throw new RuntimeException('Renewal completion state changed');
    });
}
function deltaQuotaFinishPurchase($uid,$hash){
    global $connection;
    $uid=(int)$uid;$hash=(string)$hash;
    return deltaQuotaTx($connection,function()use($connection,$uid,$hash){
        deltaQuotaLockAccount($connection,$uid);
        $h=deltaQuotaOne($connection,"SELECT * FROM delta_user_quota_holds WHERE invoice_key=? FOR UPDATE",'s',deltaQuotaKey($hash));
        if(!$h||$h['status']!=='complete'||(int)$h['user_id']!==$uid)throw new RuntimeException('Quota order requires review');
        if(deltaQuotaExec($connection,"UPDATE pays SET state='paid_with_quota' WHERE hash_id=? AND user_id=? AND state='processing_quota'",'si',$hash,$uid)!==1)
            throw new RuntimeException('Purchase completion state changed');
    });
}
function deltaQuotaFail($uid,$hash,$safeRelease=false){
    global $connection;
    $uid=(int)$uid;$hash=(string)$hash;$key=deltaQuotaKey($hash);
    return deltaQuotaTx($connection,function()use($connection,$uid,$hash,$key,$safeRelease){
        $a=deltaQuotaLockAccount($connection,$uid);$before=deltaQuotaAvailable($a);
        $h=deltaQuotaOne($connection,"SELECT * FROM delta_user_quota_holds WHERE invoice_key=? FOR UPDATE",'s',$key);
        if(!$h||(int)$h['user_id']!==$uid||$h['status']!=='held')return false;
        // A failed or uncertain operation must not hold any undelivered GB.
        // Keep the invoice non-replayable for ambiguous panel outcomes.
        $left=(int)$h['remaining_gb'];
        if((int)$a['reserved_gb']<$left)throw new RuntimeException('Invalid quota hold balance');
        deltaQuotaExec($connection,"UPDATE delta_user_quota_accounts SET reserved_gb=reserved_gb-? WHERE user_id=?",'ii',$left,$uid);
        deltaQuotaExec($connection,"UPDATE delta_user_quota_holds SET status='released',remaining_gb=0 WHERE invoice_key=?",'s',$key);
        deltaQuotaEvent($connection,$uid,'release:'.$key,'release',$left,$before,$before===null?null:$before+$left,$hash);
        $state=$safeRelease?'quota_failed':'quota_review';
        deltaQuotaExec($connection,"UPDATE pays SET state=? WHERE hash_id=? AND user_id=? AND state IN ('processing_quota','quota_review')",'ssi',$state,$hash,$uid);
        return true;
    });
}

// Serialize wallet purchases per customer in this database, without debiting
// or locking a monetary balance during a failing panel request.
function deltaWalletUserLock($uid){
    global $connection;
    $db=deltaQuotaOne($connection,'SELECT DATABASE() AS db')['db'];
    $key='delta_wallet_'.substr(hash('sha256',$db.':'.(int)$uid),0,40);
    $ok=deltaQuotaOne($connection,'SELECT GET_LOCK(?,5) AS ok','s',$key);
    return (int)($ok['ok']??0)===1;
}
function deltaWalletHasFunds($uid,$price){
    global $connection;
    $a=deltaQuotaOne($connection,'SELECT wallet FROM users WHERE userid=?','i',(int)$uid);
    return $a&&$price>=0&&(int)$a['wallet']>=$price;
}
function deltaWalletProvisionFail($hash,$uid,$safe=false){
    global $connection;
    return deltaQuotaExec($connection,"UPDATE pays SET state=? WHERE hash_id=? AND user_id=? AND state='processing'",'ssi',$safe?'pending':'quota_review',(string)$hash,(int)$uid);
}
function deltaWalletProvisionComplete($hash,$uid,$price){
    global $connection;
    deltaQuotaQ($connection,"CREATE TABLE IF NOT EXISTS delta_wallet_provision_ledger (
        invoice_key CHAR(64) CHARACTER SET ascii PRIMARY KEY,invoice_id INT NOT NULL,
        user_id BIGINT NOT NULL,amount BIGINT NOT NULL,wallet_before BIGINT NOT NULL,
        wallet_after BIGINT NOT NULL,created_at BIGINT NOT NULL,INDEX(user_id,created_at)
    ) ENGINE=InnoDB");
    return deltaQuotaTx($connection,function()use($connection,$hash,$uid,$price){
        $p=deltaQuotaOne($connection,"SELECT id,price,state FROM pays WHERE hash_id=? AND user_id=? FOR UPDATE",'si',(string)$hash,(int)$uid);
        if(!$p||$p['state']!=='processing'||(int)$p['price']!==$price||$price<0)throw new RuntimeException('Invoice completion mismatch');
        $wallet=deltaQuotaOne($connection,"SELECT wallet FROM users WHERE userid=? FOR UPDATE",'i',(int)$uid);
        if(!$wallet||(int)$wallet['wallet']<$price)throw new RuntimeException('Wallet balance changed during delivery');
        $before=(int)$wallet['wallet'];
        if($price>0&&deltaQuotaExec($connection,"UPDATE users SET wallet=wallet-? WHERE userid=? AND wallet>=?",'iii',$price,(int)$uid,$price)!==1)throw new RuntimeException('Wallet balance changed during delivery');
        deltaQuotaExec($connection,"INSERT INTO delta_wallet_provision_ledger(invoice_key,invoice_id,user_id,amount,wallet_before,wallet_after,created_at) VALUES(?,?,?,?,?,?,?)",'siiiiii',deltaQuotaKey($hash),(int)$p['id'],(int)$uid,$price,$before,$before-$price,time());
        if(deltaQuotaExec($connection,"UPDATE pays SET state='paid_with_wallet' WHERE id=? AND state='processing'",'i',(int)$p['id'])!==1)throw new RuntimeException('Invoice completion failed');
    });
}
function deltaProvisionFailureReport($hash,$uid,$response=null){
    global $connection;
    try{
        $p=deltaQuotaOne($connection,"SELECT id,price,state,delta_quota_gb FROM pays WHERE hash_id=? AND user_id=?",'si',(string)$hash,(int)$uid);
        $a=deltaQuotaRead($uid);
        $w=deltaQuotaOne($connection,"SELECT wallet FROM users WHERE userid=?",'i',(int)$uid);
        $esc=fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $ledger=deltaQuotaOne($connection,"SELECT gigabytes,balance_before,balance_after FROM delta_user_quota_ledger WHERE event_key=?",'s','release:'.deltaQuotaKey($hash));
        $msg="⚠️ عملیات ناموفق یا تأییدنشده\nفاکتور: ".$esc($p['id']??'')." | کاربر: ".$esc($uid)
            ."\nکد فاکتور: <code>".$esc($hash)."</code>\nمبلغ فاکتور: ".number_format((int)($p['price']??0))
            ." تومان\nکیف پول فعلی: ".number_format((int)($w['wallet']??0))
            ." تومان\nسهمیه فعلی: ".($a['limit_gb']===null?'نامحدود':deltaQuotaAvailable($a).' گیگ')
            ."\nوضعیت: ".$esc($p['state']??'')."\nخطای پنل: ".$esc(substr((string)($response->msg??'پاسخ تأیید نشد'),0,500));
        if($ledger)$msg.="\nسهمیه آزادشده: ".$ledger['gigabytes']." گیگ | قبل: ".$ledger['balance_before']." | بعد: ".$ledger['balance_after'];
        if(function_exists('getCurrentResellerBotQuotaSummary')){
            $summary=getCurrentResellerBotQuotaSummary();if($summary)$msg.="\nمانده سهمیه نمایندگی: ".($summary['remain']===null?'نامحدود':$summary['remain'].' گیگ');
        }
        if(function_exists('sendToAdmins'))sendToAdmins($msg,null,'HTML');
    }catch(Throwable $e){error_log('Provision report failed');}
}
