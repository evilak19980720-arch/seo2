#!/usr/bin/env bash
# 站群管理平台 · 一键安装（纯净 Ubuntu 24.04）
#
#   curl -fsSL https://raw.githubusercontent.com/evilak19980720-arch/seo2/claude/site-network-platform/deploy/install.sh | sudo bash
#
# 无人值守：提前用环境变量给出答案，例如
#   curl -fsSL .../install.sh | sudo ADMIN_USER=admin bash
# 不填 ADMIN_DOMAIN 时后台先用 http://服务器IP/admin，之后用 sitectl domain <域名> 换成域名。
#
# 可选环境变量：
#   ADMIN_DOMAIN  ADMIN_USER(admin)  CF_API_TOKEN  CF_ACCOUNT_ID  TIMEZONE(默认跟随系统)
#   CF_ONLY=yes|no（80/443 只放行 Cloudflare；用 IP 时固定 no，用域名时默认 yes）  INSTALL_LIGHTHOUSE=yes|no（默认 yes）
#   REPO  BRANCH  APP_DIR(/var/www/site-network)
#   GAME_DATA="文件或网址 ..."  额外导入的游戏资料（.json / .json.gz，可多个，空格分隔）；仓库自带的资料包总会导入
set -Eeuo pipefail

REPO=${REPO:-https://github.com/evilak19980720-arch/seo2.git}
BRANCH=${BRANCH:-claude/site-network-platform}
APP_DIR=${APP_DIR:-/var/www/site-network}
PHP_VER=8.5
NODE_VER=v22.20.0
APP_USER=www-data
APP_HOME=/var/lib/site-network        # www-data 的工作目录（Chrome 需要可写的 HOME）
CONF_DIR=/etc/site-network
SECRETS=$CONF_DIR/secrets.env
SUMMARY=/root/site-network.txt
LOG=/var/log/site-network-install.log

export DEBIAN_FRONTEND=noninteractive
exec > >(tee -a "$LOG") 2>&1

step() { echo; echo "==> $*"; }
info() { echo "    $*"; }
die()  { echo; echo "✗ $*"; echo "  完整日志：$LOG"; exit 1; }
trap 'die "第 $LINENO 行出错：$BASH_COMMAND"' ERR

ask() { # ask VAR "提示" [默认值]
  local var=$1 prompt=$2 def=${3:-} val=${!1:-}
  if [ -z "$val" ]; then
    if [ -r /dev/tty ]; then
      read -r -p "    $prompt${def:+ [$def]}: " val < /dev/tty || true
    fi
    val=${val:-$def}
  fi
  printf -v "$var" '%s' "$val"
}
rand() { tr -dc 'A-Za-z0-9' < /dev/urandom | head -c "${1:-24}" || true; }

# ---------------------------------------------------------------- 0. 检查
step "检查系统"
[ "$(id -u)" -eq 0 ] || die "请用 root 运行（sudo bash）"
. /etc/os-release
[ "${ID:-}" = ubuntu ] && [ "${VERSION_ID:-}" = 24.04 ] || die "只支持 Ubuntu 24.04，当前是 ${PRETTY_NAME:-未知系统}"
[ ! -d /www/server/panel ] || die "检测到宝塔面板。请在纯净系统上安装，或继续按宝塔方式手动部署"
ARCH=$(dpkg --print-architecture)
[ "$ARCH" = amd64 ] || { info "非 x86_64 架构，跳过 Lighthouse/Chrome"; INSTALL_LIGHTHOUSE=no; }
CPUS=$(nproc)
MEM_MB=$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)
info "$PRETTY_NAME · $ARCH · ${CPUS} 核 · ${MEM_MB}MB 内存"
APP_INSTALLED=no
if [ -f "$APP_DIR/storage/installed.lock" ]; then
  [ ! -e /usr/local/bin/sitectl ] || die "已安装在 $APP_DIR。更新请用：sitectl update"
  APP_INSTALLED=yes   # 上次在平台初始化之后中断：跳过初始化，继续后面的步骤
  info "平台已初始化，继续完成剩余步骤"
fi

# ---------------------------------------------------------------- 1. 问题
step "基本信息（直接回车使用默认值）"
SERVER_IP=$(curl -fsS4 --max-time 5 https://api.ipify.org || curl -fsS4 --max-time 5 https://ifconfig.me/ip || hostname -I | awk '{print $1}')
ask ADMIN_DOMAIN "后台域名（直接回车先用服务器 IP $SERVER_IP，之后可换）" "$SERVER_IP"
ADMIN_DOMAIN=${ADMIN_DOMAIN,,}
if [[ "$ADMIN_DOMAIN" =~ ^[0-9]+(\.[0-9]+){3}$ ]]; then
  USE_IP=yes
else
  USE_IP=no
  [[ "$ADMIN_DOMAIN" =~ ^[a-z0-9.-]+\.[a-z]{2,}$ ]] || die "后台域名格式不对：$ADMIN_DOMAIN"
fi
# 旧的 ADMIN_EMAIL 变量仍可用：取 @ 前面的部分当账号
[ -z "${ADMIN_USER:-}" ] && [ -n "${ADMIN_EMAIL:-}" ] && ADMIN_USER=$(printf '%s' "${ADMIN_EMAIL%%@*}" | tr -cd 'A-Za-z0-9_.-')
ask ADMIN_USER "后台登录账号（字母、数字、_ . -）" "admin"
[[ "$ADMIN_USER" =~ ^[A-Za-z0-9_.-]{3,60}$ ]] || die "账号只能用 3-60 位字母、数字、_ . -：$ADMIN_USER"
ask CF_API_TOKEN "Cloudflare API Token（可回车跳过，之后在后台填）"
CF_ACCOUNT_ID=${CF_ACCOUNT_ID:-}
if [ -n "$CF_API_TOKEN" ]; then ask CF_ACCOUNT_ID "Cloudflare Account ID（可回车跳过）"; fi
SYS_TZ=$(timedatectl show -p Timezone --value 2>/dev/null || true)
[ -n "$SYS_TZ" ] || SYS_TZ=$(cat /etc/timezone 2>/dev/null || true)
[ -n "$SYS_TZ" ] || SYS_TZ=$(readlink /etc/localtime 2>/dev/null | sed 's#.*/zoneinfo/##' || true)
SYS_TZ=${SYS_TZ:-UTC}
ask TIMEZONE "系统时区（直接回车跟随系统，例如 Asia/Shanghai、America/Sao_Paulo）" "$SYS_TZ"
[ -f "/usr/share/zoneinfo/$TIMEZONE" ] || [ ! -d /usr/share/zoneinfo ] || die "时区不存在：$TIMEZONE（格式如 Asia/Shanghai，可用 timedatectl list-timezones 查看）"
ask GAME_DATA "额外导入的游戏资料：文件路径或网址，多个用空格分隔（可回车跳过）"
if [ "$USE_IP" = yes ]; then
  CF_ONLY=no   # 直接用 IP 访问后台，不能只放行 Cloudflare
else
  ask CF_ONLY "80/443 只允许 Cloudflare 访问？(yes/no)" "yes"
  if [[ "$CF_ONLY" =~ ^[Yy] ]]; then CF_ONLY=yes; else CF_ONLY=no; fi
fi
INSTALL_LIGHTHOUSE=${INSTALL_LIGHTHOUSE:-yes}

# 密码只生成一次；重跑脚本时沿用
mkdir -p "$CONF_DIR" && chmod 700 "$CONF_DIR"
if [ -f "$SECRETS" ]; then . "$SECRETS"; fi
DB_PASS=${DB_PASS:-$(rand 24)}
REDIS_PASS=${REDIS_PASS:-$(rand 32)}
ADMIN_PASS=${ADMIN_PASS:-"$(rand 6)Aa1!$(rand 8)"}
cat > "$SECRETS" <<EOF
DB_PASS='$DB_PASS'
REDIS_PASS='$REDIS_PASS'
ADMIN_PASS='$ADMIN_PASS'
EOF
chmod 600 "$SECRETS"

# ---------------------------------------------------------------- 2. 系统
step "系统基础：时区、swap、基础软件"
timedatectl set-timezone "$TIMEZONE" 2>/dev/null || ln -sf "/usr/share/zoneinfo/$TIMEZONE" /etc/localtime
if [ "$MEM_MB" -lt 4000 ] && ! swapon --show | grep -q .; then
  info "内存小于 4G，创建 4G swap"
  fallocate -l 4G /swapfile && chmod 600 /swapfile && mkswap /swapfile >/dev/null && swapon /swapfile
  grep -q '^/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
  sysctl -q vm.swappiness=10 && echo 'vm.swappiness=10' > /etc/sysctl.d/99-site-network.conf
fi
apt-get update -q
apt-get install -y -q ca-certificates curl gnupg git unzip xz-utils software-properties-common \
  cron supervisor ufw fail2ban openssl jq poppler-utils

step "安装 Nginx（官方源，支持 http2 on）"
if [ ! -f /etc/apt/sources.list.d/nginx.list ]; then
  curl -fsSL https://nginx.org/keys/nginx_signing.key | gpg --dearmor -o /usr/share/keyrings/nginx.gpg --yes
  echo "deb [signed-by=/usr/share/keyrings/nginx.gpg] http://nginx.org/packages/ubuntu ${VERSION_CODENAME} nginx" > /etc/apt/sources.list.d/nginx.list
  printf 'Package: *\nPin: origin nginx.org\nPin-Priority: 900\n' > /etc/apt/preferences.d/99nginx
fi

step "安装 PHP $PHP_VER"
if ! grep -rqs ondrej/php /etc/apt/sources.list.d/; then
  add-apt-repository -y ppa:ondrej/php
fi
apt-get update -q
apt-get install -y -q nginx \
  php$PHP_VER-fpm php$PHP_VER-cli php$PHP_VER-mysql php$PHP_VER-redis php$PHP_VER-mbstring \
  php$PHP_VER-intl php$PHP_VER-curl php$PHP_VER-xml php$PHP_VER-zip php$PHP_VER-bcmath php$PHP_VER-gd \
  mysql-server redis-server
PHP=/usr/bin/php$PHP_VER
update-alternatives --set php "$PHP" >/dev/null 2>&1 || true
$PHP -v | head -1

step "配置 PHP"
for ini in /etc/php/$PHP_VER/fpm/conf.d/99-site-network.ini /etc/php/$PHP_VER/cli/conf.d/99-site-network.ini; do
  cat > "$ini" <<EOF
memory_limit = 512M
upload_max_filesize = 120M
post_max_size = 120M
max_execution_time = 300
date.timezone = $TIMEZONE
opcache.enable = 1
opcache.memory_consumption = 256
opcache.max_accelerated_files = 20000
expose_php = Off
EOF
done
sed -i 's/^memory_limit = 512M/memory_limit = -1/' /etc/php/$PHP_VER/cli/conf.d/99-site-network.ini
FPM_MAX=$(( MEM_MB / 80 )); [ "$FPM_MAX" -lt 10 ] && FPM_MAX=10; [ "$FPM_MAX" -gt 60 ] && FPM_MAX=60
cat > /etc/php/$PHP_VER/fpm/pool.d/www.conf <<EOF
[www]
user = $APP_USER
group = $APP_USER
listen = /run/php/php$PHP_VER-fpm.sock
listen.owner = $APP_USER
listen.group = $APP_USER
pm = dynamic
pm.max_children = $FPM_MAX
pm.start_servers = 4
pm.min_spare_servers = 2
pm.max_spare_servers = 8
pm.max_requests = 500
; 后台里保存自定义 CSS 会调用 Lighthouse，需要 PATH 和可写 HOME
env[PATH] = /usr/local/bin:/usr/bin:/bin
env[HOME] = $APP_HOME
EOF
systemctl enable --now php$PHP_VER-fpm >/dev/null
systemctl restart php$PHP_VER-fpm

step "配置 MySQL 与 Redis（只监听本机）"
systemctl enable --now mysql >/dev/null
mysql <<EOF
CREATE DATABASE IF NOT EXISTS site_network CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'site_network'@'localhost' IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS 'site_network'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
ALTER USER 'site_network'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER 'site_network'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON site_network.* TO 'site_network'@'localhost';
GRANT ALL PRIVILEGES ON site_network.* TO 'site_network'@'127.0.0.1';
FLUSH PRIVILEGES;
EOF
cat > /etc/mysql/mysql.conf.d/99-site-network.cnf <<EOF
[mysqld]
bind-address = 127.0.0.1
mysqlx = OFF
innodb_buffer_pool_size = $(( MEM_MB / 4 ))M
max_connections = 300
EOF
systemctl restart mysql

REDIS_CONF=/etc/redis/redis.conf
sed -i -E 's/^#? ?requirepass .*/requirepass '"$REDIS_PASS"'/' "$REDIS_CONF"
grep -q "^requirepass $REDIS_PASS" "$REDIS_CONF" || echo "requirepass $REDIS_PASS" >> "$REDIS_CONF"
sed -i -E 's/^bind .*/bind 127.0.0.1 -::1/' "$REDIS_CONF"
sed -i -E 's/^#? ?maxmemory-policy .*/maxmemory-policy noeviction/' "$REDIS_CONF"
systemctl enable --now redis-server >/dev/null
systemctl restart redis-server

step "安装 Composer"
if ! command -v composer >/dev/null; then
  EXPECTED=$(curl -fsSL https://composer.github.io/installer.sig)
  curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
  [ "$(sha384sum /tmp/composer-setup.php | cut -d' ' -f1)" = "$EXPECTED" ] || die "Composer 安装包校验失败"
  $PHP /tmp/composer-setup.php --quiet --install-dir=/usr/local/bin --filename=composer
  rm -f /tmp/composer-setup.php
fi

# ---------------------------------------------------------------- 3. 代码
step "拉取代码：$BRANCH → $APP_DIR"
mkdir -p "$(dirname "$APP_DIR")" "$APP_HOME"
if [ -d "$APP_DIR/.git" ]; then
  git -C "$APP_DIR" fetch -q origin "$BRANCH"
  git -C "$APP_DIR" reset -q --hard "origin/$BRANCH"
else
  git clone -q -b "$BRANCH" "$REPO" "$APP_DIR"
fi
git config --global --add safe.directory "$APP_DIR"
cd "$APP_DIR"
git log --oneline -1
[ -f .env ] || cp .env.example .env
COMPOSER_ALLOW_SUPERUSER=1 $PHP /usr/local/bin/composer install --no-dev -o --no-interaction --no-progress
grep -q "^APP_KEY=base64:" .env || $PHP artisan key:generate --force -q   # 重跑时保留已有密钥
chown -R $APP_USER:$APP_USER "$APP_DIR" "$APP_HOME"
chmod 600 .env

# ---------------------------------------------------------------- 4. Lighthouse
LH_BIN=""; CHROME_BIN=""; SHELL_BIN=""
if [ "$INSTALL_LIGHTHOUSE" = yes ]; then
  step "安装 Node.js、Lighthouse 与 Chrome"
  if ! node -v 2>/dev/null | grep -qE '^v(2[0-9]|[3-9][0-9])'; then
    curl -fsSL "https://nodejs.org/dist/$NODE_VER/node-$NODE_VER-linux-x64.tar.xz" -o /tmp/node.tar.xz
    rm -rf /usr/local/node && mkdir -p /usr/local/node
    tar -xJf /tmp/node.tar.xz -C /usr/local/node --strip-components=1 && rm -f /tmp/node.tar.xz
    for b in node npm npx; do ln -sf /usr/local/node/bin/$b /usr/local/bin/$b; done
  fi
  npm i -g --silent lighthouse
  ln -sf "$(npm prefix -g)/bin/lighthouse" /usr/local/bin/lighthouse
  apt-get install -y -q libnss3 libatk1.0-0t64 libatk-bridge2.0-0t64 libcups2t64 libdrm2 libxkbcommon0 \
    libxcomposite1 libxdamage1 libxfixes3 libxrandr2 libgbm1 libpango-1.0-0 libcairo2 libasound2t64 \
    fonts-noto-cjk fonts-liberation
  mkdir -p /opt/chrome && cd /opt/chrome
  npx -y @puppeteer/browsers install chrome@stable --path /opt/chrome >/dev/null
  npx -y @puppeteer/browsers install chrome-headless-shell@stable --path /opt/chrome >/dev/null
  cd "$APP_DIR"
  # 固定的软链接，Chrome 升级后 .env 不用改
  ln -sfn "$(dirname "$(find /opt/chrome/chrome -type f -name chrome -path '*chrome-linux64*' | sort -V | tail -1)")" /opt/chrome/current
  ln -sfn "$(dirname "$(find /opt/chrome/chrome-headless-shell -type f -name chrome-headless-shell | sort -V | tail -1)")" /opt/chrome/shell
  chmod -R a+rX /opt/chrome
  LH_BIN=/usr/local/bin/lighthouse; CHROME_BIN=/opt/chrome/current/chrome; SHELL_BIN=/opt/chrome/shell/chrome-headless-shell
  lighthouse --version | sed 's/^/    Lighthouse /'
  "$CHROME_BIN" --version | sed 's/^/    /'
fi

# ---------------------------------------------------------------- 5. 应用安装
step "初始化平台（写 .env、迁移、默认数据、管理员）"
GEN_PROCS=$(( CPUS / 2 )); [ "$GEN_PROCS" -lt 1 ] && GEN_PROCS=1; [ "$GEN_PROCS" -gt 4 ] && GEN_PROCS=4
[ "$MEM_MB" -lt 3500 ] && GEN_PROCS=1
CONTENT_PROCS=$(( CPUS )); [ "$CONTENT_PROCS" -lt 2 ] && CONTENT_PROCS=2; [ "$CONTENT_PROCS" -gt 8 ] && CONTENT_PROCS=8
INSTALL_JSON=$(mktemp "$APP_HOME/install.XXXX.json")
jq -n \
  --arg domain "$ADMIN_DOMAIN" --arg ip "$SERVER_IP" --arg tz "$TIMEZONE" \
  --arg auser "$ADMIN_USER" --arg apass "$ADMIN_PASS" \
  --arg dbpass "$DB_PASS" --arg rpass "$REDIS_PASS" \
  --arg cft "$CF_API_TOKEN" --arg cfa "$CF_ACCOUNT_ID" \
  --arg lh "$LH_BIN" --arg chrome "$CHROME_BIN" --arg shell "$SHELL_BIN" --arg gen "$GEN_PROCS" \
  '{
    db: {host: "127.0.0.1", port: "3306", database: "site_network", username: "site_network", password: $dbpass},
    redis: {host: "127.0.0.1", port: "6379", password: $rpass},
    system: {admin_domain: $domain, server_ip: $ip, timezone: $tz},
    admin: {username: $auser, password: $apass, mfa: false},
    services: {cloudflare_api_token: $cft, cloudflare_account_id: $cfa},
    env: {LIGHTHOUSE_BIN: $lh, CHROME_PATH: $chrome, CHROMIUM_BIN: $shell, GENERATION_CONCURRENCY: $gen,
          LOG_STACK: "daily", LOG_LEVEL: "warning"}
  }' > "$INSTALL_JSON"
chmod 600 "$INSTALL_JSON"
chown $APP_USER "$INSTALL_JSON"
if [ "$APP_INSTALLED" = yes ]; then
  info "已初始化，跳过"
else
  sudo -u $APP_USER env HOME=$APP_HOME $PHP artisan app:install --force --config="$INSTALL_JSON" || { rm -f "$INSTALL_JSON"; die "平台初始化失败"; }
fi
rm -f "$INSTALL_JSON"

# ---------------------------------------------------------------- 6. 证书与 Nginx
step "后台证书"
CERTS=$APP_DIR/storage/app/certs
mkdir -p "$CERTS"
CERT_NOTE="自签证书（Cloudflare SSL 设为「完全」可用；填好 Token 后执行 sitectl cert $ADMIN_DOMAIN 换成正式证书）"
if [ "$USE_IP" = yes ]; then
  CERT_NOTE="暂不需要（用 IP 通过 HTTP 访问；换成域名用 sitectl domain <域名>）"
elif [ -n "$CF_API_TOKEN" ] && sudo -u $APP_USER env HOME=$APP_HOME $PHP artisan app:issue-cert "$ADMIN_DOMAIN" --dns; then
  CERT_NOTE="Cloudflare Origin 证书，DNS 已指向本机（橙色云）"
else
  openssl req -x509 -nodes -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -days 3650 \
    -subj "/CN=$ADMIN_DOMAIN" -addext "subjectAltName=DNS:$ADMIN_DOMAIN" \
    -keyout "$CERTS/$ADMIN_DOMAIN.key" -out "$CERTS/$ADMIN_DOMAIN.pem" 2>/dev/null
fi
chown -R $APP_USER:$APP_USER "$CERTS" && chmod 750 "$CERTS"
info "$CERT_NOTE"

step "配置 Nginx"
sed -i -E "s/^user .*;/user $APP_USER;/" /etc/nginx/nginx.conf
sed -i -E 's/worker_processes .*;/worker_processes auto;/' /etc/nginx/nginx.conf
grep -q 'server_tokens' /etc/nginx/nginx.conf || sed -i '/http {/a\    server_tokens off;\n    client_max_body_size 120m;' /etc/nginx/nginx.conf
rm -f /etc/nginx/conf.d/default.conf
{
  echo "# Cloudflare 回源 IP（真实访客 IP 取 CF-Connecting-IP），由 sitectl 生成"
  for ip in $(curl -fsSL https://www.cloudflare.com/ips-v4) $(curl -fsSL https://www.cloudflare.com/ips-v6); do echo "set_real_ip_from $ip;"; done
} > /etc/nginx/conf.d/00-cloudflare-realip.conf
sudo -u $APP_USER $PHP artisan app:server-config nginx > /etc/nginx/conf.d/site-network.conf
nginx -t
systemctl enable --now nginx >/dev/null
systemctl reload nginx

# ---------------------------------------------------------------- 7. 守护进程与定时任务
step "守护进程：队列（建站 ×$GEN_PROCS，内容 ×$CONTENT_PROCS）"
cat > /etc/supervisor/conf.d/site-network.conf <<EOF
[program:site-network-generation]
command=$PHP $APP_DIR/artisan queue:work redis --queue=generation --sleep=3 --tries=1 --timeout=3600 --max-time=21600
directory=$APP_DIR
numprocs=$GEN_PROCS
process_name=%(program_name)s_%(process_num)02d
user=$APP_USER
environment=HOME="$APP_HOME",PATH="/usr/local/bin:/usr/bin:/bin"
autostart=true
autorestart=true
stopwaitsecs=3600
redirect_stderr=true
stdout_logfile=$APP_DIR/storage/logs/queue-generation.log
stdout_logfile_maxbytes=20MB
stdout_logfile_backups=3

[program:site-network-content]
command=$PHP $APP_DIR/artisan queue:work redis --queue=content,default --sleep=3 --tries=1 --timeout=900 --max-time=3600
directory=$APP_DIR
numprocs=$CONTENT_PROCS
process_name=%(program_name)s_%(process_num)02d
user=$APP_USER
environment=HOME="$APP_HOME",PATH="/usr/local/bin:/usr/bin:/bin"
autostart=true
autorestart=true
stopwaitsecs=900
redirect_stderr=true
stdout_logfile=$APP_DIR/storage/logs/queue-content.log
stdout_logfile_maxbytes=20MB
stdout_logfile_backups=3

[group:site-network]
programs=site-network-generation,site-network-content
EOF
systemctl enable --now supervisor >/dev/null
supervisorctl reread >/dev/null && supervisorctl update

step "定时任务"
cat > /etc/cron.d/site-network <<EOF
# 站群平台计划任务（由 install.sh 生成）
PATH=/usr/local/bin:/usr/bin:/bin
HOME=$APP_HOME
* * * * * $APP_USER cd $APP_DIR && $PHP artisan schedule:run >> /dev/null 2>&1
# 每天 03:30 备份数据库和站点文件（保留 7 天）
30 3 * * * root /usr/local/bin/sitectl backup >> /var/log/site-network-backup.log 2>&1
# 每周一 04:30 更新 Cloudflare 回源 IP 段
30 4 * * 1 root /usr/local/bin/sitectl cf-ips >> /dev/null 2>&1
EOF
chmod 644 /etc/cron.d/site-network
systemctl enable --now cron >/dev/null

# Nginx 日志按天轮转、保留 14 天；sites.access.log 要让 www-data 能读（爬虫统计）
if [ -f /etc/logrotate.d/nginx ]; then
  sed -i -E 's/^\s*create .*/        create 0644 www-data adm/; s/^\s*rotate .*/        rotate 14/' /etc/logrotate.d/nginx
fi
touch /var/log/nginx/sites.access.log && chmod 644 /var/log/nginx/sites.access.log

# ---------------------------------------------------------------- 8. 安全
step "防火墙与 fail2ban"
SSH_PORT=$(ss -tlnp 2>/dev/null | awk '/sshd/ {sub(/.*:/, "", $4); print $4; exit}')
SSH_PORT=${SSH_PORT:-22}
ufw --force reset >/dev/null
ufw default deny incoming >/dev/null
ufw default allow outgoing >/dev/null
ufw allow "$SSH_PORT/tcp" comment ssh >/dev/null
if [ "$CF_ONLY" = yes ]; then
  for ip in $(curl -fsSL https://www.cloudflare.com/ips-v4) $(curl -fsSL https://www.cloudflare.com/ips-v6); do
    ufw allow proto tcp from "$ip" to any port 80,443 comment cloudflare >/dev/null
  done
  info "80/443 只放行 Cloudflare；SSH 端口 $SSH_PORT 对所有来源开放"
else
  ufw allow 80/tcp >/dev/null && ufw allow 443/tcp >/dev/null
fi
ufw --force enable >/dev/null
systemctl enable --now fail2ban >/dev/null

# ---------------------------------------------------------------- 9. 运维命令
step "安装运维命令 sitectl"
cat > $CONF_DIR/site-network.conf <<EOF
APP_DIR=$APP_DIR
BRANCH=$BRANCH
PHP=$PHP
PHP_VER=$PHP_VER
APP_USER=$APP_USER
APP_HOME=$APP_HOME
ADMIN_DOMAIN=$ADMIN_DOMAIN
CF_ONLY=$CF_ONLY
BACKUP_DIR=/var/backups/site-network
BACKUP_KEEP_DAYS=7
EOF
chmod 755 "$APP_DIR/deploy/sitectl"
ln -sf "$APP_DIR/deploy/sitectl" /usr/local/bin/sitectl

if [ -n "${GAME_DATA:-}" ]; then
  step "导入游戏资料"
  # shellcheck disable=SC2086
  sitectl games-import $GAME_DATA || info "部分资料没有导入成功，装好后可再执行：sitectl games-import <文件或网址>"
fi

# ---------------------------------------------------------------- 10. 完成
sleep 3
if [ "$USE_IP" = yes ]; then ADMIN_URL="http://$ADMIN_DOMAIN/admin"; else ADMIN_URL="https://$ADMIN_DOMAIN/admin（也可用 http://$SERVER_IP/admin）"; fi
cat > "$SUMMARY" <<EOF
站群管理平台 · 安装信息（$(date '+%F %T')）

后台地址：  $ADMIN_URL
登录账号：  $ADMIN_USER
初始密码：  $ADMIN_PASS      （登录后请尽快修改密码；两步验证可在个人资料里绑定）
后台证书：  $CERT_NOTE

服务器 IP： $SERVER_IP
代码目录：  $APP_DIR （分支 $BRANCH）
数据库：    site_network / 用户 site_network / 密码 $DB_PASS
Redis：     127.0.0.1:6379 / 密码 $REDIS_PASS
队列进程：  建站 $GEN_PROCS 个，内容 $CONTENT_PROCS 个
备份目录：  /var/backups/site-network（每天 03:30，保留 7 天）

常用命令：sitectl status | update | logs | restart | backup | doctor | domain <域名> | cert <域名>
EOF
chmod 600 "$SUMMARY"

echo
echo "=================================================================="
cat "$SUMMARY"
echo "=================================================================="
echo "以上信息已保存到 $SUMMARY"
echo
if [ "$USE_IP" = yes ]; then
  echo "下一步：浏览器打开 http://$SERVER_IP/admin 登录，在 全局配置 填写 Cloudflare Token、AI 服务商等。"
  echo "        准备好后台域名后执行：sudo sitectl domain admin.你的域名.com"
elif [ -z "$CF_API_TOKEN" ]; then
  echo "下一步：在 Cloudflare 把 $ADMIN_DOMAIN 的 A 记录指向 $SERVER_IP（开启橙色云，SSL 选「完全」），"
  echo "        然后打开后台 → 全局配置，填写 Cloudflare Token、AI 服务商等。"
else
  echo "下一步：打开后台 → 全局配置，填写 AI 服务商、Google 服务账号等。"
fi
echo
sitectl status || true
