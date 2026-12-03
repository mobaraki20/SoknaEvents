<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO; use RuntimeException; use Throwable;
use SoknaEvents\AccountLab\{AccountLab,ContinuityLab,MyTicketsLab,OwnerTicketDetailLab,OwnerTicketMaterialLab};
use SoknaEvents\OtpLab\OtpLab;
require_once __DIR__.'/AccountLab.php';
require_once __DIR__.'/ContinuityLab.php';
require_once __DIR__.'/MyTicketsLab.php';
require_once __DIR__.'/OwnerTicketDetailLab.php';
require_once __DIR__.'/OwnerTicketMaterialLab.php';
/** Lab-only audience boundary. No OTP-only login, external sender, claim or checkout. Optional separately scoped owner material. */
final class AudienceWeb {
 private const NONCE='sokna_audience_nonce_qa';
 private const TOKEN='sokna_audience_token_qa';
 private const FUNCTIONS=['otp_lab_issue(uuid,text,text,text,text)','account_lab_login(uuid,text,text,text,text,text)','account_lab_session(text,text)','account_lab_logout(text,text)','account_lab_tickets(text,text,uuid,integer)','account_lab_ticket_detail(text,text,uuid)'];
 public static function settings(array $c,string $root,string $config):?array {
  // Partial or malformed optional configuration must never stop staff or catalog.
  foreach(['audience_db_password','audience_key','audience_sink_dir'] as $k)if(!isset($c[$k])||!is_string($c[$k])||$c[$k]===''||str_contains($c[$k],"\0"))return null;
  $key=base64_decode($c['audience_key'],true);if($key===false||strlen($key)!==32||base64_encode($key)!==$c['audience_key'])return null;
  $dir=realpath($c['audience_sink_dir']);if($dir===false||is_link($c['audience_sink_dir'])||!is_dir($dir)||!is_writable($dir)||(fileperms($dir)&0777)!==0700)return null;
  foreach([$root,$c['session_dir'],$c['media_dir']??null] as $v)if(is_string($v)&&($dir===$v||str_starts_with($dir,$v.DIRECTORY_SEPARATOR)||str_starts_with($v,$dir.DIRECTORY_SEPARATOR)))return null;
  if(str_starts_with($config,$dir.DIRECTORY_SEPARATOR))return null;
   $out=['audience_db_password'=>$c['audience_db_password'],'audience_key'=>$c['audience_key'],'audience_sink_dir'=>$dir];
  $m=$c['audience_material_db_password']??null;if(is_string($m)&&$m!==''&&!str_contains($m,"\0"))$out['audience_material_db_password']=$m;
  return $out;
 }
 private static function connect(array $c,bool $material=false):PDO {
  $role=$material?'events_owner_material_qa':'events_account_qa';
  $password=$c[$material?'audience_material_db_password':'audience_db_password']??null;if(!is_string($password))throw new RuntimeException('optional role unavailable');
  $p=new PDO($c['dsn'],$role,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>3]);
  $p->exec("SET statement_timeout='3000ms'; SET lock_timeout='1000ms'; SET search_path=pg_catalog");
  $safe=$p->query(<<<'SQL'
SELECT CASE WHEN current_user IN ('events_account_qa','events_owner_material_qa') AND session_user=current_user
 AND NOT rolsuper AND NOT rolcreaterole AND NOT rolcreatedb AND NOT rolbypassrls AND NOT rolreplication AND NOT rolinherit
 AND NOT EXISTS(SELECT 1 FROM pg_auth_members WHERE member=pg_roles.oid)
 AND has_schema_privilege(current_user,'events_core','USAGE') AND NOT has_schema_privilege(current_user,'events_core','CREATE')
 AND NOT has_database_privilege(current_user,current_database(),'CREATE,TEMP')
 AND NOT EXISTS(SELECT 1 FROM pg_namespace n WHERE has_schema_privilege(current_user,n.oid,'CREATE'))
 AND to_regprocedure('events_core.account_lab_login(uuid,text,text,text,text)') IS NULL
 AND NOT EXISTS(SELECT 1 FROM pg_class t JOIN pg_namespace n ON n.oid=t.relnamespace WHERE n.nspname='events_core' AND t.relkind IN ('r','p','v','m','f') AND (has_table_privilege(current_user,t.oid,'SELECT,INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER') OR has_any_column_privilege(current_user,t.oid,'SELECT,INSERT,UPDATE,REFERENCES')))
 AND NOT EXISTS(SELECT 1 FROM pg_class t JOIN pg_namespace n ON n.oid=t.relnamespace WHERE n.nspname='events_core' AND t.relkind='S' AND has_sequence_privilege(current_user,t.oid,'USAGE,SELECT,UPDATE'))
 THEN 1 ELSE 0 END FROM pg_roles WHERE rolname=current_user
SQL)->fetchColumn();
  if((int)$safe!==1||$p->query('SELECT current_user')->fetchColumn()!==$role)throw new RuntimeException('unsafe audience role');
  // Account and material roles have separate exact function allowlists. No direct table or sequence access.
  $rows=$p->query("SELECT f.oid::text AS oid,o.rolname AS owner,f.prosecdef AS definer FROM pg_proc f JOIN pg_namespace n ON n.oid=f.pronamespace JOIN pg_roles o ON o.oid=f.proowner WHERE n.nspname='events_core' AND has_function_privilege(current_user,f.oid,'EXECUTE')")->fetchAll(PDO::FETCH_ASSOC);
  $actual=[];foreach($rows as $r){if($r['owner']!=='events_owner'||$r['definer']!==true)throw new RuntimeException('unsafe function');$actual[]=$r['oid'];}
  $expected=[];$s=$p->prepare('SELECT to_regprocedure(?)::oid::text');foreach($material?['account_lab_ticket_material(text,text,uuid,uuid)']:self::FUNCTIONS as $f){$s->execute(['events_core.'.$f]);$id=$s->fetchColumn();if(!is_string($id))throw new RuntimeException('missing function');$expected[]=$id;}
  sort($actual);sort($expected);if($actual!==$expected)throw new RuntimeException('unsafe audience grants');
  return $p;
 }
 private static function valid(mixed $v):bool{return is_string($v)&&preg_match('/^[0-9a-f]{64}$/D',$v)===1;}
 private static function uuid(mixed $v):bool{return is_string($v)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v)===1;}
 private static function cookie(string $name,string $v,int $expires=0):void {if(!setcookie($name,$v,['expires'=>$expires,'path'=>'/api/account/','secure'=>false,'httponly'=>true,'samesite'=>'Strict']))throw new RuntimeException('cookie unavailable');}
 private static function reply(int $status,array $body):never {http_response_code($status);header('Content-Type: application/json; charset=utf-8');echo json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;}
 private static function exact(array $b,array $keys):bool{return !array_diff(array_keys($b),$keys)&&!array_diff($keys,array_keys($b));}
 private static function phone(mixed $v):?string {if(!is_string($v)||strlen($v)>40)return null;try{$v=OtpLab::phone($v);}catch(Throwable){return null;}return preg_match('/^\+989000000[0-9]{3}$/D',$v)?$v:null;}
 private static function safeList(array $p):array {
  if(!self::exact($p,['rows','next'])||!is_array($p['rows'])||!array_is_list($p['rows'])||count($p['rows'])>20||($p['next']!==null&&!self::uuid($p['next'])))throw new RuntimeException('invalid list');
  foreach($p['rows'] as $r)if(!is_array($r)||!self::exact($r,['id','booking_code','quantity','status','event_status','title','venue','starts_at','ticket_status'])||!self::uuid($r['id'])||!is_int($r['quantity'])||$r['quantity']<1||array_filter($r,fn($v)=>!is_scalar($v)))throw new RuntimeException('invalid row');
  return $p;
 }
 public static function serve(array $c):never {
  header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
  $path=$_SERVER['REQUEST_URI']??'';$method=$_SERVER['REQUEST_METHOD']??'';
  if(!in_array($path,['/api/account/session','/api/account/request','/api/account/login','/api/account/logout','/api/account/tickets','/api/account/detail','/api/account/material'],true)||($path==='/api/account/material'&&!isset($c['audience_material_db_password'])))self::reply(404,['error'=>'unavailable']);
  if($method!==($path==='/api/account/session'?'GET':'POST'))self::reply(405,['error'=>'method']);
  if(!isset($c['audience_db_password'],$c['audience_key'],$c['audience_sink_dir']))self::reply(503,['error'=>'unavailable']);
  try {
   $p=self::connect($c);$key=base64_decode($c['audience_key'],true);$svc=new AccountLab($p,$key);
   $nonce=$_COOKIE[self::NONCE]??'';$token=$_COOKIE[self::TOKEN]??'';
   if($path==='/api/account/session'){
    if(($_SERVER['CONTENT_LENGTH']??'0')!=='0'||isset($_SERVER['HTTP_TRANSFER_ENCODING']))self::reply(400,['error'=>'invalid']);
    if(!self::valid($nonce)){$nonce=AccountLab::nonce();self::cookie(self::NONCE,$nonce);self::cookie(self::TOKEN,'',time()-3600);$token='';}
    $auth=self::valid($token)&&$svc->session($token,$nonce)!==null;
    if(!$auth&&$token!=='')self::cookie(self::TOKEN,'',time()-3600);
    self::reply(200,['authenticated'=>$auth,'csrf'=>$svc->csrf($nonce)]);
   }
   if(($_SERVER['HTTP_ORIGIN']??'')!==$c['origin']||!self::valid($nonce)||!hash_equals($svc->csrf($nonce),$_SERVER['HTTP_X_CSRF']??''))self::reply(403,['error'=>'unavailable']);
   if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')self::reply(415,['error'=>'content_type']);
   $raw=file_get_contents('php://input',false,null,0,4097);if($raw===false||strlen($raw)>4096)self::reply(413,['error'=>'body_size']);
   try{$b=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}catch(Throwable){self::reply(400,['error'=>'invalid']);}
   if(!is_array($b)||(array_is_list($b)&&$b!==[]))self::reply(400,['error'=>'invalid']);
   $auth=self::valid($token)&&$svc->session($token,$nonce)!==null;
   if($path==='/api/account/request'){
    if($auth)self::reply(409,['error'=>'already_authenticated']);
    if(!self::exact($b,['mobile'])||($mobile=self::phone($b['mobile']))===null)self::reply(400,['error'=>'invalid']);
    $code=null;$id=$svc->request($mobile,'127.0.0.1',$nonce,function($m,$v)use(&$code){$code=$v;});
    if($id===null||$code===null)self::reply(429,['error'=>'unavailable']);
    // Disposable fake sink only: no HTTP endpoint, no real sender, no OTP in response or logs.
    $file=$c['audience_sink_dir'].'/'.$id.'.otp';$old=umask(0077);try{$f=fopen($file,'xb');if($f===false)throw new RuntimeException('sink unavailable');try{if(fwrite($f,$code)!==6)throw new RuntimeException('sink unavailable');}finally{fclose($f);}}finally{umask($old);unset($code);}
    self::reply(200,['challenge'=>$id]);
   }
   if($path==='/api/account/login'){
    if($auth)self::reply(409,['error'=>'already_authenticated']);
    if(!self::exact($b,['challenge','mobile','code','secret'])||!self::uuid($b['challenge'])||($mobile=self::phone($b['mobile']))===null||!is_string($b['code'])||!is_string($b['secret'])||!ContinuityLab::validSecret($b['secret']))self::reply(400,['error'=>'invalid']);
    $login=(new ContinuityLab($p,$key))->login($b['challenge'],$mobile,$nonce,$b['code'],$b['secret']);
    if($login===null)self::reply(400,['error'=>'invalid']);
    self::cookie(self::TOKEN,$login['token']);self::reply(200,['authenticated'=>true]);
   }
   if(!$auth)self::reply(403,['error'=>'unavailable']);
   if($path==='/api/account/logout'){
    if($b!==[])self::reply(400,['error'=>'invalid']);$svc->logout($token,$nonce);self::cookie(self::TOKEN,'',time()-3600);self::cookie(self::NONCE,'',time()-3600);self::reply(200,['authenticated'=>false]);
   }
   if($path==='/api/account/tickets'){
    if(!self::exact($b,['after'])||($b['after']!==null&&!self::uuid($b['after'])))self::reply(400,['error'=>'invalid']);
    try{$list=(new MyTicketsLab($p,$key))->page($token,$nonce,$b['after']);}catch(\PDOException $e){if($e->getCode()==='42501')self::reply(403,['error'=>'unavailable']);throw $e;}
    self::reply(200,self::safeList($list));
   }
   if($path==='/api/account/material'){
    if(!self::exact($b,['event','reservation'])||!self::uuid($b['event'])||!self::uuid($b['reservation']))self::reply(400,['error'=>'invalid']);
    $material=(new OwnerTicketMaterialLab(self::connect($c,true),$key,Bootstrap::keyring($c)))->retrieve($token,$nonce,$b['event'],$b['reservation']);
    if($material===null)self::reply(404,['error'=>'unavailable']);
    self::reply(200,$material);
   }
   if(!self::exact($b,['reservation'])||!self::uuid($b['reservation']))self::reply(400,['error'=>'invalid']);
   $detail=(new OwnerTicketDetailLab($p,$key))->detail($token,$nonce,$b['reservation']);if($detail===null)self::reply(404,['error'=>'unavailable']);
   if(!self::exact($detail,['reservation','event','booking_code','title','venue','starts_at','quantity','remaining','status','event_status','ticket_status','image_available'])||!self::uuid($detail['event'])||array_filter($detail,fn($v)=>!is_scalar($v)))throw new RuntimeException('invalid detail');
   // The advisory flag is not authorization. Probe the independent role, then revalidate ownership in the material transaction.
   $detail['image_available']=$detail['image_available']===true&&isset($c['audience_material_db_password']);
   if($detail['image_available']){try{self::connect($c,true);}catch(Throwable){$detail['image_available']=false;}}
   self::reply(200,$detail);
  }catch(Throwable){self::reply(503,['error'=>'unavailable']);}
 }
}
