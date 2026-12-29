<?php
// Mother-only adapter. Runtime state and secrets are outside the web root.
function deltaRamanView(): array {
    $file='/var/lib/delta-raman-trial/view.json';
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
function deltaRamanMainRows(): array {
    global $from_id,$admin,$isChildBot,$userInfo;
    if(!empty($isChildBot)) return [];
    $view=deltaRamanView();
    $rows=[];
    if(($view['enabled']??false)===true && file_exists('/run/delta-raman-trial/bridge.sock'))
        $rows[]=[['text'=>'🎁 اشتراک تست رایگان','callback_data'=>'rt:home']];
    // Trial-only admins are not promoted to full Delta administrators, and
    // need a way to manage the module even when public issuance is disabled.
    if((int)$from_id!==(int)$admin && empty($userInfo['isAdmin']) && deltaRamanIsAdmin((int)$from_id))
        $rows[]=[['text'=>'⚙️ مدیریت تست','callback_data'=>'rt:a:home']];
    return $rows;
}
function deltaRamanSettingsRow(): array {
    global $isChildBot,$from_id;
    return empty($isChildBot) && deltaRamanIsAdmin((int)$from_id)
        ? [['text'=>'🧪 تست پاسارگاد','callback_data'=>'rt:a:home']] : [];
}
function deltaRamanSend(array $event): bool {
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
    if(!empty($isChildBot)||(int)$from_id!==(int)$chat_id||(int)$from_id<=0) return;
    if(($userInfo['step']??'')!=='deltaRamanAdmin') return;
    $isStart=isset($update->message)&&preg_match('~^/start(?:@\w+)?(?:\s|$)~i',trim((string)$text));
    if($isStart || (isset($update->callback_query)&&!deltaRamanIsCallback($data??null))){
        deltaRamanSetStep('none');
        deltaRamanSend(['op'=>'cancel','uid'=>(int)$from_id]);
    }
}
function deltaRamanHandle(): bool {
    global $isChildBot,$from_id,$chat_id,$update,$data,$text,$userInfo,$admin;
    $callback=deltaRamanIsCallback($data??null);
    $step=($userInfo['step']??'')==='deltaRamanAdmin';
    if(!$callback && !$step) return false;
    // Prefix is reserved even in child bots: never forward to the mother.
    if(!empty($isChildBot)){
        if($callback) answerQuery('این بخش در این ربات فعال نیست.',true);
        return $callback;
    }
    $m=$update->callback_query->message??$update->message??null;
    if(!$m||($m->chat->type??'')!=='private'||(int)$from_id!==(int)$chat_id||(int)$from_id<=0) return $callback;
    $isAdmin=deltaRamanIsAdmin((int)$from_id);
    $adminCallback=$callback&&str_starts_with($data,'rt:a:');
    if(($adminCallback||(!$callback&&$step))&&!$isAdmin){
        if($step) deltaRamanSetStep('none');
        if($callback) answerQuery('دسترسی به مدیریت تست مجاز نیست.',true);
        return $callback;
    }
    // Master switch is enforced again in the worker, not just in the menu.
    if($callback&&!$adminCallback&&(deltaRamanView()['enabled']??false)!==true){
        answerQuery('دریافت اشتراک تست غیرفعال است.',true);
        return true;
    }
    // Do not steal commands or receipts from the original application.
    if(!$callback){
        if(!isset($update->message)) return false;
        $t=trim((string)($text??''));
        if(str_starts_with($t,'/')&&$t!=='/cancel'){
            deltaRamanSetStep('none');
            deltaRamanSend(['op'=>'cancel','uid'=>(int)$from_id]);
            return false;
        }
    }
    if($callback){
        // No paid-order state is altered except the normal navigation step.
        deltaRamanSetStep($adminCallback?'deltaRamanAdmin':'none');
    }
    if(!deltaRamanSend(['op'=>'update','owner'=>(int)$admin,'colors'=>$GLOBALS['duPrefs']??[],'update'=>$update])){
        if($callback) answerQuery('ارتباط با بخش تست برقرار نشد؛ دوباره تلاش کنید.',true);
        else sendMessage('ارتباط با بخش تست برقرار نشد؛ دوباره تلاش کنید.');
    }
    return true;
}
