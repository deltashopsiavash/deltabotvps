<?php
// Only durable order fields are considered. No customer-supplied lookup keys.
function deltaRenewStoredCredential(array $order): ?string {
    $values=[trim((string)($order['token']??''))];
    $links=$order['link']??'';
    if(is_string($links))$links=json_decode($links,true)??$links;
    if(is_string($links))$links=[$links];
    if(is_array($links))foreach($links as $k=>$link){
        if(is_string($link)&&(is_int($k)||in_array($k,['sub_link','subscription_url','subscription','subscription_url_path'],true)))$values[]=trim($link);
    }
    $selected=null;
    foreach($values as $i=>$v){
        if($v==='')continue;
        if($i===0&&!str_contains($v,'/')&&deltaPgSubscriptionUserId('/sub/'.$v)!==null)$v='/sub/'.$v;
        if(deltaPgSubscriptionKey($v)===null)continue;
        if($i>0&&deltaPgSubscriptionUserId($v)===null&&!preg_match('~/sub/[^/?#]+~i',$v))continue;
        if($selected!==null&&!deltaPgSameSubscription($selected,$v))return null;
        $selected=$v;
    }
    return $selected;
}
// A direct authenticated by-ID read can omit the subscription field. Never
// accept a contradictory credential, a list, or a name-only match here.
function deltaRenewDirectUser($row,string $name,string $stored): ?object {
    $id=deltaPgSubscriptionUserId($stored);
    if($id===null||!is_object($row)||($row->username??null)!==$name)return null;
    $rid=$row->id??$row->user_id??null;
    if(!(is_int($rid)||is_string($rid))||(string)$rid!==$id)return null;
    if(isset($row->user_id)&&(string)$row->user_id!==$id)return null;
    foreach(['subscription_url','sub_link','subscription','subscription_url_path'] as $field){
        if(isset($row->$field)&&$row->$field!==''&&!deltaPgSameSubscription($stored,$row->$field))return null;
    }
    return $row;
}
function deltaRenewReason(string $reason): string {
    return [
        'network'=>'ارتباط با سرویس برقرار نشد. کمی بعد دوباره تلاش کنید.',
        'access'=>'دسترسی لازم برای بررسی اشتراک برقرار نیست. با پشتیبانی تماس بگیرید.',
        'busy'=>'تعداد درخواست‌ها زیاد است. کمی بعد دوباره تلاش کنید.',
        'missing'=>'اشتراک پیدا نشد. کد پیگیری را برای پشتیبانی بفرستید.',
        'local'=>'اطلاعات ذخیره‌شده برای شناسایی اشتراک کافی نیست. کد پیگیری را برای پشتیبانی بفرستید.',
        'mismatch'=>'اطلاعات اشتراک با سفارش مطابقت ندارد. کد پیگیری را برای پشتیبانی بفرستید.',
        'invalid'=>'پاسخ سرویس کامل نبود. لطفاً دوباره تلاش کنید.'
    ][$reason]??'بررسی اشتراک انجام نشد. لطفاً با پشتیبانی تماس بگیرید.';
}
function deltaPublicServiceText(string $text): string {
    $brand='~(?:pas[s]?ar[\s_-]*(?:guard|gard|gad)|پاسار[\s‌_-]*گ(?:ارد|اد))~iu';
    if(!preg_match($brand,$text)){
        if(preg_match('~(?:curl error|failed to connect|timed out|timeout was reached)~i',$text))return deltaRenewReason('network');
        if(preg_match('~(?:\{\s*"detail"\s*:|<!doctype html|<html[ >]|traceback \(most recent|SQLSTATE\[)~i',$text))return deltaRenewReason('invalid');
        return $text;
    }
    if(preg_match('~timeout|timed out|failed to connect|قطع ارتباط~iu',$text))return deltaRenewReason('network');
    if(preg_match('~\b(?:401|403)\b|unauthorized|forbidden~i',$text))return deltaRenewReason('access');
    if(preg_match('~\b429\b~',$text))return deltaRenewReason('busy');
    if(preg_match('~user not found|اشتراک پیدا نشد~iu',$text))return deltaRenewReason('missing');
    if(preg_match('~method not allowed|\b405\b~i',$text))return 'خطا در انجام درخواست. این عملیات در حال حاضر پشتیبانی نمی‌شود.';
    if(preg_match('~failed|error|exception|invalid|uncertain|https?://|\bHTTP\b|\btoken\b|\bAPI\b~i',$text))
        return 'درخواست انجام نشد. پاسخ معتبر از سرویس دریافت نشد.';
    return trim(preg_replace($brand,'',preg_replace('~پنل\s*(?=پاسار|pas[s]?ar)~iu','',$text)));
}
function deltaPublicServicePayload($method,array $data): array {
    foreach(['text'=>'entities','caption'=>'caption_entities'] as $field=>$entities){
        if(!is_string($data[$field]??null))continue;
        $raw=$data[$field];
        // Never rewrite a subscription payload or management menu merely
        // because a hostname contains the vendor name.
        if(strtolower($method)!=='answercallbackquery'&&!preg_match('~خطا|ناموفق|نشد|نیست|مشکل|نامعتبر|پیدا نشد|ندارد|متوقف|بررسی|failed|error|invalid|timeout|exception|uncertain|not found|denied|forbidden|تأیید نشد|نمی‌شود|وجود ندارد|خطای|ناموفق|مجاز|دسترسی|تکراری|unavailable|not allowed|bad response|HTTP [45]\d\d~iu',$raw))continue;
        $clean=deltaPublicServiceText($raw);
        if($clean!==$raw){$data[$field]=$clean;unset($data[$entities],$data['parse_mode']);}
    }
    return $data;
}

function getPasarguardToken($server_id){
    global $connection;
    static $cache=[];
    $cacheKey=spl_object_id($connection).':'.(int)$server_id;
    if(isset($cache[$cacheKey]))return $cache[$cacheKey];
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$server_info) return (object)['success'=>false,'msg'=>'server not found'];

    $panel_url = rtrim($server_info['panel_url'], '/');
    $panel_url = preg_replace('#/dashboard/?$#i', '', $panel_url);
    $loginUrls = [
        $panel_url . '/api/admin/token',
        $panel_url . '/dashboard/api/admin/token'
    ];

    $last = '';
    foreach(array_merge($loginUrls,[$loginUrls[0]]) as $loginUrl){
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $loginUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],
            CURLOPT_POSTFIELDS => http_build_query([
                'username' => $server_info['username'],
                'password' => $server_info['password']
            ])
        ]);
        $raw = curl_exec($curl);
        $err = curl_error($curl);
        $http = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if($err){
            $last = $err;
            continue;
        }

        $json = json_decode($raw);
        if($http>=200&&$http<300&&is_object($json)&&is_string($json->access_token??null)&&$json->access_token!==''&&!preg_match('/[\r\n]/',$json->access_token)){
            $json->success = true;
            $json->api_base=substr($loginUrl,0,-strlen('/api/admin/token'));
            return $cache[$cacheKey]=$json;
        }

        $last = 'HTTP ' . $http;
        if(in_array((int)$http,[401,403],true))break;
    }

    return (object)['success'=>false,'msg'=>'PasarGuard login failed: ' . $last];
}


function pasarguardPanelApiBase($panel_url){
    return preg_replace('#/dashboard/?$#i', '', rtrim((string)$panel_url, '/'));
}
function pasarguardPanelApiBases($panel_url,$token=null){
    $base=pasarguardPanelApiBase($panel_url);
    $bases=[$base,$base.'/dashboard'];
    if(is_object($token)&&in_array($token->api_base??null,$bases,true))
        array_unshift($bases,$token->api_base);
    return array_values(array_unique($bases));
}

// Read by the exact panel ID first, including API variants that omit
// subscription fields unless load_sub is requested. Read-only fallbacks
// are verified against the same ID, username and stored subscription.
function deltaPgReadMutationUser($server_id,string $remark,string $storedToken,?string $id,bool $renew=false,&$reason=null): ?object {
    $reason='invalid';
    global $connection;
    $stmt=$connection->prepare("SELECT panel_url FROM server_config WHERE id=? AND type='pasarguard' LIMIT 1");
    if(!$stmt)return null;
    try{
        $stmt->bind_param('i',$server_id);
        if(!$stmt->execute())return null;
        $server=$stmt->get_result()->fetch_assoc();
    }finally{$stmt->close();}
    if(!$server)return null;
    $token=getPasarguardToken($server_id);
    if(empty($token->success)||empty($token->access_token)){
        $reason=preg_match('/401|403/',$token->msg??'')?'access':(str_contains($token->msg??'','429')?'busy':'network');
        return null;
    }
    $encoded=rawurlencode((string)$id);
    $name=rawurlencode($remark);
    $paths=[];
    if($id!==null)$paths=[
        '/api/user/by-id/'.$encoded.'?load_sub=true',
        '/api/users?limit=2&offset=0&load_sub=true&ids='.$encoded,
        '/api/user/by-id/'.$encoded
    ];
    $paths=array_merge($paths,[
        '/api/user/by-username/'.$name.'?load_sub=true',
        '/api/user/'.$name.'?load_sub=true',
        '/api/users?limit=2&offset=0&load_sub=true&username='.$name
    ]);
    $bases=pasarguardPanelApiBases($server['panel_url'],$token);
    $deadline=microtime(true)+15;
    foreach($paths as $path)foreach($bases as $base){
        $ms=(int)min(4000,max(0,($deadline-microtime(true))*1000));
        if($ms<100){if($reason==='invalid')$reason='network';return null;}
        $ch=curl_init($base.$path);
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPGET=>true,
            CURLOPT_CONNECTTIMEOUT_MS=>min(2000,$ms),CURLOPT_TIMEOUT_MS=>$ms,
            CURLOPT_SSL_VERIFYHOST=>false,CURLOPT_SSL_VERIFYPEER=>false,
            CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: Bearer '.$token->access_token]
        ]);
        $raw=curl_exec($ch);$errno=curl_errno($ch);
        $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        if($errno||$http>=500){if($reason==='invalid')$reason='network';continue;}
        if(in_array($http,[401,429],true)){$reason=$http===429?'busy':'access';return null;}
        if($http===403){$reason='access';continue;}
        if($http===404&&$reason==='invalid')$reason='missing';
        if($http!==200)continue;
        $json=json_decode((string)$raw);
        if($renew&&$id!==null&&str_starts_with($path,'/api/user/by-id/')&&is_object($json)&&isset($json->username)){
            $direct=deltaRenewDirectUser($json,$remark,$storedToken);
            if(!$direct){$reason='mismatch';return null;}
            return $direct;
        }
        $user=deltaPgMutationUserFromResponse($json,$remark,$storedToken);
        if(is_object($json)&&isset($json->username))$reason='mismatch';
        if($user!==null)return $user;
    }
    return null;
}

// Resolve the intended DB order before touching a panel. Never choose between
// duplicate remarks based on whichever account currently answers the name.
function deltaPgMutationIdentity($server_id,$remark,$orderId=0,$renew=false,&$reason=null){
    $reason='local';
    global $connection;
    $server_id=(int)$server_id;$remark=(string)$remark;$orderId=(int)$orderId;
    $sql="SELECT id,token,link FROM orders_list WHERE server_id=? AND remark=?";
    if($orderId>0)$sql.=" AND id=?";
    $stmt=$connection->prepare($sql." LIMIT 2");
    if(!$stmt)return null;
    try{
        if($orderId>0)$stmt->bind_param('isi',$server_id,$remark,$orderId);
        else $stmt->bind_param('is',$server_id,$remark);
        if(!$stmt->execute())return null;
        $rows=$stmt->get_result();
        if($rows->num_rows!==1)return null;
        $order=$rows->fetch_assoc();
    }finally{$stmt->close();}
    if($renew&&$orderId>0)$order['token']=deltaRenewStoredCredential($order);
    $id=deltaPgSubscriptionUserId($order['token']??null);
    if(deltaPgSubscriptionKey($order['token']??null)===null)return null;
    $user=deltaPgReadMutationUser($server_id,$remark,(string)$order['token'],$id,$renew&&$orderId>0,$reason);
    if(!$user){
        error_log('PasarGuard mutation identity not verified: server=' . $server_id . ' order=' . (int)$order['id'] . ' reason=' . $reason);
        return null;
    }
    $id=(string)($user->id??$user->user_id??'');
    if(!preg_match('/^[1-9][0-9]{0,18}$/D',$id))return null;
    return ['id'=>$id,'order_id'=>(int)$order['id'],'user'=>$user];
}
function deltaPgMutationBlocked($reason='local'){
    return (object)['success'=>false,'no_mutation'=>true,'msg'=>deltaRenewReason($reason)];
}
