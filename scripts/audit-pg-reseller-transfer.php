<?php
/** Read-only audit: compare every eligible order against both panel admins.
 * Never emit passwords, full subscription URLs, access tokens or raw API bodies.
 * No database or remote user mutations. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if($argc!==5||!preg_match('/^[1-9]\d*$/D',$argv[1])||!preg_match('/^[1-9]\d*$/D',$argv[2])||!preg_match('/^[1-9]\d*$/D',$argv[3])||!preg_match('/^[1-9]\d*$/D',$argv[4])){
    fwrite(STDERR,"Usage: php audit-pg-reseller-transfer.php RESELLER OWNER SOURCE_PANEL TARGET_PANEL\n");exit(2);
}
$live='/var/www/html/deltabotvps';
require_once $live.'/baseInfo.php';
require_once $live.'/delta_reseller_transfer.php';
function pgAuditLogin(array $p): array {
    $base=deltaMovePgIpBase($p);
    if($base===null)throw new RuntimeException('Invalid direct-IP PasarGuard panel');
    $tls=[true,2];$deadline=microtime(true)+25;
    foreach([$base,$base.'/dashboard'] as $root){
        $r=deltaPgEditTransport($root.'/api/admin/token',function($peer,$host)use($root,$p,&$tls,$deadline){
            $tls=[$peer,$host];
            $ch=deltaMovePgCurl($root.'/api/admin/token',['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],$peer,$host,$deadline,['username'=>(string)$p['username'],'password'=>(string)$p['password']]);
            try{$raw=curl_exec($ch);return ['http'=>(int)curl_getinfo($ch,CURLINFO_HTTP_CODE),'errno'=>curl_errno($ch),'json'=>json_decode((string)$raw,true)];}finally{curl_close($ch);}
        });
        $t=$r['json']['access_token']??null;
        if(!$r['errno']&&$r['http']>=200&&$r['http']<300&&is_string($t)&&$t!==''&&!preg_match('/[\r\n]/',$t))return [$root,['Accept: application/json','Authorization: Bearer '.$t],$tls];
        if(in_array($r['http'],[401,403,429],true))break;
    }
    throw new RuntimeException('Panel login failed #'.(int)$p['id'].' HTTP '.(int)($r['http']??0));
}
function pgAuditResult(array $o,$json,int $http,int $errno): array {
    $ret=['http'=>$http,'errno'=>$errno,'id'=>'-','name'=>'-','token'=>'-','match'=>false];
    if($errno||$http!==200||!is_array($json))return $ret;
    $rid=$json['id']??null;
    if((is_string($rid)||is_int($rid))&&preg_match('/^[1-9]\d*$/D',(string)$rid))$ret['id']=(string)$rid;
    $ret['name']=($json['username']??null)===$o['remark']?'MATCH':'DIFFERENT_OR_MISSING';
    $remote=deltaPgRemoteSubscription($json,(string)$o['remark']);
    $stored=deltaPgSubscriptionUserId($o['token']??null);
    if($remote!==null){
        $ret['token']=deltaPgSameSubscription($o['token']??null,$remote)?'MATCH':'DIFFERENT';
        $ret['match']=$ret['token']==='MATCH'&&$ret['name']==='MATCH'&&($stored===null||$ret['id']==='-'||$ret['id']===$stored);
    }else{
        $ret['token']='MISSING_OR_INCONSISTENT';
    }
    return $ret;
}
function pgAuditBatch(array $login,array $orders,string $route): array {
    [$root,$headers,$tls]=$login;$out=[];
    foreach(array_chunk($orders,8) as $batch){
        $multi=curl_multi_init();$handles=[];$deadline=microtime(true)+10;
        try{
            foreach($batch as $o){
                $key=$route==='by-id'?deltaPgSubscriptionUserId($o['token']??null):(string)$o['remark'];
                if($key===null)continue;
                $path=$route==='legacy-name'?'/api/user/':'/api/user/'.$route.'/';
                $ch=deltaMovePgCurl($root.$path.rawurlencode($key),$headers,$tls[0],$tls[1],$deadline);
                $handles[]=[$ch,$o];
                if(curl_multi_add_handle($multi,$ch)!==CURLM_OK)throw new RuntimeException('Audit could not start a batch');
            }
            do{
                $rc=curl_multi_exec($multi,$running);
                if($rc!==CURLM_OK)throw new RuntimeException('Audit batch failed');
                if($running&&curl_multi_select($multi,0.2)===-1)usleep(10000);
            }while($running&&microtime(true)<$deadline);
            foreach($handles as [$ch,$o]){
                $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
                $errno=curl_errno($ch);if($running&&$http===0&&$errno===0)$errno=28;
                $out[(int)$o['id']]=pgAuditResult($o,json_decode((string)curl_multi_getcontent($ch),true),$http,$errno);
            }
        }finally{
            foreach($handles as [$ch,$o]){curl_multi_remove_handle($multi,$ch);curl_close($ch);}
            curl_multi_close($multi);
        }
    }
    return $out;
}
function pgAuditPanel(array $p,array $orders): array {
    $login=pgAuditLogin($p);$result=[];
    echo "PANEL #".(int)$p['id']." LOGIN_OK\n";
    $first=pgAuditBatch($login,$orders,'by-id');
    $pending=[];
    foreach($orders as $o){
        $id=(int)$o['id'];$result[$id]=['id_lookup'=>$first[$id]??null,'name_lookup'=>null,'legacy_lookup'=>null,'verified'=>!empty($first[$id]['match'])];
        if(!$result[$id]['verified'])$pending[]=$o;
    }
    $second=pgAuditBatch($login,$pending,'by-username');$fallback=[];
    foreach($pending as $o){
        $id=(int)$o['id'];$r=$second[$id]??null;$result[$id]['name_lookup']=$r;$result[$id]['verified']=!empty($r['match']);
        if(!$result[$id]['verified']&&(!$r||in_array($r['http'],[0,404,405,422],true)))$fallback[]=$o;
    }
    $third=pgAuditBatch($login,$fallback,'legacy-name');
    foreach($fallback as $o){$id=(int)$o['id'];$r=$third[$id]??null;$result[$id]['legacy_lookup']=$r;$result[$id]['verified']=!empty($r['match']);}
    return $result;
}
function pgAuditSummary(array $r): string {
    $parts=[];
    foreach(['id_lookup'=>'ID','name_lookup'=>'NAME','legacy_lookup'=>'LEGACY_NAME'] as $k=>$label){
        $v=$r[$k]??null;if(!$v)continue;
        $parts[]=$label.':HTTP='.$v['http'].',CURL='.$v['errno'].',PG='.$v['id'].',NAME='.$v['name'].',TOKEN='.$v['token'];
    }
    return ($r['verified']?'VERIFIED':'UNVERIFIED').' '.implode(' ; ',$parts);
}
try{
    $rid=(int)$argv[1];$owner=(int)$argv[2];$sid=(int)$argv[3];$tid=(int)$argv[4];
    $db=new mysqli('localhost',$dbUserName,$dbPassword,$dbName);$db->set_charset('utf8mb4');
    $b=deltaMoveOne($db,"SELECT owner_userid,db_name,status,is_deleted FROM reseller_bots WHERE id=$rid");
    if(!$b||(int)$b['owner_userid']!==$owner||(int)$b['status']!==1||!empty($b['is_deleted'])||$b['db_name']===$dbName)throw new RuntimeException('Reseller owner or status changed');
    $source=deltaMoveOne($db,"SELECT * FROM server_config WHERE id=$sid");
    $target=deltaMoveOne($db,"SELECT * FROM ".deltaMoveTable((string)$b['db_name'],'server_config')." WHERE id=$tid");
    if(!$source||!$target||($source['type']??'')!=='pasarguard'||($target['type']??'')!=='pasarguard'||deltaMovePgIpBase($source)===null||deltaMovePgIpBase($source)!==deltaMovePgIpBase($target))throw new RuntimeException('Source and target physical panel mismatch');
    $orders=deltaMoveRows($db,"SELECT id,remark,token,expire_date FROM orders_list WHERE userid='$owner' AND status=1 AND agent_bought=0 AND server_id=$sid ORDER BY id");
    echo "DELTA_PG_TRANSFER_AUDIT_READ_ONLY\nORDER_COUNT=".count($orders)."\n";
    if(!$orders)throw new RuntimeException('No matching source orders');
    $targetResults=pgAuditPanel($target,$orders);
    $sourceResults=pgAuditPanel($source,$orders);
    $good=0;$bad=0;$sourceBad=0;
    foreach($orders as $o){
        $id=(int)$o['id'];$a=$sourceResults[$id];$z=$targetResults[$id];
        if($z['verified'])$good++;else $bad++;
        if(!$a['verified'])$sourceBad++;
        if($z['verified']&&$a['verified'])continue;
        $name=preg_replace('/[^a-zA-Z0-9_.-]/','?',(string)$o['remark']);
        echo "\nORDER $id | REMARK $name | STORED_PG ".(deltaPgSubscriptionUserId($o['token']??null)??'LEGACY_OR_UNKNOWN')." | EXPIRE ".((int)$o['expire_date']>0?gmdate('c',(int)$o['expire_date']):'UNLIMITED')."\n";
        echo "MOTHER: ".pgAuditSummary($a)."\nDESTINATION: ".pgAuditSummary($z)."\n";
    }
    echo "\nDEST_VERIFIED=$good\nDEST_UNVERIFIED=$bad\nMOTHER_UNVERIFIED=$sourceBad\nNO CHANGES MADE\n";
}catch(Throwable $e){
    $msg=get_class($e)===RuntimeException::class?$e->getMessage():'Internal audit error ('.get_class($e).', line '.$e->getLine().')';
    fwrite(STDERR,"AUDIT_STOPPED: ".$msg."\nNO CHANGES MADE\n");exit(1);
}
