<?php
declare(strict_types=1);
namespace SoknaEvents\SmsLab;
use InvalidArgumentException;

/** Offline candidate only. No transport, credentials, database or production entrypoint. */
final class SmsContract {
    public const PROVIDERS = ['kavenegar','faraz','melipayamak','smsir'];
    public const STATES = ['not_requested','requesting','accepted','sent','delivered','failed','unknown'];
    private static function require(bool $valid): void { if (!$valid) throw new InvalidArgumentException('invalid sms contract input'); }
    public static function mobile(string $value): string {
        $value = strtr(trim($value),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩',-1,PREG_SPLIT_NO_EMPTY),str_split('01234567890123456789')));
        $value = str_replace([' ','-'],'',$value);
        if (str_starts_with($value,'+98')) $value = '0'.substr($value,3);
        elseif (str_starts_with($value,'0098')) $value = '0'.substr($value,4);
        self::require((bool)preg_match('/^09[0-9]{9}$/D',$value));
        return $value;
    }
    private static function identifier(mixed $v): ?string {
        if (is_int($v)) $v=(string)$v;
        return is_string($v) && preg_match('/^[1-9][0-9]{0,19}$/D',$v) ? $v : null;
    }
    private static function token(string $v,int $max=64): string {
        self::require(strlen($v)<=$max && preg_match('/^[A-Za-z0-9_-]+$/D',$v)===1);return $v;
    }
    private static function numberTemplate(string $v): int {
        self::require(preg_match('/^[1-9][0-9]{0,8}$/D',$v)===1);return (int)$v;
    }
    /** Request descriptor deliberately carries credential placeholders, not actual secrets. */
    public static function otpRequest(string $provider,string $phone,string $code,string $template,string $parameter='Code',?string $line=null): array {
        self::require(in_array($provider,self::PROVIDERS,true)&&preg_match('/^[0-9]{6}$/D',$code)===1);
        $mobile=self::mobile($phone);
        $parameter=self::token($parameter,32);
        return match($provider) {
            'kavenegar'=>['method'=>'POST','url'=>'https://api.kavenegar.com/v1/{API_KEY}/verify/lookup.json','encoding'=>'form','headers'=>[], 'body'=>['receptor'=>$mobile,'token'=>$code,'template'=>self::token($template),'type'=>'sms']],
            'faraz'=>['method'=>'POST','url'=>'https://api.iranpayamak.com/ws/v1/sms/pattern','encoding'=>'json','headers'=>['Api-Key'=>'{API_KEY}'],'body'=>['code'=>self::token($template),'attributes'=>[$parameter=>$code],'recipient'=>$mobile,'line_number'=>self::line($line),'number_format'=>'english']],
            'melipayamak'=>['method'=>'POST','url'=>'https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber','encoding'=>'form','headers'=>[],'body'=>['username'=>'{USERNAME}','password'=>'{API_KEY}','text'=>$code,'to'=>$mobile,'bodyId'=>self::numberTemplate($template)]],
            'smsir'=>['method'=>'POST','url'=>'https://api.sms.ir/v1/send/verify','encoding'=>'json','headers'=>['x-api-key'=>'{API_KEY}'],'body'=>['mobile'=>$mobile,'templateId'=>self::numberTemplate($template),'parameters'=>[['name'=>$parameter,'value'=>$code]]]],
        };
    }
    private static function line(?string $v): string {self::require(is_string($v)&&preg_match('/^[0-9]{5,20}$/D',$v)===1);return $v;}
    /** Bounded delivery text for the verified recipient. Large groups retain the complete list on the ticket. */
    public static function ticketMessage(string $link,array $seats=[]):string {
        $parts=[];$count=0;foreach($seats as $row){if(!is_array($row)||!is_string($row['label']??null)||!preg_match('/\A[^\p{Cc}]{1,160}\z/u',$row['label'])||!is_int($row['quantity']??null)||$row['quantity']<1||$row['quantity']>100000)throw new InvalidArgumentException('SMS seat labels');$parts[]=$row['label'].($row['quantity']>1?' × '.$row['quantity']:'');$count+=$row['quantity'];}
        $summary=implode('، ',$parts);$line=$summary===''?'':(preg_match('/\A.{1,140}\z/u',$summary)?'جایگاه: '.$summary."\n":'تعداد جایگاه‌ها: '.$count."؛ فهرست کامل در بلیت.\n");
        return "بلیت رویداد شما آماده است. ".$line."برای دریافت بلیت با شماره همراه خود وارد شوید:\n".$link;
    }
    public static function reportRequest(string $provider,string $messageId): array {
        self::require(self::identifier($messageId)!==null);
        return match($provider) {
            'kavenegar'=>['method'=>'GET','url'=>'https://api.kavenegar.com/v1/{API_KEY}/sms/status.json','encoding'=>'query','headers'=>[],'body'=>['messageid'=>$messageId]],
            'melipayamak'=>['method'=>'POST','url'=>'https://rest.payamak-panel.com/api/SendSMS/GetDeliveries2','encoding'=>'form','headers'=>[],'body'=>['username'=>'{USERNAME}','password'=>'{API_KEY}','recId'=>$messageId]],
            'smsir'=>['method'=>'GET','url'=>'https://api.sms.ir/v1/send/'.$messageId,'encoding'=>'query','headers'=>['x-api-key'=>'{API_KEY}'],'body'=>[]],
            default=>throw new InvalidArgumentException('report contract not verified'),
        };
    }
    public static function result(string $provider,string $state,?string $messageId=null,?string $code=null): array {
        self::require(in_array($provider,self::PROVIDERS,true)&&in_array($state,self::STATES,true));
        self::require($messageId===null||self::identifier($messageId)!==null);
        self::require($code===null||preg_match('/^-?[0-9]{1,6}$/D',$code)===1);
        self::require(!in_array($state,['accepted','sent','delivered'],true)||$messageId!==null);
        return ['provider'=>$provider,'state'=>$state,'message_id'=>$messageId,'provider_code'=>$code];
    }
    /** Definitive *submission rejection*, not a failed delivery or unknown transport result. */
    public static function definitelyNotSubmitted(string $provider,?string $code):bool {
        return match($provider){
            'kavenegar'=>in_array($code,['400','401','403','411','412','413','414','416','418','420','422','424','426','427','428','431','432'],true),
            'melipayamak'=>in_array($code,['-110','-109','-108','-10','-7','-5','-4','-3','-2','-1','0','2','7','10','11','12','16','17','18','19','35'],true),
            default=>false,
        };
    }
    /** Only documented provider states. Never map a successful HTTP response alone to delivered. */
    public static function deliveryState(string $provider,int $code): string {
        self::require(in_array($provider,self::PROVIDERS,true));
        return match($provider) {
            'kavenegar'=>match($code) {1,2=>'accepted',4,5=>'sent',10=>'delivered',6,11,13,14=>'failed',default=>'unknown'},
            'melipayamak'=>match($code) {400=>'accepted',0,8,200=>'sent',1=>'delivered',-1,2,3,16,35,300,500=>'failed',default=>'unknown'},
            // SMS.ir official SDK resources/lang/fa.php; carrier receipt is not handset delivery.
            'smsir'=>match($code) {1=>'delivered',2,4,6,7=>'failed',3,5=>'sent',default=>'unknown'},
            default=>'unknown',
        };
    }
    private static function intCode(mixed $v): ?int {return is_int($v)&&abs($v)<=999999?$v:null;}
    /** Kavenegar documented wire envelope; synthetic test input only. Reject malformed or unmatched results. */
    public static function kavenegarResponse(int $httpCode,string $json,?string $expectedId=null): array {
        if ($expectedId!==null) self::require(self::identifier($expectedId)!==null);
        $unknown=self::result('kavenegar','unknown',$expectedId);
        if (strlen($json)>65536) return $unknown;
        try{$b=json_decode($json,true,16,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}catch(\JsonException){return $unknown;}
        if(!is_array($b)||!is_array($b['return']??null))return $unknown;
        $status=self::intCode($b['return']['status']??null);
        if($status!==200||$httpCode!==200){
            // Known definite request rejection only for a send, not a failed report request.
            if($expectedId===null&&$status!==null&&($httpCode===200||$httpCode===$status)&&self::definitelyNotSubmitted('kavenegar',(string)$status))return self::result('kavenegar','failed',null,(string)$status);
            return $unknown;
        }
        $rows=$b['entries']??null;if(!is_array($rows)||!array_is_list($rows)||count($rows)!==1||!is_array($rows[0]))return $unknown;
        $id=self::identifier($rows[0]['messageid']??null);$code=self::intCode($rows[0]['status']??null);
        if($id===null||$code===null||($expectedId!==null&&$id!==$expectedId))return $unknown;
        return self::result('kavenegar',self::deliveryState('kavenegar',$code),$id,(string)$code);
    }
    /** Faraz published ApiResultNumber for pattern and queued simple SMS.
     * A positive integral request identifier is acceptance only, not handset delivery.
     * The documented report envelope describes phonebooks; do not infer delivery. */
    public static function farazSubmission(int $httpCode,string $json):array{
        $unknown=self::result('faraz','unknown');
        if($httpCode!==201||strlen($json)>65536)return $unknown;
        try{$b=json_decode($json,true,16,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}catch(\JsonException){return $unknown;}
        if(!is_array($b)||($b['status']??null)!=='success')return $unknown;
        $id=self::identifier($b['data']??null);
        return $id===null?$unknown:self::result('faraz','accepted',$id,'201');
    }
    /** SMS.ir v1 documented JSON envelopes. Do not confuse a pack ID with a message ID. */
    public static function smsirResponse(int $httpCode,string $json,string $operation,?string $expectedId=null):array{
        self::require(in_array($operation,['verify','bulk','report'],true)&&($operation==='report'?self::identifier($expectedId)!==null:$expectedId===null));
        $unknown=self::result('smsir','unknown',$expectedId);
        if($httpCode!==200||strlen($json)>65536)return $unknown;
        try{$b=json_decode($json,true,16,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}catch(\JsonException){return $unknown;}
        if(!is_array($b)||($b['status']??null)!==1||!is_array($b['data']??null))return $unknown;
        $d=$b['data'];
        if($operation==='bulk'){
            $ids=$d['messageIds']??null;if(!is_array($ids)||!array_is_list($ids)||count($ids)!==1)return $unknown;
            $id=self::identifier($ids[0]);
        }else $id=self::identifier($d['messageId']??null);
        if($id===null||($expectedId!==null&&$id!==$expectedId))return $unknown;
        if($operation!=='report')return self::result('smsir','accepted',$id,'1');
        $code=self::intCode($d['deliveryState']??null);
        return $code===null?$unknown:self::result('smsir',self::deliveryState('smsir',$code),$id,(string)$code);
    }
    /** Meli REST returns a single Value, with RetStatus envelope.
     * GetDeliveries2 has no echoed message ID: bind to the exact single-ID request.
     * No status on an unsuccessful HTTP/envelope is treated as delivery. */
    public static function meliResponse(int $httpCode,string $json,?string $expectedId=null):array{
        if($expectedId!==null)self::require(self::identifier($expectedId)!==null);
        $unknown=self::result('melipayamak','unknown',$expectedId);
        if($httpCode!==200||strlen($json)>65536)return $unknown;
        try{$b=json_decode($json,true,16,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}catch(\JsonException){return $unknown;}
        if(!is_array($b)||($b['RetStatus']??null)!==1||!is_string($b['StrRetStatus']??null)||!is_string($b['Value']??null))return $unknown;
        if($expectedId===null)return self::meliSendValue($b['Value']);
        if(!preg_match('/^-?[0-9]{1,6}$/D',$b['Value']))return $unknown;
        $code=(int)$b['Value'];return self::result('melipayamak',self::deliveryState('melipayamak',$code),$expectedId,(string)$code);
    }
    /** National provider's documented return value, after envelope is verified separately. */
    public static function meliSendValue(string $value): array {
        if(preg_match('/^[1-9][0-9]{15,19}$/D',$value))return self::result('melipayamak','accepted',$value);
        // Unverified/ambiguous values stay unknown; documented insufficient credit etc. are rejected.
        if(self::definitelyNotSubmitted('melipayamak',$value))return self::result('melipayamak','failed',null,$value);
        return self::result('melipayamak','unknown');
    }
    /** Receipt reconciliation, never use current provider configuration for a prior provider's receipt.
     * Caller MUST enforce identical persisted attempt/account revision and chronological ordering.
     * Terminal results are never downgraded. Contradictions require operator review.
     */
    public static function reconcile(array $previous,array $observed): array {
        foreach([$previous,$observed] as $v)self::require(array_keys($v)===['provider','state','message_id','provider_code']&&$v===self::result($v['provider'],$v['state'],$v['message_id'],$v['provider_code']));
        self::require($previous['provider']===$observed['provider']&&$previous['message_id']!==null&&$previous['message_id']===$observed['message_id']);
        $p=$previous['state'];$n=$observed['state'];
        if(in_array($p,['delivered','failed'],true))return ['receipt'=>$previous,'review'=>in_array($n,['delivered','failed'],true)&&$p!==$n];
        if(in_array($n,['unknown','not_requested','requesting'],true)||($p==='sent'&&$n==='accepted'))return ['receipt'=>$previous,'review'=>false];
        return ['receipt'=>$observed,'review'=>false];
    }
    /** Project only safe operational fields; no raw response/body, URL, OTP, credentials, recipient. */
    public static function safeReport(array $receipt,string $purpose,string $phone): array {
        self::require(in_array($purpose,['otp','ticket_link','registration','reminder','event_change','event_cancel','refund'],true));
        self::require(array_keys($receipt)===['provider','state','message_id','provider_code']&&$receipt===self::result($receipt['provider'],$receipt['state'],$receipt['message_id'],$receipt['provider_code']));
        $phone=self::mobile($phone);
        return ['purpose'=>$purpose,'provider'=>$receipt['provider'],'state'=>$receipt['state'],'recipient_mask'=>substr($phone,0,4).'*****'.substr($phone,-2),'may_offer_manual_resend'=>$receipt['state']==='failed'&&$purpose!=='otp'];
    }
}
