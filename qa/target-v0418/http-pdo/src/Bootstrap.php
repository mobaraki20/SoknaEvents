<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO; use RuntimeException;
require_once __DIR__.'/Runtime.php';
require_once __DIR__.'/Web.php';
/** Lab-only bootstrap: deliberately cannot serve a public or production listener. */
final class Bootstrap {
 public static function config(string $path,string $public):array {
  $resolved=realpath($path);$root=realpath($public);
  if($resolved===false||$root===false||is_link($path)||!is_file($resolved)||str_starts_with($resolved,$root.DIRECTORY_SEPARATOR)||($mode=fileperms($resolved))===false||($mode&0777)!==0600||filesize($resolved)>8192)throw new RuntimeException('config unavailable');
  $c=json_decode((string)file_get_contents($resolved),true,16,JSON_THROW_ON_ERROR);
  $keys=['mode','origin','dsn','db_user','db_password','ticket_key','key_version','dummy_hash','session_dir'];
  if(!is_array($c)||array_diff($keys,array_keys($c))||array_diff(array_keys($c),$keys))throw new RuntimeException('config fields');
  foreach($c as $v)if(!is_string($v)||$v===''||str_contains($v,"\0"))throw new RuntimeException('config value');
  if($c['mode']!=='disposable-http-pdo'||!preg_match('~^http://127\.0\.0\.1:([1-9][0-9]{0,4})$~D',$c['origin'],$originMatch)||(int)$originMatch[1]>65535)throw new RuntimeException('lab only');
  if(!preg_match('/^pgsql:host=127\.0\.0\.1;port=([1-9][0-9]{0,4});dbname=sokna_events_qa_[a-z0-9_]+$/D',$c['dsn'],$m)||(int)$m[1]>65535||$c['db_user']!=='events_runtime')throw new RuntimeException('restricted disposable database only');
  $key=base64_decode($c['ticket_key'],true);if($key===false||strlen($key)!==32||base64_encode($key)!==$c['ticket_key'])throw new RuntimeException('invalid key');
  if(!preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$c['key_version'])||password_get_info($c['dummy_hash'])['algoName']!=='argon2id')throw new RuntimeException('crypto configuration');
  $dir=realpath($c['session_dir']);if($dir===false||is_link($c['session_dir'])||!is_dir($dir)||!is_writable($dir)||$dir===$root||str_starts_with($dir,$root.DIRECTORY_SEPARATOR)||(fileperms($dir)&0777)!==0700)throw new RuntimeException('private session storage required');
  $c['session_dir']=$dir;return $c;
 }
 public static function connect(array $c):PDO {
  if(!extension_loaded('pdo_pgsql'))throw new RuntimeException('driver unavailable');
  $pdo=new PDO($c['dsn'],$c['db_user'],$c['db_password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>3]);
  $sql="SELECT CASE WHEN current_user='events_runtime' AND session_user=current_user AND NOT rolsuper AND NOT rolcreaterole AND NOT rolcreatedb AND NOT rolbypassrls AND NOT rolreplication AND NOT rolinherit AND NOT EXISTS(SELECT 1 FROM pg_auth_members WHERE member=oid) THEN 1 ELSE 0 END FROM pg_roles WHERE rolname=current_user";
  if((int)$pdo->query($sql)->fetchColumn()!==1)throw new RuntimeException('unsafe database role');
  // Probe exact runtime surface without modifying data.
  $probe="SELECT CASE WHEN has_function_privilege(current_user,'events_core.runtime_qr_preview(uuid,uuid,text)','EXECUTE') AND has_function_privilege(current_user,'events_core.runtime_qr_admit(uuid,uuid,text,integer,text)','EXECUTE') AND NOT has_function_privilege(current_user,'events_core.admit_group(uuid,uuid,uuid,uuid,integer,text,text)','EXECUTE') AND NOT has_table_privilege(current_user,'events_core.users','SELECT,INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER') THEN 1 ELSE 0 END";
  if((int)$pdo->query($probe)->fetchColumn()!==1)throw new RuntimeException('unsafe or incomplete schema');
  return $pdo;
 }
 public static function run(string $path,string $public):never {
  if(PHP_SAPI!=='cli-server'||getenv('SOKNA_HTTP_PDO_QA')!=='YES'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'||($_SERVER['SERVER_ADDR']??'127.0.0.1')!=='127.0.0.1')throw new RuntimeException('lab only');
  $c=self::config($path,$public);
  if(($_SERVER['HTTP_HOST']??'')!==substr($c['origin'],7))throw new RuntimeException('host mismatch');
  $pdo=self::connect($c);$db=new PgGateway($pdo);$crypto=new TicketCrypto(base64_decode($c['ticket_key'],true),$c['key_version']);
  (new Web(new Runtime($db,$crypto,$c['dummy_hash']),$db,new PgQrGateway($pdo),$c['origin'],$c['session_dir'],true))->serve();
 }
}
