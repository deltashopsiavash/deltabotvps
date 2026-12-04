<?php
/** Mother primary admin manages only the selected reseller's additional admins. */
function deltaRaAllowed(): bool {
    return empty($GLOBALS['isChildBot']) && (int)($GLOBALS['from_id']??0)>0 &&
        (int)$GLOBALS['from_id']===(int)($GLOBALS['admin']??0) &&
        (int)$GLOBALS['chat_id']===(int)$GLOBALS['from_id'] &&
        !empty($GLOBALS['mainDbName']) && ($GLOBALS['dbName']??null)===$GLOBALS['mainDbName'];
}
function deltaRaId($raw): ?int {
    $s=trim((string)$raw);
    if(!preg_match('/^[1-9][0-9]{0,15}$/D',$s))return null;
    $n=(int)$s;
    return $n>0 && $n<=4503599627370495 ? $n:null;
}
function deltaRaTarget($conn,string $mother,int $rid,bool $lock=false): array {
    $registry=deltaMoveTable($mother,'reseller_bots');
    $r=deltaMoveOne($conn,"SELECT id,db_name,admin_userid,is_deleted FROM $registry WHERE id=$rid".($lock?' FOR UPDATE':''));
    if(!$r||!empty($r['is_deleted'])||(int)$r['admin_userid']<=0)throw new DeltaMoveBlocked('ربات یا مدیر اصلی آن هنوز ثبت نشده است.');
    $child=(string)$r['db_name'];
    deltaMoveIdent($child);
    if($child===$mother)throw new DeltaMoveBlocked('دیتابیس مستقل نمایندگی معتبر نیست.');
    $other=deltaMoveOne($conn,"SELECT id FROM $registry WHERE db_name='".$child."' AND id<>$rid LIMIT 1");
    if($other)throw new DeltaMoveBlocked('دیتابیس مقصد بین چند ربات مشترک است؛ عملیات متوقف شد.');
    return ['table'=>deltaMoveTable($child,'users'),'db'=>$child,'primary'=>(int)$r['admin_userid']];
}
function deltaRaChange($conn,string $mother,int $rid,int $uid,bool $add): void {
    if($rid<=0||deltaRaId($uid)===null)throw new DeltaMoveBlocked('آیدی معتبر نیست.');
    if(deltaMoveEngine($conn,$mother,'reseller_bots')!=='INNODB')throw new DeltaMoveBlocked('ابتدا آپدیت دیتابیس را کامل کنید.');
    $conn->begin_transaction();
    try{
        $target=deltaRaTarget($conn,$mother,$rid,true);$table=$target['table'];
        if($uid===$target['primary'])throw new DeltaMoveBlocked('این کاربر مدیر اصلی نمایندگی است و از این بخش تغییر نمی‌کند.');
        if(deltaMoveEngine($conn,$target['db'],'users')!=='INNODB')throw new DeltaMoveBlocked('جدول کاربران نمایندگی هنوز برای تغییر امن آماده نیست.');
        $rows=deltaMoveRows($conn,"SELECT id,step,isAdmin FROM $table WHERE userid='$uid' FOR UPDATE");
        if(count($rows)>1)throw new DeltaMoveBlocked('آیدی کاربر در دیتابیس نمایندگی تکراری است.');
        if($add){
            if($rows && ($rows[0]['step']??'')==='banned')throw new DeltaMoveBlocked('کاربر مسدود است؛ ابتدا مسدودی او را رفع کنید.');
            if(!$rows){
                $st=$conn->prepare("INSERT INTO $table (userid,name,username,refcode,wallet,date,step,isAdmin) VALUES (?,'مدیر ربات','','0',0,?,'none',1)");
                if(!$st)throw new RuntimeException('admin insert prepare');
                $id=(string)$uid;$date=(string)time();$st->bind_param('ss',$id,$date);
                if(!$st->execute())throw new RuntimeException('admin insert failed');$st->close();
            }else{
                deltaMoveQuery($conn,"UPDATE $table SET isAdmin=1 WHERE id=".(int)$rows[0]['id']);
            }
        }elseif($rows){
            deltaMoveQuery($conn,"UPDATE $table SET isAdmin=0 WHERE id=".(int)$rows[0]['id']);
        }
        $after=deltaMoveRows($conn,"SELECT isAdmin FROM $table WHERE userid='$uid'");
        if($add?(count($after)!==1||(int)$after[0]['isAdmin']!==1):(count($after)>1||($after&&(int)$after[0]['isAdmin']!==0)))throw new RuntimeException('admin readback failed');
        if(!$conn->commit())throw new RuntimeException('admin commit failed');
    }catch(Throwable $e){$conn->rollback();throw $e;}
}
function deltaRaScreen(int $rid,int $page=0): void {
    global $connection,$mainDbName;
    $t=deltaRaTarget($connection,$mainDbName,$rid);
    $page=max(0,min(100000,$page));$offset=$page*10;$table=$t['table'];$primary=$t['primary'];
    $rows=deltaMoveRows($connection,"SELECT userid,name FROM $table WHERE isAdmin=1 AND userid<>'$primary' ORDER BY id DESC LIMIT 11 OFFSET $offset");
    $more=count($rows)>10;$rows=array_slice($rows,0,10);
    $keys=[[['text'=>'➕ افزودن ادمین','callback_data'=>'raAdd_'.$rid]]];
    $msg="👥 <b>مدیریت ادمین‌های نمایندگی #".$rid."</b>\n\n👑 مدیر اصلی: <code>".$primary."</code>\n\nادمین‌های اضافه:";
    if(!$rows)$msg.="\nادمین دیگری ثبت نشده است.";
    foreach($rows as $r){
        $uid=deltaRaId($r['userid']);if($uid===null)continue;
        $name=mb_substr(trim((string)$r['name']),0,50,'UTF-8');
        $msg.="\n• ".deltaSvcEsc($name)." — <code>".$uid."</code>";
        $keys[]=[['text'=>'❌ حذف '.$uid,'callback_data'=>'raAsk_'.$rid.'_'.$uid]];
    }
    $nav=[];if($page>0)$nav[]=['text'=>'⬅️ قبلی','callback_data'=>'raList_'.$rid.'_'.($page-1)];
    if($more)$nav[]=['text'=>'➡️ بعدی','callback_data'=>'raList_'.$rid.'_'.($page+1)];
    if($nav)$keys[]=$nav;
    $keys[]=[['text'=>'🔙 بازگشت','callback_data'=>'adminResBot_'.$rid]];
    sendMessage($msg,deltaSvcKb($keys),'HTML');
}
function deltaRaHandle(): bool {
    global $connection,$mainDbName,$data,$text,$userInfo,$update,$buttonValues;
    $d=(string)($data??'');$step=(string)($userInfo['step']??'');
    $callback=preg_match('/^ra(List|Add|Ask|Del)_(\d+)(?:_(\d+))?$/D',$d,$m);
    $input=$d===''&&isset($update->message->text)&&preg_match('/^raInput_(\d+)$/D',$step,$n);
    if(!$callback&&!$input)return false;
    if(!deltaRaAllowed()){if($callback)answerQuery('دسترسی مجاز نیست.',true);return true;}
    $rid=(int)($callback?$m[2]:$n[1]);
    if($callback)answerQuery();
    if($input&&trim((string)$text)==='/start'){setUser('none','step');$userInfo['step']='none';return false;}
    try{
        if($input){
            if(trim((string)$text)===(string)($buttonValues['cancel']??'')||trim((string)$text)==='/cancel'){
                setUser('none','step');$userInfo['step']='none';deltaRaScreen($rid);return true;
            }
            $uid=deltaRaId($text);
            if($uid===null){sendMessage('فقط آیدی عددی معتبر تلگرام را ارسال کنید.');return true;}
            deltaRaChange($connection,$mainDbName,$rid,$uid,true);
            setUser('none','step');$userInfo['step']='none';
            sendMessage('✅ ادمین به همین نمایندگی اضافه شد. برای استفاده، در ربات نمایندگی /start بزند.');
            deltaRaScreen($rid);return true;
        }
        setUser('none','step');$userInfo['step']='none';
        $t=deltaRaTarget($connection,$mainDbName,$rid);
        if($m[1]==='List'){deltaRaScreen($rid,(int)($m[3]??0));return true;}
        if($m[1]==='Add'){
            setUser('raInput_'.$rid,'step');
            sendMessage('➕ آیدی عددی ادمین جدید این نمایندگی را ارسال کنید.',deltaSvcKb([[['text'=>'❌ انصراف','callback_data'=>'raList_'.$rid.'_0']]]));return true;
        }
        $uid=deltaRaId($m[3]??'');
        if($uid===null||$uid===$t['primary'])throw new DeltaMoveBlocked('مدیر اصلی از این بخش قابل حذف نیست.');
        if($m[1]==='Ask'){
            sendMessage("آیا دسترسی مدیریت کاربر <code>".$uid."</code> در نمایندگی #".$rid." حذف شود؟",deltaSvcKb([[['text'=>'✅ حذف دسترسی','callback_data'=>'raDel_'.$rid.'_'.$uid]],[['text'=>'❌ انصراف','callback_data'=>'raList_'.$rid.'_0']]]),'HTML');return true;
        }
        deltaRaChange($connection,$mainDbName,$rid,$uid,false);
        sendMessage('✅ دسترسی ادمین حذف شد. حساب کاربری و سرویس‌ها حفظ شدند.');
        deltaRaScreen($rid);return true;
    }catch(DeltaMoveBlocked $e){sendMessage('⚠️ '.deltaSvcEsc($e->getMessage()),deltaSvcKb([[['text'=>'🔙 بازگشت','callback_data'=>'adminResBot_'.$rid]]]),'HTML');}
    catch(Throwable $e){error_log('Delta reseller admin management failed: '.(int)$e->getCode());sendMessage('❌ عملیات تأیید نشد. دوباره لیست ادمین‌ها را بررسی کنید.');}
    setUser('none','step');$userInfo['step']='none';return true;
}
