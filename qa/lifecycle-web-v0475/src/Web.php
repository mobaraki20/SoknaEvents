<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO; use RuntimeException; use Throwable;
interface QrGateway { public function preview(string $actor,string $event,string $hash):array; public function admit(string $actor,string $event,string $hash,int $qty,string $key):array; }
interface StaffReadGateway { public function events(string $actor):array; public function outcome(string $actor,string $event,string $key):array; }
final class PgQrGateway implements QrGateway,StaffReadGateway {
 public function __construct(private PDO $pdo) {$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES,false);}
 private function call(string $sql,array $args):array {$s=$this->pdo->prepare($sql);$s->execute($args);return json_decode((string)$s->fetchColumn(),true,512,JSON_THROW_ON_ERROR);}
 public function events(string $actor):array {return $this->call('SELECT events_core.runtime_staff_events(?)',[$actor]);}
 public function outcome(string $actor,string $event,string $key):array {return $this->call('SELECT events_core.runtime_admission_outcome(?,?,?)',[$actor,$event,$key]);}
 public function preview(string $actor,string $event,string $hash):array {return $this->call('SELECT events_core.runtime_qr_preview(?,?,?)',[$actor,$event,$hash]);}
 public function admit(string $actor,string $event,string $hash,int $qty,string $key):array {return $this->call('SELECT events_core.runtime_qr_admit(?,?,?,?,?)',[$actor,$event,$hash,$qty,$key]);}
}
final class Web {
 // Dedicated session directory outside web root, trusted HTTPS termination, origin fixed by deployment.
 public function __construct(private Runtime $runtime,private Gateway $db,private QrGateway $qr,private string $origin,private string $sessionDir,private bool $testLoopback=false,private ?RegistrationReadGateway $registration=null,private TicketDelivery|VisualTicketDelivery|null $delivery=null,private ?EventManagement $management=null,private ?EventMedia $media=null,private ?EventReport $report=null,private ?ReservationAdjustment $adjustment=null,private ?SmsReport $smsReport=null,private ?\SoknaEvents\CatalogLab\CatalogReader $catalog=null,private ?StaffAdminHttp $staffAdmin=null,private ?BrandAppearance $brandAppearance=null,private ?StaffLifecycle $staffLifecycle=null) {
  if(!preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]+)?$~D',$origin)&&!($testLoopback&&preg_match('~^http://127\.0\.0\.1:[0-9]+$~D',$origin)))throw new RuntimeException('invalid origin');
  if(!is_dir($sessionDir)||!is_writable($sessionDir))throw new RuntimeException('session storage unavailable');
 }
 private function respond(int $code,array $data):never {http_response_code($code);header('Content-Type: application/json; charset=utf-8');echo json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);session_write_close();exit;}
 private function fields(array $b,array $keys):bool {return !array_diff(array_keys($b),$keys)&&!array_diff($keys,array_keys($b));}
 private function fresh():void {if(!session_regenerate_id(true))throw new RuntimeException('rotation failed');$_SESSION=['csrf'=>bin2hex(random_bytes(32))];}
 // Candidate: read-only catalog route; no staff session or mutation, disabled until explicitly wired.
 private function catalogRoute():never {
  $raw=$_SERVER['REQUEST_URI']??'';
  $host=parse_url($this->origin,PHP_URL_HOST);$port=parse_url($this->origin,PHP_URL_PORT);
  if(($_SERVER['HTTP_HOST']??'')!==$host.($port!==null?':'.$port:''))$this->respond(404,['error'=>'unavailable']);
  if(!preg_match('~^/api/public/catalog/([a-z0-9][a-z0-9-]{0,79})$~D',$raw,$match))$this->respond(404,['error'=>'unavailable']);
  if(($_SERVER['REQUEST_METHOD']??'')!=='GET'){header('Allow: GET');$this->respond(405,['error'=>'method_not_allowed']);}
  if(($_SERVER['CONTENT_LENGTH']??'0')!=='0'||isset($_SERVER['HTTP_TRANSFER_ENCODING']))$this->respond(400,['error'=>'invalid']);
  if(!$this->catalog)$this->respond(503,['error'=>'unavailable']);
  try {
   $detail=$this->catalog->detail($match[1]);
   if($detail===null)$this->respond(404,['error'=>'unavailable']);
   $fields=['id','slug','title','venue','starts_at','ends_at','summary','group_min','group_percent','gift_paid','gift_free','registration_state','types'];
   if(!$this->fields($detail,$fields)||$detail['slug']!==$match[1]||!is_array($detail['types'])||!array_is_list($detail['types'])||count($detail['types'])>100)throw new RuntimeException('invalid catalog');
   foreach($detail['types'] as $type)if(!is_array($type)||!$this->fields($type,['id','name','price_irr'])||!is_string($type['price_irr'])||!preg_match('/^(0|[1-9][0-9]{0,17})$/D',$type['price_irr']))throw new RuntimeException('invalid tariff');
   // All response fields must be scalar/null except the explicitly bounded types list.
   foreach($fields as $field)if($field!=='types'&&!is_scalar($detail[$field])&&$detail[$field]!==null)throw new RuntimeException('invalid catalog');
   foreach($detail['types'] as $type)if(!is_string($type['id'])||!is_string($type['name']))throw new RuntimeException('invalid tariff');
   $this->respond(200,$detail);
  }catch(Throwable){$this->respond(503,['error'=>'unavailable']);}
 }
 public function serve():never {
  header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
  $raw=$_SERVER['REQUEST_URI']??'';
  if($raw==='/api/public/catalog'||str_starts_with($raw,'/api/public/catalog/')||str_starts_with($raw,'/api/public/catalog?'))$this->catalogRoute();
  // Read-only public appearance does not create or rotate a staff session.
  // In the private stage, the outer HTTPS/basic-auth boundary and exact URI allowlist still apply.
  if(($_SERVER['REQUEST_METHOD']??'')==='GET'&&($raw==='/api/public/brand'||preg_match('~^/api/brand/logo\?id=([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})$~D',$raw,$logoMatch))){
   try{
    if(!$this->brandAppearance)$this->respond(404,['error'=>'not_found']);
    if($raw==='/api/public/brand')$this->respond(200,$this->brandAppearance->published());
    $bytes=$this->brandAppearance->image($logoMatch[1]);if($bytes===null)$this->respond(404,['error'=>'not_found']);
    header('Content-Type: image/jpeg');header('Content-Length: '.strlen($bytes));echo $bytes;exit;
   }catch(Throwable){$this->respond(503,['error'=>'unavailable']);}
  }
  ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.use_trans_sid','0');session_save_path($this->sessionDir);session_name($this->testLoopback?'events_qa':'__Host-events');session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>!$this->testLoopback,'httponly'=>true,'samesite'=>'Strict']);
  if(!session_start())throw new RuntimeException('session unavailable');
  try {
   $now=time();$method=$_SERVER['REQUEST_METHOD']??'';$path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
   if(!isset($_SESSION['csrf']))$_SESSION=['csrf'=>bin2hex(random_bytes(32))];
   $auth=$this->staffLifecycle?$this->staffLifecycle->valid($_SESSION,$now):(isset($_SESSION['actor'])&&is_int($_SESSION['expires']??null)&&$_SESSION['expires']>$now&&$this->db->enabled($_SESSION['actor']));
   $stale=isset($_SESSION['actor'])&&!$auth;
   if($stale)$this->fresh();
   if($method==='GET'&&$path==='/api/public/media')$this->respond(200,$this->media?$this->media->published():['images'=>[]]);
   if($method==='GET'&&$path==='/api/media/image'){
    $bytes=$this->media?->image($auth?$_SESSION['actor']:null,$_GET['id']??null);
    if($bytes===null)$this->respond(404,['error'=>'not_found']);
    header('Content-Type: image/jpeg');header('Content-Length: '.strlen($bytes));session_write_close();echo $bytes;exit;
   }
   if($method==='GET'&&$path==='/api/public/events'){if(!$this->management)$this->respond(503,['error'=>'unavailable']);$this->respond(200,$this->management->published());}
   if($method==='GET'&&$path==='/api/session'){
    $result=['authenticated'=>$auth,'csrf'=>$_SESSION['csrf']];
    if($this->staffAdmin)$result['staff_admin']=$auth&&$this->staffAdmin->available($_SESSION['actor'],$now);
    if($this->staffLifecycle)$result['staff_lifecycle']=$result['staff_admin']??false;
    if($this->brandAppearance)$result['brand_settings']=$auth&&$this->brandAppearance->available($_SESSION['actor']);
    $this->respond(200,$result);
   }
   if($method!=='POST')$this->respond(405,['error'=>'method']);
   if(($_SERVER['HTTP_ORIGIN']??'')!==$this->origin)$this->respond(403,['error'=>'origin']);
   // An expired/disabled session was already rotated. Do not treat its old token
   // as an ordinary CSRF failure, and never execute its requested operation.
   if($stale)$this->respond(401,['error'=>'unauthorized']);
   if(!hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN']??''))$this->respond(403,['error'=>'csrf']);
   if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')$this->respond(415,['error'=>'content_type']);
   $upload=$path==='/api/media/upload';
   if($upload&&!$auth)$this->respond(401,['error'=>'unauthorized']);
   if($upload&&!$this->media)$this->respond(503,['error'=>'unavailable']);
   $brandSave=$path==='/api/brand/save';
   if($brandSave&&!$auth)$this->respond(401,['error'=>'unauthorized']);
   if($brandSave&&!$this->brandAppearance)$this->respond(404,['error'=>'not_found']);
   $limit=$upload?EventMedia::MAX_JSON:($brandSave?BrandAppearance::MAX_JSON:16384);
   $raw=file_get_contents('php://input',false,null,0,$limit+1);if($raw===false||strlen($raw)>$limit)$this->respond(413,['error'=>'body_size']);
   try {$b=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(Throwable){$this->respond(400,['error'=>'json']);}
   if(!is_array($b)||array_is_list($b)&&$b!==[])$this->respond(400,['error'=>'fields']);
   if($path==='/api/login'){
    if($auth)$this->respond(409,['error'=>'already_authenticated']);
    if(!$this->fields($b,['username','password'])||!is_string($b['username'])||!is_string($b['password']))$this->respond(400,['error'=>'fields']);
    // Per-session brake only; deployment MUST add shared per-account/IP throttle before enabling production.
    if(($_SESSION['attempts']??0)>=5&&($_SESSION['attempt_until']??0)>$now)$this->respond(429,['error'=>'rate_limit']);
    if(($_SESSION['attempt_until']??0)<=$now){$_SESSION['attempts']=0;$_SESSION['attempt_until']=$now+300;}
    try{$s=($this->staffLifecycle??$this->runtime)->login($b['username'],$b['password'],$now);}catch(RuntimeException){$_SESSION['attempts']++;$this->respond(401,['error'=>'credentials']);}
    $this->fresh();$_SESSION=$s;$this->respond(200,['authenticated'=>true,'csrf'=>$s['csrf']]);
   }
   if(!$auth)$this->respond(401,['error'=>'unauthorized']);
   if($path==='/api/logout'){if($b!==[])$this->respond(400,['error'=>'fields']);$this->fresh();$this->respond(200,['authenticated'=>false,'csrf'=>$_SESSION['csrf']]);}
   if(in_array($path,['/api/brand/read','/api/brand/save'],true)){
    if(!$this->brandAppearance)$this->respond(404,['error'=>'not_found']);
    $this->respond(200,$this->brandAppearance->request($_SESSION['actor'],substr($path,11),$b));
   }
   if(in_array($path,['/api/iam/lifecycle/list','/api/iam/lifecycle/password','/api/iam/lifecycle/role','/api/iam/lifecycle/reenable'],true)){
    if(!$this->staffLifecycle)$this->respond(404,['error'=>'not_found']);
    $this->respond(200,$this->staffLifecycle->request($_SESSION,substr($path,19),$b,$now));
   }
   if(in_array($path,['/api/iam/list','/api/iam/create','/api/iam/disable'],true)){
    if(!$this->staffAdmin)$this->respond(404,['error'=>'not_found']);
    $this->respond(200,$this->staffAdmin->request($_SESSION['actor'],substr($path,9),$b,$now));
   }
   if(in_array($path,['/api/manage/list','/api/manage/save','/api/manage/action'],true)){if(!$this->management)$this->respond(503,['error'=>'unavailable']);$this->respond(200,$this->management->request($_SESSION['actor'],substr($path,12),$b));}
   if(in_array($path,['/api/media/list','/api/media/upload','/api/media/remove'],true)){if(!$this->media)$this->respond(503,['error'=>'unavailable']);$this->respond(200,$this->media->request($_SESSION['actor'],substr($path,11),$b));}
   if(in_array($path,['/api/report/events','/api/report/summary'],true)){if(!$this->report)$this->respond(503,['error'=>'unavailable']);$this->respond(200,$this->report->request($_SESSION['actor'],substr($path,12),$b));}
   if(in_array($path,['/api/adjustment/detail','/api/adjustment/change'],true)){if(!$this->adjustment)$this->respond(503,['error'=>'unavailable']);$this->respond(200,$this->adjustment->request($_SESSION['actor'],substr($path,16),$b));}
   if($path==='/api/sms/report'){if(!$this->smsReport)$this->respond(503,['error'=>'unavailable']);$this->respond(200,$this->smsReport->request($_SESSION['actor'],$b));}
   if($path==='/api/ticket/retrieve'){if(!$this->delivery)$this->respond(503,['error'=>'unavailable']);$this->respond(200,$this->delivery->retrieve($_SESSION['actor'],$b));}
   if(in_array($path,['/api/registration/events','/api/registration/catalog','/api/registration/page'],true)){
    if(!$this->registration)$this->respond(503,['error'=>'unavailable']);
    $actor=$_SESSION['actor'];$uuid='/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D';
    if($path==='/api/registration/events'){if($b!==[])$this->respond(400,['error'=>'fields']);$v=$this->registration->registrationEvents($actor);if(count($v)>500)$this->respond(503,['error'=>'event_list_limit']);$this->respond(200,['events'=>$v]);}
    $page=$path==='/api/registration/page';
    if(!$this->fields($b,$page?['event','after','limit']:['event'])||!is_string($b['event'])||!preg_match($uuid,$b['event']))$this->respond(400,['error'=>'fields']);
    if(!$page){$v=$this->registration->catalog($actor,$b['event']);if(count($v)>500)$this->respond(503,['error'=>'catalog_limit']);$this->respond(200,['types'=>$v]);}
    if(($b['after']!==null&&(!is_string($b['after'])||!preg_match($uuid,$b['after'])))||!is_int($b['limit'])||$b['limit']<1||$b['limit']>50)$this->respond(400,['error'=>'fields']);
    $this->respond(200,$this->registration->page($actor,$b['event'],$b['after'],$b['limit']));
   }
   if($path==='/api/staff/events'){if($b!==[])$this->respond(400,['error'=>'fields']);if(!$this->qr instanceof StaffReadGateway)$this->respond(503,['error'=>'unavailable']);$events=$this->qr->events($_SESSION['actor']);if(count($events)>500)$this->respond(503,['error'=>'event_list_limit']);$this->respond(200,['events'=>$events]);}
   if($path==='/api/qr/outcome'){if(!$this->fields($b,['event','key'])||!is_string($b['event'])||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$b['event'])||!is_string($b['key'])||!preg_match('/^[0-9a-f]{32}$/D',$b['key']))$this->respond(400,['error'=>'fields']);if(!$this->qr instanceof StaffReadGateway)$this->respond(503,['error'=>'unavailable']);$this->respond(200,$this->qr->outcome($_SESSION['actor'],$b['event'],$b['key']));}
   if(in_array($path,['/api/qr/preview','/api/qr/admit'],true)){
    $admit=$path==='/api/qr/admit';$keys=$admit?['event','token','quantity','key']:['event','token'];
    if(!$this->fields($b,$keys)||!is_string($b['event'])||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$b['event'])||!is_string($b['token'])||!preg_match('/^[a-f0-9]{64}$/D',$b['token']))$this->respond(400,['error'=>'fields']);
    $hash=hash('sha256',$b['token']);$actor=$_SESSION['actor'];
    if(!$admit)$this->respond(200,$this->qr->preview($actor,$b['event'],$hash));
    if(!is_int($b['quantity'])||$b['quantity']<1||$b['quantity']>100000||!is_string($b['key'])||!preg_match('/^[A-Za-z0-9._:-]{1,128}$/D',$b['key']))$this->respond(400,['error'=>'fields']);
    $this->respond(200,$this->qr->admit($actor,$b['event'],$hash,$b['quantity'],$b['key']));
   }
   $commands=['/api/code-hold'=>'code_hold','/api/hold'=>'hold','/api/guest-hold'=>'guest_hold','/api/discount-hold'=>'discount_hold','/api/confirm'=>'confirm','/api/expire'=>'expire'];
   if(isset($commands[$path]))$this->respond(200,$this->runtime->mutate($_SESSION,$_SERVER['HTTP_X_CSRF_TOKEN'],$commands[$path],$b,$now));
   $this->respond(404,['error'=>'not_found']);
  }catch(StaffAdminRateLimited){header('Retry-After: 300');$this->respond(429,['error'=>'rate_limit']);}
   catch(BrandAppearanceConflict){$this->respond(409,['error'=>'operation_rejected']);}
   catch(StaffAdminReauthDenied){$this->respond(403,['error'=>'operation_rejected']);}
   catch(\PDOException $e){$state=(string)$e->getCode();$this->respond(match($state){'42501'=>403,'22023'=>400,'23514','P0002','23505','40001'=>409,default=>503},['error'=>'operation_rejected']);}
   catch(RuntimeException){$this->respond(400,['error'=>'operation_rejected']);}catch(Throwable){$this->respond(503,['error'=>'unavailable']);}
 }
}
