<?php
require_once dirname(__DIR__).'/delta_reseller_transfer.php';
require_once dirname(__DIR__).'/delta_reseller_admins.php';
function raAssert($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
raAssert(deltaRaId('123456789')===123456789,'id');
raAssert(deltaRaId('0')===null&&deltaRaId('123abc')===null&&deltaRaId('9999999999999999')===null,'invalid IDs');
$isChildBot=false;$from_id=123;$admin=123;$chat_id=123;$mainDbName='mother';$dbName='mother';
raAssert(deltaRaAllowed(),'mother owner');
$isChildBot=true;raAssert(!deltaRaAllowed(),'child denied');$isChildBot=false;
$chat_id=-1;raAssert(!deltaRaAllowed(),'group denied');$chat_id=123;
$admin=999;raAssert(!deltaRaAllowed(),'secondary admin denied');$admin=123;
$dbName='other';raAssert(!deltaRaAllowed(),'foreign database denied');
echo "DELTA_RESELLER_ADMIN_ACCESS_OK\n";
