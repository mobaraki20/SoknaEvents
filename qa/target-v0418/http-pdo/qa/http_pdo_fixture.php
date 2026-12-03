<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Bootstrap.php';
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('SOKNA_HTTP_PDO_QA')!=='YES')throw new RuntimeException('fixture only');
$c=\SoknaEvents\Bootstrap::config((string)getenv('SOKNA_HTTP_PDO_CONFIG'),__DIR__.'/../public');
if($c['dsn']!==getenv('SOKNA_PDO_DSN'))throw new RuntimeException('fixture database mismatch');
$pdo=new PDO($c['dsn'],'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$pdo->exec('SET ROLE events_owner; SET search_path=events_core,pg_catalog');
$cmd=$argv[1]??'';
if($cmd==='setup'){$pdo->exec(file_get_contents(__DIR__.'/../migrations/006_qr_boundary.sql'));$pdo->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");echo '{"ready":true}';exit;}
if($cmd==='disable'){$pdo->exec("UPDATE users SET enabled=0 WHERE username='qa-staff'");echo '{}';exit;}
$id=$argv[2]??'';if(!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$id))throw new RuntimeException('bad fixture ID');
if($cmd==='count'){$s=$pdo->prepare('SELECT admitted_count FROM reservations WHERE id=?');$s->execute([$id]);echo json_encode(['count'=>(int)$s->fetchColumn()],JSON_THROW_ON_ERROR);exit;}
if($cmd==='ticket'){$s=$pdo->prepare('SELECT t.token_ciphertext,t.token_hash,r.event_id FROM tickets t JOIN reservations r ON r.id=t.reservation_id WHERE r.id=?');$s->execute([$id]);$t=$s->fetch(PDO::FETCH_ASSOC);if(!$t)throw new RuntimeException('fixture ticket missing');$crypto=new \SoknaEvents\TicketCrypto(base64_decode($c['ticket_key'],true),$c['key_version']);$token=$crypto->decrypt($t['token_ciphertext'],$t['event_id'],$id);if(!hash_equals($t['token_hash'],hash('sha256',$token)))throw new RuntimeException('fixture hash mismatch');echo json_encode(['token'=>$token],JSON_THROW_ON_ERROR);exit;}
throw new RuntimeException('unknown fixture command');
