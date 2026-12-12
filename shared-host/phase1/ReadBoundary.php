<?php
declare(strict_types=1);
namespace SoknaEvents\SharedHost;
use PDO;use RuntimeException;use DateTimeImmutable;use DateTimeZone;
trait ReadBoundary {
 private static function iso(?string $v):?string{return $v===null?null:(new DateTimeImmutable($v,new DateTimeZone('UTC')))->format(DATE_ATOM);}
 public function feature(string $actor,string $epoch,string $permission):bool{
  return $this->atomic(function()use($actor,$epoch,$permission){try{$this->globalActor($actor,$epoch,$permission);return true;}catch(RuntimeException $e){if($e->getMessage()==='forbidden')return false;throw $e;}});
 }
 public function scopedEvents(string $actor,string $epoch,string $kind):array{
  $permission=match($kind){'registration'=>'reservations.write','staff'=>'admission.confirm:event','report'=>'reports.read',default=>throw new RuntimeException('invalid list')};
  $max=$kind==='report'?200:500;
  return $this->atomic(function()use($actor,$epoch,$kind,$permission,$max){
   self::id($actor);$u=$this->row('SELECT * FROM users WHERE id=? FOR UPDATE',[$actor]);if(!$u||(int)$u['enabled']!==1||(string)$u['auth_epoch']!==$epoch)throw new RuntimeException('unauthorized');
   $rows=$this->q("SELECT e.id,e.title,e.status,e.registration_status,e.starts_at FROM events e JOIN event_access a ON a.event_id=e.id WHERE a.user_id=? AND e.org_id=? AND EXISTS(SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=? AND rp.permission=?)".($kind==='staff'?" AND e.status IN('scheduled','active')":"")." ORDER BY e.starts_at,e.id LIMIT ".($max+1),[$actor,$u['org_id'],$actor,$permission])->fetchAll(PDO::FETCH_ASSOC);
   if(count($rows)>$max)throw new RuntimeException('event list limit');
   foreach($rows as &$r){if($kind!=='registration')unset($r['registration_status']);if($kind==='staff')$r['starts_at']=self::iso($r['starts_at']);else unset($r['starts_at']);}unset($r);
   return ['events'=>$rows];
  });
 }
 public function registrationCatalog(string $actor,string $epoch,string $event):array{
  return $this->atomic(function()use($actor,$epoch,$event){
   $ev=$this->lockScope($actor,$epoch,$event,'reservations.write');
   $rows=$this->q('SELECT id,name,price_irr FROM ticket_types WHERE event_id=? AND enabled=1 ORDER BY name,id LIMIT 501',[$event])->fetchAll(PDO::FETCH_ASSOC);
   if(count($rows)>500)throw new RuntimeException('catalog limit');
   $guest=$this->hasPermission($actor,$event,'reservations.complimentary');$discount=$this->hasPermission($actor,$event,'reservations.discount');
   foreach($rows as &$r){$r['price_irr']=(string)$r['price_irr'];$r['complimentary_allowed']=$guest;$r['discount_allowed']=$discount;}unset($r);$map=$this->seatingView($ev,$this->moment());return ['types'=>$rows]+($map?['seating'=>$map]:[]);
  });
 }
 /** Exact mobile lookup, scoped to the operator's currently authorized events.
  * A shared/recycled phone is a search key, not an asserted person identity.
  * No writes, financial amounts, private notes or public enumeration.
  */
 public function contactHistory(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','phone','after']);$event=self::id($b['event']);
  $phone=$b['phone'];$after=$b['after'];
  if(!is_string($phone)||!preg_match('/^\+989[0-9]{9}$/D',$phone))throw new RuntimeException('invalid contact');
  if($after!==null){
   if(!is_array($after))throw new RuntimeException('invalid contact cursor');self::fields($after,['created_at','id']);self::id($after['id']);
   if(!is_string($after['created_at'])||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D',$after['created_at']))throw new RuntimeException('invalid contact cursor');
  }
  $tail=substr($phone,3);$numbers=[$phone,'0'.$tail,'0098'.$tail,'98'.$tail];
  return $this->atomic(function()use($actor,$epoch,$event,$phone,$after,$numbers){
   $ev=$this->lockScope($actor,$epoch,$event,'reservations.write');
   $args=[$actor,$ev['org_id'],...$numbers];$cursor='';
   if($after!==null){$cursor=' AND (r.created_at<? OR (r.created_at=? AND r.id<?))';array_push($args,$after['created_at'],$after['created_at'],$after['id']);}
   $rows=$this->q("SELECT r.id,r.event_id AS event,e.title,e.starts_at,r.first_name_snapshot AS first,r.last_name_snapshot AS last,r.status,r.quantity,r.admitted_count,r.expires_at,r.created_at FROM event_access a JOIN events e ON e.id=a.event_id JOIN reservations r ON r.event_id=e.id WHERE a.user_id=? AND e.org_id=? AND r.phone_snapshot IN (?,?,?,?)".$cursor." ORDER BY r.created_at DESC,r.id DESC LIMIT 51",$args)->fetchAll(PDO::FETCH_ASSOC);
   $next=count($rows)>50?['created_at'=>$rows[49]['created_at'],'id'=>$rows[49]['id']]:null;$rows=array_slice($rows,0,50);$now=$this->moment();
   foreach($rows as &$r){$r['quantity']=(int)$r['quantity'];$r['admitted_count']=(int)$r['admitted_count'];if($r['status']==='held'&&$r['expires_at']!==null&&$r['expires_at']<=$now)$r['status']='expired';$r['starts_at']=self::iso($r['starts_at']);unset($r['expires_at'],$r['created_at']);}unset($r);
   return ['phone'=>$phone,'rows'=>$rows,'next'=>$next];
  });
 }
 /** Independent CRM profiles are available only with the exact additive schema.
  * Phone is a lookup key, never a unique person identifier or automatic association. */
 private function contactSchema():bool{
  return (int)$this->q("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN('contact_profiles','contact_reservations')")->fetchColumn()===2;
 }
 private static function contactMobile(mixed $phone):string{
  if(!is_string($phone)||!preg_match('/^\+989[0-9]{9}$/D',$phone))throw new RuntimeException('invalid contact');
  return $phone;
 }
 private function visibleContact(string $actor,string $org,string $id,bool $lock=false):?array{
  return $this->row("SELECT c.* FROM contact_profiles c WHERE c.id=? AND c.org_id=? AND (EXISTS(SELECT 1 FROM event_access a WHERE a.user_id=? AND a.event_id=c.origin_event_id) OR EXISTS(SELECT 1 FROM contact_reservations l JOIN event_access a ON a.event_id=l.event_id AND a.user_id=? WHERE l.contact_id=c.id AND l.org_id=c.org_id))".($lock?' FOR UPDATE':''),[$id,$org,$actor,$actor]);
 }
 private function canEditContact(string $actor,array $c):bool{
  return $this->hasPermission($actor,$c['origin_event_id'],'events.manage')&&!$this->row("SELECT 1 FROM contact_reservations l WHERE l.contact_id=? AND l.org_id=? AND NOT EXISTS(SELECT 1 FROM event_access a WHERE a.user_id=? AND a.event_id=l.event_id) LIMIT 1",[$c['id'],$c['org_id'],$actor]);
 }
 private function contactProjection(string $actor,array $c):array{
  return ['id'=>$c['id'],'first'=>$c['first_name'],'last'=>$c['last_name'],'phone'=>$c['phone'],'version'=>(int)$c['version'],'editable'=>$this->canEditContact($actor,$c)];
 }
 public function contactProfiles(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','phone','after']);$event=self::id($b['event']);$phone=self::contactMobile($b['phone']);$after=$b['after']===null?null:self::id($b['after']);
  return $this->atomic(function()use($actor,$epoch,$event,$phone,$after){
   $ev=$this->lockScope($actor,$epoch,$event,'reservations.write');
   if(!$this->contactSchema())return ['available'=>false,'profiles'=>[],'next'=>null,'can_create'=>false];
   $args=[$ev['org_id'],$phone,$actor,$actor];if($after!==null)$args[]=$after;
   $rows=$this->q("SELECT c.* FROM contact_profiles c WHERE c.org_id=? AND c.phone=? AND (EXISTS(SELECT 1 FROM event_access a WHERE a.user_id=? AND a.event_id=c.origin_event_id) OR EXISTS(SELECT 1 FROM contact_reservations l JOIN event_access a ON a.event_id=l.event_id AND a.user_id=? WHERE l.contact_id=c.id AND l.org_id=c.org_id))".($after===null?'':' AND c.id>?')." ORDER BY c.id LIMIT 51",$args)->fetchAll(PDO::FETCH_ASSOC);
   return ['available'=>true,'profiles'=>array_map(fn($c)=>$this->contactProjection($actor,$c),array_slice($rows,0,50)),'next'=>count($rows)>50?$rows[49]['id']:null,'can_create'=>$this->hasPermission($actor,$event,'events.manage')];
  });
 }
 public function contactDetail(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','contact','after']);$event=self::id($b['event']);$id=self::id($b['contact']);$after=$b['after']===null?null:self::id($b['after']);
  return $this->atomic(function()use($actor,$epoch,$event,$id,$after){
   $ev=$this->lockScope($actor,$epoch,$event,'reservations.write');if(!$this->contactSchema())throw new RuntimeException('contact unavailable');
   $c=$this->visibleContact($actor,$ev['org_id'],$id);if(!$c)throw new RuntimeException('forbidden');
   $args=[$id,$ev['org_id'],$actor];if($after!==null)$args[]=$after;
   $rows=$this->q("SELECT r.id,r.event_id AS event,e.title,e.starts_at,r.first_name_snapshot AS first,r.last_name_snapshot AS last,r.status,r.quantity,r.admitted_count,r.expires_at FROM contact_reservations l JOIN reservations r ON r.id=l.reservation_id AND r.event_id=l.event_id JOIN events e ON e.id=l.event_id AND e.org_id=l.org_id JOIN event_access a ON a.event_id=l.event_id WHERE l.contact_id=? AND l.org_id=? AND a.user_id=?".($after===null?'':' AND r.id>?')." ORDER BY r.id LIMIT 51",$args)->fetchAll(PDO::FETCH_ASSOC);
   $next=count($rows)>50?$rows[49]['id']:null;$rows=array_slice($rows,0,50);$now=$this->moment();
   foreach($rows as &$r){$r['quantity']=(int)$r['quantity'];$r['admitted_count']=(int)$r['admitted_count'];if($r['status']==='held'&&$r['expires_at']!==null&&$r['expires_at']<=$now)$r['status']='expired';$r['starts_at']=self::iso($r['starts_at']);unset($r['expires_at']);}unset($r);
   return ['profile'=>$this->contactProjection($actor,$c),'rows'=>$rows,'next'=>$next];
  });
 }
 public function saveContact(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','contact','version','first','last','phone','key']);$event=self::id($b['event']);$id=self::id($b['contact']);$v=$b['version'];$key=$b['key'];$phone=self::contactMobile($b['phone']);
  if(!is_int($v)||$v<0||$v>=2147483647||!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key)||!is_string($b['first'])||!is_string($b['last']))throw new RuntimeException('invalid contact');
  $first=trim($b['first']);$last=trim($b['last']);if(!self::privateNote($first,80)||!self::privateNote($last,80))throw new RuntimeException('invalid contact');
  return $this->atomic(function()use($actor,$epoch,$event,$id,$v,$key,$phone,$first,$last){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');$this->requirePermission($actor,$event,'reservations.write');
   if(!$this->contactSchema())throw new RuntimeException('contact unavailable');
   $c=$this->visibleContact($actor,$ev['org_id'],$id,true);
   if($v>0&&(!$c||!$this->canEditContact($actor,$c)))throw new RuntimeException('forbidden');
   if($v===0&&$c&&!$this->canEditContact($actor,$c))throw new RuntimeException('forbidden');
   $now=$this->moment();$old=$this->idem('contact-save',$actor,$key,[$event,$id,$v,$first,$last,$phone],$now);if($old!==null)return $old;
   if($v===0){if($this->row('SELECT id FROM contact_profiles WHERE id=? FOR UPDATE',[$id]))throw new RuntimeException('stale contact');
    $this->q('INSERT INTO contact_profiles(id,org_id,origin_event_id,first_name,last_name,phone,version,created_at,updated_at) VALUES(?,?,?,?,?,?,1,?,?)',[$id,$ev['org_id'],$event,$first,$last,$phone,$now,$now]);
   }else{if((int)$c['version']!==$v)throw new RuntimeException('stale contact');
    $this->q('UPDATE contact_profiles SET first_name=?,last_name=?,phone=?,version=version+1,updated_at=? WHERE id=? AND org_id=?',[$first,$last,$phone,$now,$id,$ev['org_id']]);
   }
   $result=['id'=>$id,'version'=>$v+1];$this->audit($ev,$actor,$v===0?'contact.created':'contact.updated','contact',$id,$key,$now,$result);
   return $this->finish('contact-save',$actor,$key,$result);
  });
 }
 public function contactLinkState(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','reservation']);$event=self::id($b['event']);$res=self::id($b['reservation']);
  return $this->atomic(function()use($actor,$epoch,$event,$res){
   $ev=$this->lockScope($actor,$epoch,$event,'reservations.write');if(!$this->contactSchema()||!$this->row('SELECT id FROM reservations WHERE id=? AND event_id=?',[$res,$event]))throw new RuntimeException('forbidden');
   $c=$this->row('SELECT c.* FROM contact_reservations l JOIN contact_profiles c ON c.id=l.contact_id AND c.org_id=l.org_id WHERE l.reservation_id=? AND l.event_id=? AND l.org_id=?',[$res,$event,$ev['org_id']]);
   return ['contact'=>$c?$this->contactProjection($actor,$c):null,'editable'=>$this->hasPermission($actor,$event,'events.manage')];
  });
 }
 public function linkContact(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','reservation','contact','previous','confirmed','key']);$event=self::id($b['event']);$res=self::id($b['reservation']);$id=$b['contact']===null?null:self::id($b['contact']);$previous=$b['previous']===null?null:self::id($b['previous']);$key=$b['key'];
  if($b['confirmed']!==true||!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key)||$id===$previous)throw new RuntimeException('invalid contact link');
  return $this->atomic(function()use($actor,$epoch,$event,$res,$id,$previous,$key){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');$this->requirePermission($actor,$event,'reservations.write');
   if(!$this->contactSchema()||!$this->row('SELECT id FROM reservations WHERE id=? AND event_id=? FOR UPDATE',[$res,$event]))throw new RuntimeException('forbidden');
   $l=$this->row('SELECT contact_id FROM contact_reservations WHERE reservation_id=? AND event_id=? AND org_id=? FOR UPDATE',[$res,$event,$ev['org_id']]);
   $locks=array_values(array_unique(array_filter([$id,$l['contact_id']??null])));sort($locks);
   foreach($locks as $cid)if(!$this->visibleContact($actor,$ev['org_id'],$cid,true))throw new RuntimeException('forbidden');
   $now=$this->moment();$old=$this->idem('contact-link',$actor,$key,[$event,$res,$id,$previous],$now);if($old!==null)return $old;
   if(($l['contact_id']??null)!==$previous)throw new RuntimeException('stale contact link');
   if($l)$this->q('DELETE FROM contact_reservations WHERE reservation_id=? AND event_id=? AND org_id=?',[$res,$event,$ev['org_id']]);
   if($id!==null)$this->q('INSERT INTO contact_reservations(reservation_id,event_id,contact_id,org_id,linked_by,linked_at) VALUES(?,?,?,?,?,?)',[$res,$event,$id,$ev['org_id'],$actor,$now]);
   $result=['reservation'=>$res,'contact'=>$id];$this->audit($ev,$actor,'contact.link_changed','reservation',$res,$key,$now,['previous'=>$previous,'contact'=>$id]);
   return $this->finish('contact-link',$actor,$key,$result);
  });
 }
 public function registrationPage(string $actor,string $epoch,string $event,?string $after,int $limit,?string $query=null):array{
  if($after!==null)self::id($after);if($limit<1||$limit>50)throw new RuntimeException('invalid limit');
  $query=$query===null?'':trim($query);if(strlen($query)>640||!preg_match('//u',$query))throw new RuntimeException('invalid query');
  $filter='';$params=[$event];if($after!==null)$params[]=$after;
  if($query!==''){
   if(preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',$query)){$filter=' AND r.id=?';$params[]=strtolower($query);}
   else{$normalized=strtr($query,['ي'=>'ی','ى'=>'ی','ك'=>'ک',"\u{200C}"=>' ',"\u{200D}"=>' ']);$terms=preg_split('/\s+/u',trim($normalized),-1,PREG_SPLIT_NO_EMPTY);if(!$terms||count($terms)>8)throw new RuntimeException('invalid query');
    // Literal substring matching, no wildcard or dynamic user SQL; keep event ACL and cursor.
    foreach($terms as $term){$filter.=" AND LOCATE(?,REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(CONCAT_WS(' ',r.first_name_snapshot,r.last_name_snapshot),'ي','ی'),'ى','ی'),'ك','ک'),'‌',' '),'‍',' '))>0";$params[]=$term;}}
  }
  return $this->atomic(function()use($actor,$epoch,$event,$after,$limit,$filter,$params){
   $this->lockScope($actor,$epoch,$event,'reservations.write');
   $rows=$this->q("SELECT r.id,r.first_name_snapshot AS first,r.last_name_snapshot AS last,r.status,r.quantity,r.expires_at,r.category,r.inviter_name AS inviter,r.complimentary_reason,r.manual_discount_reason,r.automatic_offer,(SELECT SUM(i.line_total_irr) FROM reservation_items i WHERE i.reservation_id=r.id AND i.event_id=r.event_id) amount_irr,(SELECT SUM(i.discount_irr) FROM reservation_items i WHERE i.reservation_id=r.id AND i.event_id=r.event_id) discount_irr FROM reservations r WHERE r.event_id=?".($after===null?'':' AND r.id>?').$filter." ORDER BY r.id LIMIT ".($limit+1),$params)->fetchAll(PDO::FETCH_ASSOC);
   $next=count($rows)>$limit?$rows[$limit-1]['id']:null;$rows=array_slice($rows,0,$limit);
   foreach($rows as &$r){$r['quantity']=(int)$r['quantity'];$r['expires_at']=self::iso($r['expires_at']);foreach(['amount_irr','discount_irr'] as $k)$r[$k]=$r[$k]===null?null:(string)$r[$k];$r['automatic_offer']=$r['automatic_offer']===null?null:json_decode($r['automatic_offer'],true,16,JSON_THROW_ON_ERROR);$seats=$this->allocationLabels($event,$r['id']);if($seats)$r['seats']=$seats;}unset($r);
   return ['rows'=>$rows,'next'=>$next];
  });
 }
 /** A bounded read of the current account's committed hold/confirm receipts, not proof of non-commit. */
 public function recentStaffRegistration(string $actor,string $epoch,string $event):array{
  return $this->atomic(function()use($actor,$epoch,$event){
   $ev=$this->lockScope($actor,$epoch,$event,'reservations.write');
   $canConfirm=$this->hasPermission($actor,$event,'reservations.confirm');
   $sql="SELECT r.id,r.first_name_snapshot AS first,r.last_name_snapshot AS last,r.quantity,r.status,r.expires_at,a.action,a.created_at FROM audit_events a JOIN reservations r ON r.id=a.entity_id AND r.event_id=? JOIN idempotency_records i ON i.actor_key=a.actor_id AND i.idem_key=a.request_id AND i.status='completed' AND i.scope=CASE WHEN a.action='reservation.held' THEN 'hold' ELSE 'manual-confirm' END WHERE a.actor_id=? AND a.org_id=? AND a.entity_type='reservation' AND a.created_at>=UTC_TIMESTAMP(6)-INTERVAL 7 DAY AND a.action IN(".($canConfirm?"'reservation.held','reservation.confirmed'":"'reservation.held'").") ORDER BY a.created_at DESC,a.id DESC LIMIT 10";
   $rows=$this->q($sql,[$event,$actor,$ev['org_id']])->fetchAll(PDO::FETCH_ASSOC);$now=$this->moment();
   return ['event'=>$event,'rows'=>array_map(static fn(array $r)=>['id'=>$r['id'],'first'=>$r['first'],'last'=>$r['last'],'quantity'=>(int)$r['quantity'],'status'=>$r['status']==='held'&&$r['expires_at']!==null&&$r['expires_at']<=$now?'expired':$r['status'],'operation'=>$r['action']==='reservation.held'?'hold':'confirm','recorded_at'=>self::iso($r['created_at'])],$rows)];
  });
 }
 public function admissionOutcome(string $actor,string $epoch,string $event,string $key):array{
  if(!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('invalid key');
  return $this->atomic(function()use($actor,$epoch,$event,$key){
   $this->lockScope($actor,$epoch,$event,'admission.confirm:event');
   $r=$this->row("SELECT 1 FROM admissions a JOIN idempotency_records i ON i.scope='admit' AND i.actor_key=a.actor_id AND i.idem_key=a.idempotency_key AND i.status='completed' WHERE a.actor_id=? AND a.event_id=? AND a.idempotency_key=? AND a.method='qr' LIMIT 1",[$actor,$event,$key]);
   return ['status'=>$r?'committed':'unknown'];
  });
 }
 public function publicDetail(string $slug,bool $checkout=false):?array{
  if(!preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D',$slug))return null;
  // A single repeatable read transaction provides a coherent event/tariff snapshot.
  if($this->db->inTransaction())throw new RuntimeException('nested transaction');
  $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
  return $this->atomic(function()use($slug,$checkout){
   $e=$this->row("SELECT e.*,c.slug,c.summary FROM events e JOIN event_public_content c ON c.event_id=e.id WHERE c.slug=? AND c.visibility='public' AND c.publish_at<=UTC_TIMESTAMP(6) AND e.status IN('scheduled','active') AND e.ends_at>UTC_TIMESTAMP(6)",[$slug]);if(!$e)return null;
   $rows=$this->q('SELECT id,name,price_irr FROM ticket_types WHERE event_id=? AND enabled=1 ORDER BY name,id LIMIT 101',[$e['id']])->fetchAll(PDO::FETCH_ASSOC);
   if(count($rows)>100)throw new RuntimeException('catalog limit');foreach($rows as &$r)$r['price_irr']=(string)$r['price_irr'];unset($r);
   $now=$this->moment();$state=match(true){!$rows=>'unavailable',$e['registration_status']==='paused'=>'paused',$e['registration_status']!=='open'=>'closed',$e['registration_to']!==null&&$e['registration_to']<=$now=>'closed',$e['registration_from']!==null&&$e['registration_from']>$now=>'not_open',default=>'open'};
   $map=$this->seatingView($e,$now);if($this->venueSchema()&&$this->row('SELECT event_id FROM event_seating WHERE event_id=?',[$e['id']])&&!$map)$state='unavailable';
   return ['id'=>$e['id'],'slug'=>$slug,'title'=>$e['title'],'venue'=>$e['venue'],'starts_at'=>self::iso($e['starts_at']),'ends_at'=>self::iso($e['ends_at']),'summary'=>$e['summary'],'group_min'=>(int)$e['group_min'],'group_percent'=>(int)$e['group_percent'],'gift_paid'=>(int)$e['gift_paid'],'gift_free'=>(int)$e['gift_free'],'registration_state'=>$state,'types'=>$rows]+($checkout?['event_version'=>(int)$e['version']]:[])+($map?['seating'=>$map]:[]);
  });
 }
 /** Bound fixed-window rate counters. Server-derived IP only, never proxy headers.
  * Each attempt commits before expensive password verification. Lock keys in sorted order. */
 public function publicTicketLinkSlot(string $remote,string $secret):bool{
  if(strlen($secret)<32||filter_var($remote,FILTER_VALIDATE_IP)===false)return false;
  $key=hash_hmac('sha256','ticket-link-ip:'.bin2hex(inet_pton($remote)),$secret);
  return $this->atomic(function()use($key){
   $now=$this->moment();$at=new DateTimeImmutable($now,new DateTimeZone('UTC'));$cut=$at->modify('-5 minutes')->format('Y-m-d H:i:s.u');
   if(random_int(1,32)===1)$this->q('DELETE FROM login_windows WHERE opened_at<? ORDER BY opened_at LIMIT 100',[$at->modify('-1 day')->format('Y-m-d H:i:s.u')]);
   $this->q('INSERT INTO login_windows(rate_key,opened_at,attempts) VALUES(?,?,0) ON DUPLICATE KEY UPDATE rate_key=rate_key',[$key,$now]);
   $r=$this->row('SELECT * FROM login_windows WHERE rate_key=? FOR UPDATE',[$key]);
   if($r['opened_at']<=$cut)$this->q('UPDATE login_windows SET opened_at=?,attempts=1 WHERE rate_key=?',[$now,$key]);
   elseif((int)$r['attempts']>=30)return false;
   else $this->q('UPDATE login_windows SET attempts=attempts+1 WHERE rate_key=?',[$key]);
   return true;
  });
 }
 public function loginSlot(string $username,string $remote,string $secret):bool{
  if(strlen($username)>128||strlen($secret)<32||filter_var($remote,FILTER_VALIDATE_IP)===false)throw new RuntimeException('invalid credentials');
  // Always acquire the IP row before the username row. Exhausted IPs cannot
  // create unlimited new account counters by submitting random usernames.
  $ip=hash_hmac('sha256','ip:'.bin2hex(inet_pton($remote)),$secret);
  $account=hash_hmac('sha256','account:'.strtolower($username),$secret);
  return $this->atomic(function()use($ip,$account){
   $now=$this->moment();$cut=(new DateTimeImmutable($now,new DateTimeZone('UTC')))->modify('-5 minutes')->format('Y-m-d H:i:s.u');
   if(random_int(1,32)===1)$this->q('DELETE FROM login_windows WHERE opened_at<? ORDER BY opened_at LIMIT 100',[(new DateTimeImmutable($now,new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d H:i:s.u')]);
   foreach([[$ip,30],[$account,5]] as [$key,$limit]){
    $this->q('INSERT INTO login_windows(rate_key,opened_at,attempts) VALUES(?,?,0) ON DUPLICATE KEY UPDATE rate_key=rate_key',[$key,$now]);
    $r=$this->row('SELECT * FROM login_windows WHERE rate_key=? FOR UPDATE',[$key]);
    if($r['opened_at']<=$cut)$this->q('UPDATE login_windows SET opened_at=?,attempts=1 WHERE rate_key=?',[$now,$key]);
    elseif((int)$r['attempts']>=$limit)return false;
    else $this->q('UPDATE login_windows SET attempts=attempts+1 WHERE rate_key=?',[$key]);
   }
   return true;
  });
 }
}
