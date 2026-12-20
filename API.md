# Arcle Pan API 文档

> 纯 API 文件存储/外链服务（chat-pan 改造版）。用户 Web 界面已移除，仅保留 admin 后台。
> 作为 Arcle 平台的头像 / 聊天图片 / 表白墙 / 朋友圈统一存储后端。

## 1. 鉴权

- 所有接口必须携带 Token：请求头 `X-Pan-Token: <TOKEN>` 或表单字段 `pan_token`（二选一）。
- Token 在 `admin/` 后台 → 系统设置 → 上传API设置 → 「生成/换」按钮生成，64 位十六进制，存于 `pre_config.api_token`。
- 换发新 Token 后旧 Token 立即失效，需同步更新 Arcle 侧 `thinkPHP/.env` 的 `PAN_API_TOKEN`。
- API 开关（`api_open`）关闭时，所有接口返回 `code=-4`。

## 2. 统一返回格式

```json
{ "code": 0, "msg": "上传成功！", "data": { "...": "..." } }
```

| code | 含义 |
|------|------|
| 0    | 成功 |
| -1   | 参数/校验失败 |
| -2   | Token 缺失或错误 |
| -4   | API 未开启 |

## 3. 接口列表

基础 URL：`{BASE}/api.php?action={action}`，BASE 为你的 Pan 域名。

### 3.1 上传 upload

- 方法：`POST`，`multipart/form-data`
- 参数：

| 字段 | 必填 | 说明 |
|------|------|------|
| file | 是 | 文件本体（multipart） |
| fid  | 否 | 归属文件夹 id |
| tag  | 否 | 标签（逗号分隔） |
| des  | 否 | 描述 |
| show | 否 | 是否首页显示，默认 1 |

- 行为：
  - 按文件 MD5 去重，命中已有记录返回 `data.exists=1` 及既有 `id/hash/downurl`；
  - `pre_file` 自动记账（hash 索引、非唯一，多文件可共享同一物理文件）；
  - 图片自动过绿网违禁检测（`green_check`），视频自动进待审核（`videoreview`）；
  - 黑名单扩展名/文件名直接拒绝（`type_block` / `name_block`）。
- 成功返回 `data`：

```json
{
  "exists": 0,
  "id": 12,
  "hash": "f1e807cb0d6ba52d71bdb02864e6bda8",
  "name": "avatar.jpg",
  "type": "jpg",
  "size": 58937,
  "downurl": "https://pan.example.com/down.php/f1e807cb0d6ba52d71bdb02864e6bda8.jpg"
}
```

- `downurl` 即文件外链，可直接作为头像、聊天图片、朋友圈图的 `<img src>`。

curl 示例：

```bash
curl -X POST -H "X-Pan-Token: <TOKEN>" -F "file=@avatar.jpg" \
  "{BASE}/api.php?action=upload"
```

### 3.2 查询 file_info

- 方法：`GET`
- 参数：`hash=<32位md5>` 或 `id=<file_id>`（二选一）
- 返回 `data`：`{id, hash, name, type, size, downurl}`；未找到时 `code=-1`。

```bash
curl -H "X-Pan-Token: <TOKEN>" "{BASE}/api.php?action=file_info&hash=f1e807cb..."
```

### 3.3 删除 delete

- 方法：`POST`，`application/x-www-form-urlencoded`
- 参数：`id=<file_id>` 或 `hash=<32位md5>`
- 行为：删除 `pre_file` 记录；**物理文件仅在最后一个引用删除后移除**（去重共享防护）。
- 返回：`{"code":0,"msg":"已删除"}`。

### 3.4 列表 list

- 方法：`GET`
- 参数：`fid=<folder_id>`、`kw=<关键词>`、`page=<页码>`（默认 1）、`pagesize=<每页>`（默认 20，最大 100）
- 返回：`data.list[]`（同 file_info 字段）+ `data.total`。

## 4. Arcle 侧接入

- thinkPHP 客户端：`app/common/service/FilePanService.php`（封装 upload / fileInfo / delete / list，统一返回 `['ok','url','data','error']`）。
- `.env` 配置：

```
PAN_API_BASE=https://pan.example.com
PAN_API_TOKEN=<64位hex>
PAN_API_TIMEOUT=60
```

- 服务端中转：前端上传 → thinkPHP 控制器收文件 → `FilePanService::upload()` → 存 `downurl` 入业务表。浏览器不直接访问 Pan。

## 5. 部署要点

见 `deploy/DEPLOY.md` 与 `deploy/nginx-pan.conf`（nginx + php-fpm 虚拟主机，PATH_INFO 外链）。

> 路由说明：Pan 侧已将所有请求重定向到 `index.php`（前置控制器），由它按原始路径分发到 `api.php` / `down.php`，URL 形式不变（`/api.php?action=`、`/down.php/{hash}.{ext}`）。对调用方透明。
