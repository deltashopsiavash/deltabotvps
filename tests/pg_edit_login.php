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
echo "DELTA_PG_EDIT_LOGIN_OK\n";
