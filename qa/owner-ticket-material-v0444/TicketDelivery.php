<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO; use RuntimeException;
interface TicketMaterialGateway { public function material(string $actor,string $event,string $reservation):array; }
final class PgTicketMaterialGateway implements TicketMaterialGateway {
 public function __construct(private PDO $pdo) {}
 public function material(string $actor,string $event,string $reservation):array {
  $s=$this->pdo->prepare('SELECT events_core.runtime_ticket_material(?,?,?)');$s->execute([$actor,$event,$reservation]);
  return json_decode((string)$s->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
 }
}
/** Bounded, immutable version resolver. Keys remain outside the database. */
final class TicketKeyring {
 private array $keys=[];
 private TicketCrypto $active;
 public function __construct(array $entries,string $activeVersion) {
  if(!array_is_list($entries)||count($entries)<1||count($entries)>16)throw new RuntimeException('invalid key configuration');
  $seen=[];
  foreach($entries as $entry){
   if(!is_array($entry)||count($entry)!==2||!is_string($entry['version']??null)||!is_string($entry['key']??null))throw new RuntimeException('invalid key configuration');
   $version=$entry['version'];$encoded=$entry['key'];$key=base64_decode($encoded,true);
   if($key===false||strlen($key)!==32||base64_encode($key)!==$encoded)throw new RuntimeException('invalid key configuration');
   $id='v:'.$version;$fingerprint=hash('sha256',$key);
   if(isset($this->keys[$id])||isset($seen[$fingerprint]))throw new RuntimeException('invalid key configuration');
   $this->keys[$id]=new TicketCrypto($key,$version);$seen[$fingerprint]=true;
  }
  $this->active=$this->keys['v:'.$activeVersion]??throw new RuntimeException('invalid key configuration');
 }
 public function activeCrypto():TicketCrypto {return $this->active;}
 public function forVersion(string $version):TicketCrypto {return $this->keys['v:'.$version]??throw new RuntimeException('ticket unavailable');}
}
final class TicketDelivery {
 public function __construct(private TicketMaterialGateway $db,private TicketCrypto|TicketKeyring $crypto,private ?string $keyVersion=null) {
  if(($crypto instanceof TicketCrypto&&$keyVersion===null)||($crypto instanceof TicketKeyring&&$keyVersion!==null))throw new RuntimeException('invalid key configuration');
 }
 private static function uuid(mixed $v):bool {return is_string($v)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v)===1;}
 public function retrieve(string $actor,array $body):array {
  if(!self::uuid($actor)||count($body)!==2||!self::uuid($body['event']??null)||!self::uuid($body['reservation']??null))throw new RuntimeException('invalid request');
  $event=$body['event'];$res=$body['reservation'];$m=$this->db->material($actor,$event,$res);
  return self::decodeMaterial($m,$event,$res,$this->crypto,$this->keyVersion);
 }
 // Trusted server only: called after an independently authorized material gateway.
 public static function decodeMaterial(array $m,string $event,string $res,TicketCrypto|TicketKeyring $crypto,?string $keyVersion=null):array {
  if(!self::uuid($event)||!self::uuid($res))throw new RuntimeException('invalid request');
  if(($m['event']??null)!==$event||($m['reservation']??null)!==$res||!is_string($m['key_version']??null)||!is_string($m['ciphertext']??null)||!is_string($m['token_hash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$m['token_hash']))throw new RuntimeException('ticket unavailable');
  if($crypto instanceof TicketKeyring){$crypto=$crypto->forVersion($m['key_version']);}
  else {if($m['key_version']!==$keyVersion)throw new RuntimeException('ticket unavailable');}
  $token=$crypto->decrypt($m['ciphertext'],$event,$res);
  if(!hash_equals($m['token_hash'],hash('sha256',$token)))throw new RuntimeException('ticket unavailable');
  $display=[];foreach(['brand','event_title','venue','starts_at','first','last'] as $field){$v=$m[$field]??null;if(!is_string($v)||strlen($v)>1024||!preg_match('//u',$v)||preg_match('/[\x00-\x1f\x7f]/',$v))throw new RuntimeException('ticket unavailable');$display[$field]=$v;}
  if(!is_int($m['quantity']??null)||$m['quantity']<1||$m['quantity']>100000)throw new RuntimeException('ticket unavailable');
  return ['event'=>$event,'reservation'=>$res,'token'=>$token,'display'=>$display+['quantity'=>$m['quantity']]];
 }
}
