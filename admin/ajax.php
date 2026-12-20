<?php
define('IN_ADMIN', true);
include("../includes/common.php");
if($islogin==1){}else exit("<script language='javascript'>window.location.href='./login.php';</script>");
$act=isset($_GET['act'])?daddslashes($_GET['act']):null;

if(!checkRefererHost())exit('{"code":403}');

@header('Content-Type: application/json; charset=UTF-8');

switch($act){
case 'getcount':
	$thtime=date("Y-m-d").' 00:00:00';
	$lastday=date("Y-m-d",strtotime("-1 day")).' 00:00:00';
	$count1=$DB->getColumn("SELECT count(*) from pre_file");
	$count2=$DB->getColumn("SELECT count(*) from pre_file WHERE addtime>='$thtime'");
	$count3=$DB->getColumn("SELECT count(*) from pre_file WHERE addtime>='$lastday' AND addtime<'$thtime'");
	$count4=$DB->getColumn("SELECT count(*) from pre_user");

	$result=["code"=>0,"count1"=>$count1,"count2"=>$count2,"count3"=>$count3,"count4"=>$count4];
	exit(json_encode($result));
break;
case 'set':
	/*键白名单：防止经设置页写入任意 pre_config 键（syskey/version 等敏感键一旦可写，
	 * 后台会话安全可被整体弱化，见审查报告 P1-7 config poisoning）*/
	$allowed_keys = array(
		'admin_user','admin_pwd','blackip','title','keywords','description','ip_type','filesearch',
		'storage','filepath','aliyun_ak','aliyun_sk','name_block','type_block','type_image','type_audio','type_video',
		'green_check','green_check_region','green_check_porn','green_check_terrorism','green_label_porn','green_label_terrorism',
		'gg_file','gonggao','tongji','reg_open','userlogin','forcelogin','upload_limit','upload_size','videoreview',
		'api_open','api_referer','apiurl','storagename',
		'oss_ak','oss_sk','oss_endpoint','oss_bucket',
		'qcloud_id','qcloud_key','qcloud_region','qcloud_bucket',
		'obs_ak','obs_sk','obs_endpoint','obs_bucket',
		'upyun_user','upyun_pwd','upyun_name',
		'qiniu_ak','qiniu_sk','qiniu_bucket','qiniu_domain',
		'downfile_type','uploadfile_type','downfile_domain','downfile_protocol',
		'login_apiurl','login_appid','login_appkey','login_qq','login_wx',
		'qcloud_green_id','qcloud_green_key'
	);
	if(isset($_POST['green_label_porn']) && is_array($_POST['green_label_porn'])){
		$_POST['green_label_porn'] = implode(',',$_POST['green_label_porn']);
	}
	if(isset($_POST['green_label_terrorism']) && is_array($_POST['green_label_terrorism'])){
		$_POST['green_label_terrorism'] = implode(',',$_POST['green_label_terrorism']);
	}
	foreach($_POST as $k=>$v){
		if(!in_array($k, $allowed_keys, true)) continue;
		if(is_array($v)) $v = implode('|', $v);
		if(!is_string($v)) continue;
		saveSetting($k, $v);
	}
	exit('{"code":0,"msg":"succ"}');
break;
case 'genApiToken':
	/*生成新 API Token：64 位随机十六进制，旧 Token 立即失效。
	 * 敏感值只经此专用 act 写入，不进入上方通用设置白名单（防 config poisoning）*/
	$token = bin2hex(random_bytes(32));
	if(saveSetting('api_token', $token)===false)exit('{"code":-1,"msg":"Token 保存失败"}');
	exit(json_encode(['code'=>0,'msg'=>'Token 已生成','data'=>['token'=>$token]]));
break;
case 'getApiToken':
	$cur = $DB->getColumn("SELECT v FROM pre_config WHERE k='api_token' LIMIT 1");
	exit(json_encode(['code'=>0,'msg'=>'ok','data'=>['token'=>($cur!==null)?trim((string)$cur):'']]));
break;
case 'iptype':
	$result = [
	['name'=>'0_X_FORWARDED_FOR', 'ip'=>real_ip(0), 'city'=>get_ip_city(real_ip(0))],
	['name'=>'1_X_REAL_IP', 'ip'=>real_ip(1), 'city'=>get_ip_city(real_ip(1))],
	['name'=>'2_REMOTE_ADDR', 'ip'=>real_ip(2), 'city'=>get_ip_city(real_ip(2))]
	];
	exit(json_encode($result));
break;
case 'userList':
	$sql=" 1=1";
	$type_arr = ['qq'=>'QQ','wx'=>'微信','user'=>'账号'];
	if(isset($_POST['dstatus']) && $_POST['dstatus']>-1) {
		$dstatus = intval($_POST['dstatus']);
		$sql.=" AND `enable`={$dstatus}";
	}
	if(isset($_POST['kw']) && !empty($_POST['kw'])) {
		$type = intval($_POST['type']);
		$kw = trim(daddslashes($_POST['kw']));
		if($type == 1){
			$sql.=" AND `uid`='{$kw}'";
		}elseif($type == 2){
			$sql.=" AND `openid`='{$kw}'";
		}elseif($type == 3){
			$sql.=" AND `nickname` LIKE '%{$kw}%'";
		}elseif($type == 4){
			$sql.=" AND `loginip`='{$kw}'";
		}
	}
	$offset = intval($_POST['offset']);
	$limit = intval($_POST['limit']);
	$total = $DB->getColumn("SELECT count(*) from pre_user WHERE{$sql}");
	$list = $DB->getAll("SELECT * FROM pre_user WHERE{$sql} order by uid desc limit $offset,$limit");
	$list2 = [];
	foreach($list as $row){
		$row['type'] = $type_arr[$row['type']];
		$row['nickname'] = htmlspecialchars($row['nickname'], ENT_QUOTES);
		$row['faceimg'] = htmlspecialchars((string)$row['faceimg'], ENT_QUOTES);
		$row['openid'] = htmlspecialchars($row['openid'], ENT_QUOTES);
		$list2[] = $row;
	}

	exit(json_encode(['total'=>$total, 'rows'=>$list2]));
break;
case 'setUserEnable':
	$uid=intval($_POST['uid']);
	$enable=intval($_POST['enable']);
	$sql = "UPDATE pre_user SET enable='$enable' WHERE uid='$uid'";
	if($DB->exec($sql)!==false)exit('{"code":0,"msg":"修改用户成功！"}');
	else exit('{"code":-1,"msg":"修改用户失败['.$DB->error().']"}');
break;
case 'saveUserInfo':
	$uid=intval($_POST['uid']);
	$level=intval($_POST['level']);
	$sql = "UPDATE pre_user SET level='$level' WHERE uid='$uid'";
	if($DB->exec($sql)!==false)exit('{"code":0,"msg":"修改用户成功！"}');
	else exit('{"code":-1,"msg":"修改用户失败['.$DB->error().']"}');
break;
case 'delUser':
	$uid=intval($_POST['uid']);
	$row=$DB->getRow("select * from pre_user where uid='$uid' limit 1");
	if(!$row)
		exit('{"code":-1,"msg":"当前用户不存在！"}');
	$sql = "DELETE FROM pre_user WHERE uid='$uid'";
	if($DB->exec($sql))exit('{"code":0,"msg":"删除文件成功！"}');
	else exit('{"code":-1,"msg":"删除文件失败['.$DB->error().']"}');
break;
default:
	exit('{"code":-4,"msg":"No Act"}');
break;
}