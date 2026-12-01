<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO; use RuntimeException;
/** Immutable, private-root JPEG derivatives. The database links only completed files. */
final class EventMedia {
 public const MAX_INPUT=4194304;
 public const MAX_JSON=5592704;
 public function __construct(private PDO $pdo,private string $root) {}
 private static function uuid(mixed $v):bool {return is_string($v)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v)===1;}
 private static function fields(array $b,array $k):bool {return count($b)===count($k)&&!array_diff($k,array_keys($b));}
 private function call(string $sql,array $args):?array {$s=$this->pdo->prepare($sql);$s->execute($args);return json_decode((string)($s->fetchColumn()??'null'),true,32,JSON_THROW_ON_ERROR);}
 public function list(string $actor,string $event):array {if(!self::uuid($event))throw new RuntimeException('invalid event');return $this->call('SELECT events_core.runtime_manage_media(?,?)',[$actor,$event])??throw new RuntimeException('unavailable');}
 public function published():array {$rows=$this->call('SELECT events_core.runtime_public_media()',[])??[];if(count($rows)>1800)throw new RuntimeException('media list limit');return ['images'=>$rows];}
 public static function derivative(string $encoded):array {
  if(!extension_loaded('gd'))throw new RuntimeException('image processing unavailable');
  if(strlen($encoded)>5592408)throw new RuntimeException('image size');
  $raw=base64_decode($encoded,true);if($raw===false||strlen($raw)>self::MAX_INPUT||base64_encode($raw)!==$encoded)throw new RuntimeException('image encoding');
  $info=@getimagesizefromstring($raw);if($info===false||!in_array($info[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG],true)||$info[0]<1||$info[1]<1||$info[0]>4096||$info[1]>4096||$info[0]*$info[1]>10000000)throw new RuntimeException('image format or dimensions');
  $source=@imagecreatefromstring($raw);if($source===false||imagesx($source)!==$info[0]||imagesy($source)!==$info[1])throw new RuntimeException('image decode');
  $scale=min(1,1600/max($info[0],$info[1]));$w=max(1,(int)floor($info[0]*$scale));$h=max(1,(int)floor($info[1]*$scale));
  $image=imagecreatetruecolor($w,$h);imagefill($image,0,0,imagecolorallocate($image,255,255,255));
  if(!imagecopyresampled($image,$source,0,0,0,0,$w,$h,$info[0],$info[1]))throw new RuntimeException('image resize');
  ob_start();try{$ok=imagejpeg($image,null,85);$bytes=ob_get_contents();}finally{ob_end_clean();}
  if(!$ok||!is_string($bytes)||strlen($bytes)<1||strlen($bytes)>1048576)throw new RuntimeException('image output size');
  return ['body'=>$bytes,'width'=>$w,'height'=>$h,'sha256'=>hash('sha256',$bytes)];
 }
 public function request(string $actor,string $op,array $b):array {
  if(!self::uuid($actor)||!self::uuid($b['event']??null))throw new RuntimeException('invalid media request');
  if($op==='list'&&self::fields($b,['event']))return $this->list($actor,$b['event']);
  if(!is_int($b['version']??null)||$b['version']<1||$b['version']>=2147483647)throw new RuntimeException('invalid version');
  if($op==='remove'&&self::fields($b,['event','version','asset'])&&self::uuid($b['asset']))return $this->call('SELECT events_core.runtime_change_media(?,?,?,?,?,NULL,NULL,NULL,NULL)',[$actor,$b['event'],$b['version'],'remove',$b['asset']])??throw new RuntimeException('unavailable');
  if($op!=='upload'||!self::fields($b,['event','version','role','image'])||!in_array($b['role'],['cover','gallery'],true)||!is_string($b['image']))throw new RuntimeException('invalid media request');
  $current=$this->list($actor,$b['event']);if($current['version']!==$b['version']||!in_array($current['status'],['draft','scheduled'],true))throw new RuntimeException('stale version');
  if($b['role']==='gallery'&&count(array_filter($current['images'],fn($v)=>$v['role']==='gallery'))>=8)throw new RuntimeException('gallery limit');
  $d=self::derivative($b['image']);$hex=bin2hex(random_bytes(16));$id=substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-8'.substr($hex,17,3).'-'.substr($hex,20,12);
  $path=$this->root.DIRECTORY_SEPARATOR.$id.'.jpg';$mask=umask(0077);try{$f=@fopen($path,'xb');}finally{umask($mask);}
  if($f===false)throw new RuntimeException('image storage unavailable');
  try{if(fwrite($f,$d['body'])!==strlen($d['body'])||!fflush($f)||!fsync($f))throw new RuntimeException('image write failed');}finally{fclose($f);}
  // Never delete after an uncertain DB commit; detached objects remain for backup/maintenance.
  return $this->call('SELECT events_core.runtime_change_media(?,?,?,?,?,?,?,?,?)',[$actor,$b['event'],$b['version'],$b['role'],$id,strlen($d['body']),$d['sha256'],$d['width'],$d['height']])??throw new RuntimeException('unavailable');
 }
 public function image(?string $actor,mixed $id):?string {
  if(!self::uuid($id))return null;$d=$this->call('SELECT events_core.runtime_media_file(?,?)',[$actor,$id]);if(!$d||($d['key']??null)!==$id.'.jpg'||!is_int($d['bytes']??null)||$d['bytes']<1||$d['bytes']>1048576||!is_string($d['sha256']??null))return null;
  $path=$this->root.DIRECTORY_SEPARATOR.$d['key'];if(is_link($path)||!is_file($path))return null;
  $bytes=@file_get_contents($path,false,null,0,1048577);return is_string($bytes)&&strlen($bytes)===$d['bytes']&&hash_equals($d['sha256'],hash('sha256',$bytes))?$bytes:null;
 }
}
