<?php
declare(strict_types=1);
// Disposable test subprocess. Never shipped in a package.
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('GITHUB_ACTIONS')!=='true')throw new RuntimeException('CI only');
require __DIR__.'/../phase1/TransactionCore.php';
use SoknaEvents\SharedHost\TransactionCore;
[$script,$dir,$channel]=$argv;
if(!in_array($channel,['staff','public'],true))throw new RuntimeException('fixture channel');
$fixture=json_decode(file_get_contents($dir.'/'.$channel.'.json'),true,16,JSON_THROW_ON_ERROR);
$p=new PDO('mysql:host=127.0.0.1;port='.getenv('DB_PORT').';dbname=sokna_venue_qa;charset=utf8mb4','events_qa','disposable-ci-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$g=new TransactionCore($p,true,true);touch($dir.'/'.$channel.'.ready');$deadline=microtime(true)+10;
while(!is_file($dir.'/start')){if(microtime(true)>$deadline)throw new RuntimeException('fixture timeout');usleep(1000);}
try{if($channel==='public')$g->holdPublic($fixture['phone'],$fixture['body']);else $g->holdStandard($fixture['actor'],$fixture['epoch'],$fixture['body']);echo 'held';}
catch(RuntimeException $e){if($e->getMessage()!=='place unavailable')throw $e;echo 'capacity';}
