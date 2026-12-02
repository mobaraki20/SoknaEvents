<?php
declare(strict_types=1);
// LAB ONLY: isolated loopback read endpoint; never a production router.
use SoknaEvents\CatalogLab\CatalogLab;
header('Cache-Control: no-store');header('Content-Type: application/json; charset=utf-8');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');
function reply(int $status,array $body):never {http_response_code($status);echo json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;}
$origin=getenv('SOKNA_CATALOG_ORIGIN');$dsn=getenv('SOKNA_PDO_DSN');
if(PHP_SAPI!=='cli-server'||getenv('SOKNA_CATALOG_LAB')!=='YES'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'||!is_string($origin)||!preg_match('~^http://127\.0\.0\.1:[0-9]+$~D',$origin)||'http://'.($_SERVER['HTTP_HOST']??'')!==$origin||!is_string($dsn)||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_[a-z0-9_]+$/D',$dsn))reply(404,['error'=>'unavailable']);
$path=$_SERVER['REQUEST_URI']??'';
// Exact raw path: no query, encoded slash, normalization or alternate routes.
if(!preg_match('~^/api/public/catalog/([a-z0-9][a-z0-9-]{0,79})$~D',$path,$match))reply(404,['error'=>'unavailable']);
if(($_SERVER['REQUEST_METHOD']??'')!=='GET'){header('Allow: GET');reply(405,['error'=>'method_not_allowed']);}
if(($_SERVER['CONTENT_LENGTH']??'0')!=='0'||isset($_SERVER['HTTP_TRANSFER_ENCODING']))reply(400,['error'=>'invalid']);
try {
 require __DIR__.'/../src/CatalogLab.php';
 $pdo=new PDO($dsn,'events_catalog_qa','disposable-catalog-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
 $pdo->exec('SET default_transaction_read_only=on');
 $catalog=new CatalogLab($pdo);$detail=$catalog->detail($match[1]);
 if($detail===null)reply(404,['error'=>'unavailable']);
 reply(200,$detail);
} catch(Throwable) {reply(503,['error'=>'unavailable']);}
