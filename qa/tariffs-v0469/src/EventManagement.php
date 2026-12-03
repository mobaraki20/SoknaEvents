<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO; use RuntimeException;
interface EventManagementGateway {
 public function list(string $actor):array;
 public function save(string $actor,array $body):array;
 public function action(string $actor,array $body):array;
 public function published():array;
}
final class PgEventManagementGateway implements EventManagementGateway {
 public function __construct(private PDO $pdo) {}
 private function call(string $sql,array $args):array {$s=$this->pdo->prepare($sql);$s->execute($args);return json_decode((string)$s->fetchColumn(),true,32,JSON_THROW_ON_ERROR);}
 public function list(string $actor):array {return $this->call('SELECT events_core.runtime_manage_events(?)',[$actor]);}
 public function save(string $actor,array $b):array {return $this->call('SELECT events_core.runtime_save_event(?,?,?,?,?,?::timestamp,?::timestamp,?,?::bigint,?,?)',[$actor,$b['id'],$b['version'],$b['title'],$b['venue'],$b['starts_at'],$b['ends_at'],$b['capacity'],$b['price_irr'],$b['slug'],$b['summary']]);}
 public function action(string $actor,array $b):array {if($b['action']==='code_create'||$b['action']==='code_disable')return $this->call('SELECT events_core.runtime_set_discount_code(?,?,?,?,?::text,?::bigint,?::integer,?::timestamp,?::boolean)',[$actor,$b['id'],$b['version'],$b['code'],$b['kind']??null,$b['value']??null,$b['max_uses']??null,$b['expires_at']??null,$b['action']==='code_disable'?'true':'false']);if($b['action']==='offers')return $this->call('SELECT events_core.runtime_set_offers(?,?,?,?,?,?,?)',[$actor,$b['id'],$b['version'],$b['group_min'],$b['group_percent'],$b['gift_paid'],$b['gift_free']]);if($b['action']==='cancel')return $this->call('SELECT events_core.runtime_cancel_event(?,?,?,?,?)',[$actor,$b['id'],$b['version'],$b['reason'],$b['key']]);return $this->call('SELECT events_core.runtime_event_action(?,?,?,?)',[$actor,$b['id'],$b['version'],$b['action']]);}
 public function published():array {return $this->call('SELECT events_core.runtime_public_events()',[]);}
}
final class EventManagement {
 public function __construct(private EventManagementGateway $db,private ?TariffGateway $tariffs=null) {}
 private static function fields(array $b,array $keys):bool {return count($b)===count($keys)&&!array_diff($keys,array_keys($b));}
 private static function uuid(mixed $v):bool {return is_string($v)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v)===1;}
 private static function date(mixed $v):bool {
  if(!is_string($v)||!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$/D',$v))return false;
  $d=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$v,new \DateTimeZone('Asia/Tehran'));return $d!==false&&$d->format('Y-m-d\TH:i')===$v&&substr($v,0,4)>='2000'&&substr($v,0,4)<='2100';
 }
 private static function text(mixed $v,int $max,bool $empty=false):bool {return is_string($v)&&strlen($v)<=$max*4&&preg_match('//u',$v)===1&&!preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$v)&&($empty||trim($v)!=='');}
 public function request(string $actor,string $op,array $b):array {
  if(!self::uuid($actor))throw new RuntimeException('invalid event request');
  if($op==='list'&&$b===[]){$rows=$this->db->list($actor);if(count($rows)>200)throw new RuntimeException('event list limit');return ['events'=>$rows]+($this->tariffs?['tariff_management'=>true]:[]);}
  if(!self::uuid($b['id']??null)||!is_int($b['version']??null)||$b['version']<0||$b['version']>=2147483647)throw new RuntimeException('invalid event request');
  if($this->tariffs&&$op==='action'&&$b['version']>0){
   if(self::fields($b,['id','version','action'])&&$b['action']==='tariff_list')return $this->tariffs->request($actor,'tariff_list',$b);
   if(self::fields($b,['id','version','action','type_id','name','price_irr','enabled'])&&$b['action']==='tariff_save'&&($b['type_id']===null||self::uuid($b['type_id']))&&self::text($b['name'],80)&&preg_match_all('/./us',$b['name'])<=80&&!preg_match('/[\x00-\x1f\x7f]/',$b['name'])&&is_string($b['price_irr'])&&preg_match('/^(0|[1-9][0-9]{0,11}|1000000000000)$/D',$b['price_irr'])&&is_bool($b['enabled'])&&($b['type_id']!==null||$b['enabled']))return $this->tariffs->request($actor,'tariff_save',$b);
  }
  $metadata=$this->tariffs&&$op==='action'&&($b['action']??null)==='metadata'&&$b['version']>0&&self::fields($b,['id','version','action','title','venue','starts_at','ends_at','capacity','slug','summary']);
  if($metadata){unset($b['action']);$b['price_irr']='0';$op='save';}
  if($op==='action'&&$b['version']>0&&is_string($b['code']??null)&&preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/D',$b['code'])){
   if(self::fields($b,['id','version','action','code'])&&$b['action']==='code_disable')return $this->db->action($actor,$b);
   if(self::fields($b,['id','version','action','code','kind','value','max_uses','expires_at'])&&$b['action']==='code_create'&&in_array($b['kind'],['percent','fixed'],true)&&is_string($b['value'])&&preg_match('/^([1-9][0-9]{0,16}|100000000000000000)$/D',$b['value'])&&($b['kind']!=='percent'||strlen($b['value'])<=2)&&is_int($b['max_uses'])&&$b['max_uses']>=1&&$b['max_uses']<=100000&&self::date($b['expires_at']))return $this->db->action($actor,$b);
  }
  if($op==='action'&&self::fields($b,['id','version','action','group_min','group_percent','gift_paid','gift_free'])&&$b['action']==='offers'&&$b['version']>0){
   foreach(['group_min','group_percent','gift_paid','gift_free'] as $k)if(!is_int($b[$k])||$b[$k]<0||$b[$k]>100000)throw new RuntimeException('invalid offer');
   if(!(($b['group_min']===0&&$b['group_percent']===0)||($b['group_min']>=2&&$b['group_percent']>=1&&$b['group_percent']<=99))||!(($b['gift_paid']===0&&$b['gift_free']===0)||($b['gift_paid']>=1&&$b['gift_free']>=1&&$b['gift_paid']+$b['gift_free']<=100000)))throw new RuntimeException('invalid offer');
   return $this->db->action($actor,$b);
  }
  if($op==='action'&&self::fields($b,['id','version','action','reason','key'])&&$b['version']>0&&$b['action']==='cancel'&&self::text($b['reason'],250)&&preg_match_all('/./us',$b['reason'])<=250&&!preg_match('/[\x00-\x1f\x7f]/',$b['reason'])&&is_string($b['key'])&&preg_match('/^[a-f0-9]{32}$/D',$b['key']))return $this->db->action($actor,$b);
  if($op==='action'&&self::fields($b,['id','version','action'])&&$b['version']>0&&in_array($b['action'],['schedule','open','close','publish','unpublish'],true))return $this->db->action($actor,$b);
  if($op==='save'&&self::fields($b,['id','version','title','venue','starts_at','ends_at','capacity','price_irr','slug','summary'])&&self::text($b['title'],160)&&self::text($b['venue'],160)&&self::text($b['summary'],1000,true)&&self::date($b['starts_at'])&&self::date($b['ends_at'])&&$b['starts_at']<$b['ends_at']&&is_int($b['capacity'])&&$b['capacity']>=1&&$b['capacity']<=100000&&is_string($b['price_irr'])&&preg_match('/^(0|[1-9][0-9]{0,11}|1000000000000)$/D',$b['price_irr'])&&is_string($b['slug'])&&preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D',$b['slug'])){if($metadata){unset($b['price_irr']);return $this->tariffs->request($actor,'metadata',$b);}if($this->tariffs&&$b['version']>0)throw new RuntimeException('use metadata and tariff editor');return $this->db->save($actor,$b);}
  throw new RuntimeException('invalid event request');
 }
 public function published():array {$rows=$this->db->published();if(count($rows)>200)throw new RuntimeException('public event list limit');return ['events'=>$rows];}
}
