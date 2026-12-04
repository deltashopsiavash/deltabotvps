<?php
require_once dirname(__DIR__).'/delta_reseller_transfer.php';
require_once dirname(__DIR__).'/delta_reseller_admins.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
function okRa($b,$msg){if(!$b)throw new RuntimeException($msg);}
function blockedRa($fn){try{$fn();}catch(DeltaMoveBlocked $e){return;}throw new RuntimeException('expected block');}
$db=new mysqli(getenv('DELTA_CI_MYSQL_HOST')?:'127.0.0.1',getenv('DELTA_CI_MYSQL_USER')?:'root',getenv('DELTA_CI_MYSQL_PASSWORD')?:'',getenv('DELTA_CI_MYSQL_DB')?:'',(int)(getenv('DELTA_CI_MYSQL_PORT')?:3306));
$db->set_charset('utf8mb4');
$prefix='delta_ra_'.bin2hex(random_bytes(4));$m=$prefix.'_m';$c=$prefix.'_c';$o=$prefix.'_o';
try{
    foreach([$m,$c,$o] as $n){
        deltaMoveQuery($db,"CREATE DATABASE ".deltaMoveIdent($n));
        $u=deltaMoveTable($n,'users');
        deltaMoveQuery($db,"CREATE TABLE $u (id INT AUTO_INCREMENT PRIMARY KEY,userid VARCHAR(40),name VARCHAR(100),username VARCHAR(100),refcode VARCHAR(50),wallet INT,date VARCHAR(50),step VARCHAR(100),isAdmin INT) ENGINE=InnoDB");
        deltaMoveQuery($db,"INSERT INTO $u (userid,name,username,refcode,wallet,date,step,isAdmin) VALUES ('111','test','','0',7500,'1','none',0),('222','primary','','0',0,'1','none',1),('333','banned','','0',0,'1','banned',0)");
    }
    $rb=deltaMoveTable($m,'reseller_bots');
    deltaMoveQuery($db,"CREATE TABLE $rb (id INT PRIMARY KEY,db_name VARCHAR(64),admin_userid BIGINT,is_deleted INT) ENGINE=InnoDB");
    deltaMoveQuery($db,"INSERT INTO $rb VALUES (1,'$c',222,0),(2,'$o',222,0),(3,'$m',222,0)");
    $read=fn($n,$uid)=>deltaMoveOne($db,"SELECT * FROM ".deltaMoveTable($n,'users')." WHERE userid='$uid'");
    deltaRaChange($db,$m,1,111,true);
    okRa((int)$read($c,111)['isAdmin']===1 && (int)$read($m,111)['isAdmin']===0 && (int)$read($o,111)['isAdmin']===0,'database isolation');
    deltaRaChange($db,$m,1,111,false);
    okRa((int)$read($c,111)['isAdmin']===0 && (int)$read($c,111)['wallet']===7500,'remove permission only');
    deltaRaChange($db,$m,1,444,true);deltaRaChange($db,$m,1,444,true);
    okRa((int)$read($c,444)['isAdmin']===1 && !$read($m,444) && !$read($o,444),'new admin and idempotence');
    blockedRa(fn()=>deltaRaChange($db,$m,1,222,false));
    blockedRa(fn()=>deltaRaChange($db,$m,1,333,true));
    blockedRa(fn()=>deltaRaChange($db,$m,3,111,true));
    deltaMoveQuery($db,"INSERT INTO $rb VALUES (4,'$c',222,0)");
    blockedRa(fn()=>deltaRaChange($db,$m,1,111,true));
    echo "DELTA_RESELLER_ADMIN_MYSQL_ISOLATION_OK\n";
}finally{foreach([$o,$c,$m] as $n)deltaMoveQuery($db,"DROP DATABASE IF EXISTS ".deltaMoveIdent($n));}
