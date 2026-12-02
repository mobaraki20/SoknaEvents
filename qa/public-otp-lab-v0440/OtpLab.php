<?php
declare(strict_types=1);
namespace SoknaEvents\OtpLab;
use PDO; use RuntimeException;
interface OtpStore {
    public function issue(string $id,string $phone,string $ip,string $browser,string $verifier):bool;
    public function consume(string $id,string $phone,string $browser,string $verifier):bool;
}
final class PgOtpStore implements OtpStore {
    public function __construct(private PDO $pdo){}
    private function call(string $sql,array $args):bool {
        // Network dispatch must never occur inside an uncommitted transaction.
        if($this->pdo->inTransaction())throw new RuntimeException('otp transaction not permitted');
        $s=$this->pdo->prepare($sql);$s->execute($args);return $s->fetchColumn()===true;
    }
    public function issue(string $id,string $phone,string $ip,string $browser,string $verifier):bool{return $this->call('SELECT events_core.otp_lab_issue(?,?,?,?,?)',[$id,$phone,$ip,$browser,$verifier]);}
    public function consume(string $id,string $phone,string $browser,string $verifier):bool{return $this->call('SELECT events_core.otp_lab_consume(?,?,?,?)',[$id,$phone,$browser,$verifier]);}
}
// Isolated lab: no HTTP route, no production sender, no login session issuance.
final class OtpLab {
    public function __construct(private OtpStore $store,#[\SensitiveParameter] private string $key){if(strlen($key)!==32)throw new RuntimeException('invalid otp key');}
    public static function phone(string $s):string {
        $s=strtr(trim($s),array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩',-1,PREG_SPLIT_NO_EMPTY),str_split('01234567890123456789')));
        if(preg_match('/^09[0-9]{9}$/D',$s))return '+98'.substr($s,1);
        if(preg_match('/^(?:\+98|0098)9[0-9]{9}$/D',$s))return '+98'.substr($s,-10);
        throw new RuntimeException('invalid mobile');
    }
    private function tag(string $purpose,string $value):string{return hash_hmac('sha256','sokna-otp-lab-v1|'.$purpose.'|'.$value,$this->key);}
    private function browser(string $nonce):string{if(!preg_match('/^[0-9a-f]{64}$/D',$nonce))throw new RuntimeException('invalid browser binding');return $this->tag('browser',$nonce);}
    private function ip(string $ip):string{$packed=inet_pton($ip);if($packed===false)throw new RuntimeException('invalid client address');if(strlen($packed)===16&&substr($packed,0,12)===str_repeat("\0",10)."\xff\xff")$packed=substr($packed,12);if(strlen($packed)===16)$packed=substr($packed,0,8).str_repeat("\0",8);return $this->tag('ip',bin2hex($packed));}
    private static function uuid():string{$b=random_bytes(16);$b[6]=chr((ord($b[6])&15)|64);$b[8]=chr((ord($b[8])&63)|128);$h=bin2hex($b);return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);}
    private function proof(string $id,string $phone,string $browser,#[\SensitiveParameter] string $code):string{return $this->tag('code',$id.'|'.$phone.'|'.$browser.'|'.$code);}
    // Only the disposable fake sink receives code. Caller must not log it.
    public function request(string $mobile,string $address,string $nonce,callable $fakeSink):?string {
        $phone=self::phone($mobile);$browser=$this->browser($nonce);$ip=$this->ip($address);$id=self::uuid();$code=sprintf('%06d',random_int(0,999999));$p=$this->tag('phone',$phone);
        try{if(!$this->store->issue($id,$p,$ip,$browser,$this->proof($id,$p,$browser,$code)))return null;}
        catch(\Throwable){throw new RuntimeException('otp store unavailable');}
        // Claim is durable before dispatch; unknown result never retries automatically.
        try{$fakeSink($phone,$code);}catch(\Throwable){}finally{unset($code);}
        return $id;
    }
    public function verify(string $id,string $mobile,string $nonce,#[\SensitiveParameter] string $code):bool {
        if(!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$id)||!preg_match('/^[0-9]{6}$/D',$code))return false;
        try{$phone=$this->tag('phone',self::phone($mobile));$browser=$this->browser($nonce);return $this->store->consume($id,$phone,$browser,$this->proof($id,$phone,$browser,$code));}catch(\Throwable){return false;}
    }
}
