<?php
// Compatibility entrypoint for already queued jobs; always use authenticated setup.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
chdir(__DIR__);
require_once __DIR__.'/config.php';
$rid=(int)($argv[1]??0);
if($rid<=0)exit(2);
try{
    $row=getResellerBotRowById($rid);
    if(!$row||!empty($row['is_deleted'])||(int)$row['status']!==1)exit(1);
    $r=deltaResellerWebhookSetup($rid);
    if((int)($row['owner_userid']??0)>0)sendMessage(deltaResellerWebhookMessage($r),null,null,(int)$row['owner_userid']);
    exit(empty($r['ok'])?1:0);
}catch(Throwable $e){error_log('Reseller webhook worker failed: '.$rid);exit(1);}
