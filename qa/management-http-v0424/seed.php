<?php
declare(strict_types=1);
require __DIR__.'/test_registration_pdo.php';
foreach(['009_ticket_delivery_boundary.sql','010_event_management_boundary.sql'] as $name)$admin->exec(file_get_contents(__DIR__.'/'.$name));
$admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
foreach(['tickets.distribute','events.manage'] as $perm)query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,$perm]);
