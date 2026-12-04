<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/baseInfo.php';
require_once dirname(__DIR__).'/delta_reseller_transfer.php';
if($argc!==3||!preg_match('/^[1-9]\d*$/D',$argv[1])||!in_array($argv[2],['--check','--apply'],true)){
    fwrite(STDERR,"Usage: php scripts/prepare-reseller-transfer.php RESELLER_ID --check|--apply\n");exit(2);
}
$rid=(int)$argv[1];$apply=$argv[2]==='--apply';
try{
    if($apply){
        if(!function_exists('posix_geteuid')||posix_geteuid()!==0)throw new RuntimeException('Run as root');
        $path=deltaMoveGuardPath();$dir=dirname($path);
        if(is_link($dir)||is_link($path))throw new RuntimeException('Unsafe guard path');
        if(!is_dir($dir)&&!mkdir($dir,0755))throw new RuntimeException('Guard directory failed');
        if(fileowner($dir)!==0||!chmod($dir,0755))throw new RuntimeException('Guard directory permission failed');
        if(!file_exists($path)){
            $new=fopen($path,'x');if(!$new)throw new RuntimeException('Guard creation failed');fclose($new);chmod($path,0644);
        }
        if(!is_file($path)||fileowner($path)!==0||!chmod($path,0644))throw new RuntimeException('Guard file permission failed');
        $guard=fopen($path,'r');if(!$guard||!flock($guard,LOCK_EX|LOCK_NB))throw new RuntimeException('Bot is busy; use maintenance window');
    }
    $conn=new mysqli('localhost',$dbUserName,$dbPassword,$dbName);$conn->set_charset('utf8mb4');
    $m=$dbName;$rb=deltaMoveTable($m,'reseller_bots');
    $r=deltaMoveOne($conn,"SELECT db_name FROM $rb WHERE id=$rid AND status=1 AND is_deleted=0");
    $c=(string)($r['db_name']??'');
    if($c===''||$c===$m)throw new RuntimeException('Invalid reseller database');
    foreach([$m,$c] as $db){
        deltaMoveIdent($db);
        foreach(deltaMoveRequiredTables() as $table){
            $engine=deltaMoveEngine($conn,$db,$table);
            if($engine==='')throw new RuntimeException('Required table missing');
            if($engine!=='INNODB'){
                echo "$db.$table $engine -> InnoDB\n";
                if($apply)deltaMoveQuery($conn,"ALTER TABLE ".deltaMoveTable($db,$table)." ENGINE=InnoDB");
            }
        }
        $columns=deltaMoveColumns($conn,$db,'orders_list');
        foreach(['delta_display_name'=>'VARCHAR(100) CHARACTER SET utf8mb4 NULL DEFAULT NULL','delta_transfer_source_id'=>'INT NULL DEFAULT NULL'] as $name=>$ddl){
            if(!in_array($name,$columns,true)){
                echo "$db.orders_list add $name\n";
                if($apply)deltaMoveQuery($conn,"ALTER TABLE ".deltaMoveTable($db,'orders_list')." ADD COLUMN ".deltaMoveIdent($name)." ".$ddl);
            }
        }
    }
    if(deltaMoveEngine($conn,$m,'reseller_bots')!=='INNODB')throw new RuntimeException('reseller_bots must be InnoDB');
    if($apply)deltaMoveHistorySchema($conn,$m);
    echo $apply?"DELTA_TRANSFER_SCHEMA_READY\n":"DELTA_TRANSFER_SCHEMA_CHECK_ONLY (no writes)\n";
}catch(Throwable $e){fwrite(STDERR,"DELTA_TRANSFER_SCHEMA_FAILED (inspect table schema and database access)\n");exit(1);}
