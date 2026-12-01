<?php
declare(strict_types=1);
use SoknaEvents\{Runtime,PgGateway,TicketCrypto,TicketKeyring,TicketDelivery,PgTicketMaterialGateway};
ini_set('zend.exception_ignore_args','1');
umask(0077);
$phase=$argv[1]??'';$private=getenv('QA_PRIVATE');$evidence=getenv('QA_EVIDENCE');$dsn=getenv('SOKNA_PDO_DSN');
if(getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!in_array($phase,['source','target'],true)||!is_string($private)||!is_dir($private)||!is_string($evidence)||!is_dir($evidence)||!is_string($dsn)||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_ci$/D',$dsn))throw new RuntimeException('disposable only');
if($phase==='source'){require __DIR__.'/test_registration_pdo.php';}
else {require __DIR__.'/../src/Runtime.php';}
require __DIR__.'/../src/VersionedTicketDelivery.php';
$rotationChecks=[];
function rotationCheck(string $name,bool $ok):void{global $rotationChecks;$rotationChecks[]=['name'=>$name,'passed'=>$ok];echo $name.' '.($ok?'PASS':'FAIL').PHP_EOL;if(!$ok)throw new RuntimeException($name);}
function rotationReject(string $name,callable $fn):void{try{$fn();}catch(RuntimeException $ex){rotationCheck($name,true);return;}rotationCheck($name,false);}
function scalar(PDO $db,string $sql,array $args):mixed{$stmt=$db->prepare($sql);$stmt->execute($args);return $stmt->fetchColumn();}
try{
 if($phase==='source'){
  $admin->exec(file_get_contents(__DIR__.'/009_ticket_delivery_boundary.sql'));
  $admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
  query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,'tickets.distribute']);
  $keys=[['version'=>'rotate-v1','key'=>base64_encode(random_bytes(32))],['version'=>'rotate-v2','key'=>base64_encode(random_bytes(32))]];
  $dummy=password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);$db=new PgGateway($pdo);$materials=new PgTicketMaterialGateway($pdo);
  $runtime1=new Runtime($db,(new TicketKeyring([$keys[0]],'rotate-v1'))->activeCrypto(),$dummy);
  $session=$runtime1->login('qa-staff','disposable-staff-only',1000);
  $rid=scalar($admin,"SELECT id FROM reservations WHERE status='held' LIMIT 1",[]);
  $body1=['event'=>$e,'reservation'=>$rid];
  $confirm1=['event'=>$e,'reservation'=>$rid,'amount_irr'=>'100000','method'=>'cash','reference'=>null,'key'=>'rotation-confirm-1'];
  $r1=$runtime1->mutate($session,$session['csrf'],'confirm',$confirm1,1000);
  rotationCheck('old confirmation stored version v1',scalar($admin,'SELECT key_version FROM tickets WHERE id=?',[$r1['ticket_id']])==='rotate-v1');
  $legacy=new TicketDelivery($materials,new TicketCrypto(base64_decode($keys[0]['key'],true),'rotate-v1'),'rotate-v1');
  $prior=$legacy->retrieve($a,$body1);$hash1=hash('sha256',$prior['token']);
  rotationCheck('legacy old token matches database',scalar($admin,'SELECT token_hash FROM tickets WHERE id=?',[$r1['ticket_id']])===$hash1);
  $ring=new TicketKeyring($keys,'rotate-v2');$delivery=new TicketDelivery($materials,$ring);$runtime2=new Runtime($db,$ring->activeCrypto(),$dummy);
  rotationCheck('old token exact after rotation',$delivery->retrieve($a,$body1)===$prior);
  rotationCheck('confirm retry across rotation preserves ticket',$runtime2->mutate($session,$session['csrf'],'confirm',$confirm1,1000)===$r1);
  $b['quantity']=1;$b['key']='rotation-hold-2';$h2=$runtime2->mutate($session,$session['csrf'],'hold',$b,1000);
  $body2=['event'=>$e,'reservation'=>$h2['reservation_id']];
  $r2=$runtime2->mutate($session,$session['csrf'],'confirm',['event'=>$e,'reservation'=>$h2['reservation_id'],'amount_irr'=>'100000','method'=>'cash','reference'=>null,'key'=>'rotation-confirm-2'],1000);
  rotationCheck('new confirmation stored version v2',scalar($admin,'SELECT key_version FROM tickets WHERE id=?',[$r2['ticket_id']])==='rotate-v2');
  $new=$delivery->retrieve($a,$body2);$hash2=hash('sha256',$new['token']);
  rotationCheck('new token distinct and matches database',$hash2!==$hash1&&scalar($admin,'SELECT token_hash FROM tickets WHERE id=?',[$r2['ticket_id']])===$hash2);
  rotationCheck('no reissue on old retry or retrieval',(int)scalar($admin,'SELECT count(*) FROM tickets WHERE reservation_id=?',[$rid])===1);
  rotationReject('missing old key fails closed',fn()=>(new TicketDelivery($materials,new TicketKeyring([$keys[1]],'rotate-v2')))->retrieve($a,$body1));
  $wrap=random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);$nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
  file_put_contents($private.'/key-envelope',$nonce.sodium_crypto_secretbox(json_encode($keys,JSON_THROW_ON_ERROR),$nonce,$wrap));
  file_put_contents($private.'/independent-wrap',$wrap);
  file_put_contents($private.'/expected.json',json_encode(['actor'=>$a,'event'=>$e,'body1'=>$body1,'body2'=>$body2,'hash1'=>$hash1,'hash2'=>$hash2,'id1'=>$r1['ticket_id'],'id2'=>$r2['ticket_id']],JSON_THROW_ON_ERROR));
  rotationCheck('separate synthetic escrow created',is_file($private.'/key-envelope')&&is_file($private.'/independent-wrap')&&(fileperms($private.'/key-envelope')&0777)===0600&&(fileperms($private.'/independent-wrap')&0777)===0600);
 }else{
  $expected=json_decode(file_get_contents($private.'/expected.json'),true,16,JSON_THROW_ON_ERROR);
  $wrap=file_get_contents($private.'/independent-wrap');$envelope=file_get_contents($private.'/key-envelope');$nonce=substr($envelope,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);$cipher=substr($envelope,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
  rotationCheck('wrong escrow wrapping key rejected',sodium_crypto_secretbox_open($cipher,$nonce,random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES))===false);
  $plain=sodium_crypto_secretbox_open($cipher,$nonce,$wrap);rotationCheck('synthetic escrow authenticated independently',is_string($plain));
  $ring=new TicketKeyring(json_decode($plain,true,16,JSON_THROW_ON_ERROR),'rotate-v2');
  $pdo=new PDO($dsn,'events_runtime','disposable-runtime-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
  rotationCheck('restored runtime role login',scalar($pdo,'SELECT current_user',[])==='events_runtime');
  $materials=new PgTicketMaterialGateway($pdo);$delivery=new TicketDelivery($materials,$ring);
  foreach([1,2] as $i){
   $ticket=$delivery->retrieve($expected['actor'],$expected['body'.$i]);$hash=hash('sha256',$ticket['token']);
   rotationCheck('restored exact pre-backup token v'.$i,$hash===$expected['hash'.$i]);
   $material=$materials->material($expected['actor'],$expected['event'],$expected['body'.$i]['reservation']);
   rotationCheck('restored version and stored digest v'.$i,$material['key_version']==='rotate-v'.$i&&$material['token_hash']===$hash);
   $preview=json_decode(scalar($pdo,'SELECT events_core.runtime_qr_preview(?,?,?)',[$expected['actor'],$expected['event'],$hash]),true,16,JSON_THROW_ON_ERROR);
   rotationCheck('restored QR preview valid v'.$i,$preview['status']==='valid'&&$preview['remaining']===1);
  }
  $failed=false;try{$pdo->query('SELECT * FROM events_core.tickets');}catch(PDOException $ex){$failed=$ex->getCode()==='42501';}
  rotationCheck('restored runtime direct ticket read denied',$failed);
  rotationReject('restored unknown historical key unavailable',fn()=>(new TicketDelivery($materials,new TicketKeyring([['version'=>'rotate-v2','key'=>base64_encode(random_bytes(32))]],'rotate-v2')))->retrieve($expected['actor'],$expected['body1']));
 }
}finally{
 $expectedCount=$phase==='source'?9:11;
 $result=['scope'=>'synthetic only, real PDO, source/target separate PostgreSQL clusters and PHP processes; test escrow on same runner, not production vault','phase'=>$phase,'checks'=>$rotationChecks,'all_pass'=>count($rotationChecks)===$expectedCount&&!in_array(false,array_column($rotationChecks,'passed'),true)];
 file_put_contents($evidence.'/rotation-'.$phase.'-results.json',json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL);
 if(!$result['all_pass'])throw new RuntimeException('incomplete rotation qualification');
}
