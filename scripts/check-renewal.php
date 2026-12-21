<?php
// CLI only. Read invoice/order and inspect the remote account. No user mutation.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(!preg_match('/^[1-9][0-9]{7}$/D',$argv[1]??'')||!preg_match('/^[0-9]+$/D',$argv[2]??'0')){
    fwrite(STDERR,"Usage: php scripts/check-renewal.php TRACKING_CODE [RESELLER_ID]\n");exit(2);
}
require_once dirname(__DIR__).'/baseInfo.php';
require_once dirname(__DIR__).'/delta_reseller_transfer.php';
require_once dirname(__DIR__).'/delta_user_quota.php';
require_once dirname(__DIR__).'/delta_renewal_support.php';
try{
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    $connection=new mysqli('localhost',$dbUserName,$dbPassword,$dbName);
    $connection->set_charset('utf8mb4');
    $rid=(int)($argv[2]??0);
    if($rid){
        $r=deltaQuotaOne($connection,'SELECT db_name FROM reseller_bots WHERE id=? AND is_deleted=0','i',$rid);
        if(!$r)exit("RESELLER_NOT_FOUND\n");
        $connection->select_db($r['db_name']);
    }
    $code=(int)$argv[1];
    $p=deltaQuotaOne($connection,"SELECT id,user_id,type,state FROM pays WHERE id BETWEEN 1 AND 89999999 AND MOD(CAST(id AS SIGNED)*32452843+27182818,90000000)=?",'i',$code-10000000);
    if(!$p||!preg_match('/^PG_RENEW_(FULL|VOLUME|DAY)_(\d+)_(\d+)$/D',$p['type'],$m))exit("RENEWAL_NOT_FOUND\n");
    echo "INVOICE=".(int)$p['id']." STATE=".preg_replace('/[^a-zA-Z0-9_]/','',$p['state'])."\n";
    $o=deltaQuotaOne($connection,'SELECT id,server_id,remark,token,link,status FROM orders_list WHERE id=? AND userid=?','ii',(int)$m[2],(int)$p['user_id']);
    if(!$o)exit("ORDER_NOT_FOUND\n");
    $key=deltaRenewStoredCredential($o);
    echo "ORDER=".(int)$o['id']." LOCAL_STATUS=".(int)$o['status']." CREDENTIAL=".(!$key?'missing_or_conflicting':(deltaPgSubscriptionUserId($key)===null?'opaque':'stable_id'))."\n";
    $identity=deltaPgMutationIdentity($o['server_id'],$o['remark'],$o['id'],true,$reason);
    echo "LOOKUP=".($identity?'verified':$reason)."\n";
    echo "NO CHANGES MADE\n";
}catch(Throwable $e){fwrite(STDERR,"CHECK_FAILED ".get_class($e)." line ".$e->getLine()."\n");exit(1);}
