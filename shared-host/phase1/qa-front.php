<?php
declare(strict_types=1);
// Isolated CI runner only; not a distributable front controller.
ini_set('display_errors','0');
try{
 if(!in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)||($_SERVER['HTTPS']??'')!=='on')throw new RuntimeException('QA only');
 $root='/var/lib/sokna-shared-qa';
 $prefix=str_starts_with($_SERVER['REQUEST_URI']??'','/events-test/')?'/events-test':'';
 $cfg=json_decode(file_get_contents($root.'/'.($prefix===''?'root':'sub').'.json'),true,32,JSON_THROW_ON_ERROR);
 if($cfg['qa_only']!==true||$cfg['prefix']!==$prefix)throw new RuntimeException('QA only');
 require '/var/lib/sokna-shared-qa/core/PortableWeb.php';
 $db=new PDO($cfg['dsn'],$cfg['user'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $core=new \SoknaEvents\SharedHost\TransactionCore($db);
 $ring=new \SoknaEvents\TicketKeyring($cfg['keys'],'qa1');
 (new \SoknaEvents\SharedHost\PortableWeb($core,$ring,$cfg['origin'],$prefix,$cfg['session'],$cfg['media'],$cfg['dummy'],$cfg['rate']))->serve();
}catch(Throwable){http_response_code(503);header('Content-Type: application/json');echo '{"error":"unavailable"}';}
