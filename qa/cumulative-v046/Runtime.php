<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO; use RuntimeException;
interface Gateway { public function loginLookup(string $name): ?array; public function enabled(string $actor): bool; public function command(string $name,array $args): mixed; }
final class PgGateway implements Gateway {
    private const SQL = [
      'hold'=>'SELECT events_core.runtime_hold_auto(?,?,?,?,?,?,?,?,?,?)',
      'code_hold'=>'SELECT events_core.runtime_hold_code(?,?,?,?,?,?,?,?,?,?)',
      'guest_hold'=>'SELECT events_core.runtime_hold_guest(?,?,?,?,?,?,?,?,?,?,?,?)',
      'discount_hold'=>'SELECT events_core.runtime_hold_discount(?,?,?,?,?,?,?,?,?,?,?::bigint,?)',
      'confirm'=>'SELECT events_core.confirm_manual_reservation(?,?,?,?,?,?,?,?,?,?)',
      'admit'=>'SELECT events_core.admit_group(?,?,?,?,?,?,?)',
      'expire'=>'SELECT events_core.expire_event_holds(?,?,?)'];
    public function __construct(private PDO $pdo) { $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES,false); }
    private function query(string $sql,array $args): mixed { $s=$this->pdo->prepare($sql);$s->execute($args);return $s->fetchColumn(); }
    public function loginLookup(string $name): ?array { $s=$this->pdo->prepare('SELECT actor,hash FROM events_core.runtime_login_lookup(?)');$s->execute([$name]);return $s->fetch(PDO::FETCH_ASSOC)?:null; }
    public function enabled(string $actor): bool { return in_array($this->query('SELECT events_core.runtime_actor_enabled(?)',[$actor]),[true,'t','1',1],true); }
    public function command(string $name,array $args): mixed { if(!isset(self::SQL[$name]))throw new RuntimeException('invalid command');$v=$this->query(self::SQL[$name],$args);return $name==='expire'?(int)$v:json_decode((string)$v,true,512,JSON_THROW_ON_ERROR); }
}
final class TicketCrypto {
    public function __construct(private string $key,private string $version) { if(strlen($key)!==32||!preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$version))throw new RuntimeException('invalid key configuration'); }
    private function aad(string $event,string $res): string {return json_encode(['sokna-ticket-v1',$event,$res,$this->version],JSON_THROW_ON_ERROR);}
    public function issue(string $event,string $res): array { $token=bin2hex(random_bytes(32));$n=random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);$c=sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($token,$this->aad($event,$res),$n,$this->key);return ['hash'=>hash('sha256',$token),'ciphertext'=>base64_encode($n.$c),'version'=>$this->version]; }
    public function decrypt(string $cipher,string $event,string $res): string { $raw=base64_decode($cipher,true);if($raw===false||strlen($raw)!==104)throw new RuntimeException('invalid ticket cipher');$n=substr($raw,0,24);$v=sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw,24),$this->aad($event,$res),$n,$this->key);if($v===false||!preg_match('/^[0-9a-f]{64}$/D',$v))throw new RuntimeException('invalid ticket cipher');return $v; }
}
final class Runtime {
    // Server-side session storage only. HTTP adapter must rotate session id, enforce cookie security, throttle login and reject cross-origin.
    public function __construct(private Gateway $db,private TicketCrypto $crypto,private string $dummyHash) {if(password_get_info($dummyHash)['algoName']!=='argon2id')throw new RuntimeException('invalid dummy hash');}
    public function login(string $name,string $password,int $now): array {if(strlen($name)>128||strlen($password)>1024||$name===''||$password==='')throw new RuntimeException('invalid credentials');$row=$this->db->loginLookup($name);$hash=$row['hash']??$this->dummyHash;$ok=password_verify($password,$hash);if(!$row||!$ok||password_get_info($hash)['algoName']!=='argon2id')throw new RuntimeException('invalid credentials');return ['actor'=>self::uuid($row['actor']),'csrf'=>bin2hex(random_bytes(32)),'expires'=>$now+3600];}
    private static function uuid(mixed $v): string {if(!is_string($v)||!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D',$v))throw new RuntimeException('invalid identifier');return $v;}
    private static function str(mixed $v,int $max): string {if(!is_string($v)||$v===''||strlen($v)>$max||!preg_match('//u',$v)||str_contains($v,"\0"))throw new RuntimeException('invalid field');return $v;}
    private static function quantity(mixed $v): int {if(!is_int($v)||$v<1||$v>100000)throw new RuntimeException('invalid quantity');return $v;}
    private static function amount(mixed $v): string {if(!is_string($v)||!preg_match('/^(0|[1-9][0-9]{0,17})$/D',$v)||strlen($v)>18||(strlen($v)===18&&strcmp($v,'100000000000000000')>0))throw new RuntimeException('invalid amount');return $v;}
    public function mutate(array $session,string $csrf,string $command,array $body,int $now): mixed {
      $actor=self::uuid($session['actor']??null);if(!is_int($session['expires']??null)||$session['expires']<=$now||!is_string($session['csrf']??null)||!hash_equals($session['csrf'],$csrf)||!$this->db->enabled($actor))throw new RuntimeException('unauthorized');
      $fields=match($command){'hold'=>['event','type','first','last','phone','source','quantity','key'],'code_hold'=>['event','type','first','last','phone','source','quantity','key','code'],'guest_hold'=>['event','type','first','last','phone','source','quantity','key','category','inviter','reason'],'discount_hold'=>['event','type','first','last','phone','source','quantity','key','kind','value','reason'],'confirm'=>['event','reservation','amount_irr','method','reference','key'],'admit'=>['event','reservation','ticket','quantity','key'],'expire'=>['event','limit'],default=>throw new RuntimeException('invalid command')};
      if(array_diff(array_keys($body),$fields)||array_diff($fields,array_keys($body)))throw new RuntimeException('invalid fields');
      $event=self::uuid($body['event']);$key=$command==='expire'?null:self::str($body['key'],128);
      if($command==='code_hold') {
        $source=$body['source'];$code=$body['code'];
        if(!is_string($code)||!preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/D',$code)||!preg_match('/^[0-9a-f]{32}$/D',$key)||!in_array($source,['whatsapp','instagram','phone','in_person','other'],true))throw new RuntimeException('invalid code');
        return $this->db->command('code_hold',[$actor,$event,self::uuid($body['type']),self::str($body['first'],256),self::str($body['last'],256),$body['phone']===null?null:self::str($body['phone'],64),$source,self::quantity($body['quantity']),$key,$code]);
      }
      if($command==='discount_hold') {
        $source=$body['source'];$kind=$body['kind'];$value=self::amount($body['value']);$reason=self::str($body['reason'],1000);
        if(!in_array($source,['whatsapp','instagram','phone','in_person','other'],true)||!in_array($kind,['percent','fixed'],true)||$value==='0'||($kind==='percent'&&(strlen($value)>2))||!preg_match('/^[0-9a-f]{32}$/D',$key)||trim($reason)===''||preg_match_all('/./us',$reason)>250||preg_match('/[\x00-\x1f\x7f]/',$reason))throw new RuntimeException('invalid discount fields');
        return $this->db->command('discount_hold',[$actor,$event,self::uuid($body['type']),self::str($body['first'],256),self::str($body['last'],256),$body['phone']===null?null:self::str($body['phone'],64),$source,self::quantity($body['quantity']),$key,$kind,$value,$reason]);
      }
      if($command==='guest_hold') {
        $source=$body['source'];$category=$body['category'];$inviter=$body['inviter'];$reason=self::str($body['reason'],1000);
        if(!in_array($source,['whatsapp','instagram','phone','in_person','other'],true)||!in_array($category,['free','invited'],true)||!preg_match('/^[0-9a-f]{32}$/D',$key)||trim($reason)===''||preg_match_all('/./us',$reason)>250||preg_match('/[\x00-\x1f\x7f]/',$reason))throw new RuntimeException('invalid complimentary fields');
        if($category==='invited'){$inviter=self::str($inviter,480);if(trim($inviter)===''||preg_match_all('/./us',$inviter)>120||preg_match('/[\x00-\x1f\x7f]/',$inviter))throw new RuntimeException('invalid inviter');}elseif($inviter!==null)throw new RuntimeException('invalid inviter');
        return $this->db->command('guest_hold',[$actor,$event,self::uuid($body['type']),self::str($body['first'],256),self::str($body['last'],256),$body['phone']===null?null:self::str($body['phone'],64),$source,self::quantity($body['quantity']),$key,$category,$inviter,$reason]);
      }
      if($command==='hold') { $source=$body['source'];if(!in_array($source,['whatsapp','instagram','phone','in_person','other'],true))throw new RuntimeException('invalid source');$args=[$event,self::uuid($body['type']),self::str($body['first'],256),self::str($body['last'],256),$body['phone']===null?null:self::str($body['phone'],64),$source,self::quantity($body['quantity'])];return $this->db->command('hold',[$actor,...$args,$key,hash('sha256',json_encode($args,JSON_THROW_ON_ERROR))]); }
      if($command==='confirm') {$res=self::uuid($body['reservation']);$amount=self::amount($body['amount_irr']);$method=$body['method'];if(!in_array($method,['cash','card_to_card','pos','none'],true))throw new RuntimeException('invalid method');$ref=$body['reference']===null?null:self::str($body['reference'],128);$t=$this->crypto->issue($event,$res);return $this->db->command('confirm',[$actor,$event,$res,$amount,$method,$ref,$t['hash'],$t['ciphertext'],$t['version'],$key]);}
      if($command==='admit') {$args=[$event,self::uuid($body['reservation']),self::uuid($body['ticket']),self::quantity($body['quantity'])];return $this->db->command('admit',[$actor,...$args,$key,hash('sha256',json_encode($args,JSON_THROW_ON_ERROR))]);}
      $limit=self::quantity($body['limit']);if($limit>1000)throw new RuntimeException('invalid limit');return $this->db->command('expire',[$actor,$event,$limit]);
    }
}
