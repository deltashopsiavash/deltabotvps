<?php
require_once dirname(__DIR__).'/delta_reseller_transfer.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
function ok($x,$why){if(!$x)throw new RuntimeException($why);}
function blocked($fn){try{$fn();}catch(DeltaMoveBlocked $e){return;}throw new RuntimeException('expected transfer block');}
$conn=new mysqli(getenv('DELTA_CI_MYSQL_HOST')?:'127.0.0.1',getenv('DELTA_CI_MYSQL_USER')?:'root',getenv('DELTA_CI_MYSQL_PASSWORD')?:'',getenv('DELTA_CI_MYSQL_DB')?:'',(int)(getenv('DELTA_CI_MYSQL_PORT')?:3306));
$conn->set_charset('utf8mb4');
$m='delta_move_m_'.bin2hex(random_bytes(5));$c='delta_move_c_'.bin2hex(random_bytes(5));
try{
    foreach([$m,$c] as $db){
        deltaMoveQuery($conn,"CREATE DATABASE ".deltaMoveIdent($db)." CHARACTER SET utf8mb4");
        $t=fn($table)=>deltaMoveTable($db,$table);
        deltaMoveQuery($conn,"CREATE TABLE ".$t('users')." (id INT AUTO_INCREMENT PRIMARY KEY,userid VARCHAR(40) NOT NULL) ENGINE=InnoDB");
        deltaMoveQuery($conn,"CREATE TABLE ".$t('pays')." (id INT AUTO_INCREMENT PRIMARY KEY,user_id BIGINT,state VARCHAR(50),type VARCHAR(100),plan_id INT,description TEXT) ENGINE=InnoDB");
        deltaMoveQuery($conn,"CREATE TABLE ".$t('server_config')." (id INT PRIMARY KEY,panel_url VARCHAR(100),type VARCHAR(20),password VARCHAR(100)) ENGINE=InnoDB");
        deltaMoveQuery($conn,"CREATE TABLE ".$t('server_info')." (id INT PRIMARY KEY,ucount VARCHAR(20),active INT NOT NULL DEFAULT 1,state INT NOT NULL DEFAULT 1) ENGINE=InnoDB");
        deltaMoveQuery($conn,"CREATE TABLE ".$t('server_plans')." (id INT PRIMARY KEY,server_id INT,volume FLOAT,quota_charge_volume FLOAT,days FLOAT,protocol VARCHAR(20),type VARCHAR(20),title VARCHAR(100),price INT) ENGINE=InnoDB");
        deltaMoveQuery($conn,"CREATE TABLE ".$t('orders_list')." (id INT AUTO_INCREMENT PRIMARY KEY,userid VARCHAR(40),server_id INT,fileid INT,remark VARCHAR(100),uuid VARCHAR(100),token VARCHAR(200),link TEXT,amount INT,status INT,agent_bought INT,date VARCHAR(50),expire_date INT,expired_warned_at INT DEFAULT 0,delete_after INT DEFAULT 0,delta_display_name VARCHAR(100) NULL,delta_transfer_source_id INT NULL) ENGINE=InnoDB");
        deltaMoveQuery($conn,"INSERT INTO ".$t('users')." (userid) VALUES ('123456789'),('999')");
        $sid=$db===$m?3:7;$pid=$db===$m?11:21;$capacity=$db===$m?5:200;
        deltaMoveQuery($conn,"INSERT INTO ".$t('server_config')." VALUES ($sid,'https://panel.invalid','pasarguard','fixture')");
        deltaMoveQuery($conn,"INSERT INTO ".$t('server_info')." (id,ucount) VALUES ($sid,'$capacity')");
        deltaMoveQuery($conn,"INSERT INTO ".$t('server_plans')." VALUES ($pid,$sid,20,14,30,'vless','pasarguard','fixture',100)");
    }
    $rb=deltaMoveTable($m,'reseller_bots');$mo=deltaMoveTable($m,'orders_list');$co=deltaMoveTable($c,'orders_list');
    deltaMoveQuery($conn,"CREATE TABLE $rb (id INT PRIMARY KEY,owner_userid BIGINT,admin_userid BIGINT,db_name VARCHAR(64),status INT,is_deleted INT,expires_at INT,volume_quota_base INT,volume_quota_limit INT) ENGINE=InnoDB");
    deltaMoveQuery($conn,"INSERT INTO $rb VALUES (1,123456789,123456789,'$c',1,0,0,10,500)");
    deltaMoveHistorySchema($conn,$m);
    $hist=deltaMoveTable($m,'delta_reseller_moved_orders');
    $exp=time()+7200;
    for($i=1;$i<=122;$i++){
        $uid=$i===122?'999':'123456789';$agent=$i===121?1:0;
        deltaMoveQuery($conn,"INSERT INTO $mo (userid,server_id,fileid,remark,uuid,token,link,amount,status,agent_bought,date,expire_date,delta_display_name) VALUES ('$uid',3,11,'r$i','u$i','https://sub.invalid/$i','vless://link$i',100,1,$agent,'1700000000',$exp,'display$i')");
    }
    $count=fn($table)=>(int)deltaMoveOne($conn,"SELECT COUNT(*) AS n FROM $table")['n'];
    $base=fn()=>(int)deltaMoveOne($conn,"SELECT volume_quota_base AS n FROM $rb WHERE id=1")['n'];
    // Expired orders still visible in My Services transfer unchanged.
    deltaMoveQuery($conn,"UPDATE $mo SET expire_date=".(time()-3600).",expired_warned_at=".time().",delete_after=".(time()+86400)." WHERE id=2");
    $initial=deltaMoveBuildPlan($conn,$m,1);
    ok($initial['count']===120,'120 personal services only');ok($initial['adjust']===1680,'prepaid quota offset');
    deltaMoveQuery($conn,"UPDATE $mo SET delta_display_name='updated' WHERE id=1");
    blocked(fn()=>deltaMoveExecute($conn,$m,1,$initial['hash'],42));
    ok($count($mo)===122&&$count($co)===0&&$base()===10,'stale preview rolled back');
    $p=deltaMoveBuildPlan($conn,$m,1);
    $trigger=deltaMoveTable($c,'test_abort_move');
    deltaMoveQuery($conn,"CREATE TRIGGER $trigger BEFORE INSERT ON $co FOR EACH ROW BEGIN IF NEW.remark='r60' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'; END IF; END");
    $failed=false;try{deltaMoveExecute($conn,$m,1,$p['hash'],42);}catch(Throwable $e){$failed=true;}
    ok($failed&&$count($mo)===122&&$count($co)===0&&$count($hist)===0&&$base()===10,'rollback after partial copy');
    deltaMoveQuery($conn,"DROP TRIGGER $trigger");
    deltaMoveQuery($conn,"INSERT INTO $co (userid,server_id,fileid,remark,uuid,token,link,amount,status,agent_bought,date,expire_date) VALUES ('999',7,21,'r1','different','different','none',1,1,0,'1700000000',$exp)");
    blocked(fn()=>deltaMoveBuildPlan($conn,$m,1));
    deltaMoveQuery($conn,"DELETE FROM $co");
    $pays=deltaMoveTable($m,'pays');$childPays=deltaMoveTable($c,'pays');
    deltaMoveQuery($conn,"INSERT INTO $pays (user_id,state,type,plan_id) VALUES (123456789,'pending','BUY_SUB',11),(123456789,'have_sent','INCREASE_WALLET',0),(123456789,'pending','RENEW_ACCOUNT',121)");
    deltaMoveQuery($conn,"INSERT INTO $childPays (user_id,state,type,plan_id) VALUES (123456789,'send','BUY_SUB',21)");
    $open=deltaMoveBuildPlan($conn,$m,1);
    ok($open['count']===120&&$open['unrelated_invoices']===4,'unrelated invoices must not block');
    deltaMoveQuery($conn,"INSERT INTO $pays (user_id,state,type,plan_id) VALUES (123456789,'pending','RENEW_ACCOUNT',1)");
    blocked(fn()=>deltaMoveBuildPlan($conn,$m,1));
    blocked(fn()=>deltaMoveExecute($conn,$m,1,$open['hash'],42));
    ok($count($mo)===122&&$count($co)===0,'new linked invoice blocks confirmation');
    deltaMoveQuery($conn,"UPDATE $pays SET state='approved' WHERE type='RENEW_ACCOUNT' AND plan_id=1");
    deltaMoveQuery($conn,"INSERT INTO $pays (user_id,state,type,plan_id) VALUES (123456789,'quota_review','BUY_SUB',11)");
    blocked(fn()=>deltaMoveBuildPlan($conn,$m,1));
    deltaMoveQuery($conn,"UPDATE $pays SET state='approved' WHERE state='quota_review'");
    $invoiceSnapshot=deltaMoveRows($conn,"SELECT * FROM $pays ORDER BY id");
    $childInvoiceSnapshot=deltaMoveRows($conn,"SELECT * FROM $childPays ORDER BY id");
    deltaMoveQuery($conn,"ALTER TABLE $co ENGINE=MyISAM");blocked(fn()=>deltaMoveBuildPlan($conn,$m,1));deltaMoveQuery($conn,"ALTER TABLE $co ENGINE=InnoDB");
    $sourceCfg=deltaMoveTable($m,'server_config');$targetCfg=deltaMoveTable($c,'server_config');
    deltaMoveQuery($conn,"UPDATE $sourceCfg SET panel_url='https://192.0.2.1' WHERE id=3");
    deltaMoveQuery($conn,"UPDATE $targetCfg SET panel_url='https://192.0.2.1',password='other' WHERE id=7");
    deltaMoveQuery($conn,"INSERT INTO $targetCfg VALUES (8,'https://192.0.2.1','pasarguard','third')");
    $targetInfo=deltaMoveTable($c,'server_info');
    // Orphan config rows and disabled/incomplete servers are not destinations.
    $p=deltaMoveBuildPlan($conn,$m,1);
    ok($p['server_map'][3]===7,'orphan config excluded');
    deltaMoveQuery($conn,"INSERT INTO $targetInfo (id,ucount,active,state) VALUES (8,'200',1,1)");
    try{deltaMoveBuildPlan($conn,$m,1);throw new RuntimeException('ambiguous enabled destinations accepted');}
    catch(DeltaMoveChoice $e){ok($e->targets===[7,8],'both enabled destinations shown');}
    $p=deltaMoveBuildPlan($conn,$m,1,false,[3=>7]);
    deltaMoveQuery($conn,"UPDATE $targetInfo SET state=0 WHERE id=7");
    blocked(fn()=>deltaMoveExecute($conn,$m,1,$p['hash'],42,[3=>7],fn()=>true));
    deltaMoveQuery($conn,"UPDATE $targetInfo SET state=1 WHERE id=7");
    deltaMoveQuery($conn,"UPDATE $targetInfo SET state=0 WHERE id=8");
    blocked(fn()=>deltaMoveBuildPlan($conn,$m,1,false,[3=>8]));
    $p=deltaMoveBuildPlan($conn,$m,1);
    ok($p['server_map'][3]===7,'single enabled destination selected automatically');
    // Historical name in mother remains reserved when a reseller creates a
    // service on the same physical PasarGuard panel.
    $mainDbName=$m;$conn->select_db($c);
    $samePanel=['id'=>7,'type'=>'pasarguard','panel_url'=>'https://192.0.2.1'];
    ok(deltaPgRemarkExistsLocal($conn,$samePanel,'r1'),'mother history reserves name in child');
    ok(!deltaPgRemarkExistsLocal($conn,array_replace($samePanel,['panel_url'=>'https://192.0.2.2']),'r1'),'distinct physical panel has independent namespace');
    ok(!deltaPgRemarkExistsLocal($conn,$samePanel,'unused-five-digit-12345'),'unused name available');
    $conn->select_db($m);

    deltaMoveQuery($conn,"UPDATE $targetInfo SET state=1,active=0 WHERE id=8");
    ok(deltaMoveBuildPlan($conn,$m,1)['server_map'][3]===7,'unfinished destination excluded');
    deltaMoveQuery($conn,"UPDATE $targetInfo SET active=1,state=0 WHERE id=8");
    deltaMoveQuery($conn,"INSERT INTO $co (userid,server_id,fileid,remark,uuid,token,link,amount,status,agent_bought,date,expire_date) VALUES ('999',8,21,'r1','different','different','none',1,1,0,'1700000000',$exp)");
    blocked(fn()=>deltaMoveBuildPlan($conn,$m,1));
    deltaMoveQuery($conn,"DELETE FROM $co WHERE server_id=8");
    $p=deltaMoveBuildPlan($conn,$m,1);
    ok(count($p['remote_checks'][7]['orders'])===120,'all 120 remote checks');
    blocked(fn()=>deltaMoveExecute($conn,$m,1,$p['hash'],42,[3=>7],fn()=>false));
    ok($count($mo)===122&&$count($co)===0&&$base()===10&&$count($hist)===0,'remote failure prevents any writes');
    // Main-admin recipient is explicit and part of the preview fingerprint.
    deltaMoveQuery($conn,"UPDATE $rb SET admin_userid=0 WHERE id=1");
    blocked(fn()=>deltaMoveBuildPlan($conn,$m,1));
    deltaMoveQuery($conn,"UPDATE $rb SET admin_userid=888 WHERE id=1");
    blocked(fn()=>deltaMoveBuildPlan($conn,$m,1));
    deltaMoveQuery($conn,"UPDATE $rb SET admin_userid=999 WHERE id=1");
    blocked(fn()=>deltaMoveExecute($conn,$m,1,$p['hash'],42,[3=>7],fn()=>true));
    $p=deltaMoveBuildPlan($conn,$m,1);
    ok($p['uid']===123456789&&$p['target_uid']===999,'source owner and primary destination admin separate');
    $verified=0;
    $result=deltaMoveExecute($conn,$m,1,$p['hash'],42,[3=>7],function($panel,$orders,$deadline)use(&$verified){
        ok((int)$panel['id']===7&&$panel['password']==='other','selected destination credentials');
        $verified=count($orders);return true;
    });
    ok($verified===120,'remote check performed before migration');
    ok($result['count']===120&&$result['target_uid']===999&&$count($mo)===2&&$count($co)===120&&$count($hist)===120,'atomic migration');
    ok($base()===1690,'previous quota preserved');
    ok($invoiceSnapshot===deltaMoveRows($conn,"SELECT * FROM $pays ORDER BY id")&&$childInvoiceSnapshot===deltaMoveRows($conn,"SELECT * FROM $childPays ORDER BY id"),'all invoices preserved unchanged');
    $expired=deltaMoveOne($conn,"SELECT expire_date,expired_warned_at,delete_after FROM $co WHERE delta_transfer_source_id=2");
    ok((int)$expired['expire_date']<time()&&(int)$expired['expired_warned_at']>0&&(int)$expired['delete_after']>time(),'expired service flags retained');
    $x=deltaMoveOne($conn,"SELECT * FROM $co WHERE delta_transfer_source_id=1");
    ok($x['userid']==='999'&&(int)$x['server_id']===7&&(int)$x['fileid']===21&&$x['remark']==='r1'&&$x['delta_display_name']==='updated'&&$x['link']==='vless://link1'&&$x['token']==='https://sub.invalid/1'&&(int)$x['expire_date']===$exp,'all service fields unchanged');
    ok((int)deltaMoveOne($conn,"SELECT ucount FROM ".deltaMoveTable($m,'server_info')." WHERE id=3")['ucount']===125,'source capacity');
    ok((int)deltaMoveOne($conn,"SELECT ucount FROM ".deltaMoveTable($c,'server_info')." WHERE id=7")['ucount']===80,'destination capacity');
    blocked(fn()=>deltaMoveBuildPlan($conn,$m,1));
    $connection=$conn;$mainDbName=$m;$isChildBot=false;$history=deltaMoveHistorySummary(123456789);
    ok($history['count']===120&&$history['amount']===12000&&$history['volume']===1680.0,'source purchase history');
    // Deletion uses only the selected reseller database and leaves quota/order history intact.
    $conn->select_db($c);
    $si=deltaMoveTable($c,'server_info');$sc=deltaMoveTable($c,'server_config');$sp=deltaMoveTable($c,'server_plans');
    deltaMoveQuery($conn,"UPDATE $si SET state=0 WHERE id=7");
    foreach(['server_categories','gift_list'] as $table)deltaMoveQuery($conn,"CREATE TABLE ".deltaMoveTable($c,$table)." (id INT PRIMARY KEY,server_id INT) ENGINE=InnoDB");
    deltaMoveQuery($conn,"INSERT INTO $si (id,ucount,state) VALUES (9,'100',0),(10,'100',1)");
    deltaMoveQuery($conn,"INSERT INTO $sc VALUES (9,'https://panel.invalid','pasarguard','fixture'),(10,'https://panel.invalid','pasarguard','fixture')");
    blocked(fn()=>deltaServerDelete($conn,$c,7,$m,1));
    blocked(fn()=>deltaServerDelete($conn,$c,10,$m,1));
    deltaMoveQuery($conn,"INSERT INTO $sp VALUES (99,9,20,14,30,'vless','pasarguard','unused',100)");
    blocked(fn()=>deltaServerDelete($conn,$c,9,$m,1));
    deltaMoveQuery($conn,"DELETE FROM $sp WHERE id=99");
    deltaServerDelete($conn,$c,9,$m,1);
    ok(!deltaMoveOne($conn,"SELECT id FROM $si WHERE id=9")&&!deltaMoveOne($conn,"SELECT id FROM $sc WHERE id=9"),'unused local server removed');
    ok($count($co)===120&&$base()===1690&&$count($hist)===120,'deletion leaves quota and subscriptions intact');
    blocked(fn()=>deltaServerDelete($conn,$m,3,$m,1));
    echo "DELTA_RESELLER_TRANSFER_MYSQL_120_OK\n";
}finally{
    foreach([$c,$m] as $db)deltaMoveQuery($conn,"DROP DATABASE IF EXISTS ".deltaMoveIdent($db));
}
