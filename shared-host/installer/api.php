<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
try{
 [$origin,$prefix]=sokna_route();$root=sokna_root();$i=sokna_load($root);
 if(!$i->installed())throw new RuntimeException('not_installed');$cfg=$i->readPrivate('config.json');
 if($cfg['release']!==$i::RELEASE||$cfg['origin']!==$origin||$cfg['prefix']!==$prefix)throw new RuntimeException('configuration');
 require_once $root.'/core/PortableWeb.php';
 $p=$i::connect($cfg['db']);$c=new \SoknaEvents\SharedHost\TransactionCore($p);
 $ring=new \SoknaEvents\TicketKeyring($cfg['keys'],'initial');
 (new \SoknaEvents\SharedHost\PortableWeb($c,$ring,$origin,$prefix,$root.'/sessions',$root.'/media',$cfg['dummy'],$cfg['rate']))->serve();
}catch(Throwable){http_response_code(503);header('Cache-Control: no-store');header('Content-Type: application/json');echo '{"error":"unavailable"}';}
