<?php
// Only presentation preferences. No customer callback payloads or subscription URLs are saved.
function duKey(string $id): string {return substr(hash('sha256',$id),0,20);}
function duLabelKey(string $text): string {return duKey('label:'.trim($text));}
function duPalette(): array {
    return ['primary'=>'🔵 آبی','success'=>'🟢 سبز','danger'=>'🔴 قرمز','default'=>'⚪ پیش‌فرض تلگرام','auto'=>'↩️ حذف تنظیم اختصاصی'];
}
function duGroups(): array {
    return [
        'all'=>'همهٔ دکمه‌های کاربر','buy'=>'خرید کانفیگ','servers'=>'انتخاب سرور','cats'=>'انتخاب دسته‌بندی',
        'plans'=>'انتخاب پلن','custom'=>'پلن دلخواه','discount'=>'کد تخفیف','wallet'=>'پرداخت از کیف پول',
        'card'=>'کارت به کارت','receipt'=>'ارسال رسید','pay'=>'سایر پرداخت‌ها','orders'=>'فهرست سرویس‌ها',
        'renew'=>'تمدید اشتراک','vol'=>'افزایش حجم','days'=>'افزایش زمان','qr'=>'نمایش QR',
        'config'=>'تغییرات کانفیگ','transfer'=>'انتقال سرویس','delete'=>'حذف سرویس',
        'apps'=>'فروشگاه برنامه','help'=>'آموزش و دانلود','agent'=>'نمایندگی','offer'=>'پیشنهادها و جشنواره',
        'test'=>'اشتراک تست','trial'=>'منوی تست پاسارگاد','tplan'=>'پلن‌های تست پاسارگاد',
        'ng'=>'افزودن v2ray','box'=>'افزودن V2Box','copy'=>'کپی کردن','link'=>'لینک‌های خارجی',
        'back'=>'بازگشت','cancel'=>'لغو','other'=>'سایر دکمه‌های کاربر'
    ];
}
function duGroup(array $b): string {
    $cb=(string)($b['callback_data']??'');
    if(preg_match('/^inv:\d+:\d+:(\w+)$/D',$cb,$match)){
        return ['card'=>'card','wallet'=>'wallet','code'=>'discount','ok'=>'pay','other'=>'pay'][$match[1]]??'buy';
    }
    $t=trim((string)($b['text']??''));
    if(isset($b['copy_text']))return 'copy';
    if($cb==='mainMenu'||preg_match('/بازگشت|برگشت/u',$t))return 'back';
    if(preg_match('/لغو|انصراف/u',$t))return 'cancel';
    $patterns=[
        'discount'=>'haveDiscount|discountCode','card'=>'.*CartToCart','wallet'=>'.*WithWallet',
        'receipt'=>'payPhotoReceipt|payTextReceipt','pay'=>'pay|increaseWallet|increaseMyWallet',
        'servers'=>'selectServer\d','cats'=>'selectCategory\d','custom'=>'selectCustom',
        'plans'=>'selectPlan\d','buy'=>'buySubscription|agentOneBuy|agentMuchBuy|deltaConfigShop',
        'vol'=>'increaseAVolume|pgRenewVol|selectPlanVolume','days'=>'increaseADay|pgRenewDay|selectPlanDay',
        'renew'=>'pgRenew|renew|rebuy','orders'=>'orderDetails|deltaMyServices|mySubscriptions|agentConfigsList|deltaPendingOrders',
        'qr'=>'showQr','transfer'=>'transferMyOrder','delete'=>'deleteMyConfig',
        'config'=>'changAccount|changeProtocol|switchLocation|updateConfig|sendNpv|showUUID',
        'apps'=>'dar_','help'=>'reciveApplications|tutorial|appDownload','offer'=>'specialOffer|bf',
        'agent'=>'res|agent|myReseller|requestAgency|agency','test'=>'getTestAccount|freeTrial|rtc?:home'
    ];
    foreach($patterns as $id=>$re)if(preg_match('~^(?:'.$re.')~i',$cb))return $id;
    if(preg_match('/پرداخت|درگاه/u',$t))return 'pay';
    if(preg_match('/آموزش|دانلود/u',$t))return 'help';
    return isset($b['url'])?'link':'other';
}
function duAdminButton(string $cb): bool {
    return (bool)preg_match('~^(?:managePanel|admin|rtc?:a:|du:|renameBtn|renameButtons|generalSettings|botSettings|changeBot|mainMenuButtons|appManage|approvalAccepted|approvalRejected|phoneRegSettings|tutorialManage|charityAdmin|approvePayment|decPayment|userOrderDetails|uIncWallet|uDecWallet|smsReview|pgRenewAdmin)~i',$cb);
}
function duInvoiceAction(array $button,bool $invoice=false): string {
    $cb=(string)($button['callback_data']??'');
    if(preg_match('/^inv:\d+:\d+:(\w+)$/D',$cb,$m))return $m[1];
    if($invoice && $cb==='mainMenu')return 'back';
    if($invoice && str_starts_with($cb,'selectCategory'))return 'plan';
    if($cb==='deltach' && ($button['text']??'')==='⏳ در انتظار پرداخت')return 'pending';
    if(str_starts_with($cb,'payWithCartToCart') && ($button['text']??'')==='🔄 نمایش دوباره کارت')return 'retry';
    return '';
}
function duSpecificKey(array $b): string {
    $cb=(string)($b['callback_data']??'');
    if($action=duInvoiceAction($b))return duKey('invoice:'.$action);
    // Keep a plan's identity independent of its price, discount and checkout state.
    if(preg_match('/^(selectServer|selectCategory|selectPlan)([0-9]+)_/D',$cb,$m)
        && !in_array(duGroup($b),['back','cancel'],true) && !str_contains((string)($b['text']??''),'تغییر پلن'))
        return duKey('item:'.$m[1].$m[2]);
    return duLabelKey((string)($b['text']??''));
}
function duApply(array &$rows): void {
    $prefs=$GLOBALS['duPrefs']??[];
    if(!$prefs)return;
    // Management keyboards keep their existing styling. Main menus may also have an admin entry.
    $management=false;$main=false;$invoice=false;
    foreach($rows as $row)foreach((array)$row as $b){
        $cb=(string)($b['callback_data']??'');
        if(in_array($cb,['deltaConfigShop','myInfo','showUUIDLeft','buySubscription','rt:home','rtc:home','mySubscriptions'],true))$main=true;
        if(str_starts_with($cb,'inv:'))$invoice=true;
        if(duAdminButton($cb))$management=true;
    }
    if($management&&!$main)return;
    if(!$main && duAdminButton((string)($GLOBALS['data']??'')))return;
    foreach($rows as &$row){
        if(!is_array($row))continue;
        foreach($row as &$b){
            if(!is_array($b)||duAdminButton((string)($b['callback_data']??'')))continue;
            $id=deltaMainMenuIdentity($b);
            $key=duKey('cb:'.$id);
            $title=duLabelKey((string)($b['text']??''));
            $group=duKey('group:'.duGroup($b));
            $action=duInvoiceAction($b,$invoice);
            $invoiceColor=$action!==''?($prefs[duKey('invoice:'.$action)]??null):null;
            $style=$invoiceColor??($id!==''?($prefs[$key]??null):null)??$prefs[duSpecificKey($b)]??$prefs[$title]??$prefs[$group]??$prefs[duKey('group:all')]??null;
            if($style==='default')unset($b['style']);
            elseif(in_array($style,['primary','success','danger'],true))$b['style']=$style;
        }
        unset($b);
    }
    unset($row);
}
function duButton(string $title,string $cb,?string $color=null): array {
    $b=['text'=>$title,'callback_data'=>'du:'.$cb];
    if(in_array($color,['primary','success','danger'],true))$b['style']=$color;
    return $b;
}
function duItems(string $page): array {
    $items=[];
    if($page==='main'){
        foreach(deltaMainMenuCurrentChoices() as $item){
            if(!duAdminButton($item['id']))$items[duKey('cb:'.$item['id'])]=$item['title'];
        }
    }elseif($page==='invoice'){
        $labels=[
            'minus'=>'− کاهش تعداد','count'=>'🔢 تعداد اشتراک','plus'=>'+ افزایش تعداد',
            'card'=>'کارت به کارت','wallet'=>'کیف پول','ok'=>'تأیید پرداخت',
            'code'=>'🎁 کد تخفیف','other'=>'سایر روش‌های پرداخت','plan'=>'🔁 تغییر پلن',
            'back'=>'بازگشت به منوی اصلی','pending'=>'⏳ در انتظار پرداخت','retry'=>'🔄 نمایش دوباره کارت'
        ];
        foreach($labels as $action=>$title)$items[duKey('invoice:'.$action)]=$title;
    }elseif($page==='groups'){
        foreach(duGroups() as $id=>$title)$items[duKey('group:'.$id)]=$title;
    }elseif($page==='saved'){
        foreach($GLOBALS['duLabels']??[] as $key=>$name)$items[$key]=$name;
    }
    return $items;
}
function duMenu(string $notice=''): void {
    global $message_id;
    $rows=[
        [duButton('🏠 دکمه‌های فعال منوی اصلی','list:main:0')],
        [duButton('🧾 تغییر رنگ دکمه‌های فاکتور','list:invoice:0')],
        [duButton('🎛 بخش‌های کاربر و رنگ کلی','list:groups:0')],
        [duButton('✏️ انتخاب با متن دکمه','label'),duButton('📋 متن‌های ذخیره‌شده','list:saved:0')],
        [duButton('📲 انتخاب از روی پیام ربات','reply')],
        [duButton('بازنشانی همهٔ رنگ‌ها','reset')],
        [['text'=>'🔙 بازگشت','callback_data'=>'generalSettings']]
    ];
    smartSendOrEdit($message_id,$notice."🎨 رنگ دکمه‌های کاربر\n\nرنگ اختصاصی دکمه‌های فاکتور و منوی اصلی اولویت دارد، سپس متن دقیق دکمه، رنگ بخش و در آخر رنگ کلی.\n«پیش‌فرض تلگرام» رنگ را از تم گوشی می‌گیرد. «حذف تنظیم اختصاصی» رنگ سطح بعد را برمی‌گرداند.",['inline_keyboard'=>$rows]);
}
function duShow(string $section,int $page,string $key='',string $notice=''): void {
    global $message_id;
    $items=duItems($section);
    $last=max(0,(int)ceil(count($items)/12)-1);
    $page=max(0,min($last,$page));$rows=[];
    $palette=duPalette();
    if($key!==''){
        if(!isset($items[$key])){duMenu("این دکمه دیگر فعال نیست.\n");return;}
        $current=$GLOBALS['duPrefs'][$key]??'auto';
        $text=$notice."🎨 ".$items[$key]."\nرنگ فعلی: ".($current==='auto'?'خودکار':$palette[$current]);
        foreach($palette as $code=>$name)$rows[]=[duButton(($current===$code?'✓ ':'').$name,"set:$section:$page:$key:$code",$code)];
        $rows[]=[duButton('🔙 بازگشت',"list:$section:$page")];
    }else{
        $text=$notice.($items?'دکمه یا بخش موردنظر را انتخاب کنید.':'موردی برای نمایش وجود ندارد.');
        foreach(array_slice($items,$page*12,12,true) as $k=>$label){
            $color=$GLOBALS['duPrefs'][$k]??null;
            $rows[]=[duButton(($color?explode(' ',$palette[$color])[0].' ':'').mb_substr($label,0,55),"pick:$section:$page:$k",$color)];
        }
        $nav=[];
        if($page>0)$nav[]=duButton('قبلی',"list:$section:".($page-1));
        if($page<$last)$nav[]=duButton('بعدی',"list:$section:".($page+1));
        if($nav)$rows[]=$nav;
        $rows[]=[duButton('🔙 بازگشت','home')];
    }
    smartSendOrEdit($message_id,$text,['inline_keyboard'=>$rows]);
}
function duHandle(): bool {
    global $data,$userInfo,$from_id,$admin,$update,$message_id,$connection,$duPrefs,$duLabels,$buttonValues;
    if((int)$from_id<=0||($from_id!=$admin&&empty($userInfo['isAdmin'])))return false;
    $cb=(string)($data??'');
    if(isset($update->message->reply_to_message->reply_markup->inline_keyboard)
        && trim((string)($update->message->text??''))==='رنگ'
        && ($update->message->chat->type??'')==='private'
        && !empty($update->message->reply_to_message->from->is_bot)){
        $buttons=[];$n=0;
        foreach($update->message->reply_to_message->reply_markup->inline_keyboard as $row){
            foreach($row as $obj){
                $b=(array)$obj;
                $cb=(string)($b['callback_data']??'');
                $title=trim((string)($b['text']??''));
                if($title===''||duAdminButton($cb))continue;
                $key=duSpecificKey($b);
                $buttons[]=[duButton(mb_substr($title,0,55),'from:'.$key)];
                if(count($buttons)===18){
                    sendMessage('🎨 یک دکمه را انتخاب کنید.',json_encode(['inline_keyboard'=>$buttons]),null);
                    $buttons=[];
                }
                $n++;
            }
        }
        $buttons[]=[duButton('🔙 تنظیمات رنگ','home')];
        sendMessage($n?'🎨 رنگ دکمه‌ها':'دکمه‌ای برای تنظیم پیدا نشد.',json_encode(['inline_keyboard'=>$buttons]),null);
        return true;
    }
    if(($userInfo['step']??'')==='du_label'){
        setUser();$userInfo['step']='none';
        if(isset($update->message->text)){
            $name=trim($update->message->text);
            if(str_starts_with($name,'/start'))return false;
            if(in_array($name,['/cancel','لغو',$buttonValues['cancel']??''],true)){duMenu();return true;}
            if($name===''||mb_strlen($name)>160){duMenu("عنوان باید بین ۱ تا ۱۶۰ نویسه باشد.\n");return true;}
            $key=duLabelKey($name);
            $duLabels[$key]=$name;
            upsertSettingValue('DU_LABEL_'.$key,$name);
            duShow('saved',0,$key);return true;
        }
    }
    if(!str_starts_with($cb,'du:'))return false;
    setUser();
    if($cb==='du:reply'){
        smartSendOrEdit($message_id,"در صفحهٔ کاربر روی پیام دارای دکمه‌ها ریپلای کنید و فقط کلمهٔ «رنگ» را بفرستید. سپس دکمه و رنگ دلخواه را انتخاب کنید. برای منوی اصلی از فهرست دکمه‌های فعال استفاده کنید.",['inline_keyboard'=>[[duButton('🏠 رفتن به منوی کاربر','user')],[duButton('🔙 بازگشت','home')]]]);
    }elseif($cb==='du:user'){
        smartSendOrEdit($message_id,'برای انتخاب دکمه روی پیام موردنظر ریپلای کنید و «رنگ» بفرستید.',getMainKeys());
    }elseif(preg_match('/^du:from:([a-f0-9]{20})$/D',$cb,$m)){
        foreach(($update->callback_query->message->reply_markup->inline_keyboard??[]) as $row){
            foreach($row as $btn){
                if(($btn->callback_data??'')!==$cb)continue;
                $duLabels[$m[1]]=(string)$btn->text;
                upsertSettingValue('DU_LABEL_'.$m[1],$duLabels[$m[1]]);
                duShow('saved',0,$m[1]);return true;
            }
        }
        duMenu();
    }elseif($cb==='du:label'){
        setUser('du_label');
        smartSendOrEdit($message_id,"متن دقیق دکمه را با ایموجی‌های معمولی بفرستید. آیکن پرمیوم را وارد نکنید. این رنگ روی دکمه‌های هم‌نام اعمال می‌شود.",['inline_keyboard'=>[[duButton('🔙 لغو','home')]]]);
    }elseif($cb==='du:reset'){
        smartSendOrEdit($message_id,'همهٔ رنگ‌های انتخابی پاک و رنگ‌های اولیه برگردانده شوند؟',['inline_keyboard'=>[[duButton('بله، بازنشانی','confirm'),duButton('لغو','home')]]]);
    }elseif($cb==='du:confirm'){
        $connection->query("DELETE FROM setting WHERE LEFT(type,9) IN ('DU_COLOR_','DU_LABEL_')");
        $duPrefs=[];$duLabels=[];duMenu("✅ رنگ‌ها بازنشانی شدند.\n");
    }elseif(preg_match('/^du:list:(main|invoice|groups|saved):(\d{1,5})$/D',$cb,$m)){
        duShow($m[1],(int)$m[2]);
    }elseif(preg_match('/^du:pick:(main|invoice|groups|saved):(\d{1,5}):([a-f0-9]{20})$/D',$cb,$m)){
        duShow($m[1],(int)$m[2],$m[3]);
    }elseif(preg_match('/^du:set:(main|invoice|groups|saved):(\d{1,5}):([a-f0-9]{20}):(primary|danger|success|default|auto)$/D',$cb,$m)){
        [,$section,$page,$key,$color]=$m;
        if(!isset(duItems($section)[$key])){duMenu("دکمه دیگر فعال نیست.\n");return true;}
        upsertSettingValue('DU_COLOR_'.$key,$color);
        if($color==='auto'){
            unset($duPrefs[$key]);
            if($section==='saved'){
                $stmt=$connection->prepare('DELETE FROM setting WHERE type=?');
                $type='DU_LABEL_'.$key;
                $stmt->bind_param('s',$type);$stmt->execute();$stmt->close();
                unset($duLabels[$key]);
            }
        }else $duPrefs[$key]=$color;
        duShow($section,(int)$page,'',"✅ ذخیره شد.\n");
    }else duMenu();
    return true;
}
