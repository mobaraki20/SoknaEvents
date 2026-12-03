<?php
declare(strict_types=1);
// New independent synthetic first-start check only, no recovery or checkout tests.
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES')exit(2);
$dsn=(string)getenv('SOKNA_PDO_DSN');if(!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_visual_install_ci$/D',$dsn))exit(2);
require_once __DIR__.'/../../deployment/staging/PrivateStage.php';
$admin=new PDO($dsn,'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($admin->query('SELECT current_database()')->fetchColumn()!=='sokna_events_stage_visual_install_ci')exit(2);
$root=sys_get_temp_dir().'/sokna-firstuse-'.bin2hex(random_bytes(8));mkdir($root,0700);
foreach(['private','private2'] as $name){mkdir($root.'/'.$name,0700);foreach(['media','sessions'] as $d)mkdir($root.'/'.$name.'/'.$d,0700);}
$script=__DIR__.'/../../deployment/web-package/provision_visual_stage.php';$input=$root.'/input.json';
$staffPassword=bin2hex(random_bytes(24));$data=['origin'=>'https://events-stage.example.invalid','stage_gate_user'=>'qa-gate','dsn'=>$dsn,'admin_user'=>'qa','admin_password'=>'disposable-test-only','staff_user'=>'qa-staff','staff_password'=>$staffPassword,'private_dir'=>$root.'/private','organization_name'=>'Synthetic stage'];
$checks=[];
function check(string $name,bool $ok):void{global $checks;$checks[]=['name'=>$name,'passed'=>$ok];if(!$ok)throw new RuntimeException($name);}
function runStage(string $mode,array $d):array{global $input,$script;file_put_contents($input,json_encode($d,JSON_THROW_ON_ERROR));chmod($input,0600);$p=proc_open([PHP_BINARY,$script,$mode,$input],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($p))throw new RuntimeException('process');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);return [proc_close($p),$out,$err];}
function schemaAbsent():bool{global $admin;return $admin->query("SELECT to_regnamespace('events_core') IS NULL")->fetchColumn()===true;}
function query(PDO $p,string $s,array $a=[]):PDOStatement{$q=$p->prepare($s);$q->execute($a);return $q;}
function rejects(callable $f,string $state):bool{try{$f();return false;}catch(PDOException $e){return $e->getCode()===$state;}}
$ok=false;
try{
 $r=runStage('--check-input',$data);check('offline first-use input',$r[0]===0&&schemaAbsent());
 $admin->exec('CREATE ROLE qa_unrelated_fixture NOLOGIN');
 $r=runStage('--provision-isolated-visual-stage',$data);check('refuse cluster with unrelated role',$r[0]===1&&schemaAbsent()&&!file_exists($root.'/private/config.json'));
 $admin->exec('DROP ROLE qa_unrelated_fixture');
 $r=runStage('--provision-isolated-visual-stage',$data);check('fresh isolated PostgreSQL provisioning',$r[0]===0&&trim($r[1])==='PRIVATE_VISUAL_SYNTHETIC_DATABASE_PREPARED_ONLY_NOT_DEPLOYED');
 $file=$root.'/private/config.json';$c=\SoknaEvents\PrivateStage::config($file,realpath(__DIR__.'/../../public'));
 check('private configuration generated',(fileperms($file)&0777)===0600&&$c['db_password']!==$data['admin_password']&&$c['db_password']!==$staffPassword&&strlen(base64_decode($c['ticket_key'],true))===32);
 check('no credentials in output',!str_contains($r[1].$r[2],$data['admin_password'])&&!str_contains($r[1].$r[2],$staffPassword)&&!str_contains($r[1].$r[2],$c['db_password']));
 $p=\SoknaEvents\Bootstrap::connect($c);$gateway=new \SoknaEvents\PgGateway($p);$row=$gateway->loginLookup('qa-staff');check('initial manager login',$row!==null&&password_verify($staffPassword,$row['hash'])&&$gateway->enabled($row['actor']));
 check('restricted database permissions',(int)$p->query("SELECT CASE WHEN NOT has_table_privilege(current_user,'events_core.users','SELECT,INSERT,UPDATE,DELETE') AND NOT has_schema_privilege(current_user,'public','CREATE') AND NOT has_database_privilege(current_user,current_database(),'TEMP') THEN 1 ELSE 0 END")->fetchColumn()===1);
 $old=hash_file('sha256',$file);$r=runStage('--provision-isolated-visual-stage',$data);check('refuse overwrite of private config',$r[0]===1&&hash_file('sha256',$file)===$old);
 $r=runStage('--provision-isolated-visual-stage',array_replace($data,['private_dir'=>$root.'/private2']));check('refuse existing database from new private path',$r[0]===1&&!file_exists($root.'/private2/config.json'));
 $reconnect=\SoknaEvents\Bootstrap::connect($c);$again=(new \SoknaEvents\PgGateway($reconnect))->loginLookup('qa-staff');check('original account and config preserved',$again===$row&&hash_file('sha256',$file)===$old);

 require_once __DIR__.'/../../src/StaffAdminHttp.php';require_once __DIR__.'/../../src/TariffManagement.php';require_once __DIR__.'/../../src/BrandManagement.php';
 $actor=$row['actor'];$admin->exec('SET ROLE events_owner; SET search_path=events_core,pg_catalog');
 $directory=(new \SoknaEvents\PgStaffAdminGateway($p))->directory($actor);check('first manager has IAM and three restricted roles',count($directory['users'])===1&&count($directory['roles'])===3);
 $ring=\SoknaEvents\Bootstrap::keyring($c);$runtime=new \SoknaEvents\Runtime($gateway,$ring->activeCrypto(),$c['dummy_hash']);$sess=$runtime->login('qa-staff',$staffPassword,time());
 $svc=new \SoknaEvents\EventManagement(new \SoknaEvents\PgEventManagementGateway($p),new \SoknaEvents\PgTariffGateway($p));$id='11111111-1111-4111-8111-111111111111';$day=(new DateTimeImmutable('+2 days',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
 $draft=['id'=>$id,'version'=>0,'title'=>'QA combined','venue'=>'QA','starts_at'=>$day.'T17:00','ends_at'=>$day.'T19:00','capacity'=>12,'price_irr'=>'100000','slug'=>'qa-combined-provision','summary'=>'Synthetic'];
 $svc->request($actor,'save',$draft);$list=fn()=> $svc->request($actor,'action',['id'=>$id,'version'=>1,'action'=>'tariff_list']);$std=$list()['tariffs'][0]['id'];$premium=$svc->request($actor,'action',['id'=>$id,'version'=>1,'action'=>'tariff_save','type_id'=>null,'name'=>'ویژه','price_irr'=>'200001','enabled'=>true])['type_id'];check('fresh provision supports two tariffs',count($list()['tariffs'])===2);
 check('runtime grants limited',!$p->query("SELECT has_table_privilege(current_user,'events_core.iam_reauth_window','SELECT,INSERT,UPDATE,DELETE') OR has_table_privilege(current_user,'events_core.ticket_types','UPDATE')")->fetchColumn());
 // The helper uses fresh independent PDO connections on the same disposable test cluster, not reservation concurrency.
 $workers=[];for($i=0;$i<10;$i++){$w=proc_open([PHP_BINARY,__DIR__.'/test_visual_reauth_worker.php',$file,$actor],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($w))throw new RuntimeException('worker');$workers[]=[$w,$pipes];}
 foreach($workers as [$w,$pipes]){if(trim((string)fgets($pipes[1]))!=='READY')throw new RuntimeException('worker not ready');}
 foreach($workers as [$w,$pipes]){fwrite($pipes[0],"GO\n");fclose($pipes[0]);}
 $results=[];foreach($workers as [$w,$pipes]){$result=trim(stream_get_contents($pipes[1]));$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($w)!==0||!in_array($result,['YES','NO'],true))throw new RuntimeException('worker error');$results[]=$result;}
 check('ten independent reauth workers share five slots',count(array_filter($results,fn($v)=>$v==='YES'))===5&&count(array_filter($results,fn($v)=>$v==='NO'))===5);
 $slots=new \SoknaEvents\PgStaffAdminReauthSlots($p);check('full window stays blocked',!$slots->take($actor));
 // Expiry boundary simulated by advancing only the fixture timestamp; no real five-minute wait claimed.
 query($admin,"UPDATE iam_reauth_window SET opened_at=clock_timestamp()-interval '5 minutes 1 second' WHERE actor=?",[$actor]);check('expired synthetic window resets to one',$slots->take($actor)&&((int)query($admin,'SELECT attempts FROM iam_reauth_window WHERE actor=?',[$actor])->fetchColumn())===1);
 check('another session shares reset window',$slots->take($actor)&&((int)query($admin,'SELECT attempts FROM iam_reauth_window WHERE actor=?',[$actor])->fetchColumn())===2);
 // The new first-use installer already installed both brand modules. Verify least privilege.
 require_once __DIR__.'/../../src/BrandAppearance.php';
 $brand=new \SoknaEvents\BrandManagement(new \SoknaEvents\PgBrandGateway($p));
 $appearance=new \SoknaEvents\BrandAppearance(new \SoknaEvents\PgBrandAppearanceGateway($p),$c['media_dir']);
 $limited='99999999-9999-4999-8999-999999999999';
 query($admin,"INSERT INTO users VALUES(?,'installation','qa-limited',?,1,now())",[$limited,password_hash(bin2hex(random_bytes(24)),PASSWORD_ARGON2ID)]);
 check('brand remains denied without explicit permission',rejects(fn()=>$brand->request($limited,'read',[]),'42501')&&!$appearance->available($limited));
 $before=$brand->request($actor,'read',[]);check('active brand reads installation only',$before['revision']===1&&$before['display_name']==='Synthetic stage');
 foreach(['schedule','publish','open'] as $i=>$action)$svc->request($actor,'action',['id'=>$id,'version'=>2+$i,'action'=>$action]);
 $issue=function(string $type,string $amount)use($runtime,$sess,$id,$actor,$ring,$p){$h=$runtime->mutate($sess,$sess['csrf'],'hold',['event'=>$id,'type'=>$type,'first'=>'QA','last'=>'Fixture','phone'=>null,'source'=>'in_person','quantity'=>1,'key'=>bin2hex(random_bytes(16))],time());$runtime->mutate($sess,$sess['csrf'],'confirm',['event'=>$id,'reservation'=>$h['reservation_id'],'amount_irr'=>$amount,'method'=>'cash','reference'=>null,'key'=>bin2hex(random_bytes(16))],time());return $h['reservation_id'];};
 $delivery=new \SoknaEvents\TicketDelivery(new \SoknaEvents\PgTicketMaterialGateway($p),$ring);$old=$issue($std,'100000');$oldTicket=$delivery->retrieve($actor,['event'=>$id,'reservation'=>$old]);check('old ticket brand before change',$oldTicket['display']['brand']===$before['display_name']);
 $b=['revision'=>1,'display_name'=>'مجموعه آزمایشی جدید','product_name'=>'Events test'];$after=$brand->request($actor,'save',$b);check('new immutable profile revision',$after['revision']===2&&$after['display_name']===$b['display_name']&&$brand->request($actor,'read',[])===$after);
 check('stale revision refused',rejects(fn()=>$brand->request($actor,'save',$b),'23514'));
 check('same values do not create revision',$brand->request($actor,'save',array_replace($b,['revision'=>2]))===$after&&((int)$admin->query('SELECT count(*) FROM brand_profiles')->fetchColumn())===2);
 check('previous profile immutable and old ticket unchanged',$delivery->retrieve($actor,['event'=>$id,'reservation'=>$old])===$oldTicket&&((string)$admin->query('SELECT display_name FROM brand_profiles WHERE revision=1')->fetchColumn())===$before['display_name']);
 $new=$issue($premium,'200001');check('new ticket uses new brand',$delivery->retrieve($actor,['event'=>$id,'reservation'=>$new])['display']['brand']===$after['display_name']);
 check('only changed profile audited and no table rights',((int)$admin->query("SELECT count(*) FROM audit_events WHERE action='brand.text_changed'")->fetchColumn())===1&&!$p->query("SELECT has_table_privilege(current_user,'events_core.brand_profiles','INSERT,UPDATE,DELETE')")->fetchColumn());

 $settings=$appearance->request($actor,'read',[]);check('fresh installer includes full appearance and safe defaults',$settings['revision']===2&&$settings['palette']==='teal'&&$settings['logo_id']===null&&$settings['phone']===''&&$settings['email']==='');
 $im=imagecreatetruecolor(48,24);imagefilledrectangle($im,0,0,47,23,imagecolorallocate($im,36,82,122));ob_start();imagepng($im);$png=ob_get_clean();imagedestroy($im);
 $settingsBody=['revision'=>2,'display_name'=>$settings['display_name'],'product_name'=>$settings['product_name'],'palette'=>'navy','phone'=>'09000000000','email'=>'qa@example.invalid','logo_action'=>'replace','image'=>base64_encode($png)];
 check('limited user cannot create appearance asset',rejects(fn()=>$appearance->request($limited,'save',$settingsBody),'42501')&&scandir($c['media_dir'])===['.','..']);
 $v=$appearance->request($actor,'save',$settingsBody);$logo=$v['logo_id'];check('fresh installation stores sanitized logo and contacts',$v['revision']===3&&$v['palette']==='navy'&&$v['phone']==='09000000000'&&$v['email']==='qa@example.invalid'&&is_string($logo)&&$appearance->published()===$v);
 $jpeg=$appearance->image($logo);check('active logo reads exact verified JPEG',is_string($jpeg)&&getimagesizefromstring($jpeg)[2]===IMAGETYPE_JPEG);
 require_once __DIR__.'/../../src/VisualSnapshots.php';
 $snap=new \SoknaEvents\VisualSnapshot($c['media_dir']);$visual=new \SoknaEvents\VisualTicketDelivery(new \SoknaEvents\PgVisualTicketGateway($p),$ring,$snap);$report=new \SoknaEvents\EventReport(new \SoknaEvents\PgVisualReportGateway($p,$snap));
 $historic=$issue($std,'100000');$material=$visual->retrieve($actor,['event'=>$id,'reservation'=>$historic]);check('installed visual ticket gateway uses issued logo and palette',$material['visual']['revision']===3&&$material['visual']['palette']==='navy'&&base64_decode($material['visual']['logo_jpeg'],true)===$jpeg);
 $oldVisual=$visual->retrieve($actor,['event'=>$id,'reservation'=>$old]);check('installed visual gateway preserves legacy ticket',$oldVisual['visual']['revision']===1&&$oldVisual['visual']['logo_jpeg']===null&&array_diff_key($oldVisual,['visual'=>1])===$oldTicket);
 $summary=$report->request($actor,'summary',['event'=>$id]);check('installed visual report uses matching current appearance',$summary['visual']===$material['visual']&&$summary['finance']!==null);
 $remove=array_replace($settingsBody,['revision'=>3,'palette'=>'plum','phone'=>'','email'=>'','logo_action'=>'remove','image'=>null]);$v2=$appearance->request($actor,'save',$remove);
 check('remove publishes new revision and retains old file',$v2['revision']===4&&$v2['logo_id']===null&&$appearance->image($logo)===null&&hash_file('sha256',$c['media_dir'].'/'.$logo.'.jpg')===hash('sha256',$jpeg));
 check('new appearance does not rewrite either existing ticket',$delivery->retrieve($actor,['event'=>$id,'reservation'=>$old])===$oldTicket&&$delivery->retrieve($actor,['event'=>$id,'reservation'=>$new])['display']['brand']===$after['display_name']);
 check('appearance history and grants isolated',(int)$admin->query("SELECT count(*) FROM brand_profiles")->fetchColumn()===4&&(int)$admin->query("SELECT count(*) FROM audit_events WHERE action='brand.appearance_changed'")->fetchColumn()===2&&!$p->query("SELECT has_table_privilege(current_user,'events_core.media_assets','INSERT,UPDATE,DELETE')")->fetchColumn());
 check('installed historical visual remains intact after logo removal',$visual->retrieve($actor,['event'=>$id,'reservation'=>$historic])===$material&&$report->request($actor,'summary',['event'=>$id])['visual']['revision']===4);
 check('historical helper remains inaccessible to runtime',!$p->query("SELECT has_function_privilege(current_user,'events_core.visual_profile_snapshot(uuid,text)','EXECUTE')")->fetchColumn());
 $ok=true;
}catch(Throwable $e){fwrite(STDERR,"first-use check failed; no sensitive details\n");}
finally{foreach(['private','private2'] as $n){@unlink($root.'/'.$n.'/config.json');foreach(glob($root.'/'.$n.'/media/*.jpg') as $asset)unlink($asset);rmdir($root.'/'.$n.'/media');rmdir($root.'/'.$n.'/sessions');rmdir($root.'/'.$n);}@unlink($input);rmdir($root);}
echo json_encode(['scope'=>'fresh isolated visual first-use, IAM, tariffs, brand and visual snapshots; no recovery, checkout or host deployment','checks'=>$checks,'all_pass'=>$ok&&count($checks)===38],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
exit($ok&&count($checks)===38?0:1);
