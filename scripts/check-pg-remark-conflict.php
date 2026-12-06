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
    $base=deltaMovePgIpBase($panels[(int)$orders[0]['server_id']]);
    // Use the mother panel admin for read-only lookup of both historical IDs.
    // HTTP 404 is reported as not found for this admin, never as proof of deletion.
    $panel=$panels[(int)$orders[0]['server_id']];
    $deadline=microtime(true)+30;$token='';$tls=[true,2];$root='';
    foreach([$base,$base.'/dashboard'] as $api){
        $login=deltaPgEditTransport($api.'/api/admin/token',function($peer,$host)use($api,$panel,$deadline,&$tls){
            $tls=[$peer,$host];
            $ch=deltaMovePgCurl($api.'/api/admin/token',['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],$peer,$host,$deadline,['username'=>(string)$panel['username'],'password'=>(string)$panel['password']]);
            try{
                $raw=curl_exec($ch);
                return ['errno'=>curl_errno($ch),'http'=>(int)curl_getinfo($ch,CURLINFO_HTTP_CODE),'json'=>json_decode((string)$raw,true)];
            }finally{curl_close($ch);}
        });
        if(empty($login['errno'])&&$login['http']>=200&&$login['http']<300&&is_string($login['json']['access_token']??null)&&$login['json']['access_token']!==''){
            $token=$login['json']['access_token'];$root=$api;break;
        }
    }
    if($token===''||preg_match('/[\r\n]/',$token))throw new RuntimeException('Panel login failed');
    foreach($orders as $o){
        $id=(int)$o['id'];$pgid=deltaPgSubscriptionUserId($o['token']??null);
        echo 'ORDER '.$id.' | STORED PG USER ID '.($pgid??'UNKNOWN')."\n";
        if($pgid===null)continue;
        $found=false;$notFound=0;
        foreach(array_unique([$root,$base,$base.'/dashboard']) as $api){
            $ch=deltaMovePgCurl($api.'/api/user/by-id/'.rawurlencode($pgid),['Accept: application/json','Authorization: Bearer '.$token],$tls[0],$tls[1],$deadline);
            try{$raw=curl_exec($ch);$errno=curl_errno($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);}finally{curl_close($ch);}
            if($errno)continue;
            if($http===404){$notFound++;continue;}
            if($http!==200)continue;
            $j=json_decode((string)$raw,true);
            if(!is_array($j)||(!is_int($j['id']??null)&&!is_string($j['id']??null))||(string)$j['id']!==$pgid)continue;
            $status=(string)($j['status']??'unknown');
            if(!preg_match('/^[a-zA-Z0-9_-]{1,32}$/D',$status))$status='unknown';
            echo 'PG USER '.$pgid.' FOUND | STATUS '.$status.' | REMARK '.((string)($j['username']??'')===(string)$o['remark']?'MATCH':'DIFFERENT')."\n";
            $found=true;break;
        }
        if(!$found)echo 'PG USER '.$pgid.' '.($notFound?'NOT FOUND FOR THIS ADMIN (HTTP 404; not proof of deletion)':'LOOKUP UNVERIFIED')."\n";
    }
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
