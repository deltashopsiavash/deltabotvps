#!/usr/bin/env bash
# Apply only the reviewed menu patch, retaining local unrelated edits.
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]] || { echo "Run as root"; exit 1; }
rev="${1:?Supply the reviewed commit SHA}"
[[ "$rev" =~ ^[a-f0-9]{40}$ ]]
cd /var/www/html/deltabotvps
root="$PWD"
command -v gh >/dev/null
command -v php >/dev/null
command -v git >/dev/null
git -c safe.directory="$root" fetch --no-tags https://github.com/deltashopsiavash/deltabotvps.git refs/heads/main
git -c safe.directory="$root" merge-base --is-ancestor "$rev" FETCH_HEAD
passed=$(gh run list -R deltashopsiavash/deltabotvps --commit "$rev" --limit 40 --json workflowName,status,conclusion --jq 'any(.[]; .workflowName=="PHP Lint" and .status=="completed" and .conclusion=="success")')
[[ "$passed" == true ]] || { echo "DELTA_MENU_CI_NOT_PASSED"; exit 1; }
files=(delta_main_menu.php settings/values.php config.php delta_order_features.php delta_app_admin.php bot.php)
backup=$(mktemp -d /root/delta-menu-backup.XXXXXXXX)
stage=$(mktemp -d /var/www/.delta-menu-stage.XXXXXXXX)
installed=()
complete=0
cleanup(){
    rc=$?
    if [[ "$complete" != 1 ]]; then
        for f in "${installed[@]}"; do
            if [[ -f "$backup/$f" ]]; then
                cp -a "$backup/$f" "$stage/restore" && mv -f "$stage/restore" "$root/$f" || echo "RESTORE REQUIRED: $backup/$f" >&2
            else
                rm -f -- "$root/$f"
            fi
        done
        echo "DELTA_MENU_UPDATE_FAILED; backup: $backup" >&2
    fi
    rm -rf -- "$stage"
    return "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
for f in "${files[@]}"; do
    [[ ! -L "$f" && ( ! -e "$f" || -f "$f" ) ]] || exit 1
    mkdir -p "$backup/$(dirname "$f")" "$stage/$(dirname "$f")"
    if [[ -f "$f" ]]; then cp -a "$f" "$backup/$f"; cp -a "$f" "$stage/$f"; elif [[ "$f" != delta_main_menu.php ]]; then echo "Missing $f"; exit 1; fi
done
git -c safe.directory="$root" diff --binary "$rev^" "$rev" -- "${files[@]}" > "$stage/menu.patch"
[[ -s "$stage/menu.patch" ]]
(cd "$stage"; if git apply --reverse --check menu.patch 2>/dev/null; then echo "DELTA_MENU_ALREADY_APPLIED"; else git apply --check menu.patch; git apply menu.patch; fi)
for f in "${files[@]}"; do
    php -l "$stage/$f"
    if [[ -f "$backup/$f" ]]; then chown --reference="$backup/$f" "$stage/$f"; chmod --reference="$backup/$f" "$stage/$f"; else chown --reference="$root/config.php" "$stage/$f"; chmod --reference="$root/config.php" "$stage/$f"; fi
done
for f in "${files[@]}"; do
    installed+=("$f")
    mv -f "$stage/$f" "$root/$f"
done
complete=1
echo "DELTA_MENU_UPDATE_OK"
echo "Source: $rev"
echo "Backup: $backup"
