<?php
error_reporting(E_ERROR | E_WARNING | E_PARSE);
/*必须使用 __DIR__ 相对定位 config.php 与 update.sql：
 * 旧版相对 CWD 定位，从其它入口调用时读不到文件，1001 历史 DDL 被静默跳过但版本号照常提升（升级断档）*/
require __DIR__.'/../config.php';

@header('Content-Type: text/html; charset=UTF-8');

try{
	$db=new PDO("mysql:host=".$dbconfig['host'].";dbname=".$dbconfig['dbname'].";port=".$dbconfig['port'],$dbconfig['user'],$dbconfig['pwd']);
}catch(Exception $e){
	exit('链接数据库失败:'.$e->getMessage());
}
date_default_timezone_set("PRC");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
$db->exec("set sql_mode = ''");
$db->exec("set names utf8");

$version = 0;
$rs = $db->query("SELECT v FROM pre_config WHERE k='version'");
if($rs){
	$vc = $rs->fetchColumn();
	if($vc!==false)$version = intval($vc);
}

if($version >= 1005){
	exit('你的网站已经升级到最新版本了');
}

/*管理员鉴权：未登录不得触发 DDL。
 * 双通道：① 有效 admin_token cookie（已登录后台）；② 页面内提交管理员账号密码。
 * 先确保 syskey 存在（老库可能从未播种），cookie 校验依赖它；
 * ② 用于站点落后于 DB_VERSION 时版本闸门屏蔽了后台登录页的场景（升级死锁规避）。*/
session_start();
require __DIR__.'/../includes/functions.php';
$syskey_row = $db->query("SELECT v FROM pre_config WHERE k='syskey'");
$syskey = '';
if($syskey_row){
	$sv = $syskey_row->fetchColumn();
	if($sv!==false && $sv!=='')$syskey = $sv;
}
if(empty($syskey)){
	$syskey = random(32);
	$db->exec("REPLACE INTO `pre_config` VALUES ('syskey', '".$syskey."'");
}

$admin_ok = false;
/*通道①：cookie 校验*/
if(isset($_COOKIE['admin_token'])){
	$token = authcode(daddslashes($_COOKIE['admin_token']), 'DECODE', $syskey);
	if($token){
		$parts = explode("\t", $token);
		if(count($parts)===3){
			list($user, $sid, $expiretime) = $parts;
			$ua_row = $db->query("SELECT v FROM pre_config WHERE k='admin_user'")->fetchColumn();
			$up_row = $db->query("SELECT v FROM pre_config WHERE k='admin_pwd'")->fetchColumn();
			/*盐值必须与 includes/common.php 的 $password_hash 保持一致*/
			$salt = '!@#%!s!0';
			if($ua_row && hash_equals(md5($ua_row.$up_row.$salt), (string)$sid) && $expiretime > time()){
				$admin_ok = true;
			}
		}
	}
}
/*通道②：页面内账号密码登录（限流：同会话 10 次失败后冷却 300 秒）*/
if(!$admin_ok && isset($_POST['user']) && isset($_POST['pass'])){
	if(!isset($_SESSION['upd_fail']))$_SESSION['upd_fail']=['n'=>0,'t'=>0];
	if($_SESSION['upd_fail']['n']>=10 && time()-$_SESSION['upd_fail']['t']<300){
		exit('失败次数过多，5分钟后再试');
	}
	$ua_row = $db->query("SELECT v FROM pre_config WHERE k='admin_user'")->fetchColumn();
	$up_row = $db->query("SELECT v FROM pre_config WHERE k='admin_pwd'")->fetchColumn();
	if($ua_row && hash_equals((string)$ua_row, (string)$_POST['user']) && hash_equals((string)$up_row, (string)$_POST['pass'])){
		$admin_ok = true;
		unset($_SESSION['upd_fail']);
	}else{
		$_SESSION['upd_fail']['n']++;
		$_SESSION['upd_fail']['t']=time();
		exit('管理员账号或密码不正确');
	}
}
if(!$admin_ok){
	echo '<meta charset="utf-8"><h3>数据库升级需要管理员权限</h3>
	<p>请通过下方管理员账号完成身份验证（或登录后台后刷新本页）。</p>
	<form method="post">
	管理员用户名：<input type="text" name="user" required>
	管理员密码：<input type="password" name="pass" required>
	<button type="submit">验证并升级</button>
	</form>
	<p><a href="../admin/login.php">或前往后台登录</a></p>';
	exit;
}

$sqls = array();

//第一步：升级到1001（历史升级逻辑）
if($version < 1001){
	$updatetext = @file_get_contents(__DIR__.'/update.sql');
	if($updatetext===false){
		exit('无法读取 update.sql，升级终止（请确认 install 目录完整）');
	}
	foreach (explode(';', $updatetext) as $value) {
		$value=trim($value);
		if(empty($value))continue;
		$sqls[]=$value;
	}
}

//第二步：升级到1002（内置用户注册登录：pre_user 增加密码字段、唯一索引、注册开关）
if($version < 1002){
	$column = $db->query("SHOW COLUMNS FROM `pre_user` LIKE 'password'")->fetch();
	if(!$column){
		$sqls[]="ALTER TABLE `pre_user` ADD COLUMN `password` varchar(255) DEFAULT NULL AFTER `faceimg`";
	}
	$index = $db->query("SHOW INDEX FROM `pre_user` WHERE Key_name='type_openid'")->fetch();
	if(!$index){
		$sqls[]="ALTER TABLE `pre_user` ADD UNIQUE KEY `type_openid` (`type`,`openid`)";
	}
	$sqls[]="REPLACE INTO `pre_config` VALUES ('reg_open', '1')";
	$sqls[]="REPLACE INTO `pre_config` VALUES ('userlogin', '1')";
}

//第三步：升级到1003（文件夹功能：新增pre_folder表、pre_file.fid字段）
if($version < 1003){
	$table = $db->query("SHOW TABLES LIKE 'pre_folder'")->fetch();
	if(!$table){
		$sqls[]="CREATE TABLE IF NOT EXISTS `pre_folder` (
  `fid` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `pid` int(11) unsigned NOT NULL DEFAULT '0',
  `uid` int(11) unsigned NOT NULL DEFAULT '0',
  `addtime` datetime NOT NULL,
   PRIMARY KEY (`fid`),
   KEY `pid` (`pid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
	}
	$fcol = $db->query("SHOW COLUMNS FROM `pre_file` LIKE 'fid'")->fetch();
	if(!$fcol){
		$sqls[]="ALTER TABLE `pre_file` ADD COLUMN `fid` int(11) unsigned NOT NULL DEFAULT '0'";
		$sqls[]="ALTER TABLE `pre_file` ADD INDEX `fid` (`fid`)";
	}
}

//第四步：升级到1004（性能优化：补充 pre_file 复合索引）
if($version < 1004){
	$index = $db->query("SHOW INDEX FROM `pre_file` WHERE Key_name='hide_id'")->fetch();
	if(!$index){
		$sqls[]="ALTER TABLE `pre_file` ADD INDEX `hide_id` (`hide`,`id`)";
	}
	$index = $db->query("SHOW INDEX FROM `pre_file` WHERE Key_name='uid_addtime'")->fetch();
	if(!$index){
		$sqls[]="ALTER TABLE `pre_file` ADD INDEX `uid_addtime` (`uid`,`addtime`)";
	}
	$index = $db->query("SHOW INDEX FROM `pre_file` WHERE Key_name='ip_addtime'")->fetch();
	if(!$index){
		$sqls[]="ALTER TABLE `pre_file` ADD INDEX `ip_addtime` (`ip`,`addtime`)";
	}
}

//第五步：升级到1005（文件标签与备注：pre_file 新增 tag / des 字段）
if($version < 1005){
	$col = $db->query("SHOW COLUMNS FROM `pre_file` LIKE 'tag'")->fetch();
	if(!$col){
		$sqls[]="ALTER TABLE `pre_file` ADD COLUMN `tag` varchar(255) DEFAULT NULL AFTER `fid`";
	}
	$col = $db->query("SHOW COLUMNS FROM `pre_file` LIKE 'des'")->fetch();
	if(!$col){
		$sqls[]="ALTER TABLE `pre_file` ADD COLUMN `des` varchar(1000) DEFAULT NULL AFTER `tag`";
	}
}

/*执行：版本号只在全部成功后提升（各步 DDL 均有 SHOW 守卫，失败后重跑安全幂等）*/
$success=0;$error=0;$errorMsg='';
foreach ($sqls as $value) {
	if($db->exec($value)===false){
		$error++;
		$dberror=$db->errorInfo();
		$errorMsg.=$dberror[2]."<br>";
	}else{
		$success++;
	}
}
if($error>0){
	echo '升级未完成！成功 '.$success.' 条，失败 '.$error.' 条。<br/>';
	echo '错误详情：<br>'.$errorMsg;
	echo '版本号未提升，请修复后重新访问本页（各步骤均有存在性守卫，可安全重跑）。';
	exit;
}
$db->exec("REPLACE INTO `pre_config` VALUES ('version', '1005')");
echo '成功执行SQL语句'.$success.'条，数据库版本已更新为 1005！<br/>';
exit("<script language='javascript'>alert('网站数据库升级完成！');window.location.href='../';</script>");
?>
