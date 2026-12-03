<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES')throw new RuntimeException('CI only');
require __DIR__.'/../phase1/TransactionCore.php';
require __DIR__.'/Installer.php';
use SoknaEvents\Install\Installer;
function check(string $label,bool $ok):void{if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
function reject(callable $fn,string $expected):void{try{$fn();}catch(RuntimeException $e){if($e->getMessage()===$expected)return;throw $e;}throw new RuntimeException('unexpected success');}
function rootFor(string $tag,string $token):string{
 $root=sys_get_temp_dir().'/sokna-first-use-'.$tag.'-'.bin2hex(random_bytes(12));mkdir($root,0700);
 file_put_contents($root.'/install-token.json',json_encode(['sha256'=>hash('sha256',$token)]));chmod($root.'/install-token.json',0600);return $root;
}
$origin='https://localhost:8443';$prefix='/fault-test';$token=bin2hex(random_bytes(32));
$b=['db_host'=>'127.0.0.1','db_port'=>getenv('DB_PORT'),'db_name'=>'sokna_fault_qa','db_user'=>'events_qa','db_password'=>'disposable-ci-only','admin_user'=>'fault-manager','admin_password'=>bin2hex(random_bytes(20)),'brand'=>'QA Fault'];
$root=rootFor('fault',$token);$i=new Installer($root);$p=Installer::connect($b);
$bad="CREATE TABLE first_control (id INT PRIMARY KEY) ENGINE=InnoDB;\nCREATE TABLE broken_control (id NOT_A_TYPE);";
$failed=false;try{$i->run($b,$token,$origin,$prefix,$bad);}catch(PDOException){$failed=true;}
$state=$i->readPrivate('install-state.json');
check('actual failed DDL preserves prior table and leaves no config',$failed&&!$i->installed()&&$state['phase']==='ddl_running'&&$state['next']===1&&(int)$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='first_control'")->fetchColumn()===1);
reject(fn()=>$i->run($b,$token,$origin,$prefix,$bad),'ambiguous_install');
check('ambiguous DDL not automatically retried or destroyed',!$i->installed()&&(int)$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='first_control'")->fetchColumn()===1);
$b['db_name']='sokna_resume_qa';$p=Installer::connect($b);$root=rootFor('resume',$token);$i=new Installer($root);
$schema=file_get_contents(__DIR__.'/../phase1/schema.sql');$sql=preg_replace('/^--.*$/m','',$schema);$parts=array_values(array_filter(array_map('trim',explode(';',$sql))));
$p->exec($parts[0]);$r=$p->query('SHOW CREATE TABLE organizations')->fetch(PDO::FETCH_NUM);
$target=hash('sha256',json_encode([$b['db_host'],$b['db_port'],$b['db_name'],$b['db_user'],$origin,$prefix],JSON_THROW_ON_ERROR));
$state=['target'=>$target,'schema'=>hash('sha256',$schema),'release'=>Installer::RELEASE,'next'=>1,'phase'=>'ready','inventory'=>['organizations'=>hash('sha256',$r[1])]];
file_put_contents($root.'/install-state.json',json_encode($state));chmod($root.'/install-state.json',0600);
reject(fn()=>$i->run($b,$token,$origin,$prefix,$schema."\n"),'different_installation');check('resume rejects changed schema package',!$i->installed());
$p->exec('ALTER TABLE organizations ADD COLUMN unexpected INT NULL');
reject(fn()=>$i->run($b,$token,$origin,$prefix,$schema),'schema_changed');check('resume rejects unexpected table mutation',!$i->installed());
$p->exec('ALTER TABLE organizations DROP COLUMN unexpected');
$r=$p->query('SHOW CREATE TABLE organizations')->fetch(PDO::FETCH_NUM);$state['inventory']['organizations']=hash('sha256',$r[1]);file_put_contents($root.'/install-state.json',json_encode($state));
$result=$i->run($b,$token,$origin,$prefix,$schema);
check('resume from exact durable checkpoint completes all 25 tables',$result['installed']&&$result['tables']===25&&$i->readPrivate('install-state.json')['phase']==='seeded');
check('resume creates only one administrator and initial brand',(int)$p->query('SELECT COUNT(*) FROM users')->fetchColumn()===1&&(int)$p->query('SELECT COUNT(*) FROM brand_profiles')->fetchColumn()===1);
echo "FIRST_USE_DDL_RECOVERY_QA_PASS\n";
