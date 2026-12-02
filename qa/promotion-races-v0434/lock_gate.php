<?php
declare(strict_types=1);
// Synthetic CI lock coordinator, never part of product.
$dsn=getenv('SOKNA_PDO_DSN');
if(getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!is_string($dsn)||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_[a-z0-9_]+$/D',$dsn))exit(2);
$p=new PDO($dsn,'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$m=new PDO($dsn,'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$p->beginTransaction();
try{
 $p->exec("SET LOCAL lock_timeout='5s'");
 $id=$argv[1]??'';if(!preg_match('/^88888888-8888-4888-8888-00000000000[1-8]$/D',$id))exit(6);
 $q=$p->prepare('SELECT id FROM events_core.events WHERE id=? FOR UPDATE');$q->execute([$id]);if(!$q->fetchColumn())exit(7);
 echo "ready\n";flush();
 foreach([1,2] as $expected){
  if(trim((string)fgets(STDIN))!=='observe')exit(3);
  $until=microtime(true)+8;$n=0;
  do{$n=(int)$m->query("SELECT count(DISTINCT pid) FROM pg_stat_activity WHERE usename='events_runtime' AND datname=current_database() AND wait_event_type='Lock' AND cardinality(pg_blocking_pids(pid))>0 AND (query LIKE 'SELECT events_core.runtime_%' OR query LIKE 'SELECT events_core.confirm_manual_reservation(%' OR query LIKE 'SELECT events_core.hold_reservation(%')")->fetchColumn();if($n>=$expected)break;usleep(25000);}while(microtime(true)<$until);
  echo $n."\n";flush();
  if($n!==$expected)exit(4);
 }
 if(trim((string)fgets(STDIN))!=='release')exit(5);
 $p->commit();echo "released\n";flush();
}finally{if($p->inTransaction())$p->rollBack();}
