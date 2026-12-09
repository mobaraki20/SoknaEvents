<?php
declare(strict_types=1);
// Standalone loopback CI fixture; NOT the distributable front controller.
// Uses exact unpacked package classes/assets and a deterministic in-process fake provider.
if(PHP_SAPI!=='cli-server'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'){http_response_code(404);exit;}
ini_set('display_errors','0');
try{
 $origin=getenv('SOKNA_QA_ORIGIN');$root=getenv('SOKNA_QA_ROOT');$fixture=getenv('SOKNA_QA_FIXTURE');$prefix='/events';
 if(!preg_match('~^https://localhost:[0-9]{1,5}$~D',$origin)||($_SERVER['HTTP_HOST']??'')!==substr($origin,8)||realpath($fixture)!==$fixture||(fileperms($fixture)&0077)!==0)throw new RuntimeException('fixture only');
 $_SERVER['HTTPS']='on'; // The separate loopback TLS proxy terminates HTTPS for this test.
 $web=dirname($root).'/web';if(realpath($web)!==$web)throw new RuntimeException('fixture only');
 $_SERVER['DOCUMENT_ROOT']=$web;
 $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);$name=str_starts_with($path,$prefix.'/')?substr($path,strlen($prefix)+1):'';
 if(in_array($name,['release-guard.js','install.css'],true)&&$_SERVER['REQUEST_METHOD']==='GET'){
  header('Content-Type: '.($name==='release-guard.js'?'application/javascript':'text/css'));readfile($web.'/'.$name);exit;
 }
 if(preg_match('/^[a-z0-9-]+\.(?:html|js|css|png)$/D',$name)){
  $_SERVER['SCRIPT_NAME']=$prefix.'/asset.php';require $web.'/asset.php';exit;
 }
 if(!str_starts_with($name,'api/')){http_response_code(404);exit;}
 $_SERVER['SCRIPT_NAME']=$prefix.'/api.php';
 if(!str_starts_with($name,'api/customer/')){require $web.'/api.php';exit;}
 require $web.'/bootstrap.php';
 sokna_dispatch(static function($installedRoot,$cfg,$c,$ring)use($root,$fixture,$origin,$prefix){
 if($installedRoot!==$root||$cfg['origin']!==$origin||$cfg['prefix']!==$prefix||$cfg['db']['db_name']!=='sokna_checkout_browser')throw new RuntimeException('fixture only');
 $dir=sokna_core($root);require_once $dir.'/ProviderSettings.php';
 $record=static function(string $n,array $v)use($fixture){$old=umask(0077);try{file_put_contents($fixture.'/'.$n,json_encode($v,JSON_THROW_ON_ERROR));}finally{umask($old);}};
 $sms=['api_key'=>str_repeat('Q',32),'otp_template'=>'qa-template','sender'=>'10004346'];$merchant='00000000-0000-4000-8000-000000000001';$auth='A'.str_repeat('7',35);
 $smsTransport=static function($url,$form,$method='POST')use($record,$sms,$fixture,$origin,$prefix){
  parse_str($form,$v);$base='https://api.kavenegar.com/v1/'.$sms['api_key'].'/';
  if($url===$base.'verify/lookup.json'&&$method==='POST'&&$v['template']==='qa-template'){
   $record('otp.json',['mobile'=>$v['receptor'],'code'=>$v['token']]);
   return [200,json_encode(['return'=>['status'=>200],'entries'=>[['messageid'=>11111,'status'=>1]]])];
  }
  if($url===$base.'sms/send.json'&&$method==='POST'&&$v['sender']===$sms['sender']&&$v['receptor']==='09120000000'){
   if(is_file($fixture.'/send.json'))throw new RuntimeException('duplicate synthetic dispatch');
   $pattern='~'.preg_quote($origin.$prefix.'/events-public.html#ticket=','~').'[a-f0-9]{32}$~D';
   if(!preg_match($pattern,$v['message'],$m))throw new RuntimeException('fixture link');
   if(getenv('SOKNA_QA_SEAT_CHECKOUT')==='1'&&(!str_contains($v['message'],'جایگاه:')||!str_contains($v['message'],'A / 1')||!str_contains($v['message'],'A / 2')))throw new RuntimeException('fixture seat delivery');$record('send.json',['link'=>$m[0],'seat_labels'=>str_contains($v['message'],'جایگاه:')]);
   return [200,json_encode(['return'=>['status'=>200],'entries'=>[['messageid'=>22222,'status'=>1]]])];
  }
  // Separate bounded response adapter for the ordinary free-event history fixture.
  // Existing one-attempt paid-purchase assertions above remain unchanged.
  if(getenv('SOKNA_QA_SEAT_CHECKOUT')==='1'&&$url===$base.'sms/send.json'&&$method==='POST'&&$v['sender']===$sms['sender']&&$v['receptor']==='09160000003'){
   $pattern='~'.preg_quote($origin.$prefix.'/events-public.html#ticket=','~').'[a-f0-9]{32}$~D';
   if(!preg_match($pattern,$v['message'],$m)||$v['message']!==\SoknaEvents\SmsLab\SmsContract::ticketMessage($m[0]))throw new RuntimeException('fixture link');
   $files=glob($fixture.'/history-receipt-*.json');$n=count($files);
   $name='history-receipt-'.hash('sha256',$v['message']).'.json';
   if($n>=21||is_file($fixture.'/'.$name))throw new RuntimeException('unexpected synthetic history dispatch');
   $record($name,['ordinal'=>$n+1]);
   return [200,json_encode(['return'=>['status'=>200],'entries'=>[['messageid'=>33000+$n,'status'=>1]]])];
  }
  if($url===$base.'sms/status.json'&&$method==='GET'&&$v===['messageid'=>'22222']){
   $record('status.json',['checked'=>true]);return [200,json_encode(['return'=>['status'=>200],'entries'=>[['messageid'=>22222,'status'=>10]]])];
  }
  throw new RuntimeException('unexpected synthetic SMS request');
 };
 $payTransport=static function($url,$raw)use($record,$merchant,$auth,$fixture,$origin,$prefix){
  $b=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
  if($b['merchant_id']!==$merchant||$b['amount']!==125000)throw new RuntimeException('fixture amount');
  if($url==='https://api.zarinpal.com/pg/v4/payment/request.json'){
   if(is_file($fixture.'/payment-start.json')||$b['currency']!=='IRR'||$b['callback_url']!==$origin.$prefix.'/events-public.html')throw new RuntimeException('fixture dispatch');
   $record('payment-start.json',['started'=>true]);return [200,json_encode(['data'=>['code'=>100,'authority'=>$auth],'errors'=>[]])];
  }
  if($url==='https://api.zarinpal.com/pg/v4/payment/verify.json'&&$b['authority']===$auth){
   $record('payment-verify.json',['verified'=>true]);return [200,json_encode(['data'=>['code'=>100,'ref_id'=>54321],'errors'=>[]])];
  }
  throw new RuntimeException('unexpected synthetic gateway request');
 };
 return \SoknaEvents\SmsLab\ProviderSettings::assemble($cfg,$c,$ring,$sms,['merchant_id'=>$merchant],$smsTransport,$payTransport);
 });
}catch(Throwable){http_response_code(503);header('Content-Type: application/json');echo '{"error":"fixture unavailable"}';}
