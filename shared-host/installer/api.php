<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
try{
 [$origin,$prefix]=sokna_route();$root=sokna_root();$i=sokna_load($root);
 if(!$i->installed())throw new RuntimeException('not_installed');$cfg=$i->readPrivate('config.json');
 if($cfg['release']!==$i::RELEASE||$cfg['origin']!==$origin||$cfg['prefix']!==$prefix)throw new RuntimeException('configuration');
 require_once $root.'/core/PortableWeb.php';
 require_once $root.'/core/BackupWorker.php';
 $exclusive=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)===$prefix.'/api/maintenance/backup';
 $runtimeLock=\SoknaEvents\Recovery\Maintenance::lock($root,$exclusive);
 $p=$i::connect($cfg['db']);$c=new \SoknaEvents\SharedHost\TransactionCore($p);
 $ring=new \SoknaEvents\TicketKeyring($cfg['keys'],'initial');
 (new \SoknaEvents\SharedHost\PortableWeb($c,$ring,$origin,$prefix,$root.'/sessions',$root.'/media',$cfg['dummy'],$cfg['rate'],function(string $password,string $mode)use($p,$root,$cfg,$runtimeLock){$r=$mode==='automatic'?\SoknaEvents\Recovery\BackupWorker::exportAutomatic($root,$cfg,$password):\SoknaEvents\Recovery\Maintenance::capture($p,$root,$cfg,$password);if(isset($r['work']))register_shutdown_function(fn()=>\SoknaEvents\Recovery\Maintenance::clean($r['work']));flock($runtimeLock,LOCK_UN);return $r;},fn()=>\SoknaEvents\Recovery\BackupWorker::status($root)))->serve();
}catch(Throwable){http_response_code(503);header('Cache-Control: no-store');header('Content-Type: application/json');echo '{"error":"unavailable"}';}
