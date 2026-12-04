<?php
declare(strict_types=1);
// Separate disposable installation for the existing payment CI. Not in any ZIP.
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||$argc!==4)throw new RuntimeException('fixture only');
[$script,$root,$tokenFile,$origin]=$argv;
if(!preg_match('~^https://localhost:[0-9]{1,5}$~D',$origin))throw new RuntimeException('fixture only');
require $root.'/control/Slots.php';
require $root.'/core/TransactionCore.php';require $root.'/core/Installer.php';
$i=new \SoknaEvents\Install\Installer($root);$slot=new \SoknaEvents\Update\Slots($root);$dir=$slot->activeCore();
$password=bin2hex(random_bytes(24));
$b=['db_host'=>'127.0.0.1','db_port'=>getenv('DB_PORT'),'db_name'=>'sokna_checkout_browser','db_user'=>'events_qa','db_password'=>'disposable-ci-only','admin_user'=>'qa-checkout-manager','admin_password'=>$password,'brand'=>'Synthetic checkout'];
$i->run($b,file_get_contents($tokenFile),$origin,'/events',file_get_contents($dir.'/schema.sql'));
[$db,$payment]=\SoknaEvents\Install\Installer::installedConnection($i->readPrivate('config.json'),$dir.'/schema.sql');
$c=new \SoknaEvents\SharedHost\TransactionCore($db,$payment);$actor=$db->query('SELECT id FROM users WHERE enabled=1')->fetchColumn();
$event='00000000-0000-4000-8000-000000000031';$start=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->modify('+1 day');
$c->saveEvent($actor,'1',['id'=>$event,'version'=>0,'title'=>'ورکشاپ آزمایشی عطرسازی','venue'=>'سالن آزمایشی سکنا','starts_at'=>$start->format('Y-m-d\TH:i'),'ends_at'=>$start->modify('+2 hours')->format('Y-m-d\TH:i'),'capacity'=>12,'slug'=>'qa-checkout-browser','summary'=>'Synthetic','price_irr'=>'125000']);
foreach([1=>'schedule',2=>'open',3=>'publish'] as $v=>$action)$c->eventAction($actor,'1',$event,$v,$action);
echo json_encode(['username'=>$b['admin_user'],'password'=>$password,'event'=>$event],JSON_THROW_ON_ERROR);
