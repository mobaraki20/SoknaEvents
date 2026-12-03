<?php
declare(strict_types=1);
namespace SoknaEvents;
use RuntimeException;
require_once __DIR__.'/TicketCrypto.php';
final class TicketKeyring {
 private array $keys=[];
 private TicketCrypto $active;
 public function __construct(array $entries,string $activeVersion) {
  if(!array_is_list($entries)||count($entries)<1||count($entries)>16)throw new RuntimeException('invalid key configuration');
  $seen=[];
  foreach($entries as $entry){
   if(!is_array($entry)||count($entry)!==2||!is_string($entry['version']??null)||!is_string($entry['key']??null))throw new RuntimeException('invalid key configuration');
   $version=$entry['version'];$encoded=$entry['key'];$key=base64_decode($encoded,true);
   if($key===false||strlen($key)!==32||base64_encode($key)!==$encoded)throw new RuntimeException('invalid key configuration');
   $id='v:'.$version;$fingerprint=hash('sha256',$key);
   if(isset($this->keys[$id])||isset($seen[$fingerprint]))throw new RuntimeException('invalid key configuration');
   $this->keys[$id]=new TicketCrypto($key,$version);$seen[$fingerprint]=true;
  }
  $this->active=$this->keys['v:'.$activeVersion]??throw new RuntimeException('invalid key configuration');
 }
 public function activeCrypto():TicketCrypto {return $this->active;}
 public function forVersion(string $version):TicketCrypto {return $this->keys['v:'.$version]??throw new RuntimeException('ticket unavailable');}
}
