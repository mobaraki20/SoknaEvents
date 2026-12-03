<?php
declare(strict_types=1);
require __DIR__.'/BackupPolicy.php';
use SoknaEvents\Recovery\BackupPolicy as P;
function t(string $s,bool $ok):void{if(!$ok)throw new RuntimeException($s);echo "PASS $s\n";}
$now=1800000000;
t('six hour exact boundary',!P::status($now,$now-21599,null,'unknown',null)['backup_due']&&P::status($now,$now-21600,null,'unknown',null)['backup_due']);
t('unseen or future backup never healthy',P::status($now,null,null,'unknown',null)['backup_due']&&P::status($now,$now+1,null,'unknown',null)['backup_due']);
t('worker twelve hour exact boundary',P::status($now,$now,$now-43200,'not_due',null)['worker_active']&&!P::status($now,$now,$now-43201,'completed',null)['worker_active']);
t('failed or unknown heartbeat not active',!P::status($now,$now,$now,'failed',null)['worker_active']&&!P::status($now,$now,$now,'unknown',null)['worker_active']);
t('seven day offsite confirmation boundary',!P::status($now,$now,$now,'completed',$now-604799)['offsite_due']&&P::status($now,$now,$now,'completed',$now-604800)['offsite_due']);
t('no confirmed offsite never falsely safe',P::status($now,$now,$now,'completed',null)['offsite_due']);
$rows=[];for($i=0;$i<32;$i++)$rows[]=['name'=>sprintf('sokna-backup-%032x.skb',$i),'created_at'=>$now-$i,'verified'=>$i===30];
for($i=0;$i<7;$i++)$rows[]=['name'=>sprintf('sokna-recovery-%032x.skb',$i),'created_at'=>$now-$i,'verified'=>$i===6];
$plan=P::prunePlan($rows,$now);
t('retains 28 latest plus older known-good',count(array_filter($plan['retain'],fn($v)=>str_contains($v,'-backup-')))===29&&in_array(sprintf('sokna-backup-%032x.skb',30),$plan['retain'],true));
t('retains five internal points plus older known-good',count(array_filter($plan['retain'],fn($v)=>str_contains($v,'-recovery-')))===6&&in_array(sprintf('sokna-recovery-%032x.skb',6),$plan['retain'],true));
t('no verified backup means no deletion',P::prunePlan(array_map(fn($r)=>array_replace($r,['verified'=>false]),$rows),$now)['eligible_for_prune']===[]);
try{P::prunePlan([['name'=>'../../file','created_at'=>$now,'verified'=>true]],$now);throw new LogicException('unsafe path accepted');}catch(RuntimeException){t('rejects unsafe inventory paths',true);}
echo "DEV26_POLICY_ADAPTED_PASS\n";
