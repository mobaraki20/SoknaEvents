<?php
declare(strict_types=1);
// LAB ONLY. Strict loopback fixture; never copy this router into production.
use SoknaEvents\AccountLab\AccountLab;
if(getenv('SOKNA_ACCOUNT_LAB')!=='YES'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'||PHP_SAPI!=='cli-server'){http_response_code(404);exit;}
$origin=getenv('SOKNA_ACCOUNT_ORIGIN');$dsn=getenv('SOKNA_PDO_DSN');$private=getenv('SOKNA_ACCOUNT_PRIVATE');
if(!is_string($origin)||!preg_match('~^http://127\.0\.0\.1:[0-9]+$~D',$origin)||'http://'.($_SERVER['HTTP_HOST']??'')!==$origin||!is_string($dsn)||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_[a-z0-9_]+$/D',$dsn)||!is_string($private)||!is_dir($private)||!is_string($real=realpath($private))||str_starts_with($real,realpath(__DIR__).DIRECTORY_SEPARATOR)||$real===realpath(__DIR__)|| (fileperms($real)&077)!==0){http_response_code(404);exit;}
$path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);$method=$_SERVER['REQUEST_METHOD']??'';
if($method==='GET'&&in_array($path,['/account.html','/account.js','/tokens.css','/components.css','/staff.css','/events.css','/brand-icon.png','/Vazirmatn.woff2'],true))return false;
header('Cache-Control: no-store');header('Content-Type: application/json; charset=utf-8');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');
function reply(int $status,array $body):never{http_response_code($status);echo json_encode($body,JSON_THROW_ON_ERROR);exit;}
function cookieLab(string $name,string $value,int $expires=0):void{setcookie($name,$value,['expires'=>$expires,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);}
function valid(string $v):bool{return preg_match('/^[0-9a-f]{64}$/D',$v)===1;}
if(!in_array($path,['/api/account/session','/api/account/request','/api/account/login','/api/account/logout','/api/account/tickets'],true))reply(404,['error'=>'unavailable']);
try{
 require __DIR__.'/../src/AccountLab.php';$key=file_get_contents($real.'/key');if(!is_string($key)||strlen($key)!==32)throw new RuntimeException('fixture unavailable');
 $pdo=new PDO($dsn,'events_account_qa','disposable-account-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);$svc=new AccountLab($pdo,$key);
 $nonce=$_COOKIE['__Host-sokna_account_lab_browser']??'';$token=$_COOKIE['__Host-sokna_account_lab_session']??'';
 if(!is_string($nonce)||!is_string($token))reply(400,['error'=>'invalid']);
 if($method==='GET'&&$path==='/api/account/session'){
  if(!valid($nonce)){$nonce=AccountLab::nonce();cookieLab('__Host-sokna_account_lab_browser',$nonce);}
  reply(200,['authenticated'=>$svc->session($token,$nonce)!==null,'csrf'=>$svc->csrf($nonce)]);
 }
 if($method!=='POST'||$path==='/api/account/session')reply(405,['error'=>'unavailable']);
 if(($_SERVER['HTTP_ORIGIN']??'')!==$origin||($_SERVER['CONTENT_TYPE']??'')!=='application/json'||!valid($nonce)||!hash_equals($svc->csrf($nonce),$_SERVER['HTTP_X_CSRF']??''))reply(403,['error'=>'forbidden']);
 $raw=file_get_contents('php://input',false,null,0,2049);if(!is_string($raw)||strlen($raw)>2048)reply(400,['error'=>'invalid']);
 try{$body=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}catch(JsonException){reply(400,['error'=>'invalid']);}
 if(!is_array($body))reply(400,['error'=>'invalid']);$keys=array_keys($body);sort($keys);
 if($path==='/api/account/tickets'){
  if($keys!==['after']||($body['after']!==null&&(!is_string($body['after'])||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$body['after']))))reply(400,['error'=>'invalid']);
  if(!valid($token))reply(403,['error'=>'unavailable']);
  require __DIR__.'/../src/MyTicketsLab.php';
  try{reply(200,(new SoknaEvents\AccountLab\MyTicketsLab($pdo,$key))->page($token,$nonce,$body['after']));}catch(PDOException $ex){if($ex->getCode()==='42501')reply(403,['error'=>'unavailable']);throw $ex;}
 }
 if($path==='/api/account/request'){
  if($keys!==['mobile']||!is_string($body['mobile'])||strlen($body['mobile'])>64)reply(400,['error'=>'invalid']);
  // Disposable sink file is private, not served by HTTP and contains synthetic codes only.
  try{$id=$svc->request($body['mobile'],$_SERVER['REMOTE_ADDR'],$nonce,function($phone,$code)use($real){if(file_put_contents($real.'/sink',json_encode(['phone'=>$phone,'code'=>$code],JSON_THROW_ON_ERROR),LOCK_EX)===false)throw new RuntimeException('fixture sink');});}catch(RuntimeException){reply(400,['error'=>'unavailable']);}
  // Same shape on throttled request; never expose whether an account exists.
  reply(200,['challenge'=>$id??'00000000-0000-4000-8000-000000000000']);
 }
 if($path==='/api/account/login'){
  if($keys!==['challenge','code','mobile']||!is_string($body['challenge'])||!is_string($body['code'])||!is_string($body['mobile'])||strlen($body['mobile'])>64||strlen($body['challenge'])>36||strlen($body['code'])!==6)reply(400,['error'=>'invalid']);
  $login=$svc->login($body['challenge'],$body['mobile'],$nonce,$body['code']);if($login===null)reply(400,['error'=>'verification_failed']);
  cookieLab('__Host-sokna_account_lab_session',$login['token']);reply(200,['authenticated'=>true]);
 }
 if($keys!==[])reply(400,['error'=>'invalid']);$svc->logout($token,$nonce);cookieLab('__Host-sokna_account_lab_session','',time()-3600);cookieLab('__Host-sokna_account_lab_browser','',time()-3600);reply(200,['authenticated'=>false]);
}catch(Throwable){reply(503,['error'=>'unavailable']);}
