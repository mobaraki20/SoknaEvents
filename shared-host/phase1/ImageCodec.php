<?php
declare(strict_types=1);
namespace SoknaEvents\SharedHost;
use RuntimeException;
final class ImageCodec {
 public const MAX_INPUT=4194304;
 private static function orientation(string $raw,int $type):int{
  if($type!==IMAGETYPE_JPEG||!function_exists('exif_read_data'))return 1;
  $stream=fopen('php://memory','w+b');if($stream===false)return 1;
  try{if(fwrite($stream,$raw)!==strlen($raw)||!rewind($stream))return 1;$d=@exif_read_data($stream,'IFD0',true,false);$o=$d['IFD0']['Orientation']??1;return is_int($o)&&$o>=1&&$o<=8?$o:1;}finally{fclose($stream);}
 }
 private static function orient(\GdImage $image,int $o):\GdImage{
  if(in_array($o,[2,5,7],true)&&!imageflip($image,IMG_FLIP_HORIZONTAL))throw new RuntimeException('image orientation');
  if($o===4&&!imageflip($image,IMG_FLIP_VERTICAL))throw new RuntimeException('image orientation');
  $angle=match($o){3=>180,5,8=>90,6,7=>-90,default=>0};
  if($angle===0)return $image;$rotated=imagerotate($image,$angle,0xffffff);if($rotated===false)throw new RuntimeException('image orientation');return $rotated;
 }
 private static function encode(\GdImage $image,int $quality):string{
  ob_start();try{$ok=imagejpeg($image,null,$quality);$bytes=ob_get_contents();}finally{ob_end_clean();}
  if(!$ok||!is_string($bytes)||strlen($bytes)<1)throw new RuntimeException('image output');return $bytes;
 }
 // A bounded, on-demand derivative of an already authorized and hash-verified JPEG.
 // No second stored asset, extra backup inventory or public cache that outlives publication.
 public static function thumbnail(string $raw):string{
  if(!extension_loaded('gd'))return $raw;
  $info=@getimagesizefromstring($raw);
  if($info===false||$info[2]!==IMAGETYPE_JPEG||$info[0]<1||$info[1]<1||max($info[0],$info[1])>1600||strlen($raw)>1048576)throw new RuntimeException('image derivative');
  if(max($info[0],$info[1])<=640)return $raw;
  $source=@imagecreatefromstring($raw);if($source===false)throw new RuntimeException('image decode');
  $scale=640/max($info[0],$info[1]);$w=max(1,(int)floor($info[0]*$scale));$h=max(1,(int)floor($info[1]*$scale));
  $image=imagecreatetruecolor($w,$h);if(!$image||!imagecopyresampled($image,$source,0,0,0,0,$w,$h,$info[0],$info[1]))throw new RuntimeException('image resize');
  return self::encode($image,80);
 }
 public static function derivative(string $encoded):array {
  if(!extension_loaded('gd'))throw new RuntimeException('image processing unavailable');
  if(strlen($encoded)>5592408)throw new RuntimeException('image size');
  $raw=base64_decode($encoded,true);if($raw===false||strlen($raw)>self::MAX_INPUT||base64_encode($raw)!==$encoded)throw new RuntimeException('image encoding');
  $info=@getimagesizefromstring($raw);if($info===false||!in_array($info[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG],true)||$info[0]<1||$info[1]<1||$info[0]>4096||$info[1]>4096||$info[0]*$info[1]>10000000)throw new RuntimeException('image format or dimensions');
  $source=@imagecreatefromstring($raw);if($source===false||imagesx($source)!==$info[0]||imagesy($source)!==$info[1])throw new RuntimeException('image decode');
  $scale=min(1,1600/max($info[0],$info[1]));$w=max(1,(int)floor($info[0]*$scale));$h=max(1,(int)floor($info[1]*$scale));
  $image=imagecreatetruecolor($w,$h);imagefill($image,0,0,imagecolorallocate($image,255,255,255));
  if(!imagecopyresampled($image,$source,0,0,0,0,$w,$h,$info[0],$info[1]))throw new RuntimeException('image resize');
  unset($source);$image=self::orient($image,self::orientation($raw,$info[2]));unset($raw);
  // Preserve the established 85 quality on ordinary images. Only adapt when the byte ceiling requires it.
  for($pass=0;$pass<3;$pass++){
   foreach([85,80,75,70] as $quality){$bytes=self::encode($image,$quality);if(strlen($bytes)<=1048576)return ['body'=>$bytes,'width'=>imagesx($image),'height'=>imagesy($image),'sha256'=>hash('sha256',$bytes)];unset($bytes);}
   if($pass<2){$w=max(1,(int)floor(imagesx($image)*0.85));$h=max(1,(int)floor(imagesy($image)*0.85));$next=imagecreatetruecolor($w,$h);if(!$next||!imagecopyresampled($next,$image,0,0,0,0,$w,$h,imagesx($image),imagesy($image)))throw new RuntimeException('image resize');$image=$next;}
  }
  throw new RuntimeException('image output size');
 }
}
