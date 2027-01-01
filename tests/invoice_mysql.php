<?php
// Executed inside the disposable quota fixture after its wallet checks.
require_once dirname(__DIR__).'/delta_invoice.php';
function npvPlanIsLockedPasarguard($p){return false;}
function getPlanQuotaChargeVolume($p,$n){return $n*30;}
function getResellerPlanQuotaChargeVolume($p,$n){return $n*30;}
function userCanBuyVolume($uid,$size,&$err,$reseller){return $size===$reseller && $size<=150;}
function deltaDiscountAllowedForUser($code,$uid){return $uid===7;}
function xuiResolvePayAccountCount($p){return max(1,(int)$p['agent_count']);}
deltaInvoiceSchema($connection);
$connection->query('ALTER TABLE pays ADD agent_count INT DEFAULT 0, ADD plan_id INT DEFAULT 88, ADD special_offer_id INT DEFAULT 0');
$connection->query('ALTER TABLE server_plans ADD active INT DEFAULT 1, ADD inbound_id INT DEFAULT 1, ADD acount INT DEFAULT 5');
$connection->query('INSERT INTO server_plans(id,volume) VALUES(88,30)');
$connection->query("CREATE TABLE discounts(id INT PRIMARY KEY,hash_id VARCHAR(30),amount INT,type VARCHAR(30),expire_date INT,expire_count INT,can_use INT,used_by TEXT) ENGINE=InnoDB");
$connection->query("INSERT INTO discounts VALUES(1,'sample',500,'fixed',0,1,1,NULL)");
$connection->query("INSERT INTO pays(hash_id,user_id,type,state,price) VALUES('cart',7,'BUY_SUB','pending',12000)");
$id=$connection->insert_id;
$s=['unit'=>12000,'base'=>15000,'qty'=>1,'discount'=>true,'closed'=>false,'direct'=>true,'method'=>'','name'=>'plan','volume'=>30,'days'=>30,'desc'=>'','tail'=>[],'gateways'=>[]];
$initial=$s;
deltaQuotaExec($connection,'INSERT INTO delta_invoice_ui(pay_id,snapshot,created_at) VALUES(?,?,?)','isi',$id,json_encode($s),time());
$methods=deltaInvoiceMethods(['walletState'=>'on','cartToCartState'=>'on']);
$change=fn($r,$a,$u=7,$code=null)=>deltaInvoiceChange($connection,$u,$id,$r,$a,$methods,$code);
qreject(fn()=>$change(0,'minus'),'below one');
qreject(fn()=>$change(0,'ok'),'missing payment choice');
qreject(fn()=>$change(0,'plus',9),'wrong owner');
for($i=0;$i<4;$i++)[$p,$s]=$change($i,'plus');
qcheck((int)$p['agent_count']===5 && (int)$p['price']===60000,'five subscriptions');
qreject(fn()=>$change(4,'plus'),'above five');
qreject(fn()=>$change(3,'minus'),'stale revision');
qreject(fn()=>$change(4,'wallet'),'insufficient wallet');
$change(4,'code',7,'sample');
qreject(fn()=>$change(5,'code',7,'sample'),'duplicate coupon');
[$p,$s]=$change(5,'minus');
qcheck((int)$p['price']===47500 && (int)$p['agent_count']===4,'coupon once per invoice');
[$body,$rows]=deltaInvoiceView($s,$id,6,50000,'PLAN-NAME FINAL-PRICE WALLET-AFTER',$methods);
qcheck(str_contains($body,'47,500') && str_contains($body,'2,500') && str_contains($body,'4 عدد'),'summary');
qcheck(count($rows)===2 && count($rows[0])===3 && $rows[1][0]['text']===$methods['card'] && $rows[1][1]['text']===$methods['wallet'],'direct controls');
[$p,$confirm]=$change(6,'wallet');
qcheck(!$confirm['closed'] && $confirm['confirmWallet'],'multiple wallet needs confirmation');
[$prompt,$buttons]=deltaInvoiceView($confirm,$id,7,50000,'PLAN-NAME',$methods);
qcheck(str_contains($prompt,'47,500') && str_contains($prompt,'4 اشتراک') && $buttons[0][0]['text']==='تأیید پرداخت','confirmation details');
qreject(fn()=>$change(7,'plus'),'quantity locked during confirmation');
[$p,$s]=$change(7,'back');
qreject(fn()=>$change(7,'ok'),'stale confirmation');
qreject(fn()=>$change(8,'ok'),'cancelled confirmation');
[,$card]=$change(8,'card');
qcheck($card['closed'] && $card['method']==='card','direct card for multiple subscriptions');
qreject(fn()=>$change(8,'card'),'duplicate card');
qreject(fn()=>$change(9,'minus'),'editing locked invoice');
$reset=function($snapshot)use($connection,$id){
    deltaQuotaExec($connection,'UPDATE delta_invoice_ui SET snapshot=?,rev=0 WHERE pay_id=?','si',json_encode($snapshot),$id);
    deltaQuotaExec($connection,'UPDATE pays SET price=12000,agent_count=0 WHERE id=?','i',$id);
};
$reset($initial);
[,$single]=$change(0,'wallet');
qcheck($single['closed'] && $single['method']==='wallet','direct single wallet');
qreject(fn()=>$change(0,'wallet'),'duplicate single wallet');
$reset($initial);
$change(0,'plus');
$change(1,'wallet');
[,$multi]=$change(2,'ok');
qcheck($multi['closed'] && $multi['method']==='wallet','confirmed multiple wallet');
qreject(fn()=>$change(2,'ok'),'duplicate confirmation');
unset($initial['direct']);
$reset($initial);
[,$legacy]=$change(0,'wallet');
qcheck(!$legacy['closed'] && $legacy['direct'],'old keyboard must not charge');
qcheck(deltaInvoiceTotal(['unit'=>12000,'qty'=>3,'percent'=>true,'coupon'=>10])===32400,'percentage recalculation');
require_once dirname(__DIR__).'/delta_main_menu.php';
require_once dirname(__DIR__).'/delta_user_colors.php';
[,$singleCard]=$change(1,'card');
qcheck($singleCard['closed'] && $singleCard['method']==='card','direct single card');
$buttonValues=['invoice_ok'=>'ثبت سفارش','invoice_card'=>'واریز','invoice_wallet'=>'اعتبار'];
$buttonIconValues=['invoice_ok'=>'789123','invoice_card'=>'123456','invoice_wallet'=>'654321'];
$methods=deltaInvoiceMethods(['cartToCartState'=>'on','walletState'=>'on']);
$duPrefs=[duKey('invoice:card')=>'primary',duKey('invoice:wallet')=>'success',
    duKey('invoice:count')=>'danger',duKey('invoice:back')=>'success',duKey('invoice:plan')=>'default'];
$s['tail']=[[['text'=>'🔁 تغییر پلن','callback_data'=>'selectCategory1_2_none','style'=>'primary']],
    [['text'=>'بازگشت','callback_data'=>'mainMenu']]];
qcheck(count(duItems('invoice'))===12,'invoice palette');
foreach(['card','wallet'] as $k=>$method){
    $s['qty']=$k+1;
    $s['method']=$method;
    [,$keys]=deltaInvoiceView($s,$id,10+$k,50000,'PLAN-NAME FINAL-PRICE',$methods);
    duApply($keys);
    qcheck($keys[0][1]['style']==='danger' && $keys[1][0]['style']==='primary' && $keys[1][1]['style']==='success','stable colors');
    qcheck($keys[1][$k]['text']===$methods[$method] && $keys[1][$k]['icon_custom_emoji_id']===$buttonIconValues['invoice_'.$method],'selected method icon');
    qcheck(!isset($keys[2][0]['style']) && $keys[3][0]['style']==='success','invoice navigation overrides');
}
[,$buttons]=deltaInvoiceView($confirm,$id,12,50000,'PLAN-NAME',$methods);
qcheck($buttons[0][0]['text']==='ثبت سفارش' && $buttons[0][0]['icon_custom_emoji_id']==='789123'
    && $buttons[0][0]['callback_data']==="inv:$id:12:ok",'custom invoice confirmation');
$normal=$s['tail'];
duApply($normal);
qcheck($normal[0][0]['style']==='primary' && !isset($normal[1][0]['style']),'other menus unaffected');
echo "DELTA_INVOICE_PASS\n";
