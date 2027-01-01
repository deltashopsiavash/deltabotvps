<?php
// Ordinary paid plan invoices. The payment row remains the source for fulfillment.
function deltaInvoiceSchema($db){
    deltaQuotaQ($db,"CREATE TABLE IF NOT EXISTS delta_invoice_ui (
        pay_id BIGINT PRIMARY KEY, rev INT NOT NULL DEFAULT 0,
        snapshot MEDIUMTEXT NOT NULL, created_at BIGINT NOT NULL, INDEX(created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function deltaInvoiceTotal($s){
    $n=(int)$s['qty'];
    if($n<1 || $n>5 || $s['unit']<=0)throw new DomainException('تعداد اشتراک باید بین 1 و 5 باشد.');
    $gross=$s['unit']*$n;
    $off=$s['coupon']??0;
    if(!empty($s['percent']))$off=ceil($gross*$off/100);
    return max(0,(int)($gross-$off));
}
function deltaInvoiceMethods($state){
    $methods=[];
    if(($state['cartToCartState']??'')==='on')$methods['card']=$GLOBALS['buttonValues']['invoice_card']??'💳 کارت به کارت';
    if(($state['walletState']??'')==='on')$methods['wallet']=$GLOBALS['buttonValues']['invoice_wallet']??'💰 کیف پول';
    return $methods;
}
function deltaInvoiceView($s,$id,$rev,$wallet,$template,$methods){
    $n=$s['qty'];
    $price=deltaInvoiceTotal($s);
    $base=$s['base']*$n;
    $off=max(0,$base-$price);
    $total=number_format($price).' تومان';
    $body=strtr($template,[
        'PLAN-NAME'=>$s['name']."\n🔢 تعداد اشتراک: $n عدد",
        'PLAN-VOLUME'=>$s['volume'],'PLAN-DAYS'=>$s['days'],'DESCRIPTION'=>$s['desc'],
        'BASE-PRICE'=>number_format($base).' تومان','FINAL-PRICE'=>$total,'PRICE'=>$total,
        'CURRENT-WALLET'=>number_format($wallet),'WALLET-AFTER'=>number_format(max(0,$wallet-$price)),
        'DISCOUNT-AMOUNT'=>number_format($off),'DISCOUNT-PERCENT'=>(int)floor(100*$off/max(1,$base))
    ]);
    if(!str_contains($template,'PLAN-NAME'))$body.="\n🔢 تعداد اشتراک: $n عدد";
    if(!str_contains($template,'FINAL-PRICE'))$body.="\n✅ مبلغ نهایی: $total";
    $btn=function($label,$action)use($id,$rev){
        $button=['text'=>$label,'callback_data'=>"inv:$id:$rev:$action"];
        $icon=trim((string)($GLOBALS['buttonIconValues']['invoice_'.$action]??''));
        if($icon!=='')$button['icon_custom_emoji_id']=$icon;
        return $button;
    };
    if(!empty($s['confirmWallet']) && $n>1 && isset($methods['wallet'])){
        $body.="\n\n💰 مبلغ $total برای خرید $n اشتراک از کیف پولت کسر می‌شه. خرید رو تأیید می‌کنی؟";
        return [$body,[
            [$btn($GLOBALS['buttonValues']['invoice_ok']??'تأیید پرداخت','ok')],
            [$btn('🔙 بازگشت به فاکتور','back')]
        ]];
    }
    if($n===1 && isset($methods['wallet']))$body.="\n\nبا زدن «".htmlspecialchars($methods['wallet'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')."» خرید مستقیم انجام می‌شود.";
    $keys=[[$btn('−','minus'),$btn("$n اشتراک",'count'),$btn('+','plus')]];
    $row=[];
    foreach($methods as $method=>$label){
        $row[]=$btn($label,$method);
    }
    if($row)$keys[]=$row;
    if($n===1 && $s['gateways'])$keys[]=[$btn('سایر روش‌های پرداخت','other')];
    if($s['discount'] && !isset($s['coupon']))$keys[]=[$btn('🎁 کد تخفیف داری؟','code')];
    return [$body,array_merge($keys,$s['tail'])];
}
function deltaInvoiceRender($s,$id,$rev,$hash,$edit=false){
    global $message_id,$userInfo,$mainValues,$botState;
    [$body,$rows]=deltaInvoiceView($s,$id,$rev,(int)$userInfo['wallet'],$mainValues['buy_subscription_detail'],deltaInvoiceMethods($botState));
    $body=deltaAppendTracking($body,$hash);
    $kb=json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE);
    if($edit){
        $res=editText($message_id,$body,$kb,'HTML');
        if(!empty($res->ok))return;
    }
    sendMessage($body,$kb,'HTML');
}
function deltaInvoiceOpen($id,$hash,$plan,$name,$price,$keyboard){
    global $connection,$botState;
    if(!deltaInvoiceMethods($botState))return false;
    $s=['name'=>$name,'desc'=>(string)$plan['descr'],'volume'=>$plan['volume'],'days'=>$plan['days'],
        'base'=>(int)$plan['price'],'unit'=>(int)$price,'qty'=>1,'method'=>'','discount'=>false,
        'tail'=>[],'gateways'=>[],'closed'=>false,'direct'=>true];
    foreach($keyboard as $row){
        $cb=$row[0]['callback_data']??'';
        if($cb==='payWithWallet'.$hash || $cb==='payWithCartToCart'.$hash)continue;
        if(str_starts_with($cb,'haveDiscountSelectPlan_'))$s['discount']=true;
        elseif($cb==='mainMenu'||str_starts_with($cb,'selectCategory'))$s['tail'][]=$row;
        else $s['gateways'][]=$row;
    }
    deltaInvoiceSchema($connection);
    deltaQuotaExec($connection,'DELETE FROM delta_invoice_ui WHERE created_at<? LIMIT 20','i',time()-7*86400);
    deltaQuotaExec($connection,'INSERT INTO delta_invoice_ui(pay_id,snapshot,created_at) VALUES(?,?,?)','isi',$id,json_encode($s,JSON_THROW_ON_ERROR),time());
    deltaInvoiceRender($s,$id,0,$hash);
    return true;
}
function deltaInvoiceCoupon($db,$uid,$code,&$s){
    if(!$s['discount']||isset($s['coupon']))throw new DomainException('کد تخفیف قبلاً ثبت شده است.');
    $d=deltaQuotaOne($db,'SELECT * FROM discounts WHERE hash_id=? AND (expire_date=0 OR expire_date>?) AND (expire_count=-1 OR expire_count>0) LIMIT 1 FOR UPDATE','si',$code,time());
    if(!$d || !deltaDiscountAllowedForUser($code,$uid))throw new DomainException('کد تخفیف معتبر نیست.');
    $used=json_decode($d['used_by']??'[]',true)?:[];
    if($d['can_use']!=-1 && (array_count_values($used)[$uid]??0)>=$d['can_use'])throw new DomainException('سقف استفاده از این کد تمام شده است.');
    $used[]=$uid;
    deltaQuotaExec($db,'UPDATE discounts SET used_by=?,expire_count=IF(expire_count=-1,-1,expire_count-1) WHERE id=?','si',json_encode($used),$d['id']);
    $s['coupon']=max(0,(int)$d['amount']);
    $s['percent']=$d['type']==='percent';
}

function deltaInvoiceCheckCapacity($db,$pay,$n){
    $plan=deltaQuotaOne($db,'SELECT * FROM server_plans WHERE id=? AND active=1','i',$pay['plan_id']);
    if(!$plan || npvPlanIsLockedPasarguard($plan))throw new DomainException('پلن در دسترس نیست.');
    $left=$plan['inbound_id'] ? $plan['acount'] : (deltaQuotaOne($db,'SELECT ucount FROM server_info WHERE id=?','i',$plan['server_id'])['ucount']??0);
    if((int)$left<$n)throw new DomainException('ظرفیت سرور برای این تعداد کافی نیست.');
    $err=null;
    if(!userCanBuyVolume($pay['user_id'],getPlanQuotaChargeVolume($plan,$n),$err,getResellerPlanQuotaChargeVolume($plan,$n)))
        throw new DomainException('سهمیه ربات برای این تعداد کافی نیست.');
}

function deltaInvoiceChange($db,$uid,$id,$rev,$action,$methods,$code=null){
    return deltaQuotaTx($db,function()use($db,$uid,$id,$rev,$action,$methods,$code){
        $p=deltaQuotaOne($db,"SELECT * FROM pays WHERE id=? AND user_id=? AND type='BUY_SUB' AND state='pending' FOR UPDATE",'ii',$id,$uid);
        $row=deltaQuotaOne($db,'SELECT * FROM delta_invoice_ui WHERE pay_id=? FOR UPDATE','i',$id);
        $s=json_decode($row['snapshot']??'',true);
        if(!$p || !$s || $s['closed'] || $p['special_offer_id']>0 || !empty($p['delta_quota_gb']) ||
           (int)$p['price']!==deltaInvoiceTotal($s) || xuiResolvePayAccountCount($p)!==$s['qty'])
            throw new DomainException('این فاکتور قابل تغییر نیست. دوباره پلن را انتخاب کنید.');
        if($rev!==(int)$row['rev'])throw new DomainException('فاکتور تغییر کرده است. از دکمه‌های جدید استفاده کنید.');
        if($action==='count')throw new DomainException('تعداد قابل انتخاب از 1 تا 5 اشتراک است.');
        // A pre-update keyboard advertised selection only. Refresh it before accepting a payment.
        if(empty($s['direct'])){
            $s['direct']=true;
            $s['method']='';
            if(in_array($action,['wallet','card','ok'],true))$action='back';
        }
        if(!empty($s['confirmWallet']) && $action!=='back' && $action!=='ok')
            throw new DomainException('برای تغییر سفارش، به فاکتور برگردید.');
        if($action==='back'){
            $s['confirmWallet']=false;
            $s['method']='';
        }elseif($action==='plus'||$action==='minus'){
            $s['qty']+=($action==='plus'?1:-1);
            deltaInvoiceTotal($s);
        }elseif(isset($methods[$action])){
            if($action==='wallet' && !deltaWalletHasFunds($uid,$p['price']))throw new DomainException('موجودی کیف پول کافی نیست.');
            $s['method']=$action;
            $s['confirmWallet']=$action==='wallet' && $s['qty']>1;
            $s['closed']=!$s['confirmWallet'];
        }elseif($action==='code'){
            if(!$s['discount']||isset($s['coupon']))throw new DomainException('امکان ثبت کد وجود ندارد.');
            if($code===null)return [$p,$s];
            deltaInvoiceCoupon($db,$uid,$code,$s);
        }elseif($action==='other' && $s['qty']===1 && $s['gateways']){
            $s['other']=true;
            $s['closed']=true;
        }elseif($action==='ok'){
            if(empty($s['confirmWallet']) || $s['qty']<2 || $s['method']!=='wallet' || !isset($methods['wallet']))
                throw new DomainException('تأیید این خرید معتبر نیست. به فاکتور برگردید.');
            if(!deltaWalletHasFunds($uid,$p['price']))throw new DomainException('موجودی کیف پول کافی نیست.');
            $s['closed']=true;
        }else throw new DomainException('این روش پرداخت در دسترس نیست.');
        if($s['closed']||$action==='plus')deltaInvoiceCheckCapacity($db,$p,$s['qty']);
        $total=deltaInvoiceTotal($s);
        $count=$s['qty']===1?0:$s['qty'];
        if($total!==(int)$p['price'] || $s['qty']!==xuiResolvePayAccountCount($p)){
            if(deltaQuotaExec($db,"UPDATE pays SET price=?,agent_count=? WHERE id=? AND user_id=? AND state='pending'",'iiii',$total,$count,$id,$uid)!==1)
                throw new RuntimeException('Invoice update failed');
            $p['price']=$total;
            $p['agent_count']=$count;
        }
        deltaQuotaExec($db,'UPDATE delta_invoice_ui SET snapshot=?,rev=rev+1 WHERE pay_id=?','si',json_encode($s,JSON_THROW_ON_ERROR),$id);
        return [$p,$s];
    });
}

function deltaInvoiceHandle($data,$step,$text){
    global $connection,$from_id,$message_id,$botState,$mainValues,$cancelKey,$buttonValues,$first_name,$username;
    $entry=preg_match('/^invCode:(\d+):(\d+)$/D',$step,$m) && !$data && $text!==$buttonValues['cancel'];
    if(!$entry && !preg_match('/^inv:(\d+):(\d+):([a-z]+)$/D',$data,$m))return null;
    $id=(int)$m[1];$rev=(int)$m[2];$action=$m[3]??'code';
    try{
        if(($botState['sellState']??'')!=='on')throw new DomainException('فروش غیرفعال است.');
        if($entry || str_starts_with($step,'invCode:'))setUser();
        [$pay,$s]=deltaInvoiceChange($connection,$from_id,$id,$rev,$action,deltaInvoiceMethods($botState),$entry?trim($text):null);
    }catch(Throwable $e){
        if(!($e instanceof DomainException))error_log('Invoice UI error: '.$e->getMessage());
        $msg=$e instanceof DomainException?$e->getMessage():'بروزرسانی فاکتور انجام نشد. دوباره تلاش کنید.';
        if($entry)sendMessage($msg);else alert($msg,true);
        exit;
    }
    $hash=$pay['hash_id'];
    if($entry){
        $discount=number_format($s['unit']*$s['qty']-$pay['price']).' تومان';
        sendMessage(str_replace('AMOUNT',$discount,$mainValues['valid_discount_code']));
        sendToAdmins(str_replace(['USERID','USERNAME','NAME','AMOUNT','DISCOUNTCODE'],[$from_id,$username,$first_name,$discount,$text],$mainValues['used_discount_code']),null,null);
    }elseif($action==='code'){
        setUser("invCode:$id:$rev");
        sendMessage($mainValues['insert_discount_code'],$cancelKey);
        exit;
    }elseif($action==='other'){
        editKeys(json_encode(['inline_keyboard'=>array_merge($s['gateways'],$s['tail'])]));
        exit;
    }elseif($s['closed']){
        if($s['method']==='wallet')return 'payWithWallet'.$hash;
        alert('');
        setUser('awaitingPayChoice|payWithCartToCart'.$hash);
        editKeys(json_encode(['inline_keyboard'=>[[['text'=>'⏳ در انتظار پرداخت','callback_data'=>'deltach']]]],JSON_UNESCAPED_UNICODE));
        if(!deltaCardShowInvoice($pay)){
            setUser();
            editKeys(json_encode(['inline_keyboard'=>[[['text'=>'🔄 نمایش دوباره کارت','callback_data'=>'payWithCartToCart'.$hash]]]]));
        }
        exit;
    }
    if(!$entry)alert('');
    deltaInvoiceRender($s,$id,$rev+1,$hash,!$entry);
    exit;
}

function deltaInvoiceLegacyAllowed($id,$action){
    global $connection;
    // UI invoices must go through their locked checkout route. Keep old unpaid invoices usable.
    deltaInvoiceSchema($connection);
    $row=deltaQuotaOne($connection,'SELECT snapshot FROM delta_invoice_ui WHERE pay_id=?','i',$id);
    if(!$row)return true;
    $s=json_decode($row['snapshot'],true);
    return $action==='card' && !empty($s['closed']) && $s['method']==='card' && empty($s['other']);
}
