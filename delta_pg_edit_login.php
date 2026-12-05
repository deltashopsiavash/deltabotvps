<?php
/** Credential check for editing a PasarGuard panel; no secrets in errors. */
function deltaPgEditBase(string $url): ?string {
    $url=trim($url);
    if(preg_match('/[\x00-\x20\x7f]/',$url))return null;
    $p=parse_url($url);
    if(!$p||strtolower((string)($p['scheme']??''))!=='https'||empty($p['host'])||isset($p['user'])||isset($p['pass'])||isset($p['query'])||isset($p['fragment']))return null;
    return preg_replace('#/dashboard/?$#i','',rtrim($url,'/'));
}
/** An administrator-provisioned public-key pin for a literal IP and port.
 * Never learn a pin automatically from an unauthenticated network connection. */
function deltaPgEditIpPin(string $url, string $dir='/etc/delta-pg-pins'): ?string {
    $p=parse_url($url);
    if(!$p||strtolower((string)($p['scheme']??''))!=='https')return null;
    $ip=trim((string)($p['host']??''),'[]');
    if(!filter_var($ip,FILTER_VALIDATE_IP))return null;
    $port=(int)($p['port']??443);
    if($port<1||$port>65535)return null;
    $path=$dir.'/'.$ip.'_'.$port.'.pin';
    if(!is_file($path)||!is_readable($path))return null;
    $raw=@file_get_contents($path,false,null,0,128);
    if(!is_string($raw))return null;
    $pin=trim($raw);
    if(!preg_match('#^sha256//[A-Za-z0-9+/]{43}=$#D',$pin))return null;
    $decoded=base64_decode(substr($pin,8),true);
    if($decoded===false||strlen($decoded)!==32||base64_encode($decoded)!==substr($pin,8))return null;
    return $pin;
}
function deltaPgEditRequest(string $url,string $username,string $password): array {
    $c=curl_init();
    $opts=[
        CURLOPT_URL=>$url,CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,
        CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>20,
        CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],
        CURLOPT_POSTFIELDS=>http_build_query(['username'=>$username,'password'=>$password])
    ];
    $pin=deltaPgEditIpPin($url);
    if($pin!==null){
        if(!defined('CURLOPT_PINNEDPUBLICKEY')){curl_close($c);return ['errno'=>90,'http'=>0,'json'=>null];}
        // Keep CA validation; replace only IP hostname validation with the trusted public-key pin.
        $opts[CURLOPT_SSL_VERIFYHOST]=0;
        $opts[CURLOPT_PINNEDPUBLICKEY]=$pin;
    }
    if(!curl_setopt_array($c,$opts)){curl_close($c);return ['errno'=>90,'http'=>0,'json'=>null];}
    $raw=curl_exec($c);$errno=curl_errno($c);$http=(int)curl_getinfo($c,CURLINFO_HTTP_CODE);curl_close($c);
    return ['errno'=>$errno,'http'=>$http,'json'=>is_string($raw)?json_decode($raw,true):null];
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
        'tls'=>'گواهی HTTPS پنل تأیید نشد. برای اتصال مستقیم با IP، گواهی معتبر همان IP یا کلید عمومی تأییدشده پنل را روی سرور ربات تنظیم کنید.',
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
