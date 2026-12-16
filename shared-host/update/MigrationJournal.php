<?php
declare(strict_types=1);
namespace SoknaEvents\Update;
use PDO;use RuntimeException;use Throwable;
/** Migration qualification primitive: no production endpoint invokes it.
 * A factory-reviewed, signed plan binds exact source/target schema fingerprints.
 * Once any DDL is attempted, automatic code rollback is forbidden. */
final class MigrationJournal {
 public const FORMAT='sokna-events-migration-plan-v1';
 // A new explicitly bounded additive format; the old signed v1 grammar is unchanged.
 public const ADDITIVE_FORMAT='sokna-events-additive-schema-v8';
 public const EVOLUTION_FORMAT='sokna-events-extension-evolution-v9';
 public const PAYMENT_FORMAT='sokna-events-payment-migration-v2';
 public const DELIVERY_FORMAT='sokna-events-delivery-migration-v3';
 public const VENUE_FORMAT='sokna-events-venue-planning-migration-v4';
 public const ALLOCATION_FORMAT='sokna-events-seat-allocation-migration-v5';
 // This exact additive contract is intentionally separate from generic ALTER plans.
 public const CRM_FORMAT='sokna-events-contact-profiles-migration-v7';
 public const CRM_SOURCE_SCHEMA='8ae8fbf1ff5adff9f4d01ba7de38ea06403e5b3e8706ab03d2a15c1af927870a';
 public const CRM_TARGET_SCHEMA='51d3298691c9a52240f370dc54b8117e5ea769d82fdff54115688c40ec31d3d3';
 public const CRM_TABLES=[
 <<<'SQL'
CREATE TABLE contact_profiles (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 origin_event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 first_name VARCHAR(80) NOT NULL, last_name VARCHAR(80) NOT NULL,
 phone VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 version INT NOT NULL CHECK(version>0),
 created_at DATETIME(6) NOT NULL, updated_at DATETIME(6) NOT NULL,
 UNIQUE(id,org_id), INDEX contact_phone(org_id,phone,id),
 FOREIGN KEY(org_id) REFERENCES organizations(id), FOREIGN KEY(origin_event_id) REFERENCES events(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
SQL,
 <<<'SQL'
CREATE TABLE contact_reservations (
 reservation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 contact_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 linked_by CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 linked_at DATETIME(6) NOT NULL,
 INDEX contact_history(contact_id,event_id,reservation_id),
 FOREIGN KEY(reservation_id,event_id) REFERENCES reservations(id,event_id),
 FOREIGN KEY(contact_id,org_id) REFERENCES contact_profiles(id,org_id),
 FOREIGN KEY(linked_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
SQL
 ];
 public const ALLOCATION_SQL=<<<'SQL'
CREATE TABLE seat_allocations (
 reservation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 place_key VARCHAR(44) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 ticket_type_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 quantity INT NOT NULL CHECK(quantity BETWEEN 1 AND 100000),
 label_snapshot VARCHAR(160) NOT NULL,
 PRIMARY KEY(reservation_id,place_key), INDEX place_history(event_id,place_key),
 CHECK((LEFT(place_key,5)='seat:' AND quantity=1) OR LEFT(place_key,8)='section:'),
 FOREIGN KEY(reservation_id,event_id) REFERENCES reservations(id,event_id),
 FOREIGN KEY(ticket_type_id,event_id) REFERENCES ticket_types(id,event_id),
 FOREIGN KEY(event_id) REFERENCES event_seating(event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
SQL;
 public const VENUE_TABLES=[
 <<<'SQL'
CREATE TABLE venue_layouts (
 venue_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 revision INT NOT NULL CHECK(revision>0),
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 name VARCHAR(160) NOT NULL, location VARCHAR(160) NOT NULL,
 layout_json JSON NOT NULL, created_by CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created_at DATETIME(6) NOT NULL,
 PRIMARY KEY(venue_id,revision), UNIQUE(venue_id,revision,org_id),
 FOREIGN KEY(org_id) REFERENCES organizations(id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
SQL,
 <<<'SQL'
CREATE TABLE event_seating (
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 venue_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 layout_revision INT NOT NULL,
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 base_type_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 rules_json JSON NOT NULL,
 FOREIGN KEY(event_id) REFERENCES events(id),
 FOREIGN KEY(venue_id,layout_revision,org_id) REFERENCES venue_layouts(venue_id,revision,org_id),
 FOREIGN KEY(base_type_id,event_id) REFERENCES ticket_types(id,event_id),
 FOREIGN KEY(org_id) REFERENCES organizations(id)
) ENGINE=InnoDB
SQL
 ];
 public const DELIVERY_SQL=<<<'SQL'
CREATE TABLE ticket_sms_attempts (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 reservation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 ticket_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 actor_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 provider VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(provider IN('kavenegar','faraz','melipayamak','smsir')),
 account_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 template_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 recipient_mask CHAR(11) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(state IN('requesting','accepted','sent','delivered','failed','unknown')),
 message_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
 provider_code VARCHAR(7) CHARACTER SET ascii COLLATE ascii_bin NULL,
 created_at DATETIME(6) NOT NULL,
 checked_at DATETIME(6) NULL,
 delivered_at DATETIME(6) NULL,
 review_required TINYINT NOT NULL DEFAULT 0 CHECK(review_required IN(0,1)),
 version INT NOT NULL DEFAULT 1 CHECK(version>0),
 FOREIGN KEY(ticket_id,reservation_id,event_id) REFERENCES tickets(id,reservation_id,event_id),
 FOREIGN KEY(actor_id) REFERENCES users(id),
 UNIQUE(provider,account_revision,message_id),
 INDEX ticket_sms_event(event_id,created_at,id),
 CHECK(state NOT IN('accepted','sent','delivered') OR message_id IS NOT NULL),
 CHECK((state='delivered' AND delivered_at IS NOT NULL) OR (state<>'delivered' AND delivered_at IS NULL))
) ENGINE=InnoDB
SQL;
 private const PAYMENT_TABLES=[
 <<<'SQL'
CREATE TABLE payment_intents (
 id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 reservation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 provider VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 amount_irr BIGINT NOT NULL CHECK(amount_irr BETWEEN 1 AND 100000000000000000),
 state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(state IN('prepared','dispatching','pending','unknown','credited','review','failed')),
 authority VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
 receipt VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
 review_required TINYINT NOT NULL DEFAULT 0 CHECK(review_required IN(0,1)),
 created_at DATETIME(6) NOT NULL, updated_at DATETIME(6) NOT NULL,
 CHECK((state='credited' AND receipt IS NOT NULL AND authority IS NOT NULL) OR (state<>'credited' AND receipt IS NULL)),
 UNIQUE(provider,authority), UNIQUE(provider,receipt),
 FOREIGN KEY(reservation_id) REFERENCES reservations(id)
) ENGINE=InnoDB
SQL,
 <<<'SQL'
CREATE TABLE payment_observations (
 intent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 proof_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 proof_intent CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 provider VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 authority VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 outcome VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 amount_irr BIGINT NULL, receipt VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
 decision VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 observed_at DATETIME(6) NOT NULL,
 PRIMARY KEY(intent_id,proof_sha256), KEY(provider,receipt), FOREIGN KEY(intent_id) REFERENCES payment_intents(id)
) ENGINE=InnoDB
SQL
 ];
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
 /** Exact engine-specific replacement of the legacy payment method CHECK.
  * The constraint name comes from database metadata, never a request. */
 public static function paymentStatements(PDO $p):array{
  $maria=str_contains(strtolower((string)$p->query('SELECT VERSION()')->fetchColumn()),'mariadb');
  // MariaDB represents inline column checks differently from table constraints.
  $show=$p->query('SHOW CREATE TABLE payment_entries')->fetch(PDO::FETCH_NUM)[1];
  if($maria){
   if(!preg_match("/^\s*\x60method\x60 varchar\(16\) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK \(\x60method\x60 in \('cash','card_to_card','pos'\)\),?$/mi",$show))throw new RuntimeException('payment source constraint');
   return ["ALTER TABLE payment_entries MODIFY COLUMN method VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(method IN('cash','card_to_card','pos','online'))",...self::PAYMENT_TABLES];
  }
  $rows=$p->query("SELECT t.CONSTRAINT_NAME,c.CHECK_CLAUSE FROM information_schema.TABLE_CONSTRAINTS t JOIN information_schema.CHECK_CONSTRAINTS c ON c.CONSTRAINT_SCHEMA=t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME=t.CONSTRAINT_NAME WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME='payment_entries' AND t.CONSTRAINT_TYPE='CHECK'")->fetchAll(PDO::FETCH_ASSOC);
  $matches=[];
  foreach($rows as $r){
   $expr=strtolower($r['CHECK_CLAUSE']);
   // MySQL information_schema escapes string literal delimiters as backslash+quote.
   $expr=str_replace(chr(92).chr(39),chr(39),$expr);
   // MySQL exposes charset introducers and may expose explicit conversion
   // of the constants to the method column's ASCII charset.
   $expr=preg_replace("/([,(\s])_(?:ascii|utf8mb4|utf8mb3)(?=')/",'$1',$expr);
   $expr=preg_replace("/convert\(\s*('(?:cash|card_to_card|pos)')\s+using\s+ascii\s*\)/i",'$1',$expr);
   $expr=preg_replace('/[\s\x60()]+/','',$expr);
   if($expr==="methodin'cash','card_to_card','pos'")$matches[$r['CONSTRAINT_NAME']]=true;
  }
  if(count($matches)!==1)throw new RuntimeException('payment source constraint');
  $name=array_key_first($matches);
  if(!preg_match('/^[A-Za-z0-9_]{1,64}$/D',$name)||$name==='sokna_payment_method')throw new RuntimeException('payment source constraint');
  return ["ALTER TABLE payment_entries DROP CHECK \x60$name\x60, ADD CONSTRAINT sokna_payment_method CHECK(method IN('cash','card_to_card','pos','online'))",...self::PAYMENT_TABLES];
 }
 /** Single new extension table, explicit types and optional single-column
  * foreign keys. No expressions, DML, destructive DDL, comments or SQL scripts.
  * The engine separately proves the exact appended target schema and every fingerprint. */
 private static function additiveTable(string $sql):bool{
  $id='[a-z_][a-z_]{0,62}';
  $type='(?:CHAR\(36\) CHARACTER SET ascii COLLATE ascii_bin|VARCHAR\([1-9][0-9]{0,2}\)|INT|BIGINT|DATETIME\(6\))';
  $column=$id.' '.$type.' (?:NOT NULL|NULL)';
  $fk='FOREIGN KEY\('.$id.'\) REFERENCES '.$id.'\('.$id.'\)';
  $pattern='/^CREATE TABLE '.$id.' \(id CHAR\(36\) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY(?:, '.$column.'){1,16}(?:, '.$fk.'){0,4}\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin$/D';
  return preg_match($pattern,$sql)===1;
 }
 /** Versioned evolution is restricted to explicitly reserved extension tables.
  * Protected business tables retain their previously reviewed contracts. */
 private static function evolutionShape(string $sql):array{
  $t='ext_[a-z_]{1,58}';$c='[a-z_][a-z0-9_]{0,62}';
  if(preg_match('/^CREATE TABLE ('.$t.') /D',$sql,$a)&&self::additiveTable($sql))return ['create',$a[1],null];
  if(preg_match('/^DROP TABLE ('.$t.')$/D',$sql,$a))return ['drop_table',$a[1],null];
  if(preg_match('/^ALTER TABLE ('.$t.') DROP COLUMN ('.$c.')$/D',$sql,$a)&&$a[2]!=='id')return ['drop_column',$a[1],$a[2]];
  if(preg_match('/^ALTER TABLE ('.$t.') MODIFY COLUMN ('.$c.') (INT|BIGINT|VARCHAR\([1-9][0-9]{0,2}\)) (NULL|NOT NULL)$/D',$sql,$a)&&$a[2]!=='id')return ['modify',$a[1],$a[2],$a[3],$a[4]];
  if(preg_match('/^ALTER TABLE ('.$t.') (?:ADD INDEX idx_[a-z_]{1,58} \('.$c.'(?:, '.$c.'){0,3}\)|DROP INDEX idx_[a-z_]{1,58}|ADD CONSTRAINT fk_[a-z_]{1,58} FOREIGN KEY\('.$c.'\) REFERENCES [a-z_]{1,63}\(id\)|DROP FOREIGN KEY fk_[a-z_]{1,58})$/D',$sql,$a))return ['relation',$a[1],null];
  throw new RuntimeException('unsupported DDL');
 }
 private static function evolutionTransfers(array $step,array $shape):array{
  $keys=array_keys($step);sort($keys);if($keys!==['after','before','sql','transfers'])throw new RuntimeException('migration step');
  $r=$step['transfers'];if(!is_array($r)||!array_is_list($r)||count($r)>4||($r&&!in_array($shape[0],['drop_table','drop_column'],true)))throw new RuntimeException('migration transfer');$seen=[];
  foreach($r as $v){if(!is_array($v)||array_keys($v)!==['table','columns']||!is_string($v['table'])||!preg_match('/^ext_[a-z_]{1,58}$/D',$v['table'])||$v['table']===$shape[1]||isset($seen[$v['table']])||!is_array($v['columns'])||array_is_list($v['columns'])||count($v['columns'])<2||count($v['columns'])>17||($v['columns']['id']??null)!=='id')throw new RuntimeException('migration transfer');$seen[$v['table']]=true;
   foreach($v['columns'] as $a=>$b)if(!is_string($a)||!is_string($b)||!preg_match('/^[a-z_][a-z0-9_]{0,62}$/D',$a)||!preg_match('/^[a-z_][a-z0-9_]{0,62}$/D',$b))throw new RuntimeException('migration transfer');
   if(count(array_unique($v['columns']))!==count($v['columns']))throw new RuntimeException('migration transfer');
  }return $r;
 }
 private static function evolutionColumns(PDO $p,string $table):array{
  $q=$p->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,DATA_TYPE,CHARACTER_MAXIMUM_LENGTH,COLLATION_NAME,IS_NULLABLE,EXTRA,COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');$q->execute([$table]);$cols=[];
  foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){$n=$r['COLUMN_NAME'];if(!preg_match('/^[a-z_][a-z0-9_]{0,62}$/D',$n)||$r['EXTRA']!=='')throw new RuntimeException('migration data contract');$cols[$n]=$r;}
  $q=$p->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX");$q->execute([$table]);if($q->fetchAll(PDO::FETCH_COLUMN)!==['id']||($cols['id']['DATA_TYPE']??null)!=='char'||(int)$cols['id']['CHARACTER_MAXIMUM_LENGTH']!==36||$cols['id']['COLLATION_NAME']!=='ascii_bin')throw new RuntimeException('migration data contract');return $cols;
 }
 private static function qi(string $n):string{if(!preg_match('/^[a-z_][a-z0-9_]{0,62}$/D',$n))throw new RuntimeException('migration data contract');return '`'.$n.'`';}
 private static function evolutionDigest(PDO $p,string $table,array $columns):string{
  $ctx=hash_init('sha256');$count=0;$bytes=0;$buffered=$p->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);$p->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
  try{$q=$p->query('SELECT '.implode(',',array_map([self::class,'qi'],$columns)).' FROM '.self::qi($table).' ORDER BY id');try{while(($r=$q->fetch(PDO::FETCH_NUM))!==false){$line=json_encode(array_map(fn($v)=>$v===null?null:base64_encode((string)$v),$r),JSON_THROW_ON_ERROR)."\n";$bytes+=strlen($line);if(++$count>50000||$bytes>67108864)throw new RuntimeException('migration data limit');hash_update($ctx,$line);}}finally{$q->closeCursor();}}finally{$p->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,$buffered);}return hash_final($ctx);
 }
 /** Preflight the actual data before writing intent. No destructive operation
  * is allowed unless the data is absent or every removed value is mapped. */
 private static function evolutionBefore(PDO $p,array $step,array $shape):array{
  [$op,$table,$col]=$shape;$transfers=self::evolutionTransfers($step,$shape);$meta=$p->query('SELECT @@foreign_key_checks,@@unique_checks,@@sql_mode')->fetch(PDO::FETCH_NUM);
  if((int)$meta[0]!==1||(int)$meta[1]!==1||!preg_match('/(?:^|,)(?:STRICT_TRANS_TABLES|STRICT_ALL_TABLES)(?:,|$)/',$meta[2]))throw new RuntimeException('migration data contract');
  if($op==='create')return [[],null];$cols=self::evolutionColumns($p,$table);$names=array_keys($cols);if($col!==null&&!isset($cols[$col]))throw new RuntimeException('migration data contract');
  if($op==='modify'){$r=$cols[$col];$new=$shape[3];$old=$r['DATA_TYPE'];$ok=($old==='int'&&in_array($new,['INT','BIGINT'],true)||$old==='bigint'&&$new==='BIGINT'||$old==='varchar'&&preg_match('/^VARCHAR\(([0-9]+)\)$/D',$new,$a)&&(int)$a[1]>=(int)$r['CHARACTER_MAXIMUM_LENGTH']);if(!$ok||str_contains($r['COLUMN_TYPE'],'unsigned')||$r['COLUMN_DEFAULT']!==null&&$r['COLUMN_DEFAULT']!=='NULL')throw new RuntimeException('migration data contract');if($shape[4]==='NOT NULL'&&$p->query('SELECT 1 FROM '.self::qi($table).' WHERE '.self::qi($col).' IS NULL LIMIT 1')->fetchColumn()!==false)throw new RuntimeException('migration data contract');}
  if($op==='drop_table'){$q=$p->prepare('SELECT 1 FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=? AND TABLE_NAME<>? LIMIT 1');$q->execute([$table,$table]);if($q->fetchColumn()!==false)throw new RuntimeException('migration relation dependency');}
  if($op==='relation'&&preg_match('/ DROP INDEX (idx_[a-z_]{1,58})$/D',$step['sql'],$a)){$q=$p->prepare('SELECT NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?');$q->execute([$table,$a[1]]);$v=$q->fetchAll(PDO::FETCH_COLUMN);if(!$v||array_filter($v,fn($x)=>(int)$x!==1))throw new RuntimeException('migration index contract');}
  $need=$op==='drop_table'?$names:($op==='drop_column'?['id',$col]:[]);$covered=[];
  foreach($transfers as $v){$target=self::evolutionColumns($p,$v['table']);foreach($v['columns'] as $a=>$b){if(!in_array($a,$need,true)||!isset($target[$b]))throw new RuntimeException('migration transfer');$covered[$a]=true;}
   if($p->query('SELECT 1 FROM '.self::qi($table).' s INNER JOIN '.self::qi($v['table']).' d ON d.id=s.id LIMIT 1')->fetchColumn()!==false)throw new RuntimeException('migration transfer collision');}
  if($need){$nonempty=$p->query('SELECT 1 FROM '.self::qi($table).($op==='drop_column'?' WHERE '.self::qi($col).' IS NOT NULL':'').' LIMIT 1')->fetchColumn()!==false;if(($nonempty||$transfers)&&array_diff($need,array_keys($covered)))throw new RuntimeException('migration data would be lost');}
  $keep=$op==='drop_table'?[]:array_values(array_diff($names,$op==='drop_column'?[$col]:[]));
  $digest=self::evolutionDigest($p,$table,$keep?:$names);return [$keep,$keep?$digest:null];
 }
 /** Copy explicit projections with no overwrite, then compare every byte
  * in a transaction. The existing ddl_intent fence covers the copy/DDL gap. */
 private static function evolutionCopy(PDO $p,array $step,array $shape):void{
  $r=self::evolutionTransfers($step,$shape);if(!$r)return;$src=self::qi($shape[1]);$p->beginTransaction();try{
   foreach($r as $v){$dst=self::qi($v['table']);$sc=array_keys($v['columns']);$dc=array_values($v['columns']);$p->exec('INSERT INTO '.$dst.' ('.implode(',',array_map([self::class,'qi'],$dc)).') SELECT '.implode(',',array_map([self::class,'qi'],$sc)).' FROM '.$src);
    $tests=[];foreach($v['columns'] as $a=>$b)$tests[]='(CAST(s.'.self::qi($a).' AS BINARY) <=> CAST(d.'.self::qi($b).' AS BINARY))';
    if($p->query('SELECT 1 FROM '.$src.' s LEFT JOIN '.$dst.' d ON d.id=s.id WHERE d.id IS NULL OR NOT ('.implode(' AND ',$tests).') LIMIT 1')->fetchColumn()!==false)throw new RuntimeException('migration transfer mismatch');
   }$p->commit();
  }catch(Throwable $e){if($p->inTransaction())$p->rollBack();throw $e;}
 }
 public function validatePlan(string $raw,string $sig,string $from,string $to):array{
  if(strlen($raw)>65536||strlen($sig)!==64)throw new RuntimeException('migration signature');
  $key=$this->root.'/release-trust.pub';if(!is_file($key)||is_link($key)||filesize($key)>256)throw new RuntimeException('migration trust');
  $pk=base64_decode(trim(file_get_contents($key)),true);if(!is_string($pk)||strlen($pk)!==32||!sodium_crypto_sign_verify_detached($sig,$raw,$pk))throw new RuntimeException('migration signature');
  $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
  if(!is_array($m)||!in_array($m['format']??null,[self::FORMAT,self::PAYMENT_FORMAT,self::DELIVERY_FORMAT,self::VENUE_FORMAT,self::ALLOCATION_FORMAT,self::CRM_FORMAT,self::ADDITIVE_FORMAT,self::EVOLUTION_FORMAT],true)||($m['product']??null)!=='sokna-events'||($m['from']??null)!==$from||($m['to']??null)!==$to||$from===$to||!self::digest($from)||!self::digest($to)||!is_array($m['steps']??null)||!array_is_list($m['steps'])||count($m['steps'])<1||count($m['steps'])>32)throw new RuntimeException('migration contract');
  $payment=$m['format']===self::PAYMENT_FORMAT;
  $delivery=$m['format']===self::DELIVERY_FORMAT;$venue=$m['format']===self::VENUE_FORMAT;$allocation=$m['format']===self::ALLOCATION_FORMAT;
  $crm=$m['format']===self::CRM_FORMAT;
  if($crm&&($from!==self::CRM_SOURCE_SCHEMA||$to!==self::CRM_TARGET_SCHEMA||count($m['steps'])!==count(self::CRM_TABLES)))throw new RuntimeException('migration contract');
  if($allocation&&count($m['steps'])!==count(self::VENUE_TABLES)+1)throw new RuntimeException('migration contract');
  if($venue&&count($m['steps'])!==count(self::VENUE_TABLES))throw new RuntimeException('migration contract');
  if($delivery&&count($m['steps'])!==1)throw new RuntimeException('migration contract');
  if($payment&&count($m['steps'])!==3)throw new RuntimeException('migration contract');
  $prior=null;
  foreach($m['steps'] as $index=>$step){
   if(!is_array($step)||!self::digest($step['before']??null)||!self::digest($step['after']??null)||$step['before']===$step['after']||($prior!==null&&$prior!==$step['before'])||!is_string($step['sql']??null)||strlen($step['sql'])>8192)throw new RuntimeException('migration step');
   // Narrow initial gate: factory-approved additive DDL only. Not a general SQL sanitizer.
   if($crm){if($step['sql']!==self::CRM_TABLES[$index])throw new RuntimeException('unsupported DDL');}
   elseif($allocation){$expected=[...self::VENUE_TABLES,self::ALLOCATION_SQL];if($step['sql']!==$expected[$index])throw new RuntimeException('unsupported DDL');}
   elseif($venue){if($step['sql']!==self::VENUE_TABLES[$index])throw new RuntimeException('unsupported DDL');}
   elseif($delivery){if($step['sql']!==self::DELIVERY_SQL)throw new RuntimeException('unsupported DDL');}
   elseif($payment){
    if($index===0){
     if($step['sql']!=="ALTER TABLE payment_entries MODIFY COLUMN method VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(method IN('cash','card_to_card','pos','online'))"&&!preg_match("/^ALTER TABLE payment_entries DROP CHECK \x60[A-Za-z0-9_]{1,64}\x60, ADD CONSTRAINT sokna_payment_method CHECK\(method IN\('cash','card_to_card','pos','online'\)\)$/D",$step['sql']))throw new RuntimeException('unsupported DDL');
    }elseif($step['sql']!==self::PAYMENT_TABLES[$index-1])throw new RuntimeException('unsupported DDL');
   }elseif($m['format']===self::EVOLUTION_FORMAT){
    self::evolutionTransfers($step,self::evolutionShape($step['sql']));
   }elseif($m['format']===self::ADDITIVE_FORMAT&&self::additiveTable($step['sql'])){
    // New table only; the signed schema contract is checked by the engine.
   }else{
   if(!preg_match('/^ALTER TABLE [a-z_][a-z0-9_]* ADD COLUMN [a-z_][a-z0-9_]* (?:INT|BIGINT|VARCHAR\([1-9][0-9]{0,2}\)) NULL$/D',$step['sql'])||str_contains($step['sql'],';'))throw new RuntimeException('unsupported DDL');
   }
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
  if($m['format']===self::PAYMENT_FORMAT&&$i===0&&$step['sql']!==self::paymentStatements($p)[0])throw new RuntimeException('payment source constraint');
  if($p->inTransaction())throw new RuntimeException('active transaction');
  $shape=$m['format']===self::EVOLUTION_FORMAT?self::evolutionShape($step['sql']):null;
  [$keep,$digest]=$shape===null?[[],null]:self::evolutionBefore($p,$step,$shape);
  $s['phase']='ddl_intent';$this->save($s);
  if($shape!==null)self::evolutionCopy($p,$step,$shape);
  // MySQL/MariaDB DDL auto-commits. A crash or error here leaves ddl_intent.
  $p->exec($step['sql']);
  if(self::fingerprint($p)!==$step['after'])throw new RuntimeException('unexpected schema after DDL');
  if($shape!==null&&$keep&&self::evolutionDigest($p,$shape[1],$keep)!==$digest)throw new RuntimeException('migration data mismatch');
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
