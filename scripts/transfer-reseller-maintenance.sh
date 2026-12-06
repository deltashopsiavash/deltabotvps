#!/usr/bin/env bash
# Root-only maintenance transfer with the same worker guard and transaction
# as the web UI. No panel write requests or service deletion.
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]] || { echo "Run as root"; exit 1; }
[[ ( $# == 6 || $# == 7 ) && "$1" =~ ^[1-9][0-9]*$ && "$2" =~ ^[1-9][0-9]*$ && "$3" =~ ^[1-9][0-9]*$ && "$4" =~ ^[1-9][0-9]*:[1-9][0-9]*$ && "$5" =~ ^[1-9][0-9]*$ && ( ( $# == 6 && "$6" == --apply ) || ( $# == 7 && "$6" == --apply-with-panel-owner-change && "$7" =~ ^[A-Za-z0-9_.-]{1,64}$ ) ) ]] || {
    echo 'Usage: bash scripts/transfer-reseller-maintenance.sh RESELLER OWNER EXPECTED_COUNT SOURCE_PANEL:TARGET_PANEL EXPECTED_MAIN_ADMIN --apply';
    echo 'Or explicitly authorize scoped panel owner change: same first five arguments --apply-with-panel-owner-change DEST_PANEL_ADMIN'; exit 2;
}
cd "$(dirname "$0")/.."
[[ "$PWD" == /var/www/html/deltabotvps && -f baseInfo.php ]]
exec 8>/root/.delta-bot-update.lock
flock -n 8 || { echo DELTA_UPDATE_ALREADY_RUNNING; exit 1; }
guard=/var/lib/delta-reseller-transfer/operation.lock
[[ -f "$guard" && ! -L "$guard" && $(stat -c '%u' "$guard") == 0 ]] || { echo DELTA_GUARD_MISSING; exit 1; }
APACHE=0
CRON=0
WORK=$(mktemp -d /root/delta-transfer.XXXXXXXX)
cleanup(){
    RC=$?
    trap - EXIT
    flock -u 9 2>/dev/null || true
    if [[ "$APACHE" == 1 ]]; then systemctl start apache2 || RC=1; fi
    if [[ "$CRON" == 1 ]]; then systemctl start cron || RC=1; fi
    rmdir "$WORK" || RC=1
    echo "APACHE: $(systemctl is-active apache2)"
    echo "CRON: $(systemctl is-active cron)"
    echo "EXIT_CODE=$RC"
    exit "$RC"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
apache2ctl configtest
if systemctl is-active --quiet cron; then CRON=1; systemctl stop cron; fi
if systemctl is-active --quiet apache2; then APACHE=1; systemctl stop apache2; fi
python3 scripts/update-bot-runtime.py wait-workers "$PWD" "$PWD" "$WORK"
if [[ "$6" == --apply-with-panel-owner-change ]]; then
    php scripts/prepare-pg-reseller-access.php "$1" "$2" "$3" "$4" --apply "$5" "$7" --approve-panel-owner-change
    echo DELTA_PG_HANDOFF_COMPLETE_OR_ALREADY_READY
fi
exec 9<"$guard"
flock -w 30 -x 9 || { echo DELTA_BOT_BUSY; exit 1; }
python3 scripts/update-bot-runtime.py check-workers "$PWD" "$PWD" "$WORK"
# PHP reads the verified arguments from its CLI argv, not from interpolated code.
php -- "$1" "$2" "$3" "$4" "$5" <<'PHP'
<?php
require_once 'baseInfo.php';
require_once 'delta_reseller_transfer.php';
if(!function_exists('npvPlanIsLockedPasarguard')){
    function npvPlanIsLockedPasarguard($p){
        if(!is_array($p)||strtolower(trim((string)($p['type']??'')))!=='pasarguard')return false;
        return strtolower(trim((string)($p['protocol']??'')))==='npv_lock'
            || ((float)($p['volume']??0)<=0&&preg_match('/نامحدود|unlimited/iu',(string)($p['title']??'')));
    }
}
try{
    $rid=(int)$argv[1];$owner=(int)$argv[2];$count=(int)$argv[3];
    [$src,$dst]=array_map('intval',explode(':',$argv[4]));
    $choices=[$src=>$dst];$expectedAdmin=(int)$argv[5];
    $db=new mysqli('localhost',$dbUserName,$dbPassword,$dbName);
    $db->set_charset('utf8mb4');
    $p=deltaMoveBuildPlan($db,$dbName,$rid,false,$choices);
    echo "OWNER=".$p['uid']."\nMAIN_ADMIN=".$p['target_uid']."\nCOUNT=".$p['count']."\nTARGET=".$rid."\n";
    if((int)$p['uid']!==$owner||(int)$p['target_uid']!==$expectedAdmin||(int)$p['count']!==$count||array_map('intval',$p['server_map'])!==$choices)throw new DeltaMoveBlocked('Transfer preview changed; no orders moved');
    echo "DELTA_TRANSFER_STARTED\n";
    $r=deltaMoveExecute($db,$dbName,$rid,$p['hash'],(int)$admin,$choices);
    echo "DELTA_TRANSFER_OK\nMOVED=".$r['count']."\nTARGET=".$r['rid']."\n";
}catch(DeltaMoveBlocked $e){
    echo "TRANSFER_BLOCKED: ".$e->getMessage()."\n";exit(1);
}catch(Throwable $e){
    echo "TRANSFER_ERROR: ".get_class($e)." line ".$e->getLine()."\n";exit(1);
}
PHP
