<?php
/*
 * Arcle Pan（chat-pan）API 服务前置入口
 *
 * 主机已把所有请求重定向到本文件（index.php），因此这里按
 * REQUEST_URI 的原始路径首段做分发，URL 形式保持不变：
 *
 * - /api.php?action=upload|file_info|delete|list  →  文件管理 API（X-Pan-Token 鉴权）
 * - /down.php/{hash}.{ext}[&pwd]                  →  外链文件访问（头像/聊天图/表白墙/朋友圈）
 * - / 或 /index.php                                →  服务自检信息（健康检查）
 * - 其余                                            →  404 JSON
 *
 * 接口文档见仓库根目录 API.md；对接说明见 Arcle docs/pan-api-对接文档.md。
 */

chdir(__DIR__);

$rawUri = $_SERVER['REQUEST_URI'] ?? '/';
// 去掉 query string，取路径部分并规整为 /xxx 形式
$path = '/' . ltrim(strtok($rawUri, '?'), '/');
if ($path === '') {
    $path = '/';
}
// 首段（/down.php/abc.jpg → down.php；/api.php → api.php）
$firstSegment = '';
$segArr = explode('/', trim($path, '/'));
if ($segArr !== ['']) {
    $firstSegment = $segArr[0] ?? '';
}

// 1) API 分发：/api.php
if ($firstSegment === 'api.php') {
    require __DIR__ . '/api.php';
    exit;
}

// 2) 外链分发：/down.php/{hash}.{ext}[&pwd]
//    down.php 依赖 $_SERVER['PATH_INFO']；重定向到 index.php 后服务器不会填，
//    这里用原始路径手动合成：取 /down.php/ 之后的部分（含 &pwd 后缀）。
if ($firstSegment === 'down.php') {
    $rest = '';
    $downMarker = '/down.php/';
    $pos = strpos($path, $downMarker);
    if ($pos !== false) {
        $rest = substr($path, $pos + strlen($downMarker));
    }
    // down.php 约定 PATH_INFO 形如 /{hash}.{ext}[&pwd]；空时给 '/' 让其走 404 兜底
    $_SERVER['PATH_INFO'] = $rest === '' ? '/' : '/' . $rest;
    require __DIR__ . '/down.php';
    exit;
}

// 3) 根路径 / index.php：服务自检（供 Arcle 侧健康检查使用）
if ($path === '/' || $firstSegment === 'index.php') {
    header('Content-Type: application/json; charset=UTF-8');
    exit(json_encode([
        'code'    => 0,
        'service' => 'pan-api',
        'msg'     => 'Arcle Pan API 服务运行中',
        'endpoints' => [
            'api_base' => '/api.php?action=upload|file_info|delete|list',
            'file_url' => '/down.php/{hash}.{ext}',
            'docs'     => '仓库根目录 API.md / Arcle docs/pan-api-对接文档.md',
        ],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

// 4) 兜底 404 JSON
http_response_code(404);
@header('Content-Type: application/json; charset=UTF-8');
exit(json_encode([
    'code' => -4,
    'msg'  => '未知路径：' . $path . '。本服务为纯 API 服务，上传/查询走 /api.php?action=...，外链走 /down.php/{hash}.{ext}',
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
