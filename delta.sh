#!/bin/bash

# Written By: delta

if [ "$(id -u)" -ne 0 ]; then
    echo -e "\033[33mPlease run as root\033[0m"
    exit
fi

wait

echo -e "\e[32m"
echo "██████╗ ███████╗██╗     ████████╗ █████╗ "
echo "██╔══██╗██╔════╝██║     ╚══██╔══╝██╔══██╗"
echo "██║  ██║█████╗  ██║        ██║   ███████║"
echo "██║  ██║██╔══╝  ██║        ██║   ██╔══██║"
echo "██████╔╝███████╗███████╗   ██║   ██║  ██║"
echo "╚═════╝ ╚══════╝╚══════╝   ╚═╝   ╚═╝  ╚═╝"
echo -e "\033[0m"
echo -e "    \e[31mTelegram Channel: \e[34m@deltach\033[0m | \e[31mTelegram Group: \e[34m@deltadev\033[0m\n"

#sleep
echo -e "\e[32mInstalling Delta script ... \033[0m\n"
sleep 5

sudo apt update && apt upgrade -y
echo -e "\e[92mThe server was successfully updated ...\033[0m\n"


PKG=(
    lamp-server^
    libapache2-mod-php 
    mysql-server 
    apache2 
    php-mbstring 
    php-zip 
    php-gd 
    php-json 
    php-curl 
)

for i in "${PKG[@]}"
do
    dpkg -s $i &> /dev/null
    if [ $? -eq 0 ]; then
        echo "$i is already installed"
    else
        apt install $i -y
        if [ $? -ne 0 ]; then
            echo "Error installing $i"
            exit 1
        fi
    fi
done

echo -e "\n\e[92mPackages Installed Continuing ...\033[0m\n"

randomdbpasstxt69=$(openssl rand -base64 10 | tr -dc 'a-zA-Z0-9' | cut -c1-20)

echo 'phpmyadmin phpmyadmin/dbconfig-install boolean true' | debconf-set-selections
echo 'phpmyadmin phpmyadmin/app-password-confirm password $randomdbpasstxt69' | debconf-set-selections
echo 'phpmyadmin phpmyadmin/mysql/admin-pass password $randomdbpasstxt69' | debconf-set-selections
echo 'phpmyadmin phpmyadmin/mysql/app-pass password $randomdbpasstxt69' | debconf-set-selections
echo 'phpmyadmin phpmyadmin/reconfigure-webserver multiselect apache2' | debconf-set-selections
sudo apt-get install phpmyadmin -y
sudo ln -s /etc/phpmyadmin/apache.conf /etc/apache2/conf-available/phpmyadmin.conf
sudo a2enconf phpmyadmin.conf
sudo systemctl restart apache2

wait

sudo apt-get install -y php-soap
sudo apt-get install libapache2-mod-php

sudo systemctl enable mysql.service
sudo systemctl start mysql.service
sudo systemctl enable apache2
sudo systemctl start apache2

echo -e "\n\e[92m Setting Up UFW...\033[0m\n"

ufw allow 'Apache'

sudo systemctl restart apache2

echo -e "\n\e[92mInstalling ...\033[0m\n"

sleep 1

sudo apt-get install -y git
sudo apt-get install -y wget
sudo apt-get install -y unzip
sudo apt install curl -y
sudo apt-get install -y php-ssh2
sudo apt-get install -y libssh2-1-dev libssh2-1

sudo systemctl restart apache2.service

wait

git clone https://github.com/deltashopsiavash/deltabotvps.git /var/www/html/deltabotvps
sudo chown -R www-data:www-data /var/www/html/deltabotvps/
sudo chmod -R 755 /var/www/html/deltabotvps/
echo -e "\n\033[33mDelta config and script have been installed successfully\033[0m"

wait
    
        
RANDOM_CODE=$(LC_CTYPE=C tr -dc 'a-zA-Z0-9' < /dev/urandom | head -c 40)
mkdir "/var/www/html/${RANDOM_CODE}"
echo "Directory created: ${RANDOM_CODE}"
echo "Folder created successfully!"

 cd /var/www/html/
 wget -O deltapanel.zip https://github.com/deltashopsiavash/deltabotvps/releases/download/10.3.1/deltapanel.zip

 file_to_transfer="/var/www/html/deltapanel.zip"
 destination_dir=$(find /var/www/html -type d -name "*${RANDOM_CODE}*" -print -quit)

 if [ -z "$destination_dir" ]; then
   echo "Error: Could not find directory containing 'wiz' in '/var/www/html'"
   exit 1
 fi

 mv "$file_to_transfer" "$destination_dir/" && yes | unzip "$destination_dir/deltapanel.zip" -d "$destination_dir/" && rm "$destination_dir/deltapanel.zip" && sudo chmod -R 755 "$destination_dir/" && sudo chown -R www-data:www-data "$destination_dir/" 


wait


if [ ! -d "/root/confdelta" ]; then

    sudo mkdir /root/confdelta
    
    sleep 1
    
    touch /root/confdelta/dbrootdelta.txt
    sudo chmod 600 /root/confdelta/dbrootdelta.txt
    sleep 1
    
    randomdbpasstxt=$(openssl rand -base64 10 | tr -dc 'a-zA-Z0-9' | cut -c1-30)

    ASAS="$"

    echo "${ASAS}user = 'root';" >> /root/confdelta/dbrootdelta.txt
    echo "${ASAS}pass = '${randomdbpasstxt}';" >> /root/confdelta/dbrootdelta.txt
    #echo "${ASAS}paths = '${RANDOM_CODE}';" >> /root/confdelta/dbrootdelta.txt
    
    sleep 1

    passs=$(cat /root/confdelta/dbrootdelta.txt | grep '$pass' | cut -d"'" -f2)
    userrr=$(cat /root/confdelta/dbrootdelta.txt | grep '$user' | cut -d"'" -f2)

    sudo mysql -u $userrr -p$passs -e "alter user '$userrr'@'localhost' identified with mysql_native_password by '$passs';FLUSH PRIVILEGES;"

    echo "SELECT 1" | mysql -u$userrr -p$passs 2>/dev/null

    echo "Folder created successfully!"
else
    echo "Folder already exists."
fi

clear

echo " "
echo -e "\e[32m"
echo "██████╗ ███████╗██╗     ████████╗ █████╗ "
echo "██╔══██╗██╔════╝██║     ╚══██╔══╝██╔══██╗"
echo "██║  ██║█████╗  ██║        ██║   ███████║"
echo "██║  ██║██╔══╝  ██║        ██║   ██╔══██║"
echo "██████╔╝███████╗███████╗   ██║   ██║  ██║"
echo "╚═════╝ ╚══════╝╚══════╝   ╚═╝   ╚═╝  ╚═╝"
echo -e "\033[0m"

read -p "Enter the domain: " domainname
if [ "$domainname" = "" ]; then

echo -e "\n\033[91mPlease wait ...\033[0m\n"
sleep 3

echo -e "\e[36mNothing was registered for the domain.\033[0m\n"

echo -e "\n\033[0m Good Luck Baby\n"

else
# variables
DOMAIN_NAME="$domainname"
# WILDCARD_DOMAIN="*.$wildcarddomain"

# update cron
PATHS=$(cat /root/confdelta/dbrootdelta.txt | grep '$path' | cut -d"'" -f2)
(crontab -l ; echo "* * * * * curl https://${DOMAIN_NAME}/deltabotvps/settings/messagedelta.php >/dev/null 2>&1") | sort - | uniq - | crontab -
(crontab -l 2>/dev/null | grep -v 'deltabotvps/settings/rewardReport.php'; echo '* * * * * cd /var/www/html/deltabotvps/settings && /usr/bin/flock -n /tmp/deltabotvps-reward-report.lock /usr/bin/php /var/www/html/deltabotvps/settings/rewardReport.php >/dev/null 2>&1') | crontab -
(crontab -l ; echo "* * * * * curl https://${DOMAIN_NAME}/deltabotvps/settings/specialOffers.php >/dev/null 2>&1") | sort - | uniq - | crontab -
(crontab -l 2>/dev/null | grep -v 'deltabotvps/settings/warnusers.php'; echo '* * * * * cd /var/www/html/deltabotvps/settings && /usr/bin/flock -n /tmp/deltabotvps-warnusers.lock /usr/bin/php /var/www/html/deltabotvps/settings/warnusers.php >/dev/null 2>&1') | crontab -
(crontab -l ; echo "* * * * * curl https://${DOMAIN_NAME}/deltabotvps/settings/gift2all.php >/dev/null 2>&1") | sort - | uniq - | crontab -
(crontab -l ; echo "*/3 * * * * curl https://${DOMAIN_NAME}/deltabotvps/settings/tronChecker.php >/dev/null 2>&1") | sort - | uniq - | crontab -
(crontab -l ; echo "* * * * * curl https://${DOMAIN_NAME}/${PATHS}/backupnutif.php >/dev/null 2>&1") | sort - | uniq - | crontab -

echo -e "\n\e[92m Setting Up Cron...\033[0m\n"

# Allow HTTP and HTTPS traffic
echo -e "\n\033[1;7;31mAllowing HTTP and HTTPS traffic...\033[0m\n"
sudo ufw allow 80
sudo ufw allow 443

# Let's Encrypt
echo -e "\n\033[1;7;32mInstalling Let's Encrypt...\033[0m\n"
sudo apt install letsencrypt -y

# automatic certificate renewal
echo -e "\n\033[1;7;33mEnabling automatic certificate renewal...\033[0m\n"
sudo systemctl enable certbot.timer

# SSL certificate using standalone mode
echo -e "\n\033[1;7;34mObtaining SSL certificate using standalone mode...\033[0m\n"
sudo certbot certonly --standalone --agree-tos --preferred-challenges http -d $DOMAIN_NAME

# Certbot Apache plugin
echo -e "\n\033[1;7;35mInstalling Certbot Apache plugin...\033[0m\n"
sudo apt install python3-certbot-apache -y

# SSL certificate using Apache plugin
echo -e "\n\033[1;7;36mObtaining SSL certificate using Apache plugin...\033[0m\n"
sudo certbot --apache --agree-tos --preferred-challenges http -d $DOMAIN_NAME

# echo -e "\n\033[1;7;33mObtaining SSL certificate using manual DNS mode (wildcard)...\033[0m\n"
# sudo certbot certonly --manual --agree-tos --preferred-challenges dns -d $DOMAIN_NAME -d $WILDCARD_DOMAIN


echo -e "\e[32m======================================"
echo -e "SSL certificate obtained successfully!"
echo -e "======================================\033[0m"


wait

echo " "

ROOT_PASSWORD=$(cat /root/confdelta/dbrootdelta.txt | grep '$pass' | cut -d"'" -f2)
ROOT_USER="root"
echo "SELECT 1" | mysql -u$ROOT_USER -p$ROOT_PASSWORD 2>/dev/null


if [ $? -eq 0 ]; then

wait

    randomdbpass=$(openssl rand -base64 10 | tr -dc 'a-zA-Z0-9' | cut -c1-22)

    randomdbdb=$(openssl rand -base64 10 | tr -dc 'a-zA-Z0-9' | cut -c1-22)

    if [[ $(mysql -u root -p$ROOT_PASSWORD -e "SHOW DATABASES LIKE 'delta'") ]]; then
        clear
        echo -e "\n\e[91mYou have already created the database\033[0m\n"
    else
        dbname=delta
        clear
        echo -e "\n\e[32mPlease enter the database username!\033[0m"
        printf "[+] Default user name is \e[91m${randomdbdb}\e[0m ( let it blank to use this user name ): "
        read dbuser
        if [ "$dbuser" = "" ]; then
        dbuser=$randomdbdb
        fi

        echo -e "\n\e[32mPlease enter the database password!\033[0m"
        printf "[+] Default user name is \e[91m${randomdbpass}\e[0m ( let it blank to use this user name ): "
        read dbpass
        if [ "$dbpass" = "" ]; then
        dbpass=$randomdbpass
        fi

        mysql -u root -p$ROOT_PASSWORD -e "CREATE DATABASE $dbname;" -e "CREATE USER '$dbuser'@'%' IDENTIFIED WITH mysql_native_password BY '$dbpass';GRANT ALL PRIVILEGES ON * . * TO '$dbuser'@'%';FLUSH PRIVILEGES;" -e "CREATE USER '$dbuser'@'localhost' IDENTIFIED WITH mysql_native_password BY '$dbpass';GRANT ALL PRIVILEGES ON * . * TO '$dbuser'@'localhost';FLUSH PRIVILEGES;"
        
        echo -e "\n\e[95mDatabase Created.\033[0m"
        
        wait
        


        printf "\n\e[33m[+] \e[36mBot Token: \033[0m"
        read YOUR_BOT_TOKEN
        printf "\e[33m[+] \e[36mChat id: \033[0m"
        read YOUR_CHAT_ID
        printf "\e[33m[+] \e[36mDomain: \033[0m"
        read YOUR_DOMAIN
        printf "\e[33m[+] \e[36mPayment Domain (example: pay.example.com, blank = skip): \033[0m"
        read YOUR_PAYMENT_DOMAIN
        printf "\e[33m[+] \e[36mHetzner Cloud Token: \033[0m"
        read YOUR_HCLOUD_TOKEN
        echo " "
        if [ "$YOUR_BOT_TOKEN" = "" ] || [ "$YOUR_DOMAIN" = "" ] || [ "$YOUR_CHAT_ID" = "" ] || [ "$YOUR_HCLOUD_TOKEN" = "" ]; then
           exit
        fi

        ASAS="$"
	
        wait

        sleep 1
        
        file_path="/var/www/html/deltabotvps/baseInfo.php"
        
        if [ -f "$file_path" ]; then
          rm "$file_path"
          echo -e "File deleted successfully."
        else
          echo -e "File not found."
        fi
        
        sleep 2
        
        # Create the settings file with private permissions before writing secrets.
        install -o root -g www-data -m 0640 /dev/null "$file_path"
        echo -e "<?php" >> /var/www/html/deltabotvps/baseInfo.php
        echo -e "error_reporting(0);" >> /var/www/html/deltabotvps/baseInfo.php
        echo -e "${ASAS}botToken = '${YOUR_BOT_TOKEN}';" >> /var/www/html/deltabotvps/baseInfo.php
        echo -e "${ASAS}dbUserName = '${dbuser}';" >> /var/www/html/deltabotvps/baseInfo.php
        echo -e "${ASAS}dbPassword = '${dbpass}';" >> /var/www/html/deltabotvps/baseInfo.php
        echo -e "${ASAS}dbName = '${dbname}';" >> /var/www/html/deltabotvps/baseInfo.php
        echo -e "${ASAS}botUrl = 'https://${YOUR_DOMAIN}/deltabotvps/';" >> /var/www/html/deltabotvps/baseInfo.php
        if [ "$YOUR_PAYMENT_DOMAIN" != "" ]; then
          echo -e "${ASAS}paymentDomain = '${YOUR_PAYMENT_DOMAIN}';" >> /var/www/html/deltabotvps/baseInfo.php
        fi
        echo -e "${ASAS}admin = ${YOUR_CHAT_ID};" >> /var/www/html/deltabotvps/baseInfo.php
        echo -e "?>" >> /var/www/html/deltabotvps/baseInfo.php

        # ---------------- VPSBot (Cloud Server) install + bridge ----------------
        echo -e "\n\e[33m[+] \e[36mInstalling VPSBot bridge...\033[0m"

        apt-get update -y
        apt-get install -y python3 python3-venv python3-pip

        rm -rf /opt/vpsbot
        mkdir -p /opt/vpsbot
        cp -r /var/www/html/deltabotvps/vpsbot/* /opt/vpsbot/

        python3 -m venv /opt/vpsbot/venv
        /opt/vpsbot/venv/bin/pip install --upgrade pip
        /opt/vpsbot/venv/bin/pip install -r /opt/vpsbot/requirements.txt

        # Write .env for VPSBot (uses same BOT_TOKEN + admin id)
        install -o root -g root -m 0600 /dev/null /opt/vpsbot/.env
        cat > /opt/vpsbot/.env <<EOF
BOT_TOKEN=${YOUR_BOT_TOKEN}
ADMIN_IDS=${YOUR_CHAT_ID}
DOMAIN=${YOUR_DOMAIN}
HCLOUD_TOKEN=${YOUR_HCLOUD_TOKEN}
DB_PATH=/opt/vpsbot/vpsbot.sqlite3
BRIDGE_HOST=127.0.0.1
BRIDGE_PORT=9010
EOF

        # systemd service
        cp /opt/vpsbot/vpsbridge.service /etc/systemd/system/vpsbridge.service
        systemctl daemon-reload
        systemctl enable vpsbridge.service
        systemctl restart vpsbridge.service
        # ----------------------------------------------------------------------

        sleep 1

        curl -F "url=https://${YOUR_DOMAIN}/deltabotvps/bot.php" -F "secret_token=$(printf '%s' "${YOUR_BOT_TOKEN}" | sha256sum | cut -d' ' -f1)" "https://api.telegram.org/bot${YOUR_BOT_TOKEN}/setWebhook"
        # Keep backups out of the web root on new installations.
        for backup_dir in /var/lib/deltabotvps /var/lib/deltabotvps/backups; do
            [[ ! -L "$backup_dir" && ( ! -e "$backup_dir" || -d "$backup_dir" ) ]] || { echo 'UNSAFE_BACKUP_DIRECTORY'; exit 1; }
        done
        install -d -o root -g www-data -m 0750 /var/lib/deltabotvps || exit 1
        install -d -o www-data -g www-data -m 0700 /var/lib/deltabotvps/backups || exit 1
        runuser -u www-data -- test -w /var/lib/deltabotvps/backups || exit 1
        MESSAGE="✅ The delta bot has been successfully installed! @deltach"
        curl -s -X POST "https://api.telegram.org/bot${YOUR_BOT_TOKEN}/sendMessage" -d chat_id="${YOUR_CHAT_ID}" -d text="$MESSAGE"
        
        sleep 1
        
        url="https://${YOUR_DOMAIN}/deltabotvps/createDB.php"
        curl $url
        # Install the optional, initially disabled trial module with the mother token.
        if ! bash /var/www/html/deltabotvps/scripts/install-raman-trial.sh; then
            echo 'DELTA_RAMAN_TRIAL_INSTALL_FAILED; retry scripts/install-raman-trial.sh'
        fi

        # ---------------- DeltaPay branded payment domain ----------------
        # DNS for the payment domain must already point to this server. The
        # installer creates/repairs the Apache vhost, obtains/reuses SSL and
        # points DocumentRoot directly at the repository's DeltaPay files.
        if [ "$YOUR_PAYMENT_DOMAIN" != "" ] && [ -f "/var/www/html/deltabotvps/deltapay/install.sh" ]; then
            echo -e "\n\e[33m[+] \e[36mInstalling DeltaPay on ${YOUR_PAYMENT_DOMAIN}...\033[0m"
            chmod +x /var/www/html/deltabotvps/deltapay/install.sh
            if ! bash /var/www/html/deltabotvps/deltapay/install.sh --domain "$YOUR_PAYMENT_DOMAIN" --yes; then
                echo -e "\n\e[91mDeltaPay setup was not completed. Check DNS and run deltapay/install.sh again.\033[0m\n"
            fi
        fi
        # ------------------------------------------------------------------

        # Parent bot ONLY: install the separate PRIVATE SMS Bridge on this VPS.
        # Reseller bots use bot.php?bid=N and their own databases. The bridge
        # installer verifies the mother bot URL/token and NEVER touches child bots.
        # GitHub device login is needed once on a brand-new VPS because the
        # independent Delta SMS Bridge repository must remain PRIVATE.
        MOTHER_SMS_SETUP="/var/www/html/deltabotvps/scripts/install-mother-sms-bridge.sh"
        if [ -f "$MOTHER_SMS_SETUP" ]; then
            echo -e "\n\e[36m[+] Setting up optional mother-only Delta SMS Bridge...\033[0m"
            if ! bash "$MOTHER_SMS_SETUP" --domain "$YOUR_DOMAIN"; then
                echo -e "\n\e[33mSMS Bridge setup was skipped or could not finish.\033[0m"
                echo "The mother bot is installed; reseller bots were not modified."
                echo "To retry later, on the mother VPS run:"
                echo "  sudo bash /var/www/html/deltabotvps/scripts/install-mother-sms-bridge.sh --domain '$YOUR_DOMAIN'"
            fi
        fi
        # ------------------------------------------------------------------
        
        sleep 1
        
        sudo rm -r /var/www/html/deltabotvps/webpanel
        sudo rm -r /var/www/html/deltabotvps/install
        sudo rm /var/www/html/deltabotvps/createDB.php
	rm /var/www/html/deltabotvps/updateShareConfig.php
	rm /var/www/html/deltabotvps/README.md
	rm /var/www/html/deltabotvps/README-fa.md
	rm /var/www/html/deltabotvps/LICENSE
	rm /var/www/html/deltabotvps/update.sh
	rm /var/www/html/deltabotvps/delta.sh
	rm /var/www/html/deltabotvps/tempCookie.txt
	rm /var/www/html/deltabotvps/settings/messagedelta.json
            
        clear
        
        echo " "
        
        echo -e "\e[100mDatabase information:\033[0m"
	echo -e "\e[33maddres: \e[36mhttps://${YOUR_DOMAIN}/phpmyadmin\033[0m"
        echo -e "\e[33mDatabase name: \e[36m${dbname}\033[0m"
        echo -e "\e[33mDatabase username: \e[36m${dbuser}\033[0m"
        echo -e "\e[33mDatabase password: \e[36m${dbpass}\033[0m"
        echo " "
        echo -e "\e[100mdelta panel:\033[0m"
        echo -e "\e[33maddres: \e[36mhttps://${YOUR_DOMAIN}/${RANDOM_CODE}/login.php\033[0m"
        if [ "$YOUR_PAYMENT_DOMAIN" != "" ]; then
          echo -e "\e[33mDeltaPay: \e[36mhttps://${YOUR_PAYMENT_DOMAIN}/pay/start/?order_id=ORDER_ID\033[0m"
        fi
        
        echo " "
        
        echo -e "Good Luck Baby! \e[94mThis project is for free. If you like it, be sure to donate me :) , so let's go \033[0m\n"

        fi


        elif [ "$ROOT_PASSWORD" = "" ] || [ "$ROOT_USER" = "" ]; then
        echo -e "\n\e[36mThe password is empty.\033[0m\n"
        else 
        
        echo -e "\n\e[36mThe password is not correct.\033[0m\n"

        fi

fi
