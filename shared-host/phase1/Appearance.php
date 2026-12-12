<?php
declare(strict_types=1);
namespace SoknaEvents\SharedHost;
use PDO;use RuntimeException;use SoknaEvents\VisualSnapshot;
trait Appearance {
 private static function mediaRoot(string $root):string{
  if(realpath($root)!==$root||!is_dir($root)||is_link($root)||!is_writable($root)||(fileperms($root)&0077)!==0)throw new RuntimeException('private media root unavailable');
  return $root;
 }
 private function writeImage(string $root,string $encoded):array{
  $root=self::mediaRoot($root);$d=ImageCodec::derivative($encoded);$id=self::uuid();$path=$root.DIRECTORY_SEPARATOR.$id.'.jpg';
  $mask=umask(0077);try{$f=@fopen($path,'xb');}finally{umask($mask);}
  if($f===false)throw new RuntimeException('image storage unavailable');
  try{if(fwrite($f,$d['body'])!==strlen($d['body'])||!fflush($f)||!fsync($f))throw new RuntimeException('image write failed');}finally{fclose($f);}
  // File is immutable and never deleted on ambiguous database commit.
  return ['id'=>$id,'bytes'=>strlen($d['body']),'sha256'=>$d['sha256'],'width'=>$d['width'],'height'=>$d['height']];
 }
 private function insertAsset(string $org,array $a):void{
  $this->q("INSERT INTO media_assets(id,org_id,storage_key,mime,bytes,sha256,width,height,status,access_class,created_at) VALUES(?,?,?,'image/jpeg',?,?,?,?,'ready','public_derivative',?)",[$a['id'],$org,$a['id'].'.jpg',$a['bytes'],$a['sha256'],$a['width'],$a['height'],$this->moment()]);
 }
 private function assetDescriptor(string $org,string $id):?array{
  $a=$this->row("SELECT id,storage_key,bytes,sha256 FROM media_assets WHERE id=? AND org_id=? AND status='ready' AND access_class='public_derivative' AND mime='image/jpeg'",[$id,$org]);
  if(!$a||$a['storage_key']!==$id.'.jpg'||!preg_match('/^[a-f0-9]{64}$/D',$a['sha256'])||(int)$a['bytes']<1||(int)$a['bytes']>1048576)return null;
  return ['id'=>$id,'key'=>$a['storage_key'],'bytes'=>(int)$a['bytes'],'sha256'=>$a['sha256']];
 }
 private function readImage(string $root,array $a):?string{
  $root=self::mediaRoot($root);$path=$root.DIRECTORY_SEPARATOR.$a['key'];
  if($a['key']!==$a['id'].'.jpg'||is_link($path)||!is_file($path)||realpath($path)!==$path)return null;
  $raw=@file_get_contents($path,false,null,0,1048577);
  return is_string($raw)&&strlen($raw)===$a['bytes']&&hash_equals($a['sha256'],hash('sha256',$raw))?$raw:null;
 }
 private function activeBrand(string $org,bool $lock=false):array{
  $b=$this->row('SELECT b.* FROM active_brands a JOIN brand_profiles b ON b.id=a.brand_profile_id AND b.org_id=a.org_id WHERE a.org_id=?'.($lock?' FOR UPDATE':''),[$org]);
  if(!$b)throw new RuntimeException('profile unavailable');return $b;
 }
 private function visualDescriptor(array $b):array{
  $profile=json_decode($b['profile_json'],true,32,JSON_THROW_ON_ERROR);
  $p=$profile['appearance']['palette']??'teal';$palette=in_array($p,['teal','navy','plum','charcoal'],true)?$p:'teal';
  $logo=$b['organizer_logo_id']??null;
  return ['revision'=>(int)$b['revision'],'display_name'=>$b['display_name'],'product_name'=>$b['product_name'],'palette'=>$palette,
   'logo'=>$logo===null?null:($this->assetDescriptor($b['org_id'],$logo)??['unavailable'=>true])];
 }
 private function settings(array $b):array{
  $d=$this->visualDescriptor($b);$a=json_decode($b['profile_json'],true,32,JSON_THROW_ON_ERROR)['appearance']??[];
  $phone=is_string($a['phone']??null)&&preg_match('/^\+?[0-9]{7,15}$/D',$a['phone'])?$a['phone']:'';
  $email=is_string($a['email']??null)&&strlen($a['email'])<=120&&filter_var($a['email'],FILTER_VALIDATE_EMAIL)?$a['email']:'';
  return ['revision'=>$d['revision'],'display_name'=>$d['display_name'],'product_name'=>$d['product_name'],'palette'=>$d['palette'],'phone'=>$phone,'email'=>$email,'logo_id'=>$d['logo']['id']??null];
 }
 private const DEFAULT_TICKET_TEMPLATE="سلام {{first_name}} {{last_name}} عزیز\n\nثبت‌نام شما برای {{event_title}} با موفقیت انجام شد.\nتعداد نفرات: {{quantity}}\nتاریخ: {{date_fa}} | ساعت: {{time_fa}}\nمکان: {{venue}}\nکد رزرو: {{booking_code}}\nبلیت اختصاصی: {{ticket_url}}\nلطفاً هنگام ورود بلیت خود را به همراه داشته باشید.";
 private static function validTicketTemplate(mixed $v):bool{
  if(!is_string($v)||strlen($v)>6400||preg_match('//u',$v)!==1||!preg_match('/\A.{1,1600}\z/us',$v)||preg_match('/[\x00-\x09\x0b-\x1f\x7f\x{061c}\x{200e}\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u',$v)||substr_count($v,'{{ticket_url}}')!==1)return false;
  $rest=preg_replace('/\{\{(?:first_name|last_name|event_title|quantity|date_fa|time_fa|venue|booking_code|ticket_url)\}\}/','',$v);
  return !str_contains($rest,'{{')&&!str_contains($rest,'}}');
 }
 private function ticketTemplate(array $brand):string{
  $profile=json_decode($brand['profile_json'],true,32,JSON_THROW_ON_ERROR);
  $v=$profile['ticket_template']??self::DEFAULT_TICKET_TEMPLATE;
  if(!self::validTicketTemplate($v))throw new RuntimeException('invalid ticket template');
  return $v;
 }
 public function saveTicketTemplate(string $actor,string $epoch,array $b):array{
  self::fields($b,['revision','template']);$revision=$b['revision'];$template=$b['template'];
  if(!is_int($revision)||$revision<1||$revision>=2147483647||!self::validTicketTemplate($template))throw new RuntimeException('invalid ticket template');
  return $this->atomic(function()use($actor,$epoch,$revision,$template){
   $u=$this->globalActor($actor,$epoch,'brand.manage');$old=$this->activeBrand($u['org_id'],true);
   if((int)$old['revision']!==$revision)throw new RuntimeException('stale profile');
   $previous=$this->ticketTemplate($old);if($previous===$template)return ['revision'=>$revision,'template'=>$template];
   $profile=json_decode($old['profile_json'],false,32,JSON_THROW_ON_ERROR);if(!is_object($profile))throw new RuntimeException('unsupported appearance');
   $profile->ticket_template=$template;$id=self::uuid();$next=$revision+1;
   $this->q('INSERT INTO brand_profiles(id,org_id,revision,display_name,product_name,profile_json,created_at,organizer_logo_id) VALUES(?,?,?,?,?,?,?,?)',[$id,$u['org_id'],$next,$old['display_name'],$old['product_name'],json_encode($profile,JSON_THROW_ON_ERROR),$this->moment(),$old['organizer_logo_id']]);
   $this->q('UPDATE active_brands SET brand_profile_id=? WHERE org_id=?',[$id,$u['org_id']]);
   // Only the revision and hashes are audited; never store rendered message or link proof.
   $this->audit(['org_id'=>$u['org_id']],$actor,'brand.ticket_template_changed','brand_profile',$id,self::uuid(),$this->moment(),['revision'=>$next,'before_sha256'=>hash('sha256',$previous),'after_sha256'=>hash('sha256',$template)]);
   return ['revision'=>$next,'template'=>$template];
  });
 }
 public function readBrand(string $actor,string $epoch):array{
  return $this->atomic(function()use($actor,$epoch){$u=$this->globalActor($actor,$epoch,'brand.manage');return $this->settings($this->activeBrand($u['org_id']));});
 }
 public function publishedBrand():array{return $this->settings($this->activeBrand('installation'));}
 public function saveBrand(string $actor,string $epoch,array $b,string $root):array{
  self::fields($b,['revision','display_name','product_name','palette','phone','email','logo_action','image']);
  $v=$b['revision'];$display=$b['display_name'];$product=$b['product_name'];$palette=$b['palette'];$phone=$b['phone'];$email=$b['email'];$op=$b['logo_action'];$image=$b['image'];
  if(!is_int($v)||$v<1||$v>=2147483647||!is_string($display)||!is_string($product)||!self::privateNote(trim($display),120)||!self::privateNote(trim($product),120)||!in_array($palette,['teal','navy','plum','charcoal'],true)||!is_string($phone)||($phone!==''&&!preg_match('/^\+?[0-9]{7,15}$/D',$phone))||!is_string($email)||strlen($email)>120||($email!==''&&(!preg_match('/^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/D',$email)||!filter_var($email,FILTER_VALIDATE_EMAIL)))||!in_array($op,['keep','remove','replace'],true)||($op==='replace'?!is_string($image):$image!==null))throw new RuntimeException('invalid brand');
  $display=trim($display);$product=trim($product);
  // Early authorization before decoding or writing large images, repeated under lock.
  if($this->readBrand($actor,$epoch)['revision']!==$v)throw new RuntimeException('stale profile');
  return $this->atomic(function()use($actor,$epoch,$v,$display,$product,$palette,$phone,$email,$op,$image,$root){
   $u=$this->globalActor($actor,$epoch,'brand.manage');$old=$this->activeBrand($u['org_id'],true);
   if((int)$old['revision']!==$v)throw new RuntimeException('stale profile');$before=$this->settings($old);
   $logo=$op==='remove'?null:$old['organizer_logo_id'];$a=null;
   if($op==='replace'){$a=$this->writeImage($root,$image);$logo=$a['id'];}
   if($display===$before['display_name']&&$product===$before['product_name']&&$palette===$before['palette']&&$phone===$before['phone']&&$email===$before['email']&&$logo===$old['organizer_logo_id'])return $before;
   $profile=json_decode($old['profile_json'],false,32,JSON_THROW_ON_ERROR);
   if(!is_object($profile)||isset($profile->appearance)&&!is_object($profile->appearance))throw new RuntimeException('unsupported appearance');
   $profile->appearance??=new \stdClass();$profile->appearance->palette=$palette;$profile->appearance->phone=$phone;$profile->appearance->email=$email;
   if($a!==null)$this->insertAsset($u['org_id'],$a);
   $id=self::uuid();$revision=(int)$this->q('SELECT MAX(revision) FROM brand_profiles WHERE org_id=?',[$u['org_id']])->fetchColumn()+1;
   $this->q('INSERT INTO brand_profiles(id,org_id,revision,display_name,product_name,profile_json,created_at,organizer_logo_id) VALUES(?,?,?,?,?,?,?,?)',[$id,$u['org_id'],$revision,$display,$product,json_encode($profile,JSON_THROW_ON_ERROR),$this->moment(),$logo]);
   $this->q('UPDATE active_brands SET brand_profile_id=? WHERE org_id=?',[$id,$u['org_id']]);$after=$this->settings($this->activeBrand($u['org_id']));
   $this->auditAdjustment(['org_id'=>$u['org_id']],$actor,'brand.appearance_changed','brand_profile',$id,self::uuid(),$this->moment(),'brand appearance',$before,$after);return $after;
  });
 }
 public function brandImage(string $id,string $root):?string{
  self::id($id);$b=$this->activeBrand('installation');if($b['organizer_logo_id']!==$id)return null;
  $a=$this->assetDescriptor('installation',$id);return $a?$this->readImage($root,$a):null;
 }
 // Display metadata belongs to the event/asset association, not the immutable JPEG.
 // The nullable additive migration is optional until the signed catalog is activated.
 private function mediaDetailsAvailable():bool{
  return (int)$this->q("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='event_media' AND IS_NULLABLE='YES' AND DATA_TYPE='varchar' AND ((COLUMN_NAME='display_text' AND CHARACTER_MAXIMUM_LENGTH=999) OR (COLUMN_NAME='display_frame' AND CHARACTER_MAXIMUM_LENGTH=40))")->fetchColumn()===2;
 }
 private static function mediaDetailsInput(array $d):array{
  self::fields($d,['alt','caption','fit','x','y']);
  foreach(['alt'=>120,'caption'=>180] as $k=>$max){if(!is_string($d[$k])||strlen($d[$k])>720)throw new RuntimeException('invalid media details');$d[$k]=trim($d[$k]);if($d[$k]!==''&&!self::privateNote($d[$k],$max))throw new RuntimeException('invalid media details');}
  if(!in_array($d['fit'],['contain','cover'],true)||!is_int($d['x'])||!is_int($d['y'])||min($d['x'],$d['y'])<0||max($d['x'],$d['y'])>100)throw new RuntimeException('invalid media details');
  // ASCII storage is deliberate: event_media can inherit a legacy database charset.
  $encoded=base64_encode(json_encode(['alt'=>$d['alt'],'caption'=>$d['caption']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
  if(strlen($encoded)>999)throw new RuntimeException('invalid media details');
  return ['details'=>['alt'=>$d['alt'],'caption'=>$d['caption'],'fit'=>$d['fit'],'x'=>$d['x'],'y'=>$d['y']],'display_text'=>$encoded,'display_frame'=>$d['fit'].':'.$d['x'].':'.$d['y']];
 }
 private static function mediaDetailsRow(array $r):array{
  $d=['alt'=>'','caption'=>'','fit'=>'contain','x'=>50,'y'=>50];
  if($r['display_text']!==null){$raw=base64_decode($r['display_text'],true);if($raw===false||base64_encode($raw)!==$r['display_text'])throw new RuntimeException('invalid media details');$t=json_decode($raw,true,8,JSON_THROW_ON_ERROR);if(!is_array($t))throw new RuntimeException('invalid media details');self::fields($t,['alt','caption']);$d=array_replace($d,$t);}
  if($r['display_frame']!==null){if(!preg_match('/^(contain|cover):(0|[1-9][0-9]?|100):(0|[1-9][0-9]?|100)$/D',$r['display_frame'],$m))throw new RuntimeException('invalid media details');$d['fit']=$m[1];$d['x']=(int)$m[2];$d['y']=(int)$m[3];}
  return self::mediaDetailsInput($d)['details'];
 }
 private function eventMediaRows(string $event,string $org):array{
  $metadata=$this->mediaDetailsAvailable();$extra=$metadata?",m.display_text,m.display_frame":"";
  $rows=$this->q("SELECT a.id,m.role,m.sort_order".$extra." FROM event_media m JOIN media_assets a ON a.id=m.asset_id WHERE m.event_id=? AND a.org_id=? AND a.status='ready' AND a.access_class='public_derivative' AND a.mime='image/jpeg' ORDER BY m.role,m.sort_order",[$event,$org])->fetchAll(PDO::FETCH_ASSOC);
  foreach($rows as &$r){$r['sort_order']=(int)$r['sort_order'];if($metadata){$r['details']=self::mediaDetailsRow($r);unset($r['display_text'],$r['display_frame']);}}unset($r);return $rows;
 }
 public function manageMedia(string $actor,string $epoch,string $event):array{
  return $this->atomic(function()use($actor,$epoch,$event){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');$content=$this->row('SELECT visibility FROM event_public_content WHERE event_id=?',[$event]);
   return ['version'=>(int)$ev['version'],'status'=>$ev['status'],'visibility'=>$content['visibility']??null,'images'=>$this->eventMediaRows($event,$ev['org_id'])]+($this->mediaDetailsAvailable()?['details_editable'=>true]:[]);
  });
 }
 public function changeMedia(string $actor,string $epoch,string $event,int $version,string $op,?string $asset,?string $image,string $root,?string $receiptKey=null):array{
  $receiptKey=$this->managementKey($receiptKey);if($version<1||$version>=2147483647||!in_array($op,['cover','gallery','remove'],true)||($op==='remove'?($asset===null||$image!==null):($asset!==null||$image===null)))throw new RuntimeException('invalid media operation');if($asset!==null)self::id($asset);
  return $this->atomic(function()use($actor,$epoch,$event,$version,$op,$asset,$image,$root,$receiptKey){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');
   $prior=$this->managementStart('manage-media',$actor,$receiptKey,$event,$version,[$event,$version,$op,$asset,$image===null?null:hash('sha256',$image)]);if($prior!==null)return $prior;
   if((int)$ev['version']!==$version||!in_array($ev['status'],['draft','scheduled'],true))throw new RuntimeException('stale or immutable event');
   if($op==='remove'){
    if(!$this->assetDescriptor($ev['org_id'],$asset)||$this->q('DELETE FROM event_media WHERE event_id=? AND asset_id=?',[$event,$asset])->rowCount()!==1)throw new RuntimeException('image unavailable');
   }else{
    $pos=0;
    if($op==='gallery'){
     $rows=$this->eventMediaRows($event,$ev['org_id']);$gallery=array_values(array_filter($rows,fn($r)=>$r['role']==='gallery'));if(count($gallery)>=8)throw new RuntimeException('gallery limit');
     $pos=$gallery?max(array_column($gallery,'sort_order'))+1:0;
    }
    $a=$this->writeImage($root,$image);$this->insertAsset($ev['org_id'],$a);
    if($op==='cover')$this->q("DELETE FROM event_media WHERE event_id=? AND role='cover'",[$event]);
    $this->q('INSERT INTO event_media(event_id,asset_id,role,sort_order) VALUES(?,?,?,?)',[$event,$a['id'],$op,$pos]);
   }
   $this->q('UPDATE events SET version=version+1 WHERE id=?',[$event]);$this->audit($ev,$actor,'event.media.'.$op,'event',$event,self::uuid(),$this->moment());
   return $this->managementFinish('manage-media',$actor,$receiptKey,['id'=>$event,'version'=>$version+1]);
  });
 }
 public function updateMediaDetails(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','version','asset','details','receipt_key']);
  $event=self::id($b['event']);$asset=self::id($b['asset']);$version=$b['version'];$key=$b['receipt_key'];
  if(!is_int($version)||$version<1||$version>=2147483647||!is_string($key)||!is_array($b['details']))throw new RuntimeException('invalid media details');
  $key=$this->managementKey($key);$d=self::mediaDetailsInput($b['details']);
  return $this->atomic(function()use($actor,$epoch,$event,$asset,$version,$key,$d){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');
   $prior=$this->managementStart('manage-media',$actor,$key,$event,$version,[$event,$version,'details',$asset,$d['details']]);if($prior!==null)return $prior;
   if((int)$ev['version']!==$version||!in_array($ev['status'],['draft','scheduled'],true))throw new RuntimeException('stale or immutable event');
   if(!$this->mediaDetailsAvailable()||!$this->assetDescriptor($ev['org_id'],$asset)||!$this->row('SELECT asset_id FROM event_media WHERE event_id=? AND asset_id=?',[$event,$asset]))throw new RuntimeException('image unavailable');
   $this->q('UPDATE event_media SET display_text=?,display_frame=? WHERE event_id=? AND asset_id=?',[$d['display_text'],$d['display_frame'],$event,$asset]);
   $this->q('UPDATE events SET version=version+1 WHERE id=?',[$event]);
   $this->audit($ev,$actor,'event.media.details','event',$event,self::uuid(),$this->moment(),['asset'=>$asset,'version'=>$version+1]);
   return $this->managementFinish('manage-media',$actor,$key,['id'=>$event,'version'=>$version+1]);
  });
 }
 // Reuse the existing association table; never rewrite or duplicate the image bytes.
 public function layoutMedia(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','version','cover','gallery','receipt_key']);
  $event=self::id($b['event']);$version=$b['version'];$cover=$b['cover'];$gallery=$b['gallery'];$key=$this->managementKey($b['receipt_key']);
  if(!is_int($version)||$version<1||$version>=2147483647||$key===null||($cover!==null&&!is_string($cover))||!is_array($gallery)||!array_is_list($gallery)||count($gallery)>8)throw new RuntimeException('invalid media layout');
  $ids=$cover===null?$gallery:[$cover,...$gallery];foreach($ids as $id){if(!is_string($id))throw new RuntimeException('invalid media layout');self::id($id);}
  if(count(array_unique($ids))!==count($ids))throw new RuntimeException('invalid media layout');
  return $this->atomic(function()use($actor,$epoch,$event,$version,$cover,$gallery,$ids,$key){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');
   $prior=$this->managementStart('manage-media',$actor,$key,$event,$version,[$event,$version,'layout',$cover,$gallery]);if($prior!==null)return $prior;
   if((int)$ev['version']!==$version||!in_array($ev['status'],['draft','scheduled'],true))throw new RuntimeException('stale or immutable event');
   $rows=$this->eventMediaRows($event,$ev['org_id']);
   $existing=array_column($rows,'id');$requested=$ids;sort($existing,SORT_STRING);sort($requested,SORT_STRING);
   if($existing!==$requested||(int)$this->q('SELECT COUNT(*) FROM event_media WHERE event_id=?',[$event])->fetchColumn()!==count($existing))throw new RuntimeException('invalid media layout');
   foreach($ids as $id)if(!$this->assetDescriptor($ev['org_id'],$id))throw new RuntimeException('image unavailable');
   // The event lock serializes writers. Reinsert only links inside the same transaction:
   // this avoids transient UNIQUE(role,sort_order) conflicts on both supported engines.
   $this->q('DELETE FROM event_media WHERE event_id=?',[$event]);
   if($cover!==null)$this->q('INSERT INTO event_media(event_id,asset_id,role,sort_order) VALUES(?,?,?,0)',[$event,$cover,'cover']);
   foreach($gallery as $i=>$id)$this->q('INSERT INTO event_media(event_id,asset_id,role,sort_order) VALUES(?,?,?,?)',[$event,$id,'gallery',$i]);
   if($this->mediaDetailsAvailable())foreach($rows as $r){$d=self::mediaDetailsInput($r['details']);$this->q('UPDATE event_media SET display_text=?,display_frame=? WHERE event_id=? AND asset_id=?',[$d['display_text'],$d['display_frame'],$event,$r['id']]);}
   $this->q('UPDATE events SET version=version+1 WHERE id=?',[$event]);
   $this->audit($ev,$actor,'event.media.layout','event',$event,self::uuid(),$this->moment(),['cover'=>$cover,'gallery'=>$gallery,'version'=>$version+1]);
   return $this->managementFinish('manage-media',$actor,$key,['id'=>$event,'version'=>$version+1]);
  });
 }
 public function publishedMedia():array{
  $metadata=$this->mediaDetailsAvailable();$extra=$metadata?",m.display_text,m.display_frame":"";
  $rows=$this->q("SELECT c.slug,a.id,m.role,m.sort_order,a.width,a.height".$extra." FROM event_media m JOIN events e ON e.id=m.event_id JOIN event_public_content c ON c.event_id=e.id JOIN media_assets a ON a.id=m.asset_id AND a.org_id=e.org_id WHERE c.visibility='public' AND c.publish_at<=UTC_TIMESTAMP(6) AND e.status IN('scheduled','active') AND e.ends_at>UTC_TIMESTAMP(6) AND a.status='ready' AND a.access_class='public_derivative' AND a.mime='image/jpeg' ORDER BY c.slug,m.role,m.sort_order LIMIT 1801")->fetchAll(PDO::FETCH_ASSOC);
  if(count($rows)>1800)throw new RuntimeException('media list limit');foreach($rows as &$r){$r['sort_order']=(int)$r['sort_order'];$r['width']=(int)$r['width'];$r['height']=(int)$r['height'];if($metadata){$r['details']=self::mediaDetailsRow($r);unset($r['display_text'],$r['display_frame']);}}unset($r);return ['images'=>$rows];
 }
 public function eventImage(?string $actor,?string $epoch,string $id,string $root):?string{
  self::id($id);
  // Public material is visible only while its linked event is published.
  $e=$this->row("SELECT e.org_id FROM event_media m JOIN events e ON e.id=m.event_id JOIN event_public_content c ON c.event_id=e.id WHERE m.asset_id=? AND c.visibility='public' AND c.publish_at<=UTC_TIMESTAMP(6) AND e.status IN('scheduled','active') AND e.ends_at>UTC_TIMESTAMP(6) LIMIT 1",[$id]);
  if($e){$a=$this->assetDescriptor($e['org_id'],$id);return $a?$this->readImage($root,$a):null;}
  if($actor===null||$epoch===null)return null;
  return $this->atomic(function()use($actor,$epoch,$id,$root){
   $u=$this->globalActor($actor,$epoch,'events.manage');
   $ev=$this->row("SELECT e.org_id FROM event_media m JOIN events e ON e.id=m.event_id JOIN event_access a ON a.event_id=e.id WHERE m.asset_id=? AND a.user_id=? AND e.org_id=? LIMIT 1",[$id,$actor,$u['org_id']]);
   if(!$ev)return null;$a=$this->assetDescriptor($ev['org_id'],$id);return $a?$this->readImage($root,$a):null;
  });
 }
}
