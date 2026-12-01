<?php
declare(strict_types=1);
// Run only through run_qr_pdo.sh; the unchanged 005 tests run before 006 in a disposable database.
require __DIR__.'/test_pdo.php';
require __DIR__.'/../src/Web.php';
$checks=[];
try {
 $admin->exec(file_get_contents(__DIR__.'/006_qr_boundary.sql'));test('006 applied after historical 005 tests',true);
 $admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
 $qr=new \SoknaEvents\PgQrGateway($pdo);$hash=$row['token_hash'];
 denied('direct UUID admission no longer granted',fn()=>query($pdo,'SELECT events_core.admit_group(?,?,?,?,?,?,?)',[$a,$e,$h['reservation_id'],$r['ticket_id'],1,'direct',str_repeat('a',64)]));
 $p=$qr->preview($a,$e,$hash);test('actual hash lookup partial',$p['status']==='partial'&&$p['remaining']===1);test('preview omits internal identifiers and ciphertext',!array_intersect(['reservation_id','ticket_id','token_ciphertext','token_hash','phone'],$keys=array_keys($p)));
 test('unknown hash rejected',$qr->preview($a,$e,str_repeat('0',64))===['status'=>'invalid']);
 denied('unauthorized event scan denied',fn()=>$qr->preview($a,'66666666-6666-4666-8666-666666666666',$hash));
 test('preview no mutation',(int)query($admin,'SELECT admitted_count FROM reservations WHERE id=?',[$h['reservation_id']])->fetchColumn()===1);
 $v=$qr->admit($a,$e,$hash,1,'qr-final');test('actual final QR admission',$v['remaining']===0);test('idempotent QR retry',$qr->admit($a,$e,$hash,1,'qr-final')===$v);test('used QR preview',$qr->preview($a,$e,$hash)['status']==='used');
 $rejected=false;try{$qr->admit($a,$e,$hash,1,'qr-new');}catch(PDOException $ex){$rejected=$ex->getCode()==='23514';}test('used QR rejected with new key',$rejected);
 $admin->exec("UPDATE users SET enabled=0 WHERE username='qa-staff'");denied('disabled actor preview denied',fn()=>$qr->preview($a,$e,$hash));
} finally {file_put_contents(__DIR__.'/qr-pdo-results.json',json_encode(['checks'=>$checks,'all_pass'=>count($checks)===12&&!in_array(false,array_column($checks,'passed'),true),'scope'=>'actual PostgreSQL candidate, restricted PDO'],JSON_PRETTY_PRINT));}
