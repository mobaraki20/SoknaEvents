<?php
$doc=realpath(isset($_SERVER['DOCUMENT_ROOT'])?$_SERVER['DOCUMENT_ROOT']:'');$root=realpath(dirname(__DIR__));
if(!$doc||!$root||!($root===$doc||strpos($root,$doc.'/')===0)||!isset($_SERVER['HTTPS'])||$_SERVER['HTTPS']!=='on'||$_SERVER['REQUEST_METHOD']!=='GET'||$_SERVER['REQUEST_URI']!==substr($root,strlen($doc)).'/setup-check/probe-route.html'){http_response_code(404);exit;}
header('Content-Type: text/plain; charset=utf-8');echo 'SOKNA-ROUTING-ASSET-V2';
