<?php
/** Root-only scoped PasarGuard access handoff. No broad grants, passwords
 * copied, or Telegram ownership changes. Check is read-only. Apply requires
 * explicit destination Telegram ID and panel administrator username. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(!in_array($argc,[6,9],true)||!in_array($argv[5],['--check','--apply'],true)){
    fwrite(STDERR,"Usage: php scripts/prepare-pg-reseller-access.php RESELLER SOURCE_OWNER COUNT SOURCE:TARGET --check\nOr: same arguments --apply MAIN_ADMIN PANEL_ADMIN --approve-panel-owner-change\n");exit(2);
}
foreach([1,2,3] as $i)if(!preg_match('/^[1-9]\d*$/D',$argv[$i]))exit(2);
if(!preg_match('/^([1-9]\d*):([1-9]\d*)$/D',$argv[4],$map))exit(2);
$apply=$argv[5]==='--apply';
if(($apply&&($argc!==9||!preg_match('/^[1-9]\d*$/D',$argv[6])||!preg_match('/^[A-Za-z0-9_.-]{1,64}$/D',$argv[7])||$argv[8]!=='--approve-panel-owner-change'))||(!$apply&&$argc!==6))exit(2);
require_once dirname(__DIR__).'/baseInfo.php';
require_once dirname(__DIR__).'/delta_reseller_transfer.php';
if(!function_exists('npvPlanIsLockedPasarguard')){
    function npvPlanIsLockedPasarguard($p){
        if(!is_array($p)||strtolower(trim((string)($p['type']??'')))!=='pasarguard')return false;
        return strtolower(trim((string)($p['protocol']??'')))==='npv_lock'||((float)($p['volume']??0)<=0&&preg_match('/نامحدود|unlimited/iu',(string)($p['title']??'')));
    }
}
function pgAccessAssert($condition,string $message): void {if(!$condition)throw new RuntimeException($message);}
function pgAccessLogin(array $p): array {
    $base=deltaMovePgIpBase($p);pgAccessAssert($base!==null,'Invalid PasarGuard panel');
    $tls=[true,2];$deadline=microtime(true)+25;
    foreach([$base,$base.'/dashboard'] as $root){
        $r=deltaPgEditTransport($root.'/api/admin/token',function($peer,$host)use($root,$p,&$tls,$deadline){
            $tls=[$peer,$host];
            $ch=deltaMovePgCurl($root.'/api/admin/token',['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],$peer,$host,$deadline,['username'=>(string)$p['username'],'password'=>(string)$p['password']]);
            try{$raw=curl_exec($ch);return ['http'=>(int)curl_getinfo($ch,CURLINFO_HTTP_CODE),'errno'=>curl_errno($ch),'json'=>json_decode((string)$raw,true)];}finally{curl_close($ch);}
        });
        $t=$r['json']['access_token']??null;
        if(!$r['errno']&&$r['http']>=200&&$r['http']<300&&is_string($t)&&$t!==''&&!preg_match('/[\r\n]/',$t))return [$root,['Accept: application/json','Content-Type: application/json','Authorization: Bearer '.$t],$tls];
        if(in_array($r['http'],[401,403,429],true))break;
    }
    throw new RuntimeException('Panel login failed #'.(int)$p['id']);
}
function pgAccessRequest(array $login,string $path,string $method='GET',?array $body=null): array {
    [$root,$headers,$tls]=$login;
    $ch=deltaMovePgCurl($root.$path,$headers,$tls[0],$tls[1],microtime(true)+12);
    try{
        curl_setopt($ch,CURLOPT_TIMEOUT_MS,12000);
        curl_setopt($ch,CURLOPT_CUSTOMREQUEST,$method);
        if($body!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        $raw=curl_exec($ch);return ['http'=>(int)curl_getinfo($ch,CURLINFO_HTTP_CODE),'errno'=>curl_errno($ch),'json'=>json_decode((string)$raw,true)];
    }finally{curl_close($ch);}
}
function pgAccessAdmin(array $login,array $panel): array {
    $r=pgAccessRequest($login,'/api/admin');$a=$r['json'];
    pgAccessAssert(!$r['errno']&&$r['http']===200&&is_array($a)&&($a['username']??null)===$panel['username']&&(int)($a['id']??0)>0,'Panel admin identity not verified #'.(int)$panel['id']);
    return $a;
}
function pgAccessOwnScope($value): bool {return is_array($value)&&($value['scope']??null)===1;}
function pgAccessUsers(array $login,array $orders): array {
    [$root,$headers,$tls]=$login;$out=[];
    foreach(array_chunk($orders,8) as $batch){
        $multi=curl_multi_init();$handles=[];$deadline=microtime(true)+12;
        try{
            foreach($batch as $o){
                $pg=deltaPgSubscriptionUserId($o['token']??null);
                pgAccessAssert($pg!==null,'Order #'.(int)$o['id'].' has no stable panel ID');
                $ch=deltaMovePgCurl($root.'/api/user/by-id/'.rawurlencode($pg),$headers,$tls[0],$tls[1],$deadline);
                $handles[]=[$ch,$o,$pg];
                pgAccessAssert(curl_multi_add_handle($multi,$ch)===CURLM_OK,'Panel read batch failed');
            }
            do{
                $rc=curl_multi_exec($multi,$running);
                pgAccessAssert($rc===CURLM_OK&&microtime(true)<$deadline,'Panel read batch timeout');
                if($running&&curl_multi_select($multi,0.2)===-1)usleep(10000);
            }while($running);
            foreach($handles as [$ch,$o,$pg]){
                $j=json_decode((string)curl_multi_getcontent($ch),true);
                pgAccessAssert(!curl_errno($ch)&&(int)curl_getinfo($ch,CURLINFO_HTTP_CODE)===200&&is_array($j)&&(string)($j['id']??'')===$pg&&deltaPgSameSubscription($o['token'],deltaPgRemoteSubscription($j,(string)$o['remark'])),'Source identity unverified for order #'.(int)$o['id']);
                pgAccessAssert(is_array($j['admin']??null)&&(int)($j['admin']['id']??0)>0&&is_string($j['admin']['username']??null),'Remote ownership unavailable for order #'.(int)$o['id']);
                pgAccessAssert(!isset($out[$pg]),'Duplicate panel identity in transfer');
                $out[$pg]=$j;
            }
        }finally{
            foreach($handles as [$ch,$o,$pg]){curl_multi_remove_handle($multi,$ch);curl_close($ch);}
            curl_multi_close($multi);
        }
    }
    return $out;
}
function pgAccessPrivateJournal(string $path,array $data): void {
    pgAccessAssert(!is_link($path)&&!file_exists($path),'Existing journal; inspect previous attempt before another write');
    $f=fopen($path,'x');pgAccessAssert(is_resource($f),'Could not create journal');
    try{
        pgAccessAssert(chmod($path,0600),'Could not secure journal');
        $j=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        pgAccessAssert(fwrite($f,$j)===strlen($j)&&fflush($f),'Journal write failed');
        if(function_exists('fsync'))pgAccessAssert(fsync($f),'Journal sync failed');
    }finally{fclose($f);}
}
$guard=null;$db=null;$started=false;$attempted=false;
try{
    pgAccessAssert(function_exists('posix_geteuid')&&posix_geteuid()===0,'Run as root');
    umask(0077);
    if($apply){
        $path=deltaMoveGuardPath();
        pgAccessAssert(is_file($path)&&!is_link($path)&&fileowner($path)===0,'Migration guard unavailable');
        $guard=fopen($path,'r');pgAccessAssert(is_resource($guard)&&flock($guard,LOCK_EX|LOCK_NB),'Bot busy: use maintenance wrapper');
    }
    $db=new mysqli('localhost',$dbUserName,$dbPassword,$dbName);$db->set_charset('utf8mb4');
    $rid=(int)$argv[1];$owner=(int)$argv[2];$count=(int)$argv[3];$sid=(int)$map[1];$tid=(int)$map[2];$choices=[$sid=>$tid];
    if($apply){pgAccessAssert($db->begin_transaction(),'Database transaction failed');$started=true;}
    $plan=deltaMoveBuildPlan($db,$dbName,$rid,$apply,$choices);
    pgAccessAssert((int)$plan['uid']===$owner&&(int)$plan['count']===$count&&array_map('intval',$plan['server_map'])===$choices,'Transfer plan changed; no panel changes');
    $main=(int)$plan['target_uid'];$child=$plan['child'];
    pgAccessAssert($main>0,'Main Telegram administrator not configured');
    $source=deltaMoveOne($db,"SELECT * FROM server_config WHERE id=$sid");
    $target=deltaMoveOne($db,"SELECT * FROM ".deltaMoveTable($child,'server_config')." WHERE id=$tid");
    pgAccessAssert($source&&$target&&deltaMovePgIpBase($source)!==null&&deltaMovePgIpBase($source)===deltaMovePgIpBase($target),'Physical panel mismatch');
    $sl=pgAccessLogin($source);$tl=pgAccessLogin($target);
    $sa=pgAccessAdmin($sl,$source);$ta=pgAccessAdmin($tl,$target);
    $sname=$sa['username'];$tname=$ta['username'];
    pgAccessAssert(preg_match('/^[A-Za-z0-9_.-]{1,64}$/D',$sname)&&preg_match('/^[A-Za-z0-9_.-]{1,64}$/D',$tname),'Unsupported panel administrator name');
    echo "DELTA_PG_ACCESS_PLAN\nSOURCE_OWNER=$owner\nMAIN_ADMIN=$main\nSOURCE_PANEL_ADMIN=$sname\nDEST_PANEL_ADMIN=$tname\nCOUNT=$count\n";
    if($apply)pgAccessAssert((int)$argv[6]===$main&&$argv[7]===$tname,'Explicit recipient or technical admin differs from plan');
    $orders=$plan['remote_checks'][$tid]['orders']??[];
    pgAccessAssert(count($orders)===$count,'Every order must require destination panel verification');
    $users=pgAccessUsers($sl,$orders);
    $toMove=[];$oldOwners=[];$traffic=0;$groups=[];
    foreach($users as $pg=>$u){
        $old=(int)$u['admin']['id'];$oldName=$u['admin']['username'];
        pgAccessAssert(($old===(int)$sa['id']&&$oldName===$sname)||($old===(int)$ta['id']&&$oldName===$tname),'Order belongs to another technical admin; no broad reassignment');
        if($old===(int)$ta['id'])continue;
        $toMove[]=(int)$pg;
        $oldOwners[(string)$pg]=['id'=>$old,'username'=>$oldName];
        pgAccessAssert(is_numeric($u['used_traffic']??null)&&(float)$u['used_traffic']>=0,'Remote traffic unavailable');
        $traffic+=(float)$u['used_traffic'];
        foreach(($u['group_ids']??[]) as $g)$groups[]=(int)$g;
    }
    echo "PANEL_USERS_ALREADY_OWNED=".(count($users)-count($toMove))."\nPANEL_USERS_NEED_HANDOFF=".count($toMove)."\n";
    if(!$toMove){
        deltaMovePgVerify($target,$orders,microtime(true)+120);
        echo "DEST_ACCESS_READY\nNO PANEL CHANGES NEEDED\n";
        if($started){$db->rollback();$started=false;}
        exit(0);
    }
    pgAccessAssert(($sa['role']['is_owner']??false)===true,'Source panel owner role required');
    pgAccessAssert(($ta['role']['is_owner']??false)!==true&&($ta['status']??null)==='active'&&empty($ta['is_disabled'])&&empty($ta['is_limited']),'Destination must be an active restricted admin');
    $perms=$ta['role']['permissions']['users']??[];
    foreach(['read','update','delete','reset_usage','revoke_sub'] as $action){
        pgAccessAssert(pgAccessOwnScope($perms[$action]??null),'Destination needs OWN permission for '.$action.'; role unchanged');
    }
    // Never broaden role scope. Existing global actions should be reviewed.
    foreach($perms as $action=>$value){
        if(in_array($action,['create'],true))continue;
        pgAccessAssert($value!==true&&(!is_array($value)||($value['scope']??null)!==2),'Destination has broad user permission: '.$action);
    }
    // Owner-specific subscription settings may change output. Stop rather
    // than silently change how an existing subscription is served.
    foreach(['sub_domain','sub_template','custom_variables'] as $field){
        pgAccessAssert(($sa[$field]??null)===($ta[$field]??null),'Panel admin subscription setting differs: '.$field);
    }
    $limits=$ta['role']['limits']??[];
    foreach(($ta['permission_overrides']??[]) as $k=>$v)if($v!==null)$limits[$k]=$v;
    $max=$limits['max_users']??null;
    if($max!==null)pgAccessAssert(is_numeric($ta['total_users']??null)&&(int)$ta['total_users']+count($toMove)<=(int)$max,'Destination admin user limit insufficient');
    $dataLimit=$ta['data_limit']??null;
    if($dataLimit!==null&&(float)$dataLimit>0)pgAccessAssert(is_numeric($ta['used_traffic']??null)&&(float)$ta['used_traffic']+$traffic<(float)$dataLimit,'Destination admin traffic limit insufficient');
    $access=$ta['role']['access']??[];
    if(is_array($access['allowed_group_ids']??null)){
        pgAccessAssert(count($groups)>0&&!array_diff(array_unique($groups),array_map('intval',$access['allowed_group_ids'])),'Destination group restriction incompatible or unverifiable');
    }
    // Other role constraints need operator review rather than silently
    // transferring accounts that cannot subsequently renew or be edited.
    foreach($limits as $k=>$v){
        if($k!=='max_users'&&$v!==null)throw new RuntimeException('Destination role limit requires review: '.$k);
    }
    pgAccessAssert(empty($access['require_template']),'Destination requires a template for user modifications; review first');
    echo "PANEL_ADMIN_COUNTERS_WILL_CHANGE\nTELEGRAM_MAIN_ADMIN=$main\nNO_GLOBAL_ACCESS_GRANT\n";
    if(!$apply){echo "CHECK_OK; NO CHANGES MADE\n";exit(0);}
    $journal='/root/delta-pg-access-'.$rid.'-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)).'.json';
    pgAccessPrivateJournal($journal,['reseller'=>$rid,'source_owner'=>$owner,'main_admin'=>$main,'source_panel'=>$sid,'target_panel'=>$tid,'source_admin'=>$sname,'target_admin'=>$tname,'original_owners'=>$oldOwners,'local_order_ids'=>array_map('intval',array_column($orders,'id')),'plan_hash'=>$plan['hash']]);
    echo "PRIVATE_JOURNAL=$journal\n";
    // The upstream bulk endpoint changes exactly the explicit IDs in one
    // panel transaction. No fallback to username, no retries after a write.
    $attempted=true;
    $r=pgAccessRequest($sl,'/api/users/bulk/set_owner','PUT',['ids'=>$toMove,'admin_username'=>$tname]);
    pgAccessAssert(!$r['errno']&&$r['http']>=200&&$r['http']<300,'Panel handoff response unconfirmed HTTP '.$r['http'].'; rerun --check before further action');
    deltaMovePgVerify($target,$orders,microtime(true)+120);
    $after=pgAccessUsers($tl,$orders);
    foreach($after as $pg=>$u){
        pgAccessAssert((int)$u['admin']['id']===(int)$ta['id']&&$u['admin']['username']===$tname,'Destination ownership not confirmed');
        $before=$users[$pg];
        foreach(['id','username','expire','data_limit','data_limit_reset_strategy','group_ids','proxy_settings','created_at'] as $k){
            pgAccessAssert(($before[$k]??null)===($u[$k]??null),'Panel field changed unexpectedly: '.$k.'; inspect journal');
        }
    }
    $db->rollback();$started=false; // local DB was only locked/read
    echo "DELTA_PG_ACCESS_READY\nVERIFIED=$count\nNO LOCAL ORDER OR QUOTA CHANGES\n";
}catch(Throwable $e){
    if($started&&$db){try{$db->rollback();}catch(Throwable $ignored){}}
    $msg=get_class($e)===RuntimeException::class||$e instanceof DeltaMoveBlocked?$e->getMessage():'Internal error ('.get_class($e).', line '.$e->getLine().')';
    fwrite(STDERR,"ACCESS_STOPPED: ".$msg."\n".($attempted?'Panel ownership may have changed; check journal and rerun --check.':'No panel write attempted.')."\nNo local order transfer performed.\n");exit(1);
}finally{if(is_resource($guard)){flock($guard,LOCK_UN);fclose($guard);}}
