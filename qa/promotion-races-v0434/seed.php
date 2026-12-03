<?php
declare(strict_types=1);
require __DIR__.'/test_registration_pdo.php';
foreach(glob(__DIR__.'/0[01][0-9]*.sql') as $f)if((int)basename($f)>=9)$admin->exec(file_get_contents($f));
$admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
foreach(['tickets.distribute','events.manage','reservations.complimentary','reservations.discount','reports.read','reports.finance','reservations.cancel','payments.refund'] as $perm)query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,$perm]);
$other='99999999-9999-4999-8999-999999999999';
query($admin,"INSERT INTO users VALUES(?,'installation','qa-other',?,1,now())",[$other,password_hash('disposable-other-only',PASSWORD_ARGON2ID)]);
query($admin,'INSERT INTO user_roles VALUES(?,?)',[$other,$role]);
// Eight isolated scheduled synthetic events.
for($i=1;$i<=8;$i++){
 $capacity=$i<=2?5:($i<=6?1:4);
 $event=sprintf('88888888-8888-4888-8888-%012d',$i);$type=sprintf('33333333-3333-4333-8333-%012d',$i);
 query($admin,"INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,registration_to,admission_from,admission_to,capacity,status,registration_status,version) VALUES(?,'installation','QA race','QA venue','Asia/Tehran',now()+interval '1 hour',now()+interval '2 hours',now()+interval '1 hour',now()-interval '1 hour',now()+interval '2 hours',?,'scheduled','open',1)",[$event,$capacity]);
 foreach([$a,$other] as $actor)query($admin,'INSERT INTO event_access VALUES(?,?)',[$actor,$event]);
 query($admin,"INSERT INTO ticket_types(id,event_id,name,price_irr,enabled) VALUES(?,?,'QA',100000,1)",[$type,$event]);
 query($admin,"INSERT INTO event_public_content(event_id,slug,visibility,summary,publish_at,policy_revision,version) VALUES(?,?,'public','synthetic',now(),1,1)",[$event,'qa-race-'.$i]);
}
