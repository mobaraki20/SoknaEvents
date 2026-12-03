<?php
declare(strict_types=1);
// Disposable loopback browser entrypoint; never place under public/ or deploy.
ini_set('display_errors','0');
require_once __DIR__.'/../src/Bootstrap.php';
$root=realpath(__DIR__.'/../public');
function stopLab(int $status): never {
 http_response_code($status);header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');echo '{"error":"unavailable"}';exit;
}
try {
 if(PHP_SAPI!=='cli-server'||getenv('SOKNA_HTTP_PDO_QA')!=='YES'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'||($_SERVER['SERVER_ADDR']??'127.0.0.1')!=='127.0.0.1'||$root===false)stopLab(503);
 $c=\SoknaEvents\Bootstrap::config((string)getenv('SOKNA_HTTP_PDO_CONFIG'),$root);
 if(($_SERVER['HTTP_HOST']??'')!==substr($c['origin'],7))stopLab(503);
 $path=$_SERVER['REQUEST_URI']??'';
 if(str_starts_with($path,'/api/')){require $root.'/index.php';exit;}
 $types=['events.html'=>'text/html','registration.html'=>'text/html','staff.html'=>'text/html','reports.html'=>'text/html','events-public.html'=>'text/html','tokens.css'=>'text/css','components.css'=>'text/css','staff.css'=>'text/css','events.css'=>'text/css','registration.css'=>'text/css','reports.css'=>'text/css','events.js'=>'application/javascript','registration.js'=>'application/javascript','staff.js'=>'application/javascript','reports.js'=>'application/javascript','events-public.js'=>'application/javascript','camera.js'=>'application/javascript','qr-code.js'=>'application/javascript','ticket-delivery.js'=>'application/javascript','sms-report.js'=>'application/javascript','brand-icon.png'=>'image/png'];
 if($path==='/')$path='/events.html';
 $audience=['audience.html'=>['account.html','text/html'],'audience.js'=>['account.js','application/javascript']];
 $name=substr($path,1);$audienceAsset=isset($audience[$name])&&isset($c['audience_db_password']);
 if($audienceAsset)$types[$name]=$audience[$name][1];
 if(!str_starts_with($path,'/')||!isset($types[$name]))stopLab(404);
 $method=$_SERVER['REQUEST_METHOD']??'';if(!in_array($method,['GET','HEAD'],true)){header('Allow: GET, HEAD');stopLab(405);}
 $file=$audienceAsset?__DIR__.'/audience/'.$audience[$name][0]:$root.'/'.$name;if(is_link($file)||!is_file($file)||realpath($file)!==$file)stopLab(404);
 header('Content-Type: '.$types[$name].($types[$name]==='image/png'?'':'; charset=utf-8'));header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; connect-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'");
 // Only the disposable lab adds the account entrypoint to the existing catalog shell.
 // Do not change the public document or expose a link if audience configuration is absent.
 $body=null;
 if($name==='events-public.html'&&isset($c['audience_db_password'])){
  $original=file_get_contents($file);
  if($original!==false){
   $anchor='<div class="actions"><a id="all"';
   if(substr_count($original,$anchor)===1){
    $body=str_replace($anchor,'<div class="actions"><a class="btn" id="audience-entry" href="audience.html">حساب مخاطب و بلیت‌های من</a><a id="all"',$original);
   }
  }
 }
 header('Content-Length: '.($body===null?filesize($file):strlen($body)));
 if($method==='GET'){if($body===null)readfile($file);else echo $body;}exit;
} catch(Throwable) {stopLab(503);}
