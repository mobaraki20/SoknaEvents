<?php
declare(strict_types=1);
// Disposable DB only; run_ticket_pdo.sh isolates previous unchanged runners.
require __DIR__.'/test_registration_pdo.php';require __DIR__.'/../src/TicketDelivery.php';
$checks=[];
function rejected(string $n,callable $fn):void{try{$fn();}catch(PDOException $ex){test($n,$ex->getCode()==='23514');return;}test($n,false);}
try {
 $admin->exec(file_get_contents(__DIR__.'/009_ticket_delivery_boundary.sql'));test('009 installed after baseline',true);
 $admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
 $gateway=new \SoknaEvents\PgTicketMaterialGateway($pdo);$delivery=new \SoknaEvents\TicketDelivery($gateway,$crypto,'qa-v1');$body=['event'=>$e,'reservation'=>$h['reservation_id']];
 denied('distribution permission required',fn()=>$delivery->retrieve($a,$body));
 query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,'tickets.distribute']);
 denied('direct ticket table denied',fn()=>$pdo->query('SELECT * FROM events_core.tickets'));
 denied('direct audit table denied',fn()=>$pdo->query('SELECT * FROM events_core.audit_events'));
 $before=query($admin,'SELECT count(*) FROM tickets')->fetchColumn();$original=query($admin,'SELECT token_hash,token_ciphertext FROM tickets WHERE id=?',[$r['ticket_id']])->fetch(PDO::FETCH_ASSOC);
 $v=$delivery->retrieve($a,$body);test('authorized actual token matches stored ticket',hash('sha256',$v['token'])===$original['token_hash']&&$v['token']===$crypto->decrypt($original['token_ciphertext'],$e,$h['reservation_id']));
 test('display snapshot quantity and brand',$v['display']['quantity']===2&&$v['display']['brand']==='QA');
 test('same ticket on repeat',$delivery->retrieve($a,$body)===$v);
 test('no new ticket or delivery event',(int)query($admin,'SELECT count(*) FROM tickets')->fetchColumn()===(int)$before&&(int)query($admin,'SELECT count(*) FROM ticket_delivery_events')->fetchColumn()===0);
 denied('out of scope event denied',fn()=>$delivery->retrieve($a,['event'=>$other,'reservation'=>$h['reservation_id']]));
 $held=query($admin,"SELECT id FROM reservations WHERE status='held' LIMIT 1")->fetchColumn();rejected('held reservation denied',fn()=>$delivery->retrieve($a,['event'=>$e,'reservation'=>$held]));
 $audit=query($admin,"SELECT action,entity_id,safe_before_json,safe_after_json FROM audit_events WHERE action='ticket.material_requested'")->fetchAll(PDO::FETCH_ASSOC);test('audit records material only',count($audit)===2&&array_reduce($audit,fn($ok,$x)=>$ok&&$x['entity_id']===$r['ticket_id']&&$x['safe_before_json']===null&&$x['safe_after_json']===null,true));
 $admin->exec("UPDATE users SET enabled=0 WHERE username='qa-staff'");denied('disabled actor denied',fn()=>$delivery->retrieve($a,$body));$admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
 query($admin,"UPDATE tickets SET status='revoked',revoked_at=now() WHERE id=?",[$r['ticket_id']]);rejected('revoked ticket denied',fn()=>$delivery->retrieve($a,$body));
} finally {file_put_contents(__DIR__.'/ticket-pdo-results.json',json_encode(['checks'=>$checks,'all_pass'=>count($checks)===13&&!in_array(false,array_column($checks,'passed'),true),'scope'=>'actual disposable PostgreSQL candidate, NOT_RUN until evidence'],JSON_PRETTY_PRINT));}
