<?php
/** Local ownership migration only; never edits a remote VPN account. */
class DeltaMoveBlocked extends RuntimeException {}
class DeltaMoveChoice extends DeltaMoveBlocked {
    public function __construct(public int $source, public array $targets){
        parent::__construct('پنل مقصد را انتخاب کنید.');
    }
}
require_once __DIR__.'/delta_pg_edit_login.php';
// A shared host-wide lock for normal bot and cron requests. The transfer
// briefly upgrades to exclusive after preview, so remote panel operations
// in another config.php request cannot race with a move.
function deltaMoveGuardPath(): string {return '/var/lib/delta-reseller-transfer/operation.lock';}
function deltaMoveGuardEnter(): void {
    if(is_resource($GLOBALS['deltaMoveGuard']??null))return;
    $path=deltaMoveGuardPath();
    if(!file_exists($path)&&!is_link($path))return; // optional until operator prepares migration
    if(is_link($path)||!is_file($path))throw new RuntimeException('invalid transfer guard');
    $f=fopen($path,'r');
    if(!$f||!flock($f,LOCK_SH))throw new RuntimeException('transfer guard unavailable');
    $GLOBALS['deltaMoveGuard']=$f;
}
function deltaMoveExclusive(callable $fn){
    $f=$GLOBALS['deltaMoveGuard']??null;
    if(!is_resource($f))throw new DeltaMoveBlocked('قفل هماهنگی ربات آماده نیست. ابزار آماده‌سازی انتقال را اجرا کنید.');
    if(!flock($f,LOCK_EX|LOCK_NB)){
        flock($f,LOCK_SH);
        throw new DeltaMoveBlocked('ربات یا کار زمان‌بندی‌شده در حال پردازش است. دوباره در زمان کم‌ترافیک تلاش کنید.');
    }
    try{return $fn();}
    finally{flock($f,LOCK_SH);}
}
function deltaMoveIdent($s): string {
    if(!is_string($s)||!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$s))throw new DeltaMoveBlocked('شناسه دیتابیس معتبر نیست.');
    return chr(96).$s.chr(96);
}
function deltaMoveTable($db,$table): string {return deltaMoveIdent($db).'.'.deltaMoveIdent($table);}
function deltaMoveQuery($conn,$sql){
    $r=$conn->query($sql);
    if($r===false)throw new RuntimeException('database operation failed');
    return $r;
}
function deltaMoveRows($conn,$sql): array {return deltaMoveQuery($conn,$sql)->fetch_all(MYSQLI_ASSOC);}
function deltaMoveOne($conn,$sql): ?array {return deltaMoveQuery($conn,$sql)->fetch_assoc()?:null;}
function deltaMoveEngine($conn,$db,$table): string {
    deltaMoveIdent($db);deltaMoveIdent($table);
    $r=deltaMoveOne($conn,"SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA='".$db."' AND TABLE_NAME='".$table."'");
    return strtoupper((string)($r['ENGINE']??''));
}
function deltaMoveRequiredTables(): array {return ['orders_list','users','server_config','server_info','server_plans','pays'];}
function deltaMoveColumns($conn,$db,$table): array {
    return array_column(deltaMoveRows($conn,"SHOW COLUMNS FROM ".deltaMoveTable($db,$table)),'Field');
}
function deltaMoveHistorySchema($conn,$mother): void {
    $table=deltaMoveTable($mother,'delta_reseller_moved_orders');
    deltaMoveQuery($conn,"CREATE TABLE IF NOT EXISTS $table (
      source_order_id INT NOT NULL PRIMARY KEY, user_id BIGINT NOT NULL,
      target_reseller_id INT NOT NULL, target_order_id INT NOT NULL,
      source_plan_id INT NOT NULL, amount INT NOT NULL,
      quota_volume DECIMAL(20,6) NOT NULL, purchase_date VARCHAR(50) NOT NULL,
      moved_at BIGINT NOT NULL, actor BIGINT NOT NULL, KEY owner_history(user_id),
      UNIQUE KEY target_order(target_reseller_id,target_order_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function deltaMoveHistorySummary($uid): array {
    global $connection,$isChildBot,$mainDbName;
    $empty=['count'=>0,'amount'=>0,'volume'=>0,'last_plan'=>0];
    if(!empty($isChildBot)||!$connection||!is_string($mainDbName??null))return $empty;
    static $available=[];
    $db=$mainDbName;
    if(!array_key_exists($db,$available))$available[$db]=deltaMoveEngine($connection,$db,'delta_reseller_moved_orders')!=='';
    if(!$available[$db])return $empty;
    $uid=(int)$uid;$t=deltaMoveTable($db,'delta_reseller_moved_orders');
    $r=deltaMoveOne($connection,"SELECT COUNT(*) AS count,COALESCE(SUM(amount),0) AS amount,COALESCE(SUM(quota_volume),0) AS volume FROM $t WHERE user_id=$uid");
    $last=deltaMoveOne($connection,"SELECT source_plan_id FROM $t WHERE user_id=$uid ORDER BY source_order_id DESC LIMIT 1");
    return ['count'=>(int)$r['count'],'amount'=>(int)$r['amount'],'volume'=>(float)$r['volume'],'last_plan'=>(int)($last['source_plan_id']??0)];
}
function deltaMoveSameFields(array $a,array $b,array $ignore): bool {
    foreach($a as $k=>$v){
        if(in_array($k,$ignore,true))continue;
        if(!array_key_exists($k,$b)||($v===null)!==($b[$k]===null)||(string)$v!==(string)$b[$k])return false;
    }
    foreach($b as $k=>$v)if(!in_array($k,$ignore,true)&&!array_key_exists($k,$a))return false;
    return true;
}
function deltaMoveMatch(array $source,array $targets,array $ignore): ?array {
    $matches=[];
    foreach($targets as $target){
        if(deltaMoveSameFields($source,$target,$ignore)){
            if((int)$source['id']===(int)$target['id'])return $target;
            $matches[]=$target;
        }
    }
    return count($matches)===1?$matches[0]:null;
}
// An IP endpoint is a physical PasarGuard panel, not an admin account.
function deltaMovePgIpBase(array $panel): ?string {
    if(strtolower((string)($panel['type']??''))!=='pasarguard')return null;
    $base=deltaPgEditBase((string)($panel['panel_url']??''));
    if($base===null)return null;
    $p=parse_url($base);
    $ip=trim((string)($p['host']??''),'[]');
    return filter_var($ip,FILTER_VALIDATE_IP)?$base:null;
}
function deltaMovePanelCandidates(array $src,array $targets): array {
    $base=deltaMovePgIpBase($src);
    if($base===null){
        $dst=deltaMoveMatch($src,$targets,['id']);
        return $dst?[$dst]:[];
    }
    $out=[];
    foreach($targets as $t){
        if(deltaMovePgIpBase($t)!==$base)continue;
        if(deltaMoveSameFields($src,$t,['id','panel_url','username','password','sub_base_url']))$out[]=$t;
    }
    return $out;
}
function deltaMoveSelectPanel(array $src,array $targets,array $choices): array {
    $sid=(int)$src['id'];$matches=deltaMovePanelCandidates($src,$targets);
    if(!$matches)throw new DeltaMoveBlocked('سرور مادر #'.$sid.' معادل فعال و سازگار در نمایندگی ندارد.');
    if(isset($choices[$sid])){
        foreach($matches as $t)if((int)$t['id']===(int)$choices[$sid])return $t;
        throw new DeltaMoveBlocked('پنل انتخاب‌شده برای سرور #'.$sid.' دیگر معتبر نیست؛ دوباره شروع کنید.');
    }
    if(count($matches)>1)throw new DeltaMoveChoice($sid,array_map('intval',array_column($matches,'id')));
    return $matches[0];
}
// PasarGuard group assignment is used for new sales, not for modifying the
// existing account during migration. Preserve all other custom settings.
function deltaMovePgPlanConfig($raw): ?array {
    if($raw===null||trim((string)$raw)===''||trim((string)$raw)==='/empty')return [];
    $v=json_decode((string)$raw,true);
    if(!is_array($v)||($v&&array_is_list($v)))return null;
    unset($v['group_id'],$v['group_ids']);ksort($v);
    return $v;
}
function deltaMovePlanMatch(array $src,array $targets): ?array {
    $ignore=['id','catid','fileid','title','price','descr','pic','active','step','date','secret_code','show_full_renew','acount'];
    $exact=deltaMoveMatch($src,$targets,$ignore);
    if($exact||strtolower((string)($src['type']??''))!=='pasarguard')return $exact;
    $cfg=deltaMovePgPlanConfig($src['custom_sni']??null);
    if($cfg===null)return null;
    $matches=[];
    foreach($targets as $t){
        $tc=deltaMovePgPlanConfig($t['custom_sni']??null);
        if($tc===null||$tc!==$cfg)continue;
        if(deltaMoveSameFields($src,$t,array_merge($ignore,['custom_sni'])))$matches[]=$t;
    }
    return count($matches)===1?$matches[0]:null;
}
// Track generated names within a request as well as persisted orders.
// Never expand the configured five-digit suffix to resolve a collision.
function &deltaServiceRemarkRegistry(): array {
    static $generated=[];
    return $generated;
}
function deltaServiceRemark($prefix,$userId=null,?callable $isTaken=null,?callable $draw=null): string {
    global $connection;
    $owner=$userId===null?'':'-'.(string)$userId;
    $owner=substr($owner,0,14);
    $prefix=substr((string)$prefix,0,max(1,26-strlen($owner)));
    $generated=&deltaServiceRemarkRegistry();
    $draw=$draw??fn()=>random_int(10000,99999);
    for($attempt=0;$attempt<64;$attempt++){
        $suffix=(string)$draw();
        if(!preg_match('/^[1-9][0-9]{4}$/D',$suffix))throw new RuntimeException('Invalid five-digit remark candidate');
        $candidate=$prefix.$owner.'-'.$suffix;
        $key=strtolower($candidate);
        if(isset($generated[$key]))continue;
        if($isTaken!==null){
            if($isTaken($candidate))continue;
        }elseif($connection instanceof mysqli){
            $stmt=$connection->prepare("SELECT id FROM orders_list WHERE remark=? LIMIT 1");
            if(!$stmt)throw new RuntimeException('remark lookup unavailable');
            try{
                $stmt->bind_param('s',$candidate);
                if(!$stmt->execute())throw new RuntimeException('remark lookup failed');
                if($stmt->get_result()->fetch_assoc())continue;
            }finally{$stmt->close();}
        }
        $generated[$key]=[$prefix,$userId];
        return $candidate;
    }
    throw new RuntimeException('unique five-digit remark generation exhausted');
}
// Only a name generated by this request may be automatically replaced.
// Explicit customer/admin names remain explicit; they are not silently
// renamed on a duplicate response. The original prefix and mode are kept.
function deltaServiceRemarkRetry(string $remark): ?string {
    $generated=&deltaServiceRemarkRegistry();
    $ctx=$generated[strtolower($remark)]??null;
    return $ctx===null?null:deltaServiceRemark($ctx[0],$ctx[1]);
}
// Retry only a definitive duplicate response, never a transport or unknown
// provisioning error (which could already have created a remote user).
function deltaServiceCreateWithRemarkRetry(callable $create,string &$remark) {
    for($attempt=0;$attempt<12;$attempt++){
        $response=$create($remark);
        if(!is_object($response)||!empty($response->success)||($response->msg??'')!=='User already exists'||$attempt===11)return $response;
        $next=deltaServiceRemarkRetry($remark);
        if($next===null)return $response;
        $remark=$next;
    }
}
// Compare the subscription resource, not its public hostname. A generic
// path or a missing credential is never proof of account ownership.
function deltaPgSubscriptionKey($value): ?string {
    if(!is_string($value)||trim($value)==='')return null;
    $p=parse_url(trim($value));
    if(!is_array($p)||isset($p['fragment'])||isset($p['user'])||isset($p['pass']))return null;
    if(isset($p['scheme'])&&!in_array(strtolower($p['scheme']),['http','https'],true))return null;
    $path=$p['path']??'';$query=$p['query']??'';
    if($path===''||$path[0]!=='/')return null;
    if(strlen(basename(rtrim($path,'/')))<12&&strlen($query)<20)return null;
    return $path.($query!==''?'?'.$query:'');
}
// Read stable v2/v3 user IDs from trusted local DB records and authenticated
// admin API responses. This parses metadata only; it is NOT token signature
// verification and must never be used to authenticate an incoming request.
function deltaPgSubscriptionUserId($value): ?string {
    $key=deltaPgSubscriptionKey($value);
    if($key===null)return null;
    $path=parse_url($key,PHP_URL_PATH);
    if(!is_string($path))return null;
    $token=basename(rtrim($path,'/'));
    if(preg_match('/^([A-Za-z0-9_-]+)\.[A-Za-z0-9_-]{43}$/D',$token,$m)){
        $payload=$m[1];
    }elseif(preg_match('/^[A-Za-z0-9_-]{15,}$/D',$token)){
        $payload=substr($token,0,-10);
    }else return null;
    $decoded=base64_decode(strtr($payload,'-_','+/'),true);
    if($decoded===false||!preg_match('/^v[23],([1-9][0-9]{0,18}),([1-9][0-9]{0,11})$/D',$decoded,$m))return null;
    return $m[1];
}
function deltaPgSameSubscription($stored,$remote): bool {
    $a=deltaPgSubscriptionKey($stored);$b=deltaPgSubscriptionKey($remote);
    if($a===null||$b===null)return false;
    $aid=deltaPgSubscriptionUserId($stored);$bid=deltaPgSubscriptionUserId($remote);
    if($aid!==null||$bid!==null)return $aid!==null&&$bid!==null&&hash_equals($aid,$bid);
    // Username-only legacy tokens may be reused by a different account.
    // Do not infer identity by decoded username or issuance time.
    return hash_equals($a,$b);
}
function deltaPgRemoteSubscription($value,string $remark,int $depth=0): ?string {
    if($depth>6||(!is_array($value)&&!is_object($value)))return null;
    $value=(array)$value;
    if(isset($value['username'])){
        if($value['username']!==$remark)return null;
        $keys=[];
        foreach(['subscription_url','sub_link','subscription','subscription_url_path'] as $k){
            if(isset($value[$k])&&deltaPgSubscriptionKey($value[$k])!==null)$keys[]=$value[$k];
        }
        if(!$keys)return null;
        $remoteId=$value['id']??$value['user_id']??null;
        foreach($keys as $key){
            $tokenId=deltaPgSubscriptionUserId($key);
            if($tokenId!==null&&$remoteId!==null&&(!is_int($remoteId)&&!is_string($remoteId)||!hash_equals($tokenId,(string)$remoteId)))return null;
            if(!deltaPgSameSubscription($keys[0],$key))return null;
        }
        return $keys[0];
    }
    $found=[];
    $children=array_is_list($value)?$value:array_intersect_key($value,array_flip(['items','results','data','user','item','result','obj','users']));
    foreach($children as $child){
        $r=deltaPgRemoteSubscription($child,$remark,$depth+1);
        if($r!==null)$found[]=$r;
    }
    if(!$found)return null;
    foreach($found as $r)if(!deltaPgSameSubscription($found[0],$r))return null;
    return $found[0];
}
// Mutation lookup must resolve the stored immutable ID, not the first row
// matching a potentially reused username. Only return a single verified row.
function deltaPgMutationUserFromResponse($response,string $remark,string $storedToken): ?object {
    $id=deltaPgSubscriptionUserId($storedToken);
    if(deltaPgSubscriptionKey($storedToken)===null)return null;
    $matches=[];
    $walk=function($value,int $depth=0)use(&$walk,&$matches,$id,$remark){
        if($depth>6||(!is_array($value)&&!is_object($value)))return;
        $row=(array)$value;
        if(array_key_exists('username',$row)){
            $remoteId=$row['id']??$row['user_id']??null;
            if((is_int($remoteId)||is_string($remoteId))&&preg_match('/^[1-9][0-9]{0,18}$/D',(string)$remoteId)&&
               ($id!==null?hash_equals($id,(string)$remoteId):$row['username']===$remark))$matches[]=$row;
            return;
        }
        $children=array_is_list($row)?$row:array_intersect_key($row,array_flip(['items','results','data','user','item','result','obj','users']));
        foreach($children as $child)$walk($child,$depth+1);
    };
    $walk($response);
    if(count($matches)!==1)return null;
    $row=$matches[0];
    if(($row['username']??null)!==$remark)return null;
    // Legacy opaque subscriptions are accepted ONLY with an exact stored
    // credential match and a unique authenticated result containing a numeric ID.
    // Modern tokens continue to require the same immutable user ID.
    $remote=deltaPgRemoteSubscription($row,$remark);
    if(!deltaPgSameSubscription($storedToken,$remote))return null;
    return (object)$row;
}
// A shared physical panel has a single username namespace even when
// orders are recorded in different reseller databases. Include historical
// orders in every still-present registered database, not just this bot.
function deltaPgRemarkDatabases($conn): array {
    global $mainDbName;
    $current=(string)(deltaMoveOne($conn,'SELECT DATABASE() AS db')['db']??'');
    deltaMoveIdent($current);
    static $cache=[];
    $mother=is_string($mainDbName??null)?$mainDbName:$current;
    deltaMoveIdent($mother);
    $key=$mother.'|'.$current;
    if(isset($cache[$key]))return $cache[$key];
    $dbs=[$current=>true];
    if(deltaMoveEngine($conn,$mother,'reseller_bots')!==''){
        $dbs[$mother]=true;
        $registry=deltaMoveTable($mother,'reseller_bots');
        $rows=deltaMoveRows($conn,"SELECT DISTINCT db_name FROM $registry WHERE db_name IS NOT NULL AND db_name<>''");
        // Discover existing registered schemas, including retired bots with
        // retained history. Dropped databases cannot hold local reservations.
        $schemas=array_fill_keys(array_column(deltaMoveRows($conn,"SELECT SCHEMA_NAME FROM information_schema.SCHEMATA"),'SCHEMA_NAME'),true);
        foreach($rows as $row){
            $db=(string)$row['db_name'];deltaMoveIdent($db);
            if(isset($schemas[$db])&&deltaMoveEngine($conn,$db,'orders_list')!==''&&deltaMoveEngine($conn,$db,'server_config')!=='')$dbs[$db]=true;
        }
    }
    return $cache[$key]=array_keys($dbs);
}
function deltaPgRemarkExistsLocal($conn,array $panel,string $remark): bool {
    $base=deltaMovePgIpBase($panel);
    foreach(deltaPgRemarkDatabases($conn) as $db){
        $orders=deltaMoveTable($db,'orders_list');$servers=deltaMoveTable($db,'server_config');
        $stmt=$conn->prepare("SELECT DISTINCT s.type,s.panel_url FROM $orders o LEFT JOIN $servers s ON s.id=o.server_id WHERE o.remark=?");
        if(!$stmt)throw new RuntimeException('remark lookup unavailable');
        try{
            $stmt->bind_param('s',$remark);
            if(!$stmt->execute())throw new RuntimeException('remark lookup failed');
            $rows=$stmt->get_result();
            while($row=$rows->fetch_assoc()){
                // A missing historical server mapping is ambiguous, so
                // conservatively reserve its old name rather than reuse it.
                if($row['type']===null)return true;
                if(strtolower((string)$row['type'])!=='pasarguard')continue;
                $other=deltaMovePgIpBase($row);
                if($base!==null&&$other!==null&&$base===$other)return true;
                if(rtrim(strtolower(trim((string)$row['panel_url'])),'/')===rtrim(strtolower(trim((string)$panel['panel_url'])),'/'))return true;
            }
        }finally{$stmt->close();}
    }
    return false;
}

function deltaMovePgResponseHasUser($json,string $remark): bool {
    if(!is_array($json))return false;
    if(isset($json['username']))return is_string($json['username'])&&$json['username']===$remark;
    foreach(['items','results'] as $k)if(isset($json[$k])&&is_array($json[$k]))return deltaMovePgResponseHasUser($json[$k],$remark);
    if(array_is_list($json))foreach($json as $row)if(is_array($row)&&($row['username']??null)===$remark)return true;
    return false;
}
function deltaMovePgCurl(string $url,array $headers,bool $peer,int $host,float $deadline,?array $post=null) {
    $ms=(int)min(5000,max(0,($deadline-microtime(true))*1000));
    if($ms<100)throw new DeltaMoveBlocked('مهلت بررسی دسترسی پنل تمام شد؛ دوباره تلاش کنید.');
    $ch=curl_init($url);
    $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT_MS=>min(2000,$ms),CURLOPT_TIMEOUT_MS=>$ms,
        CURLOPT_SSL_VERIFYPEER=>$peer,CURLOPT_SSL_VERIFYHOST=>$host,
        CURLOPT_HTTPHEADER=>$headers];
    if($post!==null){$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=http_build_query($post);}
    if(!curl_setopt_array($ch,$opts)){curl_close($ch);throw new DeltaMoveBlocked('آماده‌سازی اتصال پنل انجام نشد.');}
    return $ch;
}
// An incomplete response only verifies the exact rows present. Unexpected
// or duplicate IDs indicate an unsupported filter or inconsistent response.
function deltaMovePgBulkMatches($json,array $group): ?array {
    $rows=is_array($json)?($json['users']??null):null;
    if(!is_array($rows)||!array_is_list($rows)||count($rows)>count($group))return null;
    $seen=[];$verified=[];
    foreach($rows as $user){
        if(!is_array($user)||(!is_int($user['id']??null)&&!is_string($user['id']??null)))return null;
        $id=(string)$user['id'];
        if(!isset($group[$id])||isset($seen[$id]))return null;
        $seen[$id]=true;$o=$group[$id];$remark=(string)$o['remark'];
        $remote=deltaPgRemoteSubscription($user,$remark);
        if(deltaPgSameSubscription($o['token']??null,$remote))$verified[(int)$o['id']]=true;
    }
    return $verified;
}
// Use the existing direct-IP TLS compatibility policy, without redirects.
// A successful GET proves read access only; no PUT/reset/delete is sent.
function deltaMovePgVerify(array $panel,array $orders,float $deadline): bool {
    $base=deltaMovePgIpBase($panel);
    $pid=(int)$panel['id'];
    if($base===null)return false;
    $token='';$tls=[true,2];$last=[0,0];
    foreach([$base,$base.'/dashboard'] as $api){
        $r=deltaPgEditTransport($api.'/api/admin/token',function(bool $peer,int $host)use($api,$panel,$deadline,&$tls){
            $ch=deltaMovePgCurl($api.'/api/admin/token',['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],$peer,$host,$deadline,['username'=>(string)($panel['username']??''),'password'=>(string)($panel['password']??'')]);
            $raw=curl_exec($ch);$errno=curl_errno($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
            $tls=[$peer,$host];return ['errno'=>$errno,'http'=>$http,'json'=>json_decode((string)$raw,true)];
        });
        $last=[(int)$r['http'],(int)$r['errno']];
        if(!$last[1]&&$last[0]>=200&&$last[0]<300&&is_string($r['json']['access_token']??null)&&$r['json']['access_token']!==''){
            $token=$r['json']['access_token'];break;
        }
        if(in_array($last[0],[401,403,429],true))break;
    }
    if($token===''||preg_match('/[\r\n]/',$token))throw new DeltaMoveBlocked('ورود پنل مقصد #'.$pid.' ناموفق است (HTTP '.$last[0].' / cURL '.$last[1].').');
    // Modern PasarGuard can resolve multiple immutable user IDs in one read.
    // Always validate each returned username and subscription credential; a
    // partial/unsupported bulk response cannot authorize an unchecked order.
    $headers=['Accept: application/json','Authorization: Bearer '.$token];
    $pending=$orders;
    $byId=[];foreach($orders as $o){
        $id=deltaPgSubscriptionUserId($o['token']??null);
        if($id!==null)$byId[$id]=$o;
    }
    $verified=[];
    foreach(array_chunk($byId,25,true) as $group){
        $query='limit='.count($group).'&offset=0&load_sub=true';
        foreach(array_keys($group) as $id)$query.='&ids='.rawurlencode((string)$id);
        $ch=deltaMovePgCurl($api.'/api/users?'.$query,$headers,$tls[0],$tls[1],$deadline);
        try{
            $raw=curl_exec($ch);$errno=curl_errno($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
        }finally{curl_close($ch);}
        if(in_array($http,[401,429],true))throw new DeltaMoveBlocked('پنل #'.$pid.' دسترسی بررسی گروهی را رد کرد (HTTP '.$http.').');
        if($errno||$http!==200)break;
        $matches=deltaMovePgBulkMatches(json_decode((string)$raw,true),$group);
        if($matches===null)break;
        $verified+=$matches;
    }
    $pending=array_values(array_filter($orders,fn($o)=>!isset($verified[(int)$o['id']])));
    if(!$pending)return true;
    // On modern panels a direct ID lookup avoids probing six username routes.
    // Legacy orders without a numeric ID still use the guarded name lookups.
    $routes=['/api/user/by-id/','/api/user/by-username/','/api/user/','/api/users/by-username/','/api/users/','/api/user?username=','/api/users?username='];
    $apis=array_values(array_unique([$api,$base,$base.'/dashboard']));
    $tokenMismatch=[];
    foreach($apis as $root)foreach($routes as $route){
        if(!$pending)return true;
        $next=[];
        foreach(array_chunk($pending,12) as $batch){
            $multi=curl_multi_init();$handles=[];
            try{
                foreach($batch as $o){
                    $lookup=(string)$o['remark'];
                    if($route==='/api/user/by-id/'){
                        $lookup=deltaPgSubscriptionUserId($o['token']??null);
                        if($lookup===null){$next[]=$o;continue;}
                    }
                    $ch=deltaMovePgCurl($root.$route.rawurlencode($lookup),$headers,$tls[0],$tls[1],$deadline);
                    $handles[]=[$ch,$o];
                    if(curl_multi_add_handle($multi,$ch)!==CURLM_OK)throw new DeltaMoveBlocked('بررسی همزمان پنل انجام نشد.');
                }
                do{
                    $rc=curl_multi_exec($multi,$running);
                    if($rc!==CURLM_OK)throw new DeltaMoveBlocked('بررسی همزمان پنل انجام نشد.');
                    if($running){
                        if(microtime(true)>=$deadline)throw new DeltaMoveBlocked('مهلت بررسی دسترسی پنل تمام شد؛ دوباره تلاش کنید.');
                        if(curl_multi_select($multi,0.2)===-1)usleep(10000);
                    }
                }while($running);
                foreach($handles as [$ch,$o]){
                    $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
                    $raw=curl_multi_getcontent($ch);
                    if(curl_errno($ch)||in_array($http,[401,403,429],true)||$http>=500)
                        throw new DeltaMoveBlocked('دسترسی پنل #'.$pid.' به اشتراک #'.$o['id'].' تأیید نشد (HTTP '.$http.' / cURL '.curl_errno($ch).').');
                    $json=json_decode((string)$raw,true);
                    $remark=(string)$o['remark'];
                    $remote=$http===200?deltaPgRemoteSubscription($json,$remark):null;
                    if($route==='/api/user/by-id/'&&$http===200&&is_array($json)&&isset($json['id'])&&(string)$json['id']===deltaPgSubscriptionUserId($o['token']??null)&&$remote!==null&&!deltaPgSameSubscription($o['token']??null,$remote)){
                        throw new DeltaMoveBlocked('پنل #'.$pid.' | سفارش #'.$o['id'].' | هویت توکن با شناسه پنل متفاوت است؛ هیچ اشتراکی منتقل نشد.');
                    }
                    if(!deltaPgSameSubscription($o['token']??null,$remote)){
                        if($remote!==null&&deltaPgSubscriptionKey($o['token']??null)!==null)$tokenMismatch[(int)$o['id']]=true;
                        $next[]=$o;continue;
                    }
                    unset($tokenMismatch[(int)$o['id']]);
                }
            }finally{
                foreach($handles as [$ch,$o]){curl_multi_remove_handle($multi,$ch);curl_close($ch);}
                curl_multi_close($multi);
            }
        }
        $pending=$next;
    }
    if($pending){
        $id=(int)$pending[0]['id'];
        $reason=isset($tokenMismatch[$id])?'توکن اشتراک با پنل متفاوت است':'هویت اشتراک با توکن پنل تأیید نشد';
        throw new DeltaMoveBlocked('پنل #'.$pid.' | سفارش #'.$id.' | '.$reason.'؛ هیچ اشتراکی منتقل نشد.');
    }
    return true;
}
function deltaMoveVerifyRemote(array $checks,?callable $verify=null): void {
    $verify=$verify??'deltaMovePgVerify';
    // Webhook requests retain a short bound. Root maintenance CLI may
    // perform large transfers with a longer, still finite read deadline.
    $deadline=microtime(true)+(PHP_SAPI==='cli'?120:20);
    foreach($checks as $check){
        if(!$verify($check['panel'],$check['orders'],$deadline))throw new DeltaMoveBlocked('دسترسی پنل مقصد #'.$check['panel']['id'].' تأیید نشد.');
    }
}
function deltaMoveCost(array $plan): float {
    $v=(float)($plan['volume']??0);$q=(float)($plan['quota_charge_volume']??0);
    return $v<=0?30.0:($q>0?$q:$v);
}
function deltaMoveUserCost(array $plan): float {
    $q=(float)($plan['quota_charge_volume']??0);return max(0,$q>0?$q:(float)($plan['volume']??0));
}
function deltaMoveIdentity(array $o, array $panels=[]): array {
    $sid=(int)$o['server_id'];$panel=$panels[$sid]??('unknown:'.$sid);$keys=[];
    foreach(['remark','uuid','token'] as $k){
        $v=trim((string)($o[$k]??''));
        if($v!==''&&$v!=='0')$keys[]=$panel.':'.$k.':'.hash('sha256',$k==='remark'?mb_strtolower($v,'UTF-8'):$v);
    }
    if(str_starts_with($panel,hash('sha256','pasarguard').'|')){
        $pgid=deltaPgSubscriptionUserId($o['token']??null);
        if($pgid!==null)$keys[]=$panel.':pgid:'.hash('sha256',$pgid);
    }
    return $keys;
}
// An open invoice must block a transfer only if it can act on one of the
// moving services, or if its purpose/provisioning outcome is uncertain.
// No invoice is cancelled, modified, paid, or moved by this check.
function deltaMoveInvoiceBlocks(array $pay,array $orders,bool $isMother): bool {
    $type=(string)($pay['type']??'');
    $state=(string)($pay['state']??'');
    if(in_array($state,['processing','processing_receipt','processing_quota','quota_review'],true))return true;
    if(in_array($type,['BUY_SUB','INCREASE_WALLET','DELTA_APP_BUY'],true))return false;
    $oid=0;
    if($type==='RENEW_ACCOUNT'){
        $oid=(int)($pay['plan_id']??0);
    }elseif(preg_match('/^(?:INCREASE_(?:DAY|VOLUME)|PG_RENEW_(?:FULL|VOLUME|DAY))_(\d+)_\d+$/D',$type,$m)){
        $oid=(int)$m[1];
    }elseif($type==='RENEW_SCONFIG'){
        // Legacy external renewal can target a VPN identity rather than a local
        // order ID, including across databases. Fail closed on incomplete metadata.
        $raw=trim((string)($pay['description']??''));
        if($raw==='')return true;
        $meta=json_decode($raw,true);
        $uuid=is_array($meta)?trim((string)($meta['uuid']??'')):$raw;
        $remark=is_array($meta)?trim((string)($meta['remark']??'')):'';
        if($uuid===''&&$remark==='')return true;
        foreach($orders as $o){
            if($uuid!==''&&strcasecmp($uuid,(string)($o['uuid']??''))===0)return true;
            if($remark!==''&&mb_strtolower($remark,'UTF-8')===mb_strtolower((string)($o['remark']??''),'UTF-8'))return true;
            if(!is_array($meta)&&mb_strtolower($raw,'UTF-8')===mb_strtolower((string)($o['remark']??''),'UTF-8'))return true;
        }
        // External renewals with an incomplete identity cannot be proved unrelated.
        return !is_array($meta)||$uuid===''||$remark==='';
    }else return true;
    if($oid<=0)return true;
    // Local order IDs in the child database are independent of mother IDs.
    if(!$isMother)return false;
    foreach($orders as $o)if((int)$o['id']===$oid)return true;
    return false;
}
function deltaMoveBuildPlan($conn,$mother,int $rid,bool $lock=false,array $choices=[]): array {
    $s=$lock?' FOR UPDATE':'';
    if($rid<=0)throw new DeltaMoveBlocked('ربات مقصد معتبر نیست.');
    $rb=deltaMoveTable($mother,'reseller_bots');
    $bot=deltaMoveOne($conn,"SELECT id,owner_userid,admin_userid,db_name,status,is_deleted,expires_at,volume_quota_base,volume_quota_limit FROM $rb WHERE id=$rid".$s);
    $uid=(int)($bot['owner_userid']??0);$targetUid=(int)($bot['admin_userid']??0);$child=(string)($bot['db_name']??'');
    if(!$bot||$uid<=0||(int)$bot['status']!==1||!empty($bot['is_deleted'])||((int)$bot['expires_at']>0&&(int)$bot['expires_at']<=time())||$child===$mother||$child==='')throw new DeltaMoveBlocked('ربات نمایندگی فعال با دیتابیس مستقل یافت نشد.');
    if($targetUid<=0)throw new DeltaMoveBlocked('مدیر اصلی ربات مقصد ثبت نشده است؛ هیچ اشتراکی منتقل نشد.');
    deltaMoveIdent($child);
    foreach([$mother,$child] as $db)foreach(deltaMoveRequiredTables() as $t){
        if(deltaMoveEngine($conn,$db,$t)!=='INNODB')throw new DeltaMoveBlocked('دیتابیس برای انتقال امن آماده نیست. ابزار آماده‌سازی انتقال را روی سرور برای ربات #'.$rid.' اجرا کنید.');
    }
    if(deltaMoveEngine($conn,$mother,'reseller_bots')!=='INNODB'||deltaMoveEngine($conn,$mother,'delta_reseller_moved_orders')!=='INNODB')throw new DeltaMoveBlocked('دفتر انتقال آماده نیست؛ ابزار آماده‌سازی را اجرا کنید.');
    $morders=deltaMoveTable($mother,'orders_list');$corders=deltaMoveTable($child,'orders_list');
    $mc=deltaMoveColumns($conn,$mother,'orders_list');$cc=deltaMoveColumns($conn,$child,'orders_list');
    $sortedM=$mc;$sortedC=$cc;sort($sortedM);sort($sortedC);
    if($sortedM!==$sortedC||!in_array('delta_display_name',$mc,true)||!in_array('delta_transfer_source_id',$mc,true))throw new DeltaMoveBlocked('ساختار جدول سفارش‌های دو ربات یکسان نیست؛ ابتدا ابزار آماده‌سازی را اجرا کنید.');
    // Same exact filter as «سرویس‌های من»: no agent-only or hidden orders.
    $orders=deltaMoveRows($conn,"SELECT * FROM $morders WHERE userid='$uid' AND status=1 AND agent_bought=0 ORDER BY id".$s);
    if(!$orders)throw new DeltaMoveBlocked('اشتراکی در بخش سرویس‌های منِ مالک در ربات مادر باقی نمانده است.');
    $blockers=[];$unrelated=0;
    foreach([$mother,$child] as $db){
        $users=deltaMoveTable($db,'users');
        $account=$db===$mother?$uid:$targetUid;
        $rows=deltaMoveRows($conn,"SELECT id,userid FROM $users WHERE userid='$account'".$s);
        if(count($rows)!==1)throw new DeltaMoveBlocked($db===$child?'مدیر اصلی ابتدا باید در ربات نمایندگی /start بزند.':'حساب مالک در ربات مادر یافت نشد یا تکراری است.');
        $pays=deltaMoveTable($db,'pays');
        // If owner and main admin differ, inspect both in the destination.
        $invoiceUsers=$db===$mother?(string)$uid:implode(',',array_unique([$uid,$targetUid]));
        $pending=deltaMoveRows($conn,"SELECT id,type,state,plan_id,description FROM $pays WHERE user_id IN ($invoiceUsers) AND COALESCE(state,'') IN ('pending','notyet','have_sent','need_admin','send','processing_receipt','processing_quota','quota_review','processing','waiting') ORDER BY id".$s);
        foreach($pending as $pay){
            if(!deltaMoveInvoiceBlocks($pay,$orders,$db===$mother)){$unrelated++;continue;}
            $blockers[]=['bot'=>$db===$mother?'مادر':'نمایندگی','id'=>(int)$pay['id'],'type'=>(string)($pay['type']??''),'state'=>(string)$pay['state']];
        }
    }
    if($blockers){
        $msg="انتقال به دلیل ".count($blockers)." فاکتور مرتبط با اشتراک یا دارای پردازش نامشخص متوقف شد.\n";
        foreach(array_slice($blockers,0,10) as $b)$msg.="\nربات ".$b['bot']." | #".$b['id']." | ".substr($b['type'],0,80)." | ".substr($b['state'],0,40);
        if(count($blockers)>10)$msg.="\nو ".(count($blockers)-10)." فاکتور دیگر.";
        throw new DeltaMoveBlocked($msg."\n\nفقط همین فاکتورها را بررسی کنید؛ فاکتورهای نامرتبط بدون تغییر باقی می‌مانند.");
    }
    $ms=deltaMoveTable($mother,'server_config');$cs=deltaMoveTable($child,'server_config');
    $mp=deltaMoveTable($mother,'server_plans');$cp=deltaMoveTable($child,'server_plans');
    $mi=deltaMoveTable($mother,'server_info');$ci=deltaMoveTable($child,'server_info');
    $history=deltaMoveTable($mother,'delta_reseller_moved_orders');
    $sourceServers=deltaMoveRows($conn,"SELECT * FROM $ms ORDER BY id".$s);
    $destServers=deltaMoveRows($conn,"SELECT * FROM $cs ORDER BY id".$s);
    $panelKeys=function($rows){$out=[];foreach($rows as $r)$out[(int)$r['id']]=hash('sha256',strtolower(trim((string)($r['type']??''))).'|'.strtolower(deltaMovePgIpBase($r)??rtrim(trim((string)($r['panel_url']??'')),'/')));return $out;};
    // Retired/disabled panels still participate in duplicate-identity checks,
    // but must never receive newly transferred subscriptions. Lock the status
    // rows too during confirmation, so a stale selection cannot be applied.
    $sourcePanels=$panelKeys($sourceServers);$destPanels=$panelKeys($destServers);
    $activeTargetIds=array_fill_keys(array_map('intval',array_column(deltaMoveRows($conn,"SELECT id FROM $ci WHERE active=1 AND state=1 ORDER BY id".$s),'id')),true);
    $eligibleDestServers=array_values(array_filter($destServers,fn($row)=>isset($activeTargetIds[(int)$row['id']])));
    $destPlans=deltaMoveRows($conn,"SELECT * FROM $cp ORDER BY id".$s);
    $destRows=deltaMoveRows($conn,"SELECT id,server_id,remark,uuid,token,delta_transfer_source_id,status,fileid FROM $corders".$s);
    $seen=[];$previous=[];
    foreach($destRows as $o){
        foreach(deltaMoveIdentity($o,$destPanels) as $key)$seen[$key]='نمایندگی #'.(int)$o['id'];
        if((int)$o['delta_transfer_source_id']>0)$previous[(int)$o['delta_transfer_source_id']]=true;
    }
    $moving=array_fill_keys(array_map('intval',array_column($orders,'id')),true);
    foreach(deltaMoveRows($conn,"SELECT id,server_id,remark,uuid,token FROM $morders".$s) as $other){
        if(isset($moving[(int)$other['id']]))continue;
        foreach(deltaMoveIdentity($other,$sourcePanels) as $key)$seen[$key]='مادر #'.(int)$other['id'];
    }
    $serverMap=[];$serverFingerprints=[];$planMap=[];$mcounts=[];$ccounts=[];$total=0.0;$items=[];$remoteChecks=[];
    $planById=[];foreach($destPlans as $dp)$planById[(int)$dp['id']]=$dp;
    $before=0.0;foreach($destRows as $existing){if((int)$existing['status']===1&&isset($planById[(int)$existing['fileid']]))$before+=deltaMoveCost($planById[(int)$existing['fileid']]);}
    foreach($orders as $o){
        $id=(int)$o['id'];$sid=(int)$o['server_id'];$pid=(int)$o['fileid'];
        if(isset($previous[$id])||deltaMoveOne($conn,"SELECT source_order_id FROM $history WHERE source_order_id=$id".$s))throw new DeltaMoveBlocked('سفارش #'.$id.' قبلاً منتقل شده؛ هیچ رکوردی منتقل نشد.');
        // Preserve expired/scheduled rows that are still in My Services. A negative
        // deletion claim is ambiguous (the remote delete may already have happened).
        if((int)($o['delete_after']??0)<0)throw new DeltaMoveBlocked('وضعیت حذف سفارش #'.$id.' نامشخص است؛ ابتدا وضعیت آن را بررسی کنید.');
        if($sid<=0||$pid<=0||trim((string)$o['remark'])==='')throw new DeltaMoveBlocked('شناسه سرور/پلن سفارش #'.$id.' کامل نیست.');
        if(!isset($serverMap[$sid])){
            $src=deltaMoveOne($conn,"SELECT * FROM $ms WHERE id=$sid".$s);
            if(!$src)throw new DeltaMoveBlocked('سرور مادر #'.$sid.' پیدا نشد.');
            $dst=deltaMoveSelectPanel($src,$eligibleDestServers,$choices);
            if(deltaMovePgIpBase($dst)!==null)$remoteChecks[(int)$dst['id']]??=['panel'=>$dst,'orders'=>[]];
            $serverMap[$sid]=(int)$dst['id'];
            $serverFingerprints[$sid]=hash('sha256',serialize([$src,$dst]));
        }
        $dsid=$serverMap[$sid];$pk=$pid.':'.$dsid;
        if(isset($remoteChecks[$dsid]))$remoteChecks[$dsid]['orders'][]=['id'=>$id,'remark'=>(string)$o['remark'],'token'=>(string)($o['token']??'')];
        if(!isset($planMap[$pk])){
            $p=deltaMoveOne($conn,"SELECT * FROM $mp WHERE id=$pid".$s);
            if(!$p||!in_array((int)$p['server_id'],[0,$sid],true))throw new DeltaMoveBlocked('پلن مادر #'.$pid.' با سرور سفارش سازگار نیست.');
            if(function_exists('npvPlanIsLockedPasarguard')&&npvPlanIsLockedPasarguard($p))throw new DeltaMoveBlocked('پلن قفل‌شده NPV #'.$pid.' به انتقال جداگانه کلید دستگاه نیاز دارد.');
            $expected=$p;$expected['server_id']=(int)$p['server_id']===0?0:$dsid;
            $dst=deltaMovePlanMatch($expected,$destPlans);
            if(!$dst||(function_exists('npvPlanIsLockedPasarguard')&&npvPlanIsLockedPasarguard($dst)))throw new DeltaMoveBlocked('پلن مادر #'.$pid.' معادل سازگار در نمایندگی ندارد.');
            $planMap[$pk]=['source'=>$p,'target'=>$dst];
        }
        $p=$planMap[$pk]['source'];$dp=$planMap[$pk]['target'];
        $mapped=$o;$mapped['server_id']=$dsid;
        foreach(deltaMoveIdentity($mapped,$destPanels) as $key){
            if(isset($seen[$key]))throw new DeltaMoveBlocked('اشتراک #'.$id.' با رکورد موجود ('.$seen[$key].') تداخل دارد؛ انتقال لغو شد.');
            $seen[$key]='مادر #'.$id;
        }
        $mcounts[$sid]=($mcounts[$sid]??0)+1;$ccounts[$dsid]=($ccounts[$dsid]??0)+1;
        $total+=deltaMoveCost($dp);
        $items[]=['order'=>$o,'server'=>$dsid,'plan'=>(int)$dp['id'],'user_cost'=>deltaMoveUserCost($p)];
    }
    $capacities=[];
    foreach([[$mi,$mcounts,false],[$ci,$ccounts,true]] as [$table,$counts,$isTarget]){
        foreach($counts as $sid=>$n){
            $r=deltaMoveOne($conn,"SELECT id,ucount FROM $table WHERE id=".(int)$sid.$s);
            if(!$r||!preg_match('/^[0-9]{1,12}$/D',(string)$r['ucount']))throw new DeltaMoveBlocked('ظرفیت سرور #'.$sid.' معتبر نیست.');
            if($isTarget&&(int)$r['ucount']<$n)throw new DeltaMoveBlocked('ظرفیت سرور مقصد #'.$sid.' کافی نیست؛ نیاز به '.$n.' جایگاه دارد.');
            $capacities[]=[$isTarget,$sid,(int)$r['ucount'],$n];
        }
    }
    $adjust=(int)round($before+$total)-(int)round($before);
    $base=(int)$bot['volume_quota_base'];
    if($adjust<0||$base<0||$base+$adjust>2147483647)throw new DeltaMoveBlocked('مقدار سهمیه برای انتقال معتبر نیست.');
    $hash=hash('sha256',serialize([$rid,$uid,$targetUid,$child,$items,$serverMap,$serverFingerprints,$planMap,$capacities,$before,$base,$adjust]));
    return ['rid'=>$rid,'uid'=>$uid,'target_uid'=>$targetUid,'child'=>$child,'items'=>$items,'columns'=>$mc,'count'=>count($items),'source_counts'=>$mcounts,'target_counts'=>$ccounts,'adjust'=>$adjust,'unrelated_invoices'=>$unrelated,'server_map'=>$serverMap,'remote_checks'=>$remoteChecks,'hash'=>$hash];
}
function deltaMoveExecute($conn,$mother,int $rid,string $hash,int $actor,array $choices=[],?callable $verify=null): array {
    if(!preg_match('/^[a-f0-9]{64}$/D',$hash)||$actor<=0)throw new DeltaMoveBlocked('تأییدیه انتقال معتبر نیست.');
    $lock='delta_svc_quota_'.$rid;
    $got=deltaMoveOne($conn,"SELECT GET_LOCK('$lock',5) AS ok");
    if((int)($got['ok']??0)!==1)throw new DeltaMoveBlocked('ربات مقصد در حال پردازش درخواست دیگری است.');
    $started=false;
    try{
        if(!$conn->begin_transaction())throw new RuntimeException('transaction start failed');$started=true;
        $p=deltaMoveBuildPlan($conn,$mother,$rid,true,$choices);
        if(!hash_equals($hash,$p['hash']))throw new DeltaMoveBlocked('اطلاعات از زمان پیش‌نمایش تغییر کرده؛ دوباره پیش‌نمایش بگیرید.');
        deltaMoveVerifyRemote($p['remote_checks'],$verify);
        $child=$p['child'];$uid=$p['uid'];$targetUid=$p['target_uid'];$morders=deltaMoveTable($mother,'orders_list');$corders=deltaMoveTable($child,'orders_list');
        $hist=deltaMoveTable($mother,'delta_reseller_moved_orders');$rb=deltaMoveTable($mother,'reseller_bots');
        $cols=array_values(array_diff($p['columns'],['id']));
        $dest=implode(',',array_map('deltaMoveIdent',$cols));
        $audit=$conn->prepare("INSERT INTO $hist (source_order_id,user_id,target_reseller_id,target_order_id,source_plan_id,amount,quota_volume,purchase_date,moved_at,actor) VALUES (?,?,?,?,?,?,?,?,?,?)");
        if(!$audit)throw new RuntimeException('audit prepare failed');
        $now=time();
        foreach($p['items'] as $item){
            $o=$item['order'];$id=(int)$o['id'];$sid=(int)$item['server'];$pid=(int)$item['plan'];
            $expr=[];
            foreach($cols as $col)$expr[]=$col==='server_id'?(string)$sid:($col==='fileid'?(string)$pid:($col==='delta_transfer_source_id'?(string)$id:($col==='userid'?"'".$targetUid."'":deltaMoveIdent($col))));
            deltaMoveQuery($conn,"INSERT INTO $corders ($dest) SELECT ".implode(',',$expr)." FROM $morders WHERE id=$id AND userid='$uid' AND status=1 AND agent_bought=0");
            if($conn->affected_rows!==1)throw new RuntimeException('order insert count mismatch');
            $newId=(int)$conn->insert_id;$oldPlan=(int)$o['fileid'];$amount=(int)$o['amount'];$volume=(float)$item['user_cost'];$date=(string)$o['date'];
            if($newId<=0)throw new RuntimeException('new order id missing');
            $copy=deltaMoveOne($conn,"SELECT * FROM $corders WHERE id=$newId");
            if(!$copy||!deltaMoveSameFields($o,$copy,['id','server_id','fileid','delta_transfer_source_id','userid'])||(int)$copy['userid']!==$targetUid||(int)$copy['server_id']!==$sid||(int)$copy['fileid']!==$pid||(int)$copy['delta_transfer_source_id']!==$id)throw new RuntimeException('destination verification failed');
            $audit->bind_param('iiiiiidsii',$id,$uid,$rid,$newId,$oldPlan,$amount,$volume,$date,$now,$actor);
            if(!$audit->execute()||$audit->affected_rows!==1)throw new RuntimeException('audit insert failed');
            deltaMoveQuery($conn,"DELETE FROM $morders WHERE id=$id AND userid='$uid'");
            if($conn->affected_rows!==1)throw new RuntimeException('source delete count mismatch');
        }
        $audit->close();
        foreach($p['source_counts'] as $sid=>$n)deltaMoveQuery($conn,"UPDATE ".deltaMoveTable($mother,'server_info')." SET ucount=CAST(ucount AS UNSIGNED)+".(int)$n." WHERE id=".(int)$sid);
        foreach($p['target_counts'] as $sid=>$n)deltaMoveQuery($conn,"UPDATE ".deltaMoveTable($child,'server_info')." SET ucount=CAST(ucount AS UNSIGNED)-".(int)$n." WHERE id=".(int)$sid);
        deltaMoveQuery($conn,"UPDATE $rb SET volume_quota_base=COALESCE(volume_quota_base,0)+".(int)$p['adjust']." WHERE id=$rid");
        if(!$conn->commit())throw new RuntimeException('commit failed');
        $started=false;
        return ['count'=>$p['count'],'uid'=>$uid,'target_uid'=>$targetUid,'rid'=>$rid];
    }catch(Throwable $e){if($started)$conn->rollback();throw $e;}
    finally{try{deltaMoveQuery($conn,"SELECT RELEASE_LOCK('$lock')");}catch(Throwable $ignored){}}
}
function deltaMovePreviewUi($conn,string $mother,int $rid,array $choices=[]): void {
    $nonce=bin2hex(random_bytes(6));
    try{$p=deltaMoveBuildPlan($conn,$mother,$rid,false,$choices);}
    catch(DeltaMoveChoice $e){
        if(count($e->targets)>30)throw new DeltaMoveBlocked('تعداد پنل‌های مشابه زیاد است؛ تنظیمات پنل‌ها را بررسی کنید.');
        setUser('rbMovePick_'.$rid.'_'.$nonce,'step');
        setUser(json_encode(['choices'=>$choices,'source'=>$e->source,'targets'=>$e->targets,'until'=>time()+300],JSON_THROW_ON_ERROR),'temp');
        $keys=[];
        foreach($e->targets as $tid)$keys[]=[['text'=>'پنل مقصد #'.$tid,'callback_data'=>'rbMovePick_'.$rid.'_'.$nonce.'_'.$e->source.'_'.$tid]];
        $keys[]=[['text'=>'❌ انصراف','callback_data'=>'rbMoveCancel_'.$rid]];
        sendMessage("🔀 برای سرور مادر #".$e->source." چند پنل با IP و تنظیمات سازگار وجود دارد.\nپنلی را انتخاب کنید که مدیر آن مجاز به مدیریت اشتراک‌های مالک باشد. در تأیید نهایی دسترسی مشاهده تمام اشتراک‌ها بررسی می‌شود.",deltaSvcKb($keys),'HTML');return;
    }
    setUser('rbMoveConfirm_'.$rid.'_'.$nonce,'step');
    setUser(json_encode(['hash'=>$p['hash'],'choices'=>$choices,'until'=>time()+300],JSON_THROW_ON_ERROR),'temp');
    $map='';foreach($p['server_map'] as $sid=>$tid)$map.="\nمادر #".$sid." → نمایندگی #".$tid;
    $warn=$p['remote_checks']?"\n\nدسترسی مشاهده اشتراک‌ها با حساب مقصد بررسی می‌شود. مجوز ویرایش/تمدید باید از قبل در پنل برقرار باشد. اتصال IP از سیاست TLS فعلی ربات استفاده می‌کند.":'';
    $msg="🔄 <b>انتقال یکجای اشتراک‌ها</b>\n\nربات مقصد: #".$rid."\nآیدی مالک مبدأ: <code>".$p['uid']."</code>\nمدیر اصلی مقصد: <code>".$p['target_uid']."</code>\nتعداد اشتراک‌های قابل انتقال: <b>".$p['count']."</b>\nفاکتورهای نامرتبط (بدون تغییر): <b>".$p['unrelated_invoices']."</b>\n\nنگاشت پنل‌ها:".$map."\n\nاشتراک‌ها از سرویس‌های من در ربات مادر برداشته و به سرویس‌های من مدیر اصلی ثبت‌شده در نمایندگی منتقل می‌شوند؛ نه ادمین دوم.\nرکورد لینک، حجم و اعتبار در پنل تغییر نمی‌کند. پرداخت‌ها در مادر می‌مانند و سهمیه قبلی نمایندگی حفظ می‌شود.".$warn."\n⚠️ هنگام انتقال، خرید/تمدید/حذف یا تغییر تنظیمات این سرویس‌ها انجام نشود.\n\nانتقال قطعی انجام شود؟";
    sendMessage($msg,deltaSvcKb([[['text'=>'✅ انتقال همه اشتراک‌ها','callback_data'=>'rbMoveConfirm_'.$rid.'_'.$nonce]],[['text'=>'❌ انصراف','callback_data'=>'rbMoveCancel_'.$rid]]]),'HTML');
}
function deltaMoveAdminHandle(): bool {
    global $connection,$mainDbName,$dbName,$data,$from_id,$chat_id,$admin,$userInfo,$isChildBot;
    $data=(string)($data??'');
    if(!preg_match('/^rbMove(Preview|Confirm|Cancel|Pick)_(\d+)(?:_([a-f0-9]{12}))?(?:_(\d+)_(\d+))?$/D',$data,$m))return false;
    if(!empty($isChildBot)||(int)$from_id<=0||(int)$from_id!==(int)$admin||(int)$chat_id!==(int)$from_id||$dbName!==$mainDbName){
        answerQuery('این عملیات فقط در گفتگوی خصوصی مدیر اصلی ربات مادر مجاز است.',true);return true;
    }
    answerQuery();$act=$m[1];$rid=(int)$m[2];$back='adminResBot_'.$rid;
    try{
        if($act==='Cancel'){
            setUser('none','step');setUser('','temp');
            sendMessage('انتقال لغو شد.',deltaSvcKb([[['text'=>'🔙 بازگشت','callback_data'=>$back]]]),'HTML');return true;
        }
        if($act==='Preview'){deltaMovePreviewUi($connection,$mainDbName,$rid);return true;}
        $nonce=$m[3]??'';
        $draft=json_decode((string)($userInfo['temp']??''),true);
        if($nonce===''||($userInfo['step']??'')!=='rbMove'.$act.'_'.$rid.'_'.$nonce||!is_array($draft)||($draft['until']??0)<time())
            throw new DeltaMoveBlocked('تأییدیه منقضی شده؛ دوباره پیش‌نمایش بگیرید.');
        $choices=$draft['choices']??[];
        if(!is_array($choices))throw new DeltaMoveBlocked('انتخاب پنل معتبر نیست.');
        if($act==='Pick'){
            $sid=(int)($m[4]??0);$tid=(int)($m[5]??0);
            if($sid<=0||$sid!==($draft['source']??null)||!in_array($tid,$draft['targets']??[],true))throw new DeltaMoveBlocked('انتخاب پنل معتبر نیست.');
            $choices[$sid]=$tid;
            deltaMovePreviewUi($connection,$mainDbName,$rid,$choices);return true;
        }
        $r=deltaMoveExclusive(fn()=>deltaMoveExecute($connection,$mainDbName,$rid,(string)($draft['hash']??''),(int)$from_id,$choices));
        setUser('none','step');setUser('','temp');
        sendMessage("✅ انتقال کامل انجام شد.\n\nتعداد: <b>".$r['count']."</b>\nربات مقصد: #".$rid."\nمدیر اصلی مقصد: <code>".$r['target_uid']."</code>",deltaSvcKb([[['text'=>'🔙 بازگشت','callback_data'=>$back]]]),'HTML');
    }catch(DeltaMoveBlocked $e){
        setUser('none','step');setUser('','temp');
        sendMessage('⚠️ '.htmlspecialchars($e->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),deltaSvcKb([[['text'=>'🔙 بازگشت','callback_data'=>$back]]]),'HTML');
    }catch(Throwable $e){
        error_log('Delta reseller bulk transfer failed');setUser('none','step');setUser('','temp');
        sendMessage('❌ انتقال تأیید نشد. وضعیت هر دو ربات را بررسی و پیش‌نمایش جدید بگیرید.',deltaSvcKb([[['text'=>'🔙 بازگشت','callback_data'=>$back]]]),'HTML');
    }
    return true;
}
function deltaSubscriptionName(array $order): string {
    $name=trim((string)($order['delta_display_name']??''));
    return $name!==''?$name:trim((string)($order['remark']??''));
}
function deltaSubscriptionValidName(string $name): bool {
    return $name!==''&&preg_match('//u',$name)===1&&mb_strlen($name,'UTF-8')<=100&&!preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u',$name);
}

/** Delete only an unused, disabled local panel; do not touch VPN accounts or quota. */
function deltaServerDeleteAllowed(int $actor,int $chat,int $primary,$isAdmin,$permissions=null): bool {
    if($actor<=0||$actor!==$chat)return false;
    if($actor===$primary)return true;
    if((int)$isAdmin!==1)return false;
    // The existing server management menu grants access to local isAdmin users.
    // Respect an explicitly configured restriction if one exists.
    return !is_array($permissions)||!array_key_exists('servers',$permissions)||!empty($permissions['servers']);
}
function deltaServerDeleteCheck($conn,string $db,int $sid,bool $lock=false): void {
    if($sid<=0)throw new DeltaMoveBlocked('شناسه سرور معتبر نیست.');
    $info=deltaMoveTable($db,'server_info');$config=deltaMoveTable($db,'server_config');
    $s=$lock?' FOR UPDATE':'';
    $row=deltaMoveOne($conn,"SELECT id,state FROM $info WHERE id=$sid".$s);
    if(!$row&&!deltaMoveOne($conn,"SELECT id FROM $config WHERE id=$sid".$s))throw new DeltaMoveBlocked('سرور قبلاً حذف شده یا وجود ندارد.');
    if($row&&(int)$row['state']!==0)throw new DeltaMoveBlocked('ابتدا سرور را غیرفعال کنید.');
    $refs=['orders_list'=>'اشتراک یا سابقه اشتراک','server_plans'=>'پلن','server_categories'=>'دسته‌بندی','gift_list'=>'هدیه'];
    $issues=[];
    foreach($refs as $table=>$label){
        if(deltaMoveEngine($conn,$db,$table)==='')throw new DeltaMoveBlocked('ساختار دیتابیس کامل نیست؛ حذف انجام نشد.');
        $t=deltaMoveTable($db,$table);
        $n=(int)deltaMoveOne($conn,"SELECT COUNT(*) AS n FROM $t WHERE server_id=$sid")['n'];
        if($n)$issues[]=$n.' '.$label;
    }
    if($issues)throw new DeltaMoveBlocked('سرور #'.$sid.' هنوز وابستگی دارد: '.implode('، ',$issues).'. برای جلوگیری از قطع سرویس یا از بین رفتن سوابق، حذف انجام نشد. ابتدا وابستگی‌ها را از بخش مربوط بررسی کنید.');
}
function deltaServerDelete($conn,string $db,int $sid,string $mother,int $rid=0): void {
    $selected=deltaMoveOne($conn,'SELECT DATABASE() AS db');
    if(($selected['db']??null)!==$db||($rid>0&&$db===$mother)||($rid===0&&$db!==$mother))
        throw new DeltaMoveBlocked('دیتابیس این ربات معتبر نیست.');
    foreach(['server_info','server_config'] as $t)if(deltaMoveEngine($conn,$db,$t)!=='INNODB')
        throw new DeltaMoveBlocked('ابتدا آپدیت دیتابیس را کامل کنید؛ حذف اتمیک آماده نیست.');
    $map=deltaMoveTable($mother,'delta_reseller_catalog_map');
    $hasMap=$rid>0&&deltaMoveEngine($conn,$mother,'delta_reseller_catalog_map')!=='';
    if($hasMap&&deltaMoveEngine($conn,$mother,'delta_reseller_catalog_map')!=='INNODB')throw new DeltaMoveBlocked('جدول نگاشت نمایندگی آماده نیست.');
    if(!$conn->begin_transaction())throw new RuntimeException('transaction start failed');
    try{
        if($rid>0){
            $registry=deltaMoveTable($mother,'reseller_bots');
            $r=deltaMoveOne($conn,"SELECT db_name FROM $registry WHERE id=$rid AND status=1 AND is_deleted=0 FOR UPDATE");
            if(($r['db_name']??null)!==$db)throw new DeltaMoveBlocked('نمایندگی مقصد معتبر نیست.');
        }
        deltaServerDeleteCheck($conn,$db,$sid,true);
        foreach(['server_info','server_config'] as $t)deltaMoveQuery($conn,"DELETE FROM ".deltaMoveTable($db,$t)." WHERE id=$sid");
        if($hasMap)deltaMoveQuery($conn,"DELETE FROM $map WHERE rid=$rid AND kind='panel' AND target_id=$sid");
        if(!$conn->commit())throw new RuntimeException('commit failed');
    }catch(Throwable $e){$conn->rollback();throw $e;}
}
