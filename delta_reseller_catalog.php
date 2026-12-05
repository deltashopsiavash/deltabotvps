<?php
/** Copy configured catalog only, without modifying an existing destination row. */
function deltaRcSchema($conn,string $mother): void {
    $t=deltaMoveTable($mother,'delta_reseller_catalog_map');
    deltaMoveQuery($conn,"CREATE TABLE IF NOT EXISTS $t (rid INT NOT NULL,kind VARCHAR(12) NOT NULL,source_id INT NOT NULL,target_id INT NOT NULL,PRIMARY KEY(rid,kind,source_id),UNIQUE KEY target_map(rid,kind,target_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
// Known additive plan migrations from the current template and legacy updater.
 // Do not infer arbitrary DDL from a live database or remove unknown columns.
function deltaRcPlanColumns(): array {
    return [
        'quota_charge_volume'=>'FLOAT NOT NULL DEFAULT 0',
        'show_full_renew'=>'TINYINT(1) NOT NULL DEFAULT 1',
        'secret_code'=>'VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL',
        'rahgozar'=>'INT NULL DEFAULT 0',
        'dest'=>'VARCHAR(1000) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL',
        'serverNames'=>'TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL',
        'spiderX'=>'VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NULL DEFAULT NULL',
        'flow'=>"VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NULL DEFAULT 'None'",
        'custom_path'=>'INT NULL DEFAULT 1',
        'custom_port'=>'INT NOT NULL DEFAULT 0',
        'custom_sni'=>'VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NULL DEFAULT NULL'
    ];
}
function deltaRcPlanMigrations($conn,string $db): array {
    $table=deltaMoveTable($db,'server_plans');
    $have=deltaMoveColumns($conn,$db,'server_plans');$changes=[];
    foreach(deltaRcPlanColumns() as $name=>$ddl){
        if(!in_array($name,$have,true))$changes[]="ALTER TABLE $table ADD COLUMN ".deltaMoveIdent($name)." ".$ddl;
    }
    return $changes;
}
// npv_lock is present in some older/custom mother installations, but not
// declared in the repository template. Use its actual integer definition,
// never invent a default or copy arbitrary SQL from the live schema.
function deltaRcNpvLockMigration($conn,string $mother,string $child): ?string {
    deltaMoveIdent($mother);deltaMoveIdent($child);
    if($mother===$child)return null;
    $source=deltaMoveOne($conn,"SELECT COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='".$mother."' AND TABLE_NAME='server_plans' AND COLUMN_NAME='npv_lock'");
    if(!$source||in_array('npv_lock',deltaMoveColumns($conn,$child,'server_plans'),true))return null;
    $type=strtolower(trim((string)$source['COLUMN_TYPE']));
    if(!preg_match('/^(tinyint|smallint|mediumint|int|integer|bigint)(\([1-9][0-9]?\))?( unsigned)?$/D',$type)||trim((string)$source['EXTRA'])!==''){
        throw new DeltaMoveBlocked('تعریف ستون npv_lock در مادر نیاز به بررسی دستی دارد (نوع ستون پشتیبانی نشده).');
    }
    $nullable=$source['IS_NULLABLE']==='YES';
    $default=$source['COLUMN_DEFAULT'];
    if($default===null||strtoupper((string)$default)==='NULL'){
        if(!$nullable)throw new DeltaMoveBlocked('ستون npv_lock در مادر مقدار پیش‌فرض ندارد؛ تغییر خودکار امن نیست.');
        $ddl=$type.' NULL DEFAULT NULL';
    }else{
        $default=(string)$default;
        if(!preg_match('/^-?[0-9]{1,20}$/D',$default))throw new DeltaMoveBlocked('مقدار پیش‌فرض npv_lock نیاز به بررسی دستی دارد.');
        $ddl=$type.($nullable?' NULL':' NOT NULL').' DEFAULT '.$default;
    }
    return "ALTER TABLE ".deltaMoveTable($child,'server_plans')." ADD COLUMN ".deltaMoveIdent('npv_lock')." ".$ddl;
}
function deltaRcSchemaDifference(array $mother,array $child): string {
    $onlyM=array_values(array_diff($mother,$child));$onlyC=array_values(array_diff($child,$mother));
    if(!$onlyM&&!$onlyC)return '';
    return "\nفقط در مادر: ".($onlyM?implode('، ',$onlyM):'—')."\nفقط در نمایندگی: ".($onlyC?implode('، ',$onlyC):'—');
}
function deltaRcRead($conn,string $db,string $table,string $filter='',bool $lock=false): array {
    $rows=deltaMoveRows($conn,"SELECT * FROM ".deltaMoveTable($db,$table).$filter." ORDER BY id".($lock?' FOR UPDATE':''));
    $out=[];foreach($rows as $r)$out[(int)$r['id']]=$r;return $out;
}
function deltaRcSource($conn,string $mother,bool $lock=false): array {
    $info=deltaRcRead($conn,$mother,'server_info',' WHERE active=1',$lock);
    $cfg=deltaRcRead($conn,$mother,'server_config','',$lock);
    $cats=deltaRcRead($conn,$mother,'server_categories',' WHERE active=1',$lock);
    $plans=deltaRcRead($conn,$mother,'server_plans',' WHERE active=1',$lock);
    $panels=[];$pg=[];
    foreach($info as $id=>$row){
        if(!isset($cfg[$id])||trim((string)$cfg[$id]['panel_url'])==='')throw new DeltaMoveBlocked('اطلاعات پنل #'.$id.' ناقص است.');
        $panels[$id]=$cfg[$id];
    }
    foreach($plans as $id=>$p){
        $sid=(int)$p['server_id'];$cid=(int)$p['catid'];
        if(!isset($panels[$sid]))throw new DeltaMoveBlocked('پنل پلن #'.$id.' در فهرست پنل‌های تکمیل‌شده نیست.');
        if($cid!==0&&!isset($cats[$cid]))throw new DeltaMoveBlocked('دسته پلن #'.$id.' موجود نیست.');
        if(strtolower((string)$p['type'])==='pasarguard'){
            if(strtolower((string)$panels[$sid]['type'])!=='pasarguard')throw new DeltaMoveBlocked('نوع پنل و پلن ناسازگار است.');
            $pg[$sid]=true;
        }
    }
    // Stock counts can change during the group-selection flow; other catalog
    // changes invalidate the preview. No secrets are put in the chat or draft.
    $i=$info;$p=$plans;
    foreach($i as &$r)unset($r['ucount']);unset($r);
    foreach($p as &$r)unset($r['acount']);unset($r);
    return ['info'=>$info,'panels'=>$panels,'cats'=>$cats,'plans'=>$plans,'pg'=>array_keys($pg),'hash'=>hash('sha256',serialize([$i,$panels,$cats,$p]))];
}
function deltaRcGroupConfig($raw,int $gid): string {
    if($gid<=0)throw new DeltaMoveBlocked('گروه پاسارگارد معتبر نیست.');
    $raw=trim((string)$raw);$cfg=[];
    if($raw!==''&&$raw!=='/empty'){
        $cfg=json_decode($raw,true);
        if(!is_array($cfg))throw new DeltaMoveBlocked('تنظیمات گروه یکی از پلن‌ها قابل خواندن نیست.');
    }
    unset($cfg['group_id']);$cfg['group_ids']=[$gid];
    $json=json_encode($cfg,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    if(mb_strlen($json,'UTF-8')>500)throw new DeltaMoveBlocked('تنظیمات گروه از ظرفیت ستون پلن بیشتر است.');
    return $json;
}
function deltaRcGroupIs($raw,int $gid): bool {
    $v=json_decode((string)$raw,true);
    if(!is_array($v))return false;
    $ids=array_map('intval',(array)($v['group_ids']??[]));
    if((int)($v['group_id']??0)>0)$ids[]=(int)$v['group_id'];
    $ids=array_values(array_unique(array_filter($ids)));
    return $ids===[$gid];
}
function deltaRcInsert($conn,string $db,string $table,array $row,?int $id=null): int {
    unset($row['id']);if($id!==null)$row=['id'=>$id]+$row;
    $cols=implode(',',array_map('deltaMoveIdent',array_keys($row)));
    $st=$conn->prepare("INSERT INTO ".deltaMoveTable($db,$table)." ($cols) VALUES (".implode(',',array_fill(0,count($row),'?')).")");
    if(!$st)throw new RuntimeException('catalog insert prepare');
    $values=array_values($row);$st->bind_param(str_repeat('s',count($values)),...$values);
    if(!$st->execute()||$st->affected_rows!==1)throw new RuntimeException('catalog insert failed');
    $new=$id??(int)$conn->insert_id;$st->close();
    if($new<=0)throw new RuntimeException('catalog id missing');
    $read=deltaMoveOne($conn,"SELECT * FROM ".deltaMoveTable($db,$table)." WHERE id=$new");
    if(!$read||!deltaMoveSameFields($row,$read,['id']))throw new RuntimeException('catalog readback mismatch');
    return $new;
}
function deltaRcMatch(array $rows,callable $predicate): ?int {
    $ids=[];foreach($rows as $id=>$r)if($predicate($r))$ids[]=(int)$id;
    if(count($ids)>1)throw new DeltaMoveBlocked('چند مورد مشابه در نمایندگی وجود دارد؛ ابتدا موارد تکراری را بررسی کنید.');
    return $ids[0]??null;
}
function deltaRcCopy($conn,string $mother,int $rid,string $hash,array $groups): array {
    if($rid<=0)throw new DeltaMoveBlocked('ربات مقصد معتبر نیست.');
    if(!$conn->begin_transaction())throw new RuntimeException('catalog transaction failed');
    try{
        $target=deltaRaTarget($conn,$mother,$rid,true);$child=$target['db'];
        $rb=deltaMoveTable($mother,'reseller_bots');
        $active=deltaMoveOne($conn,"SELECT status,expires_at FROM $rb WHERE id=$rid");
        if((int)$active['status']!==1||((int)$active['expires_at']>0&&(int)$active['expires_at']<=time()))throw new DeltaMoveBlocked('نمایندگی فعال نیست.');
        $mapTable=deltaMoveTable($mother,'delta_reseller_catalog_map');
        if(deltaMoveEngine($conn,$mother,'reseller_bots')!=='INNODB'||deltaMoveEngine($conn,$mother,'delta_reseller_catalog_map')!=='INNODB')throw new DeltaMoveBlocked('ابتدا آپدیت دیتابیس را اجرا کنید.');
        foreach(['server_info','server_config','server_categories','server_plans'] as $table){
            foreach([$mother,$child] as $db)if(deltaMoveEngine($conn,$db,$table)!=='INNODB')throw new DeltaMoveBlocked('جدول '.$table.' برای کپی تراکنشی آماده نیست؛ آپدیت را کامل کنید.');
            $x=deltaMoveColumns($conn,$mother,$table);$y=deltaMoveColumns($conn,$child,$table);sort($x);sort($y);
            if($x!==$y)throw new DeltaMoveBlocked('ساختار جدول '.$table.' در مادر و نمایندگی یکسان نیست.'.deltaRcSchemaDifference($x,$y));
        }
        $src=deltaRcSource($conn,$mother,true);
        if(!hash_equals($hash,$src['hash']))throw new DeltaMoveBlocked('پنل یا پلن مادر تغییر کرده است؛ پیش‌نمایش جدید بگیرید.');
        foreach($src['pg'] as $sid)if((int)($groups[$sid]??0)<=0)throw new DeltaMoveBlocked('گروه یکی از پنل‌های پاسارگارد انتخاب نشده است.');
        $existing=[];foreach(deltaMoveRows($conn,"SELECT kind,source_id,target_id FROM $mapTable WHERE rid=$rid FOR UPDATE") as $r)$existing[$r['kind']][(int)$r['source_id']]=(int)$r['target_id'];
        $record=function($kind,$sid,$did)use($conn,$mapTable,$rid,&$existing){
            if(isset($existing[$kind][$sid])){
                if($existing[$kind][$sid]!==$did)throw new DeltaMoveBlocked('نگاشت قبلی کاتالوگ ناسازگار است.');
                return;
            }
            if(in_array($did,$existing[$kind]??[],true))throw new DeltaMoveBlocked('دو مورد مادر به یک رکورد مقصد می‌رسند؛ کپی متوقف شد.');
            deltaMoveQuery($conn,"INSERT INTO $mapTable (rid,kind,source_id,target_id) VALUES ($rid,'$kind',$sid,$did)");
            $existing[$kind][$sid]=$did;
        };
        $info=deltaRcRead($conn,$child,'server_info','',true);$cfg=deltaRcRead($conn,$child,'server_config','',true);
        $cats=deltaRcRead($conn,$child,'server_categories','',true);$plans=deltaRcRead($conn,$child,'server_plans','',true);
        $counts=['panel'=>0,'category'=>0,'plan'=>0,'existing'=>0];$sm=[0=>0];$cm=[0=>0];
        foreach($src['panels'] as $sid=>$p){
            $did=$existing['panel'][$sid]??deltaRcMatch($cfg,fn($r)=>rtrim((string)$r['panel_url'],'/')===rtrim((string)$p['panel_url'],'/')&&(string)$r['username']===(string)$p['username']);
            if($did!==null){
                if(!isset($info[$did],$cfg[$did])||(int)$info[$did]['active']!==1||!deltaMoveSameFields($p,$cfg[$did],['id']))throw new DeltaMoveBlocked('پنل مشابه مقصد تنظیمات متفاوت دارد؛ پنل موجود تغییر نکرد.');
                $counts['existing']++;
            }else{
                // Both tables share the same local ID. Pick an unused ID in both.
                $next=1;
                foreach(['server_info','server_config'] as $table){
                    $r=deltaMoveOne($conn,"SELECT AUTO_INCREMENT AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA='".$child."' AND TABLE_NAME='".$table."'");
                    $next=max($next,(int)($r['n']??1));
                }
                $did=max($next,max(0,...array_keys($info),...array_keys($cfg))+1);
                deltaRcInsert($conn,$child,'server_info',$src['info'][$sid],$did);
                deltaRcInsert($conn,$child,'server_config',$p,$did);
                $info[$did]=['id'=>$did]+$src['info'][$sid];$cfg[$did]=['id'=>$did]+$p;
                $counts['panel']++;
            }
            $sm[$sid]=$did;$record('panel',$sid,$did);
        }
        $pending=$src['cats'];
        while($pending){
            $progress=false;
            foreach($pending as $sid=>$r){
                $parent=(int)$r['parent'];$srv=(int)$r['server_id'];
                if(!isset($cm[$parent]))continue;
                if(!isset($sm[$srv]))throw new DeltaMoveBlocked('پنل دسته‌بندی #'.$sid.' پیدا نشد.');
                $r['parent']=$cm[$parent];$r['server_id']=(string)$sm[$srv];
                $did=$existing['category'][$sid]??deltaRcMatch($cats,fn($v)=>(string)$v['title']===(string)$r['title']&&(int)$v['parent']===(int)$r['parent']&&(int)$v['server_id']===(int)$r['server_id']);
                if($did!==null){
                    if(!isset($cats[$did])||(int)$cats[$did]['parent']!==(int)$r['parent']||(int)$cats[$did]['server_id']!==(int)$r['server_id']||(int)$cats[$did]['active']!==1)throw new DeltaMoveBlocked('دسته‌بندی موجود مقصد سازگار نیست.');
                    $counts['existing']++;
                }else{$did=deltaRcInsert($conn,$child,'server_categories',$r);$cats[$did]=['id'=>$did]+$r;$counts['category']++;}
                $cm[$sid]=$did;$record('category',$sid,$did);unset($pending[$sid]);$progress=true;
            }
            if(!$progress)throw new DeltaMoveBlocked('ساختار دسته‌بندی مادر ناقص یا حلقوی است.');
        }
        foreach($src['plans'] as $sid=>$r){
            $sourceServer=(int)$r['server_id'];$r['server_id']=$sm[$sourceServer];$r['catid']=$cm[(int)$r['catid']];
            $pg=strtolower((string)$r['type'])==='pasarguard';
            if($pg)$r['custom_sni']=deltaRcGroupConfig($r['custom_sni']??null,(int)$groups[$sourceServer]);
            $did=$existing['plan'][$sid]??deltaRcMatch($plans,fn($v)=>(string)$v['title']===(string)$r['title']&&(int)$v['server_id']===(int)$r['server_id']&&(int)$v['catid']===(int)$r['catid']&&(string)$v['type']===(string)$r['type']&&(string)$v['protocol']===(string)$r['protocol']&&(float)$v['volume']===(float)$r['volume']&&(float)$v['days']===(float)$r['days']);
            if($did!==null){
                if(!isset($plans[$did])||(int)$plans[$did]['server_id']!==(int)$r['server_id']||(int)$plans[$did]['catid']!==(int)$r['catid']||(int)$plans[$did]['active']!==1||($pg&&!deltaRcGroupIs($plans[$did]['custom_sni']??null,(int)$groups[$sourceServer])))throw new DeltaMoveBlocked('پلن موجود #'.$did.' در مقصد ناسازگار است یا گروه دیگری دارد؛ برای حفظ فروش‌های قبلی تغییر نکرد.');
                $counts['existing']++;
            }else{$did=deltaRcInsert($conn,$child,'server_plans',$r);$plans[$did]=['id'=>$did]+$r;$counts['plan']++;}
            $record('plan',$sid,$did);
        }
        if(!$conn->commit())throw new RuntimeException('catalog commit failed');
        return $counts;
    }catch(Throwable $e){$conn->rollback();throw $e;}
}
// Catalog is insert-only. The ordinary shared host guard remains held
// throughout the request, excluding the updater and ownership migration.
// The registry row and catalog tables are locked inside the InnoDB transaction;
// unrelated normal requests need not release their shared host locks.
function deltaRcRun($conn,string $mother,int $rid,string $hash,array $groups): array {
    if(!is_resource($GLOBALS['deltaMoveGuard']??null))throw new DeltaMoveBlocked('قفل هماهنگی ربات آماده نیست؛ آپدیت ربات را کامل کنید.');
    $old=(int)deltaMoveOne($conn,"SELECT @@SESSION.innodb_lock_wait_timeout AS n")['n'];
    deltaMoveQuery($conn,"SET SESSION innodb_lock_wait_timeout=5");
    try{return deltaRcCopy($conn,$mother,$rid,$hash,$groups);}
    finally{
        try{deltaMoveQuery($conn,"SET SESSION innodb_lock_wait_timeout=".$old);}
        catch(Throwable $e){error_log('Delta catalog session timeout restore failed');}
    }
}
function deltaRcSave(array $d): void {
    setUser('rcDraft_'.$d['rid'].'_'.$d['nonce'],'step');setUser(json_encode($d,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'temp');
}
function deltaRcNext(array $d,array $src,int $page=0): void {
    $rid=$d['rid'];$n=$d['nonce'];$sid=null;
    foreach($src['pg'] as $s)if(!isset($d['groups'][$s])){$sid=$s;break;}
    $back=[['text'=>'❌ انصراف','callback_data'=>'rcCancel_'.$rid.'_'.$n]];
    if($sid===null){
        $msg="✅ <b>پیش‌نمایش نهایی کپی</b>\nپنل: ".count($src['panels'])."\nدسته‌بندی: ".count($src['cats'])."\nپلن: ".count($src['plans'])."\n";
        foreach($d['groups'] as $s=>$g)$msg.="\n".deltaSvcEsc($src['info'][$s]['title']).": ".deltaSvcEsc($g['name'])." (#".$g['id'].")";
        $msg.="\n\nفقط موارد جدید اضافه می‌شوند. موارد موجود و سرویس‌های مشتریان تغییر نمی‌کنند. ظرفیت و قیمت اولیه از مادر کپی می‌شوند و سهمیه نمایندگی مستقل باقی می‌ماند.";
        sendMessage($msg,deltaSvcKb([[['text'=>'✅ تأیید نهایی و کپی','callback_data'=>'rcRun_'.$rid.'_'.$n]],$back]),'HTML');return;
    }
    $groups=pasarguardFetchGroups($sid);
    if(!$groups)throw new DeltaMoveBlocked('گروه‌های پنل #'.$sid.' دریافت نشد؛ هیچ چیزی کپی نشد.');
    $page=max(0,min($page,(int)floor((count($groups)-1)/12)));$rows=[];
    foreach(array_slice($groups,$page*12,12) as $g){
        $gid=(int)$g['id'];if($gid<=0)continue;
        $rows[]=[['text'=>'🟢 '.mb_substr((string)$g['name'],0,55,'UTF-8').' #'.$gid,'callback_data'=>'rcPick_'.$rid.'_'.$n.'_'.$sid.'_'.$gid]];
    }
    $nav=[];if($page>0)$nav[]=['text'=>'⬅️ قبلی','callback_data'=>'rcPage_'.$rid.'_'.$n.'_'.($page-1)];
    if(($page+1)*12<count($groups))$nav[]=['text'=>'➡️ بعدی','callback_data'=>'rcPage_'.$rid.'_'.$n.'_'.($page+1)];
    if($nav)$rows[]=$nav;$rows[]=$back;
    sendMessage("🌐 <b>انتخاب گروه پاسارگارد</b>\nپنل: ".deltaSvcEsc($src['info'][$sid]['title'])."\nگروه مورد نظر را برای همه پلن‌های این پنل در نمایندگی انتخاب کنید.",deltaSvcKb($rows),'HTML');
}
function deltaRcHandle(): bool {
    global $connection,$mainDbName,$data,$userInfo;
    $d=(string)($data??'');
    if(!preg_match('/^rc(Open|Begin|Pick|Page|Run|Cancel)_(\d+)(?:_([a-f0-9]{12}))?(?:_(\d+))?(?:_(\d+))?$/D',$d,$m))return false;
    if(!deltaRaAllowed()){answerQuery('دسترسی مجاز نیست.',true);return true;}
    answerQuery();$rid=(int)$m[2];$act=$m[1];$n=$m[3]??'';
    try{
        deltaRaTarget($connection,$mainDbName,$rid);
        if($act==='Open'){
            $src=deltaRcSource($connection,$mainDbName);$n=bin2hex(random_bytes(6));
            $draft=['rid'=>$rid,'nonce'=>$n,'hash'=>$src['hash'],'until'=>time()+1800,'groups'=>[]];
            deltaRcSave($draft);
            sendMessage("📦 <b>اضافه کردن پنل و پلن</b>\n\nنمایندگی #".$rid."\nپنل: ".count($src['panels'])."\nدسته‌بندی: ".count($src['cats'])."\nپلن: ".count($src['plans'])."\n\nپس از تأیید، گروه هر پنل پاسارگارد را انتخاب می‌کنید. هنوز هیچ داده‌ای کپی نمی‌شود.",deltaSvcKb([[['text'=>'✅ تأیید و انتخاب گروه','callback_data'=>'rcBegin_'.$rid.'_'.$n]],[['text'=>'❌ انصراف','callback_data'=>'rcCancel_'.$rid.'_'.$n]]]),'HTML');return true;
        }
        $draft=json_decode((string)($userInfo['temp']??''),true);
        if(($userInfo['step']??'')!=='rcDraft_'.$rid.'_'.$n||!is_array($draft)||($draft['rid']??0)!==$rid||($draft['nonce']??'')!==$n||($draft['until']??0)<time())throw new DeltaMoveBlocked('پیش‌نمایش منقضی شده؛ دوباره شروع کنید.');
        if($act==='Cancel'){setUser('none','step');setUser('','temp');sendMessage('کپی لغو شد.');return true;}
        $src=deltaRcSource($connection,$mainDbName);
        if(!hash_equals($draft['hash'],$src['hash']))throw new DeltaMoveBlocked('کاتالوگ مادر تغییر کرده؛ دوباره شروع کنید.');
        if($act==='Begin'||$act==='Page'){deltaRcNext($draft,$src,(int)($m[4]??0));return true;}
        if($act==='Pick'){
            $sid=(int)($m[4]??0);$gid=(int)($m[5]??0);$next=null;
            foreach($src['pg'] as $s)if(!isset($draft['groups'][$s])){$next=$s;break;}
            if($next!==$sid)throw new DeltaMoveBlocked('انتخاب گروه مربوط به مرحله فعلی نیست.');
            $found=null;foreach(pasarguardFetchGroups($sid) as $g)if((int)$g['id']===$gid){$found=$g;break;}
            if(!$found)throw new DeltaMoveBlocked('گروه انتخابی دیگر در پنل موجود نیست.');
            $draft['groups'][$sid]=['id'=>$gid,'name'=>mb_substr((string)$found['name'],0,100,'UTF-8')];deltaRcSave($draft);deltaRcNext($draft,$src);return true;
        }
        $groups=[];
        foreach($src['pg'] as $sid){
            $gid=(int)($draft['groups'][$sid]['id']??0);$ok=false;
            foreach(pasarguardFetchGroups($sid) as $g)if((int)$g['id']===$gid&&$gid>0){$ok=true;break;}
            if(!$ok)throw new DeltaMoveBlocked('گروه پنل #'.$sid.' تأیید نشد؛ کپی انجام نشد.');
            $groups[$sid]=$gid;
        }
        $r=deltaRcRun($connection,$mainDbName,$rid,$draft['hash'],$groups);
        setUser('none','step');setUser('','temp');
        sendMessage("✅ کپی پنل و پلن انجام شد.\nپنل جدید: ".$r['panel']."\nدسته جدید: ".$r['category']."\nپلن جدید: ".$r['plan']."\nموارد موجود و حفظ‌شده: ".$r['existing'],deltaSvcKb([[['text'=>'🔙 بازگشت','callback_data'=>'adminResBot_'.$rid]]]));
    }catch(DeltaMoveBlocked $e){sendMessage('⚠️ '.deltaSvcEsc($e->getMessage()),deltaSvcKb([[['text'=>'🔙 بازگشت','callback_data'=>'adminResBot_'.$rid]]]),'HTML');}
    catch(Throwable $e){
        if($act==='Run'&&isset($draft)&&in_array((int)$e->getCode(),[1205,1213],true)){
            sendMessage('⚠️ جدول‌های مقصد موقتاً مشغول هستند. هیچ رکوردی از این عملیات ثبت نشده است. می‌توانید با همان گروه دوباره تلاش کنید.',deltaSvcKb([[['text'=>'🔄 تلاش مجدد کپی','callback_data'=>'rcRun_'.$rid.'_'.$n]],[['text'=>'❌ انصراف','callback_data'=>'rcCancel_'.$rid.'_'.$n]]]));return true;
        }
        error_log('Delta catalog copy failed: '.(int)$e->getCode());sendMessage('❌ کپی تأیید نشد؛ وضعیت مقصد را بررسی کنید.');
    }
    setUser('none','step');setUser('','temp');return true;
}
