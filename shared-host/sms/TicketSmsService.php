<?php
declare(strict_types=1);
namespace SoknaEvents\SmsLab;
use RuntimeException;use Throwable;use SoknaEvents\SharedHost\TransactionCore;
require_once __DIR__.'/SmsContract.php';
/** Candidate only. Trusted transport; durable claim before send. Never resend unknown. */
final class TicketSmsService {
 public function __construct(private TransactionCore $core,private string $provider,private string $account,private string $template,private string $base,private \Closure $send){
  if(!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[a-zA-Z0-9_-]+)*/events-public\.html$~D',$base))throw new RuntimeException('sms configuration');
 }
 public function request(string $phone,string $res,string $key):array{
  $a=$this->core->claimTicketSms($phone,$res,$key,$this->provider,$this->account,$this->template);
  if(!$a['claimed'])return ['state'=>$a['state'],'review'=>$a['review']];
  try{$r=($this->send)($phone,$this->base.'#ticket='.$key);}
  catch(Throwable){$r=SmsContract::result($this->provider,'unknown');}
  $r=$this->core->observeTicketSms($a['id'],$a['version'],$this->account,$this->template,$r);
  return ['state'=>$r['state'],'review'=>$r['review']];
 }
}
