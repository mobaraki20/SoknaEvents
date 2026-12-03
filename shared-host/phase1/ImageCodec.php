<?php
declare(strict_types=1);
namespace SoknaEvents\SharedHost;
use RuntimeException;
final class ImageCodec {
 public const MAX_INPUT=4194304;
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
}
