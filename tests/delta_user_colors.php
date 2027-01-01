<?php
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../delta_main_menu.php';
require_once __DIR__.'/../delta_user_colors.php';
function duMust($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
function deltaMainMenuCurrentChoices(){return [
    ['id'=>'deltaConfigShop','title'=>'خرید'],['id'=>'managePanel','title'=>'مدیریت'],['id'=>'rt:a:home','title'=>'ادمین تست']
];}
duMust(count(duItems('main'))===1,'admin entry in list');
$rows=[
    [['text'=>'خرید','callback_data'=>'deltaConfigShop'],['text'=>'مدیریت','callback_data'=>'managePanel']],
    [['text'=>'پلن','callback_data'=>'selectPlan7_2_normal','style'=>'primary']],
    [['text'=>'کپی','copy_text'=>['text'=>'example'],'icon_custom_emoji_id'=>'123']],
    [['text'=>'بازگشت','callback_data'=>'mainMenu','style'=>'danger']]
];
$original=$rows;
$duPrefs=[];duApply($rows);
duMust($rows===$original,'unexpected default');
$duPrefs=[duKey('group:all')=>'danger',duKey('group:plans')=>'success',
    duKey('cb:deltaConfigShop')=>'primary',duKey('group:back')=>'default',duLabelKey('کپی')=>'success'];
duApply($rows);
duMust($rows[0][0]['style']==='primary' && !isset($rows[0][1]['style']),'main');
duMust($rows[1][0]['style']==='success','group');
duMust($rows[2][0]['style']==='success' && $rows[2][0]['copy_text']===['text'=>'example'] && $rows[2][0]['icon_custom_emoji_id']==='123','copy');
duMust(!isset($rows[3][0]['style']),'theme');
$duPrefs[duSpecificKey($rows[1][0])]='danger';
$rows[1][0]['text']='new price';
duApply($rows);
duMust($rows[1][0]['style']==='danger','plan');
$menu=[[duButton('رنگ','home')]];
$admin=$menu;duApply($admin);
duMust($admin===$menu,'admin changed');
function smartSendOrEdit($mid,$text,$markup){
    global $lastKeys;
    $lastKeys=$markup['inline_keyboard'];
    foreach($lastKeys as $row)foreach($row as $b)duMust(strlen($b['callback_data'])<=64,'oversized callback');
}
$duLabels=[];
duShow('groups',0);
duShow('main',0,duKey('cb:deltaConfigShop'));
duMust(count($lastKeys)===6,'color choices');
$duPrefs=[duKey('invoice:ok')=>'success',duKey('invoice:wallet')=>'default',
    duKey('invoice:card')=>'default',duKey('invoice:back')=>'primary'];
duShow('invoice',0);
duApply($lastKeys);
foreach($lastKeys as $row){
    $button=$row[0];
    if(!str_starts_with($button['callback_data'],'du:pick:invoice:'))continue;
    $key=substr($button['callback_data'],-20);
    $expected=$duPrefs[$key]??'default';
    duMust(($button['style']??'default')===$expected,'invoice preview mismatch');
}
duShow('invoice',0,duKey('invoice:ok'));
duApply($lastKeys);
duMust($lastKeys[1][0]['style']==='success' && !isset($lastKeys[3][0]['style']),'palette swatches');
echo "User button colors OK\n";
