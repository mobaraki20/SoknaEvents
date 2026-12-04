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
 require $root.'/control/Slots.php';
 $lock=\SoknaEvents\Update\Slots::runtimeLock($root,false);$slot=new \SoknaEvents\Update\Slots($root);$dir=$slot->activeCore();
 require $dir.'/TransactionCore.php';require $dir.'/Installer.php';require $dir.'/PortableWeb.php';
 $i=new \SoknaEvents\Install\Installer($root);$cfg=$i->readPrivate('config.json');
 if($cfg['origin']!==$origin||$cfg['prefix']!==$prefix||$cfg['db']['db_name']!=='sokna_checkout_browser')throw new RuntimeException('fixture only');
 $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);$name=str_starts_with($path,$prefix.'/')?substr($path,strlen($prefix)+1):'';
 header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');
 if(in_array($name,\SoknaEvents\Update\Slots::UI_FILES,true)&&$_SERVER['REQUEST_METHOD']==='GET'){
  $parts=$slot->components('baseline',$cfg['schema']);$mime=match(pathinfo($name,PATHINFO_EXTENSION)){'html'=>'text/html; charset=utf-8','js'=>'application/javascript; charset=utf-8','css'=>'text/css; charset=utf-8','png'=>'image/png'};
  header('Content-Type: '.$mime);readfile($parts['ui'].'/'.$name);exit;
 }
 if(!str_starts_with($name,'api/')){http_response_code(404);exit;}
 [$db,$payment]=\SoknaEvents\Install\Installer::installedConnection($cfg,$dir.'/schema.sql');$c=new \SoknaEvents\SharedHost\TransactionCore($db,$payment);$ring=new \SoknaEvents\TicketKeyring($cfg['keys'],'initial');
 require $dir.'/CustomerRuntime.php';require $dir.'/ProviderSettings.php';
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
   $record('send.json',['link'=>$m[0]]);
   return [200,json_encode(['return'=>['status'=>200],'entries'=>[['messageid'=>22222,'status'=>1]]])];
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
 $services=\SoknaEvents\SmsLab\ProviderSettings::assemble($cfg,$c,$ring,$sms,['merchant_id'=>$merchant],$smsTransport,$payTransport);
 if(str_starts_with($name,'api/customer/'))\SoknaEvents\OtpLab\CustomerRuntime::web($root,$cfg,$c,$ring,$services['sender'],$services['payment'],$services['sms'])->serve();
 (new \SoknaEvents\SharedHost\PortableWeb($c,$ring,$origin,$prefix,$root.'/sessions',$root.'/media',$cfg['dummy'],$cfg['rate'],null,null,null,false,true,true))->serve();
}catch(Throwable){http_response_code(503);header('Content-Type: application/json');echo '{"error":"fixture unavailable"}';}
