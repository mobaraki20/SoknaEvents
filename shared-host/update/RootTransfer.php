<?php
declare(strict_types=1);
namespace SoknaEvents\Update;
use RuntimeException;
/** Embedded in a normal signed V2 control slot by the existing offline factory.
 * No private signer on host; no public upload of arbitrary PHP; exact old files only.
 * The sole commit point is the atomic replacement of control-state.json. */
final class RootTransfer {
 private const OLD_ANCHOR='22957f2c39540b2ba34805891c445ef0df29b9383be1d0b22bdcd97555a7c11e';
 private const OLD_EMERGENCY=['b331baf746120743a19b56dd09672b9fefb056a9d7561d8f8190eb219a46ad5b','ccfd76bd2645aec3789be2d7a19ba66f375d10dbcbb2a79ecc0d555321a9883b'];
 private const OLD_GATEWAY='014e6fc31cdff8cbe13acf089391d9d94fda4fec63096685753b105f7d5485c0';
 private const OLD_EMERGENCY_WEB=['74a390907ec66608e852ff4b38789e70a9fabadb45b162f1d71d040d37c1e1df','c9233d5e278fabd6f2ed87a96934f289bf4b7e70c5f9a1700272fe50eda784ba'];
 private const OLD_UPDATE='bbc40b4a661e9726bccf90afc0ffaad6cc0cfbefe50a4735ce71afccd8b57673';
 private static function fail():never{throw new RuntimeException('root transfer unavailable');}
 private static function read(string $p,int $max=2097152,int $forbidden=0077):string{clearstatcache(true,$p);if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&$forbidden)!==0||filesize($p)>$max)self::fail();$v=file_get_contents($p,false,null,0,$max+1);if(!is_string($v)||strlen($v)>$max)self::fail();return $v;}
 private static function json(string $s):array{$x=json_decode($s,true,16,JSON_THROW_ON_ERROR);if(!is_array($x))self::fail();return $x;}
 private static function syncDir(string $p):void{$d=@fopen($p,'r');if($d){@fsync($d);fclose($d);}}
 private static function put(string $p,string $bytes,int $mode,bool $replace=false):void{
  $dir=dirname($p);if(realpath($dir)!==$dir||is_link($dir)||!is_writable($dir)||is_link($p)||(!$replace&&file_exists($p)))self::fail();
  $tmp=$dir.'/.root-transfer-'.bin2hex(random_bytes(16));$old=umask(0077);try{$f=fopen($tmp,'xb');}finally{umask($old);}if(!$f)self::fail();
  try{try{for($i=0,$n=strlen($bytes);$i<$n;){$w=fwrite($f,substr($bytes,$i));if(!$w)self::fail();$i+=$w;}if(!fflush($f)||!fsync($f)||!chmod($tmp,$mode))self::fail();}finally{fclose($f);}
   if(is_link($p)||(!$replace&&file_exists($p))||!rename($tmp,$p))self::fail();self::syncDir($dir);
  }finally{if(is_file($tmp)&&!is_link($tmp))unlink($tmp);}
 }
 private static function replace(string $p,string $bytes,int $mode,array $old):void{
  $current=self::read($p,2097152,$mode===0600?0077:0022);if((fileperms($p)&0777)!==$mode||fileowner($p)!==fileowner(dirname($p)))self::fail();
  if(!hash_equals(hash('sha256',$bytes),hash('sha256',$current))){if(!in_array(hash('sha256',$current),$old,true))self::fail();self::put($p,$bytes,$mode,true);}
  if(self::read($p,2097152,$mode===0600?0077:0022)!==$bytes||(fileperms($p)&0777)!==$mode)self::fail();
  if(function_exists('opcache_invalidate')&&((bool)ini_get('opcache.enable'))&&(PHP_SAPI!=='cli'||(bool)ini_get('opcache.enable_cli'))&&!opcache_invalidate($p,true))self::fail();
 }
 private static function payload(string $root):array{
  // The factory embeds a data-only literal; all bytes are covered by V2 and a
  // second domain-separated transfer signature verified against installed trust.
  $p=__SOKNA_ROOT_TRANSFER_PAYLOAD__;
  $raw=base64_decode($p['manifest'],true);$sig=base64_decode($p['signature'],true);$pk=base64_decode(trim(self::read($root.'/release-trust.pub',256)),true);
  if(!is_string($raw)||!is_string($sig)||!is_string($pk)||strlen($pk)!==32||strlen($sig)!==64||!sodium_crypto_sign_verify_detached($sig,"SOKNA-CONTROL-ROOT-TRANSFER-V3\0".$raw,$pk))self::fail();
  $m=self::json($raw);$names=['Dispatch.php','FixedGate.php','MigrationJournal.php','Slots.php','anchor-v2.php','anchor-v2-transition.php','anchor-v3.php','baseline.json','selector.php','emergency.php','emergency-web.php','routine-update.php','update.php'];$keys=array_keys($m['files']??[]);sort($keys);sort($names);if($keys!==$names||($m['format']??null)!=='sokna-events-root-transfer-v3'||($m['product']??null)!=='sokna-events')self::fail();
  $files=[];foreach($m['files'] as $name=>$r){$b=base64_decode($p['files'][$name]??'',true);if(!is_string($b)||strlen($b)!==($r['bytes']??null)||hash('sha256',$b)!==($r['sha256']??null))self::fail();if(str_ends_with($name,'.php'))token_get_all($b,TOKEN_PARSE);$files[$name]=$b;}
  if(hash('sha256',$files['anchor-v2.php'])!==self::OLD_ANCHOR||hash('sha256',$files['baseline.json'])!==$m['baseline'])self::fail();return [$m,$files+['transfer.json'=>$raw,'transfer.sig'=>$sig]];
 }
 private static function prepare(string $root,string $web,array $files):void{
  $targets=[[$root.'/control/ControlAnchor.php',$files['selector.php'],0600,[self::OLD_ANCHOR]],[$root.'/control/EmergencyExport.php',$files['emergency.php'],0600,self::OLD_EMERGENCY],[$web.'/emergency.php',$files['emergency-web.php'],0644,self::OLD_EMERGENCY_WEB],[$web.'/routine-update.php',$files['routine-update.php'],0644,[self::OLD_GATEWAY]],[$web.'/update.php',$files['update.php'],0644,[self::OLD_UPDATE]]];
  foreach($targets as [$p,$b,$mode,$old]){ $v=self::read($p,2097152,$mode===0600?0077:0022);if((fileperms($p)&0777)!==$mode||fileowner($p)!==fileowner(dirname($p))||!is_writable(dirname($p))||!in_array(hash('sha256',$v),[...$old,hash('sha256',$b)],true))self::fail(); }
  $dir=$root.'/control-root-v3';if(file_exists($dir)||is_link($dir)){
   if(!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir||(fileperms($dir)&0077)!==0)self::fail();
   if(self::read($dir.'/transfer.json',65536)!==$files['transfer.json']){
    // Only an abandoned, fully signed stage BEFORE selector installation can
    // be retired. Never replace the committed or precommit selector's payload.
    if(hash_file('sha256',$root.'/control/ControlAnchor.php')!==self::OLD_ANCHOR)self::fail();
    $oldRaw=self::read($dir.'/transfer.json',65536);$oldSig=self::read($dir.'/transfer.sig',64);$pk=base64_decode(trim(self::read($root.'/release-trust.pub',256)),true);$old=self::json($oldRaw);$new=self::json($files['transfer.json']);
    if(!is_string($pk)||strlen($pk)!==32||strlen($oldSig)!==64||!sodium_crypto_sign_verify_detached($oldSig,"SOKNA-CONTROL-ROOT-TRANSFER-V3\0".$oldRaw,$pk)||($old['installation']??null)!==$new['installation']||!is_int($old['sequence']??null)||$old['sequence']>=$new['sequence'])self::fail();
    if(!rename($dir,$root.'/.root-transfer-abandoned-'.bin2hex(random_bytes(16))))self::fail();self::syncDir($root);
   }
  }
  if(!file_exists($dir)&&!is_link($dir)){
   $temp=$root.'/.root-transfer-'.bin2hex(random_bytes(16));if(!mkdir($temp,0700))self::fail();
   try{foreach($files as $n=>$b)self::put($temp.'/'.$n,$b,0600);if(!rename($temp,$dir))self::fail();self::syncDir($root);}finally{if(is_dir($temp)){foreach(array_keys($files) as $n)if(is_file($temp.'/'.$n))unlink($temp.'/'.$n);rmdir($temp);}}
  }
  if(!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir||(fileperms($dir)&0077)!==0)self::fail();foreach($files as $n=>$b)if(self::read($dir.'/'.$n)!==$b)self::fail();
  // Selector first: its V2-compatible anchor allows only status and transfer
  // after prepare. A crash during remaining publications is a resumable V2
  // state; all replacement files remain compatible with both generations.
  foreach($targets as [$p,$b,$mode,$old])self::replace($p,$b,$mode,$old);
 }
 public static function run(string $root,string $action,?string $archive):array{
  if($archive!==null||!in_array($action,['root-transfer-prepare','root-transfer-commit'],true)||($_SERVER['REQUEST_METHOD']??null)!=='POST'||!function_exists('sokna_root')||\sokna_root()!==$root||!function_exists('sokna_route'))self::fail();
  [$origin,$prefix]=\sokna_route();$web=dirname($_SERVER['SCRIPT_FILENAME']??'');$doc=realpath($_SERVER['DOCUMENT_ROOT']??'');if(!$doc||realpath($web)!==$web||$web!==$doc.$prefix||($_SERVER['SCRIPT_NAME']??'')!==$prefix.'/update.php'||($_SERVER['HTTP_ORIGIN']??null)!==$origin||!is_dir($web)||is_link($web)||(fileperms($web)&0022)!==0)self::fail();
  $lock=Slots::runtimeLock($root,true);try{
   [$m,$files]=self::payload($root);$a=new ControlAnchor($root);$s=$a->state();$cfg=self::json(self::read($root.'/config.json',1048576));$app=(new Slots($root))->state();$dir=$a->activeDir();
   if($dir!==__DIR__||$s['format']!==2||$s['phase']!=='ready'||$s['sequence']!==$m['sequence']||$s['high_water']!==$s['sequence']||$s['previous']!==$m['predecessor']||$app['phase']!=='ready'||$app['candidate']!==null||$app['schema']!==$m['schema']||$app['current']!==$m['release']||($cfg['schema']??null)!==$m['schema']||($cfg['origin']??null)!==$origin||($cfg['prefix']??null)!==$prefix||!hash_equals($m['installation'],hash_hmac('sha256','sokna-control-installation-v2',$cfg['rate']))||CumulativeRun::pending($root)||(new MigrationJournal($root))->state()!==null)self::fail();
   $health=(new FixedGate($root))->status();if(($health['current_files_verified']??null)!==true)self::fail();$core=(new Slots($root))->activeCore();require_once $core.'/TransactionCore.php';require_once $core.'/Installer.php';require_once $core.'/BackupWorker.php';[$p]=\SoknaEvents\Install\Installer::installedConnection($cfg,$core.'/schema.sql');
   $guard=['app'=>hash('sha256',json_encode([$app['current'],$app['schema'],$app['sequence'],$app['high_water'],$cfg['db']],JSON_THROW_ON_ERROR)),'db'=>MigrationJournal::fingerprint($p)];if($guard!==$s['guard'])self::fail();
   self::prepare($root,$web,$files);if($action==='root-transfer-prepare')return $health+['root_transfer_prepared'=>true];
   // Re-capture under the real exclusive writer lock; earlier V2 prepare may
   // predate new valid transactions. Verify original sidecar and exact bytes.
   $r=\SoknaEvents\Recovery\BackupWorker::recoveryPoint($p,$root,$cfg)['receipt'];$n=$r['name'];if(!preg_match('/^sokna-recovery-[a-f0-9]{32}\.skb$/D',$n)||($r['schema']??null)!==$app['schema']||($r['verified']??null)!==true)self::fail();$backup=$root.'/backups/'.$n;$receipt=self::json(self::read($backup.'.json',16384));clearstatcache(true,$backup);if($receipt!==$r||!is_file($backup)||is_link($backup)||realpath($backup)!==$backup||(fileperms($backup)&0077)!==0||filesize($backup)!==$r['bytes']||hash_file('sha256',$backup)!==$r['sha256'])self::fail();
   if(MigrationJournal::fingerprint($p)!==$guard['db']||(new Slots($root))->state()!==$app||$a->state()!==$s)self::fail();
   $next=['format'=>3,'active'=>$m['baseline'],'previous'=>null,'sequence'=>$s['sequence'],'high_water'=>$s['high_water'],'phase'=>'ready','candidate'=>null,'guard'=>$guard,'recovery'=>['name'=>$n,'sha256'=>$r['sha256']]];
   self::put($root.'/control-state.json',json_encode($next,JSON_THROW_ON_ERROR),0600,true);
   // Old V2 run() must not continue after committing format3. The next fresh
   // request reads the new selector and confirms status; no secret in redirect.
   header('Location: update.php',true,303);exit;
  }finally{fclose($lock);}
 }
}
