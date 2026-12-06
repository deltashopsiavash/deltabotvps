<?php
/**
 * Explicit incident recovery: recreate a missing paid PasarGuard subscription
 * with the original expiry and an operator-approved full-volume compensation.
 * Never changes or deletes the conflicting live account. No quota/balance
 * deductions or invoice/capacity changes. Dry-run is read-only.
 */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/baseInfo.php';
require_once dirname(__DIR__).'/delta_reseller_transfer.php';
if(!in_array($argc,[5,6],true)||!preg_match('/^[1-9]\d*$/D',$argv[1])||!preg_match('/^[1-9]\d*$/D',$argv[2])||!preg_match('/^[1-9]\d*$/D',$argv[3])||$argv[1]===$argv[2]||!in_array($argv[4],['--check','--apply'],true)||($argv[4]==='--apply'&&($argv[5]??'')!=='--approve-full-volume')||($argv[4]==='--check'&&$argc!==5)){
    fwrite(STDERR,"Usage: php scripts/repair-pg-renewal-conflict.php ORDER CONFLICT_ORDER PAID_RENEW_INVOICE --check\nOr: same IDs --apply --approve-full-volume\n");exit(2);
}
function pgRepairAssert($ok,string $reason): void {if(!$ok)throw new RuntimeException($reason);}
function pgRepairRequest(string $url,string $method,array $headers,array $tls,?array $payload=null): array {
    $ch=deltaMovePgCurl($url,$headers,$tls[0],$tls[1],microtime(true)+12);
    try{
        curl_setopt($ch,CURLOPT_CUSTOMREQUEST,$method);
        if($payload!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        $raw=curl_exec($ch);
        return ['http'=>(int)curl_getinfo($ch,CURLINFO_HTTP_CODE),'errno'=>curl_errno($ch),'json'=>json_decode((string)$raw,true)];
    }finally{curl_close($ch);}
}
function pgRepairRead(array $r): ?array {
    pgRepairAssert(!$r['errno'],'Panel network error; no further writes');
    if($r['http']===404&&is_array($r['json'])&&isset($r['json']['detail']))return null;
    pgRepairAssert($r['http']===200&&is_array($r['json']),'Panel read was not authoritative (HTTP '.$r['http'].')');
    return $r['json'];
}
function pgRepairLogin(array $p): array {
    $base=deltaMovePgIpBase($p);pgRepairAssert($base!==null,'Expected direct-IP PasarGuard panel');
    $tls=[true,2];
    foreach([$base,$base.'/dashboard'] as $root){
        $r=deltaPgEditTransport($root.'/api/admin/token',function($peer,$host)use($root,$p,&$tls){
            $tls=[$peer,$host];$ch=deltaMovePgCurl($root.'/api/admin/token',['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],$peer,$host,microtime(true)+12,['username'=>(string)$p['username'],'password'=>(string)$p['password']]);
            try{$raw=curl_exec($ch);return ['http'=>(int)curl_getinfo($ch,CURLINFO_HTTP_CODE),'errno'=>curl_errno($ch),'json'=>json_decode((string)$raw,true)];}finally{curl_close($ch);}
        });
        $t=$r['json']['access_token']??null;
        if(!$r['errno']&&$r['http']>=200&&$r['http']<300&&is_string($t)&&$t!==''&&!preg_match('/[\r\n]/',$t))return [$root,['Accept: application/json','Content-Type: application/json','Authorization: Bearer '.$t],$tls];
    }
    throw new RuntimeException('Panel login failed');
}
function pgRepairSubLink(array $panel,array $user,string $remark): string {
    $raw=deltaPgRemoteSubscription($user,$remark);pgRepairAssert(is_string($raw),'Replacement subscription URL missing');
    $parts=parse_url($raw);pgRepairAssert(is_array($parts)&&!empty($parts['path']),'Replacement subscription path missing');
    $base=trim((string)($panel['sub_base_url']??''));
    if($base===''||$base==='/empty')$base=(string)$panel['panel_url'];
    if(!preg_match('#^https?://#i',$base))$base='https://'.$base;
    $base=preg_replace('#/dashboard/?$#i','',rtrim($base,'/'));
    $bp=parse_url($base);pgRepairAssert(is_array($bp)&&!empty($bp['host'])&&!isset($bp['user'])&&!isset($bp['pass'])&&!isset($bp['query'])&&!isset($bp['fragment']),'Invalid subscription base');
    return $base.'/'.ltrim($parts['path'],'/').(isset($parts['query'])?'?'.$parts['query']:'');
}
function pgRepairBackup(string $path,array $data): void {
    pgRepairAssert(!is_link($path),'Unsafe backup path');
    if(file_exists($path)){
        pgRepairAssert(is_file($path)&&fileowner($path)===0&&(fileperms($path)&0777)===0600,'Unsafe existing backup');
        $saved=json_decode((string)file_get_contents($path),true);
        pgRepairAssert(is_array($saved)&&($saved['order']['id']??null)===$data['order']['id']&&($saved['order']['token']??null)===$data['order']['token']&&($saved['order']['remark']??null)===$data['order']['remark']&&($saved['invoice']['id']??null)===$data['invoice']['id'],'Existing backup belongs to a different snapshot');
        return;
    }
    $f=fopen($path,'x');pgRepairAssert($f!==false,'Cannot create private backup');
    try{
        pgRepairAssert(chmod($path,0600),'Cannot secure backup');
        $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        pgRepairAssert(fwrite($f,$json)===strlen($json)&&fflush($f),'Backup write failed');
    }finally{fclose($f);}
}
$apply=$argv[4]==='--apply';$id=(int)$argv[1];$otherId=(int)$argv[2];$invoiceId=(int)$argv[3];$db=null;$started=false;$guard=null;
try{
    if($apply){
        pgRepairAssert(function_exists('posix_geteuid')&&posix_geteuid()===0,'Apply must run as root');
        umask(0077);
        $lock=deltaMoveGuardPath();
        pgRepairAssert(is_file($lock)&&!is_link($lock)&&fileowner($lock)===0,'Prepare reseller migration guard first');
        $guard=fopen($lock,'r');
        pgRepairAssert(is_resource($guard),'Cannot open the reseller migration guard');
        $deadline=microtime(true)+20;
        $acquired=flock($guard,LOCK_EX|LOCK_NB);
        if(!$acquired){
            echo "DELTA_PG_REPAIR_WAITING_FOR_WORKERS\n";
            do{
                usleep(250000);
                $acquired=flock($guard,LOCK_EX|LOCK_NB);
            }while(!$acquired&&microtime(true)<$deadline);
        }
        pgRepairAssert($acquired,'Bot busy; retry during low traffic');
    }
    $db=new mysqli('localhost',$dbUserName,$dbPassword,$dbName);$db->set_charset('utf8mb4');
    if($apply){
        pgRepairAssert(deltaMoveEngine($db,$dbName,'orders_list')==='INNODB'&&deltaMoveEngine($db,$dbName,'pays')==='INNODB','Transactional tables required');
        pgRepairAssert($db->begin_transaction(),'Database transaction failed');$started=true;
    }
    $lockSql=$apply?' FOR UPDATE':'';
    $o=deltaMoveOne($db,"SELECT * FROM orders_list WHERE id=$id".$lockSql);
    $other=deltaMoveOne($db,"SELECT * FROM orders_list WHERE id=$otherId".$lockSql);
    $pay=deltaMoveOne($db,"SELECT * FROM pays WHERE id=$invoiceId".$lockSql);
    pgRepairAssert($o&&$other&&$pay,'Orders or renewal invoice missing');
    $sid=(int)$o['server_id'];$pid=(int)$o['fileid'];$expiry=(int)$o['expire_date'];$uid=(int)$o['userid'];
    pgRepairAssert($sid>0&&$pid>0&&$uid>0&&(int)$o['status']===1&&(int)$o['agent_bought']===0&&(int)$o['delete_after']>=0&&$expiry>time(),'Source order is not eligible or has expired');
    pgRepairAssert($sid===(int)$other['server_id']&&$o['remark']===$other['remark']&&(string)$o['userid']!==(string)$other['userid'],'Not a same-panel cross-customer remark conflict');
    pgRepairAssert((int)$pay['user_id']===$uid&&(string)$pay['type']==="PG_RENEW_FULL_{$id}_{$pid}"&&(string)$pay['state']==='paid_with_quota','Expected matching paid quota full-renewal invoice');
    $volume=(float)$pay['volume'];$days=(int)$pay['day'];
    pgRepairAssert($volume>0&&$days>0&&abs(((int)$pay['request_date']+$days*86400)-$expiry)<=120,'Paid invoice does not match preserved expiry');
    $oldPg=deltaPgSubscriptionUserId($o['token']??null);$otherPg=deltaPgSubscriptionUserId($other['token']??null);
    pgRepairAssert($oldPg!==null&&$otherPg!==null&&$oldPg!==$otherPg,'Two distinct stable panel IDs required');
    $panel=deltaMoveOne($db,"SELECT * FROM server_config WHERE id=$sid".$lockSql);
    $plan=deltaMoveOne($db,"SELECT * FROM server_plans WHERE id=$pid".$lockSql);
    pgRepairAssert($panel&&$plan&&(string)$panel['type']==='pasarguard'&&(string)$plan['type']==='pasarguard'&&(int)$plan['server_id']===$sid&&(string)($plan['protocol']??'')!=='npv_lock','Unsupported or locked plan');
    pgRepairAssert((float)$plan['volume']===$volume&&(int)$plan['days']===$days,'Current plan differs from paid renewal; manual review required');
    $pending=deltaMoveRows($db,"SELECT id,type,state,plan_id,description FROM pays WHERE user_id=$uid AND COALESCE(state,'') IN ('pending','notyet','have_sent','need_admin','send','processing_receipt','processing_quota','quota_review','processing','waiting')".$lockSql);
    foreach($pending as $p)pgRepairAssert(!deltaMoveInvoiceBlocks($p,[$o],true),'Related or uncertain invoice still pending #'.(int)$p['id']);
    [$root,$headers,$tls]=pgRepairLogin($panel);
    $get=function(string $path)use($root,$headers,$tls){return pgRepairRead(pgRepairRequest($root.$path,'GET',$headers,$tls));};
    $admin=$get('/api/admin');
    pgRepairAssert(is_array($admin)&&(($admin['role']['is_owner']??false)===true||($admin['is_owner']??false)===true||($admin['is_sudo']??false)===true),'Panel owner/super-admin required to prove old ID absence');
    $live=$get('/api/user/by-id/'.rawurlencode($otherPg));
    pgRepairAssert(is_array($live)&&(string)($live['id']??'')===$otherPg&&($live['username']??null)===$other['remark']&&deltaPgSameSubscription($other['token'],deltaPgRemoteSubscription($live,(string)$other['remark'])),'Conflicting live account identity not verified');
    pgRepairAssert($get('/api/user/by-id/'.rawurlencode($oldPg))===null,'Original panel account still exists; do not recreate');
    $current=$get('/api/user/by-username/'.rawurlencode((string)$o['remark']));
    pgRepairAssert(is_array($current)&&(string)($current['id']??'')===$otherPg,'Current remark does not point to verified other account');
    $newRemark='repair-'.$id.'-'.$oldPg;
    pgRepairAssert(strlen($newRemark)<=32,'Replacement username too long');
    $note='delta-recovery-order-'.$id.'-invoice-'.$invoiceId.'-old-'.$oldPg;
    $cfgRaw=trim((string)($plan['custom_sni']??''));
    $cfg=$cfgRaw===''||$cfgRaw==='/empty'?[]:json_decode($cfgRaw,true);
    pgRepairAssert(is_array($cfg),'Invalid plan configuration');
    $groups=array_map('intval',is_array($cfg['group_ids']??null)?$cfg['group_ids']:[]);
    if((int)($cfg['group_id']??0)>0)$groups[]=(int)$cfg['group_id'];
    $groups=array_values(array_unique(array_filter($groups,fn($x)=>$x>0)));
    if(!$groups){
        // Same policy as regular provisioning when the plan has no group IDs.
        $g=$get('/api/groups/simple?limit=1000&offset=0');
        pgRepairAssert(is_array($g),'Cannot verify default plan groups');
        $rows=array_is_list($g)?$g:($g['groups']??$g['items']??null);
        pgRepairAssert(is_array($rows)&&count($rows)>0&&count($rows)<1000&&(!isset($g['total'])||(int)$g['total']===count($rows)),'Incomplete default groups response');
        foreach($rows as $item){pgRepairAssert(is_array($item)&&(int)($item['id']??0)>0,'Invalid default group');$groups[]=(int)$item['id'];}
        $groups=array_values(array_unique($groups));
    }
    $proxy=is_array($cfg['proxy_settings']??null)?(object)$cfg['proxy_settings']:new stdClass();
    $bytes=(int)floor($volume*1073741824);
    pgRepairAssert($bytes>0,'Invalid compensation volume');
    $replacement=$get('/api/user/by-username/'.rawurlencode($newRemark));
    $q=$db->prepare("SELECT id FROM orders_list WHERE remark=? LIMIT 1");$q->bind_param('s',$newRemark);$q->execute();$used=$q->get_result()->fetch_assoc();$q->close();
    pgRepairAssert(!$used,'Replacement remark already attached to an order');
    echo "DELTA_PG_REPAIR_PLAN\nORDER $id | OLD PG ID $oldPg MISSING (OWNER CHECK)\nKEEP ORDER $otherId | PG ID $otherPg UNCHANGED\nREPLACEMENT $newRemark | VOLUME $volume GB | EXPIRE ".gmdate('c',$expiry)."\nNO ADDITIONAL QUOTA OR BALANCE CHARGE\n";
    if(!$apply){echo "CHECK ONLY; NO CHANGES MADE\n";exit;}
    $backup='/root/delta-pg-repair-'.$id.'-'.$invoiceId.'.json';
    pgRepairBackup($backup,['order'=>$o,'other_order'=>$other,'invoice'=>$pay,'new_remark'=>$newRemark]);
    if($replacement===null){
        // Exactly one create attempt; if the response is ambiguous, rerun check.
        // Never retry a potentially successful POST in the same execution.
        $created=pgRepairRequest($root.'/api/user','POST',$headers,$tls,['username'=>$newRemark,'status'=>'active','expire'=>gmdate('c',$expiry),'data_limit'=>$bytes,'data_limit_reset_strategy'=>'no_reset','group_ids'=>$groups,'proxy_settings'=>$proxy,'note'=>$note]);
        pgRepairAssert(!$created['errno']&&$created['http']>=200&&$created['http']<300,'Create outcome not confirmed; run --check before retrying (HTTP '.$created['http'].')');
        $replacement=$get('/api/user/by-username/'.rawurlencode($newRemark));
    }
    pgRepairAssert(is_array($replacement)&&($replacement['username']??null)===$newRemark&&($replacement['note']??null)===$note&&($replacement['status']??null)==='active'&&(int)($replacement['data_limit']??0)===$bytes,'Replacement account does not match recovery marker/volume/status');
    $rawExpiry=$replacement['expire']??null;$remoteExpiry=is_numeric($rawExpiry)?(int)$rawExpiry:strtotime((string)$rawExpiry);
    pgRepairAssert($remoteExpiry===$expiry,'Replacement expiry does not match paid renewal');
    $newPg=(string)($replacement['id']??'');
    pgRepairAssert(preg_match('/^[1-9]\d*$/D',$newPg)&&$newPg!==$oldPg&&$newPg!==$otherPg,'Replacement internal ID is invalid');
    $sub=pgRepairSubLink($panel,$replacement,$newRemark);
    pgRepairAssert(deltaPgSubscriptionUserId($sub)===$newPg,'Replacement token identity not verified');
    $link=json_encode([$sub],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $stmt=$db->prepare("UPDATE orders_list SET remark=?,token=?,link=?,notif=0,expired_warned_at=0,delete_after=0 WHERE id=? AND userid=? AND server_id=? AND remark=? AND token=? AND expire_date=? AND status=1");
    $stmt->bind_param('sssiiissi',$newRemark,$sub,$link,$id,$uid,$sid,$o['remark'],$o['token'],$expiry);
    pgRepairAssert($stmt->execute()&&$stmt->affected_rows===1,'Source changed; replacement preserved for manual recovery');$stmt->close();
    pgRepairAssert($db->commit(),'Commit failed; run --check before retry');$started=false;
    echo "DELTA_PG_REPAIR_OK\nORDER $id | NEW PG ID $newPg\nORDER $otherId UNCHANGED\nPRIVATE BACKUP $backup\n";
}catch(Throwable $e){
    if($started&&$db){
        try{$db->rollback();}catch(Throwable $rollbackError){
            fwrite(STDERR,"DELTA_PG_REPAIR_ROLLBACK_UNCONFIRMED\n");
        }
    }
    // Only print controlled error reasons, never DB exceptions or panel bodies.
    $msg=get_class($e)===RuntimeException::class?$e->getMessage():'Internal error ('.get_class($e).', line '.$e->getLine().'); inspect privately and run --check';
    fwrite(STDERR,"DELTA_PG_REPAIR_STOPPED: ".$msg."\nNo existing panel account was edited or deleted. A newly created replacement, if any, is preserved.\n");exit(1);
}finally{if(is_resource($guard)){flock($guard,LOCK_UN);fclose($guard);}}
