<?php
// Read-only inspection: no panel mutation, balance changes or SQL writes.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/baseInfo.php';
require_once dirname(__DIR__).'/delta_reseller_transfer.php';
if($argc!==4||!preg_match('/^[1-9]\d*$/D',$argv[1])||!preg_match('/^[1-9]\d*$/D',$argv[2])||$argv[1]===$argv[2]||$argv[3]!=='--check'){
    fwrite(STDERR,"Usage: php scripts/check-pg-remark-conflict.php ORDER_A ORDER_B --check\n");exit(2);
}
try{
    $db=new mysqli('localhost',$dbUserName,$dbPassword,$dbName);
    $db->set_charset('utf8mb4');
    $a=(int)$argv[1];$b=(int)$argv[2];
    $orders=deltaMoveRows($db,"SELECT id,userid,server_id,remark,token,uuid,expire_date,status FROM orders_list WHERE id IN ($a,$b) ORDER BY id");
    if(count($orders)!==2)throw new RuntimeException('Expected exactly two existing mother-bot orders');
    $panels=[];
    foreach($orders as $o){
        $sid=(int)$o['server_id'];
        $panels[$sid]=deltaMoveOne($db,"SELECT * FROM server_config WHERE id=$sid");
        if(!$panels[$sid]||deltaMovePgIpBase($panels[$sid])===null)throw new RuntimeException('Expected a direct-IP PasarGuard panel');
    }
    if($orders[0]['remark']!==$orders[1]['remark']||deltaMovePgIpBase($panels[(int)$orders[0]['server_id']])!==deltaMovePgIpBase($panels[(int)$orders[1]['server_id']]))throw new RuntimeException('Orders are not on the same panel with the same remark');
    echo "DELTA_PG_CONFLICT_CHECK_ONLY\n";
    $matches=[];
    foreach($orders as $o){
        $id=(int)$o['id'];$sid=(int)$o['server_id'];
        echo 'ORDER '.$id.' | PANEL '.$sid.' | EXPIRE '.(int)$o['expire_date'].' | STATUS '.(int)$o['status']."\n";
        try{
            deltaMovePgVerify($panels[$sid],[['id'=>$id,'remark'=>(string)$o['remark'],'token'=>(string)$o['token']]],microtime(true)+25);
            echo "ORDER $id TOKEN MATCH\n";$matches[]=$id;
        }catch(DeltaMoveBlocked $e){
            echo "ORDER $id TOKEN UNVERIFIED | ".$e->getMessage()."\n";
        }
    }
    echo count($matches)===1?'ONE VERIFIED ORDER: '.$matches[0]."\n":"NO UNIQUE VERIFIED ORDER\n";
    echo "NO CHANGES MADE\n";
}catch(Throwable $e){fwrite(STDERR,"DELTA_PG_CONFLICT_CHECK_FAILED (check database, IDs and panel access)\n");exit(1);}
