<?php
require_once __DIR__.'/../delta_main_menu.php';
function must($v,$message){if(!$v)throw new RuntimeException($message);}
$labels=['delta_config_shop'=>'Config','delta_app_shop'=>'Delta','my_info'=>'Profile','buy_subscriptions'=>'Buy','my_subscriptions'=>'Mine','agent_one_buy'=>'One','agent_much_buy'=>'Many','back_to_main'=>'Back'];
$btn=static fn($cb)=>['text'=>$cb,'callback_data'=>$cb];
$old=[[$btn('buySubscription'),$btn('mySubscriptions')],[$btn('inviteFriends'),$btn('myInfo')],[$btn('increaseMyWallet')],[$btn('deltaPendingOrders')],[$btn('agentOneBuy'),$btn('agentMuchBuy')],[$btn('agentConfigsList')],[$btn('specialOfferToday')],[$btn('managePanel')]];
$flatten=static fn($rows)=>array_column(array_merge(...$rows),'callback_data');
$on=deltaMainMenuGroupedRows($old,$labels,true);
must($flatten($on)===['deltaConfigShop','dar_home','myInfo','inviteFriends','specialOfferToday','managePanel'],'pinned rows/order');
must(count($on[0])===1&&count($on[1])===1&&count($on[2])===1,'full-width rows');
must($flatten(deltaMainMenuGroupedRows($old,$labels,false))===['deltaConfigShop','myInfo','inviteFriends','specialOfferToday','managePanel'],'hidden app');
$labels['delta_config_shop']='Renamed config';$labels['delta_app_shop']='Renamed app';
$renamed=deltaMainMenuGroupedRows($old,$labels,true);
must($renamed[0][0]['text']==='Renamed config'&&$renamed[1][0]['text']==='Renamed app','renaming');
must($flatten(deltaConfigShopRows($labels,['sellState'=>'on'],[],false,false))===['buySubscription','mySubscriptions','mainMenu'],'normal store');
must($flatten(deltaConfigShopRows($labels,['sellState'=>'off'],[],false,false))===['mySubscriptions','mainMenu'],'no sales bypass');
must($flatten(deltaConfigShopRows($labels,['sellState'=>'on','agencyState'=>'on'],['is_agent'=>1],false,false))===['agentOneBuy','agentMuchBuy','agentConfigsList','mainMenu'],'agent routes');
must(!deltaMainMenuIsSortable('myInfo',false)&&deltaMainMenuIsSortable('myInfo',true)&&!deltaMainMenuIsSortable('dar_home',false),'fixed mother only');
$admin=file_get_contents(__DIR__.'/../delta_app_admin.php');
must(str_contains($admin,"\$input==='/buy'")&&str_contains($admin,"\$cb==='dar_home'")&&!str_contains($admin,'deltaAppMenuState'),'visibility does not gate command');
$botSource=file_get_contents(__DIR__.'/../bot.php');
$expectedTitle='🌐 خدمات کانفیگ تمامی سیستم‌عامل‌ها\n\nلطفاً گزینه موردنظر را انتخاب کنید:';
must(str_contains($botSource,'"'.$expectedTitle.'"')&&!str_contains($botSource,"'".$expectedTitle."'"),'config menu must render newline escapes');
// Check the actual menu assembly, not merely the grouped-menu helper.
$configSource=file_get_contents(__DIR__.'/../config.php');
$menuStart=strpos($configSource,'function getMainKeys(){');
$menuEnd=strpos($configSource,'function getAgentKeys(){',$menuStart);
must($menuStart!==false&&$menuEnd!==false,'main menu source found');
$menuSource=substr($configSource,$menuStart,$menuEnd-$menuStart);
$offerPin=strpos($menuSource,'array_unshift($mainKeys, $todayOfferRow)');
$grouping=strpos($menuSource,'deltaMainMenuGroupedRows(');
$festival=strpos($menuSource,'array_unshift($mainKeys,$bfRow)');
$charity=strpos($menuSource,'charityBuildMainMenuRows()');
must($offerPin!==false&&$grouping!==false&&$festival!==false&&$charity!==false&&$offerPin>max($grouping,$festival,$charity),'offer is first after all menu grouping and campaigns');
must(substr_count($menuSource,'array_unshift($mainKeys, $todayOfferRow)')===1,'offer pinned only once');
must(strpos($menuSource,'array_splice($mainKeys,1,0,[$todayNotifyRow])')>$offerPin,'reminder immediately beneath offer');
$offerStart=strpos($botSource,"if(\$data==='specialOfferToday'){");
$offerEnd=strpos($botSource,"if(preg_match('/^specialOfferBuy",$offerStart);
must($offerStart!==false&&$offerEnd!==false,'customer offer source found');
$offerSource=substr($botSource,$offerStart,$offerEnd-$offerStart);
foreach(['روند فروش واقعی','specialOfferProgressBar','خرید موفق:','در حال رزرو:','آماده خرید:'] as $hidden)
    must(!str_contains($offerSource,$hidden),'customer sales statistic hidden: '.$hidden);
must(str_contains($offerSource,'تعداد باقی‌مانده: ".(int)$offer[\'available_remaining\']'),'only currently purchasable stock is shown');
must(str_contains($offerSource,"specialOfferUserLimitInfo(")&&str_contains($offerSource,"specialOfferBuy"),'customer purchase controls retained');
echo "DELTA_MAIN_MENU_OK\n";
