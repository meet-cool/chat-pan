# 安全修复与 Bug 修复说明（2026-08-25）

本次修改只做 Bug 修复与安全加固，**不改变任何正常功能行为**。共修改 11 个文件，全部通过 `php -l` 语法校验。

## 1. 实际 Bug 修复

| 文件 | 问题 | 修复 |
|---|---|---|
| `api.php` L45 | 上传 API 来源域名白名单判断写错变量：`in_array($host, $url_arr)` 拿主机名跟 parse_url 的结果数组比较，导致白名单校验永远失效 | 改为正确的白名单变量 `$referers` |
| `admin/file-view.php` | `$title` 未定义就被输出（页面标题为空） | 输出前定义 `$title = '文件预览'` |
| `player.php` / `admin/file-view.php` | 播放非 m3u8/flv/f4v 视频时 `$plug` 未定义，产生 E_NOTICE 且 JS 里输出空值依赖报错抑制 | 输出前用 `isset($plug)?...:''` 兜底 |

## 2. XSS 修复

| 文件 | 问题 | 修复 |
|---|---|---|
| `includes/header.php` L55 | **存储型 XSS（最严重）**：OAuth 昵称原样存库、原样输出到所有页面的导航栏，攻击者通过恶意昵称可对全站访客注入脚本 | 输出时 `htmlspecialchars(..., ENT_QUOTES)` |
| `file.php` L11 | 反射型 XSS：`?hash=` 参数未做格式校验就回显到隐藏域/页面，属性逃逸即可执行脚本 | 增加 `/^[0-9a-z]{32}$/i` 哈希格式校验，非法值走原有"文件不存在"流程 |
| `index.php` L52 | 反射型 XSS：搜索关键词回显未转义（`strip_tags` 挡不住 HTML 属性逃逸） | 输出时 `htmlspecialchars` |
| `player.php`、`file.php`、`admin/file-view.php` | 文件名直接拼进 JS 单引号字符串（PHP<8.1 默认不转义单引号，文件名含 `'` 可逃逸执行脚本） | APlayer title、ckplayer video/plug 参数统一 ENT_QUOTES 转义 |
| `admin/ajax.php` userList | 后台用户列表由前端 JS 拼接 HTML 渲染，昵称/头像URL/第三方UID 原样返回，恶意注册用户可在管理员后台触发 XSS（打后台最危险） | 服务端返回 JSON 前对 `nickname`/`faceimg`/`openid` 做 htmlspecialchars |
| `admin/index.php` L122 | `$_SERVER['SERVER_SOFTWARE']` 未转义输出 | 加 `htmlspecialchars` |

## 3. SQL 注入面收窄

| 文件 | 问题 | 修复 |
|---|---|---|
| `index.php` L36-41 | 搜索关键词靠 `daddslashes` 转义后拼接进 LIKE（能挡住引号注入但仍是字符串拼接风格），且转义后的值被用于展示和 URL | 关键词改 PDO 参数绑定 `LIKE :kw`；URL 拼接改 `rawurlencode`；展示用原始值+htmlspecialchars |
| `includes/common.php` L70 | cookie token 解码出的 `$uid` 未强转 int 就参与后续 SQL（ajax.php 计数、上传入库等） | 解码后立即 `$uid = intval($uid)` |
| `login.php` L69 | 回调里 `$uid` 来自数据库但类型不确定即拼进 UPDATE | `(int)` 强转 |

## 4. 其他加固

- `down.php` / `file.php`：下载密码比较由松散 `!=` 改为严格 `!==`，消除 PHP 数字字符串魔法比较的边角风险。
- 所有改动均保持原有响应格式、页面行为不变。

## 遗留风险（本次未动，属于设计限制，建议知悉）

1. **管理员密码明文存库**（pre_config 表 admin_pwd 字段），改为 password_hash 需要迁移逻辑，超出本次"不改行为"的范围。
2. `functions.php get_curl()` 关闭了 SSL 证书校验（IP 归属地查询等外呼），开启可能在没有 CA 包的老环境失败。
3. 后台设置项保存为任意 k/v（仅管理员可用），设置值回显多为未转义输出，属管理员自伤面，风险低。
4. `real_ip()` 默认信任 X-Forwarded-For，可被伪造 IP 绕过每日上传限制；后台有 ip_type 设置可选 REMOTE_ADDR 规避。
5. `install/update.php` 无需登录即可访问（仅在版本号落后时才实际执行 SQL），建议部署后在 Nginx/Apache 屏蔽 /install 目录。
