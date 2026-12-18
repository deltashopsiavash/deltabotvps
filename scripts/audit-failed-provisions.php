<?php
/** Read-only incident inventory across the main bot and all retained child databases. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/baseInfo.php';
require_once dirname(__DIR__).'/delta_user_quota.php';
function provisionAuditTable($db,$name){
    return (int)(deltaQuotaOne($db,"SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?",'s',$name)['c']??0)>0;
}
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$mother=new mysqli('localhost',$dbUserName,$dbPassword,$dbName);
$mother->set_charset('utf8mb4');
$targets=[['id'=>0,'db_name'=>$dbName]];
if(provisionAuditTable($mother,'reseller_bots')){
    $r=deltaQuotaQ($mother,"SELECT id,db_name FROM reseller_bots WHERE db_name IS NOT NULL AND db_name<>'' ORDER BY id");
    while($row=$r->fetch_assoc())$targets[]=$row;
}
echo "READ ONLY - exact recorded undelivered holds, not estimated wallet refunds\n";
$seen=[];
foreach($targets as $target){
    $name=(string)$target['db_name'];$rid=(int)$target['id'];
    if(isset($seen[$name]))continue;$seen[$name]=true;$db=null;
    try{
        $db=new mysqli('localhost',$dbUserName,$dbPassword,$name);$db->set_charset('utf8mb4');
        echo "\nBOT ".($rid===0?'MAIN':$rid)."\n";
        if(provisionAuditTable($db,'delta_user_quota_holds')){
            $r=deltaQuotaQ($db,"SELECT h.user_id,p.id AS invoice_id,p.state,h.remaining_gb,a.reserved_gb,a.used_gb,a.limit_gb FROM delta_user_quota_holds h LEFT JOIN pays p ON p.hash_id=h.invoice_hash AND p.user_id=h.user_id LEFT JOIN delta_user_quota_accounts a ON a.user_id=h.user_id WHERE h.status='held' AND h.remaining_gb>0 ORDER BY h.user_id,p.id");
            while($row=$r->fetch_assoc())echo 'PERSONAL_HOLD '.json_encode($row,JSON_UNESCAPED_UNICODE)."\n";
        }
        if(provisionAuditTable($db,'delta_reseller_renewal_charges')){
            $r=deltaQuotaQ($db,"SELECT r.invoice_id,p.user_id,r.order_id,r.state,r.charge_gb,r.accounted_gb,p.price,p.state AS invoice_state FROM delta_reseller_renewal_charges r LEFT JOIN pays p ON p.id=r.invoice_id WHERE r.state IN ('review','reserved') ORDER BY r.invoice_id");
            while($row=$r->fetch_assoc())echo 'RESELLER_REVIEW '.json_encode($row,JSON_UNESCAPED_UNICODE)."\n";
        }
        if(provisionAuditTable($db,'pays')){
            $r=deltaQuotaQ($db,"SELECT p.id,p.user_id,p.type,p.price,p.state,u.wallet FROM pays p LEFT JOIN users u ON u.userid=p.user_id WHERE p.state IN ('quota_review','quota_failed','processing_quota','processing_receipt','processing') ORDER BY p.id");
            while($row=$r->fetch_assoc())echo 'INVOICE_REVIEW '.json_encode($row,JSON_UNESCAPED_UNICODE)."\n";
        }
    }catch(Throwable $e){echo "BOT ".$rid." AUDIT_INCOMPLETE ".get_class($e)."\n";}
    finally{if($db instanceof mysqli)$db->close();}
}
$mother->close();
echo "\nNO CHANGES MADE. Invoice price is not proof of wallet debit. Verify old transactions before any credit.\n";
