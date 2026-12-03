<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');
if(is_dir(dirname(__DIR__).'/control')){fwrite(STDERR,"use_fixed_worker\n");exit(1);}
require_once __DIR__.'/TransactionCore.php';
require_once __DIR__.'/Installer.php';
require_once __DIR__.'/BackupWorker.php';
try{$root=realpath(dirname(__DIR__));if(!$root)throw new RuntimeException('private root');$state=\SoknaEvents\Recovery\BackupWorker::run($root);echo $state."\n";exit($state==='busy'?75:0);}catch(Throwable){fwrite(STDERR,"backup_failed\n");exit(1);}
