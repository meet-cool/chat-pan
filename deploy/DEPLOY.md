# 部署文档 — Arcle Pan（chat-pan API 化版）

目标：nginx + php-fpm 虚拟主机形式部署，纯 API 文件外链服务。

## 1. 服务器要求

- PHP 8.x（原程序最低 PHP 7.0，建议 8.x；需 `pdo_mysql`、`curl`、`gd`）
- MySQL 5.7+ / MariaDB 10.3+
- nginx 1.18+，php-fpm

## 2. 上传代码

```bash
mkdir -p /var/www/pan-main
tar -xzf chat-pan.tar.gz -C /var/www/pan-main   # 或 git clone 后拷贝
chmod -R 755 /var/www/pan-main
chmod 775 /var/www/pan-main/file /var/www/pan-main/temp /var/www/pan-main/uploads
chown -R www-data:www-data /var/www/pan-main
```

> 本地存储模式下，物理文件落在 `file/` 目录（StorHelper local），必须可写。

## 3. 数据库

```sql
CREATE DATABASE pan DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER 'pan'@'localhost' IDENTIFIED BY '<DB_PASSWORD>';
GRANT ALL PRIVILEGES ON pan.* TO 'pan'@'localhost';
```

导入建表脚本：

```bash
mysql -upan -p pan < /var/www/pan-main/install/install.sql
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

## 5. nginx 配置

```bash
cp /var/www/pan-main/deploy/nginx-pan.conf /etc/nginx/conf.d/pan.conf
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

- 访问 `http://pan.example.com/install/`（若 install.lock 已存在会自动跳过；本仓已带 install.lock，直接可用 DB 建表结果）。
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
- 定时任务（可选）：`php cron.php`（过期清理等，按需）
- 备份：`pan` 数据库 + `file/` 目录
- 在线升级需保留 `/install/`；生产建议 nginx 里 deny 掉 install 目录（见 nginx 配置注释）
- 物理清理：admin 后台删除文件；`pre_file` 按 hash 去重共享，最后一个引用删除才删物理文件
