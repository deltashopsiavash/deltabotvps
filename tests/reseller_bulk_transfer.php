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
echo "DELTA_RESELLER_TRANSFER_UNIT_OK\n";
