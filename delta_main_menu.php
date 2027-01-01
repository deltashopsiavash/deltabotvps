<?php
// Presentation only: existing checkout callbacks retain their original checks.
function deltaMainMenuIsSortable(string $cb,bool $child=false): bool {
    return $cb!=='' && $cb!=='deltach';
}
function deltaMainMenuIdentity(array $button): string {
    $cb=(string)($button['callback_data']??'');
    // These callbacks vary with the campaign and whether this user subscribed.
    if(preg_match('/^specialOffer(?:Unnotify|Notify)\d+$/D',$cb))return 'specialOfferReminder';
    if(deltaMainMenuIsSortable($cb))return $cb;
    if($cb==='deltach')return '';
    if(!empty($button['url']))return 'url:'.hash('sha256',(string)$button['url']);
    return '';
}
function deltaMainMenuChoices(array $rows): array {
    $choices=[];
    foreach($rows as $row){
        if(!is_array($row))continue;
        foreach($row as $b){
            if(!is_array($b))continue;
            $id=deltaMainMenuIdentity($b);
            $title=trim((string)($b['text']??''));
            if($id===''||$title===''||isset($choices[$id]))continue;
            $choices[$id]=['id'=>$id,'title'=>$title];
        }
    }
    return array_values($choices);
}
function deltaMainMenuIds(array $choices): array {
    return array_values(array_column($choices,'id'));
}
function deltaMainMenuParseOrder(string $input,array $ids): ?array {
    $input=strtr(trim($input),[
        '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
    ]);
    if($input===''||!preg_match('/^[0-9\s,،;؛|]+$/uD',$input))return null;
    $parts=preg_split('/[\s,،;؛|]+/u',$input,-1,PREG_SPLIT_NO_EMPTY);
    if(count($parts)!==count($ids)||count($ids)===0)return null;
    $seen=[];$result=[];
    foreach($parts as $part){
        if(strlen($part)>9)return null;
        $n=(int)$part;
        if($n<1||$n>count($ids)||isset($seen[$n]))return null;
        $seen[$n]=true;
        $result[]=$ids[$n-1];
    }
    return $result;
}
// A flat list retains automatic columns. In a manual layout each line is a
// row, or a plus joins adjacent buttons in a comma-separated list.
function deltaMainMenuParseLayout(string $input,array $ids): ?array {
    $input=trim(str_replace(["\r\n","\r","＋"],["\n","\n","+"],$input));
    if(!str_contains($input,"\n") && !str_contains($input,'+')){
        $order=deltaMainMenuParseOrder($input,$ids);
        return $order===null?null:['order'=>$order,'rows'=>[]];
    }
    $input=preg_replace('/\h*\+\h*/u','+',$input);
    $lines=str_contains($input,"\n")?explode("\n",$input):preg_split('/[\h,،;؛|]+/u',$input);
    $widths=[];$numbers=[];
    foreach($lines as $line){
        $line=trim($line);
        if($line==='')continue;
        if(!preg_match('/^[0-9۰-۹٠-٩]+(?:(?:\+|[\h,،;؛|]+)[0-9۰-۹٠-٩]+){0,2}$/uD',$line))return null;
        $parts=preg_split('/[+\h,،;؛|]+/u',$line);
        $widths[]=count($parts);
        array_push($numbers,...$parts);
    }
    $order=deltaMainMenuParseOrder(implode(',',$numbers),$ids);
    if($order===null)return null;
    $rows=[];$offset=0;
    foreach($widths as $width){
        $rows[]=array_slice($order,$offset,$width);
        $offset+=$width;
    }
    return ['order'=>$order,'rows'=>$rows];
}

function deltaMainMenuManualRows(array $buttons,array $layout): array {
    // Resolve only currently visible buttons. A hidden partner leaves a single
    // button, never a placeholder or a button borrowed from the following row.
    $byId=[];$groups=[];
    foreach($buttons as $button){
        $id=deltaMainMenuIdentity($button);
        if($id!=='')$byId[$id]=$button;
    }
    foreach($layout as $i=>$line){
        if(!is_array($line)||count($line)>3)continue;
        foreach($line as $id)if(is_string($id)&&isset($byId[$id]))$groups[$id]=$i;
    }
    $out=[];$done=[];
    foreach($buttons as $button){
        $id=deltaMainMenuIdentity($button);
        if(!isset($groups[$id])){$out[]=[$button];continue;}
        $row=[];
        foreach($layout[$groups[$id]] as $key){
            if(is_string($key)&&isset($byId[$key])&&!isset($done[$key])){
                $row[]=$byId[$key];$done[$key]=true;
            }
        }
        if($row)$out[]=$row;
    }
    return $out;
}

function deltaMainMenuOrderIds(array $order): array {
    $clean=[];
    foreach($order as $id){
        if(!is_string($id)||$id===''||$id==='deltach')continue;
        // Accept previous saved concrete reminder callbacks as the stable ID.
        $id=deltaMainMenuIdentity(['callback_data'=>$id]);
        if($id!=='')$clean[$id]=true;
    }
    return array_keys($clean);
}
function deltaMainMenuMergeOrder(array $old,array $visibleOrder): array {
    // Preserve positions of disabled or role-specific buttons not in this edit.
    // The relative order of every visible button is exactly what the admin chose.
    $old=deltaMainMenuOrderIds($old);
    $visibleOrder=deltaMainMenuOrderIds($visibleOrder);
    $visibleSet=array_fill_keys($visibleOrder,true);
    $out=[];$i=0;
    foreach($old as $id){
        if(isset($visibleSet[$id])){
            if($i<count($visibleOrder))$out[]=$visibleOrder[$i++];
        }else $out[]=$id;
    }
    while($i<count($visibleOrder))$out[]=$visibleOrder[$i++];
    return array_values(array_unique($out));
}
function deltaMainMenuOrderedButtons(array $rows,array $order): array {
    $map=[];$unkeyed=[];
    foreach($rows as $row){
        if(!is_array($row))continue;
        foreach($row as $button){
            if(!is_array($button)||trim((string)($button['text']??''))==='')continue;
            $id=deltaMainMenuIdentity($button);
            if($id===''){$unkeyed[]=$button;continue;}
            if(!isset($map[$id]))$map[$id]=$button;
        }
    }
    $result=[];
    foreach(deltaMainMenuOrderIds($order) as $id){
        if(isset($map[$id])){
            $result[]=$map[$id];
            unset($map[$id]);
        }
    }
    foreach($map as $button)$result[]=$button;
    return array_merge($result,$unkeyed);
}
function deltaMainMenuReflow(array $rows,array $order,int $cols): array {
    // Legacy/raw layout before the grouped mother menu is assembled.
    return array_chunk(deltaMainMenuOrderedButtons($rows,$order),max(1,min(3,$cols)));
}
function deltaMainMenuApplyOrder(array $rows,array $order,int $cols,bool $child): array {
    $layout=$order['rows']??[];
    $order=deltaMainMenuOrderIds($order['order']??$order);
    // Keep the former app slot in existing custom layouts.
    if(!$child && !in_array('deltaMyServices',$order,true)){
        $slot=array_search('dar_home',$order,true);
        if($slot!==false)$order[$slot]='deltaMyServices';
        elseif(($shop=array_search('deltaConfigShop',$order,true))!==false)
            array_splice($order,$shop+1,0,['deltaMyServices']);
    }
    // Daily offer remains first by default, including new campaigns after a
    // custom order was saved; explicitly ordering it overrides that default.
    $explicitOffer=in_array('specialOfferToday',$order,true);
    if(!$explicitOffer)array_unshift($order,'specialOfferToday');
    if(!in_array('specialOfferReminder',$order,true)){
        $index=array_search('specialOfferToday',$order,true);
        array_splice($order,$index+1,0,['specialOfferReminder']);
    }
    $buttons=deltaMainMenuOrderedButtons($rows,$order);
    if(is_array($layout)&&$layout)return deltaMainMenuManualRows($buttons,$layout);
    $wide=['specialOfferToday','specialOfferReminder','bfLanding','charityCampaign','charityProofs','managePanel','deltaPendingOrders'];
    if(!$child)$wide=array_merge($wide,['deltaConfigShop','deltaMyServices','myInfo']);
    $cols=max(1,min(3,$cols));
    $result=[];$row=[];
    foreach($buttons as $button){
        if(in_array(deltaMainMenuIdentity($button),$wide,true)){
            if($row){$result[]=$row;$row=[];}
            $result[]=[$button];
            continue;
        }
        $row[]=$button;
        if(count($row)===$cols){$result[]=$row;$row=[];}
    }
    if($row)$result[]=$row;
    return $result;
}
function deltaMainMenuIsCustomSetting(string $type): bool {
    return str_starts_with($type,'MAIN_BUTTONS')&&$type!=='MAIN_BUTTONS_ORDER'&&strlen($type)>12;
}
function deltaMainMenuGroupedRows(array $rows,array $labels): array {
    $hide=['buySubscription','mySubscriptions','agentOneBuy','agentMuchBuy','agentConfigsList','increaseMyWallet','deltaPendingOrders','myInfo','deltaConfigShop','dar_home','deltaMyServices'];
    $pinned=[[['text'=>$labels['delta_config_shop'],'callback_data'=>'deltaConfigShop','style'=>'success']]];
    $pinned[]=[['text'=>$labels['delta_my_services']??'📦 سرویس‌های من','callback_data'=>'deltaMyServices','style'=>'primary']];
    $pinned[]=[['text'=>$labels['my_info'],'callback_data'=>'myInfo','style'=>'success']];
    foreach($rows as $row){
        if(!is_array($row))continue;
        $keep=array_values(array_filter($row,static fn($btn)=>is_array($btn)&&!in_array($btn['callback_data']??'',$hide,true)));
        if($keep)$pinned[]=$keep;
    }
    return $pinned;
}
function deltaConfigShopRows(array $labels,array $states,array $user,bool $privileged,bool $swap=false): array {
    $buy=($states['sellState']??'off')==='on'||$privileged;
    $agent=($states['agencyState']??'off')==='on'&&(int)($user['is_agent']??0)===1;
    $rows=[];
    if($agent){
        if($buy){
            $rows[]=[['text'=>$labels['agent_one_buy'],'callback_data'=>'agentOneBuy']];
            $rows[]=[['text'=>$labels['agent_much_buy'],'callback_data'=>'agentMuchBuy']];
        }
    }elseif($buy){
        $rows[]=[['text'=>$labels['buy_subscriptions'],'callback_data'=>'buySubscription']];
    }
    if($buy && ($states['deltaAppMenuState']??'on')==='on'){
        $rows[]=[['text'=>$labels['delta_app_shop'],'callback_data'=>'dar_home','style'=>'success']];
    }
    $rows[]=[['text'=>$labels['back_to_main']??'بازگشت به منوی اصلی','callback_data'=>'mainMenu']];
    return $rows;
}
function deltaMyServicesRows(array $labels,array $states,array $user): array {
    $agent=($states['agencyState']??'off')==='on'&&(int)($user['is_agent']??0)===1;
    $rows=[];
    if(deltaAppServicesVisible($states))
        $rows[]=[['text'=>$labels['delta_app_services']??'📱 سرویس‌های برنامه دلتا','callback_data'=>'dar_mine']];
    $rows[]=[['text'=>$labels['delta_sub_services']??'🌐 سرویس‌های اشتراک','callback_data'=>$agent?'agentConfigsList':'mySubscriptions']];
    $rows[]=[['text'=>$labels['back_to_main']??'بازگشت به منوی اصلی','callback_data'=>'mainMenu']];
    return $rows;
}
function deltaAppServicesVisible(array $states): bool {
    return ($states['deltaAppServicesState']??'on')==='on';
}
function deltaShopStepText(string $text): string {
    // Drop the old location-based numbering without replacing custom prompts.
    return preg_replace('/^\s*(?:2️⃣ مرحله دوم|3️⃣ مرحله سه)\s*[:：]\s*/u','',$text)??$text;
}
function deltaShopBack(array $states,string $type,bool $child,bool $agent): string {
    if(($states['groupBuyState']??'off')==='on' && $type!=='one'
        && !($type==='much' && $agent))return 'buySubscription';
    return $child?'mainMenu':'deltaConfigShop';
}
function deltaPgRenewSuggestionAllowed(array $states,bool $personal=true): bool {
    return ($states['pgRenewSuggestionState']??'on')==='on'&&$personal;
}
