<?php
declare(strict_types=1);
// Disposable test owner only; never exposed over HTTP. No production claim/link operation.
$dsn=getenv('SOKNA_PDO_DSN');if(getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_ci$/D',$dsn))throw new RuntimeException('disposable only');
$p=new PDO($dsn,'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$action=$argv[1]??'';
if($action==='seed'){
 $p->exec("CREATE ROLE events_account_qa LOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD 'disposable-account-only'; CREATE ROLE events_audience_extra_qa NOLOGIN NOINHERIT; CREATE ROLE events_owner_material_qa LOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD 'disposable-material-only'");
 $p->exec('REVOKE TEMP ON DATABASE sokna_events_qa_ci FROM PUBLIC; GRANT TEMP ON DATABASE sokna_events_qa_ci TO events_runtime,events_catalog_qa');
 $p->exec('SET ROLE events_owner; SET search_path=events_core,pg_catalog');
 // The isolated 024 account candidate does not depend on checkout SQL. Deliberately omit 023 and 025.
 foreach(['020_public_otp_lab.sql','021_public_account_lab.sql','022_my_tickets_lab.sql','024_account_continuity_lab.sql','owner_ticket_detail_lab.sql','owner_ticket_material_lab.sql'] as $name)$p->exec(file_get_contents(__DIR__.'/../candidate/'.$name));
 $p->exec('GRANT USAGE ON SCHEMA events_core TO events_account_qa; GRANT EXECUTE ON FUNCTION otp_lab_issue(uuid,text,text,text,text),account_lab_login(uuid,text,text,text,text,text),account_lab_session(text,text),account_lab_logout(text,text),account_lab_tickets(text,text,uuid,integer),account_lab_ticket_detail(text,text,uuid) TO events_account_qa; GRANT USAGE ON SCHEMA events_core TO events_owner_material_qa; GRANT EXECUTE ON FUNCTION account_lab_ticket_material(text,text,uuid,uuid) TO events_owner_material_qa');
 exit;
}
$actions=[ 'material-table-on'=>'GRANT SELECT ON events_core.reservations TO events_owner_material_qa','material-table-off'=>'REVOKE SELECT ON events_core.reservations FROM events_owner_material_qa','material-revoke-on'=>'REVOKE EXECUTE ON FUNCTION events_core.account_lab_ticket_material(text,text,uuid,uuid) FROM events_owner_material_qa','material-revoke-off'=>'GRANT EXECUTE ON FUNCTION events_core.account_lab_ticket_material(text,text,uuid,uuid) TO events_owner_material_qa', 'temp-on'=>'GRANT TEMP ON DATABASE sokna_events_qa_ci TO events_account_qa','temp-off'=>'REVOKE TEMP ON DATABASE sokna_events_qa_ci FROM events_account_qa', 'table-on'=>'GRANT SELECT ON events_core.reservations TO events_account_qa','table-off'=>'REVOKE SELECT ON events_core.reservations FROM events_account_qa', 'column-on'=>'GRANT SELECT(phone_snapshot) ON events_core.reservations TO events_account_qa','column-off'=>'REVOKE SELECT(phone_snapshot) ON events_core.reservations FROM events_account_qa', 'function-on'=>'GRANT EXECUTE ON FUNCTION events_core.runtime_public_events() TO events_account_qa','function-off'=>'REVOKE EXECUTE ON FUNCTION events_core.runtime_public_events() FROM events_account_qa','membership-on'=>'GRANT events_audience_extra_qa TO events_account_qa','membership-off'=>'REVOKE events_audience_extra_qa FROM events_account_qa','revoke-on'=>'REVOKE EXECUTE ON FUNCTION events_core.account_lab_ticket_detail(text,text,uuid) FROM events_account_qa','revoke-off'=>'GRANT EXECUTE ON FUNCTION events_core.account_lab_ticket_detail(text,text,uuid) TO events_account_qa'];
if(isset($actions[$action])){$p->exec($actions[$action]);exit;}
if($action==='attach-fixture'){
 $id=$argv[2]??'';$tag=$argv[3]??'';if(!preg_match('/^[a-f0-9-]{36}$/D',$id)||!preg_match('/^[a-f0-9]{64}$/D',$tag))throw new RuntimeException('invalid fixture');
 // Only the exact synthetic event, actually confirmed reservation, and existing active ticket can be linked.
 $s=$p->prepare("UPDATE events_core.reservations r SET public_account_lab_id=a.id FROM events_core.public_account_lab a,events_core.event_public_content e WHERE r.id=? AND a.phone_tag=? AND a.continuity_tag IS NOT NULL AND a.enabled AND r.public_account_lab_id IS NULL AND e.event_id=r.event_id AND e.slug='qa-audience-journey' AND r.status='confirmed' AND EXISTS(SELECT 1 FROM events_core.tickets t WHERE t.reservation_id=r.id AND t.status='active')");
 $s->execute([$id,$tag]);if($s->rowCount()!==1)throw new RuntimeException('fixture ownership not set');exit;
}
throw new RuntimeException('unknown fixture operation');
