<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO;use PDOException;use RuntimeException;
require_once __DIR__.'/EventMedia.php';
/** Independent private-stage appearance candidate. Uses the existing immutable JPEG store. */
interface BrandAppearanceGateway {
 public function read(string $actor):array;
 public function published():array;
 public function file(string $id):?array;
 public function save(string $actor,array $values,?array $asset):array;
}
final class PgBrandAppearanceGateway implements BrandAppearanceGateway {
 public function __construct(private PDO $pdo){}
 private function call(string $sql,array $args):?array {$s=$this->pdo->prepare($sql);$s->execute($args);$v=json_decode((string)($s->fetchColumn()??'null'),true,12,JSON_THROW_ON_ERROR);if($v!==null&&!is_array($v))throw new RuntimeException('invalid response');return $v;}
 public function read(string $actor):array{return $this->call('SELECT events_core.runtime_brand_settings_read(?)',[$actor])??throw new RuntimeException('missing brand');}
 public function published():array{return $this->call('SELECT events_core.runtime_brand_settings_public()',[])??throw new RuntimeException('missing brand');}
 public function file(string $id):?array{return $this->call('SELECT events_core.runtime_brand_logo_file(?)',[$id]);}
 public function save(string $actor,array $v,?array $asset):array{return $this->call('SELECT events_core.runtime_brand_settings_save(?,?,?,?,?,?,?,?,?,?,?,?,?)',[$actor,$v['revision'],$v['display_name'],$v['product_name'],$v['palette'],$v['phone'],$v['email'],$v['logo_action'],$asset['id']??null,$asset['bytes']??null,$asset['sha256']??null,$asset['width']??null,$asset['height']??null])??throw new RuntimeException('missing brand');}
}
final class BrandAppearance {
 public const MAX_JSON=EventMedia::MAX_JSON+4096;
 public function __construct(private BrandAppearanceGateway $db,private string $root){}
 private static function uuid(mixed $v):bool{return is_string($v)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v)===1;}
 private static function name(mixed $v):string{
  if(!is_string($v)||!preg_match('//u',$v)||preg_match('/[\x00-\x1f\x7f]/',$v))throw new RuntimeException('invalid name');$v=trim($v);$n=preg_match_all('/./us',$v);if($n<1||$n>120)throw new RuntimeException('invalid name');return $v;
 }
 public function available(string $actor):bool{try{$this->db->read($actor);return true;}catch(PDOException $e){if($e->getCode()==='42501')return false;throw $e;}}
 public function published():array{return $this->db->published();}
 public function request(string $actor,string $op,array $b):array{
  if(!self::uuid($actor))throw new RuntimeException('invalid actor');
  if($op==='read'&&$b===[])return $this->db->read($actor);
  $keys=['revision','display_name','product_name','palette','phone','email','logo_action','image'];
  if($op!=='save'||count($b)!==count($keys)||array_diff($keys,array_keys($b))||!is_int($b['revision'])||$b['revision']<1||$b['revision']>=2147483647)throw new RuntimeException('invalid operation');
  $b['display_name']=self::name($b['display_name']);$b['product_name']=self::name($b['product_name']);
  if(!in_array($b['palette'],['teal','navy','plum','charcoal'],true)||!is_string($b['phone'])||($b['phone']!==''&&!preg_match('/^\+?[0-9]{7,15}$/D',$b['phone']))||!is_string($b['email'])||strlen($b['email'])>120||($b['email']!==''&&(!preg_match('/^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/D',$b['email'])||!filter_var($b['email'],FILTER_VALIDATE_EMAIL)))||!in_array($b['logo_action'],['keep','remove','replace'],true)||($b['logo_action']==='replace'?!is_string($b['image']):$b['image']!==null))throw new RuntimeException('invalid settings');
  // Check permission and version before decoding/writing any image. SQL repeats the check under lock.
  $current=$this->db->read($actor);if(($current['revision']??null)!==$b['revision'])throw new BrandAppearanceConflict('stale profile');
  $asset=null;
  if($b['logo_action']==='replace'){
   $d=EventMedia::derivative($b['image']);$hex=bin2hex(random_bytes(16));$id=substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-8'.substr($hex,17,3).'-'.substr($hex,20,12);
   $path=$this->root.DIRECTORY_SEPARATOR.$id.'.jpg';$mask=umask(0077);try{$f=@fopen($path,'xb');}finally{umask($mask);}if($f===false)throw new RuntimeException('storage unavailable');
   try{if(fwrite($f,$d['body'])!==strlen($d['body'])||!fflush($f)||!fsync($f))throw new RuntimeException('image write failed');}finally{fclose($f);}
   // As with event media, do not delete on an uncertain DB commit; maintenance owns detached files.
   $asset=['id'=>$id,'bytes'=>strlen($d['body']),'sha256'=>$d['sha256'],'width'=>$d['width'],'height'=>$d['height']];
  }
  unset($b['image']);return $this->db->save($actor,$b,$asset);
 }
 public function image(mixed $id):?string{
  if(!self::uuid($id))return null;$d=$this->db->file($id);if(!$d||($d['key']??null)!==$id.'.jpg'||!is_int($d['bytes']??null)||$d['bytes']<1||$d['bytes']>1048576||!is_string($d['sha256']??null))return null;
  $path=$this->root.DIRECTORY_SEPARATOR.$d['key'];if(is_link($path)||!is_file($path))return null;$bytes=@file_get_contents($path,false,null,0,1048577);return is_string($bytes)&&strlen($bytes)===$d['bytes']&&hash_equals($d['sha256'],hash('sha256',$bytes))?$bytes:null;
 }
}
final class BrandAppearanceConflict extends RuntimeException {}
