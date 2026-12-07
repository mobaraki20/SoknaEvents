<?php
declare(strict_types=1);
namespace SoknaEvents\Update;
use RuntimeException;use Throwable;
require_once (defined('SOKNA_FIXED_CONTROL')?SOKNA_FIXED_CONTROL:__DIR__).'/Slots.php';
require_once __DIR__.'/MigrationControl.php';
/** Independent control; no application classes loaded for status or rollback. */
final class Control {
 public const ROUTINE_ABI=1;
 public const ROUTINE_MIGRATION_ABI=1;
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
  return ['migration_phase'=>$j['phase']??null,'migration_next'=>$j['next']??null,'phase'=>$j?'migration_pending':$s['phase'],'current'=>$s['current'],'previous'=>$s['previous'],'candidate'=>$s['candidate'],'current_files_verified'=>$healthy,'current_identity'=>$healthy&&method_exists($this->slots,'displayIdentity')?$this->slots->displayIdentity($s['current'],$s['schema']):null,'candidate_identity'=>method_exists($this->slots,'displayIdentity')?$this->slots->displayIdentity($s['candidate'],$s['schema']):null,'previous_identity'=>method_exists($this->slots,'displayIdentity')?$this->slots->displayIdentity($s['previous'],$s['schema']):null,'recovery_recorded'=>$s['recovery']!==null||$j!==null];
 }
 public function execute(string $action,?string $archive=null):array{
  $lock=Slots::runtimeLock($this->root,true);
  try{return $this->executeLocked($action,$archive,$lock);}finally{flock($lock,LOCK_UN);fclose($lock);}
 }
 /** Both dispatchers use this exact engine. Routine authorization and job checks run
  * while the dispatcher owns the same runtime lock; never load the old core before probe. */
 public function executeLocked(string $action,?string $archive,$lock):array{
  $path=$this->root.'/runtime.lock';$a=is_resource($lock)?fstat($lock):false;$b=!is_link($path)?@lstat($path):false;
  if(!$a||!$b||$a['dev']!==$b['dev']||$a['ino']!==$b['ino']||($a['mode']&0170077)!==0100000||!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('maintenance_busy');
  if($action==='status')return $this->status();
   if($action==='rollback'){$this->slots->rollback();return $this->status();}
   $cfg=$this->privateJson('config.json');$s=$this->slots->state();
   $migration=new MigrationControl($this->root);$j=(new MigrationJournal($this->root))->state();
   if($j!==null){
    if($action==='migrate'){$migration->advance($cfg);return $this->status();}
    if($action==='probe'){$migration->publish($cfg);return $this->status();}
    throw new RuntimeException('database recovery required');
   }
   if(($cfg['schema']??null)!==$s['schema'])throw new RuntimeException('schema contract');
   if($action==='stage'){
    if($archive===null)throw new RuntimeException('archive required');$this->slots->activeCore();$this->slots->stage($archive);return $this->status();
   }
   if($action==='prepare'){
    if($s['phase']!=='staged')throw new RuntimeException('not staged');
    $m=$this->slots->candidateManifest($s['candidate']);if($m['mode']==='migration'){$migration->prepare($cfg,$m);return $this->status();}
    $dir=$this->slots->activeCore();
    require_once $dir.'/TransactionCore.php';require_once $dir.'/Installer.php';require_once $dir.'/BackupWorker.php';
    [$p]=\SoknaEvents\Install\Installer::installedConnection($cfg,$dir.'/schema.sql');
    $r=\SoknaEvents\Recovery\BackupWorker::recoveryPoint($p,$this->root,$cfg);$this->slots->beginProbe($r['receipt']);
    return $this->status();
   }
   if($action==='probe'){
    $dir=$this->slots->probeCore();
    require_once $dir.'/TransactionCore.php';require_once $dir.'/Installer.php';require_once $dir.'/PortableWeb.php';require_once $dir.'/BackupWorker.php';
    [$p,$paymentSchema]=\SoknaEvents\Install\Installer::installedConnection($cfg,$dir.'/schema.sql');$core=new \SoknaEvents\SharedHost\TransactionCore($p,$paymentSchema);
    $p->exec('SET TRANSACTION READ ONLY');$p->beginTransaction();
    try{
     $brand=$core->publishedBrand();$events=$core->publishedEvents();
     $ok=isset($brand['display_name'])&&is_array($events)&&(int)$p->query('SELECT COUNT(*) FROM users')->fetchColumn()>=1&&(int)$p->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn()===preg_match_all('/^CREATE TABLE [a-z_]+ \(/m',file_get_contents($dir.'/schema.sql'));
     $p->rollBack();
    }finally{if($p->inTransaction())$p->rollBack();}
    $this->slots->completeProbe(fn($path)=>$path===$dir&&$ok);return $this->status();
   }
   throw new RuntimeException('invalid action');
 }
}
