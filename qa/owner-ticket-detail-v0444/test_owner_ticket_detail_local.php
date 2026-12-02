<?php
declare(strict_types=1);
require __DIR__.'/../src/OwnerTicketDetailLab.php';
use SoknaEvents\AccountLab\OwnerTicketDetailLab as D;
$t=str_repeat('a',64);$n=str_repeat('b',64);$r='22222222-2222-4222-8222-222222222222';$checks=[];
foreach([['valid',$t,$n,$r,true],['empty token','',$n,$r,false],['short token',substr($t,1),$n,$r,false],['invalid token',str_repeat('z',64),$n,$r,false],['newline',$t."\n",$n,$r,false],['empty nonce',$t,'',$r,false],['nonhex nonce',$t,str_repeat('x',64),$r,false],['invalid reservation',$t,$n,'unknown',false],['uuid newline',$t,$n,$r."\n",false]] as [$name,$token,$nonce,$id,$expected])$checks[]=['name'=>$name,'passed'=>D::validRequest($token,$nonce,$id)===$expected];
$pass=!in_array(false,array_column($checks,'passed'),true);echo json_encode(['scope'=>'local input validation only','checks'=>$checks,'all_pass'=>$pass],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;exit($pass?0:1);
