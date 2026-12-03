<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');
require_once __DIR__.'/Slots.php';
try{
 $root=realpath(dirname(__DIR__));if(!$root)throw new RuntimeException('root');
 $lock=\SoknaEvents\Update\Slots::runtimeLock($root,true);
 try{
  $dir=(new \SoknaEvents\Update\Slots($root))->activeCore();
  require_once $dir.'/TransactionCore.php';require_once $dir.'/Installer.php';require_once $dir.'/BackupWorker.php';
  $status=\SoknaEvents\Recovery\BackupWorker::run($root,$lock);
 }finally{flock($lock,LOCK_UN);fclose($lock);}
 echo $status."\n";exit($status==='busy'?75:0);
}catch(Throwable){fwrite(STDERR,"backup_failed\n");exit(1);}
