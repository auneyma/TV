/* 
组播跳转: http://tv.auney.cn/‌multicast‌.php?id=233.18.204.68:5140
接口：http://218.80.68.24:4022/rtp/233.18.204.68:5140
*/

<?php
$id = $_GET['id'];
$ip='pplee.vicp.net:4022';
$url = "http://$ip/rtp/$id";
header('location:'.urldecode($url));
?>