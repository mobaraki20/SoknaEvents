<?php
declare(strict_types=1);
require __DIR__.'/TransactionCore.php';
use SoknaEvents\SharedHost\TransactionCore;
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES')throw new RuntimeException('CI only');
$port=getenv('DB_PORT');$root=$argv[1]??'';if(!ctype_digit($port)||realpath($root)!==$root||!is_dir($root))throw new RuntimeException('invalid QA config');
$dsn='mysql:host=127.0.0.1;port='.$port.';dbname=sokna_shared_qa;charset=utf8mb4';$p=new PDO($dsn,'events_qa','disposable-ci-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if((int)$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()")->fetchColumn()!==0)throw new RuntimeException('database not empty');
$sql=preg_replace('/^--.*$/m','',file_get_contents(__DIR__.'/schema.sql'));foreach(explode(';',$sql) as $s)if(trim($s)!=='')$p->exec(trim($s));
$g=new TransactionCore($p);
function q(PDO $p,string $s,array $b=[]):void{$p->prepare($s)->execute($b);}
function id(int $n):string{return sprintf('00000000-0000-4000-8000-%012d',$n);}
$p->exec("INSERT INTO organizations VALUES('installation','QA','Asia/Tehran')");
$p->exec("INSERT INTO iam_mutex VALUES('installation')");
q($p,"INSERT INTO roles VALUES(?,'qa-manager')",[id(1)]);
foreach(['events.manage','reservations.write','reservations.confirm','reservations.cancel','payments.manual','payments.refund','tickets.distribute','admission.confirm:event','reservations.complimentary','reservations.discount','reports.read','reports.finance','iam.manage','brand.manage'] as $perm)q($p,'INSERT INTO role_permissions VALUES(?,?)',[id(1),$perm]);
foreach([[2,'stage-admission',['admission.confirm:event']],[3,'stage-report-reader',['reports.read']],[4,'stage-registration',['payments.manual','reservations.confirm','reservations.write','tickets.distribute']]] as [$i,$name,$permissions]){q($p,'INSERT INTO roles VALUES(?,?)',[id($i),$name]);foreach($permissions as $perm)q($p,'INSERT INTO role_permissions VALUES(?,?)',[id($i),$perm]);}
$manager=bin2hex(random_bytes(18));$viewer=bin2hex(random_bytes(18));
foreach([[11,'qa-manager',$manager,1],[12,'qa-viewer',$viewer,3]] as [$i,$name,$pass,$role]){q($p,"INSERT INTO users VALUES(?,'installation',?,?,1,1,UTC_TIMESTAMP(6))",[id($i),$name,password_hash($pass,PASSWORD_ARGON2ID)]);q($p,'INSERT INTO user_roles VALUES(?,?)',[id($i),id($role)]);}
q($p,"INSERT INTO brand_profiles(id,org_id,revision,display_name,product_name,profile_json,created_at) VALUES(?,'installation',1,'QA Sekna','Events','{}',UTC_TIMESTAMP(6))",[id(21)]);
q($p,"INSERT INTO active_brands VALUES('installation',?)",[id(21)]);
$start=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->modify('+1 day')->format('Y-m-d\TH:i');$end=(new DateTimeImmutable($start,new DateTimeZone('Asia/Tehran')))->modify('+2 hours')->format('Y-m-d\TH:i');
$g->saveEvent(id(11),'1',['id'=>id(31),'version'=>0,'title'=>'QA Workshop','venue'=>'QA Cafe','starts_at'=>$start,'ends_at'=>$end,'capacity'=>12,'slug'=>'qa-workshop','summary'=>'Synthetic data','price_irr'=>'125000']);
$g->eventAction(id(11),'1',id(31),1,'schedule');$g->eventAction(id(11),'1',id(31),2,'open');$g->eventAction(id(11),'1',id(31),3,'publish');
q($p,'UPDATE events SET admission_from=UTC_TIMESTAMP(6)-INTERVAL 1 HOUR,admission_to=UTC_TIMESTAMP(6)+INTERVAL 1 HOUR WHERE id=?',[id(31)]);
q($p,'INSERT INTO event_access VALUES(?,?)',[id(12),id(31)]);
// Public identity is provisioned only in this isolated web fixture.
require __DIR__.'/../public-identity/FileOtpStore.php';
q($p,"INSERT INTO users VALUES(?,'installation',?,?,0,1,UTC_TIMESTAMP(6))",[TransactionCore::PUBLIC_AUDIT_ACTOR,TransactionCore::PUBLIC_AUDIT_NAME,password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID)]);
foreach(['root','sub'] as $tag){$d=$root.'/'.$tag.'-customer';mkdir($d,0700);mkdir($d.'/sessions',0700);mkdir($d.'/otp',0700);file_put_contents($d.'/key',random_bytes(32));chmod($d.'/key',0600);(new \SoknaEvents\OtpLab\FileOtpStore($d.'/otp'))->initialize();}
$secret=base64_encode(random_bytes(32));$ring=[['version'=>'qa1','key'=>base64_encode(random_bytes(32))]];
foreach(['root'=>'','sub'=>'/events-test'] as $tag=>$prefix){
 foreach(['sessions','media'] as $dir)if(!is_dir($root.'/'.$tag.'-'.$dir))mkdir($root.'/'.$tag.'-'.$dir,0700);
 $cfg=['qa_only'=>true,'dsn'=>$dsn,'user'=>'events_qa','password'=>'disposable-ci-only','origin'=>'https://localhost:8443','prefix'=>$prefix,'session'=>$root.'/'.$tag.'-sessions','media'=>$root.'/'.$tag.'-media','dummy'=>password_hash(bin2hex(random_bytes(18)),PASSWORD_ARGON2ID),'rate'=>$secret,'keys'=>$ring];
 file_put_contents($root.'/'.$tag.'.json',json_encode($cfg,JSON_THROW_ON_ERROR));chmod($root.'/'.$tag.'.json',0600);
}
file_put_contents($root.'/browser.json',json_encode(['manager'=>$manager,'viewer'=>$viewer,'event'=>id(31),'type'=>$g->tariffList(id(11),'1',id(31))['tariffs'][0]['id']],JSON_THROW_ON_ERROR));chmod($root.'/browser.json',0600);
