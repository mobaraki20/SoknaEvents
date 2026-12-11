<?php
declare(strict_types=1);
namespace SoknaEvents;
use RuntimeException;
final class TicketCrypto {
    public function __construct(private string $key,private string $version) { if(strlen($key)!==32||!preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$version))throw new RuntimeException('invalid key configuration'); }
    private function aad(string $event,string $res): string {return json_encode(['sokna-ticket-v1',$event,$res,$this->version],JSON_THROW_ON_ERROR);}
    public function issue(string $event,string $res): array { $token=bin2hex(random_bytes(32));$n=random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);$c=sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($token,$this->aad($event,$res),$n,$this->key);return ['hash'=>hash('sha256',$token),'ciphertext'=>base64_encode($n.$c),'version'=>$this->version]; }
    /** Separate purpose key; link proof is not the QR or a derivative computable by its holder. */
    public function linkProof(string $event,string $res,string $ticketHash):string{
        if(!preg_match('/^[a-f0-9]{64}$/D',$ticketHash))throw new RuntimeException('invalid ticket hash');
        $key=hash_hmac('sha256','sokna-ticket-share-key-v1',$this->key,true);
        try{return hash_hmac('sha256',json_encode(['sokna-ticket-share-v1',$event,$res,$this->version,$ticketHash],JSON_THROW_ON_ERROR),$key);}
        finally{sodium_memzero($key);}
    }
    public function decrypt(string $cipher,string $event,string $res): string { $raw=base64_decode($cipher,true);if($raw===false||strlen($raw)!==104)throw new RuntimeException('invalid ticket cipher');$n=substr($raw,0,24);$v=sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw,24),$this->aad($event,$res),$n,$this->key);if($v===false||!preg_match('/^[0-9a-f]{64}$/D',$v))throw new RuntimeException('invalid ticket cipher');return $v; }
}
