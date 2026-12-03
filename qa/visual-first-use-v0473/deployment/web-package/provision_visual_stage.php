<?php
declare(strict_types=1);
// First-use only: never an HTTP endpoint. No live database, existing installation,
// checkout, or recovery. Actual target requires independent acceptance and authorization.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../staging/PrivateStage.php';
use SoknaEvents\PrivateStage;
use SoknaEvents\Bootstrap;
final class VisualStageProvision {
 private const ROOT=__DIR__.'/../..';
 private const PERMS=['reservations.write','reservations.confirm','payments.manual','admission.confirm:event','events.manage','tickets.distribute','reports.read','reports.finance','iam.manage','brand.manage'];
 private const MIGRATIONS=[
  '001_schema.sql'=>'38369aa687cb4fa78d07a9d43faa2be21ebd9de15993c8010ae452a90b110d68',
  '002_relational_guards.sql'=>'546a40333d194ca431f8bfa6172410926895343ecfca3718e59151c7d1a6faab',
  '003_core_commands.sql'=>'374d1928244488aed3b765aea0504785d98b75cf0169e4bb550f175dea157d2b',
  '004_reservation_lifecycle.sql'=>'f3a18bf0e3ef7cddf3274c098f1c30105cd32db429564034941fcf9e7950deb5',
  '005_runtime_boundary.sql'=>'6fcd1356a37e08e438486b7fca89d430a0a9ae78a00376d412291cab9bd9ccb9',
  '006_qr_boundary.sql'=>'455745a452511feb51a0f7b962bfc90b4591a06d983d6812aa7f0d1b941ae544',
  '007_staff_read_boundary.sql'=>'0275ce54ab92b92cff036f030528b1c6ec56642a51365452d65f9ba0d61954f3',
  '008_registration_read_boundary.sql'=>'934dd28eca6adedb6150b43eba75add8270aae4f5e9bae088bc437a6688f335a',
  '009_ticket_delivery_boundary.sql'=>'3fe1b5daaf48754c9f4949de26af0323d7975bc7a8bac6ba77ab4f7cde74ee21',
  '010_event_management_boundary.sql'=>'69909cd06b6c56823002dd02ef7405802135d1093e533e2ea589dd0b68e8c6e8',
  '011_event_media_boundary.sql'=>'c556bfd9ddcca37c3dbb44ef57a18f6f937ed8bd71398af79b34d15bcbc7da56',
  '012_event_report_boundary.sql'=>'7e6a2576e3192d20dcc29c7a0b2706270f0c2d254c72cdf1428cd8e2af20976e',
  '013_reservation_adjustment_boundary.sql'=>'486092a4031ae3b719224679fa205671156fbd7ec0edd2243d2c9c8903afcf61',
  '014_event_cancellation_boundary.sql'=>'4f13d5153119b22226a373e5a3dee47bebde3f1fb4e7dae062f59150a68ddaeb',
  '015_complimentary_registration.sql'=>'4529941fe356d53cf48523277ee75dc11d73c1395958aa275ce6af3620ded9ce',
  '016_manual_discount.sql'=>'191f544747803a3fd628977b4c744cff3e1700ed117a431647b981e540e7c603',
  '017_automatic_offers.sql'=>'54b1e94b31977a2d60f498e8ddec11879476f643be4af1a803679be4a673818d',
  '018_discount_codes.sql'=>'49621138ed43d60f916f098436177b7afa4760f66d9258eb6d56c1e6f2809290',
  '019_ticket_sms_history.sql'=>'8f8138602e2734484dd47d62e2049059e38872b24a450f20ea794aec111f5813',
 ];
 private const MODULES=[
  '026_staff_admin.sql'=>'1236e02cfc29535ab054234516212331b9bccc1a8e09d065a204333f7ab0e79b',
  '027_staff_admin_reauth.sql'=>'fb21b8dc69308e93567b3159947341a3e949db0a1372a8e8c7b8e0a590babfad',
  '028_event_tariffs.sql'=>'9334c2970bdf6dc4f7634e0a406594e5af046b9b0dc018d5649e0f94d854ac33',
  '029_brand_text.sql'=>'d76093620f28cc83cae04a15c2e4e4e58e26f2af4450cacaf31ac74e009d39ad',
  '030_brand_appearance.sql'=>'e5b0b2f0c2371c0c6078297b735425376ccd2c5967d0e055e7e5096fe7d01d25',
  '031_visual_snapshots.sql'=>'100a22a47794f74ec037f827995fd67a3585ea5e437a23409eaf8c14c4bd16bf',
 ];
 private static function need(bool $ok):void{if(!$ok)throw new RuntimeException('refused');}
 private static function disjoint(string $a,string $b):bool{return $a!==$b&&!str_starts_with($a,$b.'/')&&!str_starts_with($b,$a.'/');}
 private static function uuid():string{$b=random_bytes(16);$b[6]=chr((ord($b[6])&15)|64);$b[8]=chr((ord($b[8])&63)|128);return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($b),4));}
 public static function input(string $path):array {
  $root=realpath(self::ROOT);self::need($root!==false&&realpath($path)===$path&&!is_link($path)&&is_file($path)&&(fileperms($path)&0777)===0600&&filesize($path)<=8192&&self::disjoint($path,$root));
  $d=json_decode((string)file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
  $keys=['origin','stage_gate_user','dsn','admin_user','admin_password','staff_user','staff_password','private_dir','organization_name'];
  self::need(is_array($d)&&!array_diff($keys,array_keys($d))&&!array_diff(array_keys($d),$keys));
  foreach($d as $v)self::need(is_string($v)&&$v!==''&&!str_contains($v,"\0")&&!str_starts_with($v,'REPLACE_'));
  self::need(strlen($d['origin'])<=253&&preg_match('~^https://[a-z0-9](?:[a-z0-9-]{0,40})-(?:test|stage)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$~D',$d['origin'])===1);
  self::need(preg_match('/^pgsql:host=127\.0\.0\.1;port=([1-9][0-9]{0,4});dbname=(sokna_events_stage_[a-z0-9_]{1,32})$/D',$d['dsn'],$m)===1&&(int)$m[1]<=65535);
  $d['dbname']=$m[2];
  foreach(['stage_gate_user','admin_user','staff_user'] as $k)self::need(preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$d[$k])===1);
  self::need($d['admin_user']!=='events_runtime'&&$d['admin_user']!=='events_owner'&&$d['staff_user']!==$d['stage_gate_user']);
  self::need(strlen($d['staff_password'])>=16&&strlen($d['staff_password'])<=128&&strlen($d['admin_password'])<=1024&&$d['staff_password']!==$d['admin_password']);
  self::need(strlen($d['organization_name'])<=160&&preg_match('/^[^\x00-\x1f\x7f]+$/uD',$d['organization_name'])===1);
  $private=$d['private_dir'];self::need($private!=='/'&&self::disjoint($private,$root)&&self::disjoint($private,$path));
  foreach([$private,$private.'/sessions',$private.'/media'] as $dir)self::need(realpath($dir)===$dir&&!is_link($dir)&&is_dir($dir)&&is_writable($dir)&&(fileperms($dir)&0777)===0700);
  foreach([$private.'/sessions',$private.'/media'] as $dir)self::need(scandir($dir)===['.','..']);
  self::need(!file_exists($private.'/config.json')&&!is_link($private.'/config.json'));
  return $d;
 }
 private static function sql(PDO $p,string $s,array $a=[]):void{$q=$p->prepare($s);$q->execute($a);}
 public static function provision(array $d):void {
  $files=glob(self::ROOT.'/migrations/*.sql');self::need(count($files)===19);
  foreach($files as $i=>$f)self::need(!is_link($f)&&isset(self::MIGRATIONS[basename($f)])&&hash_file('sha256',$f)===self::MIGRATIONS[basename($f)]&&str_starts_with(basename($f),sprintf('%03d_',$i+1)));
  foreach(self::MODULES as $n=>$hash){$f=self::ROOT.'/candidate/'.$n;self::need(is_file($f)&&!is_link($f)&&hash_file('sha256',$f)===$hash);}
  self::need(extension_loaded('pdo_pgsql'));
  $p=new PDO($d['dsn'],$d['admin_user'],$d['admin_password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>3]);
  $file=$d['private_dir'].'/config.json';$created=false;$commitAttempted=false;$out=null;
  try{
   $p->beginTransaction();$p->exec("SET LOCAL statement_timeout='30s'; SET LOCAL lock_timeout='3s'; SET LOCAL search_path=pg_catalog");
   // Refuse to provision over a shared cluster, unrelated database or existing roles/schema.
   self::need((string)$p->query('SELECT current_database()')->fetchColumn()===$d['dbname']);
   self::need((int)$p->query("SELECT count(*) FROM pg_roles WHERE rolname=current_user AND rolsuper")->fetchColumn()===1);
   self::need((int)$p->query("SELECT count(*) FROM pg_database WHERE datname NOT IN(current_database(),'postgres','template0','template1')")->fetchColumn()===0);
   self::need((int)$p->query("SELECT count(*) FROM pg_roles WHERE rolname<>current_user AND left(rolname,3)<>'pg_'")->fetchColumn()===0);
   self::need((int)$p->query("SELECT count(*) FROM pg_namespace WHERE nspname NOT IN('pg_catalog','information_schema','public') AND left(nspname,3)<>'pg_'")->fetchColumn()===0);
   self::need((int)$p->query("SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public'")->fetchColumn()===0);
   self::need((int)$p->query("SELECT count(*) FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname='public'")->fetchColumn()===0);
   $password=bin2hex(random_bytes(32));
   $c=['mode'=>'private-stage-synthetic','origin'=>$d['origin'],'stage_gate_user'=>$d['stage_gate_user'],'dsn'=>$d['dsn'],'db_user'=>'events_runtime','db_password'=>$password,'key_version'=>'stage-1','ticket_key'=>base64_encode(random_bytes(32)),'dummy_hash'=>password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID),'session_dir'=>$d['private_dir'].'/sessions','media_dir'=>$d['private_dir'].'/media'];
   $p->exec("CREATE ROLE events_owner NOLOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS; SET LOCAL password_encryption='scram-sha-256'; CREATE ROLE events_runtime LOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD ".$p->quote($password).'; CREATE SCHEMA events_core AUTHORIZATION events_owner');
   $p->exec('REVOKE ALL ON SCHEMA public FROM PUBLIC; REVOKE CONNECT,TEMPORARY ON DATABASE '. $d['dbname'].' FROM PUBLIC; GRANT CONNECT ON DATABASE '.$d['dbname'].' TO events_runtime; SET LOCAL ROLE events_owner; SET LOCAL search_path=events_core,pg_catalog');
   foreach($files as $f)$p->exec((string)file_get_contents($f));
   // Only the six independently qualified, pinned private-stage modules.
   foreach(self::MODULES as $n=>$hash){$p->exec('SET LOCAL search_path=events_core,pg_catalog');$p->exec((string)file_get_contents(self::ROOT.'/candidate/'.$n));}
   $p->exec('SET LOCAL search_path=events_core,pg_catalog');
   $a=self::uuid();$r=self::uuid();$b=self::uuid();
   self::sql($p,"INSERT INTO organizations(id,name,timezone) VALUES('installation',?,'Asia/Tehran')",[$d['organization_name']]);
   self::sql($p,"INSERT INTO users VALUES(?,'installation',?,?,1,now())",[$a,$d['staff_user'],password_hash($d['staff_password'],PASSWORD_ARGON2ID)]);
   self::sql($p,"INSERT INTO roles VALUES(?,'stage-manager')",[$r]);
   foreach(self::PERMS as $perm)self::sql($p,'INSERT INTO role_permissions VALUES(?,?)',[$r,$perm]);
   self::sql($p,'INSERT INTO user_roles VALUES(?,?)',[$a,$r]);
   self::sql($p,"INSERT INTO brand_profiles(id,org_id,revision,display_name,product_name,profile_json,created_at) VALUES(?,'installation',1,?,'SOKNA EVENTS','{}',now())",[$b,$d['organization_name']]);
   self::sql($p,"UPDATE organizations SET active_brand_profile_id=? WHERE id='installation'",[$b]);
   // Exclusive creation. The private config is never printed. Remove only our new file on rollback.
   $out=fopen($file,'x');self::need(is_resource($out));$created=true;self::need(chmod($file,0600));$bytes=json_encode($c,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);self::need(fwrite($out,$bytes)===strlen($bytes)&&fflush($out));fclose($out);$out=null;
   PrivateStage::config($file,realpath(self::ROOT.'/public'));
   $commitAttempted=true;$p->commit();
   // After commit, verify the existing authoritative runtime grants with the generated account.
   $runtime=Bootstrap::connect($c);$gateway=new \SoknaEvents\PgGateway($runtime);$row=$gateway->loginLookup($d['staff_user']);self::need(is_array($row)&&$row['actor']===$a&&password_verify($d['staff_password'],$row['hash']));
   require_once self::ROOT.'/src/BrandAppearance.php';$appearance=(new \SoknaEvents\PgBrandAppearanceGateway($runtime))->read($a);self::need($appearance['revision']===1&&$appearance['display_name']===$d['organization_name']&&$appearance['logo_id']===null);
  }catch(Throwable $e){if(is_resource($out))fclose($out);if($p->inTransaction())$p->rollBack();if($created&&!$commitAttempted)unlink($file);throw $e;}
 }
}
ini_set('display_errors','0');umask(0077);
try{
 if($argc!==3||!in_array($argv[1],['--check-input','--provision-isolated-visual-stage'],true))throw new RuntimeException('usage');
 $d=VisualStageProvision::input($argv[2]);
 if($argv[1]==='--check-input'){echo "INPUT_VALID_ONLY_NO_DATABASE_ACCESSED\n";exit(0);}
 VisualStageProvision::provision($d);echo "PRIVATE_VISUAL_SYNTHETIC_DATABASE_PREPARED_ONLY_NOT_DEPLOYED\n";exit(0);
}catch(Throwable){fwrite(STDERR,"STAGE_PROVISION_REFUSED_OR_INCOMPLETE: no automatic retry or cleanup of committed data; inspect privately.\n");exit(1);}
