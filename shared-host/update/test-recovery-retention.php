<?php
declare(strict_types=1);
// Only CI synthetic installed package.
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('GITHUB_ACTIONS')!=='true')throw new RuntimeException('CI only');
$root=realpath($argv[1]);require $root.'/control/Slots.php';
use SoknaEvents\Update\Slots;
$lock=Slots::runtimeLock($root,true);
try{
 $slot=new Slots($root);$dir=$slot->activeCore();require $dir.'/TransactionCore.php';require $dir.'/Installer.php';require $dir.'/BackupWorker.php';
 $i=new \SoknaEvents\Install\Installer($root);$cfg=$i->readPrivate('config.json');$p=$i::connect($cfg['db']);$s=$slot->state();
 $store=$root.'/backups';$pin=$s['recovery']['name'];$receipt=json_decode(file_get_contents($store.'/'.$pin.'.json'),true);
 // Copy verified historical bytes with synthetic timestamps. Do not invent business history.
 $receipt['created_at']=time()-86400;file_put_contents($store.'/'.$pin.'.json',json_encode($receipt));
 for($n=0;$n<8;$n++){
  $name='sokna-recovery-'.bin2hex(random_bytes(16)).'.skb';$dest=$store.'/'.$name;
  copy($store.'/'.$pin,$dest);chmod($dest,0600);
  $r=array_replace($receipt,['name'=>$name,'created_at'=>time()-7200-$n,'modified_at'=>filemtime($dest)]);
  file_put_contents($dest.'.json',json_encode($r));chmod($dest.'.json',0600);
 }
 $orphan=$store.'/sokna-recovery-'.bin2hex(random_bytes(16)).'.skb';copy($store.'/'.$pin,$orphan);chmod($orphan,0600);
 $new=\SoknaEvents\Recovery\BackupWorker::recoveryPoint($p,$root,$cfg);
 $names=glob($store.'/sokna-recovery-*.skb.json');
 if(count($names)!==6||!is_file($store.'/'.$pin)||!is_file($orphan)||!is_file($new['path']))throw new RuntimeException('retention');
 foreach($names as $path){$r=json_decode(file_get_contents($path),true);if(hash_file('sha256',substr($path,0,-5))!==$r['sha256'])throw new RuntimeException('retained bytes');}
 echo "PASS five recent recovery points plus pinned pre-migration point and unknown orphan preserved\n";
 // A missing active point must prevent all automatic internal deletion.
 rename($store.'/'.$pin,$store.'/'.$pin.'.qa-hold');
 $before=count(glob($store.'/sokna-recovery-*.skb.json'));
 try{\SoknaEvents\Recovery\BackupWorker::recoveryPoint($p,$root,$cfg);
  if(count(glob($store.'/sokna-recovery-*.skb.json'))!==$before+1)throw new RuntimeException('missing point retention');
 }finally{rename($store.'/'.$pin.'.qa-hold',$store.'/'.$pin);}
 echo "PASS missing pinned recovery point prevents automatic internal deletion\n";
}finally{flock($lock,LOCK_UN);fclose($lock);}
