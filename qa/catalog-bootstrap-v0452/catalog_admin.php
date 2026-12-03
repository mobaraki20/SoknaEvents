<?php
declare(strict_types=1);
// Disposable test administration only; not included under public/.
$dsn=getenv('SOKNA_PDO_DSN');
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_ci$/D',$dsn))throw new RuntimeException('disposable only');
$p=new PDO($dsn,'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$actions=[
 'table-on'=>'GRANT SELECT ON events_core.events TO events_catalog_qa','table-off'=>'REVOKE SELECT ON events_core.events FROM events_catalog_qa',
 'column-on'=>'GRANT SELECT(title) ON events_core.events TO events_catalog_qa','column-off'=>'REVOKE SELECT(title) ON events_core.events FROM events_catalog_qa',
 'function-on'=>'GRANT EXECUTE ON FUNCTION events_core.runtime_public_events() TO events_catalog_qa','function-off'=>'REVOKE EXECUTE ON FUNCTION events_core.runtime_public_events() FROM events_catalog_qa',
 'membership-on'=>'GRANT events_catalog_extra_qa TO events_catalog_qa','membership-off'=>'REVOKE events_catalog_extra_qa FROM events_catalog_qa',
 'revoke-on'=>'REVOKE EXECUTE ON FUNCTION events_core.catalog_lab_detail(text) FROM events_catalog_qa','revoke-off'=>'GRANT EXECUTE ON FUNCTION events_core.catalog_lab_detail(text) TO events_catalog_qa'];
if(($argv[1]??'')==='seed'){
 $p->exec("CREATE ROLE events_catalog_qa LOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD 'disposable-catalog-only'; CREATE ROLE events_catalog_extra_qa NOLOGIN NOINHERIT");
 $p->exec('SET ROLE events_owner; SET search_path=events_core,pg_catalog');
 $p->exec(file_get_contents(__DIR__.'/../candidate/catalog_read_lab.sql'));
 $p->exec('GRANT USAGE ON SCHEMA events_core TO events_catalog_qa; GRANT EXECUTE ON FUNCTION catalog_lab_detail(text) TO events_catalog_qa');
}else if(isset($actions[$argv[1]??'']))$p->exec($actions[$argv[1]]);else throw new RuntimeException('unknown fixture operation');
