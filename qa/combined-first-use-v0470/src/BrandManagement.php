<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO;use RuntimeException;
/** Text identity candidate. No media, public route or permission assignment. */
interface BrandGateway {
 public function read(string $actor):array;
 public function save(string $actor,int $revision,string $display,string $product):array;
}
final class PgBrandGateway implements BrandGateway {
 public function __construct(private PDO $pdo){}
 private function call(string $sql,array $args):array{$s=$this->pdo->prepare($sql);$s->execute($args);$v=json_decode((string)$s->fetchColumn(),true,8,JSON_THROW_ON_ERROR);if(!is_array($v))throw new RuntimeException('invalid brand response');return $v;}
 public function read(string $actor):array{return $this->call('SELECT events_core.runtime_brand_read(?)',[$actor]);}
 public function save(string $actor,int $revision,string $display,string $product):array{return $this->call('SELECT events_core.runtime_brand_save(?,?,?,?)',[$actor,$revision,$display,$product]);}
}
final class BrandManagement {
 public function __construct(private BrandGateway $db){}
 private static function name(mixed $v):string{
  if(!is_string($v)||!preg_match('//u',$v)||preg_match('/[\x00-\x1f\x7f]/',$v))throw new RuntimeException('invalid name');
  $v=trim($v);$n=preg_match_all('/./us',$v);if($n<1||$n>120)throw new RuntimeException('invalid name');return $v;
 }
 public function request(string $actor,string $op,array $body):array{
  if(!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$actor))throw new RuntimeException('invalid actor');
  if($op==='read'&&$body===[])return $this->db->read($actor);
  if($op!=='save'||count($body)!==3||array_diff(['revision','display_name','product_name'],array_keys($body))||!is_int($body['revision'])||$body['revision']<1||$body['revision']>=2147483647)throw new RuntimeException('invalid brand operation');
  return $this->db->save($actor,$body['revision'],self::name($body['display_name']),self::name($body['product_name']));
 }
}
