<?php
/** Credential check for editing a PasarGuard panel; no secrets in errors. */
function deltaPgEditBase(string $url): ?string {
    $url=trim($url);
    if(preg_match('/[\x00-\x20\x7f]/',$url))return null;
    $p=parse_url($url);
    if(!$p||strtolower((string)($p['scheme']??''))!=='https'||empty($p['host'])||isset($p['user'])||isset($p['pass'])||isset($p['query'])||isset($p['fragment']))return null;
    return preg_replace('#/dashboard/?$#i','',rtrim($url,'/'));
}
/** Preserve legacy direct-IP compatibility, but try normal TLS first.
 * Domain URLs never receive a relaxed TLS retry. No manual pin is required.
 * A relaxed retry does not authenticate the server identity. */
function deltaPgEditTransport(string $url, callable $attempt): array {
    $result=$attempt(true,2);
    $p=parse_url($url);
    $ip=trim((string)($p['host']??''),'[]');
    if(!$p||strtolower((string)($p['scheme']??''))!=='https'||!filter_var($ip,FILTER_VALIDATE_IP))return $result;
    if(!in_array((int)($result['errno']??0),[51,60],true))return $result;
    // A DNS-only certificate may still have a valid CA chain.
    $result=$attempt(true,0);
    if(!in_array((int)($result['errno']??0),[51,60],true))return $result;
    // Legacy compatibility for self-signed or otherwise untrusted IP panels.
    return $attempt(false,0);
}
function deltaPgEditRequest(string $url,string $username,string $password): array {
    return deltaPgEditTransport($url,function(bool $verifyPeer,int $verifyHost)use($url,$username,$password): array {
        $c=curl_init();
        $opts=[
            CURLOPT_URL=>$url,CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>20,
            CURLOPT_SSL_VERIFYHOST=>$verifyHost,CURLOPT_SSL_VERIFYPEER=>$verifyPeer,
            CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],
            CURLOPT_POSTFIELDS=>http_build_query(['username'=>$username,'password'=>$password])
        ];
        if(!curl_setopt_array($c,$opts)){curl_close($c);return ['errno'=>2,'http'=>0,'json'=>null];}
        $raw=curl_exec($c);$errno=curl_errno($c);$http=(int)curl_getinfo($c,CURLINFO_HTTP_CODE);curl_close($c);
        return ['errno'=>$errno,'http'=>$http,'json'=>is_string($raw)?json_decode($raw,true):null];
    });
}
function deltaPgEditLogin(string $url,string $username,string $password,?callable $request=null): array {
    $base=deltaPgEditBase($url);
    if($base===null)return ['success'=>false,'reason'=>'url'];
    $username=trim($username);
    if($username===''||$password==='')return ['success'=>false,'reason'=>'empty'];
    $request=$request??'deltaPgEditRequest';
    $errors=[];
    foreach(['/api/admin/token','/dashboard/api/admin/token'] as $path){
        $r=$request($base.$path,$username,$password);
        $errno=(int)($r['errno']??0);$http=(int)($r['http']??0);$j=$r['json']??null;
        if(!$errno&&$http>=200&&$http<300&&is_array($j)&&is_string($j['access_token']??null)&&trim($j['access_token'])!==''){
            return ['success'=>true,'base'=>$base,'username'=>$username];
        }
        if(in_array($errno,[51,58,60,77,82,83,90,91],true))return ['success'=>false,'reason'=>'tls','errno'=>$errno];
        if($errno===28)$reason='timeout';
        elseif($errno!==0)$reason='network';
        elseif($http===401||$http===403)$reason='auth';
        elseif($http===429)$reason='rate';
        elseif($http===422||$http===400)$reason='request';
        elseif($http>=500)$reason='server';
        elseif($http>=300&&$http<400)$reason='redirect';
        else $reason='api';
        $errors[$reason]=['success'=>false,'reason'=>$reason,'http'=>$http,'errno'=>$errno];
        if($reason==='rate')return $errors[$reason];
    }
    foreach(['auth','request','server','timeout','network','redirect','api'] as $reason)if(isset($errors[$reason]))return $errors[$reason];
    return ['success'=>false,'reason'=>'api'];
}
function deltaPgEditError(array $r): string {
    $messages=[
        'url'=>'آدرس HTTPS معتبر پنل را بدون نام کاربری، رمز یا پارامتر اضافی وارد کنید.',
        'empty'=>'نام کاربری یا رمز عبور خالی است.',
        'tls'=>'اتصال HTTPS پنل برقرار نشد. تنظیمات TLS و آدرس پنل را بررسی کنید.',
        'timeout'=>'مهلت اتصال به پنل تمام شد. ارتباط سرور ربات با پنل را بررسی کنید.',
        'network'=>'ارتباط شبکه با پنل برقرار نشد.',
        'auth'=>'پنل درخواست ورود را رد کرد. نام کاربری، رمز و فعال بودن حساب ادمین را بررسی کنید.',
        'request'=>'پنل قالب درخواست ورود را نپذیرفت. نسخه و مسیر API پنل را بررسی کنید.',
        'rate'=>'پنل تعداد درخواست‌ها را محدود کرده است.',
        'server'=>'پنل یا پراکسی آن خطای سرور برگرداند.',
        'redirect'=>'آدرس API به مسیر دیگری هدایت شد. آدرس اصلی HTTPS پنل را وارد کنید.',
        'api'=>'مسیر API ورود پیدا نشد یا پاسخ معتبر پاسارگارد دریافت نشد.'
    ];
    $m=$messages[$r['reason']??'']??'بررسی ورود انجام نشد.';
    $http=(int)($r['http']??0);$errno=(int)($r['errno']??0);
    return "⚠️ ".$m.($http>0?"\nHTTP: ".$http:'').($errno>0?"\ncURL: ".$errno:'')."\nمشخصات قبلی پنل حفظ شد.";
}
