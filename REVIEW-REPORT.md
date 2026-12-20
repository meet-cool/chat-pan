# 彩虹外链网盘 · 多智能体团队审查报告

- 日期：2026-11-21
- 团队：sec-review（后端安全）/ fe-review（前端交互）/ db-review（数据层与存储）/ qa-review（代码质量）+ lead（根代理交叉验证）
- 方法：四域并行只读审计 → lead 对全部 Critical/High 逐一到源码核验（标 ✅ = 亲测确认）→ 去重合并
- 环境：PHP 8.0.2 NTS / MySQL 5.5.29（127.0.0.1，pan 库 v1003 空表实测）
- 结论：前台主链路（密码校验/CSRF/分片上传/删除）经 1004/1005 两轮加固已较扎实；**薄弱面集中在后台、安装环节与云存储驱动的错误传播**。P0 全部修复前不建议上云存储生产环境。

---

## P0 — 上线前必修（5 项，均已核验）

### P0-1 默认部署即失守：syskey 缺失 + 默认口令 + PHP7 松散比较 ✅
- `pan` 库 pre_config **无 syskey 行**（MySQL 实测）→ `common.php:43` `define('SYS_KEY', $conf['syskey'])` 为 null → `authcode()`（functions.php:109-148）密钥材料由 `md5('')` 派生，**可离线复现**；token 结构 `user\tsid\texpire`，`sid=md5(admin_user.admin_pwd.'!@#%!s!0')`，而 `admin/123456` 是 install.sql:9-10 的播种值（安装页 admin/index.php:229 还明文提示）
- [admin/login.php:22](admin/login.php#L22) `$user==$conf['admin_user'] && $pass==$conf['admin_pwd']`：PHP7 下 `"123456.0"=="123456"`、`"0123456"=="123456"`、`"123456e0"=="123456"` 均为真
- 叠加：验证码因 [admin/login.php:7](admin/login.php#L7) `!file_exists('code.php')` 恒关闭（admin/ 下无 code.php，实测）
- **后果**：默认配置站点（PHP7）任何人 POST `user=admin&pass=123456.0` 即获 30 天 admin_token；PHP8 站点可离线伪造任意合法 admin/user token
- **修复**：common.php 中 syskey 缺失时用 `random_bytes(16)` 生成并落库；install.sql 直接播种；登录比较改 `hash_equals`；首次安装强制改默认口令

### P0-2 AliyunGreen 重试逻辑 PHP8 必现 Fatal ✅
- [includes/lib/AliyunGreen.php:148](includes/lib/AliyunGreen.php#L148) `self::maxRetryNumber` 漏 `$`（PHP8 未定义常量抛 **Error** 而非 Exception）；L149 `$request->composeUrl()` 的 `$request` 未定义
- 正常 200 响应短路不触发；**阿里云 5xx 时**：`checkImage_aliyun`（functions.php:510）只 `catch (Exception)` 捕不到 Error → 穿透到 ajax.php/api.php 上传请求整体 500，且 `print_r($e)` 把异常体打进 JSON（破坏前端解析+信息泄漏）
- **修复**：`self::$maxRetryNumber`、`$this->composeUrl()`、调用方 `catch (\Throwable)`、异常详情只进 writeLog

### P0-3 后台批量操作 SQL 注入（管理员会话可达）✅
- [admin/ajax_file.php:90,98,100,102,104](admin/ajax_file.php#L98)：`$checkbox=$_POST['checkbox']` 未逐项 intval，`foreach` 原样拼入 `select/DELETE/UPDATE ... where id='$id'`；`checkbox[]=1' AND SLEEP(5)-- ` 即注入（无堆叠）
- 前置：持有 admin_token（无 HttpOnly）+ 同 host Referer
- **修复**：`$id=intval($id)` 或参数绑定；顺带修 L99 `$hash` 为 false 时仍调 `$stor->delete(false)`

### P0-4 后台首页 JSONP 远程 HTML 注入 ✅
- [admin/index.php:160-166](admin/index.php#L160)：每次加载向 `//auth.cccyun.cc/app/pan.php?ver=1532` 发 JSONP，第三方响应 `$("#checkupdate").html(data.msg)` **原样渲染进 /admin/ 源**
- 端点被投毒或 http 站点下 MITM（协议相对地址随宿主降级）→ 后台 JS 执行 → 读走无 HttpOnly 的 30 天 admin_token
- **修复**：`.text()` + 固定 https，最好移除该外部依赖

### P0-5 文件夹名存储型后台 XSS（level≥2 用户可植入）✅
- 注入口：`ajax.php:363-380` `folder_create` 与 `admin/ajax_file.php:142-157` `addFolder` 仅 `strip_tags`，双引号/事件属性保留
- 汇聚点：[admin/file.php:395-396](admin/file.php#L395) `html += '<option value="'+fid+'">'+prefix+f.name+'</option>'` 未转义（`folderList` 接口 [admin/ajax_file.php:138](admin/ajax_file.php#L138) 原样返回 DB 值；对比 admin/ajax.php:70-72 userList 已转义）
- 攻击链：建夹 `x" onmouseover="alert(1)` → 管理员打开文件管理页 → /admin/ 源 DOM XSS → 读 admin_token → 完整后台
- 前台侧安全（functions.php render_folder_options / dragupload.js esc 均已转义）
- **修复**：folderList 返回前 htmlspecialchars（与 userList 一致）+ 入库前拒绝引号字符

---

## P1 — 高优先（8 项）

| # | 发现 | 位置 | 核验 |
|---|---|---|---|
| P1-1 | **`user_block` 旧标记把已解封用户再次封禁**（纯逻辑 bug 可复现）：被禁用户访问置 `$_SESSION['user_block']=true`；管理员后台解封后，用户再走 OAuth 登录 → [login.php:141-142](login.php#L141-L142) 读到旧标记执行 `UPDATE pre_user SET enable=0` | grep 全项目 `user_block` 仅 3 处，无任何 unset ✅ | 登录成功路径前 `unset`；common.php:82 置位前先清旧值 |
| P1-2 | **update.php 升级链四处硬伤**：① `file_get_contents('update.sql')` 相对 CWD（非 install/ 目录运行时 1001 全 DDL 静默跳过但 version 照升=断档）；② L48 `fetchColumn()` 无 null 保护（pre_config 不存在时 Fatal）；③ `$errorMsg` 累计后**从不输出**，成败都提示"升级完成"并跳转，重跑时 REPLACE 覆盖管理员已改值；④ 无鉴权，未认证可触发 DDL | [install/update.php:42,48,90-101](install/update.php#L42) ✅ | `__DIR__` 路径 + 读取失败即止；`$error>0` 输出错误且不升 version；加登录校验 |
| P1-3 | **后台删除不对称（云孤儿对象）**：[delFile:83](admin/ajax_file.php#L83) `$result=$stor->delete(...)` 返回值丢弃、[operation:99](admin/ajax_file.php#L99) 批量删除同样吞错 → 云桶删除失败仍删 DB 记录，孤儿对象无法再清理且持续计费（前台 ajax.php:264-268 已按 1004 修复，后台漏改） | ✅ | 复用前台「先 exists 预检，失败即中止」逻辑 |
| P1-4 | **install/index.php 无鉴权库劫持/数据破坏**（install.lock 缺失窗口）：step=3 未认证攻击者可把 ../config.php 的 DB 指向自己的库，step=4 对其执行 install.sql（含 `DROP TABLE`）→ 受害者站点整体跑在攻击者数据库上（syskey/admin 口令被攻击者掌控=完整接管）；L46-55 POST 值不转义拼入 config.php 源码（有连接测试前置约束，可利用性待验证） | [install/index.php:9-11,31-55,79,98-116](install/index.php#L31) ✅ | 部署完成即删/屏蔽 /install；安装加密钥；config 值做转义；install.sql 去无条件 DROP |
| P1-5 | **OSS/Qcloud 驱动只接 SDK 业务异常，传输层异常逃逸 → 网络抖动即整站 500**：[Oss.php:29,39,53,64](includes/lib/Oss.php#L29) 只 `catch(\OSS\Core\OssException)`，cURL 层 `RequestCore_Exception` 逃逸；[Qcloud.php:37,46,62...](includes/lib/Qcloud.php#L37) 只 catch `ServiceResponseException`，且 vendored COS SDK `Client.php:310-316` 会 `throw $e->getPrevious()` 解包重抛 Guzzle 传输异常 | ✅ | 两驱动统一 `catch (\Exception)` 写 errmsg |
| P1-6 | **云"网站中转"下载整文件进 PHP 内存**：Oss.php:51 `echo $this->ossClient->getObject(...)` 返回全量字符串；Qcloud.php:60 `echo` PSR-7 流触发 `__toString()` 全量读入；1GB 文件 + 低 memory_limit = Fatal。Obs/Qiniu/Upyun 均 `read(102400)` 流式，唯二例外；触发条件 `downfile_type!=1`（默认） | [Oss.php:51](includes/lib/Oss.php#L51)、[Qcloud.php:60](includes/lib/Qcloud.php#L60) ✅ | COS 用 SDK `SaveAs`+`readfile`；OSS 分段/流式 |
| P1-7 | **配置污染（config poisoning）**：[admin/ajax.php:30-32](admin/ajax.php#L30) `act=set` 遍历 `$_POST` 任意键 `saveSetting`，可写 `syskey`（置空即触发 P0-1 级风险）、`version`（卡死/绕过升级门）、`admin_pwd` | ✅ | 按 set.php/set_stor.php 合法字段建白名单 |
| P1-8 | **admin login 无 CSRF + 防爆破可重置**：登录 POST 无 token、无 `checkRefererHost()`（后台其余 AJAX 都有）→ login-CSRF；`pass_error` 按会话计数，新标签页即清零 | [admin/login.php:10-33](admin/login.php#L10) ✅ | 加 session token + referer；IP 维度锁定/递增延迟 |

---

## P2 — Medium（择要）

**开放接口 api.php**（api_open=1 时）
- 无 `upload_size`/`upload_limit` 校验（对比 ajax.php:63-77）；referer 白名单仅比对 host 且白名单为空则整段跳过 → 无认证无限制上传
- `backurl` 未转义反射进 form `action`（api.php:18,26）；jsonp `callback` 任意串拼进 JS 响应体（api.php:12-14，限 `^[A-Za-z_$][\w$.]*$`）
- 成功分支 `!empty($pwd)` 漏密码"0"（[api.php:118](api.php#L118)，1004 修复的漏网分支；L87 exists 分支已用 has_file_pwd）✅
- API 文件 INSERT 不写 `uid` 列 → 无主文件，"我的文件"不可见

**CSRF 体系（前端，四域独立报出，同根因）**
- 弱熵 token `md5(mt_rand(0,999).time())`（footer.php:2、upload.php:7、file.php:8、setting.php:12、login.php:152）≈10bit/秒
- 四页面**每次加载无条件轮换** + ajax.php 上传成功即 `unset` + uploadnew.js:30 一次性捕获 → 悬浮球自愈刷新后主上传链路**必现** CSRF 失败（无重试）
- 上传页 Ctrl+V 粘贴触发**两条并行上传链**（球 + Vue，均挂 document paste 且无互斥）互踩 `$_SESSION['upload']`
- `panSyncFolderToUpload` 程序化赋值 select 不派发 change → 球 `state.folderId` 失步，**静默传错文件夹**（1005 引入）
- 球分片路径 CSRF 重试无次数上限（dragupload.js:408-410），refreshToken 失败时自激循环

**残留与资源**
- `.part` 分片残留：合并失败只删 `.parttmp`、越界 chunk 号（ajax.php:126 无 1≤chunk≤chunks 校验）落盘垃圾、中断上传分片永留 sys temp dir，无清理任务
- `gonggao` 公告未转义拼进 JS 字符串（[index.php:268](index.php#L268)）+ `tongji` 原样 echo（footer.php:15）→ 后台配置存储型 XSS 通道；修复用 `json_encode(…, JSON_HEX_TAG|JSON_HEX_QUOTE)`
- `$_SESSION['fileids']` 无上限追加（ajax.php:194/246），写入端应按消费端 cap=60
- localStorage 历史 `rec.hash` 裸拼进 innerHTML href（dragupload.js:538，self-XSS 向量）
- 云直传 `complete_upload` 无完整性复核（仅 exists，恶意客户端可顶替内容；设计取舍需文档化）

**索引缺口（EXPLAIN 实测）**
- `pre_file.tag` 无索引：首页每次加载 `SELECT DISTINCT tag LIMIT 500` 全表扫 + `file_tags` 接口无 LIMIT
- `addtime` 无单列索引：后台 getcount 今日/昨日统计全索引扫
- `pre_folder` 无 `UNIQUE(pid,name)`：建夹防重靠先查后插，并发可重名
- 现网 pan 库（v1003）缺 1004 索引与 1005 字段，处于"必须升级"状态

**配置键不匹配（MySQL 实测 pan 库）**
- 播种 `iptype`（install.sql:15，死键无代码引用），代码读 `ip_type`（common.php:58）→ 新装站恒 `real_ip(0)` 信任 X-Forwarded-For：游客日限额与 IP 黑名单可轮换 XFF 头绕过 ✅
- `syskey` 未播种（仅安装向导补）；`upload_limit`/`forcelogin`/`videoreview`/`api_open`/`uploadfile_type`/`downfile_type`/`storagename` 等 20+ 键未播种，null 默认行为多为"放行"（完整差集表见 db-review 报告）

**后台端点与杂项**
- `admin/down.php:7`/`admin/view.php:7` 无 PATH_INFO 兜底、无 hash 正则（根版 1004 已补，后台双生体漏改）；admin/view.php:13 `$pwd` 死变量；被冻结文件原样输出（根版会出 block.gif）
- 后台 `userList` `SELECT *` 把 bcrypt `password` 哈希回传管理端 JS（admin/ajax.php:66-73）
- `saveUserInfo` level 无范围校验（可写 99/-3）；`saveFileInfo` type 无白名单可污染 MIME 路由
- 后台建夹 `uid` 取前台 user_token 的 uid（admin/ajax_file.php:154）→ 后台建的夹前台 level-2 永远删不掉
- 前台"下载测速"指向不存在的根 `speedtest.php`（[setting.php:253](setting.php#L253) ✅，404 死链）
- 后台仪表盘每页 3 次同步外呼 whois.pconline.com.cn（admin/ajax.php:37-39）
- `down.php` 30 天强缓存：文件改密/封禁后客户端缓存副本最长 30 天免密可达
- 二维码 URL 携带文件密码进第三方 api.qrserver.com（file.php:28-29,288）
- `file.php` 音频 `url:'<?= $viewurl_all ?>'` JS 单引号串内未转义（依赖密码字符集白名单的隐式契约）
- IN_ADMIN return 分支副作用不一致：blackip 拉黑 IP 能进后台首页/设置，却打不开文件管理页 403
- PdoHelper：`ERRMODE_SILENT`+`sql_mode=''` 双静默（非法日期/截带病通过）；`insert/update` 空串转 NULL 潜伏陷阱；`exec` 返回值语义分裂（bool/int）；`__get` 暴露 `$db` 句柄
- Local 驱动：downfile range=false 取 `[0]` 偏移（PHP8 下仅输出 1 字节，当前调用链未触发）；savefile `rename` 跨盘 EXDEV（Windows 多盘）
- 出站 HTTPS 全关证书校验（functions.php:6-7、AliyunGreen:35-36、QcloudGreen:84-85）→ MITM 面
- `get_file_ext` 无扩展名时 `$ext` 未定义（PHP8 被 error_reporting 掩盖）
- `update.php:27` `set names utf8` vs 新库 utf8mb4：老库 emoji 入库报错（待验证老库字符集）
- `pre_file.ip varchar(15)`：IPv6 截断

## P3 — Low/Info（择要）

- 行内标签链接不保留 kw 搜索词（与面包屑/卡片/标签栏三种入口行为分裂）
- LIKE 未转义 `% _` 通配符；多标签筛选语义与用户直觉（"同时含 a 和 b"）不符
- 超限失败项 startTs=0 → 汇总"累计用时"显示 53 年
- 云直传 XHR 无 timeout，队列可被卡死
- `down.php` 密码重定向 JS 无 encodeURIComponent（view.php 有），风格不一
- `checkImage` 拼 `…ext&pwd?greencheck=1` 依赖"第一个 ? 才分界"的巧合；绿审在直链下载模式下可能静默失效（阿里云是否跟随 302 待验证）
- 10 年签名 URL（Oss/Qcloud/Obs），AK 泄露无吊销手段
- `install/index.php:199` 用 `SELECT * FROM pre_config` 判安装状态，DDL 无 SELECT 权限账号会误判 → 强制全新安装 DROP 全表
- admin/head.php:14-15 jQuery 相对 /admin/ 解析 404（后台断链，待部署验证）；`ini_get('safe_mode')` 恒非线程安全分支
- 登录锁定文案"请刷新页面"实际无效（刷新不清 session 计数）
- 文档偏差：CHANGELOG 1005 声称统一文件夹树但 admin/file.php:394 仍是自带 O(n·depth) 实现；api.php:118 未随 1004 收敛；USER-AUTH 锁定文案与机制矛盾；DRAGUPLOAD-SETTINGS 与 FOLDERS-AND-LEVELS 对悬浮球样式归属冲突

## 死代码/残留清单（可一次清理）

| 路径 | 证据 |
|---|---|
| `includes/lib/Cache.php` | 全项目零引用（common.php 已改直查） |
| `functions.php` `flatten_folder_tree` / `getAllSetting` / `getSetting` / `checkmobile` / `random` | grep 仅自身或 install 本地同名函数 |
| `PdoHelper.php` `$sqlPrefix` / `dealPrefix` / `__get` / `getCount` | 空实现或零调用 |
| 根目录 `pan-main.zip`（1.4MB） | Web 目录内可被直接下载 |
| `file/12e4…` `file/b4a5…` `file/fa06…` | 集成测试残留（内容已确认） |
| `logs/`（access.log/error.log/nginx.pid）`temp/`（5 个 nginx 临时目录）`uploads/` | 无代码引用的部署残留 |
| `includes/360safe/` | 360 网站卫士自动生成件，无引用 |
| `admin/view.php:13` / `admin/down.php:13` `$pwd` | 解析后从未使用 |

## 已确认无明显问题（交叉核验通过）

- down/view 的 PATH_INFO 解析 + hash 正则 + `has_file_pwd` 严格判密（密码"0"亦受保护）
- `downfile_type=1` 云直链跳转发生在密码校验之后，无旁路
- 前台 pre_file 全部查找 PDO 参数绑定；index.php 搜索已绑定
- ajax.php 全部写操作 act 均校验 csrf_token + 入口 checkRefererHost
- 前台 deleteFile 已校验存储删除返回值（1004 修复现状正确）
- admin userList 输出侧 nickname/faceimg/openid 已转义
- 分片文件名 hash 双正则防路径穿越；合并已 stream_copy_to_stream
- pre_file 索引（hide_id/uid_addtime/ip_addtime/fid）与 DB 1004/1005 升级链幂等现状正确
- install.lock 双保险机制本身有效（缺 lock 全站停机 + 有 lock 拒装）

## 修复优先级路线图

1. **P0 全部**（约半天）：syskey 自举 + hash_equals + AliyunGreen 两处笔误 + 后台 SQLi + JSONP 收敛 + 文件夹名转义
2. **P1 前四项**（低风险高收益）：user_block unset、update.php 四硬伤、后台删除对称、屏蔽 /install
3. **P1 后四项 + CSRF 重构**：云驱动 catch 统一（\Exception + 流式/落盘）、配置白名单、登录 CSRF、token 换 `random_bytes` + "空才生成" + 前端统一 meta 读取、粘贴互斥、panSync 补 dispatchEvent
4. **P2 批量**：api.php 限额/转义/pwd'0'/uid、iptype→ip_type、.part 清理 + chunk 范围校验、索引（tag/addtime/UNIQUE(pid,name)）、gonggao、fileids cap、后台端点补防护
5. **P3 + 死代码清理**：随下一轮迭代
