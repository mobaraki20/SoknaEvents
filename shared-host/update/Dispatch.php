<?php
declare(strict_types=1);
namespace SoknaEvents\Update;
use RuntimeException;
require_once __DIR__.'/FixedGate.php';
/** Immutable dispatcher can inspect or roll back even when the versioned engine is broken. */
final class Dispatch {
 public static function run(string $root,string $action,?string $archive):array{
  $slots=new Slots($root);$gate=new FixedGate($root);
  // Serialize selection and execution with a separate stable dispatch lock.
  $path=$root.'/control-dispatch.lock';if(is_link($path))throw new RuntimeException('maintenance_busy');
  $old=umask(0077);try{$lock=fopen($path,'c+b');}finally{umask($old);}
  if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if($lock)fclose($lock);throw new RuntimeException('maintenance_busy');}
  try{
   if(in_array($action,['status','rollback'],true)){
    $runtime=Slots::runtimeLock($root,true);try{if($action==='rollback')$slots->rollback();return $gate->status();}finally{flock($runtime,LOCK_UN);fclose($runtime);}
   }
   $s=$slots->state();$j=(new MigrationJournal($root))->state();$id=$s['current'];$schema=$s['schema'];
   // Probe the new engine in a fresh request, including the candidate's actual publication code.
   if($action==='probe'&&($j!==null||$s['phase']==='probing')){
    $id=$j['context']['candidate']??$s['candidate'];$m=$slots->candidateManifest($id);$schema=$m['schema'];
   }
   $components=$slots->components($id,$schema);$engine=$components['engine']??__DIR__;
   if(!defined('SOKNA_FIXED_CONTROL'))define('SOKNA_FIXED_CONTROL',__DIR__);
   require_once $engine.'/Control.php';
   return (new Control($root))->execute($action,$archive);
  }finally{flock($lock,LOCK_UN);fclose($lock);}
 }
}
