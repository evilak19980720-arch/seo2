# 安装与运维手册

一台纯净的 **Ubuntu 24.04** 服务器（x86_64，建议 4 核 8G 以上），一条命令装好整个平台，剩下的都在后台配置。

## 1. 一键安装

```bash
curl -fsSL https://raw.githubusercontent.com/evilak19980720-arch/seo2/claude/site-network-platform/deploy/install.sh | sudo bash
```

脚本会问几个问题，都可以直接回车：

| 问题 | 说明 |
| --- | --- |
| 后台域名 | 直接回车先用服务器 IP（`http://IP/admin`，不需要证书）；之后用 `sitectl domain` 换成域名 |
| 后台登录账号 | 默认 `admin`，只能用字母、数字、`_ . -`；密码自动生成 |
| Cloudflare API Token | 可跳过，之后在后台填；用域名时填了会自动把后台域名指向本机并签发证书，不填先用自签证书 |
| 系统时区 | 默认跟随服务器当前的系统时区，也可以自己填，如 `Asia/Shanghai`、`America/Sao_Paulo` |
| 80/443 只允许 Cloudflare | 只在用域名时问，默认 yes，源站 IP 被扫也打不开网站；用 IP 时不开启。SSH 不受影响 |

无人值守（不提问）：

```bash
curl -fsSL https://raw.githubusercontent.com/evilak19980720-arch/seo2/claude/site-network-platform/deploy/install.sh \
  | sudo ADMIN_DOMAIN=admin.example.com ADMIN_USER=admin CF_API_TOKEN=xxxx CF_ONLY=yes bash
```

其他可用变量：`CF_ACCOUNT_ID`、`TIMEZONE`、`GAME_DATA`（额外导入的游戏资料，文件路径或网址，多个用空格分隔）、`INSTALL_LIGHTHOUSE=no`、`BRANCH`、`APP_DIR`。

装完会打印后台地址、管理员密码、数据库和 Redis 密码，同时保存在 `/root/site-network.txt`（仅 root 可读）。安装全程日志在 `/var/log/site-network-install.log`。中途失败可以直接重跑，已生成的密码会沿用。

### 脚本做了什么

| 步骤 | 内容 |
| --- | --- |
| 系统 | 时区；内存小于 4G 时加 4G swap；基础软件 |
| 软件 | Nginx（nginx.org 官方源）、PHP 8.5 + 扩展（ondrej PPA）、MySQL 8、Redis、Composer、Supervisor、poppler-utils（读取上传的 PDF 品牌资料） |
| 配置 | PHP（内存、上传、opcache、FPM 进程数按内存计算）；MySQL 与 Redis 只监听本机并设密码 |
| 代码 | 克隆到 `/var/www/site-network`，`composer install`，生成 `APP_KEY` |
| 验收工具 | Node 22、Lighthouse、Chrome 与 chrome-headless-shell（`/opt/chrome`） |
| 初始化 | `php artisan app:install --config=...`：写 `.env`、迁移、默认提示词、默认游戏库（仓库自带的游戏资料包：`database/data/game-library.json.gz` 和 `database/data/game-library/` 目录）、管理员、全局配置 |
| 证书 | 后台域名的 Cloudflare Origin 证书（或自签） |
| Nginx | 后台域名走 PHP，品牌域名直接读静态文件；Cloudflare 真实 IP |
| 守护进程 | Supervisor：`generation` 队列（建站）与 `content,default` 队列（文章、重建），进程数按 CPU/内存计算 |
| 定时任务 | `/etc/cron.d/site-network`：每分钟 `schedule:run`；每天 03:30 备份；每周更新 Cloudflare IP |
| 安全 | ufw 防火墙、fail2ban、日志轮转 |
| 运维命令 | `/usr/local/bin/sitectl` |

## 2. 装完之后

1. **登录后台**：用 IP 安装的打开 `http://服务器IP/admin`；用域名安装的打开 `https://后台域名/admin`（没填 Cloudflare Token 时，先在 Cloudflare 把后台域名的 A 记录指向服务器 IP，打开橙色云，SSL/TLS 选「完全」）。用安装时的账号和初始密码登录，尽快修改密码；两步验证不强制，可在个人资料里绑定。不强制 HTTPS，后台在 HTTP 下也能用。
2. **换成域名**（用 IP 安装的，准备好域名后）：`sudo sitectl domain admin.example.com`。后台填了 Cloudflare Token 的话会自动建 DNS、签发正式证书；否则先用自签证书。换完以后服务器 IP 仍能打开后台。
3. **全局配置**：Cloudflare Token、AI 服务商、Google 服务账号、发布配额。默认游戏库的图片存在 OSS 上（`library/` 路径），OSS 要配置成同一个 bucket，游戏图片才能显示。
4. 填好 Cloudflare Token 后，把后台的自签证书换成正式证书：`sudo sitectl cert`。
5. **域名管理** 导入域名，**网站管理** 新建站点、生成网站。品牌域名的证书和 DNS 由平台自动处理，不需要动服务器。

## 3. 日常运维：sitectl

| 命令 | 作用 |
| --- | --- |
| `sitectl status` | 服务、队列进程、待处理与失败任务、磁盘内存、版本 |
| `sudo sitectl update` | 升级到最新代码：先备份数据库，维护模式下更新依赖（含新版本需要的系统软件）、迁移、刷新缓存与 Nginx 配置，最后平滑重启队列 |
| `sudo sitectl update --force` | 代码没变也重新部署一遍 |
| `sudo sitectl restart` | 重启全部服务；`sitectl restart queue` 只重启队列 |
| `sitectl logs` | 跟踪应用日志；`logs queue` 队列，`logs nginx`，`logs php`，`logs install` 安装日志 |
| `sudo sitectl backup` | 立即备份数据库、站点文件、证书和 `.env` 到 `/var/backups/site-network` |
| `sudo sitectl restore <文件>` | 从数据库备份恢复（恢复前会再自动备份一次） |
| `sudo sitectl doctor` | 体检：服务、队列、数据库、Redis、计划任务、证书、Lighthouse、磁盘、备份，给出修复命令 |
| `sudo sitectl domain <域名>` | 后台从 IP 换到域名（或换成另一个域名），自动配证书和 Nginx |
| `sudo sitectl cert [域名]` | 签发 Cloudflare Origin 证书（默认后台域名）并重载 Nginx |
| `sudo sitectl games-import <文件或网址>...` | 把采集的游戏资料（`.json` / `.json.gz`）导入游戏库；加 `--only-new` 只补游戏库里没有的游戏 |
| `sudo sitectl cf-ips` | 更新 Cloudflare 回源 IP（已每周自动执行） |
| `sitectl artisan <参数>` | 以 www-data 身份执行 artisan，如 `sitectl artisan queue:failed`、`sitectl artisan sites:rebuild example.com` |

### 常见问题

| 现象 | 处理 |
| --- | --- |
| 建站或文章一直不动 | `sitectl status` 看队列进程是否 RUNNING、是否有失败任务；`sitectl logs queue` |
| 失败任务 | `sitectl artisan queue:failed` 查看原因，修复后 `sitectl artisan queue:retry all` |
| 后台 502 | `systemctl status php8.5-fpm`，`sitectl logs php` |
| 后台打不开但服务器正常 | 检查 Cloudflare DNS 是否橙色云、SSL 是否「完全」；`CF_ONLY=yes` 时直接用 IP 访问会被防火墙拦截，这是正常的 |
| 磁盘快满 | `du -sh /var/backups/site-network /var/www/site-network/storage/*`；备份保留天数在 `/etc/site-network/site-network.conf` 的 `BACKUP_KEEP_DAYS` |
| 想调整队列进程数 | 改 `/etc/supervisor/conf.d/site-network.conf` 的 `numprocs`，然后 `supervisorctl update` |

### 重要路径

| 路径 | 内容 |
| --- | --- |
| `/var/www/site-network` | 代码；`.env` 为配置 |
| `/var/www/site-network/storage/app/sites/{域名}` | 生成的静态站点 |
| `/var/www/site-network/storage/app/certs` | 证书 |
| `/var/www/site-network/storage/logs` | 应用与队列日志 |
| `/etc/nginx/conf.d/site-network.conf` | Nginx 配置（`sitectl update` 时按程序生成的版本刷新） |
| `/etc/supervisor/conf.d/site-network.conf` | 队列守护进程 |
| `/etc/cron.d/site-network` | 定时任务 |
| `/etc/site-network/` | sitectl 配置与生成的密码 |
| `/var/backups/site-network` | 备份 |

### 迁移到新服务器

1. 旧服务器 `sudo sitectl backup`，把 `db-*.sql.gz` 和 `files-*.tar.gz` 拷到新服务器。
2. 新服务器运行一键安装（同一个后台域名）。
3. `sudo sitectl restore db-xxx.sql.gz`，再 `sudo tar -xzf files-xxx.tar.gz -C /var/www/site-network storage/app`，`sudo chown -R www-data:www-data /var/www/site-network/storage`。
4. 旧 `.env` 里的 `APP_KEY` 要复制到新 `.env`（数据库里加密的 Token 依赖它），然后 `sudo sitectl update --force`。
5. 在 Cloudflare 把所有域名的 A 记录改到新 IP。
