<?php
declare(strict_types=1);
namespace SoknaEvents\Recovery;
use PDO;use RuntimeException;use Throwable;
require_once __DIR__.'/BusinessSnapshot.php';
/** The sole installed runtime boundary. Lock file must never be replaced by an updater. */
final class Maintenance {
 public static function privateDir(string $p):void{
  if(realpath($p)!==$p||is_link($p)||!is_dir($p)||(fileperms($p)&0077)!==0||!is_writable($p))throw new RuntimeException('private workspace required');
 }
 public static function lock(string $root,bool $exclusive){
  self::privateDir($root);$p=$root.'/runtime.lock';if(is_link($p))throw new RuntimeException('maintenance_busy');
  $mask=umask(0077);try{$f=@fopen($p,'c+b');}finally{umask($mask);}
  if(!$f||!flock($f,($exclusive?LOCK_EX:LOCK_SH)|LOCK_NB)){if($f)fclose($f);throw new RuntimeException('maintenance_busy');}
  if((fileperms($p)&0077)!==0){fclose($f);throw new RuntimeException('maintenance_busy');}return $f;
 }
 public static function workspace(string $root):string{
  self::privateDir($root);$p=$root.'/work-'.bin2hex(random_bytes(16));if(!mkdir($p,0700))throw new RuntimeException('private workspace required');return $p;
 }
 public static function clean(string $work):void{
  self::privateDir($work);if(!preg_match('/^work-[a-f0-9]{32}$/D',basename($work)))throw new RuntimeException('private workspace required');
  foreach(scandir($work) as $n)if($n!=='.'&&$n!=='..'){if(!is_file($work.'/'.$n)||is_link($work.'/'.$n))throw new RuntimeException('unexpected workspace entry');unlink($work.'/'.$n);}rmdir($work);
 }
 public static function writePrivate(string $path,array $data,bool $replace=false):void{
  $tmp=$path.'.'.bin2hex(random_bytes(12));$mask=umask(0077);try{$f=fopen($tmp,'xb');}finally{umask($mask);}
  try{try{maintenance_secure_backup_write_all($f,json_encode($data,JSON_THROW_ON_ERROR));if(!fflush($f)||!fsync($f))throw new RuntimeException('receipt write');}finally{fclose($f);}
   if(is_link($path)||(!$replace&&file_exists($path))||!rename($tmp,$path))throw new RuntimeException('receipt write');
  }finally{if(is_file($tmp))unlink($tmp);}
 }
 /** Caller holds exclusive runtime lock and has reauthenticated the installation manager. */
 public static function capture(PDO $p,string $root,array $cfg,string $password,string $kind='manual',?string $vaultId=null,?callable $workspaceReady=null):array{
  if(!in_array($kind,['manual','automatic','recovery'],true)||($kind!=='manual'?!is_string($vaultId):$vaultId!==null)||($workspaceReady!==null&&$kind!=='automatic'))throw new RuntimeException('invalid backup kind');
  maintenance_secure_backup_validate_passphrase($password);
  $store=$root.'/backups';self::privateDir($store);$work=self::workspace($store);
  try{
   // Record automatic capture ownership before writing any sensitive scratch bytes.
   if($workspaceReady!==null)$workspaceReady($work);
   $schema=file_get_contents(__DIR__.'/schema.sql');
   if(!is_string($schema)||!hash_equals($cfg['schema'],hash('sha256',$schema)))throw new RuntimeException('schema mismatch');
   // Keep the exact historical schema separately; emergency export never loads a broken core.
   $schemaPath=$store.'/schema-'.$cfg['schema'].'.json';
   if(!file_exists($schemaPath)&&!is_link($schemaPath))self::writePrivate($schemaPath,['schema'=>$schema]);
   if(!is_file($schemaPath)||is_link($schemaPath)||(fileperms($schemaPath)&0077)!==0||filesize($schemaPath)>1048576||json_decode(file_get_contents($schemaPath),true,8,JSON_THROW_ON_ERROR)!==['schema'=>$schema])throw new RuntimeException('schema archive');
   $installer=\SoknaEvents\Install\Installer::class;$identity=defined($installer.'::PRODUCT_VERSION')&&defined($installer.'::BUILD_ID')?['product_version'=>constant($installer.'::PRODUCT_VERSION'),'build_id'=>constant($installer.'::BUILD_ID')]:null;
   $result=BusinessSnapshot::capture($p,$root.'/media',$cfg['keys'],$schema,$cfg['release'],$work,$password,$identity);
   $name=($kind==='recovery'?'sokna-recovery-':'sokna-backup-').bin2hex(random_bytes(16)).'.skb';$dest=$store.'/'.$name;
   if(file_exists($dest)||!rename($result['path'],$dest))throw new RuntimeException('archive publish');
   $receipt=['name'=>$name,'created_at'=>time(),'bytes'=>$result['bytes'],'sha256'=>$result['sha256'],'verified'=>true,'kind'=>$kind,'schema'=>$cfg['schema'],'release'=>$cfg['release'],'vault_id'=>$vaultId,'modified_at'=>filemtime($dest),'offsite_confirmed'=>false];
   // Archive without receipt is quarantined logically; never advertised as good.
   self::writePrivate($dest.'.json',$receipt);
   return ['path'=>$dest,'receipt'=>$receipt];
  }finally{self::clean($work);}
 }
}
