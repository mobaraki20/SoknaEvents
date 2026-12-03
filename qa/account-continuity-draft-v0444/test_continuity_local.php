<?php
declare(strict_types=1);
require __DIR__.'/../src/ContinuityLab.php';
use SoknaEvents\AccountLab\ContinuityLab as C;
$checks=[];function check($name,$ok){global $checks;$checks[]=['name'=>$name,'passed'=>$ok];}
$key=str_repeat('k',32);$s=C::newSecret();$t=C::newSecret();$m='09000000111';
check('generated secret has 128-bit encoding',C::validSecret($s)&&strlen(hex2bin($s))===16);
check('two generated secrets differ',$s!==$t);
check('reject empty, short, malformed and trailing newline',!C::validSecret('')&&!C::validSecret('1234')&&!C::validSecret(str_repeat('z',32))&&!C::validSecret($s."\n"));
$a=C::tag($key,$s,$m);check('normalized phone same tag',$a===C::tag($key,$s,'+989000000111'));
check('independent secret required',$a!==C::tag($key,$t,$m));
check('separate phone scope',$a!==C::tag($key,$s,'09000000112'));
check('key separation',$a!==C::tag(str_repeat('j',32),$s,$m));
check('only digest returned',strlen($a)===64&&$a!==$s);
try{C::tag($key,'bad',$m);check('invalid rejected',false);}catch(RuntimeException){check('invalid rejected',true);}
$out=['scope'=>'local PHP only; no database, no network','checks'=>$checks,'all_pass'=>!in_array(false,array_column($checks,'passed'),true)];echo json_encode($out,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;exit($out['all_pass']?0:1);
