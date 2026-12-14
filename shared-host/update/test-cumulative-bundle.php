<?php
declare(strict_types=1);
// Local private transport witness. No DB or state mutation. Never upload private input to CI.
require __DIR__.'/Slots.php';
use SoknaEvents\Update\CumulativeBundle as B;
if(PHP_SAPI!=='cli'||$argc!==4||getenv('GITHUB_ACTIONS')==='true')throw new RuntimeException('offline test inputs');
[$script,$path,$key,$receipt]=$argv;$pk=file_get_contents($key);$checks=[];
function check(string $name,bool $ok):void{global $checks;if(!$ok)throw new RuntimeException($name);$checks[]=$name;echo "PASS $name\n";}
function reject(string $name,callable $f):void{try{$f();}catch(Throwable){check($name,true);return;}throw new RuntimeException('not rejected: '.$name);}
$sha=hash_file('sha256',$path);$v=B::open($path,$pk);$m=$v['manifest'];$e=$m['packages'];check('outer signature, all exact member bytes and child/plan signatures',count($e)===8&&$sha===$v['archive_sha256']);
$source='ae4a1251b85e80bb1cde8412b67bee22c48acf7c5a0bcffa038771f995898a26';$media='8ae8fbf1ff5adff9f4d01ba7de38ea06403e5b3e8706ab03d2a15c1af927870a';$target='51d3298691c9a52240f370dc54b8117e5ea769d82fdff54115688c40ec31d3d3';
function state(string $release,string $schema,int $seq,int $hw):array{return ['current'=>$release,'schema'=>$schema,'sequence'=>$seq,'high_water'=>$hw,'phase'=>'ready','candidate'=>null];}
$families=['MariaDB'=>['398913984918b471036d2c43622c9bccbe36582918533efa8c042558c53dde3f','e2cc6f0753ddbeb1f025b425897d001896065398b07e0f372b5bf728de012b72','b7bc5b9f356aa7967dc32c54cba836581957d618b6d51e564ae7910cfa11da9c'],'MySQL'=>['654579e850c6fd2471d6cf5d805a17f8c3221ac00232b42593b07da98bbe8e22','9fad704790b605eb182d280547f47c273a019a2aa04a81659a1661a5c5bffdb4','58167326a31b7323b32655bd68ad401207107d0056e008c0383ec99191ecbcf7']];$routes=[];
foreach($families as $family=>[$start,$middle,$final]){
 foreach(['057-baseline'=>['baseline',0],'058-baseline'=>['baseline',0],'057-upgraded'=>['eux01-057',4],'058-upgraded'=>['eux01-058',5]] as $label=>[$release,$seq]){
  $r=B::route($m,state($release,$source,$seq,$seq),$start);check("$family/$label exact two-member route",count($r)===2&&$r[0]['from']===$release&&$r[0]['release']==='crm33-media-v6'&&$r[0]['before']===$start&&$r[0]['after']===$middle&&$r[1]['before']===$middle&&$r[1]['after']===$final&&$r[1]['release']==='crm33-v7');$routes[$family.'/'.$label]=array_column($r,'sha256');
 }
 $r=B::route($m,state('crm33-media-v6',$media,6,6),$middle);check("$family resume from accepted intermediate",count($r)===1&&$r[0]['release']==='crm33-v7'&&$r[0]['after']===$final);
 check("$family already exact target is no-op",B::route($m,state('crm33-v7',$target,7,7),$final)===[]);
 reject("$family wrong final fingerprint",fn()=>B::route($m,state('crm33-v7',$target,7,7),$start));
}
$fp=$families['MariaDB'][0];$s=state('baseline',$source,0,0);
reject('unknown release',fn()=>B::route($m,state('unknown',$source,0,0),$fp));
reject('wrong schema',fn()=>B::route($m,state('baseline',$media,0,0),$fp));
reject('schema drift or unsupported engine fingerprint',fn()=>B::route($m,$s,str_repeat('0',64)));
reject('high-water already consumed first sequence',fn()=>B::route($m,state('baseline',$source,0,6),$fp));
reject('high-water already consumed second sequence',fn()=>B::route($m,state('crm33-media-v6',$media,6,7),$families['MariaDB'][1]));
reject('pending candidate',fn()=>B::route($m,array_replace($s,['candidate'=>'crm33-media-v6','phase'=>'staged']),$fp));
reject('invalid state missing candidate',function()use($m,$s,$fp){unset($s['candidate']);B::route($m,$s,$fp);});
reject('ambiguous route even if identical endpoint',function()use($m,$s,$fp){$r=B::route($m,$s,$fp);$m['packages'][]=$r[0];B::route($m,$s,$fp);});
reject('incomplete route is rejected before mutation',function()use($m,$s,$fp){$m['packages']=array_values(array_filter($m['packages'],fn($e)=>$e['release']!=='crm33-v7'));B::route($m,$s,$fp);});
reject('incorrect sequence at apparent target',fn()=>B::route($m,state('crm33-v7',$target,6,7),$families['MariaDB'][2]));
reject('wrong public trust',fn()=>B::open($path,str_repeat('x',32)));
function changed(string $src,callable $change,callable $test):void{$p=tempnam(sys_get_temp_dir(),'bundle-negative-');chmod($p,0600);try{copy($src,$p);$z=new ZipArchive();if($z->open($p)!==true)throw new RuntimeException('fixture');$change($z);if(!$z->close())throw new RuntimeException('fixture');$test($p);}finally{unlink($p);}}
changed($path,function($z){$s=$z->getFromName('bundle.sig');$s[0]=chr(ord($s[0])^1);$z->addFromString('bundle.sig',$s);},fn($p)=>reject('tampered outer signature',fn()=>B::open($p,$pk)));
changed($path,function($z){$v=$z->getFromName('bundle.json');$z->addFromString('bundle.json',str_replace('crm33-v7','crm33-x7',$v));},fn($p)=>reject('tampered catalog',fn()=>B::open($p,$pk)));
changed($path,function($z)use($e){$n=B::memberName($e[0]['sha256']);$v=$z->getFromName($n);$v[100]=chr(ord($v[100])^1);$z->addFromString($n,$v);},fn($p)=>reject('tampered child at unchanged size',fn()=>B::open($p,$pk)));
changed($path,fn($z)=>$z->addFromString('../injected','x'),fn($p)=>reject('unexpected/traversal entry',fn()=>B::open($p,$pk)));
changed($path,fn($z)=>$z->deleteName(B::memberName($e[0]['sha256'])),fn($p)=>reject('missing child',fn()=>B::open($p,$pk)));
changed($path,fn($z)=>$z->setExternalAttributesName(B::memberName($e[0]['sha256']),ZipArchive::OPSYS_UNIX,0120777<<16),fn($p)=>reject('symlink member',fn()=>B::open($p,$pk)));
$z=new ZipArchive();if($z->open($path,ZipArchive::RDONLY)!==true)throw new RuntimeException('archive');try{foreach($e as $member){$f=B::member($z,$member);try{$p=stream_get_meta_data($f)['uri'];check('private temporary member '.$member['sha256'],(fileperms($p)&0077)===0&&hash_file('sha256',$p)===$member['sha256']);}finally{fclose($f);}check('temporary member removed '.$member['sha256'],!file_exists($p));}}finally{$z->close();}
// A valid child manifest with tampered payload must be rejected before outer signing.
$z=new ZipArchive();if($z->open($path,ZipArchive::RDONLY)!==true)throw new RuntimeException('fixture');$f=B::member($z,$e[0]);try{$child=stream_get_meta_data($f)['uri'];changed($child,function($z){$n='core/Installer.php';$v=$z->getFromName($n);$v[100]=chr(ord($v[100])^1);$z->addFromString($n,$v);$z->setCompressionName($n,ZipArchive::CM_STORE);$z->setExternalAttributesName($n,ZipArchive::OPSYS_UNIX,0100600<<16);},fn($p)=>reject('valid signed child manifest with corrupted payload',fn()=>B::describe($p,$pk)));}finally{fclose($f);$z->close();}
check('exact original bundle unchanged',hash_file('sha256',$path)===$sha);
file_put_contents($receipt,json_encode(['classification'=>'OFFLINE_CUMULATIVE_ROUTING_AND_TRANSPORT_COMPONENT_ONLY_NOT_INSTALL','production_authorized'=>false,'php'=>PHP_VERSION,'archive_sha256'=>$sha,'checks'=>$checks,'count'=>count($checks),'routes'=>$routes,'runtime_integration'=>'NOT_RUN','live_database'=>'NOT_RUN','control_universality'=>'NOT_IMPLEMENTED'],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
