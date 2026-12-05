<?php
require_once dirname(__DIR__).'/delta_pg_edit_login.php';
function pgOk($b,$msg){if(!$b)throw new RuntimeException($msg);}
$calls=[];
$r=deltaPgEditLogin(' https://panel.invalid:8000/dashboard/ ',' admin ','test+#&',function($url,$u,$p)use(&$calls){
    $calls[]=[$url,$u,$p];
    return count($calls)===1?['errno'=>0,'http'=>404,'json'=>null]:['errno'=>0,'http'=>200,'json'=>['access_token'=>'fixture']];
});
pgOk($r===['success'=>true,'base'=>'https://panel.invalid:8000','username'=>'admin'],'normalization and fallback');
pgOk($calls[1]===['https://panel.invalid:8000/dashboard/api/admin/token','admin','test+#&'],'exact credentials and route');
foreach([60=>'tls',28=>'timeout',7=>'network'] as $errno=>$expected){
    $r=deltaPgEditLogin('https://panel.invalid','a','b',fn()=>['errno'=>$errno,'http'=>0]);
    pgOk($r['reason']===$expected,'transport classification');
}
$r=deltaPgEditLogin('https://panel.invalid','a','b',fn($url)=>['errno'=>0,'http'=>str_contains($url,'dashboard')?404:401,'json'=>['detail'=>'secret response']]);
pgOk($r['reason']==='auth'&&!str_contains(deltaPgEditError($r),'secret response'),'auth classification and redaction');
$r=deltaPgEditLogin('https://panel.invalid','a','b',fn()=>['errno'=>0,'http'=>200,'json'=>null]);
pgOk(!$r['success']&&$r['reason']==='api','HTML success not accepted');
pgOk(deltaPgEditBase('http://panel.invalid')===null&&deltaPgEditBase('https://user:pass@panel.invalid')===null,'unsafe URL rejected');
$pinDir=sys_get_temp_dir().'/delta-pg-pin-test-'.bin2hex(random_bytes(8));
mkdir($pinDir,0700);
try{
    $pin='sha256//'.base64_encode(str_repeat('x',32));
    $file=$pinDir.'/192.0.2.1_8000.pin';
    pgOk(deltaPgEditIpPin('https://192.0.2.1:8000',$pinDir)===null,'IP with no pin retains standard TLS');
    file_put_contents($file,$pin."\n");
    pgOk(deltaPgEditIpPin('https://192.0.2.1:8000/api/admin/token',$pinDir)===$pin,'exact IP and port pin');
    pgOk(deltaPgEditIpPin('https://192.0.2.1:8001',$pinDir)===null,'different port not trusted');
    pgOk(deltaPgEditIpPin('https://192.0.2.2:8000',$pinDir)===null,'different IP not trusted');
    pgOk(deltaPgEditIpPin('https://panel.invalid:8000',$pinDir)===null,'domain remains strict');
    pgOk(deltaPgEditIpPin('http://192.0.2.1:8000',$pinDir)===null,'HTTP never trusted');
    file_put_contents($file,'sha256//invalid');
    pgOk(deltaPgEditIpPin('https://192.0.2.1:8000',$pinDir)===null,'malformed pin ignored');
}finally{
    if(is_file($pinDir.'/192.0.2.1_8000.pin'))unlink($pinDir.'/192.0.2.1_8000.pin');
    rmdir($pinDir);
}
echo "DELTA_PG_EDIT_LOGIN_OK\n";
