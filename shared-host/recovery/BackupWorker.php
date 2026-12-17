<?php
declare(strict_types=1);
namespace SoknaEvents\Recovery;
use RuntimeException;use Throwable;use PDO;use SoknaEvents\Install\Installer;
require_once __DIR__.'/Maintenance.php';
require_once __DIR__.'/BackupPolicy.php';
/** Dev26-style worker heartbeat and verified sidecar. Host scheduling is optional.
 * The vault is for local automatic copies only; portable exports use a separate user passphrase. */
final class BackupWorker {
 private static function read(string $path):?array{
  if(!is_file($path)||is_link($path)||(fileperms($path)&0077)!==0||filesize($path)>16384)return null;
  try{$d=json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR);return is_array($d)?$d:null;}catch(Throwable){return null;}
 }
 private static function inventory(string $root,bool $recovery=false):array{
  $store=$root.'/backups';Maintenance::privateDir($store);$rows=[];$count=0;
  foreach(new \DirectoryIterator($store) as $entry){
   if($entry->isDot())continue;if(++$count>4096)throw new RuntimeException('backup inventory limit');
   $n=$entry->getFilename();$pattern=$recovery?'/^sokna-recovery-[a-f0-9]{32}\.skb\.json$/D':'/^sokna-backup-[a-f0-9]{32}\.skb\.json$/D';if(!preg_match($pattern,$n))continue;
   $r=self::read($store.'/'.$n);$file=substr($n,0,-5);$path=$store.'/'.$file;
   if(!$r||($r['name']??null)!==$file||($r['verified']??null)!==true||!in_array($r['kind']??null,$recovery?['recovery']:['manual','automatic'],true)||!is_int($r['created_at']??null)||$r['created_at']<1||$r['created_at']>time()||!is_int($r['bytes']??null)||$r['bytes']<1||!is_string($r['sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$r['sha256']))continue;
   if(!is_file($path)||is_link($path)||(fileperms($path)&0077)!==0||filesize($path)!==$r['bytes']||(isset($r['modified_at'])&&filemtime($path)!==$r['modified_at']))continue;
   $rows[]=$r;
  }
  usort($rows,fn($a,$b)=>($b['created_at']<=>$a['created_at'])?:strcmp($b['name'],$a['name']));return $rows;
 }
 private static function vault(string $root,bool $create):array{
  $path=$root.'/backup-vault.json';$d=self::read($path);
  if(!$d&&$create&&!file_exists($path)&&!is_link($path)){
   // Never silently replace a lost vault if any automatic receipt or unknown archive exists.
   $known=[];foreach(self::inventory($root) as $r){if($r['kind']==='automatic')throw new RuntimeException('backup vault unavailable');$known[$r['name']]=true;}
   foreach(new \DirectoryIterator($root.'/backups') as $f)if(preg_match('/^sokna-(?:backup|recovery)-[a-f0-9]{32}\.skb$/D',$f->getFilename())&&!isset($known[$f->getFilename()]))throw new RuntimeException('backup vault unavailable');
   $key=bin2hex(random_bytes(32));$d=['format'=>1,'password'=>$key,'id'=>hash('sha256',$key)];Maintenance::writePrivate($path,$d);
  }
  if(!$d||($d['format']??null)!==1||!is_string($d['password']??null)||!preg_match('/^[a-f0-9]{64}$/D',$d['password'])||($d['id']??null)!==hash('sha256',$d['password']))throw new RuntimeException('backup vault unavailable');
  return $d;
 }
 /** Verifies the actual current encrypted bytes, not just the sidecar. */
 private static function lastAutomatic(string $root,array $vault,array $rows,?string $schema=null):?array{
  foreach($rows as $r)if($r['kind']==='automatic'&&($schema===null||($r['schema']??null)===$schema)&&($r['vault_id']??null)===$vault['id']&&hash_equals($r['sha256'],hash_file('sha256',$root.'/backups/'.$r['name'])))return $r;
  return null;
 }
 public static function status(string $root):array{
  $rows=self::inventory($root);$last=$rows[0]['created_at']??null;$worker=self::workerHeartbeat($root);
  $cfg=self::read($root.'/config.json')??[];$schema=$cfg['schema']??null;
  $portable=self::read($root.'/last-portable.json');$offsite=self::read($root.'/offsite-confirmation.json');
  if(($portable['schema']??null)!==$schema)$portable=null;
  if(($offsite['schema']??null)!==$schema)$offsite=null;
  $s=BackupPolicy::status(time(),$last,$worker['last_run_at']??null,$worker['status']??'unknown',$offsite['created_at']??null);
  // Sidecar indicates prior verified creation, not a fresh full revalidation.
  $available=false;
  try{$vault=self::vault($root,false);foreach($rows as $r)if($r['kind']==='automatic'&&($r['schema']??null)===$schema&&($r['vault_id']??null)===$vault['id']){$available=true;break;}}catch(RuntimeException){}
  if(!$available)$s['worker_active']=false;
  $post=null;try{$post=self::postMigrationReceipt($root,$cfg,false);}catch(RuntimeException){}
  return $s+['request_trigger_available'=>defined('SOKNA_REQUEST_BACKUP')&&SOKNA_REQUEST_BACKUP===1,'post_migration_export_available'=>$post!==null,'post_migration_created_at'=>$post['created_at']??null,'worker_status'=>$worker['status']??'unknown','count'=>count($rows),'automatic_export_available'=>$available,'last_portable'=>$portable,'offsite_confirmation'=>$offsite];
 }
 /** A killed process cannot execute catch/finally. A durable running marker
  * is interrupted only when its private worker lock is demonstrably free.
  * Re-read under lock to avoid mistaking concurrent completion for interruption. */
 private static function workerHeartbeat(string $root):?array{
  $path=$root.'/backup-worker.json';$h=self::read($path);if(($h['status']??null)!=='running')return $h;
  $p=$root.'/backup-worker.lock';clearstatcache(true,$p);
  if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0)return $h+['lock_unverified'=>true];
  $f=@fopen($p,'rb');if(!$f)return $h+['lock_unverified'=>true];
  try{$a=fstat($f);$b=lstat($p);if(!$a||!$b||$a['dev']!==$b['dev']||$a['ino']!==$b['ino']||($b['mode']&0170000)!==0100000||($b['mode']&0077)!==0)return $h+['lock_unverified'=>true];
   if(!flock($f,LOCK_SH|LOCK_NB))return $h;
   $h=self::read($path);if(($h['status']??null)==='running')$h['status']='interrupted';return $h;
  }finally{fclose($f);}
 }
 private static function heartbeat(string $root,string $status):void{
  Maintenance::writePrivate($root.'/backup-worker.json',['format'=>1,'last_run_at'=>time(),'status'=>$status],true);
 }
 /** Track exactly one automatic capture workspace, never discover or remove
  * unowned work directories. Caller holds the worker AND runtime locks. */
 private static function rememberScratch(string $root,string $work):void{
  $store=$root.'/backups';Maintenance::privateDir($store);Maintenance::privateDir($work);
  $name=basename($work);$st=lstat($work);$parent=lstat($store);
  if(dirname($work)!==$store||!preg_match('/^work-[a-f0-9]{32}$/D',$name)||!$st||!$parent||$st['uid']!==$parent['uid']||$st['dev']!==$parent['dev']||count(scandir($work))!==2)throw new RuntimeException('worker scratch identity');
  Maintenance::writePrivate($root.'/backup-worker-scratch.json',['format'=>1,'name'=>$name,'device'=>(string)$st['dev'],'inode'=>(string)$st['ino'],'owner'=>(string)$st['uid']]);
 }
 /** Only the explicitly recorded private inode can be cleaned. Validate the
  * entire directory before removing anything; preserve unknown evidence. */
 private static function recoverScratch(string $root):void{
  $marker=$root.'/backup-worker-scratch.json';clearstatcache(true,$marker);
  if(!file_exists($marker)&&!is_link($marker))return;
  $store=$root.'/backups';Maintenance::privateDir($store);$parent=lstat($store);$ms=lstat($marker);$m=self::read($marker);
  if(!$parent||!$ms||($ms['mode']&0170000)!==0100000||($ms['mode']&0077)!==0||$ms['uid']!==$parent['uid']||$ms['nlink']!==1||!$m||count($m)!==5||($m['format']??null)!==1||!is_string($m['name']??null)||!preg_match('/^work-[a-f0-9]{32}$/D',$m['name'])||($m['device']??null)!==(string)$parent['dev']||($m['owner']??null)!==(string)$parent['uid']||!is_string($m['inode']??null)||!preg_match('/^[0-9]+$/D',$m['inode']))throw new RuntimeException('worker scratch identity');
  $work=$store.'/'.$m['name'];clearstatcache(true,$work);
  if(file_exists($work)||is_link($work)){
   Maintenance::privateDir($work);$st=lstat($work);
   if(!$st||($st['mode']&0170000)!==0040000||(string)$st['dev']!==$m['device']||(string)$st['ino']!==$m['inode']||(string)$st['uid']!==$m['owner'])throw new RuntimeException('worker scratch identity');
   $tables=[...BusinessSnapshot::TABLES,'payment_intents','payment_observations','ticket_sms_attempts','venue_layouts','event_seating','seat_allocations','contact_profiles','contact_reservations'];
   $schema=file_get_contents(__DIR__.'/schema.sql');if(!is_string($schema))throw new RuntimeException('worker scratch schema');preg_match_all('/^CREATE TABLE (ext_[a-z0-9_]{1,58}) \(/m',$schema,$m);$tables=array_values(array_unique([...$tables,...$m[1]]));if(count($tables)>256)throw new RuntimeException('worker scratch entries');
   $allowed=['payload.zip','backup.skb','verify.zip','keys.json',...array_map(fn($t)=>$t.'.rows',$tables)];
   $entries=scandir($work);if($entries===false||count($entries)>264)throw new RuntimeException('worker scratch entries');
   foreach($entries as $n){if($n==='.'||$n==='..')continue;$p=$work.'/'.$n;clearstatcache(true,$p);$f=lstat($p);
    // libzip may leave its own same-directory temporary archive at close.
    $recognized=in_array($n,$allowed,true)||preg_match('/^payload\.zip\.[A-Za-z0-9]{6}$/D',$n)===1;
    if(!$recognized||!$f||($f['mode']&0170000)!==0100000||($f['mode']&0077)!==0||$f['nlink']!==1||$f['uid']!==$st['uid']||$f['dev']!==$st['dev']||realpath($p)!==$p)throw new RuntimeException('worker scratch entries');
   }
   Maintenance::clean($work);clearstatcache(true,$work);
   if(file_exists($work)||is_link($work))throw new RuntimeException('worker scratch cleanup');
  }
  if(!unlink($marker))throw new RuntimeException('worker scratch marker');
 }
 /** Prune only recognized receipts after successfully producing a new valid automatic backup.
  * Retain the newest actual good point of each kind; do not touch orphan files. */
 private static function prune(string $root,array $vault):void{
  $rows=self::inventory($root);$goodAuto=self::lastAutomatic($root,$vault,$rows);if(!$goodAuto)return;
  $goodManual=null;foreach($rows as $r)if($r['kind']==='manual'&&hash_equals($r['sha256'],hash_file('sha256',$root.'/backups/'.$r['name']))){$goodManual=$r['name'];break;}
  $plan=BackupPolicy::prunePlan(array_map(fn($r)=>['name'=>$r['name'],'created_at'=>$r['created_at'],'verified'=>$r['name']===$goodAuto['name']||$r['name']===$goodManual],$rows),time());
  // Protect latest portable backup as well as local automatic point.
  foreach($plan['eligible_for_prune'] as $name){
   if($name===$goodAuto['name']||$name===$goodManual)continue;$path=$root.'/backups/'.$name;
   if(is_link($path)||is_link($path.'.json')||!is_file($path)||!is_file($path.'.json'))continue;
   // A crash cannot make a partially removed file appear as a verified backup.
   $q=$path.'.prune-'.bin2hex(random_bytes(8));if(!rename($path,$q))throw new RuntimeException('backup retention');
   if(!unlink($path.'.json')||!unlink($q))throw new RuntimeException('backup retention');
  }
 }
 /** A successful manager session request may trigger this same worker.
  * Cheap due check only; actual encrypted bytes and vault are verified by run().
  * A quiet host cannot execute PHP without a request or host scheduler. */
 public static function requestDue(string $root):bool{
  try{$w=self::workerHeartbeat($root);$now=time();if(is_int($w['last_run_at']??null)&&$w['last_run_at']<=$now&&$now-$w['last_run_at']<300)return false;
   $cfg=(new Installer($root))->readPrivate('config.json');$v=self::read($root.'/backup-vault.json');
   foreach(self::inventory($root) as $r)if($r['kind']==='automatic'&&($r['schema']??null)===$cfg['schema']&&is_string($v['id']??null)&&($r['vault_id']??null)===$v['id']&&$now-$r['created_at']<BackupPolicy::INTERVAL)return false;
   return true;
  }catch(Throwable){return false;}
 }
 /** Run from private CLI or an authenticated, due request after the runtime
  * lock is promoted and the active core is rechecked. No external credentials. */
 public static function run(string $root,$ownedRuntimeLock=null):string{
  Maintenance::privateDir($root);$file=$root.'/backup-worker.lock';if(is_link($file))throw new RuntimeException('worker lock');
  $old=umask(0077);try{$worker=fopen($file,'c+b');}finally{umask($old);}
  if(!$worker||!flock($worker,LOCK_EX|LOCK_NB)){if($worker)fclose($worker);return 'busy';}
  $lock=null;
  try{
   try{$lock=$ownedRuntimeLock??Maintenance::lock($root,true);}catch(RuntimeException){self::heartbeat($root,'busy');return 'busy';}
   self::recoverScratch($root);
   $i=new Installer($root);if(!$i->installed())throw new RuntimeException('not installed');$cfg=$i->readPrivate('config.json');
   if($cfg['release']!==Installer::RELEASE)throw new RuntimeException('release mismatch');
   $vault=self::vault($root,true);$latest=self::lastAutomatic($root,$vault,self::inventory($root),$cfg['schema']);
   if($latest&&time()-$latest['created_at']<BackupPolicy::INTERVAL){self::heartbeat($root,'not_due');return 'not_due';}
   self::heartbeat($root,'running');
   [$p]=Installer::installedConnection($cfg,__DIR__.'/schema.sql');Maintenance::capture($p,$root,$cfg,$vault['password'],'automatic',$vault['id'],fn(string $work)=>self::rememberScratch($root,$work));
   self::recoverScratch($root);
   self::prune($root,$vault);self::heartbeat($root,'completed');return 'completed';
  }catch(Throwable $e){self::heartbeat($root,'failed');throw $e;}
  finally{if($ownedRuntimeLock===null&&is_resource($lock)){flock($lock,LOCK_UN);fclose($lock);}flock($worker,LOCK_UN);fclose($worker);}
 }
 /** Rewrap the last actual good automatic snapshot without changing its timestamp or data.
  * Caller owns exclusive runtime lock and must reauthenticate manager. */
 public static function exportAutomatic(string $root,array $cfg,string $password):array{
  maintenance_secure_backup_validate_passphrase($password);$vault=self::vault($root,false);
  $r=self::lastAutomatic($root,$vault,self::inventory($root),$cfg['schema']);if(!$r)throw new RuntimeException('automatic backup unavailable');
  return self::exportReceipt($root,$cfg,$password,$vault,$r);
 }
 private static function exportReceipt(string $root,array $cfg,string $password,array $vault,array $r):array{
  $work=Maintenance::workspace($root.'/backups');
  try{
   $plain=$work.'/payload.zip';$export=$work.'/export.skb';$verify=$work.'/verify.zip';
   maintenance_secure_backup_decrypt_file($root.'/backups/'.$r['name'],$plain,$vault['password']);
   $schema=file_get_contents(__DIR__.'/schema.sql');if(hash('sha256',$schema)!==$cfg['schema'])throw new RuntimeException('schema mismatch');
   BusinessSnapshot::inspect($plain,$schema,$cfg['release']);
   maintenance_secure_backup_encrypt_file($plain,$export,$password);
   maintenance_secure_backup_decrypt_file($export,$verify,$password);BusinessSnapshot::inspect($verify,$schema,$cfg['release']);
   if(hash_file('sha256',$plain)!==hash_file('sha256',$verify))throw new RuntimeException('export mismatch');
   unlink($plain);unlink($verify);
   return ['path'=>$export,'work'=>$work,'receipt'=>['name'=>'sokna-backup-export-'.bin2hex(random_bytes(16)).'.skb','created_at'=>$r['created_at'],'bytes'=>filesize($export),'sha256'=>hash_file('sha256',$export)]];
  }catch(Throwable $e){Maintenance::clean($work);throw $e;}
 }


 /** Bind the exact verified destination point before the migration journal closes.
  * Only signed migration publication may call this while runtime is closed.
  * Do not substitute latest automatic/manual/recovery archives for this pointer. */
 public static function rememberPostMigration(string $root,array $cfg,array $receipt):void{
  $schema=$cfg['schema']??null;$name=$receipt['name']??null;$hash=$receipt['sha256']??null;
  if(!is_string($schema)||!preg_match('/^[a-f0-9]{64}$/D',$schema)||!is_string($name)||!preg_match('/^sokna-recovery-[a-f0-9]{32}\.skb$/D',$name)||!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash)||($receipt['kind']??null)!=='recovery'||($receipt['verified']??null)!==true||($receipt['schema']??null)!==$schema)throw new RuntimeException('recovery unavailable');
  $path=$root.'/backups/'.$name;$vault=self::vault($root,false);
  if(($receipt['vault_id']??null)!==$vault['id']||self::read($path.'.json')!==$receipt||!is_file($path)||is_link($path)||realpath($path)!==$path||(fileperms($path)&0077)!==0||filesize($path)!==($receipt['bytes']??null)||!hash_equals($hash,hash_file('sha256',$path)))throw new RuntimeException('recovery unavailable');
  Maintenance::writePrivate($root.'/post-migration-recovery.json',['format'=>1,'schema'=>$schema,'recovery'=>['name'=>$name,'sha256'=>$hash]],true);
 }
 private static function postMigrationReceipt(string $root,array $cfg,bool $verify):?array{
  $p=$root.'/post-migration-recovery.json';$pin=self::read($p);
  if(!$pin||($pin['format']??null)!==1||($pin['schema']??null)!==($cfg['schema']??null)||!is_string($pin['schema']??null)||!preg_match('/^[a-f0-9]{64}$/D',$pin['schema'])||!is_array($pin['recovery']??null))return null;
  $point=$pin['recovery'];$name=$point['name']??null;$hash=$point['sha256']??null;
  if(!is_string($name)||!preg_match('/^sokna-recovery-[a-f0-9]{32}\.skb$/D',$name)||!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash))return null;
  $vault=self::vault($root,false);
  foreach(self::inventory($root,true) as $r){
   if($r['name']!==$name||$r['sha256']!==$hash||($r['schema']??null)!==$pin['schema']||($r['release']??null)!==($cfg['release']??null)||($r['vault_id']??null)!==$vault['id'])continue;
   $path=$root.'/backups/'.$name;
   if(realpath($path)!==$path||($verify&&!hash_equals($hash,hash_file('sha256',$path))))return null;
   return $r;
  }
  return null;
 }
 /** Installed manager-only export. Caller owns the existing exclusive backup
  * route lock and has reauthenticated; ordinary automatic/fresh modes unchanged. */
 public static function exportPostMigration(string $root,array $cfg,string $password):array{
  maintenance_secure_backup_validate_passphrase($password);
  $r=self::postMigrationReceipt($root,$cfg,true);if(!$r)throw new RuntimeException('recovery unavailable');
  $vault=self::vault($root,false);$out=self::exportReceipt($root,$cfg,$password,$vault,$r);
  $out['source_sha256']=$r['sha256'];$out['schema']=$r['schema'];return $out;
 }

 /** Capture a dedicated rollback point with the already established local vault.
  * Caller must own the exclusive runtime lock and have authorized maintenance. */
 public static function recoveryPoint(PDO $p,string $root,array $cfg):array{
  $vault=self::vault($root,true);
  $r=Maintenance::capture($p,$root,$cfg,$vault['password'],'recovery',$vault['id']);
  self::pruneRecovery($root,$vault,$r['receipt']);
  return $r;
 }

 /** Internal recovery points are separate from routine backups. Only actual
  * verified bytes may be pruned; protect the newest good point for each schema,
  * and every active pointer plus the newly captured point. Caller holds runtime lock. */
 private static function pruneRecovery(string $root,array $vault,array $fresh):void{
  $rows=self::inventory($root,true);$pins=[$fresh['name']=>$fresh['sha256']];
  foreach(['release-state.json','migration-journal.json','control-state.json','post-migration-recovery.json'] as $file){
   $p=$root.'/'.$file;if(!file_exists($p)&&!is_link($p))continue;
   $state=self::read($p);if(!$state)throw new RuntimeException('recovery retention state');
   $point=$state['recovery']??null;
   if($point===null)continue;
   if(!is_array($point)||!is_string($point['name']??null)||!preg_match('/^sokna-recovery-[a-f0-9]{32}\.skb$/D',$point['name'])||!is_string($point['sha256']??null))throw new RuntimeException('recovery retention state');
   $pins[$point['name']]=$point['sha256'];
  }
  $good=[];$latest=[];$store=$root.'/backups';
  foreach($rows as $r){
   $schema=$r['schema']??null;
   if(!is_string($schema)||!preg_match('/^[a-f0-9]{64}$/D',$schema)||($r['vault_id']??null)!==$vault['id'])continue;
   if(!hash_equals($r['sha256'],hash_file('sha256',$store.'/'.$r['name'])))continue;
   $good[$r['name']]=$r['sha256'];if(!isset($latest[$schema]))$latest[$schema]=$r['name'];
  }
  // Missing/corrupt pinned point means no deletion. Preserve evidence.
  foreach($pins as $name=>$hash)if(($good[$name]??null)!==$hash)return;
  $protected=array_fill_keys([...array_keys($pins),...array_values($latest)],true);
  foreach($rows as $i=>$r){
   $name=$r['name'];if($i<BackupPolicy::RECOVERY_KEEP||isset($protected[$name])||!isset($good[$name]))continue;
   $path=$store.'/'.$name;if(is_link($path)||is_link($path.'.json')||!is_file($path)||!is_file($path.'.json')||hash_file('sha256',$path)!==$good[$name])continue;
   $q=$path.'.prune-'.bin2hex(random_bytes(8));if(!rename($path,$q))throw new RuntimeException('recovery retention');
   if(!unlink($path.'.json')||!unlink($q))throw new RuntimeException('recovery retention');
  }
 }

 /** A generated export is not proof of receipt or offsite storage. */
 public static function recordPortable(string $root,array $cfg,array $r):void{
  if(!is_string($r['name']??null)||!preg_match('/^sokna-backup-(?:export-)?[a-f0-9]{32}\.skb$/D',$r['name'])||!is_int($r['created_at']??null)||$r['created_at']<1||$r['created_at']>time()||!is_int($r['bytes']??null)||$r['bytes']<1||!is_string($r['sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$r['sha256']))throw new RuntimeException('portable receipt');
  Maintenance::writePrivate($root.'/last-portable.json',['name'=>$r['name'],'created_at'=>$r['created_at'],'bytes'=>$r['bytes'],'sha256'=>$r['sha256'],'schema'=>$cfg['schema']],true);
 }
 /** Explicit manager attestation for the exact most recently generated export.
  * Caller owns exclusive runtime lock and has reauthenticated the manager. */
 public static function confirmOffsite(string $root,array $cfg,string $sha):array{
  $r=self::read($root.'/last-portable.json');
  if(!$r||($r['schema']??null)!==$cfg['schema']||!preg_match('/^[a-f0-9]{64}$/D',$sha)||!is_string($r['sha256']??null)||!hash_equals($r['sha256'],$sha)||!is_int($r['created_at']??null)||$r['created_at']<1||$r['created_at']>time())throw new RuntimeException('stale portable receipt');
  $old=self::read($root.'/offsite-confirmation.json');
  if(($old['schema']??null)===$cfg['schema']&&is_int($old['created_at']??null)&&$old['created_at']>$r['created_at'])throw new RuntimeException('stale portable receipt');
  $r['confirmed_at']=time();Maintenance::writePrivate($root.'/offsite-confirmation.json',$r,true);
  return ['confirmed'=>true,'created_at'=>$r['created_at'],'sha256'=>$sha,'confirmed_at'=>$r['confirmed_at']];
 }
}
