<?php
declare(strict_types=1);
require __DIR__.'/CatalogLab.php';
use SoknaEvents\CatalogLab\CatalogLab as C;
$checks=[];
foreach(['minimal'=>'a','normal'=>'qa-public-1','maximum'=>str_repeat('a',80),'digit'=>'1'] as $name=>$value)$checks[]=['name'=>$name,'passed'=>C::validSlug($value)];
foreach(['empty'=>'','long'=>str_repeat('a',81),'uppercase'=>'QA','leading hyphen'=>'-a','spaces'=>'qa public','path'=>'qa/public','linebreak'=>"qa\n",'unicode'=>'سکنا','query'=>'qa?x=1','control'=>"qa\x00"] as $name=>$value)$checks[]=['name'=>$name,'passed'=>!C::validSlug($value)];
$pass=count($checks)===14&&!in_array(false,array_column($checks,'passed'),true);
echo json_encode(['scope'=>'local input validation only','checks'=>$checks,'all_pass'=>$pass],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
exit($pass?0:1);
