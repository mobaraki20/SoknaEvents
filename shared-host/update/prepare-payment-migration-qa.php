<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('GITHUB_ACTIONS')!=='true')throw new RuntimeException('CI only');
require __DIR__.'/MigrationJournal.php';
use SoknaEvents\Update\MigrationJournal as M;
use SoknaEvents\Install\Installer as I;
[$script,$source,$target,$out]=$argv;
require $source.'/TransactionCore.php';require $source.'/Installer.php';
$a=file_get_contents($source.'/schema.sql');$b=file_get_contents($target.'/schema.sql');
$p=I::connect(['db_host'=>'127.0.0.1','db_port'=>getenv('DB_PORT'),'db_name'=>'sokna_pay_factory_ref','db_user'=>'events_qa','db_password'=>'disposable-ci-only']);
foreach(explode(';',preg_replace('/^--.*$/m','',$a)) as $sql)if(trim($sql)!=='')$p->exec(trim($sql));
$steps=[];foreach(M::paymentStatements($p) as $sql){$before=M::fingerprint($p);$p->exec($sql);$steps[]=['before'=>$before,'after'=>M::fingerprint($p),'sql'=>$sql];}
I::assertPaymentMigration($a,$b,$p,$steps);
file_put_contents($out,json_encode(['format'=>M::PAYMENT_FORMAT,'product'=>'sokna-events','from'=>hash('sha256',$a),'to'=>hash('sha256',$b),'steps'=>$steps],JSON_THROW_ON_ERROR));chmod($out,0600);
echo "PASS reviewed 25-to-27 plan binds actual engine fingerprints and common target schema\n";
