<?php
declare(strict_types=1);
namespace SoknaEvents\Install;
use PDO;use RuntimeException;use Throwable;
final class Installer {
 public const RELEASE='shared-host-first-use-qa1';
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
  $r=['php'=>PHP_VERSION_ID>=80300&&PHP_VERSION_ID<90000&&PHP_INT_SIZE===8,'argon2id'=>in_array('argon2id',password_algos(),true)];
  foreach(['pdo_mysql','sodium','session','fileinfo','gd','mbstring','openssl','zip'] as $x)$r[$x]=extension_loaded($x);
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
 private static function statements(string $schema):array{
  $sql=preg_replace('/^--.*$/m','',$schema);$parts=array_values(array_filter(array_map('trim',explode(';',$sql))));
  foreach($parts as $s)if(!preg_match('/^(CREATE TABLE|ALTER TABLE) [a-z_]+ /D',$s))throw new RuntimeException('schema_invalid');return $parts;
 }
 /** Select only the local, package-verified DDL contract. No request or archive supplies SQL. */
 private static function candidateEngine(string $schema):?string{
  $i=preg_match('/^CREATE TABLE payment_intents \(/m',$schema)===1;
  $o=preg_match('/^CREATE TABLE payment_observations \(/m',$schema)===1;
  if($i!==$o)throw new RuntimeException('schema_invalid');
  if(!$i)return null;
  if(preg_match_all('/^ALTER TABLE payment_entries (MODIFY COLUMN|DROP CHECK) /m',$schema,$m)!==1)throw new RuntimeException('schema_invalid');
  return $m[1][0]==='MODIFY COLUMN'?'mariadb':'mysql';
 }
 private static function installConnection(array $b,string $schema):PDO{
  $engine=self::candidateEngine($schema);$p=self::openDatabase($b,$engine!==null);
  if($engine!==null){
   $actual=stripos((string)$p->query('SELECT VERSION()')->fetchColumn(),'MariaDB')!==false?'mariadb':'mysql';
   if($actual!==$engine)throw new RuntimeException('schema_engine');
  }
  return $p;
 }
 public function run(array $b,string $token,string $origin,string $prefix,string $schema):array{
  $lock=$this->lock();
  try{
   if($this->installed())throw new RuntimeException('already_installed');
   $gate=$this->readPrivate('install-token.json');if(!is_string($gate['sha256']??null)||strlen($token)!==64||!hash_equals($gate['sha256'],hash('sha256',$token)))throw new RuntimeException('invalid_token');
   if(in_array(false,self::requirements(),true))throw new RuntimeException('requirements');
   $name=trim($b['admin_user']??'');$pass=$b['admin_password']??'';$brand=trim($b['brand']??'');
   if(!preg_match('/^[a-z][a-z0-9._-]{2,63}$/D',$name)||strlen($pass)<16||strlen($pass)>256||str_contains($pass,"\0")||!preg_match('//u',$pass)||!preg_match('/\A[^\p{Cc}]{1,120}\z/u',$brand))throw new RuntimeException('admin_fields');
   $p=self::installConnection($b,$schema);$sql=self::statements($schema);$digest=hash('sha256',$schema);
   $target=hash('sha256',json_encode([$b['db_host'],$b['db_port'],$b['db_name'],$b['db_user'],$origin,$prefix],JSON_THROW_ON_ERROR));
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
      if(self::candidateEngine($schema)!==null)self::q($p,"INSERT INTO users VALUES(?,'installation',?,?,0,1,UTC_TIMESTAMP(6))",[\SoknaEvents\SharedHost\TransactionCore::PUBLIC_AUDIT_ACTOR,\SoknaEvents\SharedHost\TransactionCore::PUBLIC_AUDIT_NAME,password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID)]);
      self::q($p,"INSERT INTO brand_profiles(id,org_id,revision,display_name,product_name,profile_json,created_at) VALUES(?,'installation',1,?,'رویدادها','{}',UTC_TIMESTAMP(6))",[$bid,$brand]);
      self::q($p,"INSERT INTO active_brands VALUES('installation',?)",[$bid]);$p->commit();
     }catch(Throwable $e){if($p->inTransaction())$p->rollBack();throw $e;}
     $state['phase']='seeded';$this->atomicFile('install-state.json',$state);
    }
    if($state['phase']!=='seeded'||$state['next']!==count($sql))throw new RuntimeException('ambiguous_install');
    $s=$p->prepare('SELECT password_hash FROM users WHERE username=? AND enabled=1');$s->execute([$name]);$hash=$s->fetchColumn();if(!is_string($hash)||!password_verify($pass,$hash))throw new RuntimeException('admin_fields');
    $config=['release'=>self::RELEASE,'schema'=>$digest,'origin'=>$origin,'prefix'=>$prefix,'db'=>array_intersect_key($b,array_flip(['db_host','db_port','db_name','db_user','db_password'])),'keys'=>[['version'=>'initial','key'=>base64_encode(random_bytes(32))]],'dummy'=>password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID),'rate'=>bin2hex(random_bytes(32))];
    // Single publication point: all API routes stay disabled until config exists.
    $this->atomicFile('config.json',$config);
    // Token is never usable again, even if unlink fails after publication.
    @unlink($this->file('install-token.json'));
    return ['installed'=>true,'release'=>self::RELEASE,'tables'=>count($state['inventory'])];
   }finally{$s=$p->prepare('SELECT RELEASE_LOCK(?)');$s->execute([$dbLock]);}
  }finally{flock($lock,LOCK_UN);fclose($lock);}
 }

 /** Restore to a new installation only. No overwrite of active data. */
 public function restore(array $b,string $token,string $origin,string $prefix,string $schema,string $archive,string $password):array{
  $lock=$this->lock();
  try{
   if($this->installed())throw new RuntimeException('already_installed');
   $gate=$this->readPrivate('install-token.json');if(!is_string($gate['sha256']??null)||strlen($token)!==64||!hash_equals($gate['sha256'],hash('sha256',$token)))throw new RuntimeException('invalid_token');
   if(in_array(false,self::requirements(),true))throw new RuntimeException('requirements');
   if(is_file($this->file('install-state.json')))throw new RuntimeException('ambiguous_install');
   $work=\SoknaEvents\Recovery\Maintenance::workspace($this->root);
   try{
    // Verify the complete authenticated archive before connecting to or modifying the target.
    $plain=$work.'/payload.zip';\SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($archive,$plain,$password);
    \SoknaEvents\Recovery\BusinessSnapshot::inspect($plain,$schema,self::RELEASE);
    $p=self::installConnection($b,$schema);$dbLock='sokna-install-'.substr(hash('sha256',(string)$p->query('SELECT DATABASE()')->fetchColumn()),0,40);
    $s=$p->prepare('SELECT GET_LOCK(?,0)');$s->execute([$dbLock]);if((int)$s->fetchColumn()!==1)throw new RuntimeException('busy');
    try{
     if(self::inventory($p)!==[])throw new RuntimeException('database_not_empty');
     foreach(['ROUTINES'=>'ROUTINE_SCHEMA','TRIGGERS'=>'TRIGGER_SCHEMA','EVENTS'=>'EVENT_SCHEMA'] as $t=>$col)if((int)$p->query("SELECT COUNT(*) FROM information_schema.$t WHERE $col=DATABASE()")->fetchColumn()!==0)throw new RuntimeException('database_not_empty');
     foreach(['sessions','media','backups'] as $d){$f=$this->file($d);if(!is_dir($f)&&!mkdir($f,0700))throw new RuntimeException('private_write');\SoknaEvents\Recovery\Maintenance::privateDir($f);if(count(scandir($f))!==2)throw new RuntimeException('private_file');}
     $state=['release'=>self::RELEASE,'schema'=>hash('sha256',$schema),'phase'=>'restore_running','next'=>0,'inventory'=>[]];$this->atomicFile('install-state.json',$state);
     foreach(self::statements($schema) as $sql)$p->exec($sql);
     $keys=\SoknaEvents\Recovery\BusinessSnapshot::restoreEmpty($p,$this->root.'/media',$plain,$schema,self::RELEASE);
     $state['phase']='restored';$state['inventory']=self::inventory($p);$this->atomicFile('install-state.json',$state);
     $config=['release'=>self::RELEASE,'schema'=>hash('sha256',$schema),'origin'=>$origin,'prefix'=>$prefix,'db'=>array_intersect_key($b,array_flip(['db_host','db_port','db_name','db_user','db_password'])),'keys'=>$keys,'dummy'=>password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID),'rate'=>bin2hex(random_bytes(32))];
     $this->atomicFile('config.json',$config);@unlink($this->file('install-token.json'));return ['installed'=>true];
    }finally{$s=$p->prepare('SELECT RELEASE_LOCK(?)');$s->execute([$dbLock]);}
   }finally{\SoknaEvents\Recovery\Maintenance::clean($work);}
  }finally{flock($lock,LOCK_UN);fclose($lock);}
 }
}
