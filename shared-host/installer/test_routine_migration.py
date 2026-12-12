"""EUX08: real routine additive migration on the existing disposable installer fixture.
Uses the existing signer, actual DB fingerprint and actual HTTP/Chromium, no owner material.
"""
import base64,hashlib,json,os,re,shutil,struct,subprocess,tempfile,urllib.parse,uuid,zlib
from pathlib import Path
from datetime import datetime,timedelta
from zoneinfo import ZoneInfo

def media_fixture_png():
    def chunk(tag,body):
        return struct.pack('>I',len(body))+tag+body+struct.pack('>I',zlib.crc32(tag+body)&0xffffffff)
    w,h=96,144
    pixels=b''.join(b'\x00'+bytes(v for x in range(w) for v in (30+x,70+y,150)) for y in range(h))
    return b'\x89PNG\r\n\x1a\n'+chunk(b'IHDR',struct.pack('>IIBBBBB',w,h,8,2,0,0,0))+chunk(b'IDAT',zlib.compress(pixels))+chunk(b'IEND',b'')

def exercise_media_zip(package,inventory,targets,request,fields,tablecount,root,check,port,sql,crm_upgrade=None):
    """Use the exact new-profile signed standalone ZIP, not the migration scratch installation."""
    from test_standalone_v3 import exercise,restore_exercise
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    sha=lambda b:hashlib.sha256(b).hexdigest()
    inv=json.loads(Path(inventory).read_text());assert inv['schema_profile']=='allocation-media-v6' and inv['source_commit']==os.environ['GITHUB_SHA']
    assert sha(Path(package).read_bytes())==inv['package_sha256']
    source,dest,*additional=targets
    receipt=exercise(package,inventory,[source,*additional],request,fields,tablecount,root,check,port=port)
    def client(target):
        host,prefix,web,db,mode=target;cfg=fields(db)
        path=lambda op:prefix+'/api.php?route='+urllib.parse.quote(op,safe='')
        st,raw,h=request(host,path('session'));assert st==200;auth={'Cookie':h['Set-Cookie'].split(';')[0],'X-CSRF-Token':json.loads(raw)['csrf']}
        st,raw,h=request(host,path('login'),extra=auth,jsonbody={'username':cfg['admin_user'],'password':cfg['admin_password']});assert st==200 and json.loads(raw)['authenticated']
        auth={'Cookie':h.get('Set-Cookie',auth['Cookie']).split(';')[0],'X-CSRF-Token':json.loads(raw)['csrf']}
        def api(op,body=None):
            st,raw,_=request(host,path(op),extra=auth,jsonbody=body);assert st==200,(op,st,raw[:200]);return json.loads(raw)
        return cfg,api,auth,path
    cfg,api,auth,path=client(source);host=source[0]
    schema=(root(source[2])/'core/schema.sql').read_bytes()
    assert sha(schema)==inv['schema_sha256']
    event=str(uuid.uuid4());start=datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=2)
    api('manage/save',{'id':event,'version':0,'title':'نصب تازه رسانه','venue':'نمونه','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':5,'slug':'media-clean-zip','summary':'داده مصنوعی','price_irr':'650000'})
    for v,act in enumerate(('schedule','open','publish'),1):api('manage/action',{'id':event,'version':v,'action':act})
    initial=api('media/list',{'event':event});assert initial['details_editable'] is True and not initial['images']
    api('media/upload',{'event':event,'version':initial['version'],'role':'cover','image':base64.b64encode(media_fixture_png()).decode()})
    current=api('media/list',{'event':event});mid=current['images'][0]['id'];details={'alt':'پوستر نصب تازه','caption':'شرح آزمایشی','fit':'cover','x':25,'y':75}
    payload={'event':event,'version':current['version'],'asset':mid,'details':details,'receipt_key':uuid.uuid4().hex}
    marker={'key':payload['receipt_key'],'scope':'manage-media','id':event,'version':payload['version'],'digest':sha(('/api/media/details\n'+json.dumps(payload)).encode())}
    assert api('manage/begin',marker)['pending']==marker
    result=api('media/details',payload);assert result['id']==event and result['version']==current['version']+1
    api('manage/ack',marker);assert api('manage/pending',{})['pending'] is None
    typ=api('registration/catalog',{'event':event})['types'][0]['id'];res=api('hold',{'event':event,'type':typ,'first':'نمونه','last':'نصب تازه','phone':None,'source':'in_person','quantity':1,'key':uuid.uuid4().hex})['reservation_id'];api('confirm',{'event':event,'reservation':res,'amount_irr':'650000','method':'cash','reference':None,'key':uuid.uuid4().hex})
    def projection(target,api,auth,path):
        media=api('media/list',{'event':event});public=next(x for x in api('public/media')['images'] if x['id']==mid);assert media['details_editable'] is True and media['images'][0]['details']==details and public['details']==details
        st,raw,_=request(target[0],path('media/image')+'&id='+mid,extra=auth);assert st==200 and raw.startswith(bytes.fromhex('ffd8'))
        return {'media':media,'public':public,'image_sha256':sha(raw),'ticket':api('ticket/retrieve',{'event':event,'reservation':res}),'finance':api('report/summary',{'event':event})['finance']}
    before=projection(source,api,auth,path)
    # Durable template and manual attestation must survive real encrypted restore.
    body={'event':event,'reservation':res}
    share=api('ticket/link',body);assert share['template_editable'] is True and share['manual']==[] and share['proof']!=before['ticket']['token']
    template='پیام آزمایشی پایدار برای {{first_name}}\n{{event_title}}\n{{ticket_url}}'
    saved=api('ticket/template-save',{'revision':share['template_revision'],'template':template});assert saved['revision']==share['template_revision']+1 and saved['template']==template
    for invalid in ('{{unknown}} {{ticket_url}}','بدون لینک','{{ticket_url}} {{ticket_url}}'):
        st,_,_=request(host,path('ticket/template-save'),extra=auth,jsonbody={'revision':saved['revision'],'template':invalid});assert st==400
    st,_,_=request(host,path('ticket/template-save'),extra=auth,jsonbody={'revision':share['template_revision'],'template':template});assert st==409
    manual=body|{'ticket_id':share['ticket_id'],'channel':'whatsapp','confirmed':True}
    st,_,_=request(host,path('ticket/manual-record'),extra=auth,jsonbody=manual|{'confirmed':False});assert st==400
    assert api('ticket/link',body)['manual']==[]
    recorded=api('ticket/manual-record',manual);assert recorded['ticket_id']==share['ticket_id'] and len(recorded['manual'])==1 and recorded['manual'][0]['channel']=='whatsapp' and recorded['manual'][0]['status']=='reported_sent'
    assert api('ticket/manual-record',manual)==recorded
    saved_share=api('ticket/link',body);assert saved_share['template']==template and saved_share['template_revision']==saved['revision'] and saved_share['manual']==recorded['manual']
    assert api('public/brand').get('ticket_template') is None and 'template' not in api('public/brand')
    bp='Synthetic media ZIP restore 1405!'
    st,backup,h=request(host,path('maintenance/backup'),{'csrf':auth['X-CSRF-Token'],'username':cfg['admin_user'],'password':cfg['admin_password'],'backup_password':bp,'mode':'fresh'},extra={'Cookie':auth['Cookie']})
    assert st==200 and backup.startswith(b'SOKNA-SKB1\n') and sha(backup)==h['X-Backup-SHA256']
    assert restore_exercise(dest,request,fields,tablecount,root,check,backup,bp) is True
    _,ra,rt,rp=client(dest);after=projection(dest,ra,rt,rp)
    assert before==after and sha((root(dest[2])/'core/schema.sql').read_bytes())==inv['schema_sha256']
    restored_share=ra('ticket/link',body);assert restored_share==saved_share
    check('persistent private template and explicit manual attestation survive encrypted independent restore; stale template, invalid placeholders and duplicate receipt controlled',True)
    # Verify live public invalidation on a separate restored synthetic installation.
    dh=dest[0];cfg=fields(dest[3]);st,raw,h=request(dh,rp('session'));assert st==200 and json.loads(raw)['authenticated'] is False
    guest={'Cookie':h['Set-Cookie'].split(';')[0],'X-CSRF-Token':json.loads(raw)['csrf']}
    def linked(link,status):
        payload={k:link[k] for k in ('event','reservation','proof')}
        st,raw,h=request(dh,rp('public/ticket-link'),extra=guest,jsonbody=payload);assert st==status,(st,status,raw[:160])
        if status==200:assert 'no-store' in h['Cache-Control']
        return json.loads(raw)
    assert linked(restored_share,200)==before['ticket']
    mg=ra('ticket/manage',body);assert mg['can_reissue'] is True
    replacement=ra('ticket/reissue-authorized',body|{'ticket_version':mg['ticket_version'],'reason':'آزمون ابطال لینک','key':uuid.uuid4().hex,'username':cfg['admin_user'],'password':cfg['admin_password']})
    newer=ra('ticket/link',body);assert replacement['ticket_id']==newer['ticket_id'] and newer['ticket_id']!=restored_share['ticket_id'] and newer['proof']!=restored_share['proof'] and newer['manual']==[]
    assert linked(restored_share,404)=={'error':'not_found'}
    assert linked(newer,200)==ra('ticket/retrieve',body)
    st,_,_=request(dh,rp('ticket/manual-record'),extra=rt,jsonbody=manual);assert st==400
    # Second reservation tests cancel + refund and third tests complete admission.
    def sold():
        r=ra('hold',{'event':event,'type':typ,'first':'نمونه','last':'ابطال','phone':None,'source':'in_person','quantity':1,'key':uuid.uuid4().hex})['reservation_id']
        ra('confirm',{'event':event,'reservation':r,'amount_irr':'650000','method':'cash','reference':None,'key':uuid.uuid4().hex})
        return {'event':event,'reservation':r}
    cancelled=sold();cancelled_link=ra('ticket/link',cancelled);assert linked(cancelled_link,200)['reservation']==cancelled['reservation']
    info=ra('adjustment/detail',cancelled);assert info['can_cancel'] is True
    outcome=ra('adjustment/change',cancelled|{'version':info['version'],'operation':'cancel','reason':'آزمون لغو','key':uuid.uuid4().hex});assert outcome['status']=='cancelled'
    assert linked(cancelled_link,404)=={'error':'not_found'}
    info=ra('adjustment/detail',cancelled);assert info['can_refund'] is True
    refund=ra('adjustment/change',cancelled|{'version':info['version'],'operation':'refund','amount_irr':'650000','method':'cash','reason':'آزمون برگشت','key':uuid.uuid4().hex});assert refund['recorded_irr']=='650000'
    assert linked(cancelled_link,404)=={'error':'not_found'}
    admitted=sold();admitted_link=ra('ticket/link',admitted);admitted_material=ra('ticket/retrieve',admitted)
    # Only the disposable test clock is set via SQL; acceptance remains through real QR API.
    assert dest[3] in ('sz_media_zip_restore','sz_ls_media_restore') and re.fullmatch('[a-f0-9-]{36}',event)
    sql("UPDATE "+dest[3]+".events SET admission_from=UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE,admission_to=UTC_TIMESTAMP(6)+INTERVAL 10 MINUTE WHERE id='"+event+"'")
    assert ra('qr/preview',{'event':event,'token':admitted_material['token']})['status']=='valid'
    used=ra('qr/admit',{'event':event,'token':admitted_material['token'],'quantity':1,'key':uuid.uuid4().hex,'expected_admitted':0});assert used['remaining']==0
    assert linked(admitted_link,404)=={'error':'not_found'}
    # End boundary fixture on the same isolated event, after verifying the still-active replacement.
    assert linked(newer,200)['reservation']==res
    sql("UPDATE "+dest[3]+".events SET starts_at=UTC_TIMESTAMP(6)-INTERVAL 2 HOUR,ends_at=UTC_TIMESTAMP(6)-INTERVAL 1 HOUR,registration_from=NULL,registration_to=UTC_TIMESTAMP(6)-INTERVAL 2 HOUR,admission_from=UTC_TIMESTAMP(6)-INTERVAL 2 HOUR,admission_to=UTC_TIMESTAMP(6)-INTERVAL 1 HOUR WHERE id='"+event+"'")
    assert linked(newer,404)=={'error':'not_found'}
    # Registration closure stops new sales, not already issued tickets. Entire
    # event cancellation revokes them; use a separate event without admissions.
    e2=str(uuid.uuid4());start=datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=3)
    ra('manage/save',{'id':e2,'version':0,'title':'سیاست اعتبار بلیت','venue':'نمونه','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':3,'slug':'media-link-cancel','summary':'داده مصنوعی','price_irr':'650000'})
    for v,act in enumerate(('schedule','open','publish'),1):ra('manage/action',{'id':e2,'version':v,'action':act})
    t2=ra('registration/catalog',{'event':e2})['types'][0]['id'];r2=ra('hold',{'event':e2,'type':t2,'first':'نمونه','last':'لغو رویداد','phone':None,'source':'in_person','quantity':1,'key':uuid.uuid4().hex})['reservation_id'];b2={'event':e2,'reservation':r2}
    ra('confirm',b2|{'amount_irr':'650000','method':'cash','reference':None,'key':uuid.uuid4().hex})
    l2=ra('ticket/link',b2);m2=ra('ticket/retrieve',b2);f2=ra('report/summary',{'event':e2})['finance']
    version=next(x['version'] for x in ra('manage/list',{})['events'] if x['id']==e2)
    closed=ra('manage/action',{'id':e2,'version':version,'action':'close'})
    assert linked(l2,200)==m2 and ra('ticket/link',b2)['proof']==l2['proof']
    st,_,_=request(dh,rp('hold'),extra=rt,jsonbody={'event':e2,'type':t2,'first':'نمونه','last':'فروش بسته','phone':None,'source':'in_person','quantity':1,'key':uuid.uuid4().hex});assert st in (400,409)
    cancelled_event=ra('manage/action',{'id':e2,'version':closed['version'],'action':'cancel','reason':'آزمون لغو کل رویداد','key':uuid.uuid4().hex})
    assert cancelled_event['status']=='cancelled' and cancelled_event['revoked_tickets']==1
    assert linked(l2,404)=={'error':'not_found'}
    assert request(dh,rp('ticket/link'),extra=rt,jsonbody=b2)[0]==400
    assert ra('report/summary',{'event':e2})['finance']['receipts_irr']==f2['receipts_irr']
    check('ticket link survives registration closure and fails after actual whole event cancellation; no new sale or implicit refund',True)
    # 11 public link requests above; verify independent 30-per-window bound.
    attempts=11
    for _ in range(30-attempts):assert linked(newer,404)=={'error':'not_found'}
    assert linked(newer,429)=={'error':'rate_limit'}
    check('actual secure link invalidated by reissue, cancel/refund, complete admission and event end; rate limit enforced; old manual status not transferred',True)
    check('actual new-profile ZIP clean install and independent encrypted ZIP restore retain metadata, JPEG, ticket and finance',True)
    receipt.update({'schema_profile':inv['schema_profile'],'schema_sha256':inv['schema_sha256'],'restored':True,'backup_sha256':sha(backup),'image_sha256':before['image_sha256'],'metadata_preserved':True,'ticket_preserved':True,'finance_preserved':True,'template_and_manual_preserved':True,'link_lifecycle_and_rate_limit':True,'registration_close_event_cancel':True})
    if crm_upgrade is not None:
        receipt['crm_upgrade']=crm_upgrade(source,event,res,projection,client,saved_share,before)
    return receipt

def verify_media_install_restore(root,cfg,schema_hash,event,reservation,php,env,check):
    """Actual Installer and encrypted recovery core on separate empty CI databases.
    No release profile is qualified by this check alone; source schema is the verified signed slot.
    """
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    assert cfg['db_name']=='sz_v3_nested' and cfg['db_host']=='127.0.0.1' and cfg['db_user']=='sz_qa'
    with tempfile.TemporaryDirectory(prefix='eux-media-install-recovery-') as name:
        script=r'''declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES')throw new RuntimeException('CI only');
$d=json_decode(stream_get_contents(STDIN),true,16,JSON_THROW_ON_ERROR);
$root=$argv[1];$work=$argv[2];if(realpath($work)!==$work||!is_dir($work)||(fileperms($work)&0077)!==0)throw new RuntimeException('fixture workspace');
require $root.'/control/Slots.php';
$core=(new \SoknaEvents\Update\Slots($root))->activeCore();
require $core.'/TransactionCore.php';require $core.'/Installer.php';require $core.'/Maintenance.php';
use SoknaEvents\Install\Installer;use SoknaEvents\Recovery\Maintenance;use SoknaEvents\SharedHost\TransactionCore;use SoknaEvents\TicketKeyring;
function must($v,string $why):void{if(!$v)throw new RuntimeException($why);}
$cfg=(new Installer($root))->readPrivate('config.json');$schema=file_get_contents($core.'/schema.sql');
must($cfg['schema']===$d['schema']&&hash('sha256',$schema)===$d['schema'],'signed schema identity');
must($cfg['db']['db_name']==='sz_v3_nested'&&$cfg['db']['db_host']==='127.0.0.1'&&$cfg['db']['db_user']==='sz_qa','fixture database identity');
[$p,$payment,$allocated]=Installer::installedConnection($cfg,$core.'/schema.sql');
function target(string $work,string $name,string $token):string{$dir=$work.'/'.$name;must(mkdir($dir,0700),'target private');file_put_contents($dir.'/install-token.json',json_encode(['sha256'=>hash('sha256',$token)]));chmod($dir.'/install-token.json',0600);return $dir;}
function actor(PDO $p):array{$u=$p->query("SELECT u.id,u.auth_epoch FROM users u JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id WHERE r.name='installation-manager' AND u.enabled=1")->fetchAll(PDO::FETCH_ASSOC);must(count($u)===1,'manager identity');return [$u[0]['id'],(string)$u[0]['auth_epoch']];}
function projection(PDO $p,array $cfg,string $root,string $event,string $res,bool $payment,bool $allocated):array{
 [$a,$epoch]=actor($p);$c=new TransactionCore($p,$payment,$allocated);
 $media=$c->manageMedia($a,$epoch,$event);$public=$c->publishedMedia();$pixels=[];
 foreach($media['images'] as $m){$raw=$c->eventImage($a,$epoch,$m['id'],$root.'/media');must(is_string($raw),'image unavailable');$pixels[$m['id']]=hash('sha256',$raw);}
 $ticket=$c->retrieveTicket($a,$epoch,$event,$res,new TicketKeyring($cfg['keys'],'initial'),null,$root.'/media');
 $report=$c->eventReport($a,$epoch,$event,$root.'/media');
 return ['media'=>$media,'public'=>$public,'pixels'=>$pixels,'ticket'=>$ticket,'finance'=>$report['finance'],'confirmed'=>$report['confirmed_people']];
}
$source=projection($p,$cfg,$root,$d['event'],$d['reservation'],$payment,$allocated);
must(($source['media']['details_editable']??false)===true&&count($source['media']['images'])===2,'source details');
must($source['media']['images'][0]['details']===['alt'=>'پوستر فارسی آزمایشی','caption'=>'توضیح عمومی تصویر','fit'=>'cover','x'=>20,'y'=>80],'source exact metadata');
$token=bin2hex(random_bytes(32));$fresh=target($work,'fresh',$token);$b=$cfg['db'];$b['db_name']='sz_media_clean';$b+=['admin_user'=>'qa-media-manager','admin_password'=>'Disposable QA fresh media 1405!','brand'=>'آزمون رسانه'];
$i=new Installer($fresh);$install=$i->run($b,$token,'https://localhost:8443','/qa-media',$schema);
must($install['installed']===true&&$install['tables']===31,'fresh installer');
$f=$i->readPrivate('config.json');[$q,$qp,$qa]=Installer::installedConnection($f,$core.'/schema.sql');
must($f['schema']===$d['schema']&&$qp&&$qa,'fresh schema contract');
$columns=$q->query("SELECT COLUMN_NAME,IS_NULLABLE,CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='event_media' AND COLUMN_NAME IN('display_text','display_frame') ORDER BY COLUMN_NAME")->fetchAll(PDO::FETCH_ASSOC);
must(count($columns)===2&&$columns[0]['COLUMN_NAME']==='display_frame'&&(int)$columns[0]['CHARACTER_MAXIMUM_LENGTH']===40&&$columns[1]['COLUMN_NAME']==='display_text'&&(int)$columns[1]['CHARACTER_MAXIMUM_LENGTH']===999&&$columns[0]['IS_NULLABLE']==='YES'&&$columns[1]['IS_NULLABLE']==='YES','fresh columns');
$lock=Maintenance::lock($root,true);$password='Synthetic media backup verification 1405!';
try{$backup=Maintenance::capture($p,$root,$cfg,$password); }finally{flock($lock,LOCK_UN);fclose($lock);}
must($backup['receipt']['verified']===true&&$backup['receipt']['schema']===$d['schema']&&hash_file('sha256',$backup['path'])===$backup['receipt']['sha256'],'encrypted backup identity');
$token=bin2hex(random_bytes(32));$rest=target($work,'restored',$token);$b=$cfg['db'];$b['db_name']='sz_media_restore';
$i=new Installer($rest);$restore=$i->restore($b,$token,'https://localhost:8443','/qa-media-restore',$schema,$backup['path'],$password);must($restore['installed']===true,'fresh restore');
$r=$i->readPrivate('config.json');[$rp,$rpay,$ralloc]=Installer::installedConnection($r,$core.'/schema.sql');
$actual=projection($rp,$r,$rest,$d['event'],$d['reservation'],$rpay,$ralloc);
must($actual===$source,'restored details, original image hashes, ticket and ledger identity');
$state=$i->readPrivate('install-state.json');must($state['recovery_source']['archive_sha256']===$backup['receipt']['sha256'],'restore receipt binding');
echo json_encode(['fresh_tables'=>$install['tables'],'schema'=>$d['schema'],'backup_sha256'=>$backup['receipt']['sha256'],'backup_bytes'=>$backup['receipt']['bytes'],'image_hashes'=>array_values($source['pixels']),'metadata_preserved'=>true,'ticket_preserved'=>true,'finance_preserved'=>true],JSON_THROW_ON_ERROR);
'''
        # The validated slot supplies every class and the schema; no production credential or data is exported.
        result=json.loads(subprocess.check_output([*php,'-r',script,str(root),name],input=json.dumps({'schema':schema_hash,'event':event,'reservation':reservation}).encode(),env=env,timeout=90))
        check('actual fresh installer core and encrypted restore preserve signed media schema, focal, captions, JPEG, ticket and ledger',result['fresh_tables']==31 and result['schema']==schema_hash and result['metadata_preserved'] and result['ticket_preserved'] and result['finance_preserved'])
        return result

def run_migration(root, cfg, scratch, php, env, source, check, http=None, browser=None):
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    assert (http is None)!=(browser is None) and scratch=='sz_migration_plan' and cfg['db_name'] in ('sz_v3_nested','sz_v3_browser_direct') and cfg['db_host']=='127.0.0.1' and cfg['db_user']=='sz_qa'
    commit=os.environ['GITHUB_SHA'];assert re.fullmatch('[a-f0-9]{40}',commit)
    root=Path(root).resolve();state=json.loads((root/'release-state.json').read_text());current=state['current'];assert state['phase']=='ready' and current==('baseline' if http else 'qa-routine-browser')
    schema=(root/'core/schema.sql').read_bytes();sha=lambda b:hashlib.sha256(b).hexdigest();assert sha(schema)==state['schema']
    target='qa-eux08-migrated';seq=state['high_water']+1
    # Exercise the actual product metadata DDL with the existing signed additive journal.
    raw_ddl=(source/'shared-host/phase1/media-display-migration.sql').read_text()
    ddl=[x.strip() for x in ';'.join(line for line in raw_ddl.splitlines() if not line.startswith('--')).split(';') if x.strip()]
    assert ddl==['ALTER TABLE event_media ADD COLUMN display_text VARCHAR(999) NULL','ALTER TABLE event_media ADD COLUMN display_frame VARCHAR(40) NULL']
    php_plan=r'''require $argv[1].'/core/TransactionCore.php';require $argv[1].'/core/Installer.php';require $argv[1].'/control/MigrationJournal.php';$d=json_decode(stream_get_contents(STDIN),true,16,JSON_THROW_ON_ERROR);$s=file_get_contents($argv[1].'/core/schema.sql');$cfg=$d['cfg'];$p=\SoknaEvents\Install\Installer::connectSchema($cfg,$s,hash('sha256',$s));$cfg['db_name']=$d['scratch'];$q=\SoknaEvents\Install\Installer::connectSchema($cfg,$s,hash('sha256',$s));if((int)$q->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==0)throw new RuntimeException('fixture scratch not empty');$engine=stripos($q->query('SELECT VERSION()')->fetchColumn(),'MariaDB')!==false?'mariadb':'mysql';$method=new ReflectionMethod(\SoknaEvents\Install\Installer::class,'statements');foreach($method->invoke(null,$s,$engine) as $sql)$q->exec($sql);$fp=\SoknaEvents\Update\MigrationJournal::fingerprint($p);if($fp!==\SoknaEvents\Update\MigrationJournal::fingerprint($q))throw new RuntimeException('scratch fingerprint mismatch');$steps=[];foreach($d['ddl'] as $sql){$q->exec($sql);$next=\SoknaEvents\Update\MigrationJournal::fingerprint($q);$steps[]=['sql'=>$sql,'before'=>$fp,'after'=>$next];$fp=$next;}echo json_encode(['engine'=>$engine,'steps'=>$steps],JSON_THROW_ON_ERROR);'''
    payload={'cfg':{k:str(cfg[k]) for k in ('db_host','db_port','db_name','db_user','db_password')},'scratch':scratch,'ddl':ddl}
    plan_data=json.loads(subprocess.check_output([*php,'-r',php_plan,str(root)],input=json.dumps(payload).encode(),env=env,timeout=60))
    check('routine migration exact scratch fingerprint uses actual '+plan_data['engine'],True)
    steps=plan_data['steps'];new_schema=schema.rstrip()+b'\n'+(';\n'.join(ddl)+';\n').encode();target_hash=sha(new_schema)
    plan={'format':'sokna-events-migration-plan-v1','product':'sokna-events','from':state['schema'],'to':target_hash,'steps':steps}
    media_recovery=None
    with tempfile.TemporaryDirectory(prefix='eux08-migration-') as name:
        d=Path(name);d.chmod(0o700)
        for k in ('core','ui','engine'):shutil.copytree(root/k,d/k)
        (d/'core/schema.sql').write_bytes(new_schema);p=d/'core/Installer.php';old=p.read_text();version=re.search(r"PRODUCT_VERSION='([0-9.]+)'",old)[1];parts=version.split('.');target_version='.'.join(parts[:2]+[str(int(parts[2])+2)]);p.write_text(old.replace("PRODUCT_VERSION='"+version+"'","PRODUCT_VERSION='"+target_version+"'"));
        (d/'plan.json').write_text(json.dumps(plan,separators=(',',':')))
        # Key exists only inside the disposable harness, and is destroyed with this directory.
        key=d/'key';key.write_bytes(subprocess.check_output([*php,'-r',"$k=sodium_crypto_sign_seed_keypair(hash('sha256','sokna-zip-disposable-fixture-v1:'.$argv[1],true));echo sodium_crypto_sign_secretkey($k);",commit],env=env));key.chmod(0o600)
        archive=d/'update.zip';subprocess.run([*php,str(source/'shared-host/update/build-code.php'),str(d/'core'),current,target,str(seq),str(key),str(archive),str(d/'plan.json')],env=env|{'SOKNA_COMPONENT_ROOT':str(d)},check=True,capture_output=True,timeout=40)
        raw=archive.read_bytes();assert raw;archive_hash=sha(raw)
        if http:
            request,host,prefix=http;api_path=lambda n:prefix+'/api.php?route='+urllib.parse.quote(n,safe='');route=prefix+'/routine-update.php'
            def login():
                st,raw,h=request(host,api_path('session'));assert st==200;auth={'Cookie':h['Set-Cookie'].split(';')[0],'X-CSRF-Token':json.loads(raw)['csrf']};st,raw,h=request(host,api_path('login'),extra=auth,jsonbody={'username':cfg['admin_user'],'password':cfg['admin_password']});assert st==200 and json.loads(raw)['authenticated'];return {'Cookie':h.get('Set-Cookie',auth['Cookie']).split(';')[0],'X-CSRF-Token':json.loads(raw)['csrf']}
            auth=login()
            def api(op,body=None):
                st,b,_=request(host,api_path(op),extra=auth,jsonbody=body);assert st==200,(op,st,b[:400]);return json.loads(b)
            # Populate the source using the product's actual sale path.
            eid=str(uuid.uuid4());start=datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=2)
            api('manage/save',{'id':eid,'version':0,'title':'آزمون مهاجرت','venue':'نمونه','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':30,'slug':'eux08-migration','summary':'داده مصنوعی','price_irr':'650000'})
            v=1
            for act in ('schedule','open','publish'):api('manage/action',{'id':eid,'version':v,'action':act});v+=1
            typ=api('registration/catalog',{'event':eid})['types'][0]['id'];res=api('hold',{'event':eid,'type':typ,'first':'نمونه','last':'مهاجرت','phone':None,'source':'in_person','quantity':2,'key':uuid.uuid4().hex})['reservation_id'];api('confirm',{'event':eid,'reservation':res,'amount_irr':'1300000','method':'cash','reference':None,'key':uuid.uuid4().hex})
            ticket=api('ticket/retrieve',{'event':eid,'reservation':res});finance=api('report/summary',{'event':eid})['finance']
            original=api('media/list',{'event':eid});assert 'details_editable' not in original
            png=base64.b64encode(media_fixture_png()).decode()
            for role in ('cover','gallery'):
                current_media=api('media/list',{'event':eid});api('media/upload',{'event':eid,'version':current_media['version'],'role':role,'image':png})
            old_media=api('media/list',{'event':eid});assert len(old_media['images'])==2
            old_pixels={}
            for m in old_media['images']:
                st,body,_=request(host,api_path('media/image')+'&id='+m['id']);assert st==200;old_pixels[m['id']]=hashlib.sha256(body).hexdigest()
            def call(action=None,body=None,upload=False,expected=200):
                st,b,_=request(host,route if action else route+'?status=1',{'action':action,**(body or {})} if action else None,extra=auth,files={'archive':('migration.zip',raw)} if upload else None);assert st==expected,(action,st,b[:400]);return json.loads(b).get('routine')
            p=call('inspect',upload=True)['preview'];check('actual '+plan_data['engine']+' signed migration preview',p['mode']=='migration' and p['migration']['steps']==2 and p['archive_sha256']==archive_hash)
            s=call('start',{'confirmed':'yes','archive_sha256':p['archive_sha256'],'release':p['release']},True);job=s['job']['id'];check('actual migration staging leaves source available',s['state']=='staged' and s['application_available'])
            s=call('next',{'job':job,'phase':s['phase']});check('actual migration recovery point before DDL',s['phase']=='migration-0' and not s['application_available'] and not s['can_cancel'])
            s=call('next',{'job':job,'phase':s['phase']});check('first actual DDL step persisted',s['phase']=='migration-1' and s['migration_done']==1)
            call('next',{'job':job,'phase':'migration-0'},expected=409)
            s=call('next',{'job':job,'phase':s['phase']});check('two actual DDL steps complete before publication',s['phase']=='migration-publish' and not s['application_available'] and s['migration_done']==2)
            s=call('next',{'job':job,'phase':s['phase']});check('actual migration health and new version active',s['state']=='complete' and s['application_available'] and s['current']['product_version']==target_version)
            check('actual migration preserves exact ticket and financial report',api('ticket/retrieve',{'event':eid,'reservation':res})==ticket and api('report/summary',{'event':eid})['finance']==finance)
            migrated=api('media/list',{'event':eid});assert migrated['details_editable'] is True and migrated['version']==old_media['version']
            assert [(x['id'],x['role'],x['sort_order']) for x in migrated['images']]==[(x['id'],x['role'],x['sort_order']) for x in old_media['images']]
            default={'alt':'','caption':'','fit':'contain','x':50,'y':50};assert all(x['details']==default for x in migrated['images'])
            def managed_media(op,payload,expected_status=200):
                payload={**payload,'receipt_key':uuid.uuid4().hex}
                marker={'key':payload['receipt_key'],'scope':'manage-media','id':eid,'version':payload['version'],'digest':hashlib.sha256(('/api/'+op+'\n'+json.dumps(payload)).encode()).hexdigest()}
                assert api('manage/begin',marker)['pending']==marker
                st,raw,_=request(host,api_path(op),extra=auth,jsonbody=payload);assert st==expected_status,(op,st,raw[:200])
                if st==200:
                    outcome=json.loads(raw);assert outcome['id']==eid and outcome['version']==payload['version']+1
                else:assert api('manage/fence',marker)['fenced'] is True
                api('manage/ack',marker);assert api('manage/pending',{})['pending'] is None
            cover,album=[x['id'] for x in migrated['images']]
            details={'alt':'پوستر فارسی آزمایشی','caption':'توضیح عمومی تصویر','fit':'cover','x':20,'y':80}
            managed_media('media/details',{'event':eid,'version':migrated['version'],'asset':album,'details':details})
            updated=api('media/list',{'event':eid});assert updated['version']==migrated['version']+1 and updated['images'][1]['details']==details
            managed_media('media/details',{'event':eid,'version':updated['version'],'asset':album,'details':{**details,'x':101}},400)
            assert api('media/list',{'event':eid})==updated
            managed_media('media/details',{'event':eid,'version':updated['version'],'asset':str(uuid.uuid4()),'details':details},400)
            assert api('media/list',{'event':eid})==updated
            managed_media('media/layout',{'event':eid,'version':updated['version'],'cover':album,'gallery':[cover]})
            after=api('media/list',{'event':eid});assert after['images'][0]['id']==album and after['images'][0]['details']==details and after['images'][1]['details']==default
            public=api('public/media')['images'];assert next(m for m in public if m['id']==album)['details']==details
            for mid,digest in old_pixels.items():
                st,body,_=request(host,api_path('media/image')+'&id='+mid);assert st==200 and hashlib.sha256(body).hexdigest()==digest
            assert api('ticket/retrieve',{'event':eid,'reservation':res})==ticket and api('report/summary',{'event':eid})['finance']==finance
            check('actual signed media migration preserves image bytes, text and focal on promotion; invalid or foreign details fail without mutation',True)
            media_recovery=verify_media_install_restore(root,cfg,target_hash,eid,res,php,env,check)
        else:
            from playwright.sync_api import sync_playwright,expect
            port,host,prefix,evidence=browser;assert host=='v3-browser-direct.qa.invalid' and prefix==''
            url=f'https://{host}:{port}/routine-update.php'; opts={'args':['--no-sandbox','--no-proxy-server','--host-resolver-rules=MAP *.qa.invalid 127.0.0.1, EXCLUDE localhost'],'headless':True}
            if os.getenv('SOKNA_CHROMIUM'):opts['executable_path']=os.environ['SOKNA_CHROMIUM']
            evidence.mkdir(parents=True,exist_ok=True)
            with sync_playwright() as pw:
                b=pw.chromium.launch(**opts);errors=[];ctx=b.new_context(ignore_https_errors=True,viewport={'width':390,'height':900});q=ctx.new_page();q.on('pageerror',lambda e:errors.append(str(e)));q.goto(url);expect(q.locator('#reauth')).to_be_visible();q.locator('#login-user').fill(cfg['admin_user']);q.locator('#login-password').fill(cfg['admin_password']);q.locator('#login-button').click();expect(q.locator('#another')).to_be_visible();q.locator('#another').click()
                def shot(page,name):
                    for width in (390,1440):
                        page.set_viewport_size({'width':width,'height':900});page.evaluate('document.fonts.ready');check('migration '+name+' RTL viewport '+str(width),page.evaluate("document.documentElement.dir==='rtl'&&document.documentElement.scrollWidth<=innerWidth+1"))
                        if name=='media-details-preview':
                            check('media details save remains visible at '+str(width),page.locator('#media-details-save').evaluate("e=>{const r=e.getBoundingClientRect();return r.top>=0&&r.bottom<=innerHeight+1&&r.left>=0&&r.right<=innerWidth+1&&r.height>=44}"))
                        page.screenshot(path=str(evidence/f'{name}-{width}.png'),full_page=True,animations='disabled')
                    page.set_viewport_size({'width':390,'height':900})
                q.locator('#archive').set_input_files({'name':'migration-fixture.zip','mimeType':'application/zip','buffer':raw});expect(q.locator('#migration-note')).to_be_visible();expect(q.locator('#verified')).to_contain_text('۲');expect(q.locator('#start')).to_be_enabled();shot(q,'migration-preview')
                aborted=[]
                def fault(r):
                    body=r.request.post_data_buffer or b''
                    if r.request.method=='POST' and re.search(rb'name="phase"\r?\n\r?\nmigration-1\r?\n',body):aborted.append(True);r.abort('failed');return
                    r.continue_()
                q.route(url,fault);q.locator('#start').click();expect(q.locator('#error')).to_contain_text('ادامه خودکار متوقف شده است',timeout=90000);expect(q.locator('#migration-count')).to_have_text('۱ از ۲ مرحله ثبت شده');expect(q.locator('#cancel')).to_be_hidden();expect(q.locator('#step-migration')).to_have_attribute('aria-current','step');check('actual browser interrupted after first DDL without repeating it',len(aborted)==3);shot(q,'migration-checkpoint');ctx.close()
                ctx=b.new_context(ignore_https_errors=True,viewport={'width':390,'height':900});q=ctx.new_page();q.on('pageerror',lambda e:errors.append(str(e)));q.goto(url);expect(q.locator('#reauth')).to_be_visible();shot(q,'migration-reauth');q.locator('#login-user').fill(cfg['admin_user']);q.locator('#login-password').fill(cfg['admin_password']);q.locator('#login-button').click();expect(q.locator('#status')).to_have_text('نسخه جدید فعال شد و بررسی سلامت موفق بود.',timeout=90000);expect(q.locator('#current')).to_have_text(target_version);expect(q.locator('#selection')).to_be_hidden();expect(q.locator('#return-app')).to_be_visible();shot(q,'migration-complete');check('actual new browser session completes migration and shows verified active version',not errors)
                q.goto(f'https://{host}:{port}/asset.php?name=events.html&manage=1')
                expect(q.locator('#login:visible, #work:visible')).to_have_count(1)
                if q.locator('#login').is_visible():
                    q.locator('#username').fill(cfg['admin_user']);q.locator('#password').fill(cfg['admin_password']);q.locator('#login button').click()
                expect(q.locator('#new')).to_be_visible()
                q.locator('#new').click();q.locator('#title').fill('آزمون کادر و توضیح تصویر');q.locator('#venue').fill('سالن نمونه');q.locator('#capacity').fill('5');q.locator('#price').fill('0')
                q.locator('#start-date summary').click();q.locator('#start-date').get_by_role('button',name='ماه بعد').click();q.locator('#start-date .jalali-grid button').first.click();q.locator('#start-time-hour').select_option('17');q.locator('#end-time-hour').select_option('19')
                q.once('dialog',lambda d:d.accept());q.locator('#save-publish').click()
                card=q.locator('#cards .event-card').filter(has_text='آزمون کادر و توضیح تصویر');expect(card).to_have_count(1)
                card.locator('details > summary').first.click();card.get_by_role('button',name='تصاویر',exact=True).click();expect(q.locator('#media-upload')).to_be_enabled()
                q.locator('#media-file').set_input_files({'name':'metadata.png','mimeType':'image/png','buffer':media_fixture_png()})
                expect(q.locator('#media-preview img')).to_have_count(1)
                q.once('dialog',lambda d:d.accept());q.locator('#media-upload').click();expect(q.locator('#media-images .media-item')).to_have_count(1)
                edit=q.locator('#media-images .media-details-action');expect(edit).to_be_enabled();edit.click()
                expect(q.locator('#media-details-dialog')).to_be_visible();expect(q.locator('#media-details-alt')).to_be_focused()
                q.locator('#media-details-alt').fill('پوستر آزمایشی فارسی');q.locator('#media-details-caption').fill('شرح تصویر رویداد');q.locator('#media-details-fit').select_option('cover')
                q.locator('#media-details-x').press('Home');q.locator('#media-details-y').press('End')
                for _ in range(20):q.locator('#media-details-x').press('ArrowRight');q.locator('#media-details-y').press('ArrowLeft')
                assert q.locator('#media-details-image').evaluate("e=>e.style.objectFit==='cover'&&e.style.objectPosition==='20% 80%'")
                shot(q,'media-details-preview')
                q.once('dialog',lambda d:d.accept());q.locator('#media-details-save').click();expect(q.locator('#media-details-dialog')).to_be_hidden();expect(edit).to_be_enabled();expect(edit).to_be_focused()
                expect(q.locator('#media-images img')).to_have_attribute('alt','پوستر آزمایشی فارسی');expect(q.locator('#media-images')).to_contain_text('شرح تصویر رویداد')
                edit.click();expect(q.locator('#media-details-alt')).to_have_value('پوستر آزمایشی فارسی');expect(q.locator('#media-details-x')).to_have_value('20');expect(q.locator('#media-details-y')).to_have_value('80');q.keyboard.press('Escape');expect(q.locator('#media-details-dialog')).to_be_hidden()
                check('actual migrated media details UI saves Persian text and nondestructive focal frame and reopens stored values',not errors)
                ctx.close();b.close()
    final=json.loads((root/'release-state.json').read_text());check('migration exact target persisted with no previous code rollback and journal closed',final['current']==target and final['schema']==target_hash and final['previous'] is None and not (root/'migration-journal.json').exists())
    return {'engine':plan_data['engine'],'archive_sha256':archive_hash,'target_schema':target_hash,'plan_sha256':sha(json.dumps(plan,separators=(',',':')).encode()),'steps':len(steps),'source_commit':commit,'media_recovery':media_recovery,'production_authorized':False}
