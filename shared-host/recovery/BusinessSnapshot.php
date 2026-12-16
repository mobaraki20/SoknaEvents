<?php
declare(strict_types=1);
namespace SoknaEvents\Recovery;
use PDO;use RuntimeException;use Throwable;use ZipArchive;use SoknaEvents\TicketKeyring;
require_once __DIR__.'/SecureEnvelope.php';
/** Events-only payload. Caller must hold the shared maintenance boundary and use a private workspace.
 * Fresh-schema restore only; never use against a live or seeded target. */
final class BusinessSnapshot {
 public const FORMAT='sokna-events-business-v1';
 public const TABLES=['organizations','users','roles','role_permissions','user_roles','events','event_access','ticket_types','event_discount_codes','reservations','reservation_items','idempotency_records','audit_events','media_assets','brand_profiles','active_brands','payment_entries','tickets','admissions','refunds','iam_mutex','event_public_content','event_media','iam_reauth_window','login_windows'];
 public const PAYMENT_FORMAT='sokna-events-business-v2';
 public const DELIVERY_FORMAT='sokna-events-business-v3';
 public const VENUE_FORMAT='sokna-events-business-venue-v4';
 public const ALLOCATION_FORMAT='sokna-events-business-allocation-v5';
 public const CRM_FORMAT='sokna-events-business-crm-v7';
 /** Only two explicitly reviewed catalogs. The schema must be the trusted local contract,
  * never the schema supplied by the uploaded archive. */
 private static function knownCatalog(string $schema):array{
  $a=preg_match('/^CREATE TABLE payment_intents \(/m',$schema)===1;
  $b=preg_match('/^CREATE TABLE payment_observations \(/m',$schema)===1;
  $sms=preg_match('/^CREATE TABLE ticket_sms_attempts \(/m',$schema)===1;
  if($a!==$b||($sms&&!$a))self::fail('schema mismatch');
  $v=preg_match('/^CREATE TABLE venue_layouts \(/m',$schema)===1;$e=preg_match('/^CREATE TABLE event_seating \(/m',$schema)===1;
  $allocation=preg_match('/^CREATE TABLE seat_allocations \(/m',$schema)===1;
  if($v!==$e||($v&&!$sms)||($allocation&&!$v))self::fail('schema mismatch');
  $contacts=preg_match('/^CREATE TABLE contact_profiles \(/m',$schema)===1;$links=preg_match('/^CREATE TABLE contact_reservations \(/m',$schema)===1;
  if($contacts!==$links||$contacts&&!$allocation)self::fail('schema mismatch');
  if($contacts)return [self::CRM_FORMAT,[...self::TABLES,'payment_intents','payment_observations','ticket_sms_attempts','venue_layouts','event_seating','seat_allocations','contact_profiles','contact_reservations']];
  if($allocation)return [self::ALLOCATION_FORMAT,[...self::TABLES,'payment_intents','payment_observations','ticket_sms_attempts','venue_layouts','event_seating','seat_allocations']];
  if($v)return [self::VENUE_FORMAT,[...self::TABLES,'payment_intents','payment_observations','ticket_sms_attempts','venue_layouts','event_seating']];
  if($sms)return [self::DELIVERY_FORMAT,[...self::TABLES,'payment_intents','payment_observations','ticket_sms_attempts']];
  return $a?[self::PAYMENT_FORMAT,[...self::TABLES,'payment_intents','payment_observations']]:[self::FORMAT,self::TABLES];
 }
 /** Existing format semantics stay intact. Additional tables are derived only
  * from the local signed schema and appended in creation/dependency order.
  * Removing a required business table is not a generic portable migration. */
 private static function catalog(string $schema):array{
  [$semantic,$known]=self::knownCatalog($schema);
  preg_match_all('/^CREATE TABLE ([a-z_][a-z0-9_]{0,62}) \(/m',$schema,$m);$names=$m[1];
  if(!$names||count($names)>256||count($names)!==count(array_unique($names))||array_diff($known,$names))self::fail('schema mismatch');
  $extra=array_values(array_diff($names,$known));
  if(!$extra)return [$semantic,$known,$semantic];
  // New additive tables must follow the established dependency catalog. No
  // archive-provided table name or arbitrary restore order is trusted.
  if(array_slice($names,-count($extra))!==$extra)self::fail('schema mismatch');
  return ['sokna-events-business-portable-v1',[...$known,...$extra],$semantic];
 }
 private const VOLATILE=['iam_reauth_window','login_windows'];
 private const LIMIT=1073741824;
 private const ROW=4194304;
 private static function fail(string $reason):never{throw new RuntimeException($reason);}
 private static function root(string $p):void{if(!is_dir($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0)self::fail('private workspace required');}
 private static function json(mixed $v):string{return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
 private static function decode(string $v):array{$d=json_decode($v,true,32,JSON_THROW_ON_ERROR);if(!is_array($d))self::fail('invalid json');return $d;}
 private static function columns(PDO $p,string $t):array{
  $q=$p->prepare('SELECT COLUMN_NAME,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');$q->execute([$t]);$out=[];
  foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){if(str_contains(strtoupper($r['EXTRA']),'GENERATED'))continue;if(!preg_match('/^[a-z_][a-z0-9_]*$/D',$r['COLUMN_NAME']))self::fail('invalid column');$out[]=$r['COLUMN_NAME'];}
  if(!$out)self::fail('schema mismatch');return $out;
 }
 private static function inventory(PDO $p,array $catalog):void{
  $actual=[];foreach($p->query('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()') as $r){if($r['ENGINE']!=='InnoDB')self::fail('schema mismatch');$actual[]=$r['TABLE_NAME'];}
  $expected=$catalog;sort($actual);sort($expected);if($actual!==$expected)self::fail('schema mismatch');
 }
 private static function mediaName(string $k):bool{return preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\.jpg$/D',$k)===1;}
 private static function openNew(string $p){$old=umask(0077);try{$f=@fopen($p,'xb');}finally{umask($old);}if(!$f)self::fail('workspace collision');return $f;}
 private static function sync($f):void{if(!fflush($f)||!fsync($f))self::fail('write failed');}
 private static function row($f):?array{
  $line=fgets($f,self::ROW+2);if($line===false){if(!feof($f))self::fail('row read');return null;}
  if(strlen($line)>self::ROW||!str_ends_with($line,"\n"))self::fail('row limit');
  $r=self::decode($line);if(!array_is_list($r))self::fail('invalid row');return $r;
 }
 private static function add(ZipArchive $z,array &$files,string $name,string $path,int &$total):void{
  if(isset($files[$name])||count($files)>=10000)self::fail('entry limit');
  $size=filesize($path);$total+=$size;if($total>self::LIMIT)self::fail('snapshot limit');
  $files[$name]=['bytes'=>$size,'sha256'=>hash_file('sha256',$path)];
  if(!$z->addFile($path,$name)||!$z->setCompressionName($name,ZipArchive::CM_STORE))self::fail('archive write');
 }
 public static function capture(PDO $p,string $media,array $keys,string $schema,string $release,string $work,string $password,?array $productIdentity=null):array{
  self::root($work);self::root($media);[$format,$catalog,$semantic]=self::catalog($schema);self::inventory($p,$catalog);new TicketKeyring($keys,'initial');
  if(count(scandir($work))!==2)self::fail('workspace not empty');
  $zip=$work.'/payload.zip';$sealed=$work.'/backup.skb';$z=new ZipArchive();$mask=umask(0077);try{$opened=$z->open($zip,ZipArchive::CREATE|ZipArchive::EXCL);}finally{umask($mask);}
  if($opened!==true)self::fail('archive write');
  $files=[];$tables=[];$total=0;$temps=[];$closed=false;
  try{
   // Conservative lower bound: capture before establishing the database read view.
   $snapshotStarted=gmdate('c');
   $p->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$p->beginTransaction();
   self::validateBusiness($p,$semantic);
   foreach($catalog as $t){
    $cols=self::columns($p,$t);$path=$work.'/'.$t.'.rows';$f=self::openNew($path);$temps[]=$path;$count=0;$bytes=0;
    try{
     if(!in_array($t,self::VOLATILE,true)){
      $p->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
      try{$q=$p->query('SELECT '.implode(',',$cols).' FROM '.$t);try{while(($r=$q->fetch(PDO::FETCH_NUM))!==false){
       $line=self::json(array_map(fn($v)=>$v===null?null:base64_encode((string)$v),$r))."\n";
       $bytes+=strlen($line);if(strlen($line)>self::ROW||$total+$bytes>self::LIMIT)self::fail('snapshot limit');
       maintenance_secure_backup_write_all($f,$line);$count++;
      }}finally{$q->closeCursor();}}finally{$p->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);}
     }self::sync($f);
    }finally{fclose($f);}
    $tables[$t]=['columns'=>$cols,'rows'=>$count];self::add($z,$files,'db/'.$t.'.rows',$path,$total);
   }
   foreach($p->query('SELECT id,storage_key,bytes,sha256 FROM media_assets LIMIT 10001') as $a){
    $k=$a['storage_key'];$path=$media.'/'.$k;
    if(!self::mediaName($k)||$k!==$a['id'].'.jpg'||is_link($path)||!is_file($path)||realpath($path)!==$path||filesize($path)!==(int)$a['bytes']||!hash_equals($a['sha256'],hash_file('sha256',$path)))self::fail('media mismatch');
    self::add($z,$files,'media/'.$k,$path,$total);
   }
   $p->commit();
   $keyPath=$work.'/keys.json';$f=self::openNew($keyPath);$temps[]=$keyPath;try{maintenance_secure_backup_write_all($f,self::json($keys));self::sync($f);}finally{fclose($f);}
   self::add($z,$files,'identity/ticket-keys.json',$keyPath,$total);
   $manifest=['format'=>$format,'release'=>$release,'schema'=>hash('sha256',$schema),'created_at'=>gmdate('c'),'snapshot_started_at'=>$snapshotStarted,'tables'=>$tables,'files'=>$files];
   if($productIdentity!==null){self::validateProductIdentity($productIdentity);$manifest['product_identity']=$productIdentity;}
   if(!$z->addFromString('manifest.json',self::json($manifest))||!$z->setCompressionName('manifest.json',ZipArchive::CM_STORE)||!$z->close())self::fail('archive write');$closed=true;
   chmod($zip,0600);
   maintenance_secure_backup_encrypt_file($zip,$sealed,$password);
   // Read back encrypted bytes, then validate the exact payload using the restore validator.
   $verify=$work.'/verify.zip';$temps[]=$verify;maintenance_secure_backup_decrypt_file($sealed,$verify,$password);
   self::inspect($verify,$schema,$release);
   return ['path'=>$sealed,'sha256'=>hash_file('sha256',$sealed),'bytes'=>filesize($sealed),'files'=>count($files)];
  }catch(Throwable $e){if($p->inTransaction())$p->rollBack();if(!$closed)@$z->close();if(is_file($sealed))unlink($sealed);throw $e;}
  finally{foreach([...$temps,$zip] as $path)if(is_file($path))unlink($path);}
 }
 private static function validateProductIdentity(array $v):void{
  if(count($v)!==2||!is_string($v['product_version']??null)||!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D',$v['product_version'])||!is_string($v['build_id']??null)||!preg_match('/^(?:[a-f0-9]{40}|unbound)$/D',$v['build_id']))self::fail('backup product identity');
 }
 private static function archive(string $path):ZipArchive{
  if(!is_file($path)||is_link($path)||filesize($path)>self::LIMIT+16777216)self::fail('archive invalid');
  $z=new ZipArchive();if($z->open($path,ZipArchive::RDONLY)!==true)self::fail('archive invalid');return $z;
 }
 public static function inspect(string $path,string $schema,string $release):array{
  [$format,$catalog]=self::catalog($schema);return self::inspectContract($path,$schema,$release,$format,$catalog);
 }
 /** Transport only, never restore authorization. Future signed cores must explicitly
  * support the portable snapshot format and validate business semantics on restore.
  * Known formats never fall back to this path on verification failure. */
 public static function inspectRescue(string $path,string $schema,string $release):array{
  $z=self::archive($path);try{$raw=$z->getFromName('manifest.json',4194305);if(!is_string($raw)||strlen($raw)>4194304)self::fail('manifest invalid');$d=self::decode($raw);}finally{$z->close();}
  if(($d['format']??null)!=='sokna-events-business-portable-v1')return self::inspect($path,$schema,$release);
  if(!is_array($d['tables']??null))self::fail('portable catalog');
  preg_match_all('/^CREATE TABLE ([a-z_][a-z0-9_]{0,62}) \(/m',$schema,$m);$tables=$m[1];$catalog=array_keys($d['tables']);
  if(count($tables)<1||count($tables)>256||count($tables)!==count(array_unique($tables)))self::fail('portable catalog');
  $actual=$catalog;sort($actual);sort($tables);if($actual!==$tables)self::fail('portable catalog');
  // A future schema may require a newer restore core. Preserve the independent
  // transport path even when this version cannot interpret that schema.
  try{[$localFormat,$localCatalog]=self::catalog($schema);}catch(RuntimeException){$localFormat=null;$localCatalog=[];}
  if($localFormat==='sokna-events-business-portable-v1')return self::inspectContract($path,$schema,$release,$localFormat,$localCatalog);
  // Existing catalogs remain under the already accepted semantic contract.
  try{[, $known]=self::knownCatalog($schema);}catch(RuntimeException){$known=[];}sort($known);if($known===$tables)self::fail('portable catalog');
  return self::inspectContract($path,$schema,$release,'sokna-events-business-portable-v1',$catalog);
 }
 private static function inspectContract(string $path,string $schema,string $release,string $format,array $catalog):array{
  $z=self::archive($path);
  try{
   $m=$z->getFromName('manifest.json',4194305);if(!is_string($m)||strlen($m)>4194304)self::fail('manifest invalid');$d=self::decode($m);
   if(($d['format']??null)!==$format||($d['release']??null)!==$release||($d['schema']??null)!==hash('sha256',$schema)||!is_array($d['files']??null)||!is_array($d['tables']??null)||array_keys($d['tables'])!==$catalog)self::fail('incompatible backup');
   if(array_key_exists('product_identity',$d)){if(!is_array($d['product_identity']))self::fail('backup product identity');self::validateProductIdentity($d['product_identity']);}
   if(array_key_exists('snapshot_started_at',$d)){
    foreach(['snapshot_started_at','created_at'] as $k)if(!is_string($d[$k]??null)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/D',$d[$k])||strtotime($d[$k])===false)self::fail('snapshot time invalid');
    if(strcmp($d['snapshot_started_at'],$d['created_at'])>0)self::fail('snapshot time invalid');
   }
   $files=$d['files'];if(count($files)>10000||$z->numFiles!==count($files)+1)self::fail('entry set mismatch');
   $expected=['identity/ticket-keys.json'];foreach($catalog as $t)$expected[]='db/'.$t.'.rows';
   foreach($expected as $name)if(!isset($files[$name]))self::fail('entry set mismatch');
   $seen=[];$total=0;
   for($i=0;$i<$z->numFiles;$i++){
    $s=$z->statIndex($i);$name=$s['name'];if(isset($seen[$name])||$s['comp_method']!==ZipArchive::CM_STORE||$s['size']!==$s['comp_size'])self::fail('entry invalid');$seen[$name]=true;
    if($z->getExternalAttributesIndex($i,$os,$attr)&&$os===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)!==0100000)self::fail('entry type');
    if($name==='manifest.json')continue;
    if(!in_array($name,$expected,true)&&!(str_starts_with($name,'media/')&&self::mediaName(substr($name,6))))self::fail('entry invalid');
    $f=$files[$name]??null;$total+=$s['size'];if($total>self::LIMIT||!is_array($f)||$f['bytes']!==$s['size']||!is_string($f['sha256']))self::fail('entry size');
    $h=hash_init('sha256');$stream=$z->getStream($name);if(!$stream)self::fail('entry read');
    try{$n=hash_update_stream($h,$stream);}finally{fclose($stream);}if($n!==$s['size']||!hash_equals($f['sha256'],hash_final($h)))self::fail('entry digest');
   }
   foreach($catalog as $t){
    $meta=$d['tables'][$t];if(!is_array($meta['columns']??null)||!array_is_list($meta['columns'])||!is_int($meta['rows']??null)||$meta['rows']<0)self::fail('table metadata');
    if($format==='sokna-events-business-portable-v1'&&(!$meta['columns']||count($meta['columns'])>1024||count($meta['columns'])!==count(array_unique($meta['columns']))||count(array_filter($meta['columns'],fn($c)=>is_string($c)&&preg_match('/^[a-z_][a-z0-9_]{0,62}$/D',$c)))!==count($meta['columns'])))self::fail('portable columns');
    $stream=$z->getStream('db/'.$t.'.rows');$n=0;try{while(($row=self::row($stream))!==null){
     if(count($row)!==count($meta['columns']))self::fail('row width');
     foreach($row as $v)if($v!==null&&(!is_string($v)||($raw=base64_decode($v,true))===false||base64_encode($raw)!==$v))self::fail('row encoding');$n++;
    }}finally{fclose($stream);}
    if($n!==$meta['rows']||(in_array($t,self::VOLATILE,true)&&$n!==0))self::fail('row count');
   }
   $raw=$z->getFromName('identity/ticket-keys.json',16385);if(!is_string($raw)||strlen($raw)>16384)self::fail('keyring invalid');$keys=self::decode($raw);new TicketKeyring($keys,'initial');
   return $d;
  }finally{$z->close();}
 }
 /** Fail closed on incompatible payment evidence. No external verification or network
  * call is made during capture/restore. Ambiguous states must remain ambiguous. */
 private static function validateBusiness(PDO $p,string $format):void{
  $actor='00000000-0000-4000-8000-ffffffffffff';
  $u=$p->query("SELECT id,username,enabled,auth_epoch FROM users WHERE id='$actor' OR username='__sokna_public_audit__'")->fetchAll(PDO::FETCH_ASSOC);
  if(count($u)>1||($u&&($u[0]['id']!==$actor||$u[0]['username']!=='__sokna_public_audit__'||(int)$u[0]['enabled']!==0||(string)$u[0]['auth_epoch']!=='1'||(int)$p->query("SELECT COUNT(*) FROM user_roles WHERE user_id='$actor'")->fetchColumn()!==0||(int)$p->query("SELECT COUNT(*) FROM event_access WHERE user_id='$actor'")->fetchColumn()!==0)))self::fail('public audit principal mismatch');
  if(!in_array($format,[self::PAYMENT_FORMAT,self::DELIVERY_FORMAT,self::VENUE_FORMAT,self::ALLOCATION_FORMAT,self::CRM_FORMAT],true))return;
  if($format===self::VENUE_FORMAT){
   // This is a draft-only planning profile. Recovery must not reopen sales or accept a previously sold layout.
   if((int)$p->query("SELECT COUNT(*) FROM event_seating s JOIN events e ON e.id=s.event_id JOIN ticket_types t ON t.id=s.base_type_id WHERE s.org_id<>e.org_id OR t.event_id<>e.id OR t.enabled<>1 OR e.status NOT IN('draft','cancelled') OR e.registration_status<>'closed' OR EXISTS(SELECT 1 FROM reservations r WHERE r.event_id=e.id)")->fetchColumn()!==0)self::fail('venue planning boundary mismatch');
  }
  if(in_array($format,[self::ALLOCATION_FORMAT,self::CRM_FORMAT],true))self::validateAllocations($p);
  if($format===self::CRM_FORMAT){
   if((int)$p->query('SELECT COUNT(*) FROM contact_profiles c JOIN events e ON e.id=c.origin_event_id WHERE e.org_id<>c.org_id')->fetchColumn()!==0||(int)$p->query('SELECT COUNT(*) FROM contact_reservations l JOIN events e ON e.id=l.event_id JOIN users u ON u.id=l.linked_by WHERE e.org_id<>l.org_id OR u.org_id<>l.org_id')->fetchColumn()!==0)self::fail('contact scope mismatch');
   foreach($p->query('SELECT phone,first_name,last_name FROM contact_profiles') as $c)if(!preg_match('/^\+989[0-9]{9}$/D',$c['phone'])||trim($c['first_name'])===''||trim($c['last_name'])==='')self::fail('contact profile mismatch');
  }
  if(in_array($format,[self::DELIVERY_FORMAT,self::VENUE_FORMAT,self::ALLOCATION_FORMAT,self::CRM_FORMAT],true)){
   if((int)$p->query("SELECT COUNT(*) FROM ticket_sms_attempts a JOIN reservations r ON r.id=a.reservation_id WHERE a.actor_id<>'00000000-0000-4000-8000-ffffffffffff' OR r.source<>'web' OR r.created_by IS NOT NULL OR r.phone_snapshot IS NULL OR a.recipient_mask<>CONCAT('0',SUBSTRING(r.phone_snapshot,4,3),'*****',RIGHT(r.phone_snapshot,2)) OR (a.state='requesting' AND (a.message_id IS NOT NULL OR a.checked_at IS NOT NULL)) OR (a.state<>'requesting' AND a.checked_at IS NULL)")->fetchColumn()!==0)self::fail('sms evidence mismatch');
  }
  if(!$u)self::fail('public audit principal missing');
  // A credited intent must retain exactly its online receipt, amount and ticket history.
  $bad=$p->query("SELECT COUNT(*) FROM payment_intents i JOIN reservations r ON r.id=i.reservation_id WHERE r.source<>'web' OR r.created_by IS NOT NULL OR r.category<>'paid' OR i.amount_irr<>(SELECT COALESCE(SUM(x.line_total_irr),0) FROM reservation_items x WHERE x.reservation_id=r.id) OR (i.state='credited' AND (r.status NOT IN('confirmed','cancelled') OR (SELECT COUNT(*) FROM payment_entries p WHERE p.reservation_id=r.id AND p.kind='receipt' AND p.method='online' AND p.amount_irr=i.amount_irr AND BINARY p.external_ref=BINARY i.receipt AND p.source_key=CONCAT('online:',i.id))<>1 OR NOT EXISTS(SELECT 1 FROM tickets t WHERE t.reservation_id=r.id) OR NOT EXISTS(SELECT 1 FROM payment_observations o WHERE o.intent_id=i.id AND o.provider=i.provider AND o.authority=i.authority AND o.receipt=i.receipt AND o.amount_irr=i.amount_irr AND o.outcome='verified' AND o.decision='eligible_to_commit'))) OR (i.state<>'credited' AND EXISTS(SELECT 1 FROM payment_entries p WHERE p.reservation_id=r.id AND p.kind='receipt' AND p.method='online'))")->fetchColumn();
  if((int)$bad!==0)self::fail('payment intent mismatch');
  if((int)$p->query("SELECT COUNT(*) FROM payment_entries p WHERE p.method='online' AND p.kind='receipt' AND NOT EXISTS(SELECT 1 FROM payment_intents i WHERE i.reservation_id=p.reservation_id AND i.state='credited' AND i.amount_irr=p.amount_irr AND BINARY i.receipt=BINARY p.external_ref AND p.source_key=CONCAT('online:',i.id))")->fetchColumn()!==0)self::fail('online receipt mismatch');
  // Online refund means a separately attested completed refund in the provider panel.
  // It is not a new sale or automatic gateway proof.
  if((int)$p->query("SELECT COUNT(*) FROM payment_entries p WHERE p.method='online' AND p.kind='refund' AND NOT EXISTS(SELECT 1 FROM refunds f JOIN payment_entries original ON original.id=f.receipt_entry_id WHERE f.refund_entry_id=p.id AND original.reservation_id=p.reservation_id AND original.kind='receipt' AND original.method='online' AND f.amount_irr=p.amount_irr AND f.idempotency_key=p.source_key AND p.external_ref IS NULL)")->fetchColumn()!==0)self::fail('online refund mismatch');
  foreach($p->query("SELECT source_key FROM payment_entries WHERE method='online' AND kind='refund'") as $refund)if(!preg_match('/^external-refund:[a-f0-9]{64}$/D',$refund['source_key']))self::fail('online refund reference mismatch');
  if((int)$p->query("SELECT COUNT(*) FROM payment_intents WHERE (state IN('prepared','dispatching') AND authority IS NOT NULL) OR (state IN('pending','unknown','credited','review','failed') AND authority IS NULL) OR (state='review' AND review_required<>1)")->fetchColumn()!==0)self::fail('payment state mismatch');
  // Authenticate normalized observation content against the digest generated by the writer.
  foreach($p->query('SELECT * FROM payment_observations') as $o){
   $args=[$o['intent_id'],$o['provider'],$o['authority'],$o['outcome'],$o['amount_irr']===null?null:(string)$o['amount_irr'],$o['receipt']];
   // A mismatched intent identifier is intentionally recorded as review; v2 needs
   // the original claimed identifier to reproduce that digest (see candidate schema).
   $args[0]=$o['proof_intent'];
   if(!hash_equals($o['proof_sha256'],hash('sha256',json_encode($args,JSON_THROW_ON_ERROR))))self::fail('payment evidence mismatch');
  }
 }
 /** Validate historical place identity, quantities and ledger linkage on both capture and restore.
  * Emergency export only uses inspect() and needs no business core or DB. */
 private static function validateAllocations(PDO $p):void{
  if(!class_exists(\SoknaEvents\SharedHost\VenueLayout::class))self::fail('venue validator unavailable');
  $bad=$p->query("SELECT COUNT(*) FROM reservations r JOIN event_seating s ON s.event_id=r.event_id WHERE r.quantity<>(SELECT COALESCE(SUM(x.quantity),0) FROM seat_allocations x WHERE x.reservation_id=r.id AND x.event_id=r.event_id) OR r.quantity<>(SELECT COALESCE(SUM(i.quantity),0) FROM reservation_items i WHERE i.reservation_id=r.id AND i.event_id=r.event_id)")->fetchColumn();if((int)$bad!==0)self::fail('allocation quantity mismatch');
  $bad=$p->query("SELECT COUNT(*) FROM (SELECT x.reservation_id,x.event_id,x.ticket_type_id,SUM(x.quantity) AS qty FROM seat_allocations x GROUP BY x.reservation_id,x.event_id,x.ticket_type_id) a WHERE a.qty<>(SELECT COALESCE(SUM(i.quantity),0) FROM reservation_items i WHERE i.reservation_id=a.reservation_id AND i.event_id=a.event_id AND i.ticket_type_id=a.ticket_type_id)")->fetchColumn();if((int)$bad!==0)self::fail('allocation financial line mismatch');
  foreach($p->query('SELECT v.layout_json FROM venue_layouts v') as $v)\SoknaEvents\SharedHost\VenueLayout::inspect(self::decode($v['layout_json']));
  $events=$p->query('SELECT s.*,e.org_id AS event_org,e.capacity AS event_capacity,v.layout_json FROM event_seating s JOIN events e ON e.id=s.event_id JOIN venue_layouts v ON v.venue_id=s.venue_id AND v.revision=s.layout_revision AND v.org_id=s.org_id')->fetchAll(PDO::FETCH_ASSOC);
  $types=$p->prepare('SELECT id,price_irr,quota FROM ticket_types WHERE event_id=? AND enabled=1');
  $rows=$p->prepare('SELECT DISTINCT place_key,ticket_type_id,label_snapshot,quantity FROM seat_allocations WHERE event_id=?');
  $live=$p->prepare("SELECT x.place_key,x.ticket_type_id,SUM(x.quantity) qty FROM seat_allocations x JOIN reservations r ON r.id=x.reservation_id LEFT JOIN payment_intents i ON i.reservation_id=r.id WHERE x.event_id=? AND ".\SoknaEvents\SharedHost\VenueLayout::OCCUPIED_SQL." GROUP BY x.place_key,x.ticket_type_id");
  $moment=$p->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
  foreach($events as $e){
   $info=\SoknaEvents\SharedHost\VenueLayout::inspect(self::decode($e['layout_json']));if($e['event_org']!==$e['org_id']||(int)$e['event_capacity']!==$info['capacity'])self::fail('allocation venue mismatch');
   $types->execute([$e['event_id']]);$tariffs=[];$quotas=[];foreach($types as $t){$tariffs[$t['id']]=(string)$t['price_irr'];$quotas[$t['id']]=$t['quota']===null?null:(int)$t['quota'];}$resolved=\SoknaEvents\SharedHost\VenueLayout::prices($info,$e['base_type_id'],self::decode($e['rules_json']),$tariffs)['resolved'];
   $rows->execute([$e['event_id']]);foreach($rows as $r){$k=$r['place_key'];$place=$info['places'][$k]??null;if(!$place||$place['state']!=='available'||(int)$r['quantity']<1||(int)$r['quantity']>$place['capacity']||$place['label']!==$r['label_snapshot']||$resolved[$k]['type']!==$r['ticket_type_id'])self::fail('allocation historical identity mismatch');}
   $live->execute([$e['event_id'],$moment]);$places=[];$used=[];foreach($live as $r){$k=$r['place_key'];$t=$r['ticket_type_id'];$places[$k]=($places[$k]??0)+(int)$r['qty'];$used[$t]=($used[$t]??0)+(int)$r['qty'];if($places[$k]>($info['places'][$k]['capacity']??0)||!array_key_exists($t,$quotas)||($quotas[$t]!==null&&$used[$t]>$quotas[$t]))self::fail('allocation active capacity mismatch');}
  }
 }
 /** Applies only to a newly provisioned empty schema and empty media directory.
  * Publication and config creation are a separate operation. */
 public static function restoreEmpty(PDO $p,string $media,string $path,string $schema,string $release):array{
  self::root($media);if(count(scandir($media))!==2)self::fail('destination not empty');
  [$format,$catalog,$semantic]=self::catalog($schema);$d=self::inspect($path,$schema,$release);self::inventory($p,$catalog);
  foreach($catalog as $t){if($d['tables'][$t]['columns']!==self::columns($p,$t))self::fail('schema mismatch');if((int)$p->query('SELECT COUNT(*) FROM '.$t)->fetchColumn()!==0)self::fail('destination not empty');}
  $z=self::archive($path);$created=[];$p->beginTransaction();
  try{
   $keys=self::decode($z->getFromName('identity/ticket-keys.json'));$ring=new TicketKeyring($keys,'initial');
   foreach($catalog as $t){
    $cols=$d['tables'][$t]['columns'];$q=$p->prepare('INSERT INTO '.$t.' ('.implode(',',$cols).') VALUES('.implode(',',array_fill(0,count($cols),'?')).')');
    $s=$z->getStream('db/'.$t.'.rows');try{while(($row=self::row($s))!==null)$q->execute(array_map(fn($v)=>$v===null?null:base64_decode($v,true),$row));}finally{fclose($s);}
   }
   foreach($p->query('SELECT event_id,reservation_id,token_hash,token_ciphertext,key_version FROM tickets') as $t){
    $token=$ring->forVersion($t['key_version'])->decrypt($t['token_ciphertext'],$t['event_id'],$t['reservation_id']);
    if(!hash_equals($t['token_hash'],hash('sha256',$token)))self::fail('ticket mismatch');
   }
   $mediaCount=0;foreach($p->query('SELECT id,storage_key,bytes,sha256 FROM media_assets') as $a){
    $k=$a['storage_key'];$m=$d['files']['media/'.$k]??null;
    if(!self::mediaName($k)||$k!==$a['id'].'.jpg'||!$m||$m['bytes']!==(int)$a['bytes']||$m['sha256']!==$a['sha256'])self::fail('media mismatch');
    $dest=$media.'/'.$k;$f=self::openNew($dest);$created[]=$dest;$s=$z->getStream('media/'.$k);try{if(stream_copy_to_stream($s,$f)!==(int)$a['bytes'])self::fail('media write');self::sync($f);}finally{fclose($s);fclose($f);}if(hash_file('sha256',$dest)!==$a['sha256'])self::fail('media mismatch');$mediaCount++;
   }
   if($mediaCount!==count(array_filter(array_keys($d['files']),fn($n)=>str_starts_with($n,'media/'))))self::fail('unreferenced media');
   if((int)$p->query("SELECT COUNT(*) FROM users u JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id WHERE r.name='installation-manager' AND u.enabled=1")->fetchColumn()!==1)self::fail('manager missing');
   if((int)$p->query("SELECT COUNT(*) FROM reservations r WHERE r.admitted_count<>(SELECT COALESCE(SUM(a.delta),0) FROM admissions a WHERE a.reservation_id=r.id)")->fetchColumn()!==0)self::fail('admission mismatch');
   if((int)$p->query("SELECT COUNT(*) FROM payment_entries p WHERE p.kind='refund' AND NOT EXISTS(SELECT 1 FROM refunds f WHERE f.refund_entry_id=p.id AND f.amount_irr=p.amount_irr)")->fetchColumn()!==0)self::fail('refund mismatch');
   // A refund must belong to its own original receipt and cannot exceed it.
   if((int)$p->query("SELECT COUNT(*) FROM refunds f JOIN payment_entries original ON original.id=f.receipt_entry_id JOIN payment_entries returned ON returned.id=f.refund_entry_id WHERE original.kind<>'receipt' OR returned.kind<>'refund' OR original.reservation_id<>returned.reservation_id OR returned.amount_irr<>f.amount_irr OR returned.source_key<>f.idempotency_key")->fetchColumn()!==0)self::fail('refund linkage mismatch');
   if((int)$p->query("SELECT COUNT(*) FROM payment_entries original WHERE original.kind='receipt' AND original.amount_irr<(SELECT COALESCE(SUM(f.amount_irr),0) FROM refunds f WHERE f.receipt_entry_id=original.id)")->fetchColumn()!==0)self::fail('refund balance mismatch');
   self::validateBusiness($p,$semantic);
   // Reserved disabled audit principal is not a login/session identity.
   // Preserve only that exact verified principal; rotate all human accounts.
   $p->exec("UPDATE users SET auth_epoch=auth_epoch+1 WHERE id<>'00000000-0000-4000-8000-ffffffffffff'");
   $p->commit();return $keys;
  }catch(Throwable $e){if($p->inTransaction()){$p->rollBack();foreach($created as $f)unlink($f);}throw $e;}
  finally{$z->close();}
 }
}
