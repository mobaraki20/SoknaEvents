<?php
declare(strict_types=1);
namespace SoknaEvents\Recovery;
/** Dev26 RECOVERY_OPERATIONS_FA.md and maintenance backup policy, isolated from Cafe globals.
 * Pure planning: no filesystem deletion, no scheduled execution, no assumption that a download reached offsite. */
final class BackupPolicy {
 public const INTERVAL=21600, KEEP=28, RECOVERY_KEEP=5, HEARTBEAT=43200, OFFSITE=604800;
 private static function validTime(mixed $v,int $now):bool{return is_int($v)&&$v>0&&$v<=$now;}
 public static function status(int $now,?int $lastGood,?int $workerAt,string $workerStatus,?int $confirmedOffsite):array{
  $good=self::validTime($lastGood,$now);$worker=self::validTime($workerAt,$now);$offsite=self::validTime($confirmedOffsite,$now);
  return ['backup_due'=>!$good||$now-$lastGood>=self::INTERVAL,
   'worker_seen'=>$worker,'worker_active'=>$worker&&$now-$workerAt<=self::HEARTBEAT&&in_array($workerStatus,['completed','not_due'],true),
   'offsite_due'=>!$offsite||$now-$confirmedOffsite>=self::OFFSITE,
   'last_verified_at'=>$good?$lastGood:null];
 }
 /** Receipts must have already been matched to the files by the trusted inventory owner.
  * Retain all files if no verifiable good ordinary point. Keep at least one good internal point too.
  * Never delete from this function; application must revalidate last-good while holding exclusive lock. */
 public static function prunePlan(array $rows,int $now):array{
  $groups=['backup'=>[],'recovery'=>[]];$seen=[];
  foreach($rows as $r){
   if(!is_array($r)||!is_string($r['name']??null)||!preg_match('/^sokna-(backup|recovery)-[a-f0-9]{32}\.skb$/D',$r['name'],$m)||isset($seen[$r['name']])||!self::validTime($r['created_at']??null,$now)||!is_bool($r['verified']??null))throw new \RuntimeException('invalid backup inventory');
   $seen[$r['name']]=true;$groups[$m[1]][]=$r;
  }
  $keep=[];$remove=[];
  foreach($groups as $kind=>$list){
   usort($list,fn($a,$b)=>($b['created_at']<=>$a['created_at'])?:strcmp($b['name'],$a['name']));
   $good=null;foreach($list as $r)if($r['verified']){$good=$r['name'];break;}
   $limit=$kind==='backup'?self::KEEP:self::RECOVERY_KEEP;
   foreach($list as $i=>$r){
    if($good===null||$i<$limit||$r['name']===$good)$keep[]=$r['name'];else $remove[]=$r['name'];
   }
  }
  return ['retain'=>$keep,'eligible_for_prune'=>$remove];
 }
}
