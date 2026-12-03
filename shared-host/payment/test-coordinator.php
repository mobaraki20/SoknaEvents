<?php
declare(strict_types=1);
require __DIR__.'/PaymentCoordinator.php';
use SoknaEvents\Payment\{PaymentCoordinator,PaymentGateway};
function check(string $n,bool $v):void{if(!$v)throw new RuntimeException($n);echo "PASS $n\n";}
function reject(callable $f,string $n):void{try{$f();}catch(RuntimeException){check($n,true);return;}throw new RuntimeException($n);}
final class FakeGateway implements PaymentGateway {
 public int $calls=0,$verifications=0;public bool $failStart=false,$failVerify=false;public array $last=[];public array $verification=[];
 public function initiate(array $r):array{$this->calls++;$this->last=$r;if($this->failStart)throw new RuntimeException('timeout');return ['authority'=>'synthetic-authority'];}
 public function verify(array $r):array{$this->verifications++;$this->last=$r;if($this->failVerify)throw new RuntimeException('timeout');return $this->verification;}
}
$g=new FakeGateway();$res='00000000-0000-4000-8000-000000000001';$id=str_repeat('a',32);$key=str_repeat('b',32);$phone='+989120000000';$provider='qa-provider';
$s=['intent'=>$id,'reservation'=>$res,'amount_irr'=>'250000','state'=>'prepared','review'=>false];$auth=null;$proof=null;$allowClaim=true;
$prepare=function($p,$r,$k,$pr)use(&$s,$phone,$res,$key,$provider){if([$p,$r,$k,$pr]!==[$phone,$res,$key,$provider])throw new RuntimeException('owner');return $s;};
$claim=function($i)use(&$s,&$allowClaim,$id){if($i!==$id||$s['state']!=='prepared'||!$allowClaim)return false;$s['state']='dispatching';return true;};
$bind=function($i,$p,$a)use(&$s,&$auth,$id,$provider){if($i!==$id||$p!==$provider||$s['state']!=='dispatching')throw new RuntimeException('bind');$auth=$a;$s['state']='pending';return $s;};
$desc=function($i)use(&$auth,$id,$provider){return ['intent'=>$i,'provider'=>$provider,'authority'=>$auth,'amount_irr'=>'250000'];};
$rec=function($i,$p)use(&$proof,$id,&$s){if($i!==$id)throw new RuntimeException('intent');$proof=$p;return $s;};
$c=new PaymentCoordinator($provider,$g,$prepare,$claim,$bind,$desc,$rec);
reject(fn()=>$c->start('wrong',$res,$key),'ownership error prevents any provider call');check('no dispatch on wrong owner',$g->calls===0);
$allowClaim=false;check('failed durable claim never calls gateway',$c->start($phone,$res,$key)['state']==='prepared'&&$g->calls===0);$allowClaim=true;
$g->failStart=true;check('initiation timeout preserves dispatching state',$c->start($phone,$res,$key)['state']==='dispatching'&&$g->calls===1);
check('ambiguous start is not retried',$c->start($phone,$res,$key)['state']==='dispatching'&&$g->calls===1);
reject(fn()=>$c->refresh($id),'no authority means no verification call');check('no verification on incomplete coordinates',$g->verifications===0);
$s['state']='prepared';$g->failStart=false;check('successful initiation uses server intent and integer rial amount',$c->start($phone,$res,$key)['state']==='pending'&&$g->last===['intent'=>$id,'provider'=>$provider,'amount_irr'=>'250000']&&$auth==='synthetic-authority');
check('pending start does not dispatch again',$c->start($phone,$res,$key)['state']==='pending'&&$g->calls===2);
$g->failVerify=true;$c->refresh($id);check('verification timeout delegates unknown proof only',$proof===['intent'=>$id,'provider'=>$provider,'authority'=>$auth,'outcome'=>'unknown','amount_irr'=>null,'receipt'=>null]);
check('verification uses persisted coordinates',$g->last===['intent'=>$id,'provider'=>$provider,'authority'=>$auth,'amount_irr'=>'250000']);
$g->failVerify=false;$g->verification=['intent'=>$id,'provider'=>$provider,'authority'=>$auth,'outcome'=>'verified','amount_irr'=>'250000','receipt'=>'synthetic-receipt'];$c->refresh($id);check('verified evidence passed to transaction adapter without browser claim',$proof===$g->verification);
reject(fn()=>$c->refresh('bad'),'malformed intent rejected');
$other=new PaymentCoordinator('other-provider',$g,$prepare,$claim,$bind,$desc,$rec);reject(fn()=>$other->refresh($id),'provider mismatch prevents verification');
$s['state']='review';$s['review']=true;check('review start never automatically redispatches',$c->start($phone,$res,$key)['state']==='review'&&$g->calls===2);
echo "LOCAL_PAYMENT_COORDINATOR_QA_PASS\n";
