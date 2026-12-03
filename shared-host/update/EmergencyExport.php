<?php
declare(strict_types=1);
namespace SoknaEvents\Update;
use RuntimeException;use Throwable;
require_once __DIR__.'/Slots.php';require_once __DIR__.'/MigrationJournal.php';
/** Fixed read-only rescue: no connection to the business DB, no active core or engine required. */
final class EmergencyExport {
 private static function read(string $path,int $limit=65536):array{
  if(!is_file($path)||is_link($path)||realpath($path)!==$path||(fileperms($path)&0077)!==0||filesize($path)>$limit)throw new RuntimeException('recovery unavailable');
  $d=json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR);if(!is_array($d))throw new RuntimeException('recovery unavailable');return $d;
 }
 public static function export(string $root,string $password):array{
  $lock=Slots::runtimeLock($root,true);$work=null;
  try{
   $s=(new Slots($root))->state();$j=(new MigrationJournal($root))->state();$pin=$j['recovery']??$s['recovery'];
   if(!is_array($pin)||!preg_match('/^sokna-recovery-[a-f0-9]{32}\.skb$/D',$pin['name']??'')||!preg_match('/^[a-f0-9]{64}$/D',$pin['sha256']??''))throw new RuntimeException('recovery unavailable');
   $store=$root.'/backups';$path=$store.'/'.$pin['name'];$r=self::read($path.'.json');$v=self::read($root.'/backup-vault.json',1024);
   if(($r['name']??null)!==$pin['name']||($r['kind']??null)!=='recovery'||($r['verified']??null)!==true||($r['sha256']??null)!==$pin['sha256']||!is_file($path)||is_link($path)||(fileperms($path)&0077)!==0||filesize($path)!==($r['bytes']??null)||hash_file('sha256',$path)!==$pin['sha256'])throw new RuntimeException('recovery unavailable');
   if(!is_string($v['password']??null)||!preg_match('/^[a-f0-9]{64}$/D',$v['password'])||($v['id']??null)!==hash('sha256',$v['password'])||($r['vault_id']??null)!==$v['id'])throw new RuntimeException('recovery unavailable');
   $hash=$r['schema']??null;if(!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash)||!is_string($r['release']??null))throw new RuntimeException('recovery unavailable');
   $schema=self::read($store.'/schema-'.$hash.'.json',1048576)['schema']??null;if(!is_string($schema)||hash('sha256',$schema)!==$hash)throw new RuntimeException('recovery unavailable');
   $rescue=$root.'/rescue';require_once $rescue.'/TicketKeyring.php';require_once $rescue.'/Maintenance.php';
   \SoknaEvents\Recovery\maintenance_secure_backup_validate_passphrase($password);
   $work=\SoknaEvents\Recovery\Maintenance::workspace($store);$plain=$work.'/payload.zip';$export=$work.'/recovery.skb';$verify=$work.'/verify.zip';
   \SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($path,$plain,$v['password']);
   \SoknaEvents\Recovery\BusinessSnapshot::inspect($plain,$schema,$r['release']);
   \SoknaEvents\Recovery\maintenance_secure_backup_encrypt_file($plain,$export,$password);
   \SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($export,$verify,$password);
   if(hash_file('sha256',$plain)!==hash_file('sha256',$verify))throw new RuntimeException('recovery unavailable');
   unlink($plain);unlink($verify);
   return ['path'=>$export,'work'=>$work,'name'=>'sokna-recovery-export-'.bin2hex(random_bytes(16)).'.skb','schema'=>$hash,'sha256'=>hash_file('sha256',$export),'bytes'=>filesize($export)];
  }catch(Throwable $e){if($work!==null)\SoknaEvents\Recovery\Maintenance::clean($work);throw $e;}
  finally{flock($lock,LOCK_UN);fclose($lock);}
 }
}
