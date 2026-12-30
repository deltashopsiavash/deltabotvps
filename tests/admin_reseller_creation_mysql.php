<?php
if(PHP_SAPI!=='cli'||!getenv('DELTA_CI_MYSQL_HOST'))exit(1);
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$connection=new mysqli(getenv('DELTA_CI_MYSQL_HOST'),getenv('DELTA_CI_MYSQL_USER'),getenv('DELTA_CI_MYSQL_PASSWORD'),getenv('DELTA_CI_MYSQL_DB'),(int)getenv('DELTA_CI_MYSQL_PORT'));
$connection->query("CREATE TEMPORARY TABLE reseller_plans (id INT, days INT, is_active INT)");
$connection->query("INSERT INTO reseller_plans VALUES (1,30,1),(2,30,0)");
$connection->query("CREATE TEMPORARY TABLE reseller_bots(id INT AUTO_INCREMENT PRIMARY KEY, owner_userid BIGINT, admin_userid BIGINT, bot_token VARCHAR(255), bot_tg_id BIGINT, bot_username VARCHAR(120), created_at INT, expires_at INT, status INT, is_deleted INT DEFAULT 0, volume_quota_limit INT, db_name VARCHAR(80))");
function expectRb($ok){if(!$ok)throw new Exception('Creation check failed at '.debug_backtrace()[0]['line']);}
function ensureResellerTables(){}
function setUser($v,$key='step'){$GLOBALS['userInfo'][$key]=$v;}
function resetUserFlow(){setUser('none');setUser('','temp');}
function alert(...$args){}
function sendMessage(...$args){}
function smartSendOrEdit(...$args){}
function botWithToken(...$args){return ['ok'=>true,'result'=>['id'=>8000000000,'username'=>'fixture_bot']];}
function ensureResellerBotDatabase($rid){return $GLOBALS['connection']->query("UPDATE reseller_bots SET db_name='fixture' WHERE id=$rid");}
function deltaResellerWebhookSetup($rid){$GLOBALS['hook']=$rid;return ['ok'=>true];}
function deltaResellerWebhookMessage($r){return 'ok';}
// Isolate the actual wizard from unrelated webhook side effects.
$source=file_get_contents(__DIR__.'/../bot.php');
$start=strpos($source,'function deltaAdminResellerPlan(');
$split=strpos($source,'$manualStep=',$start);
$end=strpos($source,'// --- Admin: reseller bots create / transfer steps',$split);
eval(substr($source,$start,$split-$start));
$code=str_replace('exit;', 'return;',substr($source,$split,$end-$split));
function runRb($data,$text=null,$isChildBot=false,$from_id=123){
    global $connection,$userInfo,$code;
    $chat_id=$from_id;$admin=123;$message_id=9;$botToken='999:fixture';
    $update=json_decode(json_encode(['message'=>['text'=>$text]]));
    eval($code);
}
$userInfo=['step'=>'none'];
$plan='adminResBotsCreatePlan_7000000000_1';
runRb($plan,null,true);
runRb($plan,null,false,456);
runRb('adminResBotsCreatePlan_7000000000_2');
expectRb($userInfo['step']==='none');
runRb($plan);
expectRb($userInfo['step']==='rbNewQuota');
runRb(null,'-1');
expectRb($userInfo['step']==='rbNewQuota');
runRb(null,'500');
runRb(null,'مالک');
runRb(null,'invalid');
expectRb($userInfo['step']==='rbNewToken');
$token='8000000000:'.str_repeat('x',32);
runRb(null,$token);
$row=$connection->query("SELECT * FROM reseller_bots")->fetch_assoc();
expectRb($userInfo['step']==='none' && $hook===1 && (int)$row['status']===1);
expectRb((int)$row['owner_userid']===7000000000 && (int)$row['admin_userid']===7000000000);
expectRb((int)$row['volume_quota_limit']===500 && $row['expires_at']-$row['created_at']===2592000);
runRb($plan);
runRb(null,'all');
runRb(null,'87654321');
runRb(null,$token);
expectRb($connection->query("SELECT id FROM reseller_bots")->num_rows===1);
echo "Admin reseller wizard OK\n";
