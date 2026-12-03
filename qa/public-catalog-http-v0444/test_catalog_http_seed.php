<?php
declare(strict_types=1);
// New disposable fixture role: catalog function only, not the account or staff role.
require __DIR__.'/account_seed.php';
$checks=[];
try {
 $admin->exec(file_get_contents(__DIR__.'/../candidate/catalog_read_lab.sql'));
 $admin->exec('RESET ROLE');
 $admin->exec("CREATE ROLE events_catalog_qa LOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD 'disposable-catalog-only'");
 $admin->exec('SET ROLE events_owner; SET search_path=events_core,pg_catalog');
 $admin->exec('GRANT USAGE ON SCHEMA events_core TO events_catalog_qa; GRANT EXECUTE ON FUNCTION catalog_lab_detail(text) TO events_catalog_qa');
 $reader=new PDO($dsn,'events_catalog_qa','disposable-catalog-only',$opts);
 test('dedicated catalog role', $reader->query('SELECT current_user')->fetchColumn()==='events_catalog_qa');
 denied('no direct reservations',fn()=>$reader->query('SELECT * FROM events_core.reservations'));
 denied('no direct account table',fn()=>$reader->query('SELECT * FROM events_core.public_account_lab'));
 denied('no direct discount codes',fn()=>$reader->query('SELECT * FROM events_core.event_discount_codes'));
 denied('no staff projection',fn()=>$reader->query('SELECT events_core.runtime_manage_events(NULL)'));
 denied('no account sessions',fn()=>$reader->query('SELECT events_core.account_lab_session(NULL,NULL)'));
 denied('no holds',fn()=>$reader->query('SELECT events_core.account_lab_hold(NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL)'));
 denied('no direct event writes',fn()=>$reader->exec('UPDATE events_core.events SET version=version'));
 query($admin,"INSERT INTO event_public_content(event_id,slug,visibility,publish_at,summary,policy_revision,version) VALUES(?,'qa-open','public',now()-interval '1 minute','معرفی آزمایشی',1,1)",[$e]);
 query($admin,'UPDATE events SET title=?,group_min=2,group_percent=10,gift_paid=3,gift_free=1 WHERE id=?',['رویداد آزمایشی',$e]);
 query($admin,"INSERT INTO ticket_types(id,event_id,name,price_irr,quota,enabled) VALUES(gen_random_uuid(),?,'Free',0,1,1),(gen_random_uuid(),?,'Disabled',200,1,0),(gen_random_uuid(),?,'Exact',999999999999,1,1)",[$e,$e,$e]);
 foreach([['qa-private','private','open'],['qa-draft','draft','open'],['qa-closed','public','closed'],['qa-paused','public','paused']] as [$slug,$visibility,$state]){
  $id=$admin->query('SELECT gen_random_uuid()')->fetchColumn();
  query($admin,"INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,capacity,status,registration_status,version) VALUES(?,'installation','QA','QA','Asia/Tehran',now(),now()+interval '1 day',3,'active',?,1)",[$id,$state]);
  query($admin,"INSERT INTO event_public_content(event_id,slug,visibility,publish_at,policy_revision,version) VALUES(?,?,?,now()-interval '1 minute',1,1)",[$id,$slug,$visibility]);
  query($admin,"INSERT INTO ticket_types(id,event_id,name,price_irr,enabled) VALUES(gen_random_uuid(),?,'QA',100000,1)",[$id]);
 }
 test('historical ticket unchanged',query($admin,'SELECT status FROM tickets WHERE id=?',[$r['ticket_id']])->fetchColumn()==='active');
} finally {
 $pass=count($checks)===9&&!in_array(false,array_column($checks,'passed'),true);
 file_put_contents(__DIR__.'/catalog-http-seed-results.json',json_encode(['scope'=>'disposable PostgreSQL role and fixture; no real records','checks'=>$checks,'all_pass'=>$pass],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
 if(!$pass)throw new RuntimeException('catalog HTTP seed incomplete');
}
