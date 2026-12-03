<?php
declare(strict_types=1);
// Run only via run_staff_pdo.sh in a fresh disposable PostgreSQL instance.
require __DIR__.'/test_pdo.php';require __DIR__.'/../src/Web.php';
$checks=[];
try {
 $admin->exec(file_get_contents(__DIR__.'/006_qr_boundary.sql'));$admin->exec(file_get_contents(__DIR__.'/007_staff_read_boundary.sql'));test('006 and 007 applied',true);
 $admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");$qr=new \SoknaEvents\PgQrGateway($pdo);$key=str_repeat('a',32);
 $list=$qr->events($a);test('scoped event list exact',count($list)===1&&$list[0]['id']===$e&&array_keys($list[0])!==[]);
 test('unknown actor empty list',$qr->events('66666666-6666-4666-8666-666666666666')===[]);
 denied('other event outcome forbidden',fn()=>$qr->outcome($a,'66666666-6666-4666-8666-666666666666',$key));
 test('missing outcome remains unknown',$qr->outcome($a,$e,$key)===['status'=>'unknown']);
 $qr->admit($a,$e,$row['token_hash'],1,$key);test('committed outcome verified',$qr->outcome($a,$e,$key)===['status'=>'committed']);
 test('different key unknown',$qr->outcome($a,$e,str_repeat('b',32))===['status'=>'unknown']);
 test('read does not mutate count',(int)query($admin,'SELECT admitted_count FROM reservations WHERE id=?',[$h['reservation_id']])->fetchColumn()===2);
 $admin->exec("UPDATE users SET enabled=0 WHERE username='qa-staff'");test('disabled list empty',$qr->events($a)===[]);denied('disabled outcome denied',fn()=>$qr->outcome($a,$e,$key));
} finally {file_put_contents(__DIR__.'/staff-pdo-results.json',json_encode(['checks'=>$checks,'all_pass'=>count($checks)===10&&!in_array(false,array_column($checks,'passed'),true),'scope'=>'actual PostgreSQL disposable candidate'],JSON_PRETTY_PRINT));}
