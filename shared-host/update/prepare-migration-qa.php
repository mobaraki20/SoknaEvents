<?php
declare(strict_types=1);
// Factory qualification only, never included in the product.
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('GITHUB_ACTIONS')!=='true')throw new RuntimeException('CI only');
require __DIR__.'/MigrationJournal.php';
use SoknaEvents\Update\MigrationJournal as M;
$source=$argv[1];$candidate=$argv[2];$out=$argv[3];
$schema=file_get_contents($source.'/schema.sql');
$p=new PDO('mysql:host=127.0.0.1;port='.getenv('DB_PORT').';dbname=sokna_migration_ref','events_qa','disposable-ci-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
foreach(explode(';',preg_replace('/^--.*$/m','',$schema)) as $sql)if(trim($sql)!=='')$p->exec(trim($sql));
$steps=[];foreach(['ALTER TABLE payment_entries ADD COLUMN qa_migration_note VARCHAR(40) NULL','ALTER TABLE audit_events ADD COLUMN qa_migration_flag INT NULL'] as $sql){
 $before=M::fingerprint($p);$p->exec($sql);$steps[]=['before'=>$before,'after'=>M::fingerprint($p),'sql'=>$sql];$schema.="\n".$sql.";\n";
}
file_put_contents($candidate.'/schema.sql',$schema);
$m=['format'=>M::FORMAT,'product'=>'sokna-events','from'=>hash_file('sha256',$source.'/schema.sql'),'to'=>hash('sha256',$schema),'steps'=>$steps];
file_put_contents($out,json_encode($m,JSON_THROW_ON_ERROR));chmod($out,0600);
echo "Qualified engine-specific additive plan built from full schema\n";
