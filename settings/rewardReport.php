<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__ . "/../baseInfo.php";

// Support running for reseller bots (child bots) from CLI / cron
$bid = 0;
if(isset($_GET['bid'])) $bid = (int)$_GET['bid'];
if(php_sapi_name() === 'cli'){
    $bid = (int)($argv[1] ?? $bid);
}
if($bid > 0){
    $_GET['bid'] = $bid; // let config.php switch token + DB
}

require_once __DIR__ . "/../config.php";
require_once __DIR__ . "/../delta_app_real_checkout.php";

// If running on mother (no bid), also run for all active reseller bots
if($bid <= 0){
    if(function_exists('ensureResellerTables')){
        ensureResellerTables();
        $res = $connection->query("SELECT `id` FROM `reseller_bots` WHERE `status`=1 AND `is_deleted`=0");
        if($res){
            while($r = $res->fetch_assoc()){
                $rid = (int)$r['id'];
                if($rid <= 0) continue;
                $cmd = 'nohup php ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg((string)$rid) . ' >/dev/null 2>&1 &';
                @shell_exec($cmd);
            }
        }
    }
}

$sellState=$botState['sellState']=="off"?"خاموش ❌":"روشن ✅";
$searchState=$botState['searchState']=="off"?"خاموش ❌":"روشن ✅";
$rewaredTime = ($botState['rewaredTime']??0);
$rewaredChannel = $botState['rewardChannel'];

if($rewaredTime>0 && $rewaredChannel != null){
    $lastTime = $botState['lastRewardMessage']??0;
    if(time() > $lastTime){
        $time = time() - ($rewaredTime * 60 * 60);
        
        $stmt = $connection->prepare("SELECT SUM(price) as total FROM `pays` WHERE `request_date` > ? AND (`state` = 'paid' OR `state` = 'approved')");
        $stmt->bind_param("i", $time);
        $stmt->execute();
        $totalRewards = number_format($stmt->get_result()->fetch_assoc()['total']);
        $stmt->close();
        
        $botState['lastRewardMessage']=time() + ($rewaredTime * 60 * 60);
        
        $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'BOT_STATES'");
        $stmt->execute();
        $isExists = $stmt->get_result();
        $stmt->close();
        if($isExists->num_rows>0) $query = "UPDATE `setting` SET `value` = ? WHERE `type` = 'BOT_STATES'";
        else $query = "INSERT INTO `setting` (`type`, `value`) VALUES ('BOT_STATES', ?)";
        $newData = json_encode($botState);
        
        $stmt = $connection->prepare($query);
        $stmt->bind_param("s", $newData);
        $stmt->execute();
        $stmt->close();

        $todayStart = strtotime('today');
        $topText = "";
        $stmt = $connection->prepare("SELECT p.user_id, SUM(p.price) AS total, COUNT(*) AS cnt, u.name, u.username FROM pays p LEFT JOIN users u ON u.userid=p.user_id WHERE p.request_date>=? AND p.type<>'INCREASE_WALLET' AND p.state IN ('paid','approved') GROUP BY p.user_id,u.name,u.username ORDER BY total DESC,p.user_id ASC LIMIT 5");
        if($stmt){
            $stmt->bind_param("i",$todayStart); $stmt->execute(); $top=$stmt->get_result(); $stmt->close();
            $rank=1;
            while($tr=$top->fetch_assoc()){
                $nm=trim((string)($tr['name']??'')); $un=trim((string)($tr['username']??''));
                $label=$nm!==''?$nm:($un!==''?'@'.$un:(string)$tr['user_id']);
                $topText .= "\n{$rank}) {$label} | ".number_format((int)$tr['total'])." تومان | ".(int)$tr['cnt']." خرید";
                $rank++;
            }
        }
        if($topText==='') $topText="\nهنوز خریدی ثبت نشده است.";

        $txt = "⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
🔰 درآمد من در $rewaredTime ساعت گذشته

💰 مبلغ: $totalRewards تومان

🏆 بیشترین خریدهای امروز:
$topText

☑️ $channelLock

";
        sendMessage($txt, null, null, $rewaredChannel);
    }
}    

$deltaForcedExists = false;
$deltaForcedQ = $connection->query("SELECT id FROM setting WHERE type LIKE 'USER_FORCE_AUTOAPPROVE_%' AND value='1' LIMIT 1");
if($deltaForcedQ && $deltaForcedQ->num_rows>0) $deltaForcedExists = true;

// Mother: main switch is authoritative; SMS/manual mode cannot use legacy
// exceptions. Reseller behavior is intentionally unchanged.
// Recover paid app orders independently of new receipt processing.
// Never claim or deliver these orders in a reseller bot.
if(empty($isChildBot)){
    try{
        if(daRow($connection,"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='delta_app_real_orders'")){
            $recover=daRows($connection,"SELECT o.pay_hash FROM delta_app_real_orders o JOIN pays p ON BINARY p.hash_id=BINARY o.pay_hash AND p.user_id=o.buyer AND p.type='DELTA_APP_BUY' WHERE o.state IN ('pending','paid','provisioning') AND ((o.method='card' AND p.state IN ('paid','approved')) OR (o.method='wallet' AND p.state='paid_with_wallet')) ORDER BY o.id LIMIT 10");
            foreach($recover as $item){
                try{daRealDeliverPaidHash($connection,(string)$item['pay_hash']);}
                catch(Throwable $e){error_log('Delta app paid recovery: '.get_class($e));}
            }
        }
    }catch(Throwable $e){error_log('Delta app recovery unavailable');}
}
$receiptMode=deltaReceiptApprovalMode($botState,!empty($isChildBot));
$smsMode=$receiptMode==='sms';
if($smsMode){
    try{deltaSmsReconcileSettled();}
    catch(Throwable $e){error_log('Delta SMS settled reconciliation unavailable');}
}
if($smsMode || deltaLegacyReceiptWorkerAllowed($botState,!empty($isChildBot),$deltaForcedExists)){
    $date = strtotime("-" . ($botState['cartToCartAutoAcceptTime']??10) . " minutes");
    $autoFrom = function_exists('deltaAutoApproveFrom') ? deltaAutoApproveFrom() : 0;
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `state` = 'have_sent' ORDER BY `id` ASC");
    $stmt->execute();
    $info = $stmt->get_result();
    $stmt->close();

    while($payInfo = $info->fetch_assoc()){
        $time = time();
        $rowId = $payInfo['id'];
        $price = $payInfo['price'];
        $user_id = $payInfo['user_id'];
        $payType = $payInfo['type'];
        $deviceId = $payInfo['device_id'];
        if(getSettingValue('AUTOAPPROVE_FAILED_'.(int)$rowId,'0')==='1') continue;
        // A photo and transaction hash do not prove an on-chain USDT deposit.
        // Crypto receipts must remain in the administrator's review queue.
        if(function_exists('deltaIsUsdtInvoice') && deltaIsUsdtInvoice($payInfo['hash_id'])) continue;
        // The invoice date is not a receipt date. Legacy receipts without a
        // submission marker always remain available for manual review.
        if(!function_exists('deltaReceiptHasSubmissionMarker') || !deltaReceiptHasSubmissionMarker($payInfo['hash_id'])) continue;
        if($payType==='DELTA_APP_BUY'){
            // No receipt-only legacy auto acceptance for the app.
            if(!$smsMode||!empty($isChildBot))continue;
            try{
                $appOrder=daRow($connection,'SELECT * FROM delta_app_real_orders WHERE pay_hash=? AND buyer=?','si',$payInfo['hash_id'],(int)$user_id);
                if(!$appOrder||$appOrder['state']!=='pending'||$appOrder['method']!=='card'||(int)$appOrder['price']!==(int)$price)continue;
            }catch(Throwable $e){continue;}
        }
        if(!in_array($payType,['INCREASE_WALLET','BUY_SUB','RENEW_ACCOUNT','RENEW_SCONFIG','DELTA_APP_BUY'],true)
            && !preg_match('/^INCREASE_(?:DAY|VOLUME)_\d+_\d+$/',$payType)
            && !preg_match('/^PG_RENEW_(?:FULL|VOLUME|DAY)_\d+_\d+$/',$payType)) continue;
        
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $userinfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();


        $policy=function_exists('deltaAutoApprovePolicy') ? deltaAutoApprovePolicy($user_id) : 'normal';
        if($policy==='never') continue;
        $forcedAuto = !$smsMode && $policy==='always';
        $receiptAt = function_exists('deltaReceiptSubmittedAt')
            ? deltaReceiptSubmittedAt($payInfo['hash_id'] ?? '', (int)$payInfo['request_date'])
            : (int)$payInfo['request_date'];
        $smsBinding=null;
        if($smsMode){
            try{$smsBinding=deltaSmsReviewQueuedBinding($payInfo)??deltaSmsFindBinding($payInfo,$receiptAt);}
            catch(Throwable $e){error_log('Delta SMS matching unavailable');continue;}
            if(!$smsBinding) continue;
        }elseif($forcedAuto){
            // Enabling the per-user exception must never sweep in that user's older receipts.
            $forceFrom = function_exists('deltaForceAutoApproveFrom') ? deltaForceAutoApproveFrom($user_id) : 0;
            if($forceFrom > 0 && $receiptAt < $forceFrom) continue;
        }else{
            // If the global switch is off, only explicitly forced users may pass.
            if(($botState['cartToCartAutoAcceptState']??'off')!=="on") continue;
            // Delay and reset baseline are based on the actual receipt submission time,
            // not on when the invoice itself was originally created.
            if($receiptAt > $date) continue;
            if($autoFrom > 0 && $receiptAt < $autoFrom) continue;
        }

        if(!$smsMode && !$forcedAuto){
            if($userinfo['is_agent'] == 1 && ($botState['cartToCartAutoAcceptType']??2) == 1) continue;
            elseif($userinfo['is_agent'] != 1 && ($botState['cartToCartAutoAcceptType']??2) == 0) continue;
        }
        
        $agentBought = $payInfo['agent_bought'];
        
        // Mother mode and event claims are checked atomically at the invoice claim.
        if(empty($isChildBot)){
            if(!deltaSmsClaimInvoice($payInfo,$smsBinding,$receiptMode)) continue;
        }else{
            $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'paid' WHERE `id` =? AND `state`='have_sent'");
            $stmt->bind_param("i", $rowId);$stmt->execute();
            $claimed=$stmt->affected_rows===1;$stmt->close();
            if(!$claimed) continue;
        }

        if($payType==='DELTA_APP_BUY'){
            try{
                $delivery=daRealDeliverPaidHash($connection,(string)$payInfo['hash_id']);
                if(!empty($smsBinding['admin_review']))deltaSmsReviewDelivered($smsBinding);
                deltaSyncAutoApprovedReceiptMessages($payInfo);

            }catch(Throwable $e){
                // The event remains claimed and payment remains settled.
                // Recovery uses the same reserved account, never another debit.
                error_log('Delta app delivery pending: '.get_class($e));
                sendMessage('✅ پرداخت تأیید شد؛ تحویل سرویس در انتظار تکمیل است. دوباره واریز نکنید.',null,'HTML',(int)$user_id);
            }
            continue;
        }
        $autoReport=null;
        unset($remark);
        $track = function_exists('deltaTrackingCode') ? deltaTrackingCode($payInfo['hash_id'] ?? '') : ($payInfo['hash_id'] ?? '');
        $mode = $smsMode ? (!empty($smsBinding['admin_review'])?'تطبیق پیامک با کد پیگیری توسط مدیریت':'تأیید پیامکی Delta SMS Bridge') : ($forcedAuto ? 'استثنای همیشگی کاربر' : 'تأیید خودکار عمومی');
        $receiptKind = getSettingValue('RECEIPT_KIND_'.sha1((string)$payInfo['hash_id']),'photo')==='text'?'متنی / پیامک':'تصویری';
        $nm = trim((string)($userinfo['name'] ?? ''));
        $un = trim((string)($userinfo['username'] ?? ''));
        $detail='';
        if($payType==='BUY_SUB' || $payType==='RENEW_SCONFIG'){
            $pid=(int)$payInfo['plan_id'];
            $planStmt=$connection->prepare('SELECT title,volume,days FROM server_plans WHERE id=? LIMIT 1');
            $planStmt->bind_param('i',$pid); $planStmt->execute(); $plan=$planStmt->get_result()->fetch_assoc(); $planStmt->close();
            if($plan){
                $detail.='📦 پلن: '.htmlspecialchars((string)$plan['title'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')."\n";
                $detail.='🔋 حجم: '.($payType==='BUY_SUB' && (int)$payInfo['volume']>0 ? $payInfo['volume'] : $plan['volume'])." گیگ\n";
                $detail.='⏰ مدت: '.($payType==='BUY_SUB' && (int)$payInfo['day']>0 ? $payInfo['day'] : $plan['days'])." روز\n";
            }
            if($payType==='RENEW_SCONFIG'){
                $conf=json_decode((string)$payInfo['description'],true);
                $detail.='🔮 سرویس: '.htmlspecialchars((string)($conf['remark']??'-'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')."\n";
            }
        }elseif($payType==='RENEW_ACCOUNT' || preg_match('/^(?:INCREASE_(?:DAY|VOLUME)|PG_RENEW_(?:FULL|VOLUME|DAY))_(\d+)_/',$payType,$orderMatch)){
            $oid=$payType==='RENEW_ACCOUNT'?(int)$payInfo['plan_id']:(int)$orderMatch[1];
            $orderStmt=$connection->prepare('SELECT remark FROM orders_list WHERE id=? LIMIT 1');
            $orderStmt->bind_param('i',$oid); $orderStmt->execute(); $order=$orderStmt->get_result()->fetch_assoc(); $orderStmt->close();
            if($order) $detail.='🔮 سرویس: '.htmlspecialchars((string)$order['remark'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')."\n";
        }
        $autoReport = "🤖 گزارش تأیید خودکار رسید\n\n".
            "👤 آیدی عددی: <code>{$user_id}</code>\n".
            "👨‍💼 نام: ".htmlspecialchars($nm,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')."\n".
            "⚡️ نام کاربری: ".htmlspecialchars($un,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')."\n".
            "🧾 نوع تراکنش: <code>".htmlspecialchars((string)$payType,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')."</code>\n".
            $detail.
            "💰 مبلغ: ".number_format((int)$price)." تومان\n".
            "🔖 کد پیگیری: <code>{$track}</code>\n".
            "⚙️ روش تأیید: {$mode}\n".
            ($smsMode ? "💳 مبلغ واقعی واریز: ".number_format((int)$smsBinding['amount_irr'])." ریال\n" : "").
            "📨 نوع رسید: {$receiptKind}\n".
            "📌 وضعیت: تأیید شد و سفارش انجام شد\n".
            "🕒 زمان: ".date('Y-m-d H:i:s');

        if($payType == "INCREASE_WALLET"){
            $stmt = $connection->prepare("UPDATE `users` SET `wallet` = `wallet` + ? WHERE `userid` = ?");
            $stmt->bind_param("ii", $price, $user_id);
            $stmt->execute();
            $stmt->close();
            
            sendMessage(deltaAppendTracking("افزایش حساب شما با موفقیت تأیید شد\n✅ مبلغ " . number_format($price). " تومان به حساب شما اضافه شد",$payInfo['hash_id']), null, 'HTML', $user_id);
        }
        elseif($payType == "BUY_SUB"){
            // A failed panel request needs human review, not a wallet refund.
            // Keep the receipt and its approval buttons available for retry.
            $awaitManualProvision = function($reason) use ($connection,$rowId,$payInfo,$user_id,$admin){
                $stmt=$connection->prepare("UPDATE pays SET state='need_admin' WHERE id=? AND state='paid'");
                $stmt->bind_param('i',$rowId); $stmt->execute(); $stmt->close();
                $track=deltaTrackingCode($payInfo['hash_id']);
                sendMessage("⏳ پرداخت شما تأیید شد، اما تحویل سرویس نیاز به بررسی مدیر دارد.\n🔖 کد پیگیری: <code>{$track}</code>",null,'HTML',$user_id);
                sendToAdmins("⚠️ تحویل خودکار سفارش <code>{$track}</code> انجام نشد: ".htmlspecialchars($reason,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')."\n👤 کاربر: <code>{$user_id}</code>\n".deltaOrderDetails($payInfo),getReceiptAdminKeyboard('accept'.$payInfo['hash_id'],'declineOffer'.$payInfo['hash_id'].'_'.$user_id,$user_id),'HTML');
            };
            $fid = $payInfo['plan_id']; 
            $volume = $payInfo['volume'];
            $days = $payInfo['day'];
            $description = $payInfo['description'];
            
            
            $acctxt = '';
            
            $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
            $stmt->bind_param("i", $fid);
            $stmt->execute();
            $file_detail = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            if($volume == 0 && $days == 0){
                $volume = $file_detail['volume'];
                $days = $file_detail['days'];
            }
            
            $date = time();
            $expire_microdate = floor(microtime(true) * 1000) + (864000 * $days * 100);
            $expire_date = $date + (86400 * $days);
            $type = $file_detail['type'];
            $protocol = $file_detail['protocol'];
            $price = $payInfo['price'];   
            
            $server_id = $file_detail['server_id'];
            $netType = $file_detail['type'];
            $acount = $file_detail['acount'];
            $inbound_id = $file_detail['inbound_id'];
            $limitip = $file_detail['limitip'];
            $rahgozar = $file_detail['rahgozar'];
            $customPath = $file_detail['custom_path'];
            $customPort = $file_detail['custom_port'];
            $customSni = $file_detail['custom_sni'];
            
            $accountCount = function_exists('xuiResolvePayAccountCount') ? xuiResolvePayAccountCount($payInfo) : (($payInfo['agent_count'] ?? 0) != 0 ? (int)$payInfo['agent_count'] : 1);
            if($accountCount>1)$autoReport.="\n🔢 تعداد اشتراک: ".$accountCount;
            $countStmt=$connection->prepare('SELECT COUNT(*) AS c FROM orders_list WHERE userid=? AND fileid=? AND transid=?');
            $hash=(string)$payInfo['hash_id'];
            $countStmt->bind_param('iis',$user_id,$fid,$hash); $countStmt->execute();
            $existing=min($accountCount,(int)($countStmt->get_result()->fetch_assoc()['c']??0)); $countStmt->close();
            $remainingCount=$accountCount-$existing;
            if($inbound_id != 0 && $acount < $remainingCount){
                $awaitManualProvision('ظرفیت کانکشن کافی نیست');
                continue;
            }
            if($inbound_id == 0) {
                $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
                $stmt->bind_param("i", $server_id);
                $stmt->execute();
                $server_info = $stmt->get_result()->fetch_assoc();
                $stmt->close();
            
                if((int)($server_info['ucount']??0) < $remainingCount) {
                    $awaitManualProvision('ظرفیت سرور کافی نیست');
                    continue;
                }
            }
        
            $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
            $stmt->bind_param("i", $server_id);
            $stmt->execute();
            $serverInfo = $stmt->get_result()->fetch_assoc();
            $serverTitle = $serverInfo['title'];
            $srv_remark = $serverInfo['remark'];
            $stmt->close();
        
            $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
            $stmt->bind_param("i", $server_id);
            $stmt->execute();
            $serverConfig = $stmt->get_result()->fetch_assoc();
            $serverType = $serverConfig['type'];
            $portType = $serverConfig['port_type'];
            $panelUrl = $serverConfig['panel_url'];
            $stmt->close();
            include_once '../phpqrcode/qrlib.php';
        
            define('IMAGE_WIDTH',540);
            define('IMAGE_HEIGHT',540);
            for($i = $existing+1; $i <= $accountCount; $i++){
                $eachPrice=intdiv((int)$price,$accountCount)+($i<=((int)$price%$accountCount)?1:0);
                $uniqid = generateRandomString(42,$protocol);
                
                $savedinfo = file_get_contents('temp.txt');
                $savedinfo = explode('-',$savedinfo);
                $port = $savedinfo[0] + 1;
                $last_num = $savedinfo[1] + 1;
                
                if($botState['remark'] == "digits"){
                    $rnd = rand(10000,99999);
                    $remark = "{$srv_remark}-{$rnd}";
                }
                elseif($botState['remark'] == "manual"){
                    $remark = $payInfo['description'];
                }
                else{
                    $rnd = rand(1111,99999);
                    $remark = "{$srv_remark}-{$user_id}-{$rnd}";
                }
                if(!empty($description)) $remark = $description;
                if($accountCount>1 && !empty($description)){
                    $meta=json_decode($description,true);
                    $remark=($meta['remark']??$description).'-'.$i;
                }
                if($portType == "auto"){
                    file_put_contents('temp.txt',$port.'-'.$last_num);
                }else{
                    $port = rand(1111,65000);
                }
                
                if($inbound_id == 0){    
                    if($serverType == "marzban" || $serverType == "pasarguard"){
                        $response = addMarzbanUser($server_id, $remark, $volume, $days, $fid);
                        if(is_object($response) && empty($response->success)){
                            if(($response->msg??'') == "User already exists"){
                                $remark .= rand(1111,99999);
                                $response = addMarzbanUser($server_id, $remark, $volume, $days, $fid);
                            }
                        }
                    }else{
                        $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid); 
                        if(is_object($response) && empty($response->success)){
                            if(strstr($response->msg??'', "Duplicate email")) $remark .= RandomString();
                            elseif(strstr($response->msg??'', "Port already exists")) $port = rand(1111,65000);
                            
                            $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid);
                        } 
                    }
                }else {
                    $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid); 
                    if(is_object($response) && empty($response->success)){
                        if(strstr($response->msg??'', "Duplicate email")) $remark .= RandomString();
        
                        $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid);
                    } 
                }
                
                if(is_null($response)){
                    $awaitManualProvision('اتصال به سرور برقرار نشد');
                    continue 2;
                }
                if($response == "inbound not Found"){
                    $awaitManualProvision('انباند با شناسه '.$inbound_id.' پیدا نشد');
                    continue 2;
                }
                if(!is_object($response) || empty($response->success)){
                    $awaitManualProvision('خطای پنل: '.(string)($response->msg??'پاسخ نامعتبر'));
                    continue 2;
                }
                
                if($serverType == "marzban" || $serverType == "pasarguard"){
                    $payload=xuiPreparePanelOrderPayload($server_id,$panelUrl,$serverType,$response,$remark,$inbound_id);
                    $subLink=$payload['subLink']; $token=$payload['token']; $uniqid=$payload['uuid'];
                    $vraylink=$payload['links']; $vray_link=$payload['json'];
                }else{
                    $token = RandomString(30);
                    $subLink = (xuiBotStateIsOn($botState, 'subLinkState', 'on') || xuiBotStateIsOn($botState, 'qrSubState', 'off'))?xuiResolveClientSubLink($server_id, $panelUrl, $response->sub_link ?? '', $inbound_id, $uniqid, $remark):"";
            
                    $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id, $rahgozar, $customPath, $customPort, $customSni);
                    $vray_link = json_encode($vraylink);
                }

                $agentBought = $payInfo['agent_bought'];
                
                $stmt = $connection->prepare("INSERT INTO `orders_list` 
                    (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`, `agent_bought`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?, ?);");
                $stmt->bind_param("sssiiisssisiiii", $user_id, $token, $hash, $fid, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $eachPrice, $date, $rahgozar, $agentBought);
                deltaQuotaStoreOrder($stmt,$user_id,deltaQuotaOrderCost($file_detail,$volume,((int)($payInfo['volume']??0)>0||(int)($payInfo['day']??0)>0)),$hash);
                $order = $stmt->get_result(); 
                $stmt->close();
                // Use the same delivery path as wallet and manual card purchases.
                (function_exists('npvSendManualLockRequestOrNormal')
                    ? npvSendManualLockRequestOrNormal($user_id,$protocol,$remark,$volume,$days,$botState,$serverType,$vraylink,$botUrl,$uniqid,$subLink,'mainMenu',$file_detail,$payInfo['description']??'',$serverInfo)
                    : xuiSendOrderDeliveryPhoto($user_id,$protocol,$remark,$volume,$days,$botState,$serverType,$vraylink,$botUrl,$uniqid,$subLink,'mainMenu'));
                sendMessage(deltaTrackingLine($hash),null,'HTML',$user_id);
            }
            
            if($userInfo['refered_by'] != null){
                $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_AMOUNT'");
                $stmt->execute();
                $inviteAmount = $stmt->get_result()->fetch_assoc()['value']??0;
                $stmt->close();
                $inviterId = $userInfo['refered_by'];
                
                $stmt = $connection->prepare("UPDATE `users` SET `wallet` = `wallet` + ? WHERE `userid` = ?");
                $stmt->bind_param("ii", $inviteAmount, $inviterId);
                $stmt->execute();
                $stmt->close();
                 
                sendMessage("تبریک یکی از زیر مجموعه های شما خرید انجام داد شما مبلغ " . number_format($inviteAmount) . " تومان جایزه دریافت کردید",null,null,$inviterId);
            }
                
            if($inbound_id == 0) {
                $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` - ? WHERE `id`=?");
                $stmt->bind_param("ii", $remainingCount, $server_id);
                $stmt->execute();
                $stmt->close();
            }else{
                $stmt = $connection->prepare("UPDATE `server_plans` SET `acount` = `acount` - ? WHERE id=?");
                $stmt->bind_param("ii", $remainingCount, $fid);
                $stmt->execute();
                $stmt->close();
            }
        }
        elseif($payType == "RENEW_ACCOUNT"){
            $oid = $payInfo['plan_id'];
            $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
            $stmt->bind_param("i", $oid);
            $stmt->execute();
            $order = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $fid = $order['fileid'];
            $remark = $order['remark'];
            $uuid = $order['uuid']??"0";
            $server_id = $order['server_id'];
            $inbound_id = $order['inbound_id'];
            $expire_date = $order['expire_date'];
            $expire_date = ($expire_date > $time) ? $expire_date : $time;
            
            $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ? AND `active` = 1");
            $stmt->bind_param("i", $fid);
            $stmt->execute();
            $respd = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $name = $respd['title'];
            $days = $respd['days'];
            $volume = $respd['volume'];
            $price = $payInfo['price'];
            
            $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
            $stmt->bind_param("i", $server_id);
            $stmt->execute();
            $server_info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $serverType = $server_info['type'];
        
            $response = deltaResellerLegacyRenew((string)$payInfo['hash_id'],(int)$user_id,'FULL',(int)$server_id,(float)$volume,(int)$days,
                fn($safeOrderId)=>($serverType == "marzban")
                    ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'days'=>$days, 'volume' => $volume])
                    : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, "renew") : editInboundTraffic($server_id, $uuid, $volume, $days, "renew")));
            if(!empty($isChildBot) && (!is_object($response)||empty($response->success))){
                $renewError=htmlspecialchars((string)($response->msg??'تمدید انجام نشد'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                sendToAdmins('⚠️ تمدید نمایندگی متوقف شد؛ بررسی فاکتور #'.(int)$payInfo['id'].' | '.$renewError,null,'HTML');
                sendMessage('⏳ تمدید نیازمند بررسی مدیر است.',null,'HTML',$user_id);continue;
            }
            
            if(!is_object($response) || empty($response->success)){
                $stmt=$connection->prepare("UPDATE pays SET state='have_sent' WHERE id=? AND state='paid'");
                $stmt->bind_param('i',$rowId); $stmt->execute(); $stmt->close();
                upsertSettingValue('AUTOAPPROVE_FAILED_'.$rowId,'1');
                $track=deltaTrackingCode($payInfo['hash_id']);
                sendMessage("⏳ رسید شما ثبت شد، اما تمدید سرویس نیاز به بررسی مدیر دارد.\n🔖 کد پیگیری: <code>{$track}</code>",null,'HTML',$user_id);
                sendToAdmins("⚠️ تمدید خودکار سرویس <code>{$track}</code> انجام نشد؛ رسید برای بررسی دستی باقی ماند.\n👤 کاربر: <code>{$user_id}</code>\n".deltaOrderDetails($payInfo),null,'HTML');
                continue;
            }
        deltaQuotaRecordPaidVolume($user_id,$payInfo['hash_id'],getPlanQuotaChargeVolume($respd,1));
            $stmt = $connection->prepare("UPDATE `orders_list` SET `expire_date` = ?, `notif` = 0 WHERE `id` = ?");
            $newExpire = $time + $days * 86400;
            $stmt->bind_param("ii", $newExpire, $oid);
            $stmt->execute();
            $stmt->close();
            $stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
            $stmt->bind_param("iiisii", $user_id, $server_id, $inbound_id, $remark, $price, $time);
            $stmt->execute();
            $stmt->close();
        
            sendMessage(deltaAppendTracking("✅ سرویس ".htmlspecialchars((string)$remark,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')." با موفقیت تمدید شد\n➕ حجم: {$volume} گیگ\n➕ مدت: {$days} روز",$payInfo['hash_id']),null,'HTML',$user_id);
            $autoReport.="\n➕ حجم تمدید: {$volume} گیگ\n➕ مدت تمدید: {$days} روز";
        }
        elseif(preg_match('/^INCREASE_DAY_(\d+)_(\d+)/',$payType, $increaseInfo)){
            $orderId = $increaseInfo[1];
            
            $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
            $stmt->bind_param("i", $orderId);
            $stmt->execute();
            $orderInfo = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            $server_id = $orderInfo['server_id'];
            $inbound_id = $orderInfo['inbound_id'];
            $remark = $orderInfo['remark'];
            $uuid = $orderInfo['uuid']??"0";
            
            $planid = $increaseInfo[2];
        
            
            
            $stmt = $connection->prepare("SELECT * FROM `increase_day` WHERE `id` = ?");
            $stmt->bind_param("i", $planid);
            $stmt->execute();
            $res = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $price = $payInfo['price'];
            $volume = $res['volume'];
        
            $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
            $stmt->bind_param("i", $server_id);
            $stmt->execute();
            $server_info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $serverType = $server_info['type'];
        
            $response = deltaResellerLegacyRenew((string)$payInfo['hash_id'],(int)$user_id,'DAY',(int)$server_id,0.0,(int)$volume,
                fn($safeOrderId)=>($serverType == "marzban")
                    ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'plus_day'=>$volume])
                    : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, 0, $volume) : editInboundTraffic($server_id, $uuid, 0, $volume)));
            if(!empty($isChildBot) && (!is_object($response)||empty($response->success))){
                $renewError=htmlspecialchars((string)($response->msg??'تمدید انجام نشد'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                sendToAdmins('⚠️ تمدید نمایندگی متوقف شد؛ بررسی فاکتور #'.(int)$payInfo['id'].' | '.$renewError,null,'HTML');
                sendMessage('⏳ تمدید نیازمند بررسی مدیر است.',null,'HTML',$user_id);continue;
            }
            
            if($response->success){
                $stmt = $connection->prepare("UPDATE `orders_list` SET `expire_date` = `expire_date` + ?, `notif` = 0 WHERE `uuid` = ?");
                $newVolume = $volume * 86400;
                $stmt->bind_param("is", $newVolume, $uuid);
                $stmt->execute();
                $stmt->close();
                
                $stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
                $newVolume = $volume * 86400;
                $stmt->bind_param("iiisii", $user_id, $server_id, $inbound_id, $remark, $price, $time);
                $stmt->execute();
                $stmt->close();
                
                sendMessage(deltaAppendTracking("✅$volume روز به مدت زمان سرویس شما اضافه شد",$payInfo['hash_id']),getMainKeys(), 'HTML', $user_id);
            }else {
                sendMessage("پرداخت شما با موفقیت انجام شد ولی به دلیل مشکل فنی امکان افزایش حجم نیست. لطفا به مدیریت اطلاع بدید یا 5دقیقه دیگر دوباره تست کنید مبلغ " . number_format($price) . " تومان به کیف پول شما اضافه شد", $user_id);
                $stmt = $connection->prepare("UPDATE `users` SET `wallet` = `wallet` + ? WHERE `userid` = ?");
                $stmt->bind_param("ii", $price, $user_id);
                $stmt->execute();
                $stmt->close();
    
                sendMessage("✅ مبلغ " . number_format($price) . " تومان به کیف پول کاربر $user_id اضافه شد، میخواست زمان سرویسشو افزایش بده",null,null,$admin);
            }
        }
        elseif(preg_match('/^INCREASE_VOLUME_(\d+)_(\d+)/',$payType, $increaseInfo)){
            $orderId = $increaseInfo[1];
            
            $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
            $stmt->bind_param("i", $orderId);
            $stmt->execute();
            $orderInfo = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            $server_id = $orderInfo['server_id'];
            $inbound_id = $orderInfo['inbound_id'];
            $remark = $orderInfo['remark'];
            $uuid = $orderInfo['uuid']??"0";
            
            $planid = $increaseInfo[2];
            
            $stmt = $connection->prepare("SELECT * FROM `increase_plan` WHERE `id` = ?");
            $stmt->bind_param("i", $planid);
            $stmt->execute();
            $res = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $price = $payInfo['price'];
            $volume = $res['volume'];
            
                $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
                $stmt->bind_param("i", $server_id);
                $stmt->execute();
                $server_info = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $serverType = $server_info['type'];
            
                $response = deltaResellerLegacyRenew((string)$payInfo['hash_id'],(int)$user_id,'VOLUME',(int)$server_id,(float)$volume,0,
                    fn($safeOrderId)=>($serverType == "marzban")
                        ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'plus_volume'=>$volume])
                        : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, $volume, 0) : editInboundTraffic($server_id, $uuid, $volume, 0)));
                if(!empty($isChildBot) && (!is_object($response)||empty($response->success))){
                    $renewError=htmlspecialchars((string)($response->msg??'تمدید انجام نشد'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                    sendToAdmins('⚠️ تمدید نمایندگی متوقف شد؛ بررسی فاکتور #'.(int)$payInfo['id'].' | '.$renewError,null,'HTML');
                    sendMessage('⏳ تمدید نیازمند بررسی مدیر است.',null,'HTML',$user_id);continue;
                }
                
            if($response->success){
        deltaQuotaRecordPaidVolume($user_id,$payInfo['hash_id'],$volume);
                $stmt = $connection->prepare("UPDATE `orders_list` SET `notif` = 0 WHERE `uuid` = ?");
                $stmt->bind_param("s", $uuid);
                $stmt->execute();
                $stmt->close();
                sendMessage(deltaAppendTracking("✅$volume گیگ به حجم سرویس شما اضافه شد",$payInfo['hash_id']),getMainKeys(), 'HTML', $user_id);
            }else {
                sendMessage("پرداخت شما با موفقیت انجام شد ولی مشکل فنی در ارتباط با سرور. لطفا سلامت سرور را بررسی کنید مبلغ " . number_format($price) . " تومان به کیف پول شما اضافه شد",null,null,$user_id);
                
                $stmt = $connection->prepare("UPDATE `users` SET `wallet` = `wallet` + ? WHERE `userid` = ?");
                $stmt->bind_param("ii", $price, $user_id);
                $stmt->execute();
                $stmt->close();

                sendMessage("✅ مبلغ " . number_format($price) . " تومان به کیف پول کاربر $user_id اضافه شد، میخواست حجم کانفیگشو افزایش بده",null,null,$admin);                
            }
        }
        elseif(preg_match('/^PG_RENEW_(FULL|VOLUME|DAY)_(\d+)_(\d+)$/',$payType,$pgMatch)){
            $oid=(int)$pgMatch[2]; $pid=(int)$pgMatch[3]; $days=0; $volume=0; $fullReset=$pgMatch[1]==='FULL';
            if($fullReset){
                $stmt=$connection->prepare("SELECT days,volume FROM server_plans WHERE id=? LIMIT 1");
                $stmt->bind_param('i',$pid); $stmt->execute(); $plan=$stmt->get_result()->fetch_assoc(); $stmt->close();
                $days=(int)($plan['days']??0); $volume=(float)($plan['volume']??0);
            }else{
                $stmt=$connection->prepare("SELECT amount FROM pg_renew_plans WHERE id=? LIMIT 1");
                $stmt->bind_param('i',$pid); $stmt->execute(); $plan=$stmt->get_result()->fetch_assoc(); $stmt->close();
                if($pgMatch[1]==='DAY') $days=(int)($plan['amount']??0);
                else $volume=(float)($plan['amount']??0);
            }
            $response=($days>0 || $volume>0) ? pgRenewApply($oid,$days,$volume,$fullReset,$fullReset?$pid:0,(string)$payInfo['hash_id'],(int)$user_id) : null;
            if(!is_object($response) || empty($response->success)){
                $stmt=$connection->prepare("UPDATE pays SET state='have_sent' WHERE id=? AND state='paid'");
                $stmt->bind_param('i',$rowId); $stmt->execute(); $stmt->close();
                upsertSettingValue('AUTOAPPROVE_FAILED_'.$rowId,'1');
                sendToAdmins('⚠️ تمدید خودکار پاسارگارد برای کد '.deltaTrackingCode($payInfo['hash_id']).' ناموفق بود؛ رسید برای بررسی دستی باقی ماند.',null,'HTML');
                sendMessage(deltaAppendTracking('⏳ تمدید سرویس نیاز به بررسی مدیر دارد؛ نتیجه به شما اطلاع داده می‌شود.',$payInfo['hash_id']),null,'HTML',$user_id);
                continue;
            }
        deltaQuotaRecordPaidVolume($user_id,$payInfo['hash_id'],$fullReset?(int)(pgRenewQuotaInfoByPayType($payType)['quota_charge']??0):$volume);
            $autoReport=pgRenewBuildAdminReport($payInfo,$oid,$days,$volume,$user_id).
                "\n🤖 تأیید خودکار انجام شد\n⚙️ روش تأیید: {$mode}\n📨 نوع رسید: {$receiptKind}";
            sendMessage(deltaAppendTracking("✅ سرویس شما با موفقیت تمدید شد\n➕ حجم: $volume گیگ\n➕ روز: $days روز",$payInfo['hash_id']),null,'HTML',$user_id);
        }
        elseif($payType == "RENEW_SCONFIG"){
            $user_id = $user_id;
            $fid = $payInfo['plan_id']; 
        
            $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
            $stmt->bind_param("i", $fid);
            $stmt->execute();
            $file_detail = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            $volume = $file_detail['volume'];
            $days = $file_detail['days'];
            
            $price = $payInfo['price'];   
            $server_id = $file_detail['server_id'];
            $configInfo = json_decode($payInfo['description'],true);
            $remark = $configInfo['remark'];
            $uuid = $configInfo['uuid'];
            $isMarzban = $configInfo['marzban'];
            
            $inbound_id = $payInfo['volume']; 
            
            $response = deltaResellerLegacyRenew((string)$payInfo['hash_id'],(int)$user_id,'FULL',(int)$server_id,(float)$volume,(int)$days,
                fn($safeOrderId)=>($isMarzban)
                    ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'days'=>$days, 'volume' => $volume])
                    : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, "renew") : editInboundTraffic($server_id, $uuid, $volume, $days, "renew")));
            if(!empty($isChildBot) && (!is_object($response)||empty($response->success))){
                $renewError=htmlspecialchars((string)($response->msg??'تمدید انجام نشد'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                sendToAdmins('⚠️ تمدید نمایندگی متوقف شد؛ بررسی فاکتور #'.(int)$payInfo['id'].' | '.$renewError,null,'HTML');
                sendMessage('⏳ تمدید نیازمند بررسی مدیر است.',null,'HTML',$user_id);continue;
            }
            
	        if(!is_object($response) || empty($response->success)){
                $stmt=$connection->prepare("UPDATE pays SET state='have_sent' WHERE id=? AND state='paid'");
                $stmt->bind_param('i',$rowId); $stmt->execute(); $stmt->close();
                upsertSettingValue('AUTOAPPROVE_FAILED_'.$rowId,'1');
                sendToAdmins('⚠️ تمدید خودکار برای کد '.deltaTrackingCode($payInfo['hash_id']).' ناموفق بود؛ رسید برای بررسی دستی باقی ماند.',null,'HTML');
                sendMessage(deltaAppendTracking('⏳ تمدید سرویس نیاز به بررسی مدیر دارد؛ نتیجه به شما اطلاع داده می‌شود.',$payInfo['hash_id']),null,'HTML',$user_id);
                continue;
	        }
        deltaQuotaRecordPaidVolume($user_id,$payInfo['hash_id'],getPlanQuotaChargeVolume($file_detail,1));
        	$stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
        	$stmt->bind_param("iiisii", $user_id, $server_id, $inbound_id, $remark, $price, $time);
        	$stmt->execute();
        	$stmt->close();

            sendMessage(deltaAppendTracking("✅ سرویس ".htmlspecialchars((string)$remark,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')." با موفقیت تمدید شد\n➕ حجم: {$volume} گیگ\n➕ مدت: {$days} روز",$payInfo['hash_id']),null,'HTML',$user_id);
            $autoReport.="\n➕ حجم تمدید: {$volume} گیگ\n➕ مدت تمدید: {$days} روز";
        }
        

        if($payType==='BUY_SUB' && !empty($remark)) $autoReport.="\n🔮 ریمارک سرویس: ".htmlspecialchars((string)$remark,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        if($smsMode){
            $autoReport.="\n📲 منبع تأیید: پیامک بانکی ثبت‌شده در Delta SMS Bridge";
            if(!empty($smsBinding['admin_review'])){
                $autoReport.="\n👤 بررسی‌کننده: <code>".(int)$smsBinding['actor_id']."</code>";
                try{deltaSmsReviewDelivered($smsBinding);}catch(Throwable $e){error_log('Delta SMS review delivery audit failed');}
            }
        }
        sendToAdmins($autoReport,null,'HTML');
        if(trim((string)$rewaredChannel)!=='' && !in_array((int)$rewaredChannel,getAllAdminIds(),true)){
            sendMessage($autoReport,null,'HTML',$rewaredChannel);
        }
        deltaSyncAutoApprovedReceiptMessages($payInfo);
    }
}
