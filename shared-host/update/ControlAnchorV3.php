<?php
declare(strict_types=1);
namespace SoknaEvents\Update;
use RuntimeException;use Throwable;use PDO;use ZipArchive;
/** Small stable selector. No candidate can replace this file, rescue, trust, or web entrypoints.
 * Protocol 3 retains release-state v1 and SKB1 recovery ABI. All mutation is serialized
 * with the same runtime lock as application writers; each request loads exactly one slot. */
final class ControlAnchor {
 public const FORMAT='sokna-events-control-release-v3';
 // A fresh anchor may admit the authenticated control at the original boundary.
 public const COMBINED_PRE_CONTROL_ABI=1;
 public const SIGN_DOMAIN="SOKNA-CONTROL-V3\0";
 public const FILES=['Dispatch.php','FixedGate.php','MigrationJournal.php','Slots.php'];
 private const LIMIT=2097152;
 private string $base;
 public function __construct(private string $root){self::dir($root);$this->base=$root.'/control-releases';}
 private static function fail(string $m):never{throw new RuntimeException($m);}
 private static function dir(string $p):void{clearstatcache(true);if(!is_dir($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0)self::fail('control directory');}
 private static function read(string $p,int $max=self::LIMIT):string{clearstatcache(true);if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>$max)self::fail('control file');$v=file_get_contents($p,false,null,0,$max+1);if(!is_string($v)||strlen($v)>$max)self::fail('control file');return $v;}
 private static function json(string $s):array{$v=json_decode($s,true,16,JSON_THROW_ON_ERROR);if(!is_array($v)||array_is_list($v))self::fail('control document');return $v;}
 private static function exact(array $v,array $keys):void{$a=array_keys($v);sort($a);sort($keys);if($a!==$keys)self::fail('control fields');}
 private static function digest(mixed $v):string{if(!is_string($v)||!preg_match('/^[a-f0-9]{64}$/D',$v))self::fail('control digest');return $v;}
 private static function id(mixed $v):string{if(!is_string($v)||!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D',$v))self::fail('control release id');return $v;}
 private static function write(string $p,string $bytes,bool $replace=false):void{
  $t=$p.'.tmp-'.bin2hex(random_bytes(12));$old=umask(0077);try{$f=fopen($t,'xb');}finally{umask($old);}if(!$f)self::fail('control write');
  try{try{for($i=0,$n=strlen($bytes);$i<$n;){$w=fwrite($f,substr($bytes,$i));if(!$w)self::fail('control write');$i+=$w;}if(!fflush($f)||!fsync($f))self::fail('control write');}finally{fclose($f);}
   if(is_link($p)||(!$replace&&file_exists($p))||!rename($t,$p))self::fail('control publish');
   // File data is synced before atomic rename; fsync directory where supported.
   $d=@fopen(dirname($p),'r');if($d){@fsync($d);fclose($d);}
  }finally{if(is_file($t)&&!is_link($t))unlink($t);}
 }
 private static function lock(string $root,string $name,bool $exclusive){self::dir($root);$p=$root.'/'.$name;if(is_link($p))self::fail('maintenance_busy');$old=umask(0077);try{$h=@fopen($p,'c+b');}finally{umask($old);}if(!$h||!flock($h,($exclusive?LOCK_EX:LOCK_SH)|LOCK_NB)){if($h)fclose($h);self::fail('maintenance_busy');}if((fileperms($p)&0077)!==0||realpath($p)!==$p){fclose($h);self::fail('maintenance_busy');}return $h;}
 public static function runtimeLock(string $root,bool $exclusive){return self::lock($root,'runtime.lock',$exclusive);}
 private function trust():string{$raw=trim(self::read($this->root.'/release-trust.pub',256));$pk=base64_decode($raw,true);if(!is_string($pk)||strlen($pk)!==32||base64_encode($pk)!==$raw)self::fail('control trust');return $pk;}
 private static function catalog(array $files):void{self::exact($files,self::FILES);$sum=0;foreach($files as $r){if(!is_array($r))self::fail('control catalog');self::exact($r,['bytes','sha256']);self::digest($r['sha256']);if(!is_int($r['bytes'])||$r['bytes']<1||$r['bytes']>self::LIMIT||($sum+=$r['bytes'])>self::LIMIT)self::fail('control size');}}
 private function manifest(string $raw,string $sig):array{
  if(strlen($sig)!==64||!sodium_crypto_sign_verify_detached($sig,self::SIGN_DOMAIN.$raw,$this->trust()))self::fail('control signature');$m=self::json($raw);
  self::exact($m,['format','product','protocol','family','origins','sequence','files']);
  if($m['format']!==self::FORMAT||$m['product']!=='sokna-events'||$m['protocol']!==3||$m['family']!=='shared-host-mysql-mariadb'||!is_int($m['sequence'])||$m['sequence']<1||$m['sequence']>2147483647)self::fail('control protocol');
  if(!is_array($m['origins'])||!array_is_list($m['origins'])||count($m['origins'])<1||count($m['origins'])>64)self::fail('control origins');$seen=[];
  foreach($m['origins'] as $o){if(!is_array($o))self::fail('control origins');self::exact($o,['predecessor','schema','release','db']);self::digest($o['predecessor']);self::digest($o['schema']);self::id($o['release']);self::digest($o['db']);$h=hash('sha256',json_encode([$o['predecessor'],$o['schema'],$o['release'],$o['db']],JSON_THROW_ON_ERROR));if(isset($seen[$h]))self::fail('control origins');$seen[$h]=true;}self::catalog($m['files']);return $m;
 }
 private function baseline():array{$raw=self::read($this->root.(defined('SOKNA_V3_TRANSFER_SEQUENCE')?'/control-root-v3/baseline.json':'/control-baseline.json'),65536);$b=self::json($raw);self::exact($b,['format','files']);if($b['format']!==3)self::fail('control baseline');self::catalog($b['files']);return [hash('sha256',$raw),$b['files']];}
 public function verify(string $id):array{
  self::digest($id);[$baseline,$files]=$this->baseline();$seq=defined('SOKNA_V3_TRANSFER_SEQUENCE')?SOKNA_V3_TRANSFER_SEQUENCE:0;
  if($id===$baseline)$dir=$this->root.(defined('SOKNA_V3_TRANSFER_SEQUENCE')?'/control-root-v3':'/control');else{self::dir($this->base);$dir=$this->base.'/'.$id;self::dir($dir);$raw=self::read($dir.'/manifest.json',65536);if(hash('sha256',$raw)!==$id)self::fail('control identity');$m=$this->manifest($raw,self::read($dir.'/manifest.sig',64));$this->admission($dir,$id);$files=$m['files'];$seq=$m['sequence'];$actual=array_values(array_diff(scandir($dir),['.','..']));sort($actual);$want=[...self::FILES,'manifest.json','manifest.sig','admission.json'];sort($want);if($actual!==$want)self::fail('control file set');}
  self::dir($dir);foreach($files as $name=>$r){$v=self::read($dir.'/'.$name);if(strlen($v)!==$r['bytes']||hash('sha256',$v)!==$r['sha256'])self::fail('control integrity');token_get_all($v,TOKEN_PARSE);}return ['dir'=>$dir,'sequence'=>$seq];
 }
 public function state():array{
  $s=self::json(self::read($this->root.'/control-state.json',65536));self::exact($s,['format','active','previous','sequence','high_water','phase','candidate','guard','recovery']);
  if($s['format']!==3||!is_int($s['sequence'])||!is_int($s['high_water'])||$s['sequence']<0||$s['high_water']<$s['sequence']||!in_array($s['phase'],['ready','staged','prepared'],true))self::fail('control state');self::digest($s['active']);foreach(['previous','candidate'] as $k)if($s[$k]!==null)self::digest($s[$k]);
  if(($s['phase']==='ready')!==($s['candidate']===null)||($s['candidate']!==null&&$s['candidate']===$s['active']))self::fail('control state');
  if($s['guard']!==null){self::exact($s['guard'],['app','db']);self::digest($s['guard']['app']);self::digest($s['guard']['db']);}
  if($s['recovery']!==null){self::exact($s['recovery'],['name','sha256']);if(!preg_match('/^sokna-recovery-[a-f0-9]{32}\.skb$/D',$s['recovery']['name']??''))self::fail('control pin');self::digest($s['recovery']['sha256']);}
  if($s['phase']==='prepared'&&($s['guard']===null||$s['recovery']===null))self::fail('control state');return $s;
 }
 private function save(array $s):void{self::write($this->root.'/control-state.json',json_encode($s,JSON_THROW_ON_ERROR),true);}
 private function prune(array $s):void{
  // Retention is non-authoritative; failure leaves a harmless unselected directory.
  try{self::dir($this->base);foreach(new \FilesystemIterator($this->base,\FilesystemIterator::SKIP_DOTS) as $entry){$id=$entry->getFilename();if(!preg_match('/^[a-f0-9]{64}$/D',$id)||in_array($id,[$s['active'],$s['previous'],$s['candidate']],true))continue;
   try{$v=$this->verify($id);if($v['sequence']>$s['high_water'])continue;foreach([...self::FILES,'manifest.json','manifest.sig','admission.json'] as $n)unlink($v['dir'].'/'.$n);rmdir($v['dir']);}catch(Throwable){}
  }}catch(Throwable){}
 }
 public function activeDir():string{$s=$this->state();if($s['phase']!=='ready')self::fail('control maintenance pending');$v=$this->verify($s['active']);if($v['sequence']!==$s['sequence'])self::fail('control sequence');return $v['dir'];}
 private function cfg():array{return self::json(self::read($this->root.'/config.json',1048576));}
 // The existing random rate secret is regenerated on independent restore. Only a
 // domain-separated identifier is exposed. Control packages cannot replay on a fresh root.
 private function installation(array $cfg):string{return hash_hmac('sha256','sokna-control-installation-v3',self::digest($cfg['rate']??null));}
 private function matchesOrigin(array $m,array $s,array $app,array $guard):void{
  foreach($m['origins'] as $o)if($o['predecessor']===$s['active']&&$o['schema']===$app['state']['schema']&&$o['release']===$app['state']['current']&&$o['db']===$guard['db'])return;
  self::fail('control predecessor');
 }
 private function admissionBytes(string $id,array $guard):string{
  self::digest($id);self::exact($guard,['app','db']);self::digest($guard['app']);self::digest($guard['db']);
  $a=['id'=>$id,'installation'=>$this->installation($this->cfg()),'guard'=>$guard];$a['mac']=hash_hmac('sha256',"sokna-control-admission-v3\0".json_encode($a,JSON_THROW_ON_ERROR),self::digest($this->cfg()['rate']??null));return json_encode($a,JSON_THROW_ON_ERROR);
 }
 private function admission(string $dir,string $id,?array $guard=null):void{
  $raw=self::read($dir.'/admission.json',4096);$a=self::json($raw);self::exact($a,['id','installation','guard','mac']);if(!is_array($a['guard'])||($guard!==null&&$a['guard']!==$guard)||!hash_equals($this->admissionBytes($id,$a['guard']),$raw))self::fail('control admission');
 }
 private function app():array{
  if(file_exists($this->root.'/migration-journal.json')||is_link($this->root.'/migration-journal.json'))self::fail('database recovery required');
  $a=self::json(self::read($this->root.'/release-state.json',65536));$cfg=$this->cfg();if(($a['phase']??null)!=='ready'||($a['candidate']??null)!==null||($cfg['schema']??null)!==($a['schema']??null))self::fail('application update pending');self::digest($a['schema']);self::id($a['current']);
  return ['state'=>$a,'cfg'=>$cfg,'installation'=>$this->installation($cfg),'hash'=>hash('sha256',json_encode([$a['current'],$a['schema'],$a['sequence'],$a['high_water'],$cfg['db']],JSON_THROW_ON_ERROR))];
 }
 /** Stable metadata-only fingerprint, same ABI as the accepted migration journal. */
 private function db(array $cfg):PDO{
  $b=$cfg['db'];foreach(['db_host'=>'/^[a-zA-Z0-9][a-zA-Z0-9.-]{0,252}$/D','db_port'=>'/^[0-9]{1,5}$/D','db_name'=>'/^[a-zA-Z0-9_-]{1,64}$/D','db_user'=>'/^[a-zA-Z0-9_.-]{1,128}$/D'] as $k=>$re)if(!is_string($b[$k]??null)||!preg_match($re,$b[$k]))self::fail('control database');if((int)$b['db_port']<1||(int)$b['db_port']>65535||!is_string($b['db_password']??null)||strlen($b['db_password'])>512)self::fail('control database');
  return new PDO('mysql:host='.$b['db_host'].';port='.$b['db_port'].';dbname='.$b['db_name'].';charset=utf8mb4',$b['db_user'],$b['db_password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5]);
 }
 private function fingerprint(PDO $p):string{
  $r=$p->query('SELECT TABLE_NAME,TABLE_TYPE,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_ASSOC);if(count($r)>256)self::fail('control schema inventory');$d=[];foreach($r as $t){$n=$t['TABLE_NAME'];if(!preg_match('/^[a-z_][a-z0-9_]*$/D',$n)||$t['TABLE_TYPE']!=='BASE TABLE'||$t['ENGINE']!=='InnoDB')self::fail('control schema inventory');$q=$p->query('SHOW CREATE TABLE '.$n)->fetch(PDO::FETCH_NUM);$d[$n]=preg_replace('/ AUTO_INCREMENT=[0-9]+(?= |$)/','',$q[1]);}foreach(['TRIGGERS'=>'TRIGGER_SCHEMA','ROUTINES'=>'ROUTINE_SCHEMA','EVENTS'=>'EVENT_SCHEMA'] as $t=>$c)if((int)$p->query("SELECT COUNT(*) FROM information_schema.$t WHERE $c=DATABASE()")->fetchColumn()!==0)self::fail('control schema objects');return hash('sha256',json_encode($d,JSON_THROW_ON_ERROR));
 }
 private function guard(array $app):array{return ['app'=>$app['hash'],'db'=>$this->fingerprint($this->db($app['cfg']))];}
 private function pin(array $r,string $schema):array{
  $n=$r['name']??'';$h=self::digest($r['sha256']??null);if(!preg_match('/^sokna-recovery-[a-f0-9]{32}\.skb$/D',$n))self::fail('control recovery point');$path=$this->root.'/backups/'.$n;$receipt=self::json(self::read($path.'.json',16384));if(($receipt['name']??null)!==$n||($receipt['kind']??null)!=='recovery'||($receipt['verified']??null)!==true||($receipt['schema']??null)!==$schema||($receipt['sha256']??null)!==$h||!is_file($path)||is_link($path)||realpath($path)!==$path||(fileperms($path)&0077)!==0||filesize($path)!==($receipt['bytes']??null)||hash_file('sha256',$path)!==$h)self::fail('control recovery point');return ['name'=>$n,'sha256'=>$h];
 }
 private function candidate(array $s,array $app):array{
  $dir=$this->base.'/'.$s['candidate'];$v=$this->verify($s['candidate']);$m=$this->manifest(self::read($dir.'/manifest.json',65536),self::read($dir.'/manifest.sig',64));$g=$this->guard($app);$this->matchesOrigin($m,$s,$app,$g);$this->admission($dir,$s['candidate'],$g);if($m['sequence']!==$s['high_water'])self::fail('control predecessor');return $v;
 }
 private function stage(array $s,array $app,string $zip):array{
  if($s['phase']!=='ready')self::fail('control update pending');$this->activeDir();self::dir($this->base);if(!is_file($zip)||is_link($zip)||filesize($zip)>self::LIMIT+131072)self::fail('control archive');$z=new ZipArchive();if($z->open($zip,ZipArchive::RDONLY)!==true)self::fail('control archive');$work=null;
  try{$raw=$z->getFromName('manifest.json',65537);$sig=$z->getFromName('manifest.sig',65);if(!is_string($raw)||strlen($raw)>65536||!is_string($sig))self::fail('control archive');$m=$this->manifest($raw,$sig);
   $guard=$this->guard($app);$this->matchesOrigin($m,$s,$app,$guard);if($m['sequence']<=$s['high_water'])self::fail('control predecessor');
   $id=hash('sha256',$raw);$dest=$this->base.'/'.$id;$expected=['manifest.json'=>strlen($raw),'manifest.sig'=>64];foreach($m['files'] as $n=>$r)$expected[$n]=$r['bytes'];if($z->numFiles!==count($expected))self::fail('control archive entries');$seen=[];
   for($j=0;$j<$z->numFiles;$j++){$v=$z->statIndex($j);$n=$v['name'];if(isset($seen[$n])||!isset($expected[$n])||$v['size']!==$expected[$n]||$v['comp_method']!==ZipArchive::CM_STORE||$v['comp_size']!==$v['size'])self::fail('control archive entries');$seen[$n]=true;if(!$z->getExternalAttributesIndex($j,$os,$attr)||($os===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)!==0100000))self::fail('control archive type');}
   // Validate every incoming byte even on retry after rename but before state publication.
   $payload=[];foreach($m['files'] as $n=>$r){$v=$z->getFromName($n,$r['bytes']+1);if(!is_string($v)||strlen($v)!==$r['bytes']||hash('sha256',$v)!==$r['sha256'])self::fail('control integrity');token_get_all($v,TOKEN_PARSE);$payload[$n]=$v;}
   if(file_exists($dest)||is_link($dest)){$this->verify($id);$this->admission($dest,$id,$guard);}else{if(disk_free_space($this->base)<self::LIMIT+1048576)self::fail('control space');$work=$this->base.'/.stage-'.bin2hex(random_bytes(16));if(!mkdir($work,0700))self::fail('control stage');foreach($payload as $n=>$v)self::write($work.'/'.$n,$v);self::write($work.'/manifest.json',$raw);self::write($work.'/manifest.sig',$sig);self::write($work.'/admission.json',$this->admissionBytes($id,$guard));if(!rename($work,$dest))self::fail('control stage');$work=null;$d=@fopen($this->base,'r');if($d){@fsync($d);fclose($d);}}
   $s['candidate']=$id;$s['high_water']=$m['sequence'];$s['phase']='staged';$s['guard']=$guard;$s['previous']=null;$this->save($s);return $s;
  }finally{$z->close();if($work!==null&&is_dir($work)){foreach([...self::FILES,'manifest.json','manifest.sig','admission.json'] as $n)if(is_file($work.'/'.$n)&&!is_link($work.'/'.$n))unlink($work.'/'.$n);rmdir($work);}}
 }
 private function loadApp(string $dir,array $app):array{
  require_once $dir.'/Slots.php';$slots=new Slots($this->root);$core=$slots->activeCore();require_once $core.'/TransactionCore.php';require_once $core.'/Installer.php';require_once $core.'/BackupWorker.php';[$p,$pay,$seats]=\SoknaEvents\Install\Installer::installedConnection($app['cfg'],$core.'/schema.sql');return [$p,$core,$pay,$seats];
 }
 /** Auth remains on the immutable side of the control upgrade boundary. */
 public function authorize(#[\SensitiveParameter] string $token,string $origin,string $prefix):void{
  $cfg=$this->cfg();if(($cfg['origin']??null)!==$origin||($cfg['prefix']??null)!==$prefix)self::fail('control unavailable');$gate=self::json(self::read($this->root.'/update-recovery.json',1024));if(preg_match('/^[a-f0-9]{64}$/D',$token)&&is_string($gate['sha256']??null)&&hash_equals($gate['sha256'],hash('sha256',$token)))return;
  $h=self::lock($this->root,'update-attempts',true);try{$raw=stream_get_contents($h,1024);$a=json_decode($raw?:'{}',true);$now=time();$start=$a['start']??0;$n=$a['n']??0;if(!is_int($start)||!is_int($n)||$start>$now||$now-$start>=300){$start=$now;$n=0;}if($n>=5)self::fail('rate limited');rewind($h);ftruncate($h,0);fwrite($h,json_encode(['start'=>$start,'n'=>$n+1],JSON_THROW_ON_ERROR));fflush($h);}finally{fclose($h);}self::fail('unauthorized');
 }
 public function status():array{
  $s=$this->state();$ok=false;try{$ok=$this->verify($s['active'])['sequence']===$s['sequence'];}catch(Throwable){}
  $app=$this->appStatus();$cfg=$this->cfg();
  return ['control_protocol'=>3,'control_installation'=>$this->installation($cfg),'control_source_schema'=>$cfg['schema'],'control_source_release'=>$app['current'],'control_phase'=>$s['phase'],'control_active'=>$s['active'],'control_previous'=>$s['previous'],'control_candidate'=>$s['candidate'],'control_sequence'=>$s['sequence'],'control_high_water'=>$s['high_water'],'control_files_verified'=>$ok,'control_recovery_recorded'=>$s['recovery']!==null];
 }
 private function appStatus():array{
  $a=self::json(self::read($this->root.'/release-state.json',65536));$j=null;if(file_exists($this->root.'/migration-journal.json')||is_link($this->root.'/migration-journal.json'))$j=self::json(self::read($this->root.'/migration-journal.json',65536));
  return ['migration_phase'=>$j['phase']??null,'migration_next'=>$j['next']??null,'phase'=>$j?'migration_pending':$a['phase'],'current'=>$a['current'],'previous'=>$a['previous'],'candidate'=>$a['candidate'],'current_files_verified'=>false,'recovery_recorded'=>$a['recovery']!==null||$j!==null];
 }
 /** Combined routine admission uses the same durable receipt and existing
  * anchor/runtime locks. During a control step only the routine manager can
  * advance; the installed application still sees activeDir() fail closed. */
 private bool $insideRoutine=false;
 private function pendingCombined():?array{
  $p=$this->root.'/routine-cumulative.json';if(!file_exists($p)&&!is_link($p))return null;$r=self::json(self::read($p,65536));return ($r['format']??null)===2&&($r['outcome']??null)===null?$r:null;
 }
 public function routineDir():string{
  $s=$this->state();if($s['phase']==='ready')return $this->activeDir();$r=$this->pendingCombined();if($r===null||($r['control_origin']['active']??null)!==$s['active']||($r['control_origin']['sequence']??null)!==$s['sequence']||($r['control']['manifest_sha256']??null)!==$s['candidate']||($r['control']['sequence']??null)!==$s['high_water'])self::fail('control maintenance pending');$v=$this->verify($s['active']);if($v['sequence']!==$s['sequence'])self::fail('control sequence');return $v['dir'];
 }
 public function advanceCombined(array $chain,string $phase,$lock):void{
  if(!$this->insideRoutine||!is_resource($lock)||!in_array($phase,['control-stage','control-prepare','control-probe'],true))self::fail('control operation');$path=$this->root.'/runtime.lock';clearstatcache(true,$path);$a=fstat($lock);$b=@lstat($path);if(!$a||!$b||is_link($path)||realpath($path)!==$path||$a['dev']!==$b['dev']||$a['ino']!==$b['ino']||($a['mode']&0170077)!==0100000||!flock($lock,LOCK_EX|LOCK_NB))self::fail('maintenance_busy');
  $r=CumulativeRun::read($this->root);if($r!==$chain||$r['outcome']!==null||!isset($r['control'])||CumulativeRun::controlPhase($this->root,$r)!==$phase)self::fail('routine changed');CumulativeRun::checkPin($r);$s=$this->state();$app=$this->app();$g=$this->guard($app);$first=$r['control_first']??false;$checkpoint=$first?CumulativeRun::controlCheckpoint($r['origin'],$r['target'],$r['route'],true):$r['target']+['high_water'=>$r['target']['sequence'],'fingerprint'=>$r['route'][count($r['route'])-1]['after']];if($app['state']['current']!==$checkpoint['release']||$app['state']['schema']!==$checkpoint['schema']||$app['state']['sequence']!==$checkpoint['sequence']||$app['state']['high_water']!==$checkpoint['high_water']||$g['db']!==$checkpoint['fingerprint'])self::fail('control checkpoint');
  if($first&&$phase==='control-probe'){if(!is_callable([Dispatch::class,'verifyControlFirst']))self::fail('control probe');Dispatch::verifyControlFirst($this->root,$r);}
  if($phase==='control-stage')CumulativeRun::withMember($r['archive'],$r['control'],fn($path)=>$this->executeControl($phase,$s,$app,$path));else $this->executeControl($phase,$s,$app,null);
 }
 private function executeControl(string $action,array $s,array $app,?string $archive):void{
    if($action==='control-stage'){if($archive===null)self::fail('archive required');$this->stage($s,$app,$archive);}
    elseif($action==='control-prepare'){
     if($s['phase']!=='staged'||$this->guard($app)!==$s['guard'])self::fail('control checkpoint');$this->candidate($s,$app);$dir=$this->verify($s['active'])['dir'];[$p]=$this->loadApp($dir,$app);$r=\SoknaEvents\Recovery\BackupWorker::recoveryPoint($p,$this->root,$app['cfg']);$s['recovery']=$this->pin($r['receipt'],$app['state']['schema']);$s['phase']='prepared';$this->save($s);
    }elseif($action==='control-probe'){
     if($s['phase']!=='prepared'||$this->guard($app)!==$s['guard'])self::fail('control checkpoint');$this->pin($s['recovery'],$app['state']['schema']);$v=$this->candidate($s,$app);
     // No active-slot classes were loaded in this request. A signed but faulty candidate
     // cannot be published merely by having a syntactically valid manifest.
     require_once $v['dir'].'/Dispatch.php';foreach(['Dispatch.php'=>Dispatch::class,'FixedGate.php'=>FixedGate::class,'Slots.php'=>Slots::class,'MigrationJournal.php'=>MigrationJournal::class] as $file=>$class){if(!class_exists($class,false)||(new \ReflectionClass($class))->getFileName()!==$v['dir'].'/'.$file)self::fail('control probe');}
     if(!is_callable([Dispatch::class,'run']))self::fail('control probe');$health=(new FixedGate($this->root))->status();if(($health['current_files_verified']??null)!==true||($health['current']??null)!==$app['state']['current']||($health['migration_phase']??null)!==null)self::fail('control probe');
     [$p,$core,$pay,$seats]=$this->loadApp($v['dir'],$app);if(MigrationJournal::fingerprint($p)!==$s['guard']['db'])self::fail('control fingerprint ABI');$g=new \SoknaEvents\SharedHost\TransactionCore($p,$pay,$seats);$p->exec('SET TRANSACTION READ ONLY');$p->beginTransaction();try{if(!isset($g->publishedBrand()['display_name'])||!is_array($g->publishedEvents())||(int)$p->query('SELECT COUNT(*) FROM users')->fetchColumn()<1)self::fail('control probe');$p->rollBack();}finally{if($p->inTransaction())$p->rollBack();}
     if($this->guard($this->app())!==$s['guard'])self::fail('control checkpoint');$s['previous']=$s['active'];$s['active']=$s['candidate'];$s['sequence']=$v['sequence'];$s['candidate']=null;$s['phase']='ready';$this->save($s);$this->prune($s);
    }else self::fail('invalid action');
 }
 /** One authenticated invocation per fresh PHP request. Normal app dispatch is serialized
  * with control selection; the existing Dispatch acquires its own runtime lock. */
 public function run(string $action,?string $archive=null):array{
  $serial=self::lock($this->root,'control-anchor.lock',true);
  try{
   if(!str_starts_with($action,'control-')){
    if($action==='status'&&$this->state()['phase']!=='ready')return $this->appStatus()+$this->status();
    $routine=str_starts_with($action,'routine-');$dir=$routine?$this->routineDir():$this->activeDir();
    // A probe request loads only the signed admitted candidate (never mixes
    // two sets of PHP classes). Its routine path still authenticates manager,
    // CSRF, exact receipt and real phase before it can call advanceCombined.
    if($action==='routine-next'&&($_POST['phase']??null)==='control-probe'){$r=$this->pendingCombined();$s=$this->state();if($r===null||($r['id']??null)!==($_POST['job']??null)||$s['phase']!=='prepared'||($r['control']['manifest_sha256']??null)!==$s['candidate']||($r['control_origin']['active']??null)!==$s['active'])self::fail('routine changed');$dir=$this->candidate($s,$this->app())['dir'];}
    require_once $dir.'/Dispatch.php';$this->insideRoutine=$action==='routine-next';try{return Dispatch::run($this->root,$action,$archive,$this)+$this->status();}finally{$this->insideRoutine=false;}
   }
   $lock=self::runtimeLock($this->root,true);
   try{
    if($action==='control-status')return $this->appStatus()+$this->status()+['control_operation'=>true];
    $s=$this->state();$app=$this->app();if(is_file($this->root.'/routine-cumulative.json')||is_link($this->root.'/routine-cumulative.json')){$r=self::json(self::read($this->root.'/routine-cumulative.json',65536));if(!is_array($r)||!in_array($r['format']??null,[1,2],true)||!in_array($r['outcome']??null,['complete','cancelled'],true))self::fail('pending update');}
    if(in_array($action,['control-stage','control-prepare','control-probe'],true))$this->executeControl($action,$s,$app,$archive);
    elseif($action==='control-abort'||$action==='control-rollback'){
     if($this->guard($app)!==$s['guard'])self::fail('database recovery required');
     if($action==='control-abort'){if($s['phase']==='ready')self::fail('control checkpoint');$this->verify($s['active']);$s['candidate']=null;$s['phase']='ready';}
     else{if($s['phase']!=='ready'||$s['previous']===null)self::fail('control rollback unavailable');$v=$this->verify($s['previous']);$s['active']=$s['previous'];$s['sequence']=$v['sequence'];$s['previous']=null;}
     $this->save($s);$this->prune($s); // never reduce high-water; never restore a database automatically.
    }else self::fail('invalid action');
    return $this->appStatus()+$this->status()+['control_operation'=>true];
   }finally{fclose($lock);}
  }finally{fclose($serial);}
 }
}
