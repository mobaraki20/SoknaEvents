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
  $receiptKey=$this->managementKey($b['receipt_key']??null);unset($b['receipt_key']);
  $keys=['id','version','title','venue','starts_at','ends_at','capacity','slug','summary'];
  $publish=array_key_exists('publish_open',$b);if($publish){if(($b['version']??null)!==0||$b['publish_open']!==true)throw new RuntimeException('invalid event');$keys[]='publish_open';}
  if(($b['version']??null)===0)$keys[]='price_irr';self::fields($b,$keys);
  $id=self::id($b['id']);$v=$b['version'];$title=trim($b['title']);$venue=trim($b['venue']);$slug=$b['slug'];$summary=$b['summary'];$cap=$b['capacity'];
  if(!is_int($v)||$v<0||$v>=2147483647||!self::privateNote($title,160)||!self::privateNote($venue,160)||!preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D',$slug)||!preg_match('/\A.{0,1000}\z/us',$summary)||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$summary)||!is_int($cap)||$cap<1||$cap>100000)throw new RuntimeException('invalid event');
  $start=self::localDate($b['starts_at']);$end=self::localDate($b['ends_at']);if($start>=$end)throw new RuntimeException('invalid event');
  $price=$v===0?self::price($b['price_irr']):null;
  return $this->atomic(function()use($actor,$epoch,$id,$v,$title,$venue,$slug,$summary,$cap,$start,$end,$price,$publish,$receiptKey,$b){
   if($v===0){
    // Use the independent IAM mutex before actor, because event creation grants a new scope.
    $this->lockIamOrg($actor);$u=$this->globalActor($actor,$epoch,'events.manage');
    $prior=$this->managementStart('manage-save',$actor,$receiptKey,$id,$v,$b);if($prior!==null){$this->lockScope($actor,$epoch,$id,'events.manage');return $prior;}
    if($this->row('SELECT id FROM events WHERE id=?',[$id])||$this->row('SELECT event_id FROM event_public_content WHERE slug=?',[$slug]))throw new RuntimeException('event or slug already exists');
    $now=$this->moment();if($publish&&$start<=$now)throw new RuntimeException('cannot publish');
    $this->q("INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,registration_to,admission_from,admission_to,capacity,status,registration_status,version) VALUES(?,?,?,?,'Asia/Tehran',?,?,?,?,?,?,?,?,1)",[$id,$u['org_id'],$title,$venue,$start,$end,$start,$start,$end,$cap,$publish?'scheduled':'draft',$publish?'open':'closed']);
    $this->q('INSERT INTO event_access VALUES(?,?)',[$actor,$id]);
    $this->q("INSERT INTO ticket_types(id,event_id,name,price_irr,enabled) VALUES(?,?,'بلیت عمومی',?,1)",[self::uuid(),$id,$price]);
    $this->q('INSERT INTO event_public_content(event_id,slug,visibility,summary,publish_at,version) VALUES(?,?,?,?,?,1)',[$id,$slug,$publish?'public':'draft',$summary,$publish?$now:null]);
    $ev=['org_id'=>$u['org_id']];$next=1;
   }else{
    $ev=$this->lockScope($actor,$epoch,$id,'events.manage');
    $prior=$this->managementStart('manage-save',$actor,$receiptKey,$id,$v,$b);if($prior!==null)return $prior;
    if((int)$ev['version']!==$v||!in_array($ev['status'],['draft','scheduled'],true)||$ev['timezone']!=='Asia/Tehran')throw new RuntimeException('stale or immutable event');
    if($this->venueSchema()&&$this->row('SELECT event_id FROM event_seating WHERE event_id=?',[$id])&&$cap!==(int)$ev['capacity'])throw new RuntimeException('seating capacity immutable');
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
   if($publish)$this->audit($ev,$actor,'event.publish_open','event',$id,self::uuid(),$this->moment());
   return $this->managementFinish('manage-save',$actor,$receiptKey,['id'=>$id,'version'=>$next]);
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
  return $this->atomic(function()use($actor,$epoch,$event){$ev=$this->lockScope($actor,$epoch,$event,'events.manage');return ['id'=>$event,'version'=>(int)$ev['version'],'editable'=>$this->editableTariffs($ev),'tariffs'=>$this->tariffRows($event)]+($this->seatSalesEnabled()?['quota_editable'=>true]:[]);});
 }
 public function saveTariff(string $actor,string $epoch,string $event,int $version,?string $type,string $name,string $price,bool $enabled,?int $quota=null,bool $editQuota=false,?string $receiptKey=null):array{
  $receiptKey=$this->managementKey($receiptKey);
  $name=trim($name);$amount=self::price($price);if(!self::privateNote($name,80)||$version<1||$version>=2147483647)throw new RuntimeException('invalid tariff');if($type!==null)self::id($type);if($editQuota&&(!$this->seatSalesEnabled()||($quota!==null&&($quota<1||$quota>100000))))throw new RuntimeException('invalid quota');
  return $this->atomic(function()use($actor,$epoch,$event,$version,$type,$name,$amount,$enabled,$quota,$editQuota,$receiptKey){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');
   $prior=$this->managementStart('manage-tariff',$actor,$receiptKey,$event,$version,[$event,$version,$type,$name,$amount,$enabled,$quota,$editQuota]);if($prior!==null)return $prior;
   if((int)$ev['version']!==$version||!$this->editableTariffs($ev))throw new RuntimeException('stale or immutable tariff catalog');
   $rows=$this->tariffRows($event);
   foreach($rows as $r)if($r['id']!==$type&&$this->q('SELECT LOWER(?)=LOWER(?)',[$r['name'],$name])->fetchColumn())throw new RuntimeException('duplicate tariff name');
   if($type===null){
    if(!$enabled||count($rows)>=12)throw new RuntimeException('tariff limit or disabled new tariff');
    $tid=self::uuid();$this->q('INSERT INTO ticket_types(id,event_id,name,price_irr,enabled) VALUES(?,?,?,?,1)',[$tid,$event,$name,$amount]);
   }else{
    $prior=$this->row('SELECT * FROM ticket_types WHERE id=? AND event_id=?',[$type,$event]);if(!$prior||(!$editQuota&&$prior['quota']!==null))throw new RuntimeException('unknown or quota tariff');
    if(!$enabled&&$this->venueSchema()&&$this->row('SELECT event_id FROM event_seating WHERE event_id=?',[$event]))throw new RuntimeException('detach seating before disabling tariff');
    if(!$enabled&&!array_filter($rows,fn($r)=>$r['id']!==$type&&$r['enabled']))throw new RuntimeException('one enabled tariff required');
    $tid=$type;$this->q('UPDATE ticket_types SET name=?,price_irr=?,enabled=? WHERE id=? AND event_id=?',[$name,$amount,$enabled?1:0,$type,$event]);
   }
   if($editQuota)$this->q('UPDATE ticket_types SET quota=? WHERE id=? AND event_id=?',[$quota,$tid,$event]);
   $this->q('UPDATE events SET version=version+1 WHERE id=?',[$event]);
   $this->audit($ev,$actor,$type===null?'event.tariff.created':'event.tariff.edited','event',$event,self::uuid(),$this->moment());
   return $this->managementFinish('manage-tariff',$actor,$receiptKey,['id'=>$event,'version'=>$version+1,'type_id'=>$tid]);
  });
 }
 public function eventAction(string $actor,string $epoch,string $event,int $version,string $action,?string $receiptKey=null):array{
  $receiptKey=$this->managementKey($receiptKey);
  return $this->atomic(function()use($actor,$epoch,$event,$version,$action,$receiptKey){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');$now=$this->moment();
   $prior=$this->managementStart('manage-action',$actor,$receiptKey,$event,$version,[$event,$version,$action]);if($prior!==null)return $prior;
   if((int)$ev['version']!==$version||$version>=2147483647||!in_array($ev['status'],['draft','scheduled'],true))throw new RuntimeException('stale or immutable event');
   if(!$this->row("SELECT event_id FROM event_public_content WHERE event_id=? AND visibility IN('draft','public')",[$event]))throw new RuntimeException('unsupported content');
   $enabled=$this->row('SELECT id FROM ticket_types WHERE event_id=? AND enabled=1 LIMIT 1',[$event]);
   if(in_array($action,['schedule','open','publish','publish_open'],true)&&!$this->seatSalesEnabled())$this->seatPlanningOnly($event);
   switch($action){
    case 'publish_open':
     if($ev['starts_at']<=$now||$ev['ends_at']<=$now||($ev['registration_to']!==null&&$ev['registration_to']<=$now)||!$enabled)throw new RuntimeException('cannot publish');
     $this->q("UPDATE events SET status='scheduled',registration_status='open' WHERE id=?",[$event]);
     $this->q("UPDATE event_public_content SET visibility='public',publish_at=?,version=version+1 WHERE event_id=?",[$now,$event]);break;
    case 'schedule':if($ev['status']!=='draft'||$ev['starts_at']<=$now||!$enabled)throw new RuntimeException('cannot schedule');$this->q("UPDATE events SET status='scheduled' WHERE id=?",[$event]);break;
    case 'open':if($ev['status']!=='scheduled'||$ev['starts_at']<=$now||($ev['registration_to']!==null&&$ev['registration_to']<=$now))throw new RuntimeException('cannot open');$this->q("UPDATE events SET registration_status='open' WHERE id=?",[$event]);break;
    case 'close':$this->q("UPDATE events SET registration_status='closed' WHERE id=?",[$event]);break;
    case 'publish':if($ev['status']!=='scheduled'||$ev['ends_at']<=$now||!$enabled)throw new RuntimeException('cannot publish');$this->q("UPDATE event_public_content SET visibility='public',publish_at=?,version=version+1 WHERE event_id=?",[$now,$event]);break;
    case 'unpublish':$this->q("UPDATE event_public_content SET visibility='draft',publish_at=NULL,version=version+1 WHERE event_id=?",[$event]);break;
    default:throw new RuntimeException('invalid action');
   }
   $this->q('UPDATE events SET version=version+1 WHERE id=?',[$event]);$this->audit($ev,$actor,'event.'.$action,'event',$event,self::uuid(),$now);
   return $this->managementFinish('manage-action',$actor,$receiptKey,['id'=>$event,'version'=>$version+1]);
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
    foreach($codes as &$d){$d['used']=(int)$this->q("SELECT COUNT(*) FROM reservations r WHERE r.discount_code_id=? AND (r.status='confirmed' OR (r.status='held' AND r.expires_at>UTC_TIMESTAMP(6)) OR (r.status='cancelled' AND EXISTS(SELECT 1 FROM tickets t WHERE t.reservation_id=r.id)))",[$d['id']])->fetchColumn();unset($d['id']);$d['value']=(string)$d['value'];$d['max_uses']=(int)$d['max_uses'];$d['enabled']=(int)$d['enabled']===1;$d['expires_at']=self::localDisplay($d['expires_at']);}unset($d);$r['discount_codes']=$codes;if($this->venueSchema()){$r['seating_planned']=$this->row('SELECT event_id FROM event_seating WHERE event_id=?',[$r['id']])!==null;if($this->seatSalesEnabled())$r['seating_sales_enabled']=true;}
   }unset($r);
   return ['events'=>$rows,'tariff_management'=>true,'venue_management'=>$this->venueSchema()];
  });
 }
 public function publishedEvents():array{
  $rows=$this->q("SELECT c.slug,e.title,e.venue,e.starts_at,e.ends_at,c.summary,(SELECT MIN(price_irr) FROM ticket_types WHERE event_id=e.id AND enabled=1) price_irr FROM events e JOIN event_public_content c ON c.event_id=e.id WHERE c.visibility='public' AND c.publish_at<=UTC_TIMESTAMP(6) AND e.status IN('scheduled','active') AND e.ends_at>UTC_TIMESTAMP(6) ORDER BY e.starts_at,e.id LIMIT 201")->fetchAll(PDO::FETCH_ASSOC);
  if(count($rows)>200)throw new RuntimeException('public event list limit');
  foreach($rows as &$r){$r['price_irr']=$r['price_irr']===null?null:(string)$r['price_irr'];foreach(['starts_at','ends_at'] as $k)$r[$k]=(new DateTimeImmutable($r[$k],new DateTimeZone('UTC')))->format(DATE_ATOM);}unset($r);
  return ['events'=>$rows];
 }
}

/** Bounded immutable hall geometry. All coordinates are integer grid cells, not pixels.
 * No price or buyer data belongs to a reusable layout. UUIDs are opaque identity, labels are display only. */
final class VenueLayout {
 public const MAX_SEATS=1200;
 /** Count reservations whose places cannot be resold. A contradiction after definitive failure
  * is a financial review, not a reinstated reservation after expiry. SQL aliases r/i are fixed. */
 public const OCCUPIED_SQL="(r.status='confirmed' OR (r.status='held' AND r.expires_at>?) OR ((i.state IN('prepared','dispatching','pending','unknown','review') OR i.review_required=1) AND NOT EXISTS(SELECT 1 FROM payment_observations o WHERE o.intent_id=i.id AND o.decision='failed')) OR (r.status='cancelled' AND (r.admitted_count>0 OR (SELECT COALESCE(SUM(CASE WHEN p.kind='receipt' THEN p.amount_irr ELSE -p.amount_irr END),0) FROM payment_entries p WHERE p.reservation_id=r.id)>0)))";
 private static function fields(array $b,array $names):void{if(count($b)!==count($names)||array_diff($names,array_keys($b)))throw new RuntimeException('invalid layout fields');}
 private static function id(mixed $v):string{if(!is_string($v)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v))throw new RuntimeException('invalid layout identifier');return $v;}
 private static function label(mixed $v,int $max=80):string{if(!is_string($v)||trim($v)!==$v||!preg_match('/\A[^\p{Cc}]{1,'.$max.'}\z/u',$v))throw new RuntimeException('invalid layout label');return $v;}
 private static function num(mixed $v,int $max,int $min=0):int{if(!is_int($v)||$v<$min||$v>$max)throw new RuntimeException('invalid layout coordinate or capacity');return $v;}
 private static function list(mixed $v,int $max,int $min=0):array{if(!is_array($v)||!array_is_list($v)||count($v)<$min||count($v)>$max)throw new RuntimeException('invalid layout list');return $v;}
 private static function unique(array &$seen,string $id):void{if(isset($seen[$id]))throw new RuntimeException('duplicate layout identity');$seen[$id]=true;}
 public static function inspect(array $layout):array{
  self::fields($layout,['sections','markers']);$ids=[];$cells=[];$labels=[];$targets=[];$places=[];$capacity=0;$count=0;
  foreach(self::list($layout['sections'],40,1) as $s){
   if(!is_array($s))throw new RuntimeException('invalid section');self::fields($s,['id','name','level','kind','capacity','x','y','rows']);$sid=self::id($s['id']);self::unique($ids,$sid);$name=self::label($s['name']);$level=self::label($s['level']);$labelKey=$level."\0".$name;self::unique($labels,$labelKey);
   $sx=self::num($s['x'],120);$sy=self::num($s['y'],80);$targets['section:'.$sid]=true;
   if($s['kind']==='general'){
    $cap=self::num($s['capacity'],100000,1);self::list($s['rows'],0);$capacity+=$cap;
    if($sx+4>121||$sy+2>81)throw new RuntimeException('invalid general area extent');for($x=$sx;$x<$sx+4;$x++)for($y=$sy;$y<$sy+2;$y++)self::unique($cells,$level."\0".$x.':'.$y);
    $places['section:'.$sid]=['id'=>'section:'.$sid,'kind'=>'general','section'=>$sid,'row'=>null,'capacity'=>$cap,'state'=>'available','label'=>$name];continue;
   }
   if($s['kind']!=='seated'||$s['capacity']!==0)throw new RuntimeException('invalid section kind');$rowLabels=[];
   foreach(self::list($s['rows'],100,1) as $r){
    if(!is_array($r))throw new RuntimeException('invalid row');self::fields($r,['id','label','x','y','seats']);$rid=self::id($r['id']);self::unique($ids,$rid);$rl=self::label($r['label'],24);self::unique($rowLabels,$rl);$rx=self::num($r['x'],120);$ry=self::num($r['y'],80);$targets['row:'.$rid]=true;$seatLabels=[];
    foreach(self::list($r['seats'],100,1) as $t){
     if(!is_array($t))throw new RuntimeException('invalid seat');self::fields($t,['id','number','offset','state']);$tid=self::id($t['id']);self::unique($ids,$tid);$n=self::label($t['number'],16);self::unique($seatLabels,$n);$x=self::num($t['offset'],120)+$rx;if($x>120)throw new RuntimeException('invalid seat position');self::unique($cells,$level."\0".$x.':'.$ry);
     if(!in_array($t['state'],['available','blocked','unavailable'],true)||++$count>self::MAX_SEATS)throw new RuntimeException('invalid seat state or count');$cap=$t['state']==='available'?1:0;$capacity+=$cap;$targets['seat:'.$tid]=true;
     $places['seat:'.$tid]=['id'=>'seat:'.$tid,'kind'=>'seated','section'=>$sid,'row'=>$rid,'capacity'=>$cap,'state'=>$t['state'],'label'=>$name.' / '.$rl.' / '.$n];
    }
   }
  }
  foreach(self::list($layout['markers'],40) as $m){if(!is_array($m))throw new RuntimeException('invalid marker');self::fields($m,['kind','label','level','x','y','width','height']);if(!in_array($m['kind'],['stage','entrance','exit','aisle'],true))throw new RuntimeException('invalid marker');self::label($m['label']);self::label($m['level']);$x=self::num($m['x'],120);$y=self::num($m['y'],80);$w=self::num($m['width'],121,1);$h=self::num($m['height'],81,1);if($x+$w>121||$y+$h>81)throw new RuntimeException('invalid marker extent');foreach($cells as $cell=>$unused){$prefix=$m['level']."\0";if(!str_starts_with($cell,$prefix))continue;[$cx,$cy]=array_map('intval',explode(':',substr($cell,strlen($prefix))));if($cx>=$x&&$cx<$x+$w&&$cy>=$y&&$cy<$y+$h)throw new RuntimeException('marker overlaps seating');}}
  if($capacity<1||$capacity>100000)throw new RuntimeException('invalid layout capacity');
  return ['capacity'=>$capacity,'seats'=>$count,'targets'=>$targets,'places'=>$places];
 }
 /** Stable group selection contract, independent of browser, labels and client prices. */
 public static function normalizeSelection(array $selection):array{
  $out=[];$qty=0;foreach(self::list($selection,1240,1) as $p){if(!is_array($p))throw new RuntimeException('invalid seat selection');self::fields($p,['place','quantity']);$k=$p['place'];$n=$p['quantity'];if(!is_string($k)||!preg_match('/^(seat|section):[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$k)||isset($out[$k])||!is_int($n)||$n<1||$n>100000||$qty+$n>100000)throw new RuntimeException('invalid seat selection');$out[$k]=$n;$qty+=$n;}
  ksort($out,SORT_STRING);return $out;
 }
 public static function selection(array $info,array $resolved,array $selection,array $occupied):array{
  $places=[];$lines=[];$qty=0;foreach($selection as $key=>$n){$p=$info['places'][$key]??null;$t=$resolved[$key]??null;if(!$p||!$t||$p['state']!=='available'||$n>$p['capacity'])throw new RuntimeException('invalid or blocked place');if(($occupied[$key]??0)+$n>$p['capacity'])throw new RuntimeException('place unavailable');$tid=$t['type'];$price=(int)$t['price_irr'];if(!isset($lines[$tid]))$lines[$tid]=['quantity'=>0,'price'=>$price];if($lines[$tid]['price']!==$price)throw new RuntimeException('tariff mismatch');$lines[$tid]['quantity']+=$n;$qty+=$n;$places[]=['key'=>$key,'quantity'=>$n,'type'=>$tid,'label'=>$p['label']];}
  if($qty+array_sum($occupied)>$info['capacity'])throw new RuntimeException('capacity insufficient');ksort($lines,SORT_STRING);return ['places'=>$places,'lines'=>$lines,'quantity'=>$qty];
 }
 /** Return canonical assignment and effective tariff IDs. Every assigned type is validated against this event. */
 public static function prices(array $info,string $base,array $rules,array $tariffs):array{
  self::id($base);if(!isset($tariffs[$base]))throw new RuntimeException('invalid base tariff');$map=[];
  foreach(self::list($rules,count($info['targets'])) as $r){if(!is_array($r))throw new RuntimeException('invalid tariff rule');self::fields($r,['target','type']);$t=$r['target'];$type=self::id($r['type']);if(!is_string($t)||!isset($info['targets'][$t],$tariffs[$type])||isset($map[$t]))throw new RuntimeException('invalid tariff rule');$map[$t]=$type;}
  ksort($map,SORT_STRING);$normalized=[];foreach($map as $t=>$type)$normalized[]=['target'=>$t,'type'=>$type];
  $resolved=[];foreach($info['places'] as $id=>$p){$type=$map[$id]??($p['row']!==null?($map['row:'.$p['row']]??null):null)??$map['section:'.$p['section']]??$base;$resolved[$id]=['type'=>$type,'price_irr'=>$tariffs[$type]];}
  return ['rules'=>$normalized,'resolved'=>$resolved];
 }
}

/** First deployable planning slice. No seating event can be scheduled, opened, published or held
 * until the independent allocation/payment/admission contract is qualified. Existing GA events unchanged. */
trait VenueCatalog {
 private ?bool $venueSchemaReady=null;
 public function venueSchema():bool{
  if($this->venueSchemaReady===null){$n=(int)$this->q("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN('venue_layouts','event_seating') AND ENGINE='InnoDB'")->fetchColumn();if($n!==0&&$n!==2)throw new RuntimeException('seating schema incomplete');$this->venueSchemaReady=$n===2;}return $this->venueSchemaReady;
 }
 private function requireVenueSchema():void{if(!$this->venueSchema())throw new RuntimeException('seating unavailable');}
 private function seatPlanningOnly(string $event):void{if($this->venueSchema()&&$this->row('SELECT event_id FROM event_seating WHERE event_id=?',[$event]))throw new RuntimeException('seating sales unavailable');}
 private function venueRow(string $id,int $revision,string $org):array{
  $r=$this->row('SELECT venue_id,revision,name,location,layout_json FROM venue_layouts WHERE venue_id=? AND revision=? AND org_id=?',[$id,$revision,$org]);if(!$r)throw new RuntimeException('forbidden');
  $layout=json_decode($r['layout_json'],true,32,JSON_THROW_ON_ERROR);$info=VenueLayout::inspect($layout);return ['id'=>$r['venue_id'],'revision'=>(int)$r['revision'],'name'=>$r['name'],'location'=>$r['location'],'layout'=>$layout,'capacity'=>$info['capacity']];
 }
 public function venues(string $actor,string $epoch):array{
  $this->requireVenueSchema();return $this->atomic(function()use($actor,$epoch){$u=$this->globalActor($actor,$epoch,'events.manage');$rows=$this->q('SELECT v.venue_id AS id,v.revision,v.name,v.location FROM venue_layouts v WHERE v.org_id=? AND v.revision=(SELECT MAX(x.revision) FROM venue_layouts x WHERE x.venue_id=v.venue_id) ORDER BY v.name,v.venue_id LIMIT 101',[$u['org_id']])->fetchAll(PDO::FETCH_ASSOC);if(count($rows)>100)throw new RuntimeException('venue limit');foreach($rows as &$v)$v['revision']=(int)$v['revision'];unset($v);return ['venues'=>$rows];});
 }
 public function venueDetail(string $actor,string $epoch,array $b):array{
  self::fields($b,['id','revision']);$this->requireVenueSchema();$id=self::id($b['id']);if(!is_int($b['revision'])||$b['revision']<1)throw new RuntimeException('invalid revision');return $this->atomic(function()use($actor,$epoch,$id,$b){$u=$this->globalActor($actor,$epoch,'events.manage');return $this->venueRow($id,$b['revision'],$u['org_id']);});
 }
 public function venueSave(string $actor,string $epoch,array $b):array{
  self::fields($b,['id','revision','name','location','layout','key']);$this->requireVenueSchema();$id=self::id($b['id']);$v=$b['revision'];$key=$b['key'];$name=$b['name'];$location=$b['location'];
  if(!is_int($v)||$v<0||$v>=2147483647||!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key)||!is_string($name)||!self::privateNote($name,160)||trim($name)!==$name||!is_string($location)||!self::privateNote($location,160)||trim($location)!==$location||!is_array($b['layout']))throw new RuntimeException('invalid venue');
  $info=VenueLayout::inspect($b['layout']);$json=json_encode($b['layout'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);if(strlen($json)>524288)throw new RuntimeException('layout limit');
  return $this->atomic(function()use($actor,$epoch,$id,$v,$key,$name,$location,$b,$info,$json){
   // Lock the installation IAM mutex then actor, same order as event creation. Serialize revisions across managers.
   $this->lockIamOrg($actor);$u=$this->globalActor($actor,$epoch,'events.manage');$this->managementGuard('venue-save',$actor,$key,$id,$v);$now=$this->moment();$prior=$this->idem('venue-save',$actor,$key,[$id,$v,$name,$location,$b['layout']],$now);if($prior!==null)return $prior;
   $r=$this->row('SELECT revision,org_id FROM venue_layouts WHERE venue_id=? ORDER BY revision DESC LIMIT 1',[$id]);if(($r&&(int)$r['revision']!==$v)||(!$r&&$v!==0)||($r&&$r['org_id']!==$u['org_id']))throw new RuntimeException('stale venue revision');
   if(!$r&&(int)$this->q('SELECT COUNT(DISTINCT venue_id) FROM venue_layouts WHERE org_id=?',[$u['org_id']])->fetchColumn()>=100)throw new RuntimeException('venue limit');
   $this->q('INSERT INTO venue_layouts(venue_id,revision,org_id,name,location,layout_json,created_by,created_at) VALUES(?,?,?,?,?,?,?,?)',[$id,$v+1,$u['org_id'],$name,$location,$json,$actor,$now]);
   $this->audit(['org_id'=>$u['org_id']],$actor,'venue.revision.created','venue',$id,$key,$now,['revision'=>$v+1,'capacity'=>$info['capacity']]);
   return $this->finish('venue-save',$actor,$key,['id'=>$id,'revision'=>$v+1,'capacity'=>$info['capacity']]);
  });
 }
 private function venueEventEditable(array $ev):void{if(!$this->editableTariffs($ev))throw new RuntimeException('immutable seating event');}
 private function venueTariffs(string $event):array{$out=[];foreach($this->tariffRows($event) as $t)if($t['enabled'])$out[$t['id']]=$t['price_irr'];return $out;}
 public function venueEvent(string $actor,string $epoch,array $b):array{
  self::fields($b,['event']);$this->requireVenueSchema();$event=self::id($b['event']);return $this->atomic(function()use($actor,$epoch,$event){$ev=$this->lockScope($actor,$epoch,$event,'events.manage');$r=$this->row('SELECT * FROM event_seating WHERE event_id=?',[$event]);$v=$r?$this->venueRow($r['venue_id'],(int)$r['layout_revision'],$ev['org_id']):null;$rules=$r?json_decode($r['rules_json'],true,32,JSON_THROW_ON_ERROR):[];return ['event'=>$event,'version'=>(int)$ev['version'],'editable'=>$this->editableTariffs($ev),'venue'=>$v,'base'=>$r['base_type_id']??null,'rules'=>$rules,'tariffs'=>$this->tariffRows($event),'sales_enabled'=>$this->seatSalesEnabled()];});
 }
 public function venueAttach(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','version','venue','revision','base','rules','key']);$this->requireVenueSchema();$event=self::id($b['event']);$venue=self::id($b['venue']);$base=self::id($b['base']);$v=$b['version'];$rev=$b['revision'];$key=$b['key'];if(!is_int($v)||$v<1||$v>=2147483647||!is_int($rev)||$rev<1||!is_array($b['rules'])||!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('invalid seating assignment');
  return $this->atomic(function()use($actor,$epoch,$event,$venue,$base,$v,$rev,$key,$b){$ev=$this->lockScope($actor,$epoch,$event,'events.manage');$this->managementGuard('event-seating',$actor,$key,$event,$v);$now=$this->moment();$old=$this->idem('event-seating',$actor,$key,[$event,$v,$venue,$rev,$base,$b['rules']],$now);if($old!==null)return $old;
   if((int)$ev['version']!==$v)throw new RuntimeException('stale event');$this->venueEventEditable($ev);$layout=$this->venueRow($venue,$rev,$ev['org_id']);$info=VenueLayout::inspect($layout['layout']);$rules=VenueLayout::prices($info,$base,$b['rules'],$this->venueTariffs($event))['rules'];
   $this->q('DELETE FROM event_seating WHERE event_id=?',[$event]);$this->q('INSERT INTO event_seating(event_id,venue_id,layout_revision,org_id,base_type_id,rules_json) VALUES(?,?,?,?,?,?)',[$event,$venue,$rev,$ev['org_id'],$base,json_encode($rules,JSON_THROW_ON_ERROR)]);
   $this->q('UPDATE events SET capacity=?,version=version+1 WHERE id=?',[$info['capacity'],$event]);$this->audit($ev,$actor,'event.seating.planned','event',$event,$key,$now,['venue'=>$venue,'revision'=>$rev,'capacity'=>$info['capacity']]);return $this->finish('event-seating',$actor,$key,['id'=>$event,'version'=>$v+1,'capacity'=>$info['capacity'],'sales_enabled'=>$this->seatSalesEnabled()]);
  });
 }
 /** Copy immutable map and tariff definitions, never bookings, codes or discounts. Target must be an unconfigured draft. */
 public function venueCopyPricing(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','version','source','key']);$this->requireVenueSchema();$event=self::id($b['event']);$source=self::id($b['source']);$v=$b['version'];$key=$b['key'];
  if($event===$source||!is_int($v)||$v<1||$v>=2147483647||!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('invalid seating copy');
  return $this->atomic(function()use($actor,$epoch,$event,$source,$v,$key){
   $ids=[$event,$source];sort($ids,SORT_STRING);$locked=[];foreach($ids as $id)$locked[$id]=$this->lockScope($actor,$epoch,$id,'events.manage');$ev=$locked[$event];$this->managementGuard('venue-copy-pricing',$actor,$key,$event,$v);$now=$this->moment();$prior=$this->idem('venue-copy-pricing',$actor,$key,[$event,$v,$source],$now);if($prior!==null)return $prior;
   if((int)$ev['version']!==$v)throw new RuntimeException('stale event');$this->venueEventEditable($ev);
   $target=$this->tariffRows($event);if(count($target)!==1||$target[0]['name']!=='بلیت عمومی'||$target[0]['quota']!==null||!$target[0]['enabled']||$this->row('SELECT event_id FROM event_seating WHERE event_id=?',[$event]))throw new RuntimeException('copy requires fresh draft');
   $a=$this->row('SELECT * FROM event_seating WHERE event_id=?',[$source]);if(!$a)throw new RuntimeException('seating unavailable');$layout=$this->venueRow($a['venue_id'],(int)$a['layout_revision'],$ev['org_id']);$info=VenueLayout::inspect($layout['layout']);$rules=json_decode($a['rules_json'],true,32,JSON_THROW_ON_ERROR);VenueLayout::prices($info,$a['base_type_id'],$rules,$this->venueTariffs($source));
   $this->q('DELETE FROM ticket_types WHERE id=? AND event_id=?',[$target[0]['id'],$event]);$ids=[];foreach($this->tariffRows($source) as $t){$id=self::uuid();$ids[$t['id']]=$id;$this->q('INSERT INTO ticket_types(id,event_id,name,price_irr,enabled,quota) VALUES(?,?,?,?,?,?)',[$id,$event,$t['name'],$t['price_irr'],$t['enabled']?1:0,$t['quota']]);}
   foreach($rules as &$rule)$rule['type']=$ids[$rule['type']];unset($rule);
   $this->q('INSERT INTO event_seating(event_id,venue_id,layout_revision,org_id,base_type_id,rules_json) VALUES(?,?,?,?,?,?)',[$event,$a['venue_id'],$a['layout_revision'],$ev['org_id'],$ids[$a['base_type_id']],json_encode($rules,JSON_THROW_ON_ERROR)]);
   $this->q('UPDATE events SET capacity=?,version=version+1 WHERE id=?',[$info['capacity'],$event]);$this->audit($ev,$actor,'event.seating.pricing_copied','event',$event,$key,$now,['source_event'=>$source,'revision'=>(int)$a['layout_revision'],'capacity'=>$info['capacity']]);return $this->finish('venue-copy-pricing',$actor,$key,['id'=>$event,'version'=>$v+1,'capacity'=>$info['capacity']]);
  });
 }
 public function venueDetach(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','version','capacity','key']);$this->requireVenueSchema();$event=self::id($b['event']);$v=$b['version'];$cap=$b['capacity'];$key=$b['key'];if(!is_int($v)||$v<1||$v>=2147483647||!is_int($cap)||$cap<1||$cap>100000||!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('invalid seating assignment');
  return $this->atomic(function()use($actor,$epoch,$event,$v,$cap,$key){$ev=$this->lockScope($actor,$epoch,$event,'events.manage');$this->managementGuard('event-seating-detach',$actor,$key,$event,$v);$now=$this->moment();$old=$this->idem('event-seating-detach',$actor,$key,[$event,$v,$cap],$now);if($old!==null)return $old;if((int)$ev['version']!==$v)throw new RuntimeException('stale event');$this->venueEventEditable($ev);if($this->q('DELETE FROM event_seating WHERE event_id=?',[$event])->rowCount()!==1)throw new RuntimeException('seating unavailable');$this->q('UPDATE events SET capacity=?,version=version+1 WHERE id=?',[$cap,$event]);$this->audit($ev,$actor,'event.seating.detached','event',$event,$key,$now,['capacity'=>$cap]);return $this->finish('event-seating-detach',$actor,$key,['id'=>$event,'version'=>$v+1,'capacity'=>$cap]);});
 }
}
