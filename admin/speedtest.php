<?php
/**
 * 测速API - 提供测速文件信息和下载测速数据
 */
define('IN_ADMIN', true);
include("../includes/common.php");
if($islogin==1){}else exit("<script language='javascript'>window.location.href='./login.php';</script>");

$act = isset($_GET['act']) ? daddslashes($_GET['act']) : null;
@header('Content-Type: application/json; charset=UTF-8');

switch($act){
case 'getInfo':
    // 返回测速配置信息
    $result = [
        'code' => 0,
        'siteurl' => $siteurl,
        'test_chunk_size' => 102400, // 100KB 测试块
        'test_chunks' => 5, // 测试5个块
        'storage' => $conf['storage']
    ];
    exit(json_encode($result));
break;
case 'download':
    // 直接输出测速数据（小文件，无缓存）
    header('Content-Type: application/octet-stream');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('X-Accel-Buffering: no');
    
    $size = isset($_GET['size']) ? intval($_GET['size']) : 102400;
    if($size <= 0 || $size > 5242880) $size = 102400; // 最大5MB
    
    // 生成随机数据
    $data = random_bytes(min($size, 102400)); // 每次100KB
    echo $data;
    flush();
    exit;
break;
default:
    exit('{"code":-1,"msg":"No Act"}');
break;
}
