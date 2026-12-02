<?php
declare(strict_types=1);
require __DIR__.'/test_registration_pdo.php';
require __DIR__.'/../src/EventReport.php';
require __DIR__.'/../src/TicketDelivery.php';
use SoknaEvents\{EventReport,PgEventReportGateway,TicketDelivery,PgTicketMaterialGateway};
$gc=[];
function gcheck(string $name,bool $ok):void{global $gc;$gc[]=['name'=>$name,'passed'=>$ok];echo $name.' '.($ok?'PASS':'FAIL').PHP_EOL;if(!$ok)throw new RuntimeException($name);}
function greject(string $name,string $state,callable $fn):void{try{$fn();}catch(PDOException $ex){gcheck($name,$ex->getCode()===$state);return;}gcheck($name,false);}
try{
 foreach(glob(__DIR__.'/0[01][0-9]*.sql') as $f)if((int)basename($f)>=9)$admin->exec(file_get_contents($f));
 $admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
 foreach(['reports.read','reports.finance','tickets.distribute'] as $perm)query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,$perm]);
 $base=['event'=>$e,'type'=>$t,'first'=>'QA','last'=>'Guest','phone'=>null,'source'=>'in_person','quantity'=>1,'key'=>str_repeat('a',32),'category'=>'invited','inviter'=>'QA host','reason'=>'synthetic invitation'];
 $guest=fn($v)=>$runtime->mutate($s,$s['csrf'],'guest_hold',$v,1000);
 $confirm=fn($id,$key,$amount='0',$method='none')=>$runtime->mutate($s,$s['csrf'],'confirm',['event'=>$e,'reservation'=>$id,'amount_irr'=>$amount,'method'=>$method,'reference'=>null,'key'=>$key],1000);
 $report=fn()=>(new EventReport(new PgEventReportGateway($pdo)))->request($a,'summary',['event'=>$e]);
 gcheck('unprivileged catalog hides option',$reg->catalog($a,$e)[0]['complimentary_allowed']===false);
 greject('no complimentary permission','42501',fn()=>$guest($base));
 query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,'reservations.complimentary']);
 gcheck('authorized catalog offers option',$reg->catalog($a,$e)[0]['complimentary_allowed']===true);
 $g=$guest($base);$id=$g['reservation_id'];gcheck('invited hold has zero due and consumes capacity',$g['amount_irr']==='0'&&$g['status']==='held'&&$report()['available']===1);
 gcheck('retry exact same result',$guest($base)===$g);
 greject('changed reason same key rejected','23514',fn()=>$guest(array_replace($base,['reason'=>'different'])));
 greject('ordinary hold cannot reuse guest key','23514',fn()=>$runtime->mutate($s,$s['csrf'],'hold',array_replace($b,['quantity'=>1,'key'=>$base['key']]),1000));
 $row=array_values(array_filter($reg->page($a,$e,null,20)['rows'],fn($x)=>$x['id']===$id))[0];gcheck('private inviter reason and category visible scoped',$row['category']==='invited'&&$row['inviter']==='QA host'&&$row['complimentary_reason']==='synthetic invitation'&&$row['amount_irr']==='0');
 gcheck('original unit price preserved with full discount',(int)query($admin,'SELECT count(*) FROM reservation_items WHERE reservation_id=? AND unit_price_irr=100000 AND discount_irr=100000 AND line_total_irr=0',[$id])->fetchColumn()===1);
 greject('nonzero confirm denied','23514',fn()=>$confirm($id,'guest-wrong-amount','100000','cash'));
 $c=$confirm($id,'guest-confirm-1');gcheck('invited zero-confirm issues ticket',$c['status']==='confirmed'&&$c['amount_irr']==='0'&&$confirm($id,'guest-confirm-1')===$c);
 $delivery=new TicketDelivery(new PgTicketMaterialGateway($pdo),$crypto,'qa-v1');$card=$delivery->retrieve($a,['event'=>$e,'reservation'=>$id]);gcheck('actual QR retrieval without private notes',preg_match('/^[0-9a-f]{64}$/D',$card['token'])===1&&!str_contains(json_encode($card),'QA host')&&!str_contains(json_encode($card),'synthetic invitation'));
 $free=array_replace($base,['key'=>str_repeat('b',32),'category'=>'free','inviter'=>null,'reason'=>'synthetic complimentary']);$f=$guest($free);$fid=$f['reservation_id'];gcheck('free reservation in paid event succeeds',$f['amount_irr']==='0'&&$report()['available']===0);
 greject('same capacity limit for complimentary guests','23514',fn()=>$guest(array_replace($base,['key'=>str_repeat('c',32)])));
 $confirm($fid,'guest-confirm-2');$v=$report();gcheck('mixed report paid free invited exact',$v['paid_people']===2&&$v['free_people']===1&&$v['invited_people']===1&&$v['confirmed_people']===4&&$v['held_people']===1&&$v['available']===0&&$v['finance']['sales_irr']==='200000'&&$v['finance']['net_irr']==='200000');
 gcheck('no synthetic payment entries',(int)query($admin,'SELECT count(*) FROM payment_entries WHERE reservation_id IN(?,?)',[$id,$fid])->fetchColumn()===0);
 $ad=json_decode(query($pdo,'SELECT events_core.runtime_qr_admit(?,?,?,?,?)',[$a,$e,hash('sha256',$card['token']),1,'guest-admit'])->fetchColumn(),true);gcheck('same QR admission path',$ad['admitted']===1&&$ad['remaining']===0);
 greject('different event scope denied','42501',fn()=>$guest(array_replace($base,['event'=>'99999999-9999-4999-8999-999999999999','key'=>str_repeat('d',32)])));
 gcheck('one audit for each complimentary grant',(int)query($admin,"SELECT count(*) FROM audit_events WHERE action='reservation.complimentary'")->fetchColumn()===2);
 greject('direct modification denied','42501',fn()=>$pdo->exec("UPDATE events_core.reservations SET category='free'"));
 $admin->exec("DELETE FROM role_permissions WHERE permission='reservations.complimentary'");greject('permission removed blocks even replay','42501',fn()=>$guest($base));
}finally{
 file_put_contents(__DIR__.'/guest-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001-015; exact runtime, guest hold, existing confirm/ticket/QR/report; synthetic only','checks'=>$gc,'all_pass'=>count($gc)===21&&!in_array(false,array_column($gc,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
 if(count($gc)!==21||in_array(false,array_column($gc,'passed'),true))exit(1);
}
