<?php
declare(strict_types=1);
namespace SoknaEvents\SmsLab;
use RuntimeException;use Throwable;use SoknaEvents\SharedHost\TransactionCore;
require_once __DIR__.'/SmsContract.php';
/** Candidate only. Trusted transport; durable claim before send. Never resend unknown. */
final class TicketSmsService {
 public function __construct(private TransactionCore $core,private string $provider,private string $account,private string $template,private string $base,private \Closure $send,private ?\Closure $report=null){
  if(!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[a-zA-Z0-9_-]+)*/(?:events-public\.html|asset\.php\?name=events-public\.html)$~D',$base))throw new RuntimeException('sms configuration');
 }
 public function request(string $phone,string $res,string $key):array{return $this->dispatch($phone,$res,$key,false);}
 public function retry(string $phone,string $res,string $key):array{return $this->dispatch($phone,$res,$key,true);}
 private function dispatch(string $phone,string $res,string $key,bool $retry):array{
  $a=$this->core->claimTicketSms($phone,$res,$key,$this->provider,$this->account,$this->template,$retry);
  if(!$a['claimed'])return ['state'=>$a['state'],'review'=>$a['review']];
  try{$r=($this->send)($phone,$this->base.'#ticket='.$key,$a['seats']??[]);}
  catch(Throwable){$r=SmsContract::result($this->provider,'unknown');}
  $r=$this->core->observeTicketSms($a['id'],$a['version'],$this->account,$this->template,$r);
  return ['state'=>$r['state'],'review'=>$r['review']];
 }
 private function poll(array $d):array{
  $a=$d['poll'];if($a===null||$this->report===null)return ['state'=>$d['state'],'review'=>$d['review']];
  try{$r=($this->report)($a['message_id']);}
  catch(Throwable){$r=SmsContract::result($this->provider,'unknown',$a['message_id']);}
  $r=$this->core->observeTicketSms($a['id'],$a['version'],$this->account,$this->template,$r);
  return ['state'=>$r['state'],'review'=>$r['review']];
 }
 /** Local authoritative receipt only: no dispatch, provider poll, or ledger write. */
 public function state(string $phone,string $res,string $key):array{
  $d=$this->core->ownerSmsDescriptor($phone,$res,$key,$this->provider,$this->account,$this->template,false);
  return ['state'=>$d['state'],'review'=>$d['review'],'retry_allowed'=>$d['retry_allowed']];
 }
 public function refresh(string $phone,string $res,string $key):array{
  return $this->poll($this->core->ownerSmsDescriptor($phone,$res,$key,$this->provider,$this->account,$this->template));
 }
 public function staffRefresh(string $actor,string $epoch,string $event,string $attempt):array{
  return $this->poll($this->core->staffSmsDescriptor($actor,$epoch,$event,$attempt,$this->provider,$this->account,$this->template));
 }
}
