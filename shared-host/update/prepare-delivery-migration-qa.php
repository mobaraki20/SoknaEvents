<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('GITHUB_ACTIONS')!=='true')throw new RuntimeException('CI only');
require __DIR__.'/MigrationJournal.php';
use SoknaEvents\Update\MigrationJournal as M;use SoknaEvents\Install\Installer as I;
[$script,$source,$target,$out,$token]=$argv;
require $source.'/core/TransactionCore.php';require $source.'/core/Installer.php';
$a=file_get_contents($source.'/core/schema.sql');$b=file_get_contents($target.'/core/schema.sql');
$db=['db_host'=>'127.0.0.1','db_port'=>getenv('DB_PORT'),'db_name'=>'sokna_delivery_factory_ref','db_user'=>'events_qa','db_password'=>'disposable-ci-only'];
$i=new I($source);$i->run($db+['admin_user'=>'qa-manager','admin_password'=>bin2hex(random_bytes(20)),'brand'=>'QA reference'],file_get_contents($token),'https://ref.invalid','',$a);
[$p]=I::installedConnection($i->readPrivate('config.json'),$source.'/core/schema.sql');
$before=M::fingerprint($p);$p->exec(M::DELIVERY_SQL);$steps=[['before'=>$before,'after'=>M::fingerprint($p),'sql'=>M::DELIVERY_SQL]];
I::assertDeliveryMigration($a,$b,$p,$steps);
file_put_contents($out,json_encode(['format'=>M::DELIVERY_FORMAT,'product'=>'sokna-events','from'=>hash('sha256',$a),'to'=>hash('sha256',$b),'steps'=>$steps],JSON_THROW_ON_ERROR));chmod($out,0600);
echo "PASS reviewed 27-to-28 additive plan binds actual engine fingerprints\n";
