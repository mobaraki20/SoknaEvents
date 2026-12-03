<?php
declare(strict_types=1);
namespace SoknaEvents\CatalogLab;
use PDO; use RuntimeException;
// Isolated read-only adapter. No HTTP endpoint, payment, hold or price computation.
interface CatalogReader { public function detail(string $slug):?array; }
final class CatalogLab implements CatalogReader {
    public function __construct(private PDO $pdo) {}
    public static function validSlug(string $slug):bool {
        return preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D',$slug)===1;
    }
    public function detail(string $slug):?array {
        if(!self::validSlug($slug))return null;
        $stmt=$this->pdo->prepare('SELECT events_core.catalog_lab_detail(?)');
        $stmt->execute([$slug]);$raw=$stmt->fetchColumn();
        if($raw===null)return null;
        if(!is_string($raw))throw new RuntimeException('catalog unavailable');
        $data=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($data))throw new RuntimeException('catalog unavailable');
        return $data;
    }
}
