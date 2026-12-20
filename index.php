<?php
/*
 * Arcle Pan（chat-pan）API 服务根页面
 *
 * 本程序已改造为纯 API 服务，不再提供用户 Web 界面：
 * - 文件访问（头像/聊天图/表白墙/朋友圈外链）：down.php/{hash}.{ext}
 * - 文件管理 API：api.php?action=upload|file_info|delete|list（X-Pan-Token 鉴权）
 * - 管理员后台：/admin/
 *
 * 接口文档见 /API.md（仓库根目录）。
 */
http_response_code(404);
@header('Content-Type: application/json; charset=UTF-8');
exit(json_encode([
	'code' => -4,
	'msg'  => '本服务为纯 API 服务，无 Web 页面。上传/查询接口：api.php?action=upload，文档见仓库 API.md',
]));
