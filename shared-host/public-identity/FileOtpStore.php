<?php
declare(strict_types=1);
namespace SoknaEvents\OtpLab;
use RuntimeException;
require_once __DIR__.'/OtpLab.php';
/** Portable ephemeral challenge store; not a customer account or purchase ledger.
 * One private directory per installation; local filesystem with reliable flock/rename.
 * No network while locked. Missing or corrupt initialized state fails closed. */
final class FileOtpStore implements OtpStore {
 private const LIMIT=200;
 private const MAX_BYTES=262144;
 private string $state;
 private string $lock;
 public function __construct(private string $dir,private ?\Closure $clock=null){
  if(realpath($dir)!==$dir||!is_dir($dir)||is_link($dir)||(fileperms($dir)&0077)!==0)throw new RuntimeException('otp private directory');
  $this->state=$dir.'/challenges.json';$this->lock=$dir.'/challenges.lock';
 }
 private function now():int{$n=$this->clock?($this->clock)():time();if(!is_int($n)||$n<1)throw new RuntimeException('otp clock');return $n;}
 private static function tag(string $v):bool{return preg_match('/^[a-f0-9]{64}$/D',$v)===1;}
 private static function id(string $v):bool{return preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',$v)===1;}
 private function atomic(callable $fn,bool $init=false):mixed{
  if(is_link($this->lock))throw new RuntimeException('otp lock');
  $old=umask(0077);try{$h=fopen($this->lock,$init?'x+b':'r+b');}finally{umask($old);}
  if(!$h)throw new RuntimeException('otp lock');
  try{
   if(!flock($h,LOCK_EX|LOCK_NB)||(fileperms($this->lock)&0077)!==0||realpath($this->lock)!==$this->lock)throw new RuntimeException('otp busy');
   $n=$this->now();
   if($init){if(file_exists($this->state)||is_link($this->state))throw new RuntimeException('otp already initialized');$d=['format'=>1,'clock'=>$n,'rows'=>[]];}
   else{
    clearstatcache(true,$this->state);
    if(!is_file($this->state)||is_link($this->state)||realpath($this->state)!==$this->state||(fileperms($this->state)&0077)!==0||filesize($this->state)>self::MAX_BYTES)throw new RuntimeException('otp state unavailable');
    $d=json_decode(file_get_contents($this->state),true,16,JSON_THROW_ON_ERROR);
    if(!is_array($d)||($d['format']??null)!==1||!is_int($d['clock']??null)||$d['clock']>$n||!is_array($d['rows']??null)||count($d['rows'])>self::LIMIT)throw new RuntimeException('otp state invalid');
    foreach($d['rows'] as $id=>$r){
     if(!self::id($id)||!is_array($r)||count($r)!==8)throw new RuntimeException('otp state invalid');
     foreach(['phone','ip','browser','verifier'] as $k)if(!is_string($r[$k]??null)||!self::tag($r[$k]))throw new RuntimeException('otp state invalid');
     if(!is_int($r['issued']??null)||$r['issued']<1||$r['issued']>$d['clock']||!is_int($r['failures']??null)||$r['failures']<0||$r['failures']>5||!is_int($r['last_failure']??null)||($r['failures']===0)!==($r['last_failure']===0)||$r['last_failure']>$d['clock']||($r['failures']>0&&$r['last_failure']<$r['issued'])||!in_array($r['state']??null,['open','invalid','used'],true))throw new RuntimeException('otp state invalid');
     if($r['issued']<=$n-3600)unset($d['rows'][$id]);
    }
   }
   $result=$fn($d['rows'],$n);$d['clock']=$n;$this->publish($d);return $result;
  }finally{flock($h,LOCK_UN);fclose($h);}
 }
 private function publish(array $d):void{
  $raw=json_encode($d,JSON_THROW_ON_ERROR);if(strlen($raw)>self::MAX_BYTES)throw new RuntimeException('otp state limit');
  $tmp=$this->dir.'/.otp-'.bin2hex(random_bytes(16));$old=umask(0077);try{$h=fopen($tmp,'xb');}finally{umask($old);}
  if(!$h)throw new RuntimeException('otp write');
  try{try{if(fwrite($h,$raw)!==strlen($raw)||!fflush($h)||!fsync($h))throw new RuntimeException('otp write');}finally{fclose($h);}
   if(is_link($this->state)||!rename($tmp,$this->state))throw new RuntimeException('otp publish');
  }finally{if(is_file($tmp))unlink($tmp);}
 }
 /** Explicit provisioning only, never on a public request. */
 public function initialize():void{$this->atomic(fn(array &$rows,int $n)=>null,true);}
 public function issue(string $id,string $phone,string $ip,string $browser,string $verifier):bool{
  if(!self::id($id)||!self::tag($phone)||!self::tag($ip)||!self::tag($browser)||!self::tag($verifier))return false;
  return $this->atomic(function(array &$rows,int $n)use($id,$phone,$ip,$browser,$verifier):bool{
   if(isset($rows[$id])||count($rows)>=100)return false;
   $phoneCount=$ipCount=$fail=0;
   foreach($rows as $r){
    if($r['phone']===$phone){if($r['issued']>$n-60)return false;if($r['issued']>$n-900)$phoneCount++;if($r['last_failure']>$n-900)$fail+=$r['failures'];}
    if($r['ip']===$ip&&$r['issued']>$n-900)$ipCount++;
   }
   if($phoneCount>=3||$ipCount>=10||$fail>=5)return false;
   // A successfully issued replacement also invalidates the previous challenge in this browser, even for a different phone.
   foreach($rows as &$r)if(($r['phone']===$phone||$r['browser']===$browser)&&$r['state']==='open')$r['state']='invalid';unset($r);
   $rows[$id]=['phone'=>$phone,'ip'=>$ip,'browser'=>$browser,'verifier'=>$verifier,'issued'=>$n,'failures'=>0,'last_failure'=>0,'state'=>'open'];return true;
  });
 }
 public function consume(string $id,string $phone,string $browser,string $verifier):bool{
  if(!self::id($id)||!self::tag($phone)||!self::tag($browser)||!self::tag($verifier))return false;
  return $this->atomic(function(array &$rows,int $n)use($id,$phone,$browser,$verifier):bool{
   $r=$rows[$id]??null;if(!$r||$r['phone']!==$phone||$r['browser']!==$browser||$r['state']!=='open'||$r['issued']+180<=$n)return false;
   $phoneFail=$ipFail=0;foreach($rows as $v)if($v['last_failure']>$n-900){if($v['phone']===$phone)$phoneFail+=$v['failures'];if($v['ip']===$r['ip'])$ipFail+=$v['failures'];}
   if($phoneFail>=5||$ipFail>=30||$r['failures']>=5)return false;
   if(!hash_equals($r['verifier'],$verifier)){$rows[$id]['failures']++;$rows[$id]['last_failure']=$n;return false;}
   $rows[$id]['state']='used';return true;
  });
 }
}
