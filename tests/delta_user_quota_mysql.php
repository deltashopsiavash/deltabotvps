<?php
// Real MySQL fixture; never run against live data. Creates and removes its own DB.
require_once dirname(__DIR__).'/delta_user_quota.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
function qcheck($value,$msg){if(!$value)throw new RuntimeException($msg);}
function qremain($uid,$value){qcheck(deltaQuotaAvailable(deltaQuotaRead($uid))===$value,'unexpected balance for '.$uid);}
function qreject(callable $fn,$msg){$failed=false;try{$fn();}catch(Throwable $e){$failed=true;}qcheck($failed,$msg);}
$connection=new mysqli(getenv('DELTA_CI_MYSQL_HOST')?:'127.0.0.1',getenv('DELTA_CI_MYSQL_USER')?:'root',getenv('DELTA_CI_MYSQL_PASSWORD')?:'',getenv('DELTA_CI_MYSQL_DB')?:'delta_ci',(int)(getenv('DELTA_CI_MYSQL_PORT')?:3306));
$connection->set_charset('utf8mb4');
$name='delta_quota_fixture_'.bin2hex(random_bytes(6));
$connection->query("CREATE DATABASE ".$name);
$connection->select_db($name);
$from_id=999;
try{
    $connection->query("CREATE TABLE setting(id INT AUTO_INCREMENT PRIMARY KEY,type VARCHAR(100),value TEXT) ENGINE=InnoDB");
    $connection->query("CREATE TABLE server_plans(id INT PRIMARY KEY,volume DECIMAL(12,3),quota_charge_volume DECIMAL(12,3)) ENGINE=InnoDB");
    $connection->query("CREATE TABLE orders_list(id INT AUTO_INCREMENT PRIMARY KEY,userid VARCHAR(30),fileid INT,status INT,delta_transfer_source_id INT NULL) ENGINE=InnoDB");
    $connection->query("CREATE TABLE pays(id INT AUTO_INCREMENT PRIMARY KEY,hash_id VARCHAR(100) UNIQUE,user_id BIGINT,type VARCHAR(100),state VARCHAR(40),price INT,volume INT,day INT) ENGINE=InnoDB");
    $connection->query("INSERT INTO setting(type,value) VALUES ('USER_BUY_VOLUME_LIMIT_7','100'),('USER_BUY_VOLUME_BASE_7','20'),('USER_BUY_VOLUME_LIMIT_8','0')");
    $connection->query("INSERT INTO server_plans VALUES (1,30,30)");
    $connection->query("INSERT INTO orders_list(userid,fileid,status) VALUES ('7',1,1)");
    $connection->query("INSERT INTO pays(hash_id,user_id,type,state,price,volume,day) VALUES ('old',7,'BUY_SUB','pending',0,0,0)");
    deltaQuotaMigrateDb($connection,$name,$name);
    qremain(7,90);qremain(8,0);
    qcheck((int)deltaQuotaOne($connection,"SELECT delta_quota_gb FROM pays WHERE hash_id='old'")['delta_quota_gb']===-1,'unsafe old invoice not invalidated');
    $connection->query("DELETE FROM orders_list");$connection->query("DELETE FROM server_plans");
    deltaQuotaMigrateDb($connection,$name,$name);qremain(7,90);
    $make=function($hash,$uid=7,$type='BUY_SUB',$price=0)use($connection){
        deltaQuotaExec($connection,"INSERT INTO pays(hash_id,user_id,type,state,price,volume,day) VALUES(?,?,?,'pending',?,0,0)",'sisi',$hash,$uid,$type,$price);
        return deltaQuotaOne($connection,"SELECT * FROM pays WHERE hash_id=?",'s',$hash);
    };
    $store=function($uid,$cost,$hash='')use($connection){
        $s=$connection->prepare("INSERT INTO orders_list(userid,fileid,status) VALUES(?,123,1)");
        $s->bind_param('i',$uid);$id=deltaQuotaStoreOrder($s,$uid,$cost,$hash);$s->close();return $id;
    };
    $oid=$store(7,20);qremain(7,70);
    $connection->query("DELETE FROM orders_list WHERE id=".(int)$oid);qremain(7,70);
    $p=$make('bulk');deltaQuotaMarkInvoice('bulk',7,60);
    deltaQuotaReserve($p,7,30,2);qremain(7,10);
    $p2=$make('competing');deltaQuotaMarkInvoice('competing',7,20);
    qreject(fn()=>deltaQuotaReserve($p2,7,20,1),'overbooking accepted');
    qreject(fn()=>deltaQuotaReserve($p,7,30,2),'duplicate invoice accepted');
    qreject(fn()=>deltaQuotaReserve($p2,8,20,1),'cross-user invoice accepted');
    $a=$store(7,30,'bulk');qremain(7,10);
    $connection->query("DELETE FROM orders_list WHERE id=".(int)$a);
    $b=$store(7,30,'bulk');deltaQuotaFinishPurchase(7,'bulk');qremain(7,10);
    $connection->query("DELETE FROM orders_list WHERE id=".(int)$b);
    qremain(7,10);
    qreject(fn()=>deltaQuotaStoreOrder($connection->prepare("INSERT INTO orders_list(userid,fileid,status) VALUES ('7',1,1)"),7,30,'bulk'),'finished hold accepted');
    qcheck((int)deltaQuotaOne($connection,"SELECT COUNT(*) c FROM orders_list")['c']===0,'failed order committed');
    deltaQuotaAdmin(7,'inc',50);qremain(7,60);
    $p3=$make('custom');deltaQuotaMarkInvoice('custom',7,17);
    qreject(fn()=>deltaQuotaReserve($p3,7,18,1),'changed quote accepted');
    deltaQuotaReserve($p3,7,17,1);qremain(7,43);$store(7,17,'custom');deltaQuotaFinishPurchase(7,'custom');qremain(7,43);
    $p4=$make('renew',7,'PG_RENEW_VOLUME_1_2',10000);
    deltaQuotaReserve($p4,7,11,1,true);qremain(7,32);deltaQuotaCompleteRenewal(7,'renew',11);qremain(7,32);
    $connection->query("DELETE FROM pays WHERE hash_id IN ('bulk','custom','renew')");
    qremain(7,32);deltaQuotaMigrateDb($connection,$name,$name);qremain(7,32);
    $p5=$make('fail');deltaQuotaMarkInvoice('fail',7,9);deltaQuotaReserve($p5,7,9,1);
    qremain(7,23);deltaQuotaFail(7,'fail',true);qremain(7,32);
    $p6=$make('uncertain');deltaQuotaMarkInvoice('uncertain',7,10);deltaQuotaReserve($p6,7,10,1);
    deltaQuotaFail(7,'uncertain',false);qremain(7,32);
    qcheck(deltaQuotaOne($connection,"SELECT state FROM pays WHERE hash_id='uncertain'")['state']==='quota_review','uncertain invoice protected');
    qreject(fn()=>deltaQuotaReserve($p6,7,10,1),'uncertain order retried');
    deltaQuotaRecordPaidVolume(7,'paid-addon',40);qremain(7,0);
    deltaQuotaRecordPaidVolume(7,'paid-addon',40);qremain(7,0);
    qcheck((int)deltaQuotaRead(7)['reserved_gb']===0,'failed order still holds GB');
    deltaQuotaFail(7,'uncertain',true);qremain(7,0);
    deltaQuotaAdmin(7,'inc',10);qremain(7,10);
    deltaQuotaAdmin(7,'dec',5);qremain(7,5);
    $connection->query("DELETE FROM orders_list");$connection->query("DELETE FROM pays");qremain(7,5);
    deltaQuotaAdmin(7,'set',100);qcheck((int)deltaQuotaRead(7)['used_gb']>0,'setting limit erased consumption');
    deltaQuotaAdmin(9,'set',40);
    $partial=$make('partial',9);
    deltaQuotaMarkInvoice('partial',9,30);
    deltaQuotaReserve($partial,9,10,3);qremain(9,10);
    $store(9,10,'partial');qremain(9,10);
    deltaQuotaFail(9,'partial',false);qremain(9,30);
    qcheck((int)deltaQuotaRead(9)['used_gb']===10&&(int)deltaQuotaRead(9)['reserved_gb']===0,'partial failure must release only undelivered units');
    $connection->query("CREATE TABLE users(userid BIGINT PRIMARY KEY,wallet BIGINT NOT NULL) ENGINE=InnoDB");
    $connection->query("INSERT INTO users VALUES(7,150000)");
    $make('wallet-fail',7,'BUY_SUB',100000);
    deltaQuotaExec($connection,"UPDATE pays SET state='processing' WHERE hash_id='wallet-fail'");
    deltaWalletProvisionFail('wallet-fail',7,false);
    qcheck(deltaWalletHasFunds(7,150000),'failed wallet invoice debited balance');
    qreject(fn()=>deltaWalletProvisionComplete('wallet-fail',7,100000),'uncertain wallet invoice replayed');
    $make('wallet-ok',7,'BUY_SUB',100000);
    deltaQuotaExec($connection,"UPDATE pays SET state='processing' WHERE hash_id='wallet-ok'");
    deltaWalletProvisionComplete('wallet-ok',7,100000);
    qcheck(deltaWalletHasFunds(7,50000)&&!deltaWalletHasFunds(7,50001),'success wallet debit wrong');
    qreject(fn()=>deltaWalletProvisionComplete('wallet-ok',7,100000),'wallet debited twice');
    $entry=deltaQuotaOne($connection,"SELECT wallet_before,wallet_after,amount FROM delta_wallet_provision_ledger WHERE invoice_key=?",'s',deltaQuotaKey('wallet-ok'));
    qcheck((int)$entry['wallet_before']===150000&&(int)$entry['wallet_after']===50000&&(int)$entry['amount']===100000,'wallet ledger mismatch');
    require __DIR__.'/invoice_mysql.php';
    echo "DELTA_USER_QUOTA_MYSQL_PASS\n";
}finally{$connection->query("DROP DATABASE ".$name);$connection->close();}
