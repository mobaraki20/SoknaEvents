<?php
declare(strict_types=1);
namespace SoknaEvents\Update;
use RuntimeException;use Throwable;use ZipArchive;
/**
 * Fixed control plane, independent of application and its DB login.
 * DEV26 principle: never overwrite code executing a request. Only named,
 * verified slots are selectable. Signed releases may bundle core, UI and engine;
 * bounded additive migration requires the separate durable journal.
 */
final class Slots {
 public const FORMAT='sokna-events-code-update-v1';
 public const MAX_BYTES=33554432;
 public const MAX_FILES=128;
 public const TICKET_SMS_POLICY_ABI=1;
 public const RESCUE_FILES=['BusinessSnapshot.php','Maintenance.php','SecureEnvelope.php','TicketCrypto.php','TicketKeyring.php'];
 public const CORE_FILES=['Appearance.php','AutomaticOffers.php','BackupPolicy.php','BackupWorker.php','BusinessSnapshot.php','EventCatalog.php','ImageCodec.php','Installer.php','Maintenance.php','PortableWeb.php','ReadBoundary.php','SecureEnvelope.php','TicketCrypto.php','TicketKeyring.php','TransactionCore.php','VisualSnapshot.php','backup-worker.php','schema.sql'];
 public const CUSTOMER_FILES=['CheckoutRequest.php','CustomerIdentity.php','CustomerRuntime.php','CustomerWeb.php','FileOtpStore.php','OtpLab.php','OtpSmsSender.php','SmsContract.php','PaymentDecision.php','PaymentCoordinator.php','CustomerPayment.php','ZarinpalGateway.php'];
 public const DELIVERY_FILES=['TicketSmsService.php','KavenegarTicketGateway.php','ProviderSettings.php'];
 public static function coreCatalog(array $names):array{
  sort($names);$legacy=self::CORE_FILES;sort($legacy);$complete=[...self::CORE_FILES,...self::CUSTOMER_FILES];sort($complete);
  $delivery=[...$complete,...self::DELIVERY_FILES];sort($delivery);if($names!==$legacy&&$names!==$complete&&$names!==$delivery)self::fail('core catalog');return $names;
 }
 public const UI_FILES=['brand-display.js','brand-icon.png','brand.html','brand.js','camera.js','components.css','events-public.html','events-public.js','events.css','events.html','events.js','maintenance.html','maintenance.js','qr-code.js','registration.css','registration.html','registration.js','reports.css','reports.html','reports.js','sms-report.js','staff.css','staff.html','staff.js','ticket-delivery.js','tokens.css','users.html','users.js','visual-snapshot.js'];
 public const ENGINE_FILES=['Control.php','MigrationControl.php'];
 private string $base;
 public function __construct(private string $root){
  self::privateDir($root);$this->base=$root.'/releases';self::privateDir($this->base);
 }
 private static function privateDir(string $p):void{
  if(realpath($p)!==$p||is_link($p)||!is_dir($p)||(fileperms($p)&0077)!==0)throw new RuntimeException('private directory');
 }
 private static function fail(string $m):never{throw new RuntimeException($m);}
 private static function id(mixed $v):string{
  if(!is_string($v)||!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D',$v))self::fail('release id');return $v;
 }
 private static function digest(mixed $v):string{
  if(!is_string($v)||!preg_match('/^[a-f0-9]{64}$/D',$v))self::fail('digest');return $v;
 }
 private static function read(string $path,int $limit=65536):string{
  if(!is_file($path)||is_link($path)||realpath($path)!==$path||filesize($path)>$limit)self::fail('private file');
  $data=file_get_contents($path,false,null,0,$limit+1);if(!is_string($data)||strlen($data)>$limit)self::fail('private file');return $data;
 }
 private static function decode(string $s):array{
  $d=json_decode($s,true,16,JSON_THROW_ON_ERROR);if(!is_array($d)||array_is_list($d))self::fail('document');return $d;
 }
 private static function exact(array $d,array $keys):void{
  $a=array_keys($d);sort($a);sort($keys);if($a!==$keys)self::fail('document fields');
 }
 private static function put(string $path,string $s,bool $replace=false):void{
  $tmp=$path.'.'.bin2hex(random_bytes(12));$old=umask(0077);
  try{$f=fopen($tmp,'xb');}finally{umask($old);}
  if(!$f)self::fail('write');
  try{try{for($i=0,$n=strlen($s);$i<$n;){$w=fwrite($f,substr($s,$i));if(!$w)self::fail('write');$i+=$w;}if(!fflush($f)||!fsync($f))self::fail('write');}finally{fclose($f);}
   if(is_link($path)||(!$replace&&file_exists($path))||!rename($tmp,$path))self::fail('publish');
  }finally{if(is_file($tmp))unlink($tmp);}
 }
 public static function runtimeLock(string $root,bool $exclusive){
  self::privateDir($root);$p=$root.'/runtime.lock';if(is_link($p))self::fail('maintenance_busy');
  $old=umask(0077);try{$h=@fopen($p,'c+b');}finally{umask($old);}
  if(!$h||!flock($h,($exclusive?LOCK_EX:LOCK_SH)|LOCK_NB)){if($h)fclose($h);self::fail('maintenance_busy');}
  if((fileperms($p)&0077)!==0){fclose($h);self::fail('maintenance_busy');}return $h;
 }
 private function writeState(array $s):void{self::put($this->root.'/release-state.json',json_encode($s,JSON_THROW_ON_ERROR),true);}
 private function publicKey():string{
  $raw=trim(self::read($this->root.'/release-trust.pub',256));$pk=base64_decode($raw,true);
  if(!is_string($pk)||strlen($pk)!==SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES||base64_encode($pk)!==$raw)self::fail('trust key');return $pk;
 }
 private function manifest(string $raw,string $signature,bool $transportOnly=false):array{
  if(strlen($signature)!==SODIUM_CRYPTO_SIGN_BYTES||!sodium_crypto_sign_verify_detached($signature,$raw,$this->publicKey()))self::fail('signature');
  $m=self::decode($raw);$fields=($m['mode']??null)==='migration'?['format','product','from','release','sequence','schema','mode','files','source_schema','plan','plan_sig']:['format','product','from','release','sequence','schema','mode','files'];if(array_key_exists('components',$m))$fields[]='components';if(array_key_exists('product_version',$m)||array_key_exists('build_id',$m)){array_push($fields,'product_version','build_id');}self::exact($m,$fields);
  if(isset($m['product_version'])||array_key_exists('product_version',$m)){if(!is_string($m['product_version'])||!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D',$m['product_version'])||!is_string($m['build_id'])||!preg_match('/^(?:[a-f0-9]{40}|unbound)$/D',$m['build_id']))self::fail('product identity');}
  if($m['format']!==self::FORMAT||$m['product']!=='sokna-events'||!in_array($m['mode'],['code-only','migration'],true))self::fail('unsupported update');
  self::id($m['from']);self::id($m['release']);self::digest($m['schema']);
  if($m['from']===$m['release']||!is_int($m['sequence'])||$m['sequence']<1||$m['sequence']>2147483647||!is_array($m['files']))self::fail('release contract');
  self::coreCatalog(array_keys($m['files']));$sum=0;
  foreach($m['files'] as $name=>$r){if(!is_array($r))self::fail('file entry');self::exact($r,['bytes','sha256']);self::digest($r['sha256']);if(!is_int($r['bytes'])||$r['bytes']<1||$r['bytes']>self::MAX_BYTES)self::fail('file size');$sum+=$r['bytes'];}
  if(isset($m['components'])){$sum+=$this->componentCatalog($m['components']);}
  if($sum>self::MAX_BYTES||$m['files']['schema.sql']['sha256']!==$m['schema'])self::fail('schema contract');
  if($m['mode']==='migration'){
   self::digest($m['source_schema']);if(!is_string($m['plan'])||!is_string($m['plan_sig']))self::fail('migration contract');
   $sig=base64_decode($m['plan_sig'],true);if($sig===false)self::fail('migration signature');
   require_once __DIR__.'/MigrationJournal.php';
   if($transportOnly){
    // Read-only transport inspection for an explicitly signed control-first bundle.
    // Stage/verifySlot never use this path; the admitted candidate must validate the full plan before publication.
    if(strlen($sig)!==64||!sodium_crypto_sign_verify_detached($sig,$m['plan'],$this->publicKey()))self::fail('migration signature');
    $this->verifyRescue();return $m;
   }
   $plan=(new MigrationJournal($this->root))->validatePlan($m['plan'],$sig,$m['source_schema'],$m['schema']);
   if(in_array($plan['format'],[MigrationJournal::PAYMENT_FORMAT,MigrationJournal::DELIVERY_FORMAT,MigrationJournal::VENUE_FORMAT,MigrationJournal::ALLOCATION_FORMAT,MigrationJournal::CRM_FORMAT,MigrationJournal::ADDITIVE_FORMAT,MigrationJournal::EVOLUTION_FORMAT],true))$this->verifyRescue();
   elseif($plan['format']!==MigrationJournal::FORMAT)self::fail('unsupported update');
  }
  return $m;
 }
 /** Fixed loader never scans arbitrary releases and never silently falls back. */
 public function state():array{
  $s=self::decode(self::read($this->root.'/release-state.json'));
  self::exact($s,['format','current','previous','sequence','high_water','schema','phase','candidate','recovery']);
  if($s['format']!==1||!in_array($s['phase'],['ready','staged','probing','recovery_required'],true)||!is_int($s['sequence'])||!is_int($s['high_water'])||$s['sequence']<0||$s['high_water']<$s['sequence'])self::fail('state');
  self::id($s['current']);if($s['previous']!==null)self::id($s['previous']);if($s['candidate']!==null)self::id($s['candidate']);self::digest($s['schema']);
  if(($s['phase']==='ready')!==($s['candidate']===null))self::fail('state');
  if($s['recovery']!==null){if(!is_array($s['recovery']))self::fail('state');self::exact($s['recovery'],['name','sha256']);if(!preg_match('/^sokna-recovery-[a-f0-9]{32}\.skb$/D',$s['recovery']['name']??''))self::fail('state');self::digest($s['recovery']['sha256']);}
  return $s;
 }
 /** Initial trusted baseline comes from the exact first-use package. */
 public function initialize(string $schema):void{
  if(file_exists($this->root.'/release-state.json')||is_link($this->root.'/release-state.json'))self::fail('already initialized');
  $schema=self::digest($schema);$this->publicKey();
  $dir=$this->root.'/core';self::privateDir($dir);
  if(hash_file('sha256',$dir.'/schema.sql')!==$schema)self::fail('schema contract');
  $files=[];foreach(self::coreCatalog(array_values(array_diff(scandir($dir),['.','..']))) as $n){$p=$dir.'/'.$n;$v=self::read($p,self::MAX_BYTES);if(str_ends_with($n,'.php'))token_get_all($v,TOKEN_PARSE);$files[$n]=['bytes'=>strlen($v),'sha256'=>hash('sha256',$v)];}
  self::put($this->root.'/baseline-core.json',json_encode(['schema'=>$schema,'files'=>$files],JSON_THROW_ON_ERROR));
  $this->writeState(['format'=>1,'current'=>'baseline','previous'=>null,'sequence'=>0,'high_water'=>0,'schema'=>$schema,'phase'=>'ready','candidate'=>null,'recovery'=>null]);
 }
 private function verifyFiles(string $dir,array $files):void{
  self::privateDir($dir);$actual=array_values(array_diff(scandir($dir),['.','..']));sort($actual);$want=array_keys($files);sort($want);if($actual!==$want)self::fail('file set');
  foreach($files as $n=>$r){$p=$dir.'/'.$n;if(!is_file($p)||is_link($p)||realpath($p)!==$p||filesize($p)!==$r['bytes']||hash_file('sha256',$p)!==$r['sha256'])self::fail('file integrity');if(str_ends_with($n,'.php'))token_get_all(self::read($p,self::MAX_BYTES),TOKEN_PARSE);}
 }
 /** New fixed loader requires the rescue code bundled with this baseline.
  * The active/candidate core cannot substitute an emergency validator. */
 public function verifyRescue():void{
  $m=self::decode(self::read($this->root.'/rescue-manifest.json'));
  self::exact($m,['format','files']);
  if($m['format']!=='sokna-rescue-v2'||!is_array($m['files']))self::fail('rescue contract');
  self::exact($m['files'],self::RESCUE_FILES);
  foreach($m['files'] as $r){if(!is_array($r))self::fail('rescue contract');self::exact($r,['bytes','sha256']);self::digest($r['sha256']);if(!is_int($r['bytes'])||$r['bytes']<1||$r['bytes']>self::MAX_BYTES)self::fail('rescue contract');}
  $this->verifyFiles($this->root.'/rescue',$m['files']);
 }
 private function componentCatalog(array $c):int{
  self::exact($c,['ui','engine']);$sum=0;
  foreach(['ui'=>self::UI_FILES,'engine'=>self::ENGINE_FILES] as $kind=>$names){
   if(!is_array($c[$kind]))self::fail('component catalog');self::exact($c[$kind],$names);
   foreach($c[$kind] as $r){if(!is_array($r))self::fail('component entry');self::exact($r,['bytes','sha256']);self::digest($r['sha256']);if(!is_int($r['bytes'])||$r['bytes']<1||$r['bytes']>self::MAX_BYTES)self::fail('component size');$sum+=$r['bytes'];}
  }if($sum>self::MAX_BYTES)self::fail('component size');return $sum;
 }
 private function componentSet(string $base,array $c):array{
  $this->componentCatalog($c);foreach($c as $kind=>$files)$this->verifyFiles($base.'/'.$kind,$files);
  return ['ui'=>$base.'/ui','engine'=>$base.'/engine'];
 }
 /** Component integrity does not depend on loading the application's PHP. */
 public function components(string $id,string $schema):?array{
  self::id($id);self::digest($schema);
  if($id!=='baseline'){
   $dir=$this->base.'/'.$id;self::privateDir($dir);
   $m=$this->manifest(self::read($dir.'/manifest.json'),self::read($dir.'/manifest.sig',64));
   if($m['release']!==$id||$m['schema']!==$schema)self::fail('slot contract');
   if(isset($m['components']))return $this->componentSet($dir,$m['components']);
  }
  $p=$this->root.'/baseline-components.json';
  if(!file_exists($p)&&!is_link($p))return null;
  return $this->componentSet($this->root,self::decode(self::read($p)));
 }
 public function verifySlot(string $id,string $schema):array{
  self::id($id);self::digest($schema);
  if($id==='baseline'){
   $m=self::decode(self::read($this->root.'/baseline-core.json'));if(($m['schema']??null)!==$schema||!is_array($m['files']??null))self::fail('baseline contract');self::coreCatalog(array_keys($m['files']));
   $dir=$this->root.'/core';$this->verifyFiles($dir,$m['files']);$this->components($id,$schema);return ['path'=>$dir,'sequence'=>0,'schema'=>$schema];
  }
  $slot=$this->base.'/'.$id;self::privateDir($slot);
  $m=$this->manifest(self::read($slot.'/manifest.json'),self::read($slot.'/manifest.sig',64));
  if($m['release']!==$id||$m['schema']!==$schema)self::fail('slot contract');
  $this->verifyFiles($slot.'/core',$m['files']);if(isset($m['product_version'])&&self::coreIdentity($slot.'/core')!==['product_version'=>$m['product_version'],'build_id'=>$m['build_id']])self::fail('product identity');$this->components($id,$schema);return ['path'=>$slot.'/core','sequence'=>$m['sequence'],'schema'=>$schema];
 }
 /** Read display identity without loading or executing a candidate PHP class. */
 public static function coreIdentity(string $dir):array{
  return self::sourceIdentity(self::read($dir.'/Installer.php',self::MAX_BYTES));
 }
 private static function sourceIdentity(string $raw):array{
  $v=preg_match_all("~^ public const PRODUCT_VERSION='([0-9]+\.[0-9]+\.[0-9]+)';$~m",$raw,$versions);
  $b=preg_match_all("~^ public const BUILD_ID='([a-f0-9]{40}|unbound)';~m",$raw,$builds);
  if($v===0&&$b===0)return ['product_version'=>null,'build_id'=>null];
  if($v!==1||$b!==1)self::fail('product identity');
  return ['product_version'=>$versions[1][0],'build_id'=>$builds[1][0]];
 }
 public function displayIdentity(?string $id,string $schema):?array{
  if($id===null)return null;
  try{
   if($id!=='baseline')$schema=$this->candidateManifest($id)['schema'];
   $slot=$this->verifySlot($id,$schema);return self::coreIdentity($slot['path']);
  }catch(Throwable){return null;}
 }
 private function migrationGuard():void{
  $p=$this->root.'/migration-journal.json';if(file_exists($p)||is_link($p))self::fail('database recovery required');
 }
 /** The durable receipt is a fence across HTTP/CLI requests. Only the
  * admitted routine coordinator may load the verified core while it holds the
  * existing exclusive runtime lock (including historical signed engines). */
 private static ?string $maintenanceRoot=null;
 public static function withMaintenanceLock(string $root,$lock,callable $work):mixed{
  if(self::$maintenanceRoot!==null||!is_resource($lock))self::fail('maintenance_busy');
  $p=$root.'/runtime.lock';clearstatcache(true,$p);$a=fstat($lock);$b=@lstat($p);
  if(!$a||!$b||is_link($p)||realpath($p)!==$p||$a['dev']!==$b['dev']||$a['ino']!==$b['ino']||($a['mode']&0170077)!==0100000||!flock($lock,LOCK_EX|LOCK_NB))self::fail('maintenance_busy');
  self::$maintenanceRoot=$root;
  try{return $work();}finally{self::$maintenanceRoot=null;}
 }
 public function activeCore():string{
  $this->migrationGuard();
  if(self::$maintenanceRoot!==$this->root&&CumulativeRun::pending($this->root))self::fail('maintenance pending');
  $s=$this->state();if(!in_array($s['phase'],['ready','staged'],true))self::fail('maintenance pending');
  $v=$this->verifySlot($s['current'],$s['schema']);if($v['sequence']!==$s['sequence'])self::fail('slot sequence');return $v['path'];
 }
 /** Open and validate the same signed archive contract for preview and staging.
  * No extraction, state change, or high-water consumption in this function. */
 private function archiveContract(ZipArchive $z,array $s,bool $resumeOrphan=false,bool $transportOnly=false):array{
  if($z->numFiles<count(self::CORE_FILES)+2||$z->numFiles>self::MAX_FILES)self::fail('archive file set');
  $raw=$z->getFromName('manifest.json',65537);$sig=$z->getFromName('manifest.sig',65);
  if(!is_string($raw)||strlen($raw)>65536||!is_string($sig))self::fail('manifest');
  $m=$this->manifest($raw,$sig,$transportOnly);
  if($m['from']!==$s['current']||$m['sequence']<=$s['high_water']||($m['mode']==='migration'?$m['source_schema']:$m['schema'])!==$s['schema']||$m['release']==='baseline')self::fail('incompatible source or schema');
  if(isset($m['components'])&&!is_file($this->root.'/baseline-components.json'))self::fail('component loader required');
  if(!isset($m['components'])&&$s['current']!=='baseline'&&isset($this->candidateManifest($s['current'])['components']))self::fail('complete component bundle required');
  $dest=$this->base.'/'.$m['release'];if(file_exists($dest)||is_link($dest)){
   // Only an already confirmed cumulative job may reconcile a crash after the
   // verified directory rename and before the high-water/state publication.
   if(!$resumeOrphan||is_link($dest)||$this->candidateManifest($m['release'])!==$m||self::read($dest.'/manifest.json')!==$raw||self::read($dest.'/manifest.sig',64)!==$sig)self::fail('release exists');
  }
  $expected=['manifest.json'=>strlen($raw),'manifest.sig'=>strlen($sig)];foreach($m['files'] as $n=>$r)$expected['core/'.$n]=$r['bytes'];
  foreach($m['components']??[] as $kind=>$catalog)foreach($catalog as $n=>$r)$expected[$kind.'/'.$n]=$r['bytes'];
  if($z->numFiles!==count($expected))self::fail('archive file set');
  $seen=[];for($j=0;$j<$z->numFiles;$j++){$v=$z->statIndex($j);$n=$v['name'];if(isset($seen[$n])||!isset($expected[$n])||$v['size']!==$expected[$n]||$v['comp_method']!==ZipArchive::CM_STORE||$v['comp_size']!==$v['size'])self::fail('archive entry');$seen[$n]=true;
   if($z->getExternalAttributesIndex($j,$os,$attr)&&$os===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)!==0100000)self::fail('archive entry type');
  }
  if(disk_free_space($this->base)<array_sum($expected)+1048576)self::fail('disk space');
  return [$m,$raw,$sig,$dest];
 }
 private static function archiveMember(ZipArchive $z,string $path,array $r):string{
  $data=$z->getFromName($path,$r['bytes']+1);
  if(!is_string($data)||strlen($data)!==$r['bytes']||hash('sha256',$data)!==$r['sha256'])self::fail(str_starts_with($path,'core/')?'file integrity':'component integrity');
  if(str_ends_with($path,'.php'))token_get_all($data,TOKEN_PARSE);
  return $data;
 }
 private function archiveOpen(string $zip):ZipArchive{
  if(!is_file($zip)||is_link($zip)||filesize($zip)>self::MAX_BYTES+1048576)self::fail('archive size');
  $z=new ZipArchive();if($z->open($zip,ZipArchive::RDONLY)!==true)self::fail('archive');return $z;
 }
 /** Caller holds the runtime lock. Inspection is deliberately read-only; stage rechecks everything. */
 public function inspect(string $zip,?callable $migrationCheck=null,bool $resumeOrphan=false):array{
  $this->migrationGuard();$s=$this->state();if($s['phase']!=='ready')self::fail('pending update');
  $this->activeCore();$z=$this->archiveOpen($zip);
  try{
   [$m,$raw]=$this->archiveContract($z,$s,$resumeOrphan);$identity=null;$routine=false;$migrationAbi=false;$targetSchema=null;$migration=null;
   foreach($m['files'] as $n=>$r){$data=self::archiveMember($z,'core/'.$n,$r);if($n==='Installer.php')$identity=self::sourceIdentity($data);if($n==='schema.sql')$targetSchema=$data;}
   foreach($m['components']??[] as $kind=>$catalog)foreach($catalog as $n=>$r){$data=self::archiveMember($z,$kind.'/'.$n,$r);if($kind==='engine'&&$n==='Control.php'){$routine=preg_match('/^ public const ROUTINE_ABI=1;$/m',$data)===1;$migrationAbi=preg_match('/^ public const ROUTINE_MIGRATION_ABI=1;$/m',$data)===1;}}
   if(isset($m['product_version'])&&$identity!==['product_version'=>$m['product_version'],'build_id'=>$m['build_id']])self::fail('product identity');
   if($m['mode']==='migration'&&$migrationCheck!==null){if(!$migrationAbi||!is_string($targetSchema))self::fail('routine incompatible');$migration=$migrationCheck($m,$targetSchema);}
   $digest=hash_file('sha256',$zip);if(!is_string($digest))self::fail('archive');
   return ['from'=>$m['from'],'release'=>$m['release'],'sequence'=>$m['sequence'],'mode'=>$m['mode'],'schema'=>$m['schema'],'identity'=>$identity,'archive_sha256'=>$digest,'components'=>isset($m['components']),'routine_abi'=>$routine,'migration_abi'=>$migrationAbi,'migration'=>$migration,'manifest_sha256'=>hash('sha256',$raw)];
  }finally{$z->close();}
 }
 /** Preflight a future child against the projected state, not a fabricated DB.
  * All bytes and the signed narrow DDL contract use the existing validator.
  * Live DB equality is rechecked by routineInspect immediately before staging. */
 public function inspectPlanned(string $zip,array $projected,bool $transportOnly=false):array{
  $z=$this->archiveOpen($zip);try{
   [$m,$raw]=$this->archiveContract($z,$projected,false,$transportOnly);$schema=null;
   foreach($m['files'] as $n=>$r){$v=self::archiveMember($z,'core/'.$n,$r);if($n==='schema.sql')$schema=$v;if($n==='Installer.php'&&isset($m['product_version'])&&self::sourceIdentity($v)!==['product_version'=>$m['product_version'],'build_id'=>$m['build_id']])self::fail('product identity');}
   if(!isset($m['components']))self::fail('routine incompatible');
   foreach($m['components'] as $kind=>$catalog)foreach($catalog as $n=>$r){$v=self::archiveMember($z,$kind.'/'.$n,$r);if($kind==='engine'&&$n==='Control.php'&&(!preg_match('/^ public const ROUTINE_ABI=1;$/m',$v)||($m['mode']==='migration'&&!preg_match('/^ public const ROUTINE_MIGRATION_ABI=1;$/m',$v))))self::fail('routine incompatible');}
   return ['manifest'=>$m,'schema'=>$schema,'manifest_sha256'=>hash('sha256',$raw)];
  }finally{$z->close();}
 }
 /** Caller holds the same exclusive runtime.lock used by every writer. */
 public function stage(string $zip,bool $resumeOrphan=false):array{
  $this->migrationGuard();$s=$this->state();if($s['phase']!=='ready')self::fail('pending update');
  $z=$this->archiveOpen($zip);$work=null;
  try{
   [$m,$raw,$sig,$dest]=$this->archiveContract($z,$s,$resumeOrphan);
   if($resumeOrphan&&is_dir($dest)){
    // Validate incoming bytes as well as the previously renamed verified directory.
    foreach($m['files'] as $n=>$r)self::archiveMember($z,'core/'.$n,$r);
    foreach($m['components']??[] as $kind=>$catalog)foreach($catalog as $n=>$r)self::archiveMember($z,$kind.'/'.$n,$r);
    $s['candidate']=$m['release'];$s['phase']='staged';$s['high_water']=$m['sequence'];$this->writeState($s);return $s;
   }
   $work=$this->base.'/.stage-'.bin2hex(random_bytes(16));if(!mkdir($work,0700)||!mkdir($work.'/core',0700))self::fail('stage directory');
   foreach($m['files'] as $n=>$r){$data=self::archiveMember($z,'core/'.$n,$r);self::put($work.'/core/'.$n,$data);}
   foreach($m['components']??[] as $kind=>$catalog){
    if(!mkdir($work.'/'.$kind,0700))self::fail('stage directory');
    foreach($catalog as $n=>$r){$data=self::archiveMember($z,$kind.'/'.$n,$r);self::put($work.'/'.$kind.'/'.$n,$data);}
   }
   if(isset($m['components']))$this->componentSet($work,$m['components']);
   self::put($work.'/manifest.json',$raw);self::put($work.'/manifest.sig',$sig);$this->verifyFiles($work.'/core',$m['files']);
   if(isset($m['product_version'])&&self::coreIdentity($work.'/core')!==['product_version'=>$m['product_version'],'build_id'=>$m['build_id']])self::fail('product identity');
   if(!rename($work,$dest))self::fail('stage publish');$work=null;$d=@fopen($this->base,'r');if($d){@fsync($d);fclose($d);}
   $s['candidate']=$m['release'];$s['phase']='staged';$s['high_water']=$m['sequence'];$this->writeState($s);return $s;
  }finally{$z->close();if($work!==null&&is_dir($work)){foreach([...self::CORE_FILES,...self::CUSTOMER_FILES,...self::DELIVERY_FILES] as $n)if(is_file($work.'/core/'.$n))unlink($work.'/core/'.$n);foreach(['manifest.json','manifest.sig'] as $n)if(is_file($work.'/'.$n))unlink($work.'/'.$n);if(is_dir($work.'/core'))rmdir($work.'/core');foreach(['ui'=>self::UI_FILES,'engine'=>self::ENGINE_FILES] as $kind=>$names){if(is_dir($work.'/'.$kind)){foreach($names as $n)if(is_file($work.'/'.$kind.'/'.$n))unlink($work.'/'.$kind.'/'.$n);rmdir($work.'/'.$kind);}}rmdir($work);}}
 }
 /** Record the actual verified recovery artifact before any candidate is allowed to execute. */
 public function beginProbe(array $receipt):array{
  $this->migrationGuard();
  $s=$this->state();if($s['phase']!=='staged')self::fail('not staged');$m=$this->candidateManifest($s['candidate']);if($m['mode']!=='code-only')self::fail('migration required');$this->verifySlot($s['candidate'],$s['schema']);
  $name=$receipt['name']??'';$hash=self::digest($receipt['sha256']??null);
  if(!preg_match('/^sokna-recovery-[a-f0-9]{32}\.skb$/D',$name)||($receipt['verified']??null)!==true)self::fail('recovery point');
  $path=$this->root.'/backups/'.$name;
  if(!is_file($path)||is_link($path)||hash_file('sha256',$path)!==$hash)self::fail('recovery point');
  $side=self::decode(self::read($path.'.json'));if($side!==$receipt)self::fail('recovery receipt');
  $s['recovery']=['name'=>$name,'sha256'=>$hash];$s['phase']='probing';$this->writeState($s);return $s;
 }
 public function probeCore():string{$this->migrationGuard();$s=$this->state();if($s['phase']!=='probing')self::fail('not probing');return $this->verifySlot($s['candidate'],$s['schema'])['path'];}
 /** A separate request/process probes candidate; no writes permitted by probe contract. */
 public function completeProbe(callable $health):array{
  $this->migrationGuard();
  $s=$this->state();if($s['phase']!=='probing')self::fail('not probing');
  $candidate=$this->verifySlot($s['candidate'],$s['schema']);
  if($health($candidate['path'])!==true)self::fail('health failed');
  $s['previous']=$s['current'];$s['current']=$s['candidate'];$s['sequence']=$candidate['sequence'];$s['candidate']=null;$s['phase']='ready';$this->writeState($s);return $s;
 }
 /** The target is already signature/manifest verified. Never load target code.
  * Old product runtimes may automatically dispatch despite an explicit opt-out.
  * Preserve the policy and settings; require a compatible signed forward recovery
  * instead of silently publishing an incompatible previous product. */
 private function assertTicketPolicyRollback(string $target):void{
  $p=$target.'/ProviderSettings.php';
  if(is_file($p)&&preg_match('~^ public const TICKET_SMS_POLICY_ABI=1;$~m',self::read($p,self::MAX_BYTES)))return;
  $policy=$this->root.'/ticket-sms-policy.json';
  if(file_exists($policy)||is_link($policy))self::fail('ticket sms policy rollback incompatible');
  $providers=$this->root.'/providers.json';if(!file_exists($providers)&&!is_link($providers))return;
  try{$v=self::decode(self::read($providers,8192));}catch(\Throwable){self::fail('ticket sms policy rollback incompatible');}
  // A legacy active or ambiguous SMS configuration is not safe to roll back.
  if(!array_key_exists('sms',$v)||($v['sms']!==null&&(!is_array($v['sms'])||($v['sms']['enabled']??null)!==false))||array_key_exists('ticket_sms_enabled',$v))self::fail('ticket sms policy rollback incompatible');
 }
 /** Only code-only rollback. No database restoration or migration replay here. */
 public function rollback():array{
  $this->migrationGuard();
  $s=$this->state();if($s['phase']==='recovery_required')self::fail('database recovery required');
  if(in_array($s['phase'],['staged','probing'],true)){
   $this->verifySlot($s['current'],$s['schema']);$s['candidate']=null;$s['phase']='ready';$this->writeState($s);return $s;
  }
  if($s['previous']===null)self::fail('no previous release');
  $v=$this->verifySlot($s['previous'],$s['schema']);$this->assertTicketPolicyRollback($v['path']);$s['current']=$s['previous'];$s['previous']=null;$s['sequence']=$v['sequence'];$this->writeState($s);return $s;
 }

 /** Read only an explicitly named and fully verified signed candidate. */
 public function candidateManifest(string $id):array{
  self::id($id);if($id==='baseline')self::fail('candidate required');
  $slot=$this->base.'/'.$id;self::privateDir($slot);
  $m=$this->manifest(self::read($slot.'/manifest.json'),self::read($slot.'/manifest.sig',64));
  if($m['release']!==$id)self::fail('slot contract');
  $this->verifyFiles($slot.'/core',$m['files']);if(isset($m['product_version'])&&self::coreIdentity($slot.'/core')!==['product_version'=>$m['product_version'],'build_id'=>$m['build_id']])self::fail('product identity');$this->components($id,$m['schema']);return $m;
 }
 public function publishMigrated(array $j):array{
  $s=$this->state();$ctx=$j['context'];$m=$this->candidateManifest($ctx['candidate']);
  if($j['phase']!=='schema_complete'||$m['mode']!=='migration'||$m['schema']!==$j['to']||$m['source_schema']!==$j['from']||$m['sequence']!==$ctx['sequence']||hash('sha256',$m['plan'])!==$j['plan']||hash('sha256',json_encode($m,JSON_THROW_ON_ERROR))!==$ctx['manifest'])self::fail('migration publication contract');
  if($s['phase']==='ready'&&$s['current']===$m['release']&&$s['schema']===$m['schema']&&$s['sequence']===$m['sequence']&&$s['previous']===null&&$s['recovery']===$j['recovery'])return $s;
  if($s['phase']!=='staged'||$s['candidate']!==$m['release']||$s['current']!==$m['from']||$s['schema']!==$j['from']||$s['high_water']!==$m['sequence'])self::fail('migration publication contract');
  $s['current']=$m['release'];$s['previous']=null;$s['sequence']=$m['sequence'];$s['schema']=$m['schema'];$s['phase']='ready';$s['candidate']=null;$s['recovery']=$j['recovery'];$this->writeState($s);return $s;
 }
}

/** Candidate cumulative transport. The authenticated catalog selects a sequence of
 * existing signed migration archives; it never stages, migrates, or alters trust.
 * The routine dispatcher must still call Slots::inspect/stage and the existing
 * migration journal for every chosen member. No site identifier is in this format. */
final class CumulativeBundle {
 public const FORMAT='sokna-events-cumulative-migration-v1';
 private const DOMAIN="sokna-events-cumulative-migration-v1\0";
 public const COMBINED_FORMAT='sokna-events-cumulative-v2';
 private const COMBINED_DOMAIN="sokna-events-cumulative-v2\0";
 public const PRE_CONTROL_FORMAT='sokna-events-cumulative-control-first-v3';
 private const PRE_CONTROL_DOMAIN="sokna-events-cumulative-control-first-v3\0";
 private const MAX_ARCHIVE=33554432;
 private const MAX_MEMBERS=32;
 private const MAX_MANIFEST=65536;
 private static function fail():never{throw new RuntimeException('cumulative bundle incompatible');}
 private static function exact(array $v,array $keys):void{$a=array_keys($v);sort($a);sort($keys);if($a!==$keys)self::fail();}
 private static function doc(string $raw):array{$v=json_decode($raw,true,32,JSON_THROW_ON_ERROR);if(!is_array($v)||array_is_list($v))self::fail();return $v;}
 private static function hash(mixed $v):string{if(!is_string($v)||!preg_match('/^[a-f0-9]{64}$/D',$v))self::fail();return $v;}
 private static function id(mixed $v):string{if(!is_string($v)||!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D',$v))self::fail();return $v;}
 private static function seq(mixed $v,int $min=1):int{if(!is_int($v)||$v<$min||$v>2147483647)self::fail();return $v;}
 private static function pk(string $v):void{if(strlen($v)!==SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)self::fail();}
 private static function archive(string $path):ZipArchive{
  clearstatcache(true,$path);if(!is_file($path)||is_link($path)||filesize($path)<1||filesize($path)>self::MAX_ARCHIVE)self::fail();
  $z=new ZipArchive();if($z->open($path,ZipArchive::RDONLY)!==true)self::fail();return $z;
 }
 private static function bytes(ZipArchive $z,string $name,int $len):string{
  $v=$z->getFromName($name,$len+1);if(!is_string($v)||strlen($v)!==$len)self::fail();return $v;
 }
 private static function signed(ZipArchive $z,string $name,string $sigName,string $pk,string $domain=''):array{
  $s=$z->statName($name);if(!$s||$s['size']<1||$s['size']>self::MAX_MANIFEST)self::fail();
  $raw=self::bytes($z,$name,$s['size']);$sig=self::bytes($z,$sigName,64);
  if(!sodium_crypto_sign_verify_detached($sig,$domain.$raw,$pk))self::fail();return [self::doc($raw),$raw];
 }
 /** Read route metadata from the authenticated child, not from a filename or UI.
  * Full payload, PHP, DDL and DB checks remain in Slots/MigrationControl. */
 public static function describe(string $path,string $pk,?string $codeFingerprint=null):array{
  self::pk($pk);$z=self::archive($path);
  try{
   if($z->numFiles<3||$z->numFiles>Slots::MAX_FILES)self::fail();$seen=[];
   for($i=0;$i<$z->numFiles;$i++){$s=$z->statIndex($i);if(!$s||isset($seen[$s['name']]))self::fail();$seen[$s['name']]=true;}
   [$m,$raw]=self::signed($z,'manifest.json','manifest.sig',$pk);
   if(($m['format']??null)!==Slots::FORMAT||($m['product']??null)!=='sokna-events'||!in_array($m['mode']??null,['migration','code-only'],true))self::fail();
   $migration=$m['mode']==='migration';if($migration&&(!is_string($m['plan']??null)||strlen($m['plan'])>self::MAX_MANIFEST||!is_string($m['plan_sig']??null)))self::fail();
   if(!$migration&&($codeFingerprint===null||isset($m['plan'])||isset($m['plan_sig'])||isset($m['source_schema'])))self::fail();
   $from=self::id($m['from']??null);$release=self::id($m['release']??null);$sequence=self::seq($m['sequence']??null);$target=self::hash($m['schema']??null);$source=$migration?self::hash($m['source_schema']??null):$target;
   // Refuse to wrap even a correctly signed manifest with altered payload bytes.
   // Catalog identity is the existing Slots allowlist, not a new runtime inventory.
   if(!is_array($m['files']??null)||!is_array($m['components']??null))self::fail();
   Slots::coreCatalog(array_keys($m['files']));self::exact($m['components'],['ui','engine']);
   self::exact($m['components']['ui'],Slots::UI_FILES);self::exact($m['components']['engine'],Slots::ENGINE_FILES);
   $expected=['manifest.json'=>strlen($raw),'manifest.sig'=>64];$catalog=[];$sum=0;
   foreach(['core'=>$m['files'],'ui'=>$m['components']['ui'],'engine'=>$m['components']['engine']] as $kind=>$files)foreach($files as $n=>$r){
    if(!is_array($r))self::fail();self::exact($r,['bytes','sha256']);self::hash($r['sha256']);if(!is_int($r['bytes'])||$r['bytes']<1||($sum+=$r['bytes'])>Slots::MAX_BYTES)self::fail();
    $name=$kind.'/'.$n;$expected[$name]=$r['bytes'];$catalog[$name]=$r;
   }
   if(($m['files']['schema.sql']['sha256']??null)!==$target||$z->numFiles!==count($expected))self::fail();
   for($i=0;$i<$z->numFiles;$i++){$st=$z->statIndex($i);$name=$st['name'];if(!isset($expected[$name])||$st['size']!==$expected[$name]||$st['comp_method']!==ZipArchive::CM_STORE||$st['comp_size']!==$st['size']||!$z->getExternalAttributesIndex($i,$os,$attr)||($os===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)!==0100000))self::fail();}
   foreach($catalog as $name=>$r){$data=self::bytes($z,$name,$r['bytes']);if(!hash_equals($r['sha256'],hash('sha256',$data)))self::fail();unset($data);}

   if($from===$release||$release==='baseline'||($migration&&$source===$target))self::fail();
   if(!$migration){$fp=self::hash($codeFingerprint);return ['from'=>$from,'release'=>$release,'sequence'=>$sequence,'source_schema'=>$source,'schema'=>$target,'before'=>$fp,'after'=>$fp,'manifest_sha256'=>hash('sha256',$raw),'bytes'=>filesize($path),'sha256'=>hash_file('sha256',$path)];}
   $ps=base64_decode($m['plan_sig'],true);if(!is_string($ps)||strlen($ps)!==64||!sodium_crypto_sign_verify_detached($ps,$m['plan'],$pk))self::fail();
   $plan=self::doc($m['plan']);if(($plan['product']??null)!=='sokna-events'||($plan['from']??null)!==$source||($plan['to']??null)!==$target||!is_array($plan['steps']??null)||!array_is_list($plan['steps'])||count($plan['steps'])<1||count($plan['steps'])>128)self::fail();
   $before=null;$after=null;foreach($plan['steps'] as $step){if(!is_array($step))self::fail();$a=self::hash($step['before']??null);$b=self::hash($step['after']??null);if($a===$b||($after!==null&&$a!==$after))self::fail();$before??=$a;$after=$b;}
   return ['from'=>$from,'release'=>$release,'sequence'=>$sequence,'source_schema'=>$source,'schema'=>$target,'before'=>$before,'after'=>$after,'manifest_sha256'=>hash('sha256',$raw),'bytes'=>filesize($path),'sha256'=>hash_file('sha256',$path)];
  }finally{$z->close();}
 }
 /** Authenticate every control child byte without loading a second anchor class.
  * The V3 anchor repeats its immutable manifest, guard and admission checks
  * at the actual control stage/probe. */
 public static function describeControl(string $path,string $pk):array{
  self::pk($pk);$z=self::archive($path);try{
   if(filesize($path)>2228224||$z->numFiles!==6)self::fail();[$m,$raw]=self::signed($z,'manifest.json','manifest.sig',$pk,"SOKNA-CONTROL-V3\0");self::exact($m,['format','product','protocol','family','origins','sequence','files']);
   if($m['format']!=='sokna-events-control-release-v3'||$m['product']!=='sokna-events'||$m['protocol']!==3||$m['family']!=='shared-host-mysql-mariadb'||!is_array($m['origins'])||!array_is_list($m['origins'])||count($m['origins'])<1||count($m['origins'])>64)self::fail();self::seq($m['sequence']);$seen=[];
   foreach($m['origins'] as $o){if(!is_array($o))self::fail();self::exact($o,['predecessor','schema','release','db']);foreach(['predecessor','schema','db'] as $k)self::hash($o[$k]);self::id($o['release']);$h=hash('sha256',json_encode([$o['predecessor'],$o['schema'],$o['release'],$o['db']],JSON_THROW_ON_ERROR));if(isset($seen[$h]))self::fail();$seen[$h]=true;}
   if(!is_array($m['files']))self::fail();self::exact($m['files'],['Dispatch.php','FixedGate.php','MigrationJournal.php','Slots.php']);$expected=['manifest.json'=>strlen($raw),'manifest.sig'=>64];$sum=0;foreach($m['files'] as $n=>$r){if(!is_array($r))self::fail();self::exact($r,['bytes','sha256']);self::hash($r['sha256']);if(!is_int($r['bytes'])||$r['bytes']<1||($sum+=$r['bytes'])>2097152)self::fail();$expected[$n]=$r['bytes'];}
   $seen=[];for($i=0;$i<$z->numFiles;$i++){$r=$z->statIndex($i);$n=$r['name'];if(isset($seen[$n])||!isset($expected[$n])||$r['size']!==$expected[$n]||$r['comp_method']!==ZipArchive::CM_STORE||$r['comp_size']!==$r['size']||!$z->getExternalAttributesIndex($i,$os,$attr)||($os===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)!==0100000))self::fail();$seen[$n]=true;}
   foreach($m['files'] as $n=>$r){$v=self::bytes($z,$n,$r['bytes']);if(hash('sha256',$v)!==$r['sha256'])self::fail();token_get_all($v,TOKEN_PARSE);}
   return ['bytes'=>filesize($path),'sha256'=>hash_file('sha256',$path),'manifest_sha256'=>hash('sha256',$raw),'sequence'=>$m['sequence'],'origins'=>$m['origins']];
  }finally{$z->close();}
 }
 public static function manifest(array $target,array $entries,?array $control=null,bool $controlFirst=false):array{
  if($controlFirst&&$control===null)self::fail();
  self::exact($target,['release','schema','sequence']);self::id($target['release']);self::hash($target['schema']);self::seq($target['sequence']);
  if($target['release']==='baseline'||count($entries)<1||count($entries)>self::MAX_MEMBERS||!array_is_list($entries))self::fail();$seen=[];$sum=0;
  foreach($entries as $e){if(!is_array($e))self::fail();self::exact($e,['from','release','sequence','source_schema','schema','before','after','manifest_sha256','bytes','sha256']);
   foreach(['from','release'] as $k)self::id($e[$k]);foreach(['source_schema','schema','before','after','manifest_sha256','sha256'] as $k)self::hash($e[$k]);
   if(!is_int($e['bytes'])||$e['bytes']<1||($sum+=$e['bytes'])>self::MAX_ARCHIVE||self::seq($e['sequence'])>$target['sequence']||$e['from']===$e['release']||(($e['source_schema']===$e['schema'])!==($e['before']===$e['after'])) )self::fail();if(isset($seen[$e['sha256']])){if($e['source_schema']!==$e['schema'])self::fail();foreach($seen[$e['sha256']] as $prior){if($prior['before']===$e['before']||array_diff_key($prior,['before'=>true,'after'=>true])!==array_diff_key($e,['before'=>true,'after'=>true]))self::fail();}}$seen[$e['sha256']][]=$e;
  }
  $m=['format'=>self::FORMAT,'product'=>'sokna-events','target'=>$target,'packages'=>$entries];
  if($control!==null){self::exact($control,['bytes','sha256','manifest_sha256','sequence','origins']);self::hash($control['sha256']);self::hash($control['manifest_sha256']);self::seq($control['sequence']);if(!is_int($control['bytes'])||$control['bytes']<1||$control['bytes']>2228224||$sum+$control['bytes']>self::MAX_ARCHIVE||isset($seen[$control['sha256']])||count($entries)>=self::MAX_MEMBERS||!is_array($control['origins'])||!array_is_list($control['origins'])||!$control['origins'])self::fail();$m['format']=$controlFirst?self::PRE_CONTROL_FORMAT:self::COMBINED_FORMAT;$m['control']=$control;}
  return $m;
 }
 /** No guessing engine version: live fingerprint identifies the exact DDL family.
  * Must be called under the existing runtime lock, with verified ready state.
  * Build the entire unique route before any mutation. Never skip a high-water. */
 public static function route(array $manifest,array $state,string $fingerprint):array{
  $target=$manifest['target'];$from=self::id($state['current']??null);$schema=self::hash($state['schema']??null);$fp=self::hash($fingerprint);$seq=self::seq($state['sequence']??null,0);$hw=self::seq($state['high_water']??null,0);
  if(($state['phase']??null)!=='ready'||!array_key_exists('candidate',$state)||$state['candidate']!==null||$hw<$seq)self::fail();$route=[];
  for($i=0;$i<=self::MAX_MEMBERS;$i++){
   if($from===$target['release']&&$schema===$target['schema']&&$seq===$target['sequence']){
    // An already-completed bundle is a no-op only at a known final fingerprint.
    foreach($manifest['packages'] as $e)if($e['release']===$from&&$e['schema']===$schema&&$e['sequence']===$seq&&$e['after']===$fp)return $route;self::fail();
   }
   $matches=[];foreach($manifest['packages'] as $e)if($e['from']===$from&&$e['source_schema']===$schema&&$e['before']===$fp&&$e['sequence']>$hw)$matches[]=$e;
   if(count($matches)!==1)self::fail();$e=$matches[0];$route[]=$e;$from=$e['release'];$schema=$e['schema'];$fp=$e['after'];$hw=$seq=$e['sequence'];
  }self::fail();
 }
 public static function memberName(string $hash):string{return 'packages/'.self::hash($hash).'.zip';}
 public static function signInput(string $raw):string{$m=self::doc($raw);return (match($m['format']??null){self::FORMAT=>self::DOMAIN,self::COMBINED_FORMAT=>self::COMBINED_DOMAIN,self::PRE_CONTROL_FORMAT=>self::PRE_CONTROL_DOMAIN,default=>self::fail()}).$raw;}
 /** A selected member remains a normal signed archive. Temporary stream is 0600
  * and automatically removed; caller closes it in finally. Never extract paths. */
 public static function member(ZipArchive $z,array $e){
  $data=self::bytes($z,self::memberName($e['sha256']),$e['bytes']);if(!hash_equals($e['sha256'],hash('sha256',$data)))self::fail();
  $f=tmpfile();if(!$f)self::fail();try{if(fwrite($f,$data)!==strlen($data)||!fflush($f))self::fail();$p=stream_get_meta_data($f)['uri'];if(!is_file($p)||is_link($p)||(fileperms($p)&0077)!==0)self::fail();return $f;}catch(Throwable $x){fclose($f);throw $x;}
 }
 /** Authenticate outer catalog, exact file set, size limits, all child hashes and
  * their signed route identities. Return no private data and perform no writes
  * except short-lived private temporary streams. */
 public static function open(string $path,string $pk):array{
  self::pk($pk);$z=self::archive($path);
  try{
   if($z->numFiles<3||$z->numFiles>self::MAX_MEMBERS+2)self::fail();$actual=[];
   for($i=0;$i<$z->numFiles;$i++){$s=$z->statIndex($i);if(!$s||isset($actual[$s['name']])||!in_array($s['comp_method'],[ZipArchive::CM_STORE,ZipArchive::CM_DEFLATE],true)||!$z->getExternalAttributesIndex($i,$os,$attr)||($os===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)!==0100000))self::fail();$actual[$s['name']]=$s['size'];}
   $peek=$z->statName('bundle.json');if(!$peek||$peek['size']<1||$peek['size']>self::MAX_MANIFEST)self::fail();$untrusted=self::doc(self::bytes($z,'bundle.json',$peek['size']));$format=$untrusted['format']??null;$first=$format===self::PRE_CONTROL_FORMAT;$combined=$first||$format===self::COMBINED_FORMAT;
   [$m,$raw]=self::signed($z,'bundle.json','bundle.sig',$pk,$first?self::PRE_CONTROL_DOMAIN:($combined?self::COMBINED_DOMAIN:self::DOMAIN));self::exact($m,$combined?['format','product','target','packages','control']:['format','product','target','packages']);if($m['format']!==($first?self::PRE_CONTROL_FORMAT:($combined?self::COMBINED_FORMAT:self::FORMAT))||$m['product']!=='sokna-events'||!is_array($m['target'])||!is_array($m['packages'])||($combined&&!is_array($m['control'])))self::fail();self::manifest($m['target'],$m['packages'],$m['control']??null,$first);
   $expected=['bundle.json'=>strlen($raw),'bundle.sig'=>64];foreach($m['packages'] as $e)$expected[self::memberName($e['sha256'])]=$e['bytes'];if($combined)$expected[self::memberName($m['control']['sha256'])]=$m['control']['bytes'];ksort($expected);ksort($actual);if($expected!==$actual)self::fail();
   if($combined){$f=self::member($z,$m['control']);try{if(self::describeControl(stream_get_meta_data($f)['uri'],$pk)!==$m['control'])self::fail();}finally{fclose($f);}}
   foreach($m['packages'] as $e){$f=self::member($z,$e);try{if(self::describe(stream_get_meta_data($f)['uri'],$pk,$e['before'])!==$e)self::fail();}finally{fclose($f);}}
   // No incomplete/dangling/ambiguous route may be shipped, even for an unused origin.
   foreach($m['packages'] as $e)self::route($m,['current'=>$e['from'],'schema'=>$e['source_schema'],'sequence'=>0,'high_water'=>0,'phase'=>'ready','candidate'=>null],$e['before']);
   return ['manifest'=>$m,'archive_sha256'=>hash_file('sha256',$path)];
  }finally{$z->close();}
 }
}
/** Durable chain receipt around existing Slots and MigrationJournal; no alternative
 * migration engine. The archive is private, immutable by protocol, and reopened
 * against its signed catalog. Every boundary is inferred from the real release
 * state, not a stored progress counter. Caller holds the existing runtime lock. */
final class CumulativeRun {
 private const RECEIPT='routine-cumulative.json';
 private const MAX_ARCHIVE=33554432;
 private static function fail():never{throw new RuntimeException('cumulative receipt');}
 private static function hash(mixed $x):string{if(!is_string($x)||!preg_match('/^[a-f0-9]{64}$/D',$x))self::fail();return $x;}
 private static function dir(string $p):void{clearstatcache(true,$p);if(!is_dir($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0)self::fail();}
 private static function file(string $p,int $max):void{clearstatcache(true,$p);if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>$max)self::fail();}
 private static function exact(array $x,array $keys):void{$a=array_keys($x);sort($a);sort($keys);if($a!==$keys)self::fail();}
 private static function atomic(string $p,string $bytes):void{
  $t=$p.'.tmp-'.bin2hex(random_bytes(16));$old=umask(0077);try{$h=fopen($t,'xb');}finally{umask($old);}if(!$h)self::fail();
  try{try{for($i=0,$n=strlen($bytes);$i<$n;){$w=fwrite($h,substr($bytes,$i));if(!$w)self::fail();$i+=$w;}if(!fflush($h)||!fsync($h))self::fail();}finally{fclose($h);}
   if(is_link($p)||!rename($t,$p))self::fail();$d=@fopen(dirname($p),'r');if($d){@fsync($d);fclose($d);}
  }finally{if(is_file($t)&&!is_link($t))unlink($t);}
 }
 /** A new immutable gateway may upload once. The authenticated inspect request
  * stores only a private preview, not an admitted update. Confirmation repeats
  * full route inspection and binds the exact archive and current session. */
 public static function rememberPreview(string $root,string $archive,string $sha,string $csrf):void{
  self::dir($root);self::hash($sha);$bytes=file_get_contents($archive,false,null,0,self::MAX_ARCHIVE+1);if(!is_string($bytes)||strlen($bytes)>self::MAX_ARCHIVE||hash('sha256',$bytes)!==$sha)self::fail();
  self::atomic($root.'/routine-preview.zip',$bytes);unset($bytes);self::atomic($root.'/routine-preview.json',json_encode(['archive_sha256'=>$sha,'session'=>hash('sha256',$csrf),'expires'=>time()+1800],JSON_THROW_ON_ERROR));
 }
 public static function previewPath(string $root,string $sha,string $csrf):string{
  self::hash($sha);self::file($root.'/routine-preview.json',4096);$r=json_decode(file_get_contents($root.'/routine-preview.json'),true,8,JSON_THROW_ON_ERROR);if(!is_array($r))self::fail();self::exact($r,['archive_sha256','session','expires']);if($r['archive_sha256']!==$sha||!hash_equals(hash('sha256',$csrf),$r['session'])||!is_int($r['expires'])||$r['expires']<time()||$r['expires']>time()+1800)self::fail();$p=$root.'/routine-preview.zip';self::file($p,self::MAX_ARCHIVE);if(hash_file('sha256',$p)!==$sha)self::fail();return $p;
 }
 public static function forgetPreview(string $root):void{foreach(['routine-preview.json','routine-preview.zip'] as $n){$p=$root.'/'.$n;if(is_file($p)&&!is_link($p)&&realpath($p)===$p)@unlink($p);}}
 public static function publicKey(string $root):string{
  $p=$root.'/release-trust.pub';self::file($p,256);$v=trim(file_get_contents($p));$pk=base64_decode($v,true);if(!is_string($pk)||strlen($pk)!==32||base64_encode($pk)!==$v)self::fail();return $pk;
 }
 public static function isBundle(string $path):bool{
  $z=new ZipArchive();if($z->open($path,ZipArchive::RDONLY)!==true)return false;try{return $z->locateName('bundle.json')!==false||$z->locateName('bundle.sig')!==false;}finally{$z->close();}
 }
 public static function withMember(string $path,array $e,callable $f):mixed{
  $z=new ZipArchive();if($z->open($path,ZipArchive::RDONLY)!==true)self::fail();try{$h=CumulativeBundle::member($z,$e);try{return $f(stream_get_meta_data($h)['uri']);}finally{fclose($h);}}finally{$z->close();}
 }
 public static function origin(array $s,string $fp):array{
  return ['current'=>$s['current'],'schema'=>$s['schema'],'sequence'=>$s['sequence'],'high_water'=>$s['high_water'],'phase'=>$s['phase'],'candidate'=>$s['candidate'],'fingerprint'=>self::hash($fp)];
 }
 /** Confirm exact path as well as the outer hash, including consumed high-water. */
 /** The order is authenticated by the outer domain; it is never selected by a request. */
 public static function controlCheckpoint(array $origin,array $target,array $route,bool $first):array{
  if($first)return ['release'=>$origin['current'],'schema'=>$origin['schema'],'sequence'=>$origin['sequence'],'high_water'=>$origin['high_water'],'fingerprint'=>$origin['fingerprint']];
  return $target+['high_water'=>$target['sequence'],'fingerprint'=>$route[count($route)-1]['after']];
 }
 public static function controlOrigin(string $root,array $control,array $target,string $fp):array{
  $a=new ControlAnchor($root);$s=$a->state();if(($s['format']??null)!==3||$s['phase']!=='ready'||$s['candidate']!==null||$control['sequence']<=$s['high_water'])self::fail();$a->activeDir();
  foreach($control['origins'] as $o)if($o['predecessor']===$s['active']&&$o['schema']===$target['schema']&&$o['release']===$target['release']&&$o['db']===$fp)return ['active'=>$s['active'],'sequence'=>$s['sequence'],'high_water'=>$s['high_water']];self::fail();
 }
 public static function confirmation(array $origin,array $route,array $target,?array $control=null,?array $controlOrigin=null):string{
  $a=[$origin,array_column($route,'sha256'),$target];if($control!==null)$a[]=[$control,$controlOrigin];return $target['release'].':'.hash('sha256',json_encode($a,JSON_THROW_ON_ERROR));
 }
 /** Derived solely from current verified control state and the admitted signed
  * descriptor. Never advance or restage a consumed control sequence. */
 public static function controlPhase(string $root,array $r):string{
  $a=new ControlAnchor($root);$s=$a->state();$o=$r['control_origin'];$c=$r['control'];$v=$a->verify($s['active']);if($v['sequence']!==$s['sequence'])self::fail();
  if($s['format']!==3)return 'blocked';
  if($s['phase']==='ready'&&$s['candidate']===null&&$s['active']===$c['manifest_sha256']&&$s['sequence']===$c['sequence']&&$s['high_water']===$c['sequence'])return 'complete';
  if($s['active']!==$o['active']||$s['sequence']!==$o['sequence'])return 'blocked';
  if($s['phase']==='ready'&&$s['candidate']===null&&$s['high_water']===$o['high_water'])return 'control-stage';
  if($s['candidate']!==$c['manifest_sha256']||$s['high_water']!==$c['sequence'])return 'blocked';$a->verify($s['candidate']);return match($s['phase']){'staged'=>'control-prepare','prepared'=>'control-probe',default=>'blocked'};
 }
 public static function create(string $root,string $archive,array $opened,array $origin,array $route,?array $controlOrigin=null):array{
  self::dir($root);if(!$route||($opened['archive_sha256']??null)!==hash_file('sha256',$archive)||CumulativeBundle::route($opened['manifest'],$origin,$origin['fingerprint'])!==$route)self::fail();
  $prev=self::read($root);if($prev!==null){if($prev['outcome']===null)self::fail();self::retire($root);}
  $id=bin2hex(random_bytes(16));$dir=$root.'/routine-chain-'.$id;if(!mkdir($dir,0700))self::fail();
  $bytes=file_get_contents($archive,false,null,0,self::MAX_ARCHIVE+1);if(!is_string($bytes)||strlen($bytes)>self::MAX_ARCHIVE||hash('sha256',$bytes)!==$opened['archive_sha256'])self::fail();
  self::atomic($dir.'/archive.zip',$bytes);unset($bytes);
  $r=['format'=>1,'id'=>$id,'archive_sha256'=>$opened['archive_sha256'],'origin'=>$origin,'target'=>$opened['manifest']['target'],'members'=>array_column($route,'sha256'),'started_at'=>time(),'recovery'=>null,'outcome'=>null];
  if(isset($opened['manifest']['control'])){$first=$opened['manifest']['format']===CumulativeBundle::PRE_CONTROL_FORMAT;$checkpoint=self::controlCheckpoint($origin,$r['target'],$route,$first);if($first&&(!defined(ControlAnchor::class.'::COMBINED_PRE_CONTROL_ABI')||ControlAnchor::COMBINED_PRE_CONTROL_ABI!==1))self::fail();if($controlOrigin===null||self::controlOrigin($root,$opened['manifest']['control'],$checkpoint,$checkpoint['fingerprint'])!==$controlOrigin)self::fail();$r['format']=2;$r['control']=$opened['manifest']['control'];$r['control_origin']=$controlOrigin;}elseif($controlOrigin!==null)self::fail();
  // Receipt publication is the commit point. An unreferenced dir after a crash is inert.
  self::save($root,$r);return self::read($root);
 }
 public static function retire(string $root):void{$r=self::read($root);if($r===null)return;if($r['outcome']===null)self::fail();$copy=$r;unset($copy['archive'],$copy['route'],$copy['control_first']);self::atomic(dirname($r['archive']).'/receipt.json',json_encode($copy,JSON_THROW_ON_ERROR));if(!unlink($root.'/'.self::RECEIPT))self::fail();}
 private static function save(string $root,array $r):void{unset($r['archive'],$r['route'],$r['control_first']);self::atomic($root.'/'.self::RECEIPT,json_encode($r,JSON_THROW_ON_ERROR));}
 private static function receipt(string $root):?array{
  $p=$root.'/'.self::RECEIPT;if(!file_exists($p)&&!is_link($p))return null;self::dir($root);self::file($p,65536);
  $r=json_decode(file_get_contents($p),true,16,JSON_THROW_ON_ERROR);if(!is_array($r))self::fail();self::exact($r,($r['format']??null)===2?['format','id','archive_sha256','origin','target','members','started_at','recovery','outcome','control','control_origin']:['format','id','archive_sha256','origin','target','members','started_at','recovery','outcome']);
  if(!in_array($r['format'],[1,2],true)||!is_string($r['id'])||!preg_match('/^[a-f0-9]{32}$/D',$r['id'])||!is_int($r['started_at'])||$r['started_at']<1||!in_array($r['outcome'],[null,'complete','cancelled'],true)||!is_array($r['origin'])||!is_array($r['members'])||!array_is_list($r['members'])||!$r['members'])self::fail();
  if($r['format']===2){if(!is_array($r['control'])||!is_array($r['control_origin']))self::fail();self::exact($r['control_origin'],['active','sequence','high_water']);self::hash($r['control_origin']['active']);if(!is_int($r['control_origin']['sequence'])||!is_int($r['control_origin']['high_water'])||$r['control_origin']['high_water']<$r['control_origin']['sequence'])self::fail();}
  self::exact($r['origin'],['current','schema','sequence','high_water','phase','candidate','fingerprint']);self::hash($r['origin']['fingerprint']);self::hash($r['archive_sha256']);
  if($r['recovery']!==null){if(!is_array($r['recovery']))self::fail();self::exact($r['recovery'],['name','sha256']);self::hash($r['recovery']['sha256']);if(!is_string($r['recovery']['name'])||!preg_match('/^sokna-recovery-[a-f0-9]{32}\.skb$/D',$r['recovery']['name']))self::fail();}
  return $r;
 }
 /** Read only the small private journal for ordinary runtime admission. The
  * coordinator still verifies the full signed archive on every update action. */
 public static function pending(string $root):bool{
  $r=self::receipt($root);return $r!==null&&$r['outcome']===null;
 }
 public static function read(string $root):?array{
  $r=self::receipt($root);if($r===null)return null;
  $dir=$root.'/routine-chain-'.$r['id'];self::dir($dir);$archive=$dir.'/archive.zip';self::file($archive,self::MAX_ARCHIVE);if(hash_file('sha256',$archive)!==$r['archive_sha256'])self::fail();
  $opened=CumulativeBundle::open($archive,self::publicKey($root));if($opened['manifest']['target']!==$r['target']||($opened['manifest']['control']??null)!==($r['control']??null)||($r['format']===2)!==isset($opened['manifest']['control']))self::fail();$route=CumulativeBundle::route($opened['manifest'],$r['origin'],$r['origin']['fingerprint']);if(array_column($route,'sha256')!==$r['members'])self::fail();
  return $r+['archive'=>$archive,'route'=>$route]+($opened['manifest']['format']===CumulativeBundle::PRE_CONTROL_FORMAT?['control_first'=>true]:[]);
 }
 public static function finish(string $root,array $r,string $outcome):void{
  if($r['outcome']!==null||!in_array($outcome,['complete','cancelled'],true))self::fail();$r['outcome']=$outcome;self::save($root,$r);$copy=$r;unset($copy['archive'],$copy['route'],$copy['control_first']);self::atomic(dirname($r['archive']).'/receipt.json',json_encode($copy,JSON_THROW_ON_ERROR));
 }
 /** Return boundary/pending/complete only on exact identity and sequence. A
  * consumed sequence with source still active is never restaged. DDL intent
  * is handed to the existing journal reconciliation fence, never retried. */
 public static function position(array $r,array $s,?array $j,?string $fp):array{
  if($r['outcome']!==null)return ['kind'=>$r['outcome'],'index'=>null];
  $old=$r['origin'];$route=$r['route'];
  foreach($route as $i=>$e){
   $atSource=$s['current']===$e['from']&&$s['schema']===$e['source_schema']&&$s['sequence']===$old['sequence'];
   if($atSource&&$s['phase']==='ready'&&$s['candidate']===null&&$j===null){
    if($s['high_water']!==$old['high_water']||$fp!==$e['before'])return ['kind'=>'blocked','index'=>$i];
    return ['kind'=>'boundary','index'=>$i];
   }
   $published=$j!==null&&($j['phase']??null)==='schema_complete'&&$s['phase']==='ready'&&$s['candidate']===null&&$s['current']===$e['release']&&$s['schema']===$e['schema']&&$s['sequence']===$e['sequence']&&$s['high_water']===$e['sequence'];
   if(($atSource&&in_array($s['phase'],['staged','probing'],true)&&$s['candidate']===$e['release']&&$s['high_water']===$e['sequence'])||$published){
    if($j!==null&&(!in_array($j['phase']??null,['checkpoint','schema_complete'],true)||($j['context']['candidate']??null)!==$e['release']||($j['context']['sequence']??null)!==$e['sequence']))return ['kind'=>'blocked','index'=>$i];
    return ['kind'=>'child','index'=>$i];
   }
   $old=['sequence'=>$e['sequence'],'high_water'=>$e['sequence']];
  }
  $last=$route[count($route)-1];if($j===null&&$s['phase']==='ready'&&$s['candidate']===null&&$s['current']===$last['release']&&$s['schema']===$last['schema']&&$s['sequence']===$last['sequence']&&$s['high_water']===$last['sequence']&&$fp===$last['after'])return ['kind'=>'complete','index'=>count($route)];
  return ['kind'=>'blocked','index'=>null];
 }
 public static function childReceipt(array $r,array $e):array{
  return ['id'=>$r['id'],'from'=>$e['from'],'release'=>$e['release'],'sequence'=>$e['sequence'],'manifest_sha256'=>$e['manifest_sha256'],'archive_sha256'=>$e['sha256'],'started_at'=>$r['started_at']];
 }
 /** Hold the original encrypted backup and sidecar outside the old runtime's
  * rolling retention catalog. Copy uses a private, fsynced temporary file. This is not a new backup format. */
 public static function pin(string $root,array $r,array $pin):void{
  $name=$pin['name']??null;$hash=self::hash($pin['sha256']??null);if(!is_string($name)||!preg_match('/^sokna-recovery-[a-f0-9]{32}\.skb$/D',$name))self::fail();
  if($r['recovery']!==null){self::checkPin($r);return;}
  $src=$root.'/backups/'.$name;self::file($src,PHP_INT_MAX);self::file($src.'.json',65536);$receipt=json_decode(file_get_contents($src.'.json'),true,16,JSON_THROW_ON_ERROR);
  if(($receipt['name']??null)!==$name||($receipt['sha256']??null)!==$hash||($receipt['verified']??null)!==true||($receipt['kind']??null)!=='recovery'||($receipt['schema']??null)!==$r['origin']['schema']||($receipt['bytes']??null)!==filesize($src)||hash_file('sha256',$src)!==$hash)self::fail();
  $dest=dirname($r['archive']).'/'.$name;if(!file_exists($dest)&&!is_link($dest)){
   $tmp=$dest.'.tmp-'.bin2hex(random_bytes(16));$old=umask(0077);try{$out=fopen($tmp,'xb');}finally{umask($old);}if(!$out)self::fail();
   try{try{$in=fopen($src,'rb');if(!$in)self::fail();try{if(stream_copy_to_stream($in,$out)!==filesize($src)||!fflush($out)||!fsync($out))self::fail();}finally{fclose($in);}}finally{fclose($out);}if(hash_file('sha256',$tmp)!==$hash||!rename($tmp,$dest))self::fail();}finally{if(is_file($tmp)&&!is_link($tmp))unlink($tmp);}
  }
  self::file($dest,PHP_INT_MAX);if(hash_file('sha256',$dest)!==$hash)self::fail();self::atomic($dest.'.json',file_get_contents($src.'.json'));$schema=$r['origin']['schema'];self::hash($schema);$schemaPath=$root.'/backups/schema-'.$schema.'.json';self::file($schemaPath,1048576);$schemaBytes=file_get_contents($schemaPath);$doc=json_decode($schemaBytes,true,8,JSON_THROW_ON_ERROR);if(!is_array($doc)||array_keys($doc)!==['schema']||!is_string($doc['schema'])||hash('sha256',$doc['schema'])!==$schema)self::fail();self::atomic(dirname($dest).'/schema-'.$schema.'.json',$schemaBytes);$r['recovery']=['name'=>$name,'sha256'=>$hash];self::save($root,$r);self::checkPin($r);
 }
 public static function checkPin(array $r):void{
  if($r['recovery']===null)self::fail();$p=dirname($r['archive']).'/'.$r['recovery']['name'];self::file($p,PHP_INT_MAX);self::file($p.'.json',65536);$m=json_decode(file_get_contents($p.'.json'),true,16,JSON_THROW_ON_ERROR);
  if(($m['name']??null)!==$r['recovery']['name']||($m['sha256']??null)!==$r['recovery']['sha256']||($m['schema']??null)!==$r['origin']['schema']||($m['verified']??null)!==true||($m['kind']??null)!=='recovery'||($m['bytes']??null)!==filesize($p)||hash_file('sha256',$p)!==$r['recovery']['sha256'])self::fail();
  $schema=$r['origin']['schema'];$sp=dirname($p).'/schema-'.self::hash($schema).'.json';self::file($sp,1048576);$doc=json_decode(file_get_contents($sp),true,8,JSON_THROW_ON_ERROR);if(!is_array($doc)||array_keys($doc)!==['schema']||!is_string($doc['schema'])||hash('sha256',$doc['schema'])!==$schema)self::fail();
 }
}
