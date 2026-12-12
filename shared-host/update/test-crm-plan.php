<?php
declare(strict_types=1);
// No database or production material: exact signed CRM plan contract only.
require __DIR__.'/MigrationJournal.php';
use SoknaEvents\Update\MigrationJournal as M;
function must(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
$root=sys_get_temp_dir().'/crm-plan-'.bin2hex(random_bytes(12));
if(!mkdir($root,0700))throw new RuntimeException('fixture root');
$key=sodium_crypto_sign_keypair();$sk=sodium_crypto_sign_secretkey($key);
try{
 $trust=$root.'/release-trust.pub';
 file_put_contents($trust,base64_encode(sodium_crypto_sign_publickey($key)));chmod($trust,0600);
 $j=new M($root);
 $rawDdl=file_get_contents(__DIR__.'/../phase1/contact-profiles-migration.sql');
 $ddl=array_values(array_filter(array_map('trim',explode(';',preg_replace('/^--.*$/m','',$rawDdl)))));
 must($ddl===M::CRM_TABLES,'fixed CRM SQL exactly matches additive product schema');
 $a=hash('sha256','fixture source fingerprint');$b=hash('sha256','fixture intermediate fingerprint');$c=hash('sha256','fixture target fingerprint');
 $plan=['format'=>M::CRM_FORMAT,'product'=>'sokna-events','from'=>M::CRM_SOURCE_SCHEMA,'to'=>M::CRM_TARGET_SCHEMA,'steps'=>[['before'=>$a,'after'=>$b,'sql'=>$ddl[0]],['before'=>$b,'after'=>$c,'sql'=>$ddl[1]]]];
 $validate=function(array $p,?string $sig=null)use($j,$sk):array{
  $raw=json_encode($p,JSON_THROW_ON_ERROR);
  return $j->validatePlan($raw,$sig??sodium_crypto_sign_detached($raw,$sk),$p['from'],$p['to']);
 };
 $reject=function(array $p,string $reason,string $label,?string $sig=null)use($validate):void{
  try{$validate($p,$sig);}catch(RuntimeException $e){must($e->getMessage()===$reason,$label);return;}
  throw new RuntimeException('unexpected success: '.$label);
 };
 must($validate($plan)===$plan,'exact two-step signed CRM plan accepted');
 $reject($plan,'migration signature','invalid signature rejected',str_repeat('x',64));
 $p=$plan;$p['from']=hash('sha256','wrong source');$reject($p,'migration contract','wrong source schema rejected even when signed');
 $p=$plan;$p['to']=hash('sha256','wrong target');$reject($p,'migration contract','wrong target schema rejected even when signed');
 $p=$plan;$p['steps'][0]['sql']=$ddl[1];$reject($p,'unsupported DDL','wrong table order rejected');
 $p=$plan;$p['steps'][1]['sql'].='; DROP TABLE reservations';$reject($p,'unsupported DDL','appended destructive SQL rejected');
 $p=$plan;$p['steps'][0]['sql']=str_replace('INDEX contact_phone','UNIQUE INDEX contact_phone',$ddl[0]);$reject($p,'unsupported DDL','changed phone uniqueness rejected');
 $p=$plan;array_pop($p['steps']);$reject($p,'migration contract','missing step rejected');
 $p=$plan;$p['steps'][]=['before'=>$c,'after'=>hash('sha256','extra'),'sql'=>$ddl[1]];$reject($p,'migration contract','extra step rejected');
 $p=$plan;$p['steps'][1]['before']=$a;$reject($p,'migration step','discontinuous fingerprint rejected');
 $p=$plan;$p['format']=M::FORMAT;$reject($p,'unsupported DDL','generic migration still forbids CREATE TABLE');
 $p=$plan;$p['format']=M::FORMAT;$p['steps']=[['before'=>$a,'after'=>$b,'sql'=>'ALTER TABLE event_media ADD COLUMN display_text VARCHAR(999) NULL']];
 must($validate($p)===$p,'existing narrow generic ALTER contract preserved');
 echo "CRM_PLAN_CONTRACT_PASS; NO DATABASE OR PRODUCTION MIGRATION\n";
}finally{sodium_memzero($sk);sodium_memzero($key);if(is_file($root.'/release-trust.pub'))unlink($root.'/release-trust.pub');rmdir($root);}
