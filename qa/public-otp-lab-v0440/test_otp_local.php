<?php
declare(strict_types=1);
require __DIR__.'/../src/OtpLab.php';
use SoknaEvents\OtpLab\{OtpLab,OtpStore};
final class FakeStore implements OtpStore {
 public array $rows=[];public bool $allow=true;public bool $fail=false;public int $consumes=0;
 public function issue(string $id,string $phone,string $ip,string $browser,string $verifier):bool {if($this->fail)throw new RuntimeException('fixture secret');if(!$this->allow)return false;$this->rows[$id]=[$phone,$ip,$browser,$verifier];return true;}
 public function consume(string $id,string $phone,string $browser,string $verifier):bool{$this->consumes++;if($this->fail)throw new RuntimeException('fixture secret');$r=$this->rows[$id]??null;if(!$r||$r[0]!==$phone||$r[2]!==$browser||!hash_equals($r[3],$verifier))return false;unset($this->rows[$id]);return true;}
}
$checks=[];function check(string $n,bool $b):void{global $checks;$checks[]=['name'=>$n,'passed'=>$b];if(!$b)throw new RuntimeException($n);}
function rejects(callable $fn):bool{try{$fn();return false;}catch(RuntimeException){return true;}}
$s=new FakeStore;$key=random_bytes(32);$otp=new OtpLab($s,$key);$nonce=bin2hex(random_bytes(32));$mobile='09000000001';$code=null;$calls=0;$sink=function($m,$c)use(&$code,&$calls){$calls++;$code=$c;check('canonical synthetic destination '.$calls,$m==='+989000000001');};
try {
 foreach(['09000000001','+989000000001','00989000000001','۰۹۰۰۰۰۰۰۰۰۱','٠٩٠٠٠٠٠٠٠٠١'] as $i=>$v)check('canonical phone '.$i,OtpLab::phone($v)==='+989000000001');
 foreach(['02112345678','0900000000','+1234567890','0900 000 0001','09000000001\n'] as $i=>$v)check('invalid phone '.$i,rejects(fn()=>OtpLab::phone($v)));
 check('short key rejected',rejects(fn()=>new OtpLab($s,'short')));
 $id=$otp->request($mobile,'192.0.2.1',$nonce,$sink);check('random challenge UUID',is_string($id)&&preg_match('/^[0-9a-f-]{36}$/D',$id)===1);check('six digit OTP internal only',is_string($code)&&preg_match('/^[0-9]{6}$/D',$code)===1&&$id!==$code);
 $row=$s->rows[$id];check('stored values keyed tags only',count(array_filter($row,fn($v)=>preg_match('/^[0-9a-f]{64}$/D',$v)))===4&&!in_array($mobile,$row,true)&&!in_array($code,$row,true));
 $bad=$code==='000000'?'111111':'000000';check('wrong code rejected',!$otp->verify($id,$mobile,$nonce,$bad));check('wrong browser rejected',!$otp->verify($id,$mobile,bin2hex(random_bytes(32)),$code));check('wrong phone rejected',!$otp->verify($id,'09000000002',$nonce,$code));
 $before=$s->consumes;check('bad format no consume',!$otp->verify($id,$mobile,$nonce,'12')&&$s->consumes===$before);
 check('correct proof accepted with canonical variant',$otp->verify($id,'+989000000001',$nonce,$code));check('fake replay denied',!$otp->verify($id,$mobile,$nonce,$code));
 $s->allow=false;$before=$calls;check('rate denial never sends',$otp->request($mobile,'192.0.2.1',$nonce,$sink)===null&&$calls===$before);$s->allow=true;
 $s->fail=true;try{$otp->request($mobile,'192.0.2.1',$nonce,$sink);check('store failure safe',false);}catch(RuntimeException $e){check('store failure safe',$e->getMessage()==='otp store unavailable'&&$calls===$before);}check('verify store failure closed',!$otp->verify($id,$mobile,$nonce,$code));$s->fail=false;
 check('invalid browser rejected',rejects(fn()=>$otp->request($mobile,'192.0.2.1','bad',$sink)));check('invalid IP rejected',rejects(fn()=>$otp->request($mobile,'bogus',$nonce,$sink)));
 $a=$otp->request($mobile,'192.0.2.1',$nonce,$sink);$b=$otp->request($mobile,'::ffff:192.0.2.1',$nonce,$sink);check('mapped IPv4 same tag',$s->rows[$a][1]===$s->rows[$b][1]);check('independent challenge verifier',$a!==$b&&$s->rows[$a][3]!==$s->rows[$b][3]);
 $a=$otp->request($mobile,'2001:db8:abcd:1234::1',$nonce,$sink);$b=$otp->request($mobile,'2001:db8:abcd:1234::2',$nonce,$sink);check('IPv6 prefix grouped',$s->rows[$a][1]===$s->rows[$b][1]);
 $n=0;$id=$otp->request($mobile,'192.0.2.1',$nonce,function()use(&$n){$n++;throw new RuntimeException('synthetic unknown');});check('unknown dispatch single attempt',$n===1&&isset($s->rows[$id]));
} finally {file_put_contents(__DIR__.'/../results/otp-local-results.json',json_encode(['scope'=>'PHP with synthetic in-memory store only; SQL policies not tested here','checks'=>$checks,'all_pass'=>!in_array(false,array_column($checks,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo count($checks)." checks\n";}
