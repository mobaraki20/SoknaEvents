<?php
declare(strict_types=1);
namespace SoknaEvents;
use RuntimeException;
require_once __DIR__.'/../../src/Bootstrap.php';
/** Candidate for a new, independently protected synthetic staging virtual host.
 * Does not replace the lab entrypoint. No public checkout, audience, provider or installation routes.
 */
final class PrivateStage {
 private const ASSETS=['events.html'=>'text/html','registration.html'=>'text/html','staff.html'=>'text/html','reports.html'=>'text/html','events-public.html'=>'text/html','tokens.css'=>'text/css','components.css'=>'text/css','staff.css'=>'text/css','events.css'=>'text/css','registration.css'=>'text/css','reports.css'=>'text/css','events.js'=>'application/javascript','registration.js'=>'application/javascript','staff.js'=>'application/javascript','reports.js'=>'application/javascript','events-public.js'=>'application/javascript','camera.js'=>'application/javascript','qr-code.js'=>'application/javascript','ticket-delivery.js'=>'application/javascript','sms-report.js'=>'application/javascript','brand-icon.png'=>'image/png'];
 private const GET_API=['/api/session','/api/public/events','/api/public/media','/api/media/image'];
 private const POST_API=['/api/login','/api/logout','/api/manage/list','/api/manage/save','/api/manage/action','/api/media/list','/api/media/upload','/api/media/remove','/api/report/events','/api/report/summary','/api/adjustment/detail','/api/adjustment/change','/api/sms/report','/api/ticket/retrieve','/api/registration/events','/api/registration/catalog','/api/registration/page','/api/staff/events','/api/qr/outcome','/api/qr/preview','/api/qr/admit','/api/code-hold','/api/hold','/api/guest-hold','/api/discount-hold','/api/confirm','/api/expire'];
 private static function overlaps(string $a,string $b):bool {return $a===$b||str_starts_with($a,$b.'/')||str_starts_with($b,$a.'/');}
 private static function privateDir(string $p,string $root,string $config):string {
  $r=realpath($p);if($r===false||$r!==$p||$r==='/'||is_link($p)||!is_dir($r)||!is_writable($r)||(fileperms($r)&0777)!==0700||self::overlaps($r,$root)||str_starts_with($config,$r.'/'))throw new RuntimeException('private storage required');return $r;
 }
 public static function config(string $path,string $public):array {
  $r=realpath($path);$root=realpath($public);
  if($r===false||$root===false||$r!==$path||is_link($path)||!is_file($r)||self::overlaps($r,$root)||(fileperms($r)&0777)!==0600||filesize($r)>8192)throw new RuntimeException('private stage config unavailable');
  $c=json_decode((string)file_get_contents($r),true,16,JSON_THROW_ON_ERROR);
  $keys=['mode','origin','stage_gate_user','dsn','db_user','db_password','key_version','dummy_hash','session_dir'];
  if(!is_array($c)||array_key_exists('ticket_key',$c)===array_key_exists('ticket_keyring',$c))throw new RuntimeException('invalid stage config');
  $keys[]=array_key_exists('ticket_key',$c)?'ticket_key':'ticket_keyring';if(array_key_exists('media_dir',$c))$keys[]='media_dir';
  if(array_diff($keys,array_keys($c))||array_diff(array_keys($c),$keys))throw new RuntimeException('invalid stage fields');
  foreach($c as $name=>$v)if($name!=='ticket_keyring'&&(!is_string($v)||$v===''||str_contains($v,"\0")))throw new RuntimeException('invalid stage value');
  // Dedicated hostname at the web root; never run inside the Cafe origin or path.
  if($c['mode']!=='private-stage-synthetic'||!preg_match('~^https://[a-z0-9](?:[a-z0-9-]{0,40})-(?:test|stage)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$~D',$c['origin'])||strlen($c['origin'])>253)throw new RuntimeException('dedicated HTTPS staging origin required');
  if(!preg_match('/^[A-Za-z0-9._-]{1,64}$/D',$c['stage_gate_user'])||$c['db_user']!=='events_runtime'||!preg_match('/^pgsql:host=127\.0\.0\.1;port=([1-9][0-9]{0,4});dbname=sokna_events_stage_[a-z0-9_]{1,32}$/D',$c['dsn'],$m)||(int)$m[1]>65535)throw new RuntimeException('dedicated stage database required');
  Bootstrap::keyring($c);if(password_get_info($c['dummy_hash'])['algoName']!=='argon2id')throw new RuntimeException('invalid dummy hash');
  $c['session_dir']=self::privateDir($c['session_dir'],$root,$r);
  if(isset($c['media_dir'])){$c['media_dir']=self::privateDir($c['media_dir'],$root,$r);if(self::overlaps($c['media_dir'],$c['session_dir']))throw new RuntimeException('separate media required');}
  return $c;
 }
 /** Pure boundary predicate: forwarded headers and request-supplied identity are deliberately ignored. */
 public static function boundary(array $c,array $server,string $sapi,string $enabled,string $public):bool {
  $root=realpath($public);
  return $enabled==='SYNTHETIC_ONLY'&&in_array($sapi,['fpm-fcgi','apache2handler'],true)&&$root!==false&&($server['DOCUMENT_ROOT']??null)===$root&&in_array($server['HTTPS']??null,['on','1'],true)&&(string)($server['SERVER_PORT']??'')==='443'&&($server['HTTP_HOST']??null)===substr($c['origin'],8)&&($server['AUTH_TYPE']??null)==='Basic'&&($server['REMOTE_USER']??null)===$c['stage_gate_user'];
 }
 public static function route(string $raw,string $method,bool $iam=false,bool $brand=false,bool $visual=false,bool $lifecycle=false):?array {
  if($lifecycle&&$iam&&in_array($method,['GET','HEAD'],true)&&in_array($raw,['/users.html','/users.js'],true))return ['lifecycle_asset',substr($raw,1),$raw==='/users.html'?'text/html':'application/javascript'];
  if($lifecycle&&$iam&&$method==='POST'&&in_array($raw,['/api/iam/lifecycle/list','/api/iam/lifecycle/password','/api/iam/lifecycle/role','/api/iam/lifecycle/reenable'],true))return ['api'];
  if($visual&&$brand&&in_array($method,['GET','HEAD'],true)&&in_array($raw,['/reports.html','/reports.css','/reports.js','/ticket-delivery.js','/visual-snapshot.js'],true))return ['visual_asset',substr($raw,1),match($raw){'/reports.html'=>'text/html','/reports.css'=>'text/css',default=>'application/javascript'}];
  if($brand&&in_array($method,['GET','HEAD'],true)&&in_array($raw,['/brand.html','/brand.js','/brand-display.js'],true))return ['brand_asset',substr($raw,1),$raw==='/brand.html'?'text/html':'application/javascript'];
  if($brand&&$method==='GET'&&($raw==='/api/public/brand'||preg_match('~^/api/brand/logo\?id=[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$~D',$raw)))return ['api'];
  if($brand&&$method==='POST'&&in_array($raw,['/api/brand/read','/api/brand/save'],true))return ['api'];
  if($iam&&in_array($method,['GET','HEAD'],true)&&in_array($raw,['/users.html','/users.js'],true))return ['iam_asset',substr($raw,1),$raw==='/users.html'?'text/html':'application/javascript'];
  if($iam&&$method==='POST'&&in_array($raw,['/api/iam/list','/api/iam/create','/api/iam/disable'],true))return ['api'];
  if($raw==='/'&&in_array($method,['GET','HEAD'],true))$raw='/events.html';
  if(in_array($method,['GET','HEAD'],true)&&isset(self::ASSETS[substr($raw,1)])&&str_starts_with($raw,'/'))return ['asset',substr($raw,1),self::ASSETS[substr($raw,1)]];
  if($method==='GET'&&(in_array($raw,self::GET_API,true)||preg_match('~^/api/media/image\?id=[a-f0-9-]{36}$~D',$raw)))return ['api'];
  if($method==='POST'&&in_array($raw,self::POST_API,true))return ['api'];
  return null;
 }
 public static function run(string $path,string $public):never {
  $c=self::config($path,$public);
  if(!self::boundary($c,$_SERVER,PHP_SAPI,(string)getenv('SOKNA_PRIVATE_STAGING'),$public))throw new RuntimeException('private stage unavailable');
  // Verify immutable source and public directories using the effective web service identity.
  if(is_writable($public)||is_writable(__DIR__.'/../../src')||is_writable(__DIR__))throw new RuntimeException('writable release');
  $iam=(string)getenv('SOKNA_STAGE_STAFF_ADMIN')==='SYNTHETIC_IAM_ONLY';
  $iamRoot=__DIR__.'/../../candidate/staff-admin/public';
  if($iam&&(!is_dir($iamRoot)||is_writable($iamRoot)||is_link($iamRoot)))throw new RuntimeException('IAM candidate unavailable');
  $brand=(string)getenv('SOKNA_STAGE_BRAND')==='SYNTHETIC_BRAND_ONLY';
  $brandRoot=__DIR__.'/../../candidate/brand/public';
  if($brand&&(!isset($c['media_dir'])||!is_dir($brandRoot)||is_writable($brandRoot)||is_link($brandRoot)))throw new RuntimeException('brand candidate unavailable');
  $visual=(string)getenv('SOKNA_STAGE_VISUAL')==='SYNTHETIC_VISUAL_ONLY';
  $visualRoot=__DIR__.'/../../candidate/visual-snapshots/public';
  if($visual&&(!$brand||!isset($c['media_dir'])||!is_dir($visualRoot)||is_writable($visualRoot)||is_link($visualRoot)))throw new RuntimeException('visual candidate unavailable');
  $lifecycle=(string)getenv('SOKNA_STAGE_LIFECYCLE')==='SYNTHETIC_LIFECYCLE_ONLY';
  $lifecycleRoot=__DIR__.'/../../candidate/staff-lifecycle/public';
  if($lifecycle&&(!$iam||!is_dir($lifecycleRoot)||is_writable($lifecycleRoot)||is_link($lifecycleRoot)))throw new RuntimeException('lifecycle candidate unavailable');
  $route=self::route($_SERVER['REQUEST_URI']??'',$_SERVER['REQUEST_METHOD']??'',$iam,$brand,$visual,$lifecycle);
  if($route===null){http_response_code(404);exit;}
  if(in_array($route[0],['asset','iam_asset','brand_asset','visual_asset','lifecycle_asset'],true)){
   $root=realpath($route[0]==='lifecycle_asset'?$lifecycleRoot:($route[0]==='visual_asset'?$visualRoot:($route[0]==='brand_asset'?$brandRoot:($route[0]==='iam_asset'?$iamRoot:$public))));if($root===false)throw new RuntimeException('asset root unavailable');$file=$root.'/'.$route[1];if(is_link($file)||realpath($file)!==$file||!is_file($file)||is_writable($file))throw new RuntimeException('asset unavailable');
   // Only the opt-in stage adds the shared brand renderer to existing immutable HTML shells.
   $body=null;
   if($brand&&$route[2]==='text/html'){
    $body=file_get_contents($file);if($body===false||substr_count($body,'</head>')!==1)throw new RuntimeException('invalid shell');
    $body=str_replace('</head>','<script defer src="/brand-display.js"></script></head>',$body);
   }
   if($visual&&$route[1]==='registration.html'){
    $body??=file_get_contents($file);$anchor='<script defer src="ticket-delivery.js"></script>';
    if(!is_string($body)||substr_count($body,$anchor)!==1)throw new RuntimeException('invalid visual shell');
    $body=str_replace($anchor,'<script defer src="visual-snapshot.js"></script>'.$anchor,$body);
   }
   header('Content-Type: '.$route[2].($route[2]==='image/png'?'':'; charset=utf-8'));header('Content-Length: '.($body===null?filesize($file):strlen($body)));
   if($_SERVER['REQUEST_METHOD']==='GET'){if($body===null)readfile($file);else echo $body;}exit;
  }
  $pdo=Bootstrap::connect($c,$lifecycle);$db=new PgGateway($pdo);$ring=Bootstrap::keyring($c);
  $runtime=new Runtime($db,$ring->activeCrypto(),$c['dummy_hash']);$staffAdmin=null;$tariffs=null;
  if((string)getenv('SOKNA_STAGE_TARIFFS')==='SYNTHETIC_TARIFFS_ONLY'){require_once __DIR__.'/../../src/TariffManagement.php';$tariffs=new PgTariffGateway($pdo);}
  if($iam){require_once __DIR__.'/../../src/StaffAdminHttp.php';$staffAdmin=new StaffAdminHttp(new StaffAdmin(new PgStaffAdminGateway($pdo),$runtime),new PgStaffAdminReauthSlots($pdo));}
  $lifecycleService=null;if($lifecycle){require_once __DIR__.'/../../src/StaffLifecycle.php';$lifecycleService=new StaffLifecycle(new PgStaffLifecycleGateway($pdo),new PgStaffAdminReauthSlots($pdo),$c['dummy_hash']);}
  $appearance=null;if($brand){require_once __DIR__.'/../../src/BrandAppearance.php';$appearance=new BrandAppearance(new PgBrandAppearanceGateway($pdo),$c['media_dir']);}
  $delivery=new TicketDelivery(new PgTicketMaterialGateway($pdo),$ring);$report=new EventReport(new PgEventReportGateway($pdo));
  if($visual){require_once __DIR__.'/../../src/VisualSnapshots.php';$snapshot=new VisualSnapshot($c['media_dir']);$delivery=new VisualTicketDelivery(new PgVisualTicketGateway($pdo),$ring,$snapshot);$report=new EventReport(new PgVisualReportGateway($pdo,$snapshot));}
  (new Web($runtime,$db,new PgQrGateway($pdo),$c['origin'],$c['session_dir'],false,new PgRegistrationReadGateway($pdo),$delivery,new EventManagement(new PgEventManagementGateway($pdo),$tariffs),isset($c['media_dir'])?new EventMedia($pdo,$c['media_dir']):null,$report,new ReservationAdjustment(new PgReservationAdjustmentGateway($pdo)),new SmsReport(new PgSmsReportGateway($pdo)),null,$staffAdmin,$appearance,$lifecycleService))->serve();
 }
}
