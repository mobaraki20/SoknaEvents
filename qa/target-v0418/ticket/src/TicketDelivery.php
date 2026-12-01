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
final class TicketDelivery {
 public function __construct(private TicketMaterialGateway $db,private TicketCrypto $crypto,private string $keyVersion) {}
 private static function uuid(mixed $v):bool {return is_string($v)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v)===1;}
 public function retrieve(string $actor,array $body):array {
  if(!self::uuid($actor)||count($body)!==2||!self::uuid($body['event']??null)||!self::uuid($body['reservation']??null))throw new RuntimeException('invalid request');
  $event=$body['event'];$res=$body['reservation'];$m=$this->db->material($actor,$event,$res);
  if(($m['event']??null)!==$event||($m['reservation']??null)!==$res||($m['key_version']??null)!==$this->keyVersion||!is_string($m['ciphertext']??null)||!is_string($m['token_hash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$m['token_hash']))throw new RuntimeException('ticket unavailable');
  $token=$this->crypto->decrypt($m['ciphertext'],$event,$res);
  if(!hash_equals($m['token_hash'],hash('sha256',$token)))throw new RuntimeException('ticket unavailable');
  $display=[];foreach(['brand','event_title','venue','starts_at','first','last'] as $field){$v=$m[$field]??null;if(!is_string($v)||strlen($v)>1024||!preg_match('//u',$v)||preg_match('/[\x00-\x1f\x7f]/',$v))throw new RuntimeException('ticket unavailable');$display[$field]=$v;}
  if(!is_int($m['quantity']??null)||$m['quantity']<1||$m['quantity']>100000)throw new RuntimeException('ticket unavailable');
  return ['event'=>$event,'reservation'=>$res,'token'=>$token,'display'=>$display+['quantity'=>$m['quantity']]];
 }
}
