<?php
declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');
require __DIR__.'/test_registration_pdo.php';
require __DIR__.'/../src/KeyringPreflight.php';
use SoknaEvents\{KeyringPreflight,TicketKeyring,Runtime,PgGateway};
$checks=[];
function precheck(string $name,bool $ok):void{global $checks;$checks[]=['name'=>$name,'passed'=>$ok];echo $name.' '.($ok?'PASS':'FAIL').PHP_EOL;if(!$ok)throw new RuntimeException($name);}
function prereject(string $name,callable $fn):void{try{$fn();}catch(RuntimeException){precheck($name,true);return;}precheck($name,false);}
try{
 $admin->exec(file_get_contents(__DIR__.'/009_ticket_delivery_boundary.sql'));
 $admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
 $admin->exec("UPDATE tickets SET status='revoked',revoked_at=now()");
 $entries=[['version'=>'preflight-v1','key'=>base64_encode(random_bytes(32))],['version'=>'preflight-v2','key'=>base64_encode(random_bytes(32))]];
 $ring1=new TicketKeyring([$entries[0]],'preflight-v1');$ring2=new TicketKeyring($entries,'preflight-v2');
 precheck('revoked tickets excluded from online preflight',KeyringPreflight::checkDatabase($admin,$ring1)===0);
 $dummy=password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);$rt=new Runtime(new PgGateway($pdo),$ring1->activeCrypto(),$dummy);$session=$rt->login('qa-staff','disposable-staff-only',1000);
 $held=$admin->query("SELECT id FROM reservations WHERE status='held' LIMIT 1")->fetchColumn();
 $rt->mutate($session,$session['csrf'],'confirm',['event'=>$e,'reservation'=>$held,'amount_irr'=>'100000','method'=>'cash','reference'=>null,'key'=>'preflight-confirm-1'],1000);
 precheck('single old active ticket verified',KeyringPreflight::checkDatabase($admin,$ring1)===1);
 $rt2=new Runtime(new PgGateway($pdo),$ring2->activeCrypto(),$dummy);
 $b['quantity']=1;$b['key']='preflight-hold-2';$h2=$rt2->mutate($session,$session['csrf'],'hold',$b,1000);
 $rt2->mutate($session,$session['csrf'],'confirm',['event'=>$e,'reservation'=>$h2['reservation_id'],'amount_irr'=>'100000','method'=>'cash','reference'=>null,'key'=>'preflight-confirm-2'],1000);
 $snapshot=fn()=> $admin->query("SELECT id,key_version,token_hash,token_ciphertext,status FROM tickets ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
 $before=$snapshot();
 precheck('both real active ticket versions verified',KeyringPreflight::checkDatabase($admin,$ring2)===2);
 prereject('missing old key rejected',fn()=>KeyringPreflight::checkDatabase($admin,new TicketKeyring([$entries[1]],'preflight-v2')));
 prereject('same old version with wrong bytes rejected',fn()=>KeyringPreflight::checkDatabase($admin,new TicketKeyring([['version'=>'preflight-v1','key'=>base64_encode(random_bytes(32))],$entries[1]],'preflight-v2')));
 prereject('normal runtime role cannot read preflight rows',fn()=>KeyringPreflight::checkDatabase($pdo,$ring2));
 precheck('failed check closes transaction',!$pdo->inTransaction()&&!$admin->inTransaction());
 $admin->beginTransaction();prereject('existing transaction rejected',fn()=>KeyringPreflight::checkDatabase($admin,$ring2));$admin->rollBack();
 precheck('ticket rows unchanged and old configuration usable',$before===$snapshot()&&KeyringPreflight::checkDatabase($admin,$ring2)===2);
}finally{
 file_put_contents(__DIR__.'/preflight-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001-009; real PHP PDO and crypto; offline preflight only','checks'=>$checks,'all_pass'=>count($checks)===9&&!in_array(false,array_column($checks,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
 if(count($checks)!==9||in_array(false,array_column($checks,'passed'),true))exit(1);
}
