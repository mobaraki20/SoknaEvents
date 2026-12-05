<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: same-origin');
try{
 [$origin,$prefix]=sokna_route();$root=sokna_root();$lock=sokna_runtime_lock($root,false);require_once sokna_fixed($root,'Slots.php');
 $path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);if(!is_string($path)||!str_starts_with($path,$prefix.'/')){http_response_code(404);exit;}$name=substr($path,strlen($prefix)+1);
 if(!in_array($name,\SoknaEvents\Update\Slots::UI_FILES,true)||!in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true)){http_response_code(404);exit;}
 $slot=new \SoknaEvents\Update\Slots($root);$core=$slot->activeCore();$s=$slot->state();$parts=$slot->components($s['current'],$s['schema']);if(!$parts)throw new RuntimeException('assets');
 $file=$parts['ui'].'/'.$name;$mime=match(pathinfo($name,PATHINFO_EXTENSION)){'html'=>'text/html; charset=utf-8','js'=>'application/javascript; charset=utf-8','css'=>'text/css; charset=utf-8','png'=>'image/png'};
 $stamp=$_GET['sokna_release']??null;
 if($stamp!==null&&(!is_string($stamp)||$stamp!==$s['current'])){http_response_code(409);header('X-Sokna-Reload: required');exit;}
 header('Content-Type: '.$mime);header('X-Sokna-UI-Release: '.$s['current']);
 if(str_ends_with($name,'.html')){
  $html=file_get_contents($file);$id=htmlspecialchars($s['current'],ENT_QUOTES,'UTF-8');
  $identity=method_exists($slot,'coreIdentity')?$slot::coreIdentity($core):['product_version'=>null,'build_id'=>null];
  $display=in_array($name,['events.html','registration.html','maintenance.html','staff.html','reports.html','users.html','brand.html'],true)?'<meta name="sokna-product-version" content="'.htmlspecialchars($identity['product_version']??'',ENT_QUOTES,'UTF-8').'">':'';
  $html=preg_replace_callback('/<html\b[^>]*>/i',fn($m)=>$m[0].'<meta name="sokna-ui-release" content="'.$id.'">'.$display.'<script src="release-guard.js"></script>',$html,1,$count);
  if($count!==1)throw new RuntimeException('html contract');
  // A page cannot accidentally fetch JS/CSS belonging to a newer release.
  $html=preg_replace_callback('/\b(src|href)=(["\x27])([a-z0-9-]+\.(?:js|css|png))\2/i',function($m)use($id){
   if(!in_array($m[3],\SoknaEvents\Update\Slots::UI_FILES,true))return $m[0];
   return $m[1].'='.$m[2].$m[3].'?sokna_release='.$id.$m[2];
  },$html);
  header('Content-Length: '.strlen($html));if($_SERVER['REQUEST_METHOD']==='GET')echo $html;
 }else{header('Content-Length: '.filesize($file));if($_SERVER['REQUEST_METHOD']==='GET')readfile($file);}
}catch(Throwable){http_response_code(503);header('Content-Type: text/plain; charset=utf-8');echo 'سامانه در وضعیت نگهداری است. از مسیر update.php استفاده کنید.';}
