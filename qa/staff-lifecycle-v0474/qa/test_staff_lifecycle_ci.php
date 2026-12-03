<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES')exit(2);
$dsn=(string)getenv('SOKNA_PDO_DSN');if(!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_iam_ci$/D',$dsn))exit(2);
require_once __DIR__.'/../deployment/staging/PrivateStage.php';require_once __DIR__.'/../src/StaffLifecycle.php';
use SoknaEvents\{Bootstrap,PrivateStage,PgGateway,Runtime,StaffAdmin,PgStaffAdminGateway,StaffLifecycle,PgStaffLifecycleGateway,PgStaffAdminReauthSlots};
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
 $admin->exec((string)file_get_contents(__DIR__.'/../candidate/027_staff_admin_reauth.sql'));
 $admin->exec((string)file_get_contents(__DIR__.'/../candidate/032_staff_lifecycle.sql'));
 $admin->exec("SET search_path=events_core,pg_catalog");
 check('no automatic IAM permission grant',rejects(fn()=>$service->request($actor,'list',[],time()),'42501'));
 $admin->exec("INSERT INTO role_permissions SELECT id,'iam.manage' FROM roles WHERE name='stage-manager'");
 $e1='11111111-1111-4111-8111-111111111111';$e2='22222222-2222-4222-8222-222222222222';
 foreach([$e1,$e2] as $i=>$event)execArgs($admin,"INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,capacity,status,registration_status,version) VALUES(?,'installation',?,'QA','Asia/Tehran',now(),now()+interval '1 day',20,'draft','closed',1)",[$event,'Synthetic '.$i]);
 execArgs($admin,'INSERT INTO event_access VALUES(?,?)',[$actor,$e1]);
 $g=new PgStaffLifecycleGateway($p);$life=new StaffLifecycle($g,new PgStaffAdminReauthSlots($p),$c['dummy_hash']);$now=time();$m=$life->login('qa-manager',$pass,$now);
 // Creation adds an event scope automatically; a manager must not be logged out on this normal operation.
 $created='33333333-3333-4333-8333-333333333333';
 $createdResult=(new \SoknaEvents\PgEventManagementGateway($p))->save($actor,['id'=>$created,'version'=>0,'title'=>'Lifecycle synthetic','venue'=>'QA','starts_at'=>'2030-01-01T10:00','ends_at'=>'2030-01-01T12:00','capacity'=>20,'price_irr'=>'0','slug'=>'lifecycle-synthetic','summary'=>'']);
 check('normal manager event creation preserves current session',$createdResult['id']===$created&&$life->valid($m,$now));
 $d=$life->request($m,'list',[],$now);$roles=array_column($d['roles'],'id','name');$adm=$roles['stage-admission'];$reader=$roles['stage-report-reader'];$manager=$admin->query("SELECT id FROM roles WHERE name='stage-manager'")->fetchColumn();
 $pw=bin2hex(random_bytes(24));$pw2=bin2hex(random_bytes(24));$pw3=bin2hex(random_bytes(24));
 $create=['manager_username'=>'qa-manager','manager_password'=>$pass,'username'=>'qa-staff','password'=>$pw,'role'=>$adm,'events'=>[$e1]];
 $id=$service->request($actor,'create',$create,$now)['id'];$s1=$life->login('qa-staff',$pw,$now);$s2=$life->login('qa-staff',$pw,$now);
 check('two independent sessions and atomic credential epoch',$life->valid($s1,$now)&&$life->valid($s2,$now)&&$s1['epoch']===$s2['epoch']&&$s1['csrf']!==$s2['csrf']);
 check('legacy session without epoch rejected',!$life->valid(['actor'=>$id,'expires'=>$now+3600],$now));
 $d=$life->request($m,'list',[],$now);$u=array_values(array_filter($d['users'],fn($u)=>$u['id']===$id))[0];
 check('directory exposes target epoch and exact scope only',$u['lifecycle_manageable']===true&&$u['event_ids']===[$e1]&&$u['epoch']===$s1['epoch']&&!str_contains(json_encode($d),'argon2'));
 check('staff cannot access lifecycle directory',rejects(fn()=>$life->request($s1,'list',[],$now),'42501'));
 $base=['target'=>$id,'expected'=>$s1['epoch'],'manager_username'=>'qa-manager','manager_password'=>$pass];
 check('manager self protected',rejects(fn()=>$life->request($m,'password',array_replace($base,['target'=>$actor,'password'=>$pw2]),$now)));
 check('wrong manager password refused',rejects(fn()=>$life->request($m,'password',array_replace($base,['manager_password'=>'invalid','password'=>$pw2]),$now)));
 check('manager role cannot be granted',rejects(fn()=>$life->request($m,'role',$base+['role'=>$manager,'events'=>[$e1]],$now),'42501'));
 check('foreign event scope refused',rejects(fn()=>$life->request($m,'role',$base+['role'=>$reader,'events'=>[$e2]],$now),'42501'));
 $v=$life->request($m,'password',$base+['password'=>$pw2],$now);
 check('password change revokes both sessions and old password',$v['changed']===true&&!$life->valid($s1,$now)&&!$life->valid($s2,$now)&&rejects(fn()=>$life->login('qa-staff',$pw,$now)));
 $s3=$life->login('qa-staff',$pw2,$now);check('new password works with new epoch',$life->valid($s3,$now)&&$s3['epoch']===$v['epoch']);
 check('stale target revision denied',rejects(fn()=>$life->request($m,'password',$base+['password'=>$pw3],$now),'40001'));
 check('shared slot exhausted after five attempts',rejects(fn()=>$life->request($m,'role',array_replace($base,['expected'=>$s3['epoch']])+['role'=>$reader,'events'=>[$e1]],$now)));
 // Trusted owner advances only synthetic fixture clock state, never runtime rate-limit override.
 $admin->exec("UPDATE iam_reauth_window SET opened_at=clock_timestamp()-interval '6 minutes'");
 $v=$life->request($m,'role',array_replace($base,['expected'=>$s3['epoch']])+['role'=>$reader,'events'=>[$e1]],$now);
 check('role change revokes previous session',$v['changed']===true&&!$life->valid($s3,$now));
 $s4=$life->login('qa-staff',$pw2,$now);check('role is exactly report reader',$admin->query("SELECT rp.permission FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=".$admin->quote($id))->fetchColumn()==='reports.read');
 $v=$life->request($m,'role',array_replace($base,['expected'=>$s4['epoch']])+['role'=>$reader,'events'=>[$e1]],$now);check('no-op role preserves epoch',$v['changed']===false&&$life->valid($s4,$now));
 $service->request($actor,'disable',['manager_username'=>'qa-manager','manager_password'=>$pass,'target'=>$id],$now);
 check('old disable automatically revokes epoch',!$life->valid($s4,$now)&&rejects(fn()=>$life->login('qa-staff',$pw2,$now)));
 $d=$life->request($m,'list',[],$now);$u=array_values(array_filter($d['users'],fn($u)=>$u['id']===$id))[0];check('disabled account safely manageable',!$u['enabled']&&$u['lifecycle_manageable']);
 $v=$life->request($m,'reenable',array_replace($base,['expected'=>$u['epoch']])+['password'=>$pw3],$now);
 check('reenable never resurrects any prior session',$v['enabled']===true&&!$life->valid($s1,$now)&&!$life->valid($s3,$now)&&!$life->valid($s4,$now)&&rejects(fn()=>$life->login('qa-staff',$pw2,$now)));
 $s5=$life->login('qa-staff',$pw3,$now);check('new login after reenable valid',$life->valid($s5,$now));
 execArgs($admin,'DELETE FROM event_access WHERE user_id=? AND event_id=?',[$id,$e1]);check('trusted scope removal revokes prior session',!$life->valid($s5,$now));
 check('runtime direct table and internal helper denied',!(bool)$p->query("SELECT has_table_privilege(current_user,'events_core.users','UPDATE') OR has_function_privilege(current_user,'events_core.iam_lifecycle_manageable(uuid,uuid,text)','EXECUTE')")->fetchColumn());
 $audit=$admin->query("SELECT action,safe_before_json,safe_after_json FROM audit_events WHERE action IN('iam.staff_password','iam.staff_role','iam.staff_reenable') ORDER BY action")->fetchAll(PDO::FETCH_ASSOC);$a=json_encode($audit);check('three credential-free audit entries',count($audit)===3&&!str_contains($a,'argon2')&&!str_contains($a,$pw2)&&!str_contains($a,$pw3)&&!str_contains($a,$pass));
 execArgs($admin,'DELETE FROM event_access WHERE user_id=? AND event_id=?',[$actor,$created]);
 check('manager scope removal invalidates current session',!$life->valid($m,$now)&&rejects(fn()=>$life->request($m,'list',[],$now)));
 $ok=true;
}catch(Throwable $e){fwrite(STDERR,'Lifecycle qualification failed (no sensitive details)'.PHP_EOL);}
finally{@unlink($root.'/config.json');@rmdir($root.'/media');@rmdir($root.'/sessions');@rmdir($root);@unlink($input);}
echo json_encode(['scope'=>'synthetic fresh isolated PostgreSQL lifecycle candidate, no active HTTP','checks'=>$checks,'all_pass'=>$ok&&count($checks)===25],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";exit($ok&&count($checks)===25?0:1);
