<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');
try{
 $root=realpath(dirname(__DIR__));if(!$root)throw new RuntimeException('root');
 if(is_file(__DIR__.'/ControlAnchor.php')||file_exists($root.'/control-state.json')||is_link($root.'/control-state.json')){require_once __DIR__.'/ControlAnchor.php';$anchor=new \SoknaEvents\Update\ControlAnchor($root);$lock=\SoknaEvents\Update\ControlAnchor::runtimeLock($root,true);}
 else{require_once __DIR__.'/Slots.php';$anchor=null;$lock=\SoknaEvents\Update\Slots::runtimeLock($root,true);}
 try{
  if($anchor!==null)require_once $anchor->activeDir().'/Slots.php';$dir=(new \SoknaEvents\Update\Slots($root))->activeCore();
  require_once $dir.'/TransactionCore.php';require_once $dir.'/Installer.php';require_once $dir.'/BackupWorker.php';
  $status=\SoknaEvents\Recovery\BackupWorker::run($root,$lock);
 }finally{flock($lock,LOCK_UN);fclose($lock);}
 echo $status."\n";exit($status==='busy'?75:0);
}catch(Throwable){fwrite(STDERR,"backup_failed\n");exit(1);}
