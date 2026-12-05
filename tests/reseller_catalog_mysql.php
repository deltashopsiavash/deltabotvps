<?php
require_once dirname(__DIR__).'/delta_reseller_transfer.php';
require_once dirname(__DIR__).'/delta_reseller_admins.php';
require_once dirname(__DIR__).'/delta_reseller_catalog.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
function rcOk($b,$msg){if(!$b)throw new RuntimeException($msg);}
function rcBlocked($fn){try{$fn();}catch(DeltaMoveBlocked $e){return;}throw new RuntimeException('expected block');}
$db=new mysqli(getenv('DELTA_CI_MYSQL_HOST')?:'127.0.0.1',getenv('DELTA_CI_MYSQL_USER')?:'root',getenv('DELTA_CI_MYSQL_PASSWORD')?:'',getenv('DELTA_CI_MYSQL_DB')?:'',(int)(getenv('DELTA_CI_MYSQL_PORT')?:3306));
$db->set_charset('utf8mb4');
$m='delta_rc_m_'.bin2hex(random_bytes(5));$c='delta_rc_c_'.bin2hex(random_bytes(5));
try{
    foreach([$m,$c] as $n){
        deltaMoveQuery($db,"CREATE DATABASE ".deltaMoveIdent($n)." CHARACTER SET utf8mb4");
        $t=fn($table)=>deltaMoveTable($n,$table);
        deltaMoveQuery($db,"CREATE TABLE ".$t('server_info')." (id INT AUTO_INCREMENT PRIMARY KEY,title VARCHAR(100),ucount VARCHAR(20),active INT,state INT) ENGINE=InnoDB");
        deltaMoveQuery($db,"CREATE TABLE ".$t('server_config')." (id INT AUTO_INCREMENT PRIMARY KEY,panel_url VARCHAR(100),username VARCHAR(100),password VARCHAR(100),type VARCHAR(20)) ENGINE=InnoDB");
        deltaMoveQuery($db,"CREATE TABLE ".$t('server_categories')." (id INT AUTO_INCREMENT PRIMARY KEY,server_id VARCHAR(20),title VARCHAR(100),parent INT,active INT) ENGINE=InnoDB");
        deltaMoveQuery($db,"CREATE TABLE ".$t('server_plans')." (id INT AUTO_INCREMENT PRIMARY KEY,server_id INT,catid INT,title VARCHAR(100),type VARCHAR(20),protocol VARCHAR(20),volume FLOAT,days FLOAT,price INT,acount BIGINT,custom_sni VARCHAR(500),active INT) ENGINE=InnoDB");
    }
    $rb=deltaMoveTable($m,'reseller_bots');
    deltaMoveQuery($db,"CREATE TABLE $rb (id INT PRIMARY KEY,db_name VARCHAR(64),admin_userid BIGINT,is_deleted INT,status INT,expires_at INT) ENGINE=InnoDB");
    deltaMoveQuery($db,"INSERT INTO $rb VALUES (1,'$c',111,0,1,0)");
    deltaRcSchema($db,$m);
    $mi=deltaMoveTable($m,'server_info');$ms=deltaMoveTable($m,'server_config');$mc=deltaMoveTable($m,'server_categories');$mp=deltaMoveTable($m,'server_plans');
    $ci=deltaMoveTable($c,'server_info');$cs=deltaMoveTable($c,'server_config');$cc=deltaMoveTable($c,'server_categories');$cp=deltaMoveTable($c,'server_plans');
    deltaMoveQuery($db,"INSERT INTO $mi VALUES (1,'PG 1','100',1,1),(2,'PG 2','200',1,1),(3,'draft','0',0,1)");
    deltaMoveQuery($db,"INSERT INTO $ms VALUES (1,'https://p1.invalid','admin','fixture','pasarguard'),(2,'https://p2.invalid','admin','fixture','pasarguard')");
    deltaMoveQuery($db,"INSERT INTO $mc VALUES (1,'0','root',0,1),(2,'1','child',1,1)");
    deltaMoveQuery($db,"INSERT INTO $mp VALUES (1,1,2,'plan1','pasarguard','vless',20,30,100,100,'{\"group_id\":9,\"note\":\"keep\"}',1),(2,2,1,'plan2','pasarguard','vless',30,30,200,100,NULL,1),(3,0,0,'draft','','',0,0,0,0,NULL,0)");
    deltaMoveQuery($db,"INSERT INTO $ci VALUES (1,'other','50',1,1)");
    deltaMoveQuery($db,"INSERT INTO $cs VALUES (1,'https://other.invalid','admin','fixture','other')");
    deltaMoveQuery($db,"INSERT INTO $cc VALUES (1,'0','other',0,1)");
    deltaMoveQuery($db,"INSERT INTO $cp VALUES (1,1,1,'other','other','vless',10,30,55,50,NULL,1)");
    // Legacy databases can have different sets of optional columns.
    deltaMoveQuery($db,"ALTER TABLE $mp ADD COLUMN flow VARCHAR(50) DEFAULT 'None'");
    deltaMoveQuery($db,"ALTER TABLE $mp ADD COLUMN npv_lock TINYINT(1) NOT NULL DEFAULT 0");
    deltaMoveQuery($db,"UPDATE $mp SET npv_lock=1 WHERE id=1");
    deltaMoveQuery($db,"ALTER TABLE $cp ADD COLUMN secret_code VARCHAR(64) DEFAULT NULL");
    $src=deltaRcSource($db,$m);
    rcBlocked(fn()=>deltaRcCopy($db,$m,1,$src['hash'],[1=>7,2=>8]));
    rcOk(str_contains(deltaRcSchemaDifference(deltaMoveColumns($db,$m,'server_plans'),deltaMoveColumns($db,$c,'server_plans')),'flow'),'diagnostic contains real column');
    foreach([$m,$c] as $n){
        foreach(deltaRcPlanMigrations($db,$n) as $sql)deltaMoveQuery($db,$sql);
        rcOk(deltaRcPlanMigrations($db,$n)===[],'additive migration idempotent');
    }
    $npv=deltaRcNpvLockMigration($db,$m,$c);
    rcOk(is_string($npv)&&str_contains($npv,'npv_lock'),'mother-only flag migration planned');
    deltaMoveQuery($db,$npv);
    rcOk(deltaRcNpvLockMigration($db,$m,$c)===null,'npv migration idempotent');
    rcOk((int)deltaMoveOne($db,"SELECT npv_lock FROM $cp WHERE id=1")['npv_lock']===0,'existing plan receives source default');
    rcOk(deltaRcSchemaDifference(deltaMoveColumns($db,$m,'server_plans'),deltaMoveColumns($db,$c,'server_plans'))==='','legacy schema repaired');
    rcOk((int)deltaMoveOne($db,"SELECT price FROM $cp WHERE id=1")['price']===55,'existing data unchanged by migration');
    $src=deltaRcSource($db,$m);rcOk(count($src['plans'])===2&&$src['pg']===[1,2],'source selection');
    rcBlocked(fn()=>deltaRcCopy($db,$m,1,$src['hash'],[1=>7]));
    // Two simultaneous shared holders model normal webhook/cron traffic.
    // The catalog must succeed without upgrading the host-wide guard.
    $guardPath=tempnam(sys_get_temp_dir(),'delta_rc_guard_');
    $guard=fopen($guardPath,'r');$other=fopen($guardPath,'r');
    rcOk(flock($guard,LOCK_SH|LOCK_NB)&&flock($other,LOCK_SH|LOCK_NB),'shared holders');
    $GLOBALS['deltaMoveGuard']=$guard;
    try{
        $oldTimeout=(int)deltaMoveOne($db,"SELECT @@SESSION.innodb_lock_wait_timeout AS n")['n'];
        $r=deltaRcRun($db,$m,1,$src['hash'],[1=>7,2=>8]);
        rcOk($r['panel']===2&&$r['category']===2&&$r['plan']===2,'copy counts under shared traffic');
        rcOk((int)deltaMoveOne($db,"SELECT @@SESSION.innodb_lock_wait_timeout AS n")['n']===$oldTimeout,'session timeout restored');
        rcOk(!flock($other,LOCK_EX|LOCK_NB),'normal guard still held');
    }finally{unset($GLOBALS['deltaMoveGuard']);fclose($guard);fclose($other);unlink($guardPath);}
    $p=deltaMoveOne($db,"SELECT * FROM $cp WHERE title='plan1'");
    rcOk((int)$p['server_id']!==1&&(int)$p['catid']!==2&&deltaRcGroupIs($p['custom_sni'],7),'ID mapping and selected group');
    rcOk(json_decode($p['custom_sni'],true)['note']==='keep','other group config retained');
    rcOk((int)$p['npv_lock']===1,'source NPV flag retained');
    $p2=deltaMoveOne($db,"SELECT * FROM $cp WHERE title='plan2'");rcOk(deltaRcGroupIs($p2['custom_sni'],8),'separate panel group');
    rcOk((int)deltaMoveOne($db,"SELECT price FROM $cp WHERE id=1")['price']===55,'existing plan preserved');
    $r=deltaRcCopy($db,$m,1,$src['hash'],[1=>7,2=>8]);rcOk($r['plan']===0&&$r['panel']===0&&$r['category']===0,'idempotent');
    rcBlocked(fn()=>deltaRcCopy($db,$m,1,$src['hash'],[1=>99,2=>8]));
    deltaMoveQuery($db,"UPDATE $mp SET price=101 WHERE id=1");rcBlocked(fn()=>deltaRcCopy($db,$m,1,$src['hash'],[1=>7,2=>8]));
    $src=deltaRcSource($db,$m);deltaMoveQuery($db,"INSERT INTO $mp (id,server_id,catid,title,type,protocol,volume,days,price,acount,custom_sni,active) VALUES (4,1,2,'new','pasarguard','vless',40,30,100,100,NULL,1),(5,1,2,'bad','pasarguard','vless',50,30,100,100,'broken',1)");
    $src=deltaRcSource($db,$m);rcBlocked(fn()=>deltaRcCopy($db,$m,1,$src['hash'],[1=>7,2=>8]));
    rcOk(!deltaMoveOne($db,"SELECT id FROM $cp WHERE title='new'"),'rollback new plan on later failure');
    echo "DELTA_RESELLER_CATALOG_MYSQL_OK\n";
}finally{foreach([$c,$m] as $n)deltaMoveQuery($db,"DROP DATABASE IF EXISTS ".deltaMoveIdent($n));}
