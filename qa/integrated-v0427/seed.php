<?php
declare(strict_types=1);
require __DIR__.'/test_registration_pdo.php';
foreach(glob(__DIR__.'/0[01][0-9]*.sql') as $f)if((int)basename($f)>=9)$admin->exec(file_get_contents($f));
$admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
foreach(['tickets.distribute','events.manage','reports.read','reports.finance','reservations.cancel','payments.refund'] as $perm)query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,$perm]);
$other='99999999-9999-4999-8999-999999999999';
query($admin,"INSERT INTO users VALUES(?,'installation','qa-other',?,1,now())",[$other,password_hash('disposable-other-only',PASSWORD_ARGON2ID)]);
query($admin,'INSERT INTO user_roles VALUES(?,?)',[$other,$role]);
query($admin,'INSERT INTO event_access VALUES(?,?)',[$other,$e]);
