<?php
declare(strict_types=1);
// Independent sequential ticket/report appearance test; no public checkout, recovery or production.
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES')exit(2);
$dsn=(string)getenv('SOKNA_PDO_DSN');if(!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_visual_ci$/D',$dsn))exit(2);
require_once __DIR__.'/../../deployment/staging/PrivateStage.php';
$admin=new PDO($dsn,'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($admin->query('SELECT current_database()')->fetchColumn()!=='sokna_events_stage_visual_ci')exit(2);
$root=sys_get_temp_dir().'/sokna-firstuse-'.bin2hex(random_bytes(8));mkdir($root,0700);
foreach(['private','private2'] as $name){mkdir($root.'/'.$name,0700);foreach(['media','sessions'] as $d)mkdir($root.'/'.$name.'/'.$d,0700);}
$script=__DIR__.'/../../deployment/web-package/provision_brand_stage.php';$input=$root.'/input.json';
$staffPassword=bin2hex(random_bytes(24));$data=['origin'=>'https://events-stage.example.invalid','stage_gate_user'=>'qa-gate','dsn'=>$dsn,'admin_user'=>'qa','admin_password'=>'disposable-test-only','staff_user'=>'qa-staff','staff_password'=>$staffPassword,'private_dir'=>$root.'/private','organization_name'=>'Synthetic stage'];
$checks=[];
function check(string $name,bool $ok):void{global $checks;$checks[]=['name'=>$name,'passed'=>$ok];if(!$ok)throw new RuntimeException($name);}
function runStage(string $mode,array $d):array{global $input,$script;file_put_contents($input,json_encode($d,JSON_THROW_ON_ERROR));chmod($input,0600);$p=proc_open([PHP_BINARY,$script,$mode,$input],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($p))throw new RuntimeException('process');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);return [proc_close($p),$out,$err];}
function schemaAbsent():bool{global $admin;return $admin->query("SELECT to_regnamespace('events_core') IS NULL")->fetchColumn()===true;}
function query(PDO $p,string $s,array $a=[]):PDOStatement{$q=$p->prepare($s);$q->execute($a);return $q;}
function rejects(callable $f,string $state):bool{try{$f();return false;}catch(PDOException $e){return $e->getCode()===$state;}}
$ok=false;
try{
 $r=runStage('--provision-isolated-brand-stage',$data);check('fresh isolated fixture provisioned',$r[0]===0);
 $file=$root.'/private/config.json';$c=\SoknaEvents\PrivateStage::config($file,realpath(__DIR__.'/../../public'));$p=\SoknaEvents\Bootstrap::connect($c);$gateway=new \SoknaEvents\PgGateway($p);$row=$gateway->loginLookup('qa-staff');$actor=$row['actor'];
 $admin->exec('SET ROLE events_owner; SET search_path=events_core,pg_catalog');
 $admin->exec((string)file_get_contents(__DIR__.'/../../candidate/031_visual_snapshots.sql'));$admin->exec('SET search_path=events_core,pg_catalog');
 require_once __DIR__.'/../../src/VisualSnapshots.php';require_once __DIR__.'/../../src/BrandAppearance.php';require_once __DIR__.'/../../src/TariffManagement.php';
 $ring=\SoknaEvents\Bootstrap::keyring($c);$runtime=new \SoknaEvents\Runtime($gateway,$ring->activeCrypto(),$c['dummy_hash']);$sess=$runtime->login('qa-staff',$staffPassword,time());
 $svc=new \SoknaEvents\EventManagement(new \SoknaEvents\PgEventManagementGateway($p),new \SoknaEvents\PgTariffGateway($p));$id='11111111-1111-4111-8111-111111111111';$day=(new DateTimeImmutable('+2 days',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
 $svc->request($actor,'save',['id'=>$id,'version'=>0,'title'=>'QA visual','venue'=>'QA','starts_at'=>$day.'T17:00','ends_at'=>$day.'T19:00','capacity'=>12,'price_irr'=>'100000','slug'=>'qa-visual','summary'=>'Synthetic']);
 $std=$svc->request($actor,'action',['id'=>$id,'version'=>1,'action'=>'tariff_list'])['tariffs'][0]['id'];
 foreach(['schedule','publish','open'] as $i=>$action)$svc->request($actor,'action',['id'=>$id,'version'=>1+$i,'action'=>$action]);
 $issue=function()use($runtime,$sess,$id,$std){$h=$runtime->mutate($sess,$sess['csrf'],'hold',['event'=>$id,'type'=>$std,'first'=>'QA','last'=>'Fixture','phone'=>null,'source'=>'in_person','quantity'=>1,'key'=>bin2hex(random_bytes(16))],time());$runtime->mutate($sess,$sess['csrf'],'confirm',['event'=>$id,'reservation'=>$h['reservation_id'],'amount_irr'=>'100000','method'=>'cash','reference'=>null,'key'=>bin2hex(random_bytes(16))],time());return $h['reservation_id'];};
 $snap=new \SoknaEvents\VisualSnapshot($c['media_dir']);$visual=new \SoknaEvents\VisualTicketDelivery(new \SoknaEvents\PgVisualTicketGateway($p),$ring,$snap);$plain=new \SoknaEvents\TicketDelivery(new \SoknaEvents\PgTicketMaterialGateway($p),$ring);$report=new \SoknaEvents\EventReport(new \SoknaEvents\PgVisualReportGateway($p,$snap));
 $retrieve=fn($r)=>$visual->retrieve($actor,['event'=>$id,'reservation'=>$r]);$summary=fn($a)=>$report->request($a,'summary',['event'=>$id]);
 $a=$issue();$old=$retrieve($a);check('legacy ticket retains default color and no logo',$old['visual']['revision']===1&&$old['visual']['palette']==='teal'&&$old['visual']['logo_jpeg']===null);
 check('legacy material projection and token unchanged',array_diff_key($old,['visual'=>1])===$plain->retrieve($actor,['event'=>$id,'reservation'=>$a]));
 $appearance=new \SoknaEvents\BrandAppearance(new \SoknaEvents\PgBrandAppearanceGateway($p),$c['media_dir']);
 $im=imagecreatetruecolor(48,24);imagefilledrectangle($im,0,0,47,23,imagecolorallocate($im,230,35,60));ob_start();imagepng($im);$png=ob_get_clean();imagedestroy($im);
 $settings=['revision'=>1,'display_name'=>'هویت آزمایشی دوم','product_name'=>'Events test','palette'=>'navy','phone'=>'','email'=>'','logo_action'=>'replace','image'=>base64_encode($png)];$v=$appearance->request($actor,'save',$settings);$logo=$v['logo_id'];$jpeg=$appearance->image($logo);
 $b=$issue();$historic=$retrieve($b);check('new ticket snapshot uses revision two and exact historical JPEG',$historic['visual']['revision']===2&&$historic['visual']['palette']==='navy'&&base64_decode($historic['visual']['logo_jpeg'],true)===$jpeg&&$historic['display']['brand']===$settings['display_name']);
 $rep=$summary($actor);check('report brand from same fresh summary',$rep['visual']===$historic['visual']&&$rep['finance']['sales_irr']==='200000');
 $reader='99999999-9999-4999-8999-999999999999';$noaccess='88888888-8888-4888-8888-888888888888';
 foreach([$reader,$noaccess] as $i=>$uid){query($admin,"INSERT INTO users VALUES(?,'installation',?,?,1,now())",[$uid,'qa-report-'.$i,password_hash(bin2hex(random_bytes(24)),PASSWORD_ARGON2ID)]);query($admin,"INSERT INTO user_roles SELECT ?,id FROM roles WHERE name='stage-report-reader'",[$uid]);}
 query($admin,'INSERT INTO event_access VALUES(?,?)',[$reader,$id]);check('report-only actor receives brand but no finance',$summary($reader)['finance']===null&&$summary($reader)['visual']===$rep['visual']);
 check('no event scope denies branded report',rejects(fn()=>$summary($noaccess),'42501'));
 check('report-only actor denied historical ticket',rejects(fn()=>$visual->retrieve($reader,['event'=>$id,'reservation'=>$b]),'42501'));
 check('historical asset helper not executable by runtime',!$p->query("SELECT has_function_privilege(current_user,'events_core.visual_profile_snapshot(uuid,text)','EXECUTE')")->fetchColumn());
 $v3=$appearance->request($actor,'save',array_replace($settings,['revision'=>2,'display_name'=>'هویت آزمایشی سوم','palette'=>'plum','logo_action'=>'remove','image'=>null]));check('active logo no longer public after remove',$v3['revision']===3&&$appearance->image($logo)===null);
 check('previous ticket still exact after active logo removed',$retrieve($b)===$historic&&$retrieve($a)===$old);
 $third=$issue();$latest=$retrieve($third);check('new ticket after removal uses plum without logo',$latest['visual']['revision']===3&&$latest['visual']['palette']==='plum'&&$latest['visual']['logo_jpeg']===null);
 $rep2=$summary($actor);check('fresh report identity changes without rewriting prior response',$rep2['visual']['revision']===3&&$rep2['visual']['logo_jpeg']===null&&$rep['visual']===$historic['visual']&&$rep2['finance']['sales_irr']==='300000');
 $path=$c['media_dir'].'/'.$logo.'.jpg';file_put_contents($path,'changed');$denied=false;try{$retrieve($b);}catch(RuntimeException){$denied=true;}check('altered historical media refused, not replaced with current logo',$denied);file_put_contents($path,$jpeg);
 check('valid historical asset still restores exact response',$retrieve($b)===$historic);
 check('no report writes or new runtime table rights',(int)$admin->query('SELECT count(*) FROM report_exports')->fetchColumn()===0&&!$p->query("SELECT has_table_privilege(current_user,'events_core.brand_profiles','INSERT,UPDATE,DELETE') OR has_table_privilege(current_user,'events_core.media_assets','INSERT,UPDATE,DELETE')")->fetchColumn());
 $ok=true;
}catch(Throwable $e){fwrite(STDERR,"visual snapshot check failed; no sensitive details\n");}
finally{foreach(['private','private2'] as $n){@unlink($root.'/'.$n.'/config.json');foreach(glob($root.'/'.$n.'/media/*.jpg') as $asset)unlink($asset);rmdir($root.'/'.$n.'/media');rmdir($root.'/'.$n.'/sessions');rmdir($root.'/'.$n);}@unlink($input);rmdir($root);}
echo json_encode(['scope'=>'real isolated PostgreSQL sequential visual ticket and report snapshot; no HTTP, public checkout, recovery or host deployment','checks'=>$checks,'all_pass'=>$ok&&count($checks)===16],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
exit($ok&&count($checks)===16?0:1);
