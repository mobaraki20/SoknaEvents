<?php
declare(strict_types=1);
namespace SoknaEvents\SmsLab;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Candidate only. Not loaded by the product. No caller-supplied URL or transport options.
 * Secrets are server-side arguments, never included in returned receipts or exceptions.
 * All operations require explicit invocation; no retry or fallback. No live credentials in QA.
 */
final class SmsHttpLab {
    public const MAX_BODY = 65536;
    public const MAX_HEADERS = 16384;
    public const CONNECT_MS = 3000;
    public const TOTAL_MS = 8000;
    private const HOSTS = ['kavenegar'=>'api.kavenegar.com','faraz'=>'api.iranpayamak.com','melipayamak'=>'rest.payamak-panel.com','smsir'=>'api.sms.ir'];
    /** Injected exchange is for synthetic qualification only. No public controller or activation. */
    public function __construct(private readonly \Closure $exchange) {}
    private static function check(bool $valid): void {if(!$valid) throw new InvalidArgumentException('invalid sms request configuration');}
    private static function credential(string $s): bool {return strlen($s)>=1 && strlen($s)<=256 && preg_match('/^[\x21-\x7e]+$/D',$s)===1 && !str_contains($s,'{') && !str_contains($s,'}');}
    /** Only descriptors built by SmsContract are accepted, not external input. */
    private static function prepare(string $provider,array $d,#[\SensitiveParameter] string $key,#[\SensitiveParameter] ?string $username): array {
        self::check(isset(self::HOSTS[$provider])&&self::credential($key));
        if($provider==='melipayamak') self::check($username!==null&&self::credential($username));
        else self::check($username===null);
        $url=$d['url'];
        if($provider==='kavenegar') {self::check(preg_match('/^[A-Za-z0-9_-]+$/D',$key)===1);$url=str_replace('{API_KEY}',$key,$url);}
        $u=parse_url($url);
        self::check(is_array($u)&&($u['scheme']??null)==='https'&&($u['host']??null)===self::HOSTS[$provider]&&!isset($u['user'])&&!isset($u['pass'])&&!isset($u['port'])&&!isset($u['fragment'])&&!isset($u['query']));
        $body=$d['body'];$headers=['Accept: application/json'];
        if($provider==='melipayamak'){$body['username']=$username;$body['password']=$key;}
        foreach($d['headers'] as $name=>$value){self::check($value==='{API_KEY}'&&in_array($name,['Api-Key','x-api-key'],true));$headers[]=$name.': '.$key;}
        $payload='';
        if($d['encoding']==='query') {self::check($d['method']==='GET');if($body)$url.='?'.http_build_query($body,'','&',PHP_QUERY_RFC3986);}
        elseif($d['encoding']==='form'){$headers[]='Content-Type: application/x-www-form-urlencoded';$payload=http_build_query($body,'','&',PHP_QUERY_RFC3986);}
        elseif($d['encoding']==='json'){$headers[]='Content-Type: application/json';$payload=json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
        else throw new InvalidArgumentException('invalid sms request configuration');
        self::check(strlen($url)<=2048&&strlen($payload)<=4096);
        return ['method'=>$d['method'],'url'=>$url,'headers'=>$headers,'body'=>$payload];
    }
    public function otp(string $provider,#[\SensitiveParameter] string $phone,#[\SensitiveParameter] string $code,string $template,#[\SensitiveParameter] string $key,#[\SensitiveParameter] ?string $username=null,string $parameter='Code',?string $line=null):array {
        $d=SmsContract::otpRequest($provider,$phone,$code,$template,$parameter,$line);
        return $this->request($provider,self::prepare($provider,$d,$key,$username),null);
    }
    public function report(string $provider,string $id,#[\SensitiveParameter] string $key,#[\SensitiveParameter] ?string $username=null):array {
        $d=SmsContract::reportRequest($provider,$id);
        return $this->request($provider,self::prepare($provider,$d,$key,$username),$id);
    }
    private function request(string $provider,#[\SensitiveParameter] array $wire,?string $id):array {
        $unknown=SmsContract::result($provider,'unknown',$id);
        try{$r=($this->exchange)($wire);}catch(Throwable){return $unknown;}
        if(!is_array($r)||!is_int($r['http']??null)||!is_string($r['body']??null)||strlen($r['body'])>self::MAX_BODY||$r['http']<200||$r['http']>=500||($r['http']>=300&&$r['http']<400))return $unknown;
        if($provider==='kavenegar')return SmsContract::kavenegarResponse($r['http'],$r['body'],$id);
        if($provider==='melipayamak')return self::meliResponse($r['http'],$r['body'],$id);
        // Missing official response/status contract: no speculative status, no retry.
        return $unknown;
    }
    /** SDK envelope Value/RetStatus; provisional, until real provider acceptance. */
    private static function meliResponse(int $http,string $json,?string $id):array {
        $unknown=SmsContract::result('melipayamak','unknown',$id);
        if($http!==200)return $unknown;
        try{$b=json_decode($json,true,16,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}catch(\JsonException){return $unknown;}
        if(!is_array($b)||($b['RetStatus']??null)!==1||!is_string($b['Value']??null))return $unknown;
        $value=$b['Value'];
        if($id===null)return SmsContract::meliSendValue($value);
        if(!preg_match('/^(?:0|[1-9][0-9]{0,2}|-1)$/D',$value))return $unknown;
        return SmsContract::result('melipayamak',SmsContract::deliveryState('melipayamak',(int)$value),$id,$value);
    }
    /** Production-style bounded native cURL exchange, not activated or network-tested in this lab.
     * Do not pass real credentials. Only the internally constructed wire is used.
     */
    public static function nativeCandidate(): self {
        return new self(static function(#[\SensitiveParameter] array $wire):array {
            if(!extension_loaded('curl')) throw new RuntimeException('sms transport unavailable');
            $ch=null;
            // Avoid provider URLs/keys in native warnings, even if PHP logging is enabled.
            set_error_handler(static function():bool {throw new RuntimeException('sms transport result unknown');});
            $body='';$headers=0;$oversize=false;
            try {
                $ch=curl_init();if($ch===false)throw new RuntimeException('sms transport unavailable');
                $opts=[CURLOPT_URL=>$wire['url'],CURLOPT_HTTPHEADER=>$wire['headers'],CURLOPT_CUSTOMREQUEST=>$wire['method'],
                    CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,
                    CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSLVERSION=>CURL_SSLVERSION_TLSv1_2,
                    CURLOPT_PROXY=>'',CURLOPT_CONNECTTIMEOUT_MS=>self::CONNECT_MS,CURLOPT_TIMEOUT_MS=>self::TOTAL_MS,CURLOPT_NOSIGNAL=>true,
                    CURLOPT_VERBOSE=>false,CURLOPT_HEADER=>false,CURLOPT_RETURNTRANSFER=>false,CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_1_1,
                    CURLOPT_FRESH_CONNECT=>true,CURLOPT_FORBID_REUSE=>true,
                    CURLOPT_HEADERFUNCTION=>static function($ch,string $line)use(&$headers,&$oversize):int{$headers+=strlen($line);if($headers>self::MAX_HEADERS){$oversize=true;return 0;}return strlen($line);},
                    CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$body,&$oversize):int{if(strlen($body)+strlen($chunk)>self::MAX_BODY){$oversize=true;return 0;}$body.=$chunk;return strlen($chunk);}];
                if(defined('CURLOPT_PROTOCOLS_STR')&&defined('CURLOPT_REDIR_PROTOCOLS_STR')){$opts[CURLOPT_PROTOCOLS_STR]='https';$opts[CURLOPT_REDIR_PROTOCOLS_STR]='https';}
                else {$opts[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;$opts[CURLOPT_REDIR_PROTOCOLS]=CURLPROTO_HTTPS;}
                if($wire['method']==='POST'){$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=$wire['body'];}
                else $opts[CURLOPT_HTTPGET]=true;
                if(!curl_setopt_array($ch,$opts)||curl_exec($ch)===false||$oversize)throw new RuntimeException('sms transport result unknown');
                return ['http'=>(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE),'body'=>$body];
            } finally {try {if($ch instanceof \CurlHandle)curl_close($ch);}finally{restore_error_handler();}}
        });
    }
}
