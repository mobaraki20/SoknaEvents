<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES')exit(2);
$dsn=(string)getenv('SOKNA_PDO_DSN');if(!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_tariff_ci$/D',$dsn))exit(2);
require_once __DIR__.'/../deployment/staging/PrivateStage.php';require_once __DIR__.'/../src/TariffManagement.php';
use SoknaEvents\{Bootstrap,PrivateStage,PgGateway,Runtime,EventManagement,PgEventManagementGateway,PgTariffGateway};
$admin=new PDO($dsn,'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);if($admin->query('SELECT current_database()')->fetchColumn()!=='sokna_events_stage_tariff_ci')exit(2);
$root=sys_get_temp_dir().'/sokna-tariff-'.bin2hex(random_bytes(8));mkdir($root,0700);foreach(['media','sessions'] as $d)mkdir($root.'/'.$d,0700);
$pass=bin2hex(random_bytes(24));$input=$root.'.json';$data=['origin'=>'https://events-stage.example.invalid','stage_gate_user'=>'qa-gate','dsn'=>$dsn,'admin_user'=>'qa','admin_password'=>'disposable-test-only','staff_user'=>'qa-manager','staff_password'=>$pass,'private_dir'=>$root,'organization_name'=>'Synthetic tariffs'];
$checks=[];function check(string $n,bool $v):void{global $checks;$checks[]=['name'=>$n,'passed'=>$v];if(!$v)throw new RuntimeException($n);}function rejects(callable $f,string $state):bool{try{$f();return false;}catch(PDOException $e){return $e->getCode()===$state;}}
function query(PDO $p,string $s,array $a=[]):PDOStatement{$q=$p->prepare($s);$q->execute($a);return $q;}
$ok=false;
try{
 file_put_contents($input,json_encode($data,JSON_THROW_ON_ERROR));chmod($input,0600);
 $proc=proc_open([PHP_BINARY,__DIR__.'/../deployment/web-package/provision_stage.php','--provision-isolated-stage',$input],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($proc)!==0)throw new RuntimeException('fixture provision');
 $c=PrivateStage::config($root.'/config.json',realpath(__DIR__.'/../public'));$p=Bootstrap::connect($c);$db=new PgGateway($p);$runtime=new Runtime($db,Bootstrap::keyring($c)->activeCrypto(),$c['dummy_hash']);$session=$runtime->login('qa-manager',$pass,time());$actor=$session['actor'];$service=new EventManagement(new PgEventManagementGateway($p),new PgTariffGateway($p));$legacy=new EventManagement(new PgEventManagementGateway($p));
 $admin->exec('SET ROLE events_owner; SET search_path=events_core,pg_catalog');$admin->exec((string)file_get_contents(__DIR__.'/../candidate/028_event_tariffs.sql'));$admin->exec('SET search_path=events_core,pg_catalog');
 $id='11111111-1111-4111-8111-111111111111';$other='22222222-2222-4222-8222-222222222222';$day=(new DateTimeImmutable('+2 days',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
 $draft=['id'=>$id,'version'=>0,'title'=>'QA tariff event','venue'=>'QA venue','starts_at'=>$day.'T17:00','ends_at'=>$day.'T19:00','capacity'=>4,'price_irr'=>'100000','slug'=>'qa-tariff-event','summary'=>'Synthetic'];
 $act=fn(array $b)=>$service->request($actor,'action',$b);$list=fn()=> $act(['id'=>$id,'version'=>1,'action'=>'tariff_list']);$save=fn(int $v,?string $t,string $name,string $price,bool $enabled=true)=>$act(['id'=>$id,'version'=>$v,'action'=>'tariff_save','type_id'=>$t,'name'=>$name,'price_irr'=>$price,'enabled'=>$enabled]);$status=fn(int $v,string $action)=>$act(['id'=>$id,'version'=>$v,'action'=>$action]);
 check('initial legacy draft creates standard tariff',$service->request($actor,'save',$draft)['version']===1&&count($list()['tariffs'])===1&&$list()['editable']===true);
 $standard=$list()['tariffs'][0]['id'];$premium=$save(1,null,'ویژه','250001')['type_id'];
 check('second tariff exact rial and stable first ID',$list()['version']===2&&count($list()['tariffs'])===2&&array_column($list()['tariffs'],'price_irr','id')[$premium]==='250001'&&array_column($list()['tariffs'],'price_irr','id')[$standard]==='100000');
 check('stale version rejected',rejects(fn()=>$save(1,$premium,'ویژه','0'),'23514'));
 check('duplicate name rejected',rejects(fn()=>$save(2,null,' ویژه ','0'),'23514'));
 check('cross event tariff id rejected',rejects(fn()=>$save(2,$other,'نام','0'),'23514'));
 check('disable retains type and raises version',$save(2,$premium,'ویژه','250001',false)['version']===3&&count($list()['tariffs'])===2&&array_column($list()['tariffs'],'enabled','id')[$premium]===false);
 check('last active tariff cannot be disabled',rejects(fn()=>$save(3,$standard,'عمومی','100000',false),'23514'));
 check('reenable and change tariff in draft',$save(3,$premium,'ویژه','300001')['version']===4&&array_column($list()['tariffs'],'price_irr','id')[$premium]==='300001');
 $meta=array_diff_key($draft,['price_irr'=>1]);$meta['version']=4;$meta['title']='QA metadata changed';$meta['action']='metadata';
 check('metadata editing supports multiple tariffs',$act($meta)['version']===5&&array_column($list()['tariffs'],'price_irr','id')[$premium]==='300001'&&array_column($list()['tariffs'],'price_irr','id')[$standard]==='100000');
 check('old direct save rejects multi tariff catalog',rejects(fn()=>$legacy->request($actor,'save',array_replace($draft,['version'=>5])),'23514'));
 check('unauthorized actor cannot list or edit',rejects(fn()=>$service->request($other,'action',['id'=>$id,'version'=>5,'action'=>'tariff_list']),'42501')&&rejects(fn()=>$service->request($other,'action',['id'=>$id,'version'=>5,'action'=>'tariff_save','type_id'=>$premium,'name'=>'نام','price_irr'=>'0','enabled'=>true]),'42501'));
 check('schedule remains functional',$status(5,'schedule')['version']===6&&$list()['editable']===false);
 check('scheduled tariff edit refused',rejects(fn()=>$save(6,$premium,'ویژه','0'),'23514'));
 check('public display uses minimum enabled price',$status(6,'publish')['version']===7&&$service->published()['events'][0]['price_irr']==='100000');
 check('open registration remains separate',$status(7,'open')['version']===8);
 $cat=json_decode(query($p,'SELECT events_core.runtime_registration_catalog(?,?)',[$actor,$id])->fetchColumn(),true,32,JSON_THROW_ON_ERROR);check('manual registration sees both active tariff prices',count($cat)===2&&array_column($cat,'price_irr','id')[$premium]==='300001');
 $hold=['event'=>$id,'type'=>$premium,'first'=>'QA','last'=>'Fixture','phone'=>null,'source'=>'in_person','quantity'=>1,'key'=>bin2hex(random_bytes(16))];$h=$runtime->mutate($session,$session['csrf'],'hold',$hold,time());check('manual registration snapshots selected tariff',$h['amount_irr']==='300001');
 $meta['version']=8;$meta['title']='QA changed with booking';check('metadata edit with booking leaves snapshot unchanged',$act($meta)['version']===9&&(string)query($admin,'SELECT line_total_irr FROM reservation_items WHERE reservation_id=?',[$h['reservation_id']])->fetchColumn()==='300001');
 check('tariff change remains blocked after booking',rejects(fn()=>$save(9,$premium,'ویژه','0'),'23514'));
 check('old data and direct database privileges preserved',!((bool)$p->query("SELECT has_table_privilege(current_user,'events_core.ticket_types','UPDATE')")->fetchColumn())&&(int)query($admin,'SELECT count(*) FROM ticket_types WHERE event_id=?',[$id])->fetchColumn()===2);
 check('only successful tariff edits audited',(int)query($admin,"SELECT count(*) FROM audit_events WHERE entity_id=? AND action IN('event.tariff.created','event.tariff.edited')",[$id])->fetchColumn()===3);
 $ok=true;
}catch(Throwable $e){fwrite(STDERR,'Tariff qualification failed after '.count($checks).' controls (no sensitive details)'.PHP_EOL);}
finally{@unlink($root.'/config.json');@rmdir($root.'/media');@rmdir($root.'/sessions');@rmdir($root);@unlink($input);}
echo json_encode(['scope'=>'synthetic fresh isolated PostgreSQL candidate, PHP service and existing manual registration only; HTTP/FPM not qualified','checks'=>$checks,'all_pass'=>$ok&&count($checks)===21],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";exit($ok&&count($checks)===21?0:1);
