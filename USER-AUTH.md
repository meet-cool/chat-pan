# 内置用户注册登录功能说明

在原有「QQ/微信快捷登录」基础上，新增**站内账号密码注册 + 登录**。完全复用现有 `pre_user` 表与会话机制，封禁、权限、后台管理、上传记录归属等全部自动兼容。

## 使用方法

1. 部署新代码后访问任意页面，系统会提示「请先完成网站升级」，点击进入 `/install/update.php` 完成数据库升级（老库自动补 `password` 列、唯一索引和配置项；全新安装直接跑 `/install/` 即可）。
2. 打开 `/login.php`：页面上有「账号登录 / 注册账号」两个标签，QQ/微信按钮保留在下方。
3. 后台「系统设置 → 用户登录设置」中可控制：
   - **用户登录开关**（userlogin）：总开关
   - **账号注册开关**（reg_open）：关闭后只保留登录与快捷登录

## 技术实现

| 项目 | 方案 |
|---|---|
| 身份存储 | 复用 `pre_user` 表：内置账号 `type='user'`，`openid=用户名`，新增 `password` 列 |
| 密码存储 | `password_hash()` bcrypt 哈希，登录时 `password_verify()`，自动 rehash 升级算法 |
| 会话机制 | 与快捷登录完全一致：`user_token` cookie（authcode 加密，30 天），common.php 统一校验 |
| 数据库版本 | `DB_VERSION` 1001 → 1002，升级脚本分步迁移，兼容 1001 以下的老库一次升到最新 |

## 安全设计

- 用户名：3~20 位字母/数字/下划线（正则白名单），注册时查重 + `(type,openid)` 唯一索引兜底
- 密码：6~64 位，两次输入校验
- CSRF：表单携带 session token，成功后即作废；同时校验 Referer
- 防爆破：同一会话连续失败 5 次后锁定，需刷新页面
- 封禁联动：`enable=0` 的用户无法登录
- 昵称入库不做转义、输出统一 `htmlspecialchars(ENT_QUOTES)`（与上一轮安全修复的输出转义策略一致）
- 注册/登录成功后自动认领游客期间上传的文件（`pre_file.uid=0` → 当前 uid）

## 改动文件清单

| 文件 | 改动 |
|---|---|
| `install/install.sql` | pre_user 增加 password 列 + type_openid 唯一索引；新增 reg_open/userlogin 配置；version=1002 |
| `install/update.php` | 分步迁移：1001 之前走原逻辑，之后补列/索引/配置到 1002 |
| `includes/common.php` | DB_VERSION → 1002 |
| `includes/functions.php` | 新增 `set_user_session_token()`：发会话 cookie + 认领游客文件，快捷登录回调同步复用 |
| `login.php` | 重构：POST act=login/register 处理 + 登录/注册双 Tab 界面，原快捷登录流程不变 |
| `admin/set.php` | 用户登录设置面板新增「账号注册开关」 |
| `admin/ajax.php` | 用户列表类型映射增加 `user => 账号` |
| `includes/header.php` | 导航栏图标按账号类型区分（qq/wechat/user-circle） |

## 已验证（本地 MySQL 5.5.29 + PHP 8.0 实测）

- 全新安装 33 条 SQL 全部成功；升级路径：原版 V5.5 老库 → update.php 自动迁移成功
- 注册 → 发放 cookie → 首页导航栏显示昵称 ✓
- 正确/错误密码登录、重复注册、非法用户名、短密码、两次密码不一致、无 CSRF token、被封禁账号 —— 各分支提示均正确
- 注册用户上传文件后 `pre_file.uid` 正确归属，「我的文件」可见
