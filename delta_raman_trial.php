<?php
// Trial webhook adapter. Runtime state and secrets are outside the web root.
function deltaRamanView(): array {
    $rid=!empty($GLOBALS['isChildBot'])?(int)($GLOBALS['currentBotInstanceId']??0):0;
    if(!empty($GLOBALS['isChildBot']) && $rid<=0)return [];
    $file='/var/lib/delta-raman-trial/'.($rid?'child-'.$rid.'.json':'view.json');
    if (!is_file($file) || is_link($file)) return [];
    $raw=@file_get_contents($file,false,null,0,131072);
    $view=is_string($raw)?json_decode($raw,true):null;
    return is_array($view)?$view:[];
}
function deltaRamanIsAdmin(int $uid): bool {
    global $admin,$isChildBot;
    if(!empty($isChildBot)||$uid<=0) return false;
    if($uid===(int)$admin) return true;
    return in_array($uid,deltaRamanView()['admins']??[],true);
}
function deltaRamanMainButton(bool $child): array {
    global $buttonValues;
    return [
        'text'=>$buttonValues['delta_free_trial'] ?? '🎁 اشتراک تست رایگان',
        'callback_data'=>$child ? 'rtc:home' : 'rt:home',
    ];
}
function deltaRamanMainRows(): array {
    global $from_id,$admin,$isChildBot,$userInfo;
    if(!empty($isChildBot)){
        $view=deltaRamanView();
        $rows=[];
        if(($view['enabled']??true) && !empty(deltaTrialChildSummary()['visible']))
            $rows[]=[deltaRamanMainButton(true)];
        if(!deltaTrialChildAdmin() && in_array((int)$from_id,$view['admins']??[],true))
            $rows[]=[['text'=>'⚙️ مدیریت تست','callback_data'=>'rtc:a:home']];
        return $rows;
    }
    $view=deltaRamanView();
    $rows=[];
    if(($view['enabled']??false)===true && file_exists('/run/delta-raman-trial/bridge.sock'))
        $rows[]=[deltaRamanMainButton(false)];
    // Trial-only admins are not promoted to full Delta administrators, and
    // need a way to manage the module even when public issuance is disabled.
    if((int)$from_id!==(int)$admin && empty($userInfo['isAdmin']) && deltaRamanIsAdmin((int)$from_id))
        $rows[]=[['text'=>'⚙️ مدیریت تست','callback_data'=>'rt:a:home']];
    return $rows;
}
function deltaRamanSettingsRow(): array {
    global $isChildBot,$from_id;
    if(!empty($isChildBot))return deltaTrialChildAdmin()
        ? [['text'=>'🧪 تست پاسارگاد','callback_data'=>'rtc:a:home']] : [];
    return deltaRamanIsAdmin((int)$from_id)
        ? [['text'=>'🧪 تست پاسارگاد','callback_data'=>'rt:a:home']] : [];
}
function deltaRamanSend(array $event, ?array &$reply=null): bool {
    $body=json_encode($event,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if(!is_string($body)||strlen($body)>255*1024) return false;
    $s=@stream_socket_client('unix:///run/delta-raman-trial/bridge.sock',$errno,$error,0.5);
    if(!$s) return false;
    try {
        stream_set_timeout($s,2);
        $body.="\n";
        $offset=0;
        while($offset<strlen($body)){
            $n=@fwrite($s,substr($body,$offset));
            if(!$n) return false;
            $offset+=$n;
        }
        $r=json_decode((string)@fgets($s,1024),true);
        $reply=is_array($r)?$r:null;
        return is_array($r)&&($r['ok']??false)===true;
    }finally{fclose($s);}
}
function deltaRamanIsCallback($data): bool {
    return is_string($data)&&str_starts_with($data,'rt:');
}
function deltaRamanSetStep(string $step): void {
    global $userInfo;
    setUser($step,'step');
    if(is_array($userInfo)) $userInfo['step']=$step;
}
function deltaRamanLeaveIfNeeded(): void {
    global $isChildBot,$from_id,$chat_id,$data,$text,$update,$userInfo;
    if((int)$from_id!==(int)$chat_id||(int)$from_id<=0) return;
    if(($userInfo['step']??'')!=='deltaRamanAdmin') return;
    $isStart=isset($update->message)&&preg_match('~^/start(?:@\w+)?(?:\s|$)~i',trim((string)$text));
    if($isStart || (isset($update->callback_query)&&!($isChildBot?str_starts_with((string)$data,'rtc:')&&$data!=='rtc:summary':deltaRamanIsCallback($data??null)))){
        deltaRamanSetStep('none');
        deltaRamanSend(['op'=>'cancel','uid'=>(int)$from_id,'rid'=>(int)($GLOBALS['currentBotInstanceId']??0)]);
    }
}
function deltaTrialChildQuotaRow(): array {
    return deltaTrialChildAdmin() ? [['text'=>'📊 سهمیه ربات','callback_data'=>'rtc:summary']] : [];
}

function deltaTrialChildAdmin(): bool {
    global $admin,$from_id,$userInfo,$isChildBot,$currentBotInstanceId;
    return !empty($isChildBot) && (int)($currentBotInstanceId??0)>0 && (int)$from_id>0 &&
        ((int)$admin===(int)$from_id || !empty($userInfo['isAdmin']));
}
function deltaTrialChildSummary(): ?array {
    global $isChildBot,$currentBotInstanceId;
    if(empty($isChildBot)||empty($currentBotInstanceId))return null;
    $reply=null;
    return deltaRamanSend(['op'=>'child_summary','rid'=>(int)$currentBotInstanceId],$reply)?$reply:null;
}
function deltaTrialChildHandle(): bool {
    global $data,$from_id,$chat_id,$message_id,$update,$currentBotInstanceId,$isChildBot;
    if(empty($isChildBot)||empty($currentBotInstanceId)||($update->callback_query->message->chat->type??'')!=='private'
        ||(int)$from_id!==(int)$chat_id||(int)$from_id<=0){
        answerQuery('این گزینه در دسترس نیست.',true);return true;
    }
    if($data==='rtc:summary'){
        if(!deltaTrialChildAdmin()){answerQuery('دسترسی ندارید.',true);return true;}
        $body="📊 سهمیه ربات\n\n📦 اشتراک‌های اصلی\n";
        try{
            $rid=(int)$currentBotInstanceId;
            $limit=getResellerBotQuotaLimit($rid);
            $used=getResellerBotQuotaUsed($rid);
            $body.='کل سهمیه: '.($limit===null?'نامحدود':number_format($limit).' گیگابایت').
                "\nمصرف‌شده: ".number_format($used)." گیگابایت\nباقی‌مانده: ".
                ($limit===null?'نامحدود':number_format(max(0,$limit-$used)).' گیگابایت');
        }catch(Throwable $e){$body.='دریافت سهمیه اصلی موقتاً ممکن نیست.';}
        $q=deltaTrialChildSummary();
        $body.="\n\n🎁 اشتراک تست\n".($q['summary']??'دریافت سهمیه تست موقتاً ممکن نیست.');
        smartSendOrEdit($message_id,$body,['inline_keyboard'=>[[
            ['text'=>'🔄 بروزرسانی','callback_data'=>'rtc:summary'],
            ['text'=>'🔙 بازگشت','callback_data'=>'managePanel']
        ]]]);
        return true;
    }
    return true;
}
function deltaRamanHandle(): bool {
    global $isChildBot,$from_id,$chat_id,$update,$data,$text,$userInfo,$admin,$currentBotInstanceId;
    $child=!empty($isChildBot);
    if($data==='rtc:summary')return deltaTrialChildHandle();
    $prefix=$child?'rtc:':'rt:';
    $callback=str_starts_with((string)$data,$prefix);
    if(!$callback && (deltaRamanIsCallback($data??null)||str_starts_with((string)$data,'rtc:'))){
        answerQuery('این گزینه در دسترس نیست.',true);
        return true;
    }
    $step=($userInfo['step']??'')==='deltaRamanAdmin';
    if(!$callback && !$step)return false;
    if($child && (int)$currentBotInstanceId<=0)return true;
    $m=$update->callback_query->message??$update->message??null;
    if(!$m||($m->chat->type??'')!=='private'||(int)$from_id!==(int)$chat_id||(int)$from_id<=0) return $callback;
    $isAdmin=$child?(deltaTrialChildAdmin()||in_array((int)$from_id,deltaRamanView()['admins']??[],true)):deltaRamanIsAdmin((int)$from_id);
    $adminCallback=$callback&&str_starts_with($data,$prefix.'a:');
    if(($adminCallback||(!$callback&&$step))&&!$isAdmin){
        if($step) deltaRamanSetStep('none');
        if($callback) answerQuery('دسترسی به مدیریت تست مجاز نیست.',true);
        return $callback;
    }
    // Master switch is enforced again in the worker, not just in the menu.
    if($callback&&!$adminCallback&&(deltaRamanView()['enabled']??$child)!==true){
        answerQuery('دریافت اشتراک تست غیرفعال است.',true);
        return true;
    }
    // Do not steal commands or receipts from the original application.
    if(!$callback){
        if(!isset($update->message)) return false;
        $t=trim((string)($text??''));
        if(str_starts_with($t,'/')&&$t!=='/cancel'){
            deltaRamanSetStep('none');
            deltaRamanSend(['op'=>'cancel','uid'=>(int)$from_id,'rid'=>(int)($GLOBALS['currentBotInstanceId']??0)]);
            return false;
        }
    }
    if($callback){
        // No paid-order state is altered except the normal navigation step.
        deltaRamanSetStep($adminCallback?'deltaRamanAdmin':'none');
    }
    if(!deltaRamanSend(['op'=>$child?'child_update':'update','rid'=>$child?(int)$currentBotInstanceId:0,'manager'=>$child&&deltaTrialChildAdmin(),'owner'=>(int)$admin,'colors'=>$GLOBALS['duPrefs']??[],'update'=>$update])){
        if($callback) answerQuery('ارتباط با بخش تست برقرار نشد؛ دوباره تلاش کنید.',true);
        else sendMessage('ارتباط با بخش تست برقرار نشد؛ دوباره تلاش کنید.');
    }
    return true;
}
