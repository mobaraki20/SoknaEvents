<?php
declare(strict_types=1);
// Candidate bootstrap. Private directory is prepared using hosting File Manager.
ini_set('display_errors','0');
function sokna_root():string{
 $doc=realpath($_SERVER['DOCUMENT_ROOT']??'');$web=realpath(__DIR__);
 if(!$doc||!$web)throw new RuntimeException('document_root');
 $root=dirname($doc).'/sokna-events-private';
 // Optional path override: edit this PHP file in hosting File Manager, never expose credentials here.
 $override=__DIR__.'/private-location.php';if(is_file($override))$root=require $override;
 if(!is_string($root)||realpath($root)!==$root||$root===$doc||str_starts_with($root,$doc.'/')||$root===$web||str_starts_with($root,$web.'/')||str_starts_with($doc,$root.'/')||(fileperms($root)&0077)!==0)throw new RuntimeException('private_root');
 return $root;
}
function sokna_route():array{
 if(($_SERVER['HTTPS']??'')!=='on')throw new RuntimeException('https_required');
 $host=$_SERVER['HTTP_HOST']??'';if(!preg_match('/^[a-z0-9.-]+(?::[0-9]{1,5})?$/D',$host))throw new RuntimeException('host');
 $script=$_SERVER['SCRIPT_NAME']??'';$prefix=dirname($script);if($prefix==='/')$prefix='';
 if(!preg_match('~^(?:/[a-zA-Z0-9_-]+)*$~D',$prefix))throw new RuntimeException('prefix');
 return ['https://'.$host,$prefix];
}
function sokna_load(string $root,?string $core=null):\SoknaEvents\Install\Installer{
 $core??=sokna_core($root);
 require_once $core.'/TransactionCore.php';
 require_once $core.'/Installer.php';
 return new \SoknaEvents\Install\Installer($root);
}

function sokna_has_control(string $root):bool{
 foreach(['control','release-state.json','baseline-components.json','release-trust.pub','releases','engine','rescue'] as $name){$p=$root.'/'.$name;if(file_exists($p)||is_link($p))return true;}
 return false;
}
function sokna_fixed(string $root,string $name):string{
 if(!in_array($name,['Slots.php','Dispatch.php','FixedGate.php','EmergencyExport.php'],true))throw new RuntimeException('control unavailable');
 $dir=$root.'/control';$p=$dir.'/'.$name;clearstatcache(true);
 if(!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir||!is_file($p)||is_link($p)||realpath($p)!==$p)throw new RuntimeException('control unavailable');
 return $p;
}
function sokna_core(string $root):string{
 if(!sokna_has_control($root))return $root.'/core'; // legacy QA package without updater
 require_once sokna_fixed($root,'Slots.php');return (new \SoknaEvents\Update\Slots($root))->activeCore();
}
