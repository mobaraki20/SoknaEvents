<?php
declare(strict_types=1);
require __DIR__.'/PaymentDecision.php';
use SoknaEvents\Payment\PaymentDecision as P;
function check(string $n,bool $v):void{if(!$v)throw new RuntimeException($n);echo "PASS $n\n";}
function reject(callable $fn,string $n):void{try{$fn();}catch(RuntimeException){check($n,true);return;}throw new RuntimeException($n);}
$i=['id'=>str_repeat('a',32),'provider'=>'qa-provider','amount_irr'=>'250000','authority'=>'qa-authority','state'=>'pending','receipt'=>null];
$p=['intent'=>$i['id'],'provider'=>$i['provider'],'authority'=>$i['authority'],'outcome'=>'verified','amount_irr'=>'250000','receipt'=>'qa-receipt'];
$r=['status'=>'held','expires'=>2000,'amount_irr'=>'250000','receipt_count'=>0,'ticket_count'=>0];
$now=1000;
$decide=fn($ii=[],$pp=[],$rr=[])=>P::decide(array_replace($i,$ii),array_replace($p,$pp),array_replace($r,$rr),$now);
check('matching verified proof is only eligible for transactional commit',$decide()==='eligible_to_commit');
foreach(['intent'=>str_repeat('b',32),'provider'=>'other','authority'=>'other','amount_irr'=>'250001'] as $k=>$v)check('mismatched provider proof '.$k,$decide([],[$k=>$v])==='review');
foreach(['status'=>'expired','expires'=>1000,'amount_irr'=>'250001','receipt_count'=>1,'ticket_count'=>1] as $k=>$v)check('verified payment with incompatible reservation '.$k.' requires review',$decide([],[],[$k=>$v])==='review');
foreach(['cancelled','confirmed'] as $v)check('no automatic new credit on '.$v,$decide([],[],['status'=>$v])==='review');
$unknown=['outcome'=>'unknown','amount_irr'=>null,'receipt'=>null];$fail=['outcome'=>'definite_failure','amount_irr'=>null,'receipt'=>null];
check('network ambiguity not failure',$decide([],$unknown)==='unknown');
check('unknown can reconcile through later verified proof',$decide(['state'=>'unknown'])==='eligible_to_commit');
check('definite failure distinct from unknown',$decide([],$fail)==='failed');
check('late proof after definite failure goes to review',$decide(['state'=>'failed'])==='review');
check('failed retry does not create charge',$decide(['state'=>'failed'],$unknown)==='failed_unchanged');
check('review cannot silently auto credit',$decide(['state'=>'review'])==='review');
$c=['state'=>'credited','receipt'=>'qa-receipt'];
check('exact credited replay is no-op',$decide($c)==='credited_unchanged');
check('unknown after credit does not downgrade',$decide($c,$unknown)==='credited_unchanged');
check('contradictory failure after credit needs review',$decide($c,$fail)==='review');
check('different provider receipt after credit needs review',$decide($c,['receipt'=>'other'])==='review');
foreach([0,'0','0250000','1.5',250000,'100000000000000001'] as $v)reject(fn()=>$decide([],['amount_irr'=>$v]),'reject noncanonical proof amount '.json_encode($v));
reject(fn()=>$decide([],['outcome'=>'browser_success']),'browser success is not a verification outcome');
reject(fn()=>P::decide($i,$p+['paid'=>true],$r,$now),'unrecognized evidence field rejected');
reject(fn()=>$decide([],['receipt'=>null]),'verified proof requires provider receipt');
reject(fn()=>$decide(['state'=>'credited']),'credited state requires persisted receipt');
reject(fn()=>$decide([],['outcome'=>'unknown']),'unknown cannot masquerade as verified proof');
check('large exact integer-rial string not cast to float',P::decide(array_replace($i,['amount_irr'=>'100000000000000000']),array_replace($p,['amount_irr'=>'100000000000000000']),array_replace($r,['amount_irr'=>'100000000000000000']),$now)==='eligible_to_commit');
echo "LOCAL_PAYMENT_POLICY_QA_PASS\n";
