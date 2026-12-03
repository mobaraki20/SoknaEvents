<?php
declare(strict_types=1);
// Isolated CI: no production release signing key, no live database.
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('GITHUB_ACTIONS')!=='true')throw new RuntimeException('CI only');
require __DIR__.'/Slots.php';
use SoknaEvents\Update\Slots;
function check(string $n,bool $ok):void{if(!$ok)throw new RuntimeException($n);echo "PASS $n\n";}
function put(string $p,string $v):void{file_put_contents($p,$v);chmod($p,0600);}
$root=realpath($argv[1]);$phase=$argv[2]??'';
if(!$root||!is_dir($root))throw new RuntimeException('fixture');
if($phase==='prepare'){
 chmod($root,0700);chmod($root.'/core',0700);mkdir($root.'/releases',0700);
 $key=sodium_crypto_sign_keypair();$sk=sodium_crypto_sign_secretkey($key);put($root.'/release-trust.pub',base64_encode(sodium_crypto_sign_publickey($key)));
 require $root.'/core/TransactionCore.php';require $root.'/core/Installer.php';require $root.'/core/BackupWorker.php';
 $i=new \SoknaEvents\Install\Installer($root);$cfg=$i->readPrivate('config.json');$schema=$cfg['schema'];
 $slots=new Slots($root);$slots->initialize($schema);
 $files=[];$manifest=['format'=>Slots::FORMAT,'product'=>'sokna-events','from'=>'baseline','release'=>'qa-core-two','sequence'=>1,'schema'=>$schema,'mode'=>'code-only','files'=>[]];
 foreach(Slots::CORE_FILES as $n){$v=file_get_contents($root.'/core/'.$n);if($n==='PortableWeb.php')$v.="\n// signed QA core update marker\n";$files['core/'.$n]=$v;$manifest['files'][$n]=['bytes'=>strlen($v),'sha256'=>hash('sha256',$v)];}
 $raw=json_encode($manifest,JSON_THROW_ON_ERROR);$files=['manifest.json'=>$raw,'manifest.sig'=>sodium_crypto_sign_detached($raw,$sk)]+$files;sodium_memzero($sk);
 $zip=$root.'/qa-code-update.zip';$z=new ZipArchive();if($z->open($zip,ZipArchive::CREATE|ZipArchive::EXCL)!==true)throw new RuntimeException('zip');
 foreach($files as $n=>$v){$z->addFromString($n,$v);$z->setCompressionName($n,ZipArchive::CM_STORE);$z->setExternalAttributesName($n,ZipArchive::OPSYS_UNIX,0100600<<16);}$z->close();chmod($zip,0600);
 $lock=\SoknaEvents\Recovery\Maintenance::lock($root,true);
 try{
  $slots->stage($zip);check('real signed core staged without replacing installed core',$slots->activeCore()===$root.'/core');
  $p=$i::connect($cfg['db']);$r=\SoknaEvents\Recovery\BackupWorker::recoveryPoint($p,$root,$cfg);
  $slots->beginProbe($r['receipt']);
  check('pre-update actual encrypted recovery point and receipt durable',is_file($r['path'])&&$r['receipt']['kind']==='recovery'&&$slots->state()['recovery']['sha256']===hash_file('sha256',$r['path']));
 }finally{flock($lock,LOCK_UN);fclose($lock);}
}elseif($phase==='probe'){
 $slots=new Slots($root);$dir=$slots->probeCore();
 // The candidate is loaded only in this fresh process, not into the running baseline.
 require $dir.'/TransactionCore.php';require $dir.'/Installer.php';require $dir.'/PortableWeb.php';require $dir.'/BackupWorker.php';
 $lock=\SoknaEvents\Recovery\Maintenance::lock($root,true);
 try{
  $i=new \SoknaEvents\Install\Installer($root);$cfg=$i->readPrivate('config.json');
  $p=$i::connect($cfg['db']);$core=new \SoknaEvents\SharedHost\TransactionCore($p);
  $p->exec('SET TRANSACTION READ ONLY');$p->beginTransaction();
  try{
   $brand=$core->publishedBrand();$events=$core->publishedEvents();
   $ok=isset($brand['display_name'])&&is_array($events)&&(int)$p->query('SELECT COUNT(*) FROM users')->fetchColumn()>=1&&(int)$p->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn()===25;
   $p->rollBack();
  }finally{if($p->inTransaction())$p->rollBack();}
  $slots->completeProbe(fn($path)=>$path===$dir&&$ok);
  check('separate read-only candidate probe publishes real core',$slots->activeCore()===$dir&&$slots->state()['previous']==='baseline');
 }finally{flock($lock,LOCK_UN);fclose($lock);}
}elseif($phase==='rollback'){
 // No application classes required: independent control can undo broken code.
 $slots=new Slots($root);
 $v=$slots->activeCore();put($v.'/PortableWeb.php','<?php // simulated corrupt candidate');
 try{$slots->activeCore();throw new LogicException('corrupt accepted');}catch(RuntimeException){check('corrupted current blocked before loading PHP',true);}
 $slots->rollback();check('independent verified rollback returns exact baseline',$slots->activeCore()===$root.'/core');
 $state=$slots->state();check('recovery point and monotonic high-water retained',$state['high_water']===1&&is_file($root.'/backups/'.$state['recovery']['name']));
}else throw new RuntimeException('unknown QA step');
