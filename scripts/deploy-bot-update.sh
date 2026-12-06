#!/usr/bin/env bash
# Universal mother/child bot source update. No legacy install/update.php, no rm of live tree.
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]] || { echo 'Run as root'; exit 1; }
src=$(cd "$(dirname "$0")/.." && pwd)
live=/var/www/html/deltabotvps
[[ -d "$live" && ! -L "$live" && -f "$live/baseInfo.php" && ! -L "$live/baseInfo.php" ]] || { echo 'DELTA_LIVE_CONFIG_MISSING'; exit 1; }
for cmd in git php python3 curl flock systemctl apache2ctl; do command -v "$cmd" >/dev/null || { echo "MISSING_COMMAND=$cmd"; exit 1; }; done
exec 8>/root/.delta-bot-update.lock
flock -n 8 || { echo 'DELTA_UPDATE_ALREADY_RUNNING'; exit 1; }
rev=$(git -C "$src" rev-parse HEAD)
[[ "$rev" =~ ^[0-9a-f]{40}$ ]]
# Check exact main commit, not a branch's older passing run.
if command -v gh >/dev/null && gh auth status -h github.com >/dev/null 2>&1; then
    passed=$(gh run list -R deltashopsiavash/deltabotvps --workflow php-lint.yml --branch main --commit "$rev" --limit 30 --json status,conclusion --jq 'any(.[]; .status=="completed" and .conclusion=="success")')
else
    passed=$(curl -fsSL --retry 2 "https://api.github.com/repos/deltashopsiavash/deltabotvps/actions/workflows/php-lint.yml/runs?branch=main&head_sha=$rev&per_page=30" | python3 -c 'import json,sys; print(str(any(r.get("status")=="completed" and r.get("conclusion")=="success" and r.get("head_sha")==sys.argv[1] for r in json.load(sys.stdin)["workflow_runs"])).lower())' "$rev")
fi
[[ "$passed" == true ]] || { echo 'DELTA_UPDATE_CI_NOT_PASSED; no production files changed'; exit 1; }
systemctl is-active --quiet apache2 || { echo 'DELTA_APACHE_NOT_ACTIVE; no changes'; exit 1; }
apache2ctl configtest
backup=$(mktemp -d /root/delta-universal-backup.XXXXXXXX)
echo "Backup: $backup"
python3 "$src/scripts/update-bot-runtime.py" preflight "$src" "$live" "$backup"
# All runtime changes below happen with web and cron entrypoints stopped.
apache_stopped=0
cron_stopped=0
applied=0
success=0
first_quota=0
quota_started=0
[[ -f "$live/delta_user_quota.php" ]] || first_quota=1
cleanup(){
    rc=$?
    trap - EXIT
    if [[ "$success" != 1 && ( "$applied" == 1 || "$quota_started" == 1 ) ]]; then
        if [[ "$apache_stopped" == 0 ]]; then systemctl stop apache2 && apache_stopped=1 || { echo "DELTA_STOP_FAILED: $backup" >&2; exit 1; }; fi
        if [[ "$first_quota" == 1 && "$quota_started" == 1 ]]; then
            # The exclusive worker guard is still held; only opening events may exist.
            php "$src/scripts/update-bot-schema.php" "$live/baseInfo.php" --quota-rollback-opening || {
                echo "DELTA_QUOTA_ROLLBACK_NEEDS_ATTENTION: services stopped; backup: $backup" >&2; exit 1;
            }
        fi
        if [[ "$applied" == 1 ]]; then
            python3 "$src/scripts/update-bot-runtime.py" rollback "$src" "$live" "$backup" || { echo "DELTA_CODE_ROLLBACK_NEEDS_ATTENTION: $backup" >&2; exit 1; }
        fi
    fi
    if [[ "$cron_stopped" == 1 ]]; then systemctl start cron || rc=1; fi
    if [[ "$apache_stopped" == 1 ]]; then systemctl start apache2 || rc=1; fi
    if [[ "$rc" != 0 ]]; then echo "DELTA_UPDATE_FAILED; backup: $backup" >&2; fi
    exit "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
systemctl stop apache2
apache_stopped=1
if systemctl is-active --quiet cron; then systemctl stop cron; cron_stopped=1; fi
# Use the same lock as reseller migration, protecting current guarded requests.
guard_dir=/var/lib/delta-reseller-transfer
[[ ! -L "$guard_dir" && ( ! -e "$guard_dir" || -d "$guard_dir" ) ]]
install -d -o root -g root -m 0755 "$guard_dir"
guard="$guard_dir/operation.lock"
[[ ! -L "$guard" && ( ! -e "$guard" || -f "$guard" ) ]]
if [[ ! -e "$guard" ]]; then install -o root -g root -m 0644 /dev/null "$guard"; fi
[[ $(stat -c '%u' "$guard") == 0 ]]
# Let existing CLI jobs drain before taking the exclusive guard: a scheduled
# worker may need the shared lock to finish. Never kill payment/renewal workers.
exec 9<"$guard"
for attempt in 1 2 3; do
    python3 "$src/scripts/update-bot-runtime.py" wait-workers "$src" "$live" "$backup"
    flock -w 30 -x 9 || { echo 'DELTA_BOT_BUSY'; exit 1; }
    # Close the race between the drain and acquiring the guard. If a worker
    # appeared, release the lock so it can finish instead of deadlocking.
    if python3 "$src/scripts/update-bot-runtime.py" check-workers "$src" "$live" "$backup"; then
        break
    fi
    flock -u 9
    [[ "$attempt" != 3 ]] || { echo 'DELTA_BOT_WORKER_BUSY; no files installed'; exit 1; }
done
python3 "$src/scripts/update-bot-runtime.py" backup "$src" "$live" "$backup"
php "$src/scripts/update-bot-schema.php" "$live/baseInfo.php" --check
# Apply only additive schema/engine changes; backup has been verified first.
quota_started=1
php "$src/scripts/update-bot-schema.php" "$live/baseInfo.php" --apply
applied=1
python3 "$src/scripts/update-bot-runtime.py" install "$src" "$live" "$backup"
# Independent recovery helper, private SMS bridge and VPSBot are not reinstalled.
# Keep their keys and runtime files intact; their own release paths remain separate.
apache2ctl configtest
systemctl start apache2
apache_stopped=0
if [[ "$cron_stopped" == 1 ]]; then systemctl start cron; cron_stopped=0; fi
success=1
flock -u 9
echo "DELTA_BOT_UPDATE_OK"
echo "Source: $rev"
echo "Backup: $backup"
echo "Reseller migration preparation: complete. No customer subscription was moved."
echo "Core update complete; installed SMS Bridge refresh is handled separately by the menu."
