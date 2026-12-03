<?php
declare(strict_types=1);
require __DIR__.'/test_registration_pdo.php';
foreach(glob(__DIR__.'/0[01][0-9]*.sql') as $f)if((int)basename($f)>=9)$admin->exec(file_get_contents($f));
$admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
foreach(['events.manage','reservations.discount','reservations.complimentary','reports.read','reports.finance','reservations.cancel','payments.refund'] as $perm)query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,$perm]);
query($admin,"UPDATE events SET status='scheduled',capacity=30 WHERE id=?",[$e]);
