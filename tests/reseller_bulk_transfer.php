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
echo "DELTA_RESELLER_TRANSFER_UNIT_OK\n";
