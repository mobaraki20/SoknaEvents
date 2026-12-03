<?php
declare(strict_types=1);
require __DIR__.'/FileOtpStore.php';
use SoknaEvents\OtpLab\{OtpLab,FileOtpStore};
function check(string $name,bool $ok):void{if(!$ok)throw new RuntimeException($name);echo "PASS $name\n";}
function reject(callable $f,string $name):void{try{$f();}catch(Throwable){check($name,true);return;}throw new RuntimeException($name);}
$root=sys_get_temp_dir().'/sokna-otp-'.bin2hex(random_bytes(12));mkdir($root,0700);$clock=1800000000;$key=random_bytes(32);$nonce=bin2hex(random_bytes(32));$other=bin2hex(random_bytes(32));$phone='09120000000';$ip='192.0.2.1';
function store(string $name):array{global $root,$clock,$key;$p=$root.'/'.$name;mkdir($p,0700);$s=new FileOtpStore($p,static function()use(&$clock){return $clock;});$s->initialize();return [$p,$s,new OtpLab($s,$key)];}
try{
 [$p,$s,$otp]=store('base');$code=null;$calls=0;$sink=function($m,$c)use(&$code,&$calls){$code=$c;$calls++;if($m!=='+989120000000')throw new RuntimeException('unexpected mobile');};
 check('Persian Arabic international phone normalization',OtpLab::phone('۰۹۱۲۰۰۰۰۰۰۰')===OtpLab::phone('٠٩١٢٠٠٠٠٠٠٠')&&OtpLab::phone('00989120000000')==='+989120000000');
 reject(fn()=>OtpLab::phone('02112345678'),'invalid mobile rejected');reject(fn()=>new OtpLab($s,'short'),'weak key rejected');
 reject(fn()=>$otp->request($phone,$ip,'bad',$sink),'invalid browser binding');
 $id=$otp->request($phone,$ip,$nonce,$sink);check('challenge issued with six digit code',is_string($id)&&preg_match('/^[0-9]{6}$/D',$code)===1&&$calls===1);
 $raw=file_get_contents($p.'/challenges.json');$row=json_decode($raw,true)['rows'][$id];check('private state stores tags not phone IP or browser nonce',!str_contains($raw,$phone)&&!str_contains($raw,$ip)&&!str_contains($raw,$nonce)&&strlen($row['verifier'])===64&&$row['verifier']!==$code);
 check('state and lock mode 0600',(fileperms($p.'/challenges.json')&0777)===0600&&(fileperms($p.'/challenges.lock')&0777)===0600);
 check('resend cooldown and dispatch only once',$otp->request($phone,$ip,$nonce,$sink)===null&&$calls===1);
 check('wrong browser and mobile rejected',!$otp->verify($id,$phone,$other,$code)&&!$otp->verify($id,'09120000001',$nonce,$code));
 check('invalid proof format rejected',!$otp->verify($id,$phone,$nonce,'12345'));
 check('correct proof consumed once',$otp->verify($id,$phone,$nonce,$code)&&!$otp->verify($id,$phone,$nonce,$code));
 $clock+=60;$old=$otp->request($phone,$ip,$nonce,$sink);$oldcode=$code;$clock+=60;$new=$otp->request($phone,$ip,$nonce,$sink);check('new issue invalidates old challenge',!$otp->verify($old,$phone,$nonce,$oldcode)&&$otp->verify($new,$phone,$nonce,$code));
 $clock+=60;check('phone limit three per fifteen minutes',$otp->request($phone,$ip,$nonce,$sink)===null);
 $clock+=901;$id=$otp->request($phone,$ip,$nonce,$sink);$clock+=180;check('expires exactly at three minutes',!$otp->verify($id,$phone,$nonce,$code));
 $clock+=901;$id=$otp->request($phone,$ip,$nonce,$sink);$wrong=$code==='000000'?'111111':'000000';for($i=0;$i<5;$i++)if($otp->verify($id,$phone,$nonce,$wrong))throw new RuntimeException('wrong accepted');
 check('five wrong attempts block correct proof',!$otp->verify($id,$phone,$nonce,$code));$clock+=60;check('failure window blocks new challenge',$otp->request($phone,$ip,$nonce,$sink)===null);
 [$p2,$s2,$o2]=store('ip');$sink2=fn($p,$c)=>null;for($i=0;$i<10;$i++)if(!$o2->request('0913000000'.$i,$ip,$nonce,$sink2))throw new RuntimeException('unexpected quota');
 check('IP quota and mapped IPv4 equivalence',$o2->request('09140000000','::ffff:192.0.2.1',$nonce,$sink2)===null);
 [$p3,$s3,$o3]=store('global');for($i=0;$i<100;$i++)if(!$o3->request(sprintf('0915%07d',$i),'198.51.100.'.($i+1),$nonce,$sink2))throw new RuntimeException('unexpected global quota');
 check('global issuance quota',$o3->request('09160000000','203.0.113.1',$nonce,$sink2)===null);$clock+=3600;check('expiry pruning restores capacity',$o3->request('09160000000','203.0.113.1',$nonce,$sink2)!==null&&count(json_decode(file_get_contents($p3.'/challenges.json'),true)['rows'])===1);
 [$p4,$s4,$o4]=store('unknown');$dispatch=0;$id=$o4->request($phone,$ip,$nonce,function()use(&$dispatch){$dispatch++;throw new RuntimeException('unknown delivery');});check('unknown dispatch durable and no automatic retry',is_string($id)&&$dispatch===1&&$o4->request($phone,$ip,$nonce,$sink)===null);
 [$p5,$s5,$o5]=store('concurrent');$id=$o5->request($phone,$ip,$nonce,$sink);$children=[];
 for($i=0;$i<8;$i++){$pid=pcntl_fork();if($pid===0){$ok=$o5->verify($id,$phone,$nonce,$code);exit($ok?0:1);}if($pid<0)throw new RuntimeException('fork');$children[]=$pid;}
 $wins=0;foreach($children as $pid){pcntl_waitpid($pid,$st);if(pcntl_wifexited($st)&&pcntl_wexitstatus($st)===0)$wins++;}check('concurrent verification has exactly one winner',$wins===1);
 [$p6,$s6,$o6]=store('fault');$h=fopen($p6.'/challenges.lock','r+b');flock($h,LOCK_EX);reject(fn()=>$o6->request($phone,$ip,$nonce,$sink),'busy lock fails closed');flock($h,LOCK_UN);fclose($h);
 file_put_contents($p6.'/challenges.json','corrupt');reject(fn()=>$o6->request($phone,$ip,$nonce,$sink),'corrupt state fails closed');check('corruption not silently replaced',file_get_contents($p6.'/challenges.json')==='corrupt');
 unlink($p6.'/challenges.json');reject(fn()=>$o6->request($phone,$ip,$nonce,$sink),'missing initialized state fails closed');
 [$p7,$s7,$o7]=store('clock');$clock--;reject(fn()=>$o7->request($phone,$ip,$nonce,$sink),'clock reversal fails closed');$clock++;
 [$p8,$s8,$o8]=store('symlink');unlink($p8.'/challenges.json');symlink($p.'/challenges.json',$p8.'/challenges.json');reject(fn()=>$o8->request($phone,$ip,$nonce,$sink),'symlink state rejected');
 echo "LOCAL_OTP_QA_PASS\n";
}finally{if(getmypid()&&is_dir($root)){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $e){if($e->isLink()||$e->isFile())unlink($e->getPathname());else rmdir($e->getPathname());}rmdir($root);}}
