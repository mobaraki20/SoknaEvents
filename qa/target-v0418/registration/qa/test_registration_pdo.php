<?php
declare(strict_types=1);
// Disposable PostgreSQL only. Use run_registration_pdo.sh, not a live database.
require __DIR__.'/test_pdo.php';require __DIR__.'/../src/Registration.php';
$checks=[];
try {
 foreach(glob(__DIR__.'/00[678]*.sql') as $f)$admin->exec(file_get_contents($f));test('008 installed after baseline',true);
 $admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");$reg=new \SoknaEvents\PgRegistrationReadGateway($pdo);$other='66666666-6666-4666-8666-666666666666';
 $list=$reg->registrationEvents($a);test('authorized event list',count($list)===1&&$list[0]['id']===$e);test('unknown actor empty',$reg->registrationEvents($other)===[]);
 $types=$reg->catalog($a,$e);test('price exact decimal string',count($types)===1&&$types[0]['price_irr']==='100000');denied('unauthorized event catalog',fn()=>$reg->catalog($a,$other));denied('unauthorized event page',fn()=>$reg->page($a,$other,null,20));
 $b['key']='hold-reg-page';$b['quantity']=1;$runtime->mutate($s,$s['csrf'],'hold',$b,1000);
 $p=$reg->page($a,$e,null,1);test('cursor limit first page',count($p['rows'])===1&&$p['next']===$p['rows'][0]['id']);$p2=$reg->page($a,$e,$p['next'],1);test('cursor next no duplicate',count($p2['rows'])===1&&$p2['next']===null&&$p2['rows'][0]['id']!==$p['rows'][0]['id']);
 $all=$reg->page($a,$e,null,20);test('two rows exact and no token or phone',count($all['rows'])===2&&array_reduce($all['rows'],fn($ok,$x)=>$ok&&count($x)===7&&!isset($x['phone'],$x['token_hash'],$x['token_ciphertext'])&&is_string($x['amount_irr']),true));
 $invalid=false;try{$reg->page($a,$e,null,51);}catch(PDOException $ex){$invalid=$ex->getCode()==='22023';}test('over limit denied',$invalid);denied('direct reservation table denied',fn()=>$pdo->query('SELECT * FROM events_core.reservations'));
 $admin->exec("UPDATE users SET enabled=0 WHERE username='qa-staff'");test('disabled list empty',$reg->registrationEvents($a)===[]);denied('disabled page denied',fn()=>$reg->page($a,$e,null,20));
} finally {file_put_contents(__DIR__.'/registration-pdo-results.json',json_encode(['checks'=>$checks,'all_pass'=>count($checks)===13&&!in_array(false,array_column($checks,'passed'),true),'scope'=>'actual disposable PostgreSQL candidate, NOT_RUN until evidence'],JSON_PRETTY_PRINT));}
