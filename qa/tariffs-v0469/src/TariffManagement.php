<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO; use RuntimeException;
interface TariffGateway {
 public function request(string $actor,string $op,array $body):array;
}
final class PgTariffGateway implements TariffGateway {
 public function __construct(private PDO $pdo){}
 public function request(string $actor,string $op,array $b):array {
  [$sql,$args]=match($op){
   'tariff_list'=>['SELECT events_core.runtime_tariff_list(?,?)',[$actor,$b['id']]],
   'tariff_save'=>['SELECT events_core.runtime_tariff_save(?,?,?,?::uuid,?,?::bigint,?::boolean)',[$actor,$b['id'],$b['version'],$b['type_id'],$b['name'],$b['price_irr'],$b['enabled']?'true':'false']],
   'metadata'=>['SELECT events_core.runtime_save_event_metadata(?,?,?,?,?,?::timestamp,?::timestamp,?,?,?)',[$actor,$b['id'],$b['version'],$b['title'],$b['venue'],$b['starts_at'],$b['ends_at'],$b['capacity'],$b['slug'],$b['summary']]],
   default=>throw new RuntimeException('invalid tariff operation')};
  $s=$this->pdo->prepare($sql);$s->execute($args);return json_decode((string)$s->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
 }
}
