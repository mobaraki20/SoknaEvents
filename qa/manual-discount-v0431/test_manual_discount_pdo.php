<?php
declare(strict_types=1);
require __DIR__.'/test_registration_pdo.php';
require __DIR__.'/../src/EventReport.php';
require __DIR__.'/../src/ReservationAdjustment.php';
use SoknaEvents\{EventReport,PgEventReportGateway,ReservationAdjustment,PgReservationAdjustmentGateway};
$dc=[];
function dc(string $name,bool $ok):void{global $dc;$dc[]=['name'=>$name,'passed'=>$ok];echo $name.' '.($ok?'PASS':'FAIL').PHP_EOL;if(!$ok)throw new RuntimeException($name);}
function dr(string $name,string $state,callable $fn):void{try{$fn();}catch(PDOException $ex){dc($name,$ex->getCode()===$state);return;}dc($name,false);}
try{
 foreach(glob(__DIR__.'/0[01][0-9]*.sql') as $f)if((int)basename($f)>=9)$admin->exec(file_get_contents($f));
 $admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
 foreach(['reports.read','reports.finance','reservations.cancel','payments.refund'] as $perm)query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,$perm]);
 $base=['event'=>$e,'type'=>$t,'first'=>'QA','last'=>'Discount','phone'=>null,'source'=>'in_person','quantity'=>1,'key'=>str_repeat('a',32),'kind'=>'percent','value'=>'15','reason'=>'synthetic discount'];
 $hold=fn($v)=>$runtime->mutate($s,$s['csrf'],'discount_hold',$v,1000);
 $confirm=fn($id,$key,$amount)=>$runtime->mutate($s,$s['csrf'],'confirm',['event'=>$e,'reservation'=>$id,'amount_irr'=>$amount,'method'=>'cash','reference'=>null,'key'=>$key],1000);
 $report=fn()=>(new EventReport(new PgEventReportGateway($pdo)))->request($a,'summary',['event'=>$e]);
 dc('unprivileged catalog hides option',$reg->catalog($a,$e)[0]['discount_allowed']===false);
 dr('no discount permission','42501',fn()=>$hold($base));
 query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,'reservations.discount']);
 dc('authorized catalog offers discount',$reg->catalog($a,$e)[0]['discount_allowed']===true);
 $v=$hold($base);$id=$v['reservation_id'];dc('15 percent paid hold exact',$v['amount_irr']==='85000'&&$v['gross_irr']==='100000'&&$v['discount_irr']==='15000'&&$v['quantity']===1&&$report()['available']===1);
 dc('same request replay exact',$hold($base)===$v);
 dr('changed value same key rejected','23514',fn()=>$hold(array_replace($base,['value'=>'20'])));
 dr('ordinary hold cannot reuse discount key','23514',fn()=>$runtime->mutate($s,$s['csrf'],'hold',array_replace($b,['quantity'=>1,'key'=>$base['key']]),1000));
 $row=array_values(array_filter($reg->page($a,$e,null,20)['rows'],fn($x)=>$x['id']===$id))[0];
 dc('snapshot and scoped reason retained',$row['category']==='paid'&&$row['manual_discount_reason']===$base['reason']&&$row['discount_irr']==='15000'&&$row['amount_irr']==='85000');
 dc('original unit price retained',(int)query($admin,'SELECT count(*) FROM reservation_items WHERE reservation_id=? AND unit_price_irr=100000 AND discount_irr=15000 AND line_total_irr=85000',[$id])->fetchColumn()===1);
 dr('gross price confirmation rejected','23514',fn()=>$confirm($id,'wrong-amount','100000'));
 dc('net payment confirmation exact',$confirm($id,'discount-confirm-1','85000')['amount_irr']==='85000');
 $fixed=array_replace($base,['kind'=>'fixed','value'=>'20001','key'=>str_repeat('b',32)]);
 dr('zero balance not allowed in paid discount','23514',fn()=>$hold(array_replace($fixed,['value'=>'100000'])));
 dc('failed discount rolled back seat and audit',$report()['available']===1&&(int)query($admin,"SELECT count(*) FROM audit_events WHERE action='reservation.manual_discount'")->fetchColumn()===1);
 $f=$hold($fixed);$fid=$f['reservation_id'];dc('fixed exact rial discount',$f['amount_irr']==='79999'&&$f['discount_irr']==='20001'&&$report()['available']===0);
 dr('capacity limit still enforced','23514',fn()=>$hold(array_replace($fixed,['key'=>str_repeat('c',32)])));
 $confirm($fid,'discount-confirm-2','79999');$r=$report();
 dc('financial report reflects discounted receipts',$r['confirmed_people']===4&&$r['held_people']===1&&$r['finance']['sales_irr']==='364999'&&$r['finance']['net_irr']==='364999');
 query($admin,'UPDATE ticket_types SET price_irr=120000 WHERE id=?',[$t]);
 dc('price change preserves hold and confirmed amounts',$hold($base)===$v&&(string)query($admin,'SELECT line_total_irr FROM reservation_items WHERE reservation_id=?',[$fid])->fetchColumn()==='79999');
 $adj=new ReservationAdjustment(new PgReservationAdjustmentGateway($pdo));$d=$adj->request($a,'detail',['event'=>$e,'reservation'=>$fid]);
 $adj->request($a,'change',['event'=>$e,'reservation'=>$fid,'version'=>$d['version'],'operation'=>'cancel','reason'=>'synthetic cancellation','key'=>str_repeat('d',32)]);
 $d=$adj->request($a,'detail',['event'=>$e,'reservation'=>$fid]);dc('refund ceiling is actual discounted receipt',$d['finance']['remaining_irr']==='79999');
 dr('gross refund denied','23514',fn()=>$adj->request($a,'change',['event'=>$e,'reservation'=>$fid,'version'=>$d['version'],'operation'=>'refund','amount_irr'=>'100000','method'=>'cash','reason'=>'synthetic refund','key'=>str_repeat('e',32)]));
 $adj->request($a,'change',['event'=>$e,'reservation'=>$fid,'version'=>$d['version'],'operation'=>'refund','amount_irr'=>'79999','method'=>'cash','reason'=>'synthetic refund','key'=>str_repeat('f',32)]);
 dc('net refunded and ledger reconciles',$report()['finance']['net_irr']==='285000'&&$report()['finance']['refunds_irr']==='79999');
 dr('direct item update denied','42501',fn()=>$pdo->exec('UPDATE events_core.reservation_items SET discount_irr=0'));
 $admin->exec("DELETE FROM role_permissions WHERE permission='reservations.discount'");
 dr('permission revocation blocks replay','42501',fn()=>$hold($base));
}finally{
 file_put_contents(__DIR__.'/manual-discount-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001-016, actual PHP/PDO; manual discount only','checks'=>$dc,'all_pass'=>count($dc)===22&&!in_array(false,array_column($dc,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
 if(count($dc)!==22||in_array(false,array_column($dc,'passed'),true))exit(1);
}
