<?php
$nosession=true;
$nosecu=true;
include("./includes/common.php");

$urlarr=explode('/',isset($_SERVER['PATH_INFO'])?$_SERVER['PATH_INFO']:'');
if (($length = count($urlarr)) > 1) {
$url = $urlarr[$length-1];
}else{
$url = '';
}
$extension=explode('&',$url);
$pwd = null;
if (($length = count($extension)) > 1) {
$pwd = $extension[$length-1];
$url = $extension[0];
}

if(strpos($url,".")){
    $hash=substr($url,0,strpos($url,"."));
}else{
    $hash=$url;
}
//与 file.php 保持一致的 hash 格式校验，防止非法值进入后续流程
if(!preg_match('/^[0-9a-z]{32}$/i', $hash))exit('404 Not Found');

$row = $DB->getRow("SELECT * FROM `pre_file` WHERE `hash`=:hash limit 1", [':hash'=>$hash]);
if(!$row)exit('404 Not Found');
if($row['block']>=1)exit('File is blocked!');

//用 has_file_pwd() 判定，密码为 "0" 时同样受保护（empty()/!=null 都会误判）
if(has_file_pwd($row['pwd']) && $row['pwd']!==$pwd){ ?>
    <meta http-equiv="content-type" content="text/html;charset=utf-8"/>
    <title>请输入密码下载文件</title>
    <script type="text/javascript">
    var pwd=prompt("请输入密码","")
    if (pwd!=null && pwd!="")
    {
        window.location.href='<?php echo $siteurl.'down.php/'.$hash?>&'+pwd
    }
    </script>
    请刷新页面，或[ <a href="javascript:history.back();">返回上一页</a> ]
<?php
    exit;
}

if($stor->exists($hash))
{
    $DB->exec("UPDATE `pre_file` SET `lasttime`=NOW(),`count`=`count`+1 WHERE `id`='{$row['id']}'");

    file_output($hash, $row['type'], $row['size'], $row['name']);
}
else{
    exit('File Not Found');
}