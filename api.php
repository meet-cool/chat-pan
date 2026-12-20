<?php
/*
 * Arcle Pan（chat-pan）API 服务 — 静态 Token 鉴权 JSON API
 *
 * 定位：供 Arcle 主站 thinkPHP 后端服务端中转调用（无浏览器跨域），
 *       作为用户头像、聊天图片、表白墙、朋友圈等业务文件的统一存储后端。
 *
 * 鉴权：pre_config.api_token（后台 系统设置→上传API设置 中生成/查看）
 *       请求头 X-Pan-Token（或表单字段 pan_token）携带，恒定时间比较。
 *
 * 端点（URL 上 ?action= 区分）：
 *   POST api.php?action=upload      multipart 文件上传（file 必填；fid/tag/des/show 选填）
 *   GET  api.php?action=file_info   文件查询（hash 或 id）
 *   POST api.php?action=delete      文件删除（id 或 hash；物理文件仅在最后一个引用时删除）
 *   GET  api.php?action=list        文件列表（fid/kw/page/pagesize 选填）
 *
 * 统一返回格式：{"code":0,"msg":"...","data":{...}}
 *   code: 0 成功；-1 参数/校验失败；-2 鉴权失败；-4 API 未开启
 *
 * 文件外链（头像/图片直接可用作 <img src>）：
 *   {siteurl}down.php/{hash}.{ext}
 */
$nosession = true;
$nosecu = true;
include("./includes/common.php");

function api_out($arr)
{
	@header('Content-Type: application/json; charset=UTF-8');
	exit(json_encode($arr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}
function api_err($code, $msg, $data = null)
{
	$r = ['code' => $code, 'msg' => $msg];
	if($data !== null)$r['data'] = $data;
	api_out($r);
}

/* ---------- 1) API 开关 ---------- */
if(empty($conf['api_open']))api_err(-4, '上传API未开启（后台 系统设置→上传API设置）');

/* ---------- 2) Token 鉴权（恒定时间比较，防时序侧信道） ---------- */
$token = isset($_SERVER['HTTP_X_PAN_TOKEN']) ? trim($_SERVER['HTTP_X_PAN_TOKEN'])
        : (isset($_POST['pan_token']) ? trim($_POST['pan_token']) : '');
if(empty($conf['api_token']) || !hash_equals((string)$conf['api_token'], $token)){
	api_err(-2, '缺少或错误的 API Token（请求头 X-Pan-Token）');
}

$act = isset($_GET['action']) ? $_GET['action'] : '';
switch($act){

/* ---------- 上传 ---------- */
case 'upload':
	if($_SERVER['REQUEST_METHOD'] !== 'POST')api_err(-1, '请使用 POST 请求');
	if(!isset($_FILES['file']))api_err(-1, '请选择文件（multipart 字段名：file）');

	$name = str_replace(['/','\\',':','*','"','<','>','|','?'],'',trim(htmlspecialchars($_FILES['file']['name'])));
	$size = intval($_FILES['file']['size']);
	$hide = (isset($_POST['show']) && $_POST['show']==1) ? 0 : 1; // 默认隐藏，不进公开列表
	$ext  = get_file_ext($name);
	$tag  = normalize_tags(isset($_POST['tag'])?$_POST['tag']:'');
	$des  = trim(strip_tags(isset($_POST['des'])?$_POST['des']:''));
	if(function_exists('mb_strlen')){
		if(mb_strlen($des)>500)$des = mb_substr($des,0,500);
	}else{
		if(strlen($des)>1500)$des = substr($des,0,1500);
	}
	$des = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u','',$des);
	$fid = isset($_POST['fid'])?intval($_POST['fid']):0;
	if($name==='')api_err(-1, '文件名不能为空');

	/* 文件夹校验：不存在的 fid 回落到 0（根目录） */
	if($fid>0){
		$folderRow = $DB->getRow("SELECT fid FROM pre_folder WHERE fid=:fid LIMIT 1", [':fid'=>$fid]);
		if(!$folderRow)$fid = 0;
	}

	/* 类型/文件名黑名单（后台 文件上传设置 可配，保留原逻辑） */
	if($conf['type_block']){
		$type_block = explode('|',$conf['type_block']);
		if(in_array($ext,$type_block))api_err(-1, '文件上传失败：文件类型被禁止', ['error'=>'block']);
	}
	if($conf['name_block']){
		$name_block = explode('|',$conf['name_block']);
		foreach($name_block as $row){
			if(strpos($name,$row)!==false)api_err(-1, '文件上传失败：文件名命中禁止规则', ['error'=>'block']);
		}
	}

	/* md5 去重：同内容文件已存在则直接返回既有记录，不重复上传 */
	$hash = md5_file($_FILES['file']['tmp_name']);
	$row = $DB->getRow("SELECT * FROM pre_file WHERE hash=:hash", [':hash'=>$hash]);
	if($row){
		$downurl = $siteurl.'down.php/'.$row['hash'].'.'.$row['type'];
		if(has_file_pwd($row['pwd']))$downurl .= '&'.$row['pwd'];
		api_out(['code'=>0,'msg'=>'本站已存在该文件，返回既有记录','data'=>[
			'exists'=>1,'id'=>intval($row['id']),'hash'=>$hash,'name'=>$name,
			'type'=>$ext,'size'=>$size,'downurl'=>$downurl,
		]]);
	}

	/* 存储层上传（本地 / 阿里云OSS / 腾讯云COS / 华为云OBS / 又拍云 / 七牛云） */
	$result = $stor->upload($hash, $_FILES['file']['tmp_name'], minetype($ext));
	if(!$result)api_err(-1, '文件上传失败（存储层）', ['error'=>'stor']);

	/* 入库（API 模式不使用文件密码，pwd 固定 NULL） */
	$sds = $DB->exec("INSERT INTO `pre_file` (`name`,`type`,`size`,`hash`,`addtime`,`ip`,`hide`,`pwd`,`fid`,`tag`,`des`) values (:name,:type,:size,:hash,NOW(),:ip,:hide,:pwd,:fid,:tag,:des)",
		[':name'=>$name,':type'=>$ext,':size'=>$size,':hash'=>$hash,':ip'=>$clientip,':hide'=>$hide,':pwd'=>null,':fid'=>$fid,':tag'=>$tag,':des'=>$des]);
	if(!$sds)api_err(-1, '上传失败（数据库）'.$DB->error(), ['error'=>'database']);
	$id = $DB->lastInsertId();

	/* 图片违规检测 / 视频人工审核（后台可配，保留原逻辑） */
	$type_image = explode('|',$conf['type_image']);
	$type_video = explode('|',$conf['type_video']);
	if($conf['green_check']>0 && in_array($ext,$type_image)){
		if(checkImage($hash, $ext)){
			$DB->exec("UPDATE `pre_file` SET `block`=1 WHERE `id`='{$id}' LIMIT 1");
		}
	}
	if($conf['videoreview']==1 && in_array($ext,$type_video)){
		$DB->exec("UPDATE `pre_file` SET `block`=2 WHERE `id`='{$id}' LIMIT 1");
	}

	$downurl = $siteurl.'down.php/'.$hash.'.'.$ext;
	api_out(['code'=>0,'msg'=>'文件上传成功','data'=>[
		'exists'=>0,'id'=>intval($id),'hash'=>$hash,'name'=>$name,
		'type'=>$ext,'size'=>$size,'downurl'=>$downurl,
	]]);
	break;

/* ---------- 文件查询 ---------- */
case 'file_info':
	$hash = isset($_GET['hash']) ? strtolower(trim($_GET['hash'])) : '';
	$fid_ = isset($_GET['id']) ? intval($_GET['id']) : 0;
	if($fid_>0){
		$row = $DB->getRow("SELECT * FROM pre_file WHERE id=:id LIMIT 1", [':id'=>$fid_]);
	}else{
		if(!preg_match('/^[0-9a-f]{32}$/i',$hash))api_err(-1, '请传 hash（32位十六进制）或 id');
		$row = $DB->getRow("SELECT * FROM pre_file WHERE hash=:hash LIMIT 1", [':hash'=>$hash]);
	}
	if(!$row)api_err(-1, '文件不存在');
	$downurl = $siteurl.'down.php/'.$row['hash'].'.'.$row['type'];
	if(has_file_pwd($row['pwd']))$downurl .= '&'.$row['pwd'];
	api_out(['code'=>0,'msg'=>'ok','data'=>[
		'id'=>intval($row['id']),'hash'=>$row['hash'],'name'=>$row['name'],
		'type'=>$row['type'],'size'=>intval($row['size']),'block'=>intval($row['block']),
		'storage_exists'=>(int)$stor->exists($row['hash']),
		'downurl'=>$downurl,'addtime'=>$row['addtime'],
	]]);
	break;

/* ---------- 文件删除 ---------- */
case 'delete':
	if($_SERVER['REQUEST_METHOD'] !== 'POST')api_err(-1, '请使用 POST 请求');
	$hash = isset($_POST['hash']) ? strtolower(trim($_POST['hash'])) : '';
	$id   = isset($_POST['id']) ? intval($_POST['id']) : 0;
	if($id>0){
		$row = $DB->getRow("SELECT * FROM pre_file WHERE id=:id LIMIT 1", [':id'=>$id]);
	}else{
		if(!preg_match('/^[0-9a-f]{32}$/i',$hash))api_err(-1, '请传 hash（32位十六进制）或 id');
		$row = $DB->getRow("SELECT * FROM pre_file WHERE hash=:hash LIMIT 1", [':hash'=>$hash]);
	}
	if(!$row)api_err(-1, '文件不存在');
	if($DB->exec("DELETE FROM pre_file WHERE id=:id LIMIT 1", [':id'=>$row['id']])===false)
		api_err(-1, '数据库删除失败 '.$DB->error());

	/* 物理文件仅在同 hash 记录全部删完时才移除（md5 去重共享，防误删他业务引用） */
	$refs = $DB->getColumn("SELECT count(*) FROM pre_file WHERE hash=:hash", [':hash'=>$row['hash']]);
	$physical = 0;
	$physical_note = '';
	if($refs==0 && $stor->exists($row['hash'])){
		$physical = $stor->delete($row['hash']) ? 1 : 0;
		if($physical==0)$physical_note = '物理文件删除失败['.$stor->errmsg().']，请管理员在后台文件管理中手动清理';
	}
	api_out(['code'=>0,'msg'=>'删除成功','data'=>[
		'id'=>intval($row['id']),'hash'=>$row['hash'],
		'physical_deleted'=>$physical,'shared_refs'=>(int)$refs,'note'=>$physical_note,
	]]);
	break;

/* ---------- 文件列表 ---------- */
case 'list':
	$fid = isset($_GET['fid']) ? intval($_GET['fid']) : -1;
	$page = isset($_GET['page']) ? max(1,intval($_GET['page'])) : 1;
	$pagesize = isset($_GET['pagesize']) ? min(100,max(1,intval($_GET['pagesize']))) : 15;
	$kw = isset($_GET['kw']) ? trim(strip_tags($_GET['kw'])) : '';

	$where = []; $params = [];
	if($fid>=0){ $where[] = 'f.fid=:fid'; $params[':fid'] = $fid; }
	if($kw!==''){ $where[] = 'f.name LIKE :kw'; $params[':kw'] = '%'.$kw.'%'; }
	$whereSql = $where ? (' WHERE '.implode(' AND ',$where)) : '';

	$total  = $DB->getColumn("SELECT count(*) FROM pre_file f{$whereSql}", $params);
	$offset = ($page-1)*$pagesize;
	$rows = $DB->getAll("SELECT f.id,f.name,f.type,f.size,f.hash,f.addtime,f.block,f.fid,f.tag
		FROM pre_file f{$whereSql} ORDER BY f.id DESC LIMIT {$offset},{$pagesize}", $params);

	$list = [];
	if(is_array($rows)){
		foreach($rows as $r){
			$r['id'] = intval($r['id']); $r['size'] = intval($r['size']); $r['block'] = intval($r['block']);
			$r['downurl'] = $siteurl.'down.php/'.$r['hash'].'.'.($r['type']?$r['type']:'file');
			$list[] = $r;
		}
	}
	api_out(['code'=>0,'msg'=>'ok','data'=>['total'=>(int)$total,'page'=>$page,'pagesize'=>$pagesize,'list'=>$list]]);
	break;

default:
	api_err(-1, '未知 action：'.($act===''?'(空)':''.htmlspecialchars($act)));
}
