<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES')exit(2);
$dsn=(string)getenv('SOKNA_PDO_DSN');if(!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_iam_ci$/D',$dsn))exit(2);
require_once __DIR__.'/../deployment/staging/PrivateStage.php';require_once __DIR__.'/../src/StaffAdmin.php';
use SoknaEvents\{Bootstrap,PrivateStage,PgGateway,Runtime,StaffAdmin,PgStaffAdminGateway};
$admin=new PDO($dsn,'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($admin->query('SELECT current_database()')->fetchColumn()!=='sokna_events_stage_iam_ci')exit(2);
$root=sys_get_temp_dir().'/sokna-iam-'.bin2hex(random_bytes(8));mkdir($root,0700);foreach(['media','sessions'] as $d)mkdir($root.'/'.$d,0700);
$pass=bin2hex(random_bytes(24));$input=$root.'.json';$data=['origin'=>'https://events-stage.example.invalid','stage_gate_user'=>'qa-gate','dsn'=>$dsn,'admin_user'=>'qa','admin_password'=>'disposable-test-only','staff_user'=>'qa-manager','staff_password'=>$pass,'private_dir'=>$root,'organization_name'=>'Synthetic staff'];
$checks=[];function check(string $n,bool $v):void{global $checks;$checks[]=['name'=>$n,'passed'=>$v];if(!$v)throw new RuntimeException($n);}function rejects(callable $f,?string $state=null):bool{try{$f();return false;}catch(PDOException $e){return $state===null||$e->getCode()===$state;}catch(RuntimeException){return $state===null;}}
function execArgs(PDO $p,string $s,array $a=[]):void{$p->prepare($s)->execute($a);}
$ok=false;
try{
 file_put_contents($input,json_encode($data,JSON_THROW_ON_ERROR));chmod($input,0600);
 $proc=proc_open([PHP_BINARY,__DIR__.'/../deployment/web-package/provision_stage.php','--provision-isolated-stage',$input],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($proc)!==0)throw new RuntimeException('fixture provision');
 $c=PrivateStage::config($root.'/config.json',realpath(__DIR__.'/../public'));$p=Bootstrap::connect($c);$db=new PgGateway($p);$runtime=new Runtime($db,Bootstrap::keyring($c)->activeCrypto(),$c['dummy_hash']);$actor=$runtime->login('qa-manager',$pass,time())['actor'];$service=new StaffAdmin(new PgStaffAdminGateway($p),$runtime);
 $admin->exec('SET ROLE events_owner; SET search_path=events_core,pg_catalog');$admin->exec((string)file_get_contents(__DIR__.'/../candidate/026_staff_admin.sql'));
 check('no automatic IAM permission grant',rejects(fn()=>$service->request($actor,'list',[],time()),'42501'));
 $admin->exec("INSERT INTO role_permissions SELECT id,'iam.manage' FROM roles WHERE name='stage-manager'");
 $e1='11111111-1111-4111-8111-111111111111';$e2='22222222-2222-4222-8222-222222222222';
 foreach([$e1,$e2] as $i=>$event)execArgs($admin,"INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,capacity,status,registration_status,version) VALUES(?,'installation',?,'QA','Asia/Tehran',now(),now()+interval '1 day',20,'draft','closed',1)",[$event,'Synthetic '.$i]);
 execArgs($admin,'INSERT INTO event_access VALUES(?,?)',[$actor,$e1]);
 $d=$service->request($actor,'list',[],time());$roles=array_column($d['roles'],'id','name');$adm=$roles['stage-admission'];$manager=$admin->query("SELECT id FROM roles WHERE name='stage-manager'")->fetchColumn();
 check('directory scope and three restricted roles',count($d['users'])===1&&count($roles)===3&&array_column($d['events'],'id')===[$e1]&&!$d['users'][0]['manageable']);
 check('no password hash returned',!str_contains(json_encode($d),'argon2')&&!str_contains(json_encode($d),'password'));
 $body=['manager_username'=>'qa-manager','manager_password'=>$pass,'username'=>'qa-staff','password'=>bin2hex(random_bytes(24)),'role'=>$adm,'events'=>[$e1]];
 check('wrong manager password refused',rejects(fn()=>$service->request($actor,'create',array_replace($body,['manager_password'=>'invalid']),time())));
 check('outside event scope refused',rejects(fn()=>$service->request($actor,'create',array_replace($body,['events'=>[$e2]]),time()),'42501'));
 check('manager role delegation refused',rejects(fn()=>$service->request($actor,'create',array_replace($body,['role'=>$manager]),time()),'42501'));
 check('duplicate scope refused',rejects(fn()=>$service->request($actor,'create',array_replace($body,['events'=>[$e1,$e1]]),time())));
 $new=$service->request($actor,'create',$body,time());$id=$new['id'];$session=$runtime->login('qa-staff',$body['password'],time());
 check('staff created and actual login',($new['enabled']??false)===true&&$session['actor']===$id&&$db->enabled($id));
 check('staff exact scope and permission',(int)$admin->query("SELECT count(*) FROM event_access WHERE user_id=".$admin->quote($id))->fetchColumn()===1&&$admin->query("SELECT rp.permission FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=".$admin->quote($id))->fetchColumn()==='admission.confirm:event');
 check('staff cannot list directory',rejects(fn()=>$service->request($id,'list',[],time()),'42501'));
 check('staff cannot use manager credentials for mutation',rejects(fn()=>$service->request($id,'create',$body,time())));
 check('duplicate username rejected',rejects(fn()=>$service->request($actor,'create',$body,time()),'23505'));
 check('self disable refused',rejects(fn()=>$service->request($actor,'disable',['manager_username'=>'qa-manager','manager_password'=>$pass,'target'=>$actor],time())));
 check('runtime direct tables and helpers denied',!(bool)$p->query("SELECT has_table_privilege(current_user,'events_core.users','SELECT,INSERT,UPDATE,DELETE') OR has_function_privilege(current_user,'events_core.iam_actor_org(uuid)','EXECUTE')")->fetchColumn());
 $disabled=$service->request($actor,'disable',['manager_username'=>'qa-manager','manager_password'=>$pass,'target'=>$id],time());
 check('disable blocks login and enabled probe',($disabled['enabled']??true)===false&&!$db->enabled($id)&&rejects(fn()=>$runtime->login('qa-staff',$body['password'],time())));
 check('repeat disable denied',rejects(fn()=>$service->request($actor,'disable',['manager_username'=>'qa-manager','manager_password'=>$pass,'target'=>$id],time()),'42501'));
 $audit=$admin->query("SELECT action,safe_before_json,safe_after_json FROM audit_events WHERE action IN('iam.staff_created','iam.staff_disabled') ORDER BY action")->fetchAll(PDO::FETCH_ASSOC);
 check('two audit entries without credentials',count($audit)===2&&!str_contains(json_encode($audit),$body['password'])&&!str_contains(json_encode($audit),$pass)&&!str_contains(json_encode($audit),'argon2'));
 $ok=true;
}catch(Throwable $e){fwrite(STDERR,'IAM qualification failed (no sensitive details)'.PHP_EOL);}
finally{@unlink($root.'/config.json');@rmdir($root.'/media');@rmdir($root.'/sessions');@rmdir($root);@unlink($input);}
echo json_encode(['scope'=>'synthetic fresh isolated PostgreSQL candidate, PHP service only; HTTP/FPM and shared throttle not qualified','checks'=>$checks,'all_pass'=>$ok&&count($checks)===17],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";exit($ok&&count($checks)===17?0:1);
