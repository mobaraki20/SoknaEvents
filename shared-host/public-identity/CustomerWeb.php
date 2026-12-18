<?php
declare(strict_types=1);
namespace SoknaEvents\OtpLab;
use RuntimeException;use Throwable;
require_once __DIR__.'/CheckoutRequest.php';
/** Dedicated HTTP boundary; must be called under the installed runtime lock.
 * Sender/hold/status are trusted server adapters. No client chooses a provider or transport. */
final class CustomerWeb {
 public function __construct(private OtpLab $otp,private string $origin,private string $prefix,private string $sessionDir,private \Closure $sender,private \Closure $quote,private \Closure $hold,private \Closure $status,private ?\Closure $ticket=null,private ?\Closure $recover=null,private ?\Closure $payStart=null,private ?\Closure $payRefresh=null,private ?\Closure $smsSend=null,private ?\Closure $smsRefresh=null,private ?\Closure $payState=null,private ?\Closure $smsState=null,private ?\Closure $smsRetry=null){
  if(!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?$~D',$origin)||!preg_match('~^(?:/[a-zA-Z0-9_-]+)*$~D',$prefix)||realpath($sessionDir)!==$sessionDir||is_link($sessionDir)||!is_dir($sessionDir)||(fileperms($sessionDir)&0077)!==0||!is_writable($sessionDir))throw new RuntimeException('customer configuration');
 }
 private function json(int $code,array $v):never{
  if(session_status()===PHP_SESSION_ACTIVE&&!session_write_close()){$code=503;$v=['error'=>'session unavailable'];}
  http_response_code($code);header('Content-Type: application/json; charset=utf-8');echo json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;
 }
 private function sessionView(CustomerIdentity $id):array{
  $s=$id->status($_SESSION);$v=$s;
  if($this->payStart!==null){$v['payment_ready']=true;$v['payment_return_count']=$s['authenticated']?count($id->paymentReturns($_SESSION)):0;$v['payment_return']=$v['payment_return_count']>0;}
  if($this->smsSend!==null)$v['sms_ready']=true;if($this->smsRefresh!==null)$v['sms_status_ready']=true;if($this->smsState!==null)$v['sms_local_status_ready']=true;if($this->smsRetry!==null)$v['sms_retry_ready']=true;return $v;
 }
 /** Payment confirmation is authoritative; SMS is a separate best-effort
  * effect. The installed sender claims the already-issued active ticket once.
  * Never send on a read-only payment status, pending payment or review case. */
 private function afterPayment(array $r,string $phone,string $res,string $key):array{
  if($this->smsSend!==null&&($r['reservation']??null)===$res&&($r['state']??null)==='credited'&&($r['review']??true)===false){
   try{$r['ticket_sms']=($this->smsSend)($phone,$res,$key);}
   catch(Throwable){$r['ticket_sms']=['state'=>'unknown','review'=>true];}
  }
  return $r;
 }
 private static function fields(array $b,array $names):void{if(count($b)!==count($names)||array_diff($names,array_keys($b)))throw new RuntimeException('invalid fields');}
 public function serve():never{
  header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
  try{
   if(($_SERVER['HTTPS']??'')!=='on'||($_SERVER['HTTP_HOST']??'')!==substr($this->origin,8))$this->json(404,['error'=>'not_found']);
   $path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);$method=$_SERVER['REQUEST_METHOD']??'';$base=$this->prefix.'/api/customer/';
   if(!is_string($path)||!str_starts_with($path,$base))$this->json(404,['error'=>'not_found']);$op=substr($path,strlen($base));
   if(!in_array($op,['session','request','verify','logout','quote','hold','status','ticket','lookup','payment-start','payment-refresh','payment-status','payment-returns','payment-return','sms-send','sms-refresh','sms-status','sms-retry','checkout-prepare','checkout-resume','checkout-guard'],true))$this->json(404,['error'=>'not_found']);
   if($op==='session'?$method!=='GET':$method!=='POST')$this->json(405,['error'=>'method']);
   if($method==='POST'&&($_SERVER['HTTP_ORIGIN']??'')!==$this->origin)$this->json(403,['error'=>'origin']);
   if(session_status()!==PHP_SESSION_NONE)throw new RuntimeException('customer session unavailable');
   ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.use_trans_sid','0');ini_set('session.gc_maxlifetime','3600');
   session_save_path($this->sessionDir);session_name(($this->prefix===''?'__Host-':'__Secure-').'sokna-customer-'.substr(hash('sha256',$this->origin.$this->prefix),0,20));
   session_set_cookie_params(['lifetime'=>0,'path'=>$this->prefix.'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
   if(!session_start())throw new RuntimeException('customer session unavailable');
   $id=new CustomerIdentity($this->otp,fn()=>session_regenerate_id(true));
   if($_SESSION===[])$_SESSION=$id->fresh();$s=$id->status($_SESSION);
   if($op==='session')$this->json(200,$this->sessionView($id));
   $csrf=$_SERVER['HTTP_X_CSRF_TOKEN']??'';
   if(!is_string($csrf)||!hash_equals($s['csrf'],$csrf))$this->json(403,['error'=>'csrf']);
   if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')$this->json(415,['error'=>'content_type']);
   $raw=file_get_contents('php://input',false,null,0,8193);if($raw===false||strlen($raw)>8192)$this->json(413,['error'=>'body_size']);
   try{$b=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}catch(Throwable){$this->json(400,['error'=>'json']);}
   if(!is_array($b)||(array_is_list($b)&&$b!==[]))throw new RuntimeException('invalid fields');
   if($op==='request'){
    self::fields($b,['mobile']);if(!is_string($b['mobile'])||strlen($b['mobile'])>64)throw new RuntimeException('invalid fields');
    $r=$id->request($_SESSION,$csrf,$b['mobile'],$_SERVER['REMOTE_ADDR']??'',$this->sender);$this->json($r['pending']?202:429,$r);
   }
   if($op==='verify'){
    self::fields($b,['code']);if(!is_string($b['code'])||strlen($b['code'])!==6)throw new RuntimeException('invalid fields');
    if(!$id->verify($_SESSION,$csrf,$b['code']))$this->json(403,['error'=>'invalid code']);$this->json(200,$this->sessionView($id));
   }
   if($op==='logout'){self::fields($b,[]);$id->logout($_SESSION,$csrf);$this->json(200,$this->sessionView($id));}
   if($op==='quote'){
    $id->purchasePhone($_SESSION);$assigned=array_key_exists('places',$b);self::fields($b,['event',$assigned?'places':'type','quantity','code']);if($assigned&&!is_array($b['places']))throw new RuntimeException('invalid fields');
    foreach($assigned?['event']:['event','type'] as $k)if(!is_string($b[$k])||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$b[$k]))throw new RuntimeException('invalid identifier');
    if(!is_int($b['quantity'])||$b['quantity']<1||$b['quantity']>10||($b['code']!==null&&(!is_string($b['code'])||!preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/D',$b['code']))))throw new RuntimeException('invalid fields');
    $this->json(200,($this->quote)($b));
   }
   if($op==='checkout-prepare'){
    if($this->recover===null)throw new RuntimeException('checkout recovery unavailable');$r=CheckoutRequest::hold($id,$_SESSION,$b);if(isset($r['body']['places'])){require_once __DIR__.'/EventCatalog.php';try{$selection=\SoknaEvents\SharedHost\VenueLayout::normalizeSelection($r['body']['places']);if(array_sum($selection)!==$r['body']['quantity'])throw new RuntimeException('invalid fields');}catch(RuntimeException){throw new RuntimeException('invalid fields');}}$old=$id->checkoutRecovery($_SESSION)['hold'];
    if($old!==null){if($old['key']===$r['body']['key']){if($old!==$r['body'])throw new RuntimeException('idempotency mismatch');}else{if($this->recover===null||($known=($this->recover)($r['phone'],$old['key']))===null||($known['event_id']??null)!==$old['event'])throw new RuntimeException('checkout recovery pending');}}
    $id->rememberHold($_SESSION,$r['body']);$this->json(200,['prepared'=>true]);
   }
   if($op==='checkout-resume'){
    self::fields($b,[]);$phone=$id->purchasePhone($_SESSION);$c=$id->checkoutRecovery($_SESSION);$h=$c['hold'];$known=null;$key=null;
    // A missing hold receipt is NOT proof of failure. Resume exactly that draft before other bookings.
    if($h!==null){if($this->recover===null)throw new RuntimeException('checkout recovery unavailable');$known=($this->recover)($phone,$h['key']);if($known===null)$this->json(200,['draft'=>$h,'booking'=>null]);if(($known['event_id']??null)!==$h['event'])throw new RuntimeException('checkout recovery identity');$key=$h['key'];}
    if($c['last']!==null){$lastKey=substr($c['last'],1);$g=$c['guards'][$c['last']];$last=($this->status)($phone,$g['reservation'],$lastKey);if($last===null)throw new RuntimeException('checkout recovery unavailable');$known=$last;$key=$lastKey;}
    if($known!==null){$known['checkout_guards']=$id->checkoutGuards($_SESSION,$known['reservation_id'],$key);$known=['booking'=>$known,'key'=>$key];}
    $this->json(200,['draft'=>null,'booking'=>$known]);
   }
   if($op==='checkout-guard'){
    self::fields($b,['reservation','key','operation']);$phone=$id->purchasePhone($_SESSION);
    if(!is_string($b['reservation'])||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$b['reservation'])||!is_string($b['key'])||!preg_match('/^[a-f0-9]{32}$/D',$b['key'])||!in_array($b['operation'],['payment','sms'],true))throw new RuntimeException('invalid fields');
    if(($this->status)($phone,$b['reservation'],$b['key'])===null)$this->json(404,['error'=>'not_found']);
    if($b['operation']==='sms'&&$this->smsSend===null)$this->json(404,['error'=>'not_found']);
    $id->rememberCheckoutGuard($_SESSION,$b['reservation'],$b['key'],$b['operation']);$this->json(200,['prepared'=>true]);
   }
   if($op==='hold'){
    $r=CheckoutRequest::hold($id,$_SESSION,$b);$prepared=($_SERVER['HTTP_X_SOKNA_CHECKOUT_PREPARED']??'')==='1';
    if($prepared&&$id->checkoutRecovery($_SESSION)['hold']!==$r['body'])throw new RuntimeException('checkout recovery pending');
    try{$result=($this->hold)($r['phone'],$r['body']);}catch(RuntimeException $e){
     // Only determinate selection errors may release the draft; never release on timeout or an unknown error.
     if($prepared&&in_array($e->getMessage(),['invalid code request','code unavailable','invalid code amount','capacity insufficient','place unavailable','invalid or blocked place','quote changed','invalid ticket type','registration closed','public event unavailable','seating sales unavailable'],true)&&$this->recover!==null&&($this->recover)($r['phone'],$r['body']['key'])===null){$id->forgetHold($_SESSION,$r['body']['key']);$this->json($e->getMessage()==='invalid code request'?400:409,['error'=>$e->getMessage(),'checkout_released'=>true]);}
     throw $e;
    }$this->json(200,$result);
   }
   if($op==='lookup'){
    $phone=$id->purchasePhone($_SESSION);self::fields($b,['key']);
    if(!is_string($b['key'])||!preg_match('/^[a-f0-9]{32}$/D',$b['key']))throw new RuntimeException('invalid fields');
    if($this->recover===null)$this->json(404,['error'=>'not_found']);
    $r=($this->recover)($phone,$b['key']);if($r!==null)$r['checkout_guards']=$id->checkoutGuards($_SESSION,$r['reservation_id'],$b['key']);$this->json($r===null?404:200,$r??['error'=>'not_found']);
   }
   if($op==='payment-returns'){
    self::fields($b,[]);$phone=$id->purchasePhone($_SESSION);if($this->payRefresh===null)$this->json(404,['error'=>'not_found']);$rows=[];$pointers=$id->paymentReturns($_SESSION);foreach($pointers as $p){$r=($this->status)($phone,$p['reservation'],$p['key']);if($r!==null&&$r['reservation_id']===$p['reservation'])$rows[]=['reservation_id'=>$r['reservation_id'],'event_id'=>$r['event_id'],'status'=>$r['status'],'amount_irr'=>$r['amount_irr']];}$this->json(200,['rows'=>$rows,'remembered'=>count($pointers)]);
   }
   if($op==='payment-return'){
    self::fields($b,$b===[]?[]:['reservation']);$phone=$id->purchasePhone($_SESSION);$selected=$b['reservation']??null;
    if($b!==[]&&(!is_string($selected)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$selected)))throw new RuntimeException('invalid fields');
    if($this->payRefresh===null)$this->json(404,['error'=>'not_found']);
    if($selected===null&&count($id->paymentReturns($_SESSION))>1)$this->json(409,['error'=>'payment selection required']);
    if(($ptr=$id->paymentReturn($_SESSION,$selected))===null)$this->json(404,['error'=>'not_found']);
    // Re-check the bound private proof and current verified phone before any provider call.
    if(($this->status)($phone,$ptr['reservation'],$ptr['key'])===null)$this->json(404,['error'=>'not_found']);
    $r=$this->afterPayment(($this->payRefresh)($phone,$ptr['reservation'],$ptr['key']),$phone,$ptr['reservation'],$ptr['key']);
    $booking=($this->status)($phone,$ptr['reservation'],$ptr['key']);
    if($booking===null)$this->json(404,['error'=>'not_found']);
    $booking['checkout_guards']=$id->checkoutGuards($_SESSION,$ptr['reservation'],$ptr['key']);$this->json(200,['payment'=>$r,'booking'=>$booking,'key'=>$ptr['key']]);
   }
   self::fields($b,['reservation','key']);$phone=$id->purchasePhone($_SESSION);
   if(!is_string($b['reservation'])||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$b['reservation'])||!is_string($b['key'])||!preg_match('/^[a-f0-9]{32}$/D',$b['key']))throw new RuntimeException('invalid fields');
   if($op==='payment-status'){if($this->payState===null)$this->json(404,['error'=>'not_found']);$this->json(200,($this->payState)($phone,$b['reservation'],$b['key']));}
   if(in_array($op,['payment-start','payment-refresh'],true)){
    $fn=$op==='payment-start'?$this->payStart:$this->payRefresh;
    if($fn===null)$this->json(404,['error'=>'not_found']);
    if($op==='payment-start'&&($_SERVER['HTTP_X_SOKNA_CHECKOUT_PREPARED']??'')==='1'&&!$id->checkoutGuards($_SESSION,$b['reservation'],$b['key'])['payment'])throw new RuntimeException('checkout recovery pending');
    $r=$fn($phone,$b['reservation'],$b['key']);
    if($op==='payment-start')$id->rememberPayment($_SESSION,$b['reservation'],$b['key']);
    else $r=$this->afterPayment($r,$phone,$b['reservation'],$b['key']);
    $this->json(200,$r);
   }
   if($op==='sms-status'){if($this->smsState===null)$this->json(404,['error'=>'not_found']);$this->json(200,($this->smsState)($phone,$b['reservation'],$b['key']));}
   if(in_array($op,['sms-send','sms-refresh','sms-retry'],true)){
    $fn=match($op){'sms-send'=>$this->smsSend,'sms-retry'=>$this->smsRetry,default=>$this->smsRefresh};
    if($fn===null)$this->json(404,['error'=>'not_found']);
    if(in_array($op,['sms-send','sms-retry'],true)&&($_SERVER['HTTP_X_SOKNA_CHECKOUT_PREPARED']??'')==='1'&&!$id->checkoutGuards($_SESSION,$b['reservation'],$b['key'])['sms'])throw new RuntimeException('checkout recovery pending');
    $this->json(200,$fn($phone,$b['reservation'],$b['key']));
   }
   if($op==='ticket'&&$this->ticket===null)$this->json(404,['error'=>'not_found']);
   $callback=$op==='ticket'?$this->ticket:$this->status;
   $r=$callback($phone,$b['reservation'],$b['key']);if($op==='status'&&$r!==null)$r['checkout_guards']=$id->checkoutGuards($_SESSION,$r['reservation_id'],$b['key']);$this->json($r===null?404:200,$r??['error'=>'not_found']);
  }catch(RuntimeException $e){
   $m=$e->getMessage();$code=match($m){'verified mobile required'=>401,'csrf'=>403,'invalid fields','invalid mobile','invalid amount','invalid identifier','invalid name','invalid code','invalid code request'=>400,'quote changed','active public hold','capacity insufficient','place unavailable','invalid or blocked place','seating sales unavailable','registration closed','public event unavailable','invalid ticket type','idempotency mismatch','logout required','code unavailable','invalid code amount','payment unavailable','payment provider locked','sms unavailable','checkout recovery pending','checkout recovery capacity'=>409,default=>503};
   $this->json($code,['error'=>$code===503?'customer unavailable':$m]);
  }catch(Throwable){$this->json(503,['error'=>'customer unavailable']);}
 }
}
