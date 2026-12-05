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
$attempts=[];
$fake=function($peer,$host)use(&$attempts){
    $attempts[]=[$peer,$host];
    return $host===2?['errno'=>60,'http'=>0]:['errno'=>0,'http'=>200,'json'=>['access_token'=>'fixture']];
};
$r=deltaPgEditTransport('https://192.0.2.1:8000/api/admin/token',$fake);
pgOk($r['http']===200&&$attempts===[[true,2],[true,0]],'IP with DNS-only certificate works without pin');
$attempts=[];
$r=deltaPgEditTransport('https://panel.invalid:8000/api/admin/token',$fake);
pgOk($r['errno']===60&&$attempts===[[true,2]],'domain verification never relaxed');
$attempts=[];
$r=deltaPgEditTransport('https://192.0.2.1:8000',function($peer,$host)use(&$attempts){
    $attempts[]=[$peer,$host];
    return $peer?['errno'=>60,'http'=>0]:['errno'=>0,'http'=>200];
});
pgOk($r['http']===200&&$attempts===[[true,2],[true,0],[false,0]],'legacy IP TLS fallback');
foreach([['errno'=>0,'http'=>401],['errno'=>28,'http'=>0],['errno'=>7,'http'=>0],['errno'=>0,'http'=>200]] as $fixture){
    $attempts=[];
    $r=deltaPgEditTransport('https://192.0.2.1:8000',function($peer,$host)use(&$attempts,$fixture){$attempts[]=[$peer,$host];return $fixture;});
    pgOk($r===$fixture&&$attempts===[[true,2]],'no TLS retry for non-certificate results');
}
$r=deltaPgEditLogin('https://192.0.2.1:8000/dashboard/','admin','fixture',fn()=>['errno'=>0,'http'=>200,'json'=>['access_token'=>'fixture']]);
pgOk($r===['success'=>true,'base'=>'https://192.0.2.1:8000','username'=>'admin'],'IP preserved when saving login');
echo "DELTA_PG_EDIT_LOGIN_OK\n";
