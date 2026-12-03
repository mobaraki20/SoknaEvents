<?php
declare(strict_types=1);
namespace SoknaEvents;
use RuntimeException;
final class VisualSnapshot {
 public function __construct(private string $root){}
 private static function uuid(mixed $v):bool{return is_string($v)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v)===1;}
 private static function fields(array $v,array $keys):bool{return count($v)===count($keys)&&!array_diff($keys,array_keys($v));}
 public function decode(mixed $v):array {
  if(!is_array($v)||!self::fields($v,['revision','display_name','product_name','palette','logo'])||!is_int($v['revision'])||$v['revision']<1||!in_array($v['palette'],['teal','navy','plum','charcoal'],true))throw new RuntimeException('invalid visual snapshot');
  foreach(['display_name','product_name'] as $k)if(!is_string($v[$k])||strlen($v[$k])>1024||trim($v[$k])===''||!preg_match('//u',$v[$k])||preg_match('/[\x00-\x1f\x7f]/',$v[$k]))throw new RuntimeException('invalid visual name');
  $logo=$v['logo'];$encoded=null;
  if($logo!==null){
   if(!is_array($logo)||!self::fields($logo,['id','key','bytes','sha256'])||!self::uuid($logo['id'])||$logo['key']!==$logo['id'].'.jpg'||!is_int($logo['bytes'])||$logo['bytes']<1||$logo['bytes']>1048576||!is_string($logo['sha256'])||!preg_match('/^[a-f0-9]{64}$/D',$logo['sha256']))throw new RuntimeException('historical logo unavailable');
   $path=$this->root.DIRECTORY_SEPARATOR.$logo['key'];if(is_link($path)||!is_file($path)||realpath($path)!==$path)throw new RuntimeException('historical logo unavailable');
   $raw=@file_get_contents($path,false,null,0,1048577);if(!is_string($raw)||strlen($raw)!==$logo['bytes']||!hash_equals($logo['sha256'],hash('sha256',$raw)))throw new RuntimeException('historical logo unavailable');
   $info=@getimagesizefromstring($raw);if($info===false||$info[2]!==IMAGETYPE_JPEG||$info[0]<1||$info[1]<1||$info[0]>1600||$info[1]>1600)throw new RuntimeException('historical logo unavailable');$encoded=base64_encode($raw);
  }
  unset($v['logo']);return $v+['logo_jpeg'=>$encoded];
 }
}
