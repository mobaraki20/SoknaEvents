<?php
declare(strict_types=1);
namespace SoknaEvents\Update;
use RuntimeException;use PDO;
require_once (defined('SOKNA_FIXED_CONTROL')?SOKNA_FIXED_CONTROL:__DIR__).'/Slots.php';require_once (defined('SOKNA_FIXED_CONTROL')?SOKNA_FIXED_CONTROL:__DIR__).'/MigrationJournal.php';
/** Fixed control coordinates signed plan, actual DB, version pointer, and config.
 * All methods are invoked under the exclusive runtime lock. */
final class MigrationControl {
 private Slots $slots;private MigrationJournal $journal;
 public function __construct(private string $root){$this->slots=new Slots($root);$this->journal=new MigrationJournal($root);}
 private function context(array $cfg,array $m):array{
  $stable=$cfg;unset($stable['schema']);
  return ['candidate'=>$m['release'],'sequence'=>$m['sequence'],'manifest'=>hash('sha256',json_encode($m,JSON_THROW_ON_ERROR)),'installation'=>hash('sha256',json_encode($stable,JSON_THROW_ON_ERROR))];
 }
 private function load(array $cfg,array $m):array{
  $dir=$this->slots->verifySlot($m['release'],$m['schema'])['path'];
  require_once $dir.'/TransactionCore.php';require_once $dir.'/Installer.php';require_once $dir.'/BackupWorker.php';
  $p=\SoknaEvents\Install\Installer::connectSchema($cfg['db'],file_get_contents($dir.'/schema.sql'),$m['schema']);if($p->query('SELECT DATABASE()')->fetchColumn()!==$cfg['db']['db_name'])throw new RuntimeException('database identity');
  return [$p,$dir];
 }
 /** The same source, fingerprint and exact DDL checks serve inspect and prepare.
  * Preview performs no writes; prepare alone creates the recovery point and journal. */
 private function validateSource(array $cfg,array $m,string $targetSchema,bool $routine):array{
  $s=$this->slots->state();if($cfg['schema']!==$s['schema']||$m['source_schema']!==$s['schema']||$m['from']!==$s['current']||hash('sha256',$targetSchema)!==$m['schema'])throw new RuntimeException('migration contract');
  $dir=$this->slots->activeCore();require_once $dir.'/TransactionCore.php';require_once $dir.'/Installer.php';
  [$p]=\SoknaEvents\Install\Installer::installedConnection($cfg,$dir.'/schema.sql');
  $plan=$this->journal->validatePlan($m['plan'],base64_decode($m['plan_sig'],true),$m['source_schema'],$m['schema']);
  if(MigrationJournal::fingerprint($p)!==$plan['steps'][0]['before'])throw new RuntimeException('schema drift');
  $sourceSchema=file_get_contents($dir.'/schema.sql');
  if($plan['format']===MigrationJournal::PAYMENT_FORMAT){
   \SoknaEvents\Install\Installer::assertPaymentMigration($sourceSchema,$targetSchema,$p,$plan['steps']);
   if(array_column($plan['steps'],'sql')!==MigrationJournal::paymentStatements($p))throw new RuntimeException('payment schema contract');
  }elseif($plan['format']===MigrationJournal::DELIVERY_FORMAT){
   \SoknaEvents\Install\Installer::assertDeliveryMigration($sourceSchema,$targetSchema,$p,$plan['steps']);
  }elseif($plan['format']===MigrationJournal::VENUE_FORMAT){
   \SoknaEvents\Install\Installer::assertVenueMigration($sourceSchema,$targetSchema,$p,$plan['steps']);
  }elseif($plan['format']===MigrationJournal::ALLOCATION_FORMAT){
   \SoknaEvents\Install\Installer::assertAllocationMigration($sourceSchema,$targetSchema,$p,$plan['steps']);
  }elseif($routine||(defined(MigrationJournal::class.'::CRM_FORMAT')&&$plan['format']===MigrationJournal::CRM_FORMAT)){
   \SoknaEvents\Install\Installer::assertAdditiveMigration($sourceSchema,$targetSchema,$p,$plan['steps']);
  }
  return [$p,$plan,$dir];
 }
 public function inspect(array $cfg,array $m,string $targetSchema):array{
  if($this->slots->state()['phase']!=='ready'||$this->journal->state()!==null)throw new RuntimeException('pending update');
  [, $plan]=$this->validateSource($cfg,$m,$targetSchema,true);
  return ['steps'=>count($plan['steps'])];
 }
 public function prepare(array $cfg,array $m):void{
  $s=$this->slots->state();if($s['phase']!=='staged'||$s['candidate']!==$m['release'])throw new RuntimeException('migration contract');
  $target=$this->slots->verifySlot($m['release'],$m['schema'])['path'];
  [$p,$plan,$dir]=$this->validateSource($cfg,$m,file_get_contents($target.'/schema.sql'),false);
  if($plan['format']===MigrationJournal::PAYMENT_FORMAT){
   // Fail before DDL if a conflicting reserved actor already exists.
   $p->beginTransaction();try{\SoknaEvents\Install\Installer::ensureAuditPrincipal($p);}finally{$p->rollBack();}
  }
  require_once $dir.'/BackupWorker.php';
  $r=\SoknaEvents\Recovery\BackupWorker::recoveryPoint($p,$this->root,$cfg);
  $this->journal->start($p,$m['plan'],base64_decode($m['plan_sig'],true),$m['source_schema'],$m['schema'],$r['receipt'],$this->context($cfg,$m));
 }
 public function advance(array $cfg):void{
  $j=$this->journal->state();if(!$j||$j['phase']!=='checkpoint')throw new RuntimeException('migration requires reconciliation');
  $m=$this->slots->candidateManifest($j['context']['candidate']);if($this->context($cfg,$m)!==$j['context']||$cfg['schema']!==$j['from'])throw new RuntimeException('migration identity');
  [$p]=$this->load($cfg,$m);$this->journal->step($p,$m['plan'],base64_decode($m['plan_sig'],true));
 }
 public function publish(array $cfg):void{
  $j=$this->journal->state();if(!$j||$j['phase']!=='schema_complete')throw new RuntimeException('migration requires reconciliation');
  $m=$this->slots->candidateManifest($j['context']['candidate']);if($this->context($cfg,$m)!==$j['context']||!in_array($cfg['schema'],[$j['from'],$j['to']],true))throw new RuntimeException('migration identity');
  [$p,$dir]=$this->load($cfg,$m);
  if(MigrationJournal::fingerprint($p)!==$j['fingerprint'])throw new RuntimeException('schema drift');
  $point=$this->root.'/backups/'.$j['recovery']['name'];
  if(!is_file($point)||is_link($point)||hash_file('sha256',$point)!==$j['recovery']['sha256'])throw new RuntimeException('recovery point');
  require_once $dir.'/PortableWeb.php';
  $paymentSchema=\SoknaEvents\Install\Installer::schemaHasPayment(file_get_contents($dir.'/schema.sql'));
  // A CRM target must have the complete signed installed catalog before reopening.
  $crm=defined(MigrationJournal::class.'::CRM_TARGET_SCHEMA')&&$j['to']===MigrationJournal::CRM_TARGET_SCHEMA;
  $targetCfg=$cfg;$targetCfg['schema']=$j['to'];
  $allocated=false;
  if($crm){
   [$p,$paymentSchema,$allocated]=\SoknaEvents\Install\Installer::installedConnection($targetCfg,$dir.'/schema.sql');
   if(!$paymentSchema||!$allocated||(int)$p->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==33)throw new RuntimeException('CRM schema contract');
  }
  $core=new \SoknaEvents\SharedHost\TransactionCore($p,$paymentSchema,$allocated);
  // A journaled migration remains closed until the complete schema and reserved
  // principal are present. Payment provider routes are not activated here.
  if($paymentSchema){
   $p->beginTransaction();try{\SoknaEvents\Install\Installer::ensureAuditPrincipal($p);$p->commit();}catch(\Throwable $e){if($p->inTransaction())$p->rollBack();throw $e;}
  }
  $p->exec('SET TRANSACTION READ ONLY');$p->beginTransaction();
  try{
   $brand=$core->publishedBrand();$events=$core->publishedEvents();
   if(!isset($brand['display_name'])||!is_array($events)||(int)$p->query('SELECT COUNT(*) FROM users')->fetchColumn()<1)throw new RuntimeException('health failed');
   $p->rollBack();
  }finally{if($p->inTransaction())$p->rollBack();}
  if($paymentSchema&&is_file($dir.'/CustomerRuntime.php')){require_once $dir.'/CustomerRuntime.php';\SoknaEvents\OtpLab\CustomerRuntime::provision($this->root);}
  // A verified post-DDL recovery point is required before CRM publication.
  // The source pin remains protected by the journal; no automatic code rollback.
  if($crm){
   $post=\SoknaEvents\Recovery\BackupWorker::recoveryPoint($p,$this->root,$targetCfg);
   if(($post['receipt']['schema']??null)!==$j['to']||($post['receipt']['verified']??null)!==true)throw new RuntimeException('CRM recovery point');
   \SoknaEvents\Recovery\BackupWorker::rememberPostMigration($this->root,$targetCfg,$post['receipt']);
  }
  // The journal blocks runtime even if interruption occurs between these writes.
  $cfg['schema']=$j['to'];\SoknaEvents\Recovery\Maintenance::writePrivate($this->root.'/config.json',$cfg,true);
  $this->slots->publishMigrated($j);
  $this->journal->close($p,$j);
 }
}
