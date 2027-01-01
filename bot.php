<?php
// Reject unauthenticated requests before the full configuration, DB migrations
// or payment handlers. Child bots authenticate with their own existing token.
if(PHP_SAPI!=='cli'){
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);exit;}
    $provided=$_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN']??'';
    if(!is_string($provided)||!preg_match('/^[a-f0-9]{64}$/D',$provided)){http_response_code(403);exit;}
    require_once __DIR__.'/baseInfo.php';
    require_once __DIR__.'/reseller_webhook.php';
    try{
        $authToken=(string)$botToken;
        if(array_key_exists('bid',$_GET)){
            $bid=filter_var($_GET['bid'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if($bid===false||!is_scalar($_GET['bid'])){http_response_code(403);exit;}
            $authDb=new mysqli('localhost',$dbUserName,$dbPassword,$dbName);
            $st=$authDb->prepare('SELECT bot_token FROM reseller_bots WHERE id=? AND status=1 AND is_deleted=0 LIMIT 1');
            $st->bind_param('i',$bid);$st->execute();$authRow=$st->get_result()->fetch_assoc();$st->close();$authDb->close();
            $authToken=(string)($authRow['bot_token']??'');
        }
        if(!deltaWebhookAuthorized($_SERVER,$authToken)){http_response_code(403);exit;}
    }catch(Throwable $e){http_response_code(403);exit;}
    unset($authToken,$authRow,$authDb,$st,$provided);
}
include_once 'config.php';

/* Full restore password is processed before general message handlers. No DB,
 * shell argument, or log stores the password. The root helper independently
 * verifies the one-time approved encrypted-file hash and recovery password. */
if (empty($isChildBot) && (string)($from_id??'') === (string)$admin &&
    (string)($chat_id??'') === (string)$admin &&
    (($update->message->chat->type??$update->callback_query->message->chat->type??'') === 'private')) {
    $pendingDir = '/var/lib/deltabotvps/backups/'.hash('sha256','delta');
    $pending = $pendingDir.'/restore-pending-owner.delta.gpg';
    if (is_file($pending) && !is_link($pending)) {
        $cancel = isset($update->callback_query) || (($update->message->text??'') === '/cancel');
        if ($cancel || time()-filemtime($pending)>600) {
            @unlink($pending);
            if (!$cancel) {
                sendMessage("⌛ مهلت ورود رمز تمام شد. فایل را دوباره ارسال کنید.",null,null);
                exit;
            }
            if (!isset($update->callback_query)) {
                sendMessage("درخواست بازیابی لغو شد.",null,null);
                exit;
            }
        } elseif (isset($update->message->text)) {
            $password = (string)$update->message->text;
            // Best effort only: deleting a Telegram message does not guarantee
            // erasure from Telegram infrastructure.
            @delMessage($update->message->message_id,$chat_id);
            if (strlen($password)<24 || strlen($password)>1023 || strpbrk($password,"\r\n\0")!==false) {
                unset($password);
                sendMessage("❌ رمز بازیابی معتبر نیست. دوباره وارد کنید.",null,null);
                exit;
            }
            $handle = @fopen($pending,'rb');
            if (!$handle || !flock($handle,LOCK_EX|LOCK_NB)) {
                if ($handle) fclose($handle);
                sendMessage("درخواست دیگری در حال بررسی است.",null,null);
                exit;
            }
            $reason = 'HELPER_UNAVAILABLE';
            $ok = false;
            try {
                $proc = proc_open(['/usr/bin/sudo','-n','/usr/local/sbin/delta-full-backup','queue-restore-password'],
                    [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
                if (is_resource($proc)) {
                    @fwrite($pipes[0],$password."\n");
                    @stream_copy_to_stream($handle,$pipes[0],19*1024*1024+1);
                    fclose($pipes[0]);
                    $out=stream_get_contents($pipes[1],8192);fclose($pipes[1]);
                    $err=stream_get_contents($pipes[2],8192);fclose($pipes[2]);
                    $ok=proc_close($proc)===0 && preg_match('/^DELTA_RESTORE_QUEUED\s*$/m',(string)$out);
                    if (preg_match('/^DELTA_FULL_BACKUP_FAILED:([A-Za-z_]+)\s*$/m',(string)$err,$m)) $reason=$m[1];
                }
            } catch (Throwable $ignored) {
                $ok=false;
            } finally {
                unset($password);
                if ($ok || $reason!=='INVALID_RECOVERY_PASSWORD') @unlink($pending);
                fclose($handle);
            }
            if ($ok) sendMessage("✅ رمز و فایل تأیید شدند. بازیابی کامل آغاز می‌شود؛ نتیجه در همین گفتگو ارسال خواهد شد.",null,null);
            elseif ($reason==='INVALID_RECOVERY_PASSWORD') sendMessage("❌ رمز اشتباه است. دوباره رمز بازیابی را وارد کنید.",null,null);
            else sendMessage("❌ بازیابی شروع نشد. کد بررسی: ".$reason,null,null);
            exit;
        } else {
            sendMessage("🔐 ابتدا رمز بازیابی را وارد کنید یا /cancel را بفرستید.",null,null);
            exit;
        }
    }
}

check();
deltaRamanLeaveIfNeeded();
if(!isset($update->callback_query) && duHandle())exit;
// Exit the order editor before any other callback or /start is routed.
// A callback's message text must never be treated as a numeric answer.
if(($userInfo['step']??'')==='awaiting_main_buttons_order' && ($from_id==$admin||!empty($userInfo['isAdmin']))){
    if(isset($update->callback_query)){
        deltaMainMenuClearDraft();
    }elseif(isset($update->message)){
        $orderInput=trim((string)($text??''));
        if(preg_match('~^/start(?:@\w+)?(?:\s|$)~i',$orderInput)){
            deltaMainMenuClearDraft();
        }elseif(in_array($orderInput,['/cancel','لغو','بازگشت','🔙 بازگشت',(string)($buttonValues['cancel']??''),(string)($buttonValues['back_button']??'')],true)&&$orderInput!==''){
            deltaMainMenuClearDraft();
            sendMessage("↕️ چینش دکمه‌ها — تغییرات لغو شد.",getArrangeButtonsMenuKeys());
            exit;
        }
    }
}

require_once __DIR__ . '/payment_card_rotation.php';
require_once __DIR__ . '/delta_invoice.php';
require_once __DIR__ . '/black_friday.php';
require_once __DIR__ . '/black_friday_ui.php';
require_once __DIR__ . '/black_friday_storefront.php';
require_once __DIR__ . '/financial_reports.php';

require_once __DIR__ . '/admin_service_manager.php';
require_once __DIR__ . '/service_subscription_ui.php';
// Delta app checkout and receipts must run before the ordinary VPN handlers.
require_once __DIR__.'/delta_app_admin.php';
if(daRealReceiptHandle()) exit;
if(deltaAppAdminHandle()) exit;

require_once __DIR__.'/delta_reseller_admins.php';
require_once __DIR__.'/delta_reseller_catalog.php';
if(deltaRcHandle() || deltaRaHandle() || deltaMoveAdminHandle() || deltaSvcHandleRequest() || dsHandleCustomer()) exit;

// Superseded invoices still exist for SMS evidence. Treat stale payment
// buttons like deleted invoices, without blocking admin review or menus.
if(empty($isChildBot)){
    if(deltaIsCancelledCheckoutFlow((string)($data??''))){
        answerQuery('این فاکتور لغو شده است؛ اگر قبلاً واریز کرده‌اید با پشتیبانی تماس بگیرید.',true);exit;
    }
    if(isset($update->message) && empty($data) && !in_array(trim((string)($text??'')),['/start',(string)($buttonValues['cancel']??'')],true) &&
       deltaIsCancelledCheckoutFlow((string)($userInfo['step']??''))){
        setUser();sendMessage('این فاکتور لغو شده است؛ اگر قبلاً واریز کرده‌اید با پشتیبانی تماس بگیرید.',getMainKeys());exit;
    }
}
if(function_exists('deltaFeatureHandleRequest')) deltaFeatureHandleRequest();

function pgUserRenewSuggestionEnabled($userId){
    global $connection,$botState;
    if(!deltaPgRenewSuggestionAllowed($botState))return false;
    try{
        $stmt=$connection->prepare("SELECT COALESCE(`pg_renew_suggestion`,1) AS `pg_renew_suggestion` FROM `users` WHERE `userid`=? LIMIT 1");
        if(!$stmt) return true;
        $stmt->bind_param('i',$userId);
        $stmt->execute();
        $res=$stmt->get_result();
        $row=$res ? $res->fetch_assoc() : null;
        $stmt->close();
        return !isset($row['pg_renew_suggestion']) || (int)$row['pg_renew_suggestion']===1;
    }catch(Throwable $e){
        error_log('pgUserRenewSuggestionEnabled: '.$e->getMessage());
        return true;
    }
}
// Compute the authorized catalog once per user per webhook request.
function deltaShopServers(int $userId,bool $pgOnly=false): array {
    global $connection,$from_id,$admin,$userInfo;
    static $perUser=[];
    if(!isset($perUser[$userId])){
        $perUser[$userId]=[];
        $res=$connection->query("SELECT si.id,LOWER(sc.type) AS kind FROM server_info si
            LEFT JOIN server_config sc ON sc.id=si.id
            WHERE si.active=1 AND si.state=1 AND si.ucount>0 ORDER BY si.id");
        $privileged=$from_id==$admin || !empty($userInfo['isAdmin']);
        $restricted=$privileged?[]:getUserAllowedServerIds($userId);
        while($row=$res->fetch_assoc()){
            $id=(int)$row['id'];
            if($id>0 && (!$restricted || in_array($id,$restricted,true)))
                $perUser[$userId][$id]=$row['kind']??'';
        }
    }
    $servers=$perUser[$userId];
    return array_keys($pgOnly?array_filter($servers,static fn($kind)=>$kind==='pasarguard'):$servers);
}
function deltaShopReturn($type): string {
    global $botState,$isChildBot,$userInfo;
    return deltaShopBack($botState,(string)$type,!empty($isChildBot),!empty($userInfo['is_agent']));
}
function pgHasRenewableOrders($userId,$serverId){
    global $connection;
    try{
        $ids=(int)$serverId===0?deltaShopServers($userId,true):[(int)$serverId];
        if(!$ids)return false;
        $stmt=$connection->prepare("SELECT id FROM orders_list WHERE userid=? AND server_id IN (".implode(',',$ids).") AND status=1 LIMIT 1");
        if(!$stmt)return false;
        $stmt->bind_param('i',$userId);
        $stmt->execute();
        $res=$stmt->get_result();
        $exists=$res && $res->num_rows>0;
        $stmt->close();
        return $exists;
    }catch(Throwable $e){
        error_log('pgHasRenewableOrders: '.$e->getMessage());
        return false;
    }
}
function pgRenewSuggestionKeyboard($serverId,$buyType){
    global $buttonValues;
    return json_encode(['inline_keyboard'=>[
        [['text'=>'➕ خرید اشتراک جدید','callback_data'=>'selectServerContinue'.$serverId.'_'.$buyType]],
        [['text'=>'🔄 کانفیگ‌های قابل تمدید','callback_data'=>'pgRenewList'.$serverId.'_'.$buyType.'_0']],
        [['text'=>$buttonValues['back_button'] ?? 'بازگشت','callback_data'=>deltaShopReturn($buyType)]]
    ]],JSON_UNESCAPED_UNICODE);
}
function pgRenewableOrdersKeyboard($userId,$serverId,$buyType,$page=0){
    global $connection,$buttonValues;
    $page=max(0,(int)$page);
    $per=5;
    $offset=$page*$per;
    $fetch=$per+1;
    $ids=(int)$serverId===0?deltaShopServers($userId,true):[(int)$serverId];
    if(!$ids)return null;
    $stmt=$connection->prepare("SELECT id,remark,expire_date FROM orders_list WHERE userid=? AND server_id IN (".implode(',',$ids).") AND status=1 ORDER BY id DESC LIMIT ? OFFSET ?");
    if(!$stmt)return null;
    $stmt->bind_param('iii',$userId,$fetch,$offset);
    $stmt->execute();
    $res=$stmt->get_result();
    $stmt->close();
    $items=[];
    while($o=$res->fetch_assoc()) $items[]=$o;
    $hasNext=count($items)>$per;
    if($hasNext) array_pop($items);
    if(!$items && $page===0) return null;

    $rows=[];
    foreach($items as $o){
        $label='🔁 '.($o['remark'] ?: ('سرویس #'.$o['id']));
        $exp=(int)$o['expire_date'];
        if($exp>20000000000) $exp=(int)floor($exp/1000);
        if($exp>0) $label .= ' | '.jdate('Y/m/d',$exp);
        $rows[]=[['text'=>$label,'callback_data'=>'pgRenewMenu'.(int)$o['id']]];
    }
    $nav=[];
    if($page>0) $nav[]=['text'=>'⬅️ قبلی','callback_data'=>'pgRenewList'.$serverId.'_'.$buyType.'_'.($page-1)];
    if($hasNext) $nav[]=['text'=>'بعدی ➡️','callback_data'=>'pgRenewList'.$serverId.'_'.$buyType.'_'.($page+1)];
    if($nav) $rows[]=$nav;
    $rows[]=[['text'=>'➕ خرید اشتراک جدید','callback_data'=>'selectServerContinue'.$serverId.'_'.$buyType]];
    $rows[]=[['text'=>'↩️ بازگشت','callback_data'=>'pgRenewPrompt'.$serverId.'_'.$buyType]];
    return json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE);
}
function getMyPersonalSettingsKeys($userId){
    global $connection,$buttonValues,$botState;
    $stmt=$connection->prepare("SELECT COALESCE(`pg_renew_suggestion`,1) AS renew_state,COALESCE(`pg_expiry_alerts`,1) AS expiry_state FROM `users` WHERE `userid`=? LIMIT 1");
    if(!$stmt) return null;
    $stmt->bind_param('i',$userId);
    $stmt->execute();
    $row=$stmt->get_result()->fetch_assoc();
    $stmt->close();
    $renew=(int)($row['renew_state'] ?? 1)===1;
    $expiry=(int)($row['expiry_state'] ?? 1)===1;
    return json_encode(['inline_keyboard'=>[
        ...(deltaPgRenewSuggestionAllowed($botState)?[
            [['text'=>$renew?'🔔 پیشنهاد تمدید: روشن':'🔕 پیشنهاد تمدید: خاموش','callback_data'=>'myToggleRenewSuggestion']]
        ]:[]),
        [['text'=>$expiry?'⚠️ گزارش پایان و حذف ۳روزه: روشن':'🔇 گزارش پایان و حذف ۳روزه: خاموش','callback_data'=>'myToggleExpiryAlerts']],
        [['text'=>$buttonValues['back_button'] ?? 'بازگشت','callback_data'=>'myInfo']]
    ]],JSON_UNESCAPED_UNICODE);
}

if(isset($from_id) && (int)$from_id > 0 && isset($userInfo) && is_array($userInfo) && $from_id != $admin && empty($userInfo['isAdmin'])){
    notifyUserQuotaIfLow((int)$from_id);
}

// ------------------------------------------------------------
// FIX: If we reset step/temp in the same request (because user clicked
// a menu button), we must also update the in-memory $userInfo cache.
// Otherwise step-based blocks below still see the old step and reply
// with "❌ فقط آیدی عددی ارسال کنید".
// ------------------------------------------------------------
if(!function_exists('resetUserFlow')){
    function resetUserFlow(){
        global $userInfo;
        // Never auto-reset a banned user's state.
        // Ban/unban must be controlled only by admin actions.
        if(is_array($userInfo) && ($userInfo['step'] ?? '') === 'banned'){
            return;
        }
        setUser('none','step');
        setUser('', 'temp');
        if(is_array($userInfo)){
            $userInfo['step'] = 'none';
            $userInfo['temp'] = '';
        }
    }
}


// ------------------------------------------------------------
// VPSBot bridge debugging: if forwarding fails, report it to user
// ------------------------------------------------------------
if(!function_exists('reportVpsbotBridgeError')){
    function reportVpsbotBridgeError($result){
        global $from_id;
        $http = isset($result['http_code']) ? (int)$result['http_code'] : 0;
        $err  = isset($result['error']) ? (string)$result['error'] : '';
        $resp = isset($result['resp']) ? (string)$result['resp'] : '';

        // Keep message short to avoid Telegram limits
        if(strlen($resp) > 600){
            $resp = substr($resp, 0, 600) . "...";
        }

        $msg = "⚠️ خطا در اتصال به VPSBot
";
        $msg .= "کد HTTP: " . $http . "
";
        if($err !== '') $msg .= "خطا: " . $err . "
";
        if(trim($resp) !== '') $msg .= "پاسخ: " . $resp;
        bot('sendMessage', [
            'chat_id' => $from_id,
            'text' => $msg,
        ]);
    }
}

if(!function_exists('approvalFeatureActive')){
    function approvalFeatureActive(){
        global $isChildBot, $botState;
        if(!empty($isChildBot)) return false;
        return (($botState['adminApprovalState'] ?? 'off') === 'on');
    }
}
if(!function_exists('approvalIsPrivilegedUser')){
    function approvalIsPrivilegedUser(){
        global $from_id, $admin, $userInfo;
        return ($from_id == $admin || (($userInfo['isAdmin'] ?? false) == true));
    }
}
if(!function_exists('approvalReloadCurrentUser')){
    function approvalReloadCurrentUser(){
        global $connection, $from_id, $userInfo, $uinfo;
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=? LIMIT 1");
        $stmt->bind_param("i", $from_id);
        $stmt->execute();
        $res = $stmt->get_result();
        $stmt->close();
        $uinfo = $res;
        $userInfo = ($res && $res->num_rows > 0) ? $res->fetch_assoc() : null;
        return $userInfo;
    }
}
if(!function_exists('approvalEnsureUserRow')){
    function approvalEnsureUserRow($uid = null){
        global $connection, $from_id, $first_name, $username;
        $uid = $uid ?: $from_id;
        $stmt = $connection->prepare("SELECT `userid` FROM `users` WHERE `userid`=? LIMIT 1");
        $stmt->bind_param("i", $uid);
        $stmt->execute();
        $res = $stmt->get_result();
        $stmt->close();
        if($res && $res->num_rows > 0) return;
        $nameToUse = trim((string)($first_name ?? ''));
        if($nameToUse === '') $nameToUse = ' ';
        $usernameToUse = trim((string)($username ?? ''));
        $time = time();
        $stmt = $connection->prepare("INSERT INTO `users` (`userid`, `name`, `username`, `refcode`, `wallet`, `date`) VALUES (?,?,?,0,0,?)");
        $stmt->bind_param("issi", $uid, $nameToUse, $usernameToUse, $time);
        $stmt->execute();
        $stmt->close();
    }
}
if(!function_exists('approvalPromptForInviter')){
    function approvalPromptForInviter(){
        sendMessage("معرف خود را وارد کنید؟
شماره یا آیدی معرف را وارد کنید.

معرف کیه؟
کسی که ربات را به شما معرفی کرده.
به دلایل امنیتی اگر معرف نداشته باشید دسترسی شما به ربات مجازی نمیباشد❌", null, null);
    }
}
if(!function_exists('approvalPendingNotice')){
    function approvalPendingNotice(){
        sendMessage("درخواست تایید شما برای مدیر ارسال شد لطفا صبر کنید", null, null);
    }
}
if(!function_exists('approvalDeniedNotice')){
    function approvalDeniedNotice($withRetry = false){
        $txt = "شما حق استفاده از ربات را ندارید";
        if($withRetry) $txt .= "

برای ارسال درخواست جدید /start را بزنید.";
        sendMessage($txt, null, null);
    }
}
if(!function_exists('approvalResolveInviter')){
    function approvalResolveInviter($input){
        global $connection;
        $raw = trim((string)$input);
        if($raw === '') return null;
        $clean = ltrim($raw, '@');
        if($clean === '') return null;
        if(preg_match('/^\d+$/', $clean)){
            $uid = (int)$clean;
            $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=? LIMIT 1");
            $stmt->bind_param("i", $uid);
        }else{
            $stmt = $connection->prepare("SELECT * FROM `users` WHERE `username`=? LIMIT 1");
            $stmt->bind_param("s", $clean);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        $stmt->close();
        if($res && $res->num_rows > 0){
            return $res->fetch_assoc();
        }
        return null;
    }
}
if(!function_exists('approvalUserMentionHtml')){
    function approvalUserMentionHtml($uid, $name){
        $uid = (int)$uid;
        $name = trim((string)$name);
        if($name === '') $name = (string)$uid;
        return "<a href='tg://user?id={$uid}'>" . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "</a>";
    }
}
if(!function_exists('approvalGetStatusMeta')){
    function approvalGetStatusMeta($status){
        switch((string)$status){
            case 'approved':
                return ['label'=>'✅ تایید شده','note'=>'✅ وضعیت درخواست: تایید شده'];
            case 'rejected':
                return ['label'=>'❌ رد شده','note'=>'❌ وضعیت درخواست: رد شده'];
            case 'pending':
                return ['label'=>'⏳ در انتظار','note'=>'⏳ وضعیت درخواست: در انتظار بررسی'];
            default:
                return ['label'=>'—','note'=>''];
        }
    }
}
if(!function_exists('approvalBuildAdminRequestKeys')){
    function approvalBuildAdminRequestKeys($uid, $status = 'pending'){
        $uid = (int)$uid;
        $meta = approvalGetStatusMeta($status);
        if($status === 'approved' || $status === 'rejected'){
            return json_encode(['inline_keyboard'=>[
                [
                    ['text'=>$meta['label'],'callback_data'=>'noop'],
                    ['text'=>'✉️ پیام به کاربر','callback_data'=>'approvalPm_' . $uid]
                ]
            ]], JSON_UNESCAPED_UNICODE);
        }
        return json_encode(['inline_keyboard'=>[
            [
                ['text'=>'✅ تایید','callback_data'=>'approveUserAccess_' . $uid],
                ['text'=>'❌ رد','callback_data'=>'rejectUserAccess_' . $uid]
            ],
            [
                ['text'=>'✉️ پیام به کاربر','callback_data'=>'approvalPm_' . $uid]
            ]
        ]], JSON_UNESCAPED_UNICODE);
    }
}
if(!function_exists('approvalRenderAdminRequestText')){
    function approvalRenderAdminRequestText($row){
        $txt = approvalRequestTextByUserRow($row);
        $meta = approvalGetStatusMeta($row['approval_status'] ?? 'none');
        if(!empty($meta['note'])) $txt .= "

" . $meta['note'];
        return $txt;
    }
}
if(!function_exists('approvalRefreshAdminRequestMessage')){
    function approvalRefreshAdminRequestMessage($uid, $messageId, $chatId){
        global $connection;
        $uid = (int)$uid;
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=? LIMIT 1");
        $stmt->bind_param("i", $uid);
        $stmt->execute();
        $res = $stmt->get_result();
        $stmt->close();
        if(!$res || $res->num_rows == 0) return false;
        $row = $res->fetch_assoc();
        return editText($messageId, approvalRenderAdminRequestText($row), approvalBuildAdminRequestKeys($uid, $row['approval_status'] ?? 'pending'), 'HTML', $chatId);
    }
}
if(!function_exists('approvalGetStatusTitle')){
    function approvalGetStatusTitle($status){
        switch((string)$status){
            case 'approved': return 'کاربرهای قبول شده';
            case 'rejected': return 'کاربرهای رد شده';
            default: return 'کاربرها';
        }
    }
}
if(!function_exists('approvalGetStatusActionText')){
    function approvalGetStatusActionText($status){
        return $status === 'approved' ? '🚫 عدم دسترسی' : '✅ تایید دسترسی';
    }
}
if(!function_exists('approvalGetManageListKeys')){
    function approvalGetManageListKeys($status, $page = 0){
        global $connection, $buttonValues;
        $status = $status === 'approved' ? 'approved' : 'rejected';
        $page = max(0, (int)$page);
        $per = 15;
        $off = $page * $per;
        $stmt = $connection->prepare("SELECT `userid`,`name`,`username`,`approval_inviter_input`,`approval_inviter_userid`,`approval_inviter_username` FROM `users` WHERE `approval_status`=? ORDER BY `approval_updated_at` DESC, `userid` DESC LIMIT ?, ?");
        $stmt->bind_param("sii", $status, $off, $per);
        $stmt->execute();
        $res = $stmt->get_result();
        $stmt->close();

        $rows = [];
        if($status === 'rejected'){
            $rows[] = [['text'=>'✅ قبول تمامی کاربر ها','callback_data'=>'bulkApprove:start']];
        }
        if($res && $res->num_rows > 0){
            while($u = $res->fetch_assoc()){
                $uid = (int)$u['userid'];
                $title = trim((string)($u['name'] ?? ''));
                if($title === '') $title = (string)$uid;
                $username = trim((string)($u['username'] ?? ''));
                $inviterTxt = trim((string)($u['approval_inviter_input'] ?? ''));
                if($inviterTxt === '' && !empty($u['approval_inviter_userid'])){
                    $inviterTxt = '@' . trim((string)($u['approval_inviter_username'] ?? ''));
                    if($inviterTxt === '@') $inviterTxt = (string)((int)$u['approval_inviter_userid']);
                }
                if($username !== '') $title .= ' | @' . $username;
                if($inviterTxt !== '') $title .= ' | معرف: ' . $inviterTxt;
                $rows[] = [[
                    'text'=>$title,
                    'callback_data'=>'approvalUserInfo_' . $uid . '_' . $status . '_' . $page
                ]];
            }
        }else{
            $rows[] = [['text'=>'موردی یافت نشد','callback_data'=>'noop']];
        }

        $nav = [];
        if($page > 0) $nav[] = ['text'=>'⬅️ قبلی','callback_data'=>'approvalUsersList_' . $status . '_' . ($page - 1)];
        if($res && $res->num_rows >= $per) $nav[] = ['text'=>'➡️ بعدی','callback_data'=>'approvalUsersList_' . $status . '_' . ($page + 1)];
        if(!empty($nav)) $rows[] = $nav;
        $rows[] = [['text'=>$buttonValues['back_button'],'callback_data'=>'botSettings']];
        return ['inline_keyboard'=>$rows];
    }
}
if(!function_exists('approvalGetMainKeysForUser')){
    function approvalGetMainKeysForUser($uid){
        global $connection, $from_id, $userInfo;
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=? LIMIT 1");
        $stmt->bind_param("i", $uid);
        $stmt->execute();
        $res = $stmt->get_result();
        $stmt->close();
        $targetInfo = ($res && $res->num_rows > 0) ? $res->fetch_assoc() : null;

        $oldFrom = $from_id;
        $oldUser = $userInfo;
        $from_id = (int)$uid;
        if($targetInfo) $userInfo = $targetInfo;
        $keys = getMainKeys();
        $from_id = $oldFrom;
        $userInfo = $oldUser;
        return $keys;
    }
}
if(!function_exists('approvalRequestTextByUserRow')){
    function approvalRequestTextByUserRow($row){
        $uid = (int)($row['userid'] ?? 0);
        $name = (string)($row['name'] ?? '');
        $username = trim((string)($row['username'] ?? ''));
        $phone = trim((string)($row['phone'] ?? ''));
        $inviterInput = trim((string)($row['approval_inviter_input'] ?? ''));
        $inviterUid = (int)($row['approval_inviter_userid'] ?? 0);
        $inviterUsername = trim((string)($row['approval_inviter_username'] ?? ''));
        $requestedAt = (int)($row['approval_requested_at'] ?? 0);
        $requestedAtText = $requestedAt > 0 ? jdate('Y/m/d H:i:s', $requestedAt) : '-';

        $txt = "🔔 درخواست جدید دسترسی به ربات

";
        $txt .= "👤 نام: " . approvalUserMentionHtml($uid, $name) . "
";
        $txt .= "🆔 یوزرنیم: " . ($username !== '' && $username !== 'ندارد' ? '@' . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') : 'ندارد') . "
";
        $txt .= "🔢 آیدی: <code>{$uid}</code>
";
        if($phone !== '') $txt .= "📞 شماره: <code>" . htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') . "</code>
";
        $txt .= "👥 معرف وارد شده: <code>" . htmlspecialchars($inviterInput !== '' ? $inviterInput : '-', ENT_QUOTES, 'UTF-8') . "</code>
";
        if($inviterUid > 0){
            $txt .= "✅ معرف پیدا شد: " . approvalUserMentionHtml($inviterUid, $inviterUsername !== '' ? ('@' . $inviterUsername) : (string)$inviterUid) . "
";
            $txt .= "🔗 آیدی معرف: <code>{$inviterUid}</code>
";
        }else{
            $txt .= "⚠️ معرف در دیتابیس پیدا نشد.
";
        }
        $txt .= "🕒 زمان درخواست: <code>{$requestedAtText}</code>";
        return $txt;
    }
}
if(!function_exists('approvalSendRequestToAdmins')){
    function approvalSendRequestToAdmins($uid){
        global $connection;
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=? LIMIT 1");
        $stmt->bind_param("i", $uid);
        $stmt->execute();
        $res = $stmt->get_result();
        $stmt->close();
        if(!$res || $res->num_rows == 0) return false;
        $row = $res->fetch_assoc();
        $txt = approvalRenderAdminRequestText($row);
        $keys = approvalBuildAdminRequestKeys((int)$uid, $row['approval_status'] ?? 'pending');
        sendToAdmins($txt, $keys, 'HTML');
        return true;
    }
}
if(!function_exists('approvalStorePendingRequest')){
    function approvalStorePendingRequest($uid, $inviterInput, $inviterRow = null, $approvedBy = null){
        global $connection;
        $uid = (int)$uid;
        approvalEnsureUserRow($uid);
        $raw = trim((string)$inviterInput);
        $inviterUid = null;
        $inviterUsername = null;
        if(is_array($inviterRow) && !empty($inviterRow['userid'])){
            $inviterUid = (int)$inviterRow['userid'];
            $inviterUsername = trim((string)($inviterRow['username'] ?? ''));
        }
        $now = time();
        $stmt = $connection->prepare("UPDATE `users` SET `approval_status`='pending', `approval_inviter_input`=?, `approval_inviter_userid`=?, `approval_inviter_username`=?, `approval_requested_at`=?, `approval_updated_at`=?, `approval_by`=?, `step`='approval_wait', `temp`='' WHERE `userid`=?");
        $stmt->bind_param("sisiiii", $raw, $inviterUid, $inviterUsername, $now, $now, $approvedBy, $uid);
        $stmt->execute();
        $stmt->close();
        if($inviterUid && $inviterUid != $uid){
            $stmt2 = $connection->prepare("UPDATE `users` SET `refered_by`=? WHERE `userid`=?");
            $stmt2->bind_param("ii", $inviterUid, $uid);
            $stmt2->execute();
            $stmt2->close();
        }
    }
}
if(!function_exists('approvalSetDecision')){
    function approvalSetDecision($uid, $status, $by){
        global $connection;
        $uid = (int)$uid;
        $by = (int)$by;
        $now = time();
        $stmt = $connection->prepare("UPDATE `users` SET `approval_status`=?, `approval_updated_at`=?, `approval_by`=?, `step`='none', `temp`='' WHERE `userid`=?");
        $stmt->bind_param("siii", $status, $now, $by, $uid);
        $stmt->execute();
        $stmt->close();
    }
}
if(!function_exists('approvalResetForRetry')){
    function approvalResetForRetry($uid){
        global $connection;
        $uid = (int)$uid;
        approvalEnsureUserRow($uid);
        $now = time();
        $stmt = $connection->prepare("UPDATE `users` SET `approval_status`='none', `approval_inviter_input`=NULL, `approval_inviter_userid`=NULL, `approval_inviter_username`=NULL, `approval_requested_at`=0, `approval_updated_at`=?, `approval_by`=NULL, `step`='approval_inviter', `temp`='' WHERE `userid`=?");
        $stmt->bind_param("ii", $now, $uid);
        $stmt->execute();
        $stmt->close();
    }
}



// ---------------- VPSBot bridge routing ----------------
global $rawUpdate, $isChildBot, $userInfo, $from_id, $admin, $update, $callbackId;

// Return to DeltaBot main menu from VPSBot
if(!$isChildBot && isset($userInfo['step']) && $userInfo['step'] === 'vpsbot' && $data === 'returnToDelta'){
    resetUserFlow();
    smartSendOrEdit($message_id, $mainValues['reached_main_menu'], getMainKeys());
    exit;
}

// If user is currently inside VPSBot mode, forward all updates to VPSBot bridge and stop DeltaBot processing
if(!$isChildBot && isset($userInfo['step']) && $userInfo['step'] === 'vpsbot'){
    // If user sends /start while inside VPS section, return to mother bot main menu
    if(isset($text) && trim($text) === '/start'){
        resetUserFlow();
        smartSendOrEdit($message_id, $mainValues['reached_main_menu'], getMainKeys());
        exit;
    }

    $bridgeResult = forwardUpdateToVpsbot($rawUpdate);
    if(is_array($bridgeResult) && isset($bridgeResult['ok']) && $bridgeResult['ok'] === false){
        reportVpsbotBridgeError($bridgeResult);
    }
    exit;
}

// Entry points (ONLY on mother bot)
if(!$isChildBot && $data === 'vpsbotStart'){
    setUser('vpsbot','step');
    // VPSBot expects a normal message (/start) to show its menu.
    // The mother entry button is an inline callback, so we translate it
    // into a synthetic message update and forward that to the VPSBot bridge.
    if(isset($update) && isset($update->callback_query)){
        // Stop Telegram client's loading state on the pressed inline button
        if(isset($callbackId)){
            answerCallbackQuery($callbackId);
        }

        $cq = $update->callback_query;
        $synthetic = [
            'update_id' => $update->update_id ?? (int)time(),
            'message' => [
                'message_id' => $cq->message->message_id ?? (int)time(),
                'date' => time(),
                'chat' => [
                    'id' => $cq->message->chat->id,
                    'type' => $cq->message->chat->type ?? 'private',
                ],
                'from' => [
                    'id' => $cq->from->id,
                    'is_bot' => false,
                    'first_name' => $cq->from->first_name ?? 'User',
                    'username' => $cq->from->username ?? null,
                ],
                'text' => '/start',
            ],
        ];
        $bridgeResult = forwardUpdateToVpsbot(json_encode($synthetic, JSON_UNESCAPED_UNICODE));
        if(is_array($bridgeResult) && isset($bridgeResult['ok']) && $bridgeResult['ok'] === false){
            reportVpsbotBridgeError($bridgeResult);
        }
    } else {
        $bridgeResult = forwardUpdateToVpsbot($rawUpdate);
        if(is_array($bridgeResult) && isset($bridgeResult['ok']) && $bridgeResult['ok'] === false){
            reportVpsbotBridgeError($bridgeResult);
        }
    }
    exit;
}
if(!$isChildBot && $data === 'vpsbotAdminEntry' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser('vpsbot','step');
    $bridgeResult = forwardUpdateToVpsbot($rawUpdate);
    if(is_array($bridgeResult) && isset($bridgeResult['ok']) && $bridgeResult['ok'] === false){
        reportVpsbotBridgeError($bridgeResult);
    }
    exit;
}
// ------------------------------------------------------

// Per-bot auto-backup state key (prevents mother/child collision when DB is shared)
if(!function_exists('getAutoBackupStateKey')){
    function getAutoBackupStateKey(){
        // Use the effective token for this bot instance (mother/child).
        // Child bots set $GLOBALS['botToken'] in config.php.
        $tokenToUse = $GLOBALS['botToken'] ?? null;
        if(!$tokenToUse){
            // Mother bot uses $botToken from baseInfo.php
            global $botToken;
            $tokenToUse = $botToken ?? null;
        }
        $tokenToUse = $tokenToUse ?: 'main';
        return 'AUTO_BACKUP_STATE_' . substr(md5($tokenToUse), 0, 12);
    }
}

// ------------------------------------------------------------
// IMPORTANT: If user clicks any "menu" inline button while stuck
// in a step-based flow, we must allow that callback to escape the flow.
// (e.g. during "adminResBotsCreateUser" waiting for numeric owner id)
// ------------------------------------------------------------
if(isset($data) && is_string($data)){
    $escapeCallbacks = [
        // admin panels
        'managePanel',
        'adminResellerBots',
        'adminResPlans',
        'addResellerPlan',
        // list & navigation
        'adminResBotsList_0',
        'adminResBotsCreate',
    ];
    // also allow paginated list routes
    if(in_array($data, $escapeCallbacks, true) || preg_match('/^adminResBotsList_\d+$/', $data)){
        resetUserFlow();
    }
}


// ------------------------------------------------------------
// Reseller creation SAFETY NET:
// Some servers/users may lose the saved `step` (e.g. after /start or menu navigation),
// but they still send their numeric Telegram ID right after sending the token.
// If user sends ONLY digits and they have a recently-created reseller bot with admin_userid=0,
// treat it as the admin id step.
// ------------------------------------------------------------
if(isset($text) && is_string($text) && !in_array(($userInfo['step']??''),['deltaRamanAdmin','awaiting_main_buttons_order'],true) && !deltaRamanIsCallback($data??null)){
    $tDigits = trim($text);
    // normalize invisible chars
    $tDigits = str_replace(["â", "â", "âª", "â¬"], '', $tDigits);
    if(preg_match('/^\d{5,}$/', $tDigits) && !empty($from_id)){
        // If not already in resellerAwaitAdmin step, try to recover
        $stepNow = $userInfo['step'] ?? 'none';
        if(in_array($stepNow, ['none',''], true)){
            ensureResellerTables();
            $cut = time() - 900; // last 15 minutes
            $stmt = $connection->prepare("SELECT `id` FROM `reseller_bots` WHERE `owner_userid`=? AND `admin_userid`=0 AND `created_at`>=? AND `is_deleted`=0 ORDER BY `id` DESC LIMIT 1");
            $stmt->bind_param("ii", $from_id, $cut);
            $stmt->execute();
            $res = $stmt->get_result();
            $stmt->close();
            if($res && $res->num_rows>0){
                $r = $res->fetch_assoc();
                $ridRecover = (int)$r['id'];
                // restore step and continue normal flow below
                setUser("resellerAwaitAdmin_" . $ridRecover, "step");
                if(is_array($userInfo)){ $userInfo['step'] = "resellerAwaitAdmin_" . $ridRecover; }
            }
        }
    }
}
// ------------------------------------------------------------
// PRE-ROUTER (IMPORTANT)
// This block must run BEFORE any step-based flows, otherwise
// users can get stuck in a previous step (e.g. waiting for numeric
// owner id) and menu buttons won't work.
// Supports ReplyKeyboard (plain text) for admin menus.
// ------------------------------------------------------------
if(isset($text) && is_string($text) && !in_array(($userInfo['step']??''),['deltaRamanAdmin','awaiting_main_buttons_order'],true) && (!isset($update->callback_query) || empty($update->callback_query))){
    $t0 = trim($text);
    // normalize common Persian/RTL invisible chars
    $t0 = str_replace(["\xE2\x80\x8C", "\xE2\x80\x8F", "\xE2\x80\xAA", "\xE2\x80\xAC"], '', $t0);

    // Always reset flow on /start (escape any stuck step)
    if($t0 === '/start'){
        resetUserFlow();
        // allow normal /start handler to run later
    }

    // Always allow admin to cancel any flow (be tolerant to emoji/order)
    if(
        $t0 === '😪 منصرف شدم بیخیال' || $t0 === 'منصرف شدم بیخیال 😪' || $t0 === 'منصرف شدم بیخیال' ||
        (mb_strpos($t0, 'منصرف') !== false && mb_strpos($t0, 'بیخیال') !== false)
    ){
        resetUserFlow();
        // back to admin panel
        $data = 'managePanel';
    }

    // Admin: map text buttons to routes + reset step/temp
    // IMPORTANT: do not require empty($data). Some installs keep stale callback_data in memory
    // or run pre-router after other parsers; we want text buttons to always win.
    if(($from_id == $admin || (($userInfo['isAdmin'] ?? false) == true))){

        // Management of reseller bots
        if(
            $t0 === 'ربات ها🤖' || $t0 === 'ربات ها 🤖' || $t0 === '🤖 ربات ها' || $t0 === '🤖 ربات' ||
            $t0 === '🤖 ربات‌ها' || $t0 === 'ربات‌ها' || $t0 === 'ربات ها' ||
            $t0 === 'مدیریت ربات 🤖' || $t0 === 'مدیریت ربات' || $t0 === '🤖 مدیریت ربات' ||
            $t0 === 'مدیریت ربات ها 🤖' || $t0 === '🤖 مدیریت ربات ها' || $t0 === 'مدیریت ربات ها' ||
            $t0 === 'مدیریت ربات‌ها' || $t0 === '🤖 مدیریت ربات‌ها'
        ){
            resetUserFlow();
            $data = 'adminResellerBots';
        }

        // Plans (tolerant)
        if(
            $t0 === 'پلن های نمایندگی' || $t0 === '📦 پلن های نمایندگی' || $t0 === 'پلن های نمایندگی 📦' || $t0 === 'مدیریت پلن های نمایندگی' || $t0 === 'پلن‌های نمایندگی' || $t0 === 'پلن‌های نمایندگی 📦'
        ){
            resetUserFlow();
            // unify route name
            $data = 'adminResPlans';
        }
        if(
            $t0 === 'افزودن پلن' || $t0 === '➕ افزودن پلن' || $t0 === '➕ افزودن پلن نمایندگی' || $t0 === 'افزودن پلن نمایندگی' || $t0 === 'افزودن پلن نمایندگی +' || $t0 === '➕ افزودن پلن نمایندگی +' || $t0 === 'افزودن پلن نمایندگی➕' ||
            (mb_strpos($t0, 'افزودن') !== false && mb_strpos($t0, 'پلن') !== false)
        ){
            resetUserFlow();
            $data = 'addResellerPlan';
        }

        // List reseller bots (tolerant)
        if(
            $t0 === '📋 لیست ربات ها' || $t0 === 'لیست ربات ها' || $t0 === 'لیست ربات ها 📋' || $t0 === 'لیست ربات‌ها'
        ){
            resetUserFlow();
            $data = 'adminResBotsList_0';
        }

        // Inside admin reseller bots menu
        if($t0 === '📋 لیست ربات ها' || $t0 === 'لیست ربات ها 📋' || $t0 === 'لیست ربات‌ها 📋' || $t0 === 'لیست ربات‌ها' || $t0 === 'لیست ربات ها'){
            resetUserFlow();
            $data = 'adminResBotsList_0';
        }
        if($t0 === '➕ ساخت ربات جدید' || $t0 === '➕ ساخت ربات' || $t0 === 'ساخت ربات جدید +' || $t0 === 'ساخت ربات جدید' || $t0 === '➕ ساخت ربات جدید +'){
            resetUserFlow();
            $data = 'adminResBotsCreate';
        }

        // Back (legacy)
        if($t0 === '🔙 بازگشت به پنل مدیریت' || $t0 === 'بازگشت به پنل مدیریت'){
            resetUserFlow();
            $data = 'managePanel';
        }
    }
}

// Periodic maintenance (expiry reminders + auto-disable expired reseller bots)
if(!isset($isChildBot) || !$isChildBot){
    $maintFile = sys_get_temp_dir() . '/deltabotvps_reseller_maint_ts';
    $last = @file_get_contents($maintFile);
    $last = is_numeric($last) ? (int)$last : 0;
    if(time() - $last > 900){ // at most once per 15 minutes
        @file_put_contents($maintFile, (string)time());
        resellerBotsMaintenance();
    }
}

// Auto DB backup (interval minutes)
// Important UX fix: do NOT run auto-backup on /start. On webhook-based bots, /start is the
// most frequent interaction; sending backups there looks like the bot is "hanging" or spamming.
$isStartCmd = false;
if(isset($text) && is_string($text)){
    $tt = trim($text);
    if($tt === '/start' || strpos($tt, '/start ') === 0) $isStartCmd = true;
}
if(!$isStartCmd){
    $abKey = getAutoBackupStateKey();
    $st = getSettingValue($abKey, '{"enabled":0,"last":0,"interval_min":1440}');
    $stj = json_decode($st, true);
    $enabled = (int)($stj['enabled'] ?? 0);
    $last = (int)($stj['last'] ?? 0);
    $intervalMin = (int)($stj['interval_min'] ?? 1440);
    if($intervalMin < 1) $intervalMin = 1;
    $intervalSec = $intervalMin * 60;
    if($enabled && (time() - $last > $intervalSec)){
        // IMPORTANT: Never create/send auto-backup synchronously in webhook.
        // It can take long and makes the bot "hang" (Telegram timeout), especially when interval is changed.
        // Mark last run immediately, then spawn background worker.
        $stj['last'] = time();
        upsertSettingValue($abKey, json_encode($stj, JSON_UNESCAPED_UNICODE));

        $tokenToUse = $GLOBALS['botToken'] ?? ($botToken ?? null);
        if($tokenToUse && isShellExecAvailable()){
            $worker = __DIR__ . '/backup_worker.php';
            $dbToUse = $GLOBALS['dbName'] ?? ($dbName ?? '');
            $cmd = 'nohup php ' . escapeshellarg($worker) . ' backup ' . escapeshellarg($tokenToUse) . ' ' . escapeshellarg($admin) . ' ' . escapeshellarg('deltabotvps_auto_backup') . ' ' . escapeshellarg($dbToUse) . ' >/dev/null 2>&1 &';
            @shell_exec($cmd);
        }else{
            if (!$isChildBot) {
                error_log('Full mother backup worker unavailable; no partial automatic backup sent.');
            } else {
            // Fallback (sync) - may still take time on huge DBs
            $tmp = dbCreateSqlBackupFile('deltabotvps_auto_backup');
            if($tmp){
                if(@filesize($tmp) <= 49*1024*1024){
                    $sd = sendDocument($tmp, "🗄 بکاپ خودکار دیتابیس\n".date('Y-m-d H:i:s'));
                    if(isset($sd['ok']) && $sd['ok']) @unlink($tmp);
                }
            }
        }
        }
    }
}

// Child bot expiration guard
if(isset($isChildBot) && $isChildBot && isset($childBotRow) && $childBotRow){
    $exp = (int)$childBotRow['expires_at'];
    if($exp > 0 && time() > $exp){
        // Inform only on /start or if owner/admin interacts
        if(isset($from_id) && ($from_id == (int)$childBotRow['owner_userid'] || $from_id == (int)$childBotRow['admin_userid'])){
            sendMessage("⛔️ این ربات منقضی شده است.
برای تمدید به ربات اصلی مراجعه کنید.");
        }
        exit;
    }
}



$robotState = $botState['botState']??"on";

if(isset($data) && preg_match('/^(approveUserAccess|rejectUserAccess)_(\d+)$/', $data, $mmApproval) && empty($isChildBot) && approvalIsPrivilegedUser()){
    $targetUid = (int)$mmApproval[2];
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=? LIMIT 1");
    $stmt->bind_param("i", $targetUid);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();
    if(!$res || $res->num_rows == 0){
        alert('کاربر پیدا نشد', true);
        exit;
    }
    $targetInfo = $res->fetch_assoc();
    if($mmApproval[1] === 'approveUserAccess'){
        if(($targetInfo['approval_status'] ?? 'none') === 'approved'){
            alert('این کاربر قبلا تایید شده است', true);
            exit;
        }
        approvalSetDecision($targetUid, 'approved', $from_id);
        alert('کاربر تایید شد');
        approvalRefreshAdminRequestMessage($targetUid, $message_id, $chat_id);
        sendMessage('دسترسی شما به ربات آزاد شد✅', null, null, $targetUid);
        sendMessage($mainValues['start_message'], approvalGetMainKeysForUser($targetUid), null, $targetUid);
    }else{
        approvalSetDecision($targetUid, 'rejected', $from_id);
        alert('کاربر رد شد');
        approvalRefreshAdminRequestMessage($targetUid, $message_id, $chat_id);
        sendMessage('شما حق استفاده از ربات را ندارید', null, null, $targetUid);
    }
    exit;
}

GOTOSTART:

// Card pool administration and receipt cancellation are handled before legacy payment flows.
if(deltaCardHandle()) exit;
if(bfHandleRequest()) exit;
if(finHandleRequest()) exit;
if(bfGuardCouponStep((string)($userInfo['step']??''),(string)($text??''))) exit;
if(bfGuardPayment((string)($data ?? ''))) exit;

// A special-offer invoice owns its stock reservation for five minutes. Block
// every customer-side payment entry point once that reservation has expired.
$specialReservationHash='';
$reservationData=(string)($data ?? '');
$reservationStep=(string)($userInfo['step'] ?? '');
if(preg_match('/^(?:payWithWallet|payCustomWithWallet|payWithCartToCart|payCustomWithCartToCart|payWithTronWallet|payWithWeSwap|havePaiedWeSwap|payPhotoReceipt|payTextReceipt)(.+)$/',$reservationData,$reservationMatch)){
    $specialReservationHash=(string)$reservationMatch[1];
}elseif(preg_match('/^(?:payWithCartToCart|payCustomWithCartToCart|payWithTronWallet)(.+)$/',$reservationStep,$reservationMatch)){
    $specialReservationHash=(string)$reservationMatch[1];
}elseif(preg_match('/^payTextReceipt\|([^|]+)/',$reservationStep,$reservationMatch)){
    $specialReservationHash=(string)$reservationMatch[1];
}
if($specialReservationHash!=='' && function_exists('deltaCardParseReceiptRef')){
    $specialReservationHash=deltaCardParseReceiptRef($specialReservationHash)['hash'];
}
if($specialReservationHash!==''){
    $reservationStmt=$connection->prepare("SELECT * FROM `pays` WHERE `hash_id`=? LIMIT 1");
    $reservationStmt->bind_param('s',$specialReservationHash); $reservationStmt->execute();
    $reservationPay=$reservationStmt->get_result()->fetch_assoc(); $reservationStmt->close();
    if($reservationPay && (int)($reservationPay['delta_quota_gb']??0)!==0 &&
       ((int)$reservationPay['delta_quota_gb']<0 || !preg_match('/^(?:payWithWallet|payCustomWithWallet)/',$reservationData))){
        $quotaMessage='این فاکتور مخصوص خرید با سهمیه است؛ از صفحه خرید، فاکتور جدید بسازید.';
        if(isset($update->callback_query))alert($quotaMessage,true);else sendMessage($quotaMessage,$removeKeyboard);
        exit;
    }
    if($reservationPay && (int)($reservationPay['special_offer_id'] ?? 0)>0){
        // Special offers are wallet-only. This also invalidates old/forged
        // card-to-card, crypto and gateway callback buttons.
        if(!preg_match('/^payWithWallet/', $reservationData)){
            setUser();
            $walletOnlyMessage='💳 پرداخت پیشنهاد امروز فقط از موجودی کیف پول امکان‌پذیر است.';
            if(isset($update->callback_query)) alert($walletOnlyMessage,true); else sendMessage($walletOnlyMessage,$removeKeyboard);
            exit();
        }
        if(!specialOfferReservationIsValid($reservationPay,true)){
            setUser();
            $expiryStmt=$connection->prepare("UPDATE `pays` SET `special_offer_expiry_notified`=1 WHERE `hash_id`=?");
            $expiryStmt->bind_param('s',$specialReservationHash); $expiryStmt->execute(); $expiryStmt->close();
            $reservationMessage="⌛️ ۵ دقیقه شما تمام شد و خرید شما لغو شد.\n\nاز صفحه پیشنهاد امروز دوباره فاکتور بسازید.";
            if(isset($update->callback_query)) alert($reservationMessage,true); else sendMessage($reservationMessage,$removeKeyboard);
            exit();
        }
    }
}

// ---------------- Receipt helper actions + text receipt fallback (added)
// A receipt may finish in the cron worker before an administrator presses its
// original button. Refresh legacy/untracked messages on that first click too.
if(($from_id == $admin || ($userInfo['isAdmin'] ?? false) == true)
    && preg_match('/^(?:approvePayment|accCustom|approveRenewAcc|approveIncreaseDay|approveIncreaseVolume|approvePgRenew|accept)(.+)$/', (string)$data, $approvedReceiptMatch)){
    $receiptHash=$approvedReceiptMatch[1];
    $stmt=$connection->prepare('SELECT user_id,state FROM pays WHERE hash_id=? LIMIT 1');
    $stmt->bind_param('s',$receiptHash); $stmt->execute();
    $approvedReceipt=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if($approvedReceipt && in_array($approvedReceipt['state'],['paid','approved'],true)){
        $wasAutomatic=$approvedReceipt['state']==='paid';
        $doneKeys=$wasAutomatic ? deltaAutoApprovedReceiptKeyboard($approvedReceipt['user_id'])
            : json_encode(['inline_keyboard'=>[[['text'=>'✅ تأیید شد','callback_data'=>'deltach']],[['text'=>'👤 مشخصات کاربر','callback_data'=>'receiptUserInfo_'.(int)$approvedReceipt['user_id']]]]],JSON_UNESCAPED_UNICODE);
        editKeys($doneKeys);
        alert('این رسید قبلاً تأیید شده است.',true);
        exit;
    }
}
if(preg_match('/^receiptUserInfo_(\d+)$/', $data, $match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = (int)$match[1];
    $keys = getUserInfoKeys($uid);
    if($keys != null){
        sendMessage(renderUserInfoTitle($uid), $keys, 'HTML');
    }else{
        sendMessage('کاربری با این آیدی یافت نشد');
    }
    exit;
}
if(preg_match('/^receiptBlockUser_(\d+)$/', $data, $match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = (int)$match[1];
    $stmt = $connection->prepare("UPDATE `users` SET `step`='banned' WHERE `userid`=?");
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $stmt->close();
    sendMessage('❌ شما بلاک شدید و امکان استفاده از ربات را ندارید.', null, null, $uid);
    alert('کاربر بلاک شد');
    exit;
}
if(preg_match('/^payPhotoReceipt(.+)$/', $data, $match)){
    $ref=deltaCardParseReceiptRef($match[1]);
    $hash=(string)$ref['hash'];
    if(!deltaCardBindReceipt($hash,(int)$ref['id'],(int)$from_id)){
        answerQuery('❌ رسید یا فاکتور معتبر نیست. لطفاً دوباره روش پرداخت را انتخاب کنید.',true); exit;
    }
    $originStep=deltaCardOriginStep($hash,(string)($userInfo['step']??''));
    setUser($originStep);
    // Do not delete/edit the original payment-card message.
    sendMessage(deltaCardPhotoPrompt(),deltaCardReceiptCancelKeys(),null);
    exit;
}
if(preg_match('/^payTextReceipt(.+)$/', $data, $match)){
    $ref=deltaCardParseReceiptRef($match[1]);
    $hash=(string)$ref['hash'];
    if(!deltaCardBindReceipt($hash,(int)$ref['id'],(int)$from_id)){
        answerQuery('❌ رسید یا فاکتور معتبر نیست. لطفاً دوباره روش پرداخت را انتخاب کنید.',true); exit;
    }
    $originStep=deltaCardOriginStep($hash,(string)($userInfo['step']??''));
    setUser('payTextReceipt|' . $hash . '|' . $originStep);
    // Keep the original payment-card message and show a fresh prompt instead.
    sendMessage(deltaCardSmsPrompt(),deltaCardReceiptCancelKeys(),null);
    exit;
}
if(preg_match('/^payTextReceipt\|([^|]+)\|(.*)$/', $userInfo['step'] ?? '', $match) && $text != $buttonValues['cancel']){
    if(isset($update->message->photo)){
        sendMessage('❌ این بخش فقط متن قبول می‌کند. برای ارسال عکس، از دکمه «ارسال عکس واریزی» استفاده کنید.');
        exit;
    }
    if(!isset($update->message->text) || trim((string)$text) === ''){
        sendMessage('❌ لطفاً اطلاعات واریزی را فقط به صورت متن ارسال کنید.');
        exit;
    }
    // Capture receipt arrival before potentially slow Telegram admin fan-out.
    $receiptSubmittedAt=min(time(),(int)($_SERVER['REQUEST_TIME']??time()));
    $hash = $match[1];
    $originStep = $match[2];
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id`=? LIMIT 1");
    $stmt->bind_param('s', $hash);
    $stmt->execute();
    $payInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$payInfo || (int)$payInfo['user_id']!==(int)$from_id || ($payInfo['state']??'')!=='pending'){
        sendMessage('تراکنش پیدا نشد.', $removeKeyboard);
        setUser();
        exit;
    }
    $uid = (int)$payInfo['user_id'];
    $price = number_format((int)$payInfo['price']);
    $payType = (string)$payInfo['type'];
    $receiptText = trim((string)$text);
    $msg = "📩 رسید متنی / پیامک واریزی\n\n" . deltaUserShortInfo($uid) . "\n\n💰 مبلغ تراکنش: {$price} تومان\n🧾 نوع تراکنش: <code>" . htmlspecialchars($payType, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n\n📝 متن ارسال‌شده کاربر:\n<code>" . htmlspecialchars($receiptText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n\n" . deltaTrackingLine($hash);
    if($payType==='BUY_SUB')$msg.="\n🔢 تعداد اشتراک: ".xuiResolvePayAccountCount($payInfo);
    if(preg_match('/^PG_RENEW_(FULL|VOLUME|DAY)_\d+_\d+$/',$payType)){
        $keyboard = getReceiptAdminKeyboard('approvePgRenew' . $hash, 'decPgRenew' . $hash, $uid);
    }elseif(strpos($originStep, 'increaseWalletWithCartToCart') === 0){
        $keyboard = getReceiptAdminKeyboard('approvePayment' . $hash, 'decPayment' . $hash, $uid);
    }elseif(strpos($originStep, 'payCustomWithCartToCart') === 0){
        $keyboard = getReceiptAdminKeyboard('accCustom' . $hash, 'deltaRejectPay_' . $hash . '_' . $uid, $uid);
    }elseif(strpos($originStep, 'payWithCartToCart') === 0){
        $keyboard = getReceiptAdminKeyboard('accept' . $hash, 'declineOffer' . $hash . '_' . $uid, $uid);
    }elseif(strpos($originStep, 'payRenewWithCartToCart') === 0){
        $keyboard = getReceiptAdminKeyboard('approveRenewAcc' . $hash, 'decRenewAcc' . $hash, $uid);
    }elseif(strpos($originStep, 'payIncreaseDayWithCartToCart') === 0){
        $keyboard = getReceiptAdminKeyboard('approveIncreaseDay' . $hash, 'decIncreaseDay' . $hash, $uid);
    }elseif(strpos($originStep, 'payIncreaseWithCartToCart') === 0){
        $keyboard = getReceiptAdminKeyboard('approveIncreaseVolume' . $hash, 'decIncreaseVolume' . $hash, $uid);
    }else{
        $keyboard = getReceiptAdminKeyboard('accept' . $hash, 'deltaRejectPay_' . $hash . '_' . $uid, $uid);
    }
    $res = sendToAdmins($msg, $keyboard, 'HTML', null, $hash);
    if(empty($res->ok)){
        sendMessage('ارسال رسید به مدیریت ناموفق بود؛ لطفاً دوباره تلاش کنید.');
        exit;
    }
    if((int)($payInfo['special_offer_id'] ?? 0)>0) specialOfferExtendReservation($payInfo,86400);
    $receiptAdminChat=(int)($res->result->chat->id??0);
    $receiptAdminMessage=$receiptAdminChat!==0?(int)($res->result->message_id??0):0;
    if(!deltaRegisterTextReceipt($hash,(int)$from_id,$receiptSubmittedAt,$receiptAdminMessage,$receiptAdminChat)){
        sendMessage('رسید به مدیریت ارسال شد اما ثبت نهایی انجام نشد؛ وضعیت سفارش را بررسی کنید و دوباره پرداخت نکنید.');
        setUser();
        exit;
    }
    sendMessage(deltaAppendTracking($mainValues['order_buy_sent'] ?? 'رسید شما ثبت شد و برای ادمین ارسال شد.',$hash), $removeKeyboard, 'HTML');
    sendMessage($mainValues['reached_main_menu'], getMainKeys());
    setUser();
    exit;
}

if(preg_match('/^awaitingPayChoice\|(.+)$/', $userInfo['step'] ?? '', $m)){
    // The old "منصرف شدم" / mainMenu button on the original payment message must
    // also work here; previously the awaiting-choice guard trapped this callback.
    if(($data ?? '') === 'mainMenu' ||
       trim((string)$text) === '/start' ||
       ($text !== null && trim((string)$text) !== '' &&
        (string)$text === (string)($buttonValues['cancel'] ?? ''))){
        setUser('none','step');
        setUser('','temp');
        sendMessage($mainValues['reached_main_menu'] ?? 'به منوی اصلی برگشتید.',getMainKeys());
        exit;
    }
    sendMessage('لطفاً ابتدا یکی از گزینه‌های «عکس واریزی» یا «پیامک واریزی» را انتخاب کنید. برای خروج، دکمه لغو زیر را بزنید.',
        deltaCardAwaitChoiceCancelKeys());
    exit;
}

if ($userInfo['step'] == "banned" && $from_id != $admin && $userInfo['isAdmin'] != true) {
    sendMessage($mainValues['banned']);
    exit();
}
$checkSpam = checkSpam();
if(is_numeric($checkSpam)){
    $time = jdate("Y-m-d H:i:s", $checkSpam);
    sendMessage("اکانت شما به دلیل اسپم مسدود شده است\nزمان آزادسازی اکانت شما: \n$time");
    exit();
}
if((($botState['forceJoinState'] ?? 'on') == 'on') && !empty($channelLock)) {
    if(preg_match("/^haveJoined(.*)/",$data,$match)){
        if ($joniedState== "kicked" || $joniedState== "left"){
            alert($mainValues['not_joine_yet']);
            exit();
        }else{
            delMessage();
            $text = $match[1];
        }
    }
    if (($joniedState== "kicked" || $joniedState== "left") && $from_id != $admin){
        sendMessage(str_replace("CHANNEL-ID", $channelLock, $mainValues['join_channel_message']), json_encode(['inline_keyboard'=>[
            [['text'=>$buttonValues['join_channel'],'url'=>"https://t.me/" . str_replace("@", "", $botState['lockChannel'])]],
            [['text'=>$buttonValues['have_joined'],'callback_data'=>'haveJoined' . $text]],
            ]]),"HTML");
        exit;
    }
}
if($robotState == "off" && $from_id != $admin){
    sendMessage($mainValues['bot_is_updating'], null, null);
    exit();
}

// ===== Restore DB backup (admin) =====
if(($userInfo['step'] ?? '') == 'awaiting_backup_sql' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(isset($update->message) && isset($update->message->document)){
        $doc = $update->message->document;
        $fileId = $doc->file_id ?? null;
        if($fileId){
            $url = getFileUrl($fileId);

            // Download SQL to backups dir (streaming - memory safe)
            $dir = ensureBackupDir();
            $path = $dir . '/restore_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.sql';

            $in = @fopen($url, 'r');
            $oldBackupUmask=umask(0077);
            $out = @fopen($path, 'xb');
            umask($oldBackupUmask);
            if($in && $out){
                $received = @stream_copy_to_stream($in, $out, 19*1024*1024+1);
                @fclose($in);
                @fclose($out);
                if ($received === false || $received < 1 || $received > 19*1024*1024 ||
                    (isset($doc->file_size) && (int)$doc->file_size !== $received)) {
                    @unlink($path);
                    sendMessage("❌ دریافت فایل ناقص است یا از سقف حجم مجاز بیشتر است.");
                    exit;
                }

                if (file_get_contents($path,false,null,0,14)==="DELTA-FULL-V1\n") {
                    setUser('none','step');
                    if (!empty($isChildBot) || (string)$from_id !== (string)$admin ||
                        (string)$chat_id !== (string)$admin || ($update->message->chat->type??'')!=='private') {
                        @unlink($path);
                        sendMessage("❌ فقط مدیر اصلی ربات مادر در گفتگوی خصوصی مجاز است.",null,null);
                        exit;
                    }
                    $pending=$dir.'/restore-pending-owner.delta.gpg';
                    if (is_link($pending) || !@rename($path,$pending)) {
                        @unlink($path);
                        sendMessage("❌ ذخیره موقت فایل بازیابی ناموفق بود.",null,null);
                        exit;
                    }
                    @chmod($pending,0600);
                    @touch($pending);
                    sendMessage("🔐 فایل بکاپ دریافت شد. رمز ۲۴ کاراکتری بازیابی را وارد کنید.\n⚠️ اطلاعات فعلی با بکاپ جایگزین می‌شوند. پیام رمز پس از دریافت، در صورت امکان حذف می‌شود.\nبرای لغو /cancel را ارسال کنید.",null,null);
                    exit;
                }
                setUser('none','step');
                sendMessage("✅ فایل بکاپ دریافت شد. در حال اعتبارسنجی...");

                $tokenToUse = $GLOBALS['botToken'] ?? ($botToken ?? null);
                if($tokenToUse && isShellExecAvailable()){
                    $worker = __DIR__ . '/backup_worker.php';
                    $dbToUse = $GLOBALS['dbName'] ?? ($dbName ?? '');
                    $cmd = 'nohup php ' . escapeshellarg($worker) . ' restore ' . escapeshellarg($tokenToUse) . ' ' . escapeshellarg($from_id) . ' ' . escapeshellarg($path) . ' ' . escapeshellarg($dbToUse) . ' >/dev/null 2>&1 &';
                    @shell_exec($cmd);
                }else{
                    // Fallback (sync) - may take time on large DB
                    // Never bypass the worker's authenticated backup validation.
                    $ok = false;
                    if($ok){
                        sendMessage("✅ بکاپ با موفقیت بازگردانی شد.");
                        @unlink($path);
                    }else{
                        sendMessage("❌ خطا در بازگردانی بکاپ. فایل SQL معتبر نیست یا اجرای کوئری‌ها با خطا مواجه شد.");
                    }
                }
            }else{
                if($in) @fclose($in);
                if($out) @fclose($out);
                sendMessage("❌ خطا در دانلود/ذخیره فایل بکاپ روی سرور.");
            }
        }
    }else{
        sendMessage("📤 لطفا فایل بکاپ را به صورت Document ارسال کنید.");
    }
    exit;
}

// (admin) =====
if(($userInfo['step'] ?? '') == 'awaiting_backup_interval' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $min = trim((string)($text ?? ''));
    if(!preg_match('/^\d+$/', $min)){
        sendMessage("❌ فقط عدد (دقیقه) ارسال کنید.");
        exit;
    }
    $min = (int)$min;
    if($min < 1) $min = 1;
    // safety upper bound (1 week)
    if($min > 10080) $min = 10080;

    $abKey = getAutoBackupStateKey();
    $st = getSettingValue($abKey, '{"enabled":0,"last":0,"interval_min":1440}');
    $stj = json_decode($st, true);
    if(!is_array($stj)) $stj = ['enabled'=>0,'last'=>0,'interval_min'=>1440];
    $stj['interval_min'] = $min;
    upsertSettingValue($abKey, json_encode($stj, JSON_UNESCAPED_UNICODE));

    setUser('none','step');
    sendMessage("✅ فاصله بکاپ خودکار تنظیم شد: {$min} دقیقه");
    // show menu again
    $data = 'adminBackupMenu';
}




function deltaMainMenuClearDraft(){
    global $userInfo;
    setUser('none','step');
    setUser('','temp');
    if(is_array($userInfo)){$userInfo['step']='none';$userInfo['temp']='';}
}
function deltaMainMenuCurrentChoices(){
    $kb=json_decode(getMainKeys(true),true);
    return deltaMainMenuChoices($kb['inline_keyboard']??[]);
}
function deltaMainMenuDraftText(array $choices,string $notice=''): string {
    $count=count($choices);
    $sample=array_map('strval',range(1,$count));
    if($count>=2)array_splice($sample,0,2,['1+2']);
    if($count>=5)array_splice($sample,2,2,['4+5']);
    $exampleText=implode(', ',$sample);
    $lines=[];
    $limit=max(8,min(65,intdiv(3000,max(1,$count))-8));
    foreach($choices as $i=>$choice){
        $label=preg_replace('/\s+/u',' ',(string)$choice['title']);
        $label=mb_strimwidth($label,0,$limit,'…','UTF-8');
        $lines[]=($i+1).') '.$label;
    }
    return ($notice!==''?$notice."\n\n":'').
        "↕️ چینش دلخواه\n\nهر شماره را فقط یک بار بفرستید. برای کنار هم گذاشتن دکمه‌ها بین شماره‌ها + بگذارید. ویرگول ردیف بعدی را شروع می‌کند.\n\n".
        implode("\n",$lines)."\n\nنمونه برای این فهرست 👇\n".$exampleText.
        "\n\nمی‌توانید هر ردیف را در یک خط جدا بنویسید. هر ردیف حداکثر 3 دکمه دارد.\nبرای ستون‌بندی خودکار، همهٔ شماره‌ها را در یک خط با ویرگول و بدون + بفرستید.";
}
function deltaMainMenuDraftKeys(){
    return json_encode(['inline_keyboard'=>[[['text'=>'🔙 بازگشت / لغو','callback_data'=>'arrangeButtons']]]],JSON_UNESCAPED_UNICODE);
}
function deltaMainMenuSaveDraft(array $choices,int $mid){
    global $userInfo;
    $raw=json_encode(['ids'=>deltaMainMenuIds($choices),'message_id'=>$mid],JSON_UNESCAPED_UNICODE);
    setUser($raw,'temp');
    setUser('awaiting_main_buttons_order','step');
    if(is_array($userInfo)){$userInfo['temp']=$raw;$userInfo['step']='awaiting_main_buttons_order';}
}
function deltaMainMenuEditDraft(int $mid,string $message,$keyboard): int {
    global $chat_id;
    if($mid>0){
        $r=bot('editMessageText',['chat_id'=>$chat_id,'message_id'=>$mid,'text'=>$message,'reply_markup'=>$keyboard]);
        if(!empty($r->ok)||stripos((string)($r->description??''),'message is not modified')!==false)return $mid;
    }
    $r=sendMessage($message,$keyboard,null);
    return (int)($r->result->message_id??0);
}
if(($userInfo['step']??'')==='awaiting_main_buttons_order' && isset($update->message) && !isset($update->callback_query) && ($from_id==$admin||!empty($userInfo['isAdmin']))){
    $draft=json_decode((string)($userInfo['temp']??''),true);
    $mid=(int)($draft['message_id']??0);
    $choices=deltaMainMenuCurrentChoices();
    $ids=deltaMainMenuIds($choices);
    if(!$ids){
        deltaMainMenuClearDraft();
        deltaMainMenuEditDraft($mid,"❌ دکمه‌ای برای چینش وجود ندارد.",getArrangeButtonsMenuKeys());
        exit;
    }
    if(!is_array($draft)||($draft['ids']??null)!==$ids){
        // A setting, campaign, or another administrator changed the list;
        // never apply numbers to a different button than the one displayed.
        $mid=deltaMainMenuEditDraft($mid,deltaMainMenuDraftText($choices,'🔄 فهرست تغییر کرده؛ لطفاً ترتیب جدید را بفرستید.'),deltaMainMenuDraftKeys());
        deltaMainMenuSaveDraft($choices,$mid);
        exit;
    }
    $layout=deltaMainMenuParseLayout((string)($update->message->text??''),$ids);
    if($layout===null){
        $mid=deltaMainMenuEditDraft($mid,deltaMainMenuDraftText($choices,'❌ همه شماره‌ها را یک بار، با حداکثر 3 دکمه در هر ردیف بفرستید.'),deltaMainMenuDraftKeys());
        deltaMainMenuSaveDraft($choices,$mid);
        exit;
    }
    $old=json_decode((string)getSettingValue('MAIN_MENU_ORDER_V2',''),true);
    if(!is_array($old))$old=json_decode((string)getSettingValue('MAIN_MENU_ORDER','[]'),true);
    $merged=deltaMainMenuMergeOrder($old['order']??(is_array($old)?$old:[]),$layout['order']);
    $saved=$layout['rows']?['order'=>$merged,'rows'=>$layout['rows']]:$merged;
    upsertSettingValue('MAIN_MENU_ORDER_V2',json_encode($saved,JSON_UNESCAPED_UNICODE));
    deltaMainMenuClearDraft();
    $notice=$layout['rows']?'✅ چینش ردیفی ذخیره شد. تعداد ردیف‌ها '.count($layout['rows']):'✅ ترتیب دکمه‌ها با ستون‌بندی خودکار ذخیره شد.';
    deltaMainMenuEditDraft($mid,$notice,getArrangeButtonsMenuKeys());
    exit;
}

// --- Reseller purchase flow: collect quota / token / admin id after wallet payment
if(!$isChildBot && preg_match('/^resellerAwaitQuota_(\d+)$/', $userInfo['step'] ?? '', $mm)){
    $rid = (int)$mm[1];
    $input = trim((string)$text);
    if($input === $buttonValues['cancel']){
        setUser();
    }elseif($input !== ''){
        if(strtolower($input) === 'all' || $input === 'نامحدود'){
            setResellerBotQuotaLimit($rid, null, true);
        }elseif(is_numeric($input) && (int)$input >= 0){
            setResellerBotQuotaLimit($rid, (int)$input, true);
        }else{
            sendMessage("❌ فقط عدد 0 یا بیشتر بفرستید. برای نامحدود هم all بفرستید.", $cancelKey);
            exit;
        }
        setUser("resellerAwaitToken_" . $rid, "step");
        sendMessage("✅ محدودیت ربات ثبت شد.

لطفا توکن ربات خود را وارد کنید✅
شما میتوانید با مراجعه به این ربات @BotFather و استارت ربات سپس‌با زدن دکمه /newbot اقدام به ساخت ربات کنید و در اخر به شما یه توکن (API) میده اونو برای ما بفرستید", $cancelKey);
        exit;
    }
}

// --- Reseller purchase flow: collect token / admin id after wallet payment
if(!$isChildBot && isset($text) && $text != null){
    if(preg_match('/^resellerAwaitToken_(\d+)$/', $userInfo['step'] ?? '', $mm)){
        ensureResellerTables();
        $rid = (int)$mm[1];
        $token = trim($text);

        // basic token format check
        if(!preg_match('/^\d{6,}:[A-Za-z0-9_-]{20,}$/', $token)){
            sendMessage("❌ فرمت توکن درست نیست.

لطفا توکن صحیح رو ارسال کن.");
            exit;
        }
        // validate with getMe
        $me = botWithToken($token, "getMe", []);
        if(!isset($me['ok']) || !$me['ok']){
            sendMessage("❌ توکن معتبر نیست.

لطفا دوباره توکن صحیح رو ارسال کن.");
            exit;
        }
        $botId = $me['result']['id'] ?? null;
        $username = $me['result']['username'] ?? null;

        $stmt = $connection->prepare("UPDATE `reseller_bots` SET `bot_token`=?, `bot_tg_id`=?, `bot_username`=? WHERE `id`=? AND `owner_userid`=?");
        $stmt->bind_param("sissi", $token, $botId, $username, $rid, $from_id);
        $stmt->execute();
        $stmt->close();

        // Create a dedicated database for this reseller bot (required to prevent mixing with mother DB)
        $dbOk = ensureResellerBotDatabase($rid);
        if(!$dbOk){
            // Disable bot until DB privilege is fixed
            $connection->query("UPDATE `reseller_bots` SET `status`=0 WHERE `id`={$rid} LIMIT 1");
            sendMessage("❌ خطا: دیتابیس اختصاصی برای ربات نمایندگی ساخته نشد.

برای امنیت، ساخت ربات متوقف شد تا دیتابیس ربات مادر با نماینده قاطی نشود.

✅ لطفاً به یوزر دیتابیس دسترسی CREATE DATABASE بدهید و دوباره ساخت را انجام دهید.");
            setUser('none','step');
            exit;
        }

setUser("resellerAwaitAdmin_" . $rid, "step");

        sendMessage("🟥🟥🟥🟥🟥🟥 50%

✅ توکن دریافت شد.

حالا ایدی عددی تلگرام خود را از این ربات دریافت کنید @userinfobot و برای ما بفرستید
⚠️توجه کنید⚠️ ایدی عددی باید فقط عدد باشه و هیج چیز اضافه دیگه ای نباشه");
        exit;
    }

    if(preg_match('/^resellerAwaitAdmin_(\d+)$/', $userInfo['step'] ?? '', $mm)){
        ensureResellerTables();
        $rid = (int)$mm[1];
        $adminId = trim($text);

        if(!preg_match('/^\d+$/', $adminId)){
            sendMessage("❌ فقط عدد ارسال کن (بدون متن اضافه).");
            exit;
        }

        $stmt = $connection->prepare("UPDATE `reseller_bots` SET `admin_userid`=? WHERE `id`=? AND `owner_userid`=?");
        $aid = (int)$adminId;
        $stmt->bind_param("iii", $aid, $rid, $from_id);
        $stmt->execute();
        $stmt->close();

        // Ownership was already checked by the setup flow. Verify the exact row
        // before registering its webhook; never announce success optimistically.
        $st=$connection->prepare("SELECT id,bot_username,admin_userid,expires_at FROM reseller_bots WHERE id=? AND owner_userid=? AND is_deleted=0 LIMIT 1");
        $st->bind_param('ii',$rid,$from_id);$st->execute();$row=$st->get_result()->fetch_assoc();$st->close();
        if(!$row || (int)$row['admin_userid']!==$aid || $aid<=0){sendMessage('❌ اطلاعات مالک یا مدیر معتبر نیست.');exit;}
        setUser('none','step');$userInfo['step']='none';
        sendMessage("✅ اطلاعات ساخت ربات ذخیره شد.\n🔄 در حال ثبت اتصال تلگرام...");
        try{$result=deltaResellerWebhookSetup($rid);}
        catch(Throwable $e){error_log('Reseller webhook setup failed: '.(int)$rid);$result=['ok'=>false];}
        $uname=empty($row['bot_username'])?'---':'@'.$row['bot_username'];
        $msg=deltaResellerWebhookMessage($result)."\n\nشناسه ربات: #".$rid."\nیوزرنیم: ".$uname;
        sendMessage($msg, ['inline_keyboard'=>[[['text'=>'🔄 ثبت مجدد اتصال','callback_data'=>'resUpdate_'.$rid]],[['text'=>'🔙 مدیریت ربات','callback_data'=>'myResBot_'.$rid]]]],null);
        // Preserve the administrator's creation report, without exposing bot tokens.
        $exp=(int)($row['expires_at']??0);
        $report="🧾 گزارش ساخت ربات نمایندگی\nشناسه: #".$rid."\nیوزرنیم: ".$uname."\nمالک: ".(int)$from_id."\nمدیر: ".$aid."\nانقضا: ".($exp>0?jdate('Y/m/d H:i',$exp):'---')."\n".deltaResellerWebhookMessage($result);
        foreach(getAllAdminIds() as $reportAdmin){
            if((int)$reportAdmin!==(int)$from_id)@bot('sendMessage',['chat_id'=>(int)$reportAdmin,'text'=>$report]);
        }
        exit;
    }
}




// --- Owner: reseller bot transfer / quota steps
if(!$isChildBot && isset($text)){
    if(preg_match('/^resTransfer_(\d+)$/', $userInfo['step'] ?? '', $mm)){
        ensureResellerTables();
        $rid = (int)$mm[1];
        $newOwner = trim($text);
        if(!preg_match('/^\d+$/', $newOwner)){
            sendMessage("❌ فقط آیدی عددی کاربر جدید را ارسال کنید.");
            exit;
        }
        $stmt = $connection->prepare("SELECT `id`,`bot_username` FROM `reseller_bots` WHERE `id`=? AND `owner_userid`=? AND `is_deleted`=0 LIMIT 1");
        $stmt->bind_param("ii", $rid, $from_id);
        $stmt->execute();
        $b = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if(!$b){
            setUser('none','step');
            sendMessage("❌ ربات پیدا نشد یا مالک آن نیستید.", $removeKeyboard);
            exit;
        }
        $no = (int)$newOwner;
        $stmt = $connection->prepare("UPDATE `reseller_bots` SET `owner_userid`=? WHERE `id`=? AND `owner_userid`=? LIMIT 1");
        $stmt->bind_param("iii", $no, $rid, $from_id);
        $stmt->execute();
        $stmt->close();
        setUser('none','step');
        sendMessage("✅ مالکیت ربات #{$rid} با موفقیت به آیدی {$no} منتقل شد.", $removeKeyboard);
        @bot('sendMessage', ['chat_id'=>$no, 'text'=>"✅ مالکیت یک ربات نمایندگی به شما منتقل شد.\nبرای مشاهده، در ربات اصلی بخش «ربات‌های من» را باز کنید."]);
        exit;
    }

    if(preg_match('/^resQuota(Inc|Dec)_(\d+)$/', $userInfo['step'] ?? '', $m) && $text != $buttonValues['cancel']){
        $rid = (int)$m[2];
        if(!resellerBotOwnerQuotaAllowed($rid)){
            setUser('none','step');
            sendMessage('❌ مدیریت محدودیت این ربات توسط مالک غیرفعال است و فقط مدیر ربات اصلی اجازه تغییر دارد.', $removeKeyboard);
            exit;
        }
        $stmt = $connection->prepare("SELECT `id` FROM `reseller_bots` WHERE `id`=? AND `owner_userid`=? AND `is_deleted`=0 LIMIT 1");
        $stmt->bind_param("ii", $rid, $from_id);
        $stmt->execute();
        $rr = $stmt->get_result();
        $stmt->close();
        if(!$rr || $rr->num_rows<1){
            setUser('none','step');
            sendMessage('❌ ربات پیدا نشد یا مالک آن نیستید.', $removeKeyboard);
            exit;
        }
        if(!is_numeric($text) || (int)$text < 0){
            sendMessage('فقط عدد 0 یا بیشتر بفرست');
            exit;
        }
        $mode = $m[1];
        $amount = (int)$text;
        $current = getResellerBotQuotaLimit($rid);
        if($current === null) $current = 0;
        $newValue = $mode === 'Inc' ? ($current + $amount) : max(0, $current - $amount);
        if($current === 0 && $newValue > 0) resetResellerBotQuotaUsage($rid);
        setResellerBotQuotaLimit($rid, $newValue, false);
        setUser('none','step');
        sendMessage('✅ انجام شد', $removeKeyboard);
        sendMessage("⚙️ مدیریت محدودیت ربات\n\n" . buildResellerBotQuotaText($rid), getResellerBotQuotaManageKeys($rid, 'myResBot_' . $rid), 'HTML');
        exit;
    }
}

// Manual provisioning is separate from the owner's paid checkout.
function deltaAdminResellerPlan($pid){
    global $connection;
    $st=$connection->prepare("SELECT days FROM reseller_plans WHERE id=? AND is_active=1 AND days>0 LIMIT 1");
    $st->bind_param('i',$pid);
    $st->execute();
    return (int)($st->get_result()->fetch_assoc()['days']??0);
}

function deltaAdminResellerCreate($draft,$token,$tgId,$name){
    global $connection;
    [$owner,$pid,$quota,$aid]=$draft;
    $now=time();
    $days=deltaAdminResellerPlan($pid);
    if(!$days || $days>intdiv(2147483647-$now,86400)) return [0,'پلن غیرفعال یا مدت آن نامعتبر است. دوباره پلن را انتخاب کنید.'];
    $expires=$now+$days*86400;
    $lock='delta-create-'.$tgId;
    $st=$connection->prepare("SELECT GET_LOCK(?, 2)");
    $st->bind_param('s',$lock);
    $st->execute();
    if((int)$st->get_result()->fetch_row()[0]!==1) return [0,'ساخت در حال انجام است. کمی بعد فهرست را بررسی کنید.'];
    try{
        $st=$connection->prepare("SELECT id FROM reseller_bots WHERE is_deleted=0 AND (bot_tg_id=? OR bot_token=?) LIMIT 1");
        $st->bind_param('is',$tgId,$token);
        $st->execute();
        if($st->get_result()->num_rows) return [0,'این ربات قبلاً ثبت شده. از لیست ربات‌ها آن را مدیریت کنید.'];
        $st=$connection->prepare("INSERT INTO reseller_bots
            (owner_userid,bot_token,bot_tg_id,bot_username,admin_userid,created_at,expires_at,volume_quota_limit,status)
            VALUES (?,?,?,?,?,?,?,?,0)");
        $st->bind_param('isisiiii',$owner,$token,$tgId,$name,$aid,$now,$expires,$quota);
        if(!$st->execute() || !$st->insert_id) throw new RuntimeException('insert failed');
        $rid=(int)$st->insert_id;
        return [$rid,''];
    }finally{
        $st=$connection->prepare("SELECT RELEASE_LOCK(?)");
        $st->bind_param('s',$lock);
        $st->execute();
    }
}

$manualStep=$userInfo['step']??'';
$manualPlan=preg_match('/^adminResBotsCreatePlan_([1-9]\d{0,15})_([1-9]\d{0,9})$/D',(string)($data??''),$manualMatch);
if($manualPlan || (isset($update->message->text) && in_array($manualStep,['rbNewQuota','rbNewAdmin','rbNewToken'],true))){
    if(!empty($isChildBot) || (int)$from_id<=0 || (int)$chat_id!==(int)$from_id ||
       ($from_id!=$admin && empty($userInfo['isAdmin']))){
        if($manualPlan) alert('دسترسی ندارید.',true);
        exit;
    }
    $cancel=['inline_keyboard'=>[[['text'=>'🔙 لغو ساخت','callback_data'=>'adminResellerBots']]]];
    $newRid=0;
    try{
        ensureResellerTables();
        if($manualPlan){
            $owner=(int)$manualMatch[1];
            $pid=(int)$manualMatch[2];
            $days=deltaAdminResellerPlan($pid);
            if(!$days){
                resetUserFlow();
                smartSendOrEdit($message_id,'این پلن دیگر فعال نیست. دوباره پلن را انتخاب کنید.',$cancel);
                exit;
            }
            setUser(json_encode([$owner,$pid]),'temp');
            setUser('rbNewQuota');
            smartSendOrEdit($message_id,"مالک: $owner\nمدت: $days روز\nسهمیه اصلی را به گیگابایت بفرستید. برای سهمیه نامحدود بنویسید «نامحدود».",$cancel);
            exit;
        }
        $draft=json_decode((string)($userInfo['temp']??''),true);
        $expected=['rbNewQuota'=>2,'rbNewAdmin'=>3,'rbNewToken'=>4];
        if(!is_array($draft) || count($draft)!==$expected[$manualStep] || empty($draft[0]) || empty($draft[1])){
            resetUserFlow();
            sendMessage('اطلاعات ساخت ناقص است. دوباره از مدیریت ربات‌ها شروع کنید.',$cancel);
            exit;
        }
        $input=trim((string)$text);
        if($manualStep==='rbNewQuota'){
            $unlimited=in_array(strtolower($input),['all','نامحدود'],true);
            if(!$unlimited && (!preg_match('/^\d{1,10}$/D',$input) || (int)$input>2147483647)){
                sendMessage('عدد صحیح 0 یا بیشتر، یا «نامحدود» بفرستید.',$cancel);
                exit;
            }
            $draft[]=$unlimited?null:(int)$input;
            setUser(json_encode($draft),'temp');
            setUser('rbNewAdmin');
            sendMessage('آیدی عددی مدیر را بفرستید. اگر مدیر همان مالک است، بنویسید «مالک».',$cancel);
            exit;
        }
        if($manualStep==='rbNewAdmin'){
            if($input==='مالک') $input=(string)$draft[0];
            if(!preg_match('/^[1-9]\d{0,15}$/D',$input)){
                sendMessage('آیدی عددی معتبر یا «مالک» بفرستید.',$cancel);
                exit;
            }
            $draft[]=(int)$input;
            setUser(json_encode($draft),'temp');
            setUser('rbNewToken');
            sendMessage("مالک: $draft[0]\nمدیر: $draft[3]\nسهمیه: ".($draft[2]===null?'نامحدود':$draft[2].' گیگ')."\nتوکن ربات جدید را از @BotFather بفرستید. با ارسال توکن، ساخت بدون برداشت از کیف پول شروع می‌شود.",$cancel);
            exit;
        }
        if(!preg_match('/^\d{6,16}:[A-Za-z0-9_-]{20,220}$/D',$input)){
            sendMessage('فرمت توکن صحیح نیست. دوباره بفرستید.',$cancel);
            exit;
        }
        $me=botWithToken($input,'getMe',[]);
        $tgId=(int)($me['result']['id']??0);
        if(empty($me['ok']) || !$tgId || empty($me['result']['username']) || $tgId===(int)$botToken){
            sendMessage('توکن ربات جدید تأیید نشد. توکن و اتصال تلگرام را بررسی کنید.',$cancel);
            exit;
        }
        [$newRid,$reason]=deltaAdminResellerCreate($draft,$input,$tgId,$me['result']['username']);
        if(!$newRid){sendMessage($reason,$cancel);exit;}
        resetUserFlow();
        $manage=['inline_keyboard'=>[[['text'=>'⚙️ مدیریت ربات','callback_data'=>'adminResBot_'.$newRid]]]];
        sendMessage("ربات #$newRid ثبت شد. در حال آماده‌سازی دیتابیس و اتصال تلگرام…");
        if(!ensureResellerBotDatabase($newRid)) throw new RuntimeException('database unavailable');
        if(!$connection->query("UPDATE reseller_bots SET status=1 WHERE id=$newRid AND is_deleted=0 AND db_name IS NOT NULL AND db_name<>''") || $connection->affected_rows!==1)
            throw new RuntimeException('activation failed');
        $result=deltaResellerWebhookSetup($newRid);
        sendMessage("ربات #$newRid @".$me['result']['username']."\nمالک: $draft[0]\nمدیر: $draft[3]\n".deltaResellerWebhookMessage($result),$manage);
    }catch(Throwable $e){
        error_log('Manual reseller creation failed #'.(int)$newRid.' at '.$e->getLine());
        if($newRid) sendMessage("ربات #$newRid ثبت شده ولی راه‌اندازی کامل نشد. دیتابیس و اتصال را در مدیریت بررسی کنید.",$manage??$cancel);
        else sendMessage('ساخت انجام نشد. دوباره تلاش کنید.',$cancel);
    }
    exit;
}

// --- Admin: reseller bots create / transfer steps
if(!$isChildBot && isset($text) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(preg_match('/^adminResBotTransfer_(\d+)$/', $userInfo['step'] ?? '', $mm)){
        ensureResellerTables();
        $rid=(int)$mm[1];
        $newOwner=trim($text);
        if(!preg_match('/^\d+$/',$newOwner)){
            sendMessage("❌ فقط آیدی عددی ارسال کنید.");
            exit;
        }
        $no=(int)$newOwner;
        $stmt=$connection->prepare("UPDATE reseller_bots SET owner_userid=? WHERE id=?");
        $stmt->bind_param("ii",$no,$rid);
        $stmt->execute();
        $stmt->close();
        setUser("none","step");
        sendMessage("✅ انتقال انجام شد. (ربات #$rid)");
        exit;
    }

    if(isset($update->message->text) && ($userInfo['step'] ?? '') == "adminResBotsCreateUser"){
        ensureResellerTables();
        $owner=trim($text);
        if(!preg_match('/^[1-9]\d{0,15}$/D',$owner)){
            sendMessage("❌ فقط آیدی عددی ارسال کنید.");
            exit;
        }
        // ask plan
        $res=$connection->query("SELECT * FROM reseller_plans WHERE is_active=1 ORDER BY id ASC");
        $rows=[];
        if($res){
            while($p=$res->fetch_assoc()){
                $rows[]=[['text'=>$p['title']." - ".number_format($p['price'])." تومان",'callback_data'=>"adminResBotsCreatePlan_" . (int)$owner . "_" . $p['id']]];
            }
        }
        $rows[]=[['text'=>$buttonValues['cancel'],'callback_data'=>"adminResellerBots"]];
        setUser("none","step");
        sendMessage(count($rows)>1?"پلن را انتخاب کنید:":"پلن فعالی وجود ندارد. ابتدا یک پلن فعال تعریف کنید.", ['inline_keyboard'=>$rows]);
        exit;
    }
}



// --- Admin: reseller plans add/edit steps (messages)
if(!$isChildBot && isset($text) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(($userInfo['step'] ?? '') == "adminResPlanAdd_title"){
        $title = trim($text);
        if($title==''){ sendMessage("❌ عنوان نامعتبر"); exit; }
        setUser($title,"temp");
        setUser("adminResPlanAdd_days","step");
        sendMessage("تعداد روز پلن را ارسال کنید (مثلا 30):");
        exit;
    }
    if(($userInfo['step'] ?? '') == "adminResPlanAdd_days"){
        $days = (int)trim($text);
        if($days<=0){ sendMessage("❌ تعداد روز نامعتبر"); exit; }
        setUser($days,"temp2");
        setUser("adminResPlanAdd_price","step");
        sendMessage("قیمت پلن (تومان) را ارسال کنید (عدد):");
        exit;
    }
    if(($userInfo['step'] ?? '') == "adminResPlanAdd_price"){
        ensureResellerTables();
        $price = (int)preg_replace('/\D/','', $text);
        $title = $userInfo['temp'] ?? '';
        $days = (int)($userInfo['temp2'] ?? 30);
        if($title==''){ sendMessage("❌ اطلاعات نامعتبر"); exit; }
        $now=time();
        $stmt=$connection->prepare("INSERT INTO reseller_plans (title, days, price, is_active, created_at) VALUES (?,?,?,?,?)");
        $active=1;
        $stmt->bind_param("siiii",$title,$days,$price,$active,$now);
        $stmt->execute();
        $stmt->close();
        setUser("none","step"); setUser("","temp"); setUser("","temp2");
        sendMessage("✅ پلن اضافه شد.");
        exit;
    }

    if(preg_match('/^adminResPlanEdit_(\d+)_title$/', $userInfo['step'] ?? '', $mm)){
        ensureResellerTables();
        $pid=(int)$mm[1];
        $title=trim($text);
        if($title==''){ sendMessage("❌ عنوان نامعتبر"); exit; }
        setUser($title,"temp");
        setUser("adminResPlanEdit_" . $pid . "_days","step");
        sendMessage("تعداد روز جدید را ارسال کنید:");
        exit;
    }
    if(preg_match('/^adminResPlanEdit_(\d+)_days$/', $userInfo['step'] ?? '', $mm)){
        $pid=(int)$mm[1];
        $days=(int)trim($text);
        if($days<=0){ sendMessage("❌ تعداد روز نامعتبر"); exit; }
        setUser($days,"temp2");
        setUser("adminResPlanEdit_" . $pid . "_price","step");
        sendMessage("قیمت جدید (تومان) را ارسال کنید:");
        exit;
    }
    if(preg_match('/^adminResPlanEdit_(\d+)_price$/', $userInfo['step'] ?? '', $mm)){
        ensureResellerTables();
        $pid=(int)$mm[1];
        $price=(int)preg_replace('/\D/','', $text);
        $title=$userInfo['temp'] ?? '';
        $days=(int)($userInfo['temp2'] ?? 30);
        $stmt=$connection->prepare("UPDATE reseller_plans SET title=?, days=?, price=? WHERE id=?");
        $stmt->bind_param("siii",$title,$days,$price,$pid);
        $stmt->execute();
        $stmt->close();
        setUser("none","step"); setUser("","temp"); setUser("","temp2");
        sendMessage("✅ ویرایش شد.");
        exit;
    }
}

if(strstr($text, "/start ")){
    $inviter = str_replace("/start ", "", $text);
    if($inviter < 0) exit();
    if($uinfo->num_rows == 0 && $inviter != $from_id){
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
        $stmt->bind_param("i", $inviter);
        $stmt->execute();
        $inviterInfo = $stmt->get_result();
        $stmt->close();
        
        if($inviterInfo->num_rows > 0){
            $first_name = !empty($first_name)?$first_name:" ";
            $username = !empty($username)?$username:" ";
            if($uinfo->num_rows == 0){
                $sql = "INSERT INTO `users` (`userid`, `name`, `username`, `refcode`, `wallet`, `date`, `refered_by`)
                                    VALUES (?,?,?, 0,0,?,?)";
                $stmt = $connection->prepare($sql);
                $time = time();
                $stmt->bind_param("issii", $from_id, $first_name, $username, $time, $inviter);
                $stmt->execute();
                $stmt->close();
            }else{
                $refcode = time();
                $sql = "UPDATE `users` SET `refered_by` = ? WHERE `userid` = ?";
                $stmt = $connection->prepare($sql);
                $stmt->bind_param("si", $inviter, $from_id);
                $stmt->execute();
                $stmt->close();
            }
            $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=?");
            $stmt->bind_param("i", $from_id);
            $stmt->execute();
            $uinfo = $stmt->get_result();
            $userInfo = $uinfo->fetch_assoc();
            $stmt->close();
            
            setUser("referedBy" . $inviter);
            $userInfo['step'] = "referedBy" . $inviter;
            sendMessage($mainValues['invited_user_joined_message'],null,null, $inviter);
        }
    }
    
    $text = "/start";
}

if(approvalFeatureActive() && !approvalIsPrivilegedUser()){
    $approvalStatus = $userInfo['approval_status'] ?? 'none';
    $approvalStep = $userInfo['step'] ?? 'none';
    $trimText = trim((string)($text ?? ''));
    $isStartCmd = ($trimText === '/start');

    if($approvalStep === 'approval_inviter'){
        if(isset($update->message) && $trimText !== '' && strpos($trimText, '/') !== 0){
            $resolvedInviter = approvalResolveInviter($trimText);
            if((preg_match('/^@?(\d+)$/', $trimText, $selfMatch) && (int)$selfMatch[1] === (int)$from_id) || ((int)($resolvedInviter['userid'] ?? 0) === (int)$from_id)){
                sendMessage('شما نمی‌توانید خودتان را به عنوان معرف وارد کنید. لطفا شماره یا آیدی معرف معتبر را وارد کنید.', null, null);
                exit;
            }
            approvalStorePendingRequest($from_id, $trimText, $resolvedInviter, null);
            approvalReloadCurrentUser();
            approvalSendRequestToAdmins($from_id);
            approvalPendingNotice();
            exit;
        }
        approvalPromptForInviter();
        exit;
    }

    if($approvalStatus === 'approved'){
        // continue normal flow
    }elseif($approvalStatus === 'pending'){
        approvalPendingNotice();
        exit;
    }elseif($approvalStatus === 'rejected'){
        if($isStartCmd){
            approvalResetForRetry($from_id);
            approvalReloadCurrentUser();
            approvalPromptForInviter();
        }else{
            approvalDeniedNotice(true);
        }
        exit;
    }else{
        if($isStartCmd){
            approvalResetForRetry($from_id);
            approvalReloadCurrentUser();
            approvalPromptForInviter();
        }else{
            sendMessage('برای شروع ابتدا /start را بزنید.', null, null);
        }
        exit;
    }
}
if($userInfo['phone'] == null && $from_id != $admin && $userInfo['isAdmin'] != true && $botState['requirePhone'] == "on"){
    if(isset($update->message->contact)){
        $contact = $update->message->contact;
        $phone_number = $contact->phone_number;
        $phone_id = $contact->user_id;
        if($phone_id != $from_id){
            sendMessage($mainValues['please_select_from_below_buttons']);
            exit();
        }else{
            if(!preg_match('/^\+98(\d+)/',$phone_number) && !preg_match('/^98(\d+)/',$phone_number) && !preg_match('/^0098(\d+)/',$phone_number) && $botState['requireIranPhone'] == 'on'){
                sendMessage($mainValues['use_iranian_number_only']);
                exit();
            }
            setUser($phone_number, 'phone');
            
            sendMessage($mainValues['phone_confirmed'],$removeKeyboard);
            $text = "/start";
            
            $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=?");
            $stmt->bind_param("i", $from_id);
            $stmt->execute();
            $uinfo = $stmt->get_result();
            $userInfo = $uinfo->fetch_assoc();
            $stmt->close();
        }
    }else{
        sendMessage($mainValues['send_your_phone_number'], json_encode([
			'keyboard' => [[[
					'text' => $buttonValues['send_phone_number'],
					'request_contact' => true,
				]]],
			'resize_keyboard' => true
		]));
		exit();
    }
}
// Independent Pasarguard trial; respect normal mother-bot access gates above.
if(deltaRamanHandle()) exit;

// Seven-day school-supplies charity campaign (main bot only).
require_once __DIR__ . '/charity_campaign.php';

// Isolated, optional phone registration; runs after the existing approval and phone gates.
require_once __DIR__ . '/phone_registration.php';
if(isset($update->callback_query) && duHandle())exit;
if (phoneRegHandle()) exit;

if(preg_match('/^\/([Ss]tart)/', $text) or $text == $buttonValues['back_to_main'] or $data == 'mainMenu') {
    setUser();
    setUser("", "temp"); 
    if(isset($data) and $data == "mainMenu"){
        $res = smartSendOrEdit($message_id, $mainValues['start_message'], getMainKeys());
        if(!$res->ok){
            sendMessage($mainValues['start_message'], getMainKeys());
        }
    }else{
        if($from_id != $admin && empty($userInfo['first_start'])){
            setUser('sent','first_start');
            $keys = json_encode(['inline_keyboard'=>[
                [['text'=>$buttonValues['send_message_to_user'],'callback_data'=>'sendMessageToUser' . $from_id]]
            ]]);
    
            sendToAdmins(str_replace(["FULLNAME", "USERNAME", "USERID"], ["<a href='tg://user?id=$from_id'>$first_name</a>", $username, $from_id], $mainValues['new_member_joined'])
                ,$keys, "html");
        }
        sendMessage($mainValues['start_message'],getMainKeys());
    }
}

// ------------------------------------------------------------
// Admin panel: support BOTH inline keyboards (callback_data) and
// reply keyboards (plain text buttons).
// Many installations use ReplyKeyboardMarkup for admin menus;
// in that case $data is empty and only $text is populated.
// ------------------------------------------------------------
if(($from_id == $admin || ($userInfo['isAdmin'] ?? false) == true) && (empty($data) || $data === null)){
    $t = trim((string)$text);
    // normalize common Persian/RTL invisible chars
    $t = str_replace(["\xE2\x80\x8C", "\xE2\x80\x8F", "\xE2\x80\xAA", "\xE2\x80\xAC"], '', $t);

    // loose matching for buttons in older themes
    if(
        $t === 'ربات ها🤖' || $t === 'ربات ها 🤖' || $t === '🤖 ربات ها' || $t === '🤖 ربات' ||
        $t === '🤖 ربات‌ها' || $t === 'ربات‌ها' || $t === 'ربات ها' || $t === 'ربات‌ها' ||
        $t === 'مدیریت ربات 🤖' || $t === 'مدیریت ربات' || $t === '🤖 مدیریت ربات' ||
        $t === 'مدیریت ربات ها 🤖' || $t === '🤖 مدیریت ربات ها' || $t === 'مدیریت ربات ها' ||
        $t === 'مدیریت ربات‌ها' || $t === '🤖 مدیریت ربات‌ها'
    ){
        resetUserFlow();
        // In child/reseller bots, don't show/route reseller-bots management menu
        if(empty($isChildBot)){
            $data = 'adminResellerBots';
        }
    }

    // Reseller plans management (admin)
    if($t === 'افزودن پلن' || $t === '➕ افزودن پلن' || $t === '➕ افزودن پلن نمایندگی' || $t === 'افزودن پلن نمایندگی'){
        setUser('none','step');
        $data = 'addResellerPlan';
    }
    if($t === 'پلن های نمایندگی' || $t === '📦 پلن های نمایندگی' || $t === 'مدیریت پلن های نمایندگی' || $t === 'پلن‌های نمایندگی'){
        setUser('none','step');
        // unify route name to the actual handler below
        $data = 'adminResPlans';
    }
    if($t === 'بکاپ 🗄' || $t === '🗄 بکاپ' || $t === 'بکاپ' || $t === 'مدیریت بکاپ 🗄' || $t === 'مدیریت بکاپ'){
        $data = 'adminBackupMenu';
    }

    // Admin reseller bots menu (reply keyboard fallbacks)
    if($t === '📋 لیست ربات ها' || $t === 'لیست ربات ها' || $t === 'لیست ربات ها 📋' || $t === 'لیست ربات‌ها'){
        $data = 'adminResBotsList_0';
    }
    if($t === '➕ ساخت ربات جدید' || $t === '➕ ساخت ربات'){
        $data = 'adminResBotsCreate';
    }
    if($t === '🔙 بازگشت به پنل مدیریت' || $t === 'بازگشت به پنل مدیریت' || $t === '😪 منصرف شدم بیخیال' || $t === 'منصرف شدم بیخیال 😪' || $t === 'منصرف شدم بیخیال'){
        setUser('none','step');
        $data = 'managePanel';
    }
}

// ===== User text keyboard routing for reseller bot management =====
if(!($from_id == $admin || ($userInfo['isAdmin'] ?? false) == true) && (empty($data) || $data === null)){
    $t2 = trim((string)$text);
    $t2 = str_replace(["\xE2\x80\x8C", "\xE2\x80\x8F", "\xE2\x80\xAA", "\xE2\x80\xAC"], '', $t2);
    if($t2 === 'مدیریت ربات' || $t2 === 'مدیریت ربات 🤖' || $t2 === 'ربات نمایندگی 🤖' || $t2 === '🤖 ربات نمایندگی' || $t2 === 'ربات نمایندگی'){
        // For normal users, send them to their reseller bots list (or purchase flow)
        $data = 'myResellerBots';
    }
}



function smartSendOrEdit($msgId, $txt, $keys = null, $parse_mode = null){
    global $chat_id, $update;
    if(isset($update->callback_query) && !empty($update->callback_query->id)){
        bot('answerCallbackQuery', ['callback_query_id'=>$update->callback_query->id]);
    }
    $replyMarkup=null;
    if($keys!==null){
        $replyMarkup=is_string($keys)?$keys:json_encode($keys,JSON_UNESCAPED_UNICODE);
    }
    $prepared=deltaPrepareEditableTextPayload($txt,$parse_mode);
    $base=[
        'chat_id'=>$chat_id,
        'text'=>$prepared['text'],
    ];
    if(!empty($prepared['entities'])){
        $base['entities']=json_encode($prepared['entities'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }elseif($prepared['parse_mode']){
        $base['parse_mode']=$prepared['parse_mode'];
    }
    if($replyMarkup) $base['reply_markup']=$replyMarkup;

    if(!empty($GLOBALS['data']) && !empty($msgId)){
        $edit=$base;
        $edit['message_id']=$msgId;
        $r=bot('editMessageText',$edit);
        $ok=false;
        if(is_array($r) && isset($r['ok'])) $ok=(bool)$r['ok'];
        elseif(is_object($r) && isset($r->ok)) $ok=(bool)$r->ok;
        elseif($r===true) $ok=true;
        if(!$ok) return bot('sendMessage',$base);
        return $r;
    }
    return bot('sendMessage',$base);
}


// NOTE: removed old ReplyKeyboard-based adminResellerBots menu.
// We use InlineKeyboard ("glass" buttons) below.


// ===== Admin Reseller Plans =====
if($data=='adminResPlans' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
        // Remove ReplyKeyboard (make UI glass/inline) when entering this menu
    if(!isset($update->callback_query) || empty($update->callback_query)){
        bot('sendMessage', [
            'chat_id'=>$chat_id,
            'text'=>' ',
            'reply_markup'=>json_encode(['remove_keyboard'=>true])
        ]);
    }

$res = $connection->query("SELECT * FROM reseller_plans ORDER BY id DESC");
    $msg = "📦 پلن های نمایندگی:\n\n";
    if(!$res || $res->num_rows==0){
        $msg .= "هیچ پلنی ثبت نشده.\n";
    }else{
        while($p = $res->fetch_assoc()){
            $status = ((int)$p['is_active']===1) ? "✅ فعال" : "⛔ غیرفعال";
            $msg .= "🆔 {$p['id']} | {$p['title']}\n⏳ {$p['days']} روز | 💰 ".number_format($p['price'])." تومان | {$status}\n\n";
        }
    }
    $ik = [
        'inline_keyboard'=>[
            [['text'=>'➕ افزودن پلن نمایندگی','callback_data'=>'addResellerPlan']],
            [['text'=>'🔄 فعال/غیرفعال کردن پلن','callback_data'=>'resellerPlanToggleMenu']],
            [['text'=>'🗑 حذف پلن','callback_data'=>'resellerPlanDeleteMenu']],
            [['text'=>'😪 منصرف شدم بیخیال','callback_data'=>'managePanel']]
        ]
    ];
    smartSendOrEdit($message_id, $msg, json_encode($ik));
    exit;
}

// Inline submenu: choose plan to toggle
if($data=='resellerPlanToggleMenu' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
    $res = $connection->query("SELECT id,title,is_active FROM reseller_plans ORDER BY id DESC");
    $rows=[];
    if($res){
        while($p=$res->fetch_assoc()){
            $st = ((int)$p['is_active']===1) ? "✅" : "⛔";
            $rows[]=[[ 'text'=> $st." ".$p['title'], 'callback_data'=>"toggleResellerPlan_".$p['id'] ]];
        }
    }
    $rows[]=[[ 'text'=>$buttonValues['cancel'], 'callback_data'=>"adminResPlans" ]];
    smartSendOrEdit($message_id, "یک پلن برای تغییر وضعیت انتخاب کنید:", json_encode(['inline_keyboard'=>$rows]));
    exit;
}

if(preg_match('/^toggleResellerPlan_(\d+)$/',$data,$mm) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
    $pid = (int)$mm[1];
    $connection->query("UPDATE reseller_plans SET is_active = IF(is_active=1,0,1) WHERE id={$pid} LIMIT 1");
    smartSendOrEdit($message_id, "✅ وضعیت پلن تغییر کرد.", null);
    exit;
}

// Inline submenu: choose plan to delete
if($data=='resellerPlanDeleteMenu' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
    $res = $connection->query("SELECT id,title FROM reseller_plans ORDER BY id DESC");
    $rows=[];
    if($res){
        while($p=$res->fetch_assoc()){
            $rows[]=[[ 'text'=> "🗑 ".$p['title'], 'callback_data'=>"delResellerPlan_".$p['id'] ]];
        }
    }
    $rows[]=[[ 'text'=>$buttonValues['cancel'], 'callback_data'=>"adminResPlans" ]];
    smartSendOrEdit($message_id, "یک پلن برای حذف انتخاب کنید:", json_encode(['inline_keyboard'=>$rows]));
    exit;
}

if(preg_match('/^delResellerPlan_(\d+)$/',$data,$mm) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
    $pid = (int)$mm[1];
    $connection->query("DELETE FROM reseller_plans WHERE id={$pid} LIMIT 1");
    smartSendOrEdit($message_id, "🗑 پلن حذف شد.", null);
    exit;
}

// Start add reseller plan flow (both inline + text)
if($data=='addResellerPlan' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser('addResellerPlan');
    delMessage();
    sendMessage("عنوان پلن، تعداد روز و قیمت را به صورت زیر ارسال کنید:\n\nعنوان-روز-قیمت\nمثال:\nپلن یک ماهه-30-500000", $cancelKey);
    exit;
}

if($userInfo['step']=='addResellerPlan' && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
    $parts = explode('-', trim($text));
    if(count($parts) < 3){
        sendMessage("فرمت اشتباه است.\n\nعنوان-روز-قیمت\nمثال:\nپلن یک ماهه-30-500000", $cancelKey);
        exit;
    }
    $title = trim($parts[0]);
    $days  = (int)trim($parts[1]);
    $price = (int)trim($parts[2]);
    if($title=='' || $days<=0 || $price<0){
        sendMessage("مقادیر نامعتبر است. دوباره تلاش کنید.\n\nعنوان-روز-قیمت", $cancelKey);
        exit;
    }
    $stmt = $connection->prepare("INSERT INTO reseller_plans (title,days,price,is_active,created_at) VALUES (?,?,?,?,?)");
    $isActive = 1;
    $now = time();
    $stmt->bind_param("siiii", $title, $days, $price, $isActive, $now);
    $stmt->execute();
    $stmt->close();
    setUser("none","step");
    sendMessage("✅ پلن نمایندگی ثبت شد.", null);
    exit;
}


// ===== Admin Backup Menu =====
if($data=='adminBackupMenu' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $abKey = getAutoBackupStateKey();
    $st = getSettingValue($abKey, '{"enabled":0,"last":0,"interval_min":1440}');
    $stj = json_decode($st, true);
    $enabled = (int)($stj['enabled'] ?? 0);
    $interval = (int)($stj['interval_min'] ?? 1440);
    if($interval < 1) $interval = 1;
    $keys = ['inline_keyboard'=>[
        [['text'=>($enabled?"✅ بکاپ خودکار: روشن":"❌ بکاپ خودکار: خاموش"),'callback_data'=>'adminBackupToggle']],
        [['text'=>"⏱ تنظیم فاصله بکاپ (الان: {$interval} دقیقه)",'callback_data'=>'adminBackupSetInterval']],
        [['text'=>'🗄 بکاپ دستی (همین الان)','callback_data'=>'adminBackupGet']],
        [['text'=>'📤 افزودن/بازگردانی بکاپ','callback_data'=>'adminBackupRestore']],
        [['text'=>'🗂 لیست بکاپ‌ها','callback_data'=>'adminBackupFiles_0']],

        [['text'=>$buttonValues['back_button'],'callback_data'=>'managePanel']],
    ]];
    smartSendOrEdit(
        $message_id,
        "🗄 مدیریت بکاپ\n\n".
        "- بکاپ خودکار: هر {$interval} دقیقه (در صورت فعال بودن)\n".
        (!$isChildBot && (string)$from_id === (string)$admin
            ? "- بکاپ دستی و خودکار مادر: فایل رمزگذاری‌شده کل مجموعه\n- بازگردانی: فایل را بفرستید و رمز بازیابی را وارد کنید؛ مجوز یک‌بارمصرف آپدیت لازم است."
            : "- بکاپ دستی: فایل SQL دیتابیس همین ربات\n- بازگردانی: فایل SQL را ارسال کنید"),
        $keys
    );
}

if($data=='adminBackupToggle' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $abKey = getAutoBackupStateKey();
    $st = getSettingValue($abKey, '{"enabled":0,"last":0,"interval_min":1440}');
    $stj = json_decode($st, true);
    $enabled = (int)($stj['enabled'] ?? 0);
    $stj['enabled'] = $enabled ? 0 : 1;
    upsertSettingValue($abKey, json_encode($stj, JSON_UNESCAPED_UNICODE));
    alert($stj['enabled']?"بکاپ خودکار روشن شد":"بکاپ خودکار خاموش شد");
    $data = 'adminBackupMenu';
}

if($data=='adminBackupSetInterval' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser('awaiting_backup_interval','step');
    smartSendOrEdit(
        $message_id,
        "⏱ فاصله بکاپ خودکار را به دقیقه ارسال کنید.\n\nمثال: 30\n(حداقل 1 دقیقه)",
        ['inline_keyboard'=>[[['text'=>$buttonValues['back_button'],'callback_data'=>'adminBackupMenu']]]]
    );
}

if($data=='adminBackupGet' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if (!$isChildBot && (string)$from_id === (string)$admin && !isShellExecAvailable()) {
        sendMessage('❌ اجرای سرویس بکاپ کامل در دسترس نیست؛ بکاپ ناقص ارسال نشد.');
        exit;
    }
    // Run backup asynchronously to avoid webhook/callback timeouts (prevents bot "hang")
    alert('✅ درخواست بکاپ ثبت شد. در حال آماده‌سازی...');

    $tokenToUse = $GLOBALS['botToken'] ?? ($botToken ?? null);
    if(!$tokenToUse){
        alert('❌ توکن ربات پیدا نشد.', true);
        exit;
    }

    if(isShellExecAvailable()){
        $worker = __DIR__ . '/backup_worker.php';
        $dbToUse = $GLOBALS['dbName'] ?? ($dbName ?? '');
        $cmd = 'nohup php ' . escapeshellarg($worker) . ' backup ' . escapeshellarg($tokenToUse) . ' ' . escapeshellarg($from_id) . ' ' . escapeshellarg('deltabotvps_backup') . ' ' . escapeshellarg($dbToUse) . ' >/dev/null 2>&1 &';
        @shell_exec($cmd);
    }else{
        // Fallback (sync) - may take time on large DB
        $tmp = dbCreateSqlBackupFile('deltabotvps_backup');
        if(!$tmp){
            alert('❌ خطا در ساخت بکاپ (دسترسی/محدودیت هاست یا دیتابیس)', true);
        }else{
            if(@filesize($tmp) > 49*1024*1024){
                alert('❌ حجم بکاپ خیلی زیاد است و تلگرام اجازه ارسال نمی‌دهد.', true);
            }else{
                $sd = sendDocument($tmp, "🗄 بکاپ دیتابیس\n".date('Y-m-d H:i:s'));
                if(isset($sd['ok']) && $sd['ok']){
                    @unlink($tmp);
                    alert('✅ بکاپ ارسال شد');
                }else{
                    alert('❌ ارسال بکاپ ناموفق بود.', true);
                }
            }
        }
    }
}


if($data=='adminBackupRestore' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser('awaiting_backup_sql','step');
    smartSendOrEdit($message_id, (!$isChildBot && (string)$from_id === (string)$admin ? "📤 فایل بکاپ رمزگذاری‌شده DELTA-FULL یا SQL را ارسال کنید. فایل کامل را بفرستید، سپس رمز بازیابی را وارد کنید. مجوز یک‌بارمصرف آپدیت و تطبیق هش فایل الزامی است. بازگردانی SQL قدیمی جایگزین دیتابیس فعلی می‌شود." : "📤 فایل بکاپ SQL را ارسال کنید.\n⚠️ بازگردانی SQL دیتابیس فعلی را جایگزین می‌کند."), ['inline_keyboard'=>[[['text'=>$buttonValues['back_button'],'callback_data'=>'adminBackupMenu']]]]);
}

// ===== Admin Backup Files List (stored on server) =====
if(preg_match('/^adminBackupFiles_(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $page = (int)$m[1];
    if($page < 0) $page = 0;
    $per = 10;
    $dir = ensureBackupDir();
    $files = [];
    if(is_dir($dir)){
        $scan = @scandir($dir);
        if(is_array($scan)){
            foreach($scan as $f){
                if($f === '.' || $f === '..') continue;
                if(!preg_match('/\.sql(\.gz)?$/i', $f) && !(!$isChildBot && (string)$from_id === (string)$admin && preg_match('/^DELTA-FULL-\d{8}_\d{6}-[a-f0-9]{8}\.delta\.gpg$/D', $f))) continue;
                $full = $dir . '/' . $f;
                if(is_file($full)) $files[] = $f;
            }
        }
    }
    // Sort newest first (by filename timestamp, fallback to mtime)
    usort($files, function($a,$b) use($dir){
        $ta = @filemtime($dir . '/' . $a); if(!$ta) $ta = 0;
        $tb = @filemtime($dir . '/' . $b); if(!$tb) $tb = 0;
        return $tb <=> $ta;
    });

    $total = count($files);
    $start = $page*$per;
    $slice = array_slice($files, $start, $per);

    $rows = [];
    if($total == 0){
        $rows[] = [['text'=>'هیچ بکاپی روی سرور ذخیره نشده است.','callback_data'=>'noop']];
    }else{
        foreach($slice as $i => $fname){
            $idx = $start + $i;
            // show short name (Telegram limit)
            $label = (strlen($fname) > 30) ? (substr($fname,0,12).'…'.substr($fname,-15)) : $fname;
            $rows[] = [
                ['text'=>"🗄 {$label}", 'callback_data'=>"adminBackupShow_{$idx}_{$page}"]
            ];
        }
    }

    $nav = [];
    if($page > 0) $nav[] = ['text'=>"⬅️ قبلی", 'callback_data'=>"adminBackupFiles_" . ($page-1)];
    if(($start + $per) < $total) $nav[] = ['text'=>"➡️ بعدی", 'callback_data'=>"adminBackupFiles_" . ($page+1)];
    if(!empty($nav)) $rows[] = $nav;

    $rows[] = [['text'=>$buttonValues['back_button'], 'callback_data'=>'adminBackupMenu']];

    $title = "🗂 لیست بکاپ‌های ذخیره‌شده روی سرور\n\n".
             "تعداد کل: {$total}\n".
             "برای هر بکاپ، گزینه حذف/بازگردانی را بزنید.";
    smartSendOrEdit($message_id, $title, ['inline_keyboard'=>$rows]);
}

if(preg_match('/^adminBackupShow_(\d+)_(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $idx = (int)$m[1];
    $page = (int)$m[2];
    $dir = ensureBackupDir();
    $files = [];
    if(is_dir($dir)){
        $scan = @scandir($dir);
        if(is_array($scan)){
            foreach($scan as $f){
                if($f === '.' || $f === '..') continue;
                if(!preg_match('/\.sql(\.gz)?$/i', $f) && !(!$isChildBot && (string)$from_id === (string)$admin && preg_match('/^DELTA-FULL-\d{8}_\d{6}-[a-f0-9]{8}\.delta\.gpg$/D', $f))) continue;
                $full = $dir . '/' . $f;
                if(is_file($full)) $files[] = $f;
            }
        }
    }
    usort($files, function($a,$b) use($dir){
        $ta = @filemtime($dir . '/' . $a); if(!$ta) $ta = 0;
        $tb = @filemtime($dir . '/' . $b); if(!$tb) $tb = 0;
        return $tb <=> $ta;
    });

    if($idx < 0 || $idx >= count($files)){
        alert('❌ بکاپ انتخاب‌شده پیدا نشد یا لیست تغییر کرده است.', true);
        $data = "adminBackupFiles_{$page}";
    }else{
        $fname = $files[$idx];
        $full = $dir . '/' . $fname;
        $sz = @filesize($full);
        $mt = @filemtime($full);
        $szTxt = $sz ? round($sz/1024/1024,2).' MB' : '---';
        $mtTxt = $mt ? date('Y-m-d H:i:s', $mt) : '---';

        $txt = "🗄 بکاپ انتخاب‌شده\n\n".
               "نام فایل: {$fname}\n".
               "زمان: {$mtTxt}\n".
               "حجم: {$szTxt}\n\n".
               "می‌خواهید چه کاری انجام دهید؟";

        $keys = ['inline_keyboard'=>[
            [
                ['text'=>'🗑 حذف', 'callback_data'=>"adminBackupDel_{$idx}_{$page}"],
                ['text'=>'♻️ بازگردانی', 'callback_data'=>"adminBackupRestoreFromFile_{$idx}_{$page}"],
            ],
            [['text'=>$buttonValues['back_button'], 'callback_data'=>"adminBackupFiles_{$page}"]],
        ]];
        smartSendOrEdit($message_id, $txt, $keys);
    }
}

if(preg_match('/^adminBackupDel_(\d+)_(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $idx = (int)$m[1];
    $page = (int)$m[2];
    $dir = ensureBackupDir();
    $files = [];
    if(is_dir($dir)){
        $scan = @scandir($dir);
        if(is_array($scan)){
            foreach($scan as $f){
                if($f === '.' || $f === '..') continue;
                if(!preg_match('/\.sql(\.gz)?$/i', $f) && !(!$isChildBot && (string)$from_id === (string)$admin && preg_match('/^DELTA-FULL-\d{8}_\d{6}-[a-f0-9]{8}\.delta\.gpg$/D', $f))) continue;
                $full = $dir . '/' . $f;
                if(is_file($full)) $files[] = $f;
            }
        }
    }
    usort($files, function($a,$b) use($dir){
        $ta = @filemtime($dir . '/' . $a); if(!$ta) $ta = 0;
        $tb = @filemtime($dir . '/' . $b); if(!$tb) $tb = 0;
        return $tb <=> $ta;
    });

    if($idx < 0 || $idx >= count($files)){
        alert('❌ بکاپ انتخاب‌شده پیدا نشد.', true);
    }else{
        $fname = $files[$idx];
        $full = $dir . '/' . $fname;
        if(@unlink($full)){
            alert('✅ بکاپ حذف شد.');
        }else{
            alert('❌ حذف بکاپ ناموفق بود (سطح دسترسی/قفل فایل).', true);
        }
    }
    $data = "adminBackupFiles_{$page}";
}

if(preg_match('/^adminBackupRestoreFromFile_(\d+)_(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    // Restore directly from a stored SQL file (server-side)
    $idx = (int)$m[1];
    $page = (int)$m[2];
    $dir = ensureBackupDir();
    $files = [];
    if(is_dir($dir)){
        $scan = @scandir($dir);
        if(is_array($scan)){
            foreach($scan as $f){
                if($f === '.' || $f === '..') continue;
                if(!preg_match('/\.sql(\.gz)?$/i', $f) && !(!$isChildBot && (string)$from_id === (string)$admin && preg_match('/^DELTA-FULL-\d{8}_\d{6}-[a-f0-9]{8}\.delta\.gpg$/D', $f))) continue;
                $full = $dir . '/' . $f;
                if(is_file($full)) $files[] = $f;
            }
        }
    }
    usort($files, function($a,$b) use($dir){
        $ta = @filemtime($dir . '/' . $a); if(!$ta) $ta = 0;
        $tb = @filemtime($dir . '/' . $b); if(!$tb) $tb = 0;
        return $tb <=> $ta;
    });

    if($idx < 0 || $idx >= count($files)){
        alert('❌ بکاپ انتخاب‌شده پیدا نشد.', true);
        $data = "adminBackupFiles_{$page}";
    }else{
        $fname = $files[$idx];
        $full = $dir . '/' . $fname;
        smartSendOrEdit($message_id, "♻️ در حال بازگردانی بکاپ: {$fname}\n\nممکن است چند دقیقه طول بکشد...", ['inline_keyboard'=>[[['text'=>$buttonValues['back_button'], 'callback_data'=>"adminBackupFiles_{$page}"]]]]);

        $tokenToUse = $GLOBALS['botToken'] ?? ($botToken ?? null);
        if($tokenToUse && isShellExecAvailable()){
            $worker = __DIR__ . '/backup_worker.php';
            $dbToUse = $GLOBALS['dbName'] ?? ($dbName ?? '');
            $cmd = 'nohup php ' . escapeshellarg($worker) . ' restore ' . escapeshellarg($tokenToUse) . ' ' . escapeshellarg($from_id) . ' ' . escapeshellarg($full) . ' ' . escapeshellarg($dbToUse) . ' >/dev/null 2>&1 &';
            @shell_exec($cmd);
        }else{
            // Fallback (sync) - may take time on large DB
            // Never bypass the worker's authenticated backup validation.
            $ok = false;
            if($ok){
                sendMessage("✅ بکاپ با موفقیت بازگردانی شد.");
            }else{
                sendMessage("❌ خطا در بازگردانی بکاپ. فایل SQL معتبر نیست یا اجرای کوئری‌ها با خطا مواجه شد.");
            }
        }
        // stay on list
        $data = "adminBackupFiles_{$page}";
    }
}



if(preg_match('/^adminResBotsList_(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
    $page = (int)$m[1];
    $per = 15;
    $off = $page*$per;
    $res = $connection->query("SELECT rb.*, u.name as uname FROM reseller_bots rb LEFT JOIN users u ON u.userid=rb.owner_userid WHERE rb.status=1 ORDER BY rb.id DESC LIMIT $off, $per");
    if(!$res){
        smartSendOrEdit($message_id, "❌ خطای دیتابیس:
".$connection->error, ['inline_keyboard'=>[[['text'=>$buttonValues['back_button'],'callback_data'=>'adminResellerBots']]]]);
        return;
    }
    $rows = [];
    if($res && $res->num_rows>0){
        while($b = $res->fetch_assoc()){
            $uname = $b['bot_username'] ? '@'.$b['bot_username'] : '---';
            $rows[] = [['text'=>$uname." | #".$b['id'],'callback_data'=>"adminResBot_" . $b['id']]];
        }
    }else{
        $rows[] = [['text'=>"موردی یافت نشد",'callback_data'=>"noop"]];
    }
    $nav=[];
    if($page>0) $nav[]=['text'=>"⬅️ قبلی",'callback_data'=>"adminResBotsList_" . ($page-1)];
    $nav[]=['text'=>"➡️ بعدی",'callback_data'=>"adminResBotsList_" . ($page+1)];
    $rows[]=$nav;
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>"adminResellerBots"]];
    smartSendOrEdit($message_id, "📋 لیست ربات ها", ['inline_keyboard'=>$rows]);
}

if(preg_match('/^adminResBot_(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){ 
    ensureResellerTables();
    $rid=(int)$m[1];
    $res=$connection->query("SELECT rb.*, u.name as uname FROM reseller_bots rb LEFT JOIN users u ON u.userid=rb.owner_userid WHERE rb.id=$rid LIMIT 1");
    $b=$res?$res->fetch_assoc():null;
    if(!$b){
        smartSendOrEdit($message_id,"❌ پیدا نشد.",['inline_keyboard'=>[[['text'=>$buttonValues['back_button'],'callback_data'=>"adminResBotsList_0"]]]]);
    }else{
        $exp=jdate('Y/m/d H:i',(int)$b['expires_at']);
        $uname=$b['bot_username']?'@'.$b['bot_username']:'---';
        $txt="🤖 مشخصات ربات

"
            ."شناسه: #{$b['id']}
"
            ."یوزرنیم: {$uname}
"
            ."مالک: {$b['owner_userid']} ".($b['uname']?("(".htmlspecialchars($b['uname'], ENT_QUOTES, 'UTF-8').")"):"")."
"
            ."ادمین: {$b['admin_userid']}
"
            ."انقضا: {$exp}

"
            . buildResellerBotQuotaText((int)$b['id']) . "
";
        $keys=['inline_keyboard'=>[
            [['text'=>"🔁 تمدید",'callback_data'=>"adminResBotRenew_" . $b['id']]],
            [['text'=>"🔄 انتقال",'callback_data'=>"adminResBotTransfer_" . $b['id']]],
            ...((empty($isChildBot) && (int)$from_id===(int)$admin)?[[['text'=>"📦 اضافه کردن پنل و پلن",'callback_data'=>"rcOpen_" . $b['id']]]]:[]),
            ...((empty($isChildBot) && (int)$from_id===(int)$admin)?[[['text'=>"👥 افزودن و حذف ادمین",'callback_data'=>"raList_" . $b['id'] . "_0"]]]:[]),
            ...((empty($isChildBot) && (int)$from_id===(int)$admin)?[[['text'=>"🔧 ثبت مجدد اتصال نمایندگی",'callback_data'=>"adminResHook_" . $b['id']]]]:[]),
            ...((empty($isChildBot) && (int)$from_id===(int)$admin)?[[['text'=>"📦 انتقال اشتراک‌های مالک از ربات مادر",'callback_data'=>"rbMovePreview_" . $b['id']]]]:[]),
            [['text'=>"➕➖ مدیریت محدودیت",'callback_data'=>"adminResBotQuota_" . $b['id']]],
            [['text'=>(((int)($b['quota_owner_allowed'] ?? 0)===1)?"🔒 بستن مدیریت محدودیت برای مالک":"🔓 اجازه مدیریت محدودیت به مالک"),'callback_data'=>"adminResBotQuotaPerm_" . $b['id']]],
            [['text'=>"🗑 حذف",'callback_data'=>"adminResBotDelete_" . $b['id']]],
            [['text'=>$buttonValues['back_button'],'callback_data'=>"adminResBotsList_0"]],
        ]];
        smartSendOrEdit($message_id,$txt,$keys,"HTML");
    }
}

if(!$isChildBot && preg_match('/^adminResHook_(\d+)$/D',$data,$m) && (int)$from_id===(int)$admin && (int)$chat_id===(int)$from_id){
    answerQuery();$rid=(int)$m[1];$row=getResellerBotRowById($rid);
    if(!$row||!empty($row['is_deleted'])||(int)$row['status']!==1){sendMessage('ربات فعال یافت نشد.');exit;}
    try{$result=deltaResellerWebhookSetup($rid);}catch(Throwable $e){$result=['ok'=>false];}
    sendMessage(deltaResellerWebhookMessage($result),['inline_keyboard'=>[[['text'=>'🔙 بازگشت','callback_data'=>'adminResBot_'.$rid]]]],null);
    exit;
}

if(preg_match('/^adminResBotQuotaPerm_(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $rid=(int)$m[1];
    $row=getResellerBotRowById($rid);
    if(!$row){ alert('❌ ربات پیدا نشد', true); exit; }
    $new = ((int)($row['quota_owner_allowed'] ?? 0) === 1) ? 0 : 1;
    setResellerBotOwnerQuotaAllowed($rid, $new);
    alert($new ? '✅ مالک این ربات هم می‌تواند محدودیت را تغییر دهد.' : '✅ از این به بعد فقط مدیر ربات اصلی می‌تواند محدودیت را تغییر دهد.');
    $data='adminResBot_' . $rid;
}

if(preg_match('/^adminResBotQuota_(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $rid=(int)$m[1];
    $admKeys=['inline_keyboard'=>[[['text'=>'➕ افزایش محدودیت','callback_data'=>'adminResBotQuotaInc_' . $rid],['text'=>'➖ کاهش محدودیت','callback_data'=>'adminResBotQuotaDec_' . $rid]],[[ 'text'=>'♻️ صفر کردن محدودیت','callback_data'=>'adminResBotQuotaZero_' . $rid],[ 'text'=>'🧮 صفر کردن مصرف','callback_data'=>'adminResBotQuotaResetUsed_' . $rid]],[[ 'text'=>'🔓 حالت عادی','callback_data'=>'adminResBotQuotaNormal_' . $rid]],[[ 'text'=>'🔙 بازگشت','callback_data'=>'adminResBot_' . $rid]]]];
    smartSendOrEdit($message_id, "⚙️ مدیریت محدودیت ربات

" . buildResellerBotQuotaText($rid), $admKeys, 'HTML');
}
if(preg_match('/^adminResBotQuota(Inc|Dec)_(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage(($m[1]=='Inc'?"➕":"➖") . " مقدار را به گیگ بفرستید", $cancelKey);
    setUser('adminResBotQuota' . $m[1] . '_' . (int)$m[2], 'step');
}
if(preg_match('/^adminResBotQuotaZero_(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $rid=(int)$m[1];
    setResellerBotQuotaLimit($rid, 0, true);
    alert('محدودیت صفر شد');
    $data='adminResBot_' . $rid;
}
if(preg_match('/^adminResBotQuotaNormal_(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $rid=(int)$m[1];
    setResellerBotQuotaLimit($rid, null, true);
    alert('ربات نامحدود شد');
    $data='adminResBot_' . $rid;
}
if(preg_match('/^adminResBotQuotaResetUsed_(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $rid=(int)$m[1];
    resetResellerBotQuotaUsage($rid);
    alert('مصرف ربات صفر شد');
    $data='adminResBot_' . $rid;
}
if(preg_match('/^adminResBotQuota(Inc|Dec)_(\d+)$/', $userInfo['step'] ?? '', $m) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(!is_numeric($text) || (int)$text < 0){ sendMessage('فقط عدد 0 یا بیشتر بفرست'); exit; }
    $rid=(int)$m[2];
    $cur=getResellerBotQuotaLimit($rid); if($cur===null) $cur=0;
    $amount=(int)$text;
    $newValue = $m[1]==='Inc' ? ($cur + $amount) : max(0, $cur - $amount);
    if($cur === 0 && $newValue > 0) resetResellerBotQuotaUsage($rid);
    setResellerBotQuotaLimit($rid, $newValue, false);
    setUser();
    sendMessage('✅ انجام شد', $removeKeyboard);
    sendMessage("🤖 مشخصات ربات

" . buildResellerBotQuotaText($rid), json_encode(['inline_keyboard'=>[[['text'=>'🔙 بازگشت','callback_data'=>'adminResBot_' . $rid]]]],448), 'HTML');
    exit;
}

if(preg_match('/^adminResBotDelete_(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
    $rid=(int)$m[1];
    $res=$connection->query("SELECT * FROM reseller_bots WHERE id=$rid LIMIT 1");
    $b=$res?$res->fetch_assoc():null;
    if($b && !empty($b['bot_token'])) botWithToken($b['bot_token'],"setWebhook",['url'=>'']);
    $connection->query("UPDATE reseller_bots SET status=0 WHERE id=$rid");
    smartSendOrEdit($message_id,"✅ حذف شد.",['inline_keyboard'=>[[['text'=>$buttonValues['back_button'],'callback_data'=>"adminResBotsList_0"]]]]);
}

if(preg_match('/^adminResBotRenew_(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
    $rid=(int)$m[1];
    // choose plan days to extend
    $res=$connection->query("SELECT * FROM reseller_plans WHERE is_active=1 ORDER BY id ASC");
    $rows=[];
    if($res){
        while($p=$res->fetch_assoc()){
            $rows[]=[['text'=>$p['title']." (+{$p['days']} روز)",'callback_data'=>"adminResBotDoRenew_" . $rid . "_" . $p['id']]];
        }
    }
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>"adminResBot_" . $rid]];
    smartSendOrEdit($message_id,"پلن تمدید را انتخاب کنید:",['inline_keyboard'=>$rows]);
}

if(preg_match('/^adminResBotDoRenew_(\d+)_(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
    $rid=(int)$m[1]; $pid=(int)$m[2];
    $b=$connection->query("SELECT * FROM reseller_bots WHERE id=$rid LIMIT 1")->fetch_assoc();
    $p=$connection->query("SELECT * FROM reseller_plans WHERE id=$pid LIMIT 1")->fetch_assoc();
    if(!$b || !$p){
        smartSendOrEdit($message_id,"❌ پیدا نشد.",['inline_keyboard'=>[[['text'=>$buttonValues['back_button'],'callback_data'=>"adminResBotsList_0"]]]]);
    }else{
        $base=(int)$b['expires_at']; if($base<time()) $base=time();
        $newExp=$base + ((int)$p['days']*86400);
        $connection->query("UPDATE reseller_bots SET expires_at=$newExp WHERE id=$rid");
        smartSendOrEdit($message_id,"✅ تمدید شد.
انقضا: ".jdate('Y/m/d H:i',$newExp),['inline_keyboard'=>[[['text'=>$buttonValues['back_button'],'callback_data'=>"adminResBot_" . $rid]]]]);
    }
}

if(preg_match('/^adminResBotTransfer_(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $rid=(int)$m[1];
    setUser("adminResBotTransfer_" . $rid,"step");
    smartSendOrEdit($message_id,"آیدی عددی کاربر جدید را ارسال کنید:",['inline_keyboard'=>[[['text'=>$buttonValues['cancel'],'callback_data'=>"adminResBot_" . $rid]]]]);
}

if(!$isChildBot && $data=='adminResBotsCreate' && (int)$chat_id===(int)$from_id && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
    setUser("adminResBotsCreateUser","step");
    smartSendOrEdit($message_id,"آیدی عددی کاربر مالک را ارسال کنید:",['inline_keyboard'=>[[['text'=>$buttonValues['cancel'],'callback_data'=>"adminResellerBots"]]]]);
}

// ---------------- Reseller Bot Shop (main bot only) ----------------
if(!$isChildBot && $data == "resellerShop"){
    ensureResellerTables();
    // list active plans
    $plans = [];
    $res = $connection->query("SELECT * FROM `reseller_plans` WHERE `is_active`=1 ORDER BY `id` ASC");
    if($res){
        while($row = $res->fetch_assoc()){
            $plans[] = $row;
        }
    }
    if(count($plans) == 0){
        smartSendOrEdit($message_id, "❌ پلنی برای ربات نمایندگی تعریف نشده است.

از ادمین بخواهید از پنل مدیریت اضافه کند.", ['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']]]]);
    }else{
        $rows = [];
        foreach($plans as $p){
            $title = $p['title'] . " - " . number_format($p['price']) . " تومان";
            $rows[] = [['text'=>$title,'callback_data'=>"resPlan_" . $p['id']]];
        }
        $rows[] = [['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']];
        smartSendOrEdit($message_id, "🤖 ربات نمایندگی

یکی از پلن‌ها رو انتخاب کن:", ['inline_keyboard'=>$rows]);
    }
}

if(!$isChildBot && preg_match('/^resPlan_(\d+)/',$data,$m)){
    ensureResellerTables();
    $pid = (int)$m[1];
    $stmt = $connection->prepare("SELECT * FROM `reseller_plans` WHERE `id`=? AND `is_active`=1 LIMIT 1");
    $stmt->bind_param("i",$pid);
    $stmt->execute();
    $plan = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if(!$plan){
        smartSendOrEdit($message_id, "❌ پلن پیدا نشد.", ['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']]]]);
    }else{
        $about = "با سلام🩵
"
        ."شما درحال خرید ربات نمایندگی هستید ربات نمایندگی یهنی چی؟
"
        ."یعنی شما دقیقا رباتی مثل ربات ما خریداری میکنید جهت فروش vpn و اشتراک هاتون کپی ربات ما هست میتوانید روی این ربات پنل های خودتونو بزنید و پلن و لیست بزارید جهت فروش 
"
        ."توی ربات خودتون هیچ اسمی از ما برده نشده و مختص خودتان هست لطفا قبل خرید حتما ربات رو کامل بررسی کنید سپس روی دکمه زیر بزنید و مابقی مراحل خرید رو برید🙏🌸

"
        ."پلن انتخابی: " . $plan['title'] . "
"
        ."مدت: " . $plan['days'] . " روز
"
        ."هزینه: " . number_format($plan['price']) . " تومان";
        $keys = ['inline_keyboard'=>[
            [['text'=>"✅ موافقم و پرداخت",'callback_data'=>"resAgreePay_" . $plan['id']]],
            [['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']]
        ]];
        smartSendOrEdit($message_id, $about, $keys, "HTML");
    }
}

if(!$isChildBot && preg_match('/^resAgreePay_(\d+)/',$data,$m)){
    ensureResellerTables();
    $pid = (int)$m[1];
    $stmt = $connection->prepare("SELECT * FROM `reseller_plans` WHERE `id`=? AND `is_active`=1 LIMIT 1");
    $stmt->bind_param("i",$pid);
    $stmt->execute();
    $plan = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if(!$plan){
        smartSendOrEdit($message_id, "❌ پلن پیدا نشد.", ['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']]]]);
    }else{
        $need = (int)$plan['price'];
        $wallet = (int)($userInfo['wallet'] ?? 0);
        if($wallet < $need){
            smartSendOrEdit($message_id, "❌ موجودی کیف پول شما کافی نیست.

موجودی فعلی: ".number_format($wallet)." تومان
هزینه پلن: ".number_format($need)." تومان

ابتدا کیف پول را شارژ کنید.", ['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']]]]);
        }else{
            // deduct wallet
            $newWallet = $wallet - $need;
            $stmt = $connection->prepare("UPDATE `users` SET `wallet`=? WHERE `userid`=?");
            $stmt->bind_param("ii",$newWallet,$from_id);
            $stmt->execute();
            $stmt->close();

            $now = time();
            $expires = $now + ((int)$plan['days'] * 86400);

            // create pending reseller bot record (token/admin to be collected)
            $stmt = $connection->prepare("INSERT INTO `reseller_bots` (`owner_userid`,`bot_token`,`admin_userid`,`created_at`,`expires_at`,`status`) VALUES (?,?,?,?,?,1)");
            $emptyToken = '';
            $zero = 0;
            $stmt->bind_param("isiii",$from_id,$emptyToken,$zero,$now,$expires);
            $stmt->execute();
            $rid = $stmt->insert_id;
            $stmt->close();

            setUser("resellerAwaitToken_" . $rid, "step");
            smartSendOrEdit($message_id, "✅ پرداخت با موفقیت انجام شد.

حالا توکن ربات نمایندگی را ارسال کنید.

برای گرفتن توکن به @BotFather بروید، ربات جدید بسازید و API Token را اینجا بفرستید.", ['inline_keyboard'=>[[['text'=>$buttonValues['cancel'],'callback_data'=>'mainMenu']]]], 'HTML');
        }
    }
}

if(!$isChildBot && preg_match('/^myResellerBots$/',$data)){
    ensureResellerTables();
    // Show all bots (active + inactive) so user can فعال/غیرفعال کند
    $stmt = $connection->prepare("SELECT * FROM `reseller_bots` WHERE `owner_userid`=? AND `is_deleted`=0 ORDER BY `id` DESC LIMIT 50");
    $stmt->bind_param("i",$from_id);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    $rows = [];
    if($res && $res->num_rows>0){
        while($b = $res->fetch_assoc()){
            $uname = $b['bot_username'] ? '@'.$b['bot_username'] : 'بدون یوزرنیم';
            $st = ((int)$b['status'] === 1) ? '🟢' : '🔴';
            $rows[] = [['text'=> $st." ".$uname . " | #" . $b['id'], 'callback_data'=>"myResBot_" . $b['id']]];
        }
    }else{
        $rows[] = [['text'=>"هیچ رباتی ندارید",'callback_data'=>"noop"]];
    }
    $rows[] = [['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']];
    smartSendOrEdit($message_id, "🤖 ربات های من", ['inline_keyboard'=>$rows]);
}

if(!$isChildBot && preg_match('/^myResBot_(\d+)/',$data,$m)){
    ensureResellerTables();
    $rid = (int)$m[1];
    $stmt = $connection->prepare("SELECT * FROM `reseller_bots` WHERE `id`=? AND `owner_userid`=? AND `is_deleted`=0 LIMIT 1");
    $stmt->bind_param("ii",$rid,$from_id);
    $stmt->execute();
    $b = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if(!$b){
        smartSendOrEdit($message_id, "❌ ربات پیدا نشد.", ['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']]]]);
    }else{
        $uname = $b['bot_username'] ? '@'.$b['bot_username'] : '---';
        $exp = jdate('Y/m/d H:i', $b['expires_at']);
        $adminid = (int)$b['admin_userid'];
        $txt = "🤖 مشخصات ربات

"
            ."شناسه: #{$b['id']}
"
            ."یوزرنیم: {$uname}
"
            ."آیدی عددی ادمین: {$adminid}
"
            ."تاریخ انقضا: {$exp}

"
            . buildResellerBotQuotaText((int)$b['id']) . "
";
        $isActive = ((int)$b['status'] === 1);
        $toggleTxt = $isActive ? 'غیرفعال کردن 🔴' : 'فعال کردن 🟢';
        $toggleCb  = $isActive ? ("resDisable_".$b['id']) : ("resEnable_".$b['id']);
        $rows = [
            [['text'=>"🔄 بروزرسانی",'callback_data'=>"resUpdate_" . $b['id']]],
            [['text'=>"🔍 بررسی اتصال ربات",'callback_data'=>"resCheck_" . $b['id']]],
            [['text'=>$toggleTxt,'callback_data'=>$toggleCb]],
            [['text'=>"🔁 تمدید",'callback_data'=>"resRenew_" . $b['id']]],
            [['text'=>"🔄 انتقال مالکیت",'callback_data'=>"resTransfer_" . $b['id']]],
        ];
        if(resellerBotOwnerQuotaAllowed((int)$b['id'])){
            $rows[] = [['text'=>"➕➖ مدیریت محدودیت",'callback_data'=>"resQuotaManage_" . $b['id']]];
        }
        $rows[] = [['text'=>"🗑 حذف",'callback_data'=>"resDelete_" . $b['id']]];
        $rows[] = [['text'=>$buttonValues['back_to_main'],'callback_data'=>'myResellerBots']];
        $keys = ['inline_keyboard'=>$rows];
        smartSendOrEdit($message_id, $txt, $keys, "HTML");
    }
}

// Read-only diagnostics for the exact Telegram webhook registered on this child bot.
if(!$isChildBot && preg_match('/^resCheck_(\\d+)$/',$data,$m)){
    ensureResellerTables();
    $rid=(int)$m[1];
    $st=$connection->prepare("SELECT bot_token,db_name,status FROM reseller_bots WHERE id=? AND owner_userid=? AND is_deleted=0 LIMIT 1");
    $st->bind_param('ii',$rid,$from_id);$st->execute();
    $b=$st->get_result()->fetch_assoc();$st->close();
    if(!$b){alert('❌ ربات نمایندگی پیدا نشد',true);exit;}
    $resp=botWithToken((string)$b['bot_token'],'getWebhookInfo',[]);
    $info=(is_array($resp)&&!empty($resp['ok']))?($resp['result']??[]):[];
    $url=(string)($info['url']??'');
    $error=(string)($info['last_error_message']??'');
    $dbOk=!empty($b['db_name'])&&deltaResellerDbHealthy($b['db_name']);
    $status=(int)$b['status']===1?'فعال':'غیرفعال';
    $t="🔍 <b>بررسی اتصال نمایندگی</b>\n\n🤖 وضعیت: ".$status.
       "\n🔗 Webhook: ".($url!==''?'✅ ثبت‌شده':'❌ ثبت‌نشده').
       "\n🗃 دیتابیس: ".($dbOk?'✅ سالم':'❌ نیازمند بررسی').
       "\n📨 پیام‌های منتظر: ".(int)($info['pending_update_count']??0).
       ($url!==''?"\n🌐 آدرس: <code>".htmlspecialchars($url,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')."</code>":'').
       ($error!==''?"\n⚠️ خطای تلگرام: <code>".htmlspecialchars($error,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')."</code>":'');
    smartSendOrEdit($message_id,$t,
        ['inline_keyboard'=>[[['text'=>'🔄 ثبت مجدد اتصال','callback_data'=>'resUpdate_'.$rid]],
                             [['text'=>'🔙 بازگشت','callback_data'=>'myResBot_'.$rid]]]],'HTML');
    exit;
}

if(!$isChildBot && preg_match('/^resTransfer_(\d+)$/',$data,$m)){
    ensureResellerTables();
    $rid=(int)$m[1];
    $stmt = $connection->prepare("SELECT `id` FROM `reseller_bots` WHERE `id`=? AND `owner_userid`=? AND `is_deleted`=0 LIMIT 1");
    $stmt->bind_param("ii", $rid, $from_id);
    $stmt->execute(); $rr=$stmt->get_result(); $stmt->close();
    if(!$rr || $rr->num_rows<1){ alert('❌ ربات پیدا نشد', true); exit; }
    setUser('resTransfer_' . $rid, 'step');
    smartSendOrEdit($message_id, "🔄 انتقال مالکیت ربات #{$rid}\n\nآیدی عددی مالک جدید را ارسال کنید.\nبعد از انتقال، این ربات از لیست شما خارج می‌شود و در لیست مالک جدید نمایش داده می‌شود.", ['inline_keyboard'=>[[['text'=>$buttonValues['cancel'],'callback_data'=>'myResBot_' . $rid]]]]);
}

if(!$isChildBot && preg_match('/^resQuotaManage_(\d+)/',$data,$m)){
    ensureResellerTables();
    $rid = (int)$m[1];
    $stmt = $connection->prepare("SELECT * FROM `reseller_bots` WHERE `id`=? AND `owner_userid`=? AND `is_deleted`=0 LIMIT 1");
    $stmt->bind_param("ii",$rid,$from_id);
    $stmt->execute();
    $b = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$b){ alert('❌ ربات پیدا نشد', true); exit; }
    if(!resellerBotOwnerQuotaAllowed($rid)){ alert('❌ این دسترسی توسط مدیر ربات اصلی غیرفعال شده است.', true); exit; }
    smartSendOrEdit($message_id, "⚙️ مدیریت محدودیت ربات

" . buildResellerBotQuotaText($rid), getResellerBotQuotaManageKeys($rid, 'myResBot_' . $rid), 'HTML');
}
if(!$isChildBot && preg_match('/^resQuota(Inc|Dec)_(\d+)$/',$data,$m)){
    $rid=(int)$m[2];
    $stmt = $connection->prepare("SELECT `id` FROM `reseller_bots` WHERE `id`=? AND `owner_userid`=? AND `is_deleted`=0 LIMIT 1");
    $stmt->bind_param("ii",$rid,$from_id);
    $stmt->execute(); $rr=$stmt->get_result(); $stmt->close();
    if(!$rr || $rr->num_rows<1){ alert('❌ ربات پیدا نشد', true); exit; }
    if(!resellerBotOwnerQuotaAllowed($rid)){ alert('❌ این دسترسی توسط مدیر ربات اصلی غیرفعال شده است.', true); exit; }
    delMessage();
    sendMessage(($m[1]=='Inc'?"➕":"➖") . " مقدار را به گیگ بفرستید

برای مثال: 100", $cancelKey);
    setUser('resQuota' . $m[1] . '_' . $rid, 'step');
}
if(!$isChildBot && preg_match('/^resQuotaZero_(\d+)$/',$data,$m)){
    $rid=(int)$m[1];
    if(!resellerBotOwnerQuotaAllowed($rid)){ alert('❌ این دسترسی توسط مدیر ربات اصلی غیرفعال شده است.', true); exit; }
    setResellerBotQuotaLimit($rid, 0, true);
    alert('محدودیت صفر شد');
    smartSendOrEdit($message_id, "⚙️ مدیریت محدودیت ربات

" . buildResellerBotQuotaText($rid), getResellerBotQuotaManageKeys($rid, 'myResBot_' . $rid), 'HTML');
}
if(!$isChildBot && preg_match('/^resQuotaNormal_(\d+)$/',$data,$m)){
    $rid=(int)$m[1];
    if(!resellerBotOwnerQuotaAllowed($rid)){ alert('❌ این دسترسی توسط مدیر ربات اصلی غیرفعال شده است.', true); exit; }
    setResellerBotQuotaLimit($rid, null, true);
    alert('ربات نامحدود شد');
    smartSendOrEdit($message_id, "⚙️ مدیریت محدودیت ربات

" . buildResellerBotQuotaText($rid), getResellerBotQuotaManageKeys($rid, 'myResBot_' . $rid), 'HTML');
}
if(!$isChildBot && preg_match('/^resQuotaResetUsed_(\d+)$/',$data,$m)){
    $rid=(int)$m[1];
    if(!resellerBotOwnerQuotaAllowed($rid)){ alert('❌ این دسترسی توسط مدیر ربات اصلی غیرفعال شده است.', true); exit; }
    resetResellerBotQuotaUsage($rid);
    alert('مصرف ربات صفر شد');
    smartSendOrEdit($message_id, "⚙️ مدیریت محدودیت ربات

" . buildResellerBotQuotaText($rid), getResellerBotQuotaManageKeys($rid, 'myResBot_' . $rid), 'HTML');
}
if(!$isChildBot && preg_match('/^resQuota(Inc|Dec)_(\d+)$/', $userInfo['step'] ?? '', $m) && $text != $buttonValues['cancel']){
    if(!is_numeric($text) || (int)$text < 0){
        sendMessage('فقط عدد 0 یا بیشتر بفرست');
        exit;
    }
    $mode = $m[1];
    $rid = (int)$m[2];
    $amount = (int)$text;
    $current = getResellerBotQuotaLimit($rid);
    if($current === null) $current = 0;
    $newValue = $mode === 'Inc' ? ($current + $amount) : max(0, $current - $amount);
    if($current === 0 && $newValue > 0){
        resetResellerBotQuotaUsage($rid);
    }
    setResellerBotQuotaLimit($rid, $newValue, false);
    setUser();
    sendMessage('✅ انجام شد', $removeKeyboard);
    sendMessage("⚙️ مدیریت محدودیت ربات

" . buildResellerBotQuotaText($rid), getResellerBotQuotaManageKeys($rid, 'myResBot_' . $rid), 'HTML');
}

// Enable/disable reseller bot (owner)
if(!$isChildBot && preg_match('/^resDisable_(\d+)/',$data,$m)){
    ensureResellerTables();
    $rid = (int)$m[1];
    $stmt = $connection->prepare("SELECT * FROM `reseller_bots` WHERE `id`=? AND `owner_userid`=? AND `is_deleted`=0 LIMIT 1");
    $stmt->bind_param("ii",$rid,$from_id);
    $stmt->execute();
    $b = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$b){
        alert('❌ ربات پیدا نشد', true);
        exit;
    }
    if(!empty($b['bot_token'])){
        @botWithToken($b['bot_token'], 'setWebhook', ['url'=>'']);
    }
    $connection->query("UPDATE `reseller_bots` SET `status`=0 WHERE `id`={$rid} LIMIT 1");
    alert('✅ ربات غیرفعال شد');
    $data = 'myResBot_'.$rid;
}

if(!$isChildBot && preg_match('/^resEnable_(\d+)/',$data,$m)){
    ensureResellerTables();
    $rid = (int)$m[1];
    $stmt = $connection->prepare("SELECT * FROM `reseller_bots` WHERE `id`=? AND `owner_userid`=? AND `is_deleted`=0 LIMIT 1");
    $stmt->bind_param("ii",$rid,$from_id);
    $stmt->execute();
    $b = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$b){
        alert('❌ ربات پیدا نشد', true);
        exit;
    }
    $exp = (int)($b['expires_at'] ?? 0);
    if($exp > 0 && time() > $exp){
        alert('⛔️ ربات منقضی شده است. ابتدا تمدید کنید.', true);
        exit;
    }
    answerQuery();
    try{$result=deltaResellerWebhookSetup($rid);}catch(Throwable $e){$result=['ok'=>false];}
    if(!empty($result['ok']))$connection->query("UPDATE reseller_bots SET status=1 WHERE id={$rid} LIMIT 1");
    sendMessage(deltaResellerWebhookMessage($result),['inline_keyboard'=>[[['text'=>'🔙 مدیریت ربات','callback_data'=>'myResBot_'.$rid]]]],null);
    exit;
}

// Update reseller bot (simulate progress + refresh webhook)
if(!$isChildBot && preg_match('/^resUpdate_(\d+)/',$data,$m)){
    ensureResellerTables();
    $rid = (int)$m[1];
    $stmt = $connection->prepare("SELECT * FROM `reseller_bots` WHERE `id`=? AND `owner_userid`=? AND `is_deleted`=0 LIMIT 1");
    $stmt->bind_param("ii",$rid,$from_id);
    $stmt->execute();
    $b = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$b){
        alert('❌ ربات پیدا نشد', true);
        exit;
    }

    answerQuery();
    if((int)$b['status']!==1){sendMessage('ابتدا ربات را فعال کنید.');exit;}
    try{$result=deltaResellerWebhookSetup($rid);}catch(Throwable $e){$result=['ok'=>false];}
    smartSendOrEdit($message_id,deltaResellerWebhookMessage($result),['inline_keyboard'=>[[['text'=>'🔍 بررسی اتصال','callback_data'=>'resCheck_'.$rid]],[['text'=>'🔙 بازگشت','callback_data'=>'myResBot_'.$rid]]]],null);
    exit;
}

if(!$isChildBot && preg_match('/^resDelete_(\d+)/',$data,$m)){
    ensureResellerTables();
    $rid = (int)$m[1];
    $stmt = $connection->prepare("SELECT * FROM `reseller_bots` WHERE `id`=? AND `owner_userid`=? AND `is_deleted`=0 LIMIT 1");
    $stmt->bind_param("ii",$rid,$from_id);
    $stmt->execute();
    $b = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$b){
        smartSendOrEdit($message_id, "❌ ربات پیدا نشد.", ['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']]]]);
    }else{
        // disable webhook and mark inactive
        if(!empty($b['bot_token'])){
            botWithToken($b['bot_token'], "setWebhook", ['url'=>'']);
        }
        $stmt = $connection->prepare("UPDATE `reseller_bots` SET `status`=0, `is_deleted`=1, `deleted_at`=? WHERE `id`=?");
        $now = time();
        $stmt->bind_param("ii",$now,$rid);
        $stmt->execute();
        $stmt->close();
        smartSendOrEdit($message_id, "✅ ربات حذف شد.", ['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>'myResellerBots']]]]);
    }
}

if(!$isChildBot && preg_match('/^resRenew_(\d+)/',$data,$m)){
    ensureResellerTables();
    $rid = (int)$m[1];
    // show plan list for renew (same as shop)
    $res = $connection->query("SELECT * FROM `reseller_plans` WHERE `is_active`=1 ORDER BY `id` ASC");
    $rows = [];
    if($res){
        while($p = $res->fetch_assoc()){
            $rows[] = [['text'=>$p['title']." - ".number_format($p['price'])." تومان",'callback_data'=>"resDoRenew_" . $rid . "_" . $p['id']]];
        }
    }
    $rows[] = [['text'=>$buttonValues['back_to_main'],'callback_data'=>"myResBot_" . $rid]];
    smartSendOrEdit($message_id, "پلن تمدید را انتخاب کنید:", ['inline_keyboard'=>$rows]);
}

if(!$isChildBot && preg_match('/^resDoRenew_(\d+)_(\d+)/',$data,$m)){
    ensureResellerTables();
    $rid = (int)$m[1];
    $pid = (int)$m[2];

    $stmt = $connection->prepare("SELECT * FROM `reseller_bots` WHERE `id`=? AND `owner_userid`=? AND `status`=1 LIMIT 1");
    $stmt->bind_param("ii",$rid,$from_id);
    $stmt->execute();
    $b = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $stmt = $connection->prepare("SELECT * FROM `reseller_plans` WHERE `id`=? AND `is_active`=1 LIMIT 1");
    $stmt->bind_param("i",$pid);
    $stmt->execute();
    $plan = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if(!$b || !$plan){
        smartSendOrEdit($message_id, "❌ اطلاعات پیدا نشد.", ['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']]]]);
    }else{
        $need = (int)$plan['price'];
        $wallet = (int)($userInfo['wallet'] ?? 0);
        if($wallet < $need){
            smartSendOrEdit($message_id, "❌ موجودی کافی نیست.
موجودی: ".number_format($wallet)." تومان
هزینه: ".number_format($need)." تومان", ['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"myResBot_" . $rid]]]]);
        }else{
            $newWallet = $wallet - $need;
            $stmt = $connection->prepare("UPDATE `users` SET `wallet`=? WHERE `userid`=?");
            $stmt->bind_param("ii",$newWallet,$from_id);
            $stmt->execute();
            $stmt->close();

            $add = (int)$plan['days'] * 86400;
            $base = (int)$b['expires_at'];
            if($base < time()) $base = time();
            $newExp = $base + $add;

            $stmt = $connection->prepare("UPDATE `reseller_bots` SET `expires_at`=? WHERE `id`=?");
            $stmt->bind_param("ii",$newExp,$rid);
            $stmt->execute();
            $stmt->close();

            smartSendOrEdit($message_id, "✅ تمدید انجام شد.
تاریخ انقضا: ".jdate('Y/m/d H:i',$newExp), ['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"myResBot_" . $rid]]]]);
        }
    }
}

if(preg_match('/^sendMessageToUser(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    smartSendOrEdit($message_id,'🔘|لطفا پیامت رو بفرست');
    setUser($data);
}
if(preg_match('/^sendMessageToUser(\d+)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    sendMessage($text,null,null,$match[1]);
    sendMessage("پیامت به کاربر ارسال شد",$removeKeyboard);
    sendMessage($mainValues['reached_main_menu'],getAdminKeys());
    setUser();
}

// ======================= Special offers / limited sales =======================
if($data==='adminSpecialOffers' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureSpecialOffersSchema();
    specialOfferSyncCompletedSales();
    $rows=[]; $now=time();
    $res=$connection->query("SELECT o.*,sp.`title` AS plan_title FROM `special_offers` o LEFT JOIN `server_plans` sp ON sp.`id`=o.`plan_id` ORDER BY o.`id` DESC LIMIT 20");
    if($res){
        while($offer=$res->fetch_assoc()){
            $remaining=max(0,(int)$offer['stock_total']-(int)$offer['stock_sold']);
            if(!(int)$offer['active']) $state='⛔️';
            elseif((int)$offer['starts_at']>$now) $state='🕓';
            elseif((int)$offer['ends_at']<=$now) $state='⌛️';
            elseif($remaining<=0) $state='🛑';
            else $state='✅';
            $label=$state.' #'.(int)$offer['id'].' '.$offer['title'].' | '.$remaining.' عدد';
            $rows[]=[['text'=>$label,'callback_data'=>'adminOfferView'.(int)$offer['id']]];
        }
    }
    if(!$rows) $rows[]=[['text'=>'هنوز پیشنهادی ساخته نشده','callback_data'=>'deltach']];
    $rows[]=[['text'=>'➕ ساخت پیشنهاد جدید','callback_data'=>'adminOfferChoosePlan_0']];
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>'managePanel']];
    smartSendOrEdit($message_id,"🔥 مدیریت پیشنهادهای زمان‌دار و فروش محدود\n\n✅ فعال | 🕓 در انتظار شروع | ⌛️ پایان‌یافته | 🛑 اتمام موجودی | ⛔️ متوقف",json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE));
    exit();
}

if(preg_match('/^adminOfferChoosePlan_(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $page=max(0,(int)$m[1]); $per=12; $offset=$page*$per;
    $stmt=$connection->prepare("SELECT sp.`id`,sp.`title`,sp.`volume`,sp.`days`,si.`title` AS server_title FROM `server_plans` sp LEFT JOIN `server_info` si ON si.`id`=sp.`server_id` WHERE sp.`active`=1 ORDER BY sp.`id` DESC LIMIT ? OFFSET ?");
    $fetch=$per+1; $stmt->bind_param('ii',$fetch,$offset); $stmt->execute(); $res=$stmt->get_result(); $stmt->close();
    $items=[]; while($p=$res->fetch_assoc()) $items[]=$p;
    $hasNext=count($items)>$per; if($hasNext) array_pop($items);
    $rows=[];
    foreach($items as $p){
        $label='#'.(int)$p['id'].' '.$p['title'].' | '.$p['volume'].'GB / '.$p['days'].' روز';
        if(!empty($p['server_title'])) $label.=' | '.$p['server_title'];
        $rows[]=[['text'=>$label,'callback_data'=>'adminOfferPlan'.(int)$p['id']]];
    }
    $nav=[]; if($page>0) $nav[]=['text'=>'⬅️ قبلی','callback_data'=>'adminOfferChoosePlan_'.($page-1)];
    if($hasNext) $nav[]=['text'=>'بعدی ➡️','callback_data'=>'adminOfferChoosePlan_'.($page+1)];
    if($nav) $rows[]=$nav;
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>'adminSpecialOffers']];
    smartSendOrEdit($message_id,'پلنی که می‌خواهید به پیشنهاد ویژه تبدیل شود را انتخاب کنید:',json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE));
    exit();
}

if(preg_match('/^adminOfferPlan(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $planId=(int)$m[1];
    $stmt=$connection->prepare("SELECT `id` FROM `server_plans` WHERE `id`=? AND `active`=1 LIMIT 1");
    $stmt->bind_param('i',$planId); $stmt->execute(); $ok=$stmt->get_result()->num_rows>0; $stmt->close();
    if(!$ok){ alert('پلن فعال پیدا نشد'); exit(); }
    setUser(json_encode(['plan_id'=>$planId],JSON_UNESCAPED_UNICODE),'temp');
    setUser('adminOfferTitle_'.$planId);
    sendMessage("عنوان پیشنهاد را بفرستید.\nمثال: 50GB / 60 روزه",$cancelKey);
    exit();
}

if(preg_match('/^adminOfferTitle_(\d+)$/',$userInfo['step'] ?? '',$m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $title=trim((string)$text);
    $titleLength=function_exists('mb_strlen')?mb_strlen($title,'UTF-8'):strlen($title);
    if($title==='' || $titleLength>190){ sendMessage('عنوان باید بین ۱ تا ۱۹۰ کاراکتر باشد.'); exit(); }
    $draft=json_decode((string)($userInfo['temp'] ?? ''),true) ?: ['plan_id'=>(int)$m[1]];
    $draft['title']=$title; setUser(json_encode($draft,JSON_UNESCAPED_UNICODE),'temp');
    setUser('adminOfferDiscount_'.(int)$m[1]);
    sendMessage('درصد تخفیف را فقط به‌صورت عدد ۱ تا ۹۹ بفرستید. مثال: 20',$cancelKey);
    exit();
}

if(preg_match('/^adminOfferDiscount_(\d+)$/',$userInfo['step'] ?? '',$m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $percent=(int)str_replace(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'],['0','1','2','3','4','5','6','7','8','9'],trim((string)$text));
    if(!preg_match('/^\d+$/u',str_replace(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'],['0','1','2','3','4','5','6','7','8','9'],trim((string)$text))) || $percent<1 || $percent>99){ sendMessage('درصد نامعتبر است؛ عددی بین ۱ تا ۹۹ بفرستید.'); exit(); }
    $draft=json_decode((string)($userInfo['temp'] ?? ''),true) ?: []; $draft['discount_percent']=$percent;
    setUser(json_encode($draft,JSON_UNESCAPED_UNICODE),'temp'); setUser('adminOfferStart_'.(int)$m[1]);
    sendMessage("زمان شروع را بفرستید.\n\nفرمت شمسی: <code>1405/05/28 18:00</code>\nیا میلادی: <code>2026-08-19 18:00</code>\nبرای شروع فوری بنویسید: <code>الان</code>\n\nمنطقه زمانی: تهران",$cancelKey,'HTML');
    exit();
}

if(preg_match('/^adminOfferStart_(\d+)$/',$userInfo['step'] ?? '',$m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $startsAt=specialOfferParseDate($text);
    if($startsAt===false){ sendMessage('فرمت زمان درست نیست. نمونه: 1405/05/28 18:00 یا «الان»'); exit(); }
    $draft=json_decode((string)($userInfo['temp'] ?? ''),true) ?: []; $draft['starts_at']=$startsAt;
    setUser(json_encode($draft,JSON_UNESCAPED_UNICODE),'temp'); setUser('adminOfferEnd_'.(int)$m[1]);
    sendMessage("زمان پایان را بفرستید.\nنمونه: <code>1405/05/28 23:59</code>\nمنطقه زمانی: تهران",$cancelKey,'HTML');
    exit();
}

if(preg_match('/^adminOfferEnd_(\d+)$/',$userInfo['step'] ?? '',$m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $endsAt=specialOfferParseDate($text); $draft=json_decode((string)($userInfo['temp'] ?? ''),true) ?: [];
    if($endsAt===false || $endsAt<=(int)($draft['starts_at'] ?? 0)){ sendMessage('زمان پایان باید معتبر و بعد از زمان شروع باشد.'); exit(); }
    $draft['ends_at']=$endsAt; setUser(json_encode($draft,JSON_UNESCAPED_UNICODE),'temp'); setUser('adminOfferStock_'.(int)$m[1]);
    sendMessage('تعداد قابل فروش را فقط به‌صورت عدد بفرستید. مثال: 50',$cancelKey);
    exit();
}

if(preg_match('/^adminOfferStock_(\d+)$/',$userInfo['step'] ?? '',$m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $normalized=str_replace(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'],['0','1','2','3','4','5','6','7','8','9'],trim((string)$text));
    $stock=(int)$normalized;
    if(!preg_match('/^\d+$/',$normalized) || $stock<1 || $stock>1000000){ sendMessage('تعداد باید عددی بین ۱ تا ۱٬۰۰۰٬۰۰۰ باشد.'); exit(); }
    $draft=json_decode((string)($userInfo['temp'] ?? ''),true) ?: [];
    $draft['stock_total']=$stock;
    setUser(json_encode($draft,JSON_UNESCAPED_UNICODE),'temp');
    setUser('adminOfferUserLimit_'.(int)$m[1]);
    sendMessage("هر کاربر حداکثر چند بار بتواند این پیشنهاد را بخرد؟\n\nفقط عدد بفرستید. مثال: <code>2</code> یعنی هر کاربر حداکثر ۲ خرید موفق.",$cancelKey,'HTML');
    exit();
}

if(preg_match('/^adminOfferUserLimit_(\d+)$/',$userInfo['step'] ?? '',$m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $normalized=str_replace(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'],['0','1','2','3','4','5','6','7','8','9'],trim((string)$text));
    $perUserLimit=(int)$normalized;
    if(!preg_match('/^\d+$/',$normalized) || $perUserLimit<1 || $perUserLimit>1000000){ sendMessage('سقف خرید هر کاربر باید عددی بین ۱ تا ۱٬۰۰۰٬۰۰۰ باشد.'); exit(); }
    $draft=json_decode((string)($userInfo['temp'] ?? ''),true) ?: [];
    $required=['plan_id','title','discount_percent','starts_at','ends_at','stock_total']; foreach($required as $key){ if(!isset($draft[$key])){ sendMessage('اطلاعات ساخت ناقص شد؛ دوباره تلاش کنید.'); setUser(); exit(); } }
    if($perUserLimit>(int)$draft['stock_total']){ sendMessage('سقف خرید هر کاربر نمی‌تواند بیشتر از تعداد کل قابل فروش باشد.'); exit(); }
    $stmt=$connection->prepare("INSERT INTO `special_offers` (`plan_id`,`title`,`discount_percent`,`starts_at`,`ends_at`,`stock_total`,`stock_sold`,`per_user_limit`,`active`,`created_by`,`created_at`) VALUES (?,?,?,?,?,?,0,?,1,?,?)");
    $planId=(int)$draft['plan_id']; $title=(string)$draft['title']; $percent=(int)$draft['discount_percent']; $starts=(int)$draft['starts_at']; $ends=(int)$draft['ends_at']; $stock=(int)$draft['stock_total']; $created=time();
    $stmt->bind_param('isiiiiiii',$planId,$title,$percent,$starts,$ends,$stock,$perUserLimit,$from_id,$created); $stmt->execute(); $offerId=$stmt->insert_id; $stmt->close();
    specialOfferScheduleStartWakeup(['id'=>$offerId,'starts_at'=>$starts]);
    setUser(); setUser('','temp');
    sendMessage("✅ پیشنهاد #{$offerId} ساخته شد.\n\nشروع: ".specialOfferFormatDate($starts)."\nپایان: ".specialOfferFormatDate($ends)."\nموجودی: {$stock}\nسقف هر کاربر: {$perUserLimit} بار\nتخفیف: {$percent}٪",json_encode(['inline_keyboard'=>[[['text'=>'مشاهده پیشنهاد','callback_data'=>'adminOfferView'.$offerId]],[['text'=>$buttonValues['back_button'],'callback_data'=>'adminSpecialOffers']]]],JSON_UNESCAPED_UNICODE));
    exit();
}

if(preg_match('/^adminOfferView(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $offerId=(int)$m[1]; $stmt=$connection->prepare("SELECT o.*,sp.`title` AS plan_title,sp.`volume`,sp.`days`,sp.`price` FROM `special_offers` o LEFT JOIN `server_plans` sp ON sp.`id`=o.`plan_id` WHERE o.`id`=? LIMIT 1");
    $stmt->bind_param('i',$offerId); $stmt->execute(); $offer=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$offer){ alert('پیشنهاد پیدا نشد'); exit(); }
    $remaining=max(0,(int)$offer['stock_total']-(int)$offer['stock_sold']);
    $reserved=specialOfferReservedQuantity($offerId); $available=max(0,$remaining-$reserved);
    $progress=specialOfferProgressBar((int)$offer['stock_sold'],(int)$offer['stock_total']);
    $perUserLimit=(int)($offer['per_user_limit'] ?? 0); $perUserLabel=$perUserLimit>0 ? ($perUserLimit.' بار') : 'نامحدود (پیشنهاد قدیمی)';
    $txt="🔥 پیشنهاد #{$offerId}\n\nعنوان: {$offer['title']}\nپلن: {$offer['plan_title']}\nحجم/زمان: {$offer['volume']}GB / {$offer['days']} روز\nقیمت اصلی: ".number_format((int)$offer['price'])." تومان\nتخفیف: ".(int)$offer['discount_percent']."٪\nسقف خرید هر کاربر: {$perUserLabel}\nشروع: ".specialOfferFormatDate($offer['starts_at'])."\nپایان: ".specialOfferFormatDate($offer['ends_at'])."\n\n📊 {$progress}\nفروخته‌شده: ".(int)$offer['stock_sold']."\nدر حال رزرو: {$reserved}\nآماده خرید: {$available}";
    $toggle=(int)$offer['active'] ? ['text'=>'⛔️ توقف پیشنهاد','callback_data'=>'adminOfferToggle'.$offerId] : ['text'=>'✅ فعال‌کردن پیشنهاد','callback_data'=>'adminOfferToggle'.$offerId];
    $keys=['inline_keyboard'=>[[$toggle],[['text'=>'🗑 حذف','callback_data'=>'adminOfferDeleteAsk'.$offerId]],[['text'=>$buttonValues['back_button'],'callback_data'=>'adminSpecialOffers']]]];
    smartSendOrEdit($message_id,$txt,json_encode($keys,JSON_UNESCAPED_UNICODE)); exit();
}

if(preg_match('/^adminOfferToggle(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $offerId=(int)$m[1]; $stmt=$connection->prepare("UPDATE `special_offers` SET `active`=IF(`active`=1,0,1) WHERE `id`=?"); $stmt->bind_param('i',$offerId); $stmt->execute(); $stmt->close();
    smartSendOrEdit($message_id,'✅ وضعیت پیشنهاد تغییر کرد.',json_encode(['inline_keyboard'=>[[['text'=>'مشاهده پیشنهاد','callback_data'=>'adminOfferView'.$offerId]],[['text'=>$buttonValues['back_button'],'callback_data'=>'adminSpecialOffers']]]],JSON_UNESCAPED_UNICODE));
    exit();
}
if(preg_match('/^adminOfferDeleteAsk(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $offerId=(int)$m[1];
    smartSendOrEdit($message_id,'از حذف این پیشنهاد مطمئن هستید؟ آمار فروش آن نیز حذف می‌شود.',json_encode(['inline_keyboard'=>[[['text'=>'بله، حذف شود','callback_data'=>'adminOfferDeleteYes'.$offerId]],[['text'=>'خیر','callback_data'=>'adminOfferView'.$offerId]]]],JSON_UNESCAPED_UNICODE)); exit();
}
if(preg_match('/^adminOfferDeleteYes(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $offerId=(int)$m[1]; $connection->begin_transaction();
    try{
        $stmt=$connection->prepare("DELETE FROM `special_offer_notifications` WHERE `offer_id`=?"); $stmt->bind_param('i',$offerId); $stmt->execute(); $stmt->close();
        $stmt=$connection->prepare("DELETE FROM `special_offer_sales` WHERE `offer_id`=?"); $stmt->bind_param('i',$offerId); $stmt->execute(); $stmt->close();
        $stmt=$connection->prepare("DELETE FROM `special_offers` WHERE `id`=?"); $stmt->bind_param('i',$offerId); $stmt->execute(); $stmt->close();
        $connection->commit(); smartSendOrEdit($message_id,'✅ پیشنهاد حذف شد.',json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_button'],'callback_data'=>'adminSpecialOffers']]]],JSON_UNESCAPED_UNICODE));
    }catch(Throwable $e){ $connection->rollback(); alert('حذف پیشنهاد انجام نشد'); }
    exit();
}

if(preg_match('/^specialOfferNotify(\d+)$/',$data,$m)){
    $offer=getVisibleSpecialOffer((int)$m[1]);
    if(!$offer || (int)$offer['starts_at']<=time()){ alert('این پیشنهاد شروع شده یا دیگر قابل اطلاع‌رسانی نیست.',true); exit(); }
    $offerId=(int)$offer['id']; $created=time();
    $stmt=$connection->prepare("INSERT INTO `special_offer_notifications` (`offer_id`,`user_id`,`created_at`,`notified_at`) VALUES (?,?,?,0) ON DUPLICATE KEY UPDATE `created_at`=VALUES(`created_at`),`notified_at`=0");
    $stmt->bind_param('iii',$offerId,$from_id,$created); $stmt->execute(); $stmt->close();
    specialOfferScheduleStartWakeup($offer);
    editKeys(getMainKeys(),$message_id,$chat_id);
    alert('🔔 موقع شروع پیشنهاد بهت خبر می‌دم.');
    exit();
}

if(preg_match('/^specialOfferUnnotify(\d+)$/',$data,$m)){
    $offerId=(int)$m[1];
    $stmt=$connection->prepare("DELETE FROM `special_offer_notifications` WHERE `offer_id`=? AND `user_id`=?");
    $stmt->bind_param('ii',$offerId,$from_id); $stmt->execute(); $stmt->close();
    editKeys(getMainKeys(),$message_id,$chat_id);
    alert('اعلان شروع این پیشنهاد خاموش شد.');
    exit();
}

if(preg_match('/^specialOfferInvoice(.+)$/',$data,$m)){
    $invoice=specialOfferGetInvoiceByHash((string)$m[1],$from_id);
    if(!$invoice || !specialOfferReservationIsValid($invoice,true)){
        if($invoice){
            $expiryStmt=$connection->prepare("UPDATE `pays` SET `special_offer_expiry_notified`=1 WHERE `hash_id`=?");
            $expiryHash=(string)$invoice['hash_id'];
            $expiryStmt->bind_param('s',$expiryHash); $expiryStmt->execute(); $expiryStmt->close();
        }
        alert("⌛️ ۵ دقیقه شما تمام شد و خرید شما لغو شد.\n\nاز صفحه پیشنهاد امروز دوباره فاکتور بسازید.",true);
        exit();
    }
    specialOfferScheduleInvoiceExpiry($invoice);
    smartSendOrEdit(
        $message_id,
        specialOfferBuildInvoiceMessage($invoice,(int)($userInfo['wallet'] ?? 0)),
        specialOfferInvoiceKeyboard((string)$invoice['hash_id']),
        'HTML'
    );
    exit();
}

if($data==='specialOfferToday'){
    specialOfferSyncCompletedSales(); $offer=getVisibleSpecialOffer();
    if(!$offer){ alert('این پیشنهاد به پایان رسیده یا موجودی آن تمام شده است.',true); exit(); }

    // Before launch keep the offer a complete surprise. Refresh only the
    // existing main-menu keyboard so neither title, plan nor discount leaks.
    if((int)$offer['starts_at']>time()){
        editKeys(getMainKeys(),$message_id,$chat_id);
        bot('answerCallbackQuery',['callback_query_id'=>$callbackId]);
        exit();
    }

    // Re-check all live-sale constraints at the exact point the buy button is
    // rendered, in case the offer expired or sold out during this request.
    $offer=getActiveSpecialOffer((int)$offer['id']);
    if(!$offer){ alert('این پیشنهاد به پایان رسیده یا موجودی آن تمام شده است.',true); exit(); }
    $existingInvoice=specialOfferFindPendingInvoice((int)$offer['id'],$from_id);
    if($existingInvoice){
        $existingTimer=specialOfferInvoiceTimerText($existingInvoice);
        alert("شما قبلاً یک فاکتور ساخته‌اید.\n⏳ زمان باقی‌مانده: {$existingTimer}\nتا پایان این زمان نمی‌توانید فاکتور جدید بسازید.",true);
        specialOfferScheduleInvoiceExpiry($existingInvoice);
        smartSendOrEdit(
            $message_id,
            specialOfferBuildInvoiceMessage($existingInvoice,(int)($userInfo['wallet'] ?? 0)),
            specialOfferInvoiceKeyboard((string)$existingInvoice['hash_id']),
            'HTML'
        );
        exit();
    }
    $userAllowance=specialOfferUserLimitInfo($offer,$from_id);
    $finalPrice=specialOfferApplyDiscount((int)$offer['plan_price'],$offer);
    $limitLabel=$userAllowance['limit']>0 ? ((int)$userAllowance['limit'].' بار') : 'نامحدود';
    $remainingLabel=$userAllowance['limit']>0 ? ((int)$userAllowance['remaining'].' بار') : 'نامحدود';
    $safeTitle=htmlspecialchars((string)$offer['title'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $starSeparator='-*-*-*-*-*-*-*-*-*-*-*-*-*-*-*-*-*-*-*-*-*-*-*-';
    $arrowSeparator=str_repeat('-&gt;',20);
    $txt="🔥  {$safeTitle}\n\n"
        ."📦 {$offer['plan_volume']}GB / {$offer['plan_days']} روزه\n"
        ."💰 قیمت اصلی: ".number_format((int)$offer['plan_price'])." تومان\n"
        ."🎁 قیمت ویژه: ".number_format($finalPrice)." تومان\n"
        ."🏷 تخفیف: ".(int)$offer['discount_percent']."٪\n\n"
        ."{$starSeparator}\n\n"
        ."👤 سقف خرید هر کاربر: {$limitLabel}\n"
        ."🎟 سهمیه باقی‌مانده شما: {$remainingLabel}\n\n"
        ."{$starSeparator}\n\n"
        ."🔥 تعداد باقی‌مانده: ".(int)$offer['available_remaining']." عدد\n\n"
        ."{$arrowSeparator}\n"
        ."⏱️ زمان باقی‌مانده: ".specialOfferCountdownText($offer['ends_at'])."\n"
        ."🕛 پایان: ".specialOfferFormatDate($offer['ends_at']);
    if(!$userAllowance['can_buy']) $txt.="\n\n✅ سهمیه خرید شما از این پیشنهاد کامل شده است.";
    elseif((int)$offer['available_remaining']<=0) $txt.="\n\n⏳ همه موجودی فعلاً رزرو شده؛ چند دقیقه دیگر دوباره بررسی کنید.";
    $keyRows=[];
    if($userAllowance['can_buy'] && (int)$offer['available_remaining']>0) $keyRows[]=[['text'=>'🛍 خرید این پیشنهاد','callback_data'=>'specialOfferBuy'.(int)$offer['id']]];
    $keyRows[]=[['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']];
    $keys=['inline_keyboard'=>$keyRows];
    smartSendOrEdit($message_id,$txt,json_encode($keys,JSON_UNESCAPED_UNICODE),'HTML'); exit();
}

if(preg_match('/^specialOfferBuy(\d+)$/',$data,$m)){
    specialOfferSyncCompletedSales();
    $offer=getActiveSpecialOffer((int)$m[1]);
    if(!$offer){ alert('زمان یا موجودی این پیشنهاد تمام شده است.',true); exit(); }
    $existingInvoice=specialOfferFindPendingInvoice((int)$offer['id'],$from_id);
    if($existingInvoice){
        $existingTimer=specialOfferInvoiceTimerText($existingInvoice);
        alert("شما قبلاً یک فاکتور ساخته‌اید.\n⏳ زمان باقی‌مانده: {$existingTimer}\nتا پایان این زمان نمی‌توانید فاکتور جدید بسازید.",true);
        specialOfferScheduleInvoiceExpiry($existingInvoice);
        smartSendOrEdit(
            $message_id,
            specialOfferBuildInvoiceMessage($existingInvoice,(int)($userInfo['wallet'] ?? 0)),
            specialOfferInvoiceKeyboard((string)$existingInvoice['hash_id']),
            'HTML'
        );
        exit();
    }
    if((int)$offer['available_remaining']<=0){ alert('همه موجودی فعلاً رزرو شده است؛ چند دقیقه دیگر دوباره تلاش کنید.',true); exit(); }
    $userAllowance=specialOfferUserLimitInfo($offer,$from_id);
    if(!$userAllowance['can_buy']){ alert('سهمیه خرید شما از این پیشنهاد تمام شده است.',true); exit(); }
    if(!userCanAccessServer($from_id,(int)$offer['server_id']) && $from_id != $admin && $userInfo['isAdmin'] != true){ alert('این پلن برای حساب شما قابل خرید نیست.',true); exit(); }
    specialOfferSetUserContext((int)$offer['id']);
    // Carry the offer id through every checkout step; temp remains a fallback.
    $data='selectPlan'.(int)$offer['plan_id'].'_'.(int)$offer['catid'].'_offer'.(int)$offer['id'];
    $text='';
}

if($data=='botReports' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id, "آمار ربات در این لحظه",getBotReportKeys());
}



if($data=='adminResellerBots' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
        // Remove ReplyKeyboard (make UI glass/inline) when entering this menu
    if(!isset($update->callback_query) || empty($update->callback_query)){
        bot('sendMessage', [
            'chat_id'=>$chat_id,
            'text'=>' ',
            'reply_markup'=>json_encode(['remove_keyboard'=>true])
        ]);
    }

// InlineKeyboard = "شیشه ای"
    $keys = ['inline_keyboard'=>[
        [['text'=>"📋 لیست ربات ها",'callback_data'=>"adminResBotsList_0"]],
        [['text'=>"➕ ساخت ربات جدید",'callback_data'=>"adminResBotsCreate"]],
        [['text'=>"📦 پلن های نمایندگی",'callback_data'=>"adminResPlans"]],
        [['text'=>"➕ افزودن پلن نمایندگی",'callback_data'=>"addResellerPlan"]],
        [['text'=>"🗄 دیتابیس ها",'callback_data'=>"adminResDBList_0"]],
        [['text'=>"😪 منصرف شدم بیخیال",'callback_data'=>"managePanel"]],
    ]];
    smartSendOrEdit($message_id, "🤖 مدیریت ربات ها\n\nیکی از گزینه‌ها را انتخاب کنید:", $keys);
}


// =======================
// Admin: Database manager (Mother + Reseller DBs)
// =======================
if(preg_match('/^adminResDBList_(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
    $page = (int)$m[1];
    $per = 10;
    $baseDb = $GLOBALS['dbName'] ?? ($dbName ?? '');

    // Collect allowed DBs:
    $dbs = [];
    if(!empty($baseDb)) $dbs[$baseDb] = true;

    // From reseller_bots table
    $q = $connection->query("SELECT DISTINCT db_name FROM reseller_bots WHERE db_name IS NOT NULL AND db_name<>''");
    if($q){
        while($r = $q->fetch_assoc()){
            $n = trim($r['db_name'] ?? '');
            if($n !== '') $dbs[$n] = true;
        }
    }

    // From SHOW DATABASES (so admin can manage orphaned dbs too)
    $show = $connection->query("SHOW DATABASES");
    if($show){
        while($r = $show->fetch_assoc()){
            $n = $r['Database'] ?? '';
            if(!$n) continue;
            // allow mother db and reseller dbs with prefix mother_rb
            if($n === $baseDb || (strpos($n, $baseDb . "_rb") === 0)){
                $dbs[$n] = true;
            }
        }
    }

    $dbList = array_keys($dbs);
    sort($dbList, SORT_NATURAL);

    // Put mother db first
    if(in_array($baseDb, $dbList)){
        $dbList = array_values(array_diff($dbList, [$baseDb]));
        array_unshift($dbList, $baseDb);
    }

    $total = count($dbList);
    $pages = ($total>0) ? (int)ceil($total/$per) : 1;
    if($page < 0) $page = 0;
    if($page > $pages-1) $page = $pages-1;

    $slice = array_slice($dbList, $page*$per, $per);

    $text = "🗄 مدیریت دیتابیس‌ها\n\n";
    if($total==0){
        $text .= "هیچ دیتابیسی پیدا نشد.";
    } else {
        $text .= "تعداد دیتابیس‌ها: {$total}\n\n";
        $i = $page*$per + 1;
        foreach($slice as $dbn){
            $isMother = ($dbn === $baseDb);
            $label = $isMother ? " (مادر)" : "";
            $text .= "{$i}) `{$dbn}`{$label}\n";
            $i++;
        }
        $text .= "\nروی هر دیتابیس بزن تا گزینه‌هاش بیاد.";
    }

    $keys = ['inline_keyboard'=>[]];
    foreach($slice as $dbn){
        $keys['inline_keyboard'][] = [[ 'text'=>"🗄 ".$dbn, 'callback_data'=>"adminResDBInfo_".$dbn ]];
    }

    $nav = [];
    if($page>0) $nav[] = ['text'=>"⬅️ قبلی", 'callback_data'=>"adminResDBList_".($page-1)];
    if($page < $pages-1) $nav[] = ['text'=>"بعدی ➡️", 'callback_data'=>"adminResDBList_".($page+1)];
    if(!empty($nav)) $keys['inline_keyboard'][] = $nav;

    $keys['inline_keyboard'][] = [[ 'text'=>"🔙 برگشت", 'callback_data'=>"adminResellerBots" ]];
    smartSendOrEdit($message_id, $text, $keys, "Markdown");
}

if(preg_match('/^adminResDBInfo_([A-Za-z0-9_]+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
    $dbn = $m[1];
    $baseDb = $GLOBALS['dbName'] ?? ($dbName ?? '');

    // Security: only allow mother db or mother_rb*
    if(!($dbn === $baseDb || (strpos($dbn, $baseDb . "_rb") === 0))){
        alert("❌ دیتابیس معتبر نیست.", true);
        exit;
    }

    $cnt = 0;
    $q = $connection->query("SELECT COUNT(*) as c FROM reseller_bots WHERE db_name='".mysqli_real_escape_string($connection,$dbn)."'");
    if($q){ $r=$q->fetch_assoc(); $cnt=(int)($r['c'] ?? 0); }

    $text = "🗄 دیتابیس: `{$dbn}`\n";
    if($dbn === $baseDb) $text .= "نوع: مادر\n";
    else $text .= "نوع: نمایندگی\n";
    $text .= "ربات‌های وابسته: {$cnt}\n\n";
    $text .= "چه کاری انجام بدیم؟";

    $keys = ['inline_keyboard'=>[
        [
            ['text'=>"📤 بکاپ بگیر", 'callback_data'=>"adminResDBBackup_".$dbn],
            ['text'=>"🗑 حذف", 'callback_data'=>"adminResDBDropAsk_".$dbn],
        ],
        [
            ['text'=>"🔙 برگشت به لیست", 'callback_data'=>"adminResDBList_0"],
        ],
    ]];
    smartSendOrEdit($message_id, $text, $keys, "Markdown");
}

if(preg_match('/^adminResDBBackup_([A-Za-z0-9_]+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $dbn = $m[1];
    $baseDb = $GLOBALS['dbName'] ?? ($dbName ?? '');
    if(!($dbn === $baseDb || (strpos($dbn, $baseDb . "_rb") === 0))){
        alert("❌ دیتابیس معتبر نیست.", true);
        exit;
    }

    $tokenToUse = $GLOBALS['botToken'] ?? null;
    if(!$tokenToUse){ alert('❌ توکن ربات پیدا نشد.', true); exit; }

    // Notify
    smartSendOrEdit($message_id, "⏳ در حال ساخت بکاپ...\nلطفاً صبر کنید", ['inline_keyboard'=>[[['text'=>"🔙 برگشت",'callback_data'=>"adminResDBInfo_".$dbn]]]]);

    if(isShellExecAvailable()){
        $worker = __DIR__ . '/backup_worker.php';
        $cmd = 'nohup php ' . escapeshellarg($worker) . ' backup ' . escapeshellarg($tokenToUse) . ' ' . escapeshellarg($from_id) . ' ' . escapeshellarg('deltabotvps_db_backup') . ' ' . escapeshellarg($dbn) . ' >/dev/null 2>&1 &';
        @shell_exec($cmd);
    }else{
        // Fallback: use existing sync backup code path (may be slow)
        // We reuse the existing backup routine by setting a temp global and calling worker directly is not possible without shell_exec.
        // So we just tell admin to enable shell_exec or take manual backup from server.
        sendMessage("⚠️ روی این سرور shell_exec غیرفعال است و بکاپ دیتابیس ممکن است باعث هنگ شود.\n\nلطفاً shell_exec را فعال کنید یا از طریق سرور بکاپ بگیرید.");
    }
    exit;
}

if(preg_match('/^adminResDBDropAsk_([A-Za-z0-9_]+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $dbn = $m[1];
    $baseDb = $GLOBALS['dbName'] ?? ($dbName ?? '');
    if(!($dbn === $baseDb || (strpos($dbn, $baseDb . "_rb") === 0))){
        alert("❌ دیتابیس معتبر نیست.", true);
        exit;
    }
    if($dbn === $baseDb){
        alert("❌ حذف دیتابیس مادر از داخل ربات غیرفعال است.", true);
        exit;
    }

    $text = "⚠️ هشدار!\n\nآیا مطمئن هستید دیتابیس زیر حذف شود؟\n`{$dbn}`\n\nاین کار غیرقابل بازگشت است.";
    $keys = ['inline_keyboard'=>[
        [
            ['text'=>"✅ بله حذف کن", 'callback_data'=>"adminResDBDropYes_".$dbn],
            ['text'=>"❌ نه", 'callback_data'=>"adminResDBInfo_".$dbn],
        ],
    ]];
    smartSendOrEdit($message_id, $text, $keys, "Markdown");
}

if(preg_match('/^adminResDBDropYes_([A-Za-z0-9_]+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureResellerTables();
    $dbn = $m[1];
    $baseDb = $GLOBALS['dbName'] ?? ($dbName ?? '');
    if(!($dbn === $baseDb || (strpos($dbn, $baseDb . "_rb") === 0))){
        alert("❌ دیتابیس معتبر نیست.", true);
        exit;
    }
    if($dbn === $baseDb){
        alert("❌ حذف دیتابیس مادر غیرفعال است.", true);
        exit;
    }

    // Try drop
    $dbEsc = str_replace('`','',$dbn);
    $ok = $connection->query("DROP DATABASE `{$dbEsc}`");
    if($ok){
        // Clean reseller_bots references
        $connection->query("DELETE FROM reseller_bots WHERE db_name='".mysqli_real_escape_string($connection,$dbn)."'");
        smartSendOrEdit($message_id, "✅ دیتابیس حذف شد: `{$dbn}`", ['inline_keyboard'=>[[['text'=>"🔙 برگشت به لیست",'callback_data'=>"adminResDBList_0"]]]], "Markdown");
    }else{
        $err = $connection->error;
        smartSendOrEdit($message_id, "❌ حذف انجام نشد.\n\nخطا: {$err}", ['inline_keyboard'=>[[['text'=>"🔙 برگشت",'callback_data'=>"adminResDBInfo_".$dbn]]]], "Markdown");
    }
    exit;
}

// -------- Admin: Users list & discount users
if(preg_match('/^adminUsersList(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $off = (int)$m[1];
    smartSendOrEdit($message_id, "👥 لیست کل کاربران", getAdminUsersListKeys($off), "HTML");
}
if(preg_match('/^adminBannedUsers(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $off = (int)$m[1];
    smartSendOrEdit($message_id, "⛔️ لیست کاربران مسدود شده", getAdminBannedUsersListKeys($off), "HTML");
}
if(preg_match('/^adminDiscountUsers(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $off = (int)$m[1];
    smartSendOrEdit($message_id, "٪ کاربران دارای تخفیف", getAdminDiscountUsersKeys($off), "HTML");
}
if(preg_match('/^quotaUsersList(\d+)/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $off = (int)$m[1];
    $total = getQuotaUsersCount();
    $textQuota = "📦 لیست کاربران سهمیه‌دار

تعداد کل: <code>{$total}</code>";
    smartSendOrEdit($message_id, $textQuota, getQuotaUsersListKeys($off), "HTML");
}
if(preg_match('/^quotaHistory_(\d+)_(\d+)$/D',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid=(int)$m[1];$off=(int)$m[2];
    $a=deltaQuotaRead($uid);
    $msg="📋 تاریخچه دائمی سهمیه\n👤 کاربر: <code>{$uid}</code>\n⏳ رزرو فعال: <code>".(int)$a['reserved_gb']." گیگ</code>\n\n";
    $s=deltaQuotaStmt($connection,"SELECT kind,gigabytes,balance_before,balance_after,created_at FROM delta_user_quota_ledger WHERE user_id=? ORDER BY id DESC LIMIT 20",'i',$uid);
    $labels=['opening'=>'انتقال اولیه','order'=>'خرید','paid_volume'=>'تمدید / افزایش حجم','reserve'=>'رزرو','renewal'=>'تمدید از سهمیه','release'=>'آزادسازی رزرو ناموفق','admin_inc'=>'افزایش مدیر','admin_dec'=>'کاهش مدیر','admin_set'=>'تعیین سقف مدیر','admin_zero'=>'صفر کردن مدیر','admin_normal'=>'حالت عادی مدیر','admin_reset'=>'صفر کردن مصرف توسط مدیر'];
    $res=$s->get_result();while($r=$res->fetch_assoc()){
        $before=$r['balance_before']===null?'—':(int)$r['balance_before'];
        $after=$r['balance_after']===null?'—':(int)$r['balance_after'];
        $msg.=jdate('Y/m/d H:i',(int)$r['created_at'])." | ".($labels[$r['kind']]??'عملیات')." | ".(int)$r['gigabytes']." گیگ\nمانده: {$before} → {$after}\n\n";
    }$s->close();
    smartSendOrEdit($message_id,$msg,json_encode(['inline_keyboard'=>[[['text'=>'🔙 بازگشت','callback_data'=>'quotaUser_'.$uid.'_'.$off]]]],JSON_UNESCAPED_UNICODE),'HTML');exit;
}
if(preg_match('/^quotaUser_(\d+)_(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = (int)$m[1];
    $backOff = (int)$m[2];
    $txt = getAdminUserDetailsText($uid);
    smartSendOrEdit($message_id, $txt, getQuotaUserManageKeys($uid, $backOff), "HTML");
}
if(preg_match('/^quotaOpenUser_(\d+)_(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = (int)$m[1];
    $backOff = (int)$m[2];
    smartSendOrEdit($message_id, renderUserInfoTitle($uid), getUserInfoKeys($uid, 'quotaUsersList' . $backOff), "HTML");
}
if(preg_match('/^quotaInc(\d+)_(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("➕ مقدار افزایش سهمیه را به گیگ بفرستید", $cancelKey);
    setUser("quotaInc_" . (int)$m[1] . "_" . (int)$m[2], 'step');
}
if(preg_match('/^quotaDec(\d+)_(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("➖ مقدار کاهش سهمیه را به گیگ بفرستید", $cancelKey);
    setUser("quotaDec_" . (int)$m[1] . "_" . (int)$m[2], 'step');
}
if(preg_match('/^quotaZero(\d+)_(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = (int)$m[1];
    $backOff = (int)$m[2];
    try{deltaQuotaAdmin($uid,'zero');}catch(Throwable $e){alert($e->getMessage(),true);exit;}
    alert('سهمیه صفر شد');
    smartSendOrEdit($message_id, getAdminUserDetailsText($uid), getQuotaUserManageKeys($uid, $backOff), 'HTML');
}
if(preg_match('/^quotaNormal(\d+)_(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = (int)$m[1];
    $backOff = (int)$m[2];
    try{clearUserQuotaSettings($uid);}catch(Throwable $e){alert($e->getMessage(),true);exit;}
    alert('کاربر به حالت عادی برگشت');
    smartSendOrEdit($message_id, getAdminUserDetailsText($uid), getQuotaUserManageKeys($uid, $backOff), 'HTML');
}
if(preg_match('/^quotaResetUsed(\d+)_(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = (int)$m[1];
    $backOff = (int)$m[2];
    try{resetUserQuotaUsage($uid);}catch(Throwable $e){alert($e->getMessage(),true);exit;}
    alert('مصرف سهمیه صفر شد');
    smartSendOrEdit($message_id, getAdminUserDetailsText($uid), getQuotaUserManageKeys($uid, $backOff), 'HTML');
}
if(preg_match('/^quota(Inc|Dec)_(\d+)_(\d+)$/',$userInfo['step'] ?? '', $m) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(!is_numeric($text) || (int)$text < 0){
        sendMessage('فقط عدد 0 یا بیشتر بفرست');
        exit();
    }
    $mode = $m[1];
    $uid = (int)$m[2];
    $backOff = (int)$m[3];
    $amount = (int)$text;
    $current = getUserRemainingBuyVolume($uid)??0;
    try{deltaQuotaAdmin($uid,$mode==='Inc'?'inc':'dec',$amount);}catch(Throwable $e){sendMessage($e->getMessage());exit;}
    $newValue=getUserRemainingBuyVolume($uid)??0;
    setUser();
    sendMessage('✅ انجام شد', $removeKeyboard);
    if($mode === 'Inc'){
        $remainingNow = getUserRemainingBuyVolume($uid);
        $remainingText = $remainingNow === null ? 'نامحدود' : ((int)$remainingNow . ' گیگ');
        sendMessage("✅ <code>{$amount} گیگ</code> به سهمیه پروفایل شما اضافه شد.

📦 سهمیه باقی‌مانده شما: <code>{$remainingText}</code>", null, 'HTML', $uid);
        notifyUserQuotaIfLow($uid, true);
    }else{
        $deductedAmount = max(0, $current - $newValue);
        $remainingNow = getUserRemainingBuyVolume($uid);
        $remainingText = $remainingNow === null ? 'نامحدود' : ((int)$remainingNow . ' گیگ');
        sendMessage("➖ <code>{$deductedAmount} گیگ</code> از سهمیه پروفایل شما کم شد.

📦 سهمیه باقی‌مانده شما: <code>{$remainingText}</code>", null, 'HTML', $uid);
        notifyUserQuotaIfLow($uid, true);
    }
    sendMessage(getAdminUserDetailsText($uid), getQuotaUserManageKeys($uid, $backOff), 'HTML');
}
if(preg_match('/^adminUser_(\d+)_([0-9]+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = $m[1];
    $backOff = (int)$m[2];
    $txt = getAdminUserDetailsText($uid);
    smartSendOrEdit($message_id, $txt, getAdminUserDetailsKeys("adminUsersList{$backOff}"), "HTML");
}
if(preg_match('/^adminBannedUser_(\d+)_([0-9]+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = $m[1];
    $backOff = (int)$m[2];
    $txt = getAdminUserDetailsText($uid);
    // Add quick unban button on details page
    $keys = json_decode(getAdminUserDetailsKeys("adminBannedUsers{$backOff}"), true);
    if(is_array($keys)){
        $ik = $keys['inline_keyboard'] ?? [];
        array_unshift($ik, [[
            ['text'=>'✅ آزادسازی کاربر','callback_data'=>"uUnban{$uid}"],
        ]]);
        $keys = json_encode(['inline_keyboard'=>$ik], 488);
    }
    smartSendOrEdit($message_id, $txt, $keys, "HTML");
}
if(preg_match('/^adminUser_(\d+)_disc([0-9]+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = $m[1];
    $backOff = (int)$m[2];
    $txt = getAdminUserDetailsText($uid);
    smartSendOrEdit($message_id, $txt, getAdminUserDetailsKeys("adminDiscountUsers{$backOff}"), "HTML");
}
if($data=="adminsList" && (int)$from_id === (int)$admin){
    smartSendOrEdit($message_id, "👤 مدیریت ادمین‌ها",getAdminsKeys());
    exit;
}
if($data==='mainAdminInfo' && (int)$from_id === (int)$admin){
    $primary=(int)$admin;
    $chat=@bot('getChat',['chat_id'=>$primary]);
    $uname=''; $name='';
    if(is_object($chat) && !empty($chat->ok) && isset($chat->result)){
        $uname=isset($chat->result->username)?('@'.$chat->result->username):'ندارد';
        $name=trim((string)($chat->result->first_name ?? '').' '.(string)($chat->result->last_name ?? ''));
    }
    if($uname==='') $uname='نامشخص';
    if($name==='') $name='نامشخص';
    smartSendOrEdit($message_id,"👑 مدیر اصلی ربات\n\n🆔 آیدی عددی: <code>{$primary}</code>\n👤 نام: ".htmlspecialchars($name,ENT_QUOTES,'UTF-8')."\n🔗 یوزرنیم: ".htmlspecialchars($uname,ENT_QUOTES,'UTF-8'),json_encode(['inline_keyboard'=>[[['text'=>'🔄 تغییر مدیر اصلی','callback_data'=>'changeMainAdmin']],[['text'=>'🔙 بازگشت','callback_data'=>'adminsList']]]],JSON_UNESCAPED_UNICODE),'HTML');
    exit;
}
if($data==='changeMainAdmin' && (int)$from_id === (int)$admin){
    delMessage();
    setUser('changeMainAdmin');
    sendMessage("🆔 آیدی عددی مدیر اصلی جدید را ارسال کنید.\n\nپس از تغییر، مدیریت اصلی ربات به آیدی جدید منتقل می‌شود.",$cancelKey);
    exit;
}
if(($userInfo['step'] ?? '')==='changeMainAdmin' && (int)$from_id === (int)$admin && $text!=$buttonValues['cancel']){
    $newId=trim((string)$text);
    if(!ctype_digit($newId) || (int)$newId<=0){
        sendMessage($mainValues['send_only_number'] ?? 'فقط آیدی عددی معتبر ارسال کنید.');
        exit;
    }
    $oldAdmin=(int)$admin;
    $newAdmin=(int)$newId;
    if($newAdmin===$oldAdmin){
        setUser();
        sendMessage('این کاربر هم‌اکنون مدیر اصلی است.',$removeKeyboard);
        exit;
    }
    if(!setCurrentPrimaryAdminId($newAdmin)){
        sendMessage('❌ تغییر مدیر اصلی انجام نشد. جزئیات در error_log ثبت شده است.');
        exit;
    }
    setUser();
    sendMessage("✅ مدیر اصلی با موفقیت تغییر کرد.\n\nمدیر جدید: <code>{$newAdmin}</code>",$removeKeyboard,'HTML');
    @sendMessage("👑 مدیریت اصلی این ربات به شما منتقل شد.\n\nآیدی مدیر قبلی: <code>{$oldAdmin}</code>",null,'HTML',$newAdmin);
    @sendMessage("ℹ️ مدیریت اصلی ربات از آیدی شما به <code>{$newAdmin}</code> منتقل شد.",null,'HTML',$oldAdmin);
    exit;
}
if(preg_match('/^delAdmin(\d+)/',$data,$match) && (int)$from_id === (int)$admin){
    $target=(int)$match[1];
    if($target===(int)$admin){
        alert('مدیر اصلی را نمی‌توان از این بخش حذف کرد؛ ابتدا مدیر اصلی را تغییر دهید.',true);
        exit;
    }
    $stmt = $connection->prepare("UPDATE `users` SET `isAdmin`=0 WHERE `userid`=?");
    $uid=(string)$target;
    $stmt->bind_param('s',$uid);
    $stmt->execute();
    $stmt->close();
    smartSendOrEdit($message_id, "👤 مدیریت ادمین‌ها",getAdminsKeys());
    exit;
}
if($data==="addNewAdmin" && (int)$from_id === (int)$admin){
    delMessage();
    sendMessage("🧑‍💻 آیدی عددی کاربری که می‌خواهید ادمین شود را ارسال کنید:",$cancelKey);
    setUser('addNewAdmin');
    exit;
}
if(($userInfo['step'] ?? '')==='addNewAdmin' && (int)$from_id === (int)$admin && $text!=$buttonValues['cancel']){
    $newId=trim((string)$text);
    if(!ctype_digit($newId) || (int)$newId<=0){
        sendMessage($mainValues['send_only_number'] ?? 'فقط آیدی عددی معتبر ارسال کنید.');
        exit;
    }
    $newAdmin=(int)$newId;
    if(!ensureBotAdminUserRow($newAdmin,true)){
        sendMessage('❌ ادمین‌کردن کاربر انجام نشد. جزئیات در error_log ثبت شده است.');
        exit;
    }
    setUser();
    sendMessage("✅ کاربر <code>{$newAdmin}</code> با موفقیت ادمین شد.",$removeKeyboard,'HTML');
    @sendMessage('✅ شما به‌عنوان ادمین ربات اضافه شدید.',null,'HTML',$newAdmin);
    sendMessage("👤 مدیریت ادمین‌ها",getAdminsKeys());
    exit;
}
if(empty($data)&&($userInfo['step']??'')==='smsReviewTrack'&&empty($isChildBot)&&(string)$from_id===(string)$admin){
    if((string)$text===(string)($buttonValues['cancel']??'')){setUser();sendMessage('جستجو لغو شد.',getBotSettingKeys());exit;}
    $code=deltaCardNormalizeNumber((string)$text);$id=deltaTrackingIdFromCode($code);
    $p=$id>0?deltaSmsReviewPay($id):null;
    if(!$p||deltaTrackingCode($p['hash_id'])!==$code){sendMessage('کد پیگیری معتبر یا فاکتور پیدا نشد.');exit;}
    setUser();deltaSmsReviewHandle('smsReviewInvoice'.$id);exit;
}
if(is_string($data) && str_starts_with($data,"smsReview")){
    if(!empty($isChildBot)||(string)$from_id!==(string)$admin){alert("فقط مالک ربات مادر دسترسی دارد.",true);exit;}
    try{deltaSmsReviewHandle($data);}catch(Throwable $e){error_log("Delta SMS review error: ".$e->getMessage());alert("خطا در بخش مدیریت پیامکی؛ هیچ عملیات تأیید نشده‌ای را تکرار نکنید.",true);}
    exit;
}
if(($data=="botSettings" or preg_match("/^changeBot(\w+)/",$data,$match)) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if($data!="botSettings"){
        if(in_array($match[1],['cartToCartSmsAcceptState','deltaAppMenuState','deltaAppServicesState'],true) && !empty($isChildBot)){
            alert('این تنظیم فقط برای ربات مادر است.',true);
            exit;
        }
        if($match[1] == "cartToCartAutoAcceptType") $newValue = $botState[$match[1]] == "0"?"1":($botState[$match[1]] == "1"?"2":0);
        else $newValue = ($botState[$match[1]]??'off')=="on"?"off":"on";
        $oldApprovalMode=deltaReceiptApprovalMode($botState,!empty($isChildBot));
        // Reset the SMS epoch BEFORE switching into SMS mode, so no historical
        // invoices or deposits can become eligible through a settings race.
        $nextState=$botState;$nextState[$match[1]]=$newValue;
        if(empty($isChildBot) && $oldApprovalMode!=='sms' && deltaReceiptApprovalMode($nextState)==='sms'){
            upsertSettingValue('SMS_APPROVAL_FROM_TS',(string)time());
        }
        setSettings($match[1], $newValue);
        if($match[1] === 'cartToCartAutoAcceptType') upsertSettingValue('AUTOAPPROVE_TYPE_SELECTED','1');
        if($match[1] === 'cartToCartAutoAcceptState' && $newValue === 'on'){
            // The legacy default was representative-only, even when no scope
            // was chosen. First activation includes all users.
            if(getSettingValue('AUTOAPPROVE_TYPE_SELECTED','0')==='0') setSettings('cartToCartAutoAcceptType','2');
            if(function_exists('deltaResetAutoApproveFrom')) deltaResetAutoApproveFrom();
        }
    }
    smartSendOrEdit($message_id,$mainValues['change_bot_settings_message'],getBotSettingKeys());
}

if($data == "tutorialManage" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id, "📚 مدیریت آموزش اتصال", deltaBuildTutorialManageKeys());
    exit;
}
if($data == "toggleConnectionTutorialState" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $newValue = (($botState['connectionTutorialState'] ?? 'on') == 'on') ? 'off' : 'on';
    setSettings('connectionTutorialState', $newValue);
    smartSendOrEdit($message_id, "📚 مدیریت آموزش اتصال", deltaBuildTutorialManageKeys());
    exit;
}
if(preg_match('/^tutorialAdd_(android|windows|ios|mac)$/', $data, $m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser('tutorialSetName_' . $m[1]);
    sendMessage("اسم دکمه آموزش را بفرستید.\nمثال: آموزش اضافه کردن لینک ساب", $cancelKey);
    exit;
}
if(preg_match('/^tutorialSetName_(android|windows|ios|mac)$/', $userInfo['step'] ?? '', $m) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != ($buttonValues['cancel'] ?? '')){
    $title = trim((string)$text);
    if($title === ''){ sendMessage('اسم دکمه خالی است. دوباره بفرستید.'); exit; }
    setUser('tutorialWaitContent_' . $m[1]);
    setUser(json_encode(['platform'=>$m[1], 'title'=>$title], JSON_UNESCAPED_UNICODE), 'temp');
    sendMessage("حالا محتوای آموزش را بفرستید.\n✅ متن قبول می‌شود\n✅ فیلم قبول می‌شود\n✅ فیلم کپشن‌دار قبول می‌شود\n✅ عکس یا فایل هم قبول می‌شود", $cancelKey);
    exit;
}
if(preg_match('/^tutorialWaitContent_(android|windows|ios|mac)$/', $userInfo['step'] ?? '', $m) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != ($buttonValues['cancel'] ?? '')){
    $tmp = json_decode($userInfo['temp'] ?? '', true);
    $platform = $tmp['platform'] ?? $m[1];
    $title = trim((string)($tmp['title'] ?? 'آموزش اتصال'));
    $contentType = 'text';
    $fileId = '';
    $textContent = trim((string)$text);
    $cap = isset($caption) ? (string)$caption : '';

    if(isset($update->message->video)){
        $contentType = 'video';
        $fileId = (string)$update->message->video->file_id;
        $textContent = '';
        if($cap === '' && isset($update->message->caption)) $cap = (string)$update->message->caption;
    }elseif(isset($update->message->photo)){
        $contentType = 'photo';
        $photos = $update->message->photo;
        $ph = end($photos);
        $fileId = (string)($ph->file_id ?? '');
        $textContent = '';
        if($cap === '' && isset($update->message->caption)) $cap = (string)$update->message->caption;
    }elseif(isset($update->message->document)){
        $contentType = 'document';
        $fileId = (string)$update->message->document->file_id;
        $textContent = '';
        if($cap === '' && isset($update->message->caption)) $cap = (string)$update->message->caption;
    }elseif($textContent === ''){
        sendMessage('لطفاً متن، فیلم، عکس یا فایل آموزش را ارسال کنید.');
        exit;
    }

    deltaEnsureTutorialsTable();
    $now = time();
    $stmt = $connection->prepare("INSERT INTO `bot_connection_tutorials` (`platform`,`button_title`,`content_type`,`file_id`,`text_content`,`caption`,`status`,`created_at`) VALUES (?,?,?,?,?,?,1,?)");
    $stmt->bind_param('ssssssi', $platform, $title, $contentType, $fileId, $textContent, $cap, $now);
    $stmt->execute();
    $stmt->close();
    setUser();
    setUser('', 'temp');
    sendMessage('✅ آموزش اتصال ذخیره شد.', $removeKeyboard);
    sendMessage("📚 مدیریت آموزش اتصال", deltaBuildTutorialManageKeys());
    exit;
}
if(preg_match('/^tutorialToggle_(\d+)$/', $data, $m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    deltaEnsureTutorialsTable();
    $id = (int)$m[1];
    $connection->query("UPDATE `bot_connection_tutorials` SET `status`=IF(`status`=1,0,1) WHERE `id`={$id}");
    smartSendOrEdit($message_id, "📚 مدیریت آموزش اتصال", deltaBuildTutorialManageKeys());
    exit;
}
if(preg_match('/^tutorialDelete_(\d+)$/', $data, $m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    deltaEnsureTutorialsTable();
    $id = (int)$m[1];
    $connection->query("DELETE FROM `bot_connection_tutorials` WHERE `id`={$id}");
    smartSendOrEdit($message_id, "📚 مدیریت آموزش اتصال", deltaBuildTutorialManageKeys());
    exit;
}
if($data == "tutorialList"){
    deltaEnsureTutorialsTable();
    if(count(deltaGetTutorials(true)) < 1){ answerQuery('آموزشی ثبت نشده است', true); exit; }
    smartSendOrEdit($message_id, "📚 آموزش اتصال مورد نظر را انتخاب کنید:", deltaBuildTutorialListKeys());
    exit;
}
if(preg_match('/^tutorialSend_(\d+)$/', $data, $m)){
    deltaEnsureTutorialsTable();
    $id = (int)$m[1];
    $stmt = $connection->prepare("SELECT * FROM `bot_connection_tutorials` WHERE `id`=? AND `status`=1 LIMIT 1");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $item = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$item){ answerQuery('آموزش پیدا نشد یا غیرفعال است', true); exit; }
    answerQuery('درحال ارسال آموزش...');
    $ct = $item['content_type'] ?? 'text';
    $fid = $item['file_id'] ?? '';
    $cap = $item['caption'] ?? '';
    if($ct == 'text'){
        sendMessage($item['text_content'] ?? '', null, null, $from_id);
    }elseif($ct == 'photo'){
        sendPhoto($fid, $cap, null, 'HTML', $from_id);
    }elseif($ct == 'video'){
        bot('sendVideo', ['chat_id'=>$from_id, 'video'=>$fid, 'caption'=>$cap, 'parse_mode'=>'HTML']);
    }else{
        sendDocument($fid, $cap, null, 'HTML', $from_id);
    }
    exit;
}
if($data == "appList"){
    deltaEnsureAppFilesTable();
    if(count(deltaGetAppFiles(true)) < 1){ answerQuery('برنامه‌ای ثبت نشده است', true); exit; }
    smartSendOrEdit($message_id, "📲 برنامه مورد نیاز را انتخاب کنید:", deltaBuildAppListKeys());
    exit;
}

if($data == "appManage" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id, "📲 مدیریت برنامه‌های قابل دریافت بعد از خرید", deltaBuildAppManageKeys());
    exit;
}
if($data == "toggleAppFilesState" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $newValue = (($botState['appFilesState'] ?? 'on') == 'on') ? 'off' : 'on';
    setSettings('appFilesState', $newValue);
    smartSendOrEdit($message_id, "📲 مدیریت برنامه‌های قابل دریافت بعد از خرید", deltaBuildAppManageKeys());
    exit;
}
if(preg_match('/^appAdd_(android|windows|ios|mac)$/', $data, $m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser('appSetName_' . $m[1]);
    sendMessage("اسم دکمه‌ای که به کاربر نمایش داده شود را بفرستید.\nمثال: مخصوص اندروید", $cancelKey);
    exit;
}
if(preg_match('/^appSetName_(android|windows|ios|mac)$/', $userInfo['step'] ?? '', $m) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != ($buttonValues['cancel'] ?? '')){
    $title = trim((string)$text);
    if($title === ''){ sendMessage('اسم دکمه خالی است. دوباره بفرستید.'); exit; }
    setUser('appWaitFile_' . $m[1]);
    setUser(json_encode(['platform'=>$m[1], 'title'=>$title], JSON_UNESCAPED_UNICODE), 'temp');
    sendMessage("حالا فایل برنامه را بفرستید.\nهر کپشنی روی فایل بگذارید همان کپشن برای کاربر ذخیره می‌شود.", $cancelKey);
    exit;
}
if(preg_match('/^appWaitFile_(android|windows|ios|mac)$/', $userInfo['step'] ?? '', $m) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != ($buttonValues['cancel'] ?? '')){
    if(empty($fileid)){
        sendMessage('لطفاً خود فایل برنامه را ارسال کنید، متن خالی قبول نیست.');
        exit;
    }
    $tmp = json_decode($userInfo['temp'] ?? '', true);
    $platform = $tmp['platform'] ?? $m[1];
    $title = trim((string)($tmp['title'] ?? 'دانلود برنامه'));
    $cap = isset($caption) ? (string)$caption : '';
    $ft = isset($filetype) ? (string)$filetype : 'document';
    deltaEnsureAppFilesTable();
    $now = time();
    $stmt = $connection->prepare("INSERT INTO `bot_app_files` (`platform`,`button_title`,`file_id`,`file_type`,`caption`,`status`,`created_at`) VALUES (?,?,?,?,?,1,?)");
    $stmt->bind_param('sssssi', $platform, $title, $fileid, $ft, $cap, $now);
    $stmt->execute();
    $stmt->close();
    setUser();
    setUser('', 'temp');
    sendMessage('✅ برنامه ذخیره شد.', $removeKeyboard);
    sendMessage("📲 مدیریت برنامه‌های قابل دریافت بعد از خرید", deltaBuildAppManageKeys());
    exit;
}
if(preg_match('/^appToggle_(\d+)$/', $data, $m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    deltaEnsureAppFilesTable();
    $id = (int)$m[1];
    $connection->query("UPDATE `bot_app_files` SET `status`=IF(`status`=1,0,1) WHERE `id`={$id}");
    smartSendOrEdit($message_id, "📲 مدیریت برنامه‌های قابل دریافت بعد از خرید", deltaBuildAppManageKeys());
    exit;
}
if(preg_match('/^appDelete_(\d+)$/', $data, $m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    deltaEnsureAppFilesTable();
    $id = (int)$m[1];
    $connection->query("DELETE FROM `bot_app_files` WHERE `id`={$id}");
    smartSendOrEdit($message_id, "📲 مدیریت برنامه‌های قابل دریافت بعد از خرید", deltaBuildAppManageKeys());
    exit;
}
if(preg_match('/^appSend_(\d+)$/', $data, $m)){
    deltaEnsureAppFilesTable();
    $id = (int)$m[1];
    $stmt = $connection->prepare("SELECT * FROM `bot_app_files` WHERE `id`=? AND `status`=1 LIMIT 1");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $app = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$app){ answerQuery('برنامه پیدا نشد یا غیرفعال است', true); exit; }
    answerQuery('درحال ارسال برنامه...');
    $cap = $app['caption'] ?? '';
    $ft = $app['file_type'] ?? 'document';
    if($ft == 'photo') sendPhoto($app['file_id'], $cap, null, 'HTML', $from_id);
    elseif($ft == 'video') bot('sendVideo', ['chat_id'=>$from_id, 'video'=>$app['file_id'], 'caption'=>$cap, 'parse_mode'=>'HTML']);
    else sendDocument($app['file_id'], $cap, null, 'HTML', $from_id);
    exit;
}

// Admin: change QRCode background image (per bot instance)
if($data=="adminChangeQrImage" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser('awaiting_qr_image','step');
    smartSendOrEdit($message_id, "🖼 لطفاً عکس جدید QRCODE را ارسال کنید (JPG/PNG).\n\n🔸 بعد از ارسال، تصویر برای همین ربات (مادر/نماینده) ذخیره می‌شود.", json_encode(['inline_keyboard'=>[[['text'=>"🔙 برگشت",'callback_data'=>"managePanel"]]]]));
    exit;
}

// Handle uploaded QR image
if(($userInfo['step'] ?? '') == 'awaiting_qr_image' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(isset($update->message) && isset($update->message->photo)){
        $photos = $update->message->photo;
        $ph = end($photos);
        $fileId = $ph->file_id ?? null;
        if($fileId){
            $url = getFileUrl($fileId);
            $raw = @file_get_contents($url);
            if($raw !== false){
                $img = @imagecreatefromstring($raw);
                if($img !== false){
                    $dir = __DIR__ . "/settings/qrcodes";
                    if(!is_dir($dir)) @mkdir($dir, 0755, true);

                    $outPath = $dir . "/qr_main.jpg";
                    $bid = (int)($GLOBALS['currentBotInstanceId'] ?? 0);
                    if($bid > 0){
                        $outPath = $dir . "/qr_rb" . $bid . ".jpg";
                    }

                    // Normalize to jpg
                    @imagejpeg($img, $outPath, 92);
                    @imagedestroy($img);

                    setUser('none','step');
                    smartSendOrEdit($message_id, "✅ تصویر QRCODE با موفقیت ذخیره شد.", getAdminKeys());
                    exit;
                }
            }
        }
        smartSendOrEdit($message_id, "❌ دریافت/ذخیره عکس ناموفق بود. دوباره تلاش کنید.", null);
        exit;
    }else{
        smartSendOrEdit($message_id, "❌ لطفاً فقط عکس ارسال کنید.", null);
        exit;
    }
}


if($data=="toggleInviteButton" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $newValue = (($botState['inviteButton']??'on')=='on')?'off':'on';
    setSettings('inviteButton',$newValue);
    smartSendOrEdit($message_id,$mainValues['change_bot_settings_message'],getBotSettingKeys());
}
if($data=="changeUpdateConfigLinkState" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $newValue = $botState['updateConnectionState']=="robot"?"site":"robot";
    setSettings('updateConnectionState', $newValue);
    smartSendOrEdit($message_id,$mainValues['change_bot_settings_message'],getBotSettingKeys());
}
if(($data=="gateWays_Channels" or preg_match("/^changeGateWays(\w+)/",$data,$match)) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if($data!="gateWays_Channels"){
        $newValue = $botState[$match[1]]=="on"?"off":"on";
        setSettings($match[1], $newValue);
    }
    smartSendOrEdit($message_id,$mainValues['change_bot_settings_message'],getGateWaysKeys());
}
if($data=="changeConfigRemarkType"){
    switch($botState['remark']){
        case "digits":
            $newValue = "manual";
            break;
        case "manual":
            $newValue = "idanddigits";
            break;
        default:
            $newValue = "digits";
            break;
    }
    setSettings('remark', $newValue);
    smartSendOrEdit($message_id,$mainValues['change_bot_settings_message'],getBotSettingKeys());
}
if(preg_match('/^changePaymentKeys(\w+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    switch($match[1]){
        case "nextpay":
            $gate = "کد جدید درگاه نکست پی";
            break;
        case "nowpayment":
            $gate = "کد جدید درگاه nowPayment";
            break;
        case "zarinpal":
            $gate = "کد جدید درگاه زرین پال";
            break;
        case "bankAccount":
            $gate = "شماره حساب جدید";
            break;
        case "holderName":
            $gate = "اسم دارنده حساب";
            break;
        case "tronwallet":
            $gate = "آدرس والت ترون";
            break;
    }
    sendMessage("🔘|لطفا $gate را وارد کنید", $cancelKey);
    setUser($data);
}
if(preg_match('/^changePaymentKeys(\w+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){

    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'PAYMENT_KEYS'");
    $stmt->execute();
    $paymentInfo = $stmt->get_result();
    $stmt->close();
    $paymentKeys = json_decode($paymentInfo->fetch_assoc()['value'],true)??array();
    $paymentKeys[$match[1]] = $text;
    $paymentKeys = json_encode($paymentKeys);
    
    if($paymentInfo->num_rows > 0) $stmt = $connection->prepare("UPDATE `setting` SET `value` = ? WHERE `type` = 'PAYMENT_KEYS'");
    else $stmt = $connection->prepare("INSERT INTO `setting` (`type`, `value`) VALUES ('PAYMENT_KEYS', ?)");
    $stmt->bind_param("s", $paymentKeys);
    $stmt->execute(); 
    $stmt->close();
    

    sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
    sendMessage($mainValues['change_bot_settings_message'],getGateWaysKeys());
    setUser();
}
if(($data == "agentsList" || preg_match('/^nextAgentList(\d+)/',$data,$match)) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $keys = getAgentsList($match[1]??0);
    if($keys != null) smartSendOrEdit($message_id,$mainValues['agents_list'], $keys);
    else alert("نماینده ای یافت نشد");
}
if(preg_match('/^agentDetails(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $userDetail = bot('getChat',['chat_id'=>$match[1]])->result;
    $userUserName = $userDetail->username;
    $fullName = $userDetail->first_name . " " . $userDetail->last_name;

    smartSendOrEdit($message_id,str_replace("AGENT-NAME", $fullName, $mainValues['agent_details']), getAgentDetails($match[1]));
}
if(preg_match('/^removeAgent(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("UPDATE `users` SET `is_agent` = 0 WHERE `userid` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    
    alert($mainValues['agent_deleted_successfuly']);
    $keys = getAgentsList();
    if($keys != null) editKeys($keys);
    else editKeys(json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_button'],'callback_data'=>"managePanel"]]]]));
}
if(preg_match('/^agentPercentDetails(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
    $stmt->bind_param('i',$match[1]);
    $stmt->execute();
    $info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $userName = $info['name'];
    smartSendOrEdit($message_id, str_replace("AGENT-NAME", $userName, $mainValues['agent_discount_settings']), getAgentDiscounts($match[1]));
}
if(preg_match('/^addDiscount(Server|Plan)Agent(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
    $stmt->bind_param('i',$match[2]);
    $stmt->execute();
    $info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $userName = $info['name'];
    
    if($match[1] == "Plan"){
        $offset = 0;
        $limit = 20;
        
        $condition = array_values(array_keys(json_decode($info['discount_percent'],true)['plans']??array()));
        $condition = count($condition) > 0? "WHERE `id` NOT IN (" . implode(",", $condition) . ")":"";
        $stmt = $connection->prepare("SELECT * FROM `server_plans` $condition LIMIT ? OFFSET ?");
        $stmt->bind_param("ii", $limit, $offset);
        $stmt->execute();
        $list = $stmt->get_result();
        $stmt->close();
        
        if($list->num_rows > 0){
            $keys = array();
            while($row = $list->fetch_assoc()){
                $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id` = ?");
                $stmt->bind_param("i", $row['catid']);
                $stmt->execute();
                $catInfo = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                
                $keys[] = [['text'=>$row['title'] . " " . $catInfo['title'],'callback_data'=>"editAgentDiscountPlan" . $match[2] . "_" . $row['id']]];
            }
            
            if($list->num_rows >= $limit){
                $keys[] = [['text'=>"▶️",'callback_data'=>"nextAgentDiscountPlan" . $match[2] . "_" . ($offset + $limit)]];
            }
            $keys[] = [['text' => $buttonValues['back_button'], 'callback_data' => "agentPercentDetails" . $match[2]]];
            $keys = json_encode(['inline_keyboard'=>$keys]);
            
            smartSendOrEdit($message_id,"لطفا سرور مورد نظر را برای افزودن تخفیف به نماینده $userName انتخاب کنید",$keys);
        }else alert("سروری باقی نمانده است");
    }else{
        $condition = array_values(array_keys(json_decode($info['discount_percent'],true)['servers']??array()));
        $condition = count($condition) > 0? "WHERE `id` NOT IN (" . implode(",", $condition) . ")":"";
        $stmt = $connection->prepare("SELECT * FROM `server_info` $condition");
        $stmt->execute();
        $list = $stmt->get_result();
        $stmt->close();
        
        if($list->num_rows > 0){
            $keys = array();
            while($row = $list->fetch_assoc()){
                $keys[] = [['text'=>$row['title'],'callback_data'=>"editAgentDiscountServer" . $match[2] . "_" . $row['id']]];
            }
            
            $keys[] = [['text' => $buttonValues['back_button'], 'callback_data' => "agentPercentDetails" . $match[2]]];
            $keys = json_encode(['inline_keyboard'=>$keys]);
            
            smartSendOrEdit($message_id,"لطفا سرور مورد نظر را برای افزودن تخفیف به نماینده $userName انتخاب کنید",$keys);
        }else alert("سروری باقی نمانده است");
    }
}
if(preg_match('/^nextAgentDiscountPlan(?<agentId>\d+)_(?<offset>\d+)/',$data,$match) &&($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
    $stmt->bind_param('i',$match['agentId']);
    $stmt->execute();
    $info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $userName = $info['name'];
    
    $offset = $match['offset'];
    $limit = 20;
    
    $condition = array_values(array_keys(json_decode($info['discount_percent'],true)['plans']??array()));
    $condition = count($condition) > 0? "WHERE `id` NOT IN (" . implode(",", $condition) . ")":"";
    $stmt = $connection->prepare("SELECT * FROM `server_plans` $condition LIMIT ? OFFSET ?");
    $stmt->bind_param("ii", $limit, $offset);
    $stmt->execute();
    $list = $stmt->get_result();
    $stmt->close();
    
    if($list->num_rows > 0){
        $keys = array();
        while($row = $list->fetch_assoc()){
            $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id` = ?");
            $stmt->bind_param("i", $row['catid']);
            $stmt->execute();
            $catInfo = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            $keys[] = [['text'=>$row['title'] . " " . $catInfo['title'],'callback_data'=>"editAgentDiscountPlan" . $match['agentId'] . "_" . $row['id']]];
        }
        
        if($list->num_rows >= $limit && $offset == 0){
            $keys[] = [['text'=>"▶️",'callback_data'=>"nextAgentDiscountPlan" . $match['agentId'] . "_" . ($offset + $limit)]];
        }
        elseif($list->num_rows >= $limit && $offset != 0){
            $keys[] = [
                ['text'=>"◀️️",'callback_data'=>"nextAgentDiscountPlan" . $match['agentId'] . "_" . ($offset - $limit)],
                ['text'=>"▶️",'callback_data'=>"nextAgentDiscountPlan" . $match['agentId'] . "_" . ($offset + $limit)]
                ];
        }
        elseif($offset != 0){
            $keys[] = [
                ['text'=>"◀️️",'callback_data'=>"nextAgentDiscountPlan" . $match['agentId'] . "_" . ($offset - $limit)]
                ];
        }
        $keys[] = [['text' => $buttonValues['back_button'], 'callback_data' => "agentPercentDetails" . $match['agentId']]];
        $keys = json_encode(['inline_keyboard'=>$keys]);
        
        smartSendOrEdit($message_id,"لطفا سرور مورد نظر را برای افزودن تخفیف به نماینده $userName انتخاب کنید",$keys);
    }else alert("سروری باقی نمانده است");
}
if(preg_match('/^removePercentOfAgent(?<type>Server|Plan)(?<agentId>\d+)_(?<serverId>\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
    $stmt->bind_param('i',$match['agentId']);
    $stmt->execute();
    $info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $discounts = json_decode($info['discount_percent'],true);
    if($match['type'] == "Server") unset($discounts['servers'][$match['serverId']]);
    elseif($match['type'] == "Plan") unset($discounts['plans'][$match['serverId']]);
    
    $discounts = json_encode($discounts,488);
    $stmt = $connection->prepare("UPDATE `users` SET `discount_percent` = ? WHERE `userid` = ?");
    $stmt->bind_param("si", $discounts, $match['agentId']);
    $stmt->execute();
    $stmt->close();
    
    alert('با موفقیت حذف شد');
    smartSendOrEdit($message_id, str_replace("AGENT-NAME", $userName, $mainValues['agent_discount_settings']), getAgentDiscounts($match['agentId']));
}
if(preg_match('/^editAgentDiscount(Server|Plan|Normal)(\d+)_(.*)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage($mainValues['send_agent_discount_percent'], $cancelKey);
    setUser($data);
}
if(preg_match('/^editAgentDiscount(Server|Plan|Normal)(\d+)_(.*)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
        $stmt->bind_param('i',$match[2]);
        $stmt->execute();
        $info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        $discountInfo = json_decode($info['discount_percent'],true);
        if($match[1] == "Server") $discountInfo['servers'][$match[3]] = $text;
        elseif($match[1] == "Plan") $discountInfo['plans'][$match[3]] = $text;
        elseif($match[1] == "Normal") $discountInfo['normal'] = $text;
        $text = json_encode($discountInfo);
        
        sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
        
        $stmt = $connection->prepare("UPDATE `users` SET `discount_percent` = ? WHERE `userid` = ?");
        $stmt->bind_param("si", $text, $match[2]);
        $stmt->execute();
        $stmt->close();
        sendMessage(str_replace("AGENT-NAME", $userName, $mainValues['agent_discount_settings']), getAgentDiscounts($match[2]));
        setUser();
    }else sendMessage($mainValues['send_only_number']);
}
if(preg_match('/^edit(RewaredTime|cartToCartAutoAcceptTime)/', $data, $match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    if($match[1] == "RewaredTime") $txt = "🙃 | لطفا زمان تأخیر در ارسال گزارش رو به ساعت وارد کن\n\nنکته: هر n ساعت گزارش به ربات ارسال میشه! ";
    else $txt = "لطفا زمان مورد نظر را به دقیقه وارد کنید";
    
    sendMessage($txt,$cancelKey);
    setUser($data);
}
if($data=="userReports" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("🙃 | لطفا آیدی عددی کاربر رو وارد کن",$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "userReports" && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(is_numeric($text)){
        sendMessage($mainValues['please_wait_message'],$removeKeyboard);
        $keys = getUserInfoKeys($text);
        if($keys != null){
            sendMessage("اطلاعات کاربر <a href='tg://user?id=$text'>$fullName</a>",$keys,"html");
            setUser();
        }else sendMessage("کاربری با این آیدی یافت نشد");
    }else{
        sendMessage("😡|لطفا فقط عدد ارسال کن");
    }
}


// --- User quick actions (from user report panel)
function renderUserInfoTitle($uid){
    global $connection;
    $detail = bot('getChat',['chat_id'=>$uid])->result;
    $fullName = trim(($detail->first_name??'') . " " . ($detail->last_name??''));
    if($fullName == '') $fullName = 'کاربر';
    $txt = "اطلاعات کاربر <a href='tg://user?id=$uid'>$fullName</a>";

    $stmt = $connection->prepare("SELECT `approval_status`,`approval_inviter_input`,`approval_inviter_userid`,`approval_inviter_username` FROM `users` WHERE `userid`=? LIMIT 1");
    $stmt->bind_param("i", $uid);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();
    if($res && $res->num_rows > 0){
        $u = $res->fetch_assoc();
        $meta = approvalGetStatusMeta($u['approval_status'] ?? 'none');
        if(!empty($meta['note'])) $txt .= "

" . $meta['note'];
        $inviterTxt = trim((string)($u['approval_inviter_input'] ?? ''));
        if($inviterTxt === '' && !empty($u['approval_inviter_userid'])){
            $inviterUsername = trim((string)($u['approval_inviter_username'] ?? ''));
            $inviterTxt = $inviterUsername !== '' ? ('@' . $inviterUsername) : (string)((int)$u['approval_inviter_userid']);
        }
        if($inviterTxt !== ''){
            $txt .= "
👥 معرف: <code>" . htmlspecialchars($inviterTxt, ENT_QUOTES, 'UTF-8') . "</code>";
        }
    }
    return $txt;
}
function refreshUserInfoPanel($uid, $msgId=null){
    global $message_id;
    $msgId = $msgId ?? $message_id;
    $keys = getUserInfoKeys($uid);
    if($keys != null){
        smartSendOrEdit($msgId, renderUserInfoTitle($uid), $keys, "HTML");
    }else{
        alert("کاربر یافت نشد");
    }
}

if(preg_match('/^uRefresh(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = (int)$match[1];
    refreshUserInfoPanel($uid, $message_id);
}

// Keep each confirmation private, short-lived and scoped to the reviewing admin.
function deltaApproveRejectedBatch($action, $token){
    global $connection, $from_id;
    $by = (int)$from_id;
    $key = 'bulkApprove_'.$by;
    $back = ['inline_keyboard'=>[[['text'=>'🔙 بازگشت','callback_data'=>'approvalRejectedUsers']]]];
    $expired = ['این تأیید معتبر نیست یا زمانش تمام شده. دوباره از فهرست شروع کن.', $back];
    $now = time();
    if($action !== 'start'){
        $raw = getSettingValue($key, '');
        $state = json_decode($raw, true);
        if(!$token || ($state['expires']??0)<$now || !hash_equals($state['token']??'', $token)
            || ($action !== 'cancel' && $action !== ($state['next']??''))) return $expired;
        // Consume once, even when two callbacks arrive together.
        $stmt = $connection->prepare("DELETE FROM setting WHERE type=? AND BINARY value=?");
        $stmt->bind_param('ss', $key, $raw);
        $stmt->execute();
        $used = $stmt->affected_rows;
        $stmt->close();
        if($used !== 1) return $expired;
        if($action === 'cancel') return ['❌ لیست کاربران رد شده', approvalGetManageListKeys('rejected', 0)];
    }
    $apply = $action === 'apply';
    if($apply && !$connection->begin_transaction()) throw new RuntimeException('begin approval');
    try{
        $result = $connection->query("SELECT userid, approval_updated_at FROM users WHERE approval_status='rejected' ORDER BY userid".($apply?' FOR UPDATE':''));
        if(!$result) throw new RuntimeException('read approvals');
        $ids = [];
        $hash = hash_init('sha256');
        while($row = $result->fetch_row()){
            $ids[] = (int)$row[0];
            hash_update($hash, $row[0].':'.$row[1].';');
        }
        $digest = hash_final($hash);
        $count = count($ids);
        if(!$count || ($action !== 'start' && $digest !== $state['digest'])){
            if($apply) $connection->rollback();
            return [$count?'فهرست تغییر کرده. دوباره تعداد کاربران رو بررسی کن.':'کاربر ردشده‌ای وجود ندارد.', $back];
        }
        if($apply){
            $total = 0;
            foreach(array_chunk($ids, 500) as $batch){
                $sql = "UPDATE users SET approval_status='approved', approval_updated_at=?, approval_by=?, step='none', temp=''
                        WHERE approval_status='rejected' AND userid IN (".implode(',', $batch).")";
                $stmt = $connection->prepare($sql);
                $stmt->bind_param('ii', $now, $by);
                if(!$stmt->execute()) throw new RuntimeException('approve batch');
                $total += $stmt->affected_rows;
                $stmt->close();
            }
            if($total !== $count || !$connection->commit()) throw new RuntimeException('commit approval');
            return ["✅ دسترسی $total کاربر ردشده به ربات تأیید شد.", $back];
        }
    }catch(Throwable $e){
        if($apply) $connection->rollback();
        throw $e;
    }
    $next = $action === 'start' ? 'confirm' : 'apply';
    $nonce = bin2hex(random_bytes(12));
    upsertSettingValue($key, json_encode(['next'=>$next,'token'=>$nonce,'digest'=>$digest,'expires'=>$now+300]));
    $first = $next === 'confirm';
    return [
        $first ? "مرحله 1 از 2\nمی‌خوای دسترسی همهٔ $count کاربر ردشده رو تأیید کنی؟"
               : "مرحله 2 از 2\nبا تأیید نهایی، هر $count کاربر ردشده دوباره مجاز به استفاده از ربات می‌شن.",
        ['inline_keyboard'=>[
            [['text'=>$first?'✅ تأیید مرحله اول':'✅ تأیید نهایی و قبول همه','callback_data'=>"bulkApprove:$next:$nonce"]],
            [['text'=>'❌ لغو','callback_data'=>"bulkApprove:cancel:$nonce"]]
        ]]
    ];
}

if(preg_match('/^bulkApprove:(start|confirm|apply|cancel)(?::([a-f0-9]{24}))?$/D', (string)$data, $bulk)){
    if(!empty($isChildBot) || (int)$from_id<=0 || (int)$chat_id!==(int)$from_id ||
       ($from_id != $admin && empty($userInfo['isAdmin']))){
        alert('دسترسی ندارید.', true);
        exit;
    }
    try{
        [$notice, $keyboard] = deltaApproveRejectedBatch($bulk[1], $bulk[2]??'');
    }catch(Throwable $e){
        error_log('Bulk approval failed: '.$e->getMessage());
        $notice = 'خطا در تأیید گروهی. فهرست کاربران ردشده رو بررسی کن.';
        $keyboard = ['inline_keyboard'=>[[['text'=>'🔙 بازگشت','callback_data'=>'approvalRejectedUsers']]]];
    }
    smartSendOrEdit($message_id, $notice, $keyboard);
    exit;
}

if($data == 'approvalAcceptedUsers' && ($from_id == $admin || $userInfo['isAdmin'] == true) && empty($isChildBot)){
    smartSendOrEdit($message_id, '✅ لیست کاربران قبول شده', approvalGetManageListKeys('approved', 0));
}
if($data == 'approvalRejectedUsers' && ($from_id == $admin || $userInfo['isAdmin'] == true) && empty($isChildBot)){
    smartSendOrEdit($message_id, '❌ لیست کاربران رد شده', approvalGetManageListKeys('rejected', 0));
}
if(preg_match('/^approvalUsersList_(approved|rejected)_(\d+)$/', $data, $mList) && ($from_id == $admin || $userInfo['isAdmin'] == true) && empty($isChildBot)){
    $status = $mList[1];
    $page = (int)$mList[2];
    smartSendOrEdit($message_id, ($status === 'approved' ? '✅' : '❌') . ' لیست ' . approvalGetStatusTitle($status), approvalGetManageListKeys($status, $page));
}
if(preg_match('/^approvalUserInfo_(\d+)_(approved|rejected)_(\d+)$/', $data, $mUi) && ($from_id == $admin || $userInfo['isAdmin'] == true) && empty($isChildBot)){
    $uid = (int)$mUi[1];
    $status = $mUi[2];
    $page = (int)$mUi[3];
    $keys = getUserInfoKeys($uid, 'approvalUsersList_' . $status . '_' . $page);
    if($keys != null){
        smartSendOrEdit($message_id, renderUserInfoTitle($uid), $keys, 'HTML');
    }else{
        alert('کاربر یافت نشد', true);
    }
}
if(preg_match('/^uToggleApproval_(\d+)_(approved|rejected)_(.*)$/', $data, $mToggle) && ($from_id == $admin || $userInfo['isAdmin'] == true) && empty($isChildBot)){
    $uid = (int)$mToggle[1];
    $newStatus = $mToggle[2];
    $back = $mToggle[3] !== '' ? $mToggle[3] : 'managePanel';
    approvalSetDecision($uid, $newStatus, $from_id);
    if($newStatus === 'approved'){
        sendMessage('دسترسی شما به ربات آزاد شد✅', approvalGetMainKeysForUser($uid), null, $uid);
        alert('دسترسی کاربر آزاد شد');
    }else{
        sendMessage('شما حق استفاده از ربات را ندارید', null, null, $uid);
        alert('دسترسی کاربر قطع شد');
    }
    $keys = getUserInfoKeys($uid, $back);
    if($keys != null){
        smartSendOrEdit($message_id, renderUserInfoTitle($uid), $keys, 'HTML');
    }
}


function canManageUserConfigPanel(){
    global $from_id, $admin, $userInfo, $isChildBot, $childBotRow;
    if($from_id == $admin || (($userInfo['isAdmin'] ?? false) == true)) return true;
    if(!empty($isChildBot) && is_array($childBotRow)){
        if($from_id == (int)($childBotRow['admin_userid'] ?? 0)) return true;
        if($from_id == (int)($childBotRow['owner_userid'] ?? 0)) return true;
    }
    return false;
}

function renderUserConfigsPanelTitle($uid){
    global $isChildBot, $connection;
    // In reseller/child bots, Telegram getChat can fail for customers and make the panel look frozen.
    // Keep this screen DB-only and lightweight.
    if(!empty($isChildBot)){
        $name = 'کاربر';
        $stmt = $connection->prepare("SELECT `name` FROM `users` WHERE `userid`=? LIMIT 1");
        if($stmt){
            $stmt->bind_param('i', $uid);
            $stmt->execute();
            $r = $stmt->get_result();
            if($r && $r->num_rows){
                $row = $r->fetch_assoc();
                if(trim((string)($row['name'] ?? '')) !== '') $name = trim((string)$row['name']);
            }
            $stmt->close();
        }
        return "اطلاعات کاربر <code>{$uid}</code> - " . htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    return renderUserInfoTitle($uid);
}

if(preg_match('/^uConfigsFile(\d+)$/',$data,$match)){
    if(!canManageUserConfigPanel() || (int)$from_id<=0 || (int)$chat_id!==(int)$from_id){
        answerQuery('این فایل فقط در گفتگوی خصوصی مدیر قابل دریافت است.',true);
        exit;
    }
    answerQuery('در حال آماده‌سازی فایل…');
    try{
        deltaSendUserConfigExport((int)$match[1],(int)$from_id);
    }catch(Throwable $e){
        // Do not log raw configuration links, credentials, or database rows.
        error_log('Delta user config export failed');
        sendMessage('⚠️ آماده‌سازی یا ارسال فایل انجام نشد. دوباره تلاش کنید.',null,'HTML',$from_id);
    }
    exit;
}

if(preg_match('/^uConfigsSearch(\d+)/',$data,$match)){
    answerQuery();
    if(!canManageUserConfigPanel()){
        alert('⛔️ دسترسی مدیریت این کاربر برای این ربات شناسایی نشد', true);
        exit;
    }
    $uid = (int)$match[1];
    delMessage();
    sendMessage("🔎 عبارت جستجو را ارسال کنید (داخل عنوان/Remark کانفیگ‌ها)", $cancelKey);
    setUser("uSearchUserConfigs_$uid","step");
}

if(preg_match('/^uConfigs(\d+)_(\d+)/',$data,$match)){
    // Always answer this callback first; otherwise in reseller bots Telegram keeps spinning and looks like the bot is frozen.
    answerQuery();
    if(!canManageUserConfigPanel()){
        alert('⛔️ دسترسی مدیریت این کاربر برای این ربات شناسایی نشد', true);
        exit;
    }
    $uid = (int)$match[1];
    $offset = (int)$match[2];
    $keys = getUserConfigsListKeys($uid, $offset);
    $title = renderUserConfigsPanelTitle($uid) . "\n\n🔎 لیست کانفیگ‌ها:";
    // In child/reseller bots, editMessageText may fail silently on some Telegram clients.
    // Send a fresh panel instead of relying on edit so the reseller always sees the configs.
    if(!empty($GLOBALS['isChildBot'])){
        sendMessage($title, $keys, "HTML", $chat_id);
    }else{
        smartSendOrEdit($message_id, $title, $keys, "HTML");
    }
}


if(preg_match('/^uSearchUserConfigs_(\d+)$/', $userInfo['step'] ?? '', $match) && isset($update->message->text) && empty($data) && $text != $buttonValues['cancel'] && trim((string)$text)!=='/start' && canManageUserConfigPanel()){
    $uid = (int)$match[1];
    setUser('none','step');$userInfo['step']='none';
    try{
        sendMessage(renderUserConfigsPanelTitle($uid) . "\n\n🔎 نتیجه جستجو برای: <code>" . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>", getUserConfigsSearchResultKeys($uid, $text), "HTML");
    }catch(Throwable $e){error_log('Delta user config search failed: '.(int)$e->getCode());sendMessage('⚠️ جستجو انجام نشد.',getAdminKeys());}
    exit;
}

if($data == 'adminSearchConfig' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("🔎 نام/Remark کانفیگ را ارسال کنید تا اشتراک کاربر پیدا شود.", $cancelKey);
    setUser('adminSearchConfig', 'step');
}

if(($userInfo['step'] ?? '') == 'adminSearchConfig' && isset($update->message->text) && empty($data) && $text != $buttonValues['cancel'] && trim((string)$text)!=='/start' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    // Consume this read-only flow before doing any SQL or remote panel request.
    // A failed search must not leave the admin stuck on the same step.
    setUser('none','step');
    $userInfo['step']='none';
    $q = trim((string)$text);
    if($q===''){sendMessage('نام اشتراک را وارد کنید.',getAdminKeys());exit;}
    try{
    $stmt = $connection->prepare("SELECT o.`id`,o.`userid`,COALESCE(NULLIF(CONVERT(o.`delta_display_name` USING utf8mb4) COLLATE utf8mb4_unicode_ci,''),CONVERT(o.`remark` USING utf8mb4) COLLATE utf8mb4_unicode_ci) AS `remark`,o.`amount`,s.`title` AS `server_title` FROM `orders_list` o LEFT JOIN `server_info` s ON o.`server_id`=s.`id` WHERE CONCAT_WS(' ',CONVERT(o.`remark` USING utf8mb4) COLLATE utf8mb4_unicode_ci,CONVERT(o.`delta_display_name` USING utf8mb4) COLLATE utf8mb4_unicode_ci) LIKE CONVERT(CONCAT('%', ?, '%') USING utf8mb4) COLLATE utf8mb4_unicode_ci ORDER BY o.`id` DESC LIMIT 20");
    if(!$stmt)throw new RuntimeException('search prepare failed');
    $stmt->bind_param('s', $q);
    if(!$stmt->execute())throw new RuntimeException('search execute failed');
    $res = $stmt->get_result();
    $stmt->close();
    if(!$res || $res->num_rows == 0){
        sendMessage($mainValues['no_order_found'], getAdminKeys());
    }elseif($res->num_rows == 1){
        $oid = (int)$res->fetch_assoc()['id'];
        $keys = getUserOrderDetailKeys($oid, 0);
        if($keys == null) sendMessage($mainValues['no_order_found'], getAdminKeys());
        else sendMessage($keys['msg'], $keys['keyboard'], 'HTML');
    }else{
        $rows = [];
        while($row = $res->fetch_assoc()){
            $oid = (int)$row['id'];
            $uid = (int)$row['userid'];
            $remark = trim((string)($row['remark'] ?? 'بدون عنوان'));
            if(mb_strlen($remark, 'UTF-8') > 28) $remark = mb_substr($remark, 0, 28, 'UTF-8') . '…';
            $srv = trim((string)($row['server_title'] ?? '')) ?: 'سرور';
            $rows[] = [[ 'text'=>"#$oid | $uid | $remark", 'callback_data'=>"userOrderDetails{$oid}_0" ]];
        }
        $rows[] = [[ 'text'=>'🔙 برگشت', 'callback_data'=>'managePanel' ]];
        sendMessage("🔎 چند کانفیگ پیدا شد؛ یکی را انتخاب کنید:", json_encode(['inline_keyboard'=>$rows], 488));
    }
    }catch(Throwable $e){
        error_log('Delta admin config search failed: '.get_class($e).' code '.(int)$e->getCode());
        sendMessage('⚠️ جستجوی اشتراک انجام نشد. دوباره از منوی مدیریت وارد جستجو شوید.',getAdminKeys());
    }
    exit;
}

if(preg_match('/^uIncWallet(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage($mainValues['enter_increase_amount'],$cancelKey);
    setUser("increaseWalletUserPanel" . $match[1]);
}
if(preg_match('/^uDecWallet(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage($mainValues['enter_decrease_amount'],$cancelKey);
    setUser("decreaseWalletUserPanel" . $match[1]);
}
if(preg_match('/^increaseWalletUserPanel(\d+)/',$userInfo['step'], $match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(is_numeric($text)){
        $uid = (int)$match[1];
        $stmt = $connection->prepare("UPDATE `users` SET `wallet` = `wallet` + ? WHERE `userid` = ?");
        $stmt->bind_param("ii", $text, $uid);
        $stmt->execute();
        $stmt->close();

        sendMessage("✅ مبلغ " . number_format($text). " تومان به کیف پول شما اضافه شد", null, null, $uid);
        sendMessage("✅ انجام شد",$removeKeyboard);
        setUser();
        sendMessage(renderUserInfoTitle($uid), getUserInfoKeys($uid), "HTML");
    }else sendMessage($mainValues['send_only_number']);
}
if(preg_match('/^decreaseWalletUserPanel(\d+)/',$userInfo['step'], $match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(is_numeric($text)){
        $uid = (int)$match[1];
        $stmt = $connection->prepare("UPDATE `users` SET `wallet` = `wallet` - ? WHERE `userid` = ?");
        $stmt->bind_param("ii", $text, $uid);
        $stmt->execute();
        $stmt->close();

        sendMessage(str_replace("AMOUNT", number_format($text), $mainValues['amount_decreased_from_your_wallet']), null, null, $uid);
        sendMessage("✅ انجام شد",$removeKeyboard);
        setUser();
        sendMessage(renderUserInfoTitle($uid), getUserInfoKeys($uid), "HTML");
    }else sendMessage($mainValues['send_only_number']);
}

if(preg_match('/^uBan(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = (int)$match[1];
    $stmt = $connection->prepare("UPDATE `users` SET `step`='banned' WHERE `userid`=?");
    $stmt->bind_param("i",$uid);
    $stmt->execute();
    $stmt->close();
    alert("⛔️ مسدود شد");
    refreshUserInfoPanel($uid, $message_id);
}
if(preg_match('/^uUnban(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = (int)$match[1];
    $stmt = $connection->prepare("UPDATE `users` SET `step`='none' WHERE `userid`=? AND `step`='banned'");
    $stmt->bind_param("i",$uid);
    $stmt->execute();
    $stmt->close();
    alert("🔓 آزاد شد");
    refreshUserInfoPanel($uid, $message_id);
}
if(preg_match('/^uPm(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("✉️ پیام را ارسال کنید",$cancelKey);
    setUser("uPmSendPanel" . $match[1]);
}
if(preg_match('/^uPmSendPanel(\d+)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(!isset($update->message->text)){
        sendMessage("لطفا فقط متن ارسال کنید");
        exit();
    }
    $uid = (int)$match[1];
    sendMessage($text,null,null,$uid);
    setUser();
    sendMessage("✅ ارسال شد",$removeKeyboard);
    sendMessage(renderUserInfoTitle($uid), getUserInfoKeys($uid), "HTML");
}
if(preg_match('/^uReset(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = (int)$match[1];
    $stmt = $connection->prepare("UPDATE `users` SET `wallet`=0 WHERE `userid`=?");
    $stmt->bind_param("i",$uid);
    $stmt->execute();
    $stmt->close();
    alert("♻️ موجودی صفر شد");
    refreshUserInfoPanel($uid, $message_id);
}
if(preg_match('/^uOrders(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid = (int)$match[1];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `userid`=? ORDER BY `id` DESC LIMIT 10");
    $stmt->bind_param("i",$uid);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();
    if($res->num_rows==0){
        alert("سفارشی یافت نشد");
    }else{
        $out="🧾 10 سفارش آخر:\n\n";
        while($row=$res->fetch_assoc()){
            $out .= "• #" . $row['id'] . " | " . number_format($row['amount']) . " تومان | " . jdate("Y/m/d H:i", $row['date']) . "\n";
        }
        sendMessage($out);
    }
}
if(preg_match('/^uDiscount(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("🎯 درصد تخفیف را ارسال کنید (0 تا 100)",$cancelKey);
    setUser("uDiscountSetPanel" . $match[1]);
}
if(preg_match('/^uDiscountSetPanel(\d+)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(!is_numeric($text) || $text<0 || $text>100){
        sendMessage("عدد بین 0 تا 100 ارسال کنید");
        exit();
    }
    $uid=(int)$match[1];
    upsertSettingValue("USER_DISCOUNT_" . $uid, $text);
    setUser();
    sendMessage("✅ ذخیره شد",$removeKeyboard);
    sendMessage(renderUserInfoTitle($uid), getUserInfoKeys($uid), "HTML");
}
if(preg_match('/^uTestLimit(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("🧪 محدودیت تست را ارسال کنید (مثلا 0=غیرفعال)",$cancelKey);
    setUser("uTestLimitSetPanel" . $match[1]);
}
if(preg_match('/^uTestLimitSetPanel(\d+)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(!is_numeric($text) || $text<0){
        sendMessage("فقط عدد 0 یا بیشتر ارسال کنید");
        exit();
    }
    $uid=(int)$match[1];
    upsertSettingValue("USER_TEST_LIMIT_" . $uid, $text);
    setUser();
    sendMessage("✅ ذخیره شد",$removeKeyboard);
    sendMessage(renderUserInfoTitle($uid), getUserInfoKeys($uid), "HTML");
}

if(preg_match('/^uAllowedServers(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    $uid=(int)$match[1];
    $current = getSettingValue("USER_ALLOWED_SERVERS_" . $uid, '');
    if(trim((string)$current) === '') $current = 'all';
    sendMessage("🖥 آیدی سرورهای مجاز این کاربر را ارسال کنید.\n\nمثال: <code>1,3,5</code>\nبرای دسترسی به همه سرورها: <code>all</code>", $cancelKey, 'HTML');
    setUser("uAllowedServersSetPanel" . $uid);
}
if(preg_match('/^uAllowedServersSetPanel(\d+)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    $uid=(int)$match[1];
    $val = trim((string)$text);
    if($val === ''){
        sendMessage("مقدار خالی مجاز نیست. برای همه سرورها بنویس all");
        exit();
    }
    if(strtolower($val) === 'all' || $val === '*'){
        upsertSettingValue("USER_ALLOWED_SERVERS_" . $uid, 'all');
    }else{
        $parts = preg_split('/[\s,،]+/', $val, -1, PREG_SPLIT_NO_EMPTY);
        $clean = [];
        foreach($parts as $p){
            if(!is_numeric($p) || (int)$p <= 0){
                sendMessage("فرمت صحیح نیست. فقط آیدی عددی سرورها را با کاما بفرست");
                exit();
            }
            $clean[] = (int)$p;
        }
        $clean = array_values(array_unique($clean));
        sort($clean);
        upsertSettingValue("USER_ALLOWED_SERVERS_" . $uid, implode(',', $clean));
    }
    setUser();
    sendMessage("✅ ذخیره شد",$removeKeyboard);
    sendMessage(renderUserInfoTitle($uid), getUserInfoKeys($uid), "HTML");
}
if(preg_match('/^uBuyLimit(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("📦 سقف خرید این کاربر را به گیگ ارسال کنید.\n\nبرای نامحدود کردن: <code>all</code>", $cancelKey, 'HTML');
    setUser("uBuyLimitSetPanel" . $match[1]);
}
if(preg_match('/^uBuyLimitSetPanel(\d+)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    $uid=(int)$match[1];
    $val = trim((string)$text);
    if(strtolower($val) === 'all' || $val === '*'){
        try{clearUserQuotaSettings($uid);}catch(Throwable $e){sendMessage($e->getMessage());exit;}
    }elseif(!is_numeric($val) || (int)$val < 0){
        sendMessage("فقط عدد 0 یا بیشتر بفرست، یا all برای نامحدود");
        exit();
    }else{
        try{deltaQuotaAdmin($uid,'set',(int)$val);}catch(Throwable $e){sendMessage($e->getMessage());exit;}
    }
    setUser();
    sendMessage("✅ ذخیره شد",$removeKeyboard);
    sendMessage(renderUserInfoTitle($uid), getUserInfoKeys($uid), "HTML");
}
if(preg_match('/^uAuto(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid=(int)$match[1];
    $newPolicy = deltaAutoApprovePolicy($uid)==='never'?'normal':'never';
    deltaSetAutoApprovePolicy($uid,$newPolicy);
    alert($newPolicy==='never'?"✅ تأیید خودکار این کاربر بسته شد":"✅ کاربر به حالت عادی برگشت");
    refreshUserInfoPanel($uid, $message_id);
}


if($data=="inviteSetting" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_AMOUNT'");
    $stmt->execute();
    $inviteAmount = number_format($stmt->get_result()->fetch_assoc()['value']??0) . " تومان";
    $stmt->close();
    setUser();
    $keys = json_encode(['inline_keyboard'=>[
        [['text'=>"❗️بنر دعوت",'callback_data'=>"inviteBanner"]],
        [
            ['text'=>$inviteAmount,'callback_data'=>"editInviteAmount"],
            ['text'=>"مقدار پورسانت",'callback_data'=>"deltach"]
            ],
        [
            ['text'=>$buttonValues['back_button'],'callback_data'=>"botSettings"]
            ],
        ]]); 
    $res = smartSendOrEdit($message_id,"✅ تنظیمات بازاریابی",$keys);
    if(!$res->ok){
        delMessage();
        sendMessage("✅ تنظیمات بازاریابی",$keys);
    }
} 
if($data=="inviteBanner" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_TEXT'");
    $stmt->execute();
    $inviteText = $stmt->get_result()->fetch_assoc()['value'];
    $inviteText = $inviteText != null?json_decode($inviteText,true):array('type'=>'text');
    $stmt->close();
    $keys = json_encode(['inline_keyboard'=>[
        [['text'=>"ویرایش",'callback_data'=>'editInviteBannerText']],
        [['text'=>$buttonValues['back_button'],'callback_data'=>'inviteSetting']]
        ]]);
    if($inviteText['type'] == "text"){
        smartSendOrEdit($message_id,"بنر فعلی: \n" . $inviteText['text'],$keys);
    }else{
        delMessage();
        $res = sendPhoto($inviteText['file_id'], $inviteText['caption'], $keys,null);
        if(!$res->ok){
            sendMessage("تصویر فعلی یافت نشد، لطفا اقدام به ویرایش بنر کنید",$keys);
        }
    }
    setUser();
}
if($data=="editInviteBannerText" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("🤖 | لطفا بنر جدید را بفرستید از متن  LINK برای نمایش لینک دعوت استفاده کنید)",$cancelKey);
    setUser($data);
}
if($userInfo['step']=="editInviteBannerText" && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    $data = array();
    if(isset($update->message->photo)){
        $data['type'] = 'photo';
        $data['caption'] = $caption;
        $data['file_id'] = $fileid;
    }
    elseif(isset($update->message->text)){
        $data['type'] = 'text';
        $data['text'] = $text;
    }else{
        sendMessage("🥺 | بنر ارسال شده پشتیبانی نمی شود");
        exit();
    }
    
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_TEXT'");
    $stmt->execute();
    $checkExist = $stmt->get_result();
    $stmt->close();
    $data = json_encode($data);
    if($checkExist->num_rows > 0){
        $stmt = $connection->prepare("UPDATE `setting` SET `value` = ? WHERE `type` = 'INVITE_BANNER_TEXT'");
        $stmt->bind_param("s", $data);
        $stmt->execute();
        $checkExist = $stmt->get_result();
        $stmt->close();
    }else{
        $stmt = $connection->prepare("INSERT INTO `setting` (`value`, `type`) VALUES (?, 'INVITE_BANNER_TEXT')");
        $stmt->bind_param("s", $data);
        $stmt->execute();
        $checkExist = $stmt->get_result();
        $stmt->close();
    }
    
    sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
    $keys = json_encode(['inline_keyboard'=>[
        [['text'=>"ویرایش",'callback_data'=>'editInviteBannerText']],
        [['text'=>$buttonValues['back_button'],'callback_data'=>'inviteSetting']]
        ]]);
    if(isset($update->message->text)){
        sendMessage("بنر فعلی: \n" . $text,$keys);
    }else{
        sendPhoto($fileid, $caption, $keys);
    }
    setUser();
}
if($data=="editInviteAmount" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("لطفا مبلغ پورسانت رو به تومان وارد کن",$cancelKey);
    setUser($data);
} 
if($userInfo['step'] == "editInviteAmount" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(is_numeric($text)){
        $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_AMOUNT'");
        $stmt->execute();
        $checkExist = $stmt->get_result();
        $stmt->close();
        
        if($checkExist->num_rows > 0){
            $stmt = $connection->prepare("UPDATE `setting` SET `value` = ? WHERE `type` = 'INVITE_BANNER_AMOUNT'");
            $stmt->bind_param("s", $text);
            $stmt->execute();
            $checkExist = $stmt->get_result();
            $stmt->close();
        }else{
            $stmt = $connection->prepare("INSERT INTO `setting` (`value`, `type`) VALUES (?, 'INVITE_BANNER_AMOUNT')");
            $stmt->bind_param("s", $text);
            $stmt->execute();
            $checkExist = $stmt->get_result();
            $stmt->close();
        }
        sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
        
        $keys = json_encode(['inline_keyboard'=>[
            [['text'=>"❗️بنر دعوت",'callback_data'=>"inviteBanner"]],
            [
                ['text'=>number_format($text) . " تومان",'callback_data'=>"editInviteAmount"],
                ['text'=>"مقدار پورسانت",'callback_data'=>"deltach"]
                ], 
            [
                ['text'=>$buttonValues['back_button'],'callback_data'=>"botSettings"]
                ],
            ]]); 
        sendMessage("✅ تنظیمات بازاریابی",$keys);
        setUser();
    }else sendMessage($mainValues['send_only_number']);
}
if(preg_match('/^edit(RewaredTime|cartToCartAutoAcceptTime)/', $userInfo['step'], $match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(!is_numeric($text)){
        sendMessage("لطفا عدد بفرستید");
        exit();
    }
    elseif($text <0 ){
        sendMessage("مقدار وارد شده معتبر نیست");
        exit();
    }
    
    setSettings(lcfirst($match[1]), $text);
    sendMessage($mainValues['change_bot_settings_message'],getBotSettingKeys());
    setUser();
    exit();
}
if($data=="inviteFriends"){
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_TEXT'");
    $stmt->execute();
    $inviteText = $stmt->get_result()->fetch_assoc()['value'];
    if($inviteText != null){
        delMessage();
        $inviteText = json_decode($inviteText,true);
    
        $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_AMOUNT'");
        $stmt->execute();
        $inviteAmount = number_format($stmt->get_result()->fetch_assoc()['value']??0) . " تومان";
        $stmt->close();
        
        $getBotInfo = json_decode(file_get_contents("http://api.telegram.org/bot" . $botToken . "/getMe"),true);
        $botId = $getBotInfo['result']['username'];
        
        $link = "t.me/$botId?start=" . $from_id;
        if($inviteText['type'] == "text"){
            $txt = str_replace('LINK',"<code>$link</code>",$inviteText['text']);
            $res = sendMessage($txt,null,"HTML");
        } 
        else{
            $txt = str_replace('LINK',"$link",$inviteText['caption']);
            $res = sendPhoto($inviteText['file_id'],$txt,null,"HTML");
        }
        $msgId = $res->result->message_id;
        sendMessage("با لینک بالا دوستاتو به ربات دعوت کن و با هر خرید $inviteAmount بدست بیار",json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]]]),null,null,$msgId);
    }
    else alert("این قسمت غیر فعال است");
}
if($data==='deltaMyServices' && empty($isChildBot)){
    if(($botState['sellState']??'on')!=='on' && $from_id!=$admin){
        answerQuery('نمایش سرویس‌ها در حال حاضر غیرفعال است.',true);
        exit;
    }
    setUser();
    $rows=deltaMyServicesRows($buttonValues,$botState,$userInfo);
    deltaApplyInlineButtonStyles($rows);
    smartSendOrEdit($message_id,"📦 سرویس‌های من\n\nکدوم سرویس‌ها رو می‌خوای ببینی؟",json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE));
    exit;
}
if($data==='deltaConfigShop' && empty($isChildBot)){
    setUser();
    $rows=deltaConfigShopRows($buttonValues,$botState,$userInfo,$from_id==$admin||!empty($userInfo['isAdmin']));
    deltaApplyInlineButtonStyles($rows);
    smartSendOrEdit($message_id,"🌐 خدمات کانفیگ تمامی سیستم‌عامل‌ها\n\nلطفاً گزینه موردنظر را انتخاب کنید:",json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE));
    exit;
}
if($data=="myInfo"){
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `userid` = ?");
    $stmt->bind_param("i", $from_id);
    $stmt->execute();
    $totalBuys = $stmt->get_result()->num_rows;
    $stmt->close();

    $myWallet = number_format($userInfo['wallet']) . " تومان";
    $myBoughtVolume = getUserQuotaUsedVolume($from_id);
    $myBuyLimit = getUserBuyVolumeLimit($from_id);
    $myRemainVolume = getUserRemainingBuyVolume($from_id);

    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>empty($isChildBot)?$buttonValues['increase_wallet']:"شارژ کیف پول 💰",'callback_data'=>"increaseMyWallet"]
        ],
        ...((empty($isChildBot)&&($botState['pendingOrdersState']??'off')==='on')?[
            [['text'=>'⏳ سفارش‌های در حال انتظار','callback_data'=>'deltaPendingOrders']]
        ]:[]),
        [
            ['text'=>"⚙️ تنظیمات شخصی",'callback_data'=>"myPersonalSettings"]
        ],
        [
            ['text'=>$buttonValues['back_button'],'callback_data'=>"mainMenu"]
        ]
    ]],JSON_UNESCAPED_UNICODE);
    $limitText = ($myBuyLimit === null ? 'نامحدود' : ($myBuyLimit . ' گیگ'));
    $remainText = ($myRemainVolume === null ? 'نامحدود' : ($myRemainVolume . ' گیگ'));
    $resellerBotQuotaExtra = '';
    if(!empty($isChildBot) && (int)$from_id === (int)$admin){
        $botQuota = getCurrentResellerBotQuotaSummary();
        if($botQuota){
            $botLimitText = $botQuota['limit'] === null ? 'نامحدود' : ($botQuota['limit'] . ' گیگ');
            $botRemainText = $botQuota['remain'] === null ? 'نامحدود' : ($botQuota['remain'] . ' گیگ');
            $resellerBotQuotaExtra = "
🤖 محدودیت این ربات:
📦 مصرف ربات: <code> {$botQuota['used']} گیگ </code>
📏 سقف ربات: <code> {$botLimitText} </code>
📉 باقیمانده ربات: <code> {$botRemainText} </code>
";
        }
    }
    smartSendOrEdit($message_id, "
💞 اطلاعات حساب شما:

🔰 شناسه کاربری: <code> $from_id </code>
🍄 یوزرنیم: <code> @$username </code>
👤 اسم:  <code> $first_name </code>
💰 موجودی: <code> $myWallet </code>
📦 مصرف سهمیه: <code> {$myBoughtVolume} گیگ </code>
📏 سقف خرید: <code> {$limitText} </code>
📉 باقیمانده سقف خرید: <code> {$remainText} </code>{$resellerBotQuotaExtra}

☑️ کل سرویس ها : <code> $totalBuys </code> عدد
⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
",$keys,"html");
    exit;
}
if($data==='myPersonalSettings'){
    smartSendOrEdit($message_id,"⚙️ تنظیمات شخصی\n\nهر گزینه را می‌توانید جداگانه روشن یا خاموش کنید.",getMyPersonalSettingsKeys($from_id));
    exit;
}
if($data==='myToggleRenewSuggestion' || $data==='myToggleExpiryAlerts'){
    if($data==='myToggleRenewSuggestion'&&!deltaPgRenewSuggestionAllowed($botState)){
        alert('پیشنهاد تمدید توسط مدیریت غیرفعال است.',true);
        smartSendOrEdit($message_id,"⚙️ تنظیمات شخصی",getMyPersonalSettingsKeys($from_id));
        exit;
    }
    $column=$data==='myToggleRenewSuggestion'?'pg_renew_suggestion':'pg_expiry_alerts';
    $label=$data==='myToggleRenewSuggestion'?'پیشنهاد تمدید':'گزارش پایان و حذف ۳روزه';
    $sql="UPDATE `users` SET `{$column}`=IF(COALESCE(`{$column}`,1)=1,0,1) WHERE `userid`=?";
    $stmt=$connection->prepare($sql);
    $stmt->bind_param('i',$from_id);
    $stmt->execute();
    $stmt->close();
    $stmt=$connection->prepare("SELECT COALESCE(`{$column}`,1) AS state FROM `users` WHERE `userid`=? LIMIT 1");
    $stmt->bind_param('i',$from_id);
    $stmt->execute();
    $state=(int)($stmt->get_result()->fetch_assoc()['state'] ?? 1);
    $stmt->close();
    $stateText=$state===1?'روشن':'خاموش';
    $safeName=htmlspecialchars((string)$first_name,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $safeUsername=htmlspecialchars((string)$username,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    sendToAdmins("⚙️ تغییر تنظیمات شخصی کاربر\n\n👤 نام: <code>{$safeName}</code>\n🍄 یوزرنیم: <code>@{$safeUsername}</code>\n🆔 آیدی عددی: <code>{$from_id}</code>\n🔧 گزینه: <b>{$label}</b>\n📌 وضعیت جدید: <b>{$stateText}</b>",null,'HTML');
    smartSendOrEdit($message_id,"✅ تنظیم «{$label}» {$stateText} شد.",getMyPersonalSettingsKeys($from_id));
    exit;
}

// User-to-user wallet transfer is disabled. Only admins can transfer a user's whole wallet.
if($data==="transferMyWallet"){
    alert('انتقال موجودی فقط توسط مدیریت انجام می‌شود.',true);
    exit;
}
if(($userInfo['step'] ?? '') === 'transferMyWallet' || preg_match('/^tranfserUserAmount\d+$/',$userInfo['step'] ?? '')){
    setUser();
    sendMessage('انتقال موجودی فقط توسط مدیریت انجام می‌شود.',$removeKeyboard);
    exit;
}

if(preg_match('/^uTransferWallet(\d+)$/',$data,$m) && ($from_id == $admin || !empty($userInfo['isAdmin']))){
    $sourceUid=(int)$m[1];
    $stmt=$connection->prepare("SELECT `wallet` FROM `users` WHERE `userid`=? LIMIT 1");
    $stmt->bind_param('i',$sourceUid);
    $stmt->execute();
    $source=$stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$source){ alert('کاربر مبدا پیدا نشد',true); exit; }
    if((int)$source['wallet']<=0){ alert('موجودی کاربر مبدا صفر است',true); exit; }
    delMessage();
    sendMessage("آیدی عددی کاربر مقصد را ارسال کنید.\n\nتمام موجودی کاربر <code>{$sourceUid}</code> منتقل می‌شود.",$cancelKey,'HTML');
    setUser('adminTransferWholeWallet_'.$sourceUid);
    exit;
}
if(preg_match('/^adminTransferWholeWallet_(\d+)$/',$userInfo['step'] ?? '',$m) && $text != $buttonValues['cancel'] && ($from_id == $admin || !empty($userInfo['isAdmin']))){
    $sourceUid=(int)$m[1];
    $rawTarget=trim((string)$text);
    if(!preg_match('/^\d+$/',$rawTarget)){
        sendMessage($mainValues['send_only_number']);
        exit;
    }
    $destUid=(int)$rawTarget;
    if($destUid<=0 || $destUid===$sourceUid){
        sendMessage('آیدی مقصد معتبر نیست.');
        exit;
    }

    $connection->begin_transaction();
    try{
        $stmt=$connection->prepare("SELECT `wallet` FROM `users` WHERE `userid`=? FOR UPDATE");
        if(!$stmt) throw new Exception('خطای آماده‌سازی دیتابیس');
        $stmt->bind_param('i',$sourceUid);
        if(!$stmt->execute()) throw new Exception('خطا در خواندن کاربر مبدا');
        $source=$stmt->get_result()->fetch_assoc();
        $stmt->close();

        $stmt=$connection->prepare("SELECT `userid` FROM `users` WHERE `userid`=? FOR UPDATE");
        if(!$stmt) throw new Exception('خطای آماده‌سازی دیتابیس');
        $stmt->bind_param('i',$destUid);
        if(!$stmt->execute()) throw new Exception('خطا در خواندن کاربر مقصد');
        $dest=$stmt->get_result()->fetch_assoc();
        $stmt->close();

        if(!$source || !$dest) throw new Exception('کاربر مبدا یا مقصد پیدا نشد');
        $amount=(int)$source['wallet'];
        if($amount<=0) throw new Exception('موجودی کاربر مبدا صفر است');

        $stmt=$connection->prepare("UPDATE `users` SET `wallet`=0 WHERE `userid`=?");
        $stmt->bind_param('i',$sourceUid);
        if(!$stmt->execute()) throw new Exception('خطا در کسر موجودی مبدا');
        $stmt->close();

        $stmt=$connection->prepare("UPDATE `users` SET `wallet`=`wallet`+? WHERE `userid`=?");
        $stmt->bind_param('ii',$amount,$destUid);
        if(!$stmt->execute()) throw new Exception('خطا در افزایش موجودی مقصد');
        $stmt->close();

        $connection->commit();
        setUser();
        $formatted=number_format($amount).' تومان';
        sendMessage("✅ انتقال کل موجودی انجام شد.\n\n👤 مبدا: <code>{$sourceUid}</code>\n👤 مقصد: <code>{$destUid}</code>\n💰 مبلغ: <code>{$formatted}</code>",$removeKeyboard,'HTML');
        sendMessage("🔻 مبلغ {$formatted} از کیف پول شما توسط مدیریت به کاربر {$destUid} منتقل شد.",null,null,$sourceUid);
        sendMessage("🔺 مبلغ {$formatted} از کیف پول کاربر {$sourceUid} توسط مدیریت به کیف پول شما منتقل شد.",null,null,$destUid);
    }catch(Throwable $e){
        $connection->rollback();
        sendMessage('❌ انتقال انجام نشد: '.$e->getMessage(),$removeKeyboard,null);
    }
    exit;
}
if($data=="increaseMyWallet"){
    delMessage();
    sendMessage($mainValues['increase_wallet_prompt'] ?? "🙂 عزیزم مقدار شارژ مورد نظر خود را به تومان وارد کن (بیشتر از 5000 تومان)",$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "increaseMyWallet" && $text != $buttonValues['cancel']){
    if(!is_numeric($text)){
        sendMessage($mainValues['send_only_number']);
        exit();
    }
    elseif($text < 5000){
        sendMessage("لطفا مقداری بیشتر از 5000 وارد کن");
        exit();
    }
    sendMessage("🪄 لطفا صبور باشید ...",$removeKeyboard);
    $hash_id = RandomString();
    $stmt = $connection->prepare(deltaSupersedePendingInvoiceSql("DELETE FROM `pays` WHERE `user_id` = ? AND `type` = 'INCREASE_WALLET' AND `state` = 'pending'",!empty($isChildBot)));
    $stmt->bind_param("i", $from_id);
    $stmt->execute();
    $stmt->close();
    
    $time = time();
    $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`)
                                VALUES (?, ?, 'INCREASE_WALLET', '0', '0', '0', ?, ?, 'pending')");
    $stmt->bind_param("siii", $hash_id, $from_id, $text, $time);
    $stmt->execute();
    $stmt->close();
    
    
    $keyboard = array();
    if($botState['cartToCartState'] == "on") $keyboard[] = [['text' => $buttonValues['cart_to_cart'],  'callback_data' => "increaseWalletWithCartToCart" . $hash_id]];
    if($botState['nowPaymentWallet'] == "on") $keyboard[] = [['text' => $buttonValues['now_payment_gateway'],  'url' => $botUrl . "pay/?nowpayment&hash_id=" . $hash_id]];
    if($botState['zarinpal'] == "on") $keyboard[] = [['text' => $buttonValues['zarinpal_gateway'],  'url' => $botUrl . "pay/?zarinpal&hash_id=" . $hash_id]];
    if($botState['nextpay'] == "on") $keyboard[] = [['text' => $buttonValues['nextpay_gateway'],  'url' => $botUrl . "pay/?nextpay&hash_id=" . $hash_id]];
    if($botState['weSwapState'] == "on") $keyboard[] = [['text' => $buttonValues['weswap_gateway'],  'callback_data' => "payWithWeSwap" . $hash_id]];
    if($botState['tronWallet'] == "on") $keyboard[] = [['text' => $buttonValues['tron_gateway'],  'callback_data' => "payWithTronWallet" . $hash_id]];
    if(($botState['usdtState'] ?? 'off') == "on" && !empty($paymentKeys['usdtwallet'])) $keyboard[] = [['text' => '💵 پرداخت ارزی (USDT)', 'callback_data' => "payWithUsdt" . $hash_id]];

    $keyboard[] = [['text'=>$buttonValues['cancel'], 'callback_data'=> "mainMenu"]];

    
	$keys = json_encode(['inline_keyboard'=>$keyboard]);
    sendMessage(deltaAppendTracking("اطلاعات شارژ:\nمبلغ ". number_format($text) . " تومان\n\nلطفا روش پرداخت را انتخاب کنید",$hash_id),$keys,"HTML");
    setUser();
}
if(preg_match('/increaseWalletWithCartToCart(?<hashId>.*)/',$data, $match)) {
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param('s', $match['hashId']);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();
    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();
    
    delMessage();  
    setUser('awaitingPayChoice|' . $data);

    deltaCardShowInvoice($payInfo);
    exit;
}
if(preg_match('/increaseWalletWithCartToCart(.*)/',$userInfo['step'], $match) and $text != $buttonValues['cancel']){
    if(isset($update->message->photo)){
        setUser();
        $uid = $userInfo['userid'];
        $name = $userInfo['name'];
        $username = $userInfo['username'];
    
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
        $stmt->bind_param("s", $match[1]);
        $stmt->execute();
        $payInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $price = number_format($payInfo['price']);

    

        sendMessage(deltaAppendTracking($mainValues['order_increase_sent'],$match[1]),$removeKeyboard,"HTML");
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
        $msg = str_replace(['PRICE', 'USERNAME', 'NAME', 'USER-ID'],[$price, $username, $name, $from_id], $mainValues['increase_wallet_request_message']);
        $msg = deltaAppendTracking($msg,$match[1]);
        
        $keyboard = getPaymentAdminKeyboard($match[1], $from_id);
        $res = sendPhotoToAdmins($fileid, $msg, $keyboard, "HTML", $match[1]);
        $msgId = $res->result->message_id;
        
        $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'have_sent', `message_id` = ?, `chat_id` = ? WHERE `hash_id` = ? AND `state` = 'pending'");
        $stmt->bind_param("iis", $msgId, $admin, $match[1]);
        $stmt->execute();
        $stmt->close();
        if(function_exists('deltaMarkReceiptSubmitted')) deltaMarkReceiptSubmitted($match[1]);
    }else{
        sendMessage($mainValues['please_send_only_image']);
    }
}
if(preg_match('/^approvePayment(.*)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $price = $payInfo['price'];
    $userId = $payInfo['user_id'];
    
    if(($payInfo['state'] ?? '') === 'cancelled_by_user'){ alert('این سفارش توسط کاربر لغو شده و قابل تأیید نیست.',true); editKeys(json_encode(['inline_keyboard'=>[[['text'=>'❌ لغو شده توسط کاربر','callback_data'=>'deltach']]]],JSON_UNESCAPED_UNICODE)); exit(); }
    if($payInfo['state'] == "approved") exit();
    
    $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'approved' WHERE `hash_id` = ? AND `state` IN ('have_sent','need_admin')");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $claimed=$stmt->affected_rows===1;
    $stmt->close();
    if(!$claimed){ alert('این رسید قبلاً بررسی شده یا لغو شده است.',true); exit(); }
    

    $stmt = $connection->prepare("UPDATE `users` SET `wallet` = `wallet` + ? WHERE `userid` = ?");
    $stmt->bind_param("ii", $price, $userId);
    $stmt->execute();
    $stmt->close();

    sendMessage(deltaAppendTracking("افزایش حساب شما با موفقیت تأیید شد\n✅ مبلغ " . number_format($price). " تومان به حساب شما اضافه شد",$match[1]),null,"HTML",$userId);
    
    unset($markup[count($markup)-1]);
    $markup[] = [['text' => '✅', 'callback_data' => "dontsendanymore"]];
    $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);

    editKeys($keys);
    sendToAdmins("✅ شارژ حساب با تأیید دستی انجام شد\n".deltaOrderDetails($payInfo),null,'HTML');
}
if(preg_match('/^decPayment(.*)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    unset($markup[count($markup)-1]);
    $markup[] = [['text' => '❌', 'callback_data' => "dontsendanymore"]];
    $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);
    file_put_contents("temp" . $from_id . ".txt", $keys);
    sendMessage("لطفا دلیل عدم تأیید افزایش موجودی را وارد کنید",$cancelKey);
    setUser("decPayment" . $message_id . "_" . $match[1]);
}
if(preg_match('/^decPayment(\d+)_(.*)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[2]);
    $stmt->execute();
    $payInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $price = $payInfo['price'];
    $userId = $payInfo['user_id'];
    
    $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'declined' WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[2]);
    $stmt->execute();
    $stmt->close();
    
    sendMessage(deltaAppendTracking("💔 افزایش موجودی شما به مبلغ "  . number_format($price) . " به دلیل زیر رد شد\n\n$text",$match[2]),null,"HTML",$userId);


    editKeys(file_get_contents("temp" . $from_id . ".txt"), $match[1]);
    setUser();
    sendMessage('پیامت رو براش ارسال کردم ... 🤝',$removeKeyboard);
    unlink("temp" . $from_id . ".txt");
}
if($data=="increaseUserWallet" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage($mainValues['send_user_id'],$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "increaseUserWallet" && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $userCount = $stmt->get_result()->num_rows;
        $stmt->close();
        if($userCount > 0){
            setUser("increaseWalletUser" . $text);
            sendMessage($mainValues['enter_increase_amount']);
        }
        else{
            setUser();
            sendMessage($mainValues['user_not_found'], $removeKeyboard);
            sendMessage($mainValues['reached_main_menu'],getMainKeys());
        }
    }else{
        sendMessage($mainValues['send_only_number']);
    }
}
if(preg_match('/^increaseWalletUser(\d+)/',$userInfo['step'], $match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(is_numeric($text)){
        $stmt = $connection->prepare("UPDATE `users` SET `wallet` = `wallet` + ? WHERE `userid` = ?");
        $stmt->bind_param("ii", $text, $match[1]);
        $stmt->execute();
        $stmt->close();
    
        sendMessage("✅ مبلغ " . number_format($text). " تومان به حساب شما اضافه شد",null,null,$match[1]);
        sendMessage("✅ مبلغ " . number_format($text) . " تومان به کیف پول کاربر مورد نظر اضافه شد",$removeKeyboard);
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
        setUser();
    }else{
        sendMessage($mainValues['send_only_number']);
    }
}
if($data=="decreaseUserWallet" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage($mainValues['send_user_id'],$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "decreaseUserWallet" && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $userCount = $stmt->get_result()->num_rows;
        $stmt->close();
        if($userCount > 0){
            setUser("decreaseWalletUser" . $text);
            sendMessage($mainValues['enter_decrease_amount']);
        }
        else{
            setUser();
            sendMessage($mainValues['user_not_found'], $removeKeyboard);
            sendMessage($mainValues['reached_main_menu'],getMainKeys());
        }
    }else{
        sendMessage($mainValues['send_only_number']);
    }
}
if(preg_match('/^decreaseWalletUser(\d+)/',$userInfo['step'], $match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(is_numeric($text)){
        $stmt = $connection->prepare("UPDATE `users` SET `wallet` = `wallet` - ? WHERE `userid` = ?");
        $stmt->bind_param("ii", $text, $match[1]);
        $stmt->execute();
        $stmt->close();
    
        sendMessage(str_replace("AMOUNT", number_format($text), $mainValues['amount_decreased_from_your_wallet']),null,null,$match[1]);
        sendMessage(str_replace("AMOUNT", number_format($text), $mainValues['amount_decreased_from_user_wallet']),$removeKeyboard);
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
        setUser();
    }else{
        sendMessage($mainValues['send_only_number']);
    }
}
if($data=="editRewardChannel" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("🤗|لطفا ربات رو در کانال ادمین کن و آیدی کانال رو بفرست",$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "editRewardChannel" && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    $botId = json_decode(file_get_contents("https://api.telegram.org/bot$botToken/getme"))->result->id;
    $result = json_decode(file_get_contents("https://api.telegram.org/bot$botToken/getChatMember?chat_id=$text&user_id=$botId"));
    if($result->ok){
        if($result->result->status == "administrator"){
            setSettings('rewardChannel', $text);
            sendMessage($mainValues['change_bot_settings_message'],getGateWaysKeys());
            setUser();
            exit();
        }
    }
    sendMessage("😡|ای بابا ،ربات هنوز تو کانال عضو نشده، اول ربات رو تو کانال ادمین کن و آیدیش رو بفرست");
}
if($data=="editLockChannel" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("🤗|لطفا ربات رو در کانال ادمین کن و آیدی کانال رو بفرست",$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "editLockChannel" && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    $botId = json_decode(file_get_contents("https://api.telegram.org/bot$botToken/getme"))->result->id;
    $result = json_decode(file_get_contents("https://api.telegram.org/bot$botToken/getChatMember?chat_id=$text&user_id=$botId"));
    if($result->ok){
        if($result->result->status == "administrator"){
            setSettings("lockChannel", $text);
            sendMessage($mainValues['change_bot_settings_message'],getGateWaysKeys());
            setUser();
            exit();
        }
    }
    sendMessage($mainValues['the_bot_in_not_admin']);
}
if(($data == "agentOneBuy" || $data=='buySubscription' || $data == "agentMuchBuy" || $data == 'buySubscriptionSingle' || $data == 'buySubscriptionGroup' || $data == 'rebuyLastService') && ($botState['sellState']=="on" || ($from_id == $admin || $userInfo['isAdmin'] == true))){
    if($botState['cartToCartState'] == "off" && $botState['walletState'] == "off"){
        alert($mainValues['selling_is_off']);
        exit();
    }

    if($data == 'buySubscription'){
        if(($botState['groupBuyState'] ?? 'off') == 'on'){
            $rows = [];
            $rows[] = [
                ['text'=>'➕ خرید تکی','callback_data'=>'buySubscriptionSingle'],
                ['text'=>'👥 خرید گروهی','callback_data'=>'buySubscriptionGroup']
            ];
            if(($botState['rebuyLastServiceState'] ?? 'off') == 'on' && userHasPreviousOrders($from_id)){
                $rows[] = [[ 'text' => '🔄 خرید مجدد آخرین سرویس', 'callback_data' => 'rebuyLastService' ]];
            }
            $rows[] = [[ 'text' => empty($isChildBot)?$buttonValues['back_button']:$buttonValues['back_to_main'], 'callback_data' => empty($isChildBot)?'deltaConfigShop':'mainMenu' ]];
            smartSendOrEdit($message_id, 'نوع خرید را انتخاب کنید:', json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE));
            exit();
        }
        // When group buying is disabled, skip the extra "single purchase" step.
        $data = 'buySubscriptionSingle';
    }

    if($data == 'rebuyLastService'){
        $lastPlanId = getLastBoughtPlanId($from_id);
        if($lastPlanId <= 0){
            alert('سرویس قبلی برای خرید مجدد پیدا نشد');
            exit();
        }
        $stmt = $connection->prepare("SELECT `server_id`,`catid` FROM `server_plans` WHERE `id`=? AND `active`=1 LIMIT 1");
        $stmt->bind_param('i', $lastPlanId);
        $stmt->execute();
        $planInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if(!$planInfo){
            alert('پلن آخرین خرید پیدا نشد');
            exit();
        }
        $data = 'selectPlan' . $lastPlanId . '_' . $planInfo['catid'] . '_none';
    }

    if($data=="buySubscriptionSingle" || $data=="buySubscription") $buyType = "none";
    elseif($data=="buySubscriptionGroup" || $data== "agentMuchBuy") $buyType = "much";
    elseif($data=="agentOneBuy") $buyType = "one";
    elseif($data== 'rebuyLastService') $buyType = 'none';
    
    if(strpos($data, 'selectPlan') === 0){
        // let selectPlan handler continue below
    } else {
        // Zero represents the combined catalog, never a provisioning server.
        $data='selectServer0_'.$buyType;
    }
}
if($data=='createMultipleAccounts' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `active`=1 and `ucount` > 0 ORDER BY `id` ASC");
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows==0){
        sendMessage($mainValues['no_server_available']);
        exit;
    }
    $keyboard = [];
    while($cat = $respd->fetch_assoc()){
        $id = $cat['id'];
        $name = $cat['title'];
        $flag = $cat['flag'];
        $keyboard[] = ['text' => "$flag $name", 'callback_data' => "createAccServer$id"];
    }
    $keyboard[] = ['text'=>$buttonValues['back_to_main'],'callback_data'=>"managePanel"];
    $keyboard = array_chunk($keyboard,1);
    smartSendOrEdit($message_id, $mainValues['buy_sub_select_location'], json_encode(['inline_keyboard'=>$keyboard]));
    

}
if(preg_match('/createAccServer(\d+)/',$data, $match) && ($from_id == $admin || $userInfo['isAdmin'] == true) ) {
    $sid = $match[1];
        
    $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `parent`=0 order by `id` asc");
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows == 0){
        alert("هیچ دسته بندی برای این سرور وجود ندارد");
    }else{
        
        $keyboard = [];
        while ($file = $respd->fetch_assoc()){
            $id = $file['id'];
            $name = $file['title'];
            $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `server_id`=? and `catid`=? and `active`=1");
            $stmt->bind_param("ii", $sid, $id);
            $stmt->execute();
            $rowcount = $stmt->get_result()->num_rows; 
            $stmt->close();
            if($rowcount>0) $keyboard[] = ['text' => "$name", 'callback_data' => "createAccCategory{$id}_{$sid}"];
        }
        if(empty($keyboard)){
            alert("هیچ دسته بندی برای این سرور وجود ندارد");exit;
        }
        alert("♻️ | دریافت دسته بندی ...");
        $keyboard[] = ['text' => $buttonValues['back_to_main'], 'callback_data' => "createMultipleAccounts"];
        $keyboard = array_chunk($keyboard,1);
        smartSendOrEdit($message_id, $mainValues['buy_sub_select_category'], json_encode(['inline_keyboard'=>$keyboard]));
    }

}
if(preg_match('/createAccCategory(\d+)_(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $call_id = $match[1];
    $sid = $match[2];
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `server_id`=? and `catid`=? and `active`=1 order by `id` asc");
    $stmt->bind_param("ii", $sid, $call_id);
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows==0){
        alert("💡پلنی در این دسته بندی وجود ندارد ");
    }else{
        alert("📍در حال دریافت لیست پلن ها");
        $keyboard = [];
        while($file = $respd->fetch_assoc()){
            $id = $file['id'];
            $name = $file['title'];
            $keyboard[] = ['text' => "$name", 'callback_data' => "createAccPlan{$id}"];
        }
        $keyboard[] = ['text' => $buttonValues['back_to_main'], 'callback_data' => "createAccServer$sid"];
        $keyboard = array_chunk($keyboard,1);
        smartSendOrEdit($message_id, $mainValues['buy_sub_select_plan'], json_encode(['inline_keyboard'=>$keyboard]));
    }

}
if(preg_match('/^createAccPlan(\d+)/',$data,$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("❗️لطفا مدت زمان اکانت را به ( روز ) وارد کن:",$cancelKey);
    setUser('createAccDate' . $match[1]);
}
if(preg_match('/^createAccDate(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(is_numeric($text)){
        if($text >0){
            sendMessage("❕حجم اکانت ها رو به گیگابایت ( GB ) وارد کن:");
            setUser('createAccVolume' . $match[1] . "_" . $text);
        }else{
            sendMessage("عدد باید بیشتر از 0 باشه");
        }
    }else{
        sendMessage($mainValues['send_only_number']);
    }
}
if(preg_match('/^createAccVolume(\d+)_(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(!is_numeric($text)){
        sendMessage($mainValues['send_only_number']);
        exit();
    }elseif($text <=0){
        sendMessage("مقداری بزرگتر از 0 وارد کن");
        exit();
    }
    sendMessage($mainValues['enter_account_amount']);
    setUser("createAccAmount" . $match[1] . "_" . $match[2] . "_" . $text);
}
if(preg_match('/^createAccAmount(\d+)_(\d+)_(\d+)/',$userInfo['step'], $match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(!is_numeric($text)){
        sendMessage($mainValues['send_only_number']);
        exit();
    }elseif($text <=0){
        sendMessage("مقداری بزرگتر از 0 وارد کن");
        exit();
    }
    $uid = $from_id;
    $fid = $match[1];
    $acctxt = '';
    
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $days = $match[2];
    $date = time();
    $expire_microdate = floor(microtime(true) * 1000) + (864000 * $days * 100);
    $expire_date = $date + (86400 * $days);
    $type = $file_detail['type'];
    $volume = $match[3];
    $protocol = $file_detail['protocol'];
    $price = $file_detail['price'];
    $rahgozar = $file_detail['rahgozar'];
    $customPath = $file_detail['custom_path'];
    $customPort = $file_detail['custom_port'];
    $customSni = $file_detail['custom_sni'];
    
    
    
    $server_id = $file_detail['server_id'];
    $netType = $file_detail['type'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];
    $limitip = $file_detail['limitip'];


    if($inbound_id != 0 && $acount < $accountCount){
        alert($mainValues['out_of_connection_capacity']);
        exit;
    }
    if($inbound_id == 0) {
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if($server_info['ucount'] < $accountCount) {
            alert($mainValues['out_of_server_capacity']);
            exit;
        }
    }else{
        if($acount < $text) {
            sendMessage(str_replace("AMOUNT", $acount, $mainValues['can_create_specific_account']));
            exit();
        }
    }

    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverInfo = $stmt->get_result()->fetch_assoc();
    $srv_remark = $serverInfo['remark'];
    $stmt->close();
    $savedinfo = file_get_contents('settings/temp.txt');
    $savedinfo = explode('-',$savedinfo);
    $port = $savedinfo[0];
    $last_num = $savedinfo[1];
    include 'phpqrcode/qrlib.php';
    $ecc = 'L';
    $pixel_Size = 11;
    $frame_Size = 0;
    
    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverConfig = $stmt->get_result()->fetch_assoc();
    $serverType = $serverConfig['type'];
    $portType = $serverConfig['port_type'];
    $panelUrl = $serverConfig['panel_url'];
    $stmt->close();


	$stmt = $connection->prepare("INSERT INTO `orders_list` 
	    (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`)
	    VALUES (?, ?, '', ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?);");
    define('IMAGE_WIDTH',540);
    define('IMAGE_HEIGHT',540);
    for($i = 1; $i<= $text; $i++){
        $uniqid = generateRandomString(42,$protocol); 
        if($portType == "auto"){
            $port++;
        }else{
            $port = rand(1111,65000);
        }
        $last_num++;
        
        if($botState['remark'] == "digits"){
            $remark = deltaServiceRemark($srv_remark);
        }else{
            $remark = deltaServiceRemark($srv_remark, $from_id);
        }
    
        if($inbound_id == 0){                    
            if($serverType == "marzban" || $serverType == "pasarguard"){
                $response = deltaServiceCreateWithRemarkRetry(fn($name)=>addMarzbanUser($server_id, $name, $volume, $days, $fid), $remark);
            }
            else{
                $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid); 
                
                if(!$response->success){
                    if(strstr($response->msg, "Duplicate email")) $remark = deltaServiceRemarkRetry((string)$remark) ?? $remark;
                    elseif(strstr($response->msg, "Port already exists")) $port = rand(1111,65000);
    
                    $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid); 
                }
            }
        }else {
            $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid); 
            if(!$response->success){
                if(strstr($response->msg, "Duplicate email")) $remark = deltaServiceRemarkRetry((string)$remark) ?? $remark;
                
                $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid); 
            }
        }
        
        if(is_null($response)){
            sendMessage('❌ | 🥺 گلم ، اتصال به سرور برقرار نیست لطفا مدیر رو در جریان بزار ...');
            break;
        }
    	if($response == "inbound not Found"){
            sendMessage("❌ | 🥺 سطر (inbound) با آیدی $inbound_id تو این سرور وجود نداره ، مدیر رو در جریان بزار ...");
            break;
    	}
    	if(!$response->success){
            sendMessage('❌ | 😮 وای خطا داد لطفا سریع به مدیر بگو ...');
            sendToAdmins("خطای سرور {$serverInfo['title']}:\n\n" . ($response->msg), null, null);
            break;
        }
    
        if($serverType == "marzban" || $serverType == "pasarguard"){
            $panelPayload = xuiPreparePanelOrderPayload($server_id, $panelUrl, $serverType, $response, $remark, $inbound_id);
            $subLink = $panelPayload['subLink'];
            $token = $panelPayload['token'];
            $uniqid = $panelPayload['uuid'];
            $vraylink = $panelPayload['links'];
            $vray_link = $panelPayload['json'];
        }
        else{
            $token = RandomString(30);
            $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id, $rahgozar, $customPath, $customPort, $customSni);
            $subLink = (xuiBotStateIsOn($botState, 'subLinkState', 'on') || xuiBotStateIsOn($botState, 'qrSubState', 'off'))?xuiResolveClientSubLink($server_id, $panelUrl, $response->sub_link ?? '', $inbound_id, $uniqid, $remark):"";
            $vray_link = json_encode($vraylink);
        }
        $stmt->bind_param("ssiiisssisiii", $uid, $token, $fid, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $price, $date, $rahgozar);
        deltaQuotaStoreOrder($stmt,$uid,deltaQuotaOrderCost($file_detail,$volume,true),'');
        (function_exists('npvSendManualLockRequestOrNormal') ? npvSendManualLockRequestOrNormal($uid, $protocol, $remark, $volume, $days, $botState, $serverType, $vraylink, $botUrl, $uniqid, $subLink, "mainMenu", $file_detail ?? [], $payInfo['description'] ?? '', $serverInfo ?? []) : xuiSendOrderDeliveryPhoto($uid, $protocol, $remark, $volume, $days, $botState, $serverType, $vraylink, $botUrl, $uniqid, $subLink, "mainMenu"));
    }
    $stmt->close();
    if($portType == "auto"){
        file_put_contents('settings/temp.txt',$port.'-'.$last_num);
    }
    if($inbound_id == 0) {
        $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` - 1 WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $stmt->close();
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `acount` = `acount` - ? WHERE id=?");
        $stmt->bind_param("ii", $text, $fid);
        $stmt->execute();
        $stmt->close();
    }
    sendMessage("☑️|❤️ اکانت های جدید با موفقیت ساخته شد",getMainKeys());
    setUser();
}
if(preg_match('/payWithTronWallet(.*)/',$data,$match)) {
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();

    $fid = $payInfo['plan_id'];
    $type = $payInfo['type'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $server_id = $file_detail['server_id'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];

    if($type != "INCREASE_WALLET" && $type != "RENEW_ACCOUNT"){
        if($acount <= 0 and $inbound_id != 0){
            alert($mainValues['out_of_connection_capacity']);
            exit;
        }
        if($inbound_id == 0) {
            $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
            $stmt->bind_param("i", $server_id);
            $stmt->execute();
            $server_info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
    
            if((int)$server_info['ucount'] < (int)$accountCount) {
                alert($mainValues['out_of_server_capacity']);
                exit; 
            }
        }else{
            if($acount <= 0){
                alert($mainValues['out_of_server_capacity']);
                exit();
            }
        }
    }
    
    if($type == "RENEW_ACCOUNT"){
        $oid = $payInfo['plan_id'];
        
        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
        $stmt->bind_param("i", $oid);
        $stmt->execute();
        $order = $stmt->get_result();
        $stmt->close();
        if($order->num_rows == 0){
            delMessage();
            sendMessage($mainValues['config_not_found'], getMainKeys());
            exit();
        }

    }
    
    delMessage();
    
    $price = $payInfo['price'];
    $priceInTrx = round($price / $botState['TRXRate'],2);
    
    $stmt = $connection->prepare("UPDATE `pays` SET `tron_price` = ? WHERE `hash_id` = ?");
    $stmt->bind_param("ds", $priceInTrx, $match[1]);
    $stmt->execute();
    $stmt->close();
    
    sendMessage(str_replace(["AMOUNT", "TRON-WALLET"], [$priceInTrx, $paymentKeys['tronwallet']], $mainValues['pay_with_tron_wallet']), $cancelKey, "html");
    setUser($data);
}
if(preg_match('/^payWithTronWallet(.*)/',$userInfo['step'], $match) && $text != $buttonValues['cancel']){
    if(!preg_match('/^[0-9a-f]{64}$/i',$text)){
        sendMessage($mainValues['incorrect_tax_id']);
        exit(); 
    }else{
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `payid` = ?");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $checkExist = $stmt->get_result();
        $stmt->close();
        
        if($checkExist->num_rows == 0){
            $stmt = $connection->prepare("UPDATE `pays` SET `payid` = ?, `state` = '0' WHERE `hash_id` = ?");
            $stmt->bind_param("ss", $text, $match[1]);
            $stmt->execute();
            $stmt->close();
            
            sendMessage($mainValues['in_review_tax_id'], $removeKeyboard);
            setUser();
            sendMessage($mainValues['reached_main_menu'],getMainKeys());
        }else sendMessage($mainValues['used_tax_id']);
    }

}
if(preg_match('/payWithWeSwap(.*)/',$data,$match)) {
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();

    $fid = $payInfo['plan_id'];
    $type = $payInfo['type'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $server_id = $file_detail['server_id'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];

    if($type != "INCREASE_WALLET" && $type != "RENEW_ACCOUNT"){
        if($acount <= 0 and $inbound_id != 0){
            alert($mainValues['out_of_connection_capacity']);
            exit;
        }
        if($inbound_id == 0) {
            $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
            $stmt->bind_param("i", $server_id);
            $stmt->execute();
            $server_info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
    
            if((int)$server_info['ucount'] < (int)$accountCount) {
                alert($mainValues['out_of_server_capacity']);
                exit; 
            }
        }else{
            if($acount <= 0){
                alert($mainValues['out_of_server_capacity']);
                exit();
            }
        }
    }
    
    if($type == "RENEW_ACCOUNT"){
        $oid = $payInfo['plan_id'];
        
        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
        $stmt->bind_param("i", $oid);
        $stmt->execute();
        $order = $stmt->get_result();
        $stmt->close();
        if($order->num_rows == 0){
            delMessage();
            sendMessage($mainValues['config_not_found'], getMainKeys());
            exit();
        }

    }
    
    delMessage();
    sendMessage($mainValues['please_wait_message'],$removeKeyboard);
    
    
    $price = $payInfo['price'];
    $priceInUSD = round($price / $botState['USDRate'],2);
    $priceInTrx = round($price / $botState['TRXRate'],2);
    $pay = NOWPayments('POST', 'payment', [
        'price_amount' => $priceInUSD,
        'price_currency' => 'usd',
        'pay_currency' => 'trx'
    ]);
    if(isset($pay->pay_address)){
        $payAddress = $pay->pay_address;
        
        $payId = $pay->payment_id;
        
        $stmt = $connection->prepare("UPDATE `pays` SET `payid` = ? WHERE `hash_id` = ?");
        $stmt->bind_param("is", $payId, $match[1]);
        $stmt->execute();
        $stmt->close();
        
        $keys = json_encode(['inline_keyboard'=>[
            [['text'=>"پرداخت با درگاه ارزی ریالی",'url'=>"https://changeto.technology/quick?amount=$priceInTrx&currency=TRX&address=$payAddress"]],
            [['text'=>"پرداخت کردم ✅",'callback_data'=>"havePaiedWeSwap" . $match[1]]]
            ]]);
sendMessage("
✅ لینک پرداخت با موفقیت ایجاد شد

💰مبلغ : " . $priceInTrx . " ترون

✔️ بعد از پرداخت حدود 1 الی 15 دقیقه صبر کنید تا پرداخت به صورت کامل انجام شود سپس روی پرداخت کردم کلیک کنید
⁮⁮ ⁮⁮
",$keys);
    }else{
        if($pay->statusCode == 400){
            sendMessage("مقدار انتخاب شده کمتر از حد مجاز است");
        }else{
            sendMessage("مشکلی رخ داده است، لطفا به پشتیبانی اطلاع بدهید");
        }
        sendMessage("لطفا یکی از کلید های زیر را انتخاب کنید",getMainKeys());
    }
}
if(preg_match('/havePaiedWeSwap(.*)/',$data,$match)) {
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();

    if($payInfo['state'] == "pending"){
    $payid = $payInfo['payid'];
    $payType = $payInfo['type'];
    $price = $payInfo['price'];

    $request_json = NOWPayments('GET', 'payment', $payid);
    if($request_json->payment_status == 'finished' or $request_json->payment_status == 'confirmed' or $request_json->payment_status == 'sending'){
    $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'approved' WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $stmt->close();
        
    if($payType == "INCREASE_WALLET"){
        $stmt = $connection->prepare("UPDATE `users` SET `wallet` = `wallet` + ? WHERE `userid` = ?");
        $stmt->bind_param("ii", $price, $from_id);
        $stmt->execute();
        $stmt->close();
        
        sendMessage("افزایش حساب شما با موفقیت تأیید شد\n✅ مبلغ " . number_format($price). " تومان به حساب شما اضافه شد");
        sendToAdmins(deltaAppendTracking("✅ مبلغ " . number_format($price) . " تومان به کیف پول کاربر $from_id توسط درگاه ارزی ریالی اضافه شد",$payInfo['hash_id'] ?? ''),null,"HTML");                
    }
    elseif($payType == "BUY_SUB"){
    $uid = $from_id;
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
        $accountCount = xuiResolvePayAccountCount($payInfo);
        $userQuotaRequest = function_exists('getPlanQuotaChargeVolume') ? getPlanQuotaChargeVolume($file_detail,$accountCount) : ((float)$volume*$accountCount);
        $resellerQuotaRequest = function_exists('getResellerPlanQuotaChargeVolume') ? getResellerPlanQuotaChargeVolume($file_detail,$accountCount) : $userQuotaRequest;
    if($from_id != $admin && $userInfo['isAdmin'] != true){
        $buyErr = null;
        if(!userCanBuyVolume($from_id, $userQuotaRequest, $buyErr, $resellerQuotaRequest)) {
            sendMessage($buyErr, null, 'HTML');
            exit();
        }
    }
        if(!userCanAccessServer($from_id, (int)$file_detail['server_id']) && $from_id != $admin && $userInfo['isAdmin'] != true){
        alert('این سرور برای شما مجاز نیست');
        exit();
    }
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
    
    $accountCount = xuiResolvePayAccountCount($payInfo);
    $eachPrice = $price / $accountCount;
    if($acount == 0 and $inbound_id != 0){
        alert($mainValues['out_of_connection_capacity']);
        exit;
    }
    if($inbound_id == 0) {
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    
        if((int)$server_info['ucount'] < 1) {
            alert($mainValues['out_of_server_capacity']);
            exit;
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
    include 'phpqrcode/qrlib.php';

    alert($mainValues['sending_config_to_user']);
    define('IMAGE_WIDTH',540);
    define('IMAGE_HEIGHT',540);
    for($i = 1; $i <= $accountCount; $i++){
        $uniqid = generateRandomString(42,$protocol);
        
        $savedinfo = file_get_contents('settings/temp.txt');
        $savedinfo = explode('-',$savedinfo);
        $port = $savedinfo[0] + 1;
        $last_num = $savedinfo[1] + 1;
        
        if($botState['remark'] == "digits"){
            $remark = deltaServiceRemark($srv_remark);
        }
        elseif($botState['remark'] == "manual"){
            $remark = function_exists('npvExtractRemarkFromPayDescription') ? npvExtractRemarkFromPayDescription($payInfo['description']) : $payInfo['description'];
        }
        else{
            $remark = deltaServiceRemark($srv_remark, $from_id);
        }
        if(!empty($description)) $remark = $description;
        if($portType == "auto"){
            file_put_contents('settings/temp.txt',$port.'-'.$last_num);
        }else{
            $port = rand(1111,65000);
        }
        
        if($inbound_id == 0){    
            if($serverType == "marzban" || $serverType == "pasarguard"){
                $response = deltaServiceCreateWithRemarkRetry(fn($name)=>addMarzbanUser($server_id, $name, $volume, $days, $fid), $remark);
            }else{
                $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid); 
                if(!$response->success){
                    if(strstr($response->msg, "Duplicate email")) $remark = deltaServiceRemarkRetry((string)$remark) ?? $remark;
                    elseif(strstr($response->msg, "Port already exists")) $port = rand(1111,65000);
                    
                    $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid);
                } 
            }
        }else {
            $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid); 
            if(!$response->success){
                if(strstr($response->msg, "Duplicate email")) $remark = deltaServiceRemarkRetry((string)$remark) ?? $remark;

                $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid);
            } 
        }
        
        if(is_null($response)){
            sendMessage('❌ | 🥺 گلم ، اتصال به سرور برقرار نیست لطفا مدیر رو در جریان بزار ...');
            exit;
        }
        if($response == "inbound not Found"){
            sendMessage("❌ | 🥺 سطر (inbound) با آیدی $inbound_id تو این سرور وجود نداره ، مدیر رو در جریان بزار ...");
        	exit;
        }
        if(!$response->success){
            sendMessage('❌ | 😮 وای خطا داد لطفا سریع به مدیر بگو ...');
            sendToAdmins("خطای سرور {$serverInfo['title']}:\n\n" . ($response->msg), null, null);
            exit;
        }
        
        if($serverType == "marzban" || $serverType == "pasarguard"){
            $panelPayload = xuiPreparePanelOrderPayload($server_id, $panelUrl, $serverType, $response, $remark, $inbound_id);
            $subLink = $panelPayload['subLink'];
            $token = $panelPayload['token'];
            $uniqid = $panelPayload['uuid'];
            $vraylink = $panelPayload['links'];
            $vray_link = $panelPayload['json'];
        }else{
            $token = RandomString(30);
            $subLink = (xuiBotStateIsOn($botState, 'subLinkState', 'on') || xuiBotStateIsOn($botState, 'qrSubState', 'off'))?xuiResolveClientSubLink($server_id, $panelUrl, $response->sub_link ?? '', $inbound_id, $uniqid, $remark):"";
    
            $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id, $rahgozar, $customPath, $customPort, $customSni);
            $vray_link = json_encode($vraylink);
        }
        
        $agentBought = $payInfo['agent_bought'];
        
        $stmt = $connection->prepare("INSERT INTO `orders_list` 
            (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`, `agent_bought`)
            VALUES (?, ?, '', ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?, ?);");
        $stmt->bind_param("ssiiisssisiiii", $uid, $token, $fid, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $eachPrice, $date, $rahgozar, $agentBought);
        deltaQuotaStoreOrder($stmt,$uid,deltaQuotaOrderCost($file_detail,$volume,((int)($payInfo['volume']??0)>0||(int)($payInfo['day']??0)>0)),$payInfo['hash_id']);
        $order = $stmt->get_result(); 
        $stmt->close();
        (function_exists('npvSendManualLockRequestOrNormal') ? npvSendManualLockRequestOrNormal($uid, $protocol, $remark, $volume, $days, $botState, $serverType, $vraylink, $botUrl, $uniqid, $subLink, "mainMenu", $file_detail ?? [], $payInfo['description'] ?? '', $serverInfo ?? []) : xuiSendOrderDeliveryPhoto($uid, $protocol, $remark, $volume, $days, $botState, $serverType, $vraylink, $botUrl, $uniqid, $subLink, "mainMenu"));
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
    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"بنازم خرید جدید ❤️",'callback_data'=>"deltach"]
        ],
        ]]);
        
    if($inbound_id == 0) {
        $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` - ? WHERE `id`=?");
        $stmt->bind_param("ii", $accountCount, $server_id);
        $stmt->execute();
        $stmt->close();
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `acount` = `acount` - ? WHERE id=?");
        $stmt->bind_param("ii", $accountCount, $fid);
        $stmt->execute();
        $stmt->close();
    }
    $msg = str_replace(['SERVERNAME', 'TYPE', 'USER-ID', 'USERNAME', 'NAME', 'PRICE', 'REMARK', 'VOLUME', 'DAYS'],
                [$serverTitle, 'ارزی ریالی', $from_id, $username, $first_name, $price, $remark,$volume, $days], $mainValues['buy_new_account_request']);
    $msg = deltaAppendTracking($msg,$payInfo['hash_id'] ?? '');
    sendToAdmins($msg, $keys, "html");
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
    
        $response = deltaResellerLegacyRenew((string)$payInfo['hash_id'],(int)$from_id,'FULL',(int)$server_id,(float)$volume,(int)$days,
            fn($safeOrderId)=>($serverType == "marzban" || $serverType == "pasarguard")
                ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'days'=>$days, 'volume' => $volume])
                : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, "renew") : editInboundTraffic($server_id, $uuid, $volume, $days, "renew")));
        if(!empty($isChildBot) && (!is_object($response)||empty($response->success))){
            $renewError=htmlspecialchars((string)($response->msg??'تمدید انجام نشد'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            sendToAdmins('⚠️ تمدید نمایندگی متوقف شد؛ بررسی فاکتور #'.(int)$payInfo['id'].' | '.$renewError,null,'HTML');
            alert((string)($response->msg??'تمدید انجام نشد'),true);exit;
        }
        
        if(is_null($response)){
        	alert('🔻مشکل فنی در اتصال به سرور. لطفا به مدیریت اطلاع بدید',true);
        	exit;
        }
        if(is_object($response)&&!empty($response->success))deltaQuotaRecordPaidVolume($from_id,$payInfo['hash_id'],getPlanQuotaChargeVolume($respd,1));
        $stmt = $connection->prepare("UPDATE `orders_list` SET `expire_date` = ?, `notif` = 0, `expired_warned_at`=0, `delete_after`=0 WHERE `id` = ?");
        $newExpire = $time + $days * 86400;
        $stmt->bind_param("ii", $newExpire, $oid);
        $stmt->execute();
        $stmt->close();
        $stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
        $stmt->bind_param("iiisii", $uid, $server_id, $inbound_id, $remark, $price, $time);
        $stmt->execute();
        $stmt->close();
    
    sendMessage(deltaAppendTracking("✅سرویس $remark با موفقیت تمدید شد",$payInfo['hash_id'] ?? ''),getMainKeys(),"HTML");
    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"به به تمدید 😍",'callback_data'=>"deltach"]
            ],
        ]]);
    
        $msg = str_replace(['TYPE', "USER-ID", "USERNAME", "NAME", "PRICE", "REMARK", "VOLUME", "DAYS"],['کیف پول', $from_id, $username, $first_name, $price, $remark, $volume, $days], $mainValues['renew_account_request_message']);
        $msg = deltaAppendTracking($msg,$payInfo['hash_id'] ?? '');
    sendToAdmins($msg, $keys, "html");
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
    
        $response = deltaResellerLegacyRenew((string)$payInfo['hash_id'],(int)$from_id,'DAY',(int)$server_id,0.0,(int)$volume,
            fn($safeOrderId)=>($serverType == "marzban" || $serverType == "pasarguard")
                ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'plus_day'=>$volume])
                : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, 0, $volume) : editInboundTraffic($server_id, $uuid, 0, $volume)));
        if(!empty($isChildBot) && (!is_object($response)||empty($response->success))){
            $renewError=htmlspecialchars((string)($response->msg??'تمدید انجام نشد'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            sendToAdmins('⚠️ تمدید نمایندگی متوقف شد؛ بررسی فاکتور #'.(int)$payInfo['id'].' | '.$renewError,null,'HTML');
            alert((string)($response->msg??'تمدید انجام نشد'),true);exit;
        }
        
    if($response->success){
        $stmt = $connection->prepare("UPDATE `orders_list` SET `expire_date` = `expire_date` + ?, `notif` = 0, `expired_warned_at`=0, `delete_after`=0 WHERE `uuid` = ?");
        $newVolume = $volume * 86400;
        $stmt->bind_param("is", $newVolume, $uuid);
        $stmt->execute();
        $stmt->close();
        
        $stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
        $newVolume = $volume * 86400;
        $stmt->bind_param("iiisii", $from_id, $server_id, $inbound_id, $remark, $price, $time);
        $stmt->execute();
        $stmt->close();
        
        sendMessage(deltaAppendTracking("✅$volume روز به مدت زمان سرویس شما اضافه شد",$payInfo['hash_id'] ?? ''),getMainKeys(),"HTML");
        
        $keys = json_encode(['inline_keyboard'=>[
            [
                ['text'=>"اخیش یکی زمان زد 😁",'callback_data'=>"deltach"]
                ],
            ]]);
    sendToAdmins("
    🔋|💰 افزایش زمان با ( کیف پول )
    
    ▫️آیدی کاربر: $from_id
    👨‍💼اسم کاربر: $first_name
    ⚡️ نام کاربری: $username
    🎈 نام سرویس: $remark
    ⏰ مدت افزایش: $volume روز
    💰قیمت: $price تومان
    ⁮⁮ ⁮⁮
    ", $keys, "html");
    
        exit;
    }else {
        alert("به دلیل مشکل فنی امکان افزایش حجم نیست. لطفا به مدیریت اطلاع بدید یا 5دقیقه دیگر دوباره تست کنید", true);
        exit;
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
    
        $response = deltaResellerLegacyRenew((string)$payInfo['hash_id'],(int)$from_id,'VOLUME',(int)$server_id,(float)$volume,0,
            fn($safeOrderId)=>($serverType == "marzban" || $serverType == "pasarguard")
                ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'plus_volume'=>$volume])
                : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, $volume, 0) : editInboundTraffic($server_id, $uuid, $volume, 0)));
        if(!empty($isChildBot) && (!is_object($response)||empty($response->success))){
            $renewError=htmlspecialchars((string)($response->msg??'تمدید انجام نشد'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            sendToAdmins('⚠️ تمدید نمایندگی متوقف شد؛ بررسی فاکتور #'.(int)$payInfo['id'].' | '.$renewError,null,'HTML');
            alert((string)($response->msg??'تمدید انجام نشد'),true);exit;
        }
        
    if($response->success){
        deltaQuotaRecordPaidVolume($from_id,$payInfo['hash_id'],$volume);
        $stmt = $connection->prepare("UPDATE `orders_list` SET `notif` = 0 WHERE `uuid` = ?");
        $stmt->bind_param("s", $uuid);
        $stmt->execute();
        $stmt->close();
        $keys = json_encode(['inline_keyboard'=>[
            [
                ['text'=>"اخیش یکی حجم زد 😁",'callback_data'=>"deltach"]
                ],
            ]]);
    sendToAdmins("
    🔋|💰 افزایش حجم با ( کیف پول )
    
    ▫️آیدی کاربر: $from_id
    👨‍💼اسم کاربر: $first_name
    ⚡️ نام کاربری: $username
    🎈 نام سرویس: $remark
    ⏰ مدت افزایش: $volume گیگ
    💰قیمت: $price تومان
    ⁮⁮ ⁮⁮
    ", $keys, "html");
        sendMessage(deltaAppendTracking("✅$volume گیگ به حجم سرویس شما اضافه شد",$payInfo['hash_id'] ?? ''),getMainKeys(),"HTML");exit;
        
    
    }else {
        alert("به دلیل مشکل فنی امکان افزایش حجم نیست. لطفا به مدیریت اطلاع بدید یا 5دقیقه دیگر دوباره تست کنید",true);
        exit;
    }
    }
    elseif($payType == "RENEW_SCONFIG"){
        $uid = $from_id;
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
        
        $remark = function_exists('npvExtractRemarkFromPayDescription') ? npvExtractRemarkFromPayDescription($payInfo['description']) : $payInfo['description'];
        $inbound_id = $payInfo['volume']; 
        
        $response = deltaResellerLegacyRenew((string)$payInfo['hash_id'],(int)$from_id,'FULL',(int)$server_id,(float)$volume,(int)$days,
            fn($safeOrderId)=>($isMarzban)
                ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'days'=>$days, 'volume' => $volume])
                : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, "renew") : editInboundTraffic($server_id, $uuid, $volume, $days, "renew")));
        if(!empty($isChildBot) && (!is_object($response)||empty($response->success))){
            $renewError=htmlspecialchars((string)($response->msg??'تمدید انجام نشد'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            sendToAdmins('⚠️ تمدید نمایندگی متوقف شد؛ بررسی فاکتور #'.(int)$payInfo['id'].' | '.$renewError,null,'HTML');
            alert((string)($response->msg??'تمدید انجام نشد'),true);exit;
        }
        
    	if(is_null($response)){
    		alert('🔻مشکل فنی در اتصال به سرور. لطفا به مدیریت اطلاع بدید',true);
    		exit;
    	}
        if(is_object($response)&&!empty($response->success))deltaQuotaRecordPaidVolume($uid,$payInfo['hash_id'],getPlanQuotaChargeVolume($file_detail,1));
    	$stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
    	$stmt->bind_param("iiisii", $uid, $server_id, $inbound_id, $remark, $price, $time);
    	$stmt->execute();
    	$stmt->close();
    
        sendToAdmins("
        🔋|💰 تمدید مشخصات کانفیگ با ( کیف پول )
        
        ▫️آیدی کاربر: $from_id
        👨‍💼اسم کاربر: $first_name
        ⚡️ نام کاربری: $username
        🎈 نام سرویس: $remark
        ⏰ مدت کانفیگ: $volume گیگ
        حجم کانفیگ:  $days روز
        💰قیمت: $price تومان
        ⁮⁮ ⁮⁮
        ", $keys, "html");
    
    }
        
    editKeys(json_encode(['inline_keyboard'=>[
		    [['text'=>"پرداخت انجام شد",'callback_data'=>"deltach"]]
		    ]]));
}else{
    if($request_json->payment_status == 'partially_paid'){
        $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'partiallyPaied' WHERE `hash_id` = ?");
        $stmt->bind_param("s", $match[1]);
        $stmt->execute();
        $stmt->close();
        alert("شما هزینه کمتری پرداخت کردید، لطفا به پشتیبانی پیام بدهید");
    }else{
        alert("پرداخت مورد نظر هنوز تکمیل نشده!");
    }
}
}else alert("این لینک پرداخت منقضی شده است");
}
if(preg_match('/^approvalAdminPm_(\d+)$/', $userInfo['step'] ?? '', $mApprovalPm) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    $pmUid = (int)$mApprovalPm[1];
    sendMessage($text, null, null, $pmUid);
    setUser();
    sendMessage('پیامت رو براش ارسال کردم ... 🤝',$removeKeyboard);
}

if($data=="messageToSpeceficUser" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage($mainValues['send_user_id'], $cancelKey);
    setUser($data);
}
if($userInfo['step'] == "messageToSpeceficUser" && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(!is_numeric($text)){
        sendMessage($mainValues['send_only_number']);
        exit();
    }
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
    $stmt->bind_param("i", $text);
    $stmt->execute();
    $usersCount = $stmt->get_result()->num_rows;
    $stmt->close();

    if($usersCount > 0 ){
        sendMessage("👀| خصوصی میخوای بهش پیام بدی شیطون، پیامت رو بفرس تا در گوشش بگم:");
        setUser("sendMessageToUser" . $text);
    }else{
        sendMessage($mainValues['user_not_found']);
    }
}
if($data == 'message2All' and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `send_list` WHERE `state` = 1");
    $stmt->execute();
    $info = $stmt->get_result();
    $stmt->close();
    
    if($info->num_rows > 0){
        $sendInfo = $info->fetch_assoc();
        
        $offset = $sendInfo['offset']??0;
        $type = $sendInfo['type'];
        
        $stmt = $connection->prepare("SELECT * FROM `users`");
        $stmt->execute();
        $usersCount = $stmt->get_result()->num_rows;
        $stmt->close();

        $leftMessages = $usersCount - $offset;
        
        if($type == "forwardall"){
            sendMessage("
            ❗️ یک فروارد همگانی در صف انتشار می باشد لطفا صبور باشید ...
            
            🔰 تعداد کاربران : $usersCount
            ☑️ فروارد شده : $offset
            📣 باقیمانده : $leftMessages
            ⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
            ");
        }else{
            sendMessage("
            ❗️ یک پیام همگانی در صف انتشار می باشد لطفا صبور باشید ...
            
            🔰 تعداد کاربران : $usersCount
            ☑️ ارسال شده : $offset
            📣 باقیمانده : $leftMessages
            ⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
            ");
        }
    }else{
        setUser('s2a');
        sendMessage("لطفا پیامت رو بنویس ، میخوام برا همه بفرستمش: 🙂",$cancelKey);
    }
}
if($userInfo['step'] == 's2a' and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser();

    if($fileid !== null) {
        $stmt = $connection->prepare("INSERT INTO `send_list` (`type`, `text`, `file_id`) VALUES (?, ?, ?)");
        $stmt->bind_param('sss', $filetype, $caption, $fileid);
    }
    else{
        $stmt = $connection->prepare("INSERT INTO `send_list` (`type`, `text`) VALUES ('text', ?)");
        $stmt->bind_param("s", $text);
    }
    $stmt->execute();
    $id = $stmt->insert_id;
    $stmt->close();
    
    sendMessage('⏳ مرسی از پیامت  ...  ',$removeKeyboard);
    sendMessage("برای همه بفرستم؟",json_encode(['inline_keyboard'=>[
    [['text'=>"بفرست",'callback_data'=>"yesSend2All" . $id],['text'=>"نه نفرست",'callback_data'=>"noDontSend2all" . $id]]
    ]]));
}
if(preg_match('/^noDontSend2all(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("DELETE FROM `send_list` WHERE `id` = ?");
    $stmt->bind_param('i', $match[1]);
    $stmt->exeucte();
    $stmt->close();
    
    smartSendOrEdit($message_id,'ارسال پیام همگانی لغو شد',getMainKeys());
}
if(preg_match('/^yesSend2All(\d+)/', $data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("UPDATE `send_list` SET `state` = 1 WHERE `id` = ?") ;
    $stmt->bind_param('i', $match[1]);
    $stmt->execute();
    $stmt->close();
    // Start broadcast worker in background (works for main + reseller bots)
    $worker = __DIR__ . '/broadcast_worker.php';

    // Determine current bot instance id reliably (mother=0, reseller>0)
    $bidArg = 0;
    if(isset($_GET['bid'])) $bidArg = (int)$_GET['bid'];
    if($bidArg <= 0) $bidArg = (int)($GLOBALS['currentBotInstanceId'] ?? 0);

    // Try to spawn CLI worker (best on VPS). If not possible (disabled functions),
    // fall back to an async-in-request runner using fastcgi_finish_request.
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    $canShell = function_exists('shell_exec') && !in_array('shell_exec', $disabled, true);

    if(file_exists($worker) && $canShell){
        $cmd = 'nohup php ' . escapeshellarg($worker) . ' ' . escapeshellarg((string)$bidArg) . ' >/dev/null 2>&1 &';
        @shell_exec($cmd);
    }else{
        // Fallback: process a few batches after responding (no shell_exec needed)
        @ignore_user_abort(true);
        @set_time_limit(0);
        if(function_exists('fastcgi_finish_request')) @fastcgi_finish_request();

        $lockDir = __DIR__ . "/settings/locks";
        if(!is_dir($lockDir)) @mkdir($lockDir, 0755, true);
        $lockFile = $lockDir . "/broadcast_" . (int)$bidArg . ".lock";
        $fp = @fopen($lockFile, "c+");
        if($fp && @flock($fp, LOCK_EX | LOCK_NB)){
            @ftruncate($fp, 0);
            @fwrite($fp, (string)time());
            @fflush($fp);

            $maxIterations = 120; // keep it short to avoid resource pressure
            for($i=0; $i<$maxIterations; $i++){
                $stmtx = $connection->prepare("SELECT `id` FROM `send_list` WHERE `state` = 1 LIMIT 1");
                $stmtx->execute();
                $resx = $stmtx->get_result();
                $stmtx->close();

                if($resx->num_rows == 0) break;

                include __DIR__ . "/settings/messagedelta.php";

                @ftruncate($fp, 0);
                @fwrite($fp, (string)time());
                @fflush($fp);

                usleep(600000);
            }

            @flock($fp, LOCK_UN);
        }
        if($fp) @fclose($fp);
    }

    smartSendOrEdit($message_id,'⏳ کم کم برا همه ارسال میشه ...  ',getMainKeys());
}
if($data=="forwardToAll" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `send_list` WHERE `state` = 1");
    $stmt->execute();
    $info = $stmt->get_result();
    $stmt->close();
    
    if($info->num_rows > 0){
        $sendInfo = $info->fetch_assoc();
        $offset = $sendInfo['offset']??0;
        $type = $sendInfo['type'];
        
        $stmt = $connection->prepare("SELECT * FROM `users`");
        $stmt->execute();
        $usersCount = $stmt->get_result()->num_rows;
        $stmt->close();
        
        $leftMessages = $usersCount - $offset;
        
        if($type == "forwardall"){
            sendMessage("
            ❗️ یک فروارد همگانی در صف انتشار می باشد لطفا صبور باشید ...
            
            🔰 تعداد کاربران : $usersCount
            ☑️ فروارد شده : $offset
            📣 باقیمانده : $leftMessages
            ⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
            ");
        }else{
            sendMessage("
            ❗️ یک پیام همگانی در صف انتشار می باشد لطفا صبور باشید ...
            
            🔰 تعداد کاربران : $usersCount
            ☑️ ارسال شده : $offset
            📣 باقیمانده : $leftMessages
            ⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
            ");
        }
    }else{
        delMessage();
        sendMessage($mainValues['forward_your_message'], $cancelKey);
        setUser($data);
    }
}
if($userInfo['step'] == "forwardToAll" && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    $stmt = $connection->prepare("INSERT INTO `send_list` (`type`, `message_id`, `chat_id`) VALUES ('forwardall', ?, ?)");
    $stmt->bind_param('ss', $message_id, $chat_id);
    $stmt->execute();
    $id = $stmt->insert_id;
    $stmt->close();

    setUser();
    sendMessage('⏳ مرسی از پیامت  ...  ',$removeKeyboard);
    sendMessage("برای همه فروارد کنم؟",json_encode(['inline_keyboard'=>[
    [['text'=>"بفرست",'callback_data'=>"yesSend2All" . $id],['text'=>"نه نفرست",'callback_data'=>"noDontSend2all" . $id]]
    ]]));
}

if(preg_match('/^uPgRenewToggle(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid=(int)$m[1];
    $stmt=$connection->prepare("UPDATE `users` SET `pg_renew_suggestion`=IF(`pg_renew_suggestion`=1,0,1) WHERE `userid`=?");
    $stmt->bind_param('i',$uid); $stmt->execute(); $stmt->close();
    smartSendOrEdit($message_id,renderUserInfoTitle($uid),getUserInfoKeys($uid),'HTML');
    exit;
}
if(preg_match('/^uPgExpiryToggle(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $uid=(int)$m[1];
    $stmt=$connection->prepare("UPDATE `users` SET `pg_expiry_alerts`=IF(COALESCE(`pg_expiry_alerts`,1)=1,0,1) WHERE `userid`=?");
    $stmt->bind_param('i',$uid); $stmt->execute(); $stmt->close();
    smartSendOrEdit($message_id,renderUserInfoTitle($uid),getUserInfoKeys($uid),'HTML');
    exit;
}
if(preg_match('/^pgRenew(?:List|Page)(\d+)_(\w+)_(\d+)$/',$data,$m)){
    $sid=(int)$m[1];
    $buyType=$m[2];
    $page=(int)$m[3];
    if(!pgUserRenewSuggestionEnabled($from_id)){
        // The global or personal visibility switch was turned off after this
        // keyboard was sent. Continue the normal purchase flow instead.
        $data='selectServerContinue'.$sid.'_'.$buyType;
    }else{
    $renewKb=pgRenewableOrdersKeyboard($from_id,$sid,$buyType,$page);
    if(!$renewKb){ alert('اشتراک قابل تمدیدی پیدا نشد',true); exit; }
    smartSendOrEdit($message_id,"🔄 کانفیگ‌های قابل تمدید شما\n\nدر هر صفحه ۵ اشتراک نمایش داده می‌شود.",$renewKb);
    exit;
    }
}
if(preg_match('/^pgRenewPrompt(\d+)_(\w+)$/',$data,$m)){
    $sid=(int)$m[1];
    $buyType=$m[2];
    if(!pgUserRenewSuggestionEnabled($from_id)||!pgHasRenewableOrders($from_id,$sid)){
        $data='selectServerContinue'.$sid.'_'.$buyType;
    }else{
        smartSendOrEdit($message_id,"🔔 شما قبلاً از این پنل اشتراک دارید.\n\nمی‌توانید اشتراک قبلی را تمدید کنید یا برای شخص دیگری اشتراک جدید بخرید.",pgRenewSuggestionKeyboard($sid,$buyType));
        exit;
    }
}
if(preg_match('/^selectServer(?<continue>Continue)?(?<serverId>\d+)_(?<buyType>\w+)$/',$data, $match) && ($botState['sellState']=="on" || ($from_id == $admin || $userInfo['isAdmin'] == true)) ) {
    $sid = (int)$match['serverId'];
    try{
        $allowed=deltaShopServers($from_id);
        if(!$allowed){alert($mainValues['no_server_available'],true);exit;}
        if($sid!==0 && !in_array($sid,$allowed,true)){
            alert('این سرور برای شما در دسترس نیست.',true);exit;
        }
        $ids=$sid===0?$allowed:[$sid];
        $canRenew=$sid===0 || in_array($sid,deltaShopServers($from_id,true),true);
        if(empty($match['continue']) && $canRenew && pgUserRenewSuggestionEnabled($from_id) && pgHasRenewableOrders($from_id,$sid)){
            smartSendOrEdit($message_id,"🔔 شما قبلاً از این پنل اشتراک دارید.\n\nمی‌توانید اشتراک قبلی را تمدید کنید یا برای شخص دیگری اشتراک جدید بخرید.\nتمدید اجباری نیست.",pgRenewSuggestionKeyboard($sid,$match['buyType']));
            exit();
        }
        $stmt=$connection->prepare("SELECT DISTINCT c.id,c.title FROM server_categories c
             INNER JOIN server_plans p ON p.catid=c.id WHERE c.parent=0
             AND p.server_id IN (".implode(',',$ids).") AND p.active=1 AND p.price<>0 ORDER BY c.id ASC");
        $stmt->execute();
        $respd=$stmt->get_result();
        $stmt->close();

        $keyboard=[];
        if($respd){
            while($file=$respd->fetch_assoc()){
                $id=(int)$file['id'];
                $name=trim((string)$file['title']);
                if($name==='') $name='دسته‌بندی #'.$id;
                $keyboard[]=['text'=>$name,'callback_data'=>"selectCategory{$id}_{$sid}_{$match['buyType']}"];
            }
        }
        if(empty($keyboard)){
            alert($mainValues['category_not_avilable'] ?? 'هیچ دسته‌بندی فعالی برای این سرور وجود ندارد',true);
            exit();
        }

        $back=(!empty($match['continue']) && $canRenew && pgUserRenewSuggestionEnabled($from_id) && pgHasRenewableOrders($from_id,$sid))
            ? 'pgRenewPrompt'.$sid.'_'.$match['buyType'] : deltaShopReturn($match['buyType']);
        $keyboard[]=['text'=>$buttonValues['back_button']??'🔙 بازگشت','callback_data'=>$back];
        $keyboard=array_chunk($keyboard,1);
        $txt=$mainValues['buy_sub_select_category'] ?? "2️⃣ مرحله دوم:\n\nدسته‌بندی مورد نظرت رو انتخاب کن";
        $txt=appendUserDiscountLine($from_id,deltaShopStepText($txt));
        smartSendOrEdit($message_id,$txt,json_encode(['inline_keyboard'=>$keyboard],JSON_UNESCAPED_UNICODE));
        exit();
    }catch(Throwable $e){
        error_log('selectServer callback failed | child='.(int)($GLOBALS['currentBotInstanceId']??0).' | server='.$sid.' | '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
        alert('خطا در دریافت دسته‌بندی‌های سرور. جزئیات برای مدیر ثبت شد.',true);
        if($from_id == $admin || $userInfo['isAdmin'] == true){
            sendMessage("❌ خطای انتخاب سرور\n\nسرور: {$sid}\nخطا: <code>".htmlspecialchars($e->getMessage(),ENT_QUOTES,'UTF-8')."</code>",null,'HTML');
        }
        exit();
    }
}

if(preg_match('/selectCategory(?<categoryId>\d+)_(?<serverId>\d+)_(?<buyType>\w+)/',$data,$match) && ($botState['sellState']=="on" || $from_id == $admin || $userInfo['isAdmin'] == true)) {
    $call_id = $match['categoryId'];
    $sid = $match['serverId'];
    $allowed=deltaShopServers($from_id);
    $ids=(int)$sid===0?$allowed:array_intersect($allowed,[(int)$sid]);
    if(!$ids){alert($mainValues['no_server_available'],true);exit;}
    $stmt=$connection->prepare("SELECT * FROM server_plans WHERE server_id IN (".implode(',',$ids).")
        AND price<>0 AND catid=? AND active=1 ORDER BY id ASC");
    $stmt->bind_param("i",$call_id);
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows==0){
        alert($mainValues['no_plan_available']); 
    }else{
        alert($mainValues['receive_plans']);
        $keyboard = [];
        $planServers=[];
        while($file = $respd->fetch_assoc()){
            $actualServer=(int)$file['server_id'];
            $planServers[$actualServer]=true;
            $id = $file['id'];
            $name = $file['title'];
            $price = $file['price'];
            if($userInfo['is_agent'] == true && ($match['buyType'] == "one" || $match['buyType'] == "much")){
                $discounts = json_decode($userInfo['discount_percent'],true);
                if($botState['agencyPlanDiscount']=="on") $discount = $discounts['plans'][$id]?? $discounts['normal'];
                else $discount = $discounts['servers'][$actualServer]?? $discounts['normal'];
                
                $price -= floor($price * $discount / 100);
            }
    $price = applyUserPercentDiscount($from_id, (int)$price);
            $price = ($price == 0) ? 'رایگان' : number_format($price).' تومان ';
            $keyboard[] = ['text' => "$name - $price", 'callback_data' => "selectPlan{$id}_{$call_id}_{$match['buyType']}"];
        }
        if($botState['plandelkhahState'] == "on" && $match['buyType'] != "much"){
            foreach(array_keys($planServers) as $server){
                $label=$mainValues['buy_custom_plan'].(count($planServers)>1?' #'.$server:'');
                $keyboard[]=['text'=>$label,'callback_data'=>"selectCustomPlan{$call_id}_{$server}_{$match['buyType']}"];
            }
        }
        $keyboard[]=['text'=>$buttonValues['back_button']??'🔙 بازگشت','callback_data'=>"selectServerContinue{$sid}_{$match['buyType']}"];
        $keyboard = array_chunk($keyboard,1);
        $txt = deltaShopStepText($mainValues['buy_sub_select_plan']);
        $txt = appendUserDiscountLine($from_id, $txt);
        smartSendOrEdit($message_id,$txt, json_encode(['inline_keyboard'=>$keyboard]));
    }

}
if(preg_match('/selectCustomPlan(?<categoryId>\d+)_(?<serverId>\d+)_(?<buyType>\w+)/',$data,$match) && ($botState['sellState']=="on" || $from_id == $admin || $userInfo['isAdmin'] == true)) {
    $call_id = $match['categoryId'];
    $sid = $match['serverId'];
    if(!userCanAccessServer($from_id, $sid) && $from_id != $admin && $userInfo['isAdmin'] != true){
        alert('این سرور برای شما مجاز نیست');
        exit();
    }
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `server_id`=? and `catid`=? and `active`=1 order by `id` asc");
    $stmt->bind_param("ii", $sid, $call_id);
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    alert($mainValues['receive_plans']);
    $keyboard = [];
    while($file = $respd->fetch_assoc()){
        $id = $file['id'];
        $name = preg_replace("/پلن\s(\d+)\sگیگ\s/","",$file['title']);
        $keyboard[] = ['text' => "$name", 'callback_data' => "selectCustomePlan{$id}_{$call_id}_{$match['buyType']}"];
    }
    $keyboard[] = ['text' => $buttonValues['back_button']??'🔙 بازگشت', 'callback_data' => "selectCategory{$call_id}_0_{$match['buyType']}"];
    $keyboard = array_chunk($keyboard,1);
    smartSendOrEdit($message_id, $mainValues['select_one_plan_to_edit'], json_encode(['inline_keyboard'=>$keyboard]));

}
if(preg_match('/selectCustomePlan(?<planId>\d+)_(?<categoryId>\d+)_(?<buyType>\w+)/',$data, $match) && ($botState['sellState']=="on" ||$from_id == $admin)){
	delMessage();
	$price = $botState['gbPrice'];
	if($match['buyType'] == "one" && $userInfo['is_agent'] == true){ 
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ?");
        $stmt->bind_param("i", $match[1]);
        $stmt->execute();
        $serverId = $stmt->get_result()->fetch_assoc()['server_id'];
        $stmt->close();

        $discounts = json_decode($userInfo['discount_percent'],true);
        if($botState['agencyPlanDiscount']=="on") $discount = $discounts['plans'][$match[1]]?? $discounts['normal'];
        else $discount = $discounts['servers'][$serverId]?? $discounts['normal'];
        $price -= floor($price * $discount / 100);
                $price = applyUserPercentDiscount($from_id, $price);
	}
	sendMessage(str_replace("VOLUME-PRICE", $price, $mainValues['customer_custome_plan_volume']),$cancelKey);
	setUser("selectCustomPlanGB" . $match[1] . "_" . $match[2] . "_" . $match['buyType']);
}
if(preg_match('/selectCustomPlanGB(?<planId>\d+)_(?<categoryId>\d+)_(?<buyType>\w+)/',$userInfo['step'], $match) && ($botState['sellState']=="on" ||$from_id == $admin) && $text != $buttonValues['cancel']){
    if(!is_numeric($text)){
        sendMessage("😡|لطفا فقط عدد ارسال کن");
        exit();
    }
    elseif($text <1){
        sendMessage("لطفا عددی بزرگتر از 0 وارد کن");
        exit();
    }
    elseif(strstr($text,".")){
        sendMessage(" عدد اعشاری مجاز نیست");
        exit();
    }
    elseif(substr($text, 0, 1) == '0'){
        sendMessage("❌عدد وارد شده نمیتواند با 0 شروع شود!");
        exit();
    }
    
    $id = $match['planId'];
    $volumeRequest = (int)$text;
    $freeVolumeQuota = false;
    $freeVolumeRemain = null;
    if($from_id != $admin && $userInfo['isAdmin'] != true){
        $buyErr = null;
        if(!userCanBuyVolume($from_id, $volumeRequest, $buyErr)){
            sendMessage($buyErr, null, 'HTML');
            exit();
        }
        $freeVolumeQuota = userHasFreeVolumeQuota($from_id, $volumeRequest, $freeVolumeRemain);
    }
    $price = $botState['dayPrice'];
	if($match['buyType'] == "one" && $userInfo['is_agent'] == true){
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $serverId = $stmt->get_result()->fetch_assoc()['server_id'];
        $stmt->close();

        $discounts = json_decode($userInfo['discount_percent'],true);
        if($botState['agencyPlanDiscount']=="on") $discount = $discounts['plans'][$id]?? $discounts['normal'];
        else $discount = $discounts['servers'][$serverId]?? $discounts['normal'];
        $price -= floor($price * $discount / 100);
                $price = applyUserPercentDiscount($from_id, $price);
	}
    
	sendMessage(str_replace("DAY-PRICE", $price, $mainValues['customer_custome_plan_day']));
	setUser("selectCustomPlanDay" . $id . "_" . $match['categoryId'] . "_" . $text . "_" . $match['buyType']);
}
if((preg_match('/selectCustomPlanDay(?<planId>\d+)_(?<categoryId>\d+)_(?<accountCount>\d+)_(?<buyType>\w+)/',$userInfo['step'], $match)) && ($botState['sellState']=="on" ||$from_id == $admin) && $text != $buttonValues['cancel']){
    if(!is_numeric($text)){
        sendMessage("😡|لطفا فقط عدد ارسال کن");
        exit();
    }
    elseif($text <1){
        sendMessage("لطفا عددی بزرگتر از 0 وارد کن");
        exit();
    }
    elseif(strstr($text,".")){
        sendMessage("عدد اعشاری مجاز نیست");
        exit();
    }
    elseif(substr($text, 0, 1) == '0'){
        sendMessage("❌عدد وارد شده نمیتواند با 0 شروع شود!");
        exit();
    }

	sendMessage($mainValues['customer_custome_plan_name']);
	setUser("enterCustomPlanName" . $match['planId'] . "_" . $match['categoryId'] . "_" . $match['accountCount'] . "_" . $text . "_" . $match['buyType']);
}
if((preg_match('/^discountCustomPlanDay(\d+)/',$userInfo['step'], $match) || preg_match('/enterCustomPlanName(\d+)_(\d+)_(\d+)_(\d+)_(?<buyType>\w+)/',$userInfo['step'], $match)) && ($botState['sellState']=="on" ||$from_id ==$admin) && $text != $buttonValues['cancel']){
    if(preg_match('/^discountCustomPlanDay/', $userInfo['step'])){
        $rowId = $match[1];

        $time = time();
        $stmt = $connection->prepare("SELECT * FROM `discounts` WHERE (`expire_date` > $time OR `expire_date` = 0) AND (`expire_count` > 0 OR `expire_count` = -1) AND `hash_id` = ?");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $list = $stmt->get_result();
        $stmt->close();
        
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `id` = ?");
        $stmt->bind_param("i", $rowId);
        $stmt->execute();
        $payInfo = $stmt->get_result()->fetch_assoc();
        $hash_id = $payInfo['hash_id'];
        $price = $payInfo['price'];
        $id = $payInfo['type'];
    	$volume = $payInfo['volume'];
        $days = $payInfo['day'];
        $accountCount = xuiResolvePayAccountCount($payInfo);
        if($accountCount <= 1) unset($accountCount);
        $stmt->close();
            
        if($list->num_rows>0 && (!function_exists('deltaDiscountAllowedForUser') || deltaDiscountAllowedForUser($text,$from_id))){
            $discountInfo = $list->fetch_assoc();
            $amount = $discountInfo['amount'];
            $type = $discountInfo['type'];
            $count = $discountInfo['expire_count'];
            $usedBy = !is_null($discountInfo['used_by'])?json_decode($discountInfo['used_by'],true):array();
            
            $canUse = $discountInfo['can_use'];
            $userUsedCount = array_count_values($usedBy)[$from_id] ?? 0;
            if($canUse == -1 || $canUse > $userUsedCount){
                $usedBy[] = $from_id;
                $encodeUsedBy = json_encode($usedBy);
                
                if ($count != -1) $query = "UPDATE `discounts` SET `expire_count` = `expire_count` - 1, `used_by` = ? WHERE `id` = ?";
                else $query = "UPDATE `discounts` SET `used_by` = ? WHERE `id` = ?";
            
                $stmt = $connection->prepare($query);
                $stmt->bind_param("si", $encodeUsedBy, $discountInfo['id']);
                $stmt->execute();
                $stmt->close();
                
                if($type == "percent"){
                    $discount = $price * $amount / 100;
                    $price -= $discount;
                    $discount = number_format($discount) . " تومان";
                }else{
                    $price -= $amount;
                    $discount = number_format($amount) . " تومان";
                }
                if($price < 0) $price = 0;
                
                $stmt = $connection->prepare("UPDATE `pays` SET `price` = ? WHERE `id` = ?");
                $stmt->bind_param("ii", $price, $rowId);
                $stmt->execute();
                $stmt->close();
                sendMessage(str_replace("AMOUNT", $discount, $mainValues['valid_discount_code']));
                $keys = json_encode(['inline_keyboard'=>[
                    [
                        ['text'=>"❤️", "callback_data"=>"deltach"]
                        ],
                    ]]);
            sendToAdmins(
                str_replace(['USERID', 'USERNAME', "NAME", "AMOUNT", "DISCOUNTCODE"], [$from_id, $username, $first_name, $discount, $text], $mainValues['used_discount_code'])
                ,$keys,null);
                }else sendMessage($mainValues['not_valid_discount_code']);
        }else sendMessage($mainValues['not_valid_discount_code']);
    }else{
        $id = $match[1];
    	$call_id = $match[2];
    	$volume = $match[3];
        $days = $match[4];
        if($match['buyType'] != "much"){
            if(preg_match('/^[a-z]+[0-9]+$/',$text)){} else{
                sendMessage($mainValues['incorrect_config_name']);
                exit();
            }
        }
    }
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? and `active`=1");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $respd = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
    $stmt->bind_param("i", $respd['catid']);
    $stmt->execute();
    $catname = $stmt->get_result()->fetch_assoc()['title'];
    $stmt->close();
    
    $name = $catname." ".$respd['title'];
    $desc = $respd['descr'];
	$sid = $respd['server_id'];
    if(!userCanAccessServer($from_id, $sid) && $from_id != $admin && $userInfo['isAdmin'] != true){
        alert('این سرور برای شما مجاز نیست');
        exit();
    }
    $requestedVolume = max(0,(int)ceil((float)$volume))*max(1,(int)($match['accountCount']??$accountCount??1));
    $resellerRequestedVolume = $requestedVolume;
    $freeVolumeQuota = false;
    $freeVolumeRemain = null;
    if($from_id != $admin && $userInfo['isAdmin'] != true){
        $buyErr = null;
        if(!userCanBuyVolume($from_id, $requestedVolume, $buyErr, $resellerRequestedVolume)){
            sendMessage($buyErr, null, 'HTML');
            exit();
        }
        $freeVolumeQuota = userHasFreeVolumeQuota($from_id, $requestedVolume, $freeVolumeRemain);
    }
	$keyboard = array();
    $token = base64_encode("{$from_id}.{$id}");

    if(!preg_match('/^discountCustomPlanDay/', $userInfo['step'])){
        $discountPrice = 0;
        $gbPrice = $botState['gbPrice'];
        $dayPrice = $botState['dayPrice'];
        
        if($userInfo['is_agent'] == true && $match['buyType'] == "one") {
            $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ?");
            $stmt->bind_param("i", $match[1]);
            $stmt->execute();
            $serverId = $stmt->get_result()->fetch_assoc()['server_id'];
            $stmt->close();
            
            $discounts = json_decode($userInfo['discount_percent'],true);
            if($botState['agencyPlanDiscount']=="on") $discount = $discounts['plans'][$id]?? $discounts['normal'];
            else $discount = $discounts['servers'][$sid]?? $discounts['normal'];
            
            $gbPrice -= floor($gbPrice * $discount /100);
            $dayPrice -= floor($dayPrice * $discount / 100);
        }
        
        $agentBought = false;
        if($userInfo['is_agent'] == 1 && ($match['buyType'] == "one" || $match['buyType'] == "much")) {
            $agentBought = true;
        }
        
        $price =  ($volume * $gbPrice) + ($days * $dayPrice);
        // per-user discount (set in user info panel)
        $price = applyUserPercentDiscount($from_id, $price);
        if(!empty($freeVolumeQuota)) $price = 0;
        $hash_id = RandomString();
        $stmt = $connection->prepare(deltaSupersedePendingInvoiceSql("DELETE FROM `pays` WHERE `user_id` = ? AND `type` = 'BUY_SUB' AND `state` = 'pending' AND `special_offer_id`=0",!empty($isChildBot)));
        $stmt->bind_param("i", $from_id);
        $stmt->execute();
        $stmt->close();

        // apply user percent discount (set in user info panel)
        $price = applyUserPercentDiscount($from_id, $price);

        $time = time();
        if(($match['buyType'] ?? '') == 'much'){
            $groupCount = (int)($match['accountCount'] ?? 1);
            if($groupCount < 1) $groupCount = 1;
            $groupMeta = json_encode(['remark' => $text, 'account_count' => $groupCount], 448);
            $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `description`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`, `agent_bought`, `agent_count`)
                                        VALUES (?, ?, ?, 'BUY_SUB', ?, ?, ?, ?, ?, 'pending', ?, ?)");
            $stmt->bind_param("ssiiiiiiii", $hash_id, $groupMeta, $from_id, $id, $volume, $days, $price, $time, $agentBought, $groupCount);
        }else{
            $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `description`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`, `agent_bought`)
                                        VALUES (?, ?, ?, 'BUY_SUB', ?, ?, ?, ?, ?, 'pending', ?)");
            $stmt->bind_param("ssiiiiiii", $hash_id, $text, $from_id, $id, $volume, $days, $price, $time, $agentBought);
        }
        $stmt->execute();
        $rowId = $stmt->insert_id;
        $stmt->close();
        $bfCustom=bfApplyInvoice($hash_id);
        if($bfCustom!==null)$price=$bfCustom;
        if($freeVolumeQuota && (int)$price===0)deltaQuotaMarkInvoice($hash_id,$from_id,$requestedVolume);
        elseif((int)$price!==0)$freeVolumeQuota=false;
    }
    
    
    if(!empty($freeVolumeQuota)){
        $keyboard[] = [['text' => '🎁 دریافت از سهمیه خرید', 'callback_data' => "payCustomWithWallet$hash_id"]];
    }else{
        if($botState['cartToCartState'] == "on") $keyboard[] = [['text' => $buttonValues['cart_to_cart'],  'callback_data' => "payCustomWithCartToCart$hash_id"]];
        if($botState['nowPaymentOther'] == "on") $keyboard[] = [['text' => $buttonValues['now_payment_gateway'],  'url' => $botUrl . "pay/?nowpayment&hash_id=" . $hash_id]];
        if($botState['zarinpal'] == "on") $keyboard[] = [['text' => $buttonValues['zarinpal_gateway'],  'url' => $botUrl . "pay/?zarinpal&hash_id=" . $hash_id]];
        if($botState['nextpay'] == "on") $keyboard[] = [['text' => $buttonValues['nextpay_gateway'],  'url' => $botUrl . "pay/?nextpay&hash_id=" . $hash_id]];
        if($botState['weSwapState'] == "on") $keyboard[] = [['text' => $buttonValues['weswap_gateway'],  'callback_data' => "payWithWeSwap" . $hash_id]];
        if($botState['walletState'] == "on") $keyboard[] = [['text' => $buttonValues['pay_with_wallet'],  'callback_data' => "payCustomWithWallet$hash_id"]];
        if($botState['tronWallet'] == "on") $keyboard[] = [['text' => $buttonValues['tron_gateway'],  'callback_data' => "payWithTronWallet" . $hash_id]];
    if(($botState['usdtState'] ?? 'off') == "on" && !empty($paymentKeys['usdtwallet'])) $keyboard[] = [['text' => '💵 پرداخت ارزی (USDT)', 'callback_data' => "payWithUsdt" . $hash_id]];
    }

    if(!preg_match('/^discountCustomPlanDay/', $userInfo['step'])) $keyboard[] = [['text' => " 🎁 نکنه کد تخفیف داری؟ ",  'callback_data' => "haveDiscountCustom_" . $rowId]];
    $keyboard[] = [['text' => '🔁 تغییر پلن', 'callback_data' => "selectCategory{$call_id}_{$sid}_{$match['buyType']}"]];
	$keyboard[] = [['text' => $buttonValues['back_to_main'], 'callback_data' => "mainMenu"]];
    $price = ($price == 0) ? 'رایگان' : number_format($price).' تومان ';
    sendMessage(deltaAppendTracking(str_replace(['VOLUME', 'DAYS', 'PLAN-NAME', 'PRICE', 'DESCRIPTION'], [$volume, $days, $name, $price, $desc], $mainValues['buy_subscription_detail']),$hash_id),json_encode(['inline_keyboard'=>$keyboard]), "HTML");
    setUser();
}
if(preg_match('/^haveDiscount(.+?)_(.*)/',$data,$match)){
    if(preg_match('/_(\d+)$/D',(string)$data,$bfCouponRow) && bfFindInvoiceId((int)$bfCouponRow[1])){
        answerQuery('تخفیف جشنواره قبلاً روی فاکتور اعمال شده و قابل جمع با کد تخفیف دیگر نیست.',true); exit;
    }
    delMessage();
    sendMessage($mainValues['insert_discount_code'],$cancelKey);
    if($match[1] == "Custom") setUser('discountCustomPlanDay' . $match[2]);
    elseif($match[1] == "SelectPlan") setUser('discountSelectPlan' . $match[2]);
    elseif($match[1] == "Renew") setUser('discountRenew' . $match[2]);
}
if($data=="getTestAccount"){
    // per-user free trial restriction/limit
    $testLimit = getSettingValue("USER_TEST_LIMIT_" . $from_id, null);
    if($testLimit !== null){
        $testLimit = (int)$testLimit;
        if($testLimit === 0 && $from_id != $admin && $userInfo['isAdmin'] != true){
            alert("⛔️ اکانت تست برای شما غیرفعال است.");
            exit();
        }
    }
    if($userInfo['freetrial'] != null && $from_id != $admin && $userInfo['isAdmin'] != true){
        alert("شما اکانت تست را قبلا استفاده کرده اید");
        exit();
    }
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `price`=0");
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    
    if($respd->num_rows > 0){
        alert($mainValues['receving_information']);
    	$keyboard = array();
        while ($row = $respd->fetch_assoc()){
            $id = $row['id'];
            $catInfo = $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
            $catInfo->bind_param("i", $row['catid']);
            $catInfo->execute();
            $catname = $catInfo->get_result()->fetch_assoc()['title'];
            $catInfo->close();
            
            $name = $catname." ".$row['title'];
            $price =  $row['price'];
            $desc = $row['descr'];
        	$sid = $row['server_id'];

            $keyboard[] = [['text' => $name, 'callback_data' => "freeTrial{$id}_normal"]];

        }
    	$keyboard[] = [['text' => $buttonValues['back_to_main'], 'callback_data' => "mainMenu"]];
        smartSendOrEdit($message_id,"لطفا یکی از کلید های زیر را انتخاب کنید", json_encode(['inline_keyboard'=>$keyboard]), "HTML");
    }else alert("این بخش موقتا غیر فعال است");
}

// ---------- Customer secret purchase shortcut ----------
// No customer-facing button is shown. When the user is idle, a configured code such as 50-60
// routes directly into the normal selectPlan invoice flow.
$secretCodeTriggered = false;
if(($userInfo['step'] ?? 'none') === 'none' && isset($text) && is_string($text) && preg_match('/^\d{1,5}-\d{1,4}$/',trim($text)) && ($botState['sellState']=="on" || $from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureServerPlansQuotaSchema();
    $secretInput=trim($text);
    $stmt=$connection->prepare(
        "SELECT sp.`id`,sp.`catid`,sp.`server_id`,sp.`active`,si.`active` AS server_active,si.`state` AS server_state,si.`ucount`
         FROM `server_plans` sp
         LEFT JOIN `server_info` si ON si.`id`=sp.`server_id`
         WHERE sp.`secret_code`=? AND sp.`active`=1
         LIMIT 1"
    );
    if($stmt){
        $stmt->bind_param('s',$secretInput); $stmt->execute(); $secretPlan=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if($secretPlan){
            $secretSid=(int)$secretPlan['server_id'];
            if((int)($secretPlan['server_active']??0)!==1 || (int)($secretPlan['server_state']??0)!==1 || (int)($secretPlan['ucount']??0)<=0){
                sendMessage('❌ این پلن در حال حاضر قابل خرید نیست.');
                exit;
            }
            if(!userCanAccessServer($from_id,$secretSid) && $from_id != $admin && $userInfo['isAdmin'] != true){
                sendMessage('❌ این پلن برای حساب شما قابل خرید نیست.');
                exit;
            }
            $secretCodeTriggered=true;
            $data='selectPlan'.(int)$secretPlan['id'].'_'.(int)$secretPlan['catid'].'_secret';
        }
    }
}

if(preg_match('/^npvPublicKeyForPlan(\d+)_(\d+)_(\w+)_([^\s]*)$/', $userInfo['step'], $npvMatch) && $text != $buttonValues['cancel']){
    $publicKeyInput = trim((string)$text);
    if(!function_exists('npvIsValidPublicKey') || !npvIsValidPublicKey($publicKeyInput)){
        sendMessage('⚠️ Public Key نامعتبر است. از داخل NPV Tunnel به More ← My Public Key بروید، روی Public Key بزنید و همان متن کپی‌شده را ارسال کنید.', $cancelKey);
        exit();
    }
    // مهم: setUser مقدار $userInfo را در همین اجرای فعلی رفرش نمی‌کند؛
    // پس برای اینکه دوباره Public Key پرسیده نشود، همین مقدار را موقتاً نگه می‌داریم.
    $npvJustReceivedPublicKey = $publicKeyInput;
    $npvTemp='__NPV_PUBLIC_KEY__=' . $publicKeyInput;
    $offerMarkerId=specialOfferIdFromTemp($userInfo['temp'] ?? '');
    if($offerMarkerId>0) $npvTemp.="\n__SPECIAL_OFFER_ID__=".$offerMarkerId;
    setUser($npvTemp, 'temp');
    if(is_array($userInfo)) $userInfo['temp']=$npvTemp;
    setUser();
    $data = 'selectPlan' . $npvMatch[1] . '_' . $npvMatch[2] . '_' . $npvMatch[3];
    $text = '';
}
if(preg_match('/^npvPublicKeyForOrder(\d+)$/', $userInfo['step'], $npvOrderMatch) && $text != $buttonValues['cancel']){
    $publicKeyInput = trim((string)$text);
    if(!function_exists('npvIsValidPublicKey') || !npvIsValidPublicKey($publicKeyInput)){
        sendMessage('⚠️ Public Key نامعتبر است. از More ← My Public Key در NPV Tunnel کپی و ارسال کنید.', $cancelKey);
        exit();
    }
    $npvOrderIdForKey = (int)$npvOrderMatch[1];
    $stmt = $connection->prepare("SELECT `remark` FROM `orders_list` WHERE `id`=? AND `userid`=? AND `status`=1 LIMIT 1");
    $stmt->bind_param('ii', $npvOrderIdForKey, $from_id);
    $stmt->execute();
    $npvKeyOrder = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$npvKeyOrder){ setUser(); sendMessage('⚠️ سفارش پیدا نشد.'); exit(); }
    npvSavePublicKeyForRemark((string)$npvKeyOrder['remark'], $publicKeyInput);
    setUser();
    $data = 'sendNpvOrderFile' . $npvOrderIdForKey;
    $text = '';
}
if((preg_match('/^discountSelectPlan(\d+)_(\d+)_(\d+)/',$userInfo['step'],$match) || 
    preg_match('/selectPlan(\d+)_(\d+)_(?<buyType>\w+)/',$userInfo['step'], $match) || 
    preg_match('/enterAccountName(\d+)_(\d+)_(?<buyType>\w+)/',$userInfo['step'], $match) || 
    preg_match('/selectPlan(\d+)_(\d+)_(?<buyType>\w+)/',$data, $match)) && 
    ($botState['sellState']=="on" ||$from_id ==$admin) && 
    $text != $buttonValues['cancel']){
    if(preg_match('/^discountSelectPlan/', $userInfo['step'])){
        $rowId = $match[3];
        
        $time = time();
        $stmt = $connection->prepare("SELECT * FROM `discounts` WHERE (`expire_date` > $time OR `expire_date` = 0) AND (`expire_count` > 0 OR `expire_count` = -1) AND `hash_id` = ?");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $list = $stmt->get_result();
        $stmt->close();
        
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `id` = ?");
        $stmt->bind_param("i", $rowId);
        $stmt->execute();
        $payInfo = $stmt->get_result()->fetch_assoc();
        $hash_id = $payInfo['hash_id'];
        if(!$payInfo || (int)$payInfo['user_id']!==(int)$from_id || $payInfo['state']!=='pending'
            || $payInfo['type']!=='BUY_SUB' || !deltaInvoiceLegacyAllowed($rowId,'coupon')){setUser();exit;}
        $afterDiscount = $payInfo['price'];
        $stmt->close();
        if($payInfo && (int)($payInfo['special_offer_id'] ?? 0)>0 && !specialOfferReservationIsValid($payInfo,true)){
            $expiryStmt=$connection->prepare("UPDATE `pays` SET `special_offer_expiry_notified`=1 WHERE `hash_id`=?");
            $expiryHash=(string)$payInfo['hash_id'];
            $expiryStmt->bind_param('s',$expiryHash); $expiryStmt->execute(); $expiryStmt->close();
            sendMessage("⌛️ ۵ دقیقه شما تمام شد و خرید شما لغو شد.\n\nاز صفحه پیشنهاد امروز دوباره فاکتور بسازید.");
            setUser(); setUser('','temp');
            exit();
        }
        
        if($list->num_rows>0 && (!function_exists('deltaDiscountAllowedForUser') || deltaDiscountAllowedForUser($text,$from_id))){
            $discountInfo = $list->fetch_assoc();
            $amount = $discountInfo['amount'];
            $type = $discountInfo['type'];
            $count = $discountInfo['expire_count'];
            $canUse = $discountInfo['can_use'];
            $usedBy = !is_null($discountInfo['used_by'])?json_decode($discountInfo['used_by'],true):array();
            $userUsedCount = array_count_values($usedBy)[$from_id] ?? 0;
            if($canUse == -1 || $canUse > $userUsedCount){
                $usedBy[] = $from_id;
                $encodeUsedBy = json_encode($usedBy);
                
                if ($count != -1) $query = "UPDATE `discounts` SET `expire_count` = `expire_count` - 1, `used_by` = ? WHERE `id` = ?";
                else $query = "UPDATE `discounts` SET `used_by` = ? WHERE `id` = ?";
    
                $stmt = $connection->prepare($query);
                $stmt->bind_param("si", $encodeUsedBy, $discountInfo['id']);
                $stmt->execute();
                $stmt->close();
                
                if($type == "percent"){
                    $discount = $afterDiscount * $amount / 100;
                    $afterDiscount -= $discount;
                    $discount = number_format($discount) . " تومان";
                }else{
                    $afterDiscount -= $amount;
                    $discount = number_format($amount) . " تومان";
                }
                if($afterDiscount < 0) $afterDiscount = 0;
                
                $stmt = $connection->prepare("UPDATE `pays` SET `price` = ? WHERE `id` = ?");
                $stmt->bind_param("ii", $afterDiscount, $rowId);
                $stmt->execute();
                $stmt->close();
                sendMessage(str_replace("AMOUNT", $discount, $mainValues['valid_discount_code']));
                $keys = json_encode(['inline_keyboard'=>[
                    [
                        ['text'=>"❤️", "callback_data"=>"deltach"]
                        ],
                    ]]);
                sendToAdmins(
                    str_replace(['USERID', 'USERNAME', "NAME", "AMOUNT", "DISCOUNTCODE"], [$from_id, $username, $first_name, $discount, $text], $mainValues['used_discount_code'])
                    ,$keys,null);
            }else sendMessage($mainValues['not_valid_discount_code']);
        }else sendMessage($mainValues['not_valid_discount_code']);
        setUser();
    }elseif(isset($data)) delMessage();


    if($botState['remark'] ==  "manual" && preg_match('/^selectPlan/',$data) && $match['buyType'] != "much" && ($match['buyType'] ?? '') != 'secret' && empty($secretCodeTriggered)){
        sendMessage($mainValues['customer_custome_plan_name'], $cancelKey);
        setUser('enterAccountName' . $match[1] . "_" . $match[2] . "_" . $match['buyType']);
        exit();
    }

    $remark = "";
    // خرید گروهی: اطلاعات پلن و نوع خرید باید از step فعلی دوباره استخراج شود.
    // نسخه قبلی فقط preg_match را اجرا می‌کرد ولی نتیجه را در $match نمی‌ریخت؛
    // بنابراین accountCount در ادامه از بین می‌رفت و سفارش با تعداد پیش‌فرض 1 ساخته می‌شد.
    $stepPlanMatch = [];
    if(preg_match('/^selectPlan(\d+)_(\d+)_(?<buyType>\w+)$/', (string)$userInfo['step'], $stepPlanMatch)){
        $match = $stepPlanMatch;
        if(($match['buyType'] ?? '') == "much"){
            $normalizedCount = trim((string)$text);
            if(!preg_match('/^[1-5]$/', $normalizedCount)){
                if(is_numeric($normalizedCount) && (int)$normalizedCount > 5){
                    sendMessage('حداکثر تعداد خرید گروهی 5 عدد است');
                }elseif(is_numeric($normalizedCount)){
                    sendMessage($mainValues['send_positive_number']);
                }else{
                    sendMessage($mainValues['send_only_number']);
                }
                exit();
            }
            $accountCount = (int)$normalizedCount;
            $groupTemp = json_encode(['group_count'=>$accountCount], JSON_UNESCAPED_UNICODE);
            $stmtGc=$connection->prepare("UPDATE `users` SET `temp`=? WHERE `userid`=?");
            $stmtGc->bind_param('si',$groupTemp,$from_id); $stmtGc->execute(); $stmtGc->close();
            setUser();
        }
    }
    elseif(preg_match("/enterAccountName(\d+)_(\d+)/",$userInfo['step'])){
        if(preg_match('/^[a-z]+[0-9]+$/',$text)){
            $remark = $text;
            setUser();
        } else{
            sendMessage($mainValues['incorrect_config_name']);
            exit();
        }
    }
    else{
        if($match['buyType'] == "much"){
            setUser($data);
            sendMessage(str_replace(['6 عدد','۶ عدد'],'5 عدد',$mainValues['enter_account_amount']), $cancelKey);
            exit();
        }
    }
    
    
    $id = $match[1];
	$call_id = $match[2];
    alert($mainValues['receving_information']);
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? and `active`=1");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $respd = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    if(function_exists('npvPlanIsLockedPasarguard') && npvPlanIsLockedPasarguard($respd)){
        if(($match['buyType'] ?? '') == 'much'){
            sendMessage('❌ پلن نامحدود قفل‌شونده فقط به‌صورت تکی قابل خرید است.');
            setUser();
            exit();
        }
        $savedPublicKeyForNpv = isset($npvJustReceivedPublicKey) ? trim((string)$npvJustReceivedPublicKey) : '';
        if($savedPublicKeyForNpv === '' && preg_match('/__NPV_PUBLIC_KEY__=([^\r\n]+)/u', (string)($userInfo['temp'] ?? ''), $dm)) $savedPublicKeyForNpv = trim($dm[1]);
        if($savedPublicKeyForNpv === ''){
            $remarkEncodedForNpv = rawurlencode((string)$remark);
            sendMessage("🔐 این پلن نامحدود فقط و فقط مخصوص برنامه  NapsternetV است و حتما باید اخرین نسخه برنامه روی گوشیتون نصب باشه .

📱مخصوص ایفون و اندروید میباشد برای ویندوز نمیشه❌

⚠️ لطفاً Public Key برنامه NPV Tunnel را ارسال کنید تا فایل مخصوص همان برنامه آماده شود.

💠 در برنامه به More ← My Public Key بروید، روی Public Key بزنید تا کپی شود و آن را اینجا بفرستید.

🔐 فقط Public Key را بفرستید؛ Private Key را برای هیچ‌کس ارسال نکنید.", $cancelKey, 'HTML');
            setUser('npvPublicKeyForPlan' . $id . '_' . $call_id . '_' . ($match['buyType'] ?? 'none') . '_' . $remarkEncodedForNpv);
            exit();
        }
        if(isset($npvMatch[4])) $remark = rawurldecode((string)$npvMatch[4]);
    }

    $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
    $stmt->bind_param("i", $respd['catid']);
    $stmt->execute();
    $catname = $stmt->get_result()->fetch_assoc()['title'];
    $stmt->close();
    
    $name = $catname." ".$respd['title'];
    $desc = $respd['descr'];
	$sid = $respd['server_id'];
    $bfDedicated=(($match['buyType']??'')==='bf');
    if($bfDedicated && !bfIsCheckoutPlanAllowed((int)$id,(int)$from_id)){
        sendMessage('❌ این پلن دیگر در جشنواره فعال یا قابل خرید نیست. از بخش بلک فرایدی دوباره انتخاب کن.');
        setUser('none','step');
        exit();
    }
    $specialOffer = $bfDedicated ? null : specialOfferCurrentForPlan($id, $match['buyType'] ?? '');
    if($specialOffer){
        $existingInvoice=specialOfferFindPendingInvoice((int)$specialOffer['id'],$from_id);
        if($existingInvoice){
            $existingTimer=specialOfferInvoiceTimerText($existingInvoice);
            if(isset($update->callback_query)) alert("شما قبلاً یک فاکتور ساخته‌اید.\n⏳ زمان باقی‌مانده: {$existingTimer}\nتا پایان این زمان نمی‌توانید فاکتور جدید بسازید.",true);
            specialOfferScheduleInvoiceExpiry($existingInvoice);
            smartSendOrEdit(
                $message_id,
                specialOfferBuildInvoiceMessage($existingInvoice,(int)($userInfo['wallet'] ?? 0)),
                specialOfferInvoiceKeyboard((string)$existingInvoice['hash_id']),
                'HTML'
            );
            exit();
        }
        // Re-check after every intermediate checkout step (manual account name,
        // device id, discount code, etc.) so stale or forged callbacks cannot
        // bypass the per-user purchase cap.
        specialOfferSyncCompletedSales();
        $checkoutAllowance=specialOfferUserLimitInfo($specialOffer,$from_id);
        if(!$checkoutAllowance['can_buy']){
            $limitMessage='سهمیه خرید شما از این پیشنهاد تمام شده است.';
            if(isset($update->callback_query)) alert($limitMessage,true); else sendMessage($limitMessage);
            setUser(); setUser('','temp');
            exit();
        }
    }
    $requestedVolume = getPlanQuotaChargeVolume($respd,1)*max(1,(int)($accountCount??1));
    $resellerRequestedVolume = function_exists('getResellerPlanQuotaChargeVolume') ? getResellerPlanQuotaChargeVolume($respd, (isset($accountCount) ? (int)$accountCount : 1)) : $requestedVolume;
    $freeVolumeQuota = false;
    $freeVolumeRemain = null;
    if($from_id != $admin && $userInfo['isAdmin'] != true){
        $buyErr = null;
        if(!userCanBuyVolume($from_id, $requestedVolume, $buyErr, $resellerRequestedVolume)){
            sendMessage($buyErr, null, 'HTML');
            exit();
        }
        $freeVolumeQuota = userHasFreeVolumeQuota($from_id, $requestedVolume, $freeVolumeRemain);
    }
    // Festival discount replaces, and does not stack with, free quota.
    if($bfDedicated)$freeVolumeQuota=false;
	$keyboard = array();
    $price =  $respd['price'];
    if(isset($accountCount)) $price *= $accountCount;
    
    $agentBought = false;
    if($userInfo['is_agent'] == true && ($match['buyType'] == "one" || $match['buyType'] == "much")){
        $discounts = json_decode($userInfo['discount_percent'],true);
        if($botState['agencyPlanDiscount']=="on") $discount = $discounts['plans'][$id]?? $discounts['normal'];
        else $discount = $discounts['servers'][$sid]?? $discounts['normal'];
        $price -= floor($price * $discount / 100);
                $price = applyUserPercentDiscount($from_id, $price);

        $agentBought = true;
    }
    if(!empty($freeVolumeQuota)) $price = 0;
    if($specialOffer){
        // Offer price is always derived from the original plan price so the
        // amount in the offer page, pays row and invoice is identical.
        $offerCount=isset($accountCount) ? max(1,(int)$accountCount) : 1;
        $price=specialOfferApplyDiscount(((int)$respd['price'])*$offerCount,$specialOffer);
        $freeVolumeQuota=false;
    }
    $payDescription = $remark;
    if(function_exists('npvPlanIsLockedPasarguard') && npvPlanIsLockedPasarguard($respd)){
        $npvPublicKeyForPay = isset($npvJustReceivedPublicKey) ? trim((string)$npvJustReceivedPublicKey) : '';
        if($npvPublicKeyForPay === '' && preg_match('/__NPV_PUBLIC_KEY__=([^\r\n]+)/u', (string)($userInfo['temp'] ?? ''), $dm)) $npvPublicKeyForPay = trim($dm[1]);
        $payDescription = function_exists('npvBuildPayDescription') ? npvBuildPayDescription($remark, $npvPublicKeyForPay) : $remark;
    }
    if(($price == 0 or ($from_id == $admin)) && !$specialOffer && !$bfDedicated){
        if(!empty($freeVolumeQuota)){
            $hash_id = RandomString();
            $stmt = $connection->prepare(deltaSupersedePendingInvoiceSql("DELETE FROM `pays` WHERE `user_id` = ? AND `type` = 'BUY_SUB' AND `state` = 'pending' AND `special_offer_id`=0",!empty($isChildBot)));
            $stmt->bind_param("i", $from_id);
            $stmt->execute();
            $stmt->close();
            $time = time();
            if(isset($accountCount)){
                $groupMeta = json_encode(['remark'=>(string)$remark, 'account_count'=>(int)$accountCount], JSON_UNESCAPED_UNICODE);
                $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `description`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`, `agent_bought`, `agent_count`) VALUES (?, ?, ?, 'BUY_SUB', ?, '0', '0', 0, ?, 'pending', ?, ?)");
                $stmt->bind_param("ssiiiii", $hash_id, $groupMeta, $from_id, $id, $time, $agentBought, $accountCount);
            }else{
                $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `description`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`, `agent_bought`) VALUES (?, ?, ?, 'BUY_SUB', ?, '0', '0', 0, ?, 'pending', ?)");
                $stmt->bind_param("ssiiii", $hash_id, $payDescription, $from_id, $id, $time, $agentBought);
            }
            $stmt->execute();
            $stmt->close();
            deltaQuotaMarkInvoice($hash_id,$from_id,$requestedVolume);
            $keyboard[] = [['text' => '🎁 دریافت از سهمیه خرید', 'callback_data' => "payWithWallet$hash_id"]];
        }else{
            $keyboard[] = [['text' => '📥 دریافت رایگان', 'callback_data' => "freeTrial{$id}_{$match['buyType']}" . (isset($accountCount) ? ("_" . (int)$accountCount) : "")]];
            setUser($remark, 'temp');
        }
    }else{
        $token = base64_encode("{$from_id}.{$id}");
        
        if(!preg_match('/^discountSelectPlan/', $userInfo['step'])){
            $hash_id = RandomString();
            $stmt = $connection->prepare(deltaSupersedePendingInvoiceSql("DELETE FROM `pays` WHERE `user_id` = ? AND `type` = 'BUY_SUB' AND `state` = 'pending' AND `special_offer_id`=0",!empty($isChildBot)));
            $stmt->bind_param("i", $from_id);
            $stmt->execute();
            $stmt->close();
            
            // Special offers already received their exact campaign price above.
            // Normal purchases still use the account-level percentage discount.
            if(!$specialOffer && !$bfDedicated) $price = applyUserPercentDiscount($from_id, $price);

            $time = time();
            if(isset($accountCount)){
                $groupMeta = json_encode(['remark'=>(string)$remark, 'account_count'=>(int)$accountCount], JSON_UNESCAPED_UNICODE);
                $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `description`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`, `agent_bought`, `agent_count`)
                                            VALUES (?, ?, ?, 'BUY_SUB', ?, '0', '0', ?, ?, 'pending', ?, ?)");
                $stmt->bind_param("ssiiiiii", $hash_id, $groupMeta, $from_id, $id, $price, $time, $agentBought, $accountCount);
            }else{
                $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `description`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`, `agent_bought`)
                                            VALUES (?, ?, ?, 'BUY_SUB', ?, '0', '0', ?, ?, 'pending', ?)");
                $stmt->bind_param("ssiiiii", $hash_id, $payDescription, $from_id, $id, $price, $time, $agentBought);
            }
            $stmt->execute();
            $rowId = $stmt->insert_id;
            $stmt->close();
            $bfSale=$bfDedicated?bfApplyInvoice($hash_id,true):null;
            if($bfDedicated && $bfSale===null){
                // Fail closed rather than displaying a fake festival invoice at normal price.
                $cleanup=$connection->prepare("DELETE FROM pays WHERE hash_id=? AND state='pending'");
                if($cleanup){$cleanup->bind_param('s',$hash_id);$cleanup->execute();$cleanup->close();}
                sendMessage('❌ صدور فاکتور تخفیف‌دار ممکن نبود؛ شاید ظرفیت تمام شده یا جشنواره پایان یافته است. از فروشگاه بلک فرایدی دوباره انتخاب کن.');
                exit();
            }
            if($bfSale!==null)$price=$bfSale;
        }else{
            $price = applyUserPercentDiscount($from_id, $afterDiscount);
        }
        
        if($specialOffer){
            $keyboard[] = [['text' => $buttonValues['pay_with_wallet'], 'callback_data' => "payWithWallet$hash_id"]];
        }elseif(!empty($freeVolumeQuota)){
            deltaQuotaMarkInvoice($hash_id,$from_id,$requestedVolume);
            $keyboard[] = [['text' => '🎁 دریافت از سهمیه خرید', 'callback_data' => "payWithWallet$hash_id"]];
        }else{
            if($botState['cartToCartState'] == "on") $keyboard[] = [['text' => $buttonValues['cart_to_cart'],  'callback_data' => "payWithCartToCart$hash_id"]];
            if($botState['nowPaymentOther'] == "on") $keyboard[] = [['text' => $buttonValues['now_payment_gateway'],  'url' => $botUrl . "pay/?nowpayment&hash_id=" . $hash_id]];
            if($botState['zarinpal'] == "on") $keyboard[] = [['text' => $buttonValues['zarinpal_gateway'],  'url' => $botUrl . "pay/?zarinpal&hash_id=" . $hash_id]];
            if($botState['nextpay'] == "on") $keyboard[] = [['text' => $buttonValues['nextpay_gateway'],  'url' => $botUrl . "pay/?nextpay&hash_id=" . $hash_id]];
            if($botState['weSwapState'] == "on") $keyboard[] = [['text' => $buttonValues['weswap_gateway'],  'callback_data' => "payWithWeSwap" . $hash_id]];
            if($botState['walletState'] == "on") $keyboard[] = [['text' => $buttonValues['pay_with_wallet'],  'callback_data' => "payWithWallet$hash_id"]];
            if($botState['tronWallet'] == "on") $keyboard[] = [['text' => $buttonValues['tron_gateway'],  'callback_data' => "payWithTronWallet" . $hash_id]];
    if(($botState['usdtState'] ?? 'off') == "on" && !empty($paymentKeys['usdtwallet'])) $keyboard[] = [['text' => '💵 پرداخت ارزی (USDT)', 'callback_data' => "payWithUsdt" . $hash_id]];
        }
        
        if(!$specialOffer && !bfFindInvoice($hash_id) && !preg_match('/^discountSelectPlan/', $userInfo['step'])) $keyboard[] = [['text' => " 🎁 نکنه کد تخفیف داری؟ ",  'callback_data' => "haveDiscountSelectPlan_" . $match[1] . "_" . $match[2] . "_" . $rowId]];

    }
    if($specialOffer && !empty($hash_id) && !preg_match('/^discountSelectPlan/', (string)($userInfo['step'] ?? ''))){
        $offerQty=isset($accountCount)?max(1,(int)$accountCount):1;
        $offerAttachError=null;
        if(!specialOfferAttachPay($hash_id,(int)$specialOffer['id'],$offerQty,$offerAttachError)){
            $cleanupStmt=$connection->prepare("DELETE FROM `pays` WHERE `hash_id`=? AND `state`='pending'");
            $cleanupStmt->bind_param('s',$hash_id); $cleanupStmt->execute(); $cleanupStmt->close();
            if($offerAttachError==='duplicate_invoice'){
                $existingInvoice=specialOfferFindPendingInvoice((int)$specialOffer['id'],$from_id);
                if($existingInvoice){
                    $existingTimer=specialOfferInvoiceTimerText($existingInvoice);
                    if(isset($update->callback_query)) alert("شما قبلاً یک فاکتور ساخته‌اید.\n⏳ زمان باقی‌مانده: {$existingTimer}\nتا پایان این زمان نمی‌توانید فاکتور جدید بسازید.",true);
                    specialOfferScheduleInvoiceExpiry($existingInvoice);
                    smartSendOrEdit(
                        $message_id,
                        specialOfferBuildInvoiceMessage($existingInvoice,(int)($userInfo['wallet'] ?? 0)),
                        specialOfferInvoiceKeyboard((string)$existingInvoice['hash_id']),
                        'HTML'
                    );
                    exit();
                }
            }
            if($offerAttachError==='user_limit') $attachMessage='سهمیه خرید شما از این پیشنهاد تمام شده است.';
            else $attachMessage='موجودی این پیشنهاد فروخته یا همین حالا توسط کاربران دیگر رزرو شد؛ چند دقیقه دیگر دوباره بررسی کنید.';
            if(isset($update->callback_query)) alert($attachMessage,true); else sendMessage($attachMessage);
            exit();
        }
    }
    // Display exactly the amount stored for this payment. This prevents the
    // original plan price from leaking back into the invoice after any step.
    $invoiceOfferId=0;
    $invoiceReservedUntil=0;
    $specialInvoice=null;
    if(!empty($hash_id)){
        $invoiceStmt=$connection->prepare("SELECT `price`,`special_offer_id`,`special_offer_reserved_until` FROM `pays` WHERE `hash_id`=? LIMIT 1");
        $invoiceStmt->bind_param('s',$hash_id);
        $invoiceStmt->execute();
        $invoicePay=$invoiceStmt->get_result()->fetch_assoc();
        $invoiceStmt->close();
        if($invoicePay){
            $price=(int)$invoicePay['price'];
            $invoiceOfferId=(int)($invoicePay['special_offer_id'] ?? 0);
            $invoiceReservedUntil=(int)($invoicePay['special_offer_reserved_until'] ?? 0);
        }
    }
    if(!$specialOffer && $invoiceOfferId>0){
        // A discount-code round trip may no longer carry the original callback
        // data, so rebuild the offer metadata from the payment itself.
        $invoiceOfferStmt=$connection->prepare("SELECT * FROM `special_offers` WHERE `id`=? LIMIT 1");
        $invoiceOfferStmt->bind_param('i',$invoiceOfferId);
        $invoiceOfferStmt->execute();
        $specialOffer=$invoiceOfferStmt->get_result()->fetch_assoc() ?: null;
        $invoiceOfferStmt->close();
    }
    if($invoiceOfferId>0){
        $specialInvoice=specialOfferGetInvoiceByHash((string)$hash_id,$from_id);
        if(!$specialInvoice || !specialOfferReservationIsValid($specialInvoice,true)){
            alert('این فاکتور دیگر معتبر نیست؛ دوباره از پیشنهاد امروز فاکتور بسازید.',true);
            exit();
        }
        specialOfferScheduleInvoiceExpiry($specialInvoice);
        // Special-offer invoices are intentionally wallet-only and must not
        // offer a route back into the normal plan selector.
        $keyboard[]=[['text'=>'🔄 بروزرسانی تایمر','callback_data'=>'specialOfferInvoice'.$hash_id]];
        $keyboard[]=[['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']];
    }else{
        if($bfDedicated){
            $bfPeriod=bfDurationGroup($respd['days'])?:'one';
            $keyboard[] = [['text'=>'🖤 انتخاب پلن دیگر جشنواره','callback_data'=>"bfCatalog_{$bfPeriod}_0"]];
        }else{
            $keyboard[] = [['text' => '🔁 تغییر پلن', 'callback_data' => "selectCategory{$call_id}_{$sid}_{$match['buyType']}"]];
        }
	    $keyboard[] = [['text' => $buttonValues['back_to_main'], 'callback_data' => "mainMenu"]];
    }
    $priceC = ($price == 0) ? 'رایگان' : number_format($price).' تومان ';
    if($invoiceOfferId>0){
        $msg=specialOfferBuildInvoiceMessage($specialInvoice,(int)($userInfo['wallet'] ?? 0));
    }elseif(isset($accountCount)){
        $eachPrice = number_format($price / $accountCount) . " تومان";
        $currentWallet = (int)($userInfo['wallet'] ?? 0);
        $walletAfter = $currentWallet - (int)$price;
        if($walletAfter < 0) $walletAfter = 0;
        $msg = str_replace(
            ['ACCOUNT-COUNT','TOTAL-PRICE','PLAN-NAME','PRICE','DESCRIPTION','CURRENT-WALLET','WALLET-AFTER'],
            [$accountCount, $priceC, $name, $eachPrice, $desc, number_format($currentWallet), number_format($walletAfter)],
            $mainValues['buy_much_subscription_detail']
        );
    }else{
        $basePrice = (int)($respd['price'] ?? $price);
        $userDiscountPercent = getUserPercentDiscount($from_id);
        if(isset($accountCount)) $basePrice = $basePrice * (int)$accountCount;
        $discountAmount = $basePrice - (int)$price;
        if($discountAmount < 0) $discountAmount = 0;
        $discountPercent = ($basePrice > 0) ? floor(($discountAmount * 100) / $basePrice) : 0;
        $currentWallet = (int)($userInfo['wallet'] ?? 0);
        $walletAfter = $currentWallet - (int)$price;
        if($walletAfter < 0) $walletAfter = 0;
        $msg = str_replace(
            ['PLAN-NAME','BASE-PRICE','FINAL-PRICE','DESCRIPTION','CURRENT-WALLET','WALLET-AFTER','PLAN-VOLUME','PLAN-DAYS','DISCOUNT-AMOUNT','DISCOUNT-PERCENT','PRICE'],
            [$name, number_format($basePrice).' تومان', $priceC, $desc, number_format($currentWallet), number_format($walletAfter), ($respd['volume']??0), ($respd['days']??0), number_format($discountAmount), $discountPercent, $priceC],
            $mainValues['buy_subscription_detail']
        );
    }
    if($invoiceOfferId===0 && !$bfDedicated && empty($freeVolumeQuota) && !isset($accountCount)
        && $price>0 && !empty($rowId) && !empty($hash_id) && !empty($invoicePay)
        && !str_starts_with((string)($userInfo['step']??''),'discountSelectPlan')
        && !npvPlanIsLockedPasarguard($respd) && !bfFindInvoice($hash_id)
        && deltaInvoiceOpen($rowId,$hash_id,$respd,$name,$price,$keyboard))exit;
    sendMessage(deltaAppendTracking($msg.bfInvoiceNote($hash_id),$hash_id), json_encode(['inline_keyboard'=>$keyboard]), "HTML");
}
if(preg_match('/payCustomWithWallet(.*)/',$data, $match)){
    setUser();
    
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();
    
    if((int)$payInfo['user_id']!==(int)$from_id||$payInfo['state']!=='pending'||$payInfo['type']!=='BUY_SUB')exit;
    if((int)($payInfo['delta_quota_gb']??0)<0){alert('فاکتور قدیمی است؛ لطفاً فاکتور جدید بسازید.',true);exit;}
    $quotaPurchase=(int)($payInfo['delta_quota_gb']??0)>0;
    $payProvisionHash=(string)$payInfo['hash_id'];
    
    $uid = $from_id;
    $fid = $payInfo['plan_id']; 
    $volume = $payInfo['volume'];
    $days = $payInfo['day'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $date = time();
    $expire_microdate = floor(microtime(true) * 1000) + (864000 * $days * 100);
    $expire_date = $date + (86400 * $days);
    $protocol = $file_detail['protocol'];
    $price = $payInfo['price'];

    if($userInfo['wallet'] < $price){
        alert("موجودی حساب شما کم است");
        exit();
    }
    
    $server_id = $file_detail['server_id'];
    $netType = $file_detail['type'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];
    $limitip = $file_detail['limitip'];
    $rahgozar = $file_detail['rahgozar'];
    $customPath = $file_detail['custom_path'];
    $customPort = $file_detail['custom_port'];
    $customSni = $file_detail['custom_sni'];
    $accountCount = xuiResolvePayAccountCount($payInfo);
    if($accountCount < 1) $accountCount = 1;
    $eachPrice = $price / $accountCount;

    if($inbound_id != 0 && $acount < $accountCount){
        alert($mainValues['out_of_connection_capacity']);
        exit;
    }
    if($acount == 0 and $inbound_id != 0){
        alert($mainValues['out_of_connection_capacity']);
        exit;
    }
    if($inbound_id == 0) {
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if($server_info['ucount'] < $accountCount) {
            alert($mainValues['out_of_server_capacity']);
            exit;
        }
    }

    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverInfo = $stmt->get_result()->fetch_assoc();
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

    $baseRemark = function_exists('npvExtractRemarkFromPayDescription') ? npvExtractRemarkFromPayDescription($payInfo['description']) : $payInfo['description']; 

    include 'phpqrcode/qrlib.php';
    define('IMAGE_WIDTH',540);
    define('IMAGE_HEIGHT',540);

    if(!deltaWalletUserLock($uid)){alert('سفارش دیگری در حال پردازش است. دوباره تلاش کنید.',true);exit;}
    if(!deltaWalletHasFunds($uid,(int)$price)){alert('موجودی کیف پول کافی نیست.',true);exit;}
    if($quotaPurchase){
        try{deltaQuotaReserve($payInfo,$uid,deltaQuotaOrderCost($file_detail,$volume,true),$accountCount);}catch(Throwable $e){alert($e->getMessage(),true);exit;}
    }else{
        if(deltaQuotaExec($connection,"UPDATE pays SET state='processing' WHERE id=? AND user_id=? AND state='pending'",'ii',(int)$payInfo['id'],(int)$uid)!==1)exit;
    }
    register_shutdown_function(function()use($quotaPurchase,$uid,$payProvisionHash){
        try{
            if($quotaPurchase)deltaQuotaFail($uid,$payProvisionHash,false);
            else deltaWalletProvisionFail($payProvisionHash,$uid,false);
        }catch(Throwable $e){error_log('Provision cleanup failed for invoice '.hash('sha256',$payProvisionHash));}
    });
    $quotaUncertain=function($response=null)use($quotaPurchase,$uid,$payProvisionHash){
        $safe=is_object($response)&&!empty($response->no_mutation);
        if($safe&&!$quotaPurchase){
            global $connection;
            // Custom bulk purchases start at unit one; prevent replay if any
            // earlier unit already has a durable delivered order.
            $count=deltaQuotaOne($connection,"SELECT COUNT(*) AS c FROM orders_list WHERE userid=? AND transid=?",'is',(int)$uid,$payProvisionHash);
            if((int)($count['c']??0)>0)$safe=false;
        }
        if($quotaPurchase)deltaQuotaFail($uid,$payProvisionHash,$safe);
        else deltaWalletProvisionFail($payProvisionHash,$uid,$safe);
        deltaProvisionFailureReport($payProvisionHash,$uid,$response);
    };
    for($i = 1; $i <= $accountCount; $i++){
        $uniqid = generateRandomString(42,$protocol);

        $savedinfo = file_get_contents('settings/temp.txt');
        $savedinfo = explode('-',$savedinfo);
        $port = $savedinfo[0] + 1;
        $last_num = $savedinfo[1] + 1;
        $remark = $baseRemark;
        if($accountCount > 1) $remark = $baseRemark . '-' . $i;

        if($portType == "auto"){
            file_put_contents('settings/temp.txt',$port.'-'.$last_num);
        }else{
            $port = rand(1111,65000);
        }
        
        if($inbound_id == 0){    
            if($serverType == "marzban" || $serverType == "pasarguard"){
                $response = deltaServiceCreateWithRemarkRetry(fn($name)=>addMarzbanUser($server_id, $name, $volume, $days, $fid), $remark);
            }else{
                $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid); 
                if(!$response->success){
                    if(strstr($response->msg, "Duplicate email")) $remark = deltaServiceRemarkRetry((string)$remark) ?? $remark;
                    elseif(strstr($response->msg, "Port already exists")) $port = rand(1111,65000);
                    
                    $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid);
                }
            }
        }else {
            $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid); 
            if(!$response->success){
                if(strstr($response->msg, "Duplicate email")) $remark = deltaServiceRemarkRetry((string)$remark) ?? $remark;

                $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid);
            } 
        }
        
        if(is_null($response)){
            alert('❌ | 🥺 گلم ، اتصال به سرور برقرار نیست لطفا مدیر رو در جریان بزار ...');
            $quotaUncertain($response);
            exit;
        }
    	if($response == "inbound not Found"){
            alert("❌ | 🥺 سطر (inbound) با آیدی $inbound_id تو این سرور وجود نداره ، مدیر رو در جریان بزار ...");
            $quotaUncertain($response);
    		exit;
    	}
    	if(!$response->success){
            alert('❌ | 😮 وای خطا داد لطفا سریع به مدیر بگو ...');
            sendToAdmins("خطای سرور {$serverInfo['title']}:\n\n" . ($response->msg), null, null);
            $quotaUncertain($response);
            exit;
        }

        if($i == 1) alert($mainValues['sending_config_to_user']);
        
        if($serverType == "marzban" || $serverType == "pasarguard"){
            $panelPayload = xuiPreparePanelOrderPayload($server_id, $panelUrl, $serverType, $response, $remark, $inbound_id);
            $subLink = $panelPayload['subLink'];
            $token = $panelPayload['token'];
            $uniqid = $panelPayload['uuid'];
            $vraylink = $panelPayload['links'];
            $vray_link = $panelPayload['json'];
        }
        else{
            $token = RandomString(30);
            $subLink = (xuiBotStateIsOn($botState, 'subLinkState', 'on') || xuiBotStateIsOn($botState, 'qrSubState', 'off'))?xuiResolveClientSubLink($server_id, $panelUrl, $response->sub_link ?? '', $inbound_id, $uniqid, $remark):"";
        
            $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id, $rahgozar, $customPath, $customPort, $customSni);
            $vray_link = json_encode($vraylink);
        }

        $agentBought = $payInfo['agent_bought'];
    	$stmt = $connection->prepare("INSERT INTO `orders_list` 
    	    (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`, `agent_bought`)
    	    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?, ?);");
        $stmt->bind_param("sssiiisssisiiii", $uid, $token, $payProvisionHash, $fid, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $eachPrice, $date, $rahgozar, $agentBought);
        deltaQuotaStoreOrder($stmt,$uid,deltaQuotaOrderCost($file_detail,$volume,true),$payProvisionHash);
        $stmt->close();
        delMessage();
        (function_exists('npvSendManualLockRequestOrNormal') ? npvSendManualLockRequestOrNormal($uid, $protocol, $remark, $volume, $days, $botState, $serverType, $vraylink, $botUrl, $uniqid, $subLink, "mainMenu", $file_detail ?? [], $payInfo['description'] ?? '', $serverInfo ?? []) : xuiSendOrderDeliveryPhoto($uid, $protocol, $remark, $volume, $days, $botState, $serverType, $vraylink, $botUrl, $uniqid, $subLink, "mainMenu"));
    }

    if($quotaPurchase)deltaQuotaFinishPurchase($uid,$payProvisionHash);
    if(!$quotaPurchase)deltaWalletProvisionComplete($payProvisionHash,$uid,(int)$price);
    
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
        $stmt->bind_param("ii", $accountCount, $server_id);
        $stmt->execute();
        $stmt->close();
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `acount` = `acount` - ? WHERE id=?");
        $stmt->bind_param("ii", $accountCount, $fid);
        $stmt->execute();
        $stmt->close();
    }

    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"بنازم خرید جدید ❤️",'callback_data'=>"deltach"]
        ],
        ]]);
    $msg = str_replace(['TYPE', 'USER-ID', 'USERNAME', 'NAME', 'PRICE', 'REMARK', 'VOLUME', 'DAYS'],
                ['کیف پول', $from_id, $username, $first_name, $price, $baseRemark,$volume, $days], $mainValues['buy_custom_account_request']);
    $msg = deltaAppendTracking($msg,$payInfo['hash_id'] ?? $hash_id ?? '');
    sendToAdmins($msg, $keys, "html");
    notifyUserQuotaIfLow($uid);
}
if(preg_match('/^showQr(Sub|Config)(\d+)/',$data,$match)){
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `userid`=? AND `id`=?");
    $stmt->bind_param("ii", $from_id, $match[2]);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    include 'phpqrcode/qrlib.php';
    define('IMAGE_WIDTH',540);
    define('IMAGE_HEIGHT',540);
    if($match[1] == "Sub"){
        $subLink = xuiExtractOrderSubLink($order);
        if(empty($subLink)){
            answerQuery("لینک ساب پنل یافت نشد", true);
            exit;
        }
        $file = RandomString() .".png";
        $ecc = 'L';
        $pixel_Size = 11;
        $frame_Size = 0;
        
        QRcode::png($subLink, $file, $ecc, $pixel_Size, $frame_Size);
    	addBorderImage($file);
    	
    	        $bid = (int)($GLOBALS['currentBotInstanceId'] ?? 0);
        $bgPath = "settings/qrcodes/qr_main.jpg";
        if($bid > 0){
            $cand = "settings/qrcodes/qr_rb" . $bid . ".jpg";
            if(file_exists($cand)){
                $bgPath = $cand;
            }
        }
        if(!file_exists($bgPath)){
            $bgPath = "settings/QRCode.jpg";
        }
        $backgroundImage = imagecreatefromjpeg($bgPath);
        $qrImage = imagecreatefrompng($file);
        
        $qrSize = array('width' => imagesx($qrImage), 'height' => imagesy($qrImage));
        imagecopy($backgroundImage, $qrImage, 300, 300 , 0, 0, $qrSize['width'], $qrSize['height']);
        imagepng($backgroundImage, $file);
        imagedestroy($backgroundImage);
        imagedestroy($qrImage);

        $acc_text = "🌐 subscription :
<pre><code>" . htmlspecialchars($subLink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code></pre>";
        $replyMarkup = xuiBuildOrderCopyButtons([], $subLink, 'mainMenu', $order['uuid'] ?? '');
    	
        $res = sendPhoto($file, $acc_text, $replyMarkup, "HTML", $from_id);
        if(!is_object($res) || empty($res->ok)){
            $res = sendMessage($acc_text, $replyMarkup, "HTML", $from_id);
            if(!is_object($res) || empty($res->ok)) sendMessage($acc_text, null, "HTML", $from_id);
        }
        unlink($file);
    }
    elseif($match[1] == "Config"){

        
        
        $configLinks = xuiGetFreshOrderConfigLinks($order);
        if(empty($configLinks)){
            delMessage();
            exit();
        }
        $payload = $configLinks[0];
        $acc_text = xuiBuildConfigBlockHtml($botState, '', $configLinks);
        if($acc_text === '') $acc_text = '.';
        $replyMarkup = xuiBuildOrderCopyButtons($configLinks, '', 'mainMenu', $order['uuid'] ?? $uuid ?? '');
        $file = RandomString() .".png";
        $ecc = 'L';
        $pixel_Size = 11;
        $frame_Size = 0;
        
        QRcode::png($payload, $file, $ecc, $pixel_Size, $frame_Size);
    	addBorderImage($file);
    	
    	        $bid = (int)($GLOBALS['currentBotInstanceId'] ?? 0);
        $bgPath = "settings/qrcodes/qr_main.jpg";
        if($bid > 0){
            $cand = "settings/qrcodes/qr_rb" . $bid . ".jpg";
            if(file_exists($cand)){
                $bgPath = $cand;
            }
        }
        if(!file_exists($bgPath)){
            $bgPath = "settings/QRCode.jpg";
        }
        $backgroundImage = imagecreatefromjpeg($bgPath);
        $qrImage = imagecreatefrompng($file);
        
        $qrSize = array('width' => imagesx($qrImage), 'height' => imagesy($qrImage));
        imagecopy($backgroundImage, $qrImage, 300, 300 , 0, 0, $qrSize['width'], $qrSize['height']);
        imagepng($backgroundImage, $file);
        imagedestroy($backgroundImage);
        imagedestroy($qrImage);
        
    	
        $res = sendPhoto($file, $acc_text, $replyMarkup, "HTML", $from_id);
        if(!is_object($res) || empty($res->ok)){
            $fallbackMarkup = xuiBuildOrderFallbackButtons($configLinks, '', 'mainMenu', $order['uuid'] ?? $uuid ?? '');
            $res = sendPhoto($file, $acc_text, $fallbackMarkup, "HTML", $from_id);
            if(!is_object($res) || empty($res->ok)){
                $res = sendMessage($acc_text, $fallbackMarkup, "HTML", $from_id);
                if(!is_object($res) || empty($res->ok)) sendMessage($acc_text, null, "HTML", $from_id);
            }
        }
        unlink($file);
    }
}

if(preg_match('/^xuiCopyConfig_(.+)$/', $data, $match)){
    $lookupKey = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `userid`=? AND (`uuid`=? OR `token`=?) ORDER BY `id` DESC LIMIT 1");
    $stmt->bind_param("iss", $from_id, $lookupKey, $lookupKey);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if(!$order){
        answerQuery('کانفیگی پیدا نشد', true);
        exit;
    }

    $configLinks = xuiGetFreshOrderConfigLinks($order);
    if(empty($configLinks)){
        answerQuery('کانفیگی پیدا نشد', true);
        exit;
    }

    $acc_text = xuiBuildConfigBlockHtml($botState, '', $configLinks);
    if($acc_text === '') $acc_text = 'کانفیگی پیدا نشد';
    sendMessage($acc_text, null, 'HTML', $from_id);
    answerQuery('همه کانفیگ‌ها یکجا ارسال شد');
}
if(preg_match('/^xuiCopySub_(.+)$/', $data, $match)){
    $lookupKey = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `userid`=? AND (`uuid`=? OR `token`=?) ORDER BY `id` DESC LIMIT 1");
    $stmt->bind_param("iss", $from_id, $lookupKey, $lookupKey);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if(!$order){
        answerQuery('سابسکریپشنی پیدا نشد', true);
        exit;
    }

    $subLink = xuiExtractOrderSubLink($order);
    if(empty($subLink)){
        answerQuery('سابسکریپشنی پیدا نشد', true);
        exit;
    }

    sendMessage("🌐 subscription :
<pre><code>" . htmlspecialchars($subLink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code></pre>", xuiBuildOrderCopyButtons([], $subLink, 'mainMenu', $order['uuid'] ?? ''), 'HTML', $from_id);
    answerQuery('سابسکریپشن ارسال شد');
}
if(preg_match('/payCustomWithCartToCart(.*)/',$data, $match)) {
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();
    
    $fid = $payInfo['plan_id'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $server_id = $file_detail['server_id'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];


    if($acount == 0 and $inbound_id != 0){
        alert($mainValues['out_of_connection_capacity']);
        exit;
    }
    if($inbound_id == 0) {
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if((int)$server_info['ucount'] < 1) {
            alert($mainValues['out_of_server_capacity']);
            exit;
        }
    }else{
        if($acount != 0 && $acount <= 0){
            sendMessage(str_replace("AMOUNT", $acount, $mainValues['can_create_specific_account']));
            exit();
        }
    }
    
    setUser('awaitingPayChoice|' . $data);
    delMessage();
    deltaCardShowInvoice($payInfo);
    exit;
}
if(preg_match('/payCustomWithCartToCart(.*)/',$userInfo['step'], $match) and $text != $buttonValues['cancel']){
    if(isset($update->message->photo)){
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
        $stmt->bind_param("s", $match[1]);
        $stmt->execute();
        $payInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        $fid = $payInfo['plan_id'];
        $volume = $payInfo['volume'];
        $days = $payInfo['day'];
        
        setUser();
        $uid = $userInfo['userid'];
        $name = $userInfo['name'];
        $username = $userInfo['username'];
    
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
        $stmt->bind_param("i", $fid);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    
        $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
        $stmt->bind_param("i", $res['catid']);
        $stmt->execute();
        $catname = $stmt->get_result()->fetch_assoc()['title'];
        $stmt->close();
        $filename = $catname." ".$res['title']; 
        $fileprice = $payInfo['price'];
        $remark = function_exists('npvExtractRemarkFromPayDescription') ? npvExtractRemarkFromPayDescription($payInfo['description']) : $payInfo['description'];
        
        sendMessage(deltaAppendTracking($mainValues['order_buy_sent'],$match[1]),$removeKeyboard,"HTML");
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
    
        $msg = str_replace(['TYPE', 'USER-ID', 'USERNAME', 'NAME', 'PRICE', 'REMARK', 'VOLUME', 'DAYS'],
                            ["کارت به کارت", $from_id, $username, $first_name, $fileprice, $remark,$volume, $days], $mainValues['buy_custom_account_request']);
        $msg = deltaAppendTracking($msg,$match[1]);
        $receiptPublicKey = function_exists('npvExtractPublicKeyFromPayDescription') ? npvExtractPublicKeyFromPayDescription($payInfo['description'] ?? '') : '';
        if($receiptPublicKey !== '') $msg .= "\n\n🔑 Public Key ثبت‌شده:\n<code>" . htmlspecialchars($receiptPublicKey, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>";
        $keyboard = getReceiptAdminKeyboard("accCustom" . $match[1], "deltaRejectPay_" . $match[1] . "_" . $uid, $uid);
        $res = sendPhotoToAdmins($fileid, $msg, $keyboard, "HTML", $match[1]);
        $msgId = $res->result->message_id;
        
        $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'have_sent', `message_id` = ?, `chat_id` = ? WHERE `hash_id` = ? AND `state` = 'pending'");
        $stmt->bind_param("iis", $msgId, $admin, $match[1]);
        $stmt->execute();
        $stmt->close();
        if(function_exists('deltaMarkReceiptSubmitted')) deltaMarkReceiptSubmitted($match[1]);
    }else{
        sendMessage($mainValues['please_send_only_image']);
    }
}
if(preg_match('/accCustom(.*)/',$data, $match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser();

    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    if(($payInfo['state'] ?? '') === 'cancelled_by_user'){ alert('این سفارش توسط کاربر لغو شده و قابل تأیید نیست.',true); editKeys(json_encode(['inline_keyboard'=>[[['text'=>'❌ لغو شده توسط کاربر','callback_data'=>'deltach']]]],JSON_UNESCAPED_UNICODE)); exit(); }
    if($payInfo['state'] == "approved" || $payInfo['state'] == "paid_with_wallet") exit();

    $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'processing_receipt' WHERE `hash_id` = ? AND `state` IN ('have_sent','need_admin')");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    if($stmt->affected_rows < 1){ $stmt->close(); exit(); }
    $stmt->close();
    
    register_shutdown_function(function()use($connection,$payInfo){
        try{deltaQuotaExec($connection,"UPDATE pays SET state='quota_review' WHERE id=? AND state='processing_receipt'",'i',(int)$payInfo['id']);}catch(Throwable $e){error_log('Receipt cleanup failed');}
    });
    $fid = $payInfo['plan_id'];
    $volume = $payInfo['volume'];
    $days = $payInfo['day'];
    $uid = $payInfo['user_id'];

    $acctxt = '';
    
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();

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

    if($acount == 0 and $inbound_id != 0){
        alert($mainValues['out_of_connection_capacity']);
        exit;
    }
    if($inbound_id == 0) {
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if((int)$server_info['ucount'] < 1) {
            alert($mainValues['out_of_server_capacity']);
            exit;
        }
    }

    $uniqid = generateRandomString(42,$protocol); 

    $savedinfo = file_get_contents('settings/temp.txt');
    $savedinfo = explode('-',$savedinfo);
    $port = $savedinfo[0] + 1;
    $last_num = $savedinfo[1] + 1;

    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverInfo = $stmt->get_result()->fetch_assoc();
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

    // $rnd = rand(1111,99999);
    // $remark = "{$srv_remark}-{$uid}-{$rnd}";
    $remark = function_exists('npvExtractRemarkFromPayDescription') ? npvExtractRemarkFromPayDescription($payInfo['description']) : $payInfo['description'];
    
    if($portType == "auto"){
        file_put_contents('settings/temp.txt',$port.'-'.$last_num);
    }else{
        $port = rand(1111,65000);
    }
    
    if($inbound_id == 0){    
        if($serverType == "marzban" || $serverType == "pasarguard"){
            $response = deltaServiceCreateWithRemarkRetry(fn($name)=>addMarzbanUser($server_id, $name, $volume, $days, $fid), $remark);
        }else{
            $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid); 
            if(!$response->success){
                if(strstr($response->msg, "Duplicate email")) $remark = deltaServiceRemarkRetry((string)$remark) ?? $remark;
                elseif(strstr($response->msg, "Port already exists")) $port = rand(1111,65000);

                $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid);
            }
        }
    }else {
        $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid); 
        if(!$response->success){
            if(strstr($response->msg, "Duplicate email")) $remark = deltaServiceRemarkRetry((string)$remark) ?? $remark;

            $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid);
        } 
    }
    
    if(is_null($response)){
        alert('❌ | 🥺 گلم ، اتصال به سرور برقرار نیست لطفا مدیر رو در جریان بزار ...');
        exit;
    }
	if($response == "inbound not Found"){
        alert("❌ | 🥺 سطر (inbound) با آیدی $inbound_id تو این سرور وجود نداره ، مدیر رو در جریان بزار ...");
		exit;
	}
	if(!is_object($response)||empty($response->success)){
        if(!empty($response->no_mutation))deltaQuotaExec($connection,"UPDATE pays SET state='have_sent' WHERE id=? AND state='processing_receipt'",'i',(int)$payInfo['id']);
        deltaProvisionFailureReport($payInfo['hash_id'],(int)$uid,$response);
        alert('❌ | 😮 وای خطا داد لطفا سریع به مدیر بگو ...');
        sendToAdmins("خطای سرور {$serverInfo['title']}:\n\n" . ($response->msg), null, null);
        exit;
    }
    alert($mainValues['sending_config_to_user']);
    
    include 'phpqrcode/qrlib.php';
    
    if($serverType == "marzban" || $serverType == "pasarguard"){
        $panelPayload = xuiPreparePanelOrderPayload($server_id, $panelUrl, $serverType, $response, $remark, $inbound_id);
        $subLink = $panelPayload['subLink'];
        $token = $panelPayload['token'];
        $uniqid = $panelPayload['uuid'];
        $vraylink = $panelPayload['links'];
        $vray_link = $panelPayload['json'];
    }
    else{
        $token = RandomString(30);
        $subLink = (xuiBotStateIsOn($botState, 'subLinkState', 'on') || xuiBotStateIsOn($botState, 'qrSubState', 'off'))?xuiResolveClientSubLink($server_id, $panelUrl, $response->sub_link ?? '', $inbound_id, $uniqid, $remark):"";
    
        $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id);
        $vray_link= json_encode($vraylink);
    }
    define('IMAGE_WIDTH',540);
    define('IMAGE_HEIGHT',540);

    
    $agentBought = $payInfo['agent_bought'];
	$stmt = $connection->prepare("INSERT INTO `orders_list` 
	    (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`, `agent_bought`)
	    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?, ?);");
    $stmt->bind_param("sssiiisssisiiii", $uid, $token, $payInfo['hash_id'], $fid, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $price, $date, $rahgozar, $agentBought);
    deltaQuotaStoreOrder($stmt,$uid,deltaQuotaOrderCost($file_detail,$volume,true),$payInfo['hash_id']);
    $order = $stmt->get_result();
    $stmt->close();
    (function_exists('npvSendManualLockRequestOrNormal') ? npvSendManualLockRequestOrNormal($uid, $protocol, $remark, $volume, $days, $botState, $serverType, $vraylink, $botUrl, $uniqid, $subLink, "mainMenu", $file_detail ?? [], $payInfo['description'] ?? '', $serverInfo ?? []) : xuiSendOrderDeliveryPhoto($uid, $protocol, $remark, $volume, $days, $botState, $serverType, $vraylink, $botUrl, $uniqid, $subLink, "mainMenu"));
    deltaQuotaExec($connection,"UPDATE pays SET state='approved' WHERE id=? AND state='processing_receipt'",'i',(int)$payInfo['id']);
    sendMessage(deltaTrackingLine($match[1]),null,'HTML',$uid);
    sendToAdmins(deltaDeliveryReportText($match[1],$uid,$remark,$volume,$days,$price).bfAdminSaleSummary($match[1]),null,'HTML');


    unset($markup[count($markup)-1]);
    $markup[] = [['text'=>"✅",'callback_data'=>"deltach"]];
    $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);


    editKeys($keys);
    
    $filename = $file_detail['title'];
    $fileprice = number_format($file_detail['price']);
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=?");
    $stmt->bind_param("i", $uid);
    $stmt->execute();
    $user_detail= $stmt->get_result()->fetch_assoc();
    $stmt->close();


    if($user_detail['refered_by'] != null){
        $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_AMOUNT'");
        $stmt->execute();
        $inviteAmount = $stmt->get_result()->fetch_assoc()['value']??0;
        $stmt->close();
        $inviterId = $user_detail['refered_by'];
        
        $stmt = $connection->prepare("UPDATE `users` SET `wallet` = `wallet` + ? WHERE `userid` = ?");
        $stmt->bind_param("ii", $inviteAmount, $inviterId);
        $stmt->execute();
        $stmt->close();
         
        sendMessage("تبریک یکی از زیر مجموعه های شما خرید انجام داد شما مبلغ " . number_format($inviteAmount) . " تومان جایزه دریافت کردید",null,null,$inviterId);
    }

    if($inbound_id == 0) {
        $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` - 1 WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $stmt->close();
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `acount` = `acount` - 1 WHERE id=?");
        $stmt->bind_param("i", $fid);
        $stmt->execute();
        $stmt->close();
    }

    $uname = $user_detail['name'];
    $user_name = $user_detail['username'];
    
    if($admin != $from_id){ 
        $keys = json_encode(['inline_keyboard'=>[
            [
                ['text'=>"به به 🛍",'callback_data'=>"deltach"]
            ],
            ]]);
        $msg = str_replace(['USER-ID', 'USERNAME', 'NAME', 'PRICE', 'REMARK', 'FILENAME'],
            [$uid, $user_name, $uname, $price, $remark,$filename], $mainValues['invite_buy_new_account']);
        sendToAdmins($msg);
    }
    
}
$invoiceRoute=deltaInvoiceHandle((string)($data??''),(string)($userInfo['step']??''),(string)($text??''));
if($invoiceRoute!==null)$data=$invoiceRoute;
if(preg_match('/payWithWallet(.*)/',$data, $match)){
    setUser();

    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();
    
    $uid = $from_id;
    $fid = $payInfo['plan_id'];
    $acctxt = '';
    
    if((int)$payInfo['user_id']!==(int)$from_id||$payInfo['state']!=='pending')exit;
    if((int)($payInfo['delta_quota_gb']??0)<0){alert('فاکتور قدیمی است؛ لطفاً فاکتور جدید بسازید.',true);exit;}
    if($invoiceRoute===null && $payInfo['type']==='BUY_SUB' && !deltaInvoiceLegacyAllowed($payInfo['id'],'wallet'))exit;
    $quotaPurchase=(int)($payInfo['delta_quota_gb']??0)>0;
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $days = $file_detail['days'];
    $date = time();
    $expire_microdate = floor(microtime(true) * 1000) + (864000 * $days * 100);
    $expire_date = $date + (86400 * $days);
    $type = $file_detail['type'];
    $volume = $file_detail['volume'];
    $protocol = $file_detail['protocol'];
    $rahgozar = $file_detail['rahgozar'];
    $customPath = $file_detail['custom_path'];
    $price = $payInfo['price'];
    $customPort = $file_detail['custom_port'];
    $customSni = $file_detail['custom_sni'];
    
    if($userInfo['wallet'] < $price){
        if((int)($payInfo['special_offer_id'] ?? 0)>0){
            $currentWallet=(int)($userInfo['wallet'] ?? 0);
            $shortage=max(0,(int)$price-$currentWallet);
            $lowBalanceText="❌ <b>موجودی شما برای خرید این سرویس کافی نمی‌باشد</b>\n\n"
                ."لطفاً اقدام به افزایش موجودی کنید.\n\n"
                ."●-●-●-●-●-●-●-●-●-●-●-●-●-●-●-●-●-●-●-\n\n"
                ."💰 موجودی فعلی شما: <b>".number_format($currentWallet)." تومان</b>\n"
                ."✅ مبلغ موردنیاز: <b>".number_format((int)$price)." تومان</b>\n"
                ."➕ مبلغ کسری: <b>".number_format($shortage)." تومان</b>\n\n"
                ."برای تکمیل خرید، ابتدا کیف پول خود را شارژ کنید و سپس به همین فاکتور برگردید.";
            $lowBalanceKeys=json_encode(['inline_keyboard'=>[
                [['text'=>'💰 افزایش موجودی کیف پول','callback_data'=>'increaseMyWallet']],
                [['text'=>'🧾 بازگشت به فاکتور','callback_data'=>'specialOfferInvoice'.(string)$payInfo['hash_id']]],
                [['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']]
            ]],JSON_UNESCAPED_UNICODE);
            smartSendOrEdit($message_id,$lowBalanceText,$lowBalanceKeys,'HTML');
        }else{
            alert("موجودی حساب شما کم است");
        }
        exit();
    }

    if((int)($payInfo['special_offer_id'] ?? 0)>0){
        $claimError=null;
        if(!specialOfferClaimForWalletPayment($payInfo,$from_id,$claimError)){
            if($claimError==='user_limit') $claimMessage='سهمیه خرید شما از این پیشنهاد تمام شده است.';
            elseif($claimError==='stock') $claimMessage='موجودی پیشنهاد تمام شده یا توسط کاربران دیگر خریداری شده است.';
            elseif($claimError==='owner') $claimMessage='این فاکتور متعلق به حساب شما نیست.';
            else $claimMessage='زمان این پیشنهاد تمام شده و فاکتور دیگر قابل پرداخت نیست.';
            alert($claimMessage,true);
            exit();
        }
    }

    $payProvisionHash=(string)$match[1];
    if(!deltaWalletUserLock($uid)){alert('سفارش دیگری در حال پردازش است. دوباره تلاش کنید.',true);exit;}
    if(!deltaWalletHasFunds($uid,(int)$price)){alert('موجودی کیف پول کافی نیست.',true);exit;}
    if($quotaPurchase){
        try{deltaQuotaReserve($payInfo,$uid,deltaQuotaOrderCost($file_detail,$volume,false),xuiResolvePayAccountCount($payInfo));}
        catch(Throwable $e){alert($e->getMessage(),true);exit;}
    }else{
        if(deltaQuotaExec($connection,"UPDATE pays SET state='processing' WHERE id=? AND user_id=? AND state='pending'",'ii',(int)$payInfo['id'],(int)$uid)!==1)exit;
    }
    register_shutdown_function(function()use($quotaPurchase,$uid,$payProvisionHash){
        try{
            if($quotaPurchase)deltaQuotaFail($uid,$payProvisionHash,false);
            else deltaWalletProvisionFail($payProvisionHash,$uid,false);
        }catch(Throwable $e){error_log('Provision cleanup failed for invoice '.hash('sha256',$payProvisionHash));}
    });
    $rollbackWalletProvision=function($safe=false,$response=null)use($payProvisionHash,$quotaPurchase,$uid){
        $safe=$safe||(is_object($response)&&!empty($response->no_mutation));
        if($quotaPurchase)deltaQuotaFail($uid,$payProvisionHash,$safe);
        else deltaWalletProvisionFail($payProvisionHash,$uid,$safe);
        deltaProvisionFailureReport($payProvisionHash,$uid,$response);
    };

    $server_id = $file_detail['server_id'];
    $netType = $file_detail['type'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];
    $limitip = $file_detail['limitip'];


    if($payInfo['type'] == "RENEW_SCONFIG"){
        $configInfo = json_decode($payInfo['description'],true);
        $uuid = $configInfo['uuid'];
        $remark = $configInfo['remark'];
        $isMarzban = $configInfo['marzban'];
        
        $inbound_id = $payInfo['volume']; 
        
        $response = deltaResellerLegacyRenew((string)$payInfo['hash_id'],(int)$from_id,'FULL',(int)$server_id,(float)$volume,(int)$days,
            fn($safeOrderId)=>($isMarzban)
                ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'days'=>$days, 'volume' => $volume])
                : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, "renew") : editInboundTraffic($server_id, $uuid, $volume, $days, "renew")));
        if(!empty($isChildBot) && (!is_object($response)||empty($response->success))){
            $renewError=htmlspecialchars((string)($response->msg??'تمدید انجام نشد'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            sendToAdmins('⚠️ تمدید نمایندگی متوقف شد؛ بررسی فاکتور #'.(int)$payInfo['id'].' | '.$renewError,null,'HTML');
            $rollbackWalletProvision(false,$response);
            alert((string)($response->msg??'تمدید انجام نشد'),true);exit;
        }
        
    	if(is_null($response) || (is_object($response) && isset($response->success) && !$response->success)){
            $rollbackWalletProvision(false,$response);
    		alert('🔻مشکل فنی در اتصال به سرور. لطفا به مدیریت اطلاع بدید',true);
    		exit;
    	}
        if(is_object($response)&&!empty($response->success))deltaQuotaRecordPaidVolume($uid,$payInfo['hash_id'],getPlanQuotaChargeVolume($file_detail,1));
    	$stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
    	$stmt->bind_param("iiisii", $uid, $server_id, $inbound_id, $remark, $price, $time);
    	$stmt->execute();
    	$stmt->close();
        $keys = json_encode(['inline_keyboard'=>[
            [
                ['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]
            ],
            ]]);
        smartSendOrEdit($message_id,deltaAppendTracking("✅سرویس $remark با موفقیت تمدید شد",$match[1]),$keys,"HTML");
    }else{
        $accountCount = xuiResolvePayAccountCount($payInfo);

        // orders_list.transid ties every created account to this invoice. If a
        // multi-account purchase failed halfway, retry only the missing accounts.
        $provisionedCount = 0;
        $countStmt = $connection->prepare("SELECT COUNT(*) AS c FROM `orders_list` WHERE `userid`=? AND `fileid`=? AND `transid`=?");
        if($countStmt){
            $countStmt->bind_param('iis',$uid,$fid,$payProvisionHash);
            $countStmt->execute();
            $countRow = $countStmt->get_result()->fetch_assoc();
            $countStmt->close();
            $provisionedCount = min($accountCount, max(0, (int)($countRow['c'] ?? 0)));
        }
        $remainingCount = max(0, $accountCount - $provisionedCount);
        
        if($inbound_id != 0 && $acount < $remainingCount){
            $rollbackWalletProvision(true);
            alert($mainValues['out_of_connection_capacity']);
            exit;
        }
        if($inbound_id == 0) {
            $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
            $stmt->bind_param("i", $server_id);
            $stmt->execute();
            $server_info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
    
            if((int)$server_info['ucount'] < (int)$remainingCount) {
                $rollbackWalletProvision(true);
                alert($mainValues['out_of_server_capacity']);
                exit;
            }
        }        
    
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $serverInfo = $stmt->get_result()->fetch_assoc();
        $srv_remark = $serverInfo['remark'];
        $serverTitle = $serverInfo['title'];
        $stmt->close();
    
        $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $serverConfig = $stmt->get_result()->fetch_assoc();
        $portType = $serverConfig['port_type'];
        $serverType = $serverConfig['type'];
        $panelUrl = $serverConfig['panel_url'];
        $stmt->close();

        include_once 'phpqrcode/qrlib.php';
        $msg = $message_id;

        $agent_bought = $payInfo['agent_bought'];
	    $eachPrice = $price / $accountCount;

        alert($mainValues['sending_config_to_user']);
        define('IMAGE_WIDTH',540);
        define('IMAGE_HEIGHT',540);
        for($i = $provisionedCount + 1; $i <= $accountCount; $i++){
            $eachPrice=intdiv((int)$price,$accountCount)+($i<=((int)$price%$accountCount)?1:0);
            $uniqid = generateRandomString(42,$protocol); 
        
            $savedinfo = file_get_contents('settings/temp.txt');
            $savedinfo = explode('-',$savedinfo);
            $port = $savedinfo[0] + 1;
            $last_num = $savedinfo[1] + 1;
        
        
            if($botState['remark'] == "digits"){
                $remark = deltaServiceRemark($srv_remark);
            }
            elseif($botState['remark'] == "manual"){
                $remark = function_exists('npvExtractRemarkFromPayDescription') ? npvExtractRemarkFromPayDescription($payInfo['description']) : $payInfo['description'];
                $remarkMeta = json_decode((string)$remark, true);
                if(json_last_error() === JSON_ERROR_NONE && is_array($remarkMeta) && !empty($remarkMeta['remark'])) $remark = $remarkMeta['remark'];
                if($accountCount>1)$remark.='-'.$i;
            }
            else{
                $remark = deltaServiceRemark($srv_remark, $from_id);
            }
        
            if($portType == "auto"){
                file_put_contents('settings/temp.txt',$port.'-'.$last_num);
            }else{
                $port = rand(1111,65000);
            }
        
            if($inbound_id == 0){    
                if($serverType == "marzban" || $serverType == "pasarguard"){
                    $response = deltaServiceCreateWithRemarkRetry(fn($name)=>addMarzbanUser($server_id, $name, $volume, $days, $fid), $remark);
                }
                else{
                    $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid); 
                    if(is_object($response) && empty($response->success)){
                        if(strstr($response->msg??'', "Duplicate email")) $remark = deltaServiceRemarkRetry((string)$remark) ?? $remark;
                        elseif(strstr($response->msg??'', "Port already exists")) $port = rand(1111,65000);

                        $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid);
                    }
                }
            }else {
                $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid); 
                if(is_object($response) && empty($response->success)){
                    if(strstr($response->msg??'', "Duplicate email")) $remark = deltaServiceRemarkRetry((string)$remark) ?? $remark;

                    $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid);
                } 
            }
            if(is_null($response)){
                $rollbackWalletProvision(false,$response);
                sendMessage('❌ | 🥺 گلم ، اتصال به سرور برقرار نیست لطفا مدیر رو در جریان بزار ...');
                exit;
            }
        	if($response == "inbound not Found"){
                $rollbackWalletProvision(false,$response);
                sendMessage("❌ | 🥺 سطر (inbound) با آیدی $inbound_id تو این سرور وجود نداره ، مدیر رو در جریان بزار ...");
        		exit;
        	}
        	if(!$response->success){
                $rollbackWalletProvision(false,$response);
                sendMessage('❌ | 😮 وای خطا داد لطفا سریع به مدیر بگو ...');
                sendToAdmins("خطای سرور {$serverInfo['title']}:\n\n" . ($response->msg), null, null);
                exit;
            }
        
        
            if($serverType == "marzban" || $serverType == "pasarguard"){
                $panelPayload = xuiPreparePanelOrderPayload($server_id, $panelUrl, $serverType, $response, $remark, $inbound_id);
                $subLink = $panelPayload['subLink'];
                $token = $panelPayload['token'];
                $uniqid = $panelPayload['uuid'];
                $vraylink = $panelPayload['links'];
                $vray_link = $panelPayload['json'];
            }
            else{
                $token = RandomString(30);
                $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id, $rahgozar, $customPath, $customPort, $customSni);
                $vray_link= json_encode($vraylink);
                $subLink = (xuiBotStateIsOn($botState, 'subLinkState', 'on') || xuiBotStateIsOn($botState, 'qrSubState', 'off'))?xuiResolveClientSubLink($server_id, $panelUrl, $response->sub_link ?? '', $inbound_id, $uniqid, $remark):"";
            }

            
        	$stmt = $connection->prepare("INSERT INTO `orders_list` 
        	    (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`, `agent_bought`)
        	    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?, ?);");
            $stmt->bind_param("sssiiisssisiiii", $uid, $token, $payProvisionHash, $fid, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $eachPrice, $date, $rahgozar, $agent_bought);
            deltaQuotaStoreOrder($stmt,$uid,deltaQuotaOrderCost($file_detail,$volume,false),$payProvisionHash);
            $order = $stmt->get_result(); 
            $stmt->close();
            (function_exists('npvSendManualLockRequestOrNormal') ? npvSendManualLockRequestOrNormal($uid, $protocol, $remark, $volume, $days, $botState, $serverType, $vraylink, $botUrl, $uniqid, $subLink, "mainMenu", $file_detail ?? [], $payInfo['description'] ?? '', $serverInfo ?? []) : xuiSendOrderDeliveryPhoto($uid, $protocol, $remark, $volume, $days, $botState, $serverType, $vraylink, $botUrl, $uniqid, $subLink, "mainMenu"));
        }
        if($quotaPurchase)deltaQuotaFinishPurchase($uid,$payProvisionHash);
    
        delMessage($msg);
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
            $stmt->bind_param("ii", $accountCount, $server_id);
            $stmt->execute();
            $stmt->close();
        }else{
            $stmt = $connection->prepare("UPDATE `server_plans` SET `acount` = `acount` - ? WHERE id=?");
            $stmt->bind_param("ii", $accountCount, $fid);
            $stmt->execute();
            $stmt->close();
        }
    }
    if(!$quotaPurchase)deltaWalletProvisionComplete($payProvisionHash,$uid,(int)$price);
    
    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"بنازم خرید جدید ❤️",'callback_data'=>"deltach"]
        ],
        ]]);
    if($payInfo['type'] == "RENEW_SCONFIG"){$msg = str_replace(['TYPE', 'USER-ID', 'USERNAME', 'NAME', 'PRICE', 'REMARK', 'VOLUME', 'DAYS'],
                ['کیف پول', $from_id, $username, $first_name, $price, $remark,$volume, $days], $mainValues['renew_account_request_message']);}
    else{$msg = str_replace(['SERVERNAME', 'TYPE', 'USER-ID', 'USERNAME', 'NAME', 'PRICE', 'REMARK', 'VOLUME', 'DAYS'],
                [$serverTitle, 'کیف پول', $from_id, $username, $first_name, $price, $remark,$volume, $days], $mainValues['buy_new_account_request']);}

    $msg = deltaAppendTracking($msg,$payInfo['hash_id'] ?? '');
    sendToAdmins($msg, $keys, "html");
}
if(preg_match('/payWithCartToCart(.*)/',$data,$match)) {
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();
    
    if(!$payInfo || (int)$payInfo['user_id']!==(int)$from_id || $payInfo['state']!=='pending')exit;
    if($payInfo['type']==='BUY_SUB' && !deltaInvoiceLegacyAllowed($payInfo['id'],'card'))exit;
    $accountCount=xuiResolvePayAccountCount($payInfo);
    $fid = $payInfo['plan_id'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $server_id = $file_detail['server_id'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];

    if($payInfo['type'] != "RENEW_SCONFIG"){
        if($acount < $accountCount and $inbound_id != 0){
            alert($mainValues['out_of_connection_capacity']);
            exit;
        }
        if($inbound_id == 0) {
            $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
            $stmt->bind_param("i", $server_id);
            $stmt->execute();
            $server_info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
    
            if((int)$server_info['ucount'] < (int)$accountCount) {
                alert($mainValues['out_of_server_capacity']);
                exit;
            }
        }else{
            if($acount <= 0){
                alert(str_replace("AMOUNT", $acount, $mainValues['can_create_specific_account']));
                exit();
            }
        }
    }
    
    setUser('awaitingPayChoice|' . $data);
    delMessage();
    deltaCardShowInvoice($payInfo);
    exit;
}
if(preg_match('/payWithCartToCart(.*)/',$userInfo['step'], $match) and $text != $buttonValues['cancel']){
    if(isset($update->message->photo)){
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
        $stmt->bind_param("s", $match[1]);
        $stmt->execute();
        $payInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        
        $fid = $payInfo['plan_id'];
        setUser();
        $uid = $userInfo['userid'];
        $name = $userInfo['name'];
        $username = $userInfo['username'];
    
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
        $stmt->bind_param("i", $fid);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $days = $res['days'];
        $volume = $res['volume'];
        
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $res['server_id']);
        $stmt->execute();
        $serverInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $serverTitle = $serverInfo['title'];
    
        if($payInfo['type'] == "RENEW_SCONFIG"){
            $configInfo = json_decode($payInfo['description'],true);
            $filename = $configInfo['remark'];
        }else{
            $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
            $stmt->bind_param("i", $res['catid']);
            $stmt->execute();
            $catname = $stmt->get_result()->fetch_assoc()['title'];
            $stmt->close();
            $filename = $catname." ".$res['title']; 
        }
        $fileprice = $payInfo['price'];
    
        sendMessage(deltaAppendTracking($mainValues['order_buy_sent'],$match[1]),$removeKeyboard,"HTML");
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
    
        if($payInfo['agent_count'] != 0) $msg = str_replace(['ACCOUNT-COUNT', 'TYPE', 'USER-ID', "USERNAME", "NAME", "PRICE", "REMARK"],[$payInfo['agent_count'], 'کارت به کارت', $from_id, $username, $name, $fileprice, $filename], $mainValues['buy_new_much_account_request']);
        else $msg = str_replace(['SERVERNAME', 'TYPE', 'USER-ID', "USERNAME", "NAME", "PRICE", "REMARK", "VOLUME", "DAYS"],[$serverTitle, 'کارت به کارت', $from_id, $username, $name, $fileprice, $filename, $volume, $days], $mainValues['buy_new_account_request']);
        $msg = deltaAppendTracking($msg,$match[1]);
        $receiptPublicKey = function_exists('npvExtractPublicKeyFromPayDescription') ? npvExtractPublicKeyFromPayDescription($payInfo['description'] ?? '') : '';
        if($receiptPublicKey !== ''){
            $safePublicKey = htmlspecialchars($receiptPublicKey, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $msg .= "

🔑 Public Key ثبت‌شده:
<code>{$safePublicKey}</code>";
        }

        $keyboard = getReceiptAdminKeyboard("accept" . $match[1], "declineOffer" . $match[1] . "_" . $uid, $uid);
        setUser('', 'temp');
        $res = sendPhotoToAdmins($fileid, $msg, $keyboard, "HTML", $match[1]);
        $msgId = $res->result->message_id;
        
        if((int)($payInfo['special_offer_id'] ?? 0)>0) specialOfferExtendReservation($payInfo,86400);
        $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'have_sent', `message_id` = ?, `chat_id` = ? WHERE `hash_id` = ? AND `state` = 'pending'");
        $stmt->bind_param("iis", $msgId, $admin, $match[1]);
        $stmt->execute();
        $stmt->close();
        if(function_exists('deltaMarkReceiptSubmitted')) deltaMarkReceiptSubmitted($match[1]);
    }else{
        sendMessage($mainValues['please_send_only_image']);
    }
}
if($data=="availableServers"){
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `acount` != 0 AND `inbound_id` != 0");
    $stmt->execute();
    $serversList = $stmt->get_result();
    $stmt->close();

    $keys = array();
    $keys[] = [
        ['text'=>"تعداد باقیمانده",'callback_data'=>"deltach"],
        ['text'=>"پلن",'callback_data'=>"deltach"],
        ['text'=>'سرور','callback_data'=>"deltach"]
        ];
    while($file_detail = $serversList->fetch_assoc()){
        $days = $file_detail['days'];
        $title = $file_detail['title'];
        $server_id = $file_detail['server_id'];
        $acount = $file_detail['acount'];
        $inbound_id = $file_detail['inbound_id'];
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id` = ?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $name = $stmt->get_result();
        $stmt->close();

        if($name->num_rows>0){
            $name = $name->fetch_assoc()['title'];
            
            $keys[] = [
                ['text'=>$acount . " اکانت",'callback_data'=>"deltach"],
                ['text'=>$title??" ",'callback_data'=>"deltach"],
                ['text'=>$name??" ",'callback_data'=>"deltach"]
                ];
        }
    }
    $keys[] = [['text'=>$buttonValues['back_button'],'callback_data'=>"mainMenu"]];
    $keys = json_encode(['inline_keyboard'=>$keys]);
    smartSendOrEdit($message_id, "🟢 | موجودی پلن اشتراکی:", $keys);
}
if($data=="availableServers2"){
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `inbound_id` = 0");
    $stmt->execute();
    $serversList = $stmt->get_result();
    $stmt->close();

    $keys = array();
    $keys[] = [
        ['text'=>"تعداد باقیمانده",'callback_data'=>"deltach"],
        ['text'=>'سرور','callback_data'=>"deltach"]
        ];
    while($file_detail2 = $serversList->fetch_assoc()){
        $days2 = $file_detail2['days'];
        $title2 = $file_detail2['title'];
        $server_id2 = $file_detail2['server_id'];
        $inbound_id2 = $file_detail2['inbound_id'];
        
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id` = ?");
        $stmt->bind_param("i", $server_id2);
        $stmt->execute();
        $name = $stmt->get_result();
        $stmt->close();

        if($name->num_rows>0){
            $sInfo = $name->fetch_assoc();
            $name = $sInfo['title'];
            $acount2 = $sInfo['ucount'];
            
            $keys[] = [
                ['text'=>$acount2 . " اکانت",'callback_data'=>"deltach"],
                ['text'=>$title2??" ",'callback_data'=>"deltach"],
                ];
        }
    }
    $keys[] = [['text'=>$buttonValues['back_button'],'callback_data'=>"mainMenu"]];
    $keys = json_encode(['inline_keyboard'=>$keys]);
    smartSendOrEdit($message_id, "🟢 | موجودی پلن اختصاصی:", $keys);
}
if($data=="agencySettings" && $userInfo['is_agent'] == 1){
    smartSendOrEdit($message_id, $mainValues['agent_setting_message'] ,getAgentKeys());
}
if($data=="requestAgency"){
    if($userInfo['is_agent'] == 2){
        alert($mainValues['agency_request_already_sent']);
    }elseif($userInfo['is_agent'] == 0){
        $msg = str_replace(["USERNAME", "NAME", "USERID"], [$username, $first_name, $from_id], $mainValues['request_agency_message']);
        sendToAdmins($msg, json_encode(['inline_keyboard'=>[
            [
                ['text' => $buttonValues['approve'], 'callback_data' => "agencyApprove" . $from_id ],
                ['text' => $buttonValues['decline'], 'callback_data' => "agencyDecline" . $from_id]
            ]
            ]]), null);
        setUser(2, 'is_agent');
        alert($mainValues['agency_request_sent']);
    }elseif($userInfo['is_agent'] == -1) alert($mainValues['agency_request_declined']);
    elseif($userInfo['is_agent'] == 1) smartSendOrEdit($message_id,"لطفا یکی از کلید های زیر را انتخاب کنید",getMainKeys());
}
if(preg_match('/^agencyDecline(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    editKeys(json_encode(['inline_keyboard'=>[
        [['text'=>$buttonValues['declined'],'callback_data'=>"deltach"]]
        ]]));
    sendMessage($mainValues['agency_request_declined'], null,null,$match[1]);
    setUser(-1, 'is_agent', $match[1]);
}
if(preg_match('/^agencyApprove(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser($data . "_" . $message_id);
    sendMessage($mainValues['send_agent_discount_percent'], $cancelKey);
}
if(preg_match('/^agencyApprove(\d+)_(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(is_numeric($text)){
        editKeys(json_encode(['inline_keyboard'=>[
            [['text'=>$buttonValues['approved'],'callback_data'=>"deltach"]]
            ]]), $match[2]);
        sendMessage($mainValues['saved_successfuly']);
        setUser();
        $discount = json_encode(['normal'=>$text]);
        $stmt = $connection->prepare("UPDATE `users` SET `is_agent` = 1, `discount_percent` = ?, `agent_date` = ? WHERE `userid` = ?");
        $stmt->bind_param("sii", $discount, $time, $match[1]);
        $stmt->execute();
        $stmt->close();
        sendMessage($mainValues['agency_request_approved'], null,null,$match[1]);
    }else sendMessage($mainValues['send_only_number']);
}
if(preg_match('/^accept(.+)$/',$data, $match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser();
    
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    if(($payInfo['state'] ?? '') === 'cancelled_by_user'){ alert('این سفارش توسط کاربر لغو شده و قابل تأیید نیست.',true); editKeys(json_encode(['inline_keyboard'=>[[['text'=>'❌ لغو شده توسط کاربر','callback_data'=>'deltach']]]],JSON_UNESCAPED_UNICODE)); exit(); }
    if(!$payInfo || $payInfo['state'] == "approved") exit();

    $payProvisionHash = (string)$match[1];
    $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'processing_receipt' WHERE `hash_id` = ? AND `state` IN ('have_sent','need_admin')");
    $stmt->bind_param("s", $payProvisionHash);
    $stmt->execute();
    if($stmt->affected_rows < 1){ $stmt->close(); exit(); }
    $stmt->close();

    // Claim without recording a paid sale. Ambiguous requests need review.
    $rollbackReceiptProvision = function($safe=true,$response=null) use ($connection,$payProvisionHash,$payInfo){
        $safe=$safe||(is_object($response)&&!empty($response->no_mutation));
        deltaQuotaExec($connection,"UPDATE pays SET state=? WHERE hash_id=? AND state='processing_receipt'",'ss',$safe?'have_sent':'quota_review',$payProvisionHash);
        if($response!==null||!$safe)deltaProvisionFailureReport($payProvisionHash,(int)$payInfo['user_id'],$response);
    };
    register_shutdown_function(function()use($connection,$payProvisionHash){
        try{deltaQuotaExec($connection,"UPDATE pays SET state='quota_review' WHERE hash_id=? AND state='processing_receipt'",'s',$payProvisionHash);}catch(Throwable $e){error_log('Receipt cleanup failed');}
    });

    $uid = $payInfo['user_id'];
    $fid = $payInfo['plan_id'];
    $acctxt = '';
    
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if(!$file_detail){ $rollbackReceiptProvision(); alert('پلن این سفارش پیدا نشد؛ سفارش برای بررسی باقی ماند.',true); exit; }
    $days = (int)$payInfo['day']>0 ? (int)$payInfo['day'] : $file_detail['days'];
    $date = time();
    $expire_microdate = floor(microtime(true) * 1000) + (864000 * $days * 100);
    $expire_date = $date + (86400 * $days);
    $type = $file_detail['type'];
    $volume = (int)$payInfo['volume']>0 && $payInfo['type']==='BUY_SUB' ? (int)$payInfo['volume'] : $file_detail['volume'];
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

    
    if($payInfo['type'] == "RENEW_SCONFIG"){
        $configInfo = json_decode($payInfo['description'],true);
        $uuid = $configInfo['uuid'];
        $remark = $configInfo['remark'];
        $isMarzban = $configInfo['marzban'];
        
        $inbound_id = $payInfo['volume']; 
        
        $response = deltaResellerLegacyRenew((string)$payInfo['hash_id'],(int)$uid,'FULL',(int)$server_id,(float)$volume,(int)$days,
            fn($safeOrderId)=>($isMarzban)
                ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'days'=>$days, 'volume' => $volume])
                : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, "renew") : editInboundTraffic($server_id, $uuid, $volume, $days, "renew")));
        if(!empty($isChildBot) && (!is_object($response)||empty($response->success))){
            $rollbackReceiptProvision(false,$response);
            $renewError=htmlspecialchars((string)($response->msg??'تمدید انجام نشد'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            sendToAdmins('⚠️ تمدید نمایندگی متوقف شد؛ بررسی فاکتور #'.(int)$payInfo['id'].' | '.$renewError,null,'HTML');
            alert((string)($response->msg??'تمدید انجام نشد'),true);exit;
        }
        
    	if(is_null($response) || (is_object($response) && isset($response->success) && !$response->success)){
            $rollbackReceiptProvision();
    		alert('🔻مشکل فنی در اتصال به سرور. لطفا به مدیریت اطلاع بدید',true);
    		exit;
    	}
        if(is_object($response)&&!empty($response->success))deltaQuotaRecordPaidVolume($uid,$payInfo['hash_id'],getPlanQuotaChargeVolume($file_detail,1));
    	$stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
    	$stmt->bind_param("iiisii", $uid, $server_id, $inbound_id, $remark, $price, $time);
    	$stmt->execute();
    	$stmt->close();
        sendMessage(deltaAppendTracking("✅سرویس $remark با موفقیت تمدید شد",$match[1]),null,"HTML",$uid);
        deltaQuotaExec($connection,"UPDATE pays SET state='approved' WHERE hash_id=? AND state='processing_receipt'",'s',$payProvisionHash);
        sendToAdmins("🔁 تمدید سرویس با تأیید دستی انجام شد\n".deltaOrderDetails($payInfo),null,'HTML');
    }else{
        $accountCount = xuiResolvePayAccountCount($payInfo);
        $eachPrice = $price / $accountCount;

        $provisionedCount = 0;
        $countStmt = $connection->prepare("SELECT COUNT(*) AS c FROM `orders_list` WHERE `userid`=? AND `fileid`=? AND `transid`=?");
        if($countStmt){
            $countStmt->bind_param('iis',$uid,$fid,$payProvisionHash);
            $countStmt->execute();
            $countRow = $countStmt->get_result()->fetch_assoc();
            $countStmt->close();
            $provisionedCount = min($accountCount, max(0, (int)($countRow['c'] ?? 0)));
        }
        $remainingCount = max(0, $accountCount - $provisionedCount);
        
        if($inbound_id != 0 && (int)$acount < $remainingCount){
            $rollbackReceiptProvision();
            alert($mainValues['out_of_connection_capacity']);
            exit;
        }
        if($inbound_id == 0) {
            $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
            $stmt->bind_param("i", $server_id);
            $stmt->execute();
            $server_info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
    
            if($server_info['ucount'] < $remainingCount){
                $rollbackReceiptProvision();
                alert($mainValues['out_of_server_capacity']);
                exit;
            }
        }
        
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $serverInfo = $stmt->get_result()->fetch_assoc();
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
    
    
        alert($mainValues['sending_config_to_user']);
        include_once 'phpqrcode/qrlib.php';
        define('IMAGE_WIDTH',540);
        define('IMAGE_HEIGHT',540);
        $deliveryRemarks=[];
        for($i = $provisionedCount + 1; $i <= $accountCount; $i++){
            $eachPrice=intdiv((int)$price,$accountCount)+($i<=((int)$price%$accountCount)?1:0);
            $uniqid = generateRandomString(42,$protocol); 
        
            $savedinfo = file_get_contents('settings/temp.txt');
            $savedinfo = explode('-',$savedinfo);
            $port = $savedinfo[0] + 1;
            $last_num = $savedinfo[1] + 1;
    
    
            if($botState['remark'] == "digits"){
                $remark = deltaServiceRemark($srv_remark);
            }
            elseif($botState['remark'] == "manual"){
                $remark = function_exists('npvExtractRemarkFromPayDescription') ? npvExtractRemarkFromPayDescription($payInfo['description']) : $payInfo['description'];
                $remarkMeta = json_decode((string)$remark, true);
                if(json_last_error() === JSON_ERROR_NONE && is_array($remarkMeta) && !empty($remarkMeta['remark'])) $remark = $remarkMeta['remark'];
                if($accountCount>1)$remark.='-'.$i;
            }
            else{
                $remark = deltaServiceRemark($srv_remark, $uid);
            }
        
            if($portType == "auto"){
                file_put_contents('settings/temp.txt',$port.'-'.$last_num);
            }else{
                $port = rand(1111,65000);
            }
        
            if($inbound_id == 0){   
                if($serverType == "marzban" || $serverType == "pasarguard"){
                    $response = deltaServiceCreateWithRemarkRetry(fn($name)=>addMarzbanUser($server_id, $name, $volume, $days, $fid), $remark);
                }
                else{
                    $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid); 
                    if(is_object($response) && empty($response->success)){
                        if(strstr($response->msg??'', "Duplicate email")) $remark = deltaServiceRemarkRetry((string)$remark) ?? $remark;
                        elseif(strstr($response->msg??'', "Port already exists")) $port = rand(1111,65000);

                        $response = addUser($server_id, $uniqid, $protocol, $port, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $fid);
                    }
                }
            }else {
                $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid); 
                if(is_object($response) && empty($response->success)){
                    if(strstr($response->msg??'', "Duplicate email")) $remark = deltaServiceRemarkRetry((string)$remark) ?? $remark;

                    $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $fid);
                } 
            }
            if(is_null($response)){
                $rollbackReceiptProvision(false,$response);
                sendMessage("⏳ اتصال به سرور برقرار نشد؛ سفارش شما برای بررسی باقی مانده است.\n".deltaTrackingLine($payProvisionHash),null,'HTML',$uid);
                exit;
            }
        	if($response == "inbound not Found"){
                $rollbackReceiptProvision();
                sendMessage("⏳ انباند $inbound_id در سرور پیدا نشد؛ سفارش شما برای بررسی باقی مانده است.\n".deltaTrackingLine($payProvisionHash),null,'HTML',$uid);
        		exit;
        	}
            if(!is_object($response) || empty($response->success)){
                $rollbackReceiptProvision(false,$response);
                sendMessage("⏳ تحویل سرویس نیاز به بررسی مدیر دارد.\n".deltaTrackingLine($payProvisionHash),null,'HTML',$uid);
                sendToAdmins("خطای سرور {$serverInfo['title']}:\n\n" . ($response->msg??'پاسخ نامعتبر') . "\n" . deltaTrackingLine($payProvisionHash), null, 'HTML');
                exit;
            }
                
            if($serverType == "marzban" || $serverType == "pasarguard"){
                $panelPayload = xuiPreparePanelOrderPayload($server_id, $panelUrl, $serverType, $response, $remark, $inbound_id);
                $subLink = $panelPayload['subLink'];
                $token = $panelPayload['token'];
                $uniqid = $panelPayload['uuid'];
                $vraylink = $panelPayload['links'];
                $vray_link = $panelPayload['json'];
            }
            else{
                $token = RandomString(30);
                $subLink = (xuiBotStateIsOn($botState, 'subLinkState', 'on') || xuiBotStateIsOn($botState, 'qrSubState', 'off'))?xuiResolveClientSubLink($server_id, $panelUrl, $response->sub_link ?? '', $inbound_id, $uniqid, $remark):"";
        
                $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id, $rahgozar, $customPath, $customPort, $customSni);
                $vray_link = json_encode($vraylink);
            }
            $agent_bought = $payInfo['agent_bought'];
    
        	$stmt = $connection->prepare("INSERT INTO `orders_list` 
        	    (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`, `agent_bought`)
        	    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?, ?);");
            $stmt->bind_param("sssiiisssisiiii", $uid, $token, $payProvisionHash, $fid, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $eachPrice, $date, $rahgozar, $agent_bought);
            deltaQuotaStoreOrder($stmt,$uid,deltaQuotaOrderCost($file_detail,$volume,false),$payProvisionHash);
            $order = $stmt->get_result();
            $stmt->close();
            (function_exists('npvSendManualLockRequestOrNormal') ? npvSendManualLockRequestOrNormal($uid, $protocol, $remark, $volume, $days, $botState, $serverType, $vraylink, $botUrl, $uniqid, $subLink, "mainMenu", $file_detail ?? [], $payInfo['description'] ?? '', $serverInfo ?? []) : xuiSendOrderDeliveryPhoto($uid, $protocol, $remark, $volume, $days, $botState, $serverType, $vraylink, $botUrl, $uniqid, $subLink, "mainMenu"));
            $deliveryRemarks[]=$remark;
        }
        deltaQuotaExec($connection,"UPDATE pays SET state='approved' WHERE hash_id=? AND state='processing_receipt'",'s',$payProvisionHash);
        sendMessage(deltaTrackingLine($payProvisionHash),null,'HTML',$uid);
        sendToAdmins(deltaDeliveryReportText($payProvisionHash,$uid,$deliveryRemarks?:[$remark??''],$volume,$days,$price).bfAdminSaleSummary($payProvisionHash),null,'HTML');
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

    unset($markup[count($markup)-1]);
    $markup[] = [['text'=>"✅",'callback_data'=>"deltach"]];
    $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);

    editKeys($keys);
    if($payInfo['type'] != "RENEW_SCONFIG"){
        $filename = $file_detail['title'];
        $fileprice = number_format($file_detail['price']);
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=?");
        $stmt->bind_param("i", $uid);
        $stmt->execute();
        $user_detail= $stmt->get_result()->fetch_assoc();
        $stmt->close();
    
        if($user_detail['refered_by'] != null){
            $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'INVITE_BANNER_AMOUNT'");
            $stmt->execute();
            $inviteAmount = $stmt->get_result()->fetch_assoc()['value']??0;
            $stmt->close();
            $inviterId = $user_detail['refered_by'];
            
            $stmt = $connection->prepare("UPDATE `users` SET `wallet` = `wallet` + ? WHERE `userid` = ?");
            $stmt->bind_param("ii", $inviteAmount, $inviterId);
            $stmt->execute();
            $stmt->close();
             
            sendMessage("تبریک یکی از زیر مجموعه های شما خرید انجام داد شما مبلغ " . number_format($inviteAmount) . " تومان جایزه دریافت کردید",null,null,$inviterId);
        }
    
    
        $uname = $user_detail['name'];
        $user_name = $user_detail['username'];
        
        if($admin != $from_id){
            $keys = json_encode(['inline_keyboard'=>[
                [
                    ['text'=>"به به 🛍",'callback_data'=>"deltach"]
                ],
                ]]);
                
        $msg = str_replace(['USER-ID', 'USERNAME', 'NAME', 'PRICE', 'REMARK', 'FILENAME'],
                    [$uid, $user_name, $uname, $price, $remark,$filename], $mainValues['invite_buy_new_account']);
            
            sendToAdmins($msg);
        }
    }
}
if(preg_match('/^declineOffer(.+)_(\d+)$/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser('declineOfferReason|'.$match[1].'|'.$match[2].'|'.$message_id);
    sendMessage('دلیل رد رسید را بفرستید تا رزرو این پیشنهاد آزاد شود.',$cancelKey);
    exit();
}
if(preg_match('/^declineOfferReason\|([^|]+)\|(\d+)\|(\d+)$/',$userInfo['step'] ?? '',$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    $hash=$match[1]; $uid=(int)$match[2]; $receiptMessageId=(int)$match[3];
    $stmt=$connection->prepare("UPDATE `pays` SET `state`='declined' WHERE `hash_id`=? AND `state` IN ('have_sent','need_admin')");
    $stmt->bind_param('s',$hash); $stmt->execute(); $changed=$stmt->affected_rows; $stmt->close();
    if($changed!==1){ alert('این سفارش قبلاً بررسی یا لغو شده است.',true); setUser(); exit; }
    editKeys(json_encode(['inline_keyboard'=>[[['text'=>'لغو شد ❌','callback_data'=>'deltach']]]],JSON_UNESCAPED_UNICODE),$receiptMessageId);
    sendMessage((string)$text,null,null,$uid);
    sendMessage('رسید رد شد و موجودی رزروشده آزاد شد.',$removeKeyboard);
    setUser();
    exit();
}
if(preg_match('/decline/',$data) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser($data . "_" . $message_id);
    sendMessage('دلیلت از عدم تایید چیه؟ ( بفرس براش ) 😔 ',$cancelKey);
}
if(preg_match('/decline(\d+)_(\d+)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) and $text != $buttonValues['cancel']){
    setUser();
    $uid = $match[1];
    editKeys(
        json_encode(['inline_keyboard'=>[
	    [['text'=>"لغو شد ❌",'callback_data'=>"deltach"]]
	    ]]) ,$match[2]);

    sendMessage('پیامت رو براش ارسال کردم ... 🤝',$removeKeyboard);
    sendMessage($mainValues['reached_main_menu'],getMainKeys());
    
    sendMessage($text, null, null, $uid);
}
if($data=="supportSection"){
    smartSendOrEdit($message_id,"به بخش پشتیبانی خوش اومدی🛂\nلطفا، یکی از دکمه های زیر را انتخاب نمایید.",
        json_encode(['inline_keyboard'=>[
        [['text'=>"✉️ ثبت تیکت",'callback_data'=>"usersNewTicket"]],
        [['text'=>"تیکت های باز 📨",'callback_data'=>"usersOpenTickets"],['text'=>"📮 لیست تیکت ها", 'callback_data'=>"userAllTickets"]],
        [['text'=>$buttonValues['back_button'],'callback_data'=>"mainMenu"]]
        ]]));
}
if($data== "usersNewTicket"){
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'TICKETS_CATEGORY'");
    $stmt->execute();
    $ticketCategory = $stmt->get_result();
    $stmt->close();
    $keys = array();
    $temp = array();
    if($ticketCategory->num_rows >0){
        while($row = $ticketCategory->fetch_assoc()){
            $ticketName = $row['value'];
            $temp[] = ['text'=>$ticketName,'callback_data'=>"supportCat$ticketName"];
            
            if(count($temp) == 2){
                array_push($keys,$temp);
                $temp = null;
            }
        }
        
        if($temp != null){
            if(count($temp)>0){
                array_push($keys,$temp);
                $temp = null;
            }
        }
        $temp[] = ['text'=>$buttonValues['back_button'],'callback_data'=>"mainMenu"];
        array_push($keys,$temp);
        smartSendOrEdit($message_id,"💠لطفا واحد مورد نظر خود را انتخاب نمایید!",json_encode(['inline_keyboard'=>$keys]));
    }else{
        alert("ای وای، ببخشید الان نیستم");
    }
}
// ---------- PasarGuard renewal management and user renewal ----------
// pgRenewBuildAdminReport lives in config.php so the cron worker can use it too.

if($data == 'pgRenewManage' and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id, "🔁 مدیریت تمدید پاسارگارد", pgRenewMainKeyboard());
    exit;
}
if(preg_match('/^pgRenewToggle_(MAIN_STATE|FULL_STATE|VOLUME_STATE|DAY_STATE)$/', $data, $m) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $cur = pgRenewSetting($m[1], 'on');
    pgRenewSetSetting($m[1], $cur=='on'?'off':'on');
    editKeys(pgRenewMainKeyboard());
    exit;
}
if(preg_match('/^pgRenewList_(volume|day)$/', $data, $m) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id, $m[1]=='volume'?'📦 پلن‌های گیگی پاسارگارد':'📅 پلن‌های روز پاسارگارد', pgRenewPlanListKeyboard($m[1]));
    exit;
}
if(preg_match('/^pgRenewAdd_(volume|day)$/', $data, $m) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser('pgRenewAddTitle_'.$m[1]);
    delMessage();
    sendMessage("اسم دکمه پلن را وارد کنید:\nمثال: 1 گیگ", $cancelKey);
    exit;
}
if(preg_match('/^pgRenewAddTitle_(volume|day)$/', $userInfo['step'] ?? '', $m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $kind=$m[1];
    setUser('pgRenewAddAmount_'.$kind.'_'.base64_encode($text));
    sendMessage($kind=='volume' ? "چند گیگ باشد؟ فقط عدد بفرست:" : "چند روز باشد؟ فقط عدد بفرست:");
    exit;
}
if(preg_match('/^pgRenewAddAmount_(volume|day)_(.+)$/', $userInfo['step'] ?? '', $m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(!is_numeric($text)){ sendMessage($mainValues['send_only_number'] ?? 'فقط عدد وارد کنید'); exit; }
    $kind=$m[1]; $title=base64_decode($m[2]);
    setUser('pgRenewAddPrice_'.$kind.'_'.base64_encode($title).'_'.base64_encode($text));
    sendMessage("قیمت پلن را به تومان وارد کنید:");
    exit;
}
if(preg_match('/^pgRenewAddPrice_(volume|day)_(.+)_(.+)$/', $userInfo['step'] ?? '', $m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(!is_numeric($text)){ sendMessage($mainValues['send_only_number'] ?? 'فقط عدد وارد کنید'); exit; }
    $kind=$m[1]; $title=base64_decode($m[2]); $amount=base64_decode($m[3]);
    setUser('pgRenewAddDescr_'.$kind.'_'.base64_encode($title).'_'.base64_encode($amount).'_'.base64_encode($text));
    sendMessage("توضیحات پلن را وارد کنید؛ اگر توضیح نمی‌خوای /empty بفرست:");
    exit;
}
if(preg_match('/^pgRenewAddDescr_(volume|day)_(.+)_(.+)_(.+)$/', $userInfo['step'] ?? '', $m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    pgRenewEnsureTables();
    $kind=$m[1]; $title=base64_decode($m[2]); $amount=(float)base64_decode($m[3]); $price=(int)base64_decode($m[4]);
    $descr = ($text == '/empty') ? '' : $text;
    $now=time();
    $stmt=$connection->prepare("INSERT INTO `pg_renew_plans` (`kind`,`title`,`amount`,`price`,`descr`,`active`,`created_at`) VALUES (?,?,?,?,?,1,?)");
    $stmt->bind_param('ssdisi',$kind,$title,$amount,$price,$descr,$now);
    $stmt->execute(); $stmt->close();
    setUser();
    sendMessage("✅ پلن تمدید پاسارگارد ساخته شد", $removeKeyboard);
    sendMessage("🔁 مدیریت تمدید پاسارگارد", pgRenewMainKeyboard());
    exit;
}
if(preg_match('/^pgRenewEdit_(\d+)$/', $data, $m) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $kb=pgRenewEditKeyboard((int)$m[1]);
    if(!$kb){ alert('پلن پیدا نشد'); exit; }
    smartSendOrEdit($message_id, "ویرایش پلن تمدید پاسارگارد", $kb);
    exit;
}
if(preg_match('/^pgRenewTogglePlan_(\d+)$/', $data, $m) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    pgRenewEnsureTables();
    $id=(int)$m[1];
    $connection->query("UPDATE `pg_renew_plans` SET `active`=IF(`active`=1,0,1) WHERE `id`=$id");
    editKeys(pgRenewEditKeyboard($id));
    exit;
}
if(preg_match('/^pgRenewDelete_(\d+)$/', $data, $m) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    pgRenewEnsureTables(); $id=(int)$m[1];
    $stmt=$connection->prepare("SELECT `kind` FROM `pg_renew_plans` WHERE `id`=? LIMIT 1");
    $stmt->bind_param('i',$id); $stmt->execute(); $row=$stmt->get_result()->fetch_assoc(); $stmt->close();
    $kind=$row['kind']??'volume';
    $stmt=$connection->prepare("DELETE FROM `pg_renew_plans` WHERE `id`=?");
    $stmt->bind_param('i',$id); $stmt->execute(); $stmt->close();
    alert('حذف شد'); editKeys(pgRenewPlanListKeyboard($kind)); exit;
}
if(preg_match('/^pgRenewChange_(title|amount|price|descr)_(\d+)$/', $data, $m) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser('pgRenewChange_'.$m[1].'_'.$m[2]);
    delMessage();
    $txt = ['title'=>'نام جدید دکمه را وارد کنید:','amount'=>'مقدار جدید را وارد کنید:','price'=>'قیمت جدید را به تومان وارد کنید:','descr'=>'توضیحات جدید را وارد کنید؛ برای حذف /empty بفرست:'][$m[1]];
    sendMessage($txt, $cancelKey); exit;
}
if(preg_match('/^pgRenewChange_(title|amount|price|descr)_(\d+)$/', $userInfo['step'] ?? '', $m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    pgRenewEnsureTables(); $field=$m[1]; $id=(int)$m[2];
    if(in_array($field,['amount','price']) && !is_numeric($text)){ sendMessage($mainValues['send_only_number'] ?? 'فقط عدد وارد کنید'); exit; }
    $dbField = $field == 'descr' ? 'descr' : $field;
    $value = ($field=='descr' && $text=='/empty') ? '' : $text;
    $stmt=$connection->prepare("UPDATE `pg_renew_plans` SET `$dbField`=? WHERE `id`=?");
    if($field=='price'){ $iv=(int)$value; $stmt->bind_param('ii',$iv,$id); }
    elseif($field=='amount'){ $fv=(float)$value; $stmt->bind_param('di',$fv,$id); }
    else { $stmt->bind_param('si',$value,$id); }
    $stmt->execute(); $stmt->close(); setUser();
    sendMessage('✅ ذخیره شد', $removeKeyboard);
    sendMessage('ویرایش پلن تمدید پاسارگارد', pgRenewEditKeyboard($id));
    exit;
}

if(preg_match('/^pgRenewMenu(\d+)$/', $data, $m)){
    $oid=(int)$m[1];
    $stmt=$connection->prepare("SELECT `server_id` FROM `orders_list` WHERE `id`=? AND `userid`=? LIMIT 1");
    $stmt->bind_param('ii',$oid,$from_id); $stmt->execute(); $order=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$order){ alert($mainValues['no_order_found'] ?? 'سرویس پیدا نشد'); exit; }
    $kb=pgRenewUserMenuKeyboard($oid,(int)$order['server_id']);
    if(!$kb){ alert('تمدید غیرفعال است'); exit; }
    smartSendOrEdit($message_id, "🔁 نوع تمدید سرویس را انتخاب کنید:", $kb);
    exit;
}
if(preg_match('/^pgRenewFull_(\d+)$/',$data,$m)){
    $oid=(int)$m[1];
    $stmt=$connection->prepare("SELECT o.*,sc.type AS server_type FROM `orders_list` o LEFT JOIN `server_config` sc ON sc.id=o.server_id WHERE o.id=? AND o.userid=? LIMIT 1");
    $stmt->bind_param('ii',$oid,$from_id);$stmt->execute();$order=$stmt->get_result()->fetch_assoc();$stmt->close();
    if(!$order){alert($mainValues['no_order_found']??'سرویس پیدا نشد');exit;}
    if(($order['server_type']??'')!=='pasarguard'){alert('این نوع تمدید برای اشتراک شما در دسترس نیست.',true);exit;}
    $warning="<b>⚠️ توجه ⚠️</b>\n\n<b>کاربر عزیز، با تمدید کلی اشتراک، حجم باقی‌مانده و زمان باقی‌مانده فعلی شما صفر خواهد شد و پلن جدید روی همان اشتراک قبلی فعال می‌شود. ✅️</b>\n\n<b>لینک اشتراک شما تغییر نخواهد کرد.</b>\n\nدر صورت رضایت، روی دکمه «تأیید و ادامه» بزنید تا به مرحله بعد هدایت شوید.";
    $kb=json_encode(['inline_keyboard'=>[[['text'=>'✅ تأیید و ادامه','callback_data'=>'pgRenewFullConfirm_'.$oid]],[['text'=>$buttonValues['back_button'],'callback_data'=>'pgRenewMenu'.$oid]]]],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    smartSendOrEdit($message_id,$warning,$kb,'HTML');exit;
}
if(preg_match('/^pgRenewFullConfirm_(\d+)$/',$data,$m)){
    $oid=(int)$m[1];
    $stmt=$connection->prepare("SELECT o.*,sc.type AS server_type FROM `orders_list` o LEFT JOIN `server_config` sc ON sc.id=o.server_id WHERE o.id=? AND o.userid=? LIMIT 1");
    $stmt->bind_param('ii',$oid,$from_id);$stmt->execute();$order=$stmt->get_result()->fetch_assoc();$stmt->close();
    if(!$order||($order['server_type']??'')!=='pasarguard'){alert('سرویس پیدا نشد.',true);exit;}
    $sid=(int)$order['server_id'];ensureServerPlansQuotaSchema();
    $stmt=$connection->prepare("SELECT COALESCE(sp.catid,0) AS catid,MAX(COALESCE(NULLIF(sc.title,''),'بدون دسته‌بندی')) AS cat_title FROM `server_plans` sp LEFT JOIN `server_categories` sc ON sc.id=sp.catid WHERE sp.server_id=? AND sp.active=1 AND sp.price>=0 AND sp.type='pasarguard' AND COALESCE(sp.show_full_renew,1)=1 GROUP BY COALESCE(sp.catid,0) ORDER BY catid ASC");
    $stmt->bind_param('i',$sid);$stmt->execute();$res=$stmt->get_result();$rows=[];while($r=$res->fetch_assoc()){$rows[]=[['text'=>'📂 '.($r['cat_title']?:'بدون دسته‌بندی'),'callback_data'=>'pgRenewFullCat_'.$oid.'_'.(int)$r['catid']]];}$stmt->close();
    if(!$rows)$rows[]=[['text'=>'پلنی برای تمدید کلی ثبت نشده','callback_data'=>'deltach']];
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>'pgRenewFull_'.$oid]];
    smartSendOrEdit($message_id,'📂 دسته‌بندی موردنظر را انتخاب کنید:',json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));exit;
}
// A category now leads straight to its plans on the subscription's own
// server. Old server/duration buttons remain usable for existing messages.
if(preg_match('/^pgRenewFull(?:Cat|Server)_(\d+)_(\d+)$/D',$data,$m)
    || preg_match('/^pgRenewFullDays_(\d+)_(\d+)_(\d+)$/D',$data,$m)){
    $oid=(int)$m[1];$catid=(int)$m[2];
    $days=isset($m[3])?(int)$m[3]:null;
    $stmt=$connection->prepare("SELECT o.server_id,sc.type AS server_type FROM orders_list o LEFT JOIN server_config sc ON sc.id=o.server_id WHERE o.id=? AND o.userid=? LIMIT 1");
    $stmt->bind_param('ii',$oid,$from_id);$stmt->execute();$order=$stmt->get_result()->fetch_assoc();$stmt->close();
    if(!$order||($order['server_type']??'')!=='pasarguard'){alert('سرویس پیدا نشد.',true);exit;}
    $sid=(int)$order['server_id'];
    ensureServerPlansQuotaSchema();
    $sql="SELECT id,title,volume,days,price FROM server_plans WHERE server_id=? AND COALESCE(catid,0)=? AND active=1 AND price>=0 AND type='pasarguard' AND COALESCE(show_full_renew,1)=1";
    if($days!==null)$sql.=" AND days=?";
    $stmt=$connection->prepare($sql." ORDER BY days ASC,volume ASC,id ASC");
    if($days!==null)$stmt->bind_param('iii',$sid,$catid,$days);
    else $stmt->bind_param('ii',$sid,$catid);
    $stmt->execute();$res=$stmt->get_result();$plans=[];
    while($p=$res->fetch_assoc())$plans[]=$p;
    $stmt->close();
    $rows=[];
    $mixedDays=count(array_unique(array_map(static fn($p)=>(int)$p['days'],$plans)))>1;
    foreach($plans as $p){
        $vol=(float)$p['volume'];$planDays=(int)$p['days'];
        $vlabel=$vol>0?rtrim(rtrim(number_format($vol,2,'.',''),'0'),'.').' گیگ':'نامحدود';
        $duration=$planDays>0&&$planDays%30===0?(int)($planDays/30).' ماهه':($planDays>0?$planDays.' روزه':'بدون محدودیت زمانی');
        $title=trim((string)$p['title']);
        $label='📦 '.$vlabel.($mixedDays?' | '.$duration:'').($title!==''?' | '.$title:'').' | '.number_format((int)$p['price']).' تومان';
        $rows[]=[['text'=>$label,'callback_data'=>'pgRenewBuyFull_'.$oid.'_'.(int)$p['id']]];
    }
    if(!$rows)$rows[]=[['text'=>'پلنی برای تمدید کلی در این دسته ثبت نشده','callback_data'=>'deltach']];
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>'pgRenewFullConfirm_'.$oid]];
    smartSendOrEdit($message_id,'📦 حجم/پلن جدید را انتخاب کنید:',json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));exit;
}
if(preg_match('/^pgRenewVolList_(\d+)$/', $data, $m)){ smartSendOrEdit($message_id, 'پلن حجمی را انتخاب کنید:', pgRenewUserCustomPlansKeyboard((int)$m[1], 'volume')); exit; }
if(preg_match('/^pgRenewDayList_(\d+)$/', $data, $m)){ smartSendOrEdit($message_id, 'پلن روز را انتخاب کنید:', pgRenewUserCustomPlansKeyboard((int)$m[1], 'day')); exit; }
if(preg_match('/^pgRenewBuyFull_(\d+)_(\d+)$/', $data, $m)){
    $oid=(int)$m[1]; $pid=(int)$m[2];
    $stmt=$connection->prepare("SELECT * FROM `orders_list` WHERE `id`=? AND `userid`=? LIMIT 1");
    $stmt->bind_param('ii',$oid,$from_id); $stmt->execute(); $order=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$order){alert('سرویس پیدا نشد');exit;}
    $sid=(int)$order['server_id'];
    $stmt=$connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? AND `server_id`=? AND `active`=1 AND `type`='pasarguard' AND COALESCE(`show_full_renew`,1)=1 LIMIT 1");
    $stmt->bind_param('ii',$pid,$sid); $stmt->execute(); $plan=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$plan){ alert('پلن تمدید کلی معتبر نیست'); exit; }
    $hash=pgRenewCreatePay($from_id, 'PG_RENEW_FULL_'.$oid.'_'.$pid, (int)$plan['price']);
    $pgFinal=bfInvoicePrice($hash,(int)$plan['price']);
    $vlabel=((float)$plan['volume']>0)?rtrim(rtrim(number_format((float)$plan['volume'],2,'.',''),'0'),'.').' گیگ':'نامحدود';
    $msg="🔁 فاکتور تمدید کلی\n\n🔮 سرویس: {$order['remark']}\n📦 حجم جدید: {$vlabel}\n⏰ مدت جدید: {$plan['days']} روز\n💰 مبلغ: ".number_format($pgFinal)." تومان\n\n⚠️ با پرداخت این فاکتور، حجم و زمان باقی‌مانده قبلی حذف و پلن جدید از صفر روی همین لینک فعال می‌شود.";
    if(!empty($plan['descr'])) $msg .= "\n\n{$plan['descr']}";
    $msg = deltaAppendTracking($msg.bfInvoiceNote($hash),$hash);
    smartSendOrEdit($message_id, $msg, pgRenewPaymentKeyboard($hash, $pgFinal),"HTML"); exit;
}
if(preg_match('/^pgRenewBuyCustom_(\d+)_(\d+)$/', $data, $m)){
    $oid=(int)$m[1]; $pid=(int)$m[2]; pgRenewEnsureTables();
    $stmt=$connection->prepare("SELECT * FROM `orders_list` WHERE `id`=? AND `userid`=? LIMIT 1");
    $stmt->bind_param('ii',$oid,$from_id); $stmt->execute(); $order=$stmt->get_result()->fetch_assoc(); $stmt->close();
    $stmt=$connection->prepare("SELECT * FROM `pg_renew_plans` WHERE `id`=? AND `active`=1 LIMIT 1");
    $stmt->bind_param('i',$pid); $stmt->execute(); $plan=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$order || !$plan){ alert('سرویس یا پلن پیدا نشد'); exit; }
    $kind=$plan['kind']; $type = $kind=='volume' ? 'PG_RENEW_VOLUME_' : 'PG_RENEW_DAY_';
    $hash=pgRenewCreatePay($from_id, $type.$oid.'_'.$pid, (int)$plan['price']);
    $pgFinal=bfInvoicePrice($hash,(int)$plan['price']);
    $unit=$kind=='volume'?'گیگ':'روز';
    $msg="🔁 فاکتور تمدید\n\n🔮 سرویس: {$order['remark']}\n➕ مقدار: {$plan['amount']} {$unit}\n💰 مبلغ: ".number_format($pgFinal)." تومان";
    if(!empty($plan['descr'])) $msg .= "\n\n{$plan['descr']}";
    $msg = deltaAppendTracking($msg.bfInvoiceNote($hash),$hash);
    smartSendOrEdit($message_id, $msg, pgRenewPaymentKeyboard($hash, $pgFinal),"HTML"); exit;
}

// Pay a PasarGuard full/volume renewal from the user's GB quota.
// Date-only renewals are deliberately blocked here and remain payment-only.
if(preg_match('/^pgRenewPayQuota(.+)$/', $data, $m)){
    $hash=(string)$m[1];$reserved=false;
    try{
        $stmt=$connection->prepare("SELECT * FROM `pays` WHERE `hash_id`=? AND `user_id`=? LIMIT 1");
        $stmt->bind_param('si',$hash,$from_id); $stmt->execute(); $pay=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if(!$pay){ throw new Exception('فاکتور پیدا نشد'); }
        if(($pay['state']??'')!=='pending'){ throw new Exception('این فاکتور قبلاً پردازش شده است'); }

        $qInfo=pgRenewQuotaInfoByPayType($pay['type']??'');
        if(empty($qInfo['eligible'])){
            throw new Exception('تمدید روز فقط با پرداخت انجام می‌شود و از سهمیه قابل استفاده نیست');
        }
        $oid=(int)$qInfo['order_id'];
        $days=(int)$qInfo['days'];
        $volume=(float)$qInfo['volume'];
        $quotaCharge=(int)$qInfo['quota_charge'];

        $stmt=$connection->prepare("SELECT `id` FROM `orders_list` WHERE `id`=? AND `userid`=? LIMIT 1");
        $stmt->bind_param('ii',$oid,$from_id); $stmt->execute(); $owned=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if(!$owned) throw new Exception('این سرویس متعلق به حساب شما نیست');


        deltaQuotaReserve($pay,$from_id,$quotaCharge,1,true);$reserved=true;
        register_shutdown_function(function()use($from_id,$hash){try{deltaQuotaFail($from_id,$hash,false);}catch(Throwable $e){error_log('Quota renewal cleanup failed');}});
        $fullReset=(($qInfo['kind']??'')==='full');$fullPlanId=(int)($qInfo['plan_id']??0);
        $res=pgRenewApply($oid,$days,$volume,$fullReset,$fullPlanId,$hash,$from_id);
        if(!is_object($res)||empty($res->success))throw new RuntimeException(($res->msg??'تمدید تأیید نشد').'؛ سهمیه کسر نشد.');
        deltaQuotaCompleteRenewal($from_id,$hash,$quotaCharge);$reserved=false;
        $remainingAfter=getUserRemainingBuyVolume($from_id);
        notifyUserQuotaIfLow($from_id);
        $reportPay=$pay;
        $reportPay['price']=0;
        $reportPay['state']='paid_with_quota';
        $adminReport=pgRenewBuildAdminReport($reportPay,$oid,$days,$volume,$from_id).
            "\n🎁 روش تمدید: <b>کسر از سهمیه گیگی</b>".
            "\n📉 سهمیه کسرشده: <b>{$quotaCharge} گیگ</b>".
            "\n📦 سهمیه باقی‌مانده: <b>".($remainingAfter===null?'نامحدود':((int)$remainingAfter.' گیگ'))."</b>";
        sendToAdmins($adminReport,null,'HTML');

        $volText=rtrim(rtrim(number_format($volume,2,'.',''),'0'),'.'); if($volText==='') $volText='0';
        smartSendOrEdit($message_id,
            "✅ تمدید با موفقیت از سهمیه انجام شد\n\n➕ حجم افزوده: {$volText} گیگ\n➕ روز افزوده: {$days} روز\n📉 سهمیه کسرشده: {$quotaCharge} گیگ\n📦 سهمیه باقی‌مانده: ".($remainingAfter===null?'نامحدود':((int)$remainingAfter.' گیگ')),
            getMainKeys());
        exit;
    }catch(Throwable $e){
        if($reserved){deltaQuotaFail($from_id,$hash,!empty($res->no_mutation));deltaProvisionFailureReport($hash,$from_id,$res??null);}
        alert($e->getMessage(),true);exit;
    }
}

if(preg_match('/^pgRenewPayWallet(.+)$/', $data, $m)){
    $hash=$m[1];
    $stmt=$connection->prepare("SELECT * FROM `pays` WHERE `hash_id`=? LIMIT 1");
    $stmt->bind_param('s',$hash); $stmt->execute(); $pay=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$pay||(int)$pay['user_id']!==(int)$from_id){ alert('فاکتور پیدا نشد'); exit; }
    if(($pay['state']??'')!=='pending'){alert('این فاکتور قبلاً پردازش شده است.',true);exit;}
    if((int)$userInfo['wallet'] < (int)$pay['price']){ alert('موجودی کیف پول کافی نیست', true); exit; }
    $type=$pay['type']; $days=0; $volume=0; $oid=0; $fullReset=false; $fullPlanId=0;
    if(preg_match('/^PG_RENEW_FULL_(\d+)_(\d+)$/',$type,$mm)){
        $oid=(int)$mm[1]; $pid=(int)$mm[2]; $fullReset=true; $fullPlanId=$pid;
        $stmt=$connection->prepare("SELECT `days`,`volume` FROM `server_plans` WHERE `id`=? LIMIT 1"); $stmt->bind_param('i',$pid); $stmt->execute(); $pl=$stmt->get_result()->fetch_assoc(); $stmt->close();
        $days=(int)($pl['days']??0); $volume=(float)($pl['volume']??0);
    } elseif(preg_match('/^PG_RENEW_VOLUME_(\d+)_(\d+)$/',$type,$mm)){
        $oid=(int)$mm[1]; $pid=(int)$mm[2]; $stmt=$connection->prepare("SELECT `amount` FROM `pg_renew_plans` WHERE `id`=? LIMIT 1"); $stmt->bind_param('i',$pid); $stmt->execute(); $pl=$stmt->get_result()->fetch_assoc(); $stmt->close(); $volume=(float)($pl['amount']??0);
    } elseif(preg_match('/^PG_RENEW_DAY_(\d+)_(\d+)$/',$type,$mm)){
        $oid=(int)$mm[1]; $pid=(int)$mm[2]; $stmt=$connection->prepare("SELECT `amount` FROM `pg_renew_plans` WHERE `id`=? LIMIT 1"); $stmt->bind_param('i',$pid); $stmt->execute(); $pl=$stmt->get_result()->fetch_assoc(); $stmt->close(); $days=(int)($pl['amount']??0);
    }
    if($oid<=0){ alert('نوع فاکتور نامعتبر است'); exit; }
    if(!deltaWalletUserLock($from_id)||!deltaWalletHasFunds($from_id,(int)$pay['price'])){alert('موجودی کافی نیست یا سفارش دیگری در حال پردازش است.',true);exit;}
    if(deltaQuotaExec($connection,"UPDATE pays SET state='processing' WHERE id=? AND user_id=? AND state='pending'",'ii',(int)$pay['id'],(int)$from_id)!==1)exit;
    register_shutdown_function(function()use($hash,$from_id){try{deltaWalletProvisionFail($hash,$from_id,false);}catch(Throwable $e){error_log('Renewal cleanup failed');}});
    $res=pgRenewApply($oid,$days,$volume,$fullReset,$fullPlanId,$hash,$from_id);
    if(!is_object($res) || empty($res->success)){ deltaWalletProvisionFail($hash,$from_id,is_object($res)&&!empty($res->no_mutation));deltaProvisionFailureReport($hash,$from_id,$res);alert('خطا در تمدید: '.($res->msg??'خطای نامشخص'), true); exit; }
    deltaQuotaRecordPaidVolume($from_id,$hash,$fullReset?(int)(pgRenewQuotaInfoByPayType($type)['quota_charge']??0):$volume);
    deltaWalletProvisionComplete($hash,$from_id,(int)$pay['price']);
    sendToAdmins(pgRenewBuildAdminReport($pay, $oid, $days, $volume, $from_id), null, 'HTML');
    smartSendOrEdit($message_id, "✅ تمدید با موفقیت انجام شد\n➕ حجم: $volume گیگ\n➕ روز: $days روز", getMainKeys());
    exit;
}
if(preg_match('/^pgRenewPayCart(.+)$/', $data, $m)){
    $hash=$m[1]; setUser('pgRenewPayCart'.$hash); delMessage();
    $pgCardPay=deltaCardPayOwned($hash);
    if(!$pgCardPay){ sendMessage('❌ فاکتور پیدا نشد یا متعلق به شما نیست.',null,null); exit; }
    deltaCardShowInvoice($pgCardPay);
    exit;
}
if(preg_match('/^pgRenewPayCart(.+)$/', $userInfo['step'] ?? '', $m) && $text != $buttonValues['cancel']){
    if(!isset($update->message->photo)){ sendMessage($mainValues['please_send_only_image'] ?? 'فقط عکس رسید را ارسال کنید'); exit; }
    $hash=$m[1];
    $stmt=$connection->prepare("SELECT * FROM `pays` WHERE `hash_id`=? LIMIT 1"); $stmt->bind_param('s',$hash); $stmt->execute(); $pay=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$pay){ sendMessage('فاکتور پیدا نشد', $removeKeyboard); setUser(); exit; }
    $photos = $update->message->photo;
    $lastPhoto = is_array($photos) ? end($photos) : end($photos);
    $fileid = $lastPhoto->file_id ?? '';
    sendMessage(deltaAppendTracking($mainValues['renew_order_sent'] ?? 'رسید ارسال شد',$hash), $removeKeyboard, 'HTML'); sendMessage($mainValues['reached_main_menu'], getMainKeys()); setUser();
    $keys=getReceiptAdminKeyboard('approvePgRenew'.$hash, 'decPgRenew'.$hash, $from_id);
    $res=sendPhotoToAdmins($fileid, deltaAppendTracking("🔁 درخواست تمدید\n\n👤 کاربر: $from_id\n💰 مبلغ: ".number_format((int)$pay['price'])." تومان",$hash), $keys, 'HTML', $hash);
    $msgId = is_object($res) && isset($res->result->message_id) ? $res->result->message_id : 0;
    $stmt=$connection->prepare("UPDATE `pays` SET `state`='have_sent', `message_id`=? WHERE `hash_id`=? AND `state`='pending'"); $stmt->bind_param('is',$msgId,$hash); $stmt->execute(); $stmt->close();
    if(function_exists('deltaMarkReceiptSubmitted')) deltaMarkReceiptSubmitted($hash);
    exit;
}
if(preg_match('/^approvePgRenew(.+)$/', $data, $m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $hash=$m[1];
    $stmt=$connection->prepare("SELECT * FROM `pays` WHERE `hash_id`=? LIMIT 1"); $stmt->bind_param('s',$hash); $stmt->execute(); $pay=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$pay){ alert('فاکتور پیدا نشد'); exit; }
    if(($pay['state'] ?? '')==='cancelled_by_user'){ alert('این سفارش توسط کاربر لغو شده و قابل تأیید نیست.',true); editKeys(json_encode(['inline_keyboard'=>[[['text'=>'❌ لغو شده توسط کاربر','callback_data'=>'deltach']]]],JSON_UNESCAPED_UNICODE)); exit; }
    $stmt=$connection->prepare("UPDATE pays SET state='processing_receipt' WHERE hash_id=? AND state IN ('have_sent','need_admin')");
    $stmt->bind_param('s',$hash); $stmt->execute(); $claimed=$stmt->affected_rows===1; $stmt->close();
    if(!$claimed){alert('این رسید قبلاً پردازش شده یا لغو شده است.',true);exit;}
    $type=$pay['type']; $days=0; $volume=0; $oid=0; $fullReset=false; $fullPlanId=0;
    if(preg_match('/^PG_RENEW_FULL_(\d+)_(\d+)$/',$type,$mm)){ $oid=(int)$mm[1]; $pid=(int)$mm[2]; $fullReset=true; $fullPlanId=$pid; $stmt=$connection->prepare("SELECT `days`,`volume` FROM `server_plans` WHERE `id`=? LIMIT 1"); $stmt->bind_param('i',$pid); $stmt->execute(); $pl=$stmt->get_result()->fetch_assoc(); $stmt->close(); $days=(int)($pl['days']??0); $volume=(float)($pl['volume']??0); }
    elseif(preg_match('/^PG_RENEW_VOLUME_(\d+)_(\d+)$/',$type,$mm)){ $oid=(int)$mm[1]; $pid=(int)$mm[2]; $stmt=$connection->prepare("SELECT `amount` FROM `pg_renew_plans` WHERE `id`=? LIMIT 1"); $stmt->bind_param('i',$pid); $stmt->execute(); $pl=$stmt->get_result()->fetch_assoc(); $stmt->close(); $volume=(float)($pl['amount']??0); }
    elseif(preg_match('/^PG_RENEW_DAY_(\d+)_(\d+)$/',$type,$mm)){ $oid=(int)$mm[1]; $pid=(int)$mm[2]; $stmt=$connection->prepare("SELECT `amount` FROM `pg_renew_plans` WHERE `id`=? LIMIT 1"); $stmt->bind_param('i',$pid); $stmt->execute(); $pl=$stmt->get_result()->fetch_assoc(); $stmt->close(); $days=(int)($pl['amount']??0); }
    $res=pgRenewApply($oid,$days,$volume,$fullReset,$fullPlanId,$hash,(int)$pay['user_id']);
    if(!is_object($res) || empty($res->success)){
        $stmt=$connection->prepare("UPDATE pays SET state='have_sent' WHERE hash_id=? AND state='processing_receipt'");
        $stmt->bind_param('s',$hash); $stmt->execute(); $stmt->close();
        deltaProvisionFailureReport($hash,(int)$pay['user_id'],$res);
        alert('خطا در تمدید: '.($res->msg??'خطا'), true); exit;
    }
    deltaQuotaRecordPaidVolume((int)$pay['user_id'],$hash,$fullReset?(int)(pgRenewQuotaInfoByPayType($type)['quota_charge']??0):$volume);
    $stmt=$connection->prepare("UPDATE `pays` SET `state`='approved' WHERE `hash_id`=? AND state='processing_receipt'"); $stmt->bind_param('s',$hash); $stmt->execute(); $stmt->close();
    editKeys(json_encode(['inline_keyboard'=>[[['text'=>'✅ تایید شد','callback_data'=>'deltach']]]], JSON_UNESCAPED_UNICODE));
    sendToAdmins(pgRenewBuildAdminReport($pay, $oid, $days, $volume, (int)$pay['user_id']), null, 'HTML');
    sendMessage(deltaAppendTracking("✅ سرویس شما با موفقیت تمدید شد\n➕ حجم: $volume گیگ\n➕ روز: $days روز",$hash), null, "HTML", $pay['user_id']);
    exit;
}
if(preg_match('/^decPgRenew(.+)$/', $data, $m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $hash=$m[1];$stmt=$connection->prepare("UPDATE `pays` SET `state`='rejected' WHERE `hash_id`=? AND `state` IN ('pending','have_sent','send')");if($stmt){$stmt->bind_param('s',$hash);$stmt->execute();$stmt->close();}
    editKeys(json_encode(['inline_keyboard'=>[[['text'=>'❌ رد شد','callback_data'=>'deltach']]]], JSON_UNESCAPED_UNICODE));
    alert('رد شد'); exit;
}

if($data == 'dayPlanSettings' and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `increase_day`");
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    if($res->num_rows == 0){
       smartSendOrEdit($message_id, 'لیست پلن های زمانی خالی است ',json_encode([
                'inline_keyboard' => [
                    [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]],
                    [['text'=>$buttonValues['back_button'],'callback_data'=>"backplan"]]
                ]
            ]));
        exit;
    }
    $keyboard = [];
    $keyboard[] = [['text'=>"حذف",'callback_data'=>"deltach"],['text'=>"قیمت",'callback_data'=>"deltach"],['text'=>"تعداد روز",'callback_data'=>"deltach"]];
    while($cat = $res->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price=number_format($cat['price']) . " تومان";
        $acount =$cat['acount'];

        $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteDayPlan" . $id],['text'=>$price,'callback_data'=>"changeDayPlanPrice" . $id],['text'=>$title,'callback_data'=>"changeDayPlanDay" . $id]];
    }
    $keyboard[] = [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]];
    $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "backplan"]];
    $msg = ' 📍 برای دیدن جزییات پلن زمانی روی آن بزنید👇';
    
    smartSendOrEdit($message_id,$msg,json_encode([
            'inline_keyboard' => $keyboard
        ]));

    exit;
}
if($data=='addNewDayPlan' and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser($data);
    delMessage();
    sendMessage("تعداد روز و قیمت آن را بصورت زیر وارد کنید :
10-30000

مقدار اول مدت زمان (10) روز
مقدار دوم قیمت (30000) تومان
 ",$cancelKey);exit;
}
if($userInfo['step'] == "addNewDayPlan" and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $input = explode('-',$text); 
    $volume = $input[0];
    $price = $input[1];
    $stmt = $connection->prepare("INSERT INTO `increase_day` VALUES (NULL, ?, ?)");
    $stmt->bind_param("ii", $volume, $price);
    $stmt->execute();
    $stmt->close();
    
    sendMessage("پلن زمانی جدید با موفقیت اضافه شد",$removeKeyboard);
    sendMessage($mainValues['reached_main_menu'],getAdminKeys());
    setUser();
}
if(preg_match('/^deleteDayPlan(\d+)/',$data,$match) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("DELETE FROM `increase_day` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    alert("پلن موردنظر با موفقیت حذف شد");
    
    
    $stmt = $connection->prepare("SELECT * FROM `increase_day`");
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    if($res->num_rows == 0){
       smartSendOrEdit($message_id, 'لیست پلن های زمانی خالی است ',json_encode([
                'inline_keyboard' => [
                    [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]],
                    [['text'=>$buttonValues['back_button'],'callback_data'=>"managePanel"]]
                ]
            ]));
        exit;
    }
    $keyboard = [];
    $keyboard[] = [['text'=>"حذف",'callback_data'=>"deltach"],['text'=>"قیمت",'callback_data'=>"deltach"],['text'=>"تعداد روز",'callback_data'=>"deltach"]];
    while($cat = $res->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price=number_format($cat['price']) . " تومان";
        $acount =$cat['acount'];

        $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteDayPlan" . $id],['text'=>$price,'callback_data'=>"changeDayPlanPrice" . $id],['text'=>$title,'callback_data'=>"changeDayPlanDay" . $id]];
    }
    $keyboard[] = [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]];
    $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]];
    $msg = ' 📍 برای دیدن جزییات پلن زمانی روی آن بزنید👇';
    
    smartSendOrEdit($message_id,$msg,json_encode([
            'inline_keyboard' => $keyboard
        ]));

    exit;
}
if(preg_match('/^changeDayPlanPrice(\d+)/',$data,$match) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser($data);
    delMessage();
    sendMessage("قیمت جدید را وارد کنید:", $cancelKey);
    exit;
}
if(preg_match('/^changeDayPlanPrice(\d+)/',$userInfo['step'],$match) and $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        setUser();
        $stmt = $connection->prepare("UPDATE `increase_day` SET `price` = ? WHERE `id` = ?");
        $stmt->bind_param("ii", $text, $match[1]);
        $stmt->execute();
        $stmt->close();
        
        sendMessage("✅عملیات با موفقیت انجام شد",$removeKeyboard);
        
        $stmt = $connection->prepare("SELECT * FROM `increase_day`");
        $stmt->execute();
        $res = $stmt->get_result();
        $stmt->close();
    
        if($res->num_rows == 0){
           sendMessage( 'لیست پلن های زمانی خالی است ',json_encode([
                    'inline_keyboard' => [
                        [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]],
                        [['text'=>$buttonValues['back_button'],'callback_data'=>"managePanel"]]
                    ]
                ]));
            exit;
        }
        $keyboard = [];
        $keyboard[] = [['text'=>"حذف",'callback_data'=>"deltach"],['text'=>"قیمت",'callback_data'=>"deltach"],['text'=>"تعداد روز",'callback_data'=>"deltach"]];
        while($cat = $res->fetch_assoc()){
            $id = $cat['id'];
            $title = $cat['volume'];
            $price=number_format($cat['price']) . " تومان";
            $acount =$cat['acount'];
    
            $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteDayPlan" . $id],['text'=>$price,'callback_data'=>"changeDayPlanPrice" . $id],['text'=>$title,'callback_data'=>"changeDayPlanDay" . $id]];
        }
        $keyboard[] = [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]];
        $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]];
        $msg = ' 📍 برای دیدن جزییات پلن زمانی روی آن بزنید👇';
        
        sendMessage($msg,json_encode([
                'inline_keyboard' => $keyboard
            ]));
    
        
    }else{
        sendMessage("یک مقدار عددی و صحیح وارد کنید");
    }
}
if(preg_match('/^changeDayPlanDay(\d+)/',$data,$match) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser($data);
    delMessage();
    sendMessage("روز جدید را وارد کنید:", $cancelKey);
    exit;
}
if(preg_match('/^changeDayPlanDay(\d+)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) and $text != $buttonValues['cancel']) {
    setUser();
    $stmt = $connection->prepare("UPDATE `increase_day` SET `volume` = ? WHERE `id` = ?");
    $stmt->bind_param("ii", $text, $match[1]);
    $stmt->execute();
    $stmt->close();

    sendMessage("✅عملیات با موفقیت انجام شد",$removeKeyboard);
    
    $stmt = $connection->prepare("SELECT * FROM `increase_day`");
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    if($res->num_rows == 0){
       sendMessage( 'لیست پلن های زمانی خالی است ',json_encode([
                'inline_keyboard' => [
                    [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]],
                    [['text'=>$buttonValues['back_button'],'callback_data'=>"managePanel"]]
                ]
            ]));
        exit;
    }
    $keyboard = [];
    $keyboard[] = [['text'=>"حذف",'callback_data'=>"deltach"],['text'=>"قیمت",'callback_data'=>"deltach"],['text'=>"تعداد روز",'callback_data'=>"deltach"]];
    while($cat = $res->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price=number_format($cat['price']) . " تومان";
        $acount =$cat['acount'];

        $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteDayPlan" . $id],['text'=>$price,'callback_data'=>"changeDayPlanPrice" . $id],['text'=>$title,'callback_data'=>"changeDayPlanDay" . $id]];
    }
    $keyboard[] = [['text' => "افزودن پلن زمانی جدید", 'callback_data' =>"addNewDayPlan"]];
    $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]];
    $msg = ' 📍 برای دیدن جزییات پلن زمانی روی آن بزنید👇';
    
    sendMessage($msg,json_encode([
            'inline_keyboard' => $keyboard
        ]));

    
}
if($data == 'volumePlanSettings' and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `increase_plan`");
    $stmt->execute();
    $plans = $stmt->get_result();
    $stmt->close();
    
    if($plans->num_rows == 0){
       smartSendOrEdit($message_id, 'لیست پلن های حجمی خالی است ',json_encode([
                'inline_keyboard' => [
                    [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]],
                    [['text' => $buttonValues['back_button'],'callback_data'=>"backplan"]]
                    ]]));
        exit;
    }
    $keyboard = [];
    $keyboard[] = [['text'=>"حذف",'callback_data'=>"deltach"],['text'=>"قیمت",'callback_data'=>"deltach"],['text'=>"مقدار حجم",'callback_data'=>"deltach"]];
    while ($cat = $plans->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price=number_format($cat['price']) . " تومان";
        
        $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteVolumePlan" . $id],['text'=>$price,'callback_data'=>"changeVolumePlanPrice" . $id],['text'=>$title,'callback_data'=>"changeVolumePlanVolume" . $id]];
    }
    $keyboard[] = [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]];
    $keyboard[] = [['text' =>$buttonValues['back_button'], 'callback_data' => "backplan"]];
    $msg = ' 📍 برای دیدن جزییات پلن حجمی روی آن بزنید👇';
    
    $res = smartSendOrEdit($message_id, $msg,json_encode([
            'inline_keyboard' => $keyboard
        ]));
    exit;
}
if($data=='addNewVolumePlan' and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser($data);
    delMessage();
    sendMessage("حجم و قیمت آن را بصورت زیر وارد کنید :
10-30000

مقدار اول حجم (10) گیگابایت
مقدار دوم قیمت (30000) تومان
 ",$cancelKey);
 exit;
}
if($userInfo['step'] == "addNewVolumePlan" and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $input = explode('-',$text); 
    $volume = $input[0];
    $price = $input[1];
    $stmt = $connection->prepare("INSERT INTO `increase_plan` VALUES (NULL, ? ,?)");
    $stmt->bind_param("ii",$volume,$price);
    $stmt->execute();
    $stmt->close();
    
    sendMessage("پلن حجمی جدید با موفقیت اضافه شد",$removeKeyboard);
    sendMessage($mainValues['reached_main_menu'],getAdminKeys());
    setUser();
}
if(preg_match('/^deleteVolumePlan(\d+)/',$data,$match) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("DELETE FROM `increase_plan` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    alert("پلن موردنظر با موفقیت حذف شد");
    
    
    $stmt = $connection->prepare("SELECT * FROM `increase_plan`");
    $stmt->execute();
    $plans = $stmt->get_result();
    $stmt->close();
    
    if($plans->num_rows == 0){
       smartSendOrEdit($message_id, 'لیست پلن های حجمی خالی است ',json_encode([
                'inline_keyboard' => [
                    [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]],
                    [['text' => $buttonValues['back_button'],'callback_data'=>"managePanel"]]
                    ]]));
        exit;
    }
    $keyboard = [];
    $keyboard[] = [['text'=>"حذف",'callback_data'=>"deltach"],['text'=>"قیمت",'callback_data'=>"deltach"],['text'=>"مقدار حجم",'callback_data'=>"deltach"]];
    while ($cat = $plans->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price=number_format($cat['price']) . " تومان";
        
        $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteVolumePlan" . $id],['text'=>$price,'callback_data'=>"changeVolumePlanPrice" . $id],['text'=>$title,'callback_data'=>"changeVolumePlanVolume" . $id]];
    }
    $keyboard[] = [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]];
    $keyboard[] = [['text' =>$buttonValues['back_button'], 'callback_data' => "managePanel"]];
    $msg = ' 📍 برای دیدن جزییات پلن حجمی روی آن بزنید👇';
    
    $res = smartSendOrEdit($message_id, $msg,json_encode([
            'inline_keyboard' => $keyboard
        ]));
}
if(preg_match('/^changeVolumePlanPrice(\d+)/',$data,$match) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser($data);
    delMessage();
    sendMessage("قیمت جدید را وارد کنید:", $cancelKey);
    exit;
}
if(preg_match('/^changeVolumePlanPrice(\d+)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] and ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $pid=$match[1];
    if(is_numeric($text)){
        $stmt = $connection->prepare("UPDATE `increase_plan` SET `price` = ? WHERE `id` = ?");
        $stmt->bind_param("ii", $text, $pid);
        $stmt->execute();
        $stmt->close();
        sendMessage("عملیات با موفقیت انجام شد",$removeKeyboard);
        
        setUser();
        $stmt = $connection->prepare("SELECT * FROM `increase_plan`");
        $stmt->execute();
        $plans = $stmt->get_result();
        $stmt->close();
        
        if($plans->num_rows == 0){
           sendMessage( 'لیست پلن های حجمی خالی است ',json_encode([
                    'inline_keyboard' => [
                        [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]],
                        [['text' => $buttonValues['back_button'],'callback_data'=>"managePanel"]]
                        ]]));
            exit;
        }
        $keyboard = [];
        $keyboard[] = [['text'=>"حذف",'callback_data'=>"deltach"],['text'=>"قیمت",'callback_data'=>"deltach"],['text'=>"مقدار حجم",'callback_data'=>"deltach"]];
        while ($cat = $plans->fetch_assoc()){
            $id = $cat['id'];
            $title = $cat['volume'];
            $price=number_format($cat['price']) . " تومان";
            
            $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteVolumePlan" . $id],['text'=>$price,'callback_data'=>"changeVolumePlanPrice" . $id],['text'=>$title,'callback_data'=>"changeVolumePlanVolume" . $id]];
        }
        $keyboard[] = [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]];
        $keyboard[] = [['text' =>$buttonValues['back_button'], 'callback_data' => "managePanel"]];
        $msg = ' 📍 برای دیدن جزییات پلن حجمی روی آن بزنید👇';
        
        $res = sendMessage($msg,json_encode([
                'inline_keyboard' => $keyboard
            ]));
    }else{
        sendMessage("یک مقدار عددی و صحیح وارد کنید");
    }
}
if(preg_match('/^changeVolumePlanVolume(\d+)/',$data) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser($data);
    delMessage();
    sendMessage("حجم جدید را وارد کنید:", $cancelKey);
    exit;
}
if(preg_match('/^changeVolumePlanVolume(\d+)/',$userInfo['step'], $match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $pid=$match[1];
    $stmt = $connection->prepare("UPDATE `increase_plan` SET `volume` = ? WHERE `id` = ?");
    $stmt->bind_param("ii", $text, $pid);
    $stmt->execute();
    $stmt->close();
    sendMessage("✅عملیات با موفقیت انجام شد",$removeKeyboard);
    setUser();

    $stmt = $connection->prepare("SELECT * FROM `increase_plan`");
    $stmt->execute();
    $plans = $stmt->get_result();
    $stmt->close();
    
    if($plans->num_rows == 0){
       sendMessage( 'لیست پلن های حجمی خالی است ',json_encode([
                'inline_keyboard' => [
                    [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]],
                    [['text' => $buttonValues['back_button'],'callback_data'=>"managePanel"]]
                    ]]));
        exit;
    }
    $keyboard = [];
    $keyboard[] = [['text'=>"حذف",'callback_data'=>"deltach"],['text'=>"قیمت",'callback_data'=>"deltach"],['text'=>"مقدار حجم",'callback_data'=>"deltach"]];
    while ($cat = $plans->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price=number_format($cat['price']) . " تومان";
        
        $keyboard[] = [['text'=>"❌",'callback_data'=>"deleteVolumePlan" . $id],['text'=>$price,'callback_data'=>"changeVolumePlanPrice" . $id],['text'=>$title,'callback_data'=>"changeVolumePlanVolume" . $id]];
    }
    $keyboard[] = [['text' => "افزودن پلن حجمی جدید", 'callback_data' =>"addNewVolumePlan"]];
    $keyboard[] = [['text' =>$buttonValues['back_button'], 'callback_data' => "managePanel"]];
    $msg = ' 📍 برای دیدن جزییات پلن حجمی روی آن بزنید👇';
    
    $res = sendMessage( $msg,json_encode([
            'inline_keyboard' => $keyboard
        ]));
    
}
if(preg_match('/^supportCat(.*)/',$data,$match)){
    delMessage();
    sendMessage($mainValues['enter_ticket_title'], $cancelKey);
    setUser("newTicket_" . $match[1]);
}
if(preg_match('/^newTicket_(.*)/',$userInfo['step'],$match)  and $text!=$buttonValues['cancel']){
    setUser($text, 'temp');
	setUser("sendTicket_" . $match[1]);
    sendMessage($mainValues['enter_ticket_description']);
}
if(preg_match('/^sendTicket_(.*)/',$userInfo['step'],$match)  and $text!=$buttonValues['cancel']){
    if(isset($text) || isset($update->message->photo)){
        $ticketCat = $match[1];
        
        $ticketTitle = $userInfo['temp'];
        $time = time();
    
        $ticketTitle = str_replace(["/","'","#"],['\/',"\'","\#"],$ticketTitle);
        $stmt = $connection->prepare("INSERT INTO `chats` (`user_id`,`create_date`, `title`,`category`,`state`,`rate`) VALUES 
                            (?,?,?,?,'0','0')");
        $stmt->bind_param("iiss", $from_id, $time, $ticketTitle, $ticketCat);
        $stmt->execute();
        $inserId = $stmt->get_result();
        $chatRowId = $stmt->insert_id;
        $stmt->close();
        
        $keys = json_encode(['inline_keyboard'=>[
            [['text'=>"پاسخ",'callback_data'=>"reply_{$chatRowId}"]]
            ]]);
        if(isset($text)){
            $txt = "تیکت جدید:\n\nکاربر: <a href='tg://user?id=$from_id'>$first_name</a>\nنام کاربری: @$username\nآیدی عددی: $from_id\n\nموضوع تیکت: $ticketCat\n\nعنوان تیکت: " .$ticketTitle . "\nمتن تیکت: $text";
            $text = str_replace(["/","'","#"],['\/',"\'","\#"],$text);
            $stmt = $connection->prepare("INSERT INTO `chats_info` (`chat_id`,`sent_date`,`msg_type`,`text`) VALUES
                        (?,?,'USER',?)");
            $stmt->bind_param("iis", $chatRowId, $time, $text);
            sendToAdmins($txt, $keys, "html");
        }else{
            $txt = "تیکت جدید:\n\nکاربر: <a href='tg://user?id=$from_id'>$first_name</a>\nنام کاربری: @$username\nآیدی عددی: $from_id\n\nموضوع تیکت: $ticketCat\n\nعنوان تیکت: " .$ticketTitle . "\nمتن تیکت: $caption";
            $stmt = $connection->prepare("INSERT INTO `chats_info` (`chat_id`,`sent_date`,`msg_type`,`text`) VALUES
                        (?,?,'USER',?)");
            $text = json_encode(['file_id'=>$fileid, 'caption'=>$caption]);
            $stmt->bind_param("iis", $chatRowId, $time, $text);
            sendPhoto($fileid, $txt,$keys, "HTML", $admin);
        }
        $stmt->execute();
        $stmt->close();
        
        sendMessage("پیام شما با موفقیت ثبت شد",$removeKeyboard,"HTML");
        sendMessage("لطفا یکی از کلید های زیر را انتخاب کنید",getMainKeys());
            
        setUser(NULL,'temp');
    	setUser("none");
    }else{
        sendMessage("پیام مورد نظر پشتیبانی نمی شود");
    }
    
}
if($data== "usersOpenTickets" || $data == "userAllTickets"){
    if($data== "usersOpenTickets"){
        $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `state` != 2 AND `user_id` = ? ORDER BY `state` ASC, `create_date` DESC");
        $stmt->bind_param("i", $from_id);
        $stmt->execute();
        $ticketList = $stmt->get_result();
        $stmt->close();
        $type = 2;
    }elseif($data == "userAllTickets"){
        $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `user_id` = ? ORDER BY `state` ASC, `create_date` DESC");
        $stmt->bind_param("i", $from_id);
        $stmt->execute();
        $ticketList = $stmt->get_result();
        $stmt->close();
        $type = "all";
    }
	$allList = $ticketList->num_rows;
	$cont = 5;
	$current = 0;
	$keys = array();
	setUser("none");


	if($allList>0){
        while($row = $ticketList->fetch_assoc()){
		    $current++;
		    
            $rowId = $row['id'];
            $title = $row['title'];
            $category = $row['category'];
	        $state = $row['state'];

            $stmt = $connection->prepare("SELECT * FROM `chats_info` WHERE `chat_id` = ? ORDER BY `sent_date` DESC");
            $stmt->bind_param("i", $rowId);
            $stmt->execute();
            $ticketInfo = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            $lastmsg = $ticketInfo['text'];
            $sentType = $ticketInfo['msg_type']=="ADMIN"?"ادمین":"کاربر";
            if($state !=2){
                $keys = [
                        [['text'=>"بستن تیکت 🗳",'callback_data'=>"closeTicket_$rowId"],['text'=>"پاسخ به تیکت 📝",'callback_data'=>"replySupport_{$rowId}"]],
                        [['text'=>"آخرین پیام ها 📩",'callback_data'=>"latestMsg_$rowId"]]
                        ];
            }
            else{
                $keys = [
                    [['text'=>"آخرین پیام ها 📩",'callback_data'=>"latestMsg_$rowId"]]
                    ];
            }
                
            if(isset(json_decode($lastmsg,true)['file_id'])){
                $info = json_decode($lastmsg,true);
                $fileid = $info['file_id'];
                $caption = $info['caption'];
                $txt ="🔘 موضوع: $title
            		💭 دسته بندی:  {$category}
            		\n
            		$sentType : $caption";
                sendPhoto($fileid, $txt,json_encode(['inline_keyboard'=>$keys]), "HTML");
            }else{
                sendMessage(" 🔘 موضوع: $title
            		💭 دسته بندی:  {$category}
            		\n
            		$sentType : $lastmsg",json_encode(['inline_keyboard'=>$keys]),"HTML");
            }

			if($current>=$cont){
			    break;
			}
        }
        
		if($allList > $cont){
		    sendmessage("موارد بیشتر",json_encode(['inline_keyboard'=>[
                		        [['text'=>"دریافت",'callback_data'=>"moreTicket_{$type}_{$cont}"]]
                		        ]]),"HTML");
		}
	}else{
	    alert("تیکتی یافت نشد");
        exit();
	}
}
if(preg_match('/^closeTicket_(\d+)/',$data,$match) and  $from_id != $admin){
    $chatRowId = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `id` = ?");
    $stmt->bind_param("i", $chatRowId);
    $stmt->execute();
    $ticketInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $from_id = $ticketInfo['user_id'];
    $title = $ticketInfo['title'];
    $category = $ticketInfo['category'];
        

    $stmt = $connection->prepare("UPDATE `chats` SET `state` = 2 WHERE `id` = ?");
    $stmt->bind_param("i", $chatRowId);
    $stmt->execute();
    $stmt->close();
    
    editKeys();

    $ticketClosed = " $title : $category \n\n" . "این تیکت بسته شد\n به این تیکت رأی بدهید";;
    
    $keys = json_encode(['inline_keyboard'=>[
        [['text'=>"بسیار بد 😠",'callback_data'=>"rate_{$chatRowId}_1"]],
        [['text'=>"بد 🙁",'callback_data'=>"rate_{$chatRowId}_2"]],
        [['text'=>"خوب 😐",'callback_data'=>"rate_{$chatRowId}_3"]],
        [['text'=>"بسیار خوب 😃",'callback_data'=>"rate_{$chatRowId}_4"]],
        [['text'=>"عالی 🤩",'callback_data'=>"rate_{$chatRowId}_5"]]
        ]]);
    sendMessage($ticketClosed,$keys,'html');
    
    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"$from_id",'callback_data'=>"deltach"],
            ['text'=>"آیدی کاربر",'callback_data'=>'deltach']
        ],
        [
            ['text'=>$first_name??" ",'callback_data'=>"deltach"],
            ['text'=>"اسم کاربر",'callback_data'=>'deltach']
        ],
        [
            ['text'=>"$title",'callback_data'=>'deltach'],
            ['text'=>"عنوان",'callback_data'=>'deltach']
        ],
        [
            ['text'=>"$category",'callback_data'=>'deltach'],
            ['text'=>"دسته بندی",'callback_data'=>'deltach']
        ],
        ]]);
    sendToAdmins("☑️| تیکت توسط کاربر بسته شد", $keys, "HTML");

}
if(preg_match('/^replySupport_(.*)/',$data,$match)){
    delMessage();
    sendMessage("💠لطفا متن پیام خود را بصورت ساده و مختصر ارسال کنید!",$cancelKey);
	setUser("sendMsg_" . $match[1]);
}
if(preg_match('/^sendMsg_(.*)/',$userInfo['step'],$match)  and $text!=$buttonValues['cancel']){
    $ticketRowId = $match[1];

    $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `id` = ?");
    $stmt->bind_param("i", $ticketRowId);
    $stmt->execute();
    $ticketInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $ticketTitle = $ticketInfo['title'];
    $ticketCat = $ticketInfo['category'];



    $time = time();
    if(isset($text)){
        $txt = "پیام جدید:\n[$ticketTitle] <i>{$ticketCat}</i>\n\nکاربر: <a href='tg://user?id=$from_id'>$first_name</a>\nنام کاربری: $username\nآیدی عددی: $from_id\n" . "\nمتن پیام: $text";
    
        $text = str_replace(["/","'","#"],['\/',"\'","\#"],$text);
        $stmt = $connection->prepare("INSERT INTO `chats_info` (`chat_id`,`sent_date`,`msg_type`,`text`) VALUES
                    (?,?,'USER',?)");
        $stmt->bind_param("iis",$ticketRowId, $time, $text);
        sendToAdmins($txt, json_encode(['inline_keyboard'=>[
            [['text'=>"پاسخ", 'callback_data'=>"reply_{$ticketRowId}"]]
            ]]),"HTML");
    }else{
        $txt = "پیام جدید:\n[$ticketTitle] <i>{$ticketCat}</i>\n\nکاربر: <a href='tg://user?id=$from_id'>$first_name</a>\nنام کاربری: $username\nآیدی عددی: $from_id\n" . "\nمتن پیام: $caption";
        
        $stmt = $connection->prepare("INSERT INTO `chats_info` (`chat_id`,`sent_date`,`msg_type`,`text`) VALUES
                    (?,?,'USER',?)");
        $text = json_encode(['file_id'=>$fileid, 'caption'=>$caption]);
        $stmt->bind_param("iis", $ticketRowId, $time, $text);
        $keys = json_encode(['inline_keyboard'=>[
            [['text'=>"پاسخ",'callback_data'=>"reply_{$ticketRowId}"]]
            ]]);
        sendPhoto($fileid, $txt,$keys, "HTML", $admin);
    }
    $stmt->execute();
    $stmt->close();
                
    sendMessage("پیام شما با موفقیت ثبت شد",getMainKeys(),"HTML");
	setUser("none");
}
if(preg_match("/^rate_+([0-9])+_+([0-9])/",$data,$match)){
    $rowChatId = $match[1];
    $rate = $match[2];
    
    $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `id` = ?");
    $stmt->bind_param("i",$rowChatId);
    $stmt->execute();
    $ticketInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $title = $ticketInfo['title'];
    $category = $ticketInfo['category'];
    
    
    $stmt = $connection->prepare("UPDATE `chats` SET `rate` = $rate WHERE `id` = ?");
    $stmt->bind_param("i", $rowChatId);
    $stmt->execute();
    $stmt->close();
    smartSendOrEdit($message_id,"✅");
    
    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"رای تیکت",'callback_data'=>"deltach"]
            ],
        ]]);

    sendToAdmins("
📨|رأی به تیکت 

👤 آیدی عددی: $from_id
❕نام کاربر: $first_name
❗️نام کاربری: $username
〽️ عنوان: $title
⚜️ دسته بندی: $category
❤️ رای: $rate
 ⁮⁮
    ", $keys, "HTML");
}
if($data=="ticketsList" and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $ticketSection = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"تیکت های باز",'callback_data'=>"openTickets"],
            ['text'=>"تیکت های جدید",'callback_data'=>"newTickets"]
            ],
        [
            ['text'=>"همه ی تیکت ها",'callback_data'=>"allTickets"],
            ['text'=>"دسته بندی تیکت ها",'callback_data'=>"ticketsCategory"]
            ],
        [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]]
        ]]);
    smartSendOrEdit($message_id, "به بخش تیکت ها خوش اومدید، 
    
🚪 /start
    ",$ticketSection);
}
if($data=='ticketsCategory' and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'TICKETS_CATEGORY'");
    $stmt->execute();
    $ticketCategory = $stmt->get_result();
    $stmt->close();
    $keys = array();
    $keys[] = [['text'=>"حذف",'callback_data'=>"deltach"],['text'=>"دسته بندی",'callback_data'=>"deltach"]];
    
    if($ticketCategory->num_rows>0){
        while($row = $ticketCategory->fetch_assoc()){
            $rowId = $row['id'];
            $ticketName = $row['value'];
            $keys[] = [['text'=>"❌",'callback_data'=>"delTicketCat_$rowId"],['text'=>$ticketName,'callback_data'=>"deltach"]];
        }
    }else{
        $keys[] = [['text'=>"دسته بندی یافت نشد",'callback_data'=>"deltach"]];
    }
    $keys[] = [['text'=>"افزودن دسته بندی",'callback_data'=>"addTicketCategory"]];
    $keys[] = [['text'=>$buttonValues['back_button'],'callback_data'=>"ticketsList"]];
    
    $keys =  json_encode(['inline_keyboard'=>$keys]);
    smartSendOrEdit($message_id,"دسته بندی تیکت ها",$keys);
}
if($data=="addTicketCategory" and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser('addTicketCategory');
    smartSendOrEdit($message_id,"لطفا اسم دسته بندی را وارد کنید");
}
if ($userInfo['step']=="addTicketCategory" and ($from_id == $admin || $userInfo['isAdmin'] == true)){
	$stmt = $connection->prepare("INSERT INTO `setting` (`type`, `value`) VALUES ('TICKETS_CATEGORY', ?)");	
	$stmt->bind_param("s", $text);
	$stmt->execute();
	$stmt->close();
    setUser();
    sendMessage($mainValues['saved_successfuly']);
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'TICKETS_CATEGORY'");
    $stmt->execute();
    $ticketCategory = $stmt->get_result();
    $stmt->close();
    
    $keys = array();
    $keys[] = [['text'=>"حذف",'callback_data'=>"deltach"],['text'=>"دسته بندی",'callback_data'=>"deltach"]];
    
    if($ticketCategory->num_rows>0){
        while ($row = $ticketCategory->fetch_assoc()){
            
            $rowId = $row['id'];
            $ticketName = $row['value'];
            $keys[] = [['text'=>"❌",'callback_data'=>"delTicketCat_$rowId"],['text'=>$ticketName,'callback_data'=>"deltach"]];
        }
    }else{
        $keys[] = [['text'=>"دسته بندی یافت نشد",'callback_data'=>"deltach"]];
    }
    $keys[] = [['text'=>"افزودن دسته بندی",'callback_data'=>"addTicketCategory"]];
    $keys[] = [['text'=>$buttonValues['back_button'],'callback_data'=>"ticketsList"]];
    
    $keys =  json_encode(['inline_keyboard'=>$keys]);
    sendMessage("دسته بندی تیکت ها",$keys);
}
if(preg_match("/^delTicketCat_(\d+)/",$data,$match) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("DELETE FROM `setting` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    
    alert("با موفقیت حذف شد");
        

    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'TICKETS_CATEGORY'");
    $stmt->execute();
    $ticketCategory = $stmt->get_result();
    $stmt->close();
    
    $keys = array();
    $keys[] = [['text'=>"حذف",'callback_data'=>"deltach"],['text'=>"دسته بندی",'callback_data'=>"deltach"]];
    
    if($ticketCategory->num_rows>0){
        while ($row = $ticketCategory->fetch_assoc()){
            
            $rowId = $row['id'];
            $ticketName = $row['value'];
            $keys[] = [['text'=>"❌",'callback_data'=>"delTicketCat_$rowId"],['text'=>$ticketName,'callback_data'=>"deltach"]];
        }
    }else{
        $keys[] = [['text'=>"دسته بندی یافت نشد",'callback_data'=>"deltach"]];
    }
    $keys[] = [['text'=>"افزودن دسته بندی",'callback_data'=>"addTicketCategory"]];
    $keys[] = [['text'=>$buttonValues['back_button'],'callback_data'=>"ticketsList"]];
    
    $keys =  json_encode(['inline_keyboard'=>$keys]);
    smartSendOrEdit($message_id, "دسته بندی تیکت ها",$keys);
}
if(($data=="openTickets" or $data=="newTickets" or $data == "allTickets")  and  $from_id ==$admin){
    if($data=="openTickets"){
        $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `state` != 2 ORDER BY `state` ASC, `create_date` DESC");
        $type = 2;
    }elseif($data=="newTickets"){
        $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `state` = 0 ORDER BY `create_date` DESC");
        $type = 0;
    }elseif($data=="allTickets"){
        $stmt = $connection->prepare("SELECT * FROM `chats` ORDER BY `state` ASC, `create_date` DESC");
        $type = "all";
    }
    $stmt->execute();
    $ticketList = $stmt->get_result();
    $stmt->close();
	$allList =$ticketList->num_rows;
	$cont = 5;
	$current = 0;
	$keys = array();
	if($allList>0){
        while ($row = $ticketList->fetch_assoc()){
		    $current++;
		    
            $rowId = $row['id'];
            $admin = $row['user_id'];
            $title = $row['title'];
            $category = $row['category'];
	        $state = $row['state'];
	        $username = bot('getChat',['chat_id'=>$admin])->result->first_name ?? " ";

            $stmt = $connection->prepare("SELECT * FROM `chats_info` WHERE `chat_id` = ? ORDER BY `sent_date` DESC");
            $stmt->bind_param("i",$rowId);
            $stmt->execute();
            $ticketInfo = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $lastmsg = $ticketInfo['text'];
            $sentType = $ticketInfo['msg_type']=="USER"?"کاربر":"ادمین";
            
            if($state !=2){
                $keys = [
                        [['text'=>"بستن تیکت",'callback_data'=>"closeTicket_$rowId"],['text'=>"پاسخ",'callback_data'=>"reply_{$rowId}"]],
                        [['text'=>"آخرین پیام ها",'callback_data'=>"latestMsg_$rowId"]]
                        ];
            }
            else{
                $keys = [[['text'=>"آخرین پیام ها",'callback_data'=>"latestMsg_$rowId"]]];
                $rate = "\nرأی: ". $row['rate'];
            }
            
            sendMessage("آیدی کاربر: $admin\nنام کاربر: $username\nدسته بندی: $category $rate\n\nموضوع: $title\nآخرین پیام:\n[$sentType] $lastmsg",
                json_encode(['inline_keyboard'=>$keys]),"html");

			if($current>=$cont){
			    break;
			}
        }
        
		if($allList > $cont){
		    $keys = json_encode(['inline_keyboard'=>[
		        [['text'=>"دریافت",'callback_data'=>"moreTicket_{$type}_{$cont}"]]
		        ]]);
            sendMessage("موارد بیشتر",$keys,"html");
		}
	}else{
        alert("تیکتی یافت نشد");
	}
}
if(preg_match('/^moreTicket_(.+)_(.+)/',$data, $match) and  ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id,$mainValues['please_wait_message']);
    $type = $match[1];
    $offset = $match[2];
    if($type=="2") $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `state` != 2 ORDER BY `state` ASC, `create_date` DESC");
    elseif($type=="0") $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `state` = 0 ORDER BY `create_date` DESC");
    elseif($type=="all") $stmt = $connection->prepare("SELECT * FROM `chats` ORDER BY `state` ASC, `create_date` DESC");
    
    $stmt->execute();
    $ticketList = $stmt->get_result();
    $stmt->close();

	$allList =$ticketList->num_rows;
	$cont = 5 + $offset;
	$current = 0;
	$keys = array();
	$rowCont = 0;
	if($allList>0){
        while ($row = $ticketList->fetch_assoc()){
            $rowCont++;
            if($rowCont>$offset){
    		    $current++;
    		    
                $rowId = $row['id'];
                $admin = $row['user_id'];
                $title = $row['title'];
                $category = $row['category'];
    	        $state = $row['state'];
    	        $username = bot('getChat',['chat_id'=>$admin])->result->first_name ?? " ";
    
                $stmt = $connection->prepare("SELECT * FROM `chats_info` WHERE `chat_id` = ? ORDER BY `sent_date` DESC");
                $stmt->bind_param("i",$rowId);
                $stmt->execute();
                $ticketInfo = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $lastmsg = $ticketInfo['text'];
                $sentType = $ticketInfo['msg_type']=="USER"?"کاربر":"ادمین";
                
                if($state !=2){
                    $keys = [
                            [['text'=>"بستن تیکت",'callback_data'=>"closeTicket_$rowId"],['text'=>"پاسخ",'callback_data'=>"reply_{$rowId}"]],
                            [['text'=>"آخرین پیام ها",'callback_data'=>"latestMsg_$rowId"]]
                            ];
                }
                else{
                    $keys = [[['text'=>"آخرین پیام ها",'callback_data'=>"latestMsg_$rowId"]]];
                    $rate = "\nرأی: ". $row['rate'];
                }
                
                sendMessage("آیدی کاربر: $admin\nنام کاربر: $username\nدسته بندی: $category $rate\n\nموضوع: $title\nآخرین پیام:\n[$sentType] $lastmsg",
                    json_encode(['inline_keyboard'=>$keys]),"html");


    			if($current>=$cont){
    			    break;
    			}
            }
        }
        
		if($allList > $cont){
		    $keys = json_encode(['inline_keyboard'=>[
		        [['text'=>"دریافت",'callback_data'=>"moreTicket_{$type}_{$cont}"]]
		        ]]);
            sendMessage("موارد بیشتر",$keys);
		}
	}else{
        alert("تیکتی یافت نشد");
	}
}
if(preg_match('/^closeTicket_(\d+)/',$data,$match) and  ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $chatRowId = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `id` = ?");
    $stmt->bind_param("i", $chatRowId);
    $stmt->execute();
    $ticketInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $userId = $ticketInfo['user_id'];
    $title = $ticketInfo['title'];
    $category = $ticketInfo['category'];
        

    $stmt = $connection->prepare("UPDATE `chats` SET `state` = 2 WHERE `id` = ?");
    $stmt->bind_param("i", $chatRowId);
    $stmt->execute();
    $stmt->close();
    
    $ticketClosed = "[$title] <i>$category</i> \n\n" . "این تیکت بسته شد\n به این تیکت رأی بدهید";;
    
    $keys = json_encode(['inline_keyboard'=>[
        [['text'=>"بسیار بد 😠",'callback_data'=>"rate_{$chatRowId}_1"]],
        [['text'=>"بد 🙁",'callback_data'=>"rate_{$chatRowId}_2"]],
        [['text'=>"خوب 😐",'callback_data'=>"rate_{$chatRowId}_3"]],
        [['text'=>"بسیار خوب 😃",'callback_data'=>"rate_{$chatRowId}_4"]],
        [['text'=>"عالی 🤩",'callback_data'=>"rate_{$chatRowId}_5"]]
        ]]);
    sendMessage($ticketClosed,$keys,'html', $userId);
    editKeys(json_encode(['inline_keyboard'=>[
        [['text'=>"تیکت بسته شد",'callback_data'=>"deltach"]]
        ]]));

}
if(preg_match('/^latestMsg_(.*)/',$data,$match)){
    $stmt = $connection->prepare("SELECT * FROM `chats_info` WHERE `chat_id` = ? ORDER BY `sent_date` DESC LIMIT 10");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $chatList = $stmt->get_result();
    $stmt->close();
    $output = "";
    while($row = $chatList->fetch_assoc()){
        $rowId = $row['id'];
        $type = $row['msg_type'] == "USER" ?"کاربر":"ادمین";
        $text = $row['text'];
        if(isset(json_decode($text,true)['file_id'])) $text = "تصویر /dlPic" . $rowId; 

        $output .= "<i>[$type]</i>\n$text\n\n";
    }
    sendMessage($output, null, "html");
}
if(preg_match('/^\/dlPic(\d+)/',$text,$match)){
     $stmt = $connection->prepare("SELECT * FROM `chats_info` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $chatList = $stmt->get_result();
    $stmt->close();
    $output = "";
    while($row = $chatList->fetch_assoc()){
        $text = json_decode($row['text'],true);
        $fileid = $text['file_id'];
        $caption = $text['caption'];
        $chatInfoId = $row['chat_id'];
        $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `id` = ?");
        $stmt->bind_param("i", $chatInfoId);
        $stmt->execute();
        $info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        $userid = $info['user_id'];
        
        if($userid == $from_id || $from_id == $admin || $userInfo['isAdmin'] == true) sendPhoto($fileid, $caption);
    }
}
if($data == "banUser" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("😡 | کی باز شلوغی کرده آیدی عددی شو بفرس تا برم ...... آرهههه:", $cancelKey);
    setUser($data);
}
if($data=="unbanUser" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("آیدی عددیشو بفرست تا آزادش کنم", $cancelKey);
    setUser($data);
}
if($userInfo['step'] == "banUser" && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $usersList = $stmt->get_result();
        $stmt->close();
        
        if($usersList->num_rows >0){
            $userState = $usersList->fetch_assoc();
            if($userState['step'] != "banned"){
                $stmt = $connection->prepare("UPDATE `users` SET `step` = 'banned' WHERE `userid` = ?");
                $stmt->bind_param("i", $text);
                $stmt->execute();
                $stmt->close();
                
                sendMessage("❌ | خب خب برید کنار که مسدودش کردم 😎😂",$removeKeyboard);
            }else{
                sendMessage("☑️ | این کاربر که از قبل مسدود بود چیکارش داری بدبخت و 😂🤣",$removeKeyboard);
            }
        }else sendMessage("کاربری با این آیدی یافت نشد");
        setUser();
        sendMessage($mainValues['reached_main_menu'],getAdminKeys());
    }else{
        sendMessage($mainValues['send_only_number']);
    }
}
if($data=="mainMenuButtons" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id,"مدیریت دکمه های صفحه اصلی",getMainMenuButtonsKeys());
}

if($data=="renameButtons" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id,"✏️ تغییر اسم دکمه‌ها",getRenameButtonsKeys(0));
}
if(preg_match('/^renameButtonsPage(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id,"✏️ تغییر اسم دکمه‌ها",getRenameButtonsKeys($match[1]));
}
if(preg_match('/^renameBtnKey_(.+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    $textKeys=['start_message','admin_welcome','bot_is_updating','card_to_card_text','payment_photo_prompt','payment_sms_prompt','buy_sub_select_location','buy_sub_select_category','buy_sub_select_plan','increase_wallet_prompt'];
    if($match[1]==='card_to_card_text'){
        sendMessage("📝 متن جدید کارت‌به‌کارت را ارسال کنید.\n\nبرای نمایش درست مشخصات پرداخت باید این سه عبارت را در متن قرار دهید:\n💳 ACCOUNT-NUMBER (شماره کارت)\n👤 HOLDER-NAME (نام صاحب حساب)\n🔖 TRACKING-CODE (کد پیگیری)\n\nبرای مثال: 🔖 کد پیگیری: TRACKING-CODE\n✨ ایموجی‌های پرمیوم تلگرام هم پشتیبانی می‌شوند.",$cancelKey);
    }elseif(in_array($match[1],['delta_app_services','delta_sub_services'],true)){
        $target=$match[1]==='delta_app_services'?'سرویس‌های برنامه دلتا':'سرویس‌های اشتراک';
        sendMessage("✏️ نام جدید دکمهٔ «".$target."» در بخش «سرویس‌های من» را بفرستید. می‌توانید یک ایموجی پرمیوم هم اضافه کنید.",$cancelKey);
    }elseif(in_array($match[1],$textKeys,true)){
        sendMessage("متن جدید را ارسال کنید.\n\n✨ متن می‌تواند یک یا چند ایموجی پرمیوم تلگرام داشته باشد و همان ایموجی‌ها هنگام نمایش متن حفظ می‌شوند.",$cancelKey);
    }else{
        sendMessage("اسم جدید را ارسال کنید.\n\n✅ می‌توانید یک ایموجی پرمیوم تلگرام هم داخل پیام بگذارید؛ ایموجی به‌صورت آیکن واقعی روی دکمه ذخیره می‌شود.\nبرای حذف آیکن قبلی، نام را بدون ایموجی پرمیوم ارسال کنید.",$cancelKey);
    }
    setUser("renameBtnKey_" . $match[1]);
}
if(preg_match('/^renameBtnKey_(.+)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(!isset($update->message->text)){
        sendMessage("لطفا فقط متن ارسال کنید");
        exit();
    }
    $key=$match[1];
    $valueToSave=(string)$text;
    $premiumIconId='';
    $premiumEntities=[];
    $textKeyMap=[
        'admin_welcome'=>'MAINVALUE_admin_welcome',
        'start_message'=>'MAINVALUE_start_message',
        'bot_is_updating'=>'MAINVALUE_bot_is_updating',
        'card_to_card_text'=>'MAINVALUE_card_to_card_text',
        'payment_photo_prompt'=>'MAINVALUE_payment_photo_prompt',
        'payment_sms_prompt'=>'MAINVALUE_payment_sms_prompt',
        'buy_sub_select_location'=>'MAINVALUE_buy_sub_select_location',
        'buy_sub_select_category'=>'MAINVALUE_buy_sub_select_category',
        'buy_sub_select_plan'=>'MAINVALUE_buy_sub_select_plan',
        'increase_wallet_prompt'=>'MAINVALUE_increase_wallet_prompt',
    ];
    $isTextKey=isset($textKeyMap[$key]);
    if($isTextKey){
        $type=$textKeyMap[$key];
        $premiumEntities=deltaExtractPremiumTextEntities($update->message->entities??[]);
    }else{
        $type='BUTTON_LABEL_'.$key;
        $premium=deltaExtractPremiumButtonEmoji($valueToSave,$update->message->entities??[]);
        $valueToSave=trim((string)($premium['text']??$valueToSave));
        $premiumIconId=trim((string)($premium['custom_emoji_id']??''));
        if($valueToSave===''){
            sendMessage("نام دکمه نمی‌تواند خالی باشد؛ کنار ایموجی پرمیوم یک نام هم بنویسید.");
            exit();
        }
        upsertSettingValue('BUTTON_ICON_'.$key,$premiumIconId);
    }
    if(trim($valueToSave)===''){
        sendMessage("متن نمی‌تواند خالی باشد.");
        exit();
    }
    if($key==='card_to_card_text' &&
        (strpos($valueToSave,'ACCOUNT-NUMBER')===false ||
         strpos($valueToSave,'HOLDER-NAME')===false ||
         strpos($valueToSave,'TRACKING-CODE')===false)){
        sendMessage("❌ متن کارت به کارت باید هر سه جایگزین ACCOUNT-NUMBER و HOLDER-NAME و TRACKING-CODE را داشته باشد. لطفاً متن را اصلاح کنید و دوباره ارسال کنید.");
        exit();
    }
    if($isTextKey){
        // Only overwrite the emoji metadata after the full text passes validation.
        upsertSettingValue('MAINTEXT_ENTITIES_'.$key,json_encode($premiumEntities,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }
    upsertSettingValue($type,$valueToSave);
    setUser();
    $savedMsg="✅ ذخیره شد";
    if($isTextKey && !empty($premiumEntities)) $savedMsg.="\n✨ ایموجی‌های پرمیوم متن هم ثبت شدند.";
    elseif($premiumIconId!=='') $savedMsg.="\n✨ ایموجی پرمیوم دکمه هم ثبت شد.";
    sendMessage($savedMsg,$removeKeyboard);
    sendMessage("مدیریت دکمه های صفحه اصلی",getMainMenuButtonsKeys());
}
if($data==="arrangeButtons" && ($from_id==$admin||!empty($userInfo['isAdmin']))){
    smartSendOrEdit($message_id,"↕️ چینش دکمه‌ها",getArrangeButtonsMenuKeys());
    exit;
}
if($data=="arrangeCustomButtons" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id,"↕️ ترتیب را از «چینش دلخواه» تنظیم کنید.",getArrangeButtonsMenuKeys());
    exit;
}


if($data==="arrangeMainOrderText" && ($from_id==$admin||!empty($userInfo['isAdmin']))){
    $choices=deltaMainMenuCurrentChoices();
    if(!$choices){
        deltaMainMenuClearDraft();
        smartSendOrEdit($message_id,"❌ دکمه‌ای برای چینش پیدا نشد.",getArrangeButtonsMenuKeys());
        exit;
    }
    $mid=deltaMainMenuEditDraft((int)$message_id,deltaMainMenuDraftText($choices),deltaMainMenuDraftKeys());
    deltaMainMenuSaveDraft($choices,$mid);
    exit;
}

if($data=="cycleMainCols" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $saved=json_decode((string)getSettingValue('MAIN_MENU_ORDER_V2',''),true);
    if(!empty($saved['rows']) && is_array($saved['order']??null)){
        upsertSettingValue('MAIN_MENU_ORDER_V2',json_encode($saved['order'],JSON_UNESCAPED_UNICODE));
        smartSendOrEdit($message_id,"✅ ترتیب دکمه‌ها حفظ شد و ستون‌بندی خودکار فعال شد.",getArrangeButtonsMenuKeys());
        exit;
    }
    $cols = (int)getSettingValue("MAIN_MENU_COLUMNS","2");
    $cols++;
    if($cols > 3) $cols = 1;
    upsertSettingValue("MAIN_MENU_COLUMNS",(string)$cols);
    smartSendOrEdit($message_id,"↕️ چینش دکمه‌ها",getArrangeButtonsMenuKeys());
}
// Old inline buttons may remain in chat history; they no longer change settings.
if(in_array($data,['toggleSwapBuy','toggleSwapServices'],true)&&($from_id==$admin||!empty($userInfo['isAdmin']))){
    smartSendOrEdit($message_id,"↕️ ترتیب را از «چینش دلخواه» تنظیم کنید.",getArrangeButtonsMenuKeys());
    exit;
}
if(preg_match('/^moveMainBtn_(up|down)_(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id,"↕️ ترتیب را از «چینش دلخواه» تنظیم کنید.",getArrangeButtonsMenuKeys());
    exit;
}

if(preg_match('/^delMainButton(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $customButtonId=(int)$match[1];
    $stmt = $connection->prepare("DELETE FROM `setting` WHERE `id` = ? AND LEFT(`type`,12)='MAIN_BUTTONS' AND CHAR_LENGTH(`type`)>12 AND `type`<>'MAIN_BUTTONS_ORDER'");
    $stmt->bind_param("i", $customButtonId);
    $stmt->execute();
    $deleted=$stmt->affected_rows;
    $stmt->close();
    if(!$deleted){alert('این دکمه وجود ندارد.',true);exit;}

    // Premium icon for custom buttons is stored separately by row id.
    $iconType='MAIN_BUTTON_ICON_'.$customButtonId;
    $stmt=$connection->prepare("DELETE FROM `setting` WHERE `type`=?");
    if($stmt){
        $stmt->bind_param('s',$iconType);
        $stmt->execute();
        $stmt->close();
    }
    
    alert("با موفقیت حذف شد");
    smartSendOrEdit($message_id,"مدیریت دکمه های صفحه اصلی",getMainMenuButtonsKeys());
}
if($data == "addNewMainButton" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("لطفا اسم دکمه را وارد کنید\n\n✨ می‌توانید یک ایموجی پرمیوم تلگرام هم همراه اسم بفرستید؛ ایموجی به‌صورت آیکن واقعی روی دکمه ذخیره می‌شود.",$cancelKey);
    setUser('', 'temp');
    setUser('addNewMainButton');
}
if($userInfo['step'] == "addNewMainButton" && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(!isset($update->message->text)){
        sendMessage("لطفا فقط متن بفرستید");
        exit();
    }

    $premium=deltaExtractPremiumButtonEmoji((string)$text,$update->message->entities??[]);
    $buttonTitle=trim((string)($premium['text']??$text));
    $premiumIconId=trim((string)($premium['custom_emoji_id']??''));
    if($buttonTitle===''){
        sendMessage("نام دکمه نمی‌تواند خالی باشد؛ کنار ایموجی پرمیوم یک نام هم بنویسید.");
        exit();
    }

    setUser(json_encode([
        'title'=>$buttonTitle,
        'icon_custom_emoji_id'=>$premiumIconId,
    ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'temp');
    setUser('setMainButtonAnswer');
    sendMessage("لطفا پاسخ دکمه را وارد کنید\n\n✅ متن بلند هم بدون مشکل ذخیره می‌شود و دیگر با فرمان‌های مدیریت مثل «لیست ربات‌ها» اشتباه گرفته نمی‌شود.",$cancelKey);
    exit();
}
if(($userInfo['step'] ?? '') === 'setMainButtonAnswer' && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(!isset($update->message->text)){
        sendMessage("لطفا فقط متن بفرستید");
        exit();
    }

    $pending=json_decode((string)($userInfo['temp']??''),true);
    if(!is_array($pending) || trim((string)($pending['title']??''))===''){
        setUser();
        setUser('', 'temp');
        sendMessage("❌ اطلاعات دکمه ناقص بود. لطفا افزودن دکمه را دوباره انجام دهید.",$removeKeyboard);
        exit();
    }

    $buttonTitle=trim((string)$pending['title']);
    $premiumIconId=trim((string)($pending['icon_custom_emoji_id']??''));
    $btnType='MAIN_BUTTONS'.$buttonTitle;
    if(!deltaMainMenuIsCustomSetting($btnType)){
        setUser();setUser('','temp');
        sendMessage("❌ این نام برای تنظیمات داخلی رزرو شده است.",getMainMenuButtonsKeys());
        exit;
    }
    $answer=(string)$text;

    $stmt=$connection->prepare("INSERT INTO `setting` (`type`, `value`) VALUES (?, ?)");
    $stmt->bind_param('ss',$btnType,$answer);
    $ok=$stmt->execute();
    $newButtonId=(int)$stmt->insert_id;
    $stmt->close();

    if(!$ok || $newButtonId<=0){
        sendMessage("❌ دکمه ذخیره نشد. دوباره تلاش کنید.");
        exit();
    }

    if($premiumIconId!==''){
        upsertSettingValue('MAIN_BUTTON_ICON_'.$newButtonId,$premiumIconId);
    }

    setUser();
    setUser('', 'temp');
    $saved="✅ دکمه جدید با موفقیت اضافه شد";
    if($premiumIconId!=='') $saved.="\n✨ ایموجی پرمیوم دکمه هم ثبت شد.";
    sendMessage($saved,$removeKeyboard);
    sendMessage("مدیریت دکمه های صفحه اصلی",getMainMenuButtonsKeys());
    exit();
}
if($userInfo['step'] == "unbanUser" && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $usersList = $stmt->get_result();
        $stmt->close();

        if($usersList->num_rows >0){
            $userState = $usersList->fetch_assoc();
            if($userState['step'] == "banned"){
                $stmt = $connection->prepare("UPDATE `users` SET `step` = 'none' WHERE `userid` = ?");
                $stmt->bind_param("i", $text);
                $stmt->execute();
                $stmt->close();

                sendMessage("✅ | آزاد شدم خوشحالم ننه ، ایشالا آزادی همه 😂",$removeKeyboard);
            }else{
                sendMessage("☑️ | این کاربری که فرستادی از قبل آزاد بود 🙁",$removeKeyboard);
            }
        }else sendMessage("کاربری با این آیدی یافت نشد");
        setUser();
        sendMessage($mainValues['reached_main_menu'],getAdminKeys());
    }else{
        sendMessage($mainValues['send_only_number']);
    }
}
if(preg_match("/^reply_(.*)/",$data,$match) and  ($from_id == $admin || $userInfo['isAdmin'] == true)){
    setUser("answer_" . $match[1]);
    sendMessage("لطفا پیام خود را ارسال کنید",$cancelKey);
}
if(preg_match('/^answer_(.*)/',$userInfo['step'],$match) and  $from_id ==$admin  and $text!=$buttonValues['cancel']){
    $chatRowId = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `chats` WHERE `id` = ?");
    $stmt->bind_param("i", $chatRowId);
    $stmt->execute();
    $ticketInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $userId = $ticketInfo['user_id'];
    $ticketTitle = $ticketInfo['title'];
    $ticketCat = $ticketInfo['category'];
    
    $time = time();

    
    if(isset($text)){
        $ticketTitle = str_replace(["/","'","#"],['\/',"\'","\#"],$ticketTitle);
        $text = str_replace(["/","'","#"],['\/',"\'","\#"],$text);
        $stmt = $connection->prepare("INSERT INTO `chats_info` (`chat_id`,`sent_date`,`msg_type`,`text`) VALUES
                    (?,?,'ADMIN',?)");
        $stmt->bind_param("iis", $chatRowId, $time, $text);
        
        sendMessage("\[$ticketTitle] _{$ticketCat}_\n\n" . $text,json_encode(['inline_keyboard'=>[
            [
                ['text'=>'پاسخ به تیکت 📝','callback_data'=>"replySupport_$chatRowId"],
                ['text'=>"بستن تیکت 🗳",'callback_data'=>"closeTicket_$chatRowId"]
                ]
            ]]),"Markdown", $userId);        
    }else{
        $text = json_encode(['file_id'=>$fileid, 'caption'=>$caption]);
        $stmt = $connection->prepare("INSERT INTO `chats_info` (`chat_id`,`sent_date`,`msg_type`,`text`) VALUES
                    (?,?,'ADMIN',?)");
        $stmt->bind_param("iis", $chatRowId, $time, $text);
        
        $keyboard = json_encode(['inline_keyboard'=>[
            [
                ['text'=>'پاسخ به تیکت 📝','callback_data'=>"replySupport_$chatRowId"],
                ['text'=>"بستن تیکت 🗳",'callback_data'=>"closeTicket_$chatRowId"]
                ]
            ]]);
            
        sendPhoto($fileid, "\[$ticketTitle] _{$ticketCat}_\n\n" . $caption,$keyboard, "Markdown", $userId);
    }
    $stmt->execute();
    $stmt->close();
    
    $stmt = $connection->prepare("UPDATE `chats` SET `state` = 1 WHERE `id` = ?");
    $stmt->bind_param("i", $chatRowId);
    $stmt->execute();
    $stmt->close();
    
    setUser();
    sendMessage("پیام شما با موفقیت ارسال شد ✅",$removeKeyboard);
}
if(preg_match('/freeTrial(\d+)_(?<buyType>\w+)(?:_(?<count>\d+))?/',$data,$match)) {
    $testLimit = getSettingValue("USER_TEST_LIMIT_" . $from_id, null);
    $testLimit = ($testLimit === null) ? null : (int)$testLimit;
    if($testLimit !== null && $testLimit === 0 && $from_id != $admin && $userInfo['isAdmin'] != true){
        alert("⛔️ اکانت تست برای شما غیرفعال است.");
        exit;
    }

    $id = (int)$match[1];
    $accountCount = (!empty($match['count']) && (int)$match['count'] > 0) ? (int)$match['count'] : 1;

    if($userInfo['freetrial'] == 'used' and !($from_id == $admin) && json_decode($userInfo['discount_percent'],true)['normal'] != "100"){
        alert('⚠️شما قبلا هدیه رایگان خود را دریافت کردید');
        exit;
    }

    delMessage();
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $days = $file_detail['days'];
    if(isset($testLimit) && $testLimit !== null && $testLimit > 0 && $from_id != $admin && $userInfo['isAdmin'] != true){
        if($days > $testLimit) $days = $testLimit;
    }
    $date = time();
    $expire_microdate = floor(microtime(true) * 1000) + (864000 * $days * 100);
    $expire_date = $date + (86400 * $days);
    $volume = $file_detail['volume'];
    $protocol = $file_detail['protocol'];
    $price = $file_detail['price'];
    $server_id = $file_detail['server_id'];
    $acount = $file_detail['acount'];
    $inbound_id = $file_detail['inbound_id'];
    $limitip = $file_detail['limitip'];
    $netType = $file_detail['type'];
    $rahgozar = $file_detail['rahgozar'];
    $customPath = $file_detail['custom_path'];
    $customPort = $file_detail['custom_port'];
    $customSni = $file_detail['custom_sni'];

    $agentBought = false;
    if($match['buyType'] == "one" || $match['buyType'] == "much"){
        $agentBought = true;
        $discounts = json_decode($userInfo['discount_percent'],true);
        if($botState['agencyPlanDiscount']=="on") $discount = $discounts['plans'][$id]?? $discounts['normal'];
        else $discount = $discounts['servers'][$server_id]?? $discounts['normal'];
        $price -= floor($price * $discount / 100);
        $price = applyUserPercentDiscount($from_id, $price);
    }

    if($inbound_id != 0 && $acount < $accountCount){
        alert($mainValues['out_of_connection_capacity']);
        exit;
    }
    if($inbound_id == 0) {
        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if($server_info['ucount'] < $accountCount){
            alert($mainValues['out_of_server_capacity']);
            exit;
        }
    }

    $savedinfo = file_get_contents('settings/temp.txt');
    $savedinfo = explode('-', $savedinfo);
    $port = (int)$savedinfo[0];
    $last_num = (int)$savedinfo[1];

    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $serverInfo = $stmt->get_result()->fetch_assoc();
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

    alert($mainValues['sending_config_to_user']);
    include 'phpqrcode/qrlib.php';
    define('IMAGE_WIDTH',540);
    define('IMAGE_HEIGHT',540);

    for($i = 1; $i <= $accountCount; $i++){
        $uniqid = generateRandomString(42,$protocol);
        $workPort = ($portType == "auto") ? ($port + 1) : rand(1111,65000);
        if($portType == "auto") $port = $workPort;
        $last_num++;

        if($from_id == $admin && !empty($userInfo['temp']) && $accountCount == 1){
            $remark = $userInfo['temp'];
            setUser('', 'temp');
        }else{
            if($botState['remark'] == "digits"){
                $remark = deltaServiceRemark($srv_remark);
            }else{
                $remark = deltaServiceRemark($srv_remark, $from_id);
            }
        }

        if($inbound_id == 0){
            if($serverType == "marzban" || $serverType == "pasarguard"){
                $response = deltaServiceCreateWithRemarkRetry(fn($name)=>addMarzbanUser($server_id, $name, $volume, $days, $id), $remark);
            }else{
                $response = addUser($server_id, $uniqid, $protocol, $workPort, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $id);
                if(!$response->success){
                    if(strstr($response->msg, "Duplicate email")) $remark = deltaServiceRemarkRetry((string)$remark) ?? $remark;
                    elseif(strstr($response->msg, "Port already exists")) $workPort = rand(1111,65000);
                    $response = addUser($server_id, $uniqid, $protocol, $workPort, $expire_microdate, $remark, $volume, $netType, 'none', $rahgozar, $id);
                }
            }
        }else{
            $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $id);
            if(!$response->success){
                if(strstr($response->msg, "Duplicate email")) $remark = deltaServiceRemarkRetry((string)$remark) ?? $remark;
                $response = addInboundAccount($server_id, $uniqid, $inbound_id, $expire_microdate, $remark, $volume, $limitip, null, $id);
            }
        }

        if(is_null($response)){
            alert('❌ | 🥺 گلم ، اتصال به سرور برقرار نیست لطفا مدیر رو در جریان بزار ...');
            exit;
        }
        if($response == "inbound not Found"){
            alert("❌ | 🥺 سطر (inbound) با آیدی $inbound_id تو این سرور وجود نداره ، مدیر رو در جریان بزار ...");
            exit;
        }
        if(!$response->success){
            alert('❌ | 😮 وای خطا داد لطفا سریع به مدیر بگو ...');
            sendToAdmins("خطای سرور {$serverInfo['title']}:

" . ($response->msg), null, null);
            exit;
        }

        if($serverType == "marzban" || $serverType == "pasarguard"){
            $panelPayload = xuiPreparePanelOrderPayload($server_id, $panelUrl, $serverType, $response, $remark, $inbound_id);
            $subLink = $panelPayload['subLink'];
            $token = $panelPayload['token'];
            $uniqid = $panelPayload['uuid'];
            $vraylink = $panelPayload['links'];
            $vray_link = $panelPayload['json'];
        }else{
            $token = RandomString(30);
            $subLink = (xuiBotStateIsOn($botState, 'subLinkState', 'on') || xuiBotStateIsOn($botState, 'qrSubState', 'off')) ? xuiResolveClientSubLink($server_id, $panelUrl, $response->sub_link ?? '', $inbound_id, $uniqid, $remark) : "";
            $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $workPort, $netType, $inbound_id, $rahgozar, $customPath, $customPort, $customSni);
            $vray_link = json_encode($vraylink);
        }


        $stmt = $connection->prepare("INSERT INTO `orders_list` 
            (`userid`, `token`, `transid`, `fileid`, `server_id`, `inbound_id`, `remark`, `uuid`, `protocol`, `expire_date`, `link`, `amount`, `status`, `date`, `notif`, `rahgozar`, `agent_bought`)
            VALUES (?, ?, '', ?, ?, ?, ?, ?, ?, ?, ?, ?,1, ?, 0, ?, ?)");
        $stmt->bind_param("isiiisssisiiii", $from_id, $token, $id, $server_id, $inbound_id, $remark, $uniqid, $protocol, $expire_date, $vray_link, $price, $date, $rahgozar, $agentBought);
        deltaQuotaStoreOrder($stmt,$from_id,deltaQuotaOrderCost($file_detail,$volume,false));
        $stmt->close();
        (function_exists('npvSendManualLockRequestOrNormal') ? npvSendManualLockRequestOrNormal($from_id, $protocol, $remark, $volume, $days, $botState, $serverType, $vraylink, $botUrl, $uniqid, $subLink, 'mainMenu', $file_detail ?? [], $payInfo['description'] ?? '', $serverInfo ?? []) : xuiSendOrderDeliveryPhoto($from_id, $protocol, $remark, $volume, $days, $botState, $serverType, $vraylink, $botUrl, $uniqid, $subLink, 'mainMenu'));
    }

    if($portType == "auto") file_put_contents('settings/temp.txt', $port . '-' . $last_num);

    if($inbound_id == 0) {
        $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` - ? WHERE `id`=?");
        $stmt->bind_param("ii", $accountCount, $server_id);
        $stmt->execute();
        $stmt->close();
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `acount` = `acount` - ? WHERE `id`=?");
        $stmt->bind_param("ii", $accountCount, $id);
        $stmt->execute();
        $stmt->close();
    }

    setUser('used','freetrial');
}
if(preg_match('/^showMainButtonAns(\d+)/',$data,$match)){
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `id` = ? AND LEFT(`type`,12)='MAIN_BUTTONS' AND CHAR_LENGTH(`type`)>12 AND `type`<>'MAIN_BUTTONS_ORDER'");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$info || !deltaMainMenuIsCustomSetting((string)$info['type'])){alert('این دکمه دیگر فعال نیست.',true);exit;}
    smartSendOrEdit($message_id,$info['value'],json_encode(['inline_keyboard'=>[
        [['text'=>$buttonValues['back_button'],'callback_data'=>"mainMenu"]]
        ]]));
}
if(preg_match('/^marzbanHostSettings(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ?");
    $stmt->bind_param('i', $match[1]);
    $stmt->execute();
    $serverId = $stmt->get_result()->fetch_assoc()['server_id'];
    $stmt->close();
    
    $hosts = getMarzbanHosts($serverId)->inbounds;
    $networkType = array();
    foreach($hosts as $key => $inbound){
        $networkType[] = [['text'=>$inbound->tag, 'callback_data'=>"selectHost{$match[1]}*_*{$inbound->protocol}*_*{$inbound->tag}"]];
    }
    $networkType[] = [['text'=>$buttonValues['cancel'], 'callback_data'=>"planDetails" . $match[1]]];
    $networkType = json_encode(['inline_keyboard'=>$networkType]);
    smartSendOrEdit($message_id, "لطفا نوع شبکه های این پلن را انتخاب کنید",$networkType);
}
if(preg_match('/^selectHost(?<planId>\d+)\*_\*(?<protocol>.+)\*_\*(?<tag>.*)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $saveBtn = "ذخیره ✅";
    unset($markup[count($markup)-1]);
    if($markup[count($markup)-1][0]['text'] == $saveBtn) unset($markup[count($markup)-1]);
    foreach($markup as $key => $keyboard){
        if($keyboard[0]['callback_data'] == $data) $markup[$key][0]['text'] = $keyboard['0']['text'] == $match['tag'] . " ✅" ? $match['tag']:$match['tag'] . " ✅";
    }
        
    if(strstr(json_encode($markup,JSON_UNESCAPED_UNICODE), "✅") && !strstr(json_encode($markup,JSON_UNESCAPED_UNICODE), $saveBtn)){
        $markup[] = [['text'=>$saveBtn,'callback_data'=>"saveServerHost" . $match['planId']]];
    }
    $markup[] = [['text'=>$buttonValues['cancel'], 'callback_data'=>"planDetails" . $match['planId']]];
    $markup = json_encode(['inline_keyboard'=>array_values($markup)]);
    editKeys($markup);
}
if(preg_match('/^saveServerHost(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $inbounds = array();
    $proxies = array();
    unset($markup[count($markup)-1]);
    unset($markup[count($markup)-1]);
    
    foreach($markup as $key=>$value){
        $tag = trim(str_replace("✅", "", $value[0]['text'], $state));
        if($state > 0){
            preg_match('/^selectHost(?<serverId>\d+)\*_\*(?<protocol>.+)\*_\*(?<tag>.*)/',$value[0]['callback_data'],$info);
            $inbounds[$info['protocol']][] = $tag;
            $proxies[$info['protocol']] = array();

            if($info['protocol'] == "vless"){
                $proxies["vless"] = ["flow" => ""];
            }
            elseif($info['protocol'] == "shadowsocks"){
                $proxies["shadowsocks"] = ['method' => "chacha20-ietf-poly1305"];
            }
        }
    }
    $info = json_encode(['inbounds'=>$inbounds, 'proxies'=>$proxies]);
    $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_sni`=? WHERE `id`=?");
    $stmt->bind_param("si", $info, $match[1]);
    $stmt->execute();
    $stmt->close();
    
    smartSendOrEdit($message_id, "با موفقیت ذخیره شد",getPlanDetailsKeys($match[1]));
    setUser();
}
if($data=="rejectedAgentList" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $keys = getRejectedAgentList();
    if($keys != null){
        smartSendOrEdit($message_id,"لیست کاربران رد شده از نمایندگی",$keys);
    }else alert("کاربری یافت نشد");
}
if(preg_match('/^releaseRejectedAgent(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("UPDATE `users` SET `is_agent` = 0 WHERE `userid` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    
    alert($mainValues['saved_successfuly']);
    $keys = getRejectedAgentList();
    if($keys != null){
        smartSendOrEdit($message_id,"لیست کاربران رد شده از نمایندگی",$keys);
    }else smartSendOrEdit($message_id,"کاربری یافت نشد",json_encode(['inline_keyboard'=>[[['text'=>$buttonValues['back_to_main'],'callback_data'=>"managePanel"]]]]));
}
if($data=="showUUIDLeft"){
    delMessage();
    sendMessage($mainValues['send_config_uuid'],$cancelKey);
    setUser('showAccount');
}
if($userInfo['step'] == "showAccount" and $text != $buttonValues['cancel']){
    if(preg_match('/^vmess:\/\/(.*)/',$text,$match)){
        $jsonDecode = json_decode(base64_decode($match[1]),true);
        $text = $jsonDecode['id'];
        $marzbanText = $match[1];
    }elseif(preg_match('/^vless:\/\/(.*?)\@/',$text,$match)){
        $marzbanText = $text = $match[1];
    }elseif(preg_match('/^trojan:\/\/(.*?)\@/',$text,$match)){
        $marzbanText = $text = $match[1];
    }elseif(!preg_match('/[a-f0-9]{8}\-[a-f0-9]{4}\-4[a-f0-9]{3}\-(8|9|a|b)[a-f0-9]{3}\-[a-f0-9]{12}/', $text)){
        sendMessage($mainValues['not_correct_text']);
        exit();
    }
    $text = htmlspecialchars(stripslashes(trim($text)));
    sendMessage($mainValues['please_wait_message'], $removeKeyboard);
    
    $stmt = $connection->prepare("SELECT * FROM `server_config`");
    $stmt->execute();
    $serversList = $stmt->get_result();
    $stmt->close();
    $found = false; 
    $isMarzban = false;
    while($row = $serversList->fetch_assoc()){
        $serverId = $row['id'];
        $serverType = $row['type'];
        
        if($serverType == "marzban" || $serverType == "pasarguard"){
            $usersList = getMarzbanJson($serverId)->users;
            if(strstr(json_encode($usersList, JSON_UNESCAPED_UNICODE), $marzbanText) && !empty($marzbanText)){
                $found = true;
                $isMarzban = true;
                foreach($usersList as $key => $config){
                    if(strstr(json_encode($config->links, JSON_UNESCAPED_UNICODE), $marzbanText)){
                	    $remark = $config->username;
                        $total = $config->data_limit!=0?sumerize($config->data_limit):"نامحدود";
                        $totalUsed = sumerize($config->used_traffic);
                        $state = $config->status == "active"?$buttonValues['active']:$buttonValues['deactive'];
                        $expiryTime = $config->expire != 0?jdate("Y-m-d H:i:s",$config->expire):"نامحدود";
                        $leftMb = $config->data_limit!=0?$config->data_limit - $config->used_traffic:"نامحدود";
                        
                        if(is_numeric($leftMb)){
                            if($leftMb<0) $leftMb = 0;
                            else $leftMb = sumerize($leftMb);
                        }
                        
                        $expiryDay = $config->expire != 0?
                            floor(
                                ($config->expire - time())/(60 * 60 * 24)
                                ):
                                "نامحدود";    
                        if(is_numeric($expiryDay)){
                            if($expiryDay<0) $expiryDay = 0;
                        }
                	    $configLocation = ["remark" => $remark ,"uuid" =>$text, "marzban"=>true];
                        break;
                    }
                }
                break;
            }
        }else{
            $response = getJson($serverId);
            if($response->success){
                if(strstr(json_encode($response->obj), $text)){
                    $found = true;
                    $list = $response->obj;
                    if(!isset($list[0]->clientStats)){
                        foreach($list as $keys=>$packageInfo){
                        	if(strstr($packageInfo->settings, $text)){
                        	    $configLocation = ["remark"=> $packageInfo->remark, "uuid" =>$text];
                        	    $remark = $packageInfo->remark;
                                $upload = sumerize($packageInfo->up);
                                $download = sumerize($packageInfo->down);
                                $state = $packageInfo->enable == true?$buttonValues['active']:$buttonValues['deactive'];
                                $totalUsed = sumerize($packageInfo->up + $packageInfo->down);
                                $total = $packageInfo->total!=0?sumerize($packageInfo->total):"نامحدود";
                                $expiryTime = $packageInfo->expiryTime != 0?jdate("Y-m-d H:i:s",substr($packageInfo->expiryTime,0,-3)):"نامحدود";
                                $leftMb = $packageInfo->total!=0?sumerize($packageInfo->total - $packageInfo->up - $packageInfo->down):"نامحدود";
                                $expiryDay = $packageInfo->expiryTime != 0?
                                    floor(
                                        (substr($packageInfo->expiryTime,0,-3)-time())/(60 * 60 * 24))
                                        :
                                        "نامحدود";
                                if(is_numeric($expiryDay)){
                                    if($expiryDay<0) $expiryDay = 0;
                                }
                                break;
                        	}
                        }
                    }
                    else{
                        $keys = -1;
                        $settings = array_column($list,'settings');
                        foreach($settings as $key => $value){
                        	if(strstr($value, $text)){
                        		$keys = $key;
                        		break;
                        	}
                        }
                        if($keys == -1){
                            $found = false;
                            break;
                        }
                        $clientsSettings = json_decode($list[$keys]->settings,true)['clients'];
                        if(!is_array($clientsSettings)){
                            sendMessage("با عرض پوزش، متأسفانه مشکلی رخ داده است، لطفا مجدد اقدام کنید");
                            exit();
                        }
                        $settingsId = array_column($clientsSettings,'id');
                        $settingKey = array_search($text,$settingsId);
                        
                        if(!isset($clientsSettings[$settingKey]['email'])){
                            $packageInfo = $list[$keys];
                    	    $configLocation = ["remark" => $packageInfo->remark ,"uuid" =>$text];
                    	    $remark = $packageInfo->remark;
                            $upload = sumerize($packageInfo->up);
                            $download = sumerize($packageInfo->down);
                            $state = $packageInfo->enable == true?$buttonValues['active']:$buttonValues['deactive'];
                            $totalUsed = sumerize($packageInfo->up + $packageInfo->down);
                            $total = $packageInfo->total!=0?sumerize($packageInfo->total):"نامحدود";
                            $expiryTime = $packageInfo->expiryTime != 0?jdate("Y-m-d H:i:s",substr($packageInfo->expiryTime,0,-3)):"نامحدود";
                            $leftMb = $packageInfo->total!=0?sumerize($packageInfo->total - $packageInfo->up - $packageInfo->down):"نامحدود";
                            if(is_numeric($leftMb)){
                                if($leftMb<0){
                                    $leftMb = 0;
                                }else{
                                    $leftMb = sumerize($packageInfo->total - $packageInfo->up - $packageInfo->down);
                                }
                            }
    
                            
                            $expiryDay = $packageInfo->expiryTime != 0?
                                floor(
                                    (substr($packageInfo->expiryTime,0,-3)-time())/(60 * 60 * 24)
                                    ):
                                    "نامحدود";    
                            if(is_numeric($expiryDay)){
                                if($expiryDay<0) $expiryDay = 0;
                            }
                        }else{
                            $email = $clientsSettings[$settingKey]['email'];
                            $clientState = $list[$keys]->clientStats;
                            $emails = array_column($clientState,'email');
                            $emailKey = array_search($email,$emails);                    
                 
                            // if($clientState[$emailKey]->total != 0 || $clientState[$emailKey]->up != 0  ||  $clientState[$emailKey]->down != 0 || $clientState[$emailKey]->expiryTime != 0){
                            if(count($clientState) > 1){
                        	    $configLocation = ["id" => $list[$keys]->id, "remark"=>$email, "uuid"=>$text];
                                $upload = sumerize($clientState[$emailKey]->up);
                                $download = sumerize($clientState[$emailKey]->down);
                                $total = $clientState[$emailKey]->total==0 && $list[$keys]->total !=0?$list[$keys]->total:$clientState[$emailKey]->total;
                                $leftMb = $total!=0?($total - $clientState[$emailKey]->up - $clientState[$emailKey]->down):"نامحدود";
                                if(is_numeric($leftMb)){
                                    if($leftMb<0){
                                        $leftMb = 0;
                                    }else{
                                        $leftMb = sumerize($total - $clientState[$emailKey]->up - $clientState[$emailKey]->down);
                                    }
                                }
                                $totalUsed = sumerize($clientState[$emailKey]->up + $clientState[$emailKey]->down);
                                $total = $total!=0?sumerize($total):"نامحدود";
                                $expTime = $clientState[$emailKey]->expiryTime == 0 && $list[$keys]->expiryTime?$list[$keys]->expiryTime:$clientState[$emailKey]->expiryTime;
                                $expiryTime = $expTime != 0?jdate("Y-m-d H:i:s",substr($expTime,0,-3)):"نامحدود";
                                $expiryDay = $expTime != 0?
                                    floor(
                                        ((substr($expTime,0,-3)-time())/(60 * 60 * 24))
                                        ):
                                        "نامحدود";
                                if(is_numeric($expiryDay)){
                                    if($expiryDay<0) $expiryDay = 0;
                                }
                                $state = $clientState[$emailKey]->enable == true?$buttonValues['active']:$buttonValues['deactive'];
                                $remark = $email;
                            }
                            else{
                                $clientUpload = $clientState[$emailKey]->up;
                                $clientDownload = $clientState[$emailKey]->down;
                                $clientTotal = $clientState[$emailKey]->total;
                                $clientExpTime = $clientState[$emailKey]->expiryTime;
                                
                                $up = $list[$keys]->up;
                                $down = $list[$keys]->down;
                                $total = $list[$keys]->total;
                                $expiry = $list[$keys]->expiryTime;
                                
                                if(($clientTotal != 0 || $clientTotal != null) && ($clientExpTime != 0 || $clientExpTime != null)){
                                    $up = $clientUpload;
                                    $down = $clientDownload;
                                    $total = $clientTotal;
                                    $expiry = $clientExpTime;
                                }
    
                                $upload = sumerize($up);
                                $download = sumerize($down);
                                $configLocation = ["uuid" => $text, "remark"=>$list[$keys]->remark];
                                $leftMb = $total!=0?($total - $up - $down):"نامحدود";
                                if(is_numeric($leftMb)){
                                    if($leftMb<0){
                                        $leftMb = 0;
                                    }else{
                                        $leftMb = sumerize($total - $up - $down);
                                    }
                                }
                                $totalUsed = sumerize($up + $down);
                                $total = $total!=0?sumerize($total):"نامحدود";
                                
                                
                                $expiryTime = $expiry != 0?jdate("Y-m-d H:i:s",substr($expiry,0,-3)):"نامحدود";
                                $expiryDay = $expiry != 0?
                                    floor(
                                        ((substr($expiry,0,-3)-time())/(60 * 60 * 24))
                                        ):
                                        "نامحدود";
                                if(is_numeric($expiryDay)){
                                    if($expiryDay<0) $expiryDay = 0;
                                }
                                $state = $list[$keys]->enable == true?$buttonValues['active']:$buttonValues['deactive'];
                                $remark = $list[$keys]->remark;
                            }
                        }
                    }
                    break;
                }
            }
        }
    }
    if(!$found){
         sendMessage("ای وای ، اطلاعاتت اشتباهه 😔",$cancelKey);
    }else{
        setUser();
        $keys = json_encode(['inline_keyboard'=>array_merge([
        [
            ['text'=>$state??" ",'callback_data'=>"deltach"],
            ['text'=>"🔘 وضعیت اکانت 🔘",'callback_data'=>"deltach"],
            ],
        [
    		['text'=>$remark??" ",'callback_data'=>"deltach"],
            ['text'=>"« نام اکانت »",'callback_data'=>"deltach"],
            ]],(!$isMarzban?[
        [
            ['text'=>$upload?? " ",'callback_data'=>"deltach"],
            ['text'=>"√ آپلود √",'callback_data'=>"deltach"],
            ],
        [
            ['text'=>$download??" ",'callback_data'=>"deltach"],
            ['text'=>"√ دانلود √",'callback_data'=>"deltach"],
            ]]:[
        [
            ['text'=>$totalUsed?? " ",'callback_data'=>"deltach"],
            ['text'=>"√ آپلود + دانلود √",'callback_data'=>"deltach"],
            ]]),[
        [
            ['text'=>$total??" ",'callback_data'=>"deltach"],
            ['text'=>"† حجم کلی †",'callback_data'=>"deltach"],
            ],
        [
            ['text'=>$leftMb??" ",'callback_data'=>"deltach"],
            ['text'=>"~ حجم باقیمانده ~",'callback_data'=>"deltach"],
            ],
        [
            ['text'=>$expiryTime??" ",'callback_data'=>"deltach"],
            ['text'=>"تاریخ اتمام",'callback_data'=>"deltach"],
            ],
        [
            ['text'=>$expiryDay??" ",'callback_data'=>"deltach"],
            ['text'=>"تعداد روز باقیمانده",'callback_data'=>"deltach"],
            ],
        (($botState['renewAccountState'] == "on" && $botState['updateConfigLinkState'] == "on")?
            [
                ['text'=>$buttonValues['renew_config'],'callback_data'=>"sConfigRenew" . $serverId],
                ['text'=>$buttonValues['update_config_connection'],'callback_data'=>"sConfigUpdate" . $serverId],
                ]:[]
                ),
        (($botState['renewAccountState'] != "on" && $botState['updateConfigLinkState'] == "on")?
            [
                ['text'=>$buttonValues['update_config_connection'],'callback_data'=>"sConfigUpdate" . $serverId]
                ]:[]
                ),
        (($botState['renewAccountState'] == "on" && $botState['updateConfigLinkState'] != "on")?
            [
                ['text'=>$buttonValues['renew_config'],'callback_data'=>"sConfigRenew" . $serverId]
                ]:[]
                ),
        [['text'=>"صفحه اصلی",'callback_data'=>"mainMenu"]]
        ])]);
        setUser(json_encode($configLocation,488), "temp");
        sendMessage("🔰مشخصات حسابت:",$keys,"Markdown");
    }
}

if(preg_match('/sConfigRenew(\d+)/', $data,$match)){
    if($botState['sellState']=="off" && $from_id !=$admin){ alert($mainValues['bot_is_updating']); exit(); }
    
    alert($mainValues['please_wait_message']);
    $server_id = $match[1];
    if(empty($userInfo['temp'])){delMessage(); exit();}
    
    $configInfo = json_decode($userInfo['temp'],true);
    $inboundId = $configInfo['id']??0;
    $uuid = $configInfo['uuid'];
    $remark = $configInfo['remark'];

    if(isset($configInfo['marzban'])){
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `server_id` = ? AND `custom_sni` LIKE '%inbounds%' AND `active` = 1 AND `price` != 0");
        $stmt->bind_param("i", $server_id);
    }else{
        $response = getJson($server_id)->obj;
        if($response == null){delMessage(); exit();}
        if($inboundId == 0){
            foreach($response as $row){
                $clients = xuiDecodeField($row->settings)->clients;
                if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
                    $port = $row->port;
                    $protocol = $row->protocol;
                    $configReality = xuiDecodeField($row->streamSettings)->security == "reality"?"true":"false";
                    break;
                }
            }
            $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `server_id` = ? AND `inbound_id` = 0 AND `protocol` = ? AND `active` = 1 AND `price` != 0 AND `rahgozar` = 0");
        }else{
            foreach($response as $row){
                if($row->id == $inboundId) {
                    $port = $row->port;
                    $protocol = $row->protocol;
                    $configReality = xuiDecodeField($row->streamSettings)->security == "reality"?"true":"false";
                    break;
                }
            }
            $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `server_id` = ? AND `inbound_id` != 0 AND `protocol` = ? AND `active` = 1 AND `price` != 0 AND `rahgozar` = 0");
        }
        $stmt->bind_param("is", $server_id, $protocol);
    }
    
    $stmt->execute();
    $plans = $stmt->get_result();
    $stmt->close();
    if($plans->num_rows > 0){
        $keyboard = [];
        while($file = $plans->fetch_assoc()){ 
            $add = false;
            
            if(isset($configInfo['marzban'])) $add = true;
            else{
                $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id` = ?");
                $stmt->bind_param("i", $server_id);
                $stmt->execute();
                $isReality = $stmt->get_result()->fetch_assoc()['reality'];
                $stmt->close();
                
                if($isReality == $configReality) $add = true;
            }
            
            if($add){
                $id = $file['id'];
                $name = $file['title'];
                $price = applyUserPercentDiscount($from_id, (int)$file['price']);
                $price = ($price == 0) ? 'رایگان' : number_format($price).' تومان ';
                $keyboard[] = ['text' => "$name - $price", 'callback_data' => "sConfigRenewPlan{$id}_{$inboundId}"];
            }
        }
        $keyboard[] = ['text' => $buttonValues['back_to_main'], 'callback_data' => "mainMenu"];
        $keyboard = array_chunk($keyboard,1);
        smartSendOrEdit($message_id, $mainValues['buy_sub_select_plan'], json_encode(['inline_keyboard'=>$keyboard]));
    }else sendMessage("💡پلنی در این دسته بندی وجود ندارد ");
}
if(preg_match('/sConfigRenewPlan(\d+)_(\d+)/',$data, $match) && ($botState['sellState']=="on" ||$from_id ==$admin) && $text != $buttonValues['cancel']){
    $id = $match[1];
	$inbound_id = $match[2];


    if(empty($userInfo['temp'])){delMessage(); exit();}
    
    $configInfo = json_decode($userInfo['temp'],true);
    $uuid = $configInfo['uuid'];
    $remark = $configInfo['remark'];

    alert($mainValues['receving_information']);
    delMessage();
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? and `active`=1");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $respd = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
    $stmt->bind_param("i", $respd['catid']);
    $stmt->execute();
    $catname = $stmt->get_result()->fetch_assoc()['title'];
    $stmt->close();
    
    $name = $catname." ".$respd['title'];
    $desc = $respd['descr'];
	$sid = $respd['server_id'];
	$keyboard = array();
    $price =  $respd['price'];
    $token = base64_encode("{$from_id}.{$id}");
    
    $hash_id = RandomString();
    $stmt = $connection->prepare(deltaSupersedePendingInvoiceSql("DELETE FROM `pays` WHERE `user_id` = ? AND `type` = 'RENEW_SCONFIG' AND `state` = 'pending'",!empty($isChildBot)));
    $stmt->bind_param("i", $from_id);
    $stmt->execute();
    $stmt->close();

    setUser('', 'temp');
    $description = json_encode(["uuid"=>$uuid, "remark"=>$remark, 'marzban' => isset($configInfo['marzban'])],488);
    // apply user percent discount (from user info panel)
    $price = applyUserPercentDiscount($from_id, $price);

    $time = time();
    $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `description`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`)
                                VALUES (?, ?, ?, 'RENEW_SCONFIG', ?, ?, '0', ?, ?, 'pending')");
    $stmt->bind_param("ssiiiii", $hash_id, $description, $from_id, $id, $inbound_id, $price, $time);
    $stmt->execute();
    $rowId = $stmt->insert_id;
    $stmt->close();
    $bfRenewS=bfApplyInvoice($hash_id);
    if($bfRenewS!==null)$price=$bfRenewS;

    
    if($botState['cartToCartState'] == "on") $keyboard[] = [['text' => $buttonValues['cart_to_cart'],  'callback_data' => "payWithCartToCart$hash_id"]];
    if($botState['nowPaymentOther'] == "on") $keyboard[] = [['text' => $buttonValues['now_payment_gateway'],  'url' => $botUrl . "pay/?nowpayment&hash_id=" . $hash_id]];
    if($botState['zarinpal'] == "on") $keyboard[] = [['text' => $buttonValues['zarinpal_gateway'],  'url' => $botUrl . "pay/?zarinpal&hash_id=" . $hash_id]];
    if($botState['nextpay'] == "on") $keyboard[] = [['text' => $buttonValues['nextpay_gateway'],  'url' => $botUrl . "pay/?nextpay&hash_id=" . $hash_id]];
    if($botState['weSwapState'] == "on") $keyboard[] = [['text' => $buttonValues['weswap_gateway'],  'callback_data' => "payWithWeSwap" . $hash_id]];
    if($botState['walletState'] == "on") $keyboard[] = [['text' => $buttonValues['pay_with_wallet'],  'callback_data' => "payWithWallet$hash_id"]];
    if($botState['tronWallet'] == "on") $keyboard[] = [['text' => $buttonValues['tron_gateway'],  'callback_data' => "payWithTronWallet" . $hash_id]];
    if(($botState['usdtState'] ?? 'off') == "on" && !empty($paymentKeys['usdtwallet'])) $keyboard[] = [['text' => '💵 پرداخت ارزی (USDT)', 'callback_data' => "payWithUsdt" . $hash_id]];

	$keyboard[] = [['text' => $buttonValues['back_to_main'], 'callback_data' => "mainMenu"]];
    $basePrice = (int)($respd['price'] ?? $price);
    $discountAmount = $basePrice - (int)$price;
    if($discountAmount < 0) $discountAmount = 0;
    $discountPercent = ($basePrice > 0) ? floor(($discountAmount * 100) / $basePrice) : 0;
    $currentWallet = (int)($userInfo['wallet'] ?? 0);
    $walletAfter = $currentWallet - (int)$price;
    if($walletAfter < 0) $walletAfter = 0;
    $msg = str_replace(
        ['PLAN-NAME','BASE-PRICE','FINAL-PRICE','DESCRIPTION','CURRENT-WALLET','WALLET-AFTER','PLAN-VOLUME','PLAN-DAYS','DISCOUNT-AMOUNT','DISCOUNT-PERCENT'],
        [$name, number_format($basePrice).' تومان', number_format($price).' تومان', $desc, number_format($currentWallet), number_format($walletAfter), ($respd['volume']??0), ($respd['days']??0), number_format($discountAmount), $discountPercent],
        $mainValues['buy_subscription_detail']
    );
    sendMessage(deltaAppendTracking($msg.bfInvoiceNote($hash_id),$hash_id), json_encode(['inline_keyboard'=>$keyboard]), "HTML");
}
if(preg_match('/sConfigUpdate(\d+)/', $data,$match)){
    alert($mainValues['please_wait_message']);
    $server_id = $match[1];
    if(empty($userInfo['temp'])){delMessage(); exit();}
    
    $configInfo = json_decode($userInfo['temp'],true);
    $inboundId = $configInfo['id']??0;
    $uuid = $configInfo['uuid'];
    $remark = $configInfo['remark'];


    if(isset($configInfo['marzban'])){
        $info = getMarzbanUserInfo($server_id, $remark);
        $vraylink = $info->links;
    }else{
        $response = getJson($server_id)->obj;
        if($response == null){delMessage(); exit();}
        
        if($inboundId == 0){
            foreach($response as $row){
                $clients = xuiDecodeField($row->settings)->clients;
                if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
                    $port = $row->port;
                    $protocol = $row->protocol;
                    $netType = xuiDecodeField($row->streamSettings)->network;
                    break;
                }
            }
        }else{
            foreach($response as $row){
                if($row->id == $inboundId) {
                    $port = $row->port;
                    $protocol = $row->protocol;
                    $netType = xuiDecodeField($row->streamSettings)->network;
                    break;
                }
            }
        }
        
        if($uuid == null){delMessage(); exit();}
        $vraylink = getConnectionLink($server_id, $uuid, $protocol, $remark, $port, $netType, $inboundId);
    }
    
    if($vraylink == null){delMessage(); exit();}
    include 'phpqrcode/qrlib.php';  
    define('IMAGE_WIDTH',540);
    define('IMAGE_HEIGHT',540);
    $configLinks = xuiNormalizeConfigLinks($vraylink);
    if(empty($configLinks)){
        delMessage();
        exit();
    }
    $payload = $configLinks[0];
    $acc_text = xuiBuildConfigBlockHtml($botState, '', $configLinks);
    if($acc_text === '') $acc_text = '.';
    $replyMarkup = xuiBuildOrderCopyButtons($configLinks, '', 'mainMenu', $order['uuid'] ?? $uuid ?? '');

    $ecc = 'L';
    $pixel_Size = 11;
    $frame_Size = 0;
    
    $file = RandomString() .".png";
    QRcode::png($payload, $file, $ecc, $pixel_Size, $frame_Size);
	addBorderImage($file);
	
            $bid = (int)($GLOBALS['currentBotInstanceId'] ?? 0);
    $bgPath = "settings/qrcodes/qr_main.jpg";
    if($bid > 0){
        $cand = "settings/qrcodes/qr_rb" . $bid . ".jpg";
        if(file_exists($cand)){
            $bgPath = $cand;
        }
    }
    if(!file_exists($bgPath)){
        $bgPath = "settings/QRCode.jpg";
    }
    $backgroundImage = imagecreatefromjpeg($bgPath);
    $qrImage = imagecreatefrompng($file);
    
    $qrSize = array('width' => imagesx($qrImage), 'height' => imagesy($qrImage));
    imagecopy($backgroundImage, $qrImage, 300, 300 , 0, 0, $qrSize['width'], $qrSize['height']);
    imagepng($backgroundImage, $file);
    imagedestroy($backgroundImage);
    imagedestroy($qrImage);

    $res = sendPhoto($file, $acc_text, $replyMarkup, "HTML");
    if(!is_object($res) || empty($res->ok)){
        $fallbackMarkup = xuiBuildOrderFallbackButtons($configLinks, '', 'mainMenu', $order['uuid'] ?? $uuid ?? '');
        sendPhoto($file, $acc_text, $fallbackMarkup, "HTML");
    }
    unlink($file);
}

if (($data == 'addNewPlan' || $data=="addNewRahgozarPlan" || $data == "addNewMarzbanPlan" || $data == "addNewPasarguardPlan") and (($from_id == $admin || $userInfo['isAdmin'] == true))){
    setUser($data);
    $stmt = $connection->prepare("DELETE FROM `server_plans` WHERE `active`=0");
    $stmt->execute();
    $stmt->close();
    if($data=="addNewPlan" || $data == "addNewMarzbanPlan" || $data == "addNewPasarguardPlan"){
        $sql = "INSERT INTO `server_plans` (`fileid`, `catid`, `server_id`, `inbound_id`, `acount`, `limitip`, `title`, `protocol`, `days`, `volume`, `type`, `price`, `descr`, `pic`, `active`, `step`, `date`)
                                            VALUES ('', 0,0,0,0, 1, '', '', 0, 0, '', 0, '', '',0,1, ?);";
    }elseif($data=="addNewRahgozarPlan"){
        $sql = "INSERT INTO `server_plans` (`fileid`, `catid`, `server_id`, `inbound_id`, `acount`, `limitip`, `title`, `protocol`, `days`, `volume`, `type`, `price`, `descr`, `pic`, `active`, `step`, `date`, `rahgozar`)
                    VALUES ('', 0,0,0,0, 1, '', '', 0, 0, '', 0, '', '',0,1, ?, 1);";
    }
    $stmt = $connection->prepare($sql);
    $stmt->bind_param("i", $time);
    $stmt->execute();
    $stmt->close();
    delMessage();
    $msg = '❗️یه عنوان برا پلن انتخاب کن:';
    sendMessage($msg,$cancelKey);
    exit;
}
if(preg_match('/(addNewRahgozarPlan|addNewPlan|addNewMarzbanPlan|addNewPasarguardPlan)/',$userInfo['step']) and $text!=$buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $catkey = [];
    $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `parent` =0 and `active`=1");
    $stmt->execute();
    $cats = $stmt->get_result();
    $stmt->close();

    while ($cat = $cats->fetch_assoc()){
        $id = $cat['id'];
        $name = $cat['title'];
        $catkey[] = ["$id - $name"];
    }
    $catkey[] = [$buttonValues['cancel']];

    $step = checkStep('server_plans');

    if($step==1 and $text!=$buttonValues['cancel']){
        $msg = '🔰 لطفا قیمت پلن رو به تومان وارد کنید!';
        if(strlen($text)>1){
            $stmt = $connection->prepare("UPDATE `server_plans` SET `title`=?,`step`=2 WHERE `active`=0 and `step`=1");
            $stmt->bind_param("s", $text);
            $stmt->execute();
            $stmt->close();
            sendMessage($msg,$cancelKey);
        }
    } 
    if($step==2 and $text!=$buttonValues['cancel']){
        $msg = '🔰لطفا یه دسته از لیست زیر برا پلن انتخاب کن ';
        if(is_numeric($text)){
            $stmt = $connection->prepare("UPDATE `server_plans` SET `price`=?,`step`=3 WHERE `active`=0");
            $stmt->bind_param("s", $text);
            $stmt->execute();
            $stmt->close();
            sendMessage($msg,json_encode(['keyboard'=>$catkey,'resize_keyboard'=>true]));
        }else{
            $msg = '‼️ لطفا یک مقدار عددی وارد کنید';
            sendMessage($msg,$cancelKey);
        }
    } 
    if($step==3 and $text!=$buttonValues['cancel']){
        $srvkey = [];

        $targetPanelType = '';
        if($userInfo['step'] == "addNewMarzbanPlan") $targetPanelType = 'marzban';
        if($userInfo['step'] == "addNewPasarguardPlan") $targetPanelType = 'pasarguard';

        if($targetPanelType !== ''){
            $stmt = $connection->prepare("SELECT `id` FROM `server_config` WHERE `type` = ?");
            $stmt->bind_param("s", $targetPanelType);
            $stmt->execute();
            $info = $stmt->get_result()->fetch_all();
            $stmt->close();
            $targetList = array_column($info, 0);
            if(count($targetList) > 0) $condition = " AND `id` IN (" . implode(", ", array_map('intval', $targetList)) . ")";
            else $condition = " AND 1=0";
        }else{
            $stmt = $connection->prepare("SELECT `id` FROM `server_config` WHERE `type` IN ('marzban','pasarguard')");
            $stmt->execute();
            $info = $stmt->get_result()->fetch_all();
            $stmt->close();
            $panelList = array_column($info, 0);
            if(count($panelList) > 0) $condition = " AND `id` NOT IN (" . implode(", ", array_map('intval', $panelList)) . ")";
            else $condition = "";
        }


        $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `active`=1 $condition");
        $stmt->execute();
        
        $srvs = $stmt->get_result();
        $stmt->close();
        sendMessage($mainValues['please_wait_message'],$cancelKey);
        while($srv = $srvs->fetch_assoc()){
            $id = $srv['id'];
            $title = $srv['title'];
            $srvkey[] = ['text' => "$title", 'callback_data' => "selectNewPlanServer$id"];
        }
        $srvkey = array_chunk($srvkey,2);
        sendMessage("لطفا یکی از سرورها رو انتخاب کن 👇 ", json_encode([
                'inline_keyboard' => $srvkey]), "HTML");
        $inarr = 0;
        foreach ($catkey as $op) {
            if (in_array($text, $op) and $text != $buttonValues['cancel']) {
                $inarr = 1;
            }
        }
        if( $inarr==1 ){
            $input = explode(' - ',$text);
            $catid = $input[0];
            $stmt = $connection->prepare("UPDATE `server_plans` SET `catid`=?,`step`=50 WHERE `active`=0");
            $stmt->bind_param("i", $catid);
            $stmt->execute();
            $stmt->close();

            sendMessage($msg,$cancelKey);
        }else{
            $msg = '‼️ لطفا فقط یکی از گزینه های پیشنهادی زیر را انتخاب کنید';
            sendMessage($msg,$catkey);
        }
    } 
    if($step==50 and $text!=$buttonValues['cancel'] and preg_match('/selectNewPlanServer(\d+)/', $data,$match)){
        $selectedServerId = (int)$match[1];

        if($userInfo['step'] == "addNewPasarguardPlan"){
            $stmt = $connection->prepare("UPDATE `server_plans` SET `server_id`=?,`step`=150 WHERE `active`=0");
            $stmt->bind_param("i", $selectedServerId);
            $stmt->execute();
            $stmt->close();

            $token = getPasarguardToken($selectedServerId);
            $groups = [];
            if(!empty($token->success)) $groups = pasarguardFetchGroups($selectedServerId, $token);

            $groupKeys = [];
            if(!empty($groups)){
                $allIds = [];
                foreach($groups as $g){
                    $gid = (int)$g['id'];
                    $gname = trim((string)$g['name']);
                    if($gname === '') $gname = 'Group ' . $gid;
                    $allIds[] = $gid;
                    $groupKeys[] = [['text'=>"🟢 " . $gname, 'callback_data'=>"selectPgPlanGroup_".$gid]];
                }
                $groupKeys[] = [['text'=>"🌐 همه گروه ها", 'callback_data'=>"selectPgPlanGroup_all_" . implode('-', $allIds)]];
                $groupKeys[] = [['text'=>$buttonValues['back_to_main'], 'callback_data'=>"mainMenu"]];
                smartSendOrEdit($message_id, "لطفا گروه پاسارگارد این پلن را انتخاب کنید 👇\n\nاگر «همه گروه ها» را بزنید، کاربر ساخته‌شده به همه گروه‌های همین پنل اضافه می‌شود.", json_encode(['inline_keyboard'=>$groupKeys]), "HTML");
            }else{
                // Fallback: if groups API is not available, continue with default automatic group detection during user creation.
                $cfg = json_encode(['group_ids'=>[], 'mode'=>'auto'], JSON_UNESCAPED_UNICODE);
                $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_sni`=?,`step`=53 WHERE `active`=0");
                $stmt->bind_param("s", $cfg);
                $stmt->execute();
                $stmt->close();
                smartSendOrEdit($message_id, "⚠️ گروه‌ها از API پنل دریافت نشدند؛ ربات هنگام ساخت کاربر گروه پیش‌فرض پنل را خودکار انتخاب می‌کند.\n\n📅 | لطفا تعداد روز های اعتبار این پلن را وارد کنید:");
            }
            exit();
        }

        $newStep = ($userInfo['step'] == "addNewMarzbanPlan")?53:51;

        $stmt = $connection->prepare("UPDATE `server_plans` SET `server_id`=?,`step`=? WHERE `active`=0");
        $stmt->bind_param("ii", $selectedServerId, $newStep);
        $stmt->execute();
        $stmt->close();

        $keys = json_encode(['inline_keyboard'=>[
            [['text'=>"🎖پورت اختصاصی",'callback_data'=>"withSpecificPort"]],
            [['text'=>"🎗پورت اشتراکی",'callback_data'=>"withSharedPort"]]
            ]]);
        if($userInfo['step'] != "addNewMarzbanPlan") smartSendOrEdit($message_id, "لطفا نوعیت پورت پنل رو انتخاب کنید", $keys);
        else smartSendOrEdit($message_id, "📅 | لطفا تعداد روز های اعتبار این پلن را وارد کنید:");
    }

    if($step==150 and $text!=$buttonValues['cancel'] and preg_match('/^selectPgPlanGroup_(all_([0-9\\-]+)|(\\d+))$/', $data, $pgMatch)){
        $groupIds = [];
        if(!empty($pgMatch[2])){
            $groupIds = array_values(array_filter(array_map('intval', explode('-', $pgMatch[2]))));
        }elseif(!empty($pgMatch[3])){
            $groupIds = [(int)$pgMatch[3]];
        }
        $cfg = json_encode(['group_ids'=>$groupIds], JSON_UNESCAPED_UNICODE);
        $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_sni`=?,`step`=53 WHERE `active`=0");
        $stmt->bind_param("s", $cfg);
        $stmt->execute();
        $stmt->close();

        smartSendOrEdit($message_id, "✅ گروه پلن پاسارگارد ذخیره شد.\n\n📅 | لطفا تعداد روز های اعتبار این پلن را وارد کنید:");
        exit();
    }

    if($step==51 and $text!=$buttonValues['cancel'] and preg_match('/^with(Specific|Shared)Port/',$data,$match)){
        if($userInfo['step'] == "addNewRahgozarPlan") $msg =  "📡 | لطفا پروتکل پلن مورد نظر را وارد کنید (vless | vmess)";
        else $msg =  "📡 | لطفا پروتکل پلن مورد نظر را وارد کنید (vless | vmess | trojan)";
        smartSendOrEdit($message_id,$msg);
        if($match[1] == "Shared"){
            $stmt = $connection->prepare("UPDATE `server_plans` SET `step`=60 WHERE `active`=0");
            $stmt->execute();
            $stmt->close();
        }
        elseif($match[1] == "Specific"){
            $stmt = $connection->prepare("UPDATE server_plans SET step=52 WHERE active=0");
            $stmt->execute();
            $stmt->close();
        }
    }
    if($step==60 and $text!=$buttonValues['cancel']){
        if($text != "vless" && $text != "vmess" && $text != "trojan" && $userInfo['step'] == "addNewPlan"){
            sendMessage("لطفا فقط پروتکل های vless و vmess را وارد کنید",$cancelKey);
            exit();
        }
        elseif($text != "vless" && $text != "vmess" && $userInfo['step'] == "addNewRahgozarPlan"){
            sendMessage("لطفا فقط پروتکل های vless و vmess را وارد کنید",$cancelKey);
            exit();
        }
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `protocol`=?,`step`=61 WHERE `active`=0");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $stmt->close();
        sendMessage("📅 | لطفا تعداد روز های اعتبار این پلن را وارد کنید:");
    }
    if($step==61 and $text!=$buttonValues['cancel']){
        if(!is_numeric($text)){
            sendMessage($mainValues['send_only_number']);
            exit();
        }
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `days`=?,`step`=62 WHERE `active`=0");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $stmt->close();

        sendMessage("🔋 | لطفا مقدار حجم به GB این پلن را وارد کنید:");
    }
    if($step==62 and $text!=$buttonValues['cancel']){
        if(!is_numeric($text)){
            sendMessage($mainValues['send_only_number']);
            exit();
        }
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `volume`=?, `quota_charge_volume`=?, `step`=63 WHERE `active`=0");
        $quotaCharge = (float)$text;
        $stmt->bind_param("dd", $text, $quotaCharge);
        $stmt->execute();
        $stmt->close();
        sendMessage("🛡 | لطفا آیدی سطر کانکشن در پنل را وارد کنید:");
    }
    if($step==63 and $text!=$buttonValues['cancel']){
        if(!is_numeric($text)){
            sendMessage($mainValues['send_only_number']);
            exit();
        }
        
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `active` = 0");
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        
        $response = getJson($res['server_id'])->obj;
        foreach($response as $row){
            if($row->id == $text) {
                $netType = xuiDecodeField($row->streamSettings)->network;
            }
        }        
        if(is_null($netType)){
            sendMessage("کانفیگی با این سطر آیدی یافت نشد");
            exit();
        }
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `type` = ?, `inbound_id`=?,`step`=64 WHERE `active`=0");
        $stmt->bind_param("si", $netType, $text);
        $stmt->execute();
        $stmt->close();

        sendMessage("لطفا ظرفیت تعداد اکانت رو پورت مورد نظر را وارد کنید");
    }
    if($step==64 and $text!=$buttonValues['cancel']){
        if(!is_numeric($text)){
            sendMessage($mainValues['send_only_number']);
            exit();
        }
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `acount`=?,`step`=65 WHERE `active`=0");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $stmt->close();

        sendMessage("🧲 | لطفا تعداد چند کاربره این پلن را وارد کنید ( 0 نامحدود است )");
    }
    if($step==65 and $text!=$buttonValues['cancel']){
        if(!is_numeric($text)){
            sendMessage($mainValues['send_only_number']);
            exit();
        }
        $stmt = $connection->prepare("UPDATE `server_plans` SET `limitip`=?,`step`=4 WHERE `active`=0");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $stmt->close();

        $msg = '🔻یه توضیح برای پلن مورد نظرت بنویس:';
        sendMessage($msg,$cancelKey); 
    }
    if($step==52 and $text!=$buttonValues['cancel']){
        if($userInfo['step'] == "addNewPlan" && $text != "vless" && $text != "vmess" && $text != "trojan"){
            sendMessage("لطفا فقط پروتکل های vless و vmess را وارد کنید",$cancelKey);
            exit();
        }elseif($userInfo['step'] == "addNewRahgozarPlan" && $text != "vless" && $text != "vmess"){
            sendMessage("لطفا فقط پروتکل های vless و vmess را وارد کنید",$cancelKey);
            exit();
        }
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `protocol`=?,`step`=53 WHERE `active`=0");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $stmt->close();

        sendMessage("📅 | لطفا تعداد روز های اعتبار این پلن را وارد کنید:");
    }
    if($step==53 and $text!=$buttonValues['cancel']){
        if(!is_numeric($text)){
            sendMessage($mainValues['send_only_number']);
            exit();
        }
        
        $stmt = $connection->prepare("UPDATE `server_plans` SET `days`=?,`step`=54 WHERE `active`=0");
        $stmt->bind_param("i", $text);
        $stmt->execute();
        $stmt->close();

        sendMessage("🔋 | لطفا مقدار حجم به GB این پلن را وارد کنید:");
    }
    if($step==54 and $text!=$buttonValues['cancel']){
        $isPasarguardUnlimitedInput = ($userInfo['step'] == "addNewPasarguardPlan" && (strtolower(trim((string)$text)) === 'all' || trim((string)$text) === 'نامحدود'));
        if(!is_numeric($text) && !$isPasarguardUnlimitedInput){
            sendMessage($mainValues['send_only_number'] . "

برای پلن نامحدود پاسارگارد می‌توانید <code>all</code> یا <code>نامحدود</code> ارسال کنید.", null, 'HTML');
            exit();
        }
        if($isPasarguardUnlimitedInput) $text = 0;
        
        if($userInfo['step'] == "addNewPlan"){
            $sql = ("UPDATE `server_plans` SET `volume`=?, `quota_charge_volume`=?, `step`=55 WHERE `active`=0");
            $msg = "🔉 | لطفا نوع شبکه این پلن را در انتخاب کنید  (ws | tcp | grpc) :";
            $quotaCharge = (float)$text;
            $stmt = $connection->prepare($sql);
            $stmt->bind_param("dd", $text, $quotaCharge);
            $stmt->execute();
            $stmt->close();
            sendMessage($msg);
        }elseif($userInfo['step'] == "addNewPasarguardPlan"){
            // PasarGuard uses Users + Groups, not x-ui inbound rows. Do not ask for inbound/connection row.
            $npvProtocolSql = ((float)$text <= 0) ? "npv_lock" : "";
            if((float)$text <= 0){
                // Service volume stays 0 (= unlimited), but ask how much quota must be deducted from reseller/user quota.
                $stmt = $connection->prepare("UPDATE `server_plans` SET `volume`=?, `protocol`=?, `type`='pasarguard', `inbound_id`=0, `acount`=999999, `limitip`=0, `step`=154 WHERE `active`=0");
                $stmt->bind_param("ds", $text, $npvProtocolSql);
                $stmt->execute();
                $stmt->close();
                sendMessage("📦 این پلن نامحدود است و حجم سرویس 0 می‌ماند.

حالا بفرست از سهمیه گیگی فروشنده/کاربر چند گیگ کم شود؟

مثال: 100 یعنی هر فروش این پلن نامحدود، 100 گیگ از سهمیه کم کند.", $cancelKey);
            }else{
                $quotaCharge = (float)$text;
                $stmt = $connection->prepare("UPDATE `server_plans` SET `volume`=?, `quota_charge_volume`=?, `protocol`='', `type`='pasarguard', `inbound_id`=0, `acount`=999999, `limitip`=0, `step`=4 WHERE `active`=0");
                $stmt->bind_param("dd", $text, $quotaCharge);
                $stmt->execute();
                $stmt->close();
                sendMessage('🔻یه توضیح برای پلن پاسارگارد بنویس:');
            }
        }elseif($userInfo['step'] == "addNewRahgozarPlan" || $userInfo['step'] == "addNewMarzbanPlan"){
            $quotaCharge = (float)$text;
            $sql = ("UPDATE `server_plans` SET `volume`=?, `quota_charge_volume`=?, `type`='ws', `step`=4 WHERE `active`=0");
            $stmt = $connection->prepare($sql);
            $stmt->bind_param("dd", $text, $quotaCharge);
            $stmt->execute();
            $stmt->close();
            sendMessage('🔻یه توضیح برای پلن مورد نظرت بنویس:');
        }
    }
    if($step==154 and $text!=$buttonValues['cancel'] && $userInfo['step'] == "addNewPasarguardPlan"){
        if(!is_numeric($text) || (float)$text <= 0){
            sendMessage("لطفاً عدد حجم کسر از سهمیه را به گیگ و بزرگ‌تر از صفر بفرست.
مثال: 100", $cancelKey);
            exit();
        }
        $quotaCharge = (float)$text;
        $stmt = $connection->prepare("UPDATE `server_plans` SET `quota_charge_volume`=?, `step`=4 WHERE `active`=0");
        $stmt->bind_param("d", $quotaCharge);
        $stmt->execute();
        $stmt->close();
        sendMessage('✅ حجم کسر از سهمیه ذخیره شد. حالا یه توضیح برای پلن پاسارگارد بنویس:', $cancelKey);
    }
    if($step==55 and $text!=$buttonValues['cancel']){
        if($text != "tcp" && $text != "ws" && $text != "grpc"){
            sendMessage("لطفا فقط نوع (ws | tcp | grpc) را وارد کنید");
            exit();
        }
        $stmt = $connection->prepare("UPDATE `server_plans` SET `type`=?,`step`=4 WHERE `active`=0");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $stmt->close();


        $msg = '🔻یه توضیح برای پلن مورد نظرت بنویس:';
        sendMessage($msg,$cancelKey); 
    }
    
    if($step==4 and $text!=$buttonValues['cancel']){
        
        if($userInfo['step'] == "addNewPasarguardPlan"){
            $stmt = $connection->prepare("UPDATE `server_plans` SET `descr`=?, `active`=1,`step`=10 WHERE `step`=4");
            $stmt->bind_param("s", $text);
            $stmt->execute();
            $stmt->close();
            sendMessage('☑️ | پلن پاسارگارد با موفقیت ثبت شد',$removeKeyboard);
            sendMessage($mainValues['reached_main_menu'],getAdminKeys());
            setUser();
            exit();
        }
        
        if($userInfo['step'] == "addNewMarzbanPlan"){
            $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `active` = 0 AND `step` = 4");
            $stmt->execute();
            $serverId = $stmt->get_result()->fetch_assoc()['server_id'];
            $stmt->close();
        
            $hosts = getMarzbanHosts($serverId)->inbounds;
            $networkType = array();
            foreach($hosts as $key => $inbound){
                $networkType[] = [['text'=>$inbound->tag, 'callback_data'=>"planNetworkType{$inbound->protocol}*_*{$inbound->tag}"]];
            }
            $networkType = json_encode(['inline_keyboard'=>$networkType]);

            $stmt = $connection->prepare("UPDATE `server_plans` SET `descr`=?, `step` = 5 WHERE `step` = 4");
            sendMessage("لطفا نوع شبکه های این پلن را انتخاب کنید",$networkType);
        }
        else{
            $stmt = $connection->prepare("UPDATE `server_plans` SET `descr`=?, `active`=1,`step`=10 WHERE `step`=4");
            $imgtxt = '☑️ | پنل با موفقیت ثبت و ایجاد شد ( لذت ببرید ) ';
            
            sendMessage($imgtxt,$removeKeyboard);
            sendMessage($mainValues['reached_main_menu'],getAdminKeys());
            setUser();
        }
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $stmt->close();

    } 
    elseif($step == 5 and $text != $buttonValues['cancel'] && preg_match('/^planNetworkType(?<protocol>.+)\*_\*(?<tag>.*)/',$data,$match)){
        $saveBtn = "ذخیره ✅";
        if($markup[count($markup)-1][0]['text'] == $saveBtn) unset($markup[count($markup)-1]);

        foreach($markup as $key => $keyboard){
            if($keyboard[0]['callback_data'] == $data) $markup[$key][0]['text'] = $keyboard['0']['text'] == $match['tag'] . " ✅" ? $match['tag']:$match['tag'] . " ✅";
        }

        if(strstr(json_encode($markup,JSON_UNESCAPED_UNICODE), "✅") && !strstr(json_encode($markup,JSON_UNESCAPED_UNICODE), $saveBtn)){
            $markup[] = [['text'=>$saveBtn,'callback_data'=>"savePlanNetworkType"]];
        }
        $markup = json_encode(['inline_keyboard'=>array_values($markup)]);
        
        editKeys($markup);
    }
    elseif($step == 5 && $text != $buttonValues['cancel'] && $data == "savePlanNetworkType"){
        delMessage();
        $inbounds = array();
        $proxies = array();
        unset($markup[count($markup)-1]);

        foreach($markup as $key=>$value){
            $tag = trim(str_replace("✅", "", $value[0]['text'], $state));
            if($state > 0){
                preg_match('/^planNetworkType(?<protocol>.+)\*_\*(?<tag>.*)/',$value[0]['callback_data'],$info);
                $inbounds[$info['protocol']][] = $tag;
                $proxies[$info['protocol']] = array();
    
                if($info['protocol'] == "vless"){
                    $proxies["vless"] = ["flow" => ""];
                }
                elseif($info['protocol'] == "shadowsocks"){
                    $proxies["shadowsocks"] = ['method' => "chacha20-ietf-poly1305"];
                }
            }
        }
        
        $info = json_encode(['inbounds'=>$inbounds, 'proxies'=>$proxies]);
        $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_sni`=?, `active`=1,`step`=10 WHERE `step`=5");
        $stmt->bind_param("s", $info);
        $stmt->execute();
        $stmt->close();
        
        $imgtxt = '☑️ | پنل با موفقیت ثبت و ایجاد شد ( لذت ببرید ) ';
        sendMessage($imgtxt,$removeKeyboard);
        sendMessage($mainValues['reached_main_menu'],getAdminKeys());
        setUser();
    }
}
if($data == 'backplan' and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `active`=1");
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    $keyboard = [];
    while($cat = $res->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['title'];
        $keyboard[] = ['text' => "$title", 'callback_data' => "plansList$id"];
    }
    $keyboard = array_chunk($keyboard,2);
    $keyboard[] = [['text'=>"➖➖➖",'callback_data'=>"deltach"]];
    $keyboard[] = [['text'=>'➕ افزودن پلن اختصاصی و اشتراکی','callback_data'=>"addNewPlan"]];
    $keyboard[] = [
        ['text'=>'➕ افزودن پلن رهگذر','callback_data'=>"addNewRahgozarPlan"],
        ['text'=>"افزودن پلن مرزبان",'callback_data'=>"addNewMarzbanPlan"],
        ['text'=>"افزودن پلن پاسارگارد",'callback_data'=>"addNewPasarguardPlan"]
                    ];
    $keyboard[] = [['text'=>'➕ افزودن پلن حجمی','callback_data'=>"volumePlanSettings"],['text'=>'➕ افزودن پلن زمانی','callback_data'=>"dayPlanSettings"]];
    $keyboard[] = [['text'=>'🔁 مدیریت تمدید پاسارگارد','callback_data'=>'pgRenewManage']];
    $keyboard[] = [['text'=>'🕵️ کد مخفی','callback_data'=>'secretCodeManage']];
    $keyboard[] = [['text' => "➕ افزودن پلن دلخواه", 'callback_data' => "editCustomPlan"]];
    $keyboard[] = [['text' => "🚫 کاربران غیر فعال", 'callback_data' => "inactivePanels"]];
    $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]];

    $msg = ' ☑️ مدیریت پلن ها:';
    
    if(isset($data) and $data=='backplan') {
        smartSendOrEdit($message_id, $msg, json_encode(['inline_keyboard'=>$keyboard]));
    }else { sendAction('typing');
        sendmessage($msg, json_encode(['inline_keyboard'=>$keyboard]));
    }
    
    
    exit;
}
if(($data=="editCustomPlan" || preg_match('/^editCustom(gbPrice|dayPrice)/',$userInfo['step'],$match)) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(!isset($data)){
        if(is_numeric($text)){
            setSettings($match[1], $text);
            sendMessage($mainValues['saved_successfuly'],$removeKeyboard); 
        }else{
            sendMessage("فقط عدد ارسال کن");
            exit();
        }
    }
    $gbPrice=number_format($botState['gbPrice']??0) . " تومان";
    $dayPrice=number_format($botState['dayPrice']??0) . " تومان";
    
    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>$gbPrice,'callback_data'=>"editCustomgbPrice"],
            ['text'=>"هزینه هر گیگ",'callback_data'=>"deltach"]
            ],
        [
            ['text'=>$dayPrice,'callback_data'=>"editCustomdayPrice"],
            ['text'=>"هزینه هر روز",'callback_data'=>"deltach"]
            ],
        [
            ['text'=>$buttonValues['back_button'],'callback_data'=>"backplan"]
            ]
            
        ]]);
    if(!isset($data)){
        sendMessage("تنظیمات پلن دلخواه",$keys);
        setUser();
    }else{
        smartSendOrEdit($message_id,"تنظیمات پلن دلخواه",$keys);
    }
}
if(preg_match('/^editCustom(gbPrice|dayPrice)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    $title = $match[1] == "dayPrice"?"هر روز":"هر گیگ";
    sendMessage("لطفا هزینه " . $title . " را به تومان وارد کنید",$cancelKey);
    setUser($data);
}

// ---------- Secret plan code management ----------
if($data === 'secretCodeManage' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureServerPlansQuotaSchema();
    $stmt=$connection->prepare("SELECT `id`,`title`,`flag` FROM `server_info` WHERE `active`=1 ORDER BY `id` ASC");
    $stmt->execute(); $res=$stmt->get_result(); $stmt->close();
    $rows=[];
    while($srv=$res->fetch_assoc()){
        $sid=(int)$srv['id'];
        $label=trim((string)($srv['flag'] ?? '').' '.(string)$srv['title']);
        $rows[]=[['text'=>$label,'callback_data'=>'secretCodeServer'.$sid.'_0']];
    }
    if(empty($rows)) $rows[]=[['text'=>'سروری پیدا نشد','callback_data'=>'deltach']];
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>'backplan']];
    smartSendOrEdit($message_id,"🕵️ مدیریت کد مخفی\n\nسرور موردنظر را انتخاب کنید:",json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE));
    exit;
}
if(preg_match('/^secretCodeServer(\d+)_(\d+)$/',$data,$scm) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureServerPlansQuotaSchema();
    $sid=(int)$scm[1]; $page=max(0,(int)$scm[2]); $per=15; $offset=$page*$per;
    $stmt=$connection->prepare("SELECT `title` FROM `server_info` WHERE `id`=? LIMIT 1");
    $stmt->bind_param('i',$sid); $stmt->execute(); $srv=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$srv){ alert('سرور پیدا نشد',true); exit; }
    $stmt=$connection->prepare("SELECT COUNT(*) AS c FROM `server_plans` WHERE `server_id`=? AND `active`=1");
    $stmt->bind_param('i',$sid); $stmt->execute(); $count=(int)($stmt->get_result()->fetch_assoc()['c']??0); $stmt->close();
    $stmt=$connection->prepare("SELECT `id`,`title`,`volume`,`days`,`secret_code` FROM `server_plans` WHERE `server_id`=? AND `active`=1 ORDER BY `id` ASC LIMIT ? OFFSET ?");
    $stmt->bind_param('iii',$sid,$per,$offset); $stmt->execute(); $res=$stmt->get_result(); $stmt->close();
    $rows=[];
    while($p=$res->fetch_assoc()){
        $pid=(int)$p['id'];
        $code=trim((string)($p['secret_code']??''));
        $meta=[];
        if((float)($p['volume']??0)>0) $meta[]=(float)$p['volume'].'G';
        if((float)($p['days']??0)>0) $meta[]=(float)$p['days'].'D';
        $label=(string)$p['title'];
        if($meta) $label.=' • '.implode('/',$meta);
        if($code!=='') $label.=' 🔑 '.$code;
        $rows[]=[['text'=>$label,'callback_data'=>'secretCodePlan'.$pid.'_'.$page]];
    }
    if(empty($rows)) $rows[]=[['text'=>'پلن فعالی پیدا نشد','callback_data'=>'deltach']];
    $nav=[];
    if($page>0) $nav[]=['text'=>'⬅️ قبلی','callback_data'=>'secretCodeServer'.$sid.'_'.($page-1)];
    if(($page+1)*$per<$count) $nav[]=['text'=>'بعدی ➡️','callback_data'=>'secretCodeServer'.$sid.'_'.($page+1)];
    if($nav) $rows[]=$nav;
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>'secretCodeManage']];
    smartSendOrEdit($message_id,"🕵️ کد مخفی — ".htmlspecialchars((string)$srv['title'],ENT_QUOTES,'UTF-8')."\n\nروی پلن بزنید تا کدش را تعیین کنید.",json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE),'HTML');
    exit;
}
if(preg_match('/^secretCodePlan(\d+)_(\d+)$/',$data,$scm) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureServerPlansQuotaSchema();
    $pid=(int)$scm[1]; $page=(int)$scm[2];
    $stmt=$connection->prepare("SELECT sp.`id`,sp.`title`,sp.`volume`,sp.`days`,sp.`secret_code`,sp.`server_id`,si.`title` AS server_title FROM `server_plans` sp LEFT JOIN `server_info` si ON si.`id`=sp.`server_id` WHERE sp.`id`=? LIMIT 1");
    $stmt->bind_param('i',$pid); $stmt->execute(); $p=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$p){ alert('پلن پیدا نشد',true); exit; }
    $code=trim((string)($p['secret_code']??''));
    $codeText=$code!==''?'<code>'.htmlspecialchars($code,ENT_QUOTES,'UTF-8').'</code>':'تنظیم نشده';
    $txt="🕵️ کد مخفی پلن\n\n🖥 سرور: ".htmlspecialchars((string)$p['server_title'],ENT_QUOTES,'UTF-8')."\n📦 پلن: ".htmlspecialchars((string)$p['title'],ENT_QUOTES,'UTF-8')."\n📊 حجم: ".htmlspecialchars((string)$p['volume'],ENT_QUOTES,'UTF-8')." گیگ\n📅 روز: ".htmlspecialchars((string)$p['days'],ENT_QUOTES,'UTF-8')."\n🔑 کد فعلی: {$codeText}";
    $rows=[
        [['text'=>$code!==''?'✏️ تغییر کد مخفی':'➕ تعیین کد مخفی','callback_data'=>'secretCodeSet'.$pid.'_'.$page]]
    ];
    if($code!=='') $rows[]=[['text'=>'🗑 حذف کد مخفی','callback_data'=>'secretCodeClear'.$pid.'_'.$page]];
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>'secretCodeServer'.(int)$p['server_id'].'_'.$page]];
    smartSendOrEdit($message_id,$txt,json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE),'HTML');
    exit;
}
if(preg_match('/^secretCodeSet(\d+)_(\d+)$/',$data,$scm) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $pid=(int)$scm[1]; $page=(int)$scm[2];
    delMessage();
    sendMessage("🔑 کد مخفی این پلن را ارسال کنید.\n\nمثال: <code>10-30</code> یا <code>50-60</code>\n\nکد باید به شکل عدد-عدد باشد و فاصله نداشته باشد.",$cancelKey,'HTML');
    setUser('secretCodeSetValue_'.$pid.'_'.$page);
    exit;
}
if(preg_match('/^secretCodeSetValue_(\d+)_(\d+)$/',(string)($userInfo['step']??''),$scm) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureServerPlansQuotaSchema();
    $pid=(int)$scm[1]; $page=(int)$scm[2]; $code=trim((string)$text);
    if(!preg_match('/^\d{1,5}-\d{1,4}$/',$code)){
        sendMessage("❌ فرمت کد نامعتبر است.\n\nکد را مثل <code>10-30</code> یا <code>50-60</code> ارسال کنید.",$cancelKey,'HTML');
        exit;
    }
    $stmt=$connection->prepare("SELECT `id` FROM `server_plans` WHERE `secret_code`=? AND `id`<>? LIMIT 1");
    $stmt->bind_param('si',$code,$pid); $stmt->execute(); $dup=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if($dup){
        sendMessage("❌ این کد قبلاً برای یک پلن دیگر ثبت شده است.\nیک کد دیگر بفرستید.",$cancelKey);
        exit;
    }
    $stmt=$connection->prepare("UPDATE `server_plans` SET `secret_code`=? WHERE `id`=? LIMIT 1");
    $stmt->bind_param('si',$code,$pid); $stmt->execute(); $ok=$stmt->affected_rows>=0; $stmt->close();
    setUser();
    sendMessage("✅ کد مخفی <code>".htmlspecialchars($code,ENT_QUOTES,'UTF-8')."</code> برای پلن ذخیره شد.",$removeKeyboard,'HTML');
    $stmt=$connection->prepare("SELECT `server_id` FROM `server_plans` WHERE `id`=? LIMIT 1");
    $stmt->bind_param('i',$pid); $stmt->execute(); $sid=(int)($stmt->get_result()->fetch_assoc()['server_id']??0); $stmt->close();
    if($sid>0){
        $data='secretCodeServer'.$sid.'_'.$page;
        $stmt=$connection->prepare("SELECT `title` FROM `server_info` WHERE `id`=? LIMIT 1");
        $stmt->bind_param('i',$sid); $stmt->execute(); $srv=$stmt->get_result()->fetch_assoc(); $stmt->close();
        sendMessage("برای ادامه مدیریت کدهای مخفی وارد بخش مدیریت پلن‌ها شوید.");
    }
    exit;
}
if(preg_match('/^secretCodeClear(\d+)_(\d+)$/',$data,$scm) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureServerPlansQuotaSchema();
    $pid=(int)$scm[1]; $page=(int)$scm[2];
    $stmt=$connection->prepare("SELECT `server_id` FROM `server_plans` WHERE `id`=? LIMIT 1");
    $stmt->bind_param('i',$pid); $stmt->execute(); $p=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$p){ alert('پلن پیدا نشد',true); exit; }
    $stmt=$connection->prepare("UPDATE `server_plans` SET `secret_code`=NULL WHERE `id`=? LIMIT 1");
    $stmt->bind_param('i',$pid); $stmt->execute(); $stmt->close();
    alert('کد مخفی حذف شد ✅');
    $data='secretCodeServer'.(int)$p['server_id'].'_'.$page;
    // Render the updated plan list immediately.
    $sid=(int)$p['server_id']; $per=15; $offset=$page*$per;
    $stmt=$connection->prepare("SELECT COUNT(*) AS c FROM `server_plans` WHERE `server_id`=? AND `active`=1");
    $stmt->bind_param('i',$sid); $stmt->execute(); $count=(int)($stmt->get_result()->fetch_assoc()['c']??0); $stmt->close();
    $stmt=$connection->prepare("SELECT `id`,`title`,`volume`,`days`,`secret_code` FROM `server_plans` WHERE `server_id`=? AND `active`=1 ORDER BY `id` ASC LIMIT ? OFFSET ?");
    $stmt->bind_param('iii',$sid,$per,$offset); $stmt->execute(); $res=$stmt->get_result(); $stmt->close();
    $rows=[];
    while($pl=$res->fetch_assoc()){
        $label=(string)$pl['title'];
        $meta=[]; if((float)$pl['volume']>0)$meta[]=(float)$pl['volume'].'G'; if((float)$pl['days']>0)$meta[]=(float)$pl['days'].'D';
        if($meta)$label.=' • '.implode('/',$meta);
        if(trim((string)($pl['secret_code']??''))!=='')$label.=' 🔑 '.trim((string)$pl['secret_code']);
        $rows[]=[['text'=>$label,'callback_data'=>'secretCodePlan'.(int)$pl['id'].'_'.$page]];
    }
    $nav=[]; if($page>0)$nav[]=['text'=>'⬅️ قبلی','callback_data'=>'secretCodeServer'.$sid.'_'.($page-1)]; if(($page+1)*$per<$count)$nav[]=['text'=>'بعدی ➡️','callback_data'=>'secretCodeServer'.$sid.'_'.($page+1)]; if($nav)$rows[]=$nav;
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>'secretCodeManage']];
    smartSendOrEdit($message_id,"🕵️ کد مخفی\n\nکد پلن حذف شد.",json_encode(['inline_keyboard'=>$rows],JSON_UNESCAPED_UNICODE));
    exit;
}

if(preg_match('/plansList(\d+)/', $data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `server_id`=? ORDER BY`id` ASC");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    if($res->num_rows==0){
        alert("متاسفانه، هیچ پلنی براش انتخاب نکردی 😑");
        exit;
    }else {
        $keyboard = [];
        while($cat = $res->fetch_assoc()){
            $id = $cat['id'];
            $title = $cat['title'];
            $keyboard[] = ['text' => "#$id $title", 'callback_data' => "planDetails$id"];
        }
        $keyboard = array_chunk($keyboard,2);
        $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "backplan"],];
        $msg = ' ▫️ یه پلن رو انتخاب کن بریم برای ادیت:';
        smartSendOrEdit($message_id, $msg, json_encode(['inline_keyboard'=>$keyboard]), "HTML");
    }
    exit();
}
if(preg_match('/planDetails(\d+)/', $data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else smartSendOrEdit($message_id, "ویرایش تنظیمات پلن", $keys, "HTML");
}

if(preg_match('/^toggleFullRenewPlan(\d+)$/', $data, $match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    ensureServerPlansQuotaSchema();
    $planId = (int)$match[1];
    $stmt = $connection->prepare("SELECT sp.`show_full_renew`, sc.`type` AS server_type FROM `server_plans` sp LEFT JOIN `server_config` sc ON sc.`id`=sp.`server_id` WHERE sp.`id`=? LIMIT 1");
    $stmt->bind_param('i', $planId); $stmt->execute(); $planRow=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$planRow){ alert('پلن پیدا نشد', true); exit; }
    if(($planRow['server_type'] ?? '') !== 'pasarguard'){ alert('این گزینه فقط برای پلن پاسارگاد است', true); exit; }
    $newState = ((int)($planRow['show_full_renew'] ?? 1) === 1) ? 0 : 1;
    $stmt=$connection->prepare("UPDATE `server_plans` SET `show_full_renew`=? WHERE `id`=? LIMIT 1");
    $stmt->bind_param('ii',$newState,$planId); $stmt->execute(); $stmt->close();
    alert($newState ? 'این پلن در تمدید کلی نمایش داده می‌شود ✅' : 'این پلن از تمدید کلی مخفی شد ✅');
    smartSendOrEdit($message_id,'ویرایش تنظیمات پلن',getPlanDetailsKeys($planId),'HTML');
    exit;
}
if(preg_match('/^deltaplanacclist(\d+)/',$data,$match) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `status`=1 AND `fileid`=?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    if($res->num_rows == 0){
        alert('لیست خالی است');
        exit;
    }
    $txt = '';
    while($order = $res->fetch_assoc()){
		$suid = $order['userid'];
		$stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=?");
        $stmt->bind_param("i", $suid);
        $stmt->execute();
        $ures = $stmt->get_result()->fetch_assoc();
        $stmt->close();


        $date = $order['date'];
        $remark = $order['remark'];
        $date = jdate('Y-m-d H:i', $date);
        $uname = $ures['name'];
        $sold = " 🚀 ".$uname. " ($date)";
        $accid = $order['id'];
        $orderLink = json_decode($order['link'],true);
        $txt = "$sold \n  ☑️ $remark ";
        foreach($orderLink as $link){
            $txt .= $botState['configLinkState'] != "off"?"<code>".$link."</code> \n":"";
        }
        $txt .= "\n ❗ $channelLock \n";
        sendMessage($txt, null, "HTML");
    }
}

if(preg_match('/^editPgPlanGroup(\d+)$/',$data,$pgEditMatch) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $planId = (int)$pgEditMatch[1];
    $stmt = $connection->prepare("SELECT sp.*, sc.type AS server_type FROM `server_plans` sp JOIN `server_config` sc ON sp.server_id=sc.id WHERE sp.id=? LIMIT 1");
    $stmt->bind_param("i", $planId);
    $stmt->execute();
    $planInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if(!$planInfo || $planInfo['server_type'] != 'pasarguard'){
        alert("این گزینه فقط برای پلن‌های پاسارگارد است");
        exit;
    }

    $keys = pasarguardBuildGroupKeyboard((int)$planInfo['server_id'], $planId, 'updatePgPlanGroup');
    if($keys == null){
        alert("گروهی از پنل پاسارگارد دریافت نشد");
        exit;
    }
    smartSendOrEdit($message_id, "گروه جدید این پلن پاسارگارد را انتخاب کنید 👇\n\nاگر «همه گروه ها» را بزنید، کاربر ساخته‌شده به همه گروه‌های همین پنل اضافه می‌شود.", $keys, "HTML");
    exit;
}

if(preg_match('/^updatePgPlanGroup_(\d+)_(all_([0-9\-]+)|(\d+))$/',$data,$pgUpdateMatch) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $planId = (int)$pgUpdateMatch[1];
    $groupIds = [];
    if(!empty($pgUpdateMatch[3])){
        $groupIds = array_values(array_filter(array_map('intval', explode('-', $pgUpdateMatch[3]))));
    }elseif(!empty($pgUpdateMatch[4])){
        $groupIds = [(int)$pgUpdateMatch[4]];
    }

    $stmt = $connection->prepare("SELECT `custom_sni` FROM `server_plans` WHERE `id`=? LIMIT 1");
    $stmt->bind_param("i", $planId);
    $stmt->execute();
    $oldPlan = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $cfg = [];
    $oldCustom = trim((string)($oldPlan['custom_sni'] ?? ''));
    if($oldCustom !== '' && $oldCustom !== '/empty'){
        $decoded = json_decode($oldCustom, true);
        if(is_array($decoded)) $cfg = $decoded;
    }
    $cfg['group_ids'] = $groupIds;

    $newCustom = json_encode($cfg, JSON_UNESCAPED_UNICODE);
    $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_sni`=? WHERE `id`=?");
    $stmt->bind_param("si", $newCustom, $planId);
    $stmt->execute();
    $stmt->close();

    alert("گروه پلن با موفقیت تغییر کرد ✅");
    smartSendOrEdit($message_id, "ویرایش تنظیمات پلن", getPlanDetailsKeys($planId), "HTML");
    setUser();
    exit;
}

if(preg_match('/^deltaplandelete(\d+)/',$data,$match) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("DELETE FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    alert("پلن رو برات حذفش کردم ☹️☑️");
    
    smartSendOrEdit($message_id,"لطفا یکی از کلید های زیر را انتخاب کنید",getMainKeys());
}
if(preg_match('/^deltaplanname(\d+)/',$data) and ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🔅 یه اسم برا پلن جدید انتخاب کن:",$cancelKey);exit;
}
if(preg_match('/^deltaplanname(\d+)/',$userInfo['step'], $match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("UPDATE `server_plans` SET `title`=? WHERE `id`=?");
    $stmt->bind_param("si", $text, $match[1]);
    $stmt->execute();
    $stmt->close();

    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else sendMessage("ویرایش تنظیمات پلن", $keys);
}
if(preg_match('/^deltaplanslimit(\d+)/',$data) and ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🔅 ظرفیت جدید برای پلن انتخاب کن:",$cancelKey);exit;
}
if(preg_match('/^deltaplanslimit(\d+)/',$userInfo['step'], $match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("UPDATE `server_plans` SET `acount`=? WHERE `id`=?");
    $stmt->bind_param("ii", $text, $match[1]);
    $stmt->execute();
    $stmt->close();

    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else sendMessage("ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^deltaplansinobundid(\d+)/',$data) and ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🔅 سطر جدید برای پلن انتخاب کن:",$cancelKey);exit;
}
if(preg_match('/^deltaplansinobundid(\d+)/',$userInfo['step'], $match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    $stmt = $connection->prepare("UPDATE `server_plans` SET `inbound_id`=? WHERE `id`=?");
    $stmt->bind_param("ii", $text, $match[1]);
    $stmt->execute();
    $stmt->close();

    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else sendMessage("ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^deltaplaneditdes(\d+)/',$data) and ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🎯 توضیحاتت رو برام وارد کن:",$cancelKey);exit;
}
if(preg_match('/^deltaplaneditdes(\d+)/',$userInfo['step'], $match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    $stmt = $connection->prepare("UPDATE `server_plans` SET `descr`=? WHERE `id`=?");
    $stmt->bind_param("si", $text, $match[1]);
    $stmt->execute();
    $stmt->close();


    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else sendMessage("ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^editDestName(\d+)/',$data) and ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🎯 dest رو برام وارد کن:\nبرای حذف کردن متن /empty رو وارد کن",$cancelKey);exit;
}
if(preg_match('/^editDestName(\d+)/',$userInfo['step'], $match) && ($from_id == $admin || $userInfo['isAdmin'] == true) &&  $text != $buttonValues['cancel']){
    if($text == "/empty"){
        $stmt = $connection->prepare("UPDATE `server_plans` SET `dest` = NULL WHERE `id`=?");
        $stmt->bind_param("i", $match[1]);
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `dest`=? WHERE `id`=?");
        $stmt->bind_param("si", $text, $match[1]);
    }
    $stmt->execute();
    $stmt->close();


    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else sendMessage("ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^editSpiderX(\d+)/',$data) and ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🎯 spiderX رو برام وارد کن\nبرای حذف کردن متن /empty رو وارد کن",$cancelKey);exit;
}
if(preg_match('/^editSpiderX(\d+)/',$userInfo['step'], $match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if($text == "/empty"){
        $stmt = $connection->prepare("UPDATE `server_plans` SET `spiderX`=NULL WHERE `id`=?");
        $stmt->bind_param("s", $match[1]);
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `spiderX`=? WHERE `id`=?");
        $stmt->bind_param("si", $text, $match[1]);
    }
    $stmt->execute();
    $stmt->close();


    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else sendMessage("ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^editServerNames(\d+)/',$data) and ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🎯 serverNames رو به صورت زیر برام وارد کن:\n
`[
  \"yahoo.com\",
  \"www.yahoo.com\"
]`
    \n\nبرای حذف کردن متن /empty رو وارد کن",$cancelKey);exit;
}
if(preg_match('/^editServerNames(\d+)/',$userInfo['step'], $match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if($text == "/empty"){
        $stmt = $connection->prepare("UPDATE `server_plans` SET `serverNames`=NULL WHERE `id`=?");
        $stmt->bind_param("s", $match[1]);
    }else{
        $stmt = $connection->prepare("UPDATE `server_plans` SET `serverNames`=? WHERE `id`=?");
        $stmt->bind_param("si", $text, $match[1]);
    }
    $stmt->execute();
    $stmt->close();


    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    if($keys == null){
        alert("موردی یافت نشد");
        exit;
    }else sendMessage("ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^editFlow(\d+)/',$data, $match) and ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    $keys = json_encode(['inline_keyboard'=>[
        [['text'=>"None", 'callback_data'=>"editPFlow" . $match[1] . "_None"]],
        [['text'=>"xtls-rprx-vision", 'callback_data'=>"editPFlow" . $match[1] . "_xtls-rprx-vision"]],
        ]]);
    sendMessage("🎯 لطفا یکی از موارد زیر رو انتخاب کن",$keys);exit;
}
if(preg_match('/^editPFlow(\d+)_(.*)/',$data, $match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    $stmt = $connection->prepare("UPDATE `server_plans` SET `flow`=? WHERE `id`=?");
    $stmt->bind_param("si", $match[2], $match[1]);
    $stmt->execute();
    $stmt->close();

    alert("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    $keys = getPlanDetailsKeys($match[1]);
    smartSendOrEdit($message_id, "ویرایش تنظیمات پلن", $keys, "HTML");
}
if(preg_match('/^deltaplanrial(\d+)/',$data) and ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("🎯 شیطون قیمت و گرون کردی 😂 ، خب قیمت جدید و بزن ببینم :",$cancelKey);exit;
}
if(preg_match('/^deltaplanrial(\d+)/',$userInfo['step'], $match) && ($from_id == $admin || $userInfo['isAdmin'] == true)&& $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        $stmt = $connection->prepare("UPDATE `server_plans` SET `price`=? WHERE `id`=?");
        $stmt->bind_param("ii", $text, $match[1]);
        $stmt->execute();
        $stmt->close();

        sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
        setUser();
        
        $keys = getPlanDetailsKeys($match[1]);
        if($keys == null){
            alert("موردی یافت نشد");
            exit;
        }else sendMessage("ویرایش تنظیمات پلن", $keys, "HTML");
    }else{
        sendMessage("بهت میگم قیمت وارد کن برداشتی یه چیز دیگه نوشتی 🫤 ( عدد وارد کن ) عجبا");
    }
}
$isAgentSubscriptions = ($data === 'agentConfigsList' || preg_match('/^changeAgentOrder(\d+)$/',$data,$agentPageMatch));
$isMySubscriptions = ($data === 'mySubscriptions' || preg_match('/^changeOrdersPage(\d+)$/',$data,$myPageMatch));
if(($isAgentSubscriptions || $isMySubscriptions) && ($botState['sellState']=="on" || $from_id == $admin)){
    $servicesBack=empty($isChildBot)
        ? ['text'=>$buttonValues['back_button']??'🔙 بازگشت','callback_data'=>'deltaMyServices']
        : ['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu'];
    $results_per_page=15;
    $page=1;
    if($isAgentSubscriptions && !empty($agentPageMatch[1])) $page=max(1,(int)$agentPageMatch[1]);
    if($isMySubscriptions && !empty($myPageMatch[1])) $page=max(1,(int)$myPageMatch[1]);
    $agentCondition=$isAgentSubscriptions?'':' AND `agent_bought`=0';

    $stmt=$connection->prepare("SELECT COUNT(*) AS c FROM `orders_list` WHERE `userid`=? AND `status`=1{$agentCondition}");
    $stmt->bind_param('i',$from_id);
    $stmt->execute();
    $number_of_result=(int)($stmt->get_result()->fetch_assoc()['c'] ?? 0);
    $stmt->close();

    $number_of_page=max(1,(int)ceil($number_of_result/$results_per_page));
    if($page>$number_of_page) $page=$number_of_page;
    $offset=($page-1)*$results_per_page;

    $stmt=$connection->prepare("SELECT `id`,COALESCE(NULLIF(CONVERT(`delta_display_name` USING utf8mb4) COLLATE utf8mb4_unicode_ci,''),CONVERT(`remark` USING utf8mb4) COLLATE utf8mb4_unicode_ci) AS `remark` FROM `orders_list` WHERE `userid`=? AND `status`=1{$agentCondition} ORDER BY `id` DESC LIMIT ?,?");
    $stmt->bind_param('iii',$from_id,$offset,$results_per_page);
    $stmt->execute();
    $orders=$stmt->get_result();
    $stmt->close();

    $keyboard=[];
    while($cat=$orders->fetch_assoc()){
        $keyboard[]=[['text'=>(string)$cat['remark'],'callback_data'=>'orderDetails'.(int)$cat['id']]];
    }

    if($number_of_result===0){
        if($isMySubscriptions){
            $keyboard[]=[['text'=>'🗑 حذف اشتراک‌های تمام‌شده','callback_data'=>'myExpiredCleanupAsk']];
            $keyboard[]=[$servicesBack];
            smartSendOrEdit($message_id,"اشتراک فعالی در لیست شما نیست.\n\nدر صورت نیاز می‌توانید اشتراک‌های تمام‌شده را از لیست پاک کنید.",json_encode(['inline_keyboard'=>$keyboard],JSON_UNESCAPED_UNICODE));
        }else{
            alert($mainValues['you_dont_have_config']);
        }
        exit;
    }

    $nav=[];
    if($page>1) $nav[]=['text'=>'⬅️ قبلی','callback_data'=>($isAgentSubscriptions?'changeAgentOrder':'changeOrdersPage').($page-1)];
    if($page<$number_of_page) $nav[]=['text'=>'بعدی ➡️','callback_data'=>($isAgentSubscriptions?'changeAgentOrder':'changeOrdersPage').($page+1)];
    if($nav) $keyboard[]=$nav;

    if($isAgentSubscriptions){
        $keyboard[]=[['text'=>$buttonValues['search_agent_config'],'callback_data'=>'searchAgentConfig']];
    }else{
        $keyboard[]=[['text'=>$buttonValues['search_agent_config'],'callback_data'=>'searchMyConfig']];
        $keyboard[]=[['text'=>'🗑 حذف اشتراک‌های تمام‌شده','callback_data'=>'myExpiredCleanupAsk']];
    }
    $keyboard[]=[$servicesBack];

    $txt=$mainValues['select_one_to_show_detail']."\n\nصفحه {$page} از {$number_of_page} — هر صفحه ۱۵ اشتراک";
    smartSendOrEdit($message_id,$txt,json_encode(['inline_keyboard'=>$keyboard],JSON_UNESCAPED_UNICODE));
    exit;
}
if($data==='myExpiredCleanupAsk'){
    $kb=json_encode(['inline_keyboard'=>[
        [['text'=>'✅ تایید و حذف','callback_data'=>'myExpiredCleanupDo']],
        [['text'=>'❌ انصراف','callback_data'=>'mySubscriptions']]
    ]],JSON_UNESCAPED_UNICODE);
    smartSendOrEdit($message_id,"⚠️ تمامی اشتراک‌های غیرفعال و تمام‌شده شما از این لیست حذف می‌شوند.\n\nاین کار فقط رکورد آن‌ها را از لیست ربات پاک می‌کند. ادامه می‌دهید؟",$kb);
    exit;
}
if($data==='myExpiredCleanupDo'){
    $now=time();
    $nowMs=$now*1000;
    $filter=" WHERE `userid`=? AND `agent_bought`=0 AND (`status`<>1 OR COALESCE(`expired_warned_at`,0)>0 OR (COALESCE(`expire_date`,0)>0 AND ((`expire_date`<20000000000 AND `expire_date`<=?) OR (`expire_date`>=20000000000 AND `expire_date`<=?))))";
    $stmt=$connection->prepare("SELECT * FROM orders_list".$filter);
    $stmt->bind_param('iii',$from_id,$now,$nowMs);$stmt->execute();
    $rows=$stmt->get_result();$pending=[];
    while($row=$rows->fetch_assoc())$pending[]=$row;
    $stmt->close();
    $deleted=0;
    $quotaError=false;
    foreach($pending as $row){
        // Keep ledger adjustment next to the corresponding DELETE so a failed
        // later row cannot precharge unrelated orders.
        if(!deltaQuotaPreserveBeforeOrderRemoval($row)){$quotaError=true;break;}
        $id=(int)$row['id'];
        $st=$connection->prepare("DELETE FROM orders_list WHERE id=? AND userid=?");
        $st->bind_param('ii',$id,$from_id);
        $ok=$st->execute();
        $n=$st->affected_rows;
        $st->close();
        if(!$ok){$quotaError=true;break;}
        $deleted += max(0,(int)$n);
    }
    if($quotaError)error_log('Expired cleanup stopped because quota ledger or deletion failed for user '.(int)$from_id);
    $kb=json_encode(['inline_keyboard'=>[
        [['text'=>'📋 بازگشت به سرویس‌های من','callback_data'=>'mySubscriptions']],
        [['text'=>$buttonValues['back_to_main'],'callback_data'=>'mainMenu']]
    ]],JSON_UNESCAPED_UNICODE);
    smartSendOrEdit($message_id,($quotaError?"⚠️ پاکسازی به دلیل خطای ثبت سهمیه متوقف شد.\n\n":"✅ ")."تعداد {$deleted} اشتراک تمام‌شده از لیست شما حذف شد.",$kb);
    exit;
}
if($data=="searchAgentConfig" || $data == "searchMyConfig" || $data=="searchUsersConfig"){
    delMessage();
    sendMessage($mainValues['send_config_remark'],$cancelKey);
    setUser($data);
}
if(($userInfo['step'] == "searchAgentConfig" || $userInfo['step'] == "searchMyConfig") && $text != $buttonValues['cancel']){
    sendMessage($mainValues['please_wait_message'], $removeKeyboard);
    if($userInfo['step'] == "searchMyConfig") $condition = "AND `agent_bought` = 0";
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `userid` = ? AND CONCAT_WS(' ',CONVERT(`remark` USING utf8mb4) COLLATE utf8mb4_unicode_ci,CONVERT(`delta_display_name` USING utf8mb4) COLLATE utf8mb4_unicode_ci) LIKE CONVERT(CONCAT('%', ?, '%') USING utf8mb4) COLLATE utf8mb4_unicode_ci $condition");
    $stmt->bind_param("is", $from_id, $text);
    $stmt->execute();
    $orderId = $stmt->get_result()->fetch_assoc()['id'];
    $stmt->close();
    
    $keys = getOrderDetailKeys($from_id, $orderId);
    if($keys == null) sendMessage($mainValues['no_order_found']); 
    else {
        sendMessage($keys['msg'], $keys['keyboard'], "HTML");
        setUser();
    }
}
if((($userInfo['step'] == "searchUsersConfig" && $text != $buttonValues['cancel']) || preg_match('/^userOrderDetails(\d+)_(\d+)/',$data,$match)) && deltaSvcIsAdmin()){
    if(isset($data)){
        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
        $stmt->bind_param("i", $match[1]);
    }
    else{
        sendMessage($mainValues['please_wait_message'], $removeKeyboard); 
        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE CONCAT_WS(' ',CONVERT(`remark` USING utf8mb4) COLLATE utf8mb4_unicode_ci,CONVERT(`delta_display_name` USING utf8mb4) COLLATE utf8mb4_unicode_ci) LIKE CONVERT(CONCAT('%', ?, '%') USING utf8mb4) COLLATE utf8mb4_unicode_ci");
        $stmt->bind_param("s", $text);
    }
    $stmt->execute();
    $orderInfo = $stmt->get_result();
    $stmt->close();
    

    if($orderInfo->num_rows == 0) sendMessage($mainValues['no_order_found']); 
    else {
        $orderId = $orderInfo->fetch_assoc()['id'];
        $keys = getUserOrderDetailKeys($orderId, isset($data)?$match[2]:0);
        if($keys == null) sendMessage($mainValues['no_order_found']); 
        else{
            if(!isset($data)) sendMessage($keys['msg'], $keys['keyboard'], "HTML");
            else smartSendOrEdit($message_id, $keys['msg'], $keys['keyboard'], "HTML");
            setUser();
        }
    }
}

// ---------------- Service transfer actions (added)
if(preg_match('/^transferMyOrder(\d+)$/', $data, $match)){
    if(($botState['serviceTransferState'] ?? 'on') != 'on'){
        alert('انتقال سرویس فعلاً توسط مدیریت غیرفعال است.', true);
        exit;
    }
    $oid = (int)$match[1];
    $stmt = $connection->prepare("SELECT `id` FROM `orders_list` WHERE `id`=? AND `userid`=? AND `status`=1 LIMIT 1");
    $stmt->bind_param('ii', $oid, $from_id);
    $stmt->execute();
    $ok = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    if(!$ok){ alert($mainValues['no_order_found']); exit; }
    delMessage();
    sendMessage("آیدی عددی کاربری که میخوای این سرویس بهش منتقل بشه رو ارسال کن:", $cancelKey);
    setUser('transferMyOrder' . $oid);
    exit;
}
if(preg_match('/^transferMyOrder(\d+)$/', $userInfo['step'] ?? '', $match) && $text != $buttonValues['cancel']){
    if(($botState['serviceTransferState'] ?? 'on') != 'on'){
        sendMessage('انتقال سرویس فعلاً توسط مدیریت غیرفعال است.', $removeKeyboard);
        setUser();
        exit;
    }
    if(!is_numeric($text)){ sendMessage($mainValues['send_only_number']); exit; }
    $oid = (int)$match[1];
    $toUid = (int)$text;
    if($toUid == $from_id){ sendMessage('این سرویس همین الان برای خودت است.'); exit; }
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=? AND `userid`=? AND `status`=1 LIMIT 1");
    $stmt->bind_param('ii', $oid, $from_id);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$order){ sendMessage($mainValues['no_order_found'], $removeKeyboard); setUser(); exit; }
    $stmt = $connection->prepare("SELECT `userid`,`name`,`username` FROM `users` WHERE `userid`=? LIMIT 1");
    $stmt->bind_param('i', $toUid);
    $stmt->execute();
    $receiver = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$receiver){ sendMessage($mainValues['user_not_found']); exit; }
    $remark = (string)$order['remark'];
    $confirmKeys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>'✅ آره، منتقل کن','callback_data'=>"confirmTransferMyOrder{$oid}_{$toUid}"],
            ['text'=>'❌ نه، منصرف شدم','callback_data'=>'cancelTransferMyOrder']
        ]
    ]], 488);
    sendMessage("⚠️ از انتقال سرویس <code>" . htmlspecialchars($remark, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code> به کاربر <code>{$toUid}</code> مطمئنی؟\n\nاین کار غیر قابل بازگشت است.", $confirmKeys, 'HTML');
    setUser('confirmTransferMyOrder' . $oid . '_' . $toUid);
    exit;
}
if($data == 'cancelTransferMyOrder'){
    delMessage();
    sendMessage('❌ انتقال سرویس لغو شد.', $removeKeyboard);
    sendMessage($mainValues['reached_main_menu'], getMainKeys());
    setUser();
    exit;
}
if(preg_match('/^confirmTransferMyOrder(\d+)_(\d+)$/', $data, $match)){
    if(($botState['serviceTransferState'] ?? 'on') != 'on'){
        alert('انتقال سرویس فعلاً توسط مدیریت غیرفعال است.', true);
        setUser();
        exit;
    }
    $oid = (int)$match[1];
    $toUid = (int)$match[2];
    $expectedStep = 'confirmTransferMyOrder' . $oid . '_' . $toUid;
    if(($userInfo['step'] ?? '') !== $expectedStep){ alert('درخواست انتقال منقضی شده است.', true); exit; }
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=? AND `userid`=? AND `status`=1 LIMIT 1");
    $stmt->bind_param('ii', $oid, $from_id);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$order){ alert($mainValues['no_order_found'], true); setUser(); exit; }
    $stmt = $connection->prepare("SELECT `userid`,`name`,`username` FROM `users` WHERE `userid`=? LIMIT 1");
    $stmt->bind_param('i', $toUid);
    $stmt->execute();
    $receiver = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$receiver){ alert($mainValues['user_not_found'], true); exit; }
    $stmt = $connection->prepare("UPDATE `orders_list` SET `userid`=? WHERE `id`=? AND `userid`=?");
    $stmt->bind_param('iii', $toUid, $oid, $from_id);
    $stmt->execute();
    $stmt->close();
    $remark = (string)$order['remark'];
    $now = jdate('Y-m-d H:i:s', time());
    delMessage();
    sendMessage("✅ سرویس <code>" . htmlspecialchars($remark, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code> با موفقیت منتقل شد.", $removeKeyboard, 'HTML');
    sendMessage($mainValues['reached_main_menu'], getMainKeys());
    sendMessage("🎁 شما یک سرویس دریافت کرده‌اید.\n\n🔮 نام سرویس: <code>" . htmlspecialchars($remark, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\nاز بخش سرویس‌های من می‌توانید آن را ببینید.", null, 'HTML', $toUid);
    $report = "🔁 گزارش انتقال سرویس\n\n📅 تاریخ: <code>{$now}</code>\n\n👤 انتقال‌دهنده:\n" . deltaUserShortInfo($from_id) . "\n\n🎁 گیرنده:\n" . deltaUserShortInfo($toUid) . "\n\n🔮 سرویس: <code>" . htmlspecialchars($remark, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n🆔 Order ID: <code>{$oid}</code>";
    sendToAdmins($report, null, 'HTML');
    setUser();
    exit;
}
if(preg_match('/^adminTransferOrder(\d+)$/', $data, $match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("آیدی عددی کاربر گیرنده را ارسال کنید تا این سرویس به او منتقل شود:", $cancelKey);
    setUser('adminTransferOrder' . (int)$match[1]);
    exit;
}
if(preg_match('/^adminTransferOrder(\d+)$/', $userInfo['step'] ?? '', $match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(!is_numeric($text)){ sendMessage($mainValues['send_only_number']); exit; }
    $oid = (int)$match[1];
    $toUid = (int)$text;
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=? LIMIT 1");
    $stmt->bind_param('i', $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$order){ sendMessage($mainValues['no_order_found'], $removeKeyboard); setUser(); exit; }
    $fromUid = (int)$order['userid'];
    $stmt = $connection->prepare("SELECT `userid` FROM `users` WHERE `userid`=? LIMIT 1");
    $stmt->bind_param('i', $toUid);
    $stmt->execute();
    $receiverExists = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    if(!$receiverExists){ sendMessage($mainValues['user_not_found']); exit; }
    $stmt = $connection->prepare("UPDATE `orders_list` SET `userid`=? WHERE `id`=?");
    $stmt->bind_param('ii', $toUid, $oid);
    $stmt->execute();
    $stmt->close();
    $remark = (string)$order['remark'];
    $now = jdate('Y-m-d H:i:s', time());
    sendMessage("✅ انتقال انجام شد.", $removeKeyboard);
    sendMessage("🎁 شما یک سرویس دریافت کرده‌اید.\n\n🔮 نام سرویس: <code>" . htmlspecialchars($remark, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\nاز بخش سرویس‌های من می‌توانید آن را ببینید.", null, 'HTML', $toUid);
    $report = "🔁 انتقال سرویس توسط مدیر\n\n📅 تاریخ: <code>{$now}</code>\n👨‍💼 مدیر: <code>{$from_id}</code>\n\nاز کاربر:\n" . deltaUserShortInfo($fromUid) . "\n\nبه کاربر:\n" . deltaUserShortInfo($toUid) . "\n\n🔮 سرویس: <code>" . htmlspecialchars($remark, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n🆔 Order ID: <code>{$oid}</code>";
    sendToAdmins($report, null, 'HTML');
    setUser();
    sendMessage($mainValues['reached_main_menu'], getMainKeys());
    exit;
}

if(preg_match('/^orderDetails(\d+)(_|)(?<offset>\d+|)/', $data, $match) && ($botState['sellState']=="on" || ($from_id == $admin || $userInfo['isAdmin'] == true))){
    $keys = getOrderDetailKeys($from_id, $match[1], !empty($match['offset'])?$match['offset']:0);
    if($keys == null){
        alert($mainValues['no_order_found']);exit;
    }else smartSendOrEdit($message_id, $keys['msg'], $keys['keyboard'], "HTML");
}
if(preg_match('/^sendNpvOrderFile(\d+)$/', $data, $match) && ($botState['sellState']=="on" || ($from_id == $admin || $userInfo['isAdmin'] == true))){
    $oid = (int)$match[1];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=? AND `userid`=? AND `status`=1 LIMIT 1");
    $stmt->bind_param("ii", $oid, $from_id);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$order){ alert($mainValues['no_order_found']); exit; }

    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? LIMIT 1");
    $stmt->bind_param("i", $order['fileid']);
    $stmt->execute();
    $plan = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!function_exists('npvPlanIsLockedPasarguard') || !npvPlanIsLockedPasarguard($plan)){ alert('این سرویس فایل NapsternetV ندارد.'); exit; }

    $remarkRaw = (string)$order['remark'];
    $safeRemark = htmlspecialchars($remarkRaw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $expire = jdate('Y-m-d H:i', (int)$order['expire_date']);
    $caption = function_exists('npvBuildDeliveryCaption') ? npvBuildDeliveryCaption($safeRemark, $expire) : ('✅ سفارش نامحدود شما آماده شد.');

    $publicKey = function_exists('npvGetSavedPublicKeyForRemark') ? npvGetSavedPublicKeyForRemark($remarkRaw) : '';
    if($publicKey === ''){
        sendMessage('🔑 برای دریافت فایل سازگار با نسخهٔ جدید NPV Tunnel، از More ← My Public Key روی Public Key بزنید و آن را اینجا ارسال کنید. Private Key را ارسال نکنید.', $cancelKey);
        setUser('npvPublicKeyForOrder' . $oid);
        exit;
    }

    $subLink = trim((string)($order['token'] ?? ''));
    if($subLink === ''){
        $links = json_decode((string)($order['link'] ?? ''), true);
        if(is_array($links) && !empty($links[0])) $subLink = trim((string)$links[0]);
    }
    if($subLink === ''){
        sendMessage('⚠️ لینک اشتراک این سرویس برای ساخت فایل پیدا نشد. لطفاً به پشتیبانی پیام بدهید.');
        exit;
    }

    $genError = '';
    $filePath = function_exists('npvCreateLockedSubFile') ? npvCreateLockedSubFile($subLink, $publicKey, $remarkRaw, $genError) : false;
    if(!$filePath || !file_exists($filePath)){
        sendMessage('⚠️ ساخت فایل خودکار انجام نشد. درخواست شما به مدیر اطلاع داده شد؛ لطفاً منتظر آماده شدن فایل باشید.');
        sendToAdmins('🔐 درخواست بازسازی فایل NPVS برای سفارش <code>' . $oid . '</code>، کاربر <code>' . (int)$from_id . '</code>، سرویس <code>' . $safeRemark . '</code>، Public Key: <code>' . htmlspecialchars($publicKey, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>، لینک: <code>' . htmlspecialchars($subLink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>، خطا: <code>' . htmlspecialchars($genError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>', null, 'HTML');
        exit;
    }

    $sent = function_exists('npvSendLockedSubDocument') ? npvSendLockedSubDocument($from_id, $filePath, $caption) : sendDocument($filePath, $caption, null, 'HTML', $from_id);
    if(function_exists('npvDeleteTempLockedFile')) npvDeleteTempLockedFile($filePath);
    if($sent && (!is_object($sent) || !isset($sent->ok) || $sent->ok)) alert('فایل مجدد ارسال شد ✅');
    else sendMessage('⚠️ ارسال فایل انجام نشد. لطفاً به پشتیبانی پیام بدهید.');
    exit;
}
if($data=="cantEditGrpc"){
    alert("نوعیت این کانفیگ رو تغییر داده نمیتونید!");
    exit();
}
if(preg_match('/^changeCustomPort(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("لطفا پورت مورد نظر خود را وارد کنید\nبرای حذف پورت دلخواه عدد 0 را وارد کنید", $cancelKey);
    setUser($data);
}
if(preg_match('/^changeCustomPort(\d+)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_port`= ? WHERE `id` = ?");
        $stmt->bind_param("ii", $text, $match[1]);
        $stmt->execute();
        $stmt->close();  
        sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
         
        sendMessage("ویرایش تنظیمات پلن", getPlanDetailsKeys($match[1]));
        setUser();
    }else sendMessage($mainValues['send_only_number']);
}
if(preg_match('/^changeCustomSni(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("لطفا sni مورد نظر خود را وارد کنید\nبرای حذف متن /empty را وارد کنید", $cancelKey);
    setUser($data);
}
if(preg_match('/^changeCustomSni(\d+)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if($text == "/empty"){
        $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_sni`= NULL WHERE `id` = ?");
        $stmt->bind_param("i", $match[1]);
    }
    else {
        $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_sni`= ? WHERE `id` = ?");
        $stmt->bind_param("si", $text, $match[1]);
    }
    $stmt->execute();
    $stmt->close();  
    sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
     
    sendMessage("ویرایش تنظیمات پلن", getPlanDetailsKeys($match[1]));
    setUser();
}
if(preg_match('/^changeCustomPath(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("UPDATE `server_plans` SET `custom_path` = IF(`custom_path` = 1, 0, 1) WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    
    editKeys(getPlanDetailsKeys($match[1]));
}
if(preg_match('/changeNetworkType(\d+)_(\d+)/', $data, $match)){
    $fid = $match[1];
    $oid = $match[2];
    
	$stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? AND `active`=1"); 
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();


	if($respd){
		$respd = $respd->fetch_assoc(); 
		$stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
        $stmt->bind_param("i", $respd['catid']);
        $stmt->execute();
        $cadquery = $stmt->get_result();
        $stmt->close();


		if($cadquery) {
			$catname = $cadquery->fetch_assoc()['title'];
			$name = $catname." ".$respd['title'];
		}else $name = "$oid";
		
	}else $name = "$oid";

    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();


    $date = jdate("Y-m-d H:i",$order['date']);
    $expire_date = jdate("Y-m-d H:i",$order['expire_date']);
    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    $acc_link = $order['link'];
    $protocol = $order['protocol'];
    $server_id = $order['server_id'];
    $price = $order['amount'];
    
    $response = getJson($server_id)->obj;
    foreach($response as $row){
        $clients = xuiDecodeField($row->settings)->clients;
        if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
            $total = $row->total;
            $up = $row->up;
            $down = $row->down;
            $port = $row->port;
            $netType = xuiDecodeField($row->streamSettings)->network; 
            $security = xuiDecodeField($row->streamSettings)->security;
            $netType = ($netType == 'tcp') ? 'ws' : 'tcp';
        break;
        }
    }

    if($protocol == 'trojan') $netType = 'tcp';

    $update_response = editInbound($server_id, $uuid, $uuid, $protocol, $netType);
    $vraylink = getConnectionLink($server_id, $uuid, $protocol, $remark, $port, $netType);

    $vray_link = json_encode($vraylink);
    $stmt = $connection->prepare("UPDATE `orders_list` SET `protocol`=?,`link`=? WHERE `id`=?");
    $stmt->bind_param("ssi", $protocol, $vray_link, $oid);
    $stmt->execute();
    $stmt->close();
    
    $keys = getOrderDetailKeys($from_id, $oid);
    smartSendOrEdit($message_id, $keys['msg'], $keys['keyboard'], "HTML");
}
if($data=="changeProtocolIsDisable"){
    alert("تغییر پروتکل غیر فعال است");
}
if(preg_match('/updateConfigConnectionLink(\d+)/', $data,$match)){
    alert($mainValues['please_wait_message']);
    $oid = $match[1];

    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();


    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    $inboundId = $order['inbound_id'];
    $server_id = $order['server_id'];
    $file_id = $order['fileid'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $file_id);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();

    $rahgozar = $order['rahgozar'];
    $customPath = $file_detail['custom_path'];
    $customPort = $file_detail['custom_port'];
    $customSni = $file_detail['custom_sni'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_config = $stmt->get_result()->fetch_assoc();
    $serverType = $server_config['type'];
    $netType = $file_detail['type'];
    $protocol = $file_detail['protocol'];
    $security = $server_config['security'];
    
    if($serverType == "marzban" || $serverType == "pasarguard"){
        $info = getMarzbanUser($server_id, $remark);
        $vraylink = $info->links;
    }else{
        $response = getJson($server_id)->obj;
        if($inboundId == 0){
            foreach($response as $row){
                $clients = xuiDecodeField($row->settings)->clients;
                if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
                    $inboundRemark = $row->remark;
                    $iId = $row->id;
                    $port = $row->port;
                    $protocol = $row->protocol;
                    $netType = xuiDecodeField($row->streamSettings)->network;
                    break;
                }
            }
        }else{
            foreach($response as $row){
                if($row->id == $inboundId) {
                    $iId = $row->id;
                    $inboundRemark = $row->remark;
                    $port = $row->port;
                    $protocol = $row->protocol;
                    $netType = xuiDecodeField($row->streamSettings)->network;
                    break;
                }
            }
        }
    
        if($botState['updateConnectionState'] == "robot"){
            updateConfig($server_id, $iId, $protocol, $netType, $security, $rahgozar);
        }
        $vraylink = getConnectionLink($server_id, $uuid, $protocol, $remark, $port, $netType, $inboundId, $rahgozar, $customPath, $customPort, $customSni);
        
    }
    $vray_link = json_encode($vraylink);
    $stmt = $connection->prepare("UPDATE `orders_list` SET `link`=? WHERE `id`=?");
    $stmt->bind_param("si", $vray_link, $oid);
    $stmt->execute();
    $stmt->close();
    $keys = getOrderDetailKeys($from_id, $oid);
    smartSendOrEdit($message_id, $keys['msg'], $keys['keyboard'],"HTML");
}
if(preg_match('/changAccountConnectionLink(\d+)/', $data,$match)){
    alert($mainValues['please_wait_message']);
    $oid = (int)$match[1];

    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$order){
        sendMessage("❌ سفارش/کانفیگ پیدا نشد.", null, null, $from_id);
        return;
    }

    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    $inboundId = (int)$order['inbound_id'];
    $server_id = (int)$order['server_id'];
    $rahgozar = $order['rahgozar'];
    $file_id = (int)$order['fileid'];

    $customPath = $customPort = $customSni = '';
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $file_id);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if($file_detail){
        $customPath = $file_detail['custom_path'] ?? '';
        $customPort = $file_detail['custom_port'] ?? '';
        $customSni = $file_detail['custom_sni'] ?? '';
    }

    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$server_info){
        sendMessage("❌ اطلاعات سرور این کانفیگ پیدا نشد.", null, null, $from_id);
        return;
    }

    $serverType = $server_info['type'];
    $newUuid = null;
    $newToken = null;
    $vraylink = [];

    if($serverType == "marzban" || $serverType == "pasarguard"){
        $res = renewMarzbanUUID($server_id, $remark);
        if(!is_object($res) || (isset($res->success) && $res->success === false) || isset($res->detail)){
            $err = is_object($res) && isset($res->msg) ? $res->msg : (is_object($res) && isset($res->detail) ? $res->detail : 'پاسخ نامعتبر از مرزبان');
            sendMessage("❌ تغییر لینک انجام نشد.\n" . $err, null, null, $from_id);
            return;
        }
        $panelPayload = xuiPreparePanelOrderPayload($server_id, $server_info['panel_url'] ?? '', $serverType, $res, $remark, $inboundId);
        $vraylink = $panelPayload['links'];
        $newToken = $panelPayload['token'];
        $newUuid = $panelPayload['uuid'];
        if(empty($newToken)){
            sendMessage("❌ پنل لینک ساب جدید برنگرداند.", null, null, $from_id);
            return;
        }
    }else{
        $foundInfo = deltaFindXuiClientInPanel($server_id, $inboundId, $uuid, $remark);
        if(!$foundInfo){
            sendMessage("❌ کانفیگ داخل پنل پیدا نشد؛ ممکن است UUID/remark دیتابیس با پنل یکی نباشد.", null, null, $from_id);
            return;
        }
        $row = $foundInfo['row'];
        if($inboundId == 0) $inboundId = (int)$row->id;
        $port = $row->port;
        $protocol = $row->protocol;
        $netType = xuiDecodeField($row->streamSettings)->network;
        $update_response = deltaXuiRenewClientDirect($order);
        if(!is_object($update_response) || empty($update_response->success)){
            $err = is_object($update_response) && isset($update_response->msg) ? $update_response->msg : 'پاسخ نامعتبر یا ناموفق از پنل';
            sendMessage("❌ تغییر لینک انجام نشد.\n" . $err, null, null, $from_id);
            return;
        }
        if(empty($update_response->newUuid)){
            sendMessage("❌ پنل UUID جدید برنگرداند؛ عملیات لغو شد.", null, null, $from_id);
            return;
        }
        $newUuid = $update_response->newUuid;
        $vraylink = getConnectionLink($server_id, $newUuid, $protocol, $remark, $port, $netType, $inboundId, $rahgozar, $customPath, $customPort, $customSni);
        $newToken = RandomString(30);
    }
    $vray_link = json_encode($vraylink);
    $stmt = $connection->prepare("UPDATE `orders_list` SET `link`=?, `uuid` = ?, `token` = ? WHERE `id`=?");
    $stmt->bind_param("sssi", $vray_link, $newUuid, $newToken, $oid);
    $stmt->execute();
    $stmt->close();

    $keys = getOrderDetailKeys($from_id, $oid);
    if($keys == null && ($from_id == $admin || $userInfo['isAdmin'] == true)) $keys = getUserOrderDetailKeys($oid, 0);
    if($keys != null) smartSendOrEdit($message_id, $keys['msg'], $keys['keyboard'],"HTML");

    $freshConfigLinks = xuiNormalizeConfigLinks($vraylink);
    $freshSubLink = '';
    if($serverType == 'marzban' || $serverType == 'pasarguard'){
        $freshSubLink = xuiBuildPanelSubLink($server_info['panel_url'] ?? '', '/sub/' . $newToken, xuiGetServerSubBaseUrl($server_id, $server_info['panel_url'] ?? ''));
    }else{
        $freshSubLink = xuiGetClientSubLink($server_id, $inboundId, $newUuid, $remark);
    }
    $freshText = "✅ لینک کانفیگ/ساب با موفقیت تغییر کرد\n\n";
    if(!empty($freshSubLink)) $freshText .= "🌐 subscription:\n<pre>" . htmlspecialchars($freshSubLink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</pre>\n\n";
    if(!empty($freshConfigLinks)){
        $freshText .= "💝 config:\n";
        foreach($freshConfigLinks as $ln){
            $freshText .= "<code>" . htmlspecialchars($ln, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n";
        }
    }
    $freshMarkup = xuiBuildOrderCopyButtons($freshConfigLinks, $freshSubLink, 'managePanel', $newUuid);
    $res = sendMessage($freshText, $freshMarkup, 'HTML', $from_id);
    if(!is_object($res) || empty($res->ok)){
        sendMessage($freshText, xuiBuildOrderFallbackButtons($freshConfigLinks, $freshSubLink, 'managePanel', $newUuid), 'HTML', $from_id);
    }
}
if(preg_match('/changeUserConfigState(\d+)/', $data,$match)){
    alert($mainValues['please_wait_message']);
    $oid = (int)$match[1];

    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$order){
        sendMessage("❌ سفارش/کانفیگ پیدا نشد.", null, null, $from_id);
        return;
    }

    $uuid = $order['uuid']??"0";
    $inboundId = (int)$order['inbound_id'];
    $server_id = (int)$order['server_id'];
    $remark = $order['remark'];

    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$server_info){
        sendMessage("❌ اطلاعات سرور این کانفیگ پیدا نشد.", null, null, $from_id);
        return;
    }
    $serverType = $server_info['type'];

    if($inboundId == 0){
        if($serverType == "marzban" || $serverType == "pasarguard") $update_response = changeMarzbanState($server_id, $remark);
        else $update_response = changeInboundState($server_id, $uuid);
    }else{
        $update_response = changeClientState($server_id, $inboundId, $uuid);
    }

    if(!is_object($update_response)){
        sendMessage("❌ عملیات انجام نشد؛ کانفیگ داخل پنل پیدا نشد یا پنل پاسخ نامعتبر داد.", null, null, $from_id);
        return;
    }
    if(!empty($update_response->success)){
        alert("✅ انجام شد");
        $keys = getOrderDetailKeys($from_id, $oid);
        if($keys == null && ($from_id == $admin || $userInfo['isAdmin'] == true)) $keys = getUserOrderDetailKeys($oid, 0);
        if($keys != null) smartSendOrEdit($message_id, $keys['msg'], $keys['keyboard'], "HTML");
        else sendMessage("✅ عملیات انجام شد.", null, null, $from_id);
    }else{
        $err = isset($update_response->msg) ? $update_response->msg : 'پاسخ ناموفق از پنل';
        sendMessage("❌ عملیات مورد نظر با مشکل روبرو شد\n" . $err, null, null, $from_id);
    }
}
if(preg_match('/changeAccProtocol(\d+)_(\d+)_(.*)/', $data,$match)){
    $fid = $match[1];
    $oid = $match[2];
    $protocol = $match[3];

	$stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? AND `active`=1"); 
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();


	if($respd){
		$respd = $respd->fetch_assoc(); 
		$stmt= $connection->prepare("SELECT * FROM `server_categories` WHERE `id`=?");
        $stmt->bind_param("i", $respd['catid']);
        $stmt->execute();
        $cadquery = $stmt->get_result();
        $stmt->close();


		if($cadquery) {
			$catname = $cadquery->fetch_assoc()['title'];
			$name = $catname." ".$respd['title'];
		}else $name = "$id";
		
	}else $name = "$id";

    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();


    $date = jdate("Y-m-d H:i",$order['date']);
    $expire_date = jdate("Y-m-d H:i",$order['expire_date']);
    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    $acc_link = $order['link'];
    $server_id = $order['server_id'];
    $price = $order['amount'];
    $rahgozar = $order['rahgozar'];
    $file_id = $order['fileid'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $file_id);
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $customPath = $file_detail['custom_path'];
    $customPort = $file_detail['custom_port'];
    $customSni = $file_detail['custom_sni'];
    
    $response = getJson($server_id)->obj;
    foreach($response as $row){
        $clients = xuiDecodeField($row->settings)->clients;
        if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
            $total = $row->total;
            $up = $row->up;
            $down = $row->down;
            $port = $row->port;
            $netType = xuiDecodeField($row->streamSettings)->network;
            $security = xuiDecodeField($row->streamSettings)->security;
            break;
        }
    }
    if($protocol == 'trojan') $netType = 'tcp';
    $uniqid = generateRandomString(42,$protocol); 
    $leftgb = round( ($total - $up - $down) / 1073741824, 2) . " GB"; 
    $update_response = editInbound($server_id, $uniqid, $uuid, $protocol, $netType, $security, $rahgozar);
    $vraylink = getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, 0, $rahgozar, $customPath, $customPort, $customSni);
    
    $vray_link = json_encode($vraylink);
    $stmt = $connection->prepare("UPDATE `orders_list` SET `protocol`=?,`link`=?, `uuid` = ? WHERE `id`=?");
    $stmt->bind_param("sssi", $protocol, $vray_link, $uniqid, $oid);
    $stmt->execute();
    $stmt->close();
    $keys = getOrderDetailKeys($from_id, $oid);
    smartSendOrEdit($message_id, $keys['msg'], $keys['keyboard'],"HTML");
}
if(preg_match('/^discountRenew(\d+)_(\d+)/',$userInfo['step'], $match) || preg_match('/renewAccount(\d+)/',$data,$match) && $text != $buttonValues['cancel']){
    if(preg_match('/^discountRenew/', $userInfo['step'])){
        $rowId = $match[2];
        
        $time = time();
        $stmt = $connection->prepare("SELECT * FROM `discounts` WHERE (`expire_date` > $time OR `expire_date` = 0) AND (`expire_count` > 0 OR `expire_count` = -1) AND `hash_id` = ?");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $list = $stmt->get_result();
        $stmt->close();
        
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `id` = ?");
        $stmt->bind_param("i", $rowId);
        $stmt->execute();
        $payInfo = $stmt->get_result()->fetch_assoc();
        $hash_id = $payInfo['hash_id'];
        $afterDiscount = $payInfo['price'];
        $stmt->close();
        
        if($list->num_rows>0 && (!function_exists('deltaDiscountAllowedForUser') || deltaDiscountAllowedForUser($text,$from_id))){
            $discountInfo = $list->fetch_assoc();
            $amount = $discountInfo['amount'];
            $type = $discountInfo['type'];
            $count = $discountInfo['expire_count'];
            $usedBy = !is_null($discountInfo['used_by'])?json_decode($discountInfo['used_by'],true):array();            
            
            $canUse = $discountInfo['can_use'];
            $userUsedCount = array_count_values($usedBy)[$from_id] ?? 0;
            if($canUse == -1 || $canUse > $userUsedCount){
                $usedBy[] = $from_id;
                $encodeUsedBy = json_encode($usedBy);
                
                if ($count != -1) $query = "UPDATE `discounts` SET `expire_count` = `expire_count` - 1, `used_by` = ? WHERE `id` = ?";
                else $query = "UPDATE `discounts` SET `used_by` = ? WHERE `id` = ?";
    
                $stmt = $connection->prepare($query);
                $stmt->bind_param("si", $encodeUsedBy, $discountInfo['id']);
                $stmt->execute();
                $stmt->close();
                
                if($type == "percent"){
                    $discount = $afterDiscount * $amount / 100;
                    $afterDiscount -= $discount;
                    $discount = number_format($discount) . " تومان";
                }else{
                    $afterDiscount -= $amount;
                    $discount = number_format($amount) . " تومان";
                }
                if($afterDiscount < 0) $afterDiscount = 0;
                
                $stmt = $connection->prepare("UPDATE `pays` SET `price` = ? WHERE `id` = ?");
                $stmt->bind_param("ii", $afterDiscount, $rowId);
                $stmt->execute();
                $stmt->close();
                sendMessage(str_replace("AMOUNT", $discount, $mainValues['valid_discount_code']));
                $keys = json_encode(['inline_keyboard'=>[
                    [
                        ['text'=>"❤️", "callback_data"=>"deltach"]
                        ],
                    ]]);
                sendToAdmins(
                    str_replace(['USERID', 'USERNAME', "NAME", "AMOUNT", "DISCOUNTCODE"], [$from_id, $username, $first_name, $discount, $text], $mainValues['used_discount_code'])
                    ,$keys,null);
            }else sendMessage($mainValues['not_valid_discount_code']);
        }else sendMessage($mainValues['not_valid_discount_code']);
        setUser();
    }else delMessage();

    $oid = $match[1];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result();
    $stmt->close();
    if($order->num_rows == 0){
        delMessage();
        sendMessage($mainValues['config_not_found'], getMainKeys());
        exit();
    }
    $order = $order->fetch_assoc();
    $serverId = $order['server_id'];
    $fid = $order['fileid'];
    $agentBought = $order['agent_bought'];
    
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ? AND `active` = 1");
    $stmt->bind_param("i", $fid);
    $stmt->execute();
    $respd = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $price = $respd['price'];
    if($agentBought == true){
        $discounts = json_decode($userInfo['discount_percent'],true);
        if($botState['agencyPlanDiscount']=="on") $discount = $discounts['plans'][$fid]?? $discounts['normal'];
        else $discount = $discounts['servers'][$serverId]?? $discounts['normal'];
        $price -= floor($price * $discount / 100);
                $price = applyUserPercentDiscount($from_id, $price);
    }
    if(!preg_match('/^discountRenew/', $userInfo['step'])){
        $hash_id = RandomString();
        $stmt = $connection->prepare(deltaSupersedePendingInvoiceSql("DELETE FROM `pays` WHERE `user_id` = ? AND `type` = 'RENEW_ACCOUNT' AND `state` = 'pending'",!empty($isChildBot)));
        $stmt->bind_param("i", $from_id);
        $stmt->execute();
        $stmt->close();
        
        // apply user percent discount (from user info panel)
        $price = applyUserPercentDiscount($from_id, $price);

        $time = time();
        $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`)
                                    VALUES (?, ?, 'RENEW_ACCOUNT', ?, '0', '0', ?, ?, 'pending')");
        $stmt->bind_param("siiii", $hash_id, $from_id, $oid, $price, $time);
        $stmt->execute();
        $rowId = $stmt->insert_id;
        $stmt->close();
        $bfRenew=bfApplyInvoice($hash_id);
        if($bfRenew!==null)$price=$bfRenew;
    }else $price = $afterDiscount;

    if($price == 0) $price = "رایگان";
    else $price .= " تومان";
    $keyboard = array();
    if($botState['cartToCartState'] == "on") $keyboard[] = [['text' => "💳 کارت به کارت مبلغ $price",  'callback_data' => "payRenewWithCartToCart$hash_id"]];
    if($botState['nowPaymentOther'] == "on") $keyboard[] = [['text' => $buttonValues['now_payment_gateway'],  'url' => $botUrl . "pay/?nowpayment&hash_id=" . $hash_id]];
    if($botState['zarinpal'] == "on") $keyboard[] = [['text' => $buttonValues['zarinpal_gateway'],  'url' => $botUrl . "pay/?zarinpal&hash_id=" . $hash_id]];
    if($botState['nextpay'] == "on") $keyboard[] = [['text' => $buttonValues['nextpay_gateway'],  'url' => $botUrl . "pay/?nextpay&hash_id=" . $hash_id]];
    if($botState['weSwapState'] == "on") $keyboard[] = [['text' => $buttonValues['weswap_gateway'],  'callback_data' => "payWithWeSwap" . $hash_id]];
    if($botState['walletState'] == "on") $keyboard[] = [['text' => "پرداخت با موجودی مبلغ $price",  'callback_data' => "payRenewWithWallet$hash_id"]];
    if($botState['tronWallet'] == "on") $keyboard[] = [['text' => $buttonValues['tron_gateway'],  'callback_data' => "payWithTronWallet" . $hash_id]];
    if(($botState['usdtState'] ?? 'off') == "on" && !empty($paymentKeys['usdtwallet'])) $keyboard[] = [['text' => '💵 پرداخت ارزی (USDT)', 'callback_data' => "payWithUsdt" . $hash_id]];

    if(!bfFindInvoice($hash_id) && !preg_match('/^discountRenew/', $userInfo['step'])) $keyboard[] = [['text' => " 🎁 نکنه کد تخفیف داری؟ ",  'callback_data' => "haveDiscountRenew_" . $match[1] . "_" . $rowId]];

    $keyboard[] = [['text'=>$buttonValues['cancel'], 'callback_data'=> "mainMenu"]];



    sendMessage(deltaAppendTracking("لطفا با یکی از روش های زیر اکانت خود را تمدید کنید :".bfInvoiceNote($hash_id),$hash_id),json_encode([
            'inline_keyboard' => $keyboard
        ]),"HTML");
}
if(preg_match('/payRenewWithCartToCart(.*)/',$data,$match)) {
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();

    $oid = $payInfo['plan_id'];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result();
    $stmt->close();
    if($order->num_rows == 0){
        delMessage();
        sendMessage($mainValues['config_not_found'], getMainKeys());
        exit();
    }
    
    setUser('awaitingPayChoice|' . $data);
    delMessage();

    deltaCardShowInvoice($payInfo);
    exit;
}
if(preg_match('/payRenewWithCartToCart(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel']){
    if(isset($update->message->photo)){
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
        $stmt->bind_param("s", $match[1]);
        $stmt->execute();
        $payInfo = $stmt->get_result()->fetch_assoc();
        $hash_id = $payInfo['hash_id'];
        $stmt->close();
        
        $oid = $payInfo['plan_id'];
        
        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
        $stmt->bind_param("i", $oid);
        $stmt->execute();
        $order = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $fid = $order['fileid'];
        $remark = $order['remark'];
        $uid = $order['userid'];
        $userName = $userInfo['username'];
        $uname = $userInfo['name'];
        
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ? AND `active` = 1");
        $stmt->bind_param("i", $fid);
        $stmt->execute();
        $respd = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $price = $payInfo['price'];
        $volume = $respd['volume'];
        $days = $respd['days'];
        
        sendMessage(deltaAppendTracking($mainValues['renew_order_sent'],$hash_id),$removeKeyboard,'HTML');
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
        // notify admin
        
        $msg = str_replace(['TYPE', "USER-ID", "USERNAME", "NAME", "PRICE", "REMARK", "VOLUME", "DAYS"],['کارت به کارت', $from_id, $username, $first_name, $price, $remark, $volume, $days], $mainValues['renew_account_request_message']);
    
        $msg = deltaAppendTracking($msg,$hash_id);
        $keyboard = getReceiptAdminKeyboard("approveRenewAcc$hash_id", "decRenewAcc$hash_id", $uid);
    
        $res = sendPhotoToAdmins($fileid, $msg, $keyboard, "HTML", $match[1]);
        $msgId = $res->result->message_id;
        setUser();
        
        $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'have_sent', `message_id` = ?, `chat_id` = ? WHERE `hash_id` = ? AND `state` = 'pending'");
        $stmt->bind_param("iis", $msgId, $admin, $match[1]);
        $stmt->execute();
        $stmt->close();
        if(function_exists('deltaMarkReceiptSubmitted')) deltaMarkReceiptSubmitted($match[1]);
    }else{
        sendMessage($mainValues['please_send_only_image']);
    }
}
if(preg_match('/approveRenewAcc(.*)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result()->fetch_assoc();
    $hash_id = $payInfo['hash_id'];
    $stmt->close();
    
    if(($payInfo['state'] ?? '') === 'cancelled_by_user'){ alert('این سفارش توسط کاربر لغو شده و قابل تأیید نیست.',true); editKeys(json_encode(['inline_keyboard'=>[[['text'=>'❌ لغو شده توسط کاربر','callback_data'=>'deltach']]]],JSON_UNESCAPED_UNICODE)); exit(); }
    if($payInfo['state'] == "approved") exit();

    $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'processing_receipt' WHERE `hash_id` = ? AND `state` IN ('have_sent','need_admin')");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $claimed=$stmt->affected_rows===1;
    $stmt->close();
    if(!$claimed){ alert('این رسید قبلاً بررسی شده یا لغو شده است.',true); exit(); }
    $legacyHash=(string)$payInfo['hash_id'];
    register_shutdown_function(function()use($connection,$legacyHash){try{deltaQuotaExec($connection,"UPDATE pays SET state='quota_review' WHERE hash_id=? AND state='processing_receipt'",'s',$legacyHash);}catch(Throwable $e){error_log('Legacy receipt cleanup failed');}});


    
    $uid = $payInfo['user_id'];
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


    unset($markup[count($markup)-1]);
    $markup[] = [['text'=>"✅",'callback_data'=>"deltach"]];
    $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);

    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $serverType = $server_info['type'];



    $response = deltaResellerLegacyRenew((string)$payInfo['hash_id'],(int)$uid,'FULL',(int)$server_id,(float)$volume,(int)$days,
        fn($safeOrderId)=>($serverType == "marzban" || $serverType == "pasarguard")
            ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'days'=>$days, 'volume' => $volume])
            : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, "renew") : editInboundTraffic($server_id, $uuid, $volume, $days, "renew")));
    if(!is_object($response)||empty($response->success)){
        if(is_object($response)&&!empty($response->no_mutation))
            deltaQuotaExec($connection,"UPDATE pays SET state='have_sent' WHERE hash_id=? AND state='processing_receipt'",'s',$legacyHash);
        deltaProvisionFailureReport($legacyHash,(int)$uid,$response);
        alert((string)($response->msg??'عملیات تأیید نشد؛ سهمیه کسر نشد.'),true);exit;
    }
    
	if(is_null($response)){
		alert('🔻مشکل فنی در اتصال به سرور. لطفا به مدیریت اطلاع بدید',true);
		exit;
	}
        if(is_object($response)&&!empty($response->success))deltaQuotaRecordPaidVolume($uid,$payInfo['hash_id'],getPlanQuotaChargeVolume($respd,1));
	$stmt = $connection->prepare("UPDATE `orders_list` SET `expire_date` = ?, `notif` = 0, `expired_warned_at`=0, `delete_after`=0 WHERE `id` = ?");
	$newExpire = $time + $days * 86400;
	$stmt->bind_param("ii", $newExpire, $oid);
	$stmt->execute();
	$stmt->close();
	$stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
	$stmt->bind_param("iiisii", $uid, $server_id, $inbound_id, $remark, $price, $time);
	$stmt->execute();
	$stmt->close();
    deltaQuotaExec($connection,"UPDATE pays SET state='approved' WHERE hash_id=? AND state='processing_receipt'",'s',$legacyHash);
    editKeys($keys);
    sendMessage(deltaAppendTracking("✅سرویس $remark با موفقیت تمدید شد",$match[1]),null,"HTML",$uid);
    sendToAdmins("🔁 تمدید سرویس با تأیید دستی انجام شد\n".deltaOrderDetails($payInfo),null,'HTML');
    exit;
}
if(preg_match('/decRenewAcc(.*)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result()->fetch_assoc();
    $hash_id = $payInfo['hash_id'];
    $stmt->close();
    
    $uid = $payInfo['user_id'];
    $oid = $payInfo['plan_id'];
    $stmt=$connection->prepare("UPDATE pays SET state='declined' WHERE hash_id=? AND state IN ('have_sent','need_admin','pending')");
    $stmt->bind_param('s',$match[1]); $stmt->execute(); $stmt->close();
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $fid = $order['fileid'];
    $remark = $order['remark'];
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
    $price = $respd['price'];


    unset($markup[count($markup)-1]);
    $markup[] = [['text' => '❌', 'callback_data' => "dontsendanymore"]];
    $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);

    editKeys($keys);
    sendMessage("😖|تمدید سرویس $remark لغو شد",null,null,$uid);
    exit;
}
if(preg_match('/payRenewWithWallet(.*)/', $data,$match)){
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();

    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payInfo = $payInfo->fetch_assoc();
    $hash_id = $payInfo['hash_id'];
    
    if($payInfo['state'] == "paid_with_wallet" || $payInfo['state'] == "approved") exit();

    if((int)$payInfo['user_id']!==(int)$from_id||$payInfo['state']!=='pending')exit;


    $oid = $payInfo['plan_id'];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result();
    $stmt->close();

    if($order->num_rows == 0){
        delMessage();
        sendMessage($mainValues['config_not_found'], getMainKeys());
        exit();
    }
    $order = $order->fetch_assoc();
    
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

    $userwallet = $userInfo['wallet'];

    if($userwallet < $price) {
        $needamount = $price - $userwallet;
        alert("💡موجودی کیف پول (".number_format($userwallet)." تومان) کافی نیست لطفا به مقدار ".number_format($needamount)." تومان شارژ کنید ",true);
        exit;
    }


    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $serverType = $server_info['type'];

    if(!deltaWalletUserLock($from_id)||!deltaWalletHasFunds($from_id,(int)$price)){alert('موجودی کافی نیست یا سفارش دیگری در حال پردازش است.',true);exit;}
    if(deltaQuotaExec($connection,"UPDATE pays SET state='processing' WHERE id=? AND user_id=? AND state='pending'",'ii',(int)$payInfo['id'],(int)$from_id)!==1)exit;
    $legacyHash=(string)$payInfo['hash_id'];
    register_shutdown_function(function()use($legacyHash,$from_id){try{deltaWalletProvisionFail($legacyHash,$from_id,false);}catch(Throwable $e){error_log('Legacy wallet cleanup failed');}});
    $response = deltaResellerLegacyRenew((string)$payInfo['hash_id'],(int)$from_id,'FULL',(int)$server_id,(float)$volume,(int)$days,
        fn($safeOrderId)=>($serverType == "marzban" || $serverType == "pasarguard")
            ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'days'=>$days, 'volume' => $volume])
            : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, "renew") : editInboundTraffic($server_id, $uuid, $volume, $days, "renew")));
    if(!is_object($response)||empty($response->success)){
        deltaWalletProvisionFail($legacyHash,$from_id,is_object($response)&&!empty($response->no_mutation));
        deltaProvisionFailureReport($legacyHash,$from_id,$response);
        alert((string)($response->msg??'عملیات تأیید نشد؛ مبلغی از کیف پول کسر نشد.'),true);exit;
    }

	if(is_null($response)){
		alert('🔻مشکل فنی در اتصال به سرور. لطفا به مدیریت اطلاع بدید',true);
		exit;
	}
        if(is_object($response)&&!empty($response->success))deltaQuotaRecordPaidVolume($from_id,$payInfo['hash_id'],getPlanQuotaChargeVolume($respd,1));
	$stmt = $connection->prepare("UPDATE `orders_list` SET `expire_date` = ?, `notif` = 0, `expired_warned_at`=0, `delete_after`=0 WHERE `id` = ?");
	$newExpire = $time + $days * 86400;
	$stmt->bind_param("ii", $newExpire, $oid);
	$stmt->execute();
	$stmt->close();
	$stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
	$stmt->bind_param("iiisii", $from_id, $server_id, $inbound_id, $remark, $price, $time);
	$stmt->execute();
	$stmt->close();
	
	deltaWalletProvisionComplete($legacyHash,$from_id,(int)$price);
    smartSendOrEdit($message_id, deltaAppendTracking("✅سرویس $remark با موفقیت تمدید شد",$match[1]),getMainKeys(),"HTML");
    $keys = json_encode(['inline_keyboard'=>[
        [
            ['text'=>"به به تمدید 😍",'callback_data'=>"deltach"]
            ],
        ]]);
    $msg = str_replace(['TYPE', "USER-ID", "USERNAME", "NAME", "PRICE", "REMARK", "VOLUME", "DAYS"],['کیف پول', $from_id, $username, $first_name, $price, $remark, $volume, $days], $mainValues['renew_account_request_message']);
    $msg = deltaAppendTracking($msg,$match[1] ?? $hash_id ?? '');
    sendToAdmins($msg, $keys, "html");
    exit;
}
if(preg_match('/switchLocation(.+)_(.+)_(.+)_(.+)/', $data,$match)){
    $order_id = $match[1];
    $server_id = $match[2];
    $leftgp = $match[3];
    $expire = $match[4]; 
    if($expire < time() or $leftgp <= 0) {
        alert("سرویس شما غیرفعال است.لطفا ابتدا آن را تمدید کنید",true);exit;
    }
    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `active` = 1 and `state` = 1 and ucount > 0 AND `id` != ?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows == 0){
        alert('در حال حاضر هیچ سرور فعالی برای تغییر لوکیشن وجود ندارد',true);
        exit;
    }
    $keyboard = [];
    while($cat = $respd->fetch_assoc()){
        $sid = $cat['id'];
        $name = $cat['title'];
        $keyboard[] = ['text' => "$name", 'callback_data' => "switchServer{$sid}_{$order_id}"];
    }
    $keyboard = array_chunk($keyboard,2);
    $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "mainMenu"]];
    smartSendOrEdit($message_id, ' 📍 لطفا برای تغییر لوکیشن سرویس فعلی, یکی از سرورها را انتخاب کنید👇',json_encode([
            'inline_keyboard' => $keyboard
        ]));
}
if($data=="giftVolumeAndDay" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `active` = 1 and `state` = 1");
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows == 0){
        alert('در حال حاضر هیچ سرور فعالی برای هدیه دادن وجود ندارد',true);
        exit;
    }
    $keyboard = [];
    while($cat = $respd->fetch_assoc()){
        $sid = $cat['id'];
        $name = $cat['title'];
        $keyboard[] = ['text' => "$name", 'callback_data' => "giftToServer{$sid}"];
    }
    $keyboard = array_chunk($keyboard,2);
    $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]];
    smartSendOrEdit($message_id, ' 📍 لطفا برای هدیه دادن, یکی از سرورها را انتخاب کنید👇',json_encode([
            'inline_keyboard' => $keyboard
        ]));
}
if(preg_match('/^giftToServer(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("لطفا مدت زمان هدیه را به روز وارد کنید\nبرای اضافه نشدن زمان 0 را وارد کنید", $cancelKey);
    setUser('giftServerDay' . $match[1]);
}
if(preg_match('/^giftServerDay(\d+)/',$userInfo['step'], $match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        if($text >= 0){
            sendMessage("لطفا حجم هدیه را به مگابایت وارد کنید\nبرای اضافه نشدن حجم 0 را وارد کنید");
            setUser('giftServerVolume' . $match[1] . "_" . $text);
        }else sendMessage("عددی بزرگتر و یا مساوی به 0 واردکنید");
    }else sendMessage($mainValues['send_only_number']);
}
if(preg_match('/^giftServerVolume(\d+)_(\d+)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    if(is_numeric($text)){
        if($text >= 0){
            $stmt = $connection->prepare("INSERT INTO `gift_list` (`server_id`, `volume`, `day`) VALUES (?, ?, ?)");
            $stmt->bind_param("iii", $match[1], $text, $match[2]);
            $stmt->execute();
            $stmt->close();
            
            sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
            sendMessage($mainValues['reached_main_menu'],getMainKeys());

            setUser();
        }else sendMessage("عددی بزرگتر و یا مساوی به 0 واردکنید");
    }else sendMessage($mainValues['send_only_number']);
}
if(preg_match('/switchLocation(.+)_(.+)_(.+)_(.+)/', $data,$match)){
    $order_id = $match[1];
    $server_id = $match[2];
    $leftgp = $match[3];
    $expire = $match[4]; 
    if($expire < time() or $leftgp <= 0) {
        alert("سرویس شما غیرفعال است.لطفا ابتدا آن را تمدید کنید",true);exit;
    }
    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `active` = 1 and `state` = 1 and ucount > 0 AND `id` != ?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $respd = $stmt->get_result();
    $stmt->close();
    if($respd->num_rows == 0){
        alert('در حال حاضر هیچ سرور فعالی برای تغییر لوکیشن وجود ندارد',true);
        exit;
    }
    $keyboard = [];
    while($cat = $respd->fetch_assoc()){
        $sid = $cat['id'];
        $name = $cat['title'];
        $keyboard[] = ['text' => "$name", 'callback_data' => "switchServer{$sid}_{$order_id}"];
    }
    $keyboard = array_chunk($keyboard,2);
    $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "mainMenu"]];
    smartSendOrEdit($message_id, ' 📍 لطفا برای تغییر لوکیشن سرویس فعلی, یکی از سرورها را انتخاب کنید👇',json_encode([
            'inline_keyboard' => $keyboard
        ]));
}
if(preg_match('/switchServer(.+)_(.+)/',$data,$match)){
    $sid = $match[1];
    $oid = $match[2];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $inbound_id = $order['inbound_id'];
    $server_id = $order['server_id'];
    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    $fid = $order['fileid'];
    $protocol = $order['protocol'];
	$link = json_decode($order['link'])[0];
	
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $fid); 
    $stmt->execute();
    $file_detail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $flow = $file_detail['flow'] == "None"?"":$file_detail['flow'];
	
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $reality = $server_info['reality'];
    $serverType = $server_info['type'];
    $panelUrl = $server_info['panel_url'];

    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
    $stmt->bind_param("i", $sid);
    $stmt->execute();
    $srv_remark = $stmt->get_result()->fetch_assoc()['remark'];


    if($botState['remark'] == "digits"){
        $newRemark = deltaServiceRemark($srv_remark);
    }else{
        $newRemark = deltaServiceRemark($srv_remark, $from_id);
    }
	
    if(preg_match('/vmess/',$link)){
        $link_info = json_decode(base64_decode(str_replace('vmess://','',$link)));
        $uniqid = $link_info->id;
        $port = $link_info->port;
        $netType = $link_info->net;
    }else{
        $link_info = parse_url($link);
        $panel_ip = $link_info['host'];
        $uniqid = $link_info['user'];
        $protocol = $link_info['scheme'];
        $port = $link_info['port'];
        $netType = explode('type=',$link_info['query'])[1]; 
        $netType = explode('&',$netType)[0];
    }

    if($inbound_id > 0) {
        $remove_response = deleteClient($server_id, $inbound_id, $uuid);
		if(is_null($remove_response)){
			alert('🔻اتصال به سرور برقرار نیست. لطفا به مدیریت اطلاع بدید',true);
			exit;
		}
        if($remove_response){
            $total = $remove_response['total'];
            $up = $remove_response['up'];
            $down = $remove_response['down'];
			$id_label = $protocol == 'trojan' ? 'password' : 'id';
			if($serverType == "sanaei" || $serverType == "alireza"){
			    if($reality == "true"){
                    $newArr = [
                      "$id_label" => $uniqid,
                      "email" => $newRemark,
                      "enable" => true,
                      "flow" => $flow,
                      "limitIp" => $remove_response['limitIp'],
                      "totalGB" => $total - $up - $down,
                      "expiryTime" => $remove_response['expiryTime'],
                      "subId" => RandomString(16)
                    ];			        
			    }else{
                    $newArr = [
                      "$id_label" => $uniqid,
                      "email" => $newRemark,
                      "enable" => true,
                      "limitIp" => $remove_response['limitIp'],
                      "totalGB" => $total - $up - $down,
                      "expiryTime" => $remove_response['expiryTime'],
                      "subId" => RandomString(16)
                    ];
			    }
			}else{
                $newArr = [
                  "$id_label" => $uniqid,
                  "flow" => $remove_response['flow'],
                  "email" => $newRremark,
                  "limitIp" => $remove_response['limitIp'],
                  "totalGB" => $total - $up - $down,
                  "expiryTime" => $remove_response['expiryTime']
                ];
			}
            
            $response = addInboundAccount($sid, '', $inbound_id, 1, $newRemark, 0, 1, $newArr); 
            if(is_null($response)){
                alert('🔻اتصال به سرور برقرار نیست. لطفا به مدیریت اطلاع بدید',true);
                exit;
            }
			if($response == "inbound not Found"){
                alert("🔻سطر (inbound) با آیدی $inbound_id در این سرور یافت نشد. لطفا به مدیریت اطلاع بدید",true);
                exit;
            }
			if(!$response->success){
				alert('🔻خطا در ساخت کانفیگ. لطفا به مدیریت اطلاع بدید',true);
				exit;
			}
			$vray_link = getConnectionLink($sid, $uniqid, $protocol, $newRemark, $port, $netType, $inbound_id);
			deleteClient($server_id, $inbound_id, $uuid, 1);
        }
    }else{
        $response = deleteInbound($server_id, $uuid);
		if(is_null($response)){
			alert('🔻اتصال به سرور برقرار نیست. لطفا به مدیریت اطلاع بدید',true);
			exit;
		}
        if($response){
            if($serverType == "marzban" || $serverType == "pasarguard"){
                $response = addMarzbanUser($server_id, $newRemark, $volume, $days, $fid);
                if(!$response->success){
                    if($response->msg == "User already exists"){
                        $newRemark .= rand(1111,99999);
                        $response = addMarzbanUser($server_id, $newRemark, $volume, $days, $fid);
                    }
                }
                $panelPayload = xuiPreparePanelOrderPayload($server_id, $panelUrl, $serverType, $response, $newRemark, $inbound_id);
                $subLink = $panelPayload['subLink'];
                $token = $panelPayload['token'];
                $uniqid = $panelPayload['uuid'];
                $vraylink = $panelPayload['links'];

                $stmt = $connection->prepare("UPDATE `orders_list` SET `token` = ?, `uuid` =?, `link`=? WHERE `id` = ?");
                $vray_link_json = $panelPayload['json'];
                $stmt->bind_param("sssi", $token, $uniqid, $vray_link_json, $oid);
                $stmt->execute();
                $stmt->close();

            }else{
                $res = addUser($sid, $response['uniqid'], $response['protocol'], $response['port'], $response['expiryTime'], $newRemark, $response['volume'] / 1073741824, $response['netType'], $response['security']);
                $vray_link = getConnectionLink($sid, $response['uniqid'], $response['protocol'], $newRemark, $response['port'], $response['netType'], $inbound_id);
            }
            deleteInbound($server_id, $uuid, 1);
        }
    }
    $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` + 1 WHERE `id` = ?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $stmt->close();

    $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` - 1 WHERE `id` = ?");
    $stmt->bind_param("i", $sid);
    $stmt->execute();
    $stmt->close();

    $vray_link = json_encode($vray_link);
    $stmt = $connection->prepare("UPDATE `orders_list` SET `server_id` = ?, `link`=?, `remark` = ? WHERE `id` = ?");
    $stmt->bind_param("issi", $sid, $vray_link, $newRemark, $oid);
    $stmt->execute();
    $stmt->close();

    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id` = ?");
    $stmt->bind_param("i", $sid);
    $stmt->execute();
    $server_title = $stmt->get_result()->fetch_assoc()['title'];
    $stmt->close();
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `userid` = ? AND `status` = 1 ORDER BY `id` DESC");
    $stmt->bind_param("i", $from_id);
    $stmt->execute();
    $orders = $stmt->get_result();
    $stmt->close();
    
    $keyboard = [];
    while($cat = $orders->fetch_assoc()){
        $id = $cat['id'];
        $cremark = $cat['remark'];
        $keyboard[] = ['text' => "$cremark", 'callback_data' => "orderDetails$id"];
    }
    $keyboard = array_chunk($keyboard,2);
    $keyboard[] = [['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]];
    $msg = " 📍لوکیشن سرویس $remark به $server_title با ریمارک $newRemark تغییر یافت.\n لطفا برای مشاهده مشخصات, روی آن بزنید👇";
    
    smartSendOrEdit($message_id, $msg,json_encode([
            'inline_keyboard' => $keyboard
        ]));
    exit();
}
elseif(preg_match('/^deleteMyConfig(\d+)/',$data,$match)){
    $oid = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $remark = $order['remark'];

    smartSendOrEdit($message_id, "آیا از حذف کانفیگ $remark مطمئن هستید؟",json_encode([
        'inline_keyboard' => [
            [['text'=>"بلی",'callback_data'=>"yesDeleteConfig" . $match[1]],['text'=>"نخیر",'callback_data'=>"noDontDelete"]]
            ]
    ]));
}
elseif($data=="noDontDelete"){
    smartSendOrEdit($message_id, "عملیه مورد نظر لغو شد",json_encode([
        'inline_keyboard' => [
            [['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]
            ]
    ]));
}
elseif(preg_match('/^yesDeleteConfig(\d+)/',$data,$match)){
    $oid = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $inbound_id = $order['inbound_id'];
    $server_id = $order['server_id'];
    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    $fileid = $order['fileid'];
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ?");
    $stmt->bind_param("i", $fileid);
    $stmt->execute();
    $planDetail = $stmt->get_result()->fetch_assoc();
    $stmt->close();
	$volume = $planDetail['volume'];
	$days = $planDetail['days'];
	
    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id` = ?");
    $stmt->bind_param('i', $server_id);
    $stmt->execute();
    $serverConfig = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $serverType = $serverConfig['type'];

	
	if(($serverType != "marzban" && $serverType != "pasarguard")){
        if($inbound_id > 0) $res = deleteClient($server_id, $inbound_id, $uuid, 1);
        else $res = deleteInbound($server_id, $uuid, 1);
        
        $leftMb = sumerize($res['total'] - $res['up'] - $res['down']);
        $expiryDay = $res['expiryTime'] != 0?
            floor(
                (substr($res['expiryTime'],0,-3)-time())/(60 * 60 * 24))
                :
                "نامحدود";
	}else{
        if($serverType==='pasarguard'){
            $identity=deltaPgMutationIdentity($server_id,$remark,(int)$oid);
            if(!$identity){alert('هویت اشتراک تأیید نشد؛ حذف انجام نشد.');exit();}
            $configInfo=$identity['user'];
            $res=removePasarguardUser($server_id,$remark,(int)$oid);
            if(!is_object($res)||empty($res->success)){alert('حذف اشتراک در پنل تأیید نشد؛ سفارش و ظرفیت بدون تغییر ماندند.');exit();}
        }else{
            $configInfo=getMarzbanUser($server_id,$remark);
            deleteMarzban($server_id,$remark);
        }
        $leftMb = sumerize($configInfo->data_limit - $configInfo->used_traffic);
        $expiryRaw=$configInfo->expire??0;
        $expiryTs=is_numeric($expiryRaw)?(int)$expiryRaw:(strtotime((string)$expiryRaw)?:0);
        $expiryDay=$expiryTs>0?floor(($expiryTs-time())/86400):"نامحدود";
	}

    
    if(is_numeric($expiryDay)){
        if($expiryDay<0) $expiryDay = 0;
    }

    $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` + 1 WHERE `id` = ?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $stmt->close();

    $vray_link = json_encode($vray_link);
    $stmt = $connection->prepare("DELETE FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $stmt->close();

    smartSendOrEdit($message_id, "کانفیگ $remark با موفقیت حذف شد",json_encode([
            'inline_keyboard' => [
                [['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]
                ]
        ]));
        
sendToAdmins("
🔋|💰 حذف کانفیگ

▫️آیدی کاربر: $from_id
👨‍💼اسم کاربر: $first_name
⚡️ نام کاربری: $username
🎈 نام سرویس: $remark
🔋حجم سرویس: $volume گیگ
⏰ مدت زمان سرویس: $days روز
❌ حجم باقی مانده: $leftMb
📆 روز باقیمانده: $expiryDay روز
", null, "html");
    exit();
}
elseif(preg_match('/^delUserConfig(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $oid = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $remark = $order['remark'];

    smartSendOrEdit($message_id, "آیا از حذف کانفیگ $remark مطمئن هستید؟",json_encode([
        'inline_keyboard' => [
            [['text'=>"بلی",'callback_data'=>"yesDeleteUserConfig" . $match[1]],['text'=>"نخیر",'callback_data'=>"noDontDelete"]]
            ]
    ]));
}
elseif(preg_match('/^yesDeleteUserConfig(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $oid = $match[1];
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $userId = $order['userid'];
    $inbound_id = $order['inbound_id'];
    $server_id = $order['server_id'];
    $remark = $order['remark'];
    $uuid = $order['uuid']??"0";
    
    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id` = ?");
    $stmt->bind_param('i', $server_id);
    $stmt->execute();
    $serverConfig = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $serverType = $serverConfig['type'];
    
	
	if(($serverType != "marzban" && $serverType != "pasarguard")){
        if($inbound_id > 0) $res = deleteClient($server_id, $inbound_id, $uuid, 1);
        else $res = deleteInbound($server_id, $uuid, 1);
	}else{
        $res=$serverType==='pasarguard'?removePasarguardUser($server_id,$remark,(int)$oid):deleteMarzban($server_id,$remark);
        if($serverType==='pasarguard'&&(!is_object($res)||empty($res->success))){
            alert('هویت یا حذف اشتراک در پنل تأیید نشد؛ سفارش و ظرفیت بدون تغییر ماندند.');exit();
        }
    }

    $stmt = $connection->prepare("UPDATE `server_info` SET `ucount` = `ucount` + 1 WHERE `id` = ?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $stmt->close();

    $vray_link = json_encode($vray_link);
    $stmt = $connection->prepare("DELETE FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $oid);
    $stmt->execute();
    $stmt->close();

    smartSendOrEdit($message_id, "کانفیگ $remark با موفقیت حذف شد",json_encode([
            'inline_keyboard' => [
                [['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]]
                ]
        ]));
        
    exit();
}
if(preg_match('/increaseADay(.*)/', $data, $match)){
    $stmt = $connection->prepare("SELECT * FROM `increase_day`");
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $agentBought = $orderInfo['agent_bought'];

    if($res->num_rows == 0){
        alert("در حال حاضر هیچ پلنی برای افزایش مدت زمان سرویس وجود ندارد");
        exit;
    }
    $keyboard = [];
    while ($cat = $res->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price = $cat['price'];
        if($agentBought == true){
            $discounts = json_decode($userInfo['discount_percent'],true);
            if($botState['agencyPlanDiscount']=="on") $discount = $discounts['plans'][$orderInfo['fileid']]?? $discounts['normal'];
            else $discount = $discounts['servers'][$orderInfo['server_id']]?? $discounts['normal'];
            $price -= floor($price * $discount / 100);
                $price = applyUserPercentDiscount($from_id, $price);
        }
        if($price == 0) $price = "رایگان";
        else $price = number_format($price) . " تومان";
        $keyboard[] = ['text' => "$title روز $price", 'callback_data' => "selectPlanDayIncrease{$match[1]}_$id"];
    }
    $keyboard = array_chunk($keyboard,2);
    $keyboard[] = [['text' => $buttonValues['back_to_main'], 'callback_data' => "mainMenu"]];
    smartSendOrEdit($message_id, "لطفا یکی از پلن های افزایشی را انتخاب کنید :", json_encode([
            'inline_keyboard' => $keyboard
        ]));
}
if(preg_match('/selectPlanDayIncrease(?<orderId>.+)_(?<dayId>.+)/',$data,$match)){
    $data = str_replace('selectPlanDayIncrease','',$data);
    $pid = $match['dayId'];
    $stmt = $connection->prepare("SELECT * FROM `increase_day` WHERE `id` = ?");
    $stmt->bind_param("i", $pid);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $planprice = $res['price'];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $match['orderId']);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $agentBought = $orderInfo['agent_bought'];
    
    if($agentBought == true){
        $discounts = json_decode($userInfo['discount_percent'],true);
        if($botState['agencyPlanDiscount']=="on") $discount = $discounts['plans'][$orderInfo['fileid']]?? $discounts['normal'];
        else $discount = $discounts['servers'][$orderInfo['server_id']]?? $discounts['normal'];

        $planprice -= floor($planprice * $discount / 100);
    }
    
    
    $hash_id = RandomString();
    $stmt = $connection->prepare(deltaSupersedePendingInvoiceSql("DELETE FROM `pays` WHERE `user_id` = ? AND `type` LIKE '%INCREASE_DAY%' AND `state` = 'pending'",!empty($isChildBot)));
    $stmt->bind_param("i", $from_id);
    $stmt->execute();
    $stmt->close();
    
    $time = time();
    $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`)
                                VALUES (?, ?, ?, '0', '0', '0', ?, ?, 'pending')");
    $type = "INCREASE_DAY_$data";
    $stmt->bind_param("sisii", $hash_id, $from_id,$type, $planprice, $time);
    $stmt->execute();
    $stmt->close();

    
    $keyboard = array();
    if($botState['cartToCartState'] == "on") $keyboard[] = [['text' => $buttonValues['cart_to_cart'],  'callback_data' => "payIncreaseDayWithCartToCart$hash_id"]];
    if($botState['nowPaymentOther'] == "on") $keyboard[] = [['text' => $buttonValues['now_payment_gateway'],  'url' => $botUrl . "pay/?nowpayment&hash_id=" . $hash_id]];
    if($botState['zarinpal'] == "on") $keyboard[] = [['text' => $buttonValues['zarinpal_gateway'],  'url' => $botUrl . "pay/?zarinpal&hash_id=" . $hash_id]];
    if($botState['nextpay'] == "on") $keyboard[] = [['text' => $buttonValues['nextpay_gateway'],  'url' => $botUrl . "pay/?nextpay&hash_id=" . $hash_id]];
    if($botState['weSwapState'] == "on") $keyboard[] = [['text' => $buttonValues['weswap_gateway'],  'callback_data' => "payWithWeSwap" . $hash_id]];
    if($botState['walletState'] == "on") $keyboard[] = [['text' => $buttonValues['pay_with_wallet'],  'callback_data' => "payIncraseDayWithWallet$hash_id"]];
    if($botState['tronWallet'] == "on") $keyboard[] = [['text' => $buttonValues['tron_gateway'],  'callback_data' => "payWithTronWallet" . $hash_id]];
    if(($botState['usdtState'] ?? 'off') == "on" && !empty($paymentKeys['usdtwallet'])) $keyboard[] = [['text' => '💵 پرداخت ارزی (USDT)', 'callback_data' => "payWithUsdt" . $hash_id]];

    $keyboard[] = [['text'=>$buttonValues['cancel'], 'callback_data'=> "mainMenu"]];
    smartSendOrEdit($message_id, deltaAppendTracking("لطفا با یکی از روش های زیر پرداخت خود را تکمیل کنید :",$hash_id),json_encode(['inline_keyboard' => $keyboard]),"HTML");
}
if(preg_match('/payIncreaseDayWithCartToCart(.*)/',$data,$match)) {
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();
    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }

    delMessage();
    setUser('awaitingPayChoice|' . $data);
    deltaCardShowInvoice($payInfo);

    exit;
}
if(preg_match('/payIncreaseDayWithCartToCart(.*)/',$userInfo['step'], $match) and $text != $buttonValues['cancel']){
    if(isset($update->message->photo)){
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
        $stmt->bind_param("s", $match[1]);
        $stmt->execute();
        $payInfo = $stmt->get_result();
        $stmt->close();
        
        $payParam = $payInfo->fetch_assoc();
        $payType = $payParam['type'];
    
    
        preg_match('/^INCREASE_DAY_(\d+)_(\d+)/',$payType,$increaseInfo);
        $orderId = $increaseInfo[1];
        
        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
        $stmt->bind_param("i", $orderId);
        $stmt->execute();
        $orderInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        $server_id = $orderInfo['server_id'];
        $inbound_id = $orderInfo['inbound_id'];
        $remark = $orderInfo['remark'];
        
        $planid = $increaseInfo[2];

        $stmt = $connection->prepare("SELECT * FROM `increase_day` WHERE `id` = ?");
        $stmt->bind_param("i", $planid);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $price = $payParam['price'];
        $volume = $res['volume'];
    
        sendMessage(deltaAppendTracking($mainValues['renew_order_sent'],$match[1]),$removeKeyboard,'HTML');
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
    
        // notify admin   
        $msg = str_replace(['INCREASE', 'TYPE', "USER-ID", "USERNAME", "NAME", "PRICE", "REMARK"],[$volume, 'زمان', $from_id, $username, $first_name, $price, $remark], $mainValues['increase_account_request_message']);
    
        $msg = deltaAppendTracking($msg,$match[1]);
        $keyboard = getReceiptAdminKeyboard("approveIncreaseDay{$match[1]}", "decIncreaseDay{$match[1]}", $from_id);


        $res = sendPhotoToAdmins($fileid, $msg, $keyboard, "HTML", $match[1]);
        $msgId = $res->result->message_id;
        setUser();
        
        $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'have_sent', `message_id` = ?, `chat_id` = ? WHERE `hash_id` = ? AND `state` = 'pending'");
        $stmt->bind_param("iis", $msgId, $admin, $match[1]);
        $stmt->execute();
        $stmt->close();
        if(function_exists('deltaMarkReceiptSubmitted')) deltaMarkReceiptSubmitted($match[1]);
    }else{ 
        sendMessage($mainValues['please_send_only_image']);
    }

}
if(preg_match('/approveIncreaseDay(.*)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();
    $payParam = $payInfo->fetch_assoc();
    $payType = $payParam['type'];
    
    if(($payParam['state'] ?? '') === 'cancelled_by_user'){ alert('این سفارش توسط کاربر لغو شده و قابل تأیید نیست.',true); editKeys(json_encode(['inline_keyboard'=>[[['text'=>'❌ لغو شده توسط کاربر','callback_data'=>'deltach']]]],JSON_UNESCAPED_UNICODE)); exit(); }
    if($payParam['state'] == "approved") exit();
    
    $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'processing_receipt' WHERE `hash_id` = ? AND `state` IN ('have_sent','need_admin')");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $claimed=$stmt->affected_rows===1;
    $stmt->close();
    if(!$claimed){ alert('این رسید قبلاً بررسی شده یا لغو شده است.',true); exit(); }
    $legacyHash=(string)$payParam['hash_id'];
    register_shutdown_function(function()use($connection,$legacyHash){try{deltaQuotaExec($connection,"UPDATE pays SET state='quota_review' WHERE hash_id=? AND state='processing_receipt'",'s',$legacyHash);}catch(Throwable $e){error_log('Legacy receipt cleanup failed');}});

    


    preg_match('/^INCREASE_DAY_(\d+)_(\d+)/',$payType,$increaseInfo);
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

    
    $uid = $payParam['user_id'];
    
    $stmt = $connection->prepare("SELECT * FROM `increase_day` WHERE `id` = ?");
    $stmt->bind_param("i", $planid);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $price = $res['price'];
    $volume = $res['volume'];

    $acctxt = '';
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $serverType = $server_info['type'];
    
    unset($markup[count($markup)-1]);

    $response = deltaResellerLegacyRenew((string)$payParam['hash_id'],(int)$uid,'DAY',(int)$server_id,0.0,(int)$volume,
        fn($safeOrderId)=>($serverType == "marzban" || $serverType == "pasarguard")
            ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'plus_day'=>$volume])
            : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, 0, $volume) : editInboundTraffic($server_id, $uuid, 0, $volume)));
    if(!is_object($response)||empty($response->success)){
        if(is_object($response)&&!empty($response->no_mutation))
            deltaQuotaExec($connection,"UPDATE pays SET state='have_sent' WHERE hash_id=? AND state='processing_receipt'",'s',$legacyHash);
        deltaProvisionFailureReport($legacyHash,(int)$uid,$response);
        alert((string)($response->msg??'عملیات تأیید نشد؛ سهمیه کسر نشد.'),true);exit;
    }
    
    if($response->success){
        $stmt = $connection->prepare("UPDATE `orders_list` SET `expire_date` = `expire_date` + ?, `notif` = 0, `expired_warned_at`=0, `delete_after`=0 WHERE `uuid` = ?");
        $newVolume = $volume * 86400;
        $stmt->bind_param("is", $newVolume, $uuid);
        $stmt->execute();
        $stmt->close();
        
        $stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
        $newVolume = $volume * 86400;
        $stmt->bind_param("iiisii", $uid, $server_id, $inbound_id, $remark, $price, $time);
        $stmt->execute();
        $stmt->close();
        $markup[] = [['text' => '✅', 'callback_data' => "dontsendanymore"]];
        $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);
    
    deltaQuotaExec($connection,"UPDATE pays SET state='approved' WHERE hash_id=? AND state='processing_receipt'",'s',$legacyHash);
        editKeys($keys);
        sendMessage(deltaAppendTracking("✅$volume روز به مدت زمان سرویس شما اضافه شد",$match[1]),null,"HTML",$uid);
        sendToAdmins("✅ افزایش مدت سرویس با تأیید دستی انجام شد\n".deltaOrderDetails($payParam),null,'HTML');
    }else {
        alert("مشکل فنی در ارتباط با سرور. لطفا سلامت سرور را بررسی کنید",true);
        exit;
    }
}
if(preg_match('/payIncraseDayWithWallet(.*)/', $data,$match)){
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();
    
    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }
    $payParam = $payInfo->fetch_assoc();
    $payType = $payParam['type'];

    if((int)$payParam['user_id']!==(int)$from_id||$payParam['state']!=='pending')exit;


    preg_match('/^INCREASE_DAY_(\d+)_(\d+)/',$payType, $increaseInfo);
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

    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id` = ?");
    $stmt->bind_param('i', $server_id);
    $stmt->execute();
    $serverConfig = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $serverType = $serverConfig['type'];

    
    $stmt = $connection->prepare("SELECT * FROM `increase_day` WHERE `id` = ?");
    $stmt->bind_param("i", $planid);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $price = $payParam['price'];
    $volume = $res['volume'];
    
    $userwallet = $userInfo['wallet'];

    if($userwallet < $price) {
        $needamount = $price - $userwallet;
        alert("💡موجودی کیف پول (".number_format($userwallet)." تومان) کافی نیست لطفا به مقدار ".number_format($needamount)." تومان شارژ کنید ",true);
        exit;
    }

    
    
    if(!deltaWalletUserLock($from_id)||!deltaWalletHasFunds($from_id,(int)$price)){alert('موجودی کافی نیست یا سفارش دیگری در حال پردازش است.',true);exit;}
    if(deltaQuotaExec($connection,"UPDATE pays SET state='processing' WHERE id=? AND user_id=? AND state='pending'",'ii',(int)$payParam['id'],(int)$from_id)!==1)exit;
    $legacyHash=(string)$payParam['hash_id'];
    register_shutdown_function(function()use($legacyHash,$from_id){try{deltaWalletProvisionFail($legacyHash,$from_id,false);}catch(Throwable $e){error_log('Legacy wallet cleanup failed');}});
    $response = deltaResellerLegacyRenew((string)$payParam['hash_id'],(int)$from_id,'DAY',(int)$server_id,0.0,(int)$volume,
        fn($safeOrderId)=>($serverType == "marzban" || $serverType == "pasarguard")
            ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'plus_day'=>$volume])
            : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, 0, $volume) : editInboundTraffic($server_id, $uuid, 0, $volume)));
    if(!is_object($response)||empty($response->success)){
        deltaWalletProvisionFail($legacyHash,$from_id,is_object($response)&&!empty($response->no_mutation));
        deltaProvisionFailureReport($legacyHash,$from_id,$response);
        alert((string)($response->msg??'عملیات تأیید نشد؛ مبلغی از کیف پول کسر نشد.'),true);exit;
    }
        
    if($response->success){
        $stmt = $connection->prepare("UPDATE `orders_list` SET `expire_date` = `expire_date` + ?, `notif` = 0, `expired_warned_at`=0, `delete_after`=0 WHERE `uuid` = ?");
        $newVolume = $volume * 86400;
        $stmt->bind_param("is", $newVolume, $uuid);
        $stmt->execute();
        $stmt->close();
        
        $stmt = $connection->prepare("INSERT INTO `increase_order` VALUES (NULL, ?, ?, ?, ?, ?, ?);");
        $newVolume = $volume * 86400;
        $stmt->bind_param("iiisii", $from_id, $server_id, $inbound_id, $remark, $price, $time);
        $stmt->execute();
        $stmt->close();
        
        deltaWalletProvisionComplete($legacyHash,$from_id,(int)$price);
        smartSendOrEdit($message_id, deltaAppendTracking("✅$volume روز به مدت زمان سرویس شما اضافه شد",$match[1]),getMainKeys(),"HTML");
        
        $keys = json_encode(['inline_keyboard'=>[
            [
                ['text'=>"اخیش یکی زمان زد 😁",'callback_data'=>"deltach"]
                ],
            ]]);
        sendToAdmins("
🔋|💰 افزایش زمان با ( کیف پول )

▫️آیدی کاربر: $from_id
👨‍💼اسم کاربر: $first_name
⚡️ نام کاربری: $username
🎈 نام سرویس: $remark
⏰ مدت افزایش: $volume روز
💰قیمت: $price تومان
🔖 کد پیگیری: <code>" . deltaTrackingCode($match[1]) . "</code>
⁮⁮ ⁮⁮
        ", $keys, "html");

        exit;
    }else {
        alert("به دلیل مشکل فنی امکان افزایش حجم نیست. لطفا به مدیریت اطلاع بدید یا 5دقیقه دیگر دوباره تست کنید", true);
        exit;
    }
}
if(preg_match('/^increaseAVolume(.*)/', $data, $match)){
    $stmt = $connection->prepare("SELECT * FROM `increase_plan`");
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $agentBought = $orderInfo['agent_bought'];
    
    if($res->num_rows==0){
        alert("در حال حاضر هیچ پلن حجمی وجود ندارد");
        exit;
    }
    $keyboard = [];
    while($cat = $res->fetch_assoc()){
        $id = $cat['id'];
        $title = $cat['volume'];
        $price = $cat['price'];
        if($agentBought == true){
            $discounts = json_decode($userInfo['discount_percent'],true);
            if($botState['agencyPlanDiscount']=="on") $discount = $discounts['plans'][$orderInfo['fileid']]?? $discounts['normal'];
            else $discount = $discounts['servers'][$orderInfo['server_id']]?? $discounts['normal'];
            $price -= floor($price * $discount / 100);
                $price = applyUserPercentDiscount($from_id, $price);
        }
        if($price == 0) $price = "رایگان";
        else $price = number_format($price) .  ' تومان';
        
        $keyboard[] = ['text' => "$title گیگ $price", 'callback_data' => "increaseVolumePlan{$match[1]}_{$id}"];
    }
    $keyboard = array_chunk($keyboard,2);
    $keyboard[] = [['text'=>"صفحه ی اصلی 🏘",'callback_data'=>"mainMenu"]];
    $res = smartSendOrEdit($message_id, "لطفا یکی از پلن های حجمی را انتخاب کنید :",json_encode([
            'inline_keyboard' => $keyboard
        ]));
}
if(preg_match('/increaseVolumePlan(?<orderId>.+)_(?<volumeId>.+)/',$data,$match)){
    $data = str_replace('increaseVolumePlan','',$data);
    $stmt = $connection->prepare("SELECT * FROM `increase_plan` WHERE `id` = ?");
    $stmt->bind_param("i", $match['volumeId']);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $planprice = $res['price'];
    $plangb = $res['volume'];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $match['orderId']);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $agentBought = $orderInfo['agent_bought'];
 
    if($agentBought == true){
        $discounts = json_decode($userInfo['discount_percent'],true);
        if($botState['agencyPlanDiscount']=="on") $discount = $discounts['plans'][$orderInfo['fileid']]?? $discounts['normal'];
        else $discount = $discounts['servers'][$orderInfo['server_id']]?? $discounts['normal'];
        
        $planprice -= floor($planprice * $discount / 100);
    }

    $hash_id = RandomString();
    $stmt = $connection->prepare(deltaSupersedePendingInvoiceSql("DELETE FROM `pays` WHERE `user_id` = ? AND `type` LIKE '%INCREASE_VOLUME%' AND `state` = 'pending'",!empty($isChildBot)));
    $stmt->bind_param("i", $from_id);
    $stmt->execute();
    $stmt->close();
    
    $time = time();
    $stmt = $connection->prepare("INSERT INTO `pays` (`hash_id`, `user_id`, `type`, `plan_id`, `volume`, `day`, `price`, `request_date`, `state`)
                                VALUES (?, ?, ?, '0', '0', '0', ?, ?, 'pending')");
    $type = "INCREASE_VOLUME_$data";
    $stmt->bind_param("sisii", $hash_id, $from_id,$type, $planprice, $time);
    $stmt->execute();
    $stmt->close();
    
    $keyboard = array();
    
    if($planprice == 0) $planprice = ' رایگان';
    else $planprice = " " . number_format($planprice) . " تومان";
    
    
    if($botState['cartToCartState'] == "on") $keyboard[] = [['text' => $buttonValues['cart_to_cart'] . $planprice,  'callback_data' => "payIncreaseWithCartToCart$hash_id"]];
    if($botState['nowPaymentOther'] == "on") $keyboard[] = [['text' => $buttonValues['now_payment_gateway'],  'url' => $botUrl . "pay/?nowpayment&hash_id=" . $hash_id]];
    if($botState['zarinpal'] == "on") $keyboard[] = [['text' => $buttonValues['zarinpal_gateway'],  'url' => $botUrl . "pay/?zarinpal&hash_id=" . $hash_id]];
    if($botState['nextpay'] == "on") $keyboard[] = [['text' => $buttonValues['nextpay_gateway'],  'url' => $botUrl . "pay/?nextpay&hash_id=" . $hash_id]];
    if($botState['weSwapState'] == "on") $keyboard[] = [['text' => $buttonValues['weswap_gateway'],  'callback_data' => "payWithWeSwap" . $hash_id]];
    if($botState['walletState'] == "on") $keyboard[] = [['text' => "💰پرداخت با موجودی  " . $planprice,  'callback_data' => "payIncraseWithWallet$hash_id"]];
    if($botState['tronWallet'] == "on") $keyboard[] = [['text' => $buttonValues['tron_gateway'],  'callback_data' => "payWithTronWallet" . $hash_id]];
    if(($botState['usdtState'] ?? 'off') == "on" && !empty($paymentKeys['usdtwallet'])) $keyboard[] = [['text' => '💵 پرداخت ارزی (USDT)', 'callback_data' => "payWithUsdt" . $hash_id]];

    $keyboard[] = [['text'=>$buttonValues['cancel'], 'callback_data'=> "mainMenu"]];
    smartSendOrEdit($message_id, deltaAppendTracking("لطفا با یکی از روش های زیر پرداخت خود را تکمیل کنید :",$hash_id),json_encode(['inline_keyboard' => $keyboard]),"HTML");
} 
if(preg_match('/payIncreaseWithCartToCart(.*)/',$data, $match)) {
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();
    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }

    setUser('awaitingPayChoice|' . $data);
    delMessage();
    
    deltaCardShowInvoice($payInfo);
    exit;
}
if(preg_match('/payIncreaseWithCartToCart(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel']){
    if(isset($update->message->photo)){
        $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
        $stmt->bind_param("s", $match[1]);
        $stmt->execute();
        $payInfo = $stmt->get_result();
        $stmt->close();
        
        $payParam = $payInfo->fetch_assoc();
        $payType = $payParam['type'];
    
    
        preg_match('/^INCREASE_VOLUME_(\d+)_(\d+)/',$payType, $increaseInfo);
        $orderId = $increaseInfo[1];
        
        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
        $stmt->bind_param("i", $orderId);
        $stmt->execute();
        $orderInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        $server_id = $orderInfo['server_id'];
        $inbound_id = $orderInfo['inbound_id'];
        $remark = $orderInfo['remark'];
        
        $planid = $increaseInfo[2];
    
        $stmt = $connection->prepare("SELECT * FROM `increase_plan` WHERE `id` = ?");
        $stmt->bind_param("i", $planid);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $price = $payParam['price'];
        $volume = $res['volume'];
        $state = str_replace('payIncreaseWithCartToCart','',$userInfo['step']);
        sendMessage(deltaAppendTracking($mainValues['renew_order_sent'],$match[1]),$removeKeyboard,'HTML');
        sendMessage($mainValues['reached_main_menu'],getMainKeys());
    
        // notify admin

        $msg = str_replace(['INCREASE', 'TYPE', "USER-ID", "USERNAME", "NAME", "PRICE", "REMARK"],[$volume, 'حجم', $from_id, $username, $first_name, $price, $remark], $mainValues['increase_account_request_message']);

        $msg = deltaAppendTracking($msg,$match[1]);
         $keyboard = getReceiptAdminKeyboard("approveIncreaseVolume{$match[1]}", "decIncreaseVolume{$match[1]}", $from_id);

        $res = sendPhotoToAdmins($fileid, $msg, $keyboard, "HTML", $match[1]);
        $msgId = $res->result->message_id;
        setUser();
        
        $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'have_sent', `message_id` = ?, `chat_id` = ? WHERE `hash_id` = ? AND `state` = 'pending'");
        $stmt->bind_param("iis", $msgId, $admin, $match[1]);
        $stmt->execute();
        $stmt->close();
        if(function_exists('deltaMarkReceiptSubmitted')) deltaMarkReceiptSubmitted($match[1]);
    }else{
        sendMessage($mainValues['please_send_only_image']);
    }
}
if(preg_match('/approveIncreaseVolume(.*)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();
    
    $payParam = $payInfo->fetch_assoc();
    $payType = $payParam['type'];

    if(($payParam['state'] ?? '') === 'cancelled_by_user'){ alert('این سفارش توسط کاربر لغو شده و قابل تأیید نیست.',true); editKeys(json_encode(['inline_keyboard'=>[[['text'=>'❌ لغو شده توسط کاربر','callback_data'=>'deltach']]]],JSON_UNESCAPED_UNICODE)); exit(); }
    if($payParam['state'] == "approved") exit();

    $stmt = $connection->prepare("UPDATE `pays` SET `state` = 'processing_receipt' WHERE `hash_id` = ? AND `state` IN ('have_sent','need_admin')");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $claimed=$stmt->affected_rows===1;
    $stmt->close();
    if(!$claimed){ alert('این رسید قبلاً بررسی شده یا لغو شده است.',true); exit(); }
    $legacyHash=(string)$payParam['hash_id'];
    register_shutdown_function(function()use($connection,$legacyHash){try{deltaQuotaExec($connection,"UPDATE pays SET state='quota_review' WHERE hash_id=? AND state='processing_receipt'",'s',$legacyHash);}catch(Throwable $e){error_log('Legacy receipt cleanup failed');}});



    preg_match('/^INCREASE_VOLUME_(\d+)_(\d+)/',$payType, $increaseInfo);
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

    $uid = $payParam['user_id'];
    $stmt = $connection->prepare("SELECT * FROM `increase_plan` WHERE `id` = ?");
    $stmt->bind_param("i",$planid);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $price = $res['price'];
    $volume = $res['volume'];

    $acctxt = '';
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $serverType = $server_info['type'];

    $response = deltaResellerLegacyRenew((string)$payParam['hash_id'],(int)$uid,'VOLUME',(int)$server_id,(float)$volume,0,
        fn($safeOrderId)=>($serverType == "marzban" || $serverType == "pasarguard")
            ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'plus_volume'=>$volume])
            : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, $volume, 0) : editInboundTraffic($server_id, $uuid, $volume, 0)));
    if(!is_object($response)||empty($response->success)){
        if(is_object($response)&&!empty($response->no_mutation))
            deltaQuotaExec($connection,"UPDATE pays SET state='have_sent' WHERE hash_id=? AND state='processing_receipt'",'s',$legacyHash);
        deltaProvisionFailureReport($legacyHash,(int)$uid,$response);
        alert((string)($response->msg??'عملیات تأیید نشد؛ سهمیه کسر نشد.'),true);exit;
    }
    
    if($response->success){
        deltaQuotaRecordPaidVolume($uid,$payParam['hash_id'],$volume);
        $stmt = $connection->prepare("UPDATE `orders_list` SET `notif` = 0 WHERE `uuid` = ?");
        $stmt->bind_param("s", $uuid);
        $stmt->execute();
        $stmt->close();
        unset($markup[count($markup)-1]);
        $markup[] = [['text' => '✅', 'callback_data' => "dontsendanymore"]];
        $keys = json_encode(['inline_keyboard'=>array_values($markup)],488);
    
    deltaQuotaExec($connection,"UPDATE pays SET state='approved' WHERE hash_id=? AND state='processing_receipt'",'s',$legacyHash);
        editKeys($keys);
        sendMessage(deltaAppendTracking("✅$volume گیگ به حجم سرویس شما اضافه شد",$match[1]),null,"HTML",$uid);
        sendToAdmins("✅ افزایش حجم سرویس با تأیید دستی انجام شد\n".deltaOrderDetails($payParam),null,'HTML');
    }else {
        alert("مشکل فنی در ارتباط با سرور. لطفا سلامت سرور را بررسی کنید",true);
        exit;
    }
}
if(preg_match('/decIncreaseVolume(.*)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();
    
    $payParam = $payInfo->fetch_assoc();
    $payType = $payParam['type'];
    $stmt=$connection->prepare("UPDATE pays SET state='declined' WHERE hash_id=? AND state IN ('have_sent','need_admin','pending')");
    $stmt->bind_param('s',$match[1]); $stmt->execute(); $stmt->close();


    preg_match('/^INCREASE_VOLUME_(\d+)_(\d+)/',$payType, $increaseInfo);
    $orderId = $increaseInfo[1];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $orderId);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $server_id = $orderInfo['server_id'];
    $inbound_id = $orderInfo['inbound_id'];
    $remark = $orderInfo['remark'];
    
    $planid = $increaseInfo[2];


    $uid = $payParam['user_id'];
    $stmt = $connection->prepare("SELECT * FROM `increase_plan` WHERE `id` = ?");
    $stmt->bind_param("i",$planid);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $price = $res['price'];
    $volume = $res['volume'];

    $acctxt = '';
    editKeys(json_encode(['inline_keyboard'=>[
		    [['text'=>"لغو شد ❌",'callback_data'=>"deltach"]]
		    ]]));
    
    sendMessage("افزایش حجم $volume گیگ اشتراک $remark لغو شد",null,null,$uid);
}
if(preg_match('/decIncreaseDay(.*)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();
    
    $payParam = $payInfo->fetch_assoc();
    $payType = $payParam['type'];
    $stmt=$connection->prepare("UPDATE pays SET state='declined' WHERE hash_id=? AND state IN ('have_sent','need_admin','pending')");
    $stmt->bind_param('s',$match[1]); $stmt->execute(); $stmt->close();


    preg_match('/^INCREASE_DAY_(\d+)_(\d+)/',$payType, $increaseInfo);
    $orderId = $increaseInfo[1];
    
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id` = ?");
    $stmt->bind_param("i", $orderId);
    $stmt->execute();
    $orderInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $server_id = $orderInfo['server_id'];
    $inbound_id = $orderInfo['inbound_id'];
    $remark = $orderInfo['remark'];
    
    $planid = $increaseInfo[2];


    $uid = $payParam['user_id'];
    $stmt = $connection->prepare("SELECT * FROM `increase_day` WHERE `id` = ?");
    $stmt->bind_param("i",$planid);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $price = $res['price'];
    $volume = $res['volume'];

    $acctxt = '';
    editKeys(json_encode(['inline_keyboard'=>[
		    [['text'=>"لغو شد ❌",'callback_data'=>"deltach"]]
		    ]]));
    
    sendMessage("افزایش زمان $volume روز اشتراک $remark لغو شد",null,null,$uid);
}
if(preg_match('/payIncraseWithWallet(.*)/', $data,$match)){
    $stmt = $connection->prepare("SELECT * FROM `pays` WHERE `hash_id` = ?");
    $stmt->bind_param("s", $match[1]);
    $stmt->execute();
    $payInfo = $stmt->get_result();
    $stmt->close();
    
    if($payInfo->num_rows == 0){
        $text = "/start";
        $data = "";
        delMessage();
        goto GOTOSTART;
    }

    $payParam = $payInfo->fetch_assoc();
    $payType = $payParam['type'];

    if((int)$payParam['user_id']!==(int)$from_id||$payParam['state']!=='pending')exit;



    preg_match('/^INCREASE_VOLUME_(\d+)_(\d+)/',$payType, $increaseInfo);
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
    $price = $payParam['price'];
    $volume = $res['volume'];
    
    $userwallet = $userInfo['wallet'];

    if($userwallet < $price) {
        $needamount = $price - $userwallet;
        alert("💡موجودی کیف پول (".number_format($userwallet)." تومان) کافی نیست لطفا به مقدار ".number_format($needamount)." تومان شارژ کنید ",true);
        exit;
    }
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $serverType = $server_info['type'];

    if(!deltaWalletUserLock($from_id)||!deltaWalletHasFunds($from_id,(int)$price)){alert('موجودی کافی نیست یا سفارش دیگری در حال پردازش است.',true);exit;}
    if(deltaQuotaExec($connection,"UPDATE pays SET state='processing' WHERE id=? AND user_id=? AND state='pending'",'ii',(int)$payParam['id'],(int)$from_id)!==1)exit;
    $legacyHash=(string)$payParam['hash_id'];
    register_shutdown_function(function()use($legacyHash,$from_id){try{deltaWalletProvisionFail($legacyHash,$from_id,false);}catch(Throwable $e){error_log('Legacy wallet cleanup failed');}});
    $response = deltaResellerLegacyRenew((string)$payParam['hash_id'],(int)$from_id,'VOLUME',(int)$server_id,(float)$volume,0,
        fn($safeOrderId)=>($serverType == "marzban" || $serverType == "pasarguard")
            ? editMarzbanConfig($server_id, ['remark'=>$remark,'order_id'=>$safeOrderId, 'plus_volume'=>$volume])
            : ($inbound_id > 0 ? editClientTraffic($server_id, $inbound_id, $uuid, $volume, 0) : editInboundTraffic($server_id, $uuid, $volume, 0)));
    if(!is_object($response)||empty($response->success)){
        deltaWalletProvisionFail($legacyHash,$from_id,is_object($response)&&!empty($response->no_mutation));
        deltaProvisionFailureReport($legacyHash,$from_id,$response);
        alert((string)($response->msg??'عملیات تأیید نشد؛ مبلغی از کیف پول کسر نشد.'),true);exit;
    }
        
    if($response->success){
        deltaQuotaRecordPaidVolume($from_id,$payParam['hash_id'],$volume);
        deltaWalletProvisionComplete($legacyHash,$from_id,(int)$price);
        $stmt = $connection->prepare("UPDATE `orders_list` SET `notif` = 0 WHERE `uuid` = ?");
        $stmt->bind_param("s", $uuid);
        $stmt->execute();
        $stmt->close();
        $keys = json_encode(['inline_keyboard'=>[
            [
                ['text'=>"اخیش یکی حجم زد 😁",'callback_data'=>"deltach"]
                ],
            ]]);
        sendToAdmins("
🔋|💰 افزایش حجم با ( کیف پول )

▫️آیدی کاربر: $from_id
👨‍💼اسم کاربر: $first_name
⚡️ نام کاربری: $username
🎈 نام سرویس: $remark
⏰ مدت افزایش: $volume گیگ
💰قیمت: $price تومان
🔖 کد پیگیری: <code>" . deltaTrackingCode($match[1]) . "</code>
⁮⁮ ⁮⁮
        ", $keys, "html");
        smartSendOrEdit($message_id, deltaAppendTracking("✅$volume گیگ به حجم سرویس شما اضافه شد",$match[1]),getMainKeys(),"HTML");exit;
        

    }else {
        alert("به دلیل مشکل فنی امکان افزایش حجم نیست. لطفا به مدیریت اطلاع بدید یا 5دقیقه دیگر دوباره تست کنید",true);
        exit;
    }
}
if($data == 'cantEditTrojan'){
    alert("پروتکل تروجان فقط نوع شبکه TCP را دارد");
    exit;
}
if(($data=='categoriesSetting' || preg_match('/^nextCategoryPage(\d+)/',$data,$match)) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(isset($match[1])) $keys = getCategoriesKeys($match[1]);
    else $keys = getCategoriesKeys();
    
    smartSendOrEdit($message_id,"☑️ مدیریت دسته ها:", $keys);
}
if($data=='addNewCategory' and (($from_id == $admin || $userInfo['isAdmin'] == true))){
    setUser($data);
    delMessage();
    $stmt = $connection->prepare("DELETE FROM `server_categories` WHERE `active`=0");
    $stmt->execute();
    $stmt->close();


    $sql = "INSERT INTO `server_categories` VALUES (NULL, 0, '', 0,2,0);";
    $stmt = $connection->prepare($sql);
    $stmt->execute();
    $stmt->close();


    $msg = '▪️یه اسم برای دسته بندی وارد کن:';
    sendMessage($msg,$cancelKey);
    exit;
}
if(preg_match('/^addNewCategory/',$userInfo['step']) and $text!=$buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $step = checkStep('server_categories');
    if($step==2 and $text!=$buttonValues['cancel'] ){
        
        $stmt = $connection->prepare("UPDATE `server_categories` SET `title`=?,`step`=4,`active`=1 WHERE `active`=0");
        $stmt->bind_param("s", $text);
        $stmt->execute();
        $stmt->close();


        $msg = 'یه دسته بندی جدید برات ثبت کردم 🙂☑️';
        sendMessage($msg,$removeKeyboard);
        sendMessage($mainValues['reached_main_menu'],getCategoriesKeys());
    }
}
if(preg_match('/^deltacategorydelete(\d+)_(\d+)/',$data, $match) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("DELETE FROM `server_categories` WHERE `id`=?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();

    alert("دسته بندی رو برات حذفش کردم ☹️☑️");
    
    $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `active`=1 AND `parent`=0");
    $stmt->execute();
    $cats = $stmt->get_result();
    $stmt->close();

    $keys = getCategoriesKeys($match[2]);
    smartSendOrEdit($message_id,"☑️ مدیریت دسته ها:", $keys);
}
if(preg_match('/^deltacategoryedit/',$data) and ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    setUser($data);
    delMessage();
    sendMessage("〽️ یه اسم جدید برا دسته بندی انتخاب کن:",$cancelKey);exit;
}
if(preg_match('/deltacategoryedit(\d+)_(\d+)/',$userInfo['step'], $match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    $stmt = $connection->prepare("UPDATE `server_categories` SET `title`=? WHERE `id`=?");
    $stmt->bind_param("si", $text, $match[1]);
    $stmt->execute();
    $stmt->close();

    sendMessage("با موفقیت برات تغییر دادم ☺️☑️");
    setUser();
    
    sendMessage("☑️ مدیریت دسته ها:", getCategoriesKeys($match[2]));
}
if(($data=='serversSetting' || preg_match('/^nextServerPage(\d+)/',$data,$match)) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(isset($match[1])) $keys = getServerListKeys($match[1]);
    else $keys = getServerListKeys();
    
    smartSendOrEdit($message_id,"☑️ مدیریت سرور ها:",$keys);
}
if(preg_match('/^toggleServerState(\d+)_(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("UPDATE `server_info` SET `state` = IF(`state` = 0,1,0) WHERE `id`=?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $cats= $stmt->get_result();
    $stmt->close();
    
    alert("وضعیت سرور با موفقیت تغییر کرد");
    
    $keys = getServerListKeys($match[2]);
    smartSendOrEdit($message_id,"☑️ مدیریت سرور ها:",$keys);
}
if(preg_match('/^showServerSettings(\d+)_(\d+)/',$data,$match) and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $keys = getServerConfigKeys($match[1], $match[2]);
    smartSendOrEdit($message_id,"☑️ مدیریت سرور ها: $cname",$keys);
}
if(preg_match('/^changesServerIp(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $serverIp= $stmt->get_result()->fetch_assoc()['ip']??"اطلاعاتی یافت نشد";
    $stmt->close();
    
    delMessage();
    sendMessage("لیست آیپی های فعلی: \n$serverIp\nلطفا آیپی های جدید را در خط های جدا بفرستید\n\nبرای خالی کردن متن /empty را وارد کنید",$cancelKey,null,null,null);
    setUser($data);
    exit();
}
if(preg_match('/^changesServerIp(\d+)/',$userInfo['step'],$match) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    $stmt = $connection->prepare("UPDATE `server_config` SET `ip` = ? WHERE `id`=?");
    if($text == "/empty") $text = "";
    $stmt->bind_param("si", $text, $match[1]);
    $stmt->execute();
    $stmt->close();
    sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
    setUser();
    
    $keys = getServerConfigKeys($match[1]);
    sendMessage("☑️ مدیریت سرور ها: $cname",$keys);
    exit();
}
if(preg_match('/^changePortType(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("UPDATE `server_config` SET `port_type` = IF(`port_type` = 'auto', 'random', 'auto') WHERE `id`=?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    alert("نوعیت پورت سرور مورد نظر با موفقیت تغییر کرد");
    
    $keys = getServerConfigKeys($match[1]);
    smartSendOrEdit($message_id,"☑️ مدیریت سرور ها: $cname",$keys);
    
    exit();
}
if(preg_match('/^changeRealityState(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt = $connection->prepare("UPDATE `server_config` SET `reality` = IF(`reality` = 'true', 'false', 'true') WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    
    $keys = getServerConfigKeys($match[1]);
    smartSendOrEdit($message_id,"☑️ مدیریت سرور ها: $cname",$keys);
    
    exit();
}
if(preg_match('/^changeServerType(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id,"
    
🔰 نکته مهم: ( پنل x-ui خود را به آخرین نسخه آپدیت کنید ) 

❤️ اگر از پنل سنایی استفاده میکنید لطفا نوع پنل را ( سنایی ) انتخاب کنید
🧡 اگر از پنل علیرضا استفاده میکنید لطفا نوع پنل را ( علیرضا ) انتخاب کنید
💚 اگر از پنل نیدوکا استفاده میکنید لطفا نوع پنل را ( ساده ) انتخاب کنید 
💙 اگر از پنل چینی استفاده میکنید لطفا نوع پنل را ( ساده ) انتخاب کنید 
⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
📣 حتما نوع پنل را انتخاب کنید وگرنه براتون مشکل ساز میشه !
⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
",json_encode(['inline_keyboard'=>[
        [['text'=>"ساده",'callback_data'=>"chhangeServerTypenormal_" . $match[1]],['text'=>"سنایی",'callback_data'=>"chhangeServerTypesanaei_" . $match[1]]],
        [['text'=>"علیرضا",'callback_data'=>"chhangeServerTypealireza_" . $match[1]], ['text'=>"پاسارگارد",'callback_data'=>"chhangeServerTypepasarguard_" . $match[1]]]
        ]]));
    exit();
}
if(preg_match('/^chhangeServerType(\w+)_(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    alert($mainValues['saved_successfuly']);
    $stmt = $connection->prepare("UPDATE `server_config` SET `type` = ? WHERE `id`=?");
    $stmt->bind_param("si",$match[1], $match[2]);
    $stmt->execute();
    $stmt->close();
    
    $keys = getServerConfigKeys($match[2]);
    smartSendOrEdit($message_id, "☑️ مدیریت سرور ها: $cname",$keys);
}
if(($data == "addNewMarzbanPanel" || $data == "addNewPasarguardPanel" || $data=='addNewServer') and ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    setUser($data, 'temp');
    setUser('addserverName');
    sendMessage("مرحله اول: 
▪️یه اسم برا سرورت انتخاب کن:",$cancelKey);
    exit();
}
if($userInfo['step'] == 'addserverName' and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
	sendMessage('مرحله دوم: 
▪️ظرفیت تعداد ساخت کانفیگ رو برای سرورت مشخص کن ( عدد باشه )');
    $data = array();
    $data['title'] = $text;

    setUser('addServerUCount' . json_encode($data,JSON_UNESCAPED_UNICODE));
    exit();
}
if(preg_match('/^addServerUCount(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = json_decode($match[1],true);
    $data['ucount'] = $text;

    sendMessage("مرحله سوم: 
▪️یه اسم ( ریمارک ) برا کانفیگ انتخاب کن:
 ( به صورت انگیلیسی و بدون فاصله )
");
    setUser('addServerRemark' . json_encode($data,JSON_UNESCAPED_UNICODE));
    exit();
}
if(preg_match('/^addServerRemark(.*)/',$userInfo['step'], $match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = json_decode($match[1], true);
    $data['remark'] = $text;

    sendMessage("مرحله چهارم:
▪️لطفا یه ( ایموجی پرچم 🇮🇷 ) برا سرورت انتخاب کن:");
    setUser('addServerFlag' . json_encode($data,JSON_UNESCAPED_UNICODE));
    exit();
}
if(preg_match('/^addServerFlag(.*)/',$userInfo['step'], $match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = json_decode($match[1],true);
    $data['flag'] = $text;
    if(($userInfo['temp'] ?? '') == "addNewPasarguardPanel"){
        sendMessage("مرحله پنجم:

لطفا ادرس ورود به پنل را مثل مثال زیر وارد کنید

روش صحیح:
✅ https://IP.PANEL:PORT

روش اشتباه:
❌ https://IP.PANEL:PORT/dashboard

⚠️دقت کنید حتی اگر آخر آدرس پنل‌تون کلمه dashboard هم داشت وارد نکنید چون ربات خودش مسیرهای لازم را مدیریت می‌کند. همچنین دقت کنید که فقط باید با IP وارد پنل شود؛ در غیر این صورت تحویل لینک با خطا مواجه می‌شود ⚠️
");
    }else{
        sendMessage("مرحله پنجم:

▪️لطفا آدرس پنل x-ui رو به صورت مثال زیر وارد کن:

❕https://yourdomain.com:54321
❕https://yourdomain.com:54321/path
❗️http://125.12.12.36:54321
❗️http://125.12.12.36:54321/path

اگر سرور مورد نظر با دامنه و ssl هست از مثال ( ❕) استفاده کنید
اگر سرور مورد نظر با ip و بدون ssl هست از مثال ( ❗️) استفاده کنید
⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
");
    }
    setUser('addServerPanelUrl' . json_encode($data,JSON_UNESCAPED_UNICODE));
    exit();
}
if(preg_match('/^addServerPanelUrl(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = json_decode($match[1],true);
    $data['panel_url'] = $text;
    if(($userInfo['temp'] ?? '') == "addNewPasarguardPanel"){
        $data['panel_url'] = preg_replace('#/dashboard/?$#i', '', rtrim($data['panel_url'], '/'));
    }
    setUser('addServerSubBaseUrl' . json_encode($data,JSON_UNESCAPED_UNICODE));
    sendMessage("مرحله بعد:

▪️دامنه یا آدرس ساب پنل را بفرست تا لینک ساب با همان دامنه برای کاربر ارسال شود.

نمونه:
https://sub1.example.com:11231
sub1.example.com:11231

🔻اگر میخوای از همان آدرس پنل استفاده شود /empty را وارد کن");
    exit();
}
if(preg_match('/^addServerSubBaseUrl(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = json_decode($match[1],true);
    $data['sub_base_url'] = $text;
    if($userInfo['temp'] == "addNewMarzbanPanel" || $userInfo['temp'] == "addNewPasarguardPanel"){
        $data['panel_ip'] = "/empty";
        $data['sni'] = "/empty";
        $data['header_type'] = "/empty";
        $data['response_header'] = "/empty";
        $data['request_header'] = "/empty";
        $data['security'] = "/empty";
        $data['tls_setting'] = "/empty";
        
        setUser('addServerPanelUser' . json_encode($data, JSON_UNESCAPED_UNICODE));
        sendMessage( "مرحله ششم: 
    ▪️لطفا یوزر پنل را وارد کنید:");
    
        exit();
    }else{
        setUser('addServerIp' . json_encode($data,JSON_UNESCAPED_UNICODE));
        sendMessage( "🔅 لطفا ip یا دامنه تانل شده پنل را وارد کنید:
    
    نمونه: 
    91.257.142.14
    sub.domain.com
    ❗️در صورتی که میخواید چند دامنه یا ip کانفیگ بگیرید باید زیر هم بنویسید و برای ربات بفرستین:
        

🔻برای خالی گذاشتن متن /empty را وارد کنید");
        exit();
    }
}
if(preg_match('/^addServerIp(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = json_decode($match[1],true);
    $data['panel_ip'] = $text;
    setUser('addServerSni' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "🔅 لطفا sni پنل را وارد کنید\n\n🔻برای خالی گذاشتن متن /empty را وارد کنید");
    exit();
}
if(preg_match('/^addServerSni(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = json_decode($match[1],true);
    $data['sni'] = $text;
    setUser('addServerHeaderType' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "🔅 اگر  از header type استفاده میکنید لطفا http را تایپ کنید:\n\n🔻برای خالی گذاشتن متن /empty را وارد کنید");
    exit();
}
if(preg_match('/^addServerHeaderType(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = json_decode($match[1],true);
    $data['header_type'] = $text;
    setUser('addServerRequestHeader' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "🔅اگر از هدر استفاده میکنید لطفا آدرس رو به این صورت Host:test.com وارد کنید و به جای test.com آدرس دلخواه بزنید:\n\n🔻برای خالی گذاشتن متن /empty را وارد کنید");
    exit();
}
if(preg_match('/^addServerRequestHeader(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = json_decode($match[1],true);
    $data['request_header'] = $text;
    setUser('addServerResponseHeader' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "🔅 لطفا response header پنل را وارد کنید\n\n🔻برای خالی گذاشتن متن /empty را وارد کنید");
    exit();
}
if(preg_match('/^addServerResponseHeader(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = json_decode($match[1],true);
    $data['response_header'] = $text;
    setUser('addServerSecurity' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "🔅 لطفا security پنل را وارد کنید

⚠️ توجه: برای استفاده از tls یا xtls لطفا کلمه tls یا xtls رو تایپ کنید در غیر این صورت 👇
\n🔻برای خالی گذاشتن متن /empty را وارد کنید");
exit();
}
if(preg_match('/^addServerSecurity(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = json_decode($match[1],true);
    $data['security'] = $text;
    setUser('addServerTlsSetting' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage("
    🔅 لطفا tls|xtls setting پنل را وارد کنید🔻برای خالی گذاشتن متن /empty را وارد کنید 

⚠️ لطفا تنظیمات سرتیفیکیت رو با دقت انجام بدید مثال:
▫️serverName: yourdomain
▫️certificateFile: /root/cert.crt
▫️keyFile: /root/private.key
\n
"
        .'<b>tls setting:</b> <code>{"serverName": "","certificates": [{"certificateFile": "","keyFile": ""}]}</code>' . "\n"
        .'<b>xtls setting:</b> <code>{"serverName": "","certificates": [{"certificateFile": "","keyFile": ""}],"alpn": []}</code>', null, "HTML");

    exit();
}
if(preg_match('/^addServerTlsSetting(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = json_decode($match[1],true);
    $data['tls_setting'] = $text;
    setUser('addServerPanelUser' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "مرحله ششم: 
▪️لطفا یوزر پنل را وارد کنید:");

    exit();
}
if(preg_match('/^addServerPanelUser(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = json_decode($match[1],true);
    $data['panel_user'] = $text;
    setUser('addServerPanePassword' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "مرحله هفتم: 
▪️لطفا پسورد پنل را وارد کنید:");
exit();
}
if(preg_match('/^addServerPanePassword(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    sendMessage("⏳ در حال ورود به اکانت ...");
    $data = json_decode($match[1],true);
    $title = $data['title'];
    $ucount = $data['ucount'];
    $remark = $data['remark'];
    $flag = $data['flag'];

    $panel_url = $data['panel_url'];
    $sub_base_url = $data['sub_base_url']!="/empty"?xuiNormalizeSubBaseUrl($data['sub_base_url']):"";
    $ip = $data['panel_ip']!="/empty"?$data['panel_ip']:"";
    $sni = $data['sni']!="/empty"?$data['sni']:"";
    $header_type = $data['header_type']!="/empty"?$data['header_type']:"none";
    $request_header = $data['request_header']!="/empty"?$data['request_header']:"";
    $response_header = $data['response_header']!="/empty"?$data['response_header']:"";
    $security = $data['security']!="/empty"?$data['security']:"none";
    $tlsSettings = $data['tls_setting']!="/empty"?$data['tls_setting']:"";
    $serverName = $data['panel_user'];
    $serverPass = $text;
    
    
    $loginResponse['success'] = false;
    if($userInfo['temp'] == "addNewPasarguardPanel"){
        // PasarGuard versions/proxies may expose API either at root or under /dashboard.
        // Try both, but store the clean base URL without /dashboard.
        $cleanPanelUrl = preg_replace('#/dashboard/?$#i', '', rtrim($panel_url, '/'));
        $panel_url = $cleanPanelUrl;
        $postFields = array(
            'username' => $serverName,
            'password' => $serverPass
        );

        $loginUrls = array(
            $cleanPanelUrl . '/api/admin/token',
            $cleanPanelUrl . '/dashboard/api/admin/token'
        );

        $lastError = '';
        foreach($loginUrls as $loginUrl){
            $curl = curl_init();
            curl_setopt($curl, CURLOPT_URL, $loginUrl);
            curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
            curl_setopt($curl, CURLOPT_POST, 1);
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($curl, CURLOPT_TIMEOUT, 20);
            curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);
            curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
            curl_setopt($curl, CURLOPT_HTTPHEADER, array(
                'Content-Type: application/x-www-form-urlencoded',
                'accept: application/json'
            ));
            $rawResponse = curl_exec($curl);
            $curlErr = curl_error($curl);
            $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);

            if($curlErr){
                $lastError = $curlErr;
                continue;
            }

            $response = json_decode($rawResponse, true);
            if(is_array($response) && isset($response['access_token'])){
                $loginResponse['success'] = true;
                break;
            }

            $lastError = "HTTP ".$httpCode." - ".$rawResponse;
        }

        if(!$loginResponse['success']){
            $loginResponse = ['success'=>false, 'error'=>$lastError];
        }
    }elseif($userInfo['temp'] == "addNewMarzbanPanel"){
        $loginUrl = $panel_url .'/api/admin/token';
        $postFields = array(
            'username' => $serverName,
            'password' => $serverPass
        );

        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $loginUrl);
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($curl, CURLOPT_POST, 1);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($curl, CURLOPT_TIMEOUT, 20);
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
        curl_setopt($curl, CURLOPT_HTTPHEADER, array(
                'Content-Type: application/x-www-form-urlencoded',
                'accept: application/json'
            ));
        $response = json_decode(curl_exec($curl),true);

        if(curl_error($curl)){
            $loginResponse = ['success' => false, 'error'=>curl_error($curl)];
        }
        curl_close($curl);

        if(isset($response['access_token'])){
            $loginResponse['success'] = true;
        }
    }else{
        $loginUrl = $panel_url . '/login';
        $postFields = array(
            "username" => $serverName,
            "password" => $serverPass
            );
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $loginUrl);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15); 
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
        $loginResponse = json_decode(curl_exec($ch),true);
        curl_close($ch);
        
    }
    if(!$loginResponse['success']){
        setUser('addServerPanelUser' . json_encode($data, JSON_UNESCAPED_UNICODE));
        sendMessage( "
⚠️ با خطا مواجه شدی ! 

برای رفع این مشکل روی لینک زیر بزن و ویس رو با دقت گوش کن 👇

⛔️🔗 https://t.me/deltach/186

مجدد نام کاربری پنل را وارد کنید:
⁮⁮ ⁮⁮
        ");
        exit();
    }
    $stmt = $connection->prepare("INSERT INTO `server_info` (`title`, `ucount`, `remark`, `flag`, `active`)
                                                    VALUES (?,?,?,?,1)");
    $stmt->bind_param("siss", $title, $ucount, $remark, $flag);
    $stmt->execute();
    $serverInsertId = $stmt->insert_id;
    $stmt->close();

    $stmt = $connection->prepare("INSERT INTO `server_config` (`id`, `panel_url`, `sub_base_url`, `ip`, `sni`, `header_type`, `request_header`, `response_header`, `security`, `tlsSettings`, `username`, `password`)
                                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("isssssssssss", $serverInsertId, $panel_url, $sub_base_url, $ip, $sni, $header_type, $request_header, $response_header, $security, $tlsSettings, $serverName, $serverPass);
    $stmt->execute();
    $stmt->close();
    $rowId = $serverInsertId;

    sendMessage(" تبریک ; سرورت رو ثبت کردی 🥹",$removeKeyboard);
    if($userInfo['temp'] == "addNewMarzbanPanel" || $userInfo['temp'] == "addNewPasarguardPanel"){
        $newPanelType = ($userInfo['temp'] == "addNewPasarguardPanel") ? "pasarguard" : "marzban";
        $stmt = $connection->prepare("UPDATE `server_config` SET `type` = ? WHERE `id`=?");
        $stmt->bind_param("si", $newPanelType, $rowId);
        $stmt->execute();
        $stmt->close();
        
        $keys = getServerListKeys();
        sendMessage("☑️ مدیریت سرور ها",$keys);
    }else{
        sendMessage("
    
🔰 نکته مهم: ( پنل x-ui خود را به آخرین نسخه آپدیت کنید ) 

❤️ اگر از پنل سنایی استفاده میکنید لطفا نوع پنل را ( سنایی ) انتخاب کنید
🧡 اگر از پنل علیرضا استفاده میکنید لطفا نوع پنل را ( علیرضا ) انتخاب کنید
💚 اگر از پنل نیدوکا استفاده میکنید لطفا نوع پنل را ( ساده ) انتخاب کنید 
💙 اگر از پنل چینی استفاده میکنید لطفا نوع پنل را ( ساده ) انتخاب کنید 
⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
📣 حتما نوع پنل را انتخاب کنید وگرنه براتون مشکل ساز میشه !
⁮⁮ ⁮⁮ ⁮⁮ ⁮⁮
    ",json_encode(['inline_keyboard'=>[
            [['text'=>"ساده",'callback_data'=>"chhangeServerTypenormal_" . $rowId],['text'=>"سنایی",'callback_data'=>"chhangeServerTypesanaei_" . $rowId]],
            [['text'=>"علیرضا",'callback_data'=>"chhangeServerTypealireza_" . $rowId], ['text'=>"پاسارگارد",'callback_data'=>"chhangeServerTypepasarguard_" . $rowId]]
            ]]));
    }
    setUser();
    exit();
}
if(preg_match('/^changesServerLoginInfo(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    delMessage();
    setUser($data);
    sendMessage( "▪️لطفا آدرس پنل را وارد کنید:",$cancelKey);
}
if(preg_match('/^changesServerLoginInfo(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = array();
    $data['rowId'] = $match[1];
    $data['panel_url'] = $text;
    setUser('editServerPaneUser' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "▪️لطفا یوزر پنل را وارد کنید:",$cancelKey);
    exit();
}
if(preg_match('/^editServerPaneUser(.*)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)) {
    $data = json_decode($match[1],true);
    $data['panel_user'] = $text;
    setUser('editServerPanePassword' . json_encode($data, JSON_UNESCAPED_UNICODE));
    sendMessage( "▪️لطفا پسورد پنل را وارد کنید:");
    exit();
}
if(preg_match('/^editServerPanePassword(.*)/',$userInfo['step'],$match) and $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    sendMessage("⏳ در حال ورود به اکانت ...");
    $data = json_decode($match[1],true);

    $rowId = $data['rowId'];
    $panel_url = $data['panel_url'];
    $serverName = $data['panel_user'];
    $serverPass = $text;
    
    
    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id` = ?");
    $stmt->bind_param('i', $rowId);
    $stmt->execute();
    $serverInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$serverInfo){setUser();sendMessage('پنل پیدا نشد.');exit;}
    $serverType = strtolower(trim((string)$serverInfo['type']));
    $loginResponse['success'] = false;
    
    if($serverType === "pasarguard"){
        require_once __DIR__.'/delta_pg_edit_login.php';
        $loginResponse=deltaPgEditLogin((string)$panel_url,(string)$serverName,(string)$serverPass);
        if(!empty($loginResponse['success'])){
            $panel_url=$loginResponse['base'];$serverName=$loginResponse['username'];
        }
    }elseif($serverType == "marzban"){
        $loginUrl = $panel_url .'/api/admin/token';
        $postFields = array(
            'username' => $serverName,
            'password' => $serverPass
        );
        
        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $loginUrl);
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($curl, CURLOPT_POST, 1);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
        curl_setopt($curl, CURLOPT_HTTPHEADER, array(
                'Content-Type: application/x-www-form-urlencoded',
                'accept: application/json'
            ));
        $response = json_decode(curl_exec($curl),true);
        
        if(curl_error($curl)){
            $loginResponse = ['success' => false, 'error'=>curl_error($curl)];
        }
        curl_close($curl);
    
        if(isset($response['access_token'])){
            $loginResponse['success'] = true;
        }
    }else{
        $loginUrl = $panel_url . '/login';
        $postFields = array(
            "username" => $serverName,
            "password" => $serverPass
            );
    
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $loginUrl);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15); 
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
        $loginResponse = json_decode(curl_exec($ch),true);
        curl_close($ch);
    }
    
    if(empty($loginResponse['success'])){
        if($serverType==='pasarguard')sendMessage(deltaPgEditError($loginResponse),$removeKeyboard);
        else sendMessage('⚠️ ورود به پنل تأیید نشد. آدرس، اطلاعات ورود و ارتباط شبکه را بررسی کنید.',$removeKeyboard);
    }
    else{
        $stmt = $connection->prepare("UPDATE `server_config` SET `panel_url` = ?, `username` = ?, `password` = ? WHERE `id` = ?");
        $stmt->bind_param("sssi", $panel_url, $serverName, $serverPass, $rowId);
        $stmt->execute();
        $stmt->close();
        
        sendMessage("اطلاعات ورود سرور با موفقیت عوض شد",$removeKeyboard);
    }
    setUser();
    $keys = getServerConfigKeys($rowId);
    sendMessage('☑️ مدیریت سرور ها:',$keys);
    exit;
}
if(preg_match('/^(deltadeleteserver|yesDeleteServer)(\d+)$/D',(string)$data,$match)){
    $sid=(int)$match[2];
    if(!deltaServerDeleteAllowed((int)$from_id,(int)$chat_id,(int)$admin,$userInfo['isAdmin']??0,$permissions??null)){
        answerQuery('دسترسی حذف سرور ندارید.',true);exit;
    }
    // A child callback must never fall back to the mother database.
    if(!empty($isChildBot)&&($dbName===$mainDbName||$dbName!==($childBotRow['db_name']??null))){
        answerQuery('دیتابیس مستقل نمایندگی معتبر نیست.',true);exit;
    }
    answerQuery();
    $back=json_encode(['inline_keyboard'=>[[['text'=>'🔙 مدیریت سرورها','callback_data'=>'nextServerPage0']]]],JSON_UNESCAPED_UNICODE);
    try{
        if($match[1]==='deltadeleteserver'){
            deltaServerDeleteCheck($connection,$dbName,$sid);
            sendMessage("⚠️ حذف سرور #".$sid." فقط از همین ربات انجام می‌شود.\nهیچ حسابی در پنل اصلی حذف و هیچ سهمیه‌ای برگردانده نمی‌شود.\nآیا مطمئن هستید؟",json_encode(['inline_keyboard'=>[
                [['text'=>'✅ حذف سرور','callback_data'=>'yesDeleteServer'.$sid],['text'=>'❌ انصراف','callback_data'=>'showServerSettings'.$sid.'_0']]
            ]],JSON_UNESCAPED_UNICODE));exit;
        }
        deltaMoveExclusive(fn()=>deltaServerDelete($connection,$dbName,$sid,$mainDbName,(int)($currentBotInstanceId??0)));
        sendMessage("✅ سرور #".$sid." از همین ربات حذف شد.",$back);
        sendMessage('☑️ مدیریت سرور ها:',getServerListKeys());exit;
    }catch(DeltaMoveBlocked $e){
        sendMessage('⚠️ '.$e->getMessage(),$back);exit;
    }catch(Throwable $e){
        error_log('Delta server delete failed: '.(int)$e->getCode());
        sendMessage('❌ حذف سرور تأیید نشد؛ هیچ حذف ناقص عمدی انجام نشد. دوباره فهرست را بررسی کنید.',$back);exit;
    }
}
if(preg_match('/^editServer(\D+)(\d+)/',$data,$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    switch($match[1]){
        case "Name":
            $txt ="اسم";
            break;
        case "Max":
            $txt = "ظرفیت";
            break; 
        case "Remark":
            $txt ="ریمارک";
            break;
        case "Flag":
            $txt = "پرچم"; 
            break;
        default:
            $txt = str_replace("_", " ", $match[1]);
            $end = "برای خالی کردن متن /empty را وارد کنید";
            break;
    }
    delMessage();
    sendMessage("🔘|لطفا " . $txt . " جدید را وارد کنید" . $end,$cancelKey);
    setUser($data);
    exit();
}
if(preg_match('/^editServer(\D+)(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    switch($match[1]){
        case "Name":
            $sql = "UPDATE `server_info` SET `title`";
            break;
        case "Flag":
            $sql = "UPDATE `server_info` SET `flag`";
            break;
        case "Remark":
            $sql = "UPDATE `server_info` SET `remark`";
            break;
        case "Max":
            $sql = "UPDATE `server_info` SET `ucount`";
            break;
    }
    
    if($text == "/empty"){
        $stmt = $connection->prepare("$sql IS NULL WHERE `id`=?");
        $stmt->bind_param("i", $match[2]);
        $stmt->execute();
        $stmt->close();
    }else{
        $stmt = $connection->prepare("$sql=? WHERE `id`=?");
        $stmt->bind_param("si",$text, $match[2]);
        $stmt->execute();
        $stmt->close();
    }
    
    sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
    setUser();
    
    $keys = getServerConfigKeys($match[2]);
    sendMessage("مدیریت سرور $cname",$keys);
    exit();
}
if(preg_match('/^editsServer(\D+)(\d+)/',$data,$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $txt = $match[1] == 'sub_base_url' ? 'دامنه ساب پنل' : str_replace("_", " ", $match[1]);
    delMessage();
    sendMessage("🔘|لطفا " . $txt . " جدید را وارد کنید\nبرای خالی کردن متن /empty را وارد کنید",$cancelKey);
    setUser($data);
    exit();
}
if(preg_match('/^editsServer(\D+)(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if($text == "/empty"){
        if($match[1] == "sni") $stmt = $connection->prepare("UPDATE `server_config` SET `sni` = '' WHERE `id`=?");
        elseif($match[1] == "header_type") $stmt = $connection->prepare("UPDATE `server_config` SET `header_type` = 'none' WHERE `id`=?");
        elseif($match[1] == "request_header") $stmt = $connection->prepare("UPDATE `server_config` SET `request_header` = '' WHERE `id`=?");
        elseif($match[1] == "response_header") $stmt = $connection->prepare("UPDATE `server_config` SET `response_header` = '' WHERE `id`=?");
        elseif($match[1] == "security") $stmt = $connection->prepare("UPDATE `server_config` SET `security` = 'none' WHERE `id`=?");
        elseif($match[1] == "tlsSettings") $stmt = $connection->prepare("UPDATE `server_config` SET `tlsSettings` = '' WHERE `id`=?");
        elseif($match[1] == "sub_base_url") $stmt = $connection->prepare("UPDATE `server_config` SET `sub_base_url` = '' WHERE `id`=?");

        $stmt->bind_param("i", $match[2]);
    }else{
        if($match[1] == "sni") $stmt = $connection->prepare("UPDATE `server_config` SET `sni`=? WHERE `id`=?");
        elseif($match[1] == "header_type"){
            if($text != "http" && $text != "none"){
                sendMessage("برای نوع header type فقط none و یا http مجاز است");
                exit();
            }else $stmt = $connection->prepare("UPDATE `server_config` SET `header_type`=? WHERE `id`=?");
        }
        elseif($match[1] == "request_header") $stmt = $connection->prepare("UPDATE `server_config` SET `request_header`=? WHERE `id`=?");
        elseif($match[1] == "response_header") $stmt = $connection->prepare("UPDATE `server_config` SET `response_header`=? WHERE `id`=?");
        elseif($match[1] == "security"){
            if($text != "tls" && $text != "none" && $text != "xtls"){
                sendMessage("برای نوع security فقط tls یا xtls و یا هم none مجاز است");
                exit();
            }else $stmt = $connection->prepare("UPDATE `server_config` SET `security`=? WHERE `id`=?");
        }
        elseif($match[1] == "tlsSettings") $stmt = $connection->prepare("UPDATE `server_config` SET `tlsSettings`=? WHERE `id`=?");
        elseif($match[1] == "sub_base_url") {
            $text = xuiNormalizeSubBaseUrl($text);
            $stmt = $connection->prepare("UPDATE `server_config` SET `sub_base_url`=? WHERE `id`=?");
        }
        $stmt->bind_param("si",$text, $match[2]);
    }
    $stmt->execute();
    $stmt->close();
    
    sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
    setUser();
    
    $keys = getServerConfigKeys($match[2]);
    sendMessage("مدیریت سرور $cname",$keys);
    exit();
}
if(preg_match('/^editServer(\D+)(\d+)/',$data,$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    switch($match[1]){
        case "Name":
            $txt ="اسم";
            break;
        case "Max":
            $txt = "ظرفیت";
            break;
        case "Remark":
            $txt ="ریمارک";
            break;
        case "Flag":
            $txt = "پرچم";
            break;
    }
    delMessage();
    sendMessage("🔘|لطفا " . $txt . " جدید را وارد کنید",$cancelKey);
    setUser($data);
}
if(preg_match('/^editServer(\D+)(\d+)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    switch($match[1]){
        case "Name":
            $stmt = $connection->prepare("UPDATE `server_info` SET `title`=? WHERE `id`=?");
            break;
        case "Max":
            $stmt = $connection->prepare("UPDATE `server_info` SET `ucount`=? WHERE `id`=?");
            break;
        case "Remark":
            $stmt = $connection->prepare("UPDATE `server_info` SET `remark`=? WHERE `id`=?");
            break;
        case "Flag":
            $stmt = $connection->prepare("UPDATE `server_info` SET `flag`=? WHERE `id`=?");
            break;
    }
    
    $stmt->bind_param("si",$text, $match[2]);
    $stmt->execute();
    $stmt->close();
    
    sendMessage($mainValues['saved_successfuly'],$removeKeyboard);
    setUser();
    
    $keys = getServerConfigKeys($match[2]);
    sendMessage("مدیریت سرور $cname",$keys);
}
if($data=="discount_codes" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id,"مدیریت کد های تخفیف",getDiscountCodeKeys());
}
if($data=="addPrivateDiscountCode" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("🔐 متن کد تخفیف اختصاصی را ارسال کنید (مثلاً DELTA-SIAVASH):",$cancelKey);
    setUser("privateDiscountCodeText");
}
if(($userInfo['step'] ?? '') == "privateDiscountCodeText" && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $code=trim((string)$text);
    if($code==='' || strlen($code)>80){ sendMessage("کد معتبر نیست. حداکثر ۸۰ کاراکتر بفرستید."); }
    else{
        $stmt=$connection->prepare("SELECT id FROM discounts WHERE hash_id=? LIMIT 1"); $stmt->bind_param("s",$code); $stmt->execute(); $exists=$stmt->get_result()->num_rows>0; $stmt->close();
        if($exists) sendMessage("این کد قبلاً وجود دارد؛ یک کد دیگر بفرستید.");
        else{ setUser("privateDiscountUser|".base64_encode($code)); sendMessage("👤 آیدی عددی کاربری که فقط مجاز به استفاده از این کد است را ارسال کنید:"); }
    }
}
if(preg_match('/^privateDiscountUser\|(.+)$/',$userInfo['step'] ?? '',$m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(!ctype_digit(trim((string)$text)) || (int)$text<=0){ sendMessage("فقط آیدی عددی معتبر ارسال کنید."); }
    else{
        $d=['code'=>base64_decode($m[1]),'user_id'=>(int)$text];
        setUser("privateDiscountAmount|".base64_encode(json_encode($d,JSON_UNESCAPED_UNICODE)));
        sendMessage("🔘 مقدار تخفیف را وارد کنید. برای درصد علامت % را کنار عدد بگذارید؛ در غیر این صورت مبلغ به تومان است.");
    }
}
if(preg_match('/^privateDiscountAmount\|(.+)$/',$userInfo['step'] ?? '',$m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $d=json_decode(base64_decode($m[1]),true); $raw=trim(str_replace('%','',(string)$text));
    if(!ctype_digit($raw) || (int)$raw<=0 || (strpos((string)$text,'%')!==false && (int)$raw>100)){ sendMessage("مقدار باید مثبت باشد؛ درصد بین ۱ تا ۱۰۰ مجاز است."); }
    else{
        $d['type']=strpos((string)$text,'%')!==false?'percent':'amount'; $d['amount']=(int)$raw;
        setUser("privateDiscountDate|".base64_encode(json_encode($d,JSON_UNESCAPED_UNICODE)));
        sendMessage("مدت زمان این تخفیف را به روز وارد کنید؛ برای نامحدود 0 بفرستید.");
    }
}
if(preg_match('/^privateDiscountDate\|(.+)$/',$userInfo['step'] ?? '',$m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(!ctype_digit(trim((string)$text))){ sendMessage("فقط تعداد روز صفر یا بیشتر بفرستید."); }
    else{
        $d=json_decode(base64_decode($m[1]),true); $d['date']=(int)$text===0?0:time()+((int)$text*86400);
        setUser("privateDiscountCount|".base64_encode(json_encode($d,JSON_UNESCAPED_UNICODE)));
        sendMessage("تعداد استفاده کل کد را وارد کنید؛ برای نامحدود 0 بفرستید.");
    }
}
if(preg_match('/^privateDiscountCount\|(.+)$/',$userInfo['step'] ?? '',$m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(!ctype_digit(trim((string)$text))){ sendMessage("فقط عدد صفر یا بیشتر بفرستید."); }
    else{
        $d=json_decode(base64_decode($m[1]),true); $d['count']=(int)$text>0?(int)$text:-1;
        setUser("privateDiscountCanUse|".base64_encode(json_encode($d,JSON_UNESCAPED_UNICODE)));
        sendMessage("تعداد استفاده مجاز برای همان کاربر را وارد کنید؛ برای نامحدود 0 بفرستید.");
    }
}
if(preg_match('/^privateDiscountCanUse\|(.+)$/',$userInfo['step'] ?? '',$m) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(!ctype_digit(trim((string)$text))){ sendMessage("فقط عدد صفر یا بیشتر بفرستید."); }
    else{
        $d=json_decode(base64_decode($m[1]),true); $can=(int)$text>0?(int)$text:-1;
        $stmt=$connection->prepare("INSERT INTO discounts (hash_id,type,amount,expire_date,expire_count,can_use) VALUES (?,?,?,?,?,?)");
        $stmt->bind_param("ssiiii",$d['code'],$d['type'],$d['amount'],$d['date'],$d['count'],$can); $stmt->execute(); $stmt->close();
        if(function_exists('deltaSetDiscountOwner')) deltaSetDiscountOwner($d['code'],(int)$d['user_id']);
        setUser();
        sendMessage("✅ کد اختصاصی <code>".htmlspecialchars($d['code'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')."</code> فقط برای کاربر <code>".(int)$d['user_id']."</code> ساخته شد.",$removeKeyboard,"HTML");
        sendMessage("مدیریت کد های تخفیف",getDiscountCodeKeys());
    }
}

if($data=="addDiscountCode" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    delMessage();
    sendMessage("🔘|لطفا مقدار تخفیف را وارد کنید\nبرای درصد علامت % را در کنار عدد وارد کنید در غیر آن مقدار تخفیف به تومان محاسبه میشود",$cancelKey);
    setUser($data);
}
if($userInfo['step'] == "addDiscountCode" && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $dInfo = array();
    $dInfo['type'] = 'amount';
    if(strstr($text, "%")) $dInfo['type'] = 'percent';
    $text = trim(str_replace("%", "", $text));
    if(is_numeric($text)){
        $dInfo['amount'] = $text;
        setUser("addDiscountDate" . json_encode($dInfo,JSON_UNESCAPED_UNICODE));
        sendMessage("🔘|لطفا مدت زمان این تخفیف را به روز وارد کنید\nبرای نامحدود بودن 0 وارد کنید");
    }else sendMessage("🔘|لطفا فقط عدد و یا درصد بفرستید");
}
if(preg_match('/^addDiscountDate(.*)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(is_numeric($text)){
        $dInfo = json_decode($match[1],true);
        $dInfo['date'] = $text != 0?time() + ($text * 24 * 60 * 60):0;
        
        setUser("addDiscountCount" . json_encode($dInfo,JSON_UNESCAPED_UNICODE));
        sendMessage("🔘|لطفا تعداد استفاده این تخفیف را وارد کنید\nبرای نامحدود بودن 0 وارد کنید");
    }else sendMessage("🔘|لطفا فقط عدد بفرستید");
}
if(preg_match('/^addDiscountCount(.*)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(is_numeric($text)){ 
        $dInfo = json_decode($match[1],true);
        $dInfo['count'] = $text>0?$text:-1;
        
        setUser('addDiscountCanUse' . json_encode($dInfo,JSON_UNESCAPED_UNICODE));
        sendMessage("لطفا تعداد استفاده هر یوزر را وارد کنید");
    }else sendMessage("🔘|لطفا فقط عدد بفرستید");
}
if(preg_match('/^addDiscountCanUse(.*)/',$userInfo['step'],$match) && $text != $buttonValues['cancel'] && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    if(is_numeric($text)){ 
        $dInfo = json_decode($match[1],true);
        $dInfo['can_use'] = $text>0?$text:-1;
         
        $hashId = RandomString();
        
        $stmt = $connection->prepare("INSERT INTO `discounts` (`hash_id`, `type`, `amount`, `expire_date`, `expire_count`, `can_use`)
                                        VALUES (?,?,?,?,?,?)");
        $stmt->bind_param("ssiiii", $hashId, $dInfo['type'], $dInfo['amount'], $dInfo['date'], $dInfo['count'], $dInfo['can_use']);
        $stmt->execute();
        $stmt->close();
        sendMessage("کد تخفیف جدید (<code>$hashId</code>) با موفقیت ساخته شد",$removeKeyboard,"HTML");
        setUser();
        sendMessage("مدیریت کد های تخفیف",getDiscountCodeKeys());
    }else sendMessage("🔘|لطفا فقط عدد بفرستید");
}
if(preg_match('/^delDiscount(\d+)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $lookup=$connection->prepare("SELECT hash_id FROM discounts WHERE id=? LIMIT 1");
    $lookup->bind_param('i',$match[1]); $lookup->execute();
    $oldCode=$lookup->get_result()->fetch_assoc()['hash_id']??null; $lookup->close();
    $stmt = $connection->prepare("DELETE FROM `discounts` WHERE `id` = ?");
    $stmt->bind_param("i", $match[1]);
    $stmt->execute();
    $stmt->close();
    if($oldCode!==null) upsertSettingValue('DISCOUNT_OWNER_'.strtoupper(trim((string)$oldCode)),'0');
    
    alert("کد تخفیف مورد نظر با موفقیت حذف شد");
    smartSendOrEdit($message_id,"مدیریت کد های تخفیف",getDiscountCodeKeys());
}
if(preg_match('/^copyHash(.*)/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    sendMessage("<code>" . $match[1] . "</code>",null,"HTML");
}
if(preg_match('/^copyDiscountId(\d+)$/',$data,$match) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $stmt=$connection->prepare('SELECT hash_id FROM discounts WHERE id=? LIMIT 1');
    $stmt->bind_param('i',$match[1]); $stmt->execute(); $row=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$row){ alert('کد پیدا نشد.',true); exit; }
    $code=(string)$row['hash_id']; $owner=deltaDiscountOwner($code);
    sendMessage('🔖 کد: <code>'.htmlspecialchars($code,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</code>'.($owner>0?"\n👤 مخصوص کاربر: <code>{$owner}</code>":''),null,'HTML');
    exit;
}

// ---------------- Inactive users management (main + reseller bots)
function deltaInactiveGetServerTitle($sid){
    global $connection;
    $sid=(int)$sid;
    $q=$connection->query("SELECT sc.id, COALESCE(si.title, si.remark, CONCAT('Panel #', sc.id)) AS title FROM server_config sc LEFT JOIN server_info si ON si.id=sc.id WHERE sc.id={$sid} LIMIT 1");
    if($q && $q->num_rows>0) return $q->fetch_assoc()['title'];
    return "Panel #".$sid;
}
function deltaInactiveStatus($order){
    global $connection;
    if(!$order) return null;
    $server_id=(int)$order['server_id']; $uuid=$order['uuid']??''; $remark=$order['remark']??''; $inboundId=(int)($order['inbound_id']??0);
    $stmt=$connection->prepare("SELECT `type` FROM `server_config` WHERE `id`=? LIMIT 1");
    $stmt->bind_param('i',$server_id); $stmt->execute(); $server=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$server) return null;
    if($server['type']==='marzban'){
        $u=getMarzbanUser($server_id,$remark);
        if(!$u || isset($u->detail) || isset($u->success) && $u->success===false) return null;
        return (($u->status??'')==='active');
    }
    $json=getJson($server_id);
    if(!$json || empty($json->success) || !isset($json->obj)) return null;
    foreach($json->obj as $row){
        if($inboundId>0 && (int)$row->id !== $inboundId) continue;
        $settings=xuiDecodeField($row->settings);
        if(!$settings || !isset($settings->clients)) continue;
        foreach($settings->clients as $client){
            $cid=$client->id ?? ($client->password ?? '');
            $email=$client->email ?? '';
            if(($uuid!=='' && (string)$cid===(string)$uuid) || ($remark!=='' && (string)$email===(string)$remark)){
                $enabled = isset($client->enable) ? (bool)$client->enable : true;
                if(isset($row->enable) && $inboundId==0) $enabled = $enabled && (bool)$row->enable;
                if(isset($row->clientStats) && is_array($row->clientStats)){
                    foreach($row->clientStats as $st){
                        if(isset($st->email) && (string)$st->email===(string)$email && isset($st->enable)) $enabled = $enabled && (bool)$st->enable;
                    }
                }
                return $enabled;
            }
        }
        if($inboundId==0) continue;
    }
    return null;
}

function deltaPanelLoginCookies($server_info){
    $panel_url = rtrim($server_info['panel_url'], '/');
    $loginPaths=['/login','/panel/login','/xui/login'];
    $credentials=['username'=>$server_info['username'], 'password'=>$server_info['password']];
    $lastErr='';
    foreach($loginPaths as $loginPath){
        foreach([false,true] as $asJson){
            $curl = curl_init();
            $headers=$asJson ? ['Content-Type: application/json','Accept: application/json, text/plain, */*'] : ['Content-Type: application/x-www-form-urlencoded; charset=UTF-8','Accept: application/json, text/plain, */*'];
            $fields=$asJson ? json_encode($credentials,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : http_build_query($credentials);
            curl_setopt_array($curl,[
                CURLOPT_URL=>$panel_url.$loginPath,
                CURLOPT_FOLLOWLOCATION=>1,
                CURLOPT_RETURNTRANSFER=>1,
                CURLOPT_POST=>1,
                CURLOPT_CONNECTTIMEOUT=>8,
                CURLOPT_TIMEOUT=>15,
                CURLOPT_POSTFIELDS=>$fields,
                CURLOPT_HEADER=>1,
                CURLOPT_SSL_VERIFYHOST=>false,
                CURLOPT_SSL_VERIFYPEER=>false,
                CURLOPT_HTTPHEADER=>$headers
            ]);
            $response = curl_exec($curl);
            if($response === false){ $lastErr=curl_error($curl); curl_close($curl); continue; }
            $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
            $header = substr($response, 0, $header_size);
            $body = substr($response, $header_size);
            preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
            $cookies = [];
            foreach($matches[1] as $item){ parse_str($item, $cookie); $cookies = array_merge($cookies, $cookie); }
            $loginResponse = json_decode($body, true);
            if(isset($loginResponse['success']) && !$loginResponse['success']){ curl_close($curl); continue; }
            if($cookies){
                return [$curl, implode('; ', array_map(function($k,$v){ return $k.'='.$v; }, array_keys($cookies), $cookies)), null];
            }
            curl_close($curl);
        }
    }
    return [null, null, 'کوکی یا نشست معتبر از پنل دریافت نشد'.($lastErr?' | '.$lastErr:'')];
}

function deltaFindXuiClientInPanel($server_id,$inboundId,$uuid,$remark){
    $json=getJson($server_id);
    if(!$json || empty($json->success) || !isset($json->obj)) return null;
    foreach($json->obj as $row){
        if((int)$inboundId>0 && (int)$row->id !== (int)$inboundId) continue;
        $settings=xuiDecodeAssoc($row->settings);
        if(!isset($settings['clients']) || !is_array($settings['clients'])) continue;
        foreach($settings['clients'] as $key=>$client){
            $cid=(string)($client['id'] ?? ($client['password'] ?? ''));
            $email=(string)($client['email'] ?? '');
            if(($uuid!=='' && $uuid!=='0' && $cid===(string)$uuid) || ($remark!=='' && $email===(string)$remark)){
                return ['row'=>$row,'settings'=>$settings,'client_key'=>$key,'client'=>$client,'uuid'=>$cid,'email'=>$email];
            }
        }
        if((int)$inboundId===0) continue;
    }
    return null;
}

function deltaXuiPostClientOrInbound($server_info,$row,$settings,$client_key,$oldUuid){
    // Compatible updater for mhsanaei/3x-ui and older x-ui forks.
    // Tries the official 3x-ui API first: /panel/api/inbounds/updateClient/{uuid}
    // Then falls back to older panel/xui routes and finally full inbound update.
    $serverType=$server_info['type'] ?? '';
    $panel_url=rtrim($server_info['panel_url'],'/');
    $inboundId=(int)($row->id ?? 0);
    if($inboundId<=0) return (object)['success'=>false,'msg'=>'شناسه اینباند نامعتبر است'];
    if(!isset($settings['clients'][$client_key])) return (object)['success'=>false,'msg'=>'کلاینت پیدا نشد'];
    $editedClient=$settings['clients'][$client_key];

    [$curl,$cookie,$loginErr]=deltaPanelLoginCookies($server_info);
    if($loginErr) return (object)['success'=>false,'msg'=>$loginErr];

    $clientSettingsJson=json_encode(['clients'=>[$editedClient]], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $allSettings=$settings;
    $allSettings['clients']=array_values($allSettings['clients']);
    $fullSettingsJson=json_encode($allSettings, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $fullData=[
        'up'=>(int)($row->up??0),
        'down'=>(int)($row->down??0),
        'total'=>(int)($row->total??0),
        'remark'=>(string)($row->remark??''),
        'enable'=>isset($row->enable)?(bool)$row->enable:true,
        'expiryTime'=>(int)($row->expiryTime??0),
        'listen'=>(string)($row->listen??''),
        'port'=>(int)($row->port??0),
        'protocol'=>(string)($row->protocol??''),
        'settings'=>$fullSettingsJson,
        'streamSettings'=>(string)($row->streamSettings??'{}'),
        'sniffing'=>(string)($row->sniffing??'{}')
    ];

    $attempts=[];
    $uuidEnc=rawurlencode((string)$oldUuid);
    foreach(["/panel/api/inbounds/updateClient/$uuidEnc", "/xui/API/inbounds/updateClient/$uuidEnc", "/panel/inbound/updateClient/$uuidEnc", "/xui/inbound/updateClient/$uuidEnc"] as $path){
        $attempts[]=['url'=>$panel_url.$path,'payload'=>['id'=>$inboundId,'settings'=>$clientSettingsJson],'json'=>true];
        $attempts[]=['url'=>$panel_url.$path,'payload'=>['id'=>$inboundId,'settings'=>$clientSettingsJson],'json'=>false];
    }
    foreach(["/panel/api/inbounds/update/$inboundId", "/panel/inbound/update/$inboundId", "/xui/inbound/update/$inboundId"] as $path){
        $attempts[]=['url'=>$panel_url.$path,'payload'=>$fullData,'json'=>false];
        $attempts[]=['url'=>$panel_url.$path,'payload'=>$fullData,'json'=>true];
    }

    $lastRaw=''; $lastErr=''; $lastHttp=0; $lastMsg='';
    foreach($attempts as $a){
        $headers=['User-Agent: Mozilla/5.0','Accept: application/json, text/plain, */*','X-Requested-With: XMLHttpRequest','Cookie: '.$cookie];
        $postFields=$a['json'] ? json_encode($a['payload'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : http_build_query($a['payload']);
        $headers[]=$a['json'] ? 'Content-Type: application/json' : 'Content-Type: application/x-www-form-urlencoded; charset=UTF-8';
        curl_setopt_array($curl,[
            CURLOPT_URL=>$a['url'],
            CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_ENCODING=>'',
            CURLOPT_MAXREDIRS=>5,
            CURLOPT_CONNECTTIMEOUT=>8,
            CURLOPT_TIMEOUT=>20,
            CURLOPT_FOLLOWLOCATION=>true,
            CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST=>'POST',
            CURLOPT_POSTFIELDS=>$postFields,
            CURLOPT_SSL_VERIFYHOST=>false,
            CURLOPT_SSL_VERIFYPEER=>false,
            CURLOPT_HEADER=>false,
            CURLOPT_HTTPHEADER=>$headers
        ]);
        $raw=curl_exec($curl);
        $lastErr=curl_error($curl);
        $lastHttp=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE);
        $lastRaw=(string)$raw;
        if($raw===false || trim((string)$raw)==='') continue;
        $res=json_decode($raw);
        if($res && isset($res->success)){
            if($res->success){ curl_close($curl); return $res; }
            $lastMsg=(string)($res->msg ?? $res->message ?? '');
            continue;
        }
        // Some old panels return plain text containing success:true
        if(preg_match('/"?success"?\s*[:=]\s*true/i', (string)$raw)){
            curl_close($curl); return (object)['success'=>true];
        }
    }
    curl_close($curl);
    if($lastErr) return (object)['success'=>false,'msg'=>'خطای اتصال به پنل: '.$lastErr];
    if($lastMsg!=='') return (object)['success'=>false,'msg'=>$lastMsg];
    $sample=trim(strip_tags((string)$lastRaw));
    if(strlen($sample)>180) $sample=substr($sample,0,180).'...';
    return (object)['success'=>false,'msg'=>'پنل تغییر را نپذیرفت. HTTP: '.$lastHttp.($sample!==''?' | پاسخ: '.$sample:'')];
}

function deltaXuiSetClientStateDirect($order,$wantActive){
    global $connection;
    $server_id=(int)$order['server_id']; $inboundId=(int)($order['inbound_id']??0); $uuid=(string)($order['uuid']??''); $remark=(string)($order['remark']??'');
    $found=deltaFindXuiClientInPanel($server_id,$inboundId,$uuid,$remark);
    if(!$found) return (object)['success'=>false,'msg'=>'اشتراک در پنل پیدا نشد'];
    $stmt=$connection->prepare("SELECT * FROM server_config WHERE id=? LIMIT 1"); $stmt->bind_param('i',$server_id); $stmt->execute(); $server_info=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$server_info) return (object)['success'=>false,'msg'=>'پنل پیدا نشد'];
    $settings=$found['settings']; $key=$found['client_key']; $oldUuid=$found['uuid'];
    if(!isset($settings['clients'][$key]['subId']) && ($server_info['type']=='sanaei' || $server_info['type']=='alireza')) $settings['clients'][$key]['subId']=RandomString(16);
    $settings['clients'][$key]['enable']=(bool)$wantActive;
    return deltaXuiPostClientOrInbound($server_info,$found['row'],$settings,$key,$oldUuid);
}

function deltaXuiRenewClientDirect($order){
    global $connection;
    $server_id=(int)$order['server_id']; $inboundId=(int)($order['inbound_id']??0); $uuid=(string)($order['uuid']??''); $remark=(string)($order['remark']??'');
    $found=deltaFindXuiClientInPanel($server_id,$inboundId,$uuid,$remark);
    if(!$found) return (object)['success'=>false,'msg'=>'اشتراک در پنل پیدا نشد'];
    $stmt=$connection->prepare("SELECT * FROM server_config WHERE id=? LIMIT 1"); $stmt->bind_param('i',$server_id); $stmt->execute(); $server_info=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$server_info) return (object)['success'=>false,'msg'=>'پنل پیدا نشد'];
    $settings=$found['settings']; $key=$found['client_key']; $oldUuid=$found['uuid']; $protocol=$found['row']->protocol ?? '';
    $newUuid=generateRandomString(42,$protocol);
    if($protocol=='trojan') $settings['clients'][$key]['password']=$newUuid; else $settings['clients'][$key]['id']=$newUuid;
    if($server_info['type']=='sanaei' || $server_info['type']=='alireza') $settings['clients'][$key]['subId']=RandomString(16);
    $settings['clients'][$key]['enable']=true;
    $res=deltaXuiPostClientOrInbound($server_info,$found['row'],$settings,$key,$oldUuid);
    if($res && !empty($res->success)){ $res->newUuid=$newUuid; $res->row=$found['row']; return $res; }
    return $res;
}

function deltaSetMarzbanStateExact($server_id,$remark,$wantActive){
    $token = getMarzbanToken($server_id);
    if(isset($token->detail)) return (object)['success'=>false,'msg'=>$token->detail];
    $configInfo = getMarzbanUser($server_id, $remark, $token);
    if(!$configInfo || isset($configInfo->detail)){
        $detail=$configInfo->detail ?? 'کاربر در مرزبان پیدا نشد';
        return (object)['success'=>false,'msg'=>is_object($detail)?implode('-',(array)$detail):$detail];
    }
    $current = ($configInfo->status ?? '') === 'active';
    if($current === (bool)$wantActive) return (object)['success'=>true,'already'=>true];
    return changeMarzbanState($server_id,$remark);
}
function deltaSetXuiStateExact($order,$wantActive){
    // تنظیم مستقیم وضعیت کلاینت، نه toggle؛ برای اینکه دکمه غیرفعال‌سازی/فعال‌سازی دقیقاً همان کاری را انجام دهد که مدیر زده است.
    $res=deltaXuiSetClientStateDirect($order,$wantActive);
    if($res && isset($res->success) && $res->success) return (object)['success'=>true];
    if($res && isset($res->msg)) return (object)['success'=>false,'msg'=>$res->msg];
    return (object)['success'=>false,'msg'=>'عملیات پنل ناموفق بود'];
}
function deltaInactiveSetState($order,$wantActive){
    global $connection;
    $server_id=(int)$order['server_id']; $remark=(string)($order['remark']??'');
    $stmt=$connection->prepare("SELECT `type` FROM `server_config` WHERE `id`=? LIMIT 1");
    $stmt->bind_param('i',$server_id); $stmt->execute(); $server=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$server) return (object)['success'=>false,'msg'=>'پنل پیدا نشد'];
    if($server['type']==='marzban') return deltaSetMarzbanStateExact($server_id,$remark,$wantActive);
    return deltaSetXuiStateExact($order,$wantActive);
}
function deltaInactiveOrdersForServer($sid){
    // Fast inactive scanner: read the panel once, then compare all bot orders locally.
    global $connection;
    $sid=(int)$sid; $out=[];
    $json=getJson($sid);
    if(!$json || empty($json->success) || !isset($json->obj)) return $out;
    $clientStateByUuid=[]; $clientStateByEmail=[];
    foreach($json->obj as $row){
        $inboundEnabled = isset($row->enable) ? (bool)$row->enable : true;
        $settings=xuiDecodeField($row->settings);
        if(!$settings || !isset($settings->clients) || !is_array($settings->clients)) continue;
        foreach($settings->clients as $client){
            $uuid=(string)($client->id ?? ($client->password ?? ''));
            $email=(string)($client->email ?? '');
            $enabled = isset($client->enable) ? (bool)$client->enable : true;
            $enabled = $enabled && $inboundEnabled;
            if(isset($row->clientStats) && is_array($row->clientStats) && $email!==''){
                foreach($row->clientStats as $st){
                    if(isset($st->email) && (string)$st->email===$email && isset($st->enable)){
                        $enabled = $enabled && (bool)$st->enable;
                    }
                }
            }
            if($uuid!=='') $clientStateByUuid[$uuid]=$enabled;
            if($email!=='') $clientStateByEmail[$email]=$enabled;
        }
    }
    $stmt=$connection->prepare("SELECT * FROM orders_list WHERE server_id=? ORDER BY id DESC LIMIT 500");
    $stmt->bind_param('i',$sid); $stmt->execute(); $q=$stmt->get_result();
    while($o=$q->fetch_assoc()){
        $uuid=(string)($o['uuid']??''); $remark=(string)($o['remark']??'');
        $found=false; $enabled=true;
        if($uuid!=='' && isset($clientStateByUuid[$uuid])){ $found=true; $enabled=$clientStateByUuid[$uuid]; }
        elseif($remark!=='' && isset($clientStateByEmail[$remark])){ $found=true; $enabled=$clientStateByEmail[$remark]; }
        if($found && $enabled===false) $out[]=$o;
    }
    $stmt->close();
    return $out;
}
function deltaInactiveOrdersKeyboard($sid){
    $sid=(int)$sid; $rows=[];
    $rows[]=[['text'=>'✅ فعال کردن همه','callback_data'=>'inactiveEnableAllAsk'.$sid]];
    $inactive=deltaInactiveOrdersForServer($sid);
    foreach($inactive as $o){
        $title=trim($o['remark'])!==''?$o['remark']:("اشتراک #".$o['id']);
        $rows[]=[['text'=>'🚫 '.$title,'callback_data'=>'inactiveOrder'.$o['id']]];
        if(count($rows)>=90) break;
    }
    if(count($inactive)===0){
        $rows[]=[['text'=>'✅ کاربر خاموشی پیدا نشد','callback_data'=>'deltach']];
    }
    $rows[]=[['text'=>'🔄 بروزرسانی لیست','callback_data'=>'inactiveList'.$sid]];
    $rows[]=[['text'=>'🔙 برگشت','callback_data'=>'inactivePanel'.$sid]];
    return json_encode(['inline_keyboard'=>$rows]);
}
function deltaInactiveRenewXuiSafe($order,$found){
    global $connection;
    $server_id=(int)$order['server_id']; $inboundId=(int)($order['inbound_id']??0);
    $stmt=$connection->prepare("SELECT * FROM server_config WHERE id=? LIMIT 1");
    $stmt->bind_param('i',$server_id); $stmt->execute(); $server_info=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$server_info) return (object)['success'=>false,'msg'=>'پنل پیدا نشد'];
    $row=$found['row']; $settings=$found['settings']; $client_key=$found['client_key']; $oldUuid=$found['uuid'];
    $serverType=$server_info['type']; $protocol=$row->protocol;
    $newUuid=generateRandomString(42,$protocol);
    if($protocol == 'trojan') $settings['clients'][$client_key]['password']=$newUuid; else $settings['clients'][$client_key]['id']=$newUuid;
    if($serverType == 'sanaei' || $serverType == 'alireza') $settings['clients'][$client_key]['subId']=RandomString(16);
    $settings['clients'][$client_key]['enable']=true;
    $editedClient=$settings['clients'][$client_key];
    $settings['clients']=array_values($settings['clients']);
    [$curl,$cookie,$loginErr]=deltaPanelLoginCookies($server_info);
    if($loginErr) return (object)['success'=>false,'msg'=>$loginErr];
    $panel_url=rtrim($server_info['panel_url'],'/');
    $attempts=[];
    if($inboundId>0 && ($serverType=='sanaei' || $serverType=='alireza')){
        $newSetting=json_encode(['clients'=>[$editedClient]],488);
        $dataArr=['id'=>$inboundId,'settings'=>$newSetting];
        $attempts[]="$panel_url/panel/inbound/updateClient/".rawurlencode($oldUuid);
        $attempts[]="$panel_url/xui/inbound/updateClient/".rawurlencode($oldUuid);
    }else{
        $settingsJson=json_encode($settings,488);
        $dataArr=['up'=>$row->up,'down'=>$row->down,'total'=>$row->total,'remark'=>$row->remark,'enable'=>true,'expiryTime'=>$row->expiryTime,'listen'=>'','port'=>$row->port,'protocol'=>$row->protocol,'settings'=>$settingsJson,'streamSettings'=>$row->streamSettings,'sniffing'=>$row->sniffing];
        $attempts[]="$panel_url/panel/inbound/update/{$row->id}";
        $attempts[]="$panel_url/xui/inbound/update/{$row->id}";
    }
    $lastRaw=''; $lastErr='';
    foreach(array_unique($attempts) as $url){
        curl_setopt_array($curl,[CURLOPT_URL=>$url,CURLOPT_RETURNTRANSFER=>true,CURLOPT_ENCODING=>'',CURLOPT_MAXREDIRS=>10,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_1_1,CURLOPT_CUSTOMREQUEST=>'POST',CURLOPT_POSTFIELDS=>$dataArr,CURLOPT_SSL_VERIFYHOST=>false,CURLOPT_SSL_VERIFYPEER=>false,CURLOPT_HEADER=>false,CURLOPT_HTTPHEADER=>['User-Agent: Mozilla/5.0','Accept: application/json, text/plain, */*','X-Requested-With: XMLHttpRequest','Cookie: '.$cookie]]);
        $raw=curl_exec($curl); $err=curl_error($curl); $lastRaw=$raw; $lastErr=$err;
        if($raw===false) continue;
        $res=json_decode($raw);
        if($res && isset($res->success)){
            curl_close($curl);
            if($res->success){ $res->newUuid=$newUuid; return $res; }
            return (object)['success'=>false,'msg'=>($res->msg??'تغییر uid ناموفق بود')];
        }
    }
    curl_close($curl);
    if($lastRaw===false) return (object)['success'=>false,'msg'=>'خطای curl: '.$lastErr];
    return (object)['success'=>false,'msg'=>'پاسخ نامعتبر از پنل. مسیرهای panel و xui تست شد.'];
}

function deltaInactiveRenewAndReturn($oid){
    global $connection, $botState;
    $oid=(int)$oid;
    $stmt=$connection->prepare("SELECT * FROM `orders_list` WHERE `id`=? LIMIT 1");
    $stmt->bind_param('i',$oid); $stmt->execute(); $order=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$order) return (object)['success'=>false,'msg'=>'سفارش پیدا نشد'];
    $remark=$order['remark']; $uuid=$order['uuid']??'0'; $inboundId=(int)$order['inbound_id']; $server_id=(int)$order['server_id']; $rahgozar=(int)$order['rahgozar']; $file_id=(int)$order['fileid'];
    $stmt=$connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? LIMIT 1");
    $stmt->bind_param('i',$file_id); $stmt->execute(); $file_detail=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$file_detail) return (object)['success'=>false,'msg'=>'پلن سفارش پیدا نشد'];
    $stmt=$connection->prepare("SELECT * FROM server_config WHERE id=? LIMIT 1");
    $stmt->bind_param('i',$server_id); $stmt->execute(); $server_info=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$server_info) return (object)['success'=>false,'msg'=>'پنل پیدا نشد'];
    $serverType=$server_info['type']; $customPath=$file_detail['custom_path']??''; $customPort=$file_detail['custom_port']??''; $customSni=$file_detail['custom_sni']??''; $protocol=$file_detail['protocol']??''; $netType=$file_detail['type']??''; $security=$server_info['security']??'none';
    if($serverType==='marzban'){
        $res=renewMarzbanUUID($server_id,$remark);
        if(!$res || isset($res->success) && $res->success===false) return (object)['success'=>false,'msg'=>($res->msg??'تغییر لینک ناموفق بود')];
        $vraylink=$res->links??[]; $sub=$res->subscription_url??''; $newUuid=$newToken=str_replace('/sub/','',$sub);
    }else{
        $found=deltaFindXuiClientInPanel($server_id,$inboundId,$uuid,$remark);
        if(!$found) return (object)['success'=>false,'msg'=>'اشتراک در پنل پیدا نشد'];
        $row=$found['row'];
        $uuid=$found['uuid'];
        $port=$row->port;
        $protocol=$row->protocol;
        $netType=xuiDecodeField($row->streamSettings)->network;
        if($inboundId==0) $inboundId=(int)$row->id;
        // تغییر مستقیم UID روی همان کلاینت؛ بعد از تغییر، کلاینت روشن هم می‌شود.
        $upd=deltaXuiRenewClientDirect($order);
        if(!$upd || !isset($upd->success) || !$upd->success || empty($upd->newUuid)){
            return (object)['success'=>false,'msg'=>($upd->msg??'تغییر uid ناموفق بود')];
        }
        $newUuid=$upd->newUuid; $newToken=RandomString(30);
        $vraylink=getConnectionLink($server_id,$newUuid,$protocol,$remark,$port,$netType,$inboundId,$rahgozar,$customPath,$customPort,$customSni);
        $sub='';
        if(function_exists('xuiGetClientSubLink')) $sub=xuiGetClientSubLink($server_id,$inboundId,$newUuid,$remark);
    }
    $vray_json=json_encode($vraylink,JSON_UNESCAPED_UNICODE);
    $stmt=$connection->prepare("UPDATE `orders_list` SET `link`=?, `uuid`=?, `token`=? WHERE `id`=?");
    $stmt->bind_param('sssi',$vray_json,$newUuid,$newToken,$oid); $stmt->execute(); $stmt->close();
    return (object)['success'=>true,'uuid'=>$newUuid,'token'=>$newToken,'sub'=>$sub,'links'=>$vraylink];
}

if($data=='inactivePanels' && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $rows=[];
    $q=$connection->query("SELECT sc.id, COALESCE(si.title, si.remark, CONCAT('Panel #', sc.id)) AS title FROM server_config sc LEFT JOIN server_info si ON si.id=sc.id ORDER BY sc.id ASC");
    if($q){ while($r=$q->fetch_assoc()){ $rows[]=[['text'=>'🖥 '.$r['title'],'callback_data'=>'inactivePanel'.$r['id']]]; } }
    if(!$rows) $rows[]=[['text'=>'پنلی ثبت نشده','callback_data'=>'deltach']];
    $rows[]=[['text'=>'🔙 برگشت','callback_data'=>'backplan']];
    smartSendOrEdit($message_id,"🚫 کاربران غیر فعال\n\nیک پنل را انتخاب کنید:",json_encode(['inline_keyboard'=>$rows]));
    exit;
}
if(preg_match('/^inactivePanel(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $sid=(int)$m[1]; $title=deltaInactiveGetServerTitle($sid);
    $keys=json_encode(['inline_keyboard'=>[
        [['text'=>'🚫 کاربران غیر فعال','callback_data'=>'inactiveList'.$sid]],
        [['text'=>'⛔️ غیر فعال سازی','callback_data'=>'inactiveDisableAsk'.$sid]],
        [['text'=>'🔙 برگشت','callback_data'=>'inactivePanels']]
    ]]);
    smartSendOrEdit($message_id,"🖥 پنل: {$title}\n\nیکی از گزینه‌ها را انتخاب کنید:",$keys);
    exit;
}
if(preg_match('/^inactiveList(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $sid=(int)$m[1];
    smartSendOrEdit($message_id,"⏳ درحال دریافت کاربران غیر فعال...
لطفاً چند لحظه صبر کنید.");
    smartSendOrEdit($message_id,"🚫 لیست اشتراک‌های خاموش این ربات/پنل:

روی نام اشتراک بزنید یا گزینه فعال کردن همه را انتخاب کنید:",deltaInactiveOrdersKeyboard($sid));
    exit;
}
if(preg_match('/^inactiveEnableAllAsk(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $sid=(int)$m[1];
    $title=deltaInactiveGetServerTitle($sid);
    $keys=json_encode(['inline_keyboard'=>[
        [['text'=>'✅ بله، همه روشن شوند','callback_data'=>'inactiveEnableAllDo'.$sid]],
        [['text'=>'❌ انصراف','callback_data'=>'inactiveList'.$sid]]
    ]]);
    smartSendOrEdit($message_id,"⚠️ تایید فعال‌سازی همه

همه اشتراک‌های خاموش پنل «{$title}» روشن می‌شوند.
آیا مطمئن هستید؟",$keys);
    exit;
}
if(preg_match('/^inactiveEnableAllDo(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $sid=(int)$m[1];
    smartSendOrEdit($message_id,"⏳ درحال بررسی و فعال‌سازی اشتراک‌های خاموش...
لطفاً صبر کنید.");
    $inactive=deltaInactiveOrdersForServer($sid);
    if(!$inactive){
        smartSendOrEdit($message_id,"✅ هیچ اشتراک خاموشی برای فعال‌سازی پیدا نشد.",deltaInactiveOrdersKeyboard($sid));
        exit;
    }
    $done=[]; $failed=[];
    foreach($inactive as $o){
        $res=deltaInactiveSetState($o,true);
        $name=trim($o['remark'])!==''?$o['remark']:("اشتراک #".$o['id']);
        if($res && !empty($res->success)){
            upsertSettingValue('INACTIVE_BY_'.$o['id'],'');
            $done[]=$name;
        }else{
            $failed[]=$name.(isset($res->msg)?' - '.$res->msg:'');
        }
    }
    $msg="✅ فعال‌سازی همه انجام شد.

📋 این اشتراک‌ها خاموش بودند و روشن شدند:
";
    $msg.= $done ? "
✅ ".implode("
✅ ",array_slice($done,0,80)) : "
مورد موفقی نبود.";
    if(count($done)>80) $msg.="
... و ".(count($done)-80)." مورد دیگر";
    if($failed){
        $msg.="

❌ خطاها:
❌ ".implode("
❌ ",array_slice($failed,0,20));
        if(count($failed)>20) $msg.="
... و ".(count($failed)-20)." خطای دیگر";
    }
    smartSendOrEdit($message_id,$msg,deltaInactiveOrdersKeyboard($sid));
    exit;
}
if(preg_match('/^inactiveOrder(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $oid=(int)$m[1];
    $stmt=$connection->prepare("SELECT * FROM orders_list WHERE id=? LIMIT 1"); $stmt->bind_param('i',$oid); $stmt->execute(); $o=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$o){ alert('اشتراک پیدا نشد'); exit; }
    $by=getSettingValue('INACTIVE_BY_'.$oid,'پنل یا مدیر پنل');
    $msg="🚫 اشتراک خاموش\n\n👤 نام اشتراک: <code>{$o['remark']}</code>\n🆔 کاربر خریدار: <code>{$o['userid']}</code>\n🔻 خاموش شده از سمت: {$by}";
    $keys=json_encode(['inline_keyboard'=>[
        [['text'=>'✅ روشن کردن','callback_data'=>'inactiveEnable'.$oid]],
        [['text'=>'🔙 برگشت','callback_data'=>'inactiveList'.$o['server_id']]]
    ]]);
    smartSendOrEdit($message_id,$msg,$keys,'HTML');
    exit;
}
if(preg_match('/^inactiveEnable(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $oid=(int)$m[1];
    $stmt=$connection->prepare("SELECT * FROM orders_list WHERE id=? LIMIT 1"); $stmt->bind_param('i',$oid); $stmt->execute(); $o=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$o){ alert('اشتراک پیدا نشد'); exit; }
    $res=deltaInactiveSetState($o,true);
    if($res->success){ upsertSettingValue('INACTIVE_BY_'.$oid,''); alert('اشتراک روشن شد'); smartSendOrEdit($message_id,"✅ اشتراک روشن شد و از لیست کاربران غیر فعال خارج شد.",deltaInactiveOrdersKeyboard((int)$o['server_id'])); }
    else sendMessage("❌ خطا در روشن کردن اشتراک\n".$res->msg);
    exit;
}
if(preg_match('/^inactiveDisableAsk(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $sid=(int)$m[1]; setUser('inactiveDisableAsk_'.$sid);
    delMessage(); sendMessage("⛔️ نام اشتراک را وارد کنید:\n\nمی‌توانید نام اشتراک/remark را بفرستید.",$cancelKey);
    exit;
}
if(preg_match('/^inactiveDisableAsk_(\d+)$/',$userInfo['step'],$m) && ($from_id == $admin || $userInfo['isAdmin'] == true) && $text != $buttonValues['cancel']){
    $sid=(int)$m[1]; $name=trim($text);
    $stmt=$connection->prepare("SELECT * FROM orders_list WHERE server_id=? AND (remark=? OR uuid=? OR token=?) ORDER BY id DESC LIMIT 1");
    $stmt->bind_param('isss',$sid,$name,$name,$name); $stmt->execute(); $o=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$o){ sendMessage("❌ اشتراکی با این نام در سفارش‌های این ربات/پنل پیدا نشد."); exit; }
    setUser();
    $keys=json_encode(['inline_keyboard'=>[
        [['text'=>'🔁 تغییر لینک ساب و کانفیگ','callback_data'=>'inactiveRenew'.$o['id']]],
        [['text'=>'⛔️ غیر فعال سازی','callback_data'=>'inactiveDisable'.$o['id']]],
        [['text'=>'🔙 برگشت','callback_data'=>'inactivePanel'.$sid]]
    ]]);
    sendMessage("✅ اشتراک پیدا شد:\n\n👤 نام اشتراک: <code>{$o['remark']}</code>\n🆔 کاربر خریدار: <code>{$o['userid']}</code>\n\nیکی از عملیات‌ها را انتخاب کنید:",$keys,'HTML');
    exit;
}
if(preg_match('/^inactiveRenew(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $oid=(int)$m[1]; alert($mainValues['please_wait_message']??'لطفا صبر کنید');
    sendMessage('⏳ درحال تغییر لینک و UID، لطفاً صبر کنید...');
    $res=deltaInactiveRenewAndReturn($oid);
    if(!$res->success){ sendMessage("❌ خطا در تغییر لینک\n".$res->msg); exit; }
    $links=is_array($res->links)?implode("\n",$res->links):(is_string($res->links)?$res->links:json_encode($res->links,JSON_UNESCAPED_UNICODE));
    $msg="✅ لینک و UID جدید ساخته شد.\n\n🆔 UID جدید:\n<code>{$res->uuid}</code>";
    if(!empty($res->sub)) $msg.="\n\n🔗 لینک ساب:\n<code>{$res->sub}</code>";
    if(!empty($links)) $msg.="\n\n🔗 کانفیگ‌ها:\n<code>{$links}</code>";
    sendMessage($msg,null,'HTML');
    exit;
}
if(preg_match('/^inactiveDisable(\d+)$/',$data,$m) && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    $oid=(int)$m[1];
    $stmt=$connection->prepare("SELECT * FROM orders_list WHERE id=? LIMIT 1"); $stmt->bind_param('i',$oid); $stmt->execute(); $o=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$o){ alert('اشتراک پیدا نشد'); exit; }
    $res=deltaInactiveSetState($o,false);
    if($res->success){ upsertSettingValue('INACTIVE_BY_'.$oid,'مدیر ربات'); alert('اشتراک غیر فعال شد'); smartSendOrEdit($message_id,"⛔️ اشتراک بدون تغییر لینک/UID فقط از داخل پنل غیر فعال شد.",json_encode(['inline_keyboard'=>[[['text'=>'🔙 برگشت','callback_data'=>'inactivePanel'.$o['server_id']]]]])); }
    else sendMessage("❌ خطا در غیر فعال سازی\n".$res->msg);
    exit;
}

if($data == "managePanel" and (($from_id == $admin || $userInfo['isAdmin'] == true))){
    
    setUser();
    $msg = "
👤 عزیزم به بخش مدیریت خوشومدی 
🤌 هرچی نیاز داشتی میتونی اینجا طبق نیازهات اضافه و تغییر بدی ، عزیزم $first_name جان اگه از فروش ربات درآمد داری از من حمایت کن تا پروژه همیشه آپدیت بمونه !

🆔 @deltach

🚪 /start
";
    if(trim((string)($mainValues['admin_welcome']??''))!=='')$msg=$mainValues['admin_welcome'];
    smartSendOrEdit($message_id, $msg, getAdminKeys());
}

// Load expired-subscription administration only for its own callbacks.
// Keeping this feature isolated prevents unrelated buttons from being affected by panel/API errors.
if(isset($data) && is_string($data) && strpos($data, 'expiredSub') === 0){
    require_once __DIR__ . '/settings/expired_subscriptions_admin.php';
    handleExpiredSubscriptionsAdmin();
}

if($data == "managePanels" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id, "🧩 مدیریت پنل‌ها", getPanelManagementKeys());
}
if($data == "generalSettings" && ($from_id == $admin || $userInfo['isAdmin'] == true)){
    smartSendOrEdit($message_id, "⚙️ تنظیمات عمومی", getGeneralSettingsKeys());
}
if($data == 'reciveApplications') {
    $stmt = $connection->prepare("SELECT * FROM `needed_sofwares` WHERE `status`=1");
    $stmt->execute();
    $respd= $stmt->get_result();
    $stmt->close();

    $keyboard = []; 
    while($file =  $respd->fetch_assoc()){ 
        $link = $file['link'];
        $title = $file['title'];
        $keyboard[] = ['text' => "$title", 'url' => $link];
    }
    $keyboard[] = ['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"];
    $keyboard = array_chunk($keyboard,1); 
    smartSendOrEdit($message_id, "
🔸می توانید به راحتی همه فایل ها را (به صورت رایگان) دریافت کنید
📌 شما میتوانید برای راهنمای اتصال به سرویس کانال رسمی مارا دنبال کنید و همچنین از دکمه های زیر میتوانید برنامه های مورد نیاز هر سیستم عامل را دانلود کنید

✅ پیشنهاد ما برنامه V2rayng است زیرا کار با آن ساده است و برای تمام سیستم عامل ها قابل اجرا است، میتوانید به بخش سیستم عامل مورد نظر مراجعه کنید و لینک دانلود را دریافت کنید
", json_encode(['inline_keyboard'=>$keyboard]));
}
if ($text == $buttonValues['cancel']) {
    setUser();
    $stmt = $connection->prepare("DELETE FROM `server_plans` WHERE `active`=0");
    $stmt->execute();
    $stmt->close();

    sendMessage($mainValues['waiting_message'], $removeKeyboard);
    sendMessage($mainValues['reached_main_menu'],getMainKeys());
}
?>
