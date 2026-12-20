<?php
include("../includes/common.php");
if($islogin==1){}else exit("<script language='javascript'>window.location.href='./login.php';</script>");
$act=isset($_GET['act'])?daddslashes($_GET['act']):null;

if(!checkRefererHost())exit('{"code":403}');

@header('Content-Type: application/json; charset=UTF-8');

switch($act){
case 'fileList':
	$sql=" 1=1";
	if(isset($_POST['fid']) && $_POST['fid']>-1) {
		$afid = intval($_POST['fid']);
		if($afid>=0)$sql.=" AND `pre_file`.`fid`={$afid}";
	}
	if(isset($_POST['uid']) && !empty($_POST['uid'])) {
		$uid = intval($_POST['uid']);
		$sql.=" AND `uid`='$uid'";
	}
	if(isset($_POST['dstatus']) && $_POST['dstatus']>-1) {
		$dstatus = intval($_POST['dstatus']);
		$sql.=" AND `block`={$dstatus}";
	}
	if(isset($_POST['kw']) && !empty($_POST['kw'])) {
		$type = intval($_POST['type']);
		$kw = trim(daddslashes($_POST['kw']));
		if($type == 1){
			$sql.=" AND `name` LIKE '%{$kw}%'";
		}elseif($type == 2){
			$sql.=" AND `hash`='{$kw}'";
		}elseif($type == 3){
			$sql.=" AND `type`='{$kw}'";
		}elseif($type == 4){
			$sql.=" AND `ip`='{$kw}'";
		}
	}
	if($_POST['orderby'] == 1){
		$orderby = 'count desc';
	}else{
		$orderby = 'id desc';
	}
	$offset = intval($_POST['offset']);
	$limit = intval($_POST['limit']);
	$total = $DB->getColumn("SELECT count(*) from pre_file WHERE{$sql}");
	$list = $DB->getAll("SELECT * FROM pre_file WHERE{$sql} order by {$orderby} limit $offset,$limit");
	$list2 = [];
	$folderNames = [];
	$frows = $DB->getAll("SELECT fid,name FROM pre_folder");
	if($frows){ foreach($frows as $fo){ $folderNames[intval($fo['fid'])] = $fo['name']; } }
	foreach($list as $row){
		$row['icon'] = type_to_icon($row['type']);
		$row['view'] = is_view($row['type']);
		$row['view_type'] = get_view_type($row['type']);
		$row['size'] = size_format($row['size']);
		$row['folder_name'] = isset($folderNames[intval($row['fid'])]) ? $folderNames[intval($row['fid'])] : '';

		$pwd_ext2='';
		if(has_file_pwd($row['pwd'])){
			$pwd_ext2='&pwd='.$row['pwd'];
		}
		$row['fileurl'] = './down.php/'.$row['hash'].'.'.($row['type']?$row['type']:'file');
		$row['viewurl'] = './view.php/'.$row['hash'].'.'.($row['type']?$row['type']:'file').$pwd_ext2;
		$row['pageurl'] = '../file.php?hash='.$row['hash'].$pwd_ext2;

		$list2[] = $row;
	}

	exit(json_encode(['total'=>$total, 'rows'=>$list2]));
break;
case 'setBlock':
	$id=intval($_GET['id']);
	$status=intval($_GET['status']);
	$sql = "UPDATE pre_file SET `block`='$status' WHERE id='$id'";
	if($DB->exec($sql)!==false)exit('{"code":0,"msg":"修改成功！"}');
	else exit('{"code":-1,"msg":"修改失败['.$DB->error().']"}');
break;
case 'delFile':
	$id=intval($_GET['id']);
	$row=$DB->getRow("select * from pre_file where id='$id' limit 1");
	if(!$row)
		exit('{"code":-1,"msg":"当前文件不存在！"}');
	/*与前台 deleteFile 同构：存储层删除失败时保留数据库记录，避免云孤儿对象；
	 *文件已不存在（残留记录）时允许直接清理数据库*/
	if($stor->exists($row['hash'])){
		if(!$stor->delete($row['hash'])){
			exit('{"code":-1,"msg":"文件删除失败，请联系管理员处理['.$stor->errmsg().']"}');
		}
	}
	$sql = "DELETE FROM pre_file WHERE id='$id'";
	if($DB->exec($sql))exit('{"code":0,"msg":"删除文件成功！"}');
	else exit('{"code":-1,"msg":"删除文件失败['.$DB->error().']"}');
break;
case 'operation':
	$status=intval($_POST['status']);
	$checkbox=$_POST['checkbox'];
	if(!$checkbox)exit('{"code":-1,"msg":"未选中文件"}');
	$i=0;$failn=0;
	if($status == 2)$opname = '解封';
	elseif($status == 1)$opname = '封禁';
	else $opname = '删除';
	foreach($checkbox as $id){
		$id=intval($id);
		if($id<=0)continue;
		if($status == 0){
			$hash=$DB->getColumn("select hash from pre_file where id='$id' limit 1");
			if(!$hash){$failn++;continue;}
			/*存储层删除失败时保留数据库记录，避免云孤儿对象（与前台 deleteFile 一致）*/
			if($stor->exists($hash)){
				if(!$stor->delete($hash)){$failn++;continue;}
			}
			if($DB->exec("DELETE FROM pre_file WHERE id='$id'"))$i++;
			else $failn++;
		}elseif($status == 1){
			$DB->exec("UPDATE pre_file SET `block`=1 WHERE id='$id'");
			$i++;
		}elseif($status == 2){
			$DB->exec("UPDATE pre_file SET `block`=0 WHERE id='$id'");
			$i++;
		}
	}
	$msg='成功'.$opname.$i.'个文件';
	if($failn>0)$msg.='，'.$failn.'个失败（数据库记录已保留，可重试）';
	exit('{"code":0,"msg":"'.$msg.'"}');
break;
case 'getFileInfo':
	$id=intval($_GET['id']);
	$row=$DB->getRow("select * from pre_file where id='$id' limit 1");
	if(!$row)
		exit('{"code":-1,"msg":"当前文件不存在！"}');
	$row['code'] = 0;
	$row['size2'] = size_format($row['size']);
	exit(json_encode($row));
break;
case 'saveFileInfo':
	$id = intval($_POST['id']);
	$name = trim(htmlspecialchars($_POST['name']));
	$type = trim(htmlspecialchars($_POST['type']));
	$hide = intval($_POST['hide']);
	$ispwd = intval($_POST['ispwd']);
	$pwd = $ispwd==1?trim(htmlspecialchars($_POST['pwd'])):null;
	if(empty($name))exit('{"code":-1,"msg":"文件名称不能为空"}');
	if($ispwd==1 && !empty($pwd)){
        if (!preg_match('/^[a-zA-Z0-9]+$/', $pwd)) {
			exit('{"code":-1,"msg":"下载密码只能为字母和数字"}');
        }
	}
	$data = [':id'=>$id, ':name'=>$name, ':type'=>$type, ':hide'=>$hide, ':pwd'=>$pwd];
	$sql = "UPDATE `pre_file` SET `name`=:name,`type`=:type,`hide`=:hide,`pwd`=:pwd WHERE `id`=:id";
	if($DB->exec($sql, $data)!==false)exit('{"code":0,"msg":"修改文件信息成功！"}');
	else exit('{"code":-1,"msg":"修改文件信息失败['.$DB->error().']"}');
break;
case 'folderList':
	$rows = $DB->getAll("SELECT fid,name,pid,uid,addtime FROM pre_folder ORDER BY pid ASC,fid ASC");
	/*服务端转义：后台页面 JS 直接拼 HTML，文件夹名含引号/尖括号时防存储型后台 XSS（与 userList 一致）*/
	if($rows){
		foreach($rows as &$r){
			$r['name'] = htmlspecialchars($r['name'], ENT_QUOTES);
		}
		unset($r);
	}
	exit(json_encode(['code'=>0, 'folders'=>$rows?$rows:[]]));
break;

case 'addFolder':
	$name = sanitize_folder_name($_POST['name']);
	if($name==='' || $name==='根目录')exit('{"code":-1,"msg":"文件夹名称不合法"}');
	$nameTooLong = function_exists('mb_strlen') ? (mb_strlen($name)>20) : (strlen($name)>60);
	if($nameTooLong)exit('{"code":-1,"msg":"文件夹名称不能超过20个字符"}');
	$pid = isset($_POST['pid'])?intval($_POST['pid']):0;
	if($pid>0){
		$prow = $DB->getRow("SELECT fid FROM pre_folder WHERE fid=:fid LIMIT 1", [':fid'=>$pid]);
		if(!$prow)exit('{"code":-1,"msg":"上级文件夹不存在"}');
	}
	$dup = $DB->getRow("SELECT fid FROM pre_folder WHERE pid=:pid AND name=:name LIMIT 1", [':pid'=>$pid, ':name'=>$name]);
	if($dup)exit('{"code":-1,"msg":"同级目录下已存在同名文件夹"}');
	$newfid = $DB->insert('folder', ['name'=>$name, 'pid'=>$pid, 'uid'=>intval($uid), 'addtime'=>'NOW()']);
	if(!$newfid)exit('{"code":-1,"msg":"创建失败'.$DB->error().'"}');
	exit(json_encode(['code'=>0, 'msg'=>'创建成功', 'fid'=>intval($newfid)]));
break;

case 'renameFolder':
	$fid = isset($_POST['fid'])?intval($_POST['fid']):0;
	$name = sanitize_folder_name($_POST['name']);
	if($fid<=0)exit('{"code":-1,"msg":"参数错误"}');
	if($name==='' || $name==='根目录')exit('{"code":-1,"msg":"文件夹名称不合法"}');
	$row = $DB->getRow("SELECT * FROM pre_folder WHERE fid=:fid LIMIT 1", [':fid'=>$fid]);
	if(!$row)exit('{"code":-1,"msg":"文件夹不存在"}');
	if(!$DB->update('folder', ['name'=>$name], ['fid'=>$fid]))exit('{"code":-1,"msg":"修改失败'.$DB->error().'"}');
	exit('{"code":0,"msg":"修改成功"}');
break;

case 'delFolder':
	$fid = isset($_POST['fid'])?intval($_POST['fid']):0;
	if($fid<=0)exit('{"code":-1,"msg":"参数错误"}');
	$row = $DB->getRow("SELECT * FROM pre_folder WHERE fid=:fid LIMIT 1", [':fid'=>$fid]);
	if(!$row)exit('{"code":-1,"msg":"文件夹不存在"}');
	$child = $DB->getColumn("SELECT count(*) FROM pre_folder WHERE pid=:pid", [':pid'=>$fid]);
	if($child>0)exit('{"code":-1,"msg":"请先删除文件夹内的子文件夹"}');
	$filecnt = $DB->getColumn("SELECT count(*) FROM pre_file WHERE fid=:fid", [':fid'=>$fid]);
	if($filecnt>0)exit('{"code":-1,"msg":"文件夹内还有'.$filecnt.'个文件，请先移走或删除"}');
	if(!$DB->delete('folder', ['fid'=>$fid]))exit('{"code":-1,"msg":"删除失败'.$DB->error().'"}');
	exit('{"code":0,"msg":"删除成功"}');
break;

case 'moveFile':
	$mfid = isset($_POST['fid'])?intval($_POST['fid']):0;
	if($mfid>0){
		$mrow = $DB->getRow("SELECT fid FROM pre_folder WHERE fid=:fid LIMIT 1", [':fid'=>$mfid]);
		if(!$mrow)exit('{"code":-1,"msg":"目标文件夹不存在"}');
	}
	$ids = isset($_POST['ids'])&&is_array($_POST['ids'])?$_POST['ids']:[];
	if(count($ids)==0)exit('{"code":-1,"msg":"未选中文件"}');
	$idStr = implode(',', array_map('intval', $ids));
	if(!$DB->exec("UPDATE pre_file SET fid={$mfid} WHERE id IN ({$idStr})"))exit('{"code":-1,"msg":"移动失败'.$DB->error().'"}');
	exit(json_encode(['code'=>0, 'msg'=>'成功移动'.count($ids).'个文件']));
break;

default:
	exit('{"code":-4,"msg":"No Act"}');
break;
}