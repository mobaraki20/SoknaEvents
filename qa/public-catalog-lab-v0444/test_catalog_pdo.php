<?php
declare(strict_types=1);
// Disposable cumulative 001–023 fixture; no real records, no write route.
require __DIR__.'/account_seed.php';require __DIR__.'/../src/CatalogLab.php';
use SoknaEvents\CatalogLab\CatalogLab;
$checks=[];
$pub=new PDO($dsn,'events_account_qa','disposable-account-only',$opts);
$catalog=new CatalogLab($pub);$slug='qa-catalog';
$detail=fn()=>$catalog->detail($slug);
$free='a3000000-0000-4000-8000-000000000001';$disabled='a3000000-0000-4000-8000-000000000002';$expensive='a3000000-0000-4000-8000-000000000003';
try {
 $admin->exec(file_get_contents(__DIR__.'/../candidate/catalog_read_lab.sql'));
 denied('account role cannot use ungranted function',fn()=>$detail());
 denied('staff runtime cannot use lab function',fn()=>query($pdo,'SELECT events_core.catalog_lab_detail(?)',[$slug]));
 $admin->exec('GRANT EXECUTE ON FUNCTION catalog_lab_detail(text) TO events_account_qa');
 denied('account cannot directly read events',fn()=>$pub->query('SELECT * FROM events_core.events'));
 denied('account cannot directly read ticket types',fn()=>$pub->query('SELECT * FROM events_core.ticket_types'));
 denied('account cannot directly read discount codes',fn()=>$pub->query('SELECT * FROM events_core.event_discount_codes'));
 test('unknown slug hidden',$detail()===null);
 test('invalid slug rejected by adapter and SQL',$catalog->detail('QA')===null&&query($pub,'SELECT events_core.catalog_lab_detail(?)',["qa\n"])->fetchColumn()===null);
 query($admin,"INSERT INTO event_public_content(event_id,slug,visibility,publish_at,summary,policy_revision,version) VALUES(?,?,'draft',now()-interval '1 minute','QA summary',1,1)",[$e,$slug]);
 foreach(['draft','private','unlisted','archived'] as $visibility){query($admin,'UPDATE event_public_content SET visibility=? WHERE event_id=?',[$visibility,$e]);test($visibility.' hidden',$detail()===null);}
 query($admin,"UPDATE event_public_content SET visibility='public',publish_at=now()+interval '1 day' WHERE event_id=?",[$e]);test('future publication hidden',$detail()===null);
 query($admin,"UPDATE event_public_content SET publish_at=NULL WHERE event_id=?",[$e]);test('missing publication time hidden',$detail()===null);
 query($admin,"UPDATE event_public_content SET publish_at=now()-interval '1 minute' WHERE event_id=?",[$e]);
 query($admin,"UPDATE events SET group_min=2,group_percent=10,gift_paid=3,gift_free=1 WHERE id=?",[$e]);
 foreach([[$free,'Free',0,1],[$disabled,'Disabled',200,0],[$expensive,'Exact',1000000000000,1]] as [$id,$name,$price,$enabled])query($admin,'INSERT INTO ticket_types(id,event_id,name,price_irr,quota,enabled) VALUES(?,?,?,?,1,?)',[$id,$e,$name,$price,$enabled]);
 $d=$detail();$keys=array_keys($d);sort($keys);$want=['id','slug','title','venue','starts_at','ends_at','summary','group_min','group_percent','gift_paid','gift_free','registration_state','types'];sort($want);
 test('public detail exact allowlist',$keys===$want&&$d['id']===$e&&$d['slug']===$slug&&$d['summary']==='QA summary');
 test('only enabled types ordered',array_column($d['types'],'id')===[$free,$t,$expensive]);
 test('type allowlist excludes quota',count($d['types'])===3&&array_reduce($d['types'],function($ok,$row){$k=array_keys($row);sort($k);return $ok&&$k===['id','name','price_irr'];},true));
 test('integer price preserved as decimal strings',array_column($d['types'],'price_irr')===['0','100000','1000000000000']);
 test('existing automatic offer terms only',$d['group_min']===2&&$d['group_percent']===10&&$d['gift_paid']===3&&$d['gift_free']===1);
 test('open is window state only',$d['registration_state']==='open');
 query($admin,"UPDATE events SET registration_status='paused' WHERE id=?",[$e]);test('paused window',$detail()['registration_state']==='paused');
 query($admin,"UPDATE events SET registration_status='closed' WHERE id=?",[$e]);test('closed window',$detail()['registration_state']==='closed');
 query($admin,"UPDATE events SET registration_status='open',registration_from=now()+interval '1 hour' WHERE id=?",[$e]);test('not yet open',$detail()['registration_state']==='not_open');
 query($admin,"UPDATE events SET registration_from=NULL,registration_to=now()-interval '1 second' WHERE id=?",[$e]);test('ended registration closed',$detail()['registration_state']==='closed');
 query($admin,'UPDATE events SET registration_to=NULL WHERE id=?',[$e]);
 query($admin,'UPDATE ticket_types SET enabled=0 WHERE event_id=?',[$e]);$d=$detail();test('no active types unavailable',$d['registration_state']==='unavailable'&&$d['types']===[]);
 query($admin,'UPDATE ticket_types SET enabled=1 WHERE id=?',[$t]);
 foreach(['draft','completed','cancelled'] as $state){query($admin,'UPDATE events SET status=? WHERE id=?',[$state,$e]);test($state.' event hidden',$detail()===null);}
 query($admin,"UPDATE events SET status='active',starts_at=now()-interval '2 hours',ends_at=now()-interval '1 hour' WHERE id=?",[$e]);test('ended event hidden',$detail()===null);
 query($admin,"UPDATE events SET ends_at=now()+interval '1 day' WHERE id=?",[$e]);
 $countSql='SELECT jsonb_build_array((SELECT count(*) FROM reservations),(SELECT count(*) FROM reservation_items),(SELECT count(*) FROM payment_entries),(SELECT count(*) FROM tickets),(SELECT count(*) FROM audit_events),(SELECT count(*) FROM idempotency_records))';
 $before=$admin->query($countSql)->fetchColumn();
 $pub->beginTransaction();$pub->exec('SET TRANSACTION READ ONLY');try{$one=$detail();$two=$detail();$pub->commit();}catch(Throwable $ex){$pub->rollBack();throw $ex;}
 test('repeatable read-only result and no new records',$one===$two&&is_array($one)&&$before===$admin->query($countSql)->fetchColumn());
 query($admin,"INSERT INTO ticket_types(id,event_id,name,price_irr,enabled) SELECT gen_random_uuid(),?::uuid,'QA extra',100,1 FROM generate_series(1,100)",[$e]);
 test('oversized active catalog fails closed',$detail()===null);
 test('existing historical ticket unchanged',query($admin,'SELECT status FROM tickets WHERE id=?',[$r['ticket_id']])->fetchColumn()==='active');
} finally {
 $pass=count($checks)===31&&!in_array(false,array_column($checks,'passed'),true);
 file_put_contents(__DIR__.'/catalog-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001–023 plus isolated read-only catalog; no hold or HTTP','checks'=>$checks,'all_pass'=>$pass],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
 if(!$pass)throw new RuntimeException('catalog qualification incomplete');
}
