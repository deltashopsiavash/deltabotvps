#!/usr/bin/env bash
# Install only the local trial worker; no token prompt, polling or setWebhook.
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]] || { echo 'Run as root'; exit 1; }
mode=${1:-install}
live=/var/www/html/deltabotvps
service=delta-raman-trial.service
prepare(){
    if ! /usr/bin/python3 -c 'import requests, cryptography.fernet, qrcode, PIL' >/dev/null 2>&1; then
        apt-get update
        DEBIAN_FRONTEND=noninteractive apt-get install -y python3 python3-requests python3-cryptography python3-qrcode python3-pil
    fi
    /usr/bin/python3 -c 'import requests, cryptography.fernet, qrcode, PIL'
}
activate(){
    [[ -f "$live/baseInfo.php" && ! -L "$live/baseInfo.php" && -f "$live/raman_trial/bridge.py" ]]
    for p in /var/lib/delta-raman-trial /run/delta-raman-trial; do
        [[ ! -L "$p" && ( ! -e "$p" || -d "$p" ) ]]
    done
    install -d -o www-data -g www-data -m 0700 /var/lib/delta-raman-trial
    # The worker is unprivileged and inherits the existing mother identity.
    # No configuration or program from the standalone Raman installation is overwritten.
    tmp=$(mktemp)
    cat > "$tmp" <<'UNIT'
[Unit]
Description=Delta mother bot Pasarguard trial worker
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=/var/www/html/deltabotvps/raman_trial
Environment=RAMAN_DATA=/var/lib/delta-raman-trial
Environment=PYTHONDONTWRITEBYTECODE=1
ExecStart=/usr/bin/python3 -u /var/www/html/deltabotvps/raman_trial/bridge.py
Restart=on-failure
RestartSec=3
TimeoutStopSec=30
UMask=0077
RuntimeDirectory=delta-raman-trial
RuntimeDirectoryMode=0700
StateDirectory=delta-raman-trial
StateDirectoryMode=0700
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ProtectHome=true

[Install]
WantedBy=multi-user.target
UNIT
    install -o root -g root -m 0644 "$tmp" "/etc/systemd/system/$service"
    rm -f "$tmp"
    systemctl daemon-reload
    systemctl enable "$service"
    systemctl restart "$service"
    for attempt in $(seq 1 30); do
        if systemctl is-active --quiet "$service" &&
           [[ -S /run/delta-raman-trial/bridge.sock ]] &&
           runuser -u www-data -- test -r /var/lib/delta-raman-trial/view.json; then
            echo 'DELTA_RAMAN_TRIAL_READY'
            return
        fi
        sleep 1
    done
    echo 'DELTA_RAMAN_TRIAL_START_FAILED' >&2
    return 1
}
case "$mode" in
    --prepare) prepare;;
    --activate) activate;;
    install) prepare; activate;;
    *) echo 'Usage: install-raman-trial.sh [--prepare|--activate]'; exit 2;;
esac
