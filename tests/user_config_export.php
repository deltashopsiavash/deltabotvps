<?php
// Isolated fixture; do not bootstrap the bot or connect to its production database.
$source=file_get_contents(__DIR__.'/../config.php');
$start=strpos($source,'function deltaUserConfigExportLinks(');
$end=strpos($source,'function deltaSendUserConfigExport(',$start);
if($start===false||$end===false)throw new RuntimeException('Missing export functions');
eval(substr($source,$start,$end-$start));
function exportCheck($actual,$expected){if($actual!==$expected)throw new RuntimeException('Export fixture mismatch');}
exportCheck(deltaUserConfigExportLinks(['link'=>'["vless://example","vmess://abc","vless://example"]','token'=>'https://example.invalid/sub/a']),['https://example.invalid/sub/a','vless://example','vmess://abc']);
exportCheck(deltaUserConfigExportLinks(['link'=>"trojan://abc\nss://xyz",'token'=>'opaque-secret']),['trojan://abc','ss://xyz']);
exportCheck(deltaUserConfigExportLinks(['link'=>'["uuid","javascript:bad","https://example.invalid/sub"]']),['https://example.invalid/sub']);
exportCheck(deltaUserConfigExportLinks(['link'=>'null','token'=>'opaque']),[]);
exportCheck(deltaUserConfigExportBlock(['id'=>3,'remark'=>"نام\nسرویس",'link'=>'[]']),"نام کانفیگ: نام سرویس\nلینک ثبت‌شده یافت نشد.\n\n");
$bot=file_get_contents(__DIR__.'/../bot.php');
if(strpos($bot,'uConfigsFile')===false||strpos($source,'WHERE userid=? ORDER BY id DESC')===false)throw new RuntimeException('Missing export integration');
echo "DELTA_USER_CONFIG_EXPORT_OK\n";
