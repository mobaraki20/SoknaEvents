<?php
declare(strict_types=1);
require __DIR__.'/test_registration_pdo.php';
require __DIR__.'/../src/ReservationAdjustment.php';
require __DIR__.'/../src/EventReport.php';
use SoknaEvents\{ReservationAdjustment,PgReservationAdjustmentGateway,EventReport,PgEventReportGateway};
$rc=[];
function ac(string $n,bool $v):void{global $rc;$rc[]=['name'=>$n,'passed'=>$v];echo $n.' '.($v?'PASS':'FAIL').PHP_EOL;if(!$v)throw new RuntimeException($n);}
function reject(string $n,string $state,callable $fn):void{try{$fn();}catch(PDOException $ex){ac($n,$ex->getCode()===$state);return;}ac($n,false);}
try{
 foreach(['009_ticket_delivery_boundary.sql','010_event_management_boundary.sql','011_event_media_boundary.sql','012_event_report_boundary.sql','013_reservation_adjustment_boundary.sql'] as $f)$admin->exec(file_get_contents(__DIR__.'/'.$f));
 $admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
 $svc=new ReservationAdjustment(new PgReservationAdjustmentGateway($pdo));
 $held=query($admin,"SELECT id FROM reservations WHERE status='held'")->fetchColumn();$admitted=query($admin,"SELECT id FROM reservations WHERE status='confirmed'")->fetchColumn();
 $detail=fn($id)=>$svc->request($a,'detail',['event'=>$e,'reservation'=>$id]);
 $make=fn($id,$ver,$op,$n)=>['event'=>$e,'reservation'=>$id,'version'=>$ver,'operation'=>$op,'reason'=>'synthetic fixture','key'=>sprintf('%032x',$n)];
 $change=fn($b)=>$svc->request($a,'change',$b);
 $d=$detail($held);
 ac('held correction allowed; cancellation and finance not granted',$d['can_correct']&&!$d['can_cancel']&&!$d['can_refund']&&$d['finance']===null);
 reject('no cancel permission','42501',fn()=>$change($make($held,$d['version'],'cancel',1)));
 reject('no refund permission','42501',fn()=>$change($make($held,$d['version'],'refund',2)+['amount_irr'=>'1','method'=>'cash']));
 $correct=$make($held,$d['version'],'correct',3)+['first'=>'Corrected','last'=>'Fixture'];
 $x=$change($correct);ac('held name corrected and version advances',$x['version']===$d['version']+1&&$detail($held)['first']==='Corrected');
 ac('correction replay identical',$change($correct)===$x);
 reject('same key changed body denied','23514',fn()=>$change(array_replace($correct,['first'=>'Changed'])));
 reject('stale version new key denied','23514',fn()=>$change(array_replace($correct,['key'=>sprintf('%032x',4)])));
 foreach(['reservations.cancel','payments.refund','tickets.distribute','reports.read','reports.finance'] as $perm)query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,$perm]);
 $d=$detail($admitted);ac('admitted reservation locked against adjustment',!$d['can_correct']&&!$d['can_cancel']&&!$d['can_refund']);
 reject('admitted cancellation denied','23514',fn()=>$change($make($admitted,$d['version'],'cancel',5)));
 $d=$detail($held);$cancel=$make($held,$d['version'],'cancel',6);$x=$change($cancel);
 ac('held cancellation releases hold',$x['status']==='cancelled'&&$detail($held)['status']==='cancelled');
 ac('cancel replay identical',$change($cancel)===$x);
 $hold=array_replace($b,['quantity'=>3,'key'=>'adjustment-hold']);$h=$runtime->mutate($s,$s['csrf'],'hold',$hold,1000);$id=$h['reservation_id'];ac('released capacity reusable',$h['quantity']===3&&$h['amount_irr']==='300000');
 $conf=['event'=>$e,'reservation'=>$id,'amount_irr'=>'300000','method'=>'cash','reference'=>null,'key'=>'adjustment-confirm'];
 $tkt=$runtime->mutate($s,$s['csrf'],'confirm',$conf,1000);$hash=query($admin,'SELECT token_hash FROM tickets WHERE id=?',[$tkt['ticket_id']])->fetchColumn();
 $d=$detail($id);ac('confirmed manual receipt visible only with refund permission',$d['finance']['received_irr']==='300000'&&!$d['can_correct']&&$d['can_cancel']&&!$d['can_refund']);
 reject('no refund before cancellation','23514',fn()=>$change($make($id,$d['version'],'refund',7)+['amount_irr'=>'1','method'=>'cash']));
 $receipt=query($admin,"SELECT to_jsonb(p)::text FROM payment_entries p WHERE reservation_id=? AND kind='receipt'",[$id])->fetchColumn();
 $x=$change($make($id,$d['version'],'cancel',8));$d=$detail($id);
 ac('confirmed cancellation separate from refund',$x['status']==='cancelled'&&$d['can_refund']&&$d['finance']['refunded_irr']==='0');
 ac('ticket revoked and QR invalid',query($admin,'SELECT status FROM tickets WHERE id=?',[$tkt['ticket_id']])->fetchColumn()==='revoked'&&json_decode(query($pdo,'SELECT events_core.runtime_qr_preview(?,?,?)',[$a,$e,$hash])->fetchColumn(),true)===['status'=>'invalid']);
 reject('revoked ticket cannot admit','23514',fn()=>query($pdo,'SELECT events_core.runtime_qr_admit(?,?,?,?,?)',[$a,$e,$hash,1,'qa-revoked']));
 reject('revoked ticket cannot retrieve','23514',fn()=>query($pdo,'SELECT events_core.runtime_ticket_material(?,?,?)',[$a,$e,$id]));
 reject('over-refund rejected','23514',fn()=>$change($make($id,$d['version'],'refund',9)+['amount_irr'=>'300001','method'=>'cash']));
 $refund=$make($id,$d['version'],'refund',10)+['amount_irr'=>'100000','method'=>'cash'];$x=$change($refund);$d=$detail($id);
 ac('partial refund and balance correct',$d['finance']['refunded_irr']==='100000'&&$d['finance']['remaining_irr']==='200000');
 ac('refund replay creates no second ledger row',$change($refund)===$x&&(int)query($admin,"SELECT count(*) FROM payment_entries WHERE reservation_id=? AND kind='refund'",[$id])->fetchColumn()===1);
 reject('stale refund cannot repeat with new key','23514',fn()=>$change(array_replace($refund,['key'=>sprintf('%032x',11)])));
 $change($make($id,$d['version'],'refund',12)+['amount_irr'=>'200000','method'=>'pos']);$d=$detail($id);
 ac('full refund ceiling reached',!$d['can_refund']&&$d['finance']['remaining_irr']==='0'&&$d['finance']['refunded_irr']==='300000');
 reject('refund after full amount denied','23514',fn()=>$change($make($id,$d['version'],'refund',13)+['amount_irr'=>'1','method'=>'cash']));
 ac('original receipt immutable',$receipt===query($admin,"SELECT to_jsonb(p)::text FROM payment_entries p WHERE reservation_id=? AND kind='receipt'",[$id])->fetchColumn());
 ac('two verified manual refunds linked to original receipt',(int)query($admin,"SELECT count(*) FROM refunds f JOIN payment_entries p ON p.id=f.receipt_entry_id JOIN payment_entries r ON r.id=f.refund_entry_id WHERE p.reservation_id=? AND r.reservation_id=p.reservation_id AND f.status='verified' AND r.amount_irr=f.amount_irr",[$id])->fetchColumn()===2);
 $report=(new EventReport(new PgEventReportGateway($pdo)))->request($a,'summary',['event'=>$e]);
 ac('report reconciles actual cancellation and refund',$report['confirmed_people']===2&&$report['available']===3&&$report['finance']['sales_irr']==='200000'&&$report['finance']['receipts_irr']==='500000'&&$report['finance']['refunds_irr']==='300000'&&$report['finance']['net_irr']==='200000');
 ac('exactly five successful adjustment audits',(int)query($admin,"SELECT count(*) FROM audit_events WHERE action IN('reservation.correct','reservation.cancel','reservation.refund')")->fetchColumn()===5);
 reject('cross-event reservation detail denied','42501',fn()=>$svc->request($a,'detail',['event'=>$e,'reservation'=>'99999999-9999-4999-8999-999999999999']));
 reject('direct runtime ledger write denied','42501',fn()=>$pdo->exec('UPDATE events_core.payment_entries SET amount_irr=1'));
 $admin->exec("UPDATE users SET enabled=0 WHERE username='qa-staff'");reject('disabled actor detail denied','42501',fn()=>$detail($id));
}finally{
 file_put_contents(__DIR__.'/adjustment-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001-013; real PHP gateway, hold/confirm/admit, report; manual recorded refund only','checks'=>$rc,'all_pass'=>count($rc)===31&&!in_array(false,array_column($rc,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
 if(count($rc)!==31||in_array(false,array_column($rc,'passed'),true))exit(1);
}
