<?php
if(empty($_SESSION['csrf_token']))$_SESSION['csrf_token'] = bin2hex(random_bytes(16));
/*静态资源以文件修改时间做缓存刷新，避免浏览器缓存旧版JS/CSS*/
$pan_du_ver = @filemtime(ROOT.'assets/js/dragupload.js');
if(!$pan_du_ver)$pan_du_ver = VERSION;
$pan_upload_conf = [
	'csrf' => $_SESSION['csrf_token'],
	'canUpload' => (empty($conf['forcelogin']) || !empty($islogin2)) ? 1 : 0,
	'maxSize' => intval($conf['upload_size']),
	'isLogin' => !empty($islogin2) ? 1 : 0
];
?>
<footer class="footer text-center">
      <div class="container">
        <p class="text-muted">Copyright &copy; <?php echo date('Y')?> <a href="/"><?php echo $conf['title']?></a> <?php echo $conf['tongji']?> </p>
      </div>
    </footer>
<script src="assets/cdn/js/bootstrap-3.4.1-js.js"></script>
<script src="assets/cdn/js/bootstrap-material-design-0.5.10-material.js"></script>
<script src="assets/cdn/js/bootstrap-material-design-0.5.10-ripples-js.js"></script>
<script>window.__PAN_UPLOAD_CONF = <?php echo json_encode($pan_upload_conf)?>;</script>
<meta name="pan-csrf" content="<?php echo $pan_upload_conf['csrf']?>">
<link href="./assets/css/dragupload.css?v=<?php echo $pan_du_ver?>" rel="stylesheet">
<script src="assets/cdn/js/spark-md5-3.0.2.js"></script>
<script src="./assets/js/dragupload.js?v=<?php echo $pan_du_ver?>"></script>
<script>
  $.material.init();
</script>