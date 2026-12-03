<?php
declare(strict_types=1);
// New independent synthetic first-start check only, no recovery or checkout tests.
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES')exit(2);
$dsn=(string)getenv('SOKNA_PDO_DSN');if(!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_firstuse_ci$/D',$dsn))exit(2);
require_once __DIR__.'/../../deployment/staging/PrivateStage.php';
$admin=new PDO($dsn,'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($admin->query('SELECT current_database()')->fetchColumn()!=='sokna_events_stage_firstuse_ci')exit(2);
$root=sys_get_temp_dir().'/sokna-firstuse-'.bin2hex(random_bytes(8));mkdir($root,0700);
foreach(['private','private2'] as $name){mkdir($root.'/'.$name,0700);foreach(['media','sessions'] as $d)mkdir($root.'/'.$name.'/'.$d,0700);}
$script=__DIR__.'/../../deployment/web-package/provision_stage.php';$input=$root.'/input.json';
$staffPassword=bin2hex(random_bytes(24));$data=['origin'=>'https://events-stage.example.invalid','stage_gate_user'=>'qa-gate','dsn'=>$dsn,'admin_user'=>'qa','admin_password'=>'disposable-test-only','staff_user'=>'qa-staff','staff_password'=>$staffPassword,'private_dir'=>$root.'/private','organization_name'=>'Synthetic stage'];
$checks=[];
function check(string $name,bool $ok):void{global $checks;$checks[]=['name'=>$name,'passed'=>$ok];if(!$ok)throw new RuntimeException($name);}
function runStage(string $mode,array $d):array{global $input,$script;file_put_contents($input,json_encode($d,JSON_THROW_ON_ERROR));chmod($input,0600);$p=proc_open([PHP_BINARY,$script,$mode,$input],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($p))throw new RuntimeException('process');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);return [proc_close($p),$out,$err];}
function schemaAbsent():bool{global $admin;return $admin->query("SELECT to_regnamespace('events_core') IS NULL")->fetchColumn()===true;}
$ok=false;
try{
 $r=runStage('--check-input',$data);check('offline first-use input',$r[0]===0&&schemaAbsent());
 $admin->exec('CREATE ROLE qa_unrelated_fixture NOLOGIN');
 $r=runStage('--provision-isolated-stage',$data);check('refuse cluster with unrelated role',$r[0]===1&&schemaAbsent()&&!file_exists($root.'/private/config.json'));
 $admin->exec('DROP ROLE qa_unrelated_fixture');
 $r=runStage('--provision-isolated-stage',$data);check('fresh isolated PostgreSQL provisioning',$r[0]===0&&trim($r[1])==='PRIVATE_SYNTHETIC_DATABASE_PREPARED_ONLY_NOT_DEPLOYED');
 $file=$root.'/private/config.json';$c=\SoknaEvents\PrivateStage::config($file,realpath(__DIR__.'/../../public'));
 check('private configuration generated',(fileperms($file)&0777)===0600&&$c['db_password']!==$data['admin_password']&&$c['db_password']!==$staffPassword&&strlen(base64_decode($c['ticket_key'],true))===32);
 check('no credentials in output',!str_contains($r[1].$r[2],$data['admin_password'])&&!str_contains($r[1].$r[2],$staffPassword)&&!str_contains($r[1].$r[2],$c['db_password']));
 $p=\SoknaEvents\Bootstrap::connect($c);$gateway=new \SoknaEvents\PgGateway($p);$row=$gateway->loginLookup('qa-staff');check('initial manager login',$row!==null&&password_verify($staffPassword,$row['hash'])&&$gateway->enabled($row['actor']));
 check('restricted database permissions',(int)$p->query("SELECT CASE WHEN NOT has_table_privilege(current_user,'events_core.users','SELECT,INSERT,UPDATE,DELETE') AND NOT has_schema_privilege(current_user,'public','CREATE') AND NOT has_database_privilege(current_user,current_database(),'TEMP') THEN 1 ELSE 0 END")->fetchColumn()===1);
 $old=hash_file('sha256',$file);$r=runStage('--provision-isolated-stage',$data);check('refuse overwrite of private config',$r[0]===1&&hash_file('sha256',$file)===$old);
 $r=runStage('--provision-isolated-stage',array_replace($data,['private_dir'=>$root.'/private2']));check('refuse existing database from new private path',$r[0]===1&&!file_exists($root.'/private2/config.json'));
 $reconnect=\SoknaEvents\Bootstrap::connect($c);$again=(new \SoknaEvents\PgGateway($reconnect))->loginLookup('qa-staff');check('original account and config preserved',$again===$row&&hash_file('sha256',$file)===$old);
 $ok=true;
}catch(Throwable $e){fwrite(STDERR,"first-use check failed; no sensitive details\n");}
finally{foreach(['private','private2'] as $n){@unlink($root.'/'.$n.'/config.json');rmdir($root.'/'.$n.'/media');rmdir($root.'/'.$n.'/sessions');rmdir($root.'/'.$n);}@unlink($input);rmdir($root);}
echo json_encode(['scope'=>'fresh isolated synthetic PostgreSQL first-use only; no recovery, checkout or host deployment','checks'=>$checks,'all_pass'=>$ok&&count($checks)===10],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
exit($ok&&count($checks)===10?0:1);
