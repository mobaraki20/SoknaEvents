<?php
declare(strict_types=1);
namespace SoknaEvents\SmsLab;
use RuntimeException;use SoknaEvents\Recovery\Maintenance;use SoknaEvents\OtpLab\OtpSmsSender;
use SoknaEvents\Payment\{CustomerPayment,ZarinpalGateway,AlternatePaymentGateway};use SoknaEvents\SharedHost\TransactionCore;use SoknaEvents\TicketKeyring;
require_once __DIR__.'/OtpSmsSender.php';
require_once __DIR__.'/KavenegarTicketGateway.php';
require_once __DIR__.'/TicketSmsService.php';
require_once __DIR__.'/ZarinpalGateway.php';
require_once __DIR__.'/CustomerPayment.php';
/** One private operator settings file. Staging and enabling are separate.
 * Live qualification is a RELEASE decision, never supplied by an HTTP client.
 * No real transaction or message is permitted by this QA release. */
final class ProviderSettings {
 public const TICKET_SMS_POLICY_ABI=1;
 private const QUALIFIED=['sms'=>false,'payment'=>false];
 public function __construct(private string $root){
  if(realpath($root)!==$root||!is_dir($root)||is_link($root)||(fileperms($root)&0077)!==0)throw new RuntimeException('provider configuration');
 }
 public static function qualified(string $kind):bool{return self::QUALIFIED[$kind]??false;}
 private static function fields(array $b,array $names):void{if(count($b)!==count($names)||array_diff($names,array_keys($b)))throw new RuntimeException('invalid fields');}
 private function path():string{return $this->root.'/providers.json';}
 private function policyPath():string{return $this->root.'/ticket-sms-policy.json';}
 /** Keep the historical provider envelope unchanged. Bind policy to the exact
  * settings revision: older code may change providers but cannot carry consent
  * forward to a different configuration. Invalid policy affects ticket SMS only. */
 private static function configDigest(array $v):string{
  unset($v['ticket_sms_enabled']);return hash('sha256',json_encode($v,JSON_THROW_ON_ERROR));
 }
 private function policy(array $v):array{
  $p=$this->policyPath();
  if(!file_exists($p)&&!is_link($p))return ['enabled'=>($v['ticket_sms_enabled']??false)===true,'attention'=>false];
  try{
   if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>1024)throw new RuntimeException('ticket policy');
   $s=json_decode(file_get_contents($p),true,8,JSON_THROW_ON_ERROR);
   if(!is_array($s))throw new RuntimeException('ticket policy');self::fields($s,['format','provider_sha256','enabled']);
   if($s['format']!==1||!is_bool($s['enabled'])||!self::digest($s['provider_sha256'])||!hash_equals($s['provider_sha256'],self::configDigest($v)))throw new RuntimeException('ticket policy');
   return ['enabled'=>$s['enabled']&&$v['sms']!==null,'attention'=>false];
  }catch(\Throwable){return ['enabled'=>false,'attention'=>true];}
 }
 /** Under the existing exclusive runtime lock. Stage policy first, then commit
  * the provider revision atomically. An interrupted write cannot enable SMS
  * against the previous revision; explicit re-selection repairs a stale policy. */
 private function save(array $v,bool $enabled,bool $writePolicy):void{
  unset($v['ticket_sms_enabled']);$v['version']++;
  if($writePolicy)Maintenance::writePrivate($this->policyPath(),['format'=>1,'provider_sha256'=>self::configDigest($v),'enabled'=>$enabled],true);
  Maintenance::writePrivate($this->path(),$v,true);
 }
 private static function credentials(string $kind,array $b):void{
  if($kind==='sms'){
   if(isset($b['provider'])&&$b['provider']!=='kavenegar'){if(!is_string($b['provider']))throw new RuntimeException('invalid provider');AlternateSmsGateway::validate($b['provider'],$b);return;}
   if(isset($b['provider']))unset($b['provider']);
   self::fields($b,['api_key','otp_template','sender']);
   foreach($b as $v)if(!is_string($v))throw new RuntimeException('invalid fields');
   OtpSmsSender::validate($b['api_key'],$b['otp_template']);
   if(!preg_match('/^[0-9]{5,20}$/D',$b['sender']))throw new RuntimeException('invalid sender');
  }elseif($kind==='payment'){
   if(isset($b['provider'])&&$b['provider']!=='zarinpal'){self::fields($b,['provider','api_key']);if(!is_string($b['provider'])||!is_string($b['api_key']))throw new RuntimeException('invalid provider');AlternatePaymentGateway::validate($b['provider'],$b['api_key']);return;}
   if(isset($b['provider']))unset($b['provider']);
   self::fields($b,['merchant_id']);if(!is_string($b['merchant_id'])||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$b['merchant_id']))throw new RuntimeException('invalid merchant');
  }else throw new RuntimeException('invalid provider');
 }
 private function read():array{
  $p=$this->path();if(!file_exists($p)&&!is_link($p))return ['format'=>1,'version'=>0,'sms'=>null,'payment'=>null];
  if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>8192)throw new RuntimeException('provider configuration');
  $v=json_decode(file_get_contents($p),true,16,JSON_THROW_ON_ERROR);
  if(!is_array($v))throw new RuntimeException('provider configuration');
  if(array_key_exists('ticket_sms_enabled',$v)){self::fields($v,['format','version','sms','payment','ticket_sms_enabled']);if(!is_bool($v['ticket_sms_enabled']))throw new RuntimeException('provider configuration');}else self::fields($v,['format','version','sms','payment']);
  if($v['format']!==1||!is_int($v['version'])||$v['version']<1||$v['version']>=2147483647)throw new RuntimeException('provider configuration');
  foreach(['sms','payment'] as $kind)if($v[$kind]!==null){
   $x=$v[$kind];if(!is_array($x))throw new RuntimeException('provider configuration');
   self::fields($x,['credentials','enabled']);
   if(!is_array($x['credentials'])||!is_bool($x['enabled']))throw new RuntimeException('provider configuration');
   self::credentials($kind,$x['credentials']);
  }
  return $v;
 }
 private function installationState():array{
  $p=$this->root.'/install-state.json';
  if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>65536)throw new RuntimeException('provider configuration');
  $v=json_decode(file_get_contents($p),true,16,JSON_THROW_ON_ERROR);
  if(!is_array($v)||!in_array($v['phase']??null,['seeded','restored'],true))throw new RuntimeException('provider configuration');
  return $v;
 }
 private static function date(mixed $v):bool{
  return is_string($v)&&preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/D',$v)&&strtotime($v)!==false&&gmdate('c',strtotime($v))===$v;
 }
 private static function digest(mixed $v):bool{return is_string($v)&&preg_match('/^[a-f0-9]{64}$/D',$v);}
 private static function recoverySource(array $state):array{
  $source=$state['recovery_source']??null;
  if($source===null)return ['archive_sha256'=>null,'snapshot_started_at'=>null,'snapshot_finished_at'=>null,'restored_at'=>null];
  if(!is_array($source))throw new RuntimeException('provider configuration');
  self::fields($source,['archive_sha256','snapshot_started_at','snapshot_finished_at','restored_at']);
  if(!self::digest($source['archive_sha256'])||!self::date($source['restored_at'])||($source['snapshot_started_at']!==null&&(!self::date($source['snapshot_started_at'])||!self::date($source['snapshot_finished_at'])||$source['snapshot_started_at']>$source['snapshot_finished_at'])))throw new RuntimeException('provider configuration');
  return $source;
 }
 private static function sourceId(array $state):string{
  return hash('sha256',json_encode([$state['schema']??null,$state['release']??null,self::recoverySource($state)],JSON_THROW_ON_ERROR));
 }
 private static function receiptValid(array $state):bool{
  $r=$state['recovery_review']??null;
  if(!is_array($r)||($r['mode']??null)!=='manager_attested_statement_comparison'||($r['source_id']??null)!==self::sourceId($state))return false;
  foreach(['ledger_sha256','payment_statement_sha256','sms_statement_sha256','findings_sha256'] as $k)if(!self::digest($r[$k]??null))return false;
  $findings=self::findings($state);if(self::openFindings($findings)||!hash_equals($r['findings_sha256'],hash('sha256',json_encode($findings,JSON_THROW_ON_ERROR))))return false;
  return self::date($r['confirmed_at']??null)&&self::date($r['covered_through']??null)&&is_string($r['actor']??null)&&($r['external_unmatched']??null)===0&&($r['source_stopped']??null)===true&&($r['all_accounts']??null)===true;
 }
 private function restored():bool{
  $s=$this->installationState();
  return $s['phase']!=='seeded'&&!self::receiptValid($s);
 }
 /** A read-only local inventory; does not manufacture evidence for post-backup effects.
  * Only installation manager can request these coordinates via PortableWeb. */
 private static function findings(array $s):array{
  $v=$s['recovery_findings']??[];if(!is_array($v))throw new RuntimeException('provider configuration');
  foreach($v as $id=>$row){
   if(!self::digest($id)||!is_array($row)||!in_array($row['result']??null,['missing','mismatch','dismissed'],true)||!in_array($row['kind']??null,['payment','refund','sms'],true)||!is_string($row['reference_hint']??null)||!self::date($row['checked_at']??null))throw new RuntimeException('provider configuration');
  }
  return $v;
 }
 private static function openFindings(array $findings):array{
  $out=[];foreach($findings as $id=>$f)if($f['result']!=='dismissed')$out[]=['id'=>$id]+$f;return $out;
 }
 private function writeReviewState(array $s):void{
  // Use the existing private state file. Never silently drop unresolved cases.
  if(strlen(json_encode($s,JSON_THROW_ON_ERROR))>60000)throw new RuntimeException('recovery review record limit');
  Maintenance::writePrivate($this->root.'/install-state.json',$s,true);
 }
 private static function inventorySql(string $kind):string{
  return match($kind){
   'payment'=>"SELECT i.id,r.event_id,i.reservation_id,i.provider,i.authority,i.receipt,i.amount_irr,i.state,i.review_required,i.updated_at FROM payment_intents i JOIN reservations r ON r.id=i.reservation_id",
   'refund'=>"SELECT f.id,r.event_id,returned.reservation_id,i.provider,i.receipt AS original_receipt,returned.method,returned.amount_irr,returned.source_key AS reference_digest,returned.occurred_at FROM refunds f JOIN payment_entries original ON original.id=f.receipt_entry_id JOIN payment_entries returned ON returned.id=f.refund_entry_id JOIN reservations r ON r.id=returned.reservation_id JOIN payment_intents i ON i.reservation_id=r.id AND original.source_key=CONCAT('online:',i.id)",
   'sms'=>"SELECT id,event_id,reservation_id,provider,account_revision,message_id,state,recipient_mask,review_required,created_at,checked_at,delivered_at FROM ticket_sms_attempts",
   default=>throw new RuntimeException('invalid fields')};
 }
 private static function localInventory(\PDO $p):array{
  $h=hash_init('sha256');$counts=[];$paymentUnresolved=0;$smsUnresolved=0;
  foreach(['payment','refund','sms'] as $kind){
   $id=$kind==='payment'?'i.id':($kind==='refund'?'f.id':'id');$n=0;
   hash_update($h,$kind."\n");
   // Unbuffered cursor avoids loading a large installation's entire report.
   $p->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
   try{$q=$p->query(self::inventorySql($kind).' ORDER BY '.$id);try{
    while($row=$q->fetch(\PDO::FETCH_ASSOC)){
     // Drivers can differ on numeric representation; normalize for durable digest.
     foreach($row as &$v)if($v!==null)$v=(string)$v;unset($v);
     hash_update($h,json_encode($row,JSON_THROW_ON_ERROR)."\n");$n++;
     if($kind==='payment'&&($row['review_required']==='1'||in_array($row['state'],['prepared','dispatching','pending','unknown','review'],true)))$paymentUnresolved++;
     if($kind==='sms'&&($row['review_required']==='1'||in_array($row['state'],['requesting','unknown'],true)))$smsUnresolved++;
    }
   }finally{$q->closeCursor();}}finally{$p->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);}
   $counts[$kind]=$n;
  }
  return ['ledger_sha256'=>hash_final($h),'counts'=>$counts,'unresolved_payments'=>$paymentUnresolved,'unresolved_sms'=>$smsUnresolved];
 }
 /** Explicit manager-owned reconciliation of independent provider reports.
  * A report hash/attestation is not a trusted provider proof. No ledger or SMS state is changed.
  * Caller must hold the exclusive runtime lock and authorize manager.
  * Known uncertain payments block completion; known uncertain SMS stay isolated/no resend. */
 public function recoveryReview(\PDO $p,array $b,string $actor):array{
  $s=$this->installationState();$action=$b['action']??null;
  if($s['phase']!=='restored')throw new RuntimeException('recovery review unavailable');
  $source=self::recoverySource($s);$sid=self::sourceId($s);$findings=self::findings($s);
  if($action==='status'){
   self::fields($b,['action']);
   $open=self::openFindings($findings);$dismissed=array_keys(array_filter($findings,static fn($f)=>$f['result']==='dismissed'));$completed=self::receiptValid($s);
   return ['source_id'=>$sid,'source'=>$source,'full_history_required'=>$source['snapshot_started_at']===null,'completed'=>$completed,'receipt'=>$completed?$s['recovery_review']:null,'open_findings'=>$open,'dismissed_findings'=>count($dismissed),'dismissed_finding_ids'=>$dismissed,'dismissal_completed'=>count($findings)>0&&count($open)===0&&count($dismissed)===count($findings)]+self::localInventory($p);
  }
  if($action==='inventory'){
   self::fields($b,['action','kind','after','limit']);$kind=$b['kind'];$after=$b['after'];$limit=$b['limit'];
   if(!in_array($kind,['payment','refund','sms'],true)||($after!==null&&(!is_string($after)||!preg_match($kind==='payment'?'/^[a-f0-9]{32}$/D':'/^[a-f0-9-]{36}$/D',$after)))||!is_int($limit)||$limit<1||$limit>50)throw new RuntimeException('invalid fields');
   $id=$kind==='payment'?'i.id':($kind==='refund'?'f.id':'id');
   $q=$p->prepare(self::inventorySql($kind).($after===null?'':' WHERE '.$id.'>?').' ORDER BY '.$id.' LIMIT '.($limit+1));$q->execute($after===null?[]:[$after]);
   $rows=$q->fetchAll(\PDO::FETCH_ASSOC);$more=count($rows)>$limit;if($more)array_pop($rows);
   foreach($rows as &$row)foreach($row as &$v)if($v!==null)$v=(string)$v;unset($row,$v);
   return ['kind'=>$kind,'rows'=>$rows,'next'=>$more?end($rows)['id']:null];
  }
  if($action==='compare'){
   if(self::receiptValid($s))throw new RuntimeException('recovery review already recorded');
   self::fields($b,['action','kind','account','reference','amount_irr','state','receipt','method']);
   $kind=$b['kind'];$account=$b['account'];$ref=$b['reference'];$amount=$b['amount_irr'];$state=$b['state'];$receipt=$b['receipt'];$method=$b['method'];
   if(!is_string($account)||strlen($account)>128||!is_string($ref)||!preg_match('/^[A-Za-z0-9._:-]{1,128}$/D',$ref)||!is_string($state))throw new RuntimeException('invalid fields');
   if($kind==='sms'){
    if(!preg_match('/^(kavenegar|smsir|melipayamak|faraz):[a-f0-9]{64}$/D',$account)||!preg_match('/^[1-9][0-9]{0,19}$/D',$ref)||!in_array($state,['accepted','sent','delivered','failed','unknown'],true)||$amount!==null||$receipt!==null||$method!==null)throw new RuntimeException('invalid fields');
    [$provider,$revision]=explode(':',$account,2);
    $q=$p->prepare('SELECT id,state,review_required FROM ticket_sms_attempts WHERE provider=? AND account_revision=? AND message_id=?');$q->execute([$provider,$revision,$ref]);$row=$q->fetch(\PDO::FETCH_ASSOC);
    $match=$row&&$row['state']===$state;
    // Matching known ambiguous SMS is retained, never silently marked as delivered.
    $retained=$match&&(bool)$row['review_required'];
   }elseif($kind==='payment'||$kind==='refund'){
    if(!preg_match('/^(zarinpal|zibal|vandar):[a-f0-9]{64}$/D',$account)||!is_string($amount)||!preg_match('/^(?:[1-9][0-9]{0,16}|100000000000000000)$/D',$amount))throw new RuntimeException('invalid fields');
    if($kind==='payment'){
     if(!in_array($state,['credited','failed','pending','unknown'],true)||($state==='credited'?(!is_string($receipt)||!preg_match('/^[A-Za-z0-9._:-]{1,128}$/D',$receipt)):$receipt!==null)||$method!==null)throw new RuntimeException('invalid fields');
     $q=$p->prepare('SELECT id,state,amount_irr,receipt,review_required FROM payment_intents WHERE provider=? AND authority=?');$q->execute([$account,$ref]);$row=$q->fetch(\PDO::FETCH_ASSOC);
     $match=$row&&$row['state']===$state&&(string)$row['amount_irr']===$amount&&$row['receipt']===$receipt&&!(bool)$row['review_required'];
    }else{
     if($state!=='completed'||!in_array($method,['cash','pos','card_to_card','online'],true)||!preg_match('/^[A-Za-z0-9_-]{6,80}$/D',$ref)||!is_string($receipt)||!preg_match('/^[A-Za-z0-9._:-]{1,128}$/D',$receipt))throw new RuntimeException('invalid fields');
     $sourceKey='external-refund:'.hash('sha256',$method.'|'.strtoupper($ref));
     $q=$p->prepare(self::inventorySql('refund').' WHERE returned.source_key=?');$q->execute([$sourceKey]);$row=$q->fetch(\PDO::FETCH_ASSOC);
     $match=$row&&$row['provider']===$account&&$row['original_receipt']===$receipt&&(string)$row['amount_irr']===$amount&&$row['method']===$method;
    }
   }else throw new RuntimeException('invalid fields');
   $result=!$row?'missing':($match?(!empty($retained)?'needs_review':'matched'):'mismatch');
   // Identity, not asserted amount/state, keys the finding: a corrected report
   // row clears the same discrepancy only when it actually matches.
   $finding=hash('sha256',json_encode([$kind,$account,$ref],JSON_THROW_ON_ERROR));
   if(in_array($result,['missing','mismatch'],true)){
    $findings[$finding]=['kind'=>$kind,'result'=>$result,'reference_hint'=>substr($ref,-6),'checked_at'=>gmdate('c')];
   }else unset($findings[$finding]);
   $s['recovery_findings']=$findings;$this->writeReviewState($s);
   return ['result'=>$result,'local_id'=>$row?$row['id']:null,'finding'=>$finding];
  }
  if($action==='dismiss'){
   if(self::receiptValid($s))throw new RuntimeException('recovery review already recorded');
   self::fields($b,['action','finding','reason','confirmed']);
   if(!self::digest($b['finding'])||!isset($findings[$b['finding']])||$findings[$b['finding']]['result']==='dismissed'||!is_string($b['reason'])||strlen(trim($b['reason']))<6||strlen($b['reason'])>250||preg_match('/[\x00-\x1f\x7f]/',$b['reason'])||$b['confirmed']!==true)throw new RuntimeException('invalid fields');
   // Only a manager's explicit correction of an unrelated/mistyped input;
   // never a verified receipt, refund, delivery or override of local review.
   $f=$findings[$b['finding']];$f['previous_result']=$f['result'];$f['result']='dismissed';$f['reason']=trim($b['reason']);$f['actor']=$actor;$f['checked_at']=gmdate('c');
   $findings[$b['finding']]=$f;$s['recovery_findings']=$findings;$this->writeReviewState($s);
   return ['dismissed'=>true,'finding'=>$b['finding']];
  }
  if($action!=='confirm')throw new RuntimeException('invalid fields');
  self::fields($b,['action','source_id','ledger_sha256','payment_statement_sha256','sms_statement_sha256','covered_from','covered_through','source_stopped','all_accounts','external_unmatched','retain_unknown_sms','confirmed']);
  if($b['source_id']!==$sid||!self::digest($b['ledger_sha256'])||!self::digest($b['payment_statement_sha256'])||!self::digest($b['sms_statement_sha256'])||!self::date($b['covered_through'])||$b['covered_through']>gmdate('c')||($source['restored_at']!==null&&$b['covered_through']<$source['restored_at'])||$b['source_stopped']!==true||$b['all_accounts']!==true||$b['external_unmatched']!==0||!is_bool($b['retain_unknown_sms'])||$b['confirmed']!==true)throw new RuntimeException('recovery reconciliation incomplete');
  if($source['snapshot_started_at']===null?$b['covered_from']!==null:(!self::date($b['covered_from'])||$b['covered_from']>$source['snapshot_started_at']||$b['covered_from']>$b['covered_through']))throw new RuntimeException('recovery coverage incomplete');
  $local=self::localInventory($p);
  if(!hash_equals($local['ledger_sha256'],$b['ledger_sha256']))throw new RuntimeException('stale recovery inventory');
  if(self::openFindings($findings))throw new RuntimeException('recovery findings unresolved');
  if($local['unresolved_payments']!==0||($local['unresolved_sms']!==0&&!$b['retain_unknown_sms']))throw new RuntimeException('recovery cases unresolved');
  if(self::receiptValid($s)){
   $old=$s['recovery_review'];foreach(['source_id','ledger_sha256','payment_statement_sha256','sms_statement_sha256','covered_from','covered_through','source_stopped','all_accounts','external_unmatched','retain_unknown_sms'] as $k)if($old[$k]!==$b[$k])throw new RuntimeException('recovery review already recorded');
   return $old;
  }
  $r=array_intersect_key($b,array_flip(['source_id','ledger_sha256','payment_statement_sha256','sms_statement_sha256','covered_from','covered_through','source_stopped','all_accounts','external_unmatched','retain_unknown_sms']));
  $r+=['mode'=>'manager_attested_statement_comparison','actor'=>$actor,'confirmed_at'=>gmdate('c'),'unresolved_sms_retained'=>$local['unresolved_sms'],'dismissed_findings'=>count($findings),'findings_sha256'=>hash('sha256',json_encode($findings,JSON_THROW_ON_ERROR))];
  $s['recovery_review']=$r;$this->writeReviewState($s);
  return $r;
 }
 private function active(array $v,string $kind):bool{
  if(($kind==='sms'&&($v['sms']['credentials']['provider']??'kavenegar')==='faraz')||!self::qualified($kind)||!extension_loaded('curl')||($v[$kind]['enabled']??false)!==true)return false;
  // Live activation requires the installed signed control that protects policy on rollback.
  if(!defined(\SoknaEvents\Update\Slots::class.'::TICKET_SMS_POLICY_ABI')||\SoknaEvents\Update\Slots::TICKET_SMS_POLICY_ABI!==self::TICKET_SMS_POLICY_ABI)return false;
  // A restored copy cannot initiate new external effects until reconciled.
  if($this->restored())return false;
  return $kind!=='payment'||$this->active($v,'sms');
 }
 public function status():array{
  $v=$this->read();$policy=$this->policy($v);return ['version'=>$v['version'],'curl'=>extension_loaded('curl'),'recovery_review_required'=>$this->restored(),'recovery_review_available'=>$this->installationState()['phase']==='restored',
   'sms'=>['provider'=>$v['sms']['credentials']['provider']??'kavenegar','configured'=>$v['sms']!==null,'qualified'=>self::qualified('sms'),'active'=>$this->active($v,'sms'),'ticket_enabled'=>$policy['enabled'],'ticket_active'=>$policy['enabled']&&$this->active($v,'sms'),'ticket_policy_attention'=>$policy['attention']],
   'payment'=>['provider'=>$v['payment']['credentials']['provider']??'zarinpal','configured'=>$v['payment']!==null,'qualified'=>self::qualified('payment'),'active'=>$this->active($v,'payment')]];
 }
 /** Caller holds exclusive runtime lock and has reauthenticated the installation manager. */
 public function change(#[\SensitiveParameter] array $b):array{
  self::fields($b,['kind','action','version','credentials']);
  if(!in_array($b['kind'],['sms','payment'],true)||!in_array($b['action'],['configure','clear','enable','disable','ticket-enable','ticket-disable'],true)||!is_int($b['version'])||!is_array($b['credentials']))throw new RuntimeException('invalid fields');
  $v=$this->read();if($v['version']!==$b['version'])throw new RuntimeException('stale provider settings');
  $kind=$b['kind'];$op=$b['action'];$policy=$this->policy($v);
  if(in_array($op,['ticket-enable','ticket-disable'],true)){if($kind!=='sms'||($op==='ticket-enable'&&$v['sms']===null))throw new RuntimeException('invalid fields');self::fields($b['credentials'],[]);$this->save($v,$op==='ticket-enable',true);return $this->status();}
  if($op==='configure'){self::credentials($kind,$b['credentials']);$v[$kind]=['credentials'=>$b['credentials'],'enabled'=>false];}
  else{
   self::fields($b['credentials'],[]);
   if($op==='clear')$v[$kind]=null;
   elseif($op==='disable'){if($v[$kind]!==null)$v[$kind]['enabled']=false;}
   else{
    if($v[$kind]===null||($kind==='sms'&&($v[$kind]['credentials']['provider']??'kavenegar')==='faraz')||!self::qualified($kind)||!extension_loaded('curl')||!defined(\SoknaEvents\Update\Slots::class.'::TICKET_SMS_POLICY_ABI')||\SoknaEvents\Update\Slots::TICKET_SMS_POLICY_ABI!==self::TICKET_SMS_POLICY_ABI||$this->restored()||($kind==='payment'&&!$this->active($v,'sms')))throw new RuntimeException('provider activation closed');
    $v[$kind]['enabled']=true;
   }
  }
  // SMS configuration changes disable payment, since it depends on verified identity.
  if($kind==='sms'&&in_array($op,['configure','clear'],true))$policy['enabled']=false;
  if($kind==='sms'&&$op!=='enable'&&$v['payment']!==null)$v['payment']['enabled']=false;
  // An invalid ticket policy must not prevent unrelated provider configuration.
  $this->save($v,$policy['enabled'],!$policy['attention']&&($policy['enabled']||array_key_exists('ticket_sms_enabled',$v)||is_file($this->policyPath())));return $this->status();
 }
 /** Trusted composition, also used with an injected synthetic transport in disposable CI.
  * HTTP callers cannot choose transports or qualification state. */
 public static function assemble(array $cfg,TransactionCore $core,TicketKeyring $ring,#[\SensitiveParameter] array $sms,#[\SensitiveParameter] ?array $payment=null,?\Closure $smsTransport=null,?\Closure $paymentTransport=null,?string $privateRoot=null):array{
  self::credentials('sms',$sms);if($payment!==null)self::credentials('payment',$payment);
  $url=$cfg['origin'].$cfg['prefix'].'/'.($privateRoot!==null&&function_exists('sokna_ui_path')?\sokna_ui_path('events-public.html',$privateRoot):'events-public.html');
  $provider=$sms['provider']??'kavenegar';
  if($provider==='kavenegar'){
   $otp=new OtpSmsSender($sms['api_key'],$sms['otp_template'],$smsTransport);$sender=$otp->send(...);
   $gateway=new KavenegarTicketGateway($sms['api_key'],$sms['sender'],$smsTransport);
  }else{
   if($provider==='faraz')throw new RuntimeException('Faraz response contract not qualified');
   $gateway=new AlternateSmsGateway($provider,$sms,$smsTransport);$sender=$gateway->otp(...);
  }
  $delivery=new TicketSmsService($core,$provider,$gateway->account(),$gateway->template(),$url,$gateway->send(...),$gateway->status(...));
  $pay=null;if($payment!==null){
   $kind=$payment['provider']??'zarinpal';$g=$kind==='zarinpal'?new ZarinpalGateway($payment['merchant_id'],$url,$paymentTransport):new AlternatePaymentGateway($kind,$payment['api_key'],$url,$paymentTransport);
   $pay=new CustomerPayment($core,$ring,$g->provider(),$g,$g->redirect(...));
  }
  return ['sender'=>$sender,'sms'=>$delivery,'payment'=>$pay];
 }
 /** Separate explicit verification path for reconciliation after restore.
  * No new initiation; the caller must perform scoped manager reauthentication.
  * Still blocked unless the provider release has been qualified. */
 public function paymentForReview(array $cfg,TransactionCore $core,TicketKeyring $ring):?CustomerPayment{
  $v=$this->read();if(!self::qualified('payment')||!extension_loaded('curl')||$v['payment']===null)return null;
  $payment=$v['payment']['credentials'];$url=$cfg['origin'].$cfg['prefix'].'/'.(function_exists('sokna_ui_path')?\sokna_ui_path('events-public.html',$this->root):'events-public.html');
  $kind=$payment['provider']??'zarinpal';$g=$kind==='zarinpal'?new ZarinpalGateway($payment['merchant_id'],$url):new AlternatePaymentGateway($kind,$payment['api_key'],$url);
  return new CustomerPayment($core,$ring,$g->provider(),$g,$g->redirect(...));
 }
 public function smsForReview(array $cfg,TransactionCore $core,TicketKeyring $ring):?TicketSmsService{
  $v=$this->read();if(!self::qualified('sms')||!extension_loaded('curl')||$v['sms']===null||($v['sms']['credentials']['provider']??'kavenegar')==='faraz')return null;
  return self::assemble($cfg,$core,$ring,$v['sms']['credentials'],null,null,null,$this->root)['sms'];
 }
 public function services(array $cfg,TransactionCore $core,TicketKeyring $ring):?array{
  $v=$this->read();if(!$this->active($v,'sms'))return null;
  $services=self::assemble($cfg,$core,$ring,$v['sms']['credentials'],$this->active($v,'payment')?$v['payment']['credentials']:null,null,null,$this->root);
  $services['ticket_sms_enabled']=$this->policy($v)['enabled'];return $services;
 }
}
