<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
try{
 [$origin,$prefix]=sokna_route();$root=sokna_root();
 $exclusive=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)===$prefix.'/api/maintenance/backup';
 if(sokna_has_control($root)){require_once sokna_fixed($root,'Slots.php');$runtimeLock=\SoknaEvents\Update\Slots::runtimeLock($root,$exclusive);}
 else{require_once $root.'/core/Maintenance.php';$runtimeLock=\SoknaEvents\Recovery\Maintenance::lock($root,$exclusive);}
 $core=sokna_core($root);$i=sokna_load($root,$core);
 if(!$i->installed())throw new RuntimeException('not_installed');$cfg=$i->readPrivate('config.json');
 if($cfg['release']!==$i::RELEASE||$cfg['origin']!==$origin||$cfg['prefix']!==$prefix||!is_string($cfg['schema']??null)||hash_file('sha256',$core.'/schema.sql')!==$cfg['schema'])throw new RuntimeException('configuration');
 require_once $core.'/PortableWeb.php';
 require_once $core.'/BackupWorker.php';
 $p=$i::connect($cfg['db']);$c=new \SoknaEvents\SharedHost\TransactionCore($p);
 $ring=new \SoknaEvents\TicketKeyring($cfg['keys'],'initial');
 (new \SoknaEvents\SharedHost\PortableWeb($c,$ring,$origin,$prefix,$root.'/sessions',$root.'/media',$cfg['dummy'],$cfg['rate'],function(string $password,string $mode)use($p,$root,$cfg,$runtimeLock){$r=$mode==='automatic'?\SoknaEvents\Recovery\BackupWorker::exportAutomatic($root,$cfg,$password):\SoknaEvents\Recovery\Maintenance::capture($p,$root,$cfg,$password);if(isset($r['work']))register_shutdown_function(fn()=>\SoknaEvents\Recovery\Maintenance::clean($r['work']));flock($runtimeLock,LOCK_UN);return $r;},fn()=>\SoknaEvents\Recovery\BackupWorker::status($root)))->serve();
}catch(Throwable){http_response_code(503);header('Cache-Control: no-store');header('Content-Type: application/json');echo '{"error":"unavailable"}';}
