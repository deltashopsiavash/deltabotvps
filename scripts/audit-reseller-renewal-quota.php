<?php
/** Read-only historical audit. Candidate amounts use today's plan metadata
 * when no immutable snapshot exists. Never auto-debit old invoices, change
 * quota baselines, or print invoice hashes, credentials, or customer IDs. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if($argc>2||($argc===2&&!preg_match('/^[1-9]\d*$/D',$argv[1]))){
    fwrite(STDERR,"Usage: php scripts/audit-reseller-renewal-quota.php [RESELLER_ID]\n");exit(2);
}
require_once dirname(__DIR__).'/baseInfo.php';
require_once dirname(__DIR__).'/delta_reseller_transfer.php';
require_once dirname(__DIR__).'/delta_user_quota.php';
require_once dirname(__DIR__).'/delta_reseller_renewal_quota.php';
function rqAuditCandidate($db,array $p): array {
    $type=(string)$p['type'];$plan=null;$volume=0.0;$kind='';
    if(preg_match('/^PG_RENEW_(FULL|VOLUME|DAY)_(\d+)_(\d+)$/D',$type,$m)){
        $kind=$m[1];$pid=(int)$m[3];
        if($kind==='FULL')$plan=deltaQuotaOne($db,'SELECT volume,quota_charge_volume FROM server_plans WHERE id=?','i',$pid);
        else{
            $r=deltaQuotaOne($db,'SELECT amount FROM pg_renew_plans WHERE id=? AND kind=?','is',$pid,strtolower($kind));
            if(!$r)return [$kind,null];
            $volume=(float)$r['amount'];
        }
    }elseif($type==='RENEW_ACCOUNT'||$type==='RENEW_SCONFIG'){
        $kind='FULL';$pid=(int)$p['plan_id'];
        if($type==='RENEW_ACCOUNT'){
            $o=deltaQuotaOne($db,'SELECT fileid FROM orders_list WHERE id=? AND userid=?','ii',$pid,(int)$p['user_id']);
            if(!$o)return [$kind,null];
            $pid=(int)$o['fileid'];
        }
        $plan=deltaQuotaOne($db,'SELECT volume,quota_charge_volume FROM server_plans WHERE id=?','i',$pid);
    }elseif(preg_match('/^INCREASE_(VOLUME|DAY)_(\d+)_(\d+)$/D',$type,$m)){
        $kind=$m[1];$pid=(int)$m[3];$table=$kind==='DAY'?'increase_day':'increase_plan';
        $r=deltaQuotaOne($db,"SELECT volume FROM $table WHERE id=?",'i',$pid);
        if(!$r)return [$kind,null];
        $volume=(float)$r['volume'];
    }else return ['UNKNOWN',null];
    if($kind==='FULL')return [$kind,$plan?(int)ceil(deltaResellerRenewPlanRaw($plan)):null];
    if($volume<=0)return [$kind,null];
    if($kind==='DAY')return [$kind,deltaResellerRenewDayCost((int)$volume)];
    $charge=(int)ceil($volume);
    // The old aggregate already counted this invoice field if populated.
    if(str_starts_with($type,'INCREASE_VOLUME_')&&in_array($p['state'],['approved','paid_with_wallet','paid'],true))
        $charge=max(0,$charge-(float)$p['volume']);
    return [$kind,$charge];
}
$db=null;
try{
    $db=new mysqli('localhost',$dbUserName,$dbPassword,$dbName);$db->set_charset('utf8mb4');
    $rid=$argc===2?(int)$argv[1]:0;
    $rows=deltaMoveRows($db,"SELECT id,db_name,volume_quota_limit,volume_quota_base FROM reseller_bots WHERE is_deleted=0 AND status=1".($rid?" AND id=$rid":"")." ORDER BY id");
    echo "DELTA_RESELLER_RENEWAL_AUDIT_READ_ONLY\n";
    $estimated=0.0;$unknown=0;$candidates=0;$review=0;
    foreach($rows as $b){
        $id=(int)$b['id'];$name=(string)$b['db_name'];
        if($name===''||$name===$dbName){echo "RESELLER $id SKIPPED_INVALID_DB\n";continue;}
        deltaMoveIdent($name);
        $child=null;
        try{
            $child=new mysqli('localhost',$dbUserName,$dbPassword,$name);$child->set_charset('utf8mb4');
            $has=deltaMoveEngine($child,$name,'delta_reseller_renewal_charges')!=='';
            $join=$has?' LEFT JOIN delta_reseller_renewal_charges r ON r.invoice_id=p.id':'';
            $filter=$has?' AND r.invoice_id IS NULL':'';
            $sql="SELECT p.id,p.user_id,p.type,p.state,p.plan_id,p.volume FROM pays p".$join." WHERE p.state IN ('approved','paid','paid_with_wallet','paid_with_quota') AND (p.type IN ('RENEW_ACCOUNT','RENEW_SCONFIG') OR p.type REGEXP '^(PG_RENEW_(FULL|VOLUME|DAY)|INCREASE_(VOLUME|DAY))_[0-9]+_[0-9]+$')".$filter." ORDER BY p.id";
            $pays=deltaMoveRows($child,$sql);
            $n=0;$u=0;$sum=0.0;$kinds=['FULL'=>0,'VOLUME'=>0,'DAY'=>0];
            foreach($pays as $p){
                [$kind,$guess]=rqAuditCandidate($child,$p);
                $n++;$kinds[$kind]=($kinds[$kind]??0)+1;
                if($guess===null)$u++;else $sum+=$guess;
            }
            $states=['applied'=>0,'reserved'=>0,'review'=>0];$newGb=0.0;
            if($has){
                foreach(deltaMoveRows($child,"SELECT state,COUNT(*) AS n,COALESCE(SUM(charge_gb),0) AS gb FROM delta_reseller_renewal_charges GROUP BY state") as $x){
                    $states[$x['state']]=(int)$x['n'];
                    if($x['state']==='applied')$newGb=(float)$x['gb'];
                }
            }
            echo "RESELLER $id | LIMIT ".($b['volume_quota_limit']===null?'UNLIMITED':$b['volume_quota_limit'])." | HISTORICAL_CANDIDATES=$n | FULL=".$kinds['FULL']." | VOLUME=".$kinds['VOLUME']." | DAY=".$kinds['DAY']." | ESTIMATE_GB=$sum | UNKNOWN=$u | NEW_APPLIED=".$states['applied']." | NEW_CHARGE_GB=$newGb | RESERVED=".$states['reserved']." | REVIEW=".$states['review']."\n";
            $estimated+=$sum;$unknown+=$u;$candidates+=$n;$review+=$states['reserved']+$states['review'];
        }catch(Throwable $e){
            echo "RESELLER $id AUDIT_INCOMPLETE ".get_class($e)."\n";
        }finally{if($child instanceof mysqli)$child->close();}
    }
    echo "HISTORICAL_CANDIDATES=$candidates\nESTIMATE_GB=$estimated\nUNKNOWN_AMOUNT=$unknown\nNEEDS_REVIEW=$review\nESTIMATES_NOT_PROOF_OF_DELIVERY_OR_CURRENT_DEBT\nNO CHANGES MADE\n";
}catch(Throwable $e){
    fwrite(STDERR,"AUDIT_STOPPED ".get_class($e)." line ".$e->getLine()."\nNO CHANGES MADE\n");exit(1);
}finally{if($db instanceof mysqli)$db->close();}
