<?php
declare(strict_types=1);
require __DIR__.'/Slots.php';
use SoknaEvents\Update\Slots;
if(PHP_SAPI!=='cli')throw new RuntimeException('CLI only');
function check(string $s,bool $ok):void{if(!$ok)throw new RuntimeException($s);echo "PASS $s\n";}
function reject(callable $f,string $s):void{try{$f();}catch(Throwable){check($s,true);return;}throw new RuntimeException($s);}
function put(string $p,string $v):void{file_put_contents($p,$v);chmod($p,0600);}
$root=sys_get_temp_dir().'/sokna-slot-qa-'.bin2hex(random_bytes(10));mkdir($root,0700);foreach(['core','releases','backups'] as $d)mkdir($root.'/'.$d,0700);
$key=sodium_crypto_sign_keypair();$sk=sodium_crypto_sign_secretkey($key);put($root.'/release-trust.pub',base64_encode(sodium_crypto_sign_publickey($key)));
$files=[];foreach(Slots::CORE_FILES as $n){$files[$n]=$n==='schema.sql'?"CREATE TABLE qa(id INT);\n":"<?php\n// synthetic baseline $n\n";put($root.'/core/'.$n,$files[$n]);}
$schema=hash('sha256',$files['schema.sql']);$slots=new Slots($root);$slots->initialize($schema);
check('fixed baseline is the only initial active slot',$slots->activeCore()===$root.'/core');
function fixturePackage(string $root,array $files,string $schema,string $sk,string $from,string $release,int $seq,?callable $edit=null,?callable $zipEdit=null):string{
 $m=['format'=>Slots::FORMAT,'product'=>'sokna-events','from'=>$from,'release'=>$release,'sequence'=>$seq,'schema'=>$schema,'mode'=>'code-only','files'=>[]];
 foreach($files as $n=>$v)$m['files'][$n]=['bytes'=>strlen($v),'sha256'=>hash('sha256',$v)];
 if($edit)$edit($m);$raw=json_encode($m,JSON_THROW_ON_ERROR);$path=$root.'/'.bin2hex(random_bytes(12)).'.zip';$z=new ZipArchive();$z->open($path,ZipArchive::CREATE|ZipArchive::EXCL);
 foreach(['manifest.json'=>$raw,'manifest.sig'=>sodium_crypto_sign_detached($raw,$sk)]+array_combine(array_map(fn($n)=>'core/'.$n,array_keys($files)),array_values($files)) as $n=>$v){$z->addFromString($n,$v);$z->setCompressionName($n,ZipArchive::CM_STORE);$z->setExternalAttributesName($n,ZipArchive::OPSYS_UNIX,0100600<<16);}
 if($zipEdit)$zipEdit($z);$z->close();return $path;
}
$foreign=sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
reject(fn()=>$slots->stage(fixturePackage($root,$files,$schema,$foreign,'baseline','foreign',1)),'wrong signer rejected');
reject(fn()=>$slots->stage(fixturePackage($root,$files,$schema,$sk,'other','wrong-source',1)),'wrong source rejected');
reject(fn()=>$slots->stage(fixturePackage($root,$files,$schema,$sk,'baseline','migration',1,fn(&$m)=>$m['mode']='migration')),'DDL package rejected');
reject(fn()=>$slots->stage(fixturePackage($root,$files,$schema,$sk,'baseline','bad-schema',1,fn(&$m)=>$m['schema']=str_repeat('a',64))),'different schema rejected');
reject(fn()=>$slots->stage(fixturePackage($root,$files,$schema,$sk,'baseline','extra',1,null,fn($z)=>$z->addFromString('../escape.php','x'))),'extra or traversal entry rejected');
reject(fn()=>$slots->stage(fixturePackage($root,$files,$schema,$sk,'baseline','link',1,null,fn($z)=>$z->setExternalAttributesName('core/Installer.php',ZipArchive::OPSYS_UNIX,0120777<<16))),'symlink entry rejected');
$bad=$files;$bad['PortableWeb.php']="<?php function invalid( {";
reject(fn()=>$slots->stage(fixturePackage($root,$bad,$schema,$sk,'baseline','syntax',1)),'signed but invalid PHP rejected');
$modified=$files;$modified['PortableWeb.php'].="// release one\n";
$z=fixturePackage($root,$modified,$schema,$sk,'baseline','release-one',1);
$slots->stage($z);
check('stage leaves active code and baseline bytes unchanged',$slots->activeCore()===$root.'/core'&&file_get_contents($root.'/core/PortableWeb.php')===$files['PortableWeb.php']);
reject(fn()=>$slots->beginProbe(['name'=>'sokna-recovery-'.str_repeat('a',32).'.skb','sha256'=>str_repeat('a',64),'verified'=>true]),'probe blocked without verified recovery receipt');
// Test-only receipt fixture. Real SKB1 capture is tested in a separate DB suite.
$name='sokna-recovery-'.str_repeat('a',32).'.skb';put($root.'/backups/'.$name,'synthetic receipt boundary');
$r=['name'=>$name,'sha256'=>hash_file('sha256',$root.'/backups/'.$name),'verified'=>true];put($root.'/backups/'.$name.'.json',json_encode($r));
$slots->beginProbe($r);
reject(fn()=>$slots->activeCore(),'application blocked during candidate probe');
reject(fn()=>$slots->completeProbe(fn($p)=>false),'failed health does not publish');
check('failed health preserves original and journal',$slots->state()['current']==='baseline'&&$slots->state()['phase']==='probing');
$slots->rollback();check('rollback interrupted probe restores baseline',$slots->activeCore()===$root.'/core');
reject(fn()=>$slots->stage($z),'replay rejected by monotonic sequence even after rollback');
$slots->stage(fixturePackage($root,$modified,$schema,$sk,'baseline','release-two',2));$slots->beginProbe($r);
$slots->completeProbe(fn($path)=>file_get_contents($path.'/PortableWeb.php')===$modified['PortableWeb.php']);
check('successful probe publishes atomic current and previous',$slots->activeCore()===$root.'/releases/release-two/core'&&$slots->state()['previous']==='baseline');
mkdir($root.'/releases/unknown',0700);put($root.'/releases/release-two/core/PortableWeb.php','<?php // corrupt');
reject(fn()=>$slots->activeCore(),'corrupt current fails closed, no unknown fallback');
$beforePolicyRollback=$slots->state();put($root.'/ticket-sms-policy.json',json_encode(['format'=>1,'provider_sha256'=>str_repeat('a',64),'enabled'=>false]));
try{$slots->rollback();throw new RuntimeException('unsafe policy rollback allowed');}catch(RuntimeException $e){if($e->getMessage()!=='ticket sms policy rollback incompatible')throw $e;}
check('legacy target cannot bypass explicit ticket SMS opt-out and state is unchanged',$slots->state()===$beforePolicyRollback&&is_file($root.'/ticket-sms-policy.json'));
// Synthetic fixture only: absence of a policy and a non-active SMS envelope permit historical code rollback.
unlink($root.'/ticket-sms-policy.json');put($root.'/providers.json',json_encode(['format'=>1,'version'=>1,'sms'=>['enabled'=>true,'credentials'=>[]],'payment'=>null]));
try{$slots->rollback();throw new RuntimeException('unsafe active provider rollback allowed');}catch(RuntimeException $e){if($e->getMessage()!=='ticket sms policy rollback incompatible')throw $e;}
check('active legacy SMS cannot bypass policy on rollback',$slots->state()===$beforePolicyRollback);
put($root.'/providers.json',json_encode(['format'=>1,'version'=>1,'sms'=>['enabled'=>false,'credentials'=>[]],'payment'=>null]));
$slots->rollback();check('explicit code rollback uses verified previous',$slots->activeCore()===$root.'/core'&&$slots->state()['high_water']===2);
reject(fn()=>$slots->stage(fixturePackage($root,$modified,$schema,$sk,'baseline','older',1)),'older signed package cannot downgrade');
echo "SIGNED_CODE_SLOT_QA_PASS; NOT INSTALLABLE\n";
