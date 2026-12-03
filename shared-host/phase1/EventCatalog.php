<?php
declare(strict_types=1);
namespace SoknaEvents\SharedHost;
use PDO;use RuntimeException;use DateTimeImmutable;use DateTimeZone;
trait EventCatalog {
 private function globalActor(string $actor,string $epoch,string $permission):array{
  self::id($actor);$u=$this->row('SELECT * FROM users WHERE id=? FOR UPDATE',[$actor]);
  if(!$u||(int)$u['enabled']!==1||(string)$u['auth_epoch']!==$epoch)throw new RuntimeException('unauthorized');
  if(!$this->row('SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=? AND rp.permission=? LIMIT 1',[$actor,$permission]))throw new RuntimeException('forbidden');
  return $u;
 }
 private static function localDate(string $v):string{
  $d=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$v,new DateTimeZone('Asia/Tehran'));
  if(!$d||$d->format('Y-m-d\TH:i')!==$v||substr($v,0,4)<'2000'||substr($v,0,4)>'2100')throw new RuntimeException('invalid event');
  return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
 }
 private static function localDisplay(string $v):string{return (new DateTimeImmutable($v,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d\TH:i');}
 private static function price(string $v):int{
  if(!preg_match('/^(0|[1-9][0-9]{0,11}|1000000000000)$/D',$v))throw new RuntimeException('invalid price');return (int)$v;
 }
 public function saveEvent(string $actor,string $epoch,array $b):array{
  $keys=['id','version','title','venue','starts_at','ends_at','capacity','slug','summary'];
  if(($b['version']??null)===0)$keys[]='price_irr';self::fields($b,$keys);
  $id=self::id($b['id']);$v=$b['version'];$title=trim($b['title']);$venue=trim($b['venue']);$slug=$b['slug'];$summary=$b['summary'];$cap=$b['capacity'];
  if(!is_int($v)||$v<0||$v>=2147483647||!self::privateNote($title,160)||!self::privateNote($venue,160)||!preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D',$slug)||!preg_match('/\A.{0,1000}\z/us',$summary)||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$summary)||!is_int($cap)||$cap<1||$cap>100000)throw new RuntimeException('invalid event');
  $start=self::localDate($b['starts_at']);$end=self::localDate($b['ends_at']);if($start>=$end)throw new RuntimeException('invalid event');
  $price=$v===0?self::price($b['price_irr']):null;
  return $this->atomic(function()use($actor,$epoch,$id,$v,$title,$venue,$slug,$summary,$cap,$start,$end,$price){
   if($v===0){
    // Use the independent IAM mutex before actor, because event creation grants a new scope.
    $this->lockIamOrg($actor);$u=$this->globalActor($actor,$epoch,'events.manage');
    if($this->row('SELECT id FROM events WHERE id=?',[$id])||$this->row('SELECT event_id FROM event_public_content WHERE slug=?',[$slug]))throw new RuntimeException('event or slug already exists');
    $this->q("INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,registration_to,admission_from,admission_to,capacity,status,registration_status,version) VALUES(?,?,?,?,'Asia/Tehran',?,?,?,?,?,?,'draft','closed',1)",[$id,$u['org_id'],$title,$venue,$start,$end,$start,$start,$end,$cap]);
    $this->q('INSERT INTO event_access VALUES(?,?)',[$actor,$id]);
    $this->q("INSERT INTO ticket_types(id,event_id,name,price_irr,enabled) VALUES(?,?,'بلیت عمومی',?,1)",[self::uuid(),$id,$price]);
    $this->q("INSERT INTO event_public_content(event_id,slug,visibility,summary,version) VALUES(?,?,'draft',?,1)",[$id,$slug,$summary]);
    $ev=['org_id'=>$u['org_id']];$next=1;
   }else{
    $ev=$this->lockScope($actor,$epoch,$id,'events.manage');
    if((int)$ev['version']!==$v||!in_array($ev['status'],['draft','scheduled'],true)||$ev['timezone']!=='Asia/Tehran')throw new RuntimeException('stale or immutable event');
    if($this->row('SELECT id FROM ticket_types WHERE event_id=? AND quota IS NOT NULL LIMIT 1',[$id]))throw new RuntimeException('unsupported quota catalog');
    if(!$this->row("SELECT event_id FROM event_public_content WHERE event_id=? AND slug=? AND visibility IN('draft','public')",[$id,$slug]))throw new RuntimeException('immutable slug or content');
    $moment=$this->moment();$occupied=(int)$this->q("SELECT COALESCE(SUM(quantity),0) FROM reservations WHERE event_id=? AND (status='confirmed' OR (status='held' AND expires_at>?))",[$id,$moment])->fetchColumn();
    $moved=$ev['starts_at']!==$start||$ev['ends_at']!==$end;
    if($occupied>$cap||($occupied>0&&($moved||$ev['venue']!==$venue)))throw new RuntimeException('active reservations');
    if($moved&&($ev['registration_from']!==null||$ev['registration_to']!==$ev['starts_at']||$ev['admission_from']!==$ev['starts_at']||$ev['admission_to']!==$ev['ends_at']))throw new RuntimeException('custom windows');
    $this->q('UPDATE events SET title=?,venue=?,registration_to=?,admission_from=?,admission_to=?,starts_at=?,ends_at=?,capacity=?,version=version+1 WHERE id=?',[$title,$venue,$moved?$start:$ev['registration_to'],$moved?$start:$ev['admission_from'],$moved?$end:$ev['admission_to'],$start,$end,$cap,$id]);
    $this->q('UPDATE event_public_content SET summary=?,version=version+1 WHERE event_id=?',[$summary,$id]);$next=$v+1;
   }
   $this->audit($ev,$actor,$v===0?'event.created':'event.edited','event',$id,self::uuid(),$this->moment());
   return ['id'=>$id,'version'=>$next];
  });
 }
 private function editableTariffs(array $ev):bool{
  return $ev['status']==='draft'&&$ev['registration_status']==='closed'&&$this->row("SELECT event_id FROM event_public_content WHERE event_id=? AND visibility='draft'",[$ev['id']])!==null&&!$this->row('SELECT id FROM reservations WHERE event_id=? LIMIT 1',[$ev['id']]);
 }
 private function tariffRows(string $event):array{
  $rows=$this->q('SELECT id,name,price_irr,enabled,quota FROM ticket_types WHERE event_id=? ORDER BY name,id',[$event])->fetchAll(PDO::FETCH_ASSOC);
  foreach($rows as &$r){$r['price_irr']=(string)$r['price_irr'];$r['enabled']=(int)$r['enabled']===1;$r['quota']=$r['quota']===null?null:(int)$r['quota'];}unset($r);return $rows;
 }
 public function tariffList(string $actor,string $epoch,string $event):array{
  return $this->atomic(function()use($actor,$epoch,$event){$ev=$this->lockScope($actor,$epoch,$event,'events.manage');return ['id'=>$event,'version'=>(int)$ev['version'],'editable'=>$this->editableTariffs($ev),'tariffs'=>$this->tariffRows($event)];});
 }
 public function saveTariff(string $actor,string $epoch,string $event,int $version,?string $type,string $name,string $price,bool $enabled):array{
  $name=trim($name);$amount=self::price($price);if(!self::privateNote($name,80)||$version<1||$version>=2147483647)throw new RuntimeException('invalid tariff');if($type!==null)self::id($type);
  return $this->atomic(function()use($actor,$epoch,$event,$version,$type,$name,$amount,$enabled){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');
   if((int)$ev['version']!==$version||!$this->editableTariffs($ev))throw new RuntimeException('stale or immutable tariff catalog');
   $rows=$this->tariffRows($event);
   foreach($rows as $r)if($r['id']!==$type&&$this->q('SELECT LOWER(?)=LOWER(?)',[$r['name'],$name])->fetchColumn())throw new RuntimeException('duplicate tariff name');
   if($type===null){
    if(!$enabled||count($rows)>=12)throw new RuntimeException('tariff limit or disabled new tariff');
    $tid=self::uuid();$this->q('INSERT INTO ticket_types(id,event_id,name,price_irr,enabled) VALUES(?,?,?,?,1)',[$tid,$event,$name,$amount]);
   }else{
    $prior=$this->row('SELECT * FROM ticket_types WHERE id=? AND event_id=?',[$type,$event]);if(!$prior||$prior['quota']!==null)throw new RuntimeException('unknown or quota tariff');
    if(!$enabled&&!array_filter($rows,fn($r)=>$r['id']!==$type&&$r['enabled']))throw new RuntimeException('one enabled tariff required');
    $tid=$type;$this->q('UPDATE ticket_types SET name=?,price_irr=?,enabled=? WHERE id=? AND event_id=?',[$name,$amount,$enabled?1:0,$type,$event]);
   }
   $this->q('UPDATE events SET version=version+1 WHERE id=?',[$event]);
   $this->audit($ev,$actor,$type===null?'event.tariff.created':'event.tariff.edited','event',$event,self::uuid(),$this->moment());
   return ['id'=>$event,'version'=>$version+1,'type_id'=>$tid];
  });
 }
 public function eventAction(string $actor,string $epoch,string $event,int $version,string $action):array{
  return $this->atomic(function()use($actor,$epoch,$event,$version,$action){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');$now=$this->moment();
   if((int)$ev['version']!==$version||$version>=2147483647||!in_array($ev['status'],['draft','scheduled'],true))throw new RuntimeException('stale or immutable event');
   if(!$this->row("SELECT event_id FROM event_public_content WHERE event_id=? AND visibility IN('draft','public')",[$event]))throw new RuntimeException('unsupported content');
   $enabled=$this->row('SELECT id FROM ticket_types WHERE event_id=? AND enabled=1 LIMIT 1',[$event]);
   switch($action){
    case 'schedule':if($ev['status']!=='draft'||$ev['starts_at']<=$now||!$enabled)throw new RuntimeException('cannot schedule');$this->q("UPDATE events SET status='scheduled' WHERE id=?",[$event]);break;
    case 'open':if($ev['status']!=='scheduled'||$ev['starts_at']<=$now||($ev['registration_to']!==null&&$ev['registration_to']<=$now))throw new RuntimeException('cannot open');$this->q("UPDATE events SET registration_status='open' WHERE id=?",[$event]);break;
    case 'close':$this->q("UPDATE events SET registration_status='closed' WHERE id=?",[$event]);break;
    case 'publish':if($ev['status']!=='scheduled'||$ev['ends_at']<=$now||!$enabled)throw new RuntimeException('cannot publish');$this->q("UPDATE event_public_content SET visibility='public',publish_at=?,version=version+1 WHERE event_id=?",[$now,$event]);break;
    case 'unpublish':$this->q("UPDATE event_public_content SET visibility='draft',publish_at=NULL,version=version+1 WHERE event_id=?",[$event]);break;
    default:throw new RuntimeException('invalid action');
   }
   $this->q('UPDATE events SET version=version+1 WHERE id=?',[$event]);$this->audit($ev,$actor,'event.'.$action,'event',$event,self::uuid(),$now);
   return ['id'=>$event,'version'=>$version+1];
  });
 }
 public function manageEvents(string $actor,string $epoch):array{
  return $this->atomic(function()use($actor,$epoch){
   $u=$this->globalActor($actor,$epoch,'events.manage');
   $rows=$this->q('SELECT e.id,e.title,e.venue,e.starts_at,e.ends_at,e.capacity,e.status,e.registration_status,e.version,e.group_min,e.group_percent,e.gift_paid,e.gift_free,c.slug,c.summary,c.visibility FROM events e JOIN event_access a ON a.event_id=e.id JOIN event_public_content c ON c.event_id=e.id WHERE a.user_id=? AND e.org_id=? ORDER BY e.starts_at,e.id LIMIT 201',[$actor,$u['org_id']])->fetchAll(PDO::FETCH_ASSOC);
   if(count($rows)>200)throw new RuntimeException('event list limit');
   foreach($rows as &$r){
    foreach(['capacity','version','group_min','group_percent','gift_paid','gift_free'] as $k)$r[$k]=(int)$r[$k];foreach(['starts_at','ends_at'] as $k)$r[$k]=self::localDisplay($r[$k]);
    $types=$this->q('SELECT id,price_irr FROM ticket_types WHERE event_id=? ORDER BY id',[$r['id']])->fetchAll(PDO::FETCH_ASSOC);$r['type_count']=count($types);$r['type_id']=$types[0]['id']??null;$r['price_irr']=isset($types[0])?(string)$types[0]['price_irr']:null;
    $codes=$this->q('SELECT id,code,kind,value,max_uses,expires_at,enabled FROM event_discount_codes WHERE event_id=? ORDER BY created_at,id',[$r['id']])->fetchAll(PDO::FETCH_ASSOC);
    foreach($codes as &$d){$d['used']=(int)$this->q("SELECT COUNT(*) FROM reservations r WHERE r.discount_code_id=? AND (r.status='confirmed' OR (r.status='held' AND r.expires_at>UTC_TIMESTAMP(6)) OR (r.status='cancelled' AND EXISTS(SELECT 1 FROM tickets t WHERE t.reservation_id=r.id)))",[$d['id']])->fetchColumn();unset($d['id']);$d['value']=(string)$d['value'];$d['max_uses']=(int)$d['max_uses'];$d['enabled']=(int)$d['enabled']===1;$d['expires_at']=self::localDisplay($d['expires_at']);}unset($d);$r['discount_codes']=$codes;
   }unset($r);
   return ['events'=>$rows,'tariff_management'=>true];
  });
 }
 public function publishedEvents():array{
  $rows=$this->q("SELECT c.slug,e.title,e.venue,e.starts_at,e.ends_at,c.summary,(SELECT MIN(price_irr) FROM ticket_types WHERE event_id=e.id AND enabled=1) price_irr FROM events e JOIN event_public_content c ON c.event_id=e.id WHERE c.visibility='public' AND c.publish_at<=UTC_TIMESTAMP(6) AND e.status IN('scheduled','active') AND e.ends_at>UTC_TIMESTAMP(6) ORDER BY e.starts_at,e.id LIMIT 201")->fetchAll(PDO::FETCH_ASSOC);
  if(count($rows)>200)throw new RuntimeException('public event list limit');
  foreach($rows as &$r){$r['price_irr']=$r['price_irr']===null?null:(string)$r['price_irr'];foreach(['starts_at','ends_at'] as $k)$r[$k]=(new DateTimeImmutable($r[$k],new DateTimeZone('UTC')))->format(DATE_ATOM);}unset($r);
  return ['events'=>$rows];
 }
}
