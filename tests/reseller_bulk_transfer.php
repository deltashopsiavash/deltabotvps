<?php
require_once dirname(__DIR__).'/delta_reseller_transfer.php';
function moveAssert($b,$msg){if(!$b)throw new RuntimeException($msg);}
moveAssert(deltaSubscriptionName(['remark'=>'real','delta_display_name'=>'نام جدید'])==='نام جدید','alias');
moveAssert(deltaSubscriptionName(['remark'=>'real','delta_display_name'=>''])==='real','fallback');
moveAssert(deltaSubscriptionValidName('سلام 🌹')&&!deltaSubscriptionValidName("bad\nname"),'name validation');
moveAssert(deltaMoveMatch(['id'=>3,'panel_url'=>'https://x'],[['id'=>5,'panel_url'=>'https://x']],['id'])['id']===5,'map server');
moveAssert(deltaMoveMatch(['id'=>3,'panel_url'=>'https://x'],[['id'=>5,'panel_url'=>'https://x'],['id'=>6,'panel_url'=>'https://x']],['id'])===null,'ambiguity');
moveAssert(deltaMoveCost(['volume'=>0,'quota_charge_volume'=>99])===30.0,'existing bot quota rule');
moveAssert(deltaMoveCost(['volume'=>20,'quota_charge_volume'=>14])===14.0,'quota charge');
$moving=[['id'=>12,'uuid'=>'u12','remark'=>'Test12']];
foreach(['BUY_SUB','INCREASE_WALLET','DELTA_APP_BUY'] as $type){
    foreach(['pending','have_sent','send','need_admin'] as $state)
        moveAssert(!deltaMoveInvoiceBlocks(['type'=>$type,'state'=>$state],$moving,true),'unrelated invoice');
}
moveAssert(deltaMoveInvoiceBlocks(['type'=>'BUY_SUB','state'=>'quota_review'],$moving,true),'uncertain hold');
moveAssert(deltaMoveInvoiceBlocks(['type'=>'RENEW_ACCOUNT','state'=>'pending','plan_id'=>12],$moving,true),'linked renewal');
moveAssert(!deltaMoveInvoiceBlocks(['type'=>'RENEW_ACCOUNT','state'=>'pending','plan_id'=>13],$moving,true),'other service renewal');
moveAssert(!deltaMoveInvoiceBlocks(['type'=>'RENEW_ACCOUNT','state'=>'pending','plan_id'=>12],$moving,false),'child order ID independent');
moveAssert(deltaMoveInvoiceBlocks(['type'=>'PG_RENEW_VOLUME_12_3','state'=>'have_sent'],$moving,true),'linked increase');
moveAssert(deltaMoveInvoiceBlocks(['type'=>'RENEW_SCONFIG','state'=>'pending','description'=>'{"uuid":"u12","remark":"Test12"}'],$moving,false),'external identity across bots');
moveAssert(!deltaMoveInvoiceBlocks(['type'=>'RENEW_SCONFIG','state'=>'pending','description'=>'{"uuid":"other","remark":"other"}'],$moving,true),'unrelated external identity');
moveAssert(deltaMoveInvoiceBlocks(['type'=>'UNKNOWN','state'=>'pending'],$moving,true),'unknown type fails closed');
$pg=['id'=>343,'type'=>'pasarguard','panel_url'=>'https://192.0.2.1:443','username'=>'mother','password'=>'secret','sub_base_url'=>'https://sub.example','security'=>'tls'];
$a=array_replace($pg,['id'=>1,'username'=>'child1','password'=>'one','sub_base_url'=>'https://other.example']);
$b=array_replace($pg,['id'=>2,'username'=>'child2','password'=>'two']);
$bad=array_replace($b,['id'=>3,'panel_url'=>'https://192.0.2.1:444']);
moveAssert(count(deltaMovePanelCandidates($pg,[$a,$b,$bad]))===2,'same IP different credentials/sub domain');
try{deltaMoveSelectPanel($pg,[$a,$b],[]);throw new RuntimeException('missing choice');}catch(DeltaMoveChoice $e){moveAssert($e->source===343&&$e->targets===[1,2],'explicit choice');}
moveAssert(deltaMoveSelectPanel($pg,[$a,$b],[343=>2])['id']===2,'selected panel');
try{deltaMoveSelectPanel($pg,[$a,$b],[343=>3]);throw new RuntimeException('invalid choice accepted');}catch(DeltaMoveBlocked $e){}
$plan=['id'=>20,'type'=>'pasarguard','server_id'=>2,'volume'=>30,'days'=>30,'quota_charge_volume'=>12,'acount'=>100,'custom_sni'=>'{"group_ids":[1],"other":"x"}'];
$target=array_replace($plan,['id'=>25,'acount'=>7,'custom_sni'=>'{"other":"x","group_ids":[2]}']);
moveAssert(deltaMovePlanMatch($plan,[$target])['id']===25,'group and stock can differ');
moveAssert(deltaMovePlanMatch($plan,[array_replace($target,['volume'=>40])])===null,'volume must match');
moveAssert(deltaMovePlanMatch($plan,[array_replace($target,['quota_charge_volume'=>13])])===null,'quota must match');
moveAssert(deltaMovePlanMatch($plan,[array_replace($target,['custom_sni'=>'{"group_ids":[2],"other":"y"}'])])===null,'non-group settings must match');
moveAssert(deltaMovePlanMatch($plan,[$target,array_replace($target,['id'=>26])])===null,'ambiguous relaxed plan blocked');
moveAssert(deltaMovePgResponseHasUser(['username'=>'r1'],'r1'),'direct user');
moveAssert(deltaMovePgResponseHasUser(['items'=>[['username'=>'r1']]],'r1'),'wrapped user');
moveAssert(!deltaMovePgResponseHasUser(['detail'=>'not found'],'r1')&&!deltaMovePgResponseHasUser(['username'=>'r2'],'r1'),'wrong remote user blocked');
try{deltaMoveVerifyRemote([['panel'=>$b,'orders'=>[['id'=>1,'remark'=>'r1']]]],fn()=>false);throw new RuntimeException('failed remote check accepted');}catch(DeltaMoveBlocked $e){}
echo "DELTA_RESELLER_TRANSFER_UNIT_OK\n";

moveAssert(deltaServerDeleteAllowed(12,12,12,0),'primary can delete');
moveAssert(deltaServerDeleteAllowed(13,13,12,'1'),'registered admin can delete without undefined legacy permissions');
moveAssert(!deltaServerDeleteAllowed(13,13,12,0),'ordinary user cannot delete');
moveAssert(!deltaServerDeleteAllowed(13,13,12,1,['servers'=>false]),'explicit denial honored');
moveAssert(!deltaServerDeleteAllowed(12,-100,12,1),'private chat required');


$generated=[];
for($i=0;$i<500;$i++){
    $r=deltaServiceRemark('p1p');
    moveAssert(preg_match('/^p1p-\d{5}$/D',$r)===1&&!isset($generated[$r]),'generated remark');
    $generated[$r]=true;
}
moveAssert(preg_match('/^p1p-1234567890-\d{5}$/D',deltaServiceRemark('p1p',1234567890))===1,'user-based remark');
moveAssert(strlen(deltaServiceRemark(str_repeat('x',60),1234567890))<=32,'username length');
$draws=[12345,23456];$draw=function()use(&$draws){return array_shift($draws);};
$short=deltaServiceRemark('collision-test',null,fn($v)=>$v==='collision-test-12345',$draw);
moveAssert($short==='collision-test-23456','local collision regenerates exactly five digits');
$attempts=[];$firstName=deltaServiceRemark('sa');
$remark=$firstName;
$result=deltaServiceCreateWithRemarkRetry(function($name)use(&$attempts){
    $attempts[]=$name;
    return count($attempts)<3?(object)['success'=>false,'msg'=>'User already exists']:(object)['success'=>true];
},$remark);
moveAssert($result->success&&count(array_unique($attempts))===3&&$remark===$attempts[2],'remote duplicate retry produces a distinct name');
foreach($attempts as $n)moveAssert(preg_match('/^sa-[1-9]\d{4}$/D',$n)===1,'retry never appends digits');
$named='explicit-customer-name';$manualAttempts=0;
$result=deltaServiceCreateWithRemarkRetry(function($name)use(&$manualAttempts){$manualAttempts++;return (object)['success'=>false,'msg'=>'User already exists'];},$named);
moveAssert(!$result->success&&$manualAttempts===1&&$named==='explicit-customer-name','explicit manual name not renamed');
$unknown=deltaServiceRemark('p1p');$calls=0;
$result=deltaServiceCreateWithRemarkRetry(function($name)use(&$calls){$calls++;return (object)['success'=>false,'msg'=>'network timeout'];},$unknown);
moveAssert(!$result->success&&$calls===1,'no retry after uncertain network outcome');
$ownerRemark=deltaServiceRemark('p1p',1234567890);$ownerRetry=deltaServiceRemarkRetry($ownerRemark);
moveAssert($ownerRetry!==$ownerRemark&&preg_match('/^p1p-1234567890-[1-9]\d{4}$/D',$ownerRetry)===1,'owner mode retained on retry');
echo "DELTA_REMARK_FIVE_DIGIT_RETRY_OK\n";

$sub='/sub/abcdefghijklmnop012345';
moveAssert(deltaPgSameSubscription('https://old.example'.$sub,'https://new.example'.$sub),'same token different public host');
moveAssert(!deltaPgSameSubscription('https://old.example'.$sub,'https://new.example/sub/differenttoken012345'),'different token rejected');
moveAssert(!deltaPgSameSubscription('','')&&!deltaPgSameSubscription('/sub','/sub'),'empty or generic token rejected');
moveAssert(deltaPgRemoteSubscription(['items'=>[['username'=>'r1','subscription_url'=>$sub]]],'r1')===$sub,'exact wrapped remote identity');
moveAssert(deltaPgRemoteSubscription(['username'=>'other','subscription_url'=>$sub],'r1')===null,'wrong username not accepted');
moveAssert(deltaPgRemoteSubscription(['username'=>'r1','subscription_url'=>$sub,'sub_link'=>'/sub/anotherlongtoken123'],'r1')===null,'conflicting token fields rejected');
echo "DELTA_PG_IDENTITY_UNIT_OK\n";


function pgFixtureToken($version,$id,$iat,$legacy=false){
    $payload=rtrim(strtr(base64_encode($version.','.$id.','.$iat),'+/','-_'),'=');
    return '/sub/'.$payload.($legacy?str_repeat('a',10):'.'.str_repeat('b',43));
}
$first=pgFixtureToken('v3',8670,1788795775);
$regenerated=pgFixtureToken('v3',8670,1796580000);
$other=pgFixtureToken('v3',12340,1792442588);
moveAssert(deltaPgSubscriptionUserId($first)==='8670','stable v3 user ID');
moveAssert(deltaPgSameSubscription($first,$regenerated),'regenerated token accepted for same ID');
moveAssert(!deltaPgSameSubscription($first,$other),'reused username with different ID rejected');
moveAssert(deltaPgSameSubscription(pgFixtureToken('v2',8670,1788795775,true),$regenerated),'v2 to v3 stable ID');
moveAssert(deltaPgRemoteSubscription(['username'=>'r1','id'=>12340,'subscription_url'=>$first],'r1')===null,'remote ID inconsistent with token blocked');
moveAssert(deltaPgRemoteSubscription(['username'=>'r1','id'=>8670,'subscription_url'=>$regenerated],'r1')===$regenerated,'remote ID consistent');
moveAssert(deltaPgSubscriptionUserId('/sub/not-a-valid-user-token')===null,'malformed token rejected');
$panelKey=hash('sha256','pasarguard').'|https://192.0.2.1:443';
moveAssert(count(array_intersect(deltaMoveIdentity(['server_id'=>343,'remark'=>'r1','uuid'=>'u1','token'=>$first],[343=>$panelKey]),deltaMoveIdentity(['server_id'=>343,'remark'=>'r2','uuid'=>'u2','token'=>$regenerated],[343=>$panelKey])))===1,'same panel user ID duplicate even with different token and remark');
echo "DELTA_PG_STABLE_ID_UNIT_OK\n";


$group=[8670=>['id'=>22583,'remark'=>'r1','token'=>$first],12340=>['id'=>25338,'remark'=>'r2','token'=>$other]];
$row1=['id'=>8670,'username'=>'r1','subscription_url'=>$regenerated];
$row2=['id'=>12340,'username'=>'r2','subscription_url'=>$other];
moveAssert(deltaMovePgBulkMatches(['users'=>[$row1,$row2]],$group)===[22583=>true,25338=>true],'bulk verifies both stable IDs');
moveAssert(deltaMovePgBulkMatches(['users'=>[$row1]],$group)===[22583=>true],'partial bulk never verifies omitted order');
moveAssert(deltaMovePgBulkMatches(['users'=>[$row1,array_replace($row2,['username'=>'r1'])]],$group)===[22583=>true],'wrong remark blocked');
moveAssert(deltaMovePgBulkMatches(['users'=>[$row1,array_replace($row2,['subscription_url'=>$first])]],$group)===[22583=>true],'wrong token blocked');
moveAssert(deltaMovePgBulkMatches(['users'=>[$row1,$row1]],$group)===null,'duplicate ID bulk rejected');
moveAssert(deltaMovePgBulkMatches(['users'=>[array_replace($row1,['id'=>42])]],$group)===null,'unfiltered bulk rejected');
moveAssert(deltaMovePgBulkMatches(['detail'=>'not found'],$group)===null,'unsupported bulk endpoint rejected');
echo "DELTA_PG_BULK_IDENTITY_UNIT_OK\n";

// The first row can have the same remark but belong to another customer.
$collision=array_replace($row2,['username'=>'r1']);
$verified=deltaPgMutationUserFromResponse(['users'=>[$collision,$row1]],'r1',$first);
moveAssert(is_object($verified)&&(string)$verified->id==='8670','mutation picks the stored ID even when name is reused');
moveAssert(deltaPgMutationUserFromResponse($row1,'r1',$first)->id===8670,'direct ID response accepted');
moveAssert(deltaPgMutationUserFromResponse(['data'=>['user'=>$row1]],'r1',$first)->id===8670,'wrapped ID response accepted');
moveAssert(deltaPgMutationUserFromResponse($collision,'r1',$first)===null,'only other customer exists: block mutation');
moveAssert(deltaPgMutationUserFromResponse(['users'=>[$row1,$row1]],'r1',$first)===null,'ambiguous repeated ID blocked');
moveAssert(deltaPgMutationUserFromResponse(array_replace($row1,['subscription_url'=>$other]),'r1',$first)===null,'remote token mismatch blocked');
moveAssert(deltaPgMutationUserFromResponse(array_replace($row1,['username'=>'r2']),'r1',$first)===null,'wrong name blocked');
moveAssert(deltaPgMutationUserFromResponse(['id'=>8670,'username'=>'r1'],'r1',$first)===null,'missing remote credential blocked');
moveAssert(deltaPgMutationUserFromResponse($row1,'r1','/sub/invalid')===null,'invalid local credential blocked');
$legacy=['id'=>8670,'username'=>'r1','subscription_url'=>'/sub/opaque-legacy-token-abc123'];
moveAssert(deltaPgMutationUserFromResponse($legacy,'r1',$legacy['subscription_url'])->id===8670,'legacy exact subscription verifies numeric ID');
moveAssert(deltaPgMutationUserFromResponse($legacy,'r1','/sub/other-legacy-token-abc123')===null,'legacy wrong token blocked');
moveAssert(deltaPgMutationUserFromResponse(['users'=>[$legacy,$legacy]],'r1',$legacy['subscription_url'])===null,'duplicate legacy candidates rejected');
echo "DELTA_PG_MUTATION_ID_UNIT_OK\n";

require_once dirname(__DIR__).'/delta_renewal_support.php';
moveAssert(deltaRenewStoredCredential(['token'=>'','link'=>json_encode([$first])])===$first,'old link column recovers credential');
moveAssert(deltaRenewStoredCredential(['token'=>$first,'link'=>json_encode([$other])])===null,'conflicting order credentials rejected');
moveAssert(deltaRenewStoredCredential(['token'=>basename($first)])==='/sub/'.basename($first),'bare stored token');
moveAssert(deltaRenewDirectUser((object)['id'=>8670,'username'=>'r1'],'r1',$first)!==null,'exact ID read when link omitted');
moveAssert(deltaRenewDirectUser((object)$collision,'r1',$first)===null,'different owner blocked');
moveAssert(deltaRenewDirectUser((object)['id'=>8670,'username'=>'r1','subscription_url'=>$other],'r1',$first)===null,'direct contradiction blocked');
moveAssert(deltaRenewDirectUser((object)['id'=>8670,'username'=>'r1'],'r1',$legacy['subscription_url'])===null,'opaque requires exact remote proof');
foreach(['PasarGuard login failed: timeout','خطا در تمدید پاسارگارد','خطای پنل پاسارگاد','PASARGUARD HTTP 405','Pasar Guard API error'] as $msg){
    foreach(['answerCallbackQuery'=>'text','editMessageText'=>'text','sendMessage'=>'text','sendPhoto'=>'caption'] as $method=>$field){
        $out=deltaPublicServicePayload($method,[$field=>$msg,'reply_markup'=>'keep']);
        moveAssert($out['reply_markup']==='keep'&&$out[$field]!==''&&!preg_match('/پاسار|pasar/i',$out[$field]),'neutral message '.$method);
    }
}
moveAssert(deltaPublicServicePayload('sendMessage',['text'=>'https://pasarguard.example/sub/abc'])['text']==='https://pasarguard.example/sub/abc','preserve delivered URL');
echo "DELTA_RENEWAL_LOOKUP_AND_PUBLIC_ERRORS_OK\n";
