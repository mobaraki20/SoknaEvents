<?php
declare(strict_types=1);
namespace SoknaEvents\Update;
use RuntimeException;use Throwable;
require_once __DIR__.'/Slots.php';require_once __DIR__.'/MigrationJournal.php';
/** Fixed read-only rescue: no connection to the business DB, no active core or engine required. */
final class EmergencyExport {
 private static function read(string $path,int $limit=65536):array{
  if(!is_file($path)||is_link($path)||realpath($path)!==$path||(fileperms($path)&0077)!==0||filesize($path)>$limit)throw new RuntimeException('recovery unavailable');
  $d=json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR);if(!is_array($d))throw new RuntimeException('recovery unavailable');return $d;
 }
 /** Explicit automatic selection is separate from the pinned recovery point.
  * Never silently substitute a different snapshot for a missing/corrupt pin. */
 private static function automatic(string $root,string $schema,array $v):array{
  $store=$root.'/backups';$list=[];$count=0;
  if(realpath($store)!==$store||is_link($store)||!is_dir($store)||(fileperms($store)&0077)!==0)throw new RuntimeException('recovery unavailable');
  foreach(new \DirectoryIterator($store) as $entry){
   if($entry->isDot())continue;if(++$count>4096)throw new RuntimeException('backup inventory limit');
   $n=$entry->getFilename();if(!preg_match('/^sokna-backup-[a-f0-9]{32}\.skb\.json$/D',$n))continue;
   try{$r=self::read($store.'/'.$n,16384);}catch(Throwable){continue;}
   if(($r['name']??null)!==substr($n,0,-5)||($r['kind']??null)!=='automatic'||($r['schema']??null)!==$schema||($r['vault_id']??null)!==$v['id']||($r['verified']??null)!==true||!is_int($r['created_at']??null)||$r['created_at']<1||$r['created_at']>time()||!preg_match('/^[a-f0-9]{64}$/D',$r['sha256']??''))continue;
   $list[]=$r;
  }
  usort($list,fn($a,$b)=>($b['created_at']<=>$a['created_at'])?:strcmp($b['name'],$a['name']));
  foreach($list as $r){$p=$store.'/'.$r['name'];if(is_file($p)&&!is_link($p)&&realpath($p)===$p&&(fileperms($p)&0077)===0&&filesize($p)===($r['bytes']??null)&&hash_file('sha256',$p)===$r['sha256'])return ['name'=>$r['name'],'sha256'=>$r['sha256']];}
  throw new RuntimeException('recovery unavailable');
 }
 /** Historical private 0.5.7/0.5.8 have the same immutable v5 rescue verifier.
  * Its inspectContract already verifies the full named archive contract, but its
  * catalog dispatcher predates CRM. Select only the exact accepted v7 schema
  * and byte-identical historical verifier. Never substitute a modified archive,
  * load the mutable application core, or retry after validation failure. */
 private static function inspectRescueCompatible(string $rescue,string $path,string $schema,string $release):void{
  $class=\SoknaEvents\Recovery\BusinessSnapshot::class;
  if(hash('sha256',$schema)==='51d3298691c9a52240f370dc54b8117e5ea769d82fdff54115688c40ec31d3d3'&&!defined($class.'::CRM_FORMAT')&&hash_file('sha256',$rescue.'/BusinessSnapshot.php')==='bb134195e61b0ecb01193954634b1b1fd785cc4448fa9dc64a3286e1393e6dff'){
   $catalog=[...constant($class.'::TABLES'),'payment_intents','payment_observations','ticket_sms_attempts','venue_layouts','event_seating','seat_allocations','contact_profiles','contact_reservations'];
   $method=new \ReflectionMethod($class,'inspectContract');
   if(!$method->isPrivate()||!$method->isStatic()||$method->getNumberOfParameters()!==5)throw new RuntimeException('rescue unavailable');
   $method->invoke(null,$path,$schema,$release,'sokna-events-business-crm-v7',$catalog);return;
  }
  $class::inspectRescue($path,$schema,$release);
 }
 /** The chain's retained original pin is independent of the bundle, current
  * slot, migration journal and mutable application. Never choose by age. */
 private static function chainPoint(string $root):array{
  $r=self::read($root.'/routine-cumulative.json');$id=$r['id']??null;$pin=$r['recovery']??null;$schema=$r['origin']['schema']??null;
  if(!in_array($r['format']??null,[1,2],true)||!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||!is_array($pin)||count($pin)!==2||!is_string($schema)||!preg_match('/^[a-f0-9]{64}$/D',$schema))throw new RuntimeException('recovery unavailable');
  $dir=$root.'/routine-chain-'.$id;if(!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir||(fileperms($dir)&0077)!==0)throw new RuntimeException('recovery unavailable');
  return [$dir,$pin,$schema];
 }
 public static function export(string $root,string $password,string $mode='pinned'):array{
  $lock=Slots::runtimeLock($root,true);$work=null;
  try{
   if(!in_array($mode,['pinned','automatic','control','post-migration','chain'],true))throw new RuntimeException('recovery unavailable');
   $chain=$mode==='chain'||($mode==='pinned'&&(file_exists($root.'/routine-cumulative.json')||is_link($root.'/routine-cumulative.json')));
   $store=$root.'/backups';$source=$store;$chainSchema=null;
   if($chain){$mode='chain';[$source,$pin,$chainSchema]=self::chainPoint($root);}
   else{$s=(new Slots($root))->state();$j=(new MigrationJournal($root))->state();}
   $v=self::read($root.'/backup-vault.json',1024);
   if(($v['format']??null)!==1||!is_string($v['password']??null)||!preg_match('/^[a-f0-9]{64}$/D',$v['password'])||($v['id']??null)!==hash('sha256',$v['password']))throw new RuntimeException('recovery unavailable');
   // During migration, automatic selection uses source schema, not partially published config.
   if($chain){/* exact original pin already selected, no mutable state read */}
   elseif($mode==='post-migration'){
    // Only the exact published destination point. Do not select by age, or
    // use source-schema data from a migration that is not yet complete.
    if($j!==null||$s['phase']!=='ready')throw new RuntimeException('recovery unavailable');
    $point=self::read($root.'/post-migration-recovery.json',4096);
    if(count($point)!==3||($point['format']??null)!==1||($point['schema']??null)!==$s['schema']||!is_array($point['recovery']??null)||count($point['recovery'])!==2)throw new RuntimeException('recovery unavailable');
    $pin=$point['recovery'];
   }elseif($mode==='control'){
    require_once __DIR__.'/ControlAnchor.php';$pin=(new ControlAnchor($root))->state()['recovery'];
   }else $pin=$mode==='pinned'?($j['recovery']??$s['recovery']):self::automatic($root,$j['from']??$s['schema'],$v);
   $pattern=$mode!=='automatic'?'/^sokna-recovery-[a-f0-9]{32}\.skb$/D':'/^sokna-backup-[a-f0-9]{32}\.skb$/D';
   if(!is_array($pin)||!preg_match($pattern,$pin['name']??'')||!preg_match('/^[a-f0-9]{64}$/D',$pin['sha256']??''))throw new RuntimeException('recovery unavailable');
   $path=$source.'/'.$pin['name'];$r=self::read($path.'.json');
   if(($r['name']??null)!==$pin['name']||($r['kind']??null)!==($mode!=='automatic'?'recovery':'automatic')||($r['verified']??null)!==true||($r['sha256']??null)!==$pin['sha256']||!is_file($path)||is_link($path)||realpath($path)!==$path||(fileperms($path)&0077)!==0||filesize($path)!==($r['bytes']??null)||hash_file('sha256',$path)!==$pin['sha256'])throw new RuntimeException('recovery unavailable');
   if(!is_string($v['password']??null)||!preg_match('/^[a-f0-9]{64}$/D',$v['password'])||($v['id']??null)!==hash('sha256',$v['password'])||($r['vault_id']??null)!==$v['id'])throw new RuntimeException('recovery unavailable');
   $hash=$r['schema']??null;if(!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash)||!is_string($r['release']??null))throw new RuntimeException('recovery unavailable');
   if($mode==='post-migration'){
    $cfg=self::read($root.'/config.json');if(($cfg['schema']??null)!==$s['schema']||$hash!==$s['schema']||($cfg['release']??null)!==$r['release'])throw new RuntimeException('recovery unavailable');
   }
   if($chain&&$hash!==$chainSchema)throw new RuntimeException('recovery unavailable');
   $schema=self::read($source.'/schema-'.$hash.'.json',1048576)['schema']??null;if(!is_string($schema)||hash('sha256',$schema)!==$hash)throw new RuntimeException('recovery unavailable');
   $rescue=$root.'/rescue';(new Slots($root))->verifyRescue();require_once $rescue.'/TicketKeyring.php';require_once $rescue.'/Maintenance.php';
   \SoknaEvents\Recovery\maintenance_secure_backup_validate_passphrase($password);
   $work=\SoknaEvents\Recovery\Maintenance::workspace($store);$plain=$work.'/payload.zip';$export=$work.'/recovery.skb';$verify=$work.'/verify.zip';
   \SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($path,$plain,$v['password']);
   // Transport only; restore remains bound to the matching signed core's contract.
   if(is_file($root.'/control-baseline.json'))self::inspectRescueCompatible($rescue,$plain,$schema,$r['release']);
   else \SoknaEvents\Recovery\BusinessSnapshot::inspect($plain,$schema,$r['release']);
   \SoknaEvents\Recovery\maintenance_secure_backup_encrypt_file($plain,$export,$password);
   \SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($export,$verify,$password);
   if(hash_file('sha256',$plain)!==hash_file('sha256',$verify))throw new RuntimeException('recovery unavailable');
   unlink($plain);unlink($verify);
   return ['path'=>$export,'work'=>$work,'name'=>'sokna-recovery-export-'.bin2hex(random_bytes(16)).'.skb','schema'=>$hash,'created_at'=>$r['created_at'],'kind'=>$mode,'source_sha256'=>$pin['sha256'],'sha256'=>hash_file('sha256',$export),'bytes'=>filesize($export)];
  }catch(Throwable $e){if($work!==null)\SoknaEvents\Recovery\Maintenance::clean($work);throw $e;}
  finally{flock($lock,LOCK_UN);fclose($lock);}
 }
}
