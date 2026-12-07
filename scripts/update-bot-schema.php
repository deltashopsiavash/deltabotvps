<?php
// Additive migrations, invoked by the unified updater after a verified SQL backup.
// Never invoke the legacy install/update.php: it drops tables and resets order status.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if($argc!==3||!in_array($argv[2],['--check','--apply','--quota-rollback-opening'],true))exit(2);
require $argv[1];
require_once dirname(__DIR__).'/delta_reseller_transfer.php';
require_once dirname(__DIR__).'/delta_reseller_catalog.php';
require_once dirname(__DIR__).'/delta_user_quota.php';
require_once dirname(__DIR__).'/delta_reseller_renewal_quota.php';
$apply=$argv[2]==='--apply';
try{
    $conn=new mysqli('localhost',$dbUserName,$dbPassword,$dbName);$conn->set_charset('utf8mb4');
    $mother=$dbName;deltaMoveIdent($mother);
    $rb=deltaMoveTable($mother,'reseller_bots');
    $dbs=[$mother=>true];
    foreach(deltaMoveRows($conn,"SELECT db_name,status,is_deleted FROM $rb") as $row){
        if(!empty($row['is_deleted']))continue;
        $name=(string)$row['db_name'];
        if($name===''||$name===$mother){
            if((int)$row['status']===1)throw new RuntimeException('invalid active reseller database');
            continue;
        }
        if((int)$row['status']!==1 && deltaMoveEngine($conn,$name,'orders_list')==='')continue;
        deltaMoveIdent($name);$dbs[$name]=true;
    }
    if($argv[2]==='--quota-rollback-opening'){
        foreach(array_keys($dbs) as $db)deltaQuotaRollbackOpening($conn,$db);
        echo "DELTA_QUOTA_OPENING_ROLLBACK_OK\n";exit;
    }
    $changes=[];
    foreach(array_keys($dbs) as $db){
        foreach(array_merge(deltaMoveRequiredTables(),['server_categories']) as $table){
            $engine=deltaMoveEngine($conn,$db,$table);
            if($engine==='')throw new RuntimeException('required table missing: '.$db.'.'.$table);
            if($engine!=='INNODB')$changes[]="ALTER TABLE ".deltaMoveTable($db,$table)." ENGINE=InnoDB";
        }
        foreach(deltaRcPlanMigrations($conn,$db) as $sql)$changes[]=$sql;
        $npv=deltaRcNpvLockMigration($conn,$mother,$db);
        if($npv!==null)$changes[]=$npv;
        $columns=deltaMoveColumns($conn,$db,'orders_list');
        foreach(['delta_display_name'=>'VARCHAR(100) CHARACTER SET utf8mb4 NULL DEFAULT NULL','delta_transfer_source_id'=>'INT NULL DEFAULT NULL'] as $name=>$ddl){
            if(!in_array($name,$columns,true))$changes[]="ALTER TABLE ".deltaMoveTable($db,'orders_list')." ADD COLUMN ".deltaMoveIdent($name)." ".$ddl;
        }
    }
    $engine=deltaMoveEngine($conn,$mother,'reseller_bots');
    if($engine==='')throw new RuntimeException('reseller registry missing');
    if($engine!=='INNODB')$changes[]="ALTER TABLE $rb ENGINE=InnoDB";
    echo "DELTA_SCHEMA_PLAN: ".count($changes)." changes for ".count($dbs)." databases\n";
    if($apply){
        foreach($changes as $sql)deltaMoveQuery($conn,$sql);
        deltaMoveHistorySchema($conn,$mother);
        deltaRcSchema($conn,$mother);
        if(deltaMoveEngine($conn,$mother,'delta_reseller_moved_orders')!=='INNODB')throw new RuntimeException('history table not transactional');
        foreach(array_keys($dbs) as $db)deltaQuotaMigrateDb($conn,$db,$mother);
        echo "DELTA_USER_QUOTA_LEDGER_READY\n";
        foreach(array_keys($dbs) as $db){
            if($db===$mother)continue;
            $conn->select_db($db);
            deltaResellerRenewSchema($conn);
            if(deltaMoveEngine($conn,$db,'delta_reseller_renewal_charges')!=='INNODB')throw new RuntimeException('renewal ledger not transactional');
        }
        $conn->select_db($mother);
        echo "DELTA_RESELLER_RENEWAL_LEDGER_READY\n";
        echo "DELTA_SCHEMA_READY\n";
    }else echo "DELTA_SCHEMA_CHECK_OK\n";
}catch(DeltaMoveBlocked $e){fwrite(STDERR,"DELTA_SCHEMA_FAILED: ".$e->getMessage()."\n");exit(1);}
catch(Throwable $e){fwrite(STDERR,"DELTA_SCHEMA_FAILED: check required tables and database permissions; no automatic SQL restore.\n");exit(1);}
