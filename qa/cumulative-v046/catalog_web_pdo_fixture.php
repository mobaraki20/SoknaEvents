<?php
declare(strict_types=1);
// Disposable cumulative Web/PDO test only. Never production bootstrap.
require __DIR__.'/../src/Runtime.php';require __DIR__.'/../src/Web.php';require __DIR__.'/../src/EventManagement.php';require __DIR__.'/../src/CatalogLab.php';
use SoknaEvents\{PgGateway,PgQrGateway,Runtime,TicketCrypto,Web,EventManagement,PgEventManagementGateway};
use SoknaEvents\CatalogLab\CatalogLab;
$dsn=getenv('SOKNA_PDO_DSN');$dir=getenv('QA_DIR');$origin=getenv('QA_ORIGIN');
if(PHP_SAPI!=='cli-server'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('SOKNA_HTTP_QA')!=='YES'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'||!is_string($dsn)||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_[a-z0-9_]+$/D',$dsn)||!is_string($dir)||!is_dir($dir)||!is_string($origin)||!preg_match('~^http://127\.0\.0\.1:[0-9]+$~D',$origin)){http_response_code(404);exit;}
$opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>3];
$staff=new PDO($dsn,'events_runtime','disposable-runtime-only',$opts);
$reader=new PDO($dsn,'events_catalog_qa','disposable-catalog-only',$opts);
$db=new PgGateway($staff);$qr=new PgQrGateway($staff);
$catalog=is_file($dir.'/catalog-off')?null:new CatalogLab($reader);
(new Web(new Runtime($db,new TicketCrypto(random_bytes(32),'qa'),getenv('QA_HASH')),$db,$qr,$origin,$dir,true,management:new EventManagement(new PgEventManagementGateway($staff)),catalog:$catalog))->serve();
