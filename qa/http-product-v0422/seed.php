<?php
declare(strict_types=1);
// Synthetic fixture only, unchanged 001-008 runner plus 009.
require __DIR__.'/test_registration_pdo.php';
$admin->exec(file_get_contents(__DIR__.'/009_ticket_delivery_boundary.sql'));
$admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,'tickets.distribute']);
echo "Fixture ready\n";
