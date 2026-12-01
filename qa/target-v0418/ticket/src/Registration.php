<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO;
interface RegistrationReadGateway {
 public function registrationEvents(string $actor):array;
 public function catalog(string $actor,string $event):array;
 public function page(string $actor,string $event,?string $after,int $limit):array;
}
final class PgRegistrationReadGateway implements RegistrationReadGateway {
 public function __construct(private PDO $pdo) {}
 private function call(string $sql,array $args):array {$s=$this->pdo->prepare($sql);$s->execute($args);return json_decode((string)$s->fetchColumn(),true,512,JSON_THROW_ON_ERROR);}
 public function registrationEvents(string $actor):array {return $this->call('SELECT events_core.runtime_registration_events(?)',[$actor]);}
 public function catalog(string $actor,string $event):array {return $this->call('SELECT events_core.runtime_registration_catalog(?,?)',[$actor,$event]);}
 public function page(string $actor,string $event,?string $after,int $limit):array {return $this->call('SELECT events_core.runtime_registration_page(?,?,?,?)',[$actor,$event,$after,$limit]);}
}
