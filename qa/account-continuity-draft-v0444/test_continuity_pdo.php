<?php
declare(strict_types=1);
// Run from a disposable fixture tree containing prior QA 001–023 (024 kept outside qa glob).
require __DIR__.'/account_seed.php';require __DIR__.'/../src/AccountLab.php';require __DIR__.'/../src/ContinuityLab.php';
use SoknaEvents\AccountLab\{AccountLab,ContinuityLab};
$checks=[];$pub=new PDO($dsn,'events_account_qa','disposable-account-only',$opts);$key=random_bytes(32);$otp=new AccountLab($pub,$key);$c=new ContinuityLab($pub,$key);
$mobile='09000000501';$legacy='09000000502';$n=AccountLab::nonce();$n2=AccountLab::nonce();$secret=ContinuityLab::newSecret();$other=ContinuityLab::newSecret();
function challenge($svc,$admin,$m,$n,$ip,$previous=null){if($previous!==null)query($admin,"UPDATE public_otp_lab SET issued_at=issued_at-interval '61 seconds',expires_at=expires_at-interval '61 seconds' WHERE id=?",[$previous]);$code='';$id=$svc->request($m,$ip,$n,function($m,$v)use(&$code){$code=$v;});if(!is_string($id))throw new RuntimeException('fixture OTP unavailable');return [$id,$code];}
try{
 [$old,$code]=challenge($otp,$admin,$legacy,$n2,'192.0.2.2');$l=$otp->login($old,$legacy,$n2,$code);test('legacy fixture session exists',is_array($l)&&$otp->session($l['token'],$n2)===$l['account']);
 $admin->exec(file_get_contents(__DIR__.'/../candidate/024_account_continuity_lab.sql'));
 $admin->exec('GRANT EXECUTE ON FUNCTION account_lab_login(uuid,text,text,text,text,text) TO events_account_qa');
 test('legacy session revoked',$otp->session($l['token'],$n2)===null);
 test('OTP-only entry removed',$admin->query("SELECT to_regprocedure('events_core.account_lab_login(uuid,text,text,text,text)') IS NULL")->fetchColumn()===true);
 [$x,$code]=challenge($otp,$admin,$legacy,$n2,'192.0.2.2',$old);
 test('legacy account cannot be silently enrolled',$c->login($x,$legacy,$n2,$code,$secret)===null);
 [$x,$code]=challenge($otp,$admin,$mobile,$n,'192.0.2.1');$a=$c->login($x,$mobile,$n,$code,$secret);
 test('new account with OTP plus proof',is_array($a)&&$otp->session($a['token'],$n)===$a['account']);
 test('only scoped tag stored',query($admin,'SELECT continuity_tag FROM public_account_lab WHERE id=?',[$a['account']])->fetchColumn()===ContinuityLab::tag($key,$secret,$mobile));
 test('replay blocked',$c->login($x,$mobile,$n,$code,$secret)===null);
 // New SIM owner in another browser: valid OTP, wrong independent proof.
 [$y,$code]=challenge($otp,$admin,$mobile,$n2,'192.0.2.2',$x);
 test('recycled number cannot inherit UUID',$c->login($y,$mobile,$n2,$code,$other)===null);
 test('wrong proof still consumes OTP',$c->login($y,$mobile,$n2,$code,$secret)===null);
 test('failed attempt does not revoke owner session',$otp->session($a['token'],$n)===$a['account']);
 [$z,$code]=challenge($otp,$admin,$mobile,$n2,'192.0.2.3',$y);
 $b=$c->login($z,$mobile,$n2,$code,$secret);test('correct independent proof restores same UUID',is_array($b)&&$b['account']===$a['account']);
 query($admin,'UPDATE public_account_lab SET enabled=false WHERE id=?',[$a['account']]);test('disabled account sessions denied',$otp->session($a['token'],$n)===null&&$otp->session($b['token'],$n2)===null);
 denied('public role cannot read continuity tag',fn()=>$pub->query('SELECT continuity_tag FROM events_core.public_account_lab'));
 denied('staff runtime cannot invoke new login',fn()=>$pdo->query('SELECT events_core.account_lab_login(NULL,NULL,NULL,NULL,NULL,NULL)'));
}finally{$pass=count($checks)===14&&!in_array(false,array_column($checks,'passed'),true);file_put_contents(__DIR__.'/continuity-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001–024 synthetic only','checks'=>$checks,'all_pass'=>$pass],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo count($checks)." checks\n";if(!$pass)throw new RuntimeException('continuity qualification incomplete');}
