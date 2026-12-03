<?php
declare(strict_types=1);
namespace SoknaEvents\Update;
use PDO;use RuntimeException;use Throwable;
/** Migration qualification primitive: no production endpoint invokes it.
 * A factory-reviewed, signed plan binds exact source/target schema fingerprints.
 * Once any DDL is attempted, automatic code rollback is forbidden. */
final class MigrationJournal {
 public const FORMAT='sokna-events-migration-plan-v1';
 public function __construct(private string $root){
  if(realpath($root)!==$root||!is_dir($root)||is_link($root)||(fileperms($root)&0077)!==0)throw new RuntimeException('private root');
 }
 private function path():string{return $this->root.'/migration-journal.json';}
 public function state():?array{
  $p=$this->path();if(!file_exists($p)&&!is_link($p))return null;
  if(!is_file($p)||is_link($p)||(fileperms($p)&0077)!==0||filesize($p)>65536)throw new RuntimeException('migration journal invalid');
  $s=json_decode(file_get_contents($p),true,16,JSON_THROW_ON_ERROR);
  if(!is_array($s)||!in_array($s['phase']??null,['checkpoint','ddl_intent','schema_complete'],true)||!is_int($s['next']??null)||$s['next']<0)throw new RuntimeException('migration journal invalid');
  return $s;
 }
 private function save(array $s):void{
  $p=$this->path();$t=$p.'.'.bin2hex(random_bytes(12));$old=umask(0077);try{$h=fopen($t,'xb');}finally{umask($old);}
  if(!$h)throw new RuntimeException('journal write');
  try{try{$raw=json_encode($s,JSON_THROW_ON_ERROR);if(fwrite($h,$raw)!==strlen($raw)||!fflush($h)||!fsync($h))throw new RuntimeException('journal write');}finally{fclose($h);}
   if(is_link($p)||!rename($t,$p))throw new RuntimeException('journal publish');
  }finally{if(is_file($t))unlink($t);}
 }
 public static function fingerprint(PDO $p):string{
  $r=$p->query('SELECT TABLE_NAME,TABLE_TYPE,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_ASSOC);
  if(count($r)>256)throw new RuntimeException('schema inventory');
  $d=[];foreach($r as $t){
   $n=$t['TABLE_NAME'];if(!preg_match('/^[a-z_][a-z0-9_]*$/D',$n)||$t['TABLE_TYPE']!=='BASE TABLE'||$t['ENGINE']!=='InnoDB')throw new RuntimeException('schema inventory');
   $q=$p->query('SHOW CREATE TABLE '.$n)->fetch(PDO::FETCH_NUM);
   // Ignore changing sequence counters, not column definitions or table options.
   $d[$n]=preg_replace('/ AUTO_INCREMENT=[0-9]+(?= |$)/','',$q[1]);
  }
  foreach(['TRIGGERS'=>'TRIGGER_SCHEMA','ROUTINES'=>'ROUTINE_SCHEMA','EVENTS'=>'EVENT_SCHEMA'] as $t=>$c)
   if((int)$p->query("SELECT COUNT(*) FROM information_schema.$t WHERE $c=DATABASE()")->fetchColumn()!==0)throw new RuntimeException('unsupported schema objects');
  return hash('sha256',json_encode($d,JSON_THROW_ON_ERROR));
 }
 private static function digest(mixed $v):bool{return is_string($v)&&preg_match('/^[a-f0-9]{64}$/D',$v)===1;}
 public function validatePlan(string $raw,string $sig,string $from,string $to):array{
  if(strlen($raw)>65536||strlen($sig)!==64)throw new RuntimeException('migration signature');
  $key=$this->root.'/release-trust.pub';if(!is_file($key)||is_link($key)||filesize($key)>256)throw new RuntimeException('migration trust');
  $pk=base64_decode(trim(file_get_contents($key)),true);if(!is_string($pk)||strlen($pk)!==32||!sodium_crypto_sign_verify_detached($sig,$raw,$pk))throw new RuntimeException('migration signature');
  $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
  if(!is_array($m)||($m['format']??null)!==self::FORMAT||($m['product']??null)!=='sokna-events'||($m['from']??null)!==$from||($m['to']??null)!==$to||$from===$to||!self::digest($from)||!self::digest($to)||!is_array($m['steps']??null)||!array_is_list($m['steps'])||count($m['steps'])<1||count($m['steps'])>32)throw new RuntimeException('migration contract');
  $prior=null;
  foreach($m['steps'] as $step){
   if(!is_array($step)||!self::digest($step['before']??null)||!self::digest($step['after']??null)||$step['before']===$step['after']||($prior!==null&&$prior!==$step['before'])||!is_string($step['sql']??null)||strlen($step['sql'])>8192)throw new RuntimeException('migration step');
   // Narrow initial gate: factory-approved additive DDL only. Not a general SQL sanitizer.
   if(!preg_match('/^ALTER TABLE [a-z_][a-z0-9_]* ADD COLUMN [a-z_][a-z0-9_]* (?:INT|BIGINT|VARCHAR\([1-9][0-9]{0,2}\)) NULL$/D',$step['sql'])||str_contains($step['sql'],';'))throw new RuntimeException('unsupported DDL');
   $prior=$step['after'];
  }
  return $m;
 }
 /** Caller holds the exclusive fixed runtime lock, and the archive was previously verified.
  * The journal persists before any database mutation. No automatic ambiguous retry. */
 public function start(PDO $p,string $raw,string $sig,string $from,string $to,array $receipt,array $context=[]):array{
  if($this->state()!==null)throw new RuntimeException('migration already recorded');
  $m=$this->validatePlan($raw,$sig,$from,$to);
  if(self::fingerprint($p)!==$m['steps'][0]['before'])throw new RuntimeException('schema drift');
  $name=$receipt['name']??'';$hash=$receipt['sha256']??null;
  if(!is_string($name)||!preg_match('/^sokna-recovery-[a-f0-9]{32}\.skb$/D',$name)||!self::digest($hash)||($receipt['verified']??null)!==true)throw new RuntimeException('recovery point');
  $path=$this->root.'/backups/'.$name;
  if(!is_file($path)||is_link($path)||!is_file($path.'.json')||is_link($path.'.json')||hash_file('sha256',$path)!==$hash||json_decode(file_get_contents($path.'.json'),true,16,JSON_THROW_ON_ERROR)!==$receipt)throw new RuntimeException('recovery point');
  $s=['phase'=>'checkpoint','next'=>0,'plan'=>hash('sha256',$raw),'from'=>$from,'to'=>$to,'fingerprint'=>$m['steps'][0]['before'],'recovery'=>['name'=>$name,'sha256'=>$hash],'context'=>$context];
  $this->save($s);return $s;
 }
 public function step(PDO $p,string $raw,string $sig):array{
  $s=$this->state();if(!$s||$s['phase']!=='checkpoint')throw new RuntimeException('migration requires reconciliation');
  if(hash('sha256',$raw)!==$s['plan'])throw new RuntimeException('migration plan changed');
  $m=$this->validatePlan($raw,$sig,$s['from'],$s['to']);$i=$s['next'];$step=$m['steps'][$i]??null;
  if(!$step||self::fingerprint($p)!==$s['fingerprint']||$s['fingerprint']!==$step['before'])throw new RuntimeException('schema drift');
  $recovery=$s['recovery'];$path=$this->root.'/backups/'.$recovery['name'];
  if(!is_file($path)||is_link($path)||hash_file('sha256',$path)!==$recovery['sha256'])throw new RuntimeException('recovery point');
  if($p->inTransaction())throw new RuntimeException('active transaction');
  $s['phase']='ddl_intent';$this->save($s);
  // MySQL/MariaDB DDL auto-commits. A crash or error here leaves ddl_intent.
  $p->exec($step['sql']);
  if(self::fingerprint($p)!==$step['after'])throw new RuntimeException('unexpected schema after DDL');
  $s['fingerprint']=$step['after'];$s['next']=$i+1;$s['phase']=$s['next']===count($m['steps'])?'schema_complete':'checkpoint';$this->save($s);
  return $s;
 }

 /** Publication closes only after the actual database matches the final signed fingerprint.
  * Caller has already committed the new config and pointer; journal remains the final gate. */
 public function close(PDO $p,array $expected):void{
  $s=$this->state();
  if(!$s||$s!==$expected||$s['phase']!=='schema_complete'||self::fingerprint($p)!==$s['fingerprint'])throw new RuntimeException('migration publication contract');
  $dest=$this->root.'/migration-history-'.$s['plan'].'.json';
  if(file_exists($dest)||is_link($dest)||!rename($this->path(),$dest))throw new RuntimeException('migration history');
 }
}
