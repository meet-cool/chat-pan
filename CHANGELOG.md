# CHANGELOG

### 安全加固（P0/P1 修复轮，数据库版本保持 1005）

> 依据多智能体团队审查报告（`REVIEW-REPORT.md`）修复。本轮全部为代码层加固，无 `pre_file`/`pre_config` 结构变更，老库无需升级。

**P0 阻断项（全部完成并验证）**

1. **后台管理员凭据改为严格比较（`hash_equals`）**：`admin/login.php` 与 `admin/set.php` 原用 `==`/`!=` 松散比较，默认口令 `123456` 可被 `123456.0`、`123456e` 等数字字符串等价物绕过。已改为 `hash_equals()` 恒时比较，`123456.0` 探测实测被拒。
2. **后台登录加 CSRF 防护 + IP 维度限流**：登录表单新增 `logincsrf` 会话令牌（提交即作废）+ `checkRefererHost()` 双校验；新增按客户端 IP 的失败计数（15 分钟窗口累计 20 次即锁定 15 分钟），旧 `pass_error` 会话级闸门会提前短路导致 IP 计数永不触顶，已移除。
3. **`syskey` 自愈播种**：`common.php` 在 `pre_config` 缺失 `syskey` 时自动用 `random_bytes` 生成 32 位十六进制并回写，避免空密钥让全站会话签名退化为已知值。
4. **后台首页 JSONP 注入（`admin/index.php`）**：升级检查改用 `https://` 且响应只走 `.text()` 纯文本渲染（限长），不再 `.html()` 渲染第三方返回，堵住远程脚本注入后台。
5. **`ajax_file.php` 操作接口 SQL 注入 + 越权删除**：`checkbox[]` 每个元素 `intval` 归一（注入载荷实测被中和），删除前先 `exists()` 再 `delete()`，失败保留库记录避免云孤儿对象；`folderList` 输出服务端转义，`addFolder`/`renameFolder`/前台 `folder_create` 统一走 `sanitize_folder_name()` 剥离引号/尖括号，防存储型后台 XSS（`a"b` 实测存为 `ab`）。

**P1 高优先（全部完成）**

6. **`AliyunGreen.php` 两处笔误**：`self::maxRetryNumber`（缺 `$`，PHP8 下 5xx 重试直接抛 `Error`）→ `self::$maxRetryNumber`；`$request->composeUrl()`（`$request` 未定义）→ `$this->composeUrl()`。调用方 `checkImage_aliyun` 的 `print_r($e)` 会把堆栈打进 JSON 响应，改为 `catch (\Throwable)` + 仅写日志；`checkImage_qcloud` 同步补异常兜底与 null 取键防护。
7. **`install/update.php` 加固**：`file_get_contents('update.sql')` 改 `__DIR__` 定位并在读取失败时终止（不再静默跳过 DDL）；版本读取修掉「条件里 `fetchColumn()` 消费行、body 再取返回 false」导致 version 恒为 0 的缺陷；版本号只在全部 DDL 成功后提升（各步 DDL 带 `SHOW` 守卫，失败可安全幂等重跑）；新增管理员鉴权（有效 `admin_token` cookie 或页面内管理员账号登录双通道，未登录不得触发 DDL，账号登录限流冷却）。
8. **云存储驱动异常面拓宽 + 中转下载流式化**：`Oss`/`Qcloud`/`Obs` 的 `catch` 由具体 SDK 异常拓宽为 `\Exception`（SDK 经 `__call`/transformer 重抛的是 Guzzle 传输异常，原写法漏接）；`Oss`/`Qcloud` 的 `downfile` 由「整个对象载入内存再 echo」改为「临时文件落盘 + `readfile` 流式 + `unlink`」，避免大文件在低 `memory_limit` 下 Fatal。
9. **后台设置保存加键白名单**：`admin/ajax.php?act=set` 原先对 `$_POST` 全量 `saveSetting`，任意 `pre_config` 键（`syskey`/`version` 等敏感键）可被经设置页改写（config poisoning）。现按白名单放行，敏感键实测拒写、合法键与数组键正常保存。
10. **用户封禁/解封状态残留**：`login.php` OAuth 回调对当前启用（`enable==1`）的账号 `unset($_SESSION['user_block'])`，管理员解封后旧会话标记不再把用户重新封禁（完整「登录→封禁→残留→解封→再登录」链路实测通过）。

**附带加固**

11. 全站 CSRF 令牌由 `md5(mt_rand.time)` 升级为 `bin2hex(random_bytes(16))`（保持 32 位十六进制，前端正则兼容）；`admin_token` cookie 加 `HttpOnly`+`Secure` 标志；`api.php` 上传返回链接改用 `has_file_pwd()` 判定，密码为 `0` 不再误拼进链接。

测试：全部改动文件通过 `php -l`；`syskey` 自愈、后台登录（松散绕过拒绝 / CSRF / IP 锁定）、`update.php`（未认证拒绝 / 错误凭据 / 1003→1005 幂等 / 敏感键拒写）、文件夹名净化与 SQL 注入中和、删除对称（正常 / 孤儿 / 单删）、OAuth 封禁解封链路均在独立测试库实测通过。测试夹具与临时库已清理，生产 `pan` 库未受影响。

### DB 1005（前端交互优化 + 文件标签/备注）

**文件夹交互**

1. **首页新增面包屑导航**：`首页 / 根目录 / 父目录 / 当前目录`，每级可点击跳转，并提供「上一级」按钮；切换目录时保留关键字与标签筛选条件
2. **首页新增子文件夹卡片**：进入目录后可直观看到下级文件夹及其文件数，直接点击下钻，层级一目了然
3. **统一文件夹树实现**：新增 `get_folder_map()` / `build_folder_tree()` / `get_folder_breadcrumb()`，替换此前 `index.php`、`dragupload.js`、`admin/file.php` 三处各写一套且逻辑不一致的树构建代码（后台那份还是 O(n) 遍历找父节点）
4. **面包屑与目录树防环**：父级数据异常成环或自引用时安全截断，不会死循环或错乱
5. **上传页与悬浮球目录联动**：从列表页 `?fid=N` 进入上传页会自动选中该文件夹；悬浮球每次展开都刷新目录树，新建文件夹无需刷新页面
6. **新增 `folder_tree` 接口**：前台导航、面包屑、树形下拉共用同一份树数据

**文件标签与备注**

7. **文件支持标签与备注描述**：`pre_file` 新增 `tag`（多标签）与 `des`（备注）字段
8. **文件详情页新增「标签与备注」页签**：文件所有者可编辑保存（支持 Ctrl+Enter 快捷保存），其他访客只读查看
9. **首页新增标签列**：标签以彩色药丸展示，点击即按标签筛选；顶部提供标签筛选栏（含文件计数）
10. **标签筛选防子串误命中**：采用逗号包边精确匹配，搜「常」不会命中「常用」
11. **上传时可直接填写标签与备注**：上传页与右下角悬浮球面板均支持，标签自动去重、全角逗号归一、限制 8 个且单个不超过 20 字
12. **开放接口 `api.php` 同步支持** `tag` / `des` 参数
13. **新增权限函数 `can_edit_file()`**：标签与备注仅文件所有者（登录用户或 7 天内的游客上传）或后台管理员可编辑
14. **新增 `save_file_note` / `file_tags` 接口**，均校验 CSRF 与 Referer

数据库版本 1004 → 1005，老库访问任意页面按提示进 `/install/update.php` 完成迁移。

### DB 1004（性能优化与关键 Bug 修复）

1. **修复文件密码可被绕过（安全）**：`view.php` 此前完全不校验文件密码，知道 hash 即可直接预览/播放受密码保护的文件，而 `down.php` 却有校验。现已统一校验，并同步透传密码给所有内嵌调用方（`file.php`、`player.php`、`admin/file-view.php`、`admin/ajax_file.php`）以及图片违规检测回调 `checkImage()`
2. **修复密码为 `0` 的文件被误判为无密码**：原判断 `$row['pwd'] != null` 与 `empty()` 都会把 `0` 当成「未设置密码」。新增 `has_file_pwd()` 统一判定
3. **修复删除文件产生孤儿记录**：`ajax.php` 原先丢弃 `$stor->delete()` 返回值，存储删除失败仍删库记录，导致文件无法再清理；现改为存储层失败即中止，文件已不存在时允许直接清理记录
4. **首页列表每页少一次 COUNT 查询**：`index.php` 的分页/统计代码块完整重复了两遍，已去重
5. **每次请求少扫一次 `pre_config`**：`common.php` 原先先为安装检测查一次、再为载入配置查一次，现合并为一次查询
6. **新增 `pre_file` 三个复合索引**：覆盖首页列表（`hide_id`）、登录用户每日上传限额（`uid_addtime`）、游客每日上传限额（`ip_addtime`）。MySQL 5.5 + 20 万行实测，限额统计由全表扫描降为覆盖索引扫描
7. **分块合并改用 `stream_copy_to_stream`**：替代 `fread`/`fwrite` 逐块拷贝
8. **`type_to_icon` 映射表只构建一次**：原先每调用一次都要重新 `array_merge` 十一个数组并做多次 `in_array`；同时缓存 `is_view`/`get_view_type` 的配置解析结果
9. **`down.php` 补齐防护**：`PATH_INFO` 缺失时不再产生未定义变量，并新增 hash 格式校验
10. **`index.php` 游客文件列表查询补 `intval`**，与项目内其他 `fileids` 用法保持一致

数据库版本 1003 → 1004，老库访问任意页面按提示进 `/install/update.php` 完成迁移。

### V5.5

1. 后台支持批量封禁解封
2. 优化后台加载图片速度
3. 修复部分云存储下载中文名乱码

### V5.4

1. 修复一个高危漏洞
2. 修复后台文件搜索等问题

### V5.3

1. 新增用户系统，登录用户可保留上传记录
2. 默认使用分块上传，解决大文件上传失败问题
3. 上传前计算文件hash，支持极速秒传，新增文件完整性校验
4. 云存储支持直接对接接口上传，无需本机中转，上传速度更快
5. 云存储支持直接链接下载模式，下载速度更快
6. 文件下载新增断点续传功能，视频播放可拖拽
7. 新增文件搜索功能
8. 增加七牛云存储
9. 优化文件预览等页面样式

### V5.2

1. 增加又拍云和华为云OBS存储
2. 修复二维码显示
3. 增加上传API接口

### V5.1

1. 增加腾讯云COS存储
2. 修复SAE兼容性问题
3. 修复其他多个问题

### V5.0

1. 全新界面，电脑手机自适应
2. 视频播放器改用ckplayer，音乐播放器改用APlayer
3. 全新的文件类型小图标
4. 支持开启视频文件人工审核
5. 新增阿里云图片违规检测API
6. 所有网站设置均可在后台修改
7. 支持自定义本地存储路径
8. 新增对接阿里云OSS存储
