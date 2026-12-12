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
 private function manifest(string $raw,string $signature):array{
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
   $plan=(new MigrationJournal($this->root))->validatePlan($m['plan'],$sig,$m['source_schema'],$m['schema']);
   if(in_array($plan['format'],[MigrationJournal::PAYMENT_FORMAT,MigrationJournal::DELIVERY_FORMAT,MigrationJournal::VENUE_FORMAT,MigrationJournal::ALLOCATION_FORMAT,MigrationJournal::CRM_FORMAT],true))$this->verifyRescue();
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
 public function activeCore():string{
  $this->migrationGuard();
  $s=$this->state();if(!in_array($s['phase'],['ready','staged'],true))self::fail('maintenance pending');
  $v=$this->verifySlot($s['current'],$s['schema']);if($v['sequence']!==$s['sequence'])self::fail('slot sequence');return $v['path'];
 }
 /** Open and validate the same signed archive contract for preview and staging.
  * No extraction, state change, or high-water consumption in this function. */
 private function archiveContract(ZipArchive $z,array $s):array{
  if($z->numFiles<count(self::CORE_FILES)+2||$z->numFiles>self::MAX_FILES)self::fail('archive file set');
  $raw=$z->getFromName('manifest.json',65537);$sig=$z->getFromName('manifest.sig',65);
  if(!is_string($raw)||strlen($raw)>65536||!is_string($sig))self::fail('manifest');
  $m=$this->manifest($raw,$sig);
  if($m['from']!==$s['current']||$m['sequence']<=$s['high_water']||($m['mode']==='migration'?$m['source_schema']:$m['schema'])!==$s['schema']||$m['release']==='baseline')self::fail('incompatible source or schema');
  if(isset($m['components'])&&!is_file($this->root.'/baseline-components.json'))self::fail('component loader required');
  if(!isset($m['components'])&&$s['current']!=='baseline'&&isset($this->candidateManifest($s['current'])['components']))self::fail('complete component bundle required');
  $dest=$this->base.'/'.$m['release'];if(file_exists($dest)||is_link($dest))self::fail('release exists');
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
 public function inspect(string $zip,?callable $migrationCheck=null):array{
  $this->migrationGuard();$s=$this->state();if($s['phase']!=='ready')self::fail('pending update');
  $this->activeCore();$z=$this->archiveOpen($zip);
  try{
   [$m,$raw]=$this->archiveContract($z,$s);$identity=null;$routine=false;$migrationAbi=false;$targetSchema=null;$migration=null;
   foreach($m['files'] as $n=>$r){$data=self::archiveMember($z,'core/'.$n,$r);if($n==='Installer.php')$identity=self::sourceIdentity($data);if($n==='schema.sql')$targetSchema=$data;}
   foreach($m['components']??[] as $kind=>$catalog)foreach($catalog as $n=>$r){$data=self::archiveMember($z,$kind.'/'.$n,$r);if($kind==='engine'&&$n==='Control.php'){$routine=preg_match('/^ public const ROUTINE_ABI=1;$/m',$data)===1;$migrationAbi=preg_match('/^ public const ROUTINE_MIGRATION_ABI=1;$/m',$data)===1;}}
   if(isset($m['product_version'])&&$identity!==['product_version'=>$m['product_version'],'build_id'=>$m['build_id']])self::fail('product identity');
   if($m['mode']==='migration'&&$migrationCheck!==null){if(!$migrationAbi||!is_string($targetSchema))self::fail('routine incompatible');$migration=$migrationCheck($m,$targetSchema);}
   $digest=hash_file('sha256',$zip);if(!is_string($digest))self::fail('archive');
   return ['from'=>$m['from'],'release'=>$m['release'],'sequence'=>$m['sequence'],'mode'=>$m['mode'],'schema'=>$m['schema'],'identity'=>$identity,'archive_sha256'=>$digest,'components'=>isset($m['components']),'routine_abi'=>$routine,'migration_abi'=>$migrationAbi,'migration'=>$migration,'manifest_sha256'=>hash('sha256',$raw)];
  }finally{$z->close();}
 }
 /** Caller holds the same exclusive runtime.lock used by every writer. */
 public function stage(string $zip):array{
  $this->migrationGuard();$s=$this->state();if($s['phase']!=='ready')self::fail('pending update');
  $z=$this->archiveOpen($zip);$work=null;
  try{
   [$m,$raw,$sig,$dest]=$this->archiveContract($z,$s);
   $work=$this->base.'/.stage-'.bin2hex(random_bytes(16));if(!mkdir($work,0700)||!mkdir($work.'/core',0700))self::fail('stage directory');
   foreach($m['files'] as $n=>$r){$data=self::archiveMember($z,'core/'.$n,$r);self::put($work.'/core/'.$n,$data);}
   foreach($m['components']??[] as $kind=>$catalog){
    if(!mkdir($work.'/'.$kind,0700))self::fail('stage directory');
    foreach($catalog as $n=>$r){$data=self::archiveMember($z,$kind.'/'.$n,$r);self::put($work.'/'.$kind.'/'.$n,$data);}
   }
   if(isset($m['components']))$this->componentSet($work,$m['components']);
   self::put($work.'/manifest.json',$raw);self::put($work.'/manifest.sig',$sig);$this->verifyFiles($work.'/core',$m['files']);
   if(isset($m['product_version'])&&self::coreIdentity($work.'/core')!==['product_version'=>$m['product_version'],'build_id'=>$m['build_id']])self::fail('product identity');
   if(!rename($work,$dest))self::fail('stage publish');$work=null;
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
 /** Only code-only rollback. No database restoration or migration replay here. */
 public function rollback():array{
  $this->migrationGuard();
  $s=$this->state();if($s['phase']==='recovery_required')self::fail('database recovery required');
  if(in_array($s['phase'],['staged','probing'],true)){
   $this->verifySlot($s['current'],$s['schema']);$s['candidate']=null;$s['phase']='ready';$this->writeState($s);return $s;
  }
  if($s['previous']===null)self::fail('no previous release');
  $v=$this->verifySlot($s['previous'],$s['schema']);$s['current']=$s['previous'];$s['previous']=null;$s['sequence']=$v['sequence'];$this->writeState($s);return $s;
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
