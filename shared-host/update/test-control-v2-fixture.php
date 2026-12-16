<?php
declare(strict_types=1);
// Disposable test driver: each invocation is a fresh PHP request/class context.
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('GITHUB_ACTIONS')!=='true')throw new RuntimeException('fixture only');
[$script,$op,$root]=$argv;
use SoknaEvents\Update\ControlAnchor;
function output(array $v):never{echo json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;}
if($op==='v2'||$op==='runtime'||$op==='lock'||$op==='v2-rescue'){
 require $root.'/control/ControlAnchor.php';$a=new ControlAnchor($root);
 try{
  if($op==='v2'){$a->authorize($argv[3],'https://upgrade.invalid','');output(['ok'=>true,'status'=>$a->run($argv[4],$argv[5]??null)]);}
  if($op==='lock'){$lock=ControlAnchor::runtimeLock($root,false);touch($argv[3]);for($i=0;$i<1000&&!is_file($argv[4]);$i++)usleep(10000);fclose($lock);output(['ok'=>true]);}
  if($op==='runtime'){$lock=ControlAnchor::runtimeLock($root,false);$dir=$a->activeDir();require $dir.'/Slots.php';$s=new \SoknaEvents\Update\Slots($root);$core=$s->activeCore();output(['ok'=>true,'control'=>basename($dir),'core'=>basename(dirname($core)),'schema'=>$s->state()['schema']]);}
  // Immutable rescue cannot include the selected candidate, even when it is broken.
  require $root.'/control/FixedGate.php';(new \SoknaEvents\Update\FixedGate($root))->authorize($argv[3],'https://upgrade.invalid','');require $root.'/control/EmergencyExport.php';$r=\SoknaEvents\Update\EmergencyExport::export($root,$argv[4],$argv[5]);if(!copy($r['path'],$argv[6]))throw new RuntimeException('fixture export');chmod($argv[6],0600);\SoknaEvents\Recovery\Maintenance::clean($r['work']);output(['ok'=>true,'schema'=>$r['schema'],'sha256'=>hash_file('sha256',$argv[6])]);
 }catch(Throwable $e){output(['ok'=>false,'error'=>$e->getMessage()]);}
}
// Only the disposable test root receives a synthetic future table. This proves
// the immutable rescue transports a future authenticated catalog, not generic SQL restore.
if($op==='future-capture'){
 $dir=$argv[3];require $dir.'/TransactionCore.php';require $dir.'/Installer.php';require $dir.'/BackupWorker.php';
 $i=new \SoknaEvents\Install\Installer($root);$cfg=$i->readPrivate('config.json');[$p]=$i::installedConnection($cfg,$root.'/core/schema.sql');
 $p->exec('CREATE TABLE qa_control_extension (id INT NOT NULL PRIMARY KEY, label VARCHAR(40) NOT NULL) ENGINE=InnoDB');$p->exec("INSERT INTO qa_control_extension VALUES (1,'Synthetic future table')");
 $cfg['schema']=hash_file('sha256',$dir.'/schema.sql');$r=\SoknaEvents\Recovery\BackupWorker::recoveryPoint($p,$root,$cfg);$s=json_decode(file_get_contents($root.'/control-state.json'),true,16,JSON_THROW_ON_ERROR);$s['recovery']=['name'=>$r['receipt']['name'],'sha256'=>$r['receipt']['sha256']];\SoknaEvents\Recovery\Maintenance::writePrivate($root.'/control-state.json',$s,true);output(['schema'=>$cfg['schema'],'tables'=>(int)$p->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()]);
}
if($op==='future-inspect'){
 require $root.'/rescue/TicketKeyring.php';require $root.'/rescue/BusinessSnapshot.php';$schema=file_get_contents($argv[3]);$work=$argv[4];$plain=$work.'/portable.zip';
 \SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($argv[5],$plain,$argv[6]);
 $d=\SoknaEvents\Recovery\BusinessSnapshot::inspectRescue($plain,$schema,'shared-host-first-use-qa1');
 $local=file_get_contents($root.'/core/schema.sql');
 if(!is_string($local)||hash('sha256',$local)===hash('sha256',$schema))throw new RuntimeException('fixture schema identity');
 try{\SoknaEvents\Recovery\BusinessSnapshot::inspect($plain,$local,'shared-host-first-use-qa1');$ordinary=false;}catch(Throwable){$ordinary=true;}
 $matching=\SoknaEvents\Recovery\BusinessSnapshot::inspect($plain,$schema,'shared-host-first-use-qa1')===$d;
 $z=new ZipArchive();if($z->open($plain,ZipArchive::RDONLY)!==true)throw new RuntimeException('fixture');$rows=$z->getFromName('db/qa_control_extension.rows');$z->close();
 output(['tables'=>count($d['tables']),'rows'=>json_decode(trim($rows),true),'ordinary_restore_rejected'=>$ordinary,'matching_contract_accepted'=>$matching]);
}
require __DIR__.'/../seating/fixed-upgrade-fixture.php';
