<?php
declare(strict_types=1);
namespace SoknaEvents\AccountLab;
require_once __DIR__.'/OtpLab.php';
use PDO; use RuntimeException; use SoknaEvents\OtpLab\{OtpLab,OtpStore,PgOtpStore};
// One-use adapter: OTP consume and account/session issuance are a single DB statement.
final class AccountConsumeStore implements OtpStore {
    public ?string $account=null;
    public function __construct(private PDO $pdo,private string $hash){}
    public function issue(string $id,string $phone,string $ip,string $browser,string $verifier):bool {throw new RuntimeException('issue not allowed');}
    public function consume(string $id,string $phone,string $browser,string $verifier):bool {
        if($this->pdo->inTransaction())throw new RuntimeException('account transaction not permitted');
        $s=$this->pdo->prepare('SELECT events_core.account_lab_login(?,?,?,?,?)');$s->execute([$id,$phone,$browser,$verifier,$this->hash]);
        $v=$s->fetchColumn();$this->account=is_string($v)?$v:null;return $this->account!==null;
    }
}
final class AccountLab {
    public function __construct(private PDO $pdo,#[\SensitiveParameter] private string $key){if(strlen($key)!==32)throw new RuntimeException('invalid account key');}
    public static function nonce():string{return bin2hex(random_bytes(32));}
    private static function valid(string $v):bool{return preg_match('/^[0-9a-f]{64}$/D',$v)===1;}
    private function browser(string $nonce):string {if(!self::valid($nonce))throw new RuntimeException('invalid browser');return hash_hmac('sha256','sokna-otp-lab-v1|browser|'.$nonce,$this->key);}
    public function csrf(string $nonce):string {if(!self::valid($nonce))throw new RuntimeException('invalid browser');return hash_hmac('sha256','sokna-account-lab-v1|csrf|'.$nonce,$this->key);}
    public function request(string $mobile,string $address,string $nonce,callable $fakeSink):?string{return (new OtpLab(new PgOtpStore($this->pdo),$this->key))->request($mobile,$address,$nonce,$fakeSink);}
    public function login(string $id,string $mobile,string $nonce,#[\SensitiveParameter] string $code):?array {
        $token=self::nonce();$store=new AccountConsumeStore($this->pdo,hash('sha256',$token));
        if(!(new OtpLab($store,$this->key))->verify($id,$mobile,$nonce,$code))return null;
        return ['account'=>$store->account,'token'=>$token];
    }
    public function session(#[\SensitiveParameter] string $token,string $nonce):?string {
        if(!self::valid($token)||!self::valid($nonce))return null;
        $s=$this->pdo->prepare('SELECT events_core.account_lab_session(?,?)');$s->execute([hash('sha256',$token),$this->browser($nonce)]);$v=$s->fetchColumn();return is_string($v)?$v:null;
    }
    public function logout(#[\SensitiveParameter] string $token,string $nonce):void {
        if(!self::valid($token)||!self::valid($nonce))return;
        $s=$this->pdo->prepare('SELECT events_core.account_lab_logout(?,?)');$s->execute([hash('sha256',$token),$this->browser($nonce)]);
    }
}
