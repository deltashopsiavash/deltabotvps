<?php
require_once dirname(__DIR__).'/delta_user_quota.php';
require_once dirname(__DIR__).'/delta_reseller_transfer.php';
require_once dirname(__DIR__).'/delta_reseller_renewal_quota.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
function rqCheck($b,$msg){if(!$b)throw new RuntimeException($msg);}
$connection=new mysqli(getenv('DELTA_CI_MYSQL_HOST')?:'127.0.0.1',getenv('DELTA_CI_MYSQL_USER')?:'root',getenv('DELTA_CI_MYSQL_PASSWORD')?:'',getenv('DELTA_CI_MYSQL_DB')?:'delta_ci',(int)(getenv('DELTA_CI_MYSQL_PORT')?:3306));
$connection->set_charset('utf8mb4');
$mainDbName='delta_renew_m_'.bin2hex(random_bytes(5));$child='delta_renew_c_'.bin2hex(random_bytes(5));
$isChildBot=true;$currentBotInstanceId=7;$remoteCalls=0;$remoteFail=false;
function pgRenewApplyRemote($oid,$days,$vol,$full,$plan){
    global $connection,$remoteCalls,$remoteFail;
    $remoteCalls++;
    if($remoteFail)return (object)['success'=>false,'msg'=>'fixture uncertain'];
    if($full)deltaQuotaExec($connection,"UPDATE orders_list SET fileid=? WHERE id=?",'ii',$plan,$oid);
    return (object)['success'=>true];
}
try{
    $connection->query("CREATE DATABASE ".$mainDbName);$connection->query("CREATE DATABASE ".$child);
    $connection->query("CREATE TABLE ".$mainDbName.".reseller_bots(id INT PRIMARY KEY,db_name VARCHAR(64),status INT,is_deleted INT,volume_quota_limit INT NULL,volume_quota_base INT) ENGINE=InnoDB");
    $connection->query("INSERT INTO ".$mainDbName.".reseller_bots VALUES(7,'".$child."',1,0,500,0)");
    $connection->select_db($child);
    $connection->query("CREATE TABLE server_plans(id INT PRIMARY KEY,server_id INT,type VARCHAR(30),active INT,show_full_renew INT,days INT,volume DECIMAL(12,3),quota_charge_volume DECIMAL(12,3)) ENGINE=InnoDB");
    $connection->query("CREATE TABLE orders_list(id INT PRIMARY KEY,userid BIGINT,fileid INT,status INT,server_id INT) ENGINE=InnoDB");
    $connection->query("CREATE TABLE pays(id INT AUTO_INCREMENT PRIMARY KEY,hash_id VARCHAR(100) UNIQUE,user_id BIGINT,type VARCHAR(100),state VARCHAR(40),plan_id INT,volume INT) ENGINE=InnoDB");
    $connection->query("CREATE TABLE pg_renew_plans(id INT PRIMARY KEY,active INT,kind VARCHAR(20),amount DECIMAL(12,3)) ENGINE=InnoDB");
    $connection->query("CREATE TABLE increase_plan(id INT PRIMARY KEY,volume INT) ENGINE=InnoDB");
    $connection->query("CREATE TABLE increase_day(id INT PRIMARY KEY,volume INT) ENGINE=InnoDB");
    $connection->query("INSERT INTO server_plans VALUES (1,3,'pasarguard',1,1,30,30,30),(2,3,'pasarguard',1,1,30,10,10),(3,3,'pasarguard',1,1,30,0,100),(4,3,'pasarguard',1,1,30,20,14)");
    $connection->query("INSERT INTO orders_list VALUES (1,42,1,1,3),(2,43,1,1,3)");
    $connection->query("INSERT INTO pg_renew_plans VALUES(5,1,'volume',7),(6,1,'day',30)");
    $connection->query("INSERT INTO increase_plan VALUES(5,5)");
    $connection->query("INSERT INTO increase_day VALUES(6,30)");
    $make=function($hash,$type,$state='pending',$plan=0,$volume=0,$uid=42)use($connection){
        deltaQuotaExec($connection,"INSERT INTO pays(hash_id,user_id,type,state,plan_id,volume) VALUES(?,?,?,?,?,?)",'sissii',$hash,$uid,$type,$state,$plan,$volume);
    };
    $total=fn()=>deltaResellerRenewBuiltTotal($connection);
    rqCheck($total()===60,'initial purchases');
    $make('first','PG_RENEW_FULL_1_1');
    $r=deltaResellerPgRenew(1,30,30,true,1,'first',42);
    rqCheck($r->success&&$r->reseller_quota_charge===30&&$total()===90&&$remoteCalls===1,'same plan renew adds 30');
    $r=deltaResellerPgRenew(1,30,30,true,1,'first',42);
    rqCheck(!$r->success&&$remoteCalls===1&&$total()===90,'invoice cannot repeat');
    $make('smaller','PG_RENEW_FULL_1_2','processing_receipt');
    rqCheck(deltaResellerPgRenew(1,30,10,true,2,'smaller',42)->success&&$total()===100,'smaller plan adds full 10, never returns old 30');
    $make('unlimited','PG_RENEW_FULL_1_3','processing_quota');
    rqCheck(deltaResellerPgRenew(1,30,0,true,3,'unlimited',42)->success&&$total()===130,'unlimited reseller charge 30, not personal 100');
    $make('custom','PG_RENEW_FULL_1_4','paid');
    rqCheck(deltaResellerPgRenew(1,30,20,true,4,'custom',42)->success&&$total()===144,'custom plan charge 14');
    $make('volume','PG_RENEW_VOLUME_1_5');
    rqCheck(deltaResellerPgRenew(1,0,7,false,0,'volume',42)->success&&$total()===151,'volume renew adds 7');
    $make('day','PG_RENEW_DAY_1_6');
    rqCheck(deltaResellerPgRenew(1,30,0,false,0,'day',42)->success&&$total()===153,'day renew existing 2 GB tariff');
    $make('wrong','PG_RENEW_FULL_1_1');
    $calls=$remoteCalls;
    rqCheck(!deltaResellerPgRenew(1,30,30,true,1,'wrong',43)->success&&$remoteCalls===$calls,'wrong invoice buyer blocked');
    $connection->query("UPDATE ".$mainDbName.".reseller_bots SET volume_quota_limit=153 WHERE id=7");
    $make('low','PG_RENEW_FULL_1_1');
    rqCheck(!deltaResellerPgRenew(1,30,30,true,1,'low',42)->success&&$remoteCalls===$calls&&$total()===153,'insufficient reseller balance no remote mutation');
    $connection->query("UPDATE ".$mainDbName.".reseller_bots SET volume_quota_limit=500 WHERE id=7");
    $make('legacy','RENEW_ACCOUNT','approved',1);
    $perform=function($oid)use(&$remoteCalls){$remoteCalls++;return (object)['success'=>true];};
    rqCheck(deltaResellerLegacyRenew('legacy',42,'FULL',3,20,30,$perform)->success&&$total()===167,'legacy full renewal charge');
    $make('old-added','INCREASE_VOLUME_1_5','paid',0,5);
    rqCheck($total()===172,'legacy invoice old contribution');
    rqCheck(deltaResellerLegacyRenew('old-added',42,'VOLUME',3,5,0,$perform)->success&&$total()===172,'legacy volume not double counted');
    $make('legacy-day','INCREASE_DAY_1_6','paid',0,0);
    rqCheck(deltaResellerLegacyRenew('legacy-day',42,'DAY',3,0,30,$perform)->success&&$total()===174,'legacy date charge');
    $make('uncertain','PG_RENEW_FULL_1_1','processing_receipt');
    $remoteFail=true;
    $r=deltaResellerPgRenew(1,30,30,true,1,'uncertain',42);
    rqCheck(!$r->success&&$r->quota_review&&$total()===174,'ambiguous result must not deduct quota');
    rqCheck(deltaQuotaOne($connection,"SELECT state FROM pays WHERE hash_id='uncertain'")['state']==='quota_review','uncertain invoice state');
    $calls=$remoteCalls;
    rqCheck(!deltaResellerPgRenew(1,30,30,true,1,'uncertain',42)->success&&$remoteCalls===$calls,'ambiguous operation cannot replay');
    $make('later','PG_RENEW_FULL_1_1');
    rqCheck(!deltaResellerPgRenew(1,30,30,true,1,'later',42)->success&&$remoteCalls===$calls,'unresolved order cannot renew twice');
    echo "DELTA_RESELLER_RENEWAL_QUOTA_MYSQL_OK\n";
}finally{
    foreach([$child,$mainDbName] as $db)$connection->query("DROP DATABASE IF EXISTS ".$db);
    $connection->close();
}
