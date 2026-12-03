<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: same-origin');
try{
 [$origin,$prefix]=sokna_route();$root=sokna_root();require_once sokna_fixed($root,'Slots.php');
 $path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);if(!is_string($path)||!str_starts_with($path,$prefix.'/')){http_response_code(404);exit;}$name=substr($path,strlen($prefix)+1);
 if(!in_array($name,\SoknaEvents\Update\Slots::UI_FILES,true)||!in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true)){http_response_code(404);exit;}
 $lock=\SoknaEvents\Update\Slots::runtimeLock($root,false);$slot=new \SoknaEvents\Update\Slots($root);$slot->activeCore();$s=$slot->state();$parts=$slot->components($s['current'],$s['schema']);if(!$parts)throw new RuntimeException('assets');
 $file=$parts['ui'].'/'.$name;$mime=match(pathinfo($name,PATHINFO_EXTENSION)){'html'=>'text/html; charset=utf-8','js'=>'application/javascript; charset=utf-8','css'=>'text/css; charset=utf-8','png'=>'image/png'};
 header('Content-Type: '.$mime);header('Content-Length: '.filesize($file));if($_SERVER['REQUEST_METHOD']==='GET')readfile($file);
}catch(Throwable){http_response_code(503);header('Content-Type: text/plain; charset=utf-8');echo 'سامانه در وضعیت نگهداری است. از مسیر update.php استفاده کنید.';}
