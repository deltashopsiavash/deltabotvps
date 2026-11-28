<?php
// Presentation only: existing checkout callbacks retain their original checks.
function deltaMainMenuFixedCallbacks(): array {
    return ['deltaConfigShop','dar_home','myInfo'];
}
function deltaMainMenuIsSortable(string $cb,bool $child): bool {
    return $cb!=='' && $cb!=='deltach' && $cb!=='managePanel' &&
        ($child || !in_array($cb,deltaMainMenuFixedCallbacks(),true));
}
function deltaMainMenuGroupedRows(array $rows,array $labels,bool $showApp): array {
    $hide=['buySubscription','mySubscriptions','agentOneBuy','agentMuchBuy','agentConfigsList','increaseMyWallet','deltaPendingOrders','myInfo','deltaConfigShop','dar_home'];
    $pinned=[[['text'=>$labels['delta_config_shop'],'callback_data'=>'deltaConfigShop','style'=>'success']]];
    if($showApp)$pinned[]=[['text'=>$labels['delta_app_shop'],'callback_data'=>'dar_home','style'=>'success']];
    $pinned[]=[['text'=>$labels['my_info'],'callback_data'=>'myInfo','style'=>'success']];
    foreach($rows as $row){
        if(!is_array($row))continue;
        $keep=array_values(array_filter($row,static fn($btn)=>is_array($btn)&&!in_array($btn['callback_data']??'',$hide,true)));
        if($keep)$pinned[]=$keep;
    }
    return $pinned;
}
function deltaConfigShopRows(array $labels,array $states,array $user,bool $privileged,bool $swap): array {
    $buy=($states['sellState']??'off')==='on'||$privileged;
    $agent=($states['agencyState']??'off')==='on'&&(int)($user['is_agent']??0)===1;
    $rows=[];
    if($agent){
        if($buy){
            $rows[]=[['text'=>$labels['agent_one_buy'],'callback_data'=>'agentOneBuy']];
            $rows[]=[['text'=>$labels['agent_much_buy'],'callback_data'=>'agentMuchBuy']];
        }
        $rows[]=[['text'=>$labels['my_subscriptions'],'callback_data'=>'agentConfigsList']];
    }else{
        if($buy)$rows[]=[['text'=>$labels['buy_subscriptions'],'callback_data'=>'buySubscription']];
        $rows[]=[['text'=>$labels['my_subscriptions'],'callback_data'=>'mySubscriptions']];
        if($swap&&count($rows)===2)$rows=array_reverse($rows);
    }
    $rows[]=[['text'=>$labels['back_to_main']??'بازگشت به منوی اصلی','callback_data'=>'mainMenu']];
    return $rows;
}
