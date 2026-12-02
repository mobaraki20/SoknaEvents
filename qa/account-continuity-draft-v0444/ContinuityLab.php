<?php
declare(strict_types=1);
namespace SoknaEvents\AccountLab;
require_once __DIR__.'/OtpLab.php';
use PDO; use RuntimeException; use SoknaEvents\OtpLab\{OtpLab,OtpStore};
// Synthetic candidate only. No UI, operational account migration or real delivery.
final class ContinuityConsumeStore implements OtpStore {
    public ?string $account=null;
    public function __construct(private PDO $pdo,private string $hash,#[\SensitiveParameter] private string $continuity){}
    public function issue(string $id,string $phone,string $ip,string $browser,string $verifier):bool {throw new RuntimeException('issue not allowed');}
    public function consume(string $id,string $phone,string $browser,string $verifier):bool {
        if($this->pdo->inTransaction())throw new RuntimeException('account transaction not permitted');
        $s=$this->pdo->prepare('SELECT events_core.account_lab_login(?,?,?,?,?,?)');
        $s->execute([$id,$phone,$browser,$verifier,$this->hash,$this->continuity]);
        $v=$s->fetchColumn();$this->account=is_string($v)?$v:null;return $this->account!==null;
    }
}
final class ContinuityLab {
    public function __construct(private PDO $pdo,#[\SensitiveParameter] private string $key){if(strlen($key)!==32)throw new RuntimeException('invalid key');}
    public static function newSecret():string{return bin2hex(random_bytes(16));}
    public static function validSecret(string $v):bool{return preg_match('/^[0-9a-f]{32}$/D',$v)===1;}
    public static function tag(#[\SensitiveParameter] string $key,#[\SensitiveParameter] string $secret,string $mobile):string {
        if(strlen($key)!==32||!self::validSecret($secret))throw new RuntimeException('invalid continuity proof');
        return hash_hmac('sha256','sokna-account-continuity-lab-v1|'.OtpLab::phone($mobile).'|'.$secret,$key);
    }
    public function login(string $id,string $mobile,string $nonce,#[\SensitiveParameter] string $code,#[\SensitiveParameter] string $secret):?array {
        try{$proof=self::tag($this->key,$secret,$mobile);}catch(\Throwable){return null;}
        $token=bin2hex(random_bytes(32));$store=new ContinuityConsumeStore($this->pdo,hash('sha256',$token),$proof);
        if(!(new OtpLab($store,$this->key))->verify($id,$mobile,$nonce,$code))return null;
        return ['account'=>$store->account,'token'=>$token];
    }
}
