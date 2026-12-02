<?php
declare(strict_types=1);
require __DIR__.'/test_registration_pdo.php';
require __DIR__.'/../src/EventManagement.php';
require __DIR__.'/../src/ReservationAdjustment.php';
require __DIR__.'/../src/EventReport.php';
use SoknaEvents\{EventManagement,PgEventManagementGateway,ReservationAdjustment,PgReservationAdjustmentGateway,EventReport,PgEventReportGateway,PgRegistrationReadGateway};
$cc=[];
function cc(string $n,bool $v):void{global $cc;$cc[]=['name'=>$n,'passed'=>$v];echo $n.' '.($v?'PASS':'FAIL').PHP_EOL;if(!$v)throw new RuntimeException($n);}
function rejectCancel(string $n,string $state,callable $fn):void{try{$fn();}catch(PDOException $ex){cc($n,$ex->getCode()===$state);return;}cc($n,false);}
try{
 foreach(glob(__DIR__.'/0[01][0-9]*.sql') as $f)if((int)basename($f)>=9)$admin->exec(file_get_contents($f));
 $admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
 $svc=new EventManagement(new PgEventManagementGateway($pdo));$adj=new ReservationAdjustment(new PgReservationAdjustmentGateway($pdo));$reg=new PgRegistrationReadGateway($pdo);$rep=new EventReport(new PgEventReportGateway($pdo));
 foreach(['events.manage','tickets.distribute','reports.read','reports.finance','payments.refund'] as $perm)query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,$perm]);
 $day=(new DateTimeImmutable('+2 days',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
 $id='88888888-8888-4888-8888-888888888888';$id2='aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';$other='99999999-9999-4999-8999-999999999999';
 $draft=['id'=>$id,'version'=>0,'title'=>'QA cancellation','venue'=>'QA venue','starts_at'=>$day.'T17:00','ends_at'=>$day.'T19:00','capacity'=>6,'price_irr'=>'100000','slug'=>'qa-cancellation','summary'=>'synthetic'];
 $make=fn($id,$ver,$n)=>['id'=>$id,'version'=>$ver,'action'=>'cancel','reason'=>'synthetic cancellation','key'=>sprintf('%032x',$n)];
 $cancel=fn($body,$actor=null)=>$svc->request($actor??$a,'action',$body);
 $act=fn($id,$ver,$op)=>$svc->request($a,'action',['id'=>$id,'version'=>$ver,'action'=>$op]);
 $item=fn($id)=>array_values(array_filter($svc->request($a,'list',[])['events'],fn($v)=>$v['id']===$id))[0];
 $svc->request($a,'save',$draft);
 rejectCancel('manage alone cannot cancel','42501',fn()=>$cancel($make($id,1,1)));
 query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,'reservations.cancel']);
 query($admin,"INSERT INTO users VALUES(?,'installation','qa-other',?,1,now())",[$other,password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID)]);query($admin,'INSERT INTO user_roles VALUES(?,?)',[$other,$role]);
 rejectCancel('other staff without event scope denied','42501',fn()=>$cancel($make($id,1,2),$other));
 rejectCancel('active event with admission history rejected','23514',fn()=>$cancel($make($e,1,3)));
 query($admin,"UPDATE events SET status='scheduled' WHERE id=?",[$e]);
 rejectCancel('scheduled event with admission history rejected','23514',fn()=>$cancel($make($e,1,9)));
 query($admin,"UPDATE events SET status='active' WHERE id=?",[$e]);
 cc('previous admission unchanged',(int)query($admin,'SELECT count(*) FROM admissions WHERE event_id=?',[$e])->fetchColumn()===1);
 $act($id,1,'schedule');$act($id,2,'open');$act($id,3,'publish');$row=$item($id);$type=$row['type_id'];
 $hold=fn($n,$q)=>$runtime->mutate($s,$s['csrf'],'hold',['event'=>$id,'type'=>$type,'first'=>'QA','last'=>'Fixture','phone'=>null,'source'=>'instagram','quantity'=>$q,'key'=>'cancel-event-hold-'.$n],1000);
 $h1=$hold(1,2);$h2=$hold(2,1);$h3=$hold(3,1);
 $ticket=$runtime->mutate($s,$s['csrf'],'confirm',['event'=>$id,'reservation'=>$h1['reservation_id'],'amount_irr'=>'200000','method'=>'cash','reference'=>null,'key'=>'cancel-event-confirm'],1000);
 query($admin,"UPDATE reservations SET expires_at=now()-interval '1 minute' WHERE id=?",[$h3['reservation_id']]);
 query($admin,"INSERT INTO public_registration_requests(id,event_id,name,phone,quantity,status,consent_version,created_at) VALUES(gen_random_uuid(),?,'QA','0000000000',1,'pending','qa',now())",[$id]);
 $asset='bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';query($admin,"INSERT INTO media_assets(id,org_id,storage_key,mime,bytes,sha256,status,access_class,created_at) VALUES(?,'installation',?,'image/jpeg',1,?,'ready','public_derivative',now())",[$asset,$asset.'.jpg',str_repeat('a',64)]);query($admin,"INSERT INTO event_media(event_id,asset_id,role,sort_order) VALUES(?,?,'cover',0)",[$id,$asset]);
 cc('published event and media visible',count($svc->published()['events'])===1&&count(json_decode($pdo->query('SELECT events_core.runtime_public_media()')->fetchColumn(),true))===1);
 $ledger=fn()=>query($admin,'SELECT coalesce(jsonb_agg(to_jsonb(p) ORDER BY p.id),\'[]\'::jsonb)::text FROM payment_entries p JOIN reservations r ON r.id=p.reservation_id WHERE r.event_id=?',[$id])->fetchColumn();$before=$ledger();
 rejectCancel('stale version rejected','23514',fn()=>$cancel($make($id,3,4)));
 cc('rejected operation leaves event and ledger unchanged',$item($id)['status']==='scheduled'&&$ledger()===$before);
 $req=$make($id,4,5);$result=$cancel($req);
 cc('atomic cancellation counts',$result==['id'=>$id,'status'=>'cancelled','version'=>5,'revoked_tickets'=>1,'expired_bookings'=>1,'rejected_requests'=>1,'cancelled_bookings'=>2]);
 cc('event closed and archived',$item($id)['status']==='cancelled'&&$item($id)['registration_status']==='closed'&&$item($id)['visibility']==='archived');
 cc('reservation states preserve expired and history',count($reg->page($a,$id,null,20)['rows'])===3&&query($admin,'SELECT status FROM reservations WHERE id=?',[$h3['reservation_id']])->fetchColumn()==='expired'&&query($admin,'SELECT status FROM reservations WHERE id=?',[$h1['reservation_id']])->fetchColumn()==='cancelled'&&query($admin,'SELECT status FROM reservations WHERE id=?',[$h2['reservation_id']])->fetchColumn()==='cancelled');
 cc('original payment entries and items retained',$ledger()===$before&&(int)query($admin,'SELECT count(*) FROM reservation_items WHERE event_id=?',[$id])->fetchColumn()===3);
 cc('pending request rejected not deleted',query($admin,'SELECT status FROM public_registration_requests WHERE event_id=?',[$id])->fetchColumn()==='rejected');
 cc('public listing and media removed, media link retained',$svc->published()['events']===[]&&json_decode($pdo->query('SELECT events_core.runtime_public_media()')->fetchColumn(),true)===[]&&(int)query($admin,'SELECT count(*) FROM event_media WHERE event_id=?',[$id])->fetchColumn()===1);
 $hash=query($admin,'SELECT token_hash FROM tickets WHERE id=?',[$ticket['ticket_id']])->fetchColumn();
 cc('ticket revoked and QR invalid',query($admin,'SELECT status FROM tickets WHERE id=?',[$ticket['ticket_id']])->fetchColumn()==='revoked'&&json_decode(query($pdo,'SELECT events_core.runtime_qr_preview(?,?,?)',[$a,$id,$hash])->fetchColumn(),true)===['status'=>'invalid']);
 rejectCancel('new admission rejected','23514',fn()=>query($pdo,'SELECT events_core.runtime_qr_admit(?,?,?,?,?)',[$a,$id,$hash,1,'cancelled-event-admit']));
 rejectCancel('ticket retrieval rejected','23514',fn()=>query($pdo,'SELECT events_core.runtime_ticket_material(?,?,?)',[$a,$id,$h1['reservation_id']]));
 rejectCancel('new hold denied','23514',fn()=>$hold(4,1));
 rejectCancel('fresh confirm after cancellation denied','23514',fn()=>$runtime->mutate($s,$s['csrf'],'confirm',['event'=>$id,'reservation'=>$h2['reservation_id'],'amount_irr'=>'100000','method'=>'cash','reference'=>null,'key'=>'cancelled-fresh-confirm'],1000));
 rejectCancel('cannot reopen','23514',fn()=>$act($id,5,'open'));
 rejectCancel('cannot republish','23514',fn()=>$act($id,5,'publish'));
 cc('same cancellation request idempotent',$cancel($req)===$result);
 rejectCancel('same key changed reason rejected','23514',fn()=>$cancel(array_replace($req,['reason'=>'different'])));
 rejectCancel('second cancellation with fresh key rejected','23514',fn()=>$cancel($make($id,5,6)));
 cc('only one event cancellation audit',(int)query($admin,"SELECT count(*) FROM audit_events WHERE entity_id=? AND action='event.cancelled'",[$id])->fetchColumn()===1);
 $rv=$rep->request($a,'summary',['event'=>$id]);cc('cancelled report preserves financial history',$rv['status']==='cancelled'&&$rv['confirmed_people']===0&&$rv['cancelled_bookings']===2&&$rv['expired_bookings']===1&&$rv['absent_people']===null&&$rv['finance']['net_irr']==='200000');
 $rd=$adj->request($a,'detail',['event'=>$id,'reservation'=>$h1['reservation_id']]);cc('manual refundable amount available after cancellation',$rd['can_refund']&&$rd['finance']['remaining_irr']==='200000');
 $adj->request($a,'change',['event'=>$id,'reservation'=>$h1['reservation_id'],'version'=>$rd['version'],'operation'=>'refund','amount_irr'=>'200000','method'=>'cash','reason'=>'synthetic refund','key'=>str_repeat('f',32)]);
 cc('existing refund workflow reconciles report',$rep->request($a,'summary',['event'=>$id])['finance']['net_irr']==='0'&&!$adj->request($a,'detail',['event'=>$id,'reservation'=>$h1['reservation_id']])['can_refund']);
 $svc->request($a,'save',array_replace($draft,['id'=>$id2,'slug'=>'qa-cancel-draft']));cc('empty draft cancellation succeeds',$cancel($make($id2,1,7))['cancelled_bookings']===0);
 // Isolated fixture: payment-intent-bearing reservation remains untouched.
 $id3='cccccccc-cccc-4ccc-8ccc-cccccccccccc';$svc->request($a,'save',array_replace($draft,['id'=>$id3,'slug'=>'qa-provider-block']));$act($id3,1,'schedule');$act($id3,2,'open');$h=$runtime->mutate($s,$s['csrf'],'hold',['event'=>$id3,'type'=>$item($id3)['type_id'],'first'=>'QA','last'=>'Fixture','phone'=>null,'source'=>'instagram','quantity'=>1,'key'=>'cancel-provider-hold'],1000);
 query($admin,"INSERT INTO payment_intents(id,reservation_id,amount_irr,quote_json,status,created_at,idempotency_key) VALUES(gen_random_uuid(),?,100000,'{}','pending',now(),'qa-cancel-provider')",[$h['reservation_id']]);
 rejectCancel('provider intent blocks cancellation','23514',fn()=>$cancel($make($id3,3,8)));
 cc('blocked event reservation and payment intent preserved',$item($id3)['status']==='scheduled'&&query($admin,'SELECT status FROM reservations WHERE id=?',[$h['reservation_id']])->fetchColumn()==='held'&&query($admin,'SELECT status FROM payment_intents WHERE reservation_id=?',[$h['reservation_id']])->fetchColumn()==='pending');
 rejectCancel('direct runtime event write denied','42501',fn()=>$pdo->exec("UPDATE events_core.events SET status='cancelled'"));
 $admin->exec("UPDATE users SET enabled=0 WHERE username='qa-staff'");rejectCancel('disabled actor cannot replay cancellation','42501',fn()=>$cancel($req));
}finally{
 file_put_contents(__DIR__.'/event-cancellation-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001-014; PHP gateway, existing hold/confirm/refund/report; synthetic only; no browser','checks'=>$cc,'all_pass'=>count($cc)===33&&!in_array(false,array_column($cc,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
 if(count($cc)!==33||in_array(false,array_column($cc,'passed'),true))exit(1);
}
