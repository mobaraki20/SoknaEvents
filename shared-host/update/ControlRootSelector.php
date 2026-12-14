<?php
declare(strict_types=1);
// Published only by an authenticated, installation-bound, signed V2 transfer.
// A single atomic control-state format change commits the new contract.
(static function():void{
 $root=dirname(__DIR__);$dir=$root.'/control-root-v3';
 $read=static function(string $p,int $max):string{clearstatcache(true,$p);if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>$max)throw new RuntimeException('control unavailable');$v=file_get_contents($p,false,null,0,$max+1);if(!is_string($v)||strlen($v)>$max)throw new RuntimeException('control unavailable');return $v;};
 if(!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir||(fileperms($dir)&0077)!==0)throw new RuntimeException('control unavailable');
 $pk=base64_decode(trim($read($root.'/release-trust.pub',256)),true);$raw=$read($dir.'/transfer.json',65536);$sig=$read($dir.'/transfer.sig',64);
 if(!is_string($pk)||strlen($pk)!==32||strlen($sig)!==64||!sodium_crypto_sign_verify_detached($sig,"SOKNA-CONTROL-ROOT-TRANSFER-V3\0".$raw,$pk))throw new RuntimeException('control unavailable');
 $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);$cfg=json_decode($read($root.'/config.json',1048576),true,16,JSON_THROW_ON_ERROR);$s=json_decode($read($root.'/control-state.json',65536),true,16,JSON_THROW_ON_ERROR);
 if(($m['format']??null)!=='sokna-events-root-transfer-v3'||($m['product']??null)!=='sokna-events'||!is_int($m['sequence']??null)||$m['sequence']<1||!is_string($cfg['rate']??null)||!preg_match('/^[a-f0-9]{64}$/D',$cfg['rate'])||!hash_equals($m['installation'],hash_hmac('sha256','sokna-control-installation-v2',$cfg['rate'])))throw new RuntimeException('control unavailable');
 $checked=static function(string $name)use($dir,$m,$read):string{$r=$m['files'][$name]??null;if(!is_array($r)||!is_int($r['bytes']??null)||$r['bytes']<1||$r['bytes']>2097152)throw new RuntimeException('control unavailable');$v=$read($dir.'/'.$name,$r['bytes']);if(strlen($v)!==$r['bytes']||hash('sha256',$v)!==$r['sha256'])throw new RuntimeException('control unavailable');return $dir.'/'.$name;};
 if(hash_file('sha256',__FILE__)!==hash_file('sha256',$checked('selector.php')))throw new RuntimeException('control unavailable');
 if(($s['format']??null)===2){require_once $checked('anchor-v2-transition.php');return;}
 if(($s['format']??null)!==3||!is_int($s['high_water']??null)||$s['high_water']<$m['sequence']||!is_int($s['sequence']??null)||$s['sequence']<$m['sequence']||hash_file('sha256',$checked('baseline.json'))!==$m['baseline'])throw new RuntimeException('control unavailable');
 define('SOKNA_V3_TRANSFER_SEQUENCE',$m['sequence']);require_once $checked('anchor-v3.php');
})();
