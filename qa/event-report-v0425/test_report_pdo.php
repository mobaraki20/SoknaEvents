<?php
declare(strict_types=1);
require __DIR__.'/test_registration_pdo.php';
require __DIR__.'/../src/EventReport.php';
use SoknaEvents\{EventReport,PgEventReportGateway};
$rc=[];
function rcheck(string $n,bool $v):void{global $rc;$rc[]=['name'=>$n,'passed'=>$v];echo $n.' '.($v?'PASS':'FAIL').PHP_EOL;if(!$v)throw new RuntimeException($n);}
function rdeny(string $n,callable $fn):void{try{$fn();}catch(PDOException $ex){rcheck($n,$ex->getCode()==='42501');return;}rcheck($n,false);}
try{
 foreach(['009_ticket_delivery_boundary.sql','010_event_management_boundary.sql','011_event_media_boundary.sql','012_event_report_boundary.sql'] as $f)$admin->exec(file_get_contents(__DIR__.'/'.$f));
 $admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
 $svc=new EventReport(new PgEventReportGateway($pdo));$report=fn()=> $svc->request($a,'summary',['event'=>$e]);
 rcheck('no report permission list empty',$svc->request($a,'events',[])['events']===[]);
 rdeny('no report permission summary denied',$report);
 query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,'reports.read']);
 rcheck('scoped event list exact',count($svc->request($a,'events',[])['events'])===1&&$svc->request($a,'events',[])['events'][0]['id']===$e);
 $v=$report();rcheck('actual confirmed and held counts distinct',$v['capacity']===5&&$v['confirmed_bookings']===1&&$v['confirmed_people']===2&&$v['held_bookings']===1&&$v['held_people']===1&&$v['available']===2);
 rcheck('attendance from actual admission command',$v['admitted_people']===1&&$v['remaining_people']===1&&$v['absent_people']===null);
 rcheck('finance hidden without separate permission',$v['finance']===null);
 query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,'reports.finance']);
 $v=$report();rcheck('actual receipt and sale exact strings',$v['finance']===['net_irr'=>'200000','sales_irr'=>'200000','refunds_irr'=>'0','receipts_irr'=>'200000']);
 rcheck('no personal or ticket fields',count($v)===19&&!isset($v['phone'],$v['token'],$v['reservation_id']));
 $other='99999999-9999-4999-8999-999999999999';
 query($admin,"INSERT INTO users VALUES(?,'installation','qa-other',?,1,now())",[$other,password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID)]);query($admin,'INSERT INTO user_roles VALUES(?,?)',[$other,$role]);
 rcheck('other manager without scope list empty',$svc->request($other,'events',[])['events']===[]);
 rdeny('other manager without scope denied',fn()=>$svc->request($other,'summary',['event'=>$e]));
 $admin->exec("UPDATE reservations SET expires_at=now()-interval '1 minute' WHERE status='held'");
 $v=$report();rcheck('expired hold excluded before worker',$v['held_bookings']===0&&$v['held_people']===0&&$v['expired_bookings']===1&&$v['available']===3);
 $ids=['aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa','bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb','cccccccc-cccc-4ccc-8ccc-cccccccccccc'];
 foreach([['free','confirmed',1],['invited','confirmed',1],['paid','cancelled',1]] as $i=>$f)query($admin,"INSERT INTO reservations(id,event_id,booking_code,first_name_snapshot,last_name_snapshot,source,category,status,quantity,version,created_at) VALUES(?,?,?,'QA','Fixture','other',?,?,?,1,now())",[$ids[$i],$e,'qa-report-'.$i,$f[0],$f[1],$f[2]]);
 query($admin,"INSERT INTO payment_entries(id,reservation_id,kind,amount_irr,method,source_key,occurred_at) VALUES(gen_random_uuid(),?,'receipt',100000,'cash','qa-report-receipt',now()),(gen_random_uuid(),?,'refund',30000,'cash','qa-report-refund',now())",[$ids[2],$ids[2]]);
 $v=$report();rcheck('free invited paid distinct and cancelled excluded',$v['confirmed_people']===4&&$v['confirmed_bookings']===3&&$v['paid_people']===2&&$v['free_people']===1&&$v['invited_people']===1&&$v['cancelled_bookings']===1&&$v['available']===1);
 rcheck('cancelled ledger still included no double-counting',$v['finance']['sales_irr']==='200000'&&$v['finance']['receipts_irr']==='300000'&&$v['finance']['refunds_irr']==='30000'&&$v['finance']['net_irr']==='270000');
 query($admin,"UPDATE events SET status='completed' WHERE id=?",[$e]);$v=$report();rcheck('absence only after completion',$v['absent_people']===3&&$v['admitted_people']===1);
 $snapshot=fn()=>query($admin,'SELECT count(*) FROM payment_entries')->fetchColumn();$before=$snapshot();$report();rcheck('report read-only ledger unchanged',$before===$snapshot());
 rdeny('runtime direct ledger access denied',fn()=>$pdo->query('SELECT * FROM events_core.payment_entries'));
 $admin->exec("UPDATE users SET enabled=0 WHERE username='qa-staff'");rdeny('disabled actor denied',$report);
}finally{
 file_put_contents(__DIR__.'/report-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001-012; exact read gateway; existing commands plus synthetic ledger fixtures','checks'=>$rc,'all_pass'=>count($rc)===17&&!in_array(false,array_column($rc,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
 if(count($rc)!==17||in_array(false,array_column($rc,'passed'),true))exit(1);
}
