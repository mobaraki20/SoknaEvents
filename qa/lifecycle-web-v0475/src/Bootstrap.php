<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO; use RuntimeException;
require_once __DIR__.'/Runtime.php';
require_once __DIR__.'/Web.php';
require_once __DIR__.'/Registration.php';
require_once __DIR__.'/TicketDelivery.php';
require_once __DIR__.'/EventManagement.php';
require_once __DIR__.'/EventMedia.php';
require_once __DIR__.'/EventReport.php';
require_once __DIR__.'/ReservationAdjustment.php';
require_once __DIR__.'/SmsReport.php';
require_once __DIR__.'/CatalogLab.php';
require_once __DIR__.'/AudienceWeb.php';
/** Lab-only bootstrap: deliberately cannot serve a public or production listener. */
final class Bootstrap {
 public static function config(string $path,string $public):array {
  $resolved=realpath($path);$root=realpath($public);
  if($resolved===false||$root===false||is_link($path)||!is_file($resolved)||str_starts_with($resolved,$root.DIRECTORY_SEPARATOR)||($mode=fileperms($resolved))===false||($mode&0777)!==0600||filesize($resolved)>8192)throw new RuntimeException('config unavailable');
  $c=json_decode((string)file_get_contents($resolved),true,16,JSON_THROW_ON_ERROR);
  $keys=['mode','origin','dsn','db_user','db_password','key_version','dummy_hash','session_dir'];
  if(!is_array($c)||array_key_exists('ticket_key',$c)===array_key_exists('ticket_keyring',$c))throw new RuntimeException('config fields');
  $keys[]=array_key_exists('ticket_key',$c)?'ticket_key':'ticket_keyring';
  if(array_key_exists('media_dir',$c))$keys[]='media_dir';
  if(array_key_exists('catalog_db_password',$c))$keys[]='catalog_db_password';
  $audience=[];foreach(['audience_db_password','audience_key','audience_sink_dir','audience_material_db_password'] as $name)if(array_key_exists($name,$c)){$keys[]=$name;$audience[$name]=$c[$name];}
  if(!is_array($c)||array_diff($keys,array_keys($c))||array_diff(array_keys($c),$keys))throw new RuntimeException('config fields');
  // A broken optional catalog setting must not disable staff.
  if(array_key_exists('catalog_db_password',$c)&&(!is_string($c['catalog_db_password'])||$c['catalog_db_password']===''||str_contains($c['catalog_db_password'],"\0")))unset($c['catalog_db_password']);
  foreach(array_keys($audience) as $name)unset($c[$name]);
  foreach($c as $name=>$v)if($name!=='ticket_keyring'&&(!is_string($v)||$v===''||str_contains($v,"\0")))throw new RuntimeException('config value');
  if($c['mode']!=='disposable-http-pdo'||!preg_match('~^http://127\.0\.0\.1:([1-9][0-9]{0,4})$~D',$c['origin'],$originMatch)||(int)$originMatch[1]>65535)throw new RuntimeException('lab only');
  if(!preg_match('/^pgsql:host=127\.0\.0\.1;port=([1-9][0-9]{0,4});dbname=sokna_events_qa_[a-z0-9_]+$/D',$c['dsn'],$m)||(int)$m[1]>65535||$c['db_user']!=='events_runtime')throw new RuntimeException('restricted disposable database only');
  self::keyring($c);
  if(!preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$c['key_version'])||password_get_info($c['dummy_hash'])['algoName']!=='argon2id')throw new RuntimeException('crypto configuration');
  $dir=realpath($c['session_dir']);if($dir===false||is_link($c['session_dir'])||!is_dir($dir)||!is_writable($dir)||$dir===$root||str_starts_with($dir,$root.DIRECTORY_SEPARATOR)||(fileperms($dir)&0777)!==0700)throw new RuntimeException('private session storage required');
  $c['session_dir']=$dir;
  if(isset($c['media_dir'])){
   $media=realpath($c['media_dir']);
   if(!extension_loaded('gd')||$media===false||is_link($c['media_dir'])||!is_dir($media)||!is_writable($media)||(fileperms($media)&0777)!==0700||$media===$root||str_starts_with($media,$root.DIRECTORY_SEPARATOR)||str_starts_with($root,$media.DIRECTORY_SEPARATOR)||$media===$dir||str_starts_with($media,$dir.DIRECTORY_SEPARATOR)||str_starts_with($dir,$media.DIRECTORY_SEPARATOR)||str_starts_with($resolved,$media.DIRECTORY_SEPARATOR))throw new RuntimeException('private media storage required');
   $c['media_dir']=$media;
  }
  $optional=AudienceWeb::settings($c+$audience,$root,$resolved);if($optional!==null)$c+=$optional;
  return $c;
 }
 public static function keyring(array $c):TicketKeyring {
  if(!is_string($c['key_version']??null)||array_key_exists('ticket_key',$c)===array_key_exists('ticket_keyring',$c))throw new RuntimeException('invalid key configuration');
  $entries=array_key_exists('ticket_key',$c)?[['version'=>$c['key_version'],'key'=>$c['ticket_key']]]:$c['ticket_keyring'];
  if(!is_array($entries))throw new RuntimeException('invalid key configuration');
  return new TicketKeyring($entries,$c['key_version']);
 }
 public static function connect(array $c,bool $lifecycle=false):PDO {
  if(!extension_loaded('pdo_pgsql'))throw new RuntimeException('driver unavailable');
  $pdo=new PDO($c['dsn'],$c['db_user'],$c['db_password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>3]);
  $sql="SELECT CASE WHEN current_user='events_runtime' AND session_user=current_user AND NOT rolsuper AND NOT rolcreaterole AND NOT rolcreatedb AND NOT rolbypassrls AND NOT rolreplication AND NOT rolinherit AND NOT EXISTS(SELECT 1 FROM pg_auth_members WHERE member=oid) THEN 1 ELSE 0 END FROM pg_roles WHERE rolname=current_user";
  if((int)$pdo->query($sql)->fetchColumn()!==1)throw new RuntimeException('unsafe database role');
  // Probe exact runtime surface without modifying data.
  $probe="SELECT CASE WHEN has_function_privilege(current_user,'events_core.runtime_qr_preview(uuid,uuid,text)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_qr_admit(uuid,uuid,text,integer,text)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_staff_events(uuid)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_admission_outcome(uuid,uuid,text)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_registration_events(uuid)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_registration_catalog(uuid,uuid)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_registration_page(uuid,uuid,uuid,integer)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_ticket_material(uuid,uuid,uuid)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_manage_events(uuid)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_save_event(uuid,uuid,integer,text,text,timestamp,timestamp,integer,bigint,text,text)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_event_action(uuid,uuid,integer,text)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_public_events()','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_report_events(uuid)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_event_report(uuid,uuid)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_reservation_adjustment(uuid,uuid,uuid)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_adjust_reservation(uuid,uuid,uuid,integer,text,text,text,bigint,text,text,text)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_cancel_event(uuid,uuid,integer,text,text)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_hold_guest(uuid,uuid,uuid,text,text,text,text,integer,text,text,text,text)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_hold_discount(uuid,uuid,uuid,text,text,text,text,integer,text,text,bigint,text)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_set_offers(uuid,uuid,integer,integer,integer,integer,integer)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_hold_auto(uuid,uuid,uuid,text,text,text,text,integer,text,text)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_set_discount_code(uuid,uuid,integer,text,text,bigint,integer,timestamp,boolean)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_hold_code(uuid,uuid,uuid,text,text,text,text,integer,text,text)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_sms_report(uuid,uuid,uuid,timestamptz,uuid,integer)','EXECUTE') AND NOT has_function_privilege(current_user,'events_core.runtime_sms_claim(uuid,uuid,uuid,uuid,text,uuid,integer,uuid)','EXECUTE') AND NOT has_function_privilege(current_user,'events_core.runtime_sms_observe(uuid,uuid,uuid,integer,text,uuid,text,text,text)','EXECUTE') AND NOT has_table_privilege(current_user,'events_core.ticket_sms_attempts','SELECT,INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER') AND NOT has_table_privilege(current_user,'events_core.event_discount_codes','SELECT,INSERT,UPDATE,DELETE') AND NOT has_function_privilege(current_user,'events_core.hold_reservation(uuid,uuid,uuid,text,text,text,text,integer,text,text)','EXECUTE') AND NOT has_function_privilege(current_user,'events_core.admit_group(uuid,uuid,uuid,uuid,integer,text,text)','EXECUTE') AND NOT has_table_privilege(current_user,'events_core.users','SELECT,INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER') THEN 1 ELSE 0 END";
  if((int)$pdo->query($probe)->fetchColumn()!==1)throw new RuntimeException('unsafe or incomplete schema');
  if(isset($c['media_dir'])){
   $mediaProbe="SELECT CASE WHEN has_function_privilege(current_user,'events_core.runtime_manage_media(uuid,uuid)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_public_media()','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_media_file(uuid,uuid)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_change_media(uuid,uuid,integer,text,uuid,bigint,text,integer,integer)','EXECUTE') AND NOT has_table_privilege(current_user,'events_core.media_assets','SELECT,INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER') AND NOT has_table_privilege(current_user,'events_core.event_media','SELECT,INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER') THEN 1 ELSE 0 END";
   if((int)$pdo->query($mediaProbe)->fetchColumn()!==1)throw new RuntimeException('unsafe media schema');
  }
  // Detect even a partial lifecycle installation; old adapters must not authenticate against it.
  $epochColumn=(int)$pdo->query("SELECT count(*) FROM pg_attribute WHERE attrelid=to_regclass('events_core.users') AND attname='auth_epoch' AND NOT attisdropped")->fetchColumn()===1;
  $signatures=['events_core.runtime_iam_login_epoch(text)','events_core.runtime_iam_session_valid(uuid,bigint)','events_core.runtime_iam_lifecycle_directory(uuid,bigint)','events_core.runtime_iam_lifecycle_change(uuid,bigint,uuid,bigint,text,text,uuid,uuid[])'];
  $found=0;$permitted=0;
  $s=$pdo->prepare("SELECT CASE WHEN to_regprocedure(?) IS NULL THEN 0 WHEN has_function_privilege(current_user,to_regprocedure(?),'EXECUTE') THEN 2 ELSE 1 END");
  foreach($signatures as $signature){$s->execute([$signature,$signature]);$v=(int)$s->fetchColumn();$found+=(int)($v>0);$permitted+=(int)($v===2);}
  if($lifecycle?(!$epochColumn||$found!==4||$permitted!==4):($epochColumn||$found!==0))throw new RuntimeException('lifecycle schema and adapter mismatch');
  return $pdo;
 }
 /** Optional disposable read-only connection. Never fall back to the staff role. */
 private static function catalog(array $c):?\SoknaEvents\CatalogLab\CatalogLab {
  if(!isset($c['catalog_db_password']))return null;
  try {
   $p=new PDO($c['dsn'],'events_catalog_qa',$c['catalog_db_password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>3]);
   $p->exec("SET default_transaction_read_only=on; SET statement_timeout='3000ms'; SET lock_timeout='1000ms'; SET search_path=pg_catalog");
   $probe=<<<'SQL'
SELECT CASE WHEN current_user='events_catalog_qa' AND session_user=current_user
 AND NOT rolsuper AND NOT rolcreaterole AND NOT rolcreatedb AND NOT rolbypassrls AND NOT rolreplication AND NOT rolinherit
 AND NOT EXISTS(SELECT 1 FROM pg_auth_members WHERE member=pg_roles.oid)
 AND has_schema_privilege(current_user,'events_core','USAGE') AND NOT has_schema_privilege(current_user,'events_core','CREATE')
 AND NOT has_database_privilege(current_user,current_database(),'CREATE')
 AND EXISTS(SELECT 1 FROM pg_proc f JOIN pg_namespace n ON n.oid=f.pronamespace JOIN pg_roles o ON o.oid=f.proowner
  WHERE f.oid=to_regprocedure('events_core.catalog_lab_detail(text)') AND n.nspname='events_core' AND o.rolname='events_owner' AND f.prosecdef AND f.provolatile='s' AND f.prorettype='jsonb'::regtype AND has_function_privilege(current_user,f.oid,'EXECUTE'))
 AND NOT EXISTS(SELECT 1 FROM pg_proc f JOIN pg_namespace n ON n.oid=f.pronamespace WHERE n.nspname='events_core' AND f.oid<>to_regprocedure('events_core.catalog_lab_detail(text)') AND has_function_privilege(current_user,f.oid,'EXECUTE'))
 AND NOT EXISTS(SELECT 1 FROM pg_class t JOIN pg_namespace n ON n.oid=t.relnamespace WHERE n.nspname='events_core' AND t.relkind IN ('r','p','v','m','f') AND (has_table_privilege(current_user,t.oid,'SELECT,INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER') OR has_any_column_privilege(current_user,t.oid,'SELECT,INSERT,UPDATE,REFERENCES')))
 AND NOT EXISTS(SELECT 1 FROM pg_class t JOIN pg_namespace n ON n.oid=t.relnamespace WHERE n.nspname='events_core' AND t.relkind='S' AND has_sequence_privilege(current_user,t.oid,'USAGE,SELECT,UPDATE'))
 THEN 1 ELSE 0 END FROM pg_roles WHERE rolname=current_user
SQL;
   if((int)$p->query($probe)->fetchColumn()!==1)return null;
   return new \SoknaEvents\CatalogLab\CatalogLab($p);
  }catch(\Throwable){return null;}
 }
 public static function run(string $path,string $public):never {
  if(PHP_SAPI!=='cli-server'||getenv('SOKNA_HTTP_PDO_QA')!=='YES'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'||($_SERVER['SERVER_ADDR']??'127.0.0.1')!=='127.0.0.1')throw new RuntimeException('lab only');
  $c=self::config($path,$public);
  if(($_SERVER['HTTP_HOST']??'')!==substr($c['origin'],7))throw new RuntimeException('host mismatch');
  $raw=$_SERVER['REQUEST_URI']??'';
  if($raw==='/api/account'||str_starts_with($raw,'/api/account/')||str_starts_with($raw,'/api/account?'))AudienceWeb::serve($c);
  $pdo=self::connect($c);$db=new PgGateway($pdo);$ring=self::keyring($c);$crypto=$ring->activeCrypto();
  $raw=$_SERVER['REQUEST_URI']??'';
  $catalog=str_starts_with($raw,'/api/public/catalog/')?self::catalog($c):null;
  (new Web(new Runtime($db,$crypto,$c['dummy_hash']),$db,new PgQrGateway($pdo),$c['origin'],$c['session_dir'],true,new PgRegistrationReadGateway($pdo),new TicketDelivery(new PgTicketMaterialGateway($pdo),$ring),new EventManagement(new PgEventManagementGateway($pdo)),isset($c['media_dir'])?new EventMedia($pdo,$c['media_dir']):null,new EventReport(new PgEventReportGateway($pdo)),new ReservationAdjustment(new PgReservationAdjustmentGateway($pdo)),new SmsReport(new PgSmsReportGateway($pdo)),catalog:$catalog))->serve();
 }
}
