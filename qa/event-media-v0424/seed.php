<?php
declare(strict_types=1);
require __DIR__.'/test_registration_pdo.php';
foreach(['009_ticket_delivery_boundary.sql','010_event_management_boundary.sql','011_event_media_boundary.sql'] as $name)$admin->exec(file_get_contents(__DIR__.'/'.$name));
$admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
foreach(['tickets.distribute','events.manage'] as $perm)query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,$perm]);
$other='99999999-9999-4999-8999-999999999999';
query($admin,"INSERT INTO users VALUES(?,'installation','qa-other',?,1,now())",[$other,password_hash('disposable-other-only',PASSWORD_ARGON2ID)]);
query($admin,'INSERT INTO user_roles VALUES(?,?)',[$other,$role]);
