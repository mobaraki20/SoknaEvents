<?php
declare(strict_types=1);
namespace SoknaEvents\SharedHost;
use PDO; use PDOException; use RuntimeException; use Throwable; use DateTimeImmutable; use DateTimeZone;
require_once __DIR__.'/AutomaticOffers.php';
require_once __DIR__.'/EventCatalog.php';
require_once __DIR__.'/ImageCodec.php';
require_once __DIR__.'/VisualSnapshot.php';
require_once __DIR__.'/TicketKeyring.php';
require_once __DIR__.'/Appearance.php';
require_once __DIR__.'/ReadBoundary.php';
use SoknaEvents\TicketKeyring;
use SoknaEvents\VisualSnapshot;
require_once __DIR__.'/TicketCrypto.php';
use SoknaEvents\TicketCrypto;

/** Phase 1 direct-SQL alternative to the standard hold primitive with automatic offers. Not wired to HTTP.
 * Codes, manual discounts, confirmation, and other writers must be ported before activation.
 * Caller is a trusted server adapter; actor and epoch MUST originate in server-side session.
 */
final class TransactionCore {
 public const PUBLIC_AUDIT_ACTOR='00000000-0000-4000-8000-ffffffffffff';
 public const PUBLIC_AUDIT_NAME='__sokna_public_audit__';
 use EventCatalog, Appearance, ReadBoundary, VenueCatalog;
 public function __construct(private PDO $db,private bool $paymentCandidate=false,private bool $seatingSalesCandidate=false) {
  if(PHP_INT_SIZE!==8 || $db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql' || $db->inTransaction())throw new RuntimeException('unsupported connection');
  $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
  $db->setAttribute(PDO::ATTR_EMULATE_PREPARES,false);
  $v=(string)$db->query('SELECT VERSION()')->fetchColumn();
  $maria=stripos($v,'MariaDB')!==false;
  $normalized=preg_replace('/^5\.5\.5-/','',$v);
  if(!preg_match('/^\d+\.\d+\.\d+/',$normalized,$m)||version_compare($m[0],$maria?'10.6.0':'8.0.16','<'))throw new RuntimeException('unsupported database version');
  $db->exec("SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED");
  $db->exec("SET SESSION time_zone='+00:00'");
  $db->exec("SET NAMES utf8mb4 COLLATE utf8mb4_bin");
  $db->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO'");
  $db->exec("SET SESSION innodb_lock_wait_timeout=5");
  if(!$this->paymentCandidate&&(int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN('payment_intents','payment_observations')")->fetchColumn()>0)throw new RuntimeException('payment disabled');
 }
 private function q(string $sql,array $args=[]):\PDOStatement{$s=$this->db->prepare($sql);$s->execute($args);return $s;}
 private function row(string $sql,array $args=[]):?array{return $this->q($sql,$args)->fetch(PDO::FETCH_ASSOC)?:null;}
 private static function uuid():string{$b=random_bytes(16);$b[6]=chr((ord($b[6])&15)|64);$b[8]=chr((ord($b[8])&63)|128);return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($b),4));}
 private static function id(mixed $v):string{if(!is_string($v)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v))throw new RuntimeException('invalid identifier');return $v;}
 private static function field(mixed $v,int $max):string{if(!is_string($v)||trim($v)===''||strlen($v)>$max||!preg_match('//u',$v)||str_contains($v,"\0"))throw new RuntimeException('invalid field');return $v;}
 public function lookup(string $username):?array {
  if($username===''||strlen($username)>128)return null;
  $r=$this->row('SELECT id AS actor,password_hash AS hash,auth_epoch AS epoch FROM users WHERE username=? AND enabled=1 AND id<>?',[$username,self::PUBLIC_AUDIT_ACTOR]);
  if($r!==null)$r['epoch']=(string)$r['epoch'];return $r;
 }
 public function valid(string $actor,string $epoch):bool{
  self::id($actor);if($actor===self::PUBLIC_AUDIT_ACTOR)return false;
  $r=$this->row('SELECT auth_epoch FROM users WHERE id=? AND enabled=1',[$actor]);
  return $r!==null&&(string)$r['auth_epoch']===$epoch;
 }
 /** The constructor opt-in is trusted PHP composition only, not a request option.
  * Installed dispatch derives it solely from the verified active schema and exact DB catalog. */
 private function seatSalesEnabled():bool{return $this->seatingSalesCandidate&&$this->paymentCandidate&&$this->venueSchema()&&$this->allocationSchema();}
 private function allocationSchema():bool{return (int)$this->q("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='seat_allocations' AND ENGINE='InnoDB'")->fetchColumn()===1;}
 private function staffSeatInput(array &$b):?array{
  if(!array_key_exists('places',$b))return null;
  if(!$this->seatSalesEnabled())throw new RuntimeException('seating sales unavailable');
  if(array_key_exists('type',$b)||!is_array($b['places']))throw new RuntimeException('invalid fields');
  $selection=VenueLayout::normalizeSelection($b['places']);unset($b['places']);$b['type']=null;
  if(($b['quantity']??null)!==array_sum($selection))throw new RuntimeException('invalid quantity');
  return $selection;
 }
 public function holdStandard(string $actor,string $epoch,array $b):array {$selection=$this->staffSeatInput($b);return $this->hold($actor,$epoch,$b,null,null,null,null,$selection);}
 /** Internal allocation candidate, not an HTTP endpoint. The table is not in the release factory.
  * Ordinary writers and the event publication gate still reject planned seating. */
 public function holdAssigned(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','first','last','phone','source','places','key']);if(!is_array($b['places']))throw new RuntimeException('invalid seat selection');$selection=VenueLayout::normalizeSelection($b['places']);unset($b['places']);$b['type']=null;$b['quantity']=array_sum($selection);
  return $this->hold($actor,$epoch,$b,null,null,null,null,$selection);
 }
 /** Shared read-only inventory projection; writer calls under existing event lock. */
 private function seatingInventory(array $ev,string $moment):?array{
  if(!$this->venueSchema()||!$this->allocationSchema())return null;
  $event=$ev['id'];$a=$this->row('SELECT * FROM event_seating WHERE event_id=?',[$event]);if(!$a)return null;
  if(!$this->paymentCandidate)throw new RuntimeException('allocation candidate unavailable');
  $v=$this->venueRow($a['venue_id'],(int)$a['layout_revision'],$ev['org_id']);$info=VenueLayout::inspect($v['layout']);if($info['capacity']!==(int)$ev['capacity'])throw new RuntimeException('seating capacity mismatch');
  if($this->row('SELECT 1 FROM reservations r WHERE r.event_id=? AND r.quantity<>(SELECT COALESCE(SUM(x.quantity),0) FROM seat_allocations x WHERE x.reservation_id=r.id) LIMIT 1',[$event]))throw new RuntimeException('allocation history incomplete');
  $resolved=VenueLayout::prices($info,$a['base_type_id'],json_decode($a['rules_json'],true,32,JSON_THROW_ON_ERROR),$this->venueTariffs($event))['resolved'];
  // Single reservation per intent; event mutex serializes all writers. Keep ambiguous
  // payment and outstanding cancellation balance occupied, even after expiry.
  $rows=$this->q("SELECT x.place_key,x.ticket_type_id,SUM(x.quantity) AS occupied,SUM(CASE WHEN r.status='confirmed' THEN x.quantity ELSE 0 END) AS sold FROM seat_allocations x JOIN reservations r ON r.id=x.reservation_id LEFT JOIN payment_intents i ON i.reservation_id=r.id WHERE x.event_id=? AND ".VenueLayout::OCCUPIED_SQL." GROUP BY x.place_key,x.ticket_type_id",[$event,$moment])->fetchAll(PDO::FETCH_ASSOC);
  $occupied=[];$sold=[];$used=[];foreach($rows as $r){$k=$r['place_key'];$t=$r['ticket_type_id'];$occupied[$k]=($occupied[$k]??0)+(int)$r['occupied'];$sold[$k]=($sold[$k]??0)+(int)$r['sold'];$used[$t]=($used[$t]??0)+(int)$r['occupied'];if(!isset($info['places'][$k])||$occupied[$k]>$info['places'][$k]['capacity'])throw new RuntimeException('allocation capacity inconsistent');}
  $quotas=[];foreach($this->tariffRows($event) as $t)if($t['enabled'])$quotas[$t['id']]=$t['quota'];
  return compact('v','info','resolved','occupied','sold','used','quotas');
 }
 private function assignedSelection(array $ev,array $selection,string $moment):array{
  $data=$this->seatingInventory($ev,$moment);if(!$data)throw new RuntimeException('allocation candidate unavailable');
  $result=VenueLayout::selection($data['info'],$data['resolved'],$selection,$data['occupied']);
  foreach($result['lines'] as $tid=>$l){if(!array_key_exists($tid,$data['quotas']))throw new RuntimeException('invalid ticket type');$quota=$data['quotas'][$tid];if($quota!==null&&($data['used'][$tid]??0)+$l['quantity']>$quota)throw new RuntimeException('capacity insufficient');}
  return $result;
 }
 // Public geometry contains only layout and aggregate occupancy, never reservation/person identifiers.
 private function seatingView(array $ev,string $moment):?array{
  if(!$this->seatSalesEnabled())return null;$d=$this->seatingInventory($ev,$moment);if(!$d)return null;
  $places=[];foreach($d['info']['places'] as $k=>$p){$t=$d['resolved'][$k]['type'];$quota=$d['quotas'][$t];$remaining=max(0,$p['capacity']-($d['occupied'][$k]??0));if($quota!==null)$remaining=min($remaining,max(0,$quota-($d['used'][$t]??0)));$places[$k]=$p+['price_irr'=>$d['resolved'][$k]['price_irr'],'type'=>$t,'remaining'=>$remaining,'quota_remaining'=>$quota===null?null:max(0,$quota-($d['used'][$t]??0)),'occupied'=>$d['occupied'][$k]??0,'sold'=>$d['sold'][$k]??0];}
  return ['name'=>$d['v']['name'],'revision'=>$d['v']['revision'],'layout'=>$d['v']['layout'],'places'=>$places];
 }
 private function allocationLabels(string $event,string $res):array{
  if(!$this->allocationSchema())return [];
  $rows=$this->q('SELECT label_snapshot AS label,quantity FROM seat_allocations WHERE event_id=? AND reservation_id=? ORDER BY place_key',[$event,$res])->fetchAll(PDO::FETCH_ASSOC);foreach($rows as &$row)$row['quantity']=(int)$row['quantity'];unset($row);return $rows;
 }
 public function holdDiscount(string $actor,string $epoch,array $b,string $kind,int $value,string $reason):array {
  $reason=trim($reason);
  if(!is_string($b['key']??null)||!preg_match('/^[a-f0-9]{32}$/D',$b['key'])||!in_array($kind,['percent','fixed'],true)||$value<1||$value>100000000000000000||($kind==='percent'&&$value>99)||$reason===''||!preg_match('//u',$reason)||preg_match('/\p{Cc}/u',$reason)||!self::privateNote($reason,250))throw new RuntimeException('invalid discount');
  $selection=$this->staffSeatInput($b);return $this->hold($actor,$epoch,$b,[$kind,$value,$reason],null,null,null,$selection);
 }
 public function holdGuest(string $actor,string $epoch,array $b,string $category,?string $inviter,string $reason):array{
  $reason=trim($reason);$inviter=$inviter===null?null:trim($inviter);
  if(!is_string($b['key']??null)||!preg_match('/^[a-f0-9]{32}$/D',$b['key'])||!in_array($category,['free','invited'],true)||!self::privateNote($reason,250)||($category==='invited'&&($inviter===null||!self::privateNote($inviter,120)))||($category==='free'&&$inviter!==null))throw new RuntimeException('invalid complimentary request');
  $selection=$this->staffSeatInput($b);return $this->hold($actor,$epoch,$b,null,[$category,$inviter,$reason],null,null,$selection);
 }
 private static function privateNote(string $value,int $max):bool{return $value!==''&&preg_match('//u',$value)===1&&!preg_match('/\p{Cc}/u',$value)&&preg_match('/\A.{1,'. $max .'}\z/us',$value)===1;}
 public function holdCode(string $actor,string $epoch,array $b,string $code):array{
  if(!is_string($b['key']??null)||!preg_match('/^[a-f0-9]{32}$/D',$b['key'])||!preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/D',$code))throw new RuntimeException('invalid code request');
  $selection=$this->staffSeatInput($b);return $this->hold($actor,$epoch,$b,null,null,$code,null,$selection);
 }
 private function holdPrice(array $ev,array $tt,string $event,int $qty,string $moment,?array $manual,?array $guest,?string $code):array{
   return $this->priceLines($ev,$event,['single'=>['quantity'=>$qty,'price'=>(int)$tt['price_irr']]],$moment,$manual,$guest,$code);
 }
 private function priceLines(array $ev,string $event,array $lines,string $moment,?array $manual,?array $guest,?string $code):array{
   $gross=0;foreach($lines as $l)$gross+=$l['price']*$l['quantity'];$price=count($lines)===1?reset($lines)['price']:null;
   $offer=$manual===null&&$guest===null?AutomaticOffers::calculateLines($lines,(int)$ev['group_min'],(int)$ev['group_percent'],(int)$ev['gift_paid'],(int)$ev['gift_free']):null;
   $delta=$offer===null?0:(int)$offer['discount_irr'];
   if($offer!==null){if($delta<=0||$delta>=$gross)throw new RuntimeException('invalid offer amount');$offer['event_version']=(int)$ev['version'];}
   $manualAudit=null;
   if($manual!==null){[$kind,$value,$reason]=$manual;$delta=$kind==='fixed'?$value:intdiv($gross,100)*$value+intdiv(($gross%100)*$value,100);if($delta<1||$delta>=$gross)throw new RuntimeException('discount outside paid amount');$manualAudit=['kind'=>$kind,'value'=>(string)$value,'gross_irr'=>(string)$gross,'discount_irr'=>(string)$delta,'amount_irr'=>(string)($gross-$delta)];}
   $codeId=null;$codeApplied=null;
   if($guest!==null)$delta=$gross;
   if($code!==null){
    $coupon=$this->row("SELECT * FROM event_discount_codes WHERE event_id=? AND code=? AND enabled=1 AND expires_at>?",[$event,$code,$moment]);
    if(!$coupon)throw new RuntimeException('code unavailable');
    $pending=$this->paymentCandidate&&$this->seatSalesEnabled()&&$this->row('SELECT event_id FROM event_seating WHERE event_id=?',[$event])?" OR EXISTS(SELECT 1 FROM payment_intents pi WHERE pi.reservation_id=r.id AND (pi.state IN('prepared','dispatching','pending','unknown','review') OR pi.review_required=1))":"";
    $used=(int)$this->q("SELECT COUNT(*) FROM reservations r WHERE r.discount_code_id=? AND (r.status='confirmed' OR (r.status='held' AND r.expires_at>?) OR (r.status='cancelled' AND EXISTS(SELECT 1 FROM tickets t WHERE t.reservation_id=r.id))".$pending.")",[$coupon['id'],$moment])->fetchColumn();
    if($used>=(int)$coupon['max_uses'])throw new RuntimeException('code unavailable');
    $value=(int)$coupon['value'];$discount=$coupon['kind']==='fixed'?$value:intdiv($gross,100)*$value+intdiv(($gross%100)*$value,100);
    if($discount<=0||$discount>=$gross)throw new RuntimeException('invalid code amount');
    $codeApplied=$discount>$delta;
    if($codeApplied){$delta=$discount;$codeId=$coupon['id'];$offer=['kind'=>'code','code'=>$code,'code_id'=>$codeId,'discount_irr'=>(string)$delta,'event_version'=>(int)$ev['version'],'value'=>(string)$value,'value_kind'=>$coupon['kind']];}
   }
  return compact('price','gross','offer','delta','manualAudit','codeId','codeApplied');
 }
 /** Staff price preview has the same scope and pricing rules as hold, without
  * identity data, reservation, coupon consumption or idempotency write. */
 public function staffCodeQuote(string $actor,string $epoch,array $b):array{
  $selection=$this->staffSeatInput($b);self::fields($b,['event','type','quantity','code']);$event=self::id($b['event']);$type=$selection===null?self::id($b['type']):null;$qty=$b['quantity'];$code=$b['code'];
  if(!is_int($qty)||$qty<1||$qty>100000||($code!==null&&(!is_string($code)||!preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/D',$code))))throw new RuntimeException('invalid code request');
  return $this->atomic(function()use($actor,$epoch,$event,$type,$qty,$code,$selection){
   $ev=$this->lockScope($actor,$epoch,$event,'reservations.write');$moment=$this->moment();
   if(!in_array($ev['status'],['scheduled','active'],true)||$ev['registration_status']!=='open'||($ev['registration_from']!==null&&$ev['registration_from']>$moment)||($ev['registration_to']!==null&&$ev['registration_to']<=$moment))throw new RuntimeException('registration closed');
   if($selection===null){$this->seatPlanningOnly($event);$tt=$this->row('SELECT price_irr,quota FROM ticket_types WHERE id=? AND event_id=? AND enabled=1',[$type,$event]);if(!$tt)throw new RuntimeException('invalid ticket type');
    $occupied=(int)$this->q("SELECT COALESCE(SUM(quantity),0) FROM reservations WHERE event_id=? AND (status='confirmed' OR (status='held' AND expires_at>?))",[$event,$moment])->fetchColumn();
    $typeOccupied=(int)$this->q("SELECT COALESCE(SUM(i.quantity),0) FROM reservation_items i JOIN reservations r ON r.id=i.reservation_id WHERE i.ticket_type_id=? AND r.status IN('held','confirmed') AND (r.status='confirmed' OR r.expires_at>?)",[$type,$moment])->fetchColumn();
    if($occupied+$qty>(int)$ev['capacity']||($tt['quota']!==null&&$typeOccupied+$qty>(int)$tt['quota']))throw new RuntimeException('capacity insufficient');$p=$this->holdPrice($ev,$tt,$event,$qty,$moment,null,null,$code);
   }else{$assigned=$this->assignedSelection($ev,$selection,$moment);if($assigned['quantity']!==$qty)throw new RuntimeException('allocation quantity mismatch');$p=$this->priceLines($ev,$event,$assigned['lines'],$moment,null,null,$code);}
   return ['event'=>$event,'quantity'=>$qty,'gross_irr'=>(string)$p['gross'],'discount_irr'=>(string)$p['delta'],'amount_irr'=>(string)($p['gross']-$p['delta']),'code_applied'=>$p['codeApplied']];
  });
 }
 /** Quote is read-only and does not promise inventory. All conditions and price
  * are checked again under the existing event lock when creating the hold. */
 public function quotePublic(array $b):array{
  $selection=$this->staffSeatInput($b);self::fields($b,['event','type','quantity','code']);$event=self::id($b['event']);$type=$selection===null?self::id($b['type']):null;$qty=$b['quantity'];$code=$b['code'];
  if(!is_int($qty)||$qty<1||$qty>10||($code!==null&&(!is_string($code)||!preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/D',$code))))throw new RuntimeException('invalid fields');
  if($this->db->inTransaction())throw new RuntimeException('nested transaction');
  $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
  return $this->atomic(function()use($event,$type,$qty,$code,$selection){
   $moment=$this->moment();$ev=$this->row("SELECT e.* FROM events e JOIN event_public_content c ON c.event_id=e.id WHERE e.id=? AND c.visibility='public' AND c.publish_at<=? AND e.ends_at>?",[$event,$moment,$moment]);
   if(!$ev)throw new RuntimeException('public event unavailable');
   if($selection===null)$this->seatPlanningOnly($event);
   if(!in_array($ev['status'],['scheduled','active'],true)||$ev['registration_status']!=='open'||($ev['registration_from']!==null&&$ev['registration_from']>$moment)||($ev['registration_to']!==null&&$ev['registration_to']<=$moment))throw new RuntimeException('registration closed');
   if($selection!==null){
    $assigned=$this->assignedSelection($ev,$selection,$moment);$p=$this->priceLines($ev,$event,$assigned['lines'],$moment,null,null,$code);$discounts=AutomaticOffers::allocateDiscount($assigned['lines'],$p['offer'],$p['delta']);
    $lines=[];foreach($assigned['lines'] as $id=>$l)$lines[]=['type'=>$id,'quantity'=>$l['quantity'],'unit_price_irr'=>(string)$l['price'],'discount_irr'=>(string)$discounts[$id]];
    return ['event_version'=>(int)$ev['version'],'quantity'=>$qty,'unit_price_irr'=>null,'gross_irr'=>(string)$p['gross'],'discount_irr'=>(string)$p['delta'],'amount_irr'=>(string)($p['gross']-$p['delta']),'discount_kind'=>$p['offer']['kind']??null,'code_applied'=>$p['codeApplied'],'gift_count'=>$p['offer']['gift_count']??null,'lines'=>$lines,'places'=>$assigned['places']];
   }
   $tt=$this->row('SELECT price_irr,quota FROM ticket_types WHERE id=? AND event_id=? AND enabled=1',[$type,$event]);if(!$tt)throw new RuntimeException('invalid ticket type');
   $occupied=(int)$this->q("SELECT COALESCE(SUM(quantity),0) FROM reservations WHERE event_id=? AND (status='confirmed' OR (status='held' AND expires_at>?))",[$event,$moment])->fetchColumn();
   $typeOccupied=(int)$this->q("SELECT COALESCE(SUM(i.quantity),0) FROM reservation_items i JOIN reservations r ON r.id=i.reservation_id WHERE i.ticket_type_id=? AND (r.status='confirmed' OR (r.status='held' AND r.expires_at>?))",[$type,$moment])->fetchColumn();
   if($occupied+$qty>(int)$ev['capacity']||($tt['quota']!==null&&$typeOccupied+$qty>(int)$tt['quota']))throw new RuntimeException('capacity insufficient');
   $p=$this->holdPrice($ev,$tt,$event,$qty,$moment,null,null,$code);
   return ['event_version'=>(int)$ev['version'],'quantity'=>$qty,'unit_price_irr'=>(string)$p['price'],'gross_irr'=>(string)$p['gross'],'discount_irr'=>(string)$p['delta'],'amount_irr'=>(string)($p['gross']-$p['delta']),'discount_kind'=>$p['offer']['kind']??null,'code_applied'=>$p['codeApplied']];
  });
 }
 /** Trusted server adapter only. No public route is enabled by this method.
  * The disabled, roleless audit actor must be provisioned separately before activation. */
 public function holdPublic(string $verifiedPhone,array $b):array{
  $selection=$this->staffSeatInput($b);self::fields($b,['event','type','first','last','quantity','key','event_version','expected_amount_irr','code']);
  if(!preg_match('/^\+989[0-9]{9}$/D',$verifiedPhone)||!is_int($b['quantity'])||$b['quantity']<1||$b['quantity']>10||!is_int($b['event_version'])||$b['event_version']<1||!is_string($b['key'])||!preg_match('/^[a-f0-9]{32}$/D',$b['key'])||!is_string($b['expected_amount_irr'])||!preg_match('/^(0|[1-9][0-9]{0,16}|100000000000000000)$/D',$b['expected_amount_irr']))throw new RuntimeException('invalid fields');
  foreach(['first','last'] as $k)if(!is_string($b[$k])||!self::privateNote($b[$k],256)||strlen($b[$k])>256||trim($b[$k])==='')throw new RuntimeException('invalid name');
  $code=$b['code'];if($code!==null&&(!is_string($code)||!preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/D',$code)))throw new RuntimeException('invalid code request');
  $quote=[$b['event_version'],$b['expected_amount_irr']];unset($b['event_version'],$b['expected_amount_irr'],$b['code']);
  $b['phone']=$verifiedPhone;$b['source']='web';
  return $this->hold(self::PUBLIC_AUDIT_ACTOR,'1',$b,null,null,$code,$quote,$selection);
 }
 /** A verified phone alone is not sufficient to retrieve another order.
  * Requires the original high-entropy request key and reservation ID. */
 public function publicReservation(string $phone,string $reservation,string $key):?array{
  self::id($reservation);
  return $this->readPublicReservation($phone,$reservation,$key);
 }
 /** Recover an ambiguous submission by the original random key and verified mobile.
  * Never enumerate reservations by mobile alone. */
 public function recoverPublicReservation(string $phone,string $key):?array{
  return $this->readPublicReservation($phone,null,$key);
 }
 private function readPublicReservation(string $phone,?string $reservation,string $key):?array{
  if(!preg_match('/^\+989[0-9]{9}$/D',$phone)||!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('invalid fields');
  if($this->db->inTransaction())throw new RuntimeException('nested transaction');
  $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
  return $this->atomic(function()use($phone,$reservation,$key){
   $idem=$this->row("SELECT response_safe_json FROM idempotency_records WHERE scope='public-hold' AND actor_key=? AND idem_key=? AND status='completed'",[self::PUBLIC_AUDIT_ACTOR,$key]);if(!$idem)return null;
   $old=json_decode($idem['response_safe_json'],true,16,JSON_THROW_ON_ERROR);
   $stored=$old['reservation_id']??null;
   if(!is_string($stored)||($reservation!==null&&$stored!==$reservation))return null;
   $reservation=self::id($stored);
   $r=$this->row("SELECT id,event_id,status,expires_at,quantity,phone_snapshot FROM reservations WHERE id=? AND source='web' AND created_by IS NULL",[$reservation]);
   if(!$r||!is_string($r['phone_snapshot'])||!hash_equals($r['phone_snapshot'],$phone))return null;
   $amount=(string)$this->q('SELECT COALESCE(SUM(line_total_irr),0) FROM reservation_items WHERE reservation_id=?',[$reservation])->fetchColumn();
    $status=$r['status']==='held'&&$r['expires_at']<=$this->moment()?'expired':$r['status'];
   $seats=$this->allocationLabels($r['event_id'],$reservation);return ['reservation_id'=>$reservation,'event_id'=>$r['event_id'],'status'=>$status,'quantity'=>(int)$r['quantity'],'amount_irr'=>$amount]+($seats?['seats'=>$seats]:[]);
  });
 }
 private function hold(string $actor,string $epoch,array $b,?array $manual,?array $guest,?string $code,?array $publicQuote=null,?array $seatSelection=null):array {
  self::id($actor);
  $fields=['event','type','first','last','phone','source','quantity','key'];
  if(array_diff($fields,array_keys($b))||array_diff(array_keys($b),$fields))throw new RuntimeException('invalid fields');
  $event=self::id($b['event']);$type=$seatSelection===null?self::id($b['type']):null;
  $first=self::field($b['first'],256);$last=self::field($b['last'],256);
  $phone=$b['phone']===null?null:self::field($b['phone'],64);$source=$b['source'];$qty=$b['quantity'];$key=self::field($b['key'],128);
  if(!in_array($source,$publicQuote===null?['whatsapp','instagram','phone','in_person','other']:['web'],true)||!is_int($qty)||$qty<1||$qty>100000)throw new RuntimeException('invalid fields');
  $common=[$event,$type,$first,$last,$phone,$source,$qty];
  $args=match(true){$manual!==null=>['manual-discount-v1',...$common,...$manual],$guest!==null=>['complimentary-v1',...$common,...$guest],$code!==null=>['discount-code-v1',...$common,$code],default=>$common};
  if($publicQuote!==null)$args=['public-hold-v1',...$args,...$publicQuote];
  if($seatSelection!==null){if(($manual!==null||$guest!==null||$code!==null||$publicQuote!==null)&&!$this->seatSalesEnabled())throw new RuntimeException('allocation candidate unavailable');$args=['assigned-hold-v1',...$args,$seatSelection];}
  $scope=$publicQuote===null?'hold':'public-hold';
  $fingerprint=hash('sha256',json_encode($args,JSON_THROW_ON_ERROR));
  if($this->db->inTransaction())throw new RuntimeException('nested transaction');
  $this->db->beginTransaction();
  try{
   // New portable writers must lock the user, then event, then dependent rows.
   // IAM writers must acquire user locks before mutating role/scope/epoch.
   $user=$this->row('SELECT enabled,auth_epoch,org_id,username FROM users WHERE id=? FOR UPDATE',[$actor]);
   if($publicQuote===null){if(!$user||$actor===self::PUBLIC_AUDIT_ACTOR||(int)$user['enabled']!==1||(string)$user['auth_epoch']!==$epoch)throw new RuntimeException('unauthorized');}
   elseif(!$user||$actor!==self::PUBLIC_AUDIT_ACTOR||$user['username']!==self::PUBLIC_AUDIT_NAME||(int)$user['enabled']!==0||(string)$user['auth_epoch']!=='1'||$this->row('SELECT 1 FROM user_roles WHERE user_id=? LIMIT 1',[$actor])||$this->row('SELECT 1 FROM event_access WHERE user_id=? LIMIT 1',[$actor]))throw new RuntimeException('public checkout unavailable');
   $ev=$this->row('SELECT * FROM events WHERE id=? FOR UPDATE',[$event]);
   if(!$ev||$ev['org_id']!==$user['org_id'])throw new RuntimeException('forbidden');
   if($publicQuote===null&&!$this->row('SELECT 1 FROM event_access ea JOIN user_roles ur ON ur.user_id=ea.user_id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ea.user_id=? AND ea.event_id=? AND rp.permission=? LIMIT 1',[$actor,$event,'reservations.write']))throw new RuntimeException('forbidden');
   if($seatSelection===null)$this->seatPlanningOnly($event);
   if($manual!==null)$this->requirePermission($actor,$event,'reservations.discount');
   if($guest!==null)$this->requirePermission($actor,$event,'reservations.complimentary');
   if($publicQuote===null)$this->guardRegistration($actor,match(true){$manual!==null=>'/api/discount-hold',$guest!==null=>'/api/guest-hold',$code!==null=>'/api/code-hold',default=>'/api/hold'},$event,$key,null);
   $moment=(string)$this->q('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
   try{$this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at) VALUES(?,?,?,?,'in_progress',?)",[$scope,$actor,$key,$fingerprint,$moment]);}
   catch(PDOException $e){
    if(($e->errorInfo[1]??null)!==1062)throw $e;
    $old=$this->row("SELECT request_hash,status,response_safe_json FROM idempotency_records WHERE scope=? AND actor_key=? AND idem_key=? FOR UPDATE",[$scope,$actor,$key]);
    if(!$old||!hash_equals($old['request_hash'],$fingerprint))throw new RuntimeException('idempotency mismatch');
    if($old['status']!=='completed')throw new RuntimeException('idempotency review required');
    $response=json_decode($old['response_safe_json'],true,16,JSON_THROW_ON_ERROR);$this->db->commit();return $response;
   }
   if($publicQuote!==null){
    if(!$this->row("SELECT 1 FROM event_public_content WHERE event_id=? AND visibility='public' AND publish_at<=?",[$event,$moment])||$ev['ends_at']<=$moment)throw new RuntimeException('public event unavailable');
    if((int)$ev['version']!==$publicQuote[0])throw new RuntimeException('quote changed');
    if($this->row("SELECT 1 FROM reservations WHERE event_id=? AND source='web' AND phone_snapshot=? AND status='held' AND expires_at>? LIMIT 1",[$event,$phone,$moment]))throw new RuntimeException('active public hold');
   }
   $tz=new DateTimeZone('UTC');$now=new DateTimeImmutable($moment,$tz);
   if(!in_array($ev['status'],['scheduled','active'],true)||$ev['registration_status']!=='open'||($ev['registration_from']!==null&&$now<new DateTimeImmutable($ev['registration_from'],$tz))||($ev['registration_to']!==null&&$now>=new DateTimeImmutable($ev['registration_to'],$tz)))throw new RuntimeException('registration closed');
   $assigned=null;$rid=self::uuid();
   if($seatSelection===null){
   $tt=$this->row('SELECT price_irr,quota FROM ticket_types WHERE id=? AND event_id=? AND enabled=1',[$type,$event]);
   if(!$tt)throw new RuntimeException('invalid ticket type');
   $occupied=(int)$this->q("SELECT COALESCE(SUM(quantity),0) FROM reservations WHERE event_id=? AND (status='confirmed' OR (status='held' AND expires_at>?))",[$event,$moment])->fetchColumn();
   $typeOccupied=(int)$this->q("SELECT COALESCE(SUM(i.quantity),0) FROM reservation_items i JOIN reservations r ON r.id=i.reservation_id WHERE i.ticket_type_id=? AND (r.status='confirmed' OR (r.status='held' AND r.expires_at>?))",[$type,$moment])->fetchColumn();
   if($occupied+$qty>(int)$ev['capacity']||($tt['quota']!==null&&$typeOccupied+$qty>(int)$tt['quota']))throw new RuntimeException('capacity insufficient');
   ['price'=>$price,'gross'=>$gross,'offer'=>$offer,'delta'=>$delta,'manualAudit'=>$manualAudit,'codeId'=>$codeId,'codeApplied'=>$codeApplied]=$this->holdPrice($ev,$tt,$event,$qty,$moment,$manual,$guest,$code);
    $lines=[$type=>['quantity'=>$qty,'price'=>$price]];$discounts=[$type=>$delta];
   }else{
    $assigned=$this->assignedSelection($ev,$seatSelection,$moment);if($assigned['quantity']!==$qty)throw new RuntimeException('allocation quantity mismatch');$lines=$assigned['lines'];$gross=0;foreach($lines as $l)$gross+=$l['price']*$l['quantity'];
    ['gross'=>$gross,'offer'=>$offer,'delta'=>$delta,'manualAudit'=>$manualAudit,'codeId'=>$codeId,'codeApplied'=>$codeApplied]=$this->priceLines($ev,$event,$lines,$moment,$manual,$guest,$code);$discounts=AutomaticOffers::allocateDiscount($lines,$offer,$delta);$price=$gross===0?0:1;
   }
   $amount=$gross-$delta;if($publicQuote!==null&&(string)$amount!==$publicQuote[1])throw new RuntimeException('quote changed');
   $expires=$now->modify($publicQuote===null?'+24 hours':'+15 minutes')->format('Y-m-d H:i:s.u');
   $this->q("INSERT INTO reservations(id,event_id,booking_code,first_name_snapshot,last_name_snapshot,phone_snapshot,source,category,status,quantity,expires_at,version,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,'held',?,?,1,?,?)",[$rid,$event,'EV-'.str_replace('-','',$rid),$first,$last,$phone,$source,$guest!==null?$guest[0]:($price===0?'free':'paid'),$qty,$expires,$publicQuote===null?$actor:null,$moment]);
   foreach($lines as $tid=>$l){$d=$discounts[$tid];$this->q('INSERT INTO reservation_items(id,reservation_id,event_id,ticket_type_id,quantity,unit_price_irr,discount_irr,line_total_irr) VALUES(?,?,?,?,?,?,?,?)',[self::uuid(),$rid,$event,$tid,$l['quantity'],$l['price'],$d,$l['quantity']*$l['price']-$d]);}
   if($assigned!==null)foreach($assigned['places'] as $p)$this->q('INSERT INTO seat_allocations(reservation_id,event_id,place_key,ticket_type_id,quantity,label_snapshot) VALUES(?,?,?,?,?,?)',[$rid,$event,$p['key'],$p['type'],$p['quantity'],$p['label']]);
   $response=['reservation_id'=>$rid,'status'=>'held','amount_irr'=>(string)$amount,'quantity'=>$qty];
   $this->audit($ev,$actor,$publicQuote===null?'reservation.held':'public.reservation.held','reservation',$rid,$key,$moment);
   if($publicQuote!==null)$response['expires_at']=self::iso($expires);
   if($offer!==null){
    $json=json_encode($offer,JSON_THROW_ON_ERROR);
    $this->q('UPDATE reservations SET automatic_offer=?,discount_code_id=? WHERE id=? AND event_id=?',[$json,$codeId,$rid,$event]);
    $response+=['gross_irr'=>(string)$gross,'discount_irr'=>(string)$delta,'automatic_offer'=>$offer];
    $this->audit($ev,$actor,$codeApplied===true?'reservation.discount_code':'reservation.automatic_offer','reservation',$rid,$key,$moment,$offer);
   }
   if($codeApplied!==null)$response['code_applied']=$codeApplied;
   if($guest!==null){$this->q('UPDATE reservations SET inviter_name=?,complimentary_reason=? WHERE id=? AND event_id=?',[$guest[1],$guest[2],$rid,$event]);$this->audit($ev,$actor,'reservation.complimentary','reservation',$rid,$key,$moment,['category'=>$guest[0],'amount_irr'=>'0']);}
   if($manualAudit!==null){
    $this->q('UPDATE reservations SET manual_discount_reason=? WHERE id=? AND event_id=?',[$manual[2],$rid,$event]);
    $response+=['gross_irr'=>(string)$gross,'discount_irr'=>(string)$delta];
    $this->audit($ev,$actor,'reservation.manual_discount','reservation',$rid,$key,$moment,$manualAudit);
   }
   $this->q("UPDATE idempotency_records SET status='completed',response_safe_json=? WHERE scope=? AND actor_key=? AND idem_key=?",[json_encode($response,JSON_THROW_ON_ERROR),$scope,$actor,$key]);
   $this->db->commit();return $response;
  }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
 }

 /** Version-checked event offer update; no edits to historical reservation prices. */
 public function setOffers(string $actor,string $epoch,string $event,int $version,int $min,int $percent,int $paid,int $free,?string $receiptKey=null):array{
  $receiptKey=$this->managementKey($receiptKey);self::id($actor);self::id($event);
  if($version<1||!AutomaticOffers::valid($min,$percent,$paid,$free))throw new RuntimeException('invalid offer');
  if($this->db->inTransaction())throw new RuntimeException('nested transaction');
  $this->db->beginTransaction();
  try{
   $u=$this->row('SELECT enabled,auth_epoch,org_id FROM users WHERE id=? FOR UPDATE',[$actor]);
   if(!$u||(int)$u['enabled']!==1||(string)$u['auth_epoch']!==$epoch)throw new RuntimeException('unauthorized');
   $ev=$this->row('SELECT * FROM events WHERE id=? FOR UPDATE',[$event]);
   if(!$ev||$ev['org_id']!==$u['org_id']||!$this->row("SELECT 1 FROM event_access ea JOIN user_roles ur ON ur.user_id=ea.user_id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ea.user_id=? AND ea.event_id=? AND rp.permission='events.manage' LIMIT 1",[$actor,$event]))throw new RuntimeException('forbidden');
   $prior=$this->managementStart('manage-offers',$actor,$receiptKey,$event,$version,[$event,$version,$min,$percent,$paid,$free]);if($prior!==null){$this->db->commit();return $prior;}
   if((int)$ev['version']!==$version||!in_array($ev['status'],['draft','scheduled'],true))throw new RuntimeException('stale or immutable event');
   $new=$version+1;$this->q('UPDATE events SET group_min=?,group_percent=?,gift_paid=?,gift_free=?,version=? WHERE id=?',[$min,$percent,$paid,$free,$new,$event]);
   $after=json_encode(['group_min'=>$min,'group_percent'=>$percent,'gift_paid'=>$paid,'gift_free'=>$free,'version'=>$new],JSON_THROW_ON_ERROR);
   $this->q("INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at,safe_after_json) VALUES(?,?,?,'event.offers','event',?,?,UTC_TIMESTAMP(6),?)",[self::uuid(),$ev['org_id'],$actor,$event,self::uuid(),$after]);
   $response=$this->managementFinish('manage-offers',$actor,$receiptKey,['id'=>$event,'version'=>$new]);$this->db->commit();return $response;
  }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
 }

 private function requirePermission(string $actor,string $event,string $permission):void{
  if(!$this->row('SELECT 1 FROM event_access ea JOIN user_roles ur ON ur.user_id=ea.user_id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ea.user_id=? AND ea.event_id=? AND rp.permission=? LIMIT 1',[$actor,$event,$permission]))throw new RuntimeException('forbidden');
 }
 private function lockScope(string $actor,string $epoch,string $event,string $permission):array{
  self::id($actor);self::id($event);
  $u=$this->row('SELECT enabled,auth_epoch,org_id FROM users WHERE id=? FOR UPDATE',[$actor]);
  if(!$u||(int)$u['enabled']!==1||(string)$u['auth_epoch']!==$epoch)throw new RuntimeException('unauthorized');
  $ev=$this->row('SELECT * FROM events WHERE id=? FOR UPDATE',[$event]);
  if(!$ev||$ev['org_id']!==$u['org_id'])throw new RuntimeException('forbidden');
  $this->requirePermission($actor,$event,$permission);return $ev;
 }
 private function atomic(callable $fn):mixed{
  if($this->db->inTransaction())throw new RuntimeException('nested transaction');
  $this->db->beginTransaction();try{$r=$fn();$this->db->commit();return $r;}catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
 }
 private function idem(string $scope,string $actor,string $key,array $args,string $moment):?array{
  $hash=hash('sha256',json_encode($args,JSON_THROW_ON_ERROR));
  try{$this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at) VALUES(?,?,?,?,'in_progress',?)",[$scope,$actor,$key,$hash,$moment]);return null;}
  catch(PDOException $e){if((int)($e->errorInfo[1]??0)!==1062)throw $e;}
  $old=$this->row('SELECT request_hash,status,response_safe_json FROM idempotency_records WHERE scope=? AND actor_key=? AND idem_key=? FOR UPDATE',[$scope,$actor,$key]);
  if(!$old||!hash_equals($old['request_hash'],$hash))throw new RuntimeException('idempotency mismatch');
  if($old['status']!=='completed')throw new RuntimeException('idempotency review required');
  return json_decode($old['response_safe_json'],true,32,JSON_THROW_ON_ERROR);
 }
 private function finish(string $scope,string $actor,string $key,array $response):array{
  $this->q("UPDATE idempotency_records SET status='completed',response_safe_json=? WHERE scope=? AND actor_key=? AND idem_key=?",[json_encode($response,JSON_THROW_ON_ERROR),$scope,$actor,$key]);return $response;
 }
 /** Optional management receipts use the existing transactional idempotency ledger.
  * A missing receipt is UNKNOWN, never evidence that a write did not happen. */
 private function managementKey(?string $key):?string{if($key!==null&&!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('invalid fields');return $key;}
 private ?string $managementWireDigest=null;
 /** Trusted HTTP adapter; never a digest supplied by the executing client. */
 public function managementWire(string $path,string $raw):void{$this->managementWireDigest=hash('sha256',$path."\n".$raw);}
 private function managementGuard(string $scope,string $actor,?string $key,string $id,int $version,bool $requireRegistration=false):void{
  $m=$this->pendingManagement($actor);if($m!==null){$identity=$m;unset($identity['digest']);if($key===null||$identity!==['key'=>$key,'scope'=>$scope,'id'=>$id,'version'=>$version])throw new RuntimeException('pending management');if(isset($m['digest'])&&($this->managementWireDigest===null||!hash_equals($m['digest'],$this->managementWireDigest)))throw new RuntimeException('idempotency mismatch');}
  if($requireRegistration&&$key!==null&&$m===null&&!$this->row('SELECT 1 FROM idempotency_records WHERE scope=? AND actor_key=? AND idem_key=?',[$scope,$actor,$key]))throw new RuntimeException('pending management');
 }
 private function managementStart(string $scope,string $actor,?string $key,string $id,int $version,array $args):?array{$this->managementGuard($scope,$actor,$key,$id,$version,true);return $key===null?null:$this->idem($scope,$actor,$key,$args,$this->moment());}
 private function managementFinish(string $scope,string $actor,?string $key,array $response):array{return $key===null?$response:$this->finish($scope,$actor,$key,$response);}
 private const MANAGEMENT_SCOPES=['manage-save','manage-action','manage-tariff','manage-offers','manage-code','manage-media','venue-save','event-seating','event-seating-detach','venue-copy-pricing','event-cancellation'];
 private function managementMarker(array $b):array{
  self::fields($b,array_key_exists('digest',$b)?['key','scope','id','version','digest']:['key','scope','id','version']);if(array_key_exists('digest',$b)&&(!is_string($b['digest'])||!preg_match('/^[a-f0-9]{64}$/D',$b['digest'])))throw new RuntimeException('invalid fields');$key=$this->managementKey($b['key']);$scope=$b['scope'];$id=self::id($b['id']);$v=$b['version'];
  if($key===null||!in_array($scope,self::MANAGEMENT_SCOPES,true)||!is_int($v)||$v<0||$v>=2147483647||($v===0&&!in_array($scope,['manage-save','venue-save'],true)))throw new RuntimeException('invalid fields');
  return ['key'=>$key,'scope'=>$scope,'id'=>$id,'version'=>$v]+(isset($b['digest'])?['digest'=>$b['digest']]:[]);
 }
 private function managementTarget(string $actor,string $epoch,array $u,array $m):void{
  $scope=$m['scope'];$id=$m['id'];$v=$m['version'];
  if($scope==='venue-save'){$this->requireVenueSchema();$row=$this->row('SELECT org_id FROM venue_layouts WHERE venue_id=? ORDER BY revision DESC LIMIT 1',[$id]);if(($row&&$row['org_id']!==$u['org_id'])||(!$row&&$v!==0))throw new RuntimeException('forbidden');}
  else{if($scope!=='manage-save'||$v!==0||$this->row('SELECT id FROM events WHERE id=?',[$id]))$this->lockScope($actor,$epoch,$id,'events.manage');if($scope==='event-cancellation'){$this->requirePermission($actor,$id,'reservations.write');$this->requirePermission($actor,$id,'reservations.cancel');}}
 }
 /** One durable unresolved command per manager, using the existing ledger and
  * actor lock. No browser storage, customer data or request body is required. */
 private function pendingManagement(string $actor):?array{
  $rows=$this->q("SELECT idem_key,response_safe_json FROM idempotency_records WHERE scope='management-pending' AND actor_key=? AND status='in_progress' LIMIT 2",[$actor])->fetchAll(PDO::FETCH_ASSOC);
  if(count($rows)>1)throw new RuntimeException('invalid pending management');if(!$rows)return null;
  $m=$this->managementMarker(json_decode($rows[0]['response_safe_json'],true,16,JSON_THROW_ON_ERROR));if($m['key']!==$rows[0]['idem_key'])throw new RuntimeException('invalid pending management');return $m;
 }
 public function managementPending(string $actor,string $epoch):array{
  return $this->atomic(function()use($actor,$epoch){$u=$this->globalActor($actor,$epoch,'events.manage');$m=$this->pendingManagement($actor);if($m!==null){try{$this->managementTarget($actor,$epoch,$u,$m);}catch(RuntimeException $e){if($e->getMessage()==='forbidden')return ['pending'=>null,'restricted'=>true];throw $e;}}return ['pending'=>$m,'restricted'=>false];});
 }
 public function beginManagement(string $actor,string $epoch,array $b):array{
  $m=$this->managementMarker($b);
  return $this->atomic(function()use($actor,$epoch,$m){
   $u=$this->globalActor($actor,$epoch,'events.manage');$this->managementTarget($actor,$epoch,$u,$m);$prior=$this->pendingManagement($actor);
   if($prior!==null){if($prior!==$m)throw new RuntimeException('pending management');return ['pending'=>$m,'restricted'=>false];}
   if($this->row('SELECT 1 FROM idempotency_records WHERE actor_key=? AND idem_key=? AND scope=?',[$actor,$m['key'],$m['scope']]))throw new RuntimeException('idempotency mismatch');
   $this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at,response_safe_json) VALUES('management-pending',?,?,?,'in_progress',?,?)",[$actor,$m['key'],hash('sha256',json_encode($m,JSON_THROW_ON_ERROR)),$this->moment(),json_encode($m,JSON_THROW_ON_ERROR)]);
   return ['pending'=>$m,'restricted'=>false];
  });
 }
 private function managementOutcome(string $actor,string $epoch,array $u,array $row):array{
  $scope=$row['scope'];$r=json_decode($row['response_safe_json'],true,16,JSON_THROW_ON_ERROR);
  if($row['status']==='review'){
   if(!is_array($r)||($r['recorded']??null)!==false||($r['fenced']??null)!==true||($r['scope']??null)!==$scope)return ['recorded'=>false];
   $m=$this->managementMarker(['key'=>$row['idem_key'],'scope'=>$scope,'id'=>$r['id']??null,'version'=>$r['version']??null]);$this->managementTarget($actor,$epoch,$u,$m);return ['recorded'=>false,'fenced'=>true,'id'=>$m['id'],'scope'=>$scope,'version'=>$m['version']];
  }
  if($row['status']!=='completed')return ['recorded'=>false];
  $id=self::id($r['id']??null);$kind=$scope==='venue-save'?'venue':'event';$v=$r[$kind==='venue'?'revision':'version']??null;
  if(!is_int($v)||$v<1)throw new RuntimeException('invalid receipt');
  if($kind==='venue'){$this->requireVenueSchema();$this->venueRow($id,$v,$u['org_id']);}
  else{$this->lockScope($actor,$epoch,$id,'events.manage');if($scope==='event-cancellation'){$this->requirePermission($actor,$id,'reservations.write');$this->requirePermission($actor,$id,'reservations.cancel');}}
  return ['recorded'=>true,'id'=>$id,'kind'=>$kind,'version'=>$v,'scope'=>$scope];
 }
 public function managementReceipt(string $actor,string $epoch,array $b):array{
  self::fields($b,['key']);$key=$this->managementKey($b['key']);if($key===null)throw new RuntimeException('invalid fields');
  return $this->atomic(function()use($actor,$epoch,$key){
   $u=$this->globalActor($actor,$epoch,'events.manage');
   $rows=$this->q("SELECT scope,status,idem_key,response_safe_json FROM idempotency_records WHERE actor_key=? AND idem_key=? AND status IN('completed','review') AND scope IN('manage-save','manage-action','manage-tariff','manage-offers','manage-code','manage-media','venue-save','event-seating','event-seating-detach','venue-copy-pricing','event-cancellation') LIMIT 2",[$actor,$key])->fetchAll(PDO::FETCH_ASSOC);
   return count($rows)===1?$this->managementOutcome($actor,$epoch,$u,$rows[0]):['recorded'=>false];
  });
 }
 private function matchesManagement(array $r,array $m):bool{return ($r['id']??null)===$m['id']&&($r['scope']??null)===$m['scope']&&(($r['recorded']??null)===true?($r['version']??null)===$m['version']+1:($r['fenced']??null)===true&&($r['version']??null)===$m['version']);}
 /** Explicitly fence an unresolved, not-yet-committed management command. The same
  * actor and ledger PK serialize this with a delayed original request. A completed
  * receipt always wins; a fence is never labelled as a committed business write. */
 public function fenceManagement(string $actor,string $epoch,array $b):array{
  $m=$this->managementMarker($b);
  return $this->atomic(function()use($actor,$epoch,$m){
   $u=$this->globalActor($actor,$epoch,'events.manage');$this->managementTarget($actor,$epoch,$u,$m);
   if($this->pendingManagement($actor)!==$m)throw new RuntimeException('pending management');
   $scope=$m['scope'];$key=$m['key'];$prior=$this->row('SELECT scope,status,idem_key,response_safe_json FROM idempotency_records WHERE scope=? AND actor_key=? AND idem_key=? FOR UPDATE',[$scope,$actor,$key]);
   $fence=['recorded'=>false,'fenced'=>true,'id'=>$m['id'],'scope'=>$scope,'version'=>$m['version']];
   if($prior){$r=$this->managementOutcome($actor,$epoch,$u,$prior);return $this->matchesManagement($r,$m)?$r:['recorded'=>false];}
   $this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at,response_safe_json) VALUES(?,?,?,?,'review',?,?)",[$scope,$actor,$key,hash('sha256','management-fence:'.$scope.':'.$key),$this->moment(),json_encode($fence,JSON_THROW_ON_ERROR)]);
   return $fence;
  });
 }
 /** Release only the current actor's inaccessible marker. No target or receipt
  * details are exposed. A committed result is retained; an uncommitted key is
  * fenced before release. Actor lock serializes with the original writer. */
 public function releaseRestrictedManagement(string $actor,string $epoch):array{
  return $this->atomic(function()use($actor,$epoch){
   $u=$this->globalActor($actor,$epoch,'events.manage');$m=$this->pendingManagement($actor);if($m===null)return ['released'=>false];
   try{$this->managementTarget($actor,$epoch,$u,$m);throw new RuntimeException('pending management');}catch(RuntimeException $e){if($e->getMessage()!=='forbidden')throw $e;}
   $scope=$m['scope'];$key=$m['key'];$prior=$this->row('SELECT status FROM idempotency_records WHERE scope=? AND actor_key=? AND idem_key=? FOR UPDATE',[$scope,$actor,$key]);
   if(!$prior){$fence=['recorded'=>false,'fenced'=>true,'id'=>$m['id'],'scope'=>$scope,'version'=>$m['version']];$this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at,response_safe_json) VALUES(?,?,?,?,'review',?,?)",[$scope,$actor,$key,hash('sha256','management-fence:'.$scope.':'.$key),$this->moment(),json_encode($fence,JSON_THROW_ON_ERROR)]);}
   elseif(!in_array($prior['status'],['completed','review'],true))throw new RuntimeException('pending management');
   if($this->q("DELETE FROM idempotency_records WHERE scope='management-pending' AND actor_key=? AND idem_key=? AND status='in_progress'",[$actor,$key])->rowCount()!==1)throw new RuntimeException('pending management');
   return ['released'=>true];
  });
 }
 /** Only an exact committed receipt or an exact durable fence may release the
  * server marker. Re-reading a list can never acknowledge an operation. */
 public function acknowledgeManagement(string $actor,string $epoch,array $b):array{
  $m=$this->managementMarker($b);
  return $this->atomic(function()use($actor,$epoch,$m){
   $u=$this->globalActor($actor,$epoch,'events.manage');$this->managementTarget($actor,$epoch,$u,$m);$pending=$this->pendingManagement($actor);if($pending!==null&&$pending!==$m)throw new RuntimeException('pending management');
   $row=$this->row("SELECT scope,status,idem_key,response_safe_json FROM idempotency_records WHERE scope=? AND actor_key=? AND idem_key=? AND status IN('completed','review') FOR UPDATE",[$m['scope'],$actor,$m['key']]);
   if(!$row||!$this->matchesManagement($r=$this->managementOutcome($actor,$epoch,$u,$row),$m))throw new RuntimeException('pending management');
   if($pending!==null)$this->q("DELETE FROM idempotency_records WHERE scope='management-pending' AND actor_key=? AND idem_key=? AND status='in_progress'",[$actor,$m['key']]);
   return $r;
  });
 }
 private function audit(array $ev,string $actor,string $action,string $entity,string $id,string $key,string $moment,?array $after=null):void{
  $this->q('INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at,safe_after_json) VALUES(?,?,?,?,?,?,?,?,?)',[self::uuid(),$ev['org_id'],$actor,$action,$entity,$id,$key,$moment,$after===null?null:json_encode($after,JSON_THROW_ON_ERROR)]);
 }
 private function moment():string{return (string)$this->q('SELECT UTC_TIMESTAMP(6)')->fetchColumn();}
 private static function fields(array $b,array $required):void{if(array_diff($required,array_keys($b))||array_diff(array_keys($b),$required))throw new RuntimeException('invalid fields');}
 /** Durable staff sale intent in the existing transactional ledger. No customer fields
  * are retained in the marker. Lock order is actor -> event -> ledger/reservation. */
 private ?array $registrationWireIntent=null;
 private bool $registrationWireRequired=false;
 private const REGISTRATION_ROUTES=['/api/hold','/api/guest-hold','/api/discount-hold','/api/code-hold','/api/confirm'];
 private function registrationCommand(string $route,array $b):array{
  if(!in_array($route,self::REGISTRATION_ROUTES,true))throw new RuntimeException('invalid fields');
  $event=self::id($b['event']??null);$key=$b['key']??null;
  if(!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('invalid fields');
  $res=$route==='/api/confirm'?self::id($b['reservation']??null):null;
  $paid=$route==='/api/confirm'&&($b['amount_irr']??null)!=='0';
  return ['route'=>$route,'event'=>$event,'key'=>$key,'reservation'=>$res,'paid'=>$paid,'digest'=>hash('sha256',$route."\n".json_encode($b,JSON_THROW_ON_ERROR))];
 }
 /** Trusted web adapter supplies parsed wire command, not a client digest. Older
  * direct integrations retain their existing contract but cannot bypass a pending intent. */
 public function registrationWire(string $path,array $b,bool $required):void{
  $this->registrationWireRequired=$required&&in_array($path,self::REGISTRATION_ROUTES,true);$this->registrationWireIntent=null;
  if(in_array($path,self::REGISTRATION_ROUTES,true)&&is_string($b['key']??null)&&preg_match('/^[a-f0-9]{32}$/D',$b['key']))$this->registrationWireIntent=$this->registrationCommand($path,$b);
 }
 private function registrationMarker(string $actor,?string $key=null):?array{
  $rows=($key===null?$this->q("SELECT idem_key,request_hash,status,response_safe_json FROM idempotency_records WHERE scope='registration-pending' AND actor_key=? AND status='in_progress' LIMIT 2",[$actor]):$this->q("SELECT idem_key,request_hash,status,response_safe_json FROM idempotency_records WHERE scope='registration-pending' AND actor_key=? AND idem_key=?",[$actor,$key]))->fetchAll(PDO::FETCH_ASSOC);
  if(count($rows)>1)throw new RuntimeException('pending registration');if(!$rows)return null;
  $r=$rows[0];$m=json_decode($r['response_safe_json'],true,16,JSON_THROW_ON_ERROR);self::fields($m,['route','event','key','reservation','paid','digest']);
  if(!in_array($m['route'],self::REGISTRATION_ROUTES,true)||!is_string($m['key'])||!preg_match('/^[a-f0-9]{32}$/D',$m['key'])||$m['key']!==$r['idem_key']||!is_bool($m['paid'])||!is_string($m['digest'])||!preg_match('/^[a-f0-9]{64}$/D',$m['digest'])||!hash_equals($r['request_hash'],$m['digest']))throw new RuntimeException('pending registration');
  self::id($m['event']);if($m['route']==='/api/confirm')self::id($m['reservation']);elseif($m['reservation']!==null||$m['paid'])throw new RuntimeException('pending registration');
  return ['route'=>$m['route'],'event'=>$m['event'],'key'=>$m['key'],'reservation'=>$m['reservation'],'paid'=>$m['paid'],'digest'=>$m['digest'],'marker_status'=>$r['status']];
 }
 private function registrationAuthority(string $actor,string $epoch,array $m):void{
  $this->lockScope($actor,$epoch,$m['event'],$m['route']==='/api/confirm'?'reservations.confirm':'reservations.write');
  if($m['route']==='/api/guest-hold')$this->requirePermission($actor,$m['event'],'reservations.complimentary');
  if($m['route']==='/api/discount-hold')$this->requirePermission($actor,$m['event'],'reservations.discount');
  if($m['paid'])$this->requirePermission($actor,$m['event'],'payments.manual');
  if($m['reservation']!==null&&!$this->row('SELECT id FROM reservations WHERE id=? AND event_id=?',[$m['reservation'],$m['event']]))throw new RuntimeException('forbidden');
 }
 private function registrationScope(array $m):string{return $m['route']==='/api/confirm'?'manual-confirm':'hold';}
 private function registrationOutcome(string $actor,array $m):array{
  $r=$this->row('SELECT status,request_hash,response_safe_json FROM idempotency_records WHERE scope=? AND actor_key=? AND idem_key=? FOR UPDATE',[$this->registrationScope($m),$actor,$m['key']]);
  if(!$r){if($m['marker_status']!=='in_progress')throw new RuntimeException('pending registration');return ['state'=>'unknown'];}
  $v=json_decode($r['response_safe_json'],true,16,JSON_THROW_ON_ERROR);
  if($r['status']==='review'&&$v===['fenced'=>true]&&hash_equals($r['request_hash'],$m['digest']))return ['state'=>'fenced'];
  if($r['status']!=='completed'||!is_array($v)||$m['marker_status']==='review'||($v['status']??null)!==($m['route']==='/api/confirm'?'confirmed':'held'))throw new RuntimeException('pending registration');
  $res=self::id($v['reservation_id']??null);if($m['reservation']!==null&&$res!==$m['reservation'])throw new RuntimeException('pending registration');
  $row=$this->row('SELECT status,expires_at FROM reservations WHERE id=? AND event_id=?',[$res,$m['event']]);if(!$row)throw new RuntimeException('pending registration');
  $status=$row['status']==='held'&&$row['expires_at']!==null&&$row['expires_at']<=$this->moment()?'expired':$row['status'];
  return ['state'=>'committed','receipt'=>$v,'current_status'=>$status];
 }
 private function registrationProjection(array $m,array $out):array{unset($m['digest'],$m['marker_status']);return ['pending'=>$m,'restricted'=>false,'outcome'=>$out];}
 public function beginRegistration(string $actor,string $epoch,array $b):array{
  self::fields($b,['route','command']);if(!is_string($b['route'])||!is_array($b['command']))throw new RuntimeException('invalid fields');$m=$this->registrationCommand($b['route'],$b['command']);
  return $this->atomic(function()use($actor,$epoch,$m){
   $this->globalActor($actor,$epoch,'reservations.write');$this->registrationAuthority($actor,$epoch,$m);$active=$this->registrationMarker($actor);$old=$this->registrationMarker($actor,$m['key']);
   if($active!==null&&$active['key']!==$m['key'])throw new RuntimeException('pending registration');
   if($old!==null){$identity=$old;unset($identity['marker_status']);if($identity!==$m||$old['marker_status']!=='in_progress')throw new RuntimeException('idempotency mismatch');return $this->registrationProjection($old,$this->registrationOutcome($actor,$old));}
   if($this->row("SELECT 1 FROM idempotency_records WHERE scope IN('hold','manual-confirm') AND actor_key=? AND idem_key=?",[$actor,$m['key']]))throw new RuntimeException('idempotency mismatch');
   $this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at,response_safe_json) VALUES('registration-pending',?,?,?,'in_progress',?,?)",[$actor,$m['key'],$m['digest'],$this->moment(),json_encode($m,JSON_THROW_ON_ERROR)]);
   return $this->registrationProjection($m+['marker_status'=>'in_progress'],['state'=>'unknown']);
  });
 }
 public function registrationPending(string $actor,string $epoch):array{
  return $this->atomic(function()use($actor,$epoch){
   $this->globalActor($actor,$epoch,'reservations.write');$m=$this->registrationMarker($actor);if(!$m)return ['pending'=>null,'restricted'=>false,'outcome'=>null];
   try{$this->registrationAuthority($actor,$epoch,$m);}catch(RuntimeException $e){if($e->getMessage()==='forbidden')return ['pending'=>null,'restricted'=>true,'outcome'=>null];throw $e;}
   return $this->registrationProjection($m,$this->registrationOutcome($actor,$m));
  });
 }
 /** Explicit fence under the same actor lock as the writer. Absence of a receipt
  * alone is UNKNOWN. A terminal marker remains available for exact late reads. */
 public function reviewRegistration(string $actor,string $epoch,array $b):array{
  self::fields($b,['key','mode']);if(!is_string($b['key'])||!preg_match('/^[a-f0-9]{32}$/D',$b['key'])||!in_array($b['mode'],['read','ack','fence'],true))throw new RuntimeException('invalid fields');
  return $this->atomic(function()use($actor,$epoch,$b){
   $this->globalActor($actor,$epoch,'reservations.write');$m=$this->registrationMarker($actor,$b['key']);if(!$m)throw new RuntimeException('pending registration');$this->registrationAuthority($actor,$epoch,$m);$out=$this->registrationOutcome($actor,$m);
   if($b['mode']==='fence'&&$out['state']==='unknown'){
    $this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at,response_safe_json) VALUES(?,?,?,?,'review',?,?)",[$this->registrationScope($m),$actor,$m['key'],$m['digest'],$this->moment(),'{"fenced":true}']);$out=['state'=>'fenced'];
   }
   if($b['mode']!=='read'&&$out['state']!=='unknown'&&$m['marker_status']==='in_progress'){
    $status=$out['state']==='fenced'?'review':'completed';if($this->q("UPDATE idempotency_records SET status=? WHERE scope='registration-pending' AND actor_key=? AND idem_key=? AND status='in_progress'",[$status,$actor,$m['key']])->rowCount()!==1)throw new RuntimeException('pending registration');
   }
   return $this->registrationProjection($m,$out);
  });
 }
 /** Same user row is locked by every existing hold/confirm writer. A delayed
  * fenced command cannot mutate; a terminal committed key is exact replay only. */
 private function guardRegistration(string $actor,string $route,string $event,string $key,?string $res,bool $paid=false):void{
  $active=$this->registrationMarker($actor);if($active!==null&&$active['key']!==$key)throw new RuntimeException('pending registration');
  $m=$this->registrationMarker($actor,$key);if(!$m){if($this->registrationWireRequired)throw new RuntimeException('pending registration');return;}
  $status=$m['marker_status'];unset($m['marker_status']);
  if($m['route']!==$route||$m['event']!==$event||$m['reservation']!==$res||$m['paid']!==$paid||$this->registrationWireIntent!==$m)throw new RuntimeException('idempotency mismatch');
  if($status==='review')throw new RuntimeException('pending registration');
  if($status==='completed'&&!$this->row('SELECT 1 FROM idempotency_records WHERE scope=? AND actor_key=? AND idem_key=? AND status=\'completed\'',[$this->registrationScope($m),$actor,$key]))throw new RuntimeException('pending registration');
 }
 /** Resolve a lost response using the original actor's committed idempotency receipt.
  * Absence is not a verdict that a delayed request cannot still arrive. No writes or replay. */
 public function staffOperationReceipt(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','operation','key','reservation']);$event=self::id($b['event']);$op=$b['operation'];
  if(!in_array($op,['hold','confirm'],true)||!is_string($b['key'])||!preg_match('/^[a-f0-9]{32}$/D',$b['key'])||($op==='hold'&&$b['reservation']!==null))throw new RuntimeException('invalid fields');
  $expected=$op==='confirm'?self::id($b['reservation']):null;
  return $this->atomic(function()use($actor,$epoch,$event,$op,$b,$expected){
   $this->lockScope($actor,$epoch,$event,$op==='hold'?'reservations.write':'reservations.confirm');
   $receipt=$this->row("SELECT response_safe_json FROM idempotency_records WHERE scope=? AND actor_key=? AND idem_key=? AND status='completed'",[$op==='hold'?'hold':'manual-confirm',$actor,$b['key']]);
   if(!$receipt)return ['recorded'=>false];
   $v=json_decode($receipt['response_safe_json'],true,16,JSON_THROW_ON_ERROR);$res=self::id($v['reservation_id']??null);
   if($expected!==null&&$res!==$expected)return ['recorded'=>false];
   $r=$this->row('SELECT status,expires_at FROM reservations WHERE id=? AND event_id=?',[$res,$event]);
   if(!$r||($v['status']??null)!==($op==='hold'?'held':'confirmed'))return ['recorded'=>false];
   $status=$r['status']==='held'&&$r['expires_at']!==null&&$r['expires_at']<=$this->moment()?'expired':$r['status'];
   return ['recorded'=>true,'reservation_id'=>$res,'status'=>$status];
  });
 }
 public function confirmManual(string $actor,string $epoch,array $b,TicketCrypto $crypto):array{
  self::fields($b,['event','reservation','amount_irr','method','reference','key']);
  $event=self::id($b['event']);$res=self::id($b['reservation']);$key=self::field($b['key'],128);$amount=$b['amount_irr'];$method=$b['method'];
  $ref=$b['reference']===null?null:self::field($b['reference'],128);
  if(!is_string($amount)||!preg_match('/^(0|[1-9][0-9]{0,17})$/D',$amount)||(int)$amount>100000000000000000||!in_array($method,['cash','card_to_card','pos','none'],true))throw new RuntimeException('invalid request');
  return $this->atomic(function()use($actor,$epoch,$event,$res,$key,$amount,$method,$ref,$crypto){
   $ev=$this->lockScope($actor,$epoch,$event,'reservations.confirm');
   if($amount!=='0')$this->requirePermission($actor,$event,'payments.manual');
   $this->guardRegistration($actor,'/api/confirm',$event,$key,$res,$amount!=='0');
   $moment=$this->moment();$old=$this->idem('manual-confirm',$actor,$key,[$event,$res,$amount,$method,$ref],$moment);if($old!==null)return $old;
   $r=$this->row('SELECT * FROM reservations WHERE id=? AND event_id=? FOR UPDATE',[$res,$event]);
   if($this->paymentCandidate&&$this->row("SELECT 1 FROM payment_intents WHERE reservation_id=? AND state<>'failed'",[$res]))throw new RuntimeException('online payment requires reconciliation');
   return $this->finish('manual-confirm',$actor,$key,$this->commitConfirmation($ev,$r,$actor,$event,$res,$key,$amount,$method,$ref,'manual-confirm:'.$res,$crypto,$moment));
  });
 }

 private function commitConfirmation(array $ev,?array $r,string $actor,string $event,string $res,string $key,string $amount,string $method,?string $ref,string $source,TicketCrypto $crypto,string $moment):array{
   if(!$r||$r['status']!=='held'||$r['expires_at']===null||$r['expires_at']<=$moment)throw new RuntimeException('reservation not confirmable');
   if(!in_array($ev['status'],['scheduled','active'],true))throw new RuntimeException('event not confirmable');
   $occupied=(int)$this->q("SELECT COALESCE(SUM(quantity),0) FROM reservations WHERE event_id=? AND (status='confirmed' OR (status='held' AND expires_at>?))",[$event,$moment])->fetchColumn();
   if($occupied>(int)$ev['capacity'])throw new RuntimeException('capacity inconsistent');
   $items=$this->q('SELECT i.*,t.quota FROM reservation_items i JOIN ticket_types t ON t.id=i.ticket_type_id AND t.event_id=i.event_id WHERE i.reservation_id=? AND i.event_id=?',[$res,$event])->fetchAll(PDO::FETCH_ASSOC);
   $total=0;$qty=0;foreach($items as $i){$total+=(int)$i['line_total_irr'];$qty+=(int)$i['quantity'];
    if($i['quota']!==null&&(int)$this->q("SELECT COALESCE(SUM(j.quantity),0) FROM reservation_items j JOIN reservations rr ON rr.id=j.reservation_id WHERE j.ticket_type_id=? AND (rr.status='confirmed' OR (rr.status='held' AND rr.expires_at>?))",[$i['ticket_type_id'],$moment])->fetchColumn()>(int)$i['quota'])throw new RuntimeException('ticket quota inconsistent');
   }
   if($qty!==(int)$r['quantity']||(string)$total!==$amount||($r['category']==='paid'&&($total<=0||$method==='none'))||($r['category']!=='paid'&&($total!==0||$method!=='none')))throw new RuntimeException('amount or category mismatch');
   if($this->row('SELECT 1 FROM payment_entries WHERE reservation_id=? LIMIT 1',[$res])||$this->row('SELECT 1 FROM tickets WHERE reservation_id=? LIMIT 1',[$res]))throw new RuntimeException('existing financial or ticket history requires review');
   $brand=$this->row('SELECT b.* FROM active_brands a JOIN brand_profiles b ON b.id=a.brand_profile_id AND b.org_id=a.org_id WHERE a.org_id=?',[$ev['org_id']]);if(!$brand)throw new RuntimeException('active brand missing');
   if($total>0)$this->q("INSERT INTO payment_entries(id,reservation_id,kind,amount_irr,method,external_ref,source_key,actor_id,occurred_at) VALUES(?,?,'receipt',?,?,?,?,?,?)",[self::uuid(),$res,$amount,$method,$ref,$source,$actor,$moment]);
   $material=$crypto->issue($event,$res);$tid=self::uuid();
   $snapshot=['event_title'=>$ev['title'],'venue'=>$ev['venue'],'starts_at'=>(new DateTimeImmutable($ev['starts_at'],new DateTimeZone('UTC')))->format(DATE_ATOM),'first_name'=>$r['first_name_snapshot'],'last_name'=>$r['last_name_snapshot'],'quantity'=>$qty,'booking_code'=>$r['booking_code']];
   $this->q("INSERT INTO tickets(id,reservation_id,event_id,version,token_hash,token_ciphertext,key_version,brand_profile_id,display_snapshot_json,status,issued_at) VALUES(?,?,?,1,?,?,?,?,?,'active',?)",[$tid,$res,$event,$material['hash'],$material['ciphertext'],$material['version'],$brand['id'],json_encode($snapshot,JSON_THROW_ON_ERROR),$moment]);
   $this->q("UPDATE reservations SET status='confirmed',expires_at=NULL,version=version+1 WHERE id=?",[$res]);
   $this->audit($ev,$actor,$method==='online'?'public.payment.confirmed':'reservation.confirmed','reservation',$res,$key,$moment);
   return ['reservation_id'=>$res,'ticket_id'=>$tid,'status'=>'confirmed','amount_irr'=>$amount,'quantity'=>$qty];
 }
 /** Candidate-only methods; no external HTTP route or real provider. */
 private function paymentActor():array{
  if(!$this->paymentCandidate||!class_exists(\SoknaEvents\Payment\PaymentDecision::class))throw new RuntimeException('payment disabled');
  $actor=self::PUBLIC_AUDIT_ACTOR;$u=$this->row('SELECT * FROM users WHERE id=? FOR UPDATE',[$actor]);
  if(!$u||$u['username']!==self::PUBLIC_AUDIT_NAME||(int)$u['enabled']!==0||(string)$u['auth_epoch']!=='1'||$this->row('SELECT 1 FROM user_roles WHERE user_id=? LIMIT 1',[$actor])||$this->row('SELECT 1 FROM event_access WHERE user_id=? LIMIT 1',[$actor]))throw new RuntimeException('public checkout unavailable');
  return $u;
 }
 private static function payId(string $v):void{if(!preg_match('/^[a-f0-9]{32}$/D',$v))throw new RuntimeException('invalid payment identifier');}
 private static function payOpaque(string $v):void{if(!preg_match('/^[A-Za-z0-9._:-]{1,128}$/D',$v))throw new RuntimeException('invalid provider identifier');}
 private function paySafe(array $i):array{return ['intent'=>$i['id'],'reservation'=>$i['reservation_id'],'amount_irr'=>(string)$i['amount_irr'],'state'=>$i['state'],'review'=>(bool)$i['review_required']];}
 private function payLock(string $id):array{
  $u=$this->paymentActor();$link=$this->row('SELECT reservation_id FROM payment_intents WHERE id=?',[$id]);if(!$link)throw new RuntimeException('payment unavailable');
  $l=$this->row('SELECT event_id FROM reservations WHERE id=?',[$link['reservation_id']]);if(!$l)throw new RuntimeException('payment unavailable');
  $ev=$this->row('SELECT * FROM events WHERE id=? FOR UPDATE',[$l['event_id']]);
  if(!$ev||$ev['org_id']!==$u['org_id'])throw new RuntimeException('payment unavailable');
  $r=$this->row("SELECT * FROM reservations WHERE id=? AND event_id=? AND source='web' AND created_by IS NULL FOR UPDATE",[$link['reservation_id'],$ev['id']]);
  $i=$this->row('SELECT * FROM payment_intents WHERE id=? AND reservation_id=? FOR UPDATE',[$id,$link['reservation_id']]);
  if(!$r||!$i)throw new RuntimeException('payment unavailable');return [$ev,$r,$i];
 }
 /** Provider is chosen by trusted server adapter; amount is always read from the reservation. */
 public function preparePayment(string $phone,string $res,string $key,string $provider):array{
  self::id($res);self::payId($key);self::payOpaque($provider);if(!preg_match('/^\+989[0-9]{9}$/D',$phone))throw new RuntimeException('invalid fields');
  return $this->atomic(function()use($phone,$res,$key,$provider){
   $u=$this->paymentActor();$actor=self::PUBLIC_AUDIT_ACTOR;
   $old=$this->row("SELECT response_safe_json FROM idempotency_records WHERE scope='public-hold' AND actor_key=? AND idem_key=? AND status='completed'",[$actor,$key]);
   if(!$old||(json_decode($old['response_safe_json'],true,16,JSON_THROW_ON_ERROR)['reservation_id']??null)!==$res)throw new RuntimeException('payment unavailable');
   $l=$this->row('SELECT event_id FROM reservations WHERE id=?',[$res]);if(!$l)throw new RuntimeException('payment unavailable');
   $ev=$this->row('SELECT * FROM events WHERE id=? FOR UPDATE',[$l['event_id']]);
   if(!$ev||$ev['org_id']!==$u['org_id'])throw new RuntimeException('payment unavailable');
   $r=$this->row("SELECT * FROM reservations WHERE id=? AND event_id=? AND source='web' AND created_by IS NULL FOR UPDATE",[$res,$ev['id']]);
   if(!$r||!is_string($r['phone_snapshot'])||!hash_equals($r['phone_snapshot'],$phone))throw new RuntimeException('payment unavailable');
   $i=$this->row('SELECT * FROM payment_intents WHERE reservation_id=? FOR UPDATE',[$res]);
   if($i){if($i['provider']!==$provider)throw new RuntimeException('payment provider locked');return $this->paySafe($i);}
   $m=$this->moment();$amount=(string)$this->q('SELECT COALESCE(SUM(line_total_irr),0) FROM reservation_items WHERE reservation_id=?',[$res])->fetchColumn();
   if($r['status']!=='held'||$r['category']!=='paid'||$r['expires_at']===null||$r['expires_at']<=$m||!in_array($ev['status'],['scheduled','active'],true)||$ev['ends_at']<=$m||!preg_match('/^(?:[1-9][0-9]{0,16}|100000000000000000)$/D',$amount)||$this->row('SELECT 1 FROM payment_entries WHERE reservation_id=?',[$res])||$this->row('SELECT 1 FROM tickets WHERE reservation_id=?',[$res]))throw new RuntimeException('payment unavailable');
   $id=bin2hex(random_bytes(16));$this->q("INSERT INTO payment_intents(id,reservation_id,provider,amount_irr,state,created_at,updated_at) VALUES(?,?,?,?,'prepared',?,?)",[$id,$res,$provider,$amount,$m,$m]);
   $this->audit($ev,$actor,'payment.prepared','reservation',$res,$id,$m);
   return $this->paySafe($this->row('SELECT * FROM payment_intents WHERE id=?',[$id]));
  });
 }
 /** Read an existing intent only after checking the same private ownership proof.
  * A status refresh must never create a new intent or change a provider. */
 public function ownedPayment(string $phone,string $res,string $key,string $provider):?array{
  if(!$this->paymentCandidate||!class_exists(\SoknaEvents\Payment\PaymentDecision::class))throw new RuntimeException('payment disabled');
  if($this->publicReservation($phone,$res,$key)===null)return null;
  $i=$this->row('SELECT * FROM payment_intents WHERE reservation_id=?',[$res]);
  if($i===null)return null;if($i['provider']!==$provider)throw new RuntimeException('payment provider locked');
  return $this->paySafe($i);
 }
 /** Claim before any network call. No automatic resend after an ambiguous dispatch. */
 public function claimPaymentDispatch(string $id):bool{
  self::payId($id);return $this->atomic(function()use($id){
   [$ev,$r,$i]=$this->payLock($id);$m=$this->moment();
   if($i['state']!=='prepared'||$r['status']!=='held'||$r['expires_at']===null||$r['expires_at']<=$m||!in_array($ev['status'],['scheduled','active'],true)||$ev['ends_at']<=$m)return false;
   $this->q("UPDATE payment_intents SET state='dispatching',updated_at=? WHERE id=?",[$m,$id]);return true;
  });
 }
 public function bindPaymentAuthority(string $id,string $provider,string $authority):array{
  self::payId($id);self::payOpaque($provider);self::payOpaque($authority);
  return $this->atomic(function()use($id,$provider,$authority){
   [$ev,$r,$i]=$this->payLock($id);
   if($i['provider']!==$provider)throw new RuntimeException('payment provider locked');
   if($i['authority']!==null){if($i['authority']!==$authority)throw new RuntimeException('payment authority locked');return $this->paySafe($i);}
   if($i['state']!=='dispatching')throw new RuntimeException('payment dispatch required');
   if($this->row('SELECT 1 FROM payment_intents WHERE provider=? AND authority=?',[$provider,$authority]))throw new RuntimeException('payment authority collision');
   $this->q("UPDATE payment_intents SET state='pending',authority=?,updated_at=? WHERE id=?",[$authority,$this->moment(),$id]);
   return $this->paySafe($this->row('SELECT * FROM payment_intents WHERE id=?',[$id]));
  });
 }
 /** For the trusted gateway adapter only; never expose authority in customer status. */
 public function paymentVerificationDescriptor(string $id):array{
  self::payId($id);return $this->atomic(function()use($id){
   [$ev,$r,$i]=$this->payLock($id);if($i['authority']===null)throw new RuntimeException('payment authority required');
   return ['intent'=>$id,'provider'=>$i['provider'],'authority'=>$i['authority'],'amount_irr'=>(string)$i['amount_irr']];
  });
 }
 /** One durable staff verification per actor. The intent is registered before
  * the request that can call a provider. Neither passwords nor raw reasons
  * are stored here. A missing result after claim is UNKNOWN, not a rejection. */
 private function staffReconcileCommand(array $b):array{
  self::fields($b,['event','intent','resolve','reason','key']);$event=self::id($b['event']);
  if(!is_string($b['intent'])||!is_string($b['key'])||!is_bool($b['resolve'])||!is_string($b['reason']))throw new RuntimeException('invalid fields');
  self::payId($b['intent']);self::payId($b['key']);$reason=trim($b['reason']);
  if($b['resolve']?!self::privateNote($reason,250):$b['reason']!=='')throw new RuntimeException('invalid fields');
  $m=['event'=>$event,'intent'=>$b['intent'],'key'=>$b['key'],'resolve'=>$b['resolve']];
  return $m+['digest'=>hash('sha256',json_encode([$m,$reason],JSON_THROW_ON_ERROR))];
 }
 private function staffReconcileActor(string $actor,string $epoch):void{
  $this->iamActor($actor,$epoch);
  if(!$this->paymentCandidate||!$this->row("SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND r.name='installation-manager'",[$actor]))throw new RuntimeException('forbidden');
 }
 private function staffReconcileAuthority(string $actor,string $epoch,array $m):array{
  $this->staffReconcileActor($actor,$epoch);$ev=$this->lockScope($actor,$epoch,$m['event'],'reports.read');
  foreach(['reports.finance','iam.manage'] as $perm)$this->requirePermission($actor,$m['event'],$perm);
  $i=$this->row('SELECT i.* FROM payment_intents i JOIN reservations r ON r.id=i.reservation_id WHERE i.id=? AND r.event_id=? FOR UPDATE',[$m['intent'],$m['event']]);
  if(!$i)throw new RuntimeException('forbidden');return $i;
 }
 private function staffReconcileMarker(string $actor,?string $key=null,bool $readOnly=false):?array{
  // The key-specific read includes deferred cases, so late results retain
  // their original identity even when another case is active.
  $rows=($key===null?$this->q("SELECT idem_key,request_hash,response_safe_json FROM idempotency_records WHERE scope='staff-payment-pending' AND actor_key=? AND status='in_progress' LIMIT 2",[$actor]):$this->q("SELECT idem_key,request_hash,response_safe_json FROM idempotency_records WHERE scope='staff-payment-pending' AND actor_key=? AND idem_key=? AND status IN('in_progress','review')".($readOnly?'':' FOR UPDATE'),[$actor,$key]))->fetchAll(PDO::FETCH_ASSOC);
  if(count($rows)>1)throw new RuntimeException('pending payment reconciliation');if(!$rows)return null;
  $m=json_decode($rows[0]['response_safe_json'],true,16,JSON_THROW_ON_ERROR);self::fields($m,['event','intent','key','resolve','digest']);
  self::id($m['event']);self::payId($m['intent']);self::payId($m['key']);
  if($m['key']!==$rows[0]['idem_key']||!is_bool($m['resolve'])||!is_string($m['digest'])||!preg_match('/^[a-f0-9]{64}$/D',$m['digest'])||!hash_equals($rows[0]['request_hash'],$m['digest']))throw new RuntimeException('pending payment reconciliation');
  return ['event'=>$m['event'],'intent'=>$m['intent'],'key'=>$m['key'],'resolve'=>$m['resolve'],'digest'=>$m['digest']];
 }
 private function staffReconcileOutcome(string $actor,array $m,array $i,bool $readOnly=false):array{
  $r=$this->row("SELECT status,request_hash,response_safe_json FROM idempotency_records WHERE scope='staff-payment-operation' AND actor_key=? AND idem_key=?".($readOnly?'':' FOR UPDATE'),[$actor,$m['key']]);
  if(!$r)return ['state'=>'armed'];
  if(!hash_equals($r['request_hash'],$m['digest']))throw new RuntimeException('idempotency mismatch');
  if($r['status']==='in_progress'&&$r['response_safe_json']===null)return ['state'=>'unknown'];
  $v=json_decode($r['response_safe_json'],true,16,JSON_THROW_ON_ERROR);
  if($r['status']==='review'&&$v===['fenced'=>true])return ['state'=>'fenced'];
  if($r['status']!=='completed'||!is_array($v))throw new RuntimeException('pending payment reconciliation');
  $rejected=array_key_exists('operation_rejected',$v);self::fields($v,['intent','reservation','amount_irr','state','review',...($rejected?['operation_rejected']:[])]);
  if(($rejected&&!in_array($v['operation_rejected'],['review_unresolved','stale'],true))||$v['intent']!==$m['intent']||$v['reservation']!==$i['reservation_id']||$v['amount_irr']!==(string)$i['amount_irr']||!in_array($v['state'],['prepared','dispatching','pending','unknown','credited','review','failed'],true)||!is_bool($v['review']))throw new RuntimeException('pending payment reconciliation');
  return ['state'=>'completed','receipt'=>$v];
 }
 /** Caller holds the exact event lock. A deferred claim stays protected
  * across actor/session changes. Only exact completed receipt acknowledgement
  * releases it; no timeout, cancellation or browser attestation is sufficient. */
 private function staffReconcileCaseBlocked(string $intent,?string $actor=null,?string $key=null):bool{
  $sql="SELECT idem_key FROM idempotency_records WHERE scope='staff-payment-pending' AND status IN('in_progress','review') AND JSON_UNQUOTE(JSON_EXTRACT(response_safe_json,'$.intent'))=?";
  return (bool)$this->row($sql.($actor===null?"":" AND NOT(actor_key=? AND idem_key=?)")." LIMIT 1",$actor===null?[$intent]:[$intent,$actor,$key]);
 }
 public function beginStaffReconcile(string $actor,string $epoch,array $b):array{
  $m=$this->staffReconcileCommand($b);
  // Event lock serializes case claims across actors. Read committed avoids
  // a stale snapshot and a range lock on unrelated ledger records.
  if($this->db->inTransaction())throw new RuntimeException('nested transaction');$this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
  return $this->atomic(function()use($actor,$epoch,$m){
   $i=$this->staffReconcileAuthority($actor,$epoch,$m);$prior=$this->staffReconcileMarker($actor);
   if($prior!==null&&$prior!==$m)throw new RuntimeException('pending payment reconciliation');
   if($prior===null){
    if($this->staffReconcileCaseBlocked($m['intent']))throw new RuntimeException('pending payment reconciliation');
    if($i['authority']===null||in_array($i['state'],['prepared','dispatching'],true)||($m['resolve']&&($i['state']!=='credited'||!(bool)$i['review_required'])))throw new RuntimeException('payment unavailable');
    if($this->row("SELECT 1 FROM idempotency_records WHERE scope IN('staff-payment-operation','payment-review-resolution') AND actor_key=? AND idem_key=?",[$actor,$m['key']]))throw new RuntimeException('idempotency mismatch');
    $this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at,response_safe_json) VALUES('staff-payment-pending',?,?,?,'in_progress',?,?)",[$actor,$m['key'],$m['digest'],$this->moment(),json_encode($m,JSON_THROW_ON_ERROR)]);
   }
   $out=$this->staffReconcileOutcome($actor,$m,$i);unset($m['digest']);return ['pending'=>$m,'restricted'=>false,'outcome'=>$out];
  });
 }
 public function staffReconcilePending(string $actor,string $epoch):array{
  return $this->atomic(function()use($actor,$epoch){
   $this->staffReconcileActor($actor,$epoch);$m=$this->staffReconcileMarker($actor);
   if(!$m)return ['pending'=>null,'restricted'=>false,'outcome'=>null];
   try{$i=$this->staffReconcileAuthority($actor,$epoch,$m);}catch(RuntimeException $e){if($e->getMessage()==='forbidden')return ['pending'=>null,'restricted'=>true,'outcome'=>null];throw $e;}
   $out=$this->staffReconcileOutcome($actor,$m,$i);unset($m['digest']);return ['pending'=>$m,'restricted'=>false,'outcome'=>$out];
  });
 }
 /** Defer ONLY the claimed unresolved case, without changing its operation
  * row or payment state. The original process may still return valid evidence.
  * The same payment case remains blocked for every staff actor. */
 public function deferStaffReconcile(string $actor,string $epoch,array $b):array{
  self::fields($b,['key']);if(!is_string($b['key']))throw new RuntimeException('invalid fields');self::payId($b['key']);
  return $this->atomic(function()use($actor,$epoch,$b){
   $this->staffReconcileActor($actor,$epoch);$m=$this->staffReconcileMarker($actor,$b['key'],true);
   if(!$m)throw new RuntimeException('pending payment reconciliation');
   $i=$this->staffReconcileAuthority($actor,$epoch,$m);if($this->staffReconcileMarker($actor,$b['key'])!==$m)throw new RuntimeException('pending payment reconciliation');$out=$this->staffReconcileOutcome($actor,$m,$i);
   if($out['state']!=='unknown')return $out;
   $changed=$this->q("UPDATE idempotency_records SET status='review' WHERE scope='staff-payment-pending' AND actor_key=? AND idem_key=? AND status='in_progress'",[$actor,$m['key']])->rowCount();
   if($changed===1){$ev=$this->row('SELECT * FROM events WHERE id=?',[$m['event']]);$this->audit($ev,$actor,'payment.staff_verification_deferred','reservation',$i['reservation_id'],$m['key'],$this->moment(),['intent'=>$m['intent'],'result'=>'unknown']);}
   return ['state'=>'unknown','deferred'=>true];
  });
 }
 /** Exact case projection, never an inferred receipt. Reading it does not
  * perform network I/O. Deferred case details stay actor/event scoped. */
 public function staffReconcileDeferred(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','after']);$event=self::id($b['event']);$after=$b['after'];if($after!==null){if(!is_string($after))throw new RuntimeException('invalid fields');self::payId($after);}
  return $this->atomic(function()use($actor,$epoch,$event,$after){
   $this->staffReconcileActor($actor,$epoch);$this->lockScope($actor,$epoch,$event,'reports.read');foreach(['reports.finance','iam.manage'] as $perm)$this->requirePermission($actor,$event,$perm);
   $keys=$this->q("SELECT idem_key FROM idempotency_records WHERE scope='staff-payment-pending' AND actor_key=? AND status='review' AND JSON_UNQUOTE(JSON_EXTRACT(response_safe_json,'$.event'))=? AND idem_key>? ORDER BY idem_key LIMIT 9 FOR UPDATE",[$actor,$event,$after??''])->fetchAll(PDO::FETCH_COLUMN);
   $more=count($keys)>8;$keys=array_slice($keys,0,8);$items=[];
   foreach($keys as $key){$m=$this->staffReconcileMarker($actor,$key);if(!$m||$m['event']!==$event)throw new RuntimeException('pending payment reconciliation');$i=$this->staffReconcileAuthority($actor,$epoch,$m);$out=$this->staffReconcileOutcome($actor,$m,$i);if(!in_array($out['state'],['unknown','completed'],true))throw new RuntimeException('pending payment reconciliation');unset($m['digest']);$items[]=['pending'=>$m,'restricted'=>false,'outcome'=>$out];}
   return ['event'=>$event,'items'=>$items,'next'=>$more?end($keys):null];
  });
 }
 /** A successor can inspect another actor's claimed case, never take over
  * the command. Only the exact separately audited credited receipt can be
  * acknowledged. Never lock the origin actor while holding the event. */
 public function staffReconcileSuccessor(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','after']);$event=self::id($b['event']);$after=$b['after'];
  if($after!==null){if(!is_array($after))throw new RuntimeException('invalid fields');self::fields($after,['actor','key']);self::id($after['actor']);if(!is_string($after['key']))throw new RuntimeException('invalid fields');self::payId($after['key']);}
  return $this->atomic(function()use($actor,$epoch,$event,$after){
   $this->staffReconcileActor($actor,$epoch);$this->lockScope($actor,$epoch,$event,'reports.read');foreach(['reports.finance','iam.manage'] as $perm)$this->requirePermission($actor,$event,$perm);
   $cursor=$after===null?[]:[$after['actor'],$after['actor'],$after['key']];
   $rows=$this->q("SELECT p.actor_key,p.idem_key FROM idempotency_records p JOIN idempotency_records o ON o.scope='staff-payment-operation' AND o.actor_key=p.actor_key AND o.idem_key=p.idem_key AND o.status IN('in_progress','completed') WHERE p.scope='staff-payment-pending' AND p.actor_key<>? AND p.status IN('in_progress','review') AND JSON_UNQUOTE(JSON_EXTRACT(p.response_safe_json,'$.event'))=?".($after===null?'':' AND (p.actor_key>? OR (p.actor_key=? AND p.idem_key>?))')." ORDER BY p.actor_key,p.idem_key LIMIT 9",[$actor,$event,...$cursor])->fetchAll(PDO::FETCH_ASSOC);
   $more=count($rows)>8;$rows=array_slice($rows,0,8);$items=[];$last=null;
   foreach($rows as $r){$origin=self::id($r['actor_key']);$key=$r['idem_key'];$m=$this->staffReconcileMarker($origin,$key,true);if(!$m||$m['event']!==$event)throw new RuntimeException('pending payment reconciliation');
    $i=$this->row('SELECT i.*,r.booking_code,r.status AS reservation_status,u.username AS origin_username FROM payment_intents i JOIN reservations r ON r.id=i.reservation_id JOIN users u ON u.id=? WHERE i.id=? AND r.event_id=?',[$origin,$m['intent'],$event]);if(!$i)throw new RuntimeException('pending payment reconciliation');$out=$this->staffReconcileOutcome($origin,$m,$i,true);
    if(!in_array($out['state'],['unknown','completed'],true))throw new RuntimeException('pending payment reconciliation');unset($m['digest']);$items[]=['origin'=>$origin,'pending'=>$m,'restricted'=>false,'outcome'=>$out,'context'=>['account'=>$i['origin_username'],'booking_code'=>$i['booking_code'],'reservation_status'=>$i['reservation_status'],'amount_irr'=>(string)$i['amount_irr']]];$last=['actor'=>$origin,'key'=>$key];
   }
   return ['event'=>$event,'items'=>$items,'next'=>$more?$last:null];
  });
 }
 /** An independently authorized successor acknowledges an already credited
  * exact receipt, not a financial decision. Preserve the original operation
  * and marker, and store an immutable review receipt. An UNKNOWN, contradicted,
  * missing, stale or merely user-asserted receipt cannot release a claim. */
 public function acknowledgeStaffReconcileSuccessor(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','origin','key','receipt','confirmed']);$event=self::id($b['event']);$origin=self::id($b['origin']);
  if($origin===$actor||!is_string($b['key'])||!is_array($b['receipt'])||$b['confirmed']!==true)throw new RuntimeException('invalid fields');
  $key=$b['key'];self::payId($key);$r=$b['receipt'];self::fields($r,['intent','reservation','amount_irr','state','review']);
  if(!is_string($r['intent'])||!is_string($r['amount_irr'])||!preg_match('/^[0-9]{1,13}$/D',$r['amount_irr'])||$r['state']!=='credited'||$r['review']!==false)throw new RuntimeException('invalid fields');
  self::payId($r['intent']);self::id($r['reservation']);
  $receipt=['intent'=>$r['intent'],'reservation'=>$r['reservation'],'amount_irr'=>$r['amount_irr'],'state'=>'credited','review'=>false];
  $exact=static function(mixed $v)use($receipt):bool{if(!is_array($v)||count($v)!==count($receipt))return false;foreach($receipt as $k=>$value)if(!array_key_exists($k,$v)||$v[$k]!==$value)return false;return true;};
  $digest=hash('sha256',json_encode([$event,$origin,$key,$receipt],JSON_THROW_ON_ERROR));
  return $this->atomic(function()use($actor,$epoch,$event,$origin,$key,$receipt,$digest,$exact){
   $this->staffReconcileActor($actor,$epoch);$ev=$this->lockScope($actor,$epoch,$event,'reports.read');foreach(['reports.finance','iam.manage'] as $perm)$this->requirePermission($actor,$event,$perm);
   // One review per original command. Return the exact durable prior result
   // after a lost response, under the same event/receipt authorization.
   $prior=$this->row("SELECT request_hash,status,response_safe_json FROM idempotency_records WHERE scope='staff-payment-successor-review' AND actor_key=? AND idem_key=? FOR UPDATE",[$origin,$key]);
   if($prior){
    if($prior['status']!=='completed'||!hash_equals($prior['request_hash'],$digest))throw new RuntimeException('pending payment reconciliation');
    $saved=json_decode($prior['response_safe_json'],true,16,JSON_THROW_ON_ERROR);
    self::fields($saved,['event','origin','key','receipt','reviewed_by','reviewed_at']);
    if($saved['event']!==$event||$saved['origin']!==$origin||$saved['key']!==$key||!$exact($saved['receipt'])||!is_string($saved['reviewed_at']))throw new RuntimeException('pending payment reconciliation');
    self::id($saved['reviewed_by']);return ['event'=>$event,'origin'=>$origin,'key'=>$key,'receipt'=>$receipt,'reviewed_by'=>$saved['reviewed_by'],'reviewed_at'=>$saved['reviewed_at']];
   }
   // Event mutex serializes all writers of this case; no origin user lock.
   $m=$this->staffReconcileMarker($origin,$key);
   if(!$m||$m['event']!==$event||$m['intent']!==$receipt['intent'])throw new RuntimeException('pending payment reconciliation');
   $i=$this->row('SELECT i.*,r.status AS reservation_status FROM payment_intents i JOIN reservations r ON r.id=i.reservation_id WHERE i.id=? AND r.event_id=? FOR UPDATE',[$m['intent'],$event]);
   if(!$i)throw new RuntimeException('forbidden');
   $out=$this->staffReconcileOutcome($origin,$m,$i);
   if($out['state']!=='completed'||!$exact($out['receipt']??null)||$this->paySafe($i)!==$receipt||!in_array($i['reservation_status'],['confirmed','cancelled'],true)||!is_string($i['receipt'])||$i['receipt']==='')throw new RuntimeException('pending payment reconciliation');
   // Verify the exact real ledger entry, ticket history and authenticated
   // normalized observation. No provider call or new financial write.
   $ledger=$this->row("SELECT id FROM payment_entries WHERE reservation_id=? AND kind='receipt' AND method='online' AND amount_irr=? AND BINARY external_ref=BINARY ? AND source_key=? FOR UPDATE",[$i['reservation_id'],$i['amount_irr'],$i['receipt'],'online:'.$i['id']]);
   $proof=$this->row("SELECT proof_sha256,proof_intent FROM payment_observations WHERE intent_id=? AND provider=? AND BINARY authority=BINARY ? AND BINARY receipt=BINARY ? AND amount_irr=? AND outcome='verified' AND decision='eligible_to_commit' LIMIT 1",[$i['id'],$i['provider'],$i['authority'],$i['receipt'],$i['amount_irr']]);
   $proofDigest=hash('sha256',json_encode([$i['id'],$i['provider'],$i['authority'],'verified',(string)$i['amount_irr'],$i['receipt']],JSON_THROW_ON_ERROR));
   if(!$ledger||(int)$this->q("SELECT COUNT(*) FROM payment_entries WHERE reservation_id=? AND kind='receipt'",[$i['reservation_id']])->fetchColumn()!==1||!$proof||$proof['proof_intent']!==$i['id']||!hash_equals($proof['proof_sha256'],$proofDigest)||!$this->row('SELECT 1 FROM tickets WHERE reservation_id=? AND event_id=? LIMIT 1',[$i['reservation_id'],$event]))throw new RuntimeException('pending payment reconciliation');
   $now=$this->moment();$saved=['event'=>$event,'origin'=>$origin,'key'=>$key,'receipt'=>$receipt,'reviewed_by'=>$actor,'reviewed_at'=>self::iso($now)];
   if($this->q("UPDATE idempotency_records SET status='completed' WHERE scope='staff-payment-pending' AND actor_key=? AND idem_key=? AND request_hash=? AND status IN('in_progress','review')",[$origin,$key,$m['digest']])->rowCount()!==1)throw new RuntimeException('pending payment reconciliation');
   $this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at,response_safe_json) VALUES('staff-payment-successor-review',?,?,?,'completed',?,?)",[$origin,$key,$digest,$now,json_encode($saved,JSON_THROW_ON_ERROR)]);
   $this->audit($ev,$actor,'payment.staff_receipt_successor_reviewed','reservation',$i['reservation_id'],$key,$now,['origin'=>$origin,'intent'=>$i['id'],'result'=>'credited_receipt_observed']);
   return $saved;
  });
 }
 public function finishStaffReconcileReview(string $actor,string $epoch,array $b):array{
  self::fields($b,['key','fence']);if(!is_string($b['key'])||!is_bool($b['fence']))throw new RuntimeException('invalid fields');self::payId($b['key']);
  return $this->atomic(function()use($actor,$epoch,$b){
   $this->staffReconcileActor($actor,$epoch);$m=$this->staffReconcileMarker($actor,$b['key'],true);
   if(!$m||$m['key']!==$b['key'])throw new RuntimeException('pending payment reconciliation');
   $i=$this->staffReconcileAuthority($actor,$epoch,$m);if($this->staffReconcileMarker($actor,$b['key'])!==$m)throw new RuntimeException('pending payment reconciliation');$out=$this->staffReconcileOutcome($actor,$m,$i);
   if($out['state']==='armed'&&$b['fence']){
    // The actor row serializes this durable fence and a delayed dispatch claim.
    $this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at,response_safe_json) VALUES('staff-payment-operation',?,?,?,'review',?,?)",[$actor,$m['key'],$m['digest'],$this->moment(),'{"fenced":true}']);$out=['state'=>'fenced'];
   }
   // A claimed request can still be in flight. Never release it based on absence of a receipt.
   if(in_array($out['state'],['completed','fenced'],true)){
    if($this->q("DELETE FROM idempotency_records WHERE scope='staff-payment-pending' AND actor_key=? AND idem_key=? AND status IN('in_progress','review')",[$actor,$m['key']])->rowCount()!==1)throw new RuntimeException('pending payment reconciliation');
   }
   return $out;
  });
 }
 /** Called inside the same transaction that reconciles proof or resolves a
  * credited contradiction. A receipt can never be lost between the ledger
  * write and this update. No extra network call is needed to read it. */
 private function finishStaffReconcile(string $actor,string $key,array $result):array{
  $m=$this->staffReconcileMarker($actor,$key);if(!$m||$m['key']!==$key||$m['intent']!==($result['intent']??null))throw new RuntimeException('pending payment reconciliation');
  if($this->q("UPDATE idempotency_records SET status='completed',response_safe_json=? WHERE scope='staff-payment-operation' AND actor_key=? AND idem_key=? AND request_hash=? AND status='in_progress'",[json_encode($result,JSON_THROW_ON_ERROR),$actor,$key,$m['digest']])->rowCount()!==1)throw new RuntimeException('pending payment reconciliation');return $result;
 }
 /** Scoped manager reconciliation, including restored installations.
  * Only trusted adapter may consume the coordinates. Never return them as an HTTP action result. */
 public function staffPaymentDescriptor(string $actor,string $epoch,string $event,string $id,string $provider,array $command):array{
  if(!$this->paymentCandidate)throw new RuntimeException('payment disabled');self::payId($id);self::payOpaque($provider);
  $m=$this->staffReconcileCommand($command);if($m['event']!==$event||$m['intent']!==$id)throw new RuntimeException('invalid fields');
  if($this->db->inTransaction())throw new RuntimeException('nested transaction');$this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
  return $this->atomic(function()use($actor,$epoch,$event,$id,$provider,$m){
   $this->staffReconcileActor($actor,$epoch);$ev=$this->lockScope($actor,$epoch,$event,'reports.read');
   foreach(['reports.finance','iam.manage'] as $perm)$this->requirePermission($actor,$event,$perm);
   $i=$this->row('SELECT i.* FROM payment_intents i JOIN reservations r ON r.id=i.reservation_id WHERE i.id=? AND r.event_id=? FOR UPDATE',[$id,$event]);
   if(!$i||$i['provider']!==$provider||$i['authority']===null||in_array($i['state'],['prepared','dispatching'],true))throw new RuntimeException('payment unavailable');
   if($this->staffReconcileMarker($actor)!==$m)throw new RuntimeException('pending payment reconciliation');
   $out=$this->staffReconcileOutcome($actor,$m,$i);if($out['state']==='completed')return ['receipt'=>$out['receipt']];
   if($out['state']!=='armed'||$this->staffReconcileCaseBlocked($id,$actor,$m['key']))throw new RuntimeException('pending payment reconciliation');
   if($m['resolve']&&($i['state']!=='credited'||!(bool)$i['review_required']))throw new RuntimeException('stale payment');
   $this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at) VALUES('staff-payment-operation',?,?,?,'in_progress',?)",[$actor,$m['key'],$m['digest'],$this->moment()]);
   $this->audit($ev,$actor,'payment.staff_verification_requested','reservation',$i['reservation_id'],$m['key'],$this->moment(),['intent'=>$id]);
   return ['intent'=>$id,'provider'=>$i['provider'],'authority'=>$i['authority'],'amount_irr'=>(string)$i['amount_irr'],'review_stamp'=>$i['updated_at']];
  });
 }
 /** Clear a credited contradiction only after a new matching trusted verification
  * and explicit manager acknowledgement. Preserve historical contradictory observations. */
 public function resolveCreditedReview(string $actor,string $epoch,string $event,string $id,array $proof,string $reason,string $key,string $stamp,bool $staffClaim=false):array{
  if(!$this->paymentCandidate)throw new RuntimeException('payment disabled');self::payId($id);self::payId($key);
  if(!self::privateNote(trim($reason),250))throw new RuntimeException('invalid fields');$reason=trim($reason);
  self::fields($proof,['intent','provider','authority','outcome','amount_irr','receipt']);
  return $this->atomic(function()use($actor,$epoch,$event,$id,$proof,$reason,$key,$stamp,$staffClaim){
   if($staffClaim)$this->staffReconcileActor($actor,$epoch);
   $ev=$this->lockScope($actor,$epoch,$event,'reports.read');foreach(['reports.finance','iam.manage'] as $perm)$this->requirePermission($actor,$event,$perm);
   $i=$this->row('SELECT i.* FROM payment_intents i JOIN reservations r ON r.id=i.reservation_id WHERE i.id=? AND r.event_id=? FOR UPDATE',[$id,$event]);
   if(!$i)throw new RuntimeException('forbidden');
   $reject=function(string $reason)use($actor,$key,$i,$staffClaim){if(!$staffClaim)throw new RuntimeException($reason==='stale'?'stale payment':'payment review unresolved');return $this->finishStaffReconcile($actor,$key,$this->paySafe($i)+['operation_rejected'=>$reason]);};
   if($i['state']!=='credited'||$proof['intent']!==$id||$proof['provider']!==$i['provider']||$proof['authority']!==$i['authority']||$proof['outcome']!=='verified'||$proof['amount_irr']!==(string)$i['amount_irr']||$proof['receipt']!==$i['receipt'])return $reject('review_unresolved');
   $receipt=$this->row("SELECT id FROM payment_entries WHERE reservation_id=? AND kind='receipt' AND method='online' AND amount_irr=? AND BINARY external_ref=BINARY ? AND source_key=? FOR UPDATE",[$i['reservation_id'],$i['amount_irr'],$i['receipt'],'online:'.$id]);
   if(!$receipt)return $reject('review_unresolved');
   if($staffClaim&&(!(bool)$i['review_required']||$i['updated_at']!==$stamp))return $reject('stale');
   $m=$this->moment();$old=$this->idem('payment-review-resolution',$actor,$key,[$event,$id,$reason],$m);if($old!==null)return $staffClaim?$this->finishStaffReconcile($actor,$key,$old):$old;
   if(!(bool)$i['review_required']||$i['updated_at']!==$stamp)throw new RuntimeException('stale payment');
   $this->q('UPDATE payment_intents SET review_required=0,updated_at=? WHERE id=?',[$m,$id]);
   $out=$this->paySafe($this->row('SELECT * FROM payment_intents WHERE id=?',[$id]));
   $this->auditAdjustment($ev,$actor,'payment.review_resolved','reservation',$i['reservation_id'],$key,$m,$reason,$this->paySafe($i),$out);
   $out=$this->finish('payment-review-resolution',$actor,$key,$out);return $staffClaim?$this->finishStaffReconcile($actor,$key,$out):$out;
  });
 }
 /** Verified server evidence only. Keep prior credit intact when contradictions are found. */
 public function reconcilePayment(string $id,array $proof,TicketCrypto $crypto,?array $staff=null):array{
  self::payId($id);return $this->atomic(function()use($id,$proof,$crypto,$staff){
   if($staff!==null)$this->staffReconcileActor($staff['actor'],$staff['epoch']);
   [$ev,$r,$i]=$this->payLock($id);
   if($staff!==null){if($ev['id']!==$staff['event'])throw new RuntimeException('forbidden');foreach(['reports.read','reports.finance','iam.manage'] as $perm)$this->requirePermission($staff['actor'],$ev['id'],$perm);}
   $finish=fn(array $result)=>$staff===null?$result:$this->finishStaffReconcile($staff['actor'],$staff['key'],$result);$res=$r['id'];$event=$ev['id'];$actor=self::PUBLIC_AUDIT_ACTOR;$m=$this->moment();
   if($i['authority']===null||in_array($i['state'],['prepared','dispatching'],true))throw new RuntimeException('payment authority required');
   $amount=(string)$this->q('SELECT COALESCE(SUM(line_total_irr),0) FROM reservation_items WHERE reservation_id=?',[$res])->fetchColumn();
   $rc=(int)$this->q("SELECT COUNT(*) FROM payment_entries WHERE reservation_id=? AND kind='receipt'",[$res])->fetchColumn();$tc=(int)$this->q('SELECT COUNT(*) FROM tickets WHERE reservation_id=?',[$res])->fetchColumn();
   $epoch=static fn($s)=>$s===null?0:(new DateTimeImmutable($s,new DateTimeZone('UTC')))->getTimestamp();
   $intent=['id'=>$id,'provider'=>$i['provider'],'authority'=>$i['authority'],'amount_irr'=>(string)$i['amount_irr'],'state'=>$i['state'],'receipt'=>$i['receipt']];
   $decision=\SoknaEvents\Payment\PaymentDecision::decide($intent,$proof,['status'=>$r['status'],'expires'=>$epoch($r['expires_at']),'amount_irr'=>$amount,'receipt_count'=>$rc,'ticket_count'=>$tc],$epoch($m));
   $digest=hash('sha256',json_encode([$proof['intent'],$proof['provider'],$proof['authority'],$proof['outcome'],$proof['amount_irr'],$proof['receipt']],JSON_THROW_ON_ERROR));
   if($this->row('SELECT 1 FROM payment_observations WHERE intent_id=? AND proof_sha256=?',[$id,$digest]))return $finish($this->paySafe($i));
   if($decision==='eligible_to_commit'){
    if($i['review_required']||!in_array($ev['status'],['scheduled','active'],true)||$ev['ends_at']<=$m||$this->row('SELECT 1 FROM payment_intents WHERE provider=? AND receipt=? AND id<>?',[$i['provider'],$proof['receipt'],$id])||$this->row("SELECT 1 FROM payment_observations WHERE provider=? AND receipt=? AND outcome='verified' AND intent_id<>?",[$i['provider'],$proof['receipt'],$id]))$decision='review';
    else{
     $this->commitConfirmation($ev,$r,$actor,$event,$res,$id,$amount,'online',$proof['receipt'],'online:'.$id,$crypto,$m);
     $this->q("UPDATE payment_intents SET state='credited',receipt=?,updated_at=? WHERE id=?",[$proof['receipt'],$m,$id]);
    }
   }
   if($decision==='review')$this->q("UPDATE payment_intents SET review_required=1,state=CASE WHEN state='credited' THEN state ELSE 'review' END,updated_at=? WHERE id=?",[$m,$id]);
   elseif(in_array($decision,['unknown','failed'],true))$this->q('UPDATE payment_intents SET state=?,updated_at=? WHERE id=?',[$decision,$m,$id]);
   $this->q('INSERT INTO payment_observations(intent_id,proof_sha256,proof_intent,provider,authority,outcome,amount_irr,receipt,decision,observed_at) VALUES(?,?,?,?,?,?,?,?,?,?)',[$id,$digest,$proof['intent'],$proof['provider'],$proof['authority'],$proof['outcome'],$proof['amount_irr'],$proof['receipt'],$decision,$m]);
   $this->audit($ev,$actor,'payment.reconciled','reservation',$res,$id,$m,['decision'=>$decision]);return $finish($this->paySafe($this->row('SELECT * FROM payment_intents WHERE id=?',[$id])));
  });
 }

 public function retrieveTicket(string $actor,string $epoch,string $event,string $res,TicketCrypto|TicketKeyring $crypto,?string $keyVersion=null,?string $mediaRoot=null):array{
  self::id($res);
  return $this->atomic(function()use($actor,$epoch,$event,$res,$crypto,$keyVersion,$mediaRoot){
   $ev=$this->lockScope($actor,$epoch,$event,'tickets.distribute');
   $r=$this->row('SELECT * FROM reservations WHERE id=? AND event_id=? FOR UPDATE',[$res,$event]);
   if(!in_array($ev['status'],['scheduled','active'],true)||!$r||$r['status']!=='confirmed'||(int)$r['admitted_count']>=(int)$r['quantity'])throw new RuntimeException('ticket unavailable');
   return $this->ticketMaterial($ev,$actor,$event,$res,$crypto,$keyVersion,$mediaRoot,'ticket.material_requested');
  });
 }

 /** An independently scoped bearer link, valid only for the current unconsumed ticket. */
 public function prepareTicketLink(string $actor,string $epoch,array $b,TicketKeyring $ring):array{
  self::fields($b,['event','reservation']);$event=self::id($b['event']);$res=self::id($b['reservation']);
  return $this->atomic(function()use($actor,$epoch,$event,$res,$ring){
   $ev=$this->lockScope($actor,$epoch,$event,'tickets.distribute');
   if(!$this->paymentCandidate||!in_array($ev['status'],['scheduled','active'],true)||$ev['ends_at']<=$this->moment())throw new RuntimeException('ticket unavailable');
   $r=$this->row("SELECT booking_code,status,quantity,admitted_count FROM reservations WHERE id=? AND event_id=? FOR UPDATE",[$res,$event]);
   if(!$r||$r['status']!=='confirmed'||(int)$r['admitted_count']>=(int)$r['quantity'])throw new RuntimeException('ticket unavailable');
   $t=$this->row("SELECT id,token_hash,key_version,token_ciphertext FROM tickets WHERE reservation_id=? AND event_id=? AND status='active' FOR UPDATE",[$res,$event]);
   if(!$t)throw new RuntimeException('ticket unavailable');$crypto=$ring->forVersion($t['key_version']);
   if(!hash_equals($t['token_hash'],hash('sha256',$crypto->decrypt($t['token_ciphertext'],$event,$res))))throw new RuntimeException('ticket unavailable');
   $proof=$crypto->linkProof($event,$res,$t['token_hash']);
   $this->audit($ev,$actor,'ticket.link_prepared','ticket',$t['id'],self::uuid(),$this->moment());
   $brand=$this->activeBrand($ev['org_id']);$editable=(bool)$this->row("SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=? AND rp.permission='brand.manage' LIMIT 1",[$actor]);
   return ['event'=>$event,'reservation'=>$res,'proof'=>$proof,'booking_code'=>$r['booking_code'],'ticket_id'=>$t['id'],'template'=>$this->ticketTemplate($brand),'template_revision'=>(int)$brand['revision'],'template_editable'=>$editable,'manual'=>$this->manualTicketStatus($ev['org_id'],$t['id'])];
  });
 }
 private const MANUAL_TICKET_CHANNELS=['whatsapp','instagram','phone','in_person','other'];
 private function manualTicketStatus(string $org,string $ticket):array{
  $rows=$this->q("SELECT action,MIN(created_at) AS recorded_at FROM audit_events WHERE org_id=? AND entity_type='ticket' AND entity_id=? AND action IN('ticket.manual_sent.whatsapp','ticket.manual_sent.instagram','ticket.manual_sent.phone','ticket.manual_sent.in_person','ticket.manual_sent.other') GROUP BY action ORDER BY action",[$org,$ticket])->fetchAll(PDO::FETCH_ASSOC);
  return array_map(fn($r)=>['channel'=>substr($r['action'],strlen('ticket.manual_sent.')),'recorded_at'=>self::iso($r['recorded_at']),'status'=>'reported_sent'], $rows);
 }
 /** Explicit operator attestation, not provider delivery. At most one receipt per current ticket/channel.
  * The same explicit request after loss returns the already committed receipt; never sends externally. */
 public function recordManualTicket(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','reservation','ticket_id','channel','confirmed']);$event=self::id($b['event']);$res=self::id($b['reservation']);$tid=self::id($b['ticket_id']);$channel=$b['channel'];
  if(!in_array($channel,self::MANUAL_TICKET_CHANNELS,true)||$b['confirmed']!==true)throw new RuntimeException('invalid fields');
  return $this->atomic(function()use($actor,$epoch,$event,$res,$tid,$channel){
   $ev=$this->lockScope($actor,$epoch,$event,'tickets.distribute');
   $r=$this->row("SELECT status,quantity,admitted_count FROM reservations WHERE id=? AND event_id=? FOR UPDATE",[$res,$event]);
   $t=$this->row("SELECT id FROM tickets WHERE id=? AND event_id=? AND reservation_id=? AND status='active' FOR UPDATE",[$tid,$event,$res]);
   if(!$r||!$t||$r['status']!=='confirmed'||(int)$r['admitted_count']>=(int)$r['quantity']||!in_array($ev['status'],['scheduled','active'],true)||$ev['ends_at']<=$this->moment())throw new RuntimeException('ticket unavailable');
   $action='ticket.manual_sent.'.$channel;
   if(!$this->row("SELECT id FROM audit_events WHERE org_id=? AND entity_type='ticket' AND entity_id=? AND action=? LIMIT 1",[$ev['org_id'],$tid,$action]))$this->audit($ev,$actor,$action,'ticket',$tid,self::uuid(),$this->moment(),['status'=>'reported_sent','channel'=>$channel]);
   return ['ticket_id'=>$tid,'manual'=>$this->manualTicketStatus($ev['org_id'],$tid)];
  });
 }
 public function retrieveLinkedTicket(array $b,TicketKeyring $ring,?string $mediaRoot=null):?array{
  self::fields($b,['event','reservation','proof']);$event=self::id($b['event']);$res=self::id($b['reservation']);$proof=$b['proof'];
  if(!is_string($proof)||!preg_match('/^[a-f0-9]{64}$/D',$proof)||!$this->paymentCandidate)return null;
  return $this->atomic(function()use($event,$res,$proof,$ring,$mediaRoot){
   $actor=self::PUBLIC_AUDIT_ACTOR;$u=$this->row('SELECT * FROM users WHERE id=? FOR UPDATE',[$actor]);
   if(!$u||$u['username']!==self::PUBLIC_AUDIT_NAME||(int)$u['enabled']!==0||(string)$u['auth_epoch']!=='1'||$this->row('SELECT 1 FROM user_roles WHERE user_id=? LIMIT 1',[$actor])||$this->row('SELECT 1 FROM event_access WHERE user_id=? LIMIT 1',[$actor]))return null;
   $ev=$this->row('SELECT * FROM events WHERE id=? FOR UPDATE',[$event]);
   if(!$ev||$ev['org_id']!==$u['org_id']||!in_array($ev['status'],['scheduled','active'],true)||$ev['ends_at']<=$this->moment())return null;
   $r=$this->row("SELECT status,quantity,admitted_count FROM reservations WHERE id=? AND event_id=? FOR UPDATE",[$res,$event]);
   if(!$r||$r['status']!=='confirmed'||(int)$r['admitted_count']>=(int)$r['quantity'])return null;
   $t=$this->row("SELECT token_hash,key_version FROM tickets WHERE reservation_id=? AND event_id=? AND status='active' FOR UPDATE",[$res,$event]);
   if(!$t||!hash_equals($ring->forVersion($t['key_version'])->linkProof($event,$res,$t['token_hash']),$proof))return null;
   return $this->ticketMaterial($ev,$actor,$event,$res,$ring,null,$mediaRoot,'public.ticket.link_requested');
  });
 }
 /** Same historical material projection as staff distribution. Caller owns event/reservation locks. */
 private function ticketMaterial(array $ev,string $actor,string $event,string $res,TicketCrypto|TicketKeyring $crypto,?string $keyVersion,?string $mediaRoot,string $action):array{
   $t=$this->row("SELECT t.*,b.display_name,b.product_name,b.org_id,b.revision,b.profile_json,b.organizer_logo_id FROM tickets t JOIN brand_profiles b ON b.id=t.brand_profile_id WHERE t.reservation_id=? AND t.event_id=? AND t.status='active' AND b.org_id=? FOR UPDATE",[$res,$event,$ev['org_id']]);
   if(!$t)throw new RuntimeException('ticket unavailable');
   if($crypto instanceof TicketKeyring){if($keyVersion!==null)throw new RuntimeException('invalid key configuration');$crypto=$crypto->forVersion($t['key_version']);}elseif($t['key_version']!==$keyVersion)throw new RuntimeException('ticket unavailable');
   $token=$crypto->decrypt($t['token_ciphertext'],$event,$res);if(!hash_equals($t['token_hash'],hash('sha256',$token)))throw new RuntimeException('ticket unavailable');
   $d=json_decode($t['display_snapshot_json'],true,32,JSON_THROW_ON_ERROR);
   $this->audit($ev,$actor,$action,'ticket',$t['id'],self::uuid(),$this->moment());
   $result=['event'=>$event,'reservation'=>$res,'token'=>$token,'display'=>['brand'=>$t['display_name'],'event_title'=>$d['event_title'],'venue'=>$d['venue'],'starts_at'=>$d['starts_at'],'first'=>$d['first_name'],'last'=>$d['last_name'],'quantity'=>$d['quantity']]];
   $seats=$this->allocationLabels($event,$res);if($seats)$result['display']['seats']=$seats;
   if($mediaRoot!==null)$result['visual']=(new VisualSnapshot(self::mediaRoot($mediaRoot)))->decode($this->visualDescriptor($t));return $result;
 }
 /** Require the original purchase proof as well as a verified mobile. No phone-only enumeration.
  * Caller must be a trusted customer-session adapter. Return null for nonowners and unavailable tickets. */
 public function retrievePublicTicket(string $phone,string $res,string $key,TicketKeyring $ring,?string $mediaRoot=null):?array{
  if(!preg_match('/^\+989[0-9]{9}$/D',$phone)||!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('invalid fields');
  self::id($res);
  return $this->atomic(function()use($phone,$res,$key,$ring,$mediaRoot){
   $actor=self::PUBLIC_AUDIT_ACTOR;
   $u=$this->row('SELECT * FROM users WHERE id=? FOR UPDATE',[$actor]);
   if(!$u||$u['username']!==self::PUBLIC_AUDIT_NAME||(int)$u['enabled']!==0||(string)$u['auth_epoch']!=='1'||$this->row('SELECT 1 FROM user_roles WHERE user_id=? LIMIT 1',[$actor])||$this->row('SELECT 1 FROM event_access WHERE user_id=? LIMIT 1',[$actor]))throw new RuntimeException('public checkout unavailable');
   $i=$this->row("SELECT response_safe_json FROM idempotency_records WHERE scope='public-hold' AND actor_key=? AND idem_key=? AND status='completed'",[$actor,$key]);
   if(!$i)return null;$old=json_decode($i['response_safe_json'],true,16,JSON_THROW_ON_ERROR);
   if(($old['reservation_id']??null)!==$res)return null;
   $link=$this->row("SELECT event_id FROM reservations WHERE id=? AND source='web' AND created_by IS NULL",[$res]);if(!$link)return null;
   $event=$link['event_id'];$ev=$this->row('SELECT * FROM events WHERE id=? FOR UPDATE',[$event]);
   if(!$ev||$ev['org_id']!==$u['org_id']||!in_array($ev['status'],['scheduled','active'],true)||$ev['ends_at']<=$this->moment())return null;
   $r=$this->row("SELECT * FROM reservations WHERE id=? AND event_id=? AND source='web' AND created_by IS NULL FOR UPDATE",[$res,$event]);
   if(!$r||!is_string($r['phone_snapshot'])||!hash_equals($r['phone_snapshot'],$phone)||$r['status']!=='confirmed'||(int)$r['admitted_count']>=(int)$r['quantity'])return null;
   if(!$this->row("SELECT 1 FROM tickets WHERE reservation_id=? AND event_id=? AND status='active'",[$res,$event]))return null;
   return $this->ticketMaterial($ev,$actor,$event,$res,$ring,null,$mediaRoot,'public.ticket.material_requested');
  });
 }

 /** Caller holds a transaction. Preserve actor/event/reservation/ticket lock order. */
 private function lockSmsOwner(string $phone,string $res,string $key):array{
  self::id($res);self::payId($key);if(!preg_match('/^\+989[0-9]{9}$/D',$phone))throw new RuntimeException('sms unavailable');
   $actor=self::PUBLIC_AUDIT_ACTOR;$u=$this->paymentActor();
   $i=$this->row("SELECT response_safe_json FROM idempotency_records WHERE scope='public-hold' AND actor_key=? AND idem_key=? AND status='completed'",[$actor,$key]);
   if(!$i||(json_decode($i['response_safe_json'],true,16,JSON_THROW_ON_ERROR)['reservation_id']??null)!==$res)throw new RuntimeException('sms unavailable');
   $link=$this->row("SELECT event_id FROM reservations WHERE id=? AND source='web' AND created_by IS NULL",[$res]);
   if(!$link)throw new RuntimeException('sms unavailable');
   $event=$link['event_id'];$ev=$this->row('SELECT * FROM events WHERE id=? FOR UPDATE',[$event]);
   $r=$this->row("SELECT * FROM reservations WHERE id=? AND event_id=? AND source='web' AND created_by IS NULL FOR UPDATE",[$res,$event]);$m=$this->moment();
   if(!$ev||$ev['org_id']!==$u['org_id']||!in_array($ev['status'],['scheduled','active'],true)||$ev['ends_at']<=$m||!$r||$r['status']!=='confirmed'||(int)$r['admitted_count']>=(int)$r['quantity']||!is_string($r['phone_snapshot'])||!hash_equals($r['phone_snapshot'],$phone))throw new RuntimeException('sms unavailable');
   $t=$this->row("SELECT id FROM tickets WHERE reservation_id=? AND event_id=? AND status='active' FOR UPDATE",[$res,$event]);if(!$t)throw new RuntimeException('sms unavailable');
  return [$event,$t,$m];
 }
 /** One explicit retry of the same ticket only after a documented rejection
  * before provider acceptance. A durable audit row preserves the first rejection
  * and limits retries; the existing ticket row and event lock serialize claims. */
 private function smsRetryAllowed(array $a,string $provider,string $account,string $template):bool{
  return $a['state']==='failed'&&$a['message_id']===null&&!(bool)$a['review_required']&&$a['provider']===$provider&&$a['account_revision']===$account&&$a['template_revision']===$template&&\SoknaEvents\SmsLab\SmsContract::definitelyNotSubmitted($provider,$a['provider_code'])&&!$this->row("SELECT id FROM audit_events WHERE entity_type='ticket' AND entity_id=? AND action='ticket.sms_retry_claimed' LIMIT 1",[$a['ticket_id']]);
 }
 /** Provider coordinates are internal, never projected into an HTTP response. */
 private function smsDescriptor(?array $a,string $provider,string $account,string $template,bool $reservePoll=true):array{
  if(!$a)return ['state'=>'not_requested','review'=>false,'poll'=>null,'retry_allowed'=>false];
  $safe=['state'=>$a['state'],'review'=>(bool)$a['review_required'],'poll'=>null,'retry_allowed'=>false];
  if($a['provider']!==$provider||$a['account_revision']!==$account||$a['template_revision']!==$template){$safe['review']=true;return $safe;}
  if(!$reservePoll){$safe['retry_allowed']=$this->smsRetryAllowed($a,$provider,$account,$template);return $safe;}
  if($a['message_id']===null||in_array($a['state'],['delivered','failed'],true)||$a['review_required'])return $safe;
  $now=$this->moment();$cut=(new DateTimeImmutable($now,new DateTimeZone('UTC')))->modify('-30 seconds')->format('Y-m-d H:i:s.u');
  if($a['checked_at']!==null&&$a['checked_at']>$cut)return $safe;
  // Reserve the poll under lock. A timeout does not fabricate a new delivery state.
  // checked_at represents last check attempt; delivered_at is only affirmative evidence.
  $this->q('UPDATE ticket_sms_attempts SET checked_at=?,version=version+1 WHERE id=?',[$now,$a['id']]);
  $safe['poll']=['id'=>$a['id'],'version'=>(int)$a['version']+1,'message_id'=>$a['message_id']];
  return $safe;
 }
 public function ownerSmsDescriptor(string $phone,string $res,string $key,string $provider,string $account,string $template,bool $reservePoll=true):array{
  return $this->atomic(function()use($phone,$res,$key,$provider,$account,$template,$reservePoll){
   [$event,$t]=$this->lockSmsOwner($phone,$res,$key);
   return $this->smsDescriptor($this->row('SELECT * FROM ticket_sms_attempts WHERE ticket_id=? FOR UPDATE',[$t['id']]),$provider,$account,$template,$reservePoll);
  });
 }
 public function staffSmsDescriptor(string $actor,string $epoch,string $event,string $id,string $provider,string $account,string $template):array{
  self::id($id);
  return $this->atomic(function()use($actor,$epoch,$event,$id,$provider,$account,$template){
   $this->lockScope($actor,$epoch,$event,'events.manage');$this->requirePermission($actor,$event,'reports.read');
   $a=$this->row('SELECT * FROM ticket_sms_attempts WHERE event_id=? AND id=? FOR UPDATE',[$event,$id]);
   if(!$a)throw new RuntimeException('sms unavailable');
   return $this->smsDescriptor($a,$provider,$account,$template);
  });
 }
 /** Durable claim with at most one explicit retry after definite non-submission. No network or raw recipient/payload in the ledger. */
 public function claimTicketSms(string $phone,string $res,string $key,string $provider,string $account,string $template,bool $retry=false):array{
  self::id($res);self::payId($key);
  if(!preg_match('/^\+989[0-9]{9}$/D',$phone)||!in_array($provider,\SoknaEvents\SmsLab\SmsContract::PROVIDERS,true)||!preg_match('/^[a-f0-9]{64}$/D',$account)||!preg_match('/^[a-f0-9]{64}$/D',$template))throw new RuntimeException('sms unavailable');
  return $this->atomic(function()use($phone,$res,$key,$provider,$account,$template,$retry){
   [$event,$t,$m]=$this->lockSmsOwner($phone,$res,$key);$actor=self::PUBLIC_AUDIT_ACTOR;
   $old=$this->row('SELECT * FROM ticket_sms_attempts WHERE ticket_id=? FOR UPDATE',[$t['id']]);
   if($old){
    if(!$retry||!$this->smsRetryAllowed($old,$provider,$account,$template))return ['id'=>$old['id'],'claimed'=>false,'state'=>$old['state'],'review'=>(bool)$old['review_required'],'version'=>(int)$old['version']];
    $ev=$this->row('SELECT org_id FROM events WHERE id=?',[$event]);if(!$ev)throw new RuntimeException('sms unavailable');
    $this->audit($ev,$actor,'ticket.sms_retry_claimed','ticket',$t['id'],self::uuid(),$m,['attempt'=>$old['id'],'previous_state'=>'failed','provider'=>$provider,'provider_code'=>$old['provider_code'],'previous_version'=>(int)$old['version']]);
    $this->q("UPDATE ticket_sms_attempts SET state='requesting',provider_code=NULL,checked_at=NULL,version=version+1 WHERE id=?",[$old['id']]);
    $seats=$this->allocationLabels($event,$res);return ['id'=>$old['id'],'claimed'=>true,'state'=>'requesting','review'=>false,'version'=>(int)$old['version']+1]+($seats?['seats'=>$seats]:[]);
   }
   if($retry)throw new RuntimeException('sms unavailable');
   $id=self::uuid();$local='0'.substr($phone,3);$mask=substr($local,0,4).'*****'.substr($local,-2);
   $this->q("INSERT INTO ticket_sms_attempts(id,event_id,reservation_id,ticket_id,actor_id,provider,account_revision,template_revision,recipient_mask,state,created_at) VALUES(?,?,?,?,?,?,?,?,?,'requesting',?)",[$id,$event,$res,$t['id'],$actor,$provider,$account,$template,$mask,$m]);
   $seats=$this->allocationLabels($event,$res);return ['id'=>$id,'claimed'=>true,'state'=>'requesting','review'=>false,'version'=>1]+($seats?['seats'=>$seats]:[]);
  });
 }
 /** Internal provider observation only, never a browser assertion. */
 public function observeTicketSms(string $id,int $version,string $account,string $template,array $receipt):array{
  self::id($id);$norm=\SoknaEvents\SmsLab\SmsContract::result($receipt['provider']??'',$receipt['state']??'',$receipt['message_id']??null,$receipt['provider_code']??null);
  if($receipt!==$norm||!in_array($receipt['state'],['accepted','sent','delivered','failed','unknown'],true))throw new RuntimeException('sms receipt');
  return $this->atomic(function()use($id,$version,$account,$template,$receipt){
   $u=$this->paymentActor();$link=$this->row('SELECT event_id FROM ticket_sms_attempts WHERE id=?',[$id]);if(!$link)throw new RuntimeException('sms unavailable');
   $ev=$this->row('SELECT org_id FROM events WHERE id=? FOR UPDATE',[$link['event_id']]);if(!$ev||$ev['org_id']!==$u['org_id'])throw new RuntimeException('sms unavailable');
   $a=$this->row('SELECT * FROM ticket_sms_attempts WHERE id=? FOR UPDATE',[$id]);
   if(!$a||$a['provider']!==$receipt['provider']||$a['account_revision']!==$account||$a['template_revision']!==$template||($a['message_id']!==null&&$a['message_id']!==$receipt['message_id'])||($a['state']==='failed'&&$a['message_id']!==$receipt['message_id']))throw new RuntimeException('sms receipt mismatch');
   if((int)$a['version']!==$version)throw new RuntimeException('stale sms observation');
   $r=$receipt;$review=(bool)$a['review_required'];
   if($a['message_id']!==null){
    $prev=\SoknaEvents\SmsLab\SmsContract::result($a['provider'],$a['state'],$a['message_id'],$a['provider_code']);
    $out=\SoknaEvents\SmsLab\SmsContract::reconcile($prev,$receipt);$r=$out['receipt'];$review=$review||$out['review'];
   }elseif($a['state']==='failed'){$r=\SoknaEvents\SmsLab\SmsContract::result($a['provider'],'failed',null,$a['provider_code']);}
   if($r['message_id']!==null&&$this->row('SELECT 1 FROM ticket_sms_attempts WHERE provider=? AND account_revision=? AND message_id=? AND id<>?',[$a['provider'],$account,$r['message_id'],$id]))throw new RuntimeException('sms receipt collision');
   $m=$this->moment();$delivered=$r['state']==='delivered'?($a['delivered_at']??$m):null;
   $this->q('UPDATE ticket_sms_attempts SET state=?,message_id=?,provider_code=?,checked_at=?,delivered_at=?,review_required=?,version=version+1 WHERE id=?',[$r['state'],$r['message_id'],$r['provider_code'],$m,$delivered,$review?1:0,$id]);
   return ['id'=>$id,'state'=>$r['state'],'review'=>$review,'version'=>$version+1];
  });
 }
 /** Event-scoped report: never returns account, provider message ID or full number. */
 public function smsReport(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','reservation','before','before_id','limit']);$event=$b['event'];$res=$b['reservation'];$before=$b['before'];$id=$b['before_id'];$limit=$b['limit'];
  self::id($event);if($res!==null)self::id($res);
  if(($before===null)!==($id===null)||!is_int($limit)||$limit<1||$limit>100)throw new RuntimeException('invalid fields');
  if($before!==null){self::id($id);if(!is_string($before)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}\+00:00$/D',$before))throw new RuntimeException('invalid fields');$before=str_replace('T',' ',substr($before,0,-6));}
  return $this->atomic(function()use($actor,$epoch,$event,$res,$before,$id,$limit){
   $this->lockScope($actor,$epoch,$event,'reports.read');
   if($res!==null&&!$this->row('SELECT id FROM reservations WHERE id=? AND event_id=?',[$res,$event]))throw new RuntimeException('reservation unavailable');
   $where='event_id=?'.($res===null?'':' AND reservation_id=?');$args=$res===null?[$event]:[$event,$res];
   $counts=$this->row("SELECT COUNT(*) attempts,COUNT(CASE WHEN state='requesting' THEN 1 END) requesting,COUNT(CASE WHEN state='accepted' THEN 1 END) accepted,COUNT(CASE WHEN state='sent' THEN 1 END) sent,COUNT(CASE WHEN state='delivered' THEN 1 END) delivered,COUNT(CASE WHEN state='failed' THEN 1 END) failed,COUNT(CASE WHEN state='unknown' THEN 1 END) unknown,COUNT(DISTINCT CASE WHEN state='delivered' THEN ticket_id END) delivered_tickets,COUNT(CASE WHEN review_required=1 THEN 1 END) review FROM ticket_sms_attempts WHERE ".$where,$args);
   $rows=$this->q('SELECT id,reservation_id,ticket_id,provider,recipient_mask,state,created_at,checked_at,delivered_at,review_required FROM ticket_sms_attempts WHERE '.$where.($before===null?'':' AND (created_at<? OR (created_at=? AND id<?))').' ORDER BY created_at DESC,id DESC LIMIT '.$limit,$before===null?$args:[...$args,$before,$before,$id])->fetchAll(PDO::FETCH_ASSOC);
   foreach($rows as &$r){foreach(['created_at','checked_at','delivered_at'] as $k)$r[$k]=$r[$k]===null?null:(new \DateTimeImmutable($r[$k],new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP');$r['review_required']=(bool)$r['review_required'];$r['attempt_no']=1;$r['resend_of']=null;}unset($r);
   $ticket=null;if($res!==null)$ticket=$this->row("SELECT 1 FROM tickets WHERE reservation_id=? AND status='active'",[$res])?'active':($this->row('SELECT 1 FROM tickets WHERE reservation_id=?',[$res])?'revoked':'not_issued');
   return ['event'=>$event,'reservation'=>$res,'ticket_state'=>$ticket,'counts'=>array_map('intval',$counts),'rows'=>$rows];
  });
 }
 /** Confirmed ticket moves are same-tariff only, preserving original ledger and discount. */
 private function seatMoveContext(array $ev,string $res,string $moment):?array{
  if(!$this->seatSalesEnabled())return null;
  $current=$this->q('SELECT place_key,ticket_type_id,quantity,label_snapshot FROM seat_allocations WHERE reservation_id=? AND event_id=? ORDER BY place_key',[$res,$ev['id']])->fetchAll(PDO::FETCH_ASSOC);if(!$current)return null;
  if($this->row("SELECT 1 FROM payment_intents WHERE reservation_id=? AND (state<>'credited' OR review_required=1)",[$res])||$this->row("SELECT 1 FROM payment_entries WHERE reservation_id=? AND kind='refund'",[$res]))return null;
  $d=$this->seatingInventory($ev,$moment);if(!$d)return null;
  foreach($current as &$a){$a['quantity']=(int)$a['quantity'];$k=$a['place_key'];$t=$a['ticket_type_id'];$n=$a['quantity'];if(($d['occupied'][$k]??0)<$n||($d['sold'][$k]??0)<$n||($d['used'][$t]??0)<$n)throw new RuntimeException('allocation capacity inconsistent');$d['occupied'][$k]-=$n;$d['sold'][$k]-=$n;$d['used'][$t]-=$n;}unset($a);
  return ['inventory'=>$d,'current'=>$current];
 }
 private function moveMap(array $context):array{
  $d=$context['inventory'];$map=[];foreach($d['info']['places'] as $k=>$p){$t=$d['resolved'][$k]['type'];$quota=$d['quotas'][$t];$remaining=max(0,$p['capacity']-($d['occupied'][$k]??0));if($quota!==null)$remaining=min($remaining,max(0,$quota-($d['used'][$t]??0)));$map[$k]=$p+['price_irr'=>$d['resolved'][$k]['price_irr'],'type'=>$t,'remaining'=>$remaining,'quota_remaining'=>$quota===null?null:max(0,$quota-($d['used'][$t]??0)),'occupied'=>$d['occupied'][$k]??0,'sold'=>$d['sold'][$k]??0];}
  return ['map'=>['name'=>$d['v']['name'],'layout'=>$d['v']['layout'],'places'=>$map],'current'=>array_map(fn($a)=>['place'=>$a['place_key'],'quantity'=>$a['quantity']],$context['current'])];
 }
 private function moveConfirmedPlaces(array $ev,array $r,array $selection,string $moment):array{
  $ctx=$this->seatMoveContext($ev,$r['id'],$moment);if(!$ctx)throw new RuntimeException('reissue unavailable');$d=$ctx['inventory'];$chosen=VenueLayout::selection($d['info'],$d['resolved'],$selection,$d['occupied']);
  $expected=[];foreach($this->q('SELECT ticket_type_id,SUM(quantity) qty FROM reservation_items WHERE reservation_id=? GROUP BY ticket_type_id',[$r['id']]) as $line)$expected[$line['ticket_type_id']]=(int)$line['qty'];ksort($expected,SORT_STRING);
  if($chosen['quantity']!==(int)$r['quantity']||array_map(fn($l)=>$l['quantity'],$chosen['lines'])!==$expected)throw new RuntimeException('seat move requires identical tariff quantities');
  foreach($chosen['lines'] as $tid=>$line){$q=$d['quotas'][$tid];if($q!==null&&($d['used'][$tid]??0)+$line['quantity']>$q)throw new RuntimeException('capacity insufficient');}
  $this->q('DELETE FROM seat_allocations WHERE reservation_id=? AND event_id=?',[$r['id'],$ev['id']]);$after=[];foreach($chosen['places'] as $a){$this->q('INSERT INTO seat_allocations(reservation_id,event_id,place_key,ticket_type_id,quantity,label_snapshot) VALUES(?,?,?,?,?,?)',[$r['id'],$ev['id'],$a['key'],$a['type'],$a['quantity'],$a['label']]);$after[]=['place_key'=>$a['key'],'ticket_type_id'=>$a['type'],'quantity'=>$a['quantity'],'label_snapshot'=>$a['label']];}
  return ['before'=>$ctx['current'],'after'=>$after];
 }
 /** Safe, event-scoped management detail. No token, key or financial data. */
 /** Durable per-reservation replacement marker in the existing transactional ledger.
  * The pending scope uses the reservation UUID as actor_key; the initiating actor is
  * retained inside the marker. No credentials, reason text, or seat selection stored. */
 private function reissueMarker(array $row,string $event,string $res):array{
  $m=json_decode($row['response_safe_json'],true,16,JSON_THROW_ON_ERROR);
  if(!is_array($m)||($m['event']??null)!==$event||($m['reservation']??null)!==$res||($m['key']??null)!==$row['idem_key']||!is_int($m['ticket_version']??null)||$m['ticket_version']<1||$m['ticket_version']>=2147483647||!is_string($m['key'])||!preg_match('/^[a-f0-9]{32}$/D',$m['key'])||!is_string($m['digest']??null)||!preg_match('/^[a-f0-9]{64}$/D',$m['digest']))throw new RuntimeException('invalid receipt');
  self::id($m['actor']??null);return $m;
 }
 private function pendingReissue(string $event,string $res):?array{
  $rows=$this->q("SELECT idem_key,response_safe_json FROM idempotency_records WHERE scope='ticket-reissue-pending' AND actor_key=? AND status='in_progress' LIMIT 2",[$res])->fetchAll(PDO::FETCH_ASSOC);
  if(count($rows)>1)throw new RuntimeException('pending management');return $rows?$this->reissueMarker($rows[0],$event,$res):null;
 }
 private function publicReissueMarker(array $m):array{return ['reservation'=>$m['reservation'],'ticket_version'=>$m['ticket_version'],'key'=>$m['key']];}
 public function prepareTicketReissue(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','reservation','ticket_version','reason','key',...(array_key_exists('places',$b)?['places']:[])]);
  $event=self::id($b['event']);$res=self::id($b['reservation']);$version=$b['ticket_version'];$reason=$b['reason'];$key=$b['key'];$move=null;
  if(!is_int($version)||$version<1||$version>=2147483647||!is_string($reason)||!self::privateNote($reason,250)||trim($reason)===''||!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('invalid fields');
  if(array_key_exists('places',$b)){if(!is_array($b['places']))throw new RuntimeException('invalid fields');$move=VenueLayout::normalizeSelection($b['places']);}
  $digest=hash('sha256',json_encode([$event,$res,$version,$reason,...($move===null?[]:[$move])],JSON_THROW_ON_ERROR));$m=['event'=>$event,'reservation'=>$res,'ticket_version'=>$version,'key'=>$key,'actor'=>$actor,'digest'=>$digest];
  return $this->atomic(function()use($actor,$epoch,$event,$res,$version,$key,$m,$digest){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');$this->requirePermission($actor,$event,'tickets.distribute');$this->requirePermission($actor,$event,'iam.manage');
   $r=$this->row('SELECT status,admitted_count FROM reservations WHERE id=? AND event_id=? FOR UPDATE',[$res,$event]);if(!$r)throw new RuntimeException('reissue unavailable');
   $prior=$this->pendingReissue($event,$res);if($prior!==null){if($prior['actor']!==$actor||$prior['key']!==$key||$prior['ticket_version']!==$version||!hash_equals($prior['digest'],$digest))throw new RuntimeException('pending management');return ['pending'=>$this->publicReissueMarker($m)];}
   $moment=$this->moment();$t=$this->row("SELECT version FROM tickets WHERE reservation_id=? AND event_id=? AND status='active' FOR UPDATE",[$res,$event]);
   if($r['status']!=='confirmed'||(int)$r['admitted_count']!==0||!$t||!in_array($ev['status'],['scheduled','active'],true)||$ev['ends_at']<=$moment)throw new RuntimeException('reissue unavailable');
   if((int)$t['version']!==$version)throw new RuntimeException('stale ticket');
   if($this->row("SELECT 1 FROM idempotency_records WHERE (scope='ticket-reissue' AND actor_key=? OR scope='ticket-reissue-pending' AND actor_key=?) AND idem_key=?",[$actor,$res,$key]))throw new RuntimeException('idempotency mismatch');
   $this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at,response_safe_json) VALUES('ticket-reissue-pending',?,?,?,'in_progress',?,?)",[$res,$key,$digest,$moment,json_encode($m,JSON_THROW_ON_ERROR)]);
   return ['pending'=>$this->publicReissueMarker($m)];
  });
 }
 /** Review an exact key under the event mutex. A missing receipt is UNKNOWN.
  * Explicit release fences an uncommitted key before another replacement can start.
  * A completed receipt wins over a fence, including a delayed original request. */
 public function reviewTicketReissue(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','reservation','key','release']);$event=self::id($b['event']);$res=self::id($b['reservation']);$key=$b['key'];$release=$b['release'];
  if(!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key)||!is_bool($release))throw new RuntimeException('invalid fields');
  return $this->atomic(function()use($actor,$epoch,$event,$res,$key,$release){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');$this->requirePermission($actor,$event,'tickets.distribute');$this->requirePermission($actor,$event,'iam.manage');
   if(!$this->row('SELECT 1 FROM reservations WHERE id=? AND event_id=? FOR UPDATE',[$res,$event]))throw new RuntimeException('reissue unavailable');
   $row=$this->row("SELECT idem_key,status,response_safe_json FROM idempotency_records WHERE scope='ticket-reissue-pending' AND actor_key=? AND idem_key=? FOR UPDATE",[$res,$key]);if(!$row)throw new RuntimeException('pending management');
   $m=$this->reissueMarker($row,$event,$res);$version=$m['ticket_version'];$pending=$row['status']==='in_progress';
   $old=$this->row("SELECT status,request_hash,response_safe_json FROM idempotency_records WHERE scope='ticket-reissue' AND actor_key=? AND idem_key=? FOR UPDATE",[$m['actor'],$key]);
   $out=['reservation_id'=>$res,'key'=>$key,'original_version'=>$version,'recorded'=>false,'fenced'=>false,'pending'=>$pending];
   if($old){
    if(!hash_equals($m['digest'],$old['request_hash']))throw new RuntimeException('invalid receipt');
    $r=json_decode($old['response_safe_json'],true,16,JSON_THROW_ON_ERROR);
    if($old['status']==='completed'){
     $tid=self::id($r['ticket_id']??null);if(($r['reservation_id']??null)!==$res||($r['ticket_version']??null)!==$version+1||($r['status']??null)!=='reissued'||!$this->row('SELECT 1 FROM tickets WHERE id=? AND reservation_id=? AND event_id=? AND version=?',[$tid,$res,$event,$version+1]))throw new RuntimeException('invalid receipt');
     $out['recorded']=true;$out['ticket_id']=$tid;$out['ticket_version']=$version+1;$out['status']='reissued';
    }elseif($old['status']==='review'&&is_array($r)&&count($r)===3&&($r['reservation_id']??null)===$res&&($r['original_version']??null)===$version&&($r['fenced']??null)===true)$out['fenced']=true;
    else throw new RuntimeException('pending management');
   }elseif($release&&$pending){
    $fence=['reservation_id'=>$res,'original_version'=>$version,'fenced'=>true];$this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at,response_safe_json) VALUES('ticket-reissue',?,?,?,'review',?,?)",[$m['actor'],$key,$m['digest'],$this->moment(),json_encode($fence,JSON_THROW_ON_ERROR)]);$out['fenced']=true;
   }
   if(!$pending&&!$out['recorded']&&!$out['fenced'])throw new RuntimeException('invalid receipt');
   if($release&&$pending){
    $state=$out['recorded']?'completed':'review';if(!$out['recorded']&&!$out['fenced'])throw new RuntimeException('pending management');
    if($this->q("UPDATE idempotency_records SET status=? WHERE scope='ticket-reissue-pending' AND actor_key=? AND idem_key=? AND status='in_progress'",[$state,$res,$key])->rowCount()!==1)throw new RuntimeException('pending management');
    $this->audit($ev,$actor,'ticket.reissue_reviewed','reservation',$res,$key,$this->moment(),['recorded'=>$out['recorded'],'original_version'=>$version]);$out['pending']=false;
   }
   return $out;
  });
 }
 public function ticketManagement(string $actor,string $epoch,string $event,string $res):array{
  self::id($res);
  return $this->atomic(function()use($actor,$epoch,$event,$res){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');
   $this->requirePermission($actor,$event,'tickets.distribute');
   $this->requirePermission($actor,$event,'iam.manage');
   $r=$this->row('SELECT status,admitted_count FROM reservations WHERE id=? AND event_id=? FOR UPDATE',[$res,$event]);
   $t=$this->row("SELECT version FROM tickets WHERE reservation_id=? AND event_id=? AND status='active' FOR UPDATE",[$res,$event]);
   if(!$r)throw new RuntimeException('reissue unavailable');
   $pending=$this->pendingReissue($event,$res);if($pending!==null)return ['reservation'=>$res,'ticket_version'=>$t===null?null:(int)$t['version'],'can_reissue'=>false,'pending_reissue'=>$this->publicReissueMarker($pending)];
   $ok=$r['status']==='confirmed'&&(int)$r['admitted_count']===0&&$t!==null&&in_array($ev['status'],['scheduled','active'],true)&&$ev['ends_at']>$this->moment();
   return ['reservation'=>$res,'ticket_version'=>$t===null?null:(int)$t['version'],'can_reissue'=>$ok]+($ok&&($move=$this->seatMoveContext($ev,$res,$this->moment()))?['seat_move'=>$this->moveMap($move)]:[]);
  });
 }
 public function reissueAuthorized(string $actor,string $epoch,array $b,TicketCrypto $crypto):array{
  self::fields($b,['event','reservation','ticket_version','reason','key','username','password',...(array_key_exists('places',$b)?['places']:[])]);
  if(!is_string($b['username'])||!is_string($b['password']))throw new RuntimeException('invalid fields');
  $this->ticketManagement($actor,$epoch,$b['event'],$b['reservation']);
  $hash=$this->managerReauth($actor,$epoch,$b['username'],$b['password'],null);
  unset($b['username'],$b['password']);return $this->reissueTicket($actor,$epoch,$b,$crypto,$hash);
 }
 /** Privileged replacement, never a new sale. Keep immutable display/brand and ledger.
  * No replacement after any admission; exact retry returns only safe IDs, never a token. */
 public function reissueTicket(string $actor,string $epoch,array $b,TicketCrypto $crypto,?string $verifiedHash=null):array{
  self::fields($b,['event','reservation','ticket_version','reason','key',...(array_key_exists('places',$b)?['places']:[])]);
  $move=null;if(array_key_exists('places',$b)){if($verifiedHash===null||!is_array($b['places']))throw new RuntimeException('reissue unavailable');$move=VenueLayout::normalizeSelection($b['places']);}
  $event=self::id($b['event']);$res=self::id($b['reservation']);$version=$b['ticket_version'];$reason=$b['reason'];$key=$b['key'];
  if(!is_int($version)||$version<1||$version>=2147483647||!is_string($reason)||!self::privateNote($reason,250)||trim($reason)===''||!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('invalid fields');
  return $this->atomic(function()use($actor,$epoch,$event,$res,$version,$reason,$key,$crypto,$verifiedHash,$move){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');$this->requirePermission($actor,$event,'tickets.distribute');
   if($verifiedHash!==null){
    $this->requirePermission($actor,$event,'iam.manage');$u=$this->row('SELECT password_hash FROM users WHERE id=?',[$actor]);
    if(!$u||!hash_equals($u['password_hash'],$verifiedHash))throw new RuntimeException('invalid reauthentication');
   }
   $args=[$event,$res,$version,$reason,...($move===null?[]:[$move])];$pending=$this->pendingReissue($event,$res);
   if($pending!==null&&($verifiedHash===null||$pending['actor']!==$actor||$pending['key']!==$key||$pending['ticket_version']!==$version||!hash_equals($pending['digest'],hash('sha256',json_encode($args,JSON_THROW_ON_ERROR)))))throw new RuntimeException('pending management');
   $moment=$this->moment();$old=$this->idem('ticket-reissue',$actor,$key,$args,$moment);if($old!==null)return $old;
   $r=$this->row('SELECT * FROM reservations WHERE id=? AND event_id=? FOR UPDATE',[$res,$event]);
   if(!$r||$r['status']!=='confirmed'||(int)$r['admitted_count']!==0||!in_array($ev['status'],['scheduled','active'],true)||$ev['ends_at']<=$moment)throw new RuntimeException('reissue unavailable');
   $t=$this->row("SELECT * FROM tickets WHERE reservation_id=? AND event_id=? AND status='active' FOR UPDATE",[$res,$event]);if(!$t)throw new RuntimeException('reissue unavailable');
   if((int)$t['version']!==$version)throw new RuntimeException('stale ticket');
   $history=$move===null?null:$this->moveConfirmedPlaces($ev,$r,$move,$moment);
   $m=$crypto->issue($event,$res);$tid=self::uuid();
   if($this->q("UPDATE tickets SET status='revoked',revoked_at=? WHERE id=? AND status='active'",[$moment,$t['id']])->rowCount()!==1)throw new RuntimeException('reissue unavailable');
   $this->q("INSERT INTO tickets(id,reservation_id,event_id,version,token_hash,token_ciphertext,key_version,brand_profile_id,display_snapshot_json,status,issued_at) VALUES(?,?,?,?,?,?,?,?,?,'active',?)",[$tid,$res,$event,$version+1,$m['hash'],$m['ciphertext'],$m['version'],$t['brand_profile_id'],$t['display_snapshot_json'],$moment]);
   if($history!==null)$this->auditAdjustment($ev,$actor,'reservation.seats_moved','reservation',$res,$key,$moment,$reason,['ticket'=>$t['id'],'places'=>$history['before']],['ticket'=>$tid,'places'=>$history['after']]);
   $this->audit($ev,$actor,'ticket.reissued','ticket',$tid,$key,$moment,['previous_ticket'=>$t['id'],'previous_version'=>$version,'version'=>$version+1,'reason'=>$reason]);
   return $this->finish('ticket-reissue',$actor,$key,['reservation_id'=>$res,'ticket_id'=>$tid,'ticket_version'=>$version+1,'status'=>'reissued']);
  });
 }

 private static function tokenHash(string $token):string{
  if(!preg_match('/^[0-9a-f]{64}$/D',$token))throw new RuntimeException('invalid ticket');return hash('sha256',$token);
 }
 private function findTicket(string $event,string $hash):?array{
  return $this->row("SELECT r.*,t.id AS ticket_id,t.status AS ticket_status FROM tickets t JOIN reservations r ON r.id=t.reservation_id AND r.event_id=t.event_id WHERE t.event_id=? AND t.token_hash=? FOR UPDATE",[$event,$hash]);
 }
 /** Search returns an active ticket identifier, never a QR secret or financial data. */
 public function searchAdmission(string $actor,string $epoch,string $event,string $query):array{
  $query=trim(strtr(self::field($query,320),['ي'=>'ی','ى'=>'ی','ك'=>'ک',"\u{200C}"=>'']));if(!preg_match('/^[^\p{C}]{2,80}$/uD',$query))throw new RuntimeException('invalid search');
  return $this->atomic(function()use($actor,$epoch,$event,$query){
   $ev=$this->lockScope($actor,$epoch,$event,'admission.confirm:event');
   if(!in_array($ev['status'],['scheduled','active'],true))return ['event'=>$event,'rows'=>[],'more'=>false];
   $rows=$this->q("SELECT t.id AS ticket,r.first_name_snapshot AS first,r.last_name_snapshot AS last,r.quantity,r.admitted_count AS admitted,RIGHT(r.booking_code,8) AS reference FROM tickets t JOIN reservations r ON r.id=t.reservation_id AND r.event_id=t.event_id WHERE t.event_id=? AND t.status='active' AND r.status='confirmed' AND (LOCATE(?,REPLACE(REPLACE(REPLACE(REPLACE(CONCAT(r.first_name_snapshot,' ',r.last_name_snapshot),'ي','ی'),'ى','ی'),'ك','ک'),'‌',''))>0 OR CONVERT(r.booking_code USING utf8mb4) COLLATE utf8mb4_bin=? OR (CHAR_LENGTH(?)=8 AND RIGHT(CONVERT(r.booking_code USING utf8mb4) COLLATE utf8mb4_bin,8)=?)) ORDER BY r.last_name_snapshot,r.first_name_snapshot,t.id LIMIT 21",[$event,$query,$query,$query,$query])->fetchAll(PDO::FETCH_ASSOC);
   $more=count($rows)>20;$rows=array_slice($rows,0,20);foreach($rows as &$r){$r['quantity']=(int)$r['quantity'];$r['admitted']=(int)$r['admitted'];}unset($r);
   return ['event'=>$event,'rows'=>$rows,'more'=>$more];
  });
 }
 private function admissionTicket(string $event,string $selector,bool $lookup):?array{
  if(!$lookup)return $this->findTicket($event,$selector);
  return $this->row("SELECT r.*,t.id AS ticket_id,t.status AS ticket_status FROM tickets t JOIN reservations r ON r.id=t.reservation_id AND r.event_id=t.event_id WHERE t.event_id=? AND t.id=? FOR UPDATE",[$event,$selector]);
 }
 private static function admissionOpen(array $ev,string $moment):bool{
  return in_array($ev['status'],['scheduled','active'],true)&&$ev['admission_from']!==null&&$ev['admission_to']!==null&&$moment>=$ev['admission_from']&&$moment<$ev['admission_to'];
 }
 public function previewQr(string $actor,string $epoch,string $event,string $token):array{
  return $this->previewAdmission($actor,$epoch,$event,self::tokenHash($token),false);
 }
 public function previewAdmissionTicket(string $actor,string $epoch,string $event,string $ticket):array{
  return $this->previewAdmission($actor,$epoch,$event,self::id($ticket),true);
 }
 private function previewAdmission(string $actor,string $epoch,string $event,string $selector,bool $lookup):array{
  return $this->atomic(function()use($actor,$epoch,$event,$selector,$lookup){
   $ev=$this->lockScope($actor,$epoch,$event,'admission.confirm:event');$r=$this->admissionTicket($event,$selector,$lookup);
   if(!$r||$r['status']!=='confirmed'||$r['ticket_status']!=='active')return ['status'=>'invalid'];
   $a=(int)$r['admitted_count'];$q=(int)$r['quantity'];$state=!self::admissionOpen($ev,$this->moment())?'closed':($a>=$q?'used':($a>0?'partial':'valid'));
   // Legacy schema constrains admissions.method to qr. The transactional audit records
   // distinguish the actual guest-search route without rewriting historical admissions.
   $history=$this->q("SELECT a.delta,a.recorded_at,a.actor_id,CASE WHEN EXISTS(SELECT 1 FROM audit_events l WHERE l.org_id=? AND l.actor_id=a.actor_id AND l.action='admission.confirmed' AND l.entity_type='reservation' AND l.entity_id=a.reservation_id AND l.request_id=a.idempotency_key AND JSON_UNQUOTE(JSON_EXTRACT(l.safe_after_json,'$.entry_source'))='guest_search') THEN 'guest_search' ELSE 'ticket_code' END AS entry_source FROM admissions a WHERE a.event_id=? AND a.reservation_id=? AND a.ticket_id=? ORDER BY a.recorded_at DESC,a.id DESC LIMIT 5",[$ev['org_id'],$event,$r['id'],$r['ticket_id']])->fetchAll(PDO::FETCH_ASSOC);
   $recent=array_map(static fn(array $x)=>['quantity'=>(int)$x['delta'],'recorded_at'=>self::iso($x['recorded_at']),'by_current_account'=>$x['actor_id']===$actor,'entry_source'=>$x['entry_source']],$history);
   $seats=$this->allocationLabels($event,$r['id']);return ['status'=>$state,'first'=>$r['first_name_snapshot'],'last'=>$r['last_name_snapshot'],'quantity'=>$q,'admitted'=>$a,'remaining'=>$q-$a,'recent_admissions'=>$recent]+($seats?['seats'=>$seats]:[]);
  });
 }
 public function admitQr(string $actor,string $epoch,string $event,string $token,int $qty,string $key,?int $expectedAdmitted=null):array{
  return $this->admitTicket($actor,$epoch,$event,self::tokenHash($token),false,$qty,$key,$expectedAdmitted);
 }
 public function admitAdmissionTicket(string $actor,string $epoch,string $event,string $ticket,int $qty,string $key,int $expectedAdmitted):array{
  if(!preg_match('/^[0-9a-f]{32}$/D',$key))throw new RuntimeException('invalid key');
  return $this->admitTicket($actor,$epoch,$event,self::id($ticket),true,$qty,$key,$expectedAdmitted);
 }
 private function admitTicket(string $actor,string $epoch,string $event,string $selector,bool $lookup,int $qty,string $key,?int $expectedAdmitted):array{
  self::field($key,128);if($qty<1||$qty>100000||($expectedAdmitted!==null&&($expectedAdmitted<0||$expectedAdmitted>100000)))throw new RuntimeException('invalid quantity');
  return $this->atomic(function()use($actor,$epoch,$event,$selector,$lookup,$qty,$key,$expectedAdmitted){
   $ev=$this->lockScope($actor,$epoch,$event,'admission.confirm:event');$r=$this->admissionTicket($event,$selector,$lookup);
   if(!$r||$r['status']!=='confirmed'||$r['ticket_status']!=='active')throw new RuntimeException('invalid ticket');
   // Preserve the historical request fingerprint for old clients; new clients bind the read count.
   $args=[$lookup?'guest-search-v1':'qr-v1',$event,$r['id'],$r['ticket_id'],$qty];if($expectedAdmitted!==null)$args[]=$expectedAdmitted;
   $moment=$this->moment();$old=$this->idem('admit',$actor,$key,$args,$moment);if($old!==null)return $old;
   if($expectedAdmitted!==null&&(int)$r['admitted_count']!==$expectedAdmitted)throw new RuntimeException('stale admission preview');
   if(!self::admissionOpen($ev,$moment))throw new RuntimeException('admission closed');
   $admitted=(int)$r['admitted_count']+$qty;if($admitted>(int)$r['quantity'])throw new RuntimeException('admission exceeds remaining');
   $this->q("INSERT INTO admissions(id,event_id,reservation_id,ticket_id,delta,actor_id,method,occurred_at,recorded_at,idempotency_key) VALUES(?,?,?,?,?,?,'qr',?,?,?)",[self::uuid(),$event,$r['id'],$r['ticket_id'],$qty,$actor,$moment,$moment,$key]);
   $this->q('UPDATE reservations SET admitted_count=?,version=version+1 WHERE id=?',[$admitted,$r['id']]);
   $this->audit($ev,$actor,'admission.confirmed','reservation',$r['id'],$key,$moment,$lookup?['entry_source'=>'guest_search']:null);
   return $this->finish('admit',$actor,$key,['reservation_id'=>$r['id'],'admitted'=>$admitted,'remaining'=>(int)$r['quantity']-$admitted]);
  });
 }
 public function expireHolds(string $actor,string $epoch,string $event,int $limit):int{
  if($limit<1||$limit>1000)throw new RuntimeException('invalid limit');
  return $this->atomic(function()use($actor,$epoch,$event,$limit){
   $ev=$this->lockScope($actor,$epoch,$event,'reservations.write');$moment=$this->moment();
   $rows=$this->q("SELECT id FROM reservations WHERE event_id=? AND status='held' AND expires_at<=? ORDER BY expires_at,id LIMIT ".$limit." FOR UPDATE",[$event,$moment])->fetchAll(PDO::FETCH_COLUMN);
   foreach($rows as $id){$this->q("UPDATE reservations SET status='expired',version=version+1 WHERE id=?",[$id]);$this->audit($ev,$actor,'reservation.expired','reservation',$id,'expiry:'.$id,$moment);}
   return count($rows);
  });
 }

 /** Expiration is a strict local Asia/Tehran YYYY-MM-DDTHH:MM value, as in the original UI. */
 public function setDiscountCode(string $actor,string $epoch,string $event,int $version,string $code,?string $kind,?int $value,?int $limit,?string $expires,bool $disable,?string $receiptKey=null):array{
  $receiptKey=$this->managementKey($receiptKey);if(!preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/D',$code))throw new RuntimeException('invalid code');
  return $this->atomic(function()use($actor,$epoch,$event,$version,$code,$kind,$value,$limit,$expires,$disable,$receiptKey){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');
   $prior=$this->managementStart('manage-code',$actor,$receiptKey,$event,$version,[$event,$version,$code,$kind,$value,$limit,$expires,$disable]);if($prior!==null)return $prior;
   if((int)$ev['version']!==$version||!in_array($ev['status'],['draft','scheduled'],true))throw new RuntimeException('stale or immutable event');
   $moment=$this->moment();
   if($disable){
    if($kind!==null||$value!==null||$limit!==null||$expires!==null)throw new RuntimeException('invalid disable');
    $r=$this->row('SELECT id FROM event_discount_codes WHERE event_id=? AND code=? AND enabled=1',[$event,$code]);if(!$r)throw new RuntimeException('unavailable code');$cid=$r['id'];
    $this->q('UPDATE event_discount_codes SET enabled=0 WHERE id=?',[$cid]);
   }else{
    $local=$expires===null?false:DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$expires,new DateTimeZone('Asia/Tehran'));
    if(!$local||$local->format('Y-m-d\TH:i')!==$expires||!in_array($kind,['percent','fixed'],true)||$value===null||$value<1||$value>100000000000000000||($kind==='percent'&&$value>99)||$limit===null||$limit<1||$limit>100000)throw new RuntimeException('invalid code terms');
    $until=$local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    if($until<=$moment||$until>$ev['ends_at'])throw new RuntimeException('invalid code terms');
    if((int)$this->q('SELECT COUNT(*) FROM event_discount_codes WHERE event_id=?',[$event])->fetchColumn()>=50)throw new RuntimeException('code limit');
    if($this->row('SELECT id FROM event_discount_codes WHERE event_id=? AND code=?',[$event,$code]))throw new RuntimeException('code already exists');
    $cid=self::uuid();$this->q('INSERT INTO event_discount_codes(id,event_id,code,kind,value,max_uses,expires_at,enabled,created_at) VALUES(?,?,?,?,?,?,?,1,?)',[$cid,$event,$code,$kind,$value,$limit,$until,$moment]);
   }
   $new=$version+1;$this->q('UPDATE events SET version=? WHERE id=?',[$new,$event]);
   $this->audit($ev,$actor,'event.discount_code','event',$event,self::uuid(),$moment,['code_id'=>$cid,'disabled'=>$disable,'version'=>$new]);
   return $this->managementFinish('manage-code',$actor,$receiptKey,['id'=>$event,'version'=>$new]);
  });
 }

 private function hasPermission(string $actor,string $event,string $permission):bool{
  return $this->row('SELECT 1 FROM event_access ea JOIN user_roles ur ON ur.user_id=ea.user_id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ea.user_id=? AND ea.event_id=? AND rp.permission=? LIMIT 1',[$actor,$event,$permission])!==null;
 }
 private function adjustmentInfo(string $actor,array $ev,array $r,string $moment):array{
  $res=$r['id'];$event=$ev['id'];
  $canCancel=$this->hasPermission($actor,$event,'reservations.cancel');
  $canRefund=$this->hasPermission($actor,$event,'payments.refund');
  $clean=(int)$r['admitted_count']===0&&!$this->row('SELECT 1 FROM admissions WHERE reservation_id=? LIMIT 1',[$res]);
  $live=in_array($ev['status'],['scheduled','active'],true)&&$ev['ends_at']>$moment;
  $ledger=$this->row("SELECT COUNT(CASE WHEN kind='receipt' THEN 1 END) AS receipt_count,COALESCE(SUM(CASE WHEN kind='receipt' THEN amount_irr ELSE 0 END),0) AS receipts,COALESCE(SUM(CASE WHEN kind='refund' THEN amount_irr ELSE 0 END),0) AS refunded FROM payment_entries WHERE reservation_id=?",[$res]);
  $receipt=(int)$ledger['receipts'];$refund=(int)$ledger['refunded'];
  $manual=(int)$ledger['receipt_count']===1&&$receipt>=$refund;
  return ['id'=>$res,'version'=>(int)$r['version'],'first'=>$r['first_name_snapshot'],'last'=>$r['last_name_snapshot'],'status'=>$r['status'],'quantity'=>(int)$r['quantity'],
   'can_correct'=>$live&&$clean&&$r['status']==='held'&&$r['expires_at']>$moment&&(int)$ledger['receipt_count']===0&&$refund===0&&!$this->row('SELECT 1 FROM tickets WHERE reservation_id=? LIMIT 1',[$res]),
   'can_cancel'=>$canCancel&&$live&&$clean&&in_array($r['status'],['held','confirmed'],true),
   'can_refund'=>$canRefund&&$clean&&$r['status']==='cancelled'&&$manual&&$receipt>$refund,
   'finance'=>$canRefund?['received_irr'=>(string)$receipt,'refunded_irr'=>(string)$refund,'remaining_irr'=>(string)($receipt-$refund)]:null];
 }
 public function reservationAdjustment(string $actor,string $epoch,string $event,string $res):array{
  self::id($res);
  return $this->atomic(function()use($actor,$epoch,$event,$res){
   $ev=$this->lockScope($actor,$epoch,$event,'reservations.write');
   $r=$this->row('SELECT * FROM reservations WHERE id=? AND event_id=? FOR UPDATE',[$res,$event]);if(!$r)throw new RuntimeException('forbidden');
   $info=$this->adjustmentInfo($actor,$ev,$r,$this->moment());$pending=$this->pendingAdjustment($event,$res);
   if($pending!==null){$info['can_correct']=$info['can_cancel']=$info['can_refund']=false;if($this->adjustmentPermission($actor,$event,$pending['operation']))$info['pending_adjustment']=$this->publicAdjustmentMarker($pending);else $info['pending_restricted']=true;}
   return $info;
  });
 }
 /** Read the exact committed adjustment of this actor in the authorized event.
  * No matching record is UNKNOWN in this database, not proof of no mutation. */
 public function adjustmentReceipt(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','key']);$event=self::id($b['event']);$key=$b['key'];
  if(!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('invalid fields');
  return $this->atomic(function()use($actor,$epoch,$event,$key){
   $this->lockScope($actor,$epoch,$event,'reservations.write');
   $row=$this->row("SELECT response_safe_json FROM idempotency_records WHERE scope='reservation-adjustment' AND actor_key=? AND idem_key=? AND status='completed'",[$actor,$key]);
   if(!$row)return ['recorded'=>false];
   $r=json_decode($row['response_safe_json'],true,16,JSON_THROW_ON_ERROR);$id=self::id($r['id']??null);$op=$r['operation']??null;$version=$r['version']??null;$status=$r['status']??null;
   if(!in_array($op,['correct','cancel','refund'],true)||!is_int($version)||$version<2||!in_array($status,['held','confirmed','expired','cancelled'],true))throw new RuntimeException('invalid receipt');
   if(!$this->row('SELECT 1 FROM reservations WHERE id=? AND event_id=?',[$id,$event]))return ['recorded'=>false];
   if($op==='cancel')$this->requirePermission($actor,$event,'reservations.cancel');
   if($op==='refund')$this->requirePermission($actor,$event,'payments.refund');
   $amount=$r['recorded_irr']??null;if($amount!==null&&($op!=='refund'||!is_string($amount)||!preg_match('/^[1-9][0-9]{0,17}$/D',$amount)))throw new RuntimeException('invalid receipt');
   return ['recorded'=>true,'id'=>$id,'operation'=>$op,'version'=>$version,'status'=>$status,'recorded_irr'=>$amount];
  });
 }
 private function adjustmentPermission(string $actor,string $event,string $op):bool{
  return $op==='correct'||$op==='cancel'&&$this->hasPermission($actor,$event,'reservations.cancel')||$op==='refund'&&$this->hasPermission($actor,$event,'payments.refund');
 }
 private function adjustmentMarker(array $row,string $event,string $res):array{
  $m=json_decode($row['response_safe_json'],true,16,JSON_THROW_ON_ERROR);
  if(!is_array($m)||count($m)!==9||($m['event']??null)!==$event||($m['reservation']??null)!==$res||($m['key']??null)!==$row['idem_key']||!is_int($m['version']??null)||$m['version']<1||$m['version']>=2147483647||!in_array($m['operation']??null,['correct','cancel','refund'],true)||!in_array($m['status']??null,['held','confirmed','expired','cancelled'],true)||!is_string($m['key'])||!preg_match('/^[a-f0-9]{32}$/D',$m['key'])||!is_string($m['digest']??null)||!preg_match('/^[a-f0-9]{64}$/D',$m['digest'])||!array_key_exists('amount_irr',$m)||($m['operation']==='refund'?(!is_string($m['amount_irr'])||!preg_match('/^[1-9][0-9]{0,17}$/D',$m['amount_irr'])):$m['amount_irr']!==null))throw new RuntimeException('invalid receipt');
  self::id($m['actor']??null);return $m;
 }
 private function pendingAdjustment(string $event,string $res):?array{
  $rows=$this->q("SELECT idem_key,response_safe_json FROM idempotency_records WHERE scope='reservation-adjustment-pending' AND actor_key=? AND status='in_progress' LIMIT 2",[$res])->fetchAll(PDO::FETCH_ASSOC);
  if(count($rows)>1)throw new RuntimeException('pending management');return $rows?$this->adjustmentMarker($rows[0],$event,$res):null;
 }
 private function publicAdjustmentMarker(array $m):array{return ['id'=>$m['reservation'],'version'=>$m['version'],'operation'=>$m['operation'],'status'=>$m['status'],'amount_irr'=>$m['amount_irr'],'key'=>$m['key']];}
 public function prepareAdjustment(string $actor,string $epoch,array $b):array{
  [$event,$res,$version,$op,$first,$last,$amount,$method,$reason,$key]=$this->adjustmentCommand($b);
  $digest=hash('sha256',json_encode([$event,$res,$version,$op,$first,$last,$amount,$method,$reason],JSON_THROW_ON_ERROR));
  return $this->atomic(function()use($actor,$epoch,$event,$res,$version,$op,$amount,$key,$digest){
   $ev=$this->lockScope($actor,$epoch,$event,'reservations.write');if(!$this->adjustmentPermission($actor,$event,$op))throw new RuntimeException('forbidden');
   $r=$this->row('SELECT * FROM reservations WHERE id=? AND event_id=? FOR UPDATE',[$res,$event]);if(!$r)throw new RuntimeException('forbidden');
   $prior=$this->pendingAdjustment($event,$res);if($prior!==null){if($prior['actor']!==$actor||$prior['key']!==$key||!hash_equals($prior['digest'],$digest))throw new RuntimeException('pending management');return ['pending'=>$this->publicAdjustmentMarker($prior)];}
   $moment=$this->moment();$info=$this->adjustmentInfo($actor,$ev,$r,$moment);
   if((int)$r['version']!==$version)throw new RuntimeException('stale reservation');
   if(!$info['can_'.$op])throw new RuntimeException('adjustment unavailable');
   if($op==='refund'){
    if((int)$amount>(int)$info['finance']['remaining_irr'])throw new RuntimeException('refund exceeds balance');
    $receipt=$this->row("SELECT method FROM payment_entries WHERE reservation_id=? AND kind='receipt' FOR UPDATE",[$res]);if(!$receipt||$receipt['method']==='online')throw new RuntimeException('adjustment unavailable');
   }
   if($this->row("SELECT 1 FROM idempotency_records WHERE (scope='reservation-adjustment' AND actor_key=? OR scope='reservation-adjustment-pending' AND actor_key=?) AND idem_key=?",[$actor,$res,$key]))throw new RuntimeException('idempotency mismatch');
   $m=['event'=>$event,'reservation'=>$res,'version'=>$version,'operation'=>$op,'status'=>$r['status'],'amount_irr'=>$amount,'key'=>$key,'actor'=>$actor,'digest'=>$digest];
   $this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at,response_safe_json) VALUES('reservation-adjustment-pending',?,?,?,'in_progress',?,?)",[$res,$key,$digest,$moment,json_encode($m,JSON_THROW_ON_ERROR)]);
   return ['pending'=>$this->publicAdjustmentMarker($m)];
  });
 }
 /** Review never executes the business command. Only an explicit fence may
  * resolve a missing receipt; acknowledgement cannot turn absence into success. */
 public function reviewAdjustment(string $actor,string $epoch,array $b):array{
  self::fields($b,['event','reservation','key','mode']);$event=self::id($b['event']);$res=self::id($b['reservation']);$key=$b['key'];$mode=$b['mode'];
  if(!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key)||!in_array($mode,['read','ack','fence'],true))throw new RuntimeException('invalid fields');
  return $this->atomic(function()use($actor,$epoch,$event,$res,$key,$mode){
   $ev=$this->lockScope($actor,$epoch,$event,'reservations.write');
   if(!$this->row('SELECT 1 FROM reservations WHERE id=? AND event_id=? FOR UPDATE',[$res,$event]))throw new RuntimeException('forbidden');
   $row=$this->row("SELECT idem_key,status,response_safe_json FROM idempotency_records WHERE scope='reservation-adjustment-pending' AND actor_key=? AND idem_key=? FOR UPDATE",[$res,$key]);if(!$row)throw new RuntimeException('pending management');
   $m=$this->adjustmentMarker($row,$event,$res);$op=$m['operation'];$version=$m['version'];if(!$this->adjustmentPermission($actor,$event,$op))throw new RuntimeException('forbidden');
   $pending=$row['status']==='in_progress';$old=$this->row("SELECT status,request_hash,response_safe_json FROM idempotency_records WHERE scope='reservation-adjustment' AND actor_key=? AND idem_key=? FOR UPDATE",[$m['actor'],$key]);
   $out=['id'=>$res,'key'=>$key,'original_version'=>$version,'operation'=>$op,'recorded'=>false,'fenced'=>false,'pending'=>$pending];
   if($old){
    if(!hash_equals($old['request_hash'],$m['digest']))throw new RuntimeException('invalid receipt');
    $r=json_decode($old['response_safe_json'],true,16,JSON_THROW_ON_ERROR);
    if($old['status']==='completed'){
     if(($r['id']??null)!==$res||($r['version']??null)!==$version+1||($r['operation']??null)!==$op||($r['status']??null)!==($op==='cancel'?'cancelled':$m['status'])||($r['recorded_irr']??null)!==$m['amount_irr'])throw new RuntimeException('invalid receipt');
     $out['recorded']=true;$out['version']=$r['version'];$out['status']=$r['status'];$out['recorded_irr']=$m['amount_irr'];
    }elseif($old['status']==='review'&&is_array($r)&&count($r)===4&&($r['id']??null)===$res&&($r['original_version']??null)===$version&&($r['operation']??null)===$op&&($r['fenced']??null)===true)$out['fenced']=true;
    else throw new RuntimeException('pending management');
   }elseif($mode==='fence'&&$pending){
    $fence=['id'=>$res,'original_version'=>$version,'operation'=>$op,'fenced'=>true];
    $this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at,response_safe_json) VALUES('reservation-adjustment',?,?,?,'review',?,?)",[$m['actor'],$key,$m['digest'],$this->moment(),json_encode($fence,JSON_THROW_ON_ERROR)]);$out['fenced']=true;
   }
   if(!$pending&&!$out['recorded']&&!$out['fenced'])throw new RuntimeException('invalid receipt');
   if($mode==='ack'&&!$out['recorded'])throw new RuntimeException('pending management');
   if($mode!=='read'&&$pending){
    if(!$out['recorded']&&!$out['fenced'])throw new RuntimeException('pending management');
    if($this->q("UPDATE idempotency_records SET status=? WHERE scope='reservation-adjustment-pending' AND actor_key=? AND idem_key=? AND status='in_progress'",[$out['recorded']?'completed':'review',$res,$key])->rowCount()!==1)throw new RuntimeException('pending management');
    $this->audit($ev,$actor,'reservation.adjustment_reviewed','reservation',$res,$key,$this->moment(),['recorded'=>$out['recorded'],'operation'=>$op,'original_version'=>$version]);$out['pending']=false;
   }
   return $out;
  });
 }
 private function adjustmentCommand(array $b):array{
  self::fields($b,['event','reservation','version','operation','first','last','amount_irr','method','reason','key']);
  $event=self::id($b['event']);$res=self::id($b['reservation']);$version=$b['version'];$op=$b['operation'];
  $first=$b['first'];$last=$b['last'];$amount=$b['amount_irr'];$method=$b['method'];$reason=$b['reason'];$key=$b['key'];
  if(!is_int($version)||$version<1||$version>=2147483647||!in_array($op,['correct','cancel','refund'],true)||!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key)||!is_string($reason)||!self::privateNote(trim($reason),250))throw new RuntimeException('invalid adjustment');
  $reason=trim($reason);
  if($op==='correct'){
   if(!is_string($first)||!is_string($last)||!self::privateNote(trim($first),80)||!self::privateNote(trim($last),80)||$amount!==null||$method!==null)throw new RuntimeException('invalid adjustment fields');
   $first=trim($first);$last=trim($last);
  }elseif($op==='cancel'){
   if($first!==null||$last!==null||$amount!==null||$method!==null)throw new RuntimeException('invalid adjustment fields');
  }else{
   if($first!==null||$last!==null||!is_string($amount)||!preg_match('/^[1-9][0-9]{0,17}$/D',$amount)||(int)$amount>100000000000000000||!in_array($method,['cash','card_to_card','pos'],true))throw new RuntimeException('invalid adjustment fields');
  }
  return [$event,$res,$version,$op,$first,$last,$amount,$method,$reason,$key];
 }
 public function adjustReservation(string $actor,string $epoch,array $b):array{
  [$event,$res,$version,$op,$first,$last,$amount,$method,$reason,$key]=$this->adjustmentCommand($b);
  return $this->atomic(function()use($actor,$epoch,$event,$res,$version,$op,$first,$last,$amount,$method,$reason,$key){
   $ev=$this->lockScope($actor,$epoch,$event,'reservations.write');
   if($op==='cancel')$this->requirePermission($actor,$event,'reservations.cancel');
   if($op==='refund')$this->requirePermission($actor,$event,'payments.refund');
   $r=$this->row('SELECT * FROM reservations WHERE id=? AND event_id=? FOR UPDATE',[$res,$event]);if(!$r)throw new RuntimeException('forbidden');
   $args=[$event,$res,$version,$op,$first,$last,$amount,$method,$reason];$digest=hash('sha256',json_encode($args,JSON_THROW_ON_ERROR));$pending=$this->pendingAdjustment($event,$res);
   if($pending===null){$marker=$this->row("SELECT idem_key,response_safe_json FROM idempotency_records WHERE scope='reservation-adjustment-pending' AND actor_key=? AND idem_key=? FOR UPDATE",[$res,$key]);if($marker)$pending=$this->adjustmentMarker($marker,$event,$res);}
   if($pending!==null&&($pending['actor']!==$actor||$pending['key']!==$key||!hash_equals($pending['digest'],$digest)))throw new RuntimeException('pending management');
   $moment=$this->moment();$old=$this->idem('reservation-adjustment',$actor,$key,$args,$moment);if($old!==null)return $old;
   if((int)$r['version']!==$version)throw new RuntimeException('stale reservation');
   $info=$this->adjustmentInfo($actor,$ev,$r,$moment);
   if(!$info['can_'.$op])throw new RuntimeException('adjustment unavailable');
   if($op==='correct')$this->q('UPDATE reservations SET first_name_snapshot=?,last_name_snapshot=?,version=version+1 WHERE id=?',[$first,$last,$res]);
   elseif($op==='cancel'){
    $this->q("UPDATE tickets SET status='revoked',revoked_at=? WHERE reservation_id=? AND status='active'",[$moment,$res]);
    $this->q("UPDATE reservations SET status='cancelled',expires_at=NULL,version=version+1 WHERE id=?",[$res]);
   }else{
    if((int)$amount>(int)$info['finance']['remaining_irr'])throw new RuntimeException('refund exceeds balance');
    $receipt=$this->row("SELECT id,method FROM payment_entries WHERE reservation_id=? AND kind='receipt' FOR UPDATE",[$res]);if(($receipt['method']??null)==='online')throw new RuntimeException('online refund requires reconciliation');
    if(!$receipt)throw new RuntimeException('adjustment unavailable');
    $entry=self::uuid();$source='manual-refund:'.$entry;
    $this->q("INSERT INTO payment_entries(id,reservation_id,kind,amount_irr,method,source_key,actor_id,occurred_at,reason) VALUES(?,?,'refund',?,?,?,?,?,?)",[$entry,$res,$amount,$method,$source,$actor,$moment,$reason]);
    $this->q("INSERT INTO refunds(id,receipt_entry_id,amount_irr,status,idempotency_key,refund_entry_id,reason) VALUES(?,?,?,'verified',?,?,?)",[self::uuid(),$receipt['id'],$amount,$source,$entry,$reason]);
    $this->q('UPDATE reservations SET version=version+1 WHERE id=?',[$res]);
   }
   $response=['id'=>$res,'version'=>$version+1,'operation'=>$op,'status'=>$op==='cancel'?'cancelled':$r['status']];if($op==='refund')$response['recorded_irr']=$amount;
   $this->auditAdjustment($ev,$actor,'reservation.'.$op,'reservation',$res,$key,$moment,$reason,['version'=>$version,'status'=>$r['status']],$response);
   return $this->finish('reservation-adjustment',$actor,$key,$response);
  });
 }
 private function auditAdjustment(array $ev,string $actor,string $action,string $entity,string $id,string $key,string $moment,string $reason,array $before,array $after):void{
  $this->q('INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at,reason,safe_before_json,safe_after_json) VALUES(?,?,?,?,?,?,?,?,?,?,?)',[self::uuid(),$ev['org_id'],$actor,$action,$entity,$id,$key,$moment,$reason,json_encode($before,JSON_THROW_ON_ERROR),json_encode($after,JSON_THROW_ON_ERROR)]);
 }
 /** Local-only event cancellation. Public registration/content and external-payment modules are not installed in this slice. */
 public function cancelEvent(string $actor,string $epoch,string $event,int $version,string $reason,string $key):array{
  $reason=trim($reason);
  if($version<1||$version>=2147483647||!self::privateNote($reason,250)||!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('invalid cancellation');
  return $this->atomic(function()use($actor,$epoch,$event,$version,$reason,$key){
   $ev=$this->lockScope($actor,$epoch,$event,'events.manage');
   $this->requirePermission($actor,$event,'reservations.write');$this->requirePermission($actor,$event,'reservations.cancel');
   $this->managementGuard('event-cancellation',$actor,$key,$event,$version);$moment=$this->moment();$old=$this->idem('event-cancellation',$actor,$key,[$event,$version,$reason],$moment);if($old!==null)return $old;
   if((int)$ev['version']!==$version||!in_array($ev['status'],['draft','scheduled'],true)||$ev['ends_at']<=$moment)throw new RuntimeException('event cannot be cancelled');
   if($this->row('SELECT 1 FROM reservations WHERE event_id=? AND admitted_count<>0 LIMIT 1',[$event])||$this->row('SELECT 1 FROM admissions WHERE event_id=? LIMIT 1',[$event]))throw new RuntimeException('participation requires review');
   $expired=$this->q("UPDATE reservations SET status='expired',expires_at=NULL,version=version+1 WHERE event_id=? AND status='held' AND expires_at<=?",[$event,$moment])->rowCount();
   $revoked=$this->q("UPDATE tickets SET status='revoked',revoked_at=? WHERE event_id=? AND status='active'",[$moment,$event])->rowCount();
   $cancelled=$this->q("UPDATE reservations SET status='cancelled',expires_at=NULL,version=version+1 WHERE event_id=? AND status IN('held','confirmed')",[$event])->rowCount();
   $this->q("UPDATE event_public_content SET visibility='archived',publish_at=NULL,version=version+1 WHERE event_id=?",[$event]);
   $this->q("UPDATE events SET status='cancelled',registration_status='closed',version=version+1 WHERE id=?",[$event]);
   $response=['id'=>$event,'version'=>$version+1,'status'=>'cancelled','cancelled_bookings'=>$cancelled,'expired_bookings'=>$expired,'revoked_tickets'=>$revoked,'rejected_requests'=>0];
   $this->auditAdjustment($ev,$actor,'event.cancelled','event',$event,$key,$moment,$reason,['version'=>$version,'status'=>$ev['status']],$response);
   return $this->finish('event-cancellation',$actor,$key,$response);
  });
 }
 /** Local financial/attendance report. Finance SQL is never executed for a report-only actor. */
 /** Finance worklist: one row per intent; no phone, raw gateway response, authority or account fingerprint. */
 public function paymentWorklist(string $actor,string $epoch,array $b):array{
  if(!$this->paymentCandidate)throw new RuntimeException('payment disabled');
  self::fields($b,['event','filter','after','limit']);$event=self::id($b['event']);$after=$b['after'];$limit=$b['limit'];$filter=$b['filter'];
  if($after!==null)self::payId($after);
  if(!is_int($limit)||$limit<1||$limit>100||!in_array($filter,['attention','all'],true))throw new RuntimeException('invalid fields');
  return $this->atomic(function()use($actor,$epoch,$event,$after,$limit,$filter){
   $this->lockScope($actor,$epoch,$event,'reports.read');$this->requirePermission($actor,$event,'reports.finance');
   $sql="SELECT i.id,i.reservation_id,i.state,i.review_required,i.amount_irr,i.updated_at,r.status AS reservation_status,r.version AS reservation_version,r.admitted_count,
    (SELECT COALESCE(SUM(p.amount_irr),0) FROM payment_entries p WHERE p.reservation_id=r.id AND p.kind='receipt' AND p.method='online') AS received_irr,
    (SELECT COALESCE(SUM(p.amount_irr),0) FROM payment_entries p JOIN refunds f ON f.refund_entry_id=p.id JOIN payment_entries receipt ON receipt.id=f.receipt_entry_id WHERE receipt.reservation_id=r.id AND receipt.method='online') AS refunded_irr,
    (SELECT COUNT(*) FROM payment_observations o WHERE o.intent_id=i.id) AS observations,
    CASE WHEN i.authority IS NULL THEN 0 ELSE 1 END AS has_authority
    FROM payment_intents i JOIN reservations r ON r.id=i.reservation_id WHERE r.event_id=?";
   $args=[$event];if($filter==='attention')$sql.=" AND (i.review_required=1 OR i.state IN('dispatching','pending','unknown','review') OR (i.state='credited' AND r.status='cancelled' AND (SELECT COALESCE(SUM(p.amount_irr),0) FROM payment_entries p WHERE p.reservation_id=r.id AND p.kind='refund')<i.amount_irr))";
   if($after!==null){$sql.=' AND i.id>?';$args[]=$after;}
   $rows=$this->q($sql.' ORDER BY i.id LIMIT '.($limit+1),$args)->fetchAll(PDO::FETCH_ASSOC);
   $more=count($rows)>$limit;if($more)array_pop($rows);
   foreach($rows as &$r){
    foreach(['reservation_version','admitted_count','observations'] as $k)$r[$k]=(int)$r[$k];
    foreach(['amount_irr','received_irr','refunded_irr'] as $k)$r[$k]=(string)$r[$k];
    $r['review_required']=(bool)$r['review_required'];$r['has_authority']=(bool)$r['has_authority'];$r['updated_at']=self::iso($r['updated_at']);
    $r['remaining_irr']=(string)((int)$r['received_irr']-(int)$r['refunded_irr']);
    $r['can_record_external_refund']=$r['state']==='credited'&&!$r['review_required']&&$r['reservation_status']==='cancelled'&&$r['admitted_count']===0&&(int)$r['remaining_irr']>0&&$this->hasPermission($actor,$event,'payments.refund')&&$this->hasPermission($actor,$event,'iam.manage');
   }unset($r);
   return ['event'=>$event,'filter'=>$filter,'rows'=>$rows,'next'=>$more?end($rows)['id']:null];
  });
 }
 /** Exact observations for a single scoped finance case. No raw provider payload,
  * account credentials or customer identity. Full coordinates only to the scoped manager. */
 public function paymentDetail(string $actor,string $epoch,array $b):array{
  if(!$this->paymentCandidate)throw new RuntimeException('payment disabled');
  self::fields($b,['event','intent']);$event=self::id($b['event']);$id=$b['intent'];self::payId($id);
  return $this->atomic(function()use($actor,$epoch,$event,$id){
   $this->lockScope($actor,$epoch,$event,'reports.read');$this->requirePermission($actor,$event,'reports.finance');
   $i=$this->row('SELECT i.*,r.status reservation_status,r.version reservation_version FROM payment_intents i JOIN reservations r ON r.id=i.reservation_id WHERE i.id=? AND r.event_id=?',[$id,$event]);
   if(!$i)throw new RuntimeException('forbidden');
   $manager=$this->hasPermission($actor,$event,'iam.manage');
   $mask=static fn($v)=>$v===null?null:($manager?$v:'…'.substr($v,-6));
   $obs=$this->q('SELECT proof_intent,provider,authority,outcome,amount_irr,receipt,decision,observed_at FROM payment_observations WHERE intent_id=? ORDER BY observed_at DESC,proof_sha256 DESC LIMIT 50',[$id])->fetchAll(PDO::FETCH_ASSOC);
   $safe=[];foreach($obs as $o)$safe[]=['outcome'=>$o['outcome'],'decision'=>$o['decision'],'amount_irr'=>$o['amount_irr']===null?null:(string)$o['amount_irr'],'receipt'=>$mask($o['receipt']),'coordinates_match'=>$o['proof_intent']===$id&&$o['provider']===$i['provider']&&$o['authority']===$i['authority'],'observed_at'=>self::iso($o['observed_at'])];
   $notes=$this->q("SELECT reason,created_at FROM audit_events WHERE entity_type='reservation' AND entity_id=? AND action IN('payment.review_noted','payment.review_resolved') ORDER BY created_at DESC,id DESC LIMIT 50",[$i['reservation_id']])->fetchAll(PDO::FETCH_ASSOC);
   foreach($notes as &$n)$n['created_at']=self::iso($n['created_at']);unset($n);
   return $this->paySafe($i)+['event'=>$event,'reservation_status'=>$i['reservation_status'],'reservation_version'=>(int)$i['reservation_version'],'provider'=>in_array(explode(':',$i['provider'],2)[0],['zarinpal','zibal','vandar'],true)?explode(':',$i['provider'],2)[0]:'other','authority'=>$mask($i['authority']),'receipt'=>$mask($i['receipt']),'observations'=>$safe,'notes'=>$notes,'can_note'=>$manager,'staff_reconcile_blocked'=>$manager&&$this->staffReconcileCaseBlocked($id)];
  });
 }
 /** Operator note is an audit event, not an override of verified bank evidence. */
 public function notePaymentReview(string $actor,string $epoch,array $b):array{
  if(!$this->paymentCandidate)throw new RuntimeException('payment disabled');
  self::fields($b,['event','intent','state','review','reason','key']);$event=self::id($b['event']);$id=$b['intent'];self::payId($id);$key=$b['key'];self::payId($key);
  $reason=$b['reason'];
  if(!in_array($b['state'],['prepared','dispatching','pending','unknown','credited','review','failed'],true)||!is_bool($b['review'])||!is_string($reason)||!self::privateNote(trim($reason),250))throw new RuntimeException('invalid fields');
  $reason=trim($reason);
  return $this->atomic(function()use($actor,$epoch,$event,$id,$key,$b,$reason){
   $ev=$this->lockScope($actor,$epoch,$event,'reports.read');
   foreach(['reports.finance','iam.manage'] as $perm)$this->requirePermission($actor,$event,$perm);
   $m=$this->moment();$old=$this->idem('payment-review-note',$actor,$key,[$event,$id,$b['state'],$b['review'],$reason],$m);if($old!==null)return $old;
   $i=$this->row('SELECT i.* FROM payment_intents i JOIN reservations r ON r.id=i.reservation_id WHERE i.id=? AND r.event_id=? FOR UPDATE',[$id,$event]);
   if(!$i)throw new RuntimeException('forbidden');
   if($i['state']!==$b['state']||(bool)$i['review_required']!==$b['review'])throw new RuntimeException('stale payment');
   $safe=$this->paySafe($i);$this->auditAdjustment($ev,$actor,'payment.review_noted','reservation',$i['reservation_id'],$key,$m,$reason,$safe,$safe);
   return $this->finish('payment-review-note',$actor,$key,['intent'=>$id,'noted'=>true,'state'=>$i['state'],'review'=>(bool)$i['review_required']]);
  });
 }
 /** Record a refund already completed OUTSIDE the application by the manager.
  * This is a manual ledger entry, not gateway verification or a money transfer.
  * Original online receipt/intent remain immutable; existing refunds relation links the entries.
  */
 public function recordExternalRefund(string $actor,string $epoch,array $b):array{
  if(!$this->paymentCandidate)throw new RuntimeException('payment disabled');
  self::fields($b,['event','intent','version','amount_irr','method','reference','reason','key','confirmed','username','password']);
  $event=self::id($b['event']);$id=$b['intent'];self::payId($id);$key=$b['key'];self::payId($key);
  $version=$b['version'];$amount=$b['amount_irr'];$method=$b['method'];$reference=$b['reference'];$reason=$b['reason'];
  if(!is_int($version)||$version<1||$version>=2147483647||!is_string($amount)||!preg_match('/^[1-9][0-9]{0,17}$/D',$amount)||(int)$amount>100000000000000000||!in_array($method,['card_to_card','pos','cash','online'],true)||!is_string($reference)||!preg_match('/^[A-Za-z0-9_-]{6,80}$/D',$reference)||!is_string($reason)||!self::privateNote(trim($reason),250)||$b['confirmed']!==true||!is_string($b['username'])||!is_string($b['password']))throw new RuntimeException('invalid fields');
  // Reuse manager reauthentication and check the hash again under the mutation lock.
  $hash=$this->managerReauth($actor,$epoch,$b['username'],$b['password'],null);$reason=trim($reason);
  return $this->atomic(function()use($actor,$epoch,$event,$id,$key,$version,$amount,$method,$reference,$reason,$hash){
   $ev=$this->lockScope($actor,$epoch,$event,'reports.read');
   foreach(['reports.finance','payments.refund','iam.manage'] as $perm)$this->requirePermission($actor,$event,$perm);
   $u=$this->row('SELECT password_hash FROM users WHERE id=?',[$actor]);if(!$u||!hash_equals($hash,$u['password_hash']))throw new RuntimeException('invalid reauthentication');
   $moment=$this->moment();$source='external-refund:'.hash('sha256',$method.'|'.strtoupper($reference));
   $old=$this->idem('external-online-refund',$actor,$key,[$event,$id,$version,$amount,$method,$source,$reason],$moment);if($old!==null)return $old;
   $r=$this->row('SELECT r.* FROM reservations r JOIN payment_intents i ON i.reservation_id=r.id WHERE i.id=? AND r.event_id=? FOR UPDATE',[$id,$event]);
   $i=$this->row('SELECT * FROM payment_intents WHERE id=? FOR UPDATE',[$id]);
   if(!$r||!$i||$i['state']!=='credited'||$i['review_required']||$r['status']!=='cancelled'||(int)$r['admitted_count']!==0||$this->row('SELECT 1 FROM admissions WHERE reservation_id=? LIMIT 1',[$r['id']]))throw new RuntimeException('adjustment unavailable');
   if((int)$r['version']!==$version)throw new RuntimeException('stale reservation');
   $receipt=$this->row("SELECT * FROM payment_entries WHERE reservation_id=? AND kind='receipt' AND method='online' AND source_key=? FOR UPDATE",[$r['id'],'online:'.$id]);
   if(!$receipt||(string)$receipt['amount_irr']!==(string)$i['amount_irr']||$receipt['external_ref']!==$i['receipt'])throw new RuntimeException('adjustment unavailable');
   $returned=(int)$this->q("SELECT COALESCE(SUM(amount_irr),0) FROM payment_entries WHERE reservation_id=? AND kind='refund'",[$r['id']])->fetchColumn();
   if((int)$amount>(int)$receipt['amount_irr']-$returned)throw new RuntimeException('refund exceeds balance');
   // Same external reference cannot be booked twice by changing the stated transfer method.
   $refKeys=array_map(fn($m)=>'external-refund:'.hash('sha256',$m.'|'.strtoupper($reference)),['card_to_card','pos','cash','online']);
   if($this->row('SELECT 1 FROM payment_entries WHERE source_key=? OR (reservation_id=? AND source_key IN(?,?,?,?))',[$source,$r['id'],...$refKeys]))throw new RuntimeException('idempotency mismatch');
   $entry=self::uuid();
   $this->q("INSERT INTO payment_entries(id,reservation_id,kind,amount_irr,method,source_key,actor_id,occurred_at,reason) VALUES(?,?,'refund',?,?,?,?,?,?)",[$entry,$r['id'],$amount,$method,$source,$actor,$moment,$reason]);
   $this->q("INSERT INTO refunds(id,receipt_entry_id,amount_irr,status,idempotency_key,refund_entry_id,reason) VALUES(?,?,?,'verified',?,?,?)",[self::uuid(),$receipt['id'],$amount,$source,$entry,$reason]);
   $this->q('UPDATE reservations SET version=version+1 WHERE id=?',[$r['id']]);
   $out=['reservation'=>$r['id'],'intent'=>$id,'version'=>$version+1,'recorded_irr'=>$amount,'remaining_irr'=>(string)((int)$receipt['amount_irr']-$returned-(int)$amount),'mode'=>'manager_attested_external'];
   $this->auditAdjustment($ev,$actor,'payment.external_refund_recorded','reservation',$r['id'],$key,$moment,$reason,['version'=>$version,'remaining_irr'=>(string)((int)$receipt['amount_irr']-$returned)],$out);
   return $this->finish('external-online-refund',$actor,$key,$out);
  });
 }
 public function eventReport(string $actor,string $epoch,string $event,?string $mediaRoot=null):array{
  return $this->atomic(function()use($actor,$epoch,$event,$mediaRoot){
   $ev=$this->lockScope($actor,$epoch,$event,'reports.read');$moment=$this->moment();
   $r=$this->row("SELECT COUNT(CASE WHEN status='confirmed' THEN 1 END) confirmed_bookings, COUNT(CASE WHEN status='held' AND expires_at>? THEN 1 END) held_bookings, COUNT(CASE WHEN status='cancelled' THEN 1 END) cancelled_bookings, COUNT(CASE WHEN status='expired' OR (status='held' AND expires_at<=?) THEN 1 END) expired_bookings, COALESCE(SUM(CASE WHEN status='confirmed' THEN quantity ELSE 0 END),0) confirmed_people, COALESCE(SUM(CASE WHEN status='held' AND expires_at>? THEN quantity ELSE 0 END),0) held_people, COALESCE(SUM(CASE WHEN status='confirmed' AND category='paid' THEN quantity ELSE 0 END),0) paid_people, COALESCE(SUM(CASE WHEN status='confirmed' AND category='free' THEN quantity ELSE 0 END),0) free_people, COALESCE(SUM(CASE WHEN status='confirmed' AND category='invited' THEN quantity ELSE 0 END),0) invited_people, COALESCE(SUM(CASE WHEN status='confirmed' THEN admitted_count ELSE 0 END),0) admitted_people FROM reservations WHERE event_id=?",[$moment,$moment,$moment,$event]);
   $counts=array_map('intval',$r);$remaining=$counts['confirmed_people']-$counts['admitted_people'];$finance=null;
   $searched=(int)$this->q("SELECT COALESCE(SUM(a.delta),0) FROM admissions a JOIN reservations r ON r.id=a.reservation_id AND r.event_id=a.event_id WHERE a.event_id=? AND r.status='confirmed' AND EXISTS(SELECT 1 FROM audit_events l WHERE l.org_id=? AND l.actor_id=a.actor_id AND l.action='admission.confirmed' AND l.entity_type='reservation' AND l.entity_id=a.reservation_id AND l.request_id=a.idempotency_key AND JSON_UNQUOTE(JSON_EXTRACT(l.safe_after_json,'$.entry_source'))='guest_search')",[$event,$ev['org_id']])->fetchColumn();
   if($searched<0||$searched>$counts['admitted_people'])throw new RuntimeException('admission source mismatch');
   if($this->hasPermission($actor,$event,'reports.finance')){
    $sales=$this->row("SELECT COALESCE(SUM(CASE WHEN r.category='paid' THEN i.line_total_irr ELSE 0 END),0) sales_irr, COALESCE(SUM(CASE WHEN r.category='paid' THEN i.discount_irr ELSE 0 END),0) discount_irr, COALESCE(SUM(CASE WHEN r.category IN('free','invited') THEN i.discount_irr ELSE 0 END),0) complimentary_value_irr FROM reservation_items i JOIN reservations r ON r.id=i.reservation_id AND r.event_id=i.event_id WHERE r.event_id=? AND r.status='confirmed'",[$event]);
    $ledger=$this->row("SELECT COALESCE(SUM(CASE WHEN p.kind='receipt' THEN p.amount_irr ELSE 0 END),0) receipts_irr, COALESCE(SUM(CASE WHEN p.kind='refund' THEN p.amount_irr ELSE 0 END),0) refunds_irr, COALESCE(SUM(CASE WHEN p.kind='receipt' THEN p.amount_irr ELSE -p.amount_irr END),0) net_irr FROM payment_entries p JOIN reservations r ON r.id=p.reservation_id WHERE r.event_id=?",[$event]);
    $finance=array_map('strval',$sales+$ledger);
   }
   $result=['event'=>$event,'title'=>$ev['title'],'status'=>$ev['status'],'as_of'=>self::iso($moment),'capacity'=>(int)$ev['capacity'],'available'=>max(0,(int)$ev['capacity']-$counts['confirmed_people']-$counts['held_people'])]+$counts+['remaining_people'=>$remaining,'absent_people'=>$ev['status']==='completed'||(in_array($ev['status'],['scheduled','active'],true)&&$ev['ends_at']<=$moment)?$remaining:null,'finance'=>$finance,'admission_sources'=>['guest_search'=>$searched,'ticket_code'=>$counts['admitted_people']-$searched]];
   $map=$this->seatingView($ev,$moment);
   if($map){
    $groups=['section'=>[],'row'=>[],'tariff'=>[]];$placeGroups=[];$availableByType=[];$quotaByType=[];$sectionNames=[];$rowNames=[];$types=[];
    foreach($map['layout']['sections'] as $s){$sectionNames[$s['id']]=$s['level'].' / '.$s['name'];foreach($s['rows'] as $rr)$rowNames[$rr['id']]=$sectionNames[$s['id']].' / '.$rr['label'];}
    foreach($this->tariffRows($event) as $t)$types[$t['id']]=$t['name'];
    foreach($map['places'] as $k=>$p){$ids=['section'=>$p['section'],'row'=>$p['row']??$p['section'],'tariff'=>$p['type']];$placeGroups[$k]=$ids;$free=max(0,$p['capacity']-$p['occupied']);$availableByType[$p['type']]=($availableByType[$p['type']]??0)+$free;$quotaByType[$p['type']]=$p['quota_remaining'];
     foreach($ids as $dim=>$id){$label=match($dim){'section'=>$sectionNames[$id],'row'=>$rowNames[$id]??$sectionNames[$id],'tariff'=>$types[$id]};$groups[$dim][$id]??=['label'=>$label,'capacity'=>0,'occupied'=>0,'confirmed'=>0,'physical_free'=>0,'blocked'=>0]+($finance!==null?['sales_irr'=>'0']:[]);$g=&$groups[$dim][$id];$g['capacity']+=$p['capacity'];$g['occupied']+=$p['occupied'];$g['confirmed']+=$p['sold'];$g['physical_free']+=$free;$g['blocked']+=$p['state']==='available'?0:1;unset($g);}
    }
    $result['available']=0;foreach($availableByType as $tid=>$n)$result['available']+=min($n,$quotaByType[$tid]??$n);
    // Exact booked net, not ledger/refund allocation. Split each historical item by
    // quantity in stable place order; remainder goes to earliest units. No buyer data leaves this function.
    if($finance!==null){$items=$this->q("SELECT x.reservation_id,x.ticket_type_id,x.place_key,x.quantity,i.quantity AS item_qty,i.line_total_irr FROM seat_allocations x JOIN reservations r ON r.id=x.reservation_id JOIN reservation_items i ON i.reservation_id=x.reservation_id AND i.ticket_type_id=x.ticket_type_id WHERE x.event_id=? AND r.status='confirmed' AND r.category='paid' ORDER BY x.reservation_id,x.ticket_type_id,x.place_key",[$event]);$last=null;$remain=0;$unit=0;$extra=0;
     while($x=$items->fetch(PDO::FETCH_ASSOC)){$key=$x['reservation_id'].':'.$x['ticket_type_id'];if($key!==$last){if($remain!==0)throw new RuntimeException('allocation report quantity mismatch');$last=$key;$remain=(int)$x['item_qty'];$total=(int)$x['line_total_irr'];if($remain<1)throw new RuntimeException('allocation report quantity mismatch');$unit=intdiv($total,$remain);$extra=$total%$remain;}$n=(int)$x['quantity'];if($n<1||$n>$remain||!isset($placeGroups[$x['place_key']]))throw new RuntimeException('allocation report mismatch');$d=min($extra,$n);$extra-=$d;$remain-=$n;$line=$unit*$n+$d;foreach($placeGroups[$x['place_key']] as $dim=>$id)$groups[$dim][$id]['sales_irr']=(string)((int)$groups[$dim][$id]['sales_irr']+$line);}
     if($remain!==0)throw new RuntimeException('allocation report quantity mismatch');
    }
    foreach($groups as &$rows)$rows=array_values($rows);unset($rows);$result['seating']=['map'=>$map,'groups'=>$groups];
   }
   // Finance-only aggregate: do not query online evidence for report-only staff.
   if($this->paymentCandidate&&$finance!==null){
    $online=$this->row("SELECT COUNT(*) total, COUNT(CASE WHEN p.state='prepared' THEN 1 END) prepared, COUNT(CASE WHEN p.state='dispatching' THEN 1 END) dispatching, COUNT(CASE WHEN p.state='pending' THEN 1 END) pending, COUNT(CASE WHEN p.state='unknown' THEN 1 END) unknown, COUNT(CASE WHEN p.state='credited' THEN 1 END) credited, COUNT(CASE WHEN p.state='review' THEN 1 END) review, COUNT(CASE WHEN p.state='failed' THEN 1 END) failed, COUNT(CASE WHEN p.review_required=1 THEN 1 END) review_required FROM payment_intents p JOIN reservations r ON r.id=p.reservation_id WHERE r.event_id=?",[$event]);
    $online=array_map('intval',$online);
    // Ledger is authoritative; ambiguous intent amounts are never counted as receipts.
    $actual=$this->row("SELECT COALESCE(SUM(CASE WHEN p.kind='receipt' THEN p.amount_irr ELSE 0 END),0) receipts_irr, COALESCE(SUM(CASE WHEN p.kind='refund' THEN p.amount_irr ELSE 0 END),0) refunds_irr FROM payment_entries p JOIN reservations r ON r.id=p.reservation_id WHERE r.event_id=? AND (p.method='online' OR (p.kind='refund' AND EXISTS(SELECT 1 FROM refunds f JOIN payment_entries original ON original.id=f.receipt_entry_id WHERE f.refund_entry_id=p.id AND original.reservation_id=p.reservation_id AND original.kind='receipt' AND original.method='online')))",[$event]);
    $result['online_payments']=$online+array_map('strval',$actual);
   }
   if($mediaRoot!==null)$result['visual']=(new VisualSnapshot(self::mediaRoot($mediaRoot)))->decode($this->visualDescriptor($this->activeBrand($ev['org_id'])));return $result;
  });
 }

 /** All account writers serialize on the separate IAM mutex row, then lock actor and target.
  * Ordinary event writers only lock actor -> event and never acquire the IAM mutex.
  * Role definitions are fixed, not editable through this interface. */
 private function iamActor(string $actor,string $epoch):array{
  self::id($actor);
  $u=$this->row('SELECT * FROM users WHERE id=? FOR UPDATE',[$actor]);
  if(!$u||(int)$u['enabled']!==1||(string)$u['auth_epoch']!==$epoch)throw new RuntimeException('unauthorized');
  if(!$this->row("SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=? AND rp.permission='iam.manage' LIMIT 1",[$actor]))throw new RuntimeException('forbidden');
  return $u;
 }
 private function rolePermissions(string $role):array{
  return $this->q('SELECT permission FROM role_permissions WHERE role_id=? ORDER BY permission',[$role])->fetchAll(PDO::FETCH_COLUMN);
 }
 private function delegable(string $actor,string $role):bool{
  $r=$this->row('SELECT name FROM roles WHERE id=?',[$role]);if(!$r)return false;
  $expected=match($r['name']){
   'stage-admission'=>['admission.confirm:event'],
   'stage-report-reader'=>['reports.read'],
   'stage-registration'=>['payments.manual','reservations.confirm','reservations.write','tickets.distribute'],
   default=>null};
  if($expected===null||$this->rolePermissions($role)!==$expected)return false;
  $permissions=$this->q('SELECT DISTINCT p.permission FROM user_roles ur JOIN role_permissions p ON p.role_id=ur.role_id WHERE ur.user_id=?',[$actor])->fetchAll(PDO::FETCH_COLUMN);
  return !array_diff($expected,$permissions);
 }
 private function accountScopes(string $user):array{
  return $this->q('SELECT event_id FROM event_access WHERE user_id=? ORDER BY event_id',[$user])->fetchAll(PDO::FETCH_COLUMN);
 }
 private function accountRoles(string $user):array{
  return $this->q('SELECT r.id,r.name FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? ORDER BY r.name,r.id',[$user])->fetchAll(PDO::FETCH_ASSOC);
 }
 private function manageable(array $actor,array $target):bool{
  if($actor['id']===$target['id']||$actor['org_id']!==$target['org_id'])return false;
  $roles=$this->accountRoles($target['id']);
  return count($roles)===1&&$this->delegable($actor['id'],$roles[0]['id'])&&!array_diff($this->accountScopes($target['id']),$this->accountScopes($actor['id']));
 }
 private function lockIamOrg(string $actor):void{
  self::id($actor);
  $u=$this->row('SELECT org_id FROM users WHERE id=?',[$actor]);
  if(!$u)throw new RuntimeException('unauthorized');
  if(!$this->row('SELECT org_id FROM iam_mutex WHERE org_id=? FOR UPDATE',[$u['org_id']]))throw new RuntimeException('unauthorized');
 }
 public function staffDirectory(string $actor,string $epoch):array{
  return $this->atomic(function()use($actor,$epoch){
   $this->lockIamOrg($actor);$a=$this->iamActor($actor,$epoch);
   $users=$this->q('SELECT id,org_id,username,enabled,auth_epoch FROM users WHERE org_id=? AND id<>? ORDER BY username,id LIMIT 501',[$a['org_id'],self::PUBLIC_AUDIT_ACTOR])->fetchAll(PDO::FETCH_ASSOC);
   $events=$this->q('SELECT e.id,e.title FROM event_access ea JOIN events e ON e.id=ea.event_id WHERE ea.user_id=? AND e.org_id=? ORDER BY e.starts_at,e.id LIMIT 201',[$actor,$a['org_id']])->fetchAll(PDO::FETCH_ASSOC);
   if(count($users)>500||count($events)>200)throw new RuntimeException('directory limit');
   $out=[];foreach($users as $u){
    $roles=$this->accountRoles($u['id']);$scopes=$this->accountScopes($u['id']);$m=$this->manageable($a,$u);
    $out[]=['id'=>$u['id'],'username'=>$u['username'],'enabled'=>(int)$u['enabled']===1,'roles'=>array_column($roles,'name'),'scope_count'=>count($scopes),'manageable'=>$m&&(int)$u['enabled']===1,'lifecycle_manageable'=>$m,'epoch'=>(string)$u['auth_epoch'],'event_ids'=>$m?$scopes:[]];
   }
   $roles=[];foreach($this->q("SELECT id,name FROM roles WHERE name IN('stage-admission','stage-report-reader','stage-registration') ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $r)if($this->delegable($actor,$r['id']))$roles[]=$r+['permissions'=>$this->rolePermissions($r['id'])];
   return ['users'=>$out,'roles'=>$roles,'events'=>$events];
  });
 }
 /** Reauth attempt commits before verification; failed password never restores the slot.
  * Return the verified hash only to a private second transaction, which rechecks it. */
 private function managerReauth(string $actor,string $epoch,string $username,string $password,?string $target):string{
  if($username===''||strlen($username)>128||$password===''||strlen($password)>1024)throw new RuntimeException('invalid reauthentication');
  $hash=$this->atomic(function()use($actor,$epoch,$username,$target){
   $this->lockIamOrg($actor);$a=$this->iamActor($actor,$epoch);
   if(!hash_equals($a['username'],$username))throw new RuntimeException('invalid reauthentication');
   if($target!==null){$t=$this->row('SELECT * FROM users WHERE id=? FOR UPDATE',[$target]);if(!$t||!$this->manageable($a,$t))throw new RuntimeException('forbidden');}
   $now=$this->moment();$cut=(new DateTimeImmutable($now,new DateTimeZone('UTC')))->modify('-5 minutes')->format('Y-m-d H:i:s.u');
   $w=$this->row('SELECT * FROM iam_reauth_window WHERE actor=? FOR UPDATE',[$actor]);
   if(!$w)$this->q('INSERT INTO iam_reauth_window(actor,opened_at,attempts) VALUES(?,?,1)',[$actor,$now]);
   elseif($w['opened_at']<=$cut)$this->q('UPDATE iam_reauth_window SET opened_at=?,attempts=1 WHERE actor=?',[$now,$actor]);
   elseif((int)$w['attempts']>=5)throw new RuntimeException('reauthentication rate limited');
   else $this->q('UPDATE iam_reauth_window SET attempts=attempts+1 WHERE actor=?',[$actor]);
   return $a['password_hash'];
  });
  if(password_get_info($hash)['algoName']!=='argon2id'||!password_verify($password,$hash))throw new RuntimeException('invalid reauthentication');
  return $hash;
 }
 private function verifiedManager(string $actor,string $epoch,string $hash):array{
  $this->lockIamOrg($actor);$a=$this->iamActor($actor,$epoch);
  if(!hash_equals($a['password_hash'],$hash))throw new RuntimeException('invalid reauthentication');return $a;
 }
 private static function staffPassword(string $password):string{
  if(strlen($password)<16||strlen($password)>256||!preg_match('//u',$password)||str_contains($password,"\0"))throw new RuntimeException('invalid password');
  return password_hash($password,PASSWORD_ARGON2ID);
 }
 private function staffAssignment(array $a,string $role,array $events):array{
  self::id($role);
  if(!array_is_list($events)||count($events)<1||count($events)>100)throw new RuntimeException('invalid events');
  foreach($events as $e)self::id($e);
  if(count(array_unique($events))!==count($events))throw new RuntimeException('duplicate event');
  if(!$this->delegable($a['id'],$role)||array_diff($events,$this->accountScopes($a['id'])))throw new RuntimeException('forbidden');
  sort($events,SORT_STRING);return $events;
 }
 /** Receipt-only IAM key. The IAM mutex serializes all writers. A consumed key
  * is never accepted for another mutation, and neither password nor any digest
  * of a password is retained. Historical clients may omit the key. */
 private function startIamReceipt(string $actor,?string $key):void{
  if($key===null)return;$this->managementKey($key);
  if($this->row("SELECT 1 FROM idempotency_records WHERE scope='iam-lifecycle' AND actor_key=? AND idem_key=? FOR UPDATE",[$actor,$key]))throw new RuntimeException('idempotency mismatch');
  $this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at) VALUES('iam-lifecycle',?,?,?,'in_progress',?)",[$actor,$key,hash('sha256','iam-receipt-only:'.$actor.':'.$key),$this->moment()]);
 }
 private function finishIamReceipt(string $actor,?string $key,string $op,array $response):array{
  if($key!==null)$this->finish('iam-lifecycle',$actor,$key,['operation'=>$op,'id'=>$response['id'],'enabled'=>$response['enabled'],'epoch'=>$response['epoch']??'1','changed'=>$response['changed']??true]);return $response;
 }
 public function iamReceipt(string $actor,string $epoch,array $b):array{
  self::fields($b,['key']);$key=$this->managementKey($b['key']);if($key===null)throw new RuntimeException('invalid fields');
  return $this->atomic(function()use($actor,$epoch,$key){
   $this->lockIamOrg($actor);$a=$this->iamActor($actor,$epoch);$row=$this->row("SELECT response_safe_json FROM idempotency_records WHERE scope='iam-lifecycle' AND actor_key=? AND idem_key=? AND status='completed'",[$actor,$key]);
   if(!$row)return ['recorded'=>false];$r=json_decode($row['response_safe_json'],true,16,JSON_THROW_ON_ERROR);$target=$this->row('SELECT * FROM users WHERE id=? FOR UPDATE',[self::id($r['id']??null)]);
   if(!$target||!$this->manageable($a,$target))throw new RuntimeException('forbidden');
   if(!in_array($r['operation']??null,['create','disable','password','role','reenable'],true)||!is_bool($r['enabled']??null)||!is_bool($r['changed']??null)||!is_string($r['epoch']??null)||!preg_match('/^[1-9][0-9]{0,18}$/D',$r['epoch']))throw new RuntimeException('invalid receipt');
   return ['recorded'=>true]+$r;
  });
 }
 public function createStaff(string $actor,string $epoch,string $managerName,string $managerPassword,string $username,string $password,string $role,array $events,?string $key=null):array{
  if(!preg_match('/^[a-z][a-z0-9._-]{2,63}$/D',$username))throw new RuntimeException('invalid staff fields');
  $this->managementKey($key);$verified=$this->managerReauth($actor,$epoch,$managerName,$managerPassword,null);$hash=self::staffPassword($password);
  return $this->atomic(function()use($actor,$epoch,$verified,$username,$hash,$role,$events,$key){
   $a=$this->verifiedManager($actor,$epoch,$verified);$events=$this->staffAssignment($a,$role,$events);$this->startIamReceipt($actor,$key);
   if((int)$this->q('SELECT COUNT(*) FROM users WHERE org_id=?',[$a['org_id']])->fetchColumn()>=500)throw new RuntimeException('directory limit');
   if($this->row('SELECT id FROM users WHERE username=?',[$username]))throw new RuntimeException('username already exists');
   $id=self::uuid();$moment=$this->moment();
   $this->q('INSERT INTO users(id,org_id,username,password_hash,enabled,auth_epoch,created_at) VALUES(?,?,?,?,1,1,?)',[$id,$a['org_id'],$username,$hash,$moment]);
   $this->q('INSERT INTO user_roles VALUES(?,?)',[$id,$role]);foreach($events as $e)$this->q('INSERT INTO event_access VALUES(?,?)',[$id,$e]);
   $this->audit(['org_id'=>$a['org_id']],$actor,'iam.staff_created','user',$id,self::uuid(),$moment,['role'=>$role,'events'=>$events,'enabled'=>true,'epoch'=>'1']);
   return $this->finishIamReceipt($actor,$key,'create',['id'=>$id,'enabled'=>true]);
  });
 }
 public function changeStaff(string $actor,string $epoch,string $managerName,string $managerPassword,string $target,string $expected,string $op,?string $password=null,?string $role=null,?array $events=null,?string $key=null):array{
  $this->managementKey($key);self::id($target);
  if($target===self::PUBLIC_AUDIT_ACTOR)throw new RuntimeException('forbidden');
  if($actor===$target)throw new RuntimeException('self change forbidden');
  if(!preg_match('/^[1-9][0-9]{0,18}$/D',$expected)||(strlen($expected)===19&&strcmp($expected,'9223372036854775807')>=0)||!in_array($op,['password','role','disable','reenable'],true))throw new RuntimeException('invalid change');
  if($op==='role' ? ($password!==null||$role===null||$events===null) : ($role!==null||$events!==null||($op==='disable'?$password!==null:$password===null)))throw new RuntimeException('invalid change');
  $verified=$this->managerReauth($actor,$epoch,$managerName,$managerPassword,$target);
  $hash=$password===null?null:self::staffPassword($password);
  return $this->atomic(function()use($actor,$epoch,$verified,$target,$expected,$op,$hash,$password,$role,$events,$key){
   $a=$this->verifiedManager($actor,$epoch,$verified);$t=$this->row('SELECT * FROM users WHERE id=? FOR UPDATE',[$target]);
   if(!$t||!$this->manageable($a,$t))throw new RuntimeException('forbidden');
   $this->startIamReceipt($actor,$key);if((string)$t['auth_epoch']!==$expected)throw new RuntimeException('stale account');
   $enabled=(int)$t['enabled']===1;
   if(($op==='reenable'&&$enabled)||($op!=='reenable'&&!$enabled))throw new RuntimeException('invalid change');
   $oldRole=$this->accountRoles($target)[0]['id'];$oldEvents=$this->accountScopes($target);
   $newRole=$oldRole;$newEvents=$oldEvents;$newEnabled=$op!=='disable';
   if($op==='role'){
    $newRole=$role;$newEvents=$this->staffAssignment($a,$role,$events);
    if($oldRole===$newRole&&$oldEvents===$newEvents)return $this->finishIamReceipt($actor,$key,$op,['id'=>$target,'enabled'=>true,'epoch'=>$expected,'changed'=>false]);
    $this->q('DELETE FROM user_roles WHERE user_id=?',[$target]);$this->q('INSERT INTO user_roles VALUES(?,?)',[$target,$newRole]);
    $this->q('DELETE FROM event_access WHERE user_id=?',[$target]);foreach($newEvents as $e)$this->q('INSERT INTO event_access VALUES(?,?)',[$target,$e]);
   }
   if($hash!==null&&$password!==null&&password_verify($password,$t['password_hash']))throw new RuntimeException('invalid change');
   $this->q('UPDATE users SET enabled=?,password_hash=?,auth_epoch=auth_epoch+1 WHERE id=?',[$newEnabled?1:0,$hash??$t['password_hash'],$target]);
   $next=(string)((int)$expected+1);$moment=$this->moment();
   $this->auditAdjustment(['org_id'=>$a['org_id']],$actor,'iam.staff_'.$op,'user',$target,self::uuid(),$moment,'staff lifecycle',['enabled'=>$enabled,'role'=>$oldRole,'events'=>$oldEvents,'epoch'=>$expected],['enabled'=>$newEnabled,'role'=>$newRole,'events'=>$newEvents,'epoch'=>$next]);
   return $this->finishIamReceipt($actor,$key,$op,['id'=>$target,'enabled'=>$newEnabled,'epoch'=>$next,'changed'=>true]);
  });
 }
 /** Session creation uses the same hash+epoch lookup, then checks current epoch.
  * HTTP must separately enforce rate limits, secure cookie rotation, Origin and CSRF. */
 public function loginStaff(string $username,string $password,string $dummyHash,int $now):array{
  if($username===''||strlen($username)>128||$password===''||strlen($password)>1024||password_get_info($dummyHash)['algoName']!=='argon2id')throw new RuntimeException('invalid credentials');
  $u=$this->lookup($username);$hash=$u['hash']??$dummyHash;$ok=password_verify($password,$hash);
  if(!$u||!$ok||password_get_info($hash)['algoName']!=='argon2id'||!$this->valid($u['actor'],$u['epoch']))throw new RuntimeException('invalid credentials');
  return ['actor'=>$u['actor'],'epoch'=>$u['epoch'],'csrf'=>bin2hex(random_bytes(32)),'expires'=>$now+3600];
 }

 public function canMaintain(string $actor,string $epoch):bool{
  return $this->atomic(function()use($actor,$epoch){
   try{$u=$this->iamActor($actor,$epoch);}catch(RuntimeException $e){if($e->getMessage()==='forbidden')return false;throw $e;}
   return $this->row("SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND r.name='installation-manager'",[$u['id']])!==null;
  });
 }
 public function authorizeBackup(string $actor,string $epoch,string $username,string $password):void{
  if(!$this->canMaintain($actor,$epoch))throw new RuntimeException('forbidden');
  $hash=$this->managerReauth($actor,$epoch,$username,$password,null);
  $this->atomic(function()use($actor,$epoch,$hash){
   $u=$this->verifiedManager($actor,$epoch,$hash);
   if(!$this->row("SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND r.name='installation-manager'",[$u['id']]))throw new RuntimeException('forbidden');
  });
 }
}
