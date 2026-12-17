<?php
declare(strict_types=1);
namespace SoknaEvents\Install;
use PDO;use RuntimeException;use Throwable;
final class Installer {
 public const RELEASE='shared-host-first-use-qa1'; // historical data compatibility contract
 public const PRODUCT_VERSION='0.5.9';
 public const BUILD_ID='unbound'; // factory substitutes the exact source commit

 private const MYSQL_PAYMENT="ALTER TABLE payment_entries DROP CHECK \x60payment_entries_chk_3\x60, ADD CONSTRAINT sokna_payment_method CHECK(method IN('cash','card_to_card','pos','online'))";
 private const MARIA_PAYMENT="ALTER TABLE payment_entries MODIFY COLUMN method VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(method IN('cash','card_to_card','pos','online'))";
 private const MYSQL_MARKER='-- SOKNA_ENGINE_MYSQL: ';
 private const MARIA_MARKER='-- SOKNA_ENGINE_MARIADB: ';
 public function __construct(private string $root){
  if(realpath($root)!==$root||!is_dir($root)||is_link($root)||(fileperms($root)&0077)!==0||!is_writable($root))throw new RuntimeException('private_root');
 }
 public static function connect(array $b):PDO{return self::openDatabase($b,false);}
 private static function openDatabase(array $b,bool $candidate):PDO{
  $host=$b['db_host']??'';$port=$b['db_port']??'';$name=$b['db_name']??'';$user=$b['db_user']??'';$pass=$b['db_password']??null;
  if(!is_string($host)||!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]{0,252}$/D',$host)||!is_string($port)||!preg_match('/^[0-9]{1,5}$/D',$port)||(int)$port<1||(int)$port>65535||!is_string($name)||!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$name)||!is_string($user)||!preg_match('/^[a-zA-Z0-9_.-]{1,128}$/D',$user)||!is_string($pass)||strlen($pass)>512)throw new RuntimeException('database_fields');
  $p=new PDO('mysql:host='.$host.';port='.$port.';dbname='.$name.';charset=utf8mb4',$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5]);
  // Use exactly the qualified runtime's connection settings/version guard.
  new \SoknaEvents\SharedHost\TransactionCore($p,$candidate);
  return $p;
 }
 public static function requirements():array{
  $r=['php'=>PHP_VERSION_ID>=80200&&PHP_VERSION_ID<90000&&PHP_INT_SIZE===8,'argon2id'=>in_array('argon2id',password_algos(),true)];
  foreach(['pdo_mysql','sodium','session','fileinfo','gd','mbstring','openssl','zip'] as $x)$r[$x]=extension_loaded($x);
  $r['sodium']=extension_loaded('sodium');
  foreach(['crypto_aead_xchacha20poly1305_ietf_encrypt','crypto_aead_xchacha20poly1305_ietf_decrypt','crypto_sign_verify_detached','crypto_secretbox_open','crypto_pwhash','crypto_secretstream_xchacha20poly1305_init_push','crypto_secretstream_xchacha20poly1305_init_pull','crypto_secretstream_xchacha20poly1305_push','crypto_secretstream_xchacha20poly1305_pull','memzero'] as $f)$r['sodium: '.$f]=extension_loaded('sodium')&&function_exists('sodium_'.$f);
  return $r;
 }
 private function file(string $name):string{return $this->root.'/'.$name;}
 public function installed():bool{return is_file($this->file('config.json'));}
 public function readPrivate(string $name):array{
  $f=$this->file($name);if(!is_file($f)||is_link($f)||realpath($f)!==$f||(fileperms($f)&0077)!==0)throw new RuntimeException('private_file');
  $d=json_decode(file_get_contents($f),true,32,JSON_THROW_ON_ERROR);if(!is_array($d))throw new RuntimeException('private_file');return $d;
 }
 private function atomicFile(string $name,array $data):void{
  $path=$this->file($name);$tmp=$path.'.'.bin2hex(random_bytes(12));$old=umask(0077);
  try{$h=fopen($tmp,'xb');if(!$h)throw new RuntimeException('private_write');
   try{$raw=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);if(fwrite($h,$raw)!==strlen($raw)||!fflush($h)||!fsync($h))throw new RuntimeException('private_write');}finally{fclose($h);}
   if(!rename($tmp,$path))throw new RuntimeException('private_write');
  }finally{umask($old);if(is_file($tmp))unlink($tmp);}
 }
 private function lock(){
  $path=$this->file('install.lock');if(is_link($path))throw new RuntimeException('private_file');$old=umask(0077);try{$f=fopen($path,'c+b');}finally{umask($old);}
  if(!$f||!flock($f,LOCK_EX|LOCK_NB))throw new RuntimeException('busy');return $f;
 }
 private static function uuid():string{$b=random_bytes(16);$b[6]=chr((ord($b[6])&15)|64);$b[8]=chr((ord($b[8])&63)|128);return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($b),4));}
 private static function q(PDO $p,string $s,array $b=[]):void{$p->prepare($s)->execute($b);}
 private static function inventory(PDO $p):array{
  $names=$p->query('SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_ASSOC);
  $out=[];foreach($names as $n){$t=$n['TABLE_NAME'];if($n['TABLE_TYPE']!=='BASE TABLE'||!preg_match('/^[a-z_]+$/D',$t))throw new RuntimeException('database_not_empty');$r=$p->query('SHOW CREATE TABLE '.$t)->fetch(PDO::FETCH_NUM);$out[$t]=hash('sha256',$r[1]);}ksort($out);return $out;
 }
 private static function databaseEngine(PDO $p):string{return stripos((string)$p->query('SELECT VERSION()')->fetchColumn(),'MariaDB')!==false?'mariadb':'mysql';}
 /** One portable package contract, with reviewed engine-specific DDL in exact tagged lines.
  * The archive supplies no executable SQL; only the locally verified package supplies this contract. */
 public static function canonicalPaymentSchema(string $base,string $extension):string{
  if(self::candidateEngine($base)!==null||substr_count($base,"CHECK(method IN('cash','card_to_card','pos'))")!==1)throw new RuntimeException('schema_invalid');
  $parts=self::statements($extension);
  if(count($parts)!==2||!str_starts_with($parts[0],'CREATE TABLE payment_intents (')||!str_starts_with($parts[1],'CREATE TABLE payment_observations ('))throw new RuntimeException('schema_invalid');
  return rtrim($base)."\n\n".self::MYSQL_MARKER.self::MYSQL_PAYMENT.";\n".self::MARIA_MARKER.self::MARIA_PAYMENT.";\n".rtrim($extension)."\n";
 }
 private static function statements(string $schema,?string $engine=null):array{
  if(str_contains($schema,'-- SOKNA_ENGINE_')){
   if(self::candidateEngine($schema)!=='dual'||!in_array($engine,['mysql','mariadb'],true))throw new RuntimeException('schema_engine');
   $line=$engine==='mysql'?self::MYSQL_MARKER.self::MYSQL_PAYMENT.';':self::MARIA_MARKER.self::MARIA_PAYMENT.';';
   $sqlLine=$engine==='mysql'?self::MYSQL_PAYMENT.';':self::MARIA_PAYMENT.';';
   $schema=str_replace($line,$sqlLine,$schema);
  }
  $sql=preg_replace('/^--.*$/m','',$schema);$parts=array_values(array_filter(array_map('trim',explode(';',$sql))));
  foreach($parts as $s)if(!preg_match('/^(CREATE TABLE|ALTER TABLE) [a-z_]+ /D',$s))throw new RuntimeException('schema_invalid');return $parts;
 }
 /** Select only the local, package-verified DDL contract. No request or archive supplies SQL. */
 private static function candidateEngine(string $schema):?string{
  $i=preg_match('/^CREATE TABLE payment_intents \(/m',$schema)===1;
  $o=preg_match('/^CREATE TABLE payment_observations \(/m',$schema)===1;
  if($i!==$o)throw new RuntimeException('schema_invalid');
  if(str_contains($schema,'-- SOKNA_ENGINE_')){
   if(!$i||substr_count($schema,'-- SOKNA_ENGINE_')!==2||substr_count($schema,self::MYSQL_MARKER.self::MYSQL_PAYMENT.";\n")!==1||substr_count($schema,self::MARIA_MARKER.self::MARIA_PAYMENT.";\n")!==1||preg_match('/^ALTER TABLE payment_entries (MODIFY COLUMN|DROP CHECK) /m',$schema))throw new RuntimeException('schema_invalid');
   return 'dual';
  }
  if(!$i)return null;
  if(preg_match_all('/^ALTER TABLE payment_entries (MODIFY COLUMN|DROP CHECK) /m',$schema,$m)!==1)throw new RuntimeException('schema_invalid');
  return $m[1][0]==='MODIFY COLUMN'?'mariadb':'mysql';
 }
 private static function installConnection(array $b,string $schema):PDO{
  $engine=self::candidateEngine($schema);$p=self::openDatabase($b,$engine!==null);
  if($engine!==null&&$engine!=='dual'&&self::databaseEngine($p)!==$engine)throw new RuntimeException('schema_engine');
  return $p;
 }
 /** Exact common target schema must represent the signed engine-specific steps
  * appended to the active source contract, never a different table definition. */
 public static function assertPaymentMigration(string $source,string $target,PDO $p,array $steps):void{
  $engine=self::databaseEngine($p);
  if(self::candidateEngine($source)!==null||self::candidateEngine($target)!=='dual'||count($steps)!==3||self::statements($target,$engine)!==[...self::statements($source,$engine),...array_column($steps,'sql')])throw new RuntimeException('payment schema contract');
 }
 /** Exact additive 27-to-28 contract, no changes to any accepted table. */
 public static function assertDeliveryMigration(string $source,string $target,PDO $p,array $steps):void{
  $engine=self::databaseEngine($p);
  preg_match_all('/^CREATE TABLE ([a-z_]+) \(/m',$source,$a);
  preg_match_all('/^CREATE TABLE ([a-z_]+) \(/m',$target,$b);
  if(self::candidateEngine($source)!=='dual'||self::candidateEngine($target)!=='dual'||count($a[1])!==27||count($b[1])!==28||in_array('ticket_sms_attempts',$a[1],true)||$b[1]!==[...$a[1],'ticket_sms_attempts']||count($steps)!==1||!str_starts_with($steps[0]['sql']??'','CREATE TABLE ticket_sms_attempts (')||self::statements($target,$engine)!==[...self::statements($source,$engine),$steps[0]['sql']])throw new RuntimeException('delivery schema contract');
 }
 /** Reviewed additive hall-planning schema; source remains the accepted delivery catalog. */
 public static function assertVenueMigration(string $source,string $target,PDO $p,array $steps):void{
  $engine=self::databaseEngine($p);preg_match_all('/^CREATE TABLE ([a-z_]+) \(/m',$source,$a);preg_match_all('/^CREATE TABLE ([a-z_]+) \(/m',$target,$b);
  if(self::candidateEngine($source)!=='dual'||self::candidateEngine($target)!=='dual'||count($a[1])!==28||!in_array('ticket_sms_attempts',$a[1],true)||$b[1]!==[...$a[1],'venue_layouts','event_seating']||count($steps)!==2||self::statements($target,$engine)!==[...self::statements($source,$engine),...array_column($steps,'sql')])throw new RuntimeException('venue schema contract');
 }
 /** Reviewed additive 28-to-31 contract, no changes to any accepted table. */
 public static function assertAllocationMigration(string $source,string $target,PDO $p,array $steps):void{
  $engine=self::databaseEngine($p);preg_match_all('/^CREATE TABLE ([a-z_]+) \(/m',$source,$a);preg_match_all('/^CREATE TABLE ([a-z_]+) \(/m',$target,$b);
  if(self::candidateEngine($source)!=='dual'||self::candidateEngine($target)!=='dual'||count($a[1])!==28||!in_array('ticket_sms_attempts',$a[1],true)||$b[1]!==[...$a[1],'venue_layouts','event_seating','seat_allocations']||count($steps)!==3||self::statements($target,$engine)!==[...self::statements($source,$engine),...array_column($steps,'sql')])throw new RuntimeException('allocation schema contract');
 }
 public static function schemaHasPayment(string $schema):bool{return self::candidateEngine($schema)!==null;}
 /** A routine generic additive plan must describe the exact target schema, not merely a signed hash. */
 public static function assertAdditiveMigration(string $source,string $target,PDO $p,array $steps):void{
  $engine=self::databaseEngine($p);
  if(self::candidateEngine($source)!==self::candidateEngine($target)||self::statements($target,$engine)!==[...self::statements($source,$engine),...array_column($steps,'sql')])throw new RuntimeException('additive schema contract');
 }
 /** Exact evolution target omits retired extension table declarations rather
  * than replaying their creation and deletion during fresh restore. */
 public static function assertEvolutionMigration(string $source,string $target,PDO $p,array $steps):void{
  $engine=self::databaseEngine($p);if(self::candidateEngine($source)!==self::candidateEngine($target))throw new RuntimeException('evolution schema contract');$expected=self::statements($source,$engine);
  foreach($steps as $step){$sql=$step['sql'];if(preg_match('/^DROP TABLE (ext_[a-z_]{1,58})$/D',$sql,$m)){$t=$m[1];$created=0;$keep=[];foreach($expected as $v){if(str_starts_with($v,'CREATE TABLE '.$t.' (')){$created++;continue;}if(str_starts_with($v,'ALTER TABLE '.$t.' '))continue;if(preg_match('/\bREFERENCES '.$t.'\s*\(/i',$v))throw new RuntimeException('evolution schema contract');$keep[]=$v;}if($created!==1)throw new RuntimeException('evolution schema contract');$expected=$keep;}else $expected[]=$sql;}
  if(self::statements($target,$engine)!==$expected)throw new RuntimeException('evolution schema contract');
 }
 /** A verified release may connect during a journaled migration, before all target tables exist. */
 public static function connectSchema(array $b,string $schema,string $expected):PDO{
  if(!preg_match('/^[a-f0-9]{64}$/D',$expected)||!hash_equals($expected,hash('sha256',$schema)))throw new RuntimeException('schema mismatch');
  return self::installConnection($b,$schema);
 }
 /** Ordinary installed runtime must have every exact table in the trusted local contract. */
 public static function installedConnection(array $cfg,string $path):array{
  if(!is_file($path)||is_link($path)||realpath($path)!==$path||filesize($path)>1048576)throw new RuntimeException('schema mismatch');
  $schema=file_get_contents($path);$p=self::connectSchema($cfg['db'],$schema,$cfg['schema']);
  preg_match_all('/^CREATE TABLE ([a-z_]+) \(/m',$schema,$m);$expected=$m[1];sort($expected);
  $actual=[];foreach($p->query('SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_ASSOC) as $row){if($row['TABLE_TYPE']!=='BASE TABLE')throw new RuntimeException('schema mismatch');$actual[]=$row['TABLE_NAME'];}sort($actual);
  if($actual!==$expected)throw new RuntimeException('schema mismatch');
  // The trusted schema names the exact table set; capabilities depend on their
  // required relations, not on the total number of unrelated tables.
  $crm=count(array_intersect(['contact_profiles','contact_reservations'],$expected));
  $venue=count(array_intersect(['venue_layouts','event_seating'],$expected));
  $allocated=count(array_intersect(['venue_layouts','event_seating','seat_allocations','ticket_sms_attempts','payment_intents','payment_observations'],$expected))===6;
  if(($crm!==0&&($crm!==2||!$allocated))||$venue===1||($venue===2&&!in_array('ticket_sms_attempts',$expected,true))||(in_array('seat_allocations',$expected,true)&&!$allocated))throw new RuntimeException('schema mismatch');
  return [$p,self::schemaHasPayment($schema),$allocated];
 }
 public static function ensureAuditPrincipal(PDO $p):void{
  if(!$p->inTransaction())throw new RuntimeException('principal transaction');
  $id=\SoknaEvents\SharedHost\TransactionCore::PUBLIC_AUDIT_ACTOR;$name=\SoknaEvents\SharedHost\TransactionCore::PUBLIC_AUDIT_NAME;
  $q=$p->prepare('SELECT id,org_id,username,enabled,auth_epoch FROM users WHERE id=? OR username=? FOR UPDATE');$q->execute([$id,$name]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
  if(!$rows){self::q($p,"INSERT INTO users VALUES(?,'installation',?,?,0,1,UTC_TIMESTAMP(6))",[$id,$name,password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID)]);return;}
  $u=$rows[0];if(count($rows)!==1||$u['id']!==$id||$u['org_id']!=='installation'||$u['username']!==$name||(int)$u['enabled']!==0||(string)$u['auth_epoch']!=='1')throw new RuntimeException('public audit principal mismatch');
  foreach(['user_roles','event_access'] as $table){$q=$p->prepare('SELECT COUNT(*) FROM '.$table.' WHERE user_id=?');$q->execute([$id]);if((int)$q->fetchColumn()!==0)throw new RuntimeException('public audit principal mismatch');}
 }
 // Open setup is a property of the verified private deployment, not a request option.
 public function usesOpenSetup():bool{
  $p=$this->file('.universal-deploy.json');if(!file_exists($p)&&!is_link($p))return false;
  $j=$this->readPrivate('.universal-deploy.json');return ($j['open_setup']??false)===true;
 }
 public function setupBoundary(string $mode,string $origin,string $prefix):bool{
  if(!$this->usesOpenSetup()||!in_array($mode,['install','restore'],true))return false;
  $j=$this->readPrivate('.universal-deploy.json');$p=$this->file('.setup-ddl-start');
  return ($j['phase']??null)==='ready'&&($j['origin']??null)===$origin&&($j['prefix']??null)===$prefix&&is_file($p)&&!is_link($p)&&realpath($p)===$p&&(fileperms($p)&0777)===0600&&file_get_contents($p)===$mode."\n";
 }
 private function authorizeSetup(?string $token,string $mode,string $origin,string $prefix):void{
  if($this->usesOpenSetup()){
   if($token!==null||!$this->setupBoundary($mode,$origin,$prefix))throw new RuntimeException('invalid_request');
   return;
  }
  $gate=$this->readPrivate('install-token.json');if($token===null||!is_string($gate['sha256']??null)||strlen($token)!==64||!hash_equals($gate['sha256'],hash('sha256',$token)))throw new RuntimeException('invalid_token');
 }
 public static function validInitialPassword(string $pass):bool{return preg_match('/\A.{8,}\z/us',$pass)===1&&strlen($pass)<=256&&!str_contains($pass,"\0");}
 public function run(array $b,?string $token,string $origin,string $prefix,string $schema):array{
  $lock=$this->lock();
  try{
   if($this->installed())throw new RuntimeException('already_installed');
   $this->authorizeSetup($token,'install',$origin,$prefix);
   if(in_array(false,self::requirements(),true))throw new RuntimeException('requirements');
   $name=trim($b['admin_user']??'');$pass=$b['admin_password']??'';$brand=trim($b['brand']??'');
   if(!preg_match('/^[a-z][a-z0-9._-]{2,63}$/D',$name)||!self::validInitialPassword($pass)||!preg_match('/\A[^\p{Cc}]{1,120}\z/u',$brand))throw new RuntimeException('admin_fields');
   $p=self::installConnection($b,$schema);$sql=self::statements($schema,self::databaseEngine($p));$digest=hash('sha256',$schema);
   $target=hash('sha256',json_encode([$b['db_host'],$b['db_port'],$b['db_name'],$b['db_user'],$origin,$prefix,...(self::schemaHasPayment($schema)?[self::databaseEngine($p)]:[])],JSON_THROW_ON_ERROR));
   // Database advisory lock also prevents two different package copies installing into the same DB.
   $dbLock='sokna-install-'.substr(hash('sha256',(string)$p->query('SELECT DATABASE()')->fetchColumn()),0,40);
   $s=$p->prepare('SELECT GET_LOCK(?,0)');$s->execute([$dbLock]);if((int)$s->fetchColumn()!==1)throw new RuntimeException('busy');
   try{
    $statePath=$this->file('install-state.json');
    if(is_file($statePath)){
     $state=$this->readPrivate('install-state.json');
     if(!in_array($state['phase']??null,['ready','ddl_running','seed_running','seeded'],true))throw new RuntimeException('ambiguous_install');
     if($state['target']!==$target||$state['schema']!==$digest||$state['release']!==self::RELEASE)throw new RuntimeException('different_installation');
     if($state['phase']==='ddl_running'||$state['phase']==='seed_running')throw new RuntimeException('ambiguous_install');
     if(self::inventory($p)!==$state['inventory'])throw new RuntimeException('schema_changed');
    }else{
     if(self::inventory($p)!==[])throw new RuntimeException('database_not_empty');
     // Also reject stored routines, triggers, and events visible to this database user.
     foreach(['ROUTINES'=>'ROUTINE_SCHEMA','TRIGGERS'=>'TRIGGER_SCHEMA','EVENTS'=>'EVENT_SCHEMA'] as $t=>$col)if((int)$p->query("SELECT COUNT(*) FROM information_schema.$t WHERE $col=DATABASE()")->fetchColumn()!==0)throw new RuntimeException('database_not_empty');
     $state=['target'=>$target,'schema'=>$digest,'release'=>self::RELEASE,'next'=>0,'phase'=>'ready','inventory'=>[]];$this->atomicFile('install-state.json',$state);
    }
    // DDL is not transactional. Persist intent first, then exact schema inventory.
    // Unknown crash boundaries are never retried, overwritten, or silently adopted.
    for($i=$state['next'];$i<count($sql);$i++){
     $state['phase']='ddl_running';$this->atomicFile('install-state.json',$state);
     $p->exec($sql[$i]);
     $state['next']=$i+1;$state['inventory']=self::inventory($p);$state['phase']='ready';$this->atomicFile('install-state.json',$state);
    }
    foreach(['sessions','media','backups'] as $d){$f=$this->file($d);if(!is_dir($f)&&!mkdir($f,0700))throw new RuntimeException('private_write');if(is_link($f)||realpath($f)!==$f||(fileperms($f)&0077)!==0||!is_writable($f))throw new RuntimeException('private_file');}
    if($state['phase']==='ready'){
     $state['phase']='seed_running';$this->atomicFile('install-state.json',$state);
     $p->beginTransaction();try{
      $uid=self::uuid();$rid=self::uuid();$bid=self::uuid();
      self::q($p,"INSERT INTO organizations VALUES('installation',?,'Asia/Tehran')",[$brand]);
      $p->exec("INSERT INTO iam_mutex VALUES('installation')");
      self::q($p,"INSERT INTO roles VALUES(?,'installation-manager')",[$rid]);
      foreach(['events.manage','reservations.write','reservations.confirm','reservations.cancel','payments.manual','payments.refund','tickets.distribute','admission.confirm:event','reservations.complimentary','reservations.discount','reports.read','reports.finance','iam.manage','brand.manage'] as $perm)self::q($p,'INSERT INTO role_permissions VALUES(?,?)',[$rid,$perm]);
      foreach([['stage-admission',['admission.confirm:event']],['stage-report-reader',['reports.read']],['stage-registration',['payments.manual','reservations.confirm','reservations.write','tickets.distribute']]] as [$role,$perms]){$id=self::uuid();self::q($p,'INSERT INTO roles VALUES(?,?)',[$id,$role]);foreach($perms as $perm)self::q($p,'INSERT INTO role_permissions VALUES(?,?)',[$id,$perm]);}
      self::q($p,"INSERT INTO users VALUES(?,'installation',?,?,1,1,UTC_TIMESTAMP(6))",[$uid,$name,password_hash($pass,PASSWORD_ARGON2ID)]);
      self::q($p,'INSERT INTO user_roles VALUES(?,?)',[$uid,$rid]);
      if(self::schemaHasPayment($schema))self::ensureAuditPrincipal($p);
      self::q($p,"INSERT INTO brand_profiles(id,org_id,revision,display_name,product_name,profile_json,created_at) VALUES(?,'installation',1,?,'رویدادها','{}',UTC_TIMESTAMP(6))",[$bid,$brand]);
      self::q($p,"INSERT INTO active_brands VALUES('installation',?)",[$bid]);$p->commit();
     }catch(Throwable $e){if($p->inTransaction())$p->rollBack();throw $e;}
     $state['phase']='seeded';$this->atomicFile('install-state.json',$state);
    }
    if($state['phase']!=='seeded'||$state['next']!==count($sql))throw new RuntimeException('ambiguous_install');
    $s=$p->prepare('SELECT password_hash FROM users WHERE username=? AND enabled=1');$s->execute([$name]);$hash=$s->fetchColumn();if(!is_string($hash)||!password_verify($pass,$hash))throw new RuntimeException('admin_fields');
    $config=['release'=>self::RELEASE,'schema'=>$digest,'origin'=>$origin,'prefix'=>$prefix,'db'=>array_intersect_key($b,array_flip(['db_host','db_port','db_name','db_user','db_password'])),'keys'=>[['version'=>'initial','key'=>base64_encode(random_bytes(32))]],'dummy'=>password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID),'rate'=>bin2hex(random_bytes(32))];
    if(self::schemaHasPayment($schema)&&is_file(__DIR__.'/CustomerRuntime.php')){require_once __DIR__.'/CustomerRuntime.php';\SoknaEvents\OtpLab\CustomerRuntime::provision($this->root);}
    // Single publication point: all API routes stay disabled until config exists.
    $this->atomicFile('config.json',$config);
    // Token is never usable again, even if unlink fails after publication.
    @unlink($this->file('install-token.json'));
    return ['installed'=>true,'release'=>self::RELEASE,'tables'=>count($state['inventory'])];
   }finally{$s=$p->prepare('SELECT RELEASE_LOCK(?)');$s->execute([$dbLock]);}
  }finally{flock($lock,LOCK_UN);fclose($lock);}
 }

 /** Restore to a new installation only. No overwrite of active data. */
 public function restore(array $b,?string $token,string $origin,string $prefix,string $schema,string $archive,string $password):array{
  $lock=$this->lock();
  try{
   if($this->installed())throw new RuntimeException('already_installed');
   $this->authorizeSetup($token,'restore',$origin,$prefix);
   if(in_array(false,self::requirements(),true))throw new RuntimeException('requirements');
   if(is_file($this->file('install-state.json')))throw new RuntimeException('ambiguous_install');
   $work=\SoknaEvents\Recovery\Maintenance::workspace($this->root);
   try{
    // Verify the complete authenticated archive before connecting to or modifying the target.
    $plain=$work.'/payload.zip';\SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($archive,$plain,$password);
    $manifest=\SoknaEvents\Recovery\BusinessSnapshot::inspect($plain,$schema,self::RELEASE);
    $backupHash=hash_file('sha256',$archive);if(!is_string($backupHash))throw new RuntimeException('archive invalid');
    $p=self::installConnection($b,$schema);$dbLock='sokna-install-'.substr(hash('sha256',(string)$p->query('SELECT DATABASE()')->fetchColumn()),0,40);
    $s=$p->prepare('SELECT GET_LOCK(?,0)');$s->execute([$dbLock]);if((int)$s->fetchColumn()!==1)throw new RuntimeException('busy');
    try{
     if(self::inventory($p)!==[])throw new RuntimeException('database_not_empty');
     foreach(['ROUTINES'=>'ROUTINE_SCHEMA','TRIGGERS'=>'TRIGGER_SCHEMA','EVENTS'=>'EVENT_SCHEMA'] as $t=>$col)if((int)$p->query("SELECT COUNT(*) FROM information_schema.$t WHERE $col=DATABASE()")->fetchColumn()!==0)throw new RuntimeException('database_not_empty');
     foreach(['sessions','media','backups'] as $d){$f=$this->file($d);if(!is_dir($f)&&!mkdir($f,0700))throw new RuntimeException('private_write');\SoknaEvents\Recovery\Maintenance::privateDir($f);if(count(scandir($f))!==2)throw new RuntimeException('private_file');}
     $state=['release'=>self::RELEASE,'schema'=>hash('sha256',$schema),'phase'=>'restore_running','next'=>0,'inventory'=>[]];$this->atomicFile('install-state.json',$state);
     foreach(self::statements($schema,self::databaseEngine($p)) as $sql)$p->exec($sql);
     $keys=\SoknaEvents\Recovery\BusinessSnapshot::restoreEmpty($p,$this->root.'/media',$plain,$schema,self::RELEASE);
     $state['phase']='restored';$state['inventory']=self::inventory($p);
     $state['recovery_source']=['archive_sha256'=>$backupHash,'snapshot_started_at'=>$manifest['snapshot_started_at']??null,'snapshot_finished_at'=>is_string($manifest['created_at']??null)?$manifest['created_at']:null,'restored_at'=>gmdate('c')];
     $this->atomicFile('install-state.json',$state);
     $config=['release'=>self::RELEASE,'schema'=>hash('sha256',$schema),'origin'=>$origin,'prefix'=>$prefix,'db'=>array_intersect_key($b,array_flip(['db_host','db_port','db_name','db_user','db_password'])),'keys'=>$keys,'dummy'=>password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID),'rate'=>bin2hex(random_bytes(32))];
     if(self::schemaHasPayment($schema)&&is_file(__DIR__.'/CustomerRuntime.php')){require_once __DIR__.'/CustomerRuntime.php';\SoknaEvents\OtpLab\CustomerRuntime::provision($this->root);}
     $this->atomicFile('config.json',$config);@unlink($this->file('install-token.json'));return ['installed'=>true];
    }finally{$s=$p->prepare('SELECT RELEASE_LOCK(?)');$s->execute([$dbLock]);}
   }finally{\SoknaEvents\Recovery\Maintenance::clean($work);}
  }finally{flock($lock,LOCK_UN);fclose($lock);}
 }
}
