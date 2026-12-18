<?php
require_once __DIR__ . "/settings/values.php";
require_once __DIR__ . "/delta_main_menu.php";
require_once __DIR__ . "/settings/jdf.php";
// Always load baseInfo.php from the project root (fixes include path issues when config.php
// is included from subfolders like /settings or /pay).
require_once __DIR__ . "/baseInfo.php";
require_once __DIR__ . "/reseller_webhook.php";
require_once __DIR__ . "/delta_reseller_transfer.php";
require_once __DIR__ . '/delta_user_quota.php';
require_once __DIR__ . '/delta_reseller_renewal_quota.php';
try{deltaMoveGuardEnter();}catch(Throwable $e){if(PHP_SAPI!=='cli')http_response_code(503);exit("Delta service temporarily unavailable");}
$mainDbName = $dbName; // keep a stable reference to the mother DB
$connection = new mysqli('localhost',$dbUserName,$dbPassword,$dbName);
if($connection->connect_error){
    exit("error " . $connection->connect_error);  
}
$connection->set_charset("utf8mb4");

// PasarGuard renewal suggestion / expiry cleanup schema.
// IMPORTANT: these migrations must run only after the database connection exists.
function ensurePasarguardRenewalSchema(){
    global $connection;
    if(!$connection || $connection->connect_error) return;
    addColumnIfMissing('users', 'pg_renew_suggestion', '`pg_renew_suggestion` TINYINT(1) NOT NULL DEFAULT 1');
    addColumnIfMissing('users', 'pg_expiry_alerts', '`pg_expiry_alerts` TINYINT(1) NOT NULL DEFAULT 1');
    addColumnIfMissing('orders_list', 'expired_warned_at', '`expired_warned_at` INT NOT NULL DEFAULT 0');
    addColumnIfMissing('orders_list', 'delete_after', '`delete_after` INT NOT NULL DEFAULT 0');
    addColumnIfMissing('orders_list', 'delta_display_name', '`delta_display_name` VARCHAR(100) CHARACTER SET utf8mb4 NULL DEFAULT NULL');
    addColumnIfMissing('orders_list', 'delta_transfer_source_id', '`delta_transfer_source_id` INT NULL DEFAULT NULL');
}

function addColumnIfMissing($table, $col, $ddl){
    global $connection;
    $tableEsc = str_replace('`','',$table);
    $colEsc = str_replace('`','',$col);
    $q = $connection->query("SELECT COUNT(*) as c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$tableEsc}' AND COLUMN_NAME='{$colEsc}'");
    $exists = 0;
    if($q){
        $r = $q->fetch_assoc();
        $exists = (int)($r['c'] ?? 0);
    }
    if($exists === 0){
        $connection->query("ALTER TABLE `{$tableEsc}` ADD COLUMN {$ddl}");
    }
}
ensurePasarguardRenewalSchema();

function ensureServerConfigSchema(){
    global $connection;
    static $checked = [];
    if(!$connection || $connection->connect_error) return;
    $db = '';
    $res = $connection->query("SELECT DATABASE() AS db");
    if($res){
        $db = (string)($res->fetch_assoc()['db'] ?? '');
    }
    if(isset($checked[$db])) return;
    addColumnIfMissing('server_config', 'sub_base_url', '`sub_base_url` varchar(255) DEFAULT NULL AFTER `panel_url`');
    $checked[$db] = true;
}
ensureServerConfigSchema();


function ensureServerPlansQuotaSchema(){
    global $connection;
    static $checked = [];
    if(!$connection || $connection->connect_error) return;
    $db = '';
    $dbRes = $connection->query("SELECT DATABASE() AS db");
    if($dbRes){
        $db = (string)($dbRes->fetch_assoc()['db'] ?? '');
    }
    if(isset($checked[$db])) return;
    $checked[$db] = true;
    $q = $connection->query("SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='server_plans'");
    $exists = 0;
    if($q){ $r = $q->fetch_assoc(); $exists = (int)($r['c'] ?? 0); }
    if($exists === 0) return;
    addColumnIfMissing('server_plans', 'quota_charge_volume', '`quota_charge_volume` FLOAT NOT NULL DEFAULT 0 AFTER `volume`');
    addColumnIfMissing('server_plans', 'show_full_renew', '`show_full_renew` TINYINT(1) NOT NULL DEFAULT 1 AFTER `quota_charge_volume`');
    addColumnIfMissing('server_plans', 'secret_code', '`secret_code` VARCHAR(64) NULL DEFAULT NULL AFTER `show_full_renew`');
    // Existing Napsternet unlimited PasarGuard plans had volume=0, so set a safe default quota charge.
    // New plans ask the admin for this value during plan creation.
    @$connection->query("UPDATE `server_plans` SET `quota_charge_volume`=100 WHERE COALESCE(`quota_charge_volume`,0)=0 AND `type`='pasarguard' AND COALESCE(`volume`,0)<=0 AND (`protocol`='npv_lock' OR `title` LIKE '%نامحدود%' OR LOWER(`title`) LIKE '%unlimited%')");
}
ensureServerPlansQuotaSchema();

function getPlanQuotaChargeVolume($plan, $count = 1){
    $count = max(1, (int)$count);
    if(!is_array($plan)) return 0;
    $charge = 0.0;
    if(isset($plan['quota_charge_volume'])) $charge = (float)$plan['quota_charge_volume'];
    if($charge <= 0) $charge = (float)($plan['volume'] ?? 0);

    // For locked Napsternet unlimited plans volume is 0, but quota must still be consumed.
    // Default is 100 GB unless changed in setting NPV_LOCK_DEFAULT_QUOTA_GB.
    if($charge <= 0 && function_exists('npvPlanIsLockedPasarguard') && npvPlanIsLockedPasarguard($plan)){
        $default = (int)getSettingValue('NPV_LOCK_DEFAULT_QUOTA_GB', '100');
        if($default <= 0) $default = 100;
        $charge = $default;
    }
    if($charge < 0) $charge = 0;
    return (int)ceil($charge * $count);
}

// Reseller-bot quota has a fixed accounting rule for unlimited plans:
// every delivered unlimited account consumes exactly 30 GB from the bot quota.
// This is intentionally separate from a user's own free-GB quota calculation.
function getResellerPlanQuotaChargeVolume($plan, $count = 1){
    $count = max(1, (int)$count);
    if(!is_array($plan)) return 0;
    $volume = isset($plan['volume']) ? (float)$plan['volume'] : 0.0;
    if($volume <= 0){
        return 30 * $count;
    }
    return getPlanQuotaChargeVolume($plan, $count);
}


// Validation and quota notification helpers.
function npvIsValidDeviceId($deviceId){
    $deviceId = trim((string)$deviceId);
    $len = function_exists('mb_strlen') ? mb_strlen($deviceId, 'UTF-8') : strlen($deviceId);
    if($len <= 20 || $len > 190) return false;
    if(preg_match('/\s/u', $deviceId)) return false;
    if(!preg_match('/^[A-Za-z0-9._:\-]+$/', $deviceId)) return false;
    // Reject obvious filler: it must contain both a letter and a digit and enough character variety.
    if(!preg_match('/[A-Za-z]/', $deviceId) || !preg_match('/[0-9]/', $deviceId)) return false;
    $chars = count(array_unique(str_split(strtolower($deviceId))));
    return $chars >= 6;
}

function npvDecodePublicKey($publicKey){
    $publicKey = trim((string)$publicKey);
    // NPV v6 exposes a compressed P-256 point (33 bytes), copied as 44
    // base64url characters. Hex is accepted for administrator tooling too.
    if(preg_match('/^[a-fA-F0-9]{66}$/D', $publicKey)) $decoded = hex2bin($publicKey);
    elseif(preg_match('/^[A-Za-z0-9+\/_-]{44}$/D', $publicKey)) $decoded = base64_decode(strtr($publicKey, '-_', '+/'), true);
    else return false;
    if($decoded === false || strlen($decoded) !== 33 || (ord($decoded[0]) !== 2 && ord($decoded[0]) !== 3)) return false;
    return $decoded;
}
function npvIsValidPublicKey($publicKey){
    return npvDecodePublicKey($publicKey) !== false;
}

function notifyUserQuotaIfLow($userId, $force=false){
    $userId = (int)$userId;
    if($userId <= 0 || !function_exists('sendMessage')) return;
    $remain = getUserRemainingBuyVolume($userId);
    if($remain === null || $remain >= 150) return;
    $lastKey = 'USER_QUOTA_LAST_WARN_REMAIN_' . $userId;
    $last = trim((string)getSettingValue($lastKey, ''));
    if(!$force && $last !== '' && (int)$last === (int)$remain) return;
    upsertSettingValue($lastKey, (string)(int)$remain);
    sendMessage("⚠️ سهمیه شما رو به اتمام است.\n\n📦 سهمیه باقی‌مانده: <code>" . (int)$remain . " گیگ</code>\n\nبرای افزایش سهمیه به پشتیبانی مراجعه کنید.", null, 'HTML', $userId);
}

function ensureQuotaChargeColumnOnConnection($conn){
    if(!$conn || $conn->connect_error) return;
    $q = $conn->query("SELECT COUNT(*) as c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='server_plans' AND COLUMN_NAME='quota_charge_volume'");
    $exists = 0;
    if($q){ $r = $q->fetch_assoc(); $exists = (int)($r['c'] ?? 0); }
    if($exists === 0){
        @$conn->query("ALTER TABLE `server_plans` ADD COLUMN `quota_charge_volume` FLOAT NOT NULL DEFAULT 0 AFTER `volume`");
    }
}

function ensureUserApprovalSchema(){
    global $connection;
    static $checked = [];
    if(!$connection || $connection->connect_error) return;
    $db = '';
    $dbRes = $connection->query("SELECT DATABASE() AS db");
    if($dbRes){
        $db = (string)($dbRes->fetch_assoc()['db'] ?? '');
    }
    if(isset($checked[$db])) return;
    $checked[$db] = true;
    $q = $connection->query("SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users'");
    $exists = 0;
    if($q){
        $r = $q->fetch_assoc();
        $exists = (int)($r['c'] ?? 0);
    }
    if($exists === 0) return;
    addColumnIfMissing('users', 'approval_status', "`approval_status` varchar(20) NOT NULL DEFAULT 'none' AFTER `spam_info`");
    addColumnIfMissing('users', 'approval_inviter_input', '`approval_inviter_input` varchar(190) DEFAULT NULL AFTER `approval_status`');
    addColumnIfMissing('users', 'approval_inviter_userid', '`approval_inviter_userid` bigint(20) DEFAULT NULL AFTER `approval_inviter_input`');
    addColumnIfMissing('users', 'approval_inviter_username', '`approval_inviter_username` varchar(100) DEFAULT NULL AFTER `approval_inviter_userid`');
    addColumnIfMissing('users', 'approval_requested_at', '`approval_requested_at` int(11) NOT NULL DEFAULT 0 AFTER `approval_inviter_username`');
    addColumnIfMissing('users', 'approval_updated_at', '`approval_updated_at` int(11) NOT NULL DEFAULT 0 AFTER `approval_requested_at`');
    addColumnIfMissing('users', 'approval_by', '`approval_by` bigint(20) DEFAULT NULL AFTER `approval_updated_at`');
}
ensureUserApprovalSchema();

// ---------------- Multi-bot (Reseller Bots) support ----------------
$isChildBot = false;
$currentBotInstanceId = null;
$childBotRow = null;

// Helper: call Telegram API with a specific token (without changing globals)
function botWithToken($token, $method, $datas = []){
    $url = "https://api.telegram.org/bot" . $token . "/" . $method;
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    $hasFile = false;
    foreach($datas as $v){
        if($v instanceof CURLFile){ $hasFile = true; break; }
    }
    if(isset($datas['reply_markup'])){
        $datas['reply_markup'] = deltaStyleReplyMarkup($datas['reply_markup']);
    }
    if(isset($datas['reply_markup'])){
        $datas['reply_markup'] = deltaStyleReplyMarkup($datas['reply_markup']);
    }
    curl_setopt($ch, CURLOPT_POSTFIELDS, $hasFile ? $datas : http_build_query($datas));
    $res = curl_exec($ch);
    $curlError = curl_error($ch);
    $decoded = json_decode((string)$res, true);
    if($curlError === '' && isset($datas['reply_markup']) && deltaMarkupHasPremiumIcons($datas['reply_markup']) && is_array($decoded) && empty($decoded['ok'])){
        $description = strtolower((string)($decoded['description'] ?? ''));
        if(strpos($description,'emoji') !== false || strpos($description,'icon_custom_emoji_id') !== false){
            $datas['reply_markup'] = deltaRemovePremiumIconsFromMarkup($datas['reply_markup']);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $hasFile ? $datas : http_build_query($datas));
            $res = curl_exec($ch);
            $curlError = curl_error($ch);
            $decoded = json_decode((string)$res, true);
        }
    }
    curl_close($ch);
    if($curlError !== ''){
        error_log('Telegram API curl error (explicit token): ' . $curlError);
        return null;
    }
    return $decoded;
}

// Ensure reseller tables exist (safe to call many times)
function ensureResellerTables(){
    global $connection;

    // Helper: add column if missing (MySQL/MariaDB compatible)
    $addColumnIfMissing = function($table, $col, $ddl) use ($connection){
        $tableEsc = str_replace('`','',$table);
        $colEsc = str_replace('`','',$col);
        $q = $connection->query("SELECT COUNT(*) as c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$tableEsc}' AND COLUMN_NAME='{$colEsc}'");
        $exists = 0;
        if($q){
            $r = $q->fetch_assoc();
            $exists = (int)($r['c'] ?? 0);
        }
        if($exists === 0){
            $connection->query("ALTER TABLE `{$tableEsc}` ADD COLUMN {$ddl}");
        }
    };
    $connection->query("CREATE TABLE IF NOT EXISTS `reseller_plans` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `title` VARCHAR(120) NOT NULL,
        `days` INT NOT NULL DEFAULT 30,
        `price` INT NOT NULL DEFAULT 0,
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` INT NOT NULL DEFAULT 0,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    $connection->query("CREATE TABLE IF NOT EXISTS `reseller_bots` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `owner_userid` BIGINT NOT NULL,
        `bot_token` VARCHAR(255) NOT NULL,
        `bot_tg_id` BIGINT NULL,
        `bot_username` VARCHAR(120) NULL,
        `admin_userid` BIGINT NOT NULL DEFAULT 0,
        `created_at` INT NOT NULL DEFAULT 0,
        `expires_at` INT NOT NULL DEFAULT 0,
        `status` TINYINT(1) NOT NULL DEFAULT 1,
        `exp_notify_sent` TINYINT(1) NOT NULL DEFAULT 0,
        `backup_auto` TINYINT(1) NOT NULL DEFAULT 0,
        `last_backup_at` INT NOT NULL DEFAULT 0,
        `db_name` VARCHAR(190) NULL,
        `volume_quota_limit` INT NULL DEFAULT NULL,
        `volume_quota_base` INT NOT NULL DEFAULT 0,
        `quota_owner_allowed` TINYINT(1) NOT NULL DEFAULT 0,
        PRIMARY KEY (`id`),
        KEY `owner_userid` (`owner_userid`),
        KEY `status` (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    // Backward-compatible alters for existing installs
    $addColumnIfMissing('reseller_bots','exp_notify_sent','`exp_notify_sent` TINYINT(1) NOT NULL DEFAULT 0');
    $addColumnIfMissing('reseller_bots','backup_auto','`backup_auto` TINYINT(1) NOT NULL DEFAULT 0');
    $addColumnIfMissing('reseller_bots','last_backup_at','`last_backup_at` INT NOT NULL DEFAULT 0');
    $addColumnIfMissing('reseller_bots','db_name','`db_name` VARCHAR(190) NULL');
    $addColumnIfMissing('reseller_bots','is_deleted','`is_deleted` TINYINT(1) NOT NULL DEFAULT 0');
    $addColumnIfMissing('reseller_bots','deleted_at','`deleted_at` INT NOT NULL DEFAULT 0');
    $addColumnIfMissing('reseller_bots','volume_quota_limit','`volume_quota_limit` INT NULL DEFAULT NULL');
    $addColumnIfMissing('reseller_bots','volume_quota_base','`volume_quota_base` INT NOT NULL DEFAULT 0');
    $addColumnIfMissing('reseller_bots','quota_owner_allowed','`quota_owner_allowed` TINYINT(1) NOT NULL DEFAULT 0');

}

/**
 * Recover missing essential child tables without overwriting customer data.
 * Covers MySQL 8 template dumps that cannot import on MariaDB.
 */
function deltaResellerDbHealthy($database){
    global $connection,$mainDbName;
    $database=(string)$database;
    $mainDbName=(string)$mainDbName;
    if(!preg_match('/^[A-Za-z0-9_]{1,64}$/',$database) || !preg_match('/^[A-Za-z0-9_]{1,64}$/',$mainDbName))
        return false;
    try{
        // Clone ALL missing ordinary tables, not just the core eight:
        // child /start also touches campaign, special-offer and pricing tables.
        $tables=$connection->query("SHOW TABLES FROM ".$mainDbName);
        if(!$tables)return false;
        while($item=$tables->fetch_array(MYSQLI_NUM)){
            $table=(string)($item[0]??'');
            if(!preg_match('/^[A-Za-z0-9_]+$/',$table)||in_array($table,['reseller_bots','reseller_plans'],true))continue;
            $res=$connection->query("SHOW TABLES FROM ".$database." LIKE '".$table."'");
            if($res && $res->num_rows>0)continue;
            $ok=$connection->query("CREATE TABLE IF NOT EXISTS ".$database.".".$table." LIKE ".$mainDbName.".".$table);
            if(!$ok)return false;
        }
        $state=$connection->query("SELECT COUNT(*) AS c FROM ".$database.".setting WHERE type='BOT_STATES'");
        if($state && (int)($state->fetch_assoc()['c']??0)===0){
            $connection->query("INSERT INTO ".$database.".setting (type,value) SELECT type,value FROM ".$mainDbName.".setting WHERE type='BOT_STATES' LIMIT 1");
        }
        return true;
    }catch(Throwable $e){
        error_log('Reseller database recovery error: '.$e->getMessage());
        return false;
    }
}

// Create a dedicated database for a reseller bot (child bot).
// We clone schema from the mother DB and copy only configuration tables.
function ensureResellerBotDatabase($rid){
    global $connection, $dbUserName, $dbPassword, $mainDbName;
    ensureResellerTables();
    $rid = (int)$rid;
    if($rid <= 0) return false;

    $row = $connection->query("SELECT `id`,`db_name` FROM `reseller_bots` WHERE `id`={$rid} LIMIT 1");
    $rb = $row ? $row->fetch_assoc() : null;
    if(!$rb) return false;
    if(!empty($rb['db_name'])) return deltaResellerDbHealthy((string)$rb['db_name']);

    // Generate DB name
    $newDb = preg_replace('/[^a-zA-Z0-9_]/','_', $mainDbName . '_rb' . $rid);
    $newDb = substr($newDb, 0, 60);
    if($newDb === '') return false;

    // Create DB (requires CREATE privilege for the MySQL user)
    $ok = $connection->query("CREATE DATABASE IF NOT EXISTS `{$newDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    if(!$ok){
        return false;
    }

    // Prefer importing reseller template dump if present
    $templatePath = __DIR__ . "/settings/reseller_template.sql";
    $importOk = false;
    if(file_exists($templatePath) && filesize($templatePath) > 100){
        // Use mysql cli if available (handles real dumps reliably)
        $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
        $shellOk = (!in_array('shell_exec',$disabled,true) && function_exists('shell_exec')) || (!in_array('exec',$disabled,true) && function_exists('exec'));
        if($shellOk){
            $which = @shell_exec('command -v mysql 2>/dev/null');
            $which = is_string($which) ? trim($which) : '';
            if($which !== '' && is_executable($which)){
                $env = 'MYSQL_PWD=' . escapeshellarg((string)$dbPassword);
                $cmd = $env .
                    ' ' . escapeshellcmd($which) .
                    ' --host=' . escapeshellarg('localhost') .
                    ' --user=' . escapeshellarg((string)$dbUserName) .
                    ' --default-character-set=utf8mb4 ' .
                    escapeshellarg((string)$newDb) .
                    ' < ' . escapeshellarg($templatePath) . ' 2>&1';
                $out = [];
                $code = 0;
                @exec($cmd, $out, $code);
                if($code === 0){
                    $importOk = true;
                }
            }
        }
    }

    // Fallback: clone schema only (if template import isn't available)
    if(!$importOk){
        $tablesRes = $connection->query("SHOW TABLES FROM `{$mainDbName}`");
        if(!$tablesRes) return false;
        $tables = [];
        while($tr = $tablesRes->fetch_array()){
            $tables[] = $tr[0];
        }
        foreach($tables as $t){
            if($t === 'reseller_plans' || $t === 'reseller_bots') continue;
            $createRes = $connection->query("SHOW CREATE TABLE `{$mainDbName}`.`{$t}`");
            if(!$createRes) continue;
            $cr = $createRes->fetch_assoc();
            $createSql = $cr['Create Table'] ?? '';
            if($createSql){
                $createSql = preg_replace('/CREATE TABLE `'.preg_quote($t,'/').'`/','CREATE TABLE `'.$newDb.'`.`'.$t.'`', $createSql, 1);
                @$connection->query($createSql);
            }
        }
    }

    if(!deltaResellerDbHealthy($newDb))return false;
    // Match the optional mother-only NPV flag in newly provisioned databases.
    try{
        require_once __DIR__.'/delta_reseller_catalog.php';
        $npv=deltaRcNpvLockMigration($connection,$mainDbName,$newDb);
        if($npv!==null)deltaMoveQuery($connection,$npv);
    }catch(Throwable $e){error_log('Reseller plan schema preparation failed for #'.(int)$rid);return false;}
    // The bundled legacy SQL template contains demonstration users and orders.
    // Fresh reseller databases must never inherit those records.
    if($importOk){
        foreach(['users','orders_list','pays'] as $table){
            $connection->query("DELETE FROM ".$newDb.".".$table);
        }
    }
    try{deltaQuotaMigrateDb($connection,$newDb,$mainDbName);}catch(Throwable $e){error_log('Reseller personal quota initialization failed');return false;}
    // Save db_name for child bot so it never falls back to mother DB
    $stmt = $connection->prepare("UPDATE `reseller_bots` SET `db_name`=? WHERE `id`=?");
    $stmt->bind_param("si", $newDb, $rid);
    $stmt->execute();
    $stmt->close();

    return true;
}

// Run periodic maintenance for reseller bots:
// - 1 day before expiry, notify owner/admin once
// - after expiry, set status=0 and remove webhook (data is kept)
function resellerBotsMaintenance(){
    global $connection, $botUrl;
    ensureResellerTables();

    $now = time();
    $soon = $now + 86400; // 24h

    // Notify expiring soon (once)
    $stmt = $connection->prepare("SELECT `id`,`owner_userid`,`admin_userid`,`expires_at`,`bot_token`,`bot_username` FROM `reseller_bots` WHERE `status`=1 AND `expires_at`>0 AND `expires_at`<=? AND `expires_at`>? AND `exp_notify_sent`=0");
    if($stmt){
        $stmt->bind_param("ii", $soon, $now);
        $stmt->execute();
        $res = $stmt->get_result();
        $stmt->close();
        while($row = $res->fetch_assoc()){
            $rid = (int)$row['id'];
            $expAt = (int)$row['expires_at'];
            $uname = !empty($row['bot_username']) ? '@'.$row['bot_username'] : ('#'.$rid);
            $exp = jdate('Y/m/d H:i', $expAt);
            $msg = "⏰ یادآوری: اعتبار ربات {$uname} فردا تمام می‌شود.\n\nتاریخ انقضا: {$exp}\n\nبرای جلوگیری از قطع شدن، لطفا قبل از پایان زمان تمدید کنید.";

            // notify owner and admin (if set)
            if(!empty($row['owner_userid'])){
                sendMessage($msg, null, 'HTML', (int)$row['owner_userid']);
            }
            if(!empty($row['admin_userid']) && (int)$row['admin_userid'] != (int)$row['owner_userid']){
                sendMessage($msg, null, 'HTML', (int)$row['admin_userid']);
            }

            $connection->query("UPDATE `reseller_bots` SET `exp_notify_sent`=1 WHERE `id`={$rid} LIMIT 1");
        }
    }

    // Expire bots: disable but keep data
    $stmt2 = $connection->prepare("SELECT `id`,`bot_token` FROM `reseller_bots` WHERE `status`=1 AND `expires_at`>0 AND `expires_at`<=?");
    if($stmt2){
        $stmt2->bind_param("i", $now);
        $stmt2->execute();
        $res2 = $stmt2->get_result();
        $stmt2->close();
        while($row = $res2->fetch_assoc()){
            $rid = (int)$row['id'];
            $token = $row['bot_token'];
            // remove webhook so it stops working
            if(!empty($token)){
                botWithToken($token, 'setWebhook', ['url'=>'']);
            }
            $connection->query("UPDATE `reseller_bots` SET `status`=0 WHERE `id`={$rid} LIMIT 1");
        }
    }
}

// Resolve child bot instance (if webhook URL has ?bid=ID)
if(isset($_GET['bid'])){
    $bid = (int)$_GET['bid'];
    if($bid > 0){
        ensureResellerTables();
        $stmt = $connection->prepare("SELECT * FROM `reseller_bots` WHERE `id`=? AND `status`=1 LIMIT 1");
        $stmt->bind_param("i", $bid);
        $stmt->execute();
        $res = $stmt->get_result();
        $stmt->close();
        if($res && $res->num_rows>0){
            $childBotRow = $res->fetch_assoc();
            $currentBotInstanceId = $bid;
            $isChildBot = true;
            // Override global token + admin for this request
            $GLOBALS['botToken'] = $childBotRow['bot_token'];
            $GLOBALS['admin'] = (int)$childBotRow['admin_userid'];

            // Keep legacy globals in sync (many functions use these variables)
            $botToken = $GLOBALS['botToken'];
            $admin = $GLOBALS['admin'];

            // Switch DB connection for this child bot if dedicated DB is set
            if(!empty($childBotRow['db_name'])){
                $childDb = $childBotRow['db_name'];
                if($childDb !== $mainDbName){
                    @mysqli_close($connection);
                    $connection = new mysqli('localhost', $dbUserName, $dbPassword, $childDb);
                    if(!$connection->connect_error){
                        $connection->set_charset('utf8mb4');
                        // IMPORTANT: all migrations above initially run on the mother DB.
                        // A reseller/child bot uses a different database, so run them again
                        // after the connection switch. Otherwise new PasarGuard queries can
                        // throw mysqli_sql_exception (unknown column) and stop callbacks.
                        ensurePasarguardRenewalSchema();
                        ensureServerConfigSchema();
                        ensureServerPlansQuotaSchema();
                        ensureUserApprovalSchema();
                        $GLOBALS['dbName'] = $childDb;
                        $dbName = $childDb;
                    }
                }
            }
        }
    }
}

// Export key context as globals (used by workers)
$GLOBALS['currentBotInstanceId'] = $currentBotInstanceId ? (int)$currentBotInstanceId : 0;
$GLOBALS['mainDbName'] = $mainDbName;

// Special offers are database-scoped. Run their migration only after a possible
// reseller-bot database switch, so mother and child bots manage independent offers.
ensureSpecialOffersSchema();
specialOfferReleaseExpiredReservations();
specialOfferSyncCompletedSales();
specialOfferDispatchStartNotifications();
if(!defined('DELTA_SPECIAL_OFFER_SHUTDOWN_REGISTERED')){
    define('DELTA_SPECIAL_OFFER_SHUTDOWN_REGISTERED', true);
    register_shutdown_function('specialOfferSyncCompletedSales');
}




function bot($method, $datas = []){
    global $botToken;
    $tokenToUse = $GLOBALS['botToken'] ?? $botToken;
    $url = "https://api.telegram.org/bot" . $tokenToUse . "/" . $method;
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    // CURLFile must be sent as multipart/form-data. http_build_query() turns it into
    // a string and Telegram never receives the uploaded QR image/document.
    $hasFile = false;
    foreach($datas as $v){
        if($v instanceof CURLFile){ $hasFile = true; break; }
    }
    if(isset($datas['reply_markup'])){
        $datas['reply_markup'] = deltaStyleReplyMarkup($datas['reply_markup']);
    }
    curl_setopt($ch, CURLOPT_POSTFIELDS, $hasFile ? $datas : http_build_query($datas));
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    $res = curl_exec($ch);
    $curlError = curl_error($ch);
    $decoded = json_decode((string)$res);
    if($curlError === '' && is_object($decoded) && empty($decoded->ok)){
        $description = strtolower((string)($decoded->description ?? ''));
        if(strpos($description,'emoji') !== false || strpos($description,'icon_custom_emoji_id') !== false || strpos($description,'custom_emoji') !== false){
            $retry=false;
            if(isset($datas['reply_markup']) && deltaMarkupHasPremiumIcons($datas['reply_markup'])){
                $datas['reply_markup']=deltaRemovePremiumIconsFromMarkup($datas['reply_markup']);
                $retry=true;
            }
            foreach(['entities','caption_entities'] as $entityField){
                if(empty($datas[$entityField])) continue;
                $list=is_string($datas[$entityField])?json_decode($datas[$entityField],true):$datas[$entityField];
                if(!is_array($list)) continue;
                $filtered=array_values(array_filter($list,function($e){ return ($e['type']??'')!=='custom_emoji'; }));
                $datas[$entityField]=json_encode($filtered,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                $retry=true;
            }
            if($retry){
                curl_setopt($ch,CURLOPT_POSTFIELDS,$hasFile?$datas:http_build_query($datas));
                $res=curl_exec($ch);
                $curlError=curl_error($ch);
                $decoded=json_decode((string)$res);
            }
        }
    }
    curl_close($ch);
    if ($curlError !== '') {
        error_log('Telegram API curl error: ' . $curlError);
        return null;
    }
    return $decoded;
}
function sendMessage($txt, $key = null, $parse ="MarkDown", $ci= null, $msg = null){
    global $from_id;
    $ci = $ci??$from_id;
    $prepared=deltaPrepareEditableTextPayload($txt,$parse);
    $payload=[
        'chat_id'=>$ci,
        'text'=>$prepared['text'],
        'reply_to_message_id'=>$msg,
        'reply_markup'=>$key,
    ];
    if(!empty($prepared['entities'])){
        $payload['entities']=json_encode($prepared['entities'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }elseif($prepared['parse_mode']!==null && $prepared['parse_mode']!==''){
        $payload['parse_mode']=$prepared['parse_mode'];
    }
    return bot('sendMessage',$payload);
}

function getAllAdminIds(){
    global $connection, $admin;
    $ids = [];
    // main admin
    if(!empty($admin)) $ids[] = (int)$admin;
    // other admins
    $stmt = $connection->prepare("SELECT `userid` FROM `users` WHERE `isAdmin` = 1");
    if($stmt){
        $stmt->execute();
        $res = $stmt->get_result();
        $stmt->close();
        while($row = $res->fetch_assoc()){
            $ids[] = (int)$row['userid'];
        }
    }
    $ids = array_values(array_unique(array_filter($ids)));
    return $ids;
}
function sendToAdmins($txt, $key = null, $parse = "MarkDown", $msg = null, $receiptHash = null){
    if($receiptHash !== null && function_exists('deltaCardAppendAdminReceipt')){
        $txt=deltaCardAppendAdminReceipt($txt,(string)$receiptHash,$parse,false);
    }
    $firstRes = null;
    foreach(getAllAdminIds() as $aid){
        $res = sendMessage($txt, $key, $parse, $aid, $msg);
        if($firstRes === null || (empty($firstRes->ok) && !empty($res->ok))) $firstRes = $res;
        if($receiptHash !== null && function_exists('deltaRememberReceiptAdminMessage')){
            deltaRememberReceiptAdminMessage($receiptHash, $aid, $res);
        }
    }
    return $firstRes;
}


// ---------------- Settings helpers (added)
function getSettingValue($type, $default=null){
    global $connection;
    $stmt = $connection->prepare("SELECT `value` FROM `setting` WHERE `type`=? LIMIT 1");
    $stmt->bind_param("s", $type);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();
    if($res && $res->num_rows>0){
        return $res->fetch_assoc()['value'];
    }
    return $default;
}
function upsertSettingValue($type, $value){
    global $connection;
    $stmt = $connection->prepare("SELECT `id` FROM `setting` WHERE `type`=? LIMIT 1");
    $stmt->bind_param("s", $type);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();
    if($res && $res->num_rows>0){
        $stmt = $connection->prepare("UPDATE `setting` SET `value`=? WHERE `type`=?");
        $stmt->bind_param("ss", $value, $type);
    }else{
        $stmt = $connection->prepare("INSERT INTO `setting` (`type`,`value`) VALUES (?,?)");
        $stmt->bind_param("ss", $type, $value);
    }
    $stmt->execute();
    $stmt->close();
    return true;
}

// ---------------- Time-limited / quantity-limited special offers ----------------
function ensureSpecialOffersSchema(){
    global $connection;
    static $checked = [];
    if(!$connection || $connection->connect_error) return false;
    try{
        $dbRes = $connection->query("SELECT DATABASE() AS db");
        $db = $dbRes ? (string)($dbRes->fetch_assoc()['db'] ?? '') : '';
        if($db !== '' && isset($checked[$db])) return true;

        $connection->query("CREATE TABLE IF NOT EXISTS `special_offers` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `plan_id` INT NOT NULL,
            `title` VARCHAR(190) NOT NULL,
            `discount_percent` INT NOT NULL DEFAULT 0,
            `starts_at` INT NOT NULL,
            `ends_at` INT NOT NULL,
            `stock_total` INT NOT NULL,
            `stock_sold` INT NOT NULL DEFAULT 0,
            `per_user_limit` INT NOT NULL DEFAULT 0,
            `active` TINYINT(1) NOT NULL DEFAULT 1,
            `created_by` BIGINT NOT NULL DEFAULT 0,
            `created_at` INT NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `offer_window` (`active`,`starts_at`,`ends_at`),
            KEY `plan_id` (`plan_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Zero keeps offers created by older versions unlimited per user.
        // Every newly-created offer asks the administrator for an explicit limit.
        addColumnIfMissing('special_offers', 'per_user_limit', '`per_user_limit` INT NOT NULL DEFAULT 0 AFTER `stock_sold`');

        $connection->query("CREATE TABLE IF NOT EXISTS `special_offer_sales` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `offer_id` INT NOT NULL,
            `pay_id` INT NOT NULL,
            `quantity` INT NOT NULL DEFAULT 1,
            `created_at` INT NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_offer_pay` (`offer_id`,`pay_id`),
            KEY `pay_id` (`pay_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $connection->query("CREATE TABLE IF NOT EXISTS `special_offer_notifications` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `offer_id` INT NOT NULL,
            `user_id` BIGINT NOT NULL,
            `created_at` INT NOT NULL DEFAULT 0,
            `notified_at` INT NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_offer_user` (`offer_id`,`user_id`),
            KEY `pending_notifications` (`notified_at`,`offer_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $paysExists = $connection->query("SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='pays'");
        $hasPays = $paysExists ? (int)($paysExists->fetch_assoc()['c'] ?? 0) : 0;
        if($hasPays){
            addColumnIfMissing('pays', 'special_offer_id', '`special_offer_id` INT NOT NULL DEFAULT 0');
            addColumnIfMissing('pays', 'special_offer_qty', '`special_offer_qty` INT NOT NULL DEFAULT 0');
            addColumnIfMissing('pays', 'special_offer_reserved_until', '`special_offer_reserved_until` INT NOT NULL DEFAULT 0');
            addColumnIfMissing('pays', 'special_offer_expiry_notified', '`special_offer_expiry_notified` TINYINT(1) NOT NULL DEFAULT 0');
        }
        if($db !== '') $checked[$db] = true;
        return true;
    }catch(Throwable $e){
        error_log('ensureSpecialOffersSchema: ' . $e->getMessage());
        return false;
    }
}

function specialOfferParseDate($input){
    $input = trim(str_replace(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'], ['0','1','2','3','4','5','6','7','8','9'], (string)$input));
    $lower=function_exists('mb_strtolower')?mb_strtolower($input,'UTF-8'):strtolower($input);
    if(in_array($lower, ['الان','now','همین الان'], true)) return time();
    if(!preg_match('/^(\d{4})[\/-](\d{1,2})[\/-](\d{1,2})\s+(\d{1,2}):(\d{2})$/u', $input, $m)) return false;
    $year=(int)$m[1]; $month=(int)$m[2]; $day=(int)$m[3]; $hour=(int)$m[4]; $minute=(int)$m[5];
    if($month < 1 || $month > 12 || $day < 1 || $day > 31 || $hour > 23 || $minute > 59) return false;
    if($year >= 1300 && $year <= 1600 && function_exists('jmktime')){
        return (int)jmktime($hour, $minute, 0, $month, $day, $year, '', 'Asia/Tehran');
    }
    try{
        $dt = DateTimeImmutable::createFromFormat('!Y-n-j G:i', "$year-$month-$day $hour:$minute", new DateTimeZone('Asia/Tehran'));
        $errors = DateTimeImmutable::getLastErrors();
        if(!$dt || (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0))) return false;
        return $dt->getTimestamp();
    }catch(Throwable $e){ return false; }
}

function specialOfferFormatDate($timestamp){
    return function_exists('jdate') ? jdate('Y/m/d H:i', (int)$timestamp) : date('Y/m/d H:i', (int)$timestamp);
}

function specialOfferCountdownText($targetAt){
    $seconds = max(0, (int)$targetAt - time());
    $days = intdiv($seconds, 86400);
    $hours = intdiv($seconds % 86400, 3600);
    $minutes = intdiv($seconds % 3600, 60);
    $secs = $seconds % 60;
    $parts = [];
    if($days > 0) $parts[] = $days . ' روز';
    if($hours > 0 || $days > 0) $parts[] = $hours . ' ساعت';
    if($minutes > 0 || $hours > 0 || $days > 0) $parts[] = $minutes . ' دقیقه';
    $parts[] = $secs . ' ثانیه';
    return implode(' و ', $parts);
}

// Compact, suspense-friendly countdown used only on the main-menu button.
// Hours intentionally keep counting past 24 (for example 49:05:08), so the
// button always has one clean HH:MM:SS shape without revealing campaign data.
function specialOfferClockText($targetAt){
    $seconds=max(0,(int)$targetAt-time());
    $hours=intdiv($seconds,3600);
    $minutes=intdiv($seconds%3600,60);
    $secs=$seconds%60;
    return sprintf('%02d:%02d:%02d',$hours,$minutes,$secs);
}

function specialOfferReleaseExpiredReservations(){
    global $connection;
    if(!$connection || $connection->connect_error) return 0;
    try{
        $now=time();
        $stmt=$connection->prepare("UPDATE `pays`
                                    SET `state`='expired_special_offer'
                                    WHERE `type`='BUY_SUB' AND `special_offer_id`>0
                                      AND `state`='pending'
                                      AND `special_offer_reserved_until`>0
                                      AND `special_offer_reserved_until`<=?");
        $stmt->bind_param('i',$now); $stmt->execute();
        $count=$stmt->affected_rows; $stmt->close();
        return max(0,(int)$count);
    }catch(Throwable $e){
        error_log('specialOfferReleaseExpiredReservations: '.$e->getMessage());
        return 0;
    }
}

function specialOfferReservedQuantity($offerId, $excludeHash=''){
    global $connection;
    $offerId=(int)$offerId; if($offerId<=0) return 0;
    $now=time();
    $sql="SELECT COALESCE(SUM(p.`special_offer_qty`),0) AS reserved_count
          FROM `pays` p
          WHERE p.`special_offer_id`=?
            AND p.`special_offer_reserved_until`>?
            AND p.`state` IN ('pending','have_sent','0','paid','approved','paid_with_wallet','paid_with_quota')
            AND NOT EXISTS (
                SELECT 1 FROM `special_offer_sales` s
                WHERE s.`offer_id`=p.`special_offer_id` AND s.`pay_id`=p.`id`
            )";
    if($excludeHash!=='') $sql.=" AND p.`hash_id`<>?";
    try{
        $stmt=$connection->prepare($sql);
        if($excludeHash!=='') $stmt->bind_param('iis',$offerId,$now,$excludeHash);
        else $stmt->bind_param('ii',$offerId,$now);
        $stmt->execute();
        $reserved=max(0,(int)($stmt->get_result()->fetch_assoc()['reserved_count'] ?? 0));
        $stmt->close(); return $reserved;
    }catch(Throwable $e){
        error_log('specialOfferReservedQuantity: '.$e->getMessage());
        return 0;
    }
}

function specialOfferReservationIsValid($payInfo, $expireIfNeeded=true){
    global $connection;
    if(!$payInfo || (int)($payInfo['special_offer_id'] ?? 0)<=0) return true;
    $state=(string)($payInfo['state'] ?? '');
    $reservedUntil=(int)($payInfo['special_offer_reserved_until'] ?? 0);
    $valid=false;
    if($state==='pending' && $reservedUntil>0){
        $valid=$reservedUntil>time();
    }elseif($state==='pending' && $reservedUntil===0){
        // In the final five minutes invoices are deliberately unreserved. They
        // stay payable only while the campaign itself is still live.
        $now=time(); $offerId=(int)$payInfo['special_offer_id'];
        $stmt=$connection->prepare("SELECT `id` FROM `special_offers` WHERE `id`=? AND `active`=1 AND `starts_at`<=? AND `ends_at`>? AND `stock_sold`<`stock_total` LIMIT 1");
        $stmt->bind_param('iii',$offerId,$now,$now); $stmt->execute();
        $valid=$stmt->get_result()->num_rows>0; $stmt->close();
    }
    if(!$valid && $expireIfNeeded && (string)($payInfo['state'] ?? '')==='pending'){
        $hash=(string)($payInfo['hash_id'] ?? '');
        if($hash!==''){
            $stmt=$connection->prepare("UPDATE `pays` SET `state`='expired_special_offer' WHERE `hash_id`=? AND `state`='pending'");
            $stmt->bind_param('s',$hash); $stmt->execute(); $stmt->close();
        }
    }
    return $valid;
}

function specialOfferExtendReservation($payInfo, $seconds=1200){
    global $connection;
    if(!$payInfo || (int)($payInfo['special_offer_id'] ?? 0)<=0 || (string)($payInfo['state'] ?? '')!=='pending') return true;
    $until=time()+max(60,(int)$seconds); $hash=(string)$payInfo['hash_id'];
    $stmt=$connection->prepare("UPDATE `pays` SET `special_offer_reserved_until`=? WHERE `hash_id`=? AND `state`='pending'");
    $stmt->bind_param('is',$until,$hash); $stmt->execute(); $ok=$stmt->affected_rows>0; $stmt->close();
    return $ok;
}

function specialOfferProgressBar($sold, $total, $segments=10){
    $total=max(1,(int)$total); $sold=max(0,min($total,(int)$sold)); $segments=max(5,min(20,(int)$segments));
    $filled=(int)floor(($sold*$segments)/$total);
    if($sold>0 && $filled===0) $filled=1;
    if($sold===$total) $filled=$segments;
    $percent=(int)floor(($sold*100)/$total);
    return str_repeat('█',$filled).str_repeat('░',$segments-$filled)." {$sold}/{$total} ({$percent}٪)";
}

function specialOfferNotificationSubscribed($offerId, $userId){
    global $connection;
    $offerId=(int)$offerId; $userId=(int)$userId;
    if($offerId<=0 || $userId<=0) return false;
    try{
        $stmt=$connection->prepare("SELECT `id` FROM `special_offer_notifications` WHERE `offer_id`=? AND `user_id`=? AND `notified_at`=0 LIMIT 1");
        $stmt->bind_param('ii',$offerId,$userId); $stmt->execute();
        $found=$stmt->get_result()->num_rows>0; $stmt->close(); return $found;
    }catch(Throwable $e){ return false; }
}

// Start a lightweight one-shot worker when the first user asks to be notified.
// The normal one-minute cron remains the fallback, while this worker loads the
// bot directly at the exact campaign start time.
function specialOfferCliBinary(){
    $candidates=[];
    if(defined('PHP_BINDIR')) $candidates[]=rtrim(PHP_BINDIR,'/').'/php';
    $candidates[]='/usr/bin/php';
    $candidates[]='/usr/local/bin/php';
    if(defined('PHP_BINARY')) $candidates[]=PHP_BINARY;
    foreach(array_unique($candidates) as $candidate){
        if($candidate!=='' && is_file($candidate) && is_executable($candidate) && stripos(basename($candidate),'fpm')===false) return $candidate;
    }
    return 'php';
}

function specialOfferScheduleStartWakeup($offer){
    $offerId=(int)($offer['id'] ?? 0);
    $startsAt=(int)($offer['starts_at'] ?? 0);
    if($offerId<=0 || $startsAt<=time()) return false;

    $worker=__DIR__.'/special_offer_notify_worker.php';
    if(!is_file($worker)) return false;
    $botInstanceId=(int)($GLOBALS['currentBotInstanceId'] ?? 0);

    // Avoid spawning one process per subscriber/request when a worker for this
    // exact bot and offer is already waiting.
    $lockPath=sys_get_temp_dir().'/delta-special-offer-'.sha1($botInstanceId.'|'.$offerId).'.lock';
    $probe=@fopen($lockPath,'c');
    if($probe){
        if(!@flock($probe,LOCK_EX|LOCK_NB)){ @fclose($probe); return true; }
        @flock($probe,LOCK_UN); @fclose($probe);
    }

    $php=specialOfferCliBinary();
    $command='nohup '.escapeshellarg($php).' '.escapeshellarg($worker).' '
        .escapeshellarg((string)$startsAt).' '.escapeshellarg((string)$offerId).' '
        .escapeshellarg((string)$botInstanceId).' >/dev/null 2>&1 &';
    if(function_exists('exec')){
        $output=[]; $exitCode=1;
        @exec($command,$output,$exitCode);
        if($exitCode===0) return true;
    }
    if(function_exists('shell_exec')){
        $result=@shell_exec($command);
        return true;
    }
    if(function_exists('system')){
        $exitCode=1; @system($command,$exitCode);
        return $exitCode===0;
    }
    return false;
}

function specialOfferDispatchStartNotifications($limit=50){
    global $connection;
    if(!$connection || $connection->connect_error) return 0;
    try{
        $now=time(); $limit=max(1,min(500,(int)$limit));
        $stmt=$connection->prepare("SELECT n.`id`,n.`offer_id`,n.`user_id`
                                    FROM `special_offer_notifications` n
                                    INNER JOIN `special_offers` o ON o.`id`=n.`offer_id`
                                    WHERE n.`notified_at`=0 AND o.`active`=1
                                      AND o.`starts_at`<=? AND o.`ends_at`>?
                                      AND o.`stock_sold`<o.`stock_total`
                                    ORDER BY n.`id` ASC LIMIT ?");
        $stmt->bind_param('iii',$now,$now,$limit); $stmt->execute();
        $rows=[];
        $result=$stmt->get_result();
        while($row=$result->fetch_assoc()) $rows[]=$row;
        $stmt->close();
        $sent=0;
        foreach($rows as $row){
            $id=(int)$row['id']; $claim=-$now;
            $claimStmt=$connection->prepare("UPDATE `special_offer_notifications` SET `notified_at`=? WHERE `id`=? AND `notified_at`=0");
            $claimStmt->bind_param('ii',$claim,$id); $claimStmt->execute(); $claimed=$claimStmt->affected_rows>0; $claimStmt->close();
            if(!$claimed) continue;
            $keys=json_encode(['inline_keyboard'=>[[['text'=>'🔥 دیدن پیشنهاد امروز','callback_data'=>'specialOfferToday']]]],JSON_UNESCAPED_UNICODE);
            $result=bot('sendMessage',['chat_id'=>(int)$row['user_id'],'text'=>"🔥 پیشنهاد مخفی امروز همین الان فعال شد!\n\n⏳ موجودی محدود است؛ قبل از تمام‌شدن ببینش.",'reply_markup'=>$keys]);
            $ok=(is_object($result) && !empty($result->ok)) || (is_array($result) && !empty($result['ok']));
            $errorCode=is_object($result) ? (int)($result->error_code ?? 0) : (is_array($result) ? (int)($result['error_code'] ?? 0) : 0);
            // Retry transient/rate-limit failures on the next minute; a 403
            // means the user blocked the bot and should not be retried.
            $done=$ok ? time() : ($errorCode===403 ? -1 : 0);
            $doneStmt=$connection->prepare("UPDATE `special_offer_notifications` SET `notified_at`=? WHERE `id`=?");
            $doneStmt->bind_param('ii',$done,$id); $doneStmt->execute(); $doneStmt->close();
            if($ok) $sent++;
        }
        return $sent;
    }catch(Throwable $e){
        error_log('specialOfferDispatchStartNotifications: '.$e->getMessage());
        return 0;
    }
}

// Returns the live offer or, when none has started yet, the nearest upcoming
// offer. Unlike getActiveSpecialOffer(), this is only for menu/preview display.
function getVisibleSpecialOffer($offerId = 0){
    global $connection;
    ensureSpecialOffersSchema();
    $now=time();
    $sql="SELECT o.*,sp.`title` AS plan_title,sp.`price` AS plan_price,sp.`volume` AS plan_volume,sp.`days` AS plan_days,sp.`catid`,sp.`server_id`
          FROM `special_offers` o
          INNER JOIN `server_plans` sp ON sp.`id`=o.`plan_id` AND sp.`active`=1
          INNER JOIN `server_info` si ON si.`id`=sp.`server_id` AND si.`active`=1 AND si.`state`=1 AND si.`ucount`>0
          WHERE o.`active`=1 AND o.`ends_at`>? AND o.`stock_sold`<o.`stock_total`";
    if((int)$offerId>0) $sql.=" AND o.`id`=?";
    $sql.=" ORDER BY CASE WHEN o.`starts_at`<=? THEN 0 ELSE 1 END ASC,
                    CASE WHEN o.`starts_at`<=? THEN o.`id` ELSE o.`starts_at` END ASC
            LIMIT 1";
    try{
        $stmt=$connection->prepare($sql);
        if((int)$offerId>0){ $oid=(int)$offerId; $stmt->bind_param('iiii',$now,$oid,$now,$now); }
        else $stmt->bind_param('iii',$now,$now,$now);
        $stmt->execute(); $row=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if($row){
            $row['remaining']=max(0,(int)$row['stock_total']-(int)$row['stock_sold']);
            $row['reserved']=specialOfferReservedQuantity((int)$row['id']);
            $row['available_remaining']=max(0,(int)$row['remaining']-(int)$row['reserved']);
            $row['has_started']=((int)$row['starts_at']<=time());
        }
        return $row ?: null;
    }catch(Throwable $e){
        error_log('getVisibleSpecialOffer: '.$e->getMessage());
        return null;
    }
}

function getActiveSpecialOffer($offerId = 0){
    global $connection;
    ensureSpecialOffersSchema();
    $now = time();
    $sql = "SELECT o.*,sp.`title` AS plan_title,sp.`price` AS plan_price,sp.`volume` AS plan_volume,sp.`days` AS plan_days,sp.`catid`,sp.`server_id`
            FROM `special_offers` o
            INNER JOIN `server_plans` sp ON sp.`id`=o.`plan_id` AND sp.`active`=1
            INNER JOIN `server_info` si ON si.`id`=sp.`server_id` AND si.`active`=1 AND si.`state`=1 AND si.`ucount`>0
            WHERE o.`active`=1 AND o.`starts_at`<=? AND o.`ends_at`>? AND o.`stock_sold`<o.`stock_total`";
    if((int)$offerId > 0) $sql .= " AND o.`id`=?";
    $sql .= " ORDER BY o.`id` DESC LIMIT 1";
    try{
        $stmt=$connection->prepare($sql);
        if((int)$offerId > 0){ $oid=(int)$offerId; $stmt->bind_param('iii',$now,$now,$oid); }
        else $stmt->bind_param('ii',$now,$now);
        $stmt->execute();
        $row=$stmt->get_result()->fetch_assoc();
        $stmt->close();
        if($row){
            $row['remaining']=max(0,(int)$row['stock_total']-(int)$row['stock_sold']);
            $row['reserved']=specialOfferReservedQuantity((int)$row['id']);
            $row['available_remaining']=max(0,(int)$row['remaining']-(int)$row['reserved']);
        }
        return $row ?: null;
    }catch(Throwable $e){
        error_log('getActiveSpecialOffer: ' . $e->getMessage());
        return null;
    }
}

// Per-user usage is based only on rows that specialOfferSyncCompletedSales()
// confirmed as successful purchases with real generated orders. Pending or
// failed invoices therefore never consume a user's allowance.
function specialOfferUserLimitInfo($offer, $userId){
    global $connection;
    $limit=max(0,(int)($offer['per_user_limit'] ?? 0));
    $used=0;
    $offerId=(int)($offer['id'] ?? 0);
    $userId=(int)$userId;
    if($offerId>0 && $userId>0){
        try{
            $stmt=$connection->prepare("SELECT COALESCE(SUM(s.`quantity`),0) AS used_count
                                        FROM `special_offer_sales` s
                                        INNER JOIN `pays` p ON p.`id`=s.`pay_id`
                                        WHERE s.`offer_id`=? AND p.`user_id`=?");
            $stmt->bind_param('ii',$offerId,$userId);
            $stmt->execute();
            $used=max(0,(int)($stmt->get_result()->fetch_assoc()['used_count'] ?? 0));
            $stmt->close();
        }catch(Throwable $e){
            error_log('specialOfferUserLimitInfo: '.$e->getMessage());
            // Fail closed for limited campaigns so a database error cannot
            // silently bypass the administrator's configured purchase cap.
            if($limit>0) $used=$limit;
        }
    }
    $remaining=$limit>0 ? max(0,$limit-$used) : null;
    return [
        'limit'=>$limit,
        'used'=>$used,
        'remaining'=>$remaining,
        'can_buy'=>($limit===0 || $remaining>0)
    ];
}

function specialOfferIdFromTemp($temp){
    return preg_match('/__SPECIAL_OFFER_ID__=(\d+)/', (string)$temp, $m) ? (int)$m[1] : 0;
}

function specialOfferSetUserContext($offerId){
    global $userInfo;
    $marker='__SPECIAL_OFFER_ID__='.(int)$offerId;
    setUser($marker, 'temp');
    if(is_array($userInfo)) $userInfo['temp']=$marker;
}

function specialOfferCurrentForPlan($planId, $buyType=''){
    global $userInfo;
    $offerId=0;
    if(preg_match('/^offer(\d+)$/',(string)$buyType,$m)) $offerId=(int)$m[1];
    if($offerId<=0) $offerId=specialOfferIdFromTemp($userInfo['temp'] ?? '');
    if($offerId <= 0) return null;
    $offer=getActiveSpecialOffer($offerId);
    return ($offer && (int)$offer['plan_id']===(int)$planId) ? $offer : null;
}

function specialOfferApplyDiscount($price, $offer){
    $price=max(0,(int)$price);
    if(!$offer || $price===0) return $price;
    $percent=max(0,min(99,(int)($offer['discount_percent'] ?? 0)));
    $discount=(int)floor($price*$percent/100);
    return max(1,$price-$discount);
}

function specialOfferAttachPay($hashId, $offerId, $quantity=1, &$errorCode=null){
    global $connection;
    $errorCode=null;
    $quantity=max(1,(int)$quantity);
    specialOfferReleaseExpiredReservations();
    $offer=getActiveSpecialOffer((int)$offerId);
    if(!$offer){ $errorCode='stock'; return false; }
    $payStmt=$connection->prepare("SELECT `user_id`,`plan_id`,`state` FROM `pays` WHERE `hash_id`=? LIMIT 1");
    $payStmt->bind_param('s',$hashId); $payStmt->execute();
    $pay=$payStmt->get_result()->fetch_assoc(); $payStmt->close();
    if(!$pay || (int)$pay['plan_id']!==(int)$offer['plan_id'] || (string)$pay['state']!=='pending'){ $errorCode='payment'; return false; }
    $userLimit=specialOfferUserLimitInfo($offer,(int)$pay['user_id']);
    if($userLimit['limit']>0 && (int)$userLimit['remaining']<$quantity){ $errorCode='user_limit'; return false; }
    try{
        $connection->begin_transaction();
        $now=time();
        $lockStmt=$connection->prepare("SELECT `plan_id`,`stock_total`,`stock_sold`,`starts_at`,`ends_at`,`active` FROM `special_offers` WHERE `id`=? FOR UPDATE");
        $lockStmt->bind_param('i',$offerId); $lockStmt->execute(); $locked=$lockStmt->get_result()->fetch_assoc(); $lockStmt->close();
        if(!$locked || !(int)$locked['active'] || (int)$locked['starts_at']>$now || (int)$locked['ends_at']<=$now){
            $connection->rollback(); $errorCode='stock'; return false;
        }
        // The offer row lock serializes invoice creation. This closes the
        // double-click/concurrent-webhook gap that a UI-only check cannot cover.
        $userId=(int)$pay['user_id'];
        $duplicateStmt=$connection->prepare("SELECT `hash_id` FROM `pays`
                                             WHERE `special_offer_id`=? AND `user_id`=?
                                               AND `state`='pending' AND `hash_id`<>?
                                               AND (`special_offer_reserved_until`=0 OR `special_offer_reserved_until`>?)
                                             LIMIT 1 FOR UPDATE");
        $duplicateStmt->bind_param('iisi',$offerId,$userId,$hashId,$now);
        $duplicateStmt->execute();
        $duplicateExists=$duplicateStmt->get_result()->num_rows>0;
        $duplicateStmt->close();
        if($duplicateExists){
            $connection->rollback(); $errorCode='duplicate_invoice'; return false;
        }
        $reserved=specialOfferReservedQuantity($offerId,$hashId);
        $available=max(0,(int)$locked['stock_total']-(int)$locked['stock_sold']-$reserved);
        if($available<$quantity){ $connection->rollback(); $errorCode='stock'; return false; }
        // A normal invoice reserves for five minutes. If the campaign itself
        // ends sooner, issue the invoice with zero reservation and re-check
        // inventory atomically when the user presses wallet payment.
        $reservedUntil=((int)$locked['ends_at']-$now)>=300 ? $now+300 : 0;
        $planId=(int)$offer['plan_id'];
        $stmt=$connection->prepare("UPDATE `pays` SET `special_offer_id`=?,`special_offer_qty`=?,`special_offer_reserved_until`=? WHERE `hash_id`=? AND `plan_id`=? AND `state`='pending'");
        $stmt->bind_param('iiisi',$offerId,$quantity,$reservedUntil,$hashId,$planId);
        $stmt->execute(); $ok=$stmt->affected_rows>0; $stmt->close();
        if(!$ok){ $connection->rollback(); $errorCode='payment'; return false; }
        $connection->commit(); return true;
    }catch(Throwable $e){
        $connection->rollback(); error_log('specialOfferAttachPay: '.$e->getMessage());
        $errorCode='payment'; return false;
    }
}

// Atomically claim stock for an unreserved final-minutes invoice immediately
// before wallet payment. This is an internal payment lock, not a reservation
// created at invoice time, so multiple invoices cannot oversell the last unit.
function specialOfferClaimForWalletPayment(&$payInfo, $userId=0, &$errorCode=null){
    global $connection;
    $errorCode=null;
    if(!$payInfo || (int)($payInfo['special_offer_id'] ?? 0)<=0) return true;
    $now=time();
    if($userId>0 && (int)($payInfo['user_id'] ?? 0)!==(int)$userId){ $errorCode='owner'; return false; }
    $reservedUntil=(int)($payInfo['special_offer_reserved_until'] ?? 0);
    if($reservedUntil>$now){
        // Payment has started: keep the internal claim alive while service
        // creation finishes, without changing the five-minute invoice window.
        $claimUntil=$now+300; $hash=(string)($payInfo['hash_id'] ?? '');
        $stmt=$connection->prepare("UPDATE `pays` SET `special_offer_reserved_until`=? WHERE `hash_id`=? AND `state`='pending' AND `special_offer_reserved_until`>?");
        $stmt->bind_param('isi',$claimUntil,$hash,$now); $stmt->execute();
        $updated=$stmt->affected_rows>0; $stmt->close();
        if(!$updated){ $errorCode='expired'; return false; }
        $payInfo['special_offer_reserved_until']=$claimUntil;
        return true;
    }
    if($reservedUntil>0){ $errorCode='expired'; return false; }

    $offerId=(int)$payInfo['special_offer_id'];
    $hash=(string)($payInfo['hash_id'] ?? '');
    $quantity=max(1,(int)($payInfo['special_offer_qty'] ?? 1));
    try{
        specialOfferReleaseExpiredReservations();
        $connection->begin_transaction();
        $offerStmt=$connection->prepare("SELECT * FROM `special_offers` WHERE `id`=? FOR UPDATE");
        $offerStmt->bind_param('i',$offerId); $offerStmt->execute();
        $offer=$offerStmt->get_result()->fetch_assoc(); $offerStmt->close();

        $payStmt=$connection->prepare("SELECT * FROM `pays` WHERE `hash_id`=? FOR UPDATE");
        $payStmt->bind_param('s',$hash); $payStmt->execute();
        $lockedPay=$payStmt->get_result()->fetch_assoc(); $payStmt->close();

        if(!$offer || !$lockedPay || (string)$lockedPay['state']!=='pending' || (int)$lockedPay['special_offer_id']!==$offerId){
            $connection->rollback(); $errorCode='payment'; return false;
        }
        if($userId>0 && (int)$lockedPay['user_id']!==(int)$userId){
            $connection->rollback(); $errorCode='owner'; return false;
        }
        if(!(int)$offer['active'] || (int)$offer['starts_at']>$now || (int)$offer['ends_at']<=$now || (int)$offer['stock_sold']>=(int)$offer['stock_total']){
            $connection->rollback(); $errorCode='ended'; return false;
        }
        $limitInfo=specialOfferUserLimitInfo($offer,(int)$lockedPay['user_id']);
        if($limitInfo['limit']>0 && (int)$limitInfo['remaining']<$quantity){
            $connection->rollback(); $errorCode='user_limit'; return false;
        }
        $reserved=specialOfferReservedQuantity($offerId,$hash);
        $available=max(0,(int)$offer['stock_total']-(int)$offer['stock_sold']-$reserved);
        if($available<$quantity){
            $connection->rollback(); $errorCode='stock'; return false;
        }

        $claimUntil=$now+300;
        $updateStmt=$connection->prepare("UPDATE `pays` SET `special_offer_reserved_until`=? WHERE `hash_id`=? AND `state`='pending' AND `special_offer_reserved_until`=0");
        $updateStmt->bind_param('is',$claimUntil,$hash); $updateStmt->execute();
        $updated=$updateStmt->affected_rows>0; $updateStmt->close();
        if(!$updated){ $connection->rollback(); $errorCode='payment'; return false; }
        $connection->commit();
        $payInfo['special_offer_reserved_until']=$claimUntil;
        return true;
    }catch(Throwable $e){
        $connection->rollback();
        error_log('specialOfferClaimForWalletPayment: '.$e->getMessage());
        $errorCode='payment'; return false;
    }
}

// Load every field required to re-render an existing special-offer invoice.
// The invoice price always comes from pays.price, never from the current plan
// price, so returning to an invoice cannot lose its campaign discount.
function specialOfferGetInvoiceByHash($hashId, $userId=0){
    global $connection;
    $hashId=(string)$hashId;
    if($hashId==='') return null;
    $sql="SELECT p.*,o.`discount_percent`,o.`ends_at` AS `offer_ends_at`,
                 sp.`title` AS `plan_title`,sp.`volume` AS `plan_volume`,
                 sp.`days` AS `plan_days`,sp.`descr` AS `plan_desc`,
                 sc.`title` AS `category_title`
          FROM `pays` p
          INNER JOIN `special_offers` o ON o.`id`=p.`special_offer_id`
          INNER JOIN `server_plans` sp ON sp.`id`=p.`plan_id`
          LEFT JOIN `server_categories` sc ON sc.`id`=sp.`catid`
          WHERE p.`hash_id`=? AND p.`special_offer_id`>0";
    if((int)$userId>0) $sql.=" AND p.`user_id`=?";
    $sql.=" LIMIT 1";
    try{
        $stmt=$connection->prepare($sql);
        if((int)$userId>0){ $uid=(int)$userId; $stmt->bind_param('si',$hashId,$uid); }
        else $stmt->bind_param('s',$hashId);
        $stmt->execute(); $invoice=$stmt->get_result()->fetch_assoc(); $stmt->close();
        return $invoice ?: null;
    }catch(Throwable $e){
        error_log('specialOfferGetInvoiceByHash: '.$e->getMessage());
        return null;
    }
}

function specialOfferInvoiceExpiresAt($invoice){
    if(!$invoice) return 0;
    $reservedUntil=(int)($invoice['special_offer_reserved_until'] ?? 0);
    if($reservedUntil>0) return $reservedUntil;
    return max(0,(int)($invoice['offer_ends_at'] ?? 0));
}

function specialOfferInvoiceTimerText($invoice){
    $seconds=max(0,specialOfferInvoiceExpiresAt($invoice)-time());
    $hours=intdiv($seconds,3600);
    $minutes=intdiv($seconds%3600,60);
    $secs=$seconds%60;
    return $hours>0 ? sprintf('%02d:%02d:%02d',$hours,$minutes,$secs) : sprintf('%02d:%02d',$minutes,$secs);
}

function specialOfferFindPendingInvoice($offerId, $userId){
    global $connection;
    $offerId=(int)$offerId; $userId=(int)$userId;
    if($offerId<=0 || $userId<=0) return null;
    specialOfferReleaseExpiredReservations();
    try{
        $stmt=$connection->prepare("SELECT `hash_id` FROM `pays`
                                    WHERE `special_offer_id`=? AND `user_id`=?
                                      AND `type`='BUY_SUB' AND `state`='pending'
                                    ORDER BY `id` DESC LIMIT 10");
        $stmt->bind_param('ii',$offerId,$userId); $stmt->execute();
        $rows=[]; $result=$stmt->get_result();
        while($row=$result->fetch_assoc()) $rows[]=$row;
        $stmt->close();
        foreach($rows as $row){
            $invoice=specialOfferGetInvoiceByHash((string)$row['hash_id'],$userId);
            if($invoice && specialOfferReservationIsValid($invoice,true)) return $invoice;
        }
    }catch(Throwable $e){
        error_log('specialOfferFindPendingInvoice: '.$e->getMessage());
    }
    return null;
}

function specialOfferInvoiceKeyboard($hashId){
    global $buttonValues;
    $hashId=(string)$hashId;
    $payLabel=(string)($buttonValues['pay_with_wallet'] ?? '💰 پرداخت با موجودی');
    $backLabel=(string)($buttonValues['back_to_main'] ?? '↩️ بازگشت به منوی اصلی');
    return json_encode(['inline_keyboard'=>[
        [['text'=>$payLabel,'callback_data'=>'payWithWallet'.$hashId]],
        [['text'=>'🔄 بروزرسانی تایمر','callback_data'=>'specialOfferInvoice'.$hashId]],
        [['text'=>$backLabel,'callback_data'=>'mainMenu']]
    ]],JSON_UNESCAPED_UNICODE);
}

function specialOfferBuildInvoiceMessage($invoice, $wallet){
    if(!$invoice) return '';
    $wallet=(int)$wallet;
    $price=(int)($invoice['price'] ?? 0);
    $walletAfter=max(0,$wallet-$price);
    $category=trim((string)($invoice['category_title'] ?? ''));
    $title=trim((string)($invoice['plan_title'] ?? ''));
    $planName=trim($category.' '.$title);
    $safeName=htmlspecialchars($planName,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $safeDesc=htmlspecialchars((string)($invoice['plan_desc'] ?? $invoice['description'] ?? ''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $separator='●-●-●-●-●-●-●-●-●-●-●-●-●-●-●-●-●-●-●-';
    $timer=specialOfferInvoiceTimerText($invoice);
    $timerLabel=(int)($invoice['special_offer_reserved_until'] ?? 0)>0
        ? '⏳ زمان باقی‌مانده رزرو پنج‌دقیقه‌ای'
        : '⏳ زمان باقی‌مانده اعتبار فاکتور';
    $msg="🧾 فاکتور پیشنهاد ویژه🔥💥\n\n"
        ."{$separator}\n\n"
        ."📦 پلن: {$safeName}\n"
        ."🔋 حجم: ".($invoice['plan_volume'] ?? 0)." گیگابایت\n"
        ."⏰ مدت: ".($invoice['plan_days'] ?? 0)." روز\n"
        ."🏷 تخفیف طرح: ".(int)($invoice['discount_percent'] ?? 0)."٪\n"
        ."✅ مبلغ نهایی قابل پرداخت: ".number_format($price)." تومان\n\n"
        ."{$separator}\n\n"
        ."💳 روش پرداخت: فقط موجودی کیف پول\n\n"
        ."⚠️جهت خرید باید حتما کیف پولتون موجودی داشته باشه و با پرداخت موجودی خرید تکمیل کنید⚠️\n\n"
        ."{$timerLabel}: <code>{$timer}</code>\n\n"
        ."{$separator}\n\n"
        ."💰 موجودی فعلی: ".number_format($wallet)." تومان\n"
        ."💳 موجودی بعد از خرید: ".number_format($walletAfter)." تومان";
    if($safeDesc!=='') $msg.="\n📝 توضیحات: {$safeDesc}";
    if(function_exists('deltaTrackingLine') && !empty($invoice['hash_id'])) $msg.="\n\n".deltaTrackingLine($invoice['hash_id']);
    return $msg;
}

// Telegram messages cannot tick on their own. The invoice includes a refresh
// button, and this one-shot worker sends the cancellation notice at the exact
// expiry time even if the user has left the invoice page.
function specialOfferScheduleInvoiceExpiry($invoice){
    if(!$invoice || (string)($invoice['state'] ?? '')!=='pending') return false;
    $expiresAt=specialOfferInvoiceExpiresAt($invoice);
    $hashId=(string)($invoice['hash_id'] ?? '');
    if($expiresAt<=time() || $hashId==='') return false;
    $worker=__DIR__.'/special_offer_invoice_expiry_worker.php';
    if(!is_file($worker)) return false;
    $botInstanceId=(int)($GLOBALS['currentBotInstanceId'] ?? 0);
    $lockPath=sys_get_temp_dir().'/delta-special-invoice-'.sha1($botInstanceId.'|'.$hashId).'.lock';
    $probe=@fopen($lockPath,'c');
    if($probe){
        if(!@flock($probe,LOCK_EX|LOCK_NB)){ @fclose($probe); return true; }
        @flock($probe,LOCK_UN); @fclose($probe);
    }
    $php=specialOfferCliBinary();
    $command='nohup '.escapeshellarg($php).' '.escapeshellarg($worker).' '
        .escapeshellarg((string)$expiresAt).' '.escapeshellarg($hashId).' '
        .escapeshellarg((string)$botInstanceId).' >/dev/null 2>&1 &';
    if(function_exists('exec')){
        $output=[]; $exitCode=1; @exec($command,$output,$exitCode);
        if($exitCode===0) return true;
    }
    if(function_exists('shell_exec')){ @shell_exec($command); return true; }
    if(function_exists('system')){ $exitCode=1; @system($command,$exitCode); return $exitCode===0; }
    return false;
}

// Count only completed purchases which produced real order rows. This makes the
// limited stock independent of failed/cancelled payments and safe across all gateways.
function specialOfferSyncCompletedSales(){
    global $connection;
    if(!$connection || $connection->connect_error) return;
    try{
        ensureSpecialOffersSchema();
        $sql="SELECT p.`id`,p.`special_offer_id`,p.`special_offer_qty`,p.`user_id`,p.`plan_id`,p.`request_date`
              FROM `pays` p
              LEFT JOIN `special_offer_sales` s ON s.`offer_id`=p.`special_offer_id` AND s.`pay_id`=p.`id`
              WHERE p.`special_offer_id`>0 AND p.`type`='BUY_SUB'
                AND p.`state` IN ('paid','approved','paid_with_wallet','paid_with_quota')
                AND s.`id` IS NULL ORDER BY p.`id` ASC LIMIT 50";
        $res=$connection->query($sql);
        if(!$res) return;
        while($pay=$res->fetch_assoc()){
            $payId=(int)$pay['id']; $offerId=(int)$pay['special_offer_id'];
            $wanted=max(1,(int)$pay['special_offer_qty']);
            $from=max(0,(int)$pay['request_date']); $now=time()+10;
            $stmt=$connection->prepare("SELECT COUNT(*) AS c FROM `orders_list` WHERE `userid`=? AND `fileid`=? AND CAST(`date` AS UNSIGNED)>=? AND CAST(`date` AS UNSIGNED)<=?");
            $uid=(int)$pay['user_id']; $planId=(int)$pay['plan_id'];
            $stmt->bind_param('iiii',$uid,$planId,$from,$now); $stmt->execute();
            $count=(int)($stmt->get_result()->fetch_assoc()['c'] ?? 0); $stmt->close();
            $quantity=min($wanted,$count);
            if($quantity<1) continue;
            $connection->begin_transaction();
            try{
                $stmt=$connection->prepare("INSERT IGNORE INTO `special_offer_sales` (`offer_id`,`pay_id`,`quantity`,`created_at`) VALUES (?,?,?,?)");
                $created=time(); $stmt->bind_param('iiii',$offerId,$payId,$quantity,$created); $stmt->execute();
                $inserted=$stmt->affected_rows>0; $stmt->close();
                if($inserted){
                    $stmt=$connection->prepare("UPDATE `special_offers` SET `stock_sold`=`stock_sold`+? WHERE `id`=?");
                    $stmt->bind_param('ii',$quantity,$offerId); $stmt->execute(); $stmt->close();
                }
                $connection->commit();
            }catch(Throwable $inner){
                $connection->rollback();
                error_log('specialOfferSyncCompletedSales item: '.$inner->getMessage());
            }
        }
    }catch(Throwable $e){
        error_log('specialOfferSyncCompletedSales: '.$e->getMessage());
    }
}


// Ensure an administrator has a user row in the active bot database.
// Older code silently reported success when UPDATE matched zero rows.
function ensureBotAdminUserRow($userId, $makeAdmin=true){
    global $connection;
    $userId=(int)$userId;
    if($userId<=0 || !$connection || $connection->connect_error) return false;
    try{
        $stmt=$connection->prepare("SELECT `id` FROM `users` WHERE `userid`=? LIMIT 1");
        if(!$stmt) return false;
        $uid=(string)$userId;
        $stmt->bind_param('s',$uid);
        $stmt->execute();
        $res=$stmt->get_result();
        $exists=$res && $res->num_rows>0;
        $stmt->close();
        if($exists){
            if($makeAdmin){
                $stmt=$connection->prepare("UPDATE `users` SET `isAdmin`=1 WHERE `userid`=?");
                if(!$stmt) return false;
                $stmt->bind_param('s',$uid);
                $ok=$stmt->execute();
                $stmt->close();
                return (bool)$ok;
            }
            return true;
        }
        $name='مدیر ربات';
        $username='';
        $refcode='0';
        $date=(string)time();
        $isAdmin=$makeAdmin?1:0;
        $stmt=$connection->prepare("INSERT INTO `users` (`userid`,`name`,`username`,`refcode`,`wallet`,`date`,`step`,`isAdmin`) VALUES (?,?,?,?,0,?,'none',?)");
        if(!$stmt) return false;
        $stmt->bind_param('sssssi',$uid,$name,$username,$refcode,$date,$isAdmin);
        $ok=$stmt->execute();
        $stmt->close();
        return (bool)$ok;
    }catch(Throwable $e){
        error_log('ensureBotAdminUserRow: '.$e->getMessage());
        return false;
    }
}

function getCurrentPrimaryAdminId(){
    global $admin;
    return (int)$admin;
}

// Change the primary administrator for either the mother bot or the active reseller bot.
function setCurrentPrimaryAdminId($newAdminId){
    global $admin,$isChildBot,$currentBotInstanceId,$childBotRow,$mainDbName,$dbUserName,$dbPassword;
    $newAdminId=(int)$newAdminId;
    if($newAdminId<=0) return false;
    $ok=false;
    try{
        if(!empty($isChildBot) && !empty($currentBotInstanceId)){
            $mainConn=@new mysqli('localhost',$dbUserName,$dbPassword,$mainDbName);
            if(!$mainConn || $mainConn->connect_error) return false;
            $mainConn->set_charset('utf8mb4');
            $stmt=$mainConn->prepare("UPDATE `reseller_bots` SET `admin_userid`=? WHERE `id`=? LIMIT 1");
            if($stmt){
                $rid=(int)$currentBotInstanceId;
                $stmt->bind_param('ii',$newAdminId,$rid);
                $ok=$stmt->execute();
                $stmt->close();
            }
            $mainConn->close();
            if($ok && is_array($childBotRow)) $childBotRow['admin_userid']=$newAdminId;
        }else{
            $ok=upsertSettingValue('MAIN_ADMIN_USERID',(string)$newAdminId);
        }
        if($ok){
            $admin=$newAdminId;
            $GLOBALS['admin']=$newAdminId;
            ensureBotAdminUserRow($newAdminId,true);
        }
    }catch(Throwable $e){
        error_log('setCurrentPrimaryAdminId: '.$e->getMessage());
        return false;
    }
    return (bool)$ok;
}

// The mother bot can override the installer/baseInfo administrator without editing PHP.
if(empty($isChildBot)){
    $storedPrimaryAdmin=trim((string)getSettingValue('MAIN_ADMIN_USERID',''));
    if($storedPrimaryAdmin!=='' && ctype_digit($storedPrimaryAdmin) && (int)$storedPrimaryAdmin>0){
        $admin=(int)$storedPrimaryAdmin;
        $GLOBALS['admin']=$admin;
    }
}
// percent discount for a specific user (0..100). Returns integer price >=0
function applyUserPercentDiscount($userId, $price){
    $price = (int)$price;
    $d = (int)getSettingValue("USER_DISCOUNT_" . (int)$userId, "0");
    if($d<=0) return $price;
    if($d>100) $d=100;
    $new = (int)round($price * (100-$d) / 100);
    if($new<0) $new=0;
    return $new;
}

// Returns user percent discount (0..100)
function getUserPercentDiscount($userId){
    $d = (int)getSettingValue("USER_DISCOUNT_" . (int)$userId, "0");
    if($d < 0) $d = 0;
    if($d > 100) $d = 100;
    return $d;
}

// Appends a discount line to a text if user has a percent discount
function appendUserDiscountLine($userId, $text){
    $d = getUserPercentDiscount((int)$userId);
    if($d <= 0) return (string)$text;
    return rtrim((string)$text) . "\n\n🎯 تخفیف شما: {$d}%";
}


function getUserAllowedServerIds($userId){
    $raw = trim((string)getSettingValue("USER_ALLOWED_SERVERS_" . (int)$userId, ''));
    if($raw === '' || $raw === '*' || strtolower($raw) === 'all') return [];
    $parts = preg_split('/[\s,،]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
    $ids = [];
    foreach($parts as $p){
        if(is_numeric($p) && (int)$p > 0) $ids[] = (int)$p;
    }
    $ids = array_values(array_unique($ids));
    sort($ids);
    return $ids;
}

function userCanAccessServer($userId, $serverId){
    $allowed = getUserAllowedServerIds((int)$userId);
    if(empty($allowed)) return true;
    return in_array((int)$serverId, $allowed, true);
}

function getAllowedServerTitlesText($userId){
    global $connection;
    $allowed = getUserAllowedServerIds((int)$userId);
    if(empty($allowed)) return 'همه سرورها';
    $titles = [];
    foreach($allowed as $sid){
        $stmt = $connection->prepare("SELECT `title`,`flag` FROM `server_info` WHERE `id`=? LIMIT 1");
        if($stmt){
            $stmt->bind_param('i', $sid);
            $stmt->execute();
            $res = $stmt->get_result();
            $stmt->close();
            if($res && $res->num_rows>0){
                $row = $res->fetch_assoc();
                $titles[] = trim(($row['flag'] ?? '') . ' ' . ($row['title'] ?? ('سرور ' . $sid))) . " (#{$sid})";
            }else{
                $titles[] = "سرور #{$sid}";
            }
        }
    }
    return implode(' ، ', $titles);
}

function resellerQuotaConnectByDbName($dbName){
    global $dbUserName, $dbPassword;
    $dbName = trim((string)$dbName);
    if($dbName === '') return null;
    $conn = @new mysqli('localhost', $dbUserName, $dbPassword, $dbName);
    if(!$conn || $conn->connect_error) return null;
    $conn->set_charset('utf8mb4');
    return $conn;
}

function getResellerBotRowById($rid){
    global $connection, $mainDbName, $dbUserName, $dbPassword, $dbName, $isChildBot, $currentBotInstanceId, $childBotRow;
    $rid = (int)$rid;
    if($rid < 1) return null;
    if(!empty($isChildBot) && (int)$currentBotInstanceId === $rid && is_array($childBotRow)){
        return $childBotRow;
    }
    $needRestore = false;
    $origDbName = null;
    $origConn = null;
    if(($dbName ?? '') !== ($mainDbName ?? '') && !empty($mainDbName)){
        $needRestore = true;
        $origDbName = $dbName;
        $origConn = $connection;
        $connection = new mysqli('localhost', $dbUserName, $dbPassword, $mainDbName);
        if($connection && !$connection->connect_error){
            $connection->set_charset('utf8mb4');
        }
    }
    $row = null;
    if($connection && !$connection->connect_error){
        $stmt = $connection->prepare("SELECT * FROM `reseller_bots` WHERE `id`=? LIMIT 1");
        if($stmt){
            $stmt->bind_param('i', $rid);
            $stmt->execute();
            $res = $stmt->get_result();
            $stmt->close();
            if($res && $res->num_rows > 0) $row = $res->fetch_assoc();
        }
    }
    if($needRestore){
        @mysqli_close($connection);
        $connection = $origConn;
        $dbName = $origDbName;
    }
    return $row;
}


function resellerBotOwnerQuotaAllowed($rid){
    $row = getResellerBotRowById((int)$rid);
    if(!$row) return false;
    return ((int)($row['quota_owner_allowed'] ?? 0) === 1);
}

function setResellerBotOwnerQuotaAllowed($rid, $allowed){
    global $connection, $mainDbName, $dbUserName, $dbPassword, $dbName;
    $rid = (int)$rid;
    $allowed = $allowed ? 1 : 0;
    if($rid < 1) return false;
    $needRestore = false;
    $origDbName = null;
    $origConn = null;
    if(($dbName ?? '') !== ($mainDbName ?? '') && !empty($mainDbName)){
        $needRestore = true;
        $origDbName = $dbName;
        $origConn = $connection;
        $connection = new mysqli('localhost', $dbUserName, $dbPassword, $mainDbName);
        if($connection && !$connection->connect_error) $connection->set_charset('utf8mb4');
    }
    $ok = false;
    if($connection && !$connection->connect_error){
        $stmt = $connection->prepare("UPDATE `reseller_bots` SET `quota_owner_allowed`=? WHERE `id`=? LIMIT 1");
        if($stmt){
            $stmt->bind_param('ii', $allowed, $rid);
            $ok = $stmt->execute();
            $stmt->close();
        }
    }
    if($needRestore){
        @mysqli_close($connection);
        $connection = $origConn;
        $dbName = $origDbName;
    }
    return $ok;
}

function deltaResellerBuiltVolumeOnConnection($conn){
    ensureQuotaChargeColumnOnConnection($conn);
    return deltaResellerRenewBuiltTotal($conn);
}
function getResellerBotBuiltVolumeTotal($rid){
    $row=getResellerBotRowById((int)$rid);
    if(!$row||empty($row['db_name']))return 0;
    $conn=resellerQuotaConnectByDbName($row['db_name']);
    if(!$conn)throw new RuntimeException('Reseller quota database unavailable');
    try{return deltaResellerBuiltVolumeOnConnection($conn);}
    finally{$conn->close();}
}

/**
 * Preserve spent reseller quota whenever an existing order is removed outside
 * the 24h/under-1GB verified refund path (expiry cron, bulk cleanup, etc).
 */
function deltaQuotaPreserveBeforeOrderRemoval($order){
    global $isChildBot,$currentBotInstanceId,$connection;
    if(empty($isChildBot) || !$currentBotInstanceId ||
        getResellerBotQuotaLimit((int)$currentBotInstanceId)===null)return true;
    if(!is_array($order) || (int)($order['id']??0)<=0)return false;
    if((int)($order['status']??1)!==1)return true; // Already outside active-order quota.
    $id=(int)$order['id'];$fid=(int)$order['fileid'];
    $schema="CREATE TABLE IF NOT EXISTS admin_service_quota_charges (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        op_key VARCHAR(100) NOT NULL UNIQUE,order_id INT NOT NULL,
        action_type VARCHAR(20) NOT NULL,gigabytes INT NOT NULL,
        created_at INT NOT NULL,INDEX(order_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    if(!$connection->query($schema))return false;
    $st=$connection->prepare("SELECT volume,quota_charge_volume FROM server_plans WHERE id=?");
    if(!$st)return false;
    $st->bind_param('i',$fid);$st->execute();$plan=$st->get_result()->fetch_assoc();$st->close();
    if(!$plan)return false;
    $volume=(float)($plan['volume']??0);
    $cost=(int)round($volume<=0?30:((float)($plan['quota_charge_volume']??0)>0?(float)$plan['quota_charge_volume']:$volume));
    $key='DELETE_'.$id;$kind='DELETE';$now=time();
    $stmt=$connection->prepare("INSERT IGNORE INTO admin_service_quota_charges (op_key,order_id,action_type,gigabytes,created_at) VALUES (?,?,?,?,?)");
    if(!$stmt)return false;
    $stmt->bind_param('sisii',$key,$id,$kind,$cost,$now);$ok=$stmt->execute();$stmt->close();
    return $ok;
}

function getResellerBotQuotaLimit($rid){
    $row = getResellerBotRowById((int)$rid);
    if(!$row) return null;
    if(!isset($row['volume_quota_limit']) || $row['volume_quota_limit'] === null || $row['volume_quota_limit'] === '') return null;
    $val = (int)$row['volume_quota_limit'];
    return $val < 0 ? 0 : $val;
}

function getResellerBotQuotaBase($rid){
    $row = getResellerBotRowById((int)$rid);
    if(!$row) return 0;
    $val = (int)($row['volume_quota_base'] ?? 0);
    return $val > 0 ? $val : 0;
}

function setResellerBotQuotaLimit($rid, $limit, $resetBase=false){
    global $connection, $mainDbName, $dbUserName, $dbPassword, $dbName;
    $rid = (int)$rid;
    $limitVal = ($limit === null ? null : max(0, (int)$limit));
    $base = $resetBase ? getResellerBotBuiltVolumeTotal($rid) : getResellerBotQuotaBase($rid);
    $needRestore = false;
    $origDbName = null;
    $origConn = null;
    if(($dbName ?? '') !== ($mainDbName ?? '') && !empty($mainDbName)){
        $needRestore = true;
        $origDbName = $dbName;
        $origConn = $connection;
        $connection = new mysqli('localhost', $dbUserName, $dbPassword, $mainDbName);
        if($connection && !$connection->connect_error) $connection->set_charset('utf8mb4');
    }
    if($connection && !$connection->connect_error){
        if($limitVal === null){
            $stmt = $connection->prepare("UPDATE `reseller_bots` SET `volume_quota_limit`=NULL, `volume_quota_base`=? WHERE `id`=?");
            if($stmt){ $stmt->bind_param('ii', $base, $rid); $stmt->execute(); $stmt->close(); }
        } else {
            $stmt = $connection->prepare("UPDATE `reseller_bots` SET `volume_quota_limit`=?, `volume_quota_base`=? WHERE `id`=?");
            if($stmt){ $stmt->bind_param('iii', $limitVal, $base, $rid); $stmt->execute(); $stmt->close(); }
        }
    }
    if($needRestore){
        @mysqli_close($connection);
        $connection = $origConn;
        $dbName = $origDbName;
    }
}

function resetResellerBotQuotaUsage($rid){
    setResellerBotQuotaLimit((int)$rid, getResellerBotQuotaLimit((int)$rid), true);
}

function getResellerBotQuotaUsed($rid){
    $total = getResellerBotBuiltVolumeTotal((int)$rid);
    $base = getResellerBotQuotaBase((int)$rid);
    $used = $total - $base;
    return $used > 0 ? (int)$used : 0;
}

function getResellerBotQuotaRemaining($rid){
    $limit = getResellerBotQuotaLimit((int)$rid);
    if($limit === null) return null;
    $remain = $limit - getResellerBotQuotaUsed((int)$rid);
    return $remain > 0 ? $remain : 0;
}

function getCurrentResellerBotQuotaSummary(){
    global $isChildBot, $currentBotInstanceId;
    if(empty($isChildBot) || empty($currentBotInstanceId)) return null;
    $rid = (int)$currentBotInstanceId;
    $limit = getResellerBotQuotaLimit($rid);
    $used = getResellerBotQuotaUsed($rid);
    $remain = getResellerBotQuotaRemaining($rid);
    return [
        'rid' => $rid,
        'limit' => $limit,
        'used' => $used,
        'remain' => $remain,
    ];
}

// Personal quota uses the durable account/journal, not mutable orders or plans.
function getUserBuyVolumeLimit($userId){
    $a=deltaQuotaRead($userId);
    return $a['limit_gb']===null?null:(int)$a['limit_gb'];
}
function resetUserQuotaUsage($userId){return deltaQuotaAdmin($userId,'reset');}
function clearUserQuotaSettings($userId){return deltaQuotaAdmin($userId,'normal');}
function getUserQuotaUsedVolume($userId){return (int)deltaQuotaRead($userId)['used_gb'];}
function getUserRemainingBuyVolume($userId){return deltaQuotaAvailable(deltaQuotaRead($userId));}

function userHasFreeVolumeQuota($userId, $requestedVolume, &$remainingQuota=null){
    $requestedVolume = (int)ceil((float)$requestedVolume);
    if($requestedVolume <= 0){$remainingQuota=getUserRemainingBuyVolume($userId);return false;}
    $limit = getUserBuyVolumeLimit((int)$userId);
    if($limit === null){
        $remainingQuota = null;
        return false;
    }
    $remainingQuota = getUserRemainingBuyVolume((int)$userId);
    return $remainingQuota !== null && $remainingQuota >= $requestedVolume;
}

function userCanBuyVolume($userId, $requestedVolume, &$errorMessage=null, $resellerRequestedVolume=null){
    global $isChildBot, $currentBotInstanceId;
    $requestedVolume = (int)ceil((float)$requestedVolume);
    if($requestedVolume < 0){
        $errorMessage = "مقدار حجم نامعتبر است.";
        return false;
    }
    if(!empty($isChildBot) && !empty($currentBotInstanceId)) {
        $botRequested = $resellerRequestedVolume === null ? $requestedVolume : (int)ceil((float)$resellerRequestedVolume);
        if($botRequested < 0) $botRequested = 0;
        $remain = getResellerBotQuotaRemaining((int)$currentBotInstanceId);
        if($remain !== null && $botRequested > $remain){
            $errorMessage = "سهمیه ساخت این ربات کافی نیست.

باقیمانده سهمیه ربات: " . $remain . " گیگ
سهمیه لازم برای این سفارش: " . $botRequested . " گیگ

برای ادامه باید مدیر ربات سهمیه را افزایش دهد یا ربات را به حالت نامحدود برگرداند.";
            return false;
        }
    }
    // The user-specific limit is treated as a free quota, not a hard stop.
    // After the quota ends, the user can still continue buying with normal payment methods.
    return true;
}

function userHasPreviousOrders($userId){
    global $connection;
    $stmt = $connection->prepare("SELECT `id` FROM `orders_list` WHERE `userid`=? LIMIT 1");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();
    return ($res && $res->num_rows > 0) || (function_exists('deltaMoveHistorySummary') && deltaMoveHistorySummary($userId)['count']>0);
}

function getLastBoughtPlanId($userId){
    global $connection;
    $stmt = $connection->prepare("SELECT `fileid` FROM `orders_list` WHERE `userid`=? AND `fileid` IS NOT NULL AND `fileid` > 0 ORDER BY `id` DESC LIMIT 1");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();
    if($res && $res->num_rows > 0){
        return (int)$res->fetch_assoc()['fileid'];
    }
    return function_exists('deltaMoveHistorySummary')?deltaMoveHistorySummary($userId)['last_plan']:0;
}

function getCopyPaymentButtons($amount, $bankAccount, $cancelCallback = 'mainMenu', $hashId = '', $displayId = 0, $exactRial = null){
    $rows = [];
    $copyRow = [];
    if((string)$amount !== '' && (int)$amount > 0){
        // مبلغ‌های ربات به تومان ذخیره/محاسبه می‌شوند؛ برای کپی مبلغ پرداخت، به ریال تبدیل می‌کنیم.
        $copyAmountRial = $exactRial===null ? (int)$amount * 10 : (int)$exactRial;
        $copyRow[] = ['text' => '📋 کپی مبلغ', 'copy_text' => ['text' => (string)$copyAmountRial]];
    }
    if(trim((string)$bankAccount) !== ''){
        $copyRow[] = ['text' => '💳 کپی شماره کارت', 'copy_text' => ['text' => trim((string)$bankAccount)]];
    }
    if(trim((string)$hashId) !== '' && (int)$displayId>0){
        // First row directly below the payment message: switch the displayed bank card.
        $rows[] = [['text'=>'🔄 تغییر شماره کارت',
            'callback_data'=>'deltaCardSwitch'.$hashId.'~'.(int)$displayId]];
    }
    // Second row: copy amount and bank card side by side.
    if(!empty($copyRow)) $rows[] = $copyRow;
    if(trim((string)$hashId) !== ''){
        // The tracking code is already embedded in the payment message text.
        $receiptRef = $hashId . ((int)$displayId>0 ? '~'.(int)$displayId : '');
        // Third row: both receipt choices side by side.
        $rows[] = [
            ['text' => '📷 عکس واریزی', 'callback_data' => 'payPhotoReceipt' . $receiptRef],
            ['text' => '📩 پیامک واریزی', 'callback_data' => 'payTextReceipt' . $receiptRef]
        ];
    }
    $rows[] = [['text' => '😪 منصرف شدم بیخیال', 'callback_data' => $cancelCallback]];
    return json_encode(['inline_keyboard' => $rows], 448);
}

function deltaPaymentOriginStepByHash($hashId){
    global $connection;
    $hashId = (string)$hashId;
    $type = '';
    if($stmt = $connection->prepare("SELECT `type` FROM `pays` WHERE `hash_id`=? LIMIT 1")){
        $stmt->bind_param('s', $hashId);
        $stmt->execute();
        $res = $stmt->get_result();
        if($res && $res->num_rows > 0){
            $row = $res->fetch_assoc();
            $type = (string)($row['type'] ?? '');
        }
        $stmt->close();
    }
    if($type === 'INCREASE_WALLET') return 'increaseWalletWithCartToCart' . $hashId;
    if($type === 'RENEW_ACCOUNT') return 'payRenewWithCartToCart' . $hashId;
    if(strpos($type, 'PG_RENEW_') === 0) return 'pgRenewPayCart' . $hashId;
    if($type === 'RENEW_SCONFIG' || $type === 'BUY_SUB') return 'payWithCartToCart' . $hashId;
    if(strpos($type, 'INCREASE_DAY_') === 0) return 'payIncreaseDayWithCartToCart' . $hashId;
    if(strpos($type, 'INCREASE_VOLUME_') === 0) return 'payIncreaseWithCartToCart' . $hashId;
    return 'payCustomWithCartToCart' . $hashId;
}

function deltaUserShortInfo($uid){
    global $connection;
    $uid = (int)$uid;
    $name = '-'; $username = '-'; $wallet = 0; $step = '-';
    $stmt = $connection->prepare("SELECT `name`,`username`,`wallet`,`step` FROM `users` WHERE `userid`=? LIMIT 1");
    if($stmt){
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $r = $stmt->get_result();
        if($r && $r->num_rows){
            $u = $r->fetch_assoc();
            $name = trim((string)($u['name'] ?? '-')) ?: '-';
            $username = trim((string)($u['username'] ?? '-')) ?: '-';
            $wallet = (int)($u['wallet'] ?? 0);
            $step = trim((string)($u['step'] ?? '-')) ?: '-';
        }
        $stmt->close();
    }
    return "👤 نام: " . htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "
" .
           "🆔 آیدی عددی: <code>{$uid}</code>
" .
           "🔖 یوزرنیم: " . ($username != '-' ? '@' . htmlspecialchars($username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '-') . "
" .
           "💰 کیف پول: " . number_format($wallet) . " تومان
" .
           "🚦 وضعیت: " . ($step === 'banned' ? 'بلاک شده' : 'فعال');
}

function getPaymentAdminKeyboard($hashId, $uid){
    global $buttonValues;
    $hashId = (string)$hashId;
    $uid = (int)$uid;
    return json_encode(['inline_keyboard' => [
        [
            ['text' => $buttonValues['approve'] ?? '✅ تایید', 'callback_data' => "approvePayment{$hashId}"],
            ['text' => $buttonValues['decline'] ?? '❌ رد', 'callback_data' => "decPayment{$hashId}"]
        ],
        [
            ['text' => '👤 مشخصات کاربر', 'callback_data' => "receiptUserInfo_{$uid}"],
            ['text' => '⛔️ بلاک کردن کاربر', 'callback_data' => "receiptBlockUser_{$uid}"]
        ]
    ]], 448);
}

function getReceiptAdminKeyboard($approveCallback, $declineCallback, $uid){
    global $buttonValues;
    $uid = (int)$uid;
    return json_encode(['inline_keyboard' => [
        [
            ['text' => $buttonValues['approve'] ?? '✅ تایید', 'callback_data' => $approveCallback],
            ['text' => $buttonValues['decline'] ?? '❌ رد', 'callback_data' => $declineCallback]
        ],
        [
            ['text' => '👤 مشخصات کاربر', 'callback_data' => "receiptUserInfo_{$uid}"],
            ['text' => '⛔️ بلاک کردن کاربر', 'callback_data' => "receiptBlockUser_{$uid}"]
        ]
    ]], 448);
}

function sendPhotoToAdmins($photo, $caption = null, $keyboard = null, $parse = "MarkDown", $receiptHash = null){
    $separateCardNote = '';
    if($receiptHash !== null && function_exists('deltaCardAppendAdminReceipt')){
        $updatedCaption=deltaCardAppendAdminReceipt($caption,(string)$receiptHash,$parse,true);
        // An oversized Telegram photo caption cannot contain the card note.
        // Send it separately to each admin, keeping the original report intact.
        if($updatedCaption===$caption && function_exists('deltaCardAdminReceiptNote')){
            $separateCardNote=deltaCardAdminReceiptNote((string)$receiptHash,'HTML');
        }
        $caption=$updatedCaption;
    }
    $firstRes = null;
    foreach(getAllAdminIds() as $aid){
        $res = sendPhoto($photo, $caption, $keyboard, $parse, $aid);
        if($firstRes === null) $firstRes = $res;
        if($receiptHash !== null && function_exists('deltaRememberReceiptAdminMessage')){
            deltaRememberReceiptAdminMessage($receiptHash, $aid, $res);
        }
        if($separateCardNote!=='' && is_object($res) && !empty($res->ok)){
            sendMessage("🔖 کارت مرتبط با رسید و کد پیگیری: ".htmlspecialchars((string)$receiptHash,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').$separateCardNote,null,'HTML',$aid);
        }
    }
    return $firstRes;
}

function editKeys($keys = null, $msgId = null, $ci = null){
    global $from_id,$message_id;
    $ci = $ci??$from_id;
    $msgId = $msgId??$message_id;
   
    bot('editMessageReplyMarkup',[
		'chat_id' => $ci,
		'message_id' => $msgId,
		'reply_markup' => $keys
    ]);
}
function editText($msgId, $txt, $key = null, $parse = null, $ci = null){
    global $from_id;
    $ci = $ci??$from_id;

    return bot('editMessageText', [
        'chat_id' => $ci,
        'message_id' => $msgId,
        'text' => $txt,
        'parse_mode' => $parse,
        'reply_markup' =>  $key
        ]);
}
function delMessage($msg = null, $chat_id = null){
    global $from_id, $message_id;
    $msg = $msg??$message_id;
    $chat_id = $chat_id??$from_id;
    
    return bot('deleteMessage',[
        'chat_id'=>$chat_id,
        'message_id'=>$msg
        ]);
}
function sendAction($action, $ci= null){
    global $from_id;
    $ci = $ci??$from_id;

    return bot('sendChatAction',[
        'chat_id'=>$ci,
        'action'=>$action
    ]);
}
function forwardmessage($tochatId, $fromchatId, $message_id){
    return bot('forwardMessage',[
        'chat_id'=>$tochatId,
        'from_chat_id'=>$fromchatId,
        'message_id'=>$message_id
    ]);
}
function sendPhoto($photo, $caption = null, $keyboard = null, $parse = "MarkDown", $ci =null){
    global $from_id;
    $ci = $ci??$from_id;

    // If $photo is a local generated QR path, upload it directly instead of
    // asking Telegram to fetch a temporary public URL. This fixes intermittent
    // missing QR deliveries when the file is deleted or not reachable fast enough.
    if(is_string($photo) && file_exists($photo)){
        $photo = new CURLFile(realpath($photo));
    }

    return bot('sendPhoto',[
        'chat_id'=>$ci,
        'caption'=>$caption,
        'reply_markup'=>$keyboard,
        'photo'=>$photo,
        'parse_mode'=>$parse
    ]);
}

function sendDocument($documentPath, $caption = null, $keyboard = null, $parse = "HTML", $ci = null){
    global $from_id;
    if($ci == null) $ci = $from_id;
    $doc = (is_string($documentPath) && file_exists($documentPath)) ? new CURLFile($documentPath) : $documentPath;
    $data = [
        'chat_id' => $ci,
        'document' => $doc,
        'parse_mode' => $parse,
    ];
    if($caption !== null) $data['caption'] = $caption;
    if($keyboard !== null) $data['reply_markup'] = is_string($keyboard) ? $keyboard : json_encode($keyboard);
    return bot('sendDocument', $data);
}


// Backup helpers (avoid sys_get_temp_dir/open_basedir issues)
function ensureBackupDir(){
    // SQL files contain confidential customer data. Do not place them under
    // the HTTP document root, including downloaded restore files.
    $base='/var/lib/deltabotvps/backups';
    $dbName=(string)($GLOBALS['dbName']??'');
    if($dbName==='')throw new RuntimeException('backup database unavailable');
    $dir=$base.'/'.hash('sha256',$dbName);
    if(!is_dir($base)||is_link($base)||!is_writable($base))throw new RuntimeException('private backup directory unavailable');
    if(!is_dir($dir)&&!@mkdir($dir,0700)&&!is_dir($dir))throw new RuntimeException('backup directory creation failed');
    if(is_link($dir)||!is_writable($dir))throw new RuntimeException('invalid backup directory');
    @chmod($dir,0700);
    return $dir;
}

function writeSqlBackupToFile($sql, $prefix = 'deltabotvps_backup'){
    $dir = ensureBackupDir();
    $path = $dir . '/' . $prefix . '_' . date('Ymd_His') . '.sql';
    $old=umask(0077);
    try{if(file_put_contents($path,$sql)===false)return null;}finally{umask($old);}
    @chmod($path,0600);
    $real = realpath($path);
    return $real ? $real : $path;
}

// Check if shell execution is available (not disabled by host)
function isShellExecAvailable(){
    if(!function_exists('shell_exec')) return false;
    $disabled = ini_get('disable_functions');
    if(!$disabled) return true;
    $disabled = array_map('trim', explode(',', $disabled));
    return !in_array('shell_exec', $disabled, true);
}

// Create DB backup file and return its path. Uses mysqldump when available (fast),
// otherwise falls back to a PHP streaming dump (safe for shared hosts).
function dbCreateSqlBackupFile($prefix = 'deltabotvps_backup'){
    // Create SQL dump of the current database (structure + data) into a file.
    // Robust on VPS: uses mysqldump when available, but verifies exit-code and output.
    global $connection;

    // Support both legacy and current baseInfo.php variable names
    $dbHost = $GLOBALS['dbHost'] ?? ($GLOBALS['dbhost'] ?? 'localhost');
    $dbName = $GLOBALS['dbName'] ?? ($GLOBALS['dbname'] ?? null);
    $dbUser = $GLOBALS['dbUserName'] ?? ($GLOBALS['dbuser'] ?? null);
    $dbPass = $GLOBALS['dbPassword'] ?? ($GLOBALS['dbpass'] ?? '');

    if(!$dbName || !$dbUser || !$connection){
        return null;
    }

    @set_time_limit(600);
    if(function_exists('ignore_user_abort')) @ignore_user_abort(true);

    // Mother database includes the entire app catalog, accounts, sessions,
    // devices, orders, financial tables and a portable encrypted panel key.
    $appBackup=false;
    try{
        $q=$connection->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,10)='delta_app_' LIMIT 1");
        $appBackup=$q&&$q->num_rows>0;
        if($q)$q->close();
        if($appBackup){
            require_once __DIR__.'/delta_app_core.php';
            require_once __DIR__.'/delta_app_real_checkout.php';
            daSchema($connection);
            daRealSchema($connection);
            daPrepareRecoveryKey($connection);
        }
    }catch(Throwable $e){
        error_log('Unified backup preparation failed: '.get_class($e));
        return null;
    }

    try{$dir=ensureBackupDir();}catch(Throwable $e){error_log('Private backup directory unavailable');return null;}
    $path = $dir . '/' . $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.sql';
    $oldUmask=umask(0077);
    try{

    // 1) Try mysqldump (fast & reliable) if possible
    if(isShellExecAvailable()){
        $which = @shell_exec('command -v mysqldump 2>/dev/null');
        $which = is_string($which) ? trim($which) : '';
        if($which !== '' && @is_executable($which)){
            // Avoid exposing password on process list
            $env = 'MYSQL_PWD=' . escapeshellarg((string)$dbPass);
            $hostArg = $dbHost ? ('--host=' . escapeshellarg((string)$dbHost)) : '';
            $cmd = $env .
                ' ' . escapeshellcmd($which) .
                ' --lock-all-tables --quick --no-tablespaces --hex-blob --default-character-set=utf8mb4 ' .
                $hostArg .
                ' --user=' . escapeshellarg((string)$dbUser) .
                ' ' . escapeshellarg((string)$dbName) .
                ' > ' . escapeshellarg($path) . ' 2>/dev/null';

            $out = [];
            $code = 0;
            @exec($cmd, $out, $code);

            // Validate: exit code + non-trivial size + not an error-only file
            $ok = ($code === 0 && @file_exists($path) && @filesize($path) > 1024);
            if($ok){
                // quick sanity check: mysqldump outputs comments/CREATE TABLE
                $head = @file_get_contents($path, false, null, 0, 2048);
                if($head === false) $ok = false;
                else{
                    $bad = (stripos($head, 'mysqldump:') !== false) ||
                           (stripos($head, 'Got error') !== false) ||
                           (stripos($head, 'Access denied') !== false);
                    $ok = !$bad;
                }
            }

            if($ok){
                if($appBackup){
                    // A successful dump alone is not enough: verify required app tables,
                    // the encrypted recovery key and the final completion marker.
                    require_once __DIR__.'/delta_backup_integrity.php';
                    if(!deltaUnifiedBackupCheck($path,$connection,true,true)||!deltaUnifiedBackupSign($path)||!deltaUnifiedBackupCheck($path,$connection,true)){@unlink($path);return null;}
                }
                $real = realpath($path);
                return $real ? $real : $path;
            }else{
                // mysqldump failed; remove garbage file and fall back
                @unlink($path);
            }
        }
    }

    // Never send a partial or non-consistent app dump as a complete backup.
    if($appBackup)return null;
    // 2) Fallback: stream dump via mysqli (memory-safe)
    $fh = @fopen($path, 'w');
    if(!$fh) return null;

    fwrite($fh, "-- DeltaBot DB Backup\n-- Created at: ".date('c')."\n\nSET FOREIGN_KEY_CHECKS=0;\n");

    $tables = [];
    // Prefer information_schema (more reliable)
    $q = $connection->query("SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema = DATABASE() AND TABLE_TYPE='BASE TABLE'");
    if($q){
        while($r = $q->fetch_row()){ $tables[] = $r[0]; }
        $q->close();
    }else{
        $tablesRes = $connection->query("SHOW TABLES");
        if($tablesRes){
            while($trow = $tablesRes->fetch_row()){ $tables[] = $trow[0]; }
            $tablesRes->close();
        }
    }

    if(empty($tables)){
        fclose($fh);
        @unlink($path);
        return null;
    }

    foreach($tables as $table){
        $tableEsc = str_replace('`','``',$table);

        $createRes = $connection->query("SHOW CREATE TABLE `{$tableEsc}`");
        if($createRes){
            $c = $createRes->fetch_assoc();
            $createSql = $c['Create Table'] ?? null;
            if($createSql){
                fwrite($fh, "\nDROP TABLE IF EXISTS `{$tableEsc}`;\n");
                fwrite($fh, $createSql . ";\n");
            }
            $createRes->close();
        }

        $dataRes = $connection->query("SELECT * FROM `{$tableEsc}`", MYSQLI_USE_RESULT);
        if($dataRes){
            while($row = $dataRes->fetch_assoc()){
                $cols = array_keys($row);
                $vals = [];
                foreach($row as $v){
                    if($v === null) $vals[] = 'NULL';
                    else $vals[] = "'" . $connection->real_escape_string($v) . "'";
                }
                fwrite($fh, "INSERT INTO `{$tableEsc}` (`" . implode('`,`',$cols) . "`) VALUES (" . implode(',',$vals) . ");\n");
            }
            $dataRes->close();
        }
    }

    fwrite($fh, "\nSET FOREIGN_KEY_CHECKS=1;\n");
    fclose($fh);

    if(@file_exists($path) && @filesize($path) > 1024){
        $real = realpath($path);
        return $real ? $real : $path;
    }
    @unlink($path);
    return null;
    }finally{umask($oldUmask);}
}

// Create SQL dump of the current database (structure + data)
function dbCreateSqlBackup(){
    global $connection;
    $sql = "-- DeltaBot DB Backup\n-- Created at: " . date('c') . "\n\nSET FOREIGN_KEY_CHECKS=0;\n";
    $tablesRes = $connection->query("SHOW TABLES");
    if(!$tablesRes) return null;
    while($trow = $tablesRes->fetch_row()){
        $table = $trow[0];
        $createRes = $connection->query("SHOW CREATE TABLE `{$table}`");
        if($createRes){
            $c = $createRes->fetch_assoc();
            $createSql = $c['Create Table'] ?? null;
            if($createSql){
                $sql .= "\nDROP TABLE IF EXISTS `{$table}`;\n";
                $sql .= $createSql . ";\n";
            }
        }
        $dataRes = $connection->query("SELECT * FROM `{$table}`");
        if($dataRes){
            while($row = $dataRes->fetch_assoc()){
                $cols = array_keys($row);
                $vals = [];
                foreach($row as $v){
                    if($v === null){
                        $vals[] = 'NULL';
                    }else{
                        $vals[] = "'" . $connection->real_escape_string($v) . "'";
                    }
                }
                $sql .= "INSERT INTO `{$table}` (`" . implode('`,`',$cols) . "`) VALUES (" . implode(',',$vals) . ");\n";
            }
        }
    }
    $sql .= "\nSET FOREIGN_KEY_CHECKS=1;\n";
    return $sql;
}

// Restore database from an SQL backup string
function dbRestoreFromSql($sql){
    global $connection;
    if(!is_string($sql) || strlen($sql) < 10) return false;
    // Split by ;\n but keep it simple; multi_query handles it.
    if(!$connection->multi_query($sql)){
        return false;
    }
    do {
        $connection->store_result();
    } while ($connection->more_results() && $connection->next_result());
    return true;
}
function getFileUrl($fileid){
    global $botToken;
    $filePath = bot('getFile',[
        'file_id'=>$fileid
    ])->result->file_path;
    return "https://api.telegram.org/file/bot" . $botToken . "/" . $filePath;
}
function alert($txt, $type = false, $callid = null){
    global $callbackId;
    $callid = $callid??$callbackId;
    return bot('answercallbackquery', [
        'callback_query_id' => $callid,
        'text' => $txt,
        'show_alert' => $type
    ]);
}

// Compatibility helper: some newer bot.php handlers call answerQuery(),
// while the base project only had alert(). Without this wrapper, clicking
// inline buttons such as admin user configs can fatal-error and show nothing.
if(!function_exists('answerQuery')){
    function answerQuery($txt = '', $type = false, $callid = null){
        return alert($txt, $type, $callid);
    }
}

$range = [
        '149.154.160.0/22',
        '149.154.164.0/22',
        '91.108.4.0/22',
        '91.108.56.0/22',
        '91.108.8.0/22',
        '95.161.64.0/20',
    ];
// Get real client IP behind reverse proxies (Cloudflare / Nginx / etc.)
function get_client_ip(){
    $candidates = [];
    if(isset($_SERVER['HTTP_CF_CONNECTING_IP'])) $candidates[] = $_SERVER['HTTP_CF_CONNECTING_IP'];
    if(isset($_SERVER['HTTP_X_REAL_IP'])) $candidates[] = $_SERVER['HTTP_X_REAL_IP'];
    if(isset($_SERVER['HTTP_X_FORWARDED_FOR'])){
        // may contain multiple IPs: client, proxy1, proxy2...
        $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        foreach($parts as $p){
            $candidates[] = trim($p);
        }
    }
    if(isset($_SERVER['REMOTE_ADDR'])) $candidates[] = $_SERVER['REMOTE_ADDR'];
    foreach($candidates as $ip){
        if(filter_var($ip, FILTER_VALIDATE_IP)){
            return $ip;
        }
    }
    return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
}


function check($return = false){
    if(deltaWebhookAuthorized($_SERVER,(string)($GLOBALS['botToken']??'')))return true;
    if($return == true)return false;
    http_response_code(403);
    exit('Forbidden');
}
function curl_get_file_contents($URL){
    $c = curl_init();
    curl_setopt($c, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($c, CURLOPT_URL, $URL);
    $contents = curl_exec($c);
    curl_close($c);

    if ($contents) return $contents;
    else return FALSE;
}

function ip_in_range($ip, $range){
    if (strpos($range, '/') == false) {
        $range .= '/32';
    }
    // $range is in IP/CIDR format eg 127.0.0.1/24
    list($range, $netmask) = explode('/', $range, 2);
    $range_decimal = ip2long($range);
    $ip_decimal = ip2long($ip);
    $wildcard_decimal = pow(2, (32 - $netmask)) - 1;
    $netmask_decimal = ~$wildcard_decimal;
    return (($ip_decimal & $netmask_decimal) == ($range_decimal & $netmask_decimal));
}

// Authenticate bot requests before processing untrusted update data.
if(PHP_SAPI!=='cli'&&basename((string)($_SERVER['SCRIPT_FILENAME']??''))==='bot.php'){
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);exit;}
    if(isset($_GET['bid'])&&empty($isChildBot)){http_response_code(403);exit;}
    check();
}
$time = time();
$rawUpdate = file_get_contents("php://input");
$update = json_decode($rawUpdate);
if(isset($update->message)){
    $from_id = $update->message->from->id;
    $text = $update->message->text;
    $first_name = htmlspecialchars($update->message->from->first_name);
    $caption = $update->message->caption;
    $chat_id = $update->message->chat->id;
    $last_name = htmlspecialchars($update->message->from->last_name);
    $username = $update->message->from->username?? " ندارد ";
    $message_id = $update->message->message_id;
    $forward_from_name = $update->message->reply_to_message->forward_sender_name;
    $forward_from_id = $update->message->reply_to_message->forward_from->id;
    $reply_text = $update->message->reply_to_message->text;
}
if(isset($update->callback_query)){
    $callbackId = $update->callback_query->id;
    $data = $update->callback_query->data;
    $text = $update->callback_query->message->text;
    $message_id = $update->callback_query->message->message_id;
    $chat_id = $update->callback_query->message->chat->id;
    $chat_type = $update->callback_query->message->chat->type;
    $username = htmlspecialchars($update->callback_query->from->username)?? " ندارد ";
    $from_id = $update->callback_query->from->id;
    $first_name = htmlspecialchars($update->callback_query->from->first_name);
    $markup = json_decode(json_encode($update->callback_query->message->reply_markup->inline_keyboard),true);
}
if($from_id < 0) exit();
$stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=?");
$stmt->bind_param("i", $from_id);
$stmt->execute();
$uinfo = $stmt->get_result();
$userInfo = $uinfo->fetch_assoc();
$stmt->close();
 
$stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'PAYMENT_KEYS'");
$stmt->execute();
$paymentKeys = $stmt->get_result()->fetch_assoc()['value'];
if(!is_null($paymentKeys)) $paymentKeys = json_decode($paymentKeys,true);
else $paymentKeys = array();
$stmt->close();

$stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'BOT_STATES'");
$stmt->execute();
$botState = $stmt->get_result()->fetch_assoc()['value'];
if(!is_null($botState)) $botState = json_decode($botState,true);
else $botState = array();
$stmt->close();

$botState = array_merge([
    'groupBuyState' => 'off',
    'rebuyLastServiceState' => 'off',
    'adminApprovalState' => 'off',
    'forceJoinState' => 'on',
    'pgExpiryAlertsState' => 'on',
    // Master switch for showing the service-status / availability buttons on the main menu.
    'serviceStatusButtonState' => 'on',
    'phoneRegistrationState' => 'off',
    // This toggle controls visibility only, not the /buy command.
    'deltaAppMenuState' => 'on',
], is_array($botState) ? $botState : []);

// Apply custom button labels / texts (admin editable).
// Premium custom emoji are stored separately because Telegram buttons need
// icon_custom_emoji_id; saving the visible text alone loses the premium emoji.
$buttonIconValues = [];
$mainTextEntityValues = [];
$sharedCardTextOverride = null;
$stmt = $connection->prepare("SELECT `type`,`value` FROM `setting` WHERE `type` LIKE 'BUTTON_LABEL_%' OR `type` LIKE 'BUTTON_ICON_%' OR `type` LIKE 'MAINVALUE_%' OR `type` LIKE 'MAINTEXT_ENTITIES_%'");
$stmt->execute();
$customList = $stmt->get_result();
$stmt->close();
if($customList->num_rows > 0){
    while($row = $customList->fetch_assoc()){
        $t = $row['type'];
        $v = $row['value'];
        if(strpos($t,'BUTTON_LABEL_') === 0){
            $k = str_replace('BUTTON_LABEL_','',$t);
            if(isset($buttonValues[$k])) $buttonValues[$k] = $v;
        }elseif(strpos($t,'BUTTON_ICON_') === 0){
            $k = str_replace('BUTTON_ICON_','',$t);
            if(trim((string)$v) !== '') $buttonIconValues[$k] = trim((string)$v);
        }elseif(strpos($t,'MAINVALUE_') === 0){
            $k = str_replace('MAINVALUE_','',$t);
            if($k === 'card_to_card_text'){
                $sharedCardTextOverride = $v;
            }elseif(isset($mainValues[$k])){
                $mainValues[$k] = $v;
            }
        }elseif(strpos($t,'MAINTEXT_ENTITIES_') === 0){
            $k = str_replace('MAINTEXT_ENTITIES_','',$t);
            $decoded = json_decode((string)$v, true);
            if(is_array($decoded)) $mainTextEntityValues[$k] = $decoded;
        }
    }
}
if($sharedCardTextOverride !== null){
    $mainValues['increase_wallet_cart_to_cart'] = $sharedCardTextOverride;
    $mainValues['buy_account_cart_to_cart'] = $sharedCardTextOverride;
    $mainValues['renew_ccount_cart_to_cart'] = $sharedCardTextOverride;
}
$GLOBALS['buttonIconValues'] = $buttonIconValues;
$GLOBALS['mainTextEntityValues'] = $mainTextEntityValues;

$channelLock = $botState['lockChannel'] ?? '';
$joniedState = null;
if((($botState['forceJoinState'] ?? 'on') == 'on') && !empty($channelLock)) {
    $joniedState = bot('getChatMember', ['chat_id' => $channelLock,'user_id' => $from_id])->result->status ?? null;
}

if ($update->message->document->file_id) {
    $filetype = 'document';
    $fileid = $update->message->document->file_id;
} elseif ($update->message->audio->file_id) {
    $filetype = 'music';
    $fileid = $update->message->audio->file_id;
} elseif ($update->message->photo[0]->file_id) {
    $filetype = 'photo';
    $fileid = $update->message->photo->file_id;
    if (isset($update->message->photo[2]->file_id)) {
        $fileid = $update->message->photo[2]->file_id;
    } elseif ($fileid = $update->message->photo[1]->file_id) {
        $fileid = $update->message->photo[1]->file_id;
    } else {
        $fileid = $update->message->photo[1]->file_id;
    }
} elseif ($update->message->voice->file_id) {
    $filetype = 'voice';
    $voiceid = $update->message->voice->file_id;
} elseif ($update->message->video->file_id) {
    $filetype = 'video';
    $fileid = $update->message->video->file_id;
}

$cancelKey=json_encode(['keyboard'=>[
    [['text'=>$buttonValues['cancel']]]
],'resize_keyboard'=>true]);
$removeKeyboard = json_encode(['remove_keyboard'=>true]);



function forwardUpdateToVpsbot($raw){
    // Forwards current Telegram update JSON to the local VPSBot bridge server.
    // Returns an associative array:
    //   ['ok'=>bool,'http_code'=>int,'resp'=>string,'error'=>string]
    $url = "http://127.0.0.1:9010/update";

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $raw);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ["Content-Type: application/json"]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    // More tolerant timeouts (first VPSBot call may be slower)
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);
    curl_setopt($ch, CURLOPT_NOSIGNAL, 1);

    $resp = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if($resp === false){
        $err = curl_error($ch);
        curl_close($ch);
        return [
            'ok' => false,
            'http_code' => 0,
            'resp' => '',
            'error' => 'curl_error: ' . $err,
        ];
    }

    curl_close($ch);

    // If bridge returned non-2xx, treat as failure.
    if($http < 200 || $http >= 300){
        return [
            'ok' => false,
            'http_code' => $http,
            'resp' => (string)$resp,
            'error' => 'http_error: ' . $http,
        ];
    }

    // Some bridge implementations may return empty body on success; that's OK.
    return [
        'ok' => true,
        'http_code' => $http,
        'resp' => (string)$resp,
        'error' => '',
    ];
}



// Extract the first Telegram Premium custom emoji from an admin message.
// Premium custom emoji support for admin-editable message texts.
if(!function_exists('deltaUtf16Bytes')){
    function deltaUtf16Bytes($text){
        $text=(string)$text;
        if(function_exists('mb_convert_encoding')) return mb_convert_encoding($text,'UTF-16LE','UTF-8');
        if(function_exists('iconv')) return iconv('UTF-8','UTF-16LE//IGNORE',$text);
        return '';
    }
}
if(!function_exists('deltaUtf16Slice')){
    function deltaUtf16Slice($text,$offset,$length){
        $bytes=deltaUtf16Bytes($text);
        if(!is_string($bytes) || $bytes==='') return '';
        $part=substr($bytes,max(0,(int)$offset)*2,max(0,(int)$length)*2);
        if(function_exists('mb_convert_encoding')) return mb_convert_encoding($part,'UTF-8','UTF-16LE');
        if(function_exists('iconv')) return iconv('UTF-16LE','UTF-8//IGNORE',$part);
        return '';
    }
}
if(!function_exists('deltaExtractPremiumTextEntities')){
    function deltaExtractPremiumTextEntities($entities){
        $out=[];
        if(empty($entities) || !is_iterable($entities)) return $out;
        foreach($entities as $entity){
            $type=is_object($entity)?($entity->type??''):($entity['type']??'');
            $id=is_object($entity)?($entity->custom_emoji_id??''):($entity['custom_emoji_id']??'');
            if($type!=='custom_emoji' || trim((string)$id)==='') continue;
            $out[]=[
                'type'=>'custom_emoji',
                'offset'=>(int)(is_object($entity)?($entity->offset??0):($entity['offset']??0)),
                'length'=>(int)(is_object($entity)?($entity->length??0):($entity['length']??0)),
                'custom_emoji_id'=>trim((string)$id),
            ];
        }
        usort($out,function($a,$b){ return ($a['offset']??0)<=>($b['offset']??0); });
        return $out;
    }
}
if(!function_exists('deltaEditableTextTemplates')){
    function deltaEditableTextTemplates(){
        global $mainValues;
        return [
            'start_message'=>(string)($mainValues['start_message']??''),
            'bot_is_updating'=>(string)($mainValues['bot_is_updating']??''),
            'card_to_card_text'=>(string)($mainValues['buy_account_cart_to_cart']??''),
            'payment_photo_prompt'=>(string)getSettingValue('MAINVALUE_payment_photo_prompt',''),
            'payment_sms_prompt'=>(string)getSettingValue('MAINVALUE_payment_sms_prompt',''),
            'buy_sub_select_location'=>(string)($mainValues['buy_sub_select_location']??''),
            'buy_sub_select_category'=>(string)($mainValues['buy_sub_select_category']??''),
            'buy_sub_select_plan'=>(string)($mainValues['buy_sub_select_plan']??''),
            'increase_wallet_prompt'=>(string)($mainValues['increase_wallet_prompt']??''),
        ];
    }
}
if(!function_exists('deltaTemplateMatchesRenderedText')){
    function deltaTemplateMatchesRenderedText($template,$rendered){
        $template=(string)$template;
        $rendered=(string)$rendered;
        if($template==='' || $rendered==='') return false;
        if($template===$rendered || strncmp($rendered,$template,strlen($template))===0) return true;
        $quoted=preg_quote($template,'~');
        foreach(['ACCOUNT-NUMBER','HOLDER-NAME','TRACKING-CODE','PRICE','USERNAME','NAME','USER-ID'] as $ph){
            $quoted=str_replace(preg_quote($ph,'~'),'.*?',$quoted);
        }
        return @preg_match('~^'.$quoted.'$~us',$rendered)===1;
    }
}
if(!function_exists('deltaParseSimpleHtmlEntities')){
    function deltaParseSimpleHtmlEntities($html){
        $parts=preg_split('/(<[^>]+>)/u',(string)$html,-1,PREG_SPLIT_DELIM_CAPTURE|PREG_SPLIT_NO_EMPTY);
        if(!is_array($parts)) return ['text'=>(string)$html,'entities'=>[]];
        $text='';
        $entities=[];
        $stack=[];
        $typeMap=[
            'b'=>'bold','strong'=>'bold','i'=>'italic','em'=>'italic',
            'u'=>'underline','ins'=>'underline','s'=>'strikethrough',
            'strike'=>'strikethrough','del'=>'strikethrough',
            'code'=>'code','pre'=>'pre','a'=>'text_link'
        ];
        foreach($parts as $part){
            if(isset($part[0]) && $part[0]==='<'){
                if(preg_match('/^<br\s*\/?\s*>$/iu',$part)){
                    $text.="\n";
                    continue;
                }
                if(preg_match('/^<\/(\w+)\s*>$/u',$part,$m)){
                    $tag=strtolower($m[1]);
                    for($i=count($stack)-1;$i>=0;$i--){
                        if($stack[$i]['tag']!==$tag) continue;
                        $open=$stack[$i];
                        array_splice($stack,$i,1);
                        $end=(int)(strlen(deltaUtf16Bytes($text))/2);
                        $length=$end-$open['offset'];
                        if($length>0){
                            $e=['type'=>$open['type'],'offset'=>$open['offset'],'length'=>$length];
                            if(isset($open['url'])) $e['url']=$open['url'];
                            $entities[]=$e;
                        }
                        break;
                    }
                    continue;
                }
                if(preg_match('/^<(\w+)([^>]*)>$/u',$part,$m)){
                    $tag=strtolower($m[1]);
                    if(!isset($typeMap[$tag])) continue;
                    $open=[
                        'tag'=>$tag,
                        'type'=>$typeMap[$tag],
                        'offset'=>(int)(strlen(deltaUtf16Bytes($text))/2),
                    ];
                    if($tag==='a' && preg_match('/href\s*=\s*(["\'])(.*?)\1/iu',$m[2],$hm)){
                        $open['url']=html_entity_decode($hm[2],ENT_QUOTES|ENT_HTML5,'UTF-8');
                    }
                    $stack[]=$open;
                    continue;
                }
                continue;
            }
            $text.=html_entity_decode($part,ENT_QUOTES|ENT_HTML5,'UTF-8');
        }
        return ['text'=>$text,'entities'=>$entities];
    }
}
if(!function_exists('deltaBuildRenderedCustomEmojiEntities')){
    function deltaBuildRenderedCustomEmojiEntities($template,$renderedPlain,$saved){
        $out=[];
        $renderedBytes=deltaUtf16Bytes($renderedPlain);
        $cursor=0;
        $used=[];
        if(!is_string($renderedBytes)) return $out;
        foreach((array)$saved as $entity){
            if(($entity['type']??'')!=='custom_emoji' || empty($entity['custom_emoji_id'])) continue;
            $glyph=deltaUtf16Slice($template,(int)($entity['offset']??0),(int)($entity['length']??0));
            if($glyph==='') continue;
            $glyphBytes=deltaUtf16Bytes($glyph);
            if(!is_string($glyphBytes) || $glyphBytes==='') continue;
            $pos=strpos($renderedBytes,$glyphBytes,$cursor);
            if($pos===false) $pos=strpos($renderedBytes,$glyphBytes);
            if($pos===false) continue;
            while(isset($used[$pos])){
                $next=strpos($renderedBytes,$glyphBytes,$pos+2);
                if($next===false){
                    $pos=false;
                    break;
                }
                $pos=$next;
            }
            if($pos===false) continue;
            $used[$pos]=true;
            $cursor=$pos+strlen($glyphBytes);
            $out[]=[
                'type'=>'custom_emoji',
                'offset'=>(int)($pos/2),
                'length'=>(int)(strlen($glyphBytes)/2),
                'custom_emoji_id'=>(string)$entity['custom_emoji_id'],
            ];
        }
        return $out;
    }
}
if(!function_exists('deltaPrepareEditableTextPayload')){
    function deltaPrepareEditableTextPayload($text,$parseMode=null){
        $savedAll=$GLOBALS['mainTextEntityValues']??[];
        if(!is_array($savedAll) || empty($savedAll)){
            return ['text'=>(string)$text,'entities'=>[],'parse_mode'=>$parseMode];
        }
        $templates=deltaEditableTextTemplates();
        $matchedKey=null;
        $template='';
        foreach($templates as $key=>$candidate){
            if(empty($savedAll[$key]) || !deltaTemplateMatchesRenderedText($candidate,$text)) continue;
            $matchedKey=$key;
            $template=$candidate;
            break;
        }
        if($matchedKey===null){
            return ['text'=>(string)$text,'entities'=>[],'parse_mode'=>$parseMode];
        }
        $plain=(string)$text;
        $format=[];
        if(strcasecmp((string)$parseMode,'HTML')===0){
            $parsed=deltaParseSimpleHtmlEntities($plain);
            $plain=$parsed['text'];
            $format=$parsed['entities'];
        }
        $custom=deltaBuildRenderedCustomEmojiEntities($template,$plain,$savedAll[$matchedKey]);
        if(empty($custom)){
            return ['text'=>(string)$text,'entities'=>[],'parse_mode'=>$parseMode];
        }
        $entities=array_merge($format,$custom);
        usort($entities,function($a,$b){ return ($a['offset']??0)<=>($b['offset']??0); });
        return ['text'=>$plain,'entities'=>$entities,'parse_mode'=>null];
    }
}

// Telegram entity offsets are UTF-16 code units, not UTF-8 byte offsets.
if(!function_exists('deltaExtractPremiumButtonEmoji')){
    function deltaExtractPremiumButtonEmoji($text, $entities){
        $text = (string)$text;
        $result = ['text'=>$text, 'custom_emoji_id'=>''];
        if(empty($entities) || !is_iterable($entities)) return $result;
        foreach($entities as $entity){
            $type = is_object($entity) ? ($entity->type ?? '') : ($entity['type'] ?? '');
            $id = is_object($entity) ? ($entity->custom_emoji_id ?? '') : ($entity['custom_emoji_id'] ?? '');
            if($type !== 'custom_emoji' || trim((string)$id) === '') continue;
            $offset = (int)(is_object($entity) ? ($entity->offset ?? 0) : ($entity['offset'] ?? 0));
            $length = (int)(is_object($entity) ? ($entity->length ?? 0) : ($entity['length'] ?? 0));
            $clean = $text;
            if($length > 0){
                $utf16 = null;
                if(function_exists('mb_convert_encoding')){
                    $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
                }elseif(function_exists('iconv')){
                    $utf16 = iconv('UTF-8', 'UTF-16LE//IGNORE', $text);
                }
                if(is_string($utf16)){
                    $before = substr($utf16, 0, max(0,$offset) * 2);
                    $after = substr($utf16, max(0,$offset + $length) * 2);
                    if(function_exists('mb_convert_encoding')){
                        $converted = mb_convert_encoding($before . $after, 'UTF-8', 'UTF-16LE');
                    }else{
                        $converted = iconv('UTF-16LE', 'UTF-8//IGNORE', $before . $after);
                    }
                    if(is_string($converted)) $clean = $converted;
                }
            }
            // Normalize spaces left behind after removing the custom emoji glyph.
            $clean = trim((string)preg_replace('/[\\x{00A0}\\x{2000}-\\x{200F}\\x{202F}\\x{205F}\\x{3000}]+/u', ' ', $clean));
            $clean = trim((string)preg_replace('/[ \\t]{2,}/u', ' ', $clean));
            return ['text'=>$clean, 'custom_emoji_id'=>trim((string)$id)];
        }
        return $result;
    }
}

if(!function_exists('deltaPremiumIconForButton')){
    function deltaPremiumIconForButton($btn){
        global $buttonValues;
        $icons = $GLOBALS['buttonIconValues'] ?? [];
        if(!is_array($btn) || !is_array($icons) || empty($icons)) return '';
        if(!empty($btn['icon_custom_emoji_id'])) return (string)$btn['icon_custom_emoji_id'];
        $text = trim((string)($btn['text'] ?? ''));
        if($text === '') return '';
        foreach($icons as $key=>$iconId){
            if(trim((string)$iconId) === '') continue;
            if(isset($buttonValues[$key]) && trim((string)$buttonValues[$key]) === $text){
                return trim((string)$iconId);
            }
        }
        return '';
    }
}

if(!function_exists('deltaMarkupHasPremiumIcons')){
    function deltaMarkupHasPremiumIcons($markup){
        if(empty($markup)) return false;
        $data = is_string($markup) ? json_decode($markup,true) : $markup;
        if(!is_array($data)) return false;
        foreach(['inline_keyboard','keyboard'] as $kind){
            foreach(($data[$kind] ?? []) as $row){
                foreach((array)$row as $btn){
                    if(is_array($btn) && !empty($btn['icon_custom_emoji_id'])) return true;
                }
            }
        }
        return false;
    }
}

if(!function_exists('deltaRemovePremiumIconsFromMarkup')){
    function deltaRemovePremiumIconsFromMarkup($markup){
        if(empty($markup)) return $markup;
        $data = is_string($markup) ? json_decode($markup,true) : $markup;
        if(!is_array($data)) return $markup;
        foreach(['inline_keyboard','keyboard'] as $kind){
            if(empty($data[$kind]) || !is_array($data[$kind])) continue;
            foreach($data[$kind] as &$row){
                if(!is_array($row)) continue;
                foreach($row as &$btn){
                    if(is_array($btn)) unset($btn['icon_custom_emoji_id']);
                }
                unset($btn);
            }
            unset($row);
        }
        return json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }
}

if(!function_exists('deltaInlineButtonStyle')){
    function deltaInlineButtonStyle($btn, $indexInKeyboard = 0){
        $text = isset($btn['text']) ? (string)$btn['text'] : '';
        $cb = isset($btn['callback_data']) ? (string)$btn['callback_data'] : '';

        // Always red in all steps
        if(mb_strpos($text, 'بازگشت به منوی اصلی') !== false || mb_strpos($text, 'بازگشت') !== false || mb_strpos($text, 'لغو') !== false || mb_strpos($text, 'حذف') !== false || mb_strpos($text, 'رد') !== false || $cb === 'mainMenu'){
            return 'danger';
        }

        // Main menu exact requested colors
        if(in_array($cb,['deltaConfigShop','dar_home'],true))return 'success';
        if($cb === 'buySubscription' || mb_strpos($text, 'خرید کانفیگ') !== false || mb_strpos($text, 'خرید اشتراک') !== false){
            return 'success';
        }
        if($cb === 'mySubscriptions' || mb_strpos($text, 'سرویس‌های من') !== false || mb_strpos($text, 'سرویس های من') !== false){
            return 'primary';
        }
        if($cb === 'increaseMyWallet' || mb_strpos($text, 'افزایش موجودی') !== false){
            return 'primary';
        }
        if($cb === 'myInfo' || mb_strpos($text, 'اطلاعات حساب') !== false){
            return 'success';
        }
        if($cb === 'requestAgency' || mb_strpos($text, 'ربات نمایندگی') !== false || mb_strpos($text, 'نمایندگی') !== false){
            return 'success';
        }
        if($cb === 'availableServers' || mb_strpos($text, 'وضعیت سرویس') !== false || mb_strpos($text, 'وضعیت سرویس') !== false){
            return 'primary';
        }
        if($cb === 'myResellerBots' || mb_strpos($text, 'ربات های من') !== false || mb_strpos($text, 'ربات‌های من') !== false){
            return 'success';
        }

        // Buy flow requested colors
        if($cb === 'buySubscriptionSingle' || mb_strpos($text, 'خرید تکی') !== false){
            return 'success';
        }
        if(preg_match('/^selectServer\d+_/', $cb)){
            return 'primary'; // stage 1 server/panel names
        }
        if(preg_match('/^selectCategory\d+_/', $cb)){
            return 'success'; // stage 2 categories
        }
        if(preg_match('/^selectPlan\d+_/', $cb)){
            return (($indexInKeyboard % 2) == 0) ? 'success' : 'primary'; // plan names one by one
        }
        if(preg_match('/^selectCustomPlan/', $cb) || mb_strpos($text, 'تغییر پلن') !== false){
            return 'success';
        }
        if(preg_match('/^haveDiscount/', $cb) || mb_strpos($text, 'کد تخفیف') !== false || mb_strpos($text, 'تخفیف') !== false){
            return 'primary';
        }

        // Invoice/payment requested colors
        if(preg_match('/Wallet/', $cb) || mb_strpos($text, 'پرداخت از موجودی') !== false || mb_strpos($text, 'کیف پول') !== false || mb_strpos($text, 'موجودی') !== false){
            return 'success';
        }
        if(preg_match('/CartToCart/', $cb) || mb_strpos($text, 'کارت به کارت') !== false){
            return 'primary';
        }
        if(mb_strpos($text, 'دریافت از سهمیه') !== false || mb_strpos($text, 'سهمیه خرید') !== false){
            return 'primary';
        }

        // Delivery and helper buttons
        if(isset($btn['copy_text']) || mb_strpos($text, 'کپی لینک اشتراک') !== false || mb_strpos($text, 'کپی سابسکریپشن') !== false){
            return 'success';
        }
        if(mb_strpos($text, 'آموزش') !== false || mb_strpos($text, 'برنامه') !== false || mb_strpos($text, 'برنامه‌های مورد نیاز') !== false || mb_strpos($text, 'برنامه های مورد نیاز') !== false){
            return 'primary';
        }

        return null;
    }
}

if(!function_exists('deltaApplyInlineButtonStyles')){
    function deltaApplyInlineButtonStyles(&$rows){
        if(!is_array($rows)) return;
        $flatIndex = 0;
        foreach($rows as &$row){
            if(!is_array($row)) continue;
            foreach($row as &$btn){
                if(!is_array($btn)) continue;
                $style = deltaInlineButtonStyle($btn, $flatIndex);
                if($style !== null){
                    $btn['style'] = $style;
                }
                $premiumIconId = deltaPremiumIconForButton($btn);
                if($premiumIconId !== ''){
                    $btn['icon_custom_emoji_id'] = $premiumIconId;
                }
                $flatIndex++;
            }
            unset($btn);
        }
        unset($row);
    }
}

if(!function_exists('deltaStyleReplyMarkup')){
    function deltaStyleReplyMarkup($markup){
        if(empty($markup)) return $markup;
        $wasString = is_string($markup);
        if($wasString){
            $decoded = json_decode($markup, true);
            if(!is_array($decoded)) return $markup;
        }elseif(is_array($markup)){
            $decoded = $markup;
        }else{
            return $markup;
        }

        if(isset($decoded['inline_keyboard']) && is_array($decoded['inline_keyboard'])){
            deltaApplyInlineButtonStyles($decoded['inline_keyboard']);
        }
        // Bot API 9.4 also supports icon_custom_emoji_id on regular KeyboardButton.
        if(isset($decoded['keyboard']) && is_array($decoded['keyboard'])){
            foreach($decoded['keyboard'] as &$row){
                if(!is_array($row)) continue;
                foreach($row as &$btn){
                    if(!is_array($btn)) continue;
                    $premiumIconId = deltaPremiumIconForButton($btn);
                    if($premiumIconId !== '') $btn['icon_custom_emoji_id'] = $premiumIconId;
                }
                unset($btn);
            }
            unset($row);
        }

        return json_encode($decoded, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }
}

function getMainKeys(){
    global $connection, $userInfo, $from_id, $admin, $botState, $buttonValues;

    // Layout settings (admin configurable)
    $cols = (int)getSettingValue("MAIN_MENU_COLUMNS","2");
    if($cols < 1) $cols = 1;
    if($cols > 3) $cols = 3;

    // If enabled, swap the order of some 2-button rows (RTL-friendly)
    $swapBuy = getSettingValue("MAIN_MENU_SWAP_BUY","0") === "1";
    $swapServices = getSettingValue("MAIN_MENU_SWAP_SERVICES","0") === "1";

    $mainKeys = array();
    $temp = array();
    $todayOfferRow = null;
    $todayNotifyRow = null;

    // Reconcile a purchase completed earlier in this same request before the
    // post-purchase main menu is rendered.
    specialOfferSyncCompletedSales();

    // Show upcoming campaigns too, but keep every detail secret until launch.
    $todayOffer = getVisibleSpecialOffer();
    if($todayOffer){
        // This row is added only after all sorting/reflow logic has finished.
        $offerButtonText=((int)$todayOffer['starts_at']>time())
            ? ('⏱ '.specialOfferClockText($todayOffer['starts_at']).' تا پیشنهاد امروز 🔥')
            : '🔥 پیشنهاد امروز فعال شد! 🔥';
        $todayOfferRow = [[
            'text'=>$offerButtonText,
            'callback_data'=>'specialOfferToday'
        ]];
        if((int)$todayOffer['starts_at']>time()){
            specialOfferScheduleStartWakeup($todayOffer);
            $subscribed=specialOfferNotificationSubscribed((int)$todayOffer['id'],(int)$from_id);
            $todayNotifyRow=[[
                'text'=>$subscribed ? '✅ موقع شروع بهت خبر می‌دم' : '🔔 موقع شروع خبرم کن',
                'callback_data'=>($subscribed ? 'specialOfferUnnotify' : 'specialOfferNotify').(int)$todayOffer['id']
            ]];
        }
    }

    if($botState['agencyState'] == "on" && $userInfo['is_agent'] == 1){
        $mainKeys = array_merge($mainKeys, [
            [['text'=>$buttonValues['agency_setting'],'callback_data'=>"agencySettings"]],
            [['text'=>$buttonValues['agent_one_buy'],'callback_data'=>"agentOneBuy"],['text'=>$buttonValues['agent_much_buy'],'callback_data'=>"agentMuchBuy"]],
            [['text'=>$buttonValues['my_subscriptions'],'callback_data'=>"agentConfigsList"]],
            ]);
    }else{
        $mainKeys = array_merge($mainKeys,[
            (($botState['agencyState'] == "on" && $userInfo['is_agent'] == 0)?[
                ['text'=>$buttonValues['request_agency'],'callback_data'=>"requestAgency"]
                ]:
                []),
            (($botState['sellState'] == "on" || $from_id == $admin || $userInfo['isAdmin'] == true)?
                [['text'=>$buttonValues['my_subscriptions'],'callback_data'=>'mySubscriptions'],['text'=>$buttonValues['buy_subscriptions'],'callback_data'=>"buySubscription"]]
                :
                [['text'=>$buttonValues['my_subscriptions'],'callback_data'=>'mySubscriptions']]
                    )
            ]);
    }
    $mainKeys = array_merge($mainKeys,[
        (
            ($botState['testAccount'] == "on")?[['text'=>$buttonValues['test_account'],'callback_data'=>"getTestAccount"]]:
                []
            ),
        ((($botState['inviteButton']??'on') == 'on')?
        [['text'=>$buttonValues['invite_friends'],'callback_data'=>"inviteFriends"],['text'=>$buttonValues['my_info'],'callback_data'=>"myInfo"]]
        :
        [['text'=>$buttonValues['my_info'],'callback_data'=>"myInfo"]]
    ),
        (($botState['walletState'] ?? 'on') == 'on' ?
            [['text'=>$buttonValues['increase_wallet'],'callback_data'=>"increaseMyWallet"]]
            :[]
        ),
        ((($botState['serviceStatusButtonState'] ?? 'on') == 'on' && $botState['sharedExistence'] == "on" && $botState['individualExistence'] == "on")?
        [['text'=>$buttonValues['shared_existence'],'callback_data'=>"availableServers"],['text'=>$buttonValues['individual_existence'],'callback_data'=>"availableServers2"]]:[]),
        ((($botState['serviceStatusButtonState'] ?? 'on') == 'on' && $botState['sharedExistence'] == "on" && $botState['individualExistence'] != "on")?
            [['text'=>$buttonValues['shared_existence'],'callback_data'=>"availableServers"]]:[]),
        ((($botState['serviceStatusButtonState'] ?? 'on') == 'on' && $botState['sharedExistence'] != "on" && $botState['individualExistence'] == "on")?
            [['text'=>$buttonValues['individual_existence'],'callback_data'=>"availableServers2"]]:[]
        ),
        ((($botState['serviceStatusButtonState'] ?? 'on') == 'on') ? [['text'=>$buttonValues['search_config'],'callback_data'=>"showUUIDLeft"]] : []),
    ]);

    // --- Custom MAIN_BUTTONS
// Reseller bot shop + my bots (only on main bot)
global $isChildBot;

// Reseller shop buttons
if(!$isChildBot && (($botState['resellerBotsButtonState'] ?? 'on') == 'on')){
    $mainKeys = array_merge($mainKeys,[
        [['text'=>$buttonValues['reseller_bot_shop'],'callback_data'=>"resellerShop"]],
    ]);
}
if(!$isChildBot && (($botState['myResellerBotsButtonState'] ?? 'on') == 'on')){
    $mainKeys = array_merge($mainKeys,[
        [['text'=>$buttonValues['my_reseller_bots'],'callback_data'=>"myResellerBots"]],
    ]);
}

// Cloud VPS buy button (ONLY on mother bot) + controlled by Bot Settings toggle
if(!$isChildBot && (($botState['cloudVpsPanelState'] ?? 'on') == 'on')){
    $mainKeys = array_merge($mainKeys,[
        [['text'=>$buttonValues['cloud_vps_buy'],'callback_data'=>"vpsbotStart"]],
    ]);
}

// Optional Rubika-phone registration button (all bot instances; hidden when disabled).
if (($botState['phoneRegistrationState'] ?? 'off') === 'on') {
    $mainKeys[] = [['text'=>'📱 ثبت شماره', 'callback_data'=>'phoneRegOpen']];
}

// (apply saved order + columns)
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` LIKE '%MAIN_BUTTONS%'");
    $stmt->execute();
    $buttons = $stmt->get_result();
    $stmt->close();

    $items = [];
    if($buttons && $buttons->num_rows > 0){
        while($row = $buttons->fetch_assoc()){
            if(strpos($row['type'],"MAIN_BUTTONS")===0){
                $customId=(int)$row['id'];
                $items[] = [
                    'id'=>$customId,
                    'title'=>str_replace("MAIN_BUTTONS","",$row['type']),
                    'icon_custom_emoji_id'=>trim((string)getSettingValue('MAIN_BUTTON_ICON_'.$customId,'')),
                ];
            }
        }
    }

    // load saved custom order
    $orderVal = getSettingValue("MAIN_BUTTONS_ORDER", null);
    $order = $orderVal ? json_decode($orderVal, true) : [];
    if(!is_array($order)) $order = [];

    // map + ordered merge
    $map = [];
    foreach($items as $it){ $map[(int)$it['id']] = $it; }
    $ordered = [];
    foreach($order as $oid){
        $oid = (int)$oid;
        if(isset($map[$oid])){
            $ordered[] = $map[$oid];
            unset($map[$oid]);
        }
    }
    foreach($map as $it){ $ordered[] = $it; }

    // push to keyboard with $cols columns
    $temp = [];
    foreach($ordered as $it){
        $customBtn=['text'=>$it['title'], 'callback_data'=>"showMainButtonAns".$it['id']];
        if(!empty($it['icon_custom_emoji_id'])){
            $customBtn['icon_custom_emoji_id']=(string)$it['icon_custom_emoji_id'];
        }
        $temp[] = $customBtn;
        if(count($temp) >= $cols){
            $mainKeys[] = $temp;
            $temp = [];
        }
    }
    if(count($temp) > 0) $mainKeys[] = $temp;



// --- Apply global MAIN_MENU_ORDER (built-in + custom buttons)
$menuOrderVal = getSettingValue("MAIN_MENU_ORDER", null);
$menuOrder = $menuOrderVal ? json_decode($menuOrderVal, true) : [];
if(!is_array($menuOrder)) $menuOrder = [];

if(count($menuOrder) > 0){
    // Flatten current menu (excluding placeholders)
    $flatBtns = [];
    foreach($mainKeys as $r){
        if(!is_array($r)) continue;
        foreach($r as $b){
            $cb = $b['callback_data'] ?? '';
            if($cb === '' || $cb === 'deltach') continue;
            // keep managePanel fixed at the end (not sortable here)
            if($cb === 'managePanel') continue;
            $flatBtns[] = $b;
        }
    }
    // Map by callback_data
    $cbMap = [];
    foreach($flatBtns as $b){
        $cb = $b['callback_data'];
        if(!isset($cbMap[$cb])) $cbMap[$cb] = $b;
    }
    $orderedFlat = [];
    foreach($menuOrder as $cb){
        $cb = (string)$cb;
        if(isset($cbMap[$cb])){
            $orderedFlat[] = $cbMap[$cb];
            unset($cbMap[$cb]);
        }
    }
    // Append remaining in original order
    foreach($flatBtns as $b){
        $cb = $b['callback_data'];
        if(isset($cbMap[$cb])){
            $orderedFlat[] = $cbMap[$cb];
            unset($cbMap[$cb]);
        }
    }

    // Rebuild rows based on selected columns
    $mainKeys = [];
    $tmpRow = [];
    foreach($orderedFlat as $b){
        $tmpRow[] = $b;
        if(count($tmpRow) >= $cols){
            $mainKeys[] = $tmpRow;
            $tmpRow = [];
        }
    }
    if(count($tmpRow) > 0) $mainKeys[] = $tmpRow;

    // If explicit order is set, ignore swap toggles (order is authoritative)
    $swapBuy = false;
    $swapServices = false;
}

    // swap specific rows (buy vs my, services)
    foreach($mainKeys as &$row){
        if(!is_array($row) || count($row) < 2) continue;
        $cbs = [];
        foreach($row as $b){ $cbs[] = $b['callback_data'] ?? ''; }

        if($swapBuy && in_array('mySubscriptions',$cbs,true) && in_array('buySubscription',$cbs,true)){
            $row = array_reverse($row);
        }
        if($swapServices && in_array('availableServers',$cbs,true) && in_array('availableServers2',$cbs,true)){
            $row = array_reverse($row);
        }
    }
    unset($row);

    // For 2/3 columns, re-flow the entire menu so admin-selected columns actually apply
    // to built-in rows too (not just custom buttons).
    if($cols > 1){
        $flat = [];
        foreach($mainKeys as $r){
            if(!is_array($r)) continue;
            foreach($r as $btn){
                $flat[] = $btn;
            }
        }
        $reflow = [];
        for($i=0; $i<count($flat); $i += $cols){
            $reflow[] = array_slice($flat, $i, $cols);
        }
        $mainKeys = $reflow;
    }

    // if 1 column selected, split any multi-button rows to single-button rows
    if($cols == 1){
        $oneCol = [];
        foreach($mainKeys as $row){
            if(!is_array($row) || count($row) == 0) continue;
            if(count($row) == 1){
                $oneCol[] = $row;
            }else{
                foreach($row as $btn){
                    $oneCol[] = [$btn];
                }
            }
        }
        $mainKeys = $oneCol;
    }

    if((($botState['pendingOrdersState'] ?? 'off') === 'on')){
        $mainKeys[] = [['text'=>'⏳ سفارش‌های در حال انتظار','callback_data'=>'deltaPendingOrders']];
    }

    if($from_id == $admin || $userInfo['isAdmin'] == true){
        $mainKeys[] = [['text'=>"مدیریت ربات ⚙️",'callback_data'=>"managePanel"]];
    }

    // Campaign rows precede the regular menu; today's offer is pinned last
    // so no campaign or grouped customer entry can move it down.
    // Charity entries remain visible below the festival when enabled.
    // Row 1: campaign button (when enabled)
    // Row 2: proof/report button (when enabled)
    if(function_exists('charityBuildMainMenuRows')){
        $charityRows = charityBuildMainMenuRows();
        if(is_array($charityRows) && count($charityRows) > 0){
            array_splice($mainKeys, 0, 0, $charityRows);
        }
    }

    if(function_exists('bfMainMenuRow')){
        $bfRow=bfMainMenuRow();
        if($bfRow!==null)array_unshift($mainKeys,$bfRow);
    }

    // Pin the three customer entry points after all reflow and campaign handling.
    if(empty($isChildBot))$mainKeys=deltaMainMenuGroupedRows($mainKeys,$buttonValues,($botState['deltaAppMenuState']??'on')==='on');

    // Always use the first full-width row on mother and child bots when
    // a visible offer exists. Keep the optional reminder directly below.
    if($todayOfferRow !== null){
        array_unshift($mainKeys, $todayOfferRow);
        if($todayNotifyRow !== null) array_splice($mainKeys,1,0,[$todayNotifyRow]);
    }
    deltaApplyInlineButtonStyles($mainKeys);
    return json_encode(['inline_keyboard'=>$mainKeys], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
function getAgentKeys(){
    global $buttonValues, $mainValues, $from_id, $userInfo, $connection;
    $agencyDate = jdate("Y-m-d H:i:s",$userInfo['agent_date']);
    $joinedDate = jdate("Y-m-d H:i:s",$userInfo['date']);
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `userid` = ? AND `agent_bought` = 1");
    $stmt->bind_param("i", $from_id);
    $stmt->execute();
    $boughtAccounts = $stmt->get_result()->num_rows;
    $stmt->close();
    
    return json_encode(['inline_keyboard'=>[
        [['text'=>$boughtAccounts,'callback_data'=>"deltach"],['text'=>$buttonValues['agent_bought_accounts'],'callback_data'=>"deltach"]],
        [['text'=>$joinedDate,'callback_data'=>"deltach"],['text'=>$buttonValues['agent_joined_date'],'callback_data'=>"deltach"]],
        [['text'=>$agencyDate,'callback_data'=>"deltach"],['text'=>$buttonValues['agent_agency_date'],'callback_data'=>"deltach"]],
        [['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"]],
    ]]);
}
function getAdminKeys(){
    global $buttonValues, $from_id, $admin, $isChildBot;

    // Base buttons (2-column layout)
    $rows = [];

    // Reports
    $rows[] = [
        ['text'=>$buttonValues['bot_reports'],'callback_data'=>"botReports"],
        ['text'=>$buttonValues['user_reports'],'callback_data'=>"userReports"],
    ];

    // Financial accounting is private to the main bot owner.
    if(empty($isChildBot) && (int)$from_id===(int)$admin){
        $rows[] = [['text'=>'📊 حسابداری و آمار جامع فروش','callback_data'=>'finDashboard']];
    }

    // Users list + Discount users
    $rows[] = [
        ['text'=>'👥 لیست کاربران','callback_data'=>'adminUsersList0'],
        ['text'=>'٪ درصدی‌ها','callback_data'=>'adminDiscountUsers0'],
    ];

    $rows[] = [
        ['text'=>'📱 شماره‌های ثبت‌شده', 'callback_data'=>'phoneRegAdminList_0'],
    ];

    // Fast config lookup by remark
    $rows[] = [
        ['text'=>'🔎 جستجوی کانفیگ','callback_data'=>'adminSearchConfig'],
        ['text'=>'🔖 جستجوی کد پیگیری','callback_data'=>'deltaTrackSearch'],
    ];

    $rows[] = [
        ['text'=>'📦 سهمیه دارها','callback_data'=>'quotaUsersList0'],
    ];

    $rows[] = [
        ['text'=>'🔥 پیشنهادها و فروش محدود','callback_data'=>'adminSpecialOffers'],
    ];
    if(empty($isChildBot)) $rows[] = [
        ['text'=>'🖤 مدیریت جشنواره بلک فرایدی','callback_data'=>'bfAdmin'],
    ];

    // Banned users
    $rows[] = [
        ['text'=>'⛔️ لیست مسدود شده‌ها','callback_data'=>'adminBannedUsers0'],
    ];

    // Admins list (only owner) + Agents list
    if($from_id == $admin){
        $rows[] = [
            ['text'=>$buttonValues['admins_list'],'callback_data'=>"adminsList"],
            ['text'=>$buttonValues['agent_list'],'callback_data'=>"agentsList"],
        ];
    }else{
        $rows[] = [
            ['text'=>$buttonValues['agent_list'],'callback_data'=>"agentsList"],
            ['text'=>' ','callback_data'=>"deltach"],
        ];
    }

    // New grouped sections
    $rows[] = [
        ['text'=>'🧩 مدیریت پنل‌ها','callback_data'=>"managePanels"],
        ['text'=>'⚙️ تنظیمات عمومی','callback_data'=>"generalSettings"],
    ];

    // Reseller bots management (only on main bot)
    if(empty($isChildBot)){
        $rows[] = [
            ['text'=>'🤖 ربات‌ها','callback_data'=>'adminResellerBots'],
            ['text'=>'🗄 بکاپ','callback_data'=>'adminBackupMenu'],
        ];
    }else{
        $rows[] = [
            ['text'=>'🗄 بکاپ','callback_data'=>'adminBackupMenu'],
            ['text'=>' ','callback_data'=>'deltach'],
        ];
    }

    // QRCode image (one-column button) for BOTH mother + reseller bots
    $rows[] = [
        ['text'=>'🖼 تغییر تصویر QRCODE','callback_data'=>'adminChangeQrImage'],
    ];

// Main menu buttons management + Bot settings
    $rows[] = [
        ['text'=>$buttonValues['main_button_settings'],'callback_data'=>"mainMenuButtons"],
        ['text'=>$buttonValues['bot_settings'],'callback_data'=>'botSettings'],
    ];

    // Back
    $rows[] = [
        ['text'=>$buttonValues['back_to_main'],'callback_data'=>"mainMenu"],
        ['text'=>' ','callback_data'=>"deltach"],
    ];

    // Remove placeholders from last row if desired (Telegram allows, but we keep 2 columns consistently)
    $rows = normalizeKeyboard($rows);
    return json_encode(['inline_keyboard'=>$rows], 488);
}


function normalizeKeyboard($rows){
    $out = [];
    foreach($rows as $row){
        if(!is_array($row)) continue;
        $newRow = [];
        foreach($row as $btn){
            if(!is_array($btn)) continue;
            $t = isset($btn['text']) ? trim((string)$btn['text']) : '';
            $cb = $btn['callback_data'] ?? '';
            // drop placeholder / empty buttons
            if($t === '' || $t === 'ㅤ' || $t === ' '){
                if($cb === 'deltach' || $cb === '' || $cb === null){
                    continue;
                }
            }
            $newRow[] = $btn;
        }
        if(count($newRow) > 0){
            $out[] = $newRow;
        }
    }
    return $out;
}

function getPanelManagementKeys(){
    global $buttonValues;
    $rows = [];
    $rows[] = [
        ['text'=>$buttonValues['server_settings'],'callback_data'=>"serversSetting"],
        ['text'=>$buttonValues['categories_settings'],'callback_data'=>"categoriesSetting"],
    ];
    $rows[] = [
        ['text'=>'🗑 اشتراک‌های تمام‌شده','callback_data'=>'expiredSubsAdmin'],
    ];
    
    // Cloud VPS management (ONLY on mother bot, and only when enabled in bot settings)
    global $isChildBot, $botState;
    if(!$isChildBot && (($botState['cloudVpsPanelState'] ?? 'on') == 'on')){
        $rows[] = [
            ['text'=>$buttonValues['cloud_vps_manage'],'callback_data'=>"vpsbotAdminEntry"],
        ];
    }
$rows[] = [
        ['text'=>$buttonValues['plan_settings'],'callback_data'=>"backplan"],
        ['text'=>' ','callback_data'=>"deltach"],
    ];
    $rows[] = [
        ['text'=>"🔙 بازگشت",'callback_data'=>"managePanel"],
        ['text'=>' ','callback_data'=>"deltach"],
    ];
    $rows = normalizeKeyboard($rows);
    return json_encode(['inline_keyboard'=>$rows], 488);
}

function getGeneralSettingsKeys(){
    global $buttonValues;
    $rows = [];

    $rows[] = [
        ['text'=>$buttonValues['gift_volume_day'],'callback_data'=>"giftVolumeAndDay"],
        ['text'=>$buttonValues['create_account'],'callback_data'=>"createMultipleAccounts"],
    ];

    $rows[] = [
        ['text'=>$buttonValues['discount_settings'],'callback_data'=>"discount_codes"],
        ['text'=>$buttonValues['gateways_settings'],'callback_data'=>"gateWays_Channels"],
    ];

    $rows[] = [
        ['text'=>$buttonValues['message_to_all'],'callback_data'=>"message2All"],
        ['text'=>$buttonValues['forward_to_all'],'callback_data'=>"forwardToAll"],
    ];

    $rows[] = [
        ['text'=>'درخواست های رد شده','callback_data'=>"rejectedAgentList"],
        ['text'=>'👥 کاربرهای استثنا شده خودکار','callback_data'=>'deltaForceAutoUsers'],
    ];

    $rows[] = [
        ['text'=>"🔙 بازگشت",'callback_data'=>"managePanel"],
        ['text'=>' ','callback_data'=>"deltach"],
    ];

    $rows = normalizeKeyboard($rows);
    return json_encode(['inline_keyboard'=>$rows], 488);
}


// ---------------- Admin: Users list + discount users
function getAdminUsersListKeys($offset=0){
    global $connection, $buttonValues;
    $offset = (int)$offset;
    if($offset < 0) $offset = 0;
    $limit = 20;

    $stmt = $connection->prepare("SELECT `userid`,`name` FROM `users` ORDER BY `id` DESC LIMIT ?,?");
    $stmt->bind_param("ii", $offset, $limit);
    if(!$stmt->execute()){
        $stmt->close();
        $rows = [
            [[ 'text'=>'خطا در اجرای جستجوی کانفیگ‌ها', 'callback_data'=>'deltach' ]],
            [[ 'text'=>'🔙 بازگشت', 'callback_data'=>"uRefresh{$userId}" ]]
        ];
        return json_encode(['inline_keyboard'=>normalizeKeyboard($rows)], 488);
    }
    $res = $stmt->get_result();
    $stmt->close();
    if(!$res){
        $rows = [
            [[ 'text'=>'کانفیگی یافت نشد', 'callback_data'=>'deltach' ]],
            [[ 'text'=>'🔙 بازگشت', 'callback_data'=>"uRefresh{$userId}" ]]
        ];
        return json_encode(['inline_keyboard'=>normalizeKeyboard($rows)], 488);
    }

    $rows = [];
    $temp = [];
    while($u = $res->fetch_assoc()){
        $uid = (string)$u['userid'];
        $name = trim((string)$u['name']);
        if($name === '') $name = 'بدون نام';
        $temp[] = ['text'=>"👤 {$name} ({$uid})",'callback_data'=>"adminUser_{$uid}_{$offset}"];
        if(count($temp) >= 2){
            $rows[] = $temp;
            $temp = [];
        }
    }
    if(count($temp) > 0) $rows[] = $temp;

    // nav
    $nav = [];
    if($offset > 0){
        $prev = max(0, $offset-$limit);
        $nav[] = ['text'=>"⬅️ قبلی",'callback_data'=>"adminUsersList{$prev}"];
    }
    // detect next
    $stmt = $connection->prepare("SELECT COUNT(*) AS c FROM `users`");
    $stmt->execute();
    $cnt = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $total = (int)($cnt['c'] ?? 0);
    if(($offset + $limit) < $total){
        $next = $offset + $limit;
        $nav[] = ['text'=>"بعدی ➡️",'callback_data'=>"adminUsersList{$next}"];
    }
    if(count($nav)>0) $rows[] = $nav;

    $rows[] = [
        ['text'=>"🔙 بازگشت",'callback_data'=>"managePanel"],
    ];
    $rows = normalizeKeyboard($rows);
    return json_encode(['inline_keyboard'=>$rows], 488);
}

function getAdminBannedUsersListKeys($offset=0){
    global $connection;
    $offset = (int)$offset;
    if($offset < 0) $offset = 0;
    $limit = 20;

    $stmt = $connection->prepare("SELECT `userid`,`name` FROM `users` WHERE `step`='banned' ORDER BY `id` DESC LIMIT ?,?");
    $stmt->bind_param("ii", $offset, $limit);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    $rows = [];
    while($u = $res->fetch_assoc()){
        $uid = (string)$u['userid'];
        $name = trim((string)$u['name']);
        if($name === '') $name = 'بدون نام';
        $rows[] = [
            ['text'=>"🚫 {$name} ({$uid})",'callback_data'=>"adminBannedUser_{$uid}_{$offset}"],
            ['text'=>'✅ آزادسازی','callback_data'=>"uUnban{$uid}"],
        ];
    }

    // nav
    $nav = [];
    if($offset > 0){
        $prev = max(0, $offset-$limit);
        $nav[] = ['text'=>"⬅️ قبلی",'callback_data'=>"adminBannedUsers{$prev}"];
    }
    $stmt = $connection->prepare("SELECT COUNT(*) AS c FROM `users` WHERE `step`='banned'");
    $stmt->execute();
    $cnt = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $total = (int)($cnt['c'] ?? 0);
    if(($offset + $limit) < $total){
        $next = $offset + $limit;
        $nav[] = ['text'=>"بعدی ➡️",'callback_data'=>"adminBannedUsers{$next}"];
    }
    if(count($nav)>0) $rows[] = $nav;

    $rows[] = [
        ['text'=>"🔙 بازگشت",'callback_data'=>"managePanel"],
    ];

    $rows = normalizeKeyboard($rows);
    return json_encode(['inline_keyboard'=>$rows], 488);
}

function getAdminDiscountUsersKeys($offset=0){
    global $connection;
    $offset = (int)$offset;
    if($offset < 0) $offset = 0;
    $limit = 20;

    // Read per-user discounts from `setting` table (keys like USER_DISCOUNT_<userid>)
    $stmt = $connection->prepare("SELECT `type`,`value` FROM `setting` WHERE `type` LIKE 'USER_DISCOUNT_%' AND `value` IS NOT NULL AND `value` != '' AND `value` != '0' ORDER BY `id` DESC");
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();

    $all = [];
    while($r = $res->fetch_assoc()){
        $type = (string)($r['type'] ?? '');
        if(strpos($type, 'USER_DISCOUNT_') !== 0) continue;
        $uid = (int)substr($type, strlen('USER_DISCOUNT_'));
        if($uid <= 0) continue;
        $p = (int)($r['value'] ?? 0);
        if($p <= 0) continue;
        if($p > 100) $p = 100;
        $all[] = ['uid'=>$uid, 'p'=>$p];
    }

    $total = count($all);
    $slice = array_slice($all, $offset, $limit);

    // prepared statement for user name lookup (keep it simple / safe)
    $nameStmt = $connection->prepare("SELECT `name` FROM `users` WHERE `userid`=? LIMIT 1");

    $rows = [];
    $temp = [];
    foreach($slice as $it){
        $uid = (int)$it['uid'];
        $p = (int)$it['p'];

        $name = 'بدون نام';
        $uidStr = (string)$uid;
        $nameStmt->bind_param("s", $uidStr);
        $nameStmt->execute();
        $r2 = $nameStmt->get_result();
        if($r2 && $r2->num_rows>0){
            $nm = trim((string)$r2->fetch_assoc()['name']);
            if($nm !== '') $name = $nm;
        }

        $temp[] = ['text'=>"👤 {$name} ({$uid}) — {$p}%",'callback_data'=>"adminUser_{$uid}_disc{$offset}"];
        if(count($temp) >= 1){
            $rows[] = $temp;
            $temp = [];
        }
    }
    if($nameStmt) $nameStmt->close();
    if(count($temp) > 0) $rows[] = $temp;

    // nav
    $nav = [];
    if($offset > 0){
        $prev = max(0, $offset-$limit);
        $nav[] = ['text'=>"⬅️ قبلی",'callback_data'=>"adminDiscountUsers{$prev}"];
    }
    if(($offset + $limit) < $total){
        $next = $offset + $limit;
        $nav[] = ['text'=>"بعدی ➡️",'callback_data'=>"adminDiscountUsers{$next}"];
    }
    if(count($nav)>0) $rows[] = $nav;

    $rows[] = [
        ['text'=>"🔙 بازگشت",'callback_data'=>"managePanel"],
    ];
    $rows = normalizeKeyboard($rows);
    return json_encode(['inline_keyboard'=>$rows], 488);
}


function getQuotaUsersCount(){
    global $connection;
    $stmt = $connection->prepare("SELECT COUNT(*) AS c FROM delta_user_quota_accounts WHERE limit_gb IS NOT NULL");
    if(!$stmt) return 0;
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();
    return (int)($res && $res->num_rows ? ($res->fetch_assoc()['c'] ?? 0) : 0);
}

function getQuotaUsersListKeys($offset=0, $limit=15){
    global $connection;
    $offset = max(0, (int)$offset);
    $limit = max(1, (int)$limit);
    $stmt = $connection->prepare("SELECT user_id,limit_gb FROM delta_user_quota_accounts WHERE limit_gb IS NOT NULL ORDER BY user_id ASC LIMIT ? OFFSET ?");
    if(!$stmt) return null;
    $stmt->bind_param('ii', $limit, $offset);
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();
    if(!$res || $res->num_rows < 1){
        if($offset === 0){
            return json_encode(['inline_keyboard' => [[['text'=>'🔙 بازگشت','callback_data'=>'managePanel']]]], 488);
        }
        return null;
    }

    $rows = [];
    while($row = $res->fetch_assoc()){
        $uid = (int)$row['user_id'];
        $limitVol = getUserBuyVolumeLimit($uid);
        if($limitVol === null) continue;
        $remaining = getUserRemainingBuyVolume($uid);
        $bought = getUserQuotaUsedVolume($uid);
        $name = 'کاربر ' . $uid;
        $uStmt = $connection->prepare("SELECT `name`,`username` FROM `users` WHERE `userid`=? LIMIT 1");
        if($uStmt){
            $uStmt->bind_param('i', $uid);
            $uStmt->execute();
            $uRes = $uStmt->get_result();
            $uStmt->close();
            if($uRes && $uRes->num_rows){
                $u = $uRes->fetch_assoc();
                $tmpName = trim((string)($u['name'] ?? ''));
                $tmpUser = trim((string)($u['username'] ?? ''));
                if($tmpName !== '') $name = $tmpName;
                elseif($tmpUser !== '') $name = '@' . $tmpUser;
            }
        }
        $label = $name . " | خرید: {$bought}GB | مانده: " . (int)$remaining . "GB";
        if(function_exists('mb_strlen') && mb_strlen($label, 'UTF-8') > 60) $label = mb_substr($label, 0, 57, 'UTF-8') . '...';
        $rows[] = [[ 'text' => $label, 'callback_data' => 'quotaUser_' . $uid . '_' . $offset ]];
    }

    $total = getQuotaUsersCount();
    $nav = [];
    if($offset > 0){
        $nav[] = ['text'=>'⬅️ قبلی','callback_data'=>'quotaUsersList' . max(0, $offset-$limit)];
    }
    if(($offset + $limit) < $total){
        $nav[] = ['text'=>'بعدی ➡️','callback_data'=>'quotaUsersList' . ($offset+$limit)];
    }
    if($nav) $rows[] = $nav;
    $rows[] = [['text'=>'🔙 بازگشت','callback_data'=>'managePanel']];
    return json_encode(['inline_keyboard'=>normalizeKeyboard($rows)], 488);
}

function getQuotaUserManageKeys($userId, $backOffset=0){
    $userId = (int)$userId;
    $backOffset = (int)$backOffset;
    $rows = [
        [
            ['text'=>'➕ افزایش سهمیه','callback_data'=>'quotaInc' . $userId . '_' . $backOffset],
            ['text'=>'➖ کاهش سهمیه','callback_data'=>'quotaDec' . $userId . '_' . $backOffset],
        ],
        [
            ['text'=>'♻️ صفر کردن سهمیه','callback_data'=>'quotaZero' . $userId . '_' . $backOffset],
            ['text'=>'🧮 صفر کردن مصرف','callback_data'=>'quotaResetUsed' . $userId . '_' . $backOffset],
        ],
        [
            ['text'=>'🔓 حالت عادی','callback_data'=>'quotaNormal' . $userId . '_' . $backOffset],
            ['text'=>'📋 تاریخچه سهمیه','callback_data'=>'quotaHistory_' . $userId . '_' . $backOffset],
        ],
        [
            ['text'=>'👤 پنل کاربر','callback_data'=>'quotaOpenUser_' . $userId . '_' . $backOffset],
            ['text'=>'🔙 بازگشت','callback_data'=>'quotaUsersList' . $backOffset],
        ]
    ];
    return json_encode(['inline_keyboard'=>normalizeKeyboard($rows)], 488);
}

function getResellerBotQuotaManageKeys($rid, $backCallback='myResellerBots', $ownerView=true){
    $rid = (int)$rid;
    $rows = [
        [
            ['text'=>'➕ افزایش محدودیت','callback_data'=>'resQuotaInc_' . $rid],
            ['text'=>'➖ کاهش محدودیت','callback_data'=>'resQuotaDec_' . $rid],
        ],
        [
            ['text'=>'♻️ صفر کردن محدودیت','callback_data'=>'resQuotaZero_' . $rid],
            ['text'=>'🧮 صفر کردن مصرف','callback_data'=>'resQuotaResetUsed_' . $rid],
        ],
        [
            ['text'=>'🔓 حالت عادی','callback_data'=>'resQuotaNormal_' . $rid],
        ],
    ];
    if($ownerView){
        $rows[] = [['text'=>'🔙 بازگشت','callback_data'=>$backCallback]];
    }
    return ['inline_keyboard'=>normalizeKeyboard($rows)];
}

function buildResellerBotQuotaText($rid){
    $limit = getResellerBotQuotaLimit((int)$rid);
    $used = getResellerBotQuotaUsed((int)$rid);
    $remain = getResellerBotQuotaRemaining((int)$rid);
    $limitText = $limit === null ? 'نامحدود' : ($limit . ' گیگ');
    $remainText = $remain === null ? 'نامحدود' : ($remain . ' گیگ');
    return "📦 مصرف ربات: <code>{$used} گیگ</code>
📏 محدودیت ربات: <code>{$limitText}</code>
📉 باقیمانده ربات: <code>{$remainText}</code>";
}

function getAdminUserDetailsText($userId){
    global $connection;
    $uid = (string)$userId;

    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ? LIMIT 1");
    $stmt->bind_param("s", $uid);
    $stmt->execute();
    $u = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if(!$u) return "کاربر یافت نشد";

    $name = $u['name'] ?? '';
    $username = $u['username'] ?? '';
    $wallet = (int)($u['wallet'] ?? 0);
    $isAdmin = ((int)($u['isAdmin'] ?? 0)) === 1 ? "✅" : "❌";
    $isAgent = ((int)($u['is_agent'] ?? 0)) === 1 ? "✅" : "❌";
    $date = $u['date'] ?? '';
    $phone = $u['phone'] ?? '-';

    $normal = (int)getSettingValue("USER_DISCOUNT_" . (int)$uid, "0");
if($normal < 0) $normal = 0;
if($normal > 100) $normal = 100;
    $buyLimit = getUserBuyVolumeLimit((int)$uid);
    $boughtVolume = getUserQuotaUsedVolume((int)$uid);
    $remainingVolume = getUserRemainingBuyVolume((int)$uid);
    $allowedServersText = getAllowedServerTitlesText((int)$uid);
    $buyLimitText = $buyLimit === null ? 'نامحدود' : ($buyLimit . ' گیگ');
    $remainingVolumeText = $remainingVolume === null ? 'نامحدود' : ($remainingVolume . ' گیگ');
$lines = [];
    $lines[] = "👤 مشخصات کاربر";
    $lines[] = "";
    $lines[] = "🆔 آیدی عددی: <code>{$uid}</code>";
    $lines[] = "👤 نام: " . htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $lines[] = "🔗 یوزرنیم: @" . htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
    $lines[] = "💰 کیف پول: <b>" . number_format($wallet) . "</b> تومان";
    $lines[] = "🛡 ادمین: {$isAdmin}";
    $lines[] = "🤝 نماینده: {$isAgent}";
    $lines[] = "📅 تاریخ: " . htmlspecialchars($date, ENT_QUOTES, 'UTF-8');
    $lines[] = "📞 شماره: " . htmlspecialchars($phone, ENT_QUOTES, 'UTF-8');
    $lines[] = "٪ تخفیف (نرمال): <b>{$normal}%</b>";
    $lines[] = "📦 مصرف سهمیه: <code>{$boughtVolume} گیگ</code>";
    $lines[] = "📏 سقف خرید: <code>{$buyLimitText}</code>";
    $lines[] = "📉 باقیمانده سقف: <code>{$remainingVolumeText}</code>";
    $lines[] = "🖥 سرورهای مجاز: <code>" . htmlspecialchars($allowedServersText, ENT_QUOTES, 'UTF-8') . "</code>";
    return implode("\n", $lines);
}

function getAdminUserDetailsKeys($backCb){
    $rows = [
        [
            ['text'=>"🔙 بازگشت",'callback_data'=>$backCb],
        ]
    ];
    return json_encode(['inline_keyboard'=>normalizeKeyboard($rows)], 488);
}


// Read-only export of every retained order, without polling each remote panel.
function deltaUserConfigExportLinks(array $order): array {
    $out=[];
    $add=function($value) use (&$out){
        if(!is_string($value)) return;
        $value=trim($value);
        // Never export arbitrary UUIDs, internal API tokens, or multiline fields as links.
        if($value!=='' && preg_match('~^(?:https?|vless|vmess|trojan|ss|ssr|socks5?|socks4|wireguard|hysteria2?|hy2|tuic|ssh|v2rayn)://[^\s\x00-\x1f\x7f]+$~iD',$value)){
            $out[$value]=$value;
        }
    };
    $raw=(string)($order['link']??'');
    $decoded=json_decode($raw,true);
    $walk=function($value) use (&$walk,$add){
        if(is_array($value)){foreach($value as $item)$walk($item);}
        else $add($value);
    };
    // A full URL in token is the saved subscription link; plain opaque tokens are not links.
    $add($order['token']??null);
    if(json_last_error()===JSON_ERROR_NONE)$walk($decoded);
    else foreach(preg_split('/\R/',$raw) as $line)$add($line);
    return array_values($out);
}
function deltaUserConfigExportBlock(array $order): string {
    $name=trim(str_replace(["\r","\n","\0"],' ',function_exists('deltaSubscriptionName')?deltaSubscriptionName($order):(string)($order['remark']??'')));
    $id=(int)($order['id']??0);
    if($name==='')$name="اشتراک #{$id}";
    $links=deltaUserConfigExportLinks($order);
    return "نام کانفیگ: ".$name."\n".($links?implode("\n",$links):"لینک ثبت‌شده یافت نشد.")."\n\n";
}
function deltaSendUserConfigExport(int $uid,int $recipient): void {
    global $connection;
    // Recheck the same permission used by the user-config list; deliver only to the manager's private chat.
    if($uid<=0 || $recipient<=0 || !canManageUserConfigPanel() || $recipient!==(int)($GLOBALS['from_id']??0) || $recipient!==(int)($GLOBALS['chat_id']??0)){
        throw new RuntimeException('export not authorized');
    }
    $stmt=$connection->prepare("SELECT id,remark,link,token,delta_display_name FROM orders_list WHERE userid=? ORDER BY id DESC");
    if(!$stmt)throw new RuntimeException('export query failed');
    $file=null;
    try{
        $stmt->bind_param('i',$uid);
        if(!$stmt->execute())throw new RuntimeException('export query failed');
        $stmt->bind_result($id,$remark,$link,$token,$displayName);
        // tmpfile is private, automatically removed on close, and never written in the bot web root.
        $file=tmpfile();
        if(!$file)throw new RuntimeException('export temp file failed');
        $path=stream_get_meta_data($file)['uri']??'';
        $real=realpath($path);
        $root=realpath(__DIR__);
        $docRoot=realpath((string)($_SERVER['DOCUMENT_ROOT']??''));
        if(!$real || !$root || strpos($real,$root.DIRECTORY_SEPARATOR)===0 || ($docRoot && $docRoot!=='/' && strpos($real,$docRoot.DIRECTORY_SEPARATOR)===0) || !chmod($real,0600))throw new RuntimeException('unsafe export file');
        $write=function($data) use ($file){
            if(fwrite($file,$data)!==strlen($data))throw new RuntimeException('export write failed');
        };
        $write("DELTA VPN | کانفیگ‌های ثبت‌شده کاربر {$uid}\nلینک‌ها از سفارش‌های ذخیره‌شده هستند؛ اعتبار فعلی آن‌ها بررسی نشده است.\n\n");
        $count=0;$missing=0;
        while(($fetched=$stmt->fetch())===true){
            $order=['id'=>$id,'remark'=>$remark,'link'=>$link,'token'=>$token,'delta_display_name'=>$displayName];
            $count++;
            if(!deltaUserConfigExportLinks($order))$missing++;
            $write($count.". ".deltaUserConfigExportBlock($order));
        }
        if($fetched===false)throw new RuntimeException('export read failed');
        if($count===0){sendMessage('هیچ کانفیگی برای این کاربر ثبت نشده است.',null,'HTML',$recipient);return;}
        if(!fflush($file))throw new RuntimeException('export flush failed');
        $name="DELTA-configs-{$uid}.txt";
        $caption="📄 فایل کانفیگ‌های کاربر {$uid}\nتعداد سرویس‌ها: {$count}\nبدون لینک ثبت‌شده: {$missing}";
        $result=sendDocument(new CURLFile($real,'text/plain',$name),$caption,null,'HTML',$recipient);
        if(!is_object($result)||empty($result->ok))throw new RuntimeException('export upload failed');
    }finally{
        $stmt->close();
        if(is_resource($file))fclose($file);
    }
}

function getUserConfigsListKeys($userId, $offset=0){
    global $connection;
    $userId = (int)$userId;
    $offset = (int)$offset;
    $limit = 8;

    // در نسخه‌های نماینده/چایلد بعضی دیتابیس‌ها جدول server_info یا عنوان پنل متفاوت دارند.
    // برای اینکه لیست کانفیگ‌ها همه‌جا باز شود، فقط از orders_list می‌خوانیم و متن دکمه را Remark اشتراک می‌گذاریم.
    $stmt = $connection->prepare("SELECT `id`,`amount`,COALESCE(NULLIF(CONVERT(`delta_display_name` USING utf8mb4) COLLATE utf8mb4_unicode_ci,''),CONVERT(`remark` USING utf8mb4) COLLATE utf8mb4_unicode_ci) AS `remark`,`date` FROM `orders_list` WHERE `userid`=? ORDER BY `id` DESC LIMIT ? OFFSET ?");
    if(!$stmt){
        $rows = [
            [[ 'text'=>'خطا در خواندن کانفیگ‌ها', 'callback_data'=>'deltach' ]],
            [[ 'text'=>'🔙 بازگشت', 'callback_data'=>"uRefresh{$userId}" ]]
        ];
        return json_encode(['inline_keyboard'=>normalizeKeyboard($rows)], 488);
    }
    $stmt->bind_param("iii", $userId, $limit, $offset);
    if(!$stmt->execute()){
        $stmt->close();
        $rows = [
            [[ 'text'=>'خطا در اجرای جستجوی کانفیگ‌ها', 'callback_data'=>'deltach' ]],
            [[ 'text'=>'🔙 بازگشت','callback_data'=>"uConfigs{$userId}_0" ]]
        ];
        return json_encode(['inline_keyboard'=>normalizeKeyboard($rows)], 488);
    }
    $res = $stmt->get_result();
    $stmt->close();
    if(!$res){
        $rows = [
            [[ 'text'=>'چیزی پیدا نشد','callback_data'=>'deltach' ]],
            [[ 'text'=>'🔙 بازگشت','callback_data'=>"uConfigs{$userId}_0" ]]
        ];
        return json_encode(['inline_keyboard'=>normalizeKeyboard($rows)], 488);
    }

    $rows = [];
    $items = [];
    while($row = $res->fetch_assoc()){
        $oid = (int)$row['id'];
        $amount = isset($row['amount']) ? number_format((int)$row['amount']) . "ت" : "";
        $remark = trim((string)($row['remark'] ?? ''));
        if($remark === '') $remark = "اشتراک #{$oid}";
        $text = "#{$oid} | {$remark}";
        if($amount !== '') $text .= " | {$amount}";
        // محدودیت طول دکمه تلگرام؛ مخصوصاً وقتی ریمارک طولانی باشد.
        if(function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > 55){
            $text = mb_substr($text, 0, 52, 'UTF-8') . '...';
        }elseif(strlen($text) > 90){
            $text = substr($text, 0, 87) . '...';
        }
        $items[] = ['text'=>$text,'callback_data'=>"userOrderDetails{$oid}_0"];
    }

    if(count($items) == 0){
        $rows[] = [[ 'text'=>"کانفیگی یافت نشد", 'callback_data'=>"deltach" ]];
    }else{
        $rows = array_merge($rows, array_chunk($items, 2));
    }

    $nav = [];
    if($offset > 0){
        $prev = max(0, $offset-$limit);
        $nav[] = ['text'=>"⬅️ قبلی",'callback_data'=>"uConfigs{$userId}_{$prev}"];
    }
    if(count($items) == $limit){
        $next = $offset + $limit;
        $nav[] = ['text'=>"بعدی ➡️",'callback_data'=>"uConfigs{$userId}_{$next}"];
    }
    if(count($nav) > 0) $rows[] = $nav;

    $rows[] = [[ 'text'=>"📄 فایل", 'callback_data'=>"uConfigsFile{$userId}" ]];
    $rows[] = [[ 'text'=>"🔎 جستجو داخل کانفیگ‌ها", 'callback_data'=>"uConfigsSearch{$userId}" ]];
    $rows[] = [[ 'text'=>"🔙 بازگشت", 'callback_data'=>"uRefresh{$userId}" ]];
    return json_encode(['inline_keyboard'=>normalizeKeyboard($rows)], 488);
}


function getUserConfigsSearchResultKeys($userId, $query){
    global $connection;
    $userId = (int)$userId;
    $q = trim((string)$query);
    if($q === '') $q = ' ';
    $limit = 20;

    // نتیجه جستجو هم باید نام Remark اشتراک را نشان بدهد، نه نام پنل.
    $stmt = $connection->prepare("SELECT `id`,`amount`,COALESCE(NULLIF(CONVERT(`delta_display_name` USING utf8mb4) COLLATE utf8mb4_unicode_ci,''),CONVERT(`remark` USING utf8mb4) COLLATE utf8mb4_unicode_ci) AS `remark` FROM `orders_list` WHERE `userid`=? AND CONCAT_WS(' ',CONVERT(`remark` USING utf8mb4) COLLATE utf8mb4_unicode_ci,CONVERT(`delta_display_name` USING utf8mb4) COLLATE utf8mb4_unicode_ci) LIKE CONVERT(CONCAT('%', ?, '%') USING utf8mb4) COLLATE utf8mb4_unicode_ci ORDER BY `id` DESC LIMIT ?");
    if(!$stmt){
        $rows = [
            [[ 'text'=>'خطا در جستجوی کانفیگ‌ها', 'callback_data'=>'deltach' ]],
            [[ 'text'=>'🔙 بازگشت', 'callback_data'=>"uConfigs{$userId}_0" ]]
        ];
        return json_encode(['inline_keyboard'=>normalizeKeyboard($rows)], 488);
    }
    $stmt->bind_param("isi", $userId, $q, $limit);
    if(!$stmt->execute()){
        $stmt->close();
        $rows = [
            [[ 'text'=>'خطا در اجرای جستجوی کانفیگ‌ها', 'callback_data'=>'deltach' ]],
            [[ 'text'=>'🔙 بازگشت','callback_data'=>"uConfigs{$userId}_0" ]]
        ];
        return json_encode(['inline_keyboard'=>normalizeKeyboard($rows)], 488);
    }
    $res = $stmt->get_result();
    $stmt->close();
    if(!$res){
        $rows = [
            [[ 'text'=>'چیزی پیدا نشد','callback_data'=>'deltach' ]],
            [[ 'text'=>'🔙 بازگشت','callback_data'=>"uConfigs{$userId}_0" ]]
        ];
        return json_encode(['inline_keyboard'=>normalizeKeyboard($rows)], 488);
    }

    $rows = [];
    $items = [];
    while($row = $res->fetch_assoc()){
        $oid = (int)$row['id'];
        $amount = isset($row['amount']) ? number_format((int)$row['amount']) . "ت" : "";
        $remark = trim((string)($row['remark'] ?? ''));
        if($remark === '') $remark = "اشتراک #{$oid}";
        $text = "#{$oid} | {$remark}";
        if($amount !== '') $text .= " | {$amount}";
        if(function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > 55){
            $text = mb_substr($text, 0, 52, 'UTF-8') . '...';
        }elseif(strlen($text) > 90){
            $text = substr($text, 0, 87) . '...';
        }
        $items[] = ['text'=>$text,'callback_data'=>"userOrderDetails{$oid}_0"];
    }
    if(count($items)==0){
        $rows[] = [[ 'text'=>"چیزی پیدا نشد",'callback_data'=>"deltach" ]];
    } else {
        $rows = array_merge($rows, array_chunk($items, 2));
    }
    $rows[] = [[ 'text'=>"📄 فایل", 'callback_data'=>"uConfigsFile{$userId}" ]];
    $rows[] = [[ 'text'=>"🔙 بازگشت",'callback_data'=>"uConfigs{$userId}_0" ]];
    return json_encode(['inline_keyboard'=>normalizeKeyboard($rows)], 488);
}

function setSettings($field, $value){
    global $connection, $botState;
    $botState[$field]= $value;
    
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
}
function getRejectedAgentList(){
    global $connection, $mainValues, $buttonValues, $isChildBot;
    
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `is_agent` = 2");
    $stmt->execute();
    $list = $stmt->get_result();
    $stmt->close();
    
    if($list->num_rows>0){
        $keys = array();
        $keys[] = [['text'=>"آزاد ساختن",'callback_data'=>"deltach"],['text'=>"اسم کاربر",'callback_data'=>'deltach'],['text'=>"آیدی عددی",'callback_data'=>"deltach"]];
        while($row = $list->fetch_assoc()){
            $userId = $row['userid'];
            
            $userDetail = bot('getChat',['chat_id'=>$userId])->result;
            $fullName = $userDetail->first_name . " " . $userDetail->last_name;
            
            $keys[] = [['text'=>"✅",'callback_data'=>"releaseRejectedAgent" . $userId],['text'=>$fullName,'callback_data'=>"deltach"],['text'=>$userId,'callback_data'=>"deltach"]];
        }
        $keys[] = [['text'=>$buttonValues['back_button'],'callback_data'=>"managePanel"]];
        return json_encode(['inline_keyboard'=>$keys]);
    }else return null;
}
function getAgentDetails($userId){
    global $connection, $mainVAlues, $buttonValues;
    
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ? AND `is_agent` = 1");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $agentDetail = $stmt->get_result();
    $stmt->close();


    $today = strtotime("today");
    $yesterday = strtotime("yesterday");
    $lastWeek = strtotime("last week");
    $lastMonth = strtotime("last month");

    $stmt = $connection->prepare("SELECT COUNT(`id`) AS `count`, SUM(`amount`) AS `total` FROM `orders_list` WHERE `date` >= ? AND `agent_bought` = 1 AND `userid` = ?");
    
    $stmt->bind_param("ii", $today, $userId);
    $stmt->execute();
    $todayIncome = $stmt->get_result()->fetch_assoc();
    
    $stmt->bind_param("ii", $yesterday, $userId);
    $stmt->execute();
    $yesterdayIncome = $stmt->get_result()->fetch_assoc();
    
    $stmt->bind_param("ii", $lastWeek, $userId);
    $stmt->execute();
    $lastWeekIncome = $stmt->get_result()->fetch_assoc();
    
    $stmt->bind_param("ii", $lastMonth, $userId);
    $stmt->execute();
    $lastMonthIncome = $stmt->get_result()->fetch_assoc();
    
    $stmt->close();
    
    
    return json_encode(['inline_keyboard'=>[
        [
            ['text'=>"(" . $todayIncome['count'] . ") " . number_format($todayIncome['total']),'callback_data'=>'deltach'],
            ['text'=>"درآمد امروز",'callback_data'=>'deltach']
            ],
        [
            ['text'=>"(" . $yesterdayIncome['count'] . ") " . number_format($yesterdayIncome['total']),'callback_data'=>"deltach"],
            ['text'=>"درآمد دیروز",'callback_data'=>"deltach"]
            ],
        [
            ['text'=>"(" . $lastWeekIncome['count'] . ") " . number_format($lastWeekIncome['total']),'callback_data'=>"deltach"],
            ['text'=>"درآمد یک هفته",'callback_data'=>"deltach"]
            ],
        [
            ['text'=>"(" . $lastMonthIncome['count'] . ") " . number_format($lastMonthIncome['total']),'callback_data'=>"deltach"],
            ['text'=>"درآمد یک ماه",'callback_data'=>"deltach"]
            ],
        [['text' => $buttonValues['back_button'], 'callback_data' => "agentsList"]]
        ]]);
}
function checkSpam(){
    global $connection, $from_id, $userInfo, $admin;
    
    if($userInfo != null && $from_id != $admin){
        $spamInfo = json_decode($userInfo['spam_info'],true)??array();
        $spamDate = $spamInfo['date'];
        if(isset($spamInfo['banned'])){
            if(time() <= $spamInfo['banned']) return $spamInfo['banned'];
        }
        
        if(time() <= $spamDate) $spamInfo['count'] += 1;
        else{
            $spamInfo['count'] = 1;
            $spamInfo['date'] = strtotime("+1 minute");
        }
        if($spamInfo['count'] >= 50){
            $spamInfo['banned'] = strtotime("+1 day");
        }
        $spamInfo = json_encode($spamInfo);
        
        $stmt = $connection->prepare("UPDATE `users` SET `spam_info` = ? WHERE `userid` = ?");
        $stmt->bind_param("si", $spamInfo, $from_id);
        $stmt->execute();
        $stmt->close();
    }else return null;
}
function getAgentsList($offset = 0){
    global $connection, $mainValues, $buttonValues, $isChildBot;
    $limit = 15;
    
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `is_agent` = 1 LIMIT ? OFFSET ?");
    $stmt->bind_param('ii', $limit, $offset);
    $stmt->execute();
    $agentList = $stmt->get_result();
    $stmt->close();
    
    $keys = array();
    if($agentList->num_rows == 0 && $offset == 0) return null;
    
    $keys[] = [['text'=>"حذف",'callback_data'=>"deltach"],['text'=>"درصد تخفیف",'callback_data'=>"deltach"],['text'=>"تاریخ نمایندگی",'callback_data'=>"deltach"],['text'=>"اسم نماینده",'callback_data'=>"deltach"],['text'=>"آیدی عددی",'callback_data'=>"deltach"]];
    if($agentList->num_rows > 0){
        while($row = $agentList->fetch_assoc()){
            $userId = $row['userid'];
            
            $userDetail = bot('getChat',['chat_id'=>$userId])->result;
            $userUserName = $userDetail->username;
            $fullName = $userDetail->first_name . " " . $userDetail->last_name;
            $joinedDate = jdate("Y-m-d H:i",$row['agent_date']);

            $keys[] = [['text'=>"❌",'callback_data'=>"removeAgent" . $userId],['text'=>"⚙️",'callback_data'=>"agentPercentDetails" . $userId],['text'=>$joinedDate,'callback_data'=>"deltach"],['text'=>$fullName,'callback_data'=>"agentDetails" . $userId],['text'=>$userId,'callback_data'=>"agentDetails" . $userId]];
        }
    }
    if($offset == 0 && $limit <= $agentList->num_rows)
        $keys[] = [
            ['text'=>" »» صفحه بعدی »»",'callback_data'=>"nextAgentList" . ($offset + $limit)]
            ];
    elseif($limit <= $agentList->num_rows)
        $keys[] = [
            ['text'=>" »» صفحه بعدی »»",'callback_data'=>"nextAgentList" . ($offset + $limit)],
            ['text'=>" «« صفحه قبلی ««",'callback_data'=>"nextAgentList" . ($offset - $limit)]
            ];
    elseif($offset != 0)
        $keys[] = [
            ['text'=>" «« صفحه قبلی ««",'callback_data'=>"nextAgentList" . ($offset - $limit)]
            ];
            
    $keys[] = [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]];
    return json_encode(['inline_keyboard'=>$keys]);
}
function getAgentDiscounts($agentId){
    global $connection, $mainValues, $buttonValues, $botState;
    
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `is_agent` = 1 AND `userid` = ?");
    $stmt->bind_param("i", $agentId);
    $stmt->execute();
    $agentInfo = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $keys = array();
    
    $discounts = json_decode($agentInfo['discount_percent'],true);

    $normal = $discounts['normal'];
    $keys[] = [['text'=>" ",'callback_data'=>"deltach"],
    ['text'=>$normal . "%",'callback_data'=>"editAgentDiscountNormal" . $agentId . "_0"],
    ['text'=>"عمومی",'callback_data'=>"deltach"]];            
    
    if($botState['agencyPlanDiscount']=="on"){
        foreach($discounts['plans'] as $planId=>$discount){
            $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ?");
            $stmt->bind_param('i', $planId);
            $stmt->execute();
            $info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `id` = ?");
            $stmt->bind_param("i", $info['catid']);
            $stmt->execute();
            $catInfo = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            $keys[] = [['text'=>"❌",'callback_data'=>"removePercentOfAgentPlan" . $agentId . "_" . $planId],
            ['text'=>$discount . "%",'callback_data'=>"editAgentDiscountPlan" . $agentId . "_" . $planId],
            ['text'=>$info['title'] . " " . $catInfo['title'],'callback_data'=>"deltach"]];            
        }
    }else{
        foreach($discounts['servers'] as $serverId=>$discount){
            $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id` = ?");
            $stmt->bind_param('i', $serverId);
            $stmt->execute();
            $info = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            $keys[] = [['text'=>"❌",'callback_data'=>"removePercentOfAgentServer" . $agentId . "_" . $serverId],
            ['text'=>$discount . "%",'callback_data'=>"editAgentDiscountServer" . $agentId . "_" . $serverId],
            ['text'=>$info['title'],'callback_data'=>"deltach"]];            
        }                
    }
    if($botState['agencyPlanDiscount']=="on")$keys[] = [['text' => "افزودن تخفیف پلن", 'callback_data' => "addDiscountPlanAgent" . $agentId]];
    else $keys[] = [['text' => "افزودن تخفیف سرور", 'callback_data' => "addDiscountServerAgent" . $agentId]];
    $keys[] = [['text' => $buttonValues['back_button'], 'callback_data' => "agentsList"]];
    return json_encode(['inline_keyboard'=>$keys]);
}
function NOWPayments($method, $endpoint, $datas = []){
    global $paymentKeys;

    $base_url = 'https://api.nowpayments.io/v1/';

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 1);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

    switch ($method) {
        case 'GET':
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['X-API-KEY: ' . $paymentKeys['nowpayment']]);
            if(!empty($datas)) {
                if(is_array($datas)) {
                    $parameters = http_build_query($datas);
                    curl_setopt($ch, CURLOPT_URL, $base_url . $endpoint . '?' . $parameters);
                } else {
                    if($endpoint == 'payment') curl_setopt($ch, CURLOPT_URL,$base_url . $endpoint . '/' . $datas);
                }
            } else {
                curl_setopt($ch, CURLOPT_URL, $base_url . $endpoint);
            }
            break;

        case 'POST':
            $datas = json_encode($datas);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['X-API-KEY: ' . $paymentKeys['nowpayment'], 'Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $datas);
            curl_setopt($ch, CURLOPT_URL, $base_url . $endpoint);
            break;

        default:
            break;
    }

    $res = curl_exec($ch);
    
    if(curl_error($ch)) var_dump(curl_error($ch));
    else return json_decode($res);
}
function getServerConfigKeys($serverId,$offset = 0){
    global $connection, $mainValues, $buttonValues, $isChildBot;
    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
    $stmt->bind_param("i", $serverId);
    $stmt->execute();
    $cats= $stmt->get_result();
    $stmt->close();
    
    $cty = $cats->fetch_assoc();
    $id = $cty['id'];
    $cname = $cty['title'];
    $flagdelta = $cty['flag'];
    $remarkdelta = $cty['remark'];
    $ucount = $cty['ucount'];
    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $serverConfig= $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $reality = $serverConfig['reality']=="true"?$buttonValues['active']:$buttonValues['deactive'];
    $panelUrl = $serverConfig['panel_url'];
    $subBaseUrl = !empty($serverConfig['sub_base_url']) ? xuiNormalizeSubBaseUrl($serverConfig['sub_base_url']) : 'از روی آدرس پنل';
    $sni = !empty($serverConfig['sni'])?$serverConfig['sni']:" ";
    $headerType = !empty($serverConfig['header_type'])?$serverConfig['header_type']:" ";
    $requestHeader = !empty($serverConfig['request_header'])?$serverConfig['request_header']:" ";
    $responseHeader = !empty($serverConfig['response_header'])?$serverConfig['response_header']:" ";
    $security = !empty($serverConfig['security'])?$serverConfig['security']:" ";
    $portType = $serverConfig['port_type']=="auto"?"خودکار":"تصادفی";
    $serverType = " ";
    switch ($serverConfig['type']){
        case "sanaei":
            $serverType = "سنایی";
            break;
        case "alireza":
            $serverType = "علیرضا";
            break;
        case "normal":
            $serverType = "ساده";
            break;
        case "marzban":
            $serverType = "مرزبان";
            break;
        case "pasarguard":
            $serverType = "پاسارگارد";
            break;
    }
    return json_encode(['inline_keyboard'=>array_merge([
        [
            ['text'=>$panelUrl,'callback_data'=>"deltach"],
            ],
        [
            ['text'=>$cname,'callback_data'=>"editServerName$id"],
            ['text'=>"❕نام سرور",'callback_data'=>"deltach"]
            ],
        [
            ['text'=>$subBaseUrl,'callback_data'=>"editsServersub_base_url$id"],
            ['text'=>"🌐 دامنه ساب پنل",'callback_data'=>"deltach"]
            ],
        [
            ['text'=>$flagdelta,'callback_data'=>"editServerFlag$id"],
            ['text'=>"🚩 پرچم سرور",'callback_data'=>"deltach"]
            ],
        [
            ['text'=>$remarkdelta,'callback_data'=>"editServerRemark$id"],
            ['text'=>"📣 ریمارک سرور",'callback_data'=>"deltach"]
            ],
        [
            ['text'=>$serverType??" ",'callback_data'=>"changeServerType$id"],
            ['text'=>"نوعیت سرور",'callback_data'=>"deltach"]
            ],
        [
            ['text'=>$ucount,'callback_data'=>"editServerMax$id"],
            ['text'=>"ظرفیت سرور",'callback_data'=>"deltach"]
            ]
            ],
            (($serverConfig['type'] != "marzban" && $serverConfig['type'] != "pasarguard")?[
        [
            ['text'=>$portType,'callback_data'=>"changePortType$id"],
            ['text'=>"نوعیت پورت",'callback_data'=>"deltach"]
            ],
        [
            ['text'=>$sni,'callback_data'=>"editsServersni$id"],
            ['text'=>"sni",'callback_data'=>"deltach"],
            ],
        [
            ['text'=>$headerType,'callback_data'=>"editsServerheader_type$id"],
            ['text'=>"header type",'callback_data'=>"deltach"],
            ],
        [
            ['text'=>$requestHeader,'callback_data'=>"editsServerrequest_header$id"],
            ['text'=>"request header",'callback_data'=>"deltach"],
            ],
        [
            ['text'=>$responseHeader,'callback_data'=>"editsServerresponse_header$id"],
            ['text'=>"response header",'callback_data'=>"deltach"],
            ],
        [
            ['text'=>$security,'callback_data'=>"editsServersecurity$id"],
            ['text'=>"security",'callback_data'=>"deltach"],
            ],
        (($serverConfig['type'] == "sanaei" || $serverConfig['type'] == "alireza")?
        [
            ['text'=>$reality,'callback_data'=>"changeRealityState$id"],
            ['text'=>"reality",'callback_data'=>"deltach"],
            ]:[]),
        [
            ['text'=>"♻️ تغییر آیپی های سرور",'callback_data'=>"changesServerIp$id"],
            ],
        [
            ['text'=>"♻️ تغییر security setting",'callback_data'=>"editsServertlsSettings$id"],
            ]
            ]:[]),[
        [
            ['text'=>"🔅تغییر اطلاعات ورود",'callback_data'=>"changesServerLoginInfo$id"],
            ],
        [
            ['text'=>"✂️ حذف سرور",'callback_data'=>"deltadeleteserver$id"],
            ],
        [['text' => $buttonValues['back_button'], 'callback_data' => "nextServerPage" . $offset]]
        ])]);
}
function getServerListKeys($offset = 0){
    global $connection, $mainValues, $buttonValues, $isChildBot;
    
    $limit = 15;
    
    $stmt = $connection->prepare("SELECT * FROM `server_info` WHERE `active`=1 LIMIT ? OFFSET ?");
    $stmt->bind_param('ii', $limit, $offset);
    $stmt->execute();
    $cats= $stmt->get_result();
    $stmt->close();


    $keys = array();
    $keys[] = [['text'=>"وضعیت",'callback_data'=>"deltach"],['text'=>"تنظیمات",'callback_data'=>"deltach"],['text'=>"نوعیت",'callback_data'=>"deltach"],['text'=>"سرور",'callback_data'=>"deltach"]];
    if($cats->num_rows == 0){
        $keys[] = [['text'=>"سروری یافت نشد",'callback_data'=>"deltach"]];
    }else {
        while($cty = $cats->fetch_assoc()){
            $id = $cty['id'];
            $cname = $cty['title'];
            $flagdelta = $cty['flag'];
            $remarkdelta = $cty['remark'];
            $state = $cty['state'] == "1"?$buttonValues['active']:$buttonValues['deactive'];
            $ucount = $cty['ucount'];
            $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $serverTypeInfo= $stmt->get_result()->fetch_assoc();
            $stmt->close(); 
            $portType = $serverTypeInfo['port_type']=="auto"?"خودکار":"تصادفی";
            $serverType = " ";
            switch ($serverTypeInfo['type']){
                case "sanaei":
                    $serverType = "سنایی";
                    break;
                case "alireza":
                    $serverType = "علیرضا";
                    break;
                case "normal":
                    $serverType = "ساده";
                    break;
                case "marzban":
                    $serverType = "مرزبان";
                    break;
                case "pasarguard":
                    $serverType = "پاسارگارد";
                    break;
            }
            $keys[] = [['text'=>$state,'callback_data'=>'toggleServerState' . $id . "_" . $offset],['text'=>"⚙️",'callback_data'=>"showServerSettings" . $id . "_" . $offset],['text'=>$serverType??" ",'callback_data'=>"deltach"],['text'=>$cname,'callback_data'=>"deltach"]];
        } 
    }
    if($offset == 0 && $cats->num_rows >= $limit){
        $keys[] = [['text'=>" »» صفحه بعدی »»",'callback_data'=>"nextServerPage" . ($offset + $limit)]];
    }
    elseif($cats->num_rows >= $limit){
        $keys[] = [
            ['text'=>" »» صفحه بعدی »»",'callback_data'=>"nextServerPage" . ($offset + $limit)],
            ['text'=>" «« صفحه قبلی ««",'callback_data'=>"nextServerPage" . ($offset - $limit)]
            ];
    }
    elseif($offset != 0){
        $keys[] = [['text'=>" «« صفحه قبلی ««",'callback_data'=>"nextServerPage" . ($offset - $limit)]];
    }
    $keys[] = [
        ['text'=>'➕ ثبت سرور xui','callback_data'=>"addNewServer"],
        ['text'=>"➕ ثبت سرور مرزبان",'callback_data'=>"addNewMarzbanPanel"],
        ['text'=>"➕ ثبت پنل پاسارگارد",'callback_data'=>"addNewPasarguardPanel"]
        ];
    $keys[] = [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]];
    return json_encode(['inline_keyboard'=>$keys]);
}
function getCategoriesKeys($offset = 0){
    $limit = 15;
    
    global $connection, $mainValues, $buttonValues, $isChildBot;
    $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `active`=1 AND `parent`=0 LIMIT ? OFFSET ?");
    $stmt->bind_param('ii', $limit, $offset);
    $stmt->execute();
    $cats = $stmt->get_result();
    $stmt->close();


    $keys = array();
    $keys[] = [['text'=>"حذف",'callback_data'=>"deltach"],['text'=>"اسم دسته",'callback_data'=>"deltach"]];
    if($cats->num_rows == 0){
        $keys[] = [['text'=>"دسته بندی یافت نشد",'callback_data'=>"deltach"]];
    }else {
        while($cty = $cats->fetch_assoc()){
            $id = $cty['id'];
            $cname = $cty['title'];
            $keys[] = [['text'=>"❌",'callback_data'=>"deltacategorydelete$id" . "_" . $offset],['text'=>$cname,'callback_data'=>"deltacategoryedit$id" . "_" . $offset]];
        }
    }
    
    if($offset == 0 && $cats->num_rows >= $limit){
        $keys[] = [['text'=>" »» صفحه بعدی »»",'callback_data'=>"nextCategoryPage" . ($offset + $limit)]];
    }
    elseif($cats->num_rows >= $limit){
        $keys[] = [
            ['text'=>" »» صفحه بعدی »»",'callback_data'=>"nextCategoryPage" . ($offset + $limit)],
            ['text'=>" «« صفحه قبلی ««",'callback_data'=>"nextCategoryPage" . ($offset - $limit)]
            ];
    }
    elseif($offset != 0){
        $keys[] = [['text'=>" «« صفحه قبلی ««",'callback_data'=>"nextCategoryPage" . ($offset - $limit)]];
    }
    
    $keys[] = [['text'=>'➕ افزودن دسته جدید','callback_data'=>"addNewCategory"]];
    $keys[] = [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]];
    return json_encode(['inline_keyboard'=>$keys]);
}
function getGateWaysKeys(){
    global $connection, $mainValues, $buttonValues, $isChildBot;
    
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'BOT_STATES'");
    $stmt->execute();
    $botState = $stmt->get_result()->fetch_assoc()['value'];
    if(!is_null($botState)) $botState = json_decode($botState,true);
    else $botState = array();
    $stmt->close();
    
    $cartToCartState = $botState['cartToCartState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $walletState = $botState['walletState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $sellState = $botState['sellState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $weSwapState = $botState['weSwapState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $robotState = $botState['botState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $nowPaymentWallet = $botState['nowPaymentWallet']=="on"?$buttonValues['on']:$buttonValues['off'];
    $nowPaymentOther = $botState['nowPaymentOther']=="on"?$buttonValues['on']:$buttonValues['off'];
    $tronWallet = $botState['tronWallet']=="on"?$buttonValues['on']:$buttonValues['off'];
    $usdtState = (($botState['usdtState'] ?? 'off')=="on")?$buttonValues['on']:$buttonValues['off'];
    $zarinpal = $botState['zarinpal']=="on"?$buttonValues['on']:$buttonValues['off'];
    $nextpay = $botState['nextpay']=="on"?$buttonValues['on']:$buttonValues['off'];
    $rewaredChannel = $botState['rewardChannel']??" ";
    $lockChannel = $botState['lockChannel']??" ";

    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'PAYMENT_KEYS'");
    $stmt->execute();
    $paymentKeys = $stmt->get_result()->fetch_assoc()['value'];
    if(!is_null($paymentKeys)) $paymentKeys = json_decode($paymentKeys,true);
    else $paymentKeys = array();
    $stmt->close();
    return json_encode(['inline_keyboard'=>[
        [
            ['text'=>'💳 مدیریت کارت‌های کارت‌به‌کارت ('.(function_exists('deltaCardPoolCount')?deltaCardPoolCount():0).'/۱۰)','callback_data'=>'deltaCardMenu']
        ],
        [
            ['text'=>(!empty($paymentKeys['nowpayment'])?$paymentKeys['nowpayment']:" "),'callback_data'=>"changePaymentKeysnowpayment"],
            ['text'=>"کد درگاه nowPayment",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>(!empty($paymentKeys['zarinpal'])?$paymentKeys['zarinpal']:" "),'callback_data'=>"changePaymentKeyszarinpal"],
            ['text'=>"کد درگاه زرین پال",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>(!empty($paymentKeys['nextpay'])?$paymentKeys['nextpay']:" "),'callback_data'=>"changePaymentKeysnextpay"],
            ['text'=>"کد درگاه نکست پی",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>(!empty($paymentKeys['tronwallet'])?$paymentKeys['tronwallet']:" "),'callback_data'=>"changePaymentKeystronwallet"],
            ['text'=>"آدرس والت ترون",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>(!empty($paymentKeys['usdtwallet'])?$paymentKeys['usdtwallet']:" "),'callback_data'=>"changePaymentKeysusdtwallet"],
            ['text'=>"آدرس USDT BEP20",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$weSwapState,'callback_data'=>"changeGateWaysweSwapState"],
            ['text'=>"درگاه وی سواپ",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$cartToCartState,'callback_data'=>"changeGateWayscartToCartState"],
            ['text'=>"کارت به کارت",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$nextpay,'callback_data'=>"changeGateWaysnextpay"],
            ['text'=>"درگاه نکست پی",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$zarinpal,'callback_data'=>"changeGateWayszarinpal"],
            ['text'=>"درگاه زرین پال",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$nowPaymentWallet,'callback_data'=>"changeGateWaysnowPaymentWallet"],
            ['text'=>"درگاه NowPayment کیف پول",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$nowPaymentOther,'callback_data'=>"changeGateWaysnowPaymentOther"],
            ['text'=>"درگاه NowPayment سایر",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$tronWallet,'callback_data'=>"changeGateWaystronWallet"],
            ['text'=>"درگاه ترون",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$usdtState,'callback_data'=>"changeGateWaysusdtState"],
            ['text'=>"درگاه تتر USDT (BEP20)",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$walletState,'callback_data'=>"changeGateWayswalletState"],
            ['text'=>"کیف پول",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$rewaredChannel,'callback_data'=>'editRewardChannel'],
            ['text'=>"کانال گزارش درآمد",'callback_data'=>'deltach']
            ],
        [
            ['text'=>$lockChannel,'callback_data'=>'editLockChannel'],
            ['text'=>"کانال قفل",'callback_data'=>'deltach']
            ],
        [['text'=>$buttonValues['back_button'],'callback_data'=>"managePanel"]]
        ]]);

}
function getBotSettingKeys(){
    global $connection, $mainValues, $buttonValues, $isChildBot;
    
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'BOT_STATES'");
    $stmt->execute();
    $botState = $stmt->get_result()->fetch_assoc()['value'];
    if(!is_null($botState)) $botState = json_decode($botState,true);
    else $botState = array();
    $stmt->close();

    $changeProtocole = $botState['changeProtocolState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $renewAccount = $botState['renewAccountState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $plandelkhahwiz = $botState['plandelkhahState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $switchLocation = $botState['switchLocationState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $increaseTime = $botState['increaseTimeState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $increaseVolume = $botState['increaseVolumeState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $subLink = ($botState['subLinkState']??'on')=="on"?$buttonValues['on']:$buttonValues['off'];
    $volumeWeb = ($botState['volumeWebState']??'on')=="on"?$buttonValues['on']:$buttonValues['off'];
    $configLink = $botState['configLinkState']=="off"?$buttonValues['off']:$buttonValues['on'];
    $renewConfigLink = $botState['renewConfigLinkState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $updateConfigLink = $botState['updateConfigLinkState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $individualExistence = $botState['individualExistence']=="on"?$buttonValues['on']:$buttonValues['off'];
    $sharedExistence = $botState['sharedExistence']=="on"?$buttonValues['on']:$buttonValues['off'];
    $serviceStatusButtonState = (($botState['serviceStatusButtonState'] ?? 'on') === 'on')?$buttonValues['on']:$buttonValues['off'];
    $testAccount = $botState['testAccount']=="on"?$buttonValues['on']:$buttonValues['off'];
    $agency = $botState['agencyState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $agencyPlanDiscount = $botState['agencyPlanDiscount']=="on"?$buttonValues['plan_discount']:$buttonValues['server_discount'];
    $qrConfig = $botState['qrConfigState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $qrSub = $botState['qrSubState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $cloudVpsPanel = (($botState['cloudVpsPanelState'] ?? 'on')=='on')?$buttonValues['on']:$buttonValues['off'];
    $myResellerBotsButton = (($botState['myResellerBotsButtonState'] ?? 'on')=='on')?$buttonValues['on']:$buttonValues['off'];
    $resellerBotsButton = (($botState['resellerBotsButtonState'] ?? 'on')=='on')?$buttonValues['on']:$buttonValues['off'];
    $groupBuyState = (($botState['groupBuyState'] ?? 'off')=='on')?$buttonValues['on']:$buttonValues['off'];
    $rebuyLastServiceState = (($botState['rebuyLastServiceState'] ?? 'off')=='on')?$buttonValues['on']:$buttonValues['off'];
    $adminApprovalState = (($botState['adminApprovalState'] ?? 'off')=='on')?$buttonValues['on']:$buttonValues['off'];
    $forceJoinState = (($botState['forceJoinState'] ?? 'on')=='on')?$buttonValues['on']:$buttonValues['off'];
    $serviceTransferState = (($botState['serviceTransferState'] ?? 'on')=='on')?$buttonValues['on']:$buttonValues['off'];
    $pgExpiryAlertsState = (($botState['pgExpiryAlertsState'] ?? 'on')=='on')?$buttonValues['on']:$buttonValues['off'];
    $phoneRegistrationState = (($botState['phoneRegistrationState'] ?? 'off')==='on')?$buttonValues['on']:$buttonValues['off'];
    
    $requirePhone = $botState['requirePhone']=="on"?$buttonValues['on']:$buttonValues['off'];
    $requireIranPhone = $botState['requireIranPhone']=="on"?$buttonValues['on']:$buttonValues['off'];
    $sellState = $botState['sellState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $robotState = $botState['botState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $searchState = $botState['searchState']=="on"?$buttonValues['on']:$buttonValues['off'];
    $inviteBtn = (($botState['inviteButton']??'on')=='on')?$buttonValues['on']:$buttonValues['off'];
    $updateConnectionState = $botState['updateConnectionState']=="robot"?"از روی ربات":"از روی سایت";
    $rewaredTime = ($botState['rewaredTime']??0) . " ساعت";
    switch($botState['remark']){
        case "digits":
            $remarkType = "عدد رندم 5 حرفی";
            break;
        case "manual":
            $remarkType = "توسط کاربر";
            break;
        default:
            $remarkType = "آیدی و عدد رندوم";
            break;
    }
    
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` = 'PAYMENT_KEYS'");
    $stmt->execute();
    $paymentKeys = $stmt->get_result()->fetch_assoc()['value'];
    if(!is_null($paymentKeys)) $paymentKeys = json_decode($paymentKeys,true);
    else $paymentKeys = array();
    $stmt->close();
    return json_encode(['inline_keyboard'=>[
        [
            ['text'=>"🎒 تنظیمات کمپین خیریه",'callback_data'=>"charityAdminSettings"]
            ],
        [
            ['text'=>"🎗 بنر بازاریابی 🎗",'callback_data'=>"inviteSetting"]
            ],
        [
            ['text'=>$phoneRegistrationState,'callback_data'=>'phoneRegToggle'],
            ['text'=>'📱 ثبت شماره / تنظیم متن‌ها','callback_data'=>'phoneRegSettings']
        ],
        [
            ['text'=> $inviteBtn,'callback_data'=>"toggleInviteButton"],
            ['text'=>"زیرمجموعه گیری",'callback_data'=>"deltach"]
            ],
        [
            ['text'=> $updateConnectionState,'callback_data'=>"changeUpdateConfigLinkState"],
            ['text'=>"آپدیت کانفیگ",'callback_data'=>"deltach"]
            ],
        [
            ['text'=> $agency,'callback_data'=>"changeBotagencyState"],
            ['text'=>"نمایندگی",'callback_data'=>"deltach"]
            ],
        [
            ['text'=> $agencyPlanDiscount,'callback_data'=>"changeBotagencyPlanDiscount"],
            ['text'=>"نوع تخفیف نمایندگی",'callback_data'=>"deltach"]
            ],
        [
            ['text'=>$individualExistence,'callback_data'=>"changeBotindividualExistence"],
            ['text'=>"موجودی اختصاصی",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$sharedExistence,'callback_data'=>"changeBotsharedExistence"],
            ['text'=>"موجودی اشتراکی",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$serviceStatusButtonState,'callback_data'=>"changeBotserviceStatusButtonState"],
            ['text'=>"نمایش دکمه وضعیت سرویس",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$testAccount,'callback_data'=>"changeBottestAccount"],
            ['text'=>"اکانت تست",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$changeProtocole,'callback_data'=>"changeBotchangeProtocolState"],
            ['text'=>"تغییر پروتکل",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$renewAccount,'callback_data'=>"changeBotrenewAccountState"],
            ['text'=>"تمدید سرویس",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$plandelkhahwiz,'callback_data'=>"changeBotplandelkhahState"],
            ['text'=>"پلن دلخواه",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$switchLocation,'callback_data'=>"changeBotswitchLocationState"],
            ['text'=>"تغییر لوکیشن",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$increaseTime,'callback_data'=>"changeBotincreaseTimeState"],
            ['text'=>"افزایش زمان",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$increaseVolume,'callback_data'=>"changeBotincreaseVolumeState"],
            ['text'=>"افزایش حجم",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$requirePhone,'callback_data'=>"changeBotrequirePhone"],
            ['text'=>"تأیید شماره",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$requireIranPhone,'callback_data'=>"changeBotrequireIranPhone"],
            ['text'=>"تأیید شماره ایرانی",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$sellState,'callback_data'=>"changeBotsellState"],
            ['text'=>"فروش",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$serviceTransferState,'callback_data'=>"changeBotserviceTransferState"],
            ['text'=>"انتقال سرویس",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$forceJoinState,'callback_data'=>"changeBotforceJoinState"],
            ['text'=>"جوین اجباری",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$robotState,'callback_data'=>"changeBotbotState"],
            ['text'=>"وضعیت ربات",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$subLink,'callback_data'=>"changeBotsubLinkState"],
            ['text'=>"ساب پنل",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$volumeWeb,'callback_data'=>"changeBotvolumeWebState"],
            ['text'=>"Volume web",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$configLink,'callback_data'=>"changeBotconfigLinkState"],
            ['text'=>"لینک کانفیگ",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$searchState,'callback_data'=>"changeBotsearchState"],
            ['text'=>"مشخصات کانفیگ",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$renewConfigLink,'callback_data'=>"changeBotrenewConfigLinkState"],
            ['text'=>"دریافت لینک جدید",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$updateConfigLink,'callback_data'=>"changeBotupdateConfigLinkState"],
            ['text'=>"بروز رسانی لینک",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$qrConfig,'callback_data'=>"changeBotqrConfigState"],
            ['text'=>"کیو آر کد کانفیگ",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$qrSub,'callback_data'=>"changeBotqrSubState"],
            ['text'=>"کیو آر ساب پنل",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$remarkType,'callback_data'=>"changeConfigRemarkType"],
            ['text'=>"نوع ریمارک",'callback_data'=>"deltach"]
        ],
        [
            ['text'=>$rewaredTime,'callback_data'=>'editRewaredTime'],
            ['text'=>"ارسال گزارش درآمد", 'callback_data'=>'deltach']
            ],
        [
            ['text'=>$botState['cartToCartAutoAcceptState']=="on"?$buttonValues['on']:$buttonValues['off'],'callback_data'=>"changeBotcartToCartAutoAcceptState"],
            ['text'=>"تأیید خودکار کارت به کارت",'callback_data'=>"deltach"]
        ],
        (empty($isChildBot)?[
            ['text'=>(($botState['cartToCartSmsAcceptState']??'off')==='on'?$buttonValues['on']:$buttonValues['off']),'callback_data'=>'changeBotcartToCartSmsAcceptState'],
            ['text'=>'تأیید پیامکی','callback_data'=>'deltach']
        ]:[]),
        (empty($isChildBot)?[
            ['text'=>'📲 مدیریت تأیید پیامکی','callback_data'=>'smsReviewHome']
        ]:[]),
        (empty($isChildBot) && deltaReceiptApprovalMode($botState)==='sms'?[
            ['text'=>'📲 پیامک سرشماره مجاز و مبلغ دقیق فاکتور','callback_data'=>'deltach']
        ]:[]),
        ($botState['cartToCartAutoAcceptState']=="on"?[
            ['text'=>($botState['cartToCartAutoAcceptType'] == "0"?"نماینده":($botState['cartToCartAutoAcceptType'] == "1"?"کاربر":"همه")),'callback_data'=>"changeBotcartToCartAutoAcceptType"],
            ['text'=>"نوع تأیید",'callback_data'=>"deltach"]
        ]:[]),
        ($botState['cartToCartAutoAcceptState']=="on"?[
            ['text'=>($botState['cartToCartAutoAcceptTime']??"10") . " دقیقه",'callback_data'=>"editcartToCartAutoAcceptTime"],
            ['text'=>"زمان تأیید خودکار ",'callback_data'=>"deltach"]
        ]:[]),
        [
            ['text'=>'🔄 ریست مبدأ رسیدها','callback_data'=>'deltaAutoApproveReset'],
            ['text'=>'فقط رسیدهای جدید خودکار شوند','callback_data'=>'deltach']
        ],
        [
            ['text'=>(($botState['pendingOrdersState'] ?? 'off')==='on'?$buttonValues['on']:$buttonValues['off']),'callback_data'=>'changeBotpendingOrdersState'],
            ['text'=>'سفارش‌های در حال انتظار','callback_data'=>'deltach']
        ],
        (empty($isChildBot)?[
            ['text'=>(($botState['deltaAppMenuState']??'on')==='on'?$buttonValues['on']:$buttonValues['off']),'callback_data'=>'changeBotdeltaAppMenuState'],
            ['text'=>'📱 برنامه دلتا','callback_data'=>'deltach']
        ]:[]),
        (empty($isChildBot)?[
            ['text'=>$myResellerBotsButton,'callback_data'=>'changeBotmyResellerBotsButtonState'],
            ['text'=>'ربات های من','callback_data'=>'deltach']
        ]:[]),
        (empty($isChildBot)?[
            ['text'=>$resellerBotsButton,'callback_data'=>'changeBotresellerBotsButtonState'],
            ['text'=>'ربات های نمایندگی','callback_data'=>'deltach']
        ]:[]),
        (empty($isChildBot)?[
            ['text'=>$cloudVpsPanel,'callback_data'=>'changeBotcloudVpsPanelState'],
            ['text'=>'سرور ابری','callback_data'=>'deltach']
        ]:[]),
        [
            ['text'=>$pgExpiryAlertsState,'callback_data'=>'changeBotpgExpiryAlertsState'],
            ['text'=>'گزارش پایان ۳روزه برای همه','callback_data'=>'deltach']
        ],
        [
            ['text'=>$groupBuyState,'callback_data'=>'changeBotgroupBuyState'],
            ['text'=>'خرید گروهی','callback_data'=>'deltach']
        ],
        [
            ['text'=>$rebuyLastServiceState,'callback_data'=>'changeBotrebuyLastServiceState'],
            ['text'=>'خرید مجدد آخرین سرویس','callback_data'=>'deltach']
        ],
        (empty($isChildBot)?[
            ['text'=>$adminApprovalState,'callback_data'=>'changeBotadminApprovalState'],
            ['text'=>'تأیید مدیر برای کاربران','callback_data'=>'deltach']
        ]:[]),
        (empty($isChildBot)?[
            ['text'=>'✅ کاربرهای قبول شده','callback_data'=>'approvalAcceptedUsers'],
            ['text'=>'❌ کاربرهای رد شده','callback_data'=>'approvalRejectedUsers']
        ]:[]),
        [
            ['text'=>'📚 آموزش اتصال','callback_data'=>'tutorialManage']
        ],
        [
            ['text'=>'📲 ثبت برنامه','callback_data'=>'appManage']
        ],
        [['text'=>$buttonValues['back_button'],'callback_data'=>"managePanel"]]
        ]]);

}
function getBotReportKeys(){
    global $connection, $mainValues, $buttonValues, $isChildBot;
    $stmt = $connection->prepare("SELECT * FROM `users`");
    $stmt->execute();
    $allUsers = $stmt->get_result()->num_rows;
    $stmt->close();

    $stmt = $connection->prepare("SELECT * FROM `orders_list`");
    $stmt->execute();
    $allOrders = $stmt->get_result()->num_rows;
    $stmt->close();
    
    $stmt = $connection->prepare("SELECT * FROM `server_config`");
    $stmt->execute();
    $allServers = $stmt->get_result()->num_rows;
    $stmt->close();
    
    $stmt = $connection->prepare("SELECT * FROM `server_categories`");
    $stmt->execute();
    $allCategories = $stmt->get_result()->num_rows;
    $stmt->close();
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans`");
    $stmt->execute();
    $allPlans = $stmt->get_result()->num_rows;
    $stmt->close();
    
    $stmt = $connection->prepare("SELECT SUM(price) as total FROM `pays` WHERE `state` = 'paid' OR `state` = 'approved'");
    $stmt->execute();
    $totalRewards = number_format($stmt->get_result()->fetch_assoc()['total']) . " تومان";
    $stmt->close();
    
    
    $persian = explode("-",jdate("Y-n-1", time()));
    $gregorian = jalali_to_gregorian($persian[0], $persian[1], $persian[2]);
    $date =  $gregorian[0] . "-" . $gregorian[1] . "-" . $gregorian[2];
    $dayTime = strtotime($date);
    $stmt = $connection->prepare("SELECT SUM(price) as total FROM `pays` WHERE `request_date` > ? AND (`state` = 'paid' OR `state` = 'approved')");
    $stmt->bind_param("i", $dayTime);
    $stmt->execute();
    $monthReward = number_format($stmt->get_result()->fetch_assoc()['total']) . " تومان";
    $stmt->close();
    
    $dayTime = strtotime("-" . (date("w")+1) . " days");
    $stmt = $connection->prepare("SELECT SUM(price) as total FROM `pays` WHERE `request_date` > ?  AND (`state` = 'paid' OR `state` = 'approved')");
    $stmt->bind_param("i", $dayTime);
    $stmt->execute();
    $weekReward = number_format($stmt->get_result()->fetch_assoc()['total']) . " تومان";
    $stmt->close();
    
    $dayTime = strtotime("today");
    $stmt = $connection->prepare("SELECT SUM(price) as total FROM `pays` WHERE `request_date` > ? AND (`state` = 'paid' OR `state` = 'approved')");
    $stmt->bind_param("i", $dayTime);
    $stmt->execute();
    $dayReward = number_format($stmt->get_result()->fetch_assoc()['total']) . " تومان";
    $stmt->close();
    
    return json_encode(['inline_keyboard'=>[
        [
            ['text'=>$allUsers,'callback_data'=>'deltach'],
            ['text'=>"تعداد کل کاربران",'callback_data'=>'deltach']
            ],
        [
            ['text'=>$allOrders,'callback_data'=>'deltach'],
            ['text'=>"کل محصولات خریداری شده",'callback_data'=>'deltach']
            ],
        [
            ['text'=>$allServers,'callback_data'=>'deltach'],
            ['text'=>"تعداد سرورها",'callback_data'=>'deltach']
            ],
        [
            ['text'=>$allCategories,'callback_data'=>'deltach'],
            ['text'=>"تعداد دسته ها",'callback_data'=>'deltach']
            ],
        [
            ['text'=>$allPlans,'callback_data'=>'deltach'],
            ['text'=>"تعداد پلن ها",'callback_data'=>'deltach']
            ],
        [
            ['text'=>$totalRewards,'callback_data'=>'deltach'],
            ['text'=>"درآمد کل",'callback_data'=>'deltach']
            ],
        [
            ['text'=>$dayReward,'callback_data'=>'deltach'],
            ['text'=>"درآمد امروز",'callback_data'=>'deltach']
            ],
        [
            ['text'=>$weekReward,'callback_data'=>'deltach'],
            ['text'=>"درآمد هفته",'callback_data'=>'deltach']
            ],
        [
            ['text'=>$monthReward,'callback_data'=>'deltach'],
            ['text'=>"درآمد ماه",'callback_data'=>'deltach']
            ],
        [
            ['text'=>"برگشت به مدیریت",'callback_data'=>'managePanel']
            ]
        ]]);
}
function getAdminsKeys(){
    global $connection, $mainValues, $buttonValues, $admin;
    $keys = [];
    $primary=(int)$admin;
    $keys[]=[[ 'text'=>'👑 مدیر اصلی: '.$primary, 'callback_data'=>'mainAdminInfo' ]];
    $keys[]=[[ 'text'=>'🔄 تغییر مدیر اصلی', 'callback_data'=>'changeMainAdmin' ]];

    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `isAdmin`=1 AND CAST(`userid` AS UNSIGNED)<>? ORDER BY `id` ASC");
    if($stmt){
        $stmt->bind_param('i',$primary);
        $stmt->execute();
        $usersList = $stmt->get_result();
        $stmt->close();
        if($usersList && $usersList->num_rows > 0){
            while($user = $usersList->fetch_assoc()){
                $uid=(int)$user['userid'];
                $label=trim((string)($user['name'] ?? ''));
                if($label==='') $label='ادمین '.$uid;
                $keys[] = [['text'=>'❌','callback_data'=>'delAdmin'.$uid],['text'=>$label.' ('.$uid.')','callback_data'=>'deltach']];
            }
        }else{
            $keys[] = [['text'=>'ادمین فرعی ثبت نشده است','callback_data'=>'deltach']];
        }
    }
    $keys[] = [['text'=>'➕ افزودن ادمین','callback_data'=>'addNewAdmin']];
    $keys[] = [['text'=>$buttonValues['back_button'],'callback_data'=>'managePanel']];
    return json_encode(['inline_keyboard'=>$keys],JSON_UNESCAPED_UNICODE);
}
function getUserInfoKeys($userId, $backCallback = "managePanel"){
    global $connection, $mainValues, $buttonValues, $isChildBot; 
    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid` = ?");
    $stmt->bind_param("i",$userId);
    $stmt->execute();
    $userCount = $stmt->get_result();
    $stmt->close();
    if($userCount->num_rows > 0){
        $userInfos = $userCount->fetch_assoc();
        $userWallet = number_format($userInfos['wallet']) . " تومان";
        
        $stmt = $connection->prepare("SELECT COUNT(amount) as count, SUM(amount) as total FROM `orders_list` WHERE `userid` = ?");
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $info = $stmt->get_result()->fetch_assoc();
        
        $movedHistory=deltaMoveHistorySummary($userId);
        $boughtService = (int)$info['count']+$movedHistory['count'];
        $totalBoughtPrice = number_format((int)$info['total']+$movedHistory['amount']) . " تومان";
        $boughtVolume = getUserQuotaUsedVolume($userId);
        $buyLimit = getUserBuyVolumeLimit($userId);
        $remainVolume = getUserRemainingBuyVolume($userId);
        $allowedServersText = getAllowedServerTitlesText($userId);
        $buyLimitText = $buyLimit === null ? 'نامحدود' : ($buyLimit . ' گیگ');
        $remainVolumeText = $remainVolume === null ? 'نامحدود' : ($remainVolume . ' گیگ');
        $boughtVolumeText = $boughtVolume . ' گیگ';
        
        $userDetail = bot('getChat',['chat_id'=>$userId])->result;
        $userUserName = $userDetail->username;
        $fullName = $userDetail->first_name . " " . $userDetail->last_name;
        
        $approvalStatus = $userInfos['approval_status'] ?? 'none';
        if($approvalStatus == 'approved') $approvalStatusText = '✅ تایید شده';
        elseif($approvalStatus == 'rejected') $approvalStatusText = '❌ رد شده';
        elseif($approvalStatus == 'pending') $approvalStatusText = '⏳ در انتظار';
        else $approvalStatusText = '—';
        $inviterText = trim((string)($userInfos['approval_inviter_input'] ?? ''));
        if($inviterText == '' && !empty($userInfos['approval_inviter_userid'])){
            $inviterUsername = trim((string)($userInfos['approval_inviter_username'] ?? ''));
            $inviterText = $inviterUsername != '' ? ('@' . $inviterUsername) : (string)((int)$userInfos['approval_inviter_userid']);
        }
        if($inviterText == '') $inviterText = 'ندارد';
        $userNameBtn = $userUserName ? ['text'=>$userUserName,'url'=>"t.me/$userUserName"] : ['text'=>'ندارد','callback_data'=>'deltach'];
        $approvalActionStatus = $approvalStatus == 'approved' ? 'rejected' : 'approved';
        $approvalActionText = $approvalStatus == 'approved' ? '🚫 عدم دسترسی' : '✅ تایید دسترسی';
        $approvalToggleCallback = "uToggleApproval_" . $userId . "_" . $approvalActionStatus . "_" . $backCallback;
        return json_encode(['inline_keyboard'=>[
            [
                $userNameBtn,
                ['text'=>"یوزرنیم",'callback_data'=>"deltach"]
                ],
            [
                ['text'=>$approvalStatusText,'callback_data'=>$approvalToggleCallback],
                ['text'=>'وضعیت دسترسی','callback_data'=>'deltach']
                ],
            [
                ['text'=>$inviterText,'callback_data'=>'deltach'],
                ['text'=>'معرف','callback_data'=>'deltach']
                ],
            [
                ['text'=>$fullName??" ",'callback_data'=>"deltach"],
                ['text'=>"نام",'callback_data'=>"deltach"]
                ],
            [
                ['text'=>$boughtService??" ",'callback_data'=>"deltach"],
                ['text'=>"سرویس ها",'callback_data'=>"deltach"]
                ],
            [
                ['text'=>$totalBoughtPrice??" ",'callback_data'=>"deltach"],
                ['text'=>"مبلغ خرید",'callback_data'=>"deltach"]
                ],
            [
                ['text'=>$boughtVolumeText,'callback_data'=>"deltach"],
                ['text'=>"مصرف سهمیه",'callback_data'=>"deltach"]
                ],
            [
                ['text'=>$buyLimitText,'callback_data'=>"deltach"],
                ['text'=>"سقف خرید گیگ",'callback_data'=>"deltach"]
                ],
            [
                ['text'=>$remainVolumeText,'callback_data'=>"deltach"],
                ['text'=>"باقیمانده سقف",'callback_data'=>"deltach"]
                ],
            [
                ['text'=>$allowedServersText,'callback_data'=>"deltach"],
                ['text'=>"سرورهای مجاز",'callback_data'=>"deltach"]
                ],
            [
                ['text'=>$userWallet??" ",'callback_data'=>"deltach"],
                ['text'=>"موجودی کیف پول",'callback_data'=>"deltach"]
                ],
            [
                ['text'=>"➕ افزایش موجودی",'callback_data'=>"uIncWallet" . $userId],
                ['text'=>"➖ کاهش موجودی",'callback_data'=>"uDecWallet" . $userId]
                ],
            [
                ['text'=>"🔄 انتقال کل موجودی",'callback_data'=>"uTransferWallet" . $userId]
                ],
            [
                ['text'=>"🔓 آزاد کردن",'callback_data'=>"uUnban" . $userId],
                ['text'=>"⛔️ مسدود کردن",'callback_data'=>"uBan" . $userId]
                ],
            [
                ['text'=>"✉️ پیام خصوصی",'callback_data'=>"uPm" . $userId],
                ['text'=>$approvalActionText,'callback_data'=>$approvalToggleCallback]
                ],
            [
                ['text'=>"🔎 کانفیگ‌ها",'callback_data'=>"uConfigs{$userId}_0"]
                ],
            [
                ['text'=>"🧾 سفارش‌ها",'callback_data'=>"uOrders" . $userId],
                ['text'=>'🔄 بروزرسانی','callback_data'=>"uRefresh" . $userId]
                ],
            [
                ['text'=>"🎯 تخفیف",'callback_data'=>"uDiscount" . $userId],
                ['text'=>"🧪 محدودیت تست",'callback_data'=>"uTestLimit" . $userId]
                ],
            [
                ['text'=>"🖥 سرورهای مجاز",'callback_data'=>"uAllowedServers" . $userId],
                ['text'=>"📦 سقف خرید گیگ",'callback_data'=>"uBuyLimit" . $userId]
                ],
            [
                ['text'=>"➕ افزایش سهمیه",'callback_data'=>"quotaInc" . $userId . "_0"],
                ['text'=>"➖ کاهش سهمیه",'callback_data'=>"quotaDec" . $userId . "_0"]
                ],
            [
                ['text'=>"♻️ صفر کردن سهمیه",'callback_data'=>"quotaZero" . $userId . "_0"],
                ['text'=>"🧮 صفر کردن مصرف",'callback_data'=>"quotaResetUsed" . $userId . "_0"]
                ],
            [
                ['text'=>"🔓 حالت عادی سهمیه",'callback_data'=>"quotaNormal" . $userId . "_0"]
                ],
            [
                ['text'=>(($userInfos['pg_renew_suggestion'] ?? 1) ? '🔔 پیشنهاد تمدید: روشن' : '🔕 پیشنهاد تمدید: خاموش'),'callback_data'=>"uPgRenewToggle" . $userId],
                ['text'=>"♻️ صفر کردن موجودی",'callback_data'=>"uReset" . $userId]
                ],
            [
                ['text'=>(($userInfos['pg_expiry_alerts'] ?? 1) ? '⚠️ گزارش پایان ۳روزه: روشن' : '🔇 گزارش پایان ۳روزه: خاموش'),'callback_data'=>"uPgExpiryToggle" . $userId]
                ],
            [
                ['text'=>(function_exists('deltaAutoApprovePolicy') ? (['always'=>'✅ تأیید خودکار: همیشه','never'=>'❌ تأیید خودکار: هرگز','normal'=>'⚙️ تأیید خودکار: عادی'][deltaAutoApprovePolicy($userId)]) : '⚙️ استثنا کردن تأیید خودکار'),'callback_data'=>"deltaForceAutoAsk_" . $userId]
                ],
            [
                ['text'=>$buttonValues['back_button'],'callback_data'=>$backCallback]
                ],
            ]]);
    }else return null;
}
function getDiscountCodeKeys(){
    global $connection, $mainValues, $buttonValues, $isChildBot;
    $time = time();
    $stmt = $connection->prepare("SELECT * FROM `discounts` WHERE (`expire_date` > $time OR `expire_date` = 0) AND (`expire_count` > 0 OR `expire_count` = -1)");
    $stmt->execute();
    $list = $stmt->get_result();
    $stmt->close();
    $keys = array();
    if($list->num_rows > 0){
        $keys[] = [['text'=>'حذف','callback_data'=>"deltach"],['text'=>"استفاده هر یوزر",'callback_data'=>"deltach"],['text'=>"تاریخ ختم",'callback_data'=>"deltach"],['text'=>"تعداد استفاده",'callback_data'=>"deltach"],['text'=>"مقدار تخفیف",'callback_data'=>"deltach"],['text'=>"کد تخفیف",'callback_data'=>"deltach"]];
        while($row = $list->fetch_assoc()){
            $date = $row['expire_date']!=0?jdate("Y/n/j H:i", $row['expire_date']):"نامحدود";
            $count = $row['expire_count']!=-1?$row['expire_count']:"نامحدود";
            $amount = $row['amount'];
            $amount = $row['type'] == 'percent'? $amount."%":$amount = number_format($amount) . " تومان";
            $hashId = $row['hash_id'];
            $rowId = $row['id'];
            $canUse = $row['can_use'];
            $owner=function_exists('deltaDiscountOwner') ? deltaDiscountOwner($hashId) : 0;
            
            $keys[] = [['text'=>'❌','callback_data'=>"delDiscount" . $rowId],['text'=>$canUse==-1?'نامحدود':$canUse, 'callback_data'=>"deltach"],['text'=>$date,'callback_data'=>"deltach"],['text'=>$count,'callback_data'=>"deltach"],['text'=>$amount,'callback_data'=>"deltach"],['text'=>($owner>0?'🔐 ':'').$hashId,'callback_data'=>'copyDiscountId' . $rowId]];
        }
    }else{
        $keys[] = [['text'=>"کد تخفیفی یافت نشد",'callback_data'=>"deltach"]];
    }
    
    $keys[] = [
        ['text'=>"افزودن کد تخفیف",'callback_data'=>"addDiscountCode"],
        ['text'=>"ساخت کد تخفیف اختصاصی",'callback_data'=>"addPrivateDiscountCode"]
    ];
    $keys[] = [['text'=>$buttonValues['back_button'],'callback_data'=>"managePanel"]];
    return json_encode(['inline_keyboard'=>$keys]);
}
function getMainMenuButtonsKeys(){
    global $connection, $mainValues, $buttonValues, $isChildBot;
    
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` LIKE '%MAIN_BUTTONS%'");
    $stmt->execute();
    $buttons = $stmt->get_result();
    $stmt->close();
    
    $keys = array();
    if($buttons->num_rows > 0){
        while($row = $buttons->fetch_assoc()){
            $rowId = $row['id'];
            $title = str_replace("MAIN_BUTTONS","", $row['type']);
            $answer = $row['value'];
            $previewButton=['text'=>$title??" ",'callback_data'=>"deltach"];
            $customIcon=trim((string)getSettingValue('MAIN_BUTTON_ICON_'.(int)$rowId,''));
            if($customIcon!=='') $previewButton['icon_custom_emoji_id']=$customIcon;
            $keys[] = [
                        ['text'=>"❌",'callback_data'=>"delMainButton" . $rowId],
                        $previewButton];
        }
    }else{
        $keys[] = [['text'=>"دکمه ای یافت نشد ❕",'callback_data'=>"deltach"]];
    }
    $keys[] = [['text'=>'✏️ تغییر اسم دکمه‌ها','callback_data'=>'renameButtons']];
    $keys[] = [['text'=>'↕️ چینش دکمه‌ها','callback_data'=>'arrangeButtons']];
    $keys[] = [['text'=>"افزودن دکمه جدید ➕",'callback_data'=>"addNewMainButton"]];
    $keys[] = [['text'=>$buttonValues['back_button'],'callback_data'=>"managePanel"]];
    return json_encode(['inline_keyboard'=>$keys]);
}
function getPlanDetailsKeys($planId){
    global $connection, $mainValues, $buttonValues, $isChildBot;
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
    $stmt->bind_param("i", $planId);
    $stmt->execute();
    $pdResult = $stmt->get_result();
    $pd = $pdResult->fetch_assoc();
    $stmt->close();


    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $pd['server_id']);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $reality = $server_info['reality'];


    if($pdResult->num_rows == 0) return null;
    else {
        $id=$pd['id'];
        $name=$pd['title'];
        $price=$pd['price'];
        $acount =$pd['acount'];
        $rahgozar = $pd['rahgozar'];
        $customPath = $pd['custom_path']==true?$buttonValues['on']:$buttonValues['off'];
        $dest = $pd['dest']??" ";
        $spiderX = $pd['spiderX']??" ";
        $serverName = $pd['serverNames']??" ";
        $flow = $pd['flow'];
        $customPort = $pd['custom_port'];
        $customSni = $pd['custom_sni']??" ";
        $showFullRenew = !isset($pd['show_full_renew']) || (int)$pd['show_full_renew'] === 1;
        $showFullRenewLabel = $showFullRenew ? '✅ روشن' : '❌ خاموش';

        $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `status`=1 AND `fileid`=?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $deltaplanaccnumber = $stmt->get_result()->num_rows;
        $stmt->close();

        $srvid= $pd['server_id'];
        $keyboard = [
            ($rahgozar==true?[['text'=>"* نوع پلن: رهگذر *",'callback_data'=>'deltach']]:[]),
            ($rahgozar==true?[
                ['text'=>$customPath,'callback_data'=>'changeCustomPath' . $id],
                ['text'=>"Path Custom",'callback_data'=>'deltach'],
                ]:[]),
            ($rahgozar==true?[
                ['text'=>$customPort,'callback_data'=>'changeCustomPort' . $id],
                ['text'=>"پورت دلخواه",'callback_data'=>'deltach'],
                ]:[]),
            ($rahgozar==true?[
                ['text'=>$customSni,'callback_data'=>'changeCustomSni' . $id],
                ['text'=>"sni دلخواه",'callback_data'=>'deltach'],
                ]:[]),
            [['text'=>$name,'callback_data'=>"deltaplanname$id"],['text'=>"🔮 نام پلن",'callback_data'=>"deltach"]],
            ($reality == "true"?[['text'=>$dest,'callback_data'=>"editDestName$id"],['text'=>"dest",'callback_data'=>"deltach"]]:[]),
            ($reality == "true"?[['text'=>$serverName,'callback_data'=>"editServerNames$id"],['text'=>"serverNames",'callback_data'=>"deltach"]]:[]),
            ($reality == "true"?[['text'=>$spiderX,'callback_data'=>"editSpiderX$id"],['text'=>"spiderX",'callback_data'=>"deltach"]]:[]),
            ($reality == "true"?[['text'=>$flow,'callback_data'=>"editFlow$id"],['text'=>"flow",'callback_data'=>"deltach"]]:[]),
            [['text'=>$deltaplanaccnumber,'callback_data'=>"deltach"],['text'=>"🎗 تعداد اکانت های فروخته شده",'callback_data'=>"deltach"]],
            ($server_info['type'] == "pasarguard"?[['text'=>pasarguardPlanGroupLabel($srvid, $pd['custom_sni'] ?? ''),'callback_data'=>"editPgPlanGroup$id"],['text'=>"👥 گروه پاسارگارد",'callback_data'=>"deltach"]]:[]),
            ($server_info['type'] == "pasarguard"?[['text'=>$showFullRenewLabel,'callback_data'=>"toggleFullRenewPlan$id"],['text'=>"🔁 نمایش در تمدید کلی",'callback_data'=>"deltach"]]:[]),
            ($pd['inbound_id'] != 0?[['text'=>"$acount",'callback_data'=>"deltaplanslimit$id"],['text'=>"🚪 تغییر ظرفیت کانفیگ",'callback_data'=>"deltach"]]:[]),
            ($pd['inbound_id'] != 0?[['text'=>$pd['inbound_id'],'callback_data'=>"deltaplansinobundid$id"],['text'=>"🚪 سطر کانفیگ",'callback_data'=>"deltach"]]:[]),
            [['text'=>"✏️ ویرایش توضیحات",'callback_data'=>"deltaplaneditdes$id"]],
            [['text'=>number_format($price) . " تومان",'callback_data'=>"deltaplanrial$id"],['text'=>"💰 قیمت پلن",'callback_data'=>"deltach"]],
            [['text'=>"♻️ دریافت لیست اکانت ها",'callback_data'=>"deltaplanacclist$id"]],
            ($server_info['type'] == "marzban"?[['text'=>"انتخاب Host",'callback_data'=>"marzbanHostSettings" . $id]]:[]),
            [['text'=>"✂️ حذف",'callback_data'=>"deltaplandelete$id"]],
            [['text' => $buttonValues['back_button'], 'callback_data' =>"plansList$srvid"]]
            ];
        return json_encode(['inline_keyboard'=>$keyboard]);
    }
}
function getUserOrderDetailKeys($id, $offset = 0){
    // Management-only redesigned screen; customer orderDetails is unchanged.
    if(function_exists('deltaSvcIsAdmin')) return deltaSvcIsAdmin() ? deltaSvcView((int)$id) : null;
    global $connection, $botState, $mainValues, $buttonValues, $botUrl;
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `id`=?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $order = $stmt->get_result();
    $stmt->close();
    

    if($order->num_rows==0){
        return null;
    }else {
        $order = $order->fetch_assoc();
        $userId = $order['userid'];
        $firstName = bot('getChat',['chat_id'=>$userId])->result->first_name ?? " ";
        $fid = $order['fileid']; 
    	$stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?"); 
        $stmt->bind_param("i", $fid);
        $stmt->execute();
        $respd = $stmt->get_result();
        $stmt->close();
	    $rahgozar = $order['rahgozar'];
        $agentBought = $order['agent_bought'];
        $isAgentBought = $agentBought == true?"بله":"نخیر";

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
    	    }else $name = "$id";
        	
    	}else $name = "$id";
    	
        $date = jdate("Y-m-d H:i",$order['date']);
        $expire_date = jdate("Y-m-d H:i",$order['expire_date']);
        $remark = $order['remark'];
        $uuid = $order['uuid']??"0";
        $acc_link = json_decode($order['link']);
        $protocol = $order['protocol'];
        $token = $order['token'];
        $server_id = $order['server_id'];
        $inbound_id = $order['inbound_id'];
        $isNpvLockedOrder = (function_exists('npvPlanIsLockedPasarguard') && isset($respd) && is_array($respd) && npvPlanIsLockedPasarguard($respd));
        $link_status = $order['expire_date'] > time()  ? $buttonValues['active'] : $buttonValues['deactive'];
        $price = $order['amount'];
        
    	$stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id` = ?");
    	$stmt->bind_param('i', $server_id);
    	$stmt->execute();
    	$serverConfig = $stmt->get_result()->fetch_assoc();
    	$stmt->close();
    	$serverType = $serverConfig['type'];
    	$panelUrl = $serverConfig['panel_url'];

        if($serverType == "marzban" || $serverType == "pasarguard"){
            $info = ($serverType == "pasarguard") ? getPasarguardUserInfo($server_id, $remark) : getMarzbanUser($server_id, $remark);
            $enable = $info->status =="active"?true:false;
            $total = $info->data_limit;
            $usedTraffic = $info->used_traffic;
            
            $leftgb = round( ($total - $usedTraffic) / 1073741824, 2) . " GB";
        }else{
            $response = getJson($server_id)->obj;
            if($inbound_id == 0) {
                foreach($response as $row){
                    $clients = xuiDecodeField($row->settings)->clients;
                    if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
                        $total = $row->total;
                        $up = $row->up;
                        $enable = $row->enable;
                        $down = $row->down; 
                        $netType = xuiDecodeField($row->streamSettings)->network;
                        $security = xuiDecodeField($row->streamSettings)->security;
                        break;
                    }
                }
            }else {
                foreach($response as $row){
                    if($row->id == $inbound_id) {
                        $netType = xuiDecodeField($row->streamSettings)->network;
                        $security = xuiDecodeField($row->streamSettings)->security;
                        $clientsStates = $row->clientStats;
                        $clients = xuiDecodeField($row->settings)->clients;
                        foreach($clients as $key => $client){
                            if($client->id == $uuid || $client->password == $uuid){
                                $email = $client->email;
                                $emails = array_column($clientsStates,'email');
                                $emailKey = array_search($email,$emails);
                                
                                $total = $clientsStates[$emailKey]->total;
                                $up = $clientsStates[$emailKey]->up;
                                $enable = $clientsStates[$emailKey]->enable;
                                if(!$client->enable) $enable = false;
                                $down = $clientsStates[$emailKey]->down; 
                                break;
                            }
                        }
                    }
                }
            }
            $leftgb = round( ($total - $up - $down) / 1073741824, 2) . " GB";
        }
        $configLinks = "";
    
        $limit = 5;
        $count = 0;
        foreach($acc_link as $accLink){
            $count++;
            if($count <= $offset) continue;
            $configLinks .= ($botState['configLinkState'] != "off"?"\n <code>$accLink</code>":"");
            
            if($count >= $offset + $limit) break;
        }

        $keyboard = array();
        
        $configKeys = [];
        
        if(count($acc_link) > $limit){
            if($offset == 0){
                $configKeys = [
                    ['text'=>"«",'callback_data'=>"userOrderDetails{$id}_" . ($offset + $limit)]
                    ];
            }
            elseif(count($acc_link) >= $offset + $limit){
                $configKeys = [
                    ['text'=>"«",'callback_data'=>"userOrderDetails{$id}_" . ($offset + $limit)],
                    ['text'=>"»",'callback_data'=>"userOrderDetails{$id}_" . ($offset - $limit)]
                    ];
                
            }
            elseif($offset != 0){
                $configKeys = [
                    ['text'=>"»",'callback_data'=>"userOrderDetails{$id}_" . ($offset - $limit)]
                    ];
            }
        }
    
        array_push($keyboard, $configKeys, [
    			    ['text' => $userId, 'callback_data' => "deltach"],
                    ['text' => "آیدی کاربر", 'callback_data' => "deltach"],
                ],
                [
    			    ['text' => $firstName, 'callback_data' => "deltach"],
                    ['text' => "اسم کاربر", 'callback_data' => "deltach"],
                ],
                [
    			    ['text' => $isAgentBought, 'callback_data' => "deltach"],
                    ['text' => "خرید نماینده", 'callback_data' => "deltach"],
                ],
                [
    			    ['text' => "$name", 'callback_data' => "deltach"],
                    ['text' => $buttonValues['plan_name'], 'callback_data' => "deltach"],
                ],
                [
    			    ['text' => "$date ", 'callback_data' => "deltach"],
                    ['text' => $buttonValues['buy_date'], 'callback_data' => "deltach"],
                ],
                [
    			    ['text' => "$expire_date ", 'callback_data' => "deltach"],
                    ['text' => $buttonValues['expire_date'], 'callback_data' => "deltach"],
                ],
                [
    			    ['text' => " $leftgb", 'callback_data' => "deltach"],
                    ['text' => $buttonValues['volume_left'], 'callback_data' => "deltach"],
    			],
                [
                    ['text' => $buttonValues['selected_protocol'], 'callback_data' => "deltach"],
                ]);
                
        if($inbound_id == 0){
            if($protocol == 'trojan') {
                if($security == "xtls"){
                    array_push($keyboard, 
                        [
                            ['text' => $protocol == 'trojan' ? '☑️ trojan' : 'trojan', 'callback_data' => "deltach"],
                            ['text' => $protocol == 'vless' ? '☑️ vless' : 'vless', 'callback_data' => "deltach"],
                        ],
                        [
                            ['text'=>($enable == true?$buttonValues['disable_config']:$buttonValues['enable_config']),'callback_data'=>"changeUserConfigState" . $order['id']],
                            ['text'=>$buttonValues['delete_config'],'callback_data'=>"delUserConfig" . $order['id']],
                            ]
                    );
                    
                }else{
                    array_push($keyboard, 
                        [
                            ['text' => $protocol == 'trojan' ? '☑️ trojan' : 'trojan', 'callback_data' => "deltach"],
                            ['text' => $protocol == 'vmess' ? '☑️ vmess' : 'vmess', 'callback_data' => "deltach"],
                            ['text' => $protocol == 'vless' ? '☑️ vless' : 'vless', 'callback_data' => "deltach"],
                        ],
                        [
                            ['text'=>($enable == true?$buttonValues['disable_config']:$buttonValues['enable_config']),'callback_data'=>"changeUserConfigState" . $order['id']],
                            ['text'=>$buttonValues['delete_config'],'callback_data'=>"delUserConfig" . $order['id']],
                            ]
                    );
                    
                    
                }
            }else {
                if($netType == "grpc"){
                    array_push($keyboard, 
                        [
                            ['text' => $protocol == 'vmess' ? '☑️ vmess' : 'vmess', 'callback_data' => "deltach"],
                            ['text' => $protocol == 'vless' ? '☑️ vless' : 'vless', 'callback_data' => "deltach"],
                        ],
                        [
                            ['text'=>($enable == true?$buttonValues['disable_config']:$buttonValues['enable_config']),'callback_data'=>"changeUserConfigState" . $order['id']],
                            ['text'=>$buttonValues['delete_config'],'callback_data'=>"delUserConfig" . $order['id']],
                            ]
                    );
                }
                elseif($netType == "tcp" && $security == "xtls"){
                    array_push($keyboard, 
                        [
                            ['text' => $protocol == 'trojan' ? '☑️ trojan' : 'trojan', 'callback_data' => "deltach"],
                            ['text' => $protocol == 'vless' ? '☑️ vless' : 'vless', 'callback_data' => "deltach"],
                        ],
                        [
                            ['text'=>($enable == true?$buttonValues['disable_config']:$buttonValues['enable_config']),'callback_data'=>"changeUserConfigState" . $order['id']],
                            ['text'=>$buttonValues['delete_config'],'callback_data'=>"delUserConfig" . $order['id']],
                            ]
                    );
                    
                }
                else{
                    array_push($keyboard, 
                        ($rahgozar == true?
                        [
                            ['text' => $protocol == 'vmess' ? '☑️ vmess' : 'vmess', 'callback_data' => "deltach"],
                            ['text' => $protocol == 'vless' ? '☑️ vless' : 'vless', 'callback_data' => "deltach"],
                        ]:
                            [
                            ['text' => $protocol == 'trojan' ? '☑️ trojan' : 'trojan', 'callback_data' => "deltach"],
                            ['text' => $protocol == 'vmess' ? '☑️ vmess' : 'vmess', 'callback_data' => "deltach"],
                            ['text' => $protocol == 'vless' ? '☑️ vless' : 'vless', 'callback_data' => "deltach"],
                        ]),
                        [
                            ['text'=>($enable == true?$buttonValues['disable_config']:$buttonValues['enable_config']),'callback_data'=>"changeUserConfigState" . $order['id']],
                            ['text'=>$buttonValues['delete_config'],'callback_data'=>"delUserConfig" . $order['id']],
                            ]
                    );
                    
                }
            }
        }else{
            array_push($keyboard, 
                [
                    ['text' => " $protocol ☑️", 'callback_data' => "deltach"],
                ],
                [
                    ['text'=>($enable == true?$buttonValues['disable_config']:$buttonValues['enable_config']),'callback_data'=>"changeUserConfigState" . $order['id']],
                    ['text'=>$buttonValues['delete_config'],'callback_data'=>"delUserConfig" . $order['id']],
                    ]
                ); 
            

        }


        $stmt= $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        if($serverType == "marzban") $subLink = $botState['subLinkState'] == "on"?"<code>" . xuiBuildPanelSubLink($panelUrl, '/sub/' . $token, xuiGetServerSubBaseUrl($server_id, $panelUrl)) . "</code>":"";
        else $subLink = $botState['subLinkState']=="on"?"<code>" . xuiGetClientSubLink($server_id, $inbound_id, $uuid, $remark) . "</code>":"";

        
        $enable = $enable == true? $buttonValues['active']:$buttonValues['deactive'];
        $msg = str_replace(['STATE', 'NAME','CONNECT-LINK', 'SUB-LINK'], [$enable, $remark, $configLinks, $subLink], $mainValues['config_details_message']);
    
        // Admin quick actions from user/config search panel
        $keyboard[] = [
            ['text'=>'🔁 تغییر لینک ساب و کانفیگ','callback_data'=>'changAccountConnectionLink' . $id],
        ];
        $keyboard[] = [
            ['text'=>($enable == $buttonValues['active'] ? '⛔️ غیرفعال سازی لینک' : '✅ فعال سازی لینک'),'callback_data'=>'changeUserConfigState' . $id],
        ];
        $keyboard[] = [['text' => '🔁 انتقال این سرویس به کاربر دیگر', 'callback_data' => 'adminTransferOrder' . $id]];
        $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => "managePanel"]];
        return ["keyboard"=>json_encode([
                    'inline_keyboard' => $keyboard
                ]),
                "msg"=>$msg];
    }
}
function getOrderDetailKeys($from_id, $id, $offset = 0){
    // Customer-only card, validated by order ownership; the admin panel stays separate.
    if(function_exists('deltaSvcCustomerView')) return deltaSvcCustomerView((int)$id,(int)$from_id);
    global $connection, $botState, $mainValues, $buttonValues, $botUrl;
    $stmt = $connection->prepare("SELECT * FROM `orders_list` WHERE `userid`=? AND `id`=?");
    $stmt->bind_param("ii", $from_id, $id);
    $stmt->execute();
    $order = $stmt->get_result();
    $stmt->close();

    if($order->num_rows==0){
        return null;
    }else {
        $order = $order->fetch_assoc();
        $fid = $order['fileid']; 
    	$stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?"); 
        $stmt->bind_param("i", $fid);
        $stmt->execute();
        $respd = $stmt->get_result();
        $stmt->close();
	    $rahgozar = $order['rahgozar'];
        $agentBought = $order['agent_bought'];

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
    	    }else $name = "$id";
        	
    	}else $name = "$id";
    	
        $date = jdate("Y-m-d H:i",$order['date']);
        $expire_date = jdate("Y-m-d H:i",$order['expire_date']);
        $remark = $order['remark'];
        $uuid = $order['uuid']??"0";
        $acc_link = json_decode($order['link']);
        $protocol = $order['protocol'];
        $token = $order['token'];
        $server_id = $order['server_id'];
        $inbound_id = $order['inbound_id'];
        $isNpvLockedOrder = (function_exists('npvPlanIsLockedPasarguard') && isset($respd) && is_array($respd) && npvPlanIsLockedPasarguard($respd));
        $link_status = $order['expire_date'] > time()  ? $buttonValues['active'] : $buttonValues['deactive'];
        $price = $order['amount'];
        
    	$stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id` = ?");
    	$stmt->bind_param('i', $server_id);
    	$stmt->execute();
    	$serverConfig = $stmt->get_result()->fetch_assoc();
    	$stmt->close();
    	$serverType = $serverConfig['type'];
        $panel_url = $serverConfig['panel_url'];
        
        $found = false;

        if($serverType == "marzban" || $serverType == "pasarguard"){
            $info = ($serverType == "pasarguard") ? getPasarguardUserInfo($server_id, $remark) : getMarzbanUser($server_id, $remark);
            if(isset($info->username)){
                $found = true;
                $enable = $info->status =="active"?true:false;
                $total = $info->data_limit;
                $usedTraffic = $info->used_traffic;
                
                $leftgb = round( ($total - $usedTraffic) / 1073741824, 2) . " GB";
            } else $leftgb = "⚠️";
        }else{
            $response = getJson($server_id)->obj;
            if($response){
                if($inbound_id == 0) {
                    foreach($response as $row){
                        $clients = xuiDecodeField($row->settings)->clients;
                        if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
                            $found = true;
                            $total = $row->total;
                            $up = $row->up;
                            $down = $row->down; 
                            $enable = $row->enable;
                            $expiryTime = $row->expiryTime;
                            
                            $netType = xuiDecodeField($row->streamSettings)->network;
                            $security = xuiDecodeField($row->streamSettings)->security;
                            
                            $clientsStates = $row->clientStats;
                            
                            $inboundEmail = $clients[0]->email;
                            $allEmails = array_column($clientsStates,'email');
                            $clienEmailKey = array_search($inboundEmail,$allEmails);
    
                            $clientTotal = $clientsStates[$clienEmailKey]->total;
                            $clientUp = $clientsStates[$clienEmailKey]->up;
                            $clientDown = $clientsStates[$clienEmailKey]->down;
                            $clientExpiryTime = $clientsStates[$clienEmailKey]->expiryTime;
                                
                            if($clientTotal != 0 && $clientTotal != null && $clientExpiryTime != 0 && $clientExpiryTime != null){
                                $up += $clientUp;
                                $down += $clientDown;
                                $total = $clientTotal;
                            }
    
                            break;
                        }
                    }
                }else {
                    foreach($response as $row){
                        if($row->id == $inbound_id) {
                            $netType = xuiDecodeField($row->streamSettings)->network;
                            $security = xuiDecodeField($row->streamSettings)->security;
                            
                            $clientsStates = $row->clientStats;
                            $clients = xuiDecodeField($row->settings)->clients;
                            foreach($clients as $key => $client){
                                if($client->id == $uuid || $client->password == $uuid){
                                    $found = true;
                                    $email = $client->email;
                                    $emails = array_column($clientsStates,'email');
                                    $emailKey = array_search($email,$emails);
                                    
                                    $total = $clientsStates[$emailKey]->total;
                                    $up = $clientsStates[$emailKey]->up;
                                    $enable = $clientsStates[$emailKey]->enable;
                                    if(!$client->enable) $enable = false;
                                    $down = $clientsStates[$emailKey]->down; 
                                    break;
                                }
                            }
                        }
                    }
                }
                $leftgb = round( ($total - $up - $down) / 1073741824, 2) . " GB";
            }else $leftgb = "⚠️";
        }
        $configLinks = "";
        
        $limit = 5;
        $count = 0;
        foreach($acc_link as $accLink){
            $count++;
            if($count <= $offset) continue;
            $configLinks .= ($botState['configLinkState'] != "off"?"\n <code>$accLink</code>":"");
            
            if($count >= $offset + $limit) break;
        }
        $keyboard = array();
        
        $configKeys = [];
        
        if(count($acc_link) > $limit){
            if($offset == 0){
                $configKeys = [
                    ['text'=>"«",'callback_data'=>"orderDetails{$id}_" . ($offset + $limit)]
                    ];
            }
            elseif(count($acc_link) >= $offset + $limit){
                $configKeys = [
                    ['text'=>"«",'callback_data'=>"orderDetails{$id}_" . ($offset + $limit)],
                    ['text'=>"»",'callback_data'=>"orderDetails{$id}_" . ($offset - $limit)]
                    ];
                
            }
            elseif($offset != 0){
                $configKeys = [
                    ['text'=>"»",'callback_data'=>"orderDetails{$id}_" . ($offset - $limit)]
                    ];
            }
        }
        
        array_push($keyboard,$configKeys, [
			    ['text' => $name, 'callback_data' => "deltach"],
                ['text' => $buttonValues['plan_name'], 'callback_data' => "deltach"],
            ],
            [
			    ['text' => $date, 'callback_data' => "deltach"],
                ['text' => $buttonValues['buy_date'], 'callback_data' => "deltach"],
            ],
            [
			    ['text' => $expire_date, 'callback_data' => "deltach"],
                ['text' => $buttonValues['expire_date'], 'callback_data' => "deltach"],
            ],
            [
			    ['text' => $leftgb, 'callback_data' => "deltach"],
                ['text' => $buttonValues['volume_left'], 'callback_data' => "deltach"],
			],
            ($serverType != "marzban"?
			[
                ['text' => $buttonValues['selected_protocol'], 'callback_data' => "deltach"],
            ]:[]));
        if($found){
            if($inbound_id == 0){
                if($protocol == 'trojan') {
                    if($security == "xtls"){
                        if($serverType != "marzban"){
                            array_push($keyboard, [
                                ['text' => $protocol == 'trojan' ? '☑️ trojan' : 'trojan', 'callback_data' => ($botState['changeProtocolState']=="on"?"changeAccProtocol{$fid}_{$id}_trojan":"changeProtocolIsDisable")],
                                ['text' => $protocol == 'vless' ? '☑️ vless' : 'vless', 'callback_data' => ($botState['changeProtocolState']=="on"?"changeAccProtocol{$fid}_{$id}_vless":"changeProtocolIsDisable")],
                            ]);
                        }
                        
                        $temp = array();
                        if($price != 0 && $agentBought == true){
                            if($botState['renewAccountState']=="on") $temp[] = ['text' => $buttonValues['renew_config'], 'callback_data' => ($serverType=="pasarguard" ? "pgRenewMenu$id" : "renewAccount$id") ];
                            if($botState['switchLocationState']=="on") $temp[] = ['text' => $buttonValues['change_config_location'], 'callback_data' => "switchLocation{$id}_{$server_id}_{$leftgb}_".$order['expire_date']];
                        }
                        if(count($temp)>0) array_push($keyboard, $temp);
                    }else{
                        if($serverType != "marzban"){
                            array_push($keyboard, [
                                ['text' => $protocol == 'trojan' ? '☑️ trojan' : 'trojan', 'callback_data' => ($botState['changeProtocolState']=="on"?"changeAccProtocol{$fid}_{$id}_trojan":"changeProtocolIsDisable")],
                                ['text' => $protocol == 'vmess' ? '☑️ vmess' : 'vmess', 'callback_data' => ($botState['changeProtocolState']=="on"?"changeAccProtocol{$fid}_{$id}_vmess":"changeProtocolIsDisable")],
                                ['text' => $protocol == 'vless' ? '☑️ vless' : 'vless', 'callback_data' => ($botState['changeProtocolState']=="on"?"changeAccProtocol{$fid}_{$id}_vless":"changeProtocolIsDisable")],
                            ]);
                        }
                        
                        
                        $temp = array();
                        if($price != 0 || $agentBought == true){
                            if($botState['renewAccountState']=="on") $temp[] = ['text' => $buttonValues['renew_config'], 'callback_data' => ($serverType=="pasarguard" ? "pgRenewMenu$id" : "renewAccount$id") ];
                            if($botState['switchLocationState']=="on") $temp[] = ['text' => $buttonValues['change_config_location'], 'callback_data' => "switchLocation{$id}_{$server_id}_{$leftgb}_".$order['expire_date'] ];
                        }
                        if(count($temp)>0) array_push($keyboard, $temp);
                    }
                }else {
                    if($netType == "grpc"){
                        if($serverType != "marzban"){
                            array_push($keyboard, [
                                    ['text' => $protocol == 'vmess' ? '☑️ vmess' : 'vmess', 'callback_data' => ($botState['changeProtocolState']=="on"?"changeAccProtocol{$fid}_{$id}_vmess":"changeProtocolIsDisable")],
                                    ['text' => $protocol == 'vless' ? '☑️ vless' : 'vless', 'callback_data' => ($botState['changeProtocolState']=="on"?"changeAccProtocol{$fid}_{$id}_vless":"changeProtocolIsDisable")],
                                ]);
                        }
                        
                        
                        $temp = array();
                        if($price != 0 || $agentBought == true){
                            if($botState['renewAccountState']=="on") $temp[] = ['text' => $buttonValues['renew_config'], 'callback_data' => ($serverType=="pasarguard" ? "pgRenewMenu$id" : "renewAccount$id") ];
                            if($botState['switchLocationState']=="on") $temp[] = ['text' => $buttonValues['change_config_location'], 'callback_data' => "switchLocation{$id}_{$server_id}_{$leftgb}_".$order['expire_date'] ];
                        }
                        if(count($temp)>0) array_push($keyboard, $temp);
                    }
                    elseif($netType == "tcp" && $security == "xtls"){
                        if($serverType != "marzban"){
                            array_push($keyboard, [
                                    ['text' => $protocol == 'trojan' ? '☑️ trojan' : 'trojan', 'callback_data' => ($botState['changeProtocolState']=="on"?"changeAccProtocol{$fid}_{$id}_trojan":"changeProtocolIsDisable")],
                                    ['text' => $protocol == 'vless' ? '☑️ vless' : 'vless', 'callback_data' => ($botState['changeProtocolState']=="on"?"changeAccProtocol{$fid}_{$id}_vless":"changeProtocolIsDisable")],
                            ]);
                        }
                        
                        $temp = array();
                        if($price != 0 || $agentBought == true){
                            if($botState['renewAccountState']=="on") $temp[] = ['text' => $buttonValues['renew_config'], 'callback_data' => ($serverType=="pasarguard" ? "pgRenewMenu$id" : "renewAccount$id") ];
                            if($botState['switchLocationState']=="on") $temp[] = ['text' => $buttonValues['change_config_location'], 'callback_data' => "switchLocation{$id}_{$server_id}_{$leftgb}_".$order['expire_date'] ];
                        }
                        if(count($temp)>0) array_push($keyboard, $temp);
    
                    }
                    else{
                        if($serverType != "marzban"){
                            array_push($keyboard,
                                ($rahgozar == true?
                                    [
                                        ['text' => $protocol == 'vmess' ? '☑️ vmess' : 'vmess', 'callback_data' => ($botState['changeProtocolState']=="on"?"changeAccProtocol{$fid}_{$id}_vmess":"changeProtocolIsDisable")],
                                        ['text' => $protocol == 'vless' ? '☑️ vless' : 'vless', 'callback_data' => ($botState['changeProtocolState']=="on"?"changeAccProtocol{$fid}_{$id}_vless":"changeProtocolIsDisable")]
                                    ]:
                                    [
                                        ['text' => $protocol == 'trojan' ? '☑️ trojan' : 'trojan', 'callback_data' => ($botState['changeProtocolState']=="on"?"changeAccProtocol{$fid}_{$id}_trojan":"changeProtocolIsDisable")],
                                        ['text' => $protocol == 'vmess' ? '☑️ vmess' : 'vmess', 'callback_data' => ($botState['changeProtocolState']=="on"?"changeAccProtocol{$fid}_{$id}_vmess":"changeProtocolIsDisable")],
                                        ['text' => $protocol == 'vless' ? '☑️ vless' : 'vless', 'callback_data' => ($botState['changeProtocolState']=="on"?"changeAccProtocol{$fid}_{$id}_vless":"changeProtocolIsDisable")]
                                    ]
                                )
                            );
                        }
                        
                        $temp = array();
                        if($price != 0 || $agentBought == true){
                            if($botState['renewAccountState']=="on") $temp[] = ['text' => $buttonValues['renew_config'], 'callback_data' => ($serverType=="pasarguard" ? "pgRenewMenu$id" : "renewAccount$id") ];
                            if($botState['switchLocationState']=="on" && $rahgozar != true) $temp[] = ['text' => $buttonValues['change_config_location'], 'callback_data' => "switchLocation{$id}_{$server_id}_{$leftgb}_".$order['expire_date'] ];
                        }
                        if(count($temp)>0) array_push($keyboard, $temp);
    
                    }
                }
            }else{
                if($serverType != "marzban"){
                    array_push($keyboard, [
                            ['text' => " $protocol ☑️", 'callback_data' => "deltach"],
                        ]);
                }
                
                $temp = array();
                if($price != 0 || $agentBought == true){
                    if($botState['renewAccountState']=="on") $temp[] = ['text' => $buttonValues['renew_config'], 'callback_data' => ($serverType=="pasarguard" ? "pgRenewMenu$id" : "renewAccount$id") ];
                    if($botState['switchLocationState']=="on" && $rahgozar != true) $temp[] = ['text' => $buttonValues['change_config_location'], 'callback_data' => "switchLocation{$id}_{$server_id}_{$leftgb}_".$order['expire_date'] ];
                }
                if(count($temp)>0) array_push($keyboard, $temp);
    
            }
            $enable = $enable == true? $buttonValues['active']:$buttonValues['deactive'];
        }else $enable = $mainValues['config_doesnt_exist'];


        $stmt= $connection->prepare("SELECT * FROM `server_info` WHERE `id`=?");
        $stmt->bind_param("i", $server_id);
        $stmt->execute();
        $server_info = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        if(!empty($isNpvLockedOrder)){
            // برای پلن نامحدود قفل‌شده، لینک خام یا ساب نمایش داده نمی‌شود.
            $subLink = "";
            $configLinks = "";
        }elseif($botState['subLinkState'] == "on"){
            $subResolved = xuiExtractOrderSubLink($order);
            $subLink = $subResolved !== '' ? "<pre>" . htmlspecialchars($subResolved, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</pre>" : "";
        }else $subLink = "";

        $msg = str_replace(['STATE', 'NAME','CONNECT-LINK', 'SUB-LINK'], [$enable, $remark, $configLinks, $subLink], $mainValues['config_details_message']);
        
        // PasarGuard renewal button: show only for PasarGuard services in user's service details.
        // It is placed outside the old X-UI protocol branches so PasarGuard orders always get it.
        if($serverType == "pasarguard"){
            $pgRenewKb = function_exists('pgRenewUserMenuKeyboard') ? pgRenewUserMenuKeyboard($id, $server_id) : null;
            if($pgRenewKb){
                $keyboard[] = [[
                    'text' => $buttonValues['renew_config'] ?? '🔁 تمدید سرویس',
                    'callback_data' => "pgRenewMenu$id",
                    'style' => 'success'
                ]];
            }
        }
        
        if($found){
            $extrakey = [];
            if($botState['increaseVolumeState']=="on" && ($price != 0 || $agentBought == true)) $extrakey[] = ['text' => $buttonValues['increase_config_volume'], 'callback_data' => "increaseAVolume{$id}"];
            if($botState['increaseTimeState']=="on" && ($price != 0 || $agentBought == true)) $extrakey[] = ['text' => $buttonValues['increase_config_days'], 'callback_data' => "increaseADay{$id}"];
            $keyboard[] = $extrakey;
            
             
            if(empty($isNpvLockedOrder)){
                if($botState['renewConfigLinkState'] == "on" && $botState['updateConfigLinkState'] == "on") $keyboard[] = [['text'=>$buttonValues['renew_connection_link'],'callback_data'=>'changAccountConnectionLink' . $id],['text'=>$buttonValues['update_config_connection'],'callback_data'=>'updateConfigConnectionLink' . $id]];
                elseif($botState['renewConfigLinkState'] == "on") $keyboard[] = [['text'=>$buttonValues['renew_connection_link'],'callback_data'=>'changAccountConnectionLink' . $id]];
                elseif($botState['updateConfigLinkState'] == "on") $keyboard[] = [['text'=>$buttonValues['update_config_connection'],'callback_data'=>'updateConfigConnectionLink' . $id]];
                
                $temp = [];
                if($botState['qrConfigState'] == "on") $temp[] = ['text'=>$buttonValues['qr_config'],'callback_data'=>"showQrConfig" . $id];
                if($botState['qrSubState'] == "on") $temp[] = ['text'=>$buttonValues['qr_sub'],'callback_data'=>"showQrSub" . $id];
                array_push($keyboard, $temp);
            }
            
        }
        if(!empty($isNpvLockedOrder)){
            $keyboard[] = [['text' => '📥 دریافت فایل', 'callback_data' => "sendNpvOrderFile" . $id]];
        }
        if(($botState['serviceTransferState'] ?? 'on') == 'on') $keyboard[] = [['text' => '🔄 انتقال سرویس', 'callback_data' => "transferMyOrder" . $id]];
        $keyboard[] = [['text' => $buttonValues['delete_config'], 'callback_data' => "deleteMyConfig" . $id]];

        $keyboard[] = [['text' => $buttonValues['back_button'], 'callback_data' => ($agentBought == true?"agentConfigsList":"mySubscriptions")]];
        return ["keyboard"=>json_encode([
                    'inline_keyboard' => $keyboard
                ]),
                "msg"=>$msg];
    }
}

function RandomString($count = 9, $type = "all") {
    if($type == "all") $characters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz123456789';
    elseif($type == "small") $characters = 'abcdef123456789';
    elseif($type == "domain") $characters = 'abcdefghijklmnopqrstuvwxyz';
    
    $randstring = null;
    for ($i = 0; $i < $count; $i++) {
        $randstring .= $characters[
            rand(0, strlen($characters)-1)
        ];
    }
    return $randstring;
}
function generateUID(){
    $randomString = openssl_random_pseudo_bytes(16);
    $time_low = bin2hex(substr($randomString, 0, 4));
    $time_mid = bin2hex(substr($randomString, 4, 2));
    $time_hi_and_version = bin2hex(substr($randomString, 6, 2));
    $clock_seq_hi_and_reserved = bin2hex(substr($randomString, 8, 2));
    $node = bin2hex(substr($randomString, 10, 6));

    $time_hi_and_version = hexdec($time_hi_and_version);
    $time_hi_and_version = $time_hi_and_version >> 4;
    $time_hi_and_version = $time_hi_and_version | 0x4000;

    $clock_seq_hi_and_reserved = hexdec($clock_seq_hi_and_reserved);
    $clock_seq_hi_and_reserved = $clock_seq_hi_and_reserved >> 2;
    $clock_seq_hi_and_reserved = $clock_seq_hi_and_reserved | 0x8000;

    return sprintf('%08s-%04s-%04x-%04x-%012s', $time_low, $time_mid, $time_hi_and_version, $clock_seq_hi_and_reserved, $node);
}
function checkStep($table){
    global $connection;
    
    if($table == "server_plans") $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `active` = 0");
    if($table == "server_categories") $stmt = $connection->prepare("SELECT * FROM `server_categories` WHERE `active` = 0");
    
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $res['step']; 
}
function setUser($value = 'none', $field = 'step'){
    global $connection, $from_id, $username, $first_name, $userInfo, $admin;

    $stmt = $connection->prepare("SELECT * FROM `users` WHERE `userid`=?");
    $stmt->bind_param("i", $from_id);
    $stmt->execute();
    $uinfo = $stmt->get_result();
    $stmt->close();

    
    if($uinfo->num_rows == 0){
        $stmt = $connection->prepare("INSERT INTO `users` (`userid`, `name`, `username`, `refcode`, `wallet`, `date`)
                            VALUES (?,?,?, 0,0,?)");
        $time = time();
        $stmt->bind_param("issi", $from_id, $first_name, $username, $time);
        $stmt->execute();
        $stmt->close();
    }
    
    // Guard: do NOT let generic flow resets clear a manual ban.
    // Bans are stored in `step` = 'banned' and must only be removed by admin unban.
    if($field === 'step' && $value === 'none'){
        // Prefer in-memory cache if available
        $cur = null;
        if(is_array($userInfo) && (string)($userInfo['userid'] ?? '') === (string)$from_id){
            $cur = $userInfo['step'] ?? null;
        }
        if($cur === null){
            $stmt0 = $connection->prepare("SELECT `step` FROM `users` WHERE `userid`=? LIMIT 1");
            $stmt0->bind_param('i', $from_id);
            $stmt0->execute();
            $row0 = $stmt0->get_result()->fetch_assoc();
            $stmt0->close();
            $cur = $row0['step'] ?? null;
        }
        if($cur === 'banned'){
            return;
        }
    }

    if($field == "wallet") $stmt = $connection->prepare("UPDATE `users` SET `wallet` = ? WHERE `userid` = ?");
    elseif($field == "phone") $stmt = $connection->prepare("UPDATE `users` SET `phone` = ? WHERE `userid` = ?");
    elseif($field == "refered_by") $stmt = $connection->prepare("UPDATE `users` SET `refered_by` = ? WHERE `userid` = ?");
    elseif($field == "step") $stmt = $connection->prepare("UPDATE `users` SET `step` = ? WHERE `userid` = ?");
    elseif($field == "freetrial") $stmt = $connection->prepare("UPDATE `users` SET `freetrial` = ? WHERE `userid` = ?");
    elseif($field == "isAdmin") $stmt = $connection->prepare("UPDATE `users` SET `isAdmin` = ? WHERE `userid` = ?");
    elseif($field == "first_start") $stmt = $connection->prepare("UPDATE `users` SET `first_start` = ? WHERE `userid` = ?");
    elseif($field == "temp") $stmt = $connection->prepare("UPDATE `users` SET `temp` = ? WHERE `userid` = ?");
    elseif($field == "is_agent") $stmt = $connection->prepare("UPDATE `users` SET `is_agent` = ? WHERE `userid` = ?");
    elseif($field == "discount_percent") $stmt = $connection->prepare("UPDATE `users` SET `discount_percent` = ? WHERE `userid` = ?");
    elseif($field == "agent_date") $stmt = $connection->prepare("UPDATE `users` SET `agent_date` = ? WHERE `userid` = ?");
    elseif($field == "spam_info") $stmt = $connection->prepare("UPDATE `users` SET `spam_info` = ? WHERE `userid` = ?");
    
    $stmt->bind_param("si", $value, $from_id);
    $stmt->execute();
    $stmt->close();
}
function generateRandomString($length, $protocol) {
    return ($protocol == 'trojan') ? substr(md5(time()),5,15) : generateUID();
}
function xuiDecodeField($value){
    if(is_string($value)){
        $decoded = json_decode($value);
        if(json_last_error() === JSON_ERROR_NONE) return $decoded;
        $decoded = json_decode(html_entity_decode($value));
        if(json_last_error() === JSON_ERROR_NONE) return $decoded;
        return null;
    }
    if(is_array($value) || is_object($value)) return json_decode(json_encode($value));
    return null;
}
function xuiDecodeAssoc($value){
    if(is_array($value)) return $value;
    if(is_object($value)) return json_decode(json_encode($value), true) ?: [];
    if(is_string($value)) {
        $decoded = json_decode($value, true);
        if(json_last_error() === JSON_ERROR_NONE && is_array($decoded)) return $decoded;
        $decoded = json_decode(html_entity_decode($value), true);
        if(json_last_error() === JSON_ERROR_NONE && is_array($decoded)) return $decoded;
    }
    return [];
}
function xuiNormalizeInboundId($id){
    if(is_int($id)) return $id;
    if(is_float($id)) return intval($id);
    if(is_string($id)){
        $id = trim($id);
        if($id === '') return $id;
        if(preg_match('/^-?\\d+$/', $id)) return intval($id);
        if(preg_match('/(\\d+)/', $id, $match)) return intval($match[1]);
    }
    return $id;
}
function xuiNormalizeSubBaseUrl($url, $defaultScheme = 'https'){
    $url = trim((string)$url);
    if($url === '' || strtolower($url) === '/empty') return '';
    if(!preg_match('#^https?://#i', $url)) $url = $defaultScheme . '://' . $url;
    return rtrim($url, '/');
}
function xuiGetServerSubBaseUrl($server_id, $fallbackPanelUrl = ''){
    global $connection;
    ensureServerConfigSchema();
    $stmt = $connection->prepare("SELECT `panel_url`, `sub_base_url` FROM `server_config` WHERE `id`=? LIMIT 1");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $base = trim((string)($row['sub_base_url'] ?? ''));
    if($base === '') $base = $fallbackPanelUrl !== '' ? $fallbackPanelUrl : ($row['panel_url'] ?? '');
    return xuiNormalizeSubBaseUrl($base);
}
function xuiBuildPanelSubLink($panelUrl, $subId, $preferredBase = ''){
    $baseUrl = xuiNormalizeSubBaseUrl($preferredBase !== '' ? $preferredBase : $panelUrl);
    $subId = trim((string)$subId);
    if($baseUrl === '' || $subId === '') return '';

    if(preg_match('#^https?://#i', $subId)){
        $parts = parse_url($subId);
        $path = $parts['path'] ?? '';
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';
        return $path === '' ? $baseUrl : $baseUrl . $path . $query . $fragment;
    }

    if($subId[0] !== '/'){
        if(strpos($subId, '/') !== false) $subId = '/' . ltrim($subId, '/');
        else $subId = '/sub/' . $subId;
    }

    return $baseUrl . $subId;
}
function xuiResolveClientSubLink($server_id, $panelUrl, $rawSubLink = '', $inbound_id = null, $client_id = '', $remark = ''){
    $rawSubLink = trim((string)$rawSubLink);
    if($rawSubLink !== '') return xuiBuildPanelSubLink($panelUrl, $rawSubLink, xuiGetServerSubBaseUrl($server_id, $panelUrl));
    return xuiGetClientSubLink($server_id, $inbound_id, $client_id, $remark);
}
function xuiFindSubscriptionString($value){
    if(is_object($value)) $value = get_object_vars($value);
    if(is_array($value)){
        // Prefer explicit subscription-like keys first.
        foreach($value as $k => $v){
            $lk = strtolower((string)$k);
            if((strpos($lk, 'sub') !== false || strpos($lk, 'subscription') !== false) && is_scalar($v)){
                $sv = trim((string)$v);
                if($sv !== '' && !in_array(strtolower($sv), ['true','false','active','disabled','enable','enabled'], true)) return $sv;
            }
        }
        foreach($value as $v){
            $found = xuiFindSubscriptionString($v);
            if($found !== '') return $found;
        }
        return '';
    }
    if(is_scalar($value)){
        $sv = trim((string)$value);
        if($sv !== '' && (preg_match('#/sub/#i', $sv) || preg_match('#^https?://#i', $sv))) return $sv;
    }
    return '';
}

function xuiResolvePanelUserSubLink($server_id, $panelUrl, $serverType, $response = null, $remark = '', $inbound_id = 0){
    global $connection;
    $serverType = strtolower((string)$serverType);
    $raw = '';

    if(is_object($response) || is_array($response)){
        $raw = xuiFindSubscriptionString($response);
    }elseif(is_string($response) && trim($response) !== ''){
        $raw = trim($response);
    }

    if($raw === '' && trim((string)$remark) !== ''){
        if($serverType === 'pasarguard' && function_exists('getPasarguardUserInfo')){
            $info = getPasarguardUserInfo($server_id, $remark);
        }elseif($serverType === 'marzban' && function_exists('getMarzbanUserInfo')){
            $info = getMarzbanUserInfo($server_id, $remark);
        }else{
            $info = null;
        }
        if(is_object($info) || is_array($info)){
            $raw = xuiFindSubscriptionString($info);
        }
    }

    if($raw === '' && $serverType !== 'pasarguard' && $serverType !== 'marzban'){
        return xuiGetClientSubLink($server_id, $inbound_id, '', $remark);
    }

    $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=? LIMIT 1");
    if($stmt){
        $stmt->bind_param('i', $server_id);
        $stmt->execute();
        $serverInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }else $serverInfo = null;

    if($serverType === 'pasarguard' && $serverInfo){
        $base = pasarguardPublicSubBase($serverInfo);
    }else{
        $base = xuiGetServerSubBaseUrl($server_id, $panelUrl);
    }
    return xuiBuildPanelSubLink($base, $raw, $base);
}

function xuiPreparePanelOrderPayload($server_id, $panelUrl, $serverType, $response, $remark, $inbound_id = 0){
    $subLink = xuiResolvePanelUserSubLink($server_id, $panelUrl, $serverType, $response, $remark, $inbound_id);
    $lookupUuid = RandomString(30);
    $token = $subLink;
    $links = [];
    if(is_object($response) && isset($response->vray_links)) $links = xuiNormalizeConfigLinks($response->vray_links);
    if(empty($links) && $subLink !== '') $links = [$subLink];
    return [
        'subLink' => $subLink,
        'token' => $token,
        'uuid' => $lookupUuid,
        'links' => $links,
        'json' => json_encode($links, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)
    ];
}
function xuiFindClientRecord($server_id, $client_id = '', $inbound_id = null, $remark = ''){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$server_info) return null;

    $response = getJson($server_id);
    if(!$response || !isset($response->obj) || !is_array($response->obj)) return null;

    $normalizedInbound = $inbound_id === null ? null : xuiNormalizeInboundId($inbound_id);
    foreach($response->obj as $row){
        $rowInboundId = xuiNormalizeInboundId($row->id ?? null);
        if($normalizedInbound !== null && $normalizedInbound !== '' && (string)$rowInboundId !== (string)$normalizedInbound) continue;
        $settings = xuiDecodeField($row->settings ?? null);
        if(!$settings || !isset($settings->clients)) continue;
        foreach($settings->clients as $client){
            $candidateId = $client->id ?? ($client->password ?? ($client->email ?? ''));
            $candidateEmail = $client->email ?? '';
            if(($client_id !== '' && (string)$candidateId === (string)$client_id) || ($remark !== '' && (string)$candidateEmail === (string)$remark)){
                $subId = $client->subId ?? '';
                return (object) [
                    'inbound' => $row,
                    'client' => $client,
                    'subId' => $subId,
                    'sub_link' => xuiBuildPanelSubLink($server_info['panel_url'], $subId, $server_info['sub_base_url'] ?? ''),
                    'panel_url' => $server_info['panel_url']
                ];
            }
        }
    }
    return null;
}
function xuiGetClientSubLink($server_id, $inbound_id = null, $client_id = '', $remark = ''){
    $found = xuiFindClientRecord($server_id, $client_id, $inbound_id, $remark);
    return $found->sub_link ?? '';
}
function xuiBotStateIsOn($botState, $key, $default = 'off'){
    return (($botState[$key] ?? $default) === 'on');
}
function xuiResolvePayAccountCount($payInfo){
    // تعداد صریح خرید گروهی در توضیحات، منبع اصلی است. در بعضی دیتابیس‌های قدیمی
    // agent_count به اشتباه 1 ذخیره می‌شود و نباید تعداد واقعی را خنثی کند.
    $desc = trim((string)($payInfo['description'] ?? ''));
    if($desc !== ''){
        if(preg_match('/__GROUP_COUNT__\s*=\s*(\d+)/i', $desc, $match)){
            $count = (int)$match[1];
            if($count > 0) return min($count, 6);
        }

        $decoded = json_decode($desc, true);
        if(json_last_error() === JSON_ERROR_NONE && is_array($decoded)){
            foreach(['account_count', 'group_count', 'agent_count', 'count'] as $key){
                if(isset($decoded[$key]) && (int)$decoded[$key] > 0) return min((int)$decoded[$key], 6);
            }
        }
    }

    $count = (int)($payInfo['agent_count'] ?? 0);
    if($count > 0) return min($count, 6);
    return 1;
}
function xuiBuildOrderLinksText($botState, $botUrl, $uniqid, $subLink = ''){
    $sections = [];
    if(xuiBotStateIsOn($botState, 'volumeWebState', 'on') && trim((string)$uniqid) !== ''){
        $sections[] = "🔋 Volume web: <code> " . $botUrl . "search.php?id=" . $uniqid . "</code>";
    }
    if(empty($sections)) return '';
    return "\n\n" . implode("\n\n", $sections);
}
function xuiChooseOrderQrPayload($botState, $configLink = '', $subLink = ''){
    $subLink = trim((string)$subLink);
    if(xuiBotStateIsOn($botState, 'qrSubState', 'off') && $subLink !== '') return $subLink;
    return trim((string)$configLink);
}
function xuiNormalizeConfigLinks($links){
    $out = [];
    if(!is_array($links)) $links = [$links];
    foreach($links as $link){
        if(is_array($link)){
            foreach(xuiNormalizeConfigLinks($link) as $nested){
                if($nested !== '') $out[] = $nested;
            }
            continue;
        }
        $link = trim((string)$link);
        if($link === '') continue;
        $out[] = $link;
    }
    return array_values(array_unique($out));
}
function xuiBuildConfigBlockHtml($botState, $serverType, $configLinks){
    if(($botState['configLinkState'] ?? 'on') == 'off' || $serverType == 'marzban' || $serverType == 'pasarguard') return '';
    $configLinks = xuiNormalizeConfigLinks($configLinks);
    if(empty($configLinks)) return '';
    $safeLinks = array_map(function($ln){
        return htmlspecialchars($ln, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }, $configLinks);
    // Use ONE <pre> block, not separate <code> tags. Telegram copies the whole block together.
    return "💝 config :
<pre>" . implode("
", $safeLinks) . "</pre>";
}
function deltaEnsureAppFilesTable(){
    global $connection;
    $connection->query("CREATE TABLE IF NOT EXISTS `bot_app_files` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `platform` VARCHAR(32) NOT NULL,
        `button_title` VARCHAR(255) NOT NULL,
        `file_id` TEXT NOT NULL,
        `file_type` VARCHAR(32) NOT NULL DEFAULT 'document',
        `caption` TEXT NULL,
        `status` TINYINT NOT NULL DEFAULT 1,
        `created_at` INT NOT NULL DEFAULT 0,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function deltaPlatformLabel($platform){
    $map = ['android'=>'📱 اندروید','windows'=>'💻 ویندوز','ios'=>'🍏 آیفون','mac'=>'🖥 مک'];
    return $map[$platform] ?? $platform;
}
function deltaGetAppFiles($activeOnly = true){
    global $connection;
    deltaEnsureAppFilesTable();
    $sql = "SELECT * FROM `bot_app_files`" . ($activeOnly ? " WHERE `status`=1" : "") . " ORDER BY `id` ASC";
    $res = $connection->query($sql);
    $rows = [];
    if($res){ while($r = $res->fetch_assoc()) $rows[] = $r; }
    return $rows;
}
function deltaBuildAppManageKeys(){
    global $buttonValues, $botState;
    deltaEnsureAppFilesTable();
    $state = (($botState['appFilesState'] ?? 'on') == 'on') ? ($buttonValues['on'] ?? 'روشن ✅') : ($buttonValues['off'] ?? 'خاموش ❌');
    $rows = [];
    $rows[] = [['text'=>$state,'callback_data'=>'toggleAppFilesState'],['text'=>'نمایش برنامه‌ها','callback_data'=>'deltach']];
    $rows[] = [['text'=>'➕ ثبت برنامه اندروید','callback_data'=>'appAdd_android']];
    $rows[] = [['text'=>'➕ ثبت برنامه ویندوز','callback_data'=>'appAdd_windows']];
    $rows[] = [['text'=>'➕ ثبت برنامه آیفون','callback_data'=>'appAdd_ios']];
    $rows[] = [['text'=>'➕ ثبت برنامه مک','callback_data'=>'appAdd_mac']];
    foreach(deltaGetAppFiles(false) as $app){
        $st = ((int)$app['status'] == 1) ? '✅' : '❌';
        $rows[] = [
            ['text'=>$st . ' ' . $app['button_title'],'callback_data'=>'appToggle_'.$app['id']],
            ['text'=>'🗑 حذف','callback_data'=>'appDelete_'.$app['id']]
        ];
    }
    $rows[] = [['text'=>$buttonValues['back_button'] ?? 'بازگشت','callback_data'=>'botSettings']];
    return json_encode(['inline_keyboard'=>$rows], 488);
}
function deltaAppendAppButtonsToRows(&$rows){
    global $botState;
    if((($botState['appFilesState'] ?? 'on') != 'on')) return;
    if(count(deltaGetAppFiles(true)) > 0){
        $rows[] = [[ 'text'=>'📲 برنامه‌های مورد نیاز', 'callback_data'=>'appList' ]];
    }
}
function deltaBuildAppListKeys(){
    global $buttonValues;
    $rows = [];
    foreach(deltaGetAppFiles(true) as $app){
        $rows[] = [[ 'text'=>$app['button_title'], 'callback_data'=>'appSend_'.$app['id'] ]];
    }
    $rows[] = [[ 'text'=>$buttonValues['back_button'] ?? 'بازگشت','callback_data'=>'mainMenu' ]];
    deltaApplyInlineButtonStyles($rows);
    return json_encode(['inline_keyboard'=>$rows], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
function deltaEnsureTutorialsTable(){
    global $connection;
    $connection->query("CREATE TABLE IF NOT EXISTS `bot_connection_tutorials` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `platform` VARCHAR(32) NOT NULL,
        `button_title` VARCHAR(255) NOT NULL,
        `content_type` VARCHAR(32) NOT NULL DEFAULT 'text',
        `file_id` TEXT NULL,
        `text_content` MEDIUMTEXT NULL,
        `caption` TEXT NULL,
        `status` TINYINT NOT NULL DEFAULT 1,
        `created_at` INT NOT NULL DEFAULT 0,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function deltaGetTutorials($activeOnly = true){
    global $connection;
    deltaEnsureTutorialsTable();
    $sql = "SELECT * FROM `bot_connection_tutorials`" . ($activeOnly ? " WHERE `status`=1" : "") . " ORDER BY `id` ASC";
    $res = $connection->query($sql);
    $rows = [];
    if($res){ while($r = $res->fetch_assoc()) $rows[] = $r; }
    return $rows;
}
function deltaAppendTutorialButtonToRows(&$rows){
    global $botState;
    if((($botState['connectionTutorialState'] ?? 'on') != 'on')) return;
    if(count(deltaGetTutorials(true)) > 0){
        $rows[] = [[ 'text'=>'📚 آموزش اتصال', 'callback_data'=>'tutorialList' ]];
    }
}
function deltaBuildTutorialListKeys(){
    global $buttonValues;
    $rows = [];
    foreach(deltaGetTutorials(true) as $item){
        $rows[] = [[ 'text'=>$item['button_title'], 'callback_data'=>'tutorialSend_'.$item['id'] ]];
    }
    $rows[] = [[ 'text'=>$buttonValues['back_button'] ?? 'بازگشت','callback_data'=>'mainMenu' ]];
    deltaApplyInlineButtonStyles($rows);
    return json_encode(['inline_keyboard'=>$rows], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
function deltaBuildTutorialManageKeys(){
    global $buttonValues, $botState;
    deltaEnsureTutorialsTable();
    $state = (($botState['connectionTutorialState'] ?? 'on') == 'on') ? ($buttonValues['on'] ?? 'روشن ✅') : ($buttonValues['off'] ?? 'خاموش ❌');
    $rows = [];
    $rows[] = [['text'=>$state,'callback_data'=>'toggleConnectionTutorialState'],['text'=>'نمایش آموزش‌ها','callback_data'=>'deltach']];
    $rows[] = [['text'=>'➕ آموزش اندروید','callback_data'=>'tutorialAdd_android']];
    $rows[] = [['text'=>'➕ آموزش آیفون','callback_data'=>'tutorialAdd_ios']];
    $rows[] = [['text'=>'➕ آموزش ویندوز','callback_data'=>'tutorialAdd_windows']];
    $rows[] = [['text'=>'➕ آموزش مک','callback_data'=>'tutorialAdd_mac']];
    foreach(deltaGetTutorials(false) as $t){
        $st = ((int)$t['status'] == 1) ? '✅' : '❌';
        $rows[] = [
            ['text'=>$st . ' ' . $t['button_title'],'callback_data'=>'tutorialToggle_'.$t['id']],
            ['text'=>'🗑 حذف','callback_data'=>'tutorialDelete_'.$t['id']]
        ];
    }
    $rows[] = [['text'=>$buttonValues['back_button'] ?? 'بازگشت','callback_data'=>'botSettings']];
    deltaApplyInlineButtonStyles($rows);
    return json_encode(['inline_keyboard'=>$rows], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
function xuiBuildOrderFallbackButtons($configLinks = [], $subLink = '', $backCallback = 'mainMenu', $lookupKey = ''){
    global $buttonValues, $botState;
    $rows = [];
    $lookupKey = substr(trim((string)$lookupKey), 0, 48);
    $configLinks = xuiNormalizeConfigLinks($configLinks);
    $subLink = trim((string)$subLink);

    if((($botState['configLinkState'] ?? 'on') !== 'off') && !empty($configLinks) && $lookupKey !== ''){
        $rows[] = [[ 'text'=>'📋 کپی کانفیگ', 'callback_data'=>'xuiCopyConfig_' . $lookupKey ]];
    }

    if((($botState['subLinkState'] ?? 'on') !== 'off') && $subLink !== ''){
        // Native Telegram copy button: pressing this copies the subscription client-side.
        // Do NOT add a callback button here; it would send the subscription again and look duplicated.
        $rows[] = [[ 'text'=>'📋 کپی لینک اشتراک', 'copy_text'=>['text'=>$subLink], 'style'=>'success' ]];
    }

    deltaAppendAppButtonsToRows($rows);
    $rows[] = [[ 'text'=>$buttonValues['back_to_main'] ?? 'بازگشت', 'callback_data'=>$backCallback ]];
    deltaApplyInlineButtonStyles($rows);
    return json_encode(['inline_keyboard'=>$rows], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
function xuiBuildOrderCopyButtons($configLinks = [], $subLink = '', $backCallback = 'mainMenu', $lookupKey = ''){
    global $buttonValues, $botState;
    $rows = [];
    $configLinks = xuiNormalizeConfigLinks($configLinks);
    $subLink = trim((string)$subLink);
    $lookupKey = substr(trim((string)$lookupKey), 0, 48);

    if((($botState['configLinkState'] ?? 'on') !== 'off') && !empty($configLinks) && $lookupKey !== ''){
        $rows[] = [[
            'text' => '📋 کپی کانفیگ',
            'callback_data' => 'xuiCopyConfig_' . $lookupKey
        ]];
    }

    if((($botState['subLinkState'] ?? 'on') !== 'off') && $subLink !== ''){
        // Native Telegram copy button: pressing this copies the subscription client-side.
        // Do NOT add a callback button here; it would send the subscription again and look duplicated.
        $rows[] = [[
            'text' => '📋 کپی لینک اشتراک',
            'copy_text' => ['text' => $subLink],
            'style' => 'success'
        ]];
    }

    deltaAppendTutorialButtonToRows($rows);
    deltaAppendAppButtonsToRows($rows);

    $rows[] = [[
        'text' => $buttonValues['back_to_main'] ?? 'بازگشت',
        'callback_data' => $backCallback
    ]];
    deltaApplyInlineButtonStyles($rows);
    return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
function xuiGetFreshOrderConfigLinks($order){
    if(!is_array($order)) return [];
    $storedLinks = xuiNormalizeConfigLinks(json_decode($order['link'] ?? '', true));

    $serverId = (int)($order['server_id'] ?? 0);
    $uuid = trim((string)($order['uuid'] ?? ''));
    $protocol = trim((string)($order['protocol'] ?? ''));
    $remark = trim((string)($order['remark'] ?? ''));
    $inboundId = (int)($order['inbound_id'] ?? 0);
    $rahgozar = !empty($order['rahgozar']);

    if($serverId > 0 && $uuid !== '' && $protocol !== ''){
        $freshLinks = getConnectionLink($serverId, $uuid, $protocol, $remark, 0, '', $inboundId, $rahgozar);
        $freshLinks = xuiNormalizeConfigLinks($freshLinks);
        if(!empty($freshLinks)) return $freshLinks;
    }

    return $storedLinks;
}
function xuiExtractOrderSubLink($order){
    // Robust subscription resolver for PasarGuard/Marzban orders.
    // Older x-ui orders can rebuild the sub from inbound/client, but PasarGuard
    // only stores a public subscription URL/token returned by the panel.
    global $connection;
    if(!is_array($order)) return '';

    $serverId = (int)($order['server_id'] ?? 0);
    $inboundId = (int)($order['inbound_id'] ?? 0);
    $uuid = trim((string)($order['uuid'] ?? ''));
    $remark = trim((string)($order['remark'] ?? ''));
    $token = trim((string)($order['token'] ?? ''));

    $serverInfo = null;
    if($serverId > 0){
        $stmt = $connection->prepare("SELECT * FROM `server_config` WHERE `id`=? LIMIT 1");
        if($stmt){
            $stmt->bind_param("i", $serverId);
            $stmt->execute();
            $serverInfo = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
    }
    $serverType = strtolower((string)($serverInfo['type'] ?? ''));

    if($serverType !== 'pasarguard' && $serverType !== 'marzban'){
        $built = xuiGetClientSubLink($serverId, $inboundId, $uuid, $remark);
        if(trim((string)$built) !== '') return trim((string)$built);
    }

    $candidates = [];
    $stored = json_decode($order['link'] ?? '', true);
    foreach(xuiNormalizeConfigLinks($stored) as $ln) $candidates[] = $ln;
    foreach([$token, $uuid] as $ln){
        $ln = trim((string)$ln);
        if($ln !== '') $candidates[] = $ln;
    }

    // If the order was created before the fix and no URL was stored, ask PasarGuard/Marzban again.
    if($serverType === 'pasarguard' && $remark !== ''){
        $info = getPasarguardUserInfo($serverId, $remark);
        $foundSub = xuiFindSubscriptionString($info);
        if($foundSub !== '') $candidates[] = $foundSub;
    }elseif($serverType === 'marzban' && $remark !== ''){
        $info = getMarzbanUserInfo($serverId, $remark);
        $foundSub = xuiFindSubscriptionString($info);
        if($foundSub !== '') $candidates[] = $foundSub;
    }

    $base = '';
    if($serverInfo){
        $base = ($serverType === 'pasarguard') ? pasarguardPublicSubBase($serverInfo) : xuiGetServerSubBaseUrl($serverId, $serverInfo['panel_url'] ?? '');
    }

    foreach($candidates as $candidate){
        $candidate = trim((string)$candidate);
        if($candidate === '') continue;
        // Accept both full subscription URLs and plain tokens.
        // Full URLs are rebuilt with the configured public subscription base.
        $link = xuiBuildPanelSubLink($base, $candidate, $base);
        if(trim((string)$link) !== '') return $link;
    }
    return '';
}
function xuiBuildOrderDeliveryText($protocol, $remark, $volume, $days, $botState, $serverType, $configLinks, $botUrl, $uniqid, $subLink = ''){
    $protocolSafe = htmlspecialchars((string)$protocol, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $remarkSafe = htmlspecialchars((string)$remark, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $volumeSafe = htmlspecialchars((string)$volume, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $daysSafe = htmlspecialchars((string)$days, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $text = "😍 <b>سفارش جدید شما</b>\n\n";
    $text .= "<blockquote>❞ <b>اطلاعات سرویس</b>\n";
    $text .= "📡 پروتکل: {$protocolSafe}\n";
    $text .= "🔮 نام سرویس: {$remarkSafe}\n";
    $text .= "🔋 حجم سرویس: {$volumeSafe} گیگ\n";
    $text .= "⏰ مدت سرویس: {$daysSafe} روز</blockquote>";

    $configLinks = xuiNormalizeConfigLinks($configLinks);
    $subLink = trim((string)$subLink);
    $linkBlock = '';

    if((($botState['configLinkState'] ?? 'on') !== 'off') && $serverType != 'marzban' && $serverType != 'pasarguard' && !empty($configLinks)){
        $safeConfigLinks = array_map(function($ln){
            return htmlspecialchars($ln, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }, $configLinks);
        // Keep the label in quote style, but keep the actual links in normal <pre> blocks.
        // Telegram clients show the native copy affordance much more reliably for <pre>
        // when it is not nested inside a blockquote.
        $linkBlock .= "

💝 <b>config :</b>
<pre><code>" . implode("
", $safeConfigLinks) . "</code></pre>";
    }

    if((($botState['subLinkState'] ?? 'on') !== 'off') && $subLink !== ''){
        // Put subscription in a standalone code block so Telegram shows copy behavior.
        $linkBlock .= "

🌐 <b>subscription :</b>
<code>" . htmlspecialchars($subLink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>";
    }

    $extra = trim(xuiBuildOrderLinksText($botState, $botUrl, $uniqid, $subLink));
    if($extra !== ''){
        $linkBlock .= "

" . $extra;
    }

    if(trim($linkBlock) !== ''){
        $text .= "

<blockquote>❞ <b>لینک های اتصال</b></blockquote>" . $linkBlock;
    }

    $text .= "\n\nبا لمس کردن هر یک از لینک ها، خودکار کپی میشوند.";
    $text .= "\n\n⚠️جهت افزودن لینک حتما حتما وی پی ان خاموش باشه و برنامتون اخرین نسخه باشه (میتوانید اخرین نسخه رو از دکمه های زیر دریافت کنید) در غیر این صورت لینک اضافه نمیشه و پیغام شکست دریافت میکنید⚠️";

    return $text;
}
function xuiBuildQrBackgroundImage($file){
    $bid = (int)($GLOBALS['currentBotInstanceId'] ?? 0);
    // Cron starts in settings/, webhook requests start in the project root.
    $bgPath = deltaQrBackgroundPath($bid);
    $backgroundImage = @imagecreatefromjpeg($bgPath);
    $qrImage = @imagecreatefrompng($file);
    if(!$backgroundImage || !$qrImage) return false;
    $qrSize = ['width' => imagesx($qrImage), 'height' => imagesy($qrImage)];
    imagecopy($backgroundImage, $qrImage, 300, 300, 0, 0, $qrSize['width'], $qrSize['height']);
    imagepng($backgroundImage, $file);
    imagedestroy($backgroundImage);
    imagedestroy($qrImage);
    return true;
}
function xuiSendOrderDeliveryPhoto($chatId, $protocol, $remark, $volume, $days, $botState, $serverType, $configLinks, $botUrl, $uniqid, $subLink = '', $backCallback = 'mainMenu'){
    $configLinks = xuiNormalizeConfigLinks($configLinks);
    $primaryPayload = xuiChooseOrderQrPayload($botState, $configLinks[0] ?? '', $subLink);
    $caption = xuiBuildOrderDeliveryText($protocol, $remark, $volume, $days, $botState, $serverType, $configLinks, $botUrl, $uniqid, $subLink);
    $keyboard = xuiBuildOrderCopyButtons($configLinks, $subLink, $backCallback, $uniqid);
    if(trim((string)$primaryPayload) === '') return sendMessage($caption, $keyboard, 'HTML', $chatId);
    $file = RandomString() . '.png';
    QRcode::png($primaryPayload, $file, 'L', 11, 0);
    addBorderImage($file);
    xuiBuildQrBackgroundImage($file);
    $res = sendPhoto($file, $caption, $keyboard, 'HTML', $chatId);
    if((!is_object($res) || empty($res->ok)) && trim((string)$caption) !== ''){
        // Telegram may reject the photo or an inline keyboard. First try text with keyboard,
        // then text without keyboard so delivery never silently disappears.
        $res = sendMessage($caption, $keyboard, 'HTML', $chatId);
        if(!is_object($res) || empty($res->ok)){
            $res = sendMessage($caption, null, 'HTML', $chatId);
        }
    }
    if(file_exists($file)) @unlink($file);
    return $res;
}
function xuiFinalizeCreateResponse($server_id, $client_id, $inbound_id, $remark, $rawResponse, $generatedSubId = ''){
    $rawResponse = is_string($rawResponse) ? trim($rawResponse) : '';
    $decoded = null;
    if($rawResponse !== '') $decoded = json_decode($rawResponse);

    if($decoded && isset($decoded->success) && $decoded->success){
        if(empty($decoded->sub_link)){
            if($generatedSubId !== ''){
                $found = xuiFindClientRecord($server_id, $client_id, $inbound_id, $remark);
                $decoded->sub_link = $found ? $found->sub_link : '';
                if(empty($decoded->sub_link)){
                    $stmt = $GLOBALS['connection']->prepare("SELECT panel_url, sub_base_url FROM server_config WHERE id=?");
                    $stmt->bind_param("i", $server_id);
                    $stmt->execute();
                    $panelRow = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    $decoded->sub_link = xuiBuildPanelSubLink($panelRow['panel_url'] ?? '', $generatedSubId, $panelRow['sub_base_url'] ?? '');
                }
            } else {
                $decoded->sub_link = xuiGetClientSubLink($server_id, $inbound_id, $client_id, $remark);
            }
        }
        return $decoded;
    }

    $found = xuiFindClientRecord($server_id, $client_id, $inbound_id, $remark);
    if($found){
        return (object) [
            'success' => true,
            'msg' => isset($decoded->msg) ? $decoded->msg : ($rawResponse !== '' ? $rawResponse : 'created-with-fallback'),
            'sub_link' => $found->sub_link,
            'obj' => $found
        ];
    }

    if($decoded) return $decoded;
    return (object) [
        'success' => false,
        'msg' => $rawResponse !== '' ? $rawResponse : 'empty response from panel'
    ];
}
function addBorderImage($add){
    $border = 30;
    $im = ImageCreateFromPNG($add);
    $width = ImageSx($im);
    $height = ImageSy($im);
    $img_adj_width = $width + 2 * $border;
    $img_adj_height = $height + 2 * $border;
    $newimage = imagecreatetruecolor($img_adj_width, $img_adj_height);
    $border_color = imagecolorallocate($newimage, 255, 255, 255);
    imagefilledrectangle($newimage, 0, 0, $img_adj_width, $img_adj_height, $border_color);
    imageCopyResized($newimage, $im, $border, $border, 0, 0, $width, $height, $width, $height);
    ImagePNG($newimage, $add, 5);
}
function sumerize($amount){
    $gb = $amount / (1024 * 1024 * 1024);
    if($gb > 1){
      return round($gb,2) . " گیگابایت"; 
    }
    else{
        $gb *= 1024;
        return round($gb,2) . " مگابایت";
    }

}

function sumerize2($amount){
    $gb = $amount / (1024 * 1024 * 1024);
    return round($gb,2);
}
function deleteClient($server_id, $inbound_id, $uuid, $delete = 0){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $panel_url = $server_info['panel_url'];
    $serverType = $server_info['type'];

    $response = getJson($server_id);
    if(!$response) return null;
    $response = $response->obj;
    $old_data = []; $oldclientstat = [];
    foreach($response as $row){
        if($row->id == $inbound_id) {
            $settings = xuiDecodeField($row->settings);
            $clients = $settings->clients;

            $clientsStates = $row->clientStats;
            foreach($clients as $key => $client){
                if($client->id == $uuid || $client->password == $uuid){
                    $old_data = $client;
                    unset($clients[$key]);
                    $email = $client->email;
                    $emails = array_column($clientsStates,'email');
                    $emailKey = array_search($email,$emails);
                    
                    $total = $clientsStates[$emailKey]->total;
                    $up = $clientsStates[$emailKey]->up;
                    $enable = $clientsStates[$emailKey]->enable;
                    $down = $clientsStates[$emailKey]->down; 
                    break;
                }
            }
        }
    }
    $settings->clients = $clients;
    $settings = json_encode($settings);
	
    if($delete == 1){
        $dataArr = array('up' => $row->up,'down' => $row->down,'total' => $row->total,'remark' => $row->remark,'enable' => 'true',
        'expiryTime' => $row->expiryTime, 'listen' => '','port' => $row->port,'protocol' => $row->protocol,'settings' => $settings,
        'streamSettings' => $row->streamSettings, 'sniffing' => $row->sniffing);

        $serverName = $server_info['username'];
        $serverPass = $server_info['password'];
        
        $loginUrl = $panel_url . '/login';
        
        $postFields = array(
            "username" => $serverName,
            "password" => $serverPass
            );
            
        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $loginUrl);
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($curl, CURLOPT_POST, 1);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
        curl_setopt($curl, CURLOPT_HEADER, 1);
        $response = curl_exec($curl);
        
        $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        $header = substr($response, 0, $header_size);
        $body = substr($response, $header_size);
        preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
        $cookies = array();
        foreach($matches[1] as $item) {
            parse_str($item, $cookie);
            $cookies = array_merge($cookies, $cookie);
        }
        
        $loginResponse = json_decode($body,true);
        
        if(!$loginResponse['success']){
            curl_close($curl);
            return $loginResponse;
        }
        
        if($serverType == "sanaei" || $serverType == "alireza"){
            if($serverType == "sanaei") $url = "$panel_url/panel/inbound/" . $inbound_id . "/delClient/" . rawurlencode($uuid);
            elseif($serverType == "alireza") $url = "$panel_url/xui/inbound/" . $inbound_id . "/delClient/" . rawurlencode($uuid);

            curl_setopt_array($curl, array(
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => '',
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => $dataArr,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HEADER => false,
                CURLOPT_HTTPHEADER => array(
                    'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
                    'Accept:  application/json, text/plain, */*',
                    'Accept-Language:  en-US,en;q=0.5',
                    'Accept-Encoding:  gzip, deflate',
                    'X-Requested-With:  XMLHttpRequest',
                    'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
                )
            ));
        }else{
            curl_setopt_array($curl, array(
                CURLOPT_URL => "$panel_url/xui/inbound/update/$inbound_id",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => '',
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_CONNECTTIMEOUT => 15,  
                CURLOPT_TIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => $dataArr,
                CURLOPT_HEADER => false,
                CURLOPT_HTTPHEADER => array(
                    'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
                    'Accept:  application/json, text/plain, */*',
                    'Accept-Language:  en-US,en;q=0.5',
                    'Accept-Encoding:  gzip, deflate',
                    'X-Requested-With:  XMLHttpRequest',
                    'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
                )
            ));
        }
        
        $response = curl_exec($curl);
        curl_close($curl);
    }	
    return ['id' => $old_data->id,'expiryTime' => $old_data->expiryTime, 'limitIp' => $old_data->limitIp, 'flow' => $old_data->flow, 'total' => $total, 'up' => $up, 'down' => $down,];

}
function editInboundRemark($server_id, $uuid, $newRemark){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];
    $serverType = $server_info['type'];

    $response = getJson($server_id);
    if(!$response) return null;
    $response = $response->obj;
    foreach($response as $row){
        $clients = xuiDecodeField($row->settings)->clients;
        if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
            $inbound_id = $row->id;
            $total = $row->total;
            $up = $row->up;
            $down = $row->down;
            $expiryTime = $row->expiryTime;
            $port = $row->port;
            $netType = xuiDecodeField($row->streamSettings)->network;
            break;
        }
    }


    $dataArr = array('up' => $up,'down' => $down,'total' => $total,'remark' => $newRemark,'enable' => 'true',
        'expiryTime' => $row->expiryTime, 'listen' => '','port' => $row->port,'protocol' => $row->protocol,'settings' => $row->settings,
        'streamSettings' => $row->streamSettings, 'sniffing' => $row->sniffing);


    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    
    $loginUrl = $panel_url . '/login';
    
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
        );
        
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);

    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }
    
    $loginResponse = json_decode($body,true);
    if(!$loginResponse['success']){
        curl_close($curl);
        return $loginResponse;
    }

    if($serverType == "sanaei") $url = "$panel_url/panel/inbound/update/$inbound_id";
    else $url = "$panel_url/xui/inbound/update/$inbound_id";

    curl_setopt_array($curl, array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_CONNECTTIMEOUT => 15,      // timeout on connect
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => $dataArr,
        CURLOPT_HEADER => false,
        CURLOPT_HTTPHEADER => array(
            'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
            'Accept:  application/json, text/plain, */*',
            'Accept-Language:  en-US,en;q=0.5',
            'Accept-Encoding:  gzip, deflate',
            'X-Requested-With:  XMLHttpRequest',
            'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
        )
    ));

    $response = curl_exec($curl);
    curl_close($curl);
    return $response = json_decode($response);
}
function editInboundTraffic($server_id, $uuid, $volume, $days, $editType = null){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];
    $serverType = $server_info['type'];

    $response = getJson($server_id);
    if(!$response) return null;
    $response = $response->obj;
    foreach($response as $row){
        $clients = xuiDecodeField($row->settings)->clients;
        if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
            $inbound_id = $row->id;
            $total = $row->total;
            $up = $row->up;
            $down = $row->down;
            $expiryTime = $row->expiryTime;
            $port = $row->port;
            $netType = xuiDecodeField($row->streamSettings)->network;
            
            $email = $clients[0]->email;

            break;
        }
    }
    if($days != 0) {
        $now_microdate = floor(microtime(true) * 1000);
        $extend_date = (864000 * $days * 100);
        if($editType == "renew") $expire_microdate = $now_microdate + $extend_date;
        else $expire_microdate = ($now_microdate > $expiryTime) ? $now_microdate + $extend_date : $expiryTime + $extend_date;
    }

    if($volume != 0){
        $leftGB = $total - $up - $down;
        $extend_volume = floor($volume * 1073741824);
        if($editType == "renew"){
            $total = $extend_volume;
            $up = 0;
            $down = 0;
            $volume = $extend_volume;
            if($serverType == "sanaei" || $serverType == "alireza") resetClientTraffic($server_id, $email, $inbound_id);
            else resetClientTraffic($server_id, $email);
        }
        else $total = ($leftGB > 0) ? $total + $extend_volume : $extend_volume;
    }

    $dataArr = array('up' => $up,'down' => $down,'total' => is_null($total) ? $row->total : $total,'remark' => $row->remark,'enable' => 'true',
        'expiryTime' => is_null($expire_microdate) ? $row->expiryTime : $expire_microdate, 'listen' => '','port' => $row->port,'protocol' => $row->protocol,'settings' => $row->settings,
        'streamSettings' => $row->streamSettings, 'sniffing' => $row->sniffing);


    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    
    $loginUrl = $panel_url . '/login';
    
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
        );
        
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);
    
    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }

    $loginResponse = json_decode($body,true);
    if(!$loginResponse['success']){
        curl_close($curl);
        return $loginResponse;
    }

    if($serverType == "sanaei") $url = "$panel_url/panel/inbound/update/$inbound_id";
    else $url = "$panel_url/xui/inbound/update/$inbound_id";

    $phost = str_ireplace('https://','',str_ireplace('http://','',$panel_url));
    curl_setopt_array($curl, array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_CONNECTTIMEOUT => 15,      // timeout on connect
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => $dataArr,
        CURLOPT_HEADER => false,
        CURLOPT_HTTPHEADER => array(
            'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
            'Accept:  application/json, text/plain, */*',
            'Accept-Language:  en-US,en;q=0.5',
            'Accept-Encoding:  gzip, deflate',
            'X-Requested-With:  XMLHttpRequest',
            'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
        )
    ));

    $response = curl_exec($curl);
    curl_close($curl);
    resetIpLog($server_id, $email);
    return $response = json_decode($response);
}
function changeInboundState($server_id, $uuid){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];
    $serverType = $server_info['type'];

    $response = getJson($server_id);
    if(!$response) return null;
    $response = $response->obj;
    foreach($response as $row){
        $settings = xuiDecodeAssoc($row->settings);
        $clients = $settings['clients'];
        if($clients[0]['id'] == $uuid || $clients[0]['password'] == $uuid) {
            $inbound_id = $row->id;
            $enable = $row->enable;
            break;
        }
    }
    
    if(!isset($settings['clients'][0]['subId']) && ($serverType == "sanaei" || $serverType == "alireza")) $settings['clients'][0]['subId'] = RandomString(16);
    if(!isset($settings['clients'][0]['enable']) && ($serverType == "sanaei" || $serverType == "alireza")) $settings['clients'][0]['enable'] = true;

    $settings['clients'] = array_values($settings['clients']);
    $settings = json_encode($settings,488);

    $newEnable = $enable == true?false:true;
    
    $dataArr = array('up' => $row->up,'down' => $row->down,'total' => $row->total,'remark' => $row->remark,'enable' => $newEnable,
        'expiryTime' => $row->expiryTime, 'listen' => '','port' => $row->port,'protocol' => $row->protocol,'settings' => $settings,
        'streamSettings' => $row->streamSettings, 'sniffing' => $row->sniffing);


    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    
    $loginUrl = $panel_url . '/login';
    
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
        );
        
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);
    
    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }


    $loginResponse = json_decode($body,true);
    if(!$loginResponse['success']){
        curl_close($curl);
        return $loginResponse;
    }

    if($serverType == "sanaei") $url = "$panel_url/panel/inbound/update/$inbound_id";
    else $url = "$panel_url/xui/inbound/update/$inbound_id";

    $phost = str_ireplace('https://','',str_ireplace('http://','',$panel_url));
    curl_setopt_array($curl, array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_CONNECTTIMEOUT => 15,      // timeout on connect
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => $dataArr,
        CURLOPT_HEADER => false,
        CURLOPT_HTTPHEADER => array(
            'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
            'Accept:  application/json, text/plain, */*',
            'Accept-Language:  en-US,en;q=0.5',
            'Accept-Encoding:  gzip, deflate',
            'X-Requested-With:  XMLHttpRequest',
            'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
        )
    ));

    $responseRaw = curl_exec($curl);
    $curlErr = curl_error($curl);
    curl_close($curl);

    $response = json_decode($responseRaw);
    if(!is_object($response)) return (object) ['success'=>false, 'msg'=>($curlErr ?: 'پاسخ نامعتبر از پنل'), 'raw'=>$responseRaw];
    return $response;

}
function renewInboundUuid($server_id, $uuid){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];
    $serverType = $server_info['type'];

    $response = getJson($server_id);
    if(!$response) return null;
    $response = $response->obj;
    foreach($response as $row){
        $settings = xuiDecodeAssoc($row->settings);
        $clients = $settings['clients'];
        if($clients[0]['id'] == $uuid || $clients[0]['password'] == $uuid) {
            $inbound_id = $row->id;
            $total = $row->total;
            $up = $row->up;
            $down = $row->down;
            $expiryTime = $row->expiryTime;
            $port = $row->port;
            $protocol = $row->protocol;
            $netType = xuiDecodeField($row->streamSettings)->network;
            break;
        }
    }
    
    $newUuid = generateRandomString(42,$protocol); 
    if($protocol == "trojan") $settings['clients'][0]['password'] = $newUuid;
    else $settings['clients'][0]['id'] = $newUuid;
    if(!isset($settings['clients'][0]['subId']) && ($serverType == "sanaei" || $serverType == "alireza")) $settings['clients'][0]['subId'] = RandomString(16);
    if(!isset($settings['clients'][0]['enable']) && ($serverType == "sanaei" || $serverType == "alireza")) $settings['clients'][0]['enable'] = true;

    $settings['clients'] = array_values($settings['clients']);
    $settings = json_encode($settings,488);


    $dataArr = array('up' => $row->up,'down' => $row->down,'total' => $row->total,'remark' => $row->remark,'enable' => 'true',
        'expiryTime' => $row->expiryTime, 'listen' => '','port' => $row->port,'protocol' => $row->protocol,'settings' => $settings,
        'streamSettings' => $row->streamSettings, 'sniffing' => $row->sniffing);


    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    
    $loginUrl = $panel_url . '/login';
    
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
        );
        
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);

    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }

    $loginResponse = json_decode($body,true);
    if(!$loginResponse['success']){
        curl_close($curl);
        return $loginResponse;
    }

    if($serverType == "sanaei") $url = "$panel_url/panel/inbound/update/$inbound_id";
    else $url = "$panel_url/xui/inbound/update/$inbound_id";

    $phost = str_ireplace('https://','',str_ireplace('http://','',$panel_url));
    curl_setopt_array($curl, array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_CONNECTTIMEOUT => 15,      // timeout on connect
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => $dataArr,
        CURLOPT_HEADER => false,
        CURLOPT_HTTPHEADER => array(
            'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
            'Accept:  application/json, text/plain, */*',
            'Accept-Language:  en-US,en;q=0.5',
            'Accept-Encoding:  gzip, deflate',
            'X-Requested-With:  XMLHttpRequest',
            'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
        )
    ));

    $responseRaw = curl_exec($curl);
    $curlErr = curl_error($curl);
    curl_close($curl);
    $response = json_decode($responseRaw);
    if(!is_object($response)) return (object) ['success'=>false, 'msg'=>($curlErr ?: 'پاسخ نامعتبر از پنل'), 'raw'=>$responseRaw];
    $response->newUuid = $newUuid;
    return $response;

}
function changeClientState($server_id, $inbound_id, $uuid){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $panel_url = $server_info['panel_url'];
    $serverType = $server_info['type'];

    $response = getJson($server_id);
    if(!$response) return null;
    $response = $response->obj;
    $client_key = -1;
    foreach($response as $row){
        if($row->id == $inbound_id) {
            $settings = xuiDecodeAssoc($row->settings);
            $clients = $settings['clients'];
            
            foreach($clients as $key => $client){
                if($client['id'] == $uuid || $client['password'] == $uuid){
                    $client_key = $key;
                    $enable = $client['enable'];
                    break;
                }
            }
        }
    }
    if($client_key == -1) return null;
    
    if(!isset($settings['clients'][$client_key]['subId']) && ($serverType == "sanaei" || $serverType == "alireza")) $settings['clients'][$client_key]['subId'] = RandomString(16);
    $settings['clients'][$client_key]['enable'] = $enable == true?false:true;

    $settings['clients'] = array_values($settings['clients']);
    $settings = json_encode($settings,488);
    $dataArr = array('up' => $row->up,'down' => $row->down,'total' => $row->total,'remark' => $row->remark,'enable' => 'true',
        'expiryTime' => $row->expiryTime, 'listen' => '','port' => $row->port,'protocol' => $row->protocol,'settings' => $settings,
        'streamSettings' => $row->streamSettings, 'sniffing' => $row->sniffing);

    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    
    $loginUrl = $panel_url . '/login';
    
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
        );
        
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);

    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }

    $loginResponse = json_decode($body,true);
    if(!$loginResponse['success']){
        curl_close($curl);
        return $loginResponse;
    }

    if($serverType == "sanaei" || $serverType == "alireza"){
        
        $newSetting = array();
        $newSetting['clients'][] = $editedClient;
        $newSetting = json_encode($newSetting);

        $dataArr = array(
            "id"=>$inbound_id,
            "settings" => $newSetting
            );
            
        if($serverType == "sanaei") $url = "$panel_url/panel/inbound/updateClient/" . rawurlencode($uuid);
        else $url = "$panel_url/xui/inbound/updateClient/" . rawurlencode($uuid);
        
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $dataArr,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => array(
                'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
                'Accept:  application/json, text/plain, */*',
                'Accept-Language:  en-US,en;q=0.5',
                'Accept-Encoding:  gzip, deflate',
                'X-Requested-With:  XMLHttpRequest',
                'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
            )
        ));
    }else{
        curl_setopt_array($curl, array(
            CURLOPT_URL => "$panel_url/xui/inbound/update/$inbound_id",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $dataArr,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => array(
                'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
                'Accept:  application/json, text/plain, */*',
                'Accept-Language:  en-US,en;q=0.5',
                'Accept-Encoding:  gzip, deflate',
                'X-Requested-With:  XMLHttpRequest',
                'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
            )
        ));
    }

    $responseRaw = curl_exec($curl);
    $curlErr = curl_error($curl);
    $response = json_decode($responseRaw);
    curl_close($curl);
    if(!is_object($response)) return (object) ['success'=>false, 'msg'=>($curlErr ?: 'پاسخ نامعتبر از پنل'), 'raw'=>$responseRaw];
    return $response;

}
function renewClientUuid($server_id, $inbound_id, $uuid){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $panel_url = $server_info['panel_url'];
    $serverType = $server_info['type'];

    $response = getJson($server_id);
    if(!$response) return null;
    $response = $response->obj;
    $client_key = -1;
    foreach($response as $row){
        if($row->id == $inbound_id) {
            $settings = xuiDecodeAssoc($row->settings);
            $clients = $settings['clients'];
            
            foreach($clients as $key => $client){
                if($client['id'] == $uuid || $client['password'] == $uuid){
                    $protocol = $row->protocol;
                    $client_key = $key;
                    break;
                }
            }
        }
    }
    if($client_key == -1) return null;
    
    $newUuid = generateRandomString(42,$protocol); 
    if($protocol == "trojan") $settings['clients'][$client_key]['password'] = $newUuid;
    else $settings['clients'][$client_key]['id'] = $newUuid;
    if(!isset($settings['clients'][$client_key]['subId']) && ($serverType == "sanaei" || $serverType == "alireza")) $settings['clients'][$client_key]['subId'] = RandomString(16);
    if(!isset($settings['clients'][$client_key]['enable']) && ($serverType == "sanaei" || $serverType == "alireza")) $settings['clients'][$client_key]['enable'] = true;

    $settings['clients'] = array_values($settings['clients']);
    $settings = json_encode($settings,488);
    $dataArr = array('up' => $row->up,'down' => $row->down,'total' => $row->total,'remark' => $row->remark,'enable' => 'true',
        'expiryTime' => $row->expiryTime, 'listen' => '','port' => $row->port,'protocol' => $row->protocol,'settings' => $settings,
        'streamSettings' => $row->streamSettings, 'sniffing' => $row->sniffing);

    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    
    $loginUrl = $panel_url . '/login';
    
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
        );
        
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);

    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }

    $loginResponse = json_decode($body,true);
    if(!$loginResponse['success']){
        curl_close($curl);
        return $loginResponse;
    }

    if($serverType == "sanaei" || $serverType == "alireza"){
        
        $newSetting = array();
        $newSetting['clients'][] = $editedClient;
        $newSetting = json_encode($newSetting);

        $dataArr = array(
            "id"=>$inbound_id,
            "settings" => $newSetting
            );
            
        if($serverType == "sanaei") $url = "$panel_url/panel/inbound/updateClient/" . rawurlencode($uuid);
        else $url = "$panel_url/xui/inbound/updateClient/" . rawurlencode($uuid);
        
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $dataArr,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => array(
                'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
                'Accept:  application/json, text/plain, */*',
                'Accept-Language:  en-US,en;q=0.5',
                'Accept-Encoding:  gzip, deflate',
                'X-Requested-With:  XMLHttpRequest',
                'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
            )
        ));
    }else{
        curl_setopt_array($curl, array(
            CURLOPT_URL => "$panel_url/xui/inbound/update/$inbound_id",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $dataArr,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => array(
                'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
                'Accept:  application/json, text/plain, */*',
                'Accept-Language:  en-US,en;q=0.5',
                'Accept-Encoding:  gzip, deflate',
                'X-Requested-With:  XMLHttpRequest',
                'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
            )
        ));
    }

    $responseRaw = curl_exec($curl);
    $curlErr = curl_error($curl);
    $response = json_decode($responseRaw);
    curl_close($curl);
    if(!is_object($response)) return (object) ['success'=>false, 'msg'=>($curlErr ?: 'پاسخ نامعتبر از پنل'), 'raw'=>$responseRaw];
    $response->newUuid = $newUuid;
    return $response;

}
function editClientRemark($server_id, $inbound_id, $uuid, $newRemark){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $panel_url = $server_info['panel_url'];
    $serverType = $server_info['type'];

    $response = getJson($server_id);
    if(!$response) return null;
    $response = $response->obj;
    $client_key = 0;
    foreach($response as $row){
        if($row->id == $inbound_id) {
            $settings = xuiDecodeAssoc($row->settings);
            $clients = $settings['clients'];
            
            $clientsStates = $row->clientStats;
            foreach($clients as $key => $client){
                if($client['id'] == $uuid || $client['password'] == $uuid){
                    $client_key = $key;
                    $email = $client['email'];
                    $emails = array_column($clientsStates,'email');
                    $emailKey = array_search($email,$emails);
                    
                    $total = $clientsStates[$emailKey]->total;
                    $up = $clientsStates[$emailKey]->up;
                    $enable = $clientsStates[$emailKey]->enable;
                    $down = $clientsStates[$emailKey]->down; 
                    break;
                }
            }
        }
    }
    $settings['clients'][$client_key]['email'] = $newRemark;
    if(!isset($settings['clients'][$client_key]['subId']) && ($serverType == "sanaei" || $serverType == "alireza")) $settings['clients'][$client_key]['subId'] = RandomString(16);
    if(!isset($settings['clients'][$client_key]['enable']) && ($serverType == "sanaei" || $serverType == "alireza")) $settings['clients'][$client_key]['enable'] = true;

    $settings['clients'] = array_values($settings['clients']);
    $settings = json_encode($settings);
    $dataArr = array('up' => $row->up,'down' => $row->down,'total' => $row->total,'remark' => $row->remark,'enable' => 'true',
        'expiryTime' => $row->expiryTime, 'listen' => '','port' => $row->port,'protocol' => $row->protocol,'settings' => $settings,
        'streamSettings' => $row->streamSettings, 'sniffing' => $row->sniffing);

    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    
    $loginUrl = $panel_url . '/login';
    
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
        );
         
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);

    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }

    $loginResponse = json_decode($body,true);
    if(!$loginResponse['success']){
        curl_close($curl);
        return $loginResponse; 
    } 

    if($serverType == "sanaei" || $serverType == "alireza"){
        
        $newSetting = array();
        $newSetting['clients'][] = $editedClient;
        $newSetting = json_encode($newSetting);

        $dataArr = array(
            "id"=>$inbound_id,
            "settings" => $newSetting
            );
            
        if($serverType == "sanaei") $url = "$panel_url/panel/inbound/updateClient/" . rawurlencode($uuid);
        else $url = "$panel_url/xui/inbound/updateClient/" . rawurlencode($uuid);
        
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $dataArr,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => array(
                'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
                'Accept:  application/json, text/plain, */*',
                'Accept-Language:  en-US,en;q=0.5',
                'Accept-Encoding:  gzip, deflate',
                'X-Requested-With:  XMLHttpRequest',
                'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
            )
        ));
    }else{
        curl_setopt_array($curl, array(
            CURLOPT_URL => "$panel_url/xui/inbound/update/$inbound_id",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $dataArr,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => array(
                'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
                'Accept:  application/json, text/plain, */*',
                'Accept-Language:  en-US,en;q=0.5',
                'Accept-Encoding:  gzip, deflate',
                'X-Requested-With:  XMLHttpRequest',
                'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
            )
        ));
    }

    $response = curl_exec($curl);
    curl_close($curl);
    return $response = json_decode($response);

}
function editClientTraffic($server_id, $inbound_id, $uuid, $volume, $days, $editType = null){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $panel_url = $server_info['panel_url'];
    $serverType = $server_info['type'];

    $response = getJson($server_id);
    if(!$response) return null;
    $response = $response->obj;
    $client_key = 0;
    $clientFound = false;
    foreach($response as $row){
        if($row->id == $inbound_id) {
            $settings = xuiDecodeAssoc($row->settings);
            $clients = $settings['clients'];
            
            $clientsStates = $row->clientStats;
            foreach($clients as $key => $client){
                if($client['id'] == $uuid || $client['password'] == $uuid){
                    $client_key = $key;
                    $clientFound = true;
                    $email = $client['email'];
                    $emails = array_column($clientsStates,'email');
                    $emailKey = array_search($email,$emails);
                    
                    $total = $clientsStates[$emailKey]->total;
                    $up = $clientsStates[$emailKey]->up;
                    $enable = $clientsStates[$emailKey]->enable;
                    $down = $clientsStates[$emailKey]->down; 
                    break;
                }
            }
        }
    }
    if(!$clientFound) return (object)['success'=>false,'msg'=>'Client not found in panel'];
    if($volume != 0){
        $client_total = $settings['clients'][$client_key]['totalGB'];// - $up - $down;
        $extend_volume = floor($volume * 1073741824);
        $volume = ($client_total > 0) ? $client_total + $extend_volume : $extend_volume;
        if($editType == "renew"){
            $volume = $extend_volume;
            if($serverType == "sanaei" || $serverType == "alireza") resetClientTraffic($server_id, $email, $inbound_id);
            else resetClientTraffic($server_id, $email);
        }
        $settings['clients'][$client_key]['totalGB'] = $volume;
        if(!isset($settings['clients'][$client_key]['subId']) && ($serverType == "sanaei" || $serverType == "alireza")) $settings['clients'][$client_key]['subId'] = RandomString(16);
        if(!isset($settings['clients'][$client_key]['enable']) && ($serverType == "sanaei" || $serverType == "alireza")) $settings['clients'][$client_key]['enable'] = true;
    }
    
    if($days != 0){
        $expiryTime = $settings['clients'][$client_key]['expiryTime'];
        $now_microdate = floor(microtime(true) * 1000);
        $extend_date = (864000 * $days * 100);
        if($editType == "renew") $expire_microdate = $now_microdate + $extend_date;
        else $expire_microdate = ($now_microdate > $expiryTime) ? $now_microdate + $extend_date : $expiryTime + $extend_date;
        $settings['clients'][$client_key]['expiryTime'] = $expire_microdate;
        if(!isset($settings['clients'][$client_key]['subId']) && ($serverType == "sanaei" || $serverType == "alireza")) $settings['clients'][$client_key]['subId'] = RandomString(16);
        if(!isset($settings['clients'][$client_key]['enable']) && ($serverType == "sanaei" || $serverType == "alireza")) $settings['clients'][$client_key]['enable'] = true;
    }
    $settings['clients'] = array_values($settings['clients']);
    $editedClient = $settings['clients'][$client_key];
    $settings = json_encode($settings);
    $dataArr = array('up' => $row->up,'down' => $row->down,'total' => $row->total,'remark' => $row->remark,'enable' => 'true',
        'expiryTime' => $row->expiryTime, 'listen' => '','port' => $row->port,'protocol' => $row->protocol,'settings' => $settings,
        'streamSettings' => $row->streamSettings, 'sniffing' => $row->sniffing);

    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    
    $loginUrl = $panel_url . '/login';
    
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
        );
         
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);
    
    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }

    $loginResponse = json_decode($body,true);
    if(!$loginResponse['success']){
        curl_close($curl);
        return $loginResponse; 
    } 

    if($serverType == "sanaei" || $serverType == "alireza"){
        
        $newSetting = array();
        $newSetting['clients'][] = $editedClient;
        $newSetting = json_encode($newSetting);

        $dataArr = array(
            "id"=>$inbound_id,
            "settings" => $newSetting
            );
            
        if($serverType == "sanaei") $url = "$panel_url/panel/inbound/updateClient/" . rawurlencode($uuid);
        else $url = "$panel_url/xui/inbound/updateClient/" . rawurlencode($uuid);
        
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $dataArr,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => array(
                'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
                'Accept:  application/json, text/plain, */*',
                'Accept-Language:  en-US,en;q=0.5',
                'Accept-Encoding:  gzip, deflate',
                'X-Requested-With:  XMLHttpRequest',
                'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
            )
        ));
    }else{
        curl_setopt_array($curl, array(
            CURLOPT_URL => "$panel_url/xui/inbound/update/$inbound_id",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $dataArr,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => array(
                'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
                'Accept:  application/json, text/plain, */*',
                'Accept-Language:  en-US,en;q=0.5',
                'Accept-Encoding:  gzip, deflate',
                'X-Requested-With:  XMLHttpRequest',
                'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
            )
        ));
    }

    $response = curl_exec($curl);
    curl_close($curl);
    resetIpLog($server_id, $email);
    return $response = json_decode($response);

}
function deleteInbound($server_id, $uuid, $delete = 0){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $panel_url = $server_info['panel_url'];
    $serverType = $server_info['type'];

    $response = getJson($server_id);
    if(!$response) return null;
    $response = $response->obj;
    foreach($response as $row){
        $clients = xuiDecodeField($row->settings)->clients;
        if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
            $inbound_id = $row->id;
            $protocol = $row->protocol;
            $uniqid = ($protocol == 'trojan') ? xuiDecodeField($row->settings)->clients[0]->password : xuiDecodeField($row->settings)->clients[0]->id;
            $netType = xuiDecodeField($row->streamSettings)->network;
            $oldData = [
                'total' => $row->total,
                'up' => $row->up,
                'down' => $row->down,
                'volume' => ((int)$row->total - (int)$row->up - (int)$row->down),
                'port' => $row->port,
                'protocol' => $protocol,
                'expiryTime' => $row->expiryTime,
                'uniqid' => $uniqid,
                'netType' => $netType,
                'security' => xuiDecodeField($row->streamSettings)->security,
            ];
            break;
        }
    }
    if($delete == 1){
        $serverName = $server_info['username'];
        $serverPass = $server_info['password'];
        
        $loginUrl = $panel_url . '/login';
        
        $postFields = array(
            "username" => $serverName,
            "password" => $serverPass
            );
            
        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $loginUrl);
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($curl, CURLOPT_POST, 1);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
        curl_setopt($curl, CURLOPT_HEADER, 1);
        $response = curl_exec($curl);

        $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        $header = substr($response, 0, $header_size);
        $body = substr($response, $header_size);
        preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
        $cookies = array();
        foreach($matches[1] as $item) {
            parse_str($item, $cookie);
            $cookies = array_merge($cookies, $cookie);
        }

        $loginResponse = json_decode($body,true);
        if(!$loginResponse['success']){
            curl_close($curl);
            return $loginResponse;
        }
        
        if($serverType == "sanaei") $url = "$panel_url/panel/inbound/del/$inbound_id";
        else $url = "$panel_url/xui/inbound/del/$inbound_id";
       
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => array(
                'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
                'Accept:  application/json, text/plain, */*',
                'Accept-Language:  en-US,en;q=0.5',
                'Accept-Encoding:  gzip, deflate',
                'X-Requested-With:  XMLHttpRequest',
                'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
            )
        ));
        $response = curl_exec($curl);
        curl_close($curl);
    }
    return $oldData;
}
function resetIpLog($server_id, $remark){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $panel_url = $server_info['panel_url'];
    $serverType = $server_info['type'];


    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    
    $loginUrl = $panel_url . '/login';
    
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
        );
        
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);

    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }

    $loginResponse = json_decode($body,true);
    if(!$loginResponse['success']){
        curl_close($curl);
        return $loginResponse;
    }
    
    if($serverType == "sanaei") $url = $panel_url. "/panel/inbound/clearClientIps/" . urlencode($remark);
    else $url = $panel_url. "/xui/inbound/clearClientIps/" . urlencode($remark);

    curl_setopt_array($curl, array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HEADER => false,
        CURLOPT_HTTPHEADER => array(
            'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
            'Accept:  application/json, text/plain, */*',
            'Accept-Language:  en-US,en;q=0.5',
            'Accept-Encoding:  gzip, deflate',
            'X-Requested-With:  XMLHttpRequest',
            'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
        )
    ));

    $response = curl_exec($curl);
    curl_close($curl);
    return $response = json_decode($response);
}
function resetClientTraffic($server_id, $remark, $inboundId = null){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $panel_url = $server_info['panel_url'];
    $serverType = $server_info['type'];


    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    
    $loginUrl = $panel_url . '/login';
    
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
        );
        
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);

    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }

    $loginResponse = json_decode($body,true);
    if(!$loginResponse['success']){
        curl_close($curl);
        return $loginResponse;
    }
    if($serverType == "sanaei") $url = "$panel_url/panel/inbound/$inboundId/resetClientTraffic/" . rawurlencode($remark);
    elseif($inboundId == null) $url = "$panel_url/xui/inbound/resetClientTraffic/" . rawurlencode($remark);
    else $url = "$panel_url/xui/inbound/$inboundId/resetClientTraffic/" . rawurlencode($remark);
    curl_setopt_array($curl, array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HEADER => false,
        CURLOPT_HTTPHEADER => array(
            'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
            'Accept:  application/json, text/plain, */*',
            'Accept-Language:  en-US,en;q=0.5',
            'Accept-Encoding:  gzip, deflate',
            'X-Requested-With:  XMLHttpRequest',
            'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
        )
    ));

    $response = curl_exec($curl);
    curl_close($curl);
    return $response = json_decode($response);
}
function addInboundAccount($server_id, $client_id, $inbound_id, $expiryTime, $remark, $volume, $limitip = 1, $newarr = '', $planId = null){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = rtrim($server_info['panel_url'], '/');
    $serverType = $server_info['type'];
    $reality = $server_info['reality'];
    $volume = ($volume == 0) ? 0 : floor($volume * 1073741824);

    $response = getJson($server_id);
    if(!$response || !isset($response->obj)) return null;
    $response = $response->obj;
    $iid = null;
    $row = null;
    foreach($response as $item){
        if((string)xuiNormalizeInboundId($item->id ?? null) === (string)xuiNormalizeInboundId($inbound_id)) {
            $iid = $item->id;
            $protocol = $item->protocol;
            $row = $item;
            break;
        }
    }
    if($iid === null) return "inbound not Found";

    $settings = xuiDecodeAssoc($row->settings);
    $id_label = $protocol == 'trojan' ? 'password' : 'id';
    $generatedSubId = '';
    if($newarr == ''){
        if($serverType == "sanaei" || $serverType == "alireza"){
            $generatedSubId = RandomString(16);
            if($reality == "true"){
                $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
                $stmt->bind_param("i", $planId);
                $stmt->execute();
                $file_detail = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $flow = isset($file_detail['flow']) && $file_detail['flow'] != "None" ? $file_detail['flow'] : "";
                $newClient = [
                    "$id_label" => $client_id,
                    "enable" => true,
                    "email" => $remark,
                    "limitIp" => $limitip,
                    "flow" => $flow,
                    "totalGB" => $volume,
                    "expiryTime" => $expiryTime,
                    "subId" => $generatedSubId
                ];
            }else{
                $newClient = [
                    "$id_label" => $client_id,
                    "enable" => true,
                    "email" => $remark,
                    "limitIp" => $limitip,
                    "totalGB" => $volume,
                    "expiryTime" => $expiryTime,
                    "subId" => $generatedSubId
                ];
            }
        }else{
            $newClient = [
                "$id_label" => $client_id,
                "flow" => "",
                "email" => $remark,
                "limitIp" => $limitip,
                "totalGB" => $volume,
                "expiryTime" => $expiryTime
            ];
        }
        $settings['clients'][] = $newClient;
    }elseif(is_array($newarr)){
        if(($serverType == "sanaei" || $serverType == "alireza") && empty($newarr['subId'])){
            $generatedSubId = RandomString(16);
            $newarr['subId'] = $generatedSubId;
        }
        $settings['clients'][] = $newarr;
    }

    $settings['clients'] = array_values($settings['clients']);
    $settings = json_encode($settings);

    $dataArr = array('up' => $row->up,'down' => $row->down,'total' => $row->total,'remark' => $row->remark,'enable' => 'true',
        'expiryTime' => $row->expiryTime, 'listen' => '','port' => $row->port,'protocol' => $row->protocol,'settings' => $settings,
        'streamSettings' => $row->streamSettings, 'sniffing' => $row->sniffing);

    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    $loginUrl = $panel_url . '/login';
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
    );

    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 8);
    curl_setopt($curl, CURLOPT_TIMEOUT, 15);
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);

    if($response === false){
        error_log('Panel inbound login failed for server '.(int)$server_id.': '.curl_error($curl));
        curl_close($curl);
        return null;
    }
    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }

    $loginResponse = json_decode($body,true);
    if(!is_array($loginResponse) || empty($loginResponse['success']) || !$cookies){
        curl_close($curl);
        return null;
    }

    $cookieHeader = 'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]];
    $headers = array(
        'User-Agent: Mozilla/5.0',
        'Accept: application/json, text/plain, */*',
        'Accept-Language: en-US,en;q=0.5',
        'X-Requested-With: XMLHttpRequest',
        $cookieHeader
    );

    $rawResponse = '';
    if($serverType == "sanaei" || $serverType == "alireza"){
        $newSetting = array();
        if($newarr == '') $newSetting['clients'][] = $newClient;
        elseif(is_array($newarr)) $newSetting['clients'][] = $newarr;
        $newSetting = json_encode($newSetting, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $postData = array(
            "id" => xuiNormalizeInboundId($inbound_id),
            "settings" => $newSetting
        );

        $urls = $serverType == "sanaei"
            ? array($panel_url . "/panel/api/inbounds/addClient", $panel_url . "/panel/inbound/addClient/")
            : array($panel_url . "/xui/inbound/addClient/");

        foreach($urls as $url){
            curl_setopt_array($curl, array(
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => '',
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => http_build_query($postData),
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HEADER => false,
                CURLOPT_HTTPHEADER => array_merge($headers, array('Content-Type: application/x-www-form-urlencoded'))
            ));
            $rawResponse = curl_exec($curl);
            $decoded = $rawResponse ? json_decode($rawResponse) : null;
            if($decoded || !empty(trim((string)$rawResponse))) break;
        }
    }else{
        curl_setopt_array($curl, array(
            CURLOPT_URL => $panel_url . "/xui/inbound/update/" . $iid,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $dataArr,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => $headers
        ));
        $rawResponse = curl_exec($curl);
    }

    curl_close($curl);
    return xuiFinalizeCreateResponse($server_id, $client_id, $inbound_id, $remark, $rawResponse, $generatedSubId);
}
function getNewHeaders($netType, $request_header, $response_header, $type){
    global $connection;
    $input = explode(':', $request_header);
    $key = $input[0];
    $value = $input[1];

    $input = explode(':', $response_header);
    $reskey = $input[0];
    $resvalue = $input[1];

    $headers = '';
    if( $netType == 'tcp'){
        if($type == 'none') {
            $headers = '{
              "type": "none"
            }';
        }else {
            $headers = '{
              "type": "http",
              "request": {
                "method": "GET",
                "path": [
                  "/"
                ],
                "headers": {
                   "'.$key.'": [
                     "'.$value.'"
                  ]
                }
              },
              "response": {
                "version": "1.1",
                "status": "200",
                "reason": "OK",
                "headers": {
                   "'.$reskey.'": [
                     "'.$resvalue.'"
                  ]
                }
              }
            }';
        }

    }elseif( $netType == 'ws'){
        if($type == 'none') {
            $headers = '{}';
        }else {
            $headers = '{
              "'.$key.'": "'.$value.'"
            }';
        }
    }
    return $headers;

}
function getConnectionLink($server_id, $uniqid, $protocol, $remark, $port, $netType, $inbound_id = 0, $rahgozar = false, $customPath = false, $customPort = 0, $customSni = null){
    global $connection;

    $normalizeHostValue = function($value) {
        if(is_array($value)) $value = reset($value);
        if(is_object($value)) return '';
        $value = trim((string)$value);
        if($value === '') return '';
        $parsed = @parse_url($value);
        if(is_array($parsed)){
            if(!empty($parsed['host'])) $value = $parsed['host'];
            elseif(!empty($parsed['path']) && strpos($value, '://') !== false) $value = $parsed['path'];
        }
        return trim($value, " 	

 /");
    };

    $normalizePathValue = function($value, $default = '/') {
        if(is_array($value)) $value = reset($value);
        if(is_object($value)) return $default;
        $value = trim((string)$value);
        if($value === '') return $default;
        return (strpos($value, '/') === 0) ? $value : '/' . $value;
    };

    $buildWsQuery = function($path, $host, $includeEncryption = false) use ($normalizePathValue, $normalizeHostValue) {
        $params = [];
        $params[] = 'path=' . rawurlencode($normalizePathValue($path));
        $host = $normalizeHostValue($host);
        if($host !== '') $params[] = 'host=' . rawurlencode($host);
        if($includeEncryption) $params[] = 'encryption=none';
        return '&' . implode('&', $params);
    };

    $extractWsHeaderHost = function($wsSettingsObj, $wsSettingsAssoc, $requestHeaderRaw = '', $streamSettingsRaw = '') use ($normalizeHostValue) {
        $findHost = function($value) use (&$findHost, $normalizeHostValue) {
            if(is_array($value)){
                foreach($value as $key => $item){
                    if(is_string($key) && strtolower($key) === 'host'){
                        $host = $normalizeHostValue($item);
                        if($host !== '') return $host;
                    }
                    $host = $findHost($item);
                    if($host !== '') return $host;
                }
            }elseif(is_object($value)){
                return $findHost(get_object_vars($value));
            }elseif(is_string($value)){
                $trimmed = trim($value);
                if($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')){
                    $decoded = json_decode($trimmed, true);
                    if(json_last_error() === JSON_ERROR_NONE){
                        return $findHost($decoded);
                    }
                }
            }
            return '';
        };

        foreach([$wsSettingsObj, $wsSettingsAssoc] as $candidateNode){
            $host = $findHost($candidateNode);
            if($host !== '') return $host;
        }

        foreach([
            is_object($wsSettingsObj) ? ($wsSettingsObj->host ?? null) : null,
            is_array($wsSettingsAssoc) ? ($wsSettingsAssoc['host'] ?? null) : null,
            is_object($wsSettingsObj) ? ($wsSettingsObj->Host ?? null) : null,
            is_array($wsSettingsAssoc) ? ($wsSettingsAssoc['Host'] ?? null) : null
        ] as $candidate){
            $host = $normalizeHostValue($candidate);
            if($host !== '') return $host;
        }

        if(preg_match('/^Host\s*:\s*(.+)$/im', (string)$requestHeaderRaw, $match)){
            $host = $normalizeHostValue($match[1]);
            if($host !== '') return $host;
        }

        if(preg_match("/[\"']host[\"']\\s*:\\s*[\"']([^\"']+)[\"']/i", (string)$streamSettingsRaw, $match)){
            $host = $normalizeHostValue($match[1]);
            if($host !== '') return $host;
        }

        return '';
    };

    $extractWsExternalTargets = function($node, $streamSettingsRaw = '') use ($normalizeHostValue) {
        $targets = [];

        $appendTarget = function($host, $port) use (&$targets, $normalizeHostValue) {
            $host = $normalizeHostValue($host);
            $port = (int)$port;
            if($host === '' || $port <= 0) return;
            $targets[strtolower($host) . ':' . $port] = ['host' => $host, 'port' => $port];
        };

        $parseExternalListItem = function($item) use (&$appendTarget, $normalizeHostValue) {
            if(is_object($item)) $item = get_object_vars($item);
            if(!is_array($item)) return;

            if(array_keys($item) === range(0, count($item) - 1)){
                $host = $normalizeHostValue($item[1] ?? ($item[0] ?? ''));
                $port = $item[2] ?? ($item[1] ?? 0);
                if($host !== '' && is_numeric($port)) $appendTarget($host, $port);
                return;
            }

            $lookup = [];
            foreach($item as $key => $value){
                $lookup[strtolower((string)$key)] = $value;
            }
            foreach([
                ['host','port'], ['domain','port'], ['server','port'], ['address','port'], ['addr','port'],
                ['dest','port'], ['destination','port'], ['targethost','targetport'], ['target','targetport'],
                ['remotehost','remoteport'], ['ip','port'], ['h','p'], ['server','serverport'],
                ['host','serverport'], ['host','targetport'], ['address','destport'], ['addr','destport']
            ] as $pair){
                if(isset($lookup[$pair[0]]) && isset($lookup[$pair[1]])){
                    $appendTarget($lookup[$pair[0]], $lookup[$pair[1]]);
                    return;
                }
            }
        };

        $walk = function($value, $parentKey = '') use (&$walk, &$parseExternalListItem, &$appendTarget) {
            if(is_string($value)){
                $trimmed = trim($value);
                if($trimmed === '') return;
                if(($trimmed[0] ?? '') === '{' || ($trimmed[0] ?? '') === '['){
                    $decoded = json_decode($trimmed, true);
                    if(json_last_error() === JSON_ERROR_NONE){
                        $walk($decoded, $parentKey);
                        return;
                    }
                }
                if(preg_match('/^([a-z0-9._-]+)\s*:\s*(\d{2,5})$/i', $trimmed, $match)){
                    $appendTarget($match[1], $match[2]);
                }
                return;
            }

            if(is_object($value)) $value = get_object_vars($value);
            if(!is_array($value)) return;

            $isList = array_keys($value) === range(0, count($value) - 1);
            if($isList){
                $parentKey = strtolower((string)$parentKey);
                if(strpos($parentKey, 'external') !== false || strpos($parentKey, 'proxy') !== false){
                    foreach($value as $item) $parseExternalListItem($item);
                    return;
                }
                foreach($value as $child) $walk($child, $parentKey);
                return;
            }

            foreach($value as $key => $child){
                $lkey = strtolower((string)$key);
                if(strpos($lkey, 'external') !== false || strpos($lkey, 'proxy') !== false){
                    if(is_array($child) || is_object($child)){
                        $childArr = is_object($child) ? get_object_vars($child) : $child;
                        if(array_keys($childArr) === range(0, count($childArr) - 1)){
                            foreach($childArr as $item) $parseExternalListItem($item);
                            continue;
                        }
                        $parseExternalListItem($childArr);
                    }
                }
                $walk($child, $lkey);
            }
        };

        $walk($node, '');

        if(empty($targets) && $streamSettingsRaw !== ''){
            if(preg_match_all("/[\"']([a-z0-9._-]+)[\"']\\s*,\\s*(\\d{2,5})/i", $streamSettingsRaw, $matches, PREG_SET_ORDER)){
                foreach($matches as $m) $appendTarget($m[1], $m[2]);
            }
        }

        return array_values($targets);
    };

    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];
    $server_ip = $server_info['ip'];
    $sni = $server_info['sni'];
    $header_type = $server_info['header_type'];
    $request_header = $server_info['request_header'];
    $response_header = $server_info['response_header'];
    $serverType = $server_info['type'];
    preg_match("/^Host:(.*)/i",$request_header,$hostMatch);
    $wsExternalTargets = [];

    $panel_url = str_ireplace('http://','',$panel_url);
    $panel_url = str_ireplace('https://','',$panel_url);
    $panel_url = strtok($panel_url,":");
    if($server_ip == '') $server_ip = $panel_url;

    $response = getJson($server_id)->obj;
    foreach($response as $row){
        if($inbound_id == 0){
            $clients = xuiDecodeField($row->settings)->clients;
            if($clients[0]->id == $uniqid || $clients[0]->password == $uniqid) {
                if($serverType == "sanaei" || $serverType == "alireza"){
                    $settings = xuiDecodeAssoc($row->settings);
                    $email = $settings['clients'][0]['email'];
                    // $remark = (!empty($row->remark)?($row->remark . "-"):"") . $email;
                    $remark = $row->remark;
                }
                $tlsStatus = xuiDecodeField($row->streamSettings)->security;
                $tlsSetting = xuiDecodeField($row->streamSettings)->tlsSettings;
                $xtlsSetting = xuiDecodeField($row->streamSettings)->xtlsSettings;
                $netType = xuiDecodeField($row->streamSettings)->network;
                if($netType == 'tcp') {
                    $header_type = xuiDecodeField($row->streamSettings)->tcpSettings->header->type;
                    $path = xuiDecodeField($row->streamSettings)->tcpSettings->header->request->path[0];
                    $host = xuiDecodeField($row->streamSettings)->tcpSettings->header->request->headers->Host[0];
                    
                    if($tlsStatus == "reality"){
                        $realitySettings = xuiDecodeField($row->streamSettings)->realitySettings;
                        $fp = $realitySettings->settings->fingerprint;
                        $spiderX = $realitySettings->settings->spiderX;
                        $pbk = $realitySettings->settings->publicKey;
                        $sni = $realitySettings->serverNames[0];
                        $flow = $settings['clients'][0]['flow'];
                        $sid = $realitySettings->shortIds[0];
                    }
                }
                if($netType == 'ws') {
                    $streamSettingsObj = xuiDecodeField($row->streamSettings);
                    $streamSettingsAssoc = xuiDecodeAssoc($row->streamSettings);
                    $wsSettingsObj = $streamSettingsObj->wsSettings ?? null;
                    $wsSettingsAssoc = $streamSettingsAssoc['wsSettings'] ?? [];
                    $header_type = $wsSettingsObj->header->type ?? ($wsSettingsAssoc['header']['type'] ?? 'none');
                    $path = $wsSettingsObj->path ?? ($wsSettingsAssoc['path'] ?? ($wsSettingsAssoc['wsPath'] ?? '/'));
                    $host = $extractWsHeaderHost($wsSettingsObj, $wsSettingsAssoc, $request_header, $row->streamSettings ?? '');
                    $wsExternalTargets = $extractWsExternalTargets($streamSettingsAssoc, $row->streamSettings ?? '');
                }
                if($header_type == 'http' && empty($host)){
                    $request_header = explode(':', $request_header);
                    $host = $request_header[1];
                }
                if($netType == 'grpc') {
                    if($tlsStatus == 'tls'){
                        $alpn = $tlsSetting->certificates->alpn;
						if(isset($tlsSetting->serverName)) $sni = $tlsSetting->serverName;
						if(isset($tlsSetting->settings->serverName)) $sni = $tlsSetting->settings->serverName;
                    } 
                    elseif($tlsStatus == "reality"){
                        $realitySettings = xuiDecodeField($row->streamSettings)->realitySettings;
                        $fp = $realitySettings->settings->fingerprint;
                        $spiderX = $realitySettings->settings->spiderX;
                        $pbk = $realitySettings->settings->publicKey;
                        $sni = $realitySettings->serverNames[0];
                        $flow = $settings['clients'][0]['flow'];
                        $sid = $realitySettings->shortIds[0];
                    }
                    $serviceName = xuiDecodeField($row->streamSettings)->grpcSettings->serviceName;
                    $grpcSecurity = xuiDecodeField($row->streamSettings)->security;
                }
                if($tlsStatus == 'tls'){
                    $serverName = $tlsSetting->serverName;
					if(isset($tlsSetting->serverName)) $sni = $tlsSetting->serverName;
                    if(isset($tlsSetting->settings->serverName)) $sni = $tlsSetting->settings->serverName;
                }
                if($tlsStatus == "xtls"){
                    $serverName = $xtlsSetting->serverName;
                    $alpn = $xtlsSetting->alpn;
					if(isset($xtlsSetting->serverName)) $sni = $xtlsSetting->serverName;
                    if(isset($xtlsSetting->settings->serverName)) $sni = $xtlsSetting->settings->serverName;
                }
                if($netType == 'kcp'){
                    $kcpSettings = xuiDecodeField($row->streamSettings)->kcpSettings;
                    $kcpType = $kcpSettings->header->type;
                    $kcpSeed = $kcpSettings->seed;
                }
                
                break;
            }
        }else{
            if($row->id == $inbound_id) {
                if($serverType == "sanaei" || $serverType == "alireza"){
                    $settings = xuiDecodeField($row->settings);
                    $clients = $settings->clients;
                    foreach($clients as $key => $client){
                        if($client->id == $uniqid || $client->password == $uniqid){
                            $flow = $client->flow;
                            break;
                        }
                    }
                    // $remark = (!empty($row->remark)?($row->remark . "-"):"") . $remark;
                    $remark = $remark;
                }
                
                $port = $row->port;
                $tlsStatus = xuiDecodeField($row->streamSettings)->security;
                $tlsSetting = xuiDecodeField($row->streamSettings)->tlsSettings;
                $xtlsSetting = xuiDecodeField($row->streamSettings)->xtlsSettings;
                $netType = xuiDecodeField($row->streamSettings)->network;
                if($netType == 'tcp') {
                    $header_type = xuiDecodeField($row->streamSettings)->tcpSettings->header->type;
                    $path = xuiDecodeField($row->streamSettings)->tcpSettings->header->request->path[0];
                    $host = xuiDecodeField($row->streamSettings)->tcpSettings->header->request->headers->Host[0];
                    
                    if($tlsStatus == "reality"){
                        $realitySettings = xuiDecodeField($row->streamSettings)->realitySettings;
                        $fp = $realitySettings->settings->fingerprint;
                        $spiderX = $realitySettings->settings->spiderX;
                        $pbk = $realitySettings->settings->publicKey;
                        $sni = $realitySettings->serverNames[0];
                        $sid = $realitySettings->shortIds[0];
                    }
                }elseif($netType == 'ws') {
                    $streamSettingsObj = xuiDecodeField($row->streamSettings);
                    $streamSettingsAssoc = xuiDecodeAssoc($row->streamSettings);
                    $wsSettingsObj = $streamSettingsObj->wsSettings ?? null;
                    $wsSettingsAssoc = $streamSettingsAssoc['wsSettings'] ?? [];
                    $header_type = $wsSettingsObj->header->type ?? ($wsSettingsAssoc['header']['type'] ?? 'none');
                    $path = $wsSettingsObj->path ?? ($wsSettingsAssoc['path'] ?? ($wsSettingsAssoc['wsPath'] ?? '/'));
                    $host = $extractWsHeaderHost($wsSettingsObj, $wsSettingsAssoc, $request_header, $row->streamSettings ?? '');
                    $wsExternalTargets = $extractWsExternalTargets($streamSettingsAssoc, $row->streamSettings ?? '');
                }elseif($netType == 'grpc') {
                    if($tlsStatus == 'tls'){
                        $alpn = $tlsSetting->alpn;
						if(isset($tlsSetting->serverName)) $sni = $tlsSetting->serverName;
                        if(isset($tlsSetting->settings->serverName)) $sni = $tlsSetting->settings->serverName;
                    }
                    elseif($tlsStatus == "reality"){
                        $realitySettings = xuiDecodeField($row->streamSettings)->realitySettings;
                        $fp = $realitySettings->settings->fingerprint;
                        $spiderX = $realitySettings->settings->spiderX;
                        $pbk = $realitySettings->settings->publicKey;
                        $sni = $realitySettings->serverNames[0];
                        $sid = $realitySettings->shortIds[0];
                    }
                    $grpcSecurity = xuiDecodeField($row->streamSettings)->security;
                    $serviceName = xuiDecodeField($row->streamSettings)->grpcSettings->serviceName;
                }elseif($netType == 'kcp'){
                    $kcpSettings = xuiDecodeField($row->streamSettings)->kcpSettings;
                    $kcpType = $kcpSettings->header->type;
                    $kcpSeed = $kcpSettings->seed;
                }
                if($tlsStatus == 'tls'){
                    $serverName = $tlsSetting->serverName;
					if(isset($tlsSetting->serverName)) $sni = $tlsSetting->serverName;
                    if(isset($tlsSetting->settings->serverName)) $sni = $tlsSetting->settings->serverName;
                }
                if($tlsStatus == "xtls"){
                    $serverName = $xtlsSetting->serverName;
                    $alpn = $xtlsSetting->alpn;
					if(isset($xtlsSetting->serverName)) $sni = $xtlsSetting->serverName;
                    if(isset($xtlsSetting->settings->serverName)) $sni = $xtlsSetting->settings->serverName;
                }

                break;
            }
        }


    }
    $protocol = strtolower($protocol);
    $serverIp = explode("\n",$server_ip);
    $routeTargets = [];
    if($netType == 'ws' && $rahgozar != true && !empty($wsExternalTargets)){
        foreach($wsExternalTargets as $target){
            $routeTargets[] = [
                'host' => $target['host'] ?? '',
                'port' => (int)($target['port'] ?? $port)
            ];
        }
    }else{
        foreach($serverIp as $serverIpItem){
            $routeTargets[] = [
                'host' => str_replace("\r", "", (string)$serverIpItem),
                'port' => (int)$port
            ];
        }
    }
    $outputLink = array();
    foreach($routeTargets as $routeTarget){
        $server_ip = trim((string)($routeTarget['host'] ?? ''));
        if($server_ip === '') continue;
        $effectivePort = (int)($routeTarget['port'] ?? $port);
        if($effectivePort <= 0) $effectivePort = (int)$port;
        if($inbound_id == 0) {
            if($protocol == 'vless'){
                if($rahgozar == true){
                    if(empty($host) && isset($hostMatch[1])) $host = $hostMatch[1];
                    
                    if(!empty($host)){
                        $parseAdd = parse_url($host);
                        $parseAdd = $parseAdd['host']??$parseAdd['path'];
                        $explodeAdd = explode(".", $parseAdd);
                        $subDomain = RandomString(4,"domain");
                        if($customSni != null) $sni = $customSni;
                        else{
                            if(count($explodeAdd) >= 3) $sni = $uniqid . "." . $explodeAdd[1] . "." . $explodeAdd[2];
                            else $sni = $uniqid . "." . $host;
                        }
                    }
                }
                $psting = '';
                if($header_type == 'http' && $rahgozar != true && $netType != "grpc") $psting .= "&path=/&host=$host";
                if($netType == "ws" && $rahgozar != true) $psting .= $buildWsQuery($path ?? '/', $host ?? '');
                if($netType == 'tcp' and $header_type == 'http') $psting .= '&headerType=http';
                if(strlen($sni) > 1 && $tlsStatus != "reality") $psting .= "&sni=$sni";
                if(strlen($serverName)>1 && $tlsStatus=="xtls") $server_ip = $serverName;
                if($tlsStatus == "xtls" && $netType == "tcp") $psting .= "&flow=xtls-rprx-direct";
                if($tlsStatus=="reality") $psting .= "&fp=$fp&pbk=$pbk&sni=$sni" . ($flow != ""?"&flow=$flow":"") . "&sid=$sid&spx=$spiderX";
                if($rahgozar == true) $psting .= $buildWsQuery(($path ?? '/') . ($customPath == true?"?ed=2048":""), $host ?? '', true);
                $outputlink = "$protocol://$uniqid@$server_ip:" . ($rahgozar == true?($customPort!="0"?$customPort:"443"):$port) . "?type=$netType&security=" . ($rahgozar==true?"tls":$tlsStatus) . "{$psting}#$remark";
                if($netType == 'grpc' && $tlsStatus != "reality"){
                    if($tlsStatus == 'tls'){
                        $outputlink = "$protocol://$uniqid@$server_ip:$effectivePort?type=$netType&security=$tlsStatus&serviceName=$serviceName&sni=$sni#$remark";
                    }else{
                        $outputlink = "$protocol://$uniqid@$server_ip:$effectivePort?type=$netType&security=$tlsStatus&serviceName=$serviceName#$remark";
                    }
    
                }
            }
    
            if($protocol == 'trojan'){
                $psting = '';
                if($header_type == 'http') $psting .= "&path=/&host=$host";
                if($netType == 'ws') $psting .= $buildWsQuery($path ?? '/', $host ?? '');
                if($netType == 'tcp' and $header_type == 'http') $psting .= '&headerType=http';
                if(strlen($sni) > 1) $psting .= "&sni=$sni";
                $outputlink = "$protocol://$uniqid@$server_ip:$effectivePort?type=$netType&security=$tlsStatus{$psting}#$remark";
                
                if($netType == 'grpc'){
                    if($tlsStatus == 'tls'){
                        $outputlink = "$protocol://$uniqid@$server_ip:$effectivePort?type=$netType&security=$tlsStatus&serviceName=$serviceName&sni=$sni#$remark";
                    }else{
                        $outputlink = "$protocol://$uniqid@$server_ip:$effectivePort?type=$netType&security=$tlsStatus&serviceName=$serviceName#$remark";
                    }
    
                }
            }elseif($protocol == 'vmess'){
                $vmessArr = [
                    "v"=> "2",
                    "ps"=> $remark,
                    "add"=> $server_ip,
                    "port"=> $rahgozar == true?($customPort!=0?$customPort:443):$effectivePort,
                    "id"=> $uniqid,
                    "aid"=> 0,
                    "net"=> $netType,
                    "type"=> $kcpType ? $kcpType : "none",
                    "host"=> ($rahgozar == true && empty($host))? $server_ip:$normalizeHostValue($host),
                    "path"=> ($rahgozar == true)?(($path ?? '/') . ($customPath == true?"?ed=2048":"")):$normalizePathValue($path, '/'),
                    "tls"=> $rahgozar == true?"tls":((is_null($tlsStatus)) ? 'none' : $tlsStatus)
                ];
                
                if($rahgozar == true){
                    if(empty($host) && isset($hostMatch[1])) $host = $hostMatch[1];
                    
                    if(!empty($host)){
                        $parseAdd = parse_url($host);
                        $parseAdd = $parseAdd['host']??$parseAdd['path'];
                        $explodeAdd = explode(".", $parseAdd);
                        $subDomain = RandomString(4,"domain");
                        if($customSni != null) $sni = $customSni;
                        else{
                            if(count($explodeAdd) >= 3) $sni = $uniqid . "." . $explodeAdd[1] . "." . $explodeAdd[2];
                            else $sni = $uniqid . "." . $host;
                        }
    
                        $vmessArr['alpn'] = 'http/1.1';
                    }
                }
                if($header_type == 'http' && $rahgozar != true){
                    $vmessArr['path'] = "/";
                    $vmessArr['type'] = $header_type;
                    $vmessArr['host'] = $host;
                }
                if($netType == 'grpc'){
                    if(!is_null($alpn) and json_encode($alpn) != '[]' and $alpn != '') $vmessArr['alpn'] = $alpn;
                    if(strlen($serviceName) > 1) $vmessArr['path'] = $serviceName;
    				$vmessArr['type'] = $grpcSecurity;
                    $vmessArr['scy'] = 'auto';
                }
                if($netType == 'kcp'){
                    $vmessArr['path'] = $kcpSeed ? $kcpSeed : $vmessArr['path'];
    	        }
                if(strlen($sni) > 1) $vmessArr['sni'] = $sni;
                $urldata = base64_encode(json_encode($vmessArr,JSON_UNESCAPED_SLASHES,JSON_PRETTY_PRINT));
                $outputlink = "vmess://$urldata";
            }
        }else { 
            if($protocol == 'vless'){
                if($rahgozar == true){
                    if(empty($host) && isset($hostMatch[1])) $host = $hostMatch[1];
                    
                    if(!empty($host)){
                        $parseAdd = parse_url($host);
                        $parseAdd = $parseAdd['host']??$parseAdd['path'];
                        $explodeAdd = explode(".", $parseAdd);
                        $subDomain = RandomString(4,"domain");
                        if($customSni != null) $sni = $customSni;
                        else{
                            if(count($explodeAdd) >= 3) $sni = $uniqid . "." . $explodeAdd[1] . "." . $explodeAdd[2];
                            else $sni = $uniqid . "." .$host;
                        }
                    }
                }
                
                if(strlen($sni) > 1 && $tlsStatus != "reality") $psting = "&sni=$sni"; else $psting = '';
                if($netType == 'tcp'){
                    if($netType == 'tcp' and $header_type == 'http') $psting .= '&headerType=http';
                    if($tlsStatus=="xtls") $psting .= "&flow=xtls-rprx-direct";
                    if($tlsStatus=="reality") $psting .= "&fp=$fp&pbk=$pbk&sni=$sni" . ($flow != ""?"&flow=$flow":"") . "&sid=$sid&spx=$spiderX";
                    if($header_type == "http") $psting .= "&path=/&host=$host";
                    $outputlink = "$protocol://$uniqid@$server_ip:$effectivePort?type=$netType&security=$tlsStatus{$psting}#$remark";
                }elseif($netType == 'ws'){
                    if($rahgozar == true)$outputlink = "$protocol://$uniqid@$server_ip:" . ($customPort!=0?$customPort:"443") . "?type=$netType&security=tls" . $buildWsQuery(($path ?? '/') . ($customPath == true?"?ed=2048":""), $host ?? '', true) . "{$psting}#$remark";
                    else $outputlink = "$protocol://$uniqid@$server_ip:$effectivePort?type=$netType&security=$tlsStatus" . $buildWsQuery($path ?? '/', $host ?? '') . "{$psting}#$remark";
                }
                elseif($netType == 'kcp')
                    $outputlink = "$protocol://$uniqid@$server_ip:$port?type=$netType&security=$tlsStatus&headerType=$kcpType&seed=$kcpSeed#$remark";
                elseif($netType == 'grpc'){
                    if($tlsStatus == 'tls'){
                        $outputlink = "$protocol://$uniqid@$server_ip:$effectivePort?type=$netType&security=$tlsStatus&serviceName=$serviceName&sni=$sni#$remark";
                    }
                    elseif($tlsStatus=="reality"){
                        $outputlink = "$protocol://$uniqid@$server_ip:$effectivePort?type=$netType&security=$tlsStatus&serviceName=$serviceName&fp=$fp&pbk=$pbk&sni=$sni" . ($flow != ""?"&flow=$flow":"") . "&sid=$sid&spx=$spiderX#$remark";
                    }
                    else{
                        $outputlink = "$protocol://$uniqid@$server_ip:$effectivePort?type=$netType&security=$tlsStatus&serviceName=$serviceName#$remark";
                    }
                }
            }elseif($protocol == 'trojan'){                
                $psting = '';
                if($header_type == 'http') $psting .= "&path=/&host=$host";
                if($netType == 'tcp' and $header_type == 'http') $psting .= '&headerType=http';
                if(strlen($sni) > 1) $psting .= "&sni=$sni";
                $outputlink = "$protocol://$uniqid@$server_ip:$effectivePort?type=$netType&security=$tlsStatus{$psting}#$remark";
                
                if($netType == 'grpc'){
                    if($tlsStatus == 'tls'){
                        $outputlink = "$protocol://$uniqid@$server_ip:$effectivePort?type=$netType&security=$tlsStatus&serviceName=$serviceName&sni=$sni#$remark";
                    }else{
                        $outputlink = "$protocol://$uniqid@$server_ip:$effectivePort?type=$netType&security=$tlsStatus&serviceName=$serviceName#$remark";
                    }
    
                }
            }elseif($protocol == 'vmess'){
                $vmessArr = [
                    "v"=> "2",
                    "ps"=> $remark,
                    "add"=> $server_ip,
                    "port"=> $rahgozar == true?($customPort!=0?$customPort:443):$effectivePort,
                    "id"=> $uniqid,
                    "aid"=> 0,
                    "net"=> $netType,
                    "type"=> ($header_type) ? $header_type : ($kcpType ? $kcpType : "none"),
                    "host"=> ($rahgozar == true && empty($host))?$server_ip:$normalizeHostValue($host),
                    "path"=> ($rahgozar == true)?(($path ?? '/') . ($customPath == true?"?ed=2048":"")) : $normalizePathValue($path, '/'),
                    "tls"=> $rahgozar == true?"tls":((is_null($tlsStatus)) ? 'none' : $tlsStatus)
                ];
                if($rahgozar == true){
                    if(empty($host) && isset($hostMatch[1])) $host = $hostMatch[1];
                    
                    if(!empty($host)){
                        $subDomain = RandomString(4, "domain");
                        $parseAdd = parse_url($host);
                        $parseAdd = $parseAdd['host']??$parseAdd['path'];
                        $explodeAdd = explode(".", $parseAdd);
                        if($customSni != null) $sni = $customSni;
                        else{
                            if(count($explodeAdd) >= 3) $sni = $uniqid . "." . $explodeAdd[1] . "." .$explodeAdd[2];
                            else $sni = $uniqid . "." . $host;
                        }
                        
                        $vmessArr['alpn'] = 'http/1.1';
                    }
                }
                if($netType == 'grpc'){
                    if(!is_null($alpn) and json_encode($alpn) != '[]' and $alpn != '') $vmessArr['alpn'] = $alpn;
                    if(strlen($serviceName) > 1) $vmessArr['path'] = $serviceName;
                    $vmessArr['type'] = $grpcSecurity;
                    $vmessArr['scy'] = 'auto';
                }
                if($netType == 'kcp'){
                    $vmessArr['path'] = $kcpSeed ? $kcpSeed : $vmessArr['path'];
    	        }
    
                if(strlen($sni) > 1) $vmessArr['sni'] = $sni;
                $urldata = base64_encode(json_encode($vmessArr,JSON_UNESCAPED_SLASHES,JSON_PRETTY_PRINT));
                $outputlink = "vmess://$urldata";
            }
        }
        $outputLink[] = $outputlink;
    }

    return $outputLink;
}
function updateConfig($server_id, $inboundId, $protocol, $netType = 'tcp', $security = 'none', $rahgozar = false){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];
    $security = $server_info['security'];
    $tlsSettings = $server_info['tlsSettings'];
    $header_type = $server_info['header_type'];
    $request_header = $server_info['request_header'];
    $response_header = $server_info['response_header'];
    $serverType = $server_info['type'];
    $xtlsTitle = ($serverType == "sanaei" || $serverType == "alireza")?"XTLSSettings":"xtlsSettings";
    $sni = $server_info['sni'];
    if(!empty($sni) && ($serverType == "sanaei" || $serverType == "alireza")){
        $tlsSettings = json_decode($tlsSettings,true);
        $tlsSettings['serverName'] = $sni;
        $tlsSettings = json_encode($tlsSettings,488|JSON_UNESCAPED_UNICODE);
    }
    
    $response = getJson($server_id);
    if(!$response) return null;
    $response = $response->obj;
    foreach($response as $row){
        if($row->id == $inboundId) {
            $iid = $row->id;
            $remark = $row->remark;
            $streamSettings = $row->streamSettings;
            $settings = $row->settings;
            break;
        }
    }
    if(!intval($iid)) return;
    $headers = getNewHeaders($netType, $request_header, $response_header, $header_type);
    $headers = empty($headers)?"{}":$headers;

    if($protocol == 'trojan'){
        if($security == 'none'){
            $tcpSettings = '{
        	  "network": "tcp",
        	  "security": "'.$security.'",
        	  "tlsSettings": '.$tlsSettings.',
        	  "tcpSettings": {
                "header": '.$headers.'
              }
        	}';
                $wsSettings = '{
              "network": "ws",
              "security": "'.$security.'",
        	  "tlsSettings": '.$tlsSettings.',
              "wsSettings": {
                "path": "/",
                "headers": '.$headers.'
              }
            }';

        }elseif($security == 'xtls' && $serverType != "sanaei" && $serverType != "alireza") {
            
            $tcpSettings = '{
        	  "network": "tcp",
        	  "security": "'.$security.'",
        	  "' . $xtlsTitle . '": '.$tlsSettings.',
        	  "tcpSettings": {
                "header": '.$headers.'
              }
        	}';
                $wsSettings = '{
              "network": "ws",
              "security": "'.$security.'",
        	  "' . $xtlsTitle . '": '.$tlsSettings.',
              "wsSettings": {
                "path": "/",
                "headers": '.$headers.'
              }
            }';
        }
        else{
            $tcpSettings = '{
        	  "network": "tcp",
        	  "security": "'.$security.'",
        	  "tlsSettings": '.$tlsSettings.',
        	  "tcpSettings": {
                "header": '.$headers.'
              }
        	}';
            $wsSettings = '{
              "network": "ws",
              "security": "'.$security.'",
        	  "tlsSettings": '.$tlsSettings.',
              "wsSettings": {
                "path": "/",
                "headers": '.$headers.'
              }
            }';
        }
        
        
                $streamSettings = ($netType == 'tcp') ? $tcpSettings : $wsSettings;
		if($netType == 'grpc'){
		    $keyFileInfo = json_decode($tlsSettings,true);
		    $certificateFile = "/root/cert.crt";
		    $keyFile = '/root/private.key';
		    
		    if(isset($keyFileInfo['certificates'])){
		        $certificateFile = $keyFileInfo['certificates'][0]['certificateFile'];
		        $keyFile = $keyFileInfo['certificates'][0]['keyFile'];
		    }
			if($security == 'tls') {
				$streamSettings = '{
  "network": "grpc",
  "security": "tls",
  "tlsSettings": {
    "serverName": "' .
    (!empty($sni) && ($serverType == "sanaei" || $serverType == "alireza") ?  $sni: parse_url($panel_url, PHP_URL_HOST))
     . '",
    "certificates": [
      {
        "certificateFile": "' . $certificateFile . '",
        "keyFile": "' . $keyFile . '"
      }
    ],
    "alpn": []'
    .'
  },
  "grpcSettings": {
    "serviceName": ""
  }
}';
		    }else{
			$streamSettings = '{
  "network": "grpc",
  "security": "none",
  "grpcSettings": {
    "serviceName": "' . parse_url($panel_url, PHP_URL_HOST) . '"
  }
}';
		}
	    }


        $dataArr = array('up' => $row->up,'down' => $row->down,'total' => $row->total,'remark' => $remark,'enable' => 'true',
            'expiryTime' => $row->expiryTime,'listen' => '','port' => $row->port,'protocol' => $protocol,'settings' => $settings,'streamSettings' => $streamSettings,
            'sniffing' => $row->sniffing);
    }else{
        if($netType != "grpc"){
            if($rahgozar == true){
                $wsSettings = '{
                      "network": "ws",
                      "security": "none",
                      "wsSettings": {
                        "path": "/wss' . $row->port . '",
                        "headers": {}
                      }
                    }';
            }
            else{
                if($security == 'tls') {
                    $tcpSettings = '{
            	  "network": "tcp",
            	  "security": "'.$security.'",
            	  "tlsSettings": '.$tlsSettings.',
            	  "tcpSettings": {
                    "header": '.$headers.'
                  }
            	}';
                    $wsSettings = '{
                  "network": "ws",
                  "security": "'.$security.'",
            	  "tlsSettings": '.$tlsSettings.',
                  "wsSettings": {
                    "path": "/",
                    "headers": '.$headers.'
                  }
                }';
                }
                elseif($security == 'xtls' && $serverType != "sanaei" && $serverType != "alireza") {
                    $tcpSettings = '{
            	  "network": "tcp",
            	  "security": "'.$security.'",
            	  "' . $xtlsTitle . '": '.$tlsSettings.',
            	  "tcpSettings": {
                    "header": '.$headers.'
                  }
            	}';
                    $wsSettings = '{
                  "network": "ws",
                  "security": "'.$security.'",
            	  "' . $xtlsTitle . '": '.$tlsSettings.',
                  "wsSettings": {
                    "path": "/",
                    "headers": '.$headers.'
                  }
                }';
                }
                else {
                    $tcpSettings = '{
            	  "network": "tcp",
            	  "security": "none",
            	  "tcpSettings": {
            		"header": '.$headers.'
            	  }
            	}';
                    $wsSettings = '{
                  "network": "ws",
                  "security": "none",
                  "wsSettings": {
                    "path": "/",
                    "headers": {}
                  }
                }';
                }
            }
            $streamSettings = ($netType == 'tcp') ? $tcpSettings : $wsSettings;
        }

        $dataArr = array('up' => $row->up,'down' => $row->down,'total' => $row->total,'remark' => $remark,'enable' => 'true',
            'expiryTime' => $row->expiryTime,'listen' => '','port' => $row->port,'protocol' => $protocol,'settings' => $settings,
            'streamSettings' => $streamSettings,
            'sniffing' => $row->sniffing);
    }

    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    
    $loginUrl = $panel_url . '/login';
    
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
        );
        
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);

    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }

    $loginResponse = json_decode($body,true);
    if(!$loginResponse['success']){
        curl_close($curl);
        return $loginResponse;
    }
    
    if($serverType == "sanaei") $url = "$panel_url/panel/inbound/update/$iid";
    else $url = "$panel_url/xui/inbound/update/$iid";
    curl_setopt_array($curl, array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => $dataArr,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HEADER => false,
        CURLOPT_HTTPHEADER => array(
            'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
            'Accept:  application/json, text/plain, */*',
            'Accept-Language:  en-US,en;q=0.5',
            'Accept-Encoding:  gzip, deflate',
            'X-Requested-With:  XMLHttpRequest',
            'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
        )
    ));

    $response = curl_exec($curl);
    curl_close($curl);
    return $response = json_decode($response);
}
function editInbound($server_id, $uniqid, $uuid, $protocol, $netType = 'tcp', $security = 'none', $rahgozar = false){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];
    $security = $server_info['security'];
    $tlsSettings = $server_info['tlsSettings'];
    $header_type = $server_info['header_type'];
    $request_header = $server_info['request_header'];
    $response_header = $server_info['response_header'];
    $serverType = $server_info['type'];
    $xtlsTitle = ($serverType == "sanaei" || $serverType == "alireza")?"XTLSSettings":"xtlsSettings";
    $sni = $server_info['sni'];
    if(!empty($sni) && ($serverType == "sanaei" || $serverType == "alireza")){
        $tlsSettings = json_decode($tlsSettings,true);
        $tlsSettings['serverName'] = $sni;
        $tlsSettings = json_encode($tlsSettings);
    }

    $response = getJson($server_id);
    if(!$response) return null;
    $response = $response->obj;
    foreach($response as $row){
        $clients = xuiDecodeField($row->settings)->clients;
        if($clients[0]->id == $uuid || $clients[0]->password == $uuid) {
            $iid = $row->id;
            $remark = $row->remark;
            $streamSettings = $row->streamSettings;
            $settings = $row->settings;
            break;
        }
    }
    if(!intval($iid)) return;

    $headers = getNewHeaders($netType, $request_header, $response_header, $header_type);
    $headers = empty($headers)?"{}":$headers;

    if($protocol == 'trojan'){
        if($security == 'none'){
            $tcpSettings = '{
        	  "network": "tcp",
        	  "security": "'.$security.'",
        	  "tlsSettings": '.$tlsSettings.',
        	  "tcpSettings": {
                "header": '.$headers.'
              }
        	}';
                $wsSettings = '{
              "network": "ws",
              "security": "'.$security.'",
        	  "tlsSettings": '.$tlsSettings.',
              "wsSettings": {
                "path": "/",
                "headers": '.$headers.'
              }
            }';

    	if($serverType == "sanaei" || $serverType == "alireza"){
            $settings = '{
        	  "clients": [
        		{
        		  "id": "'.$uniqid.'",
                  "enable": true,
        		  "email": "' . $remark. '",
                  "limitIp": 0,
                  "totalGB": 0,
                  "expiryTime": 0,
                  "subId": "' . RandomString(16) . '"
        		}
        	  ],
        	  "decryption": "none",
        	  "fallbacks": []
        	}';
    	}else{
            $settings = '{
        	  "clients": [
        		{
        		  "id": "'.$uniqid.'",
        		  "flow": "",
        		  "email": "' . $remark. '"
        		}
        	  ],
        	  "decryption": "none",
        	  "fallbacks": []
        	}';
    	}
        }elseif($security == 'xtls' && $serverType != "sanaei" && $serverType != "alireza") {
            
            $tcpSettings = '{
        	  "network": "tcp",
        	  "security": "'.$security.'",
        	  "' . $xtlsTitle . '": '.$tlsSettings.',
        	  "tcpSettings": {
                "header": '.$headers.'
              }
        	}';
                $wsSettings = '{
              "network": "ws",
              "security": "'.$security.'",
        	  "' . $xtlsTitle . '": '.$tlsSettings.',
              "wsSettings": {
                "path": "/",
                "headers": '.$headers.'
              }
            }';

                $settings = '{
              "clients": [
                {
                  "id": "'.$uniqid.'",
    			  "flow": "xtls-rprx-direct".
    			  "email": "' . $remark. '"
                }
              ],
              "decryption": "none",
        	  "fallbacks": []
            }';
        }
        else{
            $tcpSettings = '{
        	  "network": "tcp",
        	  "security": "'.$security.'",
        	  "tlsSettings": '.$tlsSettings.',
        	  "tcpSettings": {
                "header": '.$headers.'
              }
        	}';
            $wsSettings = '{
              "network": "ws",
              "security": "'.$security.'",
        	  "tlsSettings": '.$tlsSettings.',
              "wsSettings": {
                "path": "/",
                "headers": '.$headers.'
              }
            }';
		if($serverType == "sanaei" || $serverType == "alireza"){
            $settings = '{
		  "clients": [
			{
			  "password": "'.$uniqid.'",
              "enable": true,
			  "email": "' . $remark. '",
              "limitIp": 0,
              "totalGB": 0,
              "expiryTime": 0,
              "subId": "' . RandomString(16) . '"
			}
		  ],
		  "fallbacks": []
		}';
		}else{
            $settings = '{
		  "clients": [
			{
			  "password": "'.$uniqid.'",
			  "flow": "",
			  "email": "' . $remark. '"
			}
		  ],
		  "fallbacks": []
		}';
		}
        }
        
        
                $streamSettings = ($netType == 'tcp') ? $tcpSettings : $wsSettings;
		if($netType == 'grpc'){
		    $keyFileInfo = json_decode($tlsSettings,true);
		    $certificateFile = "/root/cert.crt";
		    $keyFile = '/root/private.key';
		    
		    if(isset($keyFileInfo['certificates'])){
		        $certificateFile = $keyFileInfo['certificates'][0]['certificateFile'];
		        $keyFile = $keyFileInfo['certificates'][0]['keyFile'];
		    }

			if($security == 'tls') {
				$streamSettings = '{
  "network": "grpc",
  "security": "tls",
  "tlsSettings": {
    "serverName": "' .
    (!empty($sni) && ($serverType == "sanaei" || $serverType == "alireza") ?  $sni: parse_url($panel_url, PHP_URL_HOST))
     . '",
    "certificates": [
      {
        "certificateFile": "' . $certificateFile . '",
        "keyFile": "' . $keyFile . '"
      }
    ],
    "alpn": []'
    .'
  },
  "grpcSettings": {
    "serviceName": ""
  }
}';
		    }else{
			$streamSettings = '{
  "network": "grpc",
  "security": "none",
  "grpcSettings": {
    "serviceName": "' . parse_url($panel_url, PHP_URL_HOST) . '"
  }
}';
		}
	    }


        $dataArr = array('up' => $row->up,'down' => $row->down,'total' => $row->total,'remark' => $remark,'enable' => 'true',
            'expiryTime' => $row->expiryTime,'listen' => '','port' => $row->port,'protocol' => $protocol,'settings' => $settings,'streamSettings' => $streamSettings,
            'sniffing' => $row->sniffing);
    }else{
        if($netType != "grpc"){
            if($rahgozar == true){
                $wsSettings = '{
                      "network": "ws",
                      "security": "none",
                      "wsSettings": {
                        "path": "/wss' . $row->port . '",
                        "headers": {}
                      }
                    }';
                if($serverType == "sanaei" || $serverType == "alireza"){
                    $settings = '{
            	  "clients": [
            		{
            		  "id": "'.$client_id.'",
                      "enable": true,
            		  "email": "' . $remark. '",
                      "limitIp": 0,
                      "totalGB": 0,
                      "expiryTime": 0
                      "subId": "' . RandomString(16) . '"
            		}
            	  ],
            	  "decryption": "none",
            	  "fallbacks": []
            	}';
                }else{
                $settings = '{
        	  "clients": [
        		{
        		  "id": "'.$client_id.'",
        		  "flow": "",
        		  "email": "' . $remark. '"
        		}
        	  ],
        	  "decryption": "none",
        	  "fallbacks": []
        	}';
            }
            }
            else{
                if($security == 'tls') {
                    $tcpSettings = '{
            	  "network": "tcp",
            	  "security": "'.$security.'",
            	  "tlsSettings": '.$tlsSettings.',
            	  "tcpSettings": {
                    "header": '.$headers.'
                  }
            	}';
                    $wsSettings = '{
                  "network": "ws",
                  "security": "'.$security.'",
            	  "tlsSettings": '.$tlsSettings.',
                  "wsSettings": {
                    "path": "/",
                    "headers": '.$headers.'
                  }
                }';
                if($serverType == "sanaei" || $serverType == "alireza"){
                    $settings = '{
                  "clients": [
                    {
                      "id": "'.$uniqid.'",
                      "enable": true,
                      "email": "' . $remark. '",
                      "limitIp": 0,
                      "totalGB": 0,
                      "expiryTime": 0,
                      "subId": "' . RandomString(16) . '"
                    }
                  ],
                  "decryption": "none",
            	  "fallbacks": []
                }';
                }else{
                    $settings = '{
                  "clients": [
                    {
                      "id": "'.$uniqid.'",
                      "alterId": 0
                    }
                  ],
                  "decryption": "none",
            	  "fallbacks": []
                }';
                }
                }
                elseif($security == 'xtls' && $serverType != "sanaei" && $serverType != "alireza") {
                    $tcpSettings = '{
            	  "network": "tcp",
            	  "security": "'.$security.'",
            	  "' . $xtlsTitle . '": '.$tlsSettings.',
            	  "tcpSettings": {
                    "header": '.$headers.'
                  }
            	}';
                    $wsSettings = '{
                  "network": "ws",
                  "security": "'.$security.'",
            	  "' . $xtlsTitle . '": '.$tlsSettings.',
                  "wsSettings": {
                    "path": "/",
                    "headers": '.$headers.'
                  }
                }';
                if($serverType == "sanaei" || $serverType == "alireza"){
                    $settings = '{
                  "clients": [
                    {
                      "id": "'.$uniqid.'",
                      "enable": true,
                      "email": "' . $remark. '",
                      "limitIp": 0,
                      "totalGB": 0,
                      "expiryTime": 0,
                      "subId": "' . RandomString(16) . '"
                    }
                  ],
                  "decryption": "none",
            	  "fallbacks": []
                }';
                }else{
                    $settings = '{
                  "clients": [
                    {
                      "id": "'.$uniqid.'",
        			  "flow": "",
        			  "email": "' . $remark. '"
                    }
                  ],
                  "decryption": "none",
            	  "fallbacks": []
                }';
                }
                }
                else {
                    $tcpSettings = '{
            	  "network": "tcp",
            	  "security": "none",
            	  "tcpSettings": {
            		"header": '.$headers.'
            	  }
            	}';
                    $wsSettings = '{
                  "network": "ws",
                  "security": "none",
                  "wsSettings": {
                    "path": "/",
                    "headers": {}
                  }
                }';
                if($serverType == "sanaei" || $serverType == "alireza"){
                    $settings = '{
            	  "clients": [
            		{
            		  "id": "'.$uniqid.'",
                      "enable": true,
            		  "email": "' . $remark. '",
                      "limitIp": 0,
                      "totalGB": 0,
                      "expiryTime": 0,
                      "subId": "' . RandomString(16) . '"
            		}
            	  ],
            	  "decryption": "none",
            	  "fallbacks": []
            	}';
                }else{
                    $settings = '{
            	  "clients": [
            		{
            		  "id": "'.$uniqid.'",
            		  "flow": "",
            		  "email": "' . $remark. '"
            		}
            	  ],
            	  "decryption": "none",
            	  "fallbacks": []
            	}';
                }
                }
            }
            $streamSettings = ($netType == 'tcp') ? $tcpSettings : $wsSettings;
        }


        $dataArr = array('up' => $row->up,'down' => $row->down,'total' => $row->total,'remark' => $remark,'enable' => 'true',
            'expiryTime' => $row->expiryTime,'listen' => '','port' => $row->port,'protocol' => $protocol,'settings' => $settings,
            'streamSettings' => $streamSettings,
            'sniffing' => $row->sniffing);
    }



    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    
    $loginUrl = $panel_url . '/login';
    
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
        );
        
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);

    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }

    $loginResponse = json_decode($body,true);
    if(!$loginResponse['success']){
        curl_close($curl);
        return $loginResponse;
    }
    
    if($serverType == "sanaei") $url = "$panel_url/panel/inbound/update/$iid";
    else $url = "$panel_url/xui/inbound/update/$iid";
    
    curl_setopt_array($curl, array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => $dataArr,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HEADER => false,
        CURLOPT_HTTPHEADER => array(
            'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
            'Accept:  application/json, text/plain, */*',
            'Accept-Language:  en-US,en;q=0.5',
            'Accept-Encoding:  gzip, deflate',
            'X-Requested-With:  XMLHttpRequest',
            'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
        )
    ));

    $response = curl_exec($curl);
    curl_close($curl);
    return $response = json_decode($response);
}
function getMarzbanToken($server_id){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id = ?");
    $stmt->bind_param('i', $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    $panel_url = $server_info['panel_url'];
    $username = $server_info['username'];
    $password = $server_info['password'];
    
    $loginUrl = $panel_url .'/api/admin/token';
    $postFields = array(
        'username' => $username,
        'password' => $password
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
    $response = curl_exec($curl);
    if (curl_error($curl)) {
        return (object) ['success'=>false, 'detail'=>curl_error($curl)];
    }
    curl_close($curl);

    return json_decode($response);
}
function getMarzbanJson($server_id, $token = null){
    global $connection;
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];

    if($token == null) $token = getMarzbanToken($server_id);
    if(isset($token->detail)){return (object) ['success'=>false, 'msg'=>$token->detail];}
    $panel_url .= '/api/users';
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $panel_url);
    curl_setopt($curl, CURLOPT_HTTPGET, true);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_HTTPHEADER, array(
        'Accept: application/json',
        'Authorization: Bearer ' . $token->access_token
    ));

    $response = json_decode(curl_exec($curl));
    curl_close($curl);

    return $response;
}
function getMarzbanUserInfo($server_id, $remark){
    global $connection;
    $stmtType = $connection->prepare("SELECT `type` FROM `server_config` WHERE `id`=? LIMIT 1");
    $stmtType->bind_param("i", $server_id);
    $stmtType->execute();
    $typeRow = $stmtType->get_result()->fetch_assoc();
    $stmtType->close();
    if(($typeRow['type'] ?? '') === 'pasarguard') return getPasarguardUserInfo($server_id, $remark);
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];

    $configInfo = array();
    $curl = curl_init();
    for($i = 0; $i <= 10; $i++){
        $info = getMarzbanUser($server_id, $remark);
		$subLink = "/sub/" . (explode("/sub/", $info->subscription_url)[1]);
		$info->subscription_url = $subLink;
        curl_setopt($curl, CURLOPT_URL, $panel_url . $info->subscription_url);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
        $response = curl_exec($curl);
        if($response && !curl_error($curl)){
            $configInfo = $info;
            break;
        }
		if($i == 10) $configInfo = $info;
    }
    curl_close($curl);

    return (object) $configInfo;
}
function getMarzbanUser($server_id, $remark, $token = null){
    global $connection;
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];

    if($token == null) $token = getMarzbanToken($server_id);
    if(isset($token->detail)){return (object) ['success'=>false, 'msg'=>$token->detail];}
    
    $panel_url .= '/api/user/' . urlencode($remark);

    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $panel_url);
    curl_setopt($curl, CURLOPT_HTTPGET, true);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_HTTPHEADER, array(
        'Accept: application/json',
        'Authorization: Bearer ' . $token->access_token
    ));

    $response = json_decode(curl_exec($curl));
    
    curl_close($curl);
    return $response;
}

function getPasarguardToken($server_id){
    global $connection;
    static $cache=[];
    $cacheKey=spl_object_id($connection).':'.(int)$server_id;
    if(isset($cache[$cacheKey]))return $cache[$cacheKey];
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$server_info) return (object)['success'=>false,'msg'=>'server not found'];

    $panel_url = rtrim($server_info['panel_url'], '/');
    $panel_url = preg_replace('#/dashboard/?$#i', '', $panel_url);
    $loginUrls = [
        $panel_url . '/api/admin/token',
        $panel_url . '/dashboard/api/admin/token'
    ];

    $last = '';
    foreach(array_merge($loginUrls,[$loginUrls[0]]) as $loginUrl){
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $loginUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],
            CURLOPT_POSTFIELDS => http_build_query([
                'username' => $server_info['username'],
                'password' => $server_info['password']
            ])
        ]);
        $raw = curl_exec($curl);
        $err = curl_error($curl);
        $http = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if($err){
            $last = $err;
            continue;
        }

        $json = json_decode($raw);
        if($http>=200&&$http<300&&is_object($json)&&is_string($json->access_token??null)&&$json->access_token!==''&&!preg_match('/[\r\n]/',$json->access_token)){
            $json->success = true;
            $json->api_base=substr($loginUrl,0,-strlen('/api/admin/token'));
            return $cache[$cacheKey]=$json;
        }

        $last = 'HTTP ' . $http;
        if(in_array((int)$http,[401,403],true))break;
    }

    return (object)['success'=>false,'msg'=>'PasarGuard login failed: ' . $last];
}


function pasarguardPanelApiBase($panel_url){
    return preg_replace('#/dashboard/?$#i', '', rtrim((string)$panel_url, '/'));
}
function pasarguardPanelApiBases($panel_url,$token=null){
    $base=pasarguardPanelApiBase($panel_url);
    $bases=[$base,$base.'/dashboard'];
    if(is_object($token)&&in_array($token->api_base??null,$bases,true))
        array_unshift($bases,$token->api_base);
    return array_values(array_unique($bases));
}
function pasarguardPublicSubBase($server_info){
    $base = trim((string)($server_info['sub_base_url'] ?? ''));
    if($base === '' || strtolower($base) === '/empty') $base = trim((string)($server_info['panel_url'] ?? ''));
    // API/Login may be under /dashboard, but subscription links are usually served from /sub/... at the public root.
    $base = preg_replace('#/dashboard/?$#i', '', rtrim($base, '/'));
    return xuiNormalizeSubBaseUrl($base);
}

function pasarguardFetchGroups($server_id, $token = null){
    global $connection;
    if($token === null) $token = getPasarguardToken($server_id);
    if(empty($token->success) || empty($token->access_token)) return [];

    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=? LIMIT 1");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$server_info) return [];

    $bases = pasarguardPanelApiBases($server_info['panel_url'],$token);
    // PasarGuard official group router is prefix /api/group + "s" => /api/groups
    // and lightweight dropdown endpoint is /api/groups/simple.
    // Keep older/alternative paths for compatibility with previous builds.
    $paths = [
        '/api/groups/simple?limit=1000&offset=0',
        '/api/groups/simple',
        '/api/groups?limit=1000&offset=0',
        '/api/groups',
        '/api/group/simple?limit=1000&offset=0',
        '/api/group/simple',
        '/api/groups/',
        '/api/group',
        '/api/group/',
        '/api/user-groups',
        '/api/user-groups/',
        '/api/user_groups',
        '/api/user_groups/',
        '/api/user/group',
        '/api/user/groups',
        '/api/users/groups',
        '/api/users/groups/'
    ];

    foreach($bases as $base){
        foreach($paths as $path){
            $curl = curl_init();
            curl_setopt_array($curl, [
                CURLOPT_URL => $base . $path,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPGET => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_HTTPHEADER => ['Accept: application/json','Authorization: Bearer ' . $token->access_token]
            ]);
            $raw = curl_exec($curl);
            $http = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);

            if($http < 200 || $http >= 300 || trim((string)$raw)==='') continue;
            $json = json_decode($raw, true);
            if(!is_array($json)) continue;

            $items = $json;
            foreach(['items','results','data','groups','user_groups','userGroups'] as $k){
                if(isset($json[$k]) && is_array($json[$k])) { $items = $json[$k]; break; }
            }
            // Some APIs return {"data":{"items":[...]}} or {"data":{"results":[...]}}
            if(isset($items['items']) && is_array($items['items'])) $items = $items['items'];
            if(isset($items['results']) && is_array($items['results'])) $items = $items['results'];
            if(isset($items['groups']) && is_array($items['groups'])) $items = $items['groups'];

            $groups = [];
            foreach($items as $g){
                if(is_object($g)) $g = (array)$g;
                if(!is_array($g)) continue;
                $gid = (int)($g['id'] ?? ($g['group_id'] ?? 0));
                if($gid <= 0) continue;
                $name = $g['name'] ?? ($g['title'] ?? ($g['remark'] ?? ($g['username'] ?? ('Group ' . $gid))));
                $groups[] = ['id'=>$gid, 'name'=>(string)$name];
            }

            $seen = [];
            $out = [];
            foreach($groups as $g){
                if(isset($seen[$g['id']])) continue;
                $seen[$g['id']] = true;
                $out[] = $g;
            }
            if(!empty($out)) return $out;
        }
    }
    return [];
}




function pasarguardPlanGroupLabel($server_id, $custom){
    $custom = trim((string)$custom);
    $groupIds = [];
    if($custom !== '' && $custom !== '/empty'){
        $cfg = json_decode($custom, true);
        if(is_array($cfg)){
            if(isset($cfg['group_ids']) && is_array($cfg['group_ids'])) $groupIds = array_values(array_map('intval', $cfg['group_ids']));
            if(isset($cfg['group_id']) && (int)$cfg['group_id'] > 0) $groupIds[] = (int)$cfg['group_id'];
        }
    }
    $groupIds = array_values(array_unique(array_filter($groupIds)));
    if(empty($groupIds)) return "خودکار / گروه پیش‌فرض";

    $groups = pasarguardFetchGroups($server_id);
    $nameMap = [];
    $allIds = [];
    foreach($groups as $g){
        $gid = (int)($g['id'] ?? 0);
        if($gid <= 0) continue;
        $allIds[] = $gid;
        $gname = trim((string)($g['name'] ?? ''));
        if($gname === '') $gname = 'Group ' . $gid;
        $nameMap[$gid] = $gname;
    }
    sort($allIds);
    $sortedSelected = $groupIds;
    sort($sortedSelected);
    if(!empty($allIds) && $sortedSelected == $allIds) return "همه گروه ها";

    $names = [];
    foreach($groupIds as $gid){
        $names[] = $nameMap[$gid] ?? ('Group ' . $gid);
    }
    $label = implode('، ', $names);
    if(mb_strlen($label, 'UTF-8') > 38) $label = mb_substr($label, 0, 35, 'UTF-8') . '...';
    return $label;
}

function pasarguardBuildGroupKeyboard($server_id, $plan_id, $prefix = 'updatePgPlanGroup'){
    global $buttonValues;
    $token = getPasarguardToken($server_id);
    $groups = [];
    if(!empty($token->success)) $groups = pasarguardFetchGroups($server_id, $token);

    $groupKeys = [];
    if(empty($groups)) return null;

    $allIds = [];
    $i = 0;
    $row = [];
    foreach($groups as $g){
        $gid = (int)($g['id'] ?? 0);
        if($gid <= 0) continue;
        $gname = trim((string)($g['name'] ?? ''));
        if($gname === '') $gname = 'Group ' . $gid;
        $allIds[] = $gid;
        $row[] = ['text'=>"🟢 " . $gname, 'callback_data'=>$prefix . "_" . $plan_id . "_" . $gid];
        $i++;
        if(count($row) == 2){
            $groupKeys[] = $row;
            $row = [];
        }
    }
    if(!empty($row)) $groupKeys[] = $row;
    if(!empty($allIds)) $groupKeys[] = [['text'=>"🌐 همه گروه ها", 'callback_data'=>$prefix . "_" . $plan_id . "_all_" . implode('-', $allIds)]];
    $groupKeys[] = [['text'=>$buttonValues['back_button'], 'callback_data'=>"planDetails" . $plan_id]];
    return json_encode(['inline_keyboard'=>$groupKeys], JSON_UNESCAPED_UNICODE);
}

function pasarguardFetchDefaultGroupIds($server_id, $token){
    $groups = pasarguardFetchGroups($server_id, $token);
    $ids = [];
    foreach($groups as $g){
        if(isset($g['id'])) $ids[] = (int)$g['id'];
    }
    return array_values(array_unique(array_filter($ids)));
}

function addPasarguardUser($server_id, $remark, $volume, $days, $plan_id = null, $group_id = 0){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$server_info) return (object)['success'=>false,'msg'=>'server not found'];
    if(deltaPgRemarkExistsLocal($connection,$server_info,(string)$remark))return (object)['success'=>false,'msg'=>'User already exists'];

    $token = getPasarguardToken($server_id);
    if(empty($token->success)) return (object)['success'=>false,'msg'=>$token->msg ?? 'PasarGuard token error','no_mutation'=>true];

    $groupIds = [];
    $proxySettings = new stdClass();
    $note = 'created-by-telegram-bot';

    if(!empty($plan_id)){
        $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? LIMIT 1");
        $stmt->bind_param("i", $plan_id);
        $stmt->execute();
        $plan = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $custom = trim((string)($plan['custom_sni'] ?? ''));
        if($custom !== '' && $custom !== '/empty'){
            $cfg = json_decode($custom, true);
            if(is_array($cfg)){
                if(isset($cfg['group_ids']) && is_array($cfg['group_ids'])) $groupIds = array_values(array_map('intval', $cfg['group_ids']));
                if(isset($cfg['group_id']) && (int)$cfg['group_id'] > 0) $groupIds[] = (int)$cfg['group_id'];
                if(isset($cfg['proxy_settings']) && is_array($cfg['proxy_settings'])) $proxySettings = $cfg['proxy_settings'];
                if(isset($cfg['note'])) $note = (string)$cfg['note'];
            }
        }
    }
    if(empty($groupIds) && (int)$group_id > 0) $groupIds[] = (int)$group_id;
    $groupIds = array_values(array_unique(array_filter($groupIds)));

    if(empty($groupIds)){
        // اگر پلن گروه مشخص نداشته باشد، همه گروه‌های پنل را استفاده می‌کنیم.
        $groupIds = pasarguardFetchDefaultGroupIds($server_id, $token);
    }

    // Unique marker avoids accepting an existing account after an ambiguous POST.
    $note .= ' [delta-create:'.bin2hex(random_bytes(12)).']';
    $payload = [
        'username' => $remark,
        'status' => 'active',
        'expire' => ((int)$days <= 0 ? 0 : gmdate('c', time() + ((int)$days * 86400))),
        'data_limit' => ((float)$volume <= 0 ? 0 : (int)floor(((float)$volume) * 1073741824)),
        'data_limit_reset_strategy' => 'no_reset',
        'group_ids' => $groupIds,
        'proxy_settings' => $proxySettings,
        'note' => $note
    ];

    // برای سازگاری با نسخه‌های مختلف PasarGuard، چند مسیر را تست می‌کنیم.
    // بعضی نسخه‌ها POST /api/user و بعضی نسخه‌ها POST /api/users دارند.
    $endpoints = [
        // Official PasarGuard create-user endpoint comes first.
        '/api/user',
        '/api/user/',
        // Older compatible builds may expose the plural route.
        '/api/users',
        '/api/users/'
    ];

    $raw = '';
    $err = '';
    $http = 0;
    $response = null;
    $lastMsg = '';

    foreach(pasarguardPanelApiBases($server_info['panel_url'],$token) as $apiBase){
        foreach($endpoints as $endpoint){
            $curl = curl_init();
            curl_setopt_array($curl, [
                CURLOPT_URL => $apiBase . $endpoint,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_SSL_VERIFYPEER => false,
                // Some installations redirect /api/user <-> /dashboard/api/user.
                // Preserve POST on redirects; otherwise libcurl can turn it into GET
                // and PasarGuard answers with 405 Method Not Allowed.
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $token->access_token
                ],
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ]);
            if(defined('CURLOPT_POSTREDIR') && defined('CURL_REDIR_POST_ALL')){
                curl_setopt($curl, CURLOPT_POSTREDIR, CURL_REDIR_POST_ALL);
            }
            $raw = curl_exec($curl);
            $err = curl_error($curl);
            $http = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);

            $response = json_decode($raw);
            if($err || $http>=500 || ($http>=200 && $http<300)){
                // Verify a real user with the exact request marker on a read-only
                // lookup when POST response is ambiguous or lacks a usable link.
                $createdInfo=$response;
                $sub=deltaPgRemoteSubscription($createdInfo,(string)$remark);
                if(!$sub || (($createdInfo->username??null)!==$remark)){
                    $createdInfo=getPasarguardUserInfo($server_id,$remark);
                    $sub=deltaPgRemoteSubscription($createdInfo,(string)$remark);
                    if(($createdInfo->note??null)!==$note)$sub=null;
                }
                if($sub){
                    $sub=xuiBuildPanelSubLink(pasarguardPublicSubBase($server_info),$sub,pasarguardPublicSubBase($server_info));
                    if(deltaPgSubscriptionKey($sub)!==null)return (object)[
                        'success'=>true,'sub_link'=>$sub,'vray_links'=>[$sub],
                        'obj'=>$createdInfo,'pasarguard_user_id'=>$createdInfo->id??$createdInfo->user_id??null,'http'=>$http
                    ];
                }
                return (object)['success'=>false,'msg'=>'PasarGuard: نتیجه ساخت یا لینک اشتراک تأیید نشد؛ فاکتور نیازمند بررسی است.','quota_review'=>true,'http'=>$http];
            }

            $lastMsg = trim((string)$raw) !== '' ? (string)$raw : ('HTTP ' . $http);
            if($response && isset($response->detail)){
                $lastMsg = is_string($response->detail) ? $response->detail : json_encode($response->detail, JSON_UNESCAPED_UNICODE);
            }

            $lowerMsg = strtolower((string)$lastMsg);
            if($http == 409 || strpos($lowerMsg, 'already exists') !== false || strpos($lowerMsg, 'duplicate') !== false){
                return (object)['success'=>false,'msg'=>'User already exists','payload'=>$payload,'http'=>$http];
            }

            // 401/403 یعنی توکن یا دسترسی مشکل دارد؛ ادامه مسیرها فایده‌ای ندارد.
            if(!in_array((int)$http,[404,405,307,308],true)) break 2;
            // 405 means this concrete path does not accept POST; try the next
            // compatibility path without turning it into the final diagnosis.
        }
    }

    return (object)['success'=>false,'msg'=>'PasarGuard create user failed: ' . $lastMsg, 'no_mutation'=>true, 'http'=>$http];
}



function getPasarguardUserInfo($server_id, $remark){
    $token = getPasarguardToken($server_id);
    if(empty($token->success)) return (object)['success'=>false,'msg'=>$token->msg ?? 'PasarGuard token error'];
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $paths = [
        '/api/user/by-username/' . rawurlencode($remark) . '?load_sub=true',
        '/api/users/by-username/' . rawurlencode($remark),
        '/api/user/' . rawurlencode($remark),
        '/api/users/' . rawurlencode($remark),
        '/api/user?username=' . rawurlencode($remark),
        '/api/users?load_sub=true&limit=2&username=' . rawurlencode($remark)
    ];

    $raw = '';
    $err = '';
    $last = '';
    foreach(pasarguardPanelApiBases($server_info['panel_url'],$token) as $apiBase){
        foreach($paths as $path){
            $curl = curl_init();
            curl_setopt_array($curl, [
                CURLOPT_URL => $apiBase . $path,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPGET => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_HTTPHEADER => ['Accept: application/json','Authorization: Bearer ' . $token->access_token]
            ]);
            $raw = curl_exec($curl);
            $err = curl_error($curl);
            $http = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            if($err){
                $last = $err;
                continue;
            }
            if($http >= 200 && $http < 300 && trim((string)$raw) !== ''){
                $json = json_decode($raw);
                if(is_array($json)){
                    foreach($json as $item){
                        if(is_object($item) && (($item->username ?? '') == $remark)) return $item;
                    }
                }elseif(is_object($json)){
                    if(isset($json->items) && is_array($json->items)){
                        foreach($json->items as $item){
                            if(is_object($item) && (($item->username ?? '') == $remark)) return $item;
                        }
                    }
                    if(isset($json->results) && is_array($json->results)){
                        foreach($json->results as $item){
                            if(is_object($item) && (($item->username ?? '') == $remark)) return $item;
                        }
                    }
                    if(isset($json->users)&&is_array($json->users)){
                        $matches=array_values(array_filter($json->users,fn($item)=>is_object($item)&&($item->username??null)===$remark));
                        if(count($matches)===1)return $matches[0];
                    }
                    if(($json->username??null)===$remark)return $json;
                }
            }
            $last = $raw;
        }
    }
    return (object)['success'=>false,'msg'=>$last ?: 'PasarGuard user not found'];
}



// Read by the exact panel ID first, including API variants that omit
// subscription fields unless load_sub is requested. Read-only fallbacks
// are verified against the same ID, username and stored subscription.
function deltaPgReadMutationUser($server_id,string $remark,string $storedToken,?string $id): ?object {
    global $connection;
    $stmt=$connection->prepare("SELECT panel_url FROM server_config WHERE id=? AND type='pasarguard' LIMIT 1");
    if(!$stmt)return null;
    try{
        $stmt->bind_param('i',$server_id);
        if(!$stmt->execute())return null;
        $server=$stmt->get_result()->fetch_assoc();
    }finally{$stmt->close();}
    if(!$server)return null;
    $token=getPasarguardToken($server_id);
    if(empty($token->success)||empty($token->access_token))return null;
    $encoded=rawurlencode((string)$id);
    $name=rawurlencode($remark);
    $paths=[];
    if($id!==null)$paths=[
        '/api/user/by-id/'.$encoded.'?load_sub=true',
        '/api/users?limit=2&offset=0&load_sub=true&ids='.$encoded,
        '/api/user/by-id/'.$encoded
    ];
    $paths=array_merge($paths,[
        '/api/user/by-username/'.$name.'?load_sub=true',
        '/api/user/'.$name.'?load_sub=true',
        '/api/users?limit=2&offset=0&load_sub=true&username='.$name
    ]);
    $bases=pasarguardPanelApiBases($server['panel_url'],$token);
    $deadline=microtime(true)+15;
    foreach($paths as $path)foreach($bases as $base){
        $ms=(int)min(4000,max(0,($deadline-microtime(true))*1000));
        if($ms<100)return null;
        $ch=curl_init($base.$path);
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPGET=>true,
            CURLOPT_CONNECTTIMEOUT_MS=>min(2000,$ms),CURLOPT_TIMEOUT_MS=>$ms,
            CURLOPT_SSL_VERIFYHOST=>false,CURLOPT_SSL_VERIFYPEER=>false,
            CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: Bearer '.$token->access_token]
        ]);
        $raw=curl_exec($ch);$errno=curl_errno($ch);
        $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        if($errno)continue;
        if(in_array($http,[401,429],true))return null;
        if($http!==200)continue;
        $user=deltaPgMutationUserFromResponse(json_decode((string)$raw),$remark,$storedToken);
        if($user!==null)return $user;
    }
    return null;
}

// Resolve the intended DB order before touching a panel. Never choose between
// duplicate remarks based on whichever account currently answers the name.
function deltaPgMutationIdentity($server_id,$remark,$orderId=0){
    global $connection;
    $server_id=(int)$server_id;$remark=(string)$remark;$orderId=(int)$orderId;
    $sql="SELECT id,token FROM orders_list WHERE server_id=? AND remark=?";
    if($orderId>0)$sql.=" AND id=?";
    $stmt=$connection->prepare($sql." LIMIT 2");
    if(!$stmt)return null;
    try{
        if($orderId>0)$stmt->bind_param('isi',$server_id,$remark,$orderId);
        else $stmt->bind_param('is',$server_id,$remark);
        if(!$stmt->execute())return null;
        $rows=$stmt->get_result();
        if($rows->num_rows!==1)return null;
        $order=$rows->fetch_assoc();
    }finally{$stmt->close();}
    $id=deltaPgSubscriptionUserId($order['token']??null);
    if(deltaPgSubscriptionKey($order['token']??null)===null)return null;
    $user=deltaPgReadMutationUser($server_id,$remark,(string)$order['token'],$id);
    if(!$user){
        error_log('PasarGuard mutation identity not verified: server=' . $server_id . ' order=' . (int)$order['id'] . ' panel_user=' . $id);
        return null;
    }
    $id=(string)($user->id??$user->user_id??'');
    if(!preg_match('/^[1-9][0-9]{0,18}$/D',$id))return null;
    return ['id'=>$id,'order_id'=>(int)$order['id'],'user'=>$user];
}
function deltaPgMutationBlocked(){
    return (object)['success'=>false,'no_mutation'=>true,'msg'=>'هویت اشتراک پاسارگارد تأیید نشد یا نام تکراری است؛ هیچ عملیات پنل انجام نشد.'];
}

function changePasarguardState($server_id, $remark){
    $identity=deltaPgMutationIdentity($server_id,$remark);
    if(!$identity)return deltaPgMutationBlocked();
    $newStatus=(($identity['user']->status??'')==='active')?'disabled':'active';
    return editPasarguardUser($server_id,$remark,['status'=>$newStatus],$identity['order_id']);
}

function editPasarguardUser($server_id,$remark,$fields,$orderId=0){
    global $connection;
    $identity=deltaPgMutationIdentity($server_id,$remark,$orderId);
    if(!$identity)return deltaPgMutationBlocked();
    $stmt=$connection->prepare("SELECT * FROM `server_config` WHERE `id`=? LIMIT 1");
    $stmt->bind_param('i',$server_id);$stmt->execute();$server=$stmt->get_result()->fetch_assoc();$stmt->close();
    if(!$server)return (object)['success'=>false,'msg'=>'PasarGuard server not found'];
    $token=getPasarguardToken($server_id);
    if(empty($token->success)||empty($token->access_token))return (object)['success'=>false,'msg'=>$token->msg??'PasarGuard token error'];

    // Mutate only the verified internal ID; no username fallback.
    $paths=['/api/user/by-id/'.rawurlencode($identity['id'])];
    $last='';$lastHttp=0;
    foreach(pasarguardPanelApiBases($server['panel_url'],$token) as $base){
        foreach($paths as $path){
            $ch=curl_init();
            curl_setopt_array($ch,[
                CURLOPT_URL=>$base.$path,
                CURLOPT_CUSTOMREQUEST=>'PUT',
                CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_CONNECTTIMEOUT=>10,
                CURLOPT_TIMEOUT=>30,
                CURLOPT_SSL_VERIFYHOST=>false,
                CURLOPT_SSL_VERIFYPEER=>false,
                CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_MAXREDIRS=>3,
                CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json','Authorization: Bearer '.$token->access_token],
                CURLOPT_POSTFIELDS=>json_encode($fields,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)
            ]);
            $raw=curl_exec($ch);$err=curl_error($ch);$http=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);$lastHttp=$http;
            if($err||$http>=500)return (object)['success'=>false,'msg'=>'PasarGuard response uncertain','quota_review'=>true];
            if($http>=200&&$http<300)return (object)['success'=>true,'obj'=>json_decode((string)$raw),'http'=>$http];
            $last=trim((string)$raw)!==''?(string)$raw:('HTTP '.$http);
            if(!in_array((int)$http,[404,405,307,308],true))return (object)['success'=>false,'msg'=>$last,'http'=>$http];
        }
    }
    return (object)['success'=>false,'msg'=>$last?:'PasarGuard update failed','http'=>$lastHttp];
}

function resetPasarguardTraffic($server_id, $remark,$orderId=0){
    global $connection;
    $identity=deltaPgMutationIdentity($server_id,$remark,$orderId);
    if(!$identity)return deltaPgMutationBlocked();
    $server_id=(int)$server_id;
    $remark=trim((string)$remark);
    if($server_id<=0 || $remark==='') return (object)['success'=>false,'msg'=>'PasarGuard reset: invalid user'];

    $stmt=$connection->prepare("SELECT * FROM `server_config` WHERE `id`=? LIMIT 1");
    if(!$stmt) return (object)['success'=>false,'msg'=>'PasarGuard reset: server query failed'];
    $stmt->bind_param('i',$server_id);$stmt->execute();$server=$stmt->get_result()->fetch_assoc();$stmt->close();
    if(!$server) return (object)['success'=>false,'msg'=>'PasarGuard reset: server not found'];

    $token=getPasarguardToken($server_id);
    if(empty($token->success) || empty($token->access_token)) return (object)['success'=>false,'msg'=>$token->msg ?? 'PasarGuard token error'];

    $paths=['/api/user/by-id/'.rawurlencode($identity['id']).'/reset'];
    $last='';$lastHttp=0;
    foreach(pasarguardPanelApiBases($server['panel_url'],$token) as $base){
        foreach($paths as $path){
            $ch=curl_init();
            curl_setopt_array($ch,[
                CURLOPT_URL=>$base.$path,
                CURLOPT_POST=>true,
                CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_CONNECTTIMEOUT=>10,
                CURLOPT_TIMEOUT=>30,
                CURLOPT_SSL_VERIFYHOST=>false,
                CURLOPT_SSL_VERIFYPEER=>false,
                CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_MAXREDIRS=>3,
                CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: Bearer '.$token->access_token]
            ]);
            $raw=curl_exec($ch);$err=curl_error($ch);$http=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
            $lastHttp=$http;
            if($err||$http>=500)return (object)['success'=>false,'msg'=>'PasarGuard response uncertain','quota_review'=>true];
            if($http>=200 && $http<300) return (object)['success'=>true,'http'=>$http,'obj'=>json_decode((string)$raw)];
            $last=trim((string)$raw)!==''?(string)$raw:('HTTP '.$http);
            if(!in_array((int)$http,[404,405,307,308],true)) return (object)['success'=>false,'msg'=>$last,'http'=>$http];
        }
    }
    return (object)['success'=>false,'msg'=>$last ?: 'PasarGuard traffic reset failed','http'=>$lastHttp];
}

function removePasarguardUser($server_id, $remark,$orderId=0){
    global $connection;
    $identity=deltaPgMutationIdentity($server_id,$remark,$orderId);
    if(!$identity)return deltaPgMutationBlocked();
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=? LIMIT 1");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if(!$server_info) return (object)['success'=>false,'msg'=>'PasarGuard server not found'];

    $token = getPasarguardToken($server_id);
    if(empty($token->success)) return (object)['success'=>false,'msg'=>$token->msg ?? 'PasarGuard token error'];

    $paths=['/api/user/by-id/'.rawurlencode($identity['id'])];
    $last=''; $lastHttp=0;
    foreach(pasarguardPanelApiBases($server_info['panel_url'],$token) as $apiBase){
        foreach($paths as $path){
            $curl = curl_init();
            curl_setopt_array($curl, [
                CURLOPT_URL => $apiBase . $path,
                CURLOPT_CUSTOMREQUEST => 'DELETE',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_HTTPHEADER => ['Accept: application/json','Authorization: Bearer ' . $token->access_token]
            ]);
            $raw = curl_exec($curl);
            $err = curl_error($curl);
            $http = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            $lastHttp=$http;
            if($err){ $last=$err; continue; }
            // A 404 may indicate missing permission, route or user; not success.
            if($http === 404){$last='PasarGuard delete identity unavailable';continue;}
            if($http >= 200 && $http < 300){
                return (object)['success'=>true,'msg'=>trim((string)$raw)!==''?$raw:'Deleted','http'=>$http];
            }
            $last=trim((string)$raw)!==''?$raw:('HTTP '.$http);
            if($http===401 || $http===403) return (object)['success'=>false,'msg'=>$last,'http'=>$http];
        }
    }
    return (object)['success'=>false,'msg'=>$last ?: 'PasarGuard delete failed','http'=>$lastHttp];
}

function getMarzbanHosts($server_id){
    global $connection;
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];

    $token = getMarzbanToken($server_id);
    if(isset($token->detail)){return (object) ['success'=>false, 'msg'=>$token->detail];}

    $panel_url .= '/api/core/config';

    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $panel_url);
    curl_setopt($curl, CURLOPT_HTTPGET, true);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_HTTPHEADER, array(
        'Accept: application/json',
        'Authorization: Bearer ' . $token->access_token
    ));

    $response = json_decode(curl_exec($curl));
    
    curl_close($curl);
    return $response;
}
function addMarzbanUser($server_id, $remark, $volume, $days, $plan_id){
    global $connection;
    $stmtType = $connection->prepare("SELECT `type` FROM `server_config` WHERE `id`=? LIMIT 1");
    $stmtType->bind_param("i", $server_id);
    $stmtType->execute();
    $typeRow = $stmtType->get_result()->fetch_assoc();
    $stmtType->close();
    if(($typeRow['type'] ?? '') === 'pasarguard'){
        return addPasarguardUser($server_id, $remark, $volume, $days, $plan_id, 0);
    }
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];
    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    $serverType = $server_info['type'];
    
    
    $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id` = ?");
    $stmt->bind_param('i', $plan_id);
    $stmt->execute();
    $planInfo = json_decode($stmt->get_result()->fetch_assoc()['custom_sni'],true);
    $stmt->close();

    $token = getMarzbanToken($server_id);
    if(isset($token->detail)){return (object) ['success'=>false, 'msg'=>$token->detail];}
    $postFields = array(
        "inbounds" => $planInfo['inbounds'],
        "proxies" => $planInfo['proxies'],
        "expire" => time() + (86400 * $days),
        "data_limit" => $volume * 1073741824,
        "username" => urlencode($remark)
    );


    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $panel_url . "/api/user");
    curl_setopt($curl, CURLOPT_POST, true);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_HTTPHEADER, array(
        'Accept: application/json',
        'Authorization: Bearer ' .  $token->access_token,
        'Content-Type: application/json'
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($postFields));

    $response = json_decode(curl_exec($curl));
    curl_close($curl);
    if(isset($response->detail) || !isset($response->links)){
		$detail = $response->detail;
        return (object) ['success'=>false, 'msg' => is_object($detail)?implode("-", (array) $detail):$detail];
    }
    $userInfo = getMarzbanUserInfo($server_id, $remark);

    return (object) [
        'success'=>true,
        'sub_link'=> $userInfo->subscription_url,
        'vray_links' => $response->links
        ];
}
function editMarzbanConfig($server_id,$info){
    global $connection;
    $stmtType = $connection->prepare("SELECT `type` FROM `server_config` WHERE `id`=? LIMIT 1");
    $stmtType->bind_param("i", $server_id);
    $stmtType->execute();
    $typeRow = $stmtType->get_result()->fetch_assoc();
    $stmtType->close();
    if(($typeRow['type'] ?? '') === 'pasarguard'){
        $identity=deltaPgMutationIdentity($server_id,(string)($info['remark']??''),(int)($info['order_id']??0));
        if(!$identity)return deltaPgMutationBlocked();
        $fields=[];
        $fullReset=!empty($info['full_reset']);

        if($fullReset){
            // Full renewal is a replacement, not an addition: burn old traffic/time,
            // reset usage to zero, then apply the new limit/expiry from NOW.
            $reset=resetPasarguardTraffic($server_id,$info['remark'],$identity['order_id']);
            if(!is_object($reset) || empty($reset->success)) return $reset ?: (object)['success'=>false,'msg'=>'PasarGuard traffic reset failed'];

            $days=(int)($info['days']??0);
            $volume=(float)($info['volume']??0);
            $fields['expire']=$days>0 ? gmdate('c',time()+($days*86400)) : 0;
            $fields['data_limit']=$volume>0 ? (int)floor($volume*1073741824) : 0;
            $fields['status']='active';
            $updated=editPasarguardUser($server_id,$info['remark'],$fields,$identity['order_id']);
            if(is_object($updated)&&empty($updated->success)){$updated->no_mutation=false;$updated->quota_review=true;}
            return $updated;
        }

        // Volume/day-only renewals remain additive exactly as before.
        $user=$identity['user'];
        $currentLimit=0;
        if(is_object($user)) $currentLimit=(int)($user->data_limit ?? $user->dataLimit ?? 0);
        $currentExpireTs=0;
        if(is_object($user) && !empty($user->expire)){
            $tmpTs=is_numeric($user->expire)?(int)$user->expire:strtotime((string)$user->expire);
            if($tmpTs)$currentExpireTs=$tmpTs;
        }
        $baseExpire=($currentExpireTs>time())?$currentExpireTs:time();

        if(isset($info['plus_day'])) $fields['expire']=gmdate('c',$baseExpire+((int)$info['plus_day']*86400));
        elseif(isset($info['days'])) $fields['expire']=gmdate('c',$baseExpire+((int)$info['days']*86400));

        if(isset($info['plus_volume'])) $fields['data_limit']=$currentLimit+(int)floor(((float)$info['plus_volume'])*1073741824);
        elseif(isset($info['volume'])) $fields['data_limit']=$currentLimit+(int)floor(((float)$info['volume'])*1073741824);

        if(isset($info['status']))$fields['status']=$info['status'];
        if(empty($fields))return (object)['success'=>true,'msg'=>'nothing to update'];
        return editPasarguardUser($server_id,$info['remark'],$fields,$identity['order_id']);
    }
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];
    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];

    $token = getMarzbanToken($server_id);
    if(isset($token->detail)){return (object) ['success'=>false, 'msg'=>$token->error];}

    $remark = $info['remark'];
    $configInfo = getMarzbanUser($server_id, $remark, $token);
    
    
    $expireTime = $configInfo->expire;
    $volume = $configInfo->data_limit;
    $configState = $configInfo->status;
    
    if(isset($info['plus_day'])){
        if($expireTime < time()) $expireTime = time() + (86400 * $info['plus_day']);
        else $expireTime += (86400 * $info['plus_day']);
    }
    elseif(isset($info['days'])) $expireTime = time() + (86400 * $info['days']);
    
    if(isset($info['plus_volume'])) $volume += $info['plus_volume'] * 1073741824;
    elseif(isset($info['volume'])){
        $volume = $info['volume'] * 1073741824;
        $response = resetMarzbanTraffic($server_id, $remark, $token);
        
        if(!$response->success) return $response;
    }
    
    $postFields = array(
        "inbounds" => $configInfo->inbounds,
        "proxies" => $configInfo->proxies,
        "expire" => $expireTime,
        "data_limit" => $volume,
        "username" => urlencode($remark),
        "note" => $configInfo->note,
        "data_limit_reset_strategy"=> $configInfo->data_limit_reset_strategy,
        "status" => (!empty($info["preserve_status"]) && $configState === "disabled") ? "disabled" : "active"
    );
    
    $panel_url .=  '/api/user/'. $remark;
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $panel_url);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_CUSTOMREQUEST, 'PUT');
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($postFields));
    curl_setopt($curl, CURLOPT_HTTPHEADER, array(
        'Accept: application/json',
        'Authorization: Bearer ' .  $token->access_token,
        'Content-Type: application/json'
        ));
    
    $response = curl_exec($curl);
    curl_close($curl);
    if(isset($response->detail)){
		$detail = $response->detail;
        return (object) ['success'=>false, 'msg' => is_object($detail)?implode("-", (array) $detail):$detail];
    }
    return (object) ['success'=>true];
}
function resetMarzbanTraffic($server_id, $remark, $token){
    global $connection;
    $q=$connection->prepare("SELECT type FROM server_config WHERE id=? LIMIT 1");
    $q->bind_param('i',$server_id);$q->execute();$type=$q->get_result()->fetch_assoc();$q->close();
    if(($type['type']??'')==='pasarguard')return resetPasarguardTraffic($server_id,$remark);
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];
    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];

    if($token == null) $token = getMarzbanToken($server_id);
    if(isset($token->detail)){return (object) ['success'=>false, 'msg'=>$token->detail];}

    $panel_url .=  '/api/user/' . $remark .'/reset';

    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $panel_url);
    curl_setopt($curl, CURLOPT_POST , true);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_HTTPHEADER, array(
        'Accept: application/json',
        'Authorization: Bearer ' .  $token->access_token
    ));

    $response = curl_exec($curl);
    curl_close($curl);
    if(isset($response->detail)){
		$detail = $response->detail;
        return (object) ['success'=>false, 'msg' => is_object($detail)?implode("-", (array) $detail):$detail];
    }
    return (object) ['success'=>true];
}
function renewMarzbanUUID($server_id,$remark){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if(($server_info['type']??'')==='pasarguard'){
        $identity=deltaPgMutationIdentity($server_id,$remark);
        if(!$identity)return deltaPgMutationBlocked();
        $token=getPasarguardToken($server_id);
        if(empty($token->success)||empty($token->access_token))return (object)['success'=>false,'msg'=>'PasarGuard login failed'];
        foreach(pasarguardPanelApiBases($server_info['panel_url']) as $base){
            $ch=curl_init($base.'/api/user/by-id/'.rawurlencode($identity['id']).'/revoke_sub');
            curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>false,CURLOPT_SSL_VERIFYHOST=>false,CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: Bearer '.$token->access_token]]);
            $raw=curl_exec($ch);$errno=curl_errno($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
            if(!$errno&&$http>=200&&$http<300){
                $obj=json_decode((string)$raw);
                if(is_object($obj))return $obj;
                return (object)['success'=>false,'msg'=>'PasarGuard revoke outcome needs review'];
            }
            if($errno||!in_array($http,[404,405],true))return (object)['success'=>false,'msg'=>'PasarGuard revoke failed; review before retry'];
        }
        return (object)['success'=>false,'msg'=>'PasarGuard revoke endpoint unavailable'];
    }
    $panel_url = $server_info['panel_url'];
    $token = getMarzbanToken($server_id);
    if(isset($token->detail)){return (object) ['success'=>false, 'msg'=>$token->detail];}
    $panel_url .= '/api/user/' . $remark .'/revoke_sub';

    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $panel_url);
    curl_setopt($curl, CURLOPT_POST , true);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_HTTPHEADER, array(
        'Accept: application/json',
        'Authorization: Bearer ' .  $token->access_token
    ));

    $response = json_decode(curl_exec($curl));
    curl_close($curl);
    if(isset($response->detail)){
		$detail = $response->detail;
        return (object) ['success'=>false, 'msg' => is_object($detail)?implode("-", (array) $detail):$detail];
    }
    $response = getMarzbanUserInfo($server_id, $remark);
    return $response;
}

function deleteMarzban($server_id,$remark){
    global $connection;
    $stmtType = $connection->prepare("SELECT `type` FROM `server_config` WHERE `id`=? LIMIT 1");
    $stmtType->bind_param("i", $server_id);
    $stmtType->execute();
    $typeRow = $stmtType->get_result()->fetch_assoc();
    $stmtType->close();
    if(($typeRow['type'] ?? '') === 'pasarguard') return removePasarguardUser($server_id, $remark);
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];
    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    $serverType = $server_info['type'];
    
    $token = getMarzbanToken($server_id);
    if(isset($token->detail)){return (object) ['success'=>false, 'msg'=>$token->detail];}
    $panel_url .=  '/api/user/'. urlencode($remark);

    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $panel_url);
    curl_setopt($curl, CURLOPT_CUSTOMREQUEST, 'DELETE');
    curl_setopt($curl, CURLOPT_HTTPGET, true);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_HTTPHEADER, array(
        'Accept: application/json',
        'Authorization: Bearer ' .  $token->access_token
    ));

    $response = json_decode(curl_exec($curl));
    curl_close($curl);
    
    if(isset($response->detail)){
		$detail = $response->detail;
        return (object) ['success'=>false, 'msg' => is_object($detail)?implode("-", (array) $detail):$detail];
    }
    
    return (object) ['success'=>true];
}
function changeMarzbanState($server_id,$remark){
    global $connection;
    $stmtType = $connection->prepare("SELECT `type` FROM `server_config` WHERE `id`=? LIMIT 1");
    $stmtType->bind_param("i", $server_id);
    $stmtType->execute();
    $typeRow = $stmtType->get_result()->fetch_assoc();
    $stmtType->close();
    if(($typeRow['type'] ?? '') === 'pasarguard') return changePasarguardState($server_id, $remark);
    
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];
    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    $serverType = $server_info['type'];
    
    $token = getMarzbanToken($server_id);
    if(isset($token->detail)){return (object) ['success'=>false, 'msg'=>$token->detail];}
    $configInfo = getMarzbanUser($server_id, $remark, $token);

    $panel_url .=  '/api/user/'. $remark;

    $postFields = array(
        "inbounds" => $configInfo->inbounds,
        "proxies" => $configInfo->proxies,
        "expire" => $configInfo->expire,
        "data_limit" => $configInfo->data_limit,
        "username" => urlencode($remark),
        "note" => $configInfo->note,
        "data_limit_reset_strategy"=> $configInfo->data_limit_reset_strategy,
        "status" => $configInfo->status == "active"?"disabled":"active"
    );


    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $panel_url);
    curl_setopt($curl, CURLOPT_CUSTOMREQUEST, 'PUT');
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_HTTPHEADER, array(
        'Accept: application/json',
        'Authorization: Bearer ' .  $token->access_token,
        'Content-Type: application/json'
    ));
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($postFields));

    $response = json_decode(curl_exec($curl));
    curl_close($curl);

    if(isset($response->detail)){
		$detail = $response->detail;
        return (object) ['success'=>false, 'msg' => is_object($detail)?implode("-", (array) $detail):$detail];
    }
    return (object) ['success'=>true];
}
function getJson($server_id){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = rtrim($server_info['panel_url'], '/');
    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    $serverType = $server_info['type'];

    $loginUrl = $panel_url . '/login';
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
    );

    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 8);
    curl_setopt($curl, CURLOPT_TIMEOUT, 15);
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);

    if($response === false){
        error_log('Panel inbound list login failed for server '.(int)$server_id.': '.curl_error($curl));
        curl_close($curl);
        return null;
    }
    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }

    $loginResponse = json_decode($body,true);
    if(!is_array($loginResponse) || empty($loginResponse['success']) || !$cookies){
        curl_close($curl);
        return null;
    }

    $cookieHeader = 'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]];
    $commonHeaders = array(
        'User-Agent: Mozilla/5.0',
        'Accept: application/json, text/plain, */*',
        'Accept-Language: en-US,en;q=0.5',
        'X-Requested-With: XMLHttpRequest',
        $cookieHeader
    );

    $attempts = array();
    if($serverType == "sanaei" || $serverType == "alireza"){
        $attempts[] = array('url' => $panel_url . "/panel/api/inbounds/list", 'method' => 'GET');
        $attempts[] = array('url' => $panel_url . "/panel/inbound/list", 'method' => 'POST');
    }else{
        $attempts[] = array('url' => $panel_url . "/xui/inbound/list", 'method' => 'POST');
    }

    $lastResponse = '';
    foreach($attempts as $attempt){
        curl_setopt_array($curl, array(
            CURLOPT_URL => $attempt['url'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => $attempt['method'],
            CURLOPT_POSTFIELDS => $attempt['method'] === 'POST' ? '' : null,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => $commonHeaders,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_SSL_VERIFYPEER => false,
        ));
        $lastResponse = curl_exec($curl);
        $decoded = is_string($lastResponse) ? json_decode($lastResponse) : null;
        if($decoded && isset($decoded->obj) && is_array($decoded->obj)){
            curl_close($curl);
            return $decoded;
        }
    }

    curl_close($curl);
    return json_decode($lastResponse);
}
function getNewCert($server_id){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];

    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    
    $loginUrl = $panel_url . '/login';
    
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
        );
        
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);

    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }

    $loginResponse = json_decode($body,true);
    if(!$loginResponse['success']){
        curl_close($curl);
        return $loginResponse;
    }
    
    curl_setopt_array($curl, array(
        CURLOPT_URL => "$panel_url/server/getNewX25519Cert",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HEADER => false,
        CURLOPT_HTTPHEADER => array(
            'User-Agent:  Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
            'Accept:  application/json, text/plain, */*',
            'Accept-Language:  en-US,en;q=0.5',
            'Accept-Encoding:  gzip, deflate',
            'X-Requested-With:  XMLHttpRequest',
            'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]]
        )
    ));

    $response = curl_exec($curl);
    curl_close($curl);
    return $response = json_decode($response);
}
function addUser($server_id, $client_id, $protocol, $port, $expiryTime, $remark, $volume, $netType, $security = 'none', $rahgozar = false, $planId = null){
    global $connection;
    $stmt = $connection->prepare("SELECT * FROM server_config WHERE id=?");
    $stmt->bind_param("i", $server_id);
    $stmt->execute();
    $server_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $panel_url = $server_info['panel_url'];
    $security = $server_info['security'];
    $tlsSettings = $server_info['tlsSettings'];
    $header_type = $server_info['header_type'];
    $request_header = $server_info['request_header'];
    $response_header = $server_info['response_header'];
    $sni = $server_info['sni'];
    $serverType = $server_info['type'];
    $xtlsTitle = ($serverType == "sanaei" || $serverType == "alireza")?"XTLSSettings":"xtlsSettings";
    $reality = $server_info['reality'];

    if(!empty($sni) && ($serverType == "sanaei" || $serverType == "alireza")){
        $tlsSettings = json_decode($tlsSettings,true);
        $tlsSettings['serverName'] = $sni;
        $tlsSettings = json_encode($tlsSettings);
    }
    
    $volume = ($volume == 0) ? 0 : floor($volume * 1073741824);
    $headers = getNewHeaders($netType, $request_header, $response_header, $header_type);
    $generatedSubId = RandomString(16);
//---------------------------------------Trojan------------------------------------//
    if($protocol == 'trojan'){
        // protocol trojan
        if($security == 'none'){
            
            $tcpSettings = '{
        	  "network": "tcp",
        	  "security": "'.$security.'",
        	  "tlsSettings": '.$tlsSettings.',
        	  "tcpSettings": {
                "header": '.$headers.'
              }
        	}';
            $wsSettings = '{
              "network": "ws",
              "security": "'.$security.'", 
        	  "tlsSettings": '.$tlsSettings.',
              "wsSettings": {
                "path": "/",
                "headers": '.$headers.'
              }
            }';
            
        	if($serverType == "sanaei" || $serverType == "alireza"){
                $settings = '{
        	  "clients": [
        		{
        		  "id": "'.$client_id.'",
                  "enable": true,
                  "email": "' . $remark. '",
                  "limitIp": 0,
                  "totalGB": 0,
                  "expiryTime": 0,
                  "subId": "' . $generatedSubId . '"
        		}
        	  ],
        	  "decryption": "none",
        	  "fallbacks": []
        	}';
        	}else{
                $settings = '{
        	  "clients": [
        		{
        		  "id": "'.$client_id.'",
        		  "flow": "",
        		  "email": "' . $remark. '"
        		}
        	  ],
        	  "decryption": "none",
        	  "fallbacks": []
        	}';
        	}
        }elseif($security == 'xtls' && $serverType != "sanaei" && $serverType != "alireza") {
                    $tcpSettings = '{
                	  "network": "tcp",
                	  "security": "'.$security.'",
                	  "' . $xtlsTitle . '": '.$tlsSettings.',
                	  "tcpSettings": {
                        "header": '.$headers.'
                      }
                	}';

                    $wsSettings = '{
                  "network": "ws",
                  "security": "'.$security.'",
            	  "' . $xtlsTitle .'": '.$tlsSettings.',
                  "wsSettings": {
                    "path": "/",
                    "headers": '.$headers.'
                  }
                }';
                    $settings = '{
                  "clients": [
                    {
                      "id": "'.$uniqid.'",
                      "alterId": 0
                    }
                  ],
                  "decryption": "none",
            	  "fallbacks": []
                }';
                }
        
        else{
            $tcpSettings = '{
        	  "network": "tcp",
        	  "security": "'.$security.'",
        	  "tlsSettings": '.$tlsSettings.',
        	  "tcpSettings": {
                "header": '.$headers.'
              }
        	}';
                $wsSettings = '{
              "network": "ws",
              "security": "'.$security.'",
        	  "tlsSettings": '.$tlsSettings.',
              "wsSettings": {
                "path": "/",
                "headers": '.$headers.'
              }
            }';
		if($serverType == "sanaei" || $serverType == "alireza"){
            $settings = '{
		  "clients": [
			{
			  "password": "'.$client_id.'",
              "enable": true,
              "email": "' . $remark. '",
              "limitIp": 0,
              "totalGB": 0,
              "expiryTime": 0,
              "subId": "' . $generatedSubId . '"
			}
		  ],
		  "fallbacks": []
		}';
		}else{
            $settings = '{
		  "clients": [
			{
			  "password": "'.$client_id.'",
			  "flow": "",
			  "email": "' . $remark. '"
			}
		  ],
		  "fallbacks": []
		}';
		}
        }



        $streamSettings = ($netType == 'tcp') ? $tcpSettings : $wsSettings;
		if($netType == 'grpc'){
		    $keyFileInfo = json_decode($tlsSettings,true);
		    $certificateFile = "/root/cert.crt";
		    $keyFile = '/root/private.key';
		    
		    if(isset($keyFileInfo['certificates'])){
		        $certificateFile = $keyFileInfo['certificates'][0]['certificateFile'];
		        $keyFile = $keyFileInfo['certificates'][0]['keyFile'];
		    }

			if($security == 'tls') {
				$streamSettings = '{
  "network": "grpc",
  "security": "tls",
  "tlsSettings": {
    "serverName": "' .
    (!empty($sni) && ($serverType == "sanaei" || $serverType == "alireza") ?  $sni: parse_url($panel_url, PHP_URL_HOST))
     . '",
    "certificates": [
      {
        "certificateFile": "' . $certificateFile . '",
        "keyFile": "' . $keyFile . '"
      }
    ],
    "alpn": []'
    .'
  },
  "grpcSettings": {
    "serviceName": ""
  }
}';
		    }else{
			$streamSettings = '{
  "network": "grpc",
  "security": "none",
  "grpcSettings": {
    "serviceName": "' . parse_url($panel_url, PHP_URL_HOST) . '"
  }
}';
		}
	    }




        // trojan
        $dataArr = array('up' => '0','down' => '0','total' => $volume,'remark' => $remark,'enable' => 'true','expiryTime' => $expiryTime,'listen' => '','port' => $port,'protocol' => $protocol,'settings' => $settings,'streamSettings' => $streamSettings,
            'sniffing' => '{
      "enabled": true,
      "destOverride": [
        "http",
        "tls"
      ]
    }');
    }else {
//-------------------------------------- vmess vless -------------------------------//
        if($rahgozar == true){
            $wsSettings = '{
                  "network": "ws",
                  "security": "none",
                  "wsSettings": {
                    "path": "/wss' . $port . '",
                    "headers": {}
                  }
                }';
            if($serverType == "sanaei" || $serverType == "alireza"){
                $settings = '{
        	  "clients": [
        		{
        		  "id": "'.$client_id.'",
                  "enable": true,
        		  "email": "' . $remark. '",
                  "limitIp": 0,
                  "totalGB": 0,
                  "expiryTime": 0,
                  "subId": "' . $generatedSubId . '"
        		}
        	  ],
        	  "decryption": "none",
        	  "fallbacks": []
        	}';
            }else{
                $settings = '{
        	  "clients": [
        		{
        		  "id": "'.$client_id.'",
        		  "flow": "",
        		  "email": "' . $remark. '"
        		}
        	  ],
        	  "decryption": "none",
        	  "fallbacks": []
        	}';
            }
        }else{
            if($security == 'tls') {
                $tcpSettings = '{
        	  "network": "tcp",
        	  "security": "'.$security.'",
        	  "tlsSettings": '.$tlsSettings.',
        	  "tcpSettings": {
                "header": '.$headers.'
              }
        	}';
                $wsSettings = '{
              "network": "ws",
              "security": "'.$security.'",
        	  "tlsSettings": '.$tlsSettings.',
              "wsSettings": {
                "path": "/",
                "headers": '.$headers.'
              }
            }';
            if($serverType == "sanaei" || $serverType == "alireza"){
                $settings = '{
              "clients": [
                {
                  "id": "'.$client_id.'",
                  "enable": true,
                  "email": "' . $remark. '",
                  "limitIp": 0,
                  "totalGB": 0,
                  "expiryTime": 0,
                  "subId": "' . $generatedSubId . '"
                }
              ],
              "disableInsecureEncryption": false
            }';
            }else{
                $settings = '{
              "clients": [
                {
                  "id": "'.$client_id.'",
                  "alterId": 0
                }
              ],
              "disableInsecureEncryption": false
            }';
            }
            }elseif($security == 'xtls' && $serverType != "sanaei" && $serverType != "alireza") {
                $tcpSettings = '{
        	  "network": "tcp",
        	  "security": "'.$security.'",
        	  "' . $xtlsTitle . '": '.$tlsSettings.',
        	  "tcpSettings": {
                "header": '.$headers.'
              }
        	}';
                $wsSettings = '{
              "network": "ws",
              "security": "'.$security.'",
        	  "' . $xtlsTitle . '": '.$tlsSettings.',
              "wsSettings": {
                "path": "/",
                "headers": '.$headers.'
              }
            }';
                $settings = '{
              "clients": [
                {
                  "id": "'.$client_id.'",
                  "alterId": 0
                }
              ],
              "disableInsecureEncryption": false
            }';
            }else {
                $tcpSettings = '{
        	  "network": "tcp",
        	  "security": "none",
        	  "tcpSettings": {
        		"header": '.$headers.'
        	  }
        	}';
                $wsSettings = '{
              "network": "ws",
              "security": "none",
              "wsSettings": {
                "path": "/",
                "headers": '.$headers.'
              }
            }';
            if($serverType == "sanaei" || $serverType == "alireza"){
                $settings = '{
        	  "clients": [
        		{
        		  "id": "'.$client_id.'",
        		  "enable": true,
        		  "email": "' . $remark. '",
                  "limitIp": 0,
                  "totalGB": 0,
                  "expiryTime": 0,
                  "subId": "' . $generatedSubId . '"
        		}
        	  ],
        	  "decryption": "none",
        	  "fallbacks": []
        	}';
            }else{
                $settings = '{
        	  "clients": [
        		{
        		  "id": "'.$client_id.'",
        		  "flow": "",
        		  "email": "' . $remark. '"
        		}
        	  ],
        	  "decryption": "none",
        	  "fallbacks": []
        	}';
            }
            }
        }
        
        
		if($protocol == 'vless'){
		    if($serverType =="sanaei" || $serverType == "alireza"){
		        if($reality == "true"){
	                $stmt = $connection->prepare("SELECT * FROM `server_plans` WHERE `id`=?");
                    $stmt->bind_param("i", $planId);
                    $stmt->execute();
                    $file_detail = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                
                    $dest = !empty($file_detail['dest'])?$file_detail['dest']:"yahoo.com";
                    $serverNames = !empty($file_detail['serverNames'])?$file_detail['serverNames']:
                                '[
                                    "yahoo.com",
                                    "www.yahoo.com"
                                ]';
                    $spiderX = !empty($file_detail['spiderX'])?$file_detail['spiderX']:"";
                    $flow = isset($file_detail['flow']) && $file_detail['flow'] != "None" ? $file_detail['flow'] : "";
                    


		            $certInfo = getNewCert($server_id)->obj;
		            $publicKey = $certInfo->publicKey;
		            $privateKey = $certInfo->privateKey;
		            $shortId = RandomString(8, "small");
		            $serverName = json_decode($tlsSettings,true)['serverName'];
		            if($netType == "grpc"){
    		            $tcpSettings = '{
                          "network": "grpc",
                          "security": "reality",
                          "realitySettings": {
                            "show": false,
                            "xver": 0,
                            "dest": "' . $dest . '",
                            "serverNames":' . $serverNames . ',
                            "privateKey": "' . $privateKey . '",
                            "minClient": "",
                            "maxClient": "",
                            "maxTimediff": 0,
                            "shortIds": [
                              "' . $shortId .'"
                            ],
                            "settings": {
                              "publicKey": "' . $publicKey . '",
                              "fingerprint": "firefox",
                              "serverName": "' . $serverName . '",
                              "spiderX": "' . $spiderX . '"
                            }
                          },
                          "grpcSettings": {
                            "serviceName": "",
                    		"multiMode": false
                          }
                        }';
		            }else{
    		            $tcpSettings = '{
                          "network": "tcp",
                          "security": "reality",
                          "realitySettings": {
                            "show": false,
                            "xver": 0,
                            "dest": "' . $dest . '",
                            "serverNames":' . $serverNames . ',
                            "privateKey": "' . $privateKey . '",
                            "minClient": "",
                            "maxClient": "",
                            "maxTimediff": 0,
                            "shortIds": [
                              "' . $shortId .'"
                            ],
                            "settings": {
                              "publicKey": "' . $publicKey . '",
                              "fingerprint": "firefox",
                              "serverName": "' . $serverName . '",
                              "spiderX": "' . $spiderX . '"
                            }
                          },
                          "tcpSettings": {
                            "acceptProxyProtocol": false,
                    		"header": '.$headers.'
                          }
                        }';
		            }
    			    $settings = '{
        			  "clients": [
        				{
        				  "id": "'.$client_id.'",
        				  "enable": true,
                          "email": "' . $remark. '",
                          "flow": "' . $flow .'",
                          "limitIp": 0,
                          "totalGB": 0,
                          "expiryTime": 0,
                          "subId": "' . $generatedSubId . '"
        				}
        			  ],
        			  "decryption": "none",
        			  "fallbacks": []
        			}';
		            $netType = "tcp";
		        }else{
    			    $settings = '{
        			  "clients": [
        				{
        				  "id": "'.$client_id.'",
        				  "enable": true,
                          "email": "' . $remark. '",
                          "limitIp": 0,
                          "totalGB": 0,
                          "expiryTime": 0,
                          "subId": "' . $generatedSubId . '"
        				}
        			  ],
        			  "decryption": "none",
        			  "fallbacks": []
        			}';
		        }
		    }else{
			$settings = '{
			  "clients": [
				{
				  "id": "'.$client_id.'",
				  "flow": "",
				  "email": "' . $remark. '"
				}
			  ],
			  "decryption": "none",
			  "fallbacks": []
			}';
		    }
		}

        $streamSettings = ($netType == 'tcp') ? $tcpSettings : $wsSettings;
		if($netType == 'grpc' && $reality != "true"){
		    $keyFileInfo = json_decode($tlsSettings,true);
		    $certificateFile = "/root/cert.crt";
		    $keyFile = '/root/private.key';
		    
		    if(isset($keyFileInfo['certificates'])){
		        $certificateFile = $keyFileInfo['certificates'][0]['certificateFile'];
		        $keyFile = $keyFileInfo['certificates'][0]['keyFile'];
		    }

			if($security == 'tls') {
				$streamSettings = '{
  "network": "grpc",
  "security": "tls",
  "tlsSettings": {
    "serverName": "' . parse_url($panel_url, PHP_URL_HOST) . '",
    "certificates": [
      {
        "certificateFile": "' . $certificateFile . '",
        "keyFile": "' . $keyFile . '"
      }
    ],
    "alpn": []
  },
  "grpcSettings": {
    "serviceName": ""
  }
}';
		    }else{
			$streamSettings = '{
  "network": "grpc",
  "security": "none",
  "grpcSettings": {
    "serviceName": "' . parse_url($panel_url, PHP_URL_HOST) . '"
  }
}';
		}
	    }

        if(($serverType == "sanaei" || $serverType == "alireza") && $reality == "true"){
            $sniffing = '{
              "enabled": true,
              "destOverride": [
                "http",
                "tls",
                "quic"
              ]
            }';
        }else{
            $sniffing = '{
        	  "enabled": true,
        	  "destOverride": [
        		"http",
        		"tls"
        	  ]
        	}';
        }
        // vmess - vless
        $dataArr = array('up' => '0','down' => '0','total' => $volume, 'remark' => $remark,'enable' => 'true','expiryTime' => $expiryTime,'listen' => '','port' => $port,'protocol' => $protocol,'settings' => $settings,'streamSettings' => $streamSettings
        ,'sniffing' => $sniffing);
    }
    
    $phost = str_ireplace('https://','',str_ireplace('http://','',$panel_url));
    $serverName = $server_info['username'];
    $serverPass = $server_info['password'];
    
    $loginUrl = $panel_url . '/login';
    
    $postFields = array(
        "username" => $serverName,
        "password" => $serverPass
        );
        
        
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $loginUrl);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_POST, 1);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($curl, CURLOPT_TIMEOUT, 3); 
    curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($postFields));
    curl_setopt($curl, CURLOPT_HEADER, 1);
    $response = curl_exec($curl);

    $header_size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $header = substr($response, 0, $header_size);
    $body = substr($response, $header_size);
    preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches);
    $cookies = array();
    foreach($matches[1] as $item) {
        parse_str($item, $cookie);
        $cookies = array_merge($cookies, $cookie);
    }

    $loginResponse = json_decode($body,true);

    if(!$loginResponse['success']){
        curl_close($curl);
        return $loginResponse;
    }
    
    $cookieHeader = 'Cookie: ' . array_keys($cookies)[0] . "=" . $cookies[array_keys($cookies)[0]];
    $commonHeaders = array(
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0',
        'Accept: application/json, text/plain, */*',
        'Accept-Language: en-US,en;q=0.5',
        'Accept-Encoding: gzip, deflate',
        'X-Requested-With: XMLHttpRequest',
        $cookieHeader
    );

    $rawResponse = '';
    if($serverType == "sanaei" || $serverType == "alireza"){
        $urls = array($panel_url . "/panel/api/inbounds/add", $panel_url . "/panel/inbound/add");
        foreach($urls as $url){
            curl_setopt_array($curl, array(
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => '',
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => http_build_query($dataArr),
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HEADER => false,
                CURLOPT_HTTPHEADER => array_merge($commonHeaders, array('Content-Type: application/x-www-form-urlencoded'))
            ));
            $rawResponse = curl_exec($curl);
            $decoded = $rawResponse ? json_decode($rawResponse) : null;
            if($decoded || !empty(trim((string)$rawResponse))) break;
        }
    }else{
        curl_setopt_array($curl, array(
            CURLOPT_URL => $panel_url . "/xui/inbound/add",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $dataArr,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => $commonHeaders
        ));
        $rawResponse = curl_exec($curl);
    }
    curl_close($curl);
    return xuiFinalizeCreateResponse($server_id, $client_id, null, $remark, $rawResponse, $generatedSubId);
}




// -------- Admin: Rename built-in buttons / start text
function getRenameButtonsKeys($page=0){
    global $buttonValues;
    $items=[
        ['key'=>'start_message','title'=>'پیام شروع'],
        ['key'=>'bot_is_updating','title'=>'متن بروزرسانی ربات'],
        ['key'=>'delta_config_shop','title'=>$buttonValues['delta_config_shop']],
        ['key'=>'delta_app_shop','title'=>$buttonValues['delta_app_shop']],
        ['key'=>'buy_subscriptions','title'=>$buttonValues['buy_subscriptions']??'خرید کانفیگ جدید'],
        ['key'=>'my_subscriptions','title'=>$buttonValues['my_subscriptions']??'سرویس‌های من'],
        ['key'=>'my_info','title'=>$buttonValues['my_info']??'مشخصات حساب'],
        ['key'=>'increase_wallet','title'=>$buttonValues['increase_wallet']??'افزایش موجودی'],
        ['key'=>'reseller_bot_shop','title'=>$buttonValues['reseller_bot_shop']??'ربات نمایندگی'],
        ['key'=>'my_reseller_bots','title'=>$buttonValues['my_reseller_bots']??'ربات‌های من'],
        ['key'=>'request_agency','title'=>$buttonValues['request_agency']??'درخواست نمایندگی'],
        ['key'=>'agency_setting','title'=>$buttonValues['agency_setting']??'پنل همکاری'],
        ['key'=>'agent_one_buy','title'=>$buttonValues['agent_one_buy']??'خرید تکی'],
        ['key'=>'agent_much_buy','title'=>$buttonValues['agent_much_buy']??'خرید انبوه'],
        ['key'=>'shared_existence','title'=>$buttonValues['shared_existence']??'وضعیت سرویس اشتراکی'],
        ['key'=>'individual_existence','title'=>$buttonValues['individual_existence']??'وضعیت سرویس اختصاصی'],
        ['key'=>'search_config','title'=>$buttonValues['search_config']??'وضعیت کانفیگ'],
        ['key'=>'invite_friends','title'=>$buttonValues['invite_friends']??'زیرمجموعه‌گیری'],
        ['key'=>'test_account','title'=>$buttonValues['test_account']??'دریافت اکانت تست'],
        ['key'=>'cloud_vps_buy','title'=>$buttonValues['cloud_vps_buy']??'خرید سرور ابری'],
        ['key'=>'card_to_card_text','title'=>'📝 تغییر متن کارت به کارت'],
        ['key'=>'payment_photo_prompt','title'=>'📷 متن درخواست عکس رسید'],
        ['key'=>'payment_sms_prompt','title'=>'📩 متن درخواست پیامک واریزی'],
        ['key'=>'buy_sub_select_location','title'=>'مرحله یک:'],
        ['key'=>'buy_sub_select_category','title'=>'مرحله دو:'],
        ['key'=>'buy_sub_select_plan','title'=>'مرحله سه:'],
        ['key'=>'increase_wallet_prompt','title'=>'متن افزایش موجودی'],
    ];
    $keys=[];
    $row=[];
    foreach($items as $item){
        $row[]=['text'=>$item['title'],'callback_data'=>'renameBtnKey_'.$item['key']];
        if(count($row)===2){ $keys[]=$row; $row=[]; }
    }
    if($row) $keys[]=$row;
    $keys[]=[['text'=>'🔙 بازگشت','callback_data'=>'mainMenuButtons']];
    return json_encode(['inline_keyboard'=>$keys],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}

// -------- Admin: Main menu layout / arrangement
function getArrangeButtonsMenuKeys(){
    global $buttonValues;
    $cols = (int)getSettingValue("MAIN_MENU_COLUMNS","2");
    if($cols < 1) $cols = 1;
    if($cols > 3) $cols = 3;
    $swapBuy = getSettingValue("MAIN_MENU_SWAP_BUY","0") === "1";
    $swapServices = getSettingValue("MAIN_MENU_SWAP_SERVICES","0") === "1";

    $colsLabel = ($cols==1) ? "۱ ستون" : (($cols==2) ? "۲ ستون" : "۳ ستون");
    $buySide = $swapBuy ? "چپ" : "راست";
    $srvSide = $swapServices ? "چپ" : "راست";

    $keys = [
        [['text'=>"🧱 تعداد ستون‌ها: ".$colsLabel, 'callback_data'=>"cycleMainCols"]],
        [['text'=>"🛒 ترتیب خرید و سرویس‌ها: ".$buySide, 'callback_data'=>"toggleSwapBuy"]],
        [['text'=>"🧾 سرویس‌ها سمت: ".$srvSide, 'callback_data'=>"toggleSwapServices"]],
        [['text'=>"↕️ چینش سایر دکمه‌ها", 'callback_data'=>"arrangeMainOrderText"]],
        [['text'=>"🔙 بازگشت", 'callback_data'=>"mainMenuButtons"]],
    ];
    return json_encode(['inline_keyboard'=>$keys],488);
}

// -------- Admin: Arrange MAIN_BUTTONS (custom) order
function getArrangeMainButtonsKeys(){
    global $connection, $buttonValues;
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` LIKE '%MAIN_BUTTONS%'");
    $stmt->execute();
    $buttons = $stmt->get_result();
    $stmt->close();
    $items = array();
    while($row=$buttons->fetch_assoc()){
        if(strpos($row['type'],"MAIN_BUTTONS")===0){
            $items[] = ['id'=>$row['id'],'title'=>str_replace("MAIN_BUTTONS","",$row['type'])];
        }
    }
    // load order
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type`='MAIN_BUTTONS_ORDER'");
    $stmt->execute();
    $orderVal = $stmt->get_result()->fetch_assoc()['value']??null;
    $stmt->close();
    $order = $orderVal?json_decode($orderVal,true):array();
    if(!is_array($order)) $order=array();
    // build ordered list
    $map = array();
    foreach($items as $it){ $map[$it['id']] = $it; }
    $ordered=array();
    foreach($order as $oid){
        if(isset($map[$oid])){ $ordered[] = $map[$oid]; unset($map[$oid]); }
    }
    foreach($map as $it){ $ordered[]=$it; }
    $keys=array();
    if(count($ordered)==0){
        $keys[]=[['text'=>"دکمه ای یافت نشد ❕",'callback_data'=>"deltach"]];
    }else{
        for($i=0;$i<count($ordered);$i++){
            $id=$ordered[$i]['id'];
            $title=$ordered[$i]['title'];
            $row=array();
            $row[]=['text'=>"⬆️",'callback_data'=>"moveMainBtn_up_" . $id];
            $row[]=['text'=>$title,'callback_data'=>"deltach"];
            $row[]=['text'=>"⬇️",'callback_data'=>"moveMainBtn_down_" . $id];
            $keys[]=$row;
        }
    }
    $keys[]=[['text'=>"✏️ تنظیم ترتیب با ارسال شماره‌ها",'callback_data'=>"arrangeMainOrderText"]];
$keys[]=[['text'=>"🔙 بازگشت",'callback_data'=>"mainMenuButtons"]];
    return json_encode(['inline_keyboard'=>$keys],488);
}
function moveMainButtonOrder($rowId, $dir){
    global $connection;
    $rowId = (int)$rowId;
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type` LIKE '%MAIN_BUTTONS%'");
    $stmt->execute();
    $buttons = $stmt->get_result();
    $stmt->close();
    $ids=array();
    while($row=$buttons->fetch_assoc()){
        if(strpos($row['type'],"MAIN_BUTTONS")===0) $ids[]=(int)$row['id'];
    }
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type`='MAIN_BUTTONS_ORDER'");
    $stmt->execute();
    $orderVal = $stmt->get_result()->fetch_assoc()['value']??null;
    $stmt->close();
    $order = $orderVal?json_decode($orderVal,true):array();
    if(!is_array($order)) $order=array();
    // merge with current ids
    $current=array();
    foreach($order as $oid){
        if(in_array((int)$oid,$ids,true)) $current[]=(int)$oid;
    }
    foreach($ids as $id){
        if(!in_array($id,$current,true)) $current[]=$id;
    }
    $idx=array_search($rowId,$current,true);
    if($idx===false) return;
    if($dir=="up" && $idx>0){
        $tmp=$current[$idx-1]; $current[$idx-1]=$current[$idx]; $current[$idx]=$tmp;
    }
    if($dir=="down" && $idx < count($current)-1){
        $tmp=$current[$idx+1]; $current[$idx+1]=$current[$idx]; $current[$idx]=$tmp;
    }
    $newVal=json_encode($current);
    $stmt = $connection->prepare("SELECT * FROM `setting` WHERE `type`='MAIN_BUTTONS_ORDER'");
    $stmt->execute();
    $exists=$stmt->get_result()->num_rows;
    $stmt->close();
    if($exists>0){
        $stmt=$connection->prepare("UPDATE `setting` SET `value`=? WHERE `type`='MAIN_BUTTONS_ORDER'");
        $stmt->bind_param("s",$newVal);
    }else{
        $type="MAIN_BUTTONS_ORDER";
        $stmt=$connection->prepare("INSERT INTO `setting` (`type`,`value`) VALUES (?,?)");
        $stmt->bind_param("ss",$type,$newVal);
    }
    $stmt->execute();
    $stmt->close();
}


// ---------- PasarGuard custom renewal helper functions ----------
function pgRenewEnsureTables(){
    global $connection;
    $connection->query("CREATE TABLE IF NOT EXISTS `pg_renew_plans` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `kind` varchar(20) NOT NULL,
      `title` varchar(150) NOT NULL,
      `amount` float NOT NULL DEFAULT 0,
      `price` int(11) NOT NULL DEFAULT 0,
      `descr` text NULL,
      `active` int(11) NOT NULL DEFAULT 1,
      `created_at` int(11) NOT NULL DEFAULT 0,
      PRIMARY KEY (`id`)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_persian_ci");
}
function pgRenewSetting($key, $default='on'){
    global $connection;
    $type = 'PG_RENEW_' . $key;
    $stmt=$connection->prepare("SELECT `value` FROM `setting` WHERE `type`=? LIMIT 1");
    $stmt->bind_param('s',$type); $stmt->execute(); $res=$stmt->get_result(); $stmt->close();
    if($res && $res->num_rows>0) return $res->fetch_assoc()['value'];
    $stmt=$connection->prepare("INSERT INTO `setting` (`type`,`value`) VALUES (?,?)");
    $stmt->bind_param('ss',$type,$default); $stmt->execute(); $stmt->close();
    return $default;
}
function pgRenewSetSetting($key,$value){
    global $connection;
    $type='PG_RENEW_'.$key;
    $stmt=$connection->prepare("SELECT `id` FROM `setting` WHERE `type`=? LIMIT 1");
    $stmt->bind_param('s',$type); $stmt->execute(); $exists=$stmt->get_result()->num_rows>0; $stmt->close();
    if($exists){ $stmt=$connection->prepare("UPDATE `setting` SET `value`=? WHERE `type`=?"); $stmt->bind_param('ss',$value,$type); }
    else { $stmt=$connection->prepare("INSERT INTO `setting` (`type`,`value`) VALUES (?,?)"); $stmt->bind_param('ss',$type,$value); }
    $stmt->execute(); $stmt->close();
}
function pgRenewMainKeyboard(){
    global $buttonValues;
    pgRenewEnsureTables();
    $main=pgRenewSetting('MAIN_STATE','on');
    $full=pgRenewSetting('FULL_STATE','on');
    $vol=pgRenewSetting('VOLUME_STATE','on');
    $day=pgRenewSetting('DAY_STATE','on');
    return json_encode(['inline_keyboard'=>[
        [['text'=>'تمدید پاسارگارد: '.($main=='on'?'روشن ✅':'خاموش ❌'),'callback_data'=>'pgRenewToggle_MAIN_STATE']],
        [['text'=>'تمدید کلی: '.($full=='on'?'روشن ✅':'خاموش ❌'),'callback_data'=>'pgRenewToggle_FULL_STATE']],
        [['text'=>'پلن‌های گیگی: '.($vol=='on'?'روشن ✅':'خاموش ❌'),'callback_data'=>'pgRenewToggle_VOLUME_STATE'],['text'=>'پلن‌های روز: '.($day=='on'?'روشن ✅':'خاموش ❌'),'callback_data'=>'pgRenewToggle_DAY_STATE']],
        [['text'=>'➕ ساخت پلن گیگی','callback_data'=>'pgRenewAdd_volume'],['text'=>'➕ ساخت پلن روز','callback_data'=>'pgRenewAdd_day']],
        [['text'=>'📦 مدیریت پلن‌های گیگی','callback_data'=>'pgRenewList_volume'],['text'=>'📅 مدیریت پلن‌های روز','callback_data'=>'pgRenewList_day']],
        [['text'=>$buttonValues['back_button'],'callback_data'=>'backplan']]
    ]], JSON_UNESCAPED_UNICODE);
}
function pgRenewPlanListKeyboard($kind){
    global $connection,$buttonValues;
    pgRenewEnsureTables();
    $stmt=$connection->prepare("SELECT * FROM `pg_renew_plans` WHERE `kind`=? ORDER BY `id` ASC");
    $stmt->bind_param('s',$kind); $stmt->execute(); $res=$stmt->get_result(); $stmt->close();
    $rows=[]; $label = $kind=='volume'?'گیگ':'روز';
    while($p=$res->fetch_assoc()){
        $rows[]=[['text'=>(($p['active']?'✅ ':'🚫 ').$p['title']),'callback_data'=>'pgRenewEdit_'.$p['id']]];
    }
    if(empty($rows)) $rows[]=[['text'=>'لیست خالی است','callback_data'=>'deltach']];
    $rows[]=[['text'=>'➕ ساخت پلن '.$label,'callback_data'=>'pgRenewAdd_'.$kind]];
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>'pgRenewManage']];
    return json_encode(['inline_keyboard'=>$rows], JSON_UNESCAPED_UNICODE);
}
function pgRenewEditKeyboard($id){
    global $connection,$buttonValues;
    pgRenewEnsureTables();
    $stmt=$connection->prepare("SELECT * FROM `pg_renew_plans` WHERE `id`=? LIMIT 1");
    $stmt->bind_param('i',$id); $stmt->execute(); $p=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if(!$p) return null;
    $kind=$p['kind']; $unit=$kind=='volume'?'گیگ':'روز';
    return json_encode(['inline_keyboard'=>[
        [['text'=>'نام دکمه: '.$p['title'],'callback_data'=>'pgRenewChange_title_'.$id]],
        [['text'=>'مقدار: '.$p['amount'].' '.$unit,'callback_data'=>'pgRenewChange_amount_'.$id],['text'=>'قیمت: '.number_format($p['price']).' تومان','callback_data'=>'pgRenewChange_price_'.$id]],
        [['text'=>'توضیحات','callback_data'=>'pgRenewChange_descr_'.$id],['text'=>($p['active']?'خاموش کردن 🚫':'روشن کردن ✅'),'callback_data'=>'pgRenewTogglePlan_'.$id]],
        [['text'=>'حذف ❌','callback_data'=>'pgRenewDelete_'.$id]],
        [['text'=>$buttonValues['back_button'],'callback_data'=>'pgRenewList_'.$kind]]
    ]], JSON_UNESCAPED_UNICODE);
}
function pgRenewUserMenuKeyboard($orderId, $serverId){
    global $connection,$buttonValues;
    pgRenewEnsureTables();
    $rows=[];
    if(pgRenewSetting('MAIN_STATE','on')!='on') return null;
    if(pgRenewSetting('FULL_STATE','on')=='on') $rows[]=[['text'=>'🔁 تمدید کلی','callback_data'=>'pgRenewFull_'.$orderId]];
    $tmp=[];
    if(pgRenewSetting('VOLUME_STATE','on')=='on') $tmp[]=['text'=>'➕ تمدید حجم','callback_data'=>'pgRenewVolList_'.$orderId];
    if(pgRenewSetting('DAY_STATE','on')=='on') $tmp[]=['text'=>'➕ تمدید تاریخ','callback_data'=>'pgRenewDayList_'.$orderId];
    if(!empty($tmp)) $rows[]=$tmp;
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>'orderDetails'.$orderId]];
    return json_encode(['inline_keyboard'=>$rows], JSON_UNESCAPED_UNICODE);
}
function pgRenewUserCustomPlansKeyboard($orderId, $kind){
    global $connection,$buttonValues;
    pgRenewEnsureTables();
    $stmt=$connection->prepare("SELECT * FROM `pg_renew_plans` WHERE `kind`=? AND `active`=1 ORDER BY `id` ASC");
    $stmt->bind_param('s',$kind); $stmt->execute(); $res=$stmt->get_result(); $stmt->close();
    $rows=[]; $unit=$kind=='volume'?'گیگ':'روز';
    while($p=$res->fetch_assoc()){
        $rows[]=[['text'=>$p['title'].' | '.$p['amount'].' '.$unit.' | '.number_format($p['price']).' تومان','callback_data'=>'pgRenewBuyCustom_'.$orderId.'_'.$p['id']]];
    }
    if(empty($rows)) $rows[]=[['text'=>'فعلاً پلنی ثبت نشده','callback_data'=>'deltach']];
    $rows[]=[['text'=>$buttonValues['back_button'],'callback_data'=>'pgRenewMenu'.$orderId]];
    return json_encode(['inline_keyboard'=>$rows], JSON_UNESCAPED_UNICODE);
}
function pgRenewQuotaInfoByPayType($payType){
    global $connection;
    $payType=(string)$payType;
    $info=['eligible'=>false,'order_id'=>0,'days'=>0,'volume'=>0.0,'quota_charge'=>0,'kind'=>'','plan_id'=>0];
    if(preg_match('/^PG_RENEW_FULL_(\d+)_(\d+)$/',$payType,$m)){
        $info['order_id']=(int)$m[1]; $pid=(int)$m[2]; $info['plan_id']=$pid;
        $stmt=$connection->prepare("SELECT * FROM `server_plans` WHERE `id`=? AND `active`=1 LIMIT 1");
        if(!$stmt) return $info;
        $stmt->bind_param('i',$pid); $stmt->execute(); $plan=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if(!$plan) return $info;
        $info['eligible']=true;
        $info['kind']='full';
        $info['days']=(int)($plan['days']??0);
        $info['volume']=(float)($plan['volume']??0);
        $info['quota_charge']=(int)ceil((float)getPlanQuotaChargeVolume($plan,1));
    }elseif(preg_match('/^PG_RENEW_VOLUME_(\d+)_(\d+)$/',$payType,$m)){
        $info['order_id']=(int)$m[1]; $pid=(int)$m[2];
        $stmt=$connection->prepare("SELECT `amount` FROM `pg_renew_plans` WHERE `id`=? AND `active`=1 AND `kind`='volume' LIMIT 1");
        if(!$stmt) return $info;
        $stmt->bind_param('i',$pid); $stmt->execute(); $plan=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if(!$plan) return $info;
        $info['eligible']=true;
        $info['kind']='volume';
        $info['volume']=(float)($plan['amount']??0);
        $info['quota_charge']=(int)ceil(max(0,(float)$info['volume']));
    }
    // PG_RENEW_DAY is intentionally excluded: date-only renewals always require payment.
    if($info['quota_charge']<=0) $info['eligible']=false;
    return $info;
}
function pgRenewPaymentKeyboard($hash, $price){
    global $botState,$buttonValues,$botUrl,$connection,$paymentKeys;
    $priceTxt = number_format((int)$price) . ' تومان';
    $keyboard=[];

    // Full and volume renewals can be paid from the user's GB quota when enough quota remains.
    // Date-only renewal never receives this button.
    $stmt=$connection->prepare("SELECT `user_id`,`type` FROM `pays` WHERE `hash_id`=? LIMIT 1");
    if($stmt){
        $stmt->bind_param('s',$hash); $stmt->execute(); $pay=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if($pay){
            $qInfo=pgRenewQuotaInfoByPayType($pay['type']??'');
            if(!empty($qInfo['eligible'])){
                $remaining=getUserRemainingBuyVolume((int)$pay['user_id']);
                if($remaining!==null && $remaining >= (int)$qInfo['quota_charge']){
                    $keyboard[]=[['text'=>'🎁 تمدید از سهمیه ('.(int)$qInfo['quota_charge'].' گیگ)','callback_data'=>'pgRenewPayQuota'.$hash]];
                }
            }
        }
    }

    if(($botState['walletState']??'off')=='on') $keyboard[]=[['text'=>'پرداخت از موجودی '.$priceTxt,'callback_data'=>'pgRenewPayWallet'.$hash]];
    if(($botState['cartToCartState']??'off')=='on') $keyboard[]=[['text'=>'کارت به کارت '.$priceTxt,'callback_data'=>'pgRenewPayCart'.$hash]];
    if(($botState['zarinpal']??'off')=='on') $keyboard[]=[['text'=>$buttonValues['zarinpal_gateway'],'url'=>$botUrl.'pay/?zarinpal&hash_id='.$hash]];
    if(($botState['nextpay']??'off')=='on') $keyboard[]=[['text'=>$buttonValues['nextpay_gateway'],'url'=>$botUrl.'pay/?nextpay&hash_id='.$hash]];
    if(($botState['usdtState']??'off')=='on' && !empty($paymentKeys['usdtwallet'])) $keyboard[]=[['text'=>'💵 پرداخت ارزی (USDT)','callback_data'=>'payWithUsdt'.$hash]];
    $keyboard[]=[['text'=>$buttonValues['back_button'],'callback_data'=>'mainMenu']];
    return json_encode(['inline_keyboard'=>$keyboard], JSON_UNESCAPED_UNICODE);
}
function pgRenewCreatePay($userId,$payType,$price){
    global $connection;
    $hash=RandomString(24);
    $time=time();
    $stmt=$connection->prepare("INSERT INTO `pays` (`hash_id`,`user_id`,`type`,`plan_id`,`volume`,`day`,`price`,`request_date`,`state`) VALUES (?, ?, ?, 0, 0, 0, ?, ?, 'pending')");
    $stmt->bind_param('sisii',$hash,$userId,$payType,$price,$time);
    $stmt->execute(); $stmt->close();
    if(function_exists('bfApplyInvoice')) bfApplyInvoice($hash);
    return $hash;
}
function pgRenewApply($orderId,$days,$volume,$fullReset=false,$fullPlanId=0,$invoiceHash='',$buyer=0){
    return deltaResellerPgRenew($orderId,$days,$volume,$fullReset,$fullPlanId,(string)$invoiceHash,(int)$buyer);
}
function pgRenewApplyRemote($orderId,$days,$volume,$fullReset=false,$fullPlanId=0){
    global $connection;
    $orderId=(int)$orderId;$days=(int)$days;$volume=(float)$volume;$fullPlanId=(int)$fullPlanId;
    $stmt=$connection->prepare("SELECT * FROM `orders_list` WHERE `id`=? LIMIT 1");
    $stmt->bind_param('i',$orderId);$stmt->execute();$order=$stmt->get_result()->fetch_assoc();$stmt->close();
    if(!$order)return (object)['success'=>false,'msg'=>'order not found'];
    $server_id=(int)$order['server_id'];$remark=(string)$order['remark'];

    if($fullReset){
        $stmt=$connection->prepare("SELECT `type` FROM `server_config` WHERE `id`=? LIMIT 1");
        $stmt->bind_param('i',$server_id);$stmt->execute();$srv=$stmt->get_result()->fetch_assoc();$stmt->close();
        if(($srv['type']??'')!=='pasarguard')return (object)['success'=>false,'msg'=>'full reset is only available for PasarGuard'];

        if($fullPlanId>0){
            $stmt=$connection->prepare("SELECT `id` FROM `server_plans` WHERE `id`=? AND `server_id`=? AND `type`='pasarguard' AND `active`=1 AND COALESCE(`show_full_renew`,1)=1 LIMIT 1");
            $stmt->bind_param('ii',$fullPlanId,$server_id);$stmt->execute();$valid=$stmt->get_result()->fetch_assoc();$stmt->close();
            if(!$valid)return (object)['success'=>false,'msg'=>'renew plan does not belong to this PasarGuard server'];
        }

        $fields=['remark'=>$remark,'order_id'=>$orderId,'full_reset'=>1,'days'=>$days,'volume'=>$volume,'status'=>'active'];
        $res=editMarzbanConfig($server_id,$fields);
        if(!is_object($res)||empty($res->success))return $res ?: (object)['success'=>false,'msg'=>'bad response'];

        // Full renewal always starts fresh from the approval/payment time.
        $newExpire=$days>0 ? time()+($days*86400) : 0;
        if($fullPlanId>0){
            $stmt=$connection->prepare("UPDATE `orders_list` SET `expire_date`=?,`fileid`=?,`notif`=0,`expired_warned_at`=0,`delete_after`=0 WHERE `id`=?");
            $stmt->bind_param('iii',$newExpire,$fullPlanId,$orderId);
        }else{
            $stmt=$connection->prepare("UPDATE `orders_list` SET `expire_date`=?,`notif`=0,`expired_warned_at`=0,`delete_after`=0 WHERE `id`=?");
            $stmt->bind_param('ii',$newExpire,$orderId);
        }
        $stmt->execute();$stmt->close();
        return (object)['success'=>true,'order'=>$order,'full_reset'=>true];
    }

    // Volume/day-only renewal behavior is unchanged: it adds to current service.
    $fields=['remark'=>$remark,'order_id'=>$orderId];
    if($days>0)$fields['days']=$days;
    if($volume>0)$fields['volume']=$volume;
    $res=editMarzbanConfig($server_id,$fields);
    if(!is_object($res)||empty($res->success))return $res ?: (object)['success'=>false,'msg'=>'bad response'];
    $newExpire=max((int)$order['expire_date'],time())+($days*86400);
    $stmt=$connection->prepare("UPDATE `orders_list` SET `expire_date`=?,`notif`=0,`expired_warned_at`=0,`delete_after`=0 WHERE `id`=?");
    $stmt->bind_param('ii',$newExpire,$orderId);$stmt->execute();$stmt->close();
    return (object)['success'=>true,'order'=>$order,'full_reset'=>false];
}

// Both webhook approvals and settings/rewardReport.php use this report.
function pgRenewBuildAdminReport($pay, $orderId, $days, $volume, $renewedById){
    global $connection;
    $orderId = (int)$orderId;
    $renewedById = (int)$renewedById;
    $days = (int)$days;
    $volume = (float)$volume;
    $price = isset($pay['price']) ? (int)$pay['price'] : 0;
    $payType = $pay['type'] ?? '';
    $serviceName = 'نامشخص';
    $serviceOwner = $renewedById;
    if($orderId > 0){
        $stmt=$connection->prepare("SELECT `remark`,`userid` FROM `orders_list` WHERE `id`=? LIMIT 1");
        $stmt->bind_param('i',$orderId);
        $stmt->execute();
        $ord=$stmt->get_result()->fetch_assoc();
        $stmt->close();
        if($ord){
            $serviceName = $ord['remark'] ?: $serviceName;
            $serviceOwner = (int)($ord['userid'] ?? $serviceOwner);
        }
    }
    $renewTitle = 'تمدید';
    if(preg_match('/^PG_RENEW_FULL_(\d+)_(\d+)$/',$payType,$mm)){
        $pid=(int)$mm[2];
        $stmt=$connection->prepare("SELECT `title` FROM `server_plans` WHERE `id`=? LIMIT 1");
        $stmt->bind_param('i',$pid);
        $stmt->execute();
        $pl=$stmt->get_result()->fetch_assoc();
        $stmt->close();
        $renewTitle = 'تمدید کلی' . (!empty($pl['title']) ? ' - '.$pl['title'] : '');
    } elseif(preg_match('/^PG_RENEW_VOLUME_(\d+)_(\d+)$/',$payType,$mm)){
        $pid=(int)$mm[2];
        $stmt=$connection->prepare("SELECT `title` FROM `pg_renew_plans` WHERE `id`=? LIMIT 1");
        $stmt->bind_param('i',$pid);
        $stmt->execute();
        $pl=$stmt->get_result()->fetch_assoc();
        $stmt->close();
        $renewTitle = 'تمدید حجم' . (!empty($pl['title']) ? ' - '.$pl['title'] : '');
    } elseif(preg_match('/^PG_RENEW_DAY_(\d+)_(\d+)$/',$payType,$mm)){
        $pid=(int)$mm[2];
        $stmt=$connection->prepare("SELECT `title` FROM `pg_renew_plans` WHERE `id`=? LIMIT 1");
        $stmt->bind_param('i',$pid);
        $stmt->execute();
        $pl=$stmt->get_result()->fetch_assoc();
        $stmt->close();
        $renewTitle = 'تمدید تاریخ' . (!empty($pl['title']) ? ' - '.$pl['title'] : '');
    }
    $safeService = htmlspecialchars((string)$serviceName, ENT_QUOTES, 'UTF-8');
    $safeTitle = htmlspecialchars((string)$renewTitle, ENT_QUOTES, 'UTF-8');
    $volText = rtrim(rtrim(number_format($volume, 2, '.', ''), '0'), '.');
    if($volText === '') $volText = '0';
    return "🔁 <b>گزارش تمدید سرویس</b>\n\n".
           "👤 آیدی عددی کاربر: <code>{$serviceOwner}</code>\n".
           "🧾 نوع تمدید: <b>{$safeTitle}</b>\n".
           "🔮 نام سرویس: <code>{$safeService}</code>\n".
           "➕ حجم افزوده: <b>{$volText} گیگ</b>\n".
           "➕ روز افزوده: <b>{$days} روز</b>\n".
           "💰 مبلغ: <b>".number_format($price)." تومان</b>\n".
           "🕒 زمان: <code>".date('Y-m-d H:i:s')."</code>\n".
           (function_exists('deltaTrackingLine') && !empty($pay['hash_id']) ? deltaTrackingLine($pay['hash_id']) : '');
}


// ---------- NPV Tunnel recipient-key delivery ----------
function npvPlanIsLockedPasarguard($plan){
    if(!is_array($plan)) return false;
    $type = strtolower(trim((string)($plan['type'] ?? '')));
    $protocol = strtolower(trim((string)($plan['protocol'] ?? '')));
    $title = trim((string)($plan['title'] ?? ''));
    if($type === 'pasarguard' && $protocol === 'npv_lock') return true;
    if($type === 'pasarguard' && (float)($plan['volume'] ?? 0) <= 0 && (mb_strpos($title, 'نامحدود') !== false || stripos($title, 'unlimited') !== false)) return true;
    return false;
}
function npvBuildPayDescription($remark, $publicKey){
    return "__NPV_PUBLIC_KEY__=" . trim((string)$publicKey) . "\n__NPV_REMARK__=" . trim((string)$remark);
}
function npvExtractPublicKeyFromPayDescription($description){
    if(preg_match('/__NPV_PUBLIC_KEY__=([^\r\n]+)/u', (string)$description, $m)) return trim($m[1]);
    return '';
}
function npvExtractDeviceIdFromPayDescription($description){
    // Read-only compatibility for historical orders; never feed this ID into
    // the new recipient-key generator.
    $description = (string)$description;
    if(preg_match('/__NPV_DEVICE_ID__=([^\r\n]+)/u', $description, $m)) return trim($m[1]);
    return '';
}
function npvExtractRemarkFromPayDescription($description){
    $description = (string)$description;
    if(preg_match('/__NPV_REMARK__=([^\r\n]*)/u', $description, $m)) return trim($m[1]);
    if(strpos($description, '__NPV_DEVICE_ID__=') !== false || strpos($description, '__NPV_PUBLIC_KEY__=') !== false) return '';
    return trim($description);
}
function npvSafeFilename($name){
    $name = trim((string)$name);
    $name = preg_replace('/[\\\\\/:*?"<>|\r\n\t]+/u', '-', $name);
    $name = preg_replace('/\s+/u', ' ', $name);
    $name = trim($name, " .-_");
    if($name === '') $name = 'napsternet';
    if(function_exists('mb_substr')) $name = mb_substr($name, 0, 80, 'UTF-8');
    else $name = substr($name, 0, 80);
    return $name;
}
function npvEnsureOutputDir(){
    $dir = __DIR__ . '/settings/npvs_tmp';
    if(!is_dir($dir)) @mkdir($dir, 0755, true);
    return $dir;
}
function npvEnsurePublicKeyDir(){
    // Only the public key is retained for regenerating a file; never store a private key.
    $dir = __DIR__ . '/settings/npv_public_keys';
    if(!is_dir($dir)) @mkdir($dir, 0755, true);
    return $dir;
}
function npvPublicKeyMapPath($remark){
    return npvEnsurePublicKeyDir() . '/' . sha1((string)$remark) . '.txt';
}
function npvSavePublicKeyForRemark($remark, $publicKey){
    $publicKey = trim((string)$publicKey);
    if(!npvIsValidPublicKey($publicKey)) return false;
    return @file_put_contents(npvPublicKeyMapPath($remark), $publicKey, LOCK_EX) !== false;
}
function npvGetSavedPublicKeyForRemark($remark){
    $path = npvPublicKeyMapPath($remark);
    if(!file_exists($path)) return '';
    return trim((string)@file_get_contents($path));
}
function npvCleanupTempFiles($maxAgeSeconds = 3600){
    $dir = npvEnsureOutputDir();
    foreach((array)glob($dir . '/*.npvs') as $f){
        if(is_file($f) && (time() - @filemtime($f)) > $maxAgeSeconds) @unlink($f);
    }
}
function npvDeleteTempLockedFile($filePath){
    $filePath = (string)$filePath;
    if($filePath === '' || !file_exists($filePath)) return;
    $tmpDir = realpath(npvEnsureOutputDir());
    $real = realpath($filePath);
    if($tmpDir && $real && strpos($real, $tmpDir . DIRECTORY_SEPARATOR) === 0) @unlink($real);
}
function npvGetGeneratorCommand(){
    // Administrators may use a dedicated Python environment, while the bundled
    // NPVS v6 generator is the default. Never use the obsolete NPVTSUB1 binary.
    $cmdFile = __DIR__ . '/settings/npvs_generator_cmd.txt';
    if(file_exists($cmdFile)){
        foreach(preg_split('/\r\n|\r|\n/', (string)file_get_contents($cmdFile)) as $line){
            $cmd = trim($line);
            if($cmd === '' || strpos($cmd, '#') === 0) continue;
            foreach(['{sub}', '{public_key}', '{out}', '{name}'] as $placeholder){
                if(strpos($cmd, $placeholder) === false) return '';
            }
            return $cmd;
        }
    }
    $python = is_executable('/opt/vpsbot/venv/bin/python') ? '/opt/vpsbot/venv/bin/python' : 'python3';
    return escapeshellarg($python) . ' {root}/tools/npvs_public_key.py --sub {sub} --public-key {public_key} --out {out} --name {name}';
}
function npvFindExistingLockedFile($remark){
    // در روش ۱ فایل آماده روی سرور نگهداری نمی‌شود.
    return false;
}
function npvBuildDeliveryCaption($safeRemark, $expireText = ''){
    $expireText = htmlspecialchars((string)$expireText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return "✅ سفارش نامحدود شما آماده شد.

" .
        "📱 فایل مخصوص Public Key برنامه NPV Tunnel شما ساخته شده است.

" .
        "1️⃣حتما حتما وی پی ان خود را خاموش کنید 

" .
        "3️⃣اخرین نسخه برنامه روی گوشی نصب باشه

" .
        "2️⃣ فایل را دانلود و از بخش افزودن فایل در برنامه NPV Tunnel وارد کنید.

" .
        "⚠️توجه کنید با دانلود فایل از اینجا و کلیک روی فایل و انتخاب برنامه فایل به برنامه اضافه نمیشه باید حتما فایل رو سیو کنید و از طریق افزودن فایل طبق اموزش شماره 2 بالا پیش برید⚠️

" .
        "نام اشتراک:
<code>{$safeRemark}</code>

" .
        "تاریخ پایان اشتراک:
<code>{$expireText}</code>";
}
function npvVerifyV6Signature($fileContents, $header){
    if(!function_exists('openssl_verify') || strlen($fileContents) < 64 || strlen($header) < 50) return false;
    $point = substr($header, 17, 33);
    if(strlen($point) !== 33 || (ord($point[0]) !== 2 && ord($point[0]) !== 3)) return false;
    // SubjectPublicKeyInfo for a compressed P-256 point.
    $spki = hex2bin('3039301306072a8648ce3d020106082a8648ce3d030107032200') . $point;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    $signature = substr($fileContents, -64);
    $parts = [];
    foreach([substr($signature, 0, 32), substr($signature, 32, 32)] as $part){
        $part = ltrim($part, "\x00");
        if($part === '') $part = "\x00";
        if(ord($part[0]) >= 128) $part = "\x00" . $part;
        $parts[] = "\x02" . chr(strlen($part)) . $part;
    }
    $sequence = implode('', $parts);
    $der = "\x30" . chr(strlen($sequence)) . $sequence;
    return openssl_verify(substr($fileContents, 0, -64), $der, $pem, OPENSSL_ALGO_SHA256) === 1;
}
function npvCreateLockedSubFile($subLink, $publicKey, $remark, &$error = ''){
    $subLink = trim((string)$subLink);
    $publicKey = trim((string)$publicKey);
    $remark = trim((string)$remark);
    if($subLink === ''){ $error = 'subscription link is empty'; return false; }
    if(!npvIsValidPublicKey($publicKey)){ $error = 'recipient public key is missing or invalid'; return false; }

    $outDir = npvEnsureOutputDir();
    npvCleanupTempFiles();
    $fileName = npvSafeFilename($remark) . '-' . time() . '-' . bin2hex(random_bytes(4)) . '.npvs';
    $outPath = $outDir . '/' . $fileName;

    $cmdTemplate = npvGetGeneratorCommand();
    if($cmdTemplate === ''){
        $error = 'NPVS public-key generator is not configured';
        return false;
    }

    $replacements = [
        '{root}' => escapeshellarg(__DIR__),
        '{sub}' => escapeshellarg($subLink),
        '{public_key}' => escapeshellarg($publicKey),
        '{out}' => escapeshellarg($outPath),
        '{name}' => escapeshellarg($remark),
    ];
    $cmd = strtr($cmdTemplate, $replacements);
    $output = [];
    $code = 0;
    @exec($cmd . ' 2>&1', $output, $code);
    if($code !== 0 || !file_exists($outPath) || filesize($outPath) < 89){
        if(file_exists($outPath)) @unlink($outPath);
        $error = 'generator failed: ' . implode("\n", array_slice($output, -8));
        return false;
    }
    $head = @file_get_contents($outPath, false, null, 0, 16);
    if(substr((string)$head, 0, 5) !== "NPVS\x06" || strlen((string)$head) < 9){
        @unlink($outPath);
        $error = 'generated file is not a current NPVS v6 container';
        return false;
    }
    // Compact NPVS v6: method 0 selects recipient wraps. Each wrap has a
    // SHA-256 fingerprint of the recipient's compressed public key.
    $headerLen = unpack('N', substr($head, 5, 4))[1];
    $header = $headerLen >= 198 && $headerLen < 65536 ? @file_get_contents($outPath, false, null, 9, $headerLen) : false;
    $recipientCount = is_string($header) && strlen($header) >= 53 ? unpack('n', substr($header, 51, 2))[1] : 0;
    // v6 stores N recipient records (32-byte fingerprint + 93-byte wrap)
    // followed by one global 16-byte recipient-binding salt.
    $recordsEnd = 53 + (125 * $recipientCount) + 16;
    $fingerprint = hash('sha256', npvDecodePublicKey($publicKey), true);
    $recipientFound = false;
    if(is_string($header) && $recipientCount > 0 && $recipientCount <= 1024){
        for($i = 0; $i < $recipientCount; $i++){
            if(hash_equals($fingerprint, substr($header, 53 + 141 * $i, 32))) $recipientFound = true;
        }
    }
    $metadataLen = is_string($header) && $recordsEnd + 4 <= strlen($header) ? unpack('N', substr($header, $recordsEnd, 4))[1] : 0;
    if($header === false || strlen($header) !== $headerLen || ord($header[0]) !== 1 || ord($header[50]) !== 0 || !$recipientFound || $metadataLen < 16 || $recordsEnd + 4 + $metadataLen !== $headerLen){
        @unlink($outPath);
        $error = 'generated NPVS file has no recipient public-key lock';
        return false;
    }
    $bodyOffset = 9 + $headerLen;
    $bodyPrefix = @file_get_contents($outPath, false, null, $bodyOffset, 16);
    $bodyLen = is_string($bodyPrefix) && strlen($bodyPrefix) === 16 ? unpack('N', substr($bodyPrefix, 12, 4))[1] : 0;
    if($bodyLen < 32 || filesize($outPath) !== $bodyOffset + 16 + $bodyLen + 64){
        @unlink($outPath);
        $error = 'generated NPVS file has an invalid body or signature length';
        return false;
    }
    $contents = @file_get_contents($outPath);
    if($contents === false || !npvVerifyV6Signature($contents, $header)){
        @unlink($outPath);
        $error = 'generated NPVS file has an invalid creator signature';
        return false;
    }
    return $outPath;
}

function npvSendLockedSubDocument($chatId, $filePath, $caption = ''){
    $filePath = (string)$filePath;
    if(!file_exists($filePath)) return false;
    $base = basename($filePath);
    if(!preg_match('/\.npvs$/i', $base)) $base .= '.npvs';
    $doc = new CURLFile(realpath($filePath), 'application/octet-stream', $base);
    return bot('sendDocument', [
        'chat_id' => $chatId,
        'document' => $doc,
        'caption' => $caption,
        'parse_mode' => 'HTML'
    ]);
}

function npvSendManualLockRequestOrNormal($chatId, $protocol, $remark, $volume, $days, $botState, $serverType, $configLinks, $botUrl, $uniqid, $subLink, $backCallback, $planInfo, $payDescription, $serverInfo = []){
    if(!npvPlanIsLockedPasarguard($planInfo)){
        return xuiSendOrderDeliveryPhoto($chatId, $protocol, $remark, $volume, $days, $botState, $serverType, $configLinks, $botUrl, $uniqid, $subLink, $backCallback);
    }

    $publicKey = npvExtractPublicKeyFromPayDescription($payDescription);
    $safeRemark = htmlspecialchars((string)$remark, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safePublicKey = htmlspecialchars((string)$publicKey, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeSub = htmlspecialchars((string)$subLink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeUser = htmlspecialchars((string)$chatId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $serverTitle = is_array($serverInfo) ? ($serverInfo['title'] ?? $serverInfo['remark'] ?? '') : '';
    $safeServer = htmlspecialchars((string)$serverTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $genError = '';
    $lockedFile = npvCreateLockedSubFile($subLink, $publicKey, $remark, $genError);
    if($lockedFile !== false){
        $expireText = '';
        if(is_numeric($days) && (int)$days > 0){
            $expireText = jdate('Y-m-d H:i', time() + ((int)$days * 86400));
        }
        $caption = function_exists('npvBuildDeliveryCaption') ? npvBuildDeliveryCaption($safeRemark, $expireText) : ("✅ سفارش نامحدود شما آماده شد.\n\nنام اشتراک: <code>{$safeRemark}</code>");
        $sent = function_exists('npvSendLockedSubDocument') ? npvSendLockedSubDocument($chatId, $lockedFile, $caption) : sendDocument($lockedFile, $caption, null, 'HTML', $chatId);
        if(function_exists('npvDeleteTempLockedFile')) npvDeleteTempLockedFile($lockedFile);
        if($sent && (!is_object($sent) || !isset($sent->ok) || $sent->ok)){
            if(function_exists('npvSavePublicKeyForRemark')) npvSavePublicKeyForRemark($remark, $publicKey);
            sendToAdmins("✅ فایل NPVS مخصوص Public Key ساخته و ارسال شد.\n\n👤 کاربر: <code>{$safeUser}</code>\n🔮 نام سرویس: {$safeRemark}\n🔑 Public Key:\n<code>{$safePublicKey}</code>", null, 'HTML');
            return true;
        }
        $genError = 'Telegram failed to deliver the generated NPVS file';
    }

    if($publicKey !== '' && function_exists('npvSavePublicKeyForRemark')) npvSavePublicKeyForRemark($remark, $publicKey);
    $missingKeyText = $publicKey === '' ? "\n\nبرای سفارش قدیمی خود به «سرویس‌های من» بروید، روی «دریافت فایل» بزنید و Public Key جدید را ارسال کنید." : "\n\nPublic Key ثبت‌شده:\n<code>{$safePublicKey}</code>";
    sendMessage("✅ سفارش نامحدود شما ثبت شد.\n\nفایل مخصوص NPV Tunnel در حال آماده‌سازی است." . $missingKeyText, null, 'HTML', $chatId);
    $adminText = "🔐 درخواست ساخت فایل NPVS مخصوص Public Key\n\n" .
        "👤 کاربر: <code>{$safeUser}</code>\n" .
        "🖥 پنل: {$safeServer}\n" .
        "🔮 نام سرویس: {$safeRemark}\n" .
        "🔑 Public Key:\n<code>{$safePublicKey}</code>\n\n" .
        "🌐 Subscription:\n<code>{$safeSub}</code>\n\n" .
        "⚠️ ساخت خودکار انجام نشد:\n<code>" . htmlspecialchars((string)$genError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</code>\n\n" .
        "برای تحویل خودکار فایل سازگار با نسخهٔ جدید، دستور سازندهٔ NPVS را در settings/npvs_generator_cmd.txt ثبت کنید.";
    sendToAdmins($adminText, null, 'HTML');
    return true;
}


// Extended payment/order features
require_once __DIR__ . '/delta_order_features.php';
