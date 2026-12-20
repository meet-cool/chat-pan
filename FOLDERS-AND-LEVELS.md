# 文件夹功能 & 三级用户体系 & 悬浮球样式修复

## 一、悬浮球 UI Bug 修复

**问题根因**：此前悬浮球面板的样式是在 JS 运行时注入 `<style>` 标签，部分环境下会失效，导致面板 DOM（"把文件拖到页面任意位置即可上传"文字和"选择文件"按钮）裸露在页面底部。

**修复**：样式独立为 `assets/css/dragupload.css`，由 footer 用 `<link>` 同步加载，不再依赖 JS 注入；同时移除了 `inset` 等老浏览器不兼容写法，整个模块初始化包上 try/catch 保证永不影响页面本身。

## 二、文件夹功能

- 数据库新增 `pre_folder` 表（fid/name/pid/uid/addtime），`pre_file` 新增 `fid` 字段+索引；数据库版本 1002 → **1003**，老库访问任意页面按提示进 `/install/update.php` 一步完成迁移
- **目录树由管理员维护**：
  - 后台「文件管理」页新增文件夹工具栏：所在文件夹筛选、新建子文件夹（支持嵌套）、重命名、删除当前（仅空文件夹可删）、**批量移动选中文件**到指定文件夹
  - 文件列表新增「所属文件夹」列
- **用户侧**：
  - 上传页与右下角悬浮球面板均有「上传到文件夹」下拉（带层级缩进），**默认根目录**
  - 首页文件列表新增「所属文件夹」列，点击文件夹名可筛选浏览（`?fid=N`）
  - 上传协议：`pre_upload` 新增 `fid` 参数，服务端校验存在性，无效 fid 自动回落根目录；`api.php` 开放接口同步支持
- 前台接口：`ajax.php?act=folder_list`（公开）/ `folder_create` / `folder_delete`（见下方权限）

## 三、三级用户体系

| 等级 | level | 权限 |
|---|---|---|
| 普通 | 0 | 默认权限 |
| 高级 | 1 | 无每日上传限额、无类型/关键词屏蔽、视频免审（原有特权保留） |
| **管理员级** | 2 | 高级全部能力 + **前台创建文件夹 / 删除自己创建的空文件夹** |

- 后台「用户管理」权限下拉升级为三档（0_普通 / 1_高级 / 2_管理员）
- 设置页账号信息卡显示对应等级，管理员级附操作提示
- 注意：此处的「管理员级」是**用户等级**，不等于站点后台管理员（后台仍仅 admin 账号可登录）

## 改动文件

| 文件 | 说明 |
|---|---|
| `assets/css/dragupload.css` | 新增：悬浮球全部样式（外链加载） |
| `assets/js/dragupload.js` | 移除运行时样式注入；面板加文件夹选择器；pre_upload 带 fid |
| `assets/js/uploadnew.js` + `upload.php` | 主上传页支持选择目标文件夹（服务端渲染下拉） |
| `ajax.php` | folder_list/folder_create/folder_delete 接口；上传链路全量携带 fid |
| `api.php` | 开放上传 API 支持 fid |
| `index.php` | 列表 JOIN 文件夹显示所属目录 + fid 筛选 |
| `admin/ajax_file.php` | fileList 支持 fid 过滤并返回 folder_name；folderList/addFolder/renameFolder/delFolder/moveFile |
| `admin/file.php` | 文件夹工具栏 UI 与交互逻辑、所属文件夹列 |
| `admin/user.php` | 三级权限下拉与展示 |
| `setting.php` | 等级显示与管理员级提示 |
| `includes/functions.php` | render_folder_options() 下拉渲染函数 |
| `includes/common.php` / `install/*` | DB_VERSION 1003 及建表迁移 |

## 已实测（MySQL 5.5.29 + PHP 8.0 + curl 端到端）

- 全新安装 35 条 SQL 零失败；原版 V5.5 老库 → update.php 一次升到 1003（含 1002 的用户系统变更）
- 管理员后台创建「图片库」及子目录「头像」→ 前台 folder_list 可见树形结构
- 游客拖拽协议上传至子文件夹 fid=2 成功入库；非法 fid=999 自动回落根目录
- 首页 `?fid=2` 筛选命中、所属文件夹单元格正确显示；后台 fileList 过滤与 folder_name 字段正常
- 普通(level0)建夹被拒 → 升为管理员级后可在自己名下建夹（嵌套到他人目录下亦可）；删除他人文件夹被拒、删除自己空文件夹成功；非空(含子目录)删除被拦截
- 批量移动文件到根目录成功；移动后首页正确显示「根目录」
