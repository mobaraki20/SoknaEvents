<?php
declare(strict_types=1);
require __DIR__.'/account_seed.php';require __DIR__.'/../src/AccountLab.php';
use SoknaEvents\AccountLab\AccountLab;
$checks=[];
$pub=new PDO($dsn,'events_account_qa','disposable-account-only',$opts);$key=random_bytes(32);$svc=new AccountLab($pub,$key);$n=AccountLab::nonce();$n2=AccountLab::nonce();$n3=AccountLab::nonce();$m='09000000111';$m2='09000000112';$code='';$sink=function($m,$c)use(&$code){$code=$c;};
try{
 test('isolated DB identity',$pub->query('SELECT current_user')->fetchColumn()==='events_account_qa');
 denied('public role cannot read staff users',fn()=>$pub->query('SELECT * FROM events_core.users'));
 denied('public role cannot read legacy reservations',fn()=>$pub->query('SELECT * FROM events_core.reservations'));
 denied('public role cannot read tickets',fn()=>$pub->query('SELECT * FROM events_core.tickets'));
 denied('public role cannot read account hashes',fn()=>$pub->query('SELECT * FROM events_core.public_account_lab'));
 denied('public role cannot write sessions',fn()=>$pub->exec('UPDATE events_core.public_session_lab SET revoked_at=now()'));
 denied('public role cannot consume OTP separately',fn()=>$pub->query("SELECT events_core.otp_lab_consume(NULL,NULL,NULL,NULL)"));
 denied('public role cannot use staff hold',fn()=>$pub->query("SELECT events_core.require_event_permission(NULL,NULL,NULL)"));
 denied('staff cannot invoke account login',fn()=>$pdo->query('SELECT events_core.account_lab_login(NULL,NULL,NULL,NULL,NULL)'));
 denied('staff cannot read account table',fn()=>$pdo->query('SELECT * FROM events_core.public_account_lab'));
 $id=$svc->request($m,'192.0.2.1',$n,$sink);test('issued challenge without account',is_string($id)&&(int)$admin->query('SELECT count(*) FROM public_account_lab')->fetchColumn()===0);
 test('wrong browser cannot create account',$svc->login($id,$m,$n2,$code)===null);
 test('wrong code cannot create account',$svc->login($id,$m,$n,$code==='000000'?'111111':'000000')===null);
 $login=$svc->login($id,$m,$n,$code);test('valid OTP issues account and session',is_array($login)&&strlen($login['token'])===64);
 test('OTP replay denied',$svc->login($id,$m,$n,$code)===null);
 test('session resolves only matching browser',$svc->session($login['token'],$n)===$login['account']&&$svc->session($login['token'],$n2)===null);
 test('tampered session denied',$svc->session(AccountLab::nonce(),$n)===null);
 $row=query($admin,'SELECT token_hash,extract(epoch FROM expires_at-issued_at)::integer ttl FROM public_session_lab WHERE account_id=?',[$login['account']])->fetch(PDO::FETCH_ASSOC);
 test('only token digest persisted and twelve hour expiry',$row['token_hash']===hash('sha256',$login['token'])&&$row['token_hash']!==$login['token']&&(int)$row['ttl']===43200);
 query($admin,"UPDATE public_otp_lab SET issued_at=issued_at-interval '61 seconds',expires_at=expires_at-interval '61 seconds' WHERE id=?",[$id]);
 $id2=$svc->request('+989000000111','192.0.2.2',$n2,$sink);$l2=$svc->login($id2,'+989000000111',$n2,$code);
 test('same verified number stable UUID separate session',is_array($l2)&&$l2['account']===$login['account']&&$l2['token']!==$login['token']);
 $id3=$svc->request($m2,'192.0.2.3',$n3,$sink);$l3=$svc->login($id3,$m2,$n3,$code);test('other number independent UUID',$l3['account']!==$login['account']);
 $svc->logout($login['token'],$n2);test('wrong browser cannot revoke session',$svc->session($login['token'],$n)===$login['account']);
 $svc->logout($login['token'],$n);test('logout revokes only matching session',$svc->session($login['token'],$n)===null&&$svc->session($l2['token'],$n2)===$l2['account']);
 query($admin,"UPDATE public_session_lab SET issued_at=issued_at-interval '13 hours',expires_at=expires_at-interval '13 hours' WHERE token_hash=?",[hash('sha256',$l2['token'])]);test('expired session denied',$svc->session($l2['token'],$n2)===null);
 query($admin,'UPDATE public_account_lab SET enabled=false WHERE id=?',[$l3['account']]);test('disabled account session denied',$svc->session($l3['token'],$n3)===null);
 query($admin,"UPDATE public_otp_lab SET issued_at=issued_at-interval '61 seconds',expires_at=expires_at-interval '61 seconds' WHERE id=?",[$id3]);$x=$svc->request($m2,'192.0.2.3',$n3,$sink);test('disabled account not reenabled by OTP',$svc->login($x,$m2,$n3,$code)===null);
 // Force session insert collision: OTP consumption and account creation must roll back.
 $x=$svc->request('09000000113','192.0.2.4',$n,$sink);$c=$code;
 $tag=fn($p,$v)=>hash_hmac('sha256','sokna-otp-lab-v1|'.$p.'|'.$v,$key);$ph=$tag('phone','+989000000113');$bt=$tag('browser',$n);$v=$tag('code',$x.'|'.$ph.'|'.$bt.'|'.$c);
 $collision=false;try{query($pub,'SELECT events_core.account_lab_login(?,?,?,?,?)',[$x,$ph,$bt,$v,hash('sha256',$login['token'])]);}catch(PDOException $ex){$collision=$ex->getCode()==='23505';}
 test('failed session insert rolls back consumption and account',$collision&&query($admin,'SELECT consumed_at IS NULL FROM public_otp_lab WHERE id=?',[$x])->fetchColumn()===true&&(int)query($admin,'SELECT count(*) FROM public_account_lab WHERE phone_tag=?',[$ph])->fetchColumn()===0);
 test('rolled back OTP can login once',$svc->login($x,'09000000113',$n,$c)!==null);
 // Real two-connection contention on exact login boundary.
 $x=$svc->request('09000000114','192.0.2.5',$n,$sink);$ph=$tag('phone','+989000000114');$v=$tag('code',$x.'|'.$ph.'|'.$bt.'|'.$code);
 $gate=new PDO($dsn,'qa','disposable-test-only',$opts);$monitor=new PDO($dsn,'qa','disposable-test-only',$opts);$procs=[];$tokens=[hash('sha256',AccountLab::nonce()),hash('sha256',AccountLab::nonce())];
 $worker='\$p=new PDO(getenv("SOKNA_PDO_DSN"),"events_account_qa","disposable-account-only",[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);\$s=\$p->prepare("SELECT events_core.account_lab_login(?,?,?,?,?)");\$s->execute(json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR));echo json_encode(\$s->fetchColumn());';$worker=str_replace('\\$','$',$worker);
 $gate->beginTransaction();$gate->query('SELECT pg_advisory_xact_lock(724012,20)');
 try{foreach($tokens as $i=>$tok){$p=proc_open([PHP_BINARY,'-r',$worker],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($p))throw new RuntimeException('worker failed');fwrite($pipes[0],json_encode([$x,$ph,$bt,$v,$tok],JSON_THROW_ON_ERROR));fclose($pipes[0]);$procs[]=[$p,$pipes];$until=microtime(true)+6;do{$w=(int)$monitor->query("SELECT count(DISTINCT pid) FROM pg_stat_activity WHERE usename='events_account_qa' AND wait_event_type='Lock' AND cardinality(pg_blocking_pids(pid))>0 AND query LIKE 'SELECT events_core.account_lab_login(%'")->fetchColumn();if($w===$i+1)break;usleep(25000);}while(microtime(true)<$until);test('login distinct lock waiters '.($i+1),$w===$i+1);}$gate->commit();$result=[];foreach($procs as [$p,$pipes]){$result[]=json_decode(stream_get_contents($pipes[1]),true,8,JSON_THROW_ON_ERROR);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($p)!==0)throw new RuntimeException('worker failed');}$procs=[];test('concurrent OTP creates exactly one session',count(array_filter($result,'is_string'))===1&&(int)query($admin,'SELECT count(*) FROM public_session_lab WHERE token_hash IN (?,?)',$tokens)->fetchColumn()===1);}finally{if($gate->inTransaction())$gate->rollBack();foreach($procs as [$p,$pipes]){if(is_resource($p))proc_terminate($p);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($p))proc_close($p);}}
 $id4=$svc->request('09000000115','192.0.2.6',$n,$sink);$l4=$svc->login($id4,'09000000115',$n,$code);test('new login revokes previous browser session',is_array($l4)&&$svc->session($l4['token'],$n)===$l4['account']&&$svc->session($login['token'],$n)===null&&(int)query($admin,'SELECT count(*) FROM public_session_lab WHERE browser_tag=? AND revoked_at IS NULL',[$bt])->fetchColumn()===1);
 test('legacy ticket preserved',(int)query($admin,"SELECT count(*) FROM tickets WHERE id=? AND status='active'",[$r['ticket_id']])->fetchColumn()===1);
}finally{file_put_contents(__DIR__.'/account-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001–021 labs, fake sink only','checks'=>$checks,'all_pass'=>!in_array(false,array_column($checks,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo count($checks)." checks\n";}
