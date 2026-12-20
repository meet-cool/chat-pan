# 部署文档 — Arcle Pan（chat-pan API 化版）

目标：nginx + php-fpm 虚拟主机形式部署，纯 API 文件外链服务。

## 1. 服务器要求

- PHP 8.x（原程序最低 PHP 7.0，建议 8.x；需 `pdo_mysql`、`curl`、`gd`）
- MySQL 5.7+ / MariaDB 10.3+
- nginx 1.18+，php-fpm

## 2. 代码部署（GitHub Actions FTP 自动推送）

代码由 `chat-pan` 仓库的 `.github/workflows/deploy-ftp.yml` 在 push `main` 时自动推送到服务器 `/private/pan/`，无需手工 tar。

前置条件（一次性配置）：
1. 在 GitHub 仓库 `meet-cool/chat-pan` → Settings → Secrets and variables → Actions，添加 4 个 secret（与 thinkPHP 的 tp-chat 同套）：
   `FTP_HOST` / `FTP_USERNAME` / `FTP_PASSWORD` / `FTP_PORT`
2. 服务器 `/private/pan/` 目录存在且属主为 FTP 用户可写：
```bash
mkdir -p /private/pan
chown -R www-data:www-data /private/pan
chmod 755 /private/pan
```

> 工作流 exclude 了 `config.php`、`install.lock`、`file/**`、`uploads/**`、`temp/**`、`logs/**`，因此这些「服务器本地/运行时」文件不会被覆盖，首次需服务器侧自建。

## 3. 数据库

```sql
CREATE DATABASE pan DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER 'pan'@'localhost' IDENTIFIED BY '<DB_PASSWORD>';
GRANT ALL PRIVILEGES ON pan.* TO 'pan'@'localhost';
```

导入建表脚本：

```bash
mysql -upan -p pan < /private/pan/install/install.sql
```

## 4. 配置 config.php

`config.php` **只含数据库配置**（API 开关、存储模式、API Token 全部存于 `pre_config` 表，由 admin 后台写入，勿改 config.php）：

```php
$dbconfig=array(
    'host' => '127.0.0.1',
    'port' => 3306,
    'user' => 'pan',
    'pwd'  => '<DB_PASSWORD>',
    'dbname' => 'pan'
);
```

> `config.php` 在 FTP 工作流 exclude 列表中，**不会被自动覆盖**。首次部署在服务器 `/private/pan/config.php` 手工创建（内容如上），之后代码推送永远保留服务器侧配置。

## 5. nginx 配置

```bash
cp /private/pan/deploy/nginx-pan.conf /etc/nginx/conf.d/pan.conf
vim /etc/nginx/conf.d/pan.conf   # 改 server_name / root / 上传大小
nginx -t && nginx -s reload
```

## 6. php-fpm 上传大小

```ini
; /etc/php/8.x/fpm/pool.d/www.conf（或对应 pool）
upload_max_filesize = 20M
post_max_size = 20M
; /etc/php/8.x/fpm/php.ini
upload_max_filesize = 20M
post_max_size = 20M
max_file_uploads  = 10
```

`systemctl reload php8.x-fpm` 后生效。

## 7. 安装与初始化

- 访问 `http://pan.example.com/install/`（install.lock 在 FTP exclude 列表，服务器侧生成；已安装则自动跳过。DB 表已由第 3 节 `install.sql` 建好，此步可选）
- 进入 `http://pan.example.com/admin/` → 系统设置 → 上传API设置：
  1. 「上传API开关」= 开启
  2. 点「生成/换」生成 Token → 「复制」
- 将 Token 与 Pan 域名填入 Arcle 的 `thinkPHP/.env`：

```
PAN_API_BASE=https://pan.example.com
PAN_API_TOKEN=<复制的token>
```

## 8. 验证

```bash
# 上传
curl -X POST -H "X-Pan-Token: <TOKEN>" -F "file=@test.jpg" "http://pan.example.com/api.php?action=upload"
# 返回 code=0 且 data.downurl 可直接 <img src> 打开即通过
# 查询
curl -H "X-Pan-Token: <TOKEN>" "http://pan.example.com/api.php?action=file_info&hash=<hash>"
# 错误 token 应返回 code=-2
```

## 9. 运维备注

- 日志：`/var/log/nginx/pan_access.log`、`temp/logs/`
- 备份：`pan` 数据库 + 服务器侧 `file/` 物理文件目录
- 在线升级需保留 `/install/`；生产建议 nginx 里 deny 掉 install 目录（见 nginx 配置注释）
- 物理清理：admin 后台删除文件；`pre_file` 按 hash 去重共享，最后一个引用删除才删物理文件
