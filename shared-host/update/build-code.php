<?php
declare(strict_types=1);
// Offline factory only. No signing key goes into a deployed package.
if(PHP_SAPI!=='cli'||!in_array($argc,[7,8],true))throw new RuntimeException('usage: source-core from release sequence secret-key-file output-zip');
require __DIR__.'/Slots.php';
use SoknaEvents\Update\Slots;
[$script,$source,$from,$release,$sequence,$keyPath,$output]=$argv;
if(realpath($source)!==$source||!is_dir($source)||!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D',$from)||!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D',$release)||$from===$release||$release==='baseline'||!ctype_digit($sequence)||(int)$sequence<1||(int)$sequence>2147483647||is_link($keyPath)||!is_file($keyPath)||(fileperms($keyPath)&0077)!==0||filesize($keyPath)!==SODIUM_CRYPTO_SIGN_SECRETKEYBYTES||file_exists($output)||is_link($output))throw new RuntimeException('factory inputs');
$actual=array_values(array_diff(scandir($source),['.','..']));$expected=Slots::coreCatalog($actual);
$m=['format'=>Slots::FORMAT,'product'=>'sokna-events','from'=>$from,'release'=>$release,'sequence'=>(int)$sequence,'schema'=>hash_file('sha256',$source.'/schema.sql'),'mode'=>'code-only','files'=>[]];
$size=0;foreach($expected as $n){$p=$source.'/'.$n;if(!is_file($p)||is_link($p)||realpath($p)!==$p)throw new RuntimeException('source file');$bytes=filesize($p);$size+=$bytes;if($bytes<1||$size>Slots::MAX_BYTES)throw new RuntimeException('size');if(str_ends_with($n,'.php'))token_get_all(file_get_contents($p),TOKEN_PARSE);$m['files'][$n]=['bytes'=>$bytes,'sha256'=>hash_file('sha256',$p)];}
// Legacy target controls require the historical manifest shape. The signed Installer.php
// still contains the product identity, but the control must be upgraded before using new metadata.
$identity=Slots::coreIdentity($source);if($identity['product_version']!==null&&getenv('SOKNA_LEGACY_UPDATE_MANIFEST')!=='1')$m+=$identity;
$componentRoot=getenv('SOKNA_COMPONENT_ROOT');$componentPaths=[];
if($componentRoot!==false&&$componentRoot!==''){
 if(realpath($componentRoot)!==$componentRoot)throw new RuntimeException('component root');
 $m['components']=[];
 foreach(['ui'=>Slots::UI_FILES,'engine'=>Slots::ENGINE_FILES] as $kind=>$names){
  $dir=$componentRoot.'/'.$kind;$actual=array_values(array_diff(scandir($dir),['.','..']));sort($actual);sort($names);if($actual!==$names)throw new RuntimeException('component catalog');
  foreach($names as $n){$p=$dir.'/'.$n;if(!is_file($p)||is_link($p)||realpath($p)!==$p)throw new RuntimeException('component file');$bytes=filesize($p);$size+=$bytes;if($bytes<1||$size>Slots::MAX_BYTES)throw new RuntimeException('size');if(str_ends_with($n,'.php'))token_get_all(file_get_contents($p),TOKEN_PARSE);$m['components'][$kind][$n]=['bytes'=>$bytes,'sha256'=>hash_file('sha256',$p)];$componentPaths[$kind.'/'.$n]=$p;}
 }
}
$sk=file_get_contents($keyPath);try{
 if($argc===8){$plan=file_get_contents($argv[7]);$d=json_decode($plan,true,16,JSON_THROW_ON_ERROR);if(($d['to']??null)!==$m['schema'])throw new RuntimeException('migration target');$m['mode']='migration';$m['source_schema']=$d['from'];$m['plan']=$plan;$m['plan_sig']=base64_encode(sodium_crypto_sign_detached($plan,$sk));}
 $raw=json_encode($m,JSON_THROW_ON_ERROR);$sig=sodium_crypto_sign_detached($raw,$sk);
}finally{sodium_memzero($sk);}
$tmp=$output.'.'.bin2hex(random_bytes(12));$old=umask(0077);try{
 $z=new ZipArchive();if($z->open($tmp,ZipArchive::CREATE|ZipArchive::EXCL)!==true)throw new RuntimeException('archive');
 foreach(['manifest.json'=>$raw,'manifest.sig'=>$sig] as $n=>$v){$z->addFromString($n,$v);$z->setCompressionName($n,ZipArchive::CM_STORE);$z->setExternalAttributesName($n,ZipArchive::OPSYS_UNIX,0100600<<16);}
 foreach($expected as $n){$z->addFile($source.'/'.$n,'core/'.$n);$z->setCompressionName('core/'.$n,ZipArchive::CM_STORE);$z->setExternalAttributesName('core/'.$n,ZipArchive::OPSYS_UNIX,0100600<<16);}
 foreach($componentPaths as $n=>$p){$z->addFile($p,$n);$z->setCompressionName($n,ZipArchive::CM_STORE);$z->setExternalAttributesName($n,ZipArchive::OPSYS_UNIX,0100600<<16);}
 if(!$z->close())throw new RuntimeException('archive close');
 $z=new ZipArchive();if($z->open($tmp,ZipArchive::RDONLY)!==true)throw new RuntimeException('readback');
 try{if($z->numFiles!==count($expected)+count($componentPaths)+2||$z->getFromName('manifest.json')!==$raw||$z->getFromName('manifest.sig')!==$sig)throw new RuntimeException('readback');foreach($m['files'] as $n=>$r){$v=$z->getFromName('core/'.$n);if(strlen($v)!==$r['bytes']||hash('sha256',$v)!==$r['sha256'])throw new RuntimeException('readback');}foreach($m['components']??[] as $kind=>$catalog)foreach($catalog as $n=>$r){$v=$z->getFromName($kind.'/'.$n);if(!is_string($v)||strlen($v)!==$r['bytes']||hash('sha256',$v)!==$r['sha256'])throw new RuntimeException('component readback');}}finally{$z->close();}
 if(file_exists($output)||is_link($output)||!rename($tmp,$output))throw new RuntimeException('publish');
 echo "SHA256 ".hash_file('sha256',$output)."\n";
}finally{umask($old);if(is_file($tmp))unlink($tmp);}
