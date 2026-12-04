<?php
// This disposable, signed installer probe has no secrets or business access.
$doc=realpath(isset($_SERVER['DOCUMENT_ROOT'])?$_SERVER['DOCUMENT_ROOT']:'');$root=realpath(dirname(__DIR__));
if(!$doc||!$root||!($root===$doc||strpos($root,$doc.'/')===0)||!isset($_SERVER['HTTPS'])||$_SERVER['HTTPS']!=='on'){http_response_code(404);exit;}
$prefix=substr($root,strlen($doc));$uri=isset($_SERVER['REQUEST_URI'])?$_SERVER['REQUEST_URI']:'';
if($uri===$prefix.'/setup-check/api/ping'&&$_SERVER['REQUEST_METHOD']==='GET'){header('Content-Type: text/plain; charset=utf-8');header('Cache-Control: no-store');echo 'SOKNA-ROUTING-API-V2';exit;}
if(!in_array($uri,[$prefix.'/setup-check/api/preflight',$prefix.'/api/setup-preflight'],true)||$_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(404);exit;}
define('SZ_ROUTE_ENTRY',__FILE__);$_SERVER['SCRIPT_NAME']=$prefix.'/setup.php';require $root.'/setup.php';
