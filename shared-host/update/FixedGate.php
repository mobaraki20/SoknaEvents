<?php
declare(strict_types=1);
namespace SoknaEvents\Update;
use RuntimeException;use Throwable;
require_once __DIR__.'/Slots.php';
require_once __DIR__.'/MigrationJournal.php';
/** Independent control; no application classes loaded for status or rollback. */
final class FixedGate {
 private Slots $slots;
 public function __construct(private string $root){$this->slots=new Slots($root);}
 private function privateJson(string $name,int $limit=65536):array{
  $path=$this->root.'/'.$name;
  if(!is_file($path)||is_link($path)||realpath($path)!==$path||(fileperms($path)&0077)!==0||filesize($path)>$limit)throw new RuntimeException('control unavailable');
  $d=json_decode(file_get_contents($path),true,32,JSON_THROW_ON_ERROR);if(!is_array($d))throw new RuntimeException('control unavailable');return $d;
 }
 /** 256-bit independent recovery credential. Invalid attempts are rate limited;
  * a correct credential is not locked out by an unauthenticated flood. */
 public function authorize(string $token,string $origin,string $prefix):void{
  $cfg=$this->privateJson('config.json');if(($cfg['origin']??null)!==$origin||($cfg['prefix']??null)!==$prefix)throw new RuntimeException('control unavailable');
  $gate=$this->privateJson('update-recovery.json',1024);
  if(preg_match('/^[a-f0-9]{64}$/D',$token)&&is_string($gate['sha256']??null)&&hash_equals($gate['sha256'],hash('sha256',$token)))return;
  $p=$this->root.'/update-attempts';if(is_link($p))throw new RuntimeException('unauthorized');
  $old=umask(0077);try{$h=@fopen($p,'c+b');}finally{umask($old);}
  if(!$h||!flock($h,LOCK_EX|LOCK_NB)){if($h)fclose($h);throw new RuntimeException('rate limited');}
  try{$raw=stream_get_contents($h,1024);$a=json_decode($raw?:'{}',true);$now=time();$start=$a['start']??0;$n=$a['n']??0;
   if(!is_int($start)||!is_int($n)||$start>$now||$now-$start>=300){$start=$now;$n=0;}
   if($n>=5)throw new RuntimeException('rate limited');
   rewind($h);ftruncate($h,0);fwrite($h,json_encode(['start'=>$start,'n'=>$n+1],JSON_THROW_ON_ERROR));fflush($h);
  }finally{flock($h,LOCK_UN);fclose($h);}
  throw new RuntimeException('unauthorized');
 }
 public function status():array{
  $s=$this->slots->state();$healthy=false;
  try{$this->slots->verifySlot($s['current'],$s['schema']);$healthy=true;}catch(Throwable){}
  $j=(new MigrationJournal($this->root))->state();
  return ['migration_phase'=>$j['phase']??null,'migration_next'=>$j['next']??null,'phase'=>$j?'migration_pending':$s['phase'],'current'=>$s['current'],'previous'=>$s['previous'],'candidate'=>$s['candidate'],'current_files_verified'=>$healthy,'current_identity'=>$healthy?$this->slots->displayIdentity($s['current'],$s['schema']):null,'candidate_identity'=>$this->slots->displayIdentity($s['candidate'],$s['schema']),'previous_identity'=>$this->slots->displayIdentity($s['previous'],$s['schema']),'recovery_recorded'=>$s['recovery']!==null||$j!==null];
 }
}
